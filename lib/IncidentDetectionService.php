<?php

namespace SahdevCloud\Lib;

use WHMCS\Database\Capsule;
use Carbon\Carbon;

require_once __DIR__ . '/ModuleLogger.php';
require_once __DIR__ . '/DiagnosticLock.php';
require_once __DIR__ . '/IncidentCenterService.php';
require_once __DIR__ . '/IncidentTickets.php';
require_once __DIR__ . '/IncidentTeam.php';

/**
 * IncidentDetectionService
 *
 * Detects ticket surges and server-wide incidents across incoming tickets
 * in rolling time windows. Generates AI Incident Briefings and Broadcast Templates.
 */
class IncidentDetectionService
{
    /**
     * Run cluster evaluation over recent tickets.
     * Triggered by CronProcessor or manual trigger.
     */
    public static function evaluateClusters(bool $manual = false): array
    {
        // The CronJob and AfterCronJob hooks and CronProcessor all call this in one cron process: run it once.
        static $ranThisProcess = false;
        $result = [
            'tickets_scanned' => 0,
            'clusters_found' => 0,
            'incidents_declared' => 0,
            'active_incidents' => 0,
        ];
        if ($ranThisProcess && !$manual) {
            return $result;
        }
        $ranThisProcess = true;
        if (!DiagnosticLock::acquire('incident-eval')) {
            return $result;
        }

        try {
            if (!Capsule::schema()->hasTable('tblsahdevcli_incidents') || !Capsule::schema()->hasTable('tbltickets')) {
                return $result;
            }
            IncidentCenterService::autoClose();
            // Open incidents nobody leads yet: remind everyone with Incident access.
            try {
                IncidentTeam::remind();
            } catch (\Throwable $e) {
                ModuleLogger::warning('IncidentTeam.remind', $e->getMessage(), null);
            }
            // 6.8.2: each server's status for the Sahdev status page (hidden there until the tenant shows it).
            try {
                if (class_exists(__NAMESPACE__ . '\StatusPageSync')) {
                    StatusPageSync::cron();
                }
            } catch (\Throwable $e) {
                ModuleLogger::warning('StatusPageSync', $e->getMessage(), null);
            }
            // 6.9.0: paid domains not yet right at the registrar (hourly check, daily summary, Cloud mirror).
            try {
                if (class_exists(__NAMESPACE__ . '\DomainWatch')) {
                    DomainWatch::cron();
                }
            } catch (\Throwable $e) {
                ModuleLogger::warning('DomainWatch', $e->getMessage(), null);
            }
            // 6.9.27: account changes: undo closes after 48 hours, and an interrupted change is finished or undone.
            try {
                if (class_exists(__NAMESPACE__ . '\AccountTransaction')) {
                    AccountTransaction::cron();
                }
            } catch (\Throwable $e) {
                ModuleLogger::warning('AccountTransaction', $e->getMessage(), null);
            }
            // 6.9.43: the root helper on each cPanel server is updated once a day when this release ships a newer one.
            try {
                if (class_exists(__NAMESPACE__ . '\HelperInstaller')) {
                    HelperInstaller::cron();
                }
            } catch (\Throwable $e) {
                ModuleLogger::warning('HelperInstaller', $e->getMessage(), null);
            }
            // 6.9.37: changes a customer approved with a PIN start here when they did not start at once; offers end.
            try {
                if (class_exists(__NAMESPACE__ . '\AccountProposals')) {
                    AccountProposals::cron();
                }
            } catch (\Throwable $e) {
                ModuleLogger::warning('AccountProposals', $e->getMessage(), null);
            }

            $settings = Capsule::table('tblsahdevcli_settings')->first();
            if ($settings && empty($settings->incident_detection_enabled)) {
                return $result;
            }

            $windowHours = max(1, min(24, (int) ($settings->incident_window_hours ?? 3)));
            $threshold = max(2, min(50, (int) ($settings->incident_threshold_tickets ?? 3)));
            $factor = max(1.0, min(10.0, (float) ($settings->incident_baseline_factor ?? 2)));
            $newOnly = !isset($settings->incident_new_tickets_only) || !empty($settings->incident_new_tickets_only);
            $ignored = self::idList((string) ($settings->incident_ignore_departments ?? ''));
            $cutoff = Carbon::now()->subHours($windowHours);

            // Tickets in an open status (from WHMCS's own status list) that were opened in the window,
            // or, with "count only new tickets" off, updated in it. Ignored departments never count.
            $inactive = IncidentCenterService::inactiveStatuses();
            $statuses = array_values(array_filter(IncidentCenterService::ticketStatuses(), function ($s) use ($inactive) {
                return !in_array(strtolower($s), $inactive, true);
            }));
            $query = Capsule::table('tbltickets as t')
                ->leftJoin('tblsahdevcli_sentiment as s', 's.ticket_id', '=', 't.id')
                ->whereIn('t.status', $statuses)
                ->where($newOnly ? 't.date' : 't.lastreply', '>=', $cutoff);
            if ($ignored) {
                $query->whereNotIn('t.did', $ignored);
            }
            $tickets = $query->select('t.id', 't.title', 't.userid', 't.service', 's.ai_tags_json')->get();

            $result['tickets_scanned'] = $tickets->count();
            if ($tickets->isEmpty()) {
                return $result;
            }

            // Data aggregation stays local: one row per ticket with its hosting server and AI tags.
            $servers = self::serverIdsFor($tickets->all());
            $rows = [];
            foreach ($tickets as $t) {
                $tags = !empty($t->ai_tags_json) ? json_decode($t->ai_tags_json, true) : [];
                $rows[] = ['id' => (int) $t->id, 'title' => (string) $t->title, 'server_id' => $servers[(int) $t->id] ?? 0, 'tags' => is_array($tags) ? array_values(array_filter($tags, 'is_string')) : []];
            }

            // Clustering and incident wording run on Sahdev Cloud. v2 adds each server's usual ticket count and its latest check.
            $cloud = Cloud\CloudProvider::required((array) $settings);
            $extra = [
                'v' => 2,
                'servers' => (object) self::serverFacts($rows, $threshold, $windowHours, $ignored, $settings),
                'baseline_factor' => $factor,
                'window_hours' => $windowHours,
            ];
            foreach ((array) ($cloud->incidents($rows, $threshold, self::serverNames($rows), $extra)['clusters'] ?? []) as $cluster) {
                $result['clusters_found']++;
                try {
                    if (self::processIncidentCluster((string) $cluster['cluster_key'], array_map('intval', (array) $cluster['ticket_ids']), (array) $cluster['draft'])) {
                        $result['incidents_declared']++;
                    }
                } catch (\Throwable $e) {
                    // One bad cluster must not stop the others.
                    ModuleLogger::warning('IncidentDetection.cluster', $e->getMessage(), null);
                }
            }

            $result['active_incidents'] = Capsule::table('tblsahdevcli_incidents')
                ->whereIn('status', IncidentCenterService::OPEN)
                ->count();

        } catch (\Throwable $e) {
            ModuleLogger::warning('IncidentDetection.evaluate', $e->getMessage(), null);
        } finally {
            DiagnosticLock::release('incident-eval');
        }

        return $result;
    }

    private static function serverNames(array $rows): array
    {
        $ids = array_values(array_unique(array_filter(array_column($rows, 'server_id'))));
        if (!$ids || !Capsule::schema()->hasTable('tblservers')) {
            return [];
        }
        $names = [];
        foreach (Capsule::table('tblservers')->whereIn('id', $ids)->get(['id', 'name']) as $s) {
            $names[(string) $s->id] = (string) $s->name;
        }

        return $names;
    }

    /**
     * Process an identified cluster meeting the incident threshold.
     * $cloudDraft (v6 Cloud mode) carries the incident title, severity and texts built on Sahdev Cloud.
     */
    /**
     * Returns true when a new incident was declared. Tickets stay on an incident once they joined; an incident
     * resolved within the auto-close period is reopened when new tickets arrive, and stays closed when none did.
     */
    private static function processIncidentCluster(string $clusterKey, array $ticketIds, array $draft): bool
    {
        $now = Carbon::now();
        // Ticket counting alone gives a Possible incident; a server check that confirms the problem gives a real one.
        $confirmed = !empty($draft['confirmed_by_check']);
        $openAs = $confirmed ? 'Active' : IncidentCenterService::POSSIBLE;
        // A server-check problem is its own incident: it never takes over a ticket-counting one (whose tickets may be
        // billing questions), and a resolved ticket-counting one never comes back as a server problem. Tickets without a
        // confirmation join the server's open server-check incident first, else its Possible one.
        $hasSource = Capsule::schema()->hasColumn('tblsahdevcli_incidents', 'source');
        $query = Capsule::table('tblsahdevcli_incidents')
            ->where('cluster_key', $clusterKey)
            ->whereIn('status', $confirmed ? IncidentCenterService::OPEN : array_merge(IncidentCenterService::OPEN, [IncidentCenterService::POSSIBLE]));
        if ($hasSource && $confirmed) {
            $query->where('source', 'server_check');
        } elseif ($hasSource) {
            $query->orderByRaw("CASE WHEN source = 'server_check' THEN 0 ELSE 1 END");
        }
        $existing = $query->orderBy('id', 'desc')->first();
        $reopen = false;
        if (!$existing) {
            $query = Capsule::table('tblsahdevcli_incidents')
                ->where('cluster_key', $clusterKey)
                ->where('status', 'Resolved')
                ->where('resolved_at', '>=', $now->copy()->subHours(IncidentCenterService::closingHours()['close']));
            if ($hasSource && $confirmed) {
                $query->where('source', 'server_check');
            } elseif ($hasSource) {
                $query->where('source', '!=', 'server_check');
            }
            $existing = $query->orderBy('id', 'desc')->first();
            if ($existing && IncidentCenterService::wasDismissed((int) $existing->id)) {
                $existing = null;
            }
            $reopen = (bool) $existing;
        }

        if ($existing) {
            $known = IncidentCenterService::ticketIds($existing);
            // A ticket staff marked "not related" is never added back by the grouping.
            $added = array_values(array_diff($ticketIds, $known, IncidentTickets::removedIds((int) $existing->id)));
            if (!$added) {
                if (!$reopen) {
                    Capsule::table('tblsahdevcli_incidents')->where('id', $existing->id)->update(['updated_at' => $now]);
                }
                return false;
            }
            $up = ['ticket_ids_json' => json_encode(array_values(array_merge($known, $added))), 'updated_at' => $now];
            if (Capsule::schema()->hasColumn('tblsahdevcli_incidents', 'last_ticket_at')) {
                $up['last_ticket_at'] = $now;
            }
            if ($reopen) {
                $up += ['status' => $openAs, 'resolved_at' => null, 'closed_by' => null, 'auto_closed' => 0];
            }
            Capsule::table('tblsahdevcli_incidents')->where('id', $existing->id)->update(IncidentCenterService::existingColumns($up));
            foreach ($added as $tid) {
                IncidentTickets::put((int) $existing->id, (int) $tid, 'linked', 'cluster', 'Grouped with other tickets on the same server or topic', IncidentCenterService::SYSTEM_ACTOR);
            }
            if ($reopen) {
                IncidentCenterService::log((int) $existing->id, 'status', IncidentCenterService::SYSTEM_ACTOR, "Resolved → {$openAs}. Reopened: new tickets arrived.");
            }
            IncidentCenterService::log((int) $existing->id, 'tickets_added', IncidentCenterService::SYSTEM_ACTOR, count($added) . ' new ticket(s) joined.', null, null, ['ticket_ids' => $added]);
            return false;
        }

        // Declare new incident with the draft Sahdev Cloud wrote (title, severity, summary, plan, broadcast).
        $ticketIdsJson = json_encode(array_values($ticketIds));
        $title = (string) ($draft['title'] ?? 'Service Surge Detected (' . count($ticketIds) . ' tickets)');
        $severity = (string) ($draft['severity'] ?? 'High');
        $serverId = $draft['server_id'] ?? null;
        $serverName = $draft['server_name'] ?? null;
        $summary = (string) ($draft['root_cause_summary'] ?? '');
        $actionPlan = (string) ($draft['action_plan'] ?? '');
        $broadcast = (string) ($draft['broadcast_template'] ?? '');
        $row = [
            'title' => $title,
            'severity' => $severity,
            'status' => $openAs,
            'source' => $confirmed ? 'server_check' : 'tickets',
            'server_id' => $serverId,
            'server_name' => $serverName,
            'cluster_key' => $clusterKey,
            'root_cause_summary' => $summary,
            'action_plan' => $actionPlan,
            'broadcast_template' => $broadcast,
            'ticket_ids_json' => $ticketIdsJson,
            'detected_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ];
        if (Capsule::schema()->hasColumn('tblsahdevcli_incidents', 'last_ticket_at')) {
            $row['last_ticket_at'] = $now;
        }
        // incident_num is unique: a random suffix, with a fresh one on the rare duplicate.
        for ($try = 1; ; $try++) {
            $row['incident_num'] = 'INC-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));
            if (Capsule::table('tblsahdevcli_incidents')->where('incident_num', $row['incident_num'])->exists() && $try < 5) {
                continue;
            }
            $id = (int) Capsule::table('tblsahdevcli_incidents')->insertGetId(IncidentCenterService::existingColumns($row));
            break;
        }
        IncidentCenterService::log($id, 'opened', IncidentCenterService::SYSTEM_ACTOR, ($confirmed ? '' : 'Possible incident from ticket counting: ') . $title, null, null, ['ticket_ids' => array_values($ticketIds)]);
        foreach ($ticketIds as $tid) {
            IncidentTickets::put($id, (int) $tid, 'linked', 'cluster', 'Grouped with other tickets on the same server or topic', IncidentCenterService::SYSTEM_ACTOR);
        }
        // 6.9.21: staff hear of every new incident, a Possible one too, since someone must confirm or dismiss it.
        IncidentCenterService::alert('opened', Capsule::table('tblsahdevcli_incidents')->where('id', $id)->first(), 0,
            ($confirmed ? 'New incident: ' : 'Possible incident, needs review: ') . $title, $summary !== '' ? $summary : count($ticketIds) . ' ticket(s) grouped.');

        return true;
    }

    /**
     * The open, confirmed incident this ticket belongs to (never a Possible one). With $forAi, only one staff
     * shared with the AI ("Let AI mention it"); text for the AI must use $forAi = true.
     */
    public static function getActiveIncidentForTicket(int $ticketId, bool $forAi = false): ?array
    {
        if ($ticketId <= 0 || !Capsule::schema()->hasTable('tblsahdevcli_incidents')) {
            return null;
        }
        if ($forAi && !Capsule::schema()->hasColumn('tblsahdevcli_incidents', 'share_with_ai')) {
            return null;
        }

        $query = Capsule::table('tblsahdevcli_incidents')
            ->whereIn('status', IncidentCenterService::OPEN)
            ->orderBy('id', 'desc');
        if ($forAi) {
            $query->where('share_with_ai', 1);
        }
        $incidents = $query->get();

        foreach ($incidents as $inc) {
            $ids = !empty($inc->ticket_ids_json) ? json_decode($inc->ticket_ids_json, true) : [];
            if (is_array($ids) && in_array($ticketId, $ids)) {
                return (array) $inc;
            }
        }

        return null;
    }

    /**
     * Get all currently active incidents.
     */
    public static function getActiveIncidents(): array
    {
        if (!Capsule::schema()->hasTable('tblsahdevcli_incidents')) {
            return [];
        }

        return Capsule::table('tblsahdevcli_incidents')
            ->whereIn('status', ['Active', 'Investigating', 'Monitoring'])
            ->orderBy('id', 'desc')
            ->get()
            ->map(function ($row) {
                $r = (array) $row;
                $r['ticket_count'] = count(!empty($row->ticket_ids_json) ? json_decode($row->ticket_ids_json, true) : []);
                return $r;
            })
            ->toArray();
    }

    /** A failed login to the server's panel says nothing about whether the server works. */
    /** A failed panel login or missing credentials: the server's state is unknown, not down (MonitorEngine too). */
    const LOGIN_ERROR = '/credential|authenticat|api token|password|unauthori[sz]ed|forbidden|HTTP error 40[13]/i';

    /**
     * The server each ticket is about, keyed by ticket id: the server of the service the ticket names, or else the
     * client's only active server. A client with services on several servers gives 0 (unknown), so one ticket cannot
     * point at the wrong server.
     */
    private static function serverIdsFor(array $tickets): array
    {
        $out = [];
        $hostIds = [];
        $userIds = [];
        foreach ($tickets as $t) {
            $out[(int) $t->id] = 0;
            if (preg_match('/^S([0-9]+)$/i', (string) ($t->service ?? ''), $m)) {
                $hostIds[] = (int) $m[1];
            }
            if ((int) ($t->userid ?? 0) > 0) {
                $userIds[] = (int) $t->userid;
            }
        }
        if (!$out || !Capsule::schema()->hasTable('tblhosting')) {
            return $out;
        }
        $byHost = [];
        foreach (array_chunk(array_values(array_unique($hostIds)), 1000) as $chunk) {
            foreach (Capsule::table('tblhosting')->whereIn('id', $chunk)->get(['id', 'server']) as $h) {
                $byHost[(int) $h->id] = (int) $h->server;
            }
        }
        $byUser = [];
        foreach (array_chunk(array_values(array_unique($userIds)), 1000) as $chunk) {
            $hosting = Capsule::table('tblhosting')->whereIn('userid', $chunk)->whereIn('domainstatus', ['Active', 'Suspended'])
                ->where('server', '>', 0)->get(['userid', 'server']);
            foreach ($hosting as $h) {
                $byUser[(int) $h->userid][(int) $h->server] = true;
            }
        }
        foreach ($tickets as $t) {
            $sid = preg_match('/^S([0-9]+)$/i', (string) ($t->service ?? ''), $m) ? ($byHost[(int) $m[1]] ?? 0) : 0;
            if ($sid <= 0) {
                $own = $byUser[(int) ($t->userid ?? 0)] ?? [];
                $sid = count($own) === 1 ? (int) key($own) : 0;
            }
            $out[(int) $t->id] = $sid;
        }

        return $out;
    }

    /**
     * What Sahdev Cloud needs per server in this window, keyed by server id: the usual ticket count (only for servers
     * that reach the threshold, the only ones where it can matter) and the latest server check.
     */
    private static function serverFacts(array $rows, int $threshold, int $windowHours, array $ignored, $settings): array
    {
        $counts = array_count_values(array_filter(array_column($rows, 'server_id')));
        $busy = array_keys(array_filter($counts, function ($n) use ($threshold) {
            return $n >= $threshold;
        }));
        $facts = [];
        foreach (self::baselines($busy, $windowHours, $ignored) as $sid => $baseline) {
            $facts[(string) $sid] = ['baseline' => $baseline];
        }
        foreach (self::serverChecks(array_keys($counts), $settings) as $sid => $check) {
            $facts[(string) $sid] = ($facts[(string) $sid] ?? []) + $check;
        }

        return $facts;
    }

    /**
     * Average new tickets per window on each server over the 14 days before this window, with the same department
     * filter and server guess. Counts every status: most of those tickets are closed by now.
     */
    private static function baselines(array $serverIds, int $windowHours, array $ignored): array
    {
        if (!$serverIds || !Capsule::schema()->hasTable('tblhosting')) {
            return [];
        }
        $end = Carbon::now()->subHours($windowHours);
        $start = $end->copy()->subDays(14);
        $out = array_fill_keys($serverIds, 0.0);
        $users = Capsule::table('tblhosting')->whereIn('server', $serverIds)->whereIn('domainstatus', ['Active', 'Suspended'])
            ->distinct()->pluck('userid')->all();
        $counts = [];
        foreach (array_chunk(array_values(array_unique(array_map('intval', $users))), 1000) as $chunk) {
            $q = Capsule::table('tbltickets')->whereIn('userid', $chunk)->where('date', '>=', $start)->where('date', '<', $end);
            if ($ignored) {
                $q->whereNotIn('did', $ignored);
            }
            foreach (self::serverIdsFor($q->limit(20000)->get(['id', 'userid', 'service'])->all()) as $sid) {
                if (isset($out[$sid])) {
                    $counts[$sid] = ($counts[$sid] ?? 0) + 1;
                }
            }
        }
        $windows = (14 * 24) / $windowHours;
        foreach ($counts as $sid => $n) {
            $out[$sid] = round($n / $windows, 2);
        }

        return $out;
    }

    /**
     * The latest server check per server, keyed by server id: down (not reachable) and the problems it flagged.
     * Left out: telemetry switched off, a server whose monitoring is off, a check older than three poll intervals
     * (at least an hour), and a failed panel login (wrong or missing credentials).
     */
    private static function serverChecks(array $serverIds, $settings): array
    {
        if (!$serverIds || ($settings && isset($settings->telemetry_enabled) && empty($settings->telemetry_enabled))
            || !Capsule::schema()->hasTable('tblsahdevcli_server_telemetry')) {
            return [];
        }
        $fresh = Carbon::now()->subMinutes(max(60, 3 * max(1, (int) ($settings->telemetry_poll_interval_mins ?? 15))));
        $out = [];
        foreach (Capsule::table('tblsahdevcli_server_telemetry')->whereIn('server_id', $serverIds)->get() as $r) {
            $error = trim((string) $r->reachability_error);
            if ((isset($r->is_monitored) && (int) $r->is_monitored === 0) || empty($r->last_polled_at)
                || Carbon::parse($r->last_polled_at)->lessThan($fresh) || preg_match(self::LOGIN_ERROR, $error)) {
                continue;
            }
            $down = !(int) $r->is_reachable;
            $stats = json_decode((string) $r->server_stats_json, true);
            $outages = [];
            foreach ((array) ($stats['flagged_service_outages'] ?? []) as $o) {
                $o = is_string($o) ? trim($o) : '';
                // "unreachable" repeats the down line
                if ($o !== '' && !preg_match(self::LOGIN_ERROR, $o) && !($down && stripos($o, 'unreachable') !== false)) {
                    $outages[] = mb_substr($o, 0, 250);
                }
            }
            $check = $down ? ['down' => true, 'error' => mb_substr($error, 0, 250)] : [];
            if ($outages) {
                $check['outages'] = array_slice($outages, 0, 20);
            }
            if ($check) {
                $out[(string) (int) $r->server_id] = $check;
            }
        }

        return $out;
    }

    /** "3, 5;7" → [3, 5, 7]. */
    private static function idList(string $list): array
    {
        return array_values(array_unique(array_filter(array_map('intval', preg_split('/[\s,;]+/', $list)), function ($id) {
            return $id > 0;
        })));
    }
}
