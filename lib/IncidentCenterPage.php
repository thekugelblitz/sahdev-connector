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
require_once __DIR__ . '/IncidentServersPage.php';
require_once __DIR__ . '/ServerCheckLog.php';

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

    /** label => pill tone in the Incident Center (ui/incident-center.css): red open, amber needs a person, green settled. */
    const PILLS = ['Needs review' => 'is-warn', 'Open' => 'is-bad', 'Being handled' => 'is-warn', 'Recovering' => 'is-ok', 'Resolved' => 'is-ok',
        'Dismissed' => '', 'False positive' => '', 'Warning' => 'is-warn'];

    /** The Incident Center stylesheet, once per page. */
    public static function assets(): string
    {
        static $done = false;
        if ($done) {
            return '';
        }
        $done = true;
        $css = @file_get_contents(dirname(__DIR__) . '/ui/incident-center.css');
        // "Poll servers now" in the background (6.10.71).
        $js = @file_get_contents(dirname(__DIR__) . '/ui/incident-poll.js');

        return ($css ? '<style>' . $css . '</style>' : '') . ($js ? '<script>' . $js . '</script>' : '');
    }

    /**
     * The page head: title, one line that says how things stand, and the page's actions.
     * @param array $ctx action_url, csrf, counts (from counts()), can_manage (incidents), can_settings (servers and roles)
     */
    public static function head(array $ctx): string
    {
        $c = $ctx['counts'];
        $needs = (int) $c['no_lead'] + (int) $c['possible'];
        if ($needs > 0) {
            $line = '<span class="ic-dot is-bad" aria-hidden="true"></span><span><strong>' . $needs . ' need' . ($needs === 1 ? 's' : '') . ' a person</strong>'
                . ' · ' . (int) $c['open'] . ' open · ' . (int) $c['warnings'] . ' warning' . ((int) $c['warnings'] === 1 ? '' : 's') . '</span>';
        } elseif ($c['open'] > 0) {
            // Nothing needs a person here, so each open incident is either led by someone or recovering (6.8.4).
            $recovering = min((int) ($c['recovering'] ?? 0), (int) $c['open']);
            $parts = array_filter([(int) $c['open'] - $recovering > 0 ? ((int) $c['open'] - $recovering) . ' being handled' : '', $recovering > 0 ? $recovering . ' recovering' : '']);
            $line = '<span class="ic-dot is-warn" aria-hidden="true"></span><span><strong>' . (int) $c['open'] . ' open</strong> · ' . implode(' · ', $parts)
                . ((int) $c['warnings'] ? ' · ' . (int) $c['warnings'] . ' warning' . ((int) $c['warnings'] === 1 ? '' : 's') : '') . '</span>';
        } elseif ($c['warnings'] > 0) {
            $line = '<span class="ic-dot is-warn" aria-hidden="true"></span><span>No incidents · <strong>' . (int) $c['warnings'] . ' warning' . ((int) $c['warnings'] === 1 ? '' : 's') . '</strong></span>';
        } elseif (($u = (int) ($ctx['unwatched'] ?? 0)) > 0) {
            // A server Sahdev cannot read raises no alert, so the silence is not "All clear".
            $line = '<span class="ic-dot is-warn" aria-hidden="true"></span><span>No incidents and no warnings · <strong>' . $u . ' server' . ($u === 1 ? '' : 's') . ' not watched</strong></span>';
        } else {
            $line = '<span class="ic-dot is-ok" aria-hidden="true"></span><span><strong>All clear.</strong> No incidents and no warnings.</span>';
        }
        $url = $ctx['action_url'];
        $actions = '';
        if (!empty($ctx['can_settings']) || !empty($ctx['can_manage'])) {
            // Monitoring rules is the fifth tab; only the server settings need a shortcut.
            $actions .= '<a class="ic-btn is-sm" href="' . $url . '&amp;tab=servers&amp;settings=1#sdvServerSettings"><i class="fas fa-sliders-h" aria-hidden="true"></i> Servers &amp; roles</a>';
        }
        if (!empty($ctx['can_manage'])) {
            $actions .= '<form method="post" action="' . $url . '">' . $ctx['csrf'] . '<button type="submit" name="trigger_cluster_eval" value="1" class="ic-btn is-sm" title="Look for ticket surges now">'
                . '<i class="fas fa-search" aria-hidden="true"></i> Scan ticket surges</button></form>';
        }
        // With the watched servers' ids on the button, ui/incident-poll.js checks them one by one without a page load.
        $pollIds = implode(',', array_filter(array_map('intval', (array) ($ctx['poll_ids'] ?? []))));
        $bg = $pollIds === '' ? '' : ' data-sdv-poll="' . $pollIds . '" data-sdv-token="' . self::e(function_exists('generate_token') ? generate_token('plain') : '') . '"';
        $actions .= '<form method="post" action="' . $url . '">' . $ctx['csrf'] . '<button type="submit" name="trigger_server_poll" value="1" class="ic-btn is-primary is-sm"' . $bg . '>'
            . '<i class="fas fa-sync-alt" aria-hidden="true"></i> Poll servers now</button></form>';

        return '<header class="ic-head"><div><h2 class="ic-title">Incident Center</h2><div class="ic-status" role="status">' . $line . '</div></div>'
            . '<div class="ic-actions">' . $actions . '</div></header>';
    }

    /**
     * @param array $ctx action_url (escaped, the Incident Center URL), csrf (token HTML), can_manage, admin_id, tab
     *                   (overview, incidents, warnings), incident (row for the detail page, or null), possible, active,
     *                   resolved (lists of rows), preview (broadcast preview or null), servers_summary (rows from
     *                   IncidentServersPage::summary, for the Overview's server column)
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

    /** The tab bar; servers and rules are rendered by IncidentServersPage and MonitorRulesPage. */
    public static function tabs(string $current, string $actionUrl, array $counts): string
    {
        $tabs = ['overview' => 'Overview', 'incidents' => 'Incidents', 'warnings' => 'Warnings', 'servers' => 'Servers', 'rules' => 'Monitoring rules', 'sounds' => 'Alert sounds'];
        $h = '<nav aria-label="Incident Center"><ul class="ic-tabs">';
        foreach ($tabs as $key => $label) {
            $n = (int) ($counts[$key] ?? 0);
            $h .= '<li><a href="' . $actionUrl . '&amp;tab=' . $key . '"' . ($key === $current ? ' aria-current="page"' : '') . '>' . $label
                . ($n > 0 ? ' <span class="ic-count' . ($key === 'warnings' ? ' is-warn' : '') . '">' . $n . '</span>' : '') . '</a></li>';
        }

        return $h . '</ul></nav>';
    }

    /** Counts for the tab badges and the status strip. */
    public static function counts(array $ctx): array
    {
        // 6.8.7: planned maintenance and notices from the status page are listed, not counted as open incidents.
        $open = array_values(array_filter($ctx['active'] ?? [], function ($i) { return IncidentCenterService::kindOf($i) === 'incident'; }));
        $noLead = array_filter($open, function ($i) { return IncidentCenterService::needsLead($i); });

        return ['incidents' => count($open) + count($ctx['possible'] ?? []), 'warnings' => count(self::warningRows()), 'no_lead' => count($noLead),
            'possible' => count($ctx['possible'] ?? []), 'open' => count($open),
            'recovering' => count(array_filter($open, function ($i) { return $i->status === 'Monitoring'; }))];
    }

    /** Overview: the numbers (each opens what it counts), what needs a person, other open incidents, warnings; servers on the right. */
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
        $url = $ctx['action_url'];
        $h = '<div class="ic-strip" role="list">';
        foreach ([['Nobody on it', $c['no_lead'], 'is-bad', '&amp;tab=overview#sdvNeeds'], ['Open', $c['open'], 'is-bad', '&amp;tab=incidents#sdvOpen'],
            ['To review', $c['possible'], 'is-warn', '&amp;tab=incidents#sdvReview'], ['Warnings', $c['warnings'], 'is-warn', '&amp;tab=warnings']] as $s) {
            // Numbers stay ink; a status dot by the label says when one matters (Three Signals: the colour lives in dots and pills).
            $h .= '<a class="ic-stat" role="listitem" href="' . $url . $s[3] . '" title="Show ' . self::e(strtolower($s[0])) . '"><b' . ($s[1] > 0 ? '' : ' class="is-zero"') . '>' . (int) $s[1] . '</b>'
                . '<span>' . ($s[1] > 0 ? '<span class="ic-dot ' . $s[2] . '" aria-hidden="true"></span>' : '') . self::e($s[0]) . ' <i class="fas fa-chevron-right" aria-hidden="true"></i></span></a>';
        }
        $h .= '</div>';
        $side = isset($ctx['servers_summary']) ? IncidentServersPage::column((array) $ctx['servers_summary'], $url) : '';
        $u = (int) ($ctx['unwatched'] ?? 0);
        if (!$c['open'] && !$c['possible'] && !$c['warnings'] && $u > 0) {
            $main = '<section class="ic-panel"><div class="ic-empty"><span class="ic-dot is-warn" aria-hidden="true" style="display: block;"></span><strong>No incidents and no warnings.</strong>'
                . 'But ' . $u . ' server' . ($u === 1 ? ' is' : 's are') . ' not watched: a problem there raises no alert. '
                . '<a href="' . $url . '&amp;tab=servers">Open Servers</a> to see why.</div></section>';
        } elseif (!$c['open'] && !$c['possible'] && !$c['warnings']) {
            $main ='<section class="ic-panel"><div class="ic-empty"><span class="ic-dot is-ok" aria-hidden="true" style="display: block;"></span><strong>All clear.</strong>'
                . 'No open incidents and no warnings. Sahdev keeps checking your servers and tickets.</div></section>';
        } else {
            $main = self::rows($needs, $ctx, 'Needs attention', 'Nothing needs you right now.', '', 'sdvNeeds')
                . ($others ? self::rows($others, $ctx, 'Other open incidents', '', 'Being handled or recovering.') : '')
                . ($c['warnings'] ? self::warningsPanel($ctx, 'Warnings') : '');
        }

        return $h . ($side !== '' ? '<div class="ic-split"><div class="ic-stack">' . $main . '</div><aside class="ic-stack" aria-label="Servers">' . $side . '</aside></div>' : '<div class="ic-stack">' . $main . '</div>');
    }

    /** Incidents tab: to review, open, recently resolved; reminders at the end. */
    private static function listing(array $ctx): string
    {
        $h = '<div class="ic-stack">';
        if (!empty($ctx['possible'])) {
            $h .= self::rows(array_values($ctx['possible']), $ctx, 'Needs review', '', 'Found by counting tickets only, with no server problem confirmed. Open one to confirm or dismiss it. Never shown to the AI or clients.', 'sdvReview');
        }
        $h .= self::rows(array_values($ctx['active'] ?? []), $ctx, 'Open', 'No open incidents.', '', 'sdvOpen');
        $h .= self::rows(array_values($ctx['resolved'] ?? []), $ctx, 'Recently resolved', '');
        if (!empty($ctx['can_manage'])) {
            $h .= '<form method="post" action="' . $ctx['action_url'] . '&amp;tab=incidents" class="ic-panel"><div class="ic-panel-body ic-toolbar">' . $ctx['csrf']
                . '<label for="sdvRemindMinutes" style="margin: 0;">While an open incident has nobody on it, remind everyone with Incident access every</label>'
                . '<input type="number" id="sdvRemindMinutes" name="remind_minutes" min="0" max="1440" value="' . (int) IncidentTeam::remindMinutes() . '" class="form-control input-sm" style="width: 84px;" />'
                . '<span class="ic-muted">minutes (0 = off)</span>'
                // 6.8.7: off by default; staff still write every other word on the status page.
                . (class_exists(__NAMESPACE__ . '\StatusPageSync') ? '<label class="ic-checkline" style="margin: 0; flex-basis: 100%;"><input type="checkbox" name="status_page_auto" value="1"'
                    . (StatusPageSync::autoOn() ? ' checked' : '') . ' /> Post confirmed server incidents on the Sahdev status page by themselves (with a plain message that names no server), and mark them resolved there when they are resolved here</label>' : '')
                . '<button type="submit" name="incident_remind_save" value="1" class="ic-btn is-sm">Save</button></div></form>';
        }

        return $h . '</div>';
    }

    /**
     * One list of incidents in a panel: status, title (opens its page), number, server, who, tickets, age, a quick
     * action. Staff with Incident access tick rows and close them as false positives, resolve or delete them at once.
     */
    private static function rows(array $list, array $ctx, string $title, string $empty, string $hint = '', string $anchor = ''): string
    {
        static $lists = 0;
        if (!$list && $empty === '') {
            return '';
        }
        $manage = !empty($ctx['can_manage']);
        $leads = IncidentTeam::names(array_filter(array_map(function ($i) { return (int) ($i->lead_admin_id ?? 0); }, $list)));
        $fid = 'sdvBulk' . ($lists + 1);
        $h = '<section class="ic-panel"' . ($anchor !== '' ? ' id="' . $anchor . '"' : '') . '><div class="ic-panel-head"><h3>' . self::e($title) . ' <span class="ic-meta ic-num">(' . count($list) . ')</span></h3>'
            . '<div class="ic-toolbar">' . ($hint !== '' ? '<span class="ic-meta ic-head-hint">' . self::e($hint) . '</span>' : '')
            . ($manage && $list ? '<button type="button" class="ic-btn is-quiet is-xs" onclick="sdvBulkAll(\'' . $fid . '\')">Select all</button>' : '') . '</div></div>';
        if (!$list) {
            return $h . '<div class="ic-empty">' . self::e($empty) . '</div></section>';
        }
        $fid = 'sdvBulk' . (++$lists);
        if ($manage) {
            $h .= self::bulkBar($ctx, $fid, $lists === 1, $title);
        }
        $h .= '<ul class="ic-list">';
        foreach ($list as $inc) {
            $id = (int) $inc->id;
            $label = IncidentCenterService::label($inc);
            $lead = (int) ($inc->lead_admin_id ?? 0);
            $who = $lead ? '<span>Lead ' . self::e($leads[$lead] ?? 'Admin #' . $lead) . '</span>' : (IncidentCenterService::needsLead($inc) ? '<span class="is-nobody">Nobody yet</span>' : '');
            $tickets = count(IncidentCenterService::ticketIds($inc));
            $at = (string) ($inc->status === 'Resolved' ? ($inc->resolved_at ?? $inc->detected_at) : $inc->detected_at);
            $h .= '<li class="ic-row' . ($manage ? '' : ' no-check') . '">'
                . ($manage ? '<input type="checkbox" name="incident_ids[]" value="' . $id . '" form="' . $fid . '" aria-label="Select ' . self::e($inc->incident_num) . '" />' : '')
                . '<div style="min-width: 0;"><div class="ic-row-top">' . self::pill($label)
                . ($inc->status !== 'Resolved' && $inc->status !== IncidentCenterService::POSSIBLE && IncidentCenterService::kindOf($inc) === 'incident' ? self::severity((string) $inc->severity) : '')
                . self::kindTags($inc)
                . '<a class="ic-row-title" href="' . $ctx['action_url'] . '&amp;incident=' . $id . '">' . DisplayText::label($inc->title) . '</a></div>'
                . '<div class="ic-row-meta"><span class="ic-mono">' . self::e($inc->incident_num) . '</span><span>' . self::e($inc->server_name ?: 'No server') . '</span>' . $who
                . ($tickets ? '<span>' . $tickets . ' ticket' . ($tickets === 1 ? '' : 's') . '</span>' : '')
                . '<span title="' . self::e(substr($at, 0, 16)) . '">' . self::e(self::age($at)) . ($inc->status === 'Resolved' ? ' ago' : '') . '</span></div></div>';
            $quick = '';
            if ($manage) {
                if (IncidentCenterService::needsLead($inc)) {
                    // A line button in lists: the page's one orange stays on its main action.
                    $quick = self::form($ctx, $id, '<button type="submit" name="incident_join" value="1" class="ic-btn is-xs is-join"><i class="fas fa-hand-paper" aria-hidden="true"></i> I\'m on it</button>', '&amp;tab=incidents');
                } elseif ($inc->status === 'Resolved') {
                    $quick = self::form($ctx, $id, '<input type="hidden" name="new_status" value="Active" /><button type="submit" name="update_incident_status" value="1" class="ic-btn is-xs">Reopen</button>', '&amp;tab=incidents');
                }
            }
            $h .= '<div class="ic-row-side">' . $quick . '<a class="ic-btn is-quiet is-xs" href="' . $ctx['action_url'] . '&amp;incident=' . $id . '" aria-label="Open ' . self::e($inc->incident_num) . '">Open <i class="fas fa-chevron-right" aria-hidden="true"></i></a></div></li>';
        }

        return $h . '</ul></section>';
    }

    /** "With selected": close as false positive, resolve (dismiss if it needs review) or delete; asks before it posts. */
    private static function bulkBar(array $ctx, string $fid, bool $withScript, string $title = ''): string
    {
        $tab = in_array($ctx['tab'] ?? '', ['overview', 'incidents'], true) ? $ctx['tab'] : 'incidents';
        // The bar shows once a row is ticked, with how many; "Select all" in the list's header ticks every row.
        $js = !$withScript ? '' : '<script>(function () {'
            . 'var boxes = function (fid) { return document.querySelectorAll(\'input[form="\' + fid + \'"][name="incident_ids[]"]\'); };'
            . 'window.sdvBulkSync = function (fid) { var f = document.getElementById(fid); if (!f) { return; } var n = Array.prototype.filter.call(boxes(fid), function (c) { return c.checked; }).length;'
            . ' f.hidden = n === 0; var c = f.querySelector("[data-sdv-bulk-count]"); if (c) { c.textContent = n + " selected"; } };'
            . 'window.sdvBulkAll = function (fid) { var list = boxes(fid); var any = Array.prototype.some.call(list, function (c) { return !c.checked; });'
            . ' Array.prototype.forEach.call(list, function (c) { c.checked = any; }); sdvBulkSync(fid); };'
            . 'document.addEventListener("change", function (e) { var t = e.target; if (t && t.name === "incident_ids[]" && t.getAttribute("form")) { sdvBulkSync(t.getAttribute("form")); } });'
            . 'window.sdvBulkGo = function (f) { var n = Array.prototype.filter.call(boxes(f.id), function (c) { return c.checked; }).length;'
            . ' if (!n) { alert("Tick the incidents first."); return false; } var op = f.elements["bulk_op"].value;'
            . ' return confirm(op === "delete" ? "Delete " + n + " incident(s) for good? Their timeline, people and ticket links are deleted too. This cannot be undone."'
            . ' : (op === "false_positive" ? "Close " + n + " incident(s) as false positives?" : "Resolve " + n + " incident(s)?")); };'
            . '})();</script>';

        return $js . '<form id="' . $fid . '" method="post" action="' . $ctx['action_url'] . '&amp;tab=' . $tab . '" class="ic-bulk" hidden aria-label="Selected incidents in ' . self::e($title) . '">' . $ctx['csrf']
            . '<span data-sdv-bulk-count>0 selected</span><span>· With selected:</span>'
            . '<select name="bulk_op" class="form-control input-sm" aria-label="What to do with the selected incidents">'
            . '<option value="false_positive">Close as false positive</option><option value="resolve">Resolve (dismiss if it needs review)</option><option value="delete">Delete for good</option></select>'
            . '<input type="text" name="bulk_reason" class="form-control input-sm" maxlength="500" placeholder="Reason (optional)" aria-label="Reason" />'
            . '<button type="submit" name="incident_bulk" value="1" class="ic-btn is-sm" onclick="return sdvBulkGo(this.form);">Apply</button></form>';
    }

    /** Warnings tab. */
    private static function warnings(array $ctx): string
    {
        return self::warningsPanel($ctx, 'Warnings', 'Checks over a warning limit right now, or over an incident limit but not for long enough yet. Staff were alerted when each warning started. Change limits under Monitoring rules.');
    }

    /** Every check at warning level now (or waiting to become an incident), across servers. */
    private static function warningsPanel(array $ctx, string $title, string $hint = ''): string
    {
        $rows = self::warningRows();
        $h = '<section class="ic-panel" id="sdvWarnings"><div class="ic-panel-head"><h3>' . self::e($title) . ' <span class="ic-meta ic-num">(' . count($rows) . ')</span></h3>'
            . '<a class="ic-meta" href="' . $ctx['action_url'] . '&amp;tab=rules">Monitoring rules</a></div>'
            . ($hint !== '' ? '<div class="ic-panel-body" style="padding-bottom: 0;"><p class="ic-hint">' . self::e($hint) . '</p></div>' : '');
        if (!$rows) {
            return $h . '<div class="ic-empty">No warnings right now.</div></section>';
        }
        $h .= '<ul class="ic-list">';
        foreach ($rows as $r) {
            $h .= '<li class="ic-row no-check"><div style="min-width: 0;"><div class="ic-row-top">'
                . ($r->level === 'incident' ? self::pill('Open', 'Incident soon') : self::pill('Warning'))
                . '<span class="ic-row-title">' . DisplayText::label(($r->kind === 'disk' ? 'Disk ' : '') . $r->name) . '</span><span class="ic-mono">' . self::e(self::checkValue($r)) . '</span></div>'
                . '<div class="ic-row-meta"><span>' . DisplayText::label($r->server_name ?: 'Server #' . $r->server_id) . '</span><span>for ' . self::e(self::age((string) $r->level_since)) . '</span>'
                . (!empty($r->status_page_skip) ? '<span class="ic-tag">Not on status page</span>' : '') . '</div></div>'
                . '<div class="ic-row-side">' . (!empty($ctx['can_manage']) ? self::warningActions($r, $ctx) : '')
                . '<a class="ic-btn is-quiet is-xs" href="' . $ctx['action_url'] . '&amp;tab=rules#sdvMonServer' . (int) $r->server_id . '">Adjust rule</a></div></li>';
        }

        return $h . '</ul></section>';
    }

    /** 6.9.17: close a warning (resolved or false positive), or keep it off the status page; MonitorRules handles the forms. */
    private static function warningActions($r, array $ctx): string
    {
        $form = function (array $fields, string $label, string $title) use ($r, $ctx) {
            $h = '<form method="post" action="' . $ctx['action_url'] . '&amp;tab=warnings" style="margin: 0; display: inline-flex;">' . $ctx['csrf']
                . '<input type="hidden" name="server_id" value="' . (int) $r->server_id . '" /><input type="hidden" name="check_key" value="' . self::e($r->check_key) . '" />';
            foreach ($fields as $k => $v) {
                $h .= '<input type="hidden" name="' . self::e($k) . '" value="' . self::e($v) . '" />';
            }

            return $h . '<button type="submit" class="ic-btn is-quiet is-xs" title="' . self::e($title) . '">' . self::e($label) . '</button></form>';
        };
        $skip = !empty($r->status_page_skip);

        // Only a warning can be closed here: a check that is about to open an incident is changed through its rule.
        return (($r->level ?? 'warning') !== 'warning' ? '' : $form(['monitor_action' => 'check_dismiss', 'how' => 'resolved'], 'Resolved', 'Close this warning. It comes back only if the check fails again after it was fine.')
            . $form(['monitor_action' => 'check_dismiss', 'how' => 'false_positive'], 'False positive', 'Not a real problem: close it, and take its time off the status page\'s history.'))
            . $form(['monitor_action' => 'check_status_page', 'skip' => $skip ? '0' : '1'], $skip ? 'Count on status page' : 'Hide from status page',
                $skip ? 'This warning shows the server as having problems on the status page again.' : 'The server shows as working on the status page while this lasts, and its time so far comes off the history.');
    }

    /** 6.8.7: "Planned maintenance · 5 Dec 14:00–16:00", "Notice", "From the status page". */
    private static function kindTags($inc): string
    {
        $kind = IncidentCenterService::kindOf($inc);
        $h = '';
        if ($kind !== 'incident') {
            $from = strtotime((string) ($inc->starts_at ?? ''));
            $to = strtotime((string) ($inc->ends_at ?? ''));
            $window = $from && $to ? date('j M H:i', $from) . '–' . date(date('Y-m-d', $from) === date('Y-m-d', $to) ? 'H:i' : 'j M H:i', $to)
                : ($from ? 'from ' . date('j M H:i', $from) : ($to ? 'until ' . date('j M H:i', $to) : ''));
            $h .= '<span class="ic-tag">' . self::e(($kind === 'maintenance' ? 'Planned maintenance' : 'Notice') . ($window !== '' ? ' · ' . $window : '')) . '</span>';
        }
        if (($inc->source ?? '') === 'status_page') {
            $h .= '<span class="ic-tag">From the status page</span>';
        }

        return $h;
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
            $skip = Capsule::schema()->hasColumn(MonitorRules::CHECKS, 'status_page_skip') ? ['c.status_page_skip'] : [];

            return Capsule::table(MonitorRules::CHECKS . ' as c')->leftJoin('tblservers as s', 's.id', '=', 'c.server_id')
                ->where('c.level', '!=', 'none')->where('c.alerted', 0)->orderBy('c.level_since')
                ->get(array_merge(['c.server_id', 'c.check_key', 'c.kind', 'c.name', 'c.state', 'c.value', 'c.level', 'c.level_since', 's.name as server_name'], $skip))->all();
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * One incident: head with the actions that fit its state; what was found, tickets and the timeline on the left;
     * people, false positive, telling customers and clean-up on the right.
     */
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
        $source = ['server_check' => 'Found by the server check', 'tickets' => 'Found by counting tickets', 'staff' => 'Added by staff', 'status_page' => 'Written in the Sahdev portal'][$inc->source ?? 'tickets'] ?? '';
        $h = '<div class="sahdev-incident-detail"><a class="ic-back" href="' . $ctx['action_url'] . '&amp;tab=incidents"><i class="fas fa-arrow-left" aria-hidden="true"></i> All incidents</a>'
            . '<div class="ic-incident-head"><div style="min-width: 0;"><div class="ic-row-top">' . self::pill($label)
            . (!$possible ? (IncidentCenterService::kindOf($inc) === 'incident' ? self::severity((string) $inc->severity) : '') : '<span class="ic-tag">Not confirmed</span>')
            . self::kindTags($inc)
            . (!empty($inc->share_with_ai) && !$possible ? '<span class="label label-info">AI may mention it</span>' : '') . '</div>'
            . '<h2>' . DisplayText::label($inc->title) . '</h2><div class="ic-facts"><span class="ic-mono">' . self::e($inc->incident_num) . '</span>'
            . '<span>Server <strong>' . self::e($inc->server_name ?: 'not known') . '</strong></span>'
            . '<span title="' . self::e(substr((string) $inc->detected_at, 0, 16)) . '">Found ' . self::e(self::age((string) $inc->detected_at)) . ' ago</span>'
            . ($source !== '' ? '<span>' . self::e($source) . '</span>' : '') . '</div></div>';
        if ($manage) {
            $h .= '<div class="ic-toolbar">' . self::actions($inc, $ctx, $mine) . '</div>';
        }
        $h .= '</div><div class="ic-detail"><div class="ic-stack">'
            . self::panel('What Sahdev found', self::found($inc))
            . self::panel('Tickets', self::ticketsBox($inc, $ctx), count(IncidentCenterService::ticketIds($inc)) . ' linked')
            . self::panel('Timeline', self::timeline($inc, $ctx))
            . self::checkLog($inc)
            . '</div><aside class="ic-stack" aria-label="Handling">'
            . self::panel('People', self::peopleList($people, $inc) . ($manage && $open ? self::helpForm($inc, $ctx) : ''));
        if ($manage && $open) {
            $h .= self::panel('Not a real problem?', self::falsePositiveForm($inc, $ctx));
        }
        if ($manage && !$possible) {
            $h .= self::panel('Tell customers', self::customersBox($inc, $ctx));
        }
        if ($manage) {
            $h .= self::panel('Clean up', self::cleanUp($inc, $ctx));
        }

        return $h . '</aside></div></div>';
    }

    /** Mark a closed incident as a false positive, or delete any incident for good (asks first). */
    private static function cleanUp($inc, array $ctx): string
    {
        $id = (int) $inc->id;
        $h = '';
        if ($inc->status === 'Resolved' && empty($inc->false_positive)) {
            $h .= self::form($ctx, $id, '<div class="ic-field"><label for="sdvFpReason' . $id . '">Why was it not real? (optional)</label><input type="text" id="sdvFpReason' . $id . '" name="fp_reason" class="form-control input-sm" maxlength="500" /></div>'
                . '<input type="hidden" name="fp_rule" value="" /><button type="submit" name="incident_false_positive" value="1" class="ic-btn is-sm">Mark as false positive</button>', '', 'display: block; margin-bottom: 14px;');
        } elseif ($inc->status === IncidentCenterService::POSSIBLE) {
            $h .= '<p class="ic-hint">Not a real problem? Use Dismiss at the top.</p>';
        } elseif ($inc->status !== 'Resolved') {
            $h .= '<p class="ic-hint">Not a real problem? Use "Not a real problem?" above, or tick it in a list to close several at once.</p>';
        }
        $h .= self::form($ctx, $id, '<button type="submit" name="incident_delete" value="1" class="ic-btn is-danger is-sm" onclick="return confirm(\'Delete '
            . self::e($inc->incident_num) . ' for good? Its timeline, people and ticket links are deleted too. This cannot be undone.\');"><i class="fas fa-trash-alt" aria-hidden="true"></i> Delete incident</button>', '&amp;tab=incidents');

        return $h . '<p class="ic-hint" style="margin: 10px 0 0;">Deleting keeps nothing in Sahdev except a line in the module log. A status page entry it published is marked resolved; announcements stay in WHMCS.</p>';
    }

    /** The buttons that fit the state: confirm/dismiss to review, I'm on it/leave, status, AI switch, reopen. */
    private static function actions($inc, array $ctx, $mine): string
    {
        $id = (int) $inc->id;
        if ($inc->status === IncidentCenterService::POSSIBLE) {
            return self::form($ctx, $id, '<input type="hidden" name="new_status" value="Active" /><input type="hidden" name="status_note" value="Confirmed by staff." /><button type="submit" name="update_incident_status" value="1" class="ic-btn is-primary is-sm"><i class="fas fa-check" aria-hidden="true"></i> Confirm incident</button>')
                . self::form($ctx, $id, '<input type="hidden" name="new_status" value="Resolved" /><input type="hidden" name="status_note" value="Dismissed: not a real incident." /><button type="submit" name="update_incident_status" value="1" class="ic-btn is-sm"><i class="fas fa-times" aria-hidden="true"></i> Dismiss</button>');
        }
        if ($inc->status === 'Resolved') {
            return self::form($ctx, $id, '<input type="hidden" name="new_status" value="Active" /><button type="submit" name="update_incident_status" value="1" class="ic-btn is-sm"><i class="fas fa-undo" aria-hidden="true"></i> Reopen</button>');
        }
        $h = !$mine || $mine->role === 'invited'
            ? self::form($ctx, $id, '<button type="submit" name="incident_join" value="1" class="ic-btn is-primary is-sm"><i class="fas fa-hand-paper" aria-hidden="true"></i> I\'m on it</button>')
            : self::form($ctx, $id, '<button type="submit" name="incident_leave" value="1" class="ic-btn is-sm">Leave</button>');
        $options = '';
        foreach (['Active', 'Investigating', 'Monitoring', 'Resolved'] as $s) {
            $options .= '<option value="' . $s . '"' . ($s === $inc->status ? ' selected' : '') . '>' . IncidentCenterService::LABELS[$s] . '</option>';
        }
        $h .= self::form($ctx, $id, '<label class="sr-only" for="sdvIncStatus' . $id . '">Status</label><select id="sdvIncStatus' . $id . '" name="new_status" class="form-control input-sm" style="width: auto;">' . $options . '</select>'
            . '<input type="text" name="status_note" class="form-control input-sm" placeholder="Note (optional)" maxlength="500" style="width: 150px;" aria-label="Status note" />'
            . '<button type="submit" name="update_incident_status" value="1" class="ic-btn is-sm">Update</button>');
        $shared = !empty($inc->share_with_ai);

        return $h . self::form($ctx, $id, '<input type="hidden" name="share_with_ai" value="' . ($shared ? '0' : '1') . '" /><button type="submit" name="set_incident_share" value="1" class="ic-btn is-sm' . ($shared ? '' : ' is-quiet') . '" title="'
            . ($shared ? 'The ticket AI tells clients on these tickets about this incident. Click to stop.' : 'Off: only staff see this incident. On: the ticket AI may tell clients on these tickets about it.') . '"><i class="fas fa-robot" aria-hidden="true"></i> '
            . ($shared ? 'Stop AI mentioning it' : 'Let AI mention it') . '</button>');
    }

    /** "Ask for help": pick admins with Incident access and say what you need; they get an alert. */
    private static function helpForm($inc, array $ctx): string
    {
        $id = (int) $inc->id;
        $me = (int) ($ctx['admin_id'] ?? 0);
        $staff = IncidentTeam::names(array_diff(IncidentTeam::staffWithAccess(), [$me]));
        if (!$staff) {
            return '<p class="ic-hint" style="margin: 12px 0 0;">No other admin can handle incidents.</p>';
        }
        $boxes = '';
        foreach ($staff as $aid => $name) {
            $boxes .= '<label class="ic-checkline"><input type="checkbox" name="invite_admins[]" value="' . (int) $aid . '" /> ' . self::e($name) . '</label>';
        }

        return '<details class="ic-more" style="margin: 14px 0 0;"><summary><i class="fas fa-user-plus" aria-hidden="true"></i> Ask for help</summary><div class="ic-more-body">'
            . self::form($ctx, $id, $boxes . '<div class="ic-field" style="margin-top: 8px;"><label for="sdvInvMsg' . $id . '">What do you need? (optional)</label><input type="text" id="sdvInvMsg' . $id . '" name="invite_message" class="form-control input-sm" maxlength="500" /></div>'
                . '<button type="submit" name="incident_invite" value="1" class="ic-btn is-sm"><i class="fas fa-paper-plane" aria-hidden="true"></i> Send alert</button>', '', 'display: block;')
            . '</div></details>';
    }

    /** False positive: a reason, and optionally stop this check from raising it again on this server. */
    private static function falsePositiveForm($inc, array $ctx): string
    {
        $id = (int) $inc->id;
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

        return self::form($ctx, $id, '<div class="ic-field"><label for="sdvFp' . $id . '">Why is it not real?</label><input type="text" id="sdvFp' . $id . '" name="fp_reason" class="form-control input-sm" maxlength="500" /></div>'
            . '<div class="ic-field"><label for="sdvFpRule' . $id . '">Monitoring rule</label><select id="sdvFpRule' . $id . '" name="fp_rule" class="form-control input-sm">' . $opts . '</select></div>'
            . '<div class="ic-field"><label for="sdvFpLimit' . $id . '">New limit (for "Raise the limit")</label><input type="number" id="sdvFpLimit' . $id . '" name="fp_threshold" class="form-control input-sm" step="0.1" min="0" max="100" /></div>'
            . '<button type="submit" name="incident_false_positive" value="1" class="ic-btn is-sm" onclick="return confirm(\'Close this incident as a false positive?\');">Close as false positive</button>', '', 'display: block;');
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
                $h .= '<ul class="ic-checks">';
                foreach ($checks as $c) {
                    $h .= '<li class="ic-check"><div><b>' . DisplayText::label(($c->kind === 'disk' ? 'Disk ' : '') . $c->name) . '</b> <span class="ic-muted ic-mono" title="Since">since ' . self::e(substr((string) $c->level_since, 0, 16)) . '</span></div>'
                        . '<span class="ic-mono" style="font-size: 13px; color: var(--ic-fg);">' . self::e(self::checkValue($c)) . '</span>'
                        . ((int) $c->alerted ? self::pill('Open', 'Incident') : self::pill('Warning')) . '</li>';
                }
                $h .= '</ul>';
            } else {
                $h .= '<p class="ic-ok-line"><span class="ic-dot is-ok" aria-hidden="true"></span> Every check on this server is fine now.</p>';
            }
        }
        if (!empty($inc->root_cause_summary)) {
            $h .= '<p style="margin: ' . ($h !== '' ? '12px' : '0') . ' 0 0; font-size: 13.5px;">' . nl2br(self::e($inc->root_cause_summary)) . '</p>';
        }
        if (!empty($inc->action_plan) && $inc->status !== IncidentCenterService::POSSIBLE) {
            $h .= '<div class="ic-well" style="margin-top: 12px;"><strong>Suggested steps</strong><br>' . nl2br(self::e($inc->action_plan)) . '</div>';
        }

        return $h !== '' ? $h : '<p class="ic-muted" style="margin: 0;">No details recorded.</p>';
    }

    private static function peopleList(array $people, $inc): string
    {
        if (!$people) {
            return IncidentCenterService::needsLead($inc) ? '<p style="margin: 0;"><strong style="color: var(--ic-bad);">Nobody is handling it yet.</strong> <span class="ic-muted">Everyone with Incident access was alerted.</span></p>'
                : '<p class="ic-muted" style="margin: 0;">Nobody joined.</p>';
        }
        $h = '<div class="ic-people">';
        foreach ($people as $p) {
            $initials = strtoupper(implode('', array_map(function ($w) { return mb_substr($w, 0, 1); }, array_slice(preg_split('/\s+/', trim((string) $p->name)) ?: [], 0, 2))));
            $h .= '<span class="ic-person"><span class="ic-avatar" aria-hidden="true">' . self::e($initials) . '</span>' . self::e($p->name)
                . ' <span class="ic-muted">' . self::e(IncidentTeam::ROLES[$p->role] ?? $p->role) . '</span></span>';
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
            $h .= '<h4 style="margin: ' . ($h === '' ? '0' : '16px') . ' 0 6px; font-size: 13.5px; font-weight: 600;">' . $title . ' <span class="ic-muted ic-num">(' . count($list) . ')</span></h4>';
            if (!$list) {
                $h .= '<p class="ic-muted" style="font-size: 13px; margin: 0;">' . (($inc->source ?? '') === 'server_check' ? 'No customer ticket reports this yet.' : 'No tickets.') . '</p>';
                continue;
            }
            $h .= '<div class="table-responsive"><table class="table"><thead><tr><th>Ticket</th><th>Subject</th><th>Client</th><th>Department</th><th>Opened</th><th>Status</th><th>Match</th><th>Why it is here</th>'
                . ($manage ? '<th></th>' : '') . '</tr></thead><tbody>';
            foreach (array_slice($list, 0, 100) as $r) {
                $t = $map[(int) $r->ticket_id] ?? null;
                if (!$t) {
                    $h .= '<tr><td colspan="' . ($manage ? 9 : 8) . '">Ticket ' . (int) $r->ticket_id . ' no longer exists</td></tr>';
                    continue;
                }
                $why = $r->confidence === 'cluster' ? self::reason($t, $inc) : (string) $r->reason;
                $h .= '<tr><td><a class="ic-mono" href="supporttickets.php?action=view&amp;id=' . (int) $t->id . '" target="_blank">#' . self::e($t->tid) . '</a></td><td>' . DisplayText::label($t->title) . '</td><td>' . DisplayText::label($t->client) . '</td>'
                    . '<td>' . DisplayText::label($t->department) . '</td><td class="ic-mono">' . self::e(substr((string) $t->date, 0, 16)) . '</td><td>' . self::e($t->status) . '</td>'
                    . '<td>' . self::e(IncidentTickets::CONFIDENCE[$r->confidence] ?? $r->confidence) . '</td><td>' . self::e($why) . '</td>';
                if ($manage) {
                    $ref = '<input type="hidden" name="ticket_ref" value="' . (int) $t->id . '" />';
                    $btns = $state === 'suggested'
                        ? self::form($ctx, $id, $ref . '<input type="hidden" name="ticket_op" value="link" /><button type="submit" name="incident_ticket" value="1" class="ic-btn is-xs">Link</button>')
                        : '';
                    $btns .= self::form($ctx, $id, $ref . '<input type="hidden" name="ticket_op" value="unlink" /><button type="submit" name="incident_ticket" value="1" class="ic-btn is-quiet is-xs">Not related</button>');
                    if ($state === 'linked' && $others) {
                        $sel = '<select name="move_to" class="form-control input-sm ic-move" aria-label="Move to">';
                        foreach ($others as $oid => $olabel) {
                            $sel .= '<option value="' . $oid . '">' . self::e($olabel) . '</option>';
                        }
                        $btns .= self::form($ctx, $id, $ref . '<input type="hidden" name="ticket_op" value="move" />' . $sel . '</select><button type="submit" name="incident_ticket" value="1" class="ic-btn is-quiet is-xs">Move</button>', '', 'gap: 4px;');
                    }
                    $h .= '<td style="white-space: nowrap;"><div class="ic-toolbar" style="flex-wrap: nowrap;">' . $btns . '</div></td>';
                }
                $h .= '</tr>';
            }
            $h .= '</tbody></table></div>';
        }
        if ($manage) {
            $h .= self::form($ctx, $id, '<input type="hidden" name="ticket_op" value="link" /><input type="text" name="ticket_ref" class="form-control input-sm" style="width: 220px;" placeholder="Ticket number, e.g. ABC-123456" aria-label="Ticket number" />'
                . '<button type="submit" name="incident_ticket" value="1" class="ic-btn is-sm"><i class="fas fa-link" aria-hidden="true"></i> Add ticket</button>', '', 'display: flex; gap: 6px; margin-top: 14px;');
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
        $sahdev = self::statusPageBox($inc, $ctx, $public);
        $h .= $sahdev . '<details class="ic-more" style="margin: ' . ($sahdev !== '' ? '0' : '12px 0 0') . ';"' . ($issue ? ' open' : '') . '><summary><i class="fas fa-signal" aria-hidden="true"></i> WHMCS Network Issues' . ($issue ? ' <span class="label label-success">Published</span>' : '') . '</summary><div class="ic-more-body">'
            . self::form($ctx, $id, '<div class="ic-field"><label for="sdvIssueT' . $id . '">Title for customers</label><input type="text" id="sdvIssueT' . $id . '" name="issue_title" class="form-control input-sm" maxlength="200" value="' . self::e($inc->title) . '" /></div>'
                . '<div class="ic-field"><label for="sdvIssueX' . $id . '">Text for customers</label><textarea id="sdvIssueX' . $id . '" name="issue_text" class="form-control" rows="3" maxlength="10000">' . self::e($public) . '</textarea></div>'
                . '<p class="ic-hint">Shown on the WHMCS Network Issues page. Its status follows this incident and it is marked resolved with it.</p>'
                . '<button type="submit" name="incident_publish_issue" value="1" class="ic-btn is-sm">' . ($issue ? 'Update' : 'Publish') . '</button>', '', 'display: block;')
            . '</div></details>'
            . '<details class="ic-more" style="margin: 0;"' . ($ann ? ' open' : '') . '><summary><i class="fas fa-bullhorn" aria-hidden="true"></i> Announcement' . ($ann ? ' <span class="label label-success">Published</span>' : '') . '</summary><div class="ic-more-body">'
            . self::form($ctx, $id, '<div class="ic-field"><label for="sdvAnnT' . $id . '">Announcement title</label><input type="text" id="sdvAnnT' . $id . '" name="ann_title" class="form-control input-sm" maxlength="200" value="' . self::e($inc->title) . '" /></div>'
                . '<div class="ic-field"><label for="sdvAnnX' . $id . '">Announcement text</label><textarea id="sdvAnnX' . $id . '" name="ann_text" class="form-control" rows="3" maxlength="20000">' . self::e($public) . '</textarea></div>'
                . '<button type="submit" name="incident_publish_announcement" value="1" class="ic-btn is-sm">' . ($ann ? 'Update' : 'Publish') . '</button>', '', 'display: block;')
            . '</div></details>';

        return $h;
    }

    /** 6.8.2: publish, update or take down the incident on the Sahdev status page (Cloud). Staff write every word. */
    private static function statusPageBox($inc, array $ctx, string $public): string
    {
        if (!class_exists(__NAMESPACE__ . '\StatusPageSync')) {
            return '';
        }
        $id = (int) $inc->id;
        $state = (string) ($inc->status_page_state ?? '');
        $resolvedHere = $inc->status === 'Resolved';
        // 6.8.7: planned maintenance goes scheduled, in progress, completed; incidents and notices end resolved.
        $maintenance = IncidentCenterService::kindOf($inc) === 'maintenance';
        $stages = StatusPageSync::stages($maintenance ? 'maintenance' : 'incident');
        $final = $maintenance ? 'completed' : 'resolved';
        $hidden = $state !== '' && !empty($inc->status_page_hidden);
        $options = function (array $list, string $selected) {
            $o = '';
            foreach ($list as $value => $label) {
                $o .= '<option value="' . self::e($value) . '"' . ($value === $selected ? ' selected' : '') . '>' . self::e($label) . '</option>';
            }

            return $o;
        };
        // 6.9.17: a server incident colours the server on the status page; staff can leave a false alarm out.
        $onServer = (int) ($inc->server_id ?? 0) > 0 && IncidentCenterService::kindOf($inc) === 'incident';
        $skipped = $onServer && !empty($inc->status_page_skip);
        $badge = ($state !== '' ? ' <span class="ic-pill ' . ($state === $final ? 'is-ok' : 'is-warn') . '">' . self::e(StatusPageSync::stageLabel($state) ?: $state) . '</span>'
            . ($hidden ? ' <span class="ic-tag">Hidden</span>' : '') : '') . ($skipped ? ' <span class="ic-tag">Not counted</span>' : '');
        $h = '<details class="ic-more" style="margin: 12px 0 0;"' . ($state !== '' || $skipped ? ' open' : '') . '><summary><i class="fas fa-globe" aria-hidden="true"></i> Sahdev status page' . $badge . '</summary><div class="ic-more-body">'
            . '<p class="ic-hint" style="margin: 0 0 8px;">' . StatusPageSync::note() . '</p>';
        if ($onServer) {
            $h .= self::form($ctx, $id, '<p class="ic-hint" style="margin: 0;">' . ($skipped
                    ? '<strong>Not counted on your status page.</strong> The server shows as working there, and this incident\'s time is off its history.'
                    : 'While it is open, this incident shows the server as having problems on your status page.') . '</p>'
                . '<input type="hidden" name="sp_skip" value="' . ($skipped ? '0' : '1') . '" /><button type="submit" name="incident_status_page_skip" value="1" class="ic-btn is-quiet is-xs"'
                . ($skipped ? '>Count it again' : ' title="For a false alarm: the server shows as working on the status page, and this incident\'s time so far comes off its history.">Leave out of the status page') . '</button>',
                '', 'display: flex; gap: 8px; align-items: center; flex-wrap: wrap; margin: 0 0 10px;');
        }
        if ($hidden) {
            $h .= '<p class="ic-hint" style="margin: 0 0 8px;"><strong>Hidden on your status page.</strong> Customers do not see it until you show it again.</p>';
        }
        if ($state !== '' && $state !== $final && $resolvedHere) {
            $h .= '<p class="ic-hint" style="margin: 0 0 8px;"><strong>Still open for customers.</strong> Post a ' . self::e($stages[$final]) . ' update so they know it is ' . ($maintenance ? 'over' : 'fixed') . '.</p>';
        }
        // 6.9.25: once published, the form starts from what customers see, so an edit made in the portal is kept.
        $seen = $state !== '' ? StatusPageSync::seen($inc) : [];
        $h .= self::form($ctx, $id, '<div class="ic-field"><label for="sdvSpT' . $id . '">Title for customers</label><input type="text" id="sdvSpT' . $id . '" name="sp_title" class="form-control input-sm" maxlength="200" value="'
            . self::e(($seen['title'] ?? '') !== '' ? $seen['title'] : $inc->title) . '" /></div>'
            . '<div style="display: flex; gap: 8px; flex-wrap: wrap;"><div class="ic-field"><label for="sdvSpI' . $id . '">Impact</label><select id="sdvSpI' . $id . '" name="sp_impact" class="form-control input-sm">'
            . $options(StatusPageSync::IMPACTS, isset(StatusPageSync::IMPACTS[$seen['impact'] ?? '']) ? $seen['impact'] : (StatusPageSync::IMPACT_FOR[$inc->severity] ?? 'minor')) . '</select></div>'
            . '<div class="ic-field"><label for="sdvSpS' . $id . '">Status</label><select id="sdvSpS' . $id . '" name="sp_status" class="form-control input-sm">'
            . $options($stages, $state === '' ? (string) key($stages) : ($resolvedHere ? $final : $state)) . '</select></div>'
            // The browser's offset from UTC goes with the time, so it means the same moment on the status page.
            . '<div class="ic-field"><label for="sdvSpW' . $id . '">Time of update</label><input type="datetime-local" id="sdvSpW' . $id . '" name="sp_time" class="form-control input-sm"'
            . ' onchange="this.form.sp_tz.value = this.value ? new Date(this.value).getTimezoneOffset() : \'\';" /><input type="hidden" name="sp_tz" value="" /></div></div>'
            . '<p class="ic-hint" style="margin-top: 0;">Leave the time empty for now. Set it when this happened earlier: customers see that time.</p>'
            . '<div class="ic-field"><label for="sdvSpX' . $id . '">' . ($state === '' ? 'First update for customers' : 'Update for customers') . '</label><textarea id="sdvSpX' . $id . '" name="sp_message" class="form-control" rows="3" maxlength="5000"'
            . ($state === '' ? '>' . self::e($public) : ' placeholder="What changed?">') . '</textarea></div>'
            . '<p class="ic-hint">Plain text. Customers see each update with the time it was posted.</p>'
            . '<button type="submit" name="incident_status_page" value="1" class="ic-btn is-sm">' . ($state === '' ? 'Publish' : 'Post update') . '</button>', '', 'display: block;');
        if ($state !== '') {
            $h .= '<div class="ic-toolbar" style="margin-top: 10px;">'
                . self::form($ctx, $id, '<input type="hidden" name="sp_hidden" value="' . ($hidden ? '0' : '1') . '" /><button type="submit" name="incident_status_page_hide" value="1" class="ic-btn is-quiet is-xs"'
                    . ($hidden ? '>Show again' : ' title="Customers stop seeing it; its updates are kept.">Hide') . '</button>')
                . self::form($ctx, $id, '<button type="submit" name="incident_status_page_remove" value="1" class="ic-btn is-quiet is-danger is-xs" onclick="return confirm(\'Take this notice and its updates off the status page? Only for a notice published by mistake: to end a real incident, post a Resolved update.\');">Take down</button>')
                . '</div>';
        }

        return $h . '</div></details>';
    }

    /**
     * 6.9.32: the server's check history around this incident (from two hours before it was found until it closed),
     * so staff see the failed checks that confirmed it and what happened after.
     */
    private static function checkLog($inc): string
    {
        $sid = (int) ($inc->server_id ?? 0);
        if ($sid < 1 || IncidentCenterService::kindOf($inc) !== 'incident') {
            return '';
        }
        $found = strtotime((string) $inc->detected_at) ?: time();
        $open = in_array($inc->status, IncidentCenterService::OPEN, true) || $inc->status === IncidentCenterService::POSSIBLE;
        $end = $open ? null : date('Y-m-d H:i:s', (strtotime((string) $inc->updated_at) ?: time()) + 3600);
        $rows = ServerCheckLog::rows($sid, 60, date('Y-m-d H:i:s', $found - 7200), $end);

        return self::panel('Server check log', ServerCheckLog::html($rows, 'No failed server checks around this incident.'), $rows ? count($rows) . ' entries' : '');
    }

    private static function timeline($inc, array $ctx): string
    {
        $id = (int) $inc->id;
        $h = !empty($ctx['can_manage']) ? self::form($ctx, $id, '<input type="text" name="note_text" class="form-control input-sm" maxlength="2000" placeholder="Add a note for the team" aria-label="Note" style="flex: 1;" />'
            . '<button type="submit" name="incident_note" value="1" class="ic-btn is-sm">Add note</button>', '', 'display: flex; gap: 6px; margin-bottom: 14px;') : '';
        $events = IncidentCenterService::events($id, 60);
        if (!$events) {
            return $h . '<p class="ic-muted" style="margin: 0;">Nothing yet.</p>';
        }
        $h .= '<ol class="ic-timeline">';
        foreach ($events as $ev) {
            $at = (string) $ev->created_at;
            $h .= '<li class="ic-event"><time class="ic-mono" datetime="' . self::e($at) . '" title="' . self::e(substr($at, 0, 16)) . '">' . self::e(substr($at, 5, 11)) . '</time>'
                . '<div><b>' . self::e($ev->actor) . '</b>' . ($ev->kind === 'note' ? ' <span class="ic-tag">Note</span>' : '') . '<div>' . nl2br(self::e(mb_strimwidth((string) $ev->body, 0, 1000, '…'))) . '</div></div></li>';
        }

        return $h . '</ol>';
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
        return '<form method="post" action="' . $ctx['action_url'] . ($suffix !== '' ? $suffix : '&amp;incident=' . $id) . '" style="margin: 0; display: inline-flex; gap: 6px; align-items: center;' . $style . '">'
            . $ctx['csrf'] . '<input type="hidden" name="incident_id" value="' . $id . '" />' . $inner . '</form>';
    }

    /** A panel: white, hairline, a header row with the title (and a muted note), then the content. */
    private static function panel(string $title, string $inner, string $meta = ''): string
    {
        return '<section class="ic-panel"><div class="ic-panel-head"><h3>' . self::e($title) . '</h3>' . ($meta !== '' ? '<span class="ic-meta">' . self::e($meta) . '</span>' : '') . '</div>'
            . '<div class="ic-panel-body">' . $inner . '</div></section>';
    }

    /** A status pill for the Incident Center (ui/incident-center.css); chip() stays for pages without that stylesheet. */
    public static function pill(string $label, string $text = ''): string
    {
        return '<span class="ic-pill ' . (self::PILLS[$label] ?? '') . '">' . self::e($text !== '' ? $text : $label) . '</span>';
    }

    /** Inline-styled chip for the WHMCS ticket view, which does not load the Incident Center stylesheet. */
    public static function chip(string $label, string $text = ''): string
    {
        list($fg, $bg) = self::TONES[$label] ?? self::TONES['Dismissed'];

        return '<span style="display: inline-block; padding: 2px 9px; border-radius: 10px; font-size: 11px; font-weight: 700; color: ' . $fg . '; background: ' . $bg . ';">' . self::e($text !== '' ? $text : $label) . '</span>';
    }

    private static function severity(string $severity): string
    {
        $tone = ['Critical' => ' is-critical', 'High' => ' is-high'][$severity] ?? '';

        return '<span class="ic-tag' . $tone . '" title="Severity">' . self::e($severity) . '</span>';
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
        // 6.9.25: ready replies fill the box; a message staff changed is replaced only when they agree.
        $start = '';
        foreach (IncidentCenterService::replyDrafts($inc) as $key => list($label, $text)) {
            $start .= '<button type="button" class="ic-btn is-quiet is-xs" data-sdv-draft="' . self::e($text) . '" onclick="var t = document.getElementById(\'sdvIncMsg' . $id . '\');'
                . ' if (t.value.trim() !== \'\' &amp;&amp; t.value !== t.defaultValue &amp;&amp; !confirm(\'Replace the message you wrote?\')) { return; } t.value = this.getAttribute(\'data-sdv-draft\'); t.focus();">'
                . self::e($label) . '</button>';
        }
        $h = '<div><h4 style="margin: 0 0 8px; font-size: 13.5px; font-weight: 600;"><i class="fas fa-reply-all" aria-hidden="true"></i> Reply to all tickets</h4>'
            . '<div class="ic-toolbar" style="margin: 0 0 6px; align-items: center;"><span class="ic-muted">Start from:</span>' . $start . '</div>'
            . $form
            . '<label class="sr-only" for="sdvIncMsg' . $id . '">Message</label><textarea id="sdvIncMsg' . $id . '" name="broadcast_message" class="form-control" rows="5" maxlength="20000">' . self::e($message) . '</textarea>'
            . '<p class="ic-hint" style="margin: 6px 0 8px;">{{CLIENT_NAME}} becomes each client\'s first name. Your name and WHMCS signature go below each reply, and each client gets the normal WHMCS reply email.</p>'
            . '<div class="ic-toolbar">'
            . '<label class="sr-only" for="sdvIncAfter' . $id . '">Ticket status after reply</label><select id="sdvIncAfter' . $id . '" name="after_status" class="form-control input-sm" style="width: auto;">' . $options . '</select>'
            . '<label class="ic-checkline" style="margin: 0;"><input type="checkbox" name="include_closed" value="1"' . ($closed ? ' checked' : '') . ' /> Include closed tickets</label>'
            . '<label class="sr-only" for="sdvIncAdd' . $id . '">Add tickets</label><input type="text" id="sdvIncAdd' . $id . '" name="add_tickets" class="form-control input-sm" style="width: 230px;" placeholder="Add tickets: ABC-123456, DEF-654321" />'
            . '<button type="submit" name="broadcast_preview" value="1" class="ic-btn is-sm"><i class="fas fa-eye" aria-hidden="true"></i> Preview</button></div></form>'
            . '<p class="ic-hint" style="margin: 6px 0 0;">Tickets you add join this incident. Preview lists every ticket: untick the ones that should not get this reply.</p>';

        if ($preview) {
            // 6.9.63: staff pick who gets it; the ticks travel with the send.
            $send = array_filter($preview['rows'], function ($r) { return $r['action'] === 'send'; });
            $h .= ($send ? $form . '<input type="hidden" name="pick" value="1" />' : '')
                . '<div class="table-responsive" style="margin: 12px 0 8px;"><table class="table"><thead><tr><th>' . ($send ? '<span class="sr-only">Send</span>' : '') . '</th><th>Ticket</th><th>Client</th><th>Status</th><th>Result</th></tr></thead><tbody>';
            foreach ($preview['rows'] as $r) {
                $box = $r['action'] === 'send' && $send
                    ? '<input type="checkbox" name="ticket_ids[]" value="' . (int) $r['ticket_id'] . '" checked aria-label="Send to #' . self::e($r['tid']) . '" />' : '';
                $h .= '<tr><td>' . $box . '</td><td class="ic-mono">#' . self::e($r['tid']) . '</td><td>' . DisplayText::label($r['client']) . '</td><td>' . self::e($r['status']) . '</td><td>'
                    . ($r['action'] === 'send' ? '<span class="ic-pill is-ok">Will send</span>' : '<span class="ic-muted">Skip: ' . self::e($r['reason']) . '</span>') . '</td></tr>';
            }
            $h .= '</tbody></table></div>';
            if ($send) {
                $h .= '<input type="hidden" name="broadcast_message" value="' . self::e($message) . '" />'
                    . '<input type="hidden" name="after_status" value="' . self::e($after) . '" />'
                    . ($closed ? '<input type="hidden" name="include_closed" value="1" />' : '')
                    . '<button type="submit" name="apply_broadcast_reply" value="1" class="ic-btn is-primary is-sm" onclick="var n = this.form.querySelectorAll(\'input[name=&quot;ticket_ids[]&quot;]:checked\').length;'
                    . ' if (!n) { alert(\'Tick at least one ticket.\'); return false; } return confirm(\'Send this reply to \' + n + \' ticket(s)? Clients get it by email.\');">'
                    . '<i class="fas fa-paper-plane" aria-hidden="true"></i> Send to ticked tickets</button></form>';
            } else {
                $h .= '<p class="ic-muted" style="margin: 0;">No ticket would receive this message.</p>';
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
