<?php

namespace SahdevCloud\Lib;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

use WHMCS\Database\Capsule;

/**
 * Lane C: the root helper (6.9.39). Two small programs the owner installs as root on a cPanel server
 * (server-helper/install.sh): a UAPI module SahdevHelper that runs as the account's own user, and an admin program
 * that runs as root and does only what is about that one user. Sahdev reaches the UAPI module through WHM as the
 * account's user (the same door as lane A), so no new port, key or login. Every call names the cPanel username, and
 * the helper refuses any name but the caller's.
 *
 * Reads: the web server's error lines about the account (with ModSecurity), its mail log lines, its processes,
 * CloudLinux's limits report, files in its web folders that its user does not own. Changes: give a file of root or
 * nobody back to the user (undo for 48 hours, written down on the server too), stop one of its processes (cannot be
 * undone). Nothing else.
 */
final class AccountHelper
{
    /** The helper version this connector ships in server-helper/. */
    const VERSION = '1.1.0';

    /** Seconds one call to the helper may take (a folder walk is capped at 10 s on the server, lveinfo at 15 s). */
    const CALL_SECONDS = 25;

    /** The helper's own test file in public_html. */
    const TEST_FILE = '.sahdev-helper-test';

    /** Adds the lane C columns to the servers table. Safe to run on every request. */
    public static function ensureSchema(): void
    {
        try {
            $schema = Capsule::schema();
            if (!$schema->hasTable(AccountTransaction::SERVERS)) {
                return;
            }
            $add = [
                'helper_passed' => function ($t) { $t->boolean('helper_passed')->default(0); },
                'helper_version' => function ($t) { $t->string('helper_version', 20)->default(''); },
                'helper_tested_at' => function ($t) { $t->integer('helper_tested_at')->unsigned()->default(0); },
                'helper_detail' => function ($t) { $t->text('helper_detail')->nullable(); },
                // 6.9.43: installs, updates and removals from Diagnostic Tools (HelperInstaller).
                'helper_owner_key' => function ($t) { $t->text('helper_owner_key')->nullable(); },
                'helper_hostkey' => function ($t) { $t->text('helper_hostkey')->nullable(); },
                'helper_installed_at' => function ($t) { $t->integer('helper_installed_at')->unsigned()->default(0); },
                'helper_installed_by' => function ($t) { $t->string('helper_installed_by', 128)->default(''); },
                'helper_domain' => function ($t) { $t->string('helper_domain', 255)->default(''); },
                'helper_auto' => function ($t) { $t->boolean('helper_auto')->default(1); },
                'helper_update_at' => function ($t) { $t->integer('helper_update_at')->unsigned()->default(0); },
                'helper_update_note' => function ($t) { $t->text('helper_update_note')->nullable(); },
            ];
            foreach ($add as $column => $define) {
                if (!$schema->hasColumn(AccountTransaction::SERVERS, $column)) {
                    $schema->table(AccountTransaction::SERVERS, $define);
                }
            }
        } catch (\Throwable $e) {
            // Without the columns lane C is not used; lanes A and B do not depend on them.
        }
    }

    /**
     * What staff and customers read where the root helper is not used on a server: the host's own words only. Never
     * why (a reseller-only server, nothing installed), so a customer learns nothing about how the host runs it.
     */
    public static function disabled(): string
    {
        $company = '';
        try {
            $company = trim((string) Capsule::table('tblconfiguration')->where('setting', 'CompanyName')->value('value'));
        } catch (\Throwable $e) {
            $company = '';
        }

        return 'The ' . ($company !== '' ? $company : 'support') . ' team has disabled this feature on this server.';
    }

    /** True when this server passed "Test this server" and "Test the root helper". */
    public static function ready(int $serverId): bool
    {
        $row = self::server($serverId);

        return $row !== null && !empty($row->passed) && !empty($row->helper_passed);
    }

    /** The version and fingerprints of the helper files this connector ships, to compare with an install. */
    public static function shipped(): array
    {
        $dir = dirname(__DIR__) . '/server-helper';
        $sha = static function (string $f) { return is_file($f) ? (string) hash_file('sha256', $f) : ''; };

        return ['version' => self::VERSION, 'admin' => $sha($dir . '/Helper'), 'uapi' => $sha($dir . '/SahdevHelper.pm'), 'folder' => $dir];
    }

    /**
     * The owner of one file or folder as "user:group", for the transaction engine (change kind "owner").
     *
     * @return array{ok:bool,bytes:?string,error:string,stage:string,type:string,to:string}
     */
    public static function ownerGet(array $acct, string $dir, string $file, float $stop = 0): array
    {
        self::home($acct, $stop);
        $rel = self::relative($acct, $dir . '/' . $file);
        if ($rel === '') {
            return ['ok' => false, 'bytes' => null, 'error' => 'This path is not inside the account\'s home folder.', 'stage' => 'refused', 'type' => '', 'to' => ''];
        }
        $r = AccountGateway::helper($acct, 'owners', ['path' => $rel], $stop);
        $e = $r['ok'] && is_array($r['data']) && is_array($r['data']['entry'] ?? null) ? $r['data']['entry'] : null;
        if (!$e || !preg_match('/^[^:\s]{1,32}:[^:\s]{1,32}$/D', (string) ($e['owner'] ?? ''))) {
            return ['ok' => false, 'bytes' => null, 'error' => $r['ok'] ? 'The root helper did not say who owns it.' : $r['error'], 'stage' => $r['ok'] ? 'helper' : $r['stage'], 'type' => '', 'to' => ''];
        }

        return ['ok' => true, 'bytes' => (string) $e['owner'], 'error' => '', 'stage' => '', 'type' => (string) ($e['type'] ?? ''), 'to' => (string) ($e['to'] ?? '')];
    }

    /**
     * Sets the owner: to the account's user it is a give-back; any other owner only as the undo of the helper's own
     * give-back, which the helper checks against its record on the server.
     *
     * @return array{ok:bool,error:string,stage:string}
     */
    public static function ownerPut(array $acct, string $dir, string $file, string $owner, float $stop = 0): array
    {
        self::home($acct, $stop);
        $now = self::ownerGet($acct, $dir, $file, $stop);
        if (!$now['ok']) {
            return ['ok' => false, 'error' => $now['error'], 'stage' => $now['stage']];
        }
        $user = (string) $acct['cp_user'];
        $mine = strpos($owner, $user . ':') === 0;
        if ($mine && $now['to'] !== $owner) {
            return ['ok' => false, 'error' => 'The root helper does not give this back to the account (it gives back only files of root or nobody).', 'stage' => 'refused'];
        }
        $r = AccountGateway::helper($acct, $mine ? 'handback' : 'restore', ['path' => self::relative($acct, $dir . '/' . $file)], $stop);

        return ['ok' => $r['ok'], 'error' => $r['error'], 'stage' => $r['stage']];
    }

    /** Stops one of the account's processes (one-way action "proc_stop"); the answer has uapi()'s shape. */
    public static function stop(array $acct, array $target, float $stop = 0): array
    {
        return AccountGateway::helper($acct, 'stop', ['pid' => (string) $target['pid'], 'start' => (string) $target['start']], $stop);
    }

    /**
     * Everything the helper reads about the account of $domain, for Site Fixes ("Look with the root helper").
     * Staff only (the domain is found among all services).
     */
    public static function looks(string $domain): array
    {
        $host = preg_replace('/^www\./', '', strtolower(trim($domain)));
        $acct = $host !== '' ? AccountGateway::byDomain($host) : null;
        if (!$acct) {
            return ['error' => 'No active cPanel hosting service in WHMCS has the domain "' . $host . '". Enter the main domain of a service.'];
        }
        if (!self::ready((int) $acct['server_id'])) {
            return ['error' => self::disabled() . ' Sahdev looked in its other ways instead.'];
        }
        @set_time_limit(180);
        $start = microtime(true);
        $stop = $start + 120;
        $out = ['host' => $host, 'account' => (string) $acct['cp_user'], 'server' => trim((string) (($acct['hostname'] ?? '') ?: ($acct['ipaddress'] ?? ''))),
            'items' => [], 'owners' => [], 'owners_more' => 0, 'owners_error' => '', 'procs' => [], 'procs_more' => 0, 'error' => ''];
        $text = static function (array $lines): string {
            return CaseTimeline::redact(implode("\n", array_map(static function ($l) { return is_array($l) ? (string) ($l['text'] ?? '') : (string) $l; }, $lines)));
        };

        $logs = AccountGateway::helper($acct, 'logs', ['lines' => 100], $stop);
        if (!$logs['ok']) {
            return ['error' => 'The root helper did not answer: ' . self::notInstalled($logs)];
        }
        $l = (array) ($logs['data']['lines'] ?? []);
        $out['items'][] = ['title' => 'Web server error lines about this account (' . count($l) . ', ' . (int) ($logs['data']['modsec'] ?? 0) . ' from ModSecurity)',
            'ok' => $logs['ok'], 'text' => $logs['ok'] ? ($l ? $text($l) : 'None in the recent part of the logs.') : $logs['error']];

        $mail = AccountGateway::helper($acct, 'mail', ['lines' => 100], $stop);
        $m = (array) ($mail['data']['lines'] ?? []);
        $out['items'][] = ['title' => 'Mail log lines of this account (' . count($m) . ')', 'ok' => $mail['ok'],
            'text' => $mail['ok'] ? ($m ? $text($m) : 'None in the recent part of the mail log.') : $mail['error']];

        $limits = AccountGateway::helper($acct, 'limits', [], $stop);
        $out['items'][] = ['title' => 'CloudLinux limits over the last day (lveinfo)', 'ok' => $limits['ok'],
            'text' => !$limits['ok'] ? $limits['error'] : (empty($limits['data']['available']) ? 'CloudLinux is not on this server.' : CaseTimeline::redact(trim((string) ($limits['data']['text'] ?? ''))))];

        $procs = AccountGateway::helper($acct, 'procs', [], $stop);
        if ($procs['ok']) {
            foreach ((array) ($procs['data']['procs'] ?? []) as $p) {
                if (is_array($p) && preg_match('/^\d{1,10}$/D', (string) ($p['pid'] ?? '')) && preg_match('/^\d{1,20}$/D', (string) ($p['start'] ?? ''))) {
                    $out['procs'][] = ['pid' => (int) $p['pid'], 'start' => (string) $p['start'], 'cpu' => (int) ($p['cpu_seconds'] ?? 0), 'seconds' => (int) ($p['seconds'] ?? 0),
                        'rss_kb' => (int) ($p['rss_kb'] ?? 0), 'state' => (string) ($p['state'] ?? ''), 'command' => CaseTimeline::redact((string) ($p['command'] ?? ''))];
                }
            }
            $out['procs_more'] = (int) ($procs['data']['more'] ?? 0);
        }
        $out['items'][] = ['title' => 'Processes of this account (' . count($out['procs']) . ')', 'ok' => $procs['ok'],
            'text' => $procs['ok'] ? ($out['procs'] ? 'Listed below, the busiest first.' : 'None running.') : $procs['error']];

        $owners = AccountGateway::helper($acct, 'owners', [], $stop);
        if ($owners['ok']) {
            foreach ((array) ($owners['data']['entries'] ?? []) as $e) {
                if (is_array($e) && is_string($e['path'] ?? null) && $e['path'] !== '' && strpos($e['path'], "\n") === false) {
                    $out['owners'][] = ['path' => $e['path'], 'type' => (string) ($e['type'] ?? ''), 'owner' => (string) ($e['owner'] ?? ''), 'mode' => (string) ($e['mode'] ?? ''),
                        'to' => (string) ($e['to'] ?? ''), 'expect' => hash('sha256', (string) ($e['owner'] ?? ''))];
                }
            }
            $out['owners_more'] = !empty($owners['data']['more']) ? 1 : 0;
        } else {
            $out['owners_error'] = $owners['error'];
        }
        $out['seconds'] = round(microtime(true) - $start, 1);

        return $out;
    }

    /**
     * "Test the root helper" (Diagnostic Tools) on a test hosting account the owner names: the helper answers and is
     * this release's version, it refuses another user's name, it reads, and one give-back runs through the
     * transaction engine with undo on a test file the helper makes and removes again.
     */
    public static function selfTest(string $domain, string $by): array
    {
        $host = preg_replace('/^www\./', '', strtolower(trim($domain)));
        $acct = $host !== '' ? AccountGateway::byDomain($host) : null;
        if (!$acct) {
            return ['error' => 'No active cPanel hosting service in WHMCS has the domain "' . $host . '". Enter the main domain of a test hosting account.'];
        }
        AccountTransaction::ensureSchema();
        self::ensureSchema();
        $row = self::server((int) $acct['server_id']);
        if (!$row || empty($row->passed)) {
            return ['error' => 'Run "Test this server" for this server first: Sahdev reaches the root helper through the panel, which that test proves.'];
        }
        if (!Capsule::schema()->hasColumn(AccountTransaction::SERVERS, 'helper_passed')) {
            return ['error' => 'The columns for the root helper test could not be made in the WHMCS database.'];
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
        $version = '';
        ServerTelemetryService::$trace = [];
        try {
            $step('Find the account', true, $acct['cp_user'] . ' on ' . $server);
            $about = AccountGateway::helper($acct, 'about', [], $stop);
            $ship = self::shipped();
            $version = $about['ok'] ? (string) ($about['data']['version'] ?? '') : '';
            $same = $about['ok'] && hash_equals($ship['admin'], (string) ($about['data']['admin'] ?? '')) && hash_equals($ship['uapi'], (string) ($about['data']['uapi'] ?? ''));
            if (!$step('The root helper answers and is this release\'s', $same,
                !$about['ok'] ? self::notInstalled($about) : ($same ? 'version ' . $version : 'version ' . ($version ?: '?') . ' is installed; this release ships ' . $ship['version'] . ' with other files. '
                . ($version !== '' && version_compare($version, '1.1.0', '>=') ? 'Press "Update now" under Root helpers.' : 'Install it again under Root helpers, or copy the folder again and run install.sh.')))) {
                throw new \RuntimeException('stop');
            }
            $other = AccountGateway::helper($acct, 'procs', [], $stop, true);
            $step('Another username is refused', !$other['ok'] && $other['stage'] === 'cpanel', $other['ok'] ? 'it answered for root' : $other['error']);
            $procs = AccountGateway::helper($acct, 'procs', [], $stop);
            $step('Read the account\'s processes', $procs['ok'], $procs['ok'] ? count((array) ($procs['data']['procs'] ?? [])) . ' running' : $procs['error']);
            $logs = AccountGateway::helper($acct, 'logs', ['lines' => 5], $stop);
            $step('Read the web server\'s error lines about the account', $logs['ok'], $logs['ok'] ? count((array) ($logs['data']['lines'] ?? [])) . ' line(s)' : $logs['error']);

            $made = AccountGateway::helper($acct, 'selftest', ['step' => 'make'], $stop);
            $rel = $made['ok'] ? (string) ($made['data']['path'] ?? '') : '';
            if ($step('Put a root-owned test file in public_html', $made['ok'] && $rel !== '', $made['ok'] ? $rel . ', owner ' . (string) ($made['data']['owner'] ?? '?') : $made['error'])) {
                $home = self::home($acct, $stop);
                $full = $home . '/' . $rel;
                $was = $home !== '' ? self::ownerGet($acct, dirname($full), basename($full), $stop) : ['ok' => false, 'bytes' => null, 'to' => '', 'error' => 'the home folder is not known'];
                if ($step('Read who owns it', $was['ok'] && $was['to'] !== '', $was['ok'] ? $was['bytes'] . ' (would become ' . $was['to'] . ')' : $was['error'])) {
                    try { // an unexpected throw must not skip removing the test file
                    $fine = static function () { return ['score' => 4, 'note' => 'test answer: fine']; };
                    $kept = AccountTransaction::run($acct, ['kind' => 'owner', 'dir' => dirname($full), 'file' => basename($full), 'after' => $was['to'],
                        'label' => 'Root helper test', 'source' => 'selftest', 'by' => $by], $fine);
                    $now = self::ownerGet($acct, dirname($full), basename($full), $stop);
                    $step('Give it to the account\'s user, with the owner written down', $kept['ok'] && $now['ok'] && $now['bytes'] === $was['to'], $kept['message']);
                    $undone = $kept['ok'] ? AccountTransaction::undo((int) $kept['id'], $by) : ['ok' => false, 'message' => 'not tried: the change before it failed'];
                    $now = self::ownerGet($acct, dirname($full), basename($full), $stop);
                    $step('Undo the change on request', $undone['ok'] && $now['ok'] && $now['bytes'] === $was['bytes'], $undone['message']);
                    } catch (\RuntimeException $e) {
                        throw $e;
                    } catch (\Throwable $e) {
                        $step('Change the owner and undo it', false, 'failed unexpectedly: ' . $e->getMessage());
                    }
                }
                $clean = AccountGateway::helper($acct, 'selftest', ['step' => 'clean'], $stop);
                $step('Remove the test file', $clean['ok'], $clean['ok'] ? 'removed' : $clean['error']);
            }
        } catch (\RuntimeException $e) {
            // A step that failed says why; the steps after it are not run.
        } finally {
            $trace = (array) ServerTelemetryService::$trace;
            ServerTelemetryService::$trace = null;
        }
        Capsule::table(AccountTransaction::SERVERS)->where('server_id', (int) $acct['server_id'])
            ->update(['helper_passed' => $passed ? 1 : 0, 'helper_version' => mb_substr($version, 0, 20), 'helper_tested_at' => self::now(), 'helper_detail' => json_encode($steps)]
                // The account updates and removals go through (HelperInstaller), once the helper answered for it.
                + ($version !== '' ? ['helper_domain' => mb_substr($host, 0, 255)] : []));

        return ['passed' => $passed, 'lane' => 'c', 'steps' => $steps, 'host' => $host, 'account' => (string) $acct['cp_user'], 'server' => $server,
            'seconds' => round(microtime(true) - $start, 1), 'trace' => $trace];
    }

    /** Why "about" failed, in the words the owner needs: most often the helper is not installed on that server. */
    private static function notInstalled(array $r): string
    {
        if ($r['stage'] === 'cpanel' && preg_match('/SahdevHelper|module|not (found|exist)|failed to load|can.t locate/i', $r['error'])) {
            return 'The root helper is not installed on this server (cPanel: ' . $r['error'] . ').';
        }

        return $r['error'];
    }

    /** $full relative to the account's home folder, or '' when it is not inside it. */
    private static function relative(array $acct, string $full): string
    {
        $home = rtrim((string) ($acct['homedir'] ?? ''), '/');
        $full = rtrim($full, '/');
        if ($home === '' || strpos($full, $home . '/') !== 0 || preg_match('~(^|/)\.\.?(/|$)|[\0\r\n]~', $full) || strlen($full) > 1500) {
            return '';
        }

        return substr($full, strlen($home) + 1);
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

    private static function server(int $serverId)
    {
        try {
            return Capsule::table(AccountTransaction::SERVERS)->where('server_id', $serverId)->first();
        } catch (\Throwable $e) {
            return null;
        }
    }

    private static function now(): int
    {
        return AccountTransaction::$now !== null ? (int) AccountTransaction::$now : time();
    }
}
