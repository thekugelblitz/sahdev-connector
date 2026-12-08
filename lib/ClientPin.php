<?php
namespace SahdevCloud\Lib;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

use WHMCS\Database\Capsule;

/**
 * The customer PIN: the second lock on a change in a customer's hosting account (the first is the client-area login).
 *
 * A PIN is 6 digits from random_int, valid for 10 minutes, and approves one proposed change for one user. Only an
 * HMAC of it is stored. Three wrong PINs for a client, on any of its changes, pause approvals for 15 minutes, so a new
 * proposal cannot reset the count. Text that holds a PIN is masked to "PIN:******" before it is stored or sent on.
 */
final class ClientPin
{
    /** A PIN as a customer types it in a ticket reply or a chat message. */
    const PATTERN = '/\bPIN\s*[:=]\s*(\d{6})(?!\d)/i';

    const VALID_SECONDS = 600;
    const WRONG_LIMIT = 3;
    const COOLDOWN_SECONDS = 900;
    /** PINs a client may ask for in an hour (each one may send an email). */
    const ISSUE_LIMIT = 6;

    /** "PIN: 123456", and any other run of digits after "PIN:", becomes "PIN:******". */
    public static function mask(string $text): string
    {
        return (string) preg_replace('/\bPIN\s*[:=]\s*\d{3,12}(?!\d)/i', 'PIN:******', $text);
    }

    /** The PIN in a message, or '' (also when it holds more than one: a single attempt must be one PIN). */
    public static function find(string $text): string
    {
        return preg_match_all(self::PATTERN, $text, $m) === 1 ? $m[1][0] : '';
    }

    public static function make(): string
    {
        return str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    }

    /** What is stored: bound to the proposal and the user, keyed with a secret that is not in the proposal row. */
    public static function hash(int $proposalId, int $userId, string $pin): string
    {
        return hash_hmac('sha256', $proposalId . '|' . $userId . '|' . $pin, self::key());
    }

    /** Unix time until which this client may not approve, or 0. */
    public static function lockedUntil(int $clientId): int
    {
        $row = self::counter($clientId, 'account_pin_wrong');
        $now = AccountProposals::now();

        return $row && (int) $row->hits >= self::WRONG_LIMIT && (int) $row->reset_at > $now ? (int) $row->reset_at : 0;
    }

    /**
     * Counts one wrong PIN. The count starts again 15 minutes after the first wrong PIN; the third wrong PIN starts
     * a 15 minute pause from that moment.
     *
     * @return int wrong PINs in the current count (WRONG_LIMIT or more: paused)
     */
    public static function wrong(int $clientId): int
    {
        $now = AccountProposals::now();
        $row = self::counter($clientId, 'account_pin_wrong');
        $hits = $row && (int) $row->reset_at > $now ? (int) $row->hits + 1 : 1;
        $resetAt = $hits === 1 || $hits >= self::WRONG_LIMIT ? $now + self::COOLDOWN_SECONDS : (int) $row->reset_at;
        Capsule::table('tblsahdevcli_rate_limits')->updateOrInsert(
            ['rate_key' => 'client:' . $clientId, 'action_type' => 'account_pin_wrong'],
            ['hits' => $hits, 'reset_at' => $resetAt, 'updated_at' => date('Y-m-d H:i:s', $now)]
        );

        return $hits;
    }

    public static function clear(int $clientId): void
    {
        Capsule::table('tblsahdevcli_rate_limits')->where('rate_key', 'client:' . $clientId)->where('action_type', 'account_pin_wrong')->delete();
    }

    /** True when the client may be given one more PIN this hour; counts it. */
    public static function mayIssue(int $clientId): bool
    {
        $now = AccountProposals::now();
        $row = self::counter($clientId, 'account_pin_issue');
        $hits = $row && (int) $row->reset_at > $now ? (int) $row->hits + 1 : 1;
        if ($hits > self::ISSUE_LIMIT) {
            return false;
        }
        Capsule::table('tblsahdevcli_rate_limits')->updateOrInsert(
            ['rate_key' => 'client:' . $clientId, 'action_type' => 'account_pin_issue'],
            ['hits' => $hits, 'reset_at' => $hits === 1 ? $now + 3600 : (int) $row->reset_at, 'updated_at' => date('Y-m-d H:i:s', $now)]
        );

        return true;
    }

    private static function counter(int $clientId, string $type)
    {
        SchemaManager::ensureRateLimitsTable();

        return Capsule::table('tblsahdevcli_rate_limits')->where('rate_key', 'client:' . $clientId)->where('action_type', $type)->first();
    }

    /** A random key made once and kept encrypted in WHMCS. */
    private static function key(): string
    {
        static $key = null;
        if ($key !== null) {
            return $key;
        }
        $stored = AccountProposals::setting('pin_key');
        if ($stored === '') {
            $new = bin2hex(random_bytes(32));
            try {
                // Insert, never overwrite: two first PINs at the same moment must end with the same key.
                Capsule::table(AccountProposals::SETTINGS)->insert(['name' => 'pin_key', 'value' => function_exists('encrypt') ? (string) encrypt($new) : $new]);
            } catch (\Throwable $e) {
            }
            $stored = AccountProposals::setting('pin_key');
        }
        $plain = function_exists('decrypt') && !preg_match('/^[a-f0-9]{64}$/D', $stored) ? (string) decrypt($stored) : $stored;
        if (!preg_match('/^[a-f0-9]{64}$/D', $plain)) {
            throw new \RuntimeException('The PIN key cannot be read.');
        }

        return $key = $plain;
    }
}
