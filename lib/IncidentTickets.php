<?php

namespace SahdevCloud\Lib;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

use WHMCS\Database\Capsule;
use Carbon\Carbon;

require_once __DIR__ . '/IncidentCenterService.php';
require_once __DIR__ . '/MonitorRules.php';

/**
 * The tickets of an incident, each with how sure the link is and why (tblsahdevcli_incident_tickets).
 * States: linked (part of the incident), suggested ("maybe related", waiting for staff), removed (staff said not
 * related: never linked again automatically). ticket_ids_json on the incident always equals the linked tickets, so
 * broadcast, the AI gate, the ticket banner and Cloud's grouping keep working.
 *
 * For a server problem (MonitorEngine), matchServerProblem() looks at open tickets since the problem started from clients on that
 * server: strong = the ticket names a service on that server and talks about the problem; likely = the client's only
 * server is that one and it talks about the problem; weak = on that server, other topic (suggested only).
 */
class IncidentTickets
{
    const TABLE = 'tblsahdevcli_incident_tickets';
    const CONFIDENCE = ['strong' => 'Strong match', 'likely' => 'Likely match', 'weak' => 'Maybe related', 'staff' => 'Added by staff', 'cluster' => 'Ticket surge'];

    /** Words a ticket uses when it is about this kind of problem (whole words, any case; AI tags are read the same way). */
    const TOPICS = [
        'disk' => ['disk', 'space', 'quota', 'full', 'storage', 'inode', 'inodes', 'upload', 'write', 'writable'],
        'load' => ['slow', 'slowly', 'load', 'lag', 'timeout', 'timed out', '503', '504', 'resource', 'resources', 'cpu'],
        'memory' => ['slow', 'memory', 'ram', 'out of memory', 'timeout', '503', '504', 'resource'],
        'swap' => ['slow', 'memory', 'swap', 'timeout'],
        'reachable' => ['down', 'offline', 'unreachable', 'not reachable', 'not loading', 'not working', 'timeout', 'timed out', 'cannot access', "can't access", 'connection', 'connect'],
        'web' => ['website', 'site', 'down', 'not loading', 'not working', 'error', '500', '502', '503', '504', 'internal server error', 'slow', 'wordpress'],
        'database' => ['mysql', 'mariadb', 'database', 'db', 'sql', 'phpmyadmin', 'error establishing'],
        'mail' => ['email', 'e-mail', 'mail', 'emails', 'smtp', 'imap', 'pop3', 'bounce', 'bounced', 'webmail', 'roundcube', 'outlook', 'not receiving', 'not sending'],
        'dns' => ['dns', 'nameserver', 'nameservers', 'not resolving', 'resolve', 'propagation'],
        'ftp' => ['ftp', 'sftp', 'filezilla'],
        'panel' => ['cpanel', 'whm', 'panel', 'login', "can't login", 'cannot login'],
        'security' => ['blocked', 'firewall', 'banned', 'brute', 'imunify', 'csf'],
        'system' => ['ssh', 'cron', 'server'],
    ];

    /** Billing and sales questions never join a server problem (same idea as Sahdev Cloud's grouping). */
    const MONEY = '/\b(billing|bills?|invoices?|payments?|pay|paid|refunds?|balance|credits?|charged?|charges|renewals?|renew|pricing|prices?|quotes?|discounts?|coupons?|cancel\w*|sales|presales)\b/i';

    /** @return list<object> the incident's ticket rows (linked and suggested; removed too when $withRemoved) */
    public static function rows(int $incidentId, bool $withRemoved = false): array
    {
        try {
            $q = Capsule::table(self::TABLE)->where('incident_id', $incidentId);
            if (!$withRemoved) {
                $q->where('state', '!=', 'removed');
            }

            $rows = $q->orderByRaw("CASE state WHEN 'linked' THEN 0 WHEN 'suggested' THEN 1 ELSE 2 END")->orderBy('id')->get()->all();
            // A ticket only in ticket_ids_json (written before 6.5 or by an older path) still shows as linked.
            $known = array_map(function ($r) { return (int) $r->ticket_id; }, $rows);
            $inc = Capsule::table(IncidentCenterService::TABLE)->where('id', $incidentId)->first(['ticket_ids_json']);
            foreach ($inc ? IncidentCenterService::ticketIds($inc) : [] as $tid) {
                if (!in_array($tid, $known, true)) {
                    $rows[] = (object) ['id' => 0, 'incident_id' => $incidentId, 'ticket_id' => $tid, 'state' => 'linked', 'confidence' => 'cluster', 'reason' => '', 'by' => ''];
                }
            }

            return $rows;
        } catch (\Throwable $e) {
            return [];
        }
    }

    /** ticket_ids_json = the linked tickets, in the order they were linked. */
    public static function sync(int $incidentId): void
    {
        $ids = Capsule::table(self::TABLE)->where('incident_id', $incidentId)->where('state', 'linked')->orderBy('id')->pluck('ticket_id')->all();
        Capsule::table(IncidentCenterService::TABLE)->where('id', $incidentId)->update(['ticket_ids_json' => json_encode(array_values(array_map('intval', $ids)))]);
    }

    /**
     * Link or suggest a ticket. Sahdev never relinks a ticket staff removed, never downgrades a link to a suggestion,
     * and never overwrites a link staff made.
     * @return bool whether something changed
     */
    public static function put(int $incidentId, int $ticketId, string $state, string $confidence, string $reason, string $by): bool
    {
        if ($incidentId < 1 || $ticketId < 1) {
            return false;
        }
        $row = Capsule::table(self::TABLE)->where('incident_id', $incidentId)->where('ticket_id', $ticketId)->first();
        $staff = $by !== IncidentCenterService::SYSTEM_ACTOR;
        if ($row && !$staff && ($row->state === 'removed' || $row->state === 'linked' || $row->state === $state)) {
            return false;
        }
        $now = Carbon::now();
        $data = ['state' => $state, 'confidence' => $confidence, 'reason' => mb_substr($reason, 0, 255), 'by' => mb_substr($by, 0, 128), 'updated_at' => $now];
        if ($row) {
            Capsule::table(self::TABLE)->where('id', $row->id)->update($data);
        } else {
            Capsule::table(self::TABLE)->insert($data + ['incident_id' => $incidentId, 'ticket_id' => $ticketId, 'created_at' => $now]);
        }
        if ($state === 'linked' || ($row && $row->state === 'linked')) {
            self::sync($incidentId);
            $last = Capsule::schema()->hasColumn(IncidentCenterService::TABLE, 'last_ticket_at') ? ['last_ticket_at' => $now] : [];
            if ($state === 'linked' && $last) {
                Capsule::table(IncidentCenterService::TABLE)->where('id', $incidentId)->update($last);
            }
        }

        return true;
    }

    /** Ids staff removed from this incident: never linked again automatically. */
    public static function removedIds(int $incidentId): array
    {
        try {
            return array_map('intval', Capsule::table(self::TABLE)->where('incident_id', $incidentId)->where('state', 'removed')->pluck('ticket_id')->all());
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * Staff edits from the incident page and the ticket view: link, unlink (not related), move to another incident,
     * or add by ticket number.
     * @return array{ok:bool,message:string}
     */
    public static function staffAction(int $incidentId, string $op, string $ticketRef, string $actor, int $toIncident = 0): array
    {
        $inc = Capsule::table(IncidentCenterService::TABLE)->where('id', $incidentId)->first();
        if (!$inc) {
            return ['ok' => false, 'message' => 'Incident not found.'];
        }
        $ticket = self::findTicket($ticketRef);
        if (!$ticket) {
            return ['ok' => false, 'message' => 'Ticket not found: use its number (like ABC-123456) or its id.'];
        }
        $label = '#' . $ticket->tid;
        if ($op === 'link') {
            self::put($incidentId, (int) $ticket->id, 'linked', 'staff', 'Linked by ' . $actor, $actor);
            IncidentCenterService::log($incidentId, 'tickets_added', $actor, "{$label} linked by {$actor}.", (int) $ticket->id);
            return ['ok' => true, 'message' => "{$label} is now part of {$inc->incident_num}."];
        }
        if ($op === 'unlink') {
            self::put($incidentId, (int) $ticket->id, 'removed', 'staff', 'Not related (' . $actor . ')', $actor);
            IncidentCenterService::log($incidentId, 'tickets_removed', $actor, "{$label} marked not related by {$actor}.", (int) $ticket->id);
            return ['ok' => true, 'message' => "{$label} is no longer part of {$inc->incident_num}."];
        }
        if ($op === 'move') {
            $to = Capsule::table(IncidentCenterService::TABLE)->where('id', $toIncident)->first();
            if (!$to || $toIncident === $incidentId) {
                return ['ok' => false, 'message' => 'Pick another incident to move the ticket to.'];
            }
            self::put($incidentId, (int) $ticket->id, 'removed', 'staff', "Moved to {$to->incident_num} ({$actor})", $actor);
            self::put($toIncident, (int) $ticket->id, 'linked', 'staff', "Moved from {$inc->incident_num} by {$actor}", $actor);
            IncidentCenterService::log($incidentId, 'tickets_removed', $actor, "{$label} moved to {$to->incident_num} by {$actor}.", (int) $ticket->id);
            IncidentCenterService::log($toIncident, 'tickets_added', $actor, "{$label} moved here from {$inc->incident_num} by {$actor}.", (int) $ticket->id);
            return ['ok' => true, 'message' => "{$label} moved to {$to->incident_num}."];
        }

        return ['ok' => false, 'message' => 'Unknown ticket action.'];
    }

    /** Open incidents (and ones to review) that link or suggest this ticket, newest first. */
    public static function forTicket(int $ticketId): array
    {
        try {
            return Capsule::table(self::TABLE . ' as it')->join(IncidentCenterService::TABLE . ' as i', 'i.id', '=', 'it.incident_id')
                ->where('it.ticket_id', $ticketId)->whereIn('it.state', ['linked', 'suggested'])
                ->whereIn('i.status', array_merge(IncidentCenterService::OPEN, [IncidentCenterService::POSSIBLE]))
                ->orderBy('i.id', 'desc')->get(['i.*', 'it.state as link_state', 'it.confidence as link_confidence', 'it.reason as link_reason'])->all();
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * Find the customer tickets that report a server problem: open tickets since the problem started (15 minutes
     * earlier, as people notice before checks do) from clients on the incident's server.
     * @return array{linked:int, suggested:int}
     */
    public static function matchServerProblem($incident): array
    {
        $out = ['linked' => 0, 'suggested' => 0];
        $sid = (int) ($incident->server_id ?? 0);
        if ($sid < 1 || !Capsule::schema()->hasTable('tblhosting')) {
            return $out;
        }
        $checks = Capsule::table(MonitorRules::CHECKS)->where('server_id', $sid)->where('alerted', 1)->get()->all();
        if (!$checks) {
            return $out;
        }
        $words = [];
        $since = null;
        foreach ($checks as $c) {
            $topic = $c->kind === 'service' ? (MonitorRules::category((string) $c->name) ?: 'web') : (string) $c->kind;
            $list = self::TOPICS[$topic] ?? [];
            if ($c->kind === 'service' || $c->kind === 'custom') {
                // The service's own name counts too ("exim", "mysql", a custom check's words).
                foreach (preg_split('/[^a-z0-9]+/', strtolower((string) $c->name)) as $w) {
                    if (strlen($w) >= 3) {
                        $list[] = $w;
                    }
                }
            }
            $words = array_merge($words, $list);
            $at = $c->level_since ? Carbon::parse($c->level_since) : null;
            if ($at && (!$since || $at->lessThan($since))) {
                $since = $at;
            }
        }
        $since = ($since ?: Carbon::parse((string) ($incident->detected_at ?? 'now')))->copy()->subMinutes(15);
        $pattern = '/\b(' . implode('|', array_map(function ($w) { return preg_quote($w, '/'); }, array_unique($words))) . ')\b/i';

        $inactive = IncidentCenterService::inactiveStatuses();
        $cols = ['t.id', 't.tid', 't.title', 't.userid', 't.service', 't.status', 't.message'];
        $q = Capsule::table('tbltickets as t')->where('t.date', '>=', $since->format('Y-m-d H:i:s'));
        if (Capsule::schema()->hasTable('tblsahdevcli_sentiment') && Capsule::schema()->hasColumn('tblsahdevcli_sentiment', 'ai_tags_json')) {
            $q->leftJoin('tblsahdevcli_sentiment as s', 's.ticket_id', '=', 't.id');
            $cols[] = 's.ai_tags_json';
        }
        $tickets = array_values(array_filter($q->orderBy('t.id')->limit(500)->get($cols)->all(), function ($t) use ($inactive) {
            return !in_array(strtolower((string) $t->status), $inactive, true);
        }));
        if (!$tickets) {
            return $out;
        }
        $hostIds = [];
        foreach ($tickets as $t) {
            if (preg_match('/^S([0-9]+)$/i', (string) $t->service, $m)) {
                $hostIds[] = (int) $m[1];
            }
        }
        $hosts = $hostIds ? Capsule::table('tblhosting')->whereIn('id', array_unique($hostIds))->get(['id', 'server', 'domain'])->keyBy('id')->all() : [];
        $byUser = [];
        foreach (Capsule::table('tblhosting')->whereIn('userid', array_unique(array_map(function ($t) { return (int) $t->userid; }, $tickets)))
            ->whereIn('domainstatus', ['Active', 'Suspended'])->where('server', '>', 0)->get(['userid', 'server']) as $h) {
            $byUser[(int) $h->userid][(int) $h->server] = true;
        }
        $serverName = (string) ($incident->server_name ?? "server #{$sid}");
        $removed = self::removedIds((int) $incident->id);
        foreach ($tickets as $t) {
            if (in_array((int) $t->id, $removed, true)) {
                continue;
            }
            $host = preg_match('/^S([0-9]+)$/i', (string) $t->service, $m) ? ($hosts[(int) $m[1]] ?? null) : null;
            $named = $host && (int) $host->server === $sid;
            $servers = $byUser[(int) $t->userid] ?? [];
            $only = count($servers) === 1 && isset($servers[$sid]);
            if (!$named && !isset($servers[$sid])) {
                continue;
            }
            $tags = json_decode((string) ($t->ai_tags_json ?? ''), true);
            $tagText = is_array($tags) ? str_replace(['ai-', '-'], ['', ' '], implode(' ', array_filter($tags, 'is_string'))) : '';
            $text = (string) $t->title . ' ' . mb_substr(strip_tags((string) $t->message), 0, 600) . ' ' . $tagText;
            if (preg_match(self::MONEY, $text) && !preg_match($pattern, (string) $t->title . ' ' . $tagText)) {
                continue;
            }
            preg_match_all($pattern, $text, $hits);
            $hit = array_values(array_unique(array_map('strtolower', $hits[1] ?? [])));
            $where = $named ? "Service {$host->domain} is on {$serverName}" : ($only ? "Client's only server is {$serverName}" : "Client has a service on {$serverName}");
            $why = $where . ($hit ? '; words: ' . implode(', ', array_slice($hit, 0, 4)) : '; no matching words');
            if ($hit && ($named || $only)) {
                if (self::put((int) $incident->id, (int) $t->id, 'linked', $named ? 'strong' : 'likely', $why, IncidentCenterService::SYSTEM_ACTOR)) {
                    $out['linked']++;
                    IncidentCenterService::log((int) $incident->id, 'tickets_added', IncidentCenterService::SYSTEM_ACTOR, '#' . $t->tid . ' linked: ' . $why . '.', (int) $t->id);
                }
            } elseif (self::put((int) $incident->id, (int) $t->id, 'suggested', 'weak', $why, IncidentCenterService::SYSTEM_ACTOR)) {
                $out['suggested']++;
            }
        }

        return $out;
    }

    /** A ticket by its number (tid, like ABC-123456) or its id. */
    private static function findTicket(string $ref)
    {
        $ref = trim(ltrim(trim($ref), '#'));
        if ($ref === '') {
            return null;
        }
        $t = Capsule::table('tbltickets')->where('tid', $ref)->first(['id', 'tid']);
        if (!$t && ctype_digit($ref)) {
            $t = Capsule::table('tbltickets')->where('id', (int) $ref)->first(['id', 'tid']);
        }

        return $t ?: null;
    }
}
