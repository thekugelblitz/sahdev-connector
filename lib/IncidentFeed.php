<?php

namespace SahdevCloud\Lib;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

use WHMCS\Database\Capsule;
use Carbon\Carbon;

require_once __DIR__ . '/IncidentCenterService.php';
require_once __DIR__ . '/IncidentTeam.php';
require_once __DIR__ . '/IncidentTickets.php';
require_once __DIR__ . '/IncidentCenterPage.php';
require_once __DIR__ . '/MonitorRules.php';
if (!class_exists(__NAMESPACE__ . '\DisplayText', false)) {
    require_once __DIR__ . '/DisplayText.php';
}
if (!class_exists(__NAMESPACE__ . '\PermissionService', false)) {
    require_once __DIR__ . '/PermissionService.php';
}

/**
 * Incidents as plain data (6.7.0), for the WHMCS header popover, browser alerts and the phone app.
 *
 * The Incident Center page (IncidentCenterPage) renders the same facts as HTML; this class returns arrays and runs
 * the same actions through IncidentTeam, IncidentTickets and IncidentCenterService, so every place agrees.
 * Only staff with Incident access (PERM_INCIDENTS_MANAGE) get "needs you", alerts and actions.
 */
class IncidentFeed
{
    /** Browser pop-ups only for alerts newer than this; older unseen ones stay in the list. */
    const POPUP_MINUTES = 60;

    public static function canManage(int $adminId): bool
    {
        return $adminId > 0 && PermissionService::hasPermission($adminId, PermissionService::PERM_INCIDENTS_MANAGE);
    }

    /** What needs this admin, every open incident or one to review, warnings now, and new alerts. */
    public static function summary(int $adminId): array
    {
        $can = self::canManage($adminId);
        try {
            $list = Capsule::table(IncidentCenterService::TABLE)->whereIn('status', array_merge(IncidentCenterService::OPEN, [IncidentCenterService::POSSIBLE]))
                ->orderBy('id', 'desc')->limit(50)->get()->all();
        } catch (\Throwable $e) {
            $list = [];
        }
        $invited = self::invitedIds($adminId);
        $leads = IncidentTeam::names(array_filter(array_map(function ($i) { return (int) ($i->lead_admin_id ?? 0); }, $list)));
        $rows = [];
        foreach ($list as $inc) {
            $rows[] = self::row($inc, $leads, $invited, $can);
        }
        $needs = array_values(array_filter($rows, function ($r) { return $r['needs_you']; }));
        $warnings = self::warnings();
        $alerts = $can ? self::alerts($adminId, true, 10) : [];
        // 6.8.7: planned maintenance and notices from the status page are listed, not counted as open incidents.
        $open = array_filter($rows, function ($r) { return $r['status'] !== IncidentCenterService::POSSIBLE && $r['kind'] === 'incident'; });

        return [
            'can_manage' => $can,
            'counts' => [
                'needs_you' => count($needs),
                'open' => count($open),
                'no_lead' => count(array_filter($open, function ($r) { return $r['nobody_on_it']; })),
                'possible' => count(array_filter($rows, function ($r) { return $r['status'] === IncidentCenterService::POSSIBLE; })),
                'warnings' => count($warnings),
                'alerts' => count($alerts),
                // 6.10.88: servers that answer but cannot be read, so the app does not say "All clear" over them.
                'unwatched' => $can ? IncidentServersPage::unwatchedNow() : 0,
            ],
            'needs_you' => $needs,
            'incidents' => $rows,
            'warnings' => $warnings,
            'alerts' => $alerts,
        ];
    }

    /** One incident as the lists show it. */
    public static function row($inc, array $leads, array $invited, bool $can): array
    {
        $id = (int) $inc->id;
        $lead = (int) ($inc->lead_admin_id ?? 0);
        $label = IncidentCenterService::label($inc);
        $at = (string) ($inc->status === 'Resolved' ? ($inc->resolved_at ?? $inc->detected_at) : $inc->detected_at);
        $isInvited = in_array($id, $invited, true);
        $tone = IncidentCenterPage::TONES[$label] ?? IncidentCenterPage::TONES['Dismissed'];

        return [
            'id' => $id,
            'number' => (string) $inc->incident_num,
            'title' => DisplayText::plain($inc->title),
            'status' => (string) $inc->status,
            'label' => $label,
            'color' => $tone[0],
            'background' => $tone[1],
            'severity' => (string) $inc->severity,
            'kind' => IncidentCenterService::kindOf($inc),
            'server_id' => (int) ($inc->server_id ?? 0),
            'server_name' => (string) ($inc->server_name ?? ''),
            'lead_admin_id' => $lead ?: null,
            'lead_name' => $lead ? ($leads[$lead] ?? 'Admin #' . $lead) : null,
            'invited' => $isInvited,
            'tickets' => count(IncidentCenterService::ticketIds($inc)),
            'since' => $at,
            'age' => IncidentCenterPage::age($at),
            'nobody_on_it' => IncidentCenterService::needsLead($inc),
            'needs_you' => $can && ($inc->status === IncidentCenterService::POSSIBLE || IncidentCenterService::needsLead($inc) || $isInvited),
            'can_join' => $can && in_array($inc->status, IncidentCenterService::OPEN, true) && (!$lead || $isInvited),
            'link' => 'addonmodules.php?module=sahdevcloud&action=incidents&incident=' . $id,
        ];
    }

    /** Checks over a warning limit now, or over an incident limit but not for long enough yet. */
    public static function warnings(): array
    {
        $out = [];
        foreach (IncidentCenterPage::warningRows() as $r) {
            $out[] = [
                'server_id' => (int) $r->server_id,
                'server_name' => (string) ($r->server_name ?: 'Server #' . $r->server_id),
                'check' => DisplayText::plain(($r->kind === 'disk' ? 'Disk ' : '') . $r->name),
                'value' => IncidentCenterPage::checkValue($r),
                'level' => (string) $r->level,
                'since' => (string) $r->level_since,
                'age' => IncidentCenterPage::age((string) $r->level_since),
            ];
        }

        return $out;
    }

    /** This admin's alerts, newest first. "popup" = not seen and recent enough to show as a browser notification. */
    public static function alerts(int $adminId, bool $unseenOnly, int $limit = 30): array
    {
        try {
            $q = Capsule::table(IncidentTeam::ALERTS)->where('admin_id', $adminId);
            if ($unseenOnly) {
                $q->whereNull('seen_at');
            }
            $rows = $q->orderBy('id', 'desc')->limit(max(1, min(100, $limit)))->get()->all();
        } catch (\Throwable $e) {
            return [];
        }
        $recent = Carbon::now()->subMinutes(self::POPUP_MINUTES);
        $out = [];
        foreach ($rows as $a) {
            $seen = !empty($a->seen_at);
            $out[] = [
                'id' => (int) $a->id,
                'kind' => (string) $a->kind,
                'title' => (string) $a->title,
                'body' => (string) ($a->body ?? ''),
                'incident_id' => (int) ($a->incident_id ?? 0) ?: null,
                'server_id' => (int) ($a->server_id ?? 0) ?: null,
                'link' => (string) ($a->link ?? ''),
                'created_at' => (string) $a->created_at,
                'age' => IncidentCenterPage::age((string) $a->created_at),
                'seen' => $seen,
                'popup' => !$seen && Carbon::parse((string) $a->created_at)->gte($recent),
            ];
        }

        return $out;
    }

    /** Everything the app's incident page shows, and which actions this admin may take now. */
    public static function detail(int $id, int $adminId): ?array
    {
        $inc = Capsule::table(IncidentCenterService::TABLE)->where('id', $id)->first();
        if (!$inc) {
            return null;
        }
        $can = self::canManage($adminId);
        $people = IncidentTeam::people($id);
        $mine = null;
        foreach ($people as $p) {
            if ((int) $p->admin_id === $adminId) {
                $mine = $p;
            }
        }
        $lead = (int) ($inc->lead_admin_id ?? 0);
        $row = self::row($inc, $lead ? IncidentTeam::names([$lead]) : [], self::invitedIds($adminId), $can);
        $row += [
            'source' => (string) ($inc->source ?? ''),
            'summary' => DisplayText::plain($inc->root_cause_summary ?? ''),
            'steps' => $inc->status !== IncidentCenterService::POSSIBLE ? DisplayText::plain($inc->action_plan ?? '') : '',
            'share_with_ai' => !empty($inc->share_with_ai),
            'false_positive' => !empty($inc->false_positive),
            'my_role' => $mine ? (string) $mine->role : null,
        ];

        $checks = [];
        $ruleOptions = [];
        if ((int) ($inc->server_id ?? 0) > 0) {
            try {
                $found = Capsule::table(MonitorRules::CHECKS)->where('server_id', (int) $inc->server_id)->where('level', '!=', 'none')->orderBy('alerted', 'desc')->get()->all();
            } catch (\Throwable $e) {
                $found = [];
            }
            foreach ($found as $c) {
                $name = DisplayText::plain(($c->kind === 'disk' ? 'Disk ' : '') . $c->name);
                $checks[] = ['check' => $name, 'value' => IncidentCenterPage::checkValue($c), 'since' => (string) $c->level_since, 'level' => (int) $c->alerted ? 'incident' : 'warning'];
                $ruleOptions[] = ['value' => 'ignore|' . $c->kind . '|' . $c->name, 'label' => 'Ignore ' . $name . ' on this server'];
                if (!in_array($c->kind, MonitorRules::STATE_KINDS, true)) {
                    $ruleOptions[] = ['value' => 'limit|' . $c->kind . '|' . $c->name, 'label' => 'Raise the limit for ' . $name . ' on this server', 'needs_threshold' => true];
                }
            }
        }

        $ticketRows = IncidentTickets::rows($id);
        $info = IncidentCenterPage::tickets(array_map(function ($r) { return (int) $r->ticket_id; }, $ticketRows));
        $tickets = [];
        foreach ($ticketRows as $r) {
            $t = $info[(int) $r->ticket_id] ?? null;
            $tickets[] = [
                'ticket_id' => (int) $r->ticket_id,
                'tid' => $t ? (string) $t->tid : '',
                'subject' => $t ? DisplayText::plain($t->title) : 'Ticket #' . (int) $r->ticket_id,
                'client' => $t ? (string) $t->client : '',
                'ticket_status' => $t ? (string) $t->status : '',
                'state' => (string) $r->state,
                'confidence' => (string) $r->confidence,
                'confidence_label' => IncidentTickets::CONFIDENCE[$r->confidence] ?? (string) $r->confidence,
                'reason' => (string) ($r->reason ?? ''),
            ];
        }

        $timeline = [];
        foreach (IncidentCenterService::events($id, 30) as $ev) {
            $timeline[] = ['kind' => (string) $ev->kind, 'actor' => (string) ($ev->actor ?? ''), 'body' => DisplayText::plain($ev->body ?? ''), 'at' => (string) $ev->created_at, 'age' => IncidentCenterPage::age((string) $ev->created_at)];
        }

        $staff = [];
        if ($can) {
            foreach (IncidentTeam::names(array_diff(IncidentTeam::staffWithAccess(), [$adminId])) as $aid => $name) {
                $staff[] = ['admin_id' => (int) $aid, 'name' => (string) $name];
            }
        }

        return [
            'incident' => $row,
            'checks' => $checks,
            'people' => array_map(function ($p) { return ['admin_id' => (int) $p->admin_id, 'name' => (string) $p->name, 'role' => (string) $p->role, 'role_label' => IncidentTeam::ROLES[$p->role] ?? (string) $p->role]; }, $people),
            'tickets' => $tickets,
            'timeline' => $timeline,
            'staff' => $staff,
            'rule_options' => $ruleOptions,
            'actions' => $can ? self::actionsFor($inc, $mine) : [],
            'statuses' => array_map(function ($s) { return ['value' => $s, 'label' => IncidentCenterService::LABELS[$s]]; }, ['Active', 'Investigating', 'Monitoring', 'Resolved']),
        ];
    }

    /** The actions that fit the incident's state, the same the Incident Center page offers. */
    public static function actionsFor($inc, $mine): array
    {
        if ($inc->status === IncidentCenterService::POSSIBLE) {
            return ['confirm', 'dismiss', 'note'];
        }
        if ($inc->status === 'Resolved') {
            return ['reopen', 'note'];
        }
        $joined = $mine && $mine->role !== 'invited';

        return array_merge([$joined ? 'leave' : 'join'], ['invite', 'status', 'note', 'link', 'unlink', 'false_positive']);
    }

    /**
     * Run one action for this admin. $in holds the action's fields (see the mobile_incident_action notes in CODEBASE.md).
     * @return array{ok:bool,message:string}
     */
    public static function act(int $adminId, int $id, string $op, array $in): array
    {
        if (!self::canManage($adminId)) {
            return ['ok' => false, 'message' => 'Your role does not include Incident access.'];
        }
        $inc = Capsule::table(IncidentCenterService::TABLE)->where('id', $id)->first();
        if (!$inc) {
            return ['ok' => false, 'message' => 'Incident not found.'];
        }
        $actor = (string) (Capsule::table('tbladmins')->where('id', $adminId)->value('username') ?: 'admin #' . $adminId);
        $text = function ($key) use ($in) { return trim(mb_substr((string) ($in[$key] ?? ''), 0, 500)); };
        if ($op === 'join') {
            return IncidentTeam::join($id, $adminId);
        }
        if ($op === 'leave') {
            return IncidentTeam::leave($id, $adminId);
        }
        if ($op === 'invite') {
            return IncidentTeam::invite($id, $adminId, self::ids($in['admin_ids'] ?? []), $text('message'));
        }
        if ($op === 'note') {
            return IncidentCenterService::addNote($id, $actor, $text('text'), $adminId);
        }
        if ($op === 'confirm' || $op === 'dismiss' || $op === 'reopen' || $op === 'status') {
            $to = ['confirm' => 'Active', 'dismiss' => 'Resolved', 'reopen' => 'Active'][$op] ?? (string) ($in['status'] ?? '');
            $note = ['confirm' => 'Confirmed by staff.', 'dismiss' => 'Dismissed: not a real incident.'][$op] ?? $text('note');

            return IncidentCenterService::setStatus($id, $to, $actor, $note, $adminId);
        }
        if ($op === 'link' || $op === 'unlink' || $op === 'move') {
            return IncidentTickets::staffAction($id, $op, (string) ($in['ticket'] ?? ''), $actor, (int) ($in['to_incident'] ?? 0));
        }
        if ($op === 'false_positive') {
            $parts = explode('|', (string) ($in['rule'] ?? ''), 3);
            $rule = count($parts) === 3 ? ['change' => $parts[0], 'kind' => $parts[1], 'name' => $parts[2], 'server_id' => (int) $inc->server_id, 'threshold' => (string) ($in['threshold'] ?? '')] : [];

            return IncidentCenterService::dismissFalsePositive($id, $actor, $text('reason'), $rule);
        }

        return ['ok' => false, 'message' => 'Unknown incident action.'];
    }

    /** Ids from a JSON list or a form field ("3,5"): the app posts form fields. @return int[] */
    public static function ids($value): array
    {
        $list = is_array($value) ? $value : explode(',', (string) $value);

        return array_values(array_filter(array_map('intval', $list)));
    }

    private static function invitedIds(int $adminId): array
    {
        try {
            return array_map('intval', Capsule::table(IncidentTeam::PEOPLE)->where('admin_id', $adminId)->where('role', 'invited')->pluck('incident_id')->all());
        } catch (\Throwable $e) {
            return [];
        }
    }
}
