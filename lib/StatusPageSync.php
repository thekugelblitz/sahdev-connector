<?php

namespace SahdevCloud\Lib;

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
 * - Staff publish, update and take down incident notices from the incident page. Nothing reaches customers without
 *   a staff click.
 */
class StatusPageSync
{
    /** tbladdonmodules setting holding what the last sync learned (JSON). */
    const STATE_KEY = 'status_page_state';
    const IMPACTS = ['none' => 'No impact', 'minor' => 'Minor', 'major' => 'Major', 'critical' => 'Critical'];
    const STATUSES = ['investigating' => 'Investigating', 'identified' => 'Identified', 'monitoring' => 'Monitoring', 'resolved' => 'Resolved'];
    const IMPACT_FOR = ['Critical' => 'critical', 'High' => 'major', 'Medium' => 'minor', 'Low' => 'minor'];
    const RANK = ['operational' => 0, 'degraded' => 1, 'partial_outage' => 2, 'major_outage' => 3];
    /** After "no Status page in your plan" or "not activated", wait this long before asking again. */
    const BACKOFF_SECONDS = 21600;
    const NOT_CONNECTED = 'Sahdev Cloud is not connected. Open Addons > Sahdev Cloud Connector > Sahdev Cloud and activate your license.';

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

    /** The cron step: send every server's status, and read the page's address now and then. */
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
     * Incident Center's server column (IncidentServersPage::summary), plus open incidents on that server.
     * @return array<int,array{key:string,name:string,status:string}>
     */
    public static function components(): array
    {
        try {
            if (class_exists(__NAMESPACE__ . '\ServerTelemetryService')) {
                ServerTelemetryService::ensureSchema();
            }
            $servers = Capsule::table('tblservers as s')
                ->leftJoin('tblsahdevcli_server_telemetry as st', 's.id', '=', 'st.server_id')
                ->where('s.disabled', 0)
                ->get(['s.id as server_id', 's.name as server_name', 's.type as server_type', 'st.server_role', 'st.is_monitored', 'st.server_load',
                    'st.is_reachable', 'st.accounts_data_json', 'st.server_stats_json', 'st.last_polled_at'])
                ->all();
        } catch (\Throwable $e) {
            return [];
        }
        $open = [];
        foreach (Capsule::table(IncidentCenterService::TABLE)->whereIn('status', ['Active', 'Investigating', 'Monitoring'])->where('server_id', '>', 0)->get(['server_id', 'status', 'severity']) as $inc) {
            $status = $inc->status === 'Monitoring' ? 'degraded' : ($inc->severity === 'Critical' ? 'major_outage' : 'partial_outage');
            $sid = (int) $inc->server_id;
            $open[$sid] = self::worse($open[$sid] ?? 'operational', $status);
        }
        $out = [];
        foreach (IncidentServersPage::summary($servers) as $row) {
            if ($row['state'] === 'off') {
                continue; // Paused, or never checked: Sahdev does not know its status.
            }
            $status = ['ok' => 'operational', 'warn' => 'degraded', 'bad' => $row['text'] === 'Offline' ? 'major_outage' : 'partial_outage'][$row['state']];
            $out[] = ['key' => 'server:' . $row['id'], 'name' => mb_substr($row['name'], 0, 120), 'status' => self::worse($status, $open[$row['id']] ?? 'operational')];
        }

        return array_slice($out, 0, 200);
    }

    private static function worse(string $a, string $b): string
    {
        return self::RANK[$b] > self::RANK[$a] ? $b : $a;
    }

    /**
     * Publish the incident on the Sahdev status page, or post an update to it. Staff write every word.
     * @return array{ok:bool,message:string}
     */
    public static function publish(int $id, string $actor, array $in, ?CloudClient $client = null): array
    {
        $inc = Capsule::table(IncidentCenterService::TABLE)->where('id', $id)->first();
        if (!$inc || $inc->status === IncidentCenterService::POSSIBLE) {
            return ['ok' => false, 'message' => $inc ? 'Confirm the incident before telling customers.' : 'Incident not found.'];
        }
        $title = trim(mb_substr((string) ($in['title'] ?? ''), 0, 200));
        $message = trim(mb_substr(str_replace("\r\n", "\n", (string) ($in['message'] ?? '')), 0, 5000));
        $impact = isset(self::IMPACTS[$in['impact'] ?? '']) ? (string) $in['impact'] : 'minor';
        $status = isset(self::STATUSES[$in['status'] ?? '']) ? (string) $in['status'] : 'investigating';
        if ($title === '' || $message === '') {
            return ['ok' => false, 'message' => 'Write a title and a message for customers.'];
        }
        $client = $client ?: self::client();
        if (!$client) {
            return ['ok' => false, 'message' => self::NOT_CONNECTED];
        }
        $first = empty($inc->status_page_state);
        // The same status and text twice is one update: a double click or a retry adds nothing.
        $body = ['title' => $title, 'impact' => $impact, 'status' => $status, 'message' => $message, 'update_key' => 'u' . substr(sha1($status . '|' . $message), 0, 24)];
        if ((int) $inc->server_id > 0) {
            $body['components'] = ['server:' . (int) $inc->server_id];
        }
        if ($first && ($started = strtotime((string) $inc->detected_at))) {
            $body['started_at'] = gmdate('Y-m-d\TH:i:s\Z', min($started, time()));
        }
        $resp = $client->request('PUT', 'status/incidents/' . rawurlencode((string) $inc->incident_num), $body, 20);
        if ($resp['code'] !== 200 || ($resp['json']['status'] ?? '') !== 'success') {
            return ['ok' => false, 'message' => self::error($resp)];
        }
        Capsule::table(IncidentCenterService::TABLE)->where('id', $id)->update(IncidentCenterService::existingColumns(['status_page_state' => $status]));
        $url = (string) ($resp['json']['incident']['url'] ?? '');
        IncidentCenterService::log($id, 'publish', $actor, ($first ? 'Published on the Sahdev status page' : 'Sahdev status page update') . ' (' . self::STATUSES[$status] . '): ' . $message,
            null, null, $url !== '' ? ['url' => $url] : []);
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
        $resp = $client->request('DELETE', 'status/incidents/' . rawurlencode((string) $inc->incident_num), null, 20);
        $gone = $resp['code'] === 404 && ($resp['json']['code'] ?? '') === 'incident_not_found';
        if (!$gone && ($resp['code'] !== 200 || ($resp['json']['status'] ?? '') !== 'success')) {
            return ['ok' => false, 'message' => self::error($resp)];
        }
        Capsule::table(IncidentCenterService::TABLE)->where('id', $id)->update(IncidentCenterService::existingColumns(['status_page_state' => null]));
        IncidentCenterService::log($id, 'publish', $actor, 'Taken down from the Sahdev status page.');

        return ['ok' => true, 'message' => 'Taken down from your Sahdev status page.'];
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
    private static function error(array $resp): string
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

    private static function client(): ?CloudClient
    {
        return class_exists(CloudClient::class) ? CloudClient::fromSettings() : null;
    }
}
