<?php
/**
 * Help page and release notes: the changelog covers the current version, stays in plain words,
 * and the page renders every section. `php scratch/test_help_page.php html` prints the page
 * for scratch/test_help_page_ui.cjs.
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
define('WHMCS', true);
require dirname(__DIR__) . '/autoload.php';

use SahdevCloud\Lib\Changelog;
use SahdevCloud\Lib\HelpPage;
use SahdevCloud\Lib\Cloud\CloudMigrator;

if (($argv[1] ?? '') === 'html') {
    $_GET['tab'] = $argv[2] ?? 'start';
    echo HelpPage::render('addonmodules.php?module=sahdevcloud');
    exit;
}

$fail = 0;
function expect(bool $ok, string $what) { global $fail; if (!$ok) { $fail++; echo "FAIL: $what\n"; } }

// Maintained: the newest entry is the version being shipped.
preg_match("/'version' => '([0-9.]+)'/", file_get_contents(dirname(__DIR__) . '/sahdevcloud.php'), $m);
expect(Changelog::ENTRIES[0]['version'] === CloudMigrator::VERSION, 'newest changelog entry is ' . CloudMigrator::VERSION . ' (add one to lib/Changelog.php)');
expect(($m[1] ?? '') === CloudMigrator::VERSION, 'sahdevcloud.php and CloudMigrator agree on the version');

$prev = null;
$seen = [];
foreach (Changelog::ENTRIES as $e) {
    $v = $e['version'];
    expect(!isset($seen[$v]), "$v listed once");
    $seen[$v] = true;
    expect($prev === null || version_compare($v, $prev, '<'), "$v is below $prev (newest first)");
    expect((bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', $e['date']) && strtotime($e['date']) !== false, "$v has a date");
    expect(trim($e['title']) !== '' && !empty($e['changes']), "$v has a title and changes");
    foreach ($e['changes'] as [$kind, $text]) {
        expect(in_array($kind, ['new', 'improved', 'fixed'], true), "$v kind $kind");
        expect(trim($text) !== '', "$v change text");
    }
    $prev = $v;
}

// Plain words, nothing internal: what staff read must not name code, tables, vendors or plumbing.
$_GET['tab'] = 'start';
$html = HelpPage::render('addonmodules.php?module=sahdevcloud');
$text = html_entity_decode(strip_tags(preg_replace('#<(style|script)\b.*?</\1>#s', '', $html)));
$text .= ' ' . json_encode(Changelog::ENTRIES) . ' ' . json_encode(Changelog::EARLIER);
foreach (['/\btbl[a-z_]+/i', '/\.(php|js|css|json)\b/', '/\w\(\)/', '/https?:/', '/\b(ajax|sql|regex|capsule|orm|cron|fcm|oauth|webhook|endpoint|payload|api key|toolsapi|openrouter|gemini|github|ssrf|csrf)\b/i'] as $bad) {
    expect(!preg_match($bad, $text, $hit), 'help text names no internals: ' . ($hit[0] ?? ''));
}

foreach (array_keys(HelpPage::TABS) as $key) {
    expect(strpos($html, 'id="sdv-help-' . $key . '"') !== false, "section $key renders");
}
expect(preg_match_all('/role="tab"[^>]*aria-selected="true"/', $html) === 1 && strpos($html, 'id="sdv-help-start" role="tabpanel" aria-labelledby="sdv-help-tab-start">') !== false, 'start is the only open tab');
expect(strpos($html, 'Version ' . CloudMigrator::VERSION) !== false && strpos($html, 'sdv-brand-logo') !== false, 'version and logo shown');
expect(strpos($html, 'href="addonmodules.php?module=sahdevcloud&amp;action=live_console"') !== false, 'links are escaped module links');
$_GET['tab'] = 'kb';
expect(strpos(HelpPage::render('x'), 'id="sdv-help-guides" role="tabpanel" aria-labelledby="sdv-help-tab-guides">') !== false, 'old ?tab=kb opens Guides');
$_GET['tab'] = '"><script>';
expect(strpos(HelpPage::render('x'), '<script>"') === false && strpos(HelpPage::render('x'), 'data-tab="start"') !== false, 'unknown tab falls back to start');

if ($fail) { echo "$fail failed\n"; exit(1); }
echo 'PASS: help page (' . count(Changelog::ENTRIES) . " releases, plain text, all sections)\n";
