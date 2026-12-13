<?php

namespace SahdevCloud\Lib;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

/**
 * Incident Center › Alert sounds (6.9.30): for each kind of incident alert, whether it pops up on the
 * WHMCS admin pages, which tone it plays and how many times. Personal to each admin, kept with their
 * other preferences (AdminPreferences, key incident_sounds). ui/header-incidents.js gets them in its page
 * config and ui/admin-notify.js plays the tones. The phone app keeps its own choices (Settings ›
 * Notifications › Incident alerts) and sends them with its other notification choices (MobileNotifyPrefs).
 */
final class IncidentSounds
{
    /** kind => [title, what it is, default tone]. The default tones are the ones every admin heard before 6.9.30. */
    public const KINDS = [
        'opened'    => ['New incident', 'When Sahdev or a colleague opens an incident', 'alert'],
        'warning'   => ['Server warning', 'A server check needs a look before it becomes an incident', 'warning'],
        'update'    => ['Updates on an incident', 'Notes, status changes, status page posts, who joins or leaves', 'chime'],
        'recovered' => ['Recovered', 'All checks on a server are back to normal', 'recovered'],
        'help'      => ['Someone asks for your help', 'A colleague asks you to join an incident', 'alert'],
        'reminder'  => ['Reminders', 'An open incident still has nobody on it', 'warning'],
    ];

    /** The tones ui/admin-notify.js plays (its TONES), with the names admins see. */
    public const TONES = [
        'chime' => 'Chime', 'bell' => 'Bell', 'ping' => 'Ping', 'alert' => 'Alert', 'warning' => 'Double beep',
        'recovered' => 'Rising', 'beacon' => 'Beacon', 'pulse' => 'Fast pulse', 'siren' => 'Siren', 'knock' => 'Soft knock',
    ];

    /** How many times a tone plays. 0 repeats it until the admin looks at a WHMCS admin tab, for 10 minutes at most. */
    public const TIMES = [1 => 'Once', 2 => 'Twice', 3 => '3 times', 5 => '5 times', 0 => 'Until I look'];

    /**
     * 6.9.72 "Ring again if nobody answers": rounds in all (1 = off) and minutes between them. A round is the chosen
     * tone for these incident kinds, or the alert ring for a chat visitor who asks for a person (ui/live-chat-alerts.js,
     * ui/live-console.js). Rounds stop once the admin looks at a WHMCS admin tab (incidents) or someone answers (summons).
     */
    public const REPEAT_KINDS = ['opened', 'warning', 'help'];
    public const ROUNDS = [1 => 'Off', 2 => '2 rounds', 3 => '3 rounds'];
    public const GAPS = [1 => '1 min apart', 2 => '2 min apart', 5 => '5 min apart'];

    /** On by default: the point of 6.9.72 is that an unanswered alert is not missed. */
    public static function repeatDefaults(): array
    {
        return ['rounds' => 2, 'gap' => 2];
    }

    /** Every kind on, its old tone, once: what admins had before 6.9.30. */
    public static function defaults(): array
    {
        $out = [];
        foreach (self::KINDS as $kind => $d) {
            $out[$kind] = ['on' => true, 'tone' => $d[2], 'times' => 1];
        }
        $out['repeat'] = self::repeatDefaults();
        return $out;
    }

    /** Known kinds only, each with on, a known tone and a known count; anything unknown keeps the default. */
    public static function clean($raw): array
    {
        $out = self::defaults();
        if (!is_array($raw)) {
            return $out;
        }
        $r = $raw['repeat'] ?? null;
        if (is_array($r)) {
            foreach (['rounds' => self::ROUNDS, 'gap' => self::GAPS] as $k => $allowed) {
                if (isset($r[$k]) && is_numeric($r[$k]) && array_key_exists((int) $r[$k], $allowed)) {
                    $out['repeat'][$k] = (int) $r[$k];
                }
            }
        }
        foreach (self::KINDS as $kind => $d) {
            $r = $raw[$kind] ?? null;
            if (!is_array($r)) {
                continue;
            }
            if (array_key_exists('on', $r)) {
                $out[$kind]['on'] = !in_array($r['on'], [false, 0, '0', 'false', '', null], true);
            }
            if (isset($r['tone']) && is_string($r['tone']) && isset(self::TONES[$r['tone']])) {
                $out[$kind]['tone'] = $r['tone'];
            }
            if (isset($r['times']) && is_numeric($r['times']) && array_key_exists((int) $r['times'], self::TIMES)) {
                $out[$kind]['times'] = (int) $r['times'];
            }
        }
        return $out;
    }

    /** This admin's choices; the defaults when none were saved or they cannot be read. */
    public static function forAdmin(int $adminId): array
    {
        try {
            return self::clean(AdminPreferences::load($adminId)['incident_sounds'] ?? null);
        } catch (\Throwable $e) {
            return self::defaults();
        }
    }

    /** Saves the Alert sounds form (sound_<kind>_on, _tone, _times, then repeat_rounds and repeat_gap) for this admin. */
    public static function saveFromPost(int $adminId, array $post): array
    {
        $raw = [];
        foreach (self::KINDS as $kind => $d) {
            $raw[$kind] = ['on' => !empty($post["sound_{$kind}_on"]), 'tone' => (string) ($post["sound_{$kind}_tone"] ?? ''),
                'times' => (string) ($post["sound_{$kind}_times"] ?? '1')];
        }
        $raw['repeat'] = ['rounds' => (string) ($post['repeat_rounds'] ?? ''), 'gap' => (string) ($post['repeat_gap'] ?? '')];
        $prefs = AdminPreferences::load($adminId);
        $prefs['incident_sounds'] = self::clean($raw);
        AdminPreferences::save($adminId, $prefs);

        return $prefs['incident_sounds'];
    }

    private static function e($v): string
    {
        return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
    }

    /** The Alert sounds tab: one row per kind with Pop up, tone, how many times and Play. */
    public static function render(array $ctx): string
    {
        $sounds = (array) ($ctx['sounds'] ?? self::defaults());
        $dots = ['opened' => 'is-bad', 'warning' => 'is-warn', 'update' => 'is-brand', 'recovered' => 'is-ok', 'help' => 'is-bad', 'reminder' => 'is-warn'];
        $h = '<form method="post" action="' . $ctx['action_url'] . '&amp;tab=sounds" class="ic-stack" id="sdvAlertSounds">' . $ctx['csrf']
            . '<section class="ic-panel"><div class="ic-panel-head"><h3>Alert sounds</h3><span class="ic-meta">Only for you, on this WHMCS</span></div>'
            . '<div class="ic-panel-body"><p class="ic-hint">Choose how each kind of incident alert sounds on the WHMCS admin pages. '
            . 'Sounds play only in a browser tab you clicked in once, and the <strong>Sound</strong> button in the Sahdev menu at the top turns them all off. '
            . 'Phones have their own choices in the Sahdev app, under Settings, Notifications.</p></div><ul class="ic-list">';
        foreach (self::KINDS as $kind => $d) {
            $s = $sounds[$kind] ?? self::defaults()[$kind];
            $id = 'sdvSound_' . $kind;
            $tones = '';
            foreach (self::TONES as $key => $label) {
                $tones .= '<option value="' . self::e($key) . '"' . ($s['tone'] === $key ? ' selected' : '') . '>' . self::e($label) . '</option>';
            }
            $times = '';
            foreach (self::TIMES as $n => $label) {
                $times .= '<option value="' . (int) $n . '"' . ((int) $s['times'] === (int) $n ? ' selected' : '') . '>' . self::e($label) . '</option>';
            }
            $h .= '<li class="ic-row no-check ic-sound-row" data-sdv-sound-row="' . self::e($kind) . '">'
                . '<div><div class="ic-row-top"><span class="ic-dot ' . $dots[$kind] . '" aria-hidden="true"></span><span class="ic-row-title" id="' . $id . '_t">' . self::e($d[0]) . '</span></div>'
                . '<div class="ic-row-meta"><span>' . self::e($d[1]) . '</span></div></div>'
                . '<div class="ic-row-side ic-sound-controls">'
                . '<label class="ic-checkline ic-sound-on"><input type="checkbox" name="sound_' . $kind . '_on" value="1"' . (!empty($s['on']) ? ' checked' : '') . ' aria-describedby="' . $id . '_t" /> Pop up</label>'
                . '<label class="sr-only" for="' . $id . '_tone">Tone for ' . self::e(strtolower($d[0])) . '</label>'
                . '<select class="form-control input-sm" id="' . $id . '_tone" name="sound_' . $kind . '_tone">' . $tones . '</select>'
                . '<label class="sr-only" for="' . $id . '_times">How many times for ' . self::e(strtolower($d[0])) . '</label>'
                . '<select class="form-control input-sm" id="' . $id . '_times" name="sound_' . $kind . '_times">' . $times . '</select>'
                . '<button type="button" class="ic-btn is-quiet is-xs" data-sdv-sound-play="' . self::e($kind) . '"><i class="fas fa-play" aria-hidden="true"></i> Play</button>'
                . '</div></li>';
        }
        $repeat = (array) ($sounds['repeat'] ?? self::repeatDefaults());
        $select = function (string $name, array $options, int $current, string $label): string {
            $o = '';
            foreach ($options as $n => $text) {
                $o .= '<option value="' . (int) $n . '"' . ($current === (int) $n ? ' selected' : '') . '>' . self::e($text) . '</option>';
            }
            return '<label class="sr-only" for="sdvSound_' . $name . '">' . self::e($label) . '</label>'
                . '<select class="form-control input-sm" id="sdvSound_' . $name . '" name="' . $name . '">' . $o . '</select>';
        };
        $h .= '<li class="ic-row no-check ic-sound-row" data-sdv-sound-row="repeat">'
            . '<div><div class="ic-row-top"><span class="ic-dot is-bad" aria-hidden="true"></span><span class="ic-row-title">Ring again if nobody answers</span></div>'
            . '<div class="ic-row-meta"><span>New incident, server warning, a colleague asks for your help, and a chat visitor asks for a person. '
            . 'Stops once you look at WHMCS or someone answers the chat.</span></div></div>'
            . '<div class="ic-row-side ic-sound-controls">'
            . $select('repeat_rounds', self::ROUNDS, (int) ($repeat['rounds'] ?? 2), 'How many rounds')
            . $select('repeat_gap', self::GAPS, (int) ($repeat['gap'] ?? 2), 'Time between rounds')
            . '</div></li>';
        $h .= '</ul><div class="ic-panel-body ic-toolbar"><button type="submit" name="incident_sounds_save" value="1" class="ic-btn is-primary is-sm">Save</button>'
            . '<span class="ic-muted">"Until I look" repeats every few seconds while you are away from WHMCS, for 10 minutes at most.</span></div></section></form>'
            // Play: the tone as many times as chosen ("until I look" plays three); off kinds still play so they can be tried.
            . '<script>(function(){var f=document.getElementById("sdvAlertSounds");if(!f)return;f.addEventListener("click",function(e){'
            . 'var b=e.target.closest?e.target.closest("[data-sdv-sound-play]"):null;if(!b||!window.SahdevNotify)return;var k=b.getAttribute("data-sdv-sound-play");'
            . 'var t=f.querySelector("[name=sound_"+k+"_tone]").value,n=parseInt(f.querySelector("[name=sound_"+k+"_times]").value,10);'
            . 'window.SahdevNotify.test(t,n>0?n:3);});})();</script>';

        return $h;
    }
}
