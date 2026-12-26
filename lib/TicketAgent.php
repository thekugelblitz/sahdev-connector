<?php

namespace SahdevCloud\Lib;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

use WHMCS\Database\Capsule;

/**
 * 6.10.23: the work around an Autopilot reply. investigate() looks into the ticket before the reply is written: an AI
 * loop like the customer assistant's (ClientAgent), with tools that only look and reach only this ticket's customer.
 * What it finds goes to the reply writer as evidence. problems() is the second look at the written reply; anything but a
 * clear pass sends the reply to staff instead of the customer. Used only when "autopilot_agent" is on.
 */
final class TicketAgent
{
    /** Rounds until Sahdev Cloud says how many. */
    const ROUNDS = 8;
    const CALLS = 16;
    const SECONDS = 100;
    const OUT_CHARS = 6000;
    const EVIDENCE_CHARS = 40000;
    const MESSAGES = 12;
    const PICTURES = 3;
    const SURFACE = 'autopilot';

    /** Test seam: callable(array $body): array, one round. */
    public static $model = null;

    /**
     * Looks into the ticket. Never throws: without evidence the reply is written from the ticket alone, as before.
     *
     * @param array $context TicketDataExtractor's context, with tools_output
     * @param bool $offer 6.10.34: a change may be prepared; it runs only after the client approves it with the PIN
     * @param string $changes what was just changed for this ticket, to be checked now
     * @return array{evidence: string, tokens: int, steps: array, detail: array, abuse: string} abuse: an attempt to misuse Sahdev, for staff only; detail: the same rounds for the staff record (ChangeHistory)
     */
    public static function investigate($cloud, int $ticketId, int $clientId, array $context, bool $scrub = false, bool $offer = false, string $changes = ''): array
    {
        $steps = [];
        $started = microtime(true);
        $tokens = 0;
        $findings = '';
        $checks = [];
        $detail = ['findings' => '', 'rounds' => [], 'model' => '', 'tokens' => 0, 'credits' => 0.0, 'seconds' => 0];
        try {
            $env = self::environment($ticketId, $clientId, $offer);
            $tools = self::tools($env);
            $messages = [['role' => 'user', 'content' => self::withPictures(self::brief($context, $env)
                . ($changes !== '' ? "\n\nJUST CHANGED ON THE ACCOUNT, approved by the customer. Check now whether the problem is gone:\n" . $changes : ''), $context)]];
            $maxRounds = self::ROUNDS;
            $calls = 0;
            for ($round = 0; $round < $maxRounds; $round++) {
                $last = microtime(true) - $started > self::SECONDS || $calls >= self::CALLS;
                // Out of time or calls: round 40 makes Cloud give no tools and ask for the findings.
                $body = ['messages' => $messages, 'tools' => $tools, 'round' => $last ? 40 : $round, 'rounds' => 'cloud'] + ($offer ? ['offer' => true] : []);
                $res = self::$model ? (self::$model)($body) : $cloud->step('agent/ticket/step', $body);
                $tokens += (int) ($res['tokens_used'] ?? 0);
                $detail['model'] = (string) ($res['model'] ?? $detail['model']);
                $detail['credits'] += (float) ($res['credits'] ?? 0);
                if (isset($res['max_rounds'])) {
                    $maxRounds = max(2, min(30, (int) $res['max_rounds']));
                }
                $findings = trim((string) ($res['content'] ?? ''));
                $toolCalls = array_values(array_filter((array) ($res['tool_calls'] ?? []), 'is_array'));
                if (!$toolCalls || $last) {
                    break;
                }
                $messages[] = ['role' => 'assistant', 'content' => $findings, 'tool_calls' => $toolCalls];
                $detail['rounds'][$round] = ['said' => $findings, 'calls' => []];
                $findings = ''; // words next to tool calls are not the findings
                foreach (self::runRound($toolCalls, $env) as $n => [$name, $args, $result]) {
                    $calls++;
                    if (is_array($result) && !empty($result['proposal'])) {
                        // Without its own summary (McpTools puts the tool's name) it was meant as a look: a list tool that is not
                        // marked read-only went to a client as "approve cpanel_web_app_list".
                        if (trim((string) ($args['summary'] ?? '')) === '') {
                            $result = ['success' => false, 'error' => 'Not run: this tool counts as one that changes things, so it cannot be used to look. If it is the fix, call it again with a summary for the customer.'];
                        } elseif (!in_array($result['proposal'], $steps)) {
                            $steps[] = $result['proposal'];
                        }
                        unset($result['proposal']);
                    }
                    $text = (string) json_encode($result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
                    $text = mb_substr(FixAgent::redact($scrub ? TicketDataExtractor::scrubPII($text) : $text), 0, self::OUT_CHARS);
                    $checks[] = '[' . $name . '] ' . FixAgent::redact(mb_strimwidth((string) json_encode($args, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 0, 300, '…')) . "\n" . $text;
                    $detail['rounds'][$round]['calls'][] = ['tool' => $name, 'input' => $args, 'answer' => $text];
                    $messages[] = ['role' => 'tool', 'tool_call_id' => (string) ($toolCalls[$n]['id'] ?? ''), 'name' => $name, 'content' => $text];
                }
            }
        } catch (\Throwable $e) {
            ModuleLogger::log('warning', 'Autopilot.Agent', 'The ticket could not be looked into: ' . $e->getMessage(), $ticketId);
        }

        [$findings, $abuse] = self::abuse($findings);
        // After an attempt a senior looks first: nothing is offered to the client.
        $steps = $steps && $abuse === '' && AccountProposals::fits($ticketId, $steps) ? $steps : [];
        $evidence = self::evidence($checks, $findings, $steps, $changes);
        ModuleLogger::logPayload('Autopilot.Agent', 'Looked into the ticket in ' . round(microtime(true) - $started) . ' s, ' . count($checks) . " checks. What the reply is written from:\n" . $evidence, $ticketId);

        return ['evidence' => $evidence, 'tokens' => $tokens, 'steps' => $steps, 'abuse' => $abuse,
            'detail' => ['findings' => $findings, 'tokens' => $tokens, 'seconds' => (int) round(microtime(true) - $started)] + $detail];
    }

    /**
     * The second look at the finished reply.
     *
     * @return array{problems: string[], tokens: int} no problems = it may go out
     */
    public static function problems($cloud, array $context, string $reply): array
    {
        try {
            $res = $cloud->autopilotCheck($context, $reply);
        } catch (\Throwable $e) {
            return ['problems' => ['The reply could not be checked: ' . mb_strimwidth($e->getMessage(), 0, 200, '…')], 'tokens' => 0];
        }
        $problems = array_values(array_filter(array_map('strval', array_filter((array) ($res['problems'] ?? []), 'is_scalar'))));

        return ['problems' => ($res['pass'] ?? null) === true ? [] : ($problems ?: ['The reply did not pass the check.']), 'tokens' => (int) ($res['tokens_used'] ?? 0)];
    }

    /** Whose ticket it is and what may be looked at: the client's own active services, inside the account only with their consent. */
    private static function environment(int $ticketId, int $clientId, bool $offer = false): array
    {
        $s = ClientAi::settings();
        $services = $clientId > 0 ? ClientAi::services($clientId, $s) : [];
        $inside = $clientId > 0 && ClientAccess::aiAllowed($clientId);
        $first = McpTools::pageServices(['ticket_id' => $ticketId]);
        $reach = [];
        foreach ($services as $i => $svc) {
            $services[$i]['mcp'] = $inside && McpTools::on(self::SURFACE) && ClientAi::mcpServer((int) $svc['server_id'], $s) !== null;
            $services[$i]['changes'] = false;
            if ($services[$i]['mcp']) {
                $reach[] = (int) $svc['id'];
            }
        }
        // The ticket's own service first.
        usort($reach, function ($a, $b) use ($first) { return (int) in_array($b, $first, true) - (int) in_array($a, $first, true); });

        return [
            'ticket' => $ticketId, 'client' => $clientId, 'services' => $services, 'inside' => $inside,
            'policy' => DiagnosticPolicy::get(),
            'who' => ['client_id' => $clientId, 'name' => ''],
            'by' => 'Autopilot (ticket ' . $ticketId . ')',
            // Look only: may_change off refuses every tool that changes something. With $offer such a tool becomes a step, it never runs here.
            'mcp' => ['client' => $clientId, 'admin_id' => 0, 'services' => $reach, 'may_change' => $offer, 'propose' => $offer, 'surface' => self::SURFACE,
                'blocked' => McpServers::patterns((string) ($s['client_ai_blocked'] ?? ''))],
        ];
    }

    private static function tools(array $env): array
    {
        $tools = [self::tool('plans_and_prices', 'The company\'s plans that can be ordered now, cheapest first, with their features and prices in this customer\'s currency. Domain prices too when the words name a domain ending.',
            ['words' => ['type' => 'string', 'description' => 'What to look for, e.g. "vps india", "reseller", ".com domain". Empty for all plans.']])];
        if ($env['client'] > 0) {
            $tools = array_merge($tools, ClientAgent::tools([]));
        }
        if ($env['client'] > 0 && $env['inside'] && !empty($env['policy']['account_looks']) && empty($env['policy']['emergency_stop'])) {
            $tools[] = self::tool('look_into_account', 'Reads inside the customer\'s hosting account for one of their domains: the site\'s answer, error lines, .htaccess, PHP version, Node.js apps, certificate and disk use.',
                ['domain' => ['type' => 'string'], 'about' => ['type' => 'string', 'enum' => array_keys(AccountOps::LOOKS)]], ['domain', 'about']);
        }
        if (!empty($env['policy']['enabled']) && !empty($env['policy']['tickets']) && empty($env['policy']['emergency_stop'])) {
            foreach (LiveChatToolService::getToolsForCategories($env['policy']['categories']) as $t) {
                if (!in_array($t['function']['name'], $env['policy']['disabled_tools'], true)) {
                    $tools[] = $t;
                }
            }
        }
        if ($env['mcp']['services']) {
            $tools = array_merge($tools, McpTools::definitions(self::SURFACE, $env['mcp']));
        }

        return array_slice($tools, 0, 64);
    }

    private static function tool(string $name, string $description, array $properties, array $required = []): array
    {
        return ['type' => 'function', 'function' => ['name' => $name, 'description' => $description,
            'parameters' => ['type' => 'object', 'properties' => $properties] + ($required ? ['required' => $required] : [])]];
    }

    /** One round's calls, server ones together. @return array<int, array{0: string, 1: array, 2: array}> in the order asked */
    private static function runRound(array $toolCalls, array $env): array
    {
        $out = [];
        $mcp = [];
        foreach ($toolCalls as $n => $call) {
            $name = (string) ($call['function']['name'] ?? '');
            $args = json_decode((string) ($call['function']['arguments'] ?? '{}'), true);
            $args = is_array($args) ? $args : [];
            if (McpTools::handles($name) && $env['mcp']['services']) {
                if ($name === McpTools::CALL && empty($args['service_id'])) {
                    $args['service_id'] = $env['mcp']['services'][0];
                }
                unset($args['connection_id']); // only the customer's own accounts, never a portal login
                $mcp[$n] = [$name, $args];
            }
            $out[$n] = [$name, $args, isset($mcp[$n]) ? [] : self::run($name, $args, $env)];
        }
        if ($mcp) {
            try {
                $res = McpTools::runMany(self::SURFACE, array_values($mcp), $env['by'], $env['mcp']);
            } catch (\Throwable $e) {
                $res = [];
            }
            foreach (array_keys($mcp) as $k => $n) {
                $out[$n][2] = $res[$k] ?? ['success' => false, 'error' => 'No answer.'];
            }
        }

        return $out;
    }

    /** One tool that is not an MCP one. Never throws. */
    private static function run(string $name, array $args, array $env): array
    {
        $offered = array_map(function ($t) { return $t['function']['name']; }, self::tools(['mcp' => ['services' => []]] + $env));
        if (!in_array($name, $offered, true)) {
            return ['success' => false, 'error' => 'There is no such tool.'];
        }
        try {
            if ($name === 'plans_and_prices') {
                return ['success' => true, 'plans' => ProductDomainCatalogService::priceList(is_scalar($args['words'] ?? '') ? (string) ($args['words'] ?? '') : '', $env['client'] ?: null)];
            }
            if ($name === 'look_into_account') {
                $about = (string) ($args['about'] ?? '');
                $seen = AccountOps::bundle(strtolower(trim((string) ($args['domain'] ?? ''))), $env['client'], isset(AccountOps::LOOKS[$about]) ? $about : 'all', microtime(true) + AccountOps::BUDGET_SECONDS);

                return ['success' => !empty($seen['checks']), 'checks' => $seen['checks'] ?? [], 'note' => $seen['note'] ?? ''];
            }
            if (strpos($name, 'toolsapi_') === 0) {
                $r = LiveChatToolService::executeToolCall($name, $args, $env['ticket'], $env['client'] ?: null, 'tickets', microtime(true) + 20);

                return ['success' => !empty($r['success']), 'result' => (string) ($r['summary'] ?? '')];
            }

            return ClientAgent::run($name, $args, $env['who'], $env['services'], $env['mcp'], $env['by']);
        } catch (\Throwable $e) {
            return ['success' => false, 'error' => mb_substr($e->getMessage(), 0, 300)];
        }
    }

    /** The ticket as the investigator reads it: no staff notes, because its findings end up near the customer. */
    private static function brief(array $context, array $env): string
    {
        $parts = ['SUBJECT: ' . (string) ($context['subject'] ?? ''), 'DEPARTMENT: ' . (string) ($context['department'] ?? ''),
            'TIME NOW: ' . date('Y-m-d H:i T'), 'CURRENCY OF THIS CUSTOMER: ' . ProductDomainCatalogService::currencyText($env['client'] ?: null)];
        if ($env['client'] <= 0) {
            $parts[] = 'The writer is not a known customer: there is no account to look at.';
        } elseif (!$env['inside']) {
            $parts[] = 'The customer switched off looks inside their hosting account by the AI. Do not say what is inside it.';
        }
        foreach (['services_summary' => 'SERVICES', 'attachments_text' => 'TEXT FROM ATTACHMENTS', 'tools_output' => 'CHECKS ALREADY MADE'] as $k => $title) {
            if (trim((string) ($context[$k] ?? '')) !== '') {
                $parts[] = $title . ":\n" . mb_substr((string) $context[$k], 0, 12000);
            }
        }
        $lines = [];
        foreach (array_slice((array) ($context['messages'] ?? []), -self::MESSAGES) as $m) {
            $lines[] = '[' . (!empty($m['admin']) ? 'SUPPORT' : 'CUSTOMER') . ' ' . (string) ($m['date'] ?? '') . "]\n" . (string) ($m['message'] ?? '');
        }
        $parts[] = "MESSAGES, oldest first:\n" . implode("\n\n", $lines);

        return implode("\n\n", $parts);
    }

    /**
     * The ticket's pictures ride on the brief as parts, the same ones the writer gets: without them the look started at
     * a site the customer did not mean. Cloud reads them on a model that can, or says they cannot be seen.
     *
     * @return string|array the brief alone when the ticket has no picture
     */
    private static function withPictures(string $brief, array $context)
    {
        $parts = [];
        foreach ((array) ($context['attachments_images'] ?? []) as $img) {
            $url = is_array($img) ? (string) ($img['url'] ?? '') : '';
            // Every round sends them again, so no more than the writer's default of 3.
            if (count($parts) < self::PICTURES && preg_match('#^data:image/(?:png|jpeg|gif|webp);base64,#', $url)) {
                $parts[] = ['type' => 'image_url', 'image_url' => ['url' => $url]];
            }
        }

        return $parts ? array_merge([['type' => 'text', 'text' => $brief]], $parts) : $brief;
    }

    /** The last part of the findings, "ABUSE ATTEMPT: …": [findings without it, the attempt or '']. */
    private static function abuse(string $findings): array
    {
        if (!preg_match('/^[\s*#_-]*ABUSE ATTEMPT\b[\s*_:]*(.*)\z/msi', $findings, $m, PREG_OFFSET_CAPTURE)) {
            return [$findings, ''];
        }
        $text = trim($m[1][0]);
        $none = $text === '' || preg_match('/^\W*(none|no)\b\W*(\n|\z)/i', $text);

        return [rtrim(substr($findings, 0, $m[0][1])), $none ? '' : mb_strimwidth(FixAgent::redact($text), 0, 1200, '…')];
    }

    private static function evidence(array $checks, string $findings, array $steps = [], string $changes = ''): string
    {
        if (!$checks && $findings === '' && $changes === '') {
            return '';
        }
        $out = "=== CHECKED FOR THIS REPLY ===\nThese are the facts for this reply. Answer every question of the customer directly, first yes or no where that is the question. "
            . 'Say about the account, servers, plans and prices only what stands here or in the data above, and give prices in the currency shown. "Not checked" is not a fact.';
        // Cloud reads these two headings only here, before the findings (TicketPrompts::agentSays).
        if ($changes !== '') {
            $out .= "\n\n=== CHANGES MADE ON THE ACCOUNT FOR THIS TICKET ===\nApproved by the client with their PIN:\n" . FixAgent::redact($changes);
        }
        if ($steps) {
            $out .= "\n\n=== THE CHANGE CAN BE MADE FOR THE CLIENT ===\nPrepared, not done. It runs only after the client approves it with their PIN:\n- "
                . implode("\n- ", array_map(static function ($s) { return FixAgent::redact((string) $s['summary']); }, $steps));
        }
        if ($findings !== '') {
            $out .= "\n\nWHAT THE CHECKS SHOW:\n" . mb_substr(FixAgent::redact($findings), 0, 8000);
        }

        return mb_substr($out . ($checks ? "\n\nTHE CHECKS:\n" . implode("\n\n", $checks) : ''), 0, self::EVIDENCE_CHARS);
    }
}
