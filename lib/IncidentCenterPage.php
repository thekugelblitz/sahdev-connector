<?php

namespace SahdevCloud\Lib;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

use WHMCS\Database\Capsule;
use Carbon\Carbon;

require_once __DIR__ . '/IncidentCenterService.php';
require_once __DIR__ . '/IncidentTickets.php';
require_once __DIR__ . '/IncidentTeam.php';
require_once __DIR__ . '/MonitorRules.php';

/**
 * HTML for the Incident Center (incidents part): Overview, the incident list, Warnings, and one detail page per
 * incident (what Sahdev found, people, tickets, telling customers, timeline), plus the incident card in the WHMCS
 * ticket view. Every form posts to AdminController::incidents(), which checks the permission and CSRF; no field is
 * named "action" (the addon routes on it).
 */
class IncidentCenterPage
{
    /** label => [text colour, background] for the status chip; the same everywhere. */
    const TONES = [
        'Needs review' => ['#975a16', 'rgba(214,158,46,.16)'], 'Open' => ['#c53030', 'rgba(229,62,62,.14)'],
        'Being handled' => ['#2b6cb0', 'rgba(49,130,206,.14)'], 'Recovering' => ['#2c7a7b', 'rgba(56,178,172,.15)'],
        'Resolved' => ['#2f855a', 'rgba(72,187,120,.15)'], 'Dismissed' => ['#4a5568', 'rgba(160,174,192,.2)'], 'False positive' => ['#4a5568', 'rgba(160,174,192,.2)'],
        'Warning' => ['#975a16', 'rgba(214,158,46,.16)'],
    ];

    /**
     * @param array $ctx action_url (escaped, the Incident Center URL), csrf (token HTML), can_manage, admin_id, tab
     *                   (overview, incidents, warnings), incident (row for the detail page, or null), possible, active,
     *                   resolved (lists of rows), preview (broadcast preview or null)
     */
    public static function render(array $ctx): string
    {
        if (!empty($ctx['incident'])) {
            return self::detail($ctx['incident'], $ctx);
        }
        $tab = (string) ($ctx['tab'] ?? 'overview');
        if ($tab === 'warnings') {
            return self::warnings($ctx);
        }

        return $tab === 'incidents' ? self::listing($ctx) : self::overview($ctx);
    }

    /** The tab bar; servers and rules are rendered by the controller and MonitorRulesPage. */
    public static function tabs(string $current, string $actionUrl, array $counts): string
    {
        $tabs = ['overview' => 'Overview', 'incidents' => 'Incidents', 'warnings' => 'Warnings', 'servers' => 'Servers', 'rules' => 'Monitoring rules'];
        $h = '<ul class="nav nav-tabs sahdev-ui" style="margin-bottom: 18px;">';
        foreach ($tabs as $key => $label) {
            $n = (int) ($counts[$key] ?? 0);
            $h .= '<li' . ($key === $current ? ' class="active"' : '') . '><a href="' . $actionUrl . '&amp;tab=' . $key . '">' . $label
                . ($n > 0 ? ' <span class="badge" style="background: ' . ($key === 'warnings' ? '#d69e2e' : '#e53e3e') . ';">' . $n . '</span>' : '') . '</a></li>';
        }

        return $h . '</ul>';
    }

    /** Counts for the tab badges and the status strip. */
    public static function counts(array $ctx): array
    {
        $open = array_values($ctx['active'] ?? []);
        $noLead = array_filter($open, function ($i) { return IncidentCenterService::needsLead($i); });

        return ['incidents' => count($open) + count($ctx['possible'] ?? []), 'warnings' => count(self::warningRows()), 'no_lead' => count($noLead),
            'possible' => count($ctx['possible'] ?? []), 'open' => count($open)];
    }

    private static function overview(array $ctx): string
    {
        $c = self::counts($ctx);
        $me = (int) ($ctx['admin_id'] ?? 0);
        $invited = [];
        try {
            $invited = array_map('intval', Capsule::table(IncidentTeam::PEOPLE)->where('admin_id', $me)->where('role', 'invited')->pluck('incident_id')->all());
        } catch (\Throwable $e) {
        }
        $open = array_values($ctx['active'] ?? []);
        $needs = array_values(array_filter(array_merge($open, $ctx['possible'] ?? []), function ($i) use ($invited) {
            return $i->status === IncidentCenterService::POSSIBLE || IncidentCenterService::needsLead($i) || in_array((int) $i->id, $invited, true);
        }));
        $needIds = array_map(function ($i) { return (int) $i->id; }, $needs);
        $others = array_values(array_filter($open, function ($i) use ($needIds) { return !in_array((int) $i->id, $needIds, true); }));
        $clear = !$c['open'] && !$c['possible'] && !$c['warnings'];
        // Each number opens what it counts.
        $url = $ctx['action_url'];
        $h = '<div class="sahdev-ui" style="display: flex; gap: 10px; flex-wrap: wrap; margin-bottom: 16px;">';
        foreach ([['Open, nobody on it', $c['no_lead'], 'Open', '&amp;tab=overview#sdvNeeds'], ['Open', $c['open'], 'Being handled', '&amp;tab=incidents#sdvOpen'],
            ['Needs review', $c['possible'], 'Needs review', '&amp;tab=incidents#sdvReview'], ['Warnings', $c['warnings'], 'Warning', '&amp;tab=warnings']] as $s) {
            list($fg, $bg) = self::TONES[$s[2]];
            $h .= '<a href="' . $url . $s[3] . '" title="Show ' . self::e(strtolower($s[0])) . '" style="flex: 1; min-width: 150px; border-radius: 8px; padding: 12px 14px; display: block; text-decoration: none; background: '
                . ($s[1] > 0 ? $bg : 'var(--sdv-bg-surface, #f7fafc)') . ';">'
                . '<div style="font-size: 24px; font-weight: 700; color: ' . ($s[1] > 0 ? $fg : 'var(--sdv-text-muted, #a0aec0)') . ';">' . (int) $s[1] . '</div>'
                . '<div style="font-size: 12px; color: var(--sdv-text-muted, #718096);">' . self::e($s[0]) . ' <i class="fas fa-chevron-right" style="font-size: 9px;"></i></div></a>';
        }
        $h .= '</div>';
        if ($clear) {
            return $h . '<div style="text-align: center; padding: 36px 15px; color: var(--sdv-text-muted, #718096);"><i class="fas fa-shield-alt" style="font-size: 38px; color: #48bb78; display: block; margin-bottom: 10px;"></i>'
                . '<strong>All clear.</strong> No open incidents and no warnings.</div>';
        }
        $h .= self::rows($needs, $ctx, 'Needs attention', 'Nothing needs you right now.', '', 'sdvNeeds');
        if ($others) {
            $h .= self::rows($others, $ctx, 'Other open incidents', '', 'Someone is on these.');
        }
        if ($c['warnings']) {
            $h .= '<h4 class="sahdev-ui" style="margin: 0 0 6px;">Warnings <span class="text-muted" style="font-size: 13px;">(' . (int) $c['warnings'] . ')</span></h4>' . self::warnings($ctx);
        }

        return $h;
    }

    private static function listing(array $ctx): string
    {
        $h = '';
        if (!empty($ctx['possible'])) {
            $h .= self::rows(array_values($ctx['possible']), $ctx, 'Needs review', '', 'Found by counting tickets only, with no server problem confirmed. Open one to confirm or dismiss it. Never shown to the AI or clients.', 'sdvReview');
        }
        $h .= self::rows(array_values($ctx['active'] ?? []), $ctx, 'Open', 'No open incidents.', '', 'sdvOpen');

        return $h . self::rows(array_values($ctx['resolved'] ?? []), $ctx, 'Recently resolved', '');
    }

    /**
     * A compact list: status, severity, title (opens the detail page), server, lead, tickets, age, a quick action.
     * Staff with Incident access tick rows and close them as false positives, resolve or delete them in one go.
     */
    private static function rows(array $list, array $ctx, string $title, string $empty, string $hint = '', string $anchor = ''): string
    {
        static $lists = 0;
        if (!$list && $empty === '') {
            return '';
        }
        $manage = !empty($ctx['can_manage']);
        $leads = IncidentTeam::names(array_filter(array_map(function ($i) { return (int) ($i->lead_admin_id ?? 0); }, $list)));
        $h = '<div class="sahdev-ui"' . ($anchor !== '' ? ' id="' . $anchor . '"' : '') . ' style="margin-bottom: 22px;"><h4 style="margin: 0 0 6px;">' . self::e($title) . ' <span class="text-muted" style="font-size: 13px;">(' . count($list) . ')</span></h4>'
            . ($hint !== '' ? '<p class="text-muted" style="font-size: 12px; margin: 0 0 6px;">' . self::e($hint) . '</p>' : '');
        if (!$list) {
            return $h . '<p class="text-muted" style="font-size: 13px;">' . self::e($empty) . '</p></div>';
        }
        $fid = 'sdvBulk' . (++$lists);
        if ($manage) {
            $h .= self::bulkBar($ctx, $fid, $lists === 1);
        }
        $h .= '<div class="table-responsive"><table class="table table-hover" style="font-size: 13px; margin: 0;"><thead><tr>'
            . ($manage ? '<th style="width: 28px;"><input type="checkbox" aria-label="Select all in ' . self::e($title) . '" onclick="sdvBulkAll(this, \'' . $fid . '\')" /></th>' : '')
            . '<th>Status</th><th>Incident</th><th>Server</th><th>Who</th><th>Tickets</th><th>Age</th>'
            . ($manage ? '<th></th>' : '') . '</tr></thead><tbody>';
        foreach ($list as $inc) {
            $id = (int) $inc->id;
            $label = IncidentCenterService::label($inc);
            $lead = (int) ($inc->lead_admin_id ?? 0);
            $who = $lead ? self::e($leads[$lead] ?? 'Admin #' . $lead) : (IncidentCenterService::needsLead($inc) ? '<span style="color: #c53030; font-weight: 600;">Nobody yet</span>' : '<span class="text-muted">-</span>');
            $h .= '<tr>' . ($manage ? '<td><input type="checkbox" name="incident_ids[]" value="' . $id . '" form="' . $fid . '" aria-label="Select ' . self::e($inc->incident_num) . '" /></td>' : '')
                . '<td>' . self::chip($label) . ($inc->status !== 'Resolved' && $inc->status !== IncidentCenterService::POSSIBLE ? ' ' . self::severity((string) $inc->severity) : '') . '</td>'
                . '<td><a href="' . $ctx['action_url'] . '&amp;incident=' . $id . '" style="font-weight: 600;">' . DisplayText::label($inc->title) . '</a><div class="text-muted" style="font-size: 11px;">' . self::e($inc->incident_num) . '</div></td>'
                . '<td>' . self::e($inc->server_name ?: '-') . '</td><td>' . $who . '</td><td>' . count(IncidentCenterService::ticketIds($inc)) . '</td>'
                . '<td title="' . self::e(substr((string) $inc->detected_at, 0, 16)) . '">' . self::e(self::age((string) ($inc->status === 'Resolved' ? ($inc->resolved_at ?? $inc->detected_at) : $inc->detected_at))) . '</td>';
            if ($manage) {
                $quick = '';
                if (IncidentCenterService::needsLead($inc)) {
                    $quick = self::form($ctx, $id, '<button type="submit" name="incident_join" value="1" class="btn btn-primary btn-xs"><i class="fas fa-hand-paper"></i> I\'m on it</button>', '&amp;tab=incidents');
                } elseif ($inc->status === 'Resolved') {
                    $quick = self::form($ctx, $id, '<input type="hidden" name="new_status" value="Active" /><button type="submit" name="update_incident_status" value="1" class="btn btn-default btn-xs">Reopen</button>', '&amp;tab=incidents');
                }
                $h .= '<td style="white-space: nowrap;">' . $quick . '</td>';
            }
            $h .= '</tr>';
        }

        return $h . '</tbody></table></div></div>';
    }

    /** "With selected": close as false positive, resolve (dismiss one to review) or delete; asks before it posts. */
    private static function bulkBar(array $ctx, string $fid, bool $withScript): string
    {
        $tab = in_array($ctx['tab'] ?? '', ['overview', 'incidents'], true) ? $ctx['tab'] : 'incidents';
        $js = !$withScript ? '' : '<script>window.sdvBulkAll = function (box, fid) { document.querySelectorAll(\'input[form="\' + fid + \'"][name="incident_ids[]"]\').forEach(function (c) { c.checked = box.checked; }); };'
            . 'window.sdvBulkGo = function (f) { var n = document.querySelectorAll(\'input[form="\' + f.id + \'"][name="incident_ids[]"]:checked\').length;'
            . ' if (!n) { alert("Tick the incidents first."); return false; } var op = f.elements["bulk_op"].value;'
            . ' return confirm(op === "delete" ? "Delete " + n + " incident(s) for good? Their timeline, people and ticket links are deleted too. This cannot be undone."'
            . ' : (op === "false_positive" ? "Close " + n + " incident(s) as false positives?" : "Resolve " + n + " incident(s)?")); };</script>';

        return $js . '<form id="' . $fid . '" method="post" action="' . $ctx['action_url'] . '&amp;tab=' . $tab . '" style="display: flex; gap: 6px; align-items: center; flex-wrap: wrap; margin: 0 0 6px;">'
            . $ctx['csrf'] . '<span class="text-muted" style="font-size: 12px;">With selected:</span>'
            . '<select name="bulk_op" class="form-control input-sm" style="width: auto;" aria-label="What to do with the selected incidents">'
            . '<option value="false_positive">Close as false positive</option><option value="resolve">Resolve (dismiss if it needs review)</option><option value="delete">Delete for good</option></select>'
            . '<input type="text" name="bulk_reason" class="form-control input-sm" maxlength="500" placeholder="Reason (optional)" aria-label="Reason" style="width: 200px;" />'
            . '<button type="submit" name="incident_bulk" value="1" class="btn btn-default btn-sm" onclick="return sdvBulkGo(this.form);">Apply</button></form>';
    }

    /** Every check at warning level now (or waiting to become an incident), across servers. */
    private static function warnings(array $ctx): string
    {
        $rows = self::warningRows();
        $h = '<div class="sahdev-ui"><p class="text-muted" style="font-size: 12px;">Checks over a warning limit right now, or over an incident limit but not for long enough yet. Staff were alerted when each warning started. Change limits under Monitoring rules.</p>';
        if (!$rows) {
            return $h . '<p class="text-muted">No warnings right now.</p></div>';
        }
        $h .= '<div class="table-responsive"><table class="table table-condensed" style="font-size: 13px;"><thead><tr><th>Server</th><th>Check</th><th>Now</th><th>Since</th><th>Level</th><th></th></tr></thead><tbody>';
        foreach ($rows as $r) {
            $value = self::checkValue($r);
            $h .= '<tr><td>' . DisplayText::label($r->server_name ?: 'Server #' . $r->server_id) . '</td><td>' . DisplayText::label(($r->kind === 'disk' ? 'Disk ' : '') . $r->name) . '</td>'
                . '<td>' . self::e($value) . '</td><td>' . self::e(self::age((string) $r->level_since)) . '</td>'
                . '<td>' . ($r->level === 'incident' ? self::chip('Open', 'Becomes an incident soon') : self::chip('Warning')) . '</td>'
                . '<td><a href="' . $ctx['action_url'] . '&amp;tab=rules#sdvMonServer' . (int) $r->server_id . '">Adjust rule</a></td></tr>';
        }

        return $h . '</tbody></table></div></div>';
    }

    /** A check's reading as staff read it: "Down", "96%", "2.5× CPUs". */
    public static function checkValue($c): string
    {
        return in_array($c->kind, MonitorRules::STATE_KINDS, true) ? ($c->state === 'problem' ? 'Down' : (string) $c->state)
            : rtrim(rtrim(number_format((float) $c->value, 2, '.', ''), '0'), '.') . ($c->kind === 'load' ? '× CPUs' : '%');
    }

    public static function warningRows(): array
    {
        try {
            return Capsule::table(MonitorRules::CHECKS . ' as c')->leftJoin('tblservers as s', 's.id', '=', 'c.server_id')
                ->where('c.level', '!=', 'none')->where('c.alerted', 0)->orderBy('c.level_since')
                ->get(['c.server_id', 'c.kind', 'c.name', 'c.state', 'c.value', 'c.level', 'c.level_since', 's.name as server_name'])->all();
        } catch (\Throwable $e) {
            return [];
        }
    }

    /** One incident: header with the actions that fit its state, what was found, people, tickets, customers, timeline. */
    private static function detail($inc, array $ctx): string
    {
        $id = (int) $inc->id;
        $manage = !empty($ctx['can_manage']);
        $me = (int) ($ctx['admin_id'] ?? 0);
        $label = IncidentCenterService::label($inc);
        $possible = $inc->status === IncidentCenterService::POSSIBLE;
        $open = in_array($inc->status, IncidentCenterService::OPEN, true);
        $people = IncidentTeam::people($id);
        $mine = null;
        foreach ($people as $p) {
            if ((int) $p->admin_id === $me) {
                $mine = $p;
            }
        }
        $h = '<div class="sahdev-ui sahdev-incident-detail"><p style="margin: 0 0 10px;"><a href="' . $ctx['action_url'] . '&amp;tab=incidents"><i class="fas fa-arrow-left"></i> All incidents</a></p>'
            . '<div style="display: flex; justify-content: space-between; gap: 12px; flex-wrap: wrap; align-items: flex-start; margin-bottom: 14px;"><div>'
            . self::chip($label) . ' ' . (!$possible ? self::severity((string) $inc->severity) : '<span class="label label-default">Not confirmed</span>')
            . (!empty($inc->share_with_ai) && !$possible ? ' <span class="label label-info">AI may mention it</span>' : '')
            . '<h3 style="margin: 8px 0 4px;">' . DisplayText::label($inc->title) . '</h3><div class="text-muted" style="font-size: 12px;">' . self::e($inc->incident_num)
            . ' · Server <strong>' . self::e($inc->server_name ?: 'not known') . '</strong> · found ' . self::e(substr((string) $inc->detected_at, 0, 16)) . ' (' . self::e(self::age((string) $inc->detected_at)) . ' ago)'
            . ' · ' . self::e(['server_check' => 'by the server check', 'tickets' => 'by counting tickets', 'staff' => 'by staff'][$inc->source ?? 'tickets'] ?? '') . '</div></div>';
        if ($manage) {
            $h .= '<div style="display: flex; gap: 6px; flex-wrap: wrap;">' . self::actions($inc, $ctx, $mine) . '</div>';
        }
        $h .= '</div>';
        if ($manage && $open) {
            $h .= self::helpAndFalsePositive($inc, $ctx);
        }

        $h .= self::box('What Sahdev found', self::found($inc));
        $h .= self::box('People', self::peopleList($people, $inc));
        $h .= self::box('Tickets', self::ticketsBox($inc, $ctx));
        if ($manage && !$possible) {
            $h .= self::box('Tell customers', self::customersBox($inc, $ctx));
        }
        $h .= self::box('Timeline', self::timeline($inc, $ctx));
        if ($manage) {
            $h .= self::box('Clean up', self::cleanUp($inc, $ctx));
        }

        return $h . '</div>';
    }

    /** Mark a closed incident as a false positive, or delete any incident for good (asks first). */
    private static function cleanUp($inc, array $ctx): string
    {
        $id = (int) $inc->id;
        $h = '<div style="display: flex; gap: 10px; flex-wrap: wrap; align-items: center;">';
        if ($inc->status === 'Resolved' && empty($inc->false_positive)) {
            $h .= self::form($ctx, $id, '<input type="text" name="fp_reason" class="form-control input-sm" maxlength="500" placeholder="Why was it not real? (optional)" aria-label="Reason" style="width: 230px;" />'
                . '<input type="hidden" name="fp_rule" value="" /><button type="submit" name="incident_false_positive" value="1" class="btn btn-default btn-sm">Mark as false positive</button>', '', 'display: flex; gap: 4px;');
        } elseif ($inc->status === IncidentCenterService::POSSIBLE) {
            $h .= '<span class="text-muted" style="font-size: 12px;">Not a real problem? Use Dismiss at the top.</span>';
        } elseif ($inc->status !== 'Resolved') {
            $h .= '<span class="text-muted" style="font-size: 12px;">Not a real problem? Use "Not a real problem (false positive)" above, or tick it in the list to close several at once.</span>';
        }
        $h .= self::form($ctx, $id, '<button type="submit" name="incident_delete" value="1" class="btn btn-danger btn-sm" onclick="return confirm(\'Delete '
            . self::e($inc->incident_num) . ' for good? Its timeline, people and ticket links are deleted too. This cannot be undone.\');"><i class="fas fa-trash-alt"></i> Delete incident</button>', '&amp;tab=incidents');

        return $h . '</div><p class="text-muted" style="font-size: 12px; margin: 8px 0 0;">Deleting keeps nothing in Sahdev except a line in the module log. A status page entry it published is marked resolved; announcements stay in WHMCS.</p>';
    }

    /** The buttons that fit the state: confirm/dismiss to review, I'm on it/leave, status, AI switch, reopen. */
    private static function actions($inc, array $ctx, $mine): string
    {
        $id = (int) $inc->id;
        if ($inc->status === IncidentCenterService::POSSIBLE) {
            return self::form($ctx, $id, '<input type="hidden" name="new_status" value="Active" /><input type="hidden" name="status_note" value="Confirmed by staff." /><button type="submit" name="update_incident_status" value="1" class="btn btn-danger btn-sm"><i class="fas fa-check"></i> Confirm incident</button>')
                . self::form($ctx, $id, '<input type="hidden" name="new_status" value="Resolved" /><input type="hidden" name="status_note" value="Dismissed: not a real incident." /><button type="submit" name="update_incident_status" value="1" class="btn btn-default btn-sm"><i class="fas fa-times"></i> Dismiss</button>');
        }
        if ($inc->status === 'Resolved') {
            return self::form($ctx, $id, '<input type="hidden" name="new_status" value="Active" /><button type="submit" name="update_incident_status" value="1" class="btn btn-default btn-sm"><i class="fas fa-undo"></i> Reopen</button>');
        }
        $h = !$mine || $mine->role === 'invited'
            ? self::form($ctx, $id, '<button type="submit" name="incident_join" value="1" class="btn btn-primary btn-sm"><i class="fas fa-hand-paper"></i> I\'m on it</button>')
            : self::form($ctx, $id, '<button type="submit" name="incident_leave" value="1" class="btn btn-default btn-sm">Leave</button>');
        $options = '';
        foreach (['Active', 'Investigating', 'Monitoring', 'Resolved'] as $s) {
            $options .= '<option value="' . $s . '"' . ($s === $inc->status ? ' selected' : '') . '>' . IncidentCenterService::LABELS[$s] . '</option>';
        }
        $h .= self::form($ctx, $id, '<label class="sr-only" for="sdvIncStatus' . $id . '">Status</label><select id="sdvIncStatus' . $id . '" name="new_status" class="form-control input-sm" style="width: auto;">' . $options . '</select>'
            . '<input type="text" name="status_note" class="form-control input-sm" placeholder="Note (optional)" maxlength="500" style="width: 150px;" aria-label="Status note" />'
            . '<button type="submit" name="update_incident_status" value="1" class="btn btn-default btn-sm">Update</button>', '', 'display: flex; gap: 4px;');
        $shared = !empty($inc->share_with_ai);

        return $h . self::form($ctx, $id, '<input type="hidden" name="share_with_ai" value="' . ($shared ? '0' : '1') . '" /><button type="submit" name="set_incident_share" value="1" class="btn btn-' . ($shared ? 'default' : 'info') . ' btn-sm" title="'
            . ($shared ? 'The ticket AI tells clients on these tickets about this incident. Click to stop.' : 'Off: only staff see this incident. On: the ticket AI may tell clients on these tickets about it.') . '"><i class="fas fa-robot"></i> '
            . ($shared ? 'Stop AI mentioning it' : 'Let AI mention it') . '</button>');
    }

    /** "Ask for help" (pick admins, message) and "False positive" (reason, optional rule change), folded. */
    private static function helpAndFalsePositive($inc, array $ctx): string
    {
        $id = (int) $inc->id;
        $me = (int) ($ctx['admin_id'] ?? 0);
        $staff = IncidentTeam::names(array_diff(IncidentTeam::staffWithAccess(), [$me]));
        $boxes = '';
        foreach ($staff as $aid => $name) {
            $boxes .= '<label style="font-weight: normal; margin-right: 12px;"><input type="checkbox" name="invite_admins[]" value="' . (int) $aid . '" /> ' . self::e($name) . '</label>';
        }
        $h = '<div style="display: flex; gap: 10px; flex-wrap: wrap; margin-bottom: 14px;">'
            . '<details style="flex: 1; min-width: 280px; border: 1px solid var(--sdv-border, #e2e8f0); border-radius: 6px; padding: 8px 12px;"><summary style="cursor: pointer; font-weight: 600;"><i class="fas fa-user-plus"></i> Ask for help</summary>'
            . ($boxes === '' ? '<p class="text-muted" style="margin: 8px 0 0;">No other admin can handle incidents.</p>'
                : self::form($ctx, $id, '<div style="margin: 8px 0;">' . $boxes . '</div><input type="text" name="invite_message" class="form-control input-sm" maxlength="500" placeholder="What do you need? (optional)" aria-label="Message" style="margin-bottom: 6px;" />'
                    . '<button type="submit" name="incident_invite" value="1" class="btn btn-default btn-sm"><i class="fas fa-paper-plane"></i> Send alert</button>'))
            . '</details>';
        $checks = [];
        if ((int) ($inc->server_id ?? 0) > 0) {
            try {
                $checks = Capsule::table(MonitorRules::CHECKS)->where('server_id', (int) $inc->server_id)->where('level', '!=', 'none')->get()->all();
            } catch (\Throwable $e) {
            }
        }
        $opts = '<option value="">Keep the monitoring rules as they are</option>';
        foreach ($checks as $c) {
            $v = self::e($c->kind . '|' . $c->name);
            $label = ($c->kind === 'disk' ? 'Disk ' : '') . $c->name;
            $opts .= '<option value="ignore|' . $v . '">Ignore ' . self::e($label) . ' on this server</option>';
            if (!in_array($c->kind, MonitorRules::STATE_KINDS, true)) {
                $opts .= '<option value="limit|' . $v . '">Raise the limit for ' . self::e($label) . ' on this server</option>';
            }
        }
        $h .= '<details style="flex: 1; min-width: 280px; border: 1px solid var(--sdv-border, #e2e8f0); border-radius: 6px; padding: 8px 12px;"><summary style="cursor: pointer; font-weight: 600;"><i class="fas fa-ban"></i> Not a real problem (false positive)</summary>'
            . self::form($ctx, $id, '<input type="text" name="fp_reason" class="form-control input-sm" maxlength="500" placeholder="Why is it not real?" aria-label="Reason" style="margin: 8px 0 6px;" />'
                . '<select name="fp_rule" class="form-control input-sm" aria-label="Rule change" style="margin-bottom: 6px;">' . $opts . '</select>'
                . '<input type="number" name="fp_threshold" class="form-control input-sm" step="0.1" min="0" max="100" placeholder="New limit (for Raise the limit)" aria-label="New limit" style="margin-bottom: 6px;" />'
                . '<button type="submit" name="incident_false_positive" value="1" class="btn btn-default btn-sm" onclick="return confirm(\'Close this incident as a false positive?\');">Close as false positive</button>')
            . '</details></div>';

        return $h;
    }

    /** For server problems: each check that failed with its value and since when; otherwise the summary. */
    private static function found($inc): string
    {
        $h = '';
        if (($inc->source ?? '') === 'server_check' && (int) ($inc->server_id ?? 0) > 0) {
            try {
                $checks = Capsule::table(MonitorRules::CHECKS)->where('server_id', (int) $inc->server_id)->where('level', '!=', 'none')->orderBy('alerted', 'desc')->get()->all();
            } catch (\Throwable $e) {
                $checks = [];
            }
            if ($checks) {
                $h .= '<table class="table table-condensed" style="font-size: 13px; margin-bottom: 8px;"><thead><tr><th>Check</th><th>Now</th><th>Since</th><th>Level</th></tr></thead><tbody>';
                foreach ($checks as $c) {
                    $value = self::checkValue($c);
                    $h .= '<tr><td>' . DisplayText::label(($c->kind === 'disk' ? 'Disk ' : '') . $c->name) . '</td><td>' . self::e($value) . '</td><td>' . self::e(substr((string) $c->level_since, 0, 16)) . '</td>'
                        . '<td>' . ((int) $c->alerted ? self::chip('Open', 'Incident') : self::chip('Warning')) . '</td></tr>';
                }
                $h .= '</tbody></table>';
            } else {
                $h .= '<p style="color: #2f855a;"><i class="fas fa-check-circle"></i> Every check on this server is fine now.</p>';
            }
        }
        if (!empty($inc->root_cause_summary)) {
            $h .= '<div style="font-size: 13px;">' . nl2br(self::e($inc->root_cause_summary)) . '</div>';
        }
        if (!empty($inc->action_plan) && $inc->status !== IncidentCenterService::POSSIBLE) {
            $h .= '<div style="margin-top: 6px; font-size: 13px;"><strong>Suggested steps:</strong><br>' . nl2br(self::e($inc->action_plan)) . '</div>';
        }

        return $h !== '' ? $h : '<p class="text-muted">No details recorded.</p>';
    }

    private static function peopleList(array $people, $inc): string
    {
        if (!$people) {
            return $inc->status === 'Active' ? '<p style="color: #c53030; margin: 0;"><strong>Nobody is handling it yet.</strong> Everyone with Incident access was alerted.</p>' : '<p class="text-muted" style="margin: 0;">Nobody joined.</p>';
        }
        $h = '<div style="display: flex; gap: 8px; flex-wrap: wrap;">';
        foreach ($people as $p) {
            $h .= '<span style="border: 1px solid var(--sdv-border, #e2e8f0); border-radius: 16px; padding: 3px 10px; font-size: 13px;"><i class="fas fa-user"></i> ' . self::e($p->name)
                . ' <span class="text-muted">' . self::e(IncidentTeam::ROLES[$p->role] ?? $p->role) . '</span></span>';
        }

        return $h . '</div>';
    }

    /** Linked tickets (how sure, why, remove, move), "maybe related" ones (link or not related), add by number. */
    private static function ticketsBox($inc, array $ctx): string
    {
        $id = (int) $inc->id;
        $manage = !empty($ctx['can_manage']);
        $rows = IncidentTickets::rows($id);
        $map = self::tickets(array_map(function ($r) { return (int) $r->ticket_id; }, $rows));
        $others = [];
        if ($manage) {
            foreach (array_merge($ctx['active'] ?? [], $ctx['possible'] ?? []) as $o) {
                if ((int) $o->id !== $id) {
                    $others[(int) $o->id] = $o->incident_num . ' ' . mb_strimwidth((string) $o->title, 0, 40, '…');
                }
            }
        }
        $h = '';
        foreach (['linked' => 'Part of this incident', 'suggested' => 'Maybe related'] as $state => $title) {
            $list = array_values(array_filter($rows, function ($r) use ($state) { return $r->state === $state; }));
            if (!$list && $state === 'suggested') {
                continue;
            }
            $h .= '<h5 style="margin: 4px 0 6px; font-weight: 600;">' . $title . ' (' . count($list) . ')</h5>';
            if (!$list) {
                $h .= '<p class="text-muted" style="font-size: 13px;">' . (($inc->source ?? '') === 'server_check' ? 'No customer ticket reports this yet.' : 'No tickets.') . '</p>';
                continue;
            }
            $h .= '<div class="table-responsive"><table class="table table-condensed" style="font-size: 12px;"><thead><tr><th>Ticket</th><th>Subject</th><th>Client</th><th>Department</th><th>Opened</th><th>Status</th><th>Match</th><th>Why it is here</th>'
                . ($manage ? '<th></th>' : '') . '</tr></thead><tbody>';
            foreach (array_slice($list, 0, 100) as $r) {
                $t = $map[(int) $r->ticket_id] ?? null;
                if (!$t) {
                    $h .= '<tr><td colspan="' . ($manage ? 9 : 8) . '">Ticket ' . (int) $r->ticket_id . ' no longer exists</td></tr>';
                    continue;
                }
                $why = $r->confidence === 'cluster' ? self::reason($t, $inc) : (string) $r->reason;
                $h .= '<tr><td><a href="supporttickets.php?action=view&amp;id=' . (int) $t->id . '" target="_blank">#' . self::e($t->tid) . '</a></td><td>' . DisplayText::label($t->title) . '</td><td>' . DisplayText::label($t->client) . '</td>'
                    . '<td>' . DisplayText::label($t->department) . '</td><td>' . self::e(substr((string) $t->date, 0, 16)) . '</td><td>' . self::e($t->status) . '</td>'
                    . '<td>' . self::e(IncidentTickets::CONFIDENCE[$r->confidence] ?? $r->confidence) . '</td><td>' . self::e($why) . '</td>';
                if ($manage) {
                    $ref = '<input type="hidden" name="ticket_ref" value="' . (int) $t->id . '" />';
                    $btns = $state === 'suggested'
                        ? self::form($ctx, $id, $ref . '<input type="hidden" name="ticket_op" value="link" /><button type="submit" name="incident_ticket" value="1" class="btn btn-default btn-xs">Link</button>')
                        : '';
                    $btns .= self::form($ctx, $id, $ref . '<input type="hidden" name="ticket_op" value="unlink" /><button type="submit" name="incident_ticket" value="1" class="btn btn-link btn-xs">Not related</button>');
                    if ($state === 'linked' && $others) {
                        $sel = '<select name="move_to" class="form-control input-sm" style="width: 120px; display: inline-block;" aria-label="Move to">';
                        foreach ($others as $oid => $olabel) {
                            $sel .= '<option value="' . $oid . '">' . self::e($olabel) . '</option>';
                        }
                        $btns .= self::form($ctx, $id, $ref . '<input type="hidden" name="ticket_op" value="move" />' . $sel . '</select> <button type="submit" name="incident_ticket" value="1" class="btn btn-link btn-xs">Move</button>', '', 'display: inline-flex; gap: 2px;');
                    }
                    $h .= '<td style="white-space: nowrap;">' . $btns . '</td>';
                }
                $h .= '</tr>';
            }
            $h .= '</tbody></table></div>';
        }
        if ($manage) {
            $h .= self::form($ctx, $id, '<input type="hidden" name="ticket_op" value="link" /><input type="text" name="ticket_ref" class="form-control input-sm" style="width: 200px;" placeholder="Ticket number, e.g. ABC-123456" aria-label="Ticket number" />'
                . '<button type="submit" name="incident_ticket" value="1" class="btn btn-default btn-sm"><i class="fas fa-link"></i> Add ticket</button>', '', 'display: flex; gap: 6px;');
        }

        return $h;
    }

    /** Reply to every linked ticket, publish on the WHMCS status page, publish an announcement. Staff write every word. */
    private static function customersBox($inc, array $ctx): string
    {
        $id = (int) $inc->id;
        $preview = (isset($ctx['preview']['id']) && (int) $ctx['preview']['id'] === $id) ? $ctx['preview'] : null;
        $h = self::broadcastBox($inc, $ctx, $preview, '<form method="post" action="' . $ctx['action_url'] . '&amp;incident=' . $id . '" style="margin:0;">' . $ctx['csrf'] . '<input type="hidden" name="incident_id" value="' . $id . '" />', IncidentCenterService::ticketStatuses());
        $issue = !empty($inc->network_issue_id);
        $ann = !empty($inc->announcement_id);
        $public = "We are investigating a problem affecting services on " . ($inc->server_name ?: 'one of our servers') . ". We will post updates here.";
        $h .= '<div style="display: flex; gap: 10px; flex-wrap: wrap; margin-top: 12px;">'
            . '<details style="flex: 1; min-width: 280px; border: 1px solid var(--sdv-border, #e2e8f0); border-radius: 6px; padding: 8px 12px;"' . ($issue ? ' open' : '') . '><summary style="cursor: pointer; font-weight: 600;"><i class="fas fa-signal"></i> WHMCS status page' . ($issue ? ' <span class="label label-success">Published</span>' : '') . '</summary>'
            . self::form($ctx, $id, '<input type="text" name="issue_title" class="form-control input-sm" maxlength="200" value="' . self::e($inc->title) . '" aria-label="Title for customers" style="margin: 8px 0 6px;" />'
                . '<textarea name="issue_text" class="form-control" rows="3" maxlength="10000" aria-label="Text for customers" style="font-size: 12px; margin-bottom: 6px;">' . self::e($public) . '</textarea>'
                . '<p class="text-muted" style="font-size: 11px; margin: 0 0 6px;">Shown on the WHMCS Network Issues page. Its status follows this incident and it is marked resolved with it.</p>'
                . '<button type="submit" name="incident_publish_issue" value="1" class="btn btn-default btn-sm">' . ($issue ? 'Update' : 'Publish') . '</button>')
            . '</details>'
            . '<details style="flex: 1; min-width: 280px; border: 1px solid var(--sdv-border, #e2e8f0); border-radius: 6px; padding: 8px 12px;"' . ($ann ? ' open' : '') . '><summary style="cursor: pointer; font-weight: 600;"><i class="fas fa-bullhorn"></i> Announcement' . ($ann ? ' <span class="label label-success">Published</span>' : '') . '</summary>'
            . self::form($ctx, $id, '<input type="text" name="ann_title" class="form-control input-sm" maxlength="200" value="' . self::e($inc->title) . '" aria-label="Announcement title" style="margin: 8px 0 6px;" />'
                . '<textarea name="ann_text" class="form-control" rows="3" maxlength="20000" aria-label="Announcement text" style="font-size: 12px; margin-bottom: 6px;">' . self::e($public) . '</textarea>'
                . '<button type="submit" name="incident_publish_announcement" value="1" class="btn btn-default btn-sm">' . ($ann ? 'Update' : 'Publish') . '</button>')
            . '</details></div>';

        return $h;
    }

    private static function timeline($inc, array $ctx): string
    {
        $id = (int) $inc->id;
        $h = !empty($ctx['can_manage']) ? self::form($ctx, $id, '<input type="text" name="note_text" class="form-control input-sm" maxlength="2000" placeholder="Add a note for the team" aria-label="Note" />'
            . '<button type="submit" name="incident_note" value="1" class="btn btn-default btn-sm">Add note</button>', '', 'display: flex; gap: 6px; margin-bottom: 10px;') : '';
        $events = IncidentCenterService::events($id, 60);
        if (!$events) {
            return $h . '<p class="text-muted">Nothing yet.</p>';
        }
        $icons = ['opened' => 'fa-bolt', 'status' => 'fa-exchange-alt', 'note' => 'fa-sticky-note', 'people' => 'fa-user', 'check' => 'fa-heartbeat', 'tickets_added' => 'fa-ticket-alt',
            'tickets_removed' => 'fa-unlink', 'broadcast_sent' => 'fa-paper-plane', 'publish' => 'fa-bullhorn', 'reminder' => 'fa-bell', 'share' => 'fa-robot', 'rule' => 'fa-sliders-h'];
        $h .= '<ul style="list-style: none; padding: 0; margin: 0; font-size: 13px;">';
        foreach ($events as $ev) {
            $note = $ev->kind === 'note';
            $h .= '<li style="padding: 6px 0; border-bottom: 1px solid var(--sdv-border, #edf2f7);' . ($note ? ' background: rgba(214,158,46,.07);' : '') . '">'
                . '<i class="fas ' . ($icons[$ev->kind] ?? 'fa-circle') . '" style="width: 18px; color: var(--sdv-text-muted, #a0aec0);"></i> '
                . '<span class="text-muted" style="font-size: 12px;">' . self::e(substr((string) $ev->created_at, 0, 16)) . ' · ' . self::e($ev->actor) . '</span><br>'
                . nl2br(self::e(mb_strimwidth((string) $ev->body, 0, 1000, '…'))) . '</li>';
        }

        return $h . '</ul>';
    }

    /**
     * The incident card in the WHMCS ticket view (above the Sahdev AI panel): which incident this ticket belongs to
     * (or may belong to), who leads it, I'm on it, and "Reply about this incident" (fills the AI reply box).
     */
    public static function ticketCard(int $ticketId, int $adminId, bool $canManage): string
    {
        $incidents = IncidentTickets::forTicket($ticketId);
        if (!$incidents) {
            return '';
        }
        $leads = IncidentTeam::names(array_filter(array_map(function ($i) { return (int) ($i->lead_admin_id ?? 0); }, $incidents)));
        $h = '<div class="sahdev-ui sahdev-incident-card" style="margin-top: 15px;">';
        foreach (array_slice($incidents, 0, 2) as $inc) {
            $id = (int) $inc->id;
            $suggested = $inc->link_state === 'suggested';
            $label = IncidentCenterService::label($inc);
            $list = $label === 'Needs review' ? 'Needs review' : $label;
            list($fg, $bg) = self::TONES[$list] ?? self::TONES['Open'];
            $lead = (int) ($inc->lead_admin_id ?? 0);
            $facts = 'Incident ' . $inc->incident_num . ': ' . $inc->title . '. Status: ' . $label . '. Server: ' . ($inc->server_name ?: 'not known') . '. Found at ' . substr((string) $inc->detected_at, 0, 16) . '.';
            $h .= '<div style="border: 1px solid ' . $bg . '; border-left: 4px solid ' . $fg . '; border-radius: 6px; padding: 10px 12px; margin-bottom: 8px; background: var(--sdv-bg-surface, #fff);" data-sdv-incident="' . $id . '">'
                . '<div style="display: flex; justify-content: space-between; gap: 10px; flex-wrap: wrap; align-items: center;"><div>'
                . ($suggested ? '<span class="label label-default">May be related</span> ' : '') . self::chip($label)
                . ' <strong>' . DisplayText::label($inc->title) . '</strong> <span class="text-muted" style="font-size: 12px;">' . self::e($inc->incident_num)
                . ' · ' . ($lead ? 'Lead: ' . self::e($leads[$lead] ?? 'Admin #' . $lead) : ($inc->status === 'Active' ? '<span style="color: #c53030;">nobody on it yet</span>' : '')) . '</span>'
                . ($suggested ? '<div class="text-muted" style="font-size: 12px; margin-top: 3px;">' . self::e((string) $inc->link_reason) . '</div>' : '') . '</div>'
                . '<div style="display: flex; gap: 6px; flex-wrap: wrap;">';
            if ($canManage) {
                if ($suggested) {
                    $h .= '<button type="button" class="btn btn-default btn-xs" data-sdv-inc-op="link">Link to incident</button><button type="button" class="btn btn-link btn-xs" data-sdv-inc-op="unlink">Not related</button>';
                } else {
                    if (in_array($inc->status, IncidentCenterService::OPEN, true)) {
                        $h .= '<button type="button" class="btn btn-primary btn-xs" data-sdv-inc-op="join"><i class="fas fa-hand-paper"></i> I\'m on it</button>';
                    }
                    $h .= '<button type="button" class="btn btn-link btn-xs" data-sdv-inc-op="unlink">Not related</button>';
                }
            }
            $h .= '<a class="btn btn-default btn-xs" href="addonmodules.php?module=sahdevcloud&amp;action=incidents&amp;incident=' . $id . '" target="_blank"><i class="fas fa-external-link-alt"></i> Open incident</a></div></div>';
            if (!$suggested && $inc->status !== IncidentCenterService::POSSIBLE) {
                $h .= '<div style="display: flex; gap: 6px; margin-top: 8px;"><input type="text" class="form-control input-sm" data-sdv-inc-instruction maxlength="1000" placeholder="Reply about this incident: anything to add? (optional, e.g. \'say we expect it fixed within an hour\')" aria-label="Instruction for the reply" />'
                    . '<button type="button" class="btn btn-default btn-sm" data-sdv-inc-op="reply" data-sdv-facts="' . self::e($facts) . '" style="white-space: nowrap;"><i class="fas fa-magic"></i> Draft reply</button></div>';
            }
            $h .= '<div class="text-muted" data-sdv-inc-msg style="font-size: 12px; margin-top: 4px;"></div></div>';
        }

        return $h . '</div>';
    }

    /** A small form that posts to the incident's detail page (or $suffix) with its id. */
    private static function form(array $ctx, int $id, string $inner, string $suffix = '', string $style = ''): string
    {
        return '<form method="post" action="' . $ctx['action_url'] . ($suffix !== '' ? $suffix : '&amp;incident=' . $id) . '" style="margin: 0; display: inline-block;' . $style . '">'
            . $ctx['csrf'] . '<input type="hidden" name="incident_id" value="' . $id . '" />' . $inner . '</form>';
    }

    private static function box(string $title, string $inner): string
    {
        return '<div style="border: 1px solid var(--sdv-border, #e2e8f0); border-radius: 8px; padding: 12px 14px; margin-bottom: 14px; background: var(--sdv-bg-surface, #fff);">'
            . '<h4 style="margin: 0 0 10px; font-size: 15px;">' . self::e($title) . '</h4>' . $inner . '</div>';
    }

    public static function chip(string $label, string $text = ''): string
    {
        list($fg, $bg) = self::TONES[$label] ?? self::TONES['Dismissed'];

        return '<span style="display: inline-block; padding: 2px 9px; border-radius: 10px; font-size: 11px; font-weight: 700; color: ' . $fg . '; background: ' . $bg . ';">' . self::e($text !== '' ? $text : $label) . '</span>';
    }

    private static function severity(string $severity): string
    {
        $tone = ['Critical' => 'danger', 'High' => 'warning', 'Medium' => 'info', 'Low' => 'default'][$severity] ?? 'default';

        return '<span class="label label-' . $tone . '" style="font-size: 10px;">' . self::e($severity) . '</span>';
    }

    /** "5 min", "3 h", "2 d" since the time given. */
    public static function age(string $at): string
    {
        if ($at === '') {
            return '-';
        }
        try {
            $s = Carbon::parse($at)->diffInSeconds(Carbon::now());
        } catch (\Throwable $e) {
            return '-';
        }

        return $s < 3600 ? max(1, (int) floor($s / 60)) . ' min' : ($s < 86400 ? (int) floor($s / 3600) . ' h' : (int) floor($s / 86400) . ' d');
    }

    private static function broadcastBox($inc, array $ctx, ?array $preview, string $form, array $statuses): string
    {
        $message = $preview ? (string) $preview['message'] : (string) ($inc->broadcast_template ?? '');
        $after = $preview ? (string) $preview['after_status'] : 'Answered';
        $closed = $preview && !empty($preview['include_closed']);
        $id = (int) $inc->id;
        $options = '<option value=""' . ($after === '' ? ' selected' : '') . '>Keep each ticket\'s status</option>';
        foreach ($statuses as $s) {
            $options .= '<option value="' . self::e($s) . '"' . ($s === $after ? ' selected' : '') . '>Set to ' . self::e($s) . '</option>';
        }
        $h = '<div style="margin-top: 12px; background: var(--sdv-bg-surface, #fff); border: 1px solid var(--sdv-border, #edf2f7); border-radius: 5px; padding: 10px;">'
            . '<div style="font-size: 12px; font-weight: 700; color: #2b6cb0; margin-bottom: 5px;"><i class="fas fa-bullhorn"></i> Reply to all tickets</div>'
            . $form
            . '<label class="sr-only" for="sdvIncMsg' . $id . '">Message</label><textarea id="sdvIncMsg' . $id . '" name="broadcast_message" class="form-control" rows="5" maxlength="20000" style="font-size: 12px;">' . self::e($message) . '</textarea>'
            . '<div style="font-size: 11px; color: var(--sdv-text-muted, #718096); margin: 4px 0 6px;">{{CLIENT_NAME}} becomes each client\'s first name. Each client gets the normal WHMCS reply email.</div>'
            . '<div style="display: flex; gap: 10px; align-items: center; flex-wrap: wrap;">'
            . '<label class="sr-only" for="sdvIncAfter' . $id . '">Ticket status after reply</label><select id="sdvIncAfter' . $id . '" name="after_status" class="form-control input-sm" style="width: auto;">' . $options . '</select>'
            . '<label style="font-size: 12px; font-weight: normal; margin: 0;"><input type="checkbox" name="include_closed" value="1"' . ($closed ? ' checked' : '') . ' /> Include closed tickets</label>'
            . '<button type="submit" name="broadcast_preview" value="1" class="btn btn-default btn-sm"><i class="fas fa-eye"></i> Preview</button></div></form>';

        if ($preview) {
            $send = array_filter($preview['rows'], function ($r) { return $r['action'] === 'send'; });
            $h .= '<table class="table table-condensed" style="font-size: 12px; margin: 10px 0 6px;"><thead><tr><th>Ticket</th><th>Client</th><th>Status</th><th>Result</th></tr></thead><tbody>';
            foreach ($preview['rows'] as $r) {
                $h .= '<tr><td>#' . self::e($r['tid']) . '</td><td>' . DisplayText::label($r['client']) . '</td><td>' . self::e($r['status']) . '</td><td>'
                    . ($r['action'] === 'send' ? '<span style="color: #2f855a;">Will send</span>' : '<span style="color: #718096;">Skip: ' . self::e($r['reason']) . '</span>') . '</td></tr>';
            }
            $h .= '</tbody></table>';
            if ($send) {
                $h .= $form . '<input type="hidden" name="broadcast_message" value="' . self::e($message) . '" />'
                    . '<input type="hidden" name="after_status" value="' . self::e($after) . '" />'
                    . ($closed ? '<input type="hidden" name="include_closed" value="1" />' : '')
                    . '<button type="submit" name="apply_broadcast_reply" value="1" class="btn btn-primary btn-sm" onclick="return confirm(\'Send this reply to ' . count($send) . ' ticket(s)? Clients get it by email.\');">'
                    . '<i class="fas fa-paper-plane"></i> Send to ' . count($send) . ' ticket(s)</button></form>';
            } else {
                $h .= '<div style="font-size: 12px;">No ticket would receive this message.</div>';
            }
        }

        return $h . '</div>';
    }

    /**
     * id => {tid, title, status, client, department, date, plus what links it to a server: domain and server of the
     * service it names, the client's active servers and its AI tags} for the listed tickets.
     */
    public static function tickets(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if (!$ids) {
            return [];
        }
        $out = [];
        try {
            $schema = Capsule::schema();
            $query = Capsule::table('tbltickets as t')->leftJoin('tblclients as c', 'c.id', '=', 't.userid')->whereIn('t.id', $ids);
            $cols = ['t.id', 't.tid', 't.title', 't.status', 't.name', 't.date', 't.userid', 't.service', 'c.firstname', 'c.lastname'];
            if ($schema->hasTable('tblticketdepartments')) {
                $query->leftJoin('tblticketdepartments as d', 'd.id', '=', 't.did');
                $cols[] = 'd.name as department';
            }
            if ($schema->hasTable('tblsahdevcli_sentiment') && $schema->hasColumn('tblsahdevcli_sentiment', 'ai_tags_json')) {
                $query->leftJoin('tblsahdevcli_sentiment as s', 's.ticket_id', '=', 't.id');
                $cols[] = 's.ai_tags_json';
            }
            $hostIds = [];
            $userIds = [];
            foreach ($query->get($cols) as $r) {
                $r->client = trim(((string) ($r->firstname ?? '')) . ' ' . ((string) ($r->lastname ?? ''))) ?: (string) ($r->name ?? '');
                $r->department = (string) ($r->department ?? '');
                $tags = json_decode((string) ($r->ai_tags_json ?? ''), true);
                $r->tags = is_array($tags) ? array_values(array_filter($tags, 'is_string')) : [];
                $r->host_id = preg_match('/^S([0-9]+)$/i', (string) $r->service, $m) ? (int) $m[1] : 0;
                $r->servers = [];
                $hostIds[] = $r->host_id;
                $userIds[] = (int) $r->userid;
                $out[(int) $r->id] = $r;
            }
        } catch (\Throwable $e) {
            return $out;
        }
        // Separate, so the table above still shows when the server links cannot be read.
        try {
            if (Capsule::schema()->hasTable('tblhosting')) {
                $hosts = Capsule::table('tblhosting')->whereIn('id', array_filter($hostIds))->get(['id', 'domain', 'server'])->keyBy('id');
                $byUser = [];
                foreach (Capsule::table('tblhosting')->whereIn('userid', array_filter($userIds))->whereIn('domainstatus', ['Active', 'Suspended'])
                    ->where('server', '>', 0)->get(['userid', 'server']) as $h) {
                    $byUser[(int) $h->userid][(int) $h->server] = true;
                }
                foreach ($out as $r) {
                    $r->host = $hosts[$r->host_id] ?? null;
                    $r->servers = array_keys($byUser[(int) $r->userid] ?? []);
                }
            }
        } catch (\Throwable $e) {
        }

        return $out;
    }

    /** Why a ticket is in an incident, by the same links IncidentDetectionService::serverIdsFor() uses. */
    private static function reason($t, $inc): string
    {
        $sid = (int) ($inc->server_id ?? 0);
        $other = function ($server) use ($sid) {
            return $sid > 0 && (int) $server !== $sid ? ' (a different server)' : '';
        };
        if (!empty($t->host)) {
            $why = 'Service named: ' . ((string) $t->host->domain !== '' ? $t->host->domain : 'service ' . (int) $t->host_id) . $other($t->host->server);
        } elseif (count($t->servers ?? []) === 1) {
            $why = "Client's only server" . $other($t->servers[0]);
        } elseif (count($t->servers ?? []) > 1) {
            $why = 'Client has services on ' . count($t->servers) . ' servers (older rule)';
        } else {
            $why = 'No server link (older rule)';
        }

        return $why . (!empty($t->tags) ? '; AI tags: ' . implode(', ', array_slice($t->tags, 0, 4)) : '');
    }

    private static function e($v): string
    {
        return htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
