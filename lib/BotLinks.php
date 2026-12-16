<?php

namespace SahdevCloud\Lib;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

use WHMCS\Database\Capsule;

/**
 * 6.10.9: the WHMCS side of the Telegram and Discord customer bot (the bots themselves run on Sahdev Cloud).
 *
 * - Anyone may chat: a bot user gets a live chat (client_livechat) of their own, keyed by a visitor token
 *   made from the channel and their Telegram/Discord user id, with metadata channel + external_user_id.
 * - Tickets need a linked account: the client takes a one-time code from the client area (page=bots, 15 minutes,
 *   single use) and sends it to the bot; the link (client_id <-> channel user) is kept in tblsahdevcli_bot_links.
 * - Staff replies to bot chats and ticket replies go back through BotNotify::reply().
 *
 * The gateway handlers return [HTTP status, body] like ConsoleGateway.
 */
final class BotLinks
{
    const LINKS = 'tblsahdevcli_bot_links';
    const CODES = 'tblsahdevcli_bot_link_codes';
    const CHANNELS = ['telegram', 'discord'];
    const CODE_TTL = 900;
    const CODE_CHARS = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    public static function ensureSchema(): void
    {
        try {
            $schema = Capsule::schema();
            if (!$schema->hasTable(self::LINKS)) {
                $schema->create(self::LINKS, function ($t) {
                    $t->engine = 'InnoDB';
                    $t->charset = 'utf8mb4';
                    $t->collation = 'utf8mb4_unicode_ci';
                    $t->increments('id');
                    $t->integer('client_id')->unsigned()->index();
                    $t->string('channel', 16);
                    $t->string('external_user_id', 64);
                    $t->string('external_name', 120)->default('');
                    $t->integer('created_at')->unsigned()->default(0);
                    $t->unique(['channel', 'external_user_id']);
                });
            }
            if (!$schema->hasTable(self::CODES)) {
                $schema->create(self::CODES, function ($t) {
                    $t->engine = 'InnoDB';
                    $t->increments('id');
                    $t->integer('client_id')->unsigned()->index();
                    // sha256 of the code: a database read does not reveal a usable code.
                    $t->string('code_hash', 64)->unique();
                    $t->integer('expires_at')->unsigned()->index();
                });
            }
        } catch (\Throwable $e) {
            // Linking stays unavailable until the tables exist; chat still works.
        }
    }

    // ── Codes and links ─────────────────────────────────────────────────────

    /** A new one-time code for this client (replaces the client's unused ones), shown as XXXX-XXXX. */
    public static function issueCode(int $clientId): string
    {
        self::ensureSchema();
        Capsule::table(self::CODES)->where('client_id', $clientId)->delete();
        Capsule::table(self::CODES)->where('expires_at', '<', time())->delete();
        $code = '';
        for ($i = 0; $i < 8; $i++) {
            $code .= self::CODE_CHARS[random_int(0, strlen(self::CODE_CHARS) - 1)];
        }
        Capsule::table(self::CODES)->insert([
            'client_id' => $clientId,
            'code_hash' => hash('sha256', $code), 'expires_at' => time() + self::CODE_TTL,
        ]);

        return substr($code, 0, 4) . '-' . substr($code, 4);
    }

    /** Uses a code once: the client id it was made for, or 0 (wrong, used or expired). */
    public static function redeem(string $code): int
    {
        $code = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $code));
        if (strlen($code) !== 8) {
            return 0;
        }
        $row = Capsule::table(self::CODES)->where('code_hash', hash('sha256', $code))->first();
        if (!$row || (int) $row->expires_at < time()) {
            return 0;
        }
        // Delete first and count: two requests with the same code cannot both win.
        $n = Capsule::table(self::CODES)->where('id', (int) $row->id)->delete();

        return $n === 1 ? (int) $row->client_id : 0;
    }

    /** The client linked to this bot user, or 0. */
    public static function clientFor(string $channel, string $externalId): int
    {
        try {
            return (int) Capsule::table(self::LINKS)->where('channel', $channel)->where('external_user_id', $externalId)->value('client_id');
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /** @return object[] the client's linked bot accounts */
    public static function linksFor(int $clientId): array
    {
        try {
            $rows = Capsule::table(self::LINKS)->where('client_id', $clientId)->orderBy('id')->get();

            return is_array($rows) ? $rows : $rows->all();
        } catch (\Throwable $e) {
            return [];
        }
    }

    public static function unlink(int $clientId, int $linkId): bool
    {
        return Capsule::table(self::LINKS)->where('client_id', $clientId)->where('id', $linkId)->delete() > 0;
    }

    /** The chat visitor token of a bot user (visitor_token is 64 chars; external ids are not secrets). */
    public static function visitorToken(string $channel, string $externalId): string
    {
        return 'bot_' . substr(hash('sha256', $channel . ':' . $externalId), 0, 48);
    }

    /** Client area page (index.php?m=sahdevcloud&page=bots): a one-time link code and the linked accounts. */
    public static function clientarea(): array
    {
        return [
            'pagetitle' => 'Telegram & Discord',
            'breadcrumb' => ['index.php?m=sahdevcloud&page=bots' => 'Telegram & Discord'],
            'templatefile' => 'templates/account',
            'requirelogin' => true,
            'forcessl' => true,
            'vars' => ['sahdev_html' => self::page($_POST, ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST')],
        ];
    }

    public static function page(array $post, bool $isPost): string
    {
        $e = function ($s) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); };
        $card = function ($body) { return '<div class="card panel panel-default"><div class="card-body panel-body">' . $body . '</div></div>'; };
        $who = AccountProposals::who();
        if (!$who) {
            return $card('<div class="alert alert-info">Please log in to your client area.</div>');
        }
        // An admin logged in as the client must not link their own chat account to the client's tickets.
        if (!empty($who['masquerade']) || !self::mayLink($who)) {
            return $card('<div class="alert alert-info">Only the account owner, or a user allowed to see tickets, can link Telegram or Discord.</div>');
        }
        self::ensureSchema();
        $token = function_exists('generate_token') ? (string) generate_token('plain') : '';
        $form = function ($op, $inner) use ($e, $token) {
            return '<form method="post" action="index.php?m=sahdevcloud&amp;page=bots" style="display:inline"><input type="hidden" name="token" value="' . $e($token) . '">'
                . '<input type="hidden" name="bot_op" value="' . $e($op) . '">' . $inner . '</form>';
        };
        $flash = '';
        $code = '';
        if ($isPost) {
            if (!function_exists('check_token')) {
                return $card('<div class="alert alert-danger">This form has expired. Please open the page again.</div>');
            }
            check_token('WHMCS.default'); // stops the request when the token is wrong
            $op = (string) ($post['bot_op'] ?? '');
            if ($op === 'code') {
                $code = self::issueCode((int) $who['client_id']);
            } elseif ($op === 'unlink' && self::unlink((int) $who['client_id'], (int) ($post['link_id'] ?? 0))) {
                $flash = '<div class="alert alert-success">The account was unlinked. It can no longer see or answer your tickets.</div>';
            }
        }

        $html = $flash . '<p>Chat with us on Telegram or Discord. To see and answer your tickets there too, link your account: take a code here and send it to our bot as <code>/link CODE</code>.</p>';
        if ($code !== '') {
            $html .= '<div class="alert alert-info"><div>Your code (works once, for 15 minutes):</div>'
                . '<div style="font-size:2em;font-weight:600;letter-spacing:.15em;font-family:monospace">' . $e($code) . '</div>'
                . '<div>Send <code>/link ' . $e($code) . '</code> to our bot. Do not share this code: whoever sends it can read and answer your tickets.</div></div>';
        } else {
            $html .= $form('code', '<button type="submit" class="btn btn-primary">Get a link code</button>');
        }
        $links = self::linksFor((int) $who['client_id']);
        $html .= '<h3 style="font-size:1.1em;margin-top:24px">Linked accounts</h3>';
        if (!$links) {
            $html .= '<p class="text-muted">None yet.</p>';
        } else {
            $html .= '<ul class="list-unstyled">';
            foreach ($links as $l) {
                $html .= '<li style="margin-bottom:8px">' . $e(ucfirst((string) $l->channel)) . ($l->external_name !== '' ? ': ' . $e($l->external_name) : '')
                    . ' <span class="text-muted">(since ' . $e(date('Y-m-d', (int) $l->created_at)) . ')</span> '
                    . $form('unlink', '<input type="hidden" name="link_id" value="' . (int) $l->id . '"><button type="submit" class="btn btn-default btn-sm">Unlink</button>') . '</li>';
            }
            $html .= '</ul>';
        }

        return $card($html);
    }

    /** The account owner, or a user of the client with the tickets permission. */
    private static function mayLink(array $who): bool
    {
        if (!empty($who['owner'])) {
            return true;
        }
        $perms = (string) Capsule::table('tblusers_clients')->where('auth_user_id', (int) $who['user_id'])->where('client_id', (int) $who['client_id'])->value('permissions');

        return in_array('tickets', array_map('trim', explode(',', $perms)), true);
    }

    // ── Console gateway actions (Cloud -> WHMCS) ────────────────────────────

    /** @return array{0:string,1:string}|null [channel, external user id] when both are valid */
    private static function who(array $in): ?array
    {
        $channel = (string) ($in['channel'] ?? '');
        $ext = (string) ($in['external_user_id'] ?? '');

        return in_array($channel, self::CHANNELS, true) && preg_match('/^[A-Za-z0-9_:-]{1,64}$/', $ext) ? [$channel, $ext] : null;
    }

    private static function badUser(): array
    {
        return self::error(422, 'bad_bot_user', 'channel must be telegram or discord, with an external_user_id.');
    }

    /** bot_message: a bot user's chat message; returns the replies written since (AI, staff, system). */
    public static function message(array $in): array
    {
        $who = self::who($in);
        if (!$who) {
            return self::badUser();
        }
        list($channel, $ext) = $who;
        $text = trim((string) ($in['text'] ?? ''));
        if ($text === '') {
            return self::error(422, 'empty_message', 'Message cannot be empty.');
        }
        $token = self::visitorToken($channel, $ext);
        $rl = ChatService::checkRateLimit('bot_msg_' . md5($token), 'message', 10, 60);
        if (empty($rl['allowed'])) {
            return [200, ['status' => 'error', 'code' => 'rate_limited', 'retry_after' => (int) ($rl['retry_after'] ?? 60),
                'message' => 'You are sending messages too quickly. Please wait a moment.']];
        }

        self::ensureSchema();
        SchemaManager::ensureChatSessionsTable();
        $clientId = self::clientFor($channel, $ext);
        $session = Capsule::table('tblsahdevcli_chat_sessions')
            ->where('visitor_token', $token)->where('session_type', 'client_livechat')
            ->whereIn('status', ['active', 'taken_over'])->orderBy('id', 'desc')->first();
        if (!$session) {
            // As a guest, so a linked client's open website chat is not picked; the client id is set below.
            $name = trim(mb_substr(strip_tags((string) ($in['name'] ?? '')), 0, 120));
            $session = (object) ChatService::getOrCreateClientSession($token, null, [
                'name' => $name !== '' ? $name : ucfirst($channel) . ' user',
                'channel' => $channel, 'external_user_id' => $ext,
                'source_domain' => $channel, 'page_url' => '',
            ]);
        }
        if ((int) $session->client_id !== $clientId) {
            // Linked or unlinked since the chat began: the chat follows the bot user's current account.
            Capsule::table('tblsahdevcli_chat_sessions')->where('id', (int) $session->id)->update(['client_id' => $clientId]);
        }

        $res = ChatService::handleClientMessage($token, $text, $clientId ?: null, (string) $session->session_uuid, (string) ($in['request_id'] ?? ''));
        if (empty($res['success'])) {
            return [200, ['status' => 'error', 'code' => 'not_sent', 'message' => (string) ($res['error'] ?? 'The message was not sent.')]];
        }

        $messages = [];
        $after = (int) ($res['user_message_id'] ?? 0);
        if ($after > 0) {
            $rows = Capsule::table('tblsahdevcli_chat_messages')->where('session_id', (int) $session->id)->where('id', '>', $after)
                ->whereIn('sender_type', ['assistant', 'staff', 'system'])->orderBy('id')->get();
            foreach ($rows as $m) {
                $messages[] = ['id' => (int) $m->id, 'sender_type' => (string) $m->sender_type, 'sender_name' => (string) ($m->sender_name ?? ''),
                    'text' => ChatService::safeDisplayText((string) $m->message_text)];
            }
        }
        // Some answers are not stored as messages (waiting for staff). With staff in the chat nothing is said:
        // their replies arrive through bots/send.
        $note = (string) ($res['reply'] ?? '');
        if (!$messages && $note !== '') {
            $messages[] = ['id' => 0, 'sender_type' => 'system', 'sender_name' => '', 'text' => ChatService::safeDisplayText($note)];
        }

        return [200, ['status' => 'success', 'session_uuid' => (string) $session->session_uuid, 'linked' => $clientId > 0,
            'is_takeover' => !empty($res['is_takeover']), 'messages' => $messages]];
    }

    /** bot_link: a client's one-time code links this bot user to their account. */
    public static function link(array $in): array
    {
        $who = self::who($in);
        if (!$who) {
            return self::badUser();
        }
        list($channel, $ext) = $who;
        // 5 tries per bot user in 15 minutes: codes cannot be guessed through the bot.
        $rl = ChatService::checkRateLimit('bot_link_' . md5($channel . ':' . $ext), 'bot_link', 5, self::CODE_TTL);
        if (empty($rl['allowed'])) {
            return [200, ['status' => 'error', 'code' => 'rate_limited', 'retry_after' => (int) ($rl['retry_after'] ?? 900),
                'message' => 'Too many tries. Please wait a few minutes and take a new code from the client area.']];
        }
        self::ensureSchema();
        $clientId = self::redeem((string) ($in['code'] ?? ''));
        if ($clientId <= 0) {
            return [200, ['status' => 'error', 'code' => 'bad_code', 'message' => 'This code is wrong, used or expired. Take a new one from the client area.']];
        }
        Capsule::table(self::LINKS)->where('channel', $channel)->where('external_user_id', $ext)->delete();
        Capsule::table(self::LINKS)->insert([
            'client_id' => $clientId, 'channel' => $channel, 'external_user_id' => $ext,
            'external_name' => trim(mb_substr(strip_tags((string) ($in['name'] ?? '')), 0, 120)), 'created_at' => time(),
        ]);
        $client = Capsule::table('tblclients')->where('id', $clientId)->first(['firstname', 'companyname']);

        return [200, ['status' => 'success', 'linked' => true,
            'client_name' => $client ? trim((string) ($client->firstname ?: $client->companyname)) : '']];
    }

    /** bot_ticket_open / bot_tickets / bot_ticket_reply: only for a linked bot user, always as their own client. */
    public static function ticketAction(string $action, array $in, string $adminUsername): array
    {
        $who = self::who($in);
        if (!$who) {
            return self::badUser();
        }
        $clientId = self::clientFor($who[0], $who[1]);
        if ($clientId <= 0) {
            $url = rtrim(ChatService::getWhmcsSystemUrl(), '/') . '/index.php?m=sahdevcloud&page=bots';

            return [200, ['status' => 'error', 'code' => 'not_linked', 'link_url' => $url,
                'message' => 'Link your account first: take a code at ' . $url . ' and send /link CODE here.']];
        }
        if ($action === 'bot_tickets') {
            $r = localAPI('GetTickets', ['clientid' => $clientId, 'status' => 'All Active Tickets', 'limitnum' => 10], $adminUsername);
            $list = [];
            foreach ((array) ($r['tickets']['ticket'] ?? []) as $t) {
                $list[] = ['ticket_id' => (int) ($t['id'] ?? 0), 'tid' => (string) ($t['tid'] ?? ''), 'subject' => (string) ($t['subject'] ?? ''),
                    'status' => (string) ($t['status'] ?? ''), 'last_reply' => (string) ($t['lastreply'] ?? '')];
            }

            return [200, ['status' => 'success', 'tickets' => $list]];
        }

        $message = trim((string) ($in['message'] ?? ($in['text'] ?? '')));
        if ($message === '') {
            return self::error(422, 'empty_message', 'Message cannot be empty.');
        }
        $message = mb_substr($message, 0, 20000);
        if ($action === 'bot_ticket_open') {
            $subject = trim(mb_substr(strip_tags((string) ($in['subject'] ?? '')), 0, 200));
            $deptQuery = Capsule::table('tblticketdepartments')->where('hidden', '');
            $deptId = (int) ($in['dept_id'] ?? 0);
            $dept = $deptId > 0 ? $deptQuery->where('id', $deptId)->first(['id']) : $deptQuery->orderBy('order')->first(['id']);
            if (!$dept) {
                return self::error(422, 'bad_department', 'Pick one of the support departments.');
            }
            $r = localAPI('OpenTicket', ['clientid' => $clientId, 'deptid' => (int) $dept->id, 'subject' => $subject !== '' ? $subject : mb_substr($message, 0, 60),
                'message' => $message, 'priority' => 'Medium', 'markdown' => true], $adminUsername);
            if (($r['result'] ?? '') !== 'success') {
                return [200, ['status' => 'error', 'code' => 'not_opened', 'message' => (string) ($r['message'] ?? 'The ticket was not opened.')]];
            }

            return [200, ['status' => 'success', 'ticket_id' => (int) ($r['id'] ?? 0), 'tid' => (string) ($r['tid'] ?? '')]];
        }

        // bot_ticket_reply: only on the linked client's own ticket.
        $ticketId = (int) ($in['ticket_id'] ?? 0);
        $owner = $ticketId > 0 ? (int) Capsule::table('tbltickets')->where('id', $ticketId)->value('userid') : 0;
        if ($owner <= 0 || $owner !== $clientId) {
            return self::error(404, 'ticket_not_found', 'This ticket is not on your account.');
        }
        $r = localAPI('AddTicketReply', ['ticketid' => $ticketId, 'clientid' => $clientId, 'message' => $message, 'markdown' => true], $adminUsername);
        if (($r['result'] ?? '') !== 'success') {
            return [200, ['status' => 'error', 'code' => 'not_sent', 'message' => (string) ($r['message'] ?? 'The reply was not sent.')]];
        }

        return [200, ['status' => 'success', 'ticket_id' => $ticketId]];
    }

    // ── WHMCS -> bot user ───────────────────────────────────────────────────

    /** A staff message on a chat: sent to the bot user when the chat came from a bot. $session: chat session row. */
    public static function pushChat($session, string $text, string $sender): void
    {
        try {
            $session = (object) $session;
            $meta = json_decode((string) ($session->metadata_json ?? ''), true);
            if (!is_array($meta) || !in_array((string) ($meta['channel'] ?? ''), self::CHANNELS, true) || (string) ($meta['external_user_id'] ?? '') === '') {
                return;
            }
            BotNotify::reply(['channel' => (string) $meta['channel'], 'external_user_id' => (string) $meta['external_user_id'],
                'session_uuid' => (string) ($session->session_uuid ?? ''), 'sender_name' => $sender, 'text' => ChatService::safeDisplayText($text)]);
        } catch (\Throwable $e) {
            // Never break a staff reply.
        }
    }

    /** Hook TicketAdminReply: the reply goes to every bot account linked to the ticket's client. */
    public static function pushTicketReply(array $vars): void
    {
        try {
            $ticketId = (int) ($vars['ticketid'] ?? 0);
            $ticket = $ticketId > 0 ? Capsule::table('tbltickets')->where('id', $ticketId)->first(['userid', 'tid', 'title']) : null;
            if (!$ticket || (int) $ticket->userid <= 0 || !Capsule::schema()->hasTable(self::LINKS)) {
                return;
            }
            $text = trim(html_entity_decode(strip_tags((string) ($vars['message'] ?? '')), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            foreach (self::linksFor((int) $ticket->userid) as $link) {
                BotNotify::reply(['channel' => (string) $link->channel, 'external_user_id' => (string) $link->external_user_id,
                    'ticket_id' => $ticketId, 'tid' => (string) $ticket->tid, 'subject' => (string) $ticket->title,
                    'sender_name' => (string) ($vars['admin'] ?? ''), 'text' => $text]);
            }
        } catch (\Throwable $e) {
            // Never break a ticket reply.
        }
    }

    private static function error(int $status, string $code, string $message): array
    {
        return [$status, ['status' => 'error', 'code' => $code, 'message' => $message]];
    }
}
