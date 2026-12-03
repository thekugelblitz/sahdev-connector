<?php
// Run: php scratch/test_settings_theme.php
ob_start();
require __DIR__ . '/render_settings_fixture.php';
$html = ob_get_clean();
use WHMCS\Database\Capsule;
use SahdevCloud\Lib\AdminPreferences;
function expect($condition, $message) { if (!$condition) throw new RuntimeException($message); }
expect(strpos($html, 'AI models') !== false && strpos($html, 'Fatal error') === false, 'The settings page renders');
expect(strpos($html, 'data-sahdev-token="fixture-csrf"') !== false, 'Theme requests have CSRF token');
expect(AdminPreferences::normalizeArray([])['theme_mode'] === null, 'New admins inherit');
expect(AdminPreferences::normalizeArray(['theme_mode' => 'invalid'])['theme_mode'] === null, 'Invalid preferences inherit');
Capsule::$settings = (object) ['ui_theme_mode' => 'white'];
expect(AdminPreferences::getThemeMode(1) === 'white', 'Global white is inherited');
Capsule::$preferences = ['theme_mode' => 'dark'];
expect(AdminPreferences::getThemeMode(1) === 'dark', 'Explicit admin choice wins');
Capsule::$preferences = ['theme_mode' => null];
expect(AdminPreferences::getThemeMode(1) === 'white', 'Reset preference inherits');
Capsule::$settings = null;
Capsule::$preferences = null;
// The settings form itself moved to Sahdev Cloud; what is left here must still refuse a POST without a token.
$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST = ['save_install' => '1'];
$refused = false;
try { $controller->settings(); }
catch (RuntimeException $e) { $refused = $e->getMessage() === 'Invalid fixture CSRF'; }
expect($refused, 'A settings POST without a CSRF token is refused');
expect(Capsule::$settings === null, 'The refused POST saved nothing');
echo "PASS: settings page renders, theme inheritance, settings POST needs a CSRF token.\n";
