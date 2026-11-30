<?php
/**
 * Phase 8: builds the settings registry Sahdev Cloud uses (docs/saas/contracts/settings-registry.json)
 * from the two places WHMCS defines tblsahdevcli_settings columns: the sahdevcloud_activate() migrations in
 * sahdev.php and SchemaManager::ensureSettingsColumns(). Re-run after adding a settings column:
 *
 *   php scripts/settings_registry.php
 */
if (PHP_SAPI !== 'cli') {
    exit;
}
$root = dirname(__DIR__);
$settings = [];

// 1. sahdev.php: every Blueprint call inside create/table('tblsahdevcli_settings', ...) blocks.
$src = file_get_contents("{$root}/sahdevcloud.php");
preg_match_all("/schema\(\)->(?:create|table)\(\s*'tblsahdevcli_settings'.*?\n\s*\}\s*\);/s", $src, $blocks);
foreach ($blocks[0] as $block) {
    preg_match_all("/\\\$table->(\w+)\('(\w+)'[^)]*\)((?:->\w+\([^;]*?\))*)\s*;/", $block, $cols, PREG_SET_ORDER);
    foreach ($cols as $c) {
        [, $method, $key, $chain] = $c;
        if (in_array($method, ['increments', 'id', 'timestamps', 'timestamp', 'dropColumn'], true)) {
            continue;
        }
        $default = preg_match("/->default\((.*?)\)(?:->|$)/", $chain, $d) ? trim($d[1]) : null;
        $settings[$key] = ['type' => $method, 'default' => $default];
    }
}

// 1b. sahdev.php column maps such as $autopilotColMap: 'key' => ['type', default].
preg_match_all("/'(\w+)'\s*=>\s*\['(boolean|integer|integer_nullable|string|text|decimal)',\s*([^\]]*?)\]/", $src, $maps, PREG_SET_ORDER);
foreach ($maps as [, $key, $type, $default]) {
    $settings[$key] = ['type' => $type === 'integer_nullable' ? 'integer' : $type, 'default' => trim($default) === 'null' ? null : trim($default)];
}

// 2. SchemaManager::ensureSettingsColumns(): the $columns array literal.
$sm = file_get_contents("{$root}/lib/SchemaManager.php");
$start = strpos($sm, 'public static function ensureSettingsColumns');
$block = substr($sm, $start, strpos($sm, 'foreach ($columns', $start) - $start);
preg_match_all("/'(\w+)'\s*=>\s*\['type'\s*=>\s*'(\w+)'([^\]]*)\]/", $block, $cols, PREG_SET_ORDER);
foreach ($cols as [, $key, $type, $rest]) {
    $default = preg_match("/'default'\s*=>\s*([^,\]]+)/", $rest, $d) ? trim($d[1]) : null;
    $settings[$key] = ['type' => $type, 'default' => $default];
}

// Normalise types and defaults; group, label and flag each key.
$typeMap = ['boolean' => 'boolean', 'tinyInteger' => 'integer', 'integer' => 'integer', 'bigInteger' => 'integer', 'unsignedInteger' => 'integer',
    'decimal' => 'number', 'float' => 'number', 'double' => 'number', 'string' => 'string', 'text' => 'text', 'longText' => 'text', 'longtext' => 'text', 'mediumText' => 'text', 'json' => 'text'];
$groups = [
    'Copilot' => '/^copilot_/', 'Live chat' => '/^(client_chat_|chat_|livechat_|visitor_|summon)/', 'Autopilot' => '/^autopilot_/',
    'Diagnostics' => '/^(diagnostic|tools_|toolsapi|tool_)/', 'Notifications' => '/^(firebase_|notify_|notification|alert_)/',
    'Cron and insights' => '/^(cron_|insight|sentiment|auto_sentiment|auto_tagging)/', 'Appearance' => '/^(ui_|theme|widget_)/',
    'Providers and routing' => '/(provider_id|provider_map|model_name|temperature|max_tokens|timeout)$/', 'Tone and replies' => '/(tone|signature|persona|reply|canned|rewrite)/',
    'Privacy and compliance' => '/(compliance|pii|scrub|retention|privacy)/', 'Timeline' => '/^case_timeline/', 'Metrics and incidents' => '/^(metrics_|incident)/',
];
// Never shared with Cloud: this install's own connection and machine paths.
$local = '/^(id|created_at|updated_at|processing_mode|cloud_\w+|custom_attachments_dir|\w+_cron_last_\w+)$/'; // + cron run state
// Write-only on Cloud: credentials kept in settings.
$secret = '/(secret|password|api_key|_token$|service_account_json|private_key)/';

$out = [];
ksort($settings);
foreach ($settings as $key => $s) {
    if (preg_match($local, $key)) {
        continue;
    }
    $type = $typeMap[$s['type']] ?? 'string';
    $default = $s['default'];
    if ($default !== null) {
        $default = trim($default, "'\"");
        $default = $type === 'boolean' ? (bool) (int) $default : ($type === 'integer' ? (int) $default : ($type === 'number' ? (float) $default : $default));
    }
    $group = 'General';
    foreach ($groups as $name => $re) {
        if (preg_match($re, $key)) {
            $group = $name;
            break;
        }
    }
    $out[$key] = ['type' => $type, 'default' => $default, 'group' => $group, 'label' => ucfirst(str_replace('_', ' ', $key)),
        'secret' => in_array($type, ['string', 'text'], true) && (bool) preg_match($secret, $key)];
}

$path = "{$root}/docs/saas/contracts/settings-registry.json";
file_put_contents($path, json_encode(['version' => 1, 'settings' => $out], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
$byGroup = array_count_values(array_column($out, 'group'));
ksort($byGroup);
echo count($out) . " settings -> {$path}\n" . json_encode($byGroup) . "\nsecret: " . implode(', ', array_keys(array_filter($out, function ($s) { return $s['secret']; }))) . "\n";
