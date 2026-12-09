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
 *   node_app     switch the site's Node.js app on (or off) in cPanel's Application Manager
 *   wp_db        point wp-config.php's DB_NAME and DB_USER to the account's copy after a move (cPanel's name prefix)
 *   index        add the missing start page of a site that answers 403/404: a copy of the one renamed copy
 *                (index.php.bak), or WordPress's own index.php; its undo deletes the added file (6.9.56)
 *
 * And actions that cannot be undone (AccountTransaction::act), offered only from what the server shows:
 *
 *   node_restart restart the site's app when the site answers with an error while the app is on
 *   node_deps    install the app's packages when its error output says one is missing
 *   autossl      run cPanel's free certificate check when the site has no valid certificate
 *   db_repair    repair a database whose table the error lines call crashed
 *   db_password  set the database user's password to the one wp-config.php holds, when the site cannot connect, the
 *                names are right, and the user has rights on that one database only (the old password cannot be read)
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
    public static function survey(string $domain, string $path = '/', int $clientId = 0): array
    {
        $facts = self::facts($domain, $path, '', $clientId);

        return isset($facts['error']) ? $facts : $facts[1];
    }

    /**
     * Applies one fix as a transaction. $input names it: value (php_version, php_ini, https), directive (php_ini),
     * dir and command (htaccess), and expect, the fingerprint of the state survey() showed.
     *
     * @param array $opts client_id (the change is for this client: refused when the site is on another client's
     *                    service), source and source_id (who asked: "staff", or "customer" with the proposal id)
     * @return array{ok:bool,status:string,id:int,message:string,steps:array} as AccountTransaction::run()
     */
    public static function apply(string $domain, string $fix, array $input, string $by, string $path = '/', array $opts = []): array
    {
        $plan = self::plan($domain, $fix, $input, $path, (int) ($opts['client_id'] ?? 0));
        if (!$plan['ok']) {
            return $plan;
        }
        $who = ['url' => $plan['s']['url'], 'source' => (string) ($opts['source'] ?? 'staff'), 'source_id' => (int) ($opts['source_id'] ?? 0), 'by' => $by,
            'via' => (string) ($opts['via'] ?? 'site_fixes')];
        if (isset($plan['action'])) {
            return AccountTransaction::act($plan['acct'], $plan['action'] + $who);
        }

        return AccountTransaction::run($plan['acct'], $plan['change'] + ['expect' => $plan['expect']] + $who);
    }

    /**
     * The change apply() would make now, read from the server, without making it: how a change is offered to the
     * customer (AccountProposals::offer) with the same checks as a staff click.
     *
     * @return array refused (ok false, status, id, message, steps), or ok true, acct, s (the survey facts), change or
     *               action, label, one_way, expect
     */
    public static function plan(string $domain, string $fix, array $input, string $path = '/', int $clientId = 0): array
    {
        $refuse = static function (string $message) {
            return ['ok' => false, 'status' => 'refused', 'id' => 0, 'message' => $message, 'steps' => []];
        };
        $expect = (string) ($input['expect'] ?? '');
        if (!preg_match('/^[a-f0-9]{64}$/D', $expect)) {
            return $refuse('Look for fixes again first: this form does not say which state it was made for.');
        }
        $facts = self::facts($domain, $path, $fix !== '' ? $fix : 'none', $clientId);
        if (isset($facts['error'])) {
            return $refuse($facts['error']);
        }
        list($acct, $s) = $facts;
        if ($clientId > 0 && (int) ($acct['client_id'] ?? 0) !== $clientId) {
            return $refuse('This site is not on a hosting service of this client.');
        }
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
        } elseif (in_array($fix, ['node_app', 'node_restart', 'node_deps'], true)) {
            $app = $s['apps'][(string) ($input['target'] ?? '')] ?? null;
            if (!$app) {
                return $refuse('cPanel does not list this app for the site.');
            }
            if ($fix === 'node_app') {
                $value = $value === '0' ? '0' : '1';
                $change = ['kind' => 'node_app', 'app' => $app['name'], 'after' => $value, 'label' => 'App "' . $app['name'] . '" of ' . $host . ': switched ' . ($value === '1' ? 'on' : 'off')];
            } elseif (!$app['on']) {
                return $refuse('The app is switched off: switch it on first.');
            } else {
                $action = $fix === 'node_restart' ? ['kind' => 'node_restart', 'app' => $app['name'], 'label' => 'Restarted the app "' . $app['name'] . '" of ' . $host]
                    : ['kind' => 'node_deps', 'app_path' => $app['path'], 'label' => 'Installed the packages of the app "' . $app['name'] . '" of ' . $host];
            }
        } elseif ($fix === 'wp_db') {
            // Worked out again from the server: only the copy Sahdev itself found, only the two names change.
            $c = $s['wp']['candidate'] ?? null;
            if (!$c || $c['db'] !== (string) ($input['db'] ?? '') || $c['user'] !== (string) ($input['user'] ?? '')) {
                return $refuse('wp-config.php or the account\'s databases changed. Look again first.');
            }
            $cfg = AccountGateway::fileGet($acct, $s['wp']['dir'], 'wp-config.php', microtime(true) + 10);
            $after = $cfg['ok'] ? self::wpDbAfter((string) $cfg['bytes'], $c['db'], $c['user']) : null;
            if ($after === null) {
                return $refuse('wp-config.php could not be changed safely: it does not name the database in the usual way.');
            }
            $change = ['dir' => $s['wp']['dir'], 'file' => 'wp-config.php', 'after' => $after,
                'label' => 'WordPress database of ' . $host . ': ' . $s['wp']['name'] . ' to ' . $c['db'] . ' (user ' . $s['wp']['user'] . ' to ' . $c['user'] . ')'];
        } elseif ($fix === 'index') {
            // Worked out again from the server: still no start page, the same copy (or WordPress), nothing else.
            $ix = $s['index'];
            if (!$ix || $ix['file'] === '' || $ix['file'] !== (string) ($input['file'] ?? '') || $ix['from'] !== (string) ($input['from'] ?? '')) {
                return $refuse('The site\'s folder changed since Sahdev looked. Look again first.');
            }
            $after = self::WP_INDEX;
            if ($ix['from'] !== '') {
                $src = AccountGateway::fileGet($acct, $ix['dir'], $ix['from'], microtime(true) + 10);
                if (!$src['ok'] || (string) $src['bytes'] === '') {
                    return $refuse($ix['from'] . ' could not be read, so nothing was changed. ' . (string) ($src['error'] ?? ''));
                }
                $after = (string) $src['bytes'];
            }
            $change = ['dir' => $ix['dir'], 'file' => $ix['file'], 'after' => $after, 'create' => 1,
                'label' => 'Start page of ' . $host . ': added ' . $ix['file'] . ($ix['from'] !== '' ? ' (a copy of ' . $ix['from'] . ')' : ' (WordPress\'s own)')];
        } elseif ($fix === 'db_password') {
            $wp = $s['wp'];
            if (!$wp || !$wp['user_ok'] || !$wp['own_user'] || !$wp['has_pw'] || $wp['user'] !== (string) ($input['target'] ?? '')) {
                return $refuse('wp-config.php or the account\'s databases changed. Look again first.');
            }
            $action = ['kind' => 'db_password', 'user' => $wp['user'], 'dir' => $wp['dir'], 'label' => 'Set the password of database user ' . $wp['user'] . ' to the one WordPress uses for ' . $host];
        } elseif ($fix === 'autossl') {
            $action = ['kind' => 'autossl', 'label' => 'Ran the free certificate check for ' . $host];
        } elseif ($fix === 'db_repair') {
            $name = (string) ($input['target'] ?? '');
            if (!in_array($name, $s['dbs'], true)) {
                return $refuse('cPanel does not list this database for the account.');
            }
            $action = ['kind' => 'db_repair', 'name' => $name, 'label' => 'Repaired the database ' . $name];
        } elseif ($fix === 'mode') {
            // 6.9.38, lane B: a file or folder others may write to, which cPanel's PHP refuses to run.
            $rel = trim((string) ($input['target'] ?? ''), '/');
            if ($rel === '' || preg_match('~(^|/)\.\.?(/|$)|[\0\r\n]~', $rel) || strlen($rel) > 1024) {
                return $refuse('This path is not inside the account\'s home folder.');
            }
            if (!AccountShell::ready((int) $acct['server_id'])) {
                return $refuse('This server has not passed "Test the customer\'s shell" on Diagnostic Tools yet.');
            }
            $full = rtrim((string) $acct['homedir'], '/') . '/' . $rel;
            $now = AccountShell::modeGet($acct, dirname($full), basename($full), microtime(true) + 30);
            if (!$now['ok']) {
                return $refuse($now['error']);
            }
            $to = AccountShell::proposed((string) $now['bytes'], $now['type']);
            if ($to === '' || $value !== $to) {
                return $refuse('Sahdev only takes write access away from others: folders become 755, files 644 (755 when the owner may run the file).');
            }
            $change = ['kind' => 'mode', 'dir' => dirname($full), 'file' => basename($full), 'after' => $to,
                'label' => 'Permissions of ' . $rel . ' (' . ($now['type'] === 'dir' ? 'folder' : 'file') . '): ' . $now['bytes'] . ' to ' . $to];
        } elseif ($fix === 'owner') {
            // 6.9.39, lane C: a file or folder of the web folders that root or nobody owns, given back to the account.
            $rel = trim((string) ($input['target'] ?? ''), '/');
            if ($rel === '' || preg_match('~(^|/)\.\.?(/|$)|[\0\r\n]~', $rel) || strlen($rel) > 1024) {
                return $refuse('This path is not inside the account\'s home folder.');
            }
            if (!AccountHelper::ready((int) $acct['server_id'])) {
                return $refuse(AccountHelper::disabled());
            }
            $full = rtrim((string) $acct['homedir'], '/') . '/' . $rel;
            $now = AccountHelper::ownerGet($acct, dirname($full), basename($full), microtime(true) + 30);
            if (!$now['ok']) {
                return $refuse($now['error']);
            }
            if ($now['to'] === '' || $value !== $now['to']) {
                return $refuse('Sahdev only gives files and folders of root or nobody back to the account, without setuid or setgid.');
            }
            $change = ['kind' => 'owner', 'dir' => dirname($full), 'file' => basename($full), 'after' => $now['to'],
                'label' => 'Owner of ' . $rel . ' (' . ($now['type'] === 'dir' ? 'folder' : 'file') . '): ' . $now['bytes'] . ' to ' . $now['to']];
        } elseif ($fix === 'proc_stop') {
            // 6.9.39, lane C: one process of the account, named by the number and start time the root helper listed.
            if (!preg_match('/^[1-9]\d{0,9}$/D', (string) ($input['target'] ?? '')) || !preg_match('/^\d{1,20}$/D', $value)) {
                return $refuse('This is not a process Sahdev stops.');
            }
            if (!AccountHelper::ready((int) $acct['server_id'])) {
                return $refuse(AccountHelper::disabled());
            }
            $procs = AccountGateway::helper($acct, 'procs', [], microtime(true) + 30);
            $p = null;
            foreach ($procs['ok'] ? (array) ($procs['data']['procs'] ?? []) : [] as $row) {
                if (is_array($row) && (string) ($row['pid'] ?? '') === (string) $input['target'] && (string) ($row['start'] ?? '') === $value) {
                    $p = $row;
                }
            }
            if (!$p) {
                return $refuse($procs['ok'] ? 'This process is no longer running, or its number belongs to another process now. Look again first.' : $procs['error']);
            }
            $what = mb_strimwidth(CaseTimeline::redact((string) ($p['command'] ?? '')), 0, 80, '…');
            $action = ['kind' => 'proc_stop', 'pid' => (string) $input['target'], 'start' => $value, 'label' => 'Stopped process ' . (int) $input['target'] . ($what !== '' ? ' (' . $what . ')' : '')];
        } else {
            return $refuse('Sahdev does not know this fix.');
        }
        $out = ['ok' => true, 'acct' => $acct, 's' => $s, 'expect' => $expect];

        return isset($action) ? $out + ['action' => $action, 'label' => $action['label'], 'one_way' => true]
            : $out + ['change' => $change, 'label' => $change['label'], 'one_way' => false];
    }

    /**
     * The account (with its server key, never shown) and the facts of the site, read from the server now.
     *
     * @param string $for the one fix that is about to be applied, which needs fewer reads; empty: everything
     * @return array [account, facts], or ['error' => why]
     */
    private static function facts(string $domain, string $path, string $for = '', int $clientId = 0): array
    {
        $host = AccountGateway::hostOf($domain);
        // 6.9.44: the account that holds the site now (addon domains, old copies after a move), not the first service row.
        $found = AccountGateway::resolve($host, $clientId, microtime(true) + AccountGateway::RESOLVE_SECONDS);
        $acct = $found['acct'];
        if (!$acct) {
            return ['error' => $clientId > 0 && $found['error'] !== 'Enter a site name such as example.com.'
                ? 'This site is not on a hosting service of this client. ' . $found['error'] : $found['error']];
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
        $d = $found['domain'];
        $home = (string) $acct['homedir'];
        $docroot = rtrim((string) ($d['documentroot'] ?? ''), '/');
        $path = preg_match('~^/[^\s#]{0,200}$~D', $path) ? $path : '/';
        $s = ['host' => $host, 'account' => (string) $acct['cp_user'], 'server' => trim((string) (($acct['hostname'] ?? '') ?: ($acct['ipaddress'] ?? ''))),
            'ready' => AccountTransaction::serverReady((int) $acct['server_id']), 'url' => 'http://' . $host . $path, 'path' => $path,
            'php' => null, 'directives' => [], 'https' => null, 'apps' => [], 'cert' => '', 'dbs' => [], 'wp' => null, 'index' => null, 'offers' => [], 'failed' => [],
            'others' => AccountGateway::othersText($acct), 'dns' => (string) ($acct['dns'] ?? '')];
        if (in_array($for, ['', 'node_app', 'node_restart', 'node_deps'], true)) {
            foreach ((array) $read('PassengerApps', 'list_applications') as $app) {
                $appHost = is_array($app) ? preg_replace('/^www\./', '', strtolower((string) ($app['domain'] ?? ''))) : '';
                $path = is_array($app) ? rtrim((string) ($app['path'] ?? ''), '/') : '';
                // Only the apps of this site, and only their named fields: environment variables can hold keys.
                if ($appHost === $host && strpos($path . '/', $home . '/') === 0 && preg_match('/^[A-Za-z0-9][A-Za-z0-9 ._-]{0,63}$/D', (string) ($app['name'] ?? ''))) {
                    $s['apps'][(string) $app['name']] = ['name' => (string) $app['name'], 'path' => $path, 'on' => !empty($app['enabled']) && $app['enabled'] !== 'false'];
                }
            }
        }
        if (in_array($for, ['', 'autossl'], true)) {
            $s['cert'] = self::certificate($read('SSL', 'installed_hosts'), $host);
        }
        if (in_array($for, ['', 'db_repair', 'wp_db', 'db_password'], true)) {
            $dbRows = (array) $read('Mysql', 'list_databases');
            foreach ($dbRows as $db) {
                if (is_array($db) && preg_match('/^[A-Za-z0-9_]{1,64}$/D', (string) ($db['database'] ?? ''))) {
                    $s['dbs'][] = (string) $db['database'];
                }
            }
            // 6.9.48: WordPress names a database this account does not have (cPanel's prefix after a move).
            if (in_array($for, ['', 'wp_db', 'db_password'], true) && $docroot !== '' && strpos($docroot . '/', $home . '/') === 0) {
                $cfg = AccountGateway::fileGet($acct, $docroot, 'wp-config.php', $stop);
                $w = $cfg['ok'] ? AccountOps::wpDb((string) $cfg['bytes'], $dbRows, (string) $acct['cp_user']) : null;
                if ($w) {
                    $s['wp'] = ['dir' => $docroot, 'hash' => hash('sha256', (string) $cfg['bytes'])] + array_intersect_key($w, array_flip(['name', 'user', 'has_db', 'user_ok', 'own_user', 'has_pw', 'candidate']));
                }
            }
        }
        // 6.9.56: a site folder without a start page answers 403; a renamed copy or WordPress's own page puts it back.
        if (in_array($for, ['', 'index'], true) && $docroot !== '' && strpos($docroot . '/', $home . '/') === 0) {
            $s['index'] = self::missingIndex($acct, $docroot, $stop, $failed);
        }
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
            $s['offers'] = array_merge($s['offers'], self::actionOffers($acct, $s, $docroot, $lines[0], $stop, $failed));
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
     * The offers for the site's app, certificate and databases. Actions that cannot be undone are offered only when
     * the server shows the problem now: the app's own error output, the site's answer, the certificate, a crashed table.
     */
    private static function actionOffers(array $acct, array $s, string $docroot, $entries, float $stop, array &$failed): array
    {
        $offers = [];
        $mark = static function (string $what) { return hash('sha256', $what); };
        $answer = null;
        foreach ($s['apps'] as $app) {
            if (!$app['on']) {
                $offers[] = ['fix' => 'node_app', 'title' => 'Switch the app "' . $app['name'] . '" on', 'one_way' => false,
                    'why' => 'The app for this address is switched off in cPanel\'s Application Manager, so visitors get an error instead of the site.',
                    'input' => ['target' => $app['name'], 'value' => '1'], 'expect' => $mark('0'), 'lines' => []];
                continue;
            }
            $err = self::tail($acct, $app['path'], 'stderr.log', $stop, $failed);
            if (preg_match('/Cannot find module \'([^\']{1,80})\'|MODULE_NOT_FOUND/', $err, $m)) {
                $offers[] = ['fix' => 'node_deps', 'title' => 'Install the packages of the app "' . $app['name'] . '"', 'one_way' => true,
                    'why' => 'The app\'s error output says a package is missing' . (!empty($m[1]) ? ' ("' . $m[1] . '")' : '') . '. cPanel installs what the app\'s package.json lists.',
                    'input' => ['target' => $app['name']], 'expect' => $mark('node_deps|' . $app['name']), 'lines' => []];
            }
            $answer = $answer ?: AccountTransaction::probe($s['url'], 6);
            if ($answer['score'] <= 1) {
                $offers[] = ['fix' => 'node_restart', 'title' => 'Restart the app "' . $app['name'] . '"', 'one_way' => true,
                    'why' => 'The site answers with ' . $answer['note'] . ' while its app is switched on. A restart starts the app fresh.',
                    'input' => ['target' => $app['name']], 'expect' => $mark('node_restart|' . $app['name']), 'lines' => []];
            }
        }
        if ($s['cert'] !== '' && $s['cert'] !== 'valid') {
            $offers[] = ['fix' => 'autossl', 'title' => 'Run the free certificate check (AutoSSL)', 'one_way' => true,
                'why' => ['none' => 'No SSL certificate on this account covers the site.', 'expired' => 'The site\'s SSL certificate has expired.',
                    'self' => 'The site\'s SSL certificate is self-signed, so browsers do not trust it.'][$s['cert']] . ' cPanel\'s check gets a free certificate when the site\'s name points to this server.',
                'input' => [], 'expect' => $mark('autossl|' . $s['host']), 'lines' => []];
        }
        $c = $s['wp']['candidate'] ?? null;
        if ($c) {
            $offers[] = ['fix' => 'wp_db', 'title' => 'Point WordPress to database ' . $c['db'] . ' (user ' . $c['user'] . ')', 'one_way' => false,
                'why' => 'wp-config.php names database ' . $s['wp']['name'] . ' and user ' . $s['wp']['user'] . ($s['wp']['has_db'] ? ', but that user has no rights on it' : ', which this account does not have')
                    . '. cPanel puts the account name in front of database names, so the copy here is ' . $c['db'] . '. Only the two names in wp-config.php change; the password stays. If the site still cannot connect afterwards, Sahdev looks again and offers to set the user\'s password.',
                'input' => ['db' => $c['db'], 'user' => $c['user']], 'expect' => $s['wp']['hash'], 'lines' => []];
        }
        $wp = $s['wp'];
        if ($wp && !$c && $wp['user_ok'] && $wp['own_user'] && $wp['has_pw']) {
            $answer = $answer ?: AccountTransaction::probe($s['url'], 6);
            if (!empty($answer['db_error'])) {
                $offers[] = ['fix' => 'db_password', 'title' => 'Set the password of database user ' . $wp['user'] . ' to the one WordPress uses', 'one_way' => true,
                    'why' => 'The site says it cannot connect to its database. Database ' . $wp['name'] . ' is here and user ' . $wp['user'] . ' has rights on it, so the password in wp-config.php differs from the user\'s password in cPanel (common after a move). '
                        . 'This sets the user\'s password to the one WordPress already uses. The user has rights on this database only, so nothing else logs in with it. cPanel cannot read the old password back.',
                    'input' => ['target' => $wp['user']], 'expect' => $mark('db_password|' . $wp['user']), 'lines' => []];
            }
        }
        $ix = $s['index'];
        if ($ix && $ix['file'] !== '' && $s['path'] === '/') {
            $answer = $answer ?: AccountTransaction::probe($s['url'], 6);
            if (preg_match('/^answer (403|404)$/D', (string) $answer['note'], $code)) {
                $offers[] = ['fix' => 'index', 'one_way' => false,
                    'title' => $ix['from'] !== '' ? 'Put the start page back: copy ' . $ix['from'] . ' to ' . $ix['file'] : 'Add WordPress\'s start page (index.php)',
                    'why' => 'The site answers ' . $code[1] . ' because its folder has no start page (index.php or index.html). '
                        . ($ix['from'] !== '' ? 'The folder has ' . $ix['from'] . ', which is the start page under another name. Sahdev copies it to ' . $ix['file'] . ' and leaves ' . $ix['from'] . ' as it is.'
                            : 'This is a WordPress site. WordPress\'s own index.php only loads WordPress, so Sahdev adds that small file.')
                        . ' Undo deletes the added file again.'
                        . (array_intersect(['wp_db', 'db_password'], array_column($offers, 'fix')) ? ' Apply the database fix above first: with the start page back the site would show that error, and Sahdev undoes a change after which the site answers worse.' : ''),
                    'input' => ['file' => $ix['file'], 'from' => $ix['from']], 'expect' => hash('sha256', AccountTransaction::ABSENT),
                    'lines' => $ix['from'] !== '' ? [] : explode("\n", rtrim(self::WP_INDEX))];
            }
        }
        if ($s['dbs']) {
            $text = $docroot !== '' ? self::tail($acct, $docroot, 'error_log', $stop, $failed) : '';
            foreach (is_array($entries) ? $entries : [] as $entry) {
                $text .= "\n" . (is_array($entry) ? (string) ($entry['entry'] ?? '') : '');
            }
            preg_match_all('~\'\./([A-Za-z0-9_]{1,64})/[^\'\s]{1,80}\'[^\n]{0,20}(?:is marked as crashed|try to repair)~i', $text, $m);
            foreach (array_slice(array_values(array_intersect(array_unique($m[1]), $s['dbs'])), 0, 2) as $db) {
                $offers[] = ['fix' => 'db_repair', 'title' => 'Repair the database ' . $db, 'one_way' => true,
                    'why' => 'The error lines say a table of this database is crashed and should be repaired. A repair can lose rows that were damaged; take a backup first if the data matters.',
                    'input' => ['target' => $db], 'expect' => $mark('db_repair|' . $db), 'lines' => []];
            }
        }

        return $offers;
    }

    /** "valid", "none" (no certificate covers the host), "expired" or "self" (self-signed); "" when not read. */
    private static function certificate($data, string $host): string
    {
        if (!is_array($data)) {
            return '';
        }
        foreach ($data as $site) {
            $cert = is_array($site) ? (array) ($site['certificate'] ?? []) : [];
            foreach ((array) ($cert['domains'] ?? []) as $name) {
                $name = strtolower((string) $name);
                if ($name === $host || (strpos($name, '*.') === 0 && substr($host, (int) strpos($host, '.')) === substr($name, 1))) {
                    return (int) ($cert['not_after'] ?? 0) < time() ? 'expired' : (!empty($cert['is_self_signed']) ? 'self' : 'valid');
                }
            }
        }

        return 'none';
    }

    /** The last lines of a small log written in the last day; "" when there is none. */
    public static function tail(array $acct, string $dir, string $name, float $stop, array &$failed): string
    {
        $info = AccountGateway::uapi($acct, 'Fileman', 'get_file_information', ['path' => $dir . '/' . $name, 'show_hidden' => 1], $stop);
        $f = $info['ok'] && is_array($info['data']) ? $info['data'] : [];
        if (!isset($f['size']) || (int) $f['size'] === 0 || (int) $f['size'] > AccountOps::MAX_FILE_BYTES || (int) ($f['mtime'] ?? 0) < time() - AccountOps::RECENT_SECONDS) {
            return '';
        }
        $r = AccountGateway::uapi($acct, 'Fileman', 'get_file_content', ['dir' => $dir, 'file' => $name], $stop);
        if (!$r['ok'] || !is_array($r['data']) || !isset($r['data']['content'])) {
            $failed[] = 'Fileman::get_file_content (' . $name . '): ' . ($r['ok'] ? 'no content' : $r['error']);

            return '';
        }

        return implode("\n", array_slice(preg_split('/\r?\n/', (string) $r['data']['content']), -300));
    }

    /** WordPress's start page: it only loads WordPress and its theme. */
    const WP_INDEX = "<?php\n/** WordPress start page, put back by Sahdev: it loads WordPress and its theme. */\ndefine('WP_USE_THEMES', true);\nrequire __DIR__ . '/wp-blog-header.php';\n";

    /**
     * A start page under another name: index.php.bak, index_old.php, index.php~, old-index.html, index.php-disabled,
     * and (6.9.58) names without .php or .html, such as "index" or "index.bak": their content says which it is.
     */
    const RENAMED_INDEX = '/^([a-z0-9]{1,12}[._-])?index([._ ~-][^\/]{0,40})?$/Di';

    /**
     * The start page facts of a site folder: null when it has one (or the folder cannot be listed); otherwise the
     * file to add (index.php or index.html), the renamed copy to take it from ('' for WordPress's own), or file ''
     * when Sahdev has no safe choice (several copies, or no copy and no WordPress).
     */
    public static function missingIndex(array $acct, string $dir, float $stop, array &$failed): ?array
    {
        $list = AccountGateway::uapi($acct, 'Fileman', 'list_files', ['dir' => $dir, 'show_hidden' => 1], $stop);
        $names = $list['ok'] ? AccountGateway::listNames($list['data']) : null;
        $files = $list['ok'] ? AccountGateway::listNames($list['data'], true) : null;
        if ($names === null || $files === null) {
            $failed[] = 'Fileman::list_files: ' . ($list['ok'] ? 'the answer was not understood' : $list['error']);

            return null;
        }
        if (array_intersect($names, AccountOps::START_PAGES)) {
            return null;
        }
        // Files only: a folder named "index" is not a start page.
        $copies = array_values(array_filter($files, static function ($n) {
            return !in_array($n, AccountOps::START_PAGES, true) && preg_match(self::RENAMED_INDEX, $n) === 1;
        }));
        $wp = in_array('wp-blog-header.php', $names, true);
        if (count($copies) === 1) {
            $ext = preg_match('/\.(php|html?)(?=$|[._~ -])/i', $copies[0], $m) ? strtolower($m[1]) : '';
            if ($ext === '') {
                // 6.9.58: no .php or .html in the name ("index"): the first bytes say whether it is PHP or HTML.
                $head = AccountGateway::fileGet($acct, $dir, $copies[0], min($stop, microtime(true) + 5));
                $start = $head['ok'] ? ltrim(substr((string) $head['bytes'], 0, 512)) : '';
                $ext = preg_match('/^(<\?php|<\?=)/i', $start) ? 'php' : (preg_match('/^(<!doctype html|<html)/i', $start) ? 'html' : '');
                if ($ext === '') {
                    $failed[] = $copies[0] . ': ' . ($head['ok'] ? 'not a PHP or HTML page' : (string) $head['error']);

                    return ['dir' => $dir, 'file' => '', 'from' => '', 'wp' => $wp, 'copies' => $copies];
                }
            }

            return ['dir' => $dir, 'file' => 'index.' . $ext, 'from' => $copies[0], 'wp' => $wp, 'copies' => $copies];
        }

        return ['dir' => $dir, 'file' => !$copies && $wp ? 'index.php' : '', 'from' => '', 'wp' => $wp, 'copies' => $copies];
    }

    /** wp-config.php with DB_NAME and DB_USER set to $db and $user, each changed exactly once; null otherwise. */
    public static function wpDbAfter(string $bytes, string $db, string $user): ?string
    {
        if (!preg_match('/^[A-Za-z0-9_]{1,64}$/D', $db) || !preg_match('/^[A-Za-z0-9_]{1,64}$/D', $user)) {
            return null;
        }
        foreach (['DB_NAME' => $db, 'DB_USER' => $user] as $k => $v) {
            $bytes = preg_replace_callback('/(define\(\s*[\'"]' . $k . '[\'"]\s*,\s*[\'"])[^\'"]{0,128}([\'"]\s*\))/', static function ($m) use ($v) { return $m[1] . $v . $m[2]; }, $bytes, -1, $n);
            if ($n !== 1) {
                return null;
            }
        }

        return $bytes;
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
