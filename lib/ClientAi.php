<?php

namespace SahdevCloud\Lib;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

use WHMCS\Database\Capsule;

/**
 * 6.9.94: the customer AI assistant in the WHMCS client area (index.php?m=sahdevcloud&page=ai). The hosting company
 * (the tenant) decides who may use it, what it may do on the customer's hosting (nothing, look, or changes the
 * customer approves with their PIN), which MCP servers it may reach and how much each customer may use it. Chats
 * live in WHMCS: the customer renames, archives and deletes them (a deleted chat is hidden, staff keep it until the
 * keep time ends), staff read every chat on the admin page (ClientAiAdminPage). The AI loop is ClientAgent.
 */
final class ClientAi
{
    const CHATS = 'tblsahdevcli_client_ai_chats';
    const MESSAGES = 'tblsahdevcli_client_ai_messages';
    const USAGE = 'tblsahdevcli_client_ai_usage';
    const PROJECTS = 'tblsahdevcli_client_ai_projects';

    /** Projects one customer may keep, and the longest project instructions. */
    const MAX_PROJECTS = 50;
    const PROJECT_TEXT = 4000;

    /** 6.10.4 chat memory: past MEMORY_AFTER messages the AI reads the memory file + the newest ones, updated once MEMORY_EVERY are new. */
    const MEMORY_AFTER = 12;
    const MEMORY_KEEP = 6;
    const MEMORY_EVERY = 6;
    const MEMORY_CHARS = 2500;
    const MEMORY_INPUT = 80;

    /** 6.10.4 project notes the assistant saves with "remember". */
    const NOTES = 30;
    const NOTE_CHARS = 200;

    /** A chat answers one message at a time; a stuck turn frees the chat after this. */
    const BUSY_SECONDS = 240;

    const HOSTING = ['off' => 'No access: it only explains', 'look' => 'Look only', 'approve' => 'Changes the customer approves with their PIN'];
    const ACCESS = ['all' => 'Every logged-in client', 'active' => 'Clients with an active service or domain', 'products' => 'Clients with one of these products'];

    /** Setting => default. Kept in tblsahdevcli_settings, so they sync with Sahdev Cloud like every Sahdev setting. */
    const DEFAULTS = [
        'client_ai_enabled' => 0,
        'client_ai_name' => 'AI Assistant',
        'client_ai_tagline' => 'Ask about your websites, hosting, email and domains. I can find errors and help fix them.',
        'client_ai_accent' => '',
        'client_ai_access' => 'active',
        'client_ai_products' => '',
        'client_ai_hosting' => 'look',
        'client_ai_servers' => '',
        'client_ai_blocked' => '',
        'client_ai_day_messages' => 30,
        'client_ai_month_messages' => 300,
        'client_ai_day_changes' => 10,
        'client_ai_max_chars' => 4000,
        'client_ai_keep_days' => 365,
        // 6.10.1: what one customer's answers may cost per day and per month, in USD (0 = no limit).
        'client_ai_day_usd' => '0',
        'client_ai_month_usd' => '0',
        // 6.10.5: pictures (screenshots) one customer may add a day (0 = pictures off).
        'client_ai_images_day' => 20,
        // 6.10.59: per chat, as a ticket has them: failed changes before staff take over, and AI credit in US cents.
        'client_ai_max_failed' => 5,
        'client_ai_chat_cents' => 50,
        'client_ai_instructions' => '',
        'client_ai_disclaimer' => '{name} is AI and can make mistakes. Check important information.',
        // 6.10.6: the company's Terms of Service and Privacy Policy, linked under the AI chats ('' = WHMCS's terms URL / none).
        'client_ai_terms_url' => '',
        'client_ai_privacy_url' => '',
        'client_ai_starters_json' => '',
        'mcp_tools_client_ai' => 1,
    ];

    const STARTERS = [
        ['title' => 'Fix an error on my site', 'prompt' => 'My website shows an error. Can you find out why and help me fix it?'],
        ['title' => 'Check my email', 'prompt' => 'Emails to my domain are not arriving. Can you check what is wrong?'],
        ['title' => 'Build me a website', 'prompt' => 'Help me build a simple, modern website for my business.'],
        ['title' => 'Explain my account', 'prompt' => 'Which services and domains do I have, and when do they renew?'],
    ];

    /** Test seam: callable(): int, the time. */
    public static $clock = null;

    public static function now(): int
    {
        return self::$clock ? (int) call_user_func(self::$clock) : time();
    }

    public static function ensureSchema(): void
    {
        try {
            $schema = Capsule::schema();
            if (!$schema->hasTable(self::CHATS)) {
                $schema->create(self::CHATS, function ($t) {
                    $t->increments('id');
                    $t->string('uuid', 36)->unique();
                    $t->integer('client_id')->index();
                    $t->integer('user_id')->default(0);
                    $t->string('title', 120)->default('New chat');
                    $t->integer('service_id')->default(0);
                    $t->integer('project_id')->default(0)->index();
                    $t->integer('pinned')->default(0);
                    // active, archived, deleted (hidden from the customer, kept for staff until the keep time ends)
                    $t->string('status', 16)->default('active')->index();
                    $t->integer('messages')->default(0);
                    $t->integer('busy_until')->default(0);
                    $t->string('busy_what', 160)->default('');
                    $t->integer('tokens_in')->default(0);
                    $t->integer('tokens_out')->default(0);
                    $t->integer('created_at')->default(0);
                    $t->integer('updated_at')->default(0)->index();
                    $t->integer('deleted_at')->default(0);
                });
            }
            if (!$schema->hasTable(self::PROJECTS)) {
                // A customer's project: a piece of work (a site, a shop, a migration) with its hosting account, its own
                // instructions and its chats. The group puts projects under one heading in the sidebar.
                $schema->create(self::PROJECTS, function ($t) {
                    $t->increments('id');
                    $t->string('uuid', 36)->unique();
                    $t->integer('client_id')->index();
                    $t->string('name', 80);
                    $t->string('grp', 40)->default('');
                    $t->integer('service_id')->default(0);
                    $t->text('instructions')->nullable();
                    $t->integer('created_at')->default(0);
                    $t->integer('updated_at')->default(0);
                });
            }
            if (!$schema->hasTable(self::MESSAGES)) {
                $schema->create(self::MESSAGES, function ($t) {
                    $t->increments('id');
                    $t->integer('chat_id')->index();
                    // user, assistant, activity (a tool the AI used), note (Sahdev's own line: a step result, a limit)
                    $t->string('role', 16);
                    $t->mediumText('text')->nullable();
                    $t->mediumText('data_json')->nullable();
                    $t->integer('created_at')->default(0);
                });
            }
            if (!$schema->hasTable(self::USAGE)) {
                $schema->create(self::USAGE, function ($t) {
                    $t->increments('id');
                    $t->integer('client_id');
                    $t->string('day', 10);
                    $t->integer('messages')->default(0);
                    $t->integer('steps')->default(0);
                    $t->integer('changes')->default(0);
                    $t->integer('tokens_in')->default(0);
                    $t->integer('tokens_out')->default(0);
                    $t->unique(['client_id', 'day']);
                });
            }
            // 6.10.3: the answer being written (shown live) and when a message waits for its answer (cron picks it up).
            if (!$schema->hasColumn(self::CHATS, 'draft')) {
                $schema->table(self::CHATS, function ($t) {
                    $t->mediumText('draft')->nullable();
                    $t->integer('queued_at')->default(0);
                });
            }
            // 6.10.4: the chat's memory file (its older messages summarized, like a coding agent's compacted context),
            // the last message it covers, the one a batch summary is pending for, and the project notes.
            if (!$schema->hasColumn(self::CHATS, 'memory')) {
                $schema->table(self::CHATS, function ($t) {
                    $t->text('memory')->nullable();
                    $t->integer('memory_upto')->default(0);
                    $t->integer('memory_ref')->default(0);
                });
            }
            // 6.10.16: the last message that taught the client memory (ClientProfiler::assistantChats).
            if (!$schema->hasColumn(self::CHATS, 'learned_upto')) {
                $schema->table(self::CHATS, function ($t) { $t->integer('learned_upto')->default(0); });
            }
            // 6.10.59: what the chat cost (micro-USD) and, for staff only, attempts to misuse the assistant (JSON).
            if (!$schema->hasColumn(self::CHATS, 'misuse')) {
                $schema->table(self::CHATS, function ($t) {
                    $t->bigInteger('cost_micro')->default(0);
                    $t->text('misuse')->nullable();
                });
            }
            if (!$schema->hasColumn(self::PROJECTS, 'notes')) {
                $schema->table(self::PROJECTS, function ($t) {
                    $t->text('notes')->nullable();
                });
            }
            // 6.10.1: what the answers cost (micro-USD, as Sahdev Cloud charged it) and the input read from the prompt cache.
            foreach (['cost_micro', 'tokens_cached', 'images'] as $col) {
                if (!$schema->hasColumn(self::USAGE, $col)) {
                    $schema->table(self::USAGE, function ($t) use ($col) {
                        $t->bigInteger($col)->default(0);
                    });
                }
            }
            self::repairEncoded();
        } catch (\Throwable $e) {
            // The page says it cannot load; WHMCS keeps working.
        }
    }

    /** 6.10.0: once, decode the customer text 6.9.94-6.9.99 stored still HTML-encoded (messages, titles, projects). */
    private static function repairEncoded(): void
    {
        if (AccountProposals::setting('client_ai_decoded') === '1') {
            return;
        }
        foreach ([[self::MESSAGES, 'text', ['role' => 'user']], [self::CHATS, 'title', []], [self::PROJECTS, 'name', []], [self::PROJECTS, 'instructions', []], [self::PROJECTS, 'grp', []]] as $t) {
            [$table, $col, $where] = $t;
            $q = Capsule::table($table)->where($col, 'like', '%&%;%');
            foreach ($where as $k => $v) {
                $q->where($k, $v);
            }
            foreach ($q->limit(5000)->get(['id', $col]) as $row) {
                $plain = self::plain($row->$col);
                if ($plain !== (string) $row->$col) {
                    Capsule::table($table)->where('id', $row->id)->update([$col => $plain]);
                }
            }
        }
        AccountProposals::setting('client_ai_decoded', '1');
    }

    // ── Settings ────────────────────────────────────────────────────────────────

    /** 6.10.59: setting => [its key in Cloud's client_ai_limits, the most without Cloud, the least]. A least of 0 means "no limit". */
    const CAPS = ['client_ai_day_messages' => ['messages', 1000, 0], 'client_ai_day_changes' => ['changes', 200, 0],
        'client_ai_max_failed' => ['failed', 10, 1], 'client_ai_chat_cents' => ['cents', 1000, 1]];

    /** The most an admin may set: the super admin's maximum from Sahdev Cloud, else our own. */
    public static function highest(string $key): int
    {
        try {
            $cloud = json_decode((string) Capsule::table('tblsahdevcli_settings')->value('client_ai_limits'), true);
        } catch (\Throwable $e) {
            $cloud = null; // older table
        }
        [$name, $most] = self::CAPS[$key];

        return isset($cloud[$name]) ? max(1, min($most, (int) $cloud[$name])) : $most;
    }

    /** Every client_ai_* setting, defaults filled in. */
    public static function settings(): array
    {
        try {
            $row = (array) (Capsule::table('tblsahdevcli_settings')->first() ?: []);
        } catch (\Throwable $e) {
            $row = [];
        }
        $out = [];
        foreach (self::DEFAULTS as $k => $v) {
            $out[$k] = array_key_exists($k, $row) && $row[$k] !== null ? $row[$k] : $v;
        }
        $out['client_ai_hosting'] = isset(self::HOSTING[$out['client_ai_hosting']]) ? $out['client_ai_hosting'] : 'look';
        $out['client_ai_access'] = isset(self::ACCESS[$out['client_ai_access']]) ? $out['client_ai_access'] : 'active';
        foreach (['client_ai_day_messages', 'client_ai_month_messages', 'client_ai_day_changes', 'client_ai_max_chars', 'client_ai_keep_days', 'client_ai_images_day'] as $k) {
            $out[$k] = (int) $out[$k];
        }
        foreach (self::CAPS as $k => $cap) {
            $out[$k] = max($cap[2], min(self::highest($k), (int) $out[$k]));
        }
        foreach (['client_ai_day_usd', 'client_ai_month_usd'] as $k) {
            $out[$k] = max(0.0, round((float) $out[$k], 2));
        }

        return $out;
    }

    /** Checks and stores the admin form; returns the stored values. */
    public static function save(array $in): array
    {
        $num = static function ($v, int $min, int $max, int $default): int {
            return is_numeric($v) ? max($min, min($max, (int) $v)) : $default;
        };
        $text = static function ($v, int $max): string {
            return mb_substr(trim(str_replace("\0", '', self::plain($v))), 0, $max);
        };
        $starters = [];
        foreach (array_slice((array) ($in['starters'] ?? []), 0, 6) as $s) {
            $title = $text(((array) $s)['title'] ?? '', 60);
            $prompt = $text(((array) $s)['prompt'] ?? '', 500);
            if ($title !== '' && $prompt !== '') {
                $starters[] = ['title' => $title, 'prompt' => $prompt];
            }
        }
        $accent = !empty($in['accent_clear']) ? '' : trim((string) ($in['accent'] ?? ''));
        $values = [
            'client_ai_enabled' => !empty($in['enabled']) ? 1 : 0,
            'client_ai_name' => $text($in['name'] ?? '', 40) ?: self::DEFAULTS['client_ai_name'],
            'client_ai_tagline' => $text($in['tagline'] ?? '', 200),
            'client_ai_accent' => preg_match('/^#[0-9a-fA-F]{6}$/D', $accent) ? strtolower($accent) : '',
            'client_ai_access' => isset(self::ACCESS[$in['access'] ?? '']) ? (string) $in['access'] : 'active',
            'client_ai_products' => implode(',', array_slice(array_unique(array_filter(array_map('intval', (array) ($in['products'] ?? [])))), 0, 300)),
            'client_ai_hosting' => isset(self::HOSTING[$in['hosting'] ?? '']) ? (string) $in['hosting'] : 'look',
            'client_ai_blocked' => implode(' ', McpServers::patterns($in['blocked'] ?? '')),
            'client_ai_day_messages' => $num($in['day_messages'] ?? null, 0, self::highest('client_ai_day_messages'), 30),
            'client_ai_month_messages' => $num($in['month_messages'] ?? null, 0, 30000, 300),
            'client_ai_day_changes' => $num($in['day_changes'] ?? null, 0, self::highest('client_ai_day_changes'), 10),
            'client_ai_max_failed' => $num($in['max_failed'] ?? null, 1, self::highest('client_ai_max_failed'), 5),
            'client_ai_chat_cents' => $num($in['chat_cents'] ?? null, 1, self::highest('client_ai_chat_cents'), 50),
            'client_ai_max_chars' => $num($in['max_chars'] ?? null, 200, 20000, 4000),
            'client_ai_keep_days' => $num($in['keep_days'] ?? null, 7, 3650, 365),
            'client_ai_day_usd' => (string) max(0, min(10000, round((float) ($in['day_usd'] ?? 0), 2))),
            'client_ai_month_usd' => (string) max(0, min(100000, round((float) ($in['month_usd'] ?? 0), 2))),
            'client_ai_images_day' => $num($in['images_day'] ?? null, 0, 200, 20),
            'client_ai_instructions' => $text($in['instructions'] ?? '', 6000),
            'client_ai_disclaimer' => $text($in['disclaimer'] ?? '', 200),
            'client_ai_terms_url' => self::url($in['terms_url'] ?? ''),
            'client_ai_privacy_url' => self::url($in['privacy_url'] ?? ''),
            'client_ai_starters_json' => json_encode($starters),
            'mcp_tools_client_ai' => !empty($in['mcp']) ? 1 : 0,
        ];
        Capsule::table('tblsahdevcli_settings')->update($values);

        return $values;
    }

    /**
     * 6.10.0: posted text as the person typed it. WHMCS HTML-encodes every posted field (a typed ' arrives as &#039;),
     * which the AI and the page then showed as is. Everything is escaped again where it is shown.
     */
    /** An http(s) address for a link, or ''. */
    public static function url($v): string
    {
        $v = trim(self::plain($v));

        return preg_match('#^https?://[^\s"<>]{1,240}$#iD', $v) ? $v : '';
    }

    /**
     * 6.10.6: the Terms of Service and Privacy Policy linked under the AI chats ("by chatting here you agree").
     * Terms fall back to the address set in WHMCS (General Settings > Ordering); empty ones are left out.
     *
     * @return array terms, privacy
     */
    public static function legalLinks(?array $s = null): array
    {
        $s = $s ?? self::settings();
        $terms = self::url($s['client_ai_terms_url'] ?? '');
        if ($terms === '') {
            try {
                $terms = self::url((string) Capsule::table('tblconfiguration')->where('setting', 'TermsOfServiceURL')->value('value'));
            } catch (\Throwable $e) {
                $terms = '';
            }
        }

        return ['terms' => $terms, 'privacy' => self::url($s['client_ai_privacy_url'] ?? '')];
    }

    public static function plain($v): string
    {
        return html_entity_decode((string) $v, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    public static function starters(array $s): array
    {
        $saved = json_decode((string) ($s['client_ai_starters_json'] ?? ''), true);

        return is_array($saved) && $saved ? $saved : self::STARTERS;
    }

    /** The text with {name} filled in. */
    public static function fill(string $text, array $s): string
    {
        return str_replace('{name}', (string) $s['client_ai_name'], $text);
    }

    public static function company(): string
    {
        try {
            return trim((string) Capsule::table('tblconfiguration')->where('setting', 'CompanyName')->value('value'));
        } catch (\Throwable $e) {
            return '';
        }
    }

    // ── Who may use it ──────────────────────────────────────────────────────────

    /** Why this client may not use the assistant, or '' when they may. */
    public static function refusal(int $clientId, ?array $s = null): string
    {
        $s = $s ?? self::settings();
        if (empty($s['client_ai_enabled'])) {
            return 'The AI assistant is not available right now.';
        }
        try {
            $status = (string) Capsule::table('tblclients')->where('id', $clientId)->value('status');
            if ($status !== 'Active') {
                return 'The AI assistant is available to active accounts only.';
            }
            if ($s['client_ai_access'] === 'all') {
                return '';
            }
            $services = Capsule::table('tblhosting')->where('userid', $clientId)->where('domainstatus', 'Active');
            if ($s['client_ai_access'] === 'products') {
                $ids = self::ids($s['client_ai_products']);

                return $ids && $services->whereIn('packageid', $ids)->exists() ? '' : 'The AI assistant is included with selected plans. Please contact us to add it.';
            }
            $any = $services->exists() || Capsule::table('tbldomains')->where('userid', $clientId)->where('status', 'Active')->exists();

            return $any ? '' : 'The AI assistant is available once you have an active service or domain.';
        } catch (\Throwable $e) {
            return 'The AI assistant could not load. Please try again later.';
        }
    }

    /**
     * The client's active hosting services, newest first, and for each whether the assistant may reach it through
     * MCP connectors ('mcp' => false when hosting access is off, MCP is off, or the server is not allowed).
     */
    public static function services(int $clientId, ?array $s = null): array
    {
        $s = $s ?? self::settings();
        $out = [];
        try {
            $rows = Capsule::table('tblhosting as h')->leftJoin('tblproducts as p', 'p.id', '=', 'h.packageid')->leftJoin('tblservers as s', 's.id', '=', 'h.server')
                ->where('h.userid', $clientId)->where('h.domainstatus', 'Active')->orderBy('h.id', 'desc')->limit(20)
                ->get(['h.id', 'h.domain', 'h.server', 'h.nextduedate', 'h.billingcycle', 'h.dedicatedip', 'p.name as product',
                    's.name as server_name', 's.hostname as server_host', 's.ipaddress as server_ip', 's.nameserver1', 's.nameserver2']);
        } catch (\Throwable $e) {
            return [];
        }
        $allowed = ClientAccess::aiAllowed($clientId); // the owner's switch under Hosting Access & PIN
        foreach ($rows as $r) {
            $out[] = ['id' => (int) $r->id, 'domain' => (string) $r->domain, 'product' => (string) ($r->product ?? ''), 'server_id' => (int) $r->server,
                'next_due' => (string) ($r->nextduedate ?? ''), 'cycle' => (string) ($r->billingcycle ?? ''),
                'server_name' => (string) ($r->server_name ?? ''), 'server_host' => (string) ($r->server_host ?? ''),
                'ip' => trim((string) ($r->dedicatedip ?? '')) ?: (string) ($r->server_ip ?? ''),
                'nameservers' => array_values(array_filter([(string) ($r->nameserver1 ?? ''), (string) ($r->nameserver2 ?? '')])),
                'mcp' => $allowed && $s['client_ai_hosting'] !== 'off' && McpTools::on('client_ai') && self::mcpServer((int) $r->server, $s) !== null,
                // 6.10.0: whether changes are possible there too (server in Full mode and "AI may change things" on).
                'changes' => $allowed && $s['client_ai_hosting'] === 'approve' && McpTools::changesAllowed(['may_change' => true])
                    && ($srv = self::mcpServer((int) $r->server, $s)) !== null && McpServers::rules($srv)['mode'] === 'full'];
        }

        return $out;
    }

    /**
     * 6.10.67: what live chat may tell this signed-in client about the assistant page: ['name', 'url', 'changes'], or []
     * when the page would not help them now (off, not for this client, allowance used up, or no hosting it can look into).
     */
    public static function forChat(int $clientId): array
    {
        try {
            $s = self::settings();
            if ($clientId <= 0 || self::refusal($clientId, $s) !== '' || self::overLimit($clientId, 'message', $s) !== '') {
                return [];
            }
            $services = array_filter(self::services($clientId, $s), function ($v) { return $v['mcp']; });
            $base = ChatService::getWhmcsSystemUrl();
        } catch (\Throwable $e) {
            return []; // the chat answers without it
        }
        if (!$services || $base === '') {
            return [];
        }

        return ['name' => mb_substr((string) $s['client_ai_name'], 0, 80), 'url' => $base . '/index.php?m=sahdevcloud&page=ai',
            'changes' => (bool) array_filter($services, function ($v) { return $v['changes']; })];
    }

    /** The MCP server settings of this WHMCS server when the customer assistant may use it, else null. */
    public static function mcpServer(int $serverId, ?array $s = null): ?array
    {
        $s = $s ?? self::settings();
        // 6.10.0: the assistant follows MCP connectors: a server that is on there may be used, one that is off may not.
        // (6.9.94-6.9.97 kept a second list here; a server turned on later stayed unreachable until ticked twice.)
        if ($serverId < 1) {
            return null;
        }
        foreach (McpServers::servers() as $server) {
            if ((int) $server['id'] === $serverId) {
                return !empty($server['enabled']) ? $server : null;
            }
        }

        return null;
    }

    // ── Usage and limits ────────────────────────────────────────────────────────

    public static function usage(int $clientId): array
    {
        $day = date('Y-m-d', self::now());
        $month = date('Y-m-', self::now());
        try {
            $today = Capsule::table(self::USAGE)->where('client_id', $clientId)->where('day', $day)->first();
            $monthRow = Capsule::table(self::USAGE)->where('client_id', $clientId)->where('day', 'like', $month . '%')
                ->selectRaw('COALESCE(SUM(messages),0) as m, COALESCE(SUM(tokens_in),0) as ti, COALESCE(SUM(tokens_out),0) as tout, COALESCE(SUM(cost_micro),0) as c')->first();
        } catch (\Throwable $e) {
            return ['day' => 0, 'month' => 0, 'changes' => 0, 'tokens' => 0, 'cost_day' => 0.0, 'cost_month' => 0.0, 'images' => 0];
        }

        return ['day' => (int) ($today->messages ?? 0), 'changes' => (int) ($today->changes ?? 0), 'month' => (int) ($monthRow->m ?? 0),
            'tokens' => (int) ($monthRow->ti ?? 0) + (int) ($monthRow->tout ?? 0),
            'cost_day' => (int) ($today->cost_micro ?? 0) / 1000000, 'cost_month' => (int) ($monthRow->c ?? 0) / 1000000, 'images' => (int) ($today->images ?? 0)];
    }

    /** Why the client may not send a message ('message') or approve a change ('change') now, or ''. 0 = no limit. */
    public static function overLimit(int $clientId, string $what, ?array $s = null): string
    {
        $s = $s ?? self::settings();
        $u = self::usage($clientId);
        if ($what === 'change') {
            $max = (int) $s['client_ai_day_changes'];

            return $max > 0 && $u['changes'] >= $max ? "You have approved {$max} changes today, the most for one day. You can approve more tomorrow, or ask us in a ticket." : '';
        }
        if ((int) $s['client_ai_day_messages'] > 0 && $u['day'] >= (int) $s['client_ai_day_messages']) {
            return 'You have used today\'s ' . (int) $s['client_ai_day_messages'] . ' messages. The assistant is available again tomorrow.';
        }
        if ((int) $s['client_ai_month_messages'] > 0 && $u['month'] >= (int) $s['client_ai_month_messages']) {
            return 'You have used this month\'s ' . (int) $s['client_ai_month_messages'] . ' messages. The assistant is available again next month.';
        }
        // 6.10.1: money limits, as Sahdev Cloud charged the answers (the customer sees no amounts).
        if ((float) $s['client_ai_day_usd'] > 0 && $u['cost_day'] >= (float) $s['client_ai_day_usd']) {
            return 'You have used today\'s allowance for the assistant. It is available again tomorrow.';
        }
        if ((float) $s['client_ai_month_usd'] > 0 && $u['cost_month'] >= (float) $s['client_ai_month_usd']) {
            return 'You have used this month\'s allowance for the assistant. It is available again next month.';
        }

        return '';
    }

    /** Adds to today's counters: messages, steps (AI rounds), changes, tokens_in, tokens_out. */
    public static function count(int $clientId, array $add): void
    {
        $day = date('Y-m-d', self::now());
        try {
            $row = Capsule::table(self::USAGE)->where('client_id', $clientId)->where('day', $day)->first();
            if (!$row) {
                try {
                    Capsule::table(self::USAGE)->insert(['client_id' => $clientId, 'day' => $day]);
                } catch (\Throwable $e) {
                    // a parallel request made the row
                }
            }
            $set = [];
            foreach (['messages', 'steps', 'changes', 'tokens_in', 'tokens_out', 'cost_micro', 'tokens_cached', 'images'] as $k) {
                if (!empty($add[$k])) {
                    $set[$k] = Capsule::raw($k . ' + ' . max(0, (int) $add[$k]));
                }
            }
            if ($set) {
                Capsule::table(self::USAGE)->where('client_id', $clientId)->where('day', $day)->update($set);
            }
        } catch (\Throwable $e) {
            // usage is a count, never a reason to lose the answer
        }
    }

    // ── Chats ───────────────────────────────────────────────────────────────────

    /** The customer's chats (newest first), without deleted ones. */
    public static function chats(int $clientId, bool $archived = false, string $q = '', int $limit = 200): array
    {
        try {
            $rows = Capsule::table(self::CHATS . ' as c')->leftJoin(self::PROJECTS . ' as p', 'p.id', '=', 'c.project_id')
                ->where('c.client_id', $clientId)->where('c.status', $archived ? 'archived' : 'active')->select(['c.*', 'p.uuid as project_uuid']);
            if (($q = trim($q)) !== '') {
                $rows->where('c.title', 'like', '%' . str_replace(['%', '_'], ['\%', '\_'], mb_substr($q, 0, 80)) . '%');
            }

            return array_map([self::class, 'chatShape'], $rows->orderBy('c.updated_at', 'desc')->limit($limit)->get()->all());
        } catch (\Throwable $e) {
            return [];
        }
    }

    public static function chatShape($c): array
    {
        $project = property_exists($c, 'project_uuid') ? (string) $c->project_uuid
            : ((int) ($c->project_id ?? 0) > 0 ? (string) Capsule::table(self::PROJECTS)->where('id', (int) $c->project_id)->value('uuid') : '');

        return ['uuid' => (string) $c->uuid, 'title' => (string) $c->title, 'status' => (string) $c->status, 'service_id' => (int) $c->service_id,
            'project' => $project, 'pinned' => !empty($c->pinned), 'updated_at' => (int) $c->updated_at, 'busy' => (int) $c->busy_until > self::now()];
    }

    // ── Projects and groups ─────────────────────────────────────────────────────

    /** The customer's projects, by group then name, each with how many open chats it has. */
    public static function projects(int $clientId): array
    {
        try {
            $rows = Capsule::table(self::PROJECTS)->where('client_id', $clientId)->orderBy('grp')->orderBy('name')->limit(self::MAX_PROJECTS)->get();
            $counts = Capsule::table(self::CHATS)->where('client_id', $clientId)->where('status', 'active')->where('project_id', '>', 0)
                ->groupBy('project_id')->selectRaw('project_id, COUNT(*) as n')->pluck('n', 'project_id')->all();
        } catch (\Throwable $e) {
            return [];
        }
        $out = [];
        foreach ($rows as $p) {
            $out[] = ['uuid' => (string) $p->uuid, 'name' => (string) $p->name, 'group' => (string) $p->grp, 'service_id' => (int) $p->service_id,
                'instructions' => (string) $p->instructions, 'chats' => (int) ($counts[$p->id] ?? 0), 'updated_at' => (int) $p->updated_at,
                'notes' => array_map(function ($n) { return ['id' => (string) $n['id'], 'text' => (string) $n['text']]; }, self::notes($p))];
        }

        return $out;
    }

    /** One project of this client, or null. */
    public static function project(string $uuid, int $clientId)
    {
        if (!preg_match('/^[a-f0-9-]{36}$/D', $uuid)) {
            return null;
        }

        return Capsule::table(self::PROJECTS)->where('uuid', $uuid)->where('client_id', $clientId)->first();
    }

    /**
     * Creates ($project null) or changes a project. $serviceId must already be the client's own active service (or 0).
     *
     * @return array ok, message, project (uuid)
     */
    public static function saveProject(int $clientId, $project, string $name, string $group, int $serviceId, string $instructions): array
    {
        $name = mb_substr(trim(preg_replace('/\s+/u', ' ', $name)), 0, 80);
        $group = mb_substr(trim(preg_replace('/\s+/u', ' ', $group)), 0, 40);
        $instructions = mb_substr(trim(str_replace("\0", '', $instructions)), 0, self::PROJECT_TEXT);
        if ($name === '') {
            return ['ok' => false, 'message' => 'Give the project a name.'];
        }
        $now = self::now();
        $values = ['name' => $name, 'grp' => $group, 'service_id' => $serviceId, 'instructions' => $instructions, 'updated_at' => $now];
        if ($project) {
            Capsule::table(self::PROJECTS)->where('id', $project->id)->update($values);

            return ['ok' => true, 'message' => 'Project saved.', 'project' => (string) $project->uuid];
        }
        if (Capsule::table(self::PROJECTS)->where('client_id', $clientId)->count() >= self::MAX_PROJECTS) {
            return ['ok' => false, 'message' => 'You have ' . self::MAX_PROJECTS . ' projects, the most there can be. Delete one first.'];
        }
        $uuid = self::uuid();
        Capsule::table(self::PROJECTS)->insert($values + ['uuid' => $uuid, 'client_id' => $clientId, 'created_at' => $now]);

        return ['ok' => true, 'message' => 'Project created.', 'project' => $uuid];
    }

    /** Deletes a project; its chats stay, outside any project. */
    public static function deleteProject($project): void
    {
        Capsule::table(self::CHATS)->where('project_id', $project->id)->update(['project_id' => 0]);
        Capsule::table(self::PROJECTS)->where('id', $project->id)->delete();
    }

    /** 6.10.4: the notes the assistant saved for a project, oldest first: [id, text, at]. */
    public static function notes($project): array
    {
        $list = json_decode((string) ($project->notes ?? ''), true);

        return is_array($list) ? array_values(array_filter($list, function ($n) { return is_array($n) && isset($n['id'], $n['text']); })) : [];
    }

    /** Saves one lasting fact for the chat's project (tool "remember"): at most NOTES of NOTE_CHARS, secrets taken out, no duplicates. */
    public static function addNote(int $projectId, int $clientId, string $text): array
    {
        $p = $projectId > 0 ? Capsule::table(self::PROJECTS)->where('id', $projectId)->where('client_id', $clientId)->first() : null;
        if (!$p) {
            return ['success' => false, 'error' => 'This chat is not in a project, so there is nowhere to save it.'];
        }
        $text = mb_substr(trim((string) preg_replace('/\s+/u', ' ', FixAgent::redact($text))), 0, self::NOTE_CHARS);
        if ($text === '') {
            return ['success' => false, 'error' => 'Give the fact to save.'];
        }
        $notes = self::notes($p);
        foreach ($notes as $n) {
            if (mb_strtolower((string) $n['text']) === mb_strtolower($text)) {
                return ['success' => true, 'saved' => 'It was already saved.'];
            }
        }
        if (count($notes) >= self::NOTES) {
            return ['success' => false, 'error' => 'The project has ' . self::NOTES . ' notes, the most there can be. The customer can delete old ones on the project page.'];
        }
        $notes[] = ['id' => bin2hex(random_bytes(6)), 'text' => $text, 'at' => self::now()];
        Capsule::table(self::PROJECTS)->where('id', $p->id)->update(['notes' => json_encode($notes, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);

        return ['success' => true, 'saved' => $text];
    }

    /** The customer deletes a note on the project page. */
    public static function deleteNote($project, string $id): bool
    {
        $notes = self::notes($project);
        $left = array_values(array_filter($notes, function ($n) use ($id) { return (string) $n['id'] !== $id; }));
        if (count($left) === count($notes)) {
            return false;
        }
        Capsule::table(self::PROJECTS)->where('id', $project->id)->update(['notes' => $left ? json_encode($left, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null]);

        return true;
    }

    /** One chat of this client that is not deleted, or null. */
    public static function chat(string $uuid, int $clientId)
    {
        if (!preg_match('/^[a-f0-9-]{36}$/D', $uuid)) {
            return null;
        }

        return Capsule::table(self::CHATS)->where('uuid', $uuid)->where('client_id', $clientId)->where('status', '!=', 'deleted')->first();
    }

    public static function create(array $who, int $serviceId, string $firstText, int $projectId = 0)
    {
        $now = self::now();
        $uuid = self::uuid();
        Capsule::table(self::CHATS)->insert(['uuid' => $uuid, 'client_id' => (int) $who['client_id'], 'user_id' => (int) ($who['user_id'] ?? 0),
            'title' => self::title($firstText), 'service_id' => $serviceId, 'project_id' => $projectId, 'status' => 'active', 'created_at' => $now, 'updated_at' => $now]);

        return Capsule::table(self::CHATS)->where('uuid', $uuid)->first();
    }

    /** A short title from the first message: its first line, at most 60 characters on a word boundary. */
    public static function title(string $text): string
    {
        $line = trim(preg_replace('/\s+/u', ' ', (string) strtok(trim($text), "\n")));
        if ($line === '') {
            return 'New chat';
        }
        if (mb_strlen($line) <= 60) {
            return $line;
        }
        $cut = mb_substr($line, 0, 60);
        $space = mb_strrpos($cut, ' ');

        return rtrim($space > 30 ? mb_substr($cut, 0, $space) : $cut, ' ,.;:') . '…';
    }

    /** rename, archive, unarchive, delete, pin, unpin, move (to $projectId; 0 = no project). Returns '' when done, else why not. */
    public static function manage($chat, string $op, string $title = '', int $projectId = 0): string
    {
        $now = self::now();
        switch ($op) {
            case 'rename':
                $title = mb_substr(trim(preg_replace('/\s+/u', ' ', $title)), 0, 80);
                if ($title === '') {
                    return 'Give the chat a name.';
                }
                Capsule::table(self::CHATS)->where('id', $chat->id)->update(['title' => $title]);

                return '';
            case 'archive':
            case 'unarchive':
                Capsule::table(self::CHATS)->where('id', $chat->id)->update(['status' => $op === 'archive' ? 'archived' : 'active']);

                return '';
            case 'delete':
                if ((int) $chat->busy_until > $now) {
                    return 'Wait until the answer is finished.';
                }
                Capsule::table(self::CHATS)->where('id', $chat->id)->update(['status' => 'deleted', 'deleted_at' => $now]);

                return '';
            case 'pin':
            case 'unpin':
                Capsule::table(self::CHATS)->where('id', $chat->id)->update(['pinned' => $op === 'pin' ? 1 : 0]);

                return '';
            case 'move':
                $set = ['project_id' => $projectId];
                $service = $projectId > 0 ? (int) Capsule::table(self::PROJECTS)->where('id', $projectId)->value('service_id') : 0;
                if ($service > 0) {
                    $set['service_id'] = $service; // the project's account
                }
                Capsule::table(self::CHATS)->where('id', $chat->id)->update($set);

                return '';
        }

        return 'Unknown action.';
    }

    public static function add(int $chatId, string $role, string $text, array $data = []): int
    {
        $id = (int) Capsule::table(self::MESSAGES)->insertGetId(['chat_id' => $chatId, 'role' => $role, 'text' => $text,
            'data_json' => $data ? json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : null, 'created_at' => self::now()]);
        $set = ['updated_at' => self::now()];
        if ($role === 'user' || $role === 'assistant') {
            $set['messages'] = Capsule::raw('messages + 1');
        }
        Capsule::table(self::CHATS)->where('id', $chatId)->update($set);

        return $id;
    }

    /** Messages after $after (ids), in order, shaped for the page; a long chat opens with its newest ones. */
    public static function messages(int $chatId, int $after = 0, int $limit = 400): array
    {
        $rows = Capsule::table(self::MESSAGES)->where('chat_id', $chatId)->where('id', '>', $after)->orderBy('id', $after > 0 ? 'asc' : 'desc')->limit($limit)->get()->all();
        $out = [];
        $ops = [];
        foreach ($after > 0 ? $rows : array_reverse($rows) as $m) {
            $data = json_decode((string) $m->data_json, true);
            foreach (is_array($data) ? ($data['steps'] ?? []) : [] as $st) {
                $ops[] = (int) ($st['op_id'] ?? 0);
            }
            $out[] = ['id' => (int) $m->id, 'role' => (string) $m->role, 'text' => (string) $m->text, 'data' => is_array($data) ? $data : new \stdClass(), 'at' => (int) $m->created_at];
        }
        if ($ops = array_filter($ops)) {
            // 6.10.62: undone or made again on "Changes to your hosting": the step in the chat says so too.
            try {
                $undone = array_flip(array_map('intval', Capsule::table(AccountTransaction::TABLE)->whereIn('id', $ops)->where('status', 'undone')->pluck('id')->all()));
            } catch (\Throwable $e) {
                $undone = [];
            }
            foreach ($undone ? $out : [] as $i => $m) {
                foreach (is_array($m['data']) ? ($m['data']['steps'] ?? []) : [] as $k => $st) {
                    if (isset($undone[(int) ($st['op_id'] ?? 0)])) {
                        $out[$i]['data']['steps'][$k] = ['state' => 'undone', 'undo' => false, 'result' => 'Undone in Changes to your hosting.'] + $st;
                    }
                }
            }
        }

        return $out;
    }

    /** Takes the chat for one turn (and no other chat of the client is answering). Returns '' or why not. */
    public static function claim($chat, string $what): string
    {
        $now = self::now();
        $other = Capsule::table(self::CHATS)->where('client_id', (int) $chat->client_id)->where('id', '!=', $chat->id)->where('busy_until', '>', $now)->exists();
        if ($other) {
            return 'The assistant is still answering in another chat. Wait for that answer first.';
        }
        $took = Capsule::table(self::CHATS)->where('id', $chat->id)->where('busy_until', '<=', $now)
            ->update(['busy_until' => $now + self::BUSY_SECONDS, 'busy_what' => mb_substr($what, 0, 160)]);
        if (!$took) {
            return 'The assistant is still answering in this chat.';
        }
        // Another chat of this client may have been taken between the look above and the take: then this one steps back.
        // shortcut: two requests in the very same moment both step back and the customer sends again; a per-client lock would let one through.
        if (Capsule::table(self::CHATS)->where('client_id', (int) $chat->client_id)->where('id', '!=', $chat->id)->where('busy_until', '>', $now)->exists()) {
            Capsule::table(self::CHATS)->where('id', $chat->id)->update(['busy_until' => 0, 'busy_what' => '']);

            return 'The assistant is still answering in another chat. Wait for that answer first.';
        }

        return '';
    }

    public static function busy(int $chatId, string $what): void
    {
        try {
            Capsule::table(self::CHATS)->where('id', $chatId)->update(['busy_what' => mb_substr($what, 0, 160)]);
        } catch (\Throwable $e) {
            // only the status line
        }
    }

    /** 6.10.3: the answer as far as it is written, for the page's polls ('' clears it). */
    public static function draft(int $chatId, string $text): void
    {
        try {
            Capsule::table(self::CHATS)->where('id', $chatId)->update(['draft' => $text === '' ? null : mb_substr($text, 0, 60000)]);
        } catch (\Throwable $e) {
            // only the live text
        }
    }

    /**
     * 6.10.3: cron: a message whose answer never started (the web request ended first) or whose answer stopped half-way
     * (busy time ran out) gets its answer now. Returns how many.
     */
    public static function resume(int $max = 3): int
    {
        $done = 0;
        try {
            $rows = Capsule::table(self::CHATS)->where('queued_at', '>', 0)->where('queued_at', '<', self::now() - 90)->where('busy_until', '<=', self::now())
                ->where('status', '!=', 'deleted')->orderBy('queued_at')->limit($max)->get();
        } catch (\Throwable $e) {
            return 0;
        }
        foreach ($rows as $chat) {
            if (self::claim($chat, 'Thinking') !== '') {
                continue;
            }
            $client = Capsule::table('tblclients')->where('id', (int) $chat->client_id)->first(['firstname', 'lastname', 'email']);
            $name = $client ? trim($client->firstname . ' ' . $client->lastname) : '';
            $who = ['client_id' => (int) $chat->client_id, 'user_id' => (int) $chat->user_id, 'owner' => true, 'masquerade' => false, 'name' => $name !== '' ? $name : 'the customer'];
            $r = ClientAgent::reply($who, self::chat((string) $chat->uuid, (int) $chat->client_id), self::settings());
            if (empty($r['ok'])) {
                self::add((int) $chat->id, 'note', (string) $r['error'], ['error' => true]);
            }
            $done++;
        }

        return $done;
    }

    public static function release(int $chatId, array $tokens = []): void
    {
        $set = ['busy_until' => 0, 'busy_what' => ''];
        try {
            if (Capsule::schema()->hasColumn(self::CHATS, 'draft')) {
                $set += ['draft' => null, 'queued_at' => 0];
            }
        } catch (\Throwable $e) {
            // older table: nothing to clear
        }
        if (!empty($tokens['input'])) {
            $set['tokens_in'] = Capsule::raw('tokens_in + ' . (int) $tokens['input']);
        }
        if (!empty($tokens['output'])) {
            $set['tokens_out'] = Capsule::raw('tokens_out + ' . (int) $tokens['output']);
        }
        Capsule::table(self::CHATS)->where('id', $chatId)->update($set);
    }

    // ── Steps (changes the customer approves) ───────────────────────────────────

    /**
     * The customer approves or declines one step of an answer. Approve needs the right to approve changes on this
     * account (owner, or a user the owner allowed), the customer's PIN, today's change limit, and every earlier step of
     * the same answer applied or declined. The step runs through Sahdev Cloud's MCP connectors and goes into the
     * account's change history (client area > Changes to your hosting, where it can be undone for 48 hours).
     *
     * @return array ok, message
     */
    public static function step(array $who, $chat, int $messageId, string $key, string $op, string $pin): array
    {
        $no = static function (string $m) {
            return ['ok' => false, 'message' => $m];
        };
        $msg = Capsule::table(self::MESSAGES)->where('id', $messageId)->where('chat_id', (int) $chat->id)->where('role', 'assistant')->first();
        $data = $msg ? json_decode((string) $msg->data_json, true) : null;
        $steps = is_array($data['steps'] ?? null) ? $data['steps'] : [];
        $i = null;
        foreach ($steps as $n => $st) {
            if (hash_equals((string) ($st['key'] ?? ''), $key)) {
                $i = $n;
            }
        }
        if ($i === null) {
            return $no('This step is no longer here. Reload the chat.');
        }
        $state = $steps[$i]['state'] ?? 'new';
        // a step that did not work can be declined too, so the customer decides whether later steps still go ahead
        if ($state !== 'new' && !($op === 'decline' && in_array($state, ['failed', 'refused'], true))) {
            return $no('This step was already ' . ($steps[$i]['state'] === 'declined' ? 'declined.' : 'handled.'));
        }
        if ($op === 'decline') {
            $steps[$i]['state'] = 'declined';
            self::saveSteps($msg, $data, $steps);
            self::add((int) $chat->id, 'note', 'Declined: ' . $steps[$i]['title'] . '.');

            return ['ok' => true, 'message' => 'Declined.'];
        }
        if ($op !== 'approve') {
            return $no('Unknown action.');
        }
        foreach (array_slice($steps, 0, $i) as $before) {
            if (in_array($before['state'] ?? '', ['failed', 'refused'], true)) {
                return $no('The step before did not work: "' . $before['title'] . '". Decline it first if this step is safe without it.');
            }
            if (!in_array($before['state'] ?? 'new', ['applied', 'declined'], true)) {
                return $no('Approve or decline the step before this one first: "' . $before['title'] . '".');
            }
        }
        $s = self::settings();
        if (($why = self::stopped($chat, $s)) !== '') {
            return $no(self::stoppedText($why, self::chatTicket((int) $chat->id) !== null));
        }
        if ($s['client_ai_hosting'] !== 'approve') {
            return $no('Changes from the assistant are switched off. Please ask us in a ticket.');
        }
        if (!empty($who['masquerade']) || !AccountProposals::may($who, 'approve')) {
            return $no('The owner of this account has not allowed you to approve changes.');
        }
        if (($wrong = AccountProposals::pinProblem($who, $pin, 'AI assistant')) !== '') {
            return $no($wrong);
        }
        if (($limit = self::overLimit((int) $who['client_id'], 'change', $s)) !== '') {
            return $no($limit);
        }
        $do = (array) ($steps[$i]['do'] ?? []);
        $serviceId = (int) ($do['service_id'] ?? 0);
        $own = Capsule::table('tblhosting')->where('id', $serviceId)->where('userid', (int) $who['client_id'])->where('domainstatus', 'Active')->first(['server']);
        $server = $own && ClientAccess::aiAllowed((int) $who['client_id']) ? self::mcpServer((int) $own->server, $s) : null;
        $acct = $server ? McpBinding::account($serviceId, (string) ($do['cp_user'] ?? '')) : null;
        if (!$acct) {
            return $no('The assistant may no longer work on this hosting account.');
        }
        $by = mb_strimwidth('customer ' . $who['name'] . ' (AI assistant)', 0, 100, '…');
        $ctx = self::mcpContext($who, [$serviceId], $s) + ['acct' => $acct];
        unset($ctx['propose']);
        $r = McpTools::run('client_ai', McpTools::CALL, ['service_id' => $serviceId, 'tool' => (string) ($do['tool'] ?? ''), 'arguments' => (array) ($do['arguments'] ?? [])], $by, $ctx);
        if (empty($r['action_id'])) {
            $steps[$i]['state'] = 'refused';
            $steps[$i]['result'] = (string) ($r['error'] ?? 'Not run.');
            self::saveSteps($msg, $data, $steps);
            self::add((int) $chat->id, 'note', 'Not done: ' . $steps[$i]['title'] . '. ' . $steps[$i]['result']);

            return $no('Not done: ' . $steps[$i]['result'] . self::afterFailure($who, $chat, $s));
        }
        self::count((int) $who['client_id'], ['changes' => 1]);
        $outcome = (string) $r['outcome'];
        $status = $outcome === 'done' ? (!empty($r['reversible']) ? 'kept' : 'done') : ($outcome === 'unknown' ? 'stuck' : 'failed');
        $result = $outcome === 'done' ? ($status === 'kept' ? 'Done. You can undo it for ' . AccountTransaction::UNDO_HOURS . ' hours.' : 'Done. This change cannot be undone.')
            : ($outcome === 'unknown' ? 'No answer from the server: the change may or may not have happened.' : 'Not done: ' . (string) ($r['error'] ?? 'the server refused it.'));
        $opId = AccountTransaction::recordMcp($acct + ['client_id' => (int) $who['client_id']], [
            'label' => (string) $steps[$i]['title'], 'tool' => (string) $do['tool'], 'fields' => array_keys((array) ($do['arguments'] ?? [])),
            'action_id' => (int) $r['action_id'], 'connection_id' => (int) $r['connection_id'], 'status' => $status, 'result' => $result,
            'input' => (array) ($do['arguments'] ?? []), 'answer' => $r,
            'by' => $by, 'via' => 'client_ai', 'source_id' => (int) $chat->id, 'domain' => (string) ($acct['domain'] ?? ''), 'source' => 'client',
        ]);
        $steps[$i]['state'] = $outcome === 'done' ? 'applied' : 'failed';
        $steps[$i]['result'] = $result;
        $steps[$i]['op_id'] = $opId;
        $steps[$i]['undo'] = $status === 'kept';
        self::saveSteps($msg, $data, $steps);
        self::add((int) $chat->id, 'note', ($outcome === 'done' ? 'Done: ' : 'Not done: ') . $steps[$i]['title'] . '. ' . $result,
            ['op_id' => $opId, 'tool' => (string) $do['tool'], 'result' => mb_substr((string) ($r['result'] ?? ''), 0, 2000)]);

        return ['ok' => $outcome === 'done', 'message' => $result . ($outcome === 'done' ? '' : self::afterFailure($who, $chat, $s))];
    }

    /** What Sahdev Cloud charged for this chat, counted for the customer's day and for the chat. */
    public static function spend(int $clientId, int $chatId, float $usd): void
    {
        $micro = (int) round(max(0.0, $usd) * 1000000);
        self::count($clientId, ['cost_micro' => $micro]);
        try {
            Capsule::table(self::CHATS)->where('id', $chatId)->increment('cost_micro', $micro);
        } catch (\Throwable $e) {
            // older table: only the day is counted
        }
    }

    // ── 6.10.59: when a chat ends and staff take over ───────────────────────────

    /** Approved changes of this chat that did not work. */
    public static function failed(int $chatId): int
    {
        $n = 0;
        foreach (Capsule::table(self::MESSAGES)->where('chat_id', $chatId)->where('role', 'assistant')->where('data_json', 'like', '%"steps"%')->pluck('data_json') as $json) {
            foreach ((array) (json_decode((string) $json, true)['steps'] ?? []) as $st) {
                $n += in_array($st['state'] ?? '', ['failed', 'refused'], true) ? 1 : 0;
            }
        }

        return $n;
    }

    /** Why this chat goes no further: 'failed' (too many failed changes), 'spent' (its AI credit is used) or ''. */
    public static function stopped($chat, ?array $s = null): string
    {
        $s = $s ?? self::settings();
        if (self::failed((int) $chat->id) >= (int) $s['client_ai_max_failed']) {
            return 'failed';
        }

        return (int) ($chat->cost_micro ?? 0) >= (int) $s['client_ai_chat_cents'] * 10000 ? 'spent' : '';
    }

    /** What the customer reads when a chat goes no further. */
    public static function stoppedText(string $why, bool $ticket): string
    {
        return ($why === 'failed' ? 'Several changes in this chat did not work, so a person should look at it. ' : 'This chat has reached its limit. ')
            . ($ticket ? 'Our team has it in your ticket. For something else, start a new chat.' : 'Send it to our team, or start a new chat for something else.');
    }

    /** The ticket opened for this chat: id and tid, or null. */
    public static function chatTicket(int $chatId): ?array
    {
        $json = Capsule::table(self::MESSAGES)->where('chat_id', $chatId)->where('role', 'note')->where('data_json', 'like', '%"tid"%')->value('data_json');
        $t = $json ? json_decode((string) $json, true) : null;

        return is_array($t) ? ['id' => (int) ($t['ticket'] ?? 0), 'tid' => (string) ($t['tid'] ?? '')] : null;
    }

    /** After a change that did not work: at the limit the chat goes to staff by itself. Returns what to add to the message. */
    private static function afterFailure(array $who, $chat, array $s): string
    {
        if (self::failed((int) $chat->id) < (int) $s['client_ai_max_failed']) {
            return '';
        }
        $r = self::ticket($who, $chat, true);

        return !empty($r['tid']) ? ' Our team takes over in ticket #' . $r['tid'] . '.' : ' Press "Send to our team", so a person can look at it.';
    }

    /**
     * 6.10.59: somebody tried to get what they may not have, or a text (file, page, message) gave the assistant orders.
     * Kept on the chat for staff only; the first one in a chat alerts the Full Administrators.
     */
    public static function misuse(int $chatId, array $args): array
    {
        $clip = static function ($v, int $max): string {
            return mb_substr(trim(FixAgent::redact((string) (is_scalar($v) ? $v : json_encode($v)))), 0, $max);
        };
        $new = ['at' => self::now(), 'what' => $clip($args['what'] ?? '', 1000), 'looks' => ($args['looks_like'] ?? '') === 'mistake' ? 'mistake' : 'exploit', 'why' => $clip($args['why'] ?? '', 600)];
        $chat = Capsule::table(self::CHATS)->where('id', $chatId)->first();
        $all = self::misuses($chat);
        Capsule::table(self::CHATS)->where('id', $chatId)->update(['misuse' => json_encode(array_slice(array_merge($all, [$new]), -20), JSON_UNESCAPED_UNICODE)]);
        ModuleLogger::warning('ClientAi.Misuse', 'Possible misuse of Sahdev in AI assistant chat ' . $chatId . ' (' . $new['looks'] . '): ' . $new['what'], null);
        if (!$all) {
            try {
                AutopilotProcessor::alertSeniors('Possible misuse of Sahdev in the AI assistant', 'Client #' . (int) $chat->client_id . ', looks like ' . ($new['looks'] === 'mistake' ? 'a mistake' : 'an exploit')
                    . '. See Customer AI Assistant > Chats in WHMCS.', ['event_type' => 'system_alert', 'action_type' => 'misuse', 'click_action' => 'FLUTTER_NOTIFICATION_CLICK']);
            } catch (\Throwable $e) {
                ModuleLogger::warning('ClientAi.Misuse', 'Could not alert senior staff: ' . $e->getMessage(), null);
            }
        }

        return ['success' => true, 'note' => 'Senior staff were told. Refuse briefly and politely, propose no change in this answer, and promise no review.'];
    }

    /** @return array the misuse records of a chat row, oldest first */
    public static function misuses($chat): array
    {
        $all = json_decode((string) ($chat->misuse ?? ''), true);

        return is_array($all) ? $all : [];
    }

    /** Steps the assistant prepared in the same answer as a misuse: not offered to the customer, but kept for staff. */
    public static function misuseHeld(int $chatId, array $steps): void
    {
        $all = self::misuses(Capsule::table(self::CHATS)->where('id', $chatId)->first());
        if ($all && $steps) {
            $all[count($all) - 1]['held'] = array_values(array_map(function ($st) { return mb_substr((string) $st['title'], 0, 200); }, $steps));
            Capsule::table(self::CHATS)->where('id', $chatId)->update(['misuse' => json_encode($all, JSON_UNESCAPED_UNICODE)]);
        }
    }

    /** The MCP context for this customer: their own services only, never portal logins, changes only as steps. */
    public static function mcpContext(array $who, array $serviceIds, array $s): array
    {
        return ['client' => (int) $who['client_id'], 'admin_id' => 0, 'services' => array_values(array_map('intval', $serviceIds)),
            'may_change' => $s['client_ai_hosting'] === 'approve', 'propose' => true,
            'blocked' => McpServers::patterns((string) $s['client_ai_blocked'])];
    }

    private static function saveSteps($msg, array $data, array $steps): void
    {
        $data['steps'] = $steps;
        Capsule::table(self::MESSAGES)->where('id', $msg->id)->update(['data_json' => json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)]);
    }

    // ── A person ────────────────────────────────────────────────────────────────

    /** Opens a support ticket for the customer with the chat so far ($auto: at the limit of failed changes). Returns ok, message, tid, id. */
    public static function ticket(array $who, $chat, bool $auto = false): array
    {
        $why = self::stopped($chat); // 6.10.59: a chat that goes no further reaches staff as an escalation
        $note = $why === '' ? '' : ' Your team takes over: ' . ($why === 'failed' ? self::failed((int) $chat->id) . ' approved changes did not work.' : 'the AI credit for one chat is used.');
        if ($open = self::chatTicket((int) $chat->id)) {
            if ($auto && $open['id'] > 0) { // the customer opened it earlier: now staff must take over
                AccountProposals::send('AddTicketNote', ['ticketid' => $open['id'], 'markdown' => true, 'message' => 'Sahdev:' . $note]);
                AutopilotProcessor::escalateNew($open['id']);
            }

            return ['ok' => false, 'message' => 'A ticket was already opened for this chat: #' . $open['tid'] . '.', 'tid' => $open['tid']];
        }
        $body = self::handover($who, $chat);
        $dept = 0;
        try {
            $dept = (int) Capsule::table('tblsahdevcli_settings')->value('client_chat_department_id');
            if ($dept < 1) {
                $dept = (int) Capsule::table('tblticketdepartments')->where('hidden', '')->orderBy('order')->value('id');
            }
        } catch (\Throwable $e) {
            // localAPI says what is wrong
        }
        $r = AccountProposals::send('OpenTicket', ['clientid' => (int) $who['client_id'], 'deptid' => $dept, 'subject' => mb_strimwidth('AI assistant: ' . $chat->title, 0, 120, '…'),
            'message' => $body, 'markdown' => true, 'priority' => 'Medium']);
        if (($r['result'] ?? '') !== 'success') {
            return ['ok' => false, 'message' => 'Could not open a ticket: ' . (string) ($r['message'] ?? 'please try again.')];
        }
        // Staff only: where the whole chat is, with the work the assistant did.
        AccountProposals::send('AddTicketNote', ['ticketid' => (int) $r['id'], 'markdown' => true,
            'message' => 'Sahdev:' . $note . ' The full chat with the AI assistant, with every check it ran and each step\'s state, is in WHMCS > Addons > Sahdev > '
                . 'Customer AI Assistant > Chats: addonmodules.php?module=sahdevcloud&action=client_ai&tab=chats&chat=' . (int) $chat->id]);
        if ($why !== '') {
            AutopilotProcessor::escalateNew((int) $r['id']);
        }
        self::add((int) $chat->id, 'note', 'Ticket #' . $r['tid'] . ' opened. Our team will reply there.', ['ticket' => (int) $r['id'], 'tid' => (string) $r['tid']]);

        return ['ok' => true, 'message' => 'Ticket #' . $r['tid'] . ' opened.', 'tid' => (string) $r['tid'], 'id' => (int) $r['id']];
    }

    /**
     * 6.10.1: the ticket a person reads first: a short summary from Sahdev Cloud (what the customer needs, the account,
     * what was checked, changes and their state, what is open), then the chat, cleaned up for reading.
     */
    public static function handover(array $who, $chat): string
    {
        $rows = Capsule::table(self::MESSAGES)->where('chat_id', $chat->id)->whereIn('role', ['user', 'assistant', 'note'])->orderBy('id', 'desc')->limit(30)->get()->reverse();
        $convo = [];
        $transcript = [];
        foreach ($rows as $m) {
            $text = FixAgent::redact(trim((string) preg_replace('/^[ \t*_]*Next[ \t*_]*:.*$/mi', '', (string) $m->text)));
            $time = date('Y-m-d H:i', (int) $m->created_at);
            $convo[] = ['admin' => $m->role !== 'user', 'date' => $time, 'message' => mb_substr($text, 0, 3000)];
            if ($m->role === 'note') {
                $transcript[] = '> ' . str_replace("\n", "\n> ", mb_strimwidth($text, 0, 600, '…'));
                continue;
            }
            $part = '**' . ($m->role === 'user' ? 'Customer' : 'AI assistant') . '** · ' . $time . "\n\n" . mb_strimwidth($text, 0, 2000, '…');
            $data = json_decode((string) $m->data_json, true);
            foreach ((array) ($data['steps'] ?? []) as $st) {
                $state = ['new' => 'waiting', 'applied' => 'done', 'declined' => 'declined', 'failed' => 'did not work', 'refused' => 'not run'][$st['state'] ?? 'new'] ?? (string) ($st['state'] ?? '');
                $part .= "\n- [" . (($st['state'] ?? '') === 'applied' ? 'x' : ' ') . '] Step: ' . (string) ($st['title'] ?? '') . ' (' . $state . ')';
            }
            $pics = count((array) ($data['images'] ?? []));
            if ($pics > 0) {
                $part .= "\n\n_(" . $pics . ' picture' . ($pics > 1 ? 's' : '') . ' added in the chat)_';
            }
            $transcript[] = $part;
        }
        $summary = '';
        try {
            $cloud = Cloud\CloudProvider::current();
            if ($cloud && $convo) {
                $summary = trim((string) ($cloud->summarize(['purpose' => 'handover', 'subject' => (string) $chat->title, 'client_name' => (string) $who['name'],
                    'messages' => $convo])['summary'] ?? ''));
            }
        } catch (\Throwable $e) {
            ModuleLogger::warning('client_ai', 'Hand-over summary failed: ' . $e->getMessage());
        }
        $service = '';
        if ((int) $chat->service_id > 0) {
            $svc = Capsule::table('tblhosting as h')->leftJoin('tblproducts as p', 'p.id', '=', 'h.packageid')->where('h.id', (int) $chat->service_id)->first(['h.domain', 'p.name as product']);
            $service = $svc ? trim((string) $svc->domain . ' (' . (string) $svc->product . ')') : '';
        }

        return $who['name'] . " asked for a person while chatting with our AI assistant.\n\n"
            . ($summary !== '' ? "## Summary\n\n" . $summary . "\n\n" : '')
            . ($service !== '' ? '**Hosting service:** ' . $service . "\n\n" : '')
            . "## The chat\n\n" . implode("\n\n---\n\n", $transcript);
    }

    // ── Chat memory (6.10.4) ────────────────────────────────────────────────────

    /**
     * Up to which message the chat's memory should reach now, or 0: once a chat has more than MEMORY_AFTER messages,
     * all but the newest MEMORY_KEEP, when MEMORY_EVERY of those are not in the memory yet.
     */
    public static function memoryDue($chat): int
    {
        $ids = Capsule::table(self::MESSAGES)->where('chat_id', $chat->id)->whereIn('role', ['user', 'assistant', 'note'])
            ->orderBy('id', 'desc')->limit(400)->pluck('id')->all();
        if (count($ids) <= self::MEMORY_AFTER) {
            return 0;
        }
        $cut = (int) $ids[self::MEMORY_KEEP];
        $upto = (int) ($chat->memory_upto ?? 0);
        $new = count(array_filter($ids, function ($id) use ($cut, $upto) { return (int) $id <= $cut && (int) $id > $upto; }));

        return $new >= self::MEMORY_EVERY ? $cut : 0;
    }

    /** What Cloud reads to write the memory: the earlier memory first, then the messages after it up to $upto (redacted). */
    public static function memoryInput($chat, int $upto): array
    {
        // shortcut: only the newest MEMORY_INPUT uncovered messages are read; a chat that grew past that between updates loses the middle.
        $rows = Capsule::table(self::MESSAGES)->where('chat_id', $chat->id)->whereIn('role', ['user', 'assistant', 'note'])
            ->where('id', '>', (int) ($chat->memory_upto ?? 0))->where('id', '<=', $upto)->orderBy('id', 'desc')->limit(self::MEMORY_INPUT)->get()->reverse();
        $out = [];
        if (trim((string) ($chat->memory ?? '')) !== '') {
            $out[] = ['admin' => false, 'date' => date('Y-m-d H:i', self::now()), 'message' => '[EARLIER MEMORY] ' . (string) $chat->memory];
        }
        foreach ($rows as $m) {
            $text = FixAgent::redact(trim((string) preg_replace('/^[ \t*_]*Next[ \t*_]*:.*$/mi', '', (string) $m->text)));
            $data = json_decode((string) $m->data_json, true);
            foreach ((array) ($data['steps'] ?? []) as $st) {
                $text .= "\n[Step \"" . ($st['title'] ?? '') . '": ' . ($st['state'] ?? 'new') . ']';
            }
            if (!empty($data['images'])) {
                $text .= "\n[" . count((array) $data['images']) . ' picture(s) added]';
            }
            $out[] = ['admin' => $m->role !== 'user', 'date' => date('Y-m-d H:i', (int) $m->created_at), 'message' => mb_substr($m->role === 'note' ? '[' . $text . ']' : $text, 0, 3000)];
        }

        return $out;
    }

    /**
     * Brings the memory up to date now when due (the customer waits for an answer; the cost counts as theirs).
     *
     * @return array [memory text, last message it covers] ('' and 0 when the chat has none)
     */
    public static function remember(array $who, $chat): array
    {
        $upto = self::memoryDue($chat);
        if ($upto > 0) {
            try {
                $cloud = Cloud\CloudProvider::current();
                if ($cloud) {
                    $res = $cloud->summarize(['purpose' => 'chat_memory', 'subject' => mb_substr((string) $chat->title, 0, 300), 'client_name' => (string) $who['name'],
                        'messages' => self::memoryInput($chat, $upto)]);
                    $memory = mb_substr(trim((string) ($res['summary'] ?? '')), 0, self::MEMORY_CHARS);
                    if ($memory !== '') {
                        Capsule::table(self::CHATS)->where('id', $chat->id)->update(['memory' => $memory, 'memory_upto' => $upto]);
                        $chat->memory = $memory;
                        $chat->memory_upto = $upto;
                    }
                    self::spend((int) $who['client_id'], (int) $chat->id, (float) ($res['credits'] ?? 0));
                }
            } catch (\Throwable $e) {
                ModuleLogger::warning('client_ai', 'Chat memory not updated: ' . $e->getMessage());
            }
        }
        $memory = trim((string) ($chat->memory ?? ''));

        return [$memory, $memory !== '' ? (int) ($chat->memory_upto ?? 0) : 0];
    }

    /**
     * Cron: collects the memories Cloud wrote without hurry, then sends those of chats quiet for 10 minutes
     * (Cloud runs them in a batch at half price on Claude). Returns how many were sent.
     */
    public static function memories(int $max = 30): int
    {
        try {
            $cloud = Cloud\CloudProvider::current();
            if (!$cloud || !Capsule::schema()->hasColumn(self::CHATS, 'memory_ref')) {
                return 0;
            }
            if (Capsule::table(self::CHATS)->where('memory_ref', '>', 0)->exists()) {
                foreach ($cloud->batchCollect() as $item) {
                    if (!preg_match('/^chat:(\d+):(\d+)$/D', (string) ($item['ref'] ?? ''), $m)) {
                        continue;
                    }
                    $chat = Capsule::table(self::CHATS)->where('id', (int) $m[1])->first();
                    if (!$chat) {
                        continue;
                    }
                    $set = (int) $chat->memory_ref <= (int) $m[2] ? ['memory_ref' => 0] : [];
                    $memory = mb_substr(trim((string) ($item['summary'] ?? '')), 0, self::MEMORY_CHARS);
                    if (($item['status'] ?? '') === 'done' && $memory !== '' && (int) $m[2] > (int) $chat->memory_upto) {
                        $set += ['memory' => $memory, 'memory_upto' => (int) $m[2]];
                    }
                    if ($set) {
                        Capsule::table(self::CHATS)->where('id', $chat->id)->update($set);
                    }
                }
            }
            $items = [];
            $refs = [];
            $rows = Capsule::table(self::CHATS)->where('status', 'active')->where('updated_at', '<', self::now() - 600)->where('updated_at', '>', self::now() - 3 * 86400)
                ->where('busy_until', '<=', self::now())->orderBy('updated_at', 'desc')->limit(60)->get();
            foreach ($rows as $chat) {
                if (count($items) >= $max) {
                    break;
                }
                $upto = self::memoryDue($chat);
                if ($upto > 0 && $upto > (int) $chat->memory_ref) {
                    $items[] = ['ref' => 'chat:' . $chat->id . ':' . $upto, 'purpose' => 'chat_memory',
                        'context' => ['subject' => mb_substr((string) $chat->title, 0, 300), 'messages' => self::memoryInput($chat, $upto)]];
                    $refs[(int) $chat->id] = $upto;
                }
            }
            if ($items && $cloud->batchQueue($items) > 0) {
                foreach ($refs as $id => $upto) {
                    Capsule::table(self::CHATS)->where('id', $id)->update(['memory_ref' => $upto]);
                }
            }

            return count($items);
        } catch (\Throwable $e) {
            ModuleLogger::warning('client_ai', 'Chat memories not sent: ' . $e->getMessage());

            return 0;
        }
    }

    // ── Staff ───────────────────────────────────────────────────────────────────

    /** Every client's chats for the admin page, newest first, deleted ones too. */
    public static function staffChats(string $q = '', string $status = '', int $page = 1, int $per = 50, int $clientId = 0): array
    {
        try {
            $rows = Capsule::table(self::CHATS . ' as c')->leftJoin('tblclients as cl', 'cl.id', '=', 'c.client_id')
                ->leftJoin(self::PROJECTS . ' as p', 'p.id', '=', 'c.project_id');
            if ($clientId > 0) {
                $rows->where('c.client_id', $clientId);
            }
            if (in_array($status, ['active', 'archived', 'deleted'], true)) {
                $rows->where('c.status', $status);
            } elseif ($status === 'misuse') {
                $rows->whereNotNull('c.misuse');
            }
            if (($q = trim($q)) !== '') {
                $like = '%' . str_replace(['%', '_'], ['\%', '\_'], mb_substr($q, 0, 80)) . '%';
                $rows->where(function ($w) use ($like, $q) {
                    $w->where('c.title', 'like', $like)->orWhere('cl.firstname', 'like', $like)->orWhere('cl.lastname', 'like', $like)
                        ->orWhere('cl.email', 'like', $like)->orWhere('cl.companyname', 'like', $like);
                    if (ctype_digit($q)) {
                        $w->orWhere('c.client_id', (int) $q);
                    }
                });
            }
            $total = (clone $rows)->count();
            $list = $rows->orderBy('c.updated_at', 'desc')->offset(max(0, $page - 1) * $per)->limit($per)
                ->get(['c.*', 'cl.firstname', 'cl.lastname', 'cl.companyname', 'cl.email', 'p.name as project_name'])->all();

            return ['total' => $total, 'rows' => $list];
        } catch (\Throwable $e) {
            return ['total' => 0, 'rows' => []];
        }
    }

    /** Usage per client this month, most first. */
    public static function staffUsage(int $limit = 50): array
    {
        try {
            return Capsule::table(self::USAGE . ' as u')->leftJoin('tblclients as cl', 'cl.id', '=', 'u.client_id')
                ->where('u.day', 'like', date('Y-m-', self::now()) . '%')
                ->groupBy('u.client_id', 'cl.firstname', 'cl.lastname', 'cl.companyname')
                ->selectRaw('u.client_id, cl.firstname, cl.lastname, cl.companyname, SUM(u.messages) as messages, SUM(u.steps) as steps, SUM(u.changes) as changes, SUM(u.tokens_in) as tokens_in, SUM(u.tokens_out) as tokens_out, SUM(u.cost_micro) as cost_micro, SUM(u.tokens_cached) as tokens_cached')
                ->orderByRaw('SUM(u.messages) desc')->limit($limit)->get()->all();
        } catch (\Throwable $e) {
            return [];
        }
    }

    /** Cron: chats past the keep time go, with their messages. Returns how many. */
    public static function purge(): int
    {
        $keep = max(7, (int) self::settings()['client_ai_keep_days']);
        $before = self::now() - $keep * 86400;
        try {
            $ids = Capsule::table(self::CHATS)->where('updated_at', '<', $before)->where('busy_until', '<', self::now())->limit(500)->pluck('id')->all();
            if ($ids) {
                foreach (Capsule::table(self::CHATS)->whereIn('id', $ids)->pluck('uuid')->all() as $u) {
                    ClientAiImages::remove((string) $u);
                }
                Capsule::table(self::MESSAGES)->whereIn('chat_id', $ids)->delete();
                Capsule::table(self::CHATS)->whereIn('id', $ids)->delete();
            }
            Capsule::table(self::USAGE)->where('day', '<', min(date('Y-m-d', $before), date('Y-m-01', self::now())))->delete();

            return count($ids);
        } catch (\Throwable $e) {
            return 0;
        }
    }

    // ── Helpers ─────────────────────────────────────────────────────────────────

    /** @return int[] */
    public static function ids($csv): array
    {
        return array_values(array_filter(array_map('intval', preg_split('/[\s,]+/', (string) $csv) ?: [])));
    }

    private static function uuid(): string
    {
        $b = random_bytes(16);
        $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
        $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
    }
}
