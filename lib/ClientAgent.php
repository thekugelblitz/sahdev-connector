<?php

namespace SahdevCloud\Lib;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

use WHMCS\Database\Capsule;

/**
 * 6.9.94: one answer of the customer AI assistant (ClientAi). The loop runs here like the fix chat's (FixAgent): each
 * round goes to Sahdev Cloud (agent/client/step), which adds the customer-facing prompt and the workspace's limits; the
 * tools run here and reach only this customer's own data. Every tool the AI uses is written to the chat as it happens
 * ("activity"), so the page shows the work live. A change through MCP connectors never runs here: it becomes a step the
 * customer approves with their PIN (ClientAi::step).
 */
final class ClientAgent
{
    /** Rounds until Sahdev Cloud says how many (its "client_ai" AI limits). */
    const ROUNDS = 8;

    /** Tool calls in one answer, and the seconds an answer may take before the AI must answer with what it has. */
    const CALLS = 16;
    const SECONDS = 150;

    /** Characters of one tool result sent to the model, and of one earlier message. */
    const OUT_CHARS = 6000;
    const TEXT_CHARS = 4000;

    /** Earlier messages of the chat sent with each answer. */
    const HISTORY = 16;

    /** Largest arguments of one proposed step (a website file), in bytes. */
    const STEP_BYTES = 300000;

    /** Test seams: callable(array $body): array (Cloud's step JSON); callable(string $url): array (AccountTransaction::probe). */
    public static $model = null;
    public static $probe = null;

    /**
     * Answers the chat's last message. The caller has added the customer's message and claimed the chat.
     *
     * @return array ok, error (words for the customer when ok is false)
     */
    public static function reply(array $who, $chat, array $s): array
    {
        $started = microtime(true);
        $chatId = (int) $chat->id;
        $clientId = (int) $who['client_id'];
        $services = ClientAi::services($clientId, $s);
        $reach = array_values(array_map(function ($v) { return $v['id']; }, array_filter($services, function ($v) { return $v['mcp']; })));
        // The chat's chosen account first: it is what the customer asks about.
        usort($reach, function ($a, $b) use ($chat) { return ((int) ($b === (int) $chat->service_id)) - ((int) ($a === (int) $chat->service_id)); });
        $mcpCtx = ClientAi::mcpContext($who, $reach, $s);
        $tools = self::tools($reach ? McpTools::definitions('client_ai', $mcpCtx) : []);
        $by = mb_strimwidth('AI assistant (customer ' . $who['name'] . ')', 0, 100, '…');
        $messages = self::history($chatId);
        $body = [
            'customer' => ['id' => $clientId, 'name' => (string) $who['name']],
            'assistant' => ['name' => (string) $s['client_ai_name'], 'company' => ClientAi::company(), 'instructions' => (string) $s['client_ai_instructions'],
                'hosting' => $reach ? (string) $s['client_ai_hosting'] : 'off'],
            'context' => self::context($clientId, $services, (int) $chat->service_id) . self::projectText((int) ($chat->project_id ?? 0), $clientId)
                . self::extra($clientId, $chatId, $messages),
            'rounds' => 'cloud',
        ];
        $maxRounds = self::ROUNDS;
        $calls = 0;
        $tokens = ['input' => 0, 'output' => 0, 'cached' => 0];
        $cost = 0.0;
        $steps = [];
        $content = '';
        try {
            for ($round = 0; $round < $maxRounds; $round++) {
                $late = microtime(true) - $started > self::SECONDS;
                // Out of time or calls: the last round, so Cloud gives no tools and asks for the answer.
                $res = self::model($body + ['messages' => $messages, 'tools' => $tools, 'round' => $late || $calls >= self::CALLS ? 40 : $round]);
                ClientAi::count($clientId, ['steps' => 1]);
                foreach (['input', 'output'] as $k) {
                    $tokens[$k] += (int) ($res['tokens_details'][$k] ?? $res['tokens_details'][$k . '_tokens'] ?? 0);
                }
                // 6.10.1: what Sahdev Cloud charged for the round, and the input it read from the prompt cache.
                $tokens['cached'] += (int) ($res['tokens_details']['cache_read'] ?? 0);
                $cost += max(0.0, (float) ($res['credits'] ?? 0));
                if (isset($res['max_rounds'])) {
                    $maxRounds = max(2, min(30, (int) $res['max_rounds']));
                }
                $content = (string) ($res['content'] ?? '');
                $toolCalls = array_values(array_filter((array) ($res['tool_calls'] ?? []), 'is_array'));
                if (!$toolCalls || $late || $calls >= self::CALLS) {
                    break;
                }
                $messages[] = ['role' => 'assistant', 'content' => $content, 'tool_calls' => $toolCalls];
                foreach ($toolCalls as $call) {
                    $calls++;
                    $name = (string) ($call['function']['name'] ?? '');
                    $args = json_decode((string) ($call['function']['arguments'] ?? '{}'), true);
                    $args = is_array($args) ? $args : [];
                    ClientAi::busy($chatId, self::label($name, $args));
                    $result = self::run($name, $args, $who, $services, $mcpCtx, $by);
                    if (!empty($result['proposed']) && is_array($result['proposal'] ?? null)) {
                        $step = self::stepOf($chatId, (array) $result['proposal']);
                        if ($step === null) {
                            $result = ['success' => false, 'error' => 'This step is too large to show. Split it into smaller steps.'];
                        } elseif (isset($steps[$step['key']])) {
                            $result = ['success' => true, 'note' => 'Already proposed as a step; do not propose it again.'];
                        } else {
                            $steps[$step['key']] = $step;
                        }
                    }
                    ClientAi::add($chatId, 'activity', self::label($name, $args, $result), ['tool' => $name, 'ok' => !empty($result['success']),
                        'detail' => self::detail($name, $args, $result)]);
                    $messages[] = ['role' => 'tool', 'tool_call_id' => (string) ($call['id'] ?? ''), 'name' => $name,
                        'content' => mb_substr(FixAgent::redact((string) json_encode($result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)), 0, self::OUT_CHARS)];
                }
            }
        } catch (\Throwable $e) {
            ModuleLogger::error('client_ai', 'Customer assistant failed for client #' . $clientId . ': ' . $e->getMessage());
            ClientAi::release($chatId, $tokens);
            ClientAi::count($clientId, ['tokens_in' => $tokens['input'], 'tokens_out' => $tokens['output'], 'tokens_cached' => $tokens['cached'], 'cost_micro' => (int) round($cost * 1000000)]);

            return ['ok' => false, 'error' => 'The assistant could not answer just now. Please try again in a moment, or open a ticket.'];
        }
        $next = FixAgent::nextLine(trim($content));
        $text = trim((string) $next['reply']);
        if ($text === '') {
            $text = $steps ? 'I prepared the steps below. Approve each one with your PIN when you are ready.' : 'Sorry, I could not find an answer. Please ask in other words, or open a ticket.';
        }
        ClientAi::add($chatId, 'assistant', $text, array_filter(['chips' => $next['chips'], 'steps' => array_values($steps),
            'seconds' => (int) round(microtime(true) - $started)]));
        ClientAi::release($chatId, $tokens);
        ClientAi::count($clientId, ['tokens_in' => $tokens['input'], 'tokens_out' => $tokens['output'], 'tokens_cached' => $tokens['cached'], 'cost_micro' => (int) round($cost * 1000000)]);

        return ['ok' => true];
    }

    /** The tools: the account and website checks always, the MCP pair when an account may be reached. */
    public static function tools(array $mcp): array
    {
        return array_merge([
            ['type' => 'function', 'function' => [
                'name' => 'my_account',
                'description' => "The customer's services (plan, status, renewal), domains (expiry, auto-renew), unpaid invoices and open support tickets in this client area.",
                'parameters' => ['type' => 'object', 'properties' => [
                    'part' => ['type' => 'string', 'enum' => ['all', 'services', 'domains', 'invoices', 'tickets'], 'description' => 'What to read; all by default.'],
                ]],
            ]],
            ['type' => 'function', 'function' => [
                'name' => 'check_website',
                'description' => "Opens one of the customer's own domains like a visitor and reads its DNS (A, MX, NS): whether it loads, errors, redirects. Only domains of this customer.",
                'parameters' => ['type' => 'object', 'properties' => [
                    'domain' => ['type' => 'string', 'description' => 'A domain or subdomain of the customer, e.g. example.com.'],
                ], 'required' => ['domain']],
            ]],
        ], $mcp);
    }

    /** Runs one tool. Never throws. */
    public static function run(string $name, array $args, array $who, array $services, array $mcpCtx, string $by): array
    {
        try {
            if ($name === 'my_account') {
                return ['success' => true] + self::account((int) $who['client_id'], (string) ($args['part'] ?? 'all'));
            }
            if ($name === 'check_website') {
                return self::website((int) $who['client_id'], (string) ($args['domain'] ?? ''), $services);
            }
            if (McpTools::handles($name) && $mcpCtx['services']) {
                return McpTools::run('client_ai', $name, $args, $by, $mcpCtx);
            }
        } catch (\Throwable $e) {
            return ['success' => false, 'error' => mb_substr($e->getMessage(), 0, 300)];
        }

        return ['success' => false, 'error' => 'There is no such tool.'];
    }

    /** my_account: this client's rows only. */
    public static function account(int $clientId, string $part): array
    {
        $out = [];
        $all = !in_array($part, ['services', 'domains', 'invoices', 'tickets'], true);
        if ($all || $part === 'services') {
            // 6.10.0: the server facts WHMCS shows the customer on the service page (name, IPs, nameservers, username).
            $out['services'] = array_map(function ($r) {
                return ['id' => (int) $r->id, 'domain' => (string) $r->domain, 'plan' => (string) ($r->product ?? ''), 'status' => (string) $r->domainstatus,
                    'renews' => (string) $r->nextduedate, 'cycle' => (string) $r->billingcycle, 'price' => (string) $r->amount] + self::server($r);
            }, Capsule::table('tblhosting as h')->leftJoin('tblproducts as p', 'p.id', '=', 'h.packageid')->leftJoin('tblservers as s', 's.id', '=', 'h.server')
                ->where('h.userid', $clientId)->whereIn('h.domainstatus', ['Active', 'Suspended', 'Pending'])->orderBy('h.id', 'desc')->limit(25)
                ->get(['h.id', 'h.domain', 'h.domainstatus', 'h.nextduedate', 'h.billingcycle', 'h.amount', 'h.username', 'h.dedicatedip', 'h.assignedips', 'p.name as product',
                    's.name as server_name', 's.hostname as server_host', 's.ipaddress as server_ip', 's.nameserver1', 's.nameserver2', 's.nameserver3', 's.nameserver4'])->all());
        }
        if ($all || $part === 'domains') {
            $out['domains'] = array_map(function ($r) {
                return ['domain' => (string) $r->domain, 'status' => (string) $r->status, 'expires' => (string) $r->expirydate, 'renews' => (string) $r->nextduedate,
                    'auto_renew' => empty($r->donotrenew)];
            }, Capsule::table('tbldomains')->where('userid', $clientId)->whereIn('status', ['Active', 'Pending', 'Pending Transfer', 'Grace', 'Redemption', 'Expired'])
                ->orderBy('expirydate')->limit(25)->get(['domain', 'status', 'expirydate', 'nextduedate', 'donotrenew'])->all());
        }
        if ($all || $part === 'invoices') {
            $out['unpaid_invoices'] = array_map(function ($r) {
                return ['invoice' => (int) $r->id, 'total' => (string) $r->total, 'due' => (string) $r->duedate, 'link' => 'viewinvoice.php?id=' . (int) $r->id];
            }, Capsule::table('tblinvoices')->where('userid', $clientId)->where('status', 'Unpaid')->orderBy('duedate')->limit(10)->get(['id', 'total', 'duedate'])->all());
        }
        if ($all || $part === 'tickets') {
            $out['open_tickets'] = array_map(function ($r) {
                return ['ticket' => '#' . (string) $r->tid, 'subject' => (string) $r->title, 'status' => (string) $r->status, 'last_reply' => (string) $r->lastreply,
                    'link' => 'viewticket.php?tid=' . rawurlencode((string) $r->tid) . '&c=' . rawurlencode((string) $r->c)];
            }, Capsule::table('tbltickets')->where('userid', $clientId)->where('status', '!=', 'Closed')->where('merged_ticket_id', 0)->orderBy('lastreply', 'desc')->limit(10)
                ->get(['tid', 'c', 'title', 'status', 'lastreply'])->all());
        }

        return $out;
    }

    /** A service's server facts (never a password): what the customer sees on the WHMCS service page. */
    public static function server($r): array
    {
        $ip = trim((string) ($r->dedicatedip ?? '')) ?: trim((string) ($r->server_ip ?? ''));
        $out = array_filter([
            'username' => (string) ($r->username ?? ''),
            'server' => (string) ($r->server_name ?? ''),
            'server_hostname' => (string) ($r->server_host ?? ''),
            'ip' => $ip,
            'dedicated_ip' => trim((string) ($r->dedicatedip ?? '')) !== '',
            'other_ips' => array_values(array_filter(preg_split('/[\s,]+/', (string) ($r->assignedips ?? '')) ?: [])),
            'nameservers' => array_values(array_filter([(string) ($r->nameserver1 ?? ''), (string) ($r->nameserver2 ?? ''), (string) ($r->nameserver3 ?? ''), (string) ($r->nameserver4 ?? '')])),
        ], function ($v) { return $v !== '' && $v !== [] && $v !== false; });

        return $out;
    }

    /** check_website: only a domain of this client (a service, a domain, or a subdomain of one), never a private address. */
    public static function website(int $clientId, string $domain, array $services): array
    {
        $host = strtolower(trim(preg_replace('#^[a-z]+://#i', '', $domain)));
        $host = rtrim((string) preg_replace('#[/:?].*$#', '', $host), '.');
        if (!preg_match('/^([a-z0-9-]+\.)+[a-z]{2,}$/D', $host)) {
            return ['success' => false, 'error' => 'Give a domain like example.com.'];
        }
        $own = array_map(function ($s) { return strtolower((string) $s['domain']); }, $services);
        try {
            $own = array_merge($own, array_map('strtolower', Capsule::table('tbldomains')->where('userid', $clientId)->pluck('domain')->all()));
        } catch (\Throwable $e) {
            // services only
        }
        $mine = false;
        foreach (array_filter($own) as $d) {
            if ($host === $d || substr($host, -strlen('.' . $d)) === '.' . $d) {
                $mine = true;
            }
        }
        if (!$mine) {
            return ['success' => false, 'error' => 'Only the customer\'s own domains can be checked here.'];
        }
        // 6.9.97: the WHMCS server's own resolver may fail for some domains (it said "no A record" for a site that had
        // one): public DNS over HTTPS answers when it does, and a lookup nobody answered is never reported as "no record".
        $a = self::dns($host, 'A');
        $ips = array_values(array_filter((array) $a, function ($ip) { return (bool) filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4); }));
        $dns = ['a' => $ips, 'mx' => (array) self::dns($host, 'MX'), 'ns' => (array) self::dns($host, 'NS')];
        if ($a === null) {
            return ['success' => true, 'domain' => $host, 'dns' => $dns, 'site' => 'The DNS lookup did not answer just now, so the site was not opened. Say so; do not say the record is missing.'];
        }
        if (!$ips) {
            return ['success' => true, 'domain' => $host, 'dns' => $dns, 'site' => 'Public DNS has no address (no A record) for this name, so the website cannot load.'];
        }
        foreach ($ips as $ip) {
            if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                return ['success' => true, 'domain' => $host, 'dns' => $dns, 'site' => 'The domain points to a private address, so it was not opened.'];
            }
        }
        // Pinned to the address checked above, so a DNS change between the check and the visit cannot reach elsewhere.
        $pins = AccountTransaction::$pins;
        AccountTransaction::$pins[preg_replace('/^www\./', '', $host)] = $ips[0];
        try {
            $p = self::$probe ? call_user_func(self::$probe, 'https://' . $host . '/') : AccountTransaction::probe('https://' . $host . '/', 10);
        } finally {
            AccountTransaction::$pins = $pins;
        }
        $words = [0 => 'did not answer', 1 => 'shows a server error', 2 => 'answers but refuses the page or cannot find it', 3 => 'shows an error page', 4 => 'loads'];

        return ['success' => true, 'domain' => $host, 'dns' => $dns, 'site' => 'https://' . $host . '/ ' . ($words[(int) ($p['score'] ?? 0)] ?? 'answered') . ' (' . (string) ($p['note'] ?? '') . ').',
            'redirected_to' => (string) ($p['final_host'] ?? '') !== $host ? (string) ($p['final_host'] ?? '') : '', 'database_error' => !empty($p['db_error'])];
    }

    /** Test seam: callable(string $host, string $type): ?array, like dns(). */
    public static $dnsSource = null;

    /**
     * Records of one type (A, MX, NS) as plain strings: the server's resolver first, then public DNS over HTTPS
     * (Cloudflare, then Google). [] when DNS says there are none; null when no lookup answered.
     */
    public static function dns(string $host, string $type): ?array
    {
        if (self::$dnsSource) {
            return call_user_func(self::$dnsSource, $host, $type);
        }
        $local = $type === 'A' ? (array) @gethostbynamel($host)
            : array_map(function ($r) { return (string) ($r['target'] ?? ''); }, (array) @dns_get_record($host, $type === 'MX' ? DNS_MX : DNS_NS));
        $local = array_values(array_unique(array_filter($local)));
        if ($local) {
            return array_slice($local, 0, 8);
        }
        $code = ['A' => 1, 'NS' => 2, 'MX' => 15][$type] ?? 1;
        foreach (['https://cloudflare-dns.com/dns-query', 'https://dns.google/resolve'] as $url) {
            $ch = curl_init($url . '?name=' . rawurlencode($host) . '&type=' . $type);
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5, CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_HTTPHEADER => ['Accept: application/dns-json']]);
            $body = curl_exec($ch);
            $ok = curl_getinfo($ch, CURLINFO_HTTP_CODE) === 200;
            curl_close($ch);
            $j = $ok ? json_decode((string) $body, true) : null;
            if (!is_array($j) || !isset($j['Status'])) {
                continue;
            }
            if ((int) $j['Status'] === 3) {
                return []; // the name does not exist
            }
            if ((int) $j['Status'] !== 0) {
                continue;
            }
            $out = [];
            foreach ((array) ($j['Answer'] ?? []) as $ans) {
                if ((int) ($ans['type'] ?? 0) === $code) {
                    $d = rtrim((string) ($ans['data'] ?? ''), '.');
                    $out[] = $type === 'MX' ? (string) preg_replace('/^\d+\s+/', '', $d) : $d;
                }
            }

            return array_slice(array_values(array_unique(array_filter($out))), 0, 8);
        }

        return null;
    }

    /** The customer's accounts for the prompt (read-only data). */
    private static function context(int $clientId, array $services, int $chosen): string
    {
        $lines = [];
        foreach ($services as $v) {
            $lines[] = '- service ' . $v['id'] . ': ' . ($v['domain'] !== '' ? $v['domain'] : '(no domain)') . ' — ' . $v['product']
                . (!empty($v['ip']) ? ', server ' . ($v['server_host'] ?: $v['server_name']) . ' IP ' . $v['ip'] : '')
                . (!empty($v['nameservers']) ? ', nameservers ' . implode(' ', $v['nameservers']) : '')
                . ($v['next_due'] !== '' && $v['next_due'] !== '0000-00-00' ? ', renews ' . $v['next_due'] : '')
                . ($v['mcp'] ? ', the assistant can work in this hosting account' : ', the assistant cannot open this hosting account')
                . ($v['id'] === $chosen ? ' (the customer chose this one for this chat)' : '');
        }
        try {
            $domains = Capsule::table('tbldomains')->where('userid', $clientId)->where('status', 'Active')->orderBy('expirydate')->limit(15)->get(['domain', 'expirydate']);
            foreach ($domains as $d) {
                $lines[] = '- domain ' . $d->domain . ' (expires ' . $d->expirydate . ')';
            }
        } catch (\Throwable $e) {
            // services are enough
        }

        return ($lines ? "Active services and domains:\n" . implode("\n", $lines) : 'The customer has no active services or domains.') . "\nToday is " . date('Y-m-d', ClientAi::now()) . '.';
    }

    /**
     * 6.10.1: what Sahdev already knows about this customer: Context Engine 2's memory of their tickets and live chats
     * (when the workspace uses Engine 2), and status page incidents on their servers.
     */
    private static function extra(int $clientId, int $chatId, array $messages): string
    {
        $out = '';
        $last = '';
        foreach ($messages as $m) {
            if ($m['role'] === 'user') {
                $last = (string) $m['content'];
            }
        }
        try {
            if (class_exists(ContextEngine::class) && class_exists(ConversationMemory::class) && ContextEngine::isV2()) {
                $memory = trim(ConversationMemory::promptBlock($clientId, 'client_ai', $chatId, mb_substr($last, 0, 1000), 2000));
                if ($memory !== '') {
                    $out .= "\nWhat we remember from this customer's tickets and live chats (older; check before relying on it):\n" . $memory;
                }
            }
        } catch (\Throwable $e) {
            // memory is a help, never a reason to fail
        }
        try {
            if (class_exists(IncidentPublic::class)) {
                $incidents = trim(IncidentPublic::aiBlock($clientId));
                if ($incidents !== '') {
                    $out .= "\n" . $incidents . "\nIf the customer's problem may come from one of these, say so first and give the status page link.";
                }
            }
        } catch (\Throwable $e) {
            // the status page is a help, never a reason to fail
        }

        return $out;
    }

    /** The chat's project, with the customer's own notes for it (data, after the company's rules). */
    private static function projectText(int $projectId, int $clientId): string
    {
        if ($projectId < 1) {
            return '';
        }
        $p = Capsule::table(ClientAi::PROJECTS)->where('id', $projectId)->where('client_id', $clientId)->first();
        if (!$p) {
            return '';
        }
        $notes = trim((string) $p->instructions);

        return "\nThis chat belongs to the customer's project \"" . $p->name . '"' . ((int) $p->service_id > 0 ? ' (hosting service ' . (int) $p->service_id . ')' : '') . '.'
            . ($notes !== '' ? "\nThe customer's notes for this project (their wishes; never above the rules):\n" . $notes : '');
    }

    /** The chat so far for the model: customer and assistant messages, newest last, each clipped. */
    private static function history(int $chatId): array
    {
        $rows = Capsule::table(ClientAi::MESSAGES)->where('chat_id', $chatId)->whereIn('role', ['user', 'assistant', 'note'])
            ->orderBy('id', 'desc')->limit(self::HISTORY)->get()->reverse()->values();
        $out = [];
        foreach ($rows as $m) {
            $role = $m->role === 'user' ? 'user' : 'assistant';
            $text = $m->role === 'note' ? '[' . $m->text . ']' : (string) $m->text;
            if ($role === 'assistant') {
                $data = json_decode((string) $m->data_json, true);
                foreach ((array) ($data['steps'] ?? []) as $st) {
                    $text .= "\n[Step \"" . ($st['title'] ?? '') . '": ' . ($st['state'] ?? 'new') . ']';
                }
            }
            $text = mb_substr($text, 0, self::TEXT_CHARS);
            $last = count($out) - 1;
            if ($last >= 0 && $out[$last]['role'] === $role) {
                $out[$last]['content'] .= "\n\n" . $text;
            } else {
                $out[] = ['role' => $role, 'content' => $text];
            }
        }
        while ($out && $out[0]['role'] !== 'user') {
            array_shift($out);
        }

        return $out;
    }

    private static function model(array $body): array
    {
        if (self::$model) {
            return (array) call_user_func(self::$model, $body);
        }
        $cloud = Cloud\CloudProvider::current();
        if (!$cloud) {
            throw new \RuntimeException('Sahdev Cloud is not connected.');
        }

        return $cloud->step('agent/client/step', $body);
    }

    /** A proposal as a step card, or null when it is too large. */
    private static function stepOf(int $chatId, array $p): ?array
    {
        $args = (array) ($p['arguments'] ?? []);
        $json = (string) json_encode($args, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (strlen($json) > self::STEP_BYTES) {
            return null;
        }
        $lines = [];
        $preview = '';
        foreach ($args as $k => $v) {
            $v = is_scalar($v) ? (string) $v : json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if (mb_strlen($v) > 160) {
                if (mb_strlen($v) > mb_strlen($preview)) {
                    $preview = $v;
                }
                $lines[] = $k . ': ' . number_format(strlen($v) / 1024, 1) . ' KB';
            } elseif (count($lines) < 4) {
                $lines[] = $k . ': ' . $v;
            }
        }

        return ['key' => substr(hash('sha256', $chatId . '|' . $p['tool'] . '|' . $json), 0, 16), 'title' => (string) ($p['summary'] ?? $p['tool']),
            'tool' => (string) $p['tool'], 'lines' => array_slice($lines, 0, 5), 'preview' => FixAgent::redact(mb_substr($preview, 0, 6000)), 'state' => 'new',
            'do' => ['service_id' => (int) $p['service_id'], 'cp_user' => (string) ($p['cp_user'] ?? ''), 'tool' => (string) $p['tool'], 'arguments' => $args]];
    }

    /** A short line for the page: what the AI is doing or did. */
    public static function label(string $name, array $args, ?array $result = null): string
    {
        $done = $result !== null;
        switch ($name) {
            case 'my_account':
                return $done ? 'Looked at your account' : 'Looking at your account';
            case 'check_website':
                return ($done ? 'Checked ' : 'Checking ') . mb_substr((string) ($args['domain'] ?? 'the website'), 0, 80);
            case McpTools::FIND:
                return ($done ? 'Searched' : 'Searching') . ' the hosting tools for "' . mb_substr((string) ($args['query'] ?? ''), 0, 60) . '"';
            case McpTools::CALL:
                if ($done && !empty($result['proposed'])) {
                    return 'Prepared a step: ' . mb_substr((string) ($result['proposal']['summary'] ?? $args['tool'] ?? ''), 0, 100);
                }
                $raw = (string) ($args['tool'] ?? 'tool');
                $known = ['fileman_get_file_content' => 'Read', 'fileman_list_files' => 'Listed the files in', 'fileman_get_file_information' => 'Looked at',
                    'stats_get_site_errors' => 'Read the site errors', 'log_manager_view_error_log' => 'Read the error log', 'lang_php_php_get_vhost_versions' => 'Checked the PHP versions',
                    'email_list_pops' => 'Listed the email accounts', 'dns_parse_zone' => 'Read the DNS zone', 'ssl_installed_hosts' => 'Checked the SSL certificates',
                    'mysql_list_databases' => 'Listed the databases', 'domain_info_list_domains' => 'Listed the domains'];
                $short = preg_replace('/^(cpanel|whm)_/', '', $raw);
                $tool = $known[$short] ?? ucfirst(trim(str_replace('_', ' ', $short)));
                $where = (string) ($args['arguments']['path'] ?? $args['arguments']['dir'] ?? $args['arguments']['domain'] ?? '');
                if (isset($args['arguments']['file'], $args['arguments']['dir'])) {
                    $where = rtrim((string) $args['arguments']['dir'], '/') . '/' . (string) $args['arguments']['file'];
                }

                return ($done ? '' : 'Running: ') . $tool . ($where !== '' ? (isset($known[$short]) ? ' ' : ' (') . mb_substr($where, 0, 80) . (isset($known[$short]) ? '' : ')') : '');
        }

        return $done ? 'Used ' . $name : 'Working';
    }

    /** What the customer may open under an activity line: the inputs and a short, redacted result. */
    private static function detail(string $name, array $args, array $result): string
    {
        $in = $name === McpTools::CALL ? ['tool' => $args['tool'] ?? '', 'arguments' => $args['arguments'] ?? []] : $args;
        $out = $result;
        unset($out['proposal']);

        return mb_substr(FixAgent::redact(json_encode(['input' => $in, 'result' => $out], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)), 0, 3000);
    }
}
