<?php
/**
 * Account looks (lib/AccountGateway.php, lib/AccountOps.php), offline: ServerTelemetryService::$curl plays WHM, so no
 * server is contacted. Covers who may be read (only the asking client's own cPanel services), the read-only function
 * list, secret removal, the file size cap, old log lines, the time budget, the staff "Try it" result, and how a site
 * that answers 403 is explained (start page, permissions, .htaccess rules, another machine in front, or "not found").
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
        public function whereIn($column, array $values) { $this->filters[] = "$column IN (" . implode(",", array_fill(0, max(1, count($values)), "?")) . ")"; foreach ($values ?: [null] as $v) { $this->params[] = $v; } return $this; }
        public function limit($n) { $this->limit = $n; return $this; }
        public function orderBy($column, $direction = 'asc') { return $this; }
        public function count() { return count($this->get()); }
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
    use SahdevCloud\Lib\AccountTransaction as T;

    $count = 0;
    function expect($ok, $name) { global $count; $count++; if (!$ok) { fwrite(STDERR, "FAIL: $name\n"); exit(1); } }

    G::$dns = static function ($h) { return ''; }; // no real DNS lookups in tests
    DB::$db = new PDO('sqlite::memory:');
    DB::$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    DB::$db->exec('CREATE TABLE tblsahdevcli_settings (id INTEGER, compliance_mode INTEGER, pii_scrub_enabled INTEGER)');
    DB::$db->exec('INSERT INTO tblsahdevcli_settings VALUES (1,0,0)');
    DB::$db->exec('CREATE TABLE tblservers (id INTEGER PRIMARY KEY, type TEXT, hostname TEXT, ipaddress TEXT, secure TEXT, port INTEGER, username TEXT, password TEXT, accesshash TEXT, disabled INTEGER)');
    // Not real credentials: the fake WHM below accepts anything.
    DB::$db->exec("INSERT INTO tblservers VALUES (1,'cpanel','web1.example.net','192.0.2.10','on',NULL,'root','fake-password-for-tests','fake-token-for-tests',0),"
        . "(2,'plesk','plesk.example.net','192.0.2.11','on',NULL,'admin','fake-password-for-tests','',0),"
        . "(3,'cpanel','old.example.net','192.0.2.12','on',NULL,'root','fake-password-for-tests','',1)");
    DB::$db->exec('CREATE TABLE tblhosting (id INTEGER, userid INTEGER, domain TEXT, username TEXT, domainstatus TEXT, server INTEGER, dedicatedip TEXT)');
    DB::$db->exec("INSERT INTO tblhosting (id,userid,domain,username,domainstatus,server) VALUES (10,1,'example.com','alice','Active',1),(11,1,'second.example.org','alice2','Active',1),"
        . "(12,1,'onplesk.example.org','alicep','Active',2),(13,1,'olddisabled.example.org','aliceo','Active',3),(14,1,'gone.example.org','aliceg','Terminated',1),"
        . "(15,1,'odd.example.org','ali ce;rm','Active',1),(20,2,'secret.example.net','bob','Active',1)");

    // The site itself and DNS are played too: no request leaves the test.
    $web = ['code' => 200, 'asked' => 0, 'dns' => ['192.0.2.10']];
    T::$http = static function ($url) use (&$web) { $web['asked']++; return [$web['code'], '<html>a page</html>']; };
    Ops::$dns = static function ($host) use (&$web) { return $web['dns']; };

    $now = time();
    $apache =static function ($at, $text) {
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
    // The site folder as cPanel lists it: the folder's permissions, then name => permissions.
    $folder = ['mode' => '0750', 'flat' => false, 'dirs' => ['wp-admin', 'wp-content'], 'files' => ['.htaccess' => '0644', 'error_log' => '0644', 'index.php' => 644]];
    $world = ['down' => false, 'deny' => '', 'big_error_log' => false, 'soft_missing' => false,
        'alice' => [
            'DomainInfo::single_domain_data' => static function ($q) use ($home) {
                return $q['domain'] === 'example.com' ? ['user' => 'alice', 'homedir' => $home, 'documentroot' => "$home/public_html/", 'type' => 'main_domain', 'is_https_redirecting' => 1,
                    'ip' => '192.0.2.10', 'servername' => 'example.com'] : null;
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
            'Fileman::get_file_information' => static function ($q) use (&$files, &$world, &$folder, $home) {
                // As a real server answers: a dot file only with show_hidden, and a missing file is an error.
                if (basename($q['path'])[0] === '.' && empty($q['show_hidden'])) return ['__error' => 'The file “' . basename($q['path']) . '” requested is a hidden file, but you are not showing hidden files.'];
                if ($q['path'] === "$home/public_html") return ['exists' => 1, 'type' => 'dir', 'size' => 4096, 'mtime' => 1, 'nicemode' => $folder['mode'], 'path' => $q['path']];
                $f = $files[$q['path']] ?? null;
                if ($f === null && $world['soft_missing']) return ['exists' => 0, 'size' => 0, 'type' => 'file', 'path' => $q['path']];
                if ($f === null) return ['__error' => 'The file “' . basename($q['path']) . '” is not available.'];
                $big = $world['big_error_log'] && substr($q['path'], -9) === 'error_log';

                return ['exists' => 1, 'type' => 'file', 'size' => $big ? 5 * 1048576 : $f['size'], 'mtime' => $f['mtime'], 'path' => $q['path']];
            },
            'Fileman::list_files' => static function ($q) use (&$folder, $home) {
                if ($q['dir'] !== "$home/public_html") return null;
                $out = ['dirs' => [], 'files' => []];
                foreach ($folder['dirs'] as $name) $out['dirs'][] = ['file' => $name, 'type' => 'dir', 'nicemode' => '0755'];
                foreach ($folder['files'] as $name => $mode) {
                    if ($name[0] !== '.' || !empty($q['show_hidden'])) $out['files'][] = ['file' => (string) $name, 'type' => 'file', 'nicemode' => $mode];
                }

                return $folder['flat'] ? array_merge($out['dirs'], $out['files']) : $out;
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
    $batches = 0;
    $answerOf = static function (string $user, string $fn, array $q) use (&$world) {
        $answer = $world[$user][$fn] ?? null;
        if ($answer instanceof \Closure) $answer = $answer($q);
        $error = $answer === null ? 'That is not available on this account.' : (is_array($answer) && isset($answer['__error']) ? $answer['__error'] : null);

        return $error !== null ? ['status' => 0, 'errors' => [$error], 'data' => null] : ['status' => 1, 'errors' => null, 'data' => $answer];
    };
    S::$curl = static function ($url, $headers) use (&$calls, &$world, &$batches, $answerOf) {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $q); // "cpanel.user" arrives as cpanel_user
        if (strpos($url, '/json-api/getdomainowner?') !== false) {
            // WHM's own call (6.9.60: every server is asked for a site whose DNS points elsewhere): no account here holds it.
            $calls[] = ['root', 'WHM::getdomainowner', $url];

            return [json_encode(['metadata' => ['result' => 1, 'reason' => 'OK'], 'data' => ['user' => null]]), 200, ''];
        }
        $fn = $q['cpanel_module'] . '::' . $q['cpanel_function'];
        $world['allowed'][$fn] = S::$giveUpAt - microtime(true); // seconds this request may take
        $ok = static function ($uapi) { return [json_encode(['metadata' => ['result' => 1, 'reason' => 'OK'], 'data' => ['uapi' => $uapi]]), 200, '']; };
        if ($fn === 'Batch::strict') {
            // As cPanel does it: one request, the reads in order, and it stops at the first that fails.
            $batches++;
            $inner = [];
            for ($i = 0; isset($q['command-' . $i]); $i++) $inner[] = json_decode($q['command-' . $i], true);
            $slow = array_filter($inner, static function ($c) use (&$world) { return in_array($c[0] . '::' . $c[1], $world['silent'] ?? [], true); });
            if ($world['down'] || $slow) { $calls[] = [$q['cpanel_user'], $fn, $url]; return [false, 0, 'Connection timed out']; }
            if (($world['batch'] ?? '') === 'refused') { $calls[] = [$q['cpanel_user'], $fn, $url]; return $ok(['status' => 0, 'errors' => ['Failed to load module “Batch”.'], 'data' => null]); }
            $results = [];
            foreach ($inner as $c) {
                $name = $c[0] . '::' . $c[1];
                $calls[] = [$q['cpanel_user'], $name, $url . '&inner=' . rawurlencode(http_build_query((array) ($c[2] ?? [])))];
                $r = $world['deny'] === $name ? ['status' => 0, 'errors' => ['Failed to load module'], 'data' => null] : $answerOf($q['cpanel_user'], $name, (array) ($c[2] ?? []));
                $results[] = $r + ['messages' => null, 'warnings' => null, 'metadata' => []];
                if (!$r['status']) {
                    // Not proven live: cPanel may mark the whole batch as failed and still return the reads that ran.
                    if (($world['batch'] ?? '') === 'marked') return $ok(['status' => 0, 'errors' => ['The “' . $name . '” command failed.'], 'data' => $results]);
                    break;
                }
            }

            return $ok(['status' => 1, 'errors' => null, 'data' => $results]);
        }
        $calls[] = [$q['cpanel_user'], $fn, $url];
        if ($world['down'] || in_array($fn, $world['silent'] ?? [], true)) return [false, 0, 'Connection timed out'];
        if ($world['deny'] === $fn) return [json_encode(['metadata' => ['result' => 0, 'reason' => 'Failed to load module']]), 200, ''];

        return $ok($answerOf($q['cpanel_user'], $fn, $q));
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
    expect($tools($out) === ['account_findings', 'account_domain', 'account_site_answer', 'account_htaccess', 'account_php_error_log', 'account_site_errors', 'account_php', 'account_node_apps', 'account_node_log', 'account_quota'], 'The looks of a website question, in order, the quick file reads before the error log: ' . json_encode($tools($out)));
    $asked = array_values(array_filter($calls, static function ($c) { return $c[1] === 'Stats::get_site_errors'; }));
    expect(count($asked) === 1 && strpos($asked[0][2], 'maxlines=100') !== false, 'The error log is asked for 100 lines: the looks show ten of the last day');
    // Seen live: the error log read got no answer in 5 seconds. A ticket cannot wait longer; a staff page with 25 seconds can.
    Ops::bundle('example.com', 1, 'web', microtime(true) + Ops::BUDGET_SECONDS);
    expect($world['allowed']['Stats::get_site_errors'] <= 5.01, 'In a ticket\'s looks the error log read gets the usual 5 seconds at most: ' . round($world['allowed']['Stats::get_site_errors'], 1));
    Ops::bundle('example.com', 1, 'web', microtime(true) + 25);
    expect($world['allowed']['Stats::get_site_errors'] > 11 && $world['allowed']['Stats::get_site_errors'] <= 12.01 && $world['allowed']['DomainInfo::single_domain_data'] <= 5.01,
        'With 25 seconds the error log read may take 12; every other read keeps 5: ' . json_encode(array_map(static function ($v) { return round($v, 1); }, $world['allowed'])));
    expect(G::logSeconds(microtime(true) + 14) === 0 && G::logSeconds(microtime(true) + 16) === 12 && G::logSeconds(0) === 0, 'The longer wait needs 15 seconds left, so three stay for what follows');
    expect(!in_array('Fileman::list_files', $functions(), true) && strpos($evidence($out, 'account_site_answer'), 'a page (200)') !== false && strpos($evidence($out, 'account_site_answer'), 'points to this account') !== false,
        'A site that answers is asked once and its folder is not listed: ' . $evidence($out, 'account_site_answer'));
    expect($out['failed'] === [], 'Nothing is left unread, the hidden .htaccess included: ' . json_encode($out['failed']));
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
    $calls = []; $asked = $web['asked'];
    $out = Ops::bundle('example.com', 1, 'web', microtime(true) - 1);
    expect($out['checks'] === [] && $calls === [] && $web['asked'] === $asked, 'With no time left nothing is sent');
    $out = Ops::bundle('example.com', 1, 'web', microtime(true) + 4.5);
    expect($web['asked'] === $asked && !in_array('account_site_answer', $tools($out), true) && in_array('account_site_errors', $tools($out), true), 'With little time the site is not asked, so a slow site cannot use up the reads: ' . json_encode($tools($out)));
    // Seen live: the error log read got no answer in 5 seconds while every other read answered. It costs the log only.
    $world['silent'] = ['Stats::get_site_errors']; $calls = [];
    $out = Ops::bundle('example.com', 1, 'web', microtime(true) + 20);
    expect(!in_array('account_site_errors', $tools($out), true) && !array_diff(['account_htaccess', 'account_php_error_log', 'account_php', 'account_node_apps', 'account_quota'], $tools($out))
        && count($out['failed']) === 1 && strpos($out['failed'][0], 'Stats::get_site_errors: ') === 0,
        'One read without an answer is left out and every other look still runs: ' . json_encode([$tools($out), $out['failed']]));
    $world['silent'] = ['Stats::get_site_errors', 'LangPHP::php_get_vhost_versions']; $calls = [];
    $out = Ops::bundle('example.com', 1, 'web', microtime(true) + 20);
    expect(in_array('account_php_error_log', $tools($out), true) && !in_array('account_quota', $tools($out), true) && !in_array('PassengerApps::list_applications', $functions(), true)
        && strpos(implode("\n", $out['failed']), 'not run, the server stopped answering') !== false,
        'After a second read without an answer no further look is tried, and the list says why: ' . json_encode($out['failed']));
    $world['silent'] = [];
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
    $batched = array_values(array_filter((array) $try['trace'], static function ($t) { return strpos(json_encode($t), 'Batch') !== false; }));
    expect(count($try['checks']) === 12 && in_array('account_ssl', $tools($try), true) && in_array('account_site_folder', $tools($try), true) && $try['account'] === 'alice'
        && count($batched) === 1 && count($try['trace']) < $try['calls'], 'Try it runs every look and lists each request, the batch as one: ' . json_encode([$tools($try), count($try['trace']), $try['calls']]));
    expect(S::$trace === null && strpos(json_encode($try['trace']), 'fake-') === false, 'Try it leaves no trace switched on and shows no key');

    // 10. A site that answers 403: the cause is named from what the account shows.
    $ask = static function () use (&$calls) { $calls = []; return Ops::bundle('example.com', 1, 'web', microtime(true) + 20); };
    $why = static function (array $out) use ($evidence) { return $evidence($out, 'account_findings'); };
    $has = static function (string $text, array $parts) { foreach ($parts as $part) if (strpos($text, $part) === false) return false; return true; };
    $htaccess = static function (string $text) use (&$files, $home, $now) { $files["$home/public_html/.htaccess"] = ['size' => strlen($text), 'mtime' => $now - 3600, 'content' => $text]; };
    $plain = "RewriteEngine On\nRewriteRule ^old$ /new [R=301,L]\n";
    $world['alice']['Stats::get_site_errors'] = [];
    $htaccess("Deny from all\nAllow from 192.0.2.99\n" . $plain);
    $out = $ask();
    expect(!$has($why($out), ['403']) && !$has($why($out), ['refuses visitors']) && !in_array('account_site_folder', $tools($out), true), 'A site that answers gets no 403 verdict, whatever its .htaccess holds');
    $web['code'] = 404;
    $out = $ask();
    expect(in_array('account_site_folder', $tools($out), true) && !$has($why($out), ['did not find']), 'A 404 lists the folder too, and gets no 403 verdict');

    // The shape of the ticket that started this: the start page .htaccess names is gone, another one is there.
    $web['code'] = 403;
    $htaccess("<IfModule mod_dir.c>\nDirectoryIndex index.html /index.htm\n</IfModule>\n" . $plain);
    $out = $ask();
    expect($has($evidence($out, 'account_site_answer'), ['answer 403 (forbidden']) && $has($evidence($out, 'account_site_folder'), ['Start page: none', 'Files (3): .htaccess, error_log, index.php', 'Folders (2): wp-admin, wp-content', 'permissions 0750']),
        'A 403 is reported and the site folder is listed, hidden files too: ' . $evidence($out, 'account_site_folder'));
    expect($has($why($out), ['has no start page', 'index.html, index.htm (set by DirectoryIndex in .htaccess); index.php is in the folder but not on that list', 'or DirectoryIndex must name the page that is there']) && !$has($why($out), ['did not find']),
        'The missing start page is the cause, and the page that is there is named: ' . $why($out));

    // LiteSpeed's own lines: every site of the account in one list, newest first, no time that cPanel can read.
    $ls = static function ($at, $vhost, $text, $visitor = '203.0.113.9') {
        return ['date' => 0, 'entry' => date('Y-m-d H:i:s', $at) . '.231578 [INFO] [1398063] [T0] [' . $visitor . ':12604:HTTP2-1#APVH_' . $vhost . ':443] ' . $text];
    };
    $noIndex = "Index file is not available in [$home/public_html/]";
    $lines = [$ls($now - 30, 'other.example.org', 'Index file is not available in [/home/alice/other.example.org/]'),
        $ls($now - 60, 'example.com', $noIndex), $ls($now - 70, 'example.com', $noIndex, '203.0.113.77'), $ls($now - 80, 'www.example.com', $noIndex)];
    for ($i = 0; $i < 20; $i++) $lines[] = $ls($now - 100 - $i, 'other.example.org', 'File not found [/home/alice/other.example.org/404.shtml]');
    $lines[] = $ls($now - 90, 'example.com', 'an earlier line of this site');
    $lines[] = $ls($now - 6 * 86400, 'example.com', "File not found [$home/public_html/old-missing.html]");
    $world['alice']['Stats::get_site_errors'] = $lines;
    $out = $ask();
    $log = $evidence($out, 'account_site_errors');
    expect($has($log, [' server time [INFO] Index file is not available in [/home/alice/public_html/] (3 times)', '21 lines about other sites of the same account were left out', '1 older lines left out, the newest from ' . date('Y-m-d H:i', $now - 6 * 86400) . ' server time.'])
        && !$has($log, ['other.example.org']) && !$has($log, ['old-missing']) && strpos(json_encode($out), '203.0.113.') === false && strpos($log, 'an earlier line') < strpos($log, 'Index file'),
        'LiteSpeed lines: this site only, repeats folded, newest last, old ones out, no visitor address: ' . $log);
    expect($has($why($out), ['has no start page', '(its own log says so too)']), 'The web server\'s own line confirms the missing start page');
    $htaccess($plain);
    $out = $ask();
    expect($has($why($out), ['log of the last 24 hours says it found no start page in the site folder, and index.php is there now', 'old news', 'did not find why the site answers 403']),
        'Log lines that say "no start page" while one is there can be older than the page: named, not counted as the cause: ' . $why($out));
    // The other line LiteSpeed writes for the same thing, as the live server gave it.
    $world['alice']['Stats::get_site_errors'] = [$ls($now - 60, 'example.com', "Auto Index is disabled for [$home/public_html/], access denied")];
    $htaccess("DirectoryIndex index.html index.htm\n");
    expect($has($why($ask()), ['has no start page', '(its own log says so too)']), 'LiteSpeed\'s "Auto Index is disabled" line confirms the missing start page too');
    $world['alice']['Stats::get_site_errors'] = [$ls($now - 60, 'example.com', "Auto Index is disabled for [$home/public_html/images/], access denied")];
    expect($has($why($ask()), ['has no start page']) && !$has($why($ask()), ['its own log says so too']), 'The same line about a subfolder says nothing about the site folder');
    $world['alice']['Stats::get_site_errors'] = $lines; $htaccess($plain);
    $pick = static function ($vhost, array $names) use ($ls, $now) { return count(Ops::ofSite([$ls($now, $vhost, 'x')], $names)[0]); };
    expect($pick('example.com', ['example.com']) === 1 && $pick('example.com.au', ['example.com']) === 0 && $pick('shop.example.com', ['example.com']) === 0
        && $pick('addon.main.example.net', ['addon.example', 'addon.main.example.net']) === 1, 'A line belongs to the site by its exact name, or by the name the web server knows an addon domain by');
    expect(count(Ops::ofSite([['date' => 5, 'entry' => '[error] a line that names no site']], ['example.com'])[0]) === 1 && Ops::ofSite('nonsense', ['example.com']) === [[], 0], 'A line that names no site is kept; no list, no lines');
    $world['alice']['Stats::get_site_errors'] = [];

    // 11. Names and permissions.
    $folder['files'] = ['.htaccess' => '0644', 'Index.html' => '0644'];
    $out = $ask();
    expect($has($why($out), ['has no start page', 'Index.html is in the folder but does not count, because the server tells capital and small letters apart', 'or the page renamed to small letters']), 'A start page with a capital letter does not count: ' . $why($out));
    $folder['files'] = ['.htaccess' => '0644', 'home.html' => '0644'];
    expect(!$has($why($ask()), ['has no start page']), 'A start page the server may know (home.html) is not called missing');
    $folder['files'] = ['.htaccess' => '0644', 'index.html' => '0600'];
    expect($has($why($ask()), ['The start page index.html has permissions 0600', 'It needs 0644']), 'A start page the web server cannot read is the cause');
    $kept = $world['alice']['Stats::get_site_errors'];
    $world['alice']['Stats::get_site_errors'] = [$ls($now - 60, 'example.com', "Auto Index is disabled for [$home/public_html/], access denied")];
    expect($has($why($ask()), ['The start page index.html has permissions 0600', 'old news']) && !$has($why($ask()), ['did not find']), 'Log lines about a missing start page do not hide a start page that cannot be read');
    $world['alice']['Stats::get_site_errors'] = $kept;
    $folder['files'] = ['.htaccess' => '0644', 'index.php' => 600];
    expect(!$has($why($ask()), ['The start page']) && $has($why($ask()), ['did not find']), 'A PHP start page only its owner can read still works (PHP runs as the owner)');
    $folder['files'] = ['.htaccess' => '0644', 'error_log' => '0644', 'index.php' => '0644'];
    foreach (['0700' => true, '0600' => true, '0655' => true, '0750' => false, '0755' => false, '0711' => false] as $mode => $bad) {
        $folder['mode'] = $mode; $folder['flat'] = !$folder['flat'];
        expect($has($why($ask()), ['The site folder has permissions ' . $mode . ', so the web server may not enter it']) === $bad, 'Site folder with permissions ' . $mode);
    }
    $folder['mode'] = '0750'; $folder['flat'] = false;
    $listing = $world['alice']['Fileman::list_files'];
    $world['alice']['Fileman::list_files'] = [['name' => 'index.php'], ['name' => 'wp-admin']];
    $out = $ask();
    expect(!$has($why($out), ['has no start page']) && $has($why($out), ['did not find', 'The site folder could not be listed']) && $has(json_encode($out['failed']), ['list_files: the answer was not understood']),
        'A folder listing in an unknown form is not read as an empty folder: ' . $why($out));
    $world['alice']['Fileman::list_files'] = [];
    expect($has($why($ask()), ['has no start page']), 'A folder that really is empty has no start page');
    $world['alice']['Fileman::list_files'] = $listing;

    // 12. Rules in .htaccess: what refuses everybody is a cause; what refuses some is said, and is not the answer.
    $htaccess("Order deny,allow\nDeny from all\nAllow from 198.51.100.7\n");
    expect($has($why($ask()), ['A rule in .htaccess refuses visitors (line 2: Deny from all)']) && !$has($why($ask()), ['did not find']), 'Deny from all at the top level is the cause');
    $htaccess("RewriteEngine On\nRewriteRule ^ - [F]\n");
    expect($has($why($ask()), ['answers "forbidden" for the home page, for every visitor (line 2: RewriteRule ^ - [F])']), 'A rewrite rule that refuses the home page without a condition is the cause');
    $htaccess("Require ip 198.51.100.7\n");
    expect($has($why($ask()), ['lets in only the addresses it names and refuses every other visitor (line 1: Require ip 198.51.100.7)']), 'Require ip alone lets in only that address');
    $htaccess("Require all granted\nRequire ip 198.51.100.7\n");
    expect(!$has($why($ask()), ['lets in only']), 'Require ip beside Require all granted refuses nobody');
    $htaccess("Order allow,deny\nAllow from 198.51.100.7\n");
    expect($has($why($ask()), ['"Order allow,deny" (line 1) and has no "Allow from all"']), 'Order allow,deny without Allow from all refuses the rest');
    $htaccess("Order allow,deny\nAllow from all\n");
    expect(!$has($why($ask()), ['Order allow,deny']), 'Order allow,deny with Allow from all refuses nobody');
    $htaccess("<Files wp-config.php>\nDeny from all\n</Files>\n<IfModule mod_rewrite.c>\nRewriteCond %{HTTP_USER_AGENT} badbot [NC]\nRewriteRule .* - [F,L]\n</IfModule>\nDeny from 198.51.100.7\nRewriteRule ^wp-config\.php$ - [F]\n");
    $out = $ask();
    expect($has($why($out), ['Sahdev did not find why the site answers 403', 'Checked and normal: the name points to this hosting account; the site folder has permissions 0750 and holds the start page index.php; the top level of .htaccess has no rule that refuses every visitor',
        'A technician should look at the server\'s own rules', 'not by a browser', 'refuse some visitors only, by address or by a condition (line 6, 8)']) && !$has($why($out), ['A rule in .htaccess refuses visitors']),
        'Nothing that refuses everybody: Sahdev says it did not find the cause, what it checked, and who looks next: ' . $why($out));

    // 13. Another machine in front of the account.
    $web['dns'] = ['203.0.113.50'];
    $out = $ask();
    expect($has($evidence($out, 'account_site_answer'), ['not to this account\'s address']) && $has($why($out), ['did not find', 'answered by another machine first (see the site answer): its firewall and access rules']) && !$has($why($out), ['the name points to this hosting account']),
        'A name that points elsewhere: the other machine is the first place to look: ' . $why($out));
    $htaccess("Deny from all\n");
    expect($has($why($ask()), ['A rule in .htaccess refuses visitors', 'counts only when that machine passes visitors on to it']), 'A cause inside the account is given with that reservation');
    $web['dns'] = [];
    expect($has($evidence($ask(), 'account_site_answer'), ['finds no address for this name in DNS']), 'A name without an address is said so');
    $web = ['code' => 200, 'asked' => 0, 'dns' => ['192.0.2.10']];
    $htaccess($plain);

    // 14. What a real server said on the first live try: no PHP chooser on the package, and a file that is not there.
    $world['alice']['LangPHP::php_get_vhost_versions'] = ['__error' => 'You do not have the feature “multiphp”.'];
    unset($files["$home/public_html/error_log"]);
    $out = $ask();
    expect($has($evidence($out, 'account_php'), ['no PHP version chooser']) && $out['failed'] === [] && !in_array('account_php_error_log', $tools($out), true), 'No MultiPHP and no error_log are answers, not failed reads: ' . json_encode($out['failed']));
    $world['soft_missing'] = true;
    expect($ask()['failed'] === [], 'A server that answers "does not exist" without an error is read the same way');
    $world['alice']['LangPHP::php_get_vhost_versions'] = ['__error' => 'The LangPHP module failed.'];
    expect(count($ask()['failed']) === 1, 'Any other refusal still counts as not read');

    // 15. Several reads in one request (Batch::strict): a server at one second per request answers a ticket in time.
    $world['alice']['LangPHP::php_get_vhost_versions'] = [['vhost' => 'example.com', 'version' => 'ea-php81', 'php_fpm' => 1, 'documentroot' => "$home/public_html"]];
    $world['soft_missing'] = false;
    $calls = []; $before = $batches;
    $out = Ops::bundle('example.com', 1, 'web', microtime(true) + 20);
    $inBatch = array_values(array_unique(array_column(array_filter($calls, static function ($c) { return strpos($c[2], '&inner=') !== false; }), 1)));
    $alone = array_values(array_filter($calls, static function ($c) { return strpos($c[2], '&inner=') === false; }));
    expect($batches === $before + 1 && !array_diff(['Quota::get_local_quota_info', 'PassengerApps::list_applications', 'LangPHP::php_get_vhost_versions', 'Fileman::get_file_information'], $inBatch)
        && !in_array('Stats::get_site_errors', $inBatch, true) && in_array('account_quota', $tools($out), true) && in_array('account_php', $tools($out), true),
        'One batch holds the quick reads; the slow error log stays a request of its own: ' . json_encode($inBatch));
    expect(count($alone) + 1 < count($calls), 'Fewer requests than reads: ' . count($alone) . ' + 1 batch for ' . count($calls) . ' reads');
    // A read that fails inside the batch stops cPanel there: what came after it is asked one by one.
    $world['alice']['LangPHP::php_get_vhost_versions'] = ['__error' => 'You do not have the feature “multiphp”.'];
    $calls = [];
    $out = Ops::bundle('example.com', 1, 'web', microtime(true) + 20);
    $asked = array_column(array_filter($calls, static function ($c) { return strpos($c[2], '&inner=') === false; }), 1);
    expect(in_array('Fileman::get_file_information', $asked, true) && !in_array('LangPHP::php_get_vhost_versions', $asked, true) && $out['failed'] === []
        && $has($evidence($out, 'account_php'), ['no PHP version chooser']), 'The failed read keeps its answer; the reads after it are asked alone: ' . json_encode($asked));
    // A batch that cPanel marks as failed because one read failed still gives the reads that ran (seen live: such a
    // batch was of no use, and every read was sent again).
    $world['batch'] = 'marked';
    $calls = [];
    $out = Ops::bundle('example.com', 1, 'web', microtime(true) + 20);
    $asked = array_column(array_filter($calls, static function ($c) { return strpos($c[2], '&inner=') === false; }), 1);
    expect(in_array('Fileman::get_file_information', $asked, true) && !in_array('LangPHP::php_get_vhost_versions', $asked, true) && !in_array('Quota::get_local_quota_info', $asked, true)
        && $out['failed'] === [] && in_array('account_quota', $tools($out), true) && $has($evidence($out, 'account_php'), ['no PHP version chooser']),
        'A batch marked as failed still gives its reads; only the reads after the failed one are asked alone: ' . json_encode($asked));
    expect(strpos(G::$batchSaid, 'LangPHP::php_get_vhost_versions') !== false && preg_match('/Reads it still returned: [1-9]\d* of \d+\./', G::$batchSaid) === 1,
        'What the server said about the batch is kept for Try it: ' . G::$batchSaid);
    $try = Ops::adminTest('example.com');
    expect(($try['batch'] ?? '') === G::$batchSaid && $try['batch'] !== '', 'Try it carries the server\'s words about the batch');
    $world['batch'] = '';
    $try = Ops::adminTest('example.com');
    expect(($try['batch'] ?? 'x') === '', 'A batch the server did not mark as failed leaves no words');
    // A server that refuses Batch is asked one read at a time, and not asked for a batch again.
    $world['alice']['LangPHP::php_get_vhost_versions'] = [['vhost' => 'example.com', 'version' => 'ea-php81', 'php_fpm' => 1, 'documentroot' => "$home/public_html"]];
    $world['batch'] = 'refused'; $before = $batches;
    $out = Ops::bundle('example.com', 1, 'web', microtime(true) + 20);
    $again = Ops::bundle('example.com', 1, 'web', microtime(true) + 20);
    expect($batches === $before + 1 && $out['failed'] === [] && $tools($out) === $tools($again) && in_array('account_quota', $tools($again), true),
        'Refused once: every look still runs, nothing counts as not read, and the next looks do not ask for a batch: ' . json_encode($out['failed']));
    expect(strpos(G::$batchSaid, 'Failed to load module') !== false && strpos(G::$batchSaid, 'Reads it still returned: 0 of ') !== false, 'A refused batch says so: ' . G::$batchSaid);
    expect(G::batch($alice, [['Fileman', 'save_file_content', ['dir' => $home, 'file' => 'x']]], microtime(true) + 5, $reason) === null && $reason === 'refused',
        'A change can never ride in a batch');

    echo "PASS: account ops, $count checks\n";
}
