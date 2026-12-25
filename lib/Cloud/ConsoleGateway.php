<?php

namespace SahdevCloud\Lib\Cloud;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

use SahdevCloud\Lib\AccountTransaction;
use SahdevCloud\Lib\BotLinks;
use SahdevCloud\Lib\ChatService;
use SahdevCloud\Lib\MobileApiService;
use WHMCS\Database\Capsule;

/**
 * Signed Sahdev Cloud -> connector endpoint behind console.php: the Cloud live chat console reads and
 * writes chats that stay in WHMCS (tblsahdevcli_chat_*), through the same ChatService code as the
 * WHMCS console.
 *
 * Auth is CloudClient's scheme in reverse: X-Sahdev-Key, X-Sahdev-Timestamp, X-Sahdev-Nonce and
 * X-Sahdev-Signature = hex HMAC-SHA256(license secret, METHOD|/path|ts|nonce|hex sha256(body)).
 * Requests outside the clock window, or reusing a nonce (tblsahdevcli_cloud_nonces), are refused.
 *
 * Body: {"action": "...", "actor": {"name", "email"}, ...action fields}. The actor is the Cloud user;
 * it acts as the WHMCS admin with the same email, else the live chat admin, else the first active admin,
 * and staff messages carry the Cloud user's name.
 */
class ConsoleGateway
{
    const MAX_SKEW = 300;

    const ACTIONS = [
        'poll', 'send', 'edit_msg', 'delete_msg', 'takeover', 'release', 'dismiss_summon', 'ack_visitor',
        'canned_list', 'canned_create', 'canned_update', 'canned_delete', 'account_info', 'link_email',
        'departments', 'convert_ticket', 'close', 'reopen', 'purge_empty', 'suggest_context', 'suggest',
        // 6.9.44: the hosting changes kept in WHMCS (AccountTransaction::entries), and their Undo.
        'changes_list', 'change_undo',
        // 6.9.70: Cloud asks WHMCS to pull its settings at once after a portal save.
        'sync_settings',
        // 6.9.81: a new short-lived MCP key for one hosting account, before an undo or redo in the portal.
        'mcp_renew',
        // 6.10.9: Telegram and Discord bots (they run on Sahdev Cloud): a bot user's chat message, account link and
        // tickets (linked users only, as their own client), and a staff ticket reply from the staff bot.
        'bot_message', 'bot_link', 'bot_ticket_open', 'bot_tickets', 'bot_ticket_reply', 'ticket_reply',
        // 6.10.24: Business reports for the portal's Business page (lib/BiPage.php). The portal stores none of it.
        'bi_read', 'bi_write',
    ];

    /** Actions that need a live chat session (session_uuid). */
    const SESSION_ACTIONS = [
        'send', 'edit_msg', 'delete_msg', 'takeover', 'release', 'dismiss_summon', 'account_info', 'link_email',
        'convert_ticket', 'close', 'reopen', 'suggest_context', 'suggest',
    ];

    /** @return array{0:int,1:array} HTTP status and JSON body. */
    public static function handle(array $server, string $body, $settings = null): array
    {
        $settings = $settings ?: Capsule::table('tblsahdevcli_settings')->first();
        $headers = [
            'key' => (string) ($server['HTTP_X_SAHDEV_KEY'] ?? ''),
            'ts' => (string) ($server['HTTP_X_SAHDEV_TIMESTAMP'] ?? ''),
            'nonce' => (string) ($server['HTTP_X_SAHDEV_NONCE'] ?? ''),
            'signature' => strtolower((string) ($server['HTTP_X_SAHDEV_SIGNATURE'] ?? '')),
        ];
        $method = strtoupper((string) ($server['REQUEST_METHOD'] ?? 'GET'));
        $path = (string) parse_url((string) ($server['REQUEST_URI'] ?? '/'), PHP_URL_PATH);

        $denied = self::verify($headers, $method, $path, $body, $settings);
        if ($denied !== null) {
            return $denied;
        }

        $in = json_decode($body, true);
        $action = is_array($in) ? (string) ($in['action'] ?? '') : '';
        if (!in_array($action, self::ACTIONS, true)) {
            return self::error(400, 'bad_action', 'Unknown console action.');
        }

        try {
            list($adminId, $name) = self::actor((array) ($in['actor'] ?? []));
            $avatar = self::actorAvatar((array) ($in['actor'] ?? []));
            if ($adminId <= 0) {
                return self::error(409, 'no_admin', 'WHMCS has no active admin user to act as. Add one, or set the live chat admin in WHMCS.');
            }

            return self::dispatch($action, $in, $adminId, $name, $avatar);
        } catch (\Throwable $e) {
            return self::error(500, 'connector_error', $e->getMessage());
        }
    }

    /** null when the request is authentic and fresh, else the refusal. */
    public static function verify(array $h, string $method, string $path, string $body, $settings): ?array
    {
        if ($method !== 'POST') {
            return self::error(405, 'method_not_allowed', 'POST only.');
        }
        $ts = (string) ($h['ts'] ?? '');
        $nonce = (string) ($h['nonce'] ?? '');
        $signature = (string) ($h['signature'] ?? '');
        if (($h['key'] ?? '') === '' || !ctype_digit($ts) || !preg_match('/^[A-Za-z0-9_-]{16,64}$/', $nonce) || !preg_match('/^[a-f0-9]{64}$/', $signature)) {
            return self::error(401, 'bad_auth_headers', 'Missing or malformed X-Sahdev-* headers.');
        }
        $keyId = trim((string) ($settings->cloud_key_id ?? ''));
        $secretEnc = (string) ($settings->cloud_key_secret_encrypted ?? '');
        if ($keyId === '' || $secretEnc === '' || !function_exists('decrypt')) {
            return self::error(503, 'not_connected', 'This WHMCS is not connected to Sahdev Cloud.');
        }
        if (!hash_equals($keyId, (string) $h['key'])) {
            return self::error(401, 'unknown_key', 'This WHMCS is connected with another license key.');
        }
        if (abs(time() - (int) $ts) > self::MAX_SKEW) {
            return self::error(401, 'clock_skew', 'Request timestamp is outside the allowed window. Check the server clocks.');
        }
        $secret = (string) decrypt($secretEnc);
        if ($secret === '' || !hash_equals(hash_hmac('sha256', CloudClient::canonical($method, $path, $ts, $nonce, $body), $secret), $signature)) {
            return self::error(401, 'bad_signature', 'Request signature is invalid.');
        }
        // After the signature, so unsigned callers cannot burn nonces.
        if (!self::useNonce($nonce)) {
            return self::error(401, 'replayed_nonce', 'Nonce already used.');
        }

        return null;
    }

    /** The WHMCS admin id the Cloud user acts as, and the name staff messages show. @return array{0:int,1:string} */
    public static function actor(array $actor): array
    {
        $name = trim(mb_substr(strip_tags((string) ($actor['name'] ?? '')), 0, 120));
        $email = strtolower(trim((string) ($actor['email'] ?? '')));
        $id = 0;
        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $id = (int) Capsule::table('tbladmins')->where('email', $email)->where('disabled', 0)->value('id');
        }
        if ($id <= 0) {
            $id = (int) Capsule::table('tblsahdevcli_settings')->value('client_chat_admin_id');
            // the configured admin may have left: only an active one counts
            if ($id > 0 && !Capsule::table('tbladmins')->where('id', $id)->where('disabled', 0)->exists()) {
                $id = 0;
            }
        }
        if ($id <= 0) {
            $id = (int) Capsule::table('tbladmins')->where('disabled', 0)->orderBy('id')->value('id');
        }

        return [$id, $name !== '' ? $name : 'Support Specialist'];
    }

    /**
     * 6.10.10: the picture visitors see beside the Cloud user's chat replies (actor.avatar). Only an https address
     * of at most 500 characters is kept; anything else is ignored, so older Cloud versions send nothing.
     */
    public static function actorAvatar(array $actor): string
    {
        return \SahdevCloud\Lib\ChatAgentProfile::httpsUrl($actor['avatar'] ?? '');
    }

    private static function dispatch(string $action, array $in, int $adminId, string $name, string $avatar = ''): array
    {
        $session = null;
        if (in_array($action, self::SESSION_ACTIONS, true)) {
            $session = Capsule::table('tblsahdevcli_chat_sessions')
                ->where('session_uuid', (string) ($in['session_uuid'] ?? ''))
                ->where('session_type', 'client_livechat')
                ->first();
            if (!$session) {
                return self::error(404, 'session_not_found', 'This chat no longer exists in WHMCS.');
            }
        }
        $uuid = $session ? (string) $session->session_uuid : '';

        switch ($action) {
            case 'sync_settings':
                $sync = CloudSync::forCurrentInstall();
                if ($sync) {
                    $sync->pull(CloudSync::MIRROR);
                }

                return [200, ['status' => 'success', 'errors' => $sync ? $sync->errors() : []]];

            case 'poll':
                $since = (string) ($in['changed_since'] ?? '');
                // with_list false: only the open thread (the fast poll); the queue and alerts come with the slower one.
                $withList = !array_key_exists('with_list', $in) || !empty($in['with_list']);
                $res = ChatService::consolePoll(
                    $adminId,
                    (string) ($in['filter'] ?? 'all'),
                    trim(mb_substr((string) ($in['search'] ?? ''), 0, 120)),
                    (string) ($in['selected_uuid'] ?? ''),
                    max(0, (int) ($in['after_msg_id'] ?? 0)),
                    preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $since) ? $since : '',
                    $withList
                );
                $hb = $withList ? ChatService::adminHeartbeat($adminId) : [];
                $res['alerts'] = $withList ? [
                    'summons' => $hb['summons'] ?? [],
                    'new_visitors' => $hb['new_visitors'] ?? [],
                    'new_messages' => $hb['new_messages'] ?? [],
                ] : null;
                $res['actor_admin_id'] = $adminId;
                $res['admin_url'] = self::adminUrl();

                return [200, $res];

            case 'send':
                return self::result(ChatService::recordStaffMessage($uuid, $adminId, (string) ($in['message'] ?? ''), $name, null, $avatar));

            case 'edit_msg':
            case 'delete_msg':
                $messageId = (int) ($in['message_id'] ?? 0);
                $msg = Capsule::table('tblsahdevcli_chat_messages')->where('id', $messageId)->first();
                // Only staff messages of this chat; ChatService itself does not check.
                if (!$msg || (int) $msg->session_id !== (int) $session->id || $msg->sender_type !== 'staff') {
                    return self::error(404, 'message_not_found', 'Only staff messages of this chat can be changed.');
                }
                $notify = !empty($in['notify_client']);

                return self::result($action === 'edit_msg'
                    ? ChatService::editStaffMessage($messageId, $adminId, (string) ($in['message'] ?? ''), $notify)
                    : ChatService::deleteStaffMessage($messageId, $adminId, $notify));

            case 'takeover':
                return self::result(ChatService::claimTakeover($uuid, $adminId, max(0, min(120, (int) ($in['timeout_mins'] ?? 0))), $name, null, $avatar));

            case 'release':
                return self::result(ChatService::releaseTakeover($uuid, $adminId, $name));

            case 'dismiss_summon':
                return self::result(ChatService::dismissSummon($uuid, $adminId));

            case 'ack_visitor':
                $q = Capsule::table('tblsahdevcli_chat_sessions')->where('session_type', 'client_livechat')->where('new_visitor_alerted', 0);
                if (!empty($in['session_uuid'])) {
                    $q->where('session_uuid', (string) $in['session_uuid']);
                }
                $q->update(['new_visitor_alerted' => 1]);

                return [200, ['status' => 'success', 'acknowledged' => true]];

            case 'canned_list':
                return self::result(MobileApiService::getCannedResponses());

            case 'canned_create':
                return self::result(MobileApiService::createCannedResponse($adminId, (string) ($in['title'] ?? ''), (string) ($in['shortcut'] ?? ''), (string) ($in['content'] ?? ''), (string) ($in['category'] ?? 'General')));

            case 'canned_update':
                return self::result(MobileApiService::updateCannedResponse((int) ($in['id'] ?? 0), (string) ($in['title'] ?? ''), (string) ($in['shortcut'] ?? ''), (string) ($in['content'] ?? ''), (string) ($in['category'] ?? 'General')));

            case 'canned_delete':
                return self::result(MobileApiService::deleteCannedResponse((int) ($in['id'] ?? 0)));

            case 'account_info':
                return [200, ['status' => 'success', 'admin_url' => self::adminUrl()] + ChatService::getVisitorAccountDetails(null, null, (int) $session->id)];

            case 'link_email':
                return self::result(ChatService::linkVisitorEmail($uuid, (string) ($in['email'] ?? '')));

            case 'departments':
                $rows = Capsule::table('tblticketdepartments')->orderBy('order')->get(['id', 'name', 'hidden']);
                $list = [];
                foreach ($rows as $d) {
                    // hidden (6.10.9): staff-only departments, which the customer bot does not offer.
                    $list[] = ['id' => (int) $d->id, 'name' => (string) $d->name, 'hidden' => !empty($d->hidden)];
                }

                return [200, ['status' => 'success', 'departments' => $list]];

            case 'convert_ticket':
                return self::result(ChatService::convertChatToTicket($uuid, $adminId, [
                    'subject' => (string) ($in['subject'] ?? ''),
                    'dept_id' => (int) ($in['dept_id'] ?? 0),
                    'priority' => (string) ($in['priority'] ?? 'Medium'),
                    'client_name' => (string) ($in['client_name'] ?? ''),
                    'client_email' => (string) ($in['client_email'] ?? ''),
                ]));

            case 'close':
            case 'reopen':
                // As the WHMCS Live Chat sessions tab (close_chat_session / reopen_chat_session).
                Capsule::table('tblsahdevcli_chat_sessions')->where('id', $session->id)->update([
                    'status' => $action === 'close' ? 'closed' : 'active',
                    'updated_at' => date('Y-m-d H:i:s'),
                ]);

                return [200, ['status' => 'success', 'message' => $action === 'close' ? 'Chat closed.' : 'Chat reopened.']];

            case 'purge_empty':
                $ids = Capsule::table('tblsahdevcli_chat_sessions')
                    ->where('session_type', 'client_livechat')
                    ->whereNotExists(function ($q) {
                        $q->select(Capsule::raw(1))
                          ->from('tblsahdevcli_chat_messages')
                          ->whereRaw('tblsahdevcli_chat_messages.session_id = tblsahdevcli_chat_sessions.id');
                    })
                    ->pluck('id');
                $ids = is_array($ids) ? $ids : $ids->all();
                $n = $ids ? Capsule::table('tblsahdevcli_chat_sessions')->whereIn('id', $ids)->delete() : 0;

                return [200, ['status' => 'success', 'deleted' => (int) $n, 'message' => "Purged {$n} abandoned sessions with 0 messages."]];

            case 'suggest_context':
                return self::result(ChatService::suggestContext((int) $session->id));

            case 'suggest':
                return self::result(ChatService::suggestCoPilotReply((int) $session->id, $adminId));

            case 'changes_list':
                $filter = (array) ($in['filter'] ?? []);
                $list = AccountTransaction::entries(['site' => (string) ($filter['site'] ?? ''), 'client_id' => (int) ($filter['client_id'] ?? 0),
                    'state' => (string) ($filter['state'] ?? ''), 'page' => (int) ($in['page'] ?? 1), 'per_page' => (int) ($in['per_page'] ?? 20)]);

                return [200, ['status' => 'success', 'ok' => true] + $list];

            case 'bi_read':
            case 'bi_write':
                require_once dirname(__DIR__) . '/BiPage.php';
                $op = (string) ($in['op'] ?? '');
                if (!in_array($op, $action === 'bi_read' ? \SahdevCloud\Lib\BiPage::READS : \SahdevCloud\Lib\BiPage::WRITES, true)) {
                    return self::error(400, 'bad_request', 'Unknown business operation.');
                }
                $answer = \SahdevCloud\Lib\BiPage::op($op, $in, $adminId);
                if ($op === 'catalog' && ($answer['status'] ?? '') === 'success') {
                    // Links in the answers are relative to the WHMCS admin area: the portal puts this in front.
                    $answer['admin_url'] = self::adminUrl();
                }

                return [200, $answer + ['ok' => ($answer['status'] ?? '') === 'success']];

            case 'mcp_renew':
                // A new key reaches a customer's account: only a WHMCS admin with the Cloud user's own email whose role
                // may use that server, as for an undo.
                $email = strtolower(trim((string) ($in['actor']['email'] ?? '')));
                $own = $email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)
                    ? (int) Capsule::table('tbladmins')->where('email', $email)->where('disabled', 0)->value('id') : 0;
                if ($own <= 0) {
                    return [200, ['status' => 'error', 'code' => 'no_admin', 'message' => 'Renewing the key needs a WHMCS admin with the same email as your Sahdev Cloud login.']];
                }
                try {
                    $id = \SahdevCloud\Lib\McpBinding::connection((int) ($in['service_id'] ?? 0), $own, false, (string) ($in['cp_user'] ?? ''), null, true); // the portal undoes or redoes a change
                } catch (\Throwable $e) {
                    return [200, ['status' => 'error', 'code' => 'not_renewed', 'message' => mb_strimwidth($e->getMessage(), 0, 300, '…')]];
                }

                return [200, ['status' => 'success', 'connection_id' => $id]];
            case 'change_undo':
                // An undo changes a customer's site: only a WHMCS admin with the Cloud user's own email, never a fallback admin.
                $email = strtolower(trim((string) ($in['actor']['email'] ?? '')));
                $own = $email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)
                    ? (int) Capsule::table('tbladmins')->where('email', $email)->where('disabled', 0)->value('id') : 0;
                if ($own <= 0) {
                    return [200, ['status' => 'error', 'ok' => false, 'code' => 'no_admin',
                        'message' => 'Undo needs a WHMCS admin with the same email as your Sahdev Cloud login.']];
                }
                $r = AccountTransaction::undoAs(['admin_id' => $own, 'via' => 'cloud', 'cloud_name' => $name], (int) ($in['op_id'] ?? 0));

                return [200, ['status' => !empty($r['ok']) ? 'success' : 'error', 'ok' => !empty($r['ok']), 'message' => (string) $r['message'], 'entry' => $r['entry'] ?? null]];

            case 'bot_message':
                return BotLinks::message($in);

            case 'bot_link':
                return BotLinks::link($in);

            case 'bot_ticket_open':
            case 'bot_tickets':
            case 'bot_ticket_reply':
                return BotLinks::ticketAction($action, $in, (string) Capsule::table('tbladmins')->where('id', $adminId)->value('username'));

            case 'ticket_reply':
                // Staff bot: a reply typed in Telegram or Discord, as the WHMCS admin of the Cloud user (Cloud lets only linked staff send it).
                $ticketId = (int) ($in['ticket_id'] ?? 0);
                $message = trim((string) ($in['message'] ?? ''));
                if ($ticketId <= 0 || $message === '' || !Capsule::table('tbltickets')->where('id', $ticketId)->exists()) {
                    return self::error(422, 'bad_ticket_reply', 'A ticket_id of an existing ticket and a message are needed.');
                }
                $username = (string) Capsule::table('tbladmins')->where('id', $adminId)->value('username');
                $r = localAPI('AddTicketReply', ['ticketid' => $ticketId, 'message' => mb_substr($message, 0, 20000), 'adminusername' => $name, 'markdown' => true], $username);

                return [200, ($r['result'] ?? '') === 'success'
                    ? ['status' => 'success', 'ticket_id' => $ticketId]
                    : ['status' => 'error', 'code' => 'not_sent', 'message' => (string) ($r['message'] ?? 'The reply was not sent.')]];
        }

        return self::error(400, 'bad_action', 'Unknown console action.');
    }

    /** WHMCS admin area URL, for client, ticket and service links in Cloud. */
    public static function adminUrl(): string
    {
        $folder = 'admin';
        try {
            if (class_exists('\App') && method_exists('\App', 'get_admin_folder_name')) {
                $folder = (string) \App::get_admin_folder_name();
            } elseif (!empty($GLOBALS['customadminpath'])) {
                $folder = (string) $GLOBALS['customadminpath'];
            }
        } catch (\Throwable $e) {
            // Default admin folder.
        }

        return rtrim(CloudClient::systemUrl(), '/') . '/' . trim($folder, '/') . '/';
    }

    private static function useNonce(string $nonce): bool
    {
        try {
            if (Capsule::table('tblsahdevcli_cloud_nonces')->where('nonce', $nonce)->exists()) {
                return false;
            }
            Capsule::table('tblsahdevcli_cloud_nonces')->insert(['nonce' => $nonce, 'created_at' => time()]);
            if (random_int(1, 50) === 1) {
                Capsule::table('tblsahdevcli_cloud_nonces')->where('created_at', '<', time() - 2 * self::MAX_SKEW)->delete();
            }

            return true;
        } catch (\Throwable $e) {
            // Missing table, or the unique index caught a concurrent replay: refuse.
            return false;
        }
    }

    /** ChatService ({success, error}) and MobileApiService ({status, message}) results as console JSON. */
    private static function result(array $res): array
    {
        $ok = !empty($res['success']) || ($res['status'] ?? '') === 'success';
        if (!$ok) {
            return [200, ['status' => 'error', 'message' => (string) ($res['error'] ?? $res['message'] ?? 'The request failed in WHMCS.')] + $res];
        }

        return [200, ['status' => 'success'] + $res];
    }

    private static function error(int $status, string $code, string $message): array
    {
        return [$status, ['status' => 'error', 'code' => $code, 'message' => $message]];
    }
}
