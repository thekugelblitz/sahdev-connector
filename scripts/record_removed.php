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
    'prompt_key:tools_reply_context_wrapper' => 'The wrapper text comes from the Sahdev Cloud prompt catalog; the connector only inserts the tool evidence into it.',
];
// Code that is new in the connector (not in v5).
$added = [
    'file:lib/ProviderPicker.php' => 'Screen helpers for the provider pickers and the AI Providers task map; routing runs on Cloud.',
    'method:ProviderPicker::canonicalTaskKeys' => 'Task rows of the AI Providers page.',
    'method:ProviderPicker::taskKeyLabels' => 'Task labels of the AI Providers page.',
    'method:ProviderPicker::parseTaskProviderMap' => 'Reads the saved task map for the form.',
    'method:ProviderPicker::isValidActiveProviderId' => 'Validates a picked provider id.',
    'method:ProviderPicker::listActiveProvidersForRouting' => 'Provider picker options (kept in step with Cloud by CloudSync).',
    'method:AdminController::promptCatalog' => 'Prompts & Personas reads the catalog Sahdev Cloud sends; no prompt text is defined here.',
];
$reason = function (string $id, array $e): string {
    // Recorded by scripts/record_bridge.php: keep it.
    if (strpos((string) ($e['removed'] ?? ''), 'moved to Cloud: ') === 0 || isset($e['removed']) && strpos($id, 'method:AdminController::cloudSynced') === 0) return $e['removed'];
    if (strpos($id, 'prompt_key:') === 0 || strpos($id, 'client_chat_prompt:') === 0 || $id === 'method:AdminController::getDefaultPromptDefinitions') return 'Prompt texts come from the Sahdev Cloud prompt catalog (library pull).';
    if (strpos($id, 'WebsiteDataSourcesService') !== false) return 'Website sources moved to Sahdev Cloud (portal Runbook & Updates > Website sources).';
    if ($id === 'method:RagKnowledgeService::searchRunbookFiles') return 'Sahdev Cloud adds the runbook and the live updates to every prompt; a local copy in the ticket context would repeat them.';
    if (strpos($id, 'task_route:') === 0 || strpos($id, 'TaskProviderResolver') !== false) return 'Routing is decided by Sahdev Cloud task routes; the picker helpers are in ProviderPicker.';
    if (preg_match('/(Google|OpenRouter|Replicate|LMStudio)AIProvider|AIProviderInterface/', $id)) return 'Local AI provider engine: AI calls run on Sahdev Cloud.';
    if (strpos($id, 'ToolsExecutionService::') !== false) return 'Dead in v5: only reachable from generateSuggestions(), which nothing called.';
    if (strpos($id, 'CaseTimelineInterpreter::') !== false) return 'Timeline interpretation runs on Sahdev Cloud (timeline/interpret).';
    if (($e['disposition'] ?? '') === 'retired') return 'Retired in v5 (no callers).';
    return 'Local AI processing (prompt assembly, provider routing or parsing) runs on Sahdev Cloud.';
};
// Names renamed so the connector loads in the same request as the sahdev module: the entry moves to the new id.
$renamedId = function (string $id): ?string {
    if (strpos($id, 'function:sahdev_') === 0) return 'function:sahdevcloud_' . substr($id, strlen('function:sahdev_'));
    if (preg_match('/^(js_function:.+:)(_?)(sdv|sahdev|Sahdev)([A-Z].*)$/', $id, $m)) {
        return $m[1] . $m[2] . ['sdv' => 'sdvc', 'sahdev' => 'sahdevCloud', 'Sahdev' => 'SahdevCloud'][$m[3]] . $m[4];
    }
    return null;
};
$renamed = 0;
foreach (array_keys($doc['items']) as $id) {
    $to = isset($inventory[$id]) ? null : $renamedId($id);
    if ($to !== null && isset($inventory[$to]) && !isset($doc['items'][$to])) {
        $doc['items'][$to] = $doc['items'][$id] + ['renamed_from' => $id];
        unset($doc['items'][$id], $doc['items'][$to]['removed']);
        $renamed++;
    }
}
echo "Moved {$renamed} renamed item(s).\n";
$removed = $keptCount = 0;
foreach ($doc['items'] as $id => &$entry) {
    if (!isset($inventory[$id])) {
        $why = $reason($id, $entry);
        if (($entry['removed'] ?? '') !== $why) {
            $entry['removed'] = $why;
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
foreach ($added as $id => $why) {
    if (isset($inventory[$id]) && !isset($doc['items'][$id])) {
        $doc['items'][$id] = ['disposition' => 'connector', 'reviewed' => 'New in the connector: ' . $why];
    }
}
ksort($doc['items']);
file_put_contents($path, json_encode($doc, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
echo "Recorded {$removed} removal(s) and {$keptCount} kept item(s).\n";
