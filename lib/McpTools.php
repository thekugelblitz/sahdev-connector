<?php
namespace SahdevCloud\Lib;

use WHMCS\Database\Capsule;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

/**
 * 6.9.80: MCP connectors for Sahdev AI. The hosting-panel logins a workspace connected in Sahdev Cloud (Portal > MCP
 * connectors) become two tools for Ops Copilot and the fix chat: mcp_find_tools searches the logins' tools, and
 * mcp_call runs one. Every call goes through Sahdev Cloud (contracts/v1/mcp.md), which holds the MCP keys, enforces
 * safe mode, keeps 48 hours of changes with undo, and stops calls when the add-on ends. This install keeps no MCP key
 * and no panel login.
 *
 * A cPanel MCP has hundreds of tools: the model is never sent them all, it searches for what it needs.
 *
 * Switches (Sahdev Cloud > Sahdev settings): mcp_tools_enabled (off by default), mcp_tools_copilot,
 * mcp_tools_fix_chat, and mcp_tools_changes (off by default: the AI may only look, even on a full-mode login).
 */
class McpTools
{
    const FIND = 'mcp_find_tools';
    const CALL = 'mcp_call';

    const SURFACES = ['copilot' => 'mcp_tools_copilot', 'fix_chat' => 'mcp_tools_fix_chat'];

    /** Seconds the logins and their tools are kept here before asking Cloud again. */
    const CATALOG_TTL = 300;

    /** Tools one search returns, and characters of one tool answer sent to the model. */
    const FOUND = 8;
    const OUT_CHARS = 6000;

    /** Test seams: callable(): array Cloud's mcp/tools JSON; callable(array $fields): array ['code' => int, 'json' => array]. */
    public static $catalogSource = null;
    public static $callSink = null;

    /** @var array|null this request's catalog */
    private static $catalog = null;

    /** Whether this surface offers the MCP tools: the master switch and the surface's own switch. */
    public static function on(string $surface): bool
    {
        $column = self::SURFACES[$surface] ?? null;
        $s = self::settings();

        return $column !== null && !empty($s['mcp_tools_enabled']) && (!array_key_exists($column, $s) || !empty($s[$column]));
    }

    /** Whether the AI may run tools that change things (on logins in full mode). */
    public static function changesAllowed(): bool
    {
        return !empty(self::settings()['mcp_tools_changes']);
    }

    public static function handles(string $name): bool
    {
        return $name === self::FIND || $name === self::CALL;
    }

    /**
     * The two tools in OpenAI function format, or none when the surface is off or no login is usable. Never throws:
     * a Cloud or MCP problem must not stop Copilot or the fix chat.
     */
    public static function definitions(string $surface): array
    {
        if (!self::on($surface)) {
            return [];
        }
        try {
            $logins = self::logins();
        } catch (\Throwable $e) {
            return [];
        }
        $usable = array_filter($logins, function ($c) { return !empty($c['tools']); });
        if (!$usable) {
            return [];
        }
        $lines = [];
        foreach ($usable as $c) {
            $lines[] = '- connection_id ' . (int) $c['connection_id'] . ': ' . self::clip((string) ($c['name'] ?? ''), 80)
                . ' (' . self::clip((string) ($c['server'] ?? ''), 40) . ', ' . (self::writable($c) ? 'may change things; every change can be checked and undone in Sahdev Cloud for 48 hours' : 'look only') . ')';
        }
        $looks = self::changesAllowed() ? '' : ' Only tools that look are available: Sahdev settings do not allow changes.';

        return [
            ['type' => 'function', 'function' => [
                'name' => self::FIND,
                'description' => "Searches the tools of the customer's hosting panels connected through Sahdev Cloud (MCP connectors) and returns the best matches with their inputs. Search first, then call one with " . self::CALL . ". Connected logins:\n" . implode("\n", $lines) . $looks,
                'parameters' => ['type' => 'object', 'properties' => [
                    'query' => ['type' => 'string', 'description' => 'What you want to do or look at, in a few words, e.g. "list email accounts" or "php version".'],
                    'connection_id' => ['type' => 'integer', 'description' => 'Only this login. Leave out to search all.'],
                ], 'required' => ['query']],
            ]],
            ['type' => 'function', 'function' => [
                'name' => self::CALL,
                'description' => 'Runs one tool found with ' . self::FIND . ' on one connected login. A tool that changes something runs once and is never repeated by itself: if the answer is "no answer", tell staff to check the panel before trying again.',
                'parameters' => ['type' => 'object', 'properties' => [
                    'connection_id' => ['type' => 'integer'],
                    'tool' => ['type' => 'string', 'description' => 'The exact tool name from ' . self::FIND . '.'],
                    'arguments' => ['type' => 'object', 'description' => 'The tool inputs, as its input schema says.'],
                ], 'required' => ['connection_id', 'tool']],
            ]],
        ];
    }

    /**
     * Runs mcp_find_tools or mcp_call. Returns ['success' => bool, ...] for the model; on failure, 'error' says why in
     * words staff can read.
     */
    public static function run(string $surface, string $name, array $args, string $by): array
    {
        if (!self::on($surface)) {
            return ['success' => false, 'error' => 'MCP tools are turned off in Sahdev settings.'];
        }
        try {
            return $name === self::FIND ? self::find($args) : self::call($args, $by);
        } catch (\Throwable $e) {
            return ['success' => false, 'error' => self::clip($e->getMessage(), 300)];
        }
    }

    /** Who made the call, as the Cloud action list shows it (Cloud takes at most 100 characters). */
    public static function by(string $surface, int $adminId): string
    {
        $who = 'admin #' . $adminId;
        try {
            $a = Capsule::table('tbladmins')->where('id', $adminId)->first(['firstname', 'lastname', 'username']);
            if ($a) {
                $full = trim((string) ($a->firstname ?? '') . ' ' . (string) ($a->lastname ?? ''));
                $who = $full !== '' ? $full : (string) ($a->username ?? $who);
            }
        } catch (\Throwable $e) {
            // the id is enough
        }

        return self::clip(($surface === 'fix_chat' ? 'Fix chat' : 'Ops Copilot') . ' (' . $who . ')', 100);
    }

    private static function find(array $args): array
    {
        $query = strtolower(trim((string) ($args['query'] ?? '')));
        $only = isset($args['connection_id']) ? (int) $args['connection_id'] : 0;
        $words = array_values(array_filter(preg_split('/[^a-z0-9]+/', $query) ?: [], function ($w) { return strlen($w) > 1; }));
        if (!$words) {
            return ['success' => false, 'error' => 'Say in a few words what to look for.'];
        }
        $scored = [];
        foreach (self::logins() as $c) {
            if ($only && (int) $c['connection_id'] !== $only) {
                continue;
            }
            foreach ((array) $c['tools'] as $t) {
                if (!self::allowed($c, $t)) {
                    continue;
                }
                $name = strtolower((string) $t['name']);
                $text = $name . ' ' . strtolower((string) ($t['description'] ?? ''));
                $score = 0;
                foreach ($words as $w) {
                    $score += (strpos($name, $w) !== false ? 3 : 0) + (strpos($text, $w) !== false ? 1 : 0);
                }
                if ($score > 0) {
                    $scored[] = [$score, (int) $c['connection_id'], $t];
                }
            }
        }
        usort($scored, function ($a, $b) { return $b[0] <=> $a[0] ?: strcmp($a[2]['name'], $b[2]['name']); });
        $out = [];
        foreach (array_slice($scored, 0, self::FOUND) as $hit) {
            $out[] = ['connection_id' => $hit[1], 'tool' => (string) $hit[2]['name'], 'changes_things' => !empty($hit[2]['writes']),
                'description' => self::clip((string) ($hit[2]['description'] ?? ''), 400), 'input_schema' => $hit[2]['input_schema'] ?? ['type' => 'object']];
        }

        return $out ? ['success' => true, 'tools' => $out] : ['success' => false, 'error' => 'No connected tool matches "' . self::clip($query, 80) . '". Try other words.'];
    }

    private static function call(array $args, string $by): array
    {
        $id = (int) ($args['connection_id'] ?? 0);
        $tool = (string) ($args['tool'] ?? '');
        $arguments = $args['arguments'] ?? [];
        if (!is_array($arguments)) {
            return ['success' => false, 'error' => 'arguments must be a JSON object.'];
        }
        $login = null;
        foreach (self::logins() as $c) {
            if ((int) $c['connection_id'] === $id) {
                $login = $c;
            }
        }
        if ($login === null) {
            return ['success' => false, 'error' => "No connected login {$id}. Use one listed by " . self::FIND . '.'];
        }
        $found = null;
        foreach ((array) $login['tools'] as $t) {
            if ((string) $t['name'] === $tool) {
                $found = $t;
            }
        }
        if ($found === null) {
            return ['success' => false, 'error' => "Login {$id} has no tool {$tool} it may use. Search with " . self::FIND . '.'];
        }
        if (!self::allowed($login, $found)) {
            return ['success' => false, 'error' => "{$tool} changes things, and Sahdev settings allow the AI only to look. A person can do it in the panel."];
        }
        $resp = self::post(['connection_id' => $id, 'tool' => $tool, 'arguments' => (object) $arguments, 'by' => $by]);
        $json = (array) ($resp['json'] ?? []);
        if (($resp['code'] ?? 0) !== 200 || ($json['status'] ?? '') !== 'success') {
            if (in_array((string) ($json['code'] ?? ''), ['safe_mode', 'feature_not_in_plan', 'not_found', 'unknown_tool'], true)) {
                self::forget(); // the login or its mode changed in Cloud
            }

            return ['success' => false, 'error' => self::clip((string) ($json['message'] ?? 'Sahdev Cloud did not run the tool (HTTP ' . (int) ($resp['code'] ?? 0) . ').'), 300)];
        }
        $a = (array) ($json['action'] ?? []);
        $outcome = (string) ($a['outcome'] ?? '');
        $out = ['success' => $outcome === 'done', 'outcome' => $outcome, 'result' => self::text((array) ($a['result'] ?? []))];
        if ($outcome === 'unknown') {
            $out['error'] = 'No answer from the panel: the change may or may not have happened. Do not try again; tell staff to check the panel.';
        } elseif ($outcome !== 'done') {
            $out['error'] = self::clip((string) ($a['error'] ?? 'The tool reported an error.'), 300);
        } elseif (!empty($found['writes'])) {
            $out['undo'] = !empty($a['reversible'])
                ? 'Staff can undo this for 48 hours in Sahdev Cloud > MCP connectors.'
                : 'This change cannot be undone from Sahdev.';
        }

        return $out;
    }

    /** A tool the AI may use now: looking always; changing only with the switch on (Cloud adds safe mode on top). */
    private static function allowed(array $login, array $tool): bool
    {
        return empty($tool['writes']) || self::writable($login);
    }

    private static function writable(array $login): bool
    {
        return self::changesAllowed() && ($login['mode'] ?? '') === 'full';
    }

    /** The logins and their tools: from this request, the local cache, or Cloud. */
    private static function logins(): array
    {
        if (self::$catalog !== null) {
            return self::$catalog;
        }
        if (!self::$catalogSource) {
            try {
                $row = Capsule::table('tblsahdevcli_tool_cache')->where('cache_key', self::cacheKey())->where('expires_at', '>', date('Y-m-d H:i:s'))->first(['response_data']);
                $cached = $row ? json_decode((string) $row->response_data, true) : null;
                if (is_array($cached)) {
                    return self::$catalog = $cached;
                }
            } catch (\Throwable $e) {
                // no cache: ask Cloud
            }
        }
        $json = self::$catalogSource ? call_user_func(self::$catalogSource) : self::cloud()->mcpTools();
        $logins = [];
        foreach ((array) ($json['connections'] ?? []) as $c) {
            if (!is_array($c) || empty($c['connection_id'])) {
                continue;
            }
            $tools = [];
            foreach ((array) ($c['tools'] ?? []) as $t) {
                if (is_array($t) && is_string($t['name'] ?? null)) {
                    $tools[] = ['name' => $t['name'], 'description' => self::clip((string) ($t['description'] ?? ''), 600),
                        'input_schema' => is_array($t['input_schema'] ?? null) ? $t['input_schema'] : ['type' => 'object'], 'writes' => !empty($t['writes'])];
                }
            }
            $logins[] = ['connection_id' => (int) $c['connection_id'], 'server' => (string) ($c['server'] ?? ''), 'name' => (string) ($c['name'] ?? ''),
                'mode' => (string) ($c['mode'] ?? 'safe'), 'tools' => $tools];
        }
        if (!self::$catalogSource) {
            try {
                $key = self::cacheKey();
                Capsule::table('tblsahdevcli_tool_cache')->where('cache_key', $key)->delete();
                Capsule::table('tblsahdevcli_tool_cache')->insert(['cache_key' => $key, 'tool_name' => 'mcp_catalog', 'response_data' => json_encode($logins),
                    'status' => 'success', 'http_status' => 200, 'expires_at' => date('Y-m-d H:i:s', time() + self::CATALOG_TTL),
                    'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s')]);
            } catch (\Throwable $e) {
                // works without the cache
            }
        }

        return self::$catalog = $logins;
    }

    private static function forget(): void
    {
        self::$catalog = null;
        try {
            Capsule::table('tblsahdevcli_tool_cache')->where('cache_key', self::cacheKey())->delete();
        } catch (\Throwable $e) {
            // expires by itself
        }
    }

    private static function post(array $fields): array
    {
        return self::$callSink ? call_user_func(self::$callSink, $fields) : self::cloud()->mcpCall($fields);
    }

    private static function cloud(): Cloud\CloudProvider
    {
        $cloud = Cloud\CloudProvider::current();
        if (!$cloud) {
            throw new \RuntimeException('Sahdev Cloud is not connected.');
        }

        return $cloud;
    }

    private static function settings(): array
    {
        try {
            return (array) (Capsule::table('tblsahdevcli_settings')->first() ?: []);
        } catch (\Throwable $e) {
            return [];
        }
    }

    private static function cacheKey(): string
    {
        return hash('sha256', 'mcp:catalog');
    }

    /** The text of an MCP answer, shortened for the model. */
    private static function text(array $result): string
    {
        $parts = [];
        foreach ((array) ($result['content'] ?? []) as $item) {
            if (is_array($item) && ($item['type'] ?? '') === 'text') {
                $parts[] = (string) ($item['text'] ?? '');
            }
        }
        if (!$parts && isset($result['structuredContent'])) {
            $parts[] = (string) json_encode($result['structuredContent']);
        }

        return self::clip(CaseTimeline::redact(implode("\n", $parts)), self::OUT_CHARS);
    }

    private static function clip(string $s, int $n): string
    {
        return function_exists('mb_strimwidth') ? mb_strimwidth($s, 0, $n, '…') : substr($s, 0, $n);
    }
}
