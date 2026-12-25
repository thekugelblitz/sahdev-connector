<?php
/**
 * Offline regression, round 2 fixes in the business reports (BiClients, BiPricing, BiRevenue, BiProfit, BillingTrace):
 * r77/r79 findings cut off by a query limit are not cleared as fixed, r80 a start date that is not a real day,
 * r82 a price notice for a plan that reaches no service, r83 a promo code limited to some renewals,
 * r85 a credit for an unrelated "#12" is not the invoice's overpayment, r87 a server cost saved as 0 shows as 0,
 * r88 the "Clients lost" share counts only clients who were paying on the opening day.
 * Every check runs in its own PHP process on a fresh in-memory SQLite database.
 *
 *   php scratch/test_rated2_3.php
 */

namespace SahdevCloud\Lib {
    class ModuleLogger
    {
        public static $lines = [];
        public static function warning($ctx, $msg, $x = null) { self::$lines[] = "{$ctx}: {$msg}"; }
    }
}

namespace {
    use SahdevCloud\Lib\Bi;
    use SahdevCloud\Lib\BiClients;
    use SahdevCloud\Lib\BiPage;
    use SahdevCloud\Lib\BiPricing;
    use SahdevCloud\Lib\BiProfit;
    use SahdevCloud\Lib\BiRevenue;
    use SahdevCloud\Lib\BiSnapshot;
    use SahdevCloud\Lib\BillingTrace;
    use WHMCS\Database\Capsule;

    $checks = ['r77', 'r79', 'r80', 'r82', 'r83', 'r85', 'r87', 'r88'];
    $vendor = getenv('SAHDEV_VENDOR') ?: dirname(__DIR__, 2) . '/sahdev-cloud/vendor/autoload.php';
    if (!is_file($vendor) || !extension_loaded('pdo_sqlite')) { echo "SKIP: no illuminate/database at {$vendor}, or no pdo_sqlite\n"; exit(0); }

    if (!isset($argv[1])) {
        $failed = 0;
        foreach ($checks as $name) {
            $out = [];
            exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' ' . $name . ' 2>&1', $out, $code);
            echo implode("\n", $out) . "\n";
            if ($code !== 0) {
                $failed++;
                if (!$out) { echo "FAIL {$name}: exit {$code}\n"; }
            }
        }
        echo $failed ? "FAIL: {$failed} check(s)\n" : "ALL PASS\n";
        exit($failed ? 1 : 0);
    }

    define('WHMCS', true);
    require $vendor;
    $capsule = new Illuminate\Database\Capsule\Manager();
    $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
    $capsule->setAsGlobal();
    class_alias(Illuminate\Database\Capsule\Manager::class, 'WHMCS\Database\Capsule');
    error_reporting(E_ALL);
    set_error_handler(function ($level, $message, $file, $line) { throw new ErrorException($message, 0, $level, $file, $line); });
    $root = dirname(__DIR__);
    foreach (['DiagnosticLock', 'Bi', 'BiSnapshot', 'BiReports', 'BiRevenue', 'BiFindings', 'BiChecks', 'BiClients', 'BiClientReports', 'BiAi', 'BiBrief', 'BiProfit', 'BiPricing', 'BiIncome', 'BiAsk', 'BiSupport', 'BiGoals', 'BiPage', 'Cloud/CloudProvider', 'BillingTrace'] as $class) {
        require $root . '/lib/' . $class . '.php';
    }
    require __DIR__ . '/bi_fixture.php';

    function result(bool $ok, string $label): void
    {
        echo ($ok ? 'PASS ' : 'FAIL ') . $label . "\n";
        exit($ok ? 0 : 1);
    }
    function day(int $n): string { return date('Y-m-d', strtotime(($n >= 0 ? '+' : '') . $n . ' days')); }
    function callPrivate(string $class, string $method, array $args = [])
    {
        $m = new ReflectionMethod($class, $method);
        $m->setAccessible(true);
        return $m->invokeArgs(null, $args);
    }
    function shop(): void
    {
        bi_schema();
        Bi::ensureSchema();
        Capsule::table('tblcurrencies')->insert([['id' => 1, 'code' => 'USD', 'prefix' => '$', 'suffix' => ' USD', 'format' => 1, 'rate' => 1, 'default' => 1]]);
        Capsule::table('tblconfiguration')->insert(['setting' => 'CompanyName', 'value' => 'Example Host']);
    }
    function clients(int $n): void
    {
        $rows = [];
        for ($i = 1; $i <= $n; $i++) { $rows[] = ['id' => $i, 'firstname' => 'C' . $i, 'lastname' => 'Example', 'currency' => 1]; }
        foreach (array_chunk($rows, 200) as $c) { Capsule::table('tblclients')->insert($c); }
    }

    switch ($argv[1]) {
        case 'r77':
            shop();
            clients(1600);
            $rows = [];
            for ($i = 1; $i <= 1600; $i++) { $rows[] = ['id' => $i, 'userid' => $i, 'domainstatus' => 'Active', 'amount' => $i <= 1400 ? 100 + $i : 5000 + $i, 'billingcycle' => 'Annually', 'nextduedate' => day(10), 'packageid' => 0]; }
            foreach (array_chunk(array_slice($rows, 0, 1400), 100) as $c) { Capsule::table('tblhosting')->insert($c); }
            callPrivate(BiClients::class, 'renewals');
            foreach (array_chunk(array_slice($rows, 1400), 100) as $c) { Capsule::table('tblhosting')->insert($c); }
            callPrivate(BiClients::class, 'renewals');
            $cleared = Capsule::table(Bi::FINDINGS)->where('kind', 'renew_due')->where('state', 'cleared')->count();
            result($cleared === 0, "r77: renewals still due past the 1500-row read are not cleared as no longer due (cleared: {$cleared})");
            // no break: result() exits
        case 'r79':
            shop();
            clients(701);
            $dom = [];
            $id = 1;
            for ($u = 1; $u <= 600; $u++) { for ($k = 0; $k < 2; $k++) { $dom[] = ['id' => $id++, 'userid' => $u, 'domain' => "c{$u}-{$k}.example.com", 'status' => 'Active']; } }
            foreach (array_chunk($dom, 200) as $c) { Capsule::table('tbldomains')->insert($c); }
            callPrivate(BiClients::class, 'upgrades');
            $dom = [];
            for ($u = 601; $u <= 701; $u++) { for ($k = 0; $k < 3; $k++) { $dom[] = ['id' => $id++, 'userid' => $u, 'domain' => "c{$u}-{$k}.example.com", 'status' => 'Active']; } }
            foreach (array_chunk($dom, 200) as $c) { Capsule::table('tbldomains')->insert($c); }
            callPrivate(BiClients::class, 'upgrades');
            $cleared = Capsule::table(Bi::FINDINGS)->where('kind', 'up_domain_only')->where('state', 'cleared')->count();
            result($cleared === 0, "r79: domain-only clients past the 600-row read are not cleared as fixed (cleared: {$cleared})");
        case 'r80':
            shop();
            $bad = ((int) date('Y') + 1) . '-02-31';
            $from = callPrivate(BiPricing::class, 'plan', [Bi::view([]), ['from' => $bad]])['from'];
            $real = checkdate((int) substr($from, 5, 2), (int) substr($from, 8, 2), (int) substr($from, 0, 4));
            result($real && $from !== $bad, "r80: a start date of {$bad} is not kept (plan from: {$from})");
        case 'r82':
            shop();
            clients(1);
            Capsule::table('tblhosting')->insert([
                ['id' => 1, 'userid' => 1, 'domainstatus' => 'Active', 'amount' => 25, 'billingcycle' => 'One Time', 'nextduedate' => null, 'packageid' => 0],
                ['id' => 2, 'userid' => 1, 'domainstatus' => 'Active', 'amount' => 5, 'billingcycle' => 'Free Account', 'nextduedate' => null, 'packageid' => 0],
            ]);
            $none = BiPricing::noticeFacts([]) === null;
            Capsule::table('tblhosting')->insert(['id' => 3, 'userid' => 1, 'domainstatus' => 'Active', 'amount' => 10, 'billingcycle' => 'Monthly', 'nextduedate' => day(5), 'packageid' => 0]);
            $some = is_array(BiPricing::noticeFacts([]));
            result($none && $some, 'r82: no notice facts when only One Time / Free Account services are in scope, facts once a monthly one is');
        case 'r83':
            shop();
            Capsule::schema()->table('tblpromotions', function ($t) { $t->integer('recurfor')->default(0); });
            clients(1);
            Capsule::table('tblproducts')->insert(['id' => 1, 'name' => 'Plan A']);
            Capsule::table('tblpricing')->insert(['type' => 'product', 'currency' => 1, 'relid' => 1, 'monthly' => 10]);
            Capsule::table('tblpromotions')->insert([
                ['id' => 1, 'code' => 'THREEMONTHS', 'type' => 'Percentage', 'value' => 20, 'recurring' => 1, 'recurfor' => 3],
                ['id' => 2, 'code' => 'FOREVER', 'type' => 'Percentage', 'value' => 10, 'recurring' => 1, 'recurfor' => 0],
            ]);
            Capsule::table('tblhosting')->insert([
                ['id' => 1, 'userid' => 1, 'packageid' => 1, 'domainstatus' => 'Active', 'amount' => 8, 'billingcycle' => 'Monthly', 'nextduedate' => day(5), 'promoid' => 1],
                ['id' => 2, 'userid' => 1, 'packageid' => 1, 'domainstatus' => 'Active', 'amount' => 9, 'billingcycle' => 'Monthly', 'nextduedate' => day(5), 'promoid' => 2],
            ]);
            $r = BiPricing::report(Bi::view([]), ['show' => 'promos']);
            $off = null;
            foreach ($r['tiles'] as $t) { if ($t['key'] === 'off') { $off = $t['value']['v']; } }
            $offers = [];
            foreach ($r['sections'] as $s) { if (($s['key'] ?? '') === 'promos') { foreach ($s['rows'] as $row) { $offers[$row['code']['d']] = $row['offer']; } } }
            result(abs((float) $off - 1.0) < 0.001 && ($offers['THREEMONTHS'] ?? '') === '20% off, recurs 3 times' && ($offers['FOREVER'] ?? '') === '10% off, on every renewal',
                'r83: a 3-renewal code is not "on every renewal" and not counted as a lasting discount (off: ' . json_encode($off) . ', offers: ' . json_encode($offers) . ')');
        case 'r85':
            $line = function ($d, $a) { return (object) ['description' => $d, 'amount' => $a]; };
            $ticket = callPrivate(BillingTrace::class, 'creditedFor', [[$line('Goodwill credit, Ticket #12', '10.00'), $line('Credit for Order #12', '5.00')], 12]);
            $real = callPrivate(BillingTrace::class, 'creditedFor', [[$line('Invoice #12 Overpayment', '10.00'), $line('Invoice #120 Overpayment', '3.00')], 12]);
            result($ticket === 0 && $real === 1000, "r85: only lines naming Invoice #12 count as its credit (unrelated: {$ticket}, real: {$real} cents)");
        case 'r87':
            shop();
            Capsule::table('tblclients')->insert(['id' => 1, 'firstname' => 'Client', 'lastname' => 'One', 'companyname' => '', 'currency' => 1]);
            Capsule::table('tblproducts')->insert(['id' => 1, 'name' => 'Starter']);
            Capsule::table('tblservers')->insert(['id' => 1, 'name' => 'srv1', 'monthlycost' => 50]);
            Capsule::table('tblhosting')->insert(['id' => 1, 'userid' => 1, 'domain' => 'a.example.com', 'domainstatus' => 'Active', 'amount' => 10, 'billingcycle' => 'Monthly', 'packageid' => 1, 'server' => 1, 'regdate' => '2025-01-01', 'nextduedate' => '2030-01-01', 'username' => '']);
            for ($i = 0; $i < 8 && !BiSnapshot::tick(60, $i === 0)['done']; $i++);
            BiProfit::saveCosts([['scope' => 'server', 'ref' => '1', 'amount' => '0', 'months' => 1]], 1);
            Capsule::table('tblsahdevcli_settings')->update(['business_reports' => 1]);
            $a = BiPage::op('report', ['key' => 'profit', 'params' => ['show' => 'servers']], 1);
            $cell = null;
            foreach ($a['report']['sections'] ?? [] as $s) { if ($s['key'] === 'servers') { $cell = $s['rows'][0]['cost'] ?? null; } }
            result(($cell['d'] ?? '') === '$0.00 USD', 'r87: a server cost saved as 0 shows as $0.00, not "Not set" (cell: ' . json_encode($cell) . ')');
        case 'r88':
            shop();
            $d = function ($n) { return date('Y-m-d', strtotime("-$n days")); };
            foreach ([2, 3] as $c) {
                Capsule::table(Bi::MOVES)->insert(['day' => $d(7), 'client_id' => $c, 'currency_id' => 1, 'kind' => 'h', 'rel_id' => $c, 'move' => 'new', 'delta' => 10]);
                Capsule::table(Bi::MOVES)->insert(['day' => $d(3), 'client_id' => $c, 'currency_id' => 1, 'kind' => 'h', 'rel_id' => $c, 'move' => 'churn', 'delta' => -10]);
            }
            // Client 4 was paying on the opening day, left, came back and left again: lost once.
            foreach ([[6, 'churn', -10], [5, 'reactivation', 10], [4, 'churn', -10]] as $m) {
                Capsule::table(Bi::MOVES)->insert(['day' => $d($m[0]), 'client_id' => 4, 'currency_id' => 1, 'kind' => 'h', 'rel_id' => 4, 'move' => $m[1], 'delta' => $m[2]]);
            }
            Capsule::table(Bi::MOVES)->insert(['day' => $d(2), 'client_id' => 1, 'currency_id' => 1, 'kind' => 'h', 'rel_id' => 1, 'move' => 'churn', 'delta' => -10]);
            $view = ['mode' => 'actual', 'currency' => 1];
            $all = callPrivate(BiRevenue::class, 'lostCount', [$view, $d(10), $d(0)]);
            $start = callPrivate(BiRevenue::class, 'lostCount', [$view, $d(10), $d(0), true]);
            result($all === 4 && $start === 2, "r88: lost clients who were paying on the opening day: {$start} of {$all} lost in the period");
    }
    echo "FAIL unknown check {$argv[1]}\n";
    exit(1);
}
