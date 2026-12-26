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
 *   plugin_off   (6.9.60) a WordPress plugin whose PHP error stops the site: its main file becomes a short note
 *   dropin_off   (6.9.60) the same for a must-use plugin or drop-in (object-cache.php, advanced-cache.php, db.php)
 *   wp_memory    (6.9.60) WP_MEMORY_LIMIT in wp-config.php, when the site ran out of memory below PHP's limit
 *   wp_url       (6.9.60) WP_HOME and WP_SITEURL, when WordPress sends visitors to another address
 *   dir_index    (6.9.60) "DirectoryIndex index.php …" first in .htaccess, over a hosting placeholder index.html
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
    /** The largest WP_MEMORY_LIMIT Sahdev writes, in MB: PHP's own limit when it is above the steps. */
    const WP_MEMORY_MAX = 4096;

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
        } elseif ($fix === 'plugin_off' || $fix === 'dropin_off') {
            // 6.9.60: worked out again from the server: inside this site's folder, the same file, unchanged since the look.
            $content = rtrim((string) ($input['dir'] ?? ''), '/');
            if ($s['docroot'] === '' || strpos($content . '/', $s['docroot'] . '/') !== 0) {
                return $refuse('This is not a WordPress file of this site.');
            }
            $off = self::switchOff($acct, $content, (string) ($input['target'] ?? ''), microtime(true) + 10);
            if (is_string($off) || $off['fix'] !== $fix || $off['hash'] !== $expect) {
                return $refuse(is_string($off) ? $off : 'The file changed since Sahdev looked. Look again first.');
            }
            $change = ['dir' => $off['dir'], 'file' => $off['file'], 'after' => $off['after'], 'label' => 'Switched off ' . $off['what'] . ' of ' . $host . ' (' . $off['file'] . ')'];
        } elseif ($fix === 'wp_memory') {
            $cfg = $s['docroot'] !== '' ? self::wpConfig($acct, $s['docroot'], microtime(true) + 10) : null;
            $after = $cfg !== null && preg_match('/^\d{2,4}M$/D', $value) && self::megabytes($value) <= self::WP_MEMORY_MAX ? self::wpConfigDefine($cfg, 'WP_MEMORY_LIMIT', $value) : null;
            if ($after === null) {
                return $refuse('wp-config.php could not be changed safely, or this is not a memory size Sahdev sets.');
            }
            $change = ['dir' => $s['docroot'], 'file' => 'wp-config.php', 'after' => $after, 'label' => 'WordPress memory limit of ' . $host . ': ' . $value];
        } elseif ($fix === 'wp_url') {
            $plan = $s['docroot'] !== '' ? self::wpUrlPlan($acct, $s, $s['docroot'], microtime(true) + 10) : 'The site has no folder.';
            if (is_string($plan) || $plan['url'] !== $value) {
                return $refuse(is_string($plan) ? $plan : 'The site\'s certificate changed since Sahdev looked. Look again first.');
            }
            $change = ['dir' => $s['docroot'], 'file' => 'wp-config.php', 'after' => $plan['after'], 'label' => 'WordPress address of ' . $host . ': ' . $value];
        } elseif ($fix === 'dir_index') {
            $plan = $s['docroot'] !== '' ? self::dirIndexPlan($acct, $s['docroot'], microtime(true) + 10) : 'The site has no folder.';
            if (is_string($plan)) {
                return $refuse($plan);
            }
            $change = ['dir' => $s['docroot'], 'file' => '.htaccess', 'after' => $plan['after'], 'create' => 1, 'label' => 'Start page of ' . $host . ': index.php before ' . $plan['over'] . ' (.htaccess)'];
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
        $read = static function (string $module, string $func, array $params = [], int $seconds = 0) use ($acct, $stop, &$failed) {
            $r = AccountGateway::uapi($acct, $module, $func, $params, $stop, $seconds);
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
            'others' => AccountGateway::othersText($acct), 'dns' => (string) ($acct['dns'] ?? ''), 'docroot' => $docroot];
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
        if (in_array($for, ['', 'autossl', 'wp_url'], true)) {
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
        $vhosts = $php ? (array) $read('LangPHP', 'php_get_vhost_versions') : [];
        // The row named like the site first; a row sharing its folder only when none is.
        foreach ([true, false] as $byName) {
            foreach ($vhosts as $v) {
                if (is_array($v) && isset($v['vhost'], $v['version']) && ($byName ? strtolower((string) $v['vhost']) === $host : $docroot !== '' && rtrim((string) ($v['documentroot'] ?? ''), '/') === $docroot)) {
                    $s['php'] = ['vhost' => strtolower((string) $v['vhost']), 'version' => (string) $v['version'], 'versions' => [], 'expect' => hash('sha256', (string) $v['version'])];
                    break 2;
                }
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
            $lines = AccountOps::ofSite($read('Stats', 'get_site_errors', ['domain' => $host, 'log' => 'error', 'maxlines' => AccountOps::ERROR_LINES], AccountGateway::logSeconds($stop)), [$host, (string) ($d['servername'] ?? '')]);
            // 6.9.60: the site's own error_log too (PHP writes there on many servers), newest first like the web server's lines.
            $log = $docroot !== '' && strpos($docroot . '/', $home . '/') === 0 ? self::tail($acct, $docroot, 'error_log', $stop, $failed) : '';
            $recent = array_reverse(array_values(array_filter(preg_split('/\r?\n/', $log), 'strlen')));
            foreach (is_array($lines[0]) ? $lines[0] : [] as $entry) {
                // A line without a time counts as recent: the server keeps only its newest lines.
                if (is_array($entry) && isset($entry['entry']) && ((int) ($entry['date'] ?? 0) === 0 || (int) $entry['date'] >= time() - AccountOps::RECENT_SECONDS)) {
                    $recent[] = (string) $entry['entry'];
                }
            }
            // 6.9.60: how the site answers, read once for every offer and finding.
            $s['probe'] = AccountTransaction::probe($s['url'], 6);
            $s['suspended'] = (string) ($acct['suspended'] ?? '');
            $s['reseller'] = (string) ($acct['reseller'] ?? '');
            $s['offers'] = self::offers($acct, $s, $docroot, implode("\n", $recent), $stop);
            $s['offers'] = array_merge($s['offers'], self::actionOffers($acct, $s, $docroot, implode("\n", $recent), $stop, $failed));
            $s['findings'] = FixRules::findings($s, $recent, $s['probe']);
        }
        $s['failed'] = $failed;

        return [$acct, $s];
    }

    /** What the web server's error lines of the last day suggest, as fixes apply() can make. */
    private static function offers(array $acct, array $s, string $docroot, string $text, float $stop): array
    {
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
            $hit = (int) ceil(max(array_map('intval', $m[1])) / 1048576);
            $to = $has > 0 ? $step(self::MEMORY_STEPS, max($has, $hit)) : 0;
            // 6.9.60: the site stopped below PHP's own limit: WordPress (or a setting of its folder) holds it lower.
            $wp = $has > 0 && $hit < $has && $docroot !== '' ? self::wpConfig($acct, $docroot, $stop) : null;
            if ($wp !== null && $has <= self::WP_MEMORY_MAX && self::wpConfigDefine($wp, 'WP_MEMORY_LIMIT', $has . 'M') !== null) {
                $offers[] = ['fix' => 'wp_memory', 'title' => 'Let WordPress use PHP\'s ' . $has . 'M of memory (WP_MEMORY_LIMIT)',
                    'why' => 'The site ran out of memory at ' . $hit . ' MB, below PHP\'s limit of ' . $now['value'] . ', so WordPress\'s own limit is lower. Sahdev sets WP_MEMORY_LIMIT to ' . $has . 'M in wp-config.php.',
                    'input' => ['value' => $has . 'M'], 'expect' => hash('sha256', $wp), 'lines' => ["define('WP_MEMORY_LIMIT', '" . $has . "M');"]];
                $to = 0;
            }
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
        // 6.9.60: also a command the server allows, but not in .htaccess ("<command> not allowed here").
        if (preg_match_all('~(/[^\s:]+)/\.htaccess: (?|Invalid command \'([^\']{1,60})\'|([A-Za-z][A-Za-z0-9_]{0,59}) not allowed here)~', $text, $m, PREG_SET_ORDER)) {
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
        // 6.9.60: the sizes and form fields PHP refuses, one step up each.
        $sizes = [
            'post_max_size' => ['/POST Content-Length of (\d+) bytes exceeds the limit/i', [64, 128, 256], 'A form or upload of the site was larger than PHP accepts'],
            'upload_max_filesize' => ['/exceeds the upload_max_filesize()/i', [64, 128, 256], 'A file uploaded to the site was larger than PHP accepts'],
        ];
        foreach ($sizes as $name => $how) {
            if (isset($s['directives'][$name]) && preg_match_all($how[0], $text, $m)) {
                $now = $s['directives'][$name];
                $has = self::megabytes($now['value']);
                $to = $has > 0 ? $step($how[1], max($has, (int) ceil(max(array_map('intval', $m[1])) / 1048576))) : 0;
                if ($to > 0) {
                    $offers[] = ['fix' => 'php_ini', 'title' => 'Raise PHP ' . $name . ' from ' . $now['value'] . ' to ' . $to . 'M',
                        'why' => $how[2] . ' (' . $name . ' ' . $now['value'] . ') ' . count($m[0]) . ' time' . (count($m[0]) === 1 ? '' : 's') . ' in its newest error lines.',
                        'input' => ['directive' => $name, 'value' => $to . 'M'], 'expect' => $now['expect'], 'lines' => []];
                }
            }
        }
        if (isset($s['directives']['max_input_vars']) && preg_match('/Input variables exceeded (\d+)/i', $text)) {
            $now = $s['directives']['max_input_vars'];
            $to = (int) $now['value'] > 0 ? $step([3000, 5000, 10000], (int) $now['value']) : 0;
            if ($to > 0) {
                $offers[] = ['fix' => 'php_ini', 'title' => 'Let PHP take ' . $to . ' form fields, not ' . $now['value'], 'why' => 'A form of the site sent more fields than PHP accepts, so part of it was lost (a big menu or settings page, for example).',
                    'input' => ['directive' => 'max_input_vars', 'value' => (string) $to], 'expect' => $now['expect'], 'lines' => []];
            }
        }
        // 6.9.60: code that this PHP cannot read: the next newer PHP installed on the server.
        if ($s['php'] && preg_match('/PHP Parse error:\s+syntax error, unexpected/i', $text)) {
            $up = '';
            foreach ($s['php']['versions'] as $v) {
                if (self::phpNumber($v) > self::phpNumber($s['php']['version']) && ($up === '' || self::phpNumber($v) < self::phpNumber($up))) {
                    $up = $v;
                }
            }
            if ($up !== '' && self::phpNumber($s['php']['version']) > 0) {
                $offers[] = ['fix' => 'php_version', 'title' => 'Move the site from PHP ' . self::phpName($s['php']['version']) . ' to PHP ' . self::phpName($up),
                    'why' => 'PHP ' . self::phpName($s['php']['version']) . ' cannot read code of the site (a syntax error in its newest error lines). Code written for a newer PHP fails like this. Sahdev checks the site after the move and goes back by itself when it answers worse.',
                    'input' => ['value' => $up], 'expect' => $s['php']['expect'], 'lines' => []];
            }
        }
        // 6.9.60: a WordPress plugin, mu-plugin or drop-in whose PHP error stops the site: switched off, its files kept.
        $seen = [];
        preg_match_all('~(Parse|Fatal) error:([^\n]*?) in (/[^\s\n]+?/wp-content)/(plugins/[A-Za-z0-9._-]{1,80}/|mu-plugins/[A-Za-z0-9._-]{1,80}\.php\b|(?:object-cache|advanced-cache|db)\.php\b)~i', $text, $m, PREG_SET_ORDER);
        foreach ($m as $hit) {
            if (preg_match('/Allowed memory size|Maximum execution time/i', $hit[2]) || isset($seen[$hit[3] . $hit[4]]) || count($seen) >= 2 || $docroot === ''
                || strpos($hit[3] . '/', $docroot . '/') !== 0 || preg_match('~(^|/)\.\.?(/|$)~', $hit[3])) {
                continue;
            }
            $seen[$hit[3] . $hit[4]] = true;
            $off = self::switchOff($acct, $hit[3], rtrim($hit[4], '/'), $stop);
            if (is_array($off)) {
                $offers[] = ['fix' => $off['fix'], 'title' => 'Switch off ' . $off['what'], 'why' => ucfirst($off['what']) . ' stops the site with a PHP ' . strtolower($hit[1]) . ' error. '
                    . 'Sahdev replaces ' . $off['file'] . ' with a short note, so WordPress loads nothing of it; the other files stay. Undo puts the file back as it was. Update or replace it before switching it on again.',
                    'input' => ['dir' => $hit[3], 'target' => rtrim($hit[4], '/')], 'expect' => $off['hash'], 'lines' => explode("\n", rtrim($off['after']))];
            }
        }

        return $offers;
    }

    /** 6.9.60: a PHP version name such as ea-php81 as a number (801); 0 when it is not one. */
    private static function phpNumber(string $v): int
    {
        return preg_match('/php(\d)(\d{1,2})$/D', $v, $m) ? (int) $m[1] * 100 + (int) $m[2] : 0;
    }

    /** "ea-php81" as "8.1". */
    private static function phpName(string $v): string
    {
        $n = self::phpNumber($v);

        return $n > 0 ? intdiv($n, 100) . '.' . ($n % 100) : $v;
    }

    /** 6.9.60: wp-config.php of a WordPress folder, or null. */
    private static function wpConfig(array $acct, string $dir, float $stop): ?string
    {
        $cfg = AccountGateway::fileGet($acct, $dir, 'wp-config.php', min($stop, microtime(true) + 5));

        return $cfg['ok'] && strpos((string) $cfg['bytes'], 'wp-settings.php') !== false ? (string) $cfg['bytes'] : null;
    }

    /**
     * 6.9.60: wp-config.php with define('$name', '$value'): the one define of it changed, or a new line put in front of
     * the line that loads wp-settings.php. Null when that is not certain (two defines, or no such line).
     */
    public static function wpConfigDefine(string $bytes, string $name, string $value): ?string
    {
        if (!preg_match('/^[A-Z_]{1,40}$/D', $name) || preg_match('/[\'"\\\\\r\n]/', $value) || strlen($value) > 200) {
            return null;
        }
        $n = preg_match_all('/^(?![ \t]*(?:\/\/|#|\*|\/\*))[^\n]*?define\(\s*[\'"]' . $name . '[\'"]\s*,/m', $bytes);
        if ($n === 1) {
            $after = preg_replace_callback('/^(?![ \t]*(?:\/\/|#|\*|\/\*))([^\n]*?define\(\s*[\'"]' . $name . '[\'"]\s*,\s*)(?:[\'"][^\'"\r\n]{0,200}[\'"]|[0-9A-Za-z_]{1,40})(\s*\))/m', static function ($m) use ($value) { return $m[1] . "'" . $value . "'" . $m[2]; }, $bytes, -1, $done);

            return $done === 1 ? $after : null;
        }
        if ($n !== 0 || preg_match_all('/^[^\n]*(require|include)(_once)?[^\n]*wp-settings\.php[^\n]*$/m', $bytes, $at, PREG_OFFSET_CAPTURE) !== 1) {
            return null;
        }
        $pos = $at[0][0][1];

        return substr($bytes, 0, $pos) . "define('" . $name . "', '" . $value . "'); // set by Sahdev\n" . substr($bytes, $pos);
    }

    /**
     * 6.9.60: how to switch off one plugin ("plugins/<slug>"), mu-plugin ("mu-plugins/<file>.php") or drop-in
     * ("object-cache.php", "advanced-cache.php", "db.php") of the WordPress in $content (its wp-content folder): the
     * file that loads it, its hash, and the short file that takes its place. A plugin's file is the one of at most
     * three root PHP files with a "Plugin Name:" header. Or why there is none.
     *
     * @return array|string fix, what, dir, file, hash, after; or why not
     */
    private static function switchOff(array $acct, string $content, string $target, float $stop)
    {
        $stop = min($stop, microtime(true) + 10);
        $home = rtrim((string) ($acct['homedir'] ?? ''), '/');
        if ($home === '' || strpos($content . '/', $home . '/') !== 0 || preg_match('~(^|/)\.\.?(/|$)|[\0\r\n]~', $content . '/' . $target) || basename($content) !== 'wp-content') {
            return 'This is not a WordPress file inside the account.';
        }
        $note = static function (string $what) {
            return "<?php\n/**\n * Switched off by Sahdev on " . gmdate('Y-m-d H:i', AccountProposals::now()) . " UTC: " . $what . " stopped the site with a PHP error.\n"
                . " * Undo in Sahdev puts this file back as it was. Update or replace it before switching it on again.\n */\n";
        };
        if (preg_match('~^plugins/([A-Za-z0-9._-]{1,80})$~D', $target, $m)) {
            $dir = $content . '/plugins/' . $m[1];
            $list = AccountGateway::uapi($acct, 'Fileman', 'list_files', ['dir' => $dir, 'show_hidden' => 1], $stop);
            $files = $list['ok'] ? AccountGateway::listNames($list['data'], true) : null;
            if ($files === null) {
                return 'The plugin\'s folder could not be listed.';
            }
            // WordPress names a plugin by the PHP file of its folder that starts with its header; that one first.
            $php = array_values(array_filter($files, static function ($n) { return preg_match('/^[A-Za-z0-9._-]{1,80}\.php$/D', $n) === 1; }));
            usort($php, static function ($a, $b) use ($m) { return (int) ($b === $m[1] . '.php') - (int) ($a === $m[1] . '.php'); });
            foreach (array_slice($php, 0, 3) as $file) {
                $f = AccountGateway::fileGet($acct, $dir, $file, $stop);
                if ($f['ok'] && preg_match('/^[ \t\/*#@]*Plugin Name:\s*([^\r\n]{1,100})/mi', substr((string) $f['bytes'], 0, 8192), $h)) {
                    $name = $h[1];
                    do {
                        $before = $name;
                        $name = str_replace(['*/', '?>', '<?'], '', $name);
                    } while ($name !== $before);
                    $name = trim($name);
                    $after = $note('The plugin "' . $name . '"');
                    // The header stays, so WordPress still lists the plugin (and keeps it active) while it does nothing.
                    $after = "<?php\n/*\n * Plugin Name: " . $name . " (switched off by Sahdev)\n */\n" . substr($after, strlen("<?php\n"));

                    return ['fix' => 'plugin_off', 'what' => 'the plugin "' . $name . '"', 'dir' => $dir, 'file' => $file, 'hash' => hash('sha256', (string) $f['bytes']), 'after' => $after];
                }
            }

            return 'No PHP file of the plugin\'s folder has a "Plugin Name:" header.';
        }
        if (!preg_match('~^(mu-plugins/[A-Za-z0-9._-]{1,80}\.php|object-cache\.php|advanced-cache\.php|db\.php)$~D', $target)) {
            return 'Sahdev switches off plugins, must-use plugins and WordPress drop-ins only.';
        }
        $dir = dirname($content . '/' . $target);
        $file = basename($target);
        $f = AccountGateway::fileGet($acct, $dir, $file, $stop);
        if (!$f['ok']) {
            return 'wp-content/' . $target . ' could not be read: ' . $f['error'];
        }
        $what = 'the WordPress file wp-content/' . $target;

        return ['fix' => 'dropin_off', 'what' => $what, 'dir' => $dir, 'file' => $file, 'hash' => hash('sha256', (string) $f['bytes']), 'after' => $note(ucfirst($what))];
    }

    /**
     * The offers for the site's app, certificate and databases. Actions that cannot be undone are offered only when
     * the server shows the problem now: the app's own error output, the site's answer, the certificate, a crashed table.
     */
    private static function actionOffers(array $acct, array $s, string $docroot, string $text, float $stop, array &$failed): array
    {
        $offers = [];
        $mark = static function (string $what) { return hash('sha256', $what); };
        $answer = $s['probe'] ?? null;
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
            // 6.9.60: until the certificate is there, the redirect sends every visitor to a browser warning.
            if (!empty($s['https']['on'])) {
                $offers[] = ['fix' => 'https', 'title' => 'Switch the redirect to HTTPS off until the certificate works', 'one_way' => false,
                    'why' => 'The site sends every visitor to https://, where browsers show a warning without a valid certificate. With the redirect off, the site opens over http:// again. Switch it on again once the certificate check has put a certificate in place.',
                    'input' => ['value' => '0'], 'expect' => $s['https']['expect'], 'lines' => []];
            }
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
            // 6.9.60: or the folder's file list ("Index of /"), when the server shows one.
            $code = preg_match('/^answer (403|404)$/D', (string) $answer['note'], $c) ? $c[1] : (($answer['kind'] ?? '') === 'listing' ? 'with a list of its files' : '');
            if ($code !== '') {
                $offers[] = ['fix' => 'index', 'one_way' => false,
                    'title' => $ix['from'] !== '' ? 'Put the start page back: copy ' . $ix['from'] . ' to ' . $ix['file'] : 'Add WordPress\'s start page (index.php)',
                    'why' => 'The site answers ' . $code . ' because its folder has no start page (index.php or index.html). '
                        . ($ix['from'] !== '' ? 'The folder has ' . $ix['from'] . ', which is the start page under another name. Sahdev copies it to ' . $ix['file'] . ' and leaves ' . $ix['from'] . ' as it is.'
                            : 'This is a WordPress site. WordPress\'s own index.php only loads WordPress, so Sahdev adds that small file.')
                        . ' Undo deletes the added file again.'
                        . (array_intersect(['wp_db', 'db_password'], array_column($offers, 'fix')) ? ' Apply the database fix above first: with the start page back the site would show that error, and Sahdev undoes a change after which the site answers worse.' : ''),
                    'input' => ['file' => $ix['file'], 'from' => $ix['from']], 'expect' => hash('sha256', AccountTransaction::ABSENT),
                    'lines' => $ix['from'] !== '' ? [] : explode("\n", rtrim(self::WP_INDEX))];
            }
        }
        if ($s['dbs']) {
            preg_match_all('~\'\./([A-Za-z0-9_]{1,64})/[^\'\s]{1,80}\'[^\n]{0,20}(?:is marked as crashed|try to repair)~i', $text, $m);
            foreach (array_slice(array_values(array_intersect(array_unique($m[1]), $s['dbs'])), 0, 2) as $db) {
                $offers[] = ['fix' => 'db_repair', 'title' => 'Repair the database ' . $db, 'one_way' => true,
                    'why' => 'The error lines say a table of this database is crashed and should be repaired. A repair can lose rows that were damaged; take a backup first if the data matters.',
                    'input' => ['target' => $db], 'expect' => $mark('db_repair|' . $db), 'lines' => []];
            }
        }
        // 6.9.60: WordPress itself sends visitors to another address (its home and site address settings).
        $to = (string) ($answer['final_host'] ?? '');
        if ($docroot !== '' && ($answer['redirect_by'] ?? '') === 'WordPress' && $to !== '' && $to !== preg_replace('/^www\./', '', $s['host'])) {
            $plan = self::wpUrlPlan($acct, $s, $docroot, $stop);
            if (is_array($plan)) {
                $offers[] = ['fix' => 'wp_url', 'title' => 'Set WordPress\'s address to ' . $plan['url'], 'one_way' => false,
                    'why' => 'WordPress sends visitors of ' . $s['host'] . ' to ' . $to . ': its address settings name that site (common after a copy or a move). Sahdev sets WP_HOME and WP_SITEURL to ' . $plan['url'] . ' in wp-config.php, which WordPress uses instead of the settings in its database. Only right when this site should not send visitors to ' . $to . '.',
                    'input' => ['value' => $plan['url']], 'expect' => $plan['hash'], 'lines' => $plan['lines']];
            }
        }
        // 6.9.60: a hosting placeholder page (index.html) shown instead of the site's own index.php.
        if ($docroot !== '' && ($answer['kind'] ?? '') === 'placeholder' && $s['path'] === '/') {
            $plan = self::dirIndexPlan($acct, $docroot, $stop);
            if (is_array($plan)) {
                $offers[] = ['fix' => 'dir_index', 'title' => 'Show index.php before ' . $plan['over'], 'one_way' => false,
                    'why' => 'The site shows the hosting placeholder page in ' . $plan['over'] . ', while its own start page is index.php. Sahdev puts "DirectoryIndex index.php index.html index.htm" first in the folder\'s .htaccess, so index.php opens first; ' . $plan['over'] . ' stays where it is.',
                    'input' => [], 'expect' => $plan['hash'], 'lines' => [rtrim(self::DIR_INDEX)]];
            }
        }

        return $offers;
    }

    /** 6.9.60: the line dir_index puts first in a site's .htaccess. */
    const DIR_INDEX = "DirectoryIndex index.php index.html index.htm\n";

    /**
     * 6.9.60: wp-config.php with WP_HOME and WP_SITEURL set to this site (https when its certificate is valid), when the
     * site's folder holds WordPress itself (not only its address).
     *
     * @return array|string url, after, hash, lines; or why not
     */
    private static function wpUrlPlan(array $acct, array $s, string $docroot, float $stop)
    {
        $core = AccountGateway::uapi($acct, 'Fileman', 'get_file_information', ['path' => $docroot . '/wp-settings.php', 'show_hidden' => 1], min($stop, microtime(true) + 5));
        $cfg = self::wpConfig($acct, $docroot, $stop);
        if (!$core['ok'] || !is_array($core['data']) || $cfg === null) {
            return 'The site\'s folder does not hold WordPress with its wp-config.php.';
        }
        $url = ($s['cert'] === 'valid' ? 'https://' : 'http://') . $s['host'];
        $after = self::wpConfigDefine($cfg, 'WP_HOME', $url);
        $after = $after !== null ? self::wpConfigDefine($after, 'WP_SITEURL', $url) : null;
        if ($after === null) {
            return 'wp-config.php could not be changed safely: it sets WP_HOME or WP_SITEURL in an unusual way.';
        }

        return ['url' => $url, 'after' => $after, 'hash' => hash('sha256', $cfg), 'lines' => ["define('WP_HOME', '" . $url . "');", "define('WP_SITEURL', '" . $url . "');"]];
    }

    /**
     * 6.9.60: the site's .htaccess with DIR_INDEX first, when its folder has index.php and a placeholder index.html (or
     * index.htm) and no such line yet. hash is of the .htaccess now (or of ABSENT when there is none: it is created).
     *
     * @return array|string over, after, hash; or why not
     */
    private static function dirIndexPlan(array $acct, string $docroot, float $stop)
    {
        $stop = min($stop, microtime(true) + 10);
        $list = AccountGateway::uapi($acct, 'Fileman', 'list_files', ['dir' => $docroot, 'show_hidden' => 1], $stop);
        $names = $list['ok'] ? AccountGateway::listNames($list['data'], true) : null;
        $over = $names ? array_values(array_intersect(['index.html', 'index.htm'], $names)) : [];
        if (!$names || !in_array('index.php', $names, true) || !$over) {
            return 'The site\'s folder does not have both index.php and index.html.';
        }
        $page = AccountGateway::fileGet($acct, $docroot, $over[0], $stop);
        if (!$page['ok'] || AccountTransaction::pageKind(200, (string) $page['bytes'], '', false) !== 'placeholder') {
            return $over[0] . ' is not a hosting placeholder page.';
        }
        $now = AccountTransaction::ABSENT;
        if (in_array('.htaccess', $names, true)) {
            $f = AccountGateway::fileGet($acct, $docroot, '.htaccess', $stop);
            if (!$f['ok']) {
                return 'The .htaccess file could not be read: ' . $f['error'];
            }
            $now = (string) $f['bytes'];
            if (preg_match('/^\s*DirectoryIndex\s+index\.php\b/mi', $now)) {
                return 'The .htaccess already opens index.php first.';
            }
        }

        return ['over' => $over[0], 'after' => self::DIR_INDEX . ($now === AccountTransaction::ABSENT ? '' : $now), 'hash' => hash('sha256', $now)];
    }

    /** "valid", "none" (no certificate covers the host), "expired" or "self" (self-signed); "" when not read. */
    private static function certificate($data, string $host): string
    {
        if (!is_array($data)) {
            return '';
        }
        $rank = ['none' => 0, 'expired' => 1, 'self' => 2, 'valid' => 3];
        $best = 'none'; // the best certificate that covers the host: an old expired one beside a good one is not the site's state
        foreach ($data as $site) {
            $cert = is_array($site) ? (array) ($site['certificate'] ?? []) : [];
            foreach ((array) ($cert['domains'] ?? []) as $name) {
                $name = strtolower((string) $name);
                if ($name === $host || (strpos($name, '*.') === 0 && substr($host, (int) strpos($host, '.')) === substr($name, 1))) {
                    $state = (int) ($cert['not_after'] ?? 0) < time() ? 'expired' : (!empty($cert['is_self_signed']) ? 'self' : 'valid');
                    $best = $rank[$state] > $rank[$best] ? $state : $best;
                    break;
                }
            }
        }

        return $best;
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

        // A "[01-Aug-2026 10:00:00 UTC]" line older than RECENT_SECONDS goes, with the undated lines (stack trace) after it.
        $keep = [];
        $old = false;
        foreach (array_slice(preg_split('/\r?\n/', (string) $r['data']['content']), -300) as $line) {
            if (preg_match('/^\[(\d{1,2}-[A-Za-z]{3}-\d{4} \d{2}:\d{2}:\d{2}[^\]]*)\]/', $line, $t)) {
                $at = strtotime($t[1]);
                $old = $at !== false && $at < time() - AccountOps::RECENT_SECONDS;
            }
            if (!$old) {
                $keep[] = $line;
            }
        }

        return implode("\n", $keep);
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
            // Comments are blanked (same length) so a commented-out define is not counted, as AccountOps::wpDb reads it.
            $mask = '';
            foreach (function_exists('token_get_all') ? token_get_all($bytes) : [$bytes] as $t) {
                $mask .= is_array($t) ? (in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true) ? str_repeat(' ', strlen($t[1])) : $t[1]) : $t;
            }
            if (preg_match_all('/(define\(\s*[\'"]' . $k . '[\'"]\s*,\s*[\'"])[^\'"]{0,128}([\'"]\s*\))/', $mask, $m, PREG_OFFSET_CAPTURE) !== 1) {
                return null;
            }
            $bytes = substr($bytes, 0, $m[0][0][1]) . $m[1][0][0] . $v . $m[2][0][0] . substr($bytes, $m[0][0][1] + strlen($m[0][0][0]));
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
