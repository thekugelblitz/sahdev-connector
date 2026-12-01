<?php
/**
 * Records the bridge cut (WHMCS as an interface to Sahdev Cloud) in the parity manifest: pages and
 * code that moved to Sahdev Cloud get "moved to Cloud: <url>", the trimmed pages say what stays, and
 * the new bridge code is reviewed. Idempotent; run after scripts/record_removed.php.
 *
 *   php scripts/record_bridge.php
 */
$root = dirname(__DIR__);
require $root . '/scratch/saas_parity_inventory.php';
$path = $root . '/docs/saas/parity-manifest.json';
$doc = json_decode((string) file_get_contents($path), true);
$inventory = sahdev_parity_inventory($root);
$cloud = 'https://sahdev.fivecron.com';

// Removed from WHMCS: id => Cloud portal path (and an optional note).
$moved = [
    'admin_page:providers' => ['/portal/tenant-providers', 'Own (BYOK) providers are managed in Cloud; the task models are picked on the AI Models page (BridgePage) and in /portal/models.'],
    'method:AdminController::providers' => ['/portal/tenant-providers'],
    'method:AdminController::providersPage' => ['/portal/tenant-providers'],
    'method:AdminController::renderProviderCard' => ['/portal/tenant-providers'],
    'js_function:controllers/AdminController.php:fetchLiveModels' => ['/portal/tenant-providers'],
    'js_function:controllers/AdminController.php:setPreset' => ['/portal/tenant-providers'],
    'js_function:controllers/AdminController.php:toggleProviderPreset' => ['/portal/tenant-providers'],
    'admin_page:prompt_manager' => ['/portal/sahdev/knowledge/prompt_manager', 'The diagnostic prompts, which are not in the Cloud catalog, are edited on the Diagnostic Tools page.'],
    'method:AdminController::prompt_manager' => ['/portal/sahdev/knowledge/prompt_manager'],
    'method:AdminController::prompt_managerPage' => ['/portal/sahdev/knowledge/prompt_manager'],
    'admin_page:intents' => ['/portal/sahdev/knowledge/intents'],
    'method:AdminController::intents' => ['/portal/sahdev/knowledge/intents'],
    'method:AdminController::intentsPage' => ['/portal/sahdev/knowledge/intents'],
    'admin_page:knowledgebase' => ['/portal/sahdev/operations/tools', 'Runbooks (knowledgebase/*.txt) are mirrored from Cloud on every page view and cron run.'],
    'method:AdminController::knowledgebase' => ['/portal/sahdev/operations/tools'],
    'method:AdminController::knowledgebasePage' => ['/portal/sahdev/operations/tools'],
    'admin_page:copilot_widget_settings' => ['/portal/sahdev/operations/copilot_widget_settings', 'copilot_widget_json comes back with the settings pull; CopilotWidget::css still renders it.'],
    'method:AdminController::copilot_widget_settings' => ['/portal/sahdev/operations/copilot_widget_settings'],
    'method:CopilotWidget::handleSettingsPost' => ['/portal/sahdev/operations/copilot_widget_settings'],
    'method:CopilotWidget::renderSettingsPage' => ['/portal/sahdev/operations/copilot_widget_settings'],
    'method:CopilotWidget::canManage' => ['/portal/sahdev/operations/copilot_widget_settings'],
    'method:AdminController::settingsPage' => ['/portal/sahdev/settings/settings', 'The AI Models page (BridgePage) keeps the model per task, the install-only settings and the test push.'],
    'asset:ui/settings.js' => ['/portal/sahdev/settings/settings'],
    'js_function:controllers/AdminController.php:sdvSetTempPreset' => ['/portal/sahdev/settings/settings'],
    'js_function:controllers/AdminController.php:sdvPreviewAlertSound' => ['/portal/sahdev/settings/settings'],
    'js_function:controllers/AdminController.php:sendTestFirebasePush' => ['/portal/sahdev/settings/settings', 'The test push button stays on the AI Models page (BridgePage, inline script).'],
    'js_function:controllers/AdminController.php:playNotificationSound' => ['/portal/sahdev/live_support/client_chat'],
    'js_function:controllers/AdminController.php:updatePreview' => ['/portal/sahdev/live_support/client_chat'],
    'js_function:controllers/AdminController.php:resetSinglePrompt' => ['/portal/sahdev/knowledge/prompt_manager'],
];
foreach (array_keys($doc['items']) as $id) {
    if (strpos($id, 'js_function:ui/settings.js:') === 0) $moved[$id] = ['/portal/sahdev/settings/settings']; // the settings page script
}
$gone = [
    'method:AdminController::cloudSynced' => 'Per-page wrapper no longer needed: sahdevcloud_output pulls the whole Cloud library (CloudSync::MIRROR) on every page view and cron run.',
];
// Pages that stay, trimmed to what WHMCS owns.
$split = [
    'admin_page:settings' => ['/portal/sahdev/settings/settings', 'AI Models (lib/Cloud/BridgePage): model and fallback per AI task from the Cloud library, pushed as routes on save and pulled on view; install-only settings (attachments dir, scrub flags, hosting context) and the test push. Every other setting moved to Cloud.'],
    'admin_page:client_chat' => ['/portal/sahdev/live_support/client_chat', 'Sessions & live history, website data sources and the embed code stay; the widget customizer, prompt library, quotas and data-source switches moved to Cloud.'],
    'admin_page:autopilot' => ['/portal/sahdev/ticket_ai/autopilot', 'Run log, manual test runner and the settings Cloud does not hold (tone, max urgency, draft mode) stay; mode, identity, limits, delay, departments and thresholds moved to Cloud.'],
    'admin_page:tools' => ['/portal/sahdev/operations/tools', 'The diagnostic policy, diagnostic prompts and log cleanup stay; the ToolsAPI connection, key, limits and filters moved to Cloud.'],
    'admin_page:cron_center' => ['/portal/sahdev/operations/cron_center', 'Run now, debug batch, HTTP cron test and last-run status stay; the insights cron settings are shown read-only and edited in Cloud.'],
    'admin_page:ticket_insights' => ['/portal/sahdev/operations/cron_center', 'Insight results stay; its leftover cron settings save handler moved to Cloud with the Cron Center settings.'],
];
$new = [
    'admin_page:moved_to_cloud' => 'Landing for old links to pages that moved to Sahdev Cloud (AdminController::CLOUD_PAGES): an "Open in Sahdev Cloud" card.',
    'method:AdminController::moved_to_cloud' => 'Renders the "Open in Sahdev Cloud" card for a moved page.',
    'column:tblsahdevcli_settings.cloud_byok' => 'Cloud library "byok" flag; own (BYOK) providers show in the model pickers only while it is not 0.',
    'method:ProviderPicker::pickable' => 'Model picker rows: the Cloud model library, plus own providers with the BYOK add-on.',
    'method:ProviderPicker::byokAllowed' => 'Whether own (BYOK) providers may be offered.',
    'method:ProviderPicker::label' => 'Picker label: model name and model ID, never the AI vendor.',
    'method:ProviderPicker::modelName' => 'Model name without the library prefix.',
    'file:lib/Cloud/BridgePage.php' => 'The AI Models page and the "Open in Sahdev Cloud" links.',
];
foreach (array_keys($inventory) as $id) {
    if (strpos($id, 'method:BridgePage::') === 0) $new[$id] = 'AI Models page (lib/Cloud/BridgePage).';
}

$n = 0;
foreach ($moved as $id => $m) {
    if (isset($inventory[$id]) || !isset($doc['items'][$id])) continue;
    $url = $cloud . $m[0];
    $doc['items'][$id] = ['disposition' => 'cloud', 'target' => $url, 'removed' => 'moved to Cloud: ' . $url] + (isset($m[1]) ? ['note' => $m[1]] : []);
    $n++;
}
foreach ($gone as $id => $why) {
    if (!isset($inventory[$id]) && isset($doc['items'][$id])) {
        $doc['items'][$id]['removed'] = $why;
        $n++;
    }
}
foreach ($split as $id => $s) {
    $doc['items'][$id] = ['disposition' => 'split', 'target' => $cloud . $s[0], 'note' => $s[1]];
    $n++;
}
foreach ($new as $id => $why) {
    if (isset($inventory[$id])) {
        $doc['items'][$id] = ['disposition' => 'connector', 'reviewed' => 'New in the bridge: ' . $why];
        $n++;
    }
}
ksort($doc['items']);
file_put_contents($path, json_encode($doc, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
echo "Recorded {$n} bridge entries.\n";
