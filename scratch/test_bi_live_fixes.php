<?php
/**
 * Offline regression: what the first check on a live shop found (6.10.31).
 *
 * One machine under two WHMCS server entries, a cancelled service kept under another entry, one credit note per
 * invoice line, a repeated payment a debit note took back, an Unpaid invoice that owes nothing, a payment dated
 * ahead, a department name kept as "&amp;" and first replies within the hour. Real SQL on in-memory SQLite.
 *
 *   php scratch/test_bi_live_fixes.php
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


    function report(string $key, array $in = []): array { return BiReports::run($key, $in)['report']; }
    function tile(array $report, string $key): array { foreach ($report['tiles'] as $t) { if ($t['key'] === $key) { return $t; } } return []; }
    function section(array $report, string $key): array { foreach ($report['sections'] as $s) { if ($s['key'] === $key) { return $s; } } return []; }

    // ── The shop ─────────────────────────────────────────────────────────────────────
    Capsule::table('tblcurrencies')->insert(['id' => 1, 'code' => 'USD', 'prefix' => '$', 'suffix' => ' USD', 'format' => 1, 'rate' => 1, 'default' => 1]);
    Capsule::table('tblclients')->insert([
        ['id' => 1, 'firstname' => 'Alpha', 'lastname' => 'Example', 'companyname' => '', 'currency' => 1, 'groupid' => 0],
        ['id' => 2, 'firstname' => 'Beta', 'lastname' => 'Reseller', 'companyname' => '', 'currency' => 1, 'groupid' => 0],
        ['id' => 3, 'firstname' => 'Gamma', 'lastname' => 'Example', 'companyname' => 'Gamma &amp; Sons', 'currency' => 1, 'groupid' => 0],
    ]);
    Capsule::table('tblproducts')->insert([
        ['id' => 1, 'name' => 'Starter', 'type' => 'hostingaccount', 'servertype' => 'cpanel', 'configoption1' => 'starter', 'paytype' => 'recurring'],
        ['id' => 3, 'name' => 'Reseller', 'type' => 'reselleraccount', 'servertype' => 'cpanel', 'configoption1' => 'reseller', 'paytype' => 'recurring'],
    ]);
    Capsule::table('tblpricing')->insert([
        ['type' => 'product', 'currency' => 1, 'relid' => 1, 'monthly' => 10, 'annually' => 100],
        ['type' => 'product', 'currency' => 1, 'relid' => 3, 'monthly' => 40, 'annually' => -1],
    ]);
    // The add-on is switched on after the upgrade part, so that part is seen alone: no check runs in between.

    // Two server entries in WHMCS for one machine (the same IP address), and one machine of its own.
    Capsule::table('tblservers')->insert([
        ['id' => 5, 'name' => 'web5', 'ipaddress' => '192.0.2.10', 'hostname' => 'web5.example.com'],
        ['id' => 6, 'name' => 'web5 second entry', 'ipaddress' => '192.0.2.10', 'hostname' => 'web5b.example.com'],
        ['id' => 7, 'name' => 'web7', 'ipaddress' => '192.0.2.20', 'hostname' => 'web7.example.com'],
    ]);
    $later = day(200);
    $svc = function (int $id, int $client, int $product, string $status, float $amount, int $server, string $user, string $domain) use ($later) {
        Capsule::table('tblhosting')->insert(['id' => $id, 'userid' => $client, 'packageid' => $product, 'server' => $server, 'regdate' => '2025-03-01', 'domain' => $domain,
            'domainstatus' => $status, 'amount' => $amount, 'billingcycle' => 'Monthly', 'nextduedate' => $later, 'username' => $user, 'promoid' => 0, 'diskusage' => 0]);
    };
    $svc(1, 1, 1, 'Active', 10, 6, 'twin1', 'twin.example.com');            // billed under the second entry
    $svc(2, 2, 3, 'Active', 40, 5, 'twinres', 'reseller.example.com');      // the reseller, under the first entry
    $svc(3, 3, 1, 'Cancelled', 10, 6, 'twinend', 'ended.example.com');      // cancelled, the account stayed
    $svc(4, 3, 1, 'Terminated', 12, 7, 'twinaway', 'away.example.com');     // ended, and WHMCS has it under another machine
    $svc(5, 1, 1, 'Active', 10, 7, 'solo1', 'solo.example.com');
    // 6.10.43: WHMCS knows the account by its username or by its domain, not by both.
    $svc(6, 2, 1, 'Active', 10, 7, 'newcopy', 'moved.example.com');         // moved to web7; the old copy stayed on web5 as "oldcopy"
    $svc(7, 1, 1, 'Active', 10, 7, 'samename', 'second.example.com');       // the same username, WHMCS holds another domain
    $svc(8, 3, 1, 'Cancelled', 9, 7, 'endname', 'old-name.example.com');    // ended; the account changed its domain
    $svc(9, 3, 1, 'Terminated', 8, 5, '', 'enddom.example.com');            // ended; WHMCS never had the username
    $svc(10, 1, 1, 'Active', 10, 5, 'own1', 'shared.example.com');          // pays for its own account "own1", whatever its domain field says
    $acct = function (string $user, string $domain, string $plan, string $owner) {
        return [$user => ['user' => $user, 'domain' => $domain, 'disk_used' => '120 MB', 'plan' => $plan, 'suspended' => false, 'owner' => $owner, 'start' => strtotime('2025-03-01'), 'suspended_at' => 0]];
    };
    $web5 = $acct('twin1', 'twin.example.com', 'starter', 'root') + $acct('twinres', 'reseller.example.com', 'reseller', 'twinres')
        + $acct('twinsub', 'customer-of-reseller.example.com', 'twinres_small', 'twinres') + $acct('twinend', 'ended.example.com', 'starter', 'root')
        + $acct('twinaway', 'away.example.com', 'starter', 'root') + $acct('twinghost', 'ghost.example.com', 'starter', 'root')
        + $acct('oldcopy', 'moved.example.com', 'starter', 'root') + $acct('samename', 'first.example.com', 'starter', 'root')
        + $acct('endname', 'new-name.example.com', 'starter', 'root') + $acct('enddom', 'enddom.example.com', 'starter', 'root')
        + $acct('own1', 'own.example.com', 'starter', 'root') + $acct('guard1', 'shared.example.com', 'starter', 'root');
    $web7 = $acct('solo1', 'solo.example.com', 'starter', 'root') + $acct('newcopy', 'moved.example.com', 'starter', 'root') + $acct('samename', 'second.example.com', 'starter', 'root');
    $polled = date('Y-m-d H:i:s', time() - 3600);
    Capsule::table('tblsahdevcli_server_telemetry')->insert([
        ['server_id' => 5, 'server_name' => 'web5', 'accounts_data_json' => json_encode($web5), 'last_polled_at' => $polled],
        ['server_id' => 6, 'server_name' => 'web5 second entry', 'accounts_data_json' => json_encode($web5), 'last_polled_at' => $polled],
        ['server_id' => 7, 'server_name' => 'web7', 'accounts_data_json' => json_encode($web7), 'last_polled_at' => $polled],
    ]);

    $inv = function (int $id, int $client, string $status, float $total, array $more = []) {
        Capsule::table('tblinvoices')->insert($more + ['id' => $id, 'userid' => $client, 'date' => day(-30), 'duedate' => day(30), 'total' => $total, 'credit' => 0, 'status' => $status]);
    };
    $tx = function (int $client, int $invoice, float $in, float $out = 0, array $more = []) {
        Capsule::table('tblaccounts')->insert($more + ['userid' => $client, 'date' => day(-2) . ' 09:00:00', 'gateway' => 'examplepay', 'description' => 'Invoice Payment',
            'amountin' => $in, 'amountout' => $out, 'rate' => 1, 'transid' => 'EX-' . (5000 + (int) Capsule::table('tblaccounts')->count()), 'invoiceid' => $invoice]);
    };
    $note = ['transid' => '', 'gateway' => ''];
    // One credit note per line of the invoice, all for the same amount: together they are the invoice total.
    $inv(50, 1, 'Unpaid', 260, ['duedate' => day(-40)]);
    for ($i = 1; $i <= 8; $i++) {
        $tx(1, 50, 32.5, 0, ['description' => 'Applied Credit Note CN-' . (100 + $i) . ' to Invoice #50'] + $note);
    }
    // Two notes of 100 on an invoice of 100: 100 too much was taken off.
    $inv(51, 1, 'Paid', 100);
    $tx(1, 51, 100, 0, ['description' => 'Applied Credit Note CN-201 to Invoice #51'] + $note);
    $tx(1, 51, 100, 0, ['description' => 'Applied Credit Note CN-202 to Invoice #51'] + $note);
    // One gateway payment recorded twice, and taken back by a debit note.
    $inv(52, 3, 'Paid', 45);
    $tx(3, 52, 45, 0, ['transid' => 'EX-DUP-1']); $tx(3, 52, 45, 0, ['transid' => 'EX-DUP-1']);
    $tx(3, 52, 0, 45, ['description' => 'Applied Debit Note DN-9 for Invoice #52'] + $note);
    // One recorded twice, and nobody corrected it.
    $inv(53, 3, 'Paid', 45); $inv(54, 3, 'Paid', 45);
    $tx(3, 53, 45, 0, ['transid' => 'EX-DUP-2']); $tx(3, 54, 45, 0, ['transid' => 'EX-DUP-2']);
    // An invoice that really is overdue, and a payment somebody dated three days ahead.
    $inv(60, 3, 'Unpaid', 80, ['duedate' => day(-10)]);
    $tx(3, 0, 500, 0, ['date' => day(3) . ' 09:00:00']);

    // ── Findings of the older rules are removed once ──────────────────────────────────────────────────────
    echo "Upgrade\n";
    BiFindings::sync('srv_unbilled', [['ukey' => 'srv_unbilled:6:twinghost', 'subject' => 'ghost.example.com (twinghost) on web5 second entry', 'amount' => 10, 'currency_id' => 1, 'per' => 'month'],
        ['ukey' => 'srv_unbilled:6:kept', 'subject' => 'kept.example.com (kept) on web5 second entry', 'amount' => 10, 'currency_id' => 1, 'per' => 'month']]);
    BiFindings::sync('lost_old_price', [['ukey' => 'lost_old_price:1', 'subject' => 'another kind', 'amount' => 3, 'currency_id' => 1, 'per' => 'month']]);
    Capsule::table(Bi::FINDINGS)->where('ukey', 'srv_unbilled:6:kept')->update(['state' => 'dismissed']);
    Bi::set('checks_day', date('Y-m-d'));
    Bi::cron(1);
    check(found('srv_unbilled') === [] && count(found('srv_unbilled', ['dismissed'])) === 1, 'open findings of the four changed checks are removed; what staff marked "Not a problem" stays');
    check(count(found('lost_old_price')) === 1 && (int) Capsule::table(Bi::FINDINGS)->where('state', 'cleared')->count() === 0, 'other kinds are left alone, and nothing is counted as fixed');
    check((string) Bi::get('checks_day') !== date('Y-m-d') || count(found('srv_unbilled')) > 0, 'the checks run again at the next run');
    BiFindings::sync('srv_unbilled', [['ukey' => 'srv_unbilled:9:later', 'subject' => 'later.example.com (later) on web9', 'amount' => 10, 'currency_id' => 1, 'per' => 'month']]);
    Bi::reset();
    Bi::cron(1);
    check(isset(found('srv_unbilled')['srv_unbilled:9:later']), 'it happens once: a later finding is not removed');
    Bi::set('recheck_61043', 0);   // an install that had the 6.10.31 cleanup, before the 6.10.43 rule
    Bi::set('checks_day', date('Y-m-d'));
    Bi::reset();
    Bi::cron(1);
    check(found('srv_unbilled') === [] && count(found('srv_unbilled', ['dismissed'])) === 1 && count(found('lost_old_price')) === 1 && (string) Bi::get('checks_day') !== date('Y-m-d'),
        '6.10.43 removes the open "not billed" findings of the older rule once more, and only those');

    Capsule::table('tblsahdevcli_settings')->update(['business_reports' => 1]);
    runChecks();
    check(SahdevCloud\Lib\ModuleLogger::$lines === [], 'every check runs, and none fails');

    // ── Two WHMCS entries, one machine ─────────────────────────────────────────────────────────────────
    echo "\nOne machine under two server entries\n";
    $unbilled = found('srv_unbilled');
    unset($unbilled['srv_unbilled:9:later']);
    check(array_keys($unbilled) === ['srv_unbilled:5:guard1', 'srv_unbilled:5:twinghost'], 'an account nobody is billed for is listed once, not once per entry');
    check(!isset($unbilled['srv_unbilled:5:twin1']) && !isset($unbilled['srv_unbilled:6:twin1']), 'an account billed under the other entry of the machine is billed');
    check(!isset($unbilled['srv_unbilled:5:twinsub']) && !isset($unbilled['srv_unbilled:6:twinsub']), 'a reseller under one entry pays for their accounts under both');
    $after = found('srv_after_cancel');
    check(array_keys($after) === ['srv_after_cancel:5:enddom', 'srv_after_cancel:5:endname', 'srv_after_cancel:5:twinaway', 'srv_after_cancel:5:twinend'],
        'cancelled services whose account stayed: under the other entry, under another machine, and known by the username or the domain only');
    $endname = $after['srv_after_cancel:5:endname'];
    $enddom = $after['srv_after_cancel:5:enddom'];
    check((int) $endname->client_id === 3 && near($endname->amount, 9) && strpos($endname->data['reasons'][1], 'this username with another domain (old-name.example.com) on web7') !== false
        && $endname->data['links'][0]['href'] === 'clientsservices.php?userid=3&id=8', 'a cancelled service with the same username and another domain: the finding says what differs');
    check(near($enddom->amount, 8) && strpos($enddom->data['reasons'][1], 'this domain with no username on web5') !== false, 'a cancelled service with the same domain and no username is found too');
    check(strpos(implode(' ', $after['srv_after_cancel:5:twinaway']->data['reasons']), 'That service has') === false, 'a service with the same username and domain gets no "differs" line');
    $elsewhere = found('srv_billed_elsewhere');
    check(array_keys($elsewhere) === ['srv_billed_elsewhere:5:oldcopy', 'srv_billed_elsewhere:5:samename'], 'an account whose domain or username a live service holds is "probably billed", not "not billed"');
    $copy = $elsewhere['srv_billed_elsewhere:5:oldcopy'];
    check((int) $copy->client_id === 2 && near($copy->amount, 0) && $copy->data['links'][0]['href'] === 'clientsservices.php?userid=2&id=6'
        && strpos($copy->data['reasons'][1], 'this domain with username newcopy on web7') !== false && strpos(implode(' ', $copy->data['reasons']), 'old copy') !== false,
        'it names the client and the live service, counts no lost money, and says it may be an old copy');
    check(strpos($elsewhere['srv_billed_elsewhere:5:samename']->data['reasons'][1], 'this username with another domain (second.example.com) on web7') !== false, 'the same username with another domain is named as such');
    check(isset($unbilled['srv_unbilled:5:guard1']), 'a live service that pays for its own account on the machine does not cover a second account with its domain');
    check(isset(BiFindings::KINDS['srv_billed_elsewhere']) && BiFindings::KINDS['srv_billed_elsewhere'][0] === 'server', 'the new kind has a title and a next step in the same group');
    $away = $after['srv_after_cancel:5:twinaway'];
    check((int) $away->client_id === 3 && near($away->amount, 12) && $away->data['links'][0]['href'] === 'clientsservices.php?userid=3&id=4' && strpos($away->data['reasons'][0], 'Terminated') !== false,
        'it names the client, the monthly value and the service, not "nobody is billed"');
    check(found('srv_missing') === [], 'a service is not "missing" because its account is listed under the other entry');

    // ── Notes and payments ───────────────────────────────────────────────────────────────────────────
    echo "\nCredit notes and repeated payments\n";
    $credit = found('bill_repeat_credit');
    check(array_keys($credit) === ['bill_repeat_credit:51:10000'], 'eight equal notes that add up to the invoice total are fine; two notes of 100 on an invoice of 100 are found');
    check(near($credit['bill_repeat_credit:51:10000']->amount, 100) && strpos($credit['bill_repeat_credit:51:10000']->data['reasons'][1], 'more than the invoice total') !== false, 'the amount is what was taken off too much');
    $repeat = found('bill_repeat_payment');
    check(count($repeat) === 1 && reset($repeat)->subject === 'Transaction ID EX-DUP-2 (examplepay)' && near(reset($repeat)->amount, 45), 'a payment recorded twice is found; one that a debit note already took back is not');

    // ── Overview ────────────────────────────────────────────────────────────────────────────────
    echo "\nOverdue and money in\n";
    $o = report('overview');
    $overdue = tile($o, 'overdue');
    check(near($overdue['value']['v'], 80) && strpos($overdue['sub'], '1 invoice ') === 0, 'an invoice that notes paid in full is not overdue, though WHMCS still calls it Unpaid');
    $list = section(report('unpaid'), 'invoices');
    check(count($list['rows']) === 1 && $list['rows'][0]['invoice']['d'] === '#60' && (int) $list['total'] === 1, 'the list of overdue invoices holds only what still owes money');
    check($list['rows'][0]['client']['d'] === 'Gamma & Sons', 'a client name WHMCS keeps as "&amp;" reads as "&" (6.10.33)');
    $mask = SahdevCloud\Lib\BiAi::masking([3]);
    $hidden = $mask['hide']('Gamma & Sons wrote, and the ticket says Gamma &amp; Sons.');
    check(strpos($hidden, 'Gamma') === false && $mask['show']($mask['hide']('Call Gamma & Sons.')) === 'Call Gamma & Sons.', 'the name stays hidden from AI in both forms, and comes back as shown');
    $months = section($o, 'cash_months')['chart'];
    check(near(end($months['series'][0]['values']), tile($o, 'cash')['value']['v']) || date('j') <= 2, 'the chart\'s current month is the month so far, as the tile: a payment dated ahead is not in yet');

    // ── Support quality ────────────────────────────────────────────────────────────────────────────
    echo "\nSupport quality\n";
    Capsule::table('tblticketdepartments')->insert(['id' => 1, 'name' => 'Sales &amp; Billing']);
    foreach ([[1, 9, 4], [2, 16, 6], [3, 2, 8]] as $t) {
        Capsule::table('tbltickets')->insert(['id' => $t[0], 'userid' => 1, 'did' => 1, 'date' => day(-$t[1]) . ' 10:00:00', 'admin' => '', 'status' => 'Closed', 'merged_ticket_id' => 0, 'lastreply' => day(-$t[1]) . ' 10:30:00']);
        Capsule::table('tblticketreplies')->insert(['tid' => $t[0], 'admin' => 'Owner Example', 'date' => day(-$t[1]) . ' 10:0' . $t[2] . ':00']);
    }
    $q = report('team', ['params' => ['show' => 'quality']]);
    $dept = section($q, 'departments');
    check($dept['rows'][0]['dept'] === 'Sales & Billing', 'a department name WHMCS keeps as "&amp;" reads as "&"');
    $wait = section($q, 'wait_per_week');
    check($wait !== [] && $wait['chart']['unit']['suffix'] === ' min' && max(array_filter($wait['chart']['series'][0]['values'])) >= 4, 'a team that answers within the hour gets the weekly line in minutes, not a row of zeros');

    // ── 6.10.45: "Fixed in 30 days" counts what was fixed, not what grew old or changed its heading ──────────
    echo "Fixed in 30 days\n";
    Capsule::table('tblclients')->insert([
        ['id' => 11, 'firstname' => 'Delta', 'lastname' => 'Example', 'companyname' => '', 'currency' => 1, 'groupid' => 0],
        ['id' => 12, 'firstname' => 'Epsilon', 'lastname' => 'Example', 'companyname' => '', 'currency' => 1, 'groupid' => 0],
    ]);
    $inv(70, 11, 'Unpaid', 30, ['duedate' => day(-119)]);   // nobody pays it; tomorrow's tomorrow it is older than the check reads
    $inv(71, 12, 'Unpaid', 40, ['duedate' => day(-20)]);    // this one gets paid
    $tx(11, 0, 20, 0, ['date' => day(-364) . ' 09:00:00']); // on no invoice, and it stays so
    $oldTx = (int) Capsule::table('tblaccounts')->max('id');
    $tx(12, 0, 25, 0, ['date' => day(-5) . ' 09:00:00']);   // on no invoice, until staff link it
    $newTx = (int) Capsule::table('tblaccounts')->max('id');
    runChecks();
    check(isset(found('lost_no_followup')['lost_no_followup:11'], found('lost_no_followup')['lost_no_followup:12'], found('bill_no_invoice')['bill_no_invoice:' . $oldTx], found('bill_no_invoice')['bill_no_invoice:' . $newTx],
        found('srv_unbilled')['srv_unbilled:5:twinghost']), 'the five findings of this part are open first');
    check(found('lost_no_followup')['lost_no_followup:11']->data['on'] === day(-119) && found('bill_no_invoice')['bill_no_invoice:' . $oldTx]->data['on'] === day(-364),
        'a finding remembers the date its check reads it by');
    $fixedBefore = BiFindings::summary(1)['fixed']['count'];
    // Two days later: the unpaid invoice and the loose payment are the same, only older than their checks read.
    $older = function (string $ukey, string $on) {
        $row = Capsule::table(Bi::FINDINGS)->where('ukey', $ukey)->first();
        Capsule::table(Bi::FINDINGS)->where('id', $row->id)->update(['data' => json_encode(['on' => $on] + json_decode($row->data, true))]);
    };
    Capsule::table('tblinvoices')->where('id', 70)->update(['duedate' => day(-121)]);
    $older('lost_no_followup:11', day(-121));
    Capsule::table('tblaccounts')->where('id', $oldTx)->update(['date' => day(-366) . ' 09:00:00']);
    $older('bill_no_invoice:' . $oldTx, day(-366));
    // Really fixed: one invoice is paid, one payment is linked to it.
    Capsule::table('tblinvoices')->where('id', 71)->update(['status' => 'Paid']);
    Capsule::table('tblaccounts')->where('id', $newTx)->update(['invoiceid' => 71]);
    // WHMCS turns out to know the "not billed" account: a cancelled service with its username.
    $svc(11, 3, 1, 'Cancelled', 10, 7, 'twinghost', 'other.example.com');
    runChecks();
    $any = ['open', 'done', 'dismissed', 'cleared'];
    check(!isset(found('lost_no_followup', $any)['lost_no_followup:11']), 'an unpaid invoice that only grew older than the check reads is taken off the list, not shown as fixed');
    check(!isset(found('bill_no_invoice', $any)['bill_no_invoice:' . $oldTx]), 'a payment without an invoice that only grew older than the look-back is taken off the list, not shown as fixed');
    check(isset(found('lost_no_followup', ['cleared'])['lost_no_followup:12'], found('bill_no_invoice', ['cleared'])['bill_no_invoice:' . $newTx]), 'a paid invoice and a linked payment are fixed');
    check(!isset(found('srv_unbilled', $any)['srv_unbilled:5:twinghost']) && isset(found('srv_after_cancel')['srv_after_cancel:5:twinghost']),
        'an account that moves from "not billed" to "cancelled, still on the server" is listed once, and not as fixed');
    check(BiFindings::summary(1)['fixed']['count'] === $fixedBefore + 2, '"Fixed in 30 days" grows by the two real fixes only');

    // Findings an older version already cleared: the ones that were not fixed are removed once.
    $template = (array) Capsule::table(Bi::FINDINGS)->where('ukey', 'lost_no_followup:12')->first();
    unset($template['id']);
    $clearedRow = function (string $kind, string $rest, int $client) use ($template) {
        Capsule::table(Bi::FINDINGS)->insert(['grp' => BiFindings::KINDS[$kind][0], 'kind' => $kind, 'ukey' => $kind . ':' . $rest, 'client_id' => $client, 'state' => 'cleared', 'was_open' => 1] + $template);
    };
    $clearedRow('lost_no_followup', '11', 11);                  // invoice 70 is still unpaid
    $clearedRow('bill_no_invoice', (string) $oldTx, 11);        // the payment still has no invoice
    $clearedRow('srv_unbilled', '5:endname', 0);                // listed under "cancelled, still on the server" now
    $clearedRow('srv_unbilled', '5:gone9', 0);                  // the account really left the server
    Bi::set('refix_61045', 0);
    Bi::set('checks_day', date('Y-m-d'));
    Bi::cron(1);
    $left = Capsule::table(Bi::FINDINGS)->where('state', 'cleared')->pluck('ukey')->all();
    check(!in_array('lost_no_followup:11', $left, true) && !in_array('bill_no_invoice:' . $oldTx, $left, true) && !in_array('srv_unbilled:5:endname', $left, true),
        'after the update, earlier "fixed" findings that are still a problem are removed once');
    check(in_array('lost_no_followup:12', $left, true) && in_array('bill_no_invoice:' . $newTx, $left, true) && in_array('srv_unbilled:5:gone9', $left, true) && (int) Bi::get('refix_61045') === 1,
        'the real fixes stay counted');

    echo "\n" . ($failures === 0 ? "PASS: all {$passes} checks" : "FAIL: {$failures} failed, {$passes} passed") . "\n";
    exit($failures === 0 ? 0 : 1);
}
