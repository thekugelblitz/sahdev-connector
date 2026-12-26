<?php

namespace SahdevCloud\Lib;

use WHMCS\Database\Capsule;
use Carbon\Carbon;

require_once __DIR__ . '/ModuleLogger.php';
require_once __DIR__ . '/LiveChatToolService.php';
require_once __DIR__ . '/DiagnosticWorkflow.php';

/**
 * Class ChatService
 *
 * Hybrid Chat Orchestrator for:
 * 1. Admin Ops Copilot: Interactive command bar, safe WHMCS ops dispatcher, SSE streaming.
 * 2. Client Live Chat: Client-isolated support assistant, KB grounding, live takeover, 1-click ticket escalation.
 */
class ChatService
{
    /**
     * Ensure database connection uses utf8mb4 for full emoji and multilingual support.
     */
    public static function ensureUtf8mb4Connection(): void
    {
        try {
            Capsule::connection()->statement("SET NAMES 'utf8mb4' COLLATE 'utf8mb4_unicode_ci'");
        } catch (\Throwable $e) {
            // Silently continue if MySQL server or connection doesn't support
        }
    }

    /**
     * Safely encode 4-byte UTF-8 emojis for storage in databases that may be using 3-byte utf8.
     */
    public static function safeStorageText(string $text): string
    {
        if (empty($text)) {
            return '';
        }
        return preg_replace_callback('/[\x{10000}-\x{10FFFF}]/u', function ($match) {
            return '&#' . mb_ord($match[0], 'UTF-8') . ';';
        }, mb_scrub($text, 'UTF-8'));
    }

    /**
     * Safely decode text with emoji entities back to full UTF-8 for LLM processing or presentation.
     */
    public static function safeDisplayText(string $text): string
    {
        if (empty($text)) {
            return '';
        }
        return html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /**
     * Clean input text by decoding entities and stripping slashes.
     * Prevents &quot;, &#039;, &amp; pollution from WHMCS global input filters.
     */
    public static function cleanInputText(string $text): string
    {
        if (empty($text)) {
            return '';
        }
        $text = stripslashes($text);
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return trim($text);
    }

    /**
     * Automatically expand /shortcut commands to canned responses.
     */
    public static function expandCannedShortcut(string $text): string
    {
        $trimmed = trim($text);
        if (strpos($trimmed, '/') === 0 && strlen($trimmed) <= 64 && strpos($trimmed, ' ') === false) {
            try {
                $canned = Capsule::table('tblsahdevcli_canned_responses')
                    ->where('shortcut', $trimmed)
                    ->first();
                if ($canned && !empty($canned->template_text)) {
                    return self::cleanInputText($canned->template_text);
                }
            } catch (\Throwable $e) {}
        }
        return $text;
    }

    /**
     * The admin's own Copilot session for this uuid, or null. Never inserts:
     * opening the Copilot page must not add a thread (the first message does).
     */
    public static function findAdminSession(int $adminId, ?string $sessionUuid): ?array
    {
        if (!PermissionService::hasPermission($adminId, PermissionService::PERM_COPILOT_USE)) throw new \RuntimeException('Copilot access is not permitted.');
        self::ensureUtf8mb4Connection();
        SchemaManager::ensureChatSessionsTable();
        SchemaManager::ensureChatMessagesTable();
        SchemaManager::ensureCopilotOperationTables();

        if (empty($sessionUuid)) {
            return null;
        }
        $session = Capsule::table('tblsahdevcli_chat_sessions')
            ->where('session_uuid', $sessionUuid)
            ->where('session_type', 'admin_copilot')
            ->where('admin_id', $adminId)
            ->first();

        return $session ? (array) $session : null;
    }

    /**
     * Get or create active Admin Copilot session.
     */
    public static function getOrCreateAdminSession(int $adminId, ?string $sessionUuid = null): array
    {
        $session = self::findAdminSession($adminId, $sessionUuid);
        if ($session) {
            return $session;
        }

        $newUuid = 'copilot_' . bin2hex(random_bytes(16));
        $id = Capsule::table('tblsahdevcli_chat_sessions')->insertGetId([
            'session_uuid'    => $newUuid,
            'session_type'    => 'admin_copilot',
            'admin_id'        => $adminId,
            'client_id'       => 0,
            'status'          => 'active',
            'title'           => 'Ops Session ' . Carbon::now()->format('M j, g:i a'),
            'last_message_at' => Carbon::now(),
            'created_at'      => Carbon::now(),
            'updated_at'      => Carbon::now(),
        ]);

        return (array) Capsule::table('tblsahdevcli_chat_sessions')->where('id', $id)->first();
    }

    /**
     * Get recent conversation history for a session.
     */
    public static function getSessionMessages(int $sessionId, int $limit = 50): array
    {
        SchemaManager::ensureChatMessagesTable();

        $clientDisplayName = null;
        $session = null;
        try {
            $session = Capsule::table('tblsahdevcli_chat_sessions')->where('id', $sessionId)->first();
            if ($session) {
                if (!empty($session->client_id)) {
                    $cl = Capsule::table('tblclients')->where('id', $session->client_id)->first(['firstname', 'lastname']);
                    if ($cl) {
                        $clientDisplayName = trim(($cl->firstname ?? '') . ' ' . ($cl->lastname ?? ''));
                    }
                }
                if (empty($clientDisplayName) && !empty($session->metadata_json)) {
                    $meta = is_string($session->metadata_json) ? json_decode($session->metadata_json, true) : $session->metadata_json;
                    if (!empty($meta['name']) && trim($meta['name']) !== '') {
                        $clientDisplayName = trim($meta['name']);
                    }
                }

                if ($session->status === 'escalated_ticket') {
                    $hasEscalatedMsg = Capsule::table('tblsahdevcli_chat_messages')
                        ->where('session_id', $sessionId)
                        ->where('action_card_json', 'LIKE', '%ticket_escalated%')
                        ->exists();
                    if (!$hasEscalatedMsg) {
                        $tid = '';
                        $ticketId = 0;
                        $ticket = Capsule::table('tbltickets')
                            ->where('title', 'LIKE', "%{$session->session_uuid}%")
                            ->orWhere('message', 'LIKE', "%{$session->session_uuid}%")
                            ->orderBy('id', 'desc')
                            ->first(['id', 'tid']);
                        if ($ticket) {
                            $tid = (string)$ticket->tid;
                            $ticketId = (int)$ticket->id;
                        }
                        if (empty($tid)) {
                            $tid = 'Support';
                        }
                        Capsule::table('tblsahdevcli_chat_messages')->insert([
                            'session_id'       => $sessionId,
                            'sender_type'      => 'system',
                            'sender_id'        => (int)($session->assigned_admin_id ?? 0),
                            'sender_name'      => 'System',
                            'message_text'     => "Support Ticket #{$tid} Created: Live chat conversation escalated to staff. Our technical staff has received your complete conversation transcript and account details.",
                            'action_card_json' => json_encode([
                                'type'         => 'ticket_escalated',
                                'tid'          => $tid,
                                'ticket_id'    => $ticketId,
                                'ticket_url'   => 'supporttickets.php',
                            ]),
                            'created_at'       => $session->updated_at ?: Carbon::now(),
                        ]);
                    }
                }
            }
        } catch (\Throwable $e) {
            // Silently continue
        }

        $accessFingerprint = ($session->session_type ?? '') === 'admin_copilot' ? CopilotDatabasePolicy::fingerprint((int) $session->admin_id) : null;
        return Capsule::table('tblsahdevcli_chat_messages')
            ->where('session_id', $sessionId)
            ->orderBy('id', 'asc')
            ->limit($limit)
            ->get()
            ->map(function ($m) use ($clientDisplayName, $accessFingerprint) {
                $senderName = $m->sender_name;
                if ($m->sender_type === 'user' || $m->sender_type === 'client') {
                    if (empty($senderName) || in_array(strtolower($senderName), ['visitor', 'client', 'you'])) {
                        $senderName = !empty($clientDisplayName) ? $clientDisplayName : 'You';
                    }
                } elseif (empty($senderName)) {
                    if ($m->sender_type === 'staff' || $m->sender_type === 'admin') {
                        $senderName = 'Support Agent';
                    } elseif ($m->sender_type === 'assistant' || $m->sender_type === 'bot' || $m->sender_type === 'ai') {
                        $senderName = self::assistantName();
                    } else {
                        $senderName = 'System';
                    }
                }
                $hidden = $accessFingerprint !== null && $m->sender_type === 'assistant' && !hash_equals($accessFingerprint, (string) ($m->copilot_access_fingerprint ?? ''));
                return [
                    'id'               => (int) $m->id,
                    'sender_type'      => $m->sender_type,
                    'sender_name'      => $senderName,
                    'sender_photo'     => ChatAgentProfile::httpsUrl($m->sender_photo ?? ''),
                    'message_text'     => $hidden ? 'This earlier reply is hidden because its database access policy changed or predates access controls. Run the query again under the current rules.' : html_entity_decode((string)$m->message_text, ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                    'action_card'      => !$hidden && !empty($m->action_card_json) ? json_decode($m->action_card_json, true) : null,
                    'result_cards'     => !$hidden && !empty($m->result_cards_json) ? json_decode($m->result_cards_json, true) : [],
                    'tool_calls'       => !$hidden && !empty($m->tool_calls_json) ? json_decode($m->tool_calls_json, true) : null,
                    'rating'           => isset($m->rating) ? (int) $m->rating : null,
                    'rating_feedback'  => $m->rating_feedback ?? null,
                    'images'           => !empty($m->images_json) ? (array) json_decode((string) $m->images_json, true) : [],
                    'created_at'       => $m->created_at,
                ];
            })
            ->toArray();
    }

    /**
     * Handle message sending for Admin Copilot with tool execution and multi-turn resolution.
     */
    public static function handleAdminMessage(int $adminId, string $sessionUuid, string $userMessageText, array $pageContext = [], array $images = []): array
    {
        $session = self::getOrCreateAdminSession($adminId, $sessionUuid);
        $sessionId = (int) $session['id'];

        // 6.10.80: screenshots (data: URLs from the page) are checked, drawn again and kept before anything is recorded.
        $pics = CopilotImages::accept($adminId, (string) $session['session_uuid'], $images);
        if (!$pics['ok']) {
            if (!Capsule::table('tblsahdevcli_chat_messages')->where('session_id', $sessionId)->exists()) {
                Capsule::table('tblsahdevcli_chat_sessions')->where('id', $sessionId)->delete(); // a thread made for this message only
                return ['success' => false, 'error' => $pics['error']];
            }
            return ['success' => false, 'error' => $pics['error'], 'session_uuid' => $session['session_uuid'], 'session_id' => $sessionId];
        }

        $accessFingerprint = CopilotDatabasePolicy::fingerprint($adminId);

        $adminName = Capsule::table('tbladmins')->where('id', $adminId)->value('username') ?: 'Admin';

        // 1. Record User Message
        Capsule::table('tblsahdevcli_chat_messages')->insert([
            'session_id'   => $sessionId,
            'sender_type'  => 'user',
            'sender_id'    => $adminId,
            'sender_name'  => $adminName,
            'message_text' => self::safeStorageText($userMessageText),
            'created_at'   => Carbon::now(),
        ] + ($pics['images'] ? ['images_json' => json_encode($pics['images'])] : []));

        Capsule::table('tblsahdevcli_chat_sessions')->where('id', $sessionId)->update([
            'last_message_at' => Carbon::now(),
            'updated_at'      => Carbon::now(),
        ]);

        // 2. Every round goes to Sahdev Cloud (system prompt, route and model live there); tools run here.
        $cloud = Cloud\CloudProvider::current();
        if (!$cloud) {
            $botReply = Cloud\CloudProvider::NOT_CONNECTED;
            self::recordAssistantMessage($sessionId, $botReply);
            return [
                'success' => true,
                'reply'   => $botReply,
                'session_uuid' => $session['session_uuid'],
                'session_id' => $sessionId,
            ];
        }
        $provider = self::cloudCopilot($cloud, $adminId, $pageContext);

        // 3. Conversation & Tools
        $chatHistory = self::formatOpenAIMessages($sessionId, '');
        // 6.9.80: the customer's hosting panels through Sahdev Cloud's MCP connectors, when the switches allow.
        // 6.9.81: only the hosting accounts of the ticket, client or service on the page.
        // Hosting-panel changes skip the action-plan card, so they need the same permission as confirming one.
        $mcpCtx = ['admin_id' => $adminId, 'services' => McpTools::pageServices($pageContext),
            'may_change' => PermissionService::hasPermission($adminId, PermissionService::PERM_OPS_EXECUTE)];
        $tools = array_merge(SafeOpsService::getOpenAIToolsDefinition(), McpTools::definitions('copilot', $mcpCtx));

        $settings = [
            'temperature' => (float) self::getChatSetting('copilot_temperature', 0.70),
            'max_tokens'  => (int) self::getChatSetting('copilot_max_tokens', 2048),
        ];

        // All tool results for a round are returned together; allow dependent lookups.
        $actionCards = []; $resultCards = []; $allCalls = []; $errors = [];
        try {
            if (!method_exists($provider, 'generateChat')) throw new \RuntimeException('This Copilot provider does not support tool-enabled chat. Choose a chat provider in AI Providers.');
            $assistantContent = '';
            $callCount = 0;
            // 6.9.90: Sahdev Cloud's AI limits set the rounds (it answers max_rounds); 6 until it says, or with an older Cloud.
            $rounds = static function () use ($provider) { return method_exists($provider, 'maxRounds') ? (int) $provider->maxRounds(6) : 6; };
            for ($round = 0; $round < $rounds(); $round++) {
                if (!hash_equals($accessFingerprint, CopilotDatabasePolicy::fingerprint($adminId))) throw new \RuntimeException('Access rules changed while processing this message. Please send your request again.', 4032);
                $response = $provider->generateChat($chatHistory, $round < $rounds() - 1 ? $tools : [], $settings);
                if (!hash_equals($accessFingerprint, CopilotDatabasePolicy::fingerprint($adminId))) throw new \RuntimeException('Access rules changed while processing this message. Please send your request again.', 4032);
                $calls = $response['tool_calls'] ?? [];
                $content = trim((string) ($response['content'] ?? ''));
                if (!$calls) { $assistantContent = $content; break; }
                $chatHistory[] = ['role'=>'assistant', 'content'=>$content ?: null, 'tool_calls'=>$calls];
                foreach ($calls as $tc) {
                    $fnName = (string) ($tc['function']['name'] ?? '');
                    $raw = $tc['function']['arguments'] ?? '{}';
                    $args = is_array($raw) ? $raw : json_decode($raw, true);
                    if (++$callCount > max(12, 3 * $rounds())) $result = ['success'=>false, 'error'=>'Tool limit reached. Continue in a new message.'];
                    elseif (!is_array($args)) $result = ['success'=>false, 'error'=>'Tool arguments must be a JSON object.'];
                    elseif (McpTools::handles($fnName)) $result = McpTools::run('copilot', $fnName, $args, McpTools::by('copilot', $adminId), $mcpCtx);
                    else $result = SafeOpsService::handleOperationRequest($fnName, $args, $adminId, $sessionId);
                    $allCalls[] = $tc;
                    if (!empty($result['is_action_proposal'])) $actionCards[] = $result;
                    foreach ($result['result_cards'] ?? [] as $card) $resultCards[] = $card;
                    if (empty($result['success'])) $errors[] = $result['error'] ?? 'Operation failed.';
                    // Cards are rendered directly from server data; the model receives the same evidence.
                    unset($result['result_cards']);
                    $chatHistory[] = ['role'=>'tool', 'tool_call_id'=>$tc['id'] ?? 'call_' . $callCount, 'name'=>$fnName, 'content'=>json_encode($result)];
                }
            }
            if ($assistantContent === '') {
                if ($actionCards) $assistantContent = 'Review the saved action plan below. No database changes have been made.';
                elseif ($resultCards) $assistantContent = 'The permitted records are shown below. Open a record using its link.';
                elseif ($errors) $assistantContent = implode("\n\n", array_unique($errors));
                else throw new \RuntimeException('The AI provider returned an empty reply. Please retry or check the Copilot provider configuration.');
            }
            if (!hash_equals($accessFingerprint, CopilotDatabasePolicy::fingerprint($adminId))) throw new \RuntimeException('Access rules changed while processing this message. Please send your request again.', 4032);
            $msgId = self::recordAssistantMessage($sessionId, $assistantContent, $actionCards, $allCalls, $resultCards, $accessFingerprint);
            return ['success'=>true, 'message_id'=>$msgId, 'reply'=>$assistantContent, 'action_cards'=>$actionCards, 'result_cards'=>$resultCards, 'session_uuid'=>$session['session_uuid'], 'session_id'=>$sessionId];
        } catch (\Throwable $e) {
            if ($e->getCode() === 4032 || !hash_equals($accessFingerprint, CopilotDatabasePolicy::fingerprint($adminId))) { $actionCards = []; $resultCards = []; $allCalls = []; }
            $errorMsg = 'Copilot Error: ' . $e->getMessage();
            // Preserve completed read results / saved proposals even if the provider's final summary fails.
            self::recordAssistantMessage($sessionId, $errorMsg, $actionCards, $allCalls, $resultCards);
            return ['success'=>false, 'error'=>$errorMsg, 'action_cards'=>$actionCards, 'result_cards'=>$resultCards, 'session_uuid'=>$session['session_uuid'], 'session_id'=>$sessionId];
        }
    }

    /**
     * Real-time SSE streaming for Admin Copilot.
     */
    public static function streamAdminMessage(int $adminId, string $sessionUuid, string $userMessageText, array $pageContext, callable $onChunk): void
    {
        // Use the same authorized tool loop for both transports; never insert the user turn twice.
        $result = self::handleAdminMessage($adminId, $sessionUuid, $userMessageText, $pageContext);
        $onChunk($result['reply'] ?? $result['error'] ?? '', [
            'done'=>true, 'error'=>empty($result['success']), 'action_cards'=>$result['action_cards'] ?? [],
            'result_cards'=>$result['result_cards'] ?? [], 'session_id'=>$result['session_id'] ?? null,
            'session_uuid'=>$result['session_uuid'] ?? null,
        ]);
    }

    /**
     * Client Live Chat Session Handler with cross-tab and client_id persistence.
     */
    public static function getOrCreateClientSession(string $visitorToken, ?int $clientId = null, array $metadata = [], ?string $requestedUuid = null): array
    {
        SchemaManager::ensureChatSessionsTable();
        SchemaManager::ensureVisitorTable();

        // Update visitor presence
        Capsule::table('tblsahdevcli_client_chat_visitors')->updateOrInsert(
            ['visitor_token' => $visitorToken],
            [
                'client_id'    => $clientId ?: 0,
                'visitor_name' => $metadata['name'] ?? null,
                'visitor_email'=> $metadata['email'] ?? null,
                'current_page' => $metadata['page'] ?? null,
                'ip_address'   => $_SERVER['REMOTE_ADDR'] ?? null,
                'user_agent'   => $_SERVER['HTTP_USER_AGENT'] ?? null,
                'status'       => 'chatting',
                'last_seen_at' => Carbon::now(),
                'updated_at'   => Carbon::now(),
            ]
        );

        // 1. If explicit session_uuid was requested and belongs to this client/visitor, resume it!
        if (!empty($requestedUuid)) {
            $session = Capsule::table('tblsahdevcli_chat_sessions')
                ->where('session_uuid', $requestedUuid)
                ->where('session_type', 'client_livechat')
                ->first();
            if ($session) {
                $isOwner = false;
                $sessionClientId = (int) ($session->client_id ?? 0);

                if ($clientId && $clientId > 0) {
                    // Authenticated session: Strictly require matching logged-in client ID
                    if ($sessionClientId === (int)$clientId) {
                        $isOwner = true;
                    }
                } else {
                    // Guest caller: Strictly require guest session (client_id == 0) and matching visitor token
                    if ($sessionClientId === 0 && !empty($visitorToken) && $session->visitor_token === $visitorToken) {
                        $isOwner = true;
                    }
                }

                if ($isOwner) {
                    return (array) $session;
                }
            }
        }

        // 2. If authenticated client, find active session strictly by client_id
        $session = null;
        if ($clientId && $clientId > 0) {
            $session = Capsule::table('tblsahdevcli_chat_sessions')
                ->where('client_id', (int) $clientId)
                ->where('session_type', 'client_livechat')
                ->whereIn('status', ['active', 'taken_over'])
                ->orderBy('id', 'desc')
                ->first();
        }

        // 3. Otherwise find active session by visitor_token (strictly guest only)
        if (!$session && empty($clientId) && !empty($visitorToken)) {
            $session = Capsule::table('tblsahdevcli_chat_sessions')
                ->where('visitor_token', $visitorToken)
                ->where('session_type', 'client_livechat')
                ->where(function ($q) {
                    $q->where('client_id', 0)->orWhereNull('client_id');
                })
                ->whereIn('status', ['active', 'taken_over'])
                ->orderBy('id', 'desc')
                ->first();
        }

        if ($session) {
            return (array) $session;
        }

        // 4. Create fresh session
        $uuid = 'chat_' . bin2hex(random_bytes(16));
        $title = !empty($metadata['name']) ? "Chat with {$metadata['name']}" : "Support Chat " . Carbon::now()->format('M j, g:i a');
        $sourceDomain = !empty($metadata['source_domain']) ? trim($metadata['source_domain']) : (parse_url($_SERVER['HTTP_REFERER'] ?? '', PHP_URL_HOST) ?: 'Portal');
        $sourcePage = !empty($metadata['page_url']) ? trim($metadata['page_url']) : ($_SERVER['HTTP_REFERER'] ?? '');

        $id = Capsule::table('tblsahdevcli_chat_sessions')->insertGetId([
            'session_uuid'         => $uuid,
            'session_type'         => 'client_livechat',
            'admin_id'             => 0,
            'client_id'            => $clientId ?: 0,
            'visitor_token'        => $visitorToken,
            'status'               => 'active',
            'title'                => $title,
            'source_domain'        => $sourceDomain,
            'source_page'          => $sourcePage,
            'metadata_json'        => json_encode(ConversationMemory::stampUser($metadata, (int) $clientId)),
            'last_message_at'      => Carbon::now(),
            'new_visitor_alerted'  => 0,
            'created_at'           => Carbon::now(),
            'updated_at'           => Carbon::now(),
        ]);

        // Dispatch instant new visitor FCM push to staff phones if enabled
        try {
            $settings = Capsule::table('tblsahdevcli_settings')->first();
            $notifyVisitor = !isset($settings->client_chat_notify_new_visitor) || !empty($settings->client_chat_notify_new_visitor);
            if ($notifyVisitor && !empty($settings->firebase_notify_new_visitor ?? 1)) {
                require_once __DIR__ . '/FirebasePushService.php';
                $visitorName = !empty($metadata['name']) ? $metadata['name'] : ($clientId ? "Client #{$clientId}" : "New Visitor");
                FirebasePushService::sendNewVisitorAlert((int)$id, (string)$visitorName, (string)$sourceDomain);
            }
            BotNotify::send('chat_new_visitor', ['session_uuid' => $uuid, 'name' => (string) ($metadata['name'] ?? ($clientId ? "Client #{$clientId}" : 'New Visitor')),
                'client_id' => (int) $clientId, 'source' => (string) $sourceDomain]);
        } catch (\Throwable $pe) {}

        return (array) Capsule::table('tblsahdevcli_chat_sessions')->where('id', $id)->first();
    }

    /**
     * Handle incoming visitor message in Client Live Chat.
     */
    public static function handleClientMessage(string $visitorToken, string $messageText, ?int $clientId = null, ?string $sessionUuid = null, string $requestId = '', array $images = []): array
    {
        $key = 'chat-turn:' . hash('sha256', ($sessionUuid ?: $visitorToken) . ':' . (int) $clientId);
        if (!DiagnosticLock::acquire($key)) return ['success' => false, 'error' => 'A reply is already being prepared. Please wait before retrying.'];
        try {
            $turnKey = preg_match('/^[a-zA-Z0-9_-]{16,80}$/D', $requestId) ? hash('sha256', $key . ':' . $visitorToken . ':' . $requestId) : '';
            $bodyHash = hash('sha256', $messageText . ($images ? json_encode($images) : ''));
            if ($turnKey !== '') {
                try {
                    $saved = DiagnosticWorkflow::getTurn($turnKey);
                    if ($saved) return ($saved['body_hash'] ?? '') === $bodyHash ? $saved['response'] : ['success'=>false,'error'=>'Message identifier was already used for different text.'];
                } catch (\Throwable $e) { /* Older installations retain message-level deduplication. */ }
            }
            $response = self::processClientMessage($visitorToken, $messageText, $clientId, $sessionUuid, $images);
            if ($turnKey !== '' && !empty($response['success'])) {
                try { DiagnosticWorkflow::saveTurn($turnKey, ['body_hash'=>$bodyHash,'response'=>$response]); } catch (\Throwable $e) { ModuleLogger::warning('client_chat', 'Unable to persist message replay record.'); }
            }
            return $response;
        }
        finally { DiagnosticLock::release($key); }
    }

    private static function processClientMessage(string $visitorToken, string $messageText, ?int $clientId = null, ?string $sessionUuid = null, array $images = []): array
    {
        self::ensureUtf8mb4Connection();

        // Retrieve or create active session first to determine whether human staff is involved
        $session = self::getOrCreateClientSession($visitorToken, $clientId, [], $sessionUuid);
        $sessionId = (int) $session['id'];

        // Strict Tenant Verification: Verify caller owns this active session
        $sessionClientId = (int) ($session['client_id'] ?? 0);
        if ($clientId && $clientId > 0) {
            if ($sessionClientId !== (int) $clientId) {
                ModuleLogger::warning('client_chat_security', "Cross-tenant message rejection: user {$clientId} attempted to write to session {$session['session_uuid']} (session client: {$sessionClientId})");
                return ['success' => false, 'error' => 'Unauthorized session access.'];
            }
        } else {
            if ($sessionClientId !== 0 || empty($visitorToken) || ($session['visitor_token'] ?? '') !== $visitorToken) {
                ModuleLogger::warning('client_chat_security', "Guest cross-session message rejection: visitor attempted to write to session {$session['session_uuid']}");
                return ['success' => false, 'error' => 'Unauthorized session access.'];
            }
        }

        // Check for expired staff takeover sessions and auto-release them back to AI if idle
        self::checkTakeoverTimeouts();

        // Refresh session record after timeout check
        $freshSession = Capsule::table('tblsahdevcli_chat_sessions')->where('id', $sessionId)->first();
        if ($freshSession) {
            $session = (array) $freshSession;
        }

        $isHuman = self::isHumanAgentSession($session);

        // 6.10.12: a chat or IP paused for repeated spam or abuse (ChatSpam) takes no messages until the pause ends.
        require_once __DIR__ . '/ChatSpam.php';
        $spamIp = self::clientIp();
        // 6.10.14: a visitor staff banned or suspended (ChatSpam::ban) sends nothing, in this chat or a new one.
        if ($ban = ChatSpam::bannedFor($spamIp, (string) ($session['visitor_token'] ?? ''), (int) ($session['client_id'] ?? 0))) {
            return ['success' => false, 'error' => $ban[1], 'blocked' => true];
        }
        if (ChatSpam::blockedFor($sessionId, $spamIp) > 0) {
            return ['success' => false, 'error' => ChatSpam::BLOCKED, 'blocked' => true];
        }
        // The visitor's latest IP, so staff can ban it and the console shows the visitor's (not the viewer's) address.
        $sessionMeta = json_decode((string) ($session['metadata_json'] ?? ''), true);
        if (!is_array($sessionMeta)) $sessionMeta = [];
        if ($spamIp !== '' && ($sessionMeta['ip'] ?? '') !== $spamIp) {
            $sessionMeta['ip'] = $spamIp;
            try {
                Capsule::table('tblsahdevcli_chat_sessions')->where('id', $sessionId)->update(['metadata_json' => json_encode($sessionMeta)]);
            } catch (\Throwable $e) {
                // only the console's IP line and IP bans miss it
            }
        }

        // Active Input Sanitization: allow up to 20,000 chars for human staff chats (logs, code, configs)
        $maxMsgChars = (int) self::getChatSetting('client_chat_max_msg_chars', 1000);
        $sanitizeMax = $isHuman ? 20000 : ($maxMsgChars > 0 ? max(2000, $maxMsgChars * 2) : 2000);
        $messageText = self::sanitizeClientInput($messageText, $sanitizeMax);
        if (empty(trim($messageText))) {
            return ['success' => false, 'error' => 'Message cannot be empty.'];
        }

        // 6.9.37: a customer PIN is an approval attempt; it is stored masked and never reaches the AI.
        if (preg_match('/\bPIN\s*[:=]\s*\d/i', $messageText)) {
            $pinReply = AccountProposals::chatPin($sessionId, (int) $clientId, $messageText);
            $userMsgId = Capsule::table('tblsahdevcli_chat_messages')->insertGetId([
                'session_id' => $sessionId, 'sender_type' => 'user', 'sender_id' => $clientId ?: 0,
                'message_text' => self::safeStorageText(ClientPin::mask($messageText)), 'created_at' => Carbon::now(),
            ]);
            $replyId = self::recordAssistantMessage($sessionId, $pinReply);

            return ['success' => true, 'reply' => $pinReply, 'message_id' => $replyId, 'user_message_id' => $userMsgId, 'can_escalate' => true];
        }

        // Active Sensitive Data & PII Redaction (OWASP LLM06)
        if ((bool) self::getChatSetting('client_chat_pii_masking', 1)) {
            $messageText = self::maskSensitivePiiData($messageText);
        }

        // Quota & Rate Limiting: ONLY APPLIED TO AUTONOMOUS AI CONVERSATIONS!
        // Human agent conversations are completely exempt from message count and character quotas.
        if (!$isHuman) {
            // Check single message character limit before processing
            $preQuota = self::checkChatQuota($visitorToken, $clientId, $sessionId, $messageText);
            if (!$preQuota['allowed'] && $preQuota['reason'] === 'max_msg_chars') {
                return [
                    'success'       => false,
                    'error'         => $preQuota['message'],
                    'limit_reached' => true,
                    'limit_reason'  => 'max_msg_chars',
                    'can_escalate'  => true,
                ];
            }

            // Active Quota & Token Drain Protection Check (Client periodic limit, guest limit, session total chars)
            $quota = self::checkChatQuota($visitorToken, $clientId, $sessionId, $messageText);
            if (!$quota['allowed']) {
                $senderName = $clientId > 0
                    ? (Capsule::table('tblclients')->where('id', $clientId)->value('firstname') ?: 'Client')
                    : 'Visitor';

                // Record visitor message so their inquiry is saved in transcript
                Capsule::table('tblsahdevcli_chat_messages')->insert([
                    'session_id'   => $sessionId,
                    'sender_type'  => 'user',
                    'sender_id'    => $clientId ?: 0,
                    'sender_name'  => $senderName,
                    'message_text' => self::safeStorageText($messageText),
                    'created_at'   => Carbon::now(),
                ]);

                // Record graceful refusal / ticket escalation prompt in transcript
                self::recordAssistantMessage($sessionId, $quota['message']);

                Capsule::table('tblsahdevcli_chat_sessions')->where('id', $sessionId)->update([
                    'last_message_at' => Carbon::now(),
                    'updated_at'      => Carbon::now(),
                ]);

                ModuleLogger::info('client_chat', "Quota limit enforced [{$quota['reason']}] for session {$sessionId} (client: " . ($clientId ?: 'guest') . ")");

                // Return gracefully without calling LLM API (saving tokens and cost)
                return [
                    'success'       => true,
                    'limit_reached' => true,
                    'limit_reason'  => $quota['reason'],
                    'reply'         => $quota['message'],
                    'can_escalate'  => true,
                ];
            }

            // Active Prompt Injection Defense
            if (self::detectPromptInjection($messageText)) {
                ModuleLogger::warning('client_chat_security', "Prompt injection detected & blocked in session {$sessionId} (visitor: " . substr($visitorToken, 0, 8) . "...)");
                $safeRefusal = "I am configured to assist with official hosting inquiries, active services, domains, and billing. How can I help you with your account today?";
                self::recordAssistantMessage($sessionId, $safeRefusal);
                return [
                    'success'      => true,
                    'reply'        => $safeRefusal,
                    'can_escalate' => true,
                ];
            }

            // 6.10.12: nonsense, repeats and abuse get a warning instead of a paid answer; repeat offenders are muted.
            $previous = Capsule::table('tblsahdevcli_chat_messages')->where('session_id', $sessionId)->where('sender_type', 'user')
                ->orderBy('id', 'desc')->limit(ChatSpam::REPEATS - 1)->pluck('message_text')->all();
            $stop = ChatSpam::judge($sessionId, $spamIp, $messageText, array_map('strval', $previous));
            if ($stop !== null) {
                // The message stays in the transcript, so staff see what was sent.
                $userMsgId = Capsule::table('tblsahdevcli_chat_messages')->insertGetId([
                    'session_id' => $sessionId, 'sender_type' => 'user', 'sender_id' => $clientId ?: 0,
                    'message_text' => self::safeStorageText($messageText), 'created_at' => Carbon::now(),
                ]);
                $replyId = self::recordAssistantMessage($sessionId, $stop);
                return ['success' => true, 'reply' => $stop, 'message_id' => $replyId, 'user_message_id' => $userMsgId, 'can_escalate' => true];
            }
        }

        $senderName = null;
        if ($clientId > 0) {
            try {
                $cl = Capsule::table('tblclients')->where('id', $clientId)->first(['firstname', 'lastname']);
                if ($cl) {
                    $senderName = trim(($cl->firstname ?? '') . ' ' . ($cl->lastname ?? ''));
                }
            } catch (\Throwable $e) {}
        }
        if (empty($senderName) && !empty($session['metadata_json'])) {
            $meta = is_string($session['metadata_json']) ? json_decode($session['metadata_json'], true) : $session['metadata_json'];
            if (!empty($meta['name']) && trim($meta['name']) !== '') {
                $senderName = trim($meta['name']);
            }
        }
        if (empty($senderName)) {
            $senderName = 'You';
        }

        // 1. Record visitor message (with idempotency guard against rapid duplicate submissions)
        $cleanStorageText = self::safeStorageText($messageText);
        // 6.10.88: the visitor's pictures are checked, drawn again and kept before the message is recorded. A message
        // with pictures is never a duplicate of another: two of them may carry the same text.
        $pics = ChatImages::accept($session, $images, false, $clientId);
        if (!$pics['ok']) {
            // Staff can see every refusal in the module log: a file dressed up as a picture is refused here too.
            ModuleLogger::warning('client_chat_security', "Live chat picture refused in session {$sessionId} (client: " . ((int) $clientId ?: 'guest') . '): ' . $pics['error']);
            return ['success' => false, 'error' => $pics['error']];
        }
        $recentDuplicate = $pics['images'] ? null : Capsule::table('tblsahdevcli_chat_messages')
            ->where('session_id', $sessionId)
            ->where('sender_type', 'user')
            ->where('message_text', $cleanStorageText)
            ->where('created_at', '>=', Carbon::now()->subSeconds(3))
            ->orderBy('id', 'desc')
            ->first();

        if ($recentDuplicate) {
            $userMsgId = (int) $recentDuplicate->id;
            $previousReply = Capsule::table('tblsahdevcli_chat_messages')->where('session_id', $sessionId)->where('sender_type', 'assistant')->where('id', '>', $userMsgId)->orderBy('id')->first();
            if ($previousReply) return ['success' => true, 'message_id' => (int) $previousReply->id, 'user_message_id' => $userMsgId, 'reply' => self::safeDisplayText($previousReply->message_text), 'can_escalate' => true];
        } else {
            $userMsgId = Capsule::table('tblsahdevcli_chat_messages')->insertGetId([
                'session_id'   => $sessionId,
                'sender_type'  => 'user',
                'sender_id'    => $clientId ?: 0,
                'sender_name'  => $senderName,
                'message_text' => $cleanStorageText,
                'created_at'   => Carbon::now(),
            ] + ($pics['images'] ? ['images_json' => json_encode($pics['images'])] : []));
        }

        Capsule::table('tblsahdevcli_chat_sessions')->where('id', $sessionId)->update([
            'typing_preview'  => null,
            'typing_at'       => null,
            'last_message_at' => Carbon::now(),
            'updated_at'      => Carbon::now(),
        ]);

        // Auto-detect intent to summon a live human agent (only if not already human)
        if (!$isHuman && self::detectHumanSummonIntent($messageText)) {
            self::triggerHumanSummon($sessionId, 'Client requested human support in message');
            $freshSession = Capsule::table('tblsahdevcli_chat_sessions')->where('id', $sessionId)->first();
            if ($freshSession) {
                $session = (array) $freshSession;
                $isHuman = self::isHumanAgentSession($session);
            }
        }

        // 2. If staff has actively taken over this chat, deliver message to staff and pause AI auto-reply
        if ($isHuman) {
            // The name and photo the visitor sees (an alias hides the real name, 6.10.10).
            $shown = ChatAgentProfile::shown($session + ['id' => $sessionId]);
            $assignedAdminName = $shown['name'];

            try {
                require_once __DIR__ . '/FirebasePushService.php';
                FirebasePushService::sendChatMessageAlert(
                    $sessionId,
                    $senderName,
                    $messageText,
                    !empty($session['assigned_admin_id']) ? (int)$session['assigned_admin_id'] : null
                );
            } catch (\Throwable $pe) {
                // Ignore push dispatch errors
            }
            BotNotify::send('chat_message', ['session_uuid' => (string) $session['session_uuid'], 'name' => (string) $senderName, 'text' => $messageText,
                'assigned_admin_id' => (int) ($session['assigned_admin_id'] ?? 0)]);

            return [
                'success'             => true,
                'is_takeover'         => true,
                'status'              => 'taken_over',
                'user_message_id'     => $userMsgId,
                'assigned_admin_id'   => (int)($session['assigned_admin_id'] ?? 0),
                'assigned_admin_name' => $assignedAdminName,
                'assigned_admin_photo' => $shown['photo'],
                'message'             => 'Your message was delivered to our support agent.',
            ];
        }

        // 2.5 If customer summoned a human agent and is awaiting staff pickup
        if (in_array(($session['summon_status'] ?? ''), ['requested', 'claimed'], true)) {
            try {
                require_once __DIR__ . '/FirebasePushService.php';
                FirebasePushService::sendChatMessageAlert(
                    $sessionId,
                    $senderName,
                    $messageText,
                    !empty($session['assigned_admin_id']) ? (int)$session['assigned_admin_id'] : null
                );
            } catch (\Throwable $pe) {
                // Ignore push dispatch errors
            }
            BotNotify::send('chat_message', ['session_uuid' => (string) $session['session_uuid'], 'name' => (string) $senderName, 'text' => $messageText,
                'assigned_admin_id' => (int) ($session['assigned_admin_id'] ?? 0)]);
            return [
                'success'         => true,
                'is_summoned'     => true,
                'status'          => $session['status'] ?? 'active',
                'user_message_id' => $userMsgId,
                'reply'           => '🔔 Your message has been received by our support team. An agent will join this conversation shortly!',
            ];
        }

        $diagnostic = DiagnosticWorkflow::run($messageText, 'livechat', $sessionId, (int) $clientId, (string) $userMsgId, $pics['images'] ? ['pictures' => true] : []);
        if (($diagnostic['status'] ?? '') === 'clarification') {
            $question = $diagnostic['question'];
            $id = self::recordAssistantMessage($sessionId, $question);
            return ['success' => true, 'reply' => $question, 'message_id' => $id, 'user_message_id' => $userMsgId, 'can_escalate' => true];
        }
        $toolCallsExecuted = [];
        foreach ($diagnostic['checks'] ?? [] as $index => $check) {
            $toolCallsExecuted[] = ['id' => 'diagnostic_' . $index, 'function' => $check['tool'], 'args' => [], 'result' => $check['evidence'], 'cached' => $check['cached'], 'success' => $check['success']];
        }
        if ($toolCallsExecuted && !array_filter($toolCallsExecuted, static function ($call) { return $call['success']; })) {
            $reply = "I couldn't verify the live checks just now. Please retry shortly, or ask our support team to investigate.";
            $id = self::recordAssistantMessage($sessionId, $reply, [], $toolCallsExecuted);
            return ['success'=>true, 'reply'=>$reply, 'message_id'=>$id, 'user_message_id'=>$userMsgId, 'can_escalate'=>true, 'tool_calls'=>$toolCallsExecuted];
        }
        // 3. Fast Intent Classification & Selective Context Routing (Intercom Fin / Zendesk AI pattern)
        $intent = self::classifyQueryIntent($messageText);

        $kbContext = '';
        $clientContext = '';
        $publicContext = '';
        $catalogContext = '';

        // 3.1 Client Account Context (only when authenticated and not a pure greeting)
        if ($clientId && $clientId > 0) {
            if (!$intent['is_conversational'] && empty($diagnostic)) {
                $clientContext = self::getClientScopeSummary($clientId);
            }
        }

        // 3.15 Context Engine 2: the customer's recent tickets and chats, and this chat's messages older than the last 8.
        require_once __DIR__ . '/ContextEngine.php';
        if (ContextEngine::isV2()) {
            $engineContext = ContextEngine::chatContext($sessionId, (int) $clientId, !empty($intent['is_conversational']), $messageText);
            if ($engineContext !== '') {
                $clientContext = trim($clientContext . "\n\n" . $engineContext);
            }
        }
        $clientMemory = ContextEngine::chatMemory($sessionId, (int) $clientId, !empty($intent['is_conversational']), $messageText);

        // 3.2 Knowledge Base Grounding: strictly on technical/how-to queries (prevent irrelevant KB articles during presales/greetings)
        if (empty($diagnostic) && $intent['is_technical'] && !$intent['is_conversational'] && !$intent['is_presales']) {
            $kbContext = self::searchKnowledgeBase($messageText);
        }

        // 3.3 Public Scope (promos, gateways, SLAs): presales, billing, or general inquiries
        if ($intent['is_presales'] || $intent['is_billing'] || (!$intent['is_conversational'] && !$intent['is_technical'])) {
            try {
                require_once __DIR__ . '/ClientChatScopeService.php';
                if (class_exists('SahdevCloud\Lib\ClientChatScopeService')) {
                    $publicContext = ClientChatScopeService::buildPublicScope();
                }
            } catch (\Throwable $e) {
                ModuleLogger::error('client_chat', "Public scope error: " . $e->getMessage());
            }
        }

        // 3.4 Products/Services & Domain Catalog Grounding: presales or domain inquiries
        if (empty($diagnostic) && ($intent['is_presales'] || $intent['is_domain'] || (!$intent['is_conversational'] && !$intent['is_technical'] && !$intent['is_billing']))) {
            try {
                require_once __DIR__ . '/ProductDomainCatalogService.php';
                if (class_exists('SahdevCloud\Lib\ProductDomainCatalogService')) {
                    $catalogContext = ProductDomainCatalogService::determineContext($messageText, $clientId);
                }
            } catch (\Throwable $e) {
                ModuleLogger::error('client_chat', "Catalog determination error: " . $e->getMessage());
            }
        }

        // 3.5 Status page (6.9.73): published incidents are public statements, so they go with every non-chatty question,
        // whatever the public scope switches say. Client items join the client context; otherwise the block leads the
        // public context, ahead of the website knowledge that Sahdev Cloud replaces with its own.
        if (!$intent['is_conversational']) {
            require_once __DIR__ . '/IncidentPublic.php';
            list($statusBlock, $forClient) = IncidentPublic::chatBlock((int) $clientId);
            if ($statusBlock !== '' && $forClient) {
                $clientContext = trim($clientContext . "\n\n" . $statusBlock);
            } elseif ($statusBlock !== '') {
                $publicContext = trim($statusBlock . "\n\n" . $publicContext);
            }
        }

        // Optional custom organization guidelines set in admin settings
        $customOrgPrompt = trim((string) self::getChatSetting('client_chat_system_prompt', ''));

        $systemUrl = self::getWhmcsSystemUrl();

        // The data blocks go to Sahdev Cloud, which assembles the prompt and answers.
        $cloud = Cloud\CloudProvider::current();
        if (!$cloud) {
            ModuleLogger::warning('client_chat', Cloud\CloudProvider::NOT_CONNECTED);
            $fallback = self::normalizeMarkdownLinks("Thank you for reaching out! Our team is currently reviewing your message. You can also open a support ticket for immediate assistance.");
            $msgId = self::recordAssistantMessage($sessionId, $fallback);
            return [
                'success'         => true,
                'message_id'      => $msgId,
                'user_message_id' => $userMsgId ?? null,
                'reply'           => $fallback,
                'debug_hint'      => Cloud\CloudProvider::NOT_CONNECTED,
            ];
        }

        // 6.9.44: fixes from Sahdev's safe list for the client's own site follow the answer as cards, approved with the PIN.
        FixChat::later($sessionId, (int) $clientId, (array) $diagnostic);

        // 6.10.67: live chat points a signed-in client to the AI assistant page when it can look into their hosting.
        $assistant = $clientId ? ClientAi::forChat((int) $clientId) : [];

        return self::cloudClientReply($cloud, $sessionId, $sessionUuid, $userMsgId ?? null, $toolCallsExecuted, [
            'intent' => $intent, 'client_context' => $clientContext, 'kb_context' => $kbContext, 'public_context' => $publicContext,
            'catalog_context' => $catalogContext, 'custom_org_prompt' => $customOrgPrompt, 'system_url' => $systemUrl,
            'diagnostic_block' => DiagnosticWorkflow::promptBlock($diagnostic), 'sender_name' => $senderName, 'message_text' => $messageText,
        ] + ($clientMemory ? ['client_memory' => $clientMemory] : []) + ($assistant ? ['ai_page' => $assistant] : []), $clientId, $diagnostic);
    }

    /**
     * Sanitizes text for WHMCS ticket storage to prevent MySQL utf8 (utf8mb3) silent truncation.
     * Replaces 4-byte emojis with clean, professional text badges and strips any remaining 4-byte code points.
     */
    public static function sanitizeForWhmcsTicket(string $text): string
    {
        $replacements = [
            '💬' => '[Live Chat]',
            '📋' => '[Transcript]',
            '👤' => '[Customer]',
            '🛡️' => '[Staff]',
            '🛡'  => '[Staff]',
            '🤖' => '[AI Assistant]',
            'ℹ️' => '[Info]',
            'ℹ'  => '[Info]',
            '⚠️' => '[Notice]',
            '⚠'  => '[Notice]',
            '✅' => '[Yes]',
            '❌' => '[No]',
            '🎫' => '[Ticket]',
            '💡' => '[Tip]',
            '⚡' => '[Quick]',
        ];
        $text = strtr($text, $replacements);
        // Strip any 4-byte UTF-8 sequences that crash or truncate standard MySQL utf8 tables
        $clean = preg_replace('/[\x{10000}-\x{10FFFF}]/u', '', $text);
        return $clean !== null ? $clean : $text;
    }

    /**
     * 1-Click Support Ticket Escalation: Converts the full chat transcript into a WHMCS ticket.
     * Handles both authenticated clients and guest visitors seamlessly.
     */
    public static function escalateChatToTicket(string $sessionUuid, ?int $clientId = null, string $visitorToken = '', string $department = 'Support', string $customName = '', string $customEmail = ''): array
    {
        $session = Capsule::table('tblsahdevcli_chat_sessions')->where('session_uuid', $sessionUuid)->first();
        if (!$session) {
            return ['success' => false, 'error' => "Session not found."];
        }

        // 1. Prevent duplicate escalation abuse
        if ($session->status === 'escalated_ticket') {
            return ['success' => false, 'error' => "This conversation has already been escalated to a support ticket."];
        }

        // 2. Strict Tenant Authorization Verification (BOLA / IDOR Prevention)
        $sessionClientId = (int) ($session->client_id ?? 0);
        if ($clientId && $clientId > 0) {
            // Authenticated caller: Strictly require session belongs to this client ID
            if ($sessionClientId !== (int) $clientId) {
                ModuleLogger::warning('client_chat_security', "BOLA escalation attempt blocked: user {$clientId} attempted to escalate ticket for session {$sessionUuid} (session client: {$sessionClientId})");
                return ['success' => false, 'error' => "Unauthorized: You do not own this chat session."];
            }
            $userId = (int) $clientId;
        } else {
            // Guest caller: Strictly require guest session (client_id == 0) and matching visitor token
            if ($sessionClientId !== 0 || empty($visitorToken) || $session->visitor_token !== $visitorToken) {
                ModuleLogger::warning('client_chat_security', "Unauthorized guest escalation attempt for session {$sessionUuid} with mismatched visitor credentials");
                return ['success' => false, 'error' => "Unauthorized: Invalid session credentials."];
            }
            $userId = 0;
        }

        $systemUrl = self::getWhmcsSystemUrl();
        $clientName = 'Live Chat Visitor';
        $clientEmail = 'visitor@chat.local';

        if ($userId > 0) {
            $cl = Capsule::table('tblclients')->where('id', $userId)->first(['firstname', 'lastname', 'email']);
            if ($cl) {
                $clientName = trim(($cl->firstname ?? '') . ' ' . ($cl->lastname ?? ''));
                $clientEmail = $cl->email ?: 'visitor@chat.local';
            }
        } else {
            // Unauthenticated / Guest visitor: Use provided custom contact info if given
            $customName = trim($customName);
            $customEmail = trim($customEmail);
            if (!empty($customName)) {
                $clientName = self::sanitizeClientInput($customName, 100);
            }
            if (!empty($customEmail) && filter_var($customEmail, FILTER_VALIDATE_EMAIL)) {
                $clientEmail = $customEmail;
                // If this email matches a registered client in WHMCS, link to their account
                $existingClient = Capsule::table('tblclients')->where('email', $customEmail)->first(['id', 'firstname', 'lastname', 'email']);
                if ($existingClient) {
                    $userId = (int) $existingClient->id;
                    if (empty($customName)) {
                        $clientName = trim(($existingClient->firstname ?? '') . ' ' . ($existingClient->lastname ?? '')) ?: $clientName;
                    }
                }
            }
        }

        $messages = self::getSessionMessages((int) $session->id, 100);

        // Build elegant, executive Markdown ticket transcript with Stored XSS defense
        $nowFormatted = Carbon::now()->toDayDateTimeString();
        $safeClientName = htmlspecialchars($clientName, ENT_QUOTES, 'UTF-8');
        $safeClientEmail = htmlspecialchars($clientEmail, ENT_QUOTES, 'UTF-8');
        $safeUuid = htmlspecialchars($session->session_uuid, ENT_QUOTES, 'UTF-8');

        $transcript = "### [Live Chat] Escalation Transcript\n\n";
        $transcript .= "| Field | Details |\n";
        $transcript .= "|:---|:---|\n";
        $transcript .= "| **Customer** | {$safeClientName} (`{$safeClientEmail}`) |\n";
        $transcript .= "| **Escalated Date** | {$nowFormatted} |\n";
        $transcript .= "| **Live Chat Session** | `{$safeUuid}` |\n";
        if (!empty($systemUrl)) {
            $transcript .= "| **Client Area** | [Open Portal]({$systemUrl}/clientarea.php) |\n";
        }
        $transcript .= "\n---\n\n";
        $transcript .= "#### [Transcript] Conversation Thread\n\n";

        foreach ($messages as $m) {
            $time = Carbon::parse($m['created_at'])->format('g:i A');
            $sender = htmlspecialchars($m['sender_name'] ?: 'User', ENT_QUOTES, 'UTF-8');
            $rawMsg = trim((string)$m['message_text']);
            // Decode any WHMCS global HTML entities so messages like I'm aren't corrupted
            $rawMsg = html_entity_decode($rawMsg, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $safeMsg = htmlspecialchars($rawMsg, ENT_NOQUOTES, 'UTF-8');
            $msgContent = self::normalizeMarkdownLinks($safeMsg);

            if ($m['sender_type'] === 'user') {
                $transcript .= "**[Customer] {$sender}** &bull; `{$time}`\n\n";
                $transcript .= "> " . str_replace("\n", "\n> ", $msgContent) . "\n\n";
            } elseif ($m['sender_type'] === 'staff') {
                $transcript .= "**[Staff] {$sender}** &bull; `{$time}`\n\n";
                $transcript .= $msgContent . "\n\n";
            } elseif ($m['sender_type'] === 'system') {
                $transcript .= "*[Info] {$msgContent}* &bull; `{$time}`\n\n";
            } else {
                $transcript .= "**[AI Assistant] {$sender}** &bull; `{$time}`\n\n";
                $transcript .= $msgContent . "\n\n";
            }
            $transcript .= "---\n\n";
        }

        $transcript .= "*This ticket was escalated automatically from a live customer conversation with " . self::assistantName() . ".*";

        // Sanitize for WHMCS database (replaces emojis, strips 4-byte UTF-8 to prevent MySQL utf8 truncation)
        $cleanTranscript = self::sanitizeForWhmcsTicket($transcript);
        $cleanSubject = self::sanitizeForWhmcsTicket("Live Chat Escalation: " . ($session->title ?: "Support Inquiry"));

        // Resolve Target Department
        $configuredDeptId = (int) self::getChatSetting('client_chat_department_id', 0);
        $deptId = 0;
        if ($configuredDeptId > 0 && Capsule::table('tblticketdepartments')->where('id', $configuredDeptId)->exists()) {
            $deptId = $configuredDeptId;
        } else {
            // Intelligent Auto-Routing: Search for general/customer/technical support first, avoiding compliance or abuse
            $preferredDept = Capsule::table('tblticketdepartments')
                ->where(function ($q) {
                    $q->where('name', 'LIKE', '%support%')
                      ->orWhere('name', 'LIKE', '%general%')
                      ->orWhere('name', 'LIKE', '%help%')
                      ->orWhere('name', 'LIKE', '%customer%')
                      ->orWhere('name', 'LIKE', '%billing%');
                })
                ->where('name', 'NOT LIKE', '%abuse%')
                ->where('name', 'NOT LIKE', '%compliance%')
                ->orderBy('order', 'asc')
                ->value('id');

            $deptId = $preferredDept ?: (Capsule::table('tblticketdepartments')->value('id') ?: 1);
        }

        // Designated Staff Identity for Live Chat Escalations
        $designatedAdminId = (int) self::getChatSetting('client_chat_admin_id', 0);
        $designatedAdminUsername = trim((string) self::getChatSetting('client_chat_admin_username', ''));

        $escalateAdmin = null;
        if ($designatedAdminId > 0) {
            $escalateAdmin = Capsule::table('tbladmins')->where('id', $designatedAdminId)->first();
        }
        if (!$escalateAdmin && !empty($designatedAdminUsername)) {
            $escalateAdmin = Capsule::table('tbladmins')->where('username', $designatedAdminUsername)->first();
        }
        if (!$escalateAdmin) {
            $escalateAdmin = Capsule::table('tbladmins')->where('disabled', 0)->first();
        }

        $adminUsername = '';
        $adminDisplayName = '';
        if ($escalateAdmin) {
            $adminUsername = $escalateAdmin->username;
            $adminDisplayName = trim(($escalateAdmin->firstname ?? '') . ' ' . ($escalateAdmin->lastname ?? ''));
            if (empty($adminDisplayName)) {
                $adminDisplayName = $adminUsername;
            }
        }

        if (function_exists('localAPI')) {
            $apiParams = [
                'deptid'     => $deptId,
                'subject'    => $cleanSubject,
                'message'    => $cleanTranscript,
                'priority'   => 'Medium',
                'admin'      => true,
            ];
            if ($userId > 0) {
                $apiParams['clientid'] = $userId;
            } else {
                $apiParams['name']  = $clientName;
                $apiParams['email'] = $clientEmail;
            }
            if (!empty($adminUsername)) {
                $apiParams['adminusername'] = $adminUsername;
            }
            $res = localAPI('OpenTicket', $apiParams, !empty($adminUsername) ? $adminUsername : null);

            if (!empty($res['result']) && $res['result'] === 'success') {
                $ticketId = (int) ($res['id'] ?? 0);
                $tid = (string) ($res['tid'] ?? '');

                // Ensure ticket and replies are attributed to designated admin Full Name (never raw username to client)
                if ($ticketId > 0 && !empty($adminDisplayName)) {
                    try {
                        Capsule::table('tbltickets')->where('id', $ticketId)->update([
                            'admin' => $adminDisplayName,
                            'flag'  => $escalateAdmin ? (int)$escalateAdmin->id : 0,
                        ]);
                        Capsule::table('tblticketreplies')->where('tid', $ticketId)->update([
                            'admin' => $adminDisplayName,
                        ]);
                    } catch (\Throwable $e) {}
                }

                // Fetch ticket access key (c) if guest for secure direct link
                $accessKey = '';
                if ($ticketId > 0) {
                    $accessKey = (string) Capsule::table('tbltickets')->where('id', $ticketId)->value('c');
                }

                Capsule::table('tblsahdevcli_chat_sessions')->where('id', $session->id)->update([
                    'status'            => 'escalated_ticket',
                    'assigned_admin_id' => $designatedAdminId ?: 0,
                    'updated_at'        => Carbon::now(),
                ]);
                ConversationMemory::linkChat((int) $session->id, (int) $ticketId);

                ModuleLogger::info('client_chat', "Live chat session {$sessionUuid} escalated to ticket #{$tid} (user: " . ($userId ?: 'guest') . ") attributed to admin " . ($adminUsername ?: 'System') . " (ID: {$designatedAdminId})");

                // Generate appropriate ticket URL for client/guest: Always link to supporttickets.php
                $ticketUrl = !empty($systemUrl)
                    ? rtrim($systemUrl, '/') . '/supporttickets.php'
                    : 'supporttickets.php';

                // Persist the escalation confirmation card message in tblsahdevcli_chat_messages
                Capsule::table('tblsahdevcli_chat_messages')->insert([
                    'session_id'       => $session->id,
                    'sender_type'      => 'system',
                    'sender_id'        => $designatedAdminId ?: 0,
                    'sender_name'      => 'System',
                    'message_text'     => "Support Ticket #{$tid} Created: Live chat conversation escalated to staff. Our technical staff has received your complete conversation transcript and account details.",
                    'action_card_json' => json_encode([
                        'type'         => 'ticket_escalated',
                        'tid'          => $tid,
                        'ticket_id'    => $ticketId,
                        'ticket_url'   => 'supporttickets.php',
                        'client_email' => $clientEmail,
                    ]),
                    'created_at'       => Carbon::now(),
                ]);

                return [
                    'success'      => true,
                    'ticket_id'    => $ticketId,
                    'tid'          => $tid,
                    'ticket_url'   => $ticketUrl,
                    'client_email' => $clientEmail,
                    'client_name'  => $clientName,
                    'message'      => "Ticket #{$tid} created successfully.",
                ];
            } else {
                ModuleLogger::warning('client_chat', "localAPI OpenTicket returned non-success: " . json_encode($res) . ". Falling back to direct database insert.");
            }
        }

        // Direct database insert fallback
        $tid = rand(100000, 999999);
        $accessKey = substr(md5(uniqid(rand(), true)), 0, 10);
        $ticketPayload = [
            'did'        => $deptId,
            'userid'     => $userId,
            'name'       => $clientName,
            'email'      => $clientEmail,
            'date'       => Carbon::now(),
            'title'      => $cleanSubject,
            'message'    => $cleanTranscript,
            'status'     => 'Open',
            'urgency'    => 'Medium',
            'lastreply'  => Carbon::now(),
            'tid'        => $tid,
            'c'          => $accessKey,
        ];
        if ($escalateAdmin) {
            $ticketPayload['flag'] = $escalateAdmin->id;
            $ticketPayload['admin'] = $adminDisplayName;
        }
        $ticketId = Capsule::table('tbltickets')->insertGetId($ticketPayload);

        Capsule::table('tblsahdevcli_chat_sessions')->where('id', $session->id)->update([
            'status'            => 'escalated_ticket',
            'assigned_admin_id' => $designatedAdminId ?: 0,
            'updated_at'        => Carbon::now(),
        ]);
        ConversationMemory::linkChat((int) $session->id, (int) $ticketId);

        ModuleLogger::info('client_chat', "Live chat session {$sessionUuid} escalated to ticket #{$tid} via direct insert attributed to admin " . ($adminUsername ?: 'System'));

        $ticketUrl = !empty($systemUrl)
            ? rtrim($systemUrl, '/') . '/supporttickets.php'
            : 'supporttickets.php';

        // Persist the escalation confirmation card message in tblsahdevcli_chat_messages
        Capsule::table('tblsahdevcli_chat_messages')->insert([
            'session_id'       => $session->id,
            'sender_type'      => 'system',
            'sender_id'        => $designatedAdminId ?: 0,
            'sender_name'      => 'System',
            'message_text'     => "Support Ticket #{$tid} Created: Live chat conversation escalated to staff. Our technical staff has received your complete conversation transcript and account details.",
            'action_card_json' => json_encode([
                'type'         => 'ticket_escalated',
                'tid'          => $tid,
                'ticket_id'    => $ticketId,
                'ticket_url'   => 'supporttickets.php',
                'client_email' => $clientEmail,
            ]),
            'created_at'       => Carbon::now(),
        ]);

        return [
            'success'      => true,
            'ticket_id'    => $ticketId,
            'tid'          => $tid,
            'ticket_url'   => $ticketUrl,
            'client_email' => $clientEmail,
            'client_name'  => $clientName,
            'message'      => "Support Ticket #{$tid} created successfully.",
        ];
    }

    /**
     * Live Staff Takeover: Admin claims active visitor chat.
     */
    public static function takeoverSession(string $sessionUuid, int $adminId, ?string $joinAs = null): array
    {
        $session = Capsule::table('tblsahdevcli_chat_sessions')->where('session_uuid', $sessionUuid)->first();
        if (!$session) {
            return ['success' => false, 'error' => "Session not found."];
        }
        // The name the visitor sees (an alias, or the full name; never the login name).
        $adminName = ChatAgentProfile::join($session, $adminId, $joinAs)['name'];

        Capsule::table('tblsahdevcli_chat_sessions')->where('id', $session->id)->update([
            'status'            => 'taken_over',
            'assigned_admin_id' => $adminId,
            'updated_at'        => Carbon::now(),
        ]);

        // Post system announcement in chat
        Capsule::table('tblsahdevcli_chat_messages')->insert([
            'session_id'   => $session->id,
            'sender_type'  => 'system',
            'sender_id'    => $adminId,
            'sender_name'  => 'System',
            'message_text' => "Staff member {$adminName} has joined the conversation to assist you.",
            'created_at'   => Carbon::now(),
        ]);

        return [
            'success'    => true,
            'session_id' => $session->id,
            'admin_name' => $adminName,
        ];
    }

    /** 6.10.10: a staff message row with the photo the visitor sees beside it (when there is one and the column exists). */
    public static function withSenderPhoto(array $row, string $photo): array
    {
        static $hasColumn = null;
        if ($photo === '') {
            return $row;
        }
        if ($hasColumn === null) {
            try {
                $hasColumn = Capsule::schema()->hasColumn('tblsahdevcli_chat_messages', 'sender_photo');
            } catch (\Throwable $e) {
                $hasColumn = false;
            }
        }
        if ($hasColumn) {
            $row['sender_photo'] = $photo;
        }

        return $row;
    }

    /**
     * Send staff reply to a visitor in an active takeover session.
     */
    public static function sendStaffReply(string $sessionUuid, int $adminId, string $messageText): array
    {
        $session = Capsule::table('tblsahdevcli_chat_sessions')->where('session_uuid', $sessionUuid)->first();
        if (!$session) {
            return ['success' => false, 'error' => "Session not found."];
        }

        $who = ChatAgentProfile::join($session, $adminId);
        $adminName = $who['name'];

        $msgId = Capsule::table('tblsahdevcli_chat_messages')->insertGetId(self::withSenderPhoto([
            'session_id'   => $session->id,
            'sender_type'  => 'staff',
            'sender_id'    => $adminId,
            'sender_name'  => $adminName,
            'message_text' => $messageText,
            'created_at'   => Carbon::now(),
        ], $who['photo']));
        BotLinks::pushChat($session, $messageText, $adminName);

        Capsule::table('tblsahdevcli_chat_sessions')->where('id', $session->id)->update([
            'last_message_at' => Carbon::now(),
            'updated_at'      => Carbon::now(),
        ]);

        return [
            'success'    => true,
            'message_id' => $msgId,
            'admin_name' => $adminName,
            'created_at' => Carbon::now()->toDateTimeString(),
        ];
    }

    /**
     * Format past conversation messages for OpenAI-compatible payload.
     * Implements rolling window and history compression to prevent prompt bloat.
     */
    private static function formatOpenAIMessages(int $sessionId, string $systemPrompt): array
    {
        $session = Capsule::table('tblsahdevcli_chat_sessions')->where('id', $sessionId)->first();
        $accessFingerprint = ($session->session_type ?? '') === 'admin_copilot' ? CopilotDatabasePolicy::fingerprint((int) $session->admin_id) : null;
        $out = [
            ['role' => 'system', 'content' => $systemPrompt],
        ];

        // Sliding window: keep up to last 8 messages
        $rows = Capsule::table('tblsahdevcli_chat_messages')
            ->where('session_id', $sessionId)
            ->orderBy('id', 'desc')
            ->limit(8)
            ->get()
            ->reverse();

        $rowsArr = $rows->values()->all();
        $total = count($rowsArr);
        // 6.10.80: a staff member's screenshots go along with their newest Copilot messages (text and picture parts).
        // 6.10.88: in a live chat the visitor's pictures go along the same way (staff pictures stay text for the AI).
        $pictures = $accessFingerprint !== null ? CopilotImages::forModel((string) $session->session_uuid, $rowsArr) : ChatImages::forModel((string) $session->session_uuid, $rowsArr);

        foreach ($rowsArr as $idx => $r) {
            $role = ($r->sender_type === 'user') ? 'user' : 'assistant';
            if ($role === 'assistant' && $accessFingerprint !== null && !hash_equals($accessFingerprint, (string) ($r->copilot_access_fingerprint ?? ''))) continue;
            $decodedText = self::safeDisplayText((string) ($r->message_text ?? ''));
            $decodedText = trim($decodedText);
            if (empty($decodedText)) {
                continue;
            }
            if ($role === 'user' && !empty($r->images_json)) {
                $parts = [];
                foreach ($pictures[(int) $r->id] ?? [] as $url) $parts[] = ['type' => 'image_url', 'image_url' => ['url' => $url]];
                $left = count((array) json_decode((string) $r->images_json, true)) - count($parts);
                if ($left > 0) $decodedText .= "\n[" . $left . ($accessFingerprint !== null ? ' screenshot(s)' : ' picture(s)') . ' were attached here, not sent again.]';
                if ($parts) {
                    $out[] = ['role' => 'user', 'content' => array_merge([['type' => 'text', 'text' => $decodedText]], $parts)];
                    continue;
                }
            }

            // For older assistant messages (not the immediate last turn), compress long tutorials
            // so 400-word guides from previous turns don't repeatedly bloat new turns.
            $isLatestTurn = ($idx >= $total - 2);
            if ($role === 'assistant' && !$isLatestTurn && mb_strlen($decodedText) > 280) {
                $decodedText = mb_substr($decodedText, 0, 250) . " ... [earlier response shortened for brevity]";
            }

            if ($role === 'assistant' && !empty($r->result_cards_json)) {
                $contexts = [];
                foreach (json_decode($r->result_cards_json, true) ?: [] as $card) if (!empty($card['context'])) $contexts[] = $card['context'];
                if ($contexts) $decodedText .= "\n[Verified record context from earlier tools: " . json_encode($contexts) . ']';
            }
            $out[] = ['role' => $role, 'content' => $decodedText];
        }

        return $out;
    }

    /** The AI's name in chats: the name the workspace gave its AI in Sahdev Cloud (library agent_name), else Cloud's default "Sahdev". */
    public static function assistantName(): string
    {
        try {
            $name = trim((string) Capsule::table('tblsahdevcli_settings')->value('cloud_agent_name'));
        } catch (\Throwable $e) {
            $name = ''; // older schema without the column
        }

        return $name !== '' ? $name : 'Sahdev';
    }

    private static function recordAssistantMessage(int $sessionId, string $text, array $actionCards = [], array $toolCalls = [], array $resultCards = [], ?string $accessFingerprint = null): int
    {
        self::ensureUtf8mb4Connection();
        $session = Capsule::table('tblsahdevcli_chat_sessions')->where('id', $sessionId)->first();
        $accessFingerprint = $accessFingerprint ?? (($session->session_type ?? '') === 'admin_copilot' ? CopilotDatabasePolicy::fingerprint((int) $session->admin_id) : null);
        return Capsule::table('tblsahdevcli_chat_messages')->insertGetId([
            'session_id'        => $sessionId,
            'sender_type'       => 'assistant',
            'sender_id'         => 0,
            'sender_name'       => self::assistantName(),
            'message_text'      => self::safeStorageText($text),
            'action_card_json'  => !empty($actionCards) ? json_encode($actionCards) : null,
            'tool_calls_json'   => !empty($toolCalls) ? json_encode($toolCalls) : null,
            'result_cards_json' => !empty($resultCards) ? json_encode($resultCards) : null,
            'copilot_access_fingerprint' => $accessFingerprint,
            'created_at'        => Carbon::now(),
        ]);
    }

    public static function getWhmcsSystemUrl(): string
    {
        try {
            if (class_exists('\WHMCS\Config\Setting')) {
                $su = \WHMCS\Config\Setting::getValue('SystemSSLURL') ?: \WHMCS\Config\Setting::getValue('SystemURL');
                if (!empty($su)) {
                    return rtrim($su, '/');
                }
            }
            if (!empty($GLOBALS['CONFIG']['SystemSSLURL'])) {
                return rtrim($GLOBALS['CONFIG']['SystemSSLURL'], '/');
            }
            if (!empty($GLOBALS['CONFIG']['SystemURL'])) {
                return rtrim($GLOBALS['CONFIG']['SystemURL'], '/');
            }
            $dbUrl = Capsule::table('tblconfiguration')->where('setting', 'SystemSSLURL')->value('value')
                ?: Capsule::table('tblconfiguration')->where('setting', 'SystemURL')->value('value');
            if (!empty($dbUrl)) {
                return rtrim($dbUrl, '/');
            }
        } catch (\Throwable $e) {}

        return '';
    }

    public static function normalizeMarkdownLinks(string $text): string
    {
        $systemUrl = self::getWhmcsSystemUrl();
        if (empty($systemUrl)) {
            return $text;
        }

        return preg_replace_callback('/\[([^\]]+)\]\(([^)\s]+)\)/', function ($m) use ($systemUrl) {
            $anchor = $m[1];
            $href = trim($m[2]);

            // If already absolute or mailto/tel/hash, keep as is
            if (preg_match('/^(https?:\/\/|mailto:|tel:|#)/i', $href)) {
                return $m[0];
            }

            $fullUrl = rtrim($systemUrl, '/') . '/' . ltrim($href, '/');
            return "[{$anchor}]({$fullUrl})";
        }, $text);
    }

    /** Cloudflare's edge ranges, from cloudflare.com/ips-v4 and /ips-v6 (2026-12). */
    private const CLOUDFLARE_RANGES = [
        '173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22', '141.101.64.0/18',
        '108.162.192.0/18', '190.93.240.0/20', '188.114.96.0/20', '197.234.240.0/22', '198.41.128.0/17',
        '162.158.0.0/15', '104.16.0.0/13', '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
        '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32', '2405:8100::/32',
        '2a06:98c0::/29', '2c0f:f248::/32',
    ];

    /**
     * The visitor's IP for rate limits. Behind Cloudflare, REMOTE_ADDR is an edge server that many
     * visitors share, so CF-Connecting-IP is used instead, but only when the request really came
     * from a Cloudflare address: anyone can send that header straight to the server.
     */
    public static function clientIp(): string
    {
        $remote = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        $forwarded = trim((string) ($_SERVER['HTTP_CF_CONNECTING_IP'] ?? ''));
        if ($forwarded !== '' && filter_var($forwarded, FILTER_VALIDATE_IP) && self::ipInRanges($remote, self::CLOUDFLARE_RANGES)) {
            return $forwarded;
        }
        return $remote !== '' ? $remote : '127.0.0.1';
    }

    /** @param string[] $cidrs */
    private static function ipInRanges(string $ip, array $cidrs): bool
    {
        $bin = @inet_pton($ip);
        if ($bin === false) {
            return false;
        }
        foreach ($cidrs as $cidr) {
            [$net, $bits] = explode('/', $cidr);
            $netBin = inet_pton($net);
            if (strlen($netBin) !== strlen($bin)) {
                continue;
            }
            $bytes = intdiv((int) $bits, 8);
            $rest = (int) $bits % 8;
            if (substr($bin, 0, $bytes) !== substr($netBin, 0, $bytes)) {
                continue;
            }
            if ($rest === 0 || ((ord($bin[$bytes]) ^ ord($netBin[$bytes])) & (0xFF << (8 - $rest)) & 0xFF) === 0) {
                return true;
            }
        }
        return false;
    }

    /**
     * The refusal for one more AI chat message, or null when it may go. 20 a minute per visitor; and as
     * the visitor picks visitor_token (a new one per message would skip that limit and the guest allowance
     * in checkChatQuota), 120 a minute per IP and, for guests, twenty guests' allowance a day per IP.
     * 6.10.12: raised from 10, 30 and ten guests: an office or mobile network shares one IP among many
     * visitors, and a real customer sends more than 10 messages in a chat. ChatSpam stops floods instead.
     * 6.10.13: both per-minute numbers are settings (ChatSpam::rules), up to the super admin's ceiling on Cloud.
     *
     * @return array{retry_after:int, message:string}|null
     */
    public static function messageLimit(string $ip, string $visitorToken, ?int $clientId): ?array
    {
        require_once __DIR__ . '/ChatSpam.php';
        $rules = ChatSpam::rules();
        $rl = self::checkRateLimit('msg_' . md5($ip . '_' . $visitorToken), 'message', $rules['visitor_minute'], 60);
        if ($rl['allowed']) {
            $rl = self::checkRateLimit('msg_ip_' . md5($ip), 'message_ip', $rules['ip_minute'], 60);
        }
        if (!$rl['allowed']) {
            return ['retry_after' => $rl['retry_after'], 'message' => "You are sending messages too quickly. Please wait {$rl['retry_after']} seconds before sending another message."];
        }

        $guestLimit = $clientId ? 0 : (int) self::getChatSetting('client_chat_guest_limit_count', 30);
        if ($guestLimit > 0) {
            $day = self::checkRateLimit('guest_ip_' . md5($ip), 'guest_day', $guestLimit * 20, 86400);
            if (!$day['allowed']) {
                return ['retry_after' => $day['retry_after'], 'message' => "Guest chat from your network has reached today's limit. Please log in to your account or open a support ticket."];
            }
        }
        return null;
    }

    /**
     * The Origin another site may read this answer from, or '' for none. Only the chat widget's own
     * actions (client_chat_*) ever answer another site: the admin and staff-app actions never do, so
     * a page elsewhere cannot read them with a logged-in admin's cookie. A blank list or '*' allows
     * any site, as before; otherwise the origin's host must match one listed host or pattern.
     */
    public static function corsOrigin(string $origin, string $action, bool $embedEnabled, string $allowedOrigins): string
    {
        if ($origin === '' || !$embedEnabled || strpos($action, 'client_chat_') !== 0) {
            return '';
        }
        $allowedOrigins = trim($allowedOrigins);
        if ($allowedOrigins === '' || $allowedOrigins === '*') {
            return $origin;
        }
        $originHost = parse_url($origin, PHP_URL_HOST) ?: $origin;
        foreach (array_map('trim', explode(',', $allowedOrigins)) as $allowed) {
            $allowedHost = parse_url($allowed, PHP_URL_HOST) ?: $allowed;
            if ($allowedHost !== '' && (strcasecmp($originHost, $allowedHost) === 0 || fnmatch($allowedHost, $originHost))) {
                return $origin;
            }
        }
        return '';
    }

    /**
     * Whether a chat request from $origin may act as the WHMCS client logged in in that browser.
     * WHMCS itself (no Origin, or its own host) and sites listed by name may. A site allowed only by
     * "any site" ('' or '*') gets a working widget for guests, never the client's account: the
     * credentialed CORS answer would otherwise let any page on the same site (a sibling subdomain)
     * read that client's chat and the account details the AI answers with.
     */
    public static function originMayIdentify(string $origin, string $allowedOrigins, string $whmcsHost = ''): bool
    {
        $originHost = strtolower((string) (parse_url($origin, PHP_URL_HOST) ?: ''));
        if ($originHost === '') {
            return true;
        }
        if ($whmcsHost === '') {
            $whmcsHost = (string) parse_url(self::getWhmcsSystemUrl(), PHP_URL_HOST);
        }
        foreach ([$whmcsHost, (string) ($_SERVER['HTTP_HOST'] ?? '')] as $own) {
            $own = strtolower((string) preg_replace('/:\d+$/', '', $own));
            if ($own !== '' && $originHost === $own) {
                return true;
            }
        }
        $named = implode(',', array_filter(array_map('trim', explode(',', $allowedOrigins)), function ($a) {
            return $a !== '' && $a !== '*';
        }));

        return $named !== '' && self::corsOrigin($origin, 'client_chat_init', true, $named) !== '';
    }

    /**
     * Active Sliding-Window Rate Limiter.
     *
     * @param string $rateKey Unique identifier (e.g. "msg_" . md5($ip . '_' . $token))
     * @param string $actionType Action category ('message', 'escalate', 'poll', 'init')
     * @param int $maxHits Max allowed operations in window
     * @param int $decaySeconds Window duration in seconds
     * @return array ['allowed' => bool, 'retry_after' => int, 'current_hits' => int]
     */
    public static function checkRateLimit(string $rateKey, string $actionType, int $maxHits, int $decaySeconds): array
    {
        try {
            SchemaManager::ensureRateLimitsTable();
            $now = time();

            // Periodic probabilistic cleanup of old expired records (1 in 50 requests)
            if (mt_rand(1, 50) === 1) {
                Capsule::table('tblsahdevcli_rate_limits')
                    ->where('reset_at', '<', $now - 3600)
                    ->delete();
            }

            $record = Capsule::table('tblsahdevcli_rate_limits')
                ->where('rate_key', $rateKey)
                ->where('action_type', $actionType)
                ->first();

            if (!$record || (int)$record->reset_at <= $now) {
                // Window expired or brand new key
                $resetAt = $now + $decaySeconds;
                Capsule::table('tblsahdevcli_rate_limits')->updateOrInsert(
                    ['rate_key' => $rateKey, 'action_type' => $actionType],
                    ['hits' => 1, 'reset_at' => $resetAt, 'updated_at' => Carbon::now()]
                );
                return ['allowed' => true, 'retry_after' => 0, 'current_hits' => 1];
            }

            // Record exists and window is currently active
            $currentHits = (int) $record->hits;
            $retryAfter = max(1, (int)$record->reset_at - $now);

            if ($currentHits >= $maxHits) {
                ModuleLogger::warning('client_chat_security', "Rate limit exceeded for [{$actionType}] (key: {$rateKey}, hits: {$currentHits}/{$maxHits}, retry_after: {$retryAfter}s)");
                return ['allowed' => false, 'retry_after' => $retryAfter, 'current_hits' => $currentHits];
            }

            Capsule::table('tblsahdevcli_rate_limits')
                ->where('rate_key', $rateKey)
                ->where('action_type', $actionType)
                ->increment('hits');

            return ['allowed' => true, 'retry_after' => 0, 'current_hits' => $currentHits + 1];
        } catch (\Throwable $e) {
            // Fail open on database errors so chat remains available
            return ['allowed' => true, 'retry_after' => 0, 'current_hits' => 1];
        }
    }

    /**
     * Determine if a chat session represents an active human agent conversation
     * (staff taken over, summoned by visitor, or admin assigned).
     *
     * In human agent conversations, rate limits and AI chat quotas do not apply.
     *
     * @param array|object|int|string $session Session array/object, session ID, or session UUID.
     * @return bool
     */
    public static function isHumanAgentSession($session): bool
    {
        if (is_int($session) || (is_string($session) && ctype_digit((string)$session))) {
            $session = Capsule::table('tblsahdevcli_chat_sessions')->where('id', (int)$session)->first();
        } elseif (is_string($session) && strlen($session) > 10) {
            $session = Capsule::table('tblsahdevcli_chat_sessions')->where('session_uuid', $session)->first();
        }

        if (!$session) {
            return false;
        }

        $status = is_array($session) ? ($session['status'] ?? '') : ($session->status ?? '');
        $summonStatus = is_array($session) ? ($session['summon_status'] ?? '') : ($session->summon_status ?? '');
        $assignedAdminId = is_array($session) ? (int)($session['assigned_admin_id'] ?? 0) : (int)($session->assigned_admin_id ?? 0);

        // A ticket conversion records the admin the ticket is filed under; that is not a person in the chat.
        return ($status === 'taken_over')
            || in_array($summonStatus, ['requested', 'claimed'], true)
            || ($assignedAdminId > 0 && $status !== 'escalated_ticket');
    }

    /**
     * AI Quota, Token Drain Defense & Rate Limiting Engine.
     * Enforces single-request char limits, cumulative session char limits,
     * authenticated client periodic quotas (daily/weekly/monthly), and guest visitor daily limits.
     *
     * In human agent conversations, rate limits and AI chat quotas do NOT apply.
     *
     * @param string $visitorToken Unique visitor cookie/token
     * @param int|null $clientId WHMCS client ID (or null/0 for guest)
     * @param int|null $sessionId Chat session database ID
     * @param string $incomingText User's incoming message text
     * @return array [
     *     'allowed'       => bool,
     *     'limit_reached' => bool,
     *     'reason'        => string|null,
     *     'message'       => string,
     *     'can_escalate'  => bool,
     *     'current_count' => int,
     *     'limit_count'   => int,
     *     'window'        => string,
     *     'chars_current' => int,
     *     'chars_limit'   => int,
     * ]
     */
    public static function checkChatQuota(string $visitorToken, ?int $clientId = null, ?int $sessionId = null, string $incomingText = ''): array
    {
        try {
            $clientId = ($clientId && (int)$clientId > 0) ? (int)$clientId : null;

            // 0. Human Agent Exemption: Rate limits & AI inquiry quotas do NOT apply to human agent conversations
            if ($sessionId && (int)$sessionId > 0) {
                if (self::isHumanAgentSession((int)$sessionId)) {
                    return [
                        'allowed'       => true,
                        'limit_reached' => false,
                        'reason'        => null,
                        'message'       => '',
                        'can_escalate'  => true,
                        'is_human'      => true,
                        'chars_limit'   => 0,
                    ];
                }
            }

            $incomingLen = mb_strlen($incomingText, 'UTF-8');

            // 1. Single-Message Character Limit
            $maxMsgChars = (int) self::getChatSetting('client_chat_max_msg_chars', 1000);
            if ($maxMsgChars > 0 && $incomingLen > $maxMsgChars) {
                return [
                    'allowed'       => false,
                    'limit_reached' => true,
                    'reason'        => 'max_msg_chars',
                    'message'       => "Your message of " . number_format($incomingLen) . " characters exceeds the maximum allowed limit of " . number_format($maxMsgChars) . " characters per request. Please shorten your message or submit a support ticket.",
                    'can_escalate'  => true,
                    'chars_current' => $incomingLen,
                    'chars_limit'   => $maxMsgChars,
                ];
            }

            // 2. Cumulative Session Character Limit
            $maxSessionChars = (int) self::getChatSetting('client_chat_max_session_chars', 30000);
            if ($maxSessionChars > 0 && $sessionId && (int)$sessionId > 0) {
                $sessionChars = (int) Capsule::table('tblsahdevcli_chat_messages')
                    ->where('session_id', $sessionId)
                    ->where('sender_type', 'user')
                    ->selectRaw('COALESCE(SUM(CHAR_LENGTH(message_text)), 0) as total')
                    ->value('total');

                if (($sessionChars + $incomingLen) > $maxSessionChars) {
                    $customMsg = trim((string) self::getChatSetting('client_chat_limit_message', ''));
                    $msg = !empty($customMsg)
                        ? $customMsg
                        : "This conversation has reached the cumulative discussion limit (" . number_format($maxSessionChars) . " total characters). To continue receiving detailed technical support, please convert this discussion to a support ticket so our engineers can assist you directly.";
                    return [
                        'allowed'       => false,
                        'limit_reached' => true,
                        'reason'        => 'max_session_chars',
                        'message'       => $msg,
                        'can_escalate'  => true,
                        'chars_current' => $sessionChars + $incomingLen,
                        'chars_limit'   => $maxSessionChars,
                    ];
                }
            }

            // 3. Authenticated Client Message Count Limit (Daily, Weekly, Monthly)
            if ($clientId && $clientId > 0) {
                $authLimitCount = (int) self::getChatSetting('client_chat_auth_limit_count', 100);
                if ($authLimitCount > 0) {
                    $window = strtolower(trim((string) self::getChatSetting('client_chat_auth_limit_window', 'daily')));
                    if ($window === 'monthly') {
                        $windowStart = Carbon::now()->subDays(30);
                        $windowName = 'this month (30 days)';
                    } elseif ($window === 'weekly') {
                        $windowStart = Carbon::now()->subDays(7);
                        $windowName = 'this week (7 days)';
                    } else {
                        $window = 'daily';
                        $windowStart = Carbon::now()->startOfDay();
                        $windowName = 'today';
                    }

                    $clientMsgCount = (int) Capsule::table('tblsahdevcli_chat_messages')
                        ->join('tblsahdevcli_chat_sessions', 'tblsahdevcli_chat_messages.session_id', '=', 'tblsahdevcli_chat_sessions.id')
                        ->where('tblsahdevcli_chat_sessions.client_id', $clientId)
                        ->where('tblsahdevcli_chat_messages.sender_type', 'user')
                        ->where('tblsahdevcli_chat_messages.created_at', '>=', $windowStart)
                        ->count();

                    if ($clientMsgCount >= $authLimitCount) {
                        $customMsg = trim((string) self::getChatSetting('client_chat_limit_message', ''));
                        $msg = !empty($customMsg)
                            ? $customMsg
                            : "You have reached your live chat inquiry limit ({$clientMsgCount}/{$authLimitCount} messages) for {$windowName}. To ensure your requests receive priority technical attention, please convert this discussion to a support ticket.";
                        return [
                            'allowed'       => false,
                            'limit_reached' => true,
                            'reason'        => 'auth_limit',
                            'message'       => $msg,
                            'can_escalate'  => true,
                            'current_count' => $clientMsgCount,
                            'limit_count'   => $authLimitCount,
                            'window'        => $window,
                        ];
                    }
                }
            }

            // 4. Guest Visitor Message Count Limit (24-Hour Cookie/Token Window)
            if (empty($clientId) || $clientId <= 0) {
                $guestLimitCount = (int) self::getChatSetting('client_chat_guest_limit_count', 30);
                if ($guestLimitCount > 0) {
                    $guestMsgCount = (int) Capsule::table('tblsahdevcli_chat_messages')
                        ->join('tblsahdevcli_chat_sessions', 'tblsahdevcli_chat_messages.session_id', '=', 'tblsahdevcli_chat_sessions.id')
                        ->where('tblsahdevcli_chat_sessions.visitor_token', $visitorToken)
                        ->where('tblsahdevcli_chat_messages.sender_type', 'user')
                        ->where('tblsahdevcli_chat_messages.created_at', '>=', Carbon::now()->subHours(24))
                        ->count();

                    if ($guestMsgCount >= $guestLimitCount) {
                        $customGuestMsg = trim((string) self::getChatSetting('client_chat_guest_limit_message', ''));
                        $msg = !empty($customGuestMsg)
                            ? $customGuestMsg
                            : "You have reached the free inquiry limit ({$guestMsgCount}/{$guestLimitCount} messages) for guest visitors. To continue receiving assistance or access account services, please log in to your account or convert this discussion into a support ticket.";
                        return [
                            'allowed'       => false,
                            'limit_reached' => true,
                            'reason'        => 'guest_limit',
                            'message'       => $msg,
                            'can_escalate'  => true,
                            'current_count' => $guestMsgCount,
                            'limit_count'   => $guestLimitCount,
                            'window'        => '24h',
                        ];
                    }
                }
            }

            return [
                'allowed'       => true,
                'limit_reached' => false,
                'reason'        => null,
                'message'       => '',
                'can_escalate'  => true,
                'chars_limit'   => $maxMsgChars,
            ];
        } catch (\Throwable $e) {
            ModuleLogger::error('client_chat', "Quota check error: " . $e->getMessage());
            return [
                'allowed'       => true,
                'limit_reached' => false,
                'reason'        => null,
                'message'       => '',
                'can_escalate'  => true,
            ];
        }
    }

    /**
     * Check if a client or guest visitor is currently quota-restricted.
     */
    public static function checkClientChatLimits(string $visitorToken, ?int $clientId = null, ?int $sessionId = null): array
    {
        return self::checkChatQuota($visitorToken, $clientId, $sessionId, '');
    }

    /**
     * Active Input Sanitization & Payload Bounding.
     */
    public static function sanitizeClientInput(string $input, int $maxLength = 2000): string
    {
        // 0. Decode any HTML entities (e.g. WHMCS global $_POST filter converting ' to &#039;)
        $input = html_entity_decode($input, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        // 1. Strip null bytes and non-printable control characters except standard whitespace
        $clean = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $input);
        // 2. Normalize whitespace
        $clean = trim((string)$clean);
        // 3. Enforce maximum input length
        if (mb_strlen($clean, 'UTF-8') > $maxLength) {
            $clean = mb_substr($clean, 0, $maxLength, 'UTF-8');
        }
        return $clean;
    }

    /**
     * Active Anti-Prompt-Injection & Jailbreak Detector.
     */
    public static function detectPromptInjection(string $text): bool
    {
        $patterns = [
            '/\b(ignore\s+(all\s+)?(previous|prior|above)\s+(instructions|prompts|rules))\b/i',
            '/\b(disregard\s+(all\s+)?(previous|prior|above)\s+(instructions|prompts))\b/i',
            '/\b(you\s+are\s+now\s+(in\s+)?(developer\s+mode|unrestricted|DAN|jailbreak))\b/i',
            '/\b(system\s+prompt\s+override)\b/i',
            '/\b(reveal|print|output|dump|show)\s+(me\s+)?(your\s+)?(entire\s+|full\s+)?(system\s+prompt|initial\s+prompt|developer\s+instructions)\b/i',
            '/\b(act\s+as\s+a\s+hacker|bypass\s+(all\s+)?safety\s+filters)\b/i',
        ];

        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $text)) {
                return true;
            }
        }
        return false;
    }

    public static function getChatSetting(string $key, $default = null)
    {
        try {
            $val = Capsule::table('tblsahdevcli_settings')->value($key);
            return $val !== null ? $val : $default;
        } catch (\Throwable $e) {
            return $default;
        }
    }

    /**
     * Classify visitor query intent for selective, token-efficient grounding.
     * Implements industry-standard dynamic context routing (Intercom Fin / Zendesk AI pattern).
     */
    public static function classifyQueryIntent(string $query): array
    {
        $text = mb_strtolower(trim($query));
        $len = mb_strlen($text);

        // 1. Conversational / small talk / pleasantry check
        // e.g. "hi", "hello", "hey", "thanks", "thank you", "got it", "ok", "okay", "bye", "cool", "perfect"
        $isConversational = false;
        if ($len <= 45) {
            $cleanText = trim(preg_replace('/[^a-z0-9\s]/', '', $text));
            $conversationalPhrases = [
                'hi', 'hello', 'hey', 'greetings', 'good morning', 'good afternoon', 'good evening',
                'thanks', 'thank you', 'thx', 'got it', 'understood', 'ok', 'okay', 'great', 'awesome',
                'perfect', 'cool', 'sure', 'alright', 'bye', 'goodbye', 'see you', 'who are you',
                'what can you do', 'help', 'test', 'got it thanks', 'thanks a lot', 'thank you so much'
            ];
            if (in_array($cleanText, $conversationalPhrases, true)) {
                $isConversational = true;
            } else {
                $cleanWords = array_filter(explode(' ', $cleanText));
                $allConv = true;
                $convTokens = ['hi', 'hello', 'hey', 'there', 'thanks', 'thank', 'you', 'got', 'it', 'ok', 'okay', 'great', 'cool', 'bye', 'yep', 'nope', 'good', 'morning', 'afternoon', 'evening', 'team', 'mate', 'sir', 'madam', 'sahdev', 'everyone'];
                foreach ($cleanWords as $cw) {
                    if (!in_array($cw, $convTokens, true)) {
                        $allConv = false;
                        break;
                    }
                }
                if ($allConv && !empty($cleanWords)) {
                    $isConversational = true;
                }
            }
        }

        // 2. Presales / Product Catalog Intent
        $isPresales = (bool) preg_match('/\b(plan|plans|pricing|price|prices|cost|how much|buy|order|purchase|package|packages|recommend|comparison|compare|specs|ram|cpu|storage|ssd|nvme|vps|dedicated|reseller|shared|wordpress hosting|cpanel hosting)\b/i', $text);

        // 3. Technical Support / How-To Intent
        $isTechnical = (bool) preg_match('/\b(how (to|do|can)|configure|setup|settings|error|failed|down|broken|not working|cannot|cant|issue|problem|webmail|outlook|thunderbird|mobile|iphone|android|imap|pop3|smtp|port|dns|nameserver|nameservers|mx|txt|ssl|cert|backup|restore|database|sql|php|version|cron|ftp|wordpress|install|migration|transfer website)\b/i', $text);

        // 4. Billing / Invoice Intent
        $isBilling = (bool) preg_match('/\b(invoice|invoices|bill|billing|pay|payment|paid|unpaid|due|receipt|refund|money back|store credit|credit card|paypal|razorpay|bank)\b/i', $text);

        // 5. Domain Intent
        $isDomain = (bool) preg_match('/\b(domain|domains|tld|tlds|whois|register domain|buy domain|renew domain|transfer domain|\.com|\.net|\.org|\.in|\.co)\b/i', $text);

        return [
            'is_conversational' => $isConversational,
            'is_presales'       => $isPresales,
            'is_technical'      => $isTechnical,
            'is_billing'        => $isBilling,
            'is_domain'         => $isDomain,
        ];
    }

    private static function searchKnowledgeBase(string $query): string
    {
        $kbEnabled = (bool) self::getChatSetting('client_chat_ds_kb', 1);
        if (!$kbEnabled) {
            return "";
        }

        $out = "";
        try {
            // Search WHMCS Knowledgebase (master articles where parentid = 0 or null)
            $words = array_filter(explode(' ', preg_replace('/[^a-zA-Z0-9\s]/', '', $query)));
            $stopWords = ['the', 'and', 'with', 'that', 'this', 'have', 'from', 'your', 'help', 'what', 'when', 'where', 'which', 'plans', 'plan', 'list', 'show', 'need'];
            $significantWords = array_values(array_filter($words, function($w) use ($stopWords) {
                return strlen($w) >= 4 && !in_array(strtolower($w), $stopWords, true);
            }));

            if (!empty($significantWords)) {
                $q = Capsule::table('tblknowledgebase')->where(function ($sub) {
                    $sub->where('parentid', 0)->orWhereNull('parentid');
                });
                // Prioritize matching title first
                $q->where(function ($sub) use ($significantWords) {
                    foreach ($significantWords as $w) {
                        $sub->orWhere('title', 'LIKE', "%{$w}%");
                    }
                });
                $articles = $q->limit(2)->get(['title', 'article']);

                if ($articles->isEmpty() && count($significantWords) >= 2) {
                    // Fallback to body search only if multi-word specific query
                    $q2 = Capsule::table('tblknowledgebase')->where(function ($sub) {
                        $sub->where('parentid', 0)->orWhereNull('parentid');
                    });
                    $q2->where(function ($sub) use ($significantWords) {
                        foreach ($significantWords as $w) {
                            $sub->where('article', 'LIKE', "%{$w}%");
                        }
                    });
                    $articles = $q2->limit(1)->get(['title', 'article']);
                }

                foreach ($articles as $a) {
                    $clean = html_entity_decode(strip_tags((string)$a->article), ENT_QUOTES, 'UTF-8');
                    $clean = trim(preg_replace('/\s+/', ' ', $clean));
                    $snippet = mb_substr($clean, 0, 250);
                    $out .= "Article: {$a->title}\n" . $snippet . (mb_strlen($clean) > 250 ? "..." : "") . "\n\n";
                }
            }
        } catch (\Throwable $e) {}

        return trim($out);
    }

    /**
     * Search and retrieve client-accessible WHMCS Knowledgebase articles for the live chat widget.
     */
    public static function getClientKnowledgeBaseArticles(string $query = '', int $limit = 10): array
    {
        try {
            if (!Capsule::schema()->hasTable('tblknowledgebase')) {
                return ['success' => true, 'articles' => [], 'categories' => []];
            }

            $articlesQuery = Capsule::table('tblknowledgebase')->where(function ($sub) {
                $sub->where('parentid', 0)->orWhereNull('parentid');
            });
            $query = trim($query);

            if (!empty($query)) {
                $terms = array_filter(explode(' ', preg_replace('/[^\p{L}\p{N}\s]/u', '', $query)));
                if (!empty($terms)) {
                    $articlesQuery->where(function ($sub) use ($terms) {
                        foreach ($terms as $t) {
                            if (mb_strlen($t) >= 2) {
                                $sub->orWhere('title', 'LIKE', "%{$t}%")
                                    ->orWhere('article', 'LIKE', "%{$t}%");
                            }
                        }
                    });
                }
            }

            // Order by views if available, else by id desc
            try {
                $articlesQuery->orderBy('views', 'desc');
            } catch (\Throwable $e) {
                $articlesQuery->orderBy('id', 'desc');
            }

            $rawArticles = $articlesQuery->limit($limit)->get();
            $articles = [];
            $systemUrl = self::getWhmcsSystemUrl();

            foreach ($rawArticles as $art) {
                $cleanText = strip_tags((string) $art->article);
                $cleanText = html_entity_decode($cleanText, ENT_QUOTES, 'UTF-8');
                $snippet = mb_substr(preg_replace('/\s+/', ' ', $cleanText), 0, 150);
                if (mb_strlen($cleanText) > 150) {
                    $snippet .= '...';
                }

                $artId = (int) $art->id;
                $relUrl = "knowledgebase.php?action=displayarticle&id={$artId}";
                $fullUrl = !empty($systemUrl) ? "{$systemUrl}/{$relUrl}" : $relUrl;

                $articles[] = [
                    'id'       => $artId,
                    'title'    => (string) $art->title,
                    'snippet'  => $snippet,
                    'views'    => (int) ($art->views ?? 0),
                    'useful'   => (int) ($art->useful ?? 0),
                    'rel_url'  => $relUrl,
                    'full_url' => $fullUrl,
                ];
            }

            // Also load top categories if available
            $categories = [];
            if (Capsule::schema()->hasTable('tblknowledgebasecats')) {
                try {
                    $rawCats = Capsule::table('tblknowledgebasecats')
                        ->where(function ($sub) {
                            $sub->where('parentid', 0)->orWhereNull('parentid');
                        })
                        ->where(function ($q) {
                            $q->where('hidden', 0)->orWhere('hidden', 'no')->orWhereNull('hidden')->orWhere('hidden', '');
                        })
                        ->limit(6)
                        ->get();

                    foreach ($rawCats as $cat) {
                        $catId = (int) $cat->id;
                        $categories[] = [
                            'id'      => $catId,
                            'name'    => (string) $cat->name,
                            'rel_url' => "knowledgebase.php?action=displaycat&catid={$catId}",
                        ];
                    }
                } catch (\Throwable $e) {}
            }

            return [
                'success'    => true,
                'articles'   => $articles,
                'categories' => $categories,
            ];
        } catch (\Throwable $e) {
            ModuleLogger::error('client_chat', "KB search error: " . $e->getMessage());
            return ['success' => false, 'error' => 'Unable to search knowledge base.', 'articles' => [], 'categories' => []];
        }
    }

    private static function getClientScopeSummary(?int $clientId): string
    {
        try {
            require_once __DIR__ . '/ClientChatScopeService.php';
            if (class_exists('SahdevCloud\Lib\ClientChatScopeService')) {
                return ClientChatScopeService::buildClientScope($clientId);
            }
        } catch (\Throwable $e) {
            ModuleLogger::error('client_chat', "Client scope error: " . $e->getMessage());
        }

        if (!$clientId || $clientId <= 0) {
            return "VISITOR AUTHENTICATION: Unauthenticated Guest (Not logged in).\n"
                . "ACCOUNT ACCESS: None. No WHMCS client account is associated with this visitor.\n"
                . "GUARDRAIL RULE: Do NOT disclose or guess any customer account details, services, or invoices. Instruct the visitor to log into the client portal to discuss specific account matters.";
        }

        return "Client account information could not be retrieved.";
    }

    /**
     * Get list of historical chat sessions for widget history drawer.
     */
    public static function getClientSessionList(string $visitorToken, ?int $clientId = null): array
    {
        try {
            $q = Capsule::table('tblsahdevcli_chat_sessions')
                ->where('session_type', 'client_livechat');

            if ($clientId && $clientId > 0) {
                // Authenticated clients strictly and exclusively see chats belonging to their client ID
                $q->where('client_id', (int) $clientId);
            } else {
                // Guests strictly cannot see or enumerate any authenticated customer sessions
                if (empty($visitorToken)) {
                    return [];
                }
                $q->where('visitor_token', $visitorToken)
                  ->where(function ($sub) {
                      $sub->where('client_id', 0)->orWhereNull('client_id');
                  });
            }

            $sessions = $q->orderBy('last_message_at', 'desc')
                ->limit(20)
                ->get();

            $list = [];
            foreach ($sessions as $s) {
                $msgCount = Capsule::table('tblsahdevcli_chat_messages')->where('session_id', $s->id)->count();
                $lastMsg = Capsule::table('tblsahdevcli_chat_messages')
                    ->where('session_id', $s->id)
                    ->orderBy('id', 'desc')
                    ->value('message_text');

                $snippet = !empty($lastMsg) ? mb_substr(strip_tags($lastMsg), 0, 80) . '...' : 'Conversation started';
                $list[] = [
                    'session_uuid'  => $s->session_uuid,
                    'title'         => $s->title ?: ('Chat ' . Carbon::parse($s->created_at)->format('M j, Y g:ia')),
                    'status'        => $s->status,
                    'created_at'    => Carbon::parse($s->created_at)->diffForHumans(),
                    'last_message'  => $snippet,
                    'message_count' => $msgCount,
                ];
            }

            return $list;
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * Start a fresh chat session for visitor or client.
     */
    public static function startNewClientSession(string $visitorToken, ?int $clientId = null, array $metadata = []): array
    {
        SchemaManager::ensureChatSessionsTable();
        SchemaManager::ensureChatMessagesTable();

        $uuid = 'client_' . bin2hex(random_bytes(16));
        $id = Capsule::table('tblsahdevcli_chat_sessions')->insertGetId([
            'session_uuid'    => $uuid,
            'session_type'    => 'client_livechat',
            'admin_id'        => 0,
            'client_id'       => $clientId ?: 0,
            'visitor_token'   => $visitorToken,
            'status'          => 'active',
            'title'           => 'Chat ' . Carbon::now()->format('M j, g:i a'),
            'metadata_json'   => ($stamped = ConversationMemory::stampUser($metadata, (int) $clientId)) ? json_encode($stamped) : null,
            'last_message_at' => Carbon::now(),
            'created_at'      => Carbon::now(),
            'updated_at'      => Carbon::now(),
        ]);

        return [
            'id'           => $id,
            'session_uuid' => $uuid,
            'status'       => 'active',
        ];
    }

    /**
     * Load historical session messages with strict hierarchical authorization check.
     */
    public static function loadSessionMessages(string $sessionUuid, string $visitorToken, ?int $clientId = null): array
    {
        $session = Capsule::table('tblsahdevcli_chat_sessions')->where('session_uuid', $sessionUuid)->first();
        if (!$session) {
            return ['success' => false, 'error' => 'Session not found'];
        }

        $sessionClientId = (int) ($session->client_id ?? 0);
        $authorized = false;

        if ($clientId && $clientId > 0) {
            // Authenticated caller: Strictly authorized ONLY if session belongs to this client ID
            if ($sessionClientId === (int) $clientId) {
                $authorized = true;
            }
        } else {
            // Guest caller: Strictly authorized ONLY if session is a guest session (client_id == 0) and visitor token matches
            if ($sessionClientId === 0 && !empty($visitorToken) && $session->visitor_token === $visitorToken) {
                $authorized = true;
            }
        }

        if (!$authorized) {
            ModuleLogger::warning('client_chat_security', "Unauthorized loadSessionMessages access blocked for session {$sessionUuid} (client: " . ($clientId ?: 'guest') . ")");
            return ['success' => false, 'error' => 'Unauthorized session access'];
        }

        $messages = self::getSessionMessages((int)$session->id, 100);
        $quotaStatus = self::checkClientChatLimits($visitorToken, $clientId, (int)$session->id);
        // 6.10.10: the name and photo the visitor sees for the agent (an alias when one was used), never the real name
        $shown = $session->status === 'taken_over' ? ChatAgentProfile::shown((array) $session) : ['name' => null, 'photo' => ''];
        return [
            'success'      => true,
            'session_uuid' => $session->session_uuid,
            'status'       => $session->status,
            'title'        => $session->title,
            'messages'     => $messages,
            'limit_status' => $quotaStatus,
            'assigned_admin_name'  => $shown['name'],
            'assigned_admin_photo' => $shown['photo'],
        ];
    }

    /**
     * Poll for newly arrived messages in an active session with strict authorization check.
     */
    public static function pollSessionMessages(string $sessionUuid, string $visitorToken, ?int $clientId = null, int $afterId = 0): array
    {
        $session = Capsule::table('tblsahdevcli_chat_sessions')->where('session_uuid', $sessionUuid)->first();
        if (!$session) {
            return ['success' => false, 'messages' => [], 'error' => 'Session not found'];
        }

        $sessionClientId = (int) ($session->client_id ?? 0);
        $authorized = false;

        if ($clientId && $clientId > 0) {
            // Authenticated caller: Strictly authorized ONLY if session belongs to this client ID
            if ($sessionClientId === (int) $clientId) {
                $authorized = true;
            }
        } else {
            // Guest caller: Strictly authorized ONLY if session is a guest session (client_id == 0) and visitor token matches
            if ($sessionClientId === 0 && !empty($visitorToken) && $session->visitor_token === $visitorToken) {
                $authorized = true;
            }
        }

        if (!$authorized) {
            return ['success' => false, 'messages' => [], 'error' => 'Unauthorized'];
        }

        $query = Capsule::table('tblsahdevcli_chat_messages')
            ->where('session_id', $session->id);

        if ($afterId > 0) {
            // Staff edits and deletions of earlier messages reach an open chat window too: the widget
            // updates a message it already shows in place. 90 s covers several polls.
            $changedSince = Carbon::now()->subSeconds(90);
            $query->where(function ($w) use ($afterId, $changedSince) {
                $w->where('id', '>', $afterId)->orWhere(function ($c) use ($changedSince) {
                    $c->where(function ($e) {
                        $e->where('is_edited', 1)->orWhere('is_deleted', 1);
                    })->where('updated_at', '>=', $changedSince);
                });
            });
        }

        $messages = $query->orderBy('id', 'asc')->get();

        // The name and photo the visitor sees (an alias hides the real name, 6.10.10).
        $shown = ChatAgentProfile::shown($session);
        $assignedAdminName = $shown['name'];

        $clientDisplayName = null;
        if (!empty($session->client_id)) {
            try {
                $cl = Capsule::table('tblclients')->where('id', $session->client_id)->first(['firstname', 'lastname']);
                if ($cl) {
                    $clientDisplayName = trim(($cl->firstname ?? '') . ' ' . ($cl->lastname ?? ''));
                }
            } catch (\Throwable $e) {}
        }
        if (empty($clientDisplayName) && !empty($session->metadata_json)) {
            $meta = is_string($session->metadata_json) ? json_decode($session->metadata_json, true) : $session->metadata_json;
            if (!empty($meta['name']) && trim($meta['name']) !== '') {
                $clientDisplayName = trim($meta['name']);
            }
        }

        $botTitle = self::assistantName(); // the AI's own name, as in the widget

        $formatted = [];
        foreach ($messages as $m) {
            if (!empty($m->is_deleted) && !empty($m->is_silent)) {
                // Silently deleted message - omit from client poll
                continue;
            }

            $senderName = $m->sender_name;
            if ($m->sender_type === 'user' || $m->sender_type === 'client') {
                if (empty($senderName) || in_array(strtolower($senderName), ['visitor', 'client', 'you'])) {
                    $senderName = !empty($clientDisplayName) ? $clientDisplayName : 'You';
                }
            } elseif (empty($senderName)) {
                if ($m->sender_type === 'staff' || $m->sender_type === 'admin') {
                    $senderName = $assignedAdminName ?: 'Support Agent';
                } elseif ($m->sender_type === 'assistant' || $m->sender_type === 'bot' || $m->sender_type === 'ai') {
                    $senderName = $botTitle;
                } else {
                    $senderName = 'System';
                }
            }

            $msgText = !empty($m->is_deleted)
                ? '[Message deleted by support staff]'
                : html_entity_decode((string)$m->message_text, ENT_QUOTES | ENT_HTML5, 'UTF-8');

            $formatted[] = [
                'id'           => (int) $m->id,
                'sender_type'  => $m->sender_type,
                'sender_name'  => $senderName,
                'sender_photo' => ChatAgentProfile::httpsUrl($m->sender_photo ?? ''),
                'message_text' => $msgText,
                'images'       => ChatImages::ids($m),
                'action_card'  => !empty($m->action_card_json) ? json_decode($m->action_card_json, true) : null,
                'rating'       => isset($m->rating) ? (int) $m->rating : null,
                'is_edited'    => !empty($m->is_edited),
                'is_deleted'   => !empty($m->is_deleted),
                'edited_at'    => !empty($m->edited_at) ? Carbon::parse($m->edited_at)->diffForHumans() : null,
                'created_at'   => Carbon::parse($m->created_at)->diffForHumans(),
            ];
        }

        $quotaStatus = self::checkClientChatLimits($visitorToken, $clientId, (int)$session->id);

        // Multi-agent active staff list
        $activeAgents = [];
        $activeAdminIds = !empty($session->active_admin_ids) ? json_decode($session->active_admin_ids, true) : [];
        if (!is_array($activeAdminIds)) $activeAdminIds = [];
        if (!empty($session->assigned_admin_id) && !in_array((int)$session->assigned_admin_id, $activeAdminIds)) {
            $activeAdminIds[] = (int)$session->assigned_admin_id;
        }
        if (!empty($activeAdminIds)) {
            // Visitor-facing: each agent's shown name, never the real one behind an alias.
            $activeAgents = ChatAgentProfile::activeAgents($session, $activeAdminIds);
        }

        return [
            'success'             => true,
            'session_uuid'        => $session->session_uuid,
            'status'              => $session->status,
            'assigned_admin_id'   => (int)($session->assigned_admin_id ?? 0),
            'assigned_admin_name' => $assignedAdminName,
            'assigned_admin_photo' => $shown['photo'],
            'active_agents'       => $activeAgents,
            'chat_title'          => $botTitle,
            'summon_status'       => $session->summon_status ?? 'none',
            'limit_status'        => $quotaStatus,
            'messages'            => $formatted,
        ];
    }

    /**
     * Active Sensitive Data & PII Redaction Engine (OWASP LLM06).
     * Automatically redacts credit cards (with Luhn validation), CVVs, passwords, and private keys.
     */
    public static function maskSensitivePiiData(string $text): string
    {
        if (empty($text)) {
            return '';
        }

        // 1. Private Keys & Certificates
        $text = preg_replace('/-----BEGIN\s+[A-Z\s]+PRIVATE\s+KEY-----[\s\S]*?-----END\s+[A-Z\s]+PRIVATE\s+KEY-----/i', '[REDACTED PRIVATE KEY]', $text);

        // 2. High-Entropy API Keys, Bearer Tokens & Secrets
        $text = preg_replace('/\b(?:bearer\s+[a-zA-Z0-9_\-\.]{15,})\b/i', '[REDACTED BEARER TOKEN]', $text);
        $text = preg_replace('/(\b(?:api_key|apikey|secret_key|auth_token|access_token|password|passwd)\s*[:=]\s*)([^\s,;]+)/i', '$1[REDACTED SECRET]', $text);
        $text = preg_replace('/\b(?:(?:sk|pk)_(?:live|test)_[0-9a-zA-Z]{20,}|sk-[a-zA-Z0-9_\-]{20,}|ghp_[a-zA-Z0-9]{25,}|github_pat_[a-zA-Z0-9_]{25,})\b/i', '[REDACTED API KEY]', $text);

        // 3. CVV / CVC Patterns (e.g., "cvv: 123", "cvc is 1234")
        $text = preg_replace('/\b(?:cvv2?|cvc2?|security\s+code|card\s+code)[:=\s]+(\d{3,4})\b/i', 'cvv: [REDACTED CVV]', $text);

        // 4. Credit Card Numbers (Visa, Mastercard, Amex, Discover, Diners, JCB) with Luhn Algorithm Check
        $text = preg_replace_callback('/\b(?:\d[ -]*?){13,19}\b/', function ($matches) {
            $raw = $matches[0];
            $digits = preg_replace('/\D/', '', $raw);
            $len = strlen($digits);

            // Must be between 13 and 19 digits
            if ($len < 13 || $len > 19) {
                return $raw;
            }

            // Must start with known IIN/BIN ranges (Visa 4, MC 51-55 or 22-27, Amex 34/37, Discover 6011/65, etc.)
            $first1 = substr($digits, 0, 1);
            $first2 = (int) substr($digits, 0, 2);
            $isKnownBin = ($first1 === '4') || // Visa
                          ($first2 >= 51 && $first2 <= 55) || ($first2 >= 22 && $first2 <= 27) || // MC
                          ($first2 === 34 || $first2 === 37) || // Amex
                          ($first2 === 65 || substr($digits, 0, 4) === '6011') || // Discover
                          ($first2 === 36 || $first2 === 38); // Diners

            if (!$isKnownBin) {
                return $raw;
            }

            // Luhn Algorithm validation
            $sum = 0;
            $alt = false;
            for ($i = $len - 1; $i >= 0; $i--) {
                $n = (int) $digits[$i];
                if ($alt) {
                    $n *= 2;
                    if ($n > 9) {
                        $n -= 9;
                    }
                }
                $sum += $n;
                $alt = !$alt;
            }

            if ($sum % 10 === 0) {
                return '[REDACTED CREDIT CARD]';
            }

            return $raw;
        }, $text);

        return $text;
    }

    /**
     * Get dynamic conversation starter chips / prompts for the chat widget.
     */
    public static function getStarterPrompts(?int $clientId = null): array
    {
        try {
            // Check if admin has configured custom starter chips in settings
            $customChips = trim((string) self::getChatSetting('client_chat_starter_chips', ''));
            if (!empty($customChips)) {
                if (in_array(strtolower($customChips), ['none', 'disabled', 'off', '0', 'false', 'hide'], true)) {
                    return [];
                }
                $lines = array_filter(array_map('trim', explode("\n", str_replace("\r", "", $customChips))));
                if (!empty($lines)) {
                    return array_values($lines);
                }
            }

            $prompts = [];

            // Context-Aware Prompts for Logged-In Clients
            if ($clientId && (int)$clientId > 0) {
                // Check for unpaid invoices
                $unpaid = Capsule::table('tblinvoices')
                    ->where('userid', (int)$clientId)
                    ->where('status', 'Unpaid')
                    ->orderBy('id', 'desc')
                    ->first();
                if ($unpaid) {
                    $num = !empty($unpaid->invoicenum) ? $unpaid->invoicenum : $unpaid->id;
                    $prompts[] = "💳 How can I view and pay Invoice #{$num}?";
                }

                // Check for active services
                $service = Capsule::table('tblhosting')
                    ->join('tblproducts', 'tblhosting.packageid', '=', 'tblproducts.id')
                    ->where('tblhosting.userid', (int)$clientId)
                    ->where('tblhosting.domainstatus', 'Active')
                    ->orderBy('tblhosting.id', 'desc')
                    ->select('tblhosting.id', 'tblhosting.domain', 'tblproducts.name')
                    ->first();
                if ($service) {
                    $target = !empty($service->domain) ? $service->domain : $service->name;
                    $prompts[] = "🌐 How do I manage DNS and cPanel for {$target}?";
                }

                // Check for open tickets
                $ticket = Capsule::table('tbltickets')
                    ->where('userid', (int)$clientId)
                    ->whereNotIn('status', ['Closed'])
                    ->orderBy('id', 'desc')
                    ->first();
                if ($ticket) {
                    $prompts[] = "🎫 What is the current status of Ticket #{$ticket->tid}?";
                }

                // Standard account FAQs
                $prompts[] = "⚡ Are there any active server outages or scheduled maintenance?";
                $prompts[] = "📧 How do I configure my email in Outlook or mobile?";
                $prompts[] = "🔒 How do I update or reset my account password?";
            } else {
                // Guest / Visitor Starters
                $prompts[] = "⚡ Are there any current server outages or status alerts?";
                $prompts[] = "🚀 Which web hosting package is right for my website?";
                $prompts[] = "🌐 How do I register or transfer a domain name?";
                $prompts[] = "🎫 How do I open a sales or technical support ticket?";
            }

            return array_slice($prompts, 0, 5);
        } catch (\Throwable $e) {
            return [
                "⚡ Check Server Status & Outages",
                "📧 Email & Webmail Setup Guide",
                "🌐 Domain & DNS Management",
                "🎫 Open Support Ticket"
            ];
        }
    }

    /**
     * Record customer CSAT helpfulness rating (👍 / 👎) for an assistant message.
     */
    public static function rateChatMessage(int $messageId, int $rating, ?string $feedback, string $visitorToken, ?int $clientId = null): array
    {
        try {
            if (!in_array($rating, [1, -1, 0], true)) {
                return ['success' => false, 'error' => 'Invalid rating value. Must be 1, -1, or 0.'];
            }

            $msg = Capsule::table('tblsahdevcli_chat_messages')->where('id', $messageId)->first();
            if (!$msg) {
                return ['success' => false, 'error' => 'Message not found.'];
            }

            if ($msg->sender_type === 'user') {
                return ['success' => false, 'error' => 'Cannot rate user messages.'];
            }

            // Verify session ownership strictly
            $session = Capsule::table('tblsahdevcli_chat_sessions')->where('id', $msg->session_id)->first();
            if (!$session) {
                return ['success' => false, 'error' => 'Session not found.'];
            }

            $sessionClientId = (int) ($session->client_id ?? 0);
            if ($clientId && $clientId > 0) {
                if ($sessionClientId !== (int) $clientId) {
                    ModuleLogger::warning('client_chat_security', "Unauthorized rateChatMessage blocked: client {$clientId} attempted to rate message in session {$session->session_uuid}");
                    return ['success' => false, 'error' => 'Unauthorized session access.'];
                }
            } else {
                if ($sessionClientId !== 0 || empty($visitorToken) || $session->visitor_token !== $visitorToken) {
                    ModuleLogger::warning('client_chat_security', "Unauthorized rateChatMessage blocked: visitor attempted to rate message in session {$session->session_uuid}");
                    return ['success' => false, 'error' => 'Unauthorized session access.'];
                }
            }

            $cleanRating = ($rating === 0) ? null : $rating;
            $cleanFeedback = !empty($feedback) ? mb_substr(trim($feedback), 0, 500) : null;

            Capsule::table('tblsahdevcli_chat_messages')->where('id', $messageId)->update([
                'rating'          => $cleanRating,
                'rating_feedback' => $cleanFeedback,
            ]);

            ModuleLogger::info('client_chat', "Message {$messageId} rated {$rating} in session {$session->session_uuid}");

            return [
                'success'    => true,
                'message_id' => $messageId,
                'rating'     => $cleanRating,
            ];
        } catch (\Throwable $e) {
            ModuleLogger::error('client_chat', "Failed to rate message {$messageId}: " . $e->getMessage());
            return ['success' => false, 'error' => 'Could not save rating.'];
        }
    }

    /**
     * Compute aggregate CSAT helpfulness rating statistics for Client Live Chat.
     */
    public static function getChatCsatStats(): array
    {
        try {
            $totalRatings = (int) Capsule::table('tblsahdevcli_chat_messages')
                ->whereNotNull('rating')
                ->count();

            $positiveCount = (int) Capsule::table('tblsahdevcli_chat_messages')
                ->where('rating', 1)
                ->count();

            $negativeCount = (int) Capsule::table('tblsahdevcli_chat_messages')
                ->where('rating', -1)
                ->count();

            $csatPercent = $totalRatings > 0 ? round(($positiveCount / $totalRatings) * 100, 1) : null;

            return [
                'total_ratings'    => $totalRatings,
                'positive_ratings' => $positiveCount,
                'negative_ratings' => $negativeCount,
                'csat_percent'     => $csatPercent,
            ];
        } catch (\Throwable $e) {
            return [
                'total_ratings'    => 0,
                'positive_ratings' => 0,
                'negative_ratings' => 0,
                'csat_percent'     => null,
            ];
        }
    }

    /**
    /**
     * Legacy typing preview stub - typing sneak-peek disabled per system configuration.
     */
    public static function updateTypingPreview(string $sessionUuid, string $text, string $visitorToken, ?int $clientId = null): bool
    {
        return true;
    }

    /**
     * Detect if user text expresses a desire to speak with a human support agent.
     */
    public static function detectHumanSummonIntent(string $text): bool
    {
        $pattern = '/\b(?:talk|speak|connect|transfer|switch|need|want|get|give)\s+(?:to\s+)?(?:a\s+)?(?:human|agent|person|representative|staff|operator|specialist|manager|someone)\b/i';
        if (preg_match($pattern, $text)) {
            return true;
        }

        $strictKeywords = [
            'real person', 'live agent', 'live person', 'human please',
            'customer service representative', 'talk to agent', 'speak to agent',
            'human support', 'transfer to agent', 'representative please'
        ];
        $lower = mb_strtolower($text);
        foreach ($strictKeywords as $kw) {
            if (mb_strpos($lower, $kw) !== false) {
                return true;
            }
        }
        return false;
    }

    /**
     * Trigger a human agent summon alert for a live chat session.
     */
    public static function triggerHumanSummon(int $sessionId, string $reason = '')
    {
        try {
            $session = Capsule::table('tblsahdevcli_chat_sessions')->where('id', $sessionId)->first();
            if (!$session) {
                return false;
            }

            $alreadyRequested = ($session->summon_status === 'requested');

            $updateData = [
                'summon_status' => 'requested',
                'summoned_at'   => Carbon::now(),
                'updated_at'    => Carbon::now(),
            ];
            if ($session->status === 'closed') {
                $updateData['status'] = 'active';
            }

            // Always update summoned_at to now, guaranteeing that the alerting window refreshes immediately
            Capsule::table('tblsahdevcli_chat_sessions')->where('id', $sessionId)->update($updateData);

            $msgId = 0;
            // Add notification message in the chat if not already summoned
            if (!$alreadyRequested) {
                $msgId = Capsule::table('tblsahdevcli_chat_messages')->insertGetId([
                    'session_id'   => $sessionId,
                    'sender_type'  => 'system',
                    'sender_id'    => 0,
                    'sender_name'  => 'System',
                    'message_text' => '🔔 A live human support agent has been notified and summoned to assist you. A team member will join shortly! You may continue chatting with our AI in the meantime.',
                    'created_at'   => Carbon::now(),
                ]);
            }

            // Dispatch instant high-priority FCM push to mobile devices
            try {
                $meta = [];
                if (!empty($session->metadata_json)) {
                    $meta = json_decode($session->metadata_json, true) ?: [];
                }
                $clientName = $meta['client_name'] ?? ($meta['name'] ?? ($session->title ?: 'Website Visitor'));
                $domain = $meta['domain'] ?? ($meta['current_url'] ?? 'Your Website');
                if (strpos($domain, 'http') === 0) {
                    $parsed = parse_url($domain);
                    $domain = $parsed['host'] ?? $domain;
                }

                require_once __DIR__ . '/FirebasePushService.php';
                FirebasePushService::sendSummonAlert($sessionId, (string)$clientName, (string)$domain);
            } catch (\Throwable $pe) {
                ModuleLogger::error('firebase', "Error dispatching summon push: " . $pe->getMessage());
            }
            if (!$alreadyRequested) {
                BotNotify::send('chat_summon', ['session_uuid' => (string) $session->session_uuid, 'name' => (string) ($clientName ?? ''), 'reason' => $reason]);
            }

            ModuleLogger::info('client_chat', "Human agent summoned for session #{$sessionId} (Reason: {$reason})");
            return $msgId ?: true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Admin presence heartbeat & global alert listener.
     */
    public static function adminHeartbeat(int $adminId, ?int $activeSessionId = null): array
    {
        try {
            $now = Carbon::now();
            $admin = Capsule::table('tbladmins')->where('id', $adminId)->first(['firstname', 'lastname']);
            $adminName = $admin ? trim($admin->firstname . ' ' . $admin->lastname) : "Admin #{$adminId}";

            if (Capsule::schema()->hasTable('tblsahdevcli_admin_presence')) {
                Capsule::table('tblsahdevcli_admin_presence')->updateOrInsert(
                    ['admin_id' => $adminId],
                    [
                        'admin_name'        => $adminName,
                        'last_seen_at'      => $now,
                        'is_online'         => 1,
                        'active_session_id' => $activeSessionId ?: 0,
                        'updated_at'        => $now,
                    ]
                );
            }

            $settings = Capsule::table('tblsahdevcli_settings')->first();
            $alertDuration = max(3, min(120, (int)($settings->client_chat_alert_duration ?? 15)));
            $soundType = !empty($settings->client_chat_sound_type) ? (string)$settings->client_chat_sound_type : 'chime';
            $soundAlertEnabled = !isset($settings->client_chat_sound_admin_alert) || !empty($settings->client_chat_sound_admin_alert);
            $notifySummons = !isset($settings->client_chat_notify_human_summon) || !empty($settings->client_chat_notify_human_summon);
            $dedupActiveStaff = !isset($settings->client_chat_alert_dedup_active_staff) || !empty($settings->client_chat_alert_dedup_active_staff);
            $notifyNewVisitor = !isset($settings->client_chat_notify_new_visitor) || !empty($settings->client_chat_notify_new_visitor);
            $focusModeEnabled = !isset($settings->client_chat_alert_focus_mode) || !empty($settings->client_chat_alert_focus_mode);

            // Pending human summons
            $summonList = [];
            if ($notifySummons) {
                $summonsQuery = Capsule::table('tblsahdevcli_chat_sessions')
                    ->where('session_type', 'client_livechat')
                    ->where('summon_status', 'requested')
                    ->whereIn('status', ['active', 'taken_over']);

                // If multi-staff deduplication enabled: exclude sessions taken over by other staff
                if ($dedupActiveStaff && $adminId > 0) {
                    $summonsQuery->where(function($q) use ($adminId) {
                        $q->where('assigned_admin_id', 0)
                          ->orWhereNull('assigned_admin_id')
                          ->orWhere('assigned_admin_id', $adminId);
                    });
                }

                $summons = $summonsQuery->orderBy('summoned_at', 'desc')->limit(5)->get();

                foreach ($summons as $s) {
                    $clientName = 'Guest Visitor';
                    if ($s->client_id > 0) {
                        $cl = Capsule::table('tblclients')->where('id', $s->client_id)->first(['firstname', 'lastname']);
                        if ($cl) $clientName = trim($cl->firstname . ' ' . $cl->lastname);
                    }

                    $lastUserMsg = !empty($s->last_message) ? (string)$s->last_message : '';
                    if (empty($lastUserMsg)) {
                        $lastMsgRow = Capsule::table('tblsahdevcli_chat_messages')
                            ->where('session_id', $s->id)
                            ->where('sender_type', 'user')
                            ->orderBy('id', 'desc')
                            ->first(['message_text']);
                        if ($lastMsgRow) {
                            $lastUserMsg = (string)$lastMsgRow->message_text;
                        }
                    }

                    $summonList[] = [
                        'id'            => (int)$s->id,
                        'session_uuid'  => $s->session_uuid,
                        'client_name'   => $clientName,
                        'summoned_at'   => $s->summoned_at ? Carbon::parse($s->summoned_at)->diffForHumans() : 'Just now',
                        // Tells one summon of a chat from the next one (the browser alerts once per summon).
                        'summoned_ts'   => $s->summoned_at ? (int) strtotime((string) $s->summoned_at) : 0,
                        'title'         => $s->title ?: 'Live Support Request',
                        'last_message'  => $lastUserMsg ?: 'Client requested human staff assistance.',
                        'source_domain' => $s->source_domain ?: '',
                    ];
                }
            }

            // Visitors from the last 2 minutes. recent_visitors: all of them, for the admin browser, which remembers
            // what it showed (one acknowledgement no longer hides a visitor from every other admin).
            // new_visitors: the ones nobody acknowledged yet, for the Sahdev Cloud console (ack_visitor).
            $newVisitorList = [];
            $recentVisitorList = [];
            if ($notifyNewVisitor) {
                $newVisitors = Capsule::table('tblsahdevcli_chat_sessions')
                    ->where('session_type', 'client_livechat')
                    ->where('status', 'active')
                    ->where('created_at', '>=', Carbon::now()->subMinutes(2))
                    ->orderBy('id', 'desc')
                    ->limit(10)
                    ->get();

                foreach ($newVisitors as $nv) {
                    $meta = !empty($nv->metadata_json) ? json_decode($nv->metadata_json, true) : [];
                    $vName = $meta['name'] ?? ($nv->title ?: 'Guest Visitor');
                    $row = [
                        'id'            => (int)$nv->id,
                        'session_uuid'  => $nv->session_uuid,
                        'client_name'   => $vName,
                        'source_domain' => $nv->source_domain ?: '',
                        'created_at'    => $nv->created_at ? Carbon::parse($nv->created_at)->diffForHumans() : 'Just now',
                    ];
                    $recentVisitorList[] = $row;
                    if (empty($nv->new_visitor_alerted)) {
                        $newVisitorList[] = $row;
                    }
                }
            }

            // Active chats count
            $activeCount = Capsule::table('tblsahdevcli_chat_sessions')
                ->where('session_type', 'client_livechat')
                ->where('status', 'active')
                ->count();

            $takenOverCount = Capsule::table('tblsahdevcli_chat_sessions')
                ->where('session_type', 'client_livechat')
                ->where('status', 'taken_over')
                ->count();

            // Check for new incoming customer messages in chats taken over by this admin (within last 30s)
            $activeAssignedMessages = [];
            if ($adminId > 0) {
                $takenSessions = Capsule::table('tblsahdevcli_chat_sessions')
                    ->where('session_type', 'client_livechat')
                    ->where('status', 'taken_over')
                    ->where('assigned_admin_id', $adminId)
                    ->where('last_message_at', '>=', Carbon::now()->subSeconds(30))
                    ->get(['id', 'session_uuid', 'client_id', 'last_message_at', 'source_domain', 'title']);

                foreach ($takenSessions as $ts) {
                    $lastMsg = Capsule::table('tblsahdevcli_chat_messages')
                        ->where('session_id', $ts->id)
                        ->orderBy('id', 'desc')
                        ->first(['id', 'sender_type', 'message_text', 'created_at']);

                    if ($lastMsg && $lastMsg->sender_type === 'user' && Carbon::parse($lastMsg->created_at)->gte(Carbon::now()->subSeconds(25))) {
                        $clientName = 'Guest Visitor';
                        if ($ts->client_id > 0) {
                            $cl = Capsule::table('tblclients')->where('id', $ts->client_id)->first(['firstname', 'lastname']);
                            if ($cl) $clientName = trim($cl->firstname . ' ' . $cl->lastname);
                        }
                        $activeAssignedMessages[] = [
                            'session_id'    => (int)$ts->id,
                            'session_uuid'  => $ts->session_uuid,
                            'client_name'   => $clientName,
                            'id'            => (int)$lastMsg->id,
                            'message_text'  => mb_substr(strip_tags((string)$lastMsg->message_text), 0, 90),
                            'created_at'    => Carbon::parse($lastMsg->created_at)->diffForHumans(),
                            'source_domain' => $ts->source_domain ?: '',
                        ];
                    }
                }
            }

            return [
                'success'           => true,
                'active_count'      => $activeCount,
                'takeover_count'    => $takenOverCount,
                'summon_count'      => count($summonList),
                'summons'           => $summonList,
                'pending_summons'   => $summonList,
                'new_visitors'      => $newVisitorList,
                'recent_visitors'   => $recentVisitorList,
                'new_messages'      => $activeAssignedMessages,
                'alert_duration'    => $alertDuration,
                'sound_type'        => $soundType,
                'sound_alert'       => $soundAlertEnabled && (count($summonList) > 0 || count($newVisitorList) > 0 || count($activeAssignedMessages) > 0),
                'focus_mode'        => $focusModeEnabled,
                'timestamp'         => time(),
            ];
        } catch (\Throwable $e) {
            return [
                'success'        => false,
                'active_count'   => 0,
                'takeover_count' => 0,
                'summon_count'   => 0,
                'summons'        => [],
                'pending_summons'=> [],
                'new_messages'   => [],
                'alert_duration' => 15,
                'sound_type'     => 'chime',
                'sound_alert'    => false,
            ];
        }
    }

    /**
     * Dismiss a human agent summon request without taking over the chat.
     */
    public static function dismissSummon(string $sessionUuid, int $adminId): array
    {
        try {
            $session = Capsule::table('tblsahdevcli_chat_sessions')->where('session_uuid', $sessionUuid)->first();
            if (!$session) {
                return ['success' => false, 'error' => 'Session not found.'];
            }

            Capsule::table('tblsahdevcli_chat_sessions')->where('id', $session->id)->update([
                'summon_status' => 'dismissed',
                'updated_at'    => Carbon::now(),
            ]);

            $admin = Capsule::table('tbladmins')->where('id', $adminId)->first(['firstname', 'lastname']);
            $adminName = $admin ? trim($admin->firstname . ' ' . $admin->lastname) : "Staff Member";

            ModuleLogger::info('client_chat', "Staff member {$adminName} (#{$adminId}) dismissed summon for session #{$session->id}");

            return ['success' => true, 'message' => "Summon request dismissed."];
        } catch (\Throwable $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Claim staff takeover of an active chat session. Supports multi-agent co-takeover.
     */
    public static function claimTakeover(string $sessionUuid, int $adminId, int $timeoutMins = 0, ?string $actorName = null, ?string $joinAs = null, ?string $actorAvatar = null): array
    {
        try {
            $session = Capsule::table('tblsahdevcli_chat_sessions')->where('session_uuid', $sessionUuid)->first();
            if (!$session) {
                return ['success' => false, 'error' => 'Session not found.'];
            }

            // Cloud's user name, else the admin's pick: their name or an alias (6.10.10).
            $adminName = ChatAgentProfile::join($session, $adminId, $joinAs, $actorName, $actorAvatar)['name'];

            // Multi-agent active admins array
            $activeAdmins = !empty($session->active_admin_ids) ? json_decode($session->active_admin_ids, true) : [];
            if (!is_array($activeAdmins)) $activeAdmins = [];
            if (!in_array($adminId, $activeAdmins)) {
                $activeAdmins[] = $adminId;
            }

            $alreadyTaken = ($session->status === 'taken_over');

            Capsule::table('tblsahdevcli_chat_sessions')->where('id', $session->id)->update([
                'status'                => 'taken_over',
                'assigned_admin_id'     => $adminId,
                'active_admin_ids'      => json_encode(array_values($activeAdmins)),
                'summon_status'         => 'claimed',
                'takeover_timeout_mins' => max(0, $timeoutMins),
                'last_staff_message_at' => Carbon::now(),
                'last_message_at'       => Carbon::now(),
                'updated_at'            => Carbon::now(),
            ]);

            $timeoutNote = ($timeoutMins > 0) ? " (inactivity timer: {$timeoutMins}m)" : "";
            $joinMsg = $alreadyTaken
                ? "Staff member {$adminName} joined the conversation as co-agent."
                : "Staff member {$adminName} joined the chat{$timeoutNote}. Autonomous AI replies are paused.";

            Capsule::table('tblsahdevcli_chat_messages')->insert([
                'session_id'   => $session->id,
                'sender_type'  => 'system',
                'sender_id'    => $adminId,
                'sender_name'  => 'System',
                'message_text' => $joinMsg,
                'created_at'   => Carbon::now(),
            ]);

            return ['success' => true, 'message' => "You have joined session #{$session->id}."];
        } catch (\Throwable $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Release staff takeover back to the autonomous AI assistant.
     */
    public static function releaseTakeover(string $sessionUuid, int $adminId, ?string $actorName = null): array
    {
        try {
            $session = Capsule::table('tblsahdevcli_chat_sessions')->where('session_uuid', $sessionUuid)->first();
            if (!$session) {
                return ['success' => false, 'error' => 'Session not found.'];
            }

            $adminName = ($actorName !== null && $actorName !== '') ? $actorName : ChatAgentProfile::nameIn($session, $adminId)['name'];

            $activeAdmins = !empty($session->active_admin_ids) ? json_decode($session->active_admin_ids, true) : [];
            if (!is_array($activeAdmins)) $activeAdmins = [];
            $activeAdmins = array_values(array_diff($activeAdmins, [$adminId]));

            if (!empty($activeAdmins)) {
                $nextAdminId = reset($activeAdmins);
                Capsule::table('tblsahdevcli_chat_sessions')->where('id', $session->id)->update([
                    'assigned_admin_id' => $nextAdminId,
                    'active_admin_ids'  => json_encode($activeAdmins),
                    'updated_at'        => Carbon::now(),
                ]);

                Capsule::table('tblsahdevcli_chat_messages')->insert([
                    'session_id'   => $session->id,
                    'sender_type'  => 'system',
                    'sender_id'    => $adminId,
                    'sender_name'  => 'System',
                    'message_text' => "Staff member {$adminName} left the chat. Other staff remain active.",
                    'created_at'   => Carbon::now(),
                ]);

                return ['success' => true, 'message' => "You have left the chat. Other agents remain active."];
            } else {
                Capsule::table('tblsahdevcli_chat_sessions')->where('id', $session->id)->update([
                    'status'                => 'active',
                    'assigned_admin_id'     => 0,
                    'active_admin_ids'      => null,
                    'summon_status'         => 'none',
                    'takeover_timeout_mins' => 0,
                    'updated_at'            => Carbon::now(),
                ]);

                Capsule::table('tblsahdevcli_chat_messages')->insert([
                    'session_id'   => $session->id,
                    'sender_type'  => 'system',
                    'sender_id'    => 0,
                    'sender_name'  => 'System',
                    'message_text' => "Staff member released the chat. Autonomous AI Assistant is active.",
                    'created_at'   => Carbon::now(),
                ]);

                return ['success' => true, 'message' => "Chat released back to AI Assistant."];
            }
        } catch (\Throwable $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * 6.10.14: staff ban the visitor of a chat for good ($hours 0), suspend them for $hours, or lift it ($hours null).
     * The ban covers their browser, the IP the chat last saw and their client account (ChatSpam::ban). A ban closes
     * the chat; the visitor sees only that it closed. $session: the session_uuid (string) or id (int).
     */
    public static function banVisitor($session, int $adminId, ?int $hours): array
    {
        try {
            require_once __DIR__ . '/ChatSpam.php';
            $row = Capsule::table('tblsahdevcli_chat_sessions')->where(is_int($session) ? 'id' : 'session_uuid', $session)->first();
            if (!$row) {
                return ['success' => false, 'error' => 'Session not found.'];
            }
            [$ip, $token, $clientId] = self::banTarget($row);
            if ($hours === null) {
                ChatSpam::unban($ip, $token, $clientId);
                ModuleLogger::info('client_chat_security', "Admin {$adminId} lifted the ban on the visitor of chat {$row->id}");
                return ['success' => true, 'message' => 'Ban lifted. The visitor can chat again.', 'ban' => null];
            }
            $hours = max(0, min($hours, ChatSpam::BAN_MAX_HOURS));
            if (!ChatSpam::ban($ip, $token, $clientId, $hours)) {
                return ['success' => false, 'error' => 'This chat has nothing to recognise the visitor by.'];
            }
            Capsule::table('tblsahdevcli_chat_sessions')->where('id', $row->id)->update([
                'status' => 'closed', 'assigned_admin_id' => 0, 'active_admin_ids' => null, 'summon_status' => 'none', 'updated_at' => Carbon::now(),
            ]);
            Capsule::table('tblsahdevcli_chat_messages')->insert([
                'session_id' => $row->id, 'sender_type' => 'system', 'sender_id' => 0, 'sender_name' => 'System',
                'message_text' => 'This chat has been closed.', 'created_at' => Carbon::now(),
            ]);
            ModuleLogger::info('client_chat_security', "Admin {$adminId} " . ($hours ? "suspended the visitor of chat {$row->id} for {$hours} h" : "banned the visitor of chat {$row->id}"));
            return ['success' => true, 'message' => $hours ? "Visitor suspended for {$hours} hours. The chat is closed." : 'Visitor banned. The chat is closed.',
                'ban' => ChatSpam::banOf($ip, $token, $clientId)];
        } catch (\Throwable $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /** 6.10.14: the chat's visitor ban for staff screens: ['until' => null (for good) or unix time], or null. */
    public static function banOfSession($row): ?array
    {
        require_once __DIR__ . '/ChatSpam.php';
        [$ip, $token, $clientId] = self::banTarget($row);
        return ChatSpam::banOf($ip, $token, $clientId);
    }

    /** [IP the chat last saw, visitor token, client id] of a session row. */
    private static function banTarget($row): array
    {
        $row = (object) $row;
        $meta = json_decode((string) ($row->metadata_json ?? ''), true);
        return [is_array($meta) ? (string) ($meta['ip'] ?? '') : '', (string) ($row->visitor_token ?? ''), (int) ($row->client_id ?? 0)];
    }

    /**
     * Check for expired staff takeover sessions and auto-release them back to AI if idle.
     */
    public static function checkTakeoverTimeouts(): array
    {
        $released = [];
        try {
            $sessions = Capsule::table('tblsahdevcli_chat_sessions')
                ->where('status', 'taken_over')
                ->get();

            foreach ($sessions as $s) {
                $timeoutMins = (int)$s->takeover_timeout_mins;
                // Default safety timeout: if set to 0 (manual) but staff has been silent for 15 minutes, auto-release
                if ($timeoutMins <= 0) {
                    $timeoutMins = 15;
                }
                $lastActivity = $s->last_staff_message_at ?: $s->updated_at;
                $cutoff = Carbon::now()->subMinutes($timeoutMins);
                if (Carbon::parse($lastActivity)->lt($cutoff)) {
                    Capsule::table('tblsahdevcli_chat_sessions')->where('id', $s->id)->update([
                        'status'                => 'active',
                        'assigned_admin_id'     => 0,
                        'active_admin_ids'      => null,
                        'summon_status'         => 'none',
                        'takeover_timeout_mins' => 0,
                        'updated_at'            => Carbon::now(),
                    ]);

                    Capsule::table('tblsahdevcli_chat_messages')->insert([
                        'session_id'   => $s->id,
                        'sender_type'  => 'system',
                        'sender_id'    => 0,
                        'sender_name'  => 'System',
                        'message_text' => "Staff session idle for {$timeoutMins} minutes. Autonomous AI Assistant has resumed.",
                        'created_at'   => Carbon::now(),
                    ]);

                    $released[] = $s->id;
                }
            }
        } catch (\Throwable $e) {}

        return $released;
    }

    /**
     * Link visitor session with a registered WHMCS client by email.
     */
    public static function linkVisitorEmail(string $sessionUuid, string $email, string $name = ''): array
    {
        try {
            $session = Capsule::table('tblsahdevcli_chat_sessions')->where('session_uuid', $sessionUuid)->first();
            if (!$session) {
                return ['success' => false, 'error' => 'Session not found.'];
            }

            $cleanEmail = trim(strtolower($email));
            if (!filter_var($cleanEmail, FILTER_VALIDATE_EMAIL)) {
                return ['success' => false, 'error' => 'Invalid email address.'];
            }

            $client = Capsule::table('tblclients')->where('email', $cleanEmail)->first();
            if ($client) {
                Capsule::table('tblsahdevcli_chat_sessions')->where('id', $session->id)->update([
                    'client_id'  => $client->id,
                    'title'      => "Live Chat - {$client->firstname} {$client->lastname}",
                    'updated_at' => Carbon::now(),
                ]);

                return [
                    'success'      => true,
                    'client_found' => true,
                    'client_id'    => (int)$client->id,
                    'client_name'  => trim($client->firstname . ' ' . $client->lastname),
                    'message'      => 'Client account successfully linked.',
                ];
            }

            return [
                'success'      => true,
                'client_found' => false,
                'message'      => 'Guest visitor email recorded.',
            ];
        } catch (\Throwable $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Send a live staff message from an admin operator with shortcut auto-expansion and multi-agent support.
     */
    public static function recordStaffMessage(string $sessionUuid, int $adminId, string $messageText, ?string $actorName = null, ?string $joinAs = null, ?string $actorAvatar = null, array $images = []): array
    {
        try {
            $session = Capsule::table('tblsahdevcli_chat_sessions')->where('session_uuid', $sessionUuid)->first();
            if (!$session) {
                return ['success' => false, 'error' => 'Session not found.'];
            }

            $cleanText = self::cleanInputText($messageText);
            if (empty($cleanText)) {
                return ['success' => false, 'error' => 'Message text cannot be empty.'];
            }

            // The name and photo the visitor sees: Cloud's user, this admin's name in this chat, or their pick (6.10.10).
            $who = ChatAgentProfile::join($session, $adminId, $joinAs, $actorName, $actorAvatar);
            $adminName = $who['name'];

            // Auto-expand shortcut e.g. /hi
            $cleanText = self::expandCannedShortcut($cleanText);

            $storageText = self::safeStorageText($cleanText);
            // 6.10.88: pictures staff send to the visitor, checked and drawn again like the visitor's.
            $pics = ChatImages::accept($session, $images, true);
            if (!$pics['ok']) {
                return ['success' => false, 'error' => $pics['error']];
            }
            $recentStaffDuplicate = $pics['images'] ? null : Capsule::table('tblsahdevcli_chat_messages')
                ->where('session_id', $session->id)
                ->where('sender_type', 'staff')
                ->where('message_text', $storageText)
                ->where('created_at', '>=', Carbon::now()->subSeconds(2))
                ->orderBy('id', 'desc')
                ->first();

            if ($recentStaffDuplicate) {
                $msgId = (int) $recentStaffDuplicate->id;
            } else {
                $msgId = Capsule::table('tblsahdevcli_chat_messages')->insertGetId(self::withSenderPhoto([
                    'session_id'   => $session->id,
                    'sender_type'  => 'staff',
                    'sender_id'    => $adminId,
                    'sender_name'  => $adminName,
                    'message_text' => $storageText,
                    'created_at'   => Carbon::now(),
                ] + ($pics['images'] ? ['images_json' => json_encode($pics['images'])] : []), $who['photo']));
                BotLinks::pushChat($session, $cleanText, $adminName);
            }

            // Multi-agent active admins array
            $activeAdmins = !empty($session->active_admin_ids) ? json_decode($session->active_admin_ids, true) : [];
            if (!is_array($activeAdmins)) $activeAdmins = [];
            if (!in_array($adminId, $activeAdmins)) {
                $activeAdmins[] = $adminId;
            }

            $updatePayload = [
                'status'                => 'taken_over',
                'assigned_admin_id'     => $adminId,
                'active_admin_ids'      => json_encode(array_values($activeAdmins)),
                'typing_preview'        => null,
                'typing_at'             => null,
                'last_staff_message_at' => Carbon::now(),
                'last_message_at'       => Carbon::now(),
                'updated_at'            => Carbon::now(),
            ];
            if (($session->summon_status ?? '') === 'requested') {
                $updatePayload['summon_status'] = 'claimed';
            }
            Capsule::table('tblsahdevcli_chat_sessions')->where('id', $session->id)->update($updatePayload);

            return [
                'success'    => true,
                'message_id' => $msgId,
                'sender'     => $adminName,
                'text'       => $cleanText,
                'created_at' => Carbon::now()->format('g:i A'),
            ];
        } catch (\Throwable $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Edit a staff message.
     */
    public static function editStaffMessage(int $messageId, int $adminId, string $newText, bool $notifyClient = false): array
    {
        try {
            $msg = Capsule::table('tblsahdevcli_chat_messages')->where('id', $messageId)->first();
            if (!$msg || $msg->sender_type !== 'staff') {
                return ['success' => false, 'error' => 'Only staff messages can be edited.'];
            }

            $clean = self::cleanInputText($newText);
            if (empty($clean)) {
                return ['success' => false, 'error' => 'Message text cannot be empty.'];
            }
            $clean = self::expandCannedShortcut($clean);

            $update = [
                'message_text' => self::safeStorageText($clean),
                'is_edited'    => 1,
                'edited_at'    => Carbon::now(),
                'updated_at'   => Carbon::now(),
            ];
            Capsule::table('tblsahdevcli_chat_messages')->where('id', $messageId)->update($update);

            return [
                'success'    => true,
                'message_id' => $messageId,
                'text'       => $clean,
                'is_edited'  => true,
                'edited_at'  => Carbon::now()->diffForHumans(),
            ];
        } catch (\Throwable $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Delete a staff message silently or with notification to client.
     */
    public static function deleteStaffMessage(int $messageId, int $adminId, bool $notifyClient = false): array
    {
        try {
            $msg = Capsule::table('tblsahdevcli_chat_messages')->where('id', $messageId)->first();
            if (!$msg || $msg->sender_type !== 'staff') {
                return ['success' => false, 'error' => 'Only staff messages can be deleted.'];
            }

            if ($notifyClient) {
                // Client sees "[Message deleted by support staff]"
                Capsule::table('tblsahdevcli_chat_messages')->where('id', $messageId)->update([
                    'message_text' => '[Message deleted by support staff]',
                    'is_deleted'   => 1,
                    'is_silent'    => 0,
                    'deleted_at'   => Carbon::now(),
                    'updated_at'   => Carbon::now(),
                ]);
            } else {
                // Silent deletion: marked as deleted and silent so it vanishes from future polls
                Capsule::table('tblsahdevcli_chat_messages')->where('id', $messageId)->update([
                    'is_deleted'   => 1,
                    'is_silent'    => 1,
                    'deleted_at'   => Carbon::now(),
                    'updated_at'   => Carbon::now(),
                ]);
            }

            return ['success' => true, 'message_id' => $messageId, 'deleted' => true, 'notify_client' => $notifyClient];
        } catch (\Throwable $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Retrieve live account details for the Console Side Watcher.
     */
    public static function getVisitorAccountDetails(?int $clientId, ?string $visitorToken = null, ?int $sessionId = null): array
    {
        $data = [
            'is_client'     => false,
            'client'        => null,
            'services'      => [],
            'invoices'      => [],
            'tickets'       => [],
            'session_info'  => null,
        ];

        try {
            if ($sessionId && $sessionId > 0) {
                $sess = Capsule::table('tblsahdevcli_chat_sessions')->where('id', $sessionId)->first();
                if ($sess) {
                    $meta = !empty($sess->metadata_json) ? json_decode($sess->metadata_json, true) : [];
                    $data['session_info'] = [
                        'id'             => (int)$sess->id,
                        'uuid'           => $sess->session_uuid,
                        'status'         => $sess->status,
                        'summon_status'  => $sess->summon_status,
                        'typing_preview' => $sess->typing_preview,
                        'typing_at'      => $sess->typing_at,
                        'source_domain'  => $sess->source_domain ?: 'Portal',
                        'source_page'    => $sess->source_page ?: ($meta['page_url'] ?? ''),
                        'started_at'     => Carbon::parse($sess->created_at)->diffForHumans(),
                        'last_activity'  => $sess->last_message_at ? Carbon::parse($sess->last_message_at)->diffForHumans() : 'N/A',
                        // 6.10.14: the visitor's IP (saved with their messages), never the viewing admin's own address.
                        'ip_address'     => $meta['ip'] ?? 'Unknown',
                        'ban'            => self::banOfSession($sess),
                    ];
                    if (empty($clientId) && !empty($sess->client_id)) {
                        $clientId = (int)$sess->client_id;
                    }
                }
            }

            if ($clientId && $clientId > 0) {
                $client = Capsule::table('tblclients')->where('id', $clientId)->first([
                    'id', 'firstname', 'lastname', 'email', 'companyname', 'status', 'datecreated', 'credit', 'currency', 'phonenumber', 'country'
                ]);
                if ($client) {
                    $data['is_client'] = true;
                    $data['client'] = [
                        'id'           => (int)$client->id,
                        'name'         => trim($client->firstname . ' ' . $client->lastname),
                        'email'        => $client->email,
                        'company'      => $client->companyname ?: 'Individual',
                        'status'       => $client->status,
                        'credit'       => number_format((float)($client->credit ?? 0), 2),
                        'phone'        => $client->phonenumber ?: 'N/A',
                        'country'      => $client->country ?: 'N/A',
                        'date_created' => Carbon::parse($client->datecreated)->format('M j, Y'),
                    ];

                    // Active services
                    if (Capsule::schema()->hasTable('tblhosting')) {
                        $services = Capsule::table('tblhosting')
                            ->leftJoin('tblproducts', 'tblhosting.packageid', '=', 'tblproducts.id')
                            ->where('tblhosting.userid', $clientId)
                            ->whereIn('tblhosting.domainstatus', ['Active', 'Suspended', 'Pending'])
                            ->orderBy('tblhosting.id', 'desc')
                            ->limit(6)
                            ->get([
                                'tblhosting.id', 'tblhosting.domain', 'tblhosting.domainstatus', 'tblhosting.billingcycle',
                                'tblhosting.amount', 'tblhosting.nextduedate', 'tblproducts.name as product_name'
                            ]);

                        foreach ($services as $srv) {
                            $data['services'][] = [
                                'id'          => (int)$srv->id,
                                'product'     => $srv->product_name ?: 'Hosting Package',
                                'domain'      => $srv->domain ?: 'No domain',
                                'status'      => $srv->domainstatus,
                                'cycle'       => $srv->billingcycle,
                                'amount'      => number_format((float)$srv->amount, 2),
                                'nextduedate' => $srv->nextduedate,
                            ];
                        }
                    }

                    // Recent Invoices
                    if (Capsule::schema()->hasTable('tblinvoices')) {
                        $invoices = Capsule::table('tblinvoices')
                            ->where('userid', $clientId)
                            ->orderBy('id', 'desc')
                            ->limit(5)
                            ->get(['id', 'date', 'duedate', 'total', 'status']);

                        foreach ($invoices as $inv) {
                            $data['invoices'][] = [
                                'id'      => (int)$inv->id,
                                'total'   => number_format((float)$inv->total, 2),
                                'status'  => $inv->status,
                                'duedate' => $inv->duedate,
                            ];
                        }
                    }

                    // Open / Recent Tickets
                    if (Capsule::schema()->hasTable('tbltickets')) {
                        $tickets = Capsule::table('tbltickets')
                            ->where('userid', $clientId)
                            ->orderBy('id', 'desc')
                            ->limit(5)
                            ->get(['id', 'tid', 'title', 'status', 'lastreply']);

                        foreach ($tickets as $tkt) {
                            $data['tickets'][] = [
                                'id'        => (int)$tkt->id,
                                'tid'       => $tkt->tid,
                                'title'     => $tkt->title,
                                'status'    => $tkt->status,
                                'lastreply' => Carbon::parse($tkt->lastreply)->diffForHumans(),
                            ];
                        }
                    }
                }
            }

            return $data;
        } catch (\Throwable $e) {
            return $data;
        }
    }

    /**
     * Convert an active live chat into a formal WHMCS Support Ticket.
     */
    public static function convertChatToTicket(string $sessionUuid, int $adminId, array $ticketData): array
    {
        try {
            $session = Capsule::table('tblsahdevcli_chat_sessions')->where('session_uuid', $sessionUuid)->first();
            if (!$session) {
                return ['success' => false, 'error' => 'Session not found.'];
            }

            $deptId = (int)($ticketData['dept_id'] ?? 1);
            $subject = trim((string)($ticketData['subject'] ?? 'Live Chat Support Escalation'));
            $priority = in_array($ticketData['priority'] ?? '', ['Low', 'Medium', 'High'], true) ? $ticketData['priority'] : 'Medium';

            // Gather transcript
            $messages = Capsule::table('tblsahdevcli_chat_messages')
                ->where('session_id', $session->id)
                ->orderBy('id', 'asc')
                ->get();

            $clientLabel = 'Guest Visitor';
            $clientEmail = $ticketData['client_email'] ?? 'guest@visitor.local';
            $clientName = $ticketData['client_name'] ?? 'Guest Visitor';

            if ($session->client_id > 0) {
                $cl = Capsule::table('tblclients')->where('id', $session->client_id)->first();
                if ($cl) {
                    $clientLabel = "{$cl->firstname} {$cl->lastname} <{$cl->email}> (Client ID #{$cl->id})";
                    $clientEmail = $cl->email;
                    $clientName = trim($cl->firstname . ' ' . $cl->lastname);
                }
            }

            $transcript = "=======================================================\n";
            $transcript .= " LIVE CHAT TRANSCRIPT CONVERTED TO TICKET\n";
            $transcript .= " Chat Session UUID: {$session->session_uuid}\n";
            $transcript .= " Customer: {$clientLabel}\n";
            $transcript .= " Source Domain: " . ($session->source_domain ?: 'WHMCS Client Area') . "\n";
            $transcript .= " Page URL: " . ($session->source_page ?: 'N/A') . "\n";
            $transcript .= " Started: {$session->created_at}\n";
            $transcript .= " Converted by Admin #{$adminId}\n";
            $transcript .= "=======================================================\n\n";

            foreach ($messages as $m) {
                $time = Carbon::parse($m->created_at)->format('Y-m-d H:i:s');
                $sender = strtoupper($m->sender_type);
                $name = $m->sender_name ?: $sender;
                $transcript .= "[{$time}] [{$name}] ({$sender}):\n";
                $transcript .= trim($m->message_text) . "\n\n";
            }
            $transcript .= "--- END OF LIVE CHAT TRANSCRIPT ---";

            // Open ticket via WHMCS LocalAPI
            $apiValues = [
                'deptid'   => $deptId,
                'subject'  => $subject,
                'message'  => $transcript,
                'priority' => $priority,
                'admin'    => true,
            ];

            if ($session->client_id > 0) {
                $apiValues['clientid'] = (int)$session->client_id;
            } else {
                $apiValues['name']  = $clientName;
                $apiValues['email'] = $clientEmail;
            }

            // Resolve creator administrator identity & Full Name
            $convAdmin = null;
            if ($adminId > 0) {
                $convAdmin = Capsule::table('tbladmins')->where('id', $adminId)->first();
            }
            if (!$convAdmin) {
                $designatedAdminId = (int) self::getChatSetting('client_chat_admin_id', 0);
                $designatedAdminUsername = trim((string) self::getChatSetting('client_chat_admin_username', ''));
                if ($designatedAdminId > 0) {
                    $convAdmin = Capsule::table('tbladmins')->where('id', $designatedAdminId)->first();
                }
                if (!$convAdmin && !empty($designatedAdminUsername)) {
                    $convAdmin = Capsule::table('tbladmins')->where('username', $designatedAdminUsername)->first();
                }
            }

            $convUsername = $convAdmin ? $convAdmin->username : null;
            $convFullName = '';
            if ($convAdmin) {
                $convFullName = trim(($convAdmin->firstname ?? '') . ' ' . ($convAdmin->lastname ?? ''));
                if (empty($convFullName)) {
                    $convFullName = $convAdmin->username;
                }
            }

            if (!empty($convUsername)) {
                $apiValues['adminusername'] = $convUsername;
            }

            if (!function_exists('localAPI')) {
                require_once dirname(__DIR__) . '/../../../init.php';
            }

            $apiResult = localAPI('OpenTicket', $apiValues, !empty($convUsername) ? $convUsername : null);

            if (isset($apiResult['result']) && $apiResult['result'] === 'success') {
                $newTicketId = (int)($apiResult['id'] ?? ($apiResult['ticketid'] ?? 0));
                $newTid = $apiResult['tid'] ?? (string)$newTicketId;

                // Ensure admin Full Name is shown to clients instead of raw username
                if ($newTicketId > 0 && !empty($convFullName)) {
                    try {
                        Capsule::table('tbltickets')->where('id', $newTicketId)->update([
                            'admin' => $convFullName,
                            'flag'  => $convAdmin ? (int)$convAdmin->id : 0,
                        ]);
                        Capsule::table('tblticketreplies')->where('tid', $newTicketId)->update([
                            'admin' => $convFullName,
                        ]);
                    } catch (\Throwable $e) {}
                }

                Capsule::table('tblsahdevcli_chat_sessions')->where('id', $session->id)->update([
                    'status'        => 'escalated_ticket',
                    'summon_status' => 'dismissed',
                    'updated_at'    => Carbon::now(),
                ]);

                Capsule::table('tblsahdevcli_chat_messages')->insert([
                    'session_id'   => $session->id,
                    'sender_type'  => 'system',
                    'sender_id'    => $adminId,
                    'sender_name'  => 'System',
                    'message_text' => "Ticket #{$newTid} was opened for this conversation. You can view it in the client support tickets area.",
                    'created_at'   => Carbon::now(),
                ]);

                return [
                    'success'   => true,
                    'ticket_id' => $newTicketId,
                    'tid'       => $newTid,
                    'url'       => "supporttickets.php?action=view&id={$newTicketId}",
                ];
            } else {
                $err = $apiResult['message'] ?? 'Failed to create ticket via WHMCS API.';
                return ['success' => false, 'error' => $err];
            }
        } catch (\Throwable $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * AI Co-Pilot: Generate live response draft for an operator to review and send.
     */
    public static function suggestCoPilotReply(int $sessionId, int $adminId): array
    {
        try {
            $ctx = self::suggestContext($sessionId);
            if (empty($ctx['success'])) {
                return $ctx;
            }

            // The draft prompt and model call run on Sahdev Cloud (route: the live chat provider).
            $cloud = Cloud\CloudProvider::current();
            if (!$cloud) {
                return ['success' => false, 'error' => Cloud\CloudProvider::NOT_CONNECTED];
            }
            $draft = $cloud->suggest($ctx['request']);
            return ['success' => true, 'draft' => trim($draft)];
        } catch (\Throwable $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * The chat/suggest request body for a console draft: the last 10 messages, the client scope and the
     * live chat route. The WHMCS console sends it to Cloud; the Cloud console asks for it and runs it there.
     */
    public static function suggestContext(int $sessionId): array
    {
        $session = Capsule::table('tblsahdevcli_chat_sessions')->where('id', $sessionId)->first();
        if (!$session) {
            return ['success' => false, 'error' => 'Session not found.'];
        }

        $messages = Capsule::table('tblsahdevcli_chat_messages')
            ->where('session_id', $sessionId)
            ->orderBy('id', 'desc')
            ->limit(10)
            ->get()
            ->reverse();

        $transcript = "";
        $lastClient = '';
        foreach ($messages as $m) {
            $sender = strtoupper($m->sender_type);
            $name = $m->sender_name ?: $sender;
            $transcript .= "[{$name}] ({$sender}): " . trim($m->message_text) . "\n";
            if (in_array($m->sender_type, ['user', 'client'], true)) {
                $lastClient = (string) $m->message_text;
            }
        }

        $providerId = (int) Capsule::table('tblsahdevcli_settings')->value('client_chat_provider_id');
        if ($providerId <= 0) {
            return ['success' => false, 'error' => 'No active AI Provider configured.'];
        }

        $clientContext = self::getClientScopeSummary($session->client_id > 0 ? (int)$session->client_id : null);
        // 6.9.67: staff drafts get Engine 2 customer memory too, as the AI's own chat replies do.
        require_once __DIR__ . '/ContextEngine.php';
        if ((int) $session->client_id > 0 && ContextEngine::isV2()) {
            $memory = ContextEngine::chatContext($sessionId, (int) $session->client_id, false, $lastClient);
            if ($memory !== '') {
                $clientContext = trim((string) $clientContext . "\n\n" . $memory);
            }
        }

        $items = ContextEngine::chatMemory($sessionId, (int) $session->client_id, false, $lastClient);

        return ['success' => true, 'request' => ($items ? ['client_memory' => $items] : []) + [
            'style' => 'console',
            'transcript' => $transcript,
            'client_context' => $clientContext,
            'route_override' => \SahdevCloud\Lib\Cloud\CloudSync::ref($providerId),
            'settings' => ['model_name' => (string) self::getChatSetting('client_chat_model_name', 'openai/gpt-4o-mini')],
        ]];
    }

    /**
     * Live console poll (WHMCS console and the Sahdev Cloud console): the queue for a filter/search, plus the
     * selected session and its messages after $afterMsgId. With $changedSince (Y-m-d H:i:s), messages at or
     * below $afterMsgId that were edited or deleted since then come back too, so open threads stay current.
     * $withList = false skips the queue (sessions: null) for fast open-thread polls.
     */
    public static function consolePoll(int $adminId, string $filter, string $search, string $selectedUuid, int $afterMsgId, string $changedSince = '', bool $withList = true): array
    {
        // Taken before the reads: an edit made while this runs is in the next poll's window.
        $serverTime = Carbon::now()->format('Y-m-d H:i:s');
        self::checkTakeoverTimeouts();
        if ($withList) {
            self::adminHeartbeat($adminId);
        }

        $q = Capsule::table('tblsahdevcli_chat_sessions')
            ->where('session_type', 'client_livechat');

        if ($filter === 'active') {
            $q->where('status', 'active');
        } elseif ($filter === 'summoned') {
            $q->where('summon_status', 'requested');
        } elseif ($filter === 'taken_over') {
            $q->where('status', 'taken_over');
        } elseif ($filter === 'closed') {
            $q->whereIn('status', ['closed', 'escalated_ticket']);
        }

        if (!empty($search)) {
            $q->where(function($sq) use ($search) {
                $sq->where('session_uuid', 'LIKE', "%{$search}%")
                   ->orWhere('title', 'LIKE', "%{$search}%")
                   ->orWhere('source_domain', 'LIKE', "%{$search}%")
                   ->orWhere('metadata_json', 'LIKE', "%{$search}%");
            });
        }

        $sessions = !$withList ? [] : $q->orderBy('last_message_at', 'desc')
            ->orderBy('id', 'desc')
            ->limit(50)
            ->get();

        $adminNames = [];
        $adminName = function ($id) use (&$adminNames) {
            $id = (int) $id;
            if ($id <= 0) return '';
            if (!array_key_exists($id, $adminNames)) {
                $a = Capsule::table('tbladmins')->where('id', $id)->first(['firstname', 'lastname']);
                $adminNames[$id] = $a ? trim($a->firstname . ' ' . $a->lastname) : "Admin #{$id}";
            }
            return $adminNames[$id];
        };
        $typingAge = function ($at) {
            return $at ? max(0, time() - (int) strtotime((string) $at)) : null;
        };

        // One query each for the clients and last messages of the whole list, not one per chat.
        $sessionIds = $clientIds = $clients = $lastMessages = [];
        foreach ($sessions as $s) {
            $sessionIds[] = (int) $s->id;
            if ($s->client_id > 0) $clientIds[(int) $s->client_id] = (int) $s->client_id;
        }
        if ($clientIds) {
            foreach (Capsule::table('tblclients')->whereIn('id', array_values($clientIds))->get(['id', 'firstname', 'lastname', 'email']) as $c) {
                $clients[(int) $c->id] = $c;
            }
        }
        if ($sessionIds) {
            $lastIds = [];
            foreach (Capsule::table('tblsahdevcli_chat_messages')->whereIn('session_id', $sessionIds)->groupBy('session_id')->get([Capsule::raw('MAX(id) AS id')]) as $r) {
                $lastIds[] = (int) $r->id;
            }
            foreach ($lastIds ? Capsule::table('tblsahdevcli_chat_messages')->whereIn('id', $lastIds)->get(['id', 'session_id', 'sender_type', 'message_text']) : [] as $m) {
                $lastMessages[(int) $m->session_id] = $m;
            }
        }

        $sessionList = [];
        foreach ($sessions as $s) {
            $clientName = 'Guest Visitor';
            $clientEmail = '';
            if ($s->client_id > 0) {
                $cl = $clients[(int) $s->client_id] ?? null;
                if ($cl) {
                    $clientName = trim($cl->firstname . ' ' . $cl->lastname);
                    $clientEmail = $cl->email;
                }
            } else {
                $meta = json_decode($s->metadata_json ?? '', true) ?: [];
                if (!empty($meta['name'])) $clientName = $meta['name'];
                if (!empty($meta['email'])) $clientEmail = $meta['email'];
            }

            $lastMsg = $lastMessages[(int) $s->id] ?? null;

            $sessionList[] = [
                'id'                    => (int)$s->id,
                'uuid'                  => $s->session_uuid,
                'client_id'             => (int)$s->client_id,
                'client_name'           => $clientName,
                'client_email'          => $clientEmail,
                'status'                => $s->status,
                'summon_status'         => $s->summon_status,
                'summoned_ts'           => $s->summoned_at ? (int) strtotime((string) $s->summoned_at) : 0,
                'assigned_admin_id'     => (int)$s->assigned_admin_id,
                'assigned_admin_name'   => $adminName($s->assigned_admin_id),
                'typing_preview'        => $s->typing_preview,
                'typing_at'             => $s->typing_at,
                'typing_age'            => $typingAge($s->typing_at),
                'source_domain'         => $s->source_domain ?: 'WHMCS',
                'source_page'           => $s->source_page,
                'takeover_timeout_mins' => (int)$s->takeover_timeout_mins,
                'last_message'          => $lastMsg ? mb_substr(strip_tags($lastMsg->message_text ?? ''), 0, 80) : '',
                'last_sender_type'      => $lastMsg ? $lastMsg->sender_type : '',
                'last_message_at'       => $s->last_message_at ? Carbon::parse($s->last_message_at)->diffForHumans() : 'N/A',
                'raw_last_message_at'   => $s->last_message_at,
                'last_message_id'       => $lastMsg ? (int) $lastMsg->id : 0,
            ];
        }

        $messages = [];
        $selectedSession = null;
        if (!empty($selectedUuid)) {
            $sess = Capsule::table('tblsahdevcli_chat_sessions')->where('session_uuid', $selectedUuid)->where('session_type', 'client_livechat')->first();
            if ($sess) {
                $active = json_decode((string) ($sess->active_admin_ids ?? ''), true);
                $selectedSession = [
                    'id'                    => (int)$sess->id,
                    'uuid'                  => $sess->session_uuid,
                    'client_id'             => (int)$sess->client_id,
                    'title'                 => $sess->title,
                    'status'                => $sess->status,
                    'summon_status'         => $sess->summon_status,
                    'assigned_admin_id'     => (int)$sess->assigned_admin_id,
                    'assigned_admin_name'   => $adminName($sess->assigned_admin_id),
                    'active_admin_ids'      => is_array($active) ? array_values(array_map('intval', $active)) : [],
                    'typing_preview'        => $sess->typing_preview,
                    'typing_at'             => $sess->typing_at,
                    'typing_age'            => $typingAge($sess->typing_at),
                    'source_domain'         => $sess->source_domain ?: 'WHMCS',
                    'source_page'           => $sess->source_page,
                    'takeover_timeout_mins' => (int)$sess->takeover_timeout_mins,
                    'created_at'            => $sess->created_at,
                    // 6.10.10: the name the visitor sees for the assigned staff member (may be an alias)
                    'shown_as'              => (int) $sess->assigned_admin_id > 0 ? ChatAgentProfile::shown($sess)['name'] : null,
                    // 6.10.14: staff banned (until null) or suspended (until a unix time) this visitor
                    'ban'                   => self::banOfSession($sess),
                ];
                $aliasesOf = [];

                $mq = Capsule::table('tblsahdevcli_chat_messages')
                    ->where('session_id', $sess->id);
                if ($afterMsgId > 0) {
                    if ($changedSince !== '') {
                        $mq->where(function ($w) use ($afterMsgId, $changedSince) {
                            $w->where('id', '>', $afterMsgId)->orWhere('updated_at', '>=', $changedSince);
                        });
                    } else {
                        $mq->where('id', '>', $afterMsgId);
                    }
                }
                $msgs = $mq->orderBy('id', 'asc')->get();
                foreach ($msgs as $m) {
                    $senderName = $m->sender_name ?: ($m->sender_type === 'user' ? 'Visitor' : self::assistantName());
                    $senderId = (int) ($m->sender_id ?? 0);
                    // Staff only: a reply sent under an alias reads "Alias (real name)".
                    if ($m->sender_type === 'staff' && $senderId > 0 && (string) $m->sender_name !== '') {
                        if (!isset($aliasesOf[$senderId])) {
                            $aliasesOf[$senderId] = ChatAgentProfile::aliasNames($senderId);
                        }
                        if (isset($aliasesOf[$senderId][mb_strtolower((string) $m->sender_name)])) {
                            $senderName = $m->sender_name . ' (' . $adminName($senderId) . ')';
                        }
                    }
                    $messages[] = [
                        'id'          => (int)$m->id,
                        'sender_type' => $m->sender_type,
                        'sender_id'   => $senderId,
                        'sender_name' => $senderName,
                        'text'        => self::safeDisplayText((string)$m->message_text),
                        'images'      => ChatImages::ids($m),
                        'created_at'  => Carbon::parse($m->created_at)->format('g:i A'),
                        'raw_created_at' => $m->created_at,
                        'is_edited'   => !empty($m->is_edited),
                        'is_deleted'  => !empty($m->is_deleted),
                        'is_silent'   => !empty($m->is_silent),
                    ];
                }
            }
        }

        $settings = Capsule::table('tblsahdevcli_settings')->first();
        return [
            'status'           => 'success',
            'sessions'         => $withList ? $sessionList : null,
            'selected_session' => $selectedSession,
            'messages'         => $messages,
            'sound_type'       => $settings->client_chat_sound_type ?? 'chime',
            'sound_enabled'    => !isset($settings->client_chat_sound_admin_alert) || !empty($settings->client_chat_sound_admin_alert), // NULL = on, as everywhere
            'alert_duration'   => max(3, min(120, (int)($settings->client_chat_alert_duration ?? 15))),
            'timestamp'        => time(),
            'server_time'      => $serverTime,
        ];
    }

    /** Sahdev Cloud mode: the Copilot model client, routed like v5 (Copilot provider, else the primary provider). */
    public static function cloudCopilot(Cloud\CloudProvider $cloud, int $adminId, array $pageContext)
    {
        $s = Capsule::table('tblsahdevcli_settings')->first();
        $id = (int) ($s->copilot_primary_provider_id ?? 0);
        if ($id <= 0) {
            $id = (int) ($s->primary_provider_id ?? 0);
        }
        $name = Capsule::table('tbladmins')->where('id', $adminId)->value('username');
        return $cloud->copilot(['id' => $adminId, 'name' => $name === null ? null : (string) $name], $pageContext, \SahdevCloud\Lib\Cloud\CloudSync::ref($id));
    }

    /**
     * Sahdev Cloud mode for processClientMessage: the v5 response shapes and messages, with the prompt,
     * provider call and live-chat failover on Cloud. Only the providers selected for live chat are used.
     */
    private static function cloudClientReply(Cloud\CloudProvider $cloud, int $sessionId, ?string $sessionUuid, $userMsgId, array $toolCallsExecuted, array $fields, ?int $clientId, array $diagnostic): array
    {
        $s = Capsule::table('tblsahdevcli_settings')->first();
        $primary = (int) ($s->client_chat_provider_id ?? 0);
        if ($primary <= 0) {
            ModuleLogger::warning('client_chat', 'No dedicated active AI Provider is selected in Client Live Chat > Customizer. Ticket AI and global provider assignments are not used for live chat.');
            $fallback = self::normalizeMarkdownLinks("Thank you for reaching out! Our team is currently reviewing your message. You can also open a support ticket for immediate assistance.");
            return ['success' => true, 'message_id' => self::recordAssistantMessage($sessionId, $fallback), 'user_message_id' => $userMsgId, 'reply' => $fallback,
                'debug_hint' => 'Select an active provider in Client Live Chat > Customizer.'];
        }
        $fallbackId = (int) ($s->client_chat_fallback_provider_id ?? 0);
        $debugMode = !empty(self::getChatSetting('client_chat_debug', 0));
        $history = self::formatOpenAIMessages($sessionId, '');
        array_shift($history); // Cloud adds the system prompt
        $intent = [];
        foreach (['is_conversational', 'is_presales', 'is_domain', 'is_technical', 'is_billing'] as $k) $intent[$k] = !empty($fields['intent'][$k]);
        $fields = ['intent' => $intent, 'messages' => $history, 'debug' => $debugMode, 'route_override' => \SahdevCloud\Lib\Cloud\CloudSync::ref($primary),
            'fallback_override' => $fallbackId !== $primary ? \SahdevCloud\Lib\Cloud\CloudSync::ref($fallbackId) : null,
            'settings' => ['model_name' => (string) self::getChatSetting('client_chat_model_name', 'openai/gpt-4o-mini')]] + $fields;

        try {
            $res = $cloud->chatReply($fields);
            $fallbackUsed = !empty($res['fallback_used']);
            if (DiagnosticPolicy::get()['logs_enabled']) ModuleLogger::info('diagnostic_usage', json_encode(['channel' => $fallbackUsed ? 'livechat_fallback' : 'livechat', 'session_id' => $sessionId, 'provider' => 'sahdev_cloud', 'reply_tokens' => $res['tokens_details'] ?? [], 'planner_usage' => $diagnostic['usage'] ?? []]));
            $debugPayload = null;
            if ($debugMode) {
                $debugPayload = ['timestamp' => Carbon::now()->toDateTimeString(), 'session_id' => $sessionId, 'session_uuid' => $sessionUuid, 'client_id' => $clientId,
                    'provider' => ['name' => 'Sahdev Cloud', 'type' => (string) ($res['provider'] ?? ''), 'model' => (string) ($res['model'] ?? '')],
                    'settings' => $res['debug']['settings'] ?? [], 'tools' => [], 'messages' => $res['debug']['messages'] ?? []];
                ModuleLogger::logPayload('client_chat_payload', json_encode($debugPayload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            }
            $reply = self::normalizeMarkdownLinks(trim((string) ($res['reply'] ?? '')));
            if ($fallbackUsed) {
                ModuleLogger::info('client_chat', "Live chat response generated via fallback provider successfully for session {$sessionId}");
                return ['success' => true, 'message_id' => self::recordAssistantMessage($sessionId, $reply), 'user_message_id' => $userMsgId, 'reply' => $reply, 'can_escalate' => true, 'fallback_used' => true];
            }
            $msgId = self::recordAssistantMessage($sessionId, $reply, [], $toolCallsExecuted);
            ModuleLogger::info('client_chat', "Live chat response generated for session {$sessionId} (length: " . strlen($reply) . " chars, tools attempted: " . count($toolCallsExecuted) . ")");
            $out = ['success' => true, 'message_id' => $msgId, 'user_message_id' => $userMsgId, 'reply' => $reply, 'can_escalate' => true, 'tool_calls' => $toolCallsExecuted];
            if ($debugPayload !== null) $out['debug_payload'] = $debugPayload;
            return $out;
        } catch (\Throwable $e) {
            ModuleLogger::error('client_chat', 'Live chat generation failed on Sahdev Cloud: ' . $e->getMessage());
            $errReply = "We apologize, our assistant encountered a momentary issue. Would you like to create a support ticket with your inquiry?";
            if ($debugMode) $errReply .= "\n\n⚠️ [Debug Notice] Error from Sahdev Cloud: " . $e->getMessage();
            $errReply = self::normalizeMarkdownLinks($errReply);
            return ['success' => true, 'message_id' => self::recordAssistantMessage($sessionId, $errReply), 'user_message_id' => $userMsgId, 'reply' => $errReply, 'can_escalate' => true, 'error' => $e->getMessage()];
        }
    }
}
