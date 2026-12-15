<?php
namespace SahdevCloud\Lib;

use WHMCS\Database\Capsule;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

/**
 * 6.9.81: which WHMCS cPanel servers Sahdev AI may use through MCP connectors, and how. Per server: on or off (off
 * until turned on), mode (safe: looks only; full: may change things, with 48 h undo in Sahdev Cloud), the staff
 * roles that may use it (none ticked: every admin who may use the AI) and a block template. Kept in two synced
 * settings (mcp_servers_json, mcp_templates_json), so WHMCS > MCP connectors and Portal > MCP connectors show the
 * same thing (contracts/v1/mcp.md in Sahdev Cloud).
 */
class McpServers
{
    /** Never offered on a WHMCS-bound account, whatever the template: run-anything tools, the MCP's own servers, keys, sessions and server-wide WHM. */
    const ALWAYS_BLOCKED = [
        'cpanel_execute', 'cpanel_batch_strict', 'cpanel_add_server', 'cpanel_remove_server', 'cpanel_refresh_catalog',
        'cpanel_tokens_*', 'cpanel_session_*', 'cpanel_two_factor_auth_*', 'cpanel_user_manager_*', 'whm_*',
    ];

    /** The ready-made templates a new install starts with; admins change them or add their own. */
    const READY = [
        ['key' => 'look_only', 'name' => 'Look only', 'looks_only' => true, 'ready' => true, 'allow' => [], 'block' => []],
        ['key' => 'no_deletions', 'name' => 'No deletions', 'looks_only' => false, 'ready' => true, 'allow' => [],
            'block' => ['*delete*', '*_del*', '*remove*', '*unpark*', '*kill*', '*terminate*', '*drop*', '*purge*', '*empty_trash*', '*revoke*', '*resetzone*']],
        ['key' => 'email_dns_only', 'name' => 'Email & DNS only', 'looks_only' => false, 'ready' => true,
            'allow' => ['cpanel_email_*', 'cpanel_dns_*', 'cpanel_zone_edit_*', 'cpanel_domain_info_*', 'cpanel_dcv_*', 'cpanel_mailboxes_*'], 'block' => []],
    ];

    /** Test seam: callable(): list of WHMCS servers [id, name, hostname]; callable(): list of roles [id, name]. */
    public static $serverSource = null;
    public static $roleSource = null;

    /** Every cPanel server in WHMCS with its MCP settings (servers WHMCS no longer has are left out). */
    public static function servers(?array $settings = null): array
    {
        $settings = $settings ?? self::settings();
        $saved = [];
        foreach ((array) (self::json($settings['mcp_servers_json'] ?? null)['servers'] ?? []) as $s) {
            if (is_array($s) && (int) ($s['id'] ?? 0) > 0) {
                $saved[(int) $s['id']] = $s;
            }
        }
        $templates = array_column(self::templates($settings), 'key');
        $out = [];
        foreach (self::whmcsServers() as $w) {
            $s = $saved[(int) $w['id']] ?? [];
            $out[] = [
                'id' => (int) $w['id'], 'name' => (string) $w['name'], 'hostname' => (string) $w['hostname'],
                'enabled' => !empty($s['enabled']), 'mode' => ($s['mode'] ?? '') === 'full' ? 'full' : 'safe',
                'roles' => array_values(array_map('intval', (array) ($s['roles'] ?? []))),
                'template' => in_array((string) ($s['template'] ?? ''), $templates, true) ? (string) $s['template'] : '',
            ];
        }

        return $out;
    }

    /** The block templates: the saved ones, or the ready-made ones on an install that has none yet. */
    public static function templates(?array $settings = null): array
    {
        $settings = $settings ?? self::settings();
        $saved = self::json($settings['mcp_templates_json'] ?? null)['templates'] ?? null;
        if (!is_array($saved)) {
            return self::READY;
        }
        $out = [];
        foreach ($saved as $t) {
            if (is_array($t) && preg_match('/^[a-z0-9_]{1,40}$/', (string) ($t['key'] ?? ''))) {
                $out[] = ['key' => (string) $t['key'], 'name' => self::clip(self::plain((string) ($t['name'] ?? $t['key'])), 60), 'looks_only' => !empty($t['looks_only']),
                    'ready' => !empty($t['ready']), 'allow' => self::patterns($t['allow'] ?? []), 'block' => self::patterns($t['block'] ?? [])];
            }
        }

        return $out;
    }

    /** WHMCS admin roles, for the "staff roles" choice. */
    public static function roles(): array
    {
        if (self::$roleSource) {
            return call_user_func(self::$roleSource);
        }
        try {
            return array_map(function ($r) { return ['id' => (int) $r->id, 'name' => (string) $r->name]; },
                Capsule::table('tbladminroles')->orderBy('id')->get(['id', 'name'])->all());
        } catch (\Throwable $e) {
            return [];
        }
    }

    /** The server's settings if this admin may let the AI use it now, else null. */
    public static function usableBy(int $serverId, int $adminId): ?array
    {
        foreach (self::servers() as $s) {
            if ($s['id'] === $serverId && $s['enabled']) {
                return !$s['roles'] || in_array(self::roleOf($adminId), $s['roles'], true) ? $s : null;
            }
        }

        return null;
    }

    /**
     * What Cloud enforces on an account of this server: its mode (a "looks only" template forces safe), the tools
     * its template allows and the ones it blocks, always with ALWAYS_BLOCKED.
     *
     * @return array{mode: string, allowed: array, blocked: array}
     */
    public static function rules(array $server): array
    {
        $t = null;
        foreach (self::templates() as $x) {
            if ($x['key'] === $server['template']) {
                $t = $x;
            }
        }

        return [
            'mode' => $t && $t['looks_only'] ? 'safe' : $server['mode'],
            'allowed' => $t ? $t['allow'] : [],
            'blocked' => array_values(array_unique(array_merge(self::ALWAYS_BLOCKED, $t ? $t['block'] : []))),
        ];
    }

    /**
     * Saves the settings from WHMCS > MCP connectors. Server and role names are written from WHMCS, so the portal
     * shows the same list. Returns the settings columns to store.
     */
    public static function store(array $servers, array $templates): array
    {
        $byId = [];
        foreach ($servers as $s) {
            $byId[(int) ($s['id'] ?? 0)] = $s;
        }
        $clean = [];
        foreach ($templates as $t) {
            $key = (string) ($t['key'] ?? '');
            if (preg_match('/^[a-z0-9_]{1,40}$/', $key) && trim((string) ($t['name'] ?? '')) !== '') {
                $clean[$key] = ['key' => $key, 'name' => self::clip(trim((string) $t['name']), 60), 'looks_only' => !empty($t['looks_only']),
                    'ready' => !empty($t['ready']), 'allow' => self::patterns($t['allow'] ?? []), 'block' => self::patterns($t['block'] ?? [])];
            }
        }
        $roleIds = array_column(self::roles(), 'id');
        $list = [];
        foreach (self::whmcsServers() as $w) {
            $s = $byId[(int) $w['id']] ?? [];
            $list[] = ['id' => (int) $w['id'], 'name' => (string) $w['name'], 'hostname' => (string) $w['hostname'],
                'enabled' => !empty($s['enabled']), 'mode' => ($s['mode'] ?? '') === 'full' ? 'full' : 'safe',
                'roles' => array_values(array_intersect(array_map('intval', (array) ($s['roles'] ?? [])), $roleIds)),
                'template' => isset($clean[(string) ($s['template'] ?? '')]) ? (string) $s['template'] : ''];
        }

        return [
            'mcp_servers_json' => json_encode(['servers' => $list, 'roles' => self::roles()], JSON_UNESCAPED_SLASHES),
            'mcp_templates_json' => json_encode(['templates' => array_values($clean)], JSON_UNESCAPED_SLASHES),
        ];
    }

    /** Tool-name patterns as admins type them: one per line or comma-separated; letters, digits, _ - * ? only. */
    public static function patterns($v): array
    {
        $list = is_array($v) ? $v : (preg_split('/[\s,]+/', (string) $v) ?: []);
        $out = [];
        foreach ($list as $p) {
            $p = trim((string) $p);
            if ($p !== '' && preg_match('/^[A-Za-z0-9_*?\-]{1,120}$/', $p)) {
                $out[] = $p;
            }
        }

        return array_values(array_unique($out));
    }

    private static function whmcsServers(): array
    {
        if (self::$serverSource) {
            return call_user_func(self::$serverSource);
        }
        try {
            return array_map(function ($s) {
                return ['id' => (int) $s->id, 'name' => (string) $s->name, 'hostname' => (string) (($s->hostname ?? '') ?: ($s->ipaddress ?? ''))];
            }, Capsule::table('tblservers')->where('type', 'cpanel')->where('disabled', 0)->orderBy('name')->limit(500)->get(['id', 'name', 'hostname', 'ipaddress'])->all());
        } catch (\Throwable $e) {
            return [];
        }
    }

    private static function roleOf(int $adminId): int
    {
        try {
            return (int) Capsule::table('tbladmins')->where('id', $adminId)->value('roleid');
        } catch (\Throwable $e) {
            return 0;
        }
    }

    private static function settings(): array
    {
        try {
            return (array) (Capsule::table('tblsahdevcli_settings')->first() ?: []);
        } catch (\Throwable $e) {
            return [];
        }
    }

    private static function json($v): array
    {
        $d = is_array($v) ? $v : json_decode((string) $v, true);

        return is_array($d) ? $d : [];
    }

    /**
     * 6.9.97: a name as typed. WHMCS hands POST values HTML-escaped, so every save escaped a template name once more
     * ("Email &amp;amp;amp; DNS only"); undo all of it before storing or showing.
     */
    public static function plain(string $s): string
    {
        for ($i = 0; $i < 6; $i++) {
            $d = html_entity_decode($s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if ($d === $s) {
                break;
            }
            $s = $d;
        }

        return $s;
    }

    private static function clip(string $s, int $n): string
    {
        return function_exists('mb_substr') ? mb_substr($s, 0, $n) : substr($s, 0, $n);
    }
}
