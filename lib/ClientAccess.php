<?php
namespace SahdevCloud\Lib;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

use WHMCS\Database\Capsule;

require_once __DIR__ . '/AccountProposals.php';
require_once __DIR__ . '/ClientPin.php';

/**
 * Hosting Access & PIN (6.9.41): the standing PIN of each client-area user who may approve changes, the one-time codes
 * that guard it, and the client's consent to Sahdev's AI.
 *
 * - The account owner always has a PIN; another user only while the owner allows them to approve or undo. A PIN is made
 *   the first time its user opens the page, and is unique across every client: an HMAC of it (keyed with ClientPin's
 *   secret) has a unique index. The PIN itself is kept encrypted with WHMCS encrypt(), so its user can see it again.
 * - The first look at a PIN needs a one-time code. After that its user chooses: a code every time, or shown without one.
 *   Every change on the page (new PIN, that choice, who may approve, the AI consent) needs a code. A right code opens the
 *   page for 15 minutes in that browser session.
 * - Codes are emailed to the client account's address. WHMCS can only email the client account, not one user of it, so
 *   a code another user asks for reaches the owner, named, and the owner passes it on.
 * - AI consent: on until the owner switches it off. Off, Sahdev's AI does not look into this client's hosting.
 */
final class ClientAccess
{
    const PINS = 'tblsahdevcli_client_pins';
    const CODES = 'tblsahdevcli_client_codes';
    const CONSENT = 'tblsahdevcli_client_consent';

    const CODE_SECONDS = 600;
    const CODE_TRIES = 3;
    /** Codes a client may ask for in an hour (each one sends an email). */
    const CODE_LIMIT = 6;
    /** How long a right code keeps the page open in that session. */
    const OPEN_SECONDS = 900;

    /** Test seam: the session store; null uses $_SESSION. */
    public static $session = null;

    public static function ensureSchema(): void
    {
        try {
            $schema = Capsule::schema();
            if (!$schema->hasTable(self::PINS)) {
                $schema->create(self::PINS, function ($t) {
                    $t->engine = 'InnoDB';
                    $t->increments('id');
                    $t->integer('client_id')->unsigned();
                    $t->integer('user_id')->unsigned();
                    $t->text('pin_enc');
                    // HMAC of the PIN alone: the unique index keeps every PIN different from every other client's.
                    $t->string('pin_lookup', 64)->unique();
                    $t->string('show_mode', 8)->default('code');
                    $t->boolean('seen')->default(0);
                    $t->integer('created_at')->unsigned()->default(0);
                    $t->integer('changed_at')->unsigned()->default(0);
                    $t->unique(['client_id', 'user_id']);
                });
            }
            if (!$schema->hasTable(self::CODES)) {
                $schema->create(self::CODES, function ($t) {
                    $t->engine = 'InnoDB';
                    $t->increments('id');
                    $t->integer('client_id')->unsigned();
                    $t->integer('user_id')->unsigned();
                    $t->string('code_hash', 64);
                    $t->integer('expires_at')->unsigned()->default(0);
                    $t->integer('tries')->unsigned()->default(0);
                    $t->unique(['client_id', 'user_id']);
                });
            }
            if (!$schema->hasTable(self::CONSENT)) {
                $schema->create(self::CONSENT, function ($t) {
                    $t->engine = 'InnoDB';
                    $t->integer('client_id')->unsigned()->primary();
                    $t->boolean('ai_hosting')->default(1);
                    $t->string('changed_by', 128)->default('');
                    $t->integer('changed_at')->unsigned()->default(0);
                });
            }
        } catch (\Throwable $e) {
            // Created on the next request; the page says it is not ready.
        }
    }

    // ------------------------------------------------------------------ who

    /** The owner always; another user only while the owner allows them to approve or undo. Never an admin as the client. */
    public static function eligible(array $who): bool
    {
        if (!empty($who['masquerade'])) {
            return false;
        }

        return !empty($who['owner']) || AccountProposals::may($who, 'approve') || AccountProposals::may($who, 'undo');
    }

    // ------------------------------------------------------------------ the PIN

    /** This user's PIN, made the first time; '' when they may not have one. */
    public static function pin(array $who): string
    {
        if (!self::eligible($who)) {
            return '';
        }
        $row = self::row($who);
        if (!$row) {
            return self::make($who, false);
        }
        $plain = self::decrypt((string) $row->pin_enc);

        return preg_match('/^\d{6}$/D', $plain) ? $plain : self::make($who, true);
    }

    /** True when $pin is this user's PIN. Unknown users and empty PINs are never right. */
    public static function check(int $clientId, int $userId, string $pin): bool
    {
        if (!preg_match('/^\d{6}$/D', $pin)) {
            return false;
        }
        $lookup = (string) Capsule::table(self::PINS)->where('client_id', $clientId)->where('user_id', $userId)->value('pin_lookup');

        return $lookup !== '' && hash_equals($lookup, self::lookup($pin));
    }

    /** The user of this client whose PIN this is, or 0 (an emailed reply: whose PIN to change). */
    public static function owner(int $clientId, string $pin): int
    {
        if (!preg_match('/^\d{6}$/D', $pin)) {
            return 0;
        }

        return (int) Capsule::table(self::PINS)->where('client_id', $clientId)->where('pin_lookup', self::lookup($pin))->value('user_id');
    }

    /** Hides this client's working PINs in a text. Other numbers (an invoice, a KVM PIN) stay. */
    public static function hide(int $clientId, string $text): string
    {
        return (string) preg_replace_callback('/(?<!\d)\d{6}(?!\d)/', static function ($m) use ($clientId) {
            return self::owner($clientId, $m[0]) > 0 ? '******' : $m[0];
        }, $text);
    }

    /** A new PIN for this user (the old one stops working at once). */
    public static function reset(array $who): string
    {
        return self::eligible($who) ? self::make($who, true) : '';
    }

    /** A PIN that may have been seen by others (it came by email): replaced, so the old one never works again. */
    public static function replace(int $clientId, int $userId): void
    {
        if (Capsule::table(self::PINS)->where('client_id', $clientId)->where('user_id', $userId)->value('id') !== null) {
            self::make(['client_id' => $clientId, 'user_id' => $userId], true);
        }
    }

    /** Takes the PINs of users the owner no longer allows. */
    public static function prune(int $clientId): void
    {
        $owners = [];
        foreach (Capsule::table('tblusers_clients')->where('client_id', $clientId)->where('owner', 1)->get(['auth_user_id']) as $o) {
            $owners[] = (int) $o->auth_user_id;
        }
        foreach (Capsule::table(self::PINS)->where('client_id', $clientId)->get(['user_id']) as $r) {
            $u = (int) $r->user_id;
            if (in_array($u, $owners, true)) {
                continue;
            }
            $acl = Capsule::table(AccountProposals::ACL)->where('client_id', $clientId)->where('user_id', $u)->first();
            if (!$acl || (!$acl->can_approve && !$acl->can_undo)) {
                Capsule::table(self::PINS)->where('client_id', $clientId)->where('user_id', $u)->delete();
            }
        }
    }

    /** "code": a code before each look; "always": shown once its user saw it with a code. */
    public static function mode(array $who): string
    {
        $row = self::row($who);

        return $row && $row->show_mode === 'always' ? 'always' : 'code';
    }

    /** True when the page may show this user's PIN now. */
    public static function mayShow(array $who): bool
    {
        if (self::isOpen($who)) {
            return true;
        }
        $row = self::row($who);

        return $row && $row->seen && $row->show_mode === 'always';
    }

    /** Marks the PIN as seen; only after a right code. */
    public static function seen(array $who): void
    {
        Capsule::table(self::PINS)->where('client_id', (int) $who['client_id'])->where('user_id', (int) $who['user_id'])->update(['seen' => 1]);
    }

    public static function setMode(array $who, string $mode): array
    {
        if (!self::isOpen($who)) {
            return ['ok' => false, 'message' => 'Enter a code first.'];
        }
        Capsule::table(self::PINS)->where('client_id', (int) $who['client_id'])->where('user_id', (int) $who['user_id'])
            ->update(['show_mode' => $mode === 'always' ? 'always' : 'code', 'changed_at' => AccountProposals::now()]);

        return ['ok' => true, 'message' => $mode === 'always' ? 'Saved. Your PIN is shown on this page without a code.' : 'Saved. Seeing your PIN needs a code every time.'];
    }

    // ------------------------------------------------------------------ codes

    /** Emails a one-time code; for a user who is not the owner it goes to the owner, naming them. */
    public static function sendCode(array $who): array
    {
        $no = static function (string $m) {
            return ['ok' => false, 'message' => $m];
        };
        if (!self::eligible($who)) {
            return $no('Only the account owner, and users the owner allows, can use this page.');
        }
        $clientId = (int) $who['client_id'];
        if (!ClientPin::mayIssue($clientId)) {
            return $no('Many codes were asked for in the last hour. Please try again later.');
        }
        $code = ClientPin::make();
        $now = AccountProposals::now();
        Capsule::table(self::CODES)->updateOrInsert(['client_id' => $clientId, 'user_id' => (int) $who['user_id']],
            ['code_hash' => self::codeHash($who, $code), 'expires_at' => $now + self::CODE_SECONDS, 'tries' => 0]);
        $name = htmlspecialchars(str_replace(['{', '}'], '', (string) $who['name']), ENT_QUOTES, 'UTF-8');
        $minutes = (int) (self::CODE_SECONDS / 60);
        $forOther = empty($who['owner']);
        $sent = AccountProposals::send('SendEmail', ['customtype' => 'general', 'id' => $clientId,
            'customsubject' => $forOther ? 'A code for ' . str_replace(['{', '}'], '', (string) $who['name']) . ' on Hosting Access & PIN' : 'Your code for Hosting Access & PIN',
            'custommessage' => '<p>Code: <strong>' . $code . '</strong></p>'
                . ($forOther ? '<p>' . $name . ', a user of your account, asked for it to see their PIN or change settings on Hosting Access & PIN. Pass it on only if you expect this.</p>'
                    : '<p>It opens Hosting Access & PIN in your client area: to see your PIN or change its settings.</p>')
                . '<p>It is valid for ' . $minutes . ' minutes and works once. Nobody from our team will ever ask you for it.</p>']);
        if (($sent['result'] ?? '') !== 'success') {
            Capsule::table(self::CODES)->where('client_id', $clientId)->where('user_id', (int) $who['user_id'])->delete();

            return $no('The email with the code could not be sent. Please try again later.');
        }

        return ['ok' => true, 'message' => $forOther
            ? 'We emailed a code to the account owner. Ask them for it. It is valid for ' . $minutes . ' minutes.'
            : 'We emailed a code to the email address of your account. It is valid for ' . $minutes . ' minutes.'];
    }

    /** A right code opens the page for 15 minutes; three wrong ones end the code. */
    public static function verify(array $who, string $code): array
    {
        $no = static function (string $m) {
            return ['ok' => false, 'message' => $m];
        };
        if (!self::eligible($who)) {
            return $no('Only the account owner, and users the owner allows, can use this page.');
        }
        $q = static function () use ($who) {
            return Capsule::table(self::CODES)->where('client_id', (int) $who['client_id'])->where('user_id', (int) $who['user_id']);
        };
        $row = $q()->first();
        if (!$row || (int) $row->expires_at <= AccountProposals::now()) {
            return $no('There is no code waiting, or it is older than ' . (int) (self::CODE_SECONDS / 60) . ' minutes. Ask for a new one.');
        }
        $code = preg_replace('/\D/', '', $code);
        if (!hash_equals((string) $row->code_hash, self::codeHash($who, $code))) {
            $tries = (int) $row->tries + 1;
            if ($tries >= self::CODE_TRIES) {
                $q()->delete();

                return $no('Wrong code ' . self::CODE_TRIES . ' times. It no longer works; ask for a new one.');
            }
            $q()->where('tries', (int) $row->tries)->update(['tries' => $tries]);

            return $no('Wrong code. ' . (self::CODE_TRIES - $tries) . ' ' . (self::CODE_TRIES - $tries === 1 ? 'try' : 'tries') . ' left.');
        }
        if (!$q()->where('id', (int) $row->id)->delete()) {
            return $no('This code was just used.');
        }
        self::store(self::key($who), AccountProposals::now() + self::OPEN_SECONDS);
        self::pin($who);
        self::seen($who);

        return ['ok' => true, 'message' => 'Code accepted. This page is open for ' . (int) (self::OPEN_SECONDS / 60) . ' minutes.'];
    }

    /** True while a right code keeps the page open in this session. */
    public static function isOpen(array $who): bool
    {
        return self::eligible($who) && (int) self::store(self::key($who)) > AccountProposals::now();
    }

    public static function close(array $who): void
    {
        self::store(self::key($who), 0);
    }

    // ------------------------------------------------------------------ AI consent

    /** On unless the owner switched it off. */
    public static function aiAllowed(int $clientId): bool
    {
        if ($clientId <= 0) {
            return true;
        }
        try {
            $v = Capsule::table(self::CONSENT)->where('client_id', $clientId)->value('ai_hosting');
        } catch (\Throwable $e) {
            return true;
        }

        return $v === null || (int) $v === 1;
    }

    public static function setAi(array $who, bool $on): array
    {
        if (empty($who['owner']) || !empty($who['masquerade'])) {
            return ['ok' => false, 'message' => 'Only the owner of the account can change this.'];
        }
        if (!self::isOpen($who)) {
            return ['ok' => false, 'message' => 'Enter a code first.'];
        }
        Capsule::table(self::CONSENT)->updateOrInsert(['client_id' => (int) $who['client_id']],
            ['ai_hosting' => $on ? 1 : 0, 'changed_by' => mb_strimwidth((string) $who['name'], 0, 120, '…'), 'changed_at' => AccountProposals::now()]);

        return ['ok' => true, 'message' => $on ? 'Saved. Our support AI may check your hosting for your tickets and chats.' : 'Saved. Our support AI no longer checks your hosting.'];
    }

    // ------------------------------------------------------------------ inside

    private static function row(array $who)
    {
        return Capsule::table(self::PINS)->where('client_id', (int) $who['client_id'])->where('user_id', (int) $who['user_id'])->first();
    }

    /** A new PIN that no other user of any client has; the unique index settles two at the same moment. */
    private static function make(array $who, bool $replace): string
    {
        $now = AccountProposals::now();
        for ($i = 0; $i < 40; $i++) {
            $pin = ClientPin::make();
            $lookup = self::lookup($pin);
            if (Capsule::table(self::PINS)->where('pin_lookup', $lookup)->value('id') !== null) {
                continue;
            }
            $values = ['pin_enc' => self::encrypt($pin), 'pin_lookup' => $lookup, 'changed_at' => $now];
            try {
                if ($replace) {
                    $n = Capsule::table(self::PINS)->where('client_id', (int) $who['client_id'])->where('user_id', (int) $who['user_id'])->update($values);
                    if ($n) {
                        return $pin;
                    }
                }
                Capsule::table(self::PINS)->insert($values + ['client_id' => (int) $who['client_id'], 'user_id' => (int) $who['user_id'], 'show_mode' => 'code', 'seen' => 0, 'created_at' => $now]);

                return $pin;
            } catch (\Throwable $e) {
                // Another request took this PIN, or made this user's first one: read again.
                $row = self::row($who);
                if ($row && !$replace) {
                    return self::decrypt((string) $row->pin_enc);
                }
            }
        }
        throw new \RuntimeException('No free PIN could be made.');
    }

    private static function lookup(string $pin): string
    {
        return ClientPin::hash(0, 0, $pin);
    }

    private static function codeHash(array $who, string $code): string
    {
        return ClientPin::hash(-1, (int) $who['user_id'], (int) $who['client_id'] . ':' . $code);
    }

    private static function encrypt(string $s): string
    {
        return function_exists('encrypt') ? (string) encrypt($s) : 'plain:' . $s;
    }

    private static function decrypt(string $s): string
    {
        if (strpos($s, 'plain:') === 0) {
            return substr($s, 6);
        }

        return function_exists('decrypt') ? (string) decrypt($s) : '';
    }

    private static function key(array $who): string
    {
        return (int) $who['client_id'] . ':' . (int) $who['user_id'];
    }

    /** Reads (one argument) or writes the open-until time of one user in the session. */
    private static function store(string $key, ?int $until = null): int
    {
        if (self::$session === null && session_status() !== PHP_SESSION_ACTIVE) {
            return 0;
        }
        if (self::$session !== null) {
            if ($until !== null) {
                self::$session[$key] = $until;
            }

            return (int) (self::$session[$key] ?? 0);
        }
        if ($until !== null) {
            $_SESSION['sahdev_access'][$key] = $until;
        }

        return (int) ($_SESSION['sahdev_access'][$key] ?? 0);
    }
}
