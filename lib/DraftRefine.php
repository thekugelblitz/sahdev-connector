<?php

namespace SahdevCloud\Lib;

use WHMCS\Database\Capsule;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

/**
 * Working on a ticket draft with Sahdev in rounds, shared by the WHMCS ticket panel and the staff app.
 * Staff edit the draft by hand (remove or change paragraphs), ask for changes one at a time, and leave
 * old ticket messages out of the context. Each round is a full redraft: the edited draft and every
 * request so far travel in the admin instruction, which Sahdev Cloud puts above all other context.
 */
final class DraftRefine
{
    public const MAX_DRAFT = 6000;
    public const MAX_TURNS = 10;
    public const MAX_TURN = 500;
    public const MAX_LISTED = 100;
    public const MAX_REPEAT_SCAN = 300;

    /** The admin instruction for one round: $base, then the current draft and the requests, oldest first. */
    public static function instruction(string $base, string $draft, array $turns): string
    {
        $draft = self::clip(trim(self::untag(self::text($draft))), self::MAX_DRAFT);
        $turns = self::turns($turns);
        if ($draft === '' && !$turns) {
            return $base;
        }
        $parts = [];
        if ($draft !== '') {
            $parts[] = "REVISE THE CURRENT DRAFT. Here is the reply draft as the staff member has edited it. "
                . "Parts they removed were removed on purpose: do not bring them back.\n"
                . "=== CURRENT DRAFT ===\n" . $draft . "\n=== END OF CURRENT DRAFT ===";
        }
        if ($turns) {
            $new = array_pop($turns);
            $earlier = '';
            foreach ($turns as $i => $t) {
                $earlier .= ($i + 1) . '. ' . $t . "\n";
            }
            // Owner's live test: with "keep everything else" alone, the model skipped what the requests added.
            $parts[] = ($earlier !== '' ? "EARLIER REQUESTS (already in the draft; keep them):\n" . $earlier : '')
                . "NEW REQUEST: carry this out in CLIENT_REPLY now, in full:\n" . $new . "\n"
                . "It decides what changes; where it conflicts with an earlier request, it wins. "
                . "A request that corrects a fact (a name, domain, date or amount) wins over the draft and the ticket: use the corrected fact everywhere. "
                . "A request may add new content (a decision, a promise from the team, an instruction for the client, a how-to guide as numbered steps with the exact menu names): write it out completely. "
                . "Rewrite or drop any part of the draft that the request contradicts; keep the rest of the draft and its wording. "
                . "Before answering, check that the new request is plainly visible in CLIENT_REPLY.";
        }
        return trim(trim($base) . "\n\n" . implode("\n\n", $parts));
    }

    /**
     * Staff requests from a JSON string or a list: plain text, the last MAX_TURNS, MAX_TURN chars each.
     * WHMCS html-encodes posted values, so the JSON arrives as [&quot;...&quot;]: decoded first. Until 6.9.51
     * every request was lost that way and each Redraft ran as a plain redraft (owner's report, 2026-12-09).
     */
    public static function turns($raw): array
    {
        if (is_string($raw)) {
            $raw = trim($raw) === '' ? [] : json_decode(self::text($raw), true);
        }
        if (!is_array($raw)) {
            return [];
        }
        $out = [];
        foreach ($raw as $t) {
            if (!is_string($t)) {
                continue;
            }
            $t = self::clip(trim(preg_replace('/\s+/', ' ', self::untag(self::text($t)))), self::MAX_TURN);
            if ($t !== '') {
                $out[] = $t;
            }
        }
        return array_slice($out, -self::MAX_TURNS);
    }

    /** Reply ids (tblticketreplies.id) to leave out, from "3,7" or [3, 7]: positive ints only. */
    public static function excluded($raw): array
    {
        if (is_string($raw)) {
            $raw = explode(',', $raw);
        }
        if (!is_array($raw)) {
            return [];
        }
        $ids = [];
        foreach ($raw as $v) {
            if (is_int($v) || (is_string($v) && ctype_digit(trim($v)))) {
                $id = (int) $v;
                if ($id > 0) {
                    $ids[$id] = $id;
                }
            }
        }
        return array_values($ids);
    }

    /**
     * Staff replies that repeat an earlier staff reply of the same ticket word for word: a helpdesk's automatic
     * "assigned to staff" message after every customer message. Sahdev reads the first copy only, so no text is lost.
     * @return int[] reply ids (tblticketreplies.id)
     */
    public static function repeats(int $ticketId): array
    {
        if ($ticketId <= 0) {
            return [];
        }
        try {
            $rows = Capsule::table('tblticketreplies')->where('tid', $ticketId)->where('admin', '!=', '')
                ->orderBy('id')->limit(self::MAX_REPEAT_SCAN)->get(['id', 'message']);
        } catch (\Throwable $e) {
            return [];
        }
        $seen = [];
        $ids = [];
        foreach ($rows as $r) {
            $text = strtolower(trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags((string) $r->message), ENT_QUOTES, 'UTF-8'))));
            if (strlen($text) < 40) {
                continue; // "Done." twice is two answers
            }
            $key = md5($text);
            if (isset($seen[$key])) {
                $ids[] = (int) $r->id;
            }
            $seen[$key] = true;
        }
        return $ids;
    }

    /**
     * The ticket's replies, newest first, for the "Messages Sahdev reads" list. sent_by_default is true
     * for the replies that fit the max_messages setting (the original message always goes in).
     */
    public static function messages(int $ticketId): array
    {
        if ($ticketId <= 0) {
            return [];
        }
        $max = max(1, (int) (Capsule::table('tblsahdevcli_settings')->value('max_messages') ?? 10)); // as TicketDataExtractor reads it
        $rows = Capsule::table('tblticketreplies')->where('tid', $ticketId)->whereNotIn('id', self::repeats($ticketId))->orderBy('id', 'desc')
            ->limit(self::MAX_LISTED)->get(['id', 'date', 'admin', 'name', 'message']);
        $out = [];
        foreach ($rows as $i => $r) {
            $admin = trim((string) $r->admin) !== '';
            $out[] = [
                'id'              => (int) $r->id,
                'admin'           => $admin,
                'author'          => $admin ? (string) $r->admin : ((string) $r->name !== '' ? (string) $r->name : 'Client'),
                'date'            => (string) $r->date,
                'snippet'         => self::snippet((string) $r->message),
                'sent_by_default' => $i < $max - 1,
            ];
        }
        return $out;
    }

    private static function snippet(string $html): string
    {
        $text = trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES, 'UTF-8')));
        return self::clip($text, 160);
    }

    /** A posted value as typed: WHMCS html-encodes $_POST (quotes, <, >, &). Decoding twice is harmless. */
    public static function text($raw): string
    {
        return html_entity_decode((string) $raw, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /**
     * Without HTML markup. Only tags a reply editor writes are removed: strip_tags() also deleted what staff
     * typed as text, such as <VirtualHost> or <IfModule mod_rewrite.c>, so the model never saw it.
     */
    private static function untag(string $s): string
    {
        return (string) preg_replace('~</?(?:p|br|div|span|strong|b|i|em|u|s|ul|ol|li|a|h[1-6]|blockquote|pre|code|table|thead|tbody|tr|td|th|hr|img|font)(?:\s[^<>]*)?/?>~i', '', $s);
    }

    private static function clip(string $s, int $max): string
    {
        return mb_strlen($s) > $max ? rtrim(mb_substr($s, 0, $max)) . '…' : $s;
    }
}
