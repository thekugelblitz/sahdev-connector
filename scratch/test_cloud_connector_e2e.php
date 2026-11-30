<?php
/**
 * Cross-repo end-to-end check of the v6 connector against a REAL local Sahdev Cloud (sahdev-cloud),
 * using real curl, real HMAC verification, a real Ed25519 license token, and a relay through a
 * local fake LM Studio. Opt-in: skipped unless SAHDEV_CLOUD_E2E_URL is set. Never point it at
 * production; it activates and deactivates a throwaway instance.
 *
 *   SAHDEV_CLOUD_E2E_URL=http://127.0.0.1:8010 SAHDEV_CLOUD_E2E_KEY=sk_… SAHDEV_CLOUD_E2E_SECRET=… \
 *   SAHDEV_CLOUD_PUBLIC_KEY=… SAHDEV_CLOUD_E2E_DOMAIN=billing.e2e.test \
 *   SAHDEV_CLOUD_E2E_RELAY_HOST=127.0.0.1:8099 SAHDEV_CLOUD_E2E_LM_LOG=/path/to/last_request.json \
 *   php -d extension=sodium scratch/test_cloud_connector_e2e.php
 *
 * Cloud side: a license for the domain, a relay LM Studio provider at the relay host routed as the
 * tenant 'default' task, and some credits. For the ToolsAPI proxy check (4f), the Cloud .env sets
 * SAHDEV_TOOLSAPI_URL to the fake LM Studio host (it also answers /dns/…) and
 * SAHDEV_TOOLSAPI_KEY=e2e-vendor-tools-key. For the Phase 5 relays (4g), SAHDEV_FCM_URL, SAHDEV_FCM_OAUTH_URL
 * (…/token) and SAHDEV_OPENROUTER_MODELS_URL (…/models) point at the fake host too, SAHDEV_FCM_CREDENTIALS
 * is a throwaway service-account JSON for project e2e-fcm, and SAHDEV_ANDROID_APK is a dummy file.
 */
namespace WHMCS\Database {
    class Capsule
    {
        public static $tables = ['tblsahdevcli_settings' => [['id' => 1]], 'tblsahdevcli_providers' => []];
        public static function table($name) { return new FakeQuery($name); }
        public static function schema() { return new class { public function hasTable($t) { return true; } public function hasColumn($t, $c) { return true; } }; }
    }
    class FakeQuery
    {
        private $t; private $w = []; private $in = []; private $gt = []; private $lim = null;
        public function __construct($t) { $this->t = $t; }
        public function where($c, $op, $v = null) { if (func_num_args() === 3 && $op === '>') { $this->gt[$c] = $v; } else { $this->w[$c] = func_num_args() === 3 ? $v : $op; } return $this; }
        public function orderBy($c) { return $this; }
        public function limit($n) { $this->lim = $n; return $this; }
        public function count() { return count($this->rows()); }
        public function whereIn($c, array $v) { $this->in[$c] = $v; return $this; }
        public function value($c) { $r = $this->rows(); return $r ? ($r[0][$c] ?? null) : null; }
        private function match($r) { foreach ($this->w as $c => $v) { if (($r[$c] ?? null) != $v) return false; } foreach ($this->in as $c => $v) { if (!in_array($r[$c] ?? null, $v)) return false; } return true; }
        private function rows() { $rows = array_values(array_filter(Capsule::$tables[$this->t] ?? [], function ($r) { if (!$this->match($r)) return false; foreach ($this->gt as $c => $v) { if (!(($r[$c] ?? 0) > $v)) return false; } return true; })); return $this->lim ? array_slice($rows, 0, $this->lim) : $rows; }
        public function pluck($c) { return array_column($this->rows(), $c); }
        public function first() { $r = $this->rows(); return $r ? (object) $r[0] : null; }
        public function get() { return array_map(function ($r) { return (object) $r; }, $this->rows()); }
        public function exists() { return (bool) $this->rows(); }
        public function insert(array $v) { $v['id'] = $v['id'] ?? max(array_merge([0], array_column(Capsule::$tables[$this->t] ?? [], 'id'))) + 1; Capsule::$tables[$this->t][] = $v; return true; }
        public function update(array $v) { $n = 0; foreach (Capsule::$tables[$this->t] as $i => $r) { if ($this->match($r)) { Capsule::$tables[$this->t][$i] = array_merge($r, $v); $n++; } } return $n; }
        public function delete() { foreach (Capsule::$tables[$this->t] as $i => $r) { if ($this->match($r)) unset(Capsule::$tables[$this->t][$i]); } Capsule::$tables[$this->t] = array_values(Capsule::$tables[$this->t]); return 1; }
    }
}

namespace Carbon {
    class Carbon { public static function now() { return '2026-11-30 12:00:00'; } }
}

namespace {
    if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
    $url = getenv('SAHDEV_CLOUD_E2E_URL');
    if (!$url) {
        echo "SKIP: set SAHDEV_CLOUD_E2E_URL (and friends) to run the Cloud end-to-end check\n";
        exit(0);
    }
    if (!in_array(parse_url($url, PHP_URL_HOST), ['127.0.0.1', 'localhost'], true)) {
        fwrite(STDERR, "Refusing: the e2e check only runs against a loopback Sahdev Cloud.\n");
        exit(1);
    }
    define('WHMCS', true);
    define('SAHDEV_CLOUD_PUBLIC_KEY', (string) getenv('SAHDEV_CLOUD_PUBLIC_KEY'));
    function encrypt($s) { return 'enc:' . base64_encode($s); }
    function decrypt($s) { return base64_decode(substr((string) $s, 4)); }
    function expect($cond, $msg) { if (!$cond) { throw new \RuntimeException('FAIL: ' . $msg); } echo "  ok  {$msg}\n"; }
    foreach (['CloudErrorMapper', 'RelayExecutor', 'CloudClient', 'LicenseGuard', 'CloudProvider', 'CloudSync', 'CloudMigrator', 'CloudLogShipper'] as $c) require __DIR__ . '/../lib/Cloud/' . $c . '.php';

    use SahdevCloud\Lib\Cloud\CloudClient;
    use SahdevCloud\Lib\Cloud\CloudErrorMapper;
    use SahdevCloud\Lib\Cloud\CloudProvider;
    use SahdevCloud\Lib\Cloud\CloudSync;
    use SahdevCloud\Lib\Cloud\LicenseGuard;
    use WHMCS\Database\Capsule;

    $domain = getenv('SAHDEV_CLOUD_E2E_DOMAIN') ?: 'billing.e2e.test';
    $instance = 'whmcs-e2e-' . bin2hex(random_bytes(4));
    $lmLog = (string) getenv('SAHDEV_CLOUD_E2E_LM_LOG');
    $client = new CloudClient($url, getenv('SAHDEV_CLOUD_E2E_KEY'), getenv('SAHDEV_CLOUD_E2E_SECRET'), $domain, $instance, [getenv('SAHDEV_CLOUD_E2E_RELAY_HOST') ?: '127.0.0.1:8099']);

    // 1. Activation: real HMAC accepted, real Ed25519 token verified and bound to this install.
    $activation = LicenseGuard::activate($client);
    expect($activation['ok'] === true, 'license/activate accepted the signed request: ' . $activation['message']);
    $token = Capsule::$tables['tblsahdevcli_settings'][0]['cloud_license_token'] ?? '';
    $payload = LicenseGuard::verify($token, LicenseGuard::publicKey());
    expect(is_array($payload) && $payload['domain'] === $domain && $payload['instance_id'] === $instance, 'license token verifies with the Cloud public key and is bound to this domain/instance');
    expect($payload['exp'] - $payload['iat'] === 72 * 3600, 'token lifetime is 72 h');

    // 2. Intents come from the Cloud library.
    $intents = $client->get('intents');
    expect($intents['code'] === 200 && in_array('RESOLVE', array_column($intents['json']['intents'], 'key'), true), 'GET intents returns the Cloud intent library');

    // 2b. CloudSync: push this install's library, providers and routing, then pull them back.
    $kb = sys_get_temp_dir() . '/sahdev_e2e_kb_' . bin2hex(random_bytes(4));
    mkdir($kb);
    file_put_contents("{$kb}/dns.txt", 'Always mention the DNS TTL.');
    $persona = 'Acme persona (synced from WHMCS ' . bin2hex(random_bytes(3)) . ')';
    Capsule::$tables += [
        'tblsahdevcli_prompt_templates' => [['id' => 1, 'prompt_key' => 'system_default', 'content' => $persona, 'default_content' => 'v5 default persona']],
        'tblsahdevcli_intents' => [['id' => 1, 'intent_key' => 'RESOLVE', 'label' => 'Resolved Query', 'directive' => 'REPLY INTENT — RESOLVED: e2e directive.', 'is_active' => 1, 'sort_order' => 20]],
    ];
    Capsule::$tables['tblsahdevcli_providers'] = [['id' => 41, 'name' => 'E2E LM (WHMCS)', 'provider_type' => 'lmstudio', 'api_url' => 'http://' . (getenv('SAHDEV_CLOUD_E2E_RELAY_HOST') ?: '127.0.0.1:8099'), 'api_key' => null, 'model_name' => 'local-e2e', 'is_active' => 1]];
    Capsule::$tables['tblsahdevcli_settings'][0] += ['primary_provider_id' => 41, 'fallback_provider_id' => 0, 'task_provider_map' => ''];
    $sync = new CloudSync($client, $kb);
    expect($sync->pushAll() === true, 'CloudSync pushAll accepted (prompts, intents, runbook, provider, routes): ' . implode(' ', $sync->errors()));
    $library = $client->get('library')['json'];
    expect(in_array(['key' => 'system_default', 'content' => $persona], $library['prompts'], true), 'Cloud library holds the pushed prompt override');
    expect(in_array('dns.txt', array_column($library['runbooks'], 'name'), true), 'Cloud library holds the pushed runbook');
    // The import check: everything this install has matches Cloud 1:1 (built-in intents this fake
    // install does not have are reported as "active on Cloud only", which is correct).
    $verify = \SahdevCloud\Lib\Cloud\CloudMigrator::verify($client, $sync);
    $real = array_values(array_filter($verify['issues'], function ($i) { return $i[2] !== 'active on Cloud only'; }));
    expect($verify['error'] === null && $real === [] && $verify['checked']['providers'] === 1 && $verify['checked']['routes'] === 1 && ($verify['checked']['settings'] ?? 0) > 0, 'import check: prompts, intents, runbooks, providers, routes and settings match Cloud: ' . json_encode($real));
    Capsule::table('tblsahdevcli_intents')->where('intent_key', 'RESOLVE')->update(['label' => 'Changed locally']);
    $verify = \SahdevCloud\Lib\Cloud\CloudMigrator::verify($client, $sync);
    expect(in_array(['intents', 'RESOLVE', 'label differs'], $verify['issues'], true), 'import check catches a local change not yet on Cloud');
    Capsule::table('tblsahdevcli_intents')->where('intent_key', 'RESOLVE')->update(['label' => 'Resolved Query']);
    Capsule::table('tblsahdevcli_prompt_templates')->update(['content' => 'stale local edit']);
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $sync->aroundPage(['prompts'], function () { return ''; });
    expect(Capsule::$tables['tblsahdevcli_prompt_templates'][0]['content'] === $persona, 'a page view pulls Cloud back over a stale local copy');

    // 3. Ticket analysis through the relay: Cloud builds the prompt, this connector calls LM Studio.
    $provider = new CloudProvider($client, ['temperature' => 0.4, 'max_tokens' => 700, 'tone_default' => 'Professional']);
    $fields = [
        'context' => CloudProvider::context(['subject' => 'Site down', 'client_name' => 'E2E Client', 'client_email' => 'never@sent.test', 'messages' => [['admin' => false, 'date' => '2026-11-30 09:00:00', 'message' => 'My site is down']]]),
        'tone' => 'Friendly', 'custom_instruction' => 'Mention DNS', 'intent' => 'RESOLVE', 'quality_scorer_enabled' => false,
    ];
    $preview = $provider->payload($fields);
    $result = $provider->analyze($fields);
    expect(($result['data']['CLIENT_REPLY'] ?? '') === 'E2E reply from fake LM Studio', 'ticket/analyze completed through the relay');
    expect($result['source'] === 'relay' && $result['tokens_details'] === ['input' => 321, 'output' => 45], 'usage metered from the relayed token counts');
    expect($result['hash_signature'] === $preview['hash_signature'], 'ticket/payload hash equals the analyze hash (connector cache key)');
    if ($lmLog !== '' && is_file($lmLog)) {
        $lm = json_decode(file_get_contents($lmLog), true);
        $userText = $lm['body']['messages'][1]['content'][0]['text'] ?? '';
        expect($lm['uri'] === '/v1/chat/completions' && $lm['body']['temperature'] == 0.4 && $lm['body']['max_tokens'] === 700, 'LM Studio got the v5 request shape and the connector settings');
        expect(strpos($userText, 'REPLY INTENT — RESOLVED: e2e directive.') !== false && strpos($userText, 'Mention DNS') !== false, 'Cloud composed the synced intent directive and instruction');
        $system = (string) ($lm['body']['messages'][0]['content'] ?? '');
        expect(strpos($system, $persona) === 0 && strpos($system, "--- Rule: dns.txt ---\nAlways mention the DNS TTL.") !== false, 'the WHMCS-synced persona and runbook reached the model');
        expect($lm['body']['model'] === 'local-e2e', 'routed to the WHMCS-synced LM Studio provider');
        expect(strpos(json_encode($lm), 'never@sent.test') === false, 'fields outside the provider context never left WHMCS');
    }

    // 4. Free-text task through the same relay.
    $summary = $provider->summarize($fields['context']);
    expect(($summary['summary'] ?? '') === 'E2E reply from fake LM Studio', 'ticket/summarize completed through the relay');

    // 4b. Phase 3 AI tasks through the same relay: cron insights and an Autopilot draft.
    $ins = $provider->insights($fields['context'], 4096);
    $lm = $lmLog !== '' && is_file($lmLog) ? json_decode(file_get_contents($lmLog), true) : null;
    expect(($ins['insights']['SENTIMENT_LABEL'] ?? '') === 'Frustrated' && $ins['insights']['TAGS'] === ['ai-outage'] && $ins['source'] === 'relay', 'insights/analyze parsed through the relay');
    if ($lm) {
        expect($lm['body']['temperature'] == 0.38 && $lm['body']['max_tokens'] === 4096 && strpos($lm['body']['messages'][0]['content'], 'You are a senior support lead triaging') === 0, 'insights used the v5 cron prompt, temperature 0.38 and the connector max_tokens');
    }
    $auto = $provider->autopilot($fields['context'] + ['tools_output' => 'HTTP 502 on site'], 'Friendly', 1024);
    $lm = $lm ? json_decode(file_get_contents($lmLog), true) : null;
    expect(($auto['reply'] ?? '') === 'Hi E2E Client, we are restoring your site now and will update you shortly.', 'autopilot/draft returned the raw reply through the relay');
    if ($lm) {
        expect(!isset($lm['body']['response_format']) && $lm['body']['temperature'] == 0.65 && strpos($lm['body']['messages'][0]['content'], 'CRITICAL TECHNICAL RULES') !== false, 'Autopilot ran in raw mode at temperature 0.65 with the technical rules');
        expect(strpos($lm['body']['messages'][1]['content'][0]['text'], 'HTTP 502 on site') !== false, 'Autopilot saw the local diagnostics evidence');
    }

    // 4c. Phase 3 interpretation parity: Cloud answers exactly what the connector's v5 code computes locally.
    require_once __DIR__ . '/../lib/IncidentDetectionService.php';
    require_once __DIR__ . '/../lib/MetricsIntelligenceService.php';
    $priv = function ($class, $method) { $m = new \ReflectionMethod($class, $method); $m->setAccessible(true); return $m; };
    $rows = [
        ['id' => 11, 'title' => 'Site down', 'server_id' => 7, 'tags' => ['ai-outage']],
        ['id' => 12, 'title' => 'Site down', 'server_id' => 7, 'tags' => []],
        ['id' => 13, 'title' => 'Mail broken', 'server_id' => 7, 'tags' => ['ai-outage', 'ai-email']],
        ['id' => 14, 'title' => 'DNS?', 'server_id' => 0, 'tags' => ['ai-dns-down']],
        ['id' => 15, 'title' => 'DNS again', 'server_id' => 0, 'tags' => ['AI-DNS-DOWN']],
        ['id' => 16, 'title' => 'Billing', 'server_id' => 9, 'tags' => []],
    ];
    $local = [];
    foreach ($priv(\SahdevCloud\Lib\IncidentDetectionService::class, 'clusters')->invoke(null, $rows) as $key => $data) {
        $ids = array_values(array_unique($data['tickets']));
        if (count($ids) >= 2) $local[$key] = ['ids' => $ids, 'data' => $data];
    }
    $cloudClusters = $provider->incidents($rows, 2, ['7' => 'web07', '9' => 'web09'])['clusters'];
    expect(array_column($cloudClusters, 'ticket_ids', 'cluster_key') === array_map(function ($c) { return $c['ids']; }, $local), 'incident clusters identical to the local v5 grouping');
    Capsule::$tables['tblservers'] = [['id' => 7, 'name' => 'web07'], ['id' => 9, 'name' => 'web09']];
    $save = $priv(\SahdevCloud\Lib\IncidentDetectionService::class, 'processIncidentCluster');
    $strip = function ($row) { unset($row['id'], $row['incident_num']); return $row; };
    foreach ($cloudClusters as $c) {
        Capsule::$tables['tblsahdevcli_incidents'] = [];
        $save->invoke(null, $c['cluster_key'], $local[$c['cluster_key']]['data'], $local[$c['cluster_key']]['ids']);
        $v5Row = $strip(Capsule::$tables['tblsahdevcli_incidents'][0]);
        Capsule::$tables['tblsahdevcli_incidents'] = [];
        $save->invoke(null, $c['cluster_key'], [], $c['ticket_ids'], $c['draft']);
        expect($strip(Capsule::$tables['tblsahdevcli_incidents'][0]) === $v5Row, "incident {$c['cluster_key']} stored identically from the Cloud draft");
    }
    $inputs = ['gateways' => [['gateway' => 'stripe', 'total' => 8, 'successes' => 6], ['gateway' => 'bank', 'total' => 12, 'successes' => 11]], 'aging' => ['61_to_90_days' => 300.0, '90_plus_days' => 250.5], 'frt_hours' => 5.25, 'suspensions_72h' => 7];
    expect($provider->anomalies($inputs)['anomalies'] === $priv(\SahdevCloud\Lib\MetricsIntelligenceService::class, 'anomalyRules')->invoke(null, $inputs), 'anomalies identical to the local v5 rules');
    $quiet = ['gateways' => null, 'aging' => ['61_to_90_days' => 0.0, '90_plus_days' => 0.0], 'frt_hours' => 4.0, 'suspensions_72h' => null];
    expect($provider->anomalies($quiet)['anomalies'] === [] && $priv(\SahdevCloud\Lib\MetricsIntelligenceService::class, 'anomalyRules')->invoke(null, $quiet) === [], 'no anomalies on quiet inputs, both sides');

    // 4d. Case timeline parity: the connector's Cloud-mode path (markers, secret redaction, one call,
    // decoration) renders exactly what v5 renders locally. A non-UTC zone proves dates and staleness match.
    require_once __DIR__ . '/../lib/CaseTimeline.php';
    $tz = date_default_timezone_get();
    date_default_timezone_set('America/New_York');
    $T = \SahdevCloud\Lib\CaseTimeline::class;
    $I = \SahdevCloud\Lib\CaseTimelineInterpreter::class;
    $mode = [$provider, (object) ['compliance_mode' => 0]];
    $messages = [
        ["<div>Hello,<br>My site example.test is not working since 09:00 and shows error 500.</div><div>password: hunter2</div>", false, true],
        ["<p>Hi Ann,</p><p>Your withdrawal is pending review. Would you prefer a refund or credit? Let us know.</p><p>api_key: sk-live-123</p><p>Best regards,<br>Team</p>", true, false],
        ["Still broken!!\n> quoted old line\nOn Mon, Jan 5, 2026 at 10:00 Support <s@x.test> wrote:\nold text", false, false],
        ["Could you please share the error log? Thank you for your patience. We have escalated this.", true, false],
        ["Ünïcödé 測試 — still not working. Bearer abc.def-123 and https://user:pw@host.test/x", false, false],
        [str_repeat('Long line needing validation. ', 600), true, false],
    ];
    $tools = [
        [json_encode(['tool' => 'toolsapi_dns_lookup', 'target' => 'example.test', 'facts' => ['a_record' => '192.0.2.1', 'mx' => ['mx1.example.test', 'mx2.example.test'], 'resolves' => true]]), 'observed'],
        ['Plain check output, token=abc', 'failed'],
        ['{"tool": "http_check", "facts": {', 'unknown'],
        [json_encode(['tool' => 'ssl_check', 'facts' => ['expires' => '2027-01-01']]), 'observed'],
    ];
    $localEvents = $cloudEvents = [];
    foreach ($messages as $i => $m) {
        $base = ['at' => sprintf('2026-11-30 09:%02d:00', $i), 'source' => 'WHMCS reply #' . $i, 'kind' => $m[1] ? 'staff' : 'client', 'status' => 'reported', 'summary' => 'x', 'title' => 'x'];
        $localEvents[] = array_merge($base, $I::message($m[0], $m[1], $m[2]));
        $cloudEvents[] = array_merge($base, $priv($T, 'messageEvent')->invoke(null, $m[0], $m[1], $m[2], $mode));
    }
    foreach ($tools as $i => $t) {
        $base = ['at' => sprintf('2026-11-30 10:%02d:00', $i), 'source' => 'diagnostics', 'kind' => 'tool', 'status' => $t[1], 'snapshot_id' => $i + 1];
        $localEvents[] = array_merge($base, $I::tool($t[0], $t[1]));
        $cloudEvents[] = array_merge($base, $priv($T, 'toolEvent')->invoke(null, $t[0], $t[1], $mode));
    }
    $localEvents[] = $cloudEvents[] = ['at' => '2026-11-30 11:00:00', 'source' => 'Sahdev incident INC-9', 'kind' => 'incident', 'status' => 'active', 'title' => 'Incident detected', 'summary' => 'Outage on web07 (3 tickets)', 'highlights' => ['Outage on web07 (3 tickets)']];
    $context = [
        'status' => 'Customer-Reply', 'priority' => 'High', 'read_at' => date('Y-m-d H:i:s'),
        'hosting' => ['id' => 10, 'domain' => 'example.test', 'status' => 'Suspended', 'recorded_ip' => ''],
        'domain' => ['domain' => 'example.test', 'status' => 'Active', 'expirydate' => date('Y-m-d', time() + 10 * 86400)],
        'server_health' => ['reachable' => true, 'load' => '0.42', 'outages' => [], 'warnings' => ['disk 91%'], 'error' => '', 'last_polled_at' => date('Y-m-d H:i:s', time() - 1800)],
        'incidents' => [['number' => 'INC-9', 'title' => 'Outage on web07', 'severity' => 'Critical', 'status' => 'Open', 'tickets' => 3, 'detected_at' => '2026-11-30 11:00:00']],
        'related_tickets' => [['id' => 2, 'subject' => 'Other', 'status' => 'Open']],
    ];
    $v5 = $I::decorate(['enabled' => true, 'events' => $localEvents, 'context' => $context, 'notice' => '']);
    $cloudOut = $priv($T, 'interpretOnCloud')->invoke(null, ['enabled' => true, 'events' => $cloudEvents, 'context' => $context, 'notice' => ''], $mode, true);
    expect($cloudOut === $v5, 'case timeline rendered on Cloud is identical to v5 (events, badges, current state)');
    expect(strpos(json_encode($cloudEvents), 'hunter2') === false && strpos(json_encode($cloudEvents), 'sk-live-123') === false, 'secrets never left the connector for timeline interpretation');
    $read = $priv($T, 'interpretOnCloud')->invoke(null, ['enabled' => true, 'events' => $cloudEvents, 'context' => $context, 'notice' => ''], $mode, false);
    expect($read === ['enabled' => true, 'events' => $localEvents, 'context' => $context, 'notice' => ''], 'read() events on Cloud are identical to v5 (no decoration)');
    date_default_timezone_set($tz);

    // 4e. Phase 4 through the relay: two Copilot rounds (tool call, then the answer), live chat,
    // a console draft and the diagnostics planner, all routed to the WHMCS-synced LM Studio (#41).
    $lmBody = function () use ($lmLog) { return $lmLog !== '' && is_file($lmLog) ? json_decode(file_get_contents($lmLog), true)['body'] : null; };
    $tools = [['type' => 'function', 'function' => ['name' => 'client_lookup', 'description' => 'Find clients', 'parameters' => ['type' => 'object', 'properties' => ['query' => ['type' => 'string']], 'required' => ['query']]]]];
    $copilot = $provider->copilot(['id' => 3, 'name' => 'e2e-admin'], ['ticket_id' => 77], 'provider:41');
    $history = [['role' => 'system', 'content' => 'local prompt, never sent'], ['role' => 'user', 'content' => 'Find Ann']];
    $round1 = $copilot->generateChat($history, $tools, ['model_name' => 'anthropic/claude-3.5-sonnet', 'temperature' => 0.7, 'max_tokens' => 2048]);
    $lm = $lmBody();
    expect(($round1['tool_calls'][0]['function']['name'] ?? '') === 'client_lookup', 'Copilot round 1 returned the model tool call through the relay');
    if ($lm) {
        expect(strpos($lm['messages'][0]['content'], "You are Sahdev Ops Copilot, a WHMCS operations assistant.\nCurrent Staff Operator: e2e-admin (Admin ID #3)") === 0
            && strpos($lm['messages'][0]['content'], 'Support Ticket #77') !== false && $lm['tools'][0]['function']['name'] === 'client_lookup' && $lm['model'] === 'local-e2e', 'Cloud added the v5 Copilot prompt and the connector tools');
        expect(strpos(json_encode($lm), 'local prompt, never sent') === false, 'the local system prompt never left WHMCS');
    }
    $history[] = ['role' => 'assistant', 'content' => null, 'tool_calls' => $round1['tool_calls']];
    $history[] = ['role' => 'tool', 'tool_call_id' => 'call_e2e', 'name' => 'client_lookup', 'content' => '{"success":true,"count":1}'];
    $round2 = $copilot->generateChat($history, $tools, ['model_name' => 'x', 'temperature' => 0.7, 'max_tokens' => 2048]);
    expect($round2['content'] === 'E2E Copilot summary of {"success":true,"count":1}' && $round2['tool_calls'] === [], 'Copilot round 2 answered from the locally run tool result');

    $reply = $provider->chatReply(['messages' => [['role' => 'user', 'content' => 'My DNS is broken']], 'intent' => ['is_conversational' => false, 'is_presales' => false, 'is_domain' => false, 'is_technical' => true, 'is_billing' => false],
        'client_context' => 'Hosting a.test', 'kb_context' => '', 'public_context' => '', 'catalog_context' => '', 'custom_org_prompt' => '', 'system_url' => 'https://billing.e2e.test',
        'diagnostic_block' => '', 'sender_name' => 'Ann', 'message_text' => 'My DNS is broken', 'debug' => true, 'route_override' => 'provider:41', 'settings' => ['model_name' => 'openai/gpt-4o-mini']]);
    expect($reply['reply'] === 'E2E live chat reply.' && $reply['source'] === 'relay', 'chat/reply answered through the relay');
    expect(strpos($reply['debug']['messages'][0]['content'], "CLIENT ACCOUNT CONTEXT (Read-Only):\nHosting a.test") !== false && $reply['debug']['settings']['temperature'] == 0.5, 'live chat used the v5 prompt assembly and settings');
    $draft = $provider->suggest(['style' => 'console', 'transcript' => "[Ann] (USER): hi\n", 'client_context' => 'Hosting a.test', 'route_override' => 'provider:41']);
    expect($draft === 'E2E console draft.', 'chat/suggest returned the console draft');
    $entity = ['target' => 'a.test', 'host' => 'a.test', 'kind' => 'domain'];
    $dnsTool = ['type' => 'function', 'function' => ['name' => 'toolsapi_dns_lookup', 'parameters' => ['type' => 'object', 'required' => ['domain'], 'properties' => ['domain' => ['type' => 'string'], 'type' => ['type' => 'string']]]]];
    $plan = $provider->plan(['request' => 'mail stopped after migration', 'target' => $entity, 'context' => [], 'available_tools' => [$dnsTool], 'max_checks' => 3,
        'planner_prompt' => 'Plan read-only hosting diagnostics. E2E.', 'route_override' => 'provider:41', 'settings' => ['timeout' => 5]], 5);
    expect($plan['checks'] === [['tool' => 'toolsapi_dns_lookup', 'args' => ['type' => 'MX', 'domain' => 'a.test']]], 'diagnostics/plan returned a validated plan with the target pinned');

    // 4f. ToolsAPI through the Cloud proxy: the connector builds the path, Cloud adds the vendor key.
    require_once __DIR__ . '/../lib/LiveChatToolService.php';
    $consumed = $query = [];
    $path = \SahdevCloud\Lib\LiveChatToolService::buildUpstreamUrl('', '/dns/{domain}', ['domain' => 'a.test', 'type' => 'A'], $consumed, $query);
    $toolsResult = $provider->tools('GET', $path, null, 10000, 1);
    expect($toolsResult['status'] === 'ok' && $toolsResult['http_status'] === 200 && json_decode($toolsResult['body'], true)['records'][0]['value'] === '192.0.2.10', 'tools/execute ran the ToolsAPI call on Cloud: ' . $path);
    $toolsLog = $lmLog !== '' ? dirname($lmLog) . '/last_tools_request.json' : '';
    if ($toolsLog !== '' && is_file($toolsLog)) {
        $t = json_decode(file_get_contents($toolsLog), true);
        expect($t['uri'] === '/dns/a.test?type=A' && $t['key'] === 'e2e-vendor-tools-key', 'ToolsAPI saw the connector path and the Cloud vendor key');
    }
    $denied = $client->post('tools/execute', ['method' => 'GET', 'path' => '/../admin', 'timeout_ms' => 1000]);
    expect($denied['code'] === 422, 'a path outside the ToolsAPI spec is refused');

    // 4g. Phase 5 platform relays. The real FirebasePushService in Cloud mode with no Firebase credentials
    // sends through push/send; Cloud signs with the vendor service account (SAHDEV_FCM_* point at the
    // fake LM host) and a dead token is pruned here. Then the model catalogue and the app download.
    $GLOBALS['CONFIG']['SystemURL'] = 'https://' . $domain;
    Capsule::$tables['tblsahdevcli_settings'][0] = array_merge(Capsule::$tables['tblsahdevcli_settings'][0], [
        'processing_mode' => 'cloud', 'cloud_base_url' => $url, 'cloud_key_id' => getenv('SAHDEV_CLOUD_E2E_KEY'),
        'cloud_key_secret_encrypted' => encrypt(getenv('SAHDEV_CLOUD_E2E_SECRET')), 'cloud_instance_id' => $instance,
        'cloud_last_heartbeat' => date('Y-m-d H:i:s'), 'firebase_enabled' => 1, 'firebase_gateway_url' => '', 'firebase_service_account_json' => '', 'firebase_project_id' => '',
    ]);
    Capsule::$tables['tblsahdevcli_mobile_fcm_tokens'] = [['id' => 1, 'fcm_token' => 'e2e-dead-token', 'is_active' => 1]];
    require_once __DIR__ . '/../lib/FirebasePushService.php';
    $Push = \SahdevCloud\Lib\FirebasePushService::class;
    expect($Push::isConfigured() && $Push::cloudRelay($Push::getSettings()) !== null, 'Cloud mode without Firebase credentials uses the Cloud relay');
    $sent = $Push::sendToDevice('e2e-device-token', 'New chat', 'Ann: hello', ['session_id' => 9], 'sahdev_messages_channel');
    expect($sent['success'] === true, 'push/send delivered through the vendor Firebase project: ' . json_encode($sent));
    $pushLog = $lmLog !== '' ? dirname($lmLog) . '/last_push_request.json' : '';
    if ($pushLog !== '' && is_file($pushLog)) {
        $p = json_decode(file_get_contents($pushLog), true);
        expect($p['uri'] === '/v1/projects/e2e-fcm/messages:send' && $p['auth'] === 'Bearer ya29.e2e' && $p['body']['message']['token'] === 'e2e-device-token'
            && $p['body']['message']['data']['session_id'] === '9' && $p['body']['message']['android']['notification']['tag'] === 'session_9', 'FCM got the v5 message with the vendor OAuth token');
    }
    $dead = $Push::sendToDevice('e2e-dead-token', 't', 'b');
    expect($dead['success'] === false && (int) Capsule::$tables['tblsahdevcli_mobile_fcm_tokens'][0]['is_active'] === 0, 'a dead device token is pruned locally');
    expect($Push::verifyCredentials() === true, 'the admin push test verifies the Cloud relay');
    $models = $provider->models();
    expect(($models['e2e/model']['cost_in'] ?? null) == 1 && ($models['e2e/model']['context'] ?? null) === 8192, 'providers/models returns the catalogue in the v5 shape');
    $appUrl = CloudProvider::current()->appUrl();
    [$apkCode, $apkBody] = CloudClient::curl('GET', $appUrl, [], null, 10);
    expect($apkCode === 200 && strpos($apkBody, 'e2e-apk') !== false, 'the vendor-signed app downloads from Cloud: ' . $appUrl);
    unset($GLOBALS['CONFIG']['SystemURL']);

    // 4h. Phase 8.2: logs reach Cloud as metadata, once.
    Capsule::$tables['tblsahdevcli_audit_trail'] = [['id' => 1, 'ticket_id' => 42, 'admin_id' => 3, 'action' => 'analyze', 'provider_used' => 'lmstudio', 'prompt' => 'never sent', 'tokens_used' => 99, 'created_at' => date('Y-m-d H:i:s')]];
    Capsule::$tables['tblsahdevcli_settings'][0]['cloud_log_cursors'] = null;
    $ship = (new \SahdevCloud\Lib\Cloud\CloudLogShipper($client))->ship();
    expect($ship['errors'] === [] && $ship['shipped']['audit'] === 1 && $ship['pending']['audit'] === 0, 'CloudLogShipper sent the audit row: ' . json_encode($ship));
    $again = $client->request('POST', 'logs', ['source' => 'audit', 'rows' => [['local_id' => 1, 'event' => 'analyze']]]);
    expect($again['code'] === 200 && $again['json']['accepted'] === 0, 'Cloud stored it once (a resent row is ignored)');

    // 5. Wrong domain is rejected with the friendly message.
    $stranger = new CloudClient($url, getenv('SAHDEV_CLOUD_E2E_KEY'), getenv('SAHDEV_CLOUD_E2E_SECRET'), 'evil.test', $instance);
    $denied = $stranger->get('intents');
    expect($denied['code'] === 403 && strpos(CloudErrorMapper::message($denied['code'], $denied['json']), 'not allowed') !== false, 'a wrong domain is rejected (403 domain_not_allowed)');

    // 6. Heartbeat, then deactivate: the next heartbeat is refused.
    expect(LicenseGuard::activate($client, 'heartbeat')['ok'] === true, 'heartbeat refreshes the token');
    expect(LicenseGuard::deactivate($client)['ok'] === true, 'deactivate accepted');
    expect(LicenseGuard::activate($client, 'heartbeat')['ok'] === false, 'heartbeat after deactivation is refused');

    echo "PASS: Sahdev Cloud connector end-to-end (activate, token, intents, library sync, relay analyze + summarize + insights + autopilot, incident, anomaly and case-timeline parity, Copilot rounds, live chat, suggest, planner, ToolsAPI proxy, push relay, model catalogue, app download, wrong domain, deactivate)\n";
}
