<?php
/**
 * SaaS migration parity gate (Phase 0). Offline, no WHMCS bootstrap.
 *
 * Fails when the code base and docs/saas/parity-manifest.json disagree, so no action, page, hook,
 * method, table, column, prompt key, permission, tool, route, cron step, asset or JS function can
 * be added, removed or left without a migration disposition. Also guards the AJAX gate against
 * handlers that the allowlist makes unreachable (the 5.0.3 live-console bug).
 *
 * After an intentional code change: php scratch/saas_parity_inventory.php --sync, then review the
 * new "auto": true entries in docs/saas/parity-manifest.json.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

require_once __DIR__ . '/saas_parity_inventory.php';

$failures = [];
function expect($cond, string $msg): void
{
    global $failures;
    if (!$cond) $failures[] = $msg;
}

echo "=== SAHDEV SAAS PARITY GATE ===\n\n";

$inventory = sahdev_parity_inventory();
$manifest = sahdev_parity_load_manifest();
$items = $manifest['items'] ?? [];

echo "[1/9] Manifest present and well-formed...\n";
expect(is_file(sahdev_parity_manifest_path()), 'docs/saas/parity-manifest.json is missing; run: php scratch/saas_parity_inventory.php --sync');
expect(($manifest['version'] ?? null) === 1, 'Manifest version must be 1.');
expect(count($inventory) > 1500, 'Inventory looks truncated (' . count($inventory) . ' items); the extractor may be broken.');

echo "[2/9] Every code item has a disposition...\n";
$missing = array_diff(array_keys($inventory), array_keys($items));
foreach (array_slice($missing, 0, 25) as $id) expect(false, "Not in manifest: {$id}");
if (count($missing) > 25) expect(false, '... and ' . (count($missing) - 25) . ' more missing items.');

echo "[3/9] Code removed from the connector is recorded, and recorded removals are really gone...\n";
// The connector keeps the v5 inventory: an item may leave the code only with a 'removed' reason.
$stale = [];
foreach ($items as $id => $entry) {
    $inCode = isset($inventory[$id]);
    if (!$inCode && empty($entry['removed'])) $stale[] = $id;
    if ($inCode && !empty($entry['removed'])) expect(false, "Marked removed but still in code: {$id}");
}
foreach (array_slice($stale, 0, 25) as $id) expect(false, "No longer in code, and no 'removed' reason: {$id}");
if (count($stale) > 25) expect(false, '... and ' . (count($stale) - 25) . ' more.');

echo "[4/9] Dispositions are valid and complete...\n";
foreach ($items as $id => $entry) {
    $d = $entry['disposition'] ?? null;
    expect(isset(SP_DISPOSITIONS[$d]), "{$id}: unknown disposition '" . (string) $d . "'.");
    if ($d === 'cloud' || $d === 'split') expect(!empty($entry['target']), "{$id}: '{$d}' needs a Cloud target.");
    if ($d === 'fix' || $d === 'retired') expect(!empty($entry['note']), "{$id}: '{$d}' needs a note explaining why.");
}

echo "[5/9] AJAX gate reachability...\n";
foreach (sp_ajax_actions() as $name => $a) {
    expect(!($a['handled_post_gate'] && !$a['allowlisted'] && !$a['handled_pre_gate']),
        "ajax.php handles '{$name}' after the gate but it is not in \$allowedActions (unreachable, returns 400).");
    if ($a['allowlisted']) {
        expect($a['handled_post_gate'] || $a['handled_pre_gate'], "'{$name}' is allowlisted but has no handler.");
    }
    if (!$a['handled_post_gate'] && !$a['handled_pre_gate']) {
        $d = $items['ajax_action:' . $name]['disposition'] ?? null;
        expect($d === 'fix' || $d === 'retired', "'{$name}' is referenced but has no handler; mark it fix/retired or add a handler.");
    }
}

echo "[6/9] Mobile app calls resolve to known actions...\n";
foreach ($inventory as $id => $meta) {
    if (strpos($id, 'mobile_call:') !== 0) continue;
    $action = substr($id, strlen('mobile_call:'));
    expect(isset($inventory['ajax_action:' . $action]), "Mobile app calls '{$action}' ({$meta['file']}) but ajax.php does not know it.");
}

echo "[7/9] No local AI engine: no provider classes, no local model calls, no AI vendor endpoints...\n";
$root = dirname(__DIR__);
$spFiles = ['ajax.php', 'hooks.php', 'sahdevcloud.php', 'autoload.php'];
foreach (['lib', 'controllers', 'modules', 'cron'] as $dir) {
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $dir, FilesystemIterator::SKIP_DOTS)) as $file) {
        if (substr($file->getFilename(), -4) === '.php') $spFiles[] = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
    }
}
foreach ($spFiles as $rel) {
    foreach (file($root . '/' . $rel) as $i => $line) {
        // The provider form pre-fills OpenRouter's URL as a value for Cloud; it is never called from here.
        if ($rel === 'controllers/AdminController.php' && strpos($line, 'openrouter.ai/api/v1/chat/completions') !== false) continue;
        if (preg_match('/\b(Google|OpenRouter|Replicate|LMStudio)AIProvider\b|AIProviderInterface|->generateResponse\(|->generateText\(|generativelanguage\.googleapis|api\.replicate\.com|openrouter\.ai\/api/', $line)
            && !preg_match('/^\s*(\*|\/\/|#)/', $line)) {
            expect(false, "{$rel}:" . ($i + 1) . ' local AI engine code: ' . trim(substr($line, 0, 120)));
        }
    }
}

echo "[8/9] Work that moved to Cloud is not also kept here (or says why)...\n";
foreach ($items as $id => $entry) {
    if (($entry['disposition'] ?? '') === 'cloud' && isset($inventory[$id]) && empty($entry['kept'])) {
        expect(false, "Moved to Cloud but still in the connector, with no 'kept' reason: {$id}");
    }
}
$byDisposition = [];
$auto = 0;
foreach ($items as $entry) {
    $byDisposition[$entry['disposition'] ?? '?'] = ($byDisposition[$entry['disposition'] ?? '?'] ?? 0) + 1;
    if (!empty($entry['auto'])) $auto++;
}
ksort($byDisposition);
echo "[9/9] Every entry is reviewed (no rule-derived 'auto' left)...
";
expect($auto === 0, "{$auto} manifest entries are rule-derived and not reviewed. Review them, then drop 'auto'.");

if ($failures) {
    echo "\nFAILURES (" . count($failures) . "):\n";
    foreach ($failures as $f) echo "  - {$f}\n";
    exit(1);
}

$summary = [];
foreach ($byDisposition as $d => $n) $summary[] = "{$d}={$n}";
echo "\nPASS: SaaS parity gate (" . count($inventory) . ' items; ' . implode(', ', $summary) . ", all reviewed)\n";
