<?php

namespace SahdevCloud\Lib;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

use WHMCS\Database\Capsule;

require_once __DIR__ . '/Cloud/Signature.php';
require_once __DIR__ . '/Cloud/LicenseGuard.php';
require_once __DIR__ . '/Cloud/ConnectorUpdater.php';

/**
 * Managing the root helper from WHMCS (6.9.43): install, update, remove, on the Diagnostic Tools page.
 *
 * Install: Sahdev logs in to the cPanel server as root over SSH once, with the password or key staff type for that
 * one request (never kept, logged or traced), copies the helper's files and runs install.sh. The server's SSH key must
 * be the one staff saw a moment before ("Check the server's SSH key"), and the one Sahdev already knows for that
 * server when it knows one, so a password never goes to another machine. Only files named in the release's signed
 * helper manifest (server-helper/helper-manifest.txt) are sent. The install brings a new owner key: kept encrypted
 * here, and root-only on the server.
 *
 * Update: through the helper's own door (lane A, as the test account's user), no password: the helper installs only
 * files the release key signed, and only a newer version. Remove: an order made with the owner key, used once and
 * valid for at most an hour; a helper installed by hand has no owner key and is removed with the root password.
 * The cron updates each server once a day unless staff switched that off for the server.
 */
final class HelperInstaller
{
    /** The helper's files a manifest names, in the order UPDATE takes them. */
    const FILES = ['Helper', 'Helper.conf', 'SahdevHelper.pm'];

    /** Seconds the SSH connection and each command may take. */
    const SSH_SECONDS = 30;

    /** The cron tries each server at most this often. */
    const UPDATE_EVERY = 86400;

    /** Test seam: function (string $host, int $port, int $seconds) returning an object with phpseclib's SFTP methods. */
    public static $connect = null;

    /** Test seam: the folder holding the helper's files and its signed manifest (else server-helper/ of this copy). */
    public static $folder = null;

    /**
     * One button of the "Root helpers" table (Diagnostic Tools): helper_manage = "<what>:<server id>". The caller has
     * checked the CSRF token and the staff member's right to change settings.
     *
     * @return array{ok:bool,message:string,steps:array,action:string,server_id:int}+array
     */
    public static function manage(
        #[\SensitiveParameter]
        array $post,
        string $by
    ): array
    {
        $parts = explode(':', (string) ($post['helper_manage'] ?? ''), 2);
        $what = $parts[0];
        $id = (int) ($parts[1] ?? 0);
        // Install and remove-as-root use the port whose SSH key staff just saw; every row's port field is posted too.
        $port = in_array($what, ['install', 'remove_root'], true) ? (int) ($post['helper_port_checked'] ?? 22) : (int) ($post['helper_port'][$id] ?? 22);
        $credential = trim((string) ($post['helper_root_key'] ?? '')) !== '' ? (string) $post['helper_root_key'] : (string) ($post['helper_root_password'] ?? '');
        $passphrase = (string) ($post['helper_root_passphrase'] ?? '');
        $keySha = (string) ($post['helper_key_sha'] ?? '');
        if ($what === 'check' || $what === 'check_remove') {
            $r = self::check($id, $port);
            $r['message'] = $r['ok'] ? '' : $r['error'];
            $r['steps'] = [];
            $r['remove'] = $what === 'check_remove';
        } elseif ($what === 'install') {
            $r = self::install($id, $port, $keySha, $credential, $passphrase, $by);
        } elseif ($what === 'remove_root') {
            $r = self::removeAsRoot($id, $port, $keySha, $credential, $passphrase, $by);
        } elseif ($what === 'update') {
            $r = self::update($id, $by);
        } elseif ($what === 'remove') {
            $r = self::remove($id, $by);
        } elseif ($what === 'auto_on' || $what === 'auto_off') {
            $r = self::setAuto($id, $what === 'auto_on');
        } else {
            $r = self::result(false, 'Unknown root helper action.');
        }
        unset($credential, $passphrase);

        return ['action' => $what, 'server_id' => $id] + $r;
    }

    /**
     * The helper this copy of Sahdev ships, when the release signed it: its version, the signed manifest, the files.
     *
     * @return array{ok:bool,error:string,token:string,version:string,files:array<string,string>}
     */
    public static function manifest(): array
    {
        $no = static function (string $error) { return ['ok' => false, 'error' => $error, 'token' => '', 'version' => '', 'files' => []]; };
        $dir = self::folder();
        $token = trim((string) @file_get_contents($dir . '/helper-manifest.txt'));
        if ($token === '') {
            return $no('This copy of Sahdev has no signed root helper. The releases on Sahdev Cloud have one; a copy made from the source code does not.');
        }
        if (!Cloud\Signature::available()) {
            return $no('This WHMCS server cannot check signatures (no PHP sodium extension, and PHP is 32-bit), so Sahdev does not send the helper.');
        }
        $payload = Cloud\LicenseGuard::signedPayload($token, Cloud\ConnectorUpdater::releaseKey());
        if ($payload === null || ($payload['kind'] ?? '') !== 'helper' || !is_array($payload['files'] ?? null)) {
            return $no('The root helper in this copy of Sahdev is not signed with the Sahdev release key.');
        }
        if ((string) ($payload['version'] ?? '') !== AccountHelper::VERSION) {
            return $no('The signed root helper is version ' . (string) ($payload['version'] ?? '?') . ', but this release is for ' . AccountHelper::VERSION . '.');
        }
        $files = [];
        foreach (self::FILES as $name) {
            $bytes = (string) @file_get_contents($dir . '/' . $name);
            if ($bytes === '' || !hash_equals((string) ($payload['files'][$name] ?? ''), hash('sha256', $bytes))) {
                return $no('server-helper/' . $name . ' is not the file the release signed. Upload the release again.');
            }
            $files[$name] = $bytes;
        }

        return ['ok' => true, 'error' => '', 'token' => $token, 'version' => AccountHelper::VERSION, 'files' => $files];
    }

    /**
     * The cPanel servers in WHMCS and what Sahdev knows of the helper on each, for Diagnostic Tools.
     *
     * @return array<int,array<string,mixed>>
     */
    public static function servers(): array
    {
        $out = [];
        try {
            $rows = [];
            if (Capsule::schema()->hasTable(AccountTransaction::SERVERS)) {
                foreach (Capsule::table(AccountTransaction::SERVERS)->get() as $r) {
                    $rows[(int) $r->server_id] = $r;
                }
            }
            foreach (Capsule::table('tblservers')->where('type', 'cpanel')->orderBy('name')->get(['id', 'name', 'hostname', 'ipaddress']) as $s) {
                $r = $rows[(int) $s->id] ?? null;
                $version = (string) ($r->helper_version ?? '');
                $out[] = [
                    'id' => (int) $s->id,
                    'name' => (string) (($s->name ?? '') ?: ($s->hostname ?? '') ?: ('server ' . (int) $s->id)),
                    'host' => self::host($s),
                    'version' => $version,
                    'passed' => !empty($r->helper_passed),
                    'tested_at' => (int) ($r->helper_tested_at ?? 0),
                    'owner' => trim((string) ($r->helper_owner_key ?? '')) !== '',
                    'installed_at' => (int) ($r->helper_installed_at ?? 0),
                    'installed_by' => (string) ($r->helper_installed_by ?? ''),
                    'domain' => (string) ($r->helper_domain ?? ''),
                    'auto' => $r === null || !isset($r->helper_auto) || !empty($r->helper_auto),
                    'update_note' => (string) ($r->helper_update_note ?? ''),
                    'update_at' => (int) ($r->helper_update_at ?? 0),
                    'behind' => $version !== '' && version_compare($version, AccountHelper::VERSION, '<'),
                    'ssh_port' => (int) ($r->ssh_port ?? 22) ?: 22,
                ];
            }
        } catch (\Throwable $e) {
            return [];
        }

        return $out;
    }

    /**
     * Step 1 of an install or a removal with the root password: the server's SSH key, before anything is typed.
     *
     * @return array{ok:bool,error:string,server_id:int,server:string,port:int,fingerprint:string,key_sha:string,known:string}
     */
    public static function check(int $serverId, int $port): array
    {
        $server = self::serverRow($serverId);
        $out = ['ok' => false, 'error' => '', 'server_id' => $serverId, 'server' => $server ? self::host($server) : '', 'port' => $port, 'fingerprint' => '', 'key_sha' => '', 'known' => ''];
        if (!$server) {
            return ['error' => 'Pick a cPanel server.'] + $out;
        }
        if ($port < 1 || $port > 65535) {
            return ['error' => 'The SSH port must be a number from 1 to 65535.'] + $out;
        }
        $seen = self::hostKey($out['server'], $port, $ssh, $error);
        self::quit($ssh);
        if ($seen === '') {
            return ['error' => $error] + $out;
        }
        $pinned = self::pinned($serverId);
        if ($pinned !== '' && !hash_equals($pinned, $seen)) {
            return ['error' => self::otherKey($seen, $pinned)] + $out;
        }

        return ['ok' => true, 'fingerprint' => AccountShell::fingerprint($seen), 'key_sha' => hash('sha256', $seen),
            'known' => $pinned !== '' ? 'Sahdev saw the same key before on this server.' : 'Sahdev has not seen this server\'s SSH key before. Compare it with the one on the server (ssh-keygen -lf on the key in /etc/ssh) before you type the root password.'] + $out;
    }

    /**
     * Installs (or reinstalls) the helper over SSH as root. $credential: the root password, or a private key in
     * OpenSSH or PEM form (with $passphrase). Neither is kept, logged or traced.
     *
     * @return array{ok:bool,message:string,steps:array}
     */
    public static function install(int $serverId, int $port, string $keySha,
        #[\SensitiveParameter]
        string $credential,
        #[\SensitiveParameter]
        string $passphrase,
        string $by
    ): array
    {
        $ship = self::manifest();
        if (!$ship['ok']) {
            return self::result(false, $ship['error']);
        }
        AccountHelper::ensureSchema();
        $owner = bin2hex(random_bytes(32));
        $files = $ship['files'] + ['install.sh' => (string) @file_get_contents(self::folder() . '/install.sh'), 'owner.key' => $owner . "\n"];
        $r = self::asRoot($serverId, $port, $keySha, $credential, $passphrase, $files, 'install.sh', 'Installed the Sahdev root helper');
        if ($r['ok']) {
            self::save($serverId, ['helper_owner_key' => self::encrypt($owner), 'helper_hostkey' => $r['seen'], 'helper_installed_at' => self::now(), 'helper_installed_by' => mb_substr($by, 0, 128),
                'helper_version' => $ship['version'], 'helper_passed' => 0, 'helper_update_note' => '']);
            $r['message'] = 'Installed helper version ' . $ship['version'] . '. Now run "Test the root helper" with a test hosting account on this server.';
        }
        unset($r['seen']);

        return $r;
    }

    /** Removes the helper over SSH as root: for a helper installed by hand, which has no owner key. */
    public static function removeAsRoot(int $serverId, int $port, string $keySha,
        #[\SensitiveParameter]
        string $credential,
        #[\SensitiveParameter]
        string $passphrase,
        string $by
    ): array
    {
        AccountHelper::ensureSchema();
        $files = ['uninstall.sh' => (string) @file_get_contents(self::folder() . '/uninstall.sh')];
        $r = self::asRoot($serverId, $port, $keySha, $credential, $passphrase, $files, 'uninstall.sh', 'is removed from this server');
        if ($r['ok']) {
            self::forget($serverId, 'removed with the root password by ' . $by);
            $r['message'] = 'The root helper is removed from this server.';
        }
        unset($r['seen']);

        return $r;
    }

    /**
     * Updates the helper through its own door, as the account "Test the root helper" used. No password: the server
     * checks the release signature itself.
     */
    public static function update(int $serverId, string $by): array
    {
        $ship = self::manifest();
        if (!$ship['ok']) {
            return self::note($serverId, false, $ship['error']);
        }
        $acct = self::account($serverId, $error);
        if (!$acct) {
            return self::note($serverId, false, $error);
        }
        $stop = microtime(true) + 60;
        $about = AccountGateway::helper($acct, 'about', [], $stop);
        if (!$about['ok']) {
            return self::note($serverId, false, 'The helper did not answer: ' . $about['error']);
        }
        $installed = (string) ($about['data']['version'] ?? '');
        if ($installed !== '' && version_compare($installed, $ship['version'], '>=')) {
            self::save($serverId, ['helper_version' => mb_substr($installed, 0, 20)]);

            return self::note($serverId, true, 'The helper is up to date (version ' . $installed . ').');
        }
        if (!array_key_exists('owner', (array) $about['data'])) { // ABOUT says "owner" from 1.1.0, the first helper with UPDATE
            return self::note($serverId, false, 'Helper version ' . ($installed ?: '?') . ' cannot update itself. Install it once more with the root password; later versions update by themselves.');
        }
        $pack = static function (string $bytes): string { return base64_encode((string) gzencode($bytes, 9)); };
        $r = AccountGateway::helper($acct, 'update', ['manifest' => $ship['token'], 'admin' => $pack($ship['files']['Helper']),
            'conf' => $pack($ship['files']['Helper.conf']), 'uapi' => $pack($ship['files']['SahdevHelper.pm'])], $stop);
        if (!$r['ok']) {
            return self::note($serverId, false, 'The helper did not take the update: ' . $r['error']);
        }
        $after = AccountGateway::helper($acct, 'about', [], $stop);
        $now = $after['ok'] ? (string) ($after['data']['version'] ?? '') : '';
        $same = $after['ok'] && $now === $ship['version'] && hash_equals(hash('sha256', $ship['files']['Helper']), (string) ($after['data']['admin'] ?? ''))
            && hash_equals(hash('sha256', $ship['files']['SahdevHelper.pm']), (string) ($after['data']['uapi'] ?? ''));
        if (!$same) {
            return self::note($serverId, false, 'The helper said it updated, but it does not show this release\'s files' . ($after['ok'] ? '.' : ': ' . $after['error']));
        }
        self::save($serverId, ['helper_version' => mb_substr($now, 0, 20)]);

        return self::note($serverId, true, 'Updated from version ' . $installed . ' to ' . $now . ' (' . $by . ').');
    }

    /** Removes the helper with an order made with the owner key, through the helper's own door. */
    public static function remove(int $serverId, string $by): array
    {
        $row = self::row($serverId);
        $key = $row ? self::decrypt((string) ($row->helper_owner_key ?? '')) : '';
        if (!preg_match('/^[0-9a-f]{64}$/', $key)) {
            return self::result(false, 'This helper was installed by hand, so Sahdev cannot remove it without the root password. Use "Remove with the root password" below.');
        }
        $acct = self::account($serverId, $error);
        if (!$acct) {
            return self::result(false, $error);
        }
        $nonce = (string) (int) floor(microtime(true) * 1000);
        $expires = (string) (self::now() + 600);
        $order = $nonce . '.' . $expires . '.' . hash_hmac('sha256', 'uninstall:' . $nonce . ':' . $expires, (string) hex2bin($key));
        $r = AccountGateway::helper($acct, 'uninstall', ['order' => $order], microtime(true) + 60);
        if (!$r['ok']) {
            return self::result(false, 'The helper did not remove itself: ' . $r['error']);
        }
        self::forget($serverId, 'removed by ' . $by);

        return self::result(true, 'The root helper is removed from this server. Its record of files given back went too, so those can no longer be undone.');
    }

    public static function setAuto(int $serverId, bool $on): array
    {
        AccountHelper::ensureSchema();
        self::save($serverId, ['helper_auto' => $on ? 1 : 0]);

        return self::result(true, $on ? 'Sahdev updates the helper on this server by itself again.' : 'Sahdev no longer updates the helper on this server by itself. "Update now" still works.');
    }

    /** Once a day per server: a helper older than this release is updated, unless staff switched that off. */
    public static function cron(): void
    {
        try {
            if (!Capsule::schema()->hasTable(AccountTransaction::SERVERS) || !Capsule::schema()->hasColumn(AccountTransaction::SERVERS, 'helper_auto')) {
                return;
            }
            $due = Capsule::table(AccountTransaction::SERVERS)->where('helper_auto', 1)->where('helper_domain', '!=', '')
                ->where('helper_update_at', '<', self::now() - self::UPDATE_EVERY)->get();
        } catch (\Throwable $e) {
            return;
        }
        foreach ($due as $row) {
            $version = (string) ($row->helper_version ?? '');
            if ($version === '' || version_compare($version, AccountHelper::VERSION, '>=')) {
                continue;
            }
            try {
                self::update((int) $row->server_id, 'cron');
            } catch (\Throwable $e) {
                self::note((int) $row->server_id, false, 'The update stopped: ' . $e->getMessage());
            }
        }
    }

    // ------------------------------------------------------------------------------------------------ internals

    /**
     * Logs in as root after the key check, copies $files to a new folder under /root, runs $script there, removes
     * the folder. Success needs $expect in the script's output.
     *
     * @return array{ok:bool,message:string,steps:array,seen:string}
     */
    private static function asRoot(int $serverId, int $port, string $keySha,
        #[\SensitiveParameter]
        string $credential,
        #[\SensitiveParameter]
        string $passphrase,
        array $files,
        string $script,
        string $expect
    ): array
    {
        $steps = [];
        $fail = static function (string $error) use (&$steps) { return ['ok' => false, 'message' => $error, 'steps' => $steps, 'seen' => '']; };
        $server = self::serverRow($serverId);
        if (!$server) {
            return $fail('Pick a cPanel server.');
        }
        if ($credential === '') {
            return $fail('Type the root password, or paste root\'s private key.');
        }
        if (!preg_match('/^[0-9a-f]{64}$/', $keySha)) {
            return $fail('Check the server\'s SSH key first.');
        }
        foreach ($files as $name => $bytes) {
            if ($bytes === '') {
                return $fail('server-helper/' . $name . ' is missing from this copy of Sahdev.');
            }
        }
        @set_time_limit(180);
        $host = self::host($server);
        $seen = self::hostKey($host, $port, $ssh, $error);
        if ($seen === '') {
            return $fail($error);
        }
        try {
            if (!hash_equals($keySha, hash('sha256', $seen))) {
                return $fail('The server\'s SSH key (' . AccountShell::fingerprint($seen) . ') is not the one you checked, so Sahdev did not log in. Check the key again.');
            }
            $pinned = self::pinned($serverId);
            if ($pinned !== '' && !hash_equals($pinned, $seen)) {
                return $fail(self::otherKey($seen, $pinned));
            }
            $steps[] = ['name' => 'The server\'s SSH key', 'ok' => true, 'note' => AccountShell::fingerprint($seen)];
            $secret = $credential;
            if (strpos($credential, 'PRIVATE KEY') !== false) {
                try {
                    if (!AccountShell::load()) {
                        throw new \RuntimeException('no SSH library');
                    }
                    $secret = \phpseclib3\Crypt\PublicKeyLoader::load($credential, $passphrase !== '' ? $passphrase : false);
                } catch (\Throwable $e) {
                    return $fail('The private key could not be read' . ($passphrase === '' ? ' (does it need a passphrase?)' : ' with that passphrase') . '.');
                }
            }
            try {
                $in = (bool) $ssh->login('root', $secret);
            } catch (\Throwable $e) {
                $in = false;
            }
            unset($secret, $credential, $passphrase);
            if (!$in) {
                return $fail('The server did not let root log in with that password or key. It may allow root only with a key (PermitRootLogin prohibit-password), or not over SSH at all.');
            }
            $steps[] = ['name' => 'Log in as root', 'ok' => true, 'note' => ''];
            $dir = '/root/.sahdev-helper-' . bin2hex(random_bytes(6));
            if (!$ssh->mkdir($dir, 0700)) {
                return $fail('Could not make the folder ' . $dir . ' on the server.');
            }
            foreach ($files as $name => $bytes) {
                if (!$ssh->put($dir . '/' . $name, $bytes) || !$ssh->chmod($name === 'install.sh' || $name === 'uninstall.sh' ? 0700 : 0600, $dir . '/' . $name)) {
                    $ssh->exec('rm -rf -- ' . AccountShell::quote($dir));

                    return $fail('Could not copy ' . $name . ' to the server.');
                }
            }
            $steps[] = ['name' => 'Copy the files', 'ok' => true, 'note' => implode(', ', array_keys(array_diff_key($files, ['owner.key' => 1])))];
            $said = (string) $ssh->exec('bash ' . AccountShell::quote($dir . '/' . $script) . ' 2>&1');
            $code = $ssh->getExitStatus();
            $ssh->exec('rm -rf -- ' . AccountShell::quote($dir));
            $ok = ($code === 0 || $code === false || $code === null) && strpos($said, $expect) !== false;
            $steps[] = ['name' => 'Run ' . $script, 'ok' => $ok, 'note' => mb_strimwidth(trim($said), 0, 600, '…')];
            if (!$ok) {
                return $fail($script . ' did not finish: ' . mb_strimwidth(trim($said), 0, 300, '…'));
            }

            return ['ok' => true, 'message' => '', 'steps' => $steps, 'seen' => $seen];
        } finally {
            self::quit($ssh);
        }
    }

    /** Connects and reads the server's SSH key; '' with $error when there is none. */
    private static function hostKey(string $host, int $port, &$ssh, &$error): string
    {
        $ssh = null;
        $error = '';
        if ($host === '') {
            $error = 'WHMCS has no hostname or address for this server.';

            return '';
        }
        try {
            if (self::$connect !== null) {
                $ssh = (self::$connect)($host, $port, self::SSH_SECONDS);
            } else {
                if (!AccountShell::load()) {
                    throw new \RuntimeException('the SSH library could not be loaded');
                }
                $ssh = new \phpseclib3\Net\SFTP($host, $port, self::SSH_SECONDS);
            }
            $seen = (string) $ssh->getServerPublicHostKey();
        } catch (\Throwable $e) {
            $error = 'No SSH connection to ' . $host . ' port ' . $port . ': ' . $e->getMessage();

            return '';
        }
        if ($seen === '') {
            $error = 'The server at ' . $host . ' port ' . $port . ' did not show its SSH key.';
        }

        return $seen;
    }

    /** The SSH key Sahdev knows for this server: from "Test the customer's shell", else from the last install. */
    private static function pinned(int $serverId): string
    {
        $row = self::row($serverId);

        return $row ? (trim((string) ($row->ssh_hostkey ?? '')) ?: trim((string) ($row->helper_hostkey ?? ''))) : '';
    }

    private static function otherKey(string $seen, string $pinned): string
    {
        return 'The server\'s SSH key (' . AccountShell::fingerprint($seen) . ') is not the one Sahdev saw before on this server (' . AccountShell::fingerprint($pinned)
            . '), so Sahdev does not send a password to it. If the server was reinstalled, run "Test the customer\'s shell" again with the box for a changed key ticked.';
    }

    /** The account "Test the root helper" passed with, on this server. */
    private static function account(int $serverId, &$error): ?array
    {
        $row = self::row($serverId);
        $domain = $row ? (string) ($row->helper_domain ?? '') : '';
        $acct = $domain !== '' ? AccountGateway::byDomain($domain) : null;
        if (!$acct || (int) $acct['server_id'] !== $serverId) {
            $error = 'Run "Test the root helper" once with a test hosting account on this server: Sahdev sends updates and removals through that account.';

            return null;
        }

        return $acct;
    }

    private static function forget(int $serverId, string $why): void
    {
        self::save($serverId, ['helper_owner_key' => null, 'helper_version' => '', 'helper_passed' => 0, 'helper_installed_at' => 0, 'helper_installed_by' => '',
            'helper_update_note' => mb_substr($why, 0, 500)]);
    }

    private static function note(int $serverId, bool $ok, string $message): array
    {
        try {
            self::save($serverId, ['helper_update_at' => self::now(), 'helper_update_note' => mb_substr(($ok ? '' : 'Not updated: ') . $message, 0, 1000)]);
        } catch (\Throwable $e) {
            // The note is for the page only.
        }

        return self::result($ok, $message);
    }

    private static function save(int $serverId, array $values): void
    {
        if (Capsule::table(AccountTransaction::SERVERS)->where('server_id', $serverId)->value('server_id') === null) {
            Capsule::table(AccountTransaction::SERVERS)->insert(['server_id' => $serverId]);
        }
        Capsule::table(AccountTransaction::SERVERS)->where('server_id', $serverId)->update($values);
    }

    private static function row(int $serverId)
    {
        try {
            return Capsule::table(AccountTransaction::SERVERS)->where('server_id', $serverId)->first();
        } catch (\Throwable $e) {
            return null;
        }
    }

    private static function serverRow(int $serverId)
    {
        try {
            return $serverId > 0 ? Capsule::table('tblservers')->where('id', $serverId)->where('type', 'cpanel')->first(['id', 'name', 'hostname', 'ipaddress']) : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    private static function folder(): string
    {
        return self::$folder !== null ? (string) self::$folder : dirname(__DIR__) . '/server-helper';
    }

    private static function host($server): string
    {
        return trim((string) (($server->hostname ?? '') ?: ($server->ipaddress ?? '')));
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

    private static function encrypt(string $s): string
    {
        return function_exists('encrypt') ? (string) encrypt($s) : 'plain:' . $s; // shortcut: 'plain:' only where WHMCS is absent (offline tests)
    }

    private static function decrypt(string $s): string
    {
        if (strpos($s, 'plain:') === 0) {
            return function_exists('decrypt') ? '' : substr($s, 6);
        }

        return function_exists('decrypt') && $s !== '' ? (string) decrypt($s) : '';
    }

    private static function result(bool $ok, string $message): array
    {
        return ['ok' => $ok, 'message' => $message, 'steps' => []];
    }

    private static function now(): int
    {
        return AccountTransaction::$now !== null ? (int) AccountTransaction::$now : time();
    }
}
