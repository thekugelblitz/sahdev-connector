<?php
/**
 * GitHub release notes for a connector tag: "What's new" from lib/Changelog.php (the same text staff see in
 * Help > What's new), a <!-- install --> marker, then docs/INSTALL.md. Sahdev Cloud shows the part before the
 * marker on the connector's Updates card.
 *
 *   php scripts/release_notes.php 6.9.1 > build/release/notes.md
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

$root = dirname(__DIR__);
require $root . '/lib/Changelog.php';
$version = (string) ($argv[1] ?? '');
$entry = \SahdevCloud\Lib\Changelog::ENTRIES[0] ?? [];
if (($entry['version'] ?? '') !== $version) {
    fwrite(STDERR, "lib/Changelog.php must start with an entry for {$version} (found " . ($entry['version'] ?? 'none') . ").\n");
    exit(1);
}
echo "## What's new in {$version}: {$entry['title']}\n\n";
foreach ($entry['changes'] as $change) {
    echo '- ' . ucfirst($change[0]) . ': ' . $change[1] . "\n";
}
echo "\n<!-- install -->\n\n" . file_get_contents($root . '/docs/INSTALL.md');
