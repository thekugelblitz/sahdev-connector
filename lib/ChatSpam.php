<?php

namespace SahdevCloud\Lib;

use WHMCS\Database\Capsule;

require_once __DIR__ . '/ModuleLogger.php';

/**
 * 6.10.12: stops nonsense, repeated and abusive client chat messages before they cost an AI answer (the same rules as
 * Sahdev Cloud's App\Services\ChatSpam for Sahdev Chat). A flagged message gets a short warning instead of an AI reply
 * (a strike). Strikes count per chat and per visitor IP for an hour, in tblsahdevcli_rate_limits:
 * - mute_at strikes in a chat: the AI stops answering it for mute_minutes (staff can still reply);
 * - block_at strikes in a chat: the chat takes no messages for block_minutes;
 * - ip_block_at strikes from one IP over all its chats: no messages from it for ip_block_minutes.
 * 6.10.13: the numbers, an on/off switch and extra abuse words are client_chat_spam_* settings (Sahdev Cloud > Sahdev
 * settings > Live chat), each up to the super admin's ceiling on Cloud; rules() keeps them within SETTINGS here too.
 * One IP can be a whole office, so it is blocked only far above what one person trips by accident.
 * Checks are deliberately narrow (no AI call, any language passes): a real question never looks like these.
 */
class ChatSpam
{
    /** Rule => [setting, default, highest value]. The highest values match Cloud's built-in ceilings (TenantSettings::CHAT_MAXES). */
    const SETTINGS = [
        'mute_at' => ['client_chat_spam_mute_at', 3, 10],
        'mute_minutes' => ['client_chat_spam_mute_minutes', 30, 1440],
        'block_at' => ['client_chat_spam_block_at', 5, 20],
        'block_minutes' => ['client_chat_spam_block_minutes', 360, 10080],
        'ip_block_at' => ['client_chat_spam_ip_block_at', 15, 100],
        'ip_block_minutes' => ['client_chat_spam_ip_block_minutes', 60, 1440],
        'visitor_minute' => ['client_chat_rate_visitor_minute', 20, 60],
        'ip_minute' => ['client_chat_rate_ip_minute', 120, 600],
    ];

    /** @var array|null this request's rules */
    private static $rules = null;

    /** The same message this many times in a row is spam. */
    const REPEATS = 3;

    /** Words that make a message abusive: insults and threats, English and Hindi/Hinglish. Whole words only. */
    const ABUSE = [
        'fuck', 'fucking', 'fucker', 'motherfucker', 'fuk', 'bitch', 'bastard', 'asshole', 'arsehole', 'cunt', 'dickhead', 'slut', 'whore',
        'retard', 'kill you', 'kill u', 'i will kill', 'madarchod', 'maderchod', 'behenchod', 'bhenchod', 'benchod', 'chutiya',
        'chutiye', 'gandu', 'bhosdike', 'bhosdi', 'harami', 'kutte', 'kamina', 'lawde', 'lavde',
    ];

    const WARN = [
        'nonsense' => "I couldn't understand that message. Please tell me what you need help with, in a few words.",
        'repeat' => 'I have received this same message several times. Please ask your question once, or add more detail so I can help.',
        'abuse' => "Please keep the conversation respectful. I'm happy to help: tell me what went wrong and I'll do my best.",
    ];

    const MUTED = 'Automatic replies are paused in this chat for a while because of repeated unwanted messages. Our team can still read and answer it.';

    const BLOCKED = 'Kindly raise a support ticket. Your AI chat limit has been exceeded or this chat was flagged. Please create a support ticket or contact a human agent through our official channels.';

    /**
     * The limits in force: the saved settings, each number from 1 to its highest value, read once a request. A missing
     * column (an install not yet upgraded) or a database error gives the defaults.
     */
    public static function rules(): array
    {
        if (self::$rules !== null) {
            return self::$rules;
        }
        try {
            $row = (array) (Capsule::table('tblsahdevcli_settings')->first() ?: []);
        } catch (\Throwable $e) {
            $row = [];
        }
        $rules = [];
        foreach (self::SETTINGS as $rule => $s) {
            $value = isset($row[$s[0]]) && is_numeric($row[$s[0]]) ? (int) $row[$s[0]] : $s[1];
            $rules[$rule] = max(1, min($value, $s[2]));
        }
        $rules['on'] = !isset($row['client_chat_spam_guard']) || (bool) $row['client_chat_spam_guard'];
        $words = [];
        foreach (preg_split('/\R/u', (string) ($row['client_chat_spam_words'] ?? '')) ?: [] as $w) {
            $w = mb_strtolower(trim($w), 'UTF-8');
            if ($w !== '') {
                $words[] = $w;
            }
        }
        $rules['words'] = array_slice($words, 0, 100);
        return self::$rules = $rules;
    }

    /** Forgets this request's rules after the settings change (tests). */
    public static function forget(): void
    {
        self::$rules = null;
    }

    /** Seconds the chat or IP is still blocked, else 0. Nothing is blocked with the spam guard off. */
    public static function blockedFor(int $sessionId, string $ip): int
    {
        if (!self::rules()['on']) {
            return 0;
        }
        return max(self::left('spam_block_s' . $sessionId, 'spam_block'), self::left('spam_block_ip_' . md5($ip), 'spam_block'));
    }

    /**
     * For the visitor's new message, before the AI answers: the reply to send instead (no AI call), or null when the AI
     * may answer. $previous: the chat's latest earlier visitor messages, newest first.
     *
     * @param string[] $previous
     */
    public static function judge(int $sessionId, string $ip, string $text, array $previous): ?string
    {
        $rules = self::rules();
        if (!$rules['on']) {
            return null;
        }
        $kind = self::kind($text, array_merge([$text], array_slice($previous, 0, self::REPEATS - 1)), $rules['words']);
        if ($kind === null) {
            return self::left('spam_mute_s' . $sessionId, 'spam_mute') > 0 ? self::MUTED : null;
        }

        $strikes = ChatService::checkRateLimit('spam_s' . $sessionId, 'spam_strike', PHP_INT_MAX, 3600)['current_hits'];
        $fromIp = ChatService::checkRateLimit('spam_ip_' . md5($ip), 'spam_strike', PHP_INT_MAX, 3600)['current_hits'];
        ModuleLogger::warning('client_chat_security', "Chat message flagged as {$kind} in session {$sessionId} (strike {$strikes})");
        if ($fromIp >= $rules['ip_block_at']) {
            self::hold('spam_block_ip_' . md5($ip), 'spam_block', $rules['ip_block_minutes']);
        }
        if ($strikes >= $rules['block_at']) {
            self::hold('spam_block_s' . $sessionId, 'spam_block', $rules['block_minutes']);
            return self::BLOCKED;
        }
        if ($strikes >= $rules['mute_at']) {
            self::hold('spam_mute_s' . $sessionId, 'spam_mute', $rules['mute_minutes']);
            return self::MUTED;
        }
        return self::WARN[$kind];
    }

    /**
     * What is wrong with $text, or null when nothing is. $recent: the chat's latest visitor messages, newest first ($text first).
     *
     * $words: the owner's own words to treat as abuse, lower case.
     *
     * @param string[] $recent
     * @param string[] $words
     */
    public static function kind(string $text, array $recent = [], array $words = []): ?string
    {
        $norm = static function (string $s): string {
            return mb_strtolower(preg_replace('/\s+/u', ' ', trim($s)) ?? trim($s), 'UTF-8');
        };
        $plain = $norm($text);
        if ($plain === '') {
            return null;
        }
        if (count($recent) >= self::REPEATS) {
            $same = true;
            foreach ($recent as $r) {
                $same = $same && $norm((string) $r) === $plain;
            }
            if ($same) {
                return 'repeat';
            }
        }
        $clean = preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $plain) ?? '';
        foreach (array_merge(self::ABUSE, $words) as $bad) {
            $bad = trim(preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', (string) $bad) ?? '');
            if ($bad !== '' && preg_match('/(?<![\p{L}\p{N}])' . preg_quote($bad, '/') . '(?![\p{L}\p{N}])/u', $clean)) {
                return 'abuse';
            }
        }
        return self::nonsense($plain) ? 'nonsense' : null;
    }

    /** Keyboard mashing, one character held down, or symbols only. Short messages ("ok", "?", "hi") always pass. */
    private static function nonsense(string $plain): bool
    {
        $compact = preg_replace('/\s+/u', '', $plain) ?? '';
        $len = mb_strlen($compact, 'UTF-8');
        if ($len < 6) {
            return false;
        }
        // Symbols only: no letter, digit or emoji ("👍👍" is an answer).
        if (!preg_match('/[\p{L}\p{N}\p{So}]/u', $compact)) {
            return true;
        }
        // One character held down: "aaaaaaa", "!!!!!!!!".
        if (preg_match('/^([^\p{So}])\1+$/u', $compact)) {
            return true;
        }
        // Latin letters only with almost no vowels: "asdfghjkl". Other scripts, numbers and real words never match.
        if (preg_match('/^[a-z ]+$/', $plain) && $len >= 8) {
            return preg_match_all('/[aeiouy]/', $compact) / $len < 0.12;
        }
        return false;
    }

    /** Seconds left on a hold, else 0. */
    /** 6.10.14: what a banned or suspended visitor sees. */
    const BANNED = 'You can no longer send messages in this chat. Please open a support ticket if you need help.';
    const SUSPENDED = 'Kindly raise a support ticket. Your AI chat limit has been exceeded or this chat was flagged. Please create a support ticket or contact a human agent through our official channels.';

    /** Longest suspension staff may pick, in hours; 0 bans for good. */
    const BAN_MAX_HOURS = 8760;

    /** A ban for good lasts until this time (the rate limit table's reset_at is a 32-bit time). */
    const FOREVER = 2147483647;

    /**
     * 6.10.14: staff ban (0 hours) or suspend a chat's visitor: their browser (visitor token), their IP when the chat saw
     * one, and their client account when signed in. Stored in tblsahdevcli_rate_limits like the spam guard's pauses.
     *
     * @return string[] the keys set
     */
    public static function ban(string $ip, string $visitorToken, int $clientId, int $hours): array
    {
        $until = $hours > 0 ? time() + min($hours, self::BAN_MAX_HOURS) * 3600 : self::FOREVER;
        $keys = self::banKeys($ip, $visitorToken, $clientId);
        foreach ($keys as $key) {
            try {
                Capsule::table('tblsahdevcli_rate_limits')->updateOrInsert(
                    ['rate_key' => $key, 'action_type' => 'chat_ban'],
                    ['hits' => 1, 'reset_at' => $until, 'updated_at' => date('Y-m-d H:i:s')]
                );
            } catch (\Throwable $e) {
                ModuleLogger::warning('client_chat_security', 'Could not save a visitor ban: ' . $e->getMessage());
            }
        }
        return $keys;
    }

    /** Lifts every ban on the visitor. */
    public static function unban(string $ip, string $visitorToken, int $clientId): void
    {
        try {
            Capsule::table('tblsahdevcli_rate_limits')->where('action_type', 'chat_ban')->whereIn('rate_key', self::banKeys($ip, $visitorToken, $clientId))->delete();
        } catch (\Throwable $e) {
            ModuleLogger::warning('client_chat_security', 'Could not lift a visitor ban: ' . $e->getMessage());
        }
    }

    /** [seconds left, the visitor's message] when the visitor is banned or suspended, else null. Fails open. */
    public static function bannedFor(string $ip, string $visitorToken, int $clientId): ?array
    {
        $until = 0;
        foreach (self::banKeys($ip, $visitorToken, $clientId) as $key) {
            $until = max($until, time() + self::left($key, 'chat_ban'));
        }
        if ($until <= time()) {
            return null;
        }
        return $until >= self::FOREVER ? [$until - time(), self::BANNED] : [$until - time(), self::SUSPENDED];
    }

    /** For staff screens: ['until' => null for good, or a unix time] while banned, else null. */
    public static function banOf(string $ip, string $visitorToken, int $clientId): ?array
    {
        $ban = self::bannedFor($ip, $visitorToken, $clientId);
        if ($ban === null) {
            return null;
        }
        return ['until' => $ban[1] === self::BANNED ? null : time() + $ban[0]];
    }

    /** @return string[] */
    private static function banKeys(string $ip, string $visitorToken, int $clientId): array
    {
        $keys = [];
        if ($visitorToken !== '') $keys[] = 'ban_vt_' . md5($visitorToken);
        if ($ip !== '') $keys[] = 'ban_ip_' . md5($ip);
        if ($clientId > 0) $keys[] = 'ban_cl_' . $clientId;
        return $keys;
    }

    private static function left(string $key, string $type): int
    {
        try {
            $until = (int) Capsule::table('tblsahdevcli_rate_limits')->where('rate_key', $key)->where('action_type', $type)->value('reset_at');
        } catch (\Throwable $e) {
            return 0; // fail open like checkRateLimit: chat stays available
        }
        return max(0, $until - time());
    }

    private static function hold(string $key, string $type, int $minutes): void
    {
        try {
            Capsule::table('tblsahdevcli_rate_limits')->updateOrInsert(
                ['rate_key' => $key, 'action_type' => $type],
                ['hits' => 1, 'reset_at' => time() + $minutes * 60, 'updated_at' => date('Y-m-d H:i:s')]
            );
        } catch (\Throwable $e) {
            // fail open
        }
    }
}
