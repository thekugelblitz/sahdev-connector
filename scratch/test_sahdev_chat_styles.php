<?php
// The six Sahdev client chat styles: classes, CSS, Home screen and Ask bar markup, brand contrast,
// and the Cloud settings option list. Renders the real widget offline.
require __DIR__ . '/copilot_fixture.php';
require dirname(__DIR__) . '/hooks.php';

use SahdevCloud\Lib\ClientChatStyles;

$failures = 0;
function check($ok, $label) {
    global $failures;
    echo ($ok ? 'PASS' : 'FAIL') . ': ' . $label . "\n";
    if (!$ok) $failures++;
}
function render_widget(array $settings) {
    $row = &\WHMCS\Database\Capsule::$rows['tblsahdevcli_settings'][0];
    $row = array_merge($row, ['client_chat_kb_enabled' => 1, 'client_chat_whatsapp_enabled' => 0, 'client_chat_whatsapp_number' => '', 'client_chat_logo' => '', 'client_chat_brand_color' => '#0d6efd'], $settings);
    return sahdevcloud_render_client_livechat_widget(['systemurl' => 'https://whmcs.example.test/']);
}

$ids = ['sahdev_paper', 'sahdev_ink', 'sahdev_transcript', 'sahdev_home', 'sahdev_drawer', 'sahdev_askbar'];
check(array_keys(ClientChatStyles::THEMES) === $ids, 'six theme ids in order');

$css = ClientChatStyles::css(false);
foreach ($ids as $id) {
    $html = render_widget(['client_chat_theme' => $id]);
    check(strpos($html, 'class="sdv-theme-' . $id . ' sdv-sahdev-style') !== false, "$id: window class");
    check(strpos($html, 'sdv-lt-' . $id . '"') !== false, "$id: launcher class");
    check($id === 'sahdev_askbar' || strpos($css, '.sdv-lt-' . $id) !== false, "$id: launcher CSS");
    check(strpos($css, '.sdv-theme-' . $id) !== false && strpos($html, '.sdv-theme-' . $id) !== false, "$id: CSS block in the page");
    check((strpos($html, 'id="sdv-cl-home"') !== false) === ($id === 'sahdev_home'), "$id: Home panel only for sahdev_home");
    check((strpos($html, 'sdv-home-back') !== false) === ($id === 'sahdev_home'), "$id: back button only for sahdev_home");
    check((strpos($html, 'id="sdv-askbar"') !== false) === ($id === 'sahdev_askbar'), "$id: Ask bar only for sahdev_askbar");
    check(strpos($html, '<div class="sdv-cl-avatar"><div class="sdv-siri-orb-wrap"') !== false, "$id: header mark is the live orb");
    $hl = render_widget(['client_chat_theme' => $id, 'client_chat_logo' => 'https://whmcs.example.test/logo.png']);
    check(strpos($hl, '<div class="sdv-cl-avatar"><div class="sdv-siri-orb-wrap"') !== false, "$id: header mark is the orb even with a logo set");
    check(strpos($html, "if (sdvTypingOrbHtml) return '<div class=\"sdv-bot-header-badge\">' + sdvTypingOrbHtml") !== false, "$id: AI messages carry the orb");
    check(strpos($html, 'id="sdv-cl-input"') !== false && strpos($html, 'id="sdv-cl-send"') !== false, "$id: chat input and send button kept");
    foreach (['circular', 'pill'] as $shape) {
        $h = render_widget(['client_chat_theme' => $id, 'client_chat_launcher_style' => $shape]);
        $p = strpos($h, 'id="sdv-client-chat-launcher"');
        $q = $p === false ? false : strpos($h, 'sdv-siri-orb-aura', $p);
        check($q !== false && $q - $p < 4000 && strpos(substr($h, $p, $q - $p), '<svg') === false, "$id ($shape): chat button shows the orb, not the icon");
    }
    check(strpos($html, 'var sdvTypingOrbHtml = "<div class=\"sdv-siri-orb-wrap\"') !== false, "$id: orb while the AI writes");
}
$bar = render_widget(['client_chat_theme' => 'sahdev_askbar']);
check((bool) preg_match('#<div class="sdv-askbar-mark"><div class="sdv-siri-orb-wrap"#', $bar), 'Ask bar: orb at the left');
check(strpos($bar, 'onfocus="window.sdvcAskBarOpen&&window.sdvcAskBarOpen();" onclick="window.sdvcAskBarOpen&&window.sdvcAskBarOpen();"') !== false && strpos($bar, 'window.sdvcAskBarOpen = function') !== false, 'Ask bar: click or focus opens the chat');
$home = render_widget(['client_chat_theme' => 'sahdev_home']);
check((bool) preg_match('#<span class="sdv-home-logo"><div class="sdv-siri-orb-wrap"#', $home), 'Home: start panel shows the orb');
check(strpos($css, '@media (prefers-reduced-motion:reduce)') !== false, 'orb holds still under reduced motion');
check(strpos($home, "if (e.key === 'Escape' && isOpen)") !== false, 'Esc closes the open chat');
check(strpos($home, 'if (welcome) msgsEl.appendChild(welcome);') !== false, 'restored chat keeps the welcome message');
// Guest and client chats come back after a reload: client_chat_init answers status "success" (the session state is status_chat).
$ajax = file_get_contents(dirname(__DIR__) . '/ajax.php');
$a = strpos($ajax, "if (\$action === 'client_chat_init') {");
$b = strpos($ajax, "if (\$action === 'client_chat_get_history')", $a);
$init = substr($ajax, $a, $b - $a);
check(substr_count($init, "'status'              =>") === 1 && strpos($init, "'status'              => 'success'") !== false, 'client_chat_init answers status success once (chat restores after reload)');
foreach (['modern_light', 'apple_siri'] as $other) {
    $h = render_widget(['client_chat_theme' => $other, 'client_chat_launcher_style' => 'circular']);
    $p = strpos($h, 'id="sdv-client-chat-launcher"');
    $seg = substr($h, $p, 3000);
    check(strpos($seg, '<svg') !== false && strpos($seg, 'sdv-siri-orb') === false, "$other: chat button keeps its icon");
    check(strpos($h, 'var sdvTypingOrbHtml = "";') !== false, "$other: typing dots kept");
}

$old = render_widget(['client_chat_theme' => 'modern_light']);
check(strpos($old, 'sdv-sahdev-style') === false && strpos($old, '--sdv-s-paper') === false, 'modern_light: no Sahdev style CSS or class');
check(strpos($old, 'id="sdv-cl-home"') === false && strpos($old, 'id="sdv-askbar"') === false, 'modern_light: no Home panel, no Ask bar');
check(strpos($old, '--sdv-on-brand:#ffffff;') !== false, 'root has --sdv-on-brand');

$home = render_widget(['client_chat_theme' => 'sahdev_home', 'client_chat_kb_enabled' => 0]);
check(strpos($home, 'sdv-hc-kb') === false && strpos($home, 'sdv-hc-ask') !== false && strpos($home, 'sdv-hc-ticket') !== false, 'Home: no help-articles card when KB is off');
check(strpos($home, 'sdv-hc-wa') === false, 'Home: no WhatsApp card when WhatsApp is off');
$home = render_widget(['client_chat_theme' => 'sahdev_home', 'client_chat_whatsapp_enabled' => 1, 'client_chat_whatsapp_number' => '+1 555 0100']);
check(strpos($home, 'sdv-hc-kb') !== false && strpos($home, 'sdv-hc-wa') !== false, 'Home: KB and WhatsApp cards when on');
check(strpos($home, 'class="sdv-theme-sahdev_home sdv-sahdev-style sdv-home-on"') !== false, 'Home: opens on the start panel');
$drawer = render_widget(['client_chat_theme' => 'sahdev_drawer', 'client_chat_launcher_style' => 'circular']);
check(strpos($drawer, 'sdv-launcher-pill sdv-lt-sahdev_drawer') !== false, 'Drawer: edge tab always shows the launcher text');
check(strpos(ClientChatStyles::css(true), 'left:0!important;right:auto!important') !== false, 'Drawer: left position docks to the left edge');

foreach ([
    '#ffffff' => '#141210', '#000000' => '#ffffff', '#0d6efd' => '#ffffff', '#ff6c2c' => '#141210',
    '#ffd400' => '#141210', '#fff' => '#141210', '#1f7a3e' => '#ffffff', '#E2551B' => '#141210', '#b4430f' => '#ffffff', 'blue' => '#ffffff', '' => '#ffffff',
] as $brand => $want) {
    check(ClientChatStyles::onBrand($brand) === $want, "onBrand($brand) = $want");
}
$lum = function ($hex) {
    $l = 0;
    foreach ([0.2126, 0.7152, 0.0722] as $i => $w) { $c = hexdec(substr($hex, $i * 2, 2)) / 255; $l += $w * ($c <= 0.03928 ? $c / 12.92 : pow(($c + 0.055) / 1.055, 2.4)); }
    return $l;
};
$ratio = function ($a, $b) use ($lum) { $x = $lum($a); $y = $lum($b); return (max($x, $y) + 0.05) / (min($x, $y) + 0.05); };
foreach (['#ffd400', '#0d6efd', '#7dd3fc', '#1e1b4b'] as $brand) {
    preg_match('/--sdv-s-accent:#([0-9a-f]{6});--sdv-s-accent-dark:#([0-9a-f]{6});/', ClientChatStyles::rootVars($brand), $m);
    check($m && $ratio($m[1], 'fffdfa') >= 4.5 && $ratio($m[2], '141210') >= 4.5, "accent colours for $brand read on paper and on ink");
}
check(strpos(ClientChatStyles::rootVars('red'), '--sdv-s-accent:var(--sdv-brand);') !== false, 'non-hex brand colour falls back to the brand variable');

if (PHP_VERSION_ID < 80000) {
    // The settings UI builder is a developer script written for PHP 8; the 8.2 job checks it.
    echo "SKIP: settings option list (builder needs PHP 8)\n";
    echo $failures ? "\nFAIL: $failures check(s) failed\n" : "\nPASS: Sahdev chat styles\n";
    exit($failures ? 1 : 0);
}
$out = tempnam(sys_get_temp_dir(), 'sdvui');
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/scripts/settings_ui_build.php') . ' ' . escapeshellarg($out), $lines, $code);
$ui = json_decode((string) file_get_contents($out), true);
@unlink($out);
$options = null;
$find = function ($node) use (&$find, &$options) {
    if (!is_array($node)) return;
    if (($node['key'] ?? null) === 'client_chat_theme' && isset($node['options'])) { $options = $node['options']; return; }
    foreach ($node as $child) $find($child);
};
$find($ui);
$values = $options ? array_column($options, 'label', 'value') : [];
check($code === 0 && $values, 'settings UI builds with a client_chat_theme option list');
foreach (ClientChatStyles::THEMES as $id => $label) {
    check(($values[$id] ?? null) === $label, "settings option $id = $label");
}
check(isset($values['modern_light']), 'settings options keep modern_light');
$registry = json_decode(file_get_contents(dirname(__DIR__) . '/docs/saas/contracts/settings-registry.json'), true);
check(($registry['settings']['client_chat_theme']['default'] ?? null) === 'modern_light', 'default theme stays modern_light');

if ($failures) {
    echo "\nFAIL: $failures check(s) failed\n";
    exit(1);
}
echo "\nPASS: Sahdev chat styles\n";
