<?php

namespace SahdevCloud\Lib;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

use WHMCS\Database\Capsule;
use Carbon\Carbon;

require_once __DIR__ . '/MonitorRules.php';
require_once __DIR__ . '/ServerCheckLog.php';
if (!class_exists(__NAMESPACE__ . '\DisplayText', false)) {
    require_once __DIR__ . '/DisplayText.php';
}

/**
 * The Incident Center's Servers tab and the server column on its Overview (6.8.0): each WHMCS server with its state,
 * load, problems and warnings, its services and disks, and "Polling and roles" (which servers Sahdev polls and what
 * each one is) in place of the old pop-up. Styles: ui/incident-center.css. Posts go to AdminController::incidents()
 * (save_server_monitoring with monitored_servers[] and server_roles[]), which checks permission and CSRF.
 */
class IncidentServersPage
{
    const ROLES = ['auto' => 'Auto-detect', 'root' => 'Root server', 'reseller' => 'Reseller WHM', 'vps_node' => 'Virtualizor VPS node', 'plesk' => 'Plesk server', 'directadmin' => 'DirectAdmin'];
    /** A last check older than this is shown as "Not checked since", never as OK. */
    const STALE_HOURS = 2;
    const ROLE_TAGS =['root' => 'Root', 'reseller' => 'Reseller', 'vps_node' => 'VPS node', 'plesk' => 'Plesk', 'directadmin' => 'DirectAdmin'];

    /**
     * One line per server for the Overview column: state (ok, warn, bad, off), a short word and the load.
     * 6.9.17: a server with monitoring checks is judged by them alone (a warning staff closed stops counting at once,
     * not at the next poll); $statusPage also leaves out the checks staff keep off the status page.
     * @param object[] $servers rows from the controller's server query
     */
    public static function summary(array $servers, bool $statusPage = false): array
    {
        $levels = self::checkLevels(array_map(function ($s) { return (int) $s->server_id; }, $servers), $statusPage);
        $out = [];
        foreach ($servers as $s) {
            $sid = (int) $s->server_id;
            $f = self::facts($s);
            if (!empty($levels[$sid]['rows'])) {
                $f['outages'] = [];
                $f['warnings'] = [];
            }
            $incidents = $levels[$sid]['incident'] ?? 0;
            $warnings = $levels[$sid]['warning'] ?? 0;
            if (!$f['monitored']) {
                $state = 'off';
                $text = 'Paused';
            } elseif ($f['reachable'] === null) {
                $state = 'off';
                $text = 'Not checked yet';
            } elseif (!$f['reachable'] && (!$statusPage || !empty($levels[$sid]['down']))) {
                // 6.9.32: the status page shows a server down only once its check opened an incident in WHMCS.
                $state = 'bad';
                $text = 'Offline';
            } elseif ($incidents || $f['outages']) {
                $n = max($incidents, count($f['outages']));
                $state = 'bad';
                $text = $n . ' problem' . ($n === 1 ? '' : 's');
            } elseif ($warnings || $f['warnings']) {
                $n = max($warnings, count($f['warnings']));
                $state = 'warn';
                $text = $n . ' warning' . ($n === 1 ? '' : 's');
            } elseif ($f['unwatched'] !== '' && !$statusPage) {
                // The server answers, but Sahdev could read nothing on it: never "OK".
                $state = 'warn';
                $text = 'Not watched';
            } elseif ($f['stale'] && !$statusPage) {
                $state = 'warn';
                $text = 'Not checked since ' . $f['polled'];
            } else {
                $state = 'ok';
                $text = 'OK';
            }
            $out[] = ['id' => $sid, 'name' => DisplayText::plain($s->server_name), 'role' => $f['role_tag'], 'state' => $state, 'text' => $text, 'load' => $f['load']];
        }
        // Problems first, then warnings, then the rest by name.
        $rank = ['bad' => 0, 'warn' => 1, 'off' => 2, 'ok' => 3];
        usort($out, function ($a, $b) use ($rank) { return [$rank[$a['state']], strtolower($a['name'])] <=> [$rank[$b['state']], strtolower($b['name'])]; });

        return $out;
    }

    /** Watched servers that answer but gave Sahdev nothing to read: no headline may say "All clear" over them. */
    public static function unwatchedCount(array $servers): int
    {
        return count(array_filter($servers, function ($s) {
            $f = self::facts($s);

            return $f['monitored'] && $f['reachable'] && $f['unwatched'] !== '';
        }));
    }

    /** The same count for callers without the server rows: the staff app's incident feed and home-screen card. */
    public static function unwatchedNow(): int
    {
        try {
            $rows = Capsule::table('tblservers as s')->join('tblsahdevcli_server_telemetry as st', 's.id', '=', 'st.server_id')
                ->where('s.disabled', 0)->where('st.is_reachable', 1)->select('st.is_monitored', 'st.server_stats_json')->get()->all();
        } catch (\Throwable $e) {
            return 0;
        }

        return count(array_filter($rows, function ($s) {
            $stats = (array) json_decode((string) ($s->server_stats_json ?? ''), true);

            return (!isset($s->is_monitored) || (int) $s->is_monitored === 1) && !empty($stats['unwatched']);
        }));
    }

    /** The Overview's server column. */
    public static function column(array $rows, string $actionUrl): string
    {
        $t = self::tally($rows);
        $h = '<section class="ic-panel" aria-labelledby="sdvIcServersHead"><div class="ic-panel-head"><h3 id="sdvIcServersHead">Servers</h3><span class="ic-meta ic-num">'
            . $t['online'] . ' of ' . $t['polled'] . ' online</span></div>';
        if (!$rows) {
            return $h . '<div class="ic-empty">No active servers in WHMCS.</div></section>';
        }
        $h .= '<ul class="ic-servers">';
        foreach (array_slice($rows, 0, 12) as $r) {
            $h .= '<li><a class="ic-server" href="' . $actionUrl . '&amp;tab=servers#sdvSrv' . (int) $r['id'] . '">'
                . '<span class="ic-dot is-' . $r['state'] . '" aria-hidden="true"></span>'
                . '<span style="min-width: 0;"><span class="ic-server-name">' . self::e($r['name']) . '</span>'
                . '<span class="ic-server-sub">' . self::e($r['role']) . ($r['load'] !== '' ? ' · load <span class="ic-mono">' . self::e($r['load']) . '</span>' : '') . '</span></span>'
                . '<span class="ic-server-state' . ($r['state'] === 'bad' || $r['state'] === 'warn' ? ' is-' . $r['state'] : '') . '">' . self::e($r['text']) . '</span></a></li>';
        }
        $h .= '</ul>';
        $more = count($rows) - 12;

        return $h . '<div class="ic-panel-foot"><span>' . ($more > 0 ? '+' . $more . ' more' : 'Problems first') . '</span><a href="' . $actionUrl . '&amp;tab=servers">All servers</a></div></section>';
    }

    /**
     * The Servers tab.
     * @param array $ctx action_url, csrf, servers (rows), can_manage (polling and roles), can_access_server (control
     *                   panel sign-in), open_settings (show "Polling and roles" open)
     */
    public static function render(array $ctx): string
    {
        $servers = $ctx['servers'];
        $rows = self::summary($servers);
        $t = self::tally($rows);
        $h = '<div class="ic-strip" role="list">'
            . self::stat($t['online'] . '<span class="ic-muted" style="font-size: 15px; font-weight: 500;"> of ' . $t['polled'] . '</span>', 'Online', $t['offline'] ? 'is-bad' : '', false)
            . self::stat((string) $t['bad'], 'With problems', 'is-bad', $t['bad'] === 0)
            . self::stat((string) $t['warn'], 'With warnings', 'is-warn', $t['warn'] === 0)
            . self::stat((string) $t['paused'], 'Not polled', '', $t['paused'] === 0)
            . '</div>';
        if (!empty($ctx['can_manage'])) {
            $h .= self::settings($ctx);
        }
        if (!$servers) {
            return $h . '<div class="ic-panel"><div class="ic-empty"><strong>No servers yet</strong>Add your servers in WHMCS under System Settings, Servers; Sahdev polls them from there.</div></div>';
        }
        $h .= '<div class="ic-grid">';
        foreach ($servers as $s) {
            $h .= self::card($s, $ctx);
        }

        return $h . '</div>';
    }

    /** "Polling and roles": which servers Sahdev polls and what each one is. Opens in place, no pop-up. */
    private static function settings(array $ctx): string
    {
        // 6.9.16: where each server is, for the status page's network map (synced with the Sahdev portal).
        $locations = null;
        try {
            if (class_exists(__NAMESPACE__ . '\StatusPageSync') && Capsule::schema()->hasColumn(StatusPageSync::TELEMETRY, 'location_changed_at')) {
                $locations = StatusPageSync::locations();
            }
        } catch (\Throwable $e) {
        }
        $body = '';
        foreach ($ctx['servers'] as $s) {
            $sid = (int) $s->server_id;
            $role = (string) ($s->server_role ?? 'auto');
            $opts = '';
            foreach (self::ROLES as $v => $l) {
                $opts .= '<option value="' . $v . '"' . ($role === $v ? ' selected' : '') . '>' . $l . '</option>';
            }
            $body .= '<tr><td style="width: 44px;"><input type="checkbox" name="monitored_servers[' . $sid . ']" value="1" class="srv-chk" aria-label="Poll ' . self::e($s->server_name) . '"'
                . ((!isset($s->is_monitored) || (int) $s->is_monitored === 1) ? ' checked' : '') . ' /></td>'
                . '<td><strong>' . DisplayText::label($s->server_name) . '</strong><div class="ic-mono ic-muted">' . self::e($s->hostname ?: $s->ipaddress) . '</div></td>'
                . '<td><span class="ic-tag">' . self::e(strtoupper((string) ($s->server_type ?: 'cpanel'))) . '</span></td>'
                . '<td style="width: 230px;"><select name="server_roles[' . $sid . ']" class="form-control input-sm" aria-label="Role of ' . self::e($s->server_name) . '">' . $opts . '</select></td>';
            if ($locations !== null) {
                $loc = $locations[$sid] ?? ['name' => null, 'lat' => null, 'lng' => null];
                $coord = function ($field, $label, $limit) use ($sid, $loc, $s) {
                    return '<input type="number" name="server_' . $field . '[' . $sid . ']" value="' . ($loc[$field] !== null ? self::e((string) $loc[$field]) : '') . '" step="0.0001" min="-' . $limit . '" max="' . $limit
                        . '" class="form-control input-sm" placeholder="' . $label . '" aria-label="' . $label . ' of ' . self::e($s->server_name) . '" />';
                };
                $body .= '<td style="min-width: 230px;"><input type="text" name="server_location[' . $sid . ']" value="' . self::e((string) $loc['name']) . '" list="sdvCities" maxlength="80"'
                    . ' class="form-control input-sm" placeholder="e.g. Frankfurt, DE" aria-label="Location of ' . self::e($s->server_name) . '" />'
                    . '<div style="display: flex; gap: 4px; margin-top: 4px;">' . $coord('lat', 'Latitude', 90) . $coord('lng', 'Longitude', 180) . '</div></td>';
            }
            $body .= '</tr>';
        }
        $cities = '';
        if ($locations !== null) {
            foreach (StatusPageSync::CITY_NAMES as $city) {
                $cities .= '<option value="' . self::e($city) . '"></option>';
            }
            $cities = '<datalist id="sdvCities">' . $cities . '</datalist>';
        }
        $all = 'document.querySelectorAll(\'#sdvServerSettings .srv-chk\').forEach(function (c) { c.checked = %s; }); return false;';

        return '<details class="ic-more" id="sdvServerSettings"' . (!empty($ctx['open_settings']) ? ' open' : '') . '><summary><i class="fas fa-sliders-h" aria-hidden="true"></i> Polling and roles'
            . ' <span class="ic-meta">Which servers Sahdev polls, and what each one is</span></summary><div class="ic-more-body">'
            . '<form method="post" action="' . $ctx['action_url'] . '&amp;tab=servers">' . $ctx['csrf'] . '<input type="hidden" name="save_server_monitoring" value="1" />'
            . '<p class="ic-hint">Unticked servers are not polled by the cron. The role decides which monitoring template a server follows when it has none of its own; Auto-detect reads it from WHMCS.'
            . ($locations !== null ? ' The location places the server on your Sahdev status page\'s map: a city from the list is found by its name; for any other place, add its latitude and longitude. Changes made in the Sahdev portal show here after the next cron run.' : '') . '</p>'
            . '<div class="ic-toolbar" style="margin-bottom: 8px;"><button type="button" class="ic-btn is-xs" onclick="' . sprintf($all, 'true') . '">Tick all</button>'
            . '<button type="button" class="ic-btn is-xs" onclick="' . sprintf($all, 'false') . '">Untick all</button></div>'
            . '<div class="table-responsive"><table class="table"><thead><tr><th>Poll</th><th>Server</th><th>Type</th><th>Role</th>' . ($locations !== null ? '<th>Location on the status page</th>' : '') . '</tr></thead><tbody>' . $body . '</tbody></table></div>' . $cities
            . '<div class="ic-toolbar" style="margin-top: 12px;"><button type="submit" class="ic-btn is-primary is-sm"><i class="fas fa-save" aria-hidden="true"></i> Save polling and roles</button></div>'
            . '</form></div></details>';
    }

    /** One server: name, role, state, sign-in, load, problems, warnings, services and disks, last check. */
    private static function card($s, array $ctx): string
    {
        $sid = (int) $s->server_id;
        $f = self::facts($s);
        if (!$f['monitored']) {
            $pill = '<span class="ic-pill">Paused</span>';
            $tone = '';
        } elseif ($f['reachable'] === false) {
            $pill = '<span class="ic-pill is-bad">Offline</span>';
            $tone = ' is-bad';
        } elseif ($f['outages']) {
            $pill = '<span class="ic-pill is-bad">Degraded</span>';
            $tone = ' is-bad';
        } elseif ($f['reachable'] === null) {
            $pill = '<span class="ic-pill">Not checked yet</span>';
            $tone = '';
        } elseif ($f['unwatched'] !== '') {
            // The server answers, but Sahdev could read nothing on it: never "Online, all fine".
            $pill = '<span class="ic-pill is-warn">Not watched</span>';
            $tone = ' is-warn';
        } else {
            $pill = '<span class="ic-pill is-ok">Online</span>';
            $tone = $f['warnings'] ? ' is-warn' : '';
        }
        $login = '';
        if (!empty($ctx['can_access_server']) && class_exists(__NAMESPACE__ . '\ServerTelemetryService')) {
            $login = '<a class="ic-btn is-xs" href="' . self::e(ServerTelemetryService::getServerAccessUrl($sid)) . '" target="_blank" rel="noopener" title="Sign in to the control panel">'
                . '<i class="fas fa-sign-in-alt" aria-hidden="true"></i> Log in</a>';
        }
        $h = '<article class="ic-card' . $tone . '" id="sdvSrv' . $sid . '"><div class="ic-card-head"><div style="min-width: 0;"><h3>' . DisplayText::label($s->server_name)
            . ' <span class="ic-tag">' . self::e($f['role_tag']) . '</span></h3><div class="ic-mono ic-muted" style="margin-top: 3px;">' . self::e($s->hostname ?: $s->ipaddress) . '</div></div>'
            . '<div class="ic-toolbar">' . $pill . $login . '</div></div><div class="ic-card-body">'
            . '<dl class="ic-kv" style="margin: 0;"><div><dt>Load</dt><dd class="ic-mono">' . self::e($f['load'] !== '' ? $f['load'] : '-') . '</dd></div>'
            . '<div><dt>Panel</dt><dd>' . self::e(strtoupper((string) ($s->server_type ?: 'cPanel'))) . '</dd></div>'
            . '<div><dt>Accounts</dt><dd class="ic-num">' . (int) $f['accounts'] . '</dd></div></dl>';
        if ($f['outages']) {
            $h .= self::issues($f['outages'], 'is-bad', 'Problems');
        }
        if ($f['warnings']) {
            $h .= self::issues($f['warnings'], 'is-warn', 'Warnings');
        }
        if ($f['reachable'] === false && !empty($s->reachability_error)) {
            $h .= '<div class="ic-issues is-bad">' . self::e($s->reachability_error) . '</div>';
        }
        if ($f['reachable'] && $f['unwatched'] !== '') {
            $h .= '<div class="ic-issues is-warn">' . self::e('Not watched: ' . $f['unwatched']) . '</div>';
        } elseif (!$f['outages'] && !$f['warnings'] && $f['items'] && $f['reachable']) {
            // Rows keep the panel's own marks; the rules decide what alerts. Never "all fine" above a row marked Problem.
            $marked = count(array_filter($f['items'], function ($it) { return in_array($it['status'], ['critical', 'warning'], true); }));
            $h .= '<div class="ic-ok-line"><span class="ic-dot is-ok" aria-hidden="true"></span> ' . ($marked
                ? 'No rule is failing. ' . $marked . ' of ' . count($f['items']) . ' rows below are marked, but your rules ignore or allow them, or staff closed the warning.'
                : 'All ' . count($f['items']) . ' services and disks are fine.') . '</div>';
        }
        $h .= '</div>';
        if ($f['notices']) {
            $list = '';
            foreach ($f['notices'] as $n) {
                $list .= '<li>' . self::e($n) . '</li>';
            }
            $h .= '<details class="ic-more is-flat"><summary>Account notices <span class="ic-meta ic-num">' . count($f['notices']) . '</span></summary><div class="ic-more-body"><ul style="margin: 0; padding-left: 18px; font-size: 12.5px; max-height: 160px; overflow: auto;">' . $list . '</ul></div></details>';
        }
        if ($f['items']) {
            $rows = '';
            foreach ($f['items'] as $it) {
                $st = $it['status'];
                $rows .= '<tr><td><strong>' . self::e($it['name']) . '</strong></td><td class="ic-mono">' . self::e($it['details']) . '</td><td>'
                    . '<span class="ic-pill ' . ($st === 'critical' ? 'is-bad' : ($st === 'warning' ? 'is-warn' : ($st === 'off' ? '' : 'is-ok'))) . '">' . self::e($st === 'critical' ? 'Problem' : ($st === 'warning' ? 'Warning' : ($st === 'off' ? 'Not watched' : 'OK'))) . '</span></td></tr>';
            }
            $h .= '<details class="ic-more is-flat"><summary>Services and disks <span class="ic-meta ic-num">' . count($f['items']) . '</span></summary><div class="ic-more-body" style="max-height: 300px; overflow: auto;">'
                . '<table class="table"><thead><tr><th>What</th><th>Now</th><th>State</th></tr></thead><tbody>' . $rows . '</tbody></table></div></details>';
        }

        // 6.9.32: what the checks found over the last 90 days, and why a failure did or did not open an incident.
        $history = ServerCheckLog::rows($sid, 40);
        $h .= '<details class="ic-more is-flat"><summary>Check history <span class="ic-meta ic-num">' . count($history) . ($history && count($history) >= 40 ? '+' : '') . '</span></summary>'
            . '<div class="ic-more-body" style="max-height: 320px; overflow: auto;">'
            . ServerCheckLog::html($history, 'No failed checks in the last 90 days.') . '</div></details>';

        return $h . '<div class="ic-card-foot"><span>Last checked</span><span class="ic-mono">' . self::e($f['polled']) . '</span></div></article>';
    }

    /** What the last poll stored for a server, in one shape. */
    public static function facts($s): array
    {
        $stats = !empty($s->server_stats_json) ? (array) json_decode((string) $s->server_stats_json, true) : [];
        $accounts = !empty($s->accounts_data_json) ? json_decode((string) $s->accounts_data_json, true) : [];
        $outages = (array) ($stats['flagged_service_outages'] ?? []);
        $warnings = (array) ($stats['flagged_system_warnings'] ?? []);
        $notices = (array) ($stats['flagged_account_notices'] ?? []);
        if (!$outages && !$warnings && !empty($stats['flagged_items'])) {
            foreach ((array) $stats['flagged_items'] as $item) {
                if (strpos($item, 'Account') !== false) {
                    $notices[] = $item;
                } elseif (strpos($item, 'DOWN') !== false || strpos($item, 'unreachable') !== false || strpos($item, 'Critical') !== false) {
                    $outages[] = $item;
                } else {
                    $warnings[] = $item;
                }
            }
        }
        $items = [];
        foreach ((array) ($stats['services'] ?? []) as $x) {
            $items[] = ['name' => (string) ($x['name'] ?? 'Service'), 'details' => (string) ($x['details'] ?? ($x['version'] ?? 'up')), 'status' => (string) ($x['status'] ?? 'ok')];
        }
        if (isset($stats['cpu_count'])) {
            $items[] = ['name' => 'CPUs', 'details' => (string) $stats['cpu_count'], 'status' => 'ok'];
        }
        if (isset($stats['memory_used_percent'])) {
            $m = round((float) $stats['memory_used_percent'], 2);
            $items[] = ['name' => 'Memory', 'details' => $m . '%', 'status' => $m >= 90 ? 'critical' : ($m >= 80 ? 'warning' : 'ok')];
        }
        if (isset($stats['swap_used_percent'])) {
            $sw = round((float) $stats['swap_used_percent'], 2);
            $items[] = ['name' => 'Swap', 'details' => $sw . '%', 'status' => $sw >= 80 ? 'warning' : 'ok'];
        }
        foreach ((array) ($stats['disks'] ?? []) as $d) {
            $items[] = ['name' => (string) ($d['name'] ?? ('Disk ' . ($d['mount'] ?? ''))), 'details' => (string) ($d['details'] ?? (($d['percent'] ?? '0') . '%')), 'status' => (string) ($d['status'] ?? 'ok')];
        }
        $role = (string) ($s->server_role ?? 'auto');
        if (($role === 'auto' || $role === '') && class_exists(__NAMESPACE__ . '\ServerTelemetryService')) {
            $role = (string) ServerTelemetryService::detectServerRole($s);
        }

        return [
            'monitored' => !isset($s->is_monitored) || (int) $s->is_monitored === 1,
            'reachable' => ($s->is_reachable ?? null) === null ? null : (bool) (int) $s->is_reachable,
            'load' => isset($s->server_load) && $s->server_load !== null ? (string) $s->server_load : '',
            'accounts' => is_array($accounts) ? count($accounts) : 0,
            'polled' => !empty($s->last_polled_at) ? substr((string) $s->last_polled_at, 0, 16) : 'Never',
            // Checks that stopped running (cron stopped) must not leave an old "OK" on the page.
            'stale' => !empty($s->last_polled_at) && Carbon::parse((string) $s->last_polled_at)->lessThan(Carbon::now()->subHours(self::STALE_HOURS)),
            'unwatched' => (string) ($stats['unwatched'] ?? ''),
            'role_tag' => self::ROLE_TAGS[$role] ?? strtoupper((string) ($s->server_type ?: 'cPanel')),
            'outages' => array_values(array_map('strval', $outages)),
            'warnings' => array_values(array_map('strval', $warnings)),
            'notices' => array_values(array_map('strval', $notices)),
            'items' => $items,
        ];
    }

    /** server_id => ['rows' => checks stored, 'incident' => n, 'warning' => n] from the monitoring checks. */
    private static function checkLevels(array $sids, bool $statusPage = false): array
    {
        $out = [];
        if (!$sids) {
            return $out;
        }
        try {
            $skip = $statusPage && Capsule::schema()->hasColumn(MonitorRules::CHECKS, 'status_page_skip');
            foreach (Capsule::table(MonitorRules::CHECKS)->whereIn('server_id', $sids)->get(array_merge(['server_id', 'kind', 'level', 'alerted'], $skip ? ['status_page_skip'] : [])) as $c) {
                $sid = (int) $c->server_id;
                $out[$sid]['rows'] = ($out[$sid]['rows'] ?? 0) + 1;
                if ($c->level === 'none' || ($skip && (int) $c->status_page_skip === 1)) {
                    continue;
                }
                $key = (int) $c->alerted === 1 ? 'incident' : 'warning';
                if ($key === 'incident' && $c->kind === 'reachable') {
                    $out[$sid]['down'] = true;
                }
                $out[$sid][$key] = ($out[$sid][$key] ?? 0) + 1;
            }
        } catch (\Throwable $e) {
        }

        return $out;
    }

    private static function issues(array $list, string $tone, string $title): string
    {
        $h = '<ul class="ic-issues ' . $tone . '" aria-label="' . self::e($title) . '">';
        foreach (array_slice($list, 0, 8) as $item) {
            $h .= '<li>' . self::e(trim(preg_replace('/[\x{1F300}-\x{1FAFF}\x{2600}-\x{27BF}]/u', '', $item))) . '</li>';
        }

        return $h . (count($list) > 8 ? '<li>and ' . (count($list) - 8) . ' more</li>' : '') . '</ul>';
    }

    /** online and polled count the same way on the Overview and the Servers tab: paused servers are left out of both. */
    private static function tally(array $rows): array
    {
        $n = function ($fn) use ($rows) { return count(array_filter($rows, $fn)); };

        return [
            'online' => $n(function ($r) { return $r['state'] !== 'off' && $r['text'] !== 'Offline'; }),
            'polled' => $n(function ($r) { return $r['text'] !== 'Paused'; }),
            'paused' => $n(function ($r) { return $r['text'] === 'Paused'; }),
            'offline' => $n(function ($r) { return $r['text'] === 'Offline'; }),
            'bad' => $n(function ($r) { return $r['state'] === 'bad'; }),
            'warn' => $n(function ($r) { return $r['state'] === 'warn'; }),
        ];
    }

    /** A stat cell: the number in ink (muted when zero), a status dot by the label when it matters. */
    private static function stat(string $valueHtml, string $label, string $tone, bool $zero): string
    {
        return '<div class="ic-stat" role="listitem"><b' . ($zero ? ' class="is-zero"' : '') . '>' . $valueHtml . '</b><span>'
            . ($tone !== '' && !$zero ? '<span class="ic-dot ' . $tone . '" aria-hidden="true"></span>' : '') . self::e($label) . '</span></div>';
    }

    private static function e($v): string
    {
        return htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
