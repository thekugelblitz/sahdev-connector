<?php

namespace SahdevCloud\Lib;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

/**
 * 6.10.40: what an offered change will really write, read from the stored step itself and never from the summary the AI
 * wrote for it: which file, the old and the new text, or the values that are set. The client's approval page and the
 * staff's Hosting Changes draw the same thing. Passwords and keys are hidden first (ChangeHistory::mask()).
 */
final class ChangeSteps
{
    /** Lines and characters of one text on the page; the rest is counted, never dropped in silence. */
    const MAX_LINES = 300;
    const MAX_CHARS = 20000;
    /** Names of inputs that say little to a person; every other name is shown as it is, without the underscores. */
    const NAMES = ['op' => 'Action', 'sourcefiles' => 'File', 'destfiles' => 'New name or place', 'metadata' => 'Value', 'dir' => 'Folder', 'domain' => 'Site'];

    /**
     * @param string|null $input the "input" column of an offer
     * @return array[] title, file, note, warn, bad (it cannot run), lines ([' '|'-'|'+', text]), more (lines left out), fields ([name, value])
     */
    public static function of(string $fix, $input): array
    {
        // The label of every other kind is written by PHP from the values themselves, so it already says it all.
        $input = $fix === 'mcp' ? (array) json_decode((string) $input, true) : [];
        $none = ['title' => '', 'file' => '', 'note' => '', 'warn' => '', 'bad' => false, 'lines' => [], 'more' => 0, 'fields' => []];
        $out = [];
        foreach ($input as $s) {
            if (!is_array($s)) {
                continue;
            }
            $args = (array) ($s['arguments'] ?? []);
            $user = (string) ($s['cp_user'] ?? '');
            $edit = is_array($s['edit'] ?? null) ? $s['edit'] : null;
            $step = ['title' => trim((string) ($s['summary'] ?? ''))] + $none;
            // The same test McpTools makes before it saves a file.
            if (preg_match('/save_file_content$/', (string) ($s['tool'] ?? ''))) {
                $step['file'] = self::path($args, $user);
                if ($edit !== null) {
                    $step = self::edited($step, (string) self::text($edit['find'] ?? ''), (string) self::text($edit['replace'] ?? ''));
                } elseif (!is_string($args['content'] ?? null)) {
                    $step['bad'] = true;
                    $step['warn'] = 'This step does not say what to write in the file, so it cannot be made.';
                } elseif ($args['content'] === '') {
                    $step['warn'] = 'This leaves the file empty.';
                } else {
                    $step['note'] = 'Everything that is in the file now is replaced by this text.';
                    $step = self::cut($step, array_map(static function ($l) { return ['+', $l]; }, self::ended(self::lines((string) ChangeHistory::mask($args['content'])))));
                }
            } else {
                $step['fields'] = self::fields($args, $user);
            }
            $out[] = $step;
        }

        return $out;
    }

    /** True when a step cannot run as it is stored, so there is nothing to approve. */
    public static function broken(array $steps): bool
    {
        return (bool) array_filter(array_column($steps, 'bad'));
    }

    /** One replaced piece of text as lines: what stays, what goes, what comes. */
    private static function edited(array $step, string $find, string $replace): array
    {
        [$old, $new] = [self::lines((string) ChangeHistory::mask($find)), self::lines((string) ChangeHistory::mask($replace))];
        if ($old === $new && $find !== $replace) {
            $step['warn'] = 'Only a hidden value, such as a password or a key, changes in this text.';
        }
        // Text replaced by nothing is one empty line here: it is taken out, not replaced by an empty line.
        $new = $replace === '' ? [] : $new;
        if (end($old) === '' && (!$new || end($new) === '')) {
            [$old, $new] = [self::ended($old), self::ended($new)];
        }
        $head = $tail = [];
        while ($old && $new && $old[0] === $new[0]) {
            $head[] = [' ', array_shift($old)];
            array_shift($new);
        }
        while ($old && $new && end($old) === end($new)) {
            array_unshift($tail, [' ', array_pop($old)]);
            array_pop($new);
        }
        $as = static function (string $sign, array $lines) { return array_map(static function ($l) use ($sign) { return [$sign, $l]; }, $lines); };
        $step['note'] = $replace === '' ? 'This text is taken out of the file.' : 'Only this part of the file changes.';

        return self::cut($step, array_merge($head, $as('-', $old), $as('+', $new), $tail));
    }

    private static function lines(string $text): array
    {
        return preg_split('/\r\n|\n|\r/', $text) ?: [''];
    }

    /** The line end that closes a text is not a line of its own. */
    private static function ended(array $lines): array
    {
        return count($lines) > 1 && end($lines) === '' ? array_slice($lines, 0, -1) : $lines;
    }

    private static function cut(array $step, array $lines): array
    {
        $chars = 0;
        foreach ($lines as $i => [$sign, $text]) {
            $chars += mb_strlen($text);
            if ($i >= self::MAX_LINES || ($chars > self::MAX_CHARS && $i > 0)) {
                $step['more'] = count($lines) - $i;
                break;
            }
            $step['lines'][] = [$sign, mb_strlen($text) > self::MAX_CHARS ? mb_substr($text, 0, self::MAX_CHARS) . '…' : $text];
        }

        return $step;
    }

    /** Folder and file of a step. */
    private static function path(array $args, string $user): string
    {
        $dir = (string) self::text($args['dir'] ?? '');
        $path = ($dir === '' ? '' : $dir . '/') . self::text($args['file'] ?? $args['path'] ?? '');

        return self::short((string) preg_replace('~/+~', '/', $path), $user);
    }

    /** Without the home folder of this account in front of a path. A path into another account stays as it is, so nobody approves it unseen. */
    private static function short(string $text, string $user): string
    {
        return $user === '' ? $text : (string) preg_replace('~(?<![\w./-])/home\d*/' . preg_quote($user, '~') . '/(?=[^\s/])~', '', $text);
    }

    /** @return array[] [name, value], the values as a person reads them */
    private static function fields(array $args, string $user): array
    {
        $out = [];
        foreach ((array) ChangeHistory::mask($args) as $k => $v) {
            if ($v === null || $v === '' || $v === []) {
                continue;
            }
            $v = is_bool($v) ? ($v ? 'yes' : 'no') : self::short((string) self::text($v), $user);
            $out[] = [self::NAMES[$k] ?? ucfirst(str_replace('_', ' ', (string) $k)), mb_strlen($v) > 2000 ? mb_substr($v, 0, 2000) . '… (' . mb_strlen($v) . ' characters)' : $v];
        }

        return $out;
    }

    private static function text($v)
    {
        return is_scalar($v) ? $v : json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    // ---------------------------------------------------------------- markup

    public static function html(array $steps): string
    {
        $h = '';
        foreach ($steps as $s) {
            // One step has the title of the change itself, which stands above it.
            $h .= '<li class="cs-step">' . ($s['title'] !== '' && count($steps) > 1 ? '<p class="cs-title">' . self::e($s['title']) . '</p>' : '')
                . ($s['file'] !== '' ? '<p class="cs-file"><span>File</span> <code>' . self::e($s['file']) . '</code></p>' : '')
                . ($s['warn'] !== '' ? '<p class="cs-warn">' . self::e($s['warn']) . '</p>' : '')
                . ($s['note'] !== '' ? '<p class="cs-note">' . self::e($s['note']) . '</p>' : '');
            if ($s['lines']) {
                $h .= '<div class="cs-text" tabindex="0" role="group" aria-label="Text of the file">';
                foreach ($s['lines'] as [$sign, $text]) {
                    $tag = $sign === '-' ? 'del' : ($sign === '+' ? 'ins' : 'span');
                    $h .= '<' . $tag . ' class="cs-line">' . ($text === '' ? '&nbsp;' : self::e($text)) . '</' . $tag . '>';
                }
                $h .= '</div>' . ($s['more'] ? '<p class="cs-note">' . $s['more'] . ' more line' . ($s['more'] === 1 ? ' is' : 's are') . ' not shown here.</p>' : '')
                    . (in_array('-', array_column($s['lines'], 0), true) ? '<p class="cs-key"><del>Old text</del>' . (in_array('+', array_column($s['lines'], 0), true) ? ' <ins>New text</ins>' : '') . '</p>' : '');
            }
            if ($s['fields']) {
                $h .= '<dl class="cs-fields">';
                foreach ($s['fields'] as [$name, $value]) {
                    $h .= '<div><dt>' . self::e($name) . '</dt><dd>' . self::e($value) . '</dd></div>';
                }
                $h .= '</dl>';
            }
            $h .= '</li>';
        }

        return $h === '' ? '' : '<ol class="cs-steps' . (count($steps) === 1 ? ' is-one' : '') . '">' . $h . '</ol>';
    }

    /** Tints only, so the text keeps the colour of the page around it, light or dark. */
    public static function css(string $in): string
    {
        $mono = 'font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace';

        return str_replace('@', $in . ' ', '@.cs-steps{margin:0;padding:0 0 0 22px}@.cs-steps.is-one{list-style:none;padding:0}@.cs-step{margin:0 0 20px}@.cs-step:last-child{margin-bottom:0}'
            . '@.cs-step p{margin:0 0 6px}@.cs-title{font-weight:600;overflow-wrap:anywhere}@.cs-file code{' . $mono . ';color:inherit;background:rgba(128,128,128,.16);border:0;border-radius:4px;padding:2px 6px;overflow-wrap:anywhere;white-space:normal}'
            . '@.cs-warn{font-weight:600;border-radius:6px;padding:8px 12px;background:rgba(229,83,75,.16)}'
            . '@.cs-text{' . $mono . ';font-size:.9em;line-height:1.6;border:1px solid rgba(128,128,128,.35);border-radius:8px;padding:6px 0;margin:8px 0;max-height:22em;overflow:auto}'
            . '@.cs-line{display:block;color:inherit;background:none;text-decoration:none;white-space:pre-wrap;overflow-wrap:anywhere;padding:0 12px 0 28px;text-indent:-16px}@.cs-line:before{content:"";display:inline-block;width:16px;text-indent:0}'
            . '@del.cs-line{background:rgba(229,83,75,.18)}@del.cs-line:before{content:"-"}@ins.cs-line{background:rgba(46,160,67,.2)}@ins.cs-line:before{content:"+"}'
            . '@.cs-key{font-size:.9em}@.cs-key del,@.cs-key ins{color:inherit;text-decoration:none;border-radius:4px;padding:2px 8px;margin-right:6px}@.cs-key del{background:rgba(229,83,75,.18)}@.cs-key ins{background:rgba(46,160,67,.2)}'
            . '@.cs-fields{margin:8px 0 0}@.cs-fields>div{display:flex;flex-wrap:wrap;gap:2px 16px;padding:7px 0;border-top:1px solid rgba(128,128,128,.25)}@.cs-fields dt{flex:0 0 9em;font-weight:600;margin:0}'
            . '@.cs-fields dd{flex:1 1 12em;min-width:0;margin:0;white-space:pre-wrap;overflow-wrap:anywhere}');
    }

    private static function e(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
    }
}
