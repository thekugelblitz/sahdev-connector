<?php
namespace SahdevCloud\Lib;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

use WHMCS\Database\Capsule;

/**
 * Read-only looks inside the hosting account of the customer who wrote in: the web server's error lines for the
 * site, the PHP error_log, .htaccess, PHP version, Node.js apps, the installed certificate and disk use. Each look is
 * one AccountGateway read, so cPanel keeps it inside that one account. The result goes to the reply AI as diagnostic
 * evidence, with secrets removed and repeats folded. Nothing here changes anything on the server.
 */
class AccountOps
{
    /** Seconds all looks of one request may take together; DiagnosticWorkflow gives less when its own deadline is short. */
    const BUDGET_SECONDS = 8;

    /** shortcut: a larger file is not fetched (the panel only returns whole files); the shell lane will read its tail. */
    const MAX_FILE_BYTES = 1048576;

    /** A log line older than this is not about the problem the customer reports now. */
    const RECENT_SECONDS = 86400;

    const LINES = 10;
    const EVIDENCE_CHARS = 3000;

    /** Looks per diagnostic category, most useful first: the time budget may end the list early. */
    const LOOKS = [
        'web' => ['siteErrors', 'phpErrorLog', 'htaccess', 'php', 'nodeApps', 'quota'],
        'ssl' => ['ssl'],
        'email' => ['quota'],
        'all' => ['siteErrors', 'phpErrorLog', 'htaccess', 'php', 'nodeApps', 'ssl', 'quota'],
    ];

    /**
     * Known error lines and what they mean, as [pattern, meaning, group]; the first match in a group counts.
     * shortcut: fixed list shipped with the connector, move it to a list kept in Cloud when it must grow between releases.
     */
    const RULES = [
        ['/Allowed memory size of \d+ bytes exhausted/i', 'PHP ran out of memory (memory_limit reached).', 'php'],
        ['/Maximum execution time of \d+ seconds? exceeded/i', 'A PHP script ran longer than PHP allows (max_execution_time).', 'php'],
        ['/PHP Parse error|syntax error, unexpected/i', 'A PHP file has a syntax error (often after an edit, or after a PHP version change).', 'php'],
        ['~PHP Fatal error.{0,400}?/wp-content/(plugin|theme)s/([^/\s:]+)~i', 'A WordPress {1} stops the page: {2}.', 'php'],
        ['/Call to undefined function ([\w\\\\]+)\(\)/i', 'PHP code calls {1}(), which this PHP version or its extensions do not provide.', 'php'],
        ['/PHP Fatal error/i', 'PHP stops with a fatal error (see the log line).', 'php'],
        ['/unable to check htaccess file/i', 'The web server cannot read .htaccess (file or folder permissions).', 'htaccess'],
        ['/\.htaccess: /', 'The web server rejects a line in .htaccess (see the log line).', 'htaccess'],
        ['/Request exceeded the limit of \d+ internal redirects/i', 'The rewrite rules send the request in a loop.', 'htaccess'],
        ['/client denied by server configuration/i', 'A deny rule (server or .htaccess) blocks the request.', 'denied'],
        ['/ModSecurity: Access denied/i', 'The web firewall (ModSecurity) blocked a request.', 'denied'],
        ['/Access denied for user|Unknown database|Can\'t connect to (?:local )?MySQL|Too many connections|max_user_connections/i', 'The site cannot log in to, or reach, its database.', 'database'],
        ['/is marked as crashed|Incorrect key file for table/i', 'A database table is damaged and needs a repair.', 'database'],
        ['/Disk quota exceeded|No space left on device/i', 'The account is out of disk space or files.', 'disk'],
        ['/Permission denied|is writeable by (?:group|others)|UID of script/i', 'A file or folder has the wrong permissions or owner.', 'permissions'],
        ['/Cannot find module \'([^\']+)\'/', 'The Node.js app cannot find the module {1} (packages not installed, or a wrong start file).', 'node'],
        ['/EADDRINUSE/', 'The Node.js app tries to use a port that is already taken.', 'node'],
        ['/SyntaxError: Unexpected token/', 'The Node.js app has a syntax error, or its code needs a newer Node.js version.', 'node'],
        ['/Premature end of script headers|End of script output before headers/i', 'A script stopped before it sent a page (crash, time limit or resource limit).', 'script'],
        ['/Timeout waiting for output from CGI script|Script timed out before returning headers|The timeout specified has expired/i', 'A script took too long and the web server gave up.', 'script'],
        ['/server reached (?:pm\.)?max_children|MaxRequestWorkers|Resource temporarily unavailable/i', 'The account reached a limit on running processes.', 'limits'],
    ];

    /**
     * @param float      $stop microtime by which the looks must be done
     * @param array|null $acct an AccountGateway row to use as is (staff test); normally the client's services are searched
     * @return array{checks:array,note:string,calls:int,failed:array,account:string} checks in DiagnosticWorkflow's
     *         shape (tool, success, cached, evidence); note says why there are none
     */
    public static function bundle(string $host, int $clientId, string $intent, float $stop, $settings = null, ?array $acct = null): array
    {
        $host = preg_replace('/^www\./', '', strtolower(trim($host)));
        $ctx = ['host' => $host, 'stop' => $stop, 'settings' => $settings, 'now' => time(), 'acct' => null, 'docroot' => '',
            'checks' => [], 'findings' => [], 'match' => '', 'calls' => 0, 'failed' => []];
        $done = static function (string $note) use (&$ctx) {
            return ['checks' => $ctx['checks'], 'note' => $note, 'calls' => $ctx['calls'], 'failed' => $ctx['failed'],
                'account' => (string) ($ctx['acct']['cp_user'] ?? '')];
        };
        $looks = self::LOOKS[$intent] ?? [];
        if (!$looks || !preg_match('/^(?=.{4,253}$)[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$/D', $host) || filter_var($host, FILTER_VALIDATE_IP)) {
            return $done('No account looks for this kind of question.');
        }
        $candidates = $acct ? [$acct] : AccountGateway::candidates($host, $clientId);
        if (!$candidates) {
            return $done('This client has no active cPanel hosting service.');
        }
        // cPanel itself says whether the address is on the account; the answer also gives the site's folder.
        $domain = null;
        foreach ($candidates as $candidate) {
            if (microtime(true) + 1 > $ctx['stop']) break;
            $r = AccountGateway::uapi($candidate, 'DomainInfo', 'single_domain_data', ['domain' => $host, 'return_https_redirect_status' => 1], $ctx['stop']);
            $ctx['calls']++;
            if ($r['ok'] && is_array($r['data']) && strcasecmp((string) ($r['data']['user'] ?? $candidate['cp_user']), (string) $candidate['cp_user']) === 0) {
                $ctx['acct'] = $candidate;
                $domain = $r['data'];
                break;
            }
            $ctx['failed'][] = 'DomainInfo::single_domain_data (' . $candidate['cp_user'] . '): ' . ($r['ok'] ? 'answer is for another account' : $r['error']);
        }
        if ($domain === null) {
            return $done('None of this client\'s cPanel accounts answered for ' . $host . '.');
        }
        $home = rtrim((string) ($domain['homedir'] ?? ''), '/');
        $docroot = rtrim((string) ($domain['documentroot'] ?? ''), '/');
        $ctx['docroot'] = $home !== '' && strpos($docroot . '/', $home . '/') === 0 ? $docroot : '';
        $kinds = ['main_domain' => 'the main domain', 'addon_domain' => 'an addon domain', 'sub_domain' => 'a subdomain', 'parked_domain' => 'an alias (parked domain)'];
        self::add($ctx, 'domain', $host . ' is ' . ($kinds[(string) ($domain['type'] ?? '')] ?? 'a domain') . ' of cPanel account ' . $ctx['acct']['cp_user']
            . ' on server ' . trim((string) (($ctx['acct']['hostname'] ?? '') ?: ($ctx['acct']['ipaddress'] ?? ''))) . '. Site folder: ' . ($docroot !== '' ? $docroot : 'unknown')
            . '. Redirect to HTTPS: ' . (!empty($domain['is_https_redirecting']) ? 'on' : 'off') . '.');

        foreach ($looks as $look) {
            try {
                self::$look($ctx);
            } catch (\Throwable $e) {
                $ctx['failed'][] = $look . ': ' . get_class($e);
            }
        }
        $groups = [];
        foreach (self::RULES as $rule) {
            if (isset($groups[$rule[2]]) || !preg_match($rule[0], $ctx['match'], $m)) continue;
            $groups[$rule[2]] = true;
            $ctx['findings'][] = preg_replace_callback('/\{(\d)\}/', static function ($x) use ($m) { return (string) ($m[(int) $x[1]] ?? ''); }, $rule[1]);
        }
        if ($ctx['findings']) {
            $text = "Likely causes, matched by fixed rules on this account's own data from the last 24 hours:\n- " . implode("\n- ", array_unique($ctx['findings']));
            array_unshift($ctx['checks'], ['tool' => 'account_findings', 'success' => true, 'cached' => false,
                'evidence' => mb_strimwidth(CaseTimeline::outbound($text, $settings), 0, self::EVIDENCE_CHARS, '…')]);
        }

        return $done('');
    }

    /** Staff "Try it": every look for one hosted domain, with each call made (no keys in it). Works with the switch off. */
    public static function adminTest(string $domain): array
    {
        $host = preg_replace('/^www\./', '', strtolower(trim($domain)));
        $acct = $host !== '' ? AccountGateway::byDomain($host) : null;
        if (!$acct) {
            return ['error' => 'No active cPanel hosting service in WHMCS has the domain "' . $host . '". Enter the main domain of a service.'];
        }
        ServerTelemetryService::$trace = [];
        try {
            $start = microtime(true);
            $out = self::bundle($host, (int) $acct['client_id'], 'all', $start + 25, Capsule::table('tblsahdevcli_settings')->first(), $acct);

            return $out + ['host' => $host, 'seconds' => round(microtime(true) - $start, 1), 'trace' => (array) ServerTelemetryService::$trace];
        } finally {
            ServerTelemetryService::$trace = null;
        }
    }

    /** One read; null when it failed, was refused, or there is no time left. A server that does not answer ends the looks. */
    private static function read(array &$ctx, string $module, string $func, array $params = [])
    {
        if (microtime(true) + 1 > $ctx['stop']) {
            $ctx['failed'][] = $module . '::' . $func . ': not run, time budget used';

            return null;
        }
        $r = AccountGateway::uapi($ctx['acct'], $module, $func, $params, $ctx['stop']);
        $ctx['calls']++;
        if (!$r['ok']) {
            $ctx['failed'][] = $module . '::' . $func . ': ' . $r['error'];
            if ($r['stage'] === 'whm') $ctx['stop'] = 0;

            return null;
        }

        return $r['data'];
    }

    /** @param string $match text the fixed rules read; only what is recent belongs here */
    private static function add(array &$ctx, string $tool, string $evidence, string $match = ''): void
    {
        $ctx['checks'][] = ['tool' => 'account_' . $tool, 'success' => true, 'cached' => false,
            'evidence' => mb_strimwidth(CaseTimeline::outbound($evidence, $ctx['settings']), 0, self::EVIDENCE_CHARS, '…')];
        $ctx['match'] .= "\n" . $match;
    }

    /**
     * A file's facts and its text: [info|null, text|null, why there is no text]. The text is fetched only when the
     * file is small enough and, for a log, was written in the last day.
     */
    private static function file(array &$ctx, string $dir, string $name, bool $log = false): array
    {
        $info = self::read($ctx, 'Fileman', 'get_file_information', ['path' => $dir . '/' . $name]);
        if (!is_array($info) || !isset($info['size']) || (isset($info['exists']) && !$info['exists']) || ($info['type'] ?? 'file') !== 'file') {
            return [null, null, ''];
        }
        if ((int) $info['size'] === 0) return [$info, null, 'empty'];
        if ($log && (int) ($info['mtime'] ?? 0) < $ctx['now'] - self::RECENT_SECONDS) return [$info, null, 'nothing written in the last 24 hours'];
        if ((int) $info['size'] > self::MAX_FILE_BYTES) return [$info, null, 'too large to read through the panel'];
        $data = self::read($ctx, 'Fileman', 'get_file_content', ['dir' => $dir, 'file' => $name]);

        return is_array($data) && isset($data['content']) ? [$info, (string) $data['content'], ''] : [$info, null, 'could not be read'];
    }

    /**
     * The last distinct lines of a log from the last day: repeats become one line with a count, process ids and
     * visitor addresses are dropped, stack trace lines are left out.
     *
     * @param array $rows list of [unix time or 0 when unknown, line]
     * @return array{0:string[],1:int,2:int} the lines, how many older lines were left out, and the newest of those
     */
    public static function fold(array $rows, int $now): array
    {
        // Oldest first, and lines of the same second stay in the order given (usort alone does not keep it before PHP 8).
        foreach ($rows as $i => $row) $rows[$i][2] = $i;
        usort($rows, static function ($a, $b) { return ($a[0] - $b[0]) ?: ($a[2] - $b[2]); });
        $groups = [];
        $old = 0;
        $lastOld = 0;
        foreach ($rows as $row) {
            $at = (int) $row[0];
            $line = preg_replace('/^\[[^\]]*\d{2}:\d{2}:\d{2}[^\]]*\]\s*/', '', trim((string) $row[1]));
            $line = trim(preg_replace('/\s+/', ' ', preg_replace('/\[(?:pid|tid|client|remote) [^\]]*\]\s*/i', '', $line)));
            if ($line === '' || preg_match('/^(#\d+ |Stack trace:|thrown in |PHP\s+\d+\. )/', $line)) continue;
            if ($at > 0 && $at < $now - self::RECENT_SECONDS) {
                $old++;
                $lastOld = max($lastOld, $at);
                continue;
            }
            $key = md5($line);
            $count = isset($groups[$key]) ? $groups[$key][2] + 1 : 1;
            unset($groups[$key]);
            $groups[$key] = [$at, mb_strimwidth($line, 0, 240, '…'), $count];
        }
        $lines = [];
        foreach (array_slice(array_values($groups), -self::LINES) as $g) {
            $lines[] = ($g[0] > 0 ? gmdate('Y-m-d H:i', $g[0]) . ' UTC ' : '') . $g[1] . ($g[2] > 1 ? ' (' . $g[2] . ' times)' : '');
        }

        return [$lines, $old, $lastOld];
    }

    private static function logEvidence(string $title, array $folded): string
    {
        list($lines, $old, $lastOld) = $folded;
        $older = $old > 0 ? ' ' . $old . ' older lines left out, the newest from ' . gmdate('Y-m-d H:i', $lastOld) . ' UTC.' : '';

        return $lines ? $title . ', last 24 hours, newest last.' . $older . "\n" . implode("\n", $lines) : $title . ': no lines in the last 24 hours.' . $older;
    }

    private static function siteErrors(array &$ctx): void
    {
        $data = self::read($ctx, 'Stats', 'get_site_errors', ['domain' => $ctx['host'], 'log' => 'error', 'maxlines' => 200]);
        if (!is_array($data)) return;
        $rows = [];
        foreach ($data as $entry) {
            if (is_array($entry) && isset($entry['entry'])) $rows[] = [(int) ($entry['date'] ?? 0), (string) $entry['entry']];
        }
        $folded = self::fold($rows, $ctx['now']);
        self::add($ctx, 'site_errors', self::logEvidence('Web server error log for ' . $ctx['host'], $folded), implode("\n", $folded[0]));
    }

    private static function phpErrorLog(array &$ctx): void
    {
        if ($ctx['docroot'] === '') return;
        list($info, $text, $why) = self::file($ctx, $ctx['docroot'], 'error_log', true);
        if ($info === null) return;
        $facts = 'PHP error_log in the site folder (' . self::size((int) $info['size']) . ', last written ' . gmdate('Y-m-d H:i', (int) ($info['mtime'] ?? 0)) . ' UTC)';
        if ($text === null) {
            self::add($ctx, 'php_error_log', $facts . ': ' . $why . '.');

            return;
        }
        $rows = [];
        $at = 0;
        foreach (preg_split('/\r?\n/', $text) as $line) {
            // A line without its own time (the rest of a message) belongs to the line above it.
            if (preg_match('/^\[([^\]]*\d{2}:\d{2}:\d{2}[^\]]*)\]/', $line, $m)) $at = (int) strtotime($m[1]);
            $rows[] = [$at, $line];
        }
        $folded = self::fold(array_slice($rows, -2000), $ctx['now']);
        self::add($ctx, 'php_error_log', self::logEvidence($facts, $folded), implode("\n", $folded[0]));
    }

    private static function htaccess(array &$ctx): void
    {
        if ($ctx['docroot'] === '') return;
        list($info, $text, $why) = self::file($ctx, $ctx['docroot'], '.htaccess');
        if ($info === null) return;
        $facts = '.htaccess in the site folder (last changed ' . gmdate('Y-m-d H:i', (int) ($info['mtime'] ?? 0)) . ' UTC)';
        if ($text === null) {
            self::add($ctx, 'htaccess', $facts . ': ' . $why . '.');

            return;
        }
        $lines = [];
        foreach (preg_split('/\r?\n/', $text) as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#') continue;
            // Values set for the site's code can be keys or passwords: the name stays, the value goes.
            $lines[] = preg_replace(['/^(SetEnv\s+\S+)\s+.*$/i', '/^(RequestHeader\s+\w+\s+\S+)\s+.*$/i'], '$1 [hidden]', $line);
        }
        self::add($ctx, 'htaccess', $facts . ', ' . count($lines) . " lines without comments:\n" . implode("\n", $lines));
    }

    private static function php(array &$ctx): void
    {
        $data = self::read($ctx, 'LangPHP', 'php_get_vhost_versions');
        if (!is_array($data)) return;
        foreach ($data as $v) {
            if (!is_array($v)) continue;
            if (($ctx['docroot'] !== '' && rtrim((string) ($v['documentroot'] ?? ''), '/') === $ctx['docroot']) || strtolower((string) ($v['vhost'] ?? '')) === $ctx['host']) {
                $children = (int) ($v['php_fpm_pool_parms']['pm_max_children'] ?? 0);
                self::add($ctx, 'php', 'PHP for this site: ' . (string) ($v['version'] ?? 'unknown') . ', PHP-FPM ' . (!empty($v['php_fpm']) ? 'on' . ($children ? ' (at most ' . $children . ' processes)' : '') : 'off') . '.');

                return;
            }
        }
    }

    private static function nodeApps(array &$ctx): void
    {
        $data = self::read($ctx, 'PassengerApps', 'list_applications');
        if (!is_array($data) || !$data) return;
        $lines = [];
        $mine = null;
        foreach (array_slice(array_values($data), 0, 5) as $app) {
            if (!is_array($app)) continue;
            // Only named fields: an app's environment variables can hold keys and are never read.
            $on = !empty($app['enabled']) && $app['enabled'] !== 'false';
            $appHost = preg_replace('/^www\./', '', strtolower((string) ($app['domain'] ?? '')));
            $lines[] = (string) ($app['name'] ?? '?') . ': ' . $appHost . (string) ($app['base_uri'] ?? '/') . ', folder ' . (string) ($app['path'] ?? '?')
                . ', ' . ($on ? 'switched on' : 'SWITCHED OFF') . ', mode ' . (string) ($app['deployment_mode'] ?? '?');
            if ($mine === null && $appHost === $ctx['host']) $mine = $app + ['_on' => $on];
        }
        if (!$lines) return;
        self::add($ctx, 'node_apps', "Apps in cPanel's Application Manager (Node.js, Python or Ruby):\n" . implode("\n", $lines));
        if ($mine === null) return;
        if (!$mine['_on']) $ctx['findings'][] = 'The app "' . (string) ($mine['name'] ?? '') . '" for this address is switched off in cPanel\'s Application Manager.';
        $path = rtrim((string) ($mine['path'] ?? ''), '/');
        if ($path === '' || $path[0] !== '/') return;
        list($info, $text) = self::file($ctx, $path, 'stderr.log', true);
        if ($info === null || $text === null) return;
        // The lines carry no time of their own, so the file's last write stands in for all of them.
        $rows = [];
        foreach (array_slice(preg_split('/\r?\n/', $text), -400) as $line) $rows[] = [(int) ($info['mtime'] ?? 0), $line];
        $folded = self::fold($rows, $ctx['now']);
        self::add($ctx, 'node_log', self::logEvidence('The app\'s error output (stderr.log, last written ' . gmdate('Y-m-d H:i', (int) ($info['mtime'] ?? 0)) . ' UTC)', $folded), implode("\n", $folded[0]));
    }

    private static function ssl(array &$ctx): void
    {
        $data = self::read($ctx, 'SSL', 'installed_hosts');
        if (!is_array($data)) return;
        $covers = static function (array $names, string $host) {
            foreach ($names as $name) {
                $name = strtolower((string) $name);
                if ($name === $host || (strpos($name, '*.') === 0 && substr($host, strpos($host, '.') ?: 0) === substr($name, 1))) return true;
            }

            return false;
        };
        foreach ($data as $site) {
            $cert = is_array($site) ? (array) ($site['certificate'] ?? []) : [];
            $names = (array) ($cert['domains'] ?? []);
            if (!$cert || !$covers($names, $ctx['host'])) continue;
            $left = (int) ($cert['not_after'] ?? 0) - $ctx['now'];
            $days = (int) ($left / 86400); // whole days, towards zero: 5.2 days ago is "5 days ago"
            $expired = $left < 0;
            $issuer = trim((string) (($cert['issuer.organizationName'] ?? '') ?: ($cert['issuer.commonName'] ?? '')));
            self::add($ctx, 'ssl', 'Certificate installed for ' . $ctx['host'] . ': issued by ' . ($issuer !== '' ? $issuer : 'unknown')
                . ', valid until ' . gmdate('Y-m-d', (int) ($cert['not_after'] ?? 0)) . ' (' . (!$expired ? $days . ' days left' : 'EXPIRED ' . -$days . ' days ago') . ')'
                . ', self-signed: ' . (!empty($cert['is_self_signed']) ? 'yes' : 'no') . ', free automatic certificate (AutoSSL): ' . (!empty($cert['is_autossl']) ? 'yes' : 'no')
                . ', covers www.' . $ctx['host'] . ': ' . ($covers($names, 'www.' . $ctx['host']) ? 'yes' : 'no') . '. Names: ' . implode(', ', array_slice($names, 0, 8)) . '.');
            if ($expired) $ctx['findings'][] = 'The installed SSL certificate expired ' . -$days . ' days ago.';
            if (!empty($cert['is_self_signed'])) $ctx['findings'][] = 'The installed SSL certificate is self-signed, so browsers do not trust it.';

            return;
        }
        self::add($ctx, 'ssl', 'No installed certificate on this account covers ' . $ctx['host'] . ' (' . count($data) . ' other certificates installed).');
        $ctx['findings'][] = 'No SSL certificate is installed for ' . $ctx['host'] . '.';
    }

    private static function quota(array &$ctx): void
    {
        $q = self::read($ctx, 'Quota', 'get_local_quota_info');
        if (!is_array($q)) return;
        $part = static function ($used, $limit, bool $bytes) {
            $used = (float) $used;
            $limit = (float) $limit;
            $show = static function ($n) use ($bytes) { return $bytes ? self::size((int) $n) : number_format($n); };

            return [$limit > 0 ? $show($used) . ' of ' . $show($limit) . ' (' . round($used / $limit * 100) . '%)' : $show($used) . ', no limit', $limit > 0 ? $used / $limit : 0];
        };
        $disk = $part($q['bytes_used'] ?? 0, $q['byte_limit'] ?? 0, true);
        $files = $part($q['inodes_used'] ?? 0, $q['inode_limit'] ?? 0, false);
        self::add($ctx, 'quota', 'Disk space used: ' . $disk[0] . '. Files: ' . $files[0] . '.');
        if ($disk[1] >= 0.97) $ctx['findings'][] = 'The account\'s disk space is full or nearly full (' . round($disk[1] * 100) . '%).';
        if ($files[1] >= 0.97) $ctx['findings'][] = 'The account has reached, or nearly reached, its limit on the number of files (' . round($files[1] * 100) . '%).';
    }

    private static function size(int $bytes): string
    {
        return $bytes >= 1073741824 ? round($bytes / 1073741824, 1) . ' GB' : ($bytes >= 1048576 ? round($bytes / 1048576, 1) . ' MB' : max(0, (int) ceil($bytes / 1024)) . ' KB');
    }
}
