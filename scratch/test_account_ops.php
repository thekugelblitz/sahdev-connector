<?php
/**
 * Account looks (lib/AccountGateway.php, lib/AccountOps.php), offline: ServerTelemetryService::$curl plays WHM, so no
 * server is contacted. Covers who may be read (only the asking client's own cPanel services), the read-only function
 * list, secret removal, the file size cap, old log lines, the time budget and the staff "Try it" result.
 *
 *   php scratch/test_account_ops.php
 */
namespace WHMCS\Database {
    class Capsule
    {
        public static $db;
        public static function table($name) { return new Query($name); }
    }
    class Query
    {
        private $table; private $joins = ''; private $filters = []; private $params = []; private $limit = 1000;
        public function __construct($name) { $this->table = $name; }
        public function leftJoin($table, $a, $op, $b) { $this->joins .= " LEFT JOIN $table ON $a $op $b"; return $this; }
        public function where($column, $value) { $this->filters[] = "$column = ?"; $this->params[] = $value; return $this; }
        public function limit($n) { $this->limit = $n; return $this; }
        public function get($fields = ['*'])
        {
            $q = Capsule::$db->prepare('SELECT ' . implode(',', $fields) . ' FROM ' . $this->table . $this->joins
                . ($this->filters ? ' WHERE ' . implode(' AND ', $this->filters) : '') . ' LIMIT ' . $this->limit);
            $q->execute($this->params);

            return $q->fetchAll(\PDO::FETCH_OBJ);
        }
        public function first() { return $this->limit(1)->get()[0] ?? null; }
    }
}
namespace {
    define('WHMCS', true);
    require __DIR__ . '/../autoload.php';

    use WHMCS\Database\Capsule as DB;
    use SahdevCloud\Lib\AccountGateway as G;
    use SahdevCloud\Lib\AccountOps as Ops;
    use SahdevCloud\Lib\ServerTelemetryService as S;

    $count = 0;
    function expect($ok, $name) { global $count; $count++; if (!$ok) { fwrite(STDERR, "FAIL: $name\n"); exit(1); } }

    DB::$db = new PDO('sqlite::memory:');
    DB::$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    DB::$db->exec('CREATE TABLE tblsahdevcli_settings (id INTEGER, compliance_mode INTEGER, pii_scrub_enabled INTEGER)');
    DB::$db->exec('INSERT INTO tblsahdevcli_settings VALUES (1,0,0)');
    DB::$db->exec('CREATE TABLE tblservers (id INTEGER PRIMARY KEY, type TEXT, hostname TEXT, ipaddress TEXT, secure TEXT, port INTEGER, username TEXT, password TEXT, accesshash TEXT, disabled INTEGER)');
    // Not real credentials: the fake WHM below accepts anything.
    DB::$db->exec("INSERT INTO tblservers VALUES (1,'cpanel','web1.example.net','192.0.2.10','on',NULL,'root','fake-password-for-tests','fake-token-for-tests',0),"
        . "(2,'plesk','plesk.example.net','192.0.2.11','on',NULL,'admin','fake-password-for-tests','',0),"
        . "(3,'cpanel','old.example.net','192.0.2.12','on',NULL,'root','fake-password-for-tests','',1)");
    DB::$db->exec('CREATE TABLE tblhosting (id INTEGER, userid INTEGER, domain TEXT, username TEXT, domainstatus TEXT, server INTEGER)');
    DB::$db->exec("INSERT INTO tblhosting VALUES (10,1,'example.com','alice','Active',1),(11,1,'second.example.org','alice2','Active',1),"
        . "(12,1,'onplesk.example.org','alicep','Active',2),(13,1,'olddisabled.example.org','aliceo','Active',3),(14,1,'gone.example.org','aliceg','Terminated',1),"
        . "(15,1,'odd.example.org','ali ce;rm','Active',1),(20,2,'secret.example.net','bob','Active',1)");

    $now = time();
    $apache = static function ($at, $text) {
        return ['date' => $at, 'entry' => '[' . date('D M d H:i:s', $at) . '.123456 ' . date('Y', $at) . '] [proxy_fcgi:error] [pid 4242:tid 7] [client 203.0.113.9:44310] ' . $text];
    };
    $home = '/home/alice';
    $files = [
        "$home/public_html/error_log" => ['size' => 900, 'mtime' => $now - 120, 'content' =>
            '[' . gmdate('d-M-Y H:i:s', $now - 300) . " UTC] PHP Fatal error:  Uncaught Error: Class \"Foo\" not found in $home/public_html/wp-content/plugins/badplugin/main.php:12\n"
            . "Stack trace:\n#0 $home/public_html/wp-settings.php(471): include_once()\n  thrown in $home/public_html/wp-content/plugins/badplugin/main.php on line 12\n"],
        "$home/public_html/.htaccess" => ['size' => 160, 'mtime' => $now - 3600, 'content' =>
            "# managed by the customer\nRewriteEngine On\nSetEnv PAYMENT_API_KEY sk-not-a-real-key-123\nRequestHeader set X-Upstream-Auth not-a-real-header-secret\nRewriteRule ^old$ /new [R=301,L]\n"],
        "$home/shop/stderr.log" => ['size' => 300, 'mtime' => $now - 30, 'content' =>
            "Error: Cannot find module 'express'\nRequire stack:\n- $home/shop/app.js\nError: Cannot find module 'express'\n"],
    ];
    $world = ['down' => false, 'deny' => '', 'big_error_log' => false,
        'alice' => [
            'DomainInfo::single_domain_data' => static function ($q) use ($home) {
                return $q['domain'] === 'example.com' ? ['user' => 'alice', 'homedir' => $home, 'documentroot' => "$home/public_html/", 'type' => 'main_domain', 'is_https_redirecting' => 1] : null;
            },
            'Stats::get_site_errors' => static function ($q) use ($apache, $now, $home) {
                // Newest first, as a panel may give them: the looks must still end on the newest line.
                return [
                    $apache($now - 60, "AH01071: Got error 'PHP message: PHP Fatal error:  Allowed memory size of 134217728 bytes exhausted (tried to allocate 20480 bytes) in $home/public_html/index.php on line 9'"),
                    $apache($now - 90, 'AH01071: Got error \'PHP message: PHP Warning:  mysqli_connect(): login failed, password=hunter2-not-real\''),
                    $apache($now - 100, 'AH01630: repeated line'), $apache($now - 110, 'AH01630: repeated line'), $apache($now - 120, 'AH01630: repeated line'),
                    $apache($now - 3 * 86400, 'ModSecurity: Access denied with code 403 (phase 2)'),
                ];
            },
            'Fileman::get_file_information' => static function ($q) use (&$files, &$world) {
                $f = $files[$q['path']] ?? null;
                if ($f === null) return ['exists' => 0, 'size' => 0, 'type' => 'file', 'path' => $q['path']];
                $big = $world['big_error_log'] && substr($q['path'], -9) === 'error_log';

                return ['exists' => 1, 'type' => 'file', 'size' => $big ? 5 * 1048576 : $f['size'], 'mtime' => $f['mtime'], 'path' => $q['path']];
            },
            'Fileman::get_file_content' => static function ($q) use (&$files) {
                $f = $files[$q['dir'] . '/' . $q['file']] ?? null;

                return $f === null ? null : ['content' => $f['content'], 'dir' => $q['dir'], 'filename' => $q['file']];
            },
            'LangPHP::php_get_vhost_versions' => [['vhost' => 'example.com', 'version' => 'ea-php81', 'php_fpm' => 1, 'documentroot' => "$home/public_html", 'php_fpm_pool_parms' => ['pm_max_children' => 5]]],
            'PassengerApps::list_applications' => ['shop' => ['name' => 'shop', 'domain' => 'example.com', 'base_uri' => '/shop', 'path' => "$home/shop", 'enabled' => 0,
                'deployment_mode' => 'production', 'envvars' => ['STRIPE_SECRET' => 'not-a-real-env-secret']]],
            'SSL::installed_hosts' => [['servername' => 'example.com', 'certificate' => ['domains' => ['example.com', 'mail.example.com'], 'not_after' => $now - 5 * 86400 - 60,
                'is_self_signed' => 0, 'is_autossl' => 1, 'issuer.organizationName' => "Let's Encrypt", 'modulus' => 'abcdef']]],
            'Quota::get_local_quota_info' => ['byte_limit' => 1073741824, 'bytes_used' => 1063741824, 'inode_limit' => 0, 'inodes_used' => 1035],
        ],
        'bob' => ['DomainInfo::single_domain_data' => static function ($q) { return ['user' => 'bob', 'homedir' => '/home/bob', 'documentroot' => '/home/bob/public_html', 'type' => 'main_domain']; }],
    ];
    $calls = [];
    S::$curl = static function ($url, $headers) use (&$calls, &$world) {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $q); // "cpanel.user" arrives as cpanel_user
        $fn = $q['cpanel_module'] . '::' . $q['cpanel_function'];
        $calls[] = [$q['cpanel_user'], $fn, $url];
        if ($world['down']) return [false, 0, 'Connection timed out'];
        if ($world['deny'] === $fn) return [json_encode(['metadata' => ['result' => 0, 'reason' => 'Failed to load module']]), 200, ''];
        $answer = $world[$q['cpanel_user']][$fn] ?? null;
        if ($answer instanceof \Closure) $answer = $answer($q);
        $uapi = $answer === null ? ['status' => 0, 'errors' => ['That is not available on this account.'], 'data' => null] : ['status' => 1, 'errors' => null, 'data' => $answer];

        return [json_encode(['metadata' => ['result' => 1, 'reason' => 'OK'], 'data' => ['uapi' => $uapi]]), 200, ''];
    };
    $functions = static function () use (&$calls) { return array_values(array_unique(array_column($calls, 1))); };
    $users = static function () use (&$calls) { return array_values(array_unique(array_column($calls, 0))); };
    $tools = static function (array $out) { return array_column($out['checks'], 'tool'); };
    $evidence = static function (array $out, string $tool) { foreach ($out['checks'] as $c) if ($c['tool'] === $tool) return $c['evidence']; return ''; };

    // 1. Only reads, and only the listed ones.
    $alice = G::candidates('example.com', 1)[0];
    $r = G::uapi($alice, 'Fileman', 'save_file_content', ['dir' => '/home/alice', 'file' => 'x', 'content' => 'y']);
    expect(!$r['ok'] && $r['stage'] === 'refused' && $calls === [], 'A function that is not on the read list is refused before any request');
    expect(!G::uapi($alice, 'Email', 'list_pops')['ok'] && $calls === [], 'A read that is not on the list is refused too');
    foreach (G::READ_ONLY as $name) {
        expect(preg_match('/::(get_|list_|installed_|single_domain_data$|php_get_|php_ini_get_)/', $name) === 1, 'The read list holds only read functions: ' . $name);
    }
    expect(S::$giveUpAt === null, 'The per-call time limit is cleared after a call');

    // 2. Whose account: only the asking client's own active cPanel services.
    expect(array_column(G::candidates('example.com', 1), 'cp_user') === ['alice', 'alice2'], 'Own services, the matching domain first; Plesk, disabled server, terminated service and an odd username are left out');
    expect(array_column(G::candidates('shop.second.example.org', 1), 'cp_user') === ['alice2', 'alice'], 'A subdomain puts its parent service first');
    expect(G::candidates('example.com', 0) === [] && G::candidates('example.com', 99) === [], 'No client, or a client without services: nobody to read');
    $out = Ops::bundle('secret.example.net', 1, 'web', microtime(true) + 20);
    expect($out['checks'] === [] && !in_array('bob', $users(), true) && $functions() === ['DomainInfo::single_domain_data'], 'Another client\'s domain: only the asker\'s accounts are asked, cPanel says no, nothing is read: ' . json_encode($users()));
    $calls = [];
    $out = Ops::bundle('example.com', 0, 'web', microtime(true) + 20);
    expect($out['checks'] === [] && $calls === [] && $out['note'] !== '', 'A guest (no client) gets no looks and no request is sent');
    $out = Ops::bundle('192.0.2.10', 1, 'web', microtime(true) + 20);
    expect($out['checks'] === [] && $calls === [], 'An IP address is not looked up');
    expect(Ops::bundle('example.com', 1, 'dns', microtime(true) + 20)['checks'] === [] && $calls === [], 'A DNS question needs no account look');

    // 3. A website question: every look, findings first, secrets and visitors removed.
    $out = Ops::bundle('www.Example.com', 1, 'web', microtime(true) + 20);
    expect($tools($out) === ['account_findings', 'account_domain', 'account_site_errors', 'account_php_error_log', 'account_htaccess', 'account_php', 'account_node_apps', 'account_node_log', 'account_quota'], 'The looks of a website question, in order: ' . json_encode($tools($out)));
    expect($users() === ['alice'] && $out['account'] === 'alice', 'Every read ran as the client\'s own cPanel user');
    $all = json_encode($out);
    foreach (['hunter2', 'sk-not-a-real-key', 'not-a-real-header-secret', 'not-a-real-env-secret', '203.0.113.9', 'fake-token-for-tests', 'fake-password-for-tests', 'pid 4242'] as $secret) {
        expect(strpos($all, $secret) === false, 'Not in the findings: ' . $secret);
    }
    $found = $evidence($out, 'account_findings');
    foreach (['PHP ran out of memory', 'cannot find the module express', 'switched off', 'nearly full (99%)'] as $text) {
        expect(strpos($found, $text) !== false, 'Finding: ' . $text . ' in ' . $found);
    }
    expect(strpos($found, 'ModSecurity') === false, 'A three-day-old line is not a finding');
    $site = $evidence($out, 'account_site_errors');
    expect(strpos($site, 'repeated line (3 times)') !== false && strpos($site, '1 older lines left out') !== false, 'Repeats are folded and old lines left out: ' . $site);
    expect(strpos($site, 'Allowed memory size') > strpos($site, 'repeated line'), 'The newest line comes last, whatever order the panel gave');
    $log = $evidence($out, 'account_php_error_log');
    expect(strpos($log, 'badplugin/main.php:12') !== false && strpos($log, 'Stack trace') === false && strpos($log, '#0 ') === false, 'The error_log line without its stack trace: ' . $log);
    $ht = $evidence($out, 'account_htaccess');
    expect(strpos($ht, 'SetEnv PAYMENT_API_KEY [hidden]') !== false && strpos($ht, 'RewriteRule ^old$ /new') !== false && strpos($ht, 'managed by') === false, '.htaccess keeps its rules, hides set values, drops comments: ' . $ht);
    expect(strpos($evidence($out, 'account_php'), 'ea-php81') !== false && strpos($evidence($out, 'account_domain'), 'Redirect to HTTPS: on') !== false, 'PHP version and HTTPS redirect are reported');
    foreach ($calls as $call) expect(strpos($call[2], 'fake-token-for-tests') === false && strpos($call[2], 'cpanel.user=alice') !== false, 'The key is never in a URL, and every URL names the customer\'s user');

    // 4. The rule for WordPress names the plugin (only when memory is not the cause: one PHP finding at a time).
    $files["$home/public_html/error_log"]['mtime'] = $now - 10;
    $keep = $world['alice']['Stats::get_site_errors'];
    $world['alice']['Stats::get_site_errors'] = [];
    $out = Ops::bundle('example.com', 1, 'web', microtime(true) + 20);
    expect(strpos($evidence($out, 'account_findings'), 'A WordPress plugin stops the page: badplugin.') !== false, 'WordPress plugin named: ' . $evidence($out, 'account_findings'));
    expect(strpos($evidence($out, 'account_site_errors'), 'no lines in the last 24 hours') !== false, 'An empty error log is said so');
    $world['alice']['Stats::get_site_errors'] = $keep;

    // 5. A large or stale log is not fetched.
    $world['big_error_log'] = true; $calls = [];
    $out = Ops::bundle('example.com', 1, 'web', microtime(true) + 20);
    $fetched = array_filter($calls, static function ($c) { return $c[1] === 'Fileman::get_file_content' && strpos($c[2], 'file=error_log') !== false; });
    expect(!$fetched && strpos($evidence($out, 'account_php_error_log'), 'too large to read through the panel') !== false, 'A 5 MB error_log is reported, not downloaded');
    $world['big_error_log'] = false; $files["$home/public_html/error_log"]['mtime'] = $now - 3 * 86400; $calls = [];
    $out = Ops::bundle('example.com', 1, 'web', microtime(true) + 20);
    $fetched = array_filter($calls, static function ($c) { return $c[1] === 'Fileman::get_file_content' && strpos($c[2], 'file=error_log') !== false; });
    expect(!$fetched && strpos($evidence($out, 'account_php_error_log'), 'nothing written in the last 24 hours') !== false, 'An error_log untouched for days is not read');

    // 6. Time: no budget, no request; a server that stops answering ends the looks.
    $calls = [];
    $out = Ops::bundle('example.com', 1, 'web', microtime(true) - 1);
    expect($out['checks'] === [] && $calls === [], 'With no time left nothing is sent');
    $world['alice']['Stats::get_site_errors'] = static function () use (&$world) { $world['down'] = true; return null; };
    $calls = [];
    $out = Ops::bundle('example.com', 1, 'web', microtime(true) + 20);
    expect($tools($out) === ['account_domain'] && !in_array('LangPHP::php_get_vhost_versions', $functions(), true), 'After the server stops answering no further look is tried: ' . json_encode($functions()));
    $world['down'] = false; $world['alice']['Stats::get_site_errors'] = $keep;
    $world['deny'] = 'PassengerApps::list_applications';
    $out = Ops::bundle('example.com', 1, 'web', microtime(true) + 20);
    expect(in_array('account_quota', $tools($out), true) && !in_array('account_node_apps', $tools($out), true), 'A function this server does not offer is skipped and the later looks still run: ' . json_encode($out['failed']));
    $world['deny'] = '';

    // 7. SSL and email questions.
    $calls = [];
    $out = Ops::bundle('example.com', 1, 'ssl', microtime(true) + 20);
    expect($tools($out) === ['account_findings', 'account_domain', 'account_ssl'] && strpos($evidence($out, 'account_findings'), 'expired 5 days ago') !== false, 'SSL: the expired certificate is a finding: ' . json_encode($out['checks']));
    expect(strpos($evidence($out, 'account_ssl'), 'covers www.example.com: no') !== false && strpos(json_encode($out), 'abcdef') === false, 'SSL: names covered, no key material');
    $out = Ops::bundle('mail.example.com', 1, 'ssl', microtime(true) + 20);
    expect($out['checks'] === [], 'An address cPanel does not list on the account is not looked at');
    $calls = [];
    $out = Ops::bundle('example.com', 1, 'email', microtime(true) + 20);
    expect($functions() === ['DomainInfo::single_domain_data', 'Quota::get_local_quota_info'] && strpos($evidence($out, 'account_quota'), '1 GB (99%)') !== false, 'Email: disk use only: ' . $evidence($out, 'account_quota'));

    // 8. Lines of the same second keep their order (usort is not stable before PHP 8).
    $rows = [];
    for ($i = 0; $i < 40; $i++) $rows[] = [$now, 'line ' . $i];
    $folded = Ops::fold($rows, $now);
    expect($folded[0] === array_map(static function ($i) use ($now) { return gmdate('Y-m-d H:i', $now) . ' UTC line ' . $i; }, range(30, 39)), 'The last ten lines, in the order given');

    // 9. Staff "Try it".
    expect(strpos(Ops::adminTest('nowhere.example.org')['error'], 'No active cPanel hosting service') === 0, 'Try it: an unknown domain is said so');
    $try = Ops::adminTest(' Example.com ');
    expect(count($try['checks']) === 10 && in_array('account_ssl', $tools($try), true) && $try['account'] === 'alice' && count($try['trace']) === $try['calls'], 'Try it runs every look and lists each read: ' . json_encode($tools($try)));
    expect(S::$trace === null && strpos(json_encode($try['trace']), 'fake-') === false, 'Try it leaves no trace switched on and shows no key');

    echo "PASS: account ops, $count checks\n";
}
