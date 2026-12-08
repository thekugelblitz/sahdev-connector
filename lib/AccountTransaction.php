<?php
namespace SahdevCloud\Lib;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

use WHMCS\Database\Capsule;

/**
 * One change inside a customer's hosting account, made as a transaction:
 *
 *   1. the file is read and that copy is saved;
 *   2. the journal line is written, before anything changes, so an interruption is found and finished by the cron;
 *   3. the change is sent once and read back, byte for byte;
 *   4. the site is asked how it answers, before and after;
 *   5. a change that made the site answer worse is undone at once; any other change is kept;
 *   6. a kept change can be undone for 48 hours, then the saved copy is deleted.
 *
 * The saved copy lives in this WHMCS database (encrypted), not in the customer's account: it uses none of the
 * customer's disk space, it works when the account is full, and a broken or hacked site cannot alter it.
 * A server takes part only after it passed selfTest() ("Test this server").
 */
class AccountTransaction
{
    const TABLE = 'tblsahdevcli_account_ops';
    const SERVERS = 'tblsahdevcli_account_servers';

    /** A kept change can be undone this long; then its saved copy is deleted. */
    const UNDO_HOURS = 48;

    /** A journal line still "open" or "undoing" after this many seconds was interrupted. */
    const INTERRUPTED_AFTER = 120;

    /** An interrupted line whose server does not answer waits this long, then a person is asked. */
    const GIVE_UP_AFTER = 86400;

    /** Seconds one transaction may take in all. */
    const BUDGET_SECONDS = 60;

    /** Settings files are small; a larger file is not changed through the panel. */
    const MAX_BYTES = 262144;

    /** Tests: callable(string $url) returning [http code, body]. */
    public static $http = null;

    /** Tests: the current unix time. */
    public static $now = null;

    public static function ensureSchema(): void
    {
        try {
            $schema = Capsule::schema();
            if (!$schema->hasTable(self::TABLE)) {
                $schema->create(self::TABLE, function ($t) {
                    $t->engine = 'InnoDB';
                    $t->increments('id');
                    $t->integer('server_id')->unsigned();
                    $t->integer('service_id')->unsigned()->default(0);
                    $t->integer('client_id')->unsigned()->default(0)->index();
                    $t->string('cp_user', 64);
                    $t->string('domain', 255)->default('');
                    $t->string('kind', 24)->default('file');
                    $t->text('target')->nullable();
                    $t->string('label', 255)->default('');
                    // The copy from before the change, encrypted. Null once nothing is left to undo.
                    $t->mediumText('before_state')->nullable();
                    $t->string('before_hash', 64)->default('');
                    $t->string('after_hash', 64)->default('');
                    $t->string('status', 16)->default('open')->index();
                    $t->string('result', 255)->default('');
                    $t->integer('check_before')->nullable();
                    $t->integer('check_after')->nullable();
                    $t->text('steps')->nullable();
                    $t->string('source', 24)->default('staff');
                    $t->integer('source_id')->unsigned()->default(0);
                    $t->string('approved_by', 128)->default('');
                    $t->integer('opened_at')->unsigned()->default(0);
                    $t->integer('touched_at')->unsigned()->default(0);
                    $t->integer('undo_until')->unsigned()->default(0);
                    $t->integer('closed_at')->unsigned()->default(0);
                    $t->index(['server_id', 'cp_user']);
                });
            }
            if (!$schema->hasTable(self::SERVERS)) {
                $schema->create(self::SERVERS, function ($t) {
                    $t->engine = 'InnoDB';
                    $t->integer('server_id')->unsigned()->primary();
                    $t->boolean('passed')->default(0);
                    $t->integer('tested_at')->unsigned()->default(0);
                    $t->string('tested_by', 128)->default('');
                    $t->string('cp_user', 64)->default('');
                    $t->text('detail')->nullable();
                });
            }
        } catch (\Throwable $e) {
            // Without the tables run() and selfTest() refuse; nothing else depends on them.
        }
    }

    /** True when this server passed "Test this server". No change is made on a server that did not. */
    public static function serverReady(int $serverId): bool
    {
        try {
            $row = Capsule::table(self::SERVERS)->where('server_id', $serverId)->first();
        } catch (\Throwable $e) {
            return false;
        }

        return $row !== null && !empty($row->passed);
    }

    /**
     * Makes one change to an existing file.
     *
     * @param array         $acct   an AccountGateway row plus "homedir" (as cPanel gave it)
     * @param array         $change dir, file, after (the new bytes), label; optional: expect (sha256 of the content
     *                              the change was planned on), url (the site address to check), source, source_id, by
     * @param callable|null $probe  how the site answers, as ['score' => int, 'note' => string]; default: probe(url)
     * @return array{ok:bool,status:string,id:int,message:string,steps:array} ok only when the change was kept
     */
    public static function run(array $acct, array $change, ?callable $probe = null): array
    {
        $steps = [];
        $refuse = static function (string $message) use (&$steps) {
            return ['ok' => false, 'status' => 'refused', 'id' => 0, 'message' => $message, 'steps' => $steps];
        };
        $target = self::target($acct, $change);
        if (is_string($target)) {
            return $refuse($target);
        }
        $after = (string) ($change['after'] ?? '');
        if (strlen($after) > self::MAX_BYTES) {
            return $refuse('The new content is larger than Sahdev changes through the panel.');
        }
        $source = (string) ($change['source'] ?? 'staff');
        if ($source !== 'selftest' && !self::serverReady((int) $acct['server_id'])) {
            return $refuse('This server has not passed "Test this server" yet, so nothing was changed.');
        }
        if ($probe === null) {
            $url = (string) ($target['url'] ?? '');
            if ($url === '') {
                return $refuse('This change cannot be checked from outside, so it is not made automatically.');
            }
            $probe = static function () use ($url) { return self::probe($url); };
        }
        $lock = 'account-op:' . (int) $acct['server_id'] . ':' . $acct['cp_user'];
        if (!DiagnosticLock::acquire($lock, true)) {
            return $refuse('Another change on this account is running.');
        }
        try {
            $unfinished = Capsule::table(self::TABLE)->where('server_id', (int) $acct['server_id'])->where('cp_user', (string) $acct['cp_user'])
                ->whereIn('status', ['open', 'undoing'])->first();
            if ($unfinished) {
                return $refuse('An earlier change on this account is not finished yet (number ' . (int) $unfinished->id . ').');
            }
            // A file a person must still look at is not changed again (the server test's own file is exempt).
            foreach (Capsule::table(self::TABLE)->where('server_id', (int) $acct['server_id'])->where('cp_user', (string) $acct['cp_user'])->where('status', 'stuck')->get() as $stuck) {
                $held = (array) json_decode((string) $stuck->target, true);
                if ($source !== 'selftest' && ($held['dir'] ?? '') === $target['dir'] && ($held['file'] ?? '') === $target['file']) {
                    return $refuse('An earlier change to this file needs a person first (number ' . (int) $stuck->id . ').');
                }
            }
            $stop = microtime(true) + self::BUDGET_SECONDS;
            $before = AccountGateway::fileGet($acct, $target['dir'], $target['file'], $stop);
            if (!$before['ok']) {
                return $refuse('The file could not be read, so nothing was changed: ' . $before['error']);
            }
            if (strlen($before['bytes']) > self::MAX_BYTES) {
                return $refuse('The file is larger than Sahdev changes through the panel.');
            }
            self::step($steps, 'Read the file and saved a copy', true, strlen($before['bytes']) . ' bytes');
            $expect = (string) ($change['expect'] ?? '');
            if ($expect !== '' && !hash_equals($expect, hash('sha256', $before['bytes']))) {
                return $refuse('The file changed since Sahdev looked at it. Nothing was changed; look again first.');
            }
            if ($before['bytes'] === $after) {
                return $refuse('The file already has this content. Nothing was changed.');
            }
            $was = self::reading($probe);
            self::step($steps, 'Asked the site how it answers now', true, $was['note']);

            // The journal line comes before the change.
            $now = self::now();
            $id = (int) Capsule::table(self::TABLE)->insertGetId([
                'server_id' => (int) $acct['server_id'], 'service_id' => (int) ($acct['service_id'] ?? 0), 'client_id' => (int) ($acct['client_id'] ?? 0),
                'cp_user' => (string) $acct['cp_user'], 'domain' => (string) ($acct['domain'] ?? ''), 'kind' => 'file', 'target' => json_encode($target),
                'label' => mb_strimwidth((string) ($change['label'] ?? 'Change ' . $target['file']), 0, 250, '…'),
                'before_state' => self::seal($before['bytes']), 'before_hash' => hash('sha256', $before['bytes']), 'after_hash' => hash('sha256', $after),
                'status' => 'open', 'check_before' => $was['score'], 'steps' => json_encode($steps), 'source' => $source,
                'source_id' => (int) ($change['source_id'] ?? 0), 'approved_by' => mb_strimwidth((string) ($change['by'] ?? ''), 0, 120, '…'),
                'opened_at' => $now, 'touched_at' => $now,
            ]);
            if ($id <= 0) {
                return $refuse('The journal line could not be written, so nothing was changed.');
            }

            $sent = AccountGateway::filePut($acct, $target['dir'], $target['file'], $after, $stop);
            $seen = AccountGateway::fileGet($acct, $target['dir'], $target['file'], $stop);
            if ($seen['ok'] && $seen['bytes'] === $before['bytes']) {
                self::step($steps, 'Sent the change', false, $sent['error']);

                return self::close($id, 'failed', rtrim('The server did not take the change, and the file is as it was. ' . $sent['error']), $steps);
            }
            if (!$seen['ok'] || $seen['bytes'] !== $after) {
                self::step($steps, 'Sent the change and read it back', false, $seen['ok'] ? self::difference($after, $seen['bytes']) : $seen['error']);

                return self::putBack($id, $acct, $target, $before['bytes'], 'failed', 'The change did not arrive as sent, so the original was put back.', $steps, $stop);
            }
            self::step($steps, 'Sent the change and read it back', true, 'identical, ' . strlen($after) . ' bytes');

            $is = self::reading($probe);
            self::step($steps, 'Asked the site how it answers after the change', $is['score'] >= $was['score'], $is['note']);
            if ($is['score'] < $was['score']) {
                return self::putBack($id, $acct, $target, $before['bytes'], 'undone',
                    'The site answered worse after the change (' . $was['note'] . ' before, ' . $is['note'] . ' after), so the change was undone.', $steps, $stop, ['check_after' => $is['score']]);
            }

            return self::close($id, 'kept', 'Changed and checked. It can be undone for ' . self::UNDO_HOURS . ' hours.', $steps, ['check_after' => $is['score']]);
        } finally {
            DiagnosticLock::release($lock);
        }
    }

    /**
     * Undoes a kept change, while its 48 hours last and only when the file is still as Sahdev left it.
     *
     * @return array{ok:bool,status:string,id:int,message:string,steps:array} ok when the file is as it was before
     */
    public static function undo(int $id, string $by): array
    {
        $no = static function (string $message, string $status = 'refused') use ($id) {
            return ['ok' => false, 'status' => $status, 'id' => $id, 'message' => $message, 'steps' => []];
        };
        $row = Capsule::table(self::TABLE)->where('id', $id)->first();
        if (!$row || $row->status !== 'kept') {
            return $no($row ? 'This change cannot be undone: it is ' . $row->status . '.' : 'There is no such change.');
        }
        $copy = self::unseal($row->before_state);
        if (self::now() >= (int) $row->undo_until || $copy === null) {
            return $no('The ' . self::UNDO_HOURS . ' hours for undo are over, and the saved copy is deleted.');
        }
        $acct = self::account($row);
        $target = json_decode((string) $row->target, true);
        if (!$acct || !is_array($target)) {
            return $no('The hosting service of this change is no longer active on the same server.');
        }
        $lock = 'account-op:' . (int) $row->server_id . ':' . $row->cp_user;
        if (!DiagnosticLock::acquire($lock, true)) {
            return $no('Another change on this account is running.');
        }
        try {
            $stop = microtime(true) + self::BUDGET_SECONDS;
            $seen = AccountGateway::fileGet($acct, $target['dir'], $target['file'], $stop);
            if (!$seen['ok']) {
                return $no('The file could not be read, so nothing was undone: ' . $seen['error']);
            }
            if (!hash_equals((string) $row->after_hash, hash('sha256', $seen['bytes']))) {
                return $no('The file was changed again after Sahdev\'s change. An undo would overwrite that newer work, so nothing was done.');
            }
            $steps = (array) json_decode((string) $row->steps, true);
            self::step($steps, 'Undo asked by ' . $by, true, 'the file is still as Sahdev left it');
            Capsule::table(self::TABLE)->where('id', $id)->update(['status' => 'undoing', 'touched_at' => self::now(), 'steps' => json_encode($steps)]);

            $out = self::putBack($id, $acct, $target, $copy, 'undone', 'Undone: the file is as it was before the change.', $steps, $stop);
            $out['ok'] = $out['status'] === 'undone';

            return $out;
        } finally {
            DiagnosticLock::release($lock);
        }
    }

    /** Cron: closes undo after 48 hours (the saved copy is deleted) and finishes journal lines that were interrupted. */
    public static function cron(): void
    {
        if (!Capsule::schema()->hasTable(self::TABLE)) {
            return;
        }
        $now = self::now();
        Capsule::table(self::TABLE)->where('status', 'kept')->where('undo_until', '<=', $now)
            ->update(['status' => 'closed', 'before_state' => null, 'closed_at' => $now, 'touched_at' => $now]);
        $rows = Capsule::table(self::TABLE)->whereIn('status', ['open', 'undoing'])->where('touched_at', '<', $now - self::INTERRUPTED_AFTER)
            ->orderBy('id')->limit(5)->get();
        foreach ($rows as $row) {
            try {
                self::finish($row);
            } catch (\Throwable $e) {
                ModuleLogger::warning('AccountTransaction', 'Change ' . (int) $row->id . ' could not be finished: ' . $e->getMessage(), null);
            }
        }
    }

    /**
     * "Test this server": proves, on a test hosting account, that Sahdev can write a file exactly, change it with a
     * saved copy, undo it on request, undo by itself a change that makes things worse, and refuse to overwrite a file
     * that changed in between. Only Sahdev's own test file in the account's home folder is touched.
     *
     * @return array error, or passed, steps (name, ok, note), host, account, server, seconds, trace
     */
    public static function selfTest(string $domain, string $by): array
    {
        $host = preg_replace('/^www\./', '', strtolower(trim($domain)));
        $acct = $host !== '' ? AccountGateway::byDomain($host) : null;
        if (!$acct) {
            return ['error' => 'No active cPanel hosting service in WHMCS has the domain "' . $host . '". Enter the main domain of a test hosting account.'];
        }
        self::ensureSchema();
        if (!Capsule::schema()->hasTable(self::TABLE) || !Capsule::schema()->hasTable(self::SERVERS)) {
            return ['error' => 'The tables for account changes could not be created in the WHMCS database.'];
        }
        $steps = [];
        $passed = true;
        $step = static function (string $name, bool $ok, string $note = '') use (&$steps, &$passed) {
            $steps[] = ['name' => $name, 'ok' => $ok, 'note' => $note];
            $passed = $passed && $ok;

            return $ok;
        };
        $start = microtime(true);
        $file = AccountGateway::SELFTEST_FILE;
        ServerTelemetryService::$trace = [];
        try {
            $stop = $start + 100;
            $info = AccountGateway::uapi($acct, 'DomainInfo', 'single_domain_data', ['domain' => $host], $stop);
            $home = $info['ok'] && is_array($info['data']) ? rtrim((string) ($info['data']['homedir'] ?? ''), '/') : '';
            $own = $info['ok'] && is_array($info['data']) && strcasecmp((string) ($info['data']['user'] ?? $acct['cp_user']), (string) $acct['cp_user']) === 0;
            if ($step('Find the account on the server', $own && $home !== '' && $home[0] === '/', $info['ok'] ? ($own ? 'cPanel account ' . $acct['cp_user'] : 'the answer is for another account') : $info['error'])) {
                $acct['homedir'] = $home;
                // Bytes a careless path would change: both line endings, a UTF-8 letter, bytes that are not UTF-8, no last newline.
                $a = "Sahdev server test file. Safe to delete.\r\nsecond line caf\xC3\xA9 \xE9\xFF\n\tlast line without a newline";
                $b = $a . "\nchanged by the test";
                $change = ['dir' => $home, 'file' => $file, 'after' => $b, 'label' => 'Server test', 'source' => 'selftest', 'by' => $by];
                $same = static function () { return ['score' => 4, 'note' => 'test answer: fine']; };
                $content = static function () use ($acct, $home, $file, $stop) { return AccountGateway::fileGet($acct, $home, $file, $stop); };

                $put = AccountGateway::filePut($acct, $home, $file, $a, $stop);
                $got = $content();
                $exact = $put['ok'] && $got['ok'] && $got['bytes'] === $a;
                if ($step('Write a test file and read it back, byte for byte', $exact, $exact ? strlen($a) . ' bytes, identical' : ($put['ok'] ? ($got['ok'] ? self::difference($a, $got['bytes']) : $got['error']) : $put['error']))) {
                    $kept = self::run($acct, $change, $same);
                    $got = $content();
                    $step('Change the file with a saved copy', $kept['ok'] && $got['ok'] && $got['bytes'] === $b, $kept['message']);

                    $undone = $kept['ok'] ? self::undo((int) $kept['id'], $by) : ['ok' => false, 'message' => 'not tried: the change before it failed'];
                    $got = $content();
                    $step('Undo the change on request', $undone['ok'] && $got['ok'] && $got['bytes'] === $a, $undone['message']);

                    $turn = 0;
                    $worse = static function () use (&$turn) { return $turn++ === 0 ? ['score' => 4, 'note' => 'test answer: fine'] : ['score' => 1, 'note' => 'test answer: error']; };
                    $auto = self::run($acct, $change, $worse);
                    $got = $content();
                    $step('A change that makes the site answer worse is undone by itself', $auto['status'] === 'undone' && $got['ok'] && $got['bytes'] === $a, $auto['message']);

                    $stale = self::run($acct, $change + ['expect' => hash('sha256', 'what the file held earlier')], $same);
                    $got = $content();
                    $step('A file that changed in between is not overwritten', $stale['status'] === 'refused' && $got['ok'] && $got['bytes'] === $a, $stale['message']);
                }
                $gone = AccountGateway::change($acct, 'Fileman', 'delete_file', ['path' => $home . '/' . $file], $stop);
                $steps[] = ['name' => 'Remove the test file', 'ok' => true, 'note' => $gone['ok'] ? 'removed'
                    : 'This server cannot delete through the panel, so one small file stays: ' . $home . '/' . $file . ' (safe to delete). ' . $gone['error']];
            }
            $now = self::now();
            $row = ['passed' => $passed ? 1 : 0, 'tested_at' => $now, 'tested_by' => mb_strimwidth($by, 0, 120, '…'), 'cp_user' => (string) $acct['cp_user'], 'detail' => json_encode($steps)];
            if (Capsule::table(self::SERVERS)->where('server_id', (int) $acct['server_id'])->first()) {
                Capsule::table(self::SERVERS)->where('server_id', (int) $acct['server_id'])->update($row);
            } else {
                Capsule::table(self::SERVERS)->insert($row + ['server_id' => (int) $acct['server_id']]);
            }

            return ['passed' => $passed, 'steps' => $steps, 'host' => $host, 'account' => (string) $acct['cp_user'],
                'server' => trim((string) (($acct['hostname'] ?? '') ?: ($acct['ipaddress'] ?? ''))),
                'seconds' => round(microtime(true) - $start, 1), 'trace' => (array) ServerTelemetryService::$trace];
        } finally {
            ServerTelemetryService::$trace = null;
        }
    }

    /**
     * How a site answers, as a score a later reading is compared with: 0 no answer, 1 a server error (5xx),
     * 2 refused or not found (4xx), 3 a page that shows a known error text, 4 a page.
     *
     * @return array{score:int,note:string}
     */
    public static function probe(string $url): array
    {
        if (self::$http) {
            list($code, $body) = call_user_func(self::$http, $url);
        } else {
            $body = '';
            $ch = curl_init($url);
            curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
            curl_setopt($ch, CURLOPT_MAXREDIRS, 5);
            if (defined('CURLOPT_PROTOCOLS') && defined('CURLPROTO_HTTP')) {
                curl_setopt($ch, CURLOPT_PROTOCOLS, CURLPROTO_HTTP | CURLPROTO_HTTPS);
                curl_setopt($ch, CURLOPT_REDIR_PROTOCOLS, CURLPROTO_HTTP | CURLPROTO_HTTPS);
            }
            curl_setopt($ch, CURLOPT_TIMEOUT, 10);
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 4);
            // A site with a broken certificate must still be readable: the certificate is another look's subject.
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
            curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 0);
            curl_setopt($ch, CURLOPT_USERAGENT, 'Sahdev-ChangeCheck/1.0');
            curl_setopt($ch, CURLOPT_WRITEFUNCTION, static function ($ch, $chunk) use (&$body) {
                if (strlen($body) < 65536) {
                    $body .= $chunk;
                }

                return strlen($chunk);
            });
            curl_exec($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
        }
        $code = (int) $code;
        if ($code <= 0) {
            return ['score' => 0, 'note' => 'no answer'];
        }
        if ($code >= 500) {
            return ['score' => 1, 'note' => 'error ' . $code];
        }
        if ($code >= 400) {
            return ['score' => 2, 'note' => 'answer ' . $code];
        }
        $broken = preg_match('/Fatal error|Parse error|Error establishing a database connection|There has been a critical error on this website|Internal Server Error|Service Unavailable/i', (string) $body) === 1;

        return ['score' => $broken ? 3 : 4, 'note' => $broken ? 'a page that shows an error' : 'a page (' . $code . ')'];
    }

    /** The staff view: the servers that were tested. */
    public static function servers(): array
    {
        try {
            if (!Capsule::schema()->hasTable(self::SERVERS)) {
                return [];
            }
            $names = [];
            foreach (Capsule::table('tblservers')->get(['id', 'name', 'hostname']) as $s) {
                $names[(int) $s->id] = (string) (($s->name ?? '') ?: ($s->hostname ?? ''));
            }
            $out = [];
            foreach (Capsule::table(self::SERVERS)->orderBy('server_id')->get() as $row) {
                $out[] = ['server' => $names[(int) $row->server_id] ?? ('server ' . (int) $row->server_id), 'passed' => !empty($row->passed),
                    'tested_at' => (int) $row->tested_at, 'tested_by' => (string) $row->tested_by, 'account' => (string) $row->cp_user];
            }

            return $out;
        } catch (\Throwable $e) {
            return [];
        }
    }

    /** The folder and file of a change, or the reason it is refused. Only an existing path inside the account's home folder is accepted. */
    private static function target(array $acct, array $change)
    {
        $home = rtrim((string) ($acct['homedir'] ?? ''), '/');
        $dir = rtrim((string) ($change['dir'] ?? ''), '/');
        $file = (string) ($change['file'] ?? '');
        if ($home === '' || $home[0] !== '/' || empty($acct['server_id']) || empty($acct['cp_user'])) {
            return 'The account of this change is not known.';
        }
        if ($file === '' || $file === '.' || $file === '..' || strpbrk($file, "/\\\0") !== false || strlen($file) > 255) {
            return 'This file name is not accepted.';
        }
        if (strpos($dir . '/', $home . '/') !== 0 || preg_match('~(^|/)\.\.?(/|$)|[\0\r\n]~', $dir) || strlen($dir) > 1024) {
            return 'This folder is not inside the account\'s home folder.';
        }
        $url = (string) ($change['url'] ?? '');
        if ($url !== '' && !preg_match('~^https?://[a-z0-9.-]+(:\d+)?(/[^\s]*)?$~i', $url)) {
            return 'The address to check is not a web address.';
        }

        return ['dir' => $dir, 'file' => $file, 'url' => $url];
    }

    /** Puts the saved copy back and reads it back; when that does not work, a person must look, and the copy is kept. */
    private static function putBack(int $id, array $acct, array $target, string $copy, string $status, string $message, array $steps, float $stop, array $more = []): array
    {
        $sent = AccountGateway::filePut($acct, $target['dir'], $target['file'], $copy, $stop);
        $seen = AccountGateway::fileGet($acct, $target['dir'], $target['file'], $stop);
        $back = $seen['ok'] && $seen['bytes'] === $copy;
        self::step($steps, 'Put the saved copy back and read it back', $back, $back ? 'identical, ' . strlen($copy) . ' bytes' : ($sent['ok'] ? ($seen['ok'] ? self::difference($copy, $seen['bytes']) : $seen['error']) : $sent['error']));
        if ($back) {
            return self::close($id, $status, $message, $steps, $more);
        }

        return self::close($id, 'stuck', $message . ' But the original could NOT be put back, so a person must look at this file. The saved copy is kept.', $steps, $more);
    }

    private static function close(int $id, string $status, string $message, array $steps, array $more = []): array
    {
        $now = self::now();
        $row = ['status' => $status, 'result' => mb_strimwidth($message, 0, 250, '…'), 'steps' => json_encode($steps), 'touched_at' => $now] + $more;
        if ($status === 'kept') {
            $row['undo_until'] = $now + self::UNDO_HOURS * 3600;
        } elseif ($status !== 'stuck') {
            // Nothing is left to undo: the saved copy goes now.
            $row['before_state'] = null;
            $row['closed_at'] = $now;
        }
        Capsule::table(self::TABLE)->where('id', $id)->update($row);
        if ($status === 'stuck') {
            // shortcut: a log line only; a staff alert comes with the first changes customers can ask for.
            ModuleLogger::error('AccountTransaction', 'Change ' . $id . ' needs a person: ' . $message);
        }

        return ['ok' => $status === 'kept', 'status' => $status, 'id' => $id, 'message' => $message, 'steps' => $steps];
    }

    /** Finishes a journal line that was interrupted (the request died, or the database write after the change failed). */
    private static function finish($row): void
    {
        $id = (int) $row->id;
        $steps = (array) json_decode((string) $row->steps, true);
        $acct = self::account($row);
        $target = json_decode((string) $row->target, true);
        if (!$acct || !is_array($target)) {
            self::step($steps, 'Finish after an interruption', false, 'the hosting service is no longer active on the same server');
            self::close($id, 'failed', 'The hosting service ended before this change was finished. Nothing more was done.', $steps);

            return;
        }
        $lock = 'account-op:' . (int) $row->server_id . ':' . $row->cp_user;
        if (!DiagnosticLock::acquire($lock, true)) {
            return;
        }
        try {
            $stop = microtime(true) + self::BUDGET_SECONDS;
            $seen = AccountGateway::fileGet($acct, $target['dir'], $target['file'], $stop);
            if (!$seen['ok'] && $seen['stage'] === 'whm' && self::now() - (int) $row->touched_at < self::GIVE_UP_AFTER) {
                return; // the server does not answer: the next run tries again
            }
            $hash = $seen['ok'] ? hash('sha256', $seen['bytes']) : '';
            $undoing = $row->status === 'undoing';
            if ($hash !== '' && hash_equals((string) $row->before_hash, $hash)) {
                self::step($steps, 'Finish after an interruption', true, 'the file is as it was before the change');
                self::close($id, $undoing ? 'undone' : 'failed', $undoing ? 'Undone: the file is as it was before the change.' : 'The change was interrupted before it reached the server. Nothing was changed.', $steps);
            } elseif ($hash !== '' && hash_equals((string) $row->after_hash, $hash) && $undoing) {
                self::step($steps, 'Finish after an interruption', true, 'the undo did not reach the server; the change is still in place');
                Capsule::table(self::TABLE)->where('id', $id)->update(['status' => 'kept', 'steps' => json_encode($steps), 'touched_at' => self::now()]);
            } elseif ($hash !== '' && hash_equals((string) $row->after_hash, $hash)) {
                // The change is in place but was never checked.
                $copy = self::unseal($row->before_state);
                $url = (string) ($target['url'] ?? '');
                $is = $url !== '' ? self::probe($url) : null;
                if ($is !== null && $is['score'] >= (int) $row->check_before) {
                    self::step($steps, 'Finish after an interruption', true, 'the change is in place and the site answers: ' . $is['note']);
                    self::close($id, 'kept', 'Changed and checked after an interruption. It can be undone for ' . self::UNDO_HOURS . ' hours.', $steps, ['check_after' => $is['score']]);
                } elseif ($copy !== null) {
                    self::step($steps, 'Finish after an interruption', true, $is === null ? 'the change could not be checked' : 'the site answers worse: ' . $is['note']);
                    self::putBack($id, $acct, $target, $copy, 'undone', 'The change was interrupted and could not be confirmed as good, so it was undone.', $steps, $stop);
                } else {
                    self::close($id, 'stuck', 'The change is in place, unchecked, and its saved copy is missing. A person must look at this file.', $steps);
                }
            } else {
                self::step($steps, 'Finish after an interruption', false, $seen['ok'] ? 'the file is in neither the old nor the new state' : $seen['error']);
                self::close($id, 'stuck', 'After an interruption the file is in neither the old nor the new state, so Sahdev did not touch it. A person must look at this file. The saved copy is kept.', $steps);
            }
        } finally {
            DiagnosticLock::release($lock);
        }
    }

    /** The account of a journal line, only while its service is still the same cPanel user on the same server. */
    private static function account($row): ?array
    {
        $acct = AccountGateway::byService((int) $row->service_id);

        return $acct && (int) $acct['server_id'] === (int) $row->server_id && (string) $acct['cp_user'] === (string) $row->cp_user ? $acct : null;
    }

    private static function reading(callable $probe): array
    {
        $r = (array) call_user_func($probe);

        return ['score' => (int) ($r['score'] ?? 0), 'note' => (string) ($r['note'] ?? '')];
    }

    private static function step(array &$steps, string $name, bool $ok, string $note = ''): void
    {
        $steps[] = ['at' => self::now(), 'name' => $name, 'ok' => $ok, 'note' => mb_strimwidth($note, 0, 300, '…')];
    }

    /** Where two byte strings part, in numbers only: file content never goes into a journal line or a page. */
    private static function difference(string $sent, string $got): string
    {
        $n = min(strlen($sent), strlen($got));
        $i = 0;
        while ($i < $n && $sent[$i] === $got[$i]) {
            $i++;
        }

        return 'sent ' . strlen($sent) . ' bytes, read back ' . strlen($got) . ' bytes, first difference at byte ' . $i
            . ($i < strlen($sent) ? ' (sent 0x' . bin2hex($sent[$i]) . ($i < strlen($got) ? ', got 0x' . bin2hex($got[$i]) : ', got nothing') . ')' : '');
    }

    private static function seal(string $bytes): string
    {
        return function_exists('encrypt') ? 'e:' . encrypt(base64_encode($bytes)) : 'p:' . base64_encode($bytes);
    }

    private static function unseal($sealed): ?string
    {
        $kind = substr((string) $sealed, 0, 2);
        if ($kind === 'e:' && function_exists('decrypt')) {
            $text = (string) decrypt(substr((string) $sealed, 2));
        } elseif ($kind === 'p:') {
            $text = substr((string) $sealed, 2);
        } else {
            return null;
        }
        $bytes = base64_decode($text, true); // an empty file is a valid copy

        return $bytes === false ? null : $bytes;
    }

    private static function now(): int
    {
        return self::$now !== null ? (int) self::$now : time();
    }
}
