<?php
/**
 * Source checks for the live chat takeover UI: the admin "visitor waiting" toast (hooks.php config,
 * ui/live-chat-alerts.js and ui/admin-notify.js since 6.9.19), the client widget's scoped CSS, takeover bar
 * and send button in hooks.php, and the embed.js script path.
 *
 *   php scratch/test_embed_takeover_widget.php
 */

echo "=== TESTING WIDGET & EMBED TAKEOVER ENHANCEMENTS ===\n\n";

// Windows checkouts get CRLF (core.autocrlf): match the multi-line snippets on LF.
$read = function ($path) { return str_replace("\r\n", "\n", file_get_contents(__DIR__ . '/../' . $path)); };
$hooksCode = $read('hooks.php');
$alertsCode = $read('ui/live-chat-alerts.js');
$notifyCode = $read('ui/admin-notify.js');
$embedCode = $read('embed.js');
$modEmbedCode = $read('modules/addons/sahdevcloud/embed.js');

$allPassed = true;
$check = function ($label, $ok) use (&$allPassed) {
    echo $label . ': ' . ($ok ? 'PASS' : 'FAIL') . "\n";
    $allPassed = $allPassed && $ok;
};

// 1. The alerts config hands a relative console URL to ui/live-chat-alerts.js, which builds chat links from it
$check('1. Relative clean consoleUrl in admin notification toast',
    strpos($hooksCode, "'console' => 'addonmodules.php?module=sahdevcloud&action=live_console',") !== false
    && strpos($alertsCode, "return cfg.console + '&session_uuid=' + encodeURIComponent(uuid)") !== false);

// 2. Accept: admin-notify.js stops the default click for actions with onClick; the action claims, then navigates
$check('2. Accept button click listener has preventDefault & direct navigation',
    strpos($notifyCode, "if (a && a.onClick) { e.preventDefault(); a.onClick(e, b); }") !== false
    && strpos($alertsCode, "window.location.href = link(s.session_uuid, true);") !== false);

// 3. No adminBase prepended to the console URL
$check('3. Doubled adminBase removed from consoleUrl',
    strpos($hooksCode, "var consoleUrl = adminBase + 'addonmodules.php?module=sahdevcloud&action=live_console';") === false
    && strpos($alertsCode, 'adminBase') === false);

// 4. Scoped CSS button & SVG isolation reset
$check('4. Scoped CSS button, SVG, and send button isolation',
    strpos($hooksCode, "min-width: 0 !important;\n    min-height: 0 !important;") !== false
    && strpos($hooksCode, "#sdv-client-chat-window svg {\n    box-sizing: content-box !important;\n    flex-shrink: 0 !important;\n}") !== false
    && strpos($hooksCode, "min-width: 38px !important;\n    min-height: 38px !important;\n    padding: 0 !important;\n    border-radius: 50% !important;") !== false);

// 5. embed.js URL resolution
$check('5. embed.js handles both root /embed.js and module path',
    strpos($embedCode, "/\\/(modules\\/addons\\/sahdev\\/)?embed\\.js.*$/i") !== false
    && strpos($modEmbedCode, "/\\/(modules\\/addons\\/sahdev\\/)?embed\\.js.*$/i") !== false);

// 6. Staff takeover state in sdvClearLimitState
$check('6. Staff takeover active bar & send button state in widget',
    strpos($hooksCode, "Staff Connected: <strong style=\"color:#15803d;\">") !== false
    && strpos($hooksCode, "sendBtn.style.cursor = 'pointer';\n            sendBtn.style.pointerEvents = 'auto';") !== false);

// 7. Inline event fallbacks on input and send
$check('7. Inline Enter & Send button event fallbacks',
    strpos($hooksCode, "onkeydown=\"if(event.key==='Enter'){event.preventDefault();window.sdvcSendMessage&&window.sdvcSendMessage();}\"") !== false
    && strpos($hooksCode, "onclick=\"window.sdvcSendMessage&&window.sdvcSendMessage();\"") !== false);

// 8. Mobile responsiveness: message action buttons appear on click/active rather than permanently fixed
$check('8. Mobile message actions visibility on click',
    strpos($hooksCode, ".sdv-cl-msg.sdv-msg-active .sdv-msg-actions") !== false);

if ($allPassed) {
    echo "\n>>> ALL WIDGET & EMBED TESTS PASSED SUCCESSFULLY! <<<\n";
} else {
    echo "\n>>> SOME TESTS FAILED! <<<\n";
    exit(1);
}
