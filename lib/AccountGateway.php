<?php
namespace SahdevCloud\Lib;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

use WHMCS\Database\Capsule;

/**
 * Runs one cPanel function as one customer's own cPanel user, through WHM (uapi_cpanel) with the key WHMCS already
 * holds for the server. cPanel keeps the call inside that account: nothing is installed on the server, no shell and
 * no root command is involved. AccountOps decides which reads run; only AccountTransaction asks for a change.
 */
class AccountGateway
{
    /** Seconds one read may take: a ticket reply waits on it. */
    const CALL_TIMEOUT = 5;

    /** Seconds one change may take. */
    const CHANGE_TIMEOUT = 20;

    /** Every function uapi() will run. All of them only read. A name that is not here is refused. */
    const READ_ONLY = [
        'DomainInfo::single_domain_data', 'Stats::get_site_errors', 'LangPHP::php_get_vhost_versions',
        'PassengerApps::list_applications', 'SSL::installed_hosts', 'Quota::get_local_quota_info',
        'Fileman::get_file_information', 'Fileman::get_file_content',
    ];

    /** Every function change() will run. A name that is not here is refused before anything is sent. */
    const CHANGES = ['Fileman::save_file_content', 'Fileman::delete_file'];

    /** The one file Sahdev may delete: its own server test file. */
    const SELFTEST_FILE = '.sahdev-server-test';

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

    /** The active cPanel service with this id: how a journal line finds its account again for an undo. */
    public static function byService(int $serviceId): ?array
    {
        $rows = Capsule::table('tblhosting as h')->leftJoin('tblservers as s', 'h.server', '=', 's.id')
            ->where('h.id', $serviceId)->where('h.domainstatus', 'Active')->limit(1)
            ->get(['h.id as service_id', 'h.userid as client_id', 'h.domain as domain', 'h.username as cp_user', 'h.server as server_id',
                's.type as server_type', 's.hostname as hostname', 's.ipaddress as ipaddress', 's.secure as secure',
                's.port as port', 's.username as whm_user', 's.password as whm_pass', 's.accesshash as accesshash',
                's.disabled as disabled']);
        $ranked = self::rank($rows, '');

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

        return self::send($acct, $module, $func, $params, $stop, false);
    }

    /**
     * One change as the account's own cPanel user, sent once (a POST, so file content never sits in a URL). The
     * answer has uapi()'s shape. Deleting is allowed for Sahdev's own server test file only.
     */
    public static function change(array $acct, string $module, string $func, array $params, float $stop = 0): array
    {
        $name = $module . '::' . $func;
        if (!in_array($name, self::CHANGES, true)
            || ($name === 'Fileman::delete_file' && basename((string) ($params['path'] ?? '')) !== self::SELFTEST_FILE)) {
            return ['ok' => false, 'data' => null, 'error' => 'Not an allowed account change: ' . $name, 'stage' => 'refused'];
        }

        return self::send($acct, $module, $func, $params, $stop, true);
    }

    /**
     * A file's exact bytes. cPanel is told the file is ISO-8859-1, a character set in which every byte is one
     * character, so no byte changes on the way and the copy that is saved is the file that was there.
     *
     * @return array{ok:bool,bytes:?string,error:string,stage:string}
     */
    public static function fileGet(array $acct, string $dir, string $file, float $stop = 0): array
    {
        $r = self::uapi($acct, 'Fileman', 'get_file_content', ['dir' => $dir, 'file' => $file, 'from_charset' => 'ISO-8859-1',
            'to_charset' => 'UTF-8', 'update_html_document_encoding' => 0], $stop);
        if (!$r['ok']) {
            return ['ok' => false, 'bytes' => null, 'error' => $r['error'], 'stage' => $r['stage']];
        }
        if (!is_array($r['data']) || !isset($r['data']['content']) || !is_string($r['data']['content'])) {
            return ['ok' => false, 'bytes' => null, 'error' => 'cPanel answered without the file content', 'stage' => 'cpanel'];
        }

        return ['ok' => true, 'bytes' => mb_convert_encoding($r['data']['content'], 'ISO-8859-1', 'UTF-8'), 'error' => '', 'stage' => ''];
    }

    /** Writes exactly these bytes to a file (see fileGet). cPanel must refuse rather than save in another character set. */
    public static function filePut(array $acct, string $dir, string $file, string $bytes, float $stop = 0): array
    {
        return self::change($acct, 'Fileman', 'save_file_content', ['dir' => $dir, 'file' => $file,
            'content' => mb_convert_encoding($bytes, 'UTF-8', 'ISO-8859-1'), 'from_charset' => 'UTF-8', 'to_charset' => 'ISO-8859-1', 'fallback' => 0], $stop);
    }

    private static function send(array $acct, string $module, string $func, array $params, float $stop, bool $change): array
    {
        $secure = !isset($acct['secure']) || in_array($acct['secure'], ['on', '1', 1, true], true);
        $port = !empty($acct['port']) ? (int) $acct['port'] : ServerTelemetryService::getDefaultServerPort('cpanel', $secure);
        $host = trim((string) (($acct['hostname'] ?? '') ?: ($acct['ipaddress'] ?? '')));
        $baseUrl = ($secure ? 'https://' : 'http://') . $host . ':' . $port . '/json-api/';
        $fields = ['api.version' => 1, 'cpanel.user' => (string) $acct['cp_user'], 'cpanel.module' => $module, 'cpanel.function' => $func];
        foreach ($params as $k => $v) {
            $fields[(string) $k] = (string) $v;
        }
        $query = http_build_query($fields, '', '&', PHP_QUERY_RFC3986);
        $giveUp = microtime(true) + ($change ? self::CHANGE_TIMEOUT : self::CALL_TIMEOUT);
        ServerTelemetryService::$giveUpAt = $stop > 0 ? min($stop, $giveUp) : $giveUp;
        try {
            $res = ServerTelemetryService::callWhmApi($baseUrl, $change ? 'uapi_cpanel' : 'uapi_cpanel?' . $query, trim((string) ($acct['whm_user'] ?? '')),
                ServerTelemetryService::whmTokens($acct['accesshash'] ?? ''), ServerTelemetryService::safeDecrypt($acct['whm_pass'] ?? ''), $change ? $query : null);
            if ($change && is_array(ServerTelemetryService::$trace) && ServerTelemetryService::$trace) {
                // The fields of a change travel in the body; the list of calls still says which function ran.
                ServerTelemetryService::$trace[count(ServerTelemetryService::$trace) - 1]['call'] .= ' (POST ' . $module . '::' . $func . ')';
            }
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
