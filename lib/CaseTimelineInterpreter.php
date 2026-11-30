<?php
namespace SahdevCloud\Lib;

/**
 * Text preparation for the Case Timeline. Interpretation (titles, highlights, badges, current state)
 * runs on Sahdev Cloud (timeline/interpret); this only turns a WHMCS message into plain text first.
 */
class CaseTimelineInterpreter
{
    /** The first 12000 characters of a WHMCS message as plain text (redacted before it is sent to Cloud). */
    public static function plainText(string $raw): string
    {
        $text = preg_replace('~<(?:br\s*/?|/p|/div|/li)>~i', "\n", mb_substr($raw, 0, 12000));
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return str_replace(["\r\n", "\r", "\xc2\xa0"], ["\n", "\n", ' '], $text);
    }
}
