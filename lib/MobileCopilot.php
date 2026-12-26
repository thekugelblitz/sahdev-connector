<?php

namespace SahdevCloud\Lib;

use WHMCS\Database\Capsule;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

/**
 * MobileCopilot
 *
 * The admin-area Copilot for the staff app: the same conversations (tblsahdevcli_chat_sessions,
 * session_type admin_copilot), the same answers (ChatService::handleAdminMessage) and the same
 * confirmed operations and rollbacks (SafeOpsService). Every read is limited to the token's admin.
 */
class MobileCopilot
{
    /** The admin's conversations, newest first, with the last message as a preview. */
    public static function sessions(int $adminId, int $limit = 50): array
    {
        ChatService::findAdminSession($adminId, null); // permission check and tables
        $rows = Capsule::table('tblsahdevcli_chat_sessions')
            ->where('session_type', 'admin_copilot')
            ->where('admin_id', $adminId)
            ->where('status', '!=', 'deleted')
            ->orderByDesc('last_message_at')
            ->orderByDesc('id')
            ->limit(max(1, min(100, $limit)))
            ->get(['id', 'session_uuid', 'title', 'last_message_at', 'created_at']);
        $out = [];
        foreach ($rows as $r) {
            $last = Capsule::table('tblsahdevcli_chat_messages')->where('session_id', (int) $r->id)
                ->whereIn('sender_type', ['user', 'assistant'])->orderByDesc('id')->value('message_text');
            $preview = trim(preg_replace('/\s+/', ' ', strip_tags(html_entity_decode((string) $last, ENT_QUOTES | ENT_HTML5, 'UTF-8'))));
            $out[] = [
                'session_uuid' => (string) $r->session_uuid,
                'title' => (string) ($r->title ?: 'Conversation'),
                'preview' => mb_substr($preview, 0, 140),
                'updated_at' => (string) ($r->last_message_at ?: $r->created_at),
            ];
        }
        return ['status' => 'success', 'sessions' => $out, 'can_send_images' => ClientAiImages::available()]; // 6.10.92: the app offers screenshots
    }

    /** One conversation's messages with their cards; action cards show their current state. */
    public static function history(int $adminId, string $sessionUuid): array
    {
        $session = ChatService::findAdminSession($adminId, $sessionUuid);
        if (!$session || ($session['status'] ?? '') === 'deleted') {
            return ['status' => 'error', 'message' => 'That conversation is gone.'];
        }
        $messages = [];
        foreach (ChatService::getSessionMessages((int) $session['id'], 200) as $m) {
            if (!in_array($m['sender_type'], ['user', 'assistant'], true)) continue;
            $cards = $m['action_card'] ?? [];
            if ($cards && !isset($cards[0])) $cards = [$cards];
            $messages[] = [
                'id' => $m['id'],
                'role' => $m['sender_type'],
                'text' => (string) $m['message_text'],
                'images' => array_values(array_filter(array_map('strval', array_column((array) ($m['images'] ?? []), 'id')))), // read with mobile_copilot_image
                'result_cards' => $m['result_cards'] ?: [],
                'action_cards' => array_map([CopilotOperationService::class, 'refresh'], $cards ?: []),
                'created_at' => (string) $m['created_at'],
            ];
        }
        return ['status' => 'success', 'session_uuid' => $sessionUuid, 'session_id' => (int) $session['id'], 'title' => (string) ($session['title'] ?? ''), 'messages' => $messages];
    }

    /** Asks Copilot; an empty session_uuid starts a new conversation. */
    public static function send(int $adminId, string $sessionUuid, string $message, array $pageContext = [], array $images = []): array
    {
        $message = trim($message);
        if ($message === '' && $images) $message = 'Screenshot attached.';
        if ($message === '') return ['status' => 'error', 'message' => 'Write a message first.'];
        $result = ChatService::handleAdminMessage($adminId, $sessionUuid, $message, $pageContext, $images);
        $ok = (bool) ($result['success'] ?? false);
        if (!$ok) $result['message'] = (string) ($result['error'] ?? 'Copilot could not answer.');
        return array_merge(['status' => $ok ? 'success' : 'error'], $result);
    }

    /** Hides a conversation from the admin's list; its records stay for the audit trail. */
    public static function delete(int $adminId, string $sessionUuid): array
    {
        $session = ChatService::findAdminSession($adminId, $sessionUuid);
        if (!$session) return ['status' => 'error', 'message' => 'That conversation is gone.'];
        Capsule::table('tblsahdevcli_chat_sessions')->where('id', (int) $session['id'])->update(['status' => 'deleted']);
        CopilotImages::remove((string) $session['session_uuid']); // the screenshots go; the text stays for the audit trail
        return ['status' => 'success'];
    }

    public static function execute(int $adminId, string $actionKey, array $params, int $sessionId, ?string $password, string $proposalId): array
    {
        if ($actionKey === '') return ['status' => 'error', 'message' => 'Missing action_key.'];
        $own = Capsule::table('tblsahdevcli_chat_sessions')->where('id', $sessionId)->where('admin_id', $adminId)->where('session_type', 'admin_copilot')->exists();
        if (!$own) return ['status' => 'error', 'message' => 'That conversation is not yours.'];
        $res = SafeOpsService::executeConfirmedOperation($actionKey, $params, $adminId, $sessionId, $password, $proposalId);
        return array_merge(['status' => ($res['success'] ?? false) ? 'success' : 'error'], $res);
    }

    public static function rollback(int $adminId, int $journalId): array
    {
        if ($journalId <= 0) return ['status' => 'error', 'message' => 'Missing journal_id.'];
        $res = SafeOpsService::rollbackOperation($journalId, $adminId);
        return array_merge(['status' => ($res['success'] ?? false) ? 'success' : 'error'], $res);
    }
}
