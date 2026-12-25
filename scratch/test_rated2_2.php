<?php
/**
 * Offline regression, round 2 fixes in the business report checks (BiChecks):
 * r9 server list without owner field, r10 bigger plan after a group discount, r11/r12/r13/r15 findings cut off by
 * a query limit must stay open, r16 free service because of a promotion code is not lost money.
 *
 *   php scratch/test_rated2_2.php
 */

namespace SahdevCloud\Lib {
    class ModuleLogger
    {
        public static $lines = [];
        public static function warning($ctx, $msg, $x = null) { self::$lines[] = "{$ctx}: {$msg}"; }
    }
}

namespace {
    define('WHMCS', true);
    $vendor = getenv('SAHDEV_VENDOR') ?: dirname(__DIR__, 2) . '/sahdev-cloud/vendor/autoload.php';
    if (!is_file($vendor) || !extension_loaded('pdo_sqlite')) { echo "SKIP: no illuminate/database at {$vendor}, or no pdo_sqlite\n"; exit(0); }
    require $vendor;
    $capsule = new Illuminate\Database\Capsule\Manager();
    $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
    $capsule->setAsGlobal();
    class_alias(Illuminate\Database\Capsule\Manager::class, 'WHMCS\Database\Capsule');
    error_reporting(E_ALL);
    set_error_handler(function ($level, $message, $file, $line) { throw new ErrorException($message, 0, $level, $file, $line); });

    $root = dirname(__DIR__);
    foreach (['DiagnosticLock', 'Bi', 'BiSnapshot', 'BiReports', 'BiRevenue', 'BiFindings', 'BiChecks'] as $class) {
        require $root . '/lib/' . $class . '.php';
    }
    require __DIR__ . '/bi_fixture.php';

    use SahdevCloud\Lib\Bi;
    use SahdevCloud\Lib\BiChecks;
    use SahdevCloud\Lib\BiFindings;
    use WHMCS\Database\Capsule;

    $failures = 0;
    function check($cond, string $label): void
    {
        global $failures;
        if ($cond) { echo "  [PASS] {$label}\n"; } else { $failures++; echo "  [FAIL] {$label}\n"; }
    }
    function day(int $n): string { return date('Y-m-d', strtotime(($n >= 0 ? '+' : '') . $n . ' days')); }
    function found(string $kind, array $states = ['open']): array
    {
        $out = [];
        foreach (Capsule::table(Bi::FINDINGS)->where('kind', $kind)->whereIn('state', $states)->orderBy('ukey')->get() as $r) {
            $out[$r->ukey] = $r;
        }
        return $out;
    }
    function svc(int $id, int $client, int $product, string $status, float $amount, string $cycle, array $more = []): array
    {
        return $more + ['id' => $id, 'userid' => $client, 'packageid' => $product, 'server' => 0, 'regdate' => '2025-03-01', 'domain' => '',
            'domainstatus' => $status, 'amount' => $amount, 'billingcycle' => $cycle, 'nextduedate' => day(200), 'username' => '', 'promoid' => 0, 'diskusage' => 0];
    }
    function seed(string $kind, string $ukey): void
    {
        BiFindings::sync($kind, [['ukey' => $ukey, 'client_id' => 1, 'subject' => 'seed', 'amount' => 10, 'currency_id' => 1, 'per' => 'month', 'on' => day(-10)]]);
    }

    bi_schema();
    Bi::ensureSchema();
    Capsule::table('tblsahdevcli_settings')->update(['business_reports' => 1]);
    Capsule::table('tblcurrencies')->insert([['id' => 1, 'code' => 'USD', 'prefix' => '$', 'suffix' => ' USD', 'format' => 1, 'rate' => 1, 'default' => 1]]);
    Capsule::table('tblclientgroups')->insert([['id' => 2, 'groupname' => 'Partners', 'discountpercent' => 10]]);
    Capsule::table('tblclients')->insert([
        ['id' => 1, 'firstname' => 'Alpha', 'lastname' => 'Example', 'currency' => 1, 'groupid' => 0],
        ['id' => 2, 'firstname' => 'Beta', 'lastname' => 'Example', 'currency' => 1, 'groupid' => 2],
    ]);
    Capsule::table('tblproducts')->insert([
        ['id' => 1, 'name' => 'Starter', 'type' => 'hostingaccount', 'servertype' => 'cpanel', 'configoption1' => 'starter', 'paytype' => 'recurring'],
        ['id' => 2, 'name' => 'Plus', 'type' => 'hostingaccount', 'servertype' => 'cpanel', 'configoption1' => 'plus', 'paytype' => 'recurring'],
    ]);
    Capsule::table('tblpricing')->insert([
        ['type' => 'product', 'currency' => 1, 'relid' => 1, 'monthly' => 10, 'annually' => 100],
        ['type' => 'product', 'currency' => 1, 'relid' => 2, 'monthly' => 10, 'annually' => 100],
    ]);

    // r9: server 2 has no owner field on any account: nothing was looked at, so its old finding stays.
    Capsule::table('tblsahdevcli_server_telemetry')->insert([
        ['server_id' => 2, 'server_name' => 'web2', 'accounts_data_json' => json_encode(['ghost2' => ['user' => 'ghost2', 'domain' => 'ghost2.example.com', 'plan' => 'starter', 'suspended' => false]]), 'last_polled_at' => date('Y-m-d H:i:s', time() - 3600)],
        // r10: client 2 (10% group) pays 9.00 for Starter (list 10.00); the account is on package "plus", also 10.00 list.
        ['server_id' => 1, 'server_name' => 'web1', 'accounts_data_json' => json_encode(['beta1' => ['user' => 'beta1', 'domain' => 'beta.example.com', 'plan' => 'plus', 'owner' => 'root', 'suspended' => false]]), 'last_polled_at' => date('Y-m-d H:i:s', time() - 3600)],
    ]);
    seed('srv_unbilled', 'srv_unbilled:2:ghost2');
    Capsule::table('tblhosting')->insert(svc(1, 2, 1, 'Active', 9.00, 'Monthly', ['server' => 1, 'username' => 'beta1', 'domain' => 'beta.example.com']));
    // r16: free only because of a promotion code.
    Capsule::table('tblhosting')->insert(svc(2, 1, 1, 'Active', 0, 'Monthly', ['promoid' => 5, 'domain' => 'promo.example.com']));
    // r11 and r15: service 9000 / 9001 are the newest of 2000 older ones.
    Capsule::table('tblhosting')->insert([
        svc(9000, 1, 1, 'Suspended', 10, 'Monthly', ['nextduedate' => day(-70), 'domain' => 'x.example.com']),
        svc(9001, 1, 1, 'Active', 10, 'Monthly', ['nextduedate' => day(-5), 'domain' => 'y.example.com']),
    ]);
    seed('srv_suspended_long', 'srv_suspended_long:9000');
    seed('lost_not_invoiced', 'lost_not_invoiced:h:9001');
    $rows = [];
    for ($i = 101; $i <= 2100; $i++) {
        $rows[] = svc($i, 1, 1, 'Suspended', 10, 'Monthly', ['nextduedate' => day(-100 - ($i % 200)), 'domain' => "s{$i}.example.com"]);
        $rows[] = svc($i + 5000, 1, 1, 'Active', 10, 'Monthly', ['nextduedate' => day(-30 - ($i % 100)), 'domain' => "a{$i}.example.com"]);
    }
    foreach (array_chunk($rows, 40) as $part) { Capsule::table('tblhosting')->insert($part); }
    // r13: 2001 open invoices fully covered by credit (ids from 10001); r12: 5001 Paid invoices with no payment, plus a far id for several windows.
    $rows = [];
    for ($i = 1; $i <= 5001; $i++) { $rows[] = ['id' => $i, 'userid' => 1, 'date' => day(-30), 'duedate' => day(-20), 'total' => 50, 'credit' => 0, 'status' => 'Paid', 'datepaid' => day(-20) . ' 09:00:00']; }
    for ($i = 10001; $i <= 12001; $i++) { $rows[] = ['id' => $i, 'userid' => 1, 'date' => day(-10), 'duedate' => day(5), 'total' => 0, 'credit' => 5, 'status' => 'Unpaid', 'datepaid' => null]; }
    $rows[] = ['id' => 200000000, 'userid' => 1, 'date' => day(-1), 'duedate' => day(10), 'total' => 1, 'credit' => 0, 'status' => 'Unpaid', 'datepaid' => null];
    foreach (array_chunk($rows, 50) as $part) { Capsule::table('tblinvoices')->insert($part); }
    BiFindings::sync('bill_paid_missing', [['ukey' => 'bill_paid_missing:5001', 'client_id' => 1, 'subject' => 'Invoice #5001', 'on' => '5001', 'amount' => 50, 'currency_id' => 1, 'per' => 'once']]);
    BiFindings::sync('bill_covered_unpaid', [['ukey' => 'bill_covered_unpaid:12001', 'client_id' => 1, 'subject' => 'Invoice #12001', 'on' => day(-10)]]);

    // The scan spans several ticks (short deadline), as on a big shop.
    BiChecks::reset();
    Bi::reset();
    $state = null;
    for ($i = 0; $i < 400; $i++) {
        list($state, $done) = BiChecks::tick($state, microtime(true) + 0.05);
        if ($done) { break; }
    }
    check($done, 'the whole check run finished');

    check(isset(found('srv_unbilled')['srv_unbilled:2:ghost2']), 'r9: finding of a server without owner field stays open');
    check(!found('srv_bigger_plan'), 'r10: same list price after a 10% group discount is not a bigger plan');
    check(isset(found('srv_suspended_long')['srv_suspended_long:9000']), 'r11: suspended service past 2000 rows stays open');
    check(isset(found('bill_paid_missing')['bill_paid_missing:5001']), 'r12: Paid-but-short invoice past 5000 candidates stays open');
    check(isset(found('bill_covered_unpaid')['bill_covered_unpaid:12001']), 'r13: covered invoice past 2000 rows stays open');
    check(isset(found('lost_not_invoiced')['lost_not_invoiced:h:9001']), 'r15: not-invoiced service past 2000 rows stays open');
    check(!found('lost_free'), 'r16: a service free because of a promotion code is not lost money');

    exit($failures ? 1 : 0);
}
