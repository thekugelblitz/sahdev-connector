<?php
/**
 * Offline regression for the Sahdev Chat server module (modules/servers/sahdevchat): every WHMCS function against
 * a fake Sahdev Cloud that checks the reseller-v1 signature, nonce and Idempotency-Key the way Cloud does.
 * Also the loader that the addon writes into <whmcs>/modules/servers. No WHMCS, network or keys.
 *
 *   php scratch/test_sahdevchat_module.php
 */
namespace WHMCS\Database {
    class Capsule
    {
        public static $tables = [];
        public static function schema() { return new FakeSchema(); }
        public static function table($name) { return new FakeTable($name); }
    }
    class FakeSchema
    {
        public function hasTable($name) { return isset(Capsule::$tables[$name]); }
        public function create($name, $fn) { Capsule::$tables[$name] = []; }
    }
    class FakeTable
    {
        private $name;
        private $where = [];
        public function __construct($name) { $this->name = $name; }
        public function where($col, $val) { $this->where[$col] = $val; return $this; }
        public function first()
        {
            foreach (Capsule::$tables[$this->name] ?? [] as $row) {
                if (array_intersect_assoc($this->where, $row) == $this->where) {
                    return (object) $row;
                }
            }
            return null;
        }
        public function updateOrInsert(array $where, array $fields)
        {
            foreach (Capsule::$tables[$this->name] as $i => $row) {
                if (array_intersect_assoc($where, $row) == $where) {
                    Capsule::$tables[$this->name][$i] = $fields + $row;
                    return true;
                }
            }
            Capsule::$tables[$this->name][] = $fields + $where;
            return true;
        }
    }
}

namespace {
    if (PHP_SAPI !== 'cli') {
        http_response_code(403);
        exit;
    }
    define('WHMCS', true);
    function expect($cond, $msg) { if (!$cond) { fwrite(STDERR, "FAIL: {$msg}\n"); exit(1); } }

    $LOG = [];
    function logModuleCall($module, $action, $request, $response, $processed, $replace) { $GLOBALS['LOG'][] = compact('module', 'action', 'request', 'response', 'processed'); }

    require dirname(__DIR__) . '/modules/servers/sahdevchat/sahdevchat.php';
    require dirname(__DIR__) . '/lib/ChatServerModule.php';

    // ---- Fake Sahdev Cloud (reseller-v1) ---------------------------------------------------------------------------
    $KEY = 'rsk_0123456789abcdefghijklmn';
    $SECRET = str_repeat('s3cr3t-', 7) . 'x';
    $cloud = ['clients' => [], 'idem' => [], 'nonces' => [], 'signatures' => [], 'calls' => [], 'next' => 300, 'fail' => null, 'spent' => []];
    $client = function (array $c) {
        return $c + ['spent_this_month_usd' => 0, 'cap_reached' => false];
    };
    SahdevChatApi::$transport = function ($method, $url, array $h, $body) use (&$cloud, $KEY, $SECRET, $client) {
        $u = parse_url($url);
        $path = $u['path'];
        parse_str($u['query'] ?? '', $q);
        $cloud['calls'][] = ['method' => $method, 'path' => $path, 'query' => $q, 'headers' => $h, 'body' => $body];
        $err = function ($code, $status, $extra = []) { return [$status, json_encode(['status' => 'error', 'code' => $code, 'message' => "fake {$code}"] + $extra), []]; };
        $ok = function ($data, $status = 200) { return [$status, json_encode(['status' => 'success'] + $data), []]; };
        if ($cloud['fail']) {
            $f = $cloud['fail'];
            $cloud['fail'] = null;
            return $f;
        }
        // Signing checks in Cloud's order.
        foreach (['X-Sahdev-Key', 'X-Sahdev-Timestamp', 'X-Sahdev-Nonce', 'X-Sahdev-Signature'] as $name) {
            if (!isset($h[$name])) return $err('bad_auth_headers', 401);
        }
        if ($h['X-Sahdev-Key'] !== $KEY) return $err('unknown_key', 401);
        if (abs(time() - (int) $h['X-Sahdev-Timestamp']) > 300) return $err('clock_skew', 401);
        $want = hash_hmac('sha256', implode('|', [$method, $path, $h['X-Sahdev-Timestamp'], $h['X-Sahdev-Nonce'], hash('sha256', $body)]), $SECRET);
        $cloud['signatures'][] = $h['X-Sahdev-Signature'];
        if (!hash_equals($want, $h['X-Sahdev-Signature'])) return $err('bad_signature', 401);
        if (!preg_match('/^[A-Za-z0-9_-]{16,64}$/', $h['X-Sahdev-Nonce']) || isset($cloud['nonces'][$h['X-Sahdev-Nonce']])) return $err('replayed_nonce', 401);
        $cloud['nonces'][$h['X-Sahdev-Nonce']] = true;
        if (strpos($path, '/api/reseller/v1/') !== 0) return $err('not_found', 404);
        $route = substr($path, strlen('/api/reseller/v1'));
        $in = $body === '' ? [] : json_decode($body, true);

        if ($method === 'POST' && $route === '/clients') {
            $idem = $h['Idempotency-Key'] ?? '';
            if (!preg_match('/^[A-Za-z0-9_-]{8,64}$/', $idem)) return $err('idempotency_key_required', 400);
            $hash = hash('sha256', json_encode([$in['client_ref'], $in['name'], $in['owner_name'], strtolower($in['owner_email']), (string) $in['monthly_cap_usd']]));
            if (isset($cloud['idem'][$idem])) {
                if ($cloud['idem'][$idem]['hash'] !== $hash) return $err('idempotency_mismatch', 422);
                return $ok(['client' => $client($cloud['clients'][$cloud['idem'][$idem]['ref']]), 'set_password_url' => 'https://cloud.test/reset-password/' . bin2hex(random_bytes(8)), 'replayed' => true]);
            }
            if (isset($cloud['clients'][$in['client_ref']])) return $err('client_exists', 409);
            foreach ($cloud['clients'] as $c) {
                if (strcasecmp((string) $c['owner_email'], $in['owner_email']) === 0) return $err('email_in_use', 422);
            }
            if (!isset($in['monthly_cap_usd']) || $in['name'] === '' || $in['owner_name'] === '') return $err('invalid_input', 422, ['errors' => ['name' => ['The name field is required.']]]);
            $c = ['client_ref' => $in['client_ref'], 'tenant_id' => $cloud['next']++, 'name' => $in['name'], 'status' => 'active', 'monthly_cap_usd' => $in['monthly_cap_usd'], 'owner_email' => $in['owner_email'], 'created_at' => gmdate('c')];
            $cloud['clients'][$in['client_ref']] = $c;
            $cloud['idem'][$idem] = ['hash' => $hash, 'ref' => $in['client_ref']];
            return $ok(['client' => $client($c), 'set_password_url' => 'https://cloud.test/reset-password/' . bin2hex(random_bytes(8))], 201);
        }
        if ($method === 'GET' && $route === '/clients') {
            return $ok(['clients' => array_values(array_map($client, $cloud['clients']))]);
        }
        if ($method === 'GET' && $route === '/usage') {
            if (empty($q['from'])) return $err('invalid_input', 422);
            $rows = [];
            foreach ($cloud['clients'] as $ref => $c) {
                if (!isset($q['client_ref']) || $q['client_ref'] === $ref) {
                    $rows[] = ['client_ref' => $ref, 'tenant_id' => $c['tenant_id'], 'spent_usd' => $cloud['spent'][$ref] ?? 0, 'requests' => 7, 'monthly_cap_usd' => $c['monthly_cap_usd']];
                }
            }
            if (isset($q['client_ref']) && !$rows) return $err('client_not_found', 404);
            return $ok(['from' => $q['from'], 'to' => gmdate('Y-m-d'), 'clients' => $rows]);
        }
        if ($method === 'POST' && preg_match('~^/clients/([A-Za-z0-9:._-]+)/(suspend|unsuspend|terminate|cap|login-link)$~', $route, $m)) {
            if (!isset($cloud['clients'][$m[1]])) return $err('client_not_found', 404);
            $c = &$cloud['clients'][$m[1]];
            if ($m[2] === 'login-link') {
                if ($c['status'] !== 'active') return $err('client_inactive', 409);
                return $ok(['url' => 'https://cloud.test/sso/' . bin2hex(random_bytes(32)), 'expires_at' => gmdate('c', time() + 120)]);
            }
            if ($c['status'] === 'terminated') return $err('client_terminated', 409);
            if ($m[2] === 'cap') {
                $c['monthly_cap_usd'] = $in['monthly_cap_usd'];
            } else {
                $c['status'] = ['suspend' => 'suspended', 'unsuspend' => 'active', 'terminate' => 'terminated'][$m[2]];
                if ($m[2] === 'terminate') $c['owner_email'] = null;
            }
            return $ok(['client' => $client($c)]);
        }
        return $err('not_found', 404);
    };

    $server = ['serverhostname' => 'cloud.test', 'serverusername' => $KEY, 'serverpassword' => $SECRET, 'serversecure' => true];
    $params = function ($sid, array $extra = []) use ($server) {
        return $extra + $server + [
            'serviceid' => $sid, 'status' => 'Active', 'configoption1' => '25', 'configoptions' => [],
            'clientsdetails' => ['firstname' => 'Asha', 'lastname' => 'Rao', 'companyname' => 'Example Shop', 'email' => "owner{$sid}@example.com"],
        ];
    };
    $last = function () use (&$cloud) { return end($cloud['calls']); };

    // ---- MetaData, ConfigOptions, the address ----------------------------------------------------------------------
    $meta = sahdevchat_MetaData();
    expect($meta['DisplayName'] === 'Sahdev Chat' && $meta['RequiresServer'] === true && $meta['ServiceSingleSignOnLabel'] === 'Open Sahdev Chat', 'MetaData names the module and its sign-in button');
    $opts = sahdevchat_ConfigOptions();
    expect(($opts['Monthly cap (USD)']['Default'] ?? '') === '25', 'ConfigOptions: monthly cap with a per-product default');
    expect(SahdevChatApi::origin('') === 'https://sahdev.app', 'blank Hostname is https://sahdev.app');
    expect(SahdevChatApi::origin('http://sahdev.app/x') === 'https://sahdev.app', 'a remote Cloud is always https');
    expect(SahdevChatApi::origin('http://127.0.0.1:8000') === 'http://127.0.0.1:8000', 'plain http only for a Cloud on this machine');

    // ---- TestConnection --------------------------------------------------------------------------------------------
    $r = sahdevchat_TestConnection($server);
    expect($r === ['success' => true, 'error' => ''], 'TestConnection succeeds with the right key');
    expect($last()['method'] === 'GET' && $last()['path'] === '/api/reseller/v1/clients', 'TestConnection calls GET /clients');
    $r = sahdevchat_TestConnection(['serverpassword' => 'wrong-secret'] + $server);
    expect($r['success'] === false && strpos($r['error'], 'did not accept the reseller key secret') !== false, 'a wrong secret fails in plain words: ' . $r['error']);
    $r = sahdevchat_TestConnection(['serverusername' => ''] + $server);
    expect($r['success'] === false && strpos($r['error'], 'has no reseller key') !== false, 'a missing key is named before any call');

    // ---- CreateAccount, signature and idempotency ------------------------------------------------------------------
    $calls = count($cloud['calls']);
    expect(sahdevchat_CreateAccount($params(42)) === 'success', 'CreateAccount makes the workspace');
    $call = $last();
    $sent = json_decode($call['body'], true);
    expect($call['method'] === 'POST' && $call['path'] === '/api/reseller/v1/clients', 'CreateAccount calls POST /clients');
    expect(($call['headers']['Idempotency-Key'] ?? '') === 'create-42', 'CreateAccount sends Idempotency-Key create-<serviceid>');
    expect($sent === ['client_ref' => 'svc-42', 'name' => 'Example Shop', 'owner_name' => 'Asha Rao', 'owner_email' => 'owner42@example.com', 'monthly_cap_usd' => 25], 'CreateAccount body: ref, company, owner, email, cap');
    expect(preg_match('/^[0-9a-f]{64}$/', $call['headers']['X-Sahdev-Signature']) && $call['headers']['Content-Type'] === 'application/json', 'signed with a lowercase hex HMAC, JSON body');
    $stored = sahdevchat_stored(42);
    expect($stored && (int) $stored->tenant_id === 300, 'the workspace id is stored with the service');

    expect(sahdevchat_CreateAccount($params(42)) === 'success', 'a retried CreateAccount succeeds');
    expect(count($cloud['clients']) === 1, 'a retried CreateAccount does not make a second workspace');
    $changed = $params(42, ['configoption1' => '40']);
    expect(sahdevchat_CreateAccount($changed) === 'success' && count($cloud['clients']) === 1, 'a retry with other details finds the first workspace (idempotency_mismatch)');
    expect($last()['method'] === 'GET' && $last()['path'] === '/api/reseller/v1/clients', 'which it looks up with GET /clients');

    $r = sahdevchat_CreateAccount($params(43, ['clientsdetails' => ['firstname' => 'B', 'lastname' => 'C', 'companyname' => '', 'email' => 'OWNER42@example.com']]));
    expect(strpos($r, 'already signs in to a Sahdev Cloud workspace') !== false, 'email_in_use reaches the admin in plain words: ' . $r);
    $logged = end($GLOBALS['LOG']);
    expect($logged['action'] === 'CreateAccount' && strpos($logged['processed'], 'already signs in') !== false && strpos($logged['response'], 'HTTP 422') !== false, 'and the module log has the call and the plain error');
    expect(strpos(sahdevchat_CreateAccount($params(44, ['configoption1' => 'lots'])), 'Module Settings') !== false, 'a product without a numeric cap is refused before any call');
    expect(sahdevchat_CreateAccount($params(45, ['configoptions' => ['Monthly cap (USD)' => '7.5']])) === 'success' && $cloud['clients']['svc-45']['monthly_cap_usd'] == 7.5, 'a configurable option overrides the product cap');

    // ---- Suspend, Unsuspend, ChangePackage ---------------------------------------------------------------------------
    expect(sahdevchat_SuspendAccount($params(42)) === 'success' && $cloud['clients']['svc-42']['status'] === 'suspended', 'SuspendAccount suspends');
    expect($last()['path'] === '/api/reseller/v1/clients/svc-42/suspend' && $last()['body'] === '', 'SuspendAccount: POST /clients/svc-42/suspend, no body');
    $sso = sahdevchat_ServiceSingleSignOn($params(42));
    expect($sso['success'] === false && strpos($sso['errorMsg'], 'suspended') !== false, 'no sign-in link while suspended');
    expect(sahdevchat_UnsuspendAccount($params(42)) === 'success' && $cloud['clients']['svc-42']['status'] === 'active', 'UnsuspendAccount brings it back');
    expect(sahdevchat_ChangePackage($params(42, ['configoption1' => '60'])) === 'success' && $cloud['clients']['svc-42']['monthly_cap_usd'] == 60, 'ChangePackage sends the new cap');
    expect(json_decode($last()['body'], true) === ['monthly_cap_usd' => 60], 'ChangePackage body is the cap');
    expect(strpos(sahdevchat_SuspendAccount($params(99)), 'no Chat workspace for this service') !== false, 'an unknown service is named in plain words');

    // ---- Single sign-on --------------------------------------------------------------------------------------------
    $sso = sahdevchat_ServiceSingleSignOn($params(42));
    expect($sso['success'] === true && strpos($sso['redirectTo'], 'https://cloud.test/sso/') === 0, 'ServiceSingleSignOn redirects to the one-time link');
    $logged = end($GLOBALS['LOG']);
    $loggedText = $logged['response'] . $logged['processed'];
    expect(strpos($loggedText, $sso['redirectTo']) === false && strpos($loggedText, str_replace('/', '\/', $sso['redirectTo'])) === false && strpos($logged['response'], '***') !== false, 'the sign-in link is masked in the module log');
    $cloud['fail'] = [200, json_encode(['status' => 'success', 'url' => 'https://evil.test/sso/x']), []];
    expect(sahdevchat_ServiceSingleSignOn($params(42))['success'] === false, 'a sign-in link to another site is refused');

    // ---- Usage: admin tab, client area, UsageUpdate ------------------------------------------------------------------
    $cloud['spent'] = ['svc-42' => 12.5, 'svc-45' => 9];
    $tab = sahdevchat_AdminServicesTabFields($params(42, ['configoption1' => '60']));
    expect($tab['Sahdev Chat workspace'] === '#300 (client_ref svc-42)' && $tab['AI used this month'] === '$12.50 of $60.00 cap', 'admin tab: workspace id and usage against the cap');
    expect($last()['path'] === '/api/reseller/v1/usage' && $last()['query'] === ['from' => gmdate('Y-m-01'), 'client_ref' => 'svc-42'], 'usage asks GET /usage for this month and this service');
    $tab = sahdevchat_AdminServicesTabFields($params(45));
    expect(strpos($tab['AI used this month'], 'cap reached') !== false, 'admin tab says when the cap is reached');

    $cloud['fail'] = [403, json_encode(['status' => 'error', 'code' => 'reseller_inactive', 'message' => 'x']), []];
    $tab = sahdevchat_AdminServicesTabFields($params(42, ['configoption1' => '60']));
    expect(strpos($tab['Sahdev Cloud'], 'Reselling Sahdev Chat is switched off') !== false, 'an error from Cloud reaches the admin on the service tab');
    expect(strpos($tab['AI used this month'], '$12.50') !== false && strpos($tab['AI used this month'], 'last known') !== false, 'with the last known usage');

    $html = sahdevchat_ClientArea($params(42, ['configoption1' => '60']));
    expect(strpos($html, 'clientarea.php?action=productdetails&amp;id=42&amp;dosinglesignon=1') !== false && strpos($html, 'Open Sahdev Chat') !== false, 'client area: Open Sahdev Chat button through single sign-on');
    expect(strpos($html, '$12.50</strong> of $60.00') !== false && strpos($html, 'width:21%') !== false, 'client area: usage against the cap');
    expect(strpos($html, $SECRET) === false && strpos($html, $KEY) === false, 'client area never shows the key');
    $cloud['fail'] = [0, 'Connection timed out', []];
    expect(strpos(sahdevchat_ClientArea($params(46)), 'not available right now') !== false, 'client area without Cloud says usage is not available');
    expect(strpos(sahdevchat_ClientArea($params(42, ['status' => 'Suspended'])), 'not active') !== false && strpos(sahdevchat_ClientArea($params(42, ['status' => 'Suspended'])), 'dosinglesignon') === false, 'no button on a suspended service');

    $cloud['spent']['svc-45'] = 3.25;
    expect(sahdevchat_UsageUpdate($server) === 'success', 'UsageUpdate runs');
    expect($last()['query'] === ['from' => gmdate('Y-m-01')], 'UsageUpdate asks once for all clients this month');
    $s45 = sahdevchat_stored(45);
    expect($s45 && (float) $s45->spent_usd === 3.25 && $s45->period === gmdate('Y-m') && (int) $s45->requests === 7, 'UsageUpdate stores each service\'s spend');

    // ---- Errors: network, rate limit ---------------------------------------------------------------------------------
    $cloud['fail'] = [0, 'Could not resolve host', []];
    expect(strpos(sahdevchat_SuspendAccount($params(42)), 'Could not reach Sahdev Cloud at https://cloud.test') !== false, 'a network error names the address');
    $cloud['fail'] = [429, json_encode(['status' => 'error', 'code' => 'rate_limited', 'message' => 'x']), ['retry-after' => '17']];
    expect(strpos(sahdevchat_SuspendAccount($params(42)), 'Try again in 17 seconds') !== false, 'rate_limited passes on Retry-After');
    $cloud['fail'] = [422, json_encode(['status' => 'error', 'code' => 'invalid_input', 'message' => 'Check the fields.', 'errors' => ['monthly_cap_usd' => ['Too high.']]]), []];
    expect(sahdevchat_ChangePackage($params(42)) === 'Sahdev Cloud: Check the fields. (monthly_cap_usd: Too high.)', 'validation errors list their fields');

    // ---- Terminate ---------------------------------------------------------------------------------------------------
    expect(sahdevchat_TerminateAccount($params(42)) === 'success' && $cloud['clients']['svc-42']['status'] === 'terminated', 'TerminateAccount terminates');
    expect(sahdevchat_TerminateAccount($params(42)) === 'success', 'terminating again is done, not an error');
    expect(sahdevchat_TerminateAccount($params(98)) === 'success', 'terminating a never-made service is done');
    expect(strpos(sahdevchat_CreateAccount($params(42)), 'was terminated') !== false, 'a terminated workspace is not made again silently');
    expect(strpos(sahdevchat_UnsuspendAccount($params(42)), 'was terminated') !== false, 'unsuspending a terminated workspace says so');

    // ---- Every call signed, nothing secret logged ----------------------------------------------------------------------
    $signed = array_filter($cloud['calls'], function ($c) { return isset($c['headers']['X-Sahdev-Signature']); });
    expect(count($signed) >= 25, 'every call carries a signature');
    $nonces = array_map(function ($c) { return $c['headers']['X-Sahdev-Nonce']; }, $signed);
    expect(count(array_unique($nonces)) === count($nonces), 'a new nonce on every call');
    $logText = json_encode($GLOBALS['LOG']);
    expect(strpos($logText, $SECRET) === false && strpos($logText, $KEY) === false, 'the module log never holds the key id or secret');
    foreach ($cloud['signatures'] as $sig) {
        expect(strpos($logText, $sig) === false, 'the module log never holds a signature');
    }
    expect(strpos($logText, 'reset-password') === false, 'the set-password link is never logged');

    // ---- The loader in <whmcs>/modules/servers -------------------------------------------------------------------------
    $tmp = sys_get_temp_dir() . '/sahdevchat_' . bin2hex(random_bytes(4));
    $addon = "{$tmp}/modules/addons/sahdevcloud";
    mkdir("{$addon}/modules/servers/sahdevchat", 0777, true);
    copy(dirname(__DIR__) . '/modules/servers/sahdevchat/whmcs-loader.php', "{$addon}/modules/servers/sahdevchat/whmcs-loader.php");
    expect(\SahdevCloud\Lib\ChatServerModule::installLoader($addon) === true, 'the addon writes the loader');
    $target = "{$tmp}/modules/servers/sahdevchat/sahdevchat.php";
    expect(is_file($target) && file_get_contents($target) === file_get_contents(dirname(__DIR__) . '/modules/servers/sahdevchat/whmcs-loader.php'), 'the loader lands in modules/servers/sahdevchat');
    expect(\SahdevCloud\Lib\ChatServerModule::installLoader($addon) === true, 'a loader already in place is kept');
    expect(\SahdevCloud\Lib\ChatServerModule::installLoader(dirname(__DIR__)) === false, 'a development checkout writes nothing');
    $src = file_get_contents($target);
    expect(strpos($src, "dirname(__DIR__, 2) . '/addons/sahdevcloud/modules/servers/sahdevchat/sahdevchat.php'") !== false && strpos($src, 'is_file(') !== false, 'the loader points at the module inside the addon, and loads nothing without it');
    foreach ([$target, "{$addon}/modules/servers/sahdevchat/whmcs-loader.php"] as $f) unlink($f);
    foreach (["{$tmp}/modules/servers/sahdevchat", "{$tmp}/modules/servers", "{$addon}/modules/servers/sahdevchat", "{$addon}/modules/servers", "{$addon}/modules", $addon, "{$tmp}/modules/addons", "{$tmp}/modules", $tmp] as $d) rmdir($d);

    echo "PASS: Sahdev Chat server module (" . count($cloud['calls']) . " fake Cloud calls: signature, idempotency, errors to the admin, usage, SSO, loader)\n";
}
