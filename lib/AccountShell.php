<?php

namespace SahdevCloud\Lib;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

use WHMCS\Database\Capsule;

/**
 * Lane B (6.9.38): looks, and one kind of change (permissions), made as the customer's own Linux user over SSH.
 *
 * For each request a new Ed25519 key is made in memory. Its public half is added to the account's
 * ~/.ssh/authorized_keys through lane A (the file is read first, every line of the customer is kept, and the file
 * is read back), limited to the address WHMCS connects from and without forwarding or a terminal. The private half
 * is never stored. At the end of the request the line is taken out again; a line a request could not take out is
 * taken out by the cron (table KEYS). Nothing is installed on the server, and the customer's login, password and
 * own keys are never changed. An account without a shell is never switched to one: lane A is used instead.
 *
 * What runs is a closed list (LOOKS, and chmod for the one change), each word quoted, with a time limit on the
 * server and here, and at most MAX_OUTPUT bytes of answer with secrets removed. The server's own SSH key must be
 * the one seen when staff ran "Test the customer's shell"; another key is refused.
 */
final class AccountShell
{
    const KEYS = 'tblsahdevcli_account_keys';

    const PORT = 22;

    /** Seconds one command may run: "timeout" stops it on the server, phpseclib a little later here. */
    const SECONDS = 10;

    /** Bytes of answer kept per command. */
    const MAX_OUTPUT = 65536;

    /** A key line older than this is taken out by the cron. A request runs at most 5 minutes. */
    const KEY_MINUTES = 15;

    /** After a day the cron stops trying, and staff are told to take the line out by hand. */
    const GIVE_UP_AFTER = 86400;

    const OPTIONS = 'no-port-forwarding,no-agent-forwarding,no-X11-forwarding,no-pty';

    /** The only programs lane B runs, as fixed words; "{file}" is a path inside the folder the look runs in. */
    const LOOKS = [
        'user' => ['id', '-un'],
        'address' => ['printenv', 'SSH_CONNECTION'],
        'php' => ['php', '-v'],
        'node' => ['node', '-v'],
        'npm' => ['npm', '-v'],
        'packages' => ['npm', 'ls', '--depth=0'],
        'list' => ['ls', '-la'],
        'sizes' => ['du', '-x', '-h', '--max-depth=1'],
        'log' => ['tail', '-n', '200', '--', '{file}'],
        'mode' => ['stat', '-c', '%a %F', '--', '{file}'],
        'writable' => ['find', '.', '-maxdepth', '4', '-perm', '/022', '!', '-type', 'l', '-printf', '%m %y %p\n'],
        'wp_core' => ['wp', 'core', 'version', '--skip-plugins', '--skip-themes'],
        'wp_url' => ['wp', 'option', 'get', 'siteurl', '--skip-plugins', '--skip-themes'],
        'wp_plugins' => ['wp', 'plugin', 'list', '--skip-plugins', '--skip-themes', '--fields=name,status,version,update', '--format=csv'],
    ];

    /** Test seam: function (string $host, int $port, int $seconds) returning an object with phpseclib's SSH2 methods. */
    public static $connect = null;

    /** True while "Test the customer's shell" runs: its server has not passed yet, and its sessions stay open. */
    private static $testing = false;

    /** Open sessions of this request, by "server:user". */
    private static $open = [];

    /** Login shells WHM named in this request, by "server:user". */
    private static $shells = [];

    private static $shutdown = false;

    public static function ensureSchema(): void
    {
        try {
            $schema = Capsule::schema();
            if (!$schema->hasTable(self::KEYS)) {
                $schema->create(self::KEYS, function ($t) {
                    $t->engine = 'InnoDB';
                    $t->increments('id');
                    $t->integer('server_id')->unsigned()->default(0);
                    $t->integer('service_id')->unsigned()->default(0);
                    $t->string('cp_user', 64)->default('');
                    $t->string('status', 16)->default('adding');
                    $t->integer('opened_at')->unsigned()->default(0);
                    $t->integer('expires_at')->unsigned()->default(0);
                    $t->integer('removed_at')->unsigned()->default(0);
                    $t->string('note', 255)->default('');
                    $t->index(['status', 'expires_at']);
                });
            }
            if ($schema->hasTable(AccountTransaction::SERVERS)) {
                $add = [
                    'ssh_passed' => function ($t) { $t->boolean('ssh_passed')->default(0); },
                    'ssh_port' => function ($t) { $t->integer('ssh_port')->unsigned()->default(22); },
                    'ssh_from' => function ($t) { $t->string('ssh_from', 64)->default(''); },
                    'ssh_hostkey' => function ($t) { $t->text('ssh_hostkey')->nullable(); },
                    'ssh_tested_at' => function ($t) { $t->integer('ssh_tested_at')->unsigned()->default(0); },
                    'ssh_detail' => function ($t) { $t->text('ssh_detail')->nullable(); },
                ];
                foreach ($add as $column => $define) {
                    if (!$schema->hasColumn(AccountTransaction::SERVERS, $column)) {
                        $schema->table(AccountTransaction::SERVERS, $define);
                    }
                }
            }
        } catch (\Throwable $e) {
            // Without the table and columns lane B is not used; lane A does not depend on them.
        }
    }

    /** True when this server passed "Test this server" and "Test the customer's shell". */
    public static function ready(int $serverId): bool
    {
        $row = self::server($serverId);

        return $row !== null && !empty($row->passed) && !empty($row->ssh_passed) && (string) ($row->ssh_from ?? '') !== '' && (string) ($row->ssh_hostkey ?? '') !== '';
    }

    /**
     * One look from LOOKS, run in $dir (the home folder or a folder inside it).
     *
     * @param string $file fills "{file}": a path inside $dir
     * @return array{ok:bool,out:string,code:int,cut:bool,error:string}
     */
    public static function look(array $acct, string $name, string $dir, string $file = '', float $stop = 0): array
    {
        $words = self::LOOKS[$name] ?? null;
        if ($words === null) {
            return self::refused('Not an allowed look: ' . $name);
        }
        if (in_array('{file}', $words, true)) {
            if (!self::relative($file)) {
                return self::refused('This file is not inside the folder.');
            }
            $words = array_map(static function ($w) use ($file) { return $w === '{file}' ? $file : $w; }, $words);
        }

        return self::within($acct, $dir, $words, $stop > 0 ? $stop : microtime(true) + 30);
    }

    /**
     * Permissions of one file or folder, in AccountGateway::fileGet()'s shape ("bytes" is the mode, like 644).
     * Links are refused: Sahdev changes the permissions of files and folders only.
     *
     * @return array{ok:bool,bytes:?string,type:string,error:string,stage:string} type "file" or "dir"
     */
    public static function modeGet(array $acct, string $dir, string $file, float $stop): array
    {
        $r = self::look($acct, 'mode', $dir, $file, $stop);
        if (!$r['ok'] || !preg_match('/^([0-7]{3,4}) (.+)$/D', trim($r['out']), $m)) {
            return ['ok' => false, 'bytes' => null, 'type' => '', 'error' => 'The permissions could not be read: ' . ($r['error'] !== '' ? $r['error'] : trim($r['out'])), 'stage' => 'shell'];
        }
        if ($m[2] !== 'directory' && strpos($m[2], 'regular') !== 0) {
            return ['ok' => false, 'bytes' => null, 'type' => '', 'error' => 'This is a ' . $m[2] . ': Sahdev changes the permissions of files and folders only.', 'stage' => 'refused'];
        }

        return ['ok' => true, 'bytes' => $m[1], 'type' => $m[2] === 'directory' ? 'dir' : 'file', 'error' => '', 'stage' => ''];
    }

    /** Sets the permissions of one file or folder. A folder always keeps read and open for its owner. */
    public static function modePut(array $acct, string $dir, string $file, string $mode, float $stop): array
    {
        $now = self::modeGet($acct, $dir, $file, $stop);
        if (!$now['ok']) {
            return ['ok' => false, 'data' => null, 'error' => $now['error'], 'stage' => $now['stage']];
        }
        if (!preg_match('/^[0-7]{3}$/D', $mode) || ($now['type'] === 'dir' && !in_array($mode[0], ['5', '7'], true))) {
            return ['ok' => false, 'data' => null, 'error' => 'Sahdev does not set these permissions: ' . $mode, 'stage' => 'refused'];
        }
        $r = self::within($acct, $dir, ['chmod', $mode, '--', $file], $stop);

        return ['ok' => $r['ok'], 'data' => null, 'error' => $r['ok'] ? '' : trim($r['error'] . ' ' . $r['out']), 'stage' => $r['ok'] ? '' : 'shell'];
    }

    /**
     * The permissions Sahdev offers for a file or folder that others may write to (cPanel's PHP refuses to run
     * such files: the site answers 500): folders 755, files 644, or 755 when the owner may run the file.
     *
     * @return string '' when nothing is offered
     */
    public static function proposed(string $mode, string $type): string
    {
        if (!preg_match('/^[0-7]{3}$/D', $mode) || !(((int) $mode[1] & 2) || ((int) $mode[2] & 2))) {
            return '';
        }

        return $type === 'dir' || ((int) $mode[0] & 1) ? '755' : '644';
    }

    /**
     * Site Fixes "Look with the customer's shell": versions, the site folder, sizes, WordPress, the Node apps'
     * packages and error output, and the files and folders others may write to, each with what Sahdev would set.
     *
     * @return array error; or host, account, server, root, items (title, ok, text), writable (path, mode, type, to,
     *               expect), more (writable entries not listed), writable_error, seconds
     */
    public static function looks(string $domain): array
    {
        $host = preg_replace('/^www\./', '', strtolower(trim($domain)));
        $acct = $host !== '' ? AccountGateway::byDomain($host) : null;
        if (!$acct) {
            return ['error' => 'No active cPanel hosting service in WHMCS has the domain "' . $host . '". Enter the main domain of a service.'];
        }
        if (!self::ready((int) $acct['server_id'])) {
            return ['error' => 'This server has not passed "Test the customer\'s shell" on Diagnostic Tools yet, so Sahdev does not log in to its accounts.'];
        }
        @set_time_limit(180);
        $start = microtime(true);
        $stop = $start + 60;
        $info = AccountGateway::uapi($acct, 'DomainInfo', 'single_domain_data', ['domain' => $host], $stop);
        $data = $info['ok'] && is_array($info['data']) ? $info['data'] : [];
        $home = rtrim((string) ($data['homedir'] ?? ''), '/');
        $root = rtrim((string) ($data['documentroot'] ?? ''), '/');
        if ($home === '' || $home[0] !== '/' || ($root !== $home && strpos($root . '/', $home . '/') !== 0)) {
            return ['error' => 'The server did not say where this site\'s files are' . ($info['error'] !== '' ? ': ' . $info['error'] : '.')];
        }
        $acct['homedir'] = $home;
        $out = ['host' => $host, 'account' => (string) $acct['cp_user'], 'server' => trim((string) (($acct['hostname'] ?? '') ?: ($acct['ipaddress'] ?? ''))),
            'root' => $root, 'items' => [], 'writable' => [], 'more' => 0, 'writable_error' => '', 'error' => ''];
        $add = static function (string $title, array $r) use (&$out) {
            $out['items'][] = ['title' => $title, 'ok' => $r['ok'], 'text' => trim($r['out']) !== '' ? rtrim($r['out']) : $r['error']];

            return $r;
        };
        try {
            $first = self::look($acct, 'php', $root, '', $stop);
            if (!$first['ok'] && $first['out'] === '' && $first['code'] === -1) {
                return ['error' => $first['error']];
            }
            $add('PHP on the command line (php -v); the site may use another version', $first);
            $add('Node (node -v)', self::look($acct, 'node', $root, '', $stop));
            $add('npm (npm -v)', self::look($acct, 'npm', $root, '', $stop));
            $list = $add('The site folder (ls -la)', self::look($acct, 'list', $root, '', $stop));
            $add('Sizes in the home folder (du)', self::look($acct, 'sizes', $home, '', $stop));
            if (preg_match('/\swp-config\.php\s*$/m', $list['out'])) {
                $add('WordPress version (wp core version)', self::look($acct, 'wp_core', $root, '', $stop));
                $add('WordPress address (wp option get siteurl)', self::look($acct, 'wp_url', $root, '', $stop));
                $add('WordPress plugins (wp plugin list)', self::look($acct, 'wp_plugins', $root, '', $stop));
            }
            $apps = AccountGateway::uapi($acct, 'PassengerApps', 'list_applications', [], $stop);
            foreach (array_slice($apps['ok'] && is_array($apps['data']) ? $apps['data'] : [], 0, 3) as $app) {
                $path = is_array($app) ? rtrim((string) ($app['path'] ?? ''), '/') : '';
                if ($path === '' || strpos($path . '/', $home . '/') !== 0 || preg_match('~(^|/)\.\.?(/|$)~', $path)) {
                    continue;
                }
                $name = (string) ($app['name'] ?? basename($path));
                $add('Packages of the app "' . $name . '" (npm ls)', self::look($acct, 'packages', $path, '', $stop));
                $add('Error output of the app "' . $name . '" (stderr.log)', self::look($acct, 'log', $path, 'stderr.log', $stop));
            }
            $w = self::look($acct, 'writable', $root, '', $stop);
            $base = $root === $home ? '' : substr($root, strlen($home) + 1);
            foreach (explode("\n", $w['out']) as $line) {
                if (!preg_match('~^([0-7]{3,4}) ([fd]) (\.|\./.+)$~D', rtrim($line, "\r"), $m)) {
                    continue;
                }
                $type = $m[2] === 'd' ? 'dir' : 'file';
                $to = self::proposed($m[1], $type);
                $rel = trim($base . ($m[3] === '.' ? '' : '/' . substr($m[3], 2)), '/');
                if ($rel === '') {
                    continue;
                }
                if ($to === '') {
                    // sticky/setgid/setuid modes are never changed, but must not vanish from the list
                    $out['more']++;
                    continue;
                }
                if (count($out['writable']) >= 100) {
                    $out['more']++;
                    continue;
                }
                $out['writable'][] = ['path' => $rel, 'mode' => $m[1], 'type' => $type, 'to' => $to, 'expect' => hash('sha256', $m[1])];
            }
            $out['writable_error'] = $w['ok'] ? '' : ($w['error'] !== '' ? $w['error'] : 'the list was not complete');
        } finally {
            self::closeAll();
        }
        $out['seconds'] = round(microtime(true) - $start, 1);

        return $out;
    }

    /**
     * "Test the customer's shell" on Diagnostic Tools: proves on one test account that Sahdev can add its key,
     * log in as that user from the address it learns, run a look, change permissions with undo, and leave the
     * allowed keys file exactly as it was. The server's SSH key seen here is the one later logins must find.
     *
     * @param bool $newHostKey the server's SSH key changed on purpose (server reinstalled): accept the new one
     */
    public static function selfTest(string $domain, int $port, bool $newHostKey, string $by): array
    {
        $host = preg_replace('/^www\./', '', strtolower(trim($domain)));
        $acct = $host !== '' ? AccountGateway::byDomain($host) : null;
        if (!$acct) {
            return ['error' => 'No active cPanel hosting service in WHMCS has the domain "' . $host . '". Enter the main domain of a test hosting account.'];
        }
        if ($port < 1 || $port > 65535) {
            return ['error' => 'The SSH port must be a number from 1 to 65535.'];
        }
        AccountTransaction::ensureSchema();
        self::ensureSchema();
        $row = self::server((int) $acct['server_id']);
        if (!$row || empty($row->passed)) {
            return ['error' => 'Run "Test this server" for this server first: Sahdev adds its key through the panel, which that test proves.'];
        }
        if (!Capsule::schema()->hasTable(self::KEYS) || !Capsule::schema()->hasColumn(AccountTransaction::SERVERS, 'ssh_passed')) {
            return ['error' => 'The tables for the shell test could not be made in the WHMCS database.'];
        }
        @set_time_limit(300);
        $steps = [];
        $passed = true;
        $step = static function (string $name, bool $ok, string $note = '') use (&$steps, &$passed) {
            $steps[] = ['name' => $name, 'ok' => $ok, 'note' => mb_strimwidth($note, 0, 300, '…')];
            $passed = $passed && $ok;

            return $ok;
        };
        $start = microtime(true);
        $stop = $start + 150;
        $server = trim((string) (($acct['hostname'] ?? '') ?: ($acct['ipaddress'] ?? '')));
        $save = ['ssh_port' => $port];
        $known = (string) ($row->ssh_hostkey ?? '');
        $before = null;
        $home = '';
        ServerTelemetryService::$trace = [];
        self::closeAll();
        self::$shells = []; // the test asks WHM again
        self::$testing = true;
        try {
            do {
                $home = self::home($acct, $stop);
                if (!$step('Find the account on the server', $home !== '', $home !== '' ? 'cPanel account ' . $acct['cp_user'] . ', home folder ' . $home : 'The home folder of the account could not be read.')) {
                    break;
                }
                $shell = self::shell($acct, $stop);
                if (!$step('The account may log in with SSH', $shell['ok'], $shell['ok'] ? 'login shell ' . $shell['shell'] : $shell['error'])) {
                    break;
                }
                try {
                    $made = self::newKey('sahdev-test');
                } catch (\Throwable $e) {
                    $made = null;
                    $why = $e->getMessage();
                }
                if (!$step('Make a key here (Ed25519, kept in memory only)', $made !== null, $made !== null ? 'made with phpseclib ' . self::version() : 'No key could be made: ' . ($why ?? ''))) {
                    break;
                }
                $before = self::keysFile($acct, $home, $stop);
                if (!$step('Read the account\'s allowed keys file', $before['ok'], $before['ok'] ? ($before['bytes'] === null ? ($before['dir'] ? 'no file yet' : 'no .ssh folder yet')
                    : substr_count($before['bytes'], "\n") . ' lines, ' . strlen($before['bytes']) . ' bytes') : $before['error'])) {
                    $before = null;
                    break;
                }

                // The address WHMCS connects from is not known yet, so this first key is not limited to it.
                $key = self::addKey($acct, $home, self::OPTIONS, $stop);
                if (!$step('Add a key of Sahdev\'s, every line of the customer kept', $key['ok'], $key['ok'] ? 'written and read back exactly' : $key['error'])) {
                    break;
                }
                $in = self::login($acct, $port, $key['key'], $newHostKey ? '' : $known, $stop);
                $reached = $in['ok'] || $in['stage'] === 'login';
                $fp = self::fingerprint($in['seen']);
                $step('Connect to ' . $server . ' port ' . $port . ' and check its SSH key', $reached, $reached ? $fp . ($known === '' ? ': first seen, kept'
                    : (hash_equals($known, $in['seen']) ? ': the same as at the last test' : ': changed since the last test, accepted because the box was ticked')) : $in['error']);
                $session = $in['ok'] ? ['acct' => $acct, 'home' => $home, 'row' => $key['row'], 'ssh' => $in['ssh']] : null;
                $user = $session ? self::exec($session, self::LOOKS['user'], $home) : null;
                $isUser = $user !== null && $user['ok'] && trim($user['out']) === (string) $acct['cp_user'];
                if ($reached) {
                    $step('Log in as the customer\'s own user', $isUser, $user !== null ? 'id -un answered: ' . (trim($user['out']) !== '' ? trim($user['out']) : $user['error']) : $in['error']);
                }
                $from = '';
                if ($isUser) {
                    $seen = self::exec($session, self::LOOKS['address'], $home);
                    $first = $seen['ok'] ? (string) strtok(trim($seen['out']), ' ') : '';
                    $from = filter_var($first, FILTER_VALIDATE_IP) ? $first : '';
                    $step('See the address WHMCS connects from', $from !== '', $from !== '' ? $from : 'SSH_CONNECTION: ' . (trim($seen['out']) !== '' ? trim($seen['out']) : $seen['error']));
                }
                if ($session) {
                    self::quit($session['ssh']);
                }
                $gone = self::removeKey($acct, $home, $key['row']);
                $step('Take that key out again', $gone['ok'], $gone['ok'] ? 'taken out, the file read back' : $gone['error']);
                if (!$isUser || $from === '' || !$gone['ok']) {
                    break;
                }
                $save += ['ssh_from' => $from, 'ssh_hostkey' => $in['seen']];
                Capsule::table(AccountTransaction::SERVERS)->where('server_id', (int) $acct['server_id'])->update($save + ['ssh_passed' => 0]);

                // Every later visit: a new key that works from that address only.
                $open = self::open($acct, $stop);
                if (!$step('Log in with a new key that works from that address only', $open['ok'], $open['ok'] ? 'from="' . $from . '"' : $open['error'])) {
                    break;
                }
                $list = self::look($acct, 'list', $home, '', $stop);
                $step('Run a look: the list of the home folder', $list['ok'], $list['ok'] ? count(array_filter(explode("\n", $list['out']))) . ' lines' : $list['error']);

                // One change with undo: the permissions of Sahdev's own test file.
                $file = AccountGateway::SELFTEST_FILE;
                $put = AccountGateway::filePut($acct, $home, $file, "Sahdev shell test file. Safe to delete.\n", $stop);
                $was = $put['ok'] ? self::modeGet($acct, $home, $file, $stop) : ['ok' => false, 'bytes' => null, 'error' => $put['error']];
                if ($step('Write a test file and read its permissions', $was['ok'], $was['ok'] ? (string) $was['bytes'] : $was['error'])) {
                    $to = $was['bytes'] === '600' ? '640' : '600';
                    $same = static function () { return ['score' => 4, 'note' => 'test answer: fine']; };
                    $kept = AccountTransaction::run($acct, ['kind' => 'mode', 'dir' => $home, 'file' => $file, 'after' => $to, 'label' => 'Shell test', 'source' => 'selftest', 'by' => $by], $same);
                    $now = self::modeGet($acct, $home, $file, $stop);
                    $step('Change its permissions to ' . $to . ' with a saved copy', $kept['ok'] && $now['ok'] && $now['bytes'] === $to, $kept['message']);
                    $undone = $kept['ok'] ? AccountTransaction::undo((int) $kept['id'], $by) : ['ok' => false, 'message' => 'not tried: the change before it failed'];
                    $now = self::modeGet($acct, $home, $file, $stop);
                    $step('Undo the change on request', $undone['ok'] && $now['ok'] && $now['bytes'] === $was['bytes'], $undone['message']);
                }
                if ($put['ok']) {
                    $del = AccountGateway::change($acct, 'Fileman', 'delete_file', ['path' => $home . '/' . $file], $stop);
                    $steps[] = ['name' => 'Remove the test file', 'ok' => true, 'note' => $del['ok'] ? 'removed'
                        : 'This server cannot delete through the panel, so one small file stays: ' . $home . '/' . $file . ' (safe to delete). ' . $del['error']];
                }
            } while (false);
            self::$testing = false;
            self::closeAll();
            if ($before !== null && $before['ok']) {
                $after = self::keysFile($acct, $home, microtime(true) + 30);
                $was = (string) $before['bytes'];
                $same = $after['ok'] && ($after['bytes'] === $before['bytes'] || ($before['bytes'] === null && $after['bytes'] === ''));
                $step('The allowed keys file is as it was', $same, !$after['ok'] ? $after['error'] : ($same ? ($before['bytes'] === null
                    ? ($after['bytes'] === '' ? 'an empty file stays: the panel cannot delete it, and an empty file allows no one' : 'still no file')
                    : 'identical, ' . strlen($was) . ' bytes') : 'It differs: look at ' . $home . '/.ssh/authorized_keys'));
            }
        } finally {
            self::$testing = false;
            self::closeAll();
            $trace = (array) ServerTelemetryService::$trace;
            ServerTelemetryService::$trace = null;
        }
        $save += ['ssh_passed' => $passed ? 1 : 0, 'ssh_tested_at' => self::now(), 'ssh_detail' => json_encode($steps)];
        Capsule::table(AccountTransaction::SERVERS)->where('server_id', (int) $acct['server_id'])->update($save);

        return ['passed' => $passed, 'lane' => 'b', 'steps' => $steps, 'host' => $host, 'account' => (string) $acct['cp_user'], 'server' => $server,
            'port' => $port, 'seconds' => round(microtime(true) - $start, 1), 'trace' => $trace];
    }

    /**
     * Opens a session as the account's user (or gives the one this request already has): checks the shell, adds
     * a key limited to the address the test saw, connects, compares the server's SSH key, logs in.
     *
     * @return array{ok:bool,session:?array,error:string}
     */
    public static function open(array $acct, float $stop): array
    {
        $id = (int) $acct['server_id'] . ':' . $acct['cp_user'];
        if (isset(self::$open[$id])) {
            return ['ok' => true, 'session' => self::$open[$id], 'error' => ''];
        }
        $no = static function (string $error) { return ['ok' => false, 'session' => null, 'error' => $error]; };
        $row = self::server((int) $acct['server_id']);
        $from = (string) ($row->ssh_from ?? '');
        $known = (string) ($row->ssh_hostkey ?? '');
        if (!$row || $from === '' || $known === '' || (!self::$testing && (empty($row->passed) || empty($row->ssh_passed)))) {
            return $no('This server has not passed "Test the customer\'s shell" on Diagnostic Tools yet.');
        }
        $home = self::home($acct, $stop);
        if ($home === '') {
            return $no('The home folder of the account could not be read.');
        }
        $shell = self::shell($acct, $stop);
        if (!$shell['ok']) {
            return $no($shell['error']);
        }
        $key = self::addKey($acct, $home, 'from="' . $from . '",' . self::OPTIONS, $stop);
        if (!$key['ok']) {
            return $no($key['error']);
        }
        $in = self::login($acct, (int) ($row->ssh_port ?? 0) ?: self::PORT, $key['key'], $known, $stop);
        if (!$in['ok']) {
            self::removeKey($acct, $home, $key['row']);

            return $no($in['error']);
        }
        self::$open[$id] = ['acct' => $acct, 'home' => $home, 'row' => $key['row'], 'ssh' => $in['ssh']];

        return ['ok' => true, 'session' => self::$open[$id], 'error' => ''];
    }

    /** Ends every session of this request and takes their keys out. Runs again at the end of the request. */
    public static function closeAll(): void
    {
        if (self::$testing) {
            return;
        }
        foreach (self::$open as $id => $s) {
            unset(self::$open[$id]);
            self::quit($s['ssh']);
            try {
                self::removeKey($s['acct'], $s['home'], (int) $s['row']);
            } catch (\Throwable $e) {
                // The cron takes the line out (table KEYS).
            }
        }
    }

    /** Cron: takes out key lines a request could not take out. */
    public static function sweep(): void
    {
        try {
            if (!Capsule::schema()->hasTable(self::KEYS)) {
                return;
            }
            $now = self::now();
            $rows = Capsule::table(self::KEYS)->where('removed_at', 0)->where('expires_at', '<', $now)->whereIn('status', ['adding', 'added', 'left'])->orderBy('id')->limit(5)->get();
        } catch (\Throwable $e) {
            return;
        }
        foreach ($rows as $k) {
            $acct = AccountGateway::forService((int) $k->service_id, (string) $k->cp_user, (int) $k->server_id);
            $same = $acct && (int) $acct['server_id'] === (int) $k->server_id && (string) $acct['cp_user'] === (string) $k->cp_user;
            $home = $same ? self::home($acct, microtime(true) + 10) : '';
            $gone = $home !== '' ? self::removeKey($acct, $home, (int) $k->id) : ['ok' => false, 'error' => 'the hosting service is not active on that server, or its home folder could not be read'];
            if ($gone['ok']) {
                continue;
            }
            $note = mb_strimwidth('Not taken out yet: ' . $gone['error'], 0, 250, '…');
            if ($now - (int) $k->opened_at > self::GIVE_UP_AFTER) {
                Capsule::table(self::KEYS)->where('id', (int) $k->id)->update(['status' => 'gave_up', 'note' => $note]);
                ModuleLogger::warning('AccountShell', 'A Sahdev key line (comment sahdev-' . (int) $k->id . '-...) could not be taken out of the .ssh/authorized_keys file of the cPanel account '
                    . $k->cp_user . ' for a day. It lets no one in (its private half was never stored), but take it out by hand. ' . $gone['error'], null);
            } else {
                // A row that failed is not due for 10 minutes (expires_at is only used here), so the others get their turn.
                Capsule::table(self::KEYS)->where('id', (int) $k->id)->update(['status' => 'left', 'note' => $note, 'expires_at' => $now + 600]);
            }
        }
    }

    private static function server(int $serverId)
    {
        try {
            return Capsule::table(AccountTransaction::SERVERS)->where('server_id', $serverId)->first();
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** The account's home folder, asked from the server when the caller does not know it. */
    private static function home(array &$acct, float $stop): string
    {
        $home = rtrim((string) ($acct['homedir'] ?? ''), '/');
        if ($home === '') {
            $info = AccountGateway::uapi($acct, 'DomainInfo', 'single_domain_data', ['domain' => (string) ($acct['domain'] ?? '')], $stop);
            $own = $info['ok'] && is_array($info['data']) && strcasecmp((string) ($info['data']['user'] ?? $acct['cp_user']), (string) $acct['cp_user']) === 0;
            $home = $own ? rtrim((string) ($info['data']['homedir'] ?? ''), '/') : '';
        }
        if ($home === '' || $home[0] !== '/' || preg_match('~(^|/)\.\.?(/|$)|[\0\r\n]~', $home)) {
            return '';
        }
        $acct['homedir'] = $home;

        return $home;
    }

    /** @return array{ok:bool,shell:string,error:string} */
    private static function shell(array $acct, float $stop): array
    {
        $id = (int) $acct['server_id'] . ':' . $acct['cp_user'];
        if (!isset(self::$shells[$id])) {
            $r = AccountGateway::shell($acct, $stop);
            if (!$r['ok']) {
                return ['ok' => false, 'shell' => '', 'error' => 'WHM did not say whether the account may use a shell: ' . $r['error']];
            }
            self::$shells[$id] = $r['shell'];
        }
        $shell = self::$shells[$id];
        $off = $shell === '' || preg_match('~/(noshell|nologin|false)$~', $shell);

        return ['ok' => !$off, 'shell' => $shell, 'error' => $off ? 'The account may not log in with SSH (shell: ' . ($shell !== '' ? $shell : 'none')
            . '). Sahdev never switches that on; it uses the panel only for this account.' : ''];
    }

    /**
     * The account's ~/.ssh/authorized_keys as it is now.
     *
     * @return array{ok:bool,bytes:?string,dir:bool,error:string} bytes null: no such file; dir false: no .ssh folder
     */
    private static function keysFile(array $acct, string $home, float $stop): array
    {
        $no = static function (string $error) { return ['ok' => false, 'bytes' => null, 'dir' => false, 'error' => $error]; };
        $list = AccountGateway::uapi($acct, 'Fileman', 'list_files', ['dir' => $home . '/.ssh', 'show_hidden' => 1], $stop);
        $names = $list['ok'] ? self::names($list['data']) : null;
        if ($names === null) {
            // A missing folder and a failed read look the same; the home folder's list tells them apart.
            $top = AccountGateway::uapi($acct, 'Fileman', 'list_files', ['dir' => $home, 'show_hidden' => 1], $stop);
            $all = $top['ok'] ? self::names($top['data']) : null;
            if ($all !== null && $all && !in_array('.ssh', $all, true)) {
                return ['ok' => true, 'bytes' => null, 'dir' => false, 'error' => ''];
            }

            return $no('The .ssh folder of the account could not be read' . ($list['error'] !== '' ? ': ' . $list['error'] : '.'));
        }
        if (!in_array('authorized_keys', $names, true)) {
            return ['ok' => true, 'bytes' => null, 'dir' => true, 'error' => ''];
        }
        $got = AccountGateway::fileGet($acct, $home . '/.ssh', 'authorized_keys', $stop);
        if (!$got['ok']) {
            return $no('The allowed keys file could not be read: ' . $got['error']);
        }
        if (strlen($got['bytes']) > AccountTransaction::MAX_BYTES) {
            return $no('The allowed keys file is larger than Sahdev changes.');
        }

        return ['ok' => true, 'bytes' => $got['bytes'], 'dir' => true, 'error' => ''];
    }

    /** Names in a Fileman::list_files answer (one list, or "dirs" and "files"); null when the answer is not understood. */
    private static function names($data): ?array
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

    /**
     * Adds one key line: noted in KEYS first, every byte of the customer's file kept, the file read back.
     *
     * @return array{ok:bool,key:mixed,row:int,error:string}
     */
    private static function addKey(array $acct, string $home, string $options, float $stop): array
    {
        $no = static function (string $error, int $row = 0) { return ['ok' => false, 'key' => null, 'row' => $row, 'error' => $error]; };
        self::ensureSchema();
        $lock = 'account-keys:' . (int) $acct['server_id'] . ':' . $acct['cp_user'];
        if (!DiagnosticLock::acquire($lock, true)) {
            return $no('Another request is changing this account\'s keys.');
        }
        $row = 0;
        $written = false;
        try {
            $before = self::keysFile($acct, $home, $stop);
            if (!$before['ok']) {
                return $no($before['error']);
            }
            $now = self::now();
            $until = $now + self::KEY_MINUTES * 60;
            $row = (int) Capsule::table(self::KEYS)->insertGetId(['server_id' => (int) $acct['server_id'], 'service_id' => (int) ($acct['service_id'] ?? 0),
                'cp_user' => (string) $acct['cp_user'], 'status' => 'adding', 'opened_at' => $now, 'expires_at' => $until, 'removed_at' => 0, 'note' => '']);
            if ($row <= 0) {
                return $no('The key could not be noted in WHMCS, so none was added.');
            }
            if (!self::$shutdown) {
                self::$shutdown = true;
                register_shutdown_function(static function () {
                    self::$testing = false;
                    self::closeAll();
                });
            }
            try {
                list($key, $public) = self::newKey('sahdev-' . $row . '-' . $until);
            } catch (\Throwable $e) {
                Capsule::table(self::KEYS)->where('id', $row)->update(['status' => 'removed', 'removed_at' => $now, 'note' => 'no key could be made']);

                return $no('No key could be made: ' . $e->getMessage());
            }
            // Sahdev's line goes first: taking it out again leaves the customer's bytes exactly, last newline or not.
            $new = $options . ' ' . $public . "\n" . (string) $before['bytes'];
            $put = AccountGateway::filePut($acct, $home . '/.ssh', 'authorized_keys', $new, $stop);
            $written = true;
            $seen = AccountGateway::fileGet($acct, $home . '/.ssh', 'authorized_keys', $stop);
            if ($seen['ok'] && $seen['bytes'] === $new) {
                Capsule::table(self::KEYS)->where('id', $row)->update(['status' => 'added']);

                return ['ok' => true, 'key' => $key, 'row' => $row, 'error' => ''];
            }
            $why = !$put['ok'] ? 'The key could not be added: ' . $put['error'] . ($before['dir'] ? '' : ' (the account has no .ssh folder, and the panel did not make one; cPanel › SSH Access makes it)')
                : 'The allowed keys file did not read back as written, so Sahdev\'s line was taken out again.';
        } finally {
            DiagnosticLock::release($lock);
        }
        if ($written) {
            self::removeKey($acct, $home, $row);
        }

        return $no($why, $row);
    }

    /** Takes the lines of one key out, the file read back; every other byte stays. */
    private static function removeKey(array $acct, string $home, int $row): array
    {
        $stop = microtime(true) + 30;
        $lock = 'account-keys:' . (int) $acct['server_id'] . ':' . $acct['cp_user'];
        if (!DiagnosticLock::acquire($lock, true)) {
            return ['ok' => false, 'error' => 'Another request is changing this account\'s keys.'];
        }
        try {
            $now = self::keysFile($acct, $home, $stop);
            $error = $now['ok'] ? '' : $now['error'];
            if ($now['ok'] && $now['bytes'] !== null) {
                $old = $now['bytes'];
                $new = implode('', array_filter(preg_split('/(?<=\n)/', $old, -1, PREG_SPLIT_NO_EMPTY), static function ($line) use ($row) {
                    return !preg_match('/\ssahdev-' . $row . '-\d+\s*$/D', $line);
                }));
                if ($new !== $old) {
                    $put = AccountGateway::filePut($acct, $home . '/.ssh', 'authorized_keys', $new, $stop);
                    $seen = AccountGateway::fileGet($acct, $home . '/.ssh', 'authorized_keys', $stop);
                    if (!$seen['ok'] || $seen['bytes'] !== $new) {
                        $error = 'The key line could not be taken out: ' . ($put['ok'] ? ($seen['ok'] ? 'the file did not read back as written' : $seen['error']) : $put['error']);
                    }
                }
            }
            if ($row > 0) {
                Capsule::table(self::KEYS)->where('id', $row)->update($error === '' ? ['status' => 'removed', 'removed_at' => self::now(), 'note' => '']
                    : ['status' => 'left', 'note' => mb_strimwidth($error, 0, 250, '…')]);
            }

            return ['ok' => $error === '', 'error' => $error];
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        } finally {
            DiagnosticLock::release($lock);
        }
    }

    /**
     * Connects, compares the server's SSH key with $known (none: any key, the test keeps it), logs in.
     *
     * @return array{ok:bool,ssh:mixed,seen:string,stage:string,error:string} stage connect, hostkey or login
     */
    private static function login(array $acct, int $port, $key, string $known, float $stop): array
    {
        $host = trim((string) (($acct['hostname'] ?? '') ?: ($acct['ipaddress'] ?? '')));
        $no = static function (string $stage, string $error, string $seen = '') { return ['ok' => false, 'ssh' => null, 'seen' => $seen, 'stage' => $stage, 'error' => $error]; };
        $t = microtime(true);
        try {
            $ssh = self::connect($host, $port, $stop);
            $seen = (string) $ssh->getServerPublicHostKey();
        } catch (\Throwable $e) {
            self::trace('ssh connect ' . $host . ':' . $port, -1, $t, $e->getMessage());

            return $no('connect', 'No SSH connection to ' . $host . ' port ' . $port . ': ' . $e->getMessage());
        }
        self::trace('ssh connect ' . $host . ':' . $port, 0, $t, $seen === '' ? 'no server key' : '');
        if ($seen === '') {
            return $no('connect', 'The server at ' . $host . ' port ' . $port . ' did not show its SSH key.');
        }
        if ($known !== '' && !hash_equals($known, $seen)) {
            self::quit($ssh);

            return $no('hostkey', 'The server\'s SSH key (' . self::fingerprint($seen) . ') is not the one seen when the shell was tested (' . self::fingerprint($known)
                . '), so Sahdev did not log in. If the server was reinstalled, run "Test the customer\'s shell" again with the box for a changed key ticked.', $seen);
        }
        $t = microtime(true);
        try {
            $in = (bool) $ssh->login((string) $acct['cp_user'], $key);
            $why = '';
        } catch (\Throwable $e) {
            $in = false;
            $why = $e->getMessage();
        }
        self::trace('ssh login ' . $acct['cp_user'], $in ? 0 : -1, $t, $why);
        if (!$in) {
            self::quit($ssh);

            return $no('login', 'The server did not let Sahdev\'s key log in as ' . $acct['cp_user'] . ($why !== '' ? ': ' . $why : '.')
                . ' The server may not allow key logins, or not from this address.', $seen);
        }

        return ['ok' => true, 'ssh' => $ssh, 'seen' => $seen, 'stage' => '', 'error' => ''];
    }

    private static function within(array $acct, string $dir, array $words, float $stop): array
    {
        $s = self::open($acct, $stop);
        if (!$s['ok']) {
            return ['ok' => false, 'out' => '', 'code' => -1, 'cut' => false, 'error' => $s['error']];
        }
        $home = $s['session']['home'];
        $dir = rtrim($dir, '/');
        if ($dir !== $home && (strpos($dir . '/', $home . '/') !== 0 || preg_match('~(^|/)\.\.?(/|$)|[\0\r\n]~', $dir))) {
            return self::refused('This folder is not inside the account\'s home folder.');
        }

        return self::exec($s['session'], $words, $dir, $stop);
    }

    /** Runs fixed words in a folder: each word quoted, a time limit on the server, MAX_OUTPUT bytes kept, secrets removed. */
    private static function exec(array $session, array $words, string $dir, float $stop = 0): array
    {
        $seconds = self::SECONDS;
        if ($stop > 0) {
            $seconds = min($seconds, (int) ceil($stop - microtime(true)));
            if ($seconds < 1) {
                return ['ok' => false, 'out' => '', 'code' => -1, 'cut' => false, 'error' => 'The time for this look ran out before the command could start.'];
            }
        }
        foreach ($words as $w) {
            if (!is_string($w) || $w === '' || strpbrk($w, "\0\r\n") !== false) {
                return self::refused('A word of this command is not accepted.');
            }
        }
        $command = 'cd ' . self::quote($dir) . ' && LC_ALL=C timeout -k 2 ' . $seconds . ' ' . implode(' ', array_map([self::class, 'quote'], $words)) . ' 2>&1';
        $out = '';
        $cut = false;
        $t = microtime(true);
        try {
            $ssh = $session['ssh'];
            $ssh->setTimeout($seconds + 3);
            $ssh->exec($command, static function ($chunk) use (&$out, &$cut) {
                $out .= $chunk;
                if (strlen($out) < self::MAX_OUTPUT) {
                    return false;
                }
                $cut = true;

                return true;
            });
            $status = $ssh->getExitStatus();
            $late = (bool) $ssh->isTimeout();
        } catch (\Throwable $e) {
            self::trace('ssh ' . implode(' ', $words), -1, $t, $e->getMessage());

            return ['ok' => false, 'out' => '', 'code' => -1, 'cut' => false, 'error' => 'The command did not run: ' . $e->getMessage()];
        }
        $code = is_int($status) ? $status : -1;
        $error = $late || $code === 124 ? 'It ran longer than ' . $seconds . ' seconds and was stopped.' : ($code !== 0 && !$cut ? 'It ended with code ' . $code . '.' : '');
        self::trace('ssh ' . implode(' ', $words), $code, $t, $error);
        $out = CaseTimeline::redact(mb_convert_encoding(substr($out, 0, self::MAX_OUTPUT), 'UTF-8', 'UTF-8'));

        return ['ok' => $error === '', 'out' => $out, 'code' => $code, 'cut' => $cut, 'error' => $error];
    }

    public static function quote(string $word): string
    {
        return "'" . str_replace("'", "'\\''", $word) . "'";
    }

    private static function relative(string $path): bool
    {
        return $path !== '' && $path[0] !== '/' && $path[0] !== '-' && strlen($path) <= 1024 && !preg_match('~(^|/)\.\.?(/|$)|[\0\r\n]~', $path);
    }

    private static function refused(string $error): array
    {
        return ['ok' => false, 'out' => '', 'code' => -2, 'cut' => false, 'error' => $error];
    }

    private static function connect(string $host, int $port, float $stop)
    {
        $seconds = max(2, min(self::SECONDS, (int) ceil($stop - microtime(true))));
        if (self::$connect !== null) {
            return (self::$connect)($host, $port, $seconds);
        }
        if (!self::load()) {
            throw new \RuntimeException('the SSH library could not be loaded');
        }

        return new \phpseclib3\Net\SSH2($host, $port, $seconds);
    }

    private static function quit($ssh): void
    {
        try {
            if ($ssh) {
                $ssh->disconnect();
            }
        } catch (\Throwable $e) {
            // The server ends the connection by itself.
        }
    }

    /** @return array [private key, public line "ssh-ed25519 AAAA... comment"] */
    private static function newKey(string $comment): array
    {
        if (!self::load()) {
            throw new \RuntimeException('the SSH library could not be loaded');
        }
        $key = \phpseclib3\Crypt\EC::createKey('Ed25519');

        return [$key, trim($key->getPublicKey()->toString('OpenSSH', ['comment' => $comment]))];
    }

    /** phpseclib 3 and constant_time_encoding, shipped in lib/vendor (both MIT, pure PHP). */
    public static function load(): bool
    {
        static $registered = false;
        if (!$registered) {
            $registered = true;
            $root = __DIR__ . '/vendor/';
            spl_autoload_register(static function ($class) use ($root) {
                foreach (['phpseclib3\\' => 'phpseclib/phpseclib/', 'ParagonIE\\ConstantTime\\' => 'constant_time_encoding/src/'] as $prefix => $dir) {
                    if (strpos($class, $prefix) === 0) {
                        $file = $root . $dir . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
                        if (is_file($file)) {
                            require $file;
                        }

                        return;
                    }
                }
            });
        }

        return class_exists('phpseclib3\Net\SSH2');
    }

    private static function version(): string
    {
        $file = __DIR__ . '/vendor/phpseclib/SAHDEV.txt';
        $text = is_file($file) ? (string) file_get_contents($file) : '';

        return preg_match('/phpseclib (\d+\.\d+\.\d+)/', $text, $m) ? $m[1] : '3';
    }

    /** "SHA256:…" as ssh-keygen -lf shows it. */
    public static function fingerprint(string $hostKey): string
    {
        $parts = explode(' ', trim($hostKey));
        $blob = base64_decode($parts[1] ?? '', true);

        return $blob === false || $blob === '' ? '(none)' : ($parts[0] . ' SHA256:' . rtrim(base64_encode(hash('sha256', $blob, true)), '='));
    }

    private static function trace(string $call, int $code, float $start, string $error): void
    {
        if (is_array(ServerTelemetryService::$trace)) {
            ServerTelemetryService::$trace[] = ['call' => $call, 'code' => $code, 'ms' => (int) round((microtime(true) - $start) * 1000), 'ok' => $error === '', 'error' => $error, 'bytes' => 0];
        }
    }

    private static function now(): int
    {
        return AccountTransaction::$now !== null ? (int) AccountTransaction::$now : time();
    }
}
