<?php

namespace SahdevCloud\Lib;

use WHMCS\Database\Capsule;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

// Loaded only when not loaded yet (scratch/test_mobile_status.php stands in for the ones that need WHMCS).
foreach (['ServerTelemetryService', 'IncidentTeam', 'IncidentCenterService', 'PermissionService', 'IncidentServersPage', 'StatusPageSync'] as $sdvClass) {
    if (!class_exists(__NAMESPACE__ . '\\' . $sdvClass, false)) {
        require_once __DIR__ . '/' . $sdvClass . '.php';
    }
}
unset($sdvClass);

/**
 * The staff app's Servers tab, Status page tab and incident settings (6.9.22): mobile_servers, mobile_server_action,
 * mobile_status_page and mobile_status_action. MobileAccess already required Incident access, and POST for the two
 * actions. The status page's own settings and services also need Sahdev's Settings access, because the portal keeps
 * them for workspace owners and admins. Status page calls go to Sahdev Cloud (contracts/v1/status.md "The staff app");
 * what staff change there comes back into the Incident Center through the usual mirror, which runs at once after each change.
 */
class MobileStatus
{
    /** @var \SahdevCloud\Lib\Cloud\CloudClient|null tests set a client with a fake transport; otherwise the saved Cloud connection */
    public static $cloud = null;

    /** Cloud ops of mobile_status_action: method, path (with {id} and {update}), the fields sent, whether Settings access is needed. */
    const CLOUD_OPS = [
        'page' => ['PUT', 'status/admin/page', ['enabled', 'title', 'intro', 'banner', 'banner_tone', 'show_uptime', 'show_uptime_percent', 'show_response_time', 'show_map', 'fold_groups', 'subscribe_enabled'], true],
        'component' => ['PUT', 'status/admin/components/{id}', ['visible', 'name', 'group', 'description', 'pinned_status', 'status'], true],
        // 6.9.25: posted_at, the time an update shows (ISO 8601; empty is now).
        'item_add' => ['POST', 'status/admin/items', ['kind', 'title', 'impact', 'status', 'message', 'components', 'starts_at', 'ends_at', 'posted_at'], false],
        'item_edit' => ['PUT', 'status/admin/items/{id}', ['title', 'impact', 'components', 'starts_at', 'ends_at'], false],
        'item_hide' => ['PUT', 'status/admin/items/{id}/hidden', ['hidden'], false],
        'item_update' => ['POST', 'status/admin/items/{id}/updates', ['status', 'message', 'posted_at'], false],
        'update_edit' => ['PUT', 'status/admin/items/{id}/updates/{update}', ['message', 'posted_at'], false],
        'item_delete' => ['DELETE', 'status/admin/items/{id}', [], false],
        'ann_add' => ['POST', 'status/admin/announcements', ['tag', 'title', 'body', 'link_label', 'link_url', 'starts_at', 'ends_at'], false],
        'ann_edit' => ['PUT', 'status/admin/announcements/{id}', ['tag', 'title', 'body', 'link_label', 'link_url', 'starts_at', 'ends_at'], false],
        'ann_hide' => ['PUT', 'status/admin/announcements/{id}/hidden', ['hidden'], false],
        'ann_delete' => ['DELETE', 'status/admin/announcements/{id}', [], false],
    ];
    const BOOLS = ['enabled', 'show_uptime', 'show_uptime_percent', 'show_response_time', 'show_map', 'fold_groups', 'subscribe_enabled', 'visible', 'hidden'];
    /** Empty means "none" for these, not "leave as is". */
    const NULLABLE = ['intro', 'banner', 'group', 'description', 'pinned_status', 'starts_at', 'ends_at', 'body', 'link_label', 'link_url', 'posted_at'];

    public static function handle(string $action, int $adminId, array $in): array
    {
        try {
            switch ($action) {
                case 'mobile_servers':
                    return self::servers($adminId);
                case 'mobile_server_action':
                    return self::serverAction($adminId, $in);
                case 'mobile_status_page':
                    return self::statusPage($adminId);
                case 'mobile_status_action':
                    return self::statusAction($adminId, $in);
            }
        } catch (\Throwable $e) {
            ModuleLogger::warning('MobileStatus.' . $action, $e->getMessage(), null);

            return self::fail('That did not work. Try again, or use the Incident Center in WHMCS.');
        }

        return self::fail('Unknown action.');
    }

    /** Every active WHMCS server: state first (problems, warnings, paused, fine), with what the last poll saw and its checks. */
    public static function servers(int $adminId, string $message = ''): array
    {
        ServerTelemetryService::ensureSchema();
        $rows = Capsule::table('tblservers as s')->leftJoin('tblsahdevcli_server_telemetry as st', 's.id', '=', 'st.server_id')->where('s.disabled', 0)
            ->select('s.id as server_id', 's.name as server_name', 's.hostname', 's.ipaddress', 's.type as server_type',
                Capsule::raw('COALESCE(st.server_role, "auto") as server_role'), Capsule::raw('COALESCE(st.is_monitored, 1) as is_monitored'),
                'st.server_load', 'st.is_reachable', 'st.reachability_error', 'st.accounts_data_json', 'st.server_stats_json', 'st.last_polled_at')
            ->get()->all();
        $byId = [];
        foreach ($rows as $s) {
            $byId[(int) $s->server_id] = $s;
        }
        $locations = self::locating() ? StatusPageSync::locations() : null;
        $checks = self::checks(array_keys($byId));
        $out = [];
        foreach (IncidentServersPage::summary($rows) as $sum) {
            $s = $byId[$sum['id']];
            $f = IncidentServersPage::facts($s);
            $loc = $locations[$sum['id']] ?? null;
            $out[] = [
                'id' => $sum['id'], 'name' => $sum['name'], 'host' => (string) ($s->hostname ?: $s->ipaddress), 'type' => strtoupper((string) ($s->server_type ?: 'cpanel')),
                'role' => (string) ($s->server_role ?: 'auto'), 'role_label' => $sum['role'], 'monitored' => $f['monitored'], 'state' => $sum['state'], 'text' => $sum['text'],
                'load' => $sum['load'], 'accounts' => $f['accounts'], 'polled' => $f['polled'], 'reachable' => $f['reachable'],
                'error' => $f['reachable'] === false ? (string) ($s->reachability_error ?? '') : '',
                'problems' => $f['outages'], 'warnings' => $f['warnings'], 'notices' => count($f['notices']), 'items' => $f['items'],
                'checks' => $checks[$sum['id']] ?? [],
                'location' => $locations === null ? null : ['name' => $loc['name'] ?? null, 'lat' => $loc['lat'] ?? null, 'lng' => $loc['lng'] ?? null],
            ];
        }
        $n = function (callable $fn) use ($out) {
            return count(array_filter($out, $fn));
        };

        return ['status' => 'success'] + ($message !== '' ? ['message' => $message] : []) + [
            'servers' => $out,
            'tally' => ['watched' => $n(function ($r) { return $r['monitored']; }), 'online' => $n(function ($r) { return $r['monitored'] && $r['reachable'] === true; }),
                'problems' => $n(function ($r) { return $r['state'] === 'bad'; }), 'warnings' => $n(function ($r) { return $r['state'] === 'warn'; }),
                'paused' => $n(function ($r) { return !$r['monitored']; })],
            'roles' => IncidentServersPage::ROLES,
            'cities' => $locations === null ? [] : StatusPageSync::CITY_NAMES,
        ];
    }

    /** watch (on), role (role), location (name, lat, lng), test, poll_all. */
    public static function serverAction(int $adminId, array $in): array
    {
        $op = (string) ($in['op'] ?? '');
        if ($op === 'poll_all') {
            @set_time_limit(180);
            $res = ServerTelemetryService::pollActiveServers(true);

            return self::servers($adminId, 'Checked ' . (int) ($res['polled'] ?? 0) . ' server(s) now.');
        }
        $sid = (int) ($in['server_id'] ?? 0);
        $server = $sid > 0 ? Capsule::table('tblservers')->where('id', $sid)->where('disabled', 0)->first() : null;
        if (!$server) {
            return self::fail('This server is no longer active in WHMCS.');
        }
        if ($op === 'test') {
            @set_time_limit(120);
            $t = ServerTelemetryService::testServer($sid);
            if (empty($t['ok'])) {
                return self::fail((string) ($t['message'] ?? 'The test did not run.'));
            }

            return ['status' => 'success', 'test' => [
                'server' => $t['server'], 'reachable' => $t['reachable'], 'ms' => $t['ms'], 'error' => $t['error'], 'access' => $t['access'],
                'sources' => array_values(array_map('strval', (array) $t['sources'])), 'notes' => array_values(array_map('strval', (array) $t['notes'])),
                'calls' => array_values(array_map(function ($c) {
                    return ['call' => (string) ($c['call'] ?? ''), 'code' => (int) ($c['code'] ?? 0), 'ms' => (int) ($c['ms'] ?? 0), 'ok' => !empty($c['ok']), 'error' => (string) ($c['error'] ?? '')];
                }, (array) $t['calls'])),
                'checks' => array_values(array_map(function ($c) {
                    return ['name' => (string) ($c['name'] ?? ''), 'kind' => (string) ($c['kind'] ?? ''), 'state' => (string) ($c['state'] ?? ''),
                        'value' => isset($c['value']) && $c['value'] !== null ? (float) $c['value'] : null, 'detail' => (string) ($c['detail'] ?? ''),
                        'verdict' => (string) ($c['verdict'] ?? ''), 'level' => (string) ($c['level'] ?? 'none')];
                }, (array) $t['checks'])),
            ]];
        }
        $current = Capsule::table('tblsahdevcli_server_telemetry')->where('server_id', $sid)->first();
        $role = (string) ($current->server_role ?? 'auto');
        $watched = !$current || (int) $current->is_monitored === 1;
        if ($op === 'watch') {
            $watched = !empty($in['on']) && $in['on'] !== '0' && $in['on'] !== 'false';
            $done = $watched ? "Sahdev watches {$server->name} again." : "{$server->name} is paused: the cron no longer checks it.";
        } elseif ($op === 'role') {
            $role = (string) ($in['role'] ?? '');
            if (!isset(IncidentServersPage::ROLES[$role])) {
                return self::fail('Choose one of the roles.');
            }
            $done = "{$server->name} is now: " . IncidentServersPage::ROLES[$role] . '.';
        } elseif ($op === 'location') {
            if (!self::locating()) {
                return self::fail('Update Sahdev on WHMCS to 6.9.16 or later to place servers on the map.');
            }
            $done = '';
        } else {
            return self::fail('Unknown server action.');
        }
        // The same row the Servers page saves ("Polling and roles").
        Capsule::table('tblsahdevcli_server_telemetry')->updateOrInsert(['server_id' => $sid], [
            'server_name' => (string) ($server->name ?? 'Server #' . $sid), 'server_host' => (string) ($server->hostname ?: $server->ipaddress),
            'server_type' => (string) ($server->type ?? 'cpanel'), 'server_role' => $role, 'is_monitored' => $watched ? 1 : 0, 'updated_at' => gmdate('Y-m-d H:i:s'),
        ]);
        if ($op === 'location') {
            $changed = StatusPageSync::saveLocations([$sid => (string) ($in['name'] ?? '')], [$sid => $in['lat'] ?? null], [$sid => $in['lng'] ?? null]);
            $done = $changed > 0 ? 'Location saved. It reaches your Sahdev status page with the next cron run.' : 'Nothing changed.';
        }

        return self::servers($adminId, $done);
    }

    /** The status page as Sahdev Cloud has it, plus the Incident Center's own settings. */
    public static function statusPage(int $adminId, string $message = ''): array
    {
        $client = self::$cloud ?: StatusPageSync::client();
        if (!$client) {
            return self::wrap(['connected' => false, 'note' => StatusPageSync::NOT_CONNECTED], $adminId);
        }
        $resp = $client->get('status/admin', 20);

        return self::cloudAnswer($resp, $adminId, $message);
    }

    public static function statusAction(int $adminId, array $in): array
    {
        $op = (string) ($in['op'] ?? '');
        if ($op === 'settings') {
            if (isset($in['remind_minutes'])) {
                IncidentTeam::setRemindMinutes((int) $in['remind_minutes']);
            }
            if (isset($in['auto_post'])) {
                StatusPageSync::setAuto(self::bool($in['auto_post']));
            }

            return self::statusPage($adminId, 'Incident settings saved.');
        }
        if (!isset(self::CLOUD_OPS[$op])) {
            return self::fail('Unknown status page action.');
        }
        [$method, $path, $fields, $settings] = self::CLOUD_OPS[$op];
        if ($settings && !self::canSettings($adminId)) {
            return self::fail('Only staff who may change Sahdev settings can change the status page itself or its services.');
        }
        $path = strtr($path, ['{id}' => (string) (int) ($in['id'] ?? 0), '{update}' => (string) (int) ($in['update_id'] ?? 0)]);
        $body = [];
        foreach ($fields as $f) {
            if (!array_key_exists($f, $in)) {
                continue;
            }
            $v = $in[$f];
            if (in_array($f, self::BOOLS, true)) {
                $body[$f] = self::bool($v);
            } elseif ($f === 'components') {
                $body[$f] = array_values(array_filter(array_map('intval', is_array($v) ? $v : explode(',', (string) $v))));
            } elseif (in_array($f, self::NULLABLE, true) && trim((string) $v) === '') {
                $body[$f] = null;
            } else {
                $body[$f] = is_scalar($v) ? (string) $v : '';
            }
        }
        $client = self::$cloud ?: StatusPageSync::client();
        if (!$client) {
            return self::fail(StatusPageSync::NOT_CONNECTED);
        }
        $resp = $client->request($method, $path, $method === 'DELETE' ? null : $body, 20);
        if ($resp['code'] === 200 && ($resp['json']['status'] ?? '') === 'success') {
            // Bring the change into the Incident Center now, not at the next cron run.
            try {
                StatusPageSync::pull($client);
            } catch (\Throwable $e) {
            }
        }

        return self::cloudAnswer($resp, $adminId, '');
    }

    /** A Cloud answer for the app: the state, or a readable refusal. */
    private static function cloudAnswer(array $resp, int $adminId, string $message): array
    {
        $json = (array) $resp['json'];
        if ($resp['code'] === 200 && ($json['status'] ?? '') === 'success') {
            if ($message !== '' && empty($json['message'])) {
                $json['message'] = $message;
            }

            return self::wrap(['connected' => true] + $json, $adminId);
        }
        $code = (string) ($json['code'] ?? '');
        if ($resp['code'] === 404 && $code === '') {
            return self::fail('Sahdev Cloud does not offer this yet. Try again later.');
        }
        if ($code === 'feature_not_in_plan' || $code === 'not_activated') {
            // Not an error for the app: it shows the reason in place of the page.
            return self::wrap(['connected' => true, 'available' => false, 'note' => StatusPageSync::error($resp)], $adminId);
        }

        return self::fail(StatusPageSync::error($resp));
    }

    /** What every status page answer carries besides Cloud's state. */
    private static function wrap(array $out, int $adminId): array
    {
        $keys = [];
        foreach ((array) ($out['items'] ?? []) as $item) {
            if (is_array($item) && !empty($item['key'])) {
                $keys[] = (string) $item['key'];
            }
        }

        return $out + ['status' => 'success', 'available' => true] + [
            'settings' => ['auto_post' => StatusPageSync::autoOn(), 'remind_minutes' => IncidentTeam::remindMinutes()],
            'can' => ['items' => true, 'page' => self::canSettings($adminId)],
            // Status page key => the Incident Center's incident, so the app can open it.
            'incidents' => (object) self::incidentIds($keys),
        ];
    }

    /** @return array<string, int> */
    private static function incidentIds(array $keys): array
    {
        if (!$keys) {
            return [];
        }
        $out = [];
        try {
            $T = IncidentCenterService::TABLE;
            $mirror = Capsule::schema()->hasColumn($T, 'status_page_key');
            $rows = Capsule::table($T)->where(function ($q) use ($keys, $mirror) {
                $q->whereIn('incident_num', $keys);
                if ($mirror) {
                    $q->orWhereIn('status_page_key', $keys);
                }
            })->get(array_merge(['id', 'incident_num'], $mirror ? ['status_page_key'] : []));
            foreach ($rows as $r) {
                $out[(string) (!empty($r->status_page_key) ? $r->status_page_key : $r->incident_num)] = (int) $r->id;
            }
        } catch (\Throwable $e) {
        }

        return $out;
    }

    /** server_id => the monitoring checks the last polls kept, worst first. */
    private static function checks(array $sids): array
    {
        $out = [];
        if (!$sids) {
            return $out;
        }
        try {
            if (!Capsule::schema()->hasTable(MonitorRules::CHECKS)) {
                return $out;
            }
            $skip = Capsule::schema()->hasColumn(MonitorRules::CHECKS, 'status_page_skip');
            $rows = Capsule::table(MonitorRules::CHECKS)->whereIn('server_id', $sids)->orderBy('name')
                ->get(array_merge(['server_id', 'kind', 'name', 'state', 'value', 'detail', 'level', 'level_since', 'alerted', 'last_seen_at'], $skip ? ['status_page_skip'] : []));
            $rank = ['incident' => 0, 'warning' => 1];
            foreach ($rows as $c) {
                $level = (int) $c->alerted === 1 && $c->level !== 'none' ? 'incident' : ((string) $c->level !== 'none' ? 'warning' : 'none');
                $out[(int) $c->server_id][] = ['kind' => (string) $c->kind, 'name' => (string) $c->name, 'state' => (string) $c->state,
                    'value' => $c->value !== null ? (float) $c->value : null, 'detail' => (string) ($c->detail ?? ''), 'level' => $level,
                    'since' => $c->level_since ? (string) $c->level_since : null, 'seen' => $c->last_seen_at ? (string) $c->last_seen_at : null,
                    'off_status_page' => $skip && (int) $c->status_page_skip === 1];
            }
            foreach ($out as &$list) {
                usort($list, function ($a, $b) use ($rank) {
                    return [$rank[$a['level']] ?? 2, $a['name']] <=> [$rank[$b['level']] ?? 2, $b['name']];
                });
            }
            unset($list);
        } catch (\Throwable $e) {
        }

        return $out;
    }

    private static function locating(): bool
    {
        try {
            return Capsule::schema()->hasColumn(StatusPageSync::TELEMETRY, 'location_changed_at');
        } catch (\Throwable $e) {
            return false;
        }
    }

    private static function canSettings(int $adminId): bool
    {
        return PermissionService::hasPermission($adminId, PermissionService::PERM_SETTINGS_MANAGE);
    }

    private static function bool($v): bool
    {
        return $v === true || $v === 1 || in_array(strtolower(trim((string) $v)), ['1', 'true', 'on', 'yes'], true);
    }

    private static function fail(string $message): array
    {
        return ['status' => 'error', 'message' => $message];
    }
}
