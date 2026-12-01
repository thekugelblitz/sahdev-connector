<?php
/**
 * Records the Sahdev Cloud live chat console bridge (console.php + lib/Cloud/ConsoleGateway) in the
 * parity manifest: chats stay in WHMCS and Cloud reads and writes them through signed calls.
 * Idempotent; never use saas_parity_inventory.php --sync (it drops the "removed" records).
 *
 *   php scripts/record_console.php
 */
$root = dirname(__DIR__);
require $root . '/scratch/saas_parity_inventory.php';
$path = $root . '/docs/saas/parity-manifest.json';
$doc = json_decode((string) file_get_contents($path), true);
$inventory = sahdev_parity_inventory($root);
$cloud = 'https://sahdev.fivecron.com/portal/live-chat';

$new = [
    'table:tblsahdevcli_cloud_nonces' => 'Single-use nonces of signed Cloud -> connector console requests (replay protection).',
    'column:tblsahdevcli_cloud_nonces.id' => 'Nonce row id.',
    'column:tblsahdevcli_cloud_nonces.nonce' => 'The request nonce (unique).',
    'column:tblsahdevcli_cloud_nonces.created_at' => 'Unix time it was used; rows past twice the clock window are pruned.',
    'method:SchemaManager::ensureCloudNoncesTable' => 'Creates tblsahdevcli_cloud_nonces.',
    'method:ChatService::consolePoll' => 'Live console queue + thread poll, shared by ajax.php admin_live_console_poll and the Cloud console (adds edit/delete refresh, typing age, assigned admin name).',
    'method:ChatService::suggestContext' => 'The chat/suggest body for a console draft; the Cloud console runs it on the Cloud engine.',
    'file:console.php' => 'Signed Sahdev Cloud live chat console endpoint (ConsoleGateway).',
    'file:lib/Cloud/ConsoleGateway.php' => 'Verifies Cloud-signed console requests and runs the WHMCS console actions.',
];
foreach (array_keys($inventory) as $id) {
    if (strpos($id, 'method:ConsoleGateway::') === 0) $new[$id] = 'Cloud live chat console gateway (lib/Cloud/ConsoleGateway).';
}

$n = 0;
foreach ($new as $id => $why) {
    if (isset($inventory[$id])) {
        $doc['items'][$id] = ['disposition' => 'connector', 'target' => $cloud, 'reviewed' => 'Cloud live chat console: ' . $why];
        $n++;
    }
}
ksort($doc['items']);
file_put_contents($path, json_encode($doc, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
echo "Recorded {$n} console entries.\n";
