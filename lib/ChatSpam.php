<?php

namespace SahdevCloud\Lib;

use WHMCS\Database\Capsule;

require_once __DIR__ . '/ModuleLogger.php';

/**
 * 6.10.12: stops nonsense, repeated and abusive client chat messages before they cost an AI answer (the same rules as
 * Sahdev Cloud's App\Services\ChatSpam for Sahdev Chat). A flagged message gets a short warning instead of an AI reply
 * (a strike). Strikes count per chat and per visitor IP for an hour, in tblsahdevcli_rate_limits:
 * - MUTE_AT strikes in a chat: the AI stops answering it for MUTE_MINUTES (staff can still reply);
 * - BLOCK_AT strikes in a chat: the chat takes no messages for BLOCK_MINUTES;
 * - IP_BLOCK_AT strikes from one IP over all its chats: no messages from it for IP_BLOCK_MINUTES.
 * One IP can be a whole office, so it is blocked only far above what one person trips by accident.
 * Checks are deliberately narrow (no AI call, any language passes): a real question never looks like these.
 */
class ChatSpam
{
    const MUTE_AT = 3;
    const BLOCK_AT = 5;
    const IP_BLOCK_AT = 15;
    const MUTE_MINUTES = 30;
    const BLOCK_MINUTES = 360;
    const IP_BLOCK_MINUTES = 60;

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

    const BLOCKED = 'This chat is paused because of repeated unwanted messages. Please try again later, or open a support ticket.';

    /** Seconds the chat or IP is still blocked, else 0. */
    public static function blockedFor(int $sessionId, string $ip): int
    {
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
        $kind = self::kind($text, array_merge([$text], array_slice($previous, 0, self::REPEATS - 1)));
        if ($kind === null) {
            return self::left('spam_mute_s' . $sessionId, 'spam_mute') > 0 ? self::MUTED : null;
        }

        $strikes = ChatService::checkRateLimit('spam_s' . $sessionId, 'spam_strike', PHP_INT_MAX, 3600)['current_hits'];
        $fromIp = ChatService::checkRateLimit('spam_ip_' . md5($ip), 'spam_strike', PHP_INT_MAX, 3600)['current_hits'];
        ModuleLogger::warning('client_chat_security', "Chat message flagged as {$kind} in session {$sessionId} (strike {$strikes})");
        if ($fromIp >= self::IP_BLOCK_AT) {
            self::hold('spam_block_ip_' . md5($ip), 'spam_block', self::IP_BLOCK_MINUTES);
        }
        if ($strikes >= self::BLOCK_AT) {
            self::hold('spam_block_s' . $sessionId, 'spam_block', self::BLOCK_MINUTES);
            return self::BLOCKED;
        }
        if ($strikes >= self::MUTE_AT) {
            self::hold('spam_mute_s' . $sessionId, 'spam_mute', self::MUTE_MINUTES);
            return self::MUTED;
        }
        return self::WARN[$kind];
    }

    /**
     * What is wrong with $text, or null when nothing is. $recent: the chat's latest visitor messages, newest first ($text first).
     *
     * @param string[] $recent
     */
    public static function kind(string $text, array $recent = []): ?string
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
        $words = preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $plain) ?? '';
        foreach (self::ABUSE as $bad) {
            if (preg_match('/(?<![\p{L}\p{N}])' . preg_quote($bad, '/') . '(?![\p{L}\p{N}])/u', $words)) {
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
