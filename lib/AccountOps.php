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

    /** A time written without its zone can be read up to 26 hours wrong; such a line is old only when it is old in every zone. */
    const ZONE_SLACK = 93600;

    const LINES = 10;
    const EVIDENCE_CHARS = 3000;

    /**
     * Error lines asked of the panel. 500 got no answer in 5 seconds on a live LiteSpeed server, 300 (cPanel's own
     * number) answered that day and got none later, when the site had few fresh errors. The looks show ten distinct
     * lines of the last day, so 100 is enough. Not proven live: that fewer lines make the read quicker.
     */
    const ERROR_LINES = 100;

    /**
     * Looks per diagnostic category: the time budget may end the list early. The quick file reads come before the
     * web server's error log, which a busy server can take seconds to search (seen live), so a slow log costs the
     * log only.
     */
    const LOOKS = [
        'web' => ['siteAnswer', 'htaccess', 'siteFolder', 'dbConfig', 'phpErrorLog', 'siteErrors', 'php', 'nodeApps', 'quota'],
        'ssl' => ['ssl'],
        'email' => ['quota'],
        'all' => ['siteAnswer', 'htaccess', 'siteFolder', 'dbConfig', 'phpErrorLog', 'siteErrors', 'php', 'nodeApps', 'ssl', 'quota'],
    ];

    /** The start pages a web server looks for when .htaccess names none (cPanel's usual list, shortened). */
    const START_PAGES = ['index.php', 'index.html', 'index.htm', 'index.shtml', 'index.xhtml', 'index.phtml', 'index.cgi', 'index.pl', 'default.html', 'default.htm'];

    /** Test seam: fn(string $host): string[] the addresses a name points to. */
    public static $dns;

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
        $host = AccountGateway::hostOf($host);
        $ctx = ['host' => $host, 'stop' => $stop, 'settings' => $settings, 'now' => time(), 'acct' => null, 'docroot' => '',
            'checks' => [], 'findings' => [], 'match' => '', 'calls' => 0, 'failed' => [],
            'intent' => $intent, 'silent' => 0, 'ip' => '', 'vhost' => '', 'code' => 0, 'points' => '', 'htaccess' => null, 'folder' => null];
        $done = static function (string $note) use (&$ctx) {
            return ['checks' => $ctx['checks'], 'note' => $note, 'calls' => $ctx['calls'], 'failed' => $ctx['failed'],
                'account' => (string) ($ctx['acct']['cp_user'] ?? '')];
        };
        $looks = self::LOOKS[$intent] ?? [];
        if (!$looks || !preg_match('/^(?=.{4,253}$)[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$/D', $host) || filter_var($host, FILTER_VALIDATE_IP)) {
            return $done('No account looks for this kind of question.');
        }
        // 6.9.41: the client's consent on Hosting Access & PIN (on unless the owner switched it off).
        require_once __DIR__ . '/ClientAccess.php';
        if (!ClientAccess::aiAllowed($clientId)) {
            return $done('The client switched off hosting checks by our support AI (Hosting Access & PIN).');
        }
        $domain = null;
        $candidates = $acct ? [$acct] : [];
        if (!$acct) {
            if ($clientId <= 0) {
                return $done('This client has no active cPanel hosting service.');
            }
            // 6.9.44: every account of the client that holds the site is asked; the one the public DNS points to wins.
            $found = AccountGateway::resolve($host, $clientId, $ctx['stop']);
            if (!$found['acct']) {
                return $done($found['error'] !== '' ? $found['error'] : 'None of this client\'s cPanel accounts answered for ' . $host . '.');
            }
            $ctx['acct'] = $found['acct'];
            $domain = $found['domain'];
            $ctx['calls'] += 1 + count($found['others']);
            if (($other = AccountGateway::othersText($found['acct'])) !== '') {
                self::add($ctx, 'copies', $other);
            }
        }
        // cPanel itself says whether the address is on the account; the answer also gives the site's folder.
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
        $ctx['ip'] = (string) ($domain['ip'] ?? '');
        $ctx['vhost'] = (string) ($domain['servername'] ?? '');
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
        $explained = $ctx['code'] === 403 ? self::refused($ctx) : 0;
        $groups = [];
        foreach (self::RULES as $rule) {
            if (isset($groups[$rule[2]]) || !preg_match($rule[0], $ctx['match'], $m)) continue;
            $groups[$rule[2]] = true;
            $ctx['findings'][] = preg_replace_callback('/\{(\d)\}/', static function ($x) use ($m) { return (string) ($m[(int) $x[1]] ?? ''); }, $rule[1]);
        }
        if ($ctx['code'] === 403 && !$explained && !array_intersect_key($groups, ['denied' => 1, 'htaccess' => 1, 'permissions' => 1])) {
            // Saying "not found" beats a guess: the reply must not name a cause nobody saw.
            $normal = [];
            if ($ctx['points'] === 'here') $normal[] = 'the name points to this hosting account';
            if ($ctx['folder']) $normal[] = 'the site folder' . ($ctx['folder']['mode'] !== '' ? ' has permissions ' . $ctx['folder']['mode'] . ' and' : '') . ' holds the start page ' . $ctx['folder']['start'];
            if ($ctx['htaccess'] !== null) $normal[] = 'the top level of .htaccess has no rule that refuses every visitor';
            $ctx['findings'][] = 'Sahdev did not find why the site answers 403.' . ($normal ? ' Checked and normal: ' . implode('; ', $normal) . '.' : '')
                . ($ctx['folder'] ? '' : ' The site folder could not be listed.')
                . ($ctx['points'] === 'elsewhere' ? ' Visitors are answered by another machine first (see the site answer): its firewall and access rules are the first place to look.'
                    : ' A technician should look at the server\'s own rules (web firewall, bot protection, blocked countries or addresses, hotlink protection): they cannot be read from inside the hosting account.')
                . ' This check was made by Sahdev, not by a browser: if people can open the site, only automatic visitors are refused.';
        }
        if ($ctx['findings']) {
            $text = "What Sahdev's fixed rules found in this account's own data (log lines of the last 24 hours):\n- " . implode("\n- ", array_unique($ctx['findings']));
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
        AccountGateway::$batchSaid = '';
        try {
            $start = microtime(true);
            $out = self::bundle($host, (int) $acct['client_id'], 'all', $start + 25, Capsule::table('tblsahdevcli_settings')->first(), $acct);

            return $out + ['host' => $host, 'seconds' => round(microtime(true) - $start, 1), 'trace' => (array) ServerTelemetryService::$trace, 'batch' => AccountGateway::$batchSaid];
        } finally {
            ServerTelemetryService::$trace = null;
        }
    }

    /**
     * One read; null when it failed, was refused, or there is no time left. One read without an answer is a slow
     * function, not a dead server (seen live: the error log read, while every other read answered); the second ends the looks.
     */
    private static function read(array &$ctx, string $module, string $func, array $params = [], int $seconds = 0)
    {
        if (!isset($ctx['pre'])) self::prefetch($ctx);
        $key = $module . '::' . $func . '|' . json_encode($params);
        if (isset($ctx['pre'][$key])) {
            $r = $ctx['pre'][$key];
            unset($ctx['pre'][$key]);
        } elseif (microtime(true) + 1 > $ctx['stop']) {
            $ctx['failed'][] = $module . '::' . $func . ': not run, ' . ($ctx['silent'] > 1 ? 'the server stopped answering' : 'time budget used');

            return null;
        } else {
            $r = AccountGateway::uapi($ctx['acct'], $module, $func, $params, $ctx['stop'], $seconds);
        }
        $ctx['calls']++;
        if (!$r['ok']) {
            $ctx['failed'][] = $module . '::' . $func . ': ' . $r['error'];
            if ($r['stage'] === 'whm' && ++$ctx['silent'] > 1) $ctx['stop'] = 0;

            return null;
        }

        return $r['data'];
    }

    /** Servers that refused Batch::strict in this request: asked one read at a time. */
    private static $noBatch = [];

    /**
     * Sends the reads the looks will need in one request, before the first of them (measured live: about one second
     * per request on a busy server, which a ticket's eight seconds cannot afford for ten reads). The answers wait in
     * $ctx['pre'] for read(). The site's error log stays a read of its own: it was the slow one (seen live), and
     * a batch is only as fast as its slowest read. A read that fails in the batch, and every one after it, is
     * asked again on its own.
     */
    private static function prefetch(array &$ctx): void
    {
        $ctx['pre'] = [];
        $server = (int) ($ctx['acct']['server_id'] ?? 0);
        if (isset(self::$noBatch[$server]) || microtime(true) + 3 > $ctx['stop']) return;
        $looks = self::LOOKS[$ctx['intent']] ?? [];
        $dir = $ctx['docroot'];
        $calls = [];
        // The reads that fail most (a missing file, a package without MultiPHP) come last: cPanel stops at the first failure.
        if (in_array('quota', $looks, true)) $calls[] = ['Quota', 'get_local_quota_info', []];
        if (in_array('ssl', $looks, true)) $calls[] = ['SSL', 'installed_hosts', []];
        if (in_array('nodeApps', $looks, true)) $calls[] = ['PassengerApps', 'list_applications', []];
        if ($dir !== '' && in_array('siteFolder', $looks, true) && ($ctx['intent'] === 'all' || in_array($ctx['code'], [403, 404], true))) {
            $calls[] = ['Fileman', 'list_files', ['dir' => $dir, 'show_hidden' => 1]];
            $calls[] = ['Fileman', 'get_file_information', ['path' => $dir, 'show_hidden' => 1]];
        }
        if (in_array('php', $looks, true)) $calls[] = ['LangPHP', 'php_get_vhost_versions', []];
        if ($dir !== '' && in_array('htaccess', $looks, true)) $calls[] = ['Fileman', 'get_file_information', ['path' => $dir . '/.htaccess', 'show_hidden' => 1]];
        if ($dir !== '' && in_array('phpErrorLog', $looks, true)) $calls[] = ['Fileman', 'get_file_information', ['path' => $dir . '/error_log', 'show_hidden' => 1]];
        if (count($calls) < 2) return;
        $why = '';
        $answers = AccountGateway::batch($ctx['acct'], $calls, $ctx['stop'], $why);
        if ($answers === null) {
            // shortcut: remembered for this request only; store it per server if refusing servers turn out to be common.
            // Every read is still made one by one, so nothing goes on the "not read" list for this.
            if ($why !== 'whm') self::$noBatch[$server] = true;
            else $ctx['silent']++;

            return;
        }
        foreach ($calls as $i => $c) {
            if (isset($answers[$i])) $ctx['pre'][$c[0] . '::' . $c[1] . '|' . json_encode($c[2])] = $answers[$i];
        }
    }

    /** The read that just returned nothing was not a failure when cPanel's words say so: it leaves the "not read" list. */
    private static function answered(array &$ctx, string $pattern): bool
    {
        if (!$ctx['failed'] || !preg_match($pattern, (string) end($ctx['failed']))) return false;
        array_pop($ctx['failed']);

        return true;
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
        // show_hidden: without it cPanel refuses every name that starts with a dot, .htaccess included.
        $info = self::read($ctx, 'Fileman', 'get_file_information', ['path' => $dir . '/' . $name, 'show_hidden' => 1]);
        if ($info === null) self::answered($ctx, '/file\b.{0,300}is not available|does not exist|no such file/i'); // a missing file is an answer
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
     * @return array{0:string[],1:int,2:int,3:bool} the lines, how many older lines were left out, the newest of those,
     *         and whether that time is only the web server's own stamp
     */
    public static function fold(array $rows, int $now): array
    {
        // Oldest first, and lines of the same second stay in the order given (usort alone does not keep it before PHP 8).
        foreach ($rows as $i => $row) {
            $rows[$i][2] = $i;
            // LiteSpeed starts each line with its own time, which cPanel does not read (time 0). It is the server's
            // clock without a zone: good for the order and for showing, too loose for an exact age.
            $rows[$i][3] = (int) $row[0] === 0 && preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d/', (string) $row[1], $t) ? (int) strtotime($t[0]) : 0;
        }
        usort($rows, static function ($a, $b) { return (((int) $a[0] ?: $a[3]) - ((int) $b[0] ?: $b[3])) ?: ($a[2] - $b[2]); });
        $groups = [];
        $old = 0;
        $lastOld = 0;
        $loose = false; // the newest left-out time is only the web server's own stamp (server clock, no zone)
        foreach ($rows as $row) {
            $at = (int) $row[0];
            $line = trim((string) $row[1]);
            $stamp = '';
            // "2026-12-08 08:20:27.231578 [INFO] [1398063] [T0] [203.0.113.9:12604#APVH_example.com:443] text" keeps "[INFO] text".
            if (preg_match('/^(\d{4}-\d\d-\d\d \d\d:\d\d):\d\d(?:\.\d+)?\s+(\[[A-Z]+\]\s+)?(?:\[\d+\]\s+)?(?:\[T\d+\]\s+)?(?:\[[^\]\s]*#[^\]\s]*\]\s*)?/', $line, $m)) {
                $stamp = $at === 0 ? $m[1] : '';
                $line = ($m[2] ?? '') . substr($line, strlen($m[0]));
            }
            $line = preg_replace('/^\[[^\]]*\d{2}:\d{2}:\d{2}[^\]]*\]\s*/', '', $line);
            $line = trim(preg_replace('/\s+/', ' ', preg_replace('/\[(?:pid|tid|client|remote) [^\]]*\]\s*/i', '', $line)));
            if ($line === '' || preg_match('/^(#\d+ |(?:PHP )?Stack trace:|thrown in|PHP\s+\d+\. )/', $line)) continue;
            if (($at > 0 && $at < $now - self::RECENT_SECONDS) || ($row[3] > 0 && $row[3] < $now - self::RECENT_SECONDS - self::ZONE_SLACK)) {
                $old++;
                if (($at ?: $row[3]) > $lastOld) {
                    $lastOld = $at ?: $row[3];
                    $loose = $at === 0;
                }
                continue;
            }
            $key = md5($line);
            $count = isset($groups[$key]) ? $groups[$key][2] + 1 : 1;
            unset($groups[$key]);
            $groups[$key] = [$at, mb_strimwidth($line, 0, 240, '…'), $count, $stamp];
        }
        $lines = [];
        foreach (array_slice(array_values($groups), -self::LINES) as $g) {
            $lines[] = ($g[0] > 0 ? gmdate('Y-m-d H:i', $g[0]) . ' UTC ' : ($g[3] !== '' ? $g[3] . ' server time ' : '')) . $g[1] . ($g[2] > 1 ? ' (' . $g[2] . ' times)' : '');
        }

        return [$lines, $old, $lastOld, $loose];
    }

    /**
     * The error lines that are about one site. LiteSpeed names the site in every line ("#APVH_name") and cPanel returns
     * the lines of all the account's sites; a line that names no site is kept.
     *
     * @param mixed    $entries what Stats::get_site_errors returned
     * @param string[] $names   the site's address, and its name in the web server's configuration (an addon domain has another one)
     * @return array{0:array[],1:int} the entries kept, and how many were about other sites
     */
    public static function ofSite($entries, array $names): array
    {
        $kept = [];
        $others = 0;
        foreach (is_array($entries) ? $entries : [] as $entry) {
            if (!is_array($entry) || !isset($entry['entry'])) continue;
            $mine = !preg_match('/#APVH_([^\]\s]+)/', (string) $entry['entry'], $m);
            foreach ($mine ? [] : $names as $name) {
                $name = preg_replace('/^www\./', '', strtolower(trim((string) $name)));
                // The name must end there: example.com is not example.com.au, and a port or a suffix may follow it.
                if ($name !== '' && preg_match('/^(?:www\.)?' . preg_quote($name, '/') . '(?![a-z0-9.-])/i', $m[1])) $mine = true;
            }
            if ($mine) {
                $kept[] = $entry;
            } else {
                $others++;
            }
        }

        return [$kept, $others];
    }

    private static function logEvidence(string $title, array $folded): string
    {
        list($lines, $old, $lastOld) = $folded;
        // A stamp of the web server is shown as it was written (date() undoes the strtotime() of fold()), never as UTC.
        $newest = !empty($folded[3]) ? date('Y-m-d H:i', $lastOld) . ' server time' : gmdate('Y-m-d H:i', $lastOld) . ' UTC';
        $older = $old > 0 ? ' ' . $old . ' older lines left out' . ($lastOld > 0 ? ', the newest from ' . $newest : '') . '.' : '';

        return $lines ? $title . ', last 24 hours, newest last.' . $older . "\n" . implode("\n", $lines) : $title . ': no lines in the last 24 hours.' . $older;
    }

    private static function siteErrors(array &$ctx): void
    {
        $data = self::read($ctx, 'Stats', 'get_site_errors', ['domain' => $ctx['host'], 'log' => 'error', 'maxlines' => self::ERROR_LINES], AccountGateway::logSeconds($ctx['stop']));
        if (!is_array($data)) return;
        list($entries, $others) = self::ofSite($data, [$ctx['host'], $ctx['vhost']]);
        $rows = [];
        foreach ($entries as $entry) $rows[] = [(int) ($entry['date'] ?? 0), (string) $entry['entry']];
        $folded = self::fold($rows, $ctx['now']);
        self::add($ctx, 'site_errors', self::logEvidence('Web server error log for ' . $ctx['host'], $folded)
            . ($others > 0 ? "\n" . $others . ' lines about other sites of the same account were left out.' : ''), implode("\n", $folded[0]));
    }

    /** How the site answers now, asked from the WHMCS server, and whether its name points to this account at all. */
    private static function siteAnswer(array &$ctx): void
    {
        // The reads after this one need about three seconds: a site that hangs must not use them up.
        $wait = min(4, (int) floor($ctx['stop'] - microtime(true)) - 3);
        if ($wait < 2) return;
        $is = AccountTransaction::probe('http://' . $ctx['host'] . '/', $wait);
        $ctx['code'] = preg_match('/\b[1-5]\d\d\b/', $is['note'], $m) ? (int) $m[0] : 0;
        $ctx['page'] = $is['note'];
        $text = 'Asked just now from the WHMCS server, http://' . $ctx['host'] . '/ gives: ' . $is['note']
            . ($ctx['code'] === 403 ? ' (forbidden: the server refuses to show the page)' : ($is['score'] === 0 ? ' within ' . $wait . ' seconds' : '')) . '.';
        $points = self::$dns ? (array) call_user_func(self::$dns, $ctx['host']) : AccountGateway::lookup($ctx['host'], 'A')['values'];
        if (!$points) {
            $text .= ' The WHMCS server finds no address for this name in DNS.';
        } elseif (filter_var($ctx['ip'], FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            // (A server behind address translation shows a private address, which no name points to: nothing to compare.)
            $ctx['points'] = in_array($ctx['ip'], $points, true) ? 'here' : 'elsewhere';
            // shortcut: a proxy in front is not asked around; ask the account's own address directly when proxied sites need a sure answer.
            $text .= $ctx['points'] === 'here' ? ' The name points to this account\'s server.'
                : ' The name points to ' . implode(', ', array_slice($points, 0, 3)) . ', not to this account\'s address ' . $ctx['ip']
                    . ': visitors are answered by another machine first (a proxy such as Cloudflare, or another host).';
        }
        self::add($ctx, 'site_answer', $text);
    }

    /**
     * The site folder itself, when the site refuses or does not find its page: the folder's permissions, and whether
     * the start page the web server looks for is in it.
     */
    private static function siteFolder(array &$ctx): void
    {
        if ($ctx['docroot'] === '' || ($ctx['intent'] !== 'all' && !in_array($ctx['code'], [403, 404], true))) return;
        $self = self::read($ctx, 'Fileman', 'get_file_information', ['path' => $ctx['docroot'], 'show_hidden' => 1]);
        $list = self::read($ctx, 'Fileman', 'list_files', ['dir' => $ctx['docroot'], 'show_hidden' => 1]);
        if (!is_array($list)) return;
        // Some cPanel versions answer with one list, others with "dirs" and "files".
        $entries = isset($list['files']) || isset($list['dirs']) ? array_merge((array) ($list['dirs'] ?? []), (array) ($list['files'] ?? [])) : $list;
        $files = [];
        $dirs = [];
        foreach ($entries as $e) {
            if (!is_array($e) || !isset($e['file']) || in_array($e['file'], ['.', '..'], true)) continue;
            if (($e['type'] ?? 'file') === 'dir') {
                $dirs[] = (string) $e['file'];
            } else {
                $files[(string) $e['file']] = self::mode($e['nicemode'] ?? '');
            }
        }
        if ($entries && !$files && !$dirs) {
            // An answer in a form this code does not know must not read as "the folder is empty".
            $ctx['failed'][] = 'Fileman::list_files: the answer was not understood';

            return;
        }
        // The last DirectoryIndex line of .htaccess names the start pages; without one the server's own list counts.
        $wanted = self::START_PAGES;
        $custom = false;
        foreach ($ctx['htaccess'] !== null ? self::topLevel($ctx['htaccess']) : [] as $line) {
            if (preg_match('/^DirectoryIndex\s+(.+)$/i', $line[1], $m)) {
                $wanted = array_values(array_diff(array_map(static function ($n) { return ltrim($n, '/'); }, preg_split('/\s+/', trim($m[1]))), ['disabled']));
                $custom = true;
            }
        }
        $start = null;
        foreach ($wanted as $name) {
            // A start page in another folder is not in this listing: it is taken as present.
            if (isset($files[$name]) || strpos($name, '/') !== false) {
                $start = $name;
                break;
            }
        }
        if ($start === null && !$custom) {
            // The server's full list cannot be read from inside the account: any index.*, default.* or home.* may be on it.
            $start = current(preg_grep('/^(index|[Dd]efault|home)\.\w+$/', array_keys($files))) ?: null;
        }
        // Why a page that is there does not count: it is not on the list, or its name has capital letters.
        $other = $start !== null ? [] : array_values($custom ? array_intersect(self::START_PAGES, array_keys($files)) : preg_grep('/^index\.\w+$/i', array_keys($files)));
        $ctx['folder'] = ['mode' => self::mode(is_array($self) ? ($self['nicemode'] ?? '') : ''), 'start' => $start, 'start_mode' => $start !== null ? ($files[$start] ?? '') : '',
            'wanted' => $wanted, 'custom' => $custom, 'other' => $other];
        $names = static function (array $list) { return implode(', ', array_slice($list, 0, 30)) . (count($list) > 30 ? ' and ' . (count($list) - 30) . ' more' : ''); };
        self::add($ctx, 'site_folder', 'Site folder ' . $ctx['docroot'] . ($ctx['folder']['mode'] !== '' ? ', permissions ' . $ctx['folder']['mode'] : '') . '. '
            . ($start !== null ? 'Start page: ' . $start . ($ctx['folder']['start_mode'] !== '' ? ' (permissions ' . $ctx['folder']['start_mode'] . ')' : '') . '.' : 'Start page: none. ' . self::lookedFor($ctx['folder']) . '.')
            . "\nFiles (" . count($files) . '): ' . ($files ? $names(array_keys($files)) : 'none') . "\nFolders (" . count($dirs) . '): ' . ($dirs ? $names($dirs) : 'none'));
    }

    /** What the web server looked for in a folder without a start page, and what is there that does not count. */
    private static function lookedFor(array $f): string
    {
        return 'The web server looks for ' . ($f['custom'] ? ($f['wanted'] ? implode(', ', $f['wanted']) : 'no start page at all') . ' (set by DirectoryIndex in .htaccess)' : 'a start page such as index.php or index.html')
            . ($f['other'] ? '; ' . implode(', ', $f['other']) . ' is in the folder but ' . ($f['custom'] ? 'not on that list' : 'does not count, because the server tells capital and small letters apart') : '');
    }

    /**
     * Why the site answers 403, from what the looks found. Each cause is a finding for the reply.
     *
     * @return int how many causes were found
     */
    private static function refused(array &$ctx): int
    {
        $why = [];
        $f = $ctx['folder'];
        // The owner must get in, and so must the web server, which is in the folder's group (cPanel's 0750) or is "everybody".
        if ($f && $f['mode'] !== '' && (((int) $f['mode'][1] & 5) !== 5 || !(((int) $f['mode'][2] | (int) $f['mode'][3]) & 1))) {
            $why[] = 'The site folder has permissions ' . $f['mode'] . ', so the web server may not enter it and answers 403. It needs 0750 (cPanel\'s own setting) or 0755.';
        }
        // LiteSpeed writes one of these lines itself for a folder that has no start page for it (both seen live).
        $logged = $ctx['docroot'] !== '' && preg_match('~(Index file is not available in|Auto Index is disabled for) \[' . preg_quote($ctx['docroot'], '~') . '/\]~i', $ctx['match']);
        if ($f && $f['start'] === null) {
            $why[] = 'The site folder has no start page, and the web server answers 403 for a folder without one' . ($logged ? ' (its own log says so too)' : '') . '. ' . self::lookedFor($f)
                . '. Other pages of the site can still work. Sahdev does not create site content: the start page must be uploaded again or restored from a backup'
                . ($f['other'] ? ($f['custom'] ? ', or DirectoryIndex must name the page that is there' : ', or the page renamed to small letters') : '') . '.';
        } else {
            if ($logged) {
                // Not counted as the cause: the lines carry no time zone, so they can be from before the page was put there (seen live).
                $ctx['findings'][] = 'The web server\'s log of the last 24 hours says it found no start page in the site folder' . ($f ? ', and ' . $f['start'] . ' is there now' : '')
                    . '. If the page was put there after those lines, they are old news. If it was there all along, the server\'s own list of start pages (DirectoryIndex) does not include it: a technician can check that.';
            }
            // PHP runs as the account's own user; any other page is read by the web server itself.
            if ($f && $f['start_mode'] !== '' && !((int) $f['start_mode'][preg_match('/\.(php\d?|phtml)$/i', $f['start']) ? 1 : 3] & 4)) {
                $why[] = 'The start page ' . $f['start'] . ' has permissions ' . $f['start_mode'] . ', so the web server cannot read it and answers 403. It needs 0644.';
            }
        }
        // shortcut: only the site folder's own .htaccess is read; one in a folder above it applies too.
        $some = [];
        $only = [];
        $grantAll = false;
        $allowAll = false;
        $order = 0;
        $cond = false;
        foreach ($ctx['htaccess'] !== null ? self::topLevel($ctx['htaccess']) : [] as $line) {
            list($n, $text) = $line;
            $shown = 'line ' . $n . ': ' . mb_strimwidth($text, 0, 160, '…');
            if (preg_match('/^RewriteCond\s/i', $text)) {
                $cond = true;
            } elseif (preg_match('/^RewriteRule\s+(\S+)\s+\S+\s+\[([^\]]*)\]/i', $text, $m)) {
                // The home page is the empty path here, so only a rule whose pattern matches nothing-at-all can refuse it.
                $not = $m[1][0] === '!';
                $home = (@preg_match('~' . str_replace('~', '\\~', $not ? substr($m[1], 1) : $m[1]) . '~', '') === 1) !== $not;
                if ($home && preg_match('/(^|,)\s*(F|forbidden)\s*(,|$)/i', $m[2])) {
                    if ($cond) {
                        $some[] = $n;
                    } else {
                        $why[] = 'A rewrite rule in .htaccess answers "forbidden" for the home page, for every visitor (' . $shown . ').';
                    }
                }
                $cond = false;
            } elseif (preg_match('/^(deny\s+from\s+all|require\s+all\s+denied)\b/i', $text)) {
                $why[] = 'A rule in .htaccess refuses visitors (' . $shown . '); only an address that another line allows gets in. It can be there on purpose, for a closed or unfinished site.';
            } elseif (preg_match('/^require\s+(ip|host)\s/i', $text)) {
                $only[] = $shown;
            } elseif (preg_match('/^(deny\s+from\s+\S|require\s+not\s)/i', $text)) {
                $some[] = $n;
            } elseif (preg_match('/^order\s+allow\s*,\s*deny/i', $text)) {
                $order = $n;
            } elseif (preg_match('/^allow\s+from\s+all\b/i', $text)) {
                $allowAll = true;
            } elseif (preg_match('/^require\s+all\s+granted\b/i', $text)) {
                $grantAll = true;
            }
        }
        if ($only && !$grantAll) {
            $why[] = 'A rule in .htaccess lets in only the addresses it names and refuses every other visitor (' . $only[0] . ').';
        }
        if ($order && !$allowAll) {
            $why[] = 'The .htaccess says "Order allow,deny" (line ' . $order . ') and has no "Allow from all", so every visitor that no allow line names is refused.';
        }
        if ($some) {
            // Not a cause for everybody, so it does not count as the answer: Sahdev cannot tell whom these rules match.
            $ctx['findings'][] = 'Rules in .htaccess refuse some visitors only, by address or by a condition (line ' . implode(', ', array_slice($some, 0, 8)) . '): they explain a 403 for the visitors they match, not for everyone.';
        }
        foreach ($why as $cause) {
            $ctx['findings'][] = $cause;
        }
        if ($why && $ctx['points'] === 'elsewhere') {
            $ctx['findings'][] = 'Visitors are answered by another machine first (see the site answer), so what Sahdev found in this hosting account counts only when that machine passes visitors on to it.';
        }

        return count($why);
    }

    /**
     * The lines of an .htaccess that count for every request: no comments, and nothing inside a section that narrows
     * its rules to some files or visitors.
     *
     * @return array[] [line number, line]
     */
    private static function topLevel(string $text): array
    {
        $out = [];
        $depth = 0;
        foreach (preg_split('/\r?\n/', $text) as $i => $line) {
            $line = trim($line);
            // IfModule and its kind only ask whether the server can do something: their lines count for every request.
            if ($line === '' || $line[0] === '#' || preg_match('~^</?\s*If(Module|Define|Version)\b~i', $line)) continue;
            if (strncmp($line, '</', 2) === 0) {
                $depth = max(0, $depth - 1);
            } elseif ($line[0] === '<') {
                $depth++;
            } elseif ($depth === 0) {
                $out[] = [$i + 1, $line];
            }
        }

        return $out;
    }

    /** Permissions as four digits ("0644"), or '' when the server gave none. */
    private static function mode($nice): string
    {
        // cPanel gives "0644" or the number 644; anything else is not guessed at.
        return preg_match('/^[0-7]{3,4}$/D', (string) $nice) ? str_pad((string) $nice, 4, '0', STR_PAD_LEFT) : '';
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

    /**
     * 6.9.47: a site that answers with a server error or a database error: the database WordPress (wp-config.php) asks
     * for, checked against the account's own databases and database users. The password is never read out or shown;
     * cPanel's API cannot test it, so a right name with a wrong password is said as the likely cause.
     */
    private static function dbConfig(array &$ctx): void
    {
        $page = (string) ($ctx['page'] ?? '');
        if ($ctx['docroot'] === '' || !($ctx['code'] >= 500 || stripos($page, 'database') !== false || stripos($page, 'critical error') !== false)) return;
        list($info, $text) = self::file($ctx, $ctx['docroot'], 'wp-config.php');
        if ($info === null || $text === null) return;
        $dbs = self::read($ctx, 'Mysql', 'list_databases');
        $w = is_array($dbs) ? self::wpDb($text, $dbs, (string) ($ctx['acct']['cp_user'] ?? '')) : null;
        if (!$w) return;
        self::add($ctx, 'db_config', implode("\n", $w['lines']));
        if ($w['finding'] !== '') $ctx['findings'][] = $w['finding'];
    }

    /**
     * 6.9.48: what wp-config.php asks for (database, user, host; never the password) against the account's databases
     * and the users with rights on each (Mysql::list_databases). cPanel puts the account name and "_" in front of
     * every database and user name, so a site moved into another account asks for names this account cannot have;
     * the copy is the database with the same name after the prefix. Shared by the looks, the fix and the fix chat.
     *
     * @param string $config wp-config.php
     * @param array  $dbs    Mysql::list_databases rows (database, users)
     * @return array|null null when the file names no database; else name, user, host, has_db, user_ok, users (of the
     *                    named database), candidate (db, user) or null, all (name => users), lines, finding
     */
    public static function wpDb(string $config, array $dbs, string $cpUser = ''): ?array
    {
        $config = self::wpStrip($config);
        $want = [];
        foreach (['DB_NAME', 'DB_USER', 'DB_HOST'] as $k) {
            if (preg_match('/define\(\s*[\'"]' . $k . '[\'"]\s*,\s*[\'"]([^\'"]{0,128})[\'"]\s*\)/', $config, $m)) $want[$k] = $m[1];
        }
        if (!isset($want['DB_NAME'], $want['DB_USER'])) return null;
        $all = [];
        foreach ($dbs as $db) {
            $n = is_array($db) ? (string) ($db['database'] ?? '') : '';
            if (preg_match('/^[A-Za-z0-9_]{1,64}$/D', $n)) {
                $all[$n] = array_values(array_filter(array_map('strval', (array) ($db['users'] ?? [])), static function ($u) { return preg_match('/^[A-Za-z0-9_.-]{1,64}$/D', $u) === 1; }));
            }
        }
        $tail = static function (string $name) { $i = strpos($name, '_'); return strtolower($i === false ? $name : substr($name, $i + 1)); };
        $named = null;
        foreach ($all as $n => $u) {
            if (strcasecmp($n, $want['DB_NAME']) === 0) $named = $n;
        }
        $users = $named !== null ? $all[$named] : [];
        $userOk = $named !== null && in_array(strtolower($want['DB_USER']), array_map('strtolower', $users), true);
        // The user has rights on this one database only, so nothing else in the account logs in with it.
        $rights = 0;
        foreach ($all as $u) {
            if (in_array(strtolower($want['DB_USER']), array_map('strtolower', $u), true)) $rights++;
        }
        // The copy: the named database with another user, or the one database whose name after the prefix is the same.
        $db = $named;
        if ($named === null) {
            $same = array_values(array_filter(array_keys($all), static function ($n) use ($tail, $want) { return $tail($n) === $tail($want['DB_NAME']); }));
            $db = count($same) === 1 ? $same[0] : null;
        }
        $candidate = null;
        if (!$userOk && $db !== null) {
            $same = array_values(array_filter($all[$db], static function ($u) use ($tail, $want) { return $tail($u) === $tail($want['DB_USER']); }));
            $user = count($same) === 1 ? $same[0] : (count($all[$db]) === 1 ? $all[$db][0] : null);
            $candidate = $user !== null ? ['db' => $db, 'user' => $user] : null;
        }
        $lines = ['wp-config.php asks for database ' . $want['DB_NAME'] . ' as user ' . $want['DB_USER'] . ' on ' . ($want['DB_HOST'] ?? 'localhost') . ' (password not shown).'];
        $host = strtolower((string) ($want['DB_HOST'] ?? 'localhost'));
        // Without the port or the socket path (localhost:3306, localhost:/var/lib/mysql/mysql.sock); ::1 has no port to cut.
        if (!in_array($host === '::1' ? $host : preg_replace('/:(\d+|\/.*)$/', '', $host), ['localhost', '127.0.0.1', '::1', ''], true)) {
            $lines[] = 'The database host is not this server: if that server is not reachable, the site cannot connect.';
        }
        $list = [];
        foreach (array_slice($all, 0, 15, true) as $n => $u) {
            $list[] = $n . ' (users with rights: ' . ($u ? implode(', ', array_slice($u, 0, 5)) : 'none') . ')';
        }
        $finding = '';
        if ($named === null) {
            $lines[] = 'This account has no database named ' . $want['DB_NAME'] . '.';
            $lines[] = $all ? 'Its databases: ' . implode('; ', $list) . (count($all) > 15 ? '; and ' . (count($all) - 15) . ' more' : '') . '.' : 'The account has no databases at all.';
            $prefix = $cpUser !== '' ? substr($cpUser, 0, 8) . '_' : '';
            if ($candidate) {
                $lines[] = 'cPanel puts the account name in front of database names' . ($prefix !== '' ? ' (' . $prefix . ')' : '') . ', so after a move the copy is ' . $candidate['db']
                    . ' with user ' . $candidate['user'] . '. wp-config.php still names the old ones.';
                $finding = 'wp-config.php names database ' . $want['DB_NAME'] . ', but this account has the copy as ' . $candidate['db'] . ' (user ' . $candidate['user'] . '): the names were not changed after the move.';
            } else {
                $lines[] = $db !== null ? 'Database ' . $db . ' looks like the copy, but Sahdev cannot tell which of its users the site should use.'
                    : 'No database here has the same name after the account prefix, so the database was probably not moved with the site.';
                $finding = 'The site asks for database ' . $want['DB_NAME'] . ', which this cPanel account does not have.';
            }
        } elseif (!$userOk) {
            $lines[] = 'The database exists, but user ' . $want['DB_USER'] . ' has no rights on it (users with rights: ' . ($users ? implode(', ', array_slice($users, 0, 10)) : 'none') . ').';
            $finding = 'Database user ' . $want['DB_USER'] . ' has no rights on ' . $want['DB_NAME'] . '.';
        } else {
            $lines[] = 'The database exists and the user has rights on it. If the page still says it cannot connect, the password in wp-config.php most likely differs from the user\'s password in cPanel (Sahdev cannot test passwords)'
                . ($rights === 1 ? '; Sahdev can set the user\'s password to the one WordPress uses, as this user has rights on this database only.' : '.');
        }

        return ['name' => $want['DB_NAME'], 'user' => $want['DB_USER'], 'host' => $want['DB_HOST'] ?? 'localhost', 'has_db' => $named !== null, 'user_ok' => $userOk,
            'own_user' => $userOk && $rights === 1, 'has_pw' => self::wpPassword($config, $want['DB_USER']) !== null,
            'users' => $users, 'candidate' => $candidate, 'all' => $all, 'lines' => $lines, 'finding' => $finding];
    }

    /**
     * wp-config.php without its comments, so a commented-out define left from a move is never read as the live one.
     * PHP's own tokenizer does it: a salt or password that holds "//" or a slash and a star stays whole.
     */
    private static function wpStrip(string $config): string
    {
        if (!function_exists('token_get_all')) {
            return $config;
        }
        $out = '';
        foreach (token_get_all($config) as $t) {
            $out .= is_array($t) ? (in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true) ? "\n" : $t[1]) : $t;
        }

        return $out;
    }

    /**
     * 6.9.48: the database password in wp-config.php, when the file names $user as DB_USER; null otherwise or when the
     * value is empty or escaped. Read only to hand it to cPanel (AccountGateway::act db_password); never shown or kept.
     */
    public static function wpPassword(string $config, string $user): ?string
    {
        $config = self::wpStrip($config);
        if (!preg_match('/define\(\s*[\'"]DB_USER[\'"]\s*,\s*[\'"]([^\'"]{1,128})[\'"]\s*\)/', $config, $u) || strcasecmp($u[1], $user) !== 0
            || preg_match_all('/define\(\s*[\'"]DB_PASSWORD[\'"]/', $config) !== 1
            || !preg_match('/define\(\s*[\'"]DB_PASSWORD[\'"]\s*,\s*(?:\'([^\'\\\\]{1,128})\'|"([^"\\\\$]{1,128})")\s*\)/', $config, $m)) {
            return null;
        }

        return ($m[1] ?? '') !== '' ? $m[1] : $m[2];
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
        $ctx['htaccess'] = $text;
        $lines = [];
        foreach (preg_split('/\r?\n/', $text) as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#') continue;
            // Values set for the site's code can be keys or passwords: the name stays, the value goes.
            $line = preg_replace(['/^(SetEnv\s+\S+)\s+.*$/i', '/^((?:Request)?Header\s+(?:always\s+)?\w+\s+\S+)\s+.*$/i'], '$1 [hidden]', $line);
            // SetEnvIf keeps its test, the value after "=" goes.
            $lines[] = preg_replace_callback('/^(SetEnvIf(?:NoCase)?\s+)(.*)$/i', static function ($m) {
                return $m[1] . preg_replace('/=("[^"]*"|\S+)/', '=[hidden]', $m[2]);
            }, $line);
        }
        self::add($ctx, 'htaccess', $facts . ', ' . count($lines) . " lines without comments:\n" . implode("\n", $lines));
    }

    private static function php(array &$ctx): void
    {
        $data = self::read($ctx, 'LangPHP', 'php_get_vhost_versions');
        if ($data === null && self::answered($ctx, '/feature\W{1,8}multiphp/i')) {
            self::add($ctx, 'php', 'PHP for this site: the hosting package has no PHP version chooser (cPanel feature "MultiPHP"), so the site runs the server\'s standard PHP version and cannot change it.');
        }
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
        // The entry of the site's own vhost serves it; another entry that lists the name too (an old one) comes after.
        $own = $rest = [];
        foreach ($data as $site) {
            if (is_array($site) && $ctx['vhost'] !== '' && strtolower((string) ($site['servername'] ?? '')) === strtolower($ctx['vhost'])) {
                $own[] = $site;
            } else {
                $rest[] = $site;
            }
        }
        foreach (array_merge($own, $rest) as $site) {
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
