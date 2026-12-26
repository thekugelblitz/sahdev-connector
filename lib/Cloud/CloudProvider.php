<?php

namespace SahdevCloud\Lib\Cloud;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

/**
 * The v6 seam (MIGRATION-PLAN §1): AIController keeps gathering context and persisting results, and
 * hands the processing to Sahdev Cloud through these calls. Prompts, intents, runbooks, provider
 * routing, fallback, parsing and metering happen on Cloud.
 *
 * The connector has no local AI: every AI feature needs this install connected on the Sahdev Cloud
 * page. required() says so in one message when it is not.
 */
class CloudProvider
{
    /** @var CloudClient */
    private $client;
    /** @var array */
    private $settings;

    public function __construct(CloudClient $client, array $settings)
    {
        $this->client = $client;
        $this->settings = $settings;
    }

    const NOT_CONNECTED = 'Sahdev Cloud is not connected. Open Addons > Sahdev Cloud Connector > Sahdev Cloud and activate your license.';

    /** The provider for this install, or null until it is connected to Sahdev Cloud. */
    public static function forSettings(array $settings): ?self
    {
        $client = CloudClient::fromSettings((object) $settings);
        if (!$client) {
            return null;
        }
        LicenseGuard::refreshIfStale($client, (object) $settings);

        return new self($client, $settings);
    }

    /** forSettings() for a step that cannot run without Cloud: throws NOT_CONNECTED instead of returning null. */
    public static function required(array $settings): self
    {
        $cloud = self::forSettings($settings);
        if (!$cloud) {
            throw new \RuntimeException(self::NOT_CONNECTED);
        }

        return $cloud;
    }

    /** ticket/analyze and ticket/payload; $fields are the raw v5 inputs (see contracts ticket-analyze.request.json). */
    public function analyze(array $fields): array
    {
        return $this->call('ticket/analyze', $fields);
    }

    public function payload(array $fields): array
    {
        return $this->call('ticket/payload', $fields);
    }

    public function summarize(array $context, int $timeout = 0): array
    {
        return $this->call('ticket/summarize', ['context' => $context], $timeout);
    }

    public function historicalContext(array $current, array $pastTickets): array
    {
        return $this->call('ticket/historical-context', ['current_ticket' => $current, 'past_tickets' => $pastTickets]);
    }

    public function rewrite(string $draft, string $tone, string $instruction, array $context): array
    {
        return $this->call('reply/rewrite', ['draft' => $draft, 'tone' => $tone, 'instruction' => $instruction, 'context' => $context]);
    }

    /** A refine round of the ticket panel: the revised reply only (reply/refine). $requests oldest first. */
    public function refine(string $draft, array $requests, string $tone, string $instruction, array $context, bool $fullTicket = false, array $findings = []): array
    {
        return $this->call('reply/refine', ['draft' => $draft, 'requests' => array_values($requests), 'tone' => substr($tone, 0, 60), 'instruction' => $instruction,
            'full_ticket' => $fullTicket, 'findings' => array_map(fn ($v) => mb_substr((string) $v, 0, 5000), $findings), 'context' => $context]);
    }

    public function score(string $reply, array $context): array
    {
        return $this->call('reply/score', ['reply' => $reply, 'context' => $context]);
    }

    public function canned(string $draft): array
    {
        return $this->call('canned/generate', ['draft' => $draft]);
    }

    /** Phase 3: CronProcessor insights. $maxTokens is v5's cron rule (global max_tokens, else at least 4096). */
    public function insights(array $context, int $maxTokens): array
    {
        return $this->call('insights/analyze', ['context' => $context, 'settings' => ['max_tokens' => max(1, min(32000, $maxTokens))]]);
    }

    /** Phase 3: Autopilot reply text (context includes tools_output). $route is the insights decision for this message: guide, human, settled or null. $canChange: changes can be offered on this ticket. */
    public function autopilot(array $context, string $tone, int $maxTokens, ?string $route = null, bool $canChange = false): array
    {
        return $this->call('autopilot/draft', ['context' => $context, 'tone' => substr($tone, 0, 60), 'settings' => ['max_tokens' => max(1, min(32000, $maxTokens))]]
            + ($route === null ? [] : ['route' => $route]) + ($canChange ? ['can_change' => true] : []));
    }

    /** 6.10.23: the second look at a finished Autopilot reply: pass (bool) and problems (list for staff). $context is what the writer had. */
    public function autopilotCheck(array $context, string $reply): array
    {
        return $this->call('autopilot/check', ['context' => $context, 'reply' => $reply]);
    }

    /**
     * Phase 3: incident clusters over the window's tickets (no AI, no credits). $extra carries the v2 fields
     * (v, servers, baseline_factor, window_hours); a Cloud without v2 ignores them and answers as before.
     */
    public function incidents(array $tickets, int $threshold, array $serverNames, array $extra = []): array
    {
        return $this->call('incidents/evaluate', ['tickets' => $tickets, 'threshold' => $threshold, 'server_names' => (object) $serverNames] + $extra);
    }

    /** Phase 3: metrics anomalies over local aggregates (no AI, no credits). */
    public function anomalies(array $inputs): array
    {
        return $this->call('metrics/anomalies', $inputs);
    }

    /** Case timeline: interpret marked events and optionally decorate (no AI, no credits). Short timeout: it runs on ticket view. */
    public function timeline(array $body): array
    {
        return $this->call('timeline/interpret', $body, 15);
    }

    /**
     * 6.10.25: AI text for Business reports (add-on "Business reports"). $kind is brief, reasons or draft; $body
     * carries only facts the connector worked out. The model is the one chosen for the task "business" on Cloud.
     */
    public function business(string $kind, array $body, int $timeout = 40): array
    {
        return $this->call('business/insight', ['kind' => $kind] + $body, $timeout);
    }

    /** 6.10.30: what Sahdev Cloud charged this workspace for AI in each of the last 6 months (add-on "Business reports"). */
    public function businessUsage(): array
    {
        return $this->plain($this->client->get('business/usage', 12));
    }

    /** The provider for this install from the stored settings, or null until it is connected. */
    /** Test seam: callable(): ?self, used instead of the saved connection. */
    public static $testCurrent = null;

    public static function current(): ?self
    {
        if (self::$testCurrent) {
            return (self::$testCurrent)();
        }
        try {
            $s = \WHMCS\Database\Capsule::table('tblsahdevcli_settings')->first();

            return $s ? self::forSettings((array) $s) : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Phase 4: an object with v5's generateChat($messages, $tools, $settings), so the ChatService
     * Copilot loop runs unchanged: every round goes to agent/copilot/step, where Cloud adds the
     * system prompt and calls the model. Tools still run here (SafeOpsService).
     */
    public function copilot(array $admin, array $pageContext, ?string $override)
    {
        $cloud = $this;

        return new class($cloud, $admin, $pageContext, $override) {
            private $cloud;
            private $body;
            private $round = 0;
            private $tokens = ['input' => 0, 'output' => 0];
            /** 6.9.90: rounds one message may take, as Sahdev Cloud's AI limits set them (0 = Cloud did not say). */
            private $maxRounds = 0;

            public function __construct($cloud, array $admin, array $pageContext, ?string $override)
            {
                $this->cloud = $cloud;
                $ctx = [];
                foreach (['ticket_id', 'client_id', 'service_id'] as $k) {
                    if (isset($pageContext[$k]) && is_scalar($pageContext[$k])) {
                        $ctx[$k] = (string) $pageContext[$k];
                    }
                }
                $this->body = ['admin' => $admin, 'page_context' => $ctx, 'route_override' => $override];
            }

            public function generateChat(array $messages, array $tools = [], array $settings = []): array
            {
                // The local system prompt is not used; Cloud builds it.
                if (($messages[0]['role'] ?? '') === 'system') {
                    array_shift($messages);
                }
                $settings = array_intersect_key($settings, ['model_name' => 1, 'temperature' => 1, 'max_tokens' => 1]);
                // The real round goes to a Cloud that sets the rounds (it said max_rounds); an older Cloud takes 0 to 5.
                $round = $this->maxRounds > 0 ? min(40, $this->round++) : min(5, $this->round++);
                $res = $this->cloud->step('agent/copilot/step', $this->body + ['messages' => array_values($messages), 'tools' => $tools, 'round' => $round, 'rounds' => 'cloud', 'settings' => $settings]);
                $this->tokens = (array) ($res['tokens_details'] ?? $this->tokens);
                if (isset($res['max_rounds'])) {
                    $this->maxRounds = max(2, min(30, (int) $res['max_rounds']));
                }

                return ['content' => (string) ($res['content'] ?? ''), 'tool_calls' => (array) ($res['tool_calls'] ?? [])];
            }

            /** Rounds this message may take (Sahdev Cloud's AI limits), or $default before Cloud said or when it never does. */
            public function maxRounds(int $default = 6): int
            {
                return $this->maxRounds > 0 ? $this->maxRounds : $default;
            }

            public function getLastTokenDetails(): array
            {
                return $this->tokens;
            }
        };
    }

    /** chat/reply: the live-chat answer. $fields: messages, intent flags, data blocks (contracts README). */
    public function chatReply(array $fields): array
    {
        return $this->call('chat/reply', $fields, 45);
    }

    /** chat/suggest: a staff reply draft; returns the text. */
    public function suggest(array $fields): string
    {
        return (string) $this->call('chat/suggest', $fields, 60)['text'];
    }

    /** diagnostics/plan: the LLM planner; returns the Cloud JSON (checks, tokens_details). */
    public function plan(array $fields, int $timeout): array
    {
        return $this->call('diagnostics/plan', $fields, $timeout + 10);
    }

    /** diagnostics/triage: the test method Cloud would use for this message. Short, because the ticket panel asks while staff read. */
    public function triage(array $fields): array
    {
        return $this->plain($this->client->post('diagnostics/triage', $fields, 3, false));
    }

    /** diagnostics/run: Cloud picks and runs the tests. No retry: a second run would cost the customer the same wait again. */
    public function diagnose(array $fields, int $timeout): array
    {
        return $this->plain($this->client->post('diagnostics/run', $fields, $timeout, false));
    }

    /** tools/execute: one ToolsAPI call with the vendor key; returns the v5 executeUpstreamHttp result shape. */
    public function tools(string $method, string $path, ?array $body, int $timeoutMs, int $retries): array
    {
        $fields = ['method' => $method, 'path' => $path, 'timeout_ms' => max(1, $timeoutMs), 'retries' => max(0, min(3, $retries))];
        if ($method === 'POST') {
            $fields['body'] = (object) ($body ?: []);
        }

        return (array) $this->call('tools/execute', $fields, (int) ceil($timeoutMs / 1000) + 10)['result'];
    }

    /** mcp/tools: the MCP logins Sahdev AI may use, each with the tools its mode allows (contracts/v1/mcp.md). */
    public function mcpTools(int $connectionId = 0): array
    {
        return $this->plain($this->client->get('mcp/tools' . ($connectionId > 0 ? '?connection_id=' . $connectionId : ''), 45));
    }

    /** 6.10.4 batch/summaries: summaries without hurry (half price on Claude); how many Cloud queued. */
    public function batchQueue(array $items): int
    {
        return (int) ($this->plain($this->client->post('batch/summaries', ['items' => array_values($items)], 30))['queued'] ?? 0);
    }

    /**
     * 6.10.4: the finished ones, each handed out once: [{ref, status, summary, error}]. Without a purpose Cloud hands
     * out the chat memories only, so the two collectors (ClientAi, AbisCards) never take each other's items.
     */
    public function batchCollect(string $purpose = ''): array
    {
        return (array) ($this->plain($this->client->get('batch/summaries' . ($purpose !== '' ? '?purpose=' . rawurlencode($purpose) : ''), 30))['items'] ?? []);
    }

    /**
     * Advance Business Intelligence Suite (add-on "abis", lib/Abis*.php). $kind is plan, answer or draft; the body
     * carries table and column names, or the AI's own ticket notes, never a WHMCS record. Task "abis" on Cloud.
     */
    public function abis(string $kind, array $body, int $timeout = 40): array
    {
        return $this->call('abis/insight', ['kind' => $kind] + $body, $timeout);
    }

    /** What reading 1,000 tickets costs this workspace, and what task "abis" was charged since $since (UTC). Needs no add-on. */
    public function abisUsage(string $since = ''): array
    {
        return $this->plain($this->client->get('abis/usage' . ($since !== '' ? '?since=' . rawurlencode($since) : ''), 12));
    }

    /** 6.9.88 mcp/actions: the changes Sahdev AI made through MCP in the last 48 hours, for the staff app. */
    public function mcpActions(): array
    {
        return $this->plain($this->client->get('mcp/actions', 30));
    }

    /** 6.9.82 mcp/actions/{id}/undo|redo: a fix-chat change made through MCP, undone or made again (McpChanges). Raw; not retried. */
    public function mcpAction(int $actionId, string $op, string $by): array
    {
        return $this->client->post('mcp/actions/' . $actionId . '/' . ($op === 'redo' ? 'redo' : 'undo'), ['by' => mb_strimwidth($by, 0, 100, '…')], 150, false);
    }

    /** 6.9.81 mcp/bind: one hosting account with its short-lived key (McpBinding). Raw ['code', 'json']; not retried. */
    public function mcpBind(array $fields): array
    {
        return $this->client->post('mcp/bind', $fields, 90, false);
    }

    /**
     * mcp/call: runs one MCP tool. Never retried, since a change must not run twice: the raw ['code', 'json'] comes
     * back so the caller can show Cloud's own refusal message (safe mode, add-on ended, busy).
     */
    public function mcpCall(array $fields): array
    {
        return $this->client->post('mcp/call', $fields, 150, false);
    }

    /** 6.10.2: several mcp/call at once (McpTools::runMany); answers in the same order. */
    public function mcpCallMany(array $fieldsList): array
    {
        return $this->client->postMany('mcp/call', $fieldsList, 150);
    }

    /** Phase 5 push/send: one FCM message with the vendor service account ({sent, unregistered, http_status, error}), or {verified} with validate_only. */
    public function push(array $fields): array
    {
        // Short: pushes are sent while a client's chat request waits (CloudClient also retries once on no answer).
        return $this->plain($this->client->request('POST', 'push/send', $fields, 5));
    }

    /** Phase 5 providers/models: the OpenRouter catalogue in the v5 getAvailableModels shape. */
    public function models(): array
    {
        return (array) ($this->plain($this->client->get('providers/models', 30))['models'] ?? []);
    }

    /** Phase 5: the vendor-signed staff app, served publicly by Cloud. */
    public function appUrl(): string
    {
        return rtrim(trim((string) ($this->settings['cloud_base_url'] ?? '')), '/') . '/app/android';
    }

    /** 6.10.3: one round of the customer assistant with the answer's text streamed to $onText as it is written. */
    public function stepStream(string $path, array $body, callable $onText): array
    {
        $body['settings'] = (array) ($body['settings'] ?? []) + $this->settingsSubset();
        $timeout = (int) ($this->settings['timeout'] ?? 0) > 0 ? (int) $this->settings['timeout'] + 30 : 120;

        return $this->plain($this->client->stream($path, $body + ['stream' => true], function ($event, $data) use ($onText) {
            if ($event === 'delta' && isset($data['text'])) {
                $onText((string) $data['text']);
            }
        }, $timeout));
    }

    /** @var array what every request of one Autopilot attempt carries */
    private $ticket = [];

    /** @var string why Cloud starts no new attempt at this ticket; other refusals (no AI provider, not activated) are not this */
    public $ticketLimit = '';

    /** 6.10.47: the ticket and the attempt the next requests belong to, so Cloud can hold the limits too ('' = not counted). */
    public function forTicket(int $id, string $run): void
    {
        $this->ticket = ['ticket' => ['id' => $id] + ($run === '' ? [] : ['run' => $run])];
    }

    /** One Copilot round (used by copilot()). */
    public function step(string $path, array $body): array
    {
        return $this->call($path, $body);
    }

    /** The Cloud JSON on 200, else an \Exception with the staff-facing message. */
    private function call(string $path, array $body, int $timeout = 0): array
    {
        $body += $this->ticket;
        // A call may override part of the settings subset (insights and Autopilot pass their own max_tokens).
        $body['settings'] = (array) ($body['settings'] ?? []) + $this->settingsSubset();
        if ($timeout < 1) {
            $timeout = (int) ($this->settings['timeout'] ?? 0) > 0 ? (int) $this->settings['timeout'] + 30 : 120;
        }
        return $this->plain($this->client->post($path, $body, $timeout));
    }

    /** The Cloud JSON of a 200 success, else an \Exception with the staff-facing message and the HTTP status as its code. */
    private function plain(array $resp): array
    {
        if ($resp['code'] !== 200 || ($resp['json']['status'] ?? '') !== 'success') {
            $message = CloudErrorMapper::message($resp['code'], $resp['json']);
            if (in_array($resp['json']['code'] ?? '', ['ticket_attempts', 'ticket_cost'], true)) {
                $this->ticketLimit = $message;
            }
            throw new \Exception($message, (int) $resp['code']);
        }

        return $resp['json'];
    }

    /** Only the settings Cloud needs; prompts and providers are not sent from here. */
    private function settingsSubset(): array
    {
        $out = [
            'temperature' => max(0.0, min(2.0, (float) ($this->settings['temperature'] ?? 0.7))),
            'max_tokens' => max(1, min(32000, (int) ($this->settings['max_tokens'] ?? 2048))),
            'tone_default' => substr((string) ($this->settings['tone_default'] ?? 'Professional'), 0, 60),
        ];
        if ((int) ($this->settings['timeout'] ?? 0) > 0) {
            $out['timeout'] = max(5, min(300, (int) $this->settings['timeout']));
        }

        return $out;
    }

    /**
     * Context as Cloud validates it: the keys the ported providers read, messages with a date key.
     * Anything else TicketDataExtractor adds (emails, ids, signatures) stays in WHMCS.
     */
    public static function context(array $context): array
    {
        $keep = ['subject', 'client_name', 'purpose', 'department', 'services_summary', 'attachments_text', 'admin_notes', 'tools_output', 'invoices_summary', 'addons_summary', 'custom_fields_summary'];
        $out = [];
        foreach ($keep as $k) {
            if (isset($context[$k]) && $context[$k] !== '') {
                $out[$k] = is_scalar($context[$k]) ? (string) $context[$k] : json_encode($context[$k]);
            }
        }
        // Context Engine 4: the client's safe items (ClientMemory::forAi), and what a memory request may teach.
        if (!empty($context['client_memory']) && is_array($context['client_memory'])) {
            $out['client_memory'] = array_values($context['client_memory']);
        }
        if (!empty($context['learn'])) {
            $out['learn'] = true;
        }
        if (!empty($context['learn']) || ($context['purpose'] ?? '') === 'client_profile') {
            $out['known'] = array_values((array) ($context['known'] ?? []));
        }
        $out['messages'] = [];
        foreach ((array) ($context['messages'] ?? []) as $m) {
            $msg = ['admin' => !empty($m['admin']), 'date' => isset($m['date']) ? (string) $m['date'] : null, 'message' => (string) ($m['message'] ?? '')];
            if (isset($m['user'])) {
                $msg['user'] = (string) $m['user'];
            }
            $out['messages'][] = $msg;
        }
        if (!empty($context['attachments_images']) && is_array($context['attachments_images'])) {
            $out['attachments_images'] = [];
            foreach (array_slice($context['attachments_images'], 0, 10) as $img) {
                if (!empty($img['url'])) {
                    $out['attachments_images'][] = ['url' => (string) $img['url'], 'source' => (string) ($img['source'] ?? '')];
                }
            }
        }

        return $out;
    }
}
