<?php
namespace SahdevCloud\Lib;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

use WHMCS\Database\Capsule;

/**
 * Runs one cPanel function as one customer's own cPanel user, through WHM (uapi_cpanel) with the key WHMCS already
 * holds for the server. cPanel keeps the call inside that account: nothing is installed on the server, no shell and
 * no root command is involved. AccountOps and AccountFixes decide which reads run; only AccountTransaction asks for
 * a change: a file's content, one setting (a site's PHP version, a PHP setting, its HTTPS redirect, its Node.js app
 * on or off), or one action that cannot be undone (act()).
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
        'Fileman::get_file_information', 'Fileman::get_file_content', 'Fileman::list_files',
        'LangPHP::php_get_installed_versions', 'LangPHP::php_ini_get_user_basic_directives', 'Mysql::list_databases',
    ];

    /** Every function change() will run. A name that is not here is refused before anything is sent. */
    const CHANGES = [
        'Fileman::save_file_content', 'Fileman::delete_file',
        'LangPHP::php_set_vhost_versions', 'LangPHP::php_ini_set_user_basic_directives', 'SSL::toggle_ssl_redirect_for_domains',
        'PassengerApps::enable_application', 'PassengerApps::disable_application', 'PassengerApps::ensure_deps',
        'SSL::start_autossl_check', 'Mysql::repair_database', 'Mysql::set_password',
    ];

    /** The root helper's functions (UAPI module SahdevHelper, lane C, 6.9.39) that only read, and those that change. */
    const HELPER_READS = ['about', 'logs', 'mail', 'procs', 'limits', 'owners'];
    const HELPER_CHANGES = ['handback', 'restore', 'stop', 'selftest', 'update', 'uninstall'];

    /** Seconds several reads sent together may take (Batch::strict). A ticket's looks give less when they have less. */
    const BATCH_TIMEOUT = 6;

    /** The PHP settings Sahdev may set for a site, each with the form its value must have. */
    const DIRECTIVES = [
        'memory_limit' => '/^(-1|[1-9]\d{0,4}[KMG]?)$/D',
        'max_execution_time' => '/^\d{1,5}$/D',
        'max_input_time' => '/^(-1|\d{1,5})$/D',
        'max_input_vars' => '/^[1-9]\d{0,5}$/D',
        'post_max_size' => '/^[1-9]\d{0,4}[KMG]?$/D',
        'upload_max_filesize' => '/^[1-9]\d{0,4}[KMG]?$/D',
    ];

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

    /**
     * Staff: the cPanel account that holds this site now, whoever the client is (see resolve()). The account carries
     * homedir, others (other accounts that also hold the site), dns (the address the public DNS gives) and on_dns.
     */
    public static function byDomain(string $host): ?array
    {
        return self::resolve($host, 0, microtime(true) + self::RESOLVE_SECONDS)['acct'];
    }

    /** The active cPanel service whose own domain is exactly $host, from WHMCS only (no call): "Test this server". */
    public static function serviceByDomain(string $host): ?array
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

    /** Seconds resolve() may spend asking cPanel which account holds a site. */
    const RESOLVE_SECONDS = 15;

    /** At most this many accounts are asked. */
    const RESOLVE_PROBES = 8;

    /** Seconds resolve() keeps for asking cPanel after the public DNS lookup, however long that took. */
    const RESOLVE_AFTER_DNS = 10;

    /** Test seam: function (string $host): string, the IPv4 address the public DNS gives ('' for none). */
    public static $dns = null;

    /** An array while one fix chat turn runs: resolve() answers each site once in that turn. Null: always ask. */
    public static $memo = null;

    /**
     * 6.9.44: which cPanel account holds $host now. A site can be an addon or alias domain of another service, and
     * after a move the old service often stays Active in WHMCS with the same domain, so the first row of tblhosting
     * is not the answer. Candidates (from tblhosting, never from text a customer or a model wrote): $clientId > 0,
     * that client's active services; 0 (staff), the services whose domain is $host or a parent of it plus the other
     * services of the clients who own those. cPanel's DomainInfo is asked on each, those on the server the public DNS
     * points to first. The account on that server wins; the other accounts that also answer are named.
     *
     * @return array{acct:?array,domain:?array,others:array,dns:string,error:string}
     */
    public static function resolve(string $host, int $clientId, float $stop): array
    {
        $host = self::hostOf($host);
        $key = $host . '|' . $clientId;
        if (is_array(self::$memo) && isset(self::$memo[$key])) {
            return self::$memo[$key];
        }
        $out = ['acct' => null, 'domain' => null, 'others' => [], 'dns' => '', 'error' => ''];
        if ($host === '' || !preg_match('/^(?=.{4,253}$)[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$/D', $host)) {
            $out['error'] = 'Enter a site name such as example.com.';

            return $out;
        }
        $cols = ['h.id as service_id', 'h.userid as client_id', 'h.domain as domain', 'h.username as cp_user', 'h.server as server_id',
            'h.dedicatedip as dedicatedip', 's.type as server_type', 's.hostname as hostname', 's.ipaddress as ipaddress', 's.secure as secure',
            's.port as port', 's.username as whm_user', 's.password as whm_pass', 's.accesshash as accesshash', 's.disabled as disabled'];
        $q = Capsule::table('tblhosting as h')->leftJoin('tblservers as s', 'h.server', '=', 's.id')->where('h.domainstatus', 'Active');
        if ($clientId > 0) {
            $q->where('h.userid', $clientId);
        } else {
            $labels = explode('.', $host);
            $parents = [];
            for ($i = 0; $i < count($labels) - 1; $i++) {
                $parents[] = implode('.', array_slice($labels, $i));
            }
            $owners = [];
            foreach (Capsule::table('tblhosting')->whereIn('domain', $parents)->where('domainstatus', 'Active')->limit(20)->get(['userid']) as $o) {
                $owners[] = (int) $o->userid;
            }
            $q = $owners ? $q->whereIn('h.userid', array_values(array_unique($owners))) : null;
        }
        $rows = $q ? self::rank($q->limit(50)->get($cols), $host, 50) : [];
        if (!$rows && $clientId > 0) {
            $out['error'] = 'No active cPanel hosting service was found for ' . $host . '.';

            return $out;
        }
        $dns = self::$dns !== null ? (string) (self::$dns)($host) : self::dnsAddress($host);
        $out['dns'] = $dns;
        // 6.9.56: a slow DNS answer on the WHMCS server once used up the whole time, so no account was asked at all
        // ("asked (0)"). Asking cPanel always gets its own seconds after the DNS lookup.
        $stop = max($stop, microtime(true) + self::RESOLVE_AFTER_DNS);
        // Those on the server the DNS points to first, then the ones whose own domain is the site; rank() kept the rest in order.
        $order = [];
        foreach ($rows as $i => $r) {
            $onDns = $dns !== '' && ($dns === trim((string) ($r['ipaddress'] ?? '')) || $dns === trim((string) ($r['dedicatedip'] ?? '')));
            $exact = strtolower(rtrim((string) ($r['domain'] ?? ''), '.')) === $host;
            $order[] = [($onDns ? 0 : 2) + ($exact ? 0 : 1), $i, $r, $onDns, $exact];
        }
        usort($order, static function ($a, $b) { return $a[0] === $b[0] ? $a[1] - $b[1] : $a[0] - $b[0]; });
        $found = [];
        $asked = 0;
        foreach ($order as $o) {
            list(, , $r, $onDns, $exact) = $o;
            // Once the site is found, only accounts that may still hold another copy are asked.
            if ($found && !$exact && !$onDns) continue;
            if ($asked >= self::RESOLVE_PROBES || microtime(true) + 1 > $stop) break;
            $asked++;
            $d = self::uapi($r, 'DomainInfo', 'single_domain_data', ['domain' => $host, 'return_https_redirect_status' => 1], $stop);
            if ($d['ok'] && is_array($d['data']) && trim((string) ($d['data']['homedir'] ?? '')) !== ''
                && strcasecmp((string) ($d['data']['user'] ?? $r['cp_user']), (string) $r['cp_user']) === 0) {
                $found[] = [$r, $d['data'], $onDns];
            }
        }
        // Staff: the site may have moved to an account of another client. WHM of the server the DNS points to says
        // which of its accounts holds it (one call); that account is then asked like the others.
        $onDnsFound = false;
        foreach ($found as $f) {
            $onDnsFound = $onDnsFound || $f[2];
        }
        if ($clientId <= 0 && $dns !== '' && !$onDnsFound && microtime(true) + 2 < $stop && ($r = self::ownerOnServer($host, $dns, $stop))) {
            $known = false;
            foreach ($found as $f) {
                $known = $known || (int) $f[0]['service_id'] === (int) $r['service_id'];
            }
            $d = $known ? ['ok' => false] : self::uapi($r, 'DomainInfo', 'single_domain_data', ['domain' => $host, 'return_https_redirect_status' => 1], $stop);
            if ($d['ok'] && is_array($d['data']) && trim((string) ($d['data']['homedir'] ?? '')) !== ''
                && strcasecmp((string) ($d['data']['user'] ?? $r['cp_user']), (string) $r['cp_user']) === 0) {
                $found[] = [$r, $d['data'], true];
            }
        }
        if (!$found) {
            $out['error'] = !$rows ? 'No active hosting service in WHMCS has the domain "' . $host . '", and no server in WHMCS that the public DNS points to holds it.'
                : 'None of the ' . ($clientId > 0 ? 'client\'s ' : '') . 'cPanel accounts Sahdev asked (' . $asked . ') holds ' . $host . '.';

            return $out;
        }
        $pick = 0;
        foreach ($found as $i => $f) {
            if ($f[2]) {
                $pick = $i;
                break;
            }
        }
        foreach ($found as $i => $f) {
            if ($i !== $pick) {
                $out['others'][] = ['cp_user' => (string) $f[0]['cp_user'], 'server' => trim((string) (($f[0]['hostname'] ?? '') ?: ($f[0]['ipaddress'] ?? ''))),
                    'service_id' => (int) $f[0]['service_id'], 'on_dns' => $f[2]];
            }
        }
        $acct = $found[$pick][0];
        $acct['homedir'] = rtrim((string) $found[$pick][1]['homedir'], '/');
        $acct['others'] = $out['others'];
        $acct['dns'] = $dns;
        $acct['on_dns'] = $found[$pick][2];
        $out['acct'] = $acct;
        $out['domain'] = $found[$pick][1];
        if (is_array(self::$memo)) {
            self::$memo[$key] = $out;
        }

        return $out;
    }

    /** One sentence per other account that also holds the site, for staff; '' when there is none. */
    public static function othersText(array $acct): string
    {
        $parts = [];
        foreach ((array) ($acct['others'] ?? []) as $o) {
            $parts[] = 'Also on cPanel account ' . $o['cp_user'] . ' on ' . $o['server'] . ($o['on_dns'] ? '.' : ', probably an old copy: the public DNS does not point to that server.');
        }
        if (empty($acct['on_dns']) && (string) ($acct['dns'] ?? '') !== '') {
            $parts[] = 'The public DNS gives ' . $acct['dns'] . ', which is not the server of ' . ($parts ? 'any of these accounts' : 'this account')
                . ', so the site may be served from somewhere else now.';
        }

        return implode(' ', $parts);
    }

    /** The site name in what staff or a customer typed: "https://www.example.com/shop/" gives "example.com". */
    public static function hostOf(string $typed): string
    {
        $typed = strtolower(trim($typed));
        $typed = preg_replace('~^[a-z][a-z0-9+.-]*://~', '', $typed);
        $typed = preg_replace('~[/?#].*$~s', '', $typed);
        $typed = preg_replace('~^[^@]*@|:\d+$~', '', $typed);

        return preg_replace('/^www\./', '', rtrim($typed, '.'));
    }

    /**
     * The active service of the cPanel account that WHM of the server at $ip says owns $host (getdomainowner, a read),
     * or null. Only servers WHMCS knows, and only a service WHMCS has for that account on that server.
     */
    private static function ownerOnServer(string $host, string $ip, float $stop): ?array
    {
        $server = Capsule::table('tblservers')->where('ipaddress', $ip)->where('type', 'cpanel')->where('disabled', 0)->first();
        if (!$server) {
            return null;
        }
        $whm = ['hostname' => $server->hostname, 'ipaddress' => $server->ipaddress, 'secure' => $server->secure, 'port' => $server->port];
        $giveUp = microtime(true) + self::CALL_TIMEOUT;
        ServerTelemetryService::$giveUpAt = min($stop, $giveUp);
        try {
            $res = ServerTelemetryService::callWhmApi(self::base($whm), 'getdomainowner?api.version=1&domain=' . rawurlencode($host), trim((string) $server->username),
                ServerTelemetryService::whmTokens($server->accesshash ?? ''), ServerTelemetryService::safeDecrypt($server->password ?? ''), null);
        } catch (\Throwable $e) {
            $res = ['ok' => false];
        } finally {
            ServerTelemetryService::$giveUpAt = null;
        }
        $json = !empty($res['ok']) ? json_decode((string) $res['data'], true) : null;
        $user = is_array($json) && (int) ($json['metadata']['result'] ?? 0) === 1 ? (string) ($json['data']['user'] ?? '') : '';
        if (!preg_match('/^[a-z0-9][a-z0-9_.-]{0,31}$/iD', $user)) {
            return null;
        }
        $rows = Capsule::table('tblhosting as h')->leftJoin('tblservers as s', 'h.server', '=', 's.id')
            ->where('h.username', $user)->where('h.server', (int) $server->id)->where('h.domainstatus', 'Active')->limit(1)
            ->get(['h.id as service_id', 'h.userid as client_id', 'h.domain as domain', 'h.username as cp_user', 'h.server as server_id', 'h.dedicatedip as dedicatedip',
                's.type as server_type', 's.hostname as hostname', 's.ipaddress as ipaddress', 's.secure as secure', 's.port as port', 's.username as whm_user',
                's.password as whm_pass', 's.accesshash as accesshash', 's.disabled as disabled']);
        $ranked = self::rank($rows, $host);

        return $ranked ? $ranked[0] : null;
    }

    private static function dnsAddress(string $host): string
    {
        static $seen = [];
        if (!isset($seen[$host])) {
            // One lookup per site per request: a fix chat turn, its survey and an apply all ask for the same name.
            $ip = @gethostbyname($host);
            $seen[$host] = is_string($ip) && $ip !== $host && filter_var($ip, FILTER_VALIDATE_IP) ? $ip : '';
        }

        return $seen[$host];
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

    private static function rank($rows, string $host, int $limit = 3): array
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

        return array_slice(array_map(static function ($x) { return $x[1]; }, $ranked), 0, $limit);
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
     * Several reads in one request (cPanel's Batch::strict), so a server that takes a second per request answers a
     * ticket's looks in time. Every read must be on READ_ONLY. cPanel stops at the first read that fails: the reads
     * after it come back as null and are asked one by one as before.
     *
     * @param array $calls list of [module, function, params]
     * @return array|null one uapi()-shaped answer or null per call, in order; null when the batch itself got no
     *                    usable answer ("stage" of that failure in $why)
     */
    public static function batch(array $acct, array $calls, float $stop, ?string &$why = null): ?array
    {
        $fields = [];
        foreach (array_values($calls) as $i => $c) {
            if (!in_array($c[0] . '::' . $c[1], self::READ_ONLY, true)) {
                $why = 'refused';

                return null;
            }
            $fields['command-' . $i] = json_encode(isset($c[2]) && $c[2] ? [$c[0], $c[1], (object) $c[2]] : [$c[0], $c[1]]);
        }
        if (!$fields) {
            return [];
        }
        $r = self::send($acct, 'Batch', 'strict', $fields, $stop, false, self::BATCH_TIMEOUT);
        if (!$r['ok'] || !is_array($r['data'])) {
            $why = $r['ok'] ? 'cpanel' : $r['stage'];

            return null;
        }
        $out = [];
        foreach (array_keys(array_values($calls)) as $i) {
            $one = $r['data'][$i] ?? null;
            if (!is_array($one)) {
                $out[] = null;
            } elseif (!empty($one['status'])) {
                $out[] = ['ok' => true, 'data' => $one['data'] ?? null, 'error' => '', 'stage' => ''];
            } else {
                $errors = array_filter((array) ($one['errors'] ?? []), 'is_string');
                $out[] = ['ok' => false, 'data' => null, 'error' => $errors ? implode('; ', $errors) : 'cPanel refused the function', 'stage' => 'cpanel'];
            }
        }

        return $out;
    }

    /**
     * One action that cannot be undone (AccountTransaction::act): restart a Node.js app, install its packages, run the
     * free certificate check, repair a database. Values were checked by AccountTransaction before this is called.
     *
     * @param array $target kind "node_restart" (app), "node_deps" (app_path), "autossl", "db_repair" (name)
     * @return array uapi()'s shape
     */
    public static function act(array $acct, array $target, float $stop = 0): array
    {
        switch ((string) ($target['kind'] ?? '')) {
            case 'node_restart':
                $off = self::change($acct, 'PassengerApps', 'disable_application', ['name' => (string) $target['app']], $stop);
                if (!$off['ok']) {
                    return $off;
                }

                return self::change($acct, 'PassengerApps', 'enable_application', ['name' => (string) $target['app']], $stop);
            case 'node_deps':
                return self::change($acct, 'PassengerApps', 'ensure_deps', ['type' => 'npm', 'app_path' => (string) $target['app_path']], $stop);
            case 'autossl':
                return self::change($acct, 'SSL', 'start_autossl_check', [], $stop);
            case 'db_repair':
                return self::change($acct, 'Mysql', 'repair_database', ['name' => (string) $target['name']], $stop);
            case 'db_password':
                // 6.9.48: the password WordPress already uses, read now from its settings file. It goes only to cPanel,
                // in the body of the change: never into the record, a log, the AI or Cloud.
                $f = self::fileGet($acct, (string) $target['dir'], 'wp-config.php', $stop);
                $pw = $f['ok'] ? AccountOps::wpPassword((string) $f['bytes'], (string) $target['user']) : null;
                if ($pw === null) {
                    return ['ok' => false, 'data' => null, 'error' => 'wp-config.php no longer names this user with a password.', 'stage' => 'refused'];
                }

                return self::change($acct, 'Mysql', 'set_password', ['user' => (string) $target['user'], 'password' => $pw], $stop);
        }

        return ['ok' => false, 'data' => null, 'error' => 'Not an action Sahdev takes.', 'stage' => 'refused'];
    }

    /**
     * One change as the account's own cPanel user, sent once (a POST, so file content never sits in a URL). The
     * answer has uapi()'s shape. Deleting is allowed for Sahdev's own server test file only.
     */
    /**
     * 6.9.56: the one path delete_file may remove besides the server test's file, set by AccountTransaction only while
     * it undoes a start page it created itself.
     */
    public static $deleting = '';

    /** The names in a Fileman::list_files answer (one list, or "dirs" and "files"); null when it is not understood. */
    public static function listNames($data): ?array
    {
        if (!is_array($data)) {
            return null;
        }
        $entries = isset($data['files']) || isset($data['dirs']) ? array_merge((array) ($data['dirs'] ?? []), (array) ($data['files'] ?? [])) : $data;
        $names = [];
        foreach ($entries as $e) {
            if (is_array($e) && isset($e['file'])) {
                $names[] = basename((string) $e['file']);
            }
        }

        return $entries && !$names ? null : $names;
    }

    public static function change(array $acct, string $module, string $func, array $params, float $stop = 0): array
    {
        $name = $module . '::' . $func;
        if (!in_array($name, self::CHANGES, true)
            || ($name === 'Fileman::delete_file' && basename((string) ($params['path'] ?? '')) !== self::SELFTEST_FILE
                && (self::$deleting === '' || (string) ($params['path'] ?? '') !== self::$deleting))) {
            return ['ok' => false, 'data' => null, 'error' => 'Not an allowed account change: ' . $name, 'stage' => 'refused'];
        }

        return self::send($acct, $module, $func, $params, $stop, true);
    }

    /**
     * One call to the root helper as the account's own user. The cPanel username always travels with it, as the
     * helper requires; $otherUser sends "root" instead, which only "Test the root helper" does, to see it refused.
     * The answer has uapi()'s shape.
     */
    public static function helper(array $acct, string $func, array $params = [], float $stop = 0, bool $otherUser = false): array
    {
        $change = in_array($func, self::HELPER_CHANGES, true);
        if (!$change && !in_array($func, self::HELPER_READS, true)) {
            return ['ok' => false, 'data' => null, 'error' => 'Not an allowed root helper call: ' . $func, 'stage' => 'refused'];
        }
        $params['user'] = $otherUser ? 'root' : (string) $acct['cp_user'];

        return self::send($acct, 'SahdevHelper', $func, $params, $stop, $change, AccountHelper::CALL_SECONDS);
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

    /**
     * True when Sahdev can set this value for this setting. A change is only started when both the new value and
     * the value it replaces pass: a value that cannot be set again cannot be put back.
     *
     * @param array $target kind "php_version" (vhost), "php_ini" (vhost, directive) or "https" (domain, domains)
     */
    public static function settingAccepts(array $target, string $value): bool
    {
        switch ((string) ($target['kind'] ?? '')) {
            case 'php_version':
                return preg_match('/^[a-z][a-z0-9._-]{1,31}$/iD', $value) === 1;
            case 'php_ini':
                $form = self::DIRECTIVES[(string) ($target['directive'] ?? '')] ?? null;

                return $form !== null && preg_match($form, $value) === 1;
            case 'https':
            case 'node_app':
                return $value === '0' || $value === '1';
            case 'mode':
                // 6.9.38: permissions as stat shows them, without the setuid, setgid and sticky bits.
                return preg_match('/^[0-7]{3}$/D', $value) === 1;
            case 'owner':
                // 6.9.39: "user:group" as the root helper names them (a number when the name is unknown).
                return preg_match('/^[A-Za-z0-9_.-]{1,32}:[A-Za-z0-9_.-]{1,32}$/D', $value) === 1;
        }

        return false;
    }

    /**
     * The account's login shell, from WHM (accountsummary). Lane B logs in only when it is a real shell.
     *
     * @return array{ok:bool,shell:string,error:string}
     */
    public static function shell(array $acct, float $stop = 0): array
    {
        $giveUp = microtime(true) + self::CALL_TIMEOUT;
        ServerTelemetryService::$giveUpAt = $stop > 0 ? min($stop, $giveUp) : $giveUp;
        try {
            $res = ServerTelemetryService::callWhmApi(self::base($acct), 'accountsummary?api.version=1&user=' . rawurlencode((string) $acct['cp_user']),
                trim((string) ($acct['whm_user'] ?? '')), ServerTelemetryService::whmTokens($acct['accesshash'] ?? ''), ServerTelemetryService::safeDecrypt($acct['whm_pass'] ?? ''), null);
        } finally {
            ServerTelemetryService::$giveUpAt = null;
        }
        if (empty($res['ok'])) {
            return ['ok' => false, 'shell' => '', 'error' => (string) ($res['error'] ?? 'no answer')];
        }
        $json = json_decode((string) $res['data'], true);
        $row = is_array($json) ? ($json['data']['acct'][0] ?? null) : null;
        if (!is_array($row) || (int) ($json['metadata']['result'] ?? 0) !== 1 || strcasecmp((string) ($row['user'] ?? ''), (string) $acct['cp_user']) !== 0) {
            return ['ok' => false, 'shell' => '', 'error' => 'WHM did not describe this account'];
        }

        return ['ok' => true, 'shell' => (string) ($row['shell'] ?? ''), 'error' => ''];
    }

    /**
     * A setting's current value as text, in fileGet()'s shape ("bytes" is the value).
     *
     * @return array{ok:bool,bytes:?string,error:string,stage:string}
     */
    public static function settingGet(array $acct, array $target, float $stop = 0): array
    {
        $no = static function (string $error, string $stage = 'cpanel') {
            return ['ok' => false, 'bytes' => null, 'error' => $error, 'stage' => $stage];
        };
        $kind = (string) ($target['kind'] ?? '');
        $value = null;
        if ($kind === 'php_version') {
            $r = self::uapi($acct, 'LangPHP', 'php_get_vhost_versions', [], $stop);
            foreach ($r['ok'] && is_array($r['data']) ? $r['data'] : [] as $v) {
                if (is_array($v) && strcasecmp((string) ($v['vhost'] ?? ''), (string) $target['vhost']) === 0) {
                    $value = (string) ($v['version'] ?? '');
                }
            }
        } elseif ($kind === 'php_ini') {
            $r = self::uapi($acct, 'LangPHP', 'php_ini_get_user_basic_directives', ['type' => 'vhost', 'vhost' => (string) $target['vhost']], $stop);
            foreach ($r['ok'] && is_array($r['data']) ? (array) ($r['data']['directives'] ?? []) : [] as $d) {
                if (is_array($d) && (string) ($d['key'] ?? '') === (string) $target['directive'] && is_scalar($d['value'] ?? null)) {
                    $value = (string) $d['value'];
                }
            }
        } elseif ($kind === 'https') {
            $r = self::uapi($acct, 'DomainInfo', 'single_domain_data', ['domain' => (string) $target['domain'], 'return_https_redirect_status' => 1], $stop);
            if ($r['ok'] && is_array($r['data']) && isset($r['data']['is_https_redirecting'])) {
                $value = !empty($r['data']['is_https_redirecting']) ? '1' : '0';
            }
        } elseif ($kind === 'node_app') {
            $r = self::uapi($acct, 'PassengerApps', 'list_applications', [], $stop);
            foreach ($r['ok'] && is_array($r['data']) ? $r['data'] : [] as $app) {
                if (is_array($app) && (string) ($app['name'] ?? '') === (string) $target['app']) {
                    $value = !empty($app['enabled']) && $app['enabled'] !== 'false' ? '1' : '0';
                }
            }
        } else {
            return $no('Not a setting Sahdev reads: ' . $kind, 'refused');
        }
        if (!$r['ok']) {
            return $no($r['error'], $r['stage']);
        }

        return $value === null ? $no('cPanel answered without this setting') : ['ok' => true, 'bytes' => $value, 'error' => '', 'stage' => ''];
    }

    /** Sets one setting to a value settingAccepts() passes. The answer has uapi()'s shape. */
    public static function settingPut(array $acct, array $target, string $value, float $stop = 0): array
    {
        if (!self::settingAccepts($target, $value)) {
            return ['ok' => false, 'data' => null, 'error' => 'Not a value Sahdev sets for this setting.', 'stage' => 'refused'];
        }
        switch ((string) $target['kind']) {
            case 'php_version':
                return self::change($acct, 'LangPHP', 'php_set_vhost_versions', ['version' => $value, 'vhost' => (string) $target['vhost']], $stop);
            case 'php_ini':
                return self::change($acct, 'LangPHP', 'php_ini_set_user_basic_directives',
                    ['type' => 'vhost', 'vhost' => (string) $target['vhost'], 'directive' => $target['directive'] . ':' . $value], $stop);
            case 'node_app':
                return self::change($acct, 'PassengerApps', $value === '1' ? 'enable_application' : 'disable_application', ['name' => (string) $target['app']], $stop);
            default:
                return self::change($acct, 'SSL', 'toggle_ssl_redirect_for_domains', ['domains' => (string) $target['domains'], 'state' => $value], $stop);
        }
    }

    /** @param int $seconds the most this request may take; 0: CALL_TIMEOUT for a read, CHANGE_TIMEOUT for a change */
    private static function base(array $acct): string
    {
        $secure = !isset($acct['secure']) || in_array($acct['secure'], ['on', '1', 1, true], true);
        $port = !empty($acct['port']) ? (int) $acct['port'] : ServerTelemetryService::getDefaultServerPort('cpanel', $secure);
        $host = trim((string) (($acct['hostname'] ?? '') ?: ($acct['ipaddress'] ?? '')));

        return ($secure ? 'https://' : 'http://') . $host . ':' . $port . '/json-api/';
    }

    private static function send(array $acct, string $module, string $func, array $params, float $stop, bool $change, int $seconds = 0): array
    {
        $baseUrl = self::base($acct);
        $fields = ['api.version' => 1, 'cpanel.user' => (string) $acct['cp_user'], 'cpanel.module' => $module, 'cpanel.function' => $func];
        foreach ($params as $k => $v) {
            $fields[(string) $k] = (string) $v;
        }
        $query = http_build_query($fields, '', '&', PHP_QUERY_RFC3986);
        $giveUp = microtime(true) + ($seconds > 0 ? $seconds : ($change ? self::CHANGE_TIMEOUT : self::CALL_TIMEOUT));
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
