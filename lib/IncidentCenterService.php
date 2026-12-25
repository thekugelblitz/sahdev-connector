<?php

namespace SahdevCloud\Lib;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

use WHMCS\Database\Capsule;
use Carbon\Carbon;

require_once __DIR__ . '/DiagnosticLock.php';
require_once __DIR__ . '/ModuleLogger.php';
require_once __DIR__ . '/IncidentPublic.php';

/**
 * Incident Center actions: status changes, broadcast replies through WHMCS (AddTicketReply), quiet-period
 * auto-close and the event log. The WHMCS page uses it now; ajax and the Sahdev Cloud console reuse it later,
 * so both sides behave the same.
 */
class IncidentCenterService
{
    const TABLE = 'tblsahdevcli_incidents';
    const EVENTS = 'tblsahdevcli_incident_events';
    const OPEN = ['Active', 'Investigating', 'Monitoring'];
    /** Found by ticket counting only: staff confirm (→ Active) or dismiss (→ Resolved). Never shown to the AI or clients. */
    const POSSIBLE = 'Possible';
    const STATUSES = ['Possible', 'Active', 'Investigating', 'Monitoring', 'Resolved'];
    const SYSTEM_ACTOR = 'Sahdev';
    /** What staff see for each stored status (Resolved also shows Dismissed / False positive, see label()). */
    const LABELS = ['Possible' => 'Needs review', 'Active' => 'Open', 'Investigating' => 'Being handled', 'Monitoring' => 'Recovering', 'Resolved' => 'Resolved'];
    /** WHMCS Network Issue priority for each incident severity. */
    const ISSUE_PRIORITY = ['Critical' => 'Critical', 'High' => 'High', 'Medium' => 'Medium', 'Low' => 'Low'];

    /** The plain label for an incident's state. */
    public static function label($incident): string
    {
        if ($incident->status === 'Resolved') {
            if (!empty($incident->false_positive)) {
                return 'False positive';
            }
            if (self::wasDismissed((int) $incident->id)) {
                return 'Dismissed';
            }
        }
        // "Being handled" with nobody on it (rows from before 6.5) reads as Open, so the label never contradicts "Nobody yet".
        if ($incident->status === 'Investigating' && property_exists($incident, 'lead_admin_id') && self::needsLead($incident)) {
            return self::LABELS['Active'];
        }

        return self::LABELS[$incident->status] ?? (string) $incident->status;
    }

    /**
     * Open or being handled, and nobody leads it. Incidents from before 6.5 can be "Being handled" with nobody on
     * them; they need a person too. Recovering ones close on their own.
     */
    public static function needsLead($incident): bool
    {
        // 6.8.7: planned maintenance and notices from the status page are not problems someone must take on.
        return in_array($incident->status, ['Active', 'Investigating'], true) && empty($incident->lead_admin_id) && self::kindOf($incident) === 'incident';
    }

    /** 6.8.7: incident, maintenance or notice; rows from before 6.8.7 are incidents. */
    public static function kindOf($incident): string
    {
        $kind = (string) ($incident->kind ?? '');

        return $kind !== '' ? $kind : 'incident';
    }

    /** @return int[] the incident's ticket ids */
    public static function ticketIds($incident): array
    {
        $ids = json_decode((string) ($incident->ticket_ids_json ?? ''), true);

        return is_array($ids) ? array_values(array_unique(array_map('intval', $ids))) : [];
    }

    /** Hours for the quiet period (to Monitoring) and for auto-close (to Resolved), from settings. */
    public static function closingHours(): array
    {
        $s = null;
        try {
            $s = Capsule::table('tblsahdevcli_settings')->first();
        } catch (\Throwable $e) {
        }
        $close = max(1, min(720, (int) ($s->incident_autoclose_hours ?? 24)));
        $quiet = max(1, min($close, (int) ($s->incident_quiet_hours ?? 6)));

        return ['quiet' => $quiet, 'close' => $close];
    }

    public static function log(int $incidentId, string $kind, string $actor, string $body = '', ?int $ticketId = null, ?string $ref = null, array $meta = []): void
    {
        try {
            Capsule::table(self::EVENTS)->insert([
                'incident_id' => $incidentId,
                'kind' => substr($kind, 0, 32),
                'actor' => substr($actor, 0, 128),
                'ticket_id' => $ticketId,
                'ref' => $ref,
                'body' => $body,
                'meta_json' => $meta ? json_encode($meta) : null,
                'created_at' => Carbon::now(),
            ]);
        } catch (\Throwable $e) {
            ModuleLogger::warning('IncidentCenter.log', $e->getMessage(), $ticketId);
        }
    }

    /** A new collision-safe incident number: INC-<date>-<6 hex>. */
    public static function newNumber(): string
    {
        for ($try = 1; ; $try++) {
            $num = 'INC-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));
            if ($try >= 5 || !Capsule::table(self::TABLE)->where('incident_num', $num)->exists()) {
                return $num;
            }
        }
    }

    /** Resolved while Possible (staff clicked Dismiss, or it was dismissed automatically): it stays closed. */
    public static function wasDismissed(int $incidentId): bool
    {
        try {
            $body = Capsule::table(self::EVENTS)->where('incident_id', $incidentId)->where('kind', 'status')->orderBy('id', 'desc')->value('body');
        } catch (\Throwable $e) {
            return false;
        }

        return strpos((string) $body, self::POSSIBLE . ' → Resolved') === 0;
    }

    public static function events(int $incidentId, int $limit = 15): array
    {
        try {
            return Capsule::table(self::EVENTS)->where('incident_id', $incidentId)
                ->where('kind', '!=', 'broadcast')->orderBy('id', 'desc')->limit($limit)->get()->all();
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * @param int $byAdmin the admin who changed it: everyone else with Incident access is told (6.9.21). 0 tells nobody,
     *                     for changes the system or another alert already covers.
     * @return array{ok:bool,message:string}
     */
    public static function setStatus(int $id, string $status, string $actor, string $note = '', int $byAdmin = 0): array
    {
        if (!in_array($status, self::STATUSES, true)) {
            return ['ok' => false, 'message' => 'Unknown status.'];
        }
        $inc = Capsule::table(self::TABLE)->where('id', $id)->first();
        if (!$inc) {
            return ['ok' => false, 'message' => 'Incident not found.'];
        }
        $old = (string) $inc->status;
        $now = Carbon::now();
        $up = ['status' => $status, 'updated_at' => $now];
        if ($status === 'Resolved') {
            $up += ['resolved_at' => $now, 'closed_by' => $actor, 'auto_closed' => 0];
        } elseif ($old === 'Resolved' || $old === self::POSSIBLE) {
            // Reopened or confirmed: restart the quiet clock so auto-close does not move it on at once.
            $up += ['resolved_at' => null, 'closed_by' => null, 'auto_closed' => 0, 'last_ticket_at' => $now];
        }
        Capsule::table(self::TABLE)->where('id', $id)->update(self::existingColumns($up));
        self::log($id, 'status', $actor, trim("{$old} → {$status}. " . trim($note)));
        if (!empty($inc->network_issue_id)) {
            // The status page follows the incident.
            self::networkIssueStatus((int) $inc->network_issue_id, $status);
        }
        if ($byAdmin > 0 && $old !== $status) {
            $confirmed = $old === self::POSSIBLE && $status !== 'Resolved';
            self::alert($confirmed ? 'opened' : 'update', $inc, $byAdmin, $confirmed
                ? "Confirmed incident {$inc->incident_num}: {$inc->title}"
                : "{$inc->incident_num}: " . (self::LABELS[$old] ?? $old) . ' → ' . (self::LABELS[$status] ?? $status) . " ({$actor})",
                trim($note) !== '' ? trim($note) : (string) $inc->title);
        }

        return ['ok' => true, 'message' => "{$inc->incident_num} is now " . (self::LABELS[$status] ?? $status) . '.'];
    }

    /**
     * @param int $byAdmin the admin who wrote it: everyone else with Incident access is told (6.9.21).
     * @return array{ok:bool,message:string}
     */
    public static function addNote(int $id, string $actor, string $text, int $byAdmin = 0): array
    {
        $text = trim(mb_substr($text, 0, 2000));
        $inc = $text === '' ? null : Capsule::table(self::TABLE)->where('id', $id)->first();
        if (!$inc) {
            return ['ok' => false, 'message' => 'Write a note first.'];
        }
        self::log($id, 'note', $actor, $text);
        if ($byAdmin > 0) {
            self::alert('update', $inc, $byAdmin, "{$inc->incident_num}: note from {$actor}", $text);
        }

        return ['ok' => true, 'message' => 'Note added.'];
    }

    /**
     * 6.9.21: an alert (browser, header popover and phone push) to everyone with Incident access except $byAdmin, the
     * admin who did it (0 for the system or the status page). It never breaks the action that called it.
     * @param object $inc the incident row
     */
    public static function alert(string $kind, $inc, int $byAdmin, string $title, string $body = ''): void
    {
        try {
            if (!class_exists(__NAMESPACE__ . '\IncidentTeam', false)) {
                require_once __DIR__ . '/IncidentTeam.php';
            }
            IncidentTeam::notify($kind, $inc, null, array_values(array_diff(IncidentTeam::staffWithAccess(), [$byAdmin])), $title, $body);
        } catch (\Throwable $e) {
            ModuleLogger::warning('IncidentCenter.alert', $e->getMessage(), null);
        }
    }

    /**
     * Not a real problem: resolve it as a false positive with the reason, and optionally change the monitoring rule
     * that caused it for this server: ignore the check, or raise its limit.
     * @param array $rule optional: server_id, kind, name, change ('ignore' or 'limit'), threshold
     * @return array{ok:bool,message:string}
     */
    public static function dismissFalsePositive(int $id, string $actor, string $reason, array $rule = []): array
    {
        $inc = Capsule::table(self::TABLE)->where('id', $id)->first();
        if (!$inc) {
            return ['ok' => false, 'message' => 'Incident not found.'];
        }
        $reason = trim(mb_substr($reason, 0, 500));
        $res = self::setStatus($id, 'Resolved', $actor, 'False positive' . ($reason !== '' ? ': ' . $reason : '.'));
        if (!$res['ok']) {
            return $res;
        }
        Capsule::table(self::TABLE)->where('id', $id)->update(self::existingColumns(['false_positive' => 1]));
        $msg = "{$inc->incident_num} dismissed as a false positive.";
        // 6.9.17: a server problem that was not real comes off the status page's history too.
        if ((int) $inc->server_id > 0 && self::kindOf($inc) === 'incident' && !empty($inc->created_at) && class_exists(__NAMESPACE__ . '\StatusPageSync')) {
            StatusPageSync::queueVoid((int) $inc->server_id, (string) $inc->created_at);
            StatusPageSync::skipChecks((int) $inc->server_id, true);
        }
        if (!empty($rule['change']) && !empty($rule['name']) && (int) ($rule['server_id'] ?? 0) > 0) {
            require_once __DIR__ . '/MonitorRules.php';
            $base = ['server_id' => (int) $rule['server_id'], 'kind' => (string) $rule['kind'], 'name' => (string) $rule['name']];
            if ($rule['change'] === 'ignore') {
                $r = MonitorRules::handlePost(['monitor_action' => 'override', 'rule_action' => 'ignore'] + $base, $actor);
            } else {
                MonitorRules::handlePost(['monitor_action' => 'override', 'rule_action' => 'template'] + $base, $actor);
                $r = MonitorRules::handlePost(['monitor_action' => 'rule_save', 'id' => 0, 'server_id' => (int) $rule['server_id'], 'kind' => (string) $rule['kind'],
                    'pattern' => (string) $rule['name'], 'rule_action' => 'incident', 'severity' => (string) ($inc->severity ?: 'High'),
                    'threshold' => (string) ($rule['threshold'] ?? ''), 'for_minutes' => (string) ($rule['for_minutes'] ?? 10)], $actor);
            }
            self::log($id, 'rule', $actor, ($r['ok'] ? 'Monitoring rule changed: ' : 'Monitoring rule not changed: ') . $r['message']);
            $msg .= ' ' . $r['message'];
        }

        return ['ok' => true, 'message' => $msg];
    }

    /**
     * Delete an incident for good, with its timeline, people, ticket links and alerts. A status page entry it published
     * is marked resolved first; announcements stay (public pages staff manage in WHMCS). The module log keeps a line.
     * Like a dismissal, a ticket surge that is still going on can raise a new incident later.
     * @return array{ok:bool,message:string}
     */
    public static function delete(int $id, string $actor): array
    {
        $inc = Capsule::table(self::TABLE)->where('id', $id)->first();
        if (!$inc) {
            return ['ok' => false, 'message' => 'Incident not found.'];
        }
        if (!empty($inc->network_issue_id)) {
            self::networkIssueStatus((int) $inc->network_issue_id, 'Resolved');
        }
        foreach ([self::EVENTS, 'tblsahdevcli_incident_people', 'tblsahdevcli_incident_tickets', 'tblsahdevcli_staff_alerts'] as $table) {
            try {
                if (Capsule::schema()->hasTable($table)) {
                    Capsule::table($table)->where('incident_id', $id)->delete();
                }
            } catch (\Throwable $e) {
                ModuleLogger::warning('IncidentCenter.delete', $table . ': ' . $e->getMessage(), null);
            }
        }
        Capsule::table(self::TABLE)->where('id', $id)->delete();
        ModuleLogger::info('IncidentCenter.delete', "{$inc->incident_num} \"{$inc->title}\" ({$inc->status}) deleted by {$actor}.", null);

        return ['ok' => true, 'message' => "{$inc->incident_num} deleted."];
    }

    /**
     * The incident lists' "With selected": close as false positives, resolve (a "needs review" one is dismissed), or
     * delete. Each incident goes through the same call as its own page.
     * @return array{ok:bool,message:string}
     */
    public static function bulk(array $ids, string $op, string $actor, string $reason = ''): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if (!$ids) {
            return ['ok' => false, 'message' => 'Tick the incidents first.'];
        }
        $verbs = ['false_positive' => 'closed as false positives', 'resolve' => 'resolved', 'delete' => 'deleted'];
        if (!isset($verbs[$op])) {
            return ['ok' => false, 'message' => 'Unknown action.'];
        }
        $reason = trim(mb_substr($reason, 0, 500));
        $done = 0;
        $failed = 0;
        foreach ($ids as $id) {
            if ($op === 'delete') {
                $r = self::delete($id, $actor);
            } elseif ($op === 'false_positive') {
                $r = self::dismissFalsePositive($id, $actor, $reason);
            } else {
                $status = (string) Capsule::table(self::TABLE)->where('id', $id)->value('status');
                $note = $reason !== '' ? $reason : ($status === self::POSSIBLE ? 'Dismissed: not a real incident.' : 'Closed by staff.');
                $r = $status === 'Resolved' ? ['ok' => true] : self::setStatus($id, 'Resolved', $actor, $note);
            }
            if ($r['ok']) {
                $done++;
            } else {
                $failed++;
            }
        }

        return ['ok' => $done > 0, 'message' => "{$done} incident(s) {$verbs[$op]}." . ($failed ? " {$failed} could not be changed." : '')];
    }

    /**
     * Publish or update the incident on the WHMCS server status page (Network Issues). Staff write the public text.
     * @return array{ok:bool,message:string}
     */
    public static function publishNetworkIssue(int $id, string $actor, string $title, string $description): array
    {
        $inc = Capsule::table(self::TABLE)->where('id', $id)->first();
        if (!$inc || $inc->status === self::POSSIBLE) {
            return ['ok' => false, 'message' => $inc ? 'Confirm the incident before telling customers.' : 'Incident not found.'];
        }
        if (!Capsule::schema()->hasTable('tblnetworkissues')) {
            return ['ok' => false, 'message' => 'This WHMCS has no Network Issues table.'];
        }
        $title = trim(mb_substr($title, 0, 200));
        $description = trim(mb_substr($description, 0, 10000));
        if ($title === '' || $description === '') {
            return ['ok' => false, 'message' => 'Write a title and a description for customers.'];
        }
        $now = Carbon::now()->format('Y-m-d H:i:s');
        $row = self::issueColumns([
            'title' => $title, 'description' => $description, 'type' => 'Server', 'server' => (int) ($inc->server_id ?? 0), 'affecting' => (string) ($inc->server_name ?? ''),
            'priority' => self::ISSUE_PRIORITY[$inc->severity] ?? 'Medium', 'status' => self::issueStatus((string) $inc->status), 'lastupdate' => $now,
        ]);
        $existing = !empty($inc->network_issue_id) && Capsule::table('tblnetworkissues')->where('id', $inc->network_issue_id)->exists();
        if ($existing) {
            Capsule::table('tblnetworkissues')->where('id', $inc->network_issue_id)->update($row);
            self::log($id, 'publish', $actor, 'Status page entry updated: ' . $title);
            return ['ok' => true, 'message' => 'Status page entry updated.'];
        }
        $nid = (int) Capsule::table('tblnetworkissues')->insertGetId($row + self::issueColumns(['startdate' => (string) ($inc->detected_at ?: $now)]));
        Capsule::table(self::TABLE)->where('id', $id)->update(self::existingColumns(['network_issue_id' => $nid]));
        self::log($id, 'publish', $actor, 'Published on the WHMCS status page (Network Issue #' . $nid . '): ' . $title);

        return ['ok' => true, 'message' => 'Published on the WHMCS status page.'];
    }

    /**
     * Publish or update a WHMCS announcement about the incident. Staff write the text.
     * @return array{ok:bool,message:string}
     */
    public static function publishAnnouncement(int $id, string $actor, string $title, string $text): array
    {
        $inc = Capsule::table(self::TABLE)->where('id', $id)->first();
        if (!$inc || $inc->status === self::POSSIBLE) {
            return ['ok' => false, 'message' => $inc ? 'Confirm the incident before telling customers.' : 'Incident not found.'];
        }
        $title = trim(mb_substr($title, 0, 200));
        $text = trim(mb_substr($text, 0, 20000));
        if ($title === '' || $text === '') {
            return ['ok' => false, 'message' => 'Write a title and the announcement text.'];
        }
        $now = Carbon::now()->format('Y-m-d H:i:s');
        if (!empty($inc->announcement_id) && Capsule::schema()->hasTable('tblannouncements') && Capsule::table('tblannouncements')->where('id', $inc->announcement_id)->exists()) {
            Capsule::table('tblannouncements')->where('id', $inc->announcement_id)->update(['title' => $title, 'announcement' => $text]);
            self::log($id, 'publish', $actor, 'Announcement updated: ' . $title);
            return ['ok' => true, 'message' => 'Announcement updated.'];
        }
        $aid = 0;
        try {
            $res = localAPI('AddAnnouncement', ['date' => $now, 'title' => $title, 'announcement' => $text, 'published' => true]);
            $aid = (int) ($res['announcementid'] ?? 0);
        } catch (\Throwable $e) {
            $res = ['result' => 'error', 'message' => $e->getMessage()];
        }
        if ($aid < 1) {
            return ['ok' => false, 'message' => 'WHMCS did not publish the announcement: ' . (string) ($res['message'] ?? 'no id returned')];
        }
        Capsule::table(self::TABLE)->where('id', $id)->update(self::existingColumns(['announcement_id' => $aid]));
        self::log($id, 'publish', $actor, 'Announcement published (#' . $aid . '): ' . $title);

        return ['ok' => true, 'message' => 'Announcement published.'];
    }

    /** Network Issue status for an incident status. */
    private static function issueStatus(string $status): string
    {
        return ['Active' => 'Outage', 'Investigating' => 'Investigating', 'Monitoring' => 'In Progress', 'Resolved' => 'Resolved'][$status] ?? 'Reported';
    }

    private static function networkIssueStatus(int $issueId, string $status): void
    {
        try {
            if (Capsule::schema()->hasTable('tblnetworkissues')) {
                $now = Carbon::now()->format('Y-m-d H:i:s');
                Capsule::table('tblnetworkissues')->where('id', $issueId)->update(self::issueColumns(['status' => self::issueStatus($status), 'lastupdate' => $now]
                    + ($status === 'Resolved' ? ['enddate' => $now] : [])));
            }
        } catch (\Throwable $e) {
            ModuleLogger::warning('IncidentCenter.networkIssue', $e->getMessage(), null);
        }
    }

    /** Only the tblnetworkissues columns this WHMCS has. */
    private static function issueColumns(array $row): array
    {
        static $cols = null;
        if ($cols === null) {
            $cols = array_flip(Capsule::schema()->getColumnListing('tblnetworkissues'));
        }

        return array_intersect_key($row, $cols);
    }

    /**
     * Staff decide whether the ticket AI may mention this incident to clients. The AI also needs an open,
     * confirmed incident (never a Possible one); see IncidentDetectionService::getActiveIncidentForTicket().
     * @return array{ok:bool,message:string}
     */
    public static function setShare(int $id, bool $share, string $actor): array
    {
        if (!Capsule::schema()->hasColumn(self::TABLE, 'share_with_ai')) {
            return ['ok' => false, 'message' => 'Open the Sahdev Cloud addon once to update its tables first.'];
        }
        $inc = Capsule::table(self::TABLE)->where('id', $id)->first();
        if (!$inc) {
            return ['ok' => false, 'message' => 'Incident not found.'];
        }
        Capsule::table(self::TABLE)->where('id', $id)->update(['share_with_ai' => $share ? 1 : 0, 'updated_at' => Carbon::now()]);
        self::log($id, 'share', $actor, $share ? 'The AI may now mention this incident to clients.' : 'The AI no longer mentions this incident.');

        return ['ok' => true, 'message' => $inc->incident_num . ($share ? ': the AI may mention it.' : ': the AI no longer mentions it.')];
    }

    /**
     * One row per ticket: who, status, and whether a broadcast of $message would send or skip it, and why.
     * 6.9.63: with $only (ticket ids staff ticked), every other ticket is left out.
     * @return array<int,array{ticket_id:int,tid:string,title:string,client:string,first_name:string,status:string,action:string,reason:string}>
     */
    public static function broadcastTargets(int $id, string $message, bool $includeClosed = false, ?array $only = null): array
    {
        $inc = Capsule::table(self::TABLE)->where('id', $id)->first();
        if (!$inc) {
            return [];
        }
        $ids = self::ticketIds($inc);
        if (!$ids) {
            return [];
        }
        $sent = [];
        foreach (Capsule::table(self::EVENTS)->where('incident_id', $id)->where('kind', 'broadcast')
            ->where('ref', self::hash($message))->pluck('ticket_id') as $tid) {
            $sent[(int) $tid] = true;
        }
        $inactive = self::inactiveStatuses();
        $rows = Capsule::table('tbltickets as t')->leftJoin('tblclients as c', 'c.id', '=', 't.userid')
            ->whereIn('t.id', $ids)
            ->get(['t.id', 't.tid', 't.title', 't.status', 't.name as ticket_name', 'c.firstname', 'c.lastname']);
        $out = [];
        foreach ($rows as $r) {
            $first = trim((string) ($r->firstname ?? ''));
            if ($first === '') {
                $first = trim(strtok(trim((string) ($r->ticket_name ?? '')), ' ') ?: '');
            }
            $client = trim(((string) ($r->firstname ?? '')) . ' ' . ((string) ($r->lastname ?? ''))) ?: (string) ($r->ticket_name ?? '');
            $closed = in_array(strtolower((string) $r->status), $inactive, true);
            $action = 'send';
            $reason = '';
            if (isset($sent[(int) $r->id])) {
                $action = 'skip';
                $reason = 'Already sent this message';
            } elseif ($closed && !$includeClosed) {
                $action = 'skip';
                $reason = 'Ticket is closed';
            } elseif ($only !== null && !in_array((int) $r->id, array_map('intval', $only), true)) {
                $action = 'skip';
                $reason = 'Left out';
            }
            $out[] = [
                'ticket_id' => (int) $r->id, 'tid' => (string) $r->tid, 'title' => (string) $r->title,
                'client' => $client, 'first_name' => $first, 'status' => (string) $r->status,
                'action' => $action, 'reason' => $reason,
            ];
        }

        return $out;
    }

    /**
     * 6.9.25: ready replies for "Reply to all tickets": an update (the incident's own text when it has one), resolved,
     * and, when the Sahdev status page has an address, one that sends clients there (to this incident's page once it
     * was published from WHMCS). {{CLIENT_NAME}} is filled per ticket. @return array<string, array{0:string,1:string}>
     */
    public static function replyDrafts($inc): array
    {
        $url = IncidentPublic::url($inc);
        $own = trim((string) ($inc->broadcast_template ?? ''));
        $drafts = [
            'update' => ['Working on it', $own !== '' ? $own : "Hello {{CLIENT_NAME}},\n\nWe are aware of an issue that may affect your services, and our team is working on it now.\n\n"
                . "We will update this ticket as soon as it is fixed. Thank you for your patience."],
            'resolved' => ['Resolved', "Hello {{CLIENT_NAME}},\n\nThe issue that affected your services has been fixed, and everything is working normally again."
                . ($url !== '' ? "\n\nYou can read what happened here: {$url}" : '')
                . "\n\nIf you still see a problem, please reply to this ticket and we will look at it right away.\n\nThank you for your patience."],
        ];
        if ($url !== '') {
            $drafts['status_page'] = ['Follow the status page', "Hello {{CLIENT_NAME}},\n\nWe are aware of an issue that may affect your services, and our team is working on it. "
                . "You can follow live updates on our status page: {$url}\n\nWe will also update this ticket once it is fixed. Thank you for your patience."];
        }

        return $drafts;
    }

    /**
     * Post $message to every ticket of the incident through WHMCS AddTicketReply, so clients get the normal
     * reply email and WHMCS hooks run. {{CLIENT_NAME}} becomes the client's first name. A ticket that already
     * got this exact message is skipped, so a second click cannot send twice. 6.9.63: $only = the ticket ids staff
     * ticked in the preview (null = every ticket).
     * @return array{ok:bool,message:string,sent:int,skipped:int,failed:array}
     */
    public static function broadcast(int $id, string $message, int $adminId, string $afterStatus = 'Answered', bool $includeClosed = false, ?array $only = null): array
    {
        $result = ['ok' => false, 'message' => '', 'sent' => 0, 'skipped' => 0, 'failed' => []];
        $message = trim(str_replace("\r\n", "\n", $message));
        if ($message === '' || mb_strlen($message) > 20000) {
            return ['message' => 'Write a message first (up to 20,000 characters).'] + $result;
        }
        if ($only !== null && !array_filter(array_map('intval', $only))) {
            return ['message' => 'Tick at least one ticket.'] + $result;
        }
        if (!Capsule::schema()->hasTable(self::EVENTS)) {
            return ['message' => 'The incident event table is missing, so resends cannot be prevented. Open the Sahdev Cloud addon once to repair it.'] + $result;
        }
        $admin = Capsule::table('tbladmins')->where('id', $adminId)->first(['id', 'username']);
        if (!$admin) {
            return ['message' => 'Your admin account was not found.'] + $result;
        }
        if ($afterStatus !== '' && !in_array($afterStatus, self::ticketStatuses(), true)) {
            return ['message' => 'Unknown ticket status.'] + $result;
        }
        $inc = Capsule::table(self::TABLE)->where('id', $id)->first();
        if (!$inc) {
            return ['message' => 'Incident not found.'] + $result;
        }
        if ($inc->status === self::POSSIBLE) {
            return ['message' => 'Confirm the incident before writing to clients.'] + $result;
        }
        $lock = 'incident-broadcast-' . $id;
        if (!DiagnosticLock::acquire($lock)) {
            return ['message' => 'A broadcast for this incident is already running.'] + $result;
        }
        if (!class_exists(__NAMESPACE__ . '\IncidentTeam', false)) {
            require_once __DIR__ . '/IncidentTeam.php';
        }
        // 6.9.25: like a reply typed on the ticket page, it carries the staff member's full name and WHMCS signature.
        $name = IncidentTeam::names([$adminId])[$adminId] ?? (string) $admin->username;
        $signature = IncidentTeam::signature($adminId);
        try {
            $hash = self::hash($message);
            foreach (self::broadcastTargets($id, $message, $includeClosed, $only) as $t) {
                if ($t['action'] !== 'send') {
                    $result['skipped']++;
                    continue;
                }
                $text = str_replace('{{CLIENT_NAME}}', $t['first_name'] !== '' ? $t['first_name'] : 'there', $message);
                $params = [
                    'ticketid' => $t['ticket_id'],
                    'message' => $signature !== '' && strpos($text, $signature) === false ? $text . "\n\n" . $signature : $text,
                    'adminusername' => $name, // WHMCS shows this text on the reply, as the name on replies typed on the ticket page
                    'markdown' => true,
                ];
                if ($afterStatus !== '') {
                    $params['status'] = $afterStatus;
                }
                try {
                    $res = localAPI('AddTicketReply', $params, $admin->username);
                } catch (\Throwable $e) {
                    $res = ['result' => 'error', 'message' => $e->getMessage()];
                }
                if (($res['result'] ?? '') === 'success') {
                    $result['sent']++;
                    self::log($id, 'broadcast', $admin->username, '', $t['ticket_id'], $hash);
                } else {
                    $result['failed'][] = '#' . $t['tid'] . ': ' . (string) ($res['message'] ?? 'WHMCS refused the reply');
                }
            }
            self::log($id, 'broadcast_sent', $admin->username, $message, null, $hash, [
                'sent' => $result['sent'], 'skipped' => $result['skipped'], 'failed' => count($result['failed']), 'after_status' => $afterStatus,
            ]);
        } finally {
            DiagnosticLock::release($lock);
        }
        $result['ok'] = !$result['failed'];
        $result['message'] = "Sent to {$result['sent']} ticket(s), skipped {$result['skipped']}"
            . ($result['failed'] ? ', failed ' . count($result['failed']) . ': ' . implode('; ', array_slice($result['failed'], 0, 3)) : '') . '.';

        return $result;
    }

    /**
     * Quiet incidents move on by themselves: no new ticket for the quiet period → Monitoring,
     * none for the auto-close period → Resolved. Returns how many moved.
     */
    public static function autoClose(): array
    {
        $done = ['monitoring' => 0, 'resolved' => 0];
        try {
            if (!Capsule::schema()->hasTable(self::TABLE) || !Capsule::schema()->hasColumn(self::TABLE, 'last_ticket_at')) {
                return $done;
            }
            $h = self::closingHours();
            $now = Carbon::now();
            foreach (Capsule::table(self::TABLE)->whereIn('status', array_merge(self::OPEN, [self::POSSIBLE]))
                ->where('last_ticket_at', '<', $now->copy()->subHours($h['close']))->get() as $inc) {
                Capsule::table(self::TABLE)->where('id', $inc->id)->update([
                    'status' => 'Resolved', 'resolved_at' => $now, 'closed_by' => self::SYSTEM_ACTOR, 'auto_closed' => 1, 'updated_at' => $now,
                ]);
                // A server incident that closed by itself while a check was still failing (the checks had stopped
                // running) must be able to open again: its checks forget that they were already reported.
                if (($inc->source ?? '') === 'server_check' && !empty($inc->server_id) && class_exists(__NAMESPACE__ . '\MonitorRules')
                    && Capsule::schema()->hasTable(MonitorRules::CHECKS)) {
                    Capsule::table(MonitorRules::CHECKS)->where('server_id', (int) $inc->server_id)->where('alerted', 1)->update(['alerted' => 0]);
                }
                self::log((int) $inc->id, 'status', self::SYSTEM_ACTOR, "{$inc->status} → Resolved. "
                    . ($inc->status === self::POSSIBLE ? 'Dismissed' : 'Closed') . " automatically: no new tickets for {$h['close']} hours.");
                $done['resolved']++;
            }
            foreach (Capsule::table(self::TABLE)->whereIn('status', ['Active', 'Investigating'])
                ->where('last_ticket_at', '<', $now->copy()->subHours($h['quiet']))->get(['id', 'status']) as $inc) {
                Capsule::table(self::TABLE)->where('id', $inc->id)->update(['status' => 'Monitoring', 'updated_at' => $now]);
                self::log((int) $inc->id, 'status', self::SYSTEM_ACTOR, "{$inc->status} → Monitoring. No new tickets for {$h['quiet']} hours.");
                $done['monitoring']++;
            }
        } catch (\Throwable $e) {
            ModuleLogger::warning('IncidentCenter.autoClose', $e->getMessage(), null);
        }

        return $done;
    }

    /** WHMCS ticket status names staff can choose after a broadcast. */
    public static function ticketStatuses(): array
    {
        try {
            $names = Capsule::table('tblticketstatuses')->orderBy('sortorder')->pluck('title')->all();
            if ($names) {
                return array_values(array_map('strval', $names));
            }
        } catch (\Throwable $e) {
        }

        return ['Open', 'Answered', 'Customer-Reply', 'On Hold', 'In Progress', 'Closed'];
    }

    /** Lower-case names of statuses that count as closed: "Closed" and any status hidden from the active list. */
    public static function inactiveStatuses(): array
    {
        $out = ['closed'];
        try {
            foreach (Capsule::table('tblticketstatuses')->where('showactive', 0)->pluck('title') as $t) {
                $out[] = strtolower((string) $t);
            }
        } catch (\Throwable $e) {
        }

        return array_values(array_unique($out));
    }

    private static function hash(string $message): string
    {
        return sha1(trim(str_replace("\r\n", "\n", $message)));
    }

    /** Drops tracking columns an older schema does not have yet, so status changes still work before migration. */
    public static function existingColumns(array $up): array
    {
        foreach (['last_ticket_at', 'closed_by', 'auto_closed', 'source', 'share_with_ai', 'lead_admin_id', 'false_positive', 'network_issue_id', 'announcement_id', 'status_page_state',
            'status_page_key', 'status_page_hidden', 'kind', 'starts_at', 'ends_at', 'status_page_skip'] as $col) {
            if (array_key_exists($col, $up) && !Capsule::schema()->hasColumn(self::TABLE, $col)) {
                unset($up[$col]);
            }
        }

        return $up;
    }
}
