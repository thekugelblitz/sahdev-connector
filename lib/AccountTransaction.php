<?php
namespace SahdevCloud\Lib;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

use WHMCS\Database\Capsule;
require_once __DIR__ . '/StaffStats.php';
require_once __DIR__ . '/ChangeHistory.php';

/**
 * One change inside a customer's hosting account, made as a transaction:
 *
 *   1. the file is read and that copy is saved;
 *   2. the journal line is written, before anything changes, so an interruption is found and finished by the cron;
 *   3. the change is sent once and read back, byte for byte;
 *   4. the site is asked how it answers, before and after;
 *   5. a change that made the site answer worse is undone at once; any other change is kept;
 *   6. the site is asked once more a few minutes later (cron), and the change is undone if it answers worse then;
 *   7. a kept change can be undone for 48 hours, then the saved copy is deleted.
 *
 * The saved copy lives in this WHMCS database (encrypted), not in the customer's account: it uses none of the
 * customer's disk space, it works when the account is full, and a broken or hacked site cannot alter it.
 * A server takes part only after it passed selfTest() ("Test this server").
 *
 * What changes is a file (kind "file") or one setting whose value is a short text (kinds "php_version", "php_ini",
 * "https", "node_app", see AccountGateway::settingGet). Both go through the same steps: the "copy" of a setting is its
 * old value.
 *
 * act() takes the actions that have no state to put back (ONE_WAY: restart a Node.js app, install its packages, run
 * the free certificate check, repair a database). They get the same journal line, lock and site check, but no undo:
 * an action after which the site answers worse goes to a person.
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

    /** The web server takes a new PHP version or setting a few seconds after cPanel accepted it. */
    const SETTLE_SECONDS = 6;

    /** A worse answer is asked for a second time after this many seconds before a change is undone for it. */
    const SECOND_LOOK_SECONDS = 4;

    /** The cron asks a kept change's site once more this many seconds after the change. */
    const RECHECK_AFTER = 300;

    /** What each journal status means, in the words staff and customers read. */
    const STATUSES = [
        'open' => 'In progress', 'kept' => 'Changed', 'undone' => 'Undone', 'failed' => 'Not changed', 'stuck' => 'Needs a person',
        'undoing' => 'Undo in progress', 'closed' => 'Changed, undo closed', 'done' => 'Done (cannot be undone)',
    ];

    /** The kinds act() takes: nothing can be put back after them. */
    const ONE_WAY = ['node_restart', 'node_deps', 'autossl', 'db_repair', 'proc_stop', 'db_password'];

    /** One-way kinds cPanel only starts: their result shows later, so no before-and-after verdict is made at once. */
    const STARTED = ['node_deps', 'autossl'];

    /** Tests: callable(string $url) returning [http code, body]. */
    public static $http = null;

    /** Tests: the current unix time. With it set, pause() does not wait. */
    public static $now = null;

    /** Seconds pause() was asked to wait (tests read it). */
    public static $paused = 0;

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
                    $t->integer('recheck_at')->unsigned()->default(0);
                    $t->string('lane', 1)->default('a');
                    $t->boolean('one_way')->default(0);
                    $t->string('via', 24)->default('');
                    $t->string('undone_by', 128)->default('');
                    // 6.9.58: the changed version, encrypted, for Redo; deleted with the saved copy when the undo hours end.
                    $t->mediumText('after_state')->nullable();
                    $t->integer('redo_of')->unsigned()->default(0);
                    $t->index(['server_id', 'cp_user']);
                });
            } else {
                $added = [
                    // 6.9.44: where the change was asked (fix_chat, app, cloud, client_chat, ticket, client_area) and who undid it.
                    'via' => function ($t) { $t->string('via', 24)->default(''); },
                    'undone_by' => function ($t) { $t->string('undone_by', 128)->default(''); },
                    // 6.9.28: when the cron asks the site of a kept change once more (0: not, or done).
                    'recheck_at' => function ($t) { $t->integer('recheck_at')->unsigned()->default(0); },
                    // 6.9.36: which way in made the change (a: the panel), and whether it can be undone at all.
                    'lane' => function ($t) { $t->string('lane', 1)->default('a'); },
                    'one_way' => function ($t) { $t->boolean('one_way')->default(0); },
                    // 6.9.58: Redo.
                    'after_state' => function ($t) { $t->mediumText('after_state')->nullable(); },
                    'redo_of' => function ($t) { $t->integer('redo_of')->unsigned()->default(0); },
                ];
                foreach ($added as $column => $add) {
                    if (!$schema->hasColumn(self::TABLE, $column)) {
                        $schema->table(self::TABLE, $add);
                    }
                }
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
     * Makes one change: new content for an existing file, or a new value for one setting.
     *
     * @param array         $acct   an AccountGateway row plus "homedir" (as cPanel gave it)
     * @param array         $change after (the new bytes, or the new value), label, and what to change: dir and file;
     *                              or kind "php_version" with vhost; "php_ini" with vhost and directive; "https" with
     *                              domain and domains. Optional: expect (sha256 of the state the change was planned
     *                              on), url (the site address to check), source, source_id, by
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
        if (in_array($target['kind'], self::ONE_WAY, true)) {
            return $refuse('This action cannot be undone, so it is not made as a change with undo.');
        }
        $it = self::noun($target);
        $isFile = $it === 'file';
        $after = (string) ($change['after'] ?? '');
        if ($isFile ? strlen($after) > self::MAX_BYTES : !AccountGateway::settingAccepts($target, $after)) {
            return $refuse($isFile ? 'The new content is larger than Sahdev changes through the panel.' : 'This is not a value Sahdev sets for this setting.');
        }
        $source = (string) ($change['source'] ?? 'staff');
        if ($source !== 'selftest' && !self::serverReady((int) $acct['server_id'])) {
            return $refuse('This server has not passed "Test this server" yet, so nothing was changed.');
        }
        if ($target['kind'] === 'mode' && $source !== 'selftest' && !AccountShell::ready((int) $acct['server_id'])) {
            return $refuse('This server has not passed "Test the customer\'s shell" yet, so nothing was changed.');
        }
        if ($target['kind'] === 'owner' && $source !== 'selftest' && !AccountHelper::ready((int) $acct['server_id'])) {
            return $refuse(AccountHelper::disabled() . ' Nothing was changed.');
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
        self::unhurried();
        try {
            $unfinished = Capsule::table(self::TABLE)->where('server_id', (int) $acct['server_id'])->where('cp_user', (string) $acct['cp_user'])
                ->whereIn('status', ['open', 'undoing'])->first();
            if ($unfinished) {
                return $refuse('An earlier change on this account is not finished yet (number ' . (int) $unfinished->id . ').');
            }
            // What a person must still look at is not changed again (the server test's own file is exempt).
            foreach (Capsule::table(self::TABLE)->where('server_id', (int) $acct['server_id'])->where('cp_user', (string) $acct['cp_user'])->where('status', 'stuck')->get() as $stuck) {
                $held = self::targetOf($stuck);
                if ($source !== 'selftest' && $held && self::key($held) === self::key($target)) {
                    return $refuse('An earlier change to this ' . $it . ' needs a person first (number ' . (int) $stuck->id . ').');
                }
            }
            $stop = microtime(true) + self::BUDGET_SECONDS;
            $before = self::read($acct, $target, $stop);
            if (!$before['ok']) {
                return $refuse('The ' . $it . ' could not be read, so nothing was changed: ' . $before['error']);
            }
            if ($isFile ? strlen($before['bytes']) > self::MAX_BYTES : !AccountGateway::settingAccepts($target, $before['bytes'])) {
                return $refuse($isFile ? 'The file is larger than Sahdev changes through the panel.' : 'The setting has a value Sahdev could not put back, so nothing was changed.');
            }
            self::step($steps, $isFile ? 'Read the file and saved a copy' : 'Read the setting and saved its value', true, self::size($target, $before['bytes']));
            $expect = (string) ($change['expect'] ?? '');
            if ($expect !== '' && !hash_equals($expect, hash('sha256', $before['bytes']))) {
                return $refuse('The ' . $it . ' changed since Sahdev looked at it. Nothing was changed; look again first.');
            }
            if ($before['bytes'] === $after) {
                return $refuse($isFile ? 'The file already has this content. Nothing was changed.' : 'The setting already has this value. Nothing was changed.');
            }
            $was = self::reading($probe);
            self::step($steps, 'Asked the site how it answers now', true, $was['note']);

            // The journal line comes before the change.
            $now = self::now();
            $id = (int) Capsule::table(self::TABLE)->insertGetId([
                'server_id' => (int) $acct['server_id'], 'service_id' => (int) ($acct['service_id'] ?? 0), 'client_id' => (int) ($acct['client_id'] ?? 0),
                'cp_user' => (string) $acct['cp_user'], 'domain' => (string) ($acct['domain'] ?? ''), 'kind' => $target['kind'], 'target' => json_encode($target),
                'label' => mb_strimwidth((string) ($change['label'] ?? 'Change ' . ($isFile ? $target['file'] : 'a setting')), 0, 250, '…'),
                'before_state' => self::seal($before['bytes']), 'before_hash' => hash('sha256', $before['bytes']), 'after_hash' => hash('sha256', $after),
                'status' => 'open', 'check_before' => $was['score'], 'steps' => json_encode($steps), 'source' => $source,
                'source_id' => (int) ($change['source_id'] ?? 0), 'approved_by' => mb_strimwidth((string) ($change['by'] ?? ''), 0, 120, '…'), 'via' => substr((string) ($change['via'] ?? ''), 0, 24),
                'opened_at' => $now, 'touched_at' => $now, 'lane' => self::lane($target),
            ] + (self::has('after_state') ? ['after_state' => self::seal($after), 'redo_of' => (int) ($change['redo_of'] ?? 0)] : []));
            if ($id <= 0) {
                return $refuse('The journal line could not be written, so nothing was changed.');
            }

            $sent = self::write($acct, $target, $after, $stop);
            $seen = self::read($acct, $target, $stop);
            if ($seen['ok'] && $seen['bytes'] === $before['bytes']) {
                self::step($steps, 'Sent the change', false, $sent['error']);

                return self::close($id, 'failed', rtrim('The server did not take the change, and the ' . $it . ' is as it was. ' . $sent['error']), $steps);
            }
            if (!$seen['ok'] || $seen['bytes'] !== $after) {
                self::step($steps, 'Sent the change and read it back', false, $seen['ok'] ? self::mismatch($target, $after, $seen['bytes']) : $seen['error']);

                return self::putBack($id, $acct, $target, $before['bytes'], 'failed', 'The change did not arrive as sent, so the original was put back.', $steps, $stop);
            }
            self::step($steps, 'Sent the change and read it back', true, $isFile ? 'identical, ' . strlen($after) . ' bytes' : 'now ' . $after);

            if (!$isFile && !in_array($target['kind'], ['mode', 'owner'], true)) {
                self::pause(self::SETTLE_SECONDS);
            }
            $is = self::reading($probe);
            if ($is['score'] < $was['score']) {
                // One bad answer can be the web server restarting: only a second one undoes the change.
                self::step($steps, 'Asked the site how it answers after the change', false, $is['note'] . '; asking once more');
                self::pause(self::SECOND_LOOK_SECONDS);
                $is = self::reading($probe);
            }
            self::step($steps, 'Asked the site how it answers after the change', $is['score'] >= $was['score'], $is['note']);
            if ($is['score'] < $was['score']) {
                return self::putBack($id, $acct, $target, $before['bytes'], 'undone',
                    'The site answered worse after the change (' . $was['note'] . ' before, ' . $is['note'] . ' after), so the change was undone.', $steps, $stop, ['check_after' => $is['score']]);
            }

            return self::close($id, 'kept', 'Changed and checked. It can be undone for ' . self::UNDO_HOURS . ' hours.', $steps,
                ['check_after' => $is['score'], 'recheck_at' => $target['url'] !== '' && $source !== 'selftest' ? self::now() + self::RECHECK_AFTER : 0]);
        } finally {
            DiagnosticLock::release($lock);
            if ($target['kind'] === 'mode') {
                AccountShell::closeAll(); // lane B: the key comes out of the account now
            }
        }
    }

    /**
     * Takes one action that cannot be undone (ONE_WAY), with the same journal line, lock and site check as run().
     * An action cPanel only starts (STARTED) is looked at again by the cron; any other is judged at once: the site
     * answering worse after it sends it to a person, since nothing can be put back.
     *
     * @param array $action kind, and app (node_restart), app_path (node_deps) or name (db_repair); label, url,
     *                      source, source_id, by as in run()
     * @return array{ok:bool,status:string,id:int,message:string,steps:array} ok when it was done ("done")
     */
    public static function act(array $acct, array $action, ?callable $probe = null): array
    {
        $steps = [];
        $refuse = static function (string $message) use (&$steps) {
            return ['ok' => false, 'status' => 'refused', 'id' => 0, 'message' => $message, 'steps' => $steps];
        };
        $target = self::target($acct, $action);
        if (is_string($target)) {
            return $refuse($target);
        }
        if (!in_array($target['kind'], self::ONE_WAY, true)) {
            return $refuse('This is a change with undo: it is not taken as an action.');
        }
        $source = (string) ($action['source'] ?? 'staff');
        if (!self::serverReady((int) $acct['server_id'])) {
            return $refuse('This server has not passed "Test this server" yet, so nothing was changed.');
        }
        if ($target['kind'] === 'proc_stop' && !AccountHelper::ready((int) $acct['server_id'])) {
            return $refuse(AccountHelper::disabled() . ' Nothing was done.');
        }
        if ($probe === null) {
            $url = (string) $target['url'];
            if ($url === '') {
                return $refuse('This action cannot be checked from outside, so it is not taken automatically.');
            }
            $probe = static function () use ($url) { return self::probe($url); };
        }
        $lock = 'account-op:' . (int) $acct['server_id'] . ':' . $acct['cp_user'];
        if (!DiagnosticLock::acquire($lock, true)) {
            return $refuse('Another change on this account is running.');
        }
        self::unhurried();
        try {
            $unfinished = Capsule::table(self::TABLE)->where('server_id', (int) $acct['server_id'])->where('cp_user', (string) $acct['cp_user'])
                ->whereIn('status', ['open', 'undoing'])->first();
            if ($unfinished) {
                return $refuse('An earlier change on this account is not finished yet (number ' . (int) $unfinished->id . ').');
            }
            $was = self::reading($probe);
            self::step($steps, 'Asked the site how it answers now', true, $was['note']);
            $now = self::now();
            $id = (int) Capsule::table(self::TABLE)->insertGetId([
                'server_id' => (int) $acct['server_id'], 'service_id' => (int) ($acct['service_id'] ?? 0), 'client_id' => (int) ($acct['client_id'] ?? 0),
                'cp_user' => (string) $acct['cp_user'], 'domain' => (string) ($acct['domain'] ?? ''), 'kind' => $target['kind'], 'target' => json_encode($target),
                'label' => mb_strimwidth((string) ($action['label'] ?? 'Action ' . $target['kind']), 0, 250, '…'), 'before_state' => null,
                'status' => 'open', 'check_before' => $was['score'], 'steps' => json_encode($steps), 'source' => $source,
                'source_id' => (int) ($action['source_id'] ?? 0), 'approved_by' => mb_strimwidth((string) ($action['by'] ?? ''), 0, 120, '…'), 'via' => substr((string) ($action['via'] ?? ''), 0, 24),
                'opened_at' => $now, 'touched_at' => $now, 'lane' => self::lane($target), 'one_way' => 1,
            ]);
            if ($id <= 0) {
                return $refuse('The journal line could not be written, so nothing was done.');
            }
            $sent = $target['kind'] === 'proc_stop' ? AccountHelper::stop($acct, $target, microtime(true) + self::BUDGET_SECONDS)
                : AccountGateway::act($acct, $target, microtime(true) + self::BUDGET_SECONDS);
            if (!$sent['ok'] && $sent['stage'] === 'off') {
                // A restart switched the app off and could not switch it on again: something was done.
                self::step($steps, 'Sent the action', false, $sent['error']);

                return self::close($id, 'stuck', $sent['error'] . '. The app is off now, so a person must switch it on. This cannot be undone.', $steps);
            }
            if (!$sent['ok'] && $sent['stage'] !== 'whm') {
                // cPanel answered and said no: nothing ran.
                self::step($steps, 'Sent the action', false, $sent['error']);

                return self::close($id, 'failed', 'The server refused the action, so nothing was done: ' . $sent['error'], $steps);
            }
            self::step($steps, 'Sent the action', $sent['ok'], $sent['ok'] ? self::told($target, $sent['data']) : 'no answer (' . $sent['error'] . '); the site shows what happened');
            if (in_array($target['kind'], self::STARTED, true)) {
                $what = $target['kind'] === 'autossl' ? 'The free certificate check was started. A new certificate usually arrives within a few minutes.'
                    : 'Installing the app\'s packages was started. It can take a few minutes.';

                return self::close($id, 'done', $what . ' Sahdev asks the site again in ' . (int) (self::RECHECK_AFTER / 60) . ' minutes. This cannot be undone.', $steps,
                    ['recheck_at' => self::now() + self::RECHECK_AFTER]);
            }
            self::pause(self::SETTLE_SECONDS);
            $is = self::reading($probe);
            if ($is['score'] < $was['score']) {
                self::step($steps, 'Asked the site how it answers after the action', false, $is['note'] . '; asking once more');
                self::pause(self::SECOND_LOOK_SECONDS);
                $is = self::reading($probe);
            }
            self::step($steps, 'Asked the site how it answers after the action', $is['score'] >= $was['score'], $is['note']);
            if ($is['score'] < $was['score']) {
                return self::close($id, 'stuck', 'The site answers worse after this action (' . $was['note'] . ' before, ' . $is['note'] . ' after). It cannot be undone, so a person must look.',
                    $steps, ['check_after' => $is['score']]);
            }

            return self::close($id, 'done', ($sent['ok'] ? 'Done and checked.' : 'The server did not confirm the action; the site answers as before or better.') . ' This cannot be undone.',
                $steps, ['check_after' => $is['score'], 'recheck_at' => $source !== 'selftest' ? self::now() + self::RECHECK_AFTER : 0]);
        } finally {
            DiagnosticLock::release($lock);
        }
    }

    /** What cPanel said it did, in a few words. */
    private static function told(array $target, $data): string
    {
        if ($target['kind'] === 'db_repair' && is_array($data)) {
            $bad = 0;
            foreach ($data as $t) {
                if (is_array($t) && strtolower((string) ($t['msg_type'] ?? '')) === 'error') $bad++;
            }

            return count($data) . ' table' . (count($data) === 1 ? '' : 's') . ' repaired or checked' . ($bad ? ', ' . $bad . ' still with an error' : ', none with an error');
        }
        if ($target['kind'] === 'proc_stop' && is_array($data)) {
            return ($data['stopped'] ?? '') === 'KILL' ? 'the process did not end when asked, so it was ended at once' : 'the process ended';
        }

        return 'accepted';
    }

    /**
     * 6.9.82: a change made through MCP connectors (McpChanges), written to the same history as Sahdev's own changes.
     * Its state lives in Sahdev Cloud's journal; this line keeps what, who, where and Cloud's action id for undo and
     * redo. Returns the line id. 6.10.39: input and answer (what was sent, what came back) go to the staff record.
     */
    public static function recordMcp(array $acct, array $m): int
    {
        self::ensureSchema();
        $now = self::now();
        $kept = $m['status'] === 'kept';
        $id = (int) Capsule::table(self::TABLE)->insertGetId([
            'server_id' => (int) $acct['server_id'], 'service_id' => (int) $acct['service_id'], 'client_id' => (int) ($acct['client_id'] ?? 0),
            'cp_user' => (string) $acct['cp_user'], 'domain' => mb_strimwidth((string) $m['domain'], 0, 255, ''), 'kind' => 'mcp',
            'target' => json_encode(['tool' => (string) $m['tool'], 'fields' => array_values((array) $m['fields']), 'action_id' => (int) $m['action_id'], 'connection_id' => (int) $m['connection_id']]),
            'label' => mb_strimwidth((string) $m['label'], 0, 255, '…'),
            // Undo and redo need nothing stored here; the markers keep "can undo / can redo" working until the hours end.
            'before_state' => $kept ? self::seal('mcp') : null, 'after_state' => $kept ? self::seal('mcp') : null,
            'status' => (string) $m['status'], 'result' => mb_strimwidth((string) $m['result'], 0, 255, '…'), 'source' => (string) ($m['source'] ?? 'staff'), 'source_id' => (int) $m['source_id'],
            'approved_by' => mb_strimwidth((string) $m['by'], 0, 128, '…'), 'opened_at' => $now, 'touched_at' => $now, 'closed_at' => $kept ? 0 : $now,
            'undo_until' => $kept ? $now + self::UNDO_HOURS * 3600 : 0, 'lane' => 'm', 'one_way' => $m['status'] === 'done' ? 1 : 0,
            'via' => mb_strimwidth((string) $m['via'], 0, 24, ''),
        ]);
        ChangeHistory::keep('run', 0, $id, ['tool' => (string) $m['tool'], 'input' => (array) ($m['input'] ?? []), 'answer' => (array) ($m['answer'] ?? [])]);

        return $id;
    }

    /** 6.10.39: an undo or redo that worked, as a line in the change's own steps: the history keeps it when the state changes again. */
    public static function mark(int $id, string $event, string $by): void
    {
        $steps = (array) json_decode((string) Capsule::table(self::TABLE)->where('id', $id)->value('steps'), true);
        $by = mb_strimwidth($by, 0, 120, '…');
        $steps[] = ['at' => self::now(), 'name' => ($event === 'undone' ? 'Undone by ' : 'Made again by ') . $by, 'ok' => true, 'note' => '', 'ev' => $event, 'by' => $by];
        Capsule::table(self::TABLE)->where('id', $id)->update(['steps' => json_encode($steps)]);
    }

    /**
     * Undoes a kept change, while its 48 hours last and only when the file is still as Sahdev left it.
     *
     * @return array{ok:bool,status:string,id:int,message:string,steps:array} ok when the file is as it was before
     */
    public static function undo(int $id, string $by, int $adminId = 0): array
    {
        $no = static function (string $message, string $status = 'refused') use ($id) {
            return ['ok' => false, 'status' => $status, 'id' => $id, 'message' => $message, 'steps' => []];
        };
        $row = Capsule::table(self::TABLE)->where('id', $id)->first();
        if (!$row || $row->status !== 'kept') {
            return $no($row ? 'This change cannot be undone: it is ' . $row->status . '.' : 'There is no such change.');
        }
        $copy = self::unseal($row->before_state, (string) $row->before_hash);
        if (self::now() >= (int) $row->undo_until || $copy === null) {
            return $no('The ' . self::UNDO_HOURS . ' hours for undo are over, and the saved copy is deleted.');
        }
        if ((string) $row->kind === 'mcp') {
            return McpChanges::undo($row, $by, $adminId); // 6.9.82: a change made through MCP connectors; Sahdev Cloud holds its state
        }
        $acct = self::account($row);
        $target = self::targetOf($row);
        if (!$acct || !$target) {
            return $no('The hosting service of this change is no longer active on the same server.');
        }
        $it = self::noun($target);
        $lock = 'account-op:' . (int) $row->server_id . ':' . $row->cp_user;
        if (!DiagnosticLock::acquire($lock, true)) {
            return $no('Another change on this account is running.');
        }
        self::unhurried();
        try {
            $stop = microtime(true) + self::BUDGET_SECONDS;
            $seen = self::read($acct, $target, $stop);
            if (!$seen['ok']) {
                return $no('The ' . $it . ' could not be read, so nothing was undone: ' . $seen['error']);
            }
            if (!hash_equals((string) $row->after_hash, hash('sha256', $seen['bytes']))) {
                return $no('The ' . $it . ' was changed again after Sahdev\'s change. An undo would overwrite that newer work, so nothing was done.');
            }
            $steps = (array) json_decode((string) $row->steps, true);
            self::step($steps, 'Undo asked by ' . $by, true, 'the ' . $it . ' is still as Sahdev left it');
            Capsule::table(self::TABLE)->where('id', $id)->update(['status' => 'undoing', 'touched_at' => self::now(), 'steps' => json_encode($steps), 'undone_by' => mb_strimwidth($by, 0, 120, '…')]);

            $out = self::putBack($id, $acct, $target, $copy, 'undone', 'Undone: the ' . $it . ' is as it was before the change.', $steps, $stop);
            $out['ok'] = $out['status'] === 'undone';
            if ($out['ok']) {
                self::mark($id, 'undone', $by);
            }

            return $out;
        } finally {
            DiagnosticLock::release($lock);
            if ($target['kind'] === 'mode') {
                AccountShell::closeAll();
            }
        }
    }

    /**
     * A person's decision on a change that is "stuck" (Sahdev could not tell or restore the state by itself).
     *
     * @param string $how "restore": write the saved copy over whatever is there now; "leave": keep what is there now
     *                    and delete the saved copy
     * @return array{ok:bool,status:string,id:int,message:string,steps:array}
     */
    public static function resolve(int $id, string $how, string $by): array
    {
        $no = static function (string $message) use ($id) {
            return ['ok' => false, 'status' => 'refused', 'id' => $id, 'message' => $message, 'steps' => []];
        };
        $row = Capsule::table(self::TABLE)->where('id', $id)->first();
        if (!$row || $row->status !== 'stuck') {
            return $no($row ? 'This change does not wait for a person: it is ' . $row->status . '.' : 'There is no such change.');
        }
        $steps = (array) json_decode((string) $row->steps, true);
        $target = self::targetOf($row);
        $it = $target ? self::noun($target) : 'file';
        if ($how === 'leave') {
            self::step($steps, 'Closed by ' . $by, true, 'the ' . $it . ' is left as it is now; the saved copy is deleted');
            $out = self::close($id, 'closed', 'A person closed this change and left the ' . $it . ' as it is now.', $steps);

            return ['ok' => true] + $out;
        }
        $copy = self::unseal($row->before_state, (string) $row->before_hash);
        $acct = self::account($row);
        if ($how !== 'restore' || $copy === null || !$acct || !$target) {
            return $no($how !== 'restore' ? 'Unknown choice.' : ($copy === null ? 'The saved copy of this change is missing.' : 'The hosting service of this change is no longer active on the same server.'));
        }
        $lock = 'account-op:' . (int) $row->server_id . ':' . $row->cp_user;
        if (!DiagnosticLock::acquire($lock, true)) {
            return $no('Another change on this account is running.');
        }
        self::unhurried();
        try {
            self::step($steps, 'Put the saved copy back, asked by ' . $by, true, 'whatever the ' . $it . ' holds now is overwritten');
            $out = self::putBack($id, $acct, $target, $copy, 'undone', 'A person had the saved copy put back: the ' . $it . ' is as it was before the change.', $steps, 0);
            $out['ok'] = $out['status'] === 'undone';

            return $out;
        } finally {
            DiagnosticLock::release($lock);
            if ($target['kind'] === 'mode') {
                AccountShell::closeAll();
            }
        }
    }

    /**
     * Cron: closes undo after 48 hours (the saved copy is deleted), finishes journal lines that were interrupted, and
     * asks the site of a fresh change once more.
     */
    public static function cron(): void
    {
        if (!Capsule::schema()->hasTable(self::TABLE)) {
            return;
        }
        self::ensureSchema();
        $now = self::now();
        Capsule::table(self::TABLE)->where('status', 'kept')->where('undo_until', '<=', $now)
            ->update(['status' => 'closed', 'before_state' => null, 'closed_at' => $now, 'touched_at' => $now] + (self::has('after_state') ? ['after_state' => null] : []));
        if (self::has('after_state')) {
            // 6.9.58: an undone change can be made again only within its hours; then it is a record.
            Capsule::table(self::TABLE)->where('status', 'undone')->where('undo_until', '<=', $now)->update(['after_state' => null]);
        }
        $rows = Capsule::table(self::TABLE)->whereIn('status', ['open', 'undoing'])->where('touched_at', '<', $now - self::INTERRUPTED_AFTER)
            ->orderBy('id')->limit(5)->get();
        foreach ($rows as $row) {
            try {
                self::finish($row);
            } catch (\Throwable $e) {
                ModuleLogger::warning('AccountTransaction', 'Change ' . (int) $row->id . ' could not be finished: ' . $e->getMessage(), null);
            }
        }
        try {
            $due = Capsule::table(self::TABLE)->whereIn('status', ['kept', 'done'])->where('recheck_at', '>', 0)->where('recheck_at', '<=', $now)->orderBy('id')->limit(5)->get();
        } catch (\Throwable $e) {
            $due = []; // the column is not there yet
        }
        foreach ($due as $row) {
            try {
                self::recheck($row);
            } catch (\Throwable $e) {
                ModuleLogger::warning('AccountTransaction', 'Change ' . (int) $row->id . ' could not be checked again: ' . $e->getMessage(), null);
            }
        }
        ChangeHistory::prune();
        // 6.9.38: lane B key lines a request could not take out, and the sessions this run opened.
        AccountShell::sweep();
        AccountShell::closeAll();
    }

    /** Where a change was asked, in words, for every list that shows the entry. */
    const VIA = ['fix_chat' => 'Site fixes chat', 'site_fixes' => 'Site fixes', 'app' => 'Staff app', 'cloud' => 'Sahdev Cloud',
        'client_chat' => 'Live chat (customer PIN)', 'ticket' => 'Ticket (customer PIN)', 'client_area' => 'Client area (customer PIN)',
        'client_ai' => 'AI assistant (customer PIN)'];

    /**
     * 6.9.44: the one list of changes every surface shows (Site fixes, the client area, the staff app, Sahdev Cloud),
     * read from WHMCS each time; nothing is copied elsewhere. The server test's own lines are left out.
     *
     * @param array $filter site (exact domain), client_id, state (kept, undone, stuck, open, or a status), who (customer,
     *                      staff), ticket_id, days (back from now), q (search()), page (from 1), per_page (at most 50)
     * @return array{entries:array,total:int}
     */
    public static function entries(array $filter = []): array
    {
        try {
            if (!Capsule::schema()->hasTable(self::TABLE)) {
                return ['entries' => [], 'total' => 0];
            }
            $q = Capsule::table(self::TABLE)->where('source', '!=', 'selftest');
            $site = preg_replace('/^www\./', '', strtolower(trim((string) ($filter['site'] ?? ''))));
            if ($site !== '') {
                $q->where('domain', $site);
            }
            if ((int) ($filter['client_id'] ?? 0) > 0) {
                $q->where('client_id', (int) $filter['client_id']);
            }
            $state = (string) ($filter['state'] ?? '');
            if ($state === 'open') {
                $q->whereIn('status', ['open', 'undoing']);
            } elseif ($state !== '' && isset(self::STATUSES[$state])) {
                $q->where('status', $state);
            }
            if (in_array($filter['who'] ?? '', ['customer', 'staff'], true)) {
                $q->where('approved_by', $filter['who'] === 'customer' ? 'like' : 'not like', 'customer %');
            }
            if ((int) ($filter['ticket_id'] ?? 0) > 0) {
                $q->whereIn('id', self::ofTicket((int) $filter['ticket_id']) ?: [0]);
            }
            if ((int) ($filter['days'] ?? 0) > 0) {
                $q->where('opened_at', '>=', self::now() - (int) $filter['days'] * 86400);
            }
            if (trim((string) ($filter['q'] ?? '')) !== '') {
                self::search($q, trim((string) $filter['q']));
            }
            $per = max(1, min(50, (int) ($filter['per_page'] ?? 20)));
            $page = max(1, (int) ($filter['page'] ?? 1));
            $total = (int) (clone $q)->count();
            $rows = $q->orderBy('id', 'desc')->offset(($page - 1) * $per)->limit($per)->get();

            return ['entries' => self::shape($rows), 'total' => $total];
        } catch (\Throwable $e) {
            return ['entries' => [], 'total' => 0];
        }
    }

    /** Staff search: a site, a cPanel account, words of the change, who made it, a client, a ticket number, or #12 for change 12. */
    private static function search($q, string $words): void
    {
        $ids = $clients = [];
        if (preg_match('/^#?(\d{1,9})$/', $words, $m)) {
            $ids[] = (int) $m[1];
        }
        if ($ticket = AccountProposals::findTicket($words)) {
            $ids = array_merge($ids, self::ofTicket((int) $ticket->id));
        }
        $like = '%' . addcslashes($words, '%_\\') . '%';
        $found = Capsule::table('tblclients')->where(function ($c) use ($like) {
            $c->where('firstname', 'like', $like)->orWhere('lastname', 'like', $like)->orWhere('companyname', 'like', $like)->orWhere('email', 'like', $like)
                ->orWhereRaw("CONCAT(firstname, ' ', lastname) LIKE ?", [$like]);
        })->limit(100)->get(['id']);
        foreach ($found as $c) {
            $clients[] = (int) $c->id;
        }
        $q->where(function ($w) use ($like, $ids, $clients) {
            $w->where('domain', 'like', $like)->orWhere('label', 'like', $like)->orWhere('cp_user', 'like', $like)->orWhere('approved_by', 'like', $like)
                ->orWhereIn('id', $ids ?: [0])->orWhereIn('client_id', $clients ?: [-1]);
        });
    }

    /** The changes of one ticket: approved in it, or made by staff in the fix chat about it. @return int[] */
    private static function ofTicket(int $ticketId): array
    {
        $ids = [];
        foreach ([[AccountProposals::TABLE, ['ticket', 'client_area', 'client_chat']], [FixChat::CHATS, ['fix_chat', 'app']]] as [$table, $via]) {
            $from = [];
            foreach (Capsule::schema()->hasTable($table) ? Capsule::table($table)->where('ticket_id', $ticketId)->get(['id']) : [] as $r) {
                $from[] = (int) $r->id;
            }
            foreach ($from ? Capsule::table(self::TABLE)->whereIn('source_id', $from)->whereIn('via', $via)->get(['id']) : [] as $r) {
                $ids[] = (int) $r->id;
            }
        }
        // A change made again belongs to the ticket of the first one, wherever Redo was pressed.
        for ($next = $ids, $i = 0; $next && $i < 10; $i++) {
            $again = [];
            foreach (Capsule::table(self::TABLE)->whereIn('redo_of', $next)->get(['id']) as $r) {
                $again[] = (int) $r->id;
            }
            $next = array_diff($again, $ids);
            $ids = array_merge($ids, $next);
        }

        return $ids;
    }

    /** One entry by its id, in entries()' shape, or null. */
    public static function entry(int $id): ?array
    {
        try {
            $rows = Capsule::table(self::TABLE)->where('id', $id)->where('source', '!=', 'selftest')->limit(1)->get();
            $out = self::shape($rows);

            return $out ? $out[0] : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** Redo lines that made the change again (or are still at it): a failed or never-kept attempt does not count. */
    private static function redoes(array $ids)
    {
        return Capsule::table(self::TABLE)->whereIn('redo_of', $ids)->where(function ($q) {
            $q->whereIn('status', ['open', 'undoing', 'stuck'])->orWhere('undo_until', '>', 0);
        });
    }

    private static function shape($rows): array
    {
        $now = self::now();
        $ids = $servers = $list = [];
        foreach ($rows as $r) {
            $list[] = $r;
            $ids[] = (int) $r->id;
            $servers[(int) $r->server_id] = '';
        }
        if (!$ids) {
            return [];
        }
        foreach (Capsule::table('tblservers')->whereIn('id', array_keys($servers))->get(['id', 'hostname', 'ipaddress']) as $s) {
            $servers[(int) $s->id] = trim((string) (($s->hostname ?? '') ?: ($s->ipaddress ?? '')));
        }
        $asked = ChangeHistory::offers($list);
        $tickets = ChangeHistory::tickets($list, $asked);
        $redone = [];
        if (self::has('redo_of')) {
            foreach (self::redoes($ids)->get(['id', 'redo_of']) as $x) {
                $redone[(int) $x->redo_of] = (int) $x->id;
            }
        }
        $out = [];
        foreach ($list as $r) {
            $p = $asked[(int) $r->id] ?? null;
            $via = (string) ($r->via ?? '');
            $out[] = ['id' => (int) $r->id, 'at' => (int) $r->opened_at, 'domain' => (string) $r->domain, 'account' => (string) $r->cp_user,
                'server' => $servers[(int) $r->server_id] ?? '', 'label' => (string) $r->label, 'kind' => (string) $r->kind, 'status' => (string) $r->status,
                'result' => (string) $r->result, 'by' => (string) $r->approved_by, 'via' => $via !== '' ? $via : ((string) $r->source === 'customer' ? 'client_area' : 'site_fixes'),
                'via_text' => self::VIA[$via] ?? ((string) $r->source === 'customer' ? 'Customer PIN' : 'Site fixes'), 'undone_by' => (string) ($r->undone_by ?? ''),
                'undo_until' => (int) $r->undo_until, 'can_undo' => $r->status === 'kept' && (int) $r->undo_until > $now, 'one_way' => !empty($r->one_way),
                'client_id' => (int) $r->client_id, 'ticket_id' => $tickets[(int) $r->id] ?? 0, 'proposal_id' => $p ? (int) $p->id : 0, 'chat_uuid' => $p ? (string) $p->chat_uuid : '',
                'fix_chat' => in_array($via, ['fix_chat', 'app'], true) ? (int) $r->source_id : 0,
                // 6.9.58: Redo, and the line that is only a record once the hours are over.
                'can_redo' => $r->status === 'undone' && (int) $r->undo_until > $now && !empty($r->after_state) && !isset($redone[(int) $r->id]),
                'redone_as' => $redone[(int) $r->id] ?? 0, 'redo_of' => (int) ($r->redo_of ?? 0),
                'record_only' => (int) $r->undo_until > 0 && (int) $r->undo_until <= $now];
        }

        return $out;
    }

    /**
     * 6.9.44: Undo for staff wherever they are: Site fixes, the staff app, Sahdev Cloud. The caller has checked the
     * surface's own permission; here the admin must exist and be active, and the entry records who and where.
     * A customer's own undo goes through AccountProposals::askUndo() and the PIN instead.
     *
     * @param array $actor admin_id, via (site_fixes, fix_chat, app, cloud), cloud_name (the Cloud user, for "cloud")
     * @return array as undo(), plus entry (the entry after the undo)
     */
    public static function undoAs(array $actor, int $id): array
    {
        $adminId = (int) ($actor['admin_id'] ?? 0);
        $admin = $adminId > 0 ? Capsule::table('tbladmins')->where('id', $adminId)->first(['id', 'firstname', 'lastname', 'disabled']) : null;
        if (!$admin || !empty($admin->disabled)) {
            return ['ok' => false, 'status' => 'refused', 'id' => $id, 'message' => 'Only an active WHMCS admin can undo a change.', 'steps' => []];
        }
        $via = (string) ($actor['via'] ?? 'site_fixes');
        $by = AccountProposals::adminActor($adminId);
        if ($via === 'cloud') {
            $by = 'Cloud: ' . mb_strimwidth(trim((string) ($actor['cloud_name'] ?? '')) ?: 'user', 0, 60, '…') . ' as ' . $by;
        } elseif ($via === 'app') {
            $by .= ' (staff app)';
        }
        $r = self::undo($id, $by, $adminId);
        $r['entry'] = self::entry($id);
        if (!empty($r['ok'])) {
            AccountProposals::undoneByStaff($id, $by, $adminId);
            if (class_exists(__NAMESPACE__ . '\FixChat')) {
                FixChat::changed($id);
            }
        }

        return $r;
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
        $acct = $host !== '' ? AccountGateway::serviceByDomain($host) : null;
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
     * 6.9.58: Redo: makes an undone change again, from the changed version saved with it, while its undo window is
     * open (the same hours as undo). It runs as a new change of its own, with the same checks and its own undo; the
     * undone line names it. After the window both versions are deleted and the line is only a record.
     *
     * @param array $meta via (where it was asked), source_id (the fix chat)
     * @return array as run(), plus redo_of
     */
    public static function redo(int $id, string $by, array $meta = [], int $adminId = 0): array
    {
        $no = static function (string $message) use ($id) {
            return ['ok' => false, 'status' => 'refused', 'id' => 0, 'redo_of' => $id, 'message' => $message, 'steps' => []];
        };
        $row = Capsule::table(self::TABLE)->where('id', $id)->first();
        if (!$row || $row->status !== 'undone') {
            return $no($row ? 'Only an undone change can be made again; this one is ' . (self::STATUSES[$row->status] ?? $row->status) . '.' : 'There is no such change.');
        }
        if (self::now() >= (int) $row->undo_until) {
            return $no('The ' . self::UNDO_HOURS . ' hours are over: this change is only a record now.');
        }
        $again = self::has('redo_of') ? self::redoes([$id])->value('id') : null;
        if ($again) {
            return $no('This change was already made again (number ' . (int) $again . ').');
        }
        if ((string) $row->kind === 'mcp') {
            $r = McpChanges::redo($row, $by, $adminId);

            return $r + ['redo_of' => $id];
        }
        $after = self::unseal($row->after_state ?? null);
        $target = self::targetOf($row);
        if ($after === null || !$target) {
            return $no('The changed version was not kept, so this change cannot be made again.');
        }
        // The account and its home folder, found again the way a new change finds them (and only this service).
        $host = (string) (parse_url((string) ($target['url'] ?? ''), PHP_URL_HOST) ?: $row->domain);
        AccountGateway::$prefer = (int) $row->service_id;
        try {
            $found = AccountGateway::resolve($host, 0, microtime(true) + AccountGateway::RESOLVE_SECONDS);
        } finally {
            AccountGateway::$prefer = 0;
        }
        $acct = $found['acct'];
        if (!$acct || (int) $acct['service_id'] !== (int) $row->service_id || (string) $acct['cp_user'] !== (string) $row->cp_user) {
            return $no('Sahdev did not find the site in the same cPanel account again, so nothing was changed.' . ($found['error'] !== '' ? ' ' . $found['error'] : ''));
        }
        $acct['domain'] = (string) $row->domain;
        $label = preg_replace('/^Again: /', '', (string) $row->label);
        $r = self::run($acct, $target + ['after' => $after, 'expect' => (string) $row->before_hash, 'label' => 'Again: ' . $label,
            'source' => (string) $row->source, 'source_id' => (int) ($meta['source_id'] ?? $row->source_id), 'by' => $by,
            'via' => (string) ($meta['via'] ?? $row->via), 'redo_of' => $id]);
        $r['redo_of'] = $id;

        return $r;
    }

    /** 6.9.58: Redo for staff, as undoAs(): an active admin, and the entry names who and where. */
    public static function redoAs(array $actor, int $id): array
    {
        $adminId = (int) ($actor['admin_id'] ?? 0);
        $admin = $adminId > 0 ? Capsule::table('tbladmins')->where('id', $adminId)->first(['id', 'disabled']) : null;
        if (!$admin || !empty($admin->disabled)) {
            return ['ok' => false, 'status' => 'refused', 'id' => 0, 'redo_of' => $id, 'message' => 'Only an active WHMCS admin can make a change again.', 'steps' => []];
        }
        $via = (string) ($actor['via'] ?? 'site_fixes');
        $by = AccountProposals::adminActor($adminId) . ($via === 'app' ? ' (staff app)' : '');
        $r = self::redo($id, $by, ['via' => $via, 'source_id' => (int) ($actor['source_id'] ?? 0)], $adminId);
        $r['entry'] = !empty($r['id']) ? self::entry((int) $r['id']) : self::entry($id);

        return $r;
    }

    /** Whether the table has a column added in a later version (only a yes is remembered: ensureSchema() may add it). */
    private static function has(string $column): bool
    {
        static $known = [];
        if (empty($known[$column])) {
            try {
                $known[$column] = Capsule::schema()->hasTable(self::TABLE) && Capsule::schema()->hasColumn(self::TABLE, $column);
            } catch (\Throwable $e) {
                $known[$column] = false;
            }
        }

        return $known[$column];
    }

    /**
     * 6.9.58: the server address each site is checked on (host => IP), set when its account is found. The site's
     * checks then ask the account's own server, whatever the DNS of the WHMCS server says (or fails to say).
     */
    public static $pins = [];

    public static function pin(string $host, string $ip): void
    {
        $host = preg_replace('/^www\./', '', strtolower(trim($host)));
        if ($host !== '' && filter_var($ip, FILTER_VALIDATE_IP)) {
            self::$pins[$host] = $ip;
        }
    }

    /** The address a cPanel service's sites answer on: its own IP, else its server's. '' when neither is an IP. */
    public static function ipOf(array $acct): string
    {
        foreach (['dedicatedip', 'ipaddress'] as $k) {
            $ip = trim((string) ($acct[$k] ?? ''));
            if (filter_var($ip, FILTER_VALIDATE_IP)) {
                return $ip;
            }
        }

        return '';
    }

    /**
     * How a site answers, as a score a later reading is compared with: 0 no answer, 1 a server error (5xx),
     * 2 refused or not found (4xx), 3 a page that shows a known error text, 4 a page.
     *
     * @param int $seconds the longest the site may take to answer
     * @return array score, note, db_error; 6.9.60: kind (pageKind), loop (a redirect loop, score 1), redirect_by
     *               (X-Redirect-By of a redirect), final_host (where the redirects ended)
     */
    public static function probe(string $url, int $seconds = 10): array
    {
        $final = $url;
        $loop = false;
        $by = '';
        if (self::$http) {
            // 6.9.60: the seam may also give the address the redirects ended on, a loop, and who redirected (X-Redirect-By).
            $r = call_user_func(self::$http, $url);
            list($code, $body) = $r;
            $final = (string) ($r[2] ?? $url);
            $loop = !empty($r[3]);
            $by = (string) ($r[4] ?? '');
        } else {
            $body = '';
            // A page cache in front of the site would answer for the site: the extra field and header ask for a fresh page.
            $ch = curl_init($url . (strpos($url, '?') === false ? '?' : '&') . 'sahdevcheck=' . time());
            curl_setopt($ch, CURLOPT_HTTPHEADER, ['Cache-Control: no-cache', 'Pragma: no-cache']);
            // 6.9.58: a site whose account is known is asked on that account's server (DNS of the WHMCS server not needed).
            $bare = preg_replace('/^www\./', '', strtolower((string) parse_url($url, PHP_URL_HOST)));
            if (isset(self::$pins[$bare]) && defined('CURLOPT_RESOLVE')) {
                $ip = self::$pins[$bare];
                $ipv = strpos($ip, ':') !== false ? '[' . $ip . ']' : $ip;
                curl_setopt($ch, CURLOPT_RESOLVE, [$bare . ':443:' . $ipv, $bare . ':80:' . $ipv, 'www.' . $bare . ':443:' . $ipv, 'www.' . $bare . ':80:' . $ipv]);
            }
            curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
            curl_setopt($ch, CURLOPT_MAXREDIRS, 5);
            if (defined('CURLOPT_PROTOCOLS') && defined('CURLPROTO_HTTP')) {
                curl_setopt($ch, CURLOPT_PROTOCOLS, CURLPROTO_HTTP | CURLPROTO_HTTPS);
                curl_setopt($ch, CURLOPT_REDIR_PROTOCOLS, CURLPROTO_HTTP | CURLPROTO_HTTPS);
            }
            curl_setopt($ch, CURLOPT_TIMEOUT, max(1, $seconds));
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, max(1, min(4, $seconds)));
            // A site with a broken certificate must still be readable: the certificate is another look's subject.
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
            curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 0);
            // The usual form of a named checker: a bare name is refused by many "no bots" rules, and that would read as a broken site.
            curl_setopt($ch, CURLOPT_USERAGENT, 'Mozilla/5.0 (compatible; Sahdev-ChangeCheck/1.0)');
            // 6.9.60: WordPress names itself on its redirects ("X-Redirect-By: WordPress").
            curl_setopt($ch, CURLOPT_HEADERFUNCTION, static function ($ch, $line) use (&$by) {
                if ($by === '' && preg_match('/^X-Redirect-By:\s*([A-Za-z0-9 ._-]{1,40})/i', $line, $m)) {
                    $by = trim($m[1]);
                }

                return strlen($line);
            });
            curl_setopt($ch, CURLOPT_WRITEFUNCTION, static function ($ch, $chunk) use (&$body) {
                if (strlen($body) < 65536) {
                    $body .= $chunk;
                }

                return strlen($chunk);
            });
            curl_exec($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            // 6.9.60: where the redirects ended, and a loop (curl stops after MAXREDIRS with error 47).
            $final = (string) curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
            $loop = curl_errno($ch) === 47;
            curl_close($ch);
        }
        $code = (int) $code;
        $body = (string) $body;
        // 6.9.48: WordPress answers "cannot connect to its database" with an error code; the fixes for it need to know.
        $db = $code > 0 && stripos($body, 'Error establishing a database connection') !== false;
        // 6.9.60: what kind of page it is (known texts only, never other page content): Sahdev's checks read for its cause.
        $hint = ['kind' => self::pageKind($code, $body, $final, $db), 'loop' => $loop, 'redirect_by' => $by,
            'final_host' => preg_replace('/^www\./', '', strtolower((string) parse_url($final !== '' ? $final : $url, PHP_URL_HOST)))];
        if ($loop) {
            return ['score' => 1, 'note' => 'a redirect loop (too many redirects)', 'db_error' => false] + $hint;
        }
        if ($code <= 0) {
            return ['score' => 0, 'note' => 'no answer', 'db_error' => false] + $hint;
        }
        if ($code >= 500) {
            return ['score' => 1, 'note' => 'error ' . $code . ($db ? ' ("Error establishing a database connection")' : ''), 'db_error' => $db] + $hint;
        }
        if ($code >= 400) {
            return ['score' => 2, 'note' => 'answer ' . $code, 'db_error' => $db] + $hint;
        }
        $broken = preg_match('/Fatal error|Parse error|Error establishing a database connection|There has been a critical error on this website|Internal Server Error|Service Unavailable/i', $body, $m) === 1;

        // The known text only (never other page content): it tells the looks which cause to read for.
        return ['score' => $broken ? 3 : 4, 'note' => $broken ? 'a page that shows an error ("' . $m[0] . '")' : 'a page (' . $code . ')', 'db_error' => $db] + $hint;
    }

    /**
     * 6.9.60: the kind of page a site answers with, from known texts only: listing ("Index of /"), placeholder (cPanel's
     * default page), suspended, maintenance, wp_critical, db_error, limit (the host's resource limit), or ''.
     */
    public static function pageKind(int $code, string $body, string $final, bool $db): string
    {
        $head = substr($body, 0, 20000);
        if (stripos($final, '/cgi-sys/suspendedpage.cgi') !== false || preg_match('/Account Suspended|This Account has been suspended/i', $head)) {
            return 'suspended';
        }
        if ($code === 508 || preg_match('/Resource Limit Is Reached/i', $head)) {
            return 'limit';
        }
        if ($db) {
            return 'db_error';
        }
        if (preg_match('/There has been a critical error on (this|your) website/i', $head)) {
            return 'wp_critical';
        }
        if (preg_match('/Briefly unavailable for scheduled maintenance/i', $head)) {
            return 'maintenance';
        }
        if (preg_match('~<title>\s*Index of /~i', $head)) {
            return 'listing';
        }
        if (preg_match('/Default Web Site Page|Future home of something quite cool|<title>\s*cPanel\s*<\/title>/i', $head)) {
            return 'placeholder';
        }

        return '';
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
                    'tested_at' => (int) $row->tested_at, 'tested_by' => (string) $row->tested_by, 'account' => (string) $row->cp_user,
                    'ssh_passed' => !empty($row->ssh_passed), 'ssh_tested_at' => (int) ($row->ssh_tested_at ?? 0), 'ssh_port' => (int) ($row->ssh_port ?? 0),
                    'ssh_from' => (string) ($row->ssh_from ?? ''), 'ssh_key' => (string) ($row->ssh_hostkey ?? '') !== '' ? AccountShell::fingerprint((string) $row->ssh_hostkey) : '',
                    'helper_passed' => !empty($row->helper_passed), 'helper_tested_at' => (int) ($row->helper_tested_at ?? 0), 'helper_version' => (string) ($row->helper_version ?? '')];
            }

            return $out;
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * What a change is about, or the reason it is refused. A file must be inside the account's home folder; a setting
     * is named by the site (vhost or domain) cPanel itself listed for this account.
     */
    private static function target(array $acct, array $change)
    {
        $home = rtrim((string) ($acct['homedir'] ?? ''), '/');
        if ($home === '' || $home[0] !== '/' || empty($acct['server_id']) || empty($acct['cp_user'])) {
            return 'The account of this change is not known.';
        }
        $url = (string) ($change['url'] ?? '');
        if ($url !== '' && !preg_match('~^https?://[a-z0-9.-]+(:\d+)?(/[^\s]*)?$~i', $url)) {
            return 'The address to check is not a web address.';
        }
        $kind = (string) ($change['kind'] ?? 'file');
        $name = '/^(?=.{4,253}$)[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$/D';
        if ($kind === 'php_version' || $kind === 'php_ini') {
            $vhost = strtolower((string) ($change['vhost'] ?? ''));
            if (!preg_match($name, $vhost) || ($kind === 'php_ini' && !isset(AccountGateway::DIRECTIVES[(string) ($change['directive'] ?? '')]))) {
                return 'This is not a setting Sahdev changes.';
            }

            return ['kind' => $kind, 'vhost' => $vhost] + ($kind === 'php_ini' ? ['directive' => (string) $change['directive']] : []) + ['url' => $url];
        }
        $app = '/^[A-Za-z0-9][A-Za-z0-9 ._-]{0,63}$/D';
        if ($kind === 'node_app' || $kind === 'node_restart') {
            if (!preg_match($app, (string) ($change['app'] ?? ''))) {
                return 'This is not an app Sahdev changes.';
            }

            return ['kind' => $kind, 'app' => (string) $change['app'], 'url' => $url];
        }
        if ($kind === 'node_deps') {
            $path = rtrim((string) ($change['app_path'] ?? ''), '/');
            if (strpos($path . '/', $home . '/') !== 0 || $path === $home || preg_match('~(^|/)\.\.?(/|$)|[\0\r\n]~', $path) || strlen($path) > 1024) {
                return 'This app folder is not inside the account\'s home folder.';
            }

            return ['kind' => 'node_deps', 'app_path' => $path, 'url' => $url];
        }
        if ($kind === 'autossl') {
            return ['kind' => 'autossl', 'url' => $url];
        }
        if ($kind === 'db_repair') {
            if (!preg_match('/^[A-Za-z0-9_]{1,64}$/D', (string) ($change['name'] ?? ''))) {
                return 'This is not a database name Sahdev repairs.';
            }

            return ['kind' => 'db_repair', 'name' => (string) $change['name'], 'url' => $url];
        }
        if ($kind === 'db_password') {
            // The user WordPress names, and the folder of its settings file: the password itself is read there at run time.
            $dir = rtrim((string) ($change['dir'] ?? ''), '/');
            if (!preg_match('/^[A-Za-z0-9_]{1,64}$/D', (string) ($change['user'] ?? '')) || strpos($dir . '/', $home . '/') !== 0 || preg_match('~(^|/)\.\.?(/|$)|[\0\r\n]~', $dir) || strlen($dir) > 1024) {
                return 'This is not a database user Sahdev sets.';
            }

            return ['kind' => 'db_password', 'user' => (string) $change['user'], 'dir' => $dir, 'url' => $url];
        }
        if ($kind === 'https') {
            $domain = strtolower((string) ($change['domain'] ?? ''));
            $domains = array_values(array_unique(array_filter(explode(',', strtolower((string) ($change['domains'] ?? $domain))))));
            if (!preg_match($name, $domain) || !in_array($domain, $domains, true) || count($domains) > 4 || array_filter($domains, static function ($d) use ($name) { return !preg_match($name, $d); })) {
                return 'This is not a setting Sahdev changes.';
            }

            return ['kind' => 'https', 'domain' => $domain, 'domains' => implode(',', $domains), 'url' => $url];
        }
        if ($kind === 'proc_stop') {
            // Lane C: one of the account's processes, named by its number and the start time the helper listed.
            if (!preg_match('/^[1-9]\d{0,9}$/D', (string) ($change['pid'] ?? '')) || !preg_match('/^\d{1,20}$/D', (string) ($change['start'] ?? ''))) {
                return 'This is not a process Sahdev stops.';
            }

            return ['kind' => 'proc_stop', 'pid' => (string) $change['pid'], 'start' => (string) $change['start'], 'url' => $url];
        }
        if (!in_array($kind, ['file', 'mode', 'owner'], true)) {
            return 'This is not something Sahdev changes.';
        }
        $dir = rtrim((string) ($change['dir'] ?? ''), '/');
        $file = (string) ($change['file'] ?? '');
        if ($file === '' || $file === '.' || $file === '..' || strpbrk($file, "/\\\0") !== false || strlen($file) > 255) {
            return 'This file name is not accepted.';
        }
        if (strpos($dir . '/', $home . '/') !== 0 || preg_match('~(^|/)\.\.?(/|$)|[\0\r\n]~', $dir) || strlen($dir) > 1024) {
            return 'This folder is not inside the account\'s home folder.';
        }

        // 6.9.56: a missing start page may be created; its undo deletes it again. Only these names.
        if ($kind === 'file' && !empty($change['create'])) {
            if (!in_array($file, self::CREATABLE, true)) {
                return 'Sahdev only adds a missing start page or .htaccess (' . implode(', ', self::CREATABLE) . ').';
            }

            return ['kind' => 'file', 'dir' => $dir, 'file' => $file, 'create' => 1, 'url' => $url];
        }

        // "mode": the permissions of this file or folder, changed as the customer's user over SSH (lane B).
        // "owner": its owner, changed by the root helper (lane C).
        return ['kind' => $kind, 'dir' => $dir, 'file' => $file, 'url' => $url];
    }

    /** Files a change may create where none is: a site's start page, and (6.9.60) its .htaccess for the start page line. */
    const CREATABLE = ['index.php', 'index.html', 'index.htm', '.htaccess'];

    /** The state of a file that is not there: before a created file, and what its undo puts back (by deleting it). */
    const ABSENT = "\0sahdev:no-file\0";

    /**
     * A created file's state: its bytes, or ABSENT when the folder listing shows it is not there. A failed read of a
     * file the listing does show (or a listing that fails) stays a failed read.
     */
    private static function readMaybe(array $acct, array $target, float $stop): array
    {
        $got = AccountGateway::fileGet($acct, $target['dir'], $target['file'], $stop);
        if ($got['ok']) {
            return $got;
        }
        $list = AccountGateway::uapi($acct, 'Fileman', 'list_files', ['dir' => $target['dir'], 'show_hidden' => 1], $stop);
        $names = $list['ok'] ? AccountGateway::listNames($list['data']) : null;
        if ($names === null || in_array($target['file'], $names, true)) {
            return $got;
        }

        return ['ok' => true, 'bytes' => self::ABSENT, 'error' => ''];
    }

    /** Which way into the account a change takes: a (the panel), b (the customer's shell) or c (the root helper). */
    private static function lane(array $target): string
    {
        return $target['kind'] === 'mode' ? 'b' : (in_array($target['kind'], ['owner', 'proc_stop'], true) ? 'c' : 'a');
    }

    /** The target a journal line was written with. Lines from 6.9.27 have no kind in it: they are files. */
    private static function targetOf($row): ?array
    {
        $target = json_decode((string) $row->target, true);
        if (!is_array($target)) {
            return null;
        }

        return $target + ['kind' => (string) ($row->kind ?? '') !== '' ? (string) $row->kind : 'file', 'url' => ''];
    }

    private static function noun(array $target): string
    {
        return $target['kind'] === 'file' ? 'file' : ($target['kind'] === 'mode' ? 'permission' : ($target['kind'] === 'owner' ? 'owner' : 'setting'));
    }

    /** One text per thing that can be changed: two changes with the same key touch the same file or setting. */
    private static function key(array $target): string
    {
        return $target['kind'] . '|' . (in_array($target['kind'], ['file', 'mode', 'owner'], true) ? $target['dir'] . '/' . $target['file']
            : ($target['vhost'] ?? $target['domain'] ?? $target['app'] ?? '') . '|' . ($target['directive'] ?? ''));
    }

    /** The current state as text: a file's bytes, a setting's value, permissions (lane B) or the owner (lane C). */
    private static function read(array $acct, array $target, float $stop): array
    {
        if ($target['kind'] === 'mode') {
            return AccountShell::modeGet($acct, $target['dir'], $target['file'], $stop);
        }
        if ($target['kind'] === 'owner') {
            return AccountHelper::ownerGet($acct, $target['dir'], $target['file'], $stop);
        }

        if ($target['kind'] === 'file' && !empty($target['create'])) {
            return self::readMaybe($acct, $target, $stop);
        }

        return $target['kind'] === 'file' ? AccountGateway::fileGet($acct, $target['dir'], $target['file'], $stop) : AccountGateway::settingGet($acct, $target, $stop);
    }

    private static function write(array $acct, array $target, string $state, float $stop): array
    {
        if ($target['kind'] === 'mode') {
            return AccountShell::modePut($acct, $target['dir'], $target['file'], $state, $stop);
        }
        if ($target['kind'] === 'owner') {
            return AccountHelper::ownerPut($acct, $target['dir'], $target['file'], $state, $stop);
        }

        if ($target['kind'] === 'file' && !empty($target['create']) && $state === self::ABSENT) {
            $path = $target['dir'] . '/' . $target['file'];
            AccountGateway::$deleting = $path;
            try {
                $gone = AccountGateway::change($acct, 'Fileman', 'delete_file', ['path' => $path], $stop);
            } finally {
                AccountGateway::$deleting = '';
            }

            return ['ok' => $gone['ok'], 'error' => $gone['ok'] ? '' : (string) $gone['error']];
        }

        return $target['kind'] === 'file' ? AccountGateway::filePut($acct, $target['dir'], $target['file'], $state, $stop) : AccountGateway::settingPut($acct, $target, $state, $stop);
    }

    /** A state for a journal step: a file is named by its size only, a setting's value is short and no secret. */
    private static function size(array $target, string $state): string
    {
        return $target['kind'] === 'file' ? ($state === self::ABSENT ? 'no file' : strlen($state) . ' bytes') : $state;
    }

    private static function mismatch(array $target, string $sent, string $got): string
    {
        return $target['kind'] === 'file' ? self::difference($sent, $got) : 'sent ' . $sent . ', read back ' . mb_strimwidth($got, 0, 60, '…');
    }

    /** Puts the saved copy back and reads it back; when that does not work, a person must look, and the copy is kept. */
    private static function putBack(int $id, array $acct, array $target, string $copy, string $status, string $message, array $steps, float $stop, array $more = []): array
    {
        // Putting the original back never runs short of time because the steps before it were slow.
        $stop = max($stop, microtime(true) + 30);
        $sent = self::write($acct, $target, $copy, $stop);
        $seen = self::read($acct, $target, $stop);
        $back = $seen['ok'] && $seen['bytes'] === $copy;
        self::step($steps, 'Put the saved copy back and read it back', $back, $back ? ($target['kind'] === 'file' ? ($copy === self::ABSENT ? 'the added file is gone again' : 'identical, ' . strlen($copy) . ' bytes') : 'again ' . $copy)
            : ($sent['ok'] ? ($seen['ok'] ? self::mismatch($target, $copy, $seen['bytes']) : $seen['error']) : $sent['error']));
        if ($back) {
            return self::close($id, $status, $message, $steps, $more);
        }

        return self::close($id, 'stuck', $message . ' But the original could NOT be put back, so a person must look at this ' . self::noun($target) . '. The saved copy is kept.', $steps, $more);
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
        $was = (string) Capsule::table(self::TABLE)->where('id', $id)->value('status');
        Capsule::table(self::TABLE)->where('id', $id)->update($row);
        if (($status === 'kept' || $status === 'done') && $was !== 'kept' && $was !== 'done') {
            StaffStats::bump('fix_applied'); // time saved this month; the later recheck does not count it again
        }
        // 6.9.58: only a change that was kept and then undone may be made again; any other end drops the changed version.
        if ($status !== 'kept' && $status !== 'stuck' && self::has('after_state')
            && ($status !== 'undone' || (int) Capsule::table(self::TABLE)->where('id', $id)->value('undo_until') <= $now)) {
            Capsule::table(self::TABLE)->where('id', $id)->update(['after_state' => null]);
        }
        if ($status === 'stuck') {
            // shortcut: the Site Fixes page and the module log show it; a phone alert comes when customers can ask for changes.
            ModuleLogger::error('AccountTransaction', 'Change ' . $id . ' needs a person: ' . $message);
        }

        return ['ok' => $status === 'kept' || $status === 'done', 'status' => $status, 'id' => $id, 'message' => $message, 'steps' => $steps];
    }

    /** The cron's second look at a kept change: a site that now answers worse than before the change gets it undone. */
    private static function recheck($row): void
    {
        $id = (int) $row->id;
        self::account($row); // pins the site to its account's server, as run() and finish() checked it
        $target = self::targetOf($row);
        $url = $target ? (string) $target['url'] : '';
        $steps = (array) json_decode((string) $row->steps, true);
        $is = $url !== '' ? self::probe($url) : null;
        if ($is !== null && $is['score'] < (int) $row->check_before) {
            self::pause(self::SECOND_LOOK_SECONDS);
            $is = self::probe($url);
        }
        $minutes = max(1, (int) round((self::now() - (int) $row->opened_at) / 60));
        if (!empty($row->one_way) && $is !== null && $is['score'] < (int) $row->check_before) {
            // Nothing can be put back after an action: a person decides.
            self::step($steps, 'Asked the site again ' . $minutes . ' minutes after the action', false, $is['note']);
            self::close($id, 'stuck', 'The site answers worse ' . $minutes . ' minutes after this action (' . $is['note'] . '). It cannot be undone, so a person must look.',
                $steps, ['recheck_at' => 0, 'check_after' => $is['score']]);

            return;
        }
        if ($is === null || $is['score'] >= (int) $row->check_before) {
            if ($is !== null) {
                self::step($steps, 'Asked the site again ' . $minutes . ' minutes after the change', true, $is['note']);
            }
            Capsule::table(self::TABLE)->where('id', $id)->update(['recheck_at' => 0, 'steps' => json_encode($steps)]);

            return;
        }
        self::step($steps, 'Asked the site again ' . $minutes . ' minutes after the change', false, $is['note']);
        Capsule::table(self::TABLE)->where('id', $id)->update(['recheck_at' => 0, 'steps' => json_encode($steps), 'check_after' => $is['score']]);
        $undo = self::undo($id, 'Sahdev (the later check)');
        if ($undo['ok']) {
            Capsule::table(self::TABLE)->where('id', $id)->update(['result' => mb_strimwidth('The site answered worse ' . $minutes . ' minutes after the change (' . $is['note'] . '), so the change was undone.', 0, 250, '…')]);
        }
        ModuleLogger::warning('AccountTransaction', 'Change ' . $id . ': the site answered worse at the later check (' . $is['note'] . '). ' . $undo['message'], null);
    }

    /** Finishes a journal line that was interrupted (the request died, or the database write after the change failed). */
    private static function finish($row): void
    {
        $id = (int) $row->id;
        $steps = (array) json_decode((string) $row->steps, true);
        $acct = self::account($row);
        $target = self::targetOf($row);
        if (!empty($row->one_way)) {
            // An action leaves no state to read back: only the site can say how it went.
            $url = $target ? (string) $target['url'] : '';
            $is = $url !== '' ? self::probe($url) : null;
            $fine = $is !== null && $is['score'] >= (int) $row->check_before;
            self::step($steps, 'Finish after an interruption', $fine, $is === null ? 'the site could not be asked' : 'the site answers: ' . $is['note']);
            self::close($id, $fine ? 'done' : 'stuck', $fine ? 'The action was interrupted; whether it ran is not known, and the site answers as before or better.'
                : 'The action was interrupted and the site does not answer as well as before. It cannot be undone, so a person must look.', $steps);

            return;
        }
        if (!$acct || !$target) {
            self::step($steps, 'Finish after an interruption', false, 'the hosting service is no longer active on the same server');
            self::close($id, 'failed', 'The hosting service ended before this change was finished. Nothing more was done.', $steps);

            return;
        }
        $it = self::noun($target);
        $lock = 'account-op:' . (int) $row->server_id . ':' . $row->cp_user;
        if (!DiagnosticLock::acquire($lock, true)) {
            return;
        }
        try {
            $stop = microtime(true) + self::BUDGET_SECONDS;
            $seen = self::read($acct, $target, $stop);
            if (!$seen['ok'] && $seen['stage'] === 'whm' && self::now() - (int) $row->touched_at < self::GIVE_UP_AFTER) {
                return; // the server does not answer: the next run tries again
            }
            $hash = $seen['ok'] ? hash('sha256', $seen['bytes']) : '';
            $undoing = $row->status === 'undoing';
            if ($hash !== '' && hash_equals((string) $row->before_hash, $hash)) {
                self::step($steps, 'Finish after an interruption', true, 'the ' . $it . ' is as it was before the change');
                self::close($id, $undoing ? 'undone' : 'failed', $undoing ? 'Undone: the ' . $it . ' is as it was before the change.' : 'The change was interrupted before it reached the server. Nothing was changed.', $steps);
            } elseif ($hash !== '' && hash_equals((string) $row->after_hash, $hash) && $undoing) {
                self::step($steps, 'Finish after an interruption', true, 'the undo did not reach the server; the change is still in place');
                Capsule::table(self::TABLE)->where('id', $id)->update(['status' => 'kept', 'steps' => json_encode($steps), 'touched_at' => self::now()]);
            } elseif ($hash !== '' && hash_equals((string) $row->after_hash, $hash)) {
                // The change is in place but was never checked.
                $copy = self::unseal($row->before_state, (string) $row->before_hash);
                $url = (string) ($target['url'] ?? '');
                $is = $url !== '' ? self::probe($url) : null;
                if ($is !== null && $is['score'] >= (int) $row->check_before) {
                    self::step($steps, 'Finish after an interruption', true, 'the change is in place and the site answers: ' . $is['note']);
                    self::close($id, 'kept', 'Changed and checked after an interruption. It can be undone for ' . self::UNDO_HOURS . ' hours.', $steps,
                        ['check_after' => $is['score'], 'recheck_at' => (string) $row->source !== 'selftest' ? self::now() + self::RECHECK_AFTER : 0]);
                } elseif ($copy !== null) {
                    self::step($steps, 'Finish after an interruption', true, $is === null ? 'the change could not be checked' : 'the site answers worse: ' . $is['note']);
                    self::putBack($id, $acct, $target, $copy, 'undone', 'The change was interrupted and could not be confirmed as good, so it was undone.', $steps, $stop);
                } else {
                    self::close($id, 'stuck', 'The change is in place, unchecked, and its saved copy is missing. A person must look at this ' . $it . '.', $steps);
                }
            } else {
                self::step($steps, 'Finish after an interruption', false, $seen['ok'] ? 'the ' . $it . ' is in neither the old nor the new state' : $seen['error']);
                self::close($id, 'stuck', 'After an interruption the ' . $it . ' is in neither the old nor the new state, so Sahdev did not touch it. A person must look at this ' . $it . '. The saved copy is kept.', $steps);
            }
        } finally {
            DiagnosticLock::release($lock);
        }
    }

    /** The account of a journal line, only while its service is still the same cPanel user on the same server. */
    private static function account($row): ?array
    {
        // 6.9.58: or a reseller's sub-account under that service (WHM asked again that the reseller still owns it).
        $acct = AccountGateway::forService((int) $row->service_id, (string) $row->cp_user, (int) $row->server_id);
        $target = $acct ? self::targetOf($row) : null;
        if ($target) {
            self::pin((string) (parse_url((string) ($target['url'] ?? ''), PHP_URL_HOST) ?: $row->domain), self::ipOf($acct));
        }

        return $acct;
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

    public static function seal(string $bytes): string
    {
        return function_exists('encrypt') ? 'e:' . encrypt(base64_encode($bytes)) : 'p:' . base64_encode($bytes);
    }

    public static function unseal($sealed, ?string $hash = null): ?string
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

        // A copy that no longer decrypts comes back empty: without this check undo would write an empty file and call it restored.
        return $bytes === false || ($hash !== null && $hash !== '' && !hash_equals($hash, hash('sha256', $bytes))) ? null : $bytes;
    }

    private static function now(): int
    {
        return self::$now !== null ? (int) self::$now : time();
    }

    private static function pause(int $seconds): void
    {
        self::$paused += $seconds;
        if (self::$now === null) {
            sleep($seconds);
        }
    }

    /** A change with its waits and slow answers must not be cut off by PHP's time limit half way (the cron would finish it, later). */
    private static function unhurried(): void
    {
        if (function_exists('set_time_limit')) {
            @set_time_limit(300);
        }
    }
}
