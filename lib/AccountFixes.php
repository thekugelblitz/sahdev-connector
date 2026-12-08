<?php
namespace SahdevCloud\Lib;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

/**
 * The fixes staff can apply to one site inside the customer's own hosting account. Each is one AccountTransaction
 * change: read back, checked against how the site answers, undone by itself when the site answers worse, and
 * undoable for 48 hours.
 *
 *   php_version  the site's PHP version, to another version installed on the server
 *   php_ini      one PHP setting of the site (AccountGateway::DIRECTIVES)
 *   https        the redirect to HTTPS, on or off
 *   htaccess     switch off the lines of one .htaccess whose command the web server rejects ("Invalid command")
 *
 * survey() reads what is there now and what the site's own error lines suggest. apply() reads everything again and
 * works the change out itself: a form can only name a fix, it never supplies file content or a path outside the
 * account.
 */
class AccountFixes
{
    /** Seconds all reads of one survey may take together. */
    const SURVEY_SECONDS = 25;

    /** Megabytes the memory suggestion steps through. A site that wants more than the last step goes to a person. */
    const MEMORY_STEPS = [128, 256, 512];

    /** Seconds the run-time suggestion steps through. */
    const TIME_STEPS = [60, 120, 300];

    /** Put in front of each .htaccess line Sahdev switches off, so the customer sees who did it. */
    const MARK = '# Switched off by Sahdev: ';

    /**
     * What Sahdev can change for this site now, and what its error lines of the last day suggest.
     *
     * @param string $path the page whose answer is checked before and after a change, for example "/" or "/shop/"
     * @return array error; or host, account, server, ready, url, path, php (vhost, version, versions, expect) or null,
     *               directives (name => [value, expect]), https (on, can, domains, expect) or null, offers, failed
     */
    public static function survey(string $domain, string $path = '/'): array
    {
        $facts = self::facts($domain, $path);

        return isset($facts['error']) ? $facts : $facts[1];
    }

    /**
     * Applies one fix as a transaction. $input names it: value (php_version, php_ini, https), directive (php_ini),
     * dir and command (htaccess), and expect, the fingerprint of the state survey() showed.
     *
     * @return array{ok:bool,status:string,id:int,message:string,steps:array} as AccountTransaction::run()
     */
    public static function apply(string $domain, string $fix, array $input, string $by, string $path = '/'): array
    {
        $refuse = static function (string $message) {
            return ['ok' => false, 'status' => 'refused', 'id' => 0, 'message' => $message, 'steps' => []];
        };
        $expect = (string) ($input['expect'] ?? '');
        if (!preg_match('/^[a-f0-9]{64}$/D', $expect)) {
            return $refuse('Look for fixes again first: this form does not say which state it was made for.');
        }
        $facts = self::facts($domain, $path, $fix !== '' ? $fix : 'none');
        if (isset($facts['error'])) {
            return $refuse($facts['error']);
        }
        list($acct, $s) = $facts;
        $host = $s['host'];
        $value = trim((string) ($input['value'] ?? ''));
        if ($fix === 'php_version') {
            if (!$s['php'] || !in_array($value, $s['php']['versions'], true)) {
                return $refuse('That PHP version is not installed on this server.');
            }
            $change = ['kind' => 'php_version', 'vhost' => $s['php']['vhost'], 'after' => $value, 'label' => 'PHP version of ' . $host . ': ' . $s['php']['version'] . ' to ' . $value];
        } elseif ($fix === 'php_ini') {
            $name = (string) ($input['directive'] ?? '');
            $value = strtoupper($value);
            if (!$s['php'] || !isset($s['directives'][$name])) {
                return $refuse('cPanel does not offer this PHP setting for the site.');
            }
            $change = ['kind' => 'php_ini', 'vhost' => $s['php']['vhost'], 'directive' => $name, 'after' => $value,
                'label' => 'PHP ' . $name . ' of ' . $host . ': ' . $s['directives'][$name]['value'] . ' to ' . $value];
        } elseif ($fix === 'https') {
            $value = $value === '1' ? '1' : '0';
            if (!$s['https']) {
                return $refuse('The server did not say whether this site redirects to HTTPS.');
            }
            if ($value === '1' && !$s['https']['can']) {
                return $refuse('The site has no valid certificate, so the redirect to HTTPS would lock visitors out. Fix the certificate first.');
            }
            $change = ['kind' => 'https', 'domain' => $host, 'domains' => $s['https']['domains'], 'after' => $value,
                'label' => 'Redirect to HTTPS for ' . $host . ': switched ' . ($value === '1' ? 'on' : 'off')];
        } elseif ($fix === 'htaccess') {
            $dir = rtrim((string) ($input['dir'] ?? ''), '/');
            $command = (string) ($input['command'] ?? '');
            $plan = self::htaccessPlan($acct, $dir, $command, microtime(true) + 10);
            if (is_string($plan)) {
                return $refuse($plan);
            }
            $change = ['dir' => $dir, 'file' => '.htaccess', 'after' => $plan['after'],
                'label' => 'Switched off ' . count($plan['lines']) . ' line' . (count($plan['lines']) === 1 ? '' : 's') . ' with "' . $command . '" in ' . $dir . '/.htaccess'];
        } else {
            return $refuse('Sahdev does not know this fix.');
        }

        return AccountTransaction::run($acct, $change + ['expect' => $expect, 'url' => $s['url'], 'source' => 'staff', 'by' => $by]);
    }

    /**
     * The account (with its server key, never shown) and the facts of the site, read from the server now.
     *
     * @param string $for the one fix that is about to be applied, which needs fewer reads; empty: everything
     * @return array [account, facts], or ['error' => why]
     */
    private static function facts(string $domain, string $path, string $for = ''): array
    {
        $host = preg_replace('/^www\./', '', strtolower(trim($domain)));
        $acct = $host !== '' ? AccountGateway::byDomain($host) : null;
        if (!$acct) {
            return ['error' => 'No active cPanel hosting service in WHMCS has the domain "' . $host . '". Enter the main domain of a service.'];
        }
        $stop = microtime(true) + self::SURVEY_SECONDS;
        $failed = [];
        $read = static function (string $module, string $func, array $params = []) use ($acct, $stop, &$failed) {
            $r = AccountGateway::uapi($acct, $module, $func, $params, $stop);
            if (!$r['ok']) {
                $failed[] = $module . '::' . $func . ': ' . $r['error'];
            }

            return $r['ok'] ? $r['data'] : null;
        };
        $d = $read('DomainInfo', 'single_domain_data', ['domain' => $host, 'return_https_redirect_status' => 1]);
        $home = is_array($d) ? rtrim((string) ($d['homedir'] ?? ''), '/') : '';
        if ($home === '' || strcasecmp((string) ($d['user'] ?? $acct['cp_user']), (string) $acct['cp_user']) !== 0) {
            return ['error' => trim('The server did not confirm that ' . $host . ' is on cPanel account ' . $acct['cp_user'] . '. ' . implode(' ', $failed))];
        }
        $acct['homedir'] = $home;
        $docroot = rtrim((string) ($d['documentroot'] ?? ''), '/');
        $path = preg_match('~^/[^\s#]{0,200}$~D', $path) ? $path : '/';
        $s = ['host' => $host, 'account' => (string) $acct['cp_user'], 'server' => trim((string) (($acct['hostname'] ?? '') ?: ($acct['ipaddress'] ?? ''))),
            'ready' => AccountTransaction::serverReady((int) $acct['server_id']), 'url' => 'http://' . $host . $path, 'path' => $path,
            'php' => null, 'directives' => [], 'https' => null, 'offers' => [], 'failed' => []];
        if (isset($d['is_https_redirecting'])) {
            $on = !empty($d['is_https_redirecting']);
            // cPanel wants an addon domain together with the subdomain it is built on.
            $domains = array_unique(array_filter([$host, ($d['type'] ?? '') === 'addon_domain' ? strtolower((string) ($d['servername'] ?? '')) : '']));
            $s['https'] = ['on' => $on, 'can' => !empty($d['can_https_redirect']), 'domains' => implode(',', $domains), 'expect' => hash('sha256', $on ? '1' : '0')];
        }

        $php = in_array($for, ['', 'php_version', 'php_ini'], true);
        foreach ($php ? (array) $read('LangPHP', 'php_get_vhost_versions') : [] as $v) {
            if (is_array($v) && isset($v['vhost'], $v['version']) && (strtolower((string) $v['vhost']) === $host || ($docroot !== '' && rtrim((string) ($v['documentroot'] ?? ''), '/') === $docroot))) {
                $s['php'] = ['vhost' => strtolower((string) $v['vhost']), 'version' => (string) $v['version'], 'versions' => [], 'expect' => hash('sha256', (string) $v['version'])];
                break;
            }
        }
        if ($s['php'] && $for !== 'php_ini') {
            $installed = $read('LangPHP', 'php_get_installed_versions');
            foreach (is_array($installed) ? (array) ($installed['versions'] ?? []) : [] as $version) {
                if (is_string($version) && AccountGateway::settingAccepts(['kind' => 'php_version'], $version)) {
                    $s['php']['versions'][] = $version;
                }
            }
        }
        if ($s['php'] && $for !== 'php_version') {
            $ini = $read('LangPHP', 'php_ini_get_user_basic_directives', ['type' => 'vhost', 'vhost' => $s['php']['vhost']]);
            foreach (is_array($ini) ? (array) ($ini['directives'] ?? []) : [] as $row) {
                $name = is_array($row) ? (string) ($row['key'] ?? '') : '';
                if (isset(AccountGateway::DIRECTIVES[$name]) && is_scalar($row['value'] ?? null)) {
                    $s['directives'][$name] = ['value' => (string) $row['value'], 'expect' => hash('sha256', (string) $row['value'])];
                }
            }
            ksort($s['directives']);
        }
        if ($for === '') {
            // Only this site's lines: an error of another site of the account must not become an offer here.
            $lines = AccountOps::ofSite($read('Stats', 'get_site_errors', ['domain' => $host, 'log' => 'error', 'maxlines' => AccountOps::ERROR_LINES]), [$host, (string) ($d['servername'] ?? '')]);
            $s['offers'] = self::offers($acct, $s, $lines[0], $stop);
        }
        $s['failed'] = $failed;

        return [$acct, $s];
    }

    /** What the web server's error lines of the last day suggest, as fixes apply() can make. */
    private static function offers(array $acct, array $s, $entries, float $stop): array
    {
        $text = '';
        foreach (is_array($entries) ? $entries : [] as $entry) {
            // A line without a time counts as recent: the server keeps only its newest lines.
            if (is_array($entry) && isset($entry['entry']) && ((int) ($entry['date'] ?? 0) === 0 || (int) $entry['date'] >= time() - AccountOps::RECENT_SECONDS)) {
                $text .= $entry['entry'] . "\n";
            }
        }
        $offers = [];
        $step = static function (array $steps, int $above) {
            foreach ($steps as $n) {
                if ($n > $above) {
                    return $n;
                }
            }

            return 0;
        };
        if (isset($s['directives']['memory_limit']) && preg_match_all('/Allowed memory size of (\d+) bytes exhausted/i', $text, $m)) {
            $now = $s['directives']['memory_limit'];
            $has = self::megabytes($now['value']);
            $to = $has > 0 ? $step(self::MEMORY_STEPS, max($has, (int) ceil(max(array_map('intval', $m[1])) / 1048576))) : 0;
            if ($to > 0) {
                $offers[] = ['fix' => 'php_ini', 'title' => 'Raise the PHP memory limit from ' . $now['value'] . ' to ' . $to . 'M',
                    'why' => 'The site ran out of PHP memory ' . count($m[1]) . ' time' . (count($m[1]) === 1 ? '' : 's') . ' in its newest error lines.',
                    'input' => ['directive' => 'memory_limit', 'value' => $to . 'M'], 'expect' => $now['expect'], 'lines' => []];
            }
        }
        if (isset($s['directives']['max_execution_time']) && preg_match_all('/Maximum execution time of (\d+) seconds? exceeded/i', $text, $m)) {
            $now = $s['directives']['max_execution_time'];
            $to = (int) $now['value'] > 0 ? $step(self::TIME_STEPS, max((int) $now['value'], max(array_map('intval', $m[1])))) : 0;
            if ($to > 0) {
                $offers[] = ['fix' => 'php_ini', 'title' => 'Let PHP scripts run ' . $to . ' seconds, not ' . $now['value'],
                    'why' => 'A PHP script of the site was stopped for running too long ' . count($m[1]) . ' time' . (count($m[1]) === 1 ? '' : 's') . ' in its newest error lines.',
                    'input' => ['directive' => 'max_execution_time', 'value' => (string) $to], 'expect' => $now['expect'], 'lines' => []];
            }
        }
        if (preg_match_all('~(/[^\s:]+)/\.htaccess: Invalid command \'([^\']{1,60})\'~', $text, $m, PREG_SET_ORDER)) {
            $seen = [];
            foreach ($m as $hit) {
                if (isset($seen[$hit[1] . '|' . strtolower($hit[2])]) || count($seen) >= 3) {
                    continue;
                }
                $seen[$hit[1] . '|' . strtolower($hit[2])] = true;
                $plan = self::htaccessPlan($acct, $hit[1], $hit[2], $stop);
                if (is_array($plan)) {
                    $offers[] = ['fix' => 'htaccess', 'title' => 'Switch off ' . count($plan['lines']) . ' line' . (count($plan['lines']) === 1 ? '' : 's') . ' in ' . $hit[1] . '/.htaccess',
                        'why' => 'The web server rejects the command "' . $hit[2] . '" there, and answers with an error for every page until the line is gone.',
                        'input' => ['dir' => $hit[1], 'command' => $hit[2]], 'expect' => $plan['hash'], 'lines' => $plan['lines']];
                }
            }
        }

        return $offers;
    }

    /**
     * One .htaccess with every line that uses $command switched off (a "#" and a note in front of it).
     *
     * @return array|string after (the new bytes), hash (sha256 of the file now), lines ([number, text] of each line
     *                      switched off, values that can be secrets hidden); or why there is no such change
     */
    private static function htaccessPlan(array $acct, string $dir, string $command, float $stop)
    {
        $home = rtrim((string) ($acct['homedir'] ?? ''), '/');
        if (!preg_match('/^[A-Za-z][A-Za-z0-9_]{0,59}$/D', $command) || $home === '' || strpos($dir . '/', $home . '/') !== 0 || preg_match('~(^|/)\.\.?(/|$)~', $dir)) {
            return 'This is not a line Sahdev switches off.';
        }
        $file = AccountGateway::fileGet($acct, $dir, '.htaccess', $stop);
        if (!$file['ok']) {
            return 'The .htaccess file could not be read: ' . $file['error'];
        }
        $after = '';
        $lines = [];
        $more = false;
        foreach (preg_split('/(?<=\n)/', $file['bytes']) as $i => $line) {
            if ($line !== '' && ($more || preg_match('/^[ \t]*' . $command . '(?=[ \t\r\n]|$)/i', $line))) {
                $lines[] = [$i + 1, mb_strimwidth(preg_replace(['/^(\s*SetEnv\s+\S+)\s+.*$/i', '/^(\s*RequestHeader\s+\w+\s+\S+)\s+.*$/i'], '$1 [hidden]', rtrim($line, "\r\n")), 0, 160, '…')];
                // A line that ends with a backslash goes on in the next line.
                $more = preg_match('/\\\\\r?\n?$/D', $line) === 1;
                $line = self::MARK . $line;
            }
            $after .= $line;
        }

        return $lines ? ['after' => $after, 'hash' => hash('sha256', $file['bytes']), 'lines' => $lines] : 'No line in that .htaccess uses "' . $command . '" now.';
    }

    /** A PHP size such as 128M or 1G in megabytes; 0 when it has no limit or cannot be read. */
    private static function megabytes(string $value): int
    {
        if (!preg_match('/^(\d+)([KMG]?)$/i', trim($value), $m)) {
            return 0;
        }
        $unit = strtoupper($m[2]);

        return (int) ceil((int) $m[1] * ($unit === 'G' ? 1024 : ($unit === 'M' ? 1 : ($unit === 'K' ? 1 / 1024 : 1 / 1048576))));
    }
}
