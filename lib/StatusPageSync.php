<?php

namespace SahdevCloud\Lib;

use Carbon\Carbon;
use SahdevCloud\Lib\Cloud\CloudClient;
use SahdevCloud\Lib\Cloud\CloudErrorMapper;
use WHMCS\Database\Capsule;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

/**
 * 6.8.2: the Sahdev status page (Sahdev Cloud, contracts/v1/status.md).
 *
 * - Every cron run sends each polled server's status as a component. A server Cloud has not seen before stays hidden
 *   until the tenant shows it in the Sahdev portal, so internal names never appear by surprise.
 * - Staff publish, update, hide and take down incident notices from the incident page. Nothing reaches customers
 *   without a staff click, unless staff turn on "post confirmed server incidents by themselves" (6.8.7, off by default).
 * - 6.8.7: incidents mirror both ways. Each cron run reads what changed on the status page since the last run:
 *   updates the tenant posts in the Sahdev portal land on the incident's timeline, and incidents, planned maintenance
 *   and notices written in the portal appear in the Incident Center (without phone alerts).
 */
class StatusPageSync
{
    /** tbladdonmodules setting holding what the last sync learned (JSON). */
    const STATE_KEY = 'status_page_state';
    /** 6.8.7: tbladdonmodules setting holding where the last read of the status page's incidents stopped (Cloud's cursor). */
    const CURSOR_KEY = 'status_page_cursor';
    /** 6.8.7: tbladdonmodules setting, "1" when confirmed server incidents go on the status page without a staff click. */
    const AUTO_KEY = 'status_page_auto';
    /**
     * 6.9.17: tbladdonmodules setting holding the times staff took off the status page's history (false positives,
     * hidden entries) that Sahdev Cloud has not confirmed yet (JSON list of {key, from, to}).
     */
    const VOIDS_KEY = 'status_page_voids';
    /** 6.9.17: at most this many waiting windows are kept, and sent per cron run (Cloud's limit). */
    const VOIDS_MAX = 50;
    const IMPACTS = ['none' => 'No impact', 'minor' => 'Minor', 'major' => 'Major', 'critical' => 'Critical'];
    const STATUSES = ['investigating' => 'Investigating', 'identified' => 'Identified', 'monitoring' => 'Monitoring', 'resolved' => 'Resolved'];
    /** 6.8.7: the stages of planned maintenance (incidents and notices use STATUSES). */
    const MAINTENANCE_STATUSES = ['scheduled' => 'Scheduled', 'in_progress' => 'In progress', 'completed' => 'Completed'];
    const KINDS = ['incident' => 'Incident', 'maintenance' => 'Planned maintenance', 'notice' => 'Notice'];
    const IMPACT_FOR = ['Critical' => 'critical', 'High' => 'major', 'Medium' => 'minor', 'Low' => 'minor'];
    /** 6.8.7: the WHMCS severity of an incident written in the portal, from its impact. */
    const SEVERITY_FOR = ['critical' => 'Critical', 'major' => 'High', 'minor' => 'Medium', 'none' => 'Low'];
    const RANK = ['operational' => 0, 'degraded' => 1, 'partial_outage' => 2, 'major_outage' => 3];
    /** After "no Status page in your plan" or "not activated", wait this long before asking again. */
    const BACKOFF_SECONDS = 21600;
    /** 6.8.7: pages of changed incidents read per cron run (100 each); the rest waits for the next run. */
    const PULL_PAGES = 5;
    /** 6.8.7: who the timeline names for changes made on the status page in the Sahdev portal. */
    const PORTAL_ACTOR = 'Sahdev status page';
    /** 6.8.7: what an incident posted by itself says. It names no server: customers see the server's public name. */
    const AUTO_TITLE = 'Service disruption';
    const AUTO_MESSAGE = 'We are looking into a problem affecting some of our services. We will post updates here.';
    const AUTO_RESOLVED = 'This problem is resolved and services are working normally again.';
    const NOT_CONNECTED = 'Sahdev Cloud is not connected. Open Addons > Sahdev Cloud Connector > Sahdev Cloud and activate your license.';
    /** 6.9.16: the telemetry table, which also keeps each server's location for the status page's network map. */
    const TELEMETRY = 'tblsahdevcli_server_telemetry';
    /**
     * 6.9.16: cities Sahdev Cloud places on the map by name alone (its StatusLocations::CITIES), offered as suggestions
     * on the Servers page. Any other place needs its latitude and longitude.
     */
    const CITY_NAMES = ['Amsterdam, NL', 'Ashburn, US', 'Atlanta, US', 'Auckland, NZ', 'Bangalore, IN', 'Bangkok, TH', 'Beauharnois, CA', 'Beijing, CN',
        'Berlin, DE', 'Bogotá, CO', 'Brisbane, AU', 'Brussels, BE', 'Bucharest, RO', 'Buenos Aires, AR', 'Cairo, EG', 'Cape Town, ZA', 'Chennai, IN',
        'Chicago, US', 'Copenhagen, DK', 'Dallas, US', 'Denver, US', 'Dhaka, BD', 'Dubai, AE', 'Dublin, IE', 'Düsseldorf, DE', 'Falkenstein, DE',
        'Frankfurt, DE', 'Gravelines, FR', 'Helsinki, FI', 'Hillsboro, US', 'Ho Chi Minh City, VN', 'Hong Kong, HK', 'Hyderabad, IN', 'Istanbul, TR',
        'Jakarta, ID', 'Johannesburg, ZA', 'Kansas City, US', 'Karachi, PK', 'Kolkata, IN', 'Kuala Lumpur, MY', 'Lagos, NG', 'London, GB',
        'Los Angeles, US', 'Madrid, ES', 'Manchester, GB', 'Manila, PH', 'Melbourne, AU', 'Mexico City, MX', 'Miami, US', 'Milan, IT', 'Montreal, CA',
        'Moscow, RU', 'Mumbai, IN', 'Munich, DE', 'Nairobi, KE', 'New Delhi, IN', 'New York, US', 'Newark, US', 'Noida, IN', 'Nuremberg, DE', 'Osaka, JP',
        'Oslo, NO', 'Paris, FR', 'Perth, AU', 'Phoenix, US', 'Prague, CZ', 'Pune, IN', 'Riyadh, SA', 'Roubaix, FR', 'Salt Lake City, US', 'San Jose, US',
        'Santiago, CL', 'São Paulo, BR', 'Seattle, US', 'Seoul, KR', 'Shanghai, CN', 'Singapore, SG', 'Sofia, BG', 'St. Louis, US', 'Stockholm, SE',
        'Strasbourg, FR', 'Sydney, AU', 'Taipei, TW', 'Tel Aviv, IL', 'Tokyo, JP', 'Toronto, CA', 'Vancouver, CA', 'Vienna, AT', 'Warsaw, PL', 'Zurich, CH'];

    /** What the last sync learned: enabled, visible, accepted, url, domain_state, error, retry_after, synced_at, page_at. */
    public static function state(): array
    {
        try {
            $raw = Capsule::table('tbladdonmodules')->where('module', 'sahdevcloud')->where('setting', self::STATE_KEY)->value('value');
            $state = json_decode((string) $raw, true);

            return is_array($state) ? $state : [];
        } catch (\Throwable $e) {
            return [];
        }
    }

    private static function save(array $state): void
    {
        Capsule::table('tbladdonmodules')->updateOrInsert(['module' => 'sahdevcloud', 'setting' => self::STATE_KEY], ['value' => (string) json_encode($state)]);
    }

    private static function setting(string $key): string
    {
        try {
            return (string) Capsule::table('tbladdonmodules')->where('module', 'sahdevcloud')->where('setting', $key)->value('value');
        } catch (\Throwable $e) {
            return '';
        }
    }

    /** 6.8.7: confirmed server incidents go on the status page by themselves (off by default). */
    public static function autoOn(): bool
    {
        return self::setting(self::AUTO_KEY) === '1';
    }

    public static function setAuto(bool $on): void
    {
        Capsule::table('tbladdonmodules')->updateOrInsert(['module' => 'sahdevcloud', 'setting' => self::AUTO_KEY], ['value' => $on ? '1' : '0']);
    }

    /** The cron step: send every server's status, read the page's address now and then, and bring in what changed there. */
    public static function cron(?CloudClient $client = null): array
    {
        $state = self::state();
        if (!empty($state['retry_after']) && time() < (int) $state['retry_after']) {
            return ['skipped' => 'waiting'];
        }
        $client = $client ?: self::client();
        if (!$client) {
            return ['skipped' => 'not_connected'];
        }
        $components = self::components();
        if (!$components) {
            return ['skipped' => 'no_servers'];
        }
        $resp = $client->request('PUT', 'status/components', ['components' => $components], 20);
        $json = (array) $resp['json'];
        if ($resp['code'] === 200 && ($json['status'] ?? '') === 'success') {
            $state = ['enabled' => !empty($json['page_enabled']), 'visible' => (int) ($json['visible'] ?? 0), 'accepted' => (int) ($json['accepted'] ?? 0), 'synced_at' => time()]
                + array_intersect_key($state, array_flip(['url', 'domain', 'domain_state', 'page_at']));
            // The address changes rarely: read the page when it is unknown, then every six hours.
            if (empty($state['url']) || time() - (int) ($state['page_at'] ?? 0) > self::BACKOFF_SECONDS) {
                $page = $client->get('status/page', 20);
                if ($page['code'] === 200 && is_array($page['json']['page'] ?? null)) {
                    $p = $page['json']['page'];
                    $state = ['url' => (string) ($p['url'] ?? ''), 'domain' => (string) ($p['domain'] ?? ''), 'domain_state' => (string) ($p['domain_state'] ?? 'none'),
                        'enabled' => !empty($p['enabled']), 'page_at' => time()] + $state;
                }
            }
            // 6.9.17: times staff took off the history (false positives, hidden entries), until Cloud confirms them.
            try {
                self::sendVoids($client);
            } catch (\Throwable $e) {
                ModuleLogger::warning('StatusPageSync.voids', $e->getMessage(), null);
            }
            // 6.9.16: server locations changed in the Sahdev portal since WHMCS last changed them.
            try {
                self::takeLocations(is_array($json['locations'] ?? null) ? $json['locations'] : []);
            } catch (\Throwable $e) {
                ModuleLogger::warning('StatusPageSync.locations', $e->getMessage(), null);
            }
            // 6.8.7: what changed on the status page since the last run, then the incidents Sahdev posts by itself.
            try {
                $pulled = self::pull($client);
                if (in_array($pulled['error'] ?? '', ['feature_not_in_plan', 'not_activated'], true)) {
                    $state['error'] = $pulled['error'];
                    $state['retry_after'] = time() + self::BACKOFF_SECONDS;
                } elseif (self::autoOn()) {
                    self::autoPublish($client);
                }
            } catch (\Throwable $e) {
                ModuleLogger::warning('StatusPageSync.pull', $e->getMessage(), null);
            }
        } else {
            $code = (string) ($json['code'] ?? '');
            $state['error'] = $code !== '' ? $code : 'http_' . $resp['code'];
            if (in_array($code, ['feature_not_in_plan', 'not_activated'], true)) {
                $state['retry_after'] = time() + self::BACKOFF_SECONDS;
            }
        }
        self::save($state);

        return $state;
    }

    /**
     * One component per active server that Sahdev polls, with the status customers would see. It follows the
     * Incident Center's server column (IncidentServersPage::summary), plus open incidents on that server (planned
     * maintenance and notices do not count). 6.8.7: response_ms is how long the last poll took, when it answered.
     * 6.9.16: location, once staff set (or cleared) one here or WHMCS took one from the portal.
     * @return array<int,array{key:string,name:string,status:string,response_ms?:int,location?:array}>
     */
    public static function components(): array
    {
        try {
            if (class_exists(__NAMESPACE__ . '\ServerTelemetryService')) {
                ServerTelemetryService::ensureSchema();
            }
            $cols = ['s.id as server_id', 's.name as server_name', 's.type as server_type', 'st.server_role', 'st.is_monitored', 'st.server_load',
                'st.is_reachable', 'st.accounts_data_json', 'st.server_stats_json', 'st.last_polled_at'];
            if (Capsule::schema()->hasColumn('tblsahdevcli_server_telemetry', 'response_ms')) {
                $cols[] = 'st.response_ms';
            }
            $servers = Capsule::table('tblservers as s')
                ->leftJoin('tblsahdevcli_server_telemetry as st', 's.id', '=', 'st.server_id')
                ->where('s.disabled', 0)
                ->get($cols)
                ->all();
        } catch (\Throwable $e) {
            return [];
        }
        $ms = [];
        foreach ($servers as $s) {
            if (isset($s->response_ms) && is_numeric($s->response_ms)) {
                $ms[(int) $s->server_id] = max(0, min(600000, (int) $s->response_ms));
            }
        }
        $open = [];
        foreach (Capsule::table(IncidentCenterService::TABLE)->whereIn('status', ['Active', 'Investigating', 'Monitoring'])->where('server_id', '>', 0)->get() as $inc) {
            if (IncidentCenterService::kindOf($inc) !== 'incident' || !empty($inc->status_page_skip)) {
                continue; // 6.9.17: staff keep this one off the status page.
            }
            $status = $inc->status === 'Monitoring' ? 'degraded' : ($inc->severity === 'Critical' ? 'major_outage' : 'partial_outage');
            $sid = (int) $inc->server_id;
            $open[$sid] = self::worse($open[$sid] ?? 'operational', $status);
        }
        $locations = self::locations();
        $out = [];
        foreach (IncidentServersPage::summary($servers, true) as $row) {
            if ($row['state'] === 'off') {
                continue; // Paused, or never checked: Sahdev does not know its status.
            }
            $status = ['ok' => 'operational', 'warn' => 'degraded', 'bad' => $row['text'] === 'Offline' ? 'major_outage' : 'partial_outage'][$row['state']];
            $item = ['key' => 'server:' . $row['id'], 'name' => mb_substr($row['name'], 0, 120), 'status' => self::worse($status, $open[$row['id']] ?? 'operational')];
            if (isset($ms[(int) $row['id']])) {
                $item['response_ms'] = $ms[(int) $row['id']];
            }
            if (isset($locations[(int) $row['id']])) {
                $item['location'] = $locations[(int) $row['id']];
            }
            $out[] = $item;
        }

        return array_slice($out, 0, 200);
    }

    private static function worse(string $a, string $b): string
    {
        return self::RANK[$b] > self::RANK[$a] ? $b : $a;
    }

    /**
     * 6.9.17: take a server's bad time from $from to now off the status page's history (Cloud turns it back to working),
     * for a false positive or an entry staff keep off the page. Queued here, sent by the cron until Cloud confirms.
     */
    public static function queueVoid(int $serverId, string $from): void
    {
        try {
            $start = Carbon::parse($from)->utc();
            $end = Carbon::now()->utc();
            if ($serverId < 1 || !$start->lessThan($end)) {
                return;
            }
            $list = self::voids();
            $list[] = ['key' => 'server:' . $serverId, 'from' => $start->toIso8601String(), 'to' => $end->toIso8601String()];
            self::saveVoids(array_slice($list, -self::VOIDS_MAX));
        } catch (\Throwable $e) {
            ModuleLogger::warning('StatusPageSync.queueVoid', $e->getMessage(), null);
        }
    }

    /**
     * 6.9.17: a server check incident shows on the status page through its failing checks too, so they follow an
     * incident staff leave out or call a false positive. Each comes back once its check is fine (MonitorEngine).
     */
    public static function skipChecks(int $serverId, bool $skip): void
    {
        try {
            if ($serverId > 0 && Capsule::schema()->hasColumn(MonitorRules::CHECKS, 'status_page_skip')) {
                Capsule::table(MonitorRules::CHECKS)->where('server_id', $serverId)->where('alerted', 1)->update(['status_page_skip' => $skip ? 1 : 0]);
            }
        } catch (\Throwable $e) {
            ModuleLogger::warning('StatusPageSync.skipChecks', $e->getMessage(), null);
        }
    }

    /** @return array<int,array{key:string,from:string,to:string}> windows Cloud has not confirmed yet */
    public static function voids(): array
    {
        $list = json_decode(self::setting(self::VOIDS_KEY), true);

        return is_array($list) ? array_values(array_filter($list, 'is_array')) : [];
    }

    private static function saveVoids(array $list): void
    {
        Capsule::table('tbladdonmodules')->updateOrInsert(['module' => 'sahdevcloud', 'setting' => self::VOIDS_KEY], ['value' => (string) json_encode(array_values($list))]);
    }

    /** Sends the waiting windows; the ones Cloud accepted leave the queue (a Cloud without the call keeps them waiting). */
    private static function sendVoids(CloudClient $client): void
    {
        $sent = self::voids();
        if (!$sent) {
            return;
        }
        $resp = $client->request('POST', 'status/components/void', ['windows' => $sent], 20);
        if ($resp['code'] !== 200 || (($resp['json']['status'] ?? '') !== 'success')) {
            return;
        }
        // Windows queued while this call ran stay for the next run.
        self::saveVoids(array_filter(self::voids(), function ($w) use ($sent) { return !in_array($w, $sent, true); }));
    }

    /**
     * 6.9.17: keep one server incident out of the server's status on the status page (or count it again). Leaving it
     * out also takes its time so far off the page's history.
     * @return array{ok:bool,message:string}
     */
    public static function skip(int $id, string $actor, bool $skip): array
    {
        $inc = Capsule::table(IncidentCenterService::TABLE)->where('id', $id)->first();
        if (!$inc || (int) $inc->server_id < 1) {
            return ['ok' => false, 'message' => 'Only an incident on a server changes its status on the status page.'];
        }
        Capsule::table(IncidentCenterService::TABLE)->where('id', $id)->update(IncidentCenterService::existingColumns(['status_page_skip' => $skip ? 1 : 0]));
        self::skipChecks((int) $inc->server_id, $skip);
        if ($skip && !empty($inc->created_at)) {
            self::queueVoid((int) $inc->server_id, (string) $inc->created_at);
        }
        IncidentCenterService::log($id, 'publish', $actor, $skip
            ? 'Left out of the server\'s status on the status page; its time so far is taken off the page\'s history.'
            : 'Counts toward the server\'s status on the status page again.');

        return ['ok' => true, 'message' => $skip ? "{$inc->incident_num} no longer changes the server's status on the status page." : "{$inc->incident_num} counts on the status page again."];
    }

    /**
     * 6.9.16: each server's location as the status page sync sends it, for servers whose location was ever set or
     * cleared (a cleared one has name null). Empty before the columns exist.
     * @return array<int,array{name:?string,lat:?float,lng:?float,changed_at:string}> by WHMCS server id
     */
    public static function locations(): array
    {
        $out = [];
        try {
            if (!Capsule::schema()->hasColumn(self::TELEMETRY, 'location_changed_at')) {
                return [];
            }
            foreach (Capsule::table(self::TELEMETRY)->whereNotNull('location_changed_at')->get(['server_id', 'location_name', 'location_lat', 'location_lng', 'location_changed_at']) as $r) {
                $name = trim((string) $r->location_name);
                $out[(int) $r->server_id] = ['name' => $name !== '' ? $name : null, 'lat' => $name !== '' ? self::coord($r->location_lat, 90) : null,
                    'lng' => $name !== '' ? self::coord($r->location_lng, 180) : null, 'changed_at' => (string) $r->location_changed_at];
            }
        } catch (\Throwable $e) {
            return [];
        }

        return $out;
    }

    /**
     * 6.9.16: locations staff typed on the Servers page (server id => name, and optional latitude and longitude). Only
     * a server whose location really changed gets a new time, so saving the page never overrides a newer change made in
     * the Sahdev portal. A new name with the old coordinates drops them, so Sahdev Cloud places the new city itself.
     * The telemetry rows must exist (the Servers page save creates them first). Returns how many changed.
     */
    public static function saveLocations(array $names, array $lats, array $lngs): int
    {
        if (!Capsule::schema()->hasColumn(self::TELEMETRY, 'location_changed_at')) {
            return 0;
        }
        $known = self::locations();
        $changed = 0;
        foreach ($names as $sid => $name) {
            $sid = (int) $sid;
            $name = mb_substr(trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string) $name)), 0, 80);
            if ($sid < 1 || ($name === '' && !isset($known[$sid]))) {
                continue; // Never placed and still empty: nothing to tell the status page.
            }
            $old = $known[$sid] ?? ['name' => null, 'lat' => null, 'lng' => null];
            $lat = $name !== '' ? self::coord($lats[$sid] ?? null, 90) : null;
            $lng = $name !== '' ? self::coord($lngs[$sid] ?? null, 180) : null;
            if ($name !== (string) $old['name'] && $lat === $old['lat'] && $lng === $old['lng']) {
                $lat = $lng = null;
            }
            if ($name === (string) $old['name'] && $lat === $old['lat'] && $lng === $old['lng']) {
                continue;
            }
            Capsule::table(self::TELEMETRY)->where('server_id', $sid)->update(['location_name' => $name !== '' ? $name : null, 'location_lat' => $lat,
                'location_lng' => $lng, 'location_changed_at' => gmdate('Y-m-d\TH:i:s\Z')]);
            $changed++;
        }

        return $changed;
    }

    /**
     * 6.9.16: locations from the components answer that are newer than WHMCS's (changed in the Sahdev portal). Each is
     * stored with Cloud's own time, so the next sync does not send it back as a change. Returns how many were taken.
     */
    public static function takeLocations(array $list): int
    {
        if (!Capsule::schema()->hasColumn(self::TELEMETRY, 'location_changed_at')) {
            return 0;
        }
        $mine = self::locations();
        $taken = 0;
        foreach ($list as $l) {
            if (!is_array($l) || !preg_match('/^server:(\d+)$/', (string) ($l['key'] ?? ''), $m)) {
                continue;
            }
            $at = is_string($l['changed_at'] ?? null) ? strtotime($l['changed_at']) : false;
            $sid = (int) $m[1];
            if (!$at || (isset($mine[$sid]) && $at <= (int) strtotime($mine[$sid]['changed_at']))) {
                continue;
            }
            $name = mb_substr(trim((string) ($l['name'] ?? '')), 0, 80);
            Capsule::table(self::TELEMETRY)->where('server_id', $sid)->update(['location_name' => $name !== '' ? $name : null,
                'location_lat' => $name !== '' ? self::coord($l['lat'] ?? null, 90) : null, 'location_lng' => $name !== '' ? self::coord($l['lng'] ?? null, 180) : null,
                'location_changed_at' => gmdate('Y-m-d\TH:i:s\Z', $at)]);
            $taken++;
        }

        return $taken;
    }

    /** A latitude (limit 90) or longitude (limit 180) rounded to 4 places; null when empty, not a number or out of range. */
    private static function coord($value, int $limit): ?float
    {
        $value = is_string($value) ? trim($value) : $value;
        if (!is_numeric($value)) {
            return null;
        }
        $f = round((float) $value, 4);

        return abs($f) <= $limit ? $f : null;
    }

    /** 6.8.7: the stages customers see for this kind of notice. */
    public static function stages(string $kind): array
    {
        return $kind === 'maintenance' ? self::MAINTENANCE_STATUSES : self::STATUSES;
    }

    /** 6.8.7: "Monitoring", "In progress"; empty for an unknown stage. */
    public static function stageLabel(string $stage): string
    {
        return self::STATUSES[$stage] ?? self::MAINTENANCE_STATUSES[$stage] ?? '';
    }

    /** The incident's key on the status page: its own for one written in the portal, else the incident number. */
    private static function key($inc): string
    {
        $key = (string) ($inc->status_page_key ?? '');

        return $key !== '' ? $key : (string) $inc->incident_num;
    }

    /**
     * Publish the incident on the Sahdev status page, or post an update to it. Staff write every word.
     * @return array{ok:bool,message:string}
     */
    public static function publish(int $id, string $actor, array $in, ?CloudClient $client = null, int $byAdmin = 0): array
    {
        $inc = Capsule::table(IncidentCenterService::TABLE)->where('id', $id)->first();
        if (!$inc || $inc->status === IncidentCenterService::POSSIBLE) {
            return ['ok' => false, 'message' => $inc ? 'Confirm the incident before telling customers.' : 'Incident not found.'];
        }
        $stages = self::stages(IncidentCenterService::kindOf($inc));
        $title = trim(mb_substr((string) ($in['title'] ?? ''), 0, 200));
        $message = trim(mb_substr(str_replace("\r\n", "\n", (string) ($in['message'] ?? '')), 0, 5000));
        $impact = isset(self::IMPACTS[$in['impact'] ?? '']) ? (string) $in['impact'] : 'minor';
        $status = isset($stages[$in['status'] ?? '']) ? (string) $in['status'] : (string) key($stages);
        if ($title === '' || $message === '') {
            return ['ok' => false, 'message' => 'Write a title and a message for customers.'];
        }
        [$postedAt, $timeError] = self::postedAt($in['posted_at'] ?? '', $in['tz_offset'] ?? null);
        if ($timeError !== '') {
            return ['ok' => false, 'message' => $timeError];
        }
        $client = $client ?: self::client();
        if (!$client) {
            return ['ok' => false, 'message' => self::NOT_CONNECTED];
        }
        $first = empty($inc->status_page_state);
        // The same status and text twice is one update: a double click or a retry adds nothing.
        $ukey = 'u' . substr(sha1($status . '|' . $message), 0, 24);
        $body = ['title' => $title, 'impact' => $impact, 'status' => $status, 'message' => $message, 'update_key' => $ukey];
        if ($postedAt !== null) {
            $body['posted_at'] = $postedAt;
        }
        $seen = self::seen($inc);
        // Only the first time: later updates keep the servers the page lists (6.9.25: one written in the portal may list several).
        if ($first && (int) $inc->server_id > 0) {
            $body['components'] = $seen['components'] = ['server:' . (int) $inc->server_id];
        }
        if ($first && ($started = strtotime((string) $inc->detected_at))) {
            $body['started_at'] = gmdate('Y-m-d\TH:i:s\Z', min($started, time()));
        }
        $resp = $client->request('PUT', 'status/incidents/' . rawurlencode(self::key($inc)), $body, 20);
        if ($resp['code'] !== 200 || ($resp['json']['status'] ?? '') !== 'success') {
            return ['ok' => false, 'message' => self::error($resp)];
        }
        // 6.9.25: what customers now see, so the next pull does not take our own change for an edit in the portal.
        Capsule::table(IncidentCenterService::TABLE)->where('id', $id)->update(IncidentCenterService::existingColumns(['status_page_state' => $status,
            'status_page_seen' => json_encode(['title' => $title, 'impact' => $impact] + $seen)]));
        $url = (string) ($resp['json']['incident']['url'] ?? '');
        $shown = $postedAt !== null ? self::when($postedAt) : null;
        IncidentCenterService::log($id, 'publish', $actor, ($first ? 'Published on the Sahdev status page' : 'Sahdev status page update') . ' (' . $stages[$status]
            . ($shown !== null ? ', shown at ' . self::showTime($shown) : '') . '): ' . $message,
            null, $ukey, $url !== '' ? ['url' => $url] : []);
        if ($byAdmin > 0) {
            IncidentCenterService::alert('update', $inc, $byAdmin, "{$inc->incident_num}: " . ($first ? 'published on your status page' : 'status page update')
                . " ({$stages[$status]}, {$actor})", $message);
        }
        $state = self::state();
        $off = isset($state['enabled']) && !$state['enabled'] ? ' Your status page is still off: turn it on in the Sahdev portal.' : '';

        return ['ok' => true, 'message' => ($first ? 'Published on your Sahdev status page.' : 'Update posted on your Sahdev status page.') . $off];
    }

    /**
     * Take a notice published by mistake off the status page, with its updates. A real incident ends with a Resolved update.
     * @return array{ok:bool,message:string}
     */
    public static function remove(int $id, string $actor, ?CloudClient $client = null): array
    {
        $inc = Capsule::table(IncidentCenterService::TABLE)->where('id', $id)->first();
        if (!$inc || empty($inc->status_page_state)) {
            return ['ok' => false, 'message' => 'This incident is not on the Sahdev status page.'];
        }
        $client = $client ?: self::client();
        if (!$client) {
            return ['ok' => false, 'message' => self::NOT_CONNECTED];
        }
        $resp = $client->request('DELETE', 'status/incidents/' . rawurlencode(self::key($inc)), null, 20);
        $gone = $resp['code'] === 404 && ($resp['json']['code'] ?? '') === 'incident_not_found';
        if (!$gone && ($resp['code'] !== 200 || ($resp['json']['status'] ?? '') !== 'success')) {
            return ['ok' => false, 'message' => self::error($resp)];
        }
        Capsule::table(IncidentCenterService::TABLE)->where('id', $id)->update(IncidentCenterService::existingColumns(['status_page_state' => null, 'status_page_hidden' => 0]));
        IncidentCenterService::log($id, 'publish', $actor, 'Taken down from the Sahdev status page.');

        return ['ok' => true, 'message' => 'Taken down from your Sahdev status page.'];
    }

    /**
     * 6.8.7: hide a notice from customers without taking it down, or show it again. Its updates are kept.
     * @return array{ok:bool,message:string}
     */
    public static function hide(int $id, string $actor, bool $hidden, ?CloudClient $client = null): array
    {
        $inc = Capsule::table(IncidentCenterService::TABLE)->where('id', $id)->first();
        if (!$inc || empty($inc->status_page_state)) {
            return ['ok' => false, 'message' => 'This incident is not on the Sahdev status page.'];
        }
        $client = $client ?: self::client();
        if (!$client) {
            return ['ok' => false, 'message' => self::NOT_CONNECTED];
        }
        $resp = $client->request('PUT', 'status/incidents/' . rawurlencode(self::key($inc)), ['hidden' => $hidden], 20);
        if ($resp['code'] !== 200 || ($resp['json']['status'] ?? '') !== 'success') {
            return ['ok' => false, 'message' => self::error($resp)];
        }
        Capsule::table(IncidentCenterService::TABLE)->where('id', $id)->update(IncidentCenterService::existingColumns(['status_page_hidden' => $hidden ? 1 : 0]));
        IncidentCenterService::log($id, 'publish', $actor, $hidden ? 'Hidden on the Sahdev status page.' : 'Shown again on the Sahdev status page.');

        return ['ok' => true, 'message' => $hidden ? 'Hidden on your Sahdev status page. Customers no longer see it.' : 'Shown again on your Sahdev status page.'];
    }

    /**
     * 6.8.7: read what changed on the status page since the last run and bring it into the Incident Center.
     * The same feed applied twice changes nothing; what this connector posted comes back marked "whmcs" and adds nothing.
     * @return array{applied:int,error?:string}
     */
    public static function pull(?CloudClient $client = null): array
    {
        $done = ['applied' => 0];
        foreach (['status_page_key', 'kind', 'starts_at', 'ends_at', 'status_page_hidden'] as $col) {
            if (!Capsule::schema()->hasColumn(IncidentCenterService::TABLE, $col)) {
                return $done + ['error' => 'schema'];
            }
        }
        $client = $client ?: self::client();
        if (!$client) {
            return $done + ['error' => 'not_connected'];
        }
        $cursor = self::setting(self::CURSOR_KEY);
        for ($page = 0; $page < self::PULL_PAGES; $page++) {
            $resp = $client->get('status/incidents?' . http_build_query(['since' => $cursor, 'limit' => 100]), 20);
            $json = (array) $resp['json'];
            if ($resp['code'] !== 200 || !isset($json['incidents']) || !is_array($json['incidents'])) {
                $code = (string) ($json['code'] ?? '');
                if ($code === 'bad_cursor') {
                    // 6.8.8: Cloud no longer knows where we stopped. Start over next run; applying it all again changes nothing.
                    Capsule::table('tbladdonmodules')->where('module', 'sahdevcloud')->where('setting', self::CURSOR_KEY)->delete();
                }

                return $done + ['error' => $code !== '' ? $code : 'http_' . $resp['code']];
            }
            foreach ($json['incidents'] as $item) {
                try {
                    $done['applied'] += is_array($item) && self::apply($item) ? 1 : 0;
                } catch (\Throwable $e) {
                    ModuleLogger::warning('StatusPageSync.apply', $e->getMessage(), null);
                }
            }
            $next = is_scalar($json['cursor'] ?? null) ? (string) $json['cursor'] : '';
            if ($next === '' || $next === $cursor) {
                break; // No new place to resume from: asking again would return the same page.
            }
            $cursor = $next;
            Capsule::table('tbladdonmodules')->updateOrInsert(['module' => 'sahdevcloud', 'setting' => self::CURSOR_KEY], ['value' => $cursor]);
            if (empty($json['more'])) {
                break;
            }
        }

        return $done;
    }

    /** One incident from the feed. @return bool whether anything changed here */
    private static function apply(array $item): bool
    {
        $key = (string) ($item['key'] ?? '');
        if (!preg_match('/^[A-Za-z0-9:._-]{1,64}$/', $key)) {
            return false;
        }
        $T = IncidentCenterService::TABLE;
        $mirror = Capsule::table($T)->where('status_page_key', $key)->first();
        if (!$mirror) {
            $own = Capsule::table($T)->where('incident_num', $key)->whereNull('status_page_key')->first();
            if ($own) {
                return self::applyOwn($own, $item);
            }
        }

        return self::applyMirror($mirror ?: null, $key, $item);
    }

    /** An incident WHMCS published: its public stage, whether it is hidden, and updates staff wrote in the portal. */
    private static function applyOwn($inc, array $item): bool
    {
        $id = (int) $inc->id;
        if (!empty($item['deleted'])) {
            if (empty($inc->status_page_state)) {
                return false;
            }
            Capsule::table(IncidentCenterService::TABLE)->where('id', $id)->update(['status_page_state' => null, 'status_page_hidden' => 0]);
            IncidentCenterService::log($id, 'publish', self::PORTAL_ACTOR, 'Taken down from the Sahdev status page in the Sahdev portal.');
            IncidentCenterService::alert('update', $inc, 0, "{$inc->incident_num}: taken down from your status page in the Sahdev portal", (string) $inc->title);

            return true;
        }
        $up = [];
        $stage = (string) ($item['status'] ?? '');
        if (isset(self::stages(IncidentCenterService::kindOf($inc))[$stage]) && $stage !== (string) $inc->status_page_state) {
            $up['status_page_state'] = $stage;
        }
        $hidden = !empty($item['hidden']) ? 1 : 0;
        if ($hidden !== (int) ($inc->status_page_hidden ?? 0)) {
            $up['status_page_hidden'] = $hidden;
        }
        if ($up) {
            Capsule::table(IncidentCenterService::TABLE)->where('id', $id)->update($up);
        }
        $added = self::logUpdates($id, $item, $inc);
        // Before 6.9.25 nothing kept what customers saw; the WHMCS form's own defaults stand in, and are not alerted.
        $edited = self::edits($inc, $item, ['title' => (string) $inc->title, 'impact' => self::IMPACT_FOR[$inc->severity] ?? 'minor'], false, $added);

        return $added || $edited || (bool) $up;
    }

    /**
     * An incident, planned maintenance or notice written in the portal: created or kept up to date here. Deleted in the
     * portal, it is resolved here with a note: staff records are never deleted. Since 6.9.21 staff are alerted (browser,
     * header and phone) of new items, portal updates, changes of state and deletions less than a day old.
     */
    private static function applyMirror($inc, string $key, array $item): bool
    {
        $T = IncidentCenterService::TABLE;
        $now = Carbon::now();
        if (!empty($item['deleted'])) {
            if (!$inc || ($inc->status === 'Resolved' && empty($inc->status_page_state))) {
                return false;
            }
            $up = ['status_page_state' => null, 'status_page_hidden' => 0, 'updated_at' => $now];
            if ($inc->status !== 'Resolved') {
                $up += ['status' => 'Resolved', 'resolved_at' => $now, 'closed_by' => self::PORTAL_ACTOR, 'auto_closed' => 0];
            }
            Capsule::table($T)->where('id', $inc->id)->update($up);
            IncidentCenterService::log((int) $inc->id, 'status', self::PORTAL_ACTOR, ($inc->status !== 'Resolved' ? "{$inc->status} → Resolved. " : '')
                . 'Deleted on the Sahdev status page in the Sahdev portal; kept here for your records.');
            IncidentCenterService::alert('update', $inc, 0, "{$inc->incident_num}: deleted on your status page", (string) $inc->title);

            return true;
        }
        if (!$inc && ($item['origin'] ?? '') !== 'portal') {
            return false; // Posted from WHMCS but no longer here (deleted in WHMCS): never brought back.
        }
        $kind = isset(self::KINDS[$item['kind'] ?? '']) ? (string) $item['kind'] : 'incident';
        $stages = self::stages($kind);
        $stage = (string) ($item['status'] ?? '');
        if (!isset($stages[$stage])) {
            $stage = $inc && isset($stages[(string) $inc->status_page_state]) ? (string) $inc->status_page_state : (string) key($stages);
        }
        $status = in_array($stage, ['resolved', 'completed'], true) ? 'Resolved' : ($stage === 'monitoring' ? 'Monitoring' : 'Active');
        $server = self::serverOf($item);
        $title = trim((string) ($item['title'] ?? ''));
        $fields = [
            'title' => mb_substr($title !== '' ? $title : self::KINDS[$kind], 0, 255),
            'severity' => self::SEVERITY_FOR[$item['impact'] ?? ''] ?? 'Medium',
            'kind' => $kind,
            'starts_at' => self::when($item['starts_at'] ?? null),
            'ends_at' => self::when($item['ends_at'] ?? null),
            'server_id' => $server[0],
            'server_name' => $server[1],
            'status_page_state' => $stage,
            'status_page_hidden' => !empty($item['hidden']) ? 1 : 0,
        ];
        if (!$inc) {
            $row = $fields + ['incident_num' => IncidentCenterService::newNumber(), 'status' => $status, 'source' => 'status_page', 'status_page_key' => $key,
                'status_page_seen' => json_encode(self::seenOf($item)),
                'ticket_ids_json' => '[]', 'detected_at' => self::when($item['started_at'] ?? null) ?: ($fields['starts_at'] ?: $now->format('Y-m-d H:i:s')),
                'created_at' => $now, 'updated_at' => $now];
            if ($status === 'Resolved') {
                $row += ['resolved_at' => self::when($item['resolved_at'] ?? null) ?: $now->format('Y-m-d H:i:s'), 'closed_by' => self::PORTAL_ACTOR];
            }
            $id = (int) Capsule::table($T)->insertGetId(IncidentCenterService::existingColumns($row));
            IncidentCenterService::log($id, 'opened', self::PORTAL_ACTOR, 'Written on the Sahdev status page in the Sahdev portal'
                . ($kind !== 'incident' ? ' as ' . strtolower(self::KINDS[$kind]) : '') . '.');
            self::logUpdates($id, $item);
            if ($status !== 'Resolved' && self::fresh($item['updated_at'] ?? null)) {
                $said = '';
                foreach ((array) ($item['updates'] ?? []) as $u) {
                    $said = is_array($u) && trim((string) ($u['message'] ?? '')) !== '' ? trim((string) $u['message']) : $said;
                }
                IncidentCenterService::alert('opened', Capsule::table($T)->where('id', $id)->first(), 0,
                    self::KINDS[$kind] . ' on your status page: ' . $fields['title'], $said !== '' ? $said : $fields['title']);
            }

            return true;
        }
        $up = [];
        foreach ($fields as $col => $value) {
            if ((string) ($inc->$col ?? '') !== (string) $value) {
                $up[$col] = $value;
            }
        }
        // "Being handled" here stays so while the page says it is open; only a change of state moves it.
        $note = '';
        if ($status !== $inc->status && !($status === 'Active' && $inc->status === 'Investigating')) {
            $up['status'] = $status;
            if ($status === 'Resolved') {
                $up += ['resolved_at' => self::when($item['resolved_at'] ?? null) ?: $now->format('Y-m-d H:i:s'), 'closed_by' => self::PORTAL_ACTOR, 'auto_closed' => 0];
            } elseif ($inc->status === 'Resolved') {
                $up += ['resolved_at' => null, 'closed_by' => null];
            }
            $note = "{$inc->status} → {$status}. Changed on the Sahdev status page.";
        }
        if ($up) {
            Capsule::table($T)->where('id', $inc->id)->update(IncidentCenterService::existingColumns($up + ['updated_at' => $now]));
            if ($note !== '') {
                IncidentCenterService::log((int) $inc->id, 'status', self::PORTAL_ACTOR, $note);
            }
        }
        $added = self::logUpdates((int) $inc->id, $item, $inc);
        // The columns were set from the feed, so they are what customers saw: a difference is an edit in the portal.
        $edited = self::edits($inc, $item, ['title' => (string) $inc->title, 'impact' => (string) (array_search($inc->severity, self::SEVERITY_FOR, true) ?: ''),
            'starts_at' => self::when($inc->starts_at ?? null), 'ends_at' => self::when($inc->ends_at ?? null)], true, $added || $note !== '');
        if ($note !== '' && !$added && self::fresh($item['updated_at'] ?? null)) {
            IncidentCenterService::alert('update', $inc, 0, "{$inc->incident_num}: " . (IncidentCenterService::LABELS[$status] ?? $status) . ' on your status page', $fields['title']);
        }

        return $added || $edited || (bool) $up;
    }

    /**
     * 6.9.25: changes made on the status page itself (title, impact, times, servers, hidden) go on the incident's timeline,
     * with an alert when recent and nothing else was alerted. Compared with what this connector last saw or sent
     * (status_page_seen); without that, $guess stands in, and only a $trusted guess is alerted. Keeps the new copy.
     * @return bool whether anything was noted
     */
    private static function edits($inc, array $item, array $guess, bool $trusted, bool $quiet): bool
    {
        $seen = self::seenOf($item);
        $was = self::seen($inc);
        $base = $was + $guess;
        $said = [];
        foreach ($seen as $field => $value) {
            if (array_key_exists($field, $base) && $base[$field] !== $value && !($field === 'impact' && $value === '')) {
                $said[] = self::describe($field, $value);
            }
        }
        $hidden = !empty($item['hidden']) ? 1 : 0;
        $flip = $hidden !== (int) ($inc->status_page_hidden ?? 0);
        if ($flip) {
            $said[] = $hidden ? 'hidden from customers' : 'shown to customers again';
        }
        if ($was !== $seen) {
            Capsule::table(IncidentCenterService::TABLE)->where('id', $inc->id)->update(IncidentCenterService::existingColumns(['status_page_seen' => json_encode($seen)]));
        }
        if (!$said) {
            return false;
        }
        $known = $was !== [] || $trusted;
        IncidentCenterService::log((int) $inc->id, 'status_page', self::PORTAL_ACTOR, ($known ? 'Edited on the Sahdev status page: ' : 'On the Sahdev status page: ') . implode('; ', $said) . '.');
        if (($known || $flip) && !$quiet && self::fresh($item['updated_at'] ?? null)) {
            IncidentCenterService::alert('update', $inc, 0, "{$inc->incident_num}: edited on your status page", ucfirst(implode('; ', $said)) . '.');
        }

        return true;
    }

    /** 6.9.25: what customers see of an item from the feed, as kept in status_page_seen. */
    private static function seenOf(array $item): array
    {
        $keys = array_values(array_filter((array) ($item['components'] ?? []), 'is_string'));
        sort($keys);

        return ['title' => trim((string) ($item['title'] ?? '')), 'impact' => isset(self::IMPACTS[$item['impact'] ?? '']) ? (string) $item['impact'] : '',
            'starts_at' => self::when($item['starts_at'] ?? null), 'ends_at' => self::when($item['ends_at'] ?? null), 'components' => $keys];
    }

    /** 6.9.25: what customers last saw of this incident ([] when not known); its title and impact fill the WHMCS form. */
    public static function seen($inc): array
    {
        $seen = json_decode((string) ($inc->status_page_seen ?? ''), true);

        return is_array($seen) ? $seen : [];
    }

    /** One change in words: title "X", impact Major, starts 8 Dec 2026, 10:00, affects web07. */
    private static function describe(string $field, $value): string
    {
        if ($field === 'title') {
            return 'title "' . $value . '"';
        }
        if ($field === 'impact') {
            return 'impact ' . (self::IMPACTS[$value] ?? $value);
        }
        if ($field === 'starts_at' || $field === 'ends_at') {
            $what = $field === 'starts_at' ? 'start' : 'end';

            return $value !== null ? $what . 's ' . self::showTime((string) $value) : 'no ' . $what . ' time';
        }
        $names = [];
        foreach ((array) $value as $key) {
            $server = preg_match('/^server:(\d+)$/', (string) $key, $m) ? Capsule::table('tblservers')->where('id', (int) $m[1])->value('name') : null;
            $names[] = $server !== null ? (string) $server : (string) $key;
        }

        return $names ? 'affects ' . implode(', ', $names) : 'affects nothing listed';
    }

    /** A stored time as staff read it: 8 Dec 2026, 10:05. */
    private static function showTime(string $at): string
    {
        $t = strtotime($at);

        return $t ? date('j M Y, H:i', $t) : $at;
    }

    /**
     * 6.9.25: the time an update shows on the status page. From the WHMCS form, a local date and time with the
     * browser's offset from UTC in minutes (getTimezoneOffset); from the app, ISO 8601. Empty, or the last two
     * minutes, is now (null). Cloud refuses the same times; this tells staff before anything is sent.
     * @return array{0:?string,1:string} [the time in UTC, ISO 8601, or null; an error for staff, or '']
     */
    public static function postedAt($value, $offset = null): array
    {
        $value = trim((string) $value);
        if ($value === '') {
            return [null, ''];
        }
        if (preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d(:\d\d)?$/', $value) && is_numeric($offset) && abs((int) $offset) <= 840) {
            $t = strtotime($value . ' UTC');
            $t = $t === false ? false : $t + (int) $offset * 60;
        } else {
            $t = strtotime($value);
        }
        $now = Carbon::now()->getTimestamp();
        if ($t === false) {
            return [null, 'Pick a valid time for the update.'];
        }
        if ($t > $now + 120) {
            return [null, 'The time of an update cannot be in the future.'];
        }
        if ($t < $now - 30 * 86400) {
            return [null, 'Pick a time in the last 30 days.'];
        }

        return [$t > $now - 120 ? null : gmdate('Y-m-d\TH:i:s\Z', $t), ''];
    }

    /** True for a time from Cloud less than a day old, or none: reading an old feed again alerts nobody. */
    private static function fresh($value): bool
    {
        $at = self::when($value);

        return $at === null || strtotime($at) > Carbon::now()->subDay()->getTimestamp();
    }

    /**
     * Updates written in the portal go on the timeline once each (by their key); ones posted from WHMCS are already there.
     * With $inc (an item seen before), each new update less than a day old is also an alert to staff.
     * 6.9.25: an update whose words or time were changed in the portal, ours or theirs, goes on the timeline again with
     * the new ones (and an alert when the item changed in the last day). Its last timeline entry carries its key.
     */
    private static function logUpdates(int $id, array $item, $inc = null): bool
    {
        $added = false;
        foreach ((array) ($item['updates'] ?? []) as $u) {
            $ukey = is_array($u) ? (string) ($u['key'] ?? '') : '';
            if ($ukey === '' || strlen($ukey) > 64) {
                continue;
            }
            $words = self::words($u['message'] ?? '');
            $at = self::when($u['posted_at'] ?? null);
            $label = self::stageLabel((string) ($u['status'] ?? ''));
            $portal = ($u['origin'] ?? '') === 'portal';
            $last = Capsule::table(IncidentCenterService::EVENTS)->where('incident_id', $id)->whereIn('kind', ['status_page', 'publish'])->where('ref', $ukey)->orderBy('id', 'desc')->first();
            if (!$last && !$portal) {
                // Posted from WHMCS before 6.9.25 kept its key on the timeline: find that entry by its words.
                $last = self::claim($id, $ukey, $label, $words);
            }
            $shown = $at !== null && abs(strtotime($at) - Carbon::now()->getTimestamp()) > 300 ? ', shown at ' . self::showTime($at) : '';
            if (!$last && $portal) {
                IncidentCenterService::log($id, 'status_page', self::PORTAL_ACTOR, 'Status page update from the portal' . ($label !== '' ? ' (' . $label . $shown . ')' : '') . ': '
                    . $words, null, $ukey, $at !== null ? ['posted_at' => $at] : []);
                $added = true;
                if ($inc && self::fresh($u['posted_at'] ?? null)) {
                    IncidentCenterService::alert('update', $inc, 0, "{$inc->incident_num}: status page update" . ($label !== '' ? " ({$label})" : ''), $words ?: (string) $inc->title);
                }
                continue;
            }
            $meta = $last ? (json_decode((string) ($last->meta_json ?? ''), true) ?: []) : [];
            $sameWords = $last && self::endsWith(self::words($last->body), $words);
            $sameTime = !isset($meta['posted_at']) || $at === null || $meta['posted_at'] === $at;
            if ($sameWords && $sameTime) {
                if (!isset($meta['posted_at']) && $at !== null) {
                    // The first time this update's time is known: kept, so a later change of time shows.
                    Capsule::table(IncidentCenterService::EVENTS)->where('id', $last->id)->update(['meta_json' => json_encode($meta + ['posted_at' => $at])]);
                }
                continue;
            }
            IncidentCenterService::log($id, 'status_page', self::PORTAL_ACTOR, 'Status page update' . ($label !== '' ? ' (' . $label . ')' : '') . ' changed in the portal'
                . ($sameTime ? '' : ', now shown at ' . self::showTime((string) $at)) . ': ' . $words, null, $ukey, $at !== null ? ['posted_at' => $at] : []);
            $added = true;
            // Without an entry of ours to compare with, it may not be an edit: noted, not alerted.
            if ($inc && $last && self::fresh($item['updated_at'] ?? null)) {
                IncidentCenterService::alert('update', $inc, 0, "{$inc->incident_num}: status page update changed" . ($label !== '' ? " ({$label})" : ''), $words ?: (string) $inc->title);
            }
        }

        return $added;
    }

    /** 6.9.25: an update's words as both sides keep them: no CR, trimmed, at most 5000 characters. */
    private static function words($text): string
    {
        return trim(mb_substr(str_replace("\r\n", "\n", (string) $text), 0, 5000));
    }

    private static function endsWith(string $text, string $tail): bool
    {
        return $tail === '' || substr($text, -strlen($tail)) === $tail;
    }

    /** 6.9.25: the oldest WHMCS "published" entry without a key that ends with this update's stage and words, now keyed. */
    private static function claim(int $id, string $ukey, string $label, string $words)
    {
        $tail = ($label !== '' ? ' (' . $label . '): ' : ': ') . $words;
        foreach (Capsule::table(IncidentCenterService::EVENTS)->where('incident_id', $id)->where('kind', 'publish')->whereNull('ref')->orderBy('id')->get() as $e) {
            if (self::endsWith(self::words($e->body), $tail)) {
                Capsule::table(IncidentCenterService::EVENTS)->where('id', $e->id)->update(['ref' => $ukey]);

                return $e;
            }
        }

        return null;
    }

    /** The first "server:N" component that is a WHMCS server: [id, name], else [null, null]. */
    private static function serverOf(array $item): array
    {
        foreach ((array) ($item['components'] ?? []) as $c) {
            if (is_string($c) && preg_match('/^server:(\d+)$/', $c, $m)) {
                $name = Capsule::table('tblservers')->where('id', (int) $m[1])->value('name');

                return $name !== null ? [(int) $m[1], mb_substr((string) $name, 0, 128)] : [null, null];
            }
        }

        return [null, null];
    }

    /** A time from Cloud (ISO 8601) as WHMCS stores times, in the server's time zone; null when missing. */
    private static function when($value): ?string
    {
        $t = is_string($value) && $value !== '' ? strtotime($value) : false;

        return $t ? date('Y-m-d H:i:s', $t) : null;
    }

    /**
     * 6.8.7, when staff turn it on: confirmed incidents on a server go on the status page by themselves, with a plain
     * title and message that name no server, and get a Resolved update when they are resolved here. An incident that
     * was on the page before (taken down, or deleted in the portal) is never posted again by itself.
     * @return array{published:int,resolved:int}
     */
    public static function autoPublish(?CloudClient $client = null): array
    {
        $done = ['published' => 0, 'resolved' => 0];
        $T = IncidentCenterService::TABLE;
        if (!self::autoOn() || !Capsule::schema()->hasColumn($T, 'kind') || !Capsule::schema()->hasColumn($T, 'status_page_state')) {
            return $done;
        }
        $client = $client ?: self::client();
        if (!$client) {
            return $done;
        }
        $serverIncidents = function () use ($T) {
            return Capsule::table($T)->where('server_id', '>', 0)->where('source', '!=', 'status_page')
                ->where(function ($q) { $q->whereNull('kind')->orWhere('kind', 'incident'); })->orderBy('id')->limit(20);
        };
        foreach ($serverIncidents()->whereIn('status', IncidentCenterService::OPEN)->whereNull('status_page_state')->get() as $inc) {
            if (Capsule::table(IncidentCenterService::EVENTS)->where('incident_id', $inc->id)->where('kind', 'publish')->exists()) {
                continue;
            }
            $r = self::publish((int) $inc->id, IncidentCenterService::SYSTEM_ACTOR, ['title' => self::AUTO_TITLE, 'impact' => self::IMPACT_FOR[$inc->severity] ?? 'minor',
                'status' => $inc->status === 'Monitoring' ? 'monitoring' : 'investigating', 'message' => self::AUTO_MESSAGE], $client);
            if (!$r['ok']) {
                return $done; // Cloud said no: the next run tries again.
            }
            $done['published']++;
        }
        foreach ($serverIncidents()->where('status', 'Resolved')->whereNotNull('status_page_state')->whereNotIn('status_page_state', ['resolved', 'completed'])->get() as $inc) {
            $body = ['status' => 'resolved', 'message' => self::AUTO_RESOLVED, 'update_key' => 'u' . substr(sha1('resolved|' . self::AUTO_RESOLVED), 0, 24)];
            $resp = $client->request('PUT', 'status/incidents/' . rawurlencode(self::key($inc)), $body, 20);
            if ($resp['code'] !== 200 || ($resp['json']['status'] ?? '') !== 'success') {
                return $done;
            }
            Capsule::table($T)->where('id', $inc->id)->update(['status_page_state' => 'resolved']);
            IncidentCenterService::log((int) $inc->id, 'publish', IncidentCenterService::SYSTEM_ACTOR, 'Sahdev status page update (Resolved): ' . self::AUTO_RESOLVED);
            $done['resolved']++;
        }

        return $done;
    }

    /** One line for staff about the page itself, from the last sync. HTML-escaped. */
    public static function note(): string
    {
        $state = self::state();
        $portal = '';
        try {
            $base = rtrim(trim((string) Capsule::table('tblsahdevcli_settings')->value('cloud_base_url')), '/');
            $portal = preg_match('#^https?://#i', $base) ? $base . '/portal/status' : '';
        } catch (\Throwable $e) {
        }
        $link = function ($text) use ($portal) {
            return $portal !== '' ? '<a href="' . htmlspecialchars($portal, ENT_QUOTES, 'UTF-8') . '" target="_blank" rel="noopener">' . $text . '</a>' : $text;
        };
        $error = (string) ($state['error'] ?? '');
        if (empty($state['synced_at']) && $error === '') {
            return 'Sahdev sends your servers\' status here with each cron run. Customers see only the servers you make public in the ' . $link('Sahdev portal') . '.';
        }
        if ($error === 'feature_not_in_plan') {
            return 'Your Sahdev plan has no Status page. Add it in the ' . $link('Sahdev portal') . ' (Pro and Agency include it).';
        }
        if ($error === 'not_activated') {
            return 'This WHMCS is not activated in Sahdev Cloud yet. Open the Sahdev Cloud page and activate your license.';
        }
        if (empty($state['enabled'])) {
            return 'Your status page is off. Turn it on in the ' . $link('Sahdev portal') . '.';
        }
        if (empty($state['visible'])) {
            return 'No server is public on your status page yet. Choose them in the ' . $link('Sahdev portal') . '.';
        }
        $url = (string) ($state['url'] ?? '');

        return preg_match('#^https://#i', $url)
            ? 'Customers see it at <a href="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '" target="_blank" rel="noopener">' . htmlspecialchars(preg_replace('#^https://#i', '', $url), ENT_QUOTES, 'UTF-8') . '</a>.'
            : 'Your status page is on.';
    }

    /** Staff-facing text for a refused call. */
    public static function error(array $resp): string
    {
        $json = (array) $resp['json'];
        $code = (string) ($json['code'] ?? '');
        if ($code === 'feature_not_in_plan') {
            return 'Your Sahdev plan has no Status page. Add the Status page add-on in the Sahdev portal (Pro and Agency include it).';
        }
        if ($code === 'not_activated') {
            return 'This WHMCS is not activated in Sahdev Cloud. Open the Sahdev Cloud page and activate your license.';
        }
        if ($resp['code'] === 422) {
            $first = '';
            foreach ((array) ($json['errors'] ?? []) as $messages) {
                $first = (string) (is_array($messages) ? reset($messages) : $messages);
                break;
            }

            return 'Sahdev Cloud did not accept this: ' . ($first !== '' ? $first : (string) ($json['message'] ?? 'invalid input'));
        }
        if ($resp['code'] === 0) {
            return 'Sahdev Cloud is unreachable right now. Nothing was published; try again shortly.';
        }

        return CloudErrorMapper::message((int) $resp['code'], $json);
    }

    public static function client(): ?CloudClient
    {
        return class_exists(CloudClient::class) ? CloudClient::fromSettings() : null;
    }
}
