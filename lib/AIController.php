<?php

namespace SahdevCloud\Lib;

use WHMCS\Database\Capsule;
use Carbon\Carbon;

require_once __DIR__ . '/TicketDataExtractor.php';
require_once __DIR__ . '/ProviderPicker.php';
require_once dirname(__DIR__) . '/modules/ToolsExecution/ToolsExecutionService.php';
foreach (['CloudErrorMapper', 'RelayExecutor', 'CloudClient', 'LicenseGuard', 'CloudProvider'] as $sahdevCloudClass) {
    require_once __DIR__ . '/Cloud/' . $sahdevCloudClass . '.php';
}

class AIController
{
    private $ticketId;
    private $adminId;
    private $settings;

    /** @var Cloud\CloudProvider|null */
    private $cloud = null;
    /** Test method staff picked in the ticket panel for this request ('' = as set in Sahdev Cloud). @var string */
    public $diagnosticMethod = '';
    /** Ticket replies staff left out of this draft (tblticketreplies.id). @var int[] */
    public $excludeReplyIds = [];

    public function __construct(int $ticketId, int $adminId)
    {
        $this->ticketId = $ticketId;
        $this->adminId = $adminId;
        $this->loadSettings();
    }

    private function loadSettings()
    {
        // Auto-migration check bypassing WHMCS schema cache
        try {
            Capsule::table('tblsahdevcli_providers')->first();
            Capsule::table('tblsahdevcli_settings')->select('primary_provider_id')->first();
            Capsule::table('tblsahdevcli_summaries')->first();
            Capsule::table('tblsahdevcli_audit_trail')->first();
            Capsule::table('tblsahdevcli_quality_scores')->first();
            Capsule::table('tblsahdevcli_canned_responses')->first();
        } catch (\Exception $e) {
            require_once dirname(__DIR__) . '/sahdevcloud.php';
            if (function_exists('sahdevcloud_activate')) {
                sahdevcloud_activate();
            }
        }

        $this->settings = Capsule::table('tblsahdevcli_settings')->first();
        if (!$this->settings) {
            throw new \Exception("Sahdev settings not configured. Please visit Addons > Sahdev.");
        }

        // Convert to array for easier passing
        $this->settings = (array) $this->settings;
    }

    public function getAnalysis(string $tone = null, string $customInstruction = null, bool $forceRegenerate = false, bool $forceFallback = false, string $intent = 'AUTO', bool $useSummaryToggle = true, bool $includeHistoricalContext = false, string $technicalContext = '', ?int $overrideProviderId = null, bool $includeToolsContext = true, bool $includeAdminNotes = false): array
    {
        // 1. Rate Limit Check
        $this->checkRateLimit();

        // 2. Extract Data
        $scrubPII = !empty($this->settings['compliance_mode']) || !empty($this->settings['pii_scrub_enabled']);
        $extractor = new TicketDataExtractor($this->ticketId, $this->adminId);
        $extractor->excludeReplyIds = $this->excludeReplyIds;
        $context = $extractor->getContext($scrubPII, $includeAdminNotes, $includeToolsContext);

        if (!$tone) {
            $tone = $this->settings['tone_default'];
        }

        $cloud = $this->cloud();
        $fields = $this->cloudReplyFields($context, (string) $tone, (string) $customInstruction, $intent, $technicalContext, $includeToolsContext, $useSummaryToggle, $includeHistoricalContext, $forceFallback, true);
        if ((int) $overrideProviderId > 0) {
            $fields['route_override'] = \SahdevCloud\Lib\Cloud\CloudSync::ref($overrideProviderId); // staff provider picker -> synced provider
        }

        return $this->cloudAnalysis($cloud, $fields, $forceRegenerate, 'analysis');
    }

    private function checkRateLimit()
    {
        $record = Capsule::table('tblsahdevcli_rate_limit')
            ->where('admin_id', $this->adminId)
            ->first();

        if ($record) {
            // Optional: Implement a sliding window or hourly limit
            // E.g., max 100 requests per hour per admin
            if ($record->requests_count > 1000) {
                // Hardcap just in case, reset daily via cron if you want
            }
        }
    }

    private function incrementRateLimit()
    {
        Capsule::table('tblsahdevcli_rate_limit')->updateOrInsert(
            ['admin_id' => $this->adminId],
            [
                'requests_count' => Capsule::raw('requests_count + 1'),
                'last_request_at' => Carbon::now()
            ]
        );
    }

    public function getPayload(string $tone = null, string $customInstruction = null, bool $forceRegenerate = false, string $intent = 'AUTO', bool $useSummaryToggle = true, bool $includeHistoricalContext = false, string $technicalContext = '', ?int $overrideProviderId = null, bool $includeToolsContext = true, bool $includeAdminNotes = false): array
    {
        // 1. Rate Limit Check
        $this->checkRateLimit();

        $cloud = $this->cloud();
        $scrubPII = !empty($this->settings['compliance_mode']) || !empty($this->settings['pii_scrub_enabled']);
        $extractor = new TicketDataExtractor($this->ticketId, $this->adminId);
        $extractor->excludeReplyIds = $this->excludeReplyIds;
        $context = $extractor->getContext($scrubPII, $includeAdminNotes, $includeToolsContext);
        $fields = $this->cloudReplyFields($context, (string) ($tone ?: $this->settings['tone_default']), (string) $customInstruction, $intent, $technicalContext, $includeToolsContext, $useSummaryToggle, $includeHistoricalContext, false, false);
        if ((int) $overrideProviderId > 0) {
            $fields['route_override'] = \SahdevCloud\Lib\Cloud\CloudSync::ref($overrideProviderId); // staff provider picker -> synced provider
        }

        return $this->cloudPayload($cloud, $fields, $forceRegenerate);
    }

    public function getOpenContextPayload(int $userId, string $tone = null, string $customInstruction = null, bool $forceRegenerate = false, string $intent = 'AUTO', string $technicalContext = '', ?int $overrideProviderId = null, bool $includeToolsContext = false, bool $includeAdminNotes = false): array
    {
        $this->checkRateLimit();

        $cloud = $this->cloud();
        $scrubPII = !empty($this->settings['compliance_mode']) || !empty($this->settings['pii_scrub_enabled']);
        $context = (new TicketDataExtractor($this->ticketId, $this->adminId))->getOpenContextForUser($userId, $scrubPII, $includeAdminNotes);
        $fields = $this->cloudReplyFields($context, (string) ($tone ?: $this->settings['tone_default']), (string) $customInstruction, $intent, $technicalContext, $includeToolsContext && $this->ticketId > 0, false, false, false, false);
        if ((int) $overrideProviderId > 0) {
            $fields['route_override'] = \SahdevCloud\Lib\Cloud\CloudSync::ref($overrideProviderId); // staff provider picker -> synced provider
        }
        $fields['mode'] = 'open_context';
        $fields['user_id'] = $userId;

        return $this->cloudPayload($cloud, $fields, true);
    }

    public function getOpenContextAnalysis(int $userId, string $tone = null, string $customInstruction = null, bool $forceRegenerate = false, bool $forceFallback = false, string $intent = 'AUTO', string $technicalContext = '', ?int $overrideProviderId = null, bool $includeToolsContext = false, bool $includeAdminNotes = false): array
    {
        $this->checkRateLimit();

        $scrubPII = !empty($this->settings['compliance_mode']) || !empty($this->settings['pii_scrub_enabled']);
        $extractor = new TicketDataExtractor($this->ticketId, $this->adminId);
        $context = $extractor->getOpenContextForUser($userId, $scrubPII, $includeAdminNotes);

        if (!$tone) {
            $tone = $this->settings['tone_default'];
        }

        $cloud = $this->cloud();
        $fields = $this->cloudReplyFields($context, (string) $tone, (string) $customInstruction, $intent, $technicalContext, $includeToolsContext && $this->ticketId > 0, false, false, $forceFallback, true);
        if ((int) $overrideProviderId > 0) {
            $fields['route_override'] = \SahdevCloud\Lib\Cloud\CloudSync::ref($overrideProviderId); // staff provider picker -> synced provider
        }
        $fields['mode'] = 'open_context';
        $fields['user_id'] = $userId;

        return $this->cloudAnalysis($cloud, $fields, true, 'analysis_open_context');
    }

    public function saveResponse(string $hashSignature, array $response, int $tokenUsage, int $executionTimeMs, array $tokenDetails = []): array
    {
        // Cache the successful result
        Capsule::table('tblsahdevcli_cache')->insert([
            'ticket_id' => $this->ticketId,
            'hash_signature' => $hashSignature,
            'ai_response' => json_encode($response),
            'created_at' => Carbon::now()
        ]);

        // Process Quality Score if enabled
        if (!empty($this->settings['quality_scorer_enabled']) && isset($response['SCORE'])) {
            Capsule::table('tblsahdevcli_quality_scores')->insert([
                'ticket_id' => $this->ticketId,
                'admin_id' => $this->adminId,
                'score' => (int)($response['SCORE'] ?? 0),
                'clarity' => (int)($response['CLARITY'] ?? 0),
                'tone_score' => (int)($response['TONE_SCORE'] ?? 0),
                'completeness' => (int)($response['COMPLETENESS'] ?? 0),
                'notes' => substr($response['REPLY_NOTES'] ?? '', 0, 500),
                'is_ai_generated' => 1,
                'created_at' => Carbon::now(),
                'updated_at' => Carbon::now()
            ]);
        }

        // Log Audit Trail for frontend-generated responses
        // We reconstruct the prompt vaguely since we don't have the exact frontend string, but close enough.
        $extractor = new TicketDataExtractor($this->ticketId, $this->adminId);
        $context = $extractor->getContext();
        $this->logAuditEntry('frontend_analysis', "Frontend Generated. Context Hash: " . $hashSignature, json_encode($response), $tokenUsage, $executionTimeMs, 'frontend_client');

        // Minimal context for logging
        $extractor = new TicketDataExtractor($this->ticketId);
        $context = $extractor->getContext();

        // Log the Request
        $this->logRequest($context, $response, $tokenUsage, $executionTimeMs);

        // Update Rate Limit Counter
        $this->incrementRateLimit();

        return [
            'status' => 'success'
        ];
    }

    private function logRequest(array $requestPayload, array $responsePayload = null, int $tokenUsage, int $executionTimeMs, string $error = null, array $tokenDetails = [])
    {
        // Avoid inserting full conversation history if it's massive, just essential params
        $strippedRequest = [
            'subject' => $requestPayload['subject'] ?? '',
            'message_count' => count($requestPayload['messages'] ?? []),
        ];

        $payload = ['request' => $strippedRequest];
        if ($error) {
            $payload['error'] = $error;
        }

        Capsule::table('tblsahdevcli_logs')->insert([
            'ticket_id' => $this->ticketId,
            'admin_id' => $this->adminId,
            'request_payload' => json_encode($payload),
            'response_payload' => $responsePayload ? json_encode($responsePayload) : null,
            'token_usage' => $tokenUsage,
            'execution_time_ms' => $executionTimeMs,
            'created_at' => Carbon::now()
        ]);
    }

    /**
     * Generate an AI-powered summary of the full ticket conversation.
     * Saves result to tblsahdevcli_summaries. If a summary already exists, it is replaced.
     */
    public function generateSummary(): array
    {
        $cloud = $this->cloud();
        return $this->cloudSummary($cloud);
    }

    /**
     * Retrieve the latest saved summary for this ticket, or null if none exists.
     */
    public function getSummary(): ?string
    {
        $row = Capsule::table('tblsahdevcli_summaries')
            ->where('ticket_id', $this->ticketId)
            ->orderBy('id', 'desc')
            ->first();
        return $row ? $row->summary : null;
    }

    /**
     * Delete the saved summary for this ticket.
     */
    public function deleteSummary(): array
    {
        $deleted = Capsule::table('tblsahdevcli_summaries')->where('ticket_id', $this->ticketId)->delete();
        return ['status' => 'success', 'deleted' => (bool) $deleted];
    }

    /**
     * Generate an AI Memory of the client's past tickets and cache it.
     */
    public function generateHistoricalContext(int $limit = 7): array
    {
        $cloud = $this->cloud();
        return $this->cloudHistoricalContext($cloud, $limit);
    }

    /**
     * Retrieve the cached historical context.
     */
    public function getHistoricalContext(): ?string
    {
        $row = Capsule::table('tblsahdevcli_client_context_cache')
            ->where('ticket_id', $this->ticketId)
            ->first();
        return $row ? $row->historical_context : null;
    }

    /**
     * Delete the historical context (to force regeneration).
     */
    public function deleteHistoricalContext(): array
    {
        $deleted = Capsule::table('tblsahdevcli_client_context_cache')->where('ticket_id', $this->ticketId)->delete();
        return ['status' => 'success', 'deleted' => (bool) $deleted];
    }


    /**
     * Returns provider info + the constructed rewrite prompt so the browser
     * can call LM Studio directly (same pattern as getPayload() for analysis).
     * For Google providers the browser should fall back to server-side rewrite_reply.
     */
    public function getRewritePayload(string $draftText, string $tone = 'Professional', string $instruction = ''): array
    {
        if (empty(trim($draftText))) {
            return ['status' => 'error', 'message' => 'Draft text is empty. Please write a draft in the editor first.'];
        }

        $this->cloud();
        // The browser only checks this succeeded before calling rewrite_reply; the prompt lives on Cloud.
        return ['status' => 'success', 'provider' => 'cloud', 'has_fallback' => false];
    }

    /**
     * Rewrites / expands a short admin draft into a complete, polished client reply.
     * Used server-side only for non-LM Studio (Google) providers.
     */

    public function rewriteReply(string $draftText, string $tone = 'Professional', string $instruction = ''): array
    {
        if (empty(trim($draftText))) {
            return ['status' => 'error', 'message' => 'Draft text is empty. Please write a short draft in the editor first.'];
        }

        $cloud = $this->cloud();
        return $this->cloudRewrite($cloud, $draftText, $tone, $instruction);
    }

    /**
     * A refine round, reply only (Cloud reply/refine: seconds, not a full analysis). The newest analysis of
     * this ticket keeps its findings and takes the revised reply; its score goes, it scored the earlier reply.
     * Null when there is no analysis to build on or Cloud has no reply/refine yet (404): the caller then
     * redrafts in full.
     */
    public function refineReply(string $draft, array $turns, ?string $tone, string $instruction, bool $fullTicket = false): ?array
    {
        if (trim($draft) === '' || !$turns) {
            return null;
        }
        $row = Capsule::table('tblsahdevcli_cache')->where('ticket_id', $this->ticketId)->orderBy('id', 'desc')->first();
        $analysis = $row ? json_decode((string) $row->ai_response, true) : null;
        if (!is_array($analysis)) {
            return null;
        }
        $analysis = AnalysisText::analysis($analysis);
        $this->checkRateLimit();
        $scrubPII = !empty($this->settings['compliance_mode']) || !empty($this->settings['pii_scrub_enabled']);
        $extractor = new TicketDataExtractor($this->ticketId, $this->adminId);
        $extractor->excludeReplyIds = $this->excludeReplyIds;
        // No tests or notes: the draft already carries what they found.
        $context = Cloud\CloudProvider::context($extractor->getContext($scrubPII, false, false));
        $tone = $tone ?: (string) ($this->settings['tone_default'] ?? 'Professional');
        try {
            $findings = array_filter(['root_cause' => (string) ($analysis['ROOT_CAUSE'] ?? ''), 'plan' => (string) ($analysis['INTERNAL_ACTION_PLAN'] ?? '')], 'strlen');
            $result = $this->cloud()->refine($draft, $turns, $tone, $instruction, $context, $fullTicket, $findings);
        } catch (\Exception $e) {
            if ($e->getCode() === 404) {
                return null;
            }
            throw $e;
        }
        $reply = trim((string) ($result['reply'] ?? ''));
        if ($reply === '') {
            return null;
        }
        $tokens = (int) ($result['tokens_used'] ?? 0);
        $ms = (int) ($result['execution_time_ms'] ?? 0);
        $this->incrementRateLimit();
        $this->logAuditEntry(!empty($result['fallback_used']) ? 'refine_fallback' : 'refine', 'Sahdev Cloud refine (' . $tone . ', ' . (($result['ticket_context'] ?? '') === 'full' ? 'whole ticket' : 'short ticket') . '): ' . implode(' | ', $turns), $reply, $tokens, $ms, self::cloudProviderName($result));
        unset($analysis['SCORE'], $analysis['CLARITY'], $analysis['TONE_SCORE'], $analysis['COMPLETENESS'], $analysis['REPLY_NOTES'], $analysis['CLAIMS_WORK']);
        $analysis['CLIENT_REPLY'] = $reply;

        return ['status' => 'success', 'data' => $analysis, 'cached' => false, 'refined' => true, 'tokens_used' => $tokens, 'execution_time_ms' => $ms, 'tokens_details' => (array) ($result['tokens_details'] ?? [])];
    }

    /**
     * Evaluates a generated or drafted reply using the AI and stores the score.
     */
    public function scoreReply(string $replyText, bool $isAiGenerated = true): array
    {
        if (empty(trim($replyText))) {
            return ['status' => 'error', 'message' => 'Reply text is empty.'];
        }

        $cloud = $this->cloud();
        return $this->cloudScore($cloud, $replyText, $isAiGenerated);
    }

    /**
     * Log an AI interaction to the audit trail database table.
     */
    private function logAuditEntry(string $actionType, string $prompt, string $response, int $tokensUsed, int $execTimeMs, string $providerName)
    {
        try {
            $safePrompt = $this->redactForAudit($prompt);
            $safeResponse = $this->redactForAudit($response);
            Capsule::table('tblsahdevcli_audit_trail')->insert([
                'ticket_id' => $this->ticketId,
                'admin_id' => $this->adminId,
                'action_type' => $actionType,
                'prompt_text' => $safePrompt,
                'response_text' => $safeResponse,
                'provider_used' => $providerName,
                'tokens_used' => $tokensUsed,
                'execution_time_ms' => $execTimeMs,
                'created_at' => Carbon::now()
            ]);
        } catch (\Exception $e) {
            // Silently fail audit logging rather than breaking the user flow
            error_log("Sahdev Audit Log Error: " . $e->getMessage());
        }
    }

    private function redactForAudit(string $text): string
    {
        $text = preg_replace('/(?i)(authorization\\s*:\\s*bearer\\s+)[^\\s"\']+/', '$1[REDACTED]', $text);
        $text = preg_replace('/(?i)(api[_-]?key\\s*[":=]+\\s*)[^\\s,"\']+/', '$1[REDACTED]', $text);
        $text = preg_replace('/[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\\.[A-Za-z]{2,}/', '[REDACTED_EMAIL]', $text);
        if (strlen($text) > 2000) {
            $text = substr($text, 0, 2000) . '...[truncated]';
        }
        return $text;
    }

    /**
     * Search for canned responses across Sahdev AI DB, WHMCS Predefined Replies, and WHMCS KB.
     */
    public function searchCannedResponses(string $query): array
    {
        $limit = 10;
        $results = [];
        $queryPattern = '%' . $query . '%';

        try {
            // 1. Sahdev AI Canned Responses
            $aiCanned = Capsule::table('tblsahdevcli_canned_responses')
                ->where('title', 'LIKE', $queryPattern)
                ->orWhere('template_text', 'LIKE', $queryPattern)
                ->limit($limit)
                ->get();
            
            foreach ($aiCanned as $item) {
                $results[] = [
                    'source' => 'sahdev',
                    'id' => $item->id,
                    'title' => $item->title,
                    'content' => $item->template_text
                ];
            }

            // 2. WHMCS Predefined Replies
            if (Capsule::schema()->hasTable('tblticketpredefinedreplies')) {
                $whmcsPredef = Capsule::table('tblticketpredefinedreplies')
                    ->where('name', 'LIKE', $queryPattern)
                    ->orWhere('reply', 'LIKE', $queryPattern)
                    ->limit($limit)
                    ->get();

                foreach ($whmcsPredef as $item) {
                    $results[] = [
                        'source' => 'whmcs_predef',
                        'id' => $item->id,
                        'title' => $item->name,
                        'content' => $item->reply
                    ];
                }
            }

            // 3. WHMCS Knowledgebase (Articles)
            if (Capsule::schema()->hasTable('tblknowledgebase')) {
                $whmcsKb = Capsule::table('tblknowledgebase')
                    ->where('title', 'LIKE', $queryPattern)
                    ->orWhere('article', 'LIKE', $queryPattern)
                    ->limit($limit)
                    ->get();

                foreach ($whmcsKb as $item) {
                    $results[] = [
                        'source' => 'whmcs_kb',
                        'id' => $item->id,
                        'title' => $item->title,
                        'content' => $item->article
                    ];
                }
            }

            return ['status' => 'success', 'results' => $results];
        } catch (\Exception $e) {
            return ['status' => 'error', 'message' => 'Search failed: ' . $e->getMessage()];
        }
    }

    /**
     * Rewrite a specific draft reply into a generalized template using AI.
     */
    public function generateCannedTemplate(string $draftText): array
    {
        if (empty(trim($draftText))) {
            return ['status' => 'error', 'message' => 'Draft text is empty.'];
        }

        $cloud = $this->cloud();
        return $this->cloudCanned($cloud, $draftText);
    }

    /**
     * Save a generated template to the database.
     */
    public function saveCannedResponse(string $title, string $templateText): array
    {
        if (empty(trim($title)) || empty(trim($templateText))) {
            return ['status' => 'error', 'message' => 'Title and Template Text are required.'];
        }

        try {
            $id = Capsule::table('tblsahdevcli_canned_responses')->insertGetId([
                'admin_id' => $this->adminId,
                'title' => trim($title),
                'template_text' => trim($templateText),
                'created_at' => Carbon::now(),
                'updated_at' => Carbon::now()
            ]);

            return ['status' => 'success', 'message' => 'Canned response saved successfully.', 'id' => $id];
        } catch (\Exception $e) {
            return ['status' => 'error', 'message' => 'Failed to save canned response: ' . $e->getMessage()];
        }
    }

    /**
     * Store a generated article as a Sahdev canned response (KB draft).
     *
     * WHMCS core tables (e.g. tblknowledgebase*) are never written — read-only
     * policy for stock WHMCS schema. Staff can paste into Support → Knowledgebase manually.
     */
    public function saveKbArticle(string $title, string $templateText): array
    {
        if (empty(trim($title)) || empty(trim($templateText))) {
            return ['status' => 'error', 'message' => 'Title and Article text are required.'];
        }

        $kbTitle = '[KB Draft] ' . trim($title);
        $result  = $this->saveCannedResponse($kbTitle, $templateText);
        if (($result['status'] ?? '') === 'success') {
            $result['message'] = 'Saved as a Sahdev canned response (KB draft). WHMCS knowledge base tables are not modified — paste into Support → Knowledgebase if you need it there.';
        }

        return $result;
    }



    /**
     * Retrieve global Analytics for the Sahdev AI Dashboard.
     * Feature 8: AI Performance Analytics
     */
    public function getAnalyticsData(): array
    {
        try {
            // 1. Basic usage stats from Audit Trail
            $totalActions = Capsule::table('tblsahdevcli_audit_trail')->count();
            $totalTokens = Capsule::table('tblsahdevcli_audit_trail')->sum('tokens_used');
            $avgExecTime = Capsule::table('tblsahdevcli_audit_trail')->avg('execution_time_ms');

            // 2. Breakdown by Action Type
            $actionBreakdownRaw = Capsule::table('tblsahdevcli_audit_trail')
                ->select(Capsule::raw('action_type, COUNT(*) as count'))
                ->groupBy('action_type')
                ->get();
            $actionBreakdown = [];
            foreach ($actionBreakdownRaw as $res) {
                $actionBreakdown[$res->action_type] = $res->count;
            }

            // 3. Quality Scores
            $avgScore = Capsule::table('tblsahdevcli_quality_scores')->avg('score') ?? 0;
            $avgClarity = Capsule::table('tblsahdevcli_quality_scores')->avg('clarity') ?? 0;
            $avgTone = Capsule::table('tblsahdevcli_quality_scores')->avg('tone_score') ?? 0;
            $avgCompleteness = Capsule::table('tblsahdevcli_quality_scores')->avg('completeness') ?? 0;

            // 4. Comparison: AI vs Manual Scores
            $aiScoreRaw = Capsule::table('tblsahdevcli_quality_scores')->where('is_ai_generated', 1)->avg('score') ?? 0;
            $manualScoreRaw = Capsule::table('tblsahdevcli_quality_scores')->where('is_ai_generated', 0)->avg('score') ?? 0;

            // 5. Calculate Time Saved
            // Let's assume on average, an AI rewrite/generation saves 3 minutes of admin typing time.
            $timeSavedMinutes = $totalActions * 3;
            $timeSavedHours = floor($timeSavedMinutes / 60);
            $timeSavedMins = $timeSavedMinutes % 60;
            $timeSavedString = "{$timeSavedHours}h {$timeSavedMins}m";

            // Estimated Cost based on Provider settings (blended avg if not split)
            $estimatedCost = 0.00;
            try {
                $auditRecords = Capsule::table('tblsahdevcli_audit_trail')
                    ->select(Capsule::raw('provider_used, SUM(tokens_used) as tokens'))
                    ->groupBy('provider_used')
                    ->get();
                    
                $providers = Capsule::table('tblsahdevcli_providers')->get()->keyBy('name');
                
                foreach ($auditRecords as $rec) {
                    $providerName = $rec->provider_used;
                    $tokens = $rec->tokens ?? 0;
                    
                    if ($providers->has($providerName)) {
                        $p = $providers->get($providerName);
                        // Blended average of input and output since tokens are tracked as a total sum
                        $costPer1M = (float)(($p->cost_input_1m + $p->cost_output_1m) / 2);
                    } else {
                        $costPer1M = 0.50; // default fallback if provider deleted
                    }
                    $estimatedCost += ($tokens / 1000000) * $costPer1M;
                }
            } catch (\Exception $ce) {
                // If calculation fails, fallback
                $estimatedCost = ($totalTokens / 1000000) * 0.50;
            }

            // 6. Tools normalization metrics (best-effort, non-fatal)
            $toolsNorm = [
                'total_tool_runs' => 0,
                'normalized_runs' => 0,
                'raw_fallback_runs' => 0,
                'normalization_errors' => 0,
            ];
            try {
                if (Capsule::schema()->hasTable('tblsahdevcli_tool_runs')) {
                    $toolsNorm['total_tool_runs'] = (int) Capsule::table('tblsahdevcli_tool_runs')->count();
                    $toolsNorm['normalized_runs'] = (int) Capsule::table('tblsahdevcli_tool_runs')->where('normalization_status', 'normalized')->count();
                    $toolsNorm['raw_fallback_runs'] = (int) Capsule::table('tblsahdevcli_tool_runs')->where('normalization_status', 'raw_fallback')->count();
                    $toolsNorm['normalization_errors'] = (int) Capsule::table('tblsahdevcli_tool_runs')->whereNotNull('normalization_error')->where('normalization_error', '!=', '')->count();
                }
            } catch (\Exception $ignored) {
            }

            return [
                'status' => 'success',
                'data' => [
                    'total_actions' => $totalActions,
                    'total_tokens' => $totalTokens,
                    'avg_exec_time_ms' => round($avgExecTime),
                    'action_breakdown' => $actionBreakdown,
                    'quality' => [
                        'overall' => round($avgScore, 1),
                        'clarity' => round($avgClarity, 1),
                        'tone' => round($avgTone, 1),
                        'completeness' => round($avgCompleteness, 1),
                        'ai_avg' => round($aiScoreRaw, 1),
                        'manual_avg' => round($manualScoreRaw, 1)
                    ],
                    'roi' => [
                        'time_saved_minutes' => $timeSavedMinutes,
                        'time_saved_string' => $timeSavedString,
                        'estimated_cost_usd' => round($estimatedCost, 4)
                    ],
                    'tools_normalization' => $toolsNorm,
                ]
            ];
        } catch (\Exception $e) {
            return ['status' => 'error', 'message' => 'Failed to load analytics: ' . $e->getMessage()];
        }
    }

    // ---------------------------------------------------------------------------------------------
    // Sahdev Cloud processing. Data gathering and persistence are the v5 steps unchanged; prompts,
    // provider routing, the AI call and parsing run on Cloud.
    // ---------------------------------------------------------------------------------------------

    /** This install's Sahdev Cloud connection. AI runs only on Cloud, so without one every AI action stops here. */
    private function cloud(): Cloud\CloudProvider
    {
        if ($this->cloud === null) {
            $this->cloud = Cloud\CloudProvider::required($this->settings ?: []);
        }

        return $this->cloud;
    }

    /** The raw v5 inputs for ticket/analyze and ticket/payload (Cloud composes the instruction and prompts). */
    private function cloudReplyFields(array $context, string $tone, string $customInstruction, string $intent, string $technicalContext, bool $includeToolsContext, bool $useSummaryToggle, bool $includeHistoricalContext, bool $forceFallback, bool $toolsForAnalysis): array
    {
        $summaryUsed = false;
        // The summary condenses every message, so it would bring back the ones staff left out.
        if ($useSummaryToggle && !$this->excludeReplyIds && ($existingSummary = $this->getSummary())) {
            $context['messages'] = [[
                'admin'   => false,
                'date'    => Carbon::now()->toDateTimeString(),
                'message' => "[AI SUMMARY — Full history condensed for efficiency]\n" . $existingSummary,
            ]];
            $summaryUsed = true;
        }
        $tools = '';
        if ($includeToolsContext) {
            $tools = $toolsForAnalysis
                ? \SahdevCloud\Modules\ToolsExecution\ToolsExecutionService::buildPromptContextBlock($this->ticketId, true, ['method' => $this->diagnosticMethod])
                : \SahdevCloud\Modules\ToolsExecution\ToolsExecutionService::buildPromptContextBlock($this->ticketId);
        }

        return [
            'mode'                   => 'reply',
            'context'                => Cloud\CloudProvider::context($context),
            'tone'                   => $tone,
            'custom_instruction'     => $customInstruction,
            'intent'                 => $intent !== '' ? $intent : 'AUTO',
            'technical_context'      => $technicalContext,
            'tools_context'          => (string) $tools,
            'historical_context'     => $includeHistoricalContext ? (string) $this->getHistoricalContext() : '',
            'quality_scorer_enabled' => !empty($this->settings['quality_scorer_enabled']),
            'force_fallback'         => $forceFallback,
            '_summary_used'          => $summaryUsed,
            '_raw_context'           => $context,
        ];
    }

    /**
     * One reply run per ticket at a time: a second tab, the page's own auto draft or the app waits for the
     * running one (ajax.php released the session, so no other page waits) and then usually finds the
     * answer in the cache instead of paying for the same reply twice.
     */
    private function cloudAnalysis(Cloud\CloudProvider $cloud, array $fields, bool $skipCache, string $auditAction): array
    {
        $lock = $fields['mode'] === 'reply' && $this->ticketId > 0 ? 'ticket-ai:' . $this->ticketId : '';
        if ($lock !== '' && !DiagnosticLock::acquire($lock, true, 300)) {
            throw new \Exception('Sahdev is still writing a reply for this ticket. Try again in a minute.');
        }
        try {
            return $this->cloudAnalysisRun($cloud, $fields, $skipCache, $auditAction);
        } finally {
            if ($lock !== '') DiagnosticLock::release($lock);
        }
    }

    /** getAnalysis / getOpenContextAnalysis: local cache first (reply mode), then Cloud, then the v5 persistence. */
    private function cloudAnalysisRun(Cloud\CloudProvider $cloud, array $fields, bool $skipCache, string $auditAction): array
    {
        $rawContext = $fields['_raw_context'];
        unset($fields['_summary_used'], $fields['_raw_context']);
        $replyMode = $fields['mode'] === 'reply';

        // Cache hits stay free: the prompt preview is not metered, the analysis is.
        if ($replyMode && !$skipCache) {
            $hash = (string) ($cloud->payload($fields)['hash_signature'] ?? '');
            $cached = $hash === '' ? null : Capsule::table('tblsahdevcli_cache')->where('ticket_id', $this->ticketId)->where('hash_signature', $hash)->first();
            $cachedData = $cached ? AnalysisText::analysis((array) json_decode((string) $cached->ai_response, true)) : null;
            // A draft cached without a reply in it (a model's scorer JSON, from before this check) is asked for again.
            if ($cachedData && $cachedData['CLIENT_REPLY'] !== '') {
                return ['status' => 'success', 'data' => $cachedData, 'cached' => true];
            }
        }

        $result = $cloud->analyze($fields);
        $response = AnalysisText::analysis((array) ($result['data'] ?? []));
        if ($response['CLIENT_REPLY'] === '') {
            // Never cached or shown: the panel would show the model's JSON as the draft.
            throw new \Exception('The AI answered without a reply to the client. Try again, or pick another model.');
        }
        $tokenUsage = (int) ($result['tokens_used'] ?? 0);
        $executionTimeMs = (int) ($result['execution_time_ms'] ?? 0);
        $tokenDetails = (array) ($result['tokens_details'] ?? []);

        if ($replyMode) {
            Capsule::table('tblsahdevcli_cache')->insert([
                'ticket_id' => $this->ticketId,
                'hash_signature' => (string) $result['hash_signature'],
                'ai_response' => json_encode($response),
                'created_at' => Carbon::now()
            ]);
            if (!empty($this->settings['quality_scorer_enabled']) && isset($response['SCORE'])) {
                $this->insertQualityScore($response, true);
            }
        }
        $fullPrompt = json_encode(['tone' => $fields['tone'], 'instruction' => $fields['custom_instruction'], 'intent' => $fields['intent'], 'context' => $fields['context'], 'mode' => $fields['mode']], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
        $this->logAuditEntry($auditAction, $fullPrompt, json_encode($response), $tokenUsage, $executionTimeMs, self::cloudProviderName($result));
        if ($replyMode) {
            $this->logRequest($rawContext, $response, $tokenUsage, $executionTimeMs, null, $tokenDetails);
        }
        $this->incrementRateLimit();

        return [
            'status' => 'success',
            'data' => $response,
            'cached' => false,
            'execution_time_ms' => $executionTimeMs,
            'tokens_used' => $tokenUsage,
            'tokens_details' => $tokenDetails,
            'credits' => (float) ($result['credits'] ?? 0), // US dollars charged
        ];
    }

    /** getPayload / getOpenContextPayload in the v5 get_payload shape. */
    private function cloudPayload(Cloud\CloudProvider $cloud, array $fields, bool $skipCache): array
    {
        $summaryUsed = (bool) $fields['_summary_used'];
        unset($fields['_summary_used'], $fields['_raw_context']);
        $payload = $cloud->payload($fields);

        if (!$skipCache) {
            $cached = Capsule::table('tblsahdevcli_cache')->where('ticket_id', $this->ticketId)->where('hash_signature', (string) $payload['hash_signature'])->first();
            $cachedData = $cached ? AnalysisText::analysis((array) json_decode((string) $cached->ai_response, true)) : null;
            if ($cachedData && $cachedData['CLIENT_REPLY'] !== '') {
                return ['status' => 'success', 'cached' => true, 'data' => $cachedData];
            }
        }
        $openContext = $fields['mode'] === 'open_context';

        return [
            'status'                => 'success',
            'cached'                => false,
            'hash_signature'        => $payload['hash_signature'],
            'effective_provider_id' => 0,
            'providers'             => ProviderPicker::listActiveProvidersForRouting(), // synced to Cloud; the picker sends provider:<id>
            'provider'              => $payload['provider'],
            'api_url'               => '',
            'model'                 => $payload['model'],
            'temperature'           => (float) $payload['temperature'],
            'max_tokens'            => (int) $payload['max_tokens'],
            'system_prompt'         => $payload['system_prompt'],
            'user_prompt_template'  => $payload['user_prompt_template'],
            'context'               => $payload['context'],
            'tone'                  => $payload['tone'],
            'custom_instruction'    => $payload['custom_instruction'],
            'intent'                => $payload['intent'],
            'has_fallback'          => (bool) $payload['has_fallback'],
            'summary_used'          => $openContext ? false : $summaryUsed,
            'summary_available'     => $openContext ? false : $this->getSummary() !== null,
            'message_count'         => (int) $payload['message_count'],
            'summarizer_threshold'  => (int) ($this->settings['summarizer_threshold'] ?? 15),
            'processing'            => 'cloud',
        ];
    }

    private function cloudSummary(Cloud\CloudProvider $cloud): array
    {
        $scrubPII = !empty($this->settings['compliance_mode']) || !empty($this->settings['pii_scrub_enabled']);
        $extractor = new TicketDataExtractor($this->ticketId, $this->adminId);
        $extractor->compactWithMemory = false; // Engine 2: summarize the messages, not an earlier summary
        $context = $extractor->getContext($scrubPII);
        if (empty($context['messages'])) {
            return ['status' => 'error', 'message' => 'No messages found in this ticket to summarize.'];
        }
        try {
            $result = $cloud->summarize(Cloud\CloudProvider::context($context));
        } catch (\Exception $e) {
            return ['status' => 'error', 'message' => 'Summary generation failed. ' . $e->getMessage()];
        }
        $summaryText = trim((string) ($result['summary'] ?? ''));
        $this->logAuditEntry('summary', 'Sahdev Cloud summary of ' . count($context['messages']) . ' messages: ' . ($context['subject'] ?? ''), $summaryText, (int) ($result['tokens_used'] ?? 0), (int) ($result['execution_time_ms'] ?? 0), self::cloudProviderName($result));

        Capsule::table('tblsahdevcli_summaries')->where('ticket_id', $this->ticketId)->delete();
        Capsule::table('tblsahdevcli_summaries')->insert([
            'ticket_id'  => $this->ticketId,
            'admin_id'   => $this->adminId,
            'summary'    => $summaryText,
            'created_at' => Carbon::now(),
            'updated_at' => Carbon::now(),
        ]);

        return ['status' => 'success', 'summary' => $summaryText, 'message_count' => count($context['messages']), 'execution_time_ms' => (int) ($result['execution_time_ms'] ?? 0)];
    }

    private function cloudHistoricalContext(Cloud\CloudProvider $cloud, int $limit): array
    {
        $currentTicket = Capsule::table('tbltickets')->where('id', $this->ticketId)->first();
        if (!$currentTicket || empty($currentTicket->userid)) {
            return ['status' => 'error', 'message' => 'Cannot generate context for a guest or missing ticket.'];
        }
        $pastTickets = Capsule::table('tbltickets')->where('userid', $currentTicket->userid)->where('id', '!=', $this->ticketId)
            ->orderBy('date', 'desc')->limit($limit)->get();
        if ($pastTickets->isEmpty()) {
            return ['status' => 'error', 'message' => 'No previous tickets found for this client.'];
        }
        $past = [];
        foreach ($pastTickets as $pt) {
            // Same first-message rule as v5; Cloud strips tags and truncates.
            $first = Capsule::table('tblticketreplies')->where('tid', $pt->id)->orderBy('date', 'asc')->value('message') ?? (($pt->message) ? $pt->message : 'No message body recorded.');
            $past[] = ['id' => (int) $pt->id, 'date' => (string) $pt->date, 'status' => (string) $pt->status, 'title' => (string) $pt->title, 'message' => mb_substr((string) $first, 0, 20000)];
        }
        try {
            $result = $cloud->historicalContext(['id' => (int) $currentTicket->id, 'title' => (string) $currentTicket->title], $past);
        } catch (\Exception $e) {
            return ['status' => 'error', 'message' => 'Context generation failed. ' . $e->getMessage()];
        }
        $text = trim((string) ($result['historical_context'] ?? ''));
        $this->logAuditEntry('historical_context', 'Sahdev Cloud historical context over ' . count($past) . ' tickets', $text, (int) ($result['tokens_used'] ?? 0), (int) ($result['execution_time_ms'] ?? 0), self::cloudProviderName($result));

        Capsule::table('tblsahdevcli_client_context_cache')->where('ticket_id', $this->ticketId)->delete();
        Capsule::table('tblsahdevcli_client_context_cache')->insert([
            'ticket_id'          => $this->ticketId,
            'client_id'          => $currentTicket->userid,
            'historical_context' => $text,
            'created_at'         => Carbon::now(),
            'updated_at'         => Carbon::now(),
        ]);

        return ['status' => 'success', 'historical_context' => $text, 'tickets_analyzed' => count($past), 'execution_time_ms' => (int) ($result['execution_time_ms'] ?? 0)];
    }

    /** Throws on failure, like v5 rewriteReply. */
    private function cloudRewrite(Cloud\CloudProvider $cloud, string $draftText, string $tone, string $instruction): array
    {
        $scrubPII = !empty($this->settings['compliance_mode']) || !empty($this->settings['pii_scrub_enabled']);
        $context = (new TicketDataExtractor($this->ticketId, $this->adminId))->getContext($scrubPII);
        $result = $cloud->rewrite($draftText, $tone, $instruction, ['subject' => (string) ($context['subject'] ?? ''), 'client_name' => (string) ($context['client_name'] ?? '')]);
        $reply = (string) ($result['reply'] ?? '');
        $tokens = (int) ($result['tokens_used'] ?? 0);
        $this->logAuditEntry(!empty($result['fallback_used']) ? 'rewrite_fallback' : 'rewrite', 'Sahdev Cloud rewrite (' . $tone . '): ' . $draftText, $reply, $tokens, (int) ($result['execution_time_ms'] ?? 0), self::cloudProviderName($result));

        return ['status' => 'success', 'reply' => $reply, 'execution_time_ms' => (int) ($result['execution_time_ms'] ?? 0), 'tokens_used' => $tokens];
    }

    private function cloudScore(Cloud\CloudProvider $cloud, string $replyText, bool $isAiGenerated): array
    {
        $scrubPII = !empty($this->settings['compliance_mode']) || !empty($this->settings['pii_scrub_enabled']);
        $context = Cloud\CloudProvider::context((new TicketDataExtractor($this->ticketId, $this->adminId))->getContext($scrubPII));
        try {
            $result = $cloud->score($replyText, ['subject' => (string) ($context['subject'] ?? ''), 'messages' => $context['messages']]);
        } catch (\Exception $e) {
            return ['status' => 'error', 'message' => 'Scoring failed: ' . $e->getMessage()];
        }
        $scoreData = (array) ($result['data'] ?? []);
        $this->insertQualityScore($scoreData, $isAiGenerated);

        return ['status' => 'success', 'data' => $scoreData, 'execution_time_ms' => (int) ($result['execution_time_ms'] ?? 0)];
    }

    private function cloudCanned(Cloud\CloudProvider $cloud, string $draftText): array
    {
        try {
            $result = $cloud->canned($draftText);
        } catch (\Exception $e) {
            return ['status' => 'error', 'message' => 'AI generation failed: ' . $e->getMessage()];
        }
        $template = (string) ($result['template'] ?? '');
        $tokens = (int) ($result['tokens_used'] ?? 0);
        $this->logAuditEntry(!empty($result['fallback_used']) ? 'generate_canned_template_fallback' : 'generate_canned_template', 'Sahdev Cloud canned template from draft', $template, $tokens, (int) ($result['execution_time_ms'] ?? 0), self::cloudProviderName($result));

        return ['status' => 'success', 'template' => $template, 'execution_time_ms' => (int) ($result['execution_time_ms'] ?? 0), 'tokens_used' => $tokens];
    }

    private function insertQualityScore(array $score, bool $isAiGenerated): void
    {
        Capsule::table('tblsahdevcli_quality_scores')->insert([
            'ticket_id' => $this->ticketId,
            'admin_id' => $this->adminId,
            'score' => (int) ($score['SCORE'] ?? 0),
            'clarity' => (int) ($score['CLARITY'] ?? 0),
            'tone_score' => (int) ($score['TONE_SCORE'] ?? 0),
            'completeness' => (int) ($score['COMPLETENESS'] ?? 0),
            'notes' => substr((string) ($score['REPLY_NOTES'] ?? ''), 0, 500),
            'is_ai_generated' => $isAiGenerated ? 1 : 0,
            'created_at' => Carbon::now(),
            'updated_at' => Carbon::now()
        ]);
    }

    private static function cloudProviderName(array $result): string
    {
        return 'Sahdev Cloud: ' . (string) ($result['provider'] ?? 'unknown') . (!empty($result['model']) ? ' (' . $result['model'] . ')' : '');
    }
}
