<?php
namespace SahdevCloud\Lib;
use WHMCS\Database\Capsule;

/**
 * Optional, read-only Case Timeline sources. Each method selects an explicit column
 * allowlist and fails closed (returns empty) so one unavailable source never hides others.
 */
class CaseTimelineSources
{
    /** Only workflow changes; anything mentioning notes is skipped even if it matches. */
    const STATUS_PATTERN = '/\b(status|priority|urgency|department|assign\w*|flag\w*|closed|re-?opened|merged)\b/i';

    public static function statusLog(int $ticketId, int $limit): array
    {
        $events = [];
        try {
            if ($ticketId < 1 || !Capsule::schema()->hasTable('tblticketlog')) return [];
            foreach (Capsule::table('tblticketlog')->where('tid', $ticketId)->orderBy('date', 'desc')->orderBy('id', 'desc')->limit(max(1, $limit))->get(['id', 'date', 'action']) as $r) {
                $action = trim(CaseTimeline::clean((string)$r->action));
                if ($action === '' || preg_match('/\bnotes?\b/i', $action) || !preg_match(self::STATUS_PATTERN, $action)) continue;
                $action = mb_strimwidth($action, 0, 200, '…');
                $events[] = ['at'=>$r->date, 'source'=>'WHMCS ticket log', 'kind'=>'status', 'status'=>'changed', 'title'=>self::statusTitle($action), 'summary'=>$action, 'highlights'=>[$action]];
            }
        } catch (\Throwable $e) { return []; }
        return $events;
    }

    private static function statusTitle(string $action): string
    {
        foreach (['/\bre-?opened\b/i'=>'Ticket reopened', '/\bclosed\b/i'=>'Ticket closed', '/\bmerged\b/i'=>'Ticket merged', '/\bdepartment\b/i'=>'Department change', '/\b(priority|urgency)\b/i'=>'Priority change', '/\b(assign\w*|flag\w*)\b/i'=>'Assignment change'] as $pattern => $title) {
            if (preg_match($pattern, $action)) return $title;
        }
        return 'Status change';
    }

    /** Cached Sahdev telemetry only; never polls a server and never returns account lists. */
    public static function serverHealth(int $serverId): array
    {
        try {
            if ($serverId < 1 || !Capsule::schema()->hasTable('tblsahdevcli_server_telemetry')) return [];
            $r = Capsule::table('tblsahdevcli_server_telemetry')->where('server_id', $serverId)->first(['server_load', 'is_reachable', 'reachability_error', 'server_stats_json', 'last_polled_at']);
            if (!$r) return [];
            $stats = json_decode((string)$r->server_stats_json, true);
            $list = static function ($items) {
                $out = [];
                foreach (is_array($items) ? array_slice($items, 0, 5) : [] as $item) if (is_scalar($item) && trim((string)$item) !== '') $out[] = mb_strimwidth(CaseTimeline::clean((string)$item), 0, 160, '…');
                return $out;
            };
            return ['reachable'=>(bool)$r->is_reachable, 'load'=>(string)$r->server_load, 'error'=>mb_strimwidth(CaseTimeline::clean((string)$r->reachability_error), 0, 200, '…'),
                'outages'=>$list($stats['flagged_service_outages'] ?? []), 'warnings'=>$list($stats['flagged_system_warnings'] ?? []), 'last_polled_at'=>(string)$r->last_polled_at];
        } catch (\Throwable $e) { return []; }
    }

    /** Active Sahdev incidents whose ticket list contains this ticket. */
    public static function incidents(int $ticketId): array
    {
        $out = [];
        try {
            if ($ticketId < 1 || !Capsule::schema()->hasTable('tblsahdevcli_incidents')) return [];
            $cols = ['incident_num', 'title', 'severity', 'status', 'ticket_ids_json', 'detected_at'];
            if (Capsule::schema()->hasColumn('tblsahdevcli_incidents', 'share_with_ai')) $cols[] = 'share_with_ai';
            foreach (Capsule::table('tblsahdevcli_incidents')->whereIn('status', ['Active', 'Investigating', 'Monitoring'])->orderBy('id', 'desc')->limit(50)->get($cols) as $r) {
                $ids = json_decode((string)$r->ticket_ids_json, true);
                if (!is_array($ids) || !in_array($ticketId, array_map('intval', $ids), true)) continue;
                // 'shared': staff let the AI mention it; CaseTimeline::promptBlock() drops the others.
                $out[] = ['number'=>(string)$r->incident_num, 'title'=>mb_strimwidth(CaseTimeline::clean((string)$r->title), 0, 200, '…'), 'severity'=>(string)$r->severity, 'status'=>(string)$r->status, 'tickets'=>count($ids), 'detected_at'=>(string)$r->detected_at, 'shared'=>!empty($r->share_with_ai)];
                if (count($out) >= 3) break;
            }
        } catch (\Throwable $e) { return []; }
        return $out;
    }

    /** Same client's other non-closed tickets: metadata only, never message bodies. */
    public static function relatedTickets(int $userId, int $ticketId, int $days): array
    {
        $out = [];
        try {
            if ($userId < 1) return [];
            foreach (Capsule::table('tbltickets')->where('userid', $userId)->where('id', '!=', $ticketId)->where('status', '!=', 'Closed')->where('date', '>=', date('Y-m-d H:i:s', time() - max(1, min(90, $days)) * 86400))->orderBy('date', 'desc')->limit(5)->get(['id', 'tid', 'title', 'status', 'date']) as $r) {
                $out[] = ['id'=>(int)$r->id, 'ticket'=>(string)$r->tid, 'subject'=>mb_strimwidth(CaseTimeline::clean((string)$r->title), 0, 160, '…'), 'status'=>(string)$r->status, 'opened'=>(string)$r->date];
            }
        } catch (\Throwable $e) { return []; }
        return $out;
    }
}
