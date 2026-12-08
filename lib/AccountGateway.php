<?php
namespace SahdevCloud\Lib;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

use WHMCS\Database\Capsule;

/**
 * Runs one cPanel function as one customer's own cPanel user, through WHM (uapi_cpanel) with the key WHMCS already
 * holds for the server. cPanel keeps the call inside that account: nothing is installed on the server, no shell and
 * no root command is involved. This release only reads; AccountOps decides which reads run.
 */
class AccountGateway
{
    /** Seconds one call may take: a ticket reply waits on it. */
    const CALL_TIMEOUT = 5;

    /** Every function this class will run. All of them only read. A name that is not here is refused. */
    const READ_ONLY = [
        'DomainInfo::single_domain_data', 'Stats::get_site_errors', 'LangPHP::php_get_vhost_versions',
        'PassengerApps::list_applications', 'SSL::installed_hosts', 'Quota::get_local_quota_info',
        'Fileman::get_file_information', 'Fileman::get_file_content',
    ];

    /**
     * The client's active cPanel services, the one whose domain is $host (or a parent of it) first, at most three.
     * Who owns an account is decided here, from tblhosting, never from text a customer or a model wrote.
     */
    public static function candidates(string $host, int $clientId): array
    {
        if ($clientId <= 0) return [];
        $rows = Capsule::table('tblhosting as h')->leftJoin('tblservers as s', 'h.server', '=', 's.id')
            ->where('h.userid', $clientId)->where('h.domainstatus', 'Active')->limit(50)
            ->get(['h.id as service_id', 'h.domain as domain', 'h.username as cp_user', 'h.server as server_id',
                's.type as server_type', 's.hostname as hostname', 's.ipaddress as ipaddress', 's.secure as secure',
                's.port as port', 's.username as whm_user', 's.password as whm_pass', 's.accesshash as accesshash',
                's.disabled as disabled']);

        return self::rank($rows, $host);
    }

    /** Staff test: the active cPanel service with exactly this domain, whoever the client is. */
    public static function byDomain(string $host): ?array
    {
        $rows = Capsule::table('tblhosting as h')->leftJoin('tblservers as s', 'h.server', '=', 's.id')
            ->where('h.domain', $host)->where('h.domainstatus', 'Active')->limit(5)
            ->get(['h.id as service_id', 'h.userid as client_id', 'h.domain as domain', 'h.username as cp_user', 'h.server as server_id',
                's.type as server_type', 's.hostname as hostname', 's.ipaddress as ipaddress', 's.secure as secure',
                's.port as port', 's.username as whm_user', 's.password as whm_pass', 's.accesshash as accesshash',
                's.disabled as disabled']);
        $ranked = self::rank($rows, $host);

        return $ranked ? $ranked[0] : null;
    }

    private static function rank($rows, string $host): array
    {
        $ranked = [];
        foreach ($rows as $r) {
            $r = (array) $r;
            $cpUser = (string) ($r['cp_user'] ?? '');
            $server = trim((string) (($r['hostname'] ?? '') ?: ($r['ipaddress'] ?? '')));
            if (strtolower((string) ($r['server_type'] ?? '')) !== 'cpanel' || !empty($r['disabled']) || $server === ''
                || !preg_match('/^[a-z0-9][a-z0-9_.-]{0,31}$/iD', $cpUser)) continue;
            $domain = strtolower(rtrim((string) ($r['domain'] ?? ''), '.'));
            $order = $domain === $host ? 0 : ($domain !== '' && substr($host, -strlen('.' . $domain)) === '.' . $domain ? 1 : 2);
            $ranked[] = [$order, $r];
        }
        usort($ranked, static function ($a, $b) { return $a[0] - $b[0]; });

        return array_slice(array_map(static function ($x) { return $x[1]; }, $ranked), 0, 3);
    }

    /**
     * One read as the account's own cPanel user.
     *
     * @param float $stop microtime after which the caller no longer wants an answer (0: only the per-call limit)
     * @return array{ok:bool,data:mixed,error:string,stage:string} stage "whm": the server did not answer or refused
     *         the key; "denied": WHM answered and refused this call; "cpanel": the function ran and said no (for
     *         example the domain is not on this account); "refused": not on the read list, nothing was sent.
     */
    public static function uapi(array $acct, string $module, string $func, array $params = [], float $stop = 0): array
    {
        if (!in_array($module . '::' . $func, self::READ_ONLY, true)) {
            return ['ok' => false, 'data' => null, 'error' => 'Not an allowed account read: ' . $module . '::' . $func, 'stage' => 'refused'];
        }
        $secure = !isset($acct['secure']) || in_array($acct['secure'], ['on', '1', 1, true], true);
        $port = !empty($acct['port']) ? (int) $acct['port'] : ServerTelemetryService::getDefaultServerPort('cpanel', $secure);
        $host = trim((string) (($acct['hostname'] ?? '') ?: ($acct['ipaddress'] ?? '')));
        $baseUrl = ($secure ? 'https://' : 'http://') . $host . ':' . $port . '/json-api/';
        $query = 'uapi_cpanel?api.version=1&cpanel.user=' . rawurlencode((string) $acct['cp_user'])
            . '&cpanel.module=' . rawurlencode($module) . '&cpanel.function=' . rawurlencode($func);
        foreach ($params as $k => $v) {
            $query .= '&' . rawurlencode((string) $k) . '=' . rawurlencode((string) $v);
        }
        $giveUp = microtime(true) + self::CALL_TIMEOUT;
        ServerTelemetryService::$giveUpAt = $stop > 0 ? min($stop, $giveUp) : $giveUp;
        try {
            $res = ServerTelemetryService::callWhmApi($baseUrl, $query, trim((string) ($acct['whm_user'] ?? '')),
                ServerTelemetryService::whmTokens($acct['accesshash'] ?? ''), ServerTelemetryService::safeDecrypt($acct['whm_pass'] ?? ''));
        } finally {
            ServerTelemetryService::$giveUpAt = null;
        }
        if (empty($res['ok'])) {
            return ['ok' => false, 'data' => null, 'error' => (string) ($res['error'] ?? 'no answer'), 'stage' => !empty($res['denied']) ? 'denied' : 'whm'];
        }
        $json = json_decode((string) $res['data'], true);
        $u = is_array($json) ? ($json['data']['uapi'] ?? null) : null;
        if (is_array($u) && isset($u['result']) && is_array($u['result'])) {
            $u = $u['result'];
        }
        if (!is_array($u)) {
            return ['ok' => false, 'data' => null, 'error' => 'WHM answered without a cPanel result', 'stage' => 'whm'];
        }
        if (empty($u['status'])) {
            $errors = array_filter((array) ($u['errors'] ?? []), 'is_string');

            return ['ok' => false, 'data' => null, 'error' => $errors ? implode('; ', $errors) : 'cPanel refused the function', 'stage' => 'cpanel'];
        }

        return ['ok' => true, 'data' => $u['data'] ?? null, 'error' => '', 'stage' => ''];
    }
}
