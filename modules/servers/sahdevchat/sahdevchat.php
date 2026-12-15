<?php
/**
 * Sahdev Chat: a WHMCS provisioning (server) module for hosting companies that resell Sahdev Chat.
 *
 * Each WHMCS service is one client Chat workspace on Sahdev Cloud, addressed as client_ref "svc-<service id>".
 * The client's AI is paid from the hosting company's Sahdev balance, up to the monthly cap set on the product.
 * Contract: sahdev-cloud contracts/reseller-v1.md.
 *
 * The code ships inside the Sahdev addon (so the addon's Update keeps it current). WHMCS loads it through
 * modules/servers/sahdevchat/sahdevchat.php, a loader the addon writes (lib/ChatServerModule.php).
 *
 * Server settings (Setup > Products/Services > Servers, module "Sahdev Chat"):
 *   Hostname = Sahdev Cloud address (blank = https://sahdev.app), Username = reseller key id (rsk_...),
 *   Password = the key's secret.
 */
if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

use WHMCS\Database\Capsule;

const SAHDEVCHAT_CAP_OPTION = 'Monthly cap (USD)';

function sahdevchat_MetaData()
{
    return [
        'DisplayName' => 'Sahdev Chat',
        'APIVersion' => '1.1',
        'RequiresServer' => true,
        'DefaultSSLPort' => '443',
        'ServiceSingleSignOnLabel' => 'Open Sahdev Chat',
    ];
}

function sahdevchat_ConfigOptions()
{
    return [
        SAHDEVCHAT_CAP_OPTION => [
            'Type' => 'text',
            'Size' => '8',
            'Default' => '25',
            'Description' => 'The most this client\'s AI may cost you a month (US dollars, paid from your Sahdev balance). '
                . 'A configurable option named "' . SAHDEVCHAT_CAP_OPTION . '" overrides it per order.',
        ],
    ];
}

function sahdevchat_CreateAccount(array $params)
{
    return sahdevchat_run('CreateAccount', $params, function (SahdevChatApi $api) use ($params) {
        $c = (array) ($params['clientsdetails'] ?? []);
        $email = trim((string) ($c['email'] ?? ''));
        $owner = trim(($c['firstname'] ?? '') . ' ' . ($c['lastname'] ?? ''));
        $name = trim((string) ($c['companyname'] ?? '')) ?: $owner ?: $email;
        $ref = sahdevchat_ref($params);
        $body = [
            'client_ref' => $ref,
            'name' => sahdevchat_cut($name),
            'owner_name' => sahdevchat_cut($owner ?: $name),
            'owner_email' => $email,
            'monthly_cap_usd' => sahdevchat_cap($params),
        ];
        try {
            // The fixed key makes a retried CreateAccount return the first workspace instead of a second one.
            $client = (array) ($api->call('POST', '/clients', $body, ['Idempotency-Key' => 'create-' . (int) $params['serviceid']])['client'] ?? []);
        } catch (SahdevChatError $e) {
            // Made by an earlier run (client_exists), or by an earlier run with other details (idempotency_mismatch).
            if ($e->reason !== 'client_exists' && $e->reason !== 'idempotency_mismatch') {
                throw $e;
            }
            $client = [];
            foreach ((array) ($api->call('GET', '/clients')['clients'] ?? []) as $row) {
                if (($row['client_ref'] ?? '') === $ref) {
                    $client = (array) $row;
                }
            }
        }
        if (($client['status'] ?? '') === 'terminated') {
            throw new SahdevChatError('This service\'s Sahdev Chat workspace was terminated, and a terminated workspace cannot be used again. Order a new service for this client.', 'client_terminated');
        }
        sahdevchat_store((int) $params['serviceid'], ['tenant_id' => isset($client['tenant_id']) ? (int) $client['tenant_id'] : null]);
    });
}

function sahdevchat_SuspendAccount(array $params)
{
    return sahdevchat_run('SuspendAccount', $params, function (SahdevChatApi $api) use ($params) {
        $api->call('POST', '/clients/' . sahdevchat_ref($params) . '/suspend');
    });
}

function sahdevchat_UnsuspendAccount(array $params)
{
    return sahdevchat_run('UnsuspendAccount', $params, function (SahdevChatApi $api) use ($params) {
        $api->call('POST', '/clients/' . sahdevchat_ref($params) . '/unsuspend');
    });
}

function sahdevchat_TerminateAccount(array $params)
{
    return sahdevchat_run('TerminateAccount', $params, function (SahdevChatApi $api) use ($params) {
        try {
            $api->call('POST', '/clients/' . sahdevchat_ref($params) . '/terminate');
        } catch (SahdevChatError $e) {
            // Already terminated, or never made: either way there is nothing left on Sahdev Cloud.
            if ($e->reason !== 'client_terminated' && $e->reason !== 'client_not_found') {
                throw $e;
            }
        }
    });
}

function sahdevchat_ChangePackage(array $params)
{
    return sahdevchat_run('ChangePackage', $params, function (SahdevChatApi $api) use ($params) {
        $api->call('POST', '/clients/' . sahdevchat_ref($params) . '/cap', ['monthly_cap_usd' => sahdevchat_cap($params)]);
    });
}

function sahdevchat_TestConnection(array $params)
{
    $error = sahdevchat_run('TestConnection', $params, function (SahdevChatApi $api) {
        $api->call('GET', '/clients');
    });

    return ['success' => $error === 'success', 'error' => $error === 'success' ? '' : $error];
}

/** Client area and admin "Open Sahdev Chat": a one-time sign-in link (2 minutes), opened at once. */
function sahdevchat_ServiceSingleSignOn(array $params)
{
    $url = '';
    $error = sahdevchat_run('ServiceSingleSignOn', $params, function (SahdevChatApi $api) use ($params, &$url) {
        $url = (string) ($api->call('POST', '/clients/' . sahdevchat_ref($params) . '/login-link')['url'] ?? '');
        if (strpos($url, $api->origin . '/') !== 0) {
            throw new SahdevChatError('Sahdev Cloud did not send a sign-in link. Try again.');
        }
    });

    return $error === 'success' ? ['success' => true, 'redirectTo' => $url] : ['success' => false, 'errorMsg' => $error];
}

/** Daily cron ("Update Usage Statistics"): this month's spend of every client, kept for the service pages. */
function sahdevchat_UsageUpdate(array $params)
{
    return sahdevchat_run('UsageUpdate', $params, function (SahdevChatApi $api) {
        $month = gmdate('Y-m');
        foreach ((array) ($api->call('GET', '/usage', null, [], ['from' => $month . '-01'])['clients'] ?? []) as $row) {
            if (preg_match('/^svc-(\d+)$/', (string) ($row['client_ref'] ?? ''), $m)) {
                sahdevchat_store((int) $m[1], [
                    'tenant_id' => (int) ($row['tenant_id'] ?? 0) ?: null,
                    'spent_usd' => (float) ($row['spent_usd'] ?? 0),
                    'requests' => (int) ($row['requests'] ?? 0),
                    'period' => $month,
                ]);
            }
        }
    });
}

function sahdevchat_AdminServicesTabFields(array $params)
{
    $u = sahdevchat_usage($params);
    $h = 'sahdevchat_h';
    $fields = [
        'Sahdev Chat workspace' => $u['tenant_id'] ? '#' . (int) $u['tenant_id'] . ' (client_ref ' . $h(sahdevchat_ref($params)) . ')' : 'Not made yet',
        'AI used this month' => $u['spent'] === null ? 'Not known yet' : $h(sahdevchat_money($u['spent']) . ' of ' . sahdevchat_money($u['cap']) . ' cap'
            . ($u['spent'] >= $u['cap'] ? ': cap reached, chats go to the client\'s team until next month' : '')
            . ($u['error'] ? ' (last known)' : '')),
    ];
    if ($u['error']) {
        $fields['Sahdev Cloud'] = '<span style="color:#b42318">' . $h($u['error']) . '</span>';
    }

    return $fields;
}

/** Client area: the "Open Sahdev Chat" button and this month's AI use against the cap. Never shows the key. */
function sahdevchat_ClientArea(array $params)
{
    $h = 'sahdevchat_h';
    if (($params['status'] ?? '') !== 'Active') {
        return '<div class="sahdevchat-panel"><p>Sahdev Chat is not active on this service.</p></div>';
    }
    $u = sahdevchat_usage($params);
    $html = '<div class="sahdevchat-panel" style="margin:15px 0;text-align:left">'
        . '<a class="btn btn-primary" target="_blank" rel="noopener" href="clientarea.php?action=productdetails&amp;id=' . (int) $params['serviceid'] . '&amp;dosinglesignon=1">Open Sahdev Chat</a>';
    if ($u['spent'] === null) {
        $html .= '<p style="margin-top:12px">This month\'s AI use is not available right now.</p>';
    } else {
        $pct = $u['cap'] > 0 ? (int) min(100, round($u['spent'] / $u['cap'] * 100)) : 100;
        $html .= '<p style="margin-top:12px">AI used this month: <strong>' . $h(sahdevchat_money($u['spent'])) . '</strong> of ' . $h(sahdevchat_money($u['cap'])) . '</p>'
            . '<div class="progress" style="height:8px"><div class="progress-bar' . ($pct >= 100 ? ' progress-bar-danger bg-danger' : '') . '" role="progressbar" style="width:' . $pct . '%" aria-valuenow="' . $pct . '" aria-valuemin="0" aria-valuemax="100"></div></div>'
            . '<p class="text-muted small">When the limit is reached, chats go to your team instead of the AI until next month.</p>';
    }

    return $html . '</div>';
}

// ---------------------------------------------------------------------------------------------

/** Runs one module command: 'success', or the error in plain words (already in the module log). */
function sahdevchat_run(string $action, array $params, callable $fn): string
{
    try {
        $fn(new SahdevChatApi($params, $action));

        return 'success';
    } catch (SahdevChatError $e) {
        if (!$e->logged) {
            SahdevChatApi::log($action, '', '', $e->getMessage(), []);
        }

        return $e->getMessage();
    } catch (\Throwable $e) {
        SahdevChatApi::log($action, '', '', 'Sahdev Chat module error: ' . $e->getMessage(), []);

        return 'Sahdev Chat module error: ' . $e->getMessage();
    }
}

function sahdevchat_ref(array $params): string
{
    return 'svc-' . (int) ($params['serviceid'] ?? 0);
}

function sahdevchat_cap(array $params): float
{
    $value = $params['configoptions'][SAHDEVCHAT_CAP_OPTION] ?? '';
    if (!is_numeric($value)) {
        $value = $params['configoption1'] ?? '';
    }
    if (!is_numeric($value) || $value < 0 || $value > 100000) {
        throw new SahdevChatError('Set "' . SAHDEVCHAT_CAP_OPTION . '" on the product\'s Module Settings tab to a number from 0 to 100000.');
    }

    return round((float) $value, 2);
}

/** This month's use for the service pages: live from Sahdev Cloud, else the last known numbers with the error. */
function sahdevchat_usage(array $params): array
{
    $sid = (int) $params['serviceid'];
    $month = gmdate('Y-m');
    try {
        $cap = sahdevchat_cap($params);
    } catch (SahdevChatError $e) {
        $cap = 0.0;
    }
    $u = ['tenant_id' => null, 'spent' => null, 'cap' => $cap, 'error' => null];
    $error = sahdevchat_run('Usage', $params, function (SahdevChatApi $api) use ($params, $sid, $month, &$u) {
        $row = (array) ($api->call('GET', '/usage', null, [], ['from' => $month . '-01', 'client_ref' => sahdevchat_ref($params)])['clients'][0] ?? []);
        $u['tenant_id'] = (int) ($row['tenant_id'] ?? 0) ?: null;
        $u['spent'] = (float) ($row['spent_usd'] ?? 0);
        $u['cap'] = isset($row['monthly_cap_usd']) ? (float) $row['monthly_cap_usd'] : $u['cap'];
        sahdevchat_store($sid, ['tenant_id' => $u['tenant_id'], 'spent_usd' => $u['spent'], 'requests' => (int) ($row['requests'] ?? 0), 'period' => $month]);
    });
    if ($error !== 'success') {
        $u['error'] = $error;
        $last = sahdevchat_stored($sid);
        $u['tenant_id'] = $last && $last->tenant_id ? (int) $last->tenant_id : null;
        $u['spent'] = $last && $last->period === $month ? (float) $last->spent_usd : null;
    }

    return $u;
}

/** mod_sahdevchat keeps what WHMCS shows between calls; Sahdev Cloud stays the source of truth. */
function sahdevchat_store(int $serviceId, array $fields): void
{
    try {
        $schema = Capsule::schema();
        if (!$schema->hasTable('mod_sahdevchat')) {
            $schema->create('mod_sahdevchat', function ($t) {
                $t->unsignedInteger('service_id')->primary();
                $t->unsignedInteger('tenant_id')->nullable();
                $t->decimal('spent_usd', 12, 4)->default(0);
                $t->unsignedInteger('requests')->default(0);
                $t->string('period', 7)->default(''); // YYYY-MM that spent_usd counts
                $t->dateTime('updated_at')->nullable();
            });
        }
        Capsule::table('mod_sahdevchat')->updateOrInsert(['service_id' => $serviceId], $fields + ['updated_at' => date('Y-m-d H:i:s')]);
    } catch (\Throwable $e) {
        // A cache only: the pages ask Sahdev Cloud again next time.
    }
}

function sahdevchat_stored(int $serviceId)
{
    try {
        return Capsule::schema()->hasTable('mod_sahdevchat') ? Capsule::table('mod_sahdevchat')->where('service_id', $serviceId)->first() : null;
    } catch (\Throwable $e) {
        return null;
    }
}

function sahdevchat_cut(string $s): string
{
    return function_exists('mb_substr') ? mb_substr($s, 0, 120, 'UTF-8') : substr($s, 0, 120);
}

function sahdevchat_money(float $usd): string
{
    return '$' . number_format($usd, 2);
}

function sahdevchat_h($s): string
{
    return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
}

class SahdevChatError extends \RuntimeException
{
    /** @var string Sahdev Cloud's error code ('' when there is none) */
    public $reason;
    /** @var bool already in the module log with the call that failed */
    public $logged = false;

    public function __construct(string $message, string $reason = '')
    {
        parent::__construct($message);
        $this->reason = $reason;
    }
}

/** Signed calls to the reseller API (contract: reseller-v1.md, "Signing a request"). */
final class SahdevChatApi
{
    const PREFIX = '/api/reseller/v1';

    const ERRORS = [
        'bad_auth_headers' => 'Sahdev Cloud did not accept the reseller key. On the Sahdev Chat server in WHMCS, Username must hold the key id (rsk_...) and Password its secret. A new key is made in your Sahdev portal under Sahdev Chat > Reselling.',
        'unknown_key' => 'Sahdev Cloud does not know this reseller key, or it was revoked. Make a new key in your Sahdev portal under Sahdev Chat > Reselling and put it on the Sahdev Chat server in WHMCS.',
        'bad_signature' => 'Sahdev Cloud did not accept the reseller key secret. Copy the secret again into the Password of the Sahdev Chat server in WHMCS, or make a new key in your Sahdev portal under Sahdev Chat > Reselling.',
        'clock_skew' => 'This server\'s clock is more than 5 minutes off, so Sahdev Cloud refused the call. Correct the server time and try again.',
        'replayed_nonce' => 'Sahdev Cloud refused a repeated call. Try again.',
        'reseller_inactive' => 'Reselling Sahdev Chat is switched off for your Sahdev workspace, or the workspace is suspended. Contact Sahdev.',
        'client_not_found' => 'Sahdev Cloud has no Chat workspace for this service yet. Run Create first.',
        'client_terminated' => 'This service\'s Sahdev Chat workspace was terminated. Its data is gone and it cannot be used again.',
        'client_inactive' => 'This Sahdev Chat workspace is suspended. Unsuspend the service first.',
        'email_in_use' => 'The client\'s email address already signs in to a Sahdev Cloud workspace. Give the client another email address in WHMCS, then run Create again.',
        'idempotency_in_progress' => 'Sahdev Cloud is still making this workspace. Wait a minute, then run Create again.',
        'rate_limited' => 'Sahdev Cloud received too many calls from this key.',
    ];

    /** @var callable|null tests: function (string $method, string $url, array $headers, string $body): array [status, body, lower-case headers] */
    public static $transport;

    /** @var string scheme://host[:port] of Sahdev Cloud */
    public $origin;
    private $keyId;
    private $secret;
    private $action;

    public function __construct(array $params, string $action)
    {
        $this->action = $action;
        $this->origin = self::origin((string) ($params['serverhostname'] ?? ''));
        $this->keyId = trim((string) ($params['serverusername'] ?? ''));
        $this->secret = trim((string) ($params['serverpassword'] ?? ''));
        if ($this->keyId === '' || $this->secret === '') {
            throw new SahdevChatError('The Sahdev Chat server in WHMCS has no reseller key: put the key id (rsk_...) in Username and its secret in Password.');
        }
    }

    /** Blank = https://sahdev.app. Plain http only for a Cloud on this machine (development). */
    public static function origin(string $host): string
    {
        $host = trim($host) === '' ? 'sahdev.app' : trim($host);
        $p = parse_url(preg_match('~^https?://~i', $host) ? $host : 'https://' . $host);
        $name = strtolower((string) ($p['host'] ?? ''));
        if ($name === '') {
            throw new SahdevChatError('The Hostname of the Sahdev Chat server in WHMCS is not an address. Leave it blank for https://sahdev.app.');
        }
        $http = strtolower((string) $p['scheme']) === 'http' && in_array($name, ['localhost', '127.0.0.1'], true);

        return ($http ? 'http' : 'https') . '://' . $name . (isset($p['port']) ? ':' . (int) $p['port'] : '');
    }

    public function call(string $method, string $path, ?array $body = null, array $headers = [], array $query = []): array
    {
        $path = self::PREFIX . $path;
        $json = $body === null ? '' : (string) json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $ts = (string) time();
        $nonce = bin2hex(random_bytes(16));
        $headers += [
            'Accept' => 'application/json',
            'User-Agent' => 'SahdevChat-WHMCS',
            'X-Sahdev-Key' => $this->keyId,
            'X-Sahdev-Timestamp' => $ts,
            'X-Sahdev-Nonce' => $nonce,
            // The query string is not signed (contract); the path is, without it.
            'X-Sahdev-Signature' => hash_hmac('sha256', implode('|', [$method, $path, $ts, $nonce, hash('sha256', $json)]), $this->secret),
        ];
        if ($body !== null) {
            $headers['Content-Type'] = 'application/json';
        }
        $url = $this->origin . $path . ($query ? '?' . http_build_query($query) : '');
        $send = self::$transport ?: [self::class, 'curl'];
        list($status, $raw, $replyHeaders) = $send($method, $url, $headers, $json) + [0, '', []];
        $data = json_decode((string) $raw, true);
        $data = is_array($data) ? $data : [];
        $ok = $status >= 200 && $status < 300 && ($data['status'] ?? '') === 'success';
        $error = $ok ? null : self::plain((int) $status, $data, (array) $replyHeaders, $this->origin, (string) $raw);
        // Sign-in and set-password links are live credentials: masked like the key.
        $mask = [$this->keyId, $this->secret, (string) ($data['url'] ?? ''), (string) ($data['set_password_url'] ?? '')];
        self::log($this->action, "{$method} {$url}\n{$json}", "HTTP {$status}\n{$raw}", $error !== null ? $error : $data, $mask);
        if ($error !== null) {
            $e = new SahdevChatError($error, (string) ($data['code'] ?? ''));
            $e->logged = true;
            throw $e;
        }

        return $data;
    }

    private static function plain(int $status, array $data, array $headers, string $origin, string $raw): string
    {
        if ($status === 0) {
            return "Could not reach Sahdev Cloud at {$origin}: {$raw}";
        }
        $code = (string) ($data['code'] ?? '');
        if (isset(self::ERRORS[$code])) {
            $msg = self::ERRORS[$code];
        } elseif (($data['message'] ?? '') !== '') {
            $msg = 'Sahdev Cloud: ' . $data['message'];
        } else {
            $msg = "Sahdev Cloud answered HTTP {$status} without a usable reply.";
        }
        if ($code === 'rate_limited') {
            $msg .= ' Try again in ' . max(1, (int) ($headers['retry-after'] ?? 60)) . ' seconds.';
        }
        $fields = [];
        foreach ((array) ($data['errors'] ?? []) as $field => $list) {
            $fields[] = $field . ': ' . implode(' ', (array) $list);
        }

        return $fields ? $msg . ' (' . implode('; ', $fields) . ')' : $msg;
    }

    /** WHMCS module log (Utilities > Logs > Module Log). Headers, so the key and signature, are never logged. */
    public static function log(string $action, string $request, string $response, $processed, array $mask): void
    {
        if (!function_exists('logModuleCall')) {
            return;
        }
        $mask = array_values(array_filter($mask, 'strlen'));
        foreach ($mask as $m) {
            $mask[] = substr((string) json_encode($m), 1, -1); // as it appears in Cloud's JSON reply (escaped slashes)
        }
        $mask = array_values(array_unique($mask));
        $hide = function ($v) use ($mask) {
            $v = is_string($v) ? $v : (string) json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

            return $mask ? str_replace($mask, '***', $v) : $v;
        };
        logModuleCall('sahdevchat', $action, $hide($request), $hide($response), $hide($processed), $mask);
    }

    public static function curl(string $method, string $url, array $headers, string $body): array
    {
        $lines = [];
        foreach ($headers as $k => $v) {
            $lines[] = $k . ': ' . $v;
        }
        $replyHeaders = [];
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $lines,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_HEADERFUNCTION => function ($ch, $line) use (&$replyHeaders) {
                $p = explode(':', $line, 2);
                if (count($p) === 2) {
                    $replyHeaders[strtolower(trim($p[0]))] = trim($p[1]);
                }

                return strlen($line);
            },
        ]);
        if ($method !== 'GET') {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body); // also sends Content-Length: 0 for an empty POST
        }
        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = curl_error($ch);
        curl_close($ch);

        return $raw === false ? [0, $error, []] : [$status, (string) $raw, $replyHeaders];
    }
}
