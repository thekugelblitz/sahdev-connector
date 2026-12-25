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

    /** 6.9.58: seconds one request may hold a chat; a turn with the AI takes up to about three minutes. */
    const BUSY_SECONDS = 300;

    /**
     * 6.9.58: how long a chat keeps the account it found for its site (6 hours), so the next message, an apply or an
     * offer needs no new search. "Use this account", another site or "Find the account again" start a new search.
     */
    const ACCOUNT_SECONDS = 21600;

    /** 6.9.58: the order several fixes are made in: the database before the start page; others in between. */
    /** 6.9.60: seconds one answer may take in all (the page waits 180): the AI gets what the checks left. */
    const TURN_SECONDS = 170;

    const STEP_ORDER = ['wp_db' => 10, 'db_password' => 20, 'db_repair' => 30, 'php_version' => 40, 'php_ini' => 45, 'wp_memory' => 46, 'dropin_off' => 47, 'plugin_off' => 48,
        'htaccess' => 50, 'https' => 60, 'dir_index' => 65, 'index' => 70, 'wp_url' => 75];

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
            // 6.9.58: the account staff chose for the site, the account found (kept ACCOUNT_SECONDS), and the request running now.
            if ($schema->hasTable(self::CHATS)) {
                $more = [
                    'service_id' => function ($t) { $t->integer('service_id')->unsigned()->default(0); },
                    'acct_json' => function ($t) { $t->text('acct_json')->nullable(); },
                    'acct_at' => function ($t) { $t->integer('acct_at')->unsigned()->default(0); },
                    'busy_until' => function ($t) { $t->integer('busy_until')->unsigned()->default(0); },
                    'busy_what' => function ($t) { $t->string('busy_what', 160)->default(''); },
                ];
                foreach ($more as $column => $add) {
                    if (!$schema->hasColumn(self::CHATS, $column)) {
                        $schema->table(self::CHATS, $add);
                    }
                }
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
            // 6.9.60: how Sahdev made an answer: rules (its own checks, no AI), ai, or standard (the look without the AI).
            if ($schema->hasTable(self::MESSAGES) && !$schema->hasColumn(self::MESSAGES, 'how')) {
                $schema->table(self::MESSAGES, function ($t) {
                    $t->string('how', 12)->default('');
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
        // 6.9.58: one request at a time: a second message would cross the answer to the first.
        if (!self::claim((int) $chat->id, 'Looking at: ' . mb_strimwidth($text, 0, 80, '…'))) {
            return ['ok' => false, 'busy' => true, 'message' => self::busyText((int) $chat->id), 'chat_uuid' => (string) $chat->uuid, 'messages' => []];
        }
        try {
            self::add((int) $chat->id, 'admin', AccountProposals::adminActor($adminId), $text, []);
            $fresh = (int) ($chat->acct_at ?? 0) > AccountProposals::now() - self::ACCOUNT_SECONDS;
            $turn = self::turn($actor, $text, ['domain' => (string) $chat->domain, 'path' => (string) $chat->path, 'history' => $history, 'chat_id' => (int) $chat->id,
                'service_id' => (int) ($chat->service_id ?? 0), 'changes' => self::changesText((int) $chat->id),
                'account_cache' => $fresh ? (array) json_decode((string) ($chat->acct_json ?? ''), true) : []]);
            self::add((int) $chat->id, 'sahdev', ChatService::assistantName(), $turn['reply'], $turn['cards'], (string) ($turn['how'] ?? ''));
            $set = ['domain' => $turn['domain'], 'path' => $turn['path'], 'client_id' => $turn['client_id'], 'updated_at' => AccountProposals::now()];
            if (self::hasColumn('service_id')) {
                $set['service_id'] = (int) $turn['service_id'];
                if ($turn['account_cache'] && empty($turn['cached'])) {
                    $set += ['acct_json' => json_encode($turn['account_cache']), 'acct_at' => AccountProposals::now()];
                } elseif (!$turn['account_cache']) {
                    $set += ['acct_json' => null, 'acct_at' => 0];
                }
            }
            Capsule::table(self::CHATS)->where('id', (int) $chat->id)->update($set);
        } finally {
            self::release((int) $chat->id);
        }

        return ['ok' => true, 'message' => '', 'chat_uuid' => (string) $chat->uuid, 'messages' => self::messages((string) $chat->uuid, $last)];
    }

    /**
     * One message's answer, with the cards in their order: where the site is (the site card), the fixes as numbered
     * steps when there are several, and suggestions to send next (6.9.58).
     *
     * @return array{reply:string,cards:array,domain:string,path:string,account:string,client_id:int,service_id:int,account_cache:array,cached:bool}
     */
    public static function turn(array $actor, string $text, array $ctx): array
    {
        $out = self::look($actor, $text, $ctx) + ['service_id' => 0, 'account_cache' => [], 'cached' => false];
        $acct = $out['account_cache'];
        $fixes = self::steps($out['cards']);
        foreach ($fixes as $i => $c) {
            // Apply works on the account the card was made for, even if staff choose another one later.
            $fixes[$i]['do']['service_id'] = (int) ($acct['service_id'] ?? 0);
            if (!empty($acct['chosen']) && empty($acct['on_dns'])) {
                // A customer's approval runs on the copy the DNS points to, not on this one: staff apply it here.
                $fixes[$i]['customer_may'] = false;
            }
        }
        $out['cards'] = array_merge(isset($out['site']) ? [$out['site']] : [], $fixes);
        $chips = self::chips((array) ($out['chips'] ?? []), $fixes, (string) $out['domain']);
        if ($chips) {
            $out['cards'][] = ['type' => 'chips', 'items' => $chips];
        }
        unset($out['site'], $out['chips']);

        return $out;
    }

    /**
     * What Sahdev answers to one message: finds the site in the text (else the chat's last site), the account that
     * holds it, looks, and offers fixes from survey(). Read-only.
     *
     * @param array $ctx domain and path from earlier in the chat, client_id (> 0: only this client's accounts)
     * @return array{reply:string,cards:array,domain:string,path:string,account:string,client_id:int}
     */
    private static function look(array $actor, string $text, array $ctx): array
    {
        $started = microtime(true);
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
        $chatId = (int) ($ctx['chat_id'] ?? 0);
        // 6.9.58: the account staff chose for this site stays chosen; another site starts from the DNS again.
        $same = $domain === (string) ($ctx['domain'] ?? '');
        $prefer = $same ? (int) ($ctx['service_id'] ?? 0) : 0;
        $out['service_id'] = $prefer;
        AccountGateway::$memo = [];
        AccountGateway::$prefer = $prefer;
        try {
            // 6.9.58: the account found earlier in this chat (ACCOUNT_SECONDS) is used again, without a new search.
            // "Find the account again" (or "search again") skips it.
            $again = (bool) preg_match('/\b(account|search|look)\s+again\b/i', $text);
            $found = $same && !$again ? AccountGateway::fromCache((array) ($ctx['account_cache'] ?? []), $domain, $prefer) : null;
            if ($found) {
                $out['cached'] = true;
                AccountGateway::remember($domain, $scope, $found);
                self::doing($chatId, 'Using account ' . $found['acct']['cp_user'] . ' found earlier, reading the server…');
            } else {
                self::doing($chatId, 'Finding the account that holds ' . $domain . '…');
                $found = AccountGateway::resolve($domain, $scope, microtime(true) + AccountGateway::RESOLVE_SECONDS);
            }
            $acct = $found['acct'];
            if (!$acct) {
                $out['reply'] = $found['error'];

                return $out;
            }
            $out['account'] = (string) $acct['cp_user'];
            $out['client_id'] = (int) $acct['client_id'];
            // The DNS facts are kept with the account: the next messages ask no resolver.
            $found['facts'] = $found['facts'] ?? AccountGateway::dnsFacts($domain);
            $out['account_cache'] = AccountGateway::cacheOf($found);
            $out['site'] = self::siteCard($domain, $found, !empty($out['cached']));
            // 6.9.82: the site's server uses MCP connectors: the AI reads the account through MCP and each change it wants
            // is a step staff apply. Sahdev's own checks and fix cards are not used there.
            if (isset($ctx['history']) && McpChanges::forSite($acct, (int) ($actor['admin_id'] ?? 0))) {
                self::doing($chatId, 'Asking ' . ChatService::assistantName() . '\'s AI, which reads account ' . $acct['cp_user'] . ' through MCP…');
                $ai = FixAgent::reply((int) $actor['admin_id'], (array) $ctx['history'], $text, ['domain' => $domain, 'path' => $path, 'scope' => $scope, 'found' => $found,
                    'dns' => $out['site'], 'changes' => (string) ($ctx['changes'] ?? ''), 'survey' => null, 'mcp' => true, 'stop' => $started + self::TURN_SECONDS]);
                $out['how'] = 'mcp';
                if (isset($ai['error'])) {
                    $out['reply'] = self::hostLine($domain, $acct) . "\n\n" . ChatService::assistantName() . "'s AI could not answer (" . $ai['error'] . '). Nothing was changed. Ask again in a moment.';

                    return $out;
                }
                $cards = [];
                foreach ((array) $ai['mcp_steps'] as $step) {
                    $cards[] = self::mcpCard((array) $step, $domain, $path, $acct);
                }
                $out['cards'] = self::steps($cards);
                $out['chips'] = (array) ($ai['chips'] ?? []);
                $out['reply'] = $ai['reply'] . ($cards ? "\n\nNothing is changed until you press Apply." : '');

                return $out;
            }
            self::doing($chatId, 'Reading account ' . $acct['cp_user'] . ' with ' . ChatService::assistantName() . '\'s checks…');
            // 6.9.60: Sahdev's own checks first: one survey reads the site and names the causes it knows, without the AI.
            $s = AccountFixes::survey($domain, $path, $scope);
            $survey = empty($s['error']) ? $s : null;
            $staffAi = isset($ctx['history']) && (int) ($actor['admin_id'] ?? 0) > 0;
            if ($survey && !self::wantsAi($text, (bool) $site) && FixRules::explains((array) ($survey['findings'] ?? []))) {
                $lines = [self::hostLine($domain, $acct), 'The site gives ' . (string) ($survey['probe']['note'] ?? 'no answer') . ' (checked just now).',
                    ChatService::assistantName() . "'s checks found:\n" . FixRules::text((array) $survey['findings'])];

                return self::withFixes($out, $lines, $survey, $domain, $path) + ['chips' => $staffAi ? ['Ask the AI to look deeper'] : [], 'how' => 'rules'];
            }
            // 6.9.48: staff get the AI, which reads what the question needs; without it, the standard look below.
            // 6.9.60: it starts from what the checks found, and their fix cards are shown whatever it reads.
            if ($staffAi) {
                self::doing($chatId, ChatService::assistantName() . '\'s checks do not settle it; asking ' . ChatService::assistantName() . '\'s AI…');
            }
            $ai = $staffAi ? FixAgent::reply((int) $actor['admin_id'], (array) $ctx['history'], $text, ['domain' => $domain, 'path' => $path, 'scope' => $scope, 'found' => $found,
                'dns' => $out['site'], 'changes' => (string) ($ctx['changes'] ?? ''), 'survey' => $survey, 'stop' => $started + self::TURN_SECONDS]) : null;
            if ($ai && !isset($ai['error'])) {
                foreach ($ai['offers'] as $o) {
                    $out['cards'][] = self::card($o, $ai['s'] ?: $survey, $domain, $path);
                }
                $out['chips'] = (array) ($ai['chips'] ?? []);
                $out['how'] = 'ai';
                $out['reply'] = $ai['reply'] . ($ai['checked'] ? "\n\nRead on the server: " . implode(', ', array_unique(str_replace('_', ' ', $ai['checked']))) . '.' : '');

                return $out;
            }
            $out['how'] = 'standard';
            // 6.9.49: without the AI, a follow-up about the database gets the database facts, not the whole look again.
            if ($ai && !$site && preg_match('/\b(databases?|db|mysql|users?|prefix|password)\b/i', $text)) {
                $tmp = ['checked' => [], 'offers' => [], 's' => null];
                $facts = FixAgent::run('databases', [], ['domain' => $domain, 'path' => $path, 'scope' => $scope, 'found' => $found], $acct, $tmp, microtime(true) + 20);
                foreach (empty($s['error']) ? (array) $s['offers'] : [] as $o) {
                    $out['cards'][] = self::card($o, $s, $domain, $path);
                }
                $out['reply'] = ChatService::assistantName() . '\'s AI could not answer (' . $ai['error'] . '). The database facts, read just now:' . "\n\n- " . str_replace("\n", "\n- ", $facts)
                    . ($out['cards'] ? "\n\n" . ChatService::assistantName() . " can do this:" : '');

                return $out;
            }
            $lines = [self::hostLine($domain, $acct)];
            if ($ai && isset($ai['error'])) {
                $lines[] = ChatService::assistantName() . '\'s AI could not answer (' . $ai['error'] . '), so this is the standard look.';
            }
            // Staff looks are not the support AI, so the client's switch for AI hosting checks does not apply ($clientId 0).
            $looked = AccountOps::bundle($domain, $scope, 'web', microtime(true) + self::LOOK_SECONDS, null, $acct);
            $seen = [];
            foreach ($looked['checks'] as $check) {
                if (in_array($check['tool'], ['account_domain', 'account_copies'], true)) continue;
                $seen[] = '- ' . $check['evidence'];
            }
            if ($seen) {
                $lines[] = "What " . ChatService::assistantName() . " found:\n" . implode("\n", array_slice($seen, 0, 8));
            } elseif ($looked['note'] !== '') {
                $lines[] = $looked['note'];
            }
            if (!$survey) {
                $lines[] = 'Looking for fixes did not work: ' . $s['error'];
                $out['reply'] = implode("\n\n", $lines);

                return $out;
            }
            if (!empty($survey['findings'])) {
                $lines[] = ChatService::assistantName() . "'s checks found:\n" . FixRules::text((array) $survey['findings']);
            }

            return self::withFixes($out, $lines, $survey, $domain, $path);
        } finally {
            AccountGateway::$memo = null;
            AccountGateway::$prefer = 0;
        }
    }

    /**
     * 6.9.60: whether a message asks for more than Sahdev's checks give: a question (why, how, the logs, "ask the AI"),
     * not a site report ("example.com is down", "check example.com again").
     */
    public static function wantsAi(string $text, bool $namesSite): bool
    {
        if (preg_match('/\b(why|how|explain|deeper|details?|logs?|lines|ask (the )?ai)\b/i', $text)) {
            return true;
        }

        return substr(rtrim($text), -1) === '?' && !($namesSite && preg_match('/\b(wrong|down|broken|issue|problem|error|working|loading|check|fix)\b/i', $text));
    }

    /** Where the site is hosted, in one line (a reseller's sub-account says so), and the other copies. */
    private static function hostLine(string $domain, array $acct): string
    {
        $server = trim((string) (($acct['hostname'] ?? '') ?: ($acct['ipaddress'] ?? '')));
        $line = '**' . $domain . '** is on cPanel account **' . $acct['cp_user'] . '** on server **' . $server . '**'
            . ((string) ($acct['reseller'] ?? '') !== '' ? ', a sub-account of reseller ' . $acct['reseller'] . ' (billed to client #' . (int) $acct['client_id'] . ')'
                : ((int) $acct['client_id'] > 0 ? ' (client #' . (int) $acct['client_id'] . ')' : '')) . '.';
        $others = AccountGateway::othersText($acct);

        return $line . ($others !== '' ? "\n\n" . $others : '');
    }

    /** The survey's fix cards under an answer, and the lines that say how many there are and what was not read. */
    private static function withFixes(array $out, array $lines, array $s, string $domain, string $path): array
    {
        foreach ((array) $s['offers'] as $o) {
            $out['cards'][] = self::card($o, $s, $domain, $path);
        }
        if (!$s['ready']) {
            $lines[] = 'This server has not passed "Test this server" yet, so ' . ChatService::assistantName() . ' changes nothing on it. Run the test once on Diagnostic Tools.';
        }
        if ($out['cards']) {
            $lines[] = count($out['cards']) === 1 ? ChatService::assistantName() . ' has one fix for this:' : ChatService::assistantName() . ' has ' . count($out['cards']) . ' fixes for this:';
        } else {
            $lines[] = empty($s['findings']) ? 'The newest error lines of the site name no problem ' . ChatService::assistantName() . ' has a fix for. Ask about a page that shows the problem, for example ' . $domain . '/shop/.'
                : ChatService::assistantName() . ' has no fix card for this: the findings above say what a person can do.';
        }
        if (!empty($s['failed'])) {
            $lines[] = 'Some reads did not answer: ' . implode('; ', array_slice((array) $s['failed'], 0, 3)) . '.';
        }
        $out['reply'] = implode("\n\n", $lines);

        return $out;
    }

    /**
     * Apply: runs the card's fix as this admin.
     *
     * @return array{ok:bool,message:string,messages:array}
     */
    public static function apply(array $actor, string $uuid, string $key): array
    {
        $found = self::find($uuid, $key);
        if (!$found) {
            return ['ok' => false, 'message' => 'This fix is not in this chat.', 'messages' => []];
        }
        list($chat, , , $card) = $found;
        if (!self::claim((int) $chat->id, 'Applying: ' . $card['title'])) {
            return ['ok' => false, 'busy' => true, 'message' => self::busyText((int) $chat->id), 'messages' => []];
        }
        try {
            self::seed($chat, $card);
            return self::applyNow($actor, $uuid, $key);
        } finally {
            AccountGateway::$prefer = 0;
            AccountGateway::$memo = null;
            self::release((int) $chat->id);
        }
    }

    private static function applyNow(array $actor, string $uuid, string $key): array
    {
        $adminId = (int) ($actor['admin_id'] ?? 0);
        $found = self::find($uuid, $key);
        if (!$found) {
            return ['ok' => false, 'message' => 'This fix is not in this chat.', 'messages' => []];
        }
        list($chat, $msg, $i, $card) = $found;
        if (!in_array($card['state'], ['new', 'offered', 'off'], true)) {
            return ['ok' => false, 'message' => 'This fix was already ' . $card['state'] . '. Ask again to see the site as it is now.', 'messages' => []];
        }
        if ($card['state'] !== 'off' && ($card['do']['fix'] ?? '') === 'mcp') {
            return self::applyMcp($actor, $chat, $msg, $i, $card);
        }
        if ($card['state'] === 'off' || AccountProposals::level((string) $card['do']['fix']) === 'off') {
            return ['ok' => false, 'message' => 'This change is switched off under "Who may make each change".', 'messages' => []];
        }
        // 6.9.58: the steps of one answer go in order: an earlier one is applied, skipped or offered first.
        if (($wait = self::earlierStep($msg, $card)) !== '') {
            return ['ok' => false, 'message' => $wait, 'messages' => []];
        }
        $last = self::lastId((int) $chat->id);
        $by = AccountProposals::adminActor($adminId) . (($actor['via'] ?? '') === 'app' ? ' (staff app)' : '');
        $d = $card['do'];
        $r = AccountFixes::apply((string) $d['domain'], (string) $d['fix'], (array) $d['input'], $by, (string) $d['path'],
            ['source' => 'staff', 'source_id' => (int) $chat->id, 'via' => ($actor['via'] ?? '') === 'app' ? 'app' : 'fix_chat']);
        self::mark($msg, $i, ['state' => !empty($r['id']) && $r['status'] !== 'refused' ? 'applied' : 'refused', 'op_id' => (int) ($r['id'] ?? 0)]);
        $entry = !empty($r['id']) && $r['status'] !== 'refused' ? AccountTransaction::entry((int) $r['id']) : null;
        self::add((int) $chat->id, 'sahdev', ChatService::assistantName(), $by . ': ' . $r['message'], $entry ? [self::changeCard($entry)] : []);
        if ((int) $chat->ticket_id > 0 && $entry) {
            AccountProposals::send('AddTicketNote', ['ticketid' => (int) $chat->ticket_id, 'markdown' => true,
                'message' => ChatService::assistantName() . ': ' . $by . ' changed ' . $entry['domain'] . ' (' . $entry['label'] . '): ' . (AccountTransaction::STATUSES[$entry['status']] ?? $entry['status'])
                    . '. ' . $r['message']], self::adminUser($adminId));
        }
        if ($entry && in_array($entry['status'], ['stuck', 'undone', 'failed'], true)) {
            self::push($entry, 'Change not kept: ' . $entry['label']);
        }
        // 6.9.58: while later steps of the same answer wait, the next one is named; otherwise, while the site still
        // does not show a page, Sahdev looks again and offers what it can do next (one fix often uncovers the next).
        $pending = [];
        foreach ((array) json_decode((string) Capsule::table(self::MESSAGES)->where('id', (int) $msg->id)->value('cards_json'), true) as $c) {
            if (($c['type'] ?? '') === 'fix' && ($c['state'] ?? '') === 'new' && (int) ($c['step'] ?? 0) > (int) ($card['step'] ?? 0)) {
                $pending[] = $c;
            }
        }
        if ($entry && !empty($r['ok'])) {
            self::doing((int) $chat->id, 'Checking the site again…');
            $now = AccountTransaction::probe('https://' . $d['domain'] . $d['path'], 10);
            $nextStep = $pending ? ' Next is step ' . (int) $pending[0]['step'] . ': ' . $pending[0]['title'] . '.' : '';
            if ($now['score'] <= 3) {
                // Still no page: look again; a fix already waiting as a step is not offered twice.
                $said = $now['score'] === 0 ? 'The site\'s server still gives no answer.' : 'The site still answers with ' . $now['note'] . '.';
                $same = static function (string $fix, array $input) {
                    return $fix . '|' . json_encode(array_diff_key($input, ['expect' => 1]));
                };
                $known = [$same((string) $d['fix'], (array) $d['input']) => true];
                foreach ($pending as $c) {
                    $known[$same((string) $c['do']['fix'], (array) $c['do']['input'])] = true;
                }
                self::doing((int) $chat->id, 'Looking at the site again…');
                $s = AccountFixes::survey((string) $d['domain'], (string) $d['path']);
                $next = [];
                foreach (empty($s['error']) ? (array) $s['offers'] : [] as $o) {
                    if (!isset($known[$same((string) $o['fix'], (array) $o['input'])])) {
                        $next[] = self::card($o, $s, (string) $d['domain'], (string) $d['path']);
                    }
                }
                $next = $pending ? $next : self::steps($next);
                foreach ($next as $k => $c) {
                    $next[$k]['do']['service_id'] = (int) ($d['service_id'] ?? 0);
                }
                self::add((int) $chat->id, 'sahdev', ChatService::assistantName(), $said . $nextStep . ' '
                    . ($next ? ($pending ? ChatService::assistantName() . ' also found:' : ChatService::assistantName() . ' can do this next:')
                        : ($pending ? '' : ChatService::assistantName() . ' has no further fix for it. Ask in the chat and ' . ChatService::assistantName() . ' reads more of the account.')), $next);
            } else {
                self::add((int) $chat->id, 'sahdev', ChatService::assistantName(), 'The site answers with ' . $now['note'] . ' now.' . $nextStep, []);
            }
        }

        return ['ok' => !empty($r['ok']), 'message' => (string) $r['message'], 'messages' => self::messages((string) $chat->uuid, $last)];
    }

    /** Ask the customer: offers the card's fix in a ticket or a live chat, approved there with the customer's PIN. */
    public static function offer(array $actor, string $uuid, string $key, string $where, array $opts = []): array
    {
        $found = self::find($uuid, $key);
        if (!$found) {
            return ['ok' => false, 'message' => 'This fix is not in this chat.', 'messages' => []];
        }
        list($chat, , , $card) = $found;
        if (!self::claim((int) $chat->id, 'Asking the customer: ' . $card['title'])) {
            return ['ok' => false, 'busy' => true, 'message' => self::busyText((int) $chat->id), 'messages' => []];
        }
        try {
            self::seed($chat, $card);
            return self::offerNow($actor, $uuid, $key, $where, $opts);
        } finally {
            AccountGateway::$prefer = 0;
            AccountGateway::$memo = null;
            self::release((int) $chat->id);
        }
    }

    private static function offerNow(array $actor, string $uuid, string $key, string $where, array $opts = []): array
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
        if (($card['do']['fix'] ?? '') === 'mcp') {
            return ['ok' => false, 'message' => 'A step through MCP connectors is applied by staff only.', 'messages' => []];
        }
        // 6.9.56: the ticket and live chat staff chose (a picker in the page and the app); with neither, the ticket
        // bound to this chat; with nothing at all, a new ticket for the site's client plus their live chat.
        $where = trim($where);
        $live = trim((string) ($opts['chat'] ?? ''));
        $clientId = (int) $chat->client_id;
        $d = $card['do'];
        $last = self::lastId((int) $chat->id);
        $opened = '';
        // Does the site belong to this client? Ask before a ticket or live chat is opened for them.
        // Only where the site is: the offer below surveys the site itself, once.
        if ($clientId > 0) {
            $acct = AccountGateway::resolve(AccountGateway::hostOf((string) $d['domain']), $clientId, microtime(true) + AccountGateway::RESOLVE_SECONDS)['acct'];
            if (!$acct || (int) ($acct['client_id'] ?? 0) !== $clientId) {
                return ['ok' => false, 'message' => 'This site is not on a hosting service of this chat\'s client, so nobody was asked. Look for fixes on the site again first.', 'messages' => []];
            }
        }
        if ($live === 'client') {
            // "The client's live chat": their newest open chat, else a new one they see the next time they open it.
            if ($clientId <= 0) {
                return ['ok' => false, 'message' => ChatService::assistantName() . ' does not know which client owns this site, so it cannot pick their live chat.', 'messages' => []];
            }
            $live = AccountProposals::clientChat($clientId, (string) $d['domain']);
        }
        if ($where === '' && $live === '' && empty($opts['new_ticket'])) {
            $where = (string) $chat->ticket_tid;
            $live = (string) ($chat->livechat_uuid ?? '');
        }
        if (($where === '' && $live === '') || !empty($opts['new_ticket'])) {
            if ($clientId <= 0) {
                return ['ok' => false, 'message' => ChatService::assistantName() . ' does not know which client owns this site, so it cannot open a ticket. Choose a ticket or a live chat.', 'messages' => []];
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
        self::add((int) $chat->id, 'sahdev', ChatService::assistantName(), ($opened !== '' ? 'Opened ticket #' . $opened . ' for the client. ' : '') . $r['message'], []);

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
        if ($chat && !self::claim((int) $chat->id, 'Undoing change ' . $opId)) {
            return ['ok' => false, 'busy' => true, 'message' => self::busyText((int) $chat->id), 'entry' => null, 'messages' => []];
        }
        try {
            $last = $chat ? self::lastId((int) $chat->id) : 0;
            $r = AccountTransaction::undoAs(['admin_id' => (int) ($actor['admin_id'] ?? 0), 'via' => ($actor['via'] ?? '') === 'app' ? 'app' : 'fix_chat'], $opId);
            $entry = $r['entry'] ?? null;
            // changed() already wrote into the chat that made the change; another chat gets its own line.
            if ($chat && (!$entry || (int) $entry['fix_chat'] !== (int) $chat->id || empty($r['ok']))) {
                self::add((int) $chat->id, 'sahdev', ChatService::assistantName(), (string) $r['message'], $entry ? [self::changeCard($entry)] : []);
            }

            return ['ok' => !empty($r['ok']), 'message' => (string) $r['message'], 'entry' => $entry, 'messages' => $chat ? self::messages((string) $chat->uuid, $last) : []];
        } finally {
            if ($chat) {
                self::release((int) $chat->id);
            }
        }
    }

    /**
     * 6.9.58: Redo from a chat (or the app's list): makes an undone change again while its hours last
     * (AccountTransaction::redoAs), and says so in this chat and in the chat that made it.
     */
    public static function redo(array $actor, string $uuid, int $opId): array
    {
        $chat = $uuid !== '' ? self::open((int) ($actor['admin_id'] ?? 0), $uuid) : null;
        if ($chat && !self::claim((int) $chat->id, 'Making change ' . $opId . ' again')) {
            return ['ok' => false, 'busy' => true, 'message' => self::busyText((int) $chat->id), 'entry' => null, 'messages' => []];
        }
        try {
            $last = $chat ? self::lastId((int) $chat->id) : 0;
            $r = AccountTransaction::redoAs(['admin_id' => (int) ($actor['admin_id'] ?? 0), 'via' => ($actor['via'] ?? '') === 'app' ? 'app' : 'fix_chat',
                'source_id' => $chat ? (int) $chat->id : 0], $opId);
            $entry = !empty($r['id']) ? AccountTransaction::entry((int) $r['id']) : null;
            $before = AccountTransaction::entry($opId);
            $text = (!empty($r['id']) ? 'Made again by ' . ($entry['by'] ?? '') . ': ' : '') . (string) $r['message'];
            $told = [];
            foreach ([$chat ? (int) $chat->id : 0, $before ? (int) $before['fix_chat'] : 0] as $to) {
                if ($to > 0 && !isset($told[$to]) && Capsule::table(self::CHATS)->where('id', $to)->exists()) {
                    $told[$to] = true;
                    self::add($to, 'sahdev', ChatService::assistantName(), $text, $entry ? [self::changeCard($entry)] : []);
                }
            }
            if ($entry) {
                self::push($entry, 'Change made again: ' . $entry['label']);
            }

            return ['ok' => !empty($r['ok']), 'message' => (string) $r['message'], 'entry' => $entry, 'messages' => $chat ? self::messages((string) $chat->uuid, $last) : []];
        } finally {
            if ($chat) {
                self::release((int) $chat->id);
            }
        }
    }

    /** 6.9.58: Skip: a step staff do not want; the next step can then be applied. */
    public static function skip(array $actor, string $uuid, string $key): array
    {
        $found = self::find($uuid, $key);
        if (!$found) {
            return ['ok' => false, 'message' => 'This fix is not in this chat.', 'messages' => []];
        }
        list($chat, $msg, $i, $card) = $found;
        // 6.9.93: a step that did not work can be skipped too, so staff decide whether the next steps still go ahead.
        if (!in_array($card['state'], ['new', 'refused'], true)) {
            return ['ok' => false, 'message' => 'This step is already ' . $card['state'] . '.', 'messages' => []];
        }
        $last = self::lastId((int) $chat->id);
        self::mark($msg, $i, ['state' => 'skipped']);
        self::add((int) $chat->id, 'sahdev', ChatService::assistantName(), AccountProposals::adminActor((int) ($actor['admin_id'] ?? 0)) . ' skipped '
            . ((int) ($card['step'] ?? 0) > 0 ? 'step ' . (int) $card['step'] . ': ' : '') . $card['title'] . '.', []);

        return ['ok' => true, 'message' => '', 'messages' => self::messages((string) $chat->uuid, $last)];
    }

    /**
     * 6.9.58: "Use this account": when a site is on more than one cPanel account, staff choose which one this chat
     * looks at and changes (0: back to the one the public DNS points to). Only an account the chat's newest site card
     * names can be chosen.
     */
    public static function useAccount(array $actor, string $uuid, int $serviceId): array
    {
        $chat = $uuid !== '' ? self::open((int) ($actor['admin_id'] ?? 0), $uuid) : null;
        if (!$chat) {
            return ['ok' => false, 'message' => 'There is no such chat.', 'messages' => []];
        }
        $copy = null;
        $card = null;
        foreach (Capsule::table(self::MESSAGES)->where('chat_id', (int) $chat->id)->where('role', 'sahdev')->orderBy('id', 'desc')->limit(60)->get(['cards_json']) as $m) {
            foreach ((array) json_decode((string) $m->cards_json, true) as $c) {
                if (($c['type'] ?? '') === 'site' && ($c['domain'] ?? '') === (string) $chat->domain) {
                    $card = $c;
                    break 2;
                }
            }
        }
        foreach ((array) ($card['copies'] ?? []) as $c) {
            if ((int) $c['service_id'] === $serviceId) {
                $copy = $c;
            }
        }
        if ($serviceId > 0 && !$copy) {
            return ['ok' => false, 'message' => 'This account is not one of those ' . ChatService::assistantName() . ' found for ' . $chat->domain . '. Ask about the site again first.', 'messages' => []];
        }
        if (!self::claim((int) $chat->id, 'Switching the account')) {
            return ['ok' => false, 'busy' => true, 'message' => self::busyText((int) $chat->id), 'messages' => []];
        }
        try {
            $last = self::lastId((int) $chat->id);
            Capsule::table(self::CHATS)->where('id', (int) $chat->id)->update(['service_id' => $serviceId, 'acct_json' => null, 'acct_at' => 0]);
            $who = AccountProposals::adminActor((int) ($actor['admin_id'] ?? 0));
            self::add((int) $chat->id, 'sahdev', ChatService::assistantName(), $serviceId > 0
                ? $who . ' chose cPanel account **' . $copy['account'] . '** on ' . $copy['server'] . '. From now on ' . ChatService::assistantName() . ' looks at and changes the copy of ' . $chat->domain . ' there.'
                    . (empty($copy['on_dns']) ? ' The public DNS does not point to this server, so visitors do not see this copy.' : '')
                : $who . ' went back to the account the public DNS points to.',
                [['type' => 'chips', 'items' => ['Check ' . $chat->domain . ' again', 'What is different in this copy?', 'Show the newest error lines']]]);

            return ['ok' => true, 'message' => '', 'messages' => self::messages((string) $chat->uuid, $last)];
        } finally {
            self::release((int) $chat->id);
        }
    }

    /** 6.9.58: what the page and the app show beside the messages: whether a request runs, and this chat's changes. */
    public static function state($chat, bool $lite = false): array
    {
        $now = AccountProposals::now();
        $busy = (int) ($chat->busy_until ?? 0) > $now;
        $out = ['busy' => $busy, 'busy_what' => $busy ? (string) ($chat->busy_what ?? '') : '', 'service_id' => (int) ($chat->service_id ?? 0)];

        return $lite ? $out : $out + ['changes' => array_map([self::class, 'changeCard'], self::chatChanges((int) $chat->id))];
    }

    /** 6.9.58: every change made or asked in this chat (apply, redo, undo), newest first, as the journal has it now. */
    public static function chatChanges(int $chatId): array
    {
        $ids = [];
        foreach (Capsule::table(self::MESSAGES)->where('chat_id', $chatId)->where('role', 'sahdev')->orderBy('id', 'desc')->limit(300)->get(['cards_json']) as $m) {
            foreach ((array) json_decode((string) $m->cards_json, true) as $c) {
                if ((int) ($c['op_id'] ?? 0) > 0) {
                    $ids[(int) $c['op_id']] = true;
                }
            }
        }
        $ids = array_keys($ids);
        rsort($ids);
        $out = [];
        foreach (array_slice($ids, 0, 50) as $id) {
            if ($e = AccountTransaction::entry((int) $id)) {
                $out[] = $e;
            }
        }

        return $out;
    }

    /** 6.9.58: the changes of this chat in lines for the AI: what is changed, undone, made again, or only a record. */
    public static function changesText(int $chatId): string
    {
        $lines = [];
        foreach (array_slice(self::chatChanges($chatId), 0, 15) as $e) {
            $lines[] = '- #' . $e['id'] . ' ' . $e['domain'] . ': ' . $e['label'] . ': ' . (AccountTransaction::STATUSES[$e['status']] ?? $e['status'])
                . ($e['undone_by'] !== '' ? ', undone by ' . $e['undone_by'] : '') . (!empty($e['redone_as']) ? ', made again as #' . $e['redone_as'] : '')
                . ($e['can_undo'] ? ', can be undone until ' . gmdate('j M H:i', (int) $e['undo_until']) . ' UTC'
                    : (!empty($e['can_redo']) ? ', can be made again until ' . gmdate('j M H:i', (int) $e['undo_until']) . ' UTC'
                        : (!empty($e['record_only']) ? ', only a record now (the ' . AccountTransaction::UNDO_HOURS . ' hours are over)' : '')));
        }

        return implode("\n", $lines);
    }
    /** A change was undone somewhere: the chat that made it shows it, and the staff app is told. */
    public static function changed(int $opId): void
    {
        try {
            $entry = AccountTransaction::entry($opId);
            if (!$entry) return;
            if ($entry['fix_chat'] > 0 && Capsule::schema()->hasTable(self::CHATS)) {
                self::add($entry['fix_chat'], 'sahdev', ChatService::assistantName(), 'Undone by ' . $entry['undone_by'] . ': ' . $entry['label'] . '.', [self::changeCard($entry)]);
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
                    'messages' => self::messages((string) $chat->uuid, (int) ($in['after_id'] ?? 0)), 'chats' => self::chats()] + self::state($chat);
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
            // 6.9.58: Redo, skipping a step, and choosing which account holds the site.
            case 'mobile_change_redo':
                return $done(self::redo($actor, $uuid, (int) ($in['op_id'] ?? 0)));
            case 'mobile_fix_skip':
                return $done(self::skip($actor, $uuid, (string) ($in['key'] ?? '')));
            case 'mobile_fix_use':
                return $done(self::useAccount($actor, $uuid, (int) ($in['service_id'] ?? 0)));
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
            $row = ['id' => (int) $m->id, 'role' => (string) $m->role, 'name' => (string) $m->name, 'text' => (string) $m->text, 'cards' => $cards, 'at' => (int) $m->created_at,
                'how' => (string) ($m->how ?? '')];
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
            'via' => $e['via_text'], 'at' => $e['at'], 'undo_until' => $e['undo_until'], 'can_undo' => $e['can_undo'], 'one_way' => $e['one_way'],
            'can_redo' => !empty($e['can_redo']), 'redone_as' => (int) ($e['redone_as'] ?? 0), 'redo_of' => (int) ($e['redo_of'] ?? 0), 'record_only' => !empty($e['record_only'])];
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
                $r = AccountProposals::offer($host, (string) $o['fix'], $input, $path, $sessionUuid, 0, ['by' => ChatService::assistantName() . ' (live chat)', 'tell' => false]);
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
                    'sender_name' => ChatService::assistantName(), 'message_text' => $text, 'action_card_json' => json_encode($card), 'created_at' => date('Y-m-d H:i:s')]);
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

    /** 6.9.82: a change the AI proposed through MCP connectors, as a step staff apply (McpChanges::apply runs it). */
    private static function mcpCard(array $step, string $domain, string $path, array $acct): array
    {
        $args = (array) ($step['arguments'] ?? []);
        $lines = [];
        foreach (array_slice($args, 0, 3, true) as $k => $v) {
            $lines[] = mb_strimwidth($k . ': ' . (is_scalar($v) ? (string) $v : json_encode($v)), 0, 300, '…');
        }
        $key = substr(hash('sha256', $domain . '|' . $path . '|mcp|' . $step['tool'] . '|' . json_encode($args)), 0, 16);

        return ['type' => 'fix', 'fix' => 'mcp', 'key' => $key, 'domain' => $domain, 'path' => $path, 'account' => (string) $acct['cp_user'],
            'server' => trim((string) (($acct['hostname'] ?? '') ?: ($acct['ipaddress'] ?? ''))),
            'title' => (string) ($step['summary'] ?? $step['tool']), 'why' => 'Through MCP: ' . (string) $step['tool'] . '. Sahdev Cloud keeps it and most changes can be undone for ' . AccountTransaction::UNDO_HOURS . ' hours.',
            'lines' => $lines, 'one_way' => false, 'undo_hours' => AccountTransaction::UNDO_HOURS, 'ready' => true, 'state' => 'new', 'customer_may' => false,
            'do' => ['domain' => $domain, 'path' => $path, 'fix' => 'mcp', 'service_id' => (int) $acct['service_id'],
                'mcp' => ['service_id' => (int) $acct['service_id'], 'cp_user' => (string) $acct['cp_user'], 'tool' => (string) $step['tool'], 'arguments' => $args, 'summary' => (string) ($step['summary'] ?? $step['tool'])]]];
    }

    /** 6.9.82: Apply on an MCP step: it runs through Sahdev Cloud and goes into the change history like any fix. */
    private static function applyMcp(array $actor, $chat, $msg, int $i, array $card): array
    {
        $adminId = (int) ($actor['admin_id'] ?? 0);
        if (($wait = self::earlierStep($msg, $card)) !== '') {
            return ['ok' => false, 'message' => $wait, 'messages' => []];
        }
        $last = self::lastId((int) $chat->id);
        $via = ($actor['via'] ?? '') === 'app' ? 'app' : 'fix_chat';
        $r = McpChanges::apply($adminId, (array) $card['do']['mcp'], ['via' => $via, 'source_id' => (int) $chat->id, 'domain' => (string) $card['do']['domain']]);
        // 6.9.93: a step Sahdev Cloud ran but that did not work is "Not applied", not "Applied".
        self::mark($msg, $i, ['state' => !empty($r['ok']) ? 'applied' : 'refused', 'op_id' => (int) $r['id']]);
        $entry = !empty($r['id']) ? AccountTransaction::entry((int) $r['id']) : null;
        $by = AccountProposals::adminActor($adminId) . ($via === 'app' ? ' (staff app)' : '');
        self::add((int) $chat->id, 'sahdev', ChatService::assistantName(), $by . ': ' . $r['message'], $entry ? [self::changeCard($entry)] : []);
        if ((int) $chat->ticket_id > 0 && $entry) {
            AccountProposals::send('AddTicketNote', ['ticketid' => (int) $chat->ticket_id, 'markdown' => true,
                'message' => ChatService::assistantName() . ': ' . $by . ' changed ' . $entry['domain'] . ' (' . $entry['label'] . '): ' . (AccountTransaction::STATUSES[$entry['status']] ?? $entry['status'])
                    . '. ' . $r['message']], self::adminUser($adminId));
        }
        if ($entry && in_array($entry['status'], ['stuck', 'failed'], true)) {
            self::push($entry, 'Change not made: ' . $entry['label']);
        }

        return ['ok' => !empty($r['ok']), 'message' => (string) $r['message'], 'messages' => self::messages((string) $chat->uuid, $last)];
    }

    /**
     * 6.9.58/6.9.93: why $card's step must wait ('' when it may run): an earlier step of the same answer still waits,
     * or did not work. A later step can depend on it (a backup before an overwrite), so staff skip that step first.
     */
    private static function earlierStep($msg, array $card): string
    {
        foreach ((array) json_decode((string) $msg->cards_json, true) as $c) {
            if (($c['type'] ?? '') !== 'fix' || (int) ($c['step'] ?? 0) <= 0 || (int) $c['step'] >= (int) ($card['step'] ?? 0)) {
                continue;
            }
            if (($c['state'] ?? '') === 'new') {
                return 'Do step ' . (int) $c['step'] . ' first (' . $c['title'] . '), or skip it.';
            }
            if (($c['state'] ?? '') === 'refused') {
                return 'Step ' . (int) $c['step'] . ' did not work (' . $c['title'] . '), and this step may depend on it. Ask ' . ChatService::assistantName() . ' for another way, or skip step '
                    . (int) $c['step'] . ' if this step is safe without it.';
            }
        }

        return '';
    }

    private static function card(array $o, array $s, string $domain, string $path): array
    {
        $input = (array) ($o['input'] ?? []);
        $key = substr(hash('sha256', $domain . '|' . $path . '|' . $o['fix'] . '|' . json_encode($input) . '|' . $o['expect']), 0, 16);
        $lines = [];
        foreach (array_slice((array) ($o['lines'] ?? []), 0, 3) as $line) {
            // [line number, text] of a changed .htaccess line, or (6.9.60) a line of new content.
            $lines[] = mb_strimwidth((string) (is_array($line) ? $line[1] : $line), 0, 300, '…');
        }
        $level = AccountProposals::level((string) $o['fix']);

        return ['type' => 'fix', 'fix' => (string) $o['fix'], 'key' => $key, 'domain' => $domain, 'path' => $path, 'account' => (string) $s['account'], 'server' => (string) $s['server'],
            'title' => (string) $o['title'], 'why' => (string) $o['why'], 'lines' => $lines, 'one_way' => !empty($o['one_way']),
            'undo_hours' => !empty($o['one_way']) ? 0 : AccountTransaction::UNDO_HOURS, 'ready' => !empty($s['ready']),
            'state' => $level === 'off' ? 'off' : 'new', 'customer_may' => $level === 'pin' || $level === 'pin_staff',
            'do' => ['domain' => $domain, 'path' => $path, 'fix' => (string) $o['fix'], 'input' => $input + ['expect' => (string) $o['expect']]]];
    }

    /** 6.9.58: takes the chat for one request; false while another request of this chat runs. */
    private static function claim(int $chatId, string $what): bool
    {
        if (!self::hasColumn('busy_until')) {
            return true;
        }
        $now = AccountProposals::now();
        $n = Capsule::table(self::CHATS)->where('id', $chatId)->where('busy_until', '<', $now)
            ->update(['busy_until' => $now + self::BUSY_SECONDS, 'busy_what' => mb_strimwidth($what, 0, 150, '…')]);
        if ($n > 0) {
            // The browser may stop waiting (a proxy's time limit); the work goes on and the page picks up the answer.
            @ignore_user_abort(true);
        }

        return $n > 0;
    }

    private static function release(int $chatId): void
    {
        if (self::hasColumn('busy_until')) {
            Capsule::table(self::CHATS)->where('id', $chatId)->update(['busy_until' => 0, 'busy_what' => '']);
        }
    }

    /** What the running request does now; the page shows it in its typing row. */
    private static function doing(int $chatId, string $what): void
    {
        if ($chatId > 0 && self::hasColumn('busy_until')) {
            Capsule::table(self::CHATS)->where('id', $chatId)->where('busy_until', '>', 0)->update(['busy_what' => mb_strimwidth($what, 0, 150, '…')]);
        }
    }

    private static function busyText(int $chatId): string
    {
        $what = (string) Capsule::table(self::CHATS)->where('id', $chatId)->value('busy_what');

        return ChatService::assistantName() . ' is still working on this chat' . ($what !== '' ? ' (' . $what . ')' : '') . '. Its answer shows here when it is done; send your next message then.';
    }

    private static function hasColumn(string $column, string $table = self::CHATS): bool
    {
        static $known = [];
        if (empty($known[$table . '.' . $column])) {
            try {
                $known[$table . '.' . $column] = Capsule::schema()->hasColumn($table, $column);
            } catch (\Throwable $e) {
                $known[$table . '.' . $column] = false;
            }
        }

        return $known[$table . '.' . $column];
    }

    /** For an apply or an offer: the account the card was made for, found again from this chat's saved account. */
    private static function seed($chat, array $card): void
    {
        $sid = (int) ($card['do']['service_id'] ?? 0);
        AccountGateway::$prefer = $sid;
        AccountGateway::$memo = [];
        $c = (array) json_decode((string) ($chat->acct_json ?? ''), true);
        if ($sid > 0 && (int) ($c['service_id'] ?? 0) === $sid && (int) ($chat->acct_at ?? 0) > AccountProposals::now() - self::ACCOUNT_SECONDS
            && ($found = AccountGateway::fromCache($c, (string) $card['do']['domain'], $sid))) {
            foreach (array_unique([0, (int) $chat->client_id]) as $scope) {
                AccountGateway::remember((string) $card['do']['domain'], $scope, $found);
            }
        }
    }

    /** 6.9.58: fix cards in the order they are best made, numbered when there are several. */
    private static function steps(array $cards): array
    {
        $fix = [];
        foreach ($cards as $i => $c) {
            if (($c['type'] ?? '') === 'fix') {
                $fix[] = [$c, self::STEP_ORDER[$c['fix'] ?? ''] ?? 55, $i];
            }
        }
        usort($fix, static function ($a, $b) { return $a[1] === $b[1] ? $a[2] - $b[2] : $a[1] - $b[1]; });
        $out = [];
        foreach ($fix as $k => $f) {
            $out[] = count($fix) > 1 ? ['step' => $k + 1, 'steps' => count($fix)] + $f[0] : $f[0];
        }

        return $out;
    }

    /** 6.9.58: suggestions under an answer: the AI's own first, then what fits the cards. A click adds one to the message box. */
    private static function chips(array $ai, array $fixes, string $domain): array
    {
        if ($domain === '') {
            return [];
        }
        $out = [];
        foreach ($ai as $c) {
            $c = trim(preg_replace('/\s+/', ' ', (string) $c), " \t\"'`*.");
            if ($c !== '' && mb_strlen($c) <= 80) {
                $out[] = $c;
            }
        }
        $out[] = count($fixes) > 1 ? 'Why this order of steps?' : (count($fixes) === 1 ? 'What exactly does this fix change?' : 'Read more of the account');
        $out[] = 'Check ' . $domain . ' again';
        $out[] = 'Show the newest error lines';
        $out[] = 'What changed in this chat?';
        $out[] = 'Find the account again';

        return array_slice(array_values(array_unique($out)), 0, 7);
    }

    /**
     * 6.9.58: where the site is: its public addresses and name servers, the cPanel account Sahdev uses (user,
     * server, address, client), and every other account that also holds it, each with "Use this account".
     */
    public static function siteCard(string $domain, array $found, bool $cached = false): array
    {
        $acct = (array) $found['acct'];
        $dns = (array) ($found['facts'] ?? AccountGateway::dnsFacts($domain));
        $names = [];
        $copies = [array_merge(['used' => true], self::copyOf($acct, !empty($acct['on_dns'])))];
        foreach ((array) ($acct['others'] ?? []) as $o) {
            $copies[] = ['used' => false, 'service_id' => (int) $o['service_id'], 'account' => (string) $o['cp_user'], 'server' => (string) $o['server'],
                'ip' => (string) ($o['ip'] ?? ''), 'client_id' => (int) ($o['client_id'] ?? 0), 'on_dns' => !empty($o['on_dns']), 'reseller' => (string) ($o['reseller'] ?? '')];
        }
        foreach ($copies as $i => $c) {
            $id = (int) $c['client_id'];
            if ($id > 0 && !isset($names[$id])) {
                $row = Capsule::table('tblclients')->where('id', $id)->first(['firstname', 'lastname', 'companyname']);
                $names[$id] = $row ? trim($row->firstname . ' ' . $row->lastname . ((string) $row->companyname !== '' ? ' (' . $row->companyname . ')' : '')) : '';
            }
            $copies[$i]['client'] = $id > 0 ? ($names[$id] ?? '') : '';
        }

        return ['type' => 'site', 'domain' => $domain, 'a' => $dns['a'], 'ns' => $dns['ns'], 'zone' => $dns['zone'], 'how' => $dns['how'],
            'chosen' => !empty($acct['chosen']), 'cached' => $cached, 'copies' => $copies, 'checked_at' => AccountProposals::now()];
    }

    private static function copyOf(array $acct, bool $onDns): array
    {
        return ['reseller' => (string) ($acct['reseller'] ?? ''), 'service_id' => (int) ($acct['service_id'] ?? 0), 'account' => (string) ($acct['cp_user'] ?? ''),
            'server' => trim((string) (($acct['hostname'] ?? '') ?: ($acct['ipaddress'] ?? ''))), 'ip' => AccountTransaction::ipOf($acct),
            'client_id' => (int) ($acct['client_id'] ?? 0), 'on_dns' => $onDns];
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
        // Read the cards now, not from the copy the caller holds: another step may have changed its card meanwhile.
        $cards = (array) json_decode((string) Capsule::table(self::MESSAGES)->where('id', (int) $msg->id)->value('cards_json'), true);
        $cards[$i] = $set + ($cards[$i] ?? []);
        Capsule::table(self::MESSAGES)->where('id', (int) $msg->id)->update(['cards_json' => json_encode($cards)]);
    }

    private static function add(int $chatId, string $role, string $name, string $text, array $cards, string $how = ''): void
    {
        $id = Capsule::table(self::MESSAGES)->insertGetId(['chat_id' => $chatId, 'role' => $role, 'name' => mb_strimwidth($name, 0, 120, '…'), 'text' => $text,
            'cards_json' => json_encode(array_values($cards)), 'created_at' => AccountProposals::now()] + ($how !== '' && self::hasColumn('how', self::MESSAGES) ? ['how' => $how] : []));
        // The same fix shown again replaces its older copy: find() returns the newest card with a key, so the older one must not keep its buttons.
        $keys = [];
        foreach ($cards as $c) {
            if (($c['type'] ?? '') === 'fix' && ($c['state'] ?? '') === 'new' && isset($c['do'])) {
                $keys[(string) ($c['key'] ?? '')] = true;
            }
        }
        if ($keys) {
            foreach (Capsule::table(self::MESSAGES)->where('chat_id', $chatId)->where('role', 'sahdev')->where('id', '<', $id)->orderBy('id', 'desc')->limit(100)->get(['id', 'cards_json']) as $m) {
                $old = (array) json_decode((string) $m->cards_json, true);
                foreach ($old as $i => $c) {
                    if (($c['type'] ?? '') === 'fix' && ($c['state'] ?? '') === 'new' && isset($keys[(string) ($c['key'] ?? '')])) {
                        $old[$i]['state'] = 'superseded';
                        Capsule::table(self::MESSAGES)->where('id', (int) $m->id)->update(['cards_json' => json_encode($old)]);
                    }
                }
            }
        }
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
