<?php
/**
 * SaaS migration golden baseline for the AI provider layer (Phase 0).
 *
 * The provider classes (prompt assembly, HTTP request shape, response parsing, token accounting)
 * move to Sahdev Cloud. This fixture pins their exact v5 behaviour so the ported engine can be
 * replayed against it. Offline: curl is stubbed in the Sahdev\Lib namespace, no network or keys.
 *
 *   php scratch/test_saas_golden_providers.php            Compare against docs/saas/golden/provider-contracts.json
 *   php scratch/test_saas_golden_providers.php --record   Re-record the baseline (only for an intended v5 change)
 */
namespace Sahdev\Lib {
    class GoldenHttp { public static $requests = []; public static $bodies = []; }
    function curl_init($url = null) { return (object) ['url' => $url, 'options' => []]; }
    function curl_setopt($h, $key, $value) { $h->options[$key] = $value; return true; }
    function curl_setopt_array($h, $options) { foreach ($options as $k => $v) $h->options[$k] = $v; return true; }
    function curl_exec($h) {
        GoldenHttp::$requests[] = $h;
        return GoldenHttp::$bodies ? array_shift(GoldenHttp::$bodies) : '';
    }
    function curl_error($h) { return ''; }
    function curl_errno($h) { return 0; }
    function curl_getinfo($h, $key = null) { return $key === null ? ['http_code' => 200] : 200; }
    function curl_close($h) {}
    function sleep($seconds) { return 0; }
}

namespace {
    if (PHP_SAPI !== 'cli') {
        http_response_code(403);
        exit;
    }
    require __DIR__ . '/../lib/AIProviderInterface.php';
    foreach (['Google', 'Replicate', 'OpenRouter', 'LMStudio'] as $name) require __DIR__ . '/../lib/' . $name . 'AIProvider.php';

    use Sahdev\Lib\GoldenHttp;

    $goldenPath = dirname(__DIR__) . '/docs/saas/golden/provider-contracts.json';
    $record = in_array('--record', $argv, true);

    $structured = [
        'ROOT_CAUSE' => 'DNS A record still points to the old server.',
        'RESPONSIBILITY' => 'Host',
        'RISK_LEVEL' => 'Medium',
        'INTERNAL_ACTION_PLAN' => "1. Update the A record.\n2. Flush the resolver cache.",
        'CLIENT_REPLY' => 'We have updated your DNS record; changes propagate within an hour.',
        'SCORE' => 82, 'CLARITY' => 8, 'TONE_SCORE' => 9, 'COMPLETENESS' => 7, 'REPLY_NOTES' => 'Good.',
        'SENTIMENT_SCORE' => -2, 'SENTIMENT_LABEL' => 'Frustrated', 'TAGS' => ['dns'],
    ];
    $structuredJson = json_encode($structured);

    $context = [
        'ticket_id' => 12, 'userid' => 1, 'subject' => 'Website down after migration',
        'priority' => 'High', 'department' => 'Technical Support', 'client_name' => 'Fixture Client',
        'client_email' => 'client@example.test',
        'services_summary' => "Shared Hosting - example.test (Active)\n=== ACTIVE INCIDENT ===\nNone",
        'messages' => [
            ['admin' => false, 'date' => '2026-11-01 09:00:00', 'message' => 'My site example.test shows a blank page since yesterday.'],
            ['admin' => true, 'date' => '2026-11-01 09:30:00', 'message' => 'We are checking the migration status.'],
            ['admin' => false, 'date' => '2026-11-01 10:00:00', 'message' => 'Still down, please hurry.'],
        ],
        'attachments_text' => 'error_log: PHP Fatal error on line 3',
        'attachments_images' => [['url' => 'data:image/png;base64,iVBORw0KGgo=', 'source' => 'screenshot.png']],
        'admin_signature' => "Regards,\nSupport", 'admin_notes' => 'VIP client',
        'tools_output' => 'dns_lookup example.test A 203.0.113.10',
    ];
    $settings = [
        'model_name' => 'fixture-model', 'temperature' => 0.4, 'max_tokens' => 900, 'timeout' => 30,
        'system_prompt' => 'You are Sahdev. Output only JSON.',
        'user_prompt_template' => "{{CUSTOM_INSTRUCTION_BLOCK}}Tone={{TONE}} Client={{CLIENT_NAME}} Dept={{DEPARTMENT}}\nSubject={{SUBJECT}}\n{{SERVICES_BLOCK}}\n{{MESSAGES}}\n{{ATTACHMENTS_BLOCK}}\n{{TOOLS_OUTPUT}}",
    ];
    $rawContext = ['__autopilot_raw_reply__' => true, 'subject' => 'Autopilot', 'messages' => [['admin' => false, 'date' => '', 'message' => 'Is my invoice paid?']]];
    $chatMessages = [
        ['role' => 'system', 'content' => 'You are the Sahdev Copilot.'],
        ['role' => 'user', 'content' => 'Show open tickets for client 1'],
    ];
    $chatTools = [[
        'type' => 'function',
        'function' => ['name' => 'open_tickets', 'description' => 'List open tickets', 'parameters' => ['type' => 'object', 'properties' => ['client_id' => ['type' => 'integer']]]],
    ]];

    $openAiBody = function ($content, array $extra = []) {
        return json_encode(['choices' => [['message' => array_merge(['role' => 'assistant', 'content' => $content], $extra)]], 'usage' => ['prompt_tokens' => 120, 'completion_tokens' => 40, 'total_tokens' => 160], 'model' => 'fixture-model']);
    };
    $googleBody = function ($text) {
        return json_encode(['candidates' => [['content' => ['parts' => [['text' => $text]]]]], 'usageMetadata' => ['promptTokenCount' => 120, 'candidatesTokenCount' => 40, 'totalTokenCount' => 160]]);
    };
    $replicateBody = function ($text) {
        return json_encode(['status' => 'succeeded', 'output' => [$text], 'metrics' => ['input_token_count' => 120, 'output_token_count' => 40]]);
    };
    $toolCall = ['tool_calls' => [['id' => 'call_1', 'type' => 'function', 'function' => ['name' => 'open_tickets', 'arguments' => '{"client_id":1}']]]];

    $factories = [
        'google' => function () { return new \Sahdev\Lib\GoogleAIProvider('fixture-key'); },
        'openrouter' => function () { return new \Sahdev\Lib\OpenRouterAIProvider('fixture-key'); },
        'lmstudio' => function () { return new \Sahdev\Lib\LMStudioAIProvider('http://127.0.0.1:1234/v1/chat/completions', 'fixture-key'); },
        'replicate' => function () { return new \Sahdev\Lib\ReplicateAIProvider('https://api.replicate.com/v1/models/fixture/model/predictions', 'fixture-key'); },
    ];
    $bodyFor = [
        'google' => $googleBody, 'replicate' => $replicateBody,
        'openrouter' => function ($t) use ($openAiBody) { return $openAiBody($t); },
        'lmstudio' => function ($t) use ($openAiBody) { return $openAiBody($t); },
    ];

    $scenarios = [];
    foreach ($factories as $type => $make) {
        $scenarios[$type . '.ticket_reply'] = [$make, 'generateResponse', [$context, $settings, 'Professional', 'Mention the DNS change'], [$bodyFor[$type]($structuredJson)]];
        $scenarios[$type . '.raw_reply'] = [$make, 'generateResponse', [$rawContext, $settings, 'Friendly', ''], [$bodyFor[$type]('Your invoice #42 is paid.')]];
        $scenarios[$type . '.malformed'] = [$make, 'generateResponse', [$context, $settings, 'Professional', ''], array_fill(0, 4, $bodyFor[$type]('not json at all'))];
    }
    foreach (['openrouter', 'lmstudio'] as $type) {
        $scenarios[$type . '.chat_text'] = [$factories[$type], 'generateChat', [$chatMessages, [], $settings], [$openAiBody('There are 2 open tickets.')]];
        $scenarios[$type . '.chat_tool_call'] = [$factories[$type], 'generateChat', [$chatMessages, $chatTools, $settings], [$openAiBody(null, $toolCall)]];
    }

    // Normalise one captured curl handle into a stable, comparable request record.
    $describe = function ($h) {
        $o = $h->options;
        $headers = [];
        foreach ((array) ($o[CURLOPT_HTTPHEADER] ?? []) as $line) {
            if (stripos($line, 'Prefer:') === 0) continue; // time-dependent wait budget
            $headers[] = $line;
        }
        $body = $o[CURLOPT_POSTFIELDS] ?? null;
        $decoded = is_string($body) ? json_decode($body, true) : null;
        return [
            'url' => $o[CURLOPT_URL] ?? $h->url,
            'method' => $o[CURLOPT_CUSTOMREQUEST] ?? (!empty($o[CURLOPT_POST]) || $body !== null ? 'POST' : 'GET'),
            'headers' => $headers,
            'body' => $decoded !== null ? $decoded : $body,
        ];
    };

    $results = [];
    foreach ($scenarios as $name => [$make, $method, $args, $bodies]) {
        GoldenHttp::$requests = [];
        GoldenHttp::$bodies = $bodies;
        $provider = $make();
        $entry = [];
        try {
            $entry['result'] = $provider->$method(...$args);
        } catch (\Throwable $e) {
            $entry['error'] = get_class($e) . ': ' . $e->getMessage();
        }
        $entry['requests'] = array_map($describe, GoldenHttp::$requests);
        $entry['token_usage'] = $provider->getLastTokenUsage();
        $entry['token_details'] = $provider->getLastTokenDetails();
        $entry['provider_type'] = $provider->getProviderType();
        $results[$name] = $entry;
    }
    ksort($results);
    $payload = ['note' => 'v5 provider-layer golden baseline. Re-record only for an intended behaviour change.', 'scenarios' => $results];

    if ($record) {
        if (!is_dir(dirname($goldenPath))) mkdir(dirname($goldenPath), 0775, true);
        file_put_contents($goldenPath, json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
        echo 'Recorded ' . count($results) . " provider scenarios to docs/saas/golden/provider-contracts.json\n";
        exit(0);
    }

    if (!is_file($goldenPath)) {
        fwrite(STDERR, "Missing golden file; run with --record first.\n");
        exit(1);
    }
    $golden = json_decode((string) file_get_contents($goldenPath), true);
    // Round-trip through JSON so the comparison matches how the baseline was stored.
    $actual = json_decode(json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), true);

    $diff = function ($a, $b, $path) use (&$diff) {
        if (is_array($a) && is_array($b)) {
            foreach (array_unique(array_merge(array_keys($a), array_keys($b))) as $k) {
                if (!array_key_exists($k, $a)) return "{$path}.{$k}: missing in baseline";
                if (!array_key_exists($k, $b)) return "{$path}.{$k}: missing in current output";
                $d = $diff($a[$k], $b[$k], "{$path}.{$k}");
                if ($d !== null) return $d;
            }
            return null;
        }
        return $a === $b ? null : "{$path}: baseline " . json_encode($a) . ' != current ' . json_encode($b);
    };

    $failures = [];
    foreach ($golden['scenarios'] as $name => $expected) {
        if (!isset($actual['scenarios'][$name])) { $failures[] = "{$name}: scenario missing"; continue; }
        $d = $diff($expected, $actual['scenarios'][$name], $name);
        if ($d !== null) $failures[] = $d;
    }
    foreach (array_diff(array_keys($actual['scenarios']), array_keys($golden['scenarios'])) as $name) $failures[] = "{$name}: new scenario not in baseline";

    if ($failures) {
        echo "FAIL: provider golden baseline drifted:\n";
        foreach ($failures as $f) echo "  - {$f}\n";
        exit(1);
    }
    echo 'PASS: SaaS provider golden baseline (' . count($results) . " scenarios match)\n";
}
