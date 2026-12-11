<?php

namespace SahdevCloud\Lib;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

/**
 * Makes a ticket analysis safe to show: every text field a string and CLIENT_REPLY the message itself.
 * Sahdev Cloud already does this for new drafts (App\Engine\ModelOutput); this side covers drafts cached
 * before that, and an older Cloud. Without it a field sent as a list showed as "Array", and a model's
 * scorer JSON showed as the draft (2026-12-11).
 */
class AnalysisText
{
    const TEXT_KEYS = ['ROOT_CAUSE', 'RESPONSIBILITY', 'RISK_LEVEL', 'INTERNAL_ACTION_PLAN', 'REPLY_NOTES'];
    const REPLY_KEYS = ['CLIENT_REPLY', 'reply', 'response', 'message', 'answer', 'text', 'content', 'body'];
    const PLACEHOLDERS = ['No reply generated.', 'Analysis failed.', 'Review raw response.', 'Review raw output', 'Analysis parsed from text'];

    /** The analysis with string fields; CLIENT_REPLY '' when there is no message in it. */
    public static function analysis(array $d): array
    {
        $d['CLIENT_REPLY'] = self::reply($d['CLIENT_REPLY'] ?? '');
        foreach (self::TEXT_KEYS as $key) {
            if (array_key_exists($key, $d)) {
                $text = self::flatten($d[$key], $key === 'INTERNAL_ACTION_PLAN');
                $d[$key] = in_array($text, self::PLACEHOLDERS, true) ? '' : $text;
            }
        }

        return $d;
    }

    /** A reply value as text: lists joined, JSON unwrapped; '' for JSON with no message (scores only). */
    public static function reply($value, int $depth = 0): string
    {
        if ($depth > 3) {
            return '';
        }
        if (is_string($value)) {
            $text = trim($value);
            $json = trim((string) preg_replace('/^```(?:json)?\s*|\s*```$/i', '', $text));
            if ($json === '' || ($json[0] !== '{' && $json[0] !== '[')) {
                return in_array($text, self::PLACEHOLDERS, true) ? '' : $text;
            }
            $decoded = json_decode($json, true);
            if (!is_array($decoded)) {
                // Not JSON after all, or cut off: show it only if it is not an object's opening.
                return preg_match('/^\{\s*"/', $json) ? '' : $text;
            }
            $value = $decoded;
        }
        if (!is_array($value)) {
            return '';
        }
        if (self::isList($value)) {
            if (isset($value[0]) && is_array($value[0]) && !self::isList($value[0])) {
                return self::reply($value[0], $depth + 1);
            }

            return self::flatten($value);
        }
        $upper = array_change_key_case($value, CASE_UPPER);
        foreach (self::REPLY_KEYS as $key) {
            $k = strtoupper($key);
            if (isset($upper[$k])) {
                $reply = self::reply($upper[$k], $depth + 1);
                if ($reply !== '') {
                    return $reply;
                }
            }
        }
        foreach (['ANALYSIS', 'RESULT', 'DATA', 'OUTPUT'] as $k) {
            if (isset($upper[$k]) && is_array($upper[$k])) {
                $reply = self::reply($upper[$k], $depth + 1);
                if ($reply !== '') {
                    return $reply;
                }
            }
        }

        return '';
    }

    /** Lists become lines (numbered for a plan), objects "Label: value" lines. Never "Array". */
    public static function flatten($value, bool $numbered = false): string
    {
        if (is_string($value)) {
            return trim($value);
        }
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }
        if (!is_array($value)) {
            return '';
        }
        $list = self::isList($value);
        $lines = [];
        foreach ($value as $key => $item) {
            $line = self::flatten($item);
            if ($line === '') {
                continue;
            }
            $lines[] = $list ? $line : ucfirst(strtolower(str_replace('_', ' ', (string) $key))) . ': ' . $line;
        }
        if ($list && $numbered && count($lines) > 1) {
            foreach ($lines as $i => $line) {
                $lines[$i] = preg_match('/^\s*(?:\d+[.)]|[-*])\s/', $line) ? $line : ($i + 1) . '. ' . $line;
            }

            return implode("\n", $lines);
        }

        return implode($list && !$numbered ? "\n\n" : "\n", $lines);
    }

    private static function isList(array $a): bool
    {
        return $a === [] || array_keys($a) === range(0, count($a) - 1);
    }
}
