<?php
/**
 * Offline regression for the v6 Sahdev Cloud connector (lib/Cloud). No WHMCS, network or keys:
 * the HTTP transport is a scripted fake Cloud. The real cross-repo flow is
 * scratch/test_cloud_connector_e2e.php (run against a local sahdev-cloud).
 *
 *   php scratch/test_cloud_connector.php
 */
namespace WHMCS\Database {
    class Capsule
    {
        public static $tables = ['tblsahdevcli_settings' => [], 'tblsahdevcli_providers' => []];
        public static function table($name) { return new FakeQuery($name); }
        public static function schema() { return new class { public function hasTable($t) { return isset(Capsule::$tables[$t]); } }; }
    }
    /** In-memory table with where/first/get/pluck/exists/insert/update/delete (loose == matching, like SQL). */
    class FakeQuery
    {
        private $t; private $w = []; private $gt = []; private $order = null; private $lim = null;
        public function __construct($t) { $this->t = $t; }
        public function where($c, $op, $v = null) { if (func_num_args() === 3 && $op === ">") { $this->gt[$c] = $v; } else { $this->w[$c] = func_num_args() === 3 ? $v : $op; } return $this; }
        public function whereNull($c) { $this->nul[$c] = true; return $this; }
        public function whereNotNull($c) { $this->nul[$c] = false; return $this; }
        public function value($c) { $r = $this->rows(); return $r ? ($r[0][$c] ?? null) : null; }
        public function orderBy($c) { $this->order = $c; return $this; }
        public function limit($n) { $this->lim = $n; return $this; }
        public function count() { return count($this->rows()); }
        private $nul = [];
        private function match($r) { foreach ($this->nul as $c => $isNull) { if (((($r[$c] ?? null) === null)) !== $isNull) return false; } foreach ($this->w as $c => $v) { if (($r[$c] ?? null) != $v) return false; } foreach ($this->gt as $c => $v) { if (!(($r[$c] ?? 0) > $v)) return false; } return true; }
        private function rows() { $rows = array_values(array_filter(Capsule::$tables[$this->t] ?? [], function ($r) { return $this->match($r); })); if ($this->order) { usort($rows, function ($a, $b) { return $a[$this->order] <=> $b[$this->order]; }); } return $this->lim ? array_slice($rows, 0, $this->lim) : $rows; }
        public function pluck($c) { return array_column($this->rows(), $c); }
        public function first() { $r = $this->rows(); return $r ? (object) $r[0] : null; }
        public function get() { return array_map(function ($r) { return (object) $r; }, $this->rows()); }
        public function exists() { return (bool) $this->rows(); }
        public function insert(array $v) { $v['id'] = $v['id'] ?? max(array_merge([0], array_column(Capsule::$tables[$this->t] ?? [], 'id'))) + 1; Capsule::$tables[$this->t][] = $v; return true; }
        public function update(array $v) { $n = 0; foreach (Capsule::$tables[$this->t] as $i => $r) { if ($this->match($r)) { Capsule::$tables[$this->t][$i] = array_merge($r, $v); $n++; } } return $n; }
        public function delete() { $n = 0; foreach (Capsule::$tables[$this->t] as $i => $r) { if ($this->match($r)) { unset(Capsule::$tables[$this->t][$i]); $n++; } } Capsule::$tables[$this->t] = array_values(Capsule::$tables[$this->t]); return $n; }
    }
}

namespace SahdevCloud\Lib {
    // Page dependencies only; the Cloud classes under test are the real ones.
    class PermissionService
    {
        const PERM_SETTINGS_MANAGE = 'settings_manage';
        public static $allowed = true;
        public static function resolveCurrentAdminId() { return 1; }
        public static function isSuperAdmin($admin = 0) { return true; }
        public static function hasPermission($admin, $perm) { return self::$allowed && $perm === self::PERM_SETTINGS_MANAGE; }
    }
    class SchemaManager { public static function ensureSettingsColumns(): void {} }
}

namespace {
    if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
    define('WHMCS', true);
    function encrypt($s) { return 'enc:' . base64_encode($s); }
    function decrypt($s) { return base64_decode(substr($s, 4)); }
    function generate_token($type) { return '<input type="hidden" name="token" value="t">'; }
    function check_token($scope) { $GLOBALS['checked_token'] = $scope; }
    function expect($cond, $msg) { if (!$cond) { throw new \RuntimeException('FAIL: ' . $msg); } }

    foreach (['CloudErrorMapper', 'RelayExecutor', 'CloudClient', 'Signature', 'LicenseGuard', 'CloudProvider', 'CloudSettingsPage', 'ConnectorUpdater', 'CloudSync', 'CloudMigrator', 'CloudLogShipper', 'CloudBanner', 'BridgePage'] as $c) require __DIR__ . '/../lib/Cloud/' . $c . '.php';

    use SahdevCloud\Lib\Cloud\CloudClient;
    use SahdevCloud\Lib\Cloud\CloudErrorMapper;
    use SahdevCloud\Lib\Cloud\CloudProvider;
    use SahdevCloud\Lib\Cloud\LicenseGuard;
    use SahdevCloud\Lib\Cloud\RelayExecutor;
    use WHMCS\Database\Capsule;

    $secret = 'test-secret-0123456789';
    $calls = [];
    $script = [];
    $transport = function ($method, $url, $headers, $body, $timeout) use (&$calls, &$script) {
        $calls[] = compact('method', 'url', 'headers', 'body');
        $next = array_shift($script);
        return is_callable($next) ? $next($url, $headers, $body) : $next;
    };
    $client = new CloudClient('https://cloud.test', 'sk_test', $secret, 'billing.acme.test', 'whmcs-abc', ['192.168.1.20:1234'], $transport);
    $header = function (array $headers, $name) { foreach ($headers as $h) { if (stripos($h, $name . ':') === 0) return trim(substr($h, strlen($name) + 1)); } return null; };

    // 1. Signature: an independent recomputation of the Cloud canonical string must match.
    $script = [[200, json_encode(['status' => 'success', 'data' => ['CLIENT_REPLY' => 'ok']]), '']];
    $r = $client->post('ticket/analyze', ['context' => ['messages' => []]]);
    $h = $calls[0]['headers'];
    $canonical = 'POST|/api/v1/ticket/analyze|' . $header($h, 'X-Sahdev-Timestamp') . '|' . $header($h, 'X-Sahdev-Nonce') . '|' . hash('sha256', $calls[0]['body']);
    expect($calls[0]['url'] === 'https://cloud.test/api/v1/ticket/analyze', 'url');
    expect(hash_equals(hash_hmac('sha256', $canonical, $secret), $header($h, 'X-Sahdev-Signature')), 'signature matches the Cloud canonical form');
    expect($header($h, 'X-Sahdev-Key') === 'sk_test' && $header($h, 'X-Sahdev-Domain') === 'billing.acme.test' && $header($h, 'X-Sahdev-Instance') === 'whmcs-abc', 'identity headers');
    expect(preg_match('/^[a-f0-9]{32}$/', $header($h, 'X-Sahdev-Nonce')) === 1, 'random nonce');
    expect($r['code'] === 200 && $r['json']['data']['CLIENT_REPLY'] === 'ok', 'decoded response');

    // 2. Relay: the 202 is executed against the allowed LAN host and completed transparently.
    $calls = [];
    $lmBody = json_encode(['choices' => [['message' => ['content' => '{"CLIENT_REPLY":"from LM"}']]]]);
    $script = [
        [202, json_encode(['status' => 'relay', 'type' => 'relay_request', 'relay_id' => '01JAAAAAAAAAAAAAAAAAAAAAAA', 'http' => ['method' => 'POST', 'url' => 'http://192.168.1.20:1234/v1/chat/completions', 'headers' => ['Content-Type: application/json', 'Authorization: Bearer local', 'Host: evil.test', "X-Bad: a\r\nInjected: b"], 'body' => '{"model":"m"}'], 'expires_at' => time() + 600]), ''],
        [200, $lmBody, ''],
        function ($url, $headers, $body) { return [200, json_encode(['status' => 'success', 'data' => ['CLIENT_REPLY' => 'from LM'], 'echo' => json_decode($body, true)]), '']; },
    ];
    $r = $client->post('ticket/analyze', ['context' => ['messages' => []]]);
    expect(count($calls) === 3, 'analyze, LAN call, complete');
    expect($calls[1]['url'] === 'http://192.168.1.20:1234/v1/chat/completions' && $calls[1]['body'] === '{"model":"m"}', 'relay sends the exact request');
    expect($calls[1]['headers'] === ['Content-Type: application/json', 'Authorization: Bearer local'], 'relay drops Host and injected headers');
    expect($calls[2]['url'] === 'https://cloud.test/api/v1/relay/01JAAAAAAAAAAAAAAAAAAAAAAA/complete', 'completes the relay');
    expect($r['json']['echo'] === ['ok' => true, 'http_code' => 200, 'body' => $lmBody, 'error' => null], 'relay outcome posted as-is');
    expect($r['json']['data']['CLIENT_REPLY'] === 'from LM', 'final result returned to the caller');

    // 3. Relay to a host nobody allowed is refused locally, never called.
    $calls = [];
    $script = [
        [202, json_encode(['type' => 'relay_request', 'relay_id' => '01JBBBBBBBBBBBBBBBBBBBBBBB', 'http' => ['method' => 'POST', 'url' => 'http://10.9.9.9:22/x', 'headers' => [], 'body' => '{}']]), ''],
        function ($url, $headers, $body) { return [502, $body, '']; },
    ];
    $r = $client->post('ticket/summarize', []);
    expect(count($calls) === 2 && strpos($calls[1]['url'], '/relay/') !== false, 'no call to the unlisted host');
    expect($r['json']['ok'] === false && strpos($r['json']['error'], 'not an allowed relay host') !== false, 'refusal reported to Cloud');

    // 4. Allowed relay hosts come from local LM Studio providers and the setting.
    Capsule::$tables['tblsahdevcli_providers'] = [['provider_type' => 'lmstudio', 'api_url' => 'http://10.0.0.5:1234/v1/chat/completions'], ['provider_type' => 'google', 'api_url' => '']];
    $hosts = RelayExecutor::allowedHosts((object) ['cloud_relay_hosts' => "lm.lan:8080, https://gpu.lan"]);
    expect($hosts === ['10.0.0.5:1234', 'lm.lan:8080', 'gpu.lan:443'], 'allowed hosts: ' . json_encode($hosts));

    // 5. Unreachable Cloud: one retry with a fresh nonce, then code 0 and a friendly message.
    $calls = [];
    $script = [[0, '', 'Could not resolve host'], [0, '', 'Could not resolve host']];
    $r = $client->post('ticket/analyze', []);
    expect(count($calls) === 2 && $header($calls[0]['headers'], 'X-Sahdev-Nonce') !== $header($calls[1]['headers'], 'X-Sahdev-Nonce'), 'retried with a new nonce');
    expect($r['code'] === 0 && strpos(CloudErrorMapper::message(0, $r['json']), 'unreachable') !== false, 'unreachable message');
    // Sent, then timed out: Cloud may still run (and charge) it, so no second call.
    $calls = [];
    $script = [[0, '', 'Operation timed out', true], [200, '{"status":"success"}', '']];
    $r = $client->post('ticket/analyze', []);
    expect(count($calls) === 1 && $r['code'] === 0, 'a sent request that timed out is not sent again');
    expect(strpos(CloudErrorMapper::message(402, ['code' => 'insufficient_credits']), 'balance is too low') !== false, '402 message');
    expect(CloudErrorMapper::message(422, ['code' => 'invalid_input', 'message' => 'Draft text is empty.']) === 'Draft text is empty.', 'task errors keep v5 wording');

    // 6. CloudProvider: needs the Cloud page filled in, maps errors, clamps settings, whitelists context.
    expect(CloudProvider::forSettings([]) === null, 'not connected: no provider');
    try { CloudProvider::required([]); $notConnected = null; } catch (\RuntimeException $e) { $notConnected = $e->getMessage(); }
    expect($notConnected === CloudProvider::NOT_CONNECTED, 'required() names the fix when not connected');
    $calls = [];
    $script = [[402, json_encode(['status' => 'error', 'code' => 'insufficient_credits', 'message' => 'x']), '']];
    $provider = new CloudProvider($client, ['temperature' => 9, 'max_tokens' => 0, 'tone_default' => 'Friendly']);
    $thrown = null;
    try { $provider->summarize(['messages' => []]); } catch (\Exception $e) { $thrown = $e->getMessage(); }
    expect($thrown !== null && strpos($thrown, 'balance is too low') !== false, 'CloudProvider throws the mapped message');
    $sent = json_decode($calls[0]['body'], true);
    expect($sent['settings'] == ['temperature' => 2.0, 'max_tokens' => 1, 'tone_default' => 'Friendly'], 'settings clamped: ' . json_encode($sent['settings']));
    $ctx = CloudProvider::context(['subject' => 'S', 'client_email' => 'a@b.test', 'ticket_id' => 5, 'messages' => [['admin' => 1, 'message' => 'hi', 'date' => '2026-01-01']], 'attachments_images' => [['url' => 'data:x', 'source' => 'a.png']]]);
    expect(!isset($ctx['client_email']) && !isset($ctx['ticket_id']), 'context drops fields Cloud does not need');
    expect($ctx['messages'] === [['admin' => true, 'date' => '2026-01-01', 'message' => 'hi']] && $ctx['attachments_images'][0]['source'] === 'a.png', 'context keeps provider fields');

    // 6b. Phase 3 calls: paths, and a per-call max_tokens that overrides the settings subset.
    $calls = [];
    $script = array_fill(0, 4, [200, json_encode(['status' => 'success', 'insights' => [], 'reply' => '', 'clusters' => [], 'anomalies' => []]), '']);
    $p3 = new CloudProvider($client, ['max_tokens' => 2048, 'temperature' => 0.7]);
    $p3->insights(['messages' => []], 4096);
    $p3->autopilot(['messages' => []], 'Friendly', 1024);
    $p3->incidents([['id' => 1, 'title' => 't', 'server_id' => 0, 'tags' => []]], 3, []);
    $p3->anomalies(['gateways' => null, 'aging' => ['61_to_90_days' => 0.0, '90_plus_days' => 0.0], 'frt_hours' => 1.0, 'suspensions_72h' => null]);
    $p3paths = array_map(function ($c) { return substr(parse_url($c['url'], PHP_URL_PATH), 8); }, $calls);
    expect($p3paths === ['insights/analyze', 'autopilot/draft', 'incidents/evaluate', 'metrics/anomalies'], 'Phase 3 endpoints: ' . json_encode($p3paths));
    expect(json_decode($calls[0]['body'], true)['settings']['max_tokens'] === 4096 && json_decode($calls[1]['body'], true)['settings']['max_tokens'] === 1024, 'per-call max_tokens wins over the settings subset');
    expect(json_decode($calls[2]['body'])->server_names == new \stdClass(), 'empty server_names is sent as a JSON object');

    // 6c. 6.10.47: an Autopilot attempt names its ticket, and only the two ticket limits count as "no further attempt".
    $calls = [];
    $refusal = function ($code) { return [409, json_encode(['status' => 'error', 'code' => $code, 'message' => 'Because of ' . $code]), '']; };
    $script = [$refusal('no_route'), $refusal('not_activated'), $refusal('ticket_attempts'), $refusal('ticket_cost')];
    $limits = [];
    foreach (['run1', 'run1', 'run1', ''] as $run) {
        $one = new CloudProvider($client, []);
        $one->forTicket(77, $run);
        try { $run === '' ? $one->step('agent/ticket/step', ['messages' => []]) : $one->autopilot(['messages' => []], 'Friendly', 1024); } catch (\Exception $e) { $limits[] = $one->ticketLimit; }
    }
    expect($limits === ['', '', 'Because of ticket_attempts', 'Because of ticket_cost'], 'which refusals are a ticket limit: ' . json_encode($limits));
    expect(json_decode($calls[0]['body'], true)['ticket'] === ['id' => 77, 'run' => 'run1'] && json_decode($calls[3]['body'], true)['ticket'] === ['id' => 77], 'the ticket and the attempt are sent; a run by staff names no attempt');

    // 7. License token: Ed25519 verification and binding, the same format Cloud issues.
    if (!function_exists('sodium_crypto_sign_keypair')) {
        echo "SKIP license-token checks: PHP sodium extension not loaded\n";
    } else {
        $pair = sodium_crypto_sign_keypair();
        define('SAHDEV_CLOUD_PUBLIC_KEY', base64_encode(sodium_crypto_sign_publickey($pair)));
        $b64 = function ($s) { return rtrim(strtr(base64_encode($s), '+/', '-_'), '='); };
        $sign = function (array $payload) use ($pair, $b64) { $body = $b64(json_encode($payload)); return $body . '.' . $b64(sodium_crypto_sign_detached($body, sodium_crypto_sign_secretkey($pair))); };
        $payload = ['v' => 1, 'key_id' => 'sk_test', 'instance_id' => 'whmcs-abc', 'domain' => 'billing.acme.test', 'plan' => 'pro', 'features' => ['ticket_ai'], 'credit_balance' => 50, 'iat' => time(), 'exp' => time() + 72 * 3600];
        $token = $sign($payload);
        expect(LicenseGuard::verify($token, LicenseGuard::publicKey())['plan'] === 'pro', 'valid token verifies');
        expect(LicenseGuard::verify($sign(['exp' => time() - 1] + $payload), LicenseGuard::publicKey()) === null, 'expired token rejected');
        $parts = explode('.', $token);
        expect(LicenseGuard::verify($b64(str_replace('"pro"', '"agency"', json_encode($payload))) . '.' . $parts[1], LicenseGuard::publicKey()) === null, 'tampered token rejected');

        $settings = (object) ['cloud_key_id' => 'sk_test', 'cloud_base_url' => 'https://cloud.test', 'cloud_instance_id' => 'whmcs-abc', 'cloud_license_token' => $token];
        expect(LicenseGuard::status($settings)['state'] === 'active', 'status active');
        expect(LicenseGuard::status((object) (['cloud_instance_id' => 'other'] + (array) $settings))['state'] === 'expired', 'token bound to the instance');
        expect(LicenseGuard::status((object) ['cloud_key_id' => ''])['state'] === 'unconfigured', 'unconfigured');

        // activate(): stores only a token that verifies and is bound to this key/instance/domain.
        Capsule::$tables['tblsahdevcli_settings'] = [['id' => 1]];
        $script = [[200, json_encode(['status' => 'ok', 'token' => $sign(['domain' => 'evil.test'] + $payload), 'license' => []]), '']];
        expect(LicenseGuard::activate($client)['ok'] === false && !isset(Capsule::$tables['tblsahdevcli_settings'][0]['cloud_license_token']), 'foreign-domain token not stored');
        $script = [[200, json_encode(['status' => 'ok', 'token' => $token, 'license' => ['plan' => 'pro']]), '']];
        $GLOBALS['CONFIG']['SystemURL'] = 'https://billing.acme.test/whmcs/';
        $calls = [];
        expect(LicenseGuard::activate($client)['ok'] === true && Capsule::$tables['tblsahdevcli_settings'][0]['cloud_license_token'] === $token, 'valid token stored');
        expect(json_decode($calls[0]['body'], true)['system_url'] === 'https://billing.acme.test/whmcs/', 'activate reports the WHMCS URL for the Cloud console');
        unset($GLOBALS['CONFIG']['SystemURL']);
    }

    // 8. Workspace > Sahdev Cloud page: permission, CSRF, save (secret write-only), mode gating, escaping.
    $page = function (array $post = null) {
        $_SERVER['REQUEST_METHOD'] = $post === null ? 'GET' : 'POST';
        $_POST = $post ?: [];
        $GLOBALS['checked_token'] = null;
        return \SahdevCloud\Lib\Cloud\CloudSettingsPage::render();
    };
    \SahdevCloud\Lib\PermissionService::$allowed = false;
    expect(strpos($page(), 'Settings permission required') !== false, 'page requires settings_manage');
    \SahdevCloud\Lib\PermissionService::$allowed = true;

    Capsule::$tables['tblsahdevcli_settings'] = [['id' => 1, 'processing_mode' => 'local']];
    $html = $page(['cloud_op' => 'save', 'cloud_base_url' => 'http://cloud.example.com', 'cloud_key_id' => 'sk_abc', 'cloud_secret' => 's3cret']);
    expect($GLOBALS['checked_token'] === 'WHMCS.admin.default' && strpos($html, 'https://') !== false, 'non-https Cloud URL refused (CSRF checked)');
    $page(['cloud_op' => 'save', 'cloud_base_url' => 'https://cloud.example.com/', 'cloud_key_id' => 'sk_abc', 'cloud_secret' => 's3cret', 'cloud_relay_hosts' => '192.168.1.20:1234']);
    $row = Capsule::$tables['tblsahdevcli_settings'][0];
    expect($row['cloud_base_url'] === 'https://cloud.example.com' && $row['cloud_key_secret_encrypted'] === encrypt('s3cret'), 'saved; secret stored encrypted');
    $html = $page(['cloud_op' => 'save', 'cloud_base_url' => 'https://cloud.example.com', 'cloud_key_id' => 'sk_abc', 'cloud_secret' => '']);
    expect(Capsule::$tables['tblsahdevcli_settings'][0]['cloud_key_secret_encrypted'] === encrypt('s3cret'), 'empty secret keeps the stored one');
    expect(strpos($html, 's3cret') === false && strpos($html, encrypt('s3cret')) === false, 'secret never rendered');
    $html = $page();
    expect(strpos($html, 'value="local"') === false && strpos($html, 'Activate your license below to turn AI on') !== false, 'no local mode: AI is off until the license is active');
    Capsule::$tables['tblsahdevcli_settings'][0]['cloud_last_error'] = '<script>alert(1)</script>';
    expect(strpos($page(), '<script>alert(1)</script>') === false, 'stored values are escaped');

    // 9. CloudSync: per-item push of what a page save changed, pull after the first full push.
    $kb = sys_get_temp_dir() . '/sahdev_kb_' . bin2hex(random_bytes(4));
    mkdir($kb);
    $reset = function () use (&$calls, &$script) { $calls = []; $script = array_fill(0, 40, [200, '{"status":"success"}', '']); };
    $sent = function () use (&$calls) { return array_map(function ($c) { return $c['method'] . ' ' . substr(parse_url($c['url'], PHP_URL_PATH), 8); }, $calls); };
    Capsule::$tables = [
        'tblsahdevcli_settings' => [['id' => 1, 'processing_mode' => 'cloud', 'primary_provider_id' => 1, 'fallback_provider_id' => 0, 'task_provider_map' => '']],
        'tblsahdevcli_prompt_templates' => [
            ['id' => 1, 'prompt_key' => 'system_default', 'content' => 'Persona v5', 'default_content' => 'Persona v5'],
            ['id' => 2, 'prompt_key' => 'summarizer', 'content' => 'Custom summary', 'default_content' => 'Default summary'],
            ['id' => 3, 'prompt_key' => 'diagnostic_planner', 'content' => 'Local diag', 'default_content' => 'Local diag'],
        ],
        'tblsahdevcli_intents' => [
            ['id' => 1, 'intent_key' => 'GUIDE', 'label' => 'Guide', 'directive' => 'g', 'is_active' => 1, 'sort_order' => 50],
            ['id' => 2, 'intent_key' => 'DUPLICATE', 'label' => 'Dup', 'directive' => 'd', 'is_active' => 1, 'sort_order' => 70],
        ],
        'tblsahdevcli_providers' => [['id' => 1, 'name' => 'OpenRouter', 'provider_type' => 'openrouter', 'api_url' => 'https://openrouter.ai/api/v1/chat/completions', 'api_key' => encrypt('or-key'), 'model_name' => 'gpt-x', 'is_active' => 1]],
    ];
    $sync = new \SahdevCloud\Lib\Cloud\CloudSync($client, $kb);
    $kinds = ['prompts', 'intents', 'runbooks', 'providers'];

    // A page save that edits one intent, adds one, deletes one, edits a prompt, resets a prompt, adds a runbook.
    $reset();
    $before = $sync->snapshot($kinds);
    Capsule::table('tblsahdevcli_intents')->where('intent_key', 'GUIDE')->update(['label' => 'Guide v2']);
    Capsule::table('tblsahdevcli_intents')->insert(['intent_key' => 'REFUND', 'label' => 'Refund', 'directive' => 'r', 'is_active' => 1, 'sort_order' => 5]);
    Capsule::table('tblsahdevcli_intents')->where('intent_key', 'DUPLICATE')->delete();
    Capsule::table('tblsahdevcli_prompt_templates')->where('prompt_key', 'system_default')->update(['content' => 'Acme persona']);
    Capsule::table('tblsahdevcli_prompt_templates')->where('prompt_key', 'summarizer')->update(['content' => 'Default summary']);
    file_put_contents("{$kb}/refund.txt", 'Refunds within 30 days.');
    $sync->pushChanges($before, $kinds);
    $paths = $sent();
    sort($paths);
    expect($paths === ['DELETE intents/DUPLICATE', 'PUT intents/GUIDE', 'PUT intents/REFUND', 'PUT prompts/summarizer', 'PUT prompts/system_default', 'PUT runbooks/refund.txt'], 'only changed items pushed: ' . json_encode($paths));
    $bodies = [];
    foreach ($calls as $c) { $bodies[$c['method'] . ' ' . substr(parse_url($c['url'], PHP_URL_PATH), 8)] = json_decode((string) $c['body'], true); }
    expect($bodies['PUT prompts/summarizer'] === ['content' => ''] && $bodies['PUT prompts/system_default'] === ['content' => 'Acme persona'], 'a prompt equal to its default is sent as a reset');
    expect($bodies['PUT runbooks/refund.txt'] === ['content' => 'Refunds within 30 days.'] && $sync->errors() === [], 'runbook pushed, no errors');

    // Providers and routing: key sent only when it changed; unsupported types reported; routes follow settings.
    $reset();
    $before = $sync->snapshot(['providers']);
    Capsule::table('tblsahdevcli_providers')->insert(['id' => 2, 'name' => 'Office LM', 'provider_type' => 'lmstudio', 'api_url' => 'http://192.168.1.20:1234', 'api_key' => null, 'model_name' => '', 'is_active' => 1]);
    Capsule::table('tblsahdevcli_providers')->where('id', 1)->update(['model_name' => 'gpt-y']);
    Capsule::table('tblsahdevcli_settings')->update(['task_provider_map' => json_encode(['summarizer' => 2, 'rewrite_reply' => 99])]);
    $sync->pushChanges($before, ['providers']);
    foreach ($calls as $c) { $bodies[$c['method'] . ' ' . substr(parse_url($c['url'], PHP_URL_PATH), 8)] = json_decode((string) $c['body'], true); }
    expect(!isset($bodies['PUT providers/1']['api_key']) && $bodies['PUT providers/1']['model'] === 'gpt-y', 'unchanged key is not re-sent');
    expect($bodies['PUT providers/2']['driver'] === 'lmstudio' && $bodies['PUT providers/2']['base_url'] === 'http://192.168.1.20:1234', 'LM Studio provider synced');
    expect($bodies['PUT routes'] == ['default' => ['primary' => 'provider:1', 'fallback' => null], 'tasks' => ['summarizer' => 'provider:2', 'rewrite_reply' => null]], 'routes from settings: ' . json_encode($bodies['PUT routes']));
    $reset();
    $before = $sync->snapshot(['providers']);
    Capsule::table('tblsahdevcli_providers')->insert(['id' => 3, 'name' => 'Claude direct', 'provider_type' => 'anthropic', 'api_url' => '', 'api_key' => null, 'model_name' => 'x', 'is_active' => 1]);
    $sync->pushChanges($before, ['providers']);
    expect(strpos(implode(' ', $sync->errors()), "'Claude direct' (anthropic) is not supported") !== false, 'unsupported provider type reported, not sent');

    // Full push sends the new key once and marks the install synced.
    $sync = new \SahdevCloud\Lib\Cloud\CloudSync($client, $kb);
    Capsule::table('tblsahdevcli_providers')->where('id', 3)->delete();
    $reset();
    expect($sync->pushAll() === true && !empty(Capsule::$tables['tblsahdevcli_settings'][0]['cloud_synced_at']), 'pushAll marks synced');
    $all = [];
    foreach ($calls as $c) { $all[$c['method'] . ' ' . substr(parse_url($c['url'], PHP_URL_PATH), 8)] = json_decode((string) $c['body'], true); }
    expect(($all['PUT providers/1']['api_key'] ?? null) === 'or-key', 'full push sends the decrypted key once');

    // Pull: Cloud wins for prompts (Cloud-managed keys only), intents and runbooks.
    file_put_contents("{$kb}/stale.txt", 'old');
    $library = ['status' => 'success', 'prompt_catalog' => [
            ['key' => 'system_default', 'label' => 'System Prompt (AI Persona)', 'description' => 'Persona', 'default' => 'Persona v5', 'content' => 'Persona v5'],
            ['key' => 'summarizer', 'label' => 'Ticket Summarizer Prompt', 'description' => 'Summary', 'default' => 'Default summary', 'content' => 'Portal summary'],
            ['key' => 'cron_insights', 'label' => 'Ticket Insights (Cron)', 'description' => 'Cron', 'default' => 'Cron default', 'content' => 'Cron default'],
        ],
        'intents' => [['key' => 'GUIDE', 'label' => 'Guide (portal)', 'directive' => 'g2', 'is_active' => true, 'sort_order' => 50], ['key' => 'ABUSE_REPORT', 'label' => 'Abuse', 'directive' => 'a', 'is_active' => false, 'sort_order' => 80]],
        'runbooks' => [['name' => 'refund.txt', 'content' => 'Refunds within 14 days.', 'is_active' => true], ['name' => '../evil.txt', 'content' => 'x', 'is_active' => true]]];
    $calls = [];
    $script = [[200, json_encode($library), '']];
    $sync = new \SahdevCloud\Lib\Cloud\CloudSync($client, $kb);
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $html = $sync->aroundPage(['prompts', 'intents', 'runbooks'], function () { return '<p>page</p>'; });
    $prompts = array_column(Capsule::$tables['tblsahdevcli_prompt_templates'], 'content', 'prompt_key');
    $intentRows = array_column(Capsule::$tables['tblsahdevcli_intents'], null, 'intent_key');
    expect($html === '<p>page</p>' && count($calls) === 1 && $calls[0]['method'] === 'GET', 'a page view pulls once');
    $cronRow = array_column(Capsule::$tables['tblsahdevcli_prompt_templates'], null, 'prompt_key')['cron_insights'] ?? [];
    expect(($cronRow['label'] ?? '') === 'Ticket Insights (Cron)' && ($cronRow['default_content'] ?? '') === 'Cron default', 'a prompt only Cloud has is created from its catalog');
    unset($prompts['cron_insights']);
    expect($prompts === ['system_default' => 'Persona v5', 'summarizer' => 'Portal summary', 'diagnostic_planner' => 'Local diag'], 'prompts: override applied, reset to default, local-only key untouched: ' . json_encode($prompts));
    expect(array_keys($intentRows) === ['GUIDE', 'ABUSE_REPORT'] && $intentRows['GUIDE']['label'] === 'Guide (portal)' && (int) $intentRows['ABUSE_REPORT']['is_active'] === 0, 'intents mirror Cloud');
    expect(file_get_contents("{$kb}/refund.txt") === 'Refunds within 14 days.' && !is_file("{$kb}/stale.txt") && !is_file(dirname($kb) . '/evil.txt'), 'runbooks mirrored; unsafe names ignored');

    // A failing Cloud never blocks the page; it adds a notice.
    $script = [[0, '', 'timeout'], [0, '', 'timeout']];
    $html = (new \SahdevCloud\Lib\Cloud\CloudSync($client, $kb))->aroundPage(['intents'], function () { return '<p>page</p>'; });
    expect(strpos($html, 'Sahdev Cloud sync:') !== false && substr($html, -11) === '<p>page</p>', 'sync failure shown, page still rendered');
    array_map('unlink', glob("{$kb}/*.txt") ?: []);
    rmdir($kb);

    // 10. Header banner, from the stored token. Not connected: AI is off.
    expect(strpos(\SahdevCloud\Lib\Cloud\CloudBanner::render((object) []), 'AI features are off') !== false, 'not connected: banner');
    if (function_exists('sodium_crypto_sign_keypair')) {
        $cloudSettings = function (array $p) use ($sign, $payload) { return (object) ['cloud_key_id' => 'sk_test', 'cloud_key_secret_encrypted' => encrypt('s'), 'cloud_base_url' => 'https://cloud.test', 'cloud_instance_id' => 'whmcs-abc', 'cloud_license_token' => $sign($p + $payload)]; };
        expect(\SahdevCloud\Lib\Cloud\CloudBanner::render($cloudSettings(['credit_balance' => 50])) === '', 'healthy: no banner');
        $html = \SahdevCloud\Lib\Cloud\CloudBanner::render($cloudSettings(['credit_balance' => 0.096]));
        expect(strpos($html, 'almost used up') !== false && strpos($html, 'Only USD 0.10 left') !== false && strpos($html, 'is-danger') !== false, 'under $1 is red, not used up');
        expect(strpos($html, 'Remind me later') === false, 'a red banner cannot be snoozed');
        expect(strpos($html, '<button type="button" class="sdv-cb-btn" data-sdv-cb-check>Check now</button>') !== false && strpos($html, 'data-sdv-cb-token="') !== false, 'a balance banner offers Check now, with the CSRF token');
        expect(strpos(\SahdevCloud\Lib\Cloud\CloudBanner::render($cloudSettings(['credit_balance' => 50, 'exp' => time() - 5])), 'Check now') === false, 'a license banner has no Check now');
        $html = \SahdevCloud\Lib\Cloud\CloudBanner::render($cloudSettings(['credit_balance' => 2, 'currency' => 'INR', 'balance' => 167]));
        expect(strpos($html, 'running low') !== false && strpos($html, 'INR 167.00 left') !== false, 'low balance shown in the workspace currency');
        expect(strpos($html, 'is-warning') !== false && strpos($html, 'Remind me later') !== false && strpos($html, 'data-sdv-cb-hours="24"') !== false, 'a yellow banner offers Remind me later');
        expect(strpos(\SahdevCloud\Lib\Cloud\CloudBanner::render($cloudSettings(['credit_balance' => 0])), 'used up') !== false, 'credits used up');
        expect(strpos(\SahdevCloud\Lib\Cloud\CloudBanner::render($cloudSettings(['credit_balance' => 1.2])), 'USD 1.20 left') !== false, 'credits low');
        expect(strpos(\SahdevCloud\Lib\Cloud\CloudBanner::render($cloudSettings(['credit_balance' => 4.99])), 'running low') !== false, 'yellow up to $5');
        expect(\SahdevCloud\Lib\Cloud\CloudBanner::render($cloudSettings(['credit_balance' => 5])) === '', '$5 and over: no banner');
        // Snoozed: yellow hides until the time passes; red always shows.
        expect(\SahdevCloud\Lib\Cloud\CloudBanner::render($cloudSettings(['credit_balance' => 1.2]), null, time() + 3600) === '', 'snoozed: no yellow banner');
        expect(strpos(\SahdevCloud\Lib\Cloud\CloudBanner::render($cloudSettings(['credit_balance' => 1.2]), null, time() - 1), 'running low') !== false, 'snooze over: yellow banner back');
        expect(strpos(\SahdevCloud\Lib\Cloud\CloudBanner::render($cloudSettings(['credit_balance' => 0.5]), null, time() + 3600), 'almost used up') !== false, 'snooze never hides red');
        expect(strpos(\SahdevCloud\Lib\Cloud\CloudBanner::render($cloudSettings(['credit_balance' => 0]), null, time() + 3600), 'used up') !== false, 'snooze never hides used up');
        expect(\SahdevCloud\Lib\Cloud\CloudBanner::snooze(0, 4) === 0 && \SahdevCloud\Lib\Cloud\CloudBanner::snooze(7, 5) === 0 && \SahdevCloud\Lib\Cloud\CloudBanner::snooze(7, -24) === 0, 'snooze refuses no admin and hours outside the menu');
        expect(strpos(\SahdevCloud\Lib\Cloud\CloudBanner::render($cloudSettings(['exp' => time() - 5])), 'license is not active') !== false, 'expired token');
        $s = $cloudSettings(['credit_balance' => 50]);
        $s->cloud_last_error = '<b>boom</b>';
        expect(strpos(\SahdevCloud\Lib\Cloud\CloudBanner::render($s), '&lt;b&gt;boom') !== false, 'banner escapes the stored error');
        expect(\SahdevCloud\Lib\Cloud\CloudBanner::render($s, null, time() + 3600) === '', 'a failed check can be snoozed');
        // A newer signed release named by the last heartbeat: an update prompt like Add funds, under any problem banner.
        Capsule::$tables['tbladdonmodules'] = [['module' => 'sahdevcloud', 'setting' => 'version', 'value' => '6.9.2']];
        $s = $cloudSettings(['credit_balance' => 50]);
        $s->cloud_latest_release = json_encode(['connector' => ['version' => '99.0.0']]);
        $html = \SahdevCloud\Lib\Cloud\CloudBanner::render($s);
        expect(strpos($html, 'Sahdev Connector 99.0.0 is ready') !== false && strpos($html, '#sahdev-updates') !== false, 'newer release: update prompt links to the Updates card');
        expect(strpos($html, 'data-sdv-cb-kind="update"') !== false && strpos($html, 'Remind me later') !== false, 'the update prompt can be snoozed on its own');
        if (\SahdevCloud\Lib\Cloud\ConnectorUpdater::byHand() === null) {
            expect(strpos($html, '<form method="post" action="addonmodules.php?module=sahdevcloud&amp;action=sahdev_cloud#sahdev-updates" class="sdv-cb-form" data-sdv-cb-confirm="Update the Sahdev Connector to 99.0.0 now?') !== false
                && strpos($html, 'name="token"') !== false && strpos($html, '>Update now</button>') !== false && strpos($html, 'name="cloud_op" value="update_run"') !== false, 'Update now posts update_run with the CSRF token and asks first');
        } else {
            expect(strpos($html, '>How to update</a>') !== false && strpos($html, 'update_run') === false, 'a server that cannot update itself gets How to update, never a button that would fail');
        }
        expect(\SahdevCloud\Lib\Cloud\CloudBanner::updateNotice($s, null, time() + 3600) === '' && \SahdevCloud\Lib\Cloud\CloudBanner::updateNotice($s, null, time() - 1) !== '', 'a snoozed update prompt hides until the time passes');
        $s->cloud_latest_release = json_encode(['connector' => ['version' => '0.0.1']]);
        expect(\SahdevCloud\Lib\Cloud\CloudBanner::render($s) === '', 'older release: no notice');
        // Cloud's copy lags a release by minutes; an install already newer (git pull) is shown as the latest, never the older copy.
        $u = \SahdevCloud\Lib\Cloud\ConnectorUpdater::check($s);
        expect($u['latest'] === ['version' => $u['installed']] && $u['installed'] !== '' && !$u['available'], 'installed newer than Cloud\'s copy: latest = installed, up to date');
        $s->cloud_latest_release = json_encode(['connector' => ['version' => '99.0.0', 'notes' => 'n']]);
        $u = \SahdevCloud\Lib\Cloud\ConnectorUpdater::check($s);
        expect($u['latest']['version'] === '99.0.0' && $u['latest']['notes'] === 'n' && $u['available'], 'newer copy on Cloud: shown as is, update available');
        $s = $cloudSettings(['credit_balance' => 0]);
        $s->cloud_latest_release = json_encode(['connector' => ['version' => '99.0.0']]);
        $html = \SahdevCloud\Lib\Cloud\CloudBanner::render($s);
        expect(strpos($html, 'used up') !== false && strpos($html, 'is ready') > strpos($html, 'used up'), 'a problem banner and, under it, the update prompt');
        $s = $cloudSettings(['credit_balance' => 3]);
        $s->cloud_latest_release = json_encode(['connector' => ['version' => '99.0.0']]);
        $html = \SahdevCloud\Lib\Cloud\CloudBanner::render($s, null, time() + 3600);
        expect(strpos($html, 'is ready') !== false && strpos($html, 'running low') === false, 'a snoozed yellow banner leaves the update prompt');
        expect(strpos(\SahdevCloud\Lib\Cloud\CloudBanner::render($s), 'running low') < strpos(\SahdevCloud\Lib\Cloud\CloudBanner::render($s), 'is ready'), 'a yellow banner shows above the update prompt');
    }

    // Cron asks Cloud for the balance and new releases every hour (one heartbeat), every cron run while the balance is low.
    $kept = Capsule::$tables['tblsahdevcli_settings'] ?? []; // a failed heartbeat stores its error: put the fixture back after
    $calls = [];
    $script = [[503, '{}', ''], [503, '{}', ''], [503, '{}', '']];
    $fresh = (object) ['cloud_last_heartbeat' => date('Y-m-d H:i:s', time() - 600), 'cloud_latest_release' => json_encode(['checked_at' => date('Y-m-d H:i:s', time() - 20000)])];
    expect(!\SahdevCloud\Lib\Cloud\ConnectorUpdater::refreshIfDue($client, $fresh) && $calls === [], 'a heartbeat 10 minutes ago: no release check');
    $stale = (object) ['cloud_last_heartbeat' => date('Y-m-d H:i:s', time() - 20000), 'cloud_latest_release' => json_encode(['checked_at' => date('Y-m-d H:i:s', time() - 20000)])];
    expect(\SahdevCloud\Lib\Cloud\ConnectorUpdater::refreshIfDue($client, $stale) && count($calls) === 1 && strpos($calls[0]['url'], 'license/heartbeat') !== false, 'over an hour: one heartbeat, and a failed one never throws');
    expect(\SahdevCloud\Lib\Cloud\ConnectorUpdater::refreshIfDue($client, (object) []) && count($calls) === 2, 'never checked: asks');
    if (function_exists('sodium_crypto_sign_keypair')) {
        // Funds added in Sahdev Cloud clear the banner at the next cron run, not hours later.
        $low = $cloudSettings(['credit_balance' => 1.59]);
        $low->cloud_last_heartbeat = date('Y-m-d H:i:s', time() - 300);
        expect(\SahdevCloud\Lib\Cloud\ConnectorUpdater::refreshIfDue($client, $low) && count($calls) === 3, 'low balance, last check 5 min ago: asks again');
        $low->cloud_last_heartbeat = date('Y-m-d H:i:s', time() - 120);
        expect(!\SahdevCloud\Lib\Cloud\ConnectorUpdater::refreshIfDue($client, $low) && count($calls) === 3, 'low balance, last check 2 min ago: waits for the next run');
        $ok = $cloudSettings(['credit_balance' => 50]);
        $ok->cloud_last_heartbeat = date('Y-m-d H:i:s', time() - 300);
        expect(!\SahdevCloud\Lib\Cloud\ConnectorUpdater::refreshIfDue($client, $ok) && count($calls) === 3, 'enough balance: hourly');
        expect(\SahdevCloud\Lib\Cloud\CloudBanner::balance($low) === 1.59 && \SahdevCloud\Lib\Cloud\CloudBanner::balance((object) []) === null, 'balance() reads the stored token');

        // Check now: a click within RECHECK_SECONDS of the last answer shows that answer without asking Cloud again.
        $row = (array) $cloudSettings(['credit_balance' => 1.59]);
        $row['cloud_last_heartbeat'] = date('Y-m-d H:i:s', time() - 5);
        Capsule::$tables['tblsahdevcli_settings'] = [$row];
        $r = \SahdevCloud\Lib\Cloud\CloudBanner::checkNow();
        expect($r['ok'] && strpos($r['html'], 'running low') !== false && strpos($r['html'], 'Check now') !== false && strpos($r['html'], 'is ready') === false && count($calls) === 3, 'Check now: the balance banner alone, no second call within 15 s');
        $row = (array) $cloudSettings(['credit_balance' => 50]);
        $row['cloud_last_heartbeat'] = date('Y-m-d H:i:s', time() - 5);
        Capsule::$tables['tblsahdevcli_settings'] = [$row];
        $r = \SahdevCloud\Lib\Cloud\CloudBanner::checkNow();
        expect($r['ok'] && $r['html'] === '', 'Check now after funds were added: no banner');
        Capsule::$tables['tblsahdevcli_settings'] = [];
        expect(!\SahdevCloud\Lib\Cloud\CloudBanner::checkNow()['ok'], 'Check now without a connection: refused');
    }
    Capsule::$tables['tblsahdevcli_settings'] = $kept;

    // 11. Phase 4 calls: the Copilot round adapter, live chat, suggest, planner, ToolsAPI proxy.
    $calls = [];
    $script = array_fill(0, 10, [200, json_encode(['status' => 'success', 'content' => 'ok', 'tool_calls' => [['id' => 'c1']], 'tokens_details' => ['input' => 5, 'output' => 2],
        'reply' => 'r', 'text' => ' t ', 'checks' => [], 'raw' => ['tools' => []], 'result' => ['status' => 'ok', 'http_status' => 200, 'body' => '{}']]), '']);
    $p4 = new CloudProvider($client, ['max_tokens' => 2048, 'temperature' => 0.7, 'timeout' => 60]);
    $co = $p4->copilot(['id' => 7, 'name' => 'jane'], ['ticket_id' => 42, 'client_id' => ['nested'], 'evil' => 'x'], 'provider:3');
    $r1 = $co->generateChat([['role' => 'system', 'content' => 'LOCAL PROMPT'], ['role' => 'user', 'content' => 'hi']], [['type' => 'function']], ['model_name' => 'm', 'temperature' => 0.7, 'max_tokens' => 99, 'api_key' => 'leak']);
    $co->generateChat([['role' => 'user', 'content' => 'hi']], [], []);
    $b1 = json_decode($calls[0]['body'], true);
    expect($b1['messages'] === [['role' => 'user', 'content' => 'hi']], 'the local system prompt never leaves: ' . json_encode($b1['messages']));
    expect($b1['admin'] === ['id' => 7, 'name' => 'jane'] && $b1['page_context'] === ['ticket_id' => '42'] && $b1['route_override'] === 'provider:3', 'Copilot body: admin, scalar page context only, provider route');
    expect($b1['round'] === 0 && json_decode($calls[1]['body'], true)['round'] === 1, 'rounds are counted for Cloud (no tools on round 5)');
    expect(!isset($b1['settings']['api_key']) && $b1['settings']['max_tokens'] === 99 && $b1['settings']['model_name'] === 'm', 'only model settings are sent');
    expect($b1['rounds'] === 'cloud' && $co->maxRounds() === 6, '6.9.90: asks Cloud to set the rounds; 6 while an older Cloud says nothing');
    // 6.9.90: a Cloud with AI limits answers max_rounds; the real round then goes to it, past 5.
    $kept4 = $script;
    $script = array_fill(0, 12, [200, json_encode(['status' => 'success', 'content' => '', 'tool_calls' => [['id' => 'c']], 'max_rounds' => 10]), '']);
    $callsBefore = count($calls);
    $co10 = $p4->copilot(['id' => 7, 'name' => 'jane'], [], null);
    for ($i = 0; $i < 8; $i++) {
        $co10->generateChat([['role' => 'user', 'content' => 'x']], [], []);
    }
    $sentRounds = array_map(function ($c) { return json_decode($c["body"], true)["round"]; }, array_slice($calls, $callsBefore));
    expect($co10->maxRounds() === 10 && $sentRounds === [0, 1, 2, 3, 4, 5, 6, 7], "Cloud set 10 rounds: rounds are sent as they are " . json_encode($sentRounds));
    $script = $kept4;
    $calls = array_slice($calls, 0, $callsBefore); // the checks below count the calls before this block
    expect($r1 === ['content' => 'ok', 'tool_calls' => [['id' => 'c1']]] && $co->getLastTokenDetails() === ['input' => 5, 'output' => 2], 'adapter returns the v5 generateChat shape');
    $p4->chatReply(['messages' => [], 'intent' => []]);
    expect($p4->suggest(['style' => 'console']) === ' t ', 'suggest returns the Cloud text');
    $p4->plan(['request' => 'x'], 4);
    $p4->tools('POST', '/dns/batch', [], 3000, 9);
    $p4->tools('GET', '/dns/a.test?type=A', null, 3000, 1);
    $paths = array_map(function ($c) { return substr(parse_url($c['url'], PHP_URL_PATH), 8); }, $calls);
    expect(array_slice($paths, 2) === ['chat/reply', 'chat/suggest', 'diagnostics/plan', 'tools/execute', 'tools/execute'], 'Phase 4 endpoints: ' . json_encode($paths));
    $hits = [];
    $answer = [0, '', 'timed out'];
    $diag = new CloudProvider(new CloudClient('https://cloud.test', 'sk_1', 'secret', 'acme.test', 'inst', [], function ($m, $url) use (&$hits, &$answer) { $hits[] = $url; return $answer; }), []);
    $code = null;
    try { $diag->diagnose(['channel' => 'tickets'], 20); } catch (\Exception $e) { $code = $e->getCode(); }
    expect($code === 0 && count($hits) === 1, 'a diagnostics call that got no answer is not repeated');
    $answer = [404, '{}', ''];
    try { $diag->triage(['channel' => 'tickets']); } catch (\Exception $e) { $code = $e->getCode(); }
    expect($code === 404 && substr($hits[1], -18) === 'diagnostics/triage', 'the error carries the HTTP status: ' . json_encode([$code, $hits]));
    $post = json_decode($calls[5]['body']);
    $get = json_decode($calls[6]['body'], true);
    expect($post->body == new \stdClass() && $post->retries === 3 && $post->timeout_ms === 3000, 'POST tools: body is a JSON object, retries clamped');
    expect(!array_key_exists('body', $get) && $get['path'] === '/dns/a.test?type=A' && $get['retries'] === 1, 'GET tools: no body, path with query');

    // 12. CloudSync: client-chat prompts use the same Cloud prompt keys, from their own table.
    Capsule::$tables['tblsahdevcli_settings'][0]['cloud_synced_at'] = '2026-11-30 00:00:00';
    Capsule::$tables['tblsahdevcli_client_chat_prompts'] = [
        ['id' => 1, 'prompt_key' => 'chat_persona', 'content' => 'Persona', 'default_content' => 'Persona'],
        ['id' => 2, 'prompt_key' => 'chat_guardrails', 'content' => 'Local G', 'default_content' => 'G'],
    ];
    $reset();
    $sync = new \SahdevCloud\Lib\Cloud\CloudSync($client, sys_get_temp_dir());
    $before = $sync->snapshot(['chat_prompts']);
    Capsule::table('tblsahdevcli_client_chat_prompts')->where('prompt_key', 'chat_persona')->update(['content' => 'Acme persona']);
    $sync->pushChanges($before, ['chat_prompts']);
    expect($sent() === ['PUT prompts/chat_persona'] && json_decode($calls[0]['body'], true)['content'] === 'Acme persona', 'a changed chat prompt is pushed: ' . json_encode($sent()));
    $calls = [];
    $script = [[200, json_encode(['status' => 'success', 'prompt_catalog' => [
        ['key' => 'chat_persona', 'label' => 'Persona', 'description' => '', 'default' => 'Persona', 'content' => 'Portal persona'],
        ['key' => 'chat_guardrails', 'label' => 'Guardrails', 'description' => '', 'default' => 'G', 'content' => 'G'],
    ], 'intents' => [], 'runbooks' => []]), '']];
    $_SERVER['REQUEST_METHOD'] = 'GET';
    (new \SahdevCloud\Lib\Cloud\CloudSync($client, sys_get_temp_dir()))->aroundPage(['chat_prompts'], function () { return ''; });
    $chat = array_column(Capsule::$tables['tblsahdevcli_client_chat_prompts'], 'content', 'prompt_key');
    expect($chat === ['chat_persona' => 'Portal persona', 'chat_guardrails' => 'G'], 'pull: Cloud override applied, no override = the default: ' . json_encode($chat));

    // Providers and task routes come from Cloud: matched on the WHMCS id, keys left alone, gone = off.
    Capsule::$tables['tblsahdevcli_providers'] = [
        ['id' => 1, 'name' => 'Old name', 'provider_type' => 'google', 'model_name' => 'm0', 'api_key' => 'enc:kept', 'api_url' => '', 'is_active' => 1],
        ['id' => 5, 'name' => 'Gone from Cloud', 'provider_type' => 'openrouter', 'model_name' => 'x', 'api_key' => '', 'api_url' => '', 'is_active' => 1],
    ];
    Capsule::$tables['tblsahdevcli_settings'][0]['primary_provider_id'] = 5;
    $calls = [];
    $script = [[200, json_encode(['status' => 'success', 'intents' => [], 'runbooks' => [],
        'providers' => [['external_id' => '1', 'name' => 'Gemini', 'driver' => 'google', 'model' => 'm1', 'active' => true], ['external_id' => '9', 'name' => 'New on Cloud', 'driver' => 'openrouter', 'model' => 'gpt', 'base_url' => null, 'active' => true]],
        'routes' => ['default' => ['primary' => 'provider:9', 'fallback' => 'provider:1'], 'summarizer' => ['primary' => 'provider:1', 'fallback' => null]]]), '']];
    (new \SahdevCloud\Lib\Cloud\CloudSync($client, sys_get_temp_dir()))->aroundPage(['providers'], function () { return ''; });
    $prov = array_column(Capsule::$tables['tblsahdevcli_providers'], null, 'id');
    $st = Capsule::$tables['tblsahdevcli_settings'][0];
    expect($prov[1]['name'] === 'Gemini' && $prov[1]['model_name'] === 'm1' && $prov[1]['api_key'] === 'enc:kept', 'providers: Cloud name and model, stored key untouched');
    expect(isset($prov[9]) && $prov[9]['provider_type'] === 'openrouter' && $prov[9]['api_key'] === '' && (int) $prov[5]['is_active'] === 0, 'providers: new Cloud provider added, one Cloud no longer has switched off');
    expect((int) $st['primary_provider_id'] === 9 && (int) $st['fallback_provider_id'] === 1 && json_decode($st['task_provider_map'], true) === ['summarizer' => 1], 'routes: Cloud default and task routes fill the form');

    // 13. Phase 5: push relay, model catalogue, app download URL.
    $calls = [];
    $script = [
        [200, json_encode(['status' => 'success', 'sent' => false, 'unregistered' => true, 'http_status' => 404, 'error' => 'gone']), ''],
        [200, json_encode(['status' => 'success', 'models' => ['a/b' => ['id' => 'a/b', 'cost_in' => 1]], 'count' => 1]), ''],
        [503, json_encode(['status' => 'error', 'code' => 'push_unavailable', 'message' => 'Push notifications through Sahdev Cloud are not configured.']), ''],
    ];
    $p5 = new CloudProvider($client, ['cloud_base_url' => 'https://cloud.test/', 'max_tokens' => 1]);
    $pr = $p5->push(['device_token' => 'd', 'title' => 't', 'data' => (object) ['k' => 'v']]);
    $pb = json_decode($calls[0]['body'], true);
    expect($calls[0]['method'] === 'POST' && substr(parse_url($calls[0]['url'], PHP_URL_PATH), 8) === 'push/send' && !isset($pb['settings']) && $pb['data'] === ['k' => 'v'], 'push/send body is the message only: ' . $calls[0]['body']);
    expect($pr['unregistered'] === true, 'push result returned for pruning');
    expect($p5->models() === ['a/b' => ['id' => 'a/b', 'cost_in' => 1]] && $calls[1]['method'] === 'GET' && substr(parse_url($calls[1]['url'], PHP_URL_PATH), 8) === 'providers/models', 'providers/models returns the v5 model map');
    $err = '';
    try { $p5->push(['validate_only' => true]); } catch (\Exception $e) { $err = $e->getMessage(); }
    expect(strpos($err, 'not configured') !== false, 'Cloud push errors become the staff message: ' . $err);
    expect($p5->appUrl() === 'https://cloud.test/app/android', 'vendor app URL');

    // 14. Phase 7: the v5 → v6 import is a repeatable full push with a stored report; the Cloud edition.
    Capsule::$tables = [
        'tblsahdevcli_settings' => [['id' => 1, 'processing_mode' => 'local', 'primary_provider_id' => 1, 'fallback_provider_id' => 0, 'task_provider_map' => '']],
        'tblsahdevcli_prompt_templates' => [
            ['id' => 1, 'prompt_key' => 'system_default', 'content' => 'Acme persona', 'default_content' => 'Persona v5'],
            ['id' => 2, 'prompt_key' => 'summarizer', 'content' => 'Default summary', 'default_content' => 'Default summary'],
        ],
        'tblsahdevcli_intents' => [['id' => 1, 'intent_key' => 'GUIDE', 'label' => 'Guide', 'directive' => 'g', 'is_active' => 1, 'sort_order' => 50]],
        'tblsahdevcli_providers' => [['id' => 1, 'name' => 'OpenRouter', 'provider_type' => 'openrouter', 'api_url' => '', 'api_key' => encrypt('or-key'), 'model_name' => 'gpt-x', 'is_active' => 1]],
    ];
    $kb = sys_get_temp_dir() . '/sahdev_kb_' . bin2hex(random_bytes(4));
    mkdir($kb);
    $runs = [];
    foreach ([1, 2] as $n) {
        $reset();
        $report = \SahdevCloud\Lib\Cloud\CloudMigrator::run($client, new \SahdevCloud\Lib\Cloud\CloudSync($client, $kb));
        $runs[] = $sent();
    }
    rmdir($kb);
    expect($report['ok'] === true && $report['counts'] === ['prompts' => 1, 'chat_prompts' => 0, 'intents' => 1, 'runbooks' => 0, 'providers' => 1, 'settings' => 0], 'import report counts overrides, not defaults (provider picks go as routes): ' . json_encode($report['counts']));
    expect($runs[0] === $runs[1] && in_array('PUT providers/1', $runs[0], true) && in_array('PUT routes', $runs[0], true), 'a second import sends the same upserts (idempotent)');
    expect(\SahdevCloud\Lib\Cloud\CloudMigrator::report(Capsule::table('tblsahdevcli_settings')->first())['version'] === \SahdevCloud\Lib\Cloud\CloudMigrator::VERSION
        && Capsule::$tables['tblsahdevcli_prompt_templates'][0]['content'] === 'Acme persona', 'report stored; local rows untouched');


    // 15. Phase 8: settings belong to Cloud. Local-only keys never leave; encrypted columns travel as plain values.
    Capsule::$tables['tblsahdevcli_settings'] = [['id' => 1, 'processing_mode' => 'cloud', 'cloud_key_id' => 'sk_x', 'cloud_synced_at' => '2026-12-01 00:00:00',
        'tone_default' => 'Professional', 'temperature' => '0.70', 'autopilot_enabled' => 0, 'insights_cron_last_message' => 'ran',
        'tools_api_key_encrypted' => encrypt('tools-key'), 'custom_attachments_dir' => '/srv/att']];
    $sync = new \SahdevCloud\Lib\Cloud\CloudSync($client, sys_get_temp_dir());
    $snap = $sync->snapshot(['settings'])['settings'];
    expect(isset($snap['__routes']['copilot']), 'settings snapshot carries the provider picks as routes');
    unset($snap['__routes']);
    expect(array_keys($snap) === ['tone_default', 'temperature', 'autopilot_enabled', 'tools_api_key_encrypted'] && $snap['tools_api_key_encrypted'] === 'tools-key',
        'settings snapshot: no connection, path or cron-state keys; encrypted column as plain: ' . json_encode(array_keys($snap)));

    $reset();
    $before = $sync->snapshot(['settings']);
    Capsule::table('tblsahdevcli_settings')->update(['tone_default' => 'Friendly', 'insights_cron_last_message' => 'ran again']);
    $sync->pushChanges($before, ['settings']);
    expect($sent() === ['PUT settings'] && json_decode($calls[0]['body'], true) === ['settings' => ['tone_default' => 'Friendly']], 'a page save sends only the changed setting: ' . ($calls[0]['body'] ?? ''));

    // Pull: Cloud wins, by meaning ('0.70' = 0.7 is not rewritten), skipping local-only and unknown columns.
    $calls = [];
    $script = [[200, json_encode(['status' => 'success', 'settings' => ['tone_default' => 'Empathetic', 'temperature' => 0.7, 'autopilot_enabled' => true,
        'tools_api_key_encrypted' => 'new-tools-key', 'custom_attachments_dir' => '/evil', 'not_a_column' => 'x']]), '']];
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $sync->aroundPage(['settings'], function () { return ''; });
    $row = Capsule::$tables['tblsahdevcli_settings'][0];
    expect($row['tone_default'] === 'Empathetic' && $row['temperature'] === '0.70' && $row['autopilot_enabled'] === 1, 'pull: Cloud values applied, equal meaning left alone: ' . json_encode([$row['tone_default'], $row['temperature'], $row['autopilot_enabled']]));
    expect(decrypt($row['tools_api_key_encrypted']) === 'new-tools-key' && $row['custom_attachments_dir'] === '/srv/att' && !array_key_exists('not_a_column', $row), 'pull: encrypted again locally; local-only and unknown keys untouched');
    expect(\SahdevCloud\Lib\Cloud\CloudSync::sameSetting('1', true) && \SahdevCloud\Lib\Cloud\CloudSync::sameSetting(null, '') && !\SahdevCloud\Lib\Cloud\CloudSync::sameSetting('0', true)
        && \SahdevCloud\Lib\Cloud\CloudSync::sameSetting('2048', 2048) && !\SahdevCloud\Lib\Cloud\CloudSync::sameSetting('Friendly', 'friendly'), 'settings compare by meaning');

    // A save Cloud did not receive is sent again before Cloud's values are pulled; until then the local value stays.
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $calls = [];
    $script = array_fill(0, 2, [0, '', 'down']);
    $sync = new \SahdevCloud\Lib\Cloud\CloudSync($client, sys_get_temp_dir());
    $sync->aroundPage(['settings'], function () { Capsule::table('tblsahdevcli_settings')->update(['tone_default' => 'Strict']); return ''; });
    expect(Capsule::$tables['tblsahdevcli_settings'][0]['cloud_pending_settings'] === '["tone_default"]', 'a failed save is remembered');
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $calls = [];
    $script = [[503, '{"status":"error"}', ''], [200, json_encode(['status' => 'success']), '']];
    $sync->aroundPage(['settings'], function () { return ''; });
    expect($calls[0]['method'] === 'PUT' && Capsule::$tables['tblsahdevcli_settings'][0]['tone_default'] === 'Strict' && Capsule::$tables['tblsahdevcli_settings'][0]['cloud_pending_settings'] !== null, 'Cloud still down: the local value stays');
    $calls = [];
    $script = [[200, '{"status":"success"}', ''], [200, json_encode(['status' => 'success', 'settings' => ['tone_default' => 'Strict', 'autopilot_enabled' => false]]), ''], [200, '{"status":"success"}', '']];
    $sync->aroundPage(['settings'], function () { return ''; });
    expect(json_decode((string) $calls[0]['body'], true) === ['settings' => ['tone_default' => 'Strict']] && $calls[1]['method'] === 'GET' && Capsule::$tables['tblsahdevcli_settings'][0]['cloud_pending_settings'] === null
        && Capsule::$tables['tblsahdevcli_settings'][0]['autopilot_enabled'] === 0, 'sent first, then pulled, then forgotten');
    Capsule::$tables['tblsahdevcli_settings'][0]['cloud_pending_settings'] = '["tone_default"]';
    $calls = [];
    $script = [[422, '{"status":"error"}', ''], [200, json_encode(['status' => 'success', 'settings' => ['tone_default' => 'Friendly']]), ''], [200, '{"status":"success"}', '']];
    $sync->aroundPage(['settings'], function () { return ''; });
    expect(Capsule::$tables['tblsahdevcli_settings'][0]['tone_default'] === 'Friendly' && Capsule::$tables['tblsahdevcli_settings'][0]['cloud_pending_settings'] === null, 'a value Cloud refuses does not block the sync for ever');

    // The portal's status dropdowns: the list goes up when Cloud knows the key and its copy differs.
    require_once __DIR__ . '/../lib/AutopilotProcessor.php';
    Capsule::$tables['tblticketstatuses'] = [['id' => 1, 'title' => 'Open', 'showawaiting' => 1], ['id' => 2, 'title' => 'Answered', 'showawaiting' => 0], ['id' => 3, 'title' => 'Escalated', 'showawaiting' => 1]];
    $json = '{"autopilot_status_handover":{"Open":true,"Escalated":true},"autopilot_status_reply":{"Escalated":true}}';
    foreach ([[null, 1], [$json, 0]] as [$known, $puts]) {
        $calls = [];
        $script = [[200, json_encode(['status' => 'success', 'settings' => ['autopilot_ticket_statuses' => $known]]), ''], [200, '{"status":"success"}', ''], [200, '{"status":"success"}', '']];
        $sync->aroundPage(['settings'], function () { return ''; });
        $put = array_values(array_filter($calls, function ($c) { return $c['method'] === 'PUT' && substr($c['url'], -9) === '/settings'; }));
        expect(count($put) === $puts && (!$puts || json_decode((string) $put[0]['body'], true) === ['settings' => ['autopilot_ticket_statuses' => $json]]), 'ticket statuses sent only when they differ: ' . json_encode($put));
    }

    // 6.10.56: the AI assistant page's settings go up once; Cloud leaves them out until then.
    Capsule::$tables['tblsahdevcli_settings'][0] += ['client_ai_enabled' => 1, 'client_ai_chat_cents' => 50, 'client_ai_limits' => null];
    foreach ([[['client_ai_limits' => '{"cents":50}', 'client_ai_synced' => false], 1], [['client_ai_limits' => '{"cents":50}', 'client_ai_synced' => true, 'client_ai_enabled' => true], 0], [[], 0]] as [$cloud, $puts]) {
        $calls = [];
        $script = [[200, json_encode(['status' => 'success', 'settings' => $cloud]), ''], [200, '{"status":"success"}', ''], [200, '{"status":"success"}', '']];
        $sync->aroundPage(['settings'], function () { return ''; });
        $put = array_values(array_filter($calls, function ($c) { return $c['method'] === 'PUT' && substr($c['url'], -9) === '/settings'; }));
        expect(count($put) === $puts && (!$puts || json_decode((string) $put[0]['body'], true) === ['settings' => ['client_ai_enabled' => 1, 'client_ai_chat_cents' => 50, 'client_ai_synced' => 1]])
            && (int) Capsule::$tables['tblsahdevcli_settings'][0]['client_ai_enabled'] === 1, 'AI assistant settings sent once, never replaced by a default: ' . json_encode($put));
    }

    // Before the first import nothing is pulled, so Cloud defaults never overwrite a fresh install.
    Capsule::$tables['tblsahdevcli_settings'][0]['cloud_synced_at'] = null;
    $calls = [];
    $sync->aroundPage(['settings'], function () { return ''; });
    expect($calls === [], 'no pull before the first import');

    // 16. Phase 8.2: logs go to Cloud with full v5 detail (secrets masked), resumably, never twice.
    Capsule::$tables['tblsahdevcli_module_logs'] = [
        ['id' => 1, 'level' => 'info', 'source' => 'cron', 'message' => 'Insights run finished', 'ticket_id' => 0, 'created_at' => '2026-11-30 10:00:00'],
        ['id' => 2, 'level' => 'debug', 'source' => 'ai', 'message' => 'PROMPT: full ticket text, auth Bearer abcdefghijklmnopqrstuvwx', 'ticket_id' => 42, 'created_at' => '2026-11-30 10:01:00'],
    ];
    Capsule::$tables['tblsahdevcli_audit_trail'] = [['id' => 7, 'ticket_id' => 42, 'admin_id' => 3, 'action' => 'analyze', 'provider_used' => 'openrouter',
        'prompt' => 'FULL PROMPT', 'response' => 'FULL RESPONSE', 'tokens_used' => 812, 'created_at' => '2026-11-30 10:02:00']];
    Capsule::$tables['tblsahdevcli_tool_runs'] = [['id' => 3, 'ticket_id' => 42, 'method' => 'GET', 'path' => '/dns/a.test', 'status' => 'ok', 'http_status' => 200,
        'response_body' => 'RAW BODY', 'request_body_json' => '{"x":1,"api_key":"tk-live-123"}', 'error_message' => null, 'normalization_status' => 'ok']];
    Capsule::$tables['tblsahdevcli_ops_journal'] = [['id' => 5, 'admin_id' => 1, 'action_key' => 'client.update_email', 'target_entity_type' => 'client', 'target_entity_id' => 9,
        'description' => 'Update client email', 'parameters_json' => '{"email":"new@x.test","password":"hunter2"}', 'state_before_json' => '{"email":"old@x.test"}', 'risk_tier' => 2, 'status' => 'executed', 'executed_at' => '2026-11-30 10:03:00']];
    Capsule::$tables['tblsahdevcli_settings'][0]['cloud_log_cursors'] = null;
    $reset();
    $ship = (new \SahdevCloud\Lib\Cloud\CloudLogShipper($client))->ship();
    $bodies = array_map(function ($c) { return json_decode($c['body'], true); }, $calls);
    $bySource = array_column($bodies, 'rows', 'source');
    expect($sent() === ['POST logs', 'POST logs', 'POST logs', 'POST logs'] && array_keys($bySource) === ['module', 'audit', 'tool_run', 'copilot'], 'one batch per source with rows: ' . json_encode($sent()));
    expect(count($bySource['module']) === 2 && $bySource['module'][1]['message'] === 'PROMPT: full ticket text, auth Bearer [redacted]', 'debug module rows ship too, bearer tokens masked: ' . json_encode($bySource['module']));
    expect($bySource['audit'][0]['context'] === ['provider' => 'openrouter', 'tokens' => 812]
        && $bySource['audit'][0]['details']['prompt'] === 'FULL PROMPT' && $bySource['audit'][0]['details']['response'] === 'FULL RESPONSE', 'audit: full prompt and response: ' . json_encode($bySource['audit'][0]));
    $tool = $bySource['tool_run'][0]['details'];
    expect($tool['response_body'] === 'RAW BODY' && $tool['request_body_json'] === ['x' => 1, 'api_key' => '[redacted]'], 'tool run: bodies decoded, keys masked: ' . json_encode($tool));
    $op = $bySource['copilot'][0]['details'];
    expect($op['parameters_json'] === ['email' => 'new@x.test', 'password' => '[redacted]'] && $op['state_before_json'] === ['email' => 'old@x.test'], 'copilot: parameters and state, passwords masked: ' . json_encode($op));
    $all = json_encode($bodies);
    expect(strpos($all, 'hunter2') === false && strpos($all, 'tk-live-123') === false && strpos($all, 'abcdefghijklmnopqrstuvwx') === false, 'no secret leaves WHMCS');
    expect(\SahdevCloud\Lib\Cloud\CloudLogShipper::cursors() === ['module' => 2, 'audit' => 7, 'tool_run' => 3, 'copilot' => 5] && array_sum($ship['pending']) === 0, 'bookmarks saved, nothing pending');

    $calls = [];
    (new \SahdevCloud\Lib\Cloud\CloudLogShipper($client))->ship();
    expect($calls === [], 'a second run sends nothing new');
    Capsule::$tables['tblsahdevcli_audit_trail'][] = ['id' => 8, 'ticket_id' => 43, 'action' => 'rewrite', 'created_at' => '2026-11-30 11:00:00'];
    $calls = [];
    $script = [[503, '{"status":"error","code":"down","message":"Down"}', '']];
    $ship = (new \SahdevCloud\Lib\Cloud\CloudLogShipper($client))->ship();
    expect(\SahdevCloud\Lib\Cloud\CloudLogShipper::cursors()['audit'] === 7 && $ship['pending']['audit'] === 1 && $ship['errors'], 'a failed batch keeps its bookmark for the next run');

    // 17. Model library: Cloud models become picker rows; every task, incl. Copilot, live chat and planner, syncs both ways.
    Capsule::$tables['tblsahdevcli_providers'] = [['id' => 1, 'name' => 'Own OpenRouter', 'provider_type' => 'openrouter', 'model_name' => 'x', 'api_key' => '', 'api_url' => '', 'is_active' => 1, 'cloud_model_id' => null]];
    Capsule::$tables['tblsahdevcli_settings'] = [['id' => 1, 'processing_mode' => 'cloud', 'cloud_synced_at' => '2026-12-01 00:00:00', 'cloud_routes_synced_at' => null,
        'primary_provider_id' => 1, 'fallback_provider_id' => 0, 'task_provider_map' => '', 'copilot_primary_provider_id' => 1, 'copilot_fallback_provider_id' => 0,
        'client_chat_provider_id' => 0, 'client_chat_fallback_provider_id' => 0, 'diagnostic_policy_json' => json_encode(['planner_provider' => 0, 'planner_fallback' => 0])]];
    $lib = ['status' => 'success', 'intents' => [], 'runbooks' => [],
        'providers' => [['external_id' => '1', 'name' => 'Own OpenRouter', 'driver' => 'openrouter', 'model' => 'x', 'active' => true]],
        'models' => [['id' => 12, 'name' => 'Gemini Flash', 'model' => 'gemini-flash', 'context' => 1000000], ['id' => 13, 'name' => 'Gemini Pro', 'model' => 'gemini-pro', 'context' => 2000000]],
        'routes' => ['default' => ['primary' => 'platform_model:12', 'fallback' => null], 'client_chat' => ['primary' => 'platform_model:13', 'fallback' => 'provider:1']]];
    $calls = [];
    $script = [[200, json_encode($lib), ''], [200, '{"status":"success","routes":2}', '']];
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $sync = new \SahdevCloud\Lib\Cloud\CloudSync($client, sys_get_temp_dir());
    $sync->aroundPage(['providers'], function () { return ''; });
    $rows = array_column(Capsule::$tables['tblsahdevcli_providers'], null, 'cloud_model_id');
    $flash = (int) $rows[12]['id'];
    expect($rows[12]['name'] === 'Sahdev Cloud · Gemini Flash' && $rows[12]['provider_type'] === 'sahdev_cloud' && (int) $rows[13]['is_active'] === 1, 'library models are picker rows');
    $st = Capsule::$tables['tblsahdevcli_settings'][0];
    // First pull after the upgrade: this install's own Copilot pick stands and goes up; the default comes down.
    expect((int) $st['primary_provider_id'] === $flash && (int) $st['copilot_primary_provider_id'] === 1 && !empty($st['cloud_routes_synced_at']), 'first pull keeps local Copilot pick: ' . json_encode($st));
    $up = json_decode((string) end($calls)['body'], true);
    expect($up['default']['primary'] === 'platform_model:12' && $up['tasks']['copilot'] === ['primary' => 'provider:1', 'fallback' => null], 'and pushes the local picks as routes: ' . json_encode($up));
    expect(\SahdevCloud\Lib\Cloud\CloudSync::ref($flash) === 'platform_model:12' && \SahdevCloud\Lib\Cloud\CloudSync::ref(1) === 'provider:1' && \SahdevCloud\Lib\Cloud\CloudSync::ref(0) === null, 'per-request refs');

    // After that, Cloud wins: a portal pick for live chat and Copilot lands in the WHMCS pickers.
    $lib['routes']['copilot'] = ['primary' => 'platform_model:13', 'fallback' => null];
    $lib['models'] = [$lib['models'][1]];
    $calls = [];
    $script = [[200, json_encode($lib), '']];
    $sync->aroundPage(['providers'], function () { return ''; });
    $st = Capsule::$tables['tblsahdevcli_settings'][0];
    $pro = (int) array_column(Capsule::$tables['tblsahdevcli_providers'], null, 'cloud_model_id')[13]['id'];
    expect((int) $st['copilot_primary_provider_id'] === $pro && (int) $st['client_chat_provider_id'] === $pro && (int) $st['client_chat_fallback_provider_id'] === 1, 'Cloud routes fill Copilot and live chat: ' . json_encode($st));
    // A fresh install has never saved its diagnostic policy: Cloud's planner pick still lands.
    require_once __DIR__ . '/../lib/DiagnosticPolicy.php';
    Capsule::$tables['tblsahdevcli_settings'][0]['diagnostic_policy_json'] = null;
    $lib['routes']['planner'] = ['primary' => 'platform_model:13', 'fallback' => 'provider:1'];
    $script = [[200, json_encode($lib), '']];
    $sync->aroundPage(['providers'], function () { return ''; });
    $pol = \SahdevCloud\Lib\DiagnosticPolicy::normalize((array) json_decode((string) Capsule::$tables['tblsahdevcli_settings'][0]['diagnostic_policy_json'], true));
    expect($pol['planner_provider'] === $pro && $pol['planner_fallback'] === 1 && $pol['enabled'] === true, 'planner pick lands without a saved policy: ' . json_encode($pol));
    unset($lib['routes']['planner']);
    expect((int) array_column(Capsule::$tables['tblsahdevcli_providers'], null, 'cloud_model_id')[12]['is_active'] === 0 && (int) Capsule::$tables['tblsahdevcli_providers'][0]['is_active'] === 1, 'a model Cloud stops offering is switched off; WHMCS providers untouched');
    expect(!array_key_exists((string) $pro, $sync->snapshot(['providers'])['providers']), 'library rows are never pushed back as providers');

    // A WHMCS save on a settings page (live chat picker) goes up as routes, not as a setting.
    $calls = [];
    $script = array_fill(0, 5, [200, '{"status":"success"}', '']);
    $before = $sync->snapshot(['settings']);
    Capsule::table('tblsahdevcli_settings')->update(['client_chat_provider_id' => 1]);
    $sync->pushChanges($before, ['settings']);
    $bodies = array_map(function ($c) { return json_decode((string) $c['body'], true); }, $calls);
    expect(count($calls) === 1 && $bodies[0]['tasks']['client_chat']['primary'] === 'provider:1', 'live chat pick pushed as a route: ' . json_encode($bodies));

    // 18. Bridge: the pickers offer the Cloud library (own providers only with BYOK); the AI Models page saves routes.
    require_once __DIR__ . '/../lib/ProviderPicker.php';
    require_once __DIR__ . '/../lib/DiagnosticPolicy.php';
    require_once __DIR__ . '/../lib/Cloud/BridgePage.php';
    $pickIds = function () { return array_map(function ($r) { return (int) $r->id; }, \SahdevCloud\Lib\ProviderPicker::pickable()); };
    expect($pickIds() === [1, $pro], 'Cloud said nothing about BYOK: own providers stay: ' . json_encode($pickIds()));
    $lib['byok'] = false;
    $script = [[200, json_encode($lib), '']];
    $sync->aroundPage(['providers'], function () { return ''; });
    expect((int) Capsule::$tables['tblsahdevcli_settings'][0]['cloud_byok'] === 0 && $pickIds() === [$pro], 'without the BYOK add-on only library models are offered: ' . json_encode($pickIds()));
    $lib['byok'] = true;
    $script = [[200, json_encode($lib), '']];
    $sync->aroundPage(['providers'], function () { return ''; });
    expect($pickIds() === [1, $pro], 'with BYOK own providers come back');
    $lib['tlds'] = 'com  NewEnding bad1 x';
    $script = [[200, json_encode($lib), '']];
    $sync->aroundPage(['providers'], function () { return ''; });
    expect(Capsule::$tables['tblsahdevcli_settings'][0]['cloud_tlds'] === 'com newending', 'Cloud domain endings saved, junk dropped: ' . json_encode(Capsule::$tables['tblsahdevcli_settings'][0]['cloud_tlds'] ?? null));
    unset($lib['tlds']);
    // 6.10.8: the AI's name from Cloud labels chat answers and customer notes; an empty name falls back to Sahdev.
    require_once __DIR__ . '/../lib/ChatService.php';
    $lib['agent_name'] = ' <b>Max</b> ';
    $script = [[200, json_encode($lib), '']];
    $sync->aroundPage(['providers'], function () { return ''; });
    expect(Capsule::$tables['tblsahdevcli_settings'][0]['cloud_agent_name'] === 'Max' && \SahdevCloud\Lib\ChatService::assistantName() === 'Max', 'AI name saved without markup: ' . json_encode(Capsule::$tables['tblsahdevcli_settings'][0]['cloud_agent_name'] ?? null));
    $lib['agent_name'] = '';
    $script = [[200, json_encode($lib), '']];
    $sync->aroundPage(['providers'], function () { return ''; });
    expect(Capsule::$tables['tblsahdevcli_settings'][0]['cloud_agent_name'] === null && \SahdevCloud\Lib\ChatService::assistantName() === 'Sahdev', 'empty AI name falls back to Sahdev');
    unset($lib['agent_name']);
    expect(\SahdevCloud\Lib\ProviderPicker::label((object) ['name' => 'Sahdev Cloud · Gemini Pro', 'model_name' => 'gemini-pro']) === 'Gemini Pro — gemini-pro', 'label: model name and model ID only');
    $list = \SahdevCloud\Lib\ProviderPicker::listActiveProvidersForRouting();
    expect($list[0]['provider_type'] === '' && $list[1]['name'] === 'Gemini Pro', 'routing list hides the vendor: ' . json_encode($list));

    $u = \SahdevCloud\Lib\Cloud\BridgePage::modelUpdate(['model' => ['default' => $pro, 'summarizer' => 1, 'copilot' => 1], 'fallback' => ['default' => $pro, 'copilot' => $pro, 'planner' => 1]], [1, $pro]);
    $pol = json_decode($u['diagnostic_policy_json'], true);
    expect($u['primary_provider_id'] === $pro && $u['fallback_provider_id'] === 0 && json_decode($u['task_provider_map'], true) === ['summarizer' => 1]
        && $u['copilot_primary_provider_id'] === 1 && $u['copilot_fallback_provider_id'] === $pro && $u['client_chat_provider_id'] === 0
        && $pol['planner_provider'] === 0 && $pol['planner_fallback'] === 1, 'per-task picks; a fallback equal to its model is dropped: ' . json_encode($u));
    $u = \SahdevCloud\Lib\Cloud\BridgePage::modelUpdate(['all_tasks' => $pro, 'fallback' => ['copilot' => 1]], [1, $pro]);
    expect(count(json_decode($u['task_provider_map'], true)) === 8 && array_unique(json_decode($u['task_provider_map'], true)) === ['ticket_reply' => $pro]
        && $u['primary_provider_id'] === $pro && $u['copilot_primary_provider_id'] === $pro && $u['copilot_fallback_provider_id'] === 1 && json_decode($u['diagnostic_policy_json'], true)['planner_provider'] === $pro, 'one model for all tasks: ' . json_encode($u));
    $threw = false;
    try { \SahdevCloud\Lib\Cloud\BridgePage::modelUpdate(['model' => ['default' => 99]], [1, $pro]); } catch (\InvalidArgumentException $e) { $threw = true; }
    expect($threw, 'a model outside the library is refused');
    $providersBefore = Capsule::$tables['tblsahdevcli_providers'];
    $routesBefore = Capsule::$tables['tblsahdevcli_settings'];
    Capsule::$tables['tblsahdevcli_providers'] = [];
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_POST = ['save_models' => '1', 'model' => ['default' => '0']];
    $html = \SahdevCloud\Lib\Cloud\BridgePage::render();
    expect(strpos($html, 'nothing was saved') !== false && Capsule::$tables['tblsahdevcli_settings'] === $routesBefore, 'saving with no model library keeps the saved routes');
    Capsule::$tables['tblsahdevcli_providers'] = $providersBefore;
    $_POST = [];
    $calls = [];
    $script = array_fill(0, 3, [200, '{"status":"success"}', '']);
    $before = $sync->snapshot(['settings']);
    Capsule::table('tblsahdevcli_settings')->update($u);
    $sync->pushChanges($before, ['settings']);
    $routes = json_decode((string) $calls[0]['body'], true);
    expect(substr(parse_url($calls[0]['url'], PHP_URL_PATH), -6) === 'routes' && $routes['default']['primary'] === 'platform_model:13' && $routes['tasks']['autopilot'] === 'platform_model:13'
        && $routes['tasks']['planner']['primary'] === 'platform_model:13' && $routes['tasks']['copilot']['fallback'] === 'provider:1', 'saved picks go up as routes: ' . json_encode($routes));
    $_SERVER['REQUEST_METHOD'] = 'GET';
    Capsule::$tables['tblsahdevcli_settings'][0]['cloud_base_url'] = 'https://cloud.test';
    $html = \SahdevCloud\Lib\Cloud\BridgePage::render();
    expect(substr_count($html, 'name="model[') === 12 && substr_count($html, 'name="fallback[') === 4 && strpos($html, 'name="all_tasks"') !== false, 'AI Models page: 12 tasks, 4 fallbacks, one model for all');
    expect(strpos($html, 'openrouter') === false && strpos($html, '>Gemini Pro — gemini-pro<') !== false && strpos($html, 'href="https://cloud.test/portal/models"') !== false, 'no vendor shown; links go to the connected Cloud');

    // Cloud live chat console (console.php): Cloud signs like CloudClient, single-use nonces, POST only.
    require_once __DIR__ . '/../lib/Cloud/ConsoleGateway.php';
    $gw = '\SahdevCloud\Lib\Cloud\ConsoleGateway';
    $gwSettings = (object) ['cloud_key_id' => 'sk_test', 'cloud_key_secret_encrypted' => encrypt($secret)];
    $gwPath = '/whmcs/modules/addons/sahdevcloud/console.php';
    $gwServer = function ($body, array $over = []) use ($secret, $gwPath) {
        $ts = (string) ($over['ts'] ?? time());
        $nonce = $over['nonce'] ?? bin2hex(random_bytes(16));
        $sig = hash_hmac('sha256', CloudClient::canonical('POST', $gwPath, $ts, $nonce, $over['signed'] ?? $body), $over['secret'] ?? $secret);
        return ['REQUEST_METHOD' => $over['method'] ?? 'POST', 'REQUEST_URI' => $gwPath . '?x=1', 'HTTP_X_SAHDEV_KEY' => $over['key'] ?? 'sk_test',
            'HTTP_X_SAHDEV_TIMESTAMP' => $ts, 'HTTP_X_SAHDEV_NONCE' => $nonce, 'HTTP_X_SAHDEV_SIGNATURE' => $sig];
    };
    Capsule::$tables['tblsahdevcli_cloud_nonces'] = [];
    $body = '{"action":"nope"}';
    $code = function ($r) { return $r[0] . ':' . ($r[1]['code'] ?? ''); };
    expect($code($gw::handle($gwServer($body, ['nonce' => 'nonce-aaaaaaaaaaaaaaaa']), $body, $gwSettings)) === '400:bad_action', 'signed request reaches the action check');
    expect($code($gw::handle($gwServer($body, ['nonce' => 'nonce-aaaaaaaaaaaaaaaa']), $body, $gwSettings)) === '401:replayed_nonce', 'a nonce is single-use');
    expect($code($gw::handle($gwServer($body, ['signed' => '{"action":"poll"}']), $body, $gwSettings)) === '401:bad_signature', 'body tampering is caught');
    expect($code($gw::handle($gwServer($body, ['secret' => 'other']), $body, $gwSettings)) === '401:bad_signature', 'wrong secret');
    expect($code($gw::handle($gwServer($body, ['key' => 'sk_other']), $body, $gwSettings)) === '401:unknown_key', 'another license key');
    expect($code($gw::handle($gwServer($body, ['ts' => time() - 301]), $body, $gwSettings)) === '401:clock_skew', 'old timestamps are refused');
    expect($code($gw::handle($gwServer($body, ['method' => 'GET']), $body, $gwSettings)) === '405:method_not_allowed', 'POST only');
    expect($code($gw::handle(['REQUEST_METHOD' => 'POST'], $body, $gwSettings)) === '401:bad_auth_headers', 'unsigned');
    expect($code($gw::handle($gwServer($body), $body, (object) ['cloud_key_id' => ''])) === '503:not_connected', 'not connected');
    expect(count(Capsule::$tables['tblsahdevcli_cloud_nonces']) === 1, 'refused requests burn no nonces');
    Capsule::$tables['tbladmins'] = [['id' => 3, 'email' => 'old@acme.test', 'disabled' => 1], ['id' => 5, 'email' => 'ann@acme.test', 'disabled' => 0], ['id' => 7, 'email' => 'bob@acme.test', 'disabled' => 0]];
    Capsule::$tables['tblsahdevcli_settings'][0]['client_chat_admin_id'] = 7;
    expect($gw::actor(['name' => 'Ann <b>K</b>', 'email' => 'ann@acme.test']) === [5, 'Ann K'], 'acts as the WHMCS admin with the same email, under the Cloud name');
    expect($gw::actor(['name' => 'Cara', 'email' => 'cara@acme.test']) === [7, 'Cara'], 'else as the live chat admin');
    Capsule::$tables['tblsahdevcli_settings'][0]['client_chat_admin_id'] = 0;
    expect($gw::actor([]) === [5, 'Support Specialist'], 'else the first active admin');

    echo "PASS: Sahdev Cloud connector (signing, relay, errors, provider bridge, license token, settings page, library sync, banner, Phase 4 chat, planner and ToolsAPI calls, chat-prompt sync, Phase 5 push, models and app URL, Phase 7 import and Cloud edition, Phase 8 settings sync and log shipping, model library routes, bridge pickers and AI Models save, live chat console gateway)\n";
}
