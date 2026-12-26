<?php
/**
 * Offline checks for the Advance Business Intelligence Suite (lib/Abis*.php): the one-way copy with its allowed
 * columns, time range, changes and deletions; the guard on AI-written queries; cards, Ask, drafts and what-ifs
 * with a pretend Sahdev Cloud. Real SQL on in-memory SQLite; SAHDEV_BI_MYSQL_DB=<an empty database> runs the
 * same on MySQL or MariaDB. Nothing here is real data.
 *
 * Run: php scratch/test_abis.php
 */

namespace SahdevCloud\Lib {
    class ModuleLogger
    {
        public static $lines = [];
        public static function warning($ctx, $msg, $x = null) { self::$lines[] = "{$ctx}: {$msg}"; }
    }
    class PermissionService
    {
        const PERM_METRICS_VIEW = 'metrics';
        const PERM_SETTINGS_MANAGE = 'settings';
        public static $manage = true;
        public static function hasPermission($adminId, $perm) { return $perm === self::PERM_METRICS_VIEW || self::$manage; }
    }
}

namespace SahdevCloud\Lib\Cloud {
    /** A pretend Sahdev Cloud: answers what the test put in, and remembers what it was asked. */
    class CloudProvider
    {
        public static $on = true;
        public static $asked = [];
        public static $answers = [];
        public static $queued = [];
        public static $done = [];
        public static $usage = ['rate_usd_per_1000' => 6.0, 'spent_usd' => 0.0, 'model' => 'Claude Haiku 5.5', 'basis' => 'estimate'];
        public static function current() { if (!self::$on) { throw new \RuntimeException('Not connected'); } return new self(); }
        public function abis(string $kind, array $body, int $timeout = 40): array
        {
            self::$asked[] = ['kind' => $kind] + $body;
            if (!isset(self::$answers[$kind])) { throw new \RuntimeException('No answer'); }
            $a = self::$answers[$kind];

            return is_callable($a) ? $a($body) : $a;
        }
        public function abisUsage(string $since = ''): array { return self::$usage; }
        public function batchQueue(array $items): int { foreach ($items as $i) { self::$queued[] = $i; } return count($items); }
        public function batchCollect(string $purpose = ''): array { $d = self::$done; self::$done = []; return $d; }
    }
}

namespace {
    define('WHMCS', true);
    $vendor = getenv('SAHDEV_VENDOR') ?: dirname(__DIR__, 2) . '/sahdev-cloud/vendor/autoload.php';
    if (!is_file($vendor) || (!getenv('SAHDEV_BI_MYSQL_DB') && !extension_loaded('pdo_sqlite'))) { echo "SKIP: no illuminate/database at {$vendor}, or no pdo_sqlite\n"; exit(0); }
    require $vendor;
    $capsule = new Illuminate\Database\Capsule\Manager();
    $capsule->addConnection(getenv('SAHDEV_BI_MYSQL_DB')
        ? ['driver' => 'mysql', 'host' => '127.0.0.1', 'port' => (int) (getenv('SAHDEV_BI_MYSQL_PORT') ?: 3306), 'database' => getenv('SAHDEV_BI_MYSQL_DB'),
            'username' => 'root', 'password' => '', 'charset' => 'utf8', 'collation' => 'utf8_unicode_ci', 'prefix' => '', 'strict' => false]
        : ['driver' => 'sqlite', 'database' => ':memory:']);
    $capsule->setAsGlobal();
    class_alias(Illuminate\Database\Capsule\Manager::class, 'WHMCS\Database\Capsule');
    error_reporting(E_ALL);
    set_error_handler(function ($level, $message, $file, $line) { throw new ErrorException($message, 0, $level, $file, $line); });

    $root = dirname(__DIR__);
    foreach (['DiagnosticLock', 'Abis', 'AbisCopy', 'AbisDb', 'AbisGuard', 'AbisFacts', 'AbisCards', 'AbisAsk', 'AbisDrafts', 'AbisSim', 'AbisPage'] as $class) {
        require_once $root . '/lib/' . $class . '.php';
    }

    use SahdevCloud\Lib\Abis;
    use SahdevCloud\Lib\AbisAsk;
    use SahdevCloud\Lib\AbisCards;
    use SahdevCloud\Lib\AbisCopy;
    use SahdevCloud\Lib\AbisDb;
    use SahdevCloud\Lib\AbisDrafts;
    use SahdevCloud\Lib\AbisFacts;
    use SahdevCloud\Lib\AbisGuard;
    use SahdevCloud\Lib\AbisPage;
    use SahdevCloud\Lib\AbisSim;
    use SahdevCloud\Lib\Cloud\CloudProvider;
    use WHMCS\Database\Capsule;

    $failures = 0;
    $passes = 0;
    function check($cond, string $label): void
    {
        global $failures, $passes;
        if ($cond) { $passes++; echo "  [PASS] {$label}\n"; } else { $failures++; echo "  [FAIL] {$label}\n"; }
    }
    function wh(string $name) { return Capsule::connection()->select('SELECT * FROM ' . Abis::t($name) . ' ORDER BY id'); }
    function ids(string $name): array { return array_map(function ($r) { return (int) $r->id; }, wh($name)); }
    function run_copy(bool $force = false): array { do { $s = AbisCopy::tick(5, $force); $force = false; } while ($s['state'] === 'running'); return $s; }
    function day(int $ago): string { return date('Y-m-d H:i:s', time() - $ago * 86400); }

    // ── A small WHMCS: the tables ABIS copies, with the secret columns WHMCS really has ───────────────────
    $s = Capsule::schema();
    foreach (array_map(function ($d) { return $d[0]; }, AbisCopy::MAP) as $table) { $s->dropIfExists($table); }
    foreach (array_keys(AbisCopy::MAP) as $name) { $s->dropIfExists(Abis::PREFIX . $name); }
    $s->dropIfExists(Abis::PREFIX . 'cards');
    $s->dropIfExists(Abis::KV);
    $s->dropIfExists('tblsahdevcli_settings');
    $s->create('tblsahdevcli_settings', function ($t) { $t->increments('id'); $t->boolean('abis')->default(0); });
    Capsule::table('tblsahdevcli_settings')->insert(['id' => 1, 'abis' => 1]);
    $s->create('tblcurrencies', function ($t) { $t->increments('id'); $t->string('code'); $t->string('prefix')->default(''); $t->string('suffix')->default(''); $t->integer('format')->default(1); $t->decimal('rate', 10, 5)->default(1); $t->boolean('default')->default(0); });
    $s->create('tblclients', function ($t) { $t->increments('id'); $t->string('firstname'); $t->string('lastname')->default(''); $t->string('companyname')->default(''); $t->string('email')->default(''); $t->string('country')->default('US'); $t->integer('currency')->default(1); $t->string('status')->default('Active'); $t->date('datecreated')->nullable(); $t->string('password')->default(''); $t->string('cardnum')->default(''); $t->string('securityqans')->default(''); });
    $s->create('tblproducts', function ($t) { $t->increments('id'); $t->string('type')->default('hostingaccount'); $t->integer('gid')->default(1); $t->string('name'); $t->string('paytype')->default('recurring'); $t->string('configoption1')->default(''); });
    $s->create('tblservers', function ($t) { $t->increments('id'); $t->string('name'); $t->string('type')->default('cpanel'); $t->string('password')->default(''); $t->text('accesshash')->nullable(); });
    $s->create('tblhosting', function ($t) { $t->increments('id'); $t->integer('userid'); $t->integer('packageid'); $t->integer('server')->default(0); $t->date('regdate')->nullable(); $t->string('domain')->default(''); $t->decimal('amount', 16, 2)->default(0); $t->string('billingcycle')->default('Monthly'); $t->string('domainstatus')->default('Active'); $t->date('termination_date')->nullable(); $t->string('username')->default(''); $t->string('password')->default(''); });
    $s->create('tblinvoices', function ($t) { $t->increments('id'); $t->integer('userid'); $t->date('date'); $t->date('duedate')->nullable(); $t->dateTime('datepaid')->nullable(); $t->decimal('total', 16, 2)->default(0); $t->string('status')->default('Unpaid'); });
    $s->create('tblinvoiceitems', function ($t) { $t->increments('id'); $t->integer('invoiceid'); $t->integer('userid'); $t->string('type')->default(''); $t->integer('relid')->default(0); $t->text('description')->nullable(); $t->decimal('amount', 16, 2)->default(0); });
    $s->create('tblaccounts', function ($t) { $t->increments('id'); $t->integer('userid'); $t->integer('currency')->default(0); $t->string('gateway')->default(''); $t->dateTime('date'); $t->decimal('amountin', 16, 2)->default(0); $t->decimal('fees', 16, 2)->default(0); $t->decimal('amountout', 16, 2)->default(0); $t->decimal('rate', 16, 5)->default(1); $t->string('transid')->default(''); $t->integer('invoiceid')->default(0); });
    $s->create('tblticketdepartments', function ($t) { $t->increments('id'); $t->string('name'); $t->string('email')->default(''); $t->string('password')->default(''); $t->string('hidden')->default(''); });
    $s->create('tbltickets', function ($t) { $t->increments('id'); $t->string('tid'); $t->integer('did')->default(1); $t->integer('userid')->default(0); $t->string('name')->default(''); $t->string('email')->default(''); $t->string('c')->default(''); $t->string('ipaddress')->default(''); $t->dateTime('date'); $t->string('title'); $t->text('message'); $t->string('status')->default('Open'); $t->string('admin')->default(''); $t->dateTime('lastreply')->nullable(); });
    $s->create('tblticketreplies', function ($t) { $t->increments('id'); $t->integer('tid'); $t->integer('userid')->default(0); $t->string('email')->default(''); $t->dateTime('date'); $t->text('message'); $t->string('admin')->default(''); $t->integer('rating')->default(0); });
    $s->create('tblticketnotes', function ($t) { $t->increments('id'); $t->integer('ticketid'); $t->string('admin')->default(''); $t->dateTime('date'); $t->text('message'); });
    $s->create('tblknowledgebase', function ($t) { $t->increments('id'); $t->string('title'); $t->text('article'); $t->integer('views')->default(0); });
    $s->create('tblemails', function ($t) { $t->increments('id'); $t->integer('userid'); $t->string('subject'); $t->text('message'); $t->dateTime('date'); });

    Capsule::table('tblcurrencies')->insert([['id' => 1, 'code' => 'USD', 'prefix' => '$', 'rate' => 1, 'default' => 1], ['id' => 2, 'code' => 'INR', 'prefix' => 'Rs', 'rate' => 90, 'default' => 0]]);
    Capsule::table('tblclients')->insert([
        ['id' => 1, 'firstname' => 'Asha', 'email' => 'asha@example.test', 'currency' => 1, 'password' => 'HASH-ONE', 'cardnum' => 'CARD-ONE', 'securityqans' => 'ANSWER-ONE', 'datecreated' => '2024-01-05'],
        ['id' => 2, 'firstname' => 'Ravi', 'email' => 'ravi@example.test', 'currency' => 2, 'password' => 'HASH-TWO', 'cardnum' => '', 'securityqans' => '', 'datecreated' => '2025-03-01'],
        ['id' => 3, 'firstname' => 'Mina', 'email' => 'mina@example.test', 'currency' => 1, 'password' => 'HASH-THREE', 'cardnum' => '', 'securityqans' => '', 'datecreated' => '2026-02-01'],
    ]);
    Capsule::table('tblproducts')->insert([['id' => 1, 'name' => 'Starter'], ['id' => 2, 'name' => 'Business']]);
    Capsule::table('tblservers')->insert(['id' => 1, 'name' => 'web1', 'password' => 'SERVER-PASS', 'accesshash' => 'SERVER-HASH']);
    Capsule::table('tblhosting')->insert([
        ['id' => 1, 'userid' => 1, 'packageid' => 1, 'amount' => 10, 'billingcycle' => 'Monthly', 'domainstatus' => 'Active', 'regdate' => '2024-01-05', 'termination_date' => null, 'password' => 'CPANEL-PASS'],
        ['id' => 2, 'userid' => 2, 'packageid' => 2, 'amount' => 10800, 'billingcycle' => 'Annually', 'domainstatus' => 'Active', 'regdate' => '2025-03-01', 'termination_date' => null, 'password' => ''],
        ['id' => 3, 'userid' => 3, 'packageid' => 1, 'amount' => 10, 'billingcycle' => 'Monthly', 'domainstatus' => 'Cancelled', 'regdate' => '2026-02-01', 'termination_date' => date('Y-m-d', time() - 20 * 86400), 'password' => ''],
    ]);
    Capsule::table('tblinvoices')->insert([['id' => 1, 'userid' => 1, 'date' => day(800), 'duedate' => day(790), 'total' => 10, 'status' => 'Paid'], ['id' => 2, 'userid' => 1, 'date' => day(40), 'duedate' => day(33), 'total' => 10, 'status' => 'Paid'], ['id' => 3, 'userid' => 2, 'date' => day(10), 'duedate' => day(5), 'total' => 10800, 'status' => 'Unpaid']]);
    Capsule::table('tblinvoiceitems')->insert([['id' => 1, 'invoiceid' => 1, 'userid' => 1, 'amount' => 10], ['id' => 2, 'invoiceid' => 2, 'userid' => 1, 'amount' => 10], ['id' => 3, 'invoiceid' => 3, 'userid' => 2, 'amount' => 10800]]);
    Capsule::table('tblaccounts')->insert([['id' => 1, 'userid' => 1, 'date' => day(800), 'amountin' => 10, 'rate' => 1, 'transid' => 'TXN-OLD', 'invoiceid' => 1], ['id' => 2, 'userid' => 1, 'date' => day(40), 'amountin' => 10, 'rate' => 1, 'transid' => 'TXN-NEW', 'invoiceid' => 2], ['id' => 3, 'userid' => 2, 'date' => day(9), 'amountin' => 9000, 'rate' => 90, 'transid' => 'TXN-INR', 'invoiceid' => 0]]);
    Capsule::table('tblticketdepartments')->insert([['id' => 1, 'name' => 'Support', 'email' => 'support@example.test', 'password' => 'MAILBOX-PASS'], ['id' => 2, 'name' => 'Billing', 'email' => '', 'password' => '']]);
    Capsule::table('tbltickets')->insert([
        ['id' => 1, 'tid' => 'OLD001', 'did' => 1, 'userid' => 1, 'c' => 'ACCESSKEY1', 'ipaddress' => '203.0.113.9', 'date' => day(800), 'title' => 'Old question', 'message' => 'Very old.', 'status' => 'Closed', 'lastreply' => day(799)],
        ['id' => 2, 'tid' => 'EML002', 'did' => 1, 'userid' => 1, 'c' => 'ACCESSKEY2', 'ipaddress' => '203.0.113.9', 'date' => day(200), 'title' => 'Email not sending', 'message' => 'My mail is stuck in the queue.', 'status' => 'Closed', 'lastreply' => day(199)],
        ['id' => 3, 'tid' => 'SSL003', 'did' => 1, 'userid' => 2, 'c' => 'ACCESSKEY3', 'ipaddress' => '', 'date' => day(30), 'title' => 'SSL certificate expired', 'message' => 'The padlock is gone.', 'status' => 'Closed', 'lastreply' => day(29)],
        ['id' => 4, 'tid' => 'INV004', 'did' => 2, 'userid' => 2, 'c' => 'ACCESSKEY4', 'ipaddress' => '', 'date' => day(1), 'title' => 'Invoice question', 'message' => 'Why is my invoice higher?', 'status' => 'Open', 'lastreply' => day(1)],
    ]);
    Capsule::table('tblticketreplies')->insert([
        ['id' => 1, 'tid' => 1, 'date' => day(799), 'message' => 'Old answer.', 'admin' => 'Dev'],
        ['id' => 2, 'tid' => 2, 'date' => day(199), 'message' => 'The mail queue was full. We cleared it and raised the hourly limit.', 'admin' => 'Dev'],
        ['id' => 3, 'tid' => 3, 'date' => day(29), 'message' => 'AutoSSL had failed on a DNS record. We fixed the record and ran AutoSSL again.', 'admin' => 'Dev'],
    ]);
    Capsule::table('tblticketnotes')->insert(['id' => 1, 'ticketid' => 2, 'admin' => 'Dev', 'date' => day(199), 'message' => 'Exim queue had 4000 frozen messages.']);
    Capsule::table('tblknowledgebase')->insert(['id' => 1, 'title' => 'How to renew an SSL certificate', 'article' => 'Run AutoSSL.']);
    Capsule::table('tblemails')->insert(['id' => 1, 'userid' => 1, 'subject' => 'Invoice Payment Confirmation', 'message' => 'BODY-MUST-STAY-BEHIND', 'date' => day(3)]);

    // ── Setup ───────────────────────────────────────────────────────────────────────────────
    echo "Setup\n";
    Abis::ensureSchema();
    check(Abis::unlocked(), 'the add-on switch is read from the settings');
    check(Abis::db() === null && AbisCopy::tick(1)['state'] === 'never', 'nothing is copied before a warehouse is set up');
    $size = AbisDb::size();
    check($size['ranges'][0]['tickets'] === 3 && $size['ranges'][2]['tickets'] === 4, 'the size check counts tickets per range: 3 in 12 months, 4 in all');
    check(AbisDb::connect('mysql')['status'] === 'error' && AbisDb::connect('bad name;')['status'] === 'error', 'a system database and a bad name are refused');
    check(AbisDb::same()['status'] === 'success' && Abis::db()['route'] === 'same', 'the warehouse inside the WHMCS database is set up');
    check(AbisDb::same()['status'] === 'error', 'a second warehouse is refused');
    foreach (AbisCopy::MAP as $name => $def) {
        foreach ($def[1] as $column) {
            if (preg_match(AbisCopy::NEVER, $column)) { check(false, "MAP lists a column that is never copied: {$name}.{$column}"); }
        }
    }

    // ── The copy ────────────────────────────────────────────────────────────────────────────
    echo "Copy\n";
    $state = run_copy();
    check($state['state'] === 'idle' && $state['upto'] !== '', 'the first copy finishes and says up to when');
    $client = (array) wh('clients')[0];
    check(count(wh('clients')) === 3 && $client['email'] === 'asha@example.test', 'clients are copied in full');
    check(!array_key_exists('password', $client) && !array_key_exists('cardnum', $client) && !array_key_exists('securityqans', $client), 'no password, card or security answer column exists in the warehouse');
    $all = json_encode([wh('clients'), wh('services'), wh('servers'), wh('departments'), wh('tickets'), wh('payments')]);
    check(strpos($all, 'HASH-') === false && strpos($all, 'CPANEL-PASS') === false && strpos($all, 'SERVER-') === false && strpos($all, 'MAILBOX-PASS') === false && strpos($all, 'ACCESSKEY') === false && strpos($all, 'TXN-') === false && strpos($all, '203.0.113.9') === false, 'no secret value reached the warehouse');
    check(ids('tickets') === [2, 3, 4], 'tickets: only the last 12 months');
    check(ids('replies') === [2, 3] && ids('notes') === [1], 'replies and notes: only those of copied tickets');
    check(ids('invoices') === [2, 3] && ids('invoice_items') === [2, 3] && ids('payments') === [2, 3], 'invoices, their lines and payments: only the last 12 months');
    check(!AbisCopy::columns('emails'), 'the History pack is off: no email log');

    Capsule::table('tbltickets')->insert(['id' => 5, 'tid' => 'NEW005', 'did' => 1, 'userid' => 3, 'date' => day(0), 'title' => 'Website down', 'message' => 'Error 500.', 'status' => 'Open', 'lastreply' => day(0)]);
    Capsule::table('tblticketreplies')->insert(['id' => 4, 'tid' => 1, 'date' => day(0), 'message' => 'A late reply on a ticket older than the range.', 'admin' => '']);
    AbisCopy::tick(5);
    check(ids('tickets') === [2, 3, 4, 5], 'a new ticket arrives on the next run');

    Capsule::table('tbltickets')->where('id', 3)->update(['status' => 'Answered']);
    Capsule::table('tbltickets')->where('id', 4)->delete();
    Capsule::table('tblticketnotes')->insert(['id' => 2, 'ticketid' => 4, 'admin' => 'Dev', 'date' => day(0), 'message' => 'Note on a ticket that is then deleted.']);
    AbisCopy::tick(5);
    Capsule::table('tblticketnotes')->where('ticketid', 4)->delete();
    Capsule::table('tblclients')->where('id', 3)->update(['status' => 'Closed']);
    $marks = Abis::get('marks');
    Abis::set('marks', ['recent' => '2000-01-01', 'whole' => 0] + $marks);
    run_copy();
    run_copy();
    check(ids('tickets') === [2, 3, 5] && wh('tickets')[1]->status === 'Answered', 'the nightly run carries a changed ticket and a deleted one');
    check(wh('clients')[2]->status === 'Closed', 'the hourly run carries a changed client');

    Abis::saveSettings(['months' => 0, 'history' => 1]);
    run_copy();
    check(ids('tickets') === [1, 2, 3, 5] && ids('replies') === [1, 2, 3, 4] && ids('notes') === [1] && ids('payments') === [1, 2, 3], 'a longer range brings the older records, and the full run drops the note of the deleted ticket');
    $mail = (array) wh('emails')[0];
    check($mail['subject'] === 'Invoice Payment Confirmation' && !array_key_exists('message', $mail), 'the History pack copies the email log without its body');
    Abis::saveSettings(['months' => 12]);
    run_copy();
    check(ids('tickets') === [2, 3, 5] && ids('replies') === [2, 3] && ids('payments') === [2, 3], 'a shorter range removes what is outside it, also a late reply on a ticket older than the range');
    check(Capsule::table('tbltickets')->count() === 4 && Capsule::table('tblclients')->where('password', 'HASH-ONE')->exists(), 'WHMCS itself is untouched');

    // ── The guard on AI-written queries ─────────────────────────────────────────────────────────
    echo "Guard\n";
    $ok = AbisGuard::check('SELECT t.status AS status, COUNT(*) AS n FROM tickets t JOIN clients c ON c.id = t.userid GROUP BY t.status');
    check($ok['ok'] && strpos($ok['sql'], Abis::PREFIX . 'tickets') !== false && strpos($ok['sql'], Abis::PREFIX . 'clients') !== false && substr($ok['sql'], -9) === 'LIMIT 200', 'a SELECT on warehouse tables passes, with the real names and a row limit');
    check(AbisGuard::check("SELECT COUNT(*) FROM tickets WHERE title = 'please delete; drop table'")['ok'], 'words inside a quoted value are not commands');
    check(strpos(AbisGuard::check('SELECT id FROM tickets LIMIT 99999')['sql'], 'LIMIT 200') !== false, 'a larger limit is cut to 200');
    check(AbisGuard::check('WITH m AS (SELECT userid, COUNT(*) AS n FROM tickets GROUP BY userid) SELECT * FROM m')['ok'], 'a query may name its own sub-query');
    $bad = [
        'the WHMCS table itself' => 'SELECT password FROM tblclients',
        'a WHMCS table after a comma' => 'SELECT * FROM tickets t JOIN clients c ON c.id = t.userid, tblclients x',
        'a table that is not in the warehouse' => 'SELECT * FROM secrets',
        'another module\'s table' => 'SELECT * FROM mod_licenses',
        'a second statement' => 'SELECT 1 FROM tickets; DELETE FROM tickets',
        'a write' => 'UPDATE tickets SET status = 1',
        'a write inside WITH' => 'WITH x AS (SELECT 1) DELETE FROM tickets',
        'a file' => "SELECT title FROM tickets INTO OUTFILE '/tmp/x'",
        'a comment that hides the rest' => 'SELECT 1 FROM tickets -- x',
        'a system schema' => 'SELECT * FROM information_schema.tables',
        'a quoted name' => 'SELECT * FROM `tblclients`',
        'a wait' => 'SELECT SLEEP(10) FROM tickets',
        'a comma join' => 'SELECT * FROM tickets, clients',
        'an open quote' => "SELECT * FROM tickets WHERE title = 'x",
        'no SELECT' => 'SHOW TABLES',
        'the text of tickets' => 'SELECT t.message FROM tickets t',
        'the text of replies, in a condition' => "SELECT COUNT(*) AS n FROM replies r WHERE r.message LIKE '%password%'",
        'staff notes on tickets' => 'SELECT COUNT(*) AS n FROM notes n',
        'the activity log' => 'SELECT a.description FROM activity a',
        'a function that changes the session' => 'SELECT LAST_INSERT_ID(5) FROM tickets t',
        'a function that tells about the server' => 'SELECT UUID_SHORT() FROM tickets t',
        'a function that waits' => "SELECT WAIT_FOR_EXECUTED_GTID_SET('x', 3600) FROM tickets t",
        'a join by another word' => 'SELECT * FROM tickets t STRAIGHT_JOIN clients c ON c.id = t.userid',
        'a query that feeds itself' => 'WITH RECURSIVE n AS (SELECT 1 AS i UNION ALL SELECT i + 1 FROM n) SELECT COUNT(*) FROM n',
    ];
    check(AbisGuard::check("SELECT SUBSTR(t.date, 1, 7) AS month, COUNT(*) AS tickets, ROUND(AVG(IF(t.status = 'Closed', 1, 0)) * 100) AS closed_percent FROM tickets t WHERE t.status IN ('Open', 'Closed') AND EXISTS (SELECT 1 FROM clients c WHERE c.id = t.userid) GROUP BY SUBSTR(t.date, 1, 7)")['ok'], 'the usual functions and keywords pass');
    check(strpos(AbisAsk::schema(), 'message') === false && strpos(AbisAsk::schema(), 'notes(') === false && strpos(AbisAsk::schema(), 'tickets(id') !== false, 'the AI is not offered the text of tickets or the staff notes');
    check(!in_array('username', AbisCopy::columns('services'), true), 'the login name of a hosting account is not copied');
    foreach ($bad as $label => $sql) {
        check(!AbisGuard::check($sql)['ok'], 'refused: ' . $label);
    }
    $ran = AbisGuard::run($ok['sql']);
    check($ran['cols'] === ['status', 'n'] && count($ran['rows']) === 3, 'a checked query runs and returns its rows');

    // ── Dashboards ──────────────────────────────────────────────────────────────────────────
    echo "Dashboards\n";
    $dash = AbisFacts::dashboards();
    $tile = function (string $label) use (&$dash) { foreach ($dash['tiles'] as $t) { if ($t['label'] === $label) { return $t['value']; } } return null; };
    $blockOf = function (string $key) use (&$dash) { foreach ($dash['blocks'] as $b) { if ($b['key'] === $key) { return $b; } } return null; };
    // Asha pays $10 a month; Ravi pays Rs 10800 a year = Rs 900 a month = $10 at 90 to the dollar. The cancelled service counts for nothing.
    check($tile('Recurring revenue a month') === '$20.00', 'recurring revenue a month is $20.00 in the main currency');
    check($tile('Active services') === '2' && $tile('Active clients') === '2', 'active services and clients are counted');
    check($tile('Money in, last 30 days') === '$100.00', 'money in uses the rate saved with the payment (Rs 9000 at 90 = $100)');
    check($blockOf('tickets_department')['rows'][0] === ['Support', 3], 'tickets by department');
    check(count($blockOf('unpaid_age')['rows']) === 4 && $blockOf('unpaid_age')['rows'][1][1]['v'] === 120.0, 'the unpaid invoice (Rs 10800 = $120) is in "up to 30 days late"');

    // ── Reading tickets ─────────────────────────────────────────────────────────────────────
    echo "Reading\n";
    check(AbisCards::tick(5)['sent'] === 0 && CloudProvider::$queued === [], 'no ticket is sent before an amount is approved');
    $quote = AbisCards::quote();
    check($quote['status'] === 'success' && $quote['tickets'] === 2 && $quote['usd'] === 0.01, 'the quote counts the closed and quiet tickets (2) at the rate from Cloud');
    check(AbisCards::approve(0, 1)['status'] === 'error', 'an amount of 0 is refused');
    AbisCards::approve(0.01, 1); // room for exactly one ticket at $6 per 1,000
    check(AbisCards::tick(5)['sent'] === 1 && count(CloudProvider::$queued) === 1, 'reading stops at the approved amount: 1 ticket sent');
    AbisCards::approve(1, 1);
    AbisCards::tick(5);
    $refs = array_map(function ($i) { return $i['ref']; }, CloudProvider::$queued);
    sort($refs);
    check($refs === ['abis:2', 'abis:3'], 'after a second approval the other ticket follows; the open ticket of today is not read');
    $sent = json_encode(CloudProvider::$queued);
    check(strpos($sent, 'Exim queue had 4000 frozen messages') !== false && strpos($sent, 'asha@example.test') === false && strpos($sent, 'Asha') === false, 'the ticket text goes with the staff note, without the client\'s name or address');
    check(AbisCards::tick(5)['sent'] === 0, 'a ticket at Cloud is not sent twice');
    CloudProvider::$done = [
        ['ref' => 'abis:2', 'status' => 'done', 'summary' => '```json' . "\n" . '{"topic":"Email not sending","problem":"Outgoing mail was stuck in the queue.","cause":"The mail queue was full of frozen messages.","fix":"Cleared the queue and raised the hourly limit.","mood":"worried","solved":true}' . "\n" . '```', 'error' => null],
        ['ref' => 'abis:3', 'status' => 'done', 'summary' => '{"topic":"ssl certificate","problem":"The SSL certificate had expired.","cause":"AutoSSL failed on a DNS record.","fix":"Fixed the DNS record and ran AutoSSL again.","mood":"calm","solved":true}', 'error' => null],
        ['ref' => 'other:9', 'status' => 'done', 'summary' => 'not ours', 'error' => null],
    ];
    check(AbisCards::tick(5)['collected'] === 2 && AbisCards::state()['read'] === 2, 'finished cards are written');
    $found = AbisCards::search('mail queue stuck');
    check(count($found) === 1 && $found[0]['id'] === 2 && $found[0]['topic'] === 'email not sending', 'a card is found again by its words');
    check(AbisCards::parse('no json here') === null && AbisCards::parse('{"topic":"x"}') === null, 'text that is not a card is not saved as one');
    Capsule::table('tblticketreplies')->insert(['id' => 5, 'tid' => 3, 'date' => day(0), 'message' => 'It expired again.', 'admin' => '']);
    Capsule::table('tbltickets')->where('id', 3)->update(['lastreply' => date('Y-m-d H:i:s'), 'status' => 'Closed']);
    Abis::set('marks', ['recent' => '2000-01-01'] + Abis::get('marks'));
    run_copy();
    CloudProvider::$queued = [];
    AbisCards::tick(5);
    check(count(CloudProvider::$queued) === 1 && CloudProvider::$queued[0]['ref'] === 'abis:3', 'a ticket with a later reply is read again');
    CloudProvider::$done = [['ref' => 'abis:3', 'status' => 'done', 'summary' => '{"topic":"ssl certificate","problem":"The SSL certificate expired twice.","cause":"AutoSSL failed on a DNS record.","fix":"Fixed the DNS record and ran AutoSSL again.","mood":"upset","solved":true}', 'error' => null]];
    AbisCards::tick(5);
    CloudProvider::$usage['spent_usd'] = 5.0;
    Abis::set('cache:usage', null);
    Capsule::table('tbltickets')->where('id', 5)->update(['status' => 'Closed']);
    run_copy(true);
    CloudProvider::$queued = [];
    check(AbisCards::tick(5)['sent'] === 0 && AbisCards::state()['paused'] !== '', 'when Cloud says the approved amount is spent, reading pauses');

    // ── Ask anything ────────────────────────────────────────────────────────────────────────
    echo "Ask\n";
    CloudProvider::$asked = [];
    CloudProvider::$answers['plan'] = ['type' => 'sql', 'title' => 'Tickets by status', 'sql' => 'SELECT status, COUNT(*) AS n FROM tickets GROUP BY status ORDER BY n DESC', 'model' => 'Claude Haiku 5.5'];
    $a = AbisAsk::ask('How many tickets are in each status?', 1);
    check($a['kind'] === 'table' && $a['cols'] === ['status', 'n'] && $a['rows'][0][1] === 3, 'a number question is answered by the query\'s own rows');
    $schema = CloudProvider::$asked[0]['schema'];
    check(strpos($schema, 'tickets(id, tid, did, userid') === 0 || strpos($schema, "\ntickets(id, tid, did, userid") !== false, 'the AI gets table and column names');
    check(strpos(json_encode(CloudProvider::$asked), 'asha@example.test') === false && strpos(json_encode(CloudProvider::$asked), 'Email not sending') === false, 'no record goes to the AI with a number question');
    CloudProvider::$answers['plan'] = ['type' => 'sql', 'sql' => 'SELECT password FROM tblclients', 'model' => 'Claude Haiku 5.5'];
    $a = AbisAsk::ask('Show me the client passwords', 1);
    check($a['kind'] === 'none' && !isset($a['rows']), 'a query the guard refuses is not run');
    CloudProvider::$answers['plan'] = ['type' => 'cards', 'search' => 'email queue', 'model' => 'Claude Haiku 5.5'];
    CloudProvider::$answers['answer'] = ['lines' => ['Outgoing mail was stuck because the mail queue was full.', 'This happened to 57 clients.'], 'model' => 'Claude Haiku 5.5'];
    $a = AbisAsk::ask('How did we fix email problems?', 1);
    check($a['kind'] === 'text' && $a['lines'] === ['Outgoing mail was stuck because the mail queue was full.'], 'a knowledge answer keeps what the cards say and drops a sentence with a number that is in no card');
    check($a['sources'][0]['id'] === 2, 'the tickets behind the answer are listed');
    Abis::saveSettings(['ask_sql' => 0]);
    CloudProvider::$answers['plan'] = ['type' => 'sql', 'sql' => 'SELECT COUNT(*) FROM tickets', 'model' => 'x'];
    check(AbisAsk::ask('How many tickets are there?', 1)['kind'] === 'none', 'with AI-written queries switched off, none is run');
    Abis::saveSettings(['ask_sql' => 1, 'ask_per_day' => 0]);
    check(AbisAsk::ask('How many tickets are there?', 1)['code'] === 'limit', 'the daily limit holds');
    Abis::saveSettings(['ask_per_day' => 50]);

    // ── Content drafts ──────────────────────────────────────────────────────────────────────
    echo "Drafts\n";
    $topics = AbisDrafts::topics();
    $byTopic = [];
    foreach ($topics as $t) { $byTopic[$t['topic']] = $t; }
    check($byTopic['ssl certificate']['article'] === 'How to renew an SSL certificate' && $byTopic['email not sending']['article'] === '', 'topics show which one already has a knowledge base article');
    check(AbisDrafts::draft('email not sending', 'article')['code'] === 'too_few', 'no draft from a single solved ticket');
    Capsule::connection()->statement('INSERT INTO ' . Abis::t('cards') . " (`id`, `day`, `topic`, `problem`, `cause`, `fix`, `solved`, `state`) VALUES (90, '2026-01-01', 'email not sending', 'Mail bounced.', 'SPF record was missing.', 'Added the SPF record.', 1, 'done')");
    CloudProvider::$asked = [];
    CloudProvider::$answers['draft'] = ['title' => 'Why email is not sending', 'body' => "Check the mail queue.\nCheck the SPF record.", 'model' => 'Claude Haiku 5.5'];
    $d = AbisDrafts::draft('email not sending', 'article');
    check($d['status'] === 'success' && $d['tickets'] === [90, 2] && count(CloudProvider::$asked[0]['facts']) === 2 && Capsule::table('tblknowledgebase')->count() === 1, 'a draft is written from the solved tickets and nothing is saved in WHMCS');

    // ── What-if ─────────────────────────────────────────────────────────────────────────────
    echo "What-if\n";
    $sim = AbisSim::run('price', ['product' => 0, 'rise' => 10, 'leave' => 0]);
    check($sim['tiles'][1]['value'] === '$20.00' && $sim['tiles'][2]['value'] === '$22.00' && $sim['tiles'][3]['value'] === '+$24.00', 'a 10% rise with nobody leaving: $20 a month becomes $22, +$24 a year');
    $sim = AbisSim::run('price', ['product' => 1, 'rise' => 100, 'leave' => 50]);
    check($sim['tiles'][0]['value'] === '1' && $sim['tiles'][2]['value'] === '$10.00', 'one product only: doubling the price with half leaving changes nothing');
    $sim = AbisSim::run('churn', ['less' => 100]);
    check($sim['status'] === 'success' && count($sim['blocks'][0]['rows']) === 12 && $sim['blocks'][0]['rows'][11][2] >= $sim['blocks'][0]['rows'][11][1], 'fewer services ending leaves more active after 12 months');
    check(AbisSim::run('staff', ['growth' => 100, 'minutes' => 60])['status'] === 'success' && AbisSim::run('nothing', [])['status'] === 'error', 'the staffing what-if runs, and an unknown one is refused');

    // ── The page ────────────────────────────────────────────────────────────────────────────
    echo "Page\n";
    $status = AbisPage::ajax(['op' => 'status'], 1);
    check($status['status'] === 'success' && $status['warehouse']['route'] === 'same' && $status['reading']['read'] === 3, 'the page status carries the warehouse, the copy and the reading');
    \SahdevCloud\Lib\PermissionService::$manage = false;
    check(AbisPage::ajax(['op' => 'approve', 'usd' => 5], 1)['code'] === 'forbidden' && AbisPage::ajax(['op' => 'remove'], 1)['code'] === 'forbidden' && AbisPage::ajax(['op' => 'dash'], 1)['status'] === 'success', 'without Manage Settings: no approval and no removal, the dashboards still open');
    \SahdevCloud\Lib\PermissionService::$manage = true;
    Capsule::table('tblsahdevcli_settings')->update(['abis' => 0]);
    check(isset(AbisPage::ajax(['op' => 'dash'], 1)['locked']) && isset(AbisPage::ajax(['op' => 'ask', 'q' => 'How many tickets?'], 1)['locked']) && AbisPage::ajax(['op' => 'size'], 1)['size']['ranges'][0]['tickets'] >= 3, 'without the add-on everything is locked except the size check');
    check(Abis::cron() === ['skipped' => true], 'without the add-on the cron does nothing');
    Capsule::table('tblsahdevcli_settings')->update(['abis' => 1]);
    check(AbisCopy::forgetClient(1) > 0 && !in_array(2, ids('tickets'), true) && !in_array(2, array_column(AbisCards::search('mail queue stuck'), 'id'), true) && Capsule::table('tblclients')->where('id', 1)->exists(), '"Remove this client" takes their records and ticket notes out of the warehouse only');
    check(AbisPage::ajax(['op' => 'remove'], 1)['warehouse'] === null && !Capsule::schema()->hasTable(Abis::PREFIX . 'tickets') && !Capsule::schema()->hasTable(Abis::PREFIX . 'cards') && Capsule::table('tbltickets')->count() === 4, 'removing the warehouse drops its tables and leaves WHMCS as it was');

    // ── A database of its own (MySQL and MariaDB only) ──────────────────────────────────────────────
    if (Abis::mysql()) {
        echo "Own database\n";
        $db = Capsule::connection();
        $own = $db->getDatabaseName() . '_abis';
        $other = $db->getDatabaseName() . '_other';
        $db->statement('DROP DATABASE IF EXISTS `' . $own . '`');
        $db->statement('DROP DATABASE IF EXISTS `' . $other . '`');
        $db->statement('CREATE DATABASE `' . $other . '`');
        $db->statement('CREATE TABLE `' . $other . '`.`clients` (id INT, secret VARCHAR(20))');
        $db->statement('INSERT INTO `' . $other . "`.`clients` VALUES (1, 'NOT-OURS')");
        check(AbisDb::connect($other)['code'] === 'not_empty', 'a database with tables that are not ours is refused');
        check(AbisDb::connect($db->getDatabaseName())['status'] === 'error' && AbisDb::connect('no_such_database_here')['code'] === 'not_found', 'the WHMCS database itself and a database that is not there are refused');
        check(AbisDb::create($own)['status'] === 'success' && Abis::db() === ['route' => 'own', 'name' => $own, 'at' => Abis::db()['at']], 'Sahdev creates the database and takes it as the warehouse');
        AbisCopy::reset();
        $state = run_copy();
        check($state['state'] === 'idle' && (int) $db->selectOne('SELECT COUNT(*) AS n FROM `' . $own . '`.`tickets`')->n === 3 && !Capsule::schema()->hasTable(Abis::PREFIX . 'tickets'), 'the copy lands in the other database, not in WHMCS');
        $columns = array_map(function ($r) { return $r->c; }, $db->select('SELECT column_name AS c FROM information_schema.COLUMNS WHERE table_schema = ? AND table_name = ?', [$own, 'clients']));
        check(in_array('email', $columns, true) && !in_array('password', $columns, true) && !in_array('cardnum', $columns, true), 'the warehouse table has no password or card column');
        $q = AbisGuard::check('SELECT COUNT(*) AS n FROM tickets');
        check($q['ok'] && strpos($q['sql'], '`' . $own . '`.`tickets`') !== false && AbisGuard::run($q['sql'])['rows'][0][0] === 3, 'a checked query reads the other database');
        check(!AbisGuard::check('SELECT * FROM ' . $other . '.clients')['ok'] && !AbisGuard::check('SELECT * FROM tickets t JOIN clients c ON c.id = t.userid JOIN ' . $other . '.clients x ON x.id = c.id')['ok'], 'a query cannot name a table in another database');
        $with = AbisGuard::check('WITH m AS (SELECT t.userid FROM tickets t) SELECT COUNT(*) AS n FROM m');
        check($with['ok'] && AbisGuard::run($with['sql'])['rows'][0][0] === 3, 'a query that starts with WITH runs under the time limit too');
        $slow = AbisGuard::check('WITH a AS (SELECT t.id FROM tickets t UNION ALL SELECT r.id FROM replies r UNION ALL SELECT c.id FROM clients c UNION ALL SELECT i.id FROM invoices i) SELECT COUNT(*) AS n FROM a JOIN a b JOIN a c JOIN a d JOIN a e JOIN a f JOIN a g JOIN a h JOIN a i JOIN a j JOIN a k');
        $began = microtime(true);
        try {
            AbisGuard::run($slow['sql']);
            $stopped = false;
        } catch (\Throwable $e) {
            $stopped = true;
        }
        check($slow['ok'] && $stopped && microtime(true) - $began < AbisGuard::SECONDS + 6, 'a query that would run for hours is stopped by the server at the time limit');
        check(AbisGuard::check('SELECT COUNT(*) AS n FROM tickets t WHERE t.status = "Closed"')['ok'], 'double quotes are a text on a server in the usual mode');
        $mode = (string) $db->selectOne('SELECT @@SESSION.sql_mode AS m')->m;
        $db->statement("SET SESSION sql_mode = CONCAT(@@SESSION.sql_mode, ',ANSI_QUOTES')");
        check(!AbisGuard::check('SELECT * FROM ("tbladmins")')['ok'] && !AbisGuard::check('SELECT * FROM ("mysql"."user")')['ok'] && !AbisGuard::check('SELECT COUNT(*) AS n FROM tickets t WHERE t.status = "Closed"')['ok']
            && AbisGuard::check("SELECT COUNT(*) AS n FROM tickets t WHERE t.status = 'Closed'")['ok'], 'on a server that reads double quotes as a name, a query with double quotes is refused');
        $db->statement('SET SESSION sql_mode = ?', [$mode]);
        try {
            $db->statement('START TRANSACTION READ ONLY');
            $db->statement('DELETE FROM `' . $own . '`.`tickets`');
            $wrote = true;
        } catch (\Throwable $e) {
            $wrote = false;
        }
        $db->statement('ROLLBACK');
        check(!$wrote, 'the server refuses a write inside the read-only transaction a query runs in');
        AbisCards::ensureTable();
        check(Abis::get('cards_fulltext') === 1, 'the cards table has full-text search');
        $db->statement('INSERT INTO ' . Abis::t('cards') . " (`id`, `day`, `topic`, `problem`, `cause`, `fix`, `solved`, `state`) VALUES (2, '2026-06-01', 'email not sending', 'Outgoing mail was stuck in the queue.', 'The queue was full.', 'Cleared the queue.', 1, 'done'), (3, '2026-11-01', 'ssl certificate', 'The certificate expired.', 'AutoSSL failed.', 'Ran AutoSSL again.', 1, 'done')");
        $found = AbisCards::search('certificate expired autossl');
        check($found && $found[0]['id'] === 3, 'full-text search finds the card');
        check(AbisDb::remove()['status'] === 'success' && !$db->select('SELECT table_name FROM information_schema.TABLES WHERE table_schema = ?', [$own]) && (bool) $db->select('SELECT schema_name FROM information_schema.SCHEMATA WHERE schema_name = ?', [$own]), 'removing the warehouse drops its tables and keeps the database');
        check($db->selectOne('SELECT secret AS s FROM `' . $other . '`.`clients`')->s === 'NOT-OURS', 'the other database was never touched');
        $db->statement('DROP DATABASE `' . $own . '`');
        $db->statement('DROP DATABASE `' . $other . '`');
    }

    echo "\n";
    echo $failures === 0 ? "PASS: all {$passes} checks\n" : "FAIL: {$failures} of " . ($passes + $failures) . " checks\n";
    exit($failures === 0 ? 0 : 1);
}
