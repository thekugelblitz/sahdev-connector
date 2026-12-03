<?php

namespace SahdevCloud\Lib;

use WHMCS\Database\Capsule;
use Carbon\Carbon;

require_once __DIR__ . '/ModuleLogger.php';
require_once __DIR__ . '/DiagnosticLock.php';
require_once __DIR__ . '/IncidentCenterService.php';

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

            $settings = Capsule::table('tblsahdevcli_settings')->first();
            if ($settings && empty($settings->incident_detection_enabled)) {
                return $result;
            }

            $windowHours = max(1, min(24, (int) ($settings->incident_window_hours ?? 3)));
            $threshold = max(2, min(50, (int) ($settings->incident_threshold_tickets ?? 3)));
            $cutoff = Carbon::now()->subHours($windowHours);

            // Fetch open tickets created or updated in window
            $tickets = Capsule::table('tbltickets as t')
                ->leftJoin('tblsahdevcli_sentiment as s', 's.ticket_id', '=', 't.id')
                ->whereIn('t.status', ['Customer-Reply', 'Awaiting Reply', 'Open', 'In Progress'])
                ->where('t.lastreply', '>=', $cutoff)
                ->select(
                    't.id',
                    't.tid',
                    't.title',
                    't.did',
                    't.userid',
                    't.service',
                    't.lastreply',
                    's.ai_tags_json',
                    's.urgency',
                    's.label as sentiment_label'
                )
                ->get();

            $result['tickets_scanned'] = $tickets->count();
            if ($tickets->isEmpty()) {
                return $result;
            }

            // Data aggregation stays local: one row per ticket with its hosting server and AI tags.
            $rows = [];
            foreach ($tickets as $t) {
                $tags = !empty($t->ai_tags_json) ? json_decode($t->ai_tags_json, true) : [];
                $rows[] = ['id' => (int) $t->id, 'title' => (string) $t->title, 'server_id' => self::resolveTicketServerId($t), 'tags' => is_array($tags) ? array_values(array_filter($tags, 'is_string')) : []];
            }

            // Clustering and incident wording run on Sahdev Cloud.
            $cloud = Cloud\CloudProvider::required((array) $settings);
            foreach ((array) ($cloud->incidents($rows, $threshold, self::serverNames($rows))['clusters'] ?? []) as $cluster) {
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
        $existing = Capsule::table('tblsahdevcli_incidents')
            ->where('cluster_key', $clusterKey)
            ->whereIn('status', IncidentCenterService::OPEN)
            ->orderBy('id', 'desc')
            ->first();
        $reopen = false;
        if (!$existing) {
            $existing = Capsule::table('tblsahdevcli_incidents')
                ->where('cluster_key', $clusterKey)
                ->where('status', 'Resolved')
                ->where('resolved_at', '>=', $now->copy()->subHours(IncidentCenterService::closingHours()['close']))
                ->orderBy('id', 'desc')
                ->first();
            $reopen = (bool) $existing;
        }

        if ($existing) {
            $known = IncidentCenterService::ticketIds($existing);
            $added = array_values(array_diff($ticketIds, $known));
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
                $up += ['status' => 'Active', 'resolved_at' => null, 'closed_by' => null, 'auto_closed' => 0];
            }
            Capsule::table('tblsahdevcli_incidents')->where('id', $existing->id)->update(IncidentCenterService::existingColumns($up));
            if ($reopen) {
                IncidentCenterService::log((int) $existing->id, 'status', IncidentCenterService::SYSTEM_ACTOR, 'Resolved → Active. Reopened: new tickets arrived.');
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
            'status' => 'Active',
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
            $id = (int) Capsule::table('tblsahdevcli_incidents')->insertGetId($row);
            break;
        }
        IncidentCenterService::log($id, 'opened', IncidentCenterService::SYSTEM_ACTOR, $title, null, null, ['ticket_ids' => array_values($ticketIds)]);

        return true;
    }

    /**
     * Check if a ticket is part of an active incident.
     */
    public static function getActiveIncidentForTicket(int $ticketId): ?array
    {
        if ($ticketId <= 0 || !Capsule::schema()->hasTable('tblsahdevcli_incidents')) {
            return null;
        }

        $incidents = Capsule::table('tblsahdevcli_incidents')
            ->whereIn('status', ['Active', 'Investigating', 'Monitoring'])
            ->orderBy('id', 'desc')
            ->get();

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

    /**
     * Resolve hosting server ID for a ticket.
     */
    private static function resolveTicketServerId(\stdClass $ticket): int
    {
        $userId = (int) ($ticket->userid ?? 0);
        $service = (string) ($ticket->service ?? '');

        if ($userId <= 0 || !Capsule::schema()->hasTable('tblhosting')) {
            return 0;
        }

        // If specific hosting service selected
        if (preg_match('/^S([0-9]+)$/i', $service, $m)) {
            $hostId = (int) $m[1];
            $srv = Capsule::table('tblhosting')->where('id', $hostId)->value('server');
            if ($srv) return (int) $srv;
        }

        // Fallback: Check primary active hosting server for client
        $srv = Capsule::table('tblhosting')
            ->where('userid', $userId)
            ->whereIn('domainstatus', ['Active', 'Suspended'])
            ->orderBy('id', 'desc')
            ->value('server');

        return $srv ? (int) $srv : 0;
    }
}
