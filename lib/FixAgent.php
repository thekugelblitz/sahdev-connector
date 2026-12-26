<?php
namespace SahdevCloud\Lib;

use WHMCS\Database\Capsule;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

/**
 * 6.9.48: the fix chat's AI. Each staff message goes to Sahdev Cloud's Copilot model (agent/copilot/step, the same
 * route and model as Ops Copilot) with the chat so far and read-only tools on the one cPanel account that holds the
 * site. The model looks at what it needs, answers the question asked and offers changes only through
 * AccountFixes::survey(), whose fixes the chat shows as cards a person applies (FixChat::apply). Nothing here changes
 * the account. Tool output is redacted before it leaves WHMCS; passwords and keys are never read out.
 */
class FixAgent
{
    /** Model rounds per staff message until Sahdev Cloud says (6.9.90: its AI limits set them); the last round answers. */
    const ROUNDS = 6;

    /** Tool calls per staff message (at least; 6.9.90: two per round when Sahdev Cloud allows more rounds). */
    const CALLS = 10;

    /** Test seam: rounds per message when no Cloud model is used (0 = ROUNDS). */
    public static $rounds = 0;

    /** Seconds one staff message may take, all rounds and reads together (the page allows 180). */
    const SECONDS = 150;

    /** Characters of one tool answer sent to the model. */
    const OUT_CHARS = 6000;

    /** Files read_file opens: settings and logs. Code and wp-config.php are not read whole (databases reads its names). */
    const READABLE = '/^(\.htaccess|\.user\.ini|php\.ini|error_log|robots\.txt|[A-Za-z0-9_.-]{1,80}\.log)$/D';

    /** Test seam: callable(array $messages, array $tools): ['content' => string, 'tool_calls' => array]. */
    public static $model = null;

    /**
     * @param array $history earlier messages of this chat, oldest first: ['role' => user|assistant, 'text' => ...]
     * @param array $site    domain, path, scope (client id or 0), found (AccountGateway::resolve with an account)
     * @return array reply, offers (AccountFixes offers), s (survey facts) or null, checked (what was read); or
     *               error (why no AI answer: the caller looks without it)
     */
    public static function reply(int $adminId, array $history, string $text, array $site): array
    {
        $stop = min(microtime(true) + self::SECONDS, (float) ($site['stop'] ?? INF));
        $model = self::$model;
        $bot = null;
        if (!$model) {
            $cloud = Cloud\CloudProvider::current();
            if (!$cloud) {
                return ['error' => 'Sahdev Cloud is not connected'];
            }
            $bot = ChatService::cloudCopilot($cloud, $adminId, []);
            $model = static function (array $messages, array $tools) use ($bot) {
                return $bot->generateChat($messages, $tools, ['temperature' => 0.3, 'max_tokens' => 1500]);
            };
        }
        // 6.9.90: Sahdev Cloud's AI limits set the rounds per message (ROUNDS until it says, or with an older Cloud).
        $rounds = static function () use ($bot) {
            return $bot && method_exists($bot, 'maxRounds') ? (int) $bot->maxRounds(self::ROUNDS) : (self::$rounds ?: self::ROUNDS);
        };
        $acct = $site['found']['acct'];
        // 6.9.81: MCP tools reach only this site's own hosting account.
        $mcpCtx = ['admin_id' => $adminId, 'services' => [(int) ($acct['service_id'] ?? 0)], 'acct' => $acct];
        // 6.9.82: on a server using MCP connectors the AI reads only through MCP, and a change becomes a step staff apply.
        $mcpOnly = !empty($site['mcp']);
        if ($mcpOnly) {
            $mcpCtx['propose'] = true;
        }
        // 6.9.58: how the site answers right now (on the account's own server): the first fact every answer starts from.
        $site['now'] = AccountTransaction::probe('https://' . $site['domain'] . ($site['path'] ?? '/'), 8);
        // 6.9.60: what Sahdev's checks found and their fix cards come with the question: shown whatever the AI reads.
        $survey = !empty($site['survey']) ? (array) $site['survey'] : null;
        $messages = [];
        foreach (array_slice($history, -12) as $h) {
            $role = ($h['role'] ?? '') === 'assistant' ? 'assistant' : 'user';
            $t = mb_strimwidth(CaseTimeline::redact((string) ($h['text'] ?? '')), 0, 3000, '…');
            if ($messages && $messages[count($messages) - 1]['role'] === $role) {
                $messages[count($messages) - 1]['content'] .= "\n\n" . $t;
            } elseif ($messages || $role === 'user') {
                $messages[] = ['role' => $role, 'content' => $t];
            }
        }
        $prior = '';
        if ($messages && $messages[count($messages) - 1]['role'] === 'user') {
            $prior = array_pop($messages)['content'] . "\n\n"; // the brief below starts a user turn: an unanswered earlier staff message joins it
        }
        $messages[] = ['role' => 'user', 'content' => $prior . self::brief($adminId, $site) . "\n\nStaff message:\n" . CaseTimeline::redact($text)];
        $out = ['reply' => '', 'offers' => $survey ? (array) $survey['offers'] : [], 's' => $survey, 'checked' => ['the site now'], 'chips' => [], 'mcp_steps' => []];
        $calls = 0;
        try {
            for ($round = 0; $round < $rounds(); $round++) {
                $last = $round >= $rounds() - 1 || microtime(true) > $stop - 20;
                $r = call_user_func($model, $messages, $last ? [] : ($mcpOnly ? McpTools::definitions('fix_chat', $mcpCtx) : array_merge(self::tools(), McpTools::definitions('fix_chat', $mcpCtx))));
                $content = trim((string) ($r['content'] ?? ''));
                $todo = $last ? [] : array_values((array) ($r['tool_calls'] ?? []));
                if (!$todo) {
                    $out['reply'] = $content;
                    break;
                }
                $messages[] = ['role' => 'assistant', 'content' => $content !== '' ? $content : null, 'tool_calls' => $todo];
                foreach ($todo as $i => $tc) {
                    $name = (string) ($tc['function']['name'] ?? '');
                    $args = $tc['function']['arguments'] ?? '{}';
                    $args = is_array($args) ? $args : json_decode((string) $args, true);
                    if (++$calls > max(self::CALLS, 2 * $rounds())) {
                        $result = 'Tool limit reached: answer with what you have.';
                    } elseif (!is_array($args)) {
                        $result = 'The arguments must be a JSON object.';
                    } elseif (McpTools::handles($name)) {
                        // 6.9.80: a hosting panel connected in Sahdev Cloud (MCP connectors), when the switches allow.
                        $result = McpTools::run('fix_chat', $name, $args, McpTools::by('fix_chat', $adminId), $mcpCtx);
                        if (!empty($result['proposal'])) {
                            // 6.9.93: a model sent the same steps twice and staff saw four cards for two steps.
                            $same = array_keys(array_filter($out['mcp_steps'], static function ($p) use ($result) {
                                return $p['tool'] === $result['proposal']['tool'] && $p['arguments'] == $result['proposal']['arguments'];
                            }));
                            if ($same) {
                                $result = ['success' => true, 'proposed' => true, 'note' => 'Already proposed as step ' . ($same[0] + 1) . ': do not propose it again and do not mention it twice.'];
                            } else {
                                $out['mcp_steps'][] = $result['proposal'];
                            }
                        } elseif (!empty($result['success'])) {
                            $out['checked'][] = (string) ($args['tool'] ?? 'MCP search');
                        }
                    } elseif ($mcpOnly) {
                        $result = 'Use ' . McpTools::FIND . ' and ' . McpTools::CALL . ' on this account.';
                    } else {
                        $result = self::run($name, $args, $site, $acct, $out, min($stop, microtime(true) + 30));
                    }
                    $messages[] = ['role' => 'tool', 'tool_call_id' => (string) ($tc['id'] ?? 'call_' . $calls), 'name' => $name,
                        'content' => mb_strimwidth(self::redact(is_string($result) ? $result : json_encode($result)), 0, self::OUT_CHARS, '…')];
                }
            }
        } catch (\Throwable $e) {
            return ['error' => mb_strimwidth($e->getMessage(), 0, 160, '…')];
        }
        $next = self::nextLine($out['reply']);
        $out['reply'] = $next['reply'];
        $out['chips'] = $next['chips'];
        if ($out['reply'] === '') {
            return ['error' => 'the AI gave no answer'];
        }

        return $out;
    }

    /** What the model is told about this chat: the live state of the site, where it is hosted, and this chat's changes. */
    private static function brief(int $adminId, array $site): string
    {
        $acct = $site['found']['acct'];
        $server = trim((string) (($acct['hostname'] ?? '') ?: ($acct['ipaddress'] ?? '')));
        $others = AccountGateway::othersText($acct);
        $card = (array) ($site['dns'] ?? []);
        $a = (array) ($card['a'] ?? []);
        if (!$a && (string) ($site['found']['dns'] ?? '') !== '') {
            $a = [(string) $site['found']['dns']];
        }
        $ns = (array) ($card['ns'] ?? []);
        $ip = AccountTransaction::ipOf($acct);
        $now = (array) ($site['now'] ?? []);
        $changes = trim((string) ($site['changes'] ?? ''));
        $where = 'The site is on cPanel account ' . $acct['cp_user'] . ' on server ' . $server . ($ip !== '' && $ip !== $server ? ' (' . $ip . ')' : '')
            . ((string) ($acct['reseller'] ?? '') === '' ? ((int) $acct['client_id'] > 0 ? ', client #' . (int) $acct['client_id'] : '') . ', service #' . (int) $acct['service_id'] : '') . '.'
            . (!empty($acct['chosen']) ? ' Staff chose this account for this chat.' : '')
            . ((string) ($acct['reseller'] ?? '') !== '' ? ' This is a reseller\'s sub-account: WHMCS has no service of its own for ' . $acct['cp_user'] . '; it was created by reseller account '
                . $acct['reseller'] . ' (service #' . (int) $acct['service_id'] . ', client #' . (int) $acct['client_id'] . '), which WHMCS bills. Say so when you name the account.' : '')
            . ($others !== '' ? ' ' . $others : '') . "\n"
            . 'Public DNS: ' . ($a ? 'A ' . implode(', ', $a) : 'no A record found') . ($ns ? '; name servers ' . implode(', ', $ns) : '') . '.'
            . ($a && $ip !== '' && !in_array($ip, $a, true) ? ' The DNS does not point to this account\'s server, so visitors may see another copy of the site: say so.' : '')
            . "\n";

        return "You are Sahdev, the hosting engineer inside this company's WHMCS, in a chat with "
            . AccountProposals::adminActor($adminId) . ' about the website ' . $site['domain'] . ($site['path'] !== '/' ? $site['path'] : '') . ".\n"
            . $where
            . ($now ? 'Checked just now on the account\'s server: the site ' . ((int) ($now['score'] ?? 0) === 0 ? 'gives no answer' : 'answers with ' . $now['note']) . ".\n" : '')
            . ($changes !== '' ? "Changes made in this chat (their state now; only these exist):\n" . $changes . "\n" : '')
            . self::checksText((array) ($site['survey'] ?? []))
            . (!empty($site['mcp']) ? self::mcpHowTo((int) $acct['service_id']) : self::howTo());
    }

    /** 6.9.82: how to work on a server that uses MCP connectors: read through MCP, changes as steps staff apply. */
    private static function mcpHowTo(int $serviceId): string
    {
        return "How to work:\n"
            . "- You read and change this account only through " . McpTools::FIND . " and " . McpTools::CALL . " (service_id {$serviceId}). Search with a few words of what you need, for example: error log, list files, php version, databases, ssl, email accounts. Then call the tool you found.\n"
            // 6.9.92: a model that searched with the wrong words said it had no tool to read files, and stopped.
            . "- These reads need no search; call them with " . McpTools::CALL . " directly: cpanel_fileman_list_files {dir} lists a folder; cpanel_fileman_get_file_content {dir, file} reads any file, such as the page's script, an error_log file in the site's folder or .htaccess; cpanel_stats_get_site_errors {domain, maxlines} shows the web server's error lines; cpanel_lang_php_php_get_vhost_versions shows the PHP version of each site. Paths start at the account's home folder, for example public_html/shop.\n"
            . "- For a page that fails: list its folder, read its script and the error_log file next to it, then decide.\n"
            . "- Every read is live. Read before you answer and read only what this message needs. Never guess what the server has; never invent file contents, database names or log lines.\n"
            . "- Follow the evidence: when one read raises a question, read the next thing that answers it, then name the cause in one or two plain sentences and the next step.\n"
            . "- To change something, call " . McpTools::CALL . " with the change tool, its inputs and a short summary. It does not run: Sahdev shows it under your answer as a step with an Apply button, and staff decide. Several changes: call them in the order to apply them. Never say you changed something.\n"
            // 6.9.91: models asked "shall I prepare it?" and the staff member saw no step to apply.
            . "- When you have found the cause and a change on this account fixes it, propose that change as a step in this same answer: do not ask whether to prepare it, staff still decide with Apply. More than one way to fix it: propose the safest one (for a file, a copy or rename before an overwrite) and name the others in words. Propose nothing when the cause is unclear or the fix is not on this account.\n"
            // 6.9.93: a model said an overwrite "cannot be rolled back" while its step card offered Undo for 48 hours.
            . "- Propose each change once. Do not say whether a step can be undone: its card under your answer shows that. When a step depends on an earlier one (a backup before an overwrite), say so in one line.\n"
            . "- Say only what your reads in this chat showed; when you did not read something, do not describe it.\n"
            . "- When no tool fits, give exact steps a person can do in cPanel or WHM.\n"
            . "- Passwords and keys are never shown to you; do not ask for them.\n"
            . "- Keep it short: plain words, lists with \"- \", bold with **. No tables.\n"
            . "- End with one line \"Next: \" and two or three short things the staff member may ask next, separated by \" | \".";
    }

    /** How to work with Sahdev's own reads and fix cards (servers not using MCP connectors). */
    private static function howTo(): string
    {
        return "How to work:\n"
            . "- Every tool reads the live account now. Read before you answer, and read only what this message needs: earlier answers in this chat may be out of date, so read again what you rely on. Never guess what the server has; never invent file contents, database names or log lines.\n"
            . "- Choose the reads from the symptom:\n"
            . "  - no answer: check_site, then compare the DNS with the server above; then error_log.\n"
            . "  - 403 or an empty folder page: list_files of the site's folder (a missing or renamed start page such as index.php), read_file .htaccess (deny lines), then find_fixes.\n"
            . "  - 404 on inner pages: read_file .htaccess (rewrite rules), then find_fixes.\n"
            . "  - 500, 503 or a blank page: error_log first, then read_file .htaccess or .user.ini, then find_fixes (PHP version and settings, Node app).\n"
            . "  - database connection error: databases, then find_fixes.\n"
            . "  - certificate or https: find_fixes (certificate check, HTTPS redirect).\n"
            . "  - a PHP error that names a file and line: read_lines on that file and line; wordpress for the plugin and its version.\n"
            . "  - not clear: look once, then follow what it shows.\n"
            . "- Answer the staff member's latest message directly. Do not repeat what this chat already said; say what is new.\n"
            . "- Follow the evidence: when one read raises a question, read the next thing that answers it, then name the cause in one or two plain sentences and the next step.\n"
            . "- Several problems: list them in the order to fix them (database before the start page), and call find_fixes so each gets its card; Sahdev numbers the cards as steps.\n"
            . "- Sahdev changes the account only through fix cards. Call find_fixes when a fix may exist: each fix it returns is shown under your answer with an Apply button, and most can be undone for 48 hours. Never say you changed something.\n"
            . "- When no fix card fits, give exact steps a person can do in cPanel or WHM.\n"
            . "- Passwords and keys are never shown to you; do not ask for them.\n"
            . "- Keep it short: plain words, lists with \"- \", bold with **. No tables.\n"
            . "- End with one line \"Next: \" and two or three short things the staff member may ask next, separated by \" | \" (for example: Next: Show the newest error lines | Check the database settings).";
    }

    /** 6.9.60: what Sahdev's checks found and the fix cards already shown, for the brief. */
    private static function checksText(array $s): string
    {
        if (!$s) {
            return '';
        }
        $cards = [];
        foreach ((array) ($s['offers'] ?? []) as $o) {
            $cards[] = '- ' . $o['title'] . (!empty($o['one_way']) ? ' (cannot be undone)' : ' (undo for 48 hours)');
        }

        return "Sahdev's own checks read the site just now and found (start from these; read more only to confirm one or when they do not explain the symptom):\n"
            . (!empty($s['findings']) ? FixRules::text((array) $s['findings']) : '- nothing they know') . "\n"
            . ($cards ? "Fix cards already shown under your answer:\n" . implode("\n", $cards) . "\n" : '')
            . (empty($s['ready']) ? "This server has not passed \"Test this server\", so no fix can be applied there yet.\n" : '');
    }

    /** 6.9.58: the "Next: a | b" line at the end of an answer, as suggestions; the answer without it. */
    public static function nextLine(string $reply): array
    {
        $chips = [];
        if (preg_match('/\n[ \t*_]*Next[ \t*_]*:[ \t*_]*([^\n]+)[ \t]*$/i', "\n" . rtrim($reply), $m, PREG_OFFSET_CAPTURE)) {
            foreach (explode('|', $m[1][0]) as $c) {
                $c = trim($c, " \t*_\"'`.");
                if ($c !== '') {
                    $chips[] = $c;
                }
            }
            $reply = rtrim(substr("\n" . rtrim($reply), 0, $m[0][1]));
            $reply = ltrim($reply, "\n");
        }

        return ['reply' => $reply, 'chips' => array_slice($chips, 0, 4)];
    }

    private static function tools(): array
    {
        $tool = static function (string $name, string $what, array $props = [], array $required = []) {
            return ['type' => 'function', 'function' => ['name' => $name, 'description' => $what,
                // No empty properties or required: Cloud decodes JSON to arrays, and an empty object comes back as [],
                // which models refuse ("Invalid schema ... is not of type 'object'", 2026-12-09).
                'parameters' => ['type' => 'object'] + ($props ? ['properties' => $props] : []) + ($required ? ['required' => $required] : [])]];
        };
        $str = static function (string $what) { return ['type' => 'string', 'description' => $what]; };

        return [
            $tool('look', 'The standard first look at the site: how it answers, its PHP, certificate, .htaccess, recent error lines and its database settings. Slow (up to 30 seconds): use it once, at the start.'),
            $tool('check_site', 'Fetch one page of the site now and say how it answers (status code, error text on the page).', ['path' => $str('Path such as / or /shop/')]),
            $tool('databases', 'The account\'s MySQL databases with the users that have rights on each, and what the site\'s wp-config.php asks for (database, user, host; never the password), with the account\'s copy when the names differ (cPanel puts the account name in front).'),
            $tool('error_log', 'The newest lines of an error_log file (the site\'s folder by default) and the web server\'s error lines for this site.', ['dir' => $str('Folder inside the account, for example /home/user/public_html/wp-admin; empty for the site\'s folder')]),
            $tool('list_files', 'The files and folders of one folder inside the account, with size, permissions and change time.', ['dir' => $str('Folder inside the account; empty for the site\'s folder')]),
            $tool('read_file', 'Read a settings or log file inside the account: .htaccess, .user.ini, php.ini, error_log, robots.txt or a .log file. Secrets are hidden.', ['dir' => $str('Folder inside the account; empty for the site\'s folder'), 'file' => $str('File name')], ['file']),
            $tool('find_fixes', 'Read the site again and list the fixes Sahdev can apply now (PHP version and settings, HTTPS redirect, .htaccess lines, Node apps, certificate check, database repair, WordPress database names after a move, the database user\'s password, a missing start page such as a renamed index.php, a broken WordPress plugin or drop-in, WordPress memory and address). Call it again after a fix: one fix often uncovers the next. Each is shown to the staff member as a card.', ['path' => $str('Page to check before and after a fix; default /')]),
            // 6.9.60
            $tool('read_lines', 'Up to 60 lines of a code or text file inside the account around one line, for example the file and line an error names. Never wp-config.php, .env or key files; secrets are hidden.', ['path' => $str('Full path of the file, for example /home/user/public_html/wp-content/plugins/x/x.php'), 'line' => ['type' => 'integer', 'description' => 'Line number to center on; 1 for the start']], ['path']),
            $tool('wordpress', 'The site\'s WordPress: its version, and each plugin folder with its name and version (from the plugins\' headers).'),
            $tool('disk', 'The account\'s disk space and number of files, used and allowed.'),
        ];
    }

    /** One tool call; read-only. */
    public static function run(string $name, array $args, array $site, array $acct, array &$out, float $stop)
    {
        $out['checked'][] = $name;
        $home = rtrim((string) ($acct['homedir'] ?? ''), '/');
        $docroot = rtrim((string) ($site['found']['domain']['documentroot'] ?? ''), '/');
        $docroot = $home !== '' && strpos($docroot . '/', $home . '/') === 0 ? $docroot : '';
        $dir = rtrim(trim((string) ($args['dir'] ?? '')), '/');
        $dir = $dir === '' ? $docroot : $dir;
        $inside = $home !== '' && $dir !== '' && strpos($dir . '/', $home . '/') === 0 && !preg_match('~(^|/)\.\.?(/|$)|[\0\r\n]~', $dir) && strlen($dir) <= 1024;
        $path = preg_match('~^/[^\s#]{0,200}$~D', (string) ($args['path'] ?? '')) ? (string) $args['path'] : $site['path'];
        switch ($name) {
            case 'look':
                $looked = AccountOps::bundle($site['domain'], (int) $site['scope'], 'web', $stop, null, $acct);
                $lines = [];
                foreach ($looked['checks'] as $c) {
                    if (!in_array($c['tool'], ['account_domain', 'account_copies'], true)) $lines[] = '- ' . $c['evidence'];
                }

                return $lines ? implode("\n", $lines) : ($looked['note'] ?: 'The look found nothing to report.');
            case 'check_site':
                $a = AccountTransaction::probe('https://' . $site['domain'] . $path, 10);

                return 'https://' . $site['domain'] . $path . ' answers with ' . $a['note'] . '.';
            case 'databases':
                $r = AccountGateway::uapi($acct, 'Mysql', 'list_databases', [], $stop);
                if (!$r['ok']) return 'cPanel did not list the databases: ' . $r['error'];
                $rows = (array) $r['data'];
                $cfg = $docroot !== '' ? AccountGateway::fileGet($acct, $docroot, 'wp-config.php', $stop) : ['ok' => false];
                $w = $cfg['ok'] ? AccountOps::wpDb((string) $cfg['bytes'], $rows, (string) $acct['cp_user']) : null;
                if ($w) return implode("\n", $w['lines']) . (strpos(implode(' ', $w['lines']), 'Its databases:') === false ? "\nThe account's databases: " . self::dbList($rows) : '');

                return ($docroot !== '' ? 'The site\'s folder has no wp-config.php that names a database. ' : '') . 'The account\'s databases: ' . self::dbList($rows);
            case 'error_log':
                if (!$inside) return 'That folder is not inside the account.';
                $failed = [];
                $log = AccountFixes::tail($acct, $dir, 'error_log', $stop, $failed);
                $log = $log !== '' ? 'Newest lines of ' . $dir . "/error_log:\n" . implode("\n", array_slice(explode("\n", $log), -40))
                    : ($failed ? implode('; ', $failed) : 'No ' . $dir . '/error_log changed in the last day.');
                $r = AccountGateway::uapi($acct, 'Stats', 'get_site_errors', ['domain' => $site['domain'], 'log' => 'error', 'maxlines' => AccountOps::ERROR_LINES], $stop, AccountGateway::logSeconds($stop));
                $mine = $r['ok'] ? AccountOps::ofSite($r['data'], array_filter([$site['domain'], (string) ($site['found']['domain']['servername'] ?? '')]))[0] : [];
                $web = [];
                foreach (array_slice($mine, 0, 25) as $e) {
                    $web[] = is_array($e) ? (string) ($e['entry'] ?? '') : (string) $e;
                }

                return $log . "\n\nWeb server error lines for this site (newest first):\n" . ($web ? implode("\n", $web) : ($r['ok'] ? 'none' : $r['error']));
            case 'list_files':
                if (!$inside) return 'That folder is not inside the account.';
                $r = AccountGateway::uapi($acct, 'Fileman', 'list_files', ['dir' => $dir, 'show_hidden' => 1], $stop);
                if (!$r['ok']) return 'cPanel did not list ' . $dir . ': ' . $r['error'];
                $list = (array) $r['data'];
                $entries = isset($list['files']) || isset($list['dirs']) ? array_merge((array) ($list['dirs'] ?? []), (array) ($list['files'] ?? [])) : $list;
                $lines = [];
                foreach (array_slice($entries, 0, 80) as $e) {
                    if (!is_array($e) || !isset($e['file'])) continue;
                    $lines[] = (($e['type'] ?? '') === 'dir' ? 'folder ' : 'file ') . $e['file'] . ' ' . ($e['nicemode'] ?? '') . ' ' . (int) ($e['size'] ?? 0) . ' bytes'
                        . (!empty($e['mtime']) ? ' changed ' . gmdate('Y-m-d H:i', (int) $e['mtime']) . ' UTC' : '');
                }

                return $dir . ":\n" . ($lines ? implode("\n", $lines) : 'empty') . (count($entries) > 80 ? "\n(and " . (count($entries) - 80) . ' more)' : '');
            case 'read_file':
                $file = (string) ($args['file'] ?? '');
                if (!$inside || !preg_match(self::READABLE, $file)) return 'Sahdev reads only .htaccess, .user.ini, php.ini, error_log, robots.txt and .log files inside the account.';
                $f = AccountGateway::fileGet($acct, $dir, $file, $stop);
                if (!$f['ok']) return $dir . '/' . $file . ' could not be read: ' . $f['error'];

                return $dir . '/' . $file . ":\n" . implode("\n", array_slice(preg_split('/\r?\n/', (string) $f['bytes']), -150));
            case 'find_fixes':
                // 6.9.60: the survey made for this message, for the same page (nothing changes the account while the AI reads).
                $s = !empty($site['survey']) && $path === $site['path'] ? $site['survey'] : AccountFixes::survey($site['domain'], $path, (int) $site['scope']);
                if (!empty($s['error'])) return 'Looking for fixes did not work: ' . $s['error'];
                $out['s'] = $s;
                $out['offers'] = (array) $s['offers'];
                $lines = [];
                foreach ($out['offers'] as $o) {
                    $lines[] = '- ' . $o['title'] . ': ' . $o['why'] . (!empty($o['one_way']) ? ' (cannot be undone)' : ' (undo for 48 hours)');
                }

                return ($s['ready'] ? '' : "This server has not passed \"Test this server\", so no fix can be applied there yet.\n")
                    . ($lines ? "Fixes shown as cards:\n" . implode("\n", $lines) : 'Sahdev has no fix for what the site shows now.')
                    . (!empty($s['failed']) ? "\nReads that did not answer: " . implode('; ', array_slice((array) $s['failed'], 0, 3)) : '');
        }

        // 6.9.60: code around a line, the WordPress install, and the disk.
        if ($name === 'read_lines') {
            $full = (string) ($args['path'] ?? '');
            $dir = dirname($full);
            $file = basename($full);
            if ($home === '' || strpos($dir . '/', $home . '/') !== 0 || preg_match('~(^|/)\.\.?(/|$)|[\0\r\n]~', $full) || strlen($full) > 1024 || !preg_match('/^[A-Za-z0-9_.-]{1,120}$/D', $file)
                || preg_match(self::SECRET_FILES, $file)) {
                return 'Sahdev reads code and text files inside the account only, and never wp-config.php, .env, key or password files.';
            }
            $f = AccountGateway::fileGet($acct, $dir, $file, $stop);
            if (!$f['ok']) return $full . ' could not be read: ' . $f['error'];
            // A private key under a name the list above does not know (deploy_key, backup_rsa): told by what is in it.
            if (strpos((string) $f['bytes'], 'PRIVATE KEY-----') !== false) return 'Sahdev reads code and text files inside the account only, and never wp-config.php, .env, key or password files.';
            $all = preg_split('/\r?\n/', (string) $f['bytes']);
            $at = max(1, min(count($all), (int) ($args['line'] ?? 1)));
            $from = max(1, $at - 30);
            $lines = [];
            foreach (array_slice($all, $from - 1, 60) as $i => $l) {
                $lines[] = ($from + $i) . ': ' . mb_strimwidth($l, 0, 300, '…');
            }

            return $full . ' (' . count($all) . " lines):\n" . implode("\n", $lines);
        }
        if ($name === 'wordpress') {
            if ($docroot === '') return 'The site has no folder inside the account.';
            $v = AccountGateway::fileGet($acct, $docroot . '/wp-includes', 'version.php', $stop);
            $lines = [$v['ok'] && preg_match('/\$wp_version\s*=\s*[\'"]([0-9.]{1,20})[\'"]/', (string) $v['bytes'], $m) ? 'WordPress ' . $m[1] : 'No WordPress version file in ' . $docroot . '/wp-includes.'];
            $r = AccountGateway::uapi($acct, 'Fileman', 'list_files', ['dir' => $docroot . '/wp-content/plugins', 'show_hidden' => 1], $stop);
            $names = $r['ok'] ? AccountGateway::listNames($r['data']) : null;
            foreach (array_slice((array) $names, 0, 25) as $slug) {
                if (!preg_match('/^[A-Za-z0-9._-]{1,80}$/D', $slug) || $slug === 'index.php' || microtime(true) + 2 > $stop) continue; // index.php is WordPress's blank guard file
                $loose = substr($slug, -4) === '.php'; // a single-file plugin such as hello.php
                $dir = $docroot . '/wp-content/plugins' . ($loose ? '' : '/' . $slug);
                $h = AccountGateway::fileGet($acct, $dir, $loose ? $slug : $slug . '.php', min($stop, microtime(true) + 3));
                $head = $h['ok'] ? substr((string) $h['bytes'], 0, 8192) : '';
                if (!$loose && stripos($head, 'Plugin Name:') === false) { // the main file is not <folder>.php: look in the folder for the file with the header
                    $l = AccountGateway::uapi($acct, 'Fileman', 'list_files', ['dir' => $dir, 'show_hidden' => 1], $stop);
                    foreach (array_slice((array) ($l['ok'] ? AccountGateway::listNames($l['data'], true) : []), 0, 5) as $f) {
                        if (!preg_match('/^[A-Za-z0-9._-]{1,80}\.php$/D', $f) || microtime(true) + 2 > $stop) continue;
                        $h = AccountGateway::fileGet($acct, $dir, $f, min($stop, microtime(true) + 3));
                        if ($h['ok'] && stripos((string) $h['bytes'], 'Plugin Name:') !== false) { $head = substr((string) $h['bytes'], 0, 8192); break; }
                    }
                }
                $lines[] = '- plugins/' . $slug . (preg_match('/Plugin Name:\s*([^\r\n]{1,80})/i', $head, $n) ? ': ' . trim($n[1]) : '')
                    . (preg_match('/^[ \t\/*#@]*Version:\s*([^\r\n]{1,30})/mi', $head, $n) ? ' ' . trim($n[1]) : '');
            }

            return implode("\n", $lines) . ($names === null ? "\nThe plugins folder could not be listed." : '');
        }
        if ($name === 'disk') {
            $r = AccountGateway::uapi($acct, 'Quota', 'get_local_quota_info', [], $stop);
            if (!$r['ok'] || !is_array($r['data'])) return 'cPanel did not give the disk use: ' . ($r['ok'] ? 'no answer' : $r['error']);
            $q = $r['data'];
            $part = static function ($used, $limit, string $unit) {
                return round((float) $used / ($unit === 'MB' ? 1048576 : 1)) . ($unit === 'MB' ? ' MB' : ' files') . ((float) $limit > 0 ? ' of ' . round((float) $limit / ($unit === 'MB' ? 1048576 : 1)) . ' (' . round((float) $used / (float) $limit * 100) . '%)' : ', no limit');
            };

            return 'Disk space: ' . $part($q['bytes_used'] ?? 0, $q['byte_limit'] ?? 0, 'MB') . '. Files: ' . $part($q['inodes_used'] ?? 0, $q['inode_limit'] ?? 0, 'files') . '.';
        }

        return 'There is no such tool.';
    }

    /** 6.9.60: files read_lines never opens: settings with passwords and keys. */
    const SECRET_FILES = '/^(wp-config\.php|wp-config-sample\.php|configuration\.php|env\.php|settings\.php|shadow|local\.xml|config\.php|config\.inc\.php|database\.php|parameters\.ya?ml|\.env.*|\.my\.cnf|\.pgpass|\.htpasswd|\.netrc|id_[a-z0-9]+|.*\.(key|pem|p12|pfx|crt|sql|sqlite|db|bak|gz|zip)|.*passw.*|.*secret.*)$/Di';

    private static function dbList(array $rows): string
    {
        $list = [];
        foreach (array_slice($rows, 0, 30) as $db) {
            if (is_array($db) && isset($db['database'])) {
                $list[] = $db['database'] . ' (users: ' . (implode(', ', array_slice(array_map('strval', (array) ($db['users'] ?? [])), 0, 5)) ?: 'none') . ')';
            }
        }

        return $list ? implode('; ', $list) : 'none';
    }

    /** Hides what looks like a secret before text leaves WHMCS. */
    public static function redact(string $text): string
    {
        $text = preg_replace('/(define\(\s*[\'"][A-Z0-9_]*(PASSWORD|PASS|KEY|SALT|SECRET|TOKEN)[A-Z0-9_]*[\'"]\s*,\s*)([\'"]).*?\3/i', '$1$3[hidden]$3', $text);
        $text = preg_replace('/\b([A-Z0-9_]*(pass(word|wd)?|pwd?|secret|token|api[_-]?key))(["\']?\s*[=:]\s*)("[^"]*"|\'[^\']*\'|\S+)/i', '$1$4[hidden]', $text);
        // 6.9.60: array settings in code ('password' => 'x').
        $text = preg_replace('/([\'"][A-Za-z0-9_]*(pass(word|wd)?|secret|token|api[_-]?key)[A-Za-z0-9_]*[\'"]\s*=>\s*)("[^"]*"|\'[^\']*\')/i', '$1\'[hidden]\'', $text);
        // Array keys written as $cfg['x']['pass'] = '...', password XML tags, and shadow-style user:$hash lines.
        $text = preg_replace('/(\[\s*[\'"][A-Za-z0-9_]*(pass|secret|token|key)[A-Za-z0-9_]*[\'"]\s*\]\s*=\s*)("[^"]*"|\'[^\']*\')/i', '$1\'[hidden]\'', $text);
        $text = preg_replace('/(<password[^>]*>).*?(<\/password>)/is', '$1[hidden]$2', $text);
        $text = preg_replace('/^([A-Za-z0-9_.-]+:)\$[0-9a-z]+\$[^:\s]*/m', '$1[hidden]', $text);

        return CaseTimeline::redact($text);
    }
}
