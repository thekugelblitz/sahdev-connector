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
    const SURFACE = 'autopilot';

    /** Test seam: callable(array $body): array, one round. */
    public static $model = null;

    /**
     * Looks into the ticket. Never throws: without evidence the reply is written from the ticket alone, as before.
     *
     * @param array $context TicketDataExtractor's context, with tools_output
     * @return array{evidence: string, tokens: int}
     */
    public static function investigate($cloud, int $ticketId, int $clientId, array $context, bool $scrub = false): array
    {
        $started = microtime(true);
        $tokens = 0;
        $findings = '';
        $checks = [];
        try {
            $env = self::environment($ticketId, $clientId);
            $tools = self::tools($env);
            $messages = [['role' => 'user', 'content' => self::brief($context, $env)]];
            $maxRounds = self::ROUNDS;
            $calls = 0;
            for ($round = 0; $round < $maxRounds; $round++) {
                $last = microtime(true) - $started > self::SECONDS || $calls >= self::CALLS;
                // Out of time or calls: round 40 makes Cloud give no tools and ask for the findings.
                $body = ['messages' => $messages, 'tools' => $tools, 'round' => $last ? 40 : $round, 'rounds' => 'cloud'];
                $res = self::$model ? (self::$model)($body) : $cloud->step('agent/ticket/step', $body);
                $tokens += (int) ($res['tokens_used'] ?? 0);
                if (isset($res['max_rounds'])) {
                    $maxRounds = max(2, min(30, (int) $res['max_rounds']));
                }
                $findings = trim((string) ($res['content'] ?? ''));
                $toolCalls = array_values(array_filter((array) ($res['tool_calls'] ?? []), 'is_array'));
                if (!$toolCalls || $last) {
                    break;
                }
                $messages[] = ['role' => 'assistant', 'content' => $findings, 'tool_calls' => $toolCalls];
                $findings = ''; // words next to tool calls are not the findings
                foreach (self::runRound($toolCalls, $env) as $n => [$name, $args, $result]) {
                    $calls++;
                    $text = (string) json_encode($result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
                    $text = mb_substr(FixAgent::redact($scrub ? TicketDataExtractor::scrubPII($text) : $text), 0, self::OUT_CHARS);
                    $checks[] = '[' . $name . '] ' . FixAgent::redact(mb_strimwidth((string) json_encode($args, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 0, 300, '…')) . "\n" . $text;
                    $messages[] = ['role' => 'tool', 'tool_call_id' => (string) ($toolCalls[$n]['id'] ?? ''), 'name' => $name, 'content' => $text];
                }
            }
        } catch (\Throwable $e) {
            ModuleLogger::log('warning', 'Autopilot.Agent', 'The ticket could not be looked into: ' . $e->getMessage(), $ticketId);
        }

        $evidence = self::evidence($checks, $findings);
        ModuleLogger::logPayload('Autopilot.Agent', 'Looked into the ticket in ' . round(microtime(true) - $started) . ' s, ' . count($checks) . " checks. What the reply is written from:\n" . $evidence, $ticketId);

        return ['evidence' => $evidence, 'tokens' => $tokens];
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
    private static function environment(int $ticketId, int $clientId): array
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
            // Look only: no "propose", and may_change off refuses every tool that changes something.
            'mcp' => ['client' => $clientId, 'admin_id' => 0, 'services' => $reach, 'may_change' => false, 'surface' => self::SURFACE,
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

    private static function evidence(array $checks, string $findings): string
    {
        if (!$checks && $findings === '') {
            return '';
        }
        $out = "=== CHECKED FOR THIS REPLY ===\nThese are the facts for this reply. Answer every question of the customer directly, first yes or no where that is the question. "
            . 'Say about the account, servers, plans and prices only what stands here or in the data above, and give prices in the currency shown. "Not checked" is not a fact.';
        if ($findings !== '') {
            $out .= "\n\nWHAT THE CHECKS SHOW:\n" . mb_substr(FixAgent::redact($findings), 0, 8000);
        }

        return mb_substr($out . ($checks ? "\n\nTHE CHECKS:\n" . implode("\n\n", $checks) : ''), 0, self::EVIDENCE_CHARS);
    }
}
