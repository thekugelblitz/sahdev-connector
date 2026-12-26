<?php

namespace SahdevCloud\Modules\ToolsExecution;

use Carbon\Carbon;
use WHMCS\Database\Capsule;


require_once dirname(__DIR__, 2) . '/lib/TicketDataExtractor.php';

require_once dirname(__DIR__, 2) . '/lib/DiagnosticWorkflow.php';

class ToolsExecutionService
{
    public const DEFAULT_BASE_URL = 'https://toolsapi.2hs.in';
    public const DEFAULT_OPENAPI_URL = 'https://toolsapi.2hs.in/openapi.json';
    private const OPENAPI_REF_FILE = 'toolsapi-2hs-in-openapi.json';
    private const TASK_LOCK_KEY = 'tools_execution_cron_lock_until';

    /** How the tests of this request were chosen, for the ticket panel's status line. */
    public static $methodLine = '';

    public static function isEnabled(): bool
    {
        self::ensureSchema();
        $settings = Capsule::table('tblsahdevcli_settings')->first();
        return !empty($settings) && (int) ($settings->tools_execution_enabled ?? 0) === 1;
    }

    public static function runCron(bool $verbose = false): array
    {
        $service = new self();
        return $service->run($verbose);
    }

    public static function runTicket(int $ticketId, int $adminId = 0, bool $force = false, array $options = []): array
    {
        $service = new self();
        return $service->processTicket($ticketId, $adminId, $force, $options);
    }

    public static function listOperations(): array
    {
        self::ensureSchema();
        $service = new self();
        $allowed = $service->allowedOperations();
        $ops = [];
        foreach ($allowed as $row) {
            [$method, $path] = explode(' ', $row, 2);
            $ops[] = ['method' => strtoupper($method), 'path' => $path];
        }
        return $ops;
    }

    public static function inferSmartValues(int $ticketId, int $adminId = 0): array
    {
        self::ensureSchema();
        $extractor = new \SahdevCloud\Lib\TicketDataExtractor($ticketId, $adminId);
        $ctx = $extractor->getContext(false);
        $blob = trim(
            (string) ($ctx['subject'] ?? '') . "\n" .
            (string) ($ctx['services_summary'] ?? '') . "\n" .
            implode("\n", array_map(function ($m) {
                return (string) ($m['message'] ?? '');
            }, array_slice((array) ($ctx['messages'] ?? []), -10)))
        );

        preg_match_all('/\b(?:\d{1,3}\.){3}\d{1,3}\b/', $blob, $ipMatches);
        preg_match_all('/\b([a-z0-9][a-z0-9-]*\.[a-z]{2,})\b/i', $blob, $domainMatches);
        preg_match_all('/\bhttps?:\/\/[^\s<>"\']+/i', $blob, $urlMatches);

        $ips = array_values(array_unique($ipMatches[0] ?? []));
        $domains = array_values(array_unique(array_map('strtolower', $domainMatches[1] ?? [])));
        $urls = array_values(array_unique($urlMatches[0] ?? []));

        return [
            'ips' => array_slice($ips, 0, 20),
            'domains' => array_slice($domains, 0, 20),
            'urls' => array_slice($urls, 0, 20),
            'default_domain' => $domains[0] ?? '',
            'default_ip' => $ips[0] ?? '',
            'default_url' => $urls[0] ?? '',
        ];
    }

    public static function runManualTool(
        int $ticketId,
        int $adminId,
        string $method,
        string $path,
        array $pathParams = [],
        array $query = [],
        array $body = []
    ): array {
        if (\SahdevCloud\Lib\DiagnosticPolicy::get()['emergency_stop']) {
            throw new \RuntimeException('Diagnostic emergency stop is enabled.');
        }
        self::ensureSchema();
        $service = new self();
        $settings = $service->settings();
        if (empty($settings) || (int) ($settings->tools_execution_enabled ?? 0) !== 1) {
            throw new \Exception('Tools execution disabled.');
        }
        // ToolsAPI runs through Sahdev Cloud with the vendor key; no local key is needed.
        $cloud = \SahdevCloud\Lib\Cloud\CloudProvider::required((array) $settings);

        $method = strtoupper(trim($method));
        if (!in_array($method, ['GET', 'POST'], true)) {
            throw new \Exception('Unsupported method.');
        }
        $path = trim($path);
        if ($path === '') {
            throw new \Exception('Path is required.');
        }

        $allowed = $service->allowedOperations();
        if (!$service->isAllowedOperation($allowed, $method, $path)) {
            throw new \Exception('Operation is not allowed by OpenAPI allowlist.');
        }

        $finalPath = $service->applyPathParams($path, $pathParams, $ticketId);
        $sharedTool = \SahdevCloud\Lib\LiveChatToolService::matchOperation($method, $finalPath);
        if ($sharedTool && in_array($sharedTool['tool'], \SahdevCloud\Lib\DiagnosticPolicy::get()['disabled_tools'], true)) {
            throw new \RuntimeException('This diagnostic tool is disabled.');
        }
        $baseUrl = rtrim((string) ($settings->tools_api_base_url ?: self::DEFAULT_BASE_URL), '/');
        $url = $baseUrl . $finalPath;
        
        // Detailed Debug Trace
        try {
            Capsule::table('tblsahdevcli_module_logs')->insert([
                'level' => 'debug',
                'source' => 'ToolsExecutionService::runManualTool',
                'message' => self::sanitizeLogMessage(sprintf('Manual Execution Start: [%s] path=%s, finalPath=%s, url=%s', $method, $path, $finalPath, $url)),
                'ticket_id' => $ticketId,
                'created_at' => Carbon::now(),
            ]);
        } catch (\Throwable $e) {}

        $timeout = max(5, min(60, (int) ($settings->tools_request_timeout_sec ?? 60)));

        $ticket = Capsule::table('tbltickets')->where('id', $ticketId)->first();
        $lastReply = (string) ($ticket->lastreply ?? '');
        $suggestionId = Capsule::table('tblsahdevcli_tool_suggestions')->insertGetId([
            'ticket_id' => $ticketId,
            'ticket_last_reply_at' => $lastReply !== '' ? $lastReply : null,
            'status' => 'manual',
            'model_name' => 'manual-admin',
            'suggestions_json' => json_encode([[
                'method' => $method,
                'path' => $path,
                'path_params' => $pathParams,
                'query' => $query,
                'body' => $body,
                'reason' => 'Manual admin tool execution',
            ]]),
            'ai_prompt_excerpt' => 'Manual tool execution from ticket page',
            'created_at' => Carbon::now(),
            'updated_at' => Carbon::now(),
        ]);

        $sharedResult = null;
        if ($sharedTool) {
            $sharedResult = \SahdevCloud\Lib\LiveChatToolService::executeToolCall(
                $sharedTool['tool'], array_merge($query, $sharedTool['args']), $ticketId,
                (int) ($ticket->userid ?? 0), 'tickets', microtime(true) + $timeout
            );
            $exec = ['status'=>$sharedResult['success'] ? 'ok' : 'error', 'http_status'=>0,
                'body'=>'', 'error'=>$sharedResult['error'] ?? '', 'cached'=>$sharedResult['cached']];
        } else {
            $exec = $service->executeOnCloud($cloud, $finalPath, $method, $query, $body, $timeout);
        }
        
        // Log detailed execution info for debugging
        try {
            Capsule::table('tblsahdevcli_module_logs')->insert([
                'level' => 'debug',
                'source' => 'ToolsExecutionService::runManualTool',
                'message' => self::sanitizeLogMessage(sprintf('Manual Run: [%s %s] URL=%s Status=%s Code=%d', $method, $path, $url, $exec['status'], $exec['http_status'])),
                'ticket_id' => $ticketId,
                'created_at' => Carbon::now(),
            ]);
        } catch (\Throwable $e) {}

        $normalized = $sharedResult ? ['summary'=>$sharedResult['summary'], 'json'=>'', 'status'=>$sharedResult['success'] ? 'normalized' : 'failed']
            : $service->normalizeOutput($method, $finalPath, (string) ($exec['body'] ?? ''), (array) $settings);
        
        // Detailed Debug Trace: Log final result
        try {
            Capsule::table('tblsahdevcli_module_logs')->insert([
                'level' => 'debug',
                'source' => 'ToolsExecutionService::runManualTool',
                'message' => self::sanitizeLogMessage(sprintf('Manual Execution Result: [%s] Status=%s Code=%d BodyExcerpt=%.200s', $finalPath, $exec['status'], $exec['http_status'], $exec['body'])),
                'ticket_id' => $ticketId,
                'created_at' => Carbon::now(),
            ]);
        } catch (\Throwable $e) {}
        $timelineRunId = Capsule::table('tblsahdevcli_tool_runs')->insertGetId([
            'suggestion_id' => $suggestionId,
            'ticket_id' => $ticketId,
            'method' => $method,
            'path' => $finalPath,
            'request_query_json' => self::truncateForStorage(json_encode($query)),
            'request_body_json' => self::truncateForStorage(json_encode($body)),
            'status' => $exec['status'],
            'http_status' => (int) ($exec['http_status'] ?? 0),
            'response_body' => self::truncateForStorage((string) ($exec['body'] ?? '')),
            'normalized_summary' => (string) ($normalized['summary'] ?? ''),
            'normalized_json' => (string) ($normalized['json'] ?? ''),
            'normalization_status' => (string) ($normalized['status'] ?? 'raw'),
            'normalization_error' => (string) ($normalized['error'] ?? ''),
            'error_message' => (string) ($exec['error'] ?? ''),
            'created_at' => Carbon::now(),
            'updated_at' => Carbon::now(),
        ]);

        \SahdevCloud\Lib\CaseTimeline::capture($ticketId, 'tools_execution', (string)$timelineRunId, [
            'status'=>(string)($exec['status'] ?? 'unknown'),
            'summary'=>(string)($normalized['summary'] ?? ''),
        ]);

        Capsule::table('tblsahdevcli_tool_suggestions')->where('id', $suggestionId)->update([
            'status' => 'manual-executed',
            'updated_at' => Carbon::now(),
        ]);

        return ['status' => $exec['status'] === 'ok' ? 'success' : 'error', 'suggestion_id' => $suggestionId, 'execution' => $exec];
    }

    public static function getLatestRunSummary(int $ticketId): ?array
    {
        self::ensureSchema();
        $row = Capsule::table('tblsahdevcli_tool_suggestions')
            ->where('ticket_id', $ticketId)
            ->orderBy('id', 'desc')
            ->first();

        if (!$row) {
            return null;
        }

        $suggestions = json_decode((string) $row->suggestions_json, true);
        if (!is_array($suggestions)) {
            $suggestions = [];
        }

        $runs = Capsule::table('tblsahdevcli_tool_runs')
            ->where('suggestion_id', $row->id)
            ->orderBy('id', 'asc')
            ->get();

        return [
            'suggestion_id' => (int) $row->id,
            'ticket_id' => (int) $row->ticket_id,
            'status' => (string) $row->status,
            'model_name' => (string) ($row->model_name ?? ''),
            'suggestions' => $suggestions,
            'runs' => $runs,
            'created_at' => (string) $row->created_at,
            'updated_at' => (string) $row->updated_at,
        ];
    }

    /** $options: method and automatic, see DiagnosticWorkflow::run(). */
    public static function ticketEvidence(int $ticketId, bool $force = false, array $options = []): array
    {
        try {
            $ticket = Capsule::table('tbltickets')->where('id', $ticketId)->first();
            if (!$ticket) return [];
            $message = Capsule::table('tblticketreplies')->where('tid', $ticketId)->where('admin', '')->orderBy('id', 'desc')->first();
            $text = $message ? (string) $message->message : (string) $ticket->message;
            $turn = $message ? 'reply:' . $message->id : 'ticket:' . $ticketId;
            if ($force) $turn .= ':manual:' . microtime(true);
            $options += self::ticketBackground($ticketId, $ticket, $message) + ['signals' => self::ticketSignals($ticketId, $ticket), 'fresh' => $force && empty($options['automatic'])];
            // The reply AI reads the ticket's pictures; this workflow cannot, so it must not ask for an address the picture may show.
            if (\SahdevCloud\Lib\DiagnosticWorkflow::carriesPicture((string) (($message ?: $ticket)->attachment ?? ''), $text)) $options['pictures'] = true;
            $evidence = \SahdevCloud\Lib\DiagnosticWorkflow::run(strip_tags($text), 'tickets', $ticketId, (int) $ticket->userid, $turn, $options);
            self::$methodLine = (string) ($evidence['method_line'] ?? '');
            return $evidence;
        } catch (\Throwable $e) { return ['status'=>'unavailable', 'notice'=>'Diagnostics unavailable; do not claim live verification.']; }
    }

    /** Where the address may be when the newest message has none: earlier customer messages, the subject, the linked service. */
    private static function ticketBackground(int $ticketId, $ticket, $message): array
    {
        $out = ['background' => [], 'service_domain' => ''];
        try {
            if ($message) {
                foreach (Capsule::table('tblticketreplies')->where('tid', $ticketId)->where('admin', '')->where('id', '<', $message->id)->orderBy('id', 'desc')->limit(5)->get(['message']) as $row) {
                    $out['background'][] = strip_tags((string) $row->message);
                }
                $out['background'][] = strip_tags((string) $ticket->message);
            }
            $out['background'][] = (string) ($ticket->title ?? '');
            // WHMCS links a ticket to a service as "S12" or to a domain as "D34"; a link to another client's service is ignored.
            if (preg_match('/^([SD])(\d+)$/D', (string) ($ticket->service ?? ''), $m) && (int) $ticket->userid > 0) {
                $out['service_domain'] = (string) Capsule::table($m[1] === 'S' ? 'tblhosting' : 'tbldomains')->where('id', (int) $m[2])->where('userid', (int) $ticket->userid)->value('domain');
            }
        } catch (\Throwable $e) { /* the newest message alone still works */ }
        return $out;
    }

    /** What helps Cloud size up the ticket besides its text. */
    private static function ticketSignals(int $ticketId, $ticket): array
    {
        $out = ['priority' => substr((string) ($ticket->urgency ?? ''), 0, 40)];
        try {
            $out['customer_replies'] = (int) Capsule::table('tblticketreplies')->where('tid', $ticketId)->where('admin', '')->count();
            $out['urgency'] = substr((string) Capsule::table('tblsahdevcli_sentiment')->where('ticket_id', $ticketId)->value('urgency'), 0, 40);
        } catch (\Throwable $e) { /* the text and the priority are enough */ }
        return $out;
    }

    /** The ticket panel's "Test method" list: what Cloud would use for this ticket. Hidden while tests are off here or the workspace is on Today's way. */
    public static function diagnosticMethod(int $ticketId): array
    {
        $hidden = ['show' => false];
        $policy = \SahdevCloud\Lib\DiagnosticPolicy::get();
        $ticket = Capsule::table('tbltickets')->where('id', $ticketId)->first();
        if (!$ticket || !self::isEnabled() || !$policy['enabled'] || $policy['emergency_stop'] || !$policy['tickets']) return $hidden;
        $cloud = \SahdevCloud\Lib\Cloud\CloudProvider::current();
        if (!$cloud) return $hidden;
        $names = \SahdevCloud\Lib\DiagnosticWorkflow::METHODS;
        try {
            $message = Capsule::table('tblticketreplies')->where('tid', $ticketId)->where('admin', '')->orderBy('id', 'desc')->first();
            $res = $cloud->triage(['channel' => 'tickets', 'text' => mb_substr(\SahdevCloud\Lib\CaseTimeline::outbound(strip_tags((string) ($message ? $message->message : $ticket->message)), Capsule::table('tblsahdevcli_settings')->first()), 0, 20000),
                'signals' => self::ticketSignals($ticketId, $ticket)]);
        } catch (\Throwable $e) {
            // Cloud decides at run time; an older Cloud (404) has no methods to choose from.
            return (int) $e->getCode() === 404 ? $hidden : ['show' => true, 'label' => 'As set in Sahdev Cloud', 'allowed' => array_keys($names), 'methods' => $names, 'note' => ''];
        }
        if (($res['method'] ?? 'install') === 'install') return $hidden;
        return ['show' => true, 'label' => (($res['setting'] ?? '') === 'auto' ? 'Auto: ' : 'Your setting: ') . ($names[$res['method']] ?? $res['method']),
            'allowed' => (array) ($res['allowed_methods'] ?? []), 'methods' => $names, 'note' => trim(implode(' ', (array) ($res['reasons'] ?? [])) . ' ' . ($res['note'] ?? ''))];
    }

    public static function diagnosticContext(int $ticketId, bool $force = false, array $options = []): string
    {
        return \SahdevCloud\Lib\DiagnosticWorkflow::promptBlock(self::ticketEvidence($ticketId, $force, $options));
    }

    public static function buildPromptContextBlock(int $ticketId, bool $refresh = false, array $options = []): string
    {
        $v5 = $refresh ? self::diagnosticContext($ticketId, false, $options) : '';
        $summary = self::getLatestRunSummary($ticketId);
        if (!$summary || ($v5 !== '' && ($summary['model_name'] ?? '') === 'v5 shared diagnostics')) {
            return $v5;
        }
        $includeRawFallback = false;
        try {
            $settings = Capsule::table('tblsahdevcli_settings')->first();
            if ($settings) {
                $includeRawFallback = false;
            }
        } catch (\Throwable $e) {
        }

        $lines = [];
        $lines[] = "=== TOOLS EXECUTION RESULTS (AUTO-RUN) ===";
        $lines[] = "Status: " . $summary['status'] . "; recorded at " . $summary['created_at'] . ". Historical evidence; not a fresh check.";
        if (!empty($summary['model_name'])) {
            $lines[] = "Suggestion model: " . $summary['model_name'];
        }

        $suggestions = $summary['suggestions'] ?? [];
        if (!empty($suggestions)) {
            $lines[] = "Suggested tools:";
            foreach (array_slice($suggestions, 0, 8) as $idx => $s) {
                $method = strtoupper((string) ($s['method'] ?? 'GET'));
                $path = (string) ($s['path'] ?? '');
                $reason = trim((string) ($s['reason'] ?? ''));
                $lines[] = ($idx + 1) . ". {$method} {$path}" . ($reason !== '' ? " - {$reason}" : '');
            }
        }

        $runs = $summary['runs'] ?? [];
        if (!empty($runs)) {
            $lines[] = "Tool outputs:";
            foreach ($runs as $run) {
                $method = strtoupper((string) ($run->method ?? 'GET'));
                $path = (string) ($run->path ?? '');
                $statusCode = (int) ($run->http_status ?? 0);
                $status = (string) ($run->status ?? 'unknown');
                $lines[] = "- {$method} {$path} => status={$status}, http={$statusCode}";
                $readable = trim((string) ($run->normalized_summary ?? ''));
                if ($readable !== '') {
                    $lines[] = "  readable: " . $readable;
                }
                $body = trim((string) ($run->response_body ?? ''));
                if ($body !== '' && $includeRawFallback) {
                    $limit = 1500;
                    if (strlen($body) > $limit) {
                        $body = substr($body, 0, $limit) . '... [raw truncated]';
                    }
                    $lines[] = "  raw: " . $body;
                }
            }
        }

        $body = $v5 . "\n" . implode("\n", $lines);
        try {
            $tpl = Capsule::table('tblsahdevcli_prompt_templates')
                ->where('prompt_key', 'tools_reply_context_wrapper')
                ->value('content');
            if (is_string($tpl) && trim($tpl) !== '') {
                return str_replace('{{TOOLS_EVIDENCE}}', $body, $tpl);
            }
        } catch (\Throwable $e) {
            // Non-fatal: default wrapper below.
        }

        return $body;
    }

    private function run(bool $verbose = false): array
    {
        self::ensureSchema();
        $result = [
            'queued' => 0,
            'processed' => 0,
            'failed' => 0,
            'errors' => [],
        ];

        $policy = \SahdevCloud\Lib\DiagnosticPolicy::get();
        if (!self::isEnabled() || !$policy['enabled'] || !$policy['tickets'] || $policy['emergency_stop']) {
            $result['errors'][] = 'Tools execution is disabled.';
            return $result;
        }

        if (!$this->acquireLock()) {
            $result['errors'][] = 'Tools cron lock is active.';
            return $result;
        }

        try {
            $settings = $this->settings();
            $maxPerRun = max(1, min(50, (int) ($settings->tools_cron_max_per_run ?? 10)));
            $statuses = $this->ticketStatuses($settings);
            $queue = $this->queueTickets($statuses, $maxPerRun);
            $result['queued'] = count($queue);

            foreach ($queue as $ticketId) {
                try {
                    $this->processTicket((int) $ticketId, 0, false);
                    $result['processed']++;
                } catch (\Throwable $e) {
                    $result['failed']++;
                    $result['errors'][] = "Ticket #{$ticketId}: " . $e->getMessage();
                }
            }

            $this->saveHeartbeat($result);
        } finally {
            $this->releaseLock();
        }

        return $result;
    }

    private function processTicket(int $ticketId, int $adminId, bool $force, array $options = []): array
    {
        self::ensureSchema();
        $ticket = Capsule::table('tbltickets')->where('id', $ticketId)->first();
        if (!$ticket) throw new \RuntimeException('Ticket not found.');
        $lastReply = (string) ($ticket->lastreply ?? '');
        $previous = Capsule::table('tblsahdevcli_tool_suggestions')->where('ticket_id', $ticketId)->orderBy('id', 'desc')->first();
        if (!$force && empty($options['method']) && $previous && (string) $previous->ticket_last_reply_at === $lastReply) return ['status'=>'skipped'];
        $evidence = self::ticketEvidence($ticketId, $force, $options);
        $now = Carbon::now();
        $suggestionId = Capsule::table('tblsahdevcli_tool_suggestions')->insertGetId([
            'ticket_id'=>$ticketId, 'ticket_last_reply_at'=>$lastReply ?: null,
            'status'=>$evidence['status'] ?? 'disabled', 'model_name'=>'v5 shared diagnostics',
            'suggestions_json'=>json_encode([]), 'ai_prompt_excerpt'=>'Shared scoped diagnostic workflow',
            'created_at'=>$now, 'updated_at'=>$now,
        ]);
        foreach ($evidence['checks'] ?? [] as $check) {
            Capsule::table('tblsahdevcli_tool_runs')->insert([
                'suggestion_id'=>$suggestionId, 'ticket_id'=>$ticketId, 'method'=>'GET', 'path'=>$check['tool'],
                'status'=>$check['success'] ? 'ok' : 'error', 'http_status'=>0,
                'normalized_summary'=>$check['evidence'], 'normalization_status'=>'v5',
                'created_at'=>$now, 'updated_at'=>$now,
            ]);
        }
        return ['status'=>($evidence['status'] ?? '') === 'unavailable' ? 'error' : 'success', 'suggestion_id'=>$suggestionId, 'evidence'=>$evidence];
    }

    private function settings()
    {
        self::ensureSchema();
        return Capsule::table('tblsahdevcli_settings')->first();
    }

    private static function ensureSchema(): void
    {
        try {
            if (Capsule::schema()->hasTable('tblsahdevcli_settings')) {
                try {
                    Capsule::table('tblsahdevcli_settings')->select('tools_execution_enabled')->first();
                } catch (\Throwable $e) {
                    Capsule::schema()->table('tblsahdevcli_settings', function ($table) {
                        $table->boolean('tools_execution_enabled')->default(0);
                        $table->string('tools_api_base_url', 255)->default('https://toolsapi.2hs.in');
                        $table->string('tools_openapi_url', 2048)->default(self::DEFAULT_OPENAPI_URL);
                        $table->text('tools_api_key_encrypted')->nullable();
                        $table->integer('tools_max_tools_per_ticket')->default(50);
                        $table->integer('tools_request_timeout_sec')->default(60);
                        $table->integer('tools_request_retry_count')->default(3);
                        $table->integer('tools_cron_max_per_run')->default(10);
                        $table->string('tools_cron_statuses', 512)->nullable();
                        $table->text('tools_filter_domains')->nullable();
                        $table->text('tools_filter_ips')->nullable();
                        $table->text('tools_filter_emails')->nullable();
                        $table->boolean('tools_normalize_enabled')->default(1);
                        $table->boolean('tools_include_raw_fallback')->default(1);
                        $table->timestamp('tools_cron_last_run_at')->nullable();
                        $table->string('tools_cron_last_message', 512)->nullable();
                        $table->timestamp('tools_execution_cron_lock_until')->nullable();
                    });
                }
            }
        } catch (\Throwable $e) {
            // Never hard-fail on schema guard.
        }

        try {
            if (!Capsule::schema()->hasTable('tblsahdevcli_tool_suggestions')) {
                Capsule::schema()->create('tblsahdevcli_tool_suggestions', function ($table) {
                    $table->increments('id');
                    $table->integer('ticket_id')->unsigned()->index();
                    $table->timestamp('ticket_last_reply_at')->nullable();
                    $table->string('status', 32)->default('suggested');
                    $table->string('model_name', 255)->nullable();
                    $table->longText('suggestions_json')->nullable();
                    $table->longText('ai_prompt_excerpt')->nullable();
                    $table->timestamps();
                });
            }
        } catch (\Throwable $e) {
            // Never hard-fail on schema guard.
        }

        try {
            if (!Capsule::schema()->hasTable('tblsahdevcli_tool_runs')) {
                Capsule::schema()->create('tblsahdevcli_tool_runs', function ($table) {
                    $table->increments('id');
                    $table->integer('suggestion_id')->unsigned()->index();
                    $table->integer('ticket_id')->unsigned()->index();
                    $table->string('method', 16);
                    $table->string('path', 1024);
                    $table->longText('request_query_json')->nullable();
                    $table->longText('request_body_json')->nullable();
                    $table->string('status', 32)->default('ok');
                    $table->integer('http_status')->nullable();
                    $table->longText('response_body')->nullable();
                    $table->longText('normalized_summary')->nullable();
                    $table->longText('normalized_json')->nullable();
                    $table->string('normalization_status', 32)->nullable();
                    $table->text('normalization_error')->nullable();
                    $table->text('error_message')->nullable();
                    $table->timestamps();
                });
            }
        } catch (\Throwable $e) {
            // Never hard-fail on schema guard.
        }

        // Upgrade-safe settings columns
        try {
            Capsule::table('tblsahdevcli_settings')->select('tools_normalize_enabled')->first();
        } catch (\Throwable $e) {
            try {
                Capsule::schema()->table('tblsahdevcli_settings', function ($table) {
                    $table->boolean('tools_normalize_enabled')->default(1);
                    $table->boolean('tools_include_raw_fallback')->default(1);
                });
            } catch (\Throwable $ignored) {
            }
        }
        try {
            Capsule::table('tblsahdevcli_settings')->select('tools_openapi_url')->first();
        } catch (\Throwable $e) {
            try {
                Capsule::schema()->table('tblsahdevcli_settings', function ($table) {
                    $table->string('tools_openapi_url', 2048)->default(self::DEFAULT_OPENAPI_URL);
                });
            } catch (\Throwable $ignored) {
            }
        }

        try {
            Capsule::table('tblsahdevcli_settings')->select('context_enrichment_enabled')->first();
        } catch (\Throwable $e) {
            try {
                Capsule::schema()->table('tblsahdevcli_settings', function ($table) {
                    $table->boolean('context_enrichment_enabled')->default(1);
                    $table->integer('context_enrichment_max_chars')->default(2500);
                    $table->boolean('context_enrichment_invoices')->default(1);
                    $table->boolean('context_enrichment_domains')->default(1);
                    $table->boolean('context_enrichment_addons')->default(1);
                    $table->boolean('context_enrichment_custom_fields')->default(1);
                    $table->boolean('context_enrichment_client_notes')->default(0);
                    $table->text('context_enrichment_custom_field_allowlist')->nullable();
                });
            } catch (\Throwable $ignored) {
            }
        }

        try {
            Capsule::table('tblsahdevcli_settings')->select('scrub_phones')->first();
        } catch (\Throwable $e) {
            try {
                Capsule::schema()->table('tblsahdevcli_settings', function ($table) {
                    $table->boolean('scrub_phones')->default(1);
                });
            } catch (\Throwable $ignored) {
            }
        }

        try {
            Capsule::table('tblsahdevcli_module_logs')->first();
        } catch (\Throwable $e) {
            try {
                Capsule::schema()->create('tblsahdevcli_module_logs', function ($table) {
                    $table->increments('id');
                    $table->string('level', 16)->index();
                    $table->string('source', 128)->index();
                    $table->text('message');
                    $table->integer('ticket_id')->unsigned()->nullable()->index();
                    $table->timestamp('created_at')->useCurrent()->index();
                });
            } catch (\Throwable $ignored) {
            }
        }

        // Upgrade-safe output normalization columns
        try {
            Capsule::table('tblsahdevcli_tool_runs')->select('normalized_summary')->first();
        } catch (\Throwable $e) {
            try {
                Capsule::schema()->table('tblsahdevcli_tool_runs', function ($table) {
                    $table->longText('normalized_summary')->nullable();
                    $table->longText('normalized_json')->nullable();
                    $table->string('normalization_status', 32)->nullable();
                    $table->text('normalization_error')->nullable();
                });
            } catch (\Throwable $ignored) {
            }
        }
    }

    private function queueTickets(array $statuses, int $maxPerRun): array
    {
        return Capsule::table('tbltickets as t')
            ->whereIn('t.status', $statuses)
            ->whereNotExists(function ($q) {
                $q->select(Capsule::raw('1'))->from('tblsahdevcli_tool_suggestions as s')
                    ->whereRaw('s.ticket_id = t.id')
                    ->whereRaw("COALESCE(s.ticket_last_reply_at, '1970-01-01') >= COALESCE(t.lastreply, '1970-01-01')");
            })
            ->orderBy('t.lastreply', 'asc')
            ->limit($maxPerRun)
            ->pluck('t.id')
            ->toArray();
    }

    private function ticketStatuses($settings): array
    {
        $raw = trim((string) ($settings->tools_cron_statuses ?? ''));
        if ($raw === '') {
            return ['Customer-Reply', 'Awaiting Reply', 'Open'];
        }
        return array_values(array_filter(array_map('trim', explode(',', $raw))));
    }

    private function allowedOperations(): array
    {
        $raw = $this->loadOpenApiRaw();
        if ($raw === '') {
            return [];
        }
        $json = json_decode((string) $raw, true);
        if (!is_array($json) || !isset($json['paths'])) {
            return [];
        }
        $allowed = [];
        foreach ($json['paths'] as $path => $ops) {
            if (!is_array($ops)) {
                continue;
            }
            foreach ($ops as $method => $_def) {
                $allowed[] = strtoupper((string) $method) . ' ' . (string) $path;
            }
        }
        return $allowed;
    }

    private function loadOpenApiRaw(): string
    {
        $root = dirname(__DIR__, 2);
        $file = $root . DIRECTORY_SEPARATOR . self::OPENAPI_REF_FILE;
        if (!is_file($file)) {
            return '';
        }
        $local = @file_get_contents($file);
        return is_string($local) ? $local : '';
    }

    private function isAllowedOperation(array $allowed, string $method, string $path): bool
    {
        $key = strtoupper($method) . ' ' . $path;
        if (in_array($key, $allowed, true)) {
            return true;
        }
        foreach ($allowed as $item) {
            [$m, $p] = explode(' ', $item, 2);
            if ($m !== strtoupper($method)) {
                continue;
            }
            $regex = '#^' . preg_replace('/\{[^}]+\}/', '[^/]+', preg_quote($p, '#')) . '$#';
            if (preg_match($regex, $path)) {
                return true;
            }
        }
        return false;
    }

    /** executeHttp through Sahdev Cloud's ToolsAPI proxy: same request, same result shape, no retries. */
    private function executeOnCloud(\SahdevCloud\Lib\Cloud\CloudProvider $cloud, string $path, string $method, array $query, array $body, int $timeout): array
    {
        if (!empty($query)) {
            $path .= (strpos($path, '?') === false ? '?' : '&') . http_build_query($query);
        }
        try {
            $r = $cloud->tools($method, $path, $method === 'POST' ? $body : null, $timeout * 1000, 0);
        } catch (\Throwable $e) {
            return ['status' => 'error', 'http_status' => 0, 'body' => '', 'error' => $e->getMessage()];
        }
        $code = (int) ($r['http_status'] ?? 0);

        return [
            'status' => ($r['status'] ?? '') !== 'ok' || $code < 200 || $code >= 300 ? 'error' : 'ok',
            'http_status' => $code,
            'body' => (string) ($r['body'] ?? ''),
            'error' => (string) ($r['error'] ?? ''),
        ];
    }

    private function normalizeOutput(string $method, string $path, string $rawBody, array $settings): array
    {
        $decoded = \SahdevCloud\Lib\DiagnosticEvidence::decode($path, $rawBody);
        if ($method === 'GET') return ['status'=>$decoded['valid'] ? 'normalized' : 'unavailable', 'summary'=>\SahdevCloud\Lib\DiagnosticEvidence::summary('manual', $path, $rawBody, $path), 'json'=>'', 'error'=>$decoded['error'] ?? ''];

        $normalizeEnabled = !array_key_exists('tools_normalize_enabled', $settings) || (int) ($settings['tools_normalize_enabled'] ?? 1) === 1;
        $includeRawFallback = !array_key_exists('tools_include_raw_fallback', $settings) || (int) ($settings['tools_include_raw_fallback'] ?? 1) === 1;
        if (!$normalizeEnabled) {
            return ['status' => 'disabled', 'summary' => '', 'json' => '', 'error' => ''];
        }

        try {
            $decoded = json_decode($rawBody, true);
            $summary = '';
            $normalized = [];

            if (is_array($decoded)) {
                if (strpos($path, '/ssl/') === 0) {
                    $valid = isset($decoded['is_valid']) ? (string) json_encode($decoded['is_valid']) : 'unknown';
                    $days = isset($decoded['days_remaining']) ? (string) $decoded['days_remaining'] : 'unknown';
                    $cn = (string) ($decoded['subject']['commonName'] ?? '');
                    $issuer = (string) ($decoded['issuer']['commonName'] ?? '');
                    $sanCount = is_array($decoded['san'] ?? null) ? count($decoded['san']) : 0;
                    $summary = 'SSL: valid=' . $valid . ', expires_in_days=' . $days
                        . ($cn !== '' ? ', cn=' . $cn : '')
                        . ($issuer !== '' ? ', issuer=' . $issuer : '')
                        . ($sanCount > 0 ? ', san_count=' . $sanCount : '')
                        . '.';
                    $normalized = [
                        'type' => 'ssl',
                        'is_valid' => $decoded['is_valid'] ?? null,
                        'days_remaining' => $decoded['days_remaining'] ?? null,
                        'common_name' => $cn,
                        'issuer' => $decoded['issuer'] ?? null,
                        'san_count' => $sanCount,
                    ];
                } elseif (strpos($path, '/dns/') === 0) {
                    $records = $decoded['records'] ?? [];
                    $count = is_array($records) ? count($records) : 0;
                    $samples = [];
                    if (is_array($records)) {
                        foreach (array_slice($records, 0, 3) as $rec) {
                            if (!is_array($rec)) {
                                continue;
                            }
                            $rtype = (string) ($rec['type'] ?? '');
                            $rvalue = (string) ($rec['value'] ?? '');
                            if ($rtype !== '' || $rvalue !== '') {
                                $samples[] = trim($rtype . ':' . $rvalue, ':');
                            }
                        }
                    }
                    $summary = 'DNS: records_found=' . $count . (empty($samples) ? '' : ', sample=' . implode(' | ', $samples)) . '.';
                    $normalized = ['type' => 'dns', 'records_found' => $count, 'sample_records' => $samples];
                } elseif (strpos($path, '/dnssec/') === 0) {
                    $enabled = isset($decoded['dnssec_enabled']) ? (string) json_encode($decoded['dnssec_enabled']) : 'unknown';
                    $hasDs = isset($decoded['has_ds_record']) ? (string) json_encode($decoded['has_ds_record']) : 'unknown';
                    $hasKey = isset($decoded['has_dnskey_record']) ? (string) json_encode($decoded['has_dnskey_record']) : 'unknown';
                    $algs = is_array($decoded['algorithms'] ?? null) ? implode(',', $decoded['algorithms']) : '';
                    $summary = 'DNSSEC: enabled=' . $enabled . ', has_ds=' . $hasDs . ', has_dnskey=' . $hasKey
                        . ($algs !== '' ? ', algorithms=' . $algs : '')
                        . '.';
                    $normalized = [
                        'type' => 'dnssec',
                        'dnssec_enabled' => $decoded['dnssec_enabled'] ?? null,
                        'has_ds_record' => $decoded['has_ds_record'] ?? null,
                        'has_dnskey_record' => $decoded['has_dnskey_record'] ?? null,
                        'algorithms' => $decoded['algorithms'] ?? [],
                    ];
                } else {
                    $keys = array_slice(array_keys($decoded), 0, 10);
                    $summary = 'Readable extraction: fields=' . implode(', ', $keys) . '.';
                    $normalized = ['type' => 'generic', 'keys' => $keys];
                }
            } else {
                $trimmed = trim($rawBody);
                if ($trimmed !== '') {
                    $summary = 'Non-JSON response excerpt: ' . substr($trimmed, 0, 400);
                    $normalized = ['type' => 'text', 'excerpt' => substr($trimmed, 0, 1000)];
                }
            }

            if ($summary === '' && $includeRawFallback) {
                $summary = 'Raw output fallback: ' . substr(trim($rawBody), 0, 500);
                return ['status' => 'raw_fallback', 'summary' => $summary, 'json' => '', 'error' => 'empty-normalization'];
            }

            return [
                'status' => 'normalized',
                'summary' => $summary,
                'json' => !empty($normalized) ? json_encode($normalized) : '',
                'error' => '',
            ];
        } catch (\Throwable $e) {
            if ($includeRawFallback) {
                return [
                    'status' => 'raw_fallback',
                    'summary' => 'Raw output fallback due to normalization error: ' . substr(trim($rawBody), 0, 500),
                    'json' => '',
                    'error' => $e->getMessage(),
                ];
            }
            return ['status' => 'error', 'summary' => '', 'json' => '', 'error' => $e->getMessage()];
        }
    }

    private function applyPathParams(string $path, array $pathParams, int $ticketId = 0): string
    {
        // Use regex to find all placeholders in the path (literal, encoded, or mangled by environment)
        // Supports: {key}, %7Bkey%7D, (key), %28key%29, [key], %5Bkey%5D
        return preg_replace_callback('/(?:\{|%7B|\(|%28|\[|%5B)([^}%\]\)\s%]+)(?:\}|%7D|\)|%29|\]|%5D)/i', function ($m) use ($pathParams, $ticketId) {
            $key = $m[1];
            $lowerKey = strtolower($key);
            
            // 1. Search case-insensitively in $pathParams (Primary)
            foreach ($pathParams as $pk => $pv) {
                if (strtolower((string)$pk) === $lowerKey) {
                    return rawurlencode((string)$pv);
                }
            }
            
            // 2. Smart Fallback: If ticketId is provided, try to extract from ticket context
            if ($ticketId > 0) {
                try {
                    // We initialize extractor here to avoid expensive calls if not needed, 
                    // though for many tools it will be hit.
                    static $contextCache = [];
                    if (!isset($contextCache[$ticketId])) {
                        $contextCache[$ticketId] = \SahdevCloud\Lib\TicketDataExtractor::extractFullContext($ticketId);
                    }
                    $context = $contextCache[$ticketId];
                    if (in_array($lowerKey, ['domain', 'target', 'host', 'hostname', 'url'])) {
                        $val = $this->inferTargetFromContext($context);
                        if ($val !== '') return rawurlencode($val);
                    }
                    if (in_array($lowerKey, ['ip', 'address'])) {
                        $val = $this->inferIpFromContext($context);
                        if ($val !== '') return rawurlencode($val);
                    }
                    if (in_array($lowerKey, ['email', 'account', 'user', 'username'])) {
                        $val = (string) ($context['client_email'] ?? '');
                        if ($val !== '') return rawurlencode($val);
                    }
                    // Add more mappings here if needed (e.g. email, ip)
                } catch (\Throwable $e) {}
            }
            
            // If not found in params and fallback failed, return the original placeholder
            return $m[0];
        }, $path);
    }

    private function inferTargetFromContext(array $context): string
    {
        $subject = (string) ($context['subject'] ?? '');
        if (preg_match('/([a-z0-9-]+\.[a-z]{2,})/i', $subject, $m)) {
            return strtolower($m[1]);
        }
        $services = (string) ($context['services_summary'] ?? '');
        if (preg_match('/([a-z0-9-]+\.[a-z]{2,})/i', $services, $m)) {
            return strtolower($m[1]);
        }
        return '';
    }

    private function inferIpFromContext(array $context): string
    {
        // Search for IPv4 in services summary first
        $services = (string) ($context['services_summary'] ?? '');
        if (preg_match('/\b(?:[0-9]{1,3}\.){3}[0-9]{1,3}\b/', $services, $m)) {
            return $m[0];
        }
        // Then subject
        $subject = (string) ($context['subject'] ?? '');
        if (preg_match('/\b(?:[0-9]{1,3}\.){3}[0-9]{1,3}\b/', $subject, $m)) {
            return $m[0];
        }
        return '';
    }

    private function acquireLock(): bool
    {
        $settings = $this->settings();
        $now = Carbon::now();
        $lockUntil = $settings ? (string) ($settings->{self::TASK_LOCK_KEY} ?? '') : '';
        if ($lockUntil !== '') {
            try {
                if (Carbon::parse($lockUntil)->gt($now)) {
                    return false;
                }
            } catch (\Throwable $e) {
            }
        }
        Capsule::table('tblsahdevcli_settings')->where('id', 1)->update([
            self::TASK_LOCK_KEY => $now->copy()->addMinutes(10),
            'updated_at' => Carbon::now(),
        ]);
        return true;
    }

    private function releaseLock(): void
    {
        Capsule::table('tblsahdevcli_settings')->where('id', 1)->update([
            self::TASK_LOCK_KEY => null,
            'updated_at' => Carbon::now(),
        ]);
    }

    private function saveHeartbeat(array $result): void
    {
        $message = sprintf(
            'Tools cron: queued=%d processed=%d failed=%d',
            (int) ($result['queued'] ?? 0),
            (int) ($result['processed'] ?? 0),
            (int) ($result['failed'] ?? 0)
        );
        Capsule::table('tblsahdevcli_settings')->where('id', 1)->update([
            'tools_cron_last_run_at' => Carbon::now(),
            'tools_cron_last_message' => substr($message, 0, 500),
            'updated_at' => Carbon::now(),
        ]);
    }

    private static function sanitizeLogMessage(string $text): string
    {
        $text = preg_replace('/(?i)(authorization\\s*:\\s*bearer\\s+)[^\\s"\']+/', '$1[REDACTED]', $text);
        $text = preg_replace('/(?i)(api[_-]?key\\s*[":=]+\\s*)[^\\s,"\']+/', '$1[REDACTED]', $text);
        return self::truncateForStorage($text, 600);
    }

    private static function truncateForStorage(?string $text, int $max = 8000): string
    {
        $text = (string) ($text ?? '');
        if (strlen($text) > $max) {
            return substr($text, 0, $max) . '...[truncated]';
        }
        return $text;
    }
}
