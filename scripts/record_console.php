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

// The WHMCS console page: markup in lib/LiveConsolePage, behaviour in ui/live-console.*.
$page = [
    'file:lib/LiveConsolePage.php' => 'Markup of the WHMCS live console page.',
    'ajax_action:admin_live_console_link_email' => 'Staff link a guest chat to a client (replaces the public client_chat_link_email).',
    'js_function:hooks.php:sahdevCloudInsertReply' => 'Inserts a proposed reply into the WHMCS editor as plain text.',
    'method:BridgePage::script' => 'Script of the AI Models and Sahdev Cloud pages.',
    'file:lib/HelpPage.php' => 'Markup and copy of the WHMCS Help page.',
    'file:lib/Changelog.php' => 'Release notes shown under Help > What\'s new.',
];
foreach (array_keys($inventory) as $id) {
    if (strpos($id, 'method:LiveConsolePage::') === 0 || preg_match('~^(asset|js_function):ui/(live-console|connector-settings|ticket-list)\.~', $id)) $page[$id] = 'WHMCS live console and settings page code.';
    if (strpos($id, 'method:HelpPage::') === 0 || preg_match('~^(asset|js_function):ui/help\.~', $id)) $page[$id] = 'WHMCS Help page code.';
}
foreach ($page as $id => $why) {
    if (isset($inventory[$id])) $doc['items'][$id] = ['disposition' => 'connector', 'reviewed' => $why];
}
// Console code that left AdminController.php, including functions shared by name with other pages (#n ids).
foreach ($doc['items'] as $id => $entry) {
    if (isset($inventory[$id]) || !empty($entry['removed'])) continue;
    if (preg_match('~^js_function:controllers/AdminController\.php:(switchHelpTab|toggleFaq|expandAllFaqs)~', $id)) { $doc['items'][$id]['removed'] = 'The Help page script is ui/help.js.'; continue; }
    if (strpos($id, 'js_function:controllers/AdminController.php:') === 0) $doc['items'][$id]['removed'] = 'The live console script was rewritten in ui/live-console.js.';
    if (strpos($id, 'js_function:hooks.php:') === 0) $doc['items'][$id]['removed'] = 'Browser LM Studio code had no callers; the ticket list script was rewritten in ui/ticket-list.js.';
    if ($id === 'function:sahdevcloud_render_ticket_list_insights') $doc['items'][$id]['removed'] = 'The ticket list assets are ui/ticket-list.css and ui/ticket-list.js.';
    if ($id === 'ajax_action:client_chat_link_email') $doc['items'][$id]['removed'] = 'Any visitor could attach a chat to any client email; staff use admin_live_console_link_email.';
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
