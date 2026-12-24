<?php
namespace SahdevCloud\Lib;

use WHMCS\Database\Capsule;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

/**
 * MCP connectors as Sahdev AI tools in Ops Copilot and the fix chat: mcp_find_tools searches the tools of a hosting
 * account or login, mcp_call runs one. Every call goes through Sahdev Cloud (contracts/v1/mcp.md), which holds the
 * MCP keys, enforces safe mode and the block templates, keeps 48 hours of changes with undo, and stops calls when
 * the add-on ends.
 *
 * 6.9.81: the AI reaches only the hosting accounts of what staff are looking at (the ticket, client or service on
 * the page; the fix chat's site), on WHMCS servers turned on in WHMCS > MCP connectors and allowed for the admin's
 * role. Each is bound with its own short-lived cPanel key (McpBinding). Logins typed in the portal stay usable too.
 * A cPanel MCP has hundreds of tools: the model is never sent them all, it searches for what it needs.
 *
 * Switches (synced with Sahdev Cloud): mcp_tools_enabled (off by default), mcp_tools_copilot, mcp_tools_fix_chat,
 * and mcp_tools_changes (off by default: the AI may only look, even where the server is in full mode).
 */
class McpTools
{
    const FIND = 'mcp_find_tools';
    const CALL = 'mcp_call';

    // 6.9.94: client_ai is the customer AI assistant in the client area (ClientAi): its $ctx has 'client' (the client id),
    // reaches only that client's own accounts on servers allowed for it, never portal logins, and changes only as steps.
    const SURFACES = ['copilot' => 'mcp_tools_copilot', 'fix_chat' => 'mcp_tools_fix_chat', 'client_ai' => 'mcp_tools_client_ai',
        'autopilot' => 'autopilot_agent']; // 6.10.23: Autopilot's own switch, look only (TicketAgent)

    /** Seconds a tool list is kept here before asking Cloud again. */
    const CATALOG_TTL = 300;

    /** Tools one search returns, characters of one tool answer sent to the model, and accounts of one client offered. */
    const FOUND = 8;
    /** Characters of full matches in one search answer, and further matches by name: the answer is cut at 6000 in every chat. */
    const FOUND_CHARS = 3800;
    const MORE = 16;
    const OUT_CHARS = 6000;
    /** A list in an answer, as the AI gets it inside JSON: the callers cut the whole at 6000. */
    const LIST_CHARS = 5400;
    const ACCOUNTS = 10;

    /** Test seams: callable(int $connectionId): array Cloud's mcp/tools JSON; callable(array $fields): array ['code', 'json']; callable(int $serviceId, int $adminId, bool $renew): int. */
    public static $catalogSource = null;
    public static $callSink = null;
    public static $binder = null;

    /** @var array this request's tool lists, by connection id (0: the portal logins) */
    private static $catalogs = [];

    /** Whether this surface offers the MCP tools: the master switch and the surface's own switch. */
    public static function on(string $surface): bool
    {
        $column = self::SURFACES[$surface] ?? null;
        $s = self::settings();

        return $column !== null && !empty($s['mcp_tools_enabled']) && (!array_key_exists($column, $s) || !empty($s[$column]));
    }

    /**
     * Whether the AI may run tools that change things (on logins in full mode). $ctx['may_change'] false (the admin
     * lacks a permission the surface needs for changes) keeps this surface to looking only.
     */
    public static function changesAllowed(array $ctx = []): bool
    {
        return !empty(self::settings()['mcp_tools_changes']) && ($ctx['may_change'] ?? true);
    }

    public static function handles(string $name): bool
    {
        return $name === self::FIND || $name === self::CALL;
    }

    /**
     * The hosting accounts the page is about, for Copilot: the service, else the ticket's service, else the client's
     * (or the ticket's client's) active accounts. Only these can be reached.
     *
     * @return int[] service ids
     */
    public static function pageServices(array $page): array
    {
        try {
            if ((int) ($page['service_id'] ?? 0) > 0) {
                return [(int) $page['service_id']];
            }
            $clientId = (int) ($page['client_id'] ?? 0);
            if ((int) ($page['ticket_id'] ?? 0) > 0) {
                $t = Capsule::table('tbltickets')->where('id', (int) $page['ticket_id'])->first(['userid', 'service']);
                if ($t && preg_match('/^S(\d+)$/', (string) ($t->service ?? ''), $m)) {
                    return [(int) $m[1]];
                }
                $clientId = $clientId ?: (int) ($t->userid ?? 0);
            }
            if ($clientId > 0) {
                return array_map('intval', Capsule::table('tblhosting')->where('userid', $clientId)->where('domainstatus', 'Active')
                    ->orderBy('id')->limit(self::ACCOUNTS)->pluck('id')->all());
            }
        } catch (\Throwable $e) {
            // no context: only the portal logins
        }

        return [];
    }

    /**
     * The two tools in OpenAI function format, or none when the surface is off or nothing is reachable. Never throws:
     * a Cloud or MCP problem must not stop Copilot or the fix chat.
     *
     * @param array $ctx ['admin_id' => int, 'services' => int[], 'propose' => bool (6.9.82: a change becomes a step staff apply)]
     */
    public static function definitions(string $surface, array $ctx = []): array
    {
        if (!self::on($surface)) {
            return [];
        }
        $lines = [];
        // 6.10.63: words the client may read name the client's own page; Sahdev Cloud is the staff's place.
        $undo = !empty($ctx['client']) ? 'the customer can undo a change for 48 hours on the page "Changes to your hosting" in their client area'
            : 'every change can be undone in Sahdev Cloud for 48 hours';
        foreach (self::accounts($ctx) as $a) {
            $lines[] = '- service_id ' . $a['service_id'] . ': ' . self::clip($a['domain'], 80) . ' (cPanel user ' . $a['cp_user'] . ', server ' . self::clip($a['server'], 40) . ', '
                . (self::changesAllowed($ctx) && $a['mode'] === 'full' ? 'may change things; ' . $undo : 'look only') . ')';
        }
        try {
            foreach (!empty($ctx['client']) ? [] : self::portalLogins() as $c) {
                $lines[] = '- connection_id ' . (int) $c['connection_id'] . ': ' . self::clip((string) ($c['name'] ?? ''), 80)
                    . ' (' . self::clip((string) ($c['server'] ?? ''), 40) . ', ' . (self::writable($c, $ctx) ?'may change things; every change can be undone in Sahdev Cloud for 48 hours' : 'look only') . ')';
            }
        } catch (\Throwable $e) {
            // Cloud down: the WHMCS accounts are still listed; calling them will say what is wrong
        }
        if (!$lines) {
            return [];
        }
        $looks = self::changesAllowed($ctx) ? '' : ' Only tools that look are available: Sahdev settings or your role do not allow changes.';
        if (!empty($ctx['client'])) {
            $looks = self::changesAllowed($ctx) ? '' : ' Only tools that look are available here.';
        }
        $target = [
            'service_id' => ['type' => 'integer', 'description' => 'A hosting account listed above.'],
            'connection_id' => ['type' => 'integer', 'description' => 'A connected login listed above (instead of service_id).'],
        ];

        return [
            ['type' => 'function', 'function' => [
                'name' => self::FIND,
                'description' => "Searches the tools of a customer's hosting account" . (!empty($ctx['client']) ? '' : " (through Sahdev Cloud's MCP connectors)") . " and returns the best matches with their inputs. Search first, then call one with " . self::CALL . ". You may only use these:\n" . implode("\n", $lines) . $looks,
                'parameters' => ['type' => 'object', 'properties' => [
                    'query' => ['type' => 'string', 'description' => 'What you want to do or look at, in a few words, e.g. "list email accounts" or "php version". Use the technical word when there is one: "chmod", "inodes", "cron".'],
                ] + $target, 'required' => ['query']],
            ]],
            ['type' => 'function', 'function' => [
                'name' => self::CALL,
                'description' => !empty($ctx['client'])
                    ? 'Runs one tool found with ' . self::FIND . ' on the same account. A tool that looks runs at once. A tool that changes something does NOT run: it becomes a step under your answer that the customer approves with their PIN; give it a short summary.'
                    : (!empty($ctx['propose'])
                    ? 'Runs one tool found with ' . self::FIND . ' on the same account. A tool that looks runs at once. A tool that changes something does NOT run: it becomes a step under your answer that staff apply with a button; give it a short summary.'
                    : 'Runs one tool found with ' . self::FIND . ' on the same account or login. A tool that changes something runs once and is never repeated by itself: if the answer is "no answer", tell staff to check the panel before trying again.'),
                'parameters' => ['type' => 'object', 'properties' => $target + [
                    'tool' => ['type' => 'string', 'description' => 'The exact tool name from ' . self::FIND . '.'],
                    'arguments' => ['type' => 'object', 'description' => 'The tool inputs, as its input schema says.'],
                    'edit' => ['type' => 'object', 'description' => 'To change part of a text file: use it with the tool that saves a file, and leave its content out. Sahdev replaces the text in the real file, so what you see masked or cut stays as it is.',
                        'properties' => ['find' => ['type' => 'string', 'description' => 'The exact text to replace. It must be in the file once.'], 'replace' => ['type' => 'string', 'description' => 'The new text. Empty removes it.']], 'required' => ['find', 'replace']],
                    'summary' => ['type' => 'string', 'description' => 'For a change: one short line staff read on its card, e.g. "Switch shop.example.com to PHP 8.2".'],
                ], 'required' => ['tool']],
            ]],
        ];
    }

    /**
     * Runs mcp_find_tools or mcp_call. Returns ['success' => bool, ...] for the model; on failure, 'error' says why in
     * words staff can read.
     */
    public static function run(string $surface, string $name, array $args, string $by, array $ctx = []): array
    {
        if (!self::on($surface)) {
            return ['success' => false, 'error' => 'MCP tools are turned off in Sahdev settings.'];
        }
        try {
            $target = self::target($args, $ctx);
            if (isset($target['error'])) {
                return ['success' => false, 'error' => $target['error']];
            }

            return $name === self::FIND ? self::find($args, $target, $ctx) : self::call($args, $by, $target, $ctx);
        } catch (\Throwable $e) {
            return ['success' => false, 'error' => self::clip($e->getMessage(), 300)];
        }
    }

    /** 6.10.2: the tool names an account offers (its login bound if needed), or null when it cannot be reached now. */
    public static function toolsOf(int $serviceId, array $ctx): ?array
    {
        try {
            $target = self::target(['service_id' => $serviceId], $ctx);
            if (isset($target['error'])) {
                return null;
            }
            $names = [];
            foreach ((array) $target['login']['tools'] as $t) {
                if (self::allowed($target['login'], $t, ['may_change' => true] + $ctx) || !empty($ctx['propose'])) {
                    $names[] = (string) $t['name'];
                }
            }

            return $names;
        } catch (\Throwable $e) {
            return null;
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

    /**
     * The WHMCS accounts in context that this admin may let the AI use. 6.9.88: the fix chat gives its site's own account
     * ('acct'), which may be a reseller's sub-account on the reseller's service; it is used as it is, never the reseller.
     */
    private static function accounts(array $ctx): array
    {
        $out = [];
        $given = is_array($ctx['acct'] ?? null) ? $ctx['acct'] : null;
        foreach (array_slice(array_unique(array_map('intval', (array) ($ctx['services'] ?? []))), 0, self::ACCOUNTS) as $id) {
            $acct = $given && (int) $given['service_id'] === $id ? $given : ($id > 0 ? McpBinding::account($id) : null);
            $server = $acct ? self::serverFor($acct, $ctx) : null;
            if ($server) {
                $out[$id] = ['service_id' => $id, 'domain' => (string) $acct['domain'], 'cp_user' => (string) $acct['cp_user'], 'reseller' => (string) ($acct['reseller'] ?? ''),
                    'server' => $server['name'], 'mode' => McpServers::rules($server)['mode']];
            }
        }

        return $out;
    }

    /**
     * The login a call is for: a WHMCS account in context (bound now if needed) or a portal login. The only way to a
     * login; an account outside the page's context is refused.
     *
     * @return array{connection_id: int, login: array, service_id?: int}|array{error: string}
     */
    private static function target(array $args, array $ctx): array
    {
        $accounts = self::accounts($ctx);
        $serviceId = (int) ($args['service_id'] ?? 0);
        $connectionId = (int) ($args['connection_id'] ?? 0);
        if (!$serviceId && !$connectionId && count($accounts) === 1) {
            $serviceId = (int) array_key_first($accounts);
        }
        if ($serviceId) {
            if (!isset($accounts[$serviceId])) {
                return ['error' => "Service {$serviceId} is not one of the accounts you may use here. Use one listed by " . self::FIND . '.'];
            }
            $cpUser = (string) $accounts[$serviceId]['cp_user'];
            $id = self::bindNow($serviceId, (int) ($ctx['admin_id'] ?? 0), false, $cpUser, $ctx);
            $login = self::loginOf($id);

            return $login ? ['connection_id' => $id, 'login' => $login, 'service_id' => $serviceId, 'cp_user' => $cpUser, 'domain' => (string) $accounts[$serviceId]['domain']] : ['error' => 'Sahdev Cloud did not list the bound account. Try again in a moment.'];
        }
        foreach (!empty($ctx['client']) ? [] : self::portalLogins() as $c) {
            if ((int) $c['connection_id'] === $connectionId) {
                return ['connection_id' => $connectionId, 'login' => $c];
            }
        }

        return ['error' => $connectionId ? "No connected login {$connectionId}." : 'Say which account (service_id) or login (connection_id).'];
    }

    /** The words of a text as array keys, small letters, plural endings off ("files" finds "file"). */
    private static function words(string $text): array
    {
        $out = [];
        foreach (preg_split('/[^a-z0-9]+/', strtolower($text)) ?: [] as $w) {
            if (strlen($w) > 1) {
                $out[strlen($w) > 3 ? (string) preg_replace('/(ies|es|s)$/', '', $w) : $w] = true;
            }
        }

        return $out;
    }

    private static function find(array $args, array $target, array $ctx = []): array
    {
        $query = strtolower(trim((string) ($args['query'] ?? '')));
        $words = array_keys(self::words($query));
        if (!$words) {
            return ['success' => false, 'error' => 'Say in a few words what to look for.'];
        }
        // Whole words, and a word few tools have counts more: in a long search "in", "or" and "directory" hid the file tools (seen live).
        $tools = [];
        $having = array_fill_keys($words, 0);
        foreach ((array) $target['login']['tools'] as $t) {
            if (!self::allowed($target['login'], $t, $ctx)) {
                continue;
            }
            $name = self::words((string) $t['name']);
            $text = $name + self::words((string) ($t['description'] ?? ''));
            foreach ($words as $w) {
                $having[$w] += isset($text[$w]) ? 1 : 0;
            }
            $tools[] = [$t, $name, $text];
        }
        $scored = [];
        foreach ($tools as $row) {
            $score = 0;
            foreach ($words as $w) {
                $score += isset($row[2][$w]) ? (isset($row[1][$w]) ? 4 : 1) * log(1 + count($tools) / $having[$w]) ** 2 : 0;
            }
            if ($score > 0) {
                $scored[] = [$score, $row[0]];
            }
        }
        usort($scored, function ($a, $b) { return $b[0] <=> $a[0] ?: strcmp($a[1]['name'], $b[1]['name']); });
        $out = $more = [];
        $used = 0;
        foreach (array_slice($scored, 0, self::FOUND + self::MORE) as $hit) {
            $text = (string) ($hit[1]['description'] ?? '');
            $tool = ['tool' => (string) $hit[1]['name'], 'changes_things' => !empty($hit[1]['writes']),
                'description' => self::clip($text, 400), 'input_schema' => self::brief($hit[1]['input_schema'] ?? ['type' => 'object'])];
            $size = strlen((string) json_encode($tool, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            if (!$out || (count($out) < self::FOUND && $used + $size <= self::FOUND_CHARS)) {
                $out[] = $tool;
                $used += $size;
            } elseif (count($more) < self::MORE) {
                $more[] = $tool['tool'] . ': ' . self::clip(strtok($text, "\n") ?: '', 60);
            }
        }
        $where = isset($target['service_id']) ? ['service_id' => $target['service_id']] : ['connection_id' => $target['connection_id']];

        return $out ? ['success' => true] + $where + ['tools' => $out] + ($more ? ['more' => $more, 'more_note' => 'Search a name from "more" to get its inputs.'] : []) : ['success' => false, 'error' => 'No tool you may use matches "' . self::clip($query, 80) . '". Try other words.'];
    }

    /** An input schema with short texts and no examples: eight full ones were 12000 characters, and the right tool was cut off. */
    private static function brief(array $schema): array
    {
        foreach ($schema as $k => $v) {
            if ($k === 'example' && !is_array($v)) {
                unset($schema[$k]);
            } elseif (is_array($v)) {
                $schema[$k] = self::brief($v);
            } elseif ($k === 'description' && is_string($v)) {
                $schema[$k] = self::clip($v, 200);
            }
        }

        return $schema;
    }

    private static function call(array $args, string $by, array $target, array $ctx): array
    {
        $prep = self::prepare($args, $by, $target, $ctx);
        if (isset($prep['result'])) {
            return $prep['result'];
        }

        return self::finish(self::post($prep['fields']), $prep, $ctx);
    }

    /**
     * 6.10.2: several tool calls of one AI round at once. Searches and checks run here as before; the calls that go to
     * Sahdev Cloud are sent together, so three reads take about as long as one. Results come back in the same order.
     *
     * @param array $calls [[name, args], ...]
     */
    public static function runMany(string $surface, array $calls, string $by, array $ctx = []): array
    {
        $out = [];
        $preps = [];
        foreach (array_values($calls) as $i => $c) {
            [$name, $args] = [(string) $c[0], (array) $c[1]];
            if ($name !== self::CALL || !self::on($surface)) {
                $out[$i] = self::run($surface, $name, $args, $by, $ctx);
                continue;
            }
            try {
                $target = self::target($args, $ctx);
                if (isset($target['error'])) {
                    $out[$i] = ['success' => false, 'error' => $target['error']];
                    continue;
                }
                $prep = self::prepare($args, $by, $target, $ctx);
                if (isset($prep['result'])) {
                    $out[$i] = $prep['result'];
                } else {
                    $preps[$i] = $prep;
                }
            } catch (\Throwable $e) {
                $out[$i] = ['success' => false, 'error' => self::clip($e->getMessage(), 300)];
            }
        }
        if ($preps) {
            $fields = array_map(function ($p) { return $p['fields']; }, $preps);
            if (count($fields) > 1 && !self::$callSink) {
                try {
                    $resps = array_combine(array_keys($fields), self::cloud()->mcpCallMany(array_values($fields)));
                } catch (\Throwable $e) {
                    $resps = array_map(function ($f) { return self::post($f); }, $fields);
                }
            } else {
                $resps = array_map(function ($f) { return self::post($f); }, $fields);
            }
            foreach ($preps as $i => $p) {
                try {
                    $out[$i] = self::finish((array) $resps[$i], $p, $ctx);
                } catch (\Throwable $e) {
                    $out[$i] = ['success' => false, 'error' => self::clip($e->getMessage(), 300)];
                }
            }
        }
        ksort($out);

        return array_values($out);
    }

    /** Checks one call: ['result' => ...] when it ends here (refused, or a proposal), else ['fields' => what to send, ...]. */
    private static function prepare(array $args, string $by, array $target, array $ctx): array
    {
        $tool = (string) ($args['tool'] ?? '');
        $arguments = $args['arguments'] ?? [];
        if (!is_array($arguments)) {
            return ['result' => ['success' => false, 'error' => 'arguments must be a JSON object.']];
        }
        $found = null;
        foreach ((array) $target['login']['tools'] as $t) {
            if ((string) $t['name'] === $tool) {
                $found = $t;
            }
        }
        if ($found === null) {
            return ['result' => ['success' => false, 'error' => "{$tool} is not a tool you may use on this account. Search with " . self::FIND . '.']];
        }
        if (!self::allowed($target['login'], $found, $ctx)) {
            return ['result' => ['success' => false, 'error' => !empty($ctx['client'])
                ? "{$tool} may not be used here: the assistant may only look, or this tool is not allowed. The customer can do it in their control panel."
                : "{$tool} changes things, and Sahdev settings or your role allow the AI only to look here. A person can do it in the panel."]];
        }
        $edit = $args['edit'] ?? $arguments['edit'] ?? null; // the AI also puts it beside the file name
        unset($arguments['edit']);
        if ($edit === null && preg_match('/save_file_content$/', $tool) && !is_string($arguments['content'] ?? null)) {
            return ['result' => ['success' => false, 'error' => 'Not run: without "content" or "edit" this would empty the file.']];
        }
        if ($edit !== null) {
            // Checked for a proposal too, so the AI hears at once that the text is not there. It runs on the file as it is then.
            $file = self::edited($tool, $arguments, (array) $edit, $by, $target, $ctx);
            if (isset($file['error'])) {
                return ['result' => ['success' => false, 'error' => $file['error']]];
            }
            $arguments['content'] = $file['content'];
        }
        // 6.10.60: before a change is offered for approval, and before a look costs a request.
        $checked = self::inputs($tool, (array) ($found['input_schema'] ?? []), $arguments, !empty($found['writes']), (string) ($target['domain'] ?? ''));
        if (isset($checked['error'])) {
            return ['result' => ['success' => false] + $checked];
        }
        $arguments = $checked['arguments'];
        if (!empty($found['writes']) && !empty($ctx['propose'])) {
            // 6.9.82: the fix chat: a change waits for staff (FixChat shows it as a step with Apply; McpChanges runs it).
            $summary = trim((string) ($args['summary'] ?? ''));

            return ['result' => ['success' => true, 'proposed' => true, 'note' => !empty($ctx['client'])
                ? 'Not run yet: shown under your answer as a step the customer approves with their PIN. Say what it will do; never say it is done.'
                : 'Not run yet: shown under your answer as a step staff apply. Say what it will do; never say it is done.',
                'proposal' => ['service_id' => (int) ($target['service_id'] ?? 0), 'cp_user' => (string) ($target['cp_user'] ?? ''), 'connection_id' => isset($target['service_id']) ? 0 : (int) $target['connection_id'],
                    'tool' => $tool, 'arguments' => $edit === null ? $arguments : array_diff_key($arguments, ['content' => 1]),
                    'summary' => self::clip($summary !== '' ? $summary : $tool, 160)] + ($edit === null ? [] : ['edit' => $edit])]];
        }

        if (!empty($found['writes']) && isset($target['service_id'])) {
            // 6.10.57: the change was approved, so the account's read-only key is replaced by a full one.
            $target['connection_id'] = self::bindNow((int) $target['service_id'], (int) ($ctx['admin_id'] ?? 0), false, (string) ($target['cp_user'] ?? ''), $ctx, true);
        }

        return ['fields' => ['connection_id' => $target['connection_id'], 'tool' => $tool, 'arguments' => (object) $arguments, 'by' => $by],
            'found' => $found, 'target' => $target, 'note' => $checked['note']];
    }

    /**
     * Holds the AI's inputs against the tool's own schema. true/false and "1" become the listed value they mean. A look
     * goes on without an input the tool does not have, and gets the account's own domain when that is what is missing.
     * A change is never adjusted that way: the AI hears what is wrong and gets the schema.
     *
     * @return array{arguments: array, note: string}|array{error: string, input_schema: array}
     */
    private static function inputs(string $tool, array $schema, array $arguments, bool $writes, string $domain): array
    {
        $fields = (array) ($schema['properties'] ?? []);
        if (!$fields) {
            return ['arguments' => $arguments, 'note' => ''];
        }
        $wrong = $notes = [];
        foreach ($arguments as $k => $v) {
            if (!isset($fields[$k])) {
                if (($schema['additionalProperties'] ?? true) !== false) {
                    continue;
                }
                if ($writes) {
                    $wrong[] = "it has no input \"{$k}\"";
                } else {
                    unset($arguments[$k]);
                    $notes[] = "Ran without \"{$k}\": the tool has no such input.";
                }
                continue;
            }
            $enum = (array) (((array) $fields[$k])['enum'] ?? []);
            if (!$enum || in_array($v, $enum, true) || !is_scalar($v)) {
                continue;
            }
            $plain = is_bool($v) || in_array(strtolower((string) $v), ['true', 'false'], true) ? (string) (int) filter_var($v, FILTER_VALIDATE_BOOLEAN) : (string) $v;
            $same = array_values(array_filter($enum, function ($e) use ($plain) { return is_scalar($e) && !is_bool($e) && (string) $e === $plain; }));
            if ($same) {
                $arguments[$k] = $same[0];
            } else {
                $wrong[] = "\"{$k}\" must be one of " . json_encode($enum, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            }
        }
        foreach ((array) ($schema['required'] ?? []) as $k) {
            if (array_key_exists($k, $arguments)) {
                continue;
            }
            if ($k === 'domain' && !$writes && $domain !== '') {
                $arguments[$k] = $domain;
                $notes[] = "No domain was given, so this is for {$domain}.";
            } else {
                $wrong[] = "\"{$k}\" is missing";
            }
        }

        return $wrong
            ? ['error' => self::clip("Not run: {$tool} was called wrongly: " . implode('; ', $wrong) . '. Call it again with the inputs in input_schema.', 600), 'input_schema' => self::brief($schema)]
            : ['arguments' => $arguments, 'note' => implode(' ', $notes)];
    }

    /** The whole text of a file with one piece of it replaced. @return array{content: string}|array{error: string} */
    private static function edited(string $tool, array $arguments, array $edit, string $by, array &$target, array $ctx): array
    {
        $reader = preg_replace('/save_file_content$/', 'get_file_content', $tool);
        [$find, $replace] = [$edit['find'] ?? null, $edit['replace'] ?? null];
        if ($reader === $tool || !in_array($reader, array_column((array) $target['login']['tools'], 'name'), true)) {
            return ['error' => '"edit" works only with the tool that saves the text of a file.'];
        }
        if (!is_string($find) || !is_string($replace) || $find === '' || $find === $replace) {
            return ['error' => '"edit" needs "find", the exact text to replace, and "replace", the new text.'];
        }
        $fields = ['connection_id' => $target['connection_id'], 'tool' => $reader, 'by' => $by,
            'arguments' => (object) (array_intersect_key($arguments, ['dir' => 1, 'file' => 1]) + ['to_charset' => 'utf-8', 'update_html_document_encoding' => 0])];
        $json = (array) (self::post($fields)['json'] ?? []);
        if (($json['code'] ?? '') === 'expired' && isset($target['service_id'])) {
            $fields['connection_id'] = $target['connection_id'] = self::bindNow((int) $target['service_id'], (int) ($ctx['admin_id'] ?? 0), true, (string) ($target['cp_user'] ?? ''), $ctx);
            $json = (array) (self::post($fields)['json'] ?? []);
        }
        $file = json_decode(self::plain((array) ($json['action']['result'] ?? [])), true)['data']['data'] ?? null;
        if (($json['action']['outcome'] ?? '') !== 'done' || !is_string($file['content'] ?? null)) {
            return ['error' => 'The file could not be read, so it was not changed.'];
        }
        if (!in_array(strtolower((string) ($file['from_charset'] ?? 'utf-8')), ['', 'utf-8', 'us-ascii', 'ascii'], true)) {
            return ['error' => 'The file is not UTF-8 text, so it was not changed.'];
        }
        $content = $file['content'];
        if (strpos($content, "\r\n") !== false) {
            $find = preg_replace('/\r?\n/', "\r\n", $find);
            $replace = preg_replace('/\r?\n/', "\r\n", $replace);
        }
        $n = substr_count($content, $find);
        if ($n !== 1) {
            return ['error' => $n ? 'The text to replace is in the file ' . $n . ' times. Take more of the text around it.'
                : 'The text to replace is not in the file. Copy it exactly from the file, and leave out masked parts such as [REDACTED_EMAIL].'];
        }

        return ['content' => str_replace($find, $replace, $content)];
    }

    /** Cloud's answer to one call as the result the model reads (a key that just ran out is renewed and the call sent once more). */
    private static function finish(array $resp, array $prep, array $ctx): array
    {
        [$fields, $found, $target] = [$prep['fields'], $prep['found'], $prep['target']];
        $json = (array) ($resp['json'] ?? []);
        if (($json['code'] ?? '') === 'expired' && isset($target['service_id'])) {
            // Refused before anything ran: a new key, then the same call once.
            $fields['connection_id'] = self::bindNow((int) $target['service_id'], (int) ($ctx['admin_id'] ?? 0), true, (string) ($target['cp_user'] ?? ''), $ctx, !empty($found['writes']));
            $resp = self::post($fields);
            $json = (array) ($resp['json'] ?? []);
        }
        if (($resp['code'] ?? 0) !== 200 || ($json['status'] ?? '') !== 'success') {
            if (in_array((string) ($json['code'] ?? ''), ['safe_mode', 'feature_not_in_plan', 'not_found', 'unknown_tool'], true)) {
                self::forget(); // the login, its mode or its template changed in Cloud
            }

            return ['success' => false, 'error' => self::clip((string) ($json['message'] ?? 'Sahdev Cloud did not run the tool (HTTP ' . (int) ($resp['code'] ?? 0) . ').'), 300)];
        }
        $a = (array) ($json['action'] ?? []);
        $outcome = (string) ($a['outcome'] ?? '');
        $out = ['success' => $outcome === 'done', 'outcome' => $outcome, 'result' => self::text((array) ($a['result'] ?? [])),
            'action_id' => (int) ($a['id'] ?? 0), 'reversible' => !empty($a['reversible']), 'writes' => !empty($found['writes']), 'connection_id' => (int) $fields['connection_id']]
            + (!empty($prep['note']) ? ['note' => $prep['note']] : []);
        if ($outcome === 'unknown') {
            $out['error'] = !empty($ctx['client'])
                ? 'No answer from the server: the change may or may not have happened. Do not try again; tell the customer to check, or to open a ticket.'
                : 'No answer from the panel: the change may or may not have happened. Do not try again; tell staff to check the panel.';
        } elseif ($outcome !== 'done') {
            $out['error'] = self::clip((string) ($a['error'] ?? 'The tool reported an error.'), 300);
        } elseif (!empty($found['writes'])) {
            $out['undo'] = !empty($a['reversible'])
                ? (!empty($ctx['client']) ? 'The customer can undo this for 48 hours on the page "Changes to your hosting" in their client area.'
                    : 'Staff can undo this for 48 hours in Sahdev Cloud > MCP connectors.')
                : 'This change cannot be undone from Sahdev.';
        }

        return $out;
    }

    /** A tool the AI may use now: looking always; changing only with the switch on and the login in full mode. */
    private static function allowed(array $login, array $tool, array $ctx = []): bool
    {
        // 6.9.94: tools the hosting company keeps from its customers' assistant (ClientAi setting client_ai_blocked).
        foreach ((array) ($ctx['blocked'] ?? []) as $pattern) {
            if (fnmatch(strtolower((string) $pattern), strtolower((string) ($tool['name'] ?? '')))) {
                return false;
            }
        }

        return empty($tool['writes']) || self::writable($login, $ctx);
    }

    /**
     * The MCP server settings an account may be reached with: for staff, its server on for this admin's role; for a
     * customer's assistant (6.9.94), the account must be that client's own and its server allowed for the assistant.
     */
    private static function serverFor(array $acct, array $ctx): ?array
    {
        if (empty($ctx['client'])) {
            return McpServers::usableBy((int) $acct['server_id'], (int) ($ctx['admin_id'] ?? 0));
        }
        try {
            $owner = (int) Capsule::table('tblhosting')->where('id', (int) $acct['service_id'])->where('domainstatus', 'Active')->value('userid');
        } catch (\Throwable $e) {
            return null;
        }

        return $owner === (int) $ctx['client'] ? ClientAi::mcpServer((int) $acct['server_id']) : null;
    }

    private static function writable(array $login, array $ctx = []): bool
    {
        return self::changesAllowed($ctx) && ($login['mode'] ?? '') === 'full';
    }

    private static function bindNow(int $serviceId, int $adminId, bool $renew, string $cpUser = '', array $ctx = [], bool $full = false): int
    {
        $server = null;
        if (!empty($ctx['client'])) {
            $acct = McpBinding::account($serviceId, $cpUser);
            $server = $acct ? self::serverFor($acct, $ctx) : null;
            if (!$server) {
                throw new \RuntimeException('The assistant may not work on this hosting account.');
            }
        }
        $id = self::$binder ? (int) call_user_func(self::$binder, $serviceId, $adminId, $renew, $cpUser, $full) : McpBinding::connection($serviceId, $adminId, $renew, $cpUser, $server, $full);
        if ($renew) {
            self::forget($id);
        }

        return $id;
    }

    /** One bound login with its tools (as its template and mode allow), from Cloud. */
    private static function loginOf(int $connectionId): ?array
    {
        foreach (self::catalog($connectionId) as $c) {
            if ((int) $c['connection_id'] === $connectionId && !empty($c['tools'])) {
                return $c;
            }
        }

        return null;
    }

    /** The logins typed in the portal (WHMCS-bound ones are reached only through their account). */
    private static function portalLogins(): array
    {
        return array_values(array_filter(self::catalog(0), function ($c) { return ($c['source'] ?? 'portal') === 'portal' && !empty($c['tools']); }));
    }

    /** Logins and their tools from Cloud: all of them (0) or one; kept for this request and briefly in the cache table. */
    private static function catalog(int $connectionId): array
    {
        if (isset(self::$catalogs[$connectionId])) {
            return self::$catalogs[$connectionId];
        }
        $key = self::cacheKey($connectionId);
        if (!self::$catalogSource) {
            try {
                $row = Capsule::table('tblsahdevcli_tool_cache')->where('cache_key', $key)->where('expires_at', '>', date('Y-m-d H:i:s'))->first(['response_data']);
                $cached = $row ? json_decode((string) $row->response_data, true) : null;
                if (is_array($cached)) {
                    return self::$catalogs[$connectionId] = $cached;
                }
            } catch (\Throwable $e) {
                // no cache: ask Cloud
            }
        }
        $json = self::$catalogSource ? call_user_func(self::$catalogSource, $connectionId) : self::cloud()->mcpTools($connectionId);
        $logins = [];
        foreach ((array) ($json['connections'] ?? []) as $c) {
            if (!is_array($c) || empty($c['connection_id'])) {
                continue;
            }
            $tools = [];
            foreach ((array) ($c['tools'] ?? []) as $t) {
                if (is_array($t) && is_string($t['name'] ?? null)) {
                    $tools[] = ['name' => $t['name'], 'description' => self::clip((string) ($t['description'] ?? ''), 1600),
                        'input_schema' => is_array($t['input_schema'] ?? null) ? $t['input_schema'] : ['type' => 'object'], 'writes' => !empty($t['writes'])];
                }
            }
            $logins[] = ['connection_id' => (int) $c['connection_id'], 'server' => (string) ($c['server'] ?? ''), 'name' => (string) ($c['name'] ?? ''),
                'mode' => (string) ($c['mode'] ?? 'safe'), 'source' => (string) ($c['source'] ?? 'portal'), 'tools' => $tools];
        }
        if (!self::$catalogSource) {
            try {
                Capsule::table('tblsahdevcli_tool_cache')->where('cache_key', $key)->delete();
                Capsule::table('tblsahdevcli_tool_cache')->insert(['cache_key' => $key, 'tool_name' => 'mcp_catalog', 'response_data' => json_encode($logins),
                    'status' => 'success', 'http_status' => 200, 'expires_at' => date('Y-m-d H:i:s', time() + self::CATALOG_TTL),
                    'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s')]);
            } catch (\Throwable $e) {
                // works without the cache
            }
        }

        return self::$catalogs[$connectionId] = $logins;
    }

    /** Forgets one login's tool list (a new key or template), or every list. */
    private static function forget(?int $connectionId = null): void
    {
        $ids = $connectionId === null ? array_unique(array_merge([0], array_keys(self::$catalogs))) : [$connectionId];
        foreach ($ids as $id) {
            unset(self::$catalogs[$id]);
            try {
                Capsule::table('tblsahdevcli_tool_cache')->where('cache_key', self::cacheKey((int) $id))->delete();
            } catch (\Throwable $e) {
                // expires by itself
            }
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

    private static function cacheKey(int $connectionId): string
    {
        return hash('sha256', 'mcp:catalog:' . $connectionId);
    }

    /** The text of an MCP answer, shortened for the model: JSON without blanks, its lists as tables, whole rows only. */
    private static function text(array $result): string
    {
        $plain = self::plain($result);
        $data = json_decode($plain, true, 64, JSON_BIGINT_AS_STRING);
        if (is_array($data)) {
            $pack = static function (int $rows) use ($data): string {
                return CaseTimeline::redact((string) json_encode(self::table($data, $rows), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            };
            $fits = static function (string $s): bool {
                return strlen((string) json_encode($s)) <= self::LIST_CHARS;
            };
            $plain = $pack(PHP_INT_MAX);
            // Too long: as many rows as fit. When the rows are not what is long, the text is cut below as before.
            if (!$fits($plain) && $fits($pack(0))) {
                [$low, $high] = [0, self::LIST_CHARS];
                while ($high - $low > 1) {
                    $mid = intdiv($low + $high, 2);
                    $fits($pack($mid)) ? $low = $mid : $high = $mid;
                }
                $plain = $pack($low);
            }
        }

        return self::clip(CaseTimeline::redact($plain), self::OUT_CHARS);
    }

    /** Every list of records in $v as one table: names once, values that are the same in every row once, at most $max rows. */
    private static function table(array $v, int $max): array
    {
        foreach ($v as $k => $item) {
            if (is_array($item)) {
                $v[$k] = self::table($item, $max);
            } elseif (is_string($k) && CaseTimeline::redact('"' . $k . '":"x"') !== '"' . $k . '":"x"') {
                $v[$k] = '[redacted]'; // in a table the name no longer stands next to its value
            }
        }
        $total = count($v);
        if ($total < 2 || array_keys($v) !== range(0, $total - 1)) {
            return $v;
        }
        $columns = [];
        foreach ($v as $row) {
            if (!is_array($row) || !$row || isset($row[0])) {
                return $v;
            }
            $columns += $row;
        }
        $same = array_filter($columns, static function ($value, $name) use ($v): bool {
            foreach ($v as $row) {
                if (!array_key_exists($name, $row) || $row[$name] !== $value) {
                    return false;
                }
            }

            return true;
        }, ARRAY_FILTER_USE_BOTH);
        $names = array_keys(array_diff_key($columns, $same));
        $rows = array_map(static function (array $row) use ($names): array {
            return array_map(static function ($name) use ($row) {
                return $row[$name] ?? null;
            }, $names);
        }, array_slice($v, 0, $max));

        return ($total > $max ? ['rows_left_out' => ($total - $max) . ' of ' . $total . ': too long to show all. Say that the list is not complete.'] : [])
            + ($same ? ['same_in_every_row' => $same] : []) + ['columns' => $names, 'rows' => $rows];
    }

    /** The text of an MCP answer as it came. */
    private static function plain(array $result): string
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

        return implode("\n", $parts);
    }

    private static function clip(string $s, int $n): string
    {
        return function_exists('mb_strimwidth') ? mb_strimwidth($s, 0, $n, '…') : substr($s, 0, $n);
    }
}
