<?php
/**
 * Records why each v5 item that is no longer in the connector left (the parity gate's 'removed'
 * reason), and why the few Cloud items that stay are kept ('kept'). Re-run after removing code.
 *
 *   php scripts/record_removed.php
 */
$root = dirname(__DIR__);
require $root . '/scratch/saas_parity_inventory.php';
$path = $root . '/docs/saas/parity-manifest.json';
$doc = json_decode((string) file_get_contents($path), true);
$inventory = sahdev_parity_inventory($root);

$kept = [
    'asset:toolsapi-2hs-in-openapi.json' => 'The connector validates diagnostic tool arguments against the ToolsAPI spec before Cloud runs them.',
    'file:lib/CaseTimelineInterpreter.php' => 'Only plainText() is left: it turns a WHMCS message into text before it is redacted and sent to Cloud.',
    'method:CaseTimelineInterpreter::plainText' => 'Text preparation before redaction; the interpretation itself runs on Cloud.',
];
$reason = function (string $id, array $e): string {
    if (preg_match('/(Google|OpenRouter|Replicate|LMStudio)AIProvider|AIProviderInterface/', $id)) return 'Local AI provider engine: AI calls run on Sahdev Cloud.';
    if (strpos($id, 'ToolsExecutionService::') !== false) return 'Dead in v5: only reachable from generateSuggestions(), which nothing called.';
    if (strpos($id, 'CaseTimelineInterpreter::') !== false) return 'Timeline interpretation runs on Sahdev Cloud (timeline/interpret).';
    if (($e['disposition'] ?? '') === 'retired') return 'Retired in v5 (no callers).';
    return 'Local AI processing (prompt assembly, provider routing or parsing) runs on Sahdev Cloud.';
};
$removed = $keptCount = 0;
foreach ($doc['items'] as $id => &$entry) {
    if (!isset($inventory[$id])) {
        if (empty($entry['removed'])) {
            $entry['removed'] = $reason($id, $entry);
            $removed++;
        }
    } else {
        unset($entry['removed']);
    }
    if (isset($kept[$id]) && isset($inventory[$id])) {
        $entry['kept'] = $kept[$id];
        $keptCount++;
    }
}
unset($entry);
file_put_contents($path, json_encode($doc, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
echo "Recorded {$removed} removal(s) and {$keptCount} kept item(s).\n";
