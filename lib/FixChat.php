<?php
namespace SahdevCloud\Lib;

use WHMCS\Database\Capsule;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

/**
 * 6.9.44: the fix chat. Staff (Site fixes, the staff app) type a site or a problem; Sahdev looks inside the account
 * that holds the site and answers with what it found and with fix cards from its safe list (AccountFixes::survey()).
 * Apply, Ask the customer and Undo go through the same change engine and are recorded like every other change, with
 * the admin's name. The live chat gets the same cards for a logged-in client, approved with the client's PIN
 * (clientCards(), ChatService::fixAction()).
 *
 * Nothing here makes up a change: a card is one of survey()'s offers, kept on the server. A button sends only the
 * card's key (staff) or the proposal and its nonce (client); what runs is read back from the stored card.
 */
final class FixChat
{
    const CHATS = 'tblsahdevcli_fix_chats';
    const MESSAGES = 'tblsahdevcli_fix_chat_messages';

    /** Seconds for the account looks of one turn (the survey has its own limit). */
    const LOOK_SECONDS = 10;

    const MAX_TEXT = 2000;

    /** At most this many fix cards in one live chat answer. */
    const CLIENT_CARDS = 2;

    /** Test seam: function (string $title, string $body, array $data): void instead of the staff app push. */
    public static $push = null;

    public static function ensureSchema(): void
    {
        try {
            $schema = Capsule::schema();
            if (!$schema->hasTable(self::CHATS)) {
                $schema->create(self::CHATS, function ($t) {
                    $t->engine = 'InnoDB';
                    $t->increments('id');
                    $t->string('uuid', 36)->unique();
                    $t->integer('admin_id')->unsigned()->default(0)->index();
                    $t->string('domain', 255)->default('');
                    $t->string('path', 255)->default('/');
                    $t->integer('client_id')->unsigned()->default(0);
                    $t->integer('ticket_id')->unsigned()->default(0);
                    $t->string('ticket_tid', 32)->default('');
                    $t->integer('created_at')->unsigned()->default(0);
                    $t->integer('updated_at')->unsigned()->default(0);
                });
            }
            // 6.9.56: the client live chat this chat's offers also go to.
            if ($schema->hasTable(self::CHATS) && !$schema->hasColumn(self::CHATS, 'livechat_uuid')) {
                $schema->table(self::CHATS, function ($t) {
                    $t->string('livechat_uuid', 64)->default('');
                });
            }
            if (!$schema->hasTable(self::MESSAGES)) {
                $schema->create(self::MESSAGES, function ($t) {
                    $t->engine = 'InnoDB';
                    $t->increments('id');
                    $t->integer('chat_id')->unsigned()->index();
                    $t->string('role', 12)->default('sahdev');
                    $t->string('name', 128)->default('');
                    $t->text('text')->nullable();
                    $t->mediumText('cards_json')->nullable();
                    $t->integer('created_at')->unsigned()->default(0);
                });
            }
        } catch (\Throwable $e) {
            // Without the tables the chat says so; nothing else depends on them.
        }
    }

    /** The chat by its code, else the admin's newest one, else a new one. */
    public static function open(int $adminId, string $uuid = '', bool $new = false)
    {
        self::ensureSchema();
        if ($uuid !== '') {
            return preg_match('/^[a-f0-9-]{36}$/D', $uuid) ? Capsule::table(self::CHATS)->where('uuid', $uuid)->first() : null;
        }
        if (!$new) {
            $chat = Capsule::table(self::CHATS)->where('admin_id', $adminId)->orderBy('id', 'desc')->first();
            if ($chat) {
                return $chat;
            }
        }
        $now = AccountProposals::now();
        $id = (int) Capsule::table(self::CHATS)->insertGetId(['uuid' => self::uuid(), 'admin_id' => $adminId, 'domain' => '', 'path' => '/',
            'client_id' => 0, 'ticket_id' => 0, 'ticket_tid' => '', 'created_at' => $now, 'updated_at' => $now]);

        return Capsule::table(self::CHATS)->where('id', $id)->first();
    }

    /** The admin's newest chats, for the list beside the chat. */
    public static function chats(int $limit = 15): array
    {
        self::ensureSchema();
        $out = [];
        foreach (Capsule::table(self::CHATS)->orderBy('updated_at', 'desc')->limit($limit)->get() as $c) {
            $out[] = ['uuid' => (string) $c->uuid, 'domain' => (string) $c->domain, 'ticket' => (string) $c->ticket_tid, 'admin' => AccountProposals::adminActor((int) $c->admin_id),
                'at' => (int) $c->updated_at];
        }

        return $out;
    }

    /**
     * One message from staff and Sahdev's answer.
     *
     * @param array $actor admin_id, via (fix_chat or app)
     * @return array{ok:bool,message:string,chat_uuid:string,messages:array}
     */
    public static function send(array $actor, string $uuid, string $text, string $ticket = ''): array
    {
        $adminId = (int) ($actor['admin_id'] ?? 0);
        $chat = self::open($adminId, $uuid);
        if (!$chat) {
            return ['ok' => false, 'message' => 'There is no such chat.', 'chat_uuid' => '', 'messages' => []];
        }
        $text = trim(mb_substr(str_replace("\0", '', $text), 0, self::MAX_TEXT));
        if ($text === '') {
            return ['ok' => false, 'message' => 'Type a site or a problem first.', 'chat_uuid' => (string) $chat->uuid, 'messages' => []];
        }
        $last = (int) Capsule::table(self::MESSAGES)->where('chat_id', (int) $chat->id)->orderBy('id', 'desc')->value('id');
        $ticket = trim($ticket);
        if ($ticket !== '' && ltrim($ticket, '#') !== (string) $chat->ticket_tid) {
            // 6.9.56: #ABC-123, the number alone or a link to the ticket.
            $t = AccountProposals::findTicket($ticket);
            if (!$t) {
                return ['ok' => false, 'message' => 'There is no ticket ' . mb_strimwidth($ticket, 0, 60, '…') . '. Type its number, with or without #, or paste its link.', 'chat_uuid' => (string) $chat->uuid, 'messages' => []];
            }
            Capsule::table(self::CHATS)->where('id', (int) $chat->id)->update(['ticket_id' => (int) $t->id, 'ticket_tid' => (string) $t->tid]);
        }
        // 6.9.48: the chat so far goes to the AI, so a follow-up question gets an answer, not the same look again.
        $history = [];
        foreach (Capsule::table(self::MESSAGES)->where('chat_id', (int) $chat->id)->orderBy('id', 'desc')->limit(12)->get(['role', 'text']) as $m) {
            array_unshift($history, ['role' => $m->role === 'admin' ? 'user' : 'assistant', 'text' => (string) $m->text]);
        }
        self::add((int) $chat->id, 'admin', AccountProposals::adminActor($adminId), $text, []);
        $turn = self::turn($actor, $text, ['domain' => (string) $chat->domain, 'path' => (string) $chat->path, 'history' => $history]);
        self::add((int) $chat->id, 'sahdev', 'Sahdev', $turn['reply'], $turn['cards']);
        Capsule::table(self::CHATS)->where('id', (int) $chat->id)->update(['domain' => $turn['domain'], 'path' => $turn['path'],
            'client_id' => $turn['client_id'], 'updated_at' => AccountProposals::now()]);

        return ['ok' => true, 'message' => '', 'chat_uuid' => (string) $chat->uuid, 'messages' => self::messages((string) $chat->uuid, $last)];
    }

    /**
     * What Sahdev answers to one message: finds the site in the text (else the chat's last site), the account that
     * holds it, looks, and offers fixes from survey(). Read-only.
     *
     * @param array $ctx domain and path from earlier in the chat, client_id (> 0: only this client's accounts)
     * @return array{reply:string,cards:array,domain:string,path:string,account:string,client_id:int}
     */
    public static function turn(array $actor, string $text, array $ctx): array
    {
        $site = self::site($text);
        $domain = $site ? $site['host'] : (string) ($ctx['domain'] ?? '');
        $path = $site ? $site['path'] : (string) (($ctx['path'] ?? '') ?: '/');
        if ($site && $site['host'] === (string) ($ctx['domain'] ?? '') && $site['path'] === '/' && !$site['had_path']) {
            $path = (string) (($ctx['path'] ?? '') ?: '/');
        }
        $out = ['reply' => '', 'cards' => [], 'domain' => $domain, 'path' => $path, 'account' => '', 'client_id' => 0];
        if ($domain === '') {
            $out['reply'] = 'Which site should I look at? Type its address, for example example.com or https://example.com/shop/.';

            return $out;
        }
        $scope = (int) ($ctx['client_id'] ?? 0);
        AccountGateway::$memo = [];
        try {
            $found = AccountGateway::resolve($domain, $scope, microtime(true) + AccountGateway::RESOLVE_SECONDS);
            $acct = $found['acct'];
            if (!$acct) {
                $out['reply'] = $found['error'];

                return $out;
            }
            $out['account'] = (string) $acct['cp_user'];
            $out['client_id'] = (int) $acct['client_id'];
            // 6.9.48: staff get the AI, which reads what the question needs; without it, the standard look below.
            $ai = isset($ctx['history']) && (int) ($actor['admin_id'] ?? 0) > 0
                ? FixAgent::reply((int) $actor['admin_id'], (array) $ctx['history'], $text, ['domain' => $domain, 'path' => $path, 'scope' => $scope, 'found' => $found]) : null;
            if ($ai && !isset($ai['error'])) {
                foreach ($ai['offers'] as $o) {
                    $out['cards'][] = self::card($o, $ai['s'], $domain, $path);
                }
                $out['reply'] = $ai['reply'] . ($ai['checked'] ? "\n\nRead on the server: " . implode(', ', array_unique(str_replace('_', ' ', $ai['checked']))) . '.' : '');

                return $out;
            }
            // 6.9.49: without the AI, a follow-up about the database gets the database facts, not the whole look again.
            if ($ai && !$site && preg_match('/\b(databases?|db|mysql|users?|prefix|password)\b/i', $text)) {
                $tmp = ['checked' => [], 'offers' => [], 's' => null];
                $facts = FixAgent::run('databases', [], ['domain' => $domain, 'path' => $path, 'scope' => $scope, 'found' => $found], $acct, $tmp, microtime(true) + 20);
                $s = AccountFixes::survey($domain, $path, $scope);
                foreach (empty($s['error']) ? (array) $s['offers'] : [] as $o) {
                    $out['cards'][] = self::card($o, $s, $domain, $path);
                }
                $out['reply'] = 'Sahdev\'s AI could not answer (' . $ai['error'] . '). The database facts, read just now:' . "\n\n- " . str_replace("\n", "\n- ", $facts)
                    . ($out['cards'] ? "\n\nSahdev can do this:" : '');

                return $out;
            }
            $server = trim((string) (($acct['hostname'] ?? '') ?: ($acct['ipaddress'] ?? '')));
            $lines = ['**' . $domain . '** is on cPanel account **' . $acct['cp_user'] . '** on server **' . $server . '**'
                . ((int) $acct['client_id'] > 0 ? ' (client #' . (int) $acct['client_id'] . ')' : '') . '.'];
            if (($others = AccountGateway::othersText($acct)) !== '') {
                $lines[] = $others;
            }
            if ($ai && isset($ai['error'])) {
                $lines[] = 'Sahdev\'s AI could not answer (' . $ai['error'] . '), so this is the standard look.';
            }
            // Staff looks are not the support AI, so the client's switch for AI hosting checks does not apply ($clientId 0).
            $looked = AccountOps::bundle($domain, $scope, 'web', microtime(true) + self::LOOK_SECONDS, null, $acct);
            $seen = [];
            foreach ($looked['checks'] as $check) {
                if (in_array($check['tool'], ['account_domain', 'account_copies'], true)) continue;
                $seen[] = '- ' . $check['evidence'];
            }
            if ($seen) {
                $lines[] = "What Sahdev found:\n" . implode("\n", array_slice($seen, 0, 8));
            } elseif ($looked['note'] !== '') {
                $lines[] = $looked['note'];
            }
            $s = AccountFixes::survey($domain, $path, $scope);
            if (!empty($s['error'])) {
                $lines[] = 'Looking for fixes did not work: ' . $s['error'];
                $out['reply'] = implode("\n\n", $lines);

                return $out;
            }
            foreach ((array) $s['offers'] as $o) {
                $out['cards'][] = self::card($o, $s, $domain, $path);
            }
            if (!$s['ready']) {
                $lines[] = 'This server has not passed "Test this server" yet, so Sahdev changes nothing on it. Run the test once on Diagnostic Tools.';
            }
            if ($out['cards']) {
                $lines[] = count($out['cards']) === 1 ? 'Sahdev has one fix for this:' : 'Sahdev has ' . count($out['cards']) . ' fixes for this:';
            } else {
                $lines[] = 'The newest error lines of the site name no problem Sahdev has a fix for. Ask about a page that shows the problem, for example ' . $domain . '/shop/.';
            }
            if (!empty($s['failed'])) {
                $lines[] = 'Some reads did not answer: ' . implode('; ', array_slice((array) $s['failed'], 0, 3)) . '.';
            }
            $out['reply'] = implode("\n\n", $lines);

            return $out;
        } finally {
            AccountGateway::$memo = null;
        }
    }

    /**
     * Apply: runs the card's fix as this admin.
     *
     * @return array{ok:bool,message:string,messages:array}
     */
    public static function apply(array $actor, string $uuid, string $key): array
    {
        $adminId = (int) ($actor['admin_id'] ?? 0);
        $found = self::find($uuid, $key);
        if (!$found) {
            return ['ok' => false, 'message' => 'This fix is not in this chat.', 'messages' => []];
        }
        list($chat, $msg, $i, $card) = $found;
        if (!in_array($card['state'], ['new', 'offered'], true)) {
            return ['ok' => false, 'message' => 'This fix was already ' . $card['state'] . '. Ask again to see the site as it is now.', 'messages' => []];
        }
        if (AccountProposals::level((string) $card['do']['fix']) === 'off') {
            return ['ok' => false, 'message' => 'This change is switched off under "Who may make each change".', 'messages' => []];
        }
        $last = self::lastId((int) $chat->id);
        $by = AccountProposals::adminActor($adminId) . (($actor['via'] ?? '') === 'app' ? ' (staff app)' : '');
        $d = $card['do'];
        $r = AccountFixes::apply((string) $d['domain'], (string) $d['fix'], (array) $d['input'], $by, (string) $d['path'],
            ['source' => 'staff', 'source_id' => (int) $chat->id, 'via' => ($actor['via'] ?? '') === 'app' ? 'app' : 'fix_chat']);
        self::mark($msg, $i, ['state' => !empty($r['id']) && $r['status'] !== 'refused' ? 'applied' : 'refused', 'op_id' => (int) ($r['id'] ?? 0)]);
        $entry = !empty($r['id']) && $r['status'] !== 'refused' ? AccountTransaction::entry((int) $r['id']) : null;
        self::add((int) $chat->id, 'sahdev', 'Sahdev', $by . ': ' . $r['message'], $entry ? [self::changeCard($entry)] : []);
        if ((int) $chat->ticket_id > 0 && $entry) {
            AccountProposals::send('AddTicketNote', ['ticketid' => (int) $chat->ticket_id, 'markdown' => true,
                'message' => 'Sahdev: ' . $by . ' changed ' . $entry['domain'] . ' (' . $entry['label'] . '): ' . (AccountTransaction::STATUSES[$entry['status']] ?? $entry['status'])
                    . '. ' . $r['message']], self::adminUser($adminId));
        }
        if ($entry && in_array($entry['status'], ['stuck', 'undone', 'failed'], true)) {
            self::push($entry, 'Change not kept: ' . $entry['label']);
        }
        // 6.9.48: one fix often uncovers the next (right database name, then the wrong password): while the site still
        // answers with an error, look again and offer what Sahdev can do next.
        if ($entry && !empty($r['ok'])) {
            $now = AccountTransaction::probe('https://' . $d['domain'] . $d['path'], 10);
            if ($now['score'] <= 1) {
                $s = AccountFixes::survey((string) $d['domain'], (string) $d['path']);
                $next = [];
                foreach (empty($s['error']) ? (array) $s['offers'] : [] as $o) {
                    if ($o['fix'] !== $d['fix'] || json_encode($o['input']) !== json_encode(array_diff_key($d['input'], ['expect' => 1]))) {
                        $next[] = self::card($o, $s, (string) $d['domain'], (string) $d['path']);
                    }
                }
                self::add((int) $chat->id, 'sahdev', 'Sahdev', 'The site still answers with ' . $now['note'] . '. '
                    . ($next ? 'Sahdev can do this next:' : 'Sahdev has no further fix for it; ask in the chat and Sahdev will look deeper.'), $next);
            } else {
                self::add((int) $chat->id, 'sahdev', 'Sahdev', 'The site answers with ' . $now['note'] . ' now.', []);
            }
        }

        return ['ok' => !empty($r['ok']), 'message' => (string) $r['message'], 'messages' => self::messages((string) $chat->uuid, $last)];
    }

    /** Ask the customer: offers the card's fix in a ticket or a live chat, approved there with the customer's PIN. */
    public static function offer(array $actor, string $uuid, string $key, string $where, array $opts = []): array
    {
        $adminId = (int) ($actor['admin_id'] ?? 0);
        $found = self::find($uuid, $key);
        if (!$found) {
            return ['ok' => false, 'message' => 'This fix is not in this chat.', 'messages' => []];
        }
        list($chat, $msg, $i, $card) = $found;
        if ($card['state'] !== 'new') {
            return ['ok' => false, 'message' => 'This fix was already ' . $card['state'] . '.', 'messages' => []];
        }
        // 6.9.56: the ticket and live chat staff chose (a picker in the page and the app); with neither, the ticket
        // bound to this chat; with nothing at all, a new ticket for the site's client plus their live chat.
        $where = trim($where);
        $live = trim((string) ($opts['chat'] ?? ''));
        $clientId = (int) $chat->client_id;
        $d = $card['do'];
        $last = self::lastId((int) $chat->id);
        $opened = '';
        if ($live === 'client') {
            // "The client's live chat": their newest open chat, else a new one they see the next time they open it.
            if ($clientId <= 0) {
                return ['ok' => false, 'message' => 'Sahdev does not know which client owns this site, so it cannot pick their live chat.', 'messages' => []];
            }
            $live = AccountProposals::clientChat($clientId, (string) $d['domain']);
        }
        if ($where === '' && $live === '' && empty($opts['new_ticket'])) {
            $where = (string) $chat->ticket_tid;
            $live = (string) ($chat->livechat_uuid ?? '');
        }
        if (($where === '' && $live === '') || !empty($opts['new_ticket'])) {
            if ($clientId <= 0) {
                return ['ok' => false, 'message' => 'Sahdev does not know which client owns this site, so it cannot open a ticket. Choose a ticket or a live chat.', 'messages' => []];
            }
            $t = AccountProposals::openTicket($clientId, (string) $d['domain'], $adminId, (int) ($opts['dept'] ?? 0));
            if (!$t['ok']) {
                return ['ok' => false, 'message' => $t['message'], 'messages' => []];
            }
            $where = (string) $t['tid'];
            $opened = $t['tid'];
            if ($live === '' && empty($opts['no_chat'])) {
                $live = AccountProposals::clientChat($clientId, (string) $d['domain']);
            }
        }
        $r = AccountProposals::offer((string) $d['domain'], (string) $d['fix'], (array) $d['input'], (string) $d['path'], $where, $adminId,
            ['chat' => $live, 'client_id' => $clientId]);
        if ($r['ok']) {
            self::mark($msg, $i, ['state' => 'offered', 'proposal_id' => (int) $r['id']]);
            // The chat stays bound to where the customer was asked, for the next offer and for the ticket notes.
            $bind = ['livechat_uuid' => (string) ($r['chat_uuid'] ?? '')];
            if ((int) ($r['ticket_id'] ?? 0) > 0) {
                $bind += ['ticket_id' => (int) $r['ticket_id'], 'ticket_tid' => (string) $r['ticket_tid']];
            }
            Capsule::table(self::CHATS)->where('id', (int) $chat->id)->update($bind);
        }
        self::add((int) $chat->id, 'sahdev', 'Sahdev', ($opened !== '' ? 'Opened ticket #' . $opened . ' for the client. ' : '') . $r['message'], []);

        return ['ok' => (bool) $r['ok'], 'message' => (string) $r['message'], 'messages' => self::messages((string) $chat->uuid, $last)];
    }

    /**
     * 6.9.56: where an offer can go, for the "Ask the customer" window: the site's client, their open tickets and
     * live chats, the ticket and chat this chat is bound to, and the support departments for a new ticket.
     */
    public static function places(int $adminId, string $uuid): array
    {
        $chat = self::open($adminId, $uuid);
        if (!$chat) {
            return ['ok' => false, 'message' => 'There is no such chat.'];
        }
        $clientId = (int) $chat->client_id;
        $c = $clientId > 0 ? Capsule::table('tblclients')->where('id', $clientId)->first(['firstname', 'lastname', 'companyname']) : null;
        $name = $c ? trim($c->firstname . ' ' . $c->lastname . ((string) $c->companyname !== '' ? ' (' . $c->companyname . ')' : '')) : '';

        return ['ok' => true, 'client' => ['id' => $clientId, 'name' => $name], 'domain' => (string) $chat->domain,
            'ticket' => (string) $chat->ticket_tid, 'chat' => (string) ($chat->livechat_uuid ?? ''), 'departments' => AccountProposals::departments()]
            + AccountProposals::places($clientId);
    }

    /** Undo from a chat (or the app's list): AccountTransaction::undoAs(), and the answer in this chat. */
    public static function undo(array $actor, string $uuid, int $opId): array
    {
        $chat = $uuid !== '' ? self::open((int) ($actor['admin_id'] ?? 0), $uuid) : null;
        $last = $chat ? self::lastId((int) $chat->id) : 0;
        $r = AccountTransaction::undoAs(['admin_id' => (int) ($actor['admin_id'] ?? 0), 'via' => ($actor['via'] ?? '') === 'app' ? 'app' : 'fix_chat'], $opId);
        $entry = $r['entry'] ?? null;
        // changed() already wrote into the chat that made the change; another chat gets its own line.
        if ($chat && (!$entry || (int) $entry['fix_chat'] !== (int) $chat->id || empty($r['ok']))) {
            self::add((int) $chat->id, 'sahdev', 'Sahdev', (string) $r['message'], $entry ? [self::changeCard($entry)] : []);
        }

        return ['ok' => !empty($r['ok']), 'message' => (string) $r['message'], 'entry' => $entry, 'messages' => $chat ? self::messages((string) $chat->uuid, $last) : []];
    }

    /** A change was undone somewhere: the chat that made it shows it, and the staff app is told. */
    public static function changed(int $opId): void
    {
        try {
            $entry = AccountTransaction::entry($opId);
            if (!$entry) return;
            if ($entry['fix_chat'] > 0 && Capsule::schema()->hasTable(self::CHATS)) {
                self::add($entry['fix_chat'], 'sahdev', 'Sahdev', 'Undone by ' . $entry['undone_by'] . ': ' . $entry['label'] . '.', [self::changeCard($entry)]);
            }
            self::push($entry, 'Change undone: ' . $entry['label']);
        } catch (\Throwable $e) {
        }
    }

    /** The staff app's "account change" alert (a kind each phone can switch off). */
    public static function push(array $entry, string $title): void
    {
        $data = ['event_type' => 'account_change', 'op_id' => (string) $entry['id'], 'domain' => $entry['domain'], 'label' => $entry['label'], 'status' => $entry['status']];
        $body = $entry['domain'] . ': ' . (AccountTransaction::STATUSES[$entry['status']] ?? $entry['status']) . ($entry['by'] !== '' ? ' (' . $entry['by'] . ')' : '');
        try {
            if (self::$push !== null) {
                call_user_func(self::$push, $title, $body, $data);
            } elseif (class_exists(__NAMESPACE__ . '\FirebasePushService') && FirebasePushService::isConfigured()) {
                FirebasePushService::sendToAllStaff(mb_strimwidth($title, 0, 80, '…'), mb_strimwidth($body, 0, 160, '…'), $data, 'sahdev_system_channel');
            }
        } catch (\Throwable $e) {
        }
    }

    /** The staff app's actions (MobileAccess::RULES checked the right, and POST for writes). */
    public static function mobile(string $action, int $adminId, array $in): array
    {
        $actor = ['admin_id' => $adminId, 'via' => 'app'];
        $uuid = (string) ($in['chat_uuid'] ?? '');
        $done = static function (array $r) {
            return ['status' => !empty($r['ok']) ? 'success' : 'error'] + $r;
        };
        switch ($action) {
            case 'mobile_fix_chat_send':
                return $done(self::send($actor, $uuid, (string) ($in['text'] ?? ''), (string) ($in['ticket'] ?? '')));
            case 'mobile_fix_chat_get':
                $chat = self::open($adminId, $uuid, !empty($in['new']));
                if (!$chat) {
                    return ['status' => 'error', 'message' => 'There is no such chat.'];
                }

                return ['status' => 'success', 'chat_uuid' => (string) $chat->uuid, 'ticket' => (string) $chat->ticket_tid,
                    'messages' => self::messages((string) $chat->uuid, (int) ($in['after_id'] ?? 0)), 'chats' => self::chats()];
            case 'mobile_fix_apply':
                return $done(self::apply($actor, $uuid, (string) ($in['key'] ?? '')));
            case 'mobile_fix_offer':
                // 6.9.56: chat (a live chat code or link), new_ticket, dept and no_chat as in the web page's window.
                return $done(self::offer($actor, $uuid, (string) ($in['key'] ?? ''), (string) ($in['where'] ?? ''), ['chat' => (string) ($in['chat'] ?? ''),
                    'new_ticket' => !empty($in['new_ticket']), 'dept' => (int) ($in['dept'] ?? 0), 'no_chat' => !empty($in['no_chat'])]));
            case 'mobile_fix_places':
                $p = self::places($adminId, $uuid);

                return ['status' => !empty($p['ok']) ? 'success' : 'error'] + $p;
            case 'mobile_changes':
                return ['status' => 'success'] + AccountTransaction::entries(['site' => (string) ($in['site'] ?? ''), 'state' => (string) ($in['state'] ?? ''),
                    'page' => (int) ($in['page'] ?? 1), 'per_page' => (int) ($in['per_page'] ?? 20)]);
            case 'mobile_change_undo':
                return $done(self::undo($actor, $uuid, (int) ($in['op_id'] ?? 0)));
        }

        return ['status' => 'error', 'message' => 'Unknown action.'];
    }

    /** The chat's messages after $afterId, without the stored fix details. */
    public static function messages(string $uuid, int $afterId = 0): array
    {
        self::ensureSchema();
        $chat = preg_match('/^[a-f0-9-]{36}$/D', $uuid) ? Capsule::table(self::CHATS)->where('uuid', $uuid)->first() : null;
        if (!$chat) {
            return [];
        }
        $out = $people = [];
        foreach (Capsule::table(self::MESSAGES)->where('chat_id', (int) $chat->id)->where('id', '>', $afterId)->orderBy('id', 'asc')->limit(200)->get() as $m) {
            $cards = [];
            foreach ((array) json_decode((string) $m->cards_json, true) as $c) {
                unset($c['do']);
                if (($c['type'] ?? '') === 'change' && isset($c['op_id'])) {
                    // A change card always shows the entry as it is now (it may have been undone elsewhere since).
                    $now = AccountTransaction::entry((int) $c['op_id']);
                    $c = $now ? self::changeCard($now) : $c;
                }
                $cards[] = $c;
            }
            $row = ['id' => (int) $m->id, 'role' => (string) $m->role, 'name' => (string) $m->name, 'text' => (string) $m->text, 'cards' => $cards, 'at' => (int) $m->created_at];
            // 6.9.55: admin messages carry the admin's name and picture; the stored name ends with "(#id)".
            if ($row['role'] === 'admin' && preg_match('/\(#(\d+)\)$/', $row['name'], $id)) {
                $p = $people[(int) $id[1]] ?? ($people[(int) $id[1]] = self::person((int) $id[1]));
                $row['who'] = $p['name'];
                $row['avatar'] = $p['avatar'];
            }
            $out[] = $row;
        }

        return $out;
    }

    /** A change card for an entry of AccountTransaction::entries(). */
    public static function changeCard(array $e): array
    {
        return ['type' => 'change', 'op_id' => $e['id'], 'domain' => $e['domain'], 'account' => $e['account'], 'label' => $e['label'], 'status' => $e['status'],
            'status_text' => AccountTransaction::STATUSES[$e['status']] ?? $e['status'], 'result' => $e['result'], 'by' => $e['by'], 'undone_by' => $e['undone_by'],
            'via' => $e['via_text'], 'at' => $e['at'], 'undo_until' => $e['undo_until'], 'can_undo' => $e['can_undo'], 'one_way' => $e['one_way']];
    }

    /**
     * The live chat: after the looks inside a logged-in client's own account, each fix from Sahdev's safe list that
     * customers may approve becomes an offer in this chat (AccountProposals::offer) and a message with a fix card.
     * The client approves it with the PIN on the card (ChatService::fixAction) or as "PIN: 123456".
     *
     * @return int how many cards were added
     */
    public static function clientCards(int $sessionId, string $sessionUuid, int $clientId, string $host, string $path = '/'): int
    {
        if ($clientId <= 0 || $host === '' || $sessionUuid === '') {
            return 0;
        }
        try {
            if (!ClientAccess::aiAllowed($clientId)) {
                return 0;
            }
            $s = AccountFixes::survey($host, $path, $clientId);
            if (!empty($s['error']) || empty($s['ready'])) {
                return 0;
            }
            $added = 0;
            foreach ((array) $s['offers'] as $o) {
                if ($added >= self::CLIENT_CARDS) break;
                $level = AccountProposals::level((string) $o['fix']);
                if ($level !== 'pin' && $level !== 'pin_staff') continue;
                // The same fix is offered once per chat while it is open.
                $open = Capsule::table(AccountProposals::TABLE)->where('chat_uuid', $sessionUuid)->where('domain', $host)->where('fix', (string) $o['fix'])
                    ->whereIn('status', ['offered', 'waiting', 'approved', 'running'])->where('expires_at', '>', AccountProposals::now())->value('id');
                if ($open) continue;
                $input = (array) $o['input'] + ['expect' => (string) $o['expect']];
                $r = AccountProposals::offer($host, (string) $o['fix'], $input, $path, $sessionUuid, 0, ['by' => 'Sahdev (live chat)', 'tell' => false]);
                if (!$r['ok']) continue;
                $card = self::card($o, $s, $host, $path);
                unset($card['do'], $card['key']);
                $card['proposal_id'] = (int) $r['id'];
                $card['nonce'] = bin2hex(random_bytes(12));
                $card['state'] = 'offered';
                $card['staff_starts'] = $level === 'pin_staff';
                $text = 'I can fix this on your hosting account: **' . $card['title'] . '**. ' . $card['why'] . "\n\n"
                    . ($card['one_way'] ? 'This cannot be undone. ' : 'You can undo it for ' . AccountTransaction::UNDO_HOURS . ' hours. ')
                    . 'Nothing changes until you approve it with your PIN (Support > Hosting Access & PIN in your client area).';
                Capsule::table('tblsahdevcli_chat_messages')->insert(['session_id' => $sessionId, 'sender_type' => 'assistant', 'sender_id' => 0,
                    'sender_name' => 'Sahdev', 'message_text' => $text, 'action_card_json' => json_encode($card), 'created_at' => date('Y-m-d H:i:s')]);
                $added++;
            }

            return $added;
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /**
     * client_chat_fix: a logged-in client's button on a card in their own live chat. approve and decline act on a fix
     * card's offer; undo asks to undo the change of a receipt card and approves that with the same PIN. The PIN is
     * checked by AccountProposals::approve() and never stored; the card's nonce proves the button came from the card.
     *
     * @return array{success:bool,message:string,card:?array}
     */
    public static function clientAction(string $sessionUuid, int $clientId, int $messageId, string $nonce, string $op, string $pin): array
    {
        $no = static function (string $message) {
            return ['success' => false, 'message' => $message, 'card' => null];
        };
        if ($clientId <= 0 || !preg_match('/^[a-f0-9-]{36}$/D', $sessionUuid)) {
            return $no('Please log in to your client area first.');
        }
        $session = Capsule::table('tblsahdevcli_chat_sessions')->where('session_uuid', $sessionUuid)->where('client_id', $clientId)->first(['id']);
        $msg = $session ? Capsule::table('tblsahdevcli_chat_messages')->where('id', $messageId)->where('session_id', (int) $session->id)->first(['id', 'action_card_json']) : null;
        $card = $msg ? json_decode((string) $msg->action_card_json, true) : null;
        if (!is_array($card) || !in_array($card['type'] ?? '', ['fix', 'change'], true) || !is_string($card['nonce'] ?? null) || !hash_equals($card['nonce'], $nonce)) {
            return $no('This card is not in your chat.');
        }
        $who = AccountProposals::who();
        if (!$who || (int) $who['client_id'] !== $clientId) {
            return $no('Please log in to your client area first.');
        }
        $pin = preg_replace('/\D/', '', $pin);
        if ($card['type'] === 'fix' && $op === 'decline') {
            $r = AccountProposals::decline((int) $card['proposal_id'], $who);
            $state = 'declined';
        } elseif ($card['type'] === 'fix' && $op === 'approve') {
            $r = AccountProposals::approve($who, $pin, 'chat', (int) $card['proposal_id']);
            $state = !empty($card['staff_starts']) ? 'waiting' : 'approved';
        } elseif ($card['type'] === 'change' && $op === 'undo') {
            $asked = AccountProposals::askUndo((int) $card['op_id'], $who, ['chat_uuid' => $sessionUuid]);
            $r = $asked['ok'] ? AccountProposals::approve($who, $pin, 'chat', (int) $asked['id']) : $asked;
            $state = 'undo_asked';
        } else {
            return $no('Unknown action.');
        }
        if (!empty($r['ok'])) {
            $card['state'] = $state;
            Capsule::table('tblsahdevcli_chat_messages')->where('id', (int) $msg->id)->update(['action_card_json' => json_encode($card)]);
        }

        return ['success' => !empty($r['ok']), 'message' => (string) $r['message'], 'card' => $card];
    }

    /**
     * After the live chat answered: when the looks inside the client's own account ran in this turn, the fix cards are
     * worked out once the answer is sent (the poll shows them), so the client does not wait for them.
     */
    public static function later(int $sessionId, int $clientId, array $diagnostic): void
    {
        $host = (string) ($diagnostic['target']['host'] ?? '');
        $ran = false;
        foreach ((array) ($diagnostic['checks'] ?? []) as $c) {
            $ran = $ran || ($c['tool'] ?? '') === 'account_domain';
        }
        if (!$ran || $clientId <= 0 || $host === '') {
            return;
        }
        $target = (string) ($diagnostic['target']['target'] ?? '');
        $path = preg_match('~^https?://~i', $target) ? (string) parse_url($target, PHP_URL_PATH) : '';
        register_shutdown_function(static function () use ($sessionId, $clientId, $host, $path) {
            if (function_exists('fastcgi_finish_request')) {
                @fastcgi_finish_request();
            }
            @ignore_user_abort(true);
            @set_time_limit(120);
            try {
                $uuid = (string) Capsule::table('tblsahdevcli_chat_sessions')->where('id', $sessionId)->where('client_id', $clientId)->value('session_uuid');
                self::clientCards($sessionId, $uuid, $clientId, $host, $path !== '' ? $path : '/');
            } catch (\Throwable $e) {
            }
        });
    }

    /** A site named in the text: host, path, had_path; null when there is none. */
    public static function site(string $text): ?array
    {
        foreach (DiagnosticWorkflow::entities($text) as $e) {
            if ($e['kind'] !== 'domain' && $e['kind'] !== 'url') continue;
            $host = preg_replace('/^www\./', '', (string) $e['host']);
            $path = $e['kind'] === 'url' ? (string) parse_url((string) $e['target'], PHP_URL_PATH) : '';
            if ($path === '' && preg_match('~\b' . preg_quote((string) $e['host'], '~') . '(/[^\s#?]{0,200})~i', $text, $m)) {
                $path = $m[1];
            }

            return ['host' => $host, 'path' => preg_match('~^/[^\s#]{0,200}$~D', $path) ? $path : '/', 'had_path' => $path !== ''];
        }

        return null;
    }

    private static function card(array $o, array $s, string $domain, string $path): array
    {
        $input = (array) ($o['input'] ?? []);
        $key = substr(hash('sha256', $domain . '|' . $path . '|' . $o['fix'] . '|' . json_encode($input) . '|' . $o['expect']), 0, 16);
        $lines = [];
        foreach (array_slice((array) ($o['lines'] ?? []), 0, 3) as $line) {
            $lines[] = mb_strimwidth((string) $line[1], 0, 300, '…');
        }
        $level = AccountProposals::level((string) $o['fix']);

        return ['type' => 'fix', 'key' => $key, 'domain' => $domain, 'path' => $path, 'account' => (string) $s['account'], 'server' => (string) $s['server'],
            'title' => (string) $o['title'], 'why' => (string) $o['why'], 'lines' => $lines, 'one_way' => !empty($o['one_way']),
            'undo_hours' => !empty($o['one_way']) ? 0 : AccountTransaction::UNDO_HOURS, 'ready' => !empty($s['ready']),
            'state' => $level === 'off' ? 'off' : 'new', 'customer_may' => $level === 'pin' || $level === 'pin_staff',
            'do' => ['domain' => $domain, 'path' => $path, 'fix' => (string) $o['fix'], 'input' => $input + ['expect' => (string) $o['expect']]]];
    }

    /** [chat, message row, index, card] for a card key in this chat, or null. */
    private static function find(string $uuid, string $key)
    {
        self::ensureSchema();
        $chat = preg_match('/^[a-f0-9-]{36}$/D', $uuid) ? Capsule::table(self::CHATS)->where('uuid', $uuid)->first() : null;
        if (!$chat || !preg_match('/^[a-f0-9]{16}$/D', $key)) {
            return null;
        }
        foreach (Capsule::table(self::MESSAGES)->where('chat_id', (int) $chat->id)->where('role', 'sahdev')->orderBy('id', 'desc')->limit(100)->get() as $m) {
            foreach ((array) json_decode((string) $m->cards_json, true) as $i => $c) {
                if (($c['type'] ?? '') === 'fix' && ($c['key'] ?? '') === $key && isset($c['do'])) {
                    return [$chat, $m, $i, $c];
                }
            }
        }

        return null;
    }

    private static function mark($msg, int $i, array $set): void
    {
        $cards = (array) json_decode((string) $msg->cards_json, true);
        $cards[$i] = $set + $cards[$i];
        Capsule::table(self::MESSAGES)->where('id', (int) $msg->id)->update(['cards_json' => json_encode($cards)]);
    }

    private static function add(int $chatId, string $role, string $name, string $text, array $cards): void
    {
        Capsule::table(self::MESSAGES)->insert(['chat_id' => $chatId, 'role' => $role, 'name' => mb_strimwidth($name, 0, 120, '…'), 'text' => $text,
            'cards_json' => json_encode(array_values($cards)), 'created_at' => AccountProposals::now()]);
    }

    private static function lastId(int $chatId): int
    {
        return (int) Capsule::table(self::MESSAGES)->where('chat_id', $chatId)->orderBy('id', 'desc')->value('id');
    }

    /**
     * How an admin shows in the chat: their name and a Gravatar picture (d=404, so the page falls back to initials).
     * @return array{name: string, avatar: string}
     */
    public static function person(int $adminId): array
    {
        try {
            $a = $adminId > 0 ? Capsule::table('tbladmins')->where('id', $adminId)->first(['firstname', 'lastname', 'username', 'email']) : null;
        } catch (\Throwable $e) {
            $a = null;
        }
        $name = $a ? trim($a->firstname . ' ' . $a->lastname) : '';
        $email = $a ? strtolower(trim((string) ($a->email ?? ''))) : '';

        return ['name' => $name !== '' ? $name : ($a ? (string) $a->username : 'Admin'),
            'avatar' => $email !== '' ? 'https://www.gravatar.com/avatar/' . md5($email) . '?s=64&d=404' : ''];
    }

    private static function adminUser(int $adminId): string
    {
        return (string) Capsule::table('tbladmins')->where('id', $adminId)->value('username');
    }

    private static function uuid(): string
    {
        $b = random_bytes(16);
        $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
        $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
    }
}
