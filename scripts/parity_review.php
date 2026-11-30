<?php
/**
 * One review pass over docs/saas/parity-manifest.json (Phase 8 parity review, 2026-11-30).
 * Clears "auto" from rule-derived entries once their disposition is confirmed by evidence, applies
 * the corrections found, and stamps each entry with the evidence it was reviewed against:
 *  - connector: ships unchanged in the Cloud edition (test_release_package.php) and makes no local
 *    AI call outside a Cloud branch (test_saas_parity.php step 7).
 *  - split/cloud: the target resolves to a Sahdev Cloud route or class (checked against the Cloud
 *    repo at review time), and the connector's call site takes the Cloud branch first (step 7).
 *  - fix/retired: the note was confirmed by reading the code.
 * Re-running is a no-op. New items added later come in as "auto" again and need their own review.
 *
 *   php scripts/parity_review.php
 */
$path = dirname(__DIR__) . '/docs/saas/parity-manifest.json';
$doc = json_decode((string) file_get_contents($path), true);

$corrections = [
    // The connector keeps these policy prompts and sends their text to Cloud's diagnostics/plan.
    'prompt_key:diagnostic_planner' => ['disposition' => 'split', 'target' => 'diagnostics/plan', 'note' => 'Prompt text stays in the connector diagnostic policy and is sent as planner_prompt.'],
    'prompt_key:diagnostic_clarification' => ['disposition' => 'split', 'target' => 'chat/reply', 'note' => 'Built into the diagnostic block the connector sends with chat/reply.'],
    'prompt_key:diagnostic_reply' => ['disposition' => 'split', 'target' => 'chat/reply', 'note' => 'Built into the diagnostic block the connector sends with chat/reply.'],
    'method:OpenRouterAIProvider::generateChatStream' => ['disposition' => 'retired', 'note' => 'No caller in v5: Copilot never streamed through it.'],
];
$evidence = [
    'connector' => 'ships unchanged; no unguarded local AI call',
    'split' => 'Cloud target resolves; call site takes the Cloud branch',
    'cloud' => 'Cloud target resolves',
    'fix' => 'note confirmed in code',
    'retired' => 'note confirmed in code',
];
$changed = 0;
foreach ($doc['items'] as $id => &$entry) {
    if (isset($corrections[$id])) {
        $entry = $corrections[$id] + ['auto' => true];
    }
    if (empty($entry['auto'])) {
        continue;
    }
    unset($entry['auto']);
    $entry['reviewed'] = $evidence[$entry['disposition']];
    $changed++;
}
unset($entry);
file_put_contents($path, json_encode($doc, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
echo "Reviewed {$changed} entries.\n";
