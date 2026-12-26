<?php
namespace SahdevCloud\Lib;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

use WHMCS\Database\Capsule;

require_once __DIR__ . '/ClientPin.php';
require_once __DIR__ . '/ClientAccess.php';

/**
 * A change in a customer's hosting account that the customer approves (the customer PIN).
 *
 *   1. Staff offer one change from Site Fixes in a ticket or a chat (offer()). The offer says what changes, whether
 *      it can be undone (48 hours) or not, and ends after OFFER_HOURS.
 *   2. The customer, logged in to the client area (first lock), uses their standing PIN from Support > Hosting Access
 *      & PIN (ClientAccess, 6.9.41; one per allowed user, unique across clients).
 *   3. The PIN (second lock) is typed on the approval page, in a ticket reply from the client area, or in the chat
 *      (approve()). A PIN in an emailed reply is refused and replaced. Three wrong PINs pause approvals (ClientPin).
 *   4. The change runs after the answer is sent (soon(), else the cron), through the same transaction as a staff
 *      click (AccountFixes::apply), with the account checked against the client again. The result is written back
 *      where the offer was made (receipt()).
 *
 * Who may make each kind of change is a setting (levels): nobody, staff only, staff or the customer with a PIN
 * (default), or the customer with a PIN and then staff. Other users of a client account approve only when the
 * account owner allows them (ACL table). Undo of a change is a proposal of its own and needs its own PIN.
 */
final class AccountProposals
{
    const TABLE = 'tblsahdevcli_account_proposals';
    const ACL = 'tblsahdevcli_client_acl';
    const SETTINGS = 'tblsahdevcli_account_settings';

    const OFFER_HOURS = 24;
    /** An approved change that did not start within this time is started by the cron. */
    const START_AFTER = 120;
    /** A change still "running" after this time was interrupted; the cron closes it from the journal. */
    const STALE_AFTER = 900;

    const KINDS = [
        'php_version' => 'PHP version', 'php_ini' => 'PHP settings', 'https' => 'Redirect to HTTPS',
        'htaccess' => 'Switch off a line in .htaccess', 'node_app' => 'Node app on or off', 'node_restart' => 'Restart a Node app',
        'node_deps' => 'Install the packages of a Node app', 'autossl' => 'Free certificate check', 'db_repair' => 'Repair a database',
        'wp_db' => 'Point WordPress to the account\'s copy of its database',
        'db_password' => 'Set a database user\'s password to the one WordPress uses',
        'index' => 'Put back a site\'s missing start page (index.php)',
        'plugin_off' => 'Switch off a WordPress plugin that stops the site', 'dropin_off' => 'Switch off a WordPress must-use plugin or drop-in',
        'wp_memory' => 'WordPress memory limit (WP_MEMORY_LIMIT)', 'wp_url' => 'WordPress address (WP_HOME and WP_SITEURL)',
        'dir_index' => 'Open index.php before a placeholder index.html',
        'mode' => 'Permissions of a file or folder (SSH)', 'owner' => 'Give files of root or nobody back (root helper)',
        'proc_stop' => 'Stop a process of the account (root helper)',
        'mcp' => 'A fix Autopilot found and offers in its ticket reply', 'undo' => 'Undo a change',
    ];

    /** 6.9.60: a kind's level until the owner sets one; the others start at "pin". An address can differ on purpose (an alias). */
    const DEFAULT_LEVELS = ['wp_url' => 'staff', 'mcp' => 'staff'];

    const LEVELS = [
        'off' => 'Nobody',
        'staff' => 'Staff only',
        'pin' => 'Staff, or the customer with a PIN',
        'pin_staff' => 'The customer with a PIN, then staff',
    ];

    const STATUSES = [
        'offered' => 'Waiting for the customer', 'waiting' => 'Approved by the customer, waiting for staff',
        'approved' => 'Approved, starting', 'running' => 'Running', 'done' => 'Done', 'failed' => 'Not done',
        'declined' => 'Declined by the customer', 'expired' => 'Offer ended', 'withdrawn' => 'Withdrawn by staff',
    ];

    /** The same states in words for the client; staff actions are not named. */
    const CLIENT_STATUSES = [
        'offered' => 'Waiting for your approval', 'waiting' => 'Approved, our support team starts it', 'approved' => 'Approved, starting now', 'running' => 'Running now',
        'done' => 'Finished', 'failed' => 'Not done', 'declined' => 'You declined it', 'expired' => 'The offer has ended', 'withdrawn' => 'No longer offered',
    ];

    /** Test seam: the client-area user, [] for nobody logged in; null reads WHMCS. */
    public static $who = null;
    /** Test seam: replaces localAPI(command, params, admin). */
    public static $api = null;

    public static function now(): int
    {
        return AccountTransaction::$now !== null ? (int) AccountTransaction::$now : time();
    }

    public static function ensureSchema(): void
    {
        try {
            $schema = Capsule::schema();
            if (!$schema->hasTable(self::TABLE)) {
                $schema->create(self::TABLE, function ($t) {
                    $t->engine = 'InnoDB';
                    $t->increments('id');
                    $t->integer('client_id')->unsigned()->index();
                    $t->integer('service_id')->unsigned()->default(0);
                    $t->string('domain', 255)->default('');
                    $t->string('path', 255)->default('/');
                    $t->string('fix', 24);
                    $t->text('input')->nullable();
                    $t->string('label', 255)->default('');
                    $t->boolean('one_way')->default(0);
                    $t->integer('undo_of')->unsigned()->default(0);
                    $t->integer('ticket_id')->unsigned()->default(0)->index();
                    $t->string('chat_uuid', 64)->default('');
                    $t->string('status', 16)->default('offered')->index();
                    $t->integer('admin_id')->unsigned()->default(0);
                    $t->string('created_by', 128)->default('');
                    $t->integer('created_at')->unsigned()->default(0);
                    $t->integer('expires_at')->unsigned()->default(0);
                    // Only an HMAC of the PIN (ClientPin::hash), bound to this row and to the user it was given to.
                    $t->string('pin_hash', 64)->default('');
                    $t->integer('pin_user_id')->unsigned()->default(0);
                    $t->integer('pin_expires_at')->unsigned()->default(0);
                    $t->integer('approved_user_id')->unsigned()->default(0);
                    $t->string('approved_by', 128)->default('');
                    $t->string('approved_via', 16)->default('');
                    $t->integer('approved_at')->unsigned()->default(0);
                    $t->integer('touched_at')->unsigned()->default(0);
                    $t->integer('op_id')->unsigned()->default(0);
                    $t->string('result', 255)->default('');
                    $t->text('events')->nullable();
                    // 6.10.39: what Autopilot wrote to the client about the cause, and after the change; the client's history shows it.
                    $t->text('said_before')->nullable();
                    $t->text('said_after')->nullable();
                });
            } else {
                foreach (['said_before', 'said_after'] as $column) {
                    if (!$schema->hasColumn(self::TABLE, $column)) {
                        $schema->table(self::TABLE, function ($t) use ($column) { $t->text($column)->nullable(); });
                    }
                }
            }
            if (!$schema->hasTable(self::ACL)) {
                $schema->create(self::ACL, function ($t) {
                    $t->engine = 'InnoDB';
                    $t->integer('client_id')->unsigned();
                    $t->integer('user_id')->unsigned();
                    $t->boolean('can_approve')->default(0);
                    $t->boolean('can_undo')->default(0);
                    $t->primary(['client_id', 'user_id']);
                });
            }
            if (!$schema->hasTable(self::SETTINGS)) {
                $schema->create(self::SETTINGS, function ($t) {
                    $t->engine = 'InnoDB';
                    $t->string('name', 64)->primary();
                    $t->text('value')->nullable();
                });
            }
        } catch (\Throwable $e) {
            // Without the tables offers and approvals refuse; nothing else depends on them.
        }
    }

    /** Reads a stored setting ('' when absent), or writes it when $value is given. */
    public static function setting(string $name, ?string $value = null): string
    {
        if ($value !== null) {
            Capsule::table(self::SETTINGS)->updateOrInsert(['name' => $name], ['value' => $value]);

            return $value;
        }

        return (string) Capsule::table(self::SETTINGS)->where('name', $name)->value('value');
    }

    /** @return array{levels:array} levels: kind => key of LEVELS (default "pin") */
    public static function policy(): array
    {
        $raw = [];
        try {
            $raw = (array) json_decode(self::setting('policy'), true);
        } catch (\Throwable $e) {
        }
        $levels = [];
        foreach (self::KINDS as $kind => $label) {
            $level = (string) ($raw['levels'][$kind] ?? (self::DEFAULT_LEVELS[$kind] ?? 'pin'));
            $levels[$kind] = isset(self::LEVELS[$level]) ? $level : 'pin';
        }

        return ['levels' => $levels];
    }

    public static function savePolicy(array $in): void
    {
        self::ensureSchema();
        $levels = [];
        foreach (self::KINDS as $kind => $label) {
            $level = (string) ($in['levels'][$kind] ?? (self::DEFAULT_LEVELS[$kind] ?? 'pin'));
            $levels[$kind] = isset(self::LEVELS[$level]) ? $level : 'pin';
        }
        self::setting('policy', json_encode(['levels' => $levels]));
    }

    public static function level(string $kind): string
    {
        return self::policy()['levels'][$kind === 'redo' ? 'undo' : $kind] ?? 'off'; // one switch for both ways
    }

    // ------------------------------------------------------------------ staff

    /**
     * Offers one Site Fixes change to the customer in a ticket (its number as staff see it) or a chat (its code).
     *
     * @return array{ok:bool,message:string,id:int}
     */
    /**
     * @param array $opts 6.9.44: by (who offers, for the record; default the admin's name), tell (false: the caller shows the
     *                    offer itself, as the live chat's fix card does)
     */
    public static function offer(string $domain, string $fix, array $input, string $path, string $where, int $adminId, array $opts = []): array
    {
        self::ensureSchema();
        $no = static function (string $message) {
            return ['ok' => false, 'message' => $message, 'id' => 0];
        };
        if (!isset(self::KINDS[$fix]) || $fix === 'undo' || $fix === 'mcp') {
            return $no(ChatService::assistantName() . ' does not know this fix.');
        }
        $level = self::level($fix);
        if ($level !== 'pin' && $level !== 'pin_staff') {
            return $no('This change is set to "' . self::LEVELS[$level] . '", so it is not offered to customers. Change that under "Who may make each change".');
        }
        // 6.9.56: $where is a ticket (#ABC-123, a number or a link) or a live chat (its code or a link holding it);
        // $opts['chat'] adds a live chat to a ticket, so the offer is posted in both.
        $where = trim($where);
        $ticket = $chat = null;
        if ((string) ($opts['chat'] ?? '') !== '' && !($chat = self::findChat((string) $opts['chat']))) {
            return $no('There is no live chat with this code or link.');
        }
        if ($where !== '') {
            $asChat = self::findChat($where);
            if ($asChat && $chat && (int) $asChat->id !== (int) $chat->id) {
                return $no('Two different live chats were named. Choose one live chat, or put a ticket in the ticket box.');
            }
            $ticket = $asChat ? null : self::findTicket($where);
            $chat = $chat ?: $asChat;
            if (!$asChat && !$ticket) {
                return $no('There is no ticket "' . mb_strimwidth($where, 0, 80, '…') . '" and no live chat with this code or link.');
            }
        }
        if (!$ticket && !$chat) {
            return $no('Choose the ticket or the live chat where the customer should approve it.');
        }
        $clientId = (int) ($ticket ? $ticket->userid : $chat->client_id);
        if ($clientId <= 0 || ($ticket && $chat && (int) $chat->client_id !== $clientId)) {
            return $no($clientId <= 0 ? 'This ' . ($ticket ? 'ticket' : 'chat') . ' is not from a logged-in client, so nobody can approve a change in it.'
                : 'The ticket and the live chat belong to different clients.');
        }
        if ((int) ($opts['client_id'] ?? 0) > 0 && (int) $opts['client_id'] !== $clientId) {
            return $no('This ' . ($ticket ? 'ticket' : 'live chat') . ' belongs to another client than the one who owns the site.');
        }
        $plan = AccountFixes::plan($domain, $fix, $input, $path, $clientId);
        if (!$plan['ok']) {
            return $no($plan['message']);
        }
        if (empty($plan['s']['ready'])) {
            return $no('This server has not passed "Test this server" yet, so no change is offered on it.');
        }
        $now = self::now();
        $by = mb_strimwidth((string) ($opts['by'] ?? self::adminActor($adminId)), 0, 120, '…');
        // 6.9.56: db/user (wp_db) and file/from (index) were missing here, so a customer's approval of those failed.
        $keep = array_intersect_key($input, array_flip(['value', 'directive', 'dir', 'command', 'target', 'expect', 'db', 'user', 'file', 'from']));
        $id = (int) Capsule::table(self::TABLE)->insertGetId([
            'client_id' => $clientId, 'service_id' => (int) ($plan['acct']['service_id'] ?? 0), 'domain' => $plan['s']['host'],
            'path' => $plan['s']['path'], 'fix' => $fix, 'input' => json_encode($keep), 'label' => mb_strimwidth($plan['label'], 0, 250, '…'),
            'one_way' => $plan['one_way'] ? 1 : 0, 'ticket_id' => $ticket ? (int) $ticket->id : 0, 'chat_uuid' => $chat ? (string) $chat->session_uuid : '',
            'status' => 'offered', 'admin_id' => $adminId, 'created_by' => $by, 'created_at' => $now,
            'expires_at' => $now + self::OFFER_HOURS * 3600, 'touched_at' => $now, 'events' => json_encode([]),
        ]);
        $row = Capsule::table(self::TABLE)->where('id', $id)->first();
        if (($opts['tell'] ?? true) && !self::tell($row, self::offerText($row, $plan['s']['url'], $level), null, $chat ? self::offerText($row, $plan['s']['url'], $level, 'chat') : null)) {
            Capsule::table(self::TABLE)->where('id', $id)->update(['status' => 'withdrawn', 'result' => 'The offer could not be posted.']);

            return $no('The offer could not be posted in the ' . ($ticket ? 'ticket' : 'chat') . ', so nothing is offered.');
        }
        self::event($id, 'Offered by ' . $by);
        $in = array_filter([$ticket ? 'ticket #' . $ticket->tid : '', $chat ? 'the client\'s live chat' : '']);

        return ['ok' => true, 'id' => $id, 'ticket_id' => $ticket ? (int) $ticket->id : 0, 'ticket_tid' => $ticket ? (string) $ticket->tid : '',
            'chat_uuid' => $chat ? (string) $chat->session_uuid : '',
            'message' => 'Offered in ' . implode(' and ', $in) . '. The customer has ' . self::OFFER_HOURS . ' hours to approve it with a PIN.'];
    }

    /** 6.10.34: whether the steps Autopilot prepared can be offered in this ticket: one active service of the ticket's client. */
    public static function fits(int $ticketId, array $steps): bool
    {
        $service = (int) ($steps[0]['service_id'] ?? 0);
        foreach ($steps as $s) {
            if ((int) ($s['service_id'] ?? 0) !== $service || (string) ($s['tool'] ?? '') === '') {
                return false;
            }
        }
        $client = (int) Capsule::table('tbltickets')->where('id', $ticketId)->value('userid');

        return $steps && count($steps) <= 5 && $client > 0 && $service > 0 && in_array(self::level('mcp'), ['pin', 'pin_staff'], true)
            && strlen((string) json_encode($steps)) <= 60000 // the column holds 64 KB
            && Capsule::table('tblhosting')->where('id', $service)->where('userid', $client)->where('domainstatus', 'Active')->exists();
    }

    /**
     * 6.10.34: offers the fix Autopilot prepared; the caller puts the text under its reply. A newer offer replaces an older one.
     *
     * @return array{id:int,text:string}
     */
    public static function offerSteps(int $ticketId, array $steps, int $adminId): array
    {
        self::ensureSchema();
        if (!self::fits($ticketId, $steps)) {
            throw new \RuntimeException('The prepared change can no longer be offered.');
        }
        $now = self::now();
        $service = Capsule::table('tblhosting')->where('id', (int) $steps[0]['service_id'])->first(['id', 'userid', 'domain']);
        Capsule::table(self::TABLE)->where('ticket_id', $ticketId)->where('fix', 'mcp')->where('status', 'offered')
            ->update(['status' => 'withdrawn', 'result' => 'Replaced by a newer offer.', 'touched_at' => $now]);
        $names = array_map(static function ($s) { return trim((string) $s['summary']); }, $steps);
        $id = (int) Capsule::table(self::TABLE)->insertGetId([
            'client_id' => (int) $service->userid, 'service_id' => (int) $service->id, 'domain' => (string) $service->domain, 'fix' => 'mcp',
            'input' => json_encode($steps), 'label' => mb_strimwidth(implode('; ', $names), 0, 250, '…'), 'ticket_id' => $ticketId, 'status' => 'offered',
            'admin_id' => $adminId, 'created_by' => 'Autopilot', 'created_at' => $now, 'expires_at' => $now + self::OFFER_HOURS * 3600, 'touched_at' => $now, 'events' => json_encode([]),
        ]);
        self::event($id, 'Offered by Autopilot');
        $list = '';
        foreach ($names as $i => $n) {
            $list .= ($i + 1) . '. ' . $n . "\n";
        }

        return ['id' => $id, 'text' => "---\n\n**Your approval is needed**\n\n" . $list . "\nNothing changes until you approve it:\n\n"
            . "1. Open this page: " . self::link('approve', $id) . " (log in to your client area if asked).\n"
            . "2. Type your PIN of 6 digits there and approve. Your PIN is in your client area under Support > Hosting Access & PIN; that page emails you a code to show it.\n\n"
            . "You can also reply to this ticket from the client area with only **YES, PIN:** and the 6 digits. "
            . "Do not reply by email with your PIN: it is not used then, and it is changed. If you want something different, write that without the PIN. "
            . (self::level('mcp') === 'pin_staff' ? 'After your approval a member of our staff starts the change. ' : '')
            . 'We tell you the result here, and whether the change can be undone. This offer ends on ' . gmdate('j M Y H:i', $now + self::OFFER_HOURS * 3600) . ' UTC.'];
    }

    /** 6.10.34: the reply that should have carried the offer did not go out. */
    public static function dropOffer(int $id, string $why): void
    {
        Capsule::table(self::TABLE)->where('id', $id)->where('status', 'offered')->update(['status' => 'withdrawn', 'result' => mb_strimwidth($why, 0, 250, '…'), 'touched_at' => self::now()]);
    }

    /** 6.10.50: the client or staff switched Autopilot off: what it offered in this ticket ends. */
    public static function withdrawTicket(int $ticketId, string $why): void
    {
        if (Capsule::schema()->hasTable(self::TABLE)) {
            foreach (Capsule::table(self::TABLE)->where('ticket_id', $ticketId)->where('status', 'offered')->pluck('id')->all() as $id) {
                self::dropOffer((int) $id, $why);
            }
        }
    }

    /**
     * 6.10.34: a PIN alone approves nothing, the reply must also say yes. Unclear is no: "yes, but first ..." gets a question back.
     * shortcut: word lists for English, Hindi and Hinglish; other languages write YES, as the offer says. Add words when clients need them.
     */
    public static function affirms(string $message): bool
    {
        $t = mb_strtolower(html_entity_decode(strip_tags($message), ENT_QUOTES | ENT_HTML5), 'UTF-8');
        $t = str_replace('’', "'", (string) preg_replace('/^\s*>.*$/mu', '', $t)); // the quoted offer says "yes" too
        if (preg_match("/(?<![\\p{L}\\p{M}])(?:no|not|never|none|don'?t|do not|won'?t|can'?t|cannot|nope|[\\p{L}]+n't|stop|wait|cancel|hold|but|except|instead|unless|only if|before|first|later|if|nahi|nahin|mat|ruko|lekin|agar|नहीं|मत|रुको|लेकिन|अगर)(?![\\p{L}\\p{M}])/u", $t)) {
            return false; // [\p{L}]+n't: "haven't approved", "didn't agree", "isn't ok"
        }
        if (preg_match('/\?(?:\s|$)/u', $t)) {
            return false; // a question is not a clear yes: "is it ok to change it?"
        }

        return (bool) preg_match('/(?<![\p{L}\p{M}])(?:yes|yep|yeah|ok|okay|sure|approved?|agreed?|confirm(?:ed)?|accept(?:ed)?|go ahead|proceed|please (?:do|make|apply|fix)|haan|haanji|theek hai|thik hai|kar do|kardo|kar dijiye|हाँ|हां|ठीक है|कर दो|कर दीजिए)(?![\p{L}\p{M}])/u', $t);
    }

    /**
     * 6.9.56: a ticket as staff type or paste it: #ABC-123456, ABC-123456, the number alone, WHMCS's own ticket id,
     * or a link to it (the client area's viewticket.php?tid=, the admin area's supporttickets.php?...id=).
     */
    public static function findTicket(string $ref)
    {
        $ref = trim($ref);
        $cols = ['id', 'tid', 'userid', 'title', 'status'];
        if (preg_match('/[?&]tid=([A-Za-z0-9-]{1,20})/', $ref, $m)) {
            $ref = $m[1];
        } elseif (preg_match('/supporttickets\.php\?\S*?\bid=(\d{1,10})/', $ref, $m)) {
            return Capsule::table('tbltickets')->where('id', (int) $m[1])->first($cols);
        }
        $ref = ltrim($ref, "# \t");
        if (!preg_match('/^[A-Za-z0-9-]{1,20}$/D', $ref)) {
            return null;
        }
        $t = Capsule::table('tbltickets')->where('tid', $ref)->first($cols);

        return $t ?: (ctype_digit($ref) ? Capsule::table('tbltickets')->where('id', (int) $ref)->first($cols) : null);
    }

    /**
     * 6.9.56: a client live chat by its code or any link that holds it (the live chat console, the staff app, Sahdev
     * Cloud). Codes are "chat_" and 32 hex digits; older ones are UUIDs. Before 6.9.56 only UUIDs were matched.
     */
    public static function findChat(string $ref)
    {
        if (!preg_match('/chat_[a-f0-9]{32}|[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}/i', $ref, $m)) {
            return null;
        }

        return Capsule::table('tblsahdevcli_chat_sessions')->where('session_uuid', strtolower($m[0]))->first(['id', 'session_uuid', 'client_id']);
    }

    /** The client's open tickets (not Closed) and live chats (active or taken over), newest first: what staff bind an offer to. */
    public static function places(int $clientId): array
    {
        $tickets = $chats = [];
        if ($clientId <= 0) {
            return ['tickets' => [], 'chats' => []];
        }
        try {
            foreach (Capsule::table('tbltickets')->where('userid', $clientId)->where('status', '!=', 'Closed')->orderBy('lastreply', 'desc')->limit(20)
                ->get(['id', 'tid', 'title', 'status', 'lastreply', 'did']) as $t) {
                $tickets[] = ['id' => (int) $t->id, 'tid' => (string) $t->tid, 'title' => (string) $t->title, 'status' => (string) $t->status, 'at' => (string) $t->lastreply];
            }
            // 6.9.58: the newest closed ones too (a client whose tickets are all closed got an empty list); the offer
            // reply reopens the ticket.
            foreach (Capsule::table('tbltickets')->where('userid', $clientId)->where('status', 'Closed')->orderBy('lastreply', 'desc')->limit(5)
                ->get(['id', 'tid', 'title', 'status', 'lastreply']) as $t) {
                $tickets[] = ['id' => (int) $t->id, 'tid' => (string) $t->tid, 'title' => (string) $t->title, 'status' => 'Closed (a reply reopens it)', 'at' => (string) $t->lastreply, 'closed' => true];
            }
        } catch (\Throwable $e) {
            // no tickets listed; staff can still type a number
        }
        try {
            foreach (Capsule::table('tblsahdevcli_chat_sessions')->where('client_id', $clientId)->where('session_type', 'client_livechat')
                ->whereIn('status', ['active', 'taken_over'])->orderBy('id', 'desc')->limit(10)->get(['session_uuid', 'title', 'status', 'last_message_at', 'created_at']) as $c) {
                $chats[] = ['uuid' => (string) $c->session_uuid, 'title' => (string) ($c->title ?? ''), 'status' => (string) $c->status,
                    'at' => (string) (($c->last_message_at ?? '') ?: ($c->created_at ?? ''))];
            }
        } catch (\Throwable $e) {
            // no chats listed
        }

        return ['tickets' => $tickets, 'chats' => $chats];
    }

    /** The support departments, for a new ticket. */
    public static function departments(): array
    {
        $out = [];
        try {
            foreach (Capsule::table('tblticketdepartments')->orderBy('order')->orderBy('id')->get(['id', 'name']) as $d) {
                $out[] = ['id' => (int) $d->id, 'name' => (string) $d->name];
            }
        } catch (\Throwable $e) {
            // none listed: WHMCS picks
        }

        return $out;
    }

    /**
     * 6.9.56: a new ticket for the client, opened by the admin, when staff named no ticket and no chat. The department
     * is the one given, else the one of the client's newest ticket, else the first.
     *
     * @return array{ok:bool,id:int,tid:string,message:string}
     */
    public static function openTicket(int $clientId, string $domain, int $adminId, int $deptId = 0): array
    {
        $deps = array_column(self::departments(), 'id');
        if (!in_array($deptId, $deps, true)) {
            $last = (int) Capsule::table('tbltickets')->where('userid', $clientId)->orderBy('id', 'desc')->value('did');
            $deptId = in_array($last, $deps, true) ? $last : (int) ($deps[0] ?? 0);
        }
        if ($deptId <= 0) {
            return ['ok' => false, 'id' => 0, 'tid' => '', 'message' => 'WHMCS has no support department to open a ticket in.'];
        }
        $r = self::api('OpenTicket', ['deptid' => $deptId, 'clientid' => $clientId, 'subject' => 'A fix for ' . $domain . ' is ready for your approval',
            'message' => 'Our team looked at ' . $domain . ' and has a fix ready. What it changes, and how to approve it with your PIN, follows in the next reply.',
            'priority' => 'Medium', 'markdown' => true, 'admin' => true], self::adminName($adminId));
        if (($r['result'] ?? '') !== 'success' || (int) ($r['id'] ?? 0) <= 0) {
            return ['ok' => false, 'id' => 0, 'tid' => '', 'message' => 'WHMCS did not open the ticket: ' . (string) ($r['message'] ?? 'no answer')];
        }

        return ['ok' => true, 'id' => (int) $r['id'], 'tid' => (string) ($r['tid'] ?? Capsule::table('tbltickets')->where('id', (int) $r['id'])->value('tid')), 'message' => ''];
    }

    /**
     * 6.9.56: the client's live chat to post in: their newest open one, else a new one. The widget resumes a logged-in
     * client's newest open chat, so the message is there the next time they open it, whether or not they are online.
     */
    public static function clientChat(int $clientId, string $domain): string
    {
        $open = Capsule::table('tblsahdevcli_chat_sessions')->where('client_id', $clientId)->where('session_type', 'client_livechat')
            ->whereIn('status', ['active', 'taken_over'])->orderBy('id', 'desc')->value('session_uuid');
        if ($open) {
            return (string) $open;
        }
        $uuid = 'chat_' . bin2hex(random_bytes(16));
        $now = date('Y-m-d H:i:s');
        Capsule::table('tblsahdevcli_chat_sessions')->insert(['session_uuid' => $uuid, 'session_type' => 'client_livechat', 'admin_id' => 0, 'client_id' => $clientId,
            'status' => 'active', 'title' => mb_strimwidth('Fix for ' . $domain, 0, 250, '…'), 'source_domain' => 'Sahdev', 'metadata_json' => json_encode(['opened_by' => 'sahdev_fix']),
            'last_message_at' => $now, 'created_at' => $now, 'updated_at' => $now]);

        return $uuid;
    }

    /** "The customer with a PIN, then staff": staff start a change the customer approved. */
    public static function staffRun(int $id, int $adminId): array
    {
        $claimed = Capsule::table(self::TABLE)->where('id', $id)->where('status', 'waiting')->update(['status' => 'approved', 'touched_at' => self::now()]);
        if (!$claimed) {
            return ['ok' => false, 'status' => 'refused', 'id' => 0, 'message' => 'This change is not waiting for staff.', 'steps' => []];
        }
        self::event($id, 'Started by admin ' . $adminId);

        return self::run($id, 'admin ' . $adminId);
    }

    public static function withdraw(int $id, int $adminId): array
    {
        $n = Capsule::table(self::TABLE)->where('id', $id)->whereIn('status', ['offered', 'waiting'])
            ->update(['status' => 'withdrawn', 'pin_hash' => '', 'touched_at' => self::now()]);
        if ($n) {
            self::event($id, 'Withdrawn by admin ' . $adminId);
        }

        return ['ok' => (bool) $n, 'message' => $n ? 'Withdrawn: the customer can no longer approve it.' : 'Only an offer that is still open can be withdrawn.'];
    }

    /** The latest proposals for the Site Fixes page, those waiting for staff first. */
    public static function forStaff(int $limit = 20): array
    {
        try {
            if (!Capsule::schema()->hasTable(self::TABLE)) {
                return [];
            }
            $rows = [];
            foreach (['=', '!='] as $is) {
                foreach (Capsule::table(self::TABLE)->where('status', $is, 'waiting')->orderBy('id', 'desc')->limit($limit)->get() as $row) {
                    $rows[] = $row;
                }
            }

            return array_slice($rows, 0, $limit);
        } catch (\Throwable $e) {
            return [];
        }
    }

    // --------------------------------------------------------------- customer

    /**
     * The logged-in client-area user and the client account they act for, or null. Needs WHMCS 8 (users), so an
     * emailed reply (no session) never has one.
     *
     * @return array|null user_id, client_id, owner, tickets (may read the account's tickets), name, masquerade (an admin logged in as the client)
     */
    public static function who(): ?array
    {
        if (self::$who !== null) {
            return self::$who ?: null;
        }
        if (!class_exists('\WHMCS\Authentication\CurrentUser')) {
            return null;
        }
        try {
            $current = new \WHMCS\Authentication\CurrentUser();
            $user = $current->user();
            $client = $current->client();
            if (!$user || !$client) {
                return null;
            }
            $link = Capsule::table('tblusers_clients')->where('auth_user_id', (int) $user->id)->where('client_id', (int) $client->id)->first();
            if (!$link) {
                return null;
            }
            $name = trim((string) $user->first_name . ' ' . (string) $user->last_name);

            return ['user_id' => (int) $user->id, 'client_id' => (int) $client->id, 'owner' => !empty($link->owner),
                'tickets' => in_array('tickets', array_map('trim', explode(',', (string) ($link->permissions ?? ''))), true),
                'name' => $name !== '' ? $name : (string) $user->email,
                'masquerade' => method_exists($current, 'isMasqueradingAdmin') && $current->isMasqueradingAdmin()];
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** The account owner always may; another user only when the owner allowed it. An admin logged in as the client never. */
    public static function may(array $who, string $right): bool
    {
        if (!empty($who['masquerade'])) {
            return false;
        }
        if (!empty($who['owner'])) {
            return true;
        }

        return (bool) Capsule::table(self::ACL)->where('client_id', (int) $who['client_id'])->where('user_id', (int) $who['user_id'])
            ->value($right === 'undo' ? 'can_undo' : 'can_approve');
    }

    /** One proposal of this user's client account, or null. */
    public static function find(int $id, array $who)
    {
        return Capsule::table(self::TABLE)->where('id', $id)->where('client_id', (int) $who['client_id'])->first();
    }

    /** Why this user cannot approve this proposal now, or '' when they can. */
    public static function blocked($row, array $who): string
    {
        if (!empty($who['masquerade'])) {
            return 'You are logged in as this client from the admin area. Only the customer can approve a change.';
        }
        if (!self::may($who, $row->fix === 'undo' ? 'undo' : 'approve')) {
            return 'The owner of this account has not allowed you to ' . ($row->fix === 'undo' ? 'undo' : 'approve') . ' changes. They can allow it under Support > Hosting Access & PIN.';
        }
        if ($row->status !== 'offered') {
            return 'This change is no longer waiting for approval (' . lcfirst(self::CLIENT_STATUSES[$row->status] ?? 'Closed') . ').';
        }
        if ((int) $row->expires_at <= self::now()) {
            return 'This offer has ended. Ask us to offer it again.';
        }
        $level = self::level((string) $row->fix);
        if ($level !== 'pin' && $level !== 'pin_staff') {
            return 'This kind of change is no longer approved by customers.';
        }
        $until = ClientPin::lockedUntil((int) $row->client_id);

        return $until ? 'Too many wrong PINs. Approvals for this account are paused until ' . gmdate('H:i', $until) . ' UTC.' : '';
    }

    /**
     * Checks the user's standing PIN and approves one offered change of their client account.
     *
     * $id names the change (the approval page). From a ticket or a chat the caller passes the one change open there.
     * The PIN is checked first, so a wrong PIN counts even when nothing is open.
     *
     * @param string $via "page", "ticket" or "chat"
     * @return array{ok:bool,message:string,id:int}
     */
    public static function approve(array $who, string $pin, string $via, int $id): array
    {
        $no = static function (string $message) {
            return ['ok' => false, 'message' => $message, 'id' => 0];
        };
        $clientId = (int) $who['client_id'];
        if (!empty($who['masquerade'])) {
            return $no('You are logged in as this client from the admin area. Only the customer can approve a change.');
        }
        $wrong = self::pinProblem($who, $pin, $via, $id);
        if ($wrong !== '') {
            return $no($wrong);
        }
        $now = self::now();
        $match = $id > 0 ? self::find($id, $who) : null;
        if (!$match) {
            return $no('Your PIN is right, but there is no such change waiting for this account.');
        }
        $why = self::blocked($match, $who);
        if ($why !== '') {
            return $no($why);
        }
        $next = self::level((string) $match->fix) === 'pin_staff' ? 'waiting' : 'approved';
        $n = Capsule::table(self::TABLE)->where('id', $match->id)->where('status', 'offered')
            ->update(['status' => $next, 'approved_user_id' => (int) $who['user_id'], 'approved_by' => mb_strimwidth((string) $who['name'], 0, 120, '…'),
                'approved_via' => $via, 'approved_at' => $now, 'touched_at' => $now]);
        if (!$n) {
            return $no('This change was just approved.');
        }
        self::event((int) $match->id, 'Approved with the PIN (' . $via . ') by ' . $who['name']);
        if ($next === 'waiting') {
            return ['ok' => true, 'id' => (int) $match->id, 'message' => 'Approved. A member of our staff starts the change: ' . $match->label . '.'];
        }
        self::soon((int) $match->id);

        return ['ok' => true, 'id' => (int) $match->id, 'message' => 'Approved. ' . ChatService::assistantName() . ' makes the change now: ' . $match->label . '. The result follows in a few minutes.'];
    }

    /** Checks and counts a typed PIN, the same for every place a customer approves in: why it is refused, or '' when it is right. */
    public static function pinProblem(array $who, string $pin, string $via, int $id = 0): string
    {
        $clientId = (int) $who['client_id'];
        $until = ClientPin::lockedUntil($clientId);
        if ($until) {
            return 'Too many wrong PINs. Approvals for this account are paused until ' . gmdate('H:i', $until) . ' UTC.';
        }
        if (ClientAccess::check($clientId, (int) $who['user_id'], $pin)) {
            ClientPin::clear($clientId);

            return '';
        }
        $wrong = ClientPin::wrong($clientId);
        if ($id > 0 && self::find($id, $who)) { // the id comes from the request: only this client's own proposal
            self::event($id, 'Wrong PIN (' . $via . ') from ' . $who['name']);
        }
        if ($wrong < ClientPin::WRONG_LIMIT) {
            $left = ClientPin::WRONG_LIMIT - $wrong;

            return 'Wrong PIN. ' . $left . ' ' . ($left === 1 ? 'try' : 'tries') . ' left before approvals are paused for ' . (int) (ClientPin::COOLDOWN_SECONDS / 60) . ' minutes. '
                . 'Your PIN is under Support > Hosting Access & PIN.';
        }
        self::lockout($clientId, $who, $via);

        return 'Wrong PIN ' . ClientPin::WRONG_LIMIT . ' times. Approvals for this account are paused for ' . (int) (ClientPin::COOLDOWN_SECONDS / 60) . ' minutes, and we emailed the account owner.';
    }

    /** The one change waiting in a ticket or a chat of this client: its id, 0 for none, -1 for more than one. */
    private static function openIn(int $clientId, int $ticketId, string $chatUuid): int
    {
        $q = Capsule::table(self::TABLE)->where('client_id', $clientId)->where('status', 'offered')->where('expires_at', '>', self::now());
        $ids = [];
        foreach (($ticketId > 0 ? $q->where('ticket_id', $ticketId) : $q->where('chat_uuid', $chatUuid))->get(['id']) as $r) {
            $ids[] = (int) $r->id;
        }

        return count($ids) === 1 ? (int) $ids[0] : (count($ids) ? -1 : 0);
    }

    /** Lets other parts send through WHMCS the same way (and the same test seam). */
    public static function send(string $command, array $params, string $admin = ''): array
    {
        return self::api($command, $params, $admin);
    }

    public static function decline(int $id, array $who): array
    {
        $row = self::find($id, $who);
        if (!$row || !empty($who['masquerade']) || !self::may($who, $row->fix === 'undo' ? 'undo' : 'approve')) {
            return ['ok' => false, 'message' => 'You cannot decline this change.'];
        }
        $n = Capsule::table(self::TABLE)->where('id', $id)->where('status', 'offered')->update(['status' => 'declined', 'pin_hash' => '', 'touched_at' => self::now()]);
        if ($n) {
            self::event($id, 'Declined by ' . $who['name']);
        }

        return ['ok' => (bool) $n, 'message' => $n ? 'Declined. Nothing was changed.' : 'This change is no longer open.'];
    }

    /** The customer's Undo button: a proposal of its own for one kept change of this account, approved with a PIN. */
    public static function askUndo(int $opId, array $who, array $where = []): array
    {
        return self::askBack('undo', $opId, $who, $where);
    }

    /** 6.10.39: the customer's Redo button, for a change a customer undid. It makes a change, so it needs the right to approve one. */
    public static function askRedo(int $opId, array $who): array
    {
        return self::askBack('redo', $opId, $who, []);
    }

    private static function askBack(string $fix, int $opId, array $who, array $where): array
    {
        $undo = $fix === 'undo';
        $no = static function (string $message) {
            return ['ok' => false, 'message' => $message, 'id' => 0];
        };
        self::ensureSchema();
        $op = Capsule::table(AccountTransaction::TABLE)->where('id', $opId)->where('client_id', (int) $who['client_id'])->first();
        if (!$op) {
            return $no('There is no such change on this account.');
        }
        if ($op->status !== ($undo ? 'kept' : 'undone') || (int) $op->undo_until <= self::now()) {
            return $no($undo ? 'This change can no longer be undone.' : 'This change can no longer be made again.');
        }
        if (!$undo && Capsule::table(AccountTransaction::TABLE)->where('redo_of', $opId)->value('id')) {
            return $no('This change was already made again. You find that one in your history.');
        }
        if (!($undo ? ChangeHistory::clientMay($op) : ChangeHistory::clientMayRedo($op))) {
            return $no('Only our support team can ' . ($undo ? 'undo this change' : 'make this change again') . '. Please ask us in a ticket.');
        }
        if (!empty($who['masquerade']) || !self::may($who, $undo ? 'undo' : 'approve')) {
            return $no('The owner of this account has not allowed you to ' . ($undo ? 'undo' : 'approve') . ' changes.');
        }
        $level = self::level($fix);
        if ($level !== 'pin' && $level !== 'pin_staff') {
            return $no('Undo from the client area is switched off. Please ask us in a ticket.');
        }
        $open = Capsule::table(self::TABLE)->where('undo_of', $opId)->where('fix', $fix)->where('status', 'offered')->where('expires_at', '>', self::now())->value('id');
        if ($open) {
            return ['ok' => true, 'message' => '', 'id' => (int) $open];
        }
        $now = self::now();
        // 6.9.44: the receipt goes to the chat it was asked in, else where the change itself was approved.
        $from = ChangeHistory::offers([$op])[$opId] ?? null;
        $chatUuid = (string) ($where['chat_uuid'] ?? '');
        $ticketId = $chatUuid !== '' ? 0 : (int) ($where['ticket_id'] ?? ($from ? $from->ticket_id : 0));
        if ($chatUuid === '' && $ticketId === 0 && $from) {
            $chatUuid = (string) $from->chat_uuid;
        }
        $id = (int) Capsule::table(self::TABLE)->insertGetId([
            'client_id' => (int) $op->client_id, 'service_id' => (int) $op->service_id, 'domain' => (string) $op->domain, 'path' => '/',
            'fix' => $fix, 'input' => json_encode([]), 'label' => mb_strimwidth(($undo ? 'Undo: ' : 'Make again: ') . $op->label, 0, 250, '…'), 'one_way' => 0,
            'undo_of' => $opId, 'status' => 'offered', 'ticket_id' => $ticketId, 'chat_uuid' => $chatUuid, 'created_by' => mb_strimwidth('customer ' . $who['name'], 0, 120, '…'), 'created_at' => $now,
            'expires_at' => min($now + self::OFFER_HOURS * 3600, (int) $op->undo_until), 'touched_at' => $now, 'events' => json_encode([]),
        ]);
        self::event($id, ($undo ? 'Undo' : 'Redo') . ' asked by ' . $who['name']);

        return ['ok' => true, 'message' => '', 'id' => $id];
    }

    /**
     * TicketUserReply: a reply with "PIN:" is masked in WHMCS at once, whoever sent it. Then the PIN is checked when
     * the reply came from a logged-in client-area user of the ticket's client; an emailed reply never approves.
     */
    public static function ticketReply(int $ticketId, int $replyId, int $clientId): void
    {
        $q = Capsule::table('tblticketreplies')->where('tid', $ticketId);
        $reply = $replyId > 0 ? $q->where('id', $replyId)->first() : $q->where('userid', $clientId)->orderBy('id', 'desc')->first();
        if (!$reply || !preg_match('/\bPIN\s*[:=]\s*\d/i', (string) $reply->message)) {
            return;
        }
        $pin = ClientPin::find((string) $reply->message);
        self::maskReply($reply, ClientPin::mask((string) $reply->message));
        if (!Capsule::schema()->hasTable(self::TABLE)) {
            return;
        }
        $offer = Capsule::table(self::TABLE)->where('ticket_id', $ticketId)->where('client_id', $clientId)->orderBy('id', 'desc')->first();
        if (!$offer || $clientId <= 0) {
            return;
        }
        // The answer to a ticket reply goes to the ticket only, not also to the offer's live chat.
        $offer = (object) (['chat_uuid' => ''] + (array) $offer);
        $who = self::who();
        if (!$who || (int) $who['client_id'] !== $clientId) {
            // The PIN travelled by email and may sit in mail copies: it is replaced, so it never works again.
            // Every PIN in the reply travelled, not only a lone one (ClientPin::find gives '' for two or more).
            $user = 0;
            preg_match_all(ClientPin::PATTERN, (string) $reply->message, $m);
            foreach (array_unique($m[1]) as $p) {
                $u = ClientAccess::owner($clientId, $p);
                if ($u > 0) {
                    ClientAccess::replace($clientId, $u);
                    self::event((int) $offer->id, 'A PIN came in a reply without a client-area login; that user\'s PIN was replaced');
                    $user = $u;
                }
            }
            self::tell($offer, ChatService::assistantName() . ' did not use the PIN in this reply: it did not come from a logged-in client area (for example it came by email). '
                . ($user > 0 ? 'Because it travelled by email, that PIN no longer works; the new one is under Support > Hosting Access & PIN. ' : '')
                . 'Please approve on this page instead: ' . self::link('approve', (int) $offer->id));

            return;
        }
        if ($pin === '') {
            self::tell($offer, ChatService::assistantName() . ' found no PIN of 6 digits in this reply. Please write PIN: followed by the 6 digits.');

            return;
        }
        $id = self::openIn($clientId, $ticketId, '');
        if ($id !== 0 && !self::affirms((string) $reply->message)) {
            self::tell($offer, 'Nothing was changed: your reply has a PIN, but not a clear yes. To approve the change as offered, open ' . self::link('approve', (int) $offer->id) . ' and type your PIN there, or reply with only **YES, PIN:** and your 6 digits. '
                . 'If you want something different, write that without the PIN.');

            return;
        }
        $r = $id < 0 ? ['message' => 'More than one change waits in this ticket. Please approve each on its own page: ' . self::link('changes')]
            : self::approve($who, $pin, 'ticket', $id);
        self::tell($offer, $r['message']);
    }

    /** A chat message with "PIN:": the reply to show. The message itself is stored masked by the caller. */
    public static function chatPin(int $sessionId, int $clientId, string $text): string
    {
        $session = Capsule::table('tblsahdevcli_chat_sessions')->where('id', $sessionId)->first(['client_id', 'session_uuid']);
        $who = self::who();
        if ($clientId <= 0 || !$session || (int) $session->client_id !== $clientId || !$who || (int) $who['client_id'] !== $clientId) {
            return 'To approve a change with a PIN, please log in to your client area first.';
        }
        $pin = ClientPin::find($text);
        if ($pin === '') {
            return ChatService::assistantName() . ' found no PIN of 6 digits in your message. Please write PIN: followed by the 6 digits.';
        }
        $id = self::openIn($clientId, 0, (string) $session->session_uuid);
        if ($id < 0) {
            return 'More than one change waits in this chat. Please approve each on its own page: ' . self::link('changes');
        }

        return self::approve($who, $pin, 'chat', $id)['message'];
    }

    // ---------------------------------------------------------------- running

    /** Runs an approved change after the answer went to the customer; the cron starts it when this does not happen. */
    public static function soon(int $id): void
    {
        if (self::$api !== null) {
            return; // tests start the change themselves
        }
        register_shutdown_function(static function () use ($id) {
            if (function_exists('fastcgi_finish_request')) {
                @fastcgi_finish_request();
            }
            @ignore_user_abort(true);
            @set_time_limit(300);
            try {
                self::run($id);
            } catch (\Throwable $e) {
                // The cron closes a change that stays "running".
            }
        });
    }

    /** Makes one approved change, once: the row is claimed first, so the cron and soon() never both run it. */
    public static function run(int $id, string $startedBy = ''): array
    {
        $now = self::now();
        $claimed = Capsule::table(self::TABLE)->where('id', $id)->where('status', 'approved')->update(['status' => 'running', 'touched_at' => $now]);
        if (!$claimed) {
            return ['ok' => false, 'status' => 'refused', 'id' => 0, 'message' => 'This change is not waiting to run.', 'steps' => []];
        }
        $row = Capsule::table(self::TABLE)->where('id', $id)->first();
        $by = 'customer ' . $row->approved_by . ' (PIN, ' . $row->approved_via . ')' . ($startedBy !== '' ? ', started by ' . $startedBy : '');
        try {
            if ($row->fix === 'undo' || $row->fix === 'redo') {
                $op = Capsule::table(AccountTransaction::TABLE)->where('id', (int) $row->undo_of)->where('client_id', (int) $row->client_id)->first();
                $r = $op ? ($row->fix === 'undo' ? AccountTransaction::undo((int) $row->undo_of, $by) : AccountTransaction::redo((int) $row->undo_of, $by))
                    : ['ok' => false, 'status' => 'refused', 'id' => 0, 'message' => 'There is no such change on this account.', 'steps' => []];
            } elseif ($row->fix === 'mcp') {
                $r = McpChanges::forCustomer($row, $by);
            } else {
                $via = ['page' => 'client_area', 'ticket' => 'ticket', 'chat' => 'client_chat'][(string) $row->approved_via] ?? 'client_area';
                $r = AccountFixes::apply((string) $row->domain, (string) $row->fix, (array) json_decode((string) $row->input, true), $by, (string) $row->path,
                    ['client_id' => (int) $row->client_id, 'source' => 'customer', 'source_id' => $id, 'via' => $via]);
            }
        } catch (\Throwable $e) {
            $r = ['ok' => false, 'status' => 'failed', 'id' => 0, 'message' => 'The change stopped with an error; nothing more was done.', 'steps' => []];
        }
        self::close($row, $r);

        return $r;
    }

    public static function cron(): void
    {
        try {
            if (!Capsule::schema()->hasTable(self::TABLE)) {
                return;
            }
            $now = self::now();
            Capsule::table(self::TABLE)->where('status', 'offered')->where('expires_at', '<=', $now)->update(['status' => 'expired', 'pin_hash' => '', 'touched_at' => $now]);
            Capsule::table(self::TABLE)->where('status', 'waiting')->where('approved_at', '<=', $now - self::OFFER_HOURS * 3600)
                ->update(['status' => 'expired', 'result' => 'No member of staff started it within ' . self::OFFER_HOURS . ' hours.', 'touched_at' => $now]);
            foreach (Capsule::table(self::TABLE)->where('status', 'approved')->where('touched_at', '<=', $now - self::START_AFTER)->orderBy('id')->limit(3)->get(['id']) as $row) {
                self::run((int) $row->id, 'the cron');
            }
            // Interrupted while running: the journal line says what happened (its own cron finishes it).
            foreach (Capsule::table(self::TABLE)->where('status', 'running')->where('touched_at', '<=', $now - self::STALE_AFTER)->limit(10)->get() as $row) {
                $op = $row->fix === 'undo' ? Capsule::table(AccountTransaction::TABLE)->where('id', (int) $row->undo_of)->first()
                    : ($row->fix === 'redo' ? self::redone((int) $row->undo_of) : Capsule::table(AccountTransaction::TABLE)->where('source', 'customer')->where('source_id', (int) $row->id)->orderBy('id', 'desc')->first());
                if ($op && $row->fix === 'undo' && $op->status === 'kept') {
                    $op = null; // the change is still kept: the undo never ran
                }
                $r = $op ? ['ok' => in_array($op->status, $row->fix === 'undo' ? ['undone'] : ['kept', 'done'], true), 'status' => (string) $op->status, 'id' => (int) $op->id,
                    'message' => (string) $op->result, 'steps' => (array) json_decode((string) $op->steps, true)]
                    : ['ok' => false, 'status' => 'failed', 'id' => 0, 'message' => 'The change was interrupted before it started; nothing was changed.', 'steps' => []];
                if ($op && $row->fix === 'mcp') {
                    // Several steps, one of them has a line: nobody knows how far it came.
                    $r = ['ok' => false, 'status' => 'stuck', 'message' => 'The change was interrupted. Check the account before trying again.'] + $r;
                }
                if ($op && in_array($op->status, ['open', 'undoing'], true)) {
                    continue; // still being finished by AccountTransaction::cron()
                }
                self::close($row, $r);
            }
        } catch (\Throwable $e) {
            ModuleLogger::warning('AccountProposals', $e->getMessage(), null);
        }
    }

    /** The line a redo made: its own, or the same one again for a change Sahdev Cloud keeps. Null when it did not come that far. */
    private static function redone(int $opId)
    {
        return Capsule::table(AccountTransaction::TABLE)->where('redo_of', $opId)->first()
            ?: Capsule::table(AccountTransaction::TABLE)->where('id', $opId)->where('status', '!=', 'undone')->first();
    }

    /** Proposals for the client-area pages. */
    public static function ofClient(int $clientId, int $limit = 20): array
    {
        try {
            $out = [];
            foreach (Capsule::schema()->hasTable(self::TABLE) ? Capsule::table(self::TABLE)->where('client_id', $clientId)->orderBy('id', 'desc')->limit($limit)->get() : [] as $row) {
                $out[] = $row;
            }

            return $out;
        } catch (\Throwable $e) {
            return [];
        }
    }

    public static function link(string $page, int $id = 0): string
    {
        $base = '';
        try {
            $base = class_exists('\WHMCS\Config\Setting') ? rtrim((string) \WHMCS\Config\Setting::getValue('SystemURL'), '/') . '/' : '';
        } catch (\Throwable $e) {
        }

        return $base . 'index.php?m=sahdevcloud&page=' . $page . ($id ? '&id=' . $id : '');
    }

    /**
     * 6.10.39: under a reply about a change that was made: the exact link to each line of the client's history. Written here,
     * never by the AI. '' when nothing ran.
     */
    public static function historyText(int $proposalId): string
    {
        $list = '';
        $until = $n = 0;
        foreach (Capsule::table(AccountTransaction::TABLE)->where('source', 'customer')->where('source_id', $proposalId)->where('redo_of', 0)->orderBy('id')->get(['id', 'label', 'status', 'undo_until']) as $op) {
            $list .= ++$n . '. ' . $op->label . ': ' . self::changeLink((int) $op->id) . "\n";
            $until = $op->status === 'kept' ? max($until, (int) $op->undo_until) : $until;
        }

        return $list === '' ? '' : "---\n\n**See what was changed" . ($until ? ', or undo it' : '') . "**\n\n" . $list
            . ($until ? "\nUndo is possible until " . gmdate('j M Y H:i', $until) . ' UTC, with your PIN.' : '');
    }

    /** One line of the client's history (AccountProposalsPage), full address. */
    public static function changeLink(int $opId): string
    {
        return self::link('access', $opId) . '#change-' . $opId;
    }

    private static function close($row, array $r): void
    {
        $id = (int) $row->id;
        // A refused undo names the change it refused, so the id alone does not say that something ran.
        $ran = (int) ($r['id'] ?? 0) > 0 && ($r['status'] ?? '') !== 'refused';
        $ok = $ran && !empty($r['ok']); // a 'stuck' or auto-undone run touched the account but did not finish
        Capsule::table(self::TABLE)->where('id', $id)->update(['status' => $ok ? 'done' : 'failed', 'op_id' => (int) ($r['id'] ?? 0),
            'result' => mb_strimwidth((string) $r['message'], 0, 250, '…'), 'touched_at' => self::now()]);
        self::event($id, ($ran ? 'Ran: ' : 'Not done: ') . ($r['status'] ?? ''));
        self::receipt(Capsule::table(self::TABLE)->where('id', $id)->first(), $r);
        // 6.9.44: staff hear of every change a customer approved, on the phone too.
        if ($ran && ($entry = AccountTransaction::entry((int) $r['id']))) {
            FixChat::push($entry, (!$ok ? 'Customer change not finished (' . ($r['status'] ?? '') . '): ' : ($row->fix === 'undo' ? 'Customer undid: ' : 'Customer approved: ')) . $row->label);
        }
    }

    private static function receipt($row, array $r): void
    {
        $status = (string) ($r['status'] ?? '');
        $label = (string) $row->label;
        $text = $done = ''; // done: what the client did, written under the client's name
        if ($row->fix === 'mcp') {
            // Autopilot looks at the result and writes what it found; this text goes out only when it cannot.
            $text = AutopilotProcessor::reportChange($row, $r) ? '' : (!empty($r['ok'])
                ? 'Done: ' . $label . '. ' . ($status === 'kept' ? 'You can undo it for ' . AccountTransaction::UNDO_HOURS . ' hours.' : 'This cannot be undone.') . ' Please check the result and tell us if something is still wrong.'
                : 'Not finished: ' . $label . '. ' . $r['message'] . ' Our support team needs to look at it.');
            $see = $text !== '' ? self::historyText((int) $row->id) : '';
            $text .= $see !== '' ? "\n\n" . $see : '';
        } elseif ($row->fix === 'undo' && $status === 'undone') {
            $done = 'Undone by ' . $row->approved_by . ': ' . substr($label, 6) . '. It is as it was before the change. See it here: ' . self::changeLink((int) $row->undo_of);
        } elseif ($row->fix === 'undo') {
            $text = 'Not undone: ' . $r['message'];
        } elseif ($row->fix === 'redo' && $status === 'kept') {
            $done = 'Made again by ' . $row->approved_by . ': ' . substr($label, 12) . '. See it, or undo it again, here: ' . self::changeLink((int) $r['id']);
        } elseif ($status === 'kept') {
            $until = (int) Capsule::table(AccountTransaction::TABLE)->where('id', (int) $r['id'])->value('undo_until');
            $text = 'Done: ' . $label . '. ' . ChatService::assistantName() . ' checked the site before and after, and it answers as well as before. '
                . 'You can undo this change until ' . gmdate('j M Y H:i', $until) . ' UTC in your client area: ' . self::changeLink((int) $r['id']) . ' After that the saved copy is deleted.';
        } elseif ($status === 'done') {
            $text = 'Done: ' . $label . '. ' . ChatService::assistantName() . ' checked the site before and after. This cannot be undone. ' . $r['message'];
        } elseif ($status === 'undone') {
            $text = ChatService::assistantName() . ' made the change (' . $label . '), but the site answered worse afterwards, so it was undone at once. Nothing is changed now.';
        } elseif ($status === 'stuck') {
            $text = ChatService::assistantName() . ' could not tell whether the change (' . $label . ') worked as it should, so a member of our staff looks at it now.';
        } else {
            $text = 'Not done: ' . $label . '. ' . $r['message'];
        }
        // 6.9.44: in a live chat the receipt of a kept change carries its Undo (approved with the PIN again).
        $card = null;
        if ($status === 'kept' && (string) $row->chat_uuid !== '' && ($entry = AccountTransaction::entry((int) $r['id']))) {
            $card = FixChat::changeCard($entry) + ['nonce' => bin2hex(random_bytes(12))];
        }
        if ($done !== '') {
            self::tellAsClient($row, $done, $card);
        } elseif ($text !== '') {
            self::tell($row, $text, $card);
        }
        if ((int) $row->ticket_id > 0) {
            $lines = [];
            foreach ((array) ($r['steps'] ?? []) as $s) {
                $lines[] = '- ' . (!empty($s['ok']) ? 'OK' : 'NO') . ': ' . ($s['name'] ?? '') . (!empty($s['note']) ? ' (' . $s['note'] . ')' : '');
            }
            self::api('AddTicketNote', ['ticketid' => (int) $row->ticket_id, 'markdown' => true,
                'message' => ChatService::assistantName() . ': customer change #' . $row->id . ' (' . $label . '), approved by ' . $row->approved_by . ' with the PIN (' . $row->approved_via . '): '
                    . $status . '. ' . $r['message'] . ($lines ? "\n\n" . implode("\n", $lines) : '')], self::adminName((int) $row->admin_id));
        }
    }

    private static function offerText($row, string $url, string $level, string $place = ''): string
    {
        $hours = AccountTransaction::UNDO_HOURS;
        $inTicket = $place !== 'chat' && (int) $row->ticket_id > 0;

        return ChatService::assistantName() . " can make this change on your hosting account for " . $row->domain . ":\n\n**" . $row->label . "**\n\n"
            . ($row->one_way ? "This cannot be undone." : "You can undo it for " . $hours . " hours under Changes in your client area. After that the saved copy is deleted.")
            . " Before and after the change " . ChatService::assistantName() . " checks how " . $url . " answers" . ($row->one_way ? "." : ", and undoes the change at once if the site answers worse.")
            . "\n\nNothing changes until you approve it:\n\n"
            . "1. Open " . self::link('approve', (int) $row->id) . " (log in to your client area if asked).\n"
            . "2. Your PIN is in your client area under Support > Hosting Access & PIN.\n"
            . "3. Type the PIN on that page" . ($inTicket ? ", or reply to this ticket from your client area with YES, PIN: and the 6 digits" : ", or send it in this chat as PIN: and the 6 digits") . ".\n\n"
            . "Your PIN approves only a change you choose. A PIN in an emailed reply is not used, and is changed. "
            . ($level === 'pin_staff' ? "After your approval a member of our staff starts the change. " : "")
            . "This offer ends on " . gmdate('j M Y H:i', (int) $row->expires_at) . " UTC.";
    }

    /**
     * 6.10.52: what a client did (undo, redo) stands in the ticket as that client's message, not as a staff reply.
     * WHMCS sets a ticket with a client's message to Customer-Reply; nobody waits for an answer here, so the status goes back.
     */
    private static function tellAsClient($row, string $text, ?array $card = null): void
    {
        $ticket = (int) $row->ticket_id > 0 ? Capsule::table('tbltickets')->where('id', (int) $row->ticket_id)->first(['userid', 'status']) : null;
        if ($ticket && (int) $row->client_id > 0 && (int) $ticket->userid === (int) $row->client_id) {
            $admin = self::adminName((int) $row->admin_id);
            $r = self::api('AddTicketReply', ['ticketid' => (int) $row->ticket_id, 'clientid' => (int) $row->client_id, 'message' => $text, 'markdown' => true, 'noemail' => true], $admin);
            if (($r['result'] ?? '') === 'success') {
                self::api('UpdateTicket', ['ticketid' => (int) $row->ticket_id, 'status' => (string) $ticket->status], $admin);
                $row = clone $row;
                $row->ticket_id = 0; // only a live chat is left to tell
            }
        }
        self::tell($row, $text, $card);
    }

    /** Writes into the ticket (as the admin who offered) or the chat of the proposal. */
    private static function tell($row, string $text, ?array $card = null, ?string $chatText = null): bool
    {
        $told = false;
        if ((int) $row->ticket_id > 0) {
            // 6.10.34: what Autopilot offered, Autopilot answers, under its own name.
            if (in_array($row->fix, ['mcp', 'undo', 'redo'], true) && self::$api === null) {
                $told = AutopilotProcessor::say((int) $row->ticket_id, $text);
                if ($row->fix === 'mcp') {
                    return $told;
                }
            }
            if (!$told) {
                $admin = self::adminName((int) $row->admin_id);
                $a = Capsule::table('tbladmins')->where('username', $admin)->first(['firstname', 'lastname']);
                $name = $a ? trim($a->firstname . ' ' . $a->lastname) : '';
                // The full name, as on replies typed on the ticket page (WHMCS keeps this text on the reply).
                $r = self::api('AddTicketReply', ['ticketid' => (int) $row->ticket_id, 'message' => $text, 'markdown' => true,
                    'adminusername' => $name !== '' ? $name : $admin], $admin);
                if (($r['result'] ?? '') !== 'success') {
                    return false;
                }
                $told = true;
            }
        }
        // 6.9.56: a proposal can have a ticket and a live chat; both are told.
        if ((string) $row->chat_uuid !== '') {
            $session = Capsule::table('tblsahdevcli_chat_sessions')->where('session_uuid', (string) $row->chat_uuid)->first(['id']);
            if ($session) {
                $now = date('Y-m-d H:i:s');
                Capsule::table('tblsahdevcli_chat_messages')->insert(['session_id' => (int) $session->id, 'sender_type' => 'assistant', 'sender_id' => 0,
                    'sender_name' => ChatService::assistantName(), 'message_text' => $chatText ?? $text, 'created_at' => $now]
                    + ($card !== null ? ['action_card_json' => json_encode($card)] : []));
                try {
                    Capsule::table('tblsahdevcli_chat_sessions')->where('id', (int) $session->id)->update(['last_message_at' => $now, 'updated_at' => $now]);
                } catch (\Throwable $e) {
                    // the message is there; only the chat list's order is older
                }
                $told = true;
            }
        }

        return $told;
    }

    /** Three wrong PINs: approvals pause, the owner is emailed, and staff see it in the ticket. */
    private static function lockout(int $clientId, array $who, string $via): void
    {
        $open = Capsule::table(self::TABLE)->where('client_id', $clientId)->where('status', 'offered')->get();
        $what = 'Approvals paused for ' . (int) (ClientPin::COOLDOWN_SECONDS / 60) . ' minutes after ' . ClientPin::WRONG_LIMIT . ' wrong PINs (last ' . $via . ', user ' . $who['name'] . ')';
        foreach ($open as $row) {
            self::event((int) $row->id, $what);
            if ((int) $row->ticket_id > 0) {
                self::api('AddTicketNote', ['ticketid' => (int) $row->ticket_id, 'message' => ChatService::assistantName() . ': ' . $what . '.'], self::adminName((int) $row->admin_id));
            }
        }
        ModuleLogger::warning('AccountProposals', $what . ', client ' . $clientId, null);
        self::api('SendEmail', ['customtype' => 'general', 'id' => $clientId,
            'customsubject' => 'Wrong PINs for a change on your hosting account',
            'custommessage' => '<p>Someone logged in to your client area as ' . htmlspecialchars(str_replace(['{', '}'], '', (string) $who['name']), ENT_QUOTES, 'UTF-8')
                . ' typed a wrong PIN ' . ClientPin::WRONG_LIMIT . ' times to approve a change on your hosting account.</p>'
                . '<p>Approvals are paused for ' . (int) (ClientPin::COOLDOWN_SECONDS / 60) . ' minutes. Nothing was changed. '
                . 'If this was not you, please change your password, give that user a new PIN under Support > Hosting Access & PIN, and tell us.</p>']);
    }

    /** Stores a ticket reply again with its PIN masked. */
    private static function maskReply(object $reply, string $masked): void
    {
        if ($masked === (string) $reply->message) {
            return;
        }
        $r = self::api('UpdateTicketReply', ['replyid' => (int) $reply->id, 'message' => $masked, 'markdown' => ($reply->editor ?? '') === 'markdown'], self::adminName(0));
        if (($r['result'] ?? '') !== 'success') {
            // A PIN must not stay readable in WHMCS, so the reply is masked directly when the API refuses.
            Capsule::table('tblticketreplies')->where('id', (int) $reply->id)->update(['message' => $masked]);
        }
    }

    /**
     * 6.10.54: a staff reply or note was added. Hides this client's working PIN in every reply and note of the ticket,
     * and in $text, which is returned. Only the real PIN is hidden: other numbers (a KVM PIN, an invoice) stay.
     */
    public static function hidePins(int $ticketId, string $text = ''): string
    {
        try {
            $clientId = (int) Capsule::table('tbltickets')->where('id', $ticketId)->value('userid');
            if ($clientId <= 0) {
                return $text;
            }
            $hide = static function (string $s) use ($clientId): string {
                return ClientAccess::hide($clientId, $s);
            };
            $text = $hide($text);
            foreach (Capsule::table('tblticketreplies')->where('tid', $ticketId)->get() as $reply) {
                self::maskReply($reply, $hide((string) $reply->message));
            }
            // WHMCS has no API call to change a note.
            foreach (Capsule::table('tblticketnotes')->where('ticketid', $ticketId)->get(['id', 'message']) as $note) {
                $masked = $hide((string) $note->message);
                if ($masked !== (string) $note->message) {
                    Capsule::table('tblticketnotes')->where('id', (int) $note->id)->update(['message' => $masked]);
                }
            }
        } catch (\Throwable $e) {
            // Never break a ticket reply.
        }

        return $text;
    }

    /** 6.9.44: how an admin is named on every change and event: "admin First Last (#id)". */
    public static function adminActor(int $adminId): string
    {
        try {
            $a = $adminId > 0 ? Capsule::table('tbladmins')->where('id', $adminId)->first(['firstname', 'lastname', 'username']) : null;
        } catch (\Throwable $e) {
            $a = null; // the number alone is still a true record
        }
        $name = $a ? trim($a->firstname . ' ' . $a->lastname) : '';
        if ($a && $name === '') {
            $name = (string) $a->username;
        }

        return mb_strimwidth('admin ' . ($name !== '' ? $name . ' ' : '') . '(#' . $adminId . ')', 0, 120, '…');
    }

    /** 6.9.44: staff undid a change a customer approved: the customer is told where they approved it. */
    public static function undoneByStaff(int $opId, string $by, int $adminId = 0): void
    {
        try {
            $op = Capsule::table(AccountTransaction::TABLE)->where('id', $opId)->first();
            $row = $op ? ChangeHistory::offers([$op])[$opId] ?? null : null;
            if ($row) {
                self::event((int) $row->id, 'Undone by ' . $by);
                if ($adminId > 0) { // 6.10.52: from the staff member who did it, not from who offered the change
                    $row = clone $row;
                    $row->admin_id = $adminId;
                    $row->fix = 'staff_undo';
                }
                self::tell($row, 'Our staff undid this change: ' . $op->label . '. It is as it was before the change. See it here: ' . self::changeLink($opId));
            }
        } catch (\Throwable $e) {
        }
    }

    /** The admin who offered, else the first active admin (WHMCS API calls need one on older versions). */
    private static function adminName(int $adminId): string
    {
        $q = Capsule::table('tbladmins')->where('disabled', 0);
        $name = $adminId > 0 ? (string) Capsule::table('tbladmins')->where('id', $adminId)->value('username') : '';

        return $name !== '' ? $name : (string) $q->orderBy('id')->value('username');
    }

    private static function api(string $command, array $params, string $admin = ''): array
    {
        if (self::$api !== null) {
            return (array) call_user_func(self::$api, $command, $params, $admin);
        }
        if (!function_exists('localAPI')) {
            return ['result' => 'error', 'message' => 'WHMCS API is not available.'];
        }

        return (array) ($admin !== '' ? localAPI($command, $params, $admin) : localAPI($command, $params));
    }

    private static function event(int $id, string $what): void
    {
        $events = (array) json_decode((string) Capsule::table(self::TABLE)->where('id', $id)->value('events'), true);
        $events[] = ['at' => self::now(), 'what' => mb_strimwidth($what, 0, 200, '…')];
        Capsule::table(self::TABLE)->where('id', $id)->update(['events' => json_encode(array_slice($events, -40))]);
    }
}
