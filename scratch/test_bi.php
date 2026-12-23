<?php
/**
 * Offline regression: Business reports, the numbers (Bi, BiSnapshot, BiRevenue, BiReports; 6.10.24).
 *
 * The case that matters: a shop that sells in USD and INR, and the INR rate goes from 85 to 95 per dollar. The
 * same INR income must not show as growth or loss: it shows on its own "Exchange rate" line, the "Fixed rate"
 * view has no such line, and the "Per currency" view never converts. Also: what counts as recurring, the ledger
 * (new, upgrade, downgrade, lost, came back), money in at each payment's saved rate with credit notes left out,
 * same-days comparison, overdue buckets and the first-reply median. Real SQL on in-memory SQLite.
 *
 *   php scratch/test_bi.php
 */

namespace SahdevCloud\Lib {
    class ModuleLogger
    {
        public static $lines = [];
        public static function warning($ctx, $msg, $x = null) { self::$lines[] = "{$ctx}: {$msg}"; }
    }
    class StaffStats
    {
        public static function timeSaved() { return ['hours' => 6.5, 'counts' => ['autopilot_reply' => 10, 'autopilot_draft' => 4, 'check_run' => 7, 'fix_applied' => 2]]; }
    }
    class TopProblems
    {
        public static function week()
        {
            return ['tickets' => 12, 'from' => '2026-01-05', 'to' => '2026-01-11', 'problems' => [
                ['topic' => 'Email not sending', 'count' => 5, 'last_week' => 2, 'examples' => [101, 102], 'suggestion' => 'incident'],
                ['topic' => 'How to add a domain', 'count' => 3, 'last_week' => 3, 'examples' => [103], 'suggestion' => 'kb'],
            ]];
        }
    }
    class MetricsIntelligenceService
    {
        public static function getActiveAnomalies() { return [(object) ['severity' => 'warning', 'title' => 'Gateway <b>spike</b>', 'description' => 'Failures doubled']]; }
        public static function getGatewayHealthMetrics() { return ['gateways' => ['examplepay' => ['total' => 40, 'failures' => 2, 'success_rate' => 95.0]]]; }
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
    function report(string $key, array $in = []): array { return BiReports::run($key, $in)['report']; }
    function tile(array $report, string $key): array { foreach ($report['tiles'] as $t) { if ($t['key'] === $key) { return $t; } } return []; }
    function section(array $report, string $key): array { foreach ($report['sections'] as $s) { if ($s['key'] === $key) { return $s; } } return []; }
    /** label => value of a waterfall's steps */
    function steps(array $section): array { $out = []; foreach ($section['chart']['steps'] as $s) { $out[$s['label']] = $s['value']; } return $out; }
    function moves(): array
    {
        $out = [];
        foreach (Capsule::table(Bi::MOVES)->orderBy('id')->get() as $m) { $out[] = $m->move . ':' . $m->kind . $m->rel_id . ':' . round((float) $m->delta, 2) . '@' . $m->day; }
        return $out;
    }

    $today = date('Y-m-d');
    $yesterday = date('Y-m-d', strtotime('-1 day'));
    $twoAgo = date('Y-m-d', strtotime('-2 days'));

    bi_schema();
    Bi::ensureSchema();
    Bi::ensureSchema(); // twice: nothing to add, nothing fails

    // ── A shop in two currencies ──────────────────────────────────────────────────────────────────────
    Capsule::table('tblcurrencies')->insert([
        ['id' => 1, 'code' => 'USD', 'prefix' => '$', 'suffix' => ' USD', 'format' => 1, 'rate' => 1, 'default' => 1],
        ['id' => 2, 'code' => 'INR', 'prefix' => 'Rs.', 'suffix' => ' INR', 'format' => 2, 'rate' => 85, 'default' => 0],
    ]);
    Capsule::table('tblclients')->insert([
        ['id' => 1, 'firstname' => 'Alpha', 'lastname' => 'Example', 'companyname' => '', 'currency' => 1],
        ['id' => 2, 'firstname' => 'Beta', 'lastname' => 'Example', 'companyname' => 'Beta Example Ltd', 'currency' => 2],
        ['id' => 3, 'firstname' => 'Gamma', 'lastname' => 'Example', 'companyname' => '', 'currency' => 1],
    ]);
    Capsule::table('tblproducts')->insert([['id' => 1, 'name' => 'Starter'], ['id' => 2, 'name' => 'Business']]);
    Capsule::table('tbladdons')->insert(['id' => 1, 'name' => 'Daily backups']);
    $service = ['packageid' => 1, 'server' => 1, 'regdate' => '2025-01-01', 'nextduedate' => '2030-01-01', 'username' => ''];
    Capsule::table('tblhosting')->insert([
        ['id' => 1, 'userid' => 1, 'domain' => 'alpha.example.com', 'domainstatus' => 'Active', 'amount' => 12, 'billingcycle' => 'Monthly'] + $service,
        ['id' => 2, 'userid' => 2, 'domain' => 'beta.example.com', 'domainstatus' => 'Active', 'amount' => 999, 'billingcycle' => 'Monthly'] + $service,
        // Not recurring income: suspended, free, one time.
        ['id' => 4, 'userid' => 2, 'domain' => 'old.example.com', 'domainstatus' => 'Suspended', 'amount' => 500, 'billingcycle' => 'Monthly'] + $service,
        ['id' => 5, 'userid' => 1, 'domain' => 'free.example.com', 'domainstatus' => 'Active', 'amount' => 0, 'billingcycle' => 'Free Account'] + $service,
        ['id' => 6, 'userid' => 1, 'domain' => 'setup.example.com', 'domainstatus' => 'Active', 'amount' => 75, 'billingcycle' => 'One Time'] + $service,
    ]);
    Capsule::table('tblhostingaddons')->insert(['id' => 1, 'hostingid' => 2, 'userid' => 2, 'addonid' => 1, 'name' => '', 'status' => 'Active', 'recurring' => 100, 'billingcycle' => 'Monthly', 'nextduedate' => '2030-01-01']);
    Capsule::table('tbldomains')->insert(['id' => 1, 'userid' => 2, 'domain' => 'beta.example.com', 'status' => 'Active', 'recurringamount' => 4032, 'registrationperiod' => 1, 'nextduedate' => '2030-01-01', 'donotrenew' => 0]);

    echo "First run: the starting point\n";
    check(BiSnapshot::state()['state'] === 'never' && !BiSnapshot::ready(), 'before the first run the page knows there is nothing yet');
    $first = report('overview');
    check($first['tiles'] === [] && strpos($first['notices'][0]['text'], 'first time') !== false, 'the Overview says it is reading for the first time instead of showing zeros');
    $tick = BiSnapshot::tick(30, false);
    check($tick['done'] === true && BiSnapshot::ready(), 'one run reads everything and finishes');
    check((int) Capsule::table(Bi::ITEMS)->count() === 4, 'four recurring items are kept: suspended, free and one-time ones are not income');
    check(moves() === [], 'the first run writes no "changes": it is the starting point');
    $snap = SahdevCloud\Lib\BiRevenue::snap($today);
    check(near($snap['mrr'][1]['h'], 12) && near($snap['mrr'][2]['h'], 999) && near($snap['mrr'][2]['a'], 100) && near($snap['mrr'][2]['d'], 336),
        'totals are saved per currency and per type; a yearly domain counts a twelfth per month');
    check($snap['clients'] === [1 => 1, 2 => 1], 'paying clients are counted per currency');
    check((float) Capsule::table(Bi::FX)->where('day', $today)->where('currency_id', 2)->value('rate') === 85.0, 'the day\'s exchange rate is saved');
    $o = report('overview');
    check(near(tile($o, 'mrr')['value']['v'], 28.88) && !isset(tile($o, 'mrr')['delta']), 'recurring revenue is 12 USD + 1,435 INR at 85 = 28.88 USD, with no change shown on day one');
    check(tile($o, 'mrr')['value']['d'] === '$28.88 USD', 'money is written the way WHMCS writes that currency');
    check(section($o, 'movement')['kind'] === 'text' && section($o, 'mrr_trend')['kind'] === 'text' && section($o, 'movement')['width'] === 'half', 'on day one the trend and the changes explain when they start');
    check(BiSnapshot::tick(30, false) === ['done' => true, 'step' => '', 'percent' => 100] && (int) Capsule::table(Bi::DAILY)->where('metric', 'snap')->count() === 1, 'a second tick the same day does nothing');

    // ── Two days pass; the INR rate goes 85 -> 95 and three clients change ────────────────────────────
    $shift = function (string $from, string $to) {
        Capsule::table(Bi::FX)->where('day', $from)->update(['day' => $to]);
        Capsule::table(Bi::DAILY)->where('day', $from)->update(['day' => $to]);
        Capsule::table(Bi::MOVES)->where('day', $from)->update(['day' => $to]);
    };
    $shift($today, $twoAgo);
    $run = Bi::get('run');
    $run['finished'] -= 2 * 86400;
    Bi::set('run', $run);
    Bi::set('baseline_day', $twoAgo);
    Capsule::table(Bi::ITEMS)->update(['created_at' => date('Y-m-d H:i:s', time() - 2 * 86400)]);
    Capsule::table('tblcurrencies')->where('id', 2)->update(['rate' => 95]);
    Capsule::table('tblhosting')->where('id', 1)->update(['domainstatus' => 'Cancelled']);                       // Alpha leaves
    Capsule::table('tblhosting')->where('id', 2)->update(['amount' => 1199]);                                     // Beta upgrades: +200 INR
    Capsule::table('tblhosting')->insert(['id' => 3, 'userid' => 3, 'domain' => 'gamma.example.com', 'domainstatus' => 'Active', 'amount' => 240, 'billingcycle' => 'Annually'] + $service); // Gamma joins: 20 USD a month
    Bi::reset();

    echo "\nA rate change is not growth\n";
    check(BiSnapshot::tick(30, false)['done'] === true, 'the first tick of a new day runs');
    check(moves() === ["churn:h1:-12@{$yesterday}", "expansion:h2:200@{$yesterday}", "new:h3:20@{$yesterday}"], 'the ledger has the three real changes, dated the day they happened');
    check((int) Capsule::table(Bi::DAILY)->where('metric', 'snap')->count() === 3, 'yesterday is closed and today is saved');

    $o = report('overview', ['period' => 30]);
    $mrr = tile($o, 'mrr');
    check(near($mrr['value']['v'], 37.21), 'recurring revenue now: 20 USD + 1,635 INR at 95 = 37.21 USD');
    $w = steps(section($o, 'movement'));
    check(near($w[BiReports::day($twoAgo)], 28.88) && near($w['Now'], 37.21), 'the change runs from 28.88 to 37.21 USD');
    check(near($w['New clients'], 20) && near($w['Upgrades and added items'], 2.35) && near($w['Clients lost'], -12), 'new +20, upgrade +2.35 (200 INR at 85), lost -12');
    check(isset($w['Exchange rate']) && near($w['Exchange rate'], -2.02), 'the rate change is its own line: -2.02 USD (1,635 INR x (1/95 - 1/85))');
    $sum = 0.0;
    foreach (section($o, 'movement')['chart']['steps'] as $s) { $sum += $s['kind'] === 'delta' ? $s['value'] : 0; }
    check(near($w[BiReports::day($twoAgo)] + $sum, $w['Now'], 0.021), 'start + every line = now: nothing is unexplained');
    check(!isset($w['Clients who came back']) && !isset($w['Downgrades and removed items']), 'lines with nothing in them are left out');
    check(tile($o, 'lost')['value']['v'] === 1 && strpos(tile($o, 'lost')['sub'], '50.0% of 2') !== false, 'one client lost, half of the two paying clients at the start');
    check(tile($o, 'clients')['value']['v'] === 2, 'two paying clients now');
    $trend = section($o, 'mrr_trend')['chart'];
    check($trend['x'] === [$twoAgo, $yesterday, $today] && near($trend['series'][0]['values'][1], 20 + 1635 / 85) && near($trend['series'][0]['values'][2], 37.21),
        'the trend keeps each day at its own rate: yesterday at 85, today at 95');

    $fixed = report('overview', ['view' => 'fixed']);
    $w = steps(section($fixed, 'movement'));
    check(!isset($w['Exchange rate']), 'Fixed rate view: no exchange-rate line');
    check(near($w[BiReports::day($twoAgo)], 12 + 1435 / 95) && near($w['Upgrades and added items'], 200 / 95) && near($w['Now'], 37.21), 'Fixed rate view: every day at today\'s 95, so the upgrade is 2.11 USD');

    $native = report('overview', ['view' => 'native', 'currency' => 2]);
    $w = steps(section($native, 'movement'));
    check(near(tile($native, 'mrr')['value']['v'], 1635) && tile($native, 'mrr')['value']['d'] === 'Rs.1,635.00 INR', 'Per currency view: INR clients in INR');
    check(array_keys($w) === [BiReports::day($twoAgo), 'Upgrades and added items', 'Now'] && near($w['Upgrades and added items'], 200) && near($w[BiReports::day($twoAgo)], 1435),
        'Per currency view: 1,435 -> 1,635 INR is one upgrade of 200, and no USD client is mixed in');
    check(tile($native, 'lost')['value']['v'] === 0, 'Per currency view: the lost USD client is not an INR loss');

    $inr = report('overview', ['view' => 'actual', 'currency' => 2]);
    $w = steps(section($inr, 'movement'));
    check(near($w['Exchange rate'], 200, 0.05) && near($w['Now'], 20 * 95 + 1635, 0.05), 'shown in INR the rate line turns around: the USD income is worth 200 INR more');

    $by = section($o, 'by_currency')['rows'];
    check($by[0]['code'] === 'USD' && $by[1]['code'] === 'INR' && $by[1]['change']['d'] === '+13.9%' && strpos($by[1]['rate']['d'], '95.00 (was 85.00)') !== false,
        'By currency: INR grew 13.9% in INR, and the table shows the rate went 85 -> 95');
    $kinds = section($o, 'by_kind')['rows'];
    check($kinds[0]['items'] === 2 && near($kinds[0]['mrr']['v'], 20 + 1199 / 95) && $kinds[2]['kind'] === 'Domains' && near($kinds[2]['mrr']['v'], 336 / 95), 'Where it comes from: services, addons and domains');
    $top = section($o, 'top_products')['rows'];
    check($top[0]['product'] === 'Starter' && $top[0]['items'] === 2 && $top[1]['product'] === 'Addon: Daily backups', 'Top products are named, addons too');

    $why = report('mrr_change');
    $rows = section($why, 'moves')['rows'];
    check(count($rows) === 3 && $rows[0]['client']['d'] === 'Gamma Example' && $rows[0]['move'] === 'New clients' && $rows[0]['delta']['d'] === '+$20.00 USD', 'Why: the biggest change first, with the client');
    check($rows[1]['client']['d'] === 'Alpha Example' && $rows[1]['item']['href'] === 'clientsservices.php?userid=1&id=1' && $rows[1]['delta']['tone'] === 'bad', 'Why: each line links to the service in WHMCS');
    check($rows[2]['client']['d'] === 'Beta Example Ltd' && $rows[2]['delta']['d'] === '+Rs.200.00 INR', 'Why: each change is in the client\'s own currency');
    $lost = section(report('lost_clients'), 'lost')['rows'];
    check(count($lost) === 1 && $lost[0]['client']['href'] === 'clientssummary.php?userid=1' && near($lost[0]['lost']['v'], 12), 'Clients lost lists the client and what they paid a month');

    echo "\nLater the same day\n";
    $before = moves();
    BiSnapshot::tick(30, true);
    check(moves() === $before, 'a refresh with nothing changed adds nothing');
    Capsule::table('tblhosting')->where('id', 1)->update(['domainstatus' => 'Active']);       // Alpha comes back
    Capsule::table('tblhostingaddons')->where('id', 1)->update(['recurring' => 40]);          // Beta: addon 100 -> 40 ...
    Capsule::table('tbldomains')->where('id', 1)->update(['status' => 'Cancelled']);          // ... domain gone (-336) ...
    Capsule::table('tblhosting')->where('id', 2)->update(['amount' => 1699]);                 // ... plan +500: net +104
    BiSnapshot::tick(30, true);
    $new = array_slice(moves(), count($before));
    sort($new);
    check($new === ["expansion:a1:-60@{$today}", "expansion:d1:-336@{$today}", "expansion:h2:500@{$today}", "reactivation:h1:12@{$today}"],
        'a client who came back is "came back", and a client who swaps items for a bigger total is one upgrade, not a loss and a sale');
    Capsule::table('tblhosting')->where('id', 2)->update(['amount' => 1500]);
    BiSnapshot::tick(30, true);
    $all = moves();
    check(end($all) === "contraction:h2:-199@{$today}", 'paying less is a downgrade');
    $w = steps(section(report('overview'), 'movement'));
    check(near($w['Clients who came back'], 12) && near($w['Clients lost'], -12) && isset($w['Downgrades and removed items']), 'the Overview shows came back and downgrades once they exist');

    // ── Money in ──────────────────────────────────────────────────────────────────────────────────────
    echo "\nMoney in\n";
    $thisMonth = date('Y-m-01') . ' 10:00:00';
    $lastMonth = date('Y-m-01', strtotime(date('Y-m-01') . ' -1 month')) . ' 10:00:00';
    $older = date('Y-m-05', strtotime(date('Y-m-01') . ' -3 months')) . ' 10:00:00';
    $pay = ['gateway' => 'examplepay', 'description' => 'Invoice Payment', 'amountin' => 0, 'amountout' => 0, 'fees' => 0, 'rate' => 1, 'transid' => '', 'invoiceid' => 0];
    Capsule::table('tblaccounts')->insert([
        ['userid' => 2, 'date' => $thisMonth, 'amountin' => 9500, 'rate' => 95, 'transid' => 'EX-1001'] + $pay,
        ['userid' => 2, 'date' => $lastMonth, 'amountin' => 8500, 'rate' => 85, 'transid' => 'EX-1002'] + $pay,
        ['userid' => 1, 'date' => $thisMonth, 'amountin' => 50, 'transid' => 'EX-1003'] + $pay,
        ['userid' => 1, 'date' => $thisMonth, 'amountout' => 10, 'transid' => 'EX-1004', 'description' => 'Refund'] + $pay,
        ['userid' => 1, 'date' => $lastMonth, 'amountin' => 40, 'transid' => 'EX-1005'] + $pay,
        // A credit note is not money: WHMCS 9 keeps it in the same table.
        ['userid' => 2, 'date' => $thisMonth, 'amountin' => 500, 'rate' => 95, 'description' => 'Applied Credit Note CN-1 to Invoice #9'] + $pay,
        ['userid' => 1, 'date' => $older, 'amountin' => 10, 'transid' => 'EX-1006', 'invoiceid' => 2] + $pay,
    ]);
    Capsule::table(Bi::KV)->where('k', 'like', 'cache:%')->delete(); // the twelve-month sums are kept for ten minutes
    Bi::reset();
    $o = report('overview');
    $cash = tile($o, 'cash');
    check(near($cash['value']['v'], 140) && $cash['delta']['dir'] === 'flat', 'in USD this month equals last month: 9,500 INR at 95 and 8,500 INR at 85 are both 100 USD');
    $fixed = tile(report('overview', ['view' => 'fixed']), 'cash');
    check(near($fixed['value']['v'], 140) && $fixed['delta']['dir'] === 'up', 'Fixed rate view shows the real growth the rate was hiding');
    $native = tile(report('overview', ['view' => 'native', 'currency' => 2]), 'cash');
    check(near($native['value']['v'], 9500) && $native['delta']['d'] === '+11.8%', 'Per currency view: INR money in grew 11.8%; the credit note is not counted');
    $months = section($o, 'cash_months')['chart'];
    check(count($months['x']) === 12 && near(end($months['series'][0]['values']), 140) && near($months['series'][0]['values'][8], 10), 'twelve months of money in, refunds taken off');
    $why = report('income_change');
    check(near(tile($why, 'volume')['value']['v'], 11.76) && near(tile($why, 'rate')['value']['v'], -11.76), 'Why money in changed: +11.76 USD real, -11.76 USD from the rate');
    $rows = section($why, 'by_currency')['rows'];
    check($rows[1]['code'] === 'INR' && $rows[1]['growth']['d'] === '+11.8%' && $rows[1]['rate_this'] === '95.00' && $rows[1]['rate_last'] === '85.00', 'it shows the rate the payments really came in at');

    // ── Overdue and first reply ───────────────────────────────────────────────────────────────────────
    echo "\nOverdue invoices and first reply\n";
    $day = function (int $n) { return date('Y-m-d', strtotime(($n >= 0 ? '+' : '') . $n . ' days')); };
    Capsule::table('tblinvoices')->insert([
        ['id' => 1, 'userid' => 2, 'date' => $day(-20), 'duedate' => $day(-10), 'total' => 950, 'status' => 'Unpaid'],
        ['id' => 2, 'userid' => 1, 'date' => $day(-60), 'duedate' => $day(-45), 'total' => 30, 'status' => 'Unpaid'],   // 10 already paid on it
        ['id' => 3, 'userid' => 1, 'date' => $day(-2), 'duedate' => $day(5), 'total' => 15, 'status' => 'Unpaid'],
        ['id' => 4, 'userid' => 1, 'date' => $day(-90), 'duedate' => $day(-80), 'total' => 99, 'status' => 'Paid'],
    ]);
    $o = report('overview');
    $overdue = tile($o, 'overdue');
    check(near($overdue['value']['v'], 30) && strpos($overdue['sub'], '2 invoices') === 0 && strpos($overdue['sub'], '$15.00 USD more is not due yet') !== false, 'overdue: 10 + 20 USD on 2 invoices; a part payment is taken off; not-due is separate');
    check(section($o, 'overdue_age')['chart']['series'][0]['values'] === [10.0, 20.0, 0.0, 0.0], 'overdue by age: counted from the due date');
    $rows = section(report('unpaid'), 'invoices')['rows'];
    check(count($rows) === 2 && $rows[0]['invoice']['href'] === 'invoices.php?action=edit&id=2' && near($rows[0]['owed']['v'], 20) && $rows[1]['owed']['d'] === 'Rs.950.00 INR', 'the list is biggest first across currencies, each in its own currency');

    $ago = function (float $hours) { return date('Y-m-d H:i:s', (int) (time() - $hours * 3600)); };
    Capsule::table('tbltickets')->insert([
        ['id' => 1, 'userid' => 1, 'date' => $ago(30), 'admin' => '', 'lastreply' => $ago(28)],
        ['id' => 2, 'userid' => 2, 'date' => $ago(20), 'admin' => '', 'lastreply' => $ago(16)],
        ['id' => 3, 'userid' => 2, 'date' => $ago(10), 'admin' => '', 'lastreply' => $ago(10)],          // not answered yet
        ['id' => 4, 'userid' => 2, 'date' => $ago(9), 'admin' => 'Staff Example', 'lastreply' => $ago(8)], // opened by staff
    ]);
    Capsule::table('tblticketreplies')->insert([
        ['tid' => 1, 'date' => $ago(28), 'admin' => 'Staff Example'], ['tid' => 1, 'date' => $ago(27), 'admin' => 'Staff Example'],
        ['tid' => 2, 'date' => $ago(19), 'admin' => ''], ['tid' => 2, 'date' => $ago(16), 'admin' => 'Staff Example'],
        ['tid' => 4, 'date' => $ago(8), 'admin' => 'Staff Example'],
    ]);
    $frt = tile(report('overview'), 'first_reply');
    check(near($frt['value']['v'], 3.0) && $frt['value']['d'] === '3.0 h' && strpos($frt['sub'], '2 tickets') !== false, 'first reply: the median of the first staff reply (2 h and 4 h), client replies and staff-opened tickets left out');

    // ── The catalogue and the free "Support and Sahdev" tab ───────────────────────────────────────────
    echo "\nCatalogue\n";
    $cat = BiReports::catalog();
    check($cat['v'] === 1 && $cat['unlocked'] === false && $cat['ready'] === true && $cat['run']['state'] === 'idle', 'the catalogue says the numbers are ready');
    check(array_column($cat['tabs'], 'key') === ['overview', 'brief', 'ask', 'inbox', 'clients', 'renewals', 'leaving', 'profit', 'pricing', 'income', 'team'] && $cat['tabs'][3]['locked'] === true && !isset($cat['tabs'][2]['count']) && $cat['tabs'][3]['locked'] === true, 'without the add-on the inbox tab is locked and counts nothing');
    check($cat['currencies'][1]['code'] === 'INR' && $cat['currencies'][0]['default'] === true && $cat['periods'] === [30, 90, 365], 'currencies and periods are offered');
    $locked = BiReports::run('old_price', []);
    check(isset($locked['locked']) && $locked['locked']['feature'] === 'business_reports' && !isset($locked['report']), 'a paid report answers "locked" with what it would show');
    check(BiReports::run('nope', [])['code'] === 'bad_request', 'an unknown report is refused');
    $team = report('team');
    check(tile($team, 'time_saved')['value']['d'] === '6.5 hrs' && $team['notices'][0]['text'] === 'Gateway spike: Failures doubled' && $team['notices'][0]['tone'] === 'warn', 'Support and Sahdev keeps time saved and the alerts of the old page');
    $problems = section($team, 'top_problems')['rows'];
    check($problems[0]['examples']['links'][1]['href'] === 'supporttickets.php?action=view&id=102' && $problems[0]['next']['href'] === 'addonmodules.php?module=sahdevcloud&action=incidents', 'top problems keep their example tickets and next step');
    check(section($team, 'gateways')['rows'][0]['rate']['d'] === '95%' && section($team, 'gateways')['rows'][0]['rate']['tone'] === 'good', 'payment gateways keep their success rate');
    check(json_encode($o) !== false && json_encode($team) !== false && SahdevCloud\Lib\ModuleLogger::$lines === [], 'every answer is plain JSON and nothing was logged as a warning');

    echo "\n" . ($failures === 0 ? "PASS: all {$passes} checks" : "FAIL: {$failures} of " . ($passes + $failures)) . "\n";
    exit($failures === 0 ? 0 : 1);
}
