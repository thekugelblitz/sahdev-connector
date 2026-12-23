<?php
/**
 * Offline regression: Business reports, "Money to act on" (BiChecks, BiFindings; 6.10.24).
 *
 * Every check gets a planted mistake and a case that only looks like one: server accounts against WHMCS services
 * (a reseller's accounts, an account billed under another server, a server list that is not whole, a stale
 * reading), billing mistakes (part refunds, mass payments, split payments, a cancelled twin invoice) and lost
 * money (promotion prices, client group discounts, skipped client groups). Then the life of a finding: done,
 * not a problem, fixed by itself, found again. Real SQL on in-memory SQLite.
 *
 *   php scratch/test_bi_checks.php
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
    if (!is_file($vendor) || (!getenv('SAHDEV_BI_MYSQL_DB') && !extension_loaded('pdo_sqlite'))) { echo "SKIP: no illuminate/database at {$vendor}, or no pdo_sqlite\n"; exit(0); }
    require $vendor;
    $capsule = new Illuminate\Database\Capsule\Manager();
    // SAHDEV_BI_MYSQL_DB=<an empty database> runs the same checks on MySQL or MariaDB (root, no password, as CI's service):
    // the SQL must be right on what WHMCS really runs on, not only on SQLite.
    $capsule->addConnection(getenv('SAHDEV_BI_MYSQL_DB')
        ? ['driver' => 'mysql', 'host' => '127.0.0.1', 'port' => (int) (getenv('SAHDEV_BI_MYSQL_PORT') ?: 3306), 'database' => getenv('SAHDEV_BI_MYSQL_DB'),
            'username' => 'root', 'password' => '', 'charset' => 'utf8', 'collation' => 'utf8_unicode_ci', 'prefix' => '', 'strict' => false]
        : ['driver' => 'sqlite', 'database' => ':memory:']);
    $capsule->setAsGlobal();
    class_alias(Illuminate\Database\Capsule\Manager::class, 'WHMCS\Database\Capsule');
    error_reporting(E_ALL);
    set_error_handler(function ($level, $message, $file, $line) { throw new ErrorException($message, 0, $level, $file, $line); });

    $root = dirname(__DIR__);
    foreach (['DiagnosticLock', 'Bi', 'BiSnapshot', 'BiReports', 'BiRevenue', 'BiFindings', 'BiChecks', 'BiClients', 'BiClientReports', 'BiAi', 'BiBrief', 'BiProfit', 'BiPricing', 'BiIncome', 'BiAsk', 'BiSupport', 'BiGoals'] as $class) {
        require $root . '/lib/' . $class . '.php';
    }
    require __DIR__ . '/bi_fixture.php';

    use SahdevCloud\Lib\Bi;
    use SahdevCloud\Lib\BiChecks;
    use SahdevCloud\Lib\BiFindings;
    use SahdevCloud\Lib\BiReports;
    use SahdevCloud\Lib\BiSnapshot;
    use WHMCS\Database\Capsule;

    $failures = 0;
    $passes = 0;
    function check($cond, string $label): void
    {
        global $failures, $passes;
        if ($cond) { $passes++; echo "  [PASS] {$label}\n"; } else { $failures++; echo "  [FAIL] {$label}\n"; }
    }
    function near($a, $b, float $by = 0.011): bool { return abs((float) $a - (float) $b) <= $by; }
    function day(int $n): string { return date('Y-m-d', strtotime(($n >= 0 ? '+' : '') . $n . ' days')); }
    /** ukey => row of one kind, in the given states */
    function found(string $kind, array $states = ['open']): array
    {
        $out = [];
        foreach (Capsule::table(Bi::FINDINGS)->where('kind', $kind)->whereIn('state', $states)->orderBy('ukey')->get() as $r) {
            $r->data = json_decode($r->data, true);
            $out[$r->ukey] = $r;
        }
        return $out;
    }
    function runChecks(): void
    {
        BiChecks::reset();
        Bi::reset();
        $tick = BiSnapshot::tick(60, true);
        if (!$tick['done']) { throw new RuntimeException('the run did not finish'); }
    }

    bi_schema();
    Bi::ensureSchema();

    // ── The shop ──────────────────────────────────────────────────────────────────────────────────────
    Capsule::table('tblcurrencies')->insert([
        ['id' => 1, 'code' => 'USD', 'prefix' => '$', 'suffix' => ' USD', 'format' => 1, 'rate' => 1, 'default' => 1],
        ['id' => 2, 'code' => 'INR', 'prefix' => 'Rs.', 'suffix' => ' INR', 'format' => 2, 'rate' => 90, 'default' => 0],
    ]);
    Capsule::table('tblclientgroups')->insert([['id' => 1, 'groupname' => 'Staff', 'discountpercent' => 0], ['id' => 2, 'groupname' => 'Partners', 'discountpercent' => 20]]);
    Capsule::table('tblclients')->insert([
        ['id' => 1, 'firstname' => 'Alpha', 'lastname' => 'Example', 'currency' => 1, 'groupid' => 0],
        ['id' => 2, 'firstname' => 'Beta', 'lastname' => 'Example', 'currency' => 2, 'groupid' => 0],
        ['id' => 3, 'firstname' => 'Gamma', 'lastname' => 'Reseller', 'currency' => 1, 'groupid' => 0],
        ['id' => 4, 'firstname' => 'Delta', 'lastname' => 'Example', 'currency' => 1, 'groupid' => 0],
        ['id' => 5, 'firstname' => 'Staff', 'lastname' => 'Member', 'currency' => 1, 'groupid' => 1],
        ['id' => 6, 'firstname' => 'Partner', 'lastname' => 'Example', 'currency' => 1, 'groupid' => 2],
    ]);
    Capsule::table('tbladmins')->insert(['id' => 1, 'username' => 'owner', 'firstname' => 'Owner', 'lastname' => 'Example']);
    Capsule::table('tblproducts')->insert([
        ['id' => 1, 'name' => 'Starter', 'type' => 'hostingaccount', 'servertype' => 'cpanel', 'configoption1' => 'starter', 'paytype' => 'recurring'],
        ['id' => 2, 'name' => 'Business', 'type' => 'hostingaccount', 'servertype' => 'cpanel', 'configoption1' => 'business', 'paytype' => 'recurring'],
        ['id' => 3, 'name' => 'Reseller', 'type' => 'reselleraccount', 'servertype' => 'cpanel', 'configoption1' => 'reseller', 'paytype' => 'recurring'],
        ['id' => 4, 'name' => 'VPS', 'type' => 'server', 'servertype' => 'virtualizor', 'configoption1' => '', 'paytype' => 'recurring'],
        ['id' => 5, 'name' => 'Free plan', 'type' => 'hostingaccount', 'servertype' => 'cpanel', 'configoption1' => 'free', 'paytype' => 'free'],
    ]);
    Capsule::table('tbladdons')->insert(['id' => 1, 'name' => 'Daily backups']);
    Capsule::table('tblpricing')->insert([
        ['type' => 'product', 'currency' => 1, 'relid' => 1, 'monthly' => 10, 'annually' => 100],
        ['type' => 'product', 'currency' => 2, 'relid' => 1, 'monthly' => 900, 'annually' => 9000],
        ['type' => 'product', 'currency' => 1, 'relid' => 2, 'monthly' => 25, 'annually' => 250],
        ['type' => 'product', 'currency' => 2, 'relid' => 2, 'monthly' => 2200, 'annually' => 22000],
        ['type' => 'product', 'currency' => 1, 'relid' => 3, 'monthly' => 40, 'annually' => -1],
        ['type' => 'product', 'currency' => 1, 'relid' => 4, 'monthly' => 30, 'annually' => -1],
        ['type' => 'product', 'currency' => 1, 'relid' => 5, 'monthly' => -1, 'annually' => -1],
    ]);
    $later = day(200);
    $svc = function (int $id, int $client, int $product, string $status, float $amount, string $cycle, array $more = []) use ($later) {
        Capsule::table('tblhosting')->insert($more + ['id' => $id, 'userid' => $client, 'packageid' => $product, 'server' => 0, 'regdate' => '2025-03-01', 'domain' => '',
            'domainstatus' => $status, 'amount' => $amount, 'billingcycle' => $cycle, 'nextduedate' => $later, 'username' => '', 'promoid' => 0, 'diskusage' => 0]);
    };
    // Server web1: what WHMCS bills there.
    $svc(1, 1, 1, 'Active', 10, 'Monthly', ['server' => 1, 'username' => 'alpha1', 'domain' => 'alpha.example.com', 'nextduedate' => day(-10)]); // fine on the server; not invoiced for 10 days
    $svc(2, 2, 1, 'Active', 900, 'Monthly', ['server' => 1, 'username' => 'beta1', 'domain' => 'beta.example.com', 'nextduedate' => day(-10)]); // on the Business package; has an unpaid invoice
    $svc(3, 3, 3, 'Active', 40, 'Monthly', ['server' => 1, 'username' => 'gammares', 'domain' => 'gamma.example.com']);
    $svc(4, 4, 2, 'Cancelled', 25, 'Monthly', ['server' => 1, 'username' => 'delta1', 'domain' => 'delta.example.com']);                      // cancelled, still on the server
    $svc(5, 4, 1, 'Active', 10, 'Monthly', ['server' => 2, 'username' => 'moved1', 'domain' => 'moved.example.com']);                         // WHMCS says web2, it lives on web1
    $svc(6, 1, 1, 'Active', 10, 'Monthly', ['server' => 1, 'username' => 'gone1', 'domain' => 'gone.example.com']);                           // billed, no account
    $svc(7, 1, 4, 'Active', 30, 'Monthly', ['server' => 1, 'username' => 'vps1']);                                                            // not a cPanel product
    $svc(8, 4, 1, 'Suspended', 10, 'Monthly', ['nextduedate' => day(-100), 'diskusage' => 2048, 'domain' => 'unpaid.example.com']);
    $svc(9, 4, 1, 'Suspended', 10, 'Monthly', ['nextduedate' => day(-20)]);
    // Prices.
    $svc(20, 4, 1, 'Active', 7, 'Monthly', ['domain' => 'old-a.example.com']);       // 30% under today's 10
    $svc(21, 1, 1, 'Active', 8, 'Monthly', ['domain' => 'old-b.example.com']);       // 20% under
    $svc(22, 1, 1, 'Active', 7, 'Monthly', ['promoid' => 5]);                        // a promotion price: meant
    $svc(23, 6, 1, 'Active', 8, 'Monthly');                                          // partner group, 20% off: meant
    $svc(24, 5, 1, 'Active', 1, 'Monthly');                                          // staff group: skipped
    $svc(25, 1, 1, 'Active', 9.6, 'Monthly');                                        // 4% under: inside the tolerance
    $svc(26, 4, 1, 'Active', 60, 'Annually', ['domain' => 'old-year.example.com']);  // 40 a year under
    $svc(27, 4, 1, 'Active', 0, 'Free Account', ['domain' => 'trial.example.com']);  // free on a product that sells for 10
    $svc(28, 4, 5, 'Active', 0, 'Free Account');                                     // a free product: meant
    Capsule::table('tblhostingaddons')->insert([
        ['id' => 1, 'hostingid' => 1, 'userid' => 1, 'addonid' => 1, 'status' => 'Active', 'recurring' => 5, 'billingcycle' => 'Monthly', 'nextduedate' => day(-5)], // not invoiced
        ['id' => 2, 'hostingid' => 3, 'userid' => 3, 'addonid' => 1, 'status' => 'Active', 'recurring' => 5, 'billingcycle' => 'Monthly', 'nextduedate' => $later],
    ]);
    Capsule::table('tbldomains')->insert(['id' => 1, 'userid' => 1, 'domain' => 'alpha.example.com', 'status' => 'Active', 'recurringamount' => 12, 'registrationperiod' => 1, 'nextduedate' => day(-8), 'donotrenew' => 1]);

    $acct = function (string $user, string $domain, string $plan, string $owner, array $more = []) {
        return [$user => $more + ['user' => $user, 'domain' => $domain, 'disk_used' => '120 MB', 'plan' => $plan, 'suspended' => false, 'owner' => $owner, 'start' => strtotime('2025-03-01'), 'suspended_at' => 0]];
    };
    $web1 = $acct('alpha1', 'alpha.example.com', 'starter', 'root') + $acct('beta1', 'beta.example.com', 'business', 'root')
        + $acct('gammares', 'gamma.example.com', 'reseller', 'gammares') + $acct('gsub1', 'customer-of-gamma.example.com', 'gammares_small', 'gammares')
        + $acct('ghost1', 'ghost.example.com', 'starter', 'root') + $acct('delta1', 'delta.example.com', 'business', 'root')
        + $acct('moved1', 'moved.example.com', 'starter', 'root');
    $polled = date('Y-m-d H:i:s', time() - 3600);
    Capsule::table('tblsahdevcli_server_telemetry')->insert([
        ['server_id' => 1, 'server_name' => 'web1', 'accounts_data_json' => json_encode($web1), 'last_polled_at' => $polled],
        // A reading from five days ago says nothing about today.
        ['server_id' => 2, 'server_name' => 'web2', 'accounts_data_json' => json_encode($acct('stale1', 'stale.example.com', 'starter', 'root')), 'last_polled_at' => date('Y-m-d H:i:s', time() - 5 * 86400)],
        // A list with one account where WHMCS bills eight: the read failed half way.
        ['server_id' => 3, 'server_name' => 'web3', 'accounts_data_json' => json_encode($acct('w3user1', 'w3-1.example.com', 'starter', 'root')), 'last_polled_at' => $polled],
        // Read before 6.10.24: no owner on the accounts, so a reseller's accounts cannot be told apart.
        ['server_id' => 4, 'server_name' => 'web4', 'accounts_data_json' => json_encode(['oldfmt1' => ['user' => 'oldfmt1', 'domain' => 'oldfmt.example.com', 'plan' => 'starter', 'suspended' => false]]), 'last_polled_at' => $polled],
    ]);
    for ($i = 1; $i <= 8; $i++) {
        $svc(100 + $i, 4, 1, 'Active', 10, 'Monthly', ['server' => 3, 'username' => 'w3user' . $i, 'domain' => "w3-{$i}.example.com"]);
    }

    // Invoices and transactions.
    $inv = function (int $id, int $client, string $status, float $total, array $more = []) {
        Capsule::table('tblinvoices')->insert($more + ['id' => $id, 'userid' => $client, 'date' => day(-30), 'duedate' => day(30), 'total' => $total, 'credit' => 0, 'status' => $status]);
    };
    $tx = function (int $client, int $invoice, float $in, float $out = 0, array $more = []) {
        Capsule::table('tblaccounts')->insert($more + ['userid' => $client, 'date' => day(-20) . ' 09:00:00', 'gateway' => 'examplepay', 'description' => 'Invoice Payment',
            'amountin' => $in, 'amountout' => $out, 'rate' => 1, 'transid' => 'EX-' . (5000 + (int) Capsule::table('tblaccounts')->count()), 'invoiceid' => $invoice]);
    };
    $item = function (int $invoice, int $client, string $type, int $relid, float $amount, string $due) {
        Capsule::table('tblinvoiceitems')->insert(['invoiceid' => $invoice, 'userid' => $client, 'type' => $type, 'relid' => $relid, 'amount' => $amount, 'duedate' => $due]);
    };
    $inv(10, 1, 'Paid', 50); $tx(1, 10, 50);                                             // paid in full
    $inv(11, 1, 'Paid', 80, ['datepaid' => day(-20) . ' 09:00:00']); $tx(1, 11, 30);     // Paid, 50 missing
    $inv(12, 1, 'Paid', 60); $tx(1, 12, 60); $tx(1, 12, 0, 60, ['description' => 'Refund']); // refunded: the gap is explained
    $inv(13, 1, 'Paid', 40); $inv(14, 1, 'Paid', 40); $item(14, 1, 'Invoice', 13, 40, day(-30)); $tx(1, 14, 40); // paid through a mass-payment invoice
    $inv(15, 3, 'Unpaid', 70, ['duedate' => day(-30)]); $tx(3, 15, 70);                  // covered, still Unpaid
    $inv(16, 3, 'Unpaid', 70); $tx(3, 16, 20);                                           // a part payment: really unpaid
    $tx(1, 0, 33);                                                                        // money on no invoice
    $tx(1, 999, 12);                                                                      // its invoice was deleted
    $inv(17, 4, 'Paid', 45); $inv(18, 4, 'Paid', 45);
    $tx(4, 17, 45, 0, ['transid' => 'EX-DUP-1']); $tx(4, 18, 45, 0, ['transid' => 'EX-DUP-1']);       // one gateway payment recorded twice
    $inv(40, 4, 'Paid', 20); $inv(41, 4, 'Paid', 35);
    $tx(4, 40, 20, 0, ['transid' => 'EX-SPLIT-1']); $tx(4, 41, 35, 0, ['transid' => 'EX-SPLIT-1']);   // one payment split over two invoices: fine
    $inv(19, 2, 'Paid', 0);
    $note = ['transid' => '', 'gateway' => '', 'rate' => 90];
    $tx(2, 19, 1500, 0, ['description' => 'Applied Credit Note CN-7 to Invoice #19'] + $note);
    $tx(2, 19, 1500, 0, ['description' => 'Applied Credit Note CN-8 to Invoice #19'] + $note);        // the same 1,500 credited twice
    $inv(20, 2, 'Paid', 0); $tx(2, 20, 1500, 0, ['description' => 'Applied Credit Note CN-9 to Invoice #20'] + $note); // once: fine
    $inv(21, 1, 'Paid', 10); $tx(1, 21, 10); $inv(22, 1, 'Unpaid', 10);
    $item(21, 1, 'Hosting', 6, 10, day(-15)); $item(22, 1, 'Hosting', 6, 10, day(-15));               // the same period on two invoices
    $inv(23, 1, 'Cancelled', 30); $inv(24, 1, 'Paid', 30); $tx(1, 24, 30);
    $item(23, 1, 'Hosting', 7, 30, day(-15)); $item(24, 1, 'Hosting', 7, 30, day(-15));               // the twin is cancelled: fine
    $inv(25, 2, 'Unpaid', 900, ['duedate' => day(-15)]); $item(25, 2, 'Hosting', 2, 900, day(-10));   // service 2 is invoiced
    $inv(30, 4, 'Unpaid', 100, ['duedate' => day(-20), 'last_capture_attempt' => day(-19) . ' 03:00:00']); // overdue, nobody asked
    $inv(32, 1, 'Unpaid', 18, ['duedate' => day(-3)]);                                                // only three days late
    Capsule::table('tbltickets')->insert(['id' => 1, 'userid' => 2, 'date' => day(-4) . ' 10:00:00', 'admin' => '', 'lastreply' => day(-3) . ' 10:00:00']); // Beta was spoken to

    // ── Without the add-on nothing is checked ─────────────────────────────────────────────────────────
    echo "Add-on\n";
    runChecks();
    check((int) Capsule::table(Bi::FINDINGS)->count() === 0 && Bi::get('checks_at') === null, 'without the add-on the checks do not run');
    Capsule::table('tblsahdevcli_settings')->update(['business_reports' => 1]);
    // A finding of an earlier run on web2, whose reading is stale today.
    BiFindings::sync('srv_unbilled', [['ukey' => 'srv_unbilled:2:stale1', 'subject' => 'stale.example.com (stale1) on web2', 'amount' => 10, 'currency_id' => 1, 'per' => 'month']]);
    Bi::saveSettings(['skip_client_groups' => [1]]);
    runChecks();
    check((string) Bi::get('checks_day') === date('Y-m-d') && SahdevCloud\Lib\ModuleLogger::$lines === [], 'with the add-on every check runs, and none fails');

    // ── Server and billing match ──────────────────────────────────────────────────────────────────────
    echo "\nServer and billing match\n";
    $unbilled = found('srv_unbilled');
    check(array_keys($unbilled) === ['srv_unbilled:1:ghost1', 'srv_unbilled:2:stale1'], 'one account is on web1 with no service in WHMCS; the stale server\'s finding is left as it was');
    $ghost = $unbilled['srv_unbilled:1:ghost1'];
    check($ghost->subject === 'ghost.example.com (ghost1) on web1' && near($ghost->amount, 10) && $ghost->per === 'month' && (int) $ghost->client_id === 0,
        'it is valued at today\'s price of the product sold with its package');
    check(strpos($ghost->data['reasons'][1], 'package starter, 120 MB used') !== false && strpos($ghost->data['reasons'][2], 'Created on the server on 1 Mar 2025') !== false, 'the reasons say what the server shows');
    check(!isset($unbilled['srv_unbilled:1:gsub1']), 'a reseller\'s account is not flagged: the reseller\'s own service pays for it');
    check(!isset($unbilled['srv_unbilled:1:moved1']), 'an account billed under another server in WHMCS is not flagged');
    check(!isset($unbilled['srv_unbilled:4:oldfmt1']), 'a reading without owners (before this version) flags nothing as unbilled');
    $after = found('srv_after_cancel');
    check(array_keys($after) === ['srv_after_cancel:1:delta1'] && (int) $after['srv_after_cancel:1:delta1']->client_id === 4 && near($after['srv_after_cancel:1:delta1']->amount, 25)
        && $after['srv_after_cancel:1:delta1']->data['links'][0]['href'] === 'clientsservices.php?userid=4&id=4', 'cancelled in WHMCS but still on the server: client, monthly value and a link to the service');
    $missing = found('srv_missing');
    check(array_keys($missing) === ['srv_missing:1:6'] && strpos($missing['srv_missing:1:6']->subject, 'username gone1 on web1') !== false, 'billed with no account: the cPanel service whose username is not on its server; the VPS product is not looked at');
    check(Bi::get('server_notes') === ['web3: 7 of 8 billed accounts were not in the server\'s list, so that list was not trusted this time.'], 'a list that misses most accounts is not trusted, and the page can say so');
    $bigger = found('srv_bigger_plan');
    check(array_keys($bigger) === ['srv_bigger_plan:1:2'] && near($bigger['srv_bigger_plan:1:2']->amount, 1300) && (int) $bigger['srv_bigger_plan:1:2']->currency_id === 2,
        'on the Business package while paying for Starter: the gap in the client\'s currency (2,200 - 900 INR)');
    $long = found('srv_suspended_long');
    check(array_keys($long) === ['srv_suspended_long:8'] && strpos($long['srv_suspended_long:8']->data['reasons'][0], '(100 days)') !== false && strpos($long['srv_suspended_long:8']->data['reasons'][1], '2.0 GB') !== false,
        'suspended and unpaid for 100 days, still using 2 GB; a service suspended 20 days ago is not listed');

    // ── Billing mistake watch ─────────────────────────────────────────────────────────────────────────
    echo "\nBilling mistake watch\n";
    $paid = found('bill_paid_missing');
    check(array_keys($paid) === ['bill_paid_missing:11'] && near($paid['bill_paid_missing:11']->amount, 50) && $paid['bill_paid_missing:11']->per === 'once',
        'Paid with 50 missing is found; a refunded invoice and one paid through a mass-payment invoice are not');
    check(strpos($paid['bill_paid_missing:11']->data['reasons'][0], 'total is $80.00 USD, but only $30.00 USD') !== false, 'the reason gives both figures');
    $covered = found('bill_covered_unpaid');
    check(array_keys($covered) === ['bill_covered_unpaid:15'] && $covered['bill_covered_unpaid:15']->per === '' && near($covered['bill_covered_unpaid:15']->amount_base, 0),
        'covered in full but still Unpaid is found, with no amount (nothing is lost yet); a part payment is not');
    $loose = found('bill_no_invoice');
    check(count($loose) === 2 && near(reset($loose)->amount, 33) && strpos(end($loose)->data['reasons'][1], 'invoice #999, which no longer exists') !== false, 'payments on no invoice, and on an invoice that was deleted');
    $repeat = found('bill_repeat_payment');
    check(count($repeat) === 1 && reset($repeat)->subject === 'Transaction ID EX-DUP-1 (examplepay)' && near(reset($repeat)->amount, 45) && count(reset($repeat)->data['links']) === 3,
        'one transaction ID recorded twice for the same amount is found; a payment split over two invoices is not');
    $credit = found('bill_repeat_credit');
    check(array_keys($credit) === ['bill_repeat_credit:19:150000'] && near($credit['bill_repeat_credit:19:150000']->amount, 1500),
        'the same credit amount applied twice to one invoice is found; a single credit note is not');
    check((int) $credit['bill_repeat_credit:19:150000']->currency_id === 2 && near($credit['bill_repeat_credit:19:150000']->amount_base, 1500 / 90, 0.006), 'it is in the client\'s currency, and ranked by its value in the base currency');
    $double = found('bill_double_invoice');
    check(array_keys($double) === ['bill_double_invoice:h:6:' . day(-15)] && near(reset($double)->amount, 10) && strpos(reset($double)->subject, 'Starter (gone.example.com), due') === 0,
        'the same service period on two invoices is found; a pair where one is cancelled is not');

    // ── Lost money finder ─────────────────────────────────────────────────────────────────────────────
    echo "\nLost money finder\n";
    $late = found('lost_not_invoiced');
    check(array_keys($late) === ['lost_not_invoiced:a:1', 'lost_not_invoiced:h:1'], 'active, past the due date and on no unpaid invoice: one service and one addon; the invoiced service and the "do not renew" domain are not listed');
    check(near($late['lost_not_invoiced:h:1']->amount, 10) && strpos($late['lost_not_invoiced:h:1']->data['reasons'][2], 'About $3.33 USD was not billed so far') !== false
        && $late['lost_not_invoiced:a:1']->subject === 'Addon: Daily backups', 'it says how much went unbilled so far');
    $old = found('lost_old_price');
    check(array_keys($old) === ['lost_old_price:1:1:Annually', 'lost_old_price:1:1:Monthly'], 'old low prices are one finding per product, currency and cycle');
    $monthly = $old['lost_old_price:1:1:Monthly'];
    check(near($monthly->amount, 5) && strpos($monthly->data['reasons'][0], '2 active services pay at least 5% less than today\'s price of $10.00 USD') === 0 && $monthly->data['why']['key'] === 'old_price',
        'two services are 3 and 2 under: 5 a month. The promotion price, the partner discount, the staff group and a 4% gap are not counted');
    check(near($old['lost_old_price:1:1:Annually']->amount, 3.33), 'a yearly gap of 40 is 3.33 a month');
    $free = found('lost_free');
    check(array_keys($free) === ['lost_free:1:1'] && near($free['lost_free:1:1']->amount, 10), 'active at no charge on a product that sells for 10; a free product is not listed');
    $rows = BiReports::run('old_price', ['params' => json_encode($monthly->data['why']['params'])])['report']['sections'][0];
    check($rows['total'] === 2 && $rows['rows'][0]['service']['d'] === 'old-a.example.com' && near($rows['rows'][0]['gap']['v'], 3) && $rows['rows'][1]['client']['d'] === 'Alpha Example', 'the finding opens the list of services behind it, biggest gap first');
    $freeRows = BiReports::run('old_price', ['params' => ['product' => 1, 'currency' => 1, 'mode' => 'free']])['report']['sections'][0];
    check($freeRows['total'] === 1 && $freeRows['rows'][0]['service']['d'] === 'trial.example.com' && near($freeRows['rows'][0]['price']['v'], 10), 'and the list of services at no charge');
    $follow = found('lost_no_followup');
    check(array_keys($follow) === ['lost_no_followup:4'] && near($follow['lost_no_followup:4']->amount, 100) && count($follow['lost_no_followup:4']->data['reasons']) === 3,
        'overdue 20 days with no ticket since: listed, with the failed payment attempt. A client who was spoken to, a covered invoice and one 3 days late are not');

    // ── The inbox ─────────────────────────────────────────────────────────────────────────────────────
    echo "\nThe inbox\n";
    $list = BiFindings::listFor([]);
    $open = (int) Capsule::table(Bi::FINDINGS)->where('state', 'open')->whereIn('grp', BiFindings::SCOPES['money'])->count();
    check($list['v'] === 1 && $list['total'] === $open && $list['summary']['open'] === $open && count($list['items']) === $open, 'the list has every open finding');
    check(array_column($list['groups'], 'open', 'key') === ['server' => 6, 'billing' => 7, 'lost' => 6], 'grouped: server 6, billing 7, lost money 6');
    check($list['items'][0]['kind'] === 'lost_no_followup' && $list['items'][0]['amount'] === ['per' => 'once', 'd' => '$100.00 USD', 'v' => 100.0], 'biggest first, by value in the base currency');
    $monthlySum = 10 + 10 + 25 + 10 + 1300 / 90 + 10 + 10 + 5 + 5 + 3.33 + 10;
    check(near($list['summary']['monthly']['v'], $monthlySum, 0.02) && near($list['summary']['once']['v'], 50 + 33 + 12 + 45 + 1500 / 90 + 10 + 100, 0.02), 'the summary adds monthly and one-time money, each currency at today\'s rate');
    $inr = BiFindings::listFor(['currency' => 2, 'group' => 'server', 'per_page' => 2, 'page' => 2]);
    check(near($inr['summary']['monthly']['v'], $monthlySum * 90, 2) && $inr['total'] === 6 && count($inr['items']) === 2 && $inr['page'] === 2, 'it can be shown in another currency, filtered by group and paged');
    $first = $list['items'][0];
    check($first['client']['d'] === 'Delta Example' && $first['next'] === 'Message or call the client about the unpaid invoices.' && $first['links'][0]['href'] === 'clientsinvoices.php?userid=4' && $first['can_set'] === true,
        'each finding has the client, one next step and a link into WHMCS');
    check(BiReports::catalog()['tabs'][3] === ['key' => 'inbox', 'title' => 'Money to act on', 'kind' => 'inbox', 'locked' => false, 'count' => $open], 'the tab shows the open count');

    $id = (int) $paid['bill_paid_missing:11']->id;
    $done = BiFindings::set($id, 'done', '  Recorded the bank transfer.  ', 1);
    check($done['item']['state'] === 'done' && $done['item']['note'] === 'Recorded the bank transfer.' && $done['item']['by'] === 'Owner Example', 'staff marks a finding done with a note; it shows who did');
    $dismissId = (int) $free['lost_free:1:1']->id;
    BiFindings::set($dismissId, 'dismissed', 'A trial we agreed.', 1);
    check(BiFindings::set($id, 'cleared', '', 1)['status'] === 'error' && BiFindings::set(999999, 'done', '', 1)['status'] === 'error', 'an unknown state or finding is refused');
    runChecks();
    check(Capsule::table(Bi::FINDINGS)->where('id', $id)->value('state') === 'done' && Capsule::table(Bi::FINDINGS)->where('id', $dismissId)->value('state') === 'dismissed', 'the next run leaves done and dismissed findings alone');
    Capsule::table(Bi::FINDINGS)->where('id', $id)->update(['state_at' => date('Y-m-d H:i:s', time() - 8 * 86400)]);
    Capsule::table(Bi::FINDINGS)->where('id', $dismissId)->update(['state_at' => date('Y-m-d H:i:s', time() - 80 * 86400)]);
    runChecks();
    check(Capsule::table(Bi::FINDINGS)->where('id', $id)->value('state') === 'open', 'marked done but still found a week later: it is open again');
    check(Capsule::table(Bi::FINDINGS)->where('id', $dismissId)->value('state') === 'dismissed', '"Not a problem" stays closed for good');

    $tx(1, 11, 50);                                                                       // the missing 50 is recorded
    Capsule::table('tblhosting')->where('id', 4)->update(['domainstatus' => 'Active']);   // the cancelled service is billed again
    runChecks();
    $cleared = found('bill_paid_missing', ['cleared']);
    check(isset($cleared['bill_paid_missing:11']) && (int) $cleared['bill_paid_missing:11']->was_open === 1 && found('srv_after_cancel') === [], 'what is no longer found closes by itself');
    $summary = BiFindings::listFor([])['summary'];
    check($summary['fixed']['count'] === 2 && near($summary['fixed']['once']['v'], 50) && near($summary['fixed']['monthly']['v'], 25) && $summary['open'] === $open - 3, 'and is counted as fixed: 50 one time and 25 a month in the last 30 days');
    $shown = BiFindings::listFor(['state' => 'cleared']);
    check($shown['total'] === 2 && $shown['items'][0]['can_set'] === false, 'fixed findings can be listed and cannot be changed');
    Capsule::table('tblhosting')->where('id', 4)->update(['domainstatus' => 'Terminated']);
    runChecks();
    check(count(found('srv_after_cancel')) === 1 && (int) Capsule::table(Bi::FINDINGS)->where('kind', 'srv_after_cancel')->count() === 1, 'found again later: the same finding opens again, no second copy');

    Capsule::table('tblsahdevcli_server_telemetry')->where('server_id', 1)->update(['is_reachable' => 0]);
    runChecks();
    check(isset(found('srv_unbilled')['srv_unbilled:1:ghost1']) && count(found('srv_missing')) === 1, 'a server that does not answer keeps its findings: silence is not a fix');
    Bi::saveSettings(['min_amount' => 6, 'skip_client_groups' => []]);
    runChecks();
    check(!isset(found('lost_old_price')['lost_old_price:1:1:Annually']) && near(found('lost_old_price')['lost_old_price:1:1:Monthly']->amount, 14), 'settings count: a higher minimum drops small findings, and without the skipped group the staff service (9 under) is counted');

    $json = json_encode(BiFindings::listFor(['per_page' => 50]));
    check($json !== false && strpos($json, 'example.com') !== false && SahdevCloud\Lib\ModuleLogger::$lines === [], 'the list is plain JSON and no check logged a failure');

    echo "\n" . ($failures === 0 ? "PASS: all {$passes} checks" : "FAIL: {$failures} of " . ($passes + $failures)) . "\n";
    exit($failures === 0 ? 0 : 1);
}
