<?php

namespace SahdevCloud\Lib;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

use WHMCS\Database\Capsule;

require_once __DIR__ . '/MonitorRules.php';

/**
 * HTML for "Monitoring rules" on the Incident & Server Monitoring page: templates (rule sets applied to many servers),
 * which template each server uses, and each server's checks with the rule in force and a per-server choice.
 * Every form posts monitor_action to AdminController::incidents(), which checks the permission and CSRF.
 */
class MonitorRulesPage
{
    /** @param array $ctx action_url (escaped), csrf (token HTML), can_manage, servers (rows with server_id, server_name, server_type) */
    public static function render(array $ctx): string
    {
        MonitorRules::ensureSchema();
        try {
            $templates = MonitorRules::templates();
            $rules = Capsule::table(MonitorRules::RULES)->orderBy('kind')->orderBy('id')->get()->all();
            $sids = array_map(function ($s) { return (int) $s->server_id; }, $ctx['servers']);
            $assign = MonitorRules::assignments($sids);
            $checks = [];
            foreach (Capsule::table(MonitorRules::CHECKS)->whereIn('server_id', $sids ?: [0])->orderBy('kind')->orderBy('name')->get() as $c) {
                $checks[(int) $c->server_id][] = $c;
            }
        } catch (\Throwable $e) {
            return '<div class="alert alert-warning">Monitoring rules are not available yet: ' . self::e($e->getMessage()) . '</div>';
        }
        $manage = !empty($ctx['can_manage']);
        $used = array_count_values($assign);
        $names = [];
        foreach ($templates as $t) {
            $names[(int) $t->id] = (string) $t->name;
        }

        $h = '<div class="panel panel-default" id="sdvMonitoringRules" style="border-radius: 6px; border: 1px solid var(--sdv-border, #e2e8f0); margin-bottom: 25px;">'
            . '<div class="panel-heading" style="background: var(--sdv-bg-surface, #fff); border-bottom: 2px solid #805ad5; font-weight: 700; color: #6b46c1;"><i class="fas fa-sliders-h"></i> Monitoring rules'
            . '<div style="font-weight: normal; font-size: 12px; color: var(--sdv-text-muted, #718096); margin-top: 3px;">What each server check means and what it does. A template is a set of rules: apply it to many servers, and a change to the template reaches all of them at the next poll. A choice on one server wins over its template.</div></div>'
            . '<div class="panel-body">';

        // Templates and their rules.
        $h .= '<h4 style="margin-top: 0;">Templates</h4>';
        $datalist = 'sdvMonPatterns';
        $h .= '<datalist id="' . $datalist . '"><option value="*">';
        foreach (MonitorRules::CATEGORY_NAMES as $cat => $label) {
            $h .= '<option value="category:' . $cat . '">' . self::e($label) . '</option>';
        }
        $seen = [];
        foreach ($checks as $list) {
            foreach ($list as $c) {
                if ($c->kind === 'service' || $c->kind === 'disk') {
                    $seen[$c->name] = true;
                }
            }
        }
        foreach (array_keys($seen + array_fill_keys(array_keys(MonitorRules::CATEGORIES), true)) as $n) {
            $h .= '<option value="' . self::e($n) . '">';
        }
        $h .= '</datalist>';
        foreach ($templates as $t) {
            $tid = (int) $t->id;
            $h .= '<div style="border: 1px solid var(--sdv-border, #e2e8f0); border-radius: 6px; padding: 12px; margin-bottom: 14px;">'
                . '<div style="display: flex; justify-content: space-between; align-items: center; gap: 8px; flex-wrap: wrap;"><div><strong style="font-size: 15px;">' . DisplayText::label($t->name) . '</strong> '
                . ($t->is_default ? '<span class="label label-primary">Default</span> ' : '')
                . '<span class="text-muted" style="font-size: 12px;">used by ' . (int) ($used[$tid] ?? 0) . ' server(s)' . ($t->is_default ? ', and by any server without a template' : '') . '</span></div>';
            if ($manage) {
                $h .= '<div style="display: flex; gap: 6px; flex-wrap: wrap;">'
                    . self::form('template_rename', ['id' => $tid], $ctx, '<input type="text" name="name" class="form-control input-sm" style="width: 170px;" maxlength="100" value="' . self::e($t->name) . '" aria-label="Template name" /> <button type="submit" class="btn btn-default btn-sm">Rename</button>', 'display: flex; gap: 4px;')
                    . self::form('template_copy', ['id' => $tid], $ctx, '<button type="submit" class="btn btn-default btn-sm"><i class="fas fa-copy"></i> Duplicate</button>')
                    . (!$t->is_default ? self::form('template_default', ['id' => $tid], $ctx, '<button type="submit" class="btn btn-default btn-sm">Make default</button>')
                        . self::form('template_delete', ['id' => $tid], $ctx, '<button type="submit" class="btn btn-danger btn-sm" onclick="return confirm(\'Delete this template? Its servers will use the default template.\');"><i class="fas fa-trash"></i> Delete</button>') : '')
                    . '</div>';
            }
            $h .= '</div>' . self::rulesTable(array_values(array_filter($rules, function ($r) use ($tid) { return $r->server_id === null && (int) $r->template_id === $tid; })), $ctx, ['template_id' => $tid], $datalist) . '</div>';
        }
        if ($manage) {
            $h .= self::form('template_new', [], $ctx, '<input type="text" name="name" class="form-control input-sm" style="width: 220px;" maxlength="100" placeholder="New template name" aria-label="New template name" /> '
                . '<button type="submit" class="btn btn-default btn-sm"><i class="fas fa-plus"></i> New template (copies the default)</button>', 'display: flex; gap: 6px; margin-bottom: 20px;');
        }

        // Servers: which template, what they report now, and per-server choices.
        $h .= '<h4>Servers</h4>';
        if (!$ctx['servers']) {
            return $h . '<p class="text-muted">No active servers in WHMCS.</p></div></div>';
        }
        $options = function ($selected) use ($templates) {
            $o = '';
            foreach ($templates as $t) {
                $o .= '<option value="' . (int) $t->id . '"' . ((int) $t->id === (int) $selected ? ' selected' : '') . '>' . DisplayText::label($t->name) . '</option>';
            }
            return $o;
        };
        if ($manage) {
            $h .= '<form method="post" action="' . $ctx['action_url'] . '" id="sdvMonAssign" style="display: flex; gap: 6px; align-items: center; margin-bottom: 8px;">' . $ctx['csrf']
                . '<input type="hidden" name="monitor_action" value="assign" /><label for="sdvMonAssignTpl" style="margin: 0; font-weight: normal;">Apply template</label>'
                . '<select id="sdvMonAssignTpl" name="template_id" class="form-control input-sm" style="width: auto;">' . $options(0) . '</select>'
                . '<span>to the servers ticked below</span> <button type="submit" class="btn btn-primary btn-sm">Apply</button></form>';
        }
        $h .= '<div class="table-responsive"><table class="table table-condensed" style="font-size: 12px;"><thead><tr>' . ($manage ? '<th><span class="sr-only">Select</span></th>' : '')
            . '<th>Server</th><th>Panel</th><th>Template</th><th>Now</th></tr></thead><tbody>';
        foreach ($ctx['servers'] as $s) {
            $sid = (int) $s->server_id;
            $list = $checks[$sid] ?? [];
            $incidents = count(array_filter($list, function ($c) { return (int) $c->alerted === 1; }));
            $warn = count(array_filter($list, function ($c) { return (int) $c->alerted === 0 && $c->level !== 'none'; }));
            $h .= '<tr>' . ($manage ? '<td><input type="checkbox" name="server_ids[]" value="' . $sid . '" form="sdvMonAssign" aria-label="Select ' . self::e($s->server_name) . '" /></td>' : '')
                . '<td><a href="#sdvMonServer' . $sid . '">' . DisplayText::label($s->server_name) . '</a></td><td>' . self::e($s->server_type) . '</td>'
                . '<td>' . DisplayText::label($names[$assign[$sid] ?? 0] ?? '') . '</td><td>'
                . (!$list ? '<span class="text-muted">Not checked yet</span>'
                    : ($incidents ? '<span class="label label-danger">' . $incidents . ' incident</span> ' : '') . ($warn ? '<span class="label label-warning">' . $warn . ' warning</span> ' : '')
                    . (!$incidents && !$warn ? '<span class="label label-success">All OK</span>' : ''))
                . '</td></tr>';
        }
        $h .= '</tbody></table></div>';

        foreach ($ctx['servers'] as $s) {
            $sid = (int) $s->server_id;
            $list = $checks[$sid] ?? [];
            $serverRules = MonitorRules::rulesFor($sid);
            $h .= '<details id="sdvMonServer' . $sid . '" style="margin-bottom: 8px;"><summary style="cursor: pointer; font-weight: 600;">' . DisplayText::label($s->server_name)
                . ' <span class="text-muted" style="font-weight: normal;">(' . count($list) . ' checks, template ' . DisplayText::label($names[$assign[$sid] ?? 0] ?? '') . ')</span></summary>';
            if (!$list) {
                $h .= '<p class="text-muted" style="margin: 8px 0;">No checks yet: they appear after the next poll.</p></details>';
                continue;
            }
            $h .= '<div class="table-responsive"><table class="table table-condensed" style="font-size: 12px; margin: 6px 0;"><thead><tr><th>Check</th><th>What it is</th><th>Now</th><th>Rule in force</th>'
                . ($manage ? '<th>On this server</th>' : '') . '</tr></thead><tbody>';
            foreach ($list as $c) {
                $res = MonitorRules::resolve(['kind' => $c->kind, 'name' => $c->name, 'state' => $c->state, 'value' => $c->value], $serverRules);
                $own = array_values(array_filter($serverRules, function ($r) use ($c) { return $r->server_id !== null && $r->kind === $c->kind && strtolower($r->pattern) === strtolower($c->name); }));
                $cat = $c->kind === 'service' ? MonitorRules::category($c->name) : '';
                $what = $c->kind === 'service' ? ($cat !== '' ? MonitorRules::CATEGORY_NAMES[$cat] : '<em>Not decided yet</em>') : self::e(ucfirst($c->kind));
                $inForce = $res['rules'] ? implode('<br>', array_map(function ($r) { return ($r->server_id !== null ? 'This server: ' : 'Template: ') . self::e(MonitorRules::describe($r)); }, $res['rules'])) : '<span class="text-muted">No rule</span>';
                $h .= '<tr><td>' . DisplayText::label($c->kind === 'disk' ? 'Disk ' . $c->name : $c->name) . '</td><td>' . $what . '</td><td>' . self::now($c) . '</td><td>' . $inForce . '</td>';
                if ($manage) {
                    $current = $own ? $own[0]->action : 'template';
                    $sel = '<select name="action" class="form-control input-sm" style="width: auto;" aria-label="On this server">';
                    foreach (['template' => 'Follow template', 'incident' => 'Open incident', 'warning' => 'Warn only', 'ignore' => 'Ignore'] as $v => $l) {
                        $sel .= '<option value="' . $v . '"' . ($v === $current ? ' selected' : '') . '>' . $l . '</option>';
                    }
                    $h .= '<td>' . self::form('override', ['server_id' => $sid, 'kind' => $c->kind, 'name' => $c->name], $ctx, $sel . '</select> <button type="submit" class="btn btn-default btn-xs">Save</button>', 'display: flex; gap: 4px; align-items: center;') . '</td>';
                }
                $h .= '</tr>';
            }
            $h .= '</tbody></table></div></details>';
        }

        return $h . '</div></div>';
    }

    /** A template's rules, each row its own form (HTML form attribute), plus an add row. */
    private static function rulesTable(array $rules, array $ctx, array $owner, string $datalist): string
    {
        $manage = !empty($ctx['can_manage']);
        $h = '<div class="table-responsive"><table class="table table-condensed" style="font-size: 12px; margin: 8px 0 0;"><thead><tr><th>What</th><th>Limit</th><th>For (min)</th><th>Action</th><th>Severity</th>'
            . ($manage ? '<th></th>' : '') . '</tr></thead><tbody>';
        $forms = '';
        foreach ($rules as $r) {
            $fid = 'sdvMonRule' . (int) $r->id;
            if (!$manage) {
                $h .= '<tr><td>' . self::what($r->kind, $r->pattern) . '</td><td colspan="4">' . self::e(MonitorRules::describe($r)) . '</td></tr>';
                continue;
            }
            $forms .= '<form method="post" action="' . $ctx['action_url'] . '" id="' . $fid . '">' . $ctx['csrf'] . '<input type="hidden" name="monitor_action" value="rule_save" />'
                . '<input type="hidden" name="id" value="' . (int) $r->id . '" /><input type="hidden" name="kind" value="' . self::e($r->kind) . '" /><input type="hidden" name="pattern" value="' . self::e($r->pattern) . '" /></form>'
                . '<form method="post" action="' . $ctx['action_url'] . '" id="' . $fid . 'd">' . $ctx['csrf'] . '<input type="hidden" name="monitor_action" value="rule_delete" /><input type="hidden" name="id" value="' . (int) $r->id . '" /></form>';
            $h .= '<tr><td>' . self::what($r->kind, $r->pattern) . '</td><td>' . self::limit($r->kind, $r->threshold, $fid) . '</td>'
                . '<td><input type="number" name="for_minutes" form="' . $fid . '" min="0" max="1440" value="' . (int) $r->for_minutes . '" class="form-control input-sm" style="width: 75px;" aria-label="Minutes" /></td>'
                . '<td>' . self::select('action', ['incident' => 'Open incident', 'warning' => 'Warn only', 'ignore' => 'Ignore'], $r->action, $fid) . '</td>'
                . '<td>' . self::select('severity', array_combine(MonitorRules::SEVERITIES, MonitorRules::SEVERITIES), $r->severity, $fid) . '</td>'
                . '<td style="white-space: nowrap;"><button type="submit" form="' . $fid . '" class="btn btn-default btn-xs">Save</button> <button type="submit" form="' . $fid . 'd" class="btn btn-link btn-xs" aria-label="Remove rule">Remove</button></td></tr>';
        }
        if ($manage) {
            $fid = 'sdvMonNew' . md5(json_encode($owner));
            $forms .= '<form method="post" action="' . $ctx['action_url'] . '" id="' . $fid . '">' . $ctx['csrf'] . '<input type="hidden" name="monitor_action" value="rule_save" /><input type="hidden" name="id" value="0" />';
            foreach ($owner as $k => $v) {
                $forms .= '<input type="hidden" name="' . self::e($k) . '" value="' . (int) $v . '" />';
            }
            $forms .= '</form>';
            $h .= '<tr><td style="display: flex; gap: 4px;">' . self::select('kind', ['service' => 'Service', 'disk' => 'Disk', 'load' => 'Load', 'memory' => 'Memory', 'swap' => 'Swap', 'reachable' => 'Reachable'], 'service', $fid)
                . '<input type="text" name="pattern" form="' . $fid . '" list="' . $datalist . '" placeholder="name, category: or *" class="form-control input-sm" style="width: 150px;" maxlength="128" aria-label="Which ones" /></td>'
                . '<td><input type="number" name="threshold" form="' . $fid . '" step="0.1" min="0" max="100" class="form-control input-sm" style="width: 75px;" placeholder="%" aria-label="Limit (disk, load, memory, swap)" /></td>'
                . '<td><input type="number" name="for_minutes" form="' . $fid . '" min="0" max="1440" value="10" class="form-control input-sm" style="width: 75px;" aria-label="Minutes" /></td>'
                . '<td>' . self::select('action', ['incident' => 'Open incident', 'warning' => 'Warn only', 'ignore' => 'Ignore'], 'incident', $fid) . '</td>'
                . '<td>' . self::select('severity', array_combine(MonitorRules::SEVERITIES, MonitorRules::SEVERITIES), 'High', $fid) . '</td>'
                . '<td><button type="submit" form="' . $fid . '" class="btn btn-primary btn-xs"><i class="fas fa-plus"></i> Add</button></td></tr>';
        }

        return $forms . $h . '</tbody></table></div>';
    }

    private static function what(string $kind, string $pattern): string
    {
        if ($kind === 'service') {
            if ($pattern === '*') {
                return 'Any other service <span class="text-muted">(not decided yet)</span>';
            }
            if (strpos($pattern, 'category:') === 0) {
                $cat = substr($pattern, 9);
                return self::e((MonitorRules::CATEGORY_NAMES[$cat] ?? $cat) . ' services');
            }
            return 'Service ' . DisplayText::label($pattern);
        }
        $names = ['disk' => 'Disk', 'load' => 'Load per CPU', 'memory' => 'Memory', 'swap' => 'Swap', 'reachable' => 'Server not reachable'];
        $base = $names[$kind] ?? ucfirst($kind);
        if ($kind === 'disk') {
            return $pattern === '*' ? 'Any disk' : 'Disk ' . DisplayText::label($pattern);
        }

        return self::e($base);
    }

    private static function limit(string $kind, $threshold, string $fid): string
    {
        if (in_array($kind, ['service', 'reachable'], true)) {
            return '<span class="text-muted">When down</span>';
        }

        return '<span style="white-space: nowrap;">≥ <input type="number" name="threshold" form="' . $fid . '" step="0.1" min="0" max="100" value="' . self::e(self::num($threshold)) . '" class="form-control input-sm" style="width: 70px; display: inline-block;" aria-label="Limit" /> '
            . ($kind === 'load' ? '× CPUs' : '%') . '</span>';
    }

    private static function now($c): string
    {
        if ($c->state === 'unknown') {
            $t = '<span class="text-muted">Unknown</span>';
        } elseif ($c->value !== null && !in_array($c->kind, ['service', 'reachable'], true)) {
            $t = self::e(self::num($c->value) . ($c->kind === 'load' ? '× CPUs' : '%'));
        } else {
            $t = ['ok' => 'Up', 'problem' => 'Down', 'off' => 'Off (not watched by the panel)'][$c->state] ?? self::e($c->state);
        }
        if ((int) $c->alerted === 1) {
            $t .= ' <span class="label label-danger">Incident</span>';
        } elseif ($c->level !== 'none') {
            $t .= ' <span class="label label-warning">' . ($c->level === 'incident' ? 'Waiting' : 'Warning') . '</span>';
        }
        if ($c->level !== 'none' && !empty($c->level_since)) {
            $t .= ' <span class="text-muted">since ' . self::e(substr((string) $c->level_since, 0, 16)) . '</span>';
        }

        return $t;
    }

    private static function select(string $name, array $options, string $selected, string $fid): string
    {
        $h = '<select name="' . $name . '" form="' . $fid . '" class="form-control input-sm" style="width: auto;" aria-label="' . ucfirst($name) . '">';
        foreach ($options as $v => $l) {
            $h .= '<option value="' . self::e($v) . '"' . ((string) $v === $selected ? ' selected' : '') . '>' . self::e($l) . '</option>';
        }

        return $h . '</select>';
    }

    private static function form(string $op, array $fields, array $ctx, string $inner, string $style = ''): string
    {
        $h = '<form method="post" action="' . $ctx['action_url'] . '" style="margin: 0;' . $style . '">' . $ctx['csrf'] . '<input type="hidden" name="monitor_action" value="' . $op . '" />';
        foreach ($fields as $k => $v) {
            $h .= '<input type="hidden" name="' . self::e($k) . '" value="' . self::e($v) . '" />';
        }

        return $h . $inner . '</form>';
    }

    /** 80 → "80", 2.50 → "2.5": trims decimals only. */
    private static function num($v): string
    {
        return $v === null || $v === '' ? '' : rtrim(rtrim(number_format((float) $v, 2, '.', ''), '0'), '.');
    }

    private static function e($v): string
    {
        return htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
