<?php
/**
 * Offline regression: Incident Center › Alert sounds (IncidentSounds, 6.9.30). Each admin's pop-up, tone
 * and count per kind of incident alert: cleaning, saving with their other preferences (AdminPreferences),
 * keeping them when the My Preferences form saves, the tab's markup, and the page and script wiring.
 * Real SQL on in-memory SQLite through illuminate/database (as test_mobile_notify_prefs.php).
 *
 *   php scratch/test_incident_sounds.php
 */

namespace {
    define('WHMCS', true);
    $vendor = getenv('SAHDEV_VENDOR') ?: dirname(__DIR__, 2) . '/sahdev-cloud/vendor/autoload.php';
    if (!is_file($vendor) || !extension_loaded('pdo_sqlite')) { echo "SKIP: no illuminate/database at {$vendor}, or no pdo_sqlite\n"; exit(0); }
    require $vendor;
    $capsule = new Illuminate\Database\Capsule\Manager();
    $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
    $capsule->setAsGlobal();
    class_alias(Illuminate\Database\Capsule\Manager::class, 'WHMCS\Database\Capsule');
    error_reporting(E_ALL);
    set_error_handler(function ($level, $message, $file, $line) { throw new ErrorException($message, 0, $level, $file, $line); });
}

namespace SahdevCloud\Lib {
    // AdminPreferences asks ProviderPicker only for a default AI model, which this test never sets.
    class ProviderPicker
    {
        public static function isValidActiveProviderId(int $id): bool { return false; }
    }
}

namespace {
    $root = dirname(__DIR__);
    // ProviderPicker is stubbed above: skip the real file's require.
    $src = file_get_contents($root . '/lib/AdminPreferences.php');
    eval('?>' . str_replace('__DIR__', var_export($root . '/lib', true), str_replace("require_once __DIR__ . '/ProviderPicker.php';", '', $src)));
    require $root . '/lib/IncidentSounds.php';

    use SahdevCloud\Lib\AdminPreferences as P;
    use SahdevCloud\Lib\IncidentSounds as S;

    $failures = 0;
    $passes = 0;
    function check($cond, string $label): void
    {
        global $failures, $passes;
        if ($cond) { $passes++; echo "  [PASS] {$label}\n"; } else { $failures++; echo "  [FAIL] {$label}\n"; }
    }

    echo "[1/4] Defaults and cleaning...\n";
    $d = S::defaults();
    check(array_keys($d) === ['opened', 'warning', 'update', 'recovered', 'help', 'reminder', 'repeat'], 'six kinds, the ones IncidentTeam::notify sends, then "Ring again"');
    check($d['repeat'] === ['rounds' => 2, 'gap' => 2], '"Ring again if nobody answers" is on: 2 rounds, 2 minutes apart');
    check(S::clean(['repeat' => ['rounds' => '3', 'gap' => '5']])['repeat'] === ['rounds' => 3, 'gap' => 5]
        && S::clean(['repeat' => ['rounds' => '1', 'gap' => 1]])['repeat'] === ['rounds' => 1, 'gap' => 1], 'known rounds and gaps are kept (1 round = off)');
    check(S::clean(['repeat' => ['rounds' => 9, 'gap' => '0']])['repeat'] === $d['repeat'] && S::clean(['repeat' => 'x'])['repeat'] === $d['repeat'],
        'unknown rounds, gaps or junk keep the defaults');
    check($d['opened'] === ['on' => true, 'tone' => 'alert', 'times' => 1] && $d['update']['tone'] === 'chime' && $d['recovered']['tone'] === 'recovered',
        'defaults are the tones admins heard before, once, all on');
    $c = S::clean(['opened' => ['on' => '0', 'tone' => 'siren', 'times' => '0'], 'update' => ['tone' => 'evil<script>', 'times' => 4], 'help' => 'x', 'bogus' => ['on' => false]]);
    check($c['opened'] === ['on' => false, 'tone' => 'siren', 'times' => 0], 'a kind is turned off, takes a known tone and "until I look"');
    check($c['update'] === ['on' => true, 'tone' => 'chime', 'times' => 1], 'an unknown tone and an unknown count keep the defaults');
    check($c['help'] === $d['help'] && !isset($c['bogus']), 'junk for a kind is ignored, unknown kinds are dropped');
    check(S::clean(null) === $d && S::clean('nope') === $d, 'nothing saved: the defaults');
    $notify = file_get_contents($root . '/ui/admin-notify.js');
    $missing = array_filter(array_keys(S::TONES), function ($t) use ($notify) { return !preg_match('/\b' . $t . ': \[\[/', $notify); });
    check(!$missing, 'every tone admins can pick exists in ui/admin-notify.js' . ($missing ? ' (missing: ' . implode(', ', $missing) . ')' : ''));

    echo "\n[2/4] Saving per admin...\n";
    P::ensureSchema();
    check(S::forAdmin(7) === $d, 'an admin who never chose gets the defaults');
    S::saveFromPost(7, ['sound_opened_on' => '1', 'sound_opened_tone' => 'beacon', 'sound_opened_times' => '3',
        'sound_update_tone' => 'knock', 'sound_update_times' => '1', 'sound_warning_on' => '1', 'sound_warning_tone' => 'pulse', 'sound_warning_times' => '0']);
    $s = S::forAdmin(7);
    check($s['opened'] === ['on' => true, 'tone' => 'beacon', 'times' => 3], 'a new incident: on, Beacon, 3 times');
    check($s['update']['on'] === false && $s['update']['tone'] === 'knock', 'an unticked Pop up turns the kind off (its tone is kept)');
    check($s['warning']['times'] === 0 && $s['recovered']['on'] === false, '"Until I look" is kept; kinds left unticked on the form are off');
    check($s['repeat'] === $d['repeat'], 'a form without the repeat fields keeps the default repeat');
    S::saveFromPost(9, ['repeat_rounds' => '3', 'repeat_gap' => '5']);
    check(S::forAdmin(9)['repeat'] === ['rounds' => 3, 'gap' => 5], 'repeat_rounds and repeat_gap are saved');
    S::saveFromPost(9, ['repeat_rounds' => '1', 'repeat_gap' => '1']);
    check(S::forAdmin(9)['repeat']['rounds'] === 1, '"Off" is saved');
    check(S::forAdmin(8) === $d, 'another admin is not affected');
    // The My Preferences page saves its own fields only: the alert sounds must survive it.
    P::save(7, ['default_provider_id' => 0, 'tone_default' => 'Friendly', 'ui_theme' => 'remastered', 'features' => []]);
    check(S::forAdmin(7)['opened']['tone'] === 'beacon' && P::load(7)['tone_default'] === 'Friendly', 'saving My Preferences keeps the alert sounds');
    S::saveFromPost(7, ['sound_opened_on' => '1', 'sound_opened_tone' => 'alert', 'sound_opened_times' => '1']);
    check(P::load(7)['tone_default'] === 'Friendly', 'saving alert sounds keeps the other preferences');

    echo "\n[3/4] The Alert sounds tab...\n";
    $html = S::render(['action_url' => 'addonmodules.php?module=sahdevcloud&amp;action=incidents', 'csrf' => '<input type="hidden" name="token" value="t" />',
        'sounds' => S::clean(['opened' => ['tone' => 'siren', 'times' => 5], 'reminder' => ['on' => false], 'repeat' => ['rounds' => 3, 'gap' => 1]])]);
    check(substr_count($html, 'data-sdv-sound-row=') === 7 && substr_count($html, 'data-sdv-sound-play=') === 6, 'one row and one Play button per kind, plus the "Ring again" row');
    check((bool) preg_match('/name="repeat_rounds">.*?<option value="3" selected>3 rounds/s', $html) && (bool) preg_match('/name="repeat_gap">.*?<option value="1" selected>1 min apart/s', $html),
        'the saved rounds and gap are selected');
    check(strpos($html, 'name="token" value="t"') !== false && strpos($html, 'name="incident_sounds_save"') !== false && strpos($html, '&amp;tab=sounds') !== false, 'posts to the Alert sounds tab with the CSRF token');
    check((bool) preg_match('/name="sound_opened_tone">.*?<option value="siren" selected>Siren/s', $html) && (bool) preg_match('/name="sound_opened_times">.*?<option value="5" selected>/s', $html), 'the saved tone and count are selected');
    check((bool) preg_match('/name="sound_reminder_on" value="1" aria-describedby/', $html) && !preg_match('/name="sound_reminder_on" value="1" checked/', $html), 'a kind that is off is unticked');
    check(substr_count($html, '<label class="sr-only" for="sdvSound_') === 14, 'every select has a label');
    check(strpos($html, 'window.SahdevNotify.test(t,n>0?n:3)') !== false, 'Play sounds the chosen tone that many times ("until I look" plays three)');

    echo "\n[4/4] Page and script wiring...\n";
    $ctrl = file_get_contents($root . '/controllers/AdminController.php');
    check(strpos($ctrl, "'rules', 'sounds'], true)") !== false && strpos($ctrl, "IncidentSounds::render([") !== false, 'the Incident Center knows the sounds tab');
    check((bool) preg_match("/check_token\(\"form\"\);\s+if \(isset\(\\\$_POST\['incident_sounds_save'\]\)\)/", $ctrl), 'saving sits behind the WHMCS CSRF check');
    check(strpos(file_get_contents($root . '/lib/IncidentCenterPage.php'), "'sounds' => 'Alert sounds'") !== false, 'the tab bar shows Alert sounds');
    check(strpos(file_get_contents($root . '/hooks.php'), "'sounds' => \\SahdevCloud\\Lib\\IncidentSounds::forAdmin((int) \$adminId)") !== false, 'the top bar script gets this admin\'s choices');
    $hi = file_get_contents($root . '/ui/header-incidents.js');
    check(strpos($hi, 'pref(a.kind).on') !== false && strpos($hi, "notify().ring(id, p.tone, 600, Date.now(), { untilWatched: true })") !== false, 'the top bar uses the choices: off kinds stay quiet, "until I look" rings');
    check(strpos($hi, 'REPEAT[kind] && rep.rounds > 1') !== false && strpos($hi, 'untilWatched: true, rounds: rep.rounds, gap: rep.gap, times: p.times') !== false
        && strpos($hi, 'var REPEAT = { opened: 1, warning: 1, help: 1 };') !== false && S::REPEAT_KINDS === ['opened', 'warning', 'help'],
        'new incidents, warnings and help asks ring again until the admin looks; the JS kinds match REPEAT_KINDS');
    $hooks = file_get_contents($root . '/hooks.php');
    check(strpos($hooks, "'repeat' => \\SahdevCloud\\Lib\\IncidentSounds::forAdmin((int) \$adminId)['repeat']") !== false
        && strpos(file_get_contents($root . '/lib/LiveConsolePage.php'), "'repeat' => IncidentSounds::forAdmin(\$adminId)['repeat']") !== false,
        'chat alerts and the live console get this admin\'s repeat');
    check(strpos(file_get_contents($root . '/ui/live-chat-alerts.js'), 'r.at, N.repeatOpts(cfg.repeat));') !== false
        && strpos(file_get_contents($root . '/ui/live-console.js'), 'r.at, N.repeatOpts(cfg.repeat));') !== false, 'a summon rings in rounds on every admin page and in the live console');

    echo "\n" . ($failures === 0 ? "PASS: all {$passes} checks\n" : "FAIL: {$failures} of " . ($passes + $failures) . " checks\n");
    exit($failures === 0 ? 0 : 1);
}
