<?php
/**
 * Offline regression: Business reports, clients and renewals (BiClients, BiClientReports, BiAi, BiBrief; 6.10.26).
 *
 * A small shop with one case per rule and a case that only looks like one: clients at risk (points per sign, a
 * client who pays nothing is left out), yearly renewals (monthly ones are WHMCS's job, a renewal that was paid
 * says so afterwards), former clients to win back (too little paid, left too recently), upgrade chances, the
 * renewal forecast and the reasons clients leave. Then the AI text: names, addresses and domains leave as tokens
 * and come back, a sentence with a number that is not in the facts is dropped, a draft is never sent.
 * Real SQL on in-memory SQLite (or MySQL / MariaDB with SAHDEV_BI_MYSQL_DB); Sahdev Cloud is a stub.
 *
 *   php scratch/test_bi_clients.php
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
    $capsule->addConnection(getenv('SAHDEV_BI_MYSQL_DB')
        ? ['driver' => 'mysql', 'host' => '127.0.0.1', 'port' => (int) (getenv('SAHDEV_BI_MYSQL_PORT') ?: 3306), 'database' => getenv('SAHDEV_BI_MYSQL_DB'),
            'username' => 'root', 'password' => '', 'charset' => 'utf8', 'collation' => 'utf8_unicode_ci', 'prefix' => '', 'strict' => false]
        : ['driver' => 'sqlite', 'database' => ':memory:']);
    $capsule->setAsGlobal();
    class_alias(Illuminate\Database\Capsule\Manager::class, 'WHMCS\Database\Capsule');
    error_reporting(E_ALL);
    set_error_handler(function ($level, $message, $file, $line) { throw new ErrorException($message, 0, $level, $file, $line); });

    $root = dirname(__DIR__);
    foreach (['DiagnosticLock', 'Bi', 'BiSnapshot', 'BiReports', 'BiRevenue', 'BiFindings', 'BiChecks', 'BiClients', 'BiClientReports', 'BiAi', 'BiBrief', 'BiProfit', 'BiPricing', 'BiIncome', 'BiAsk', 'BiSupport', 'BiGoals', 'BiPage', 'Cloud/CloudProvider'] as $class) {
        require $root . '/lib/' . $class . '.php';
    }
    require __DIR__ . '/bi_fixture.php';

    use SahdevCloud\Lib\Bi;
    use SahdevCloud\Lib\BiAi;
    use SahdevCloud\Lib\BiBrief;
    use SahdevCloud\Lib\BiChecks;
    use SahdevCloud\Lib\BiClientReports;
    use SahdevCloud\Lib\BiClients;
    use SahdevCloud\Lib\BiFindings;
    use SahdevCloud\Lib\BiPage;
    use SahdevCloud\Lib\BiReports;
    use SahdevCloud\Lib\BiSnapshot;
    use SahdevCloud\Lib\Cloud\CloudProvider;
    use SahdevCloud\Lib\ModuleLogger;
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
    function runAll(): void
    {
        BiChecks::reset();
        BiClients::reset();
        BiClientReports::reset();
        Bi::reset();
        for ($i = 0; $i < 6; $i++) {
            if (BiSnapshot::tick(60, $i === 0)['done']) { return; }
        }
        throw new RuntimeException('the run did not finish');
    }
    function tile(array $report, string $key): array
    {
        foreach ($report['tiles'] as $t) { if ($t['key'] === $key) { return $t; } }
        return [];
    }
    function section(array $report, string $key): array
    {
        foreach ($report['sections'] as $s) { if ($s['key'] === $key) { return $s; } }
        return [];
    }

    /** Sahdev Cloud's AI endpoint: remembers what it was sent and answers as told. */
    $ai = new class extends CloudProvider {
        public $calls = [];
        public $fail = false;
        public function __construct() {}
        public function business(string $kind, array $body, int $timeout = 40): array
        {
            $this->calls[] = ['kind' => $kind] + $body;
            if ($this->fail) { throw new \Exception('Your Sahdev credits have run out.'); }
            if ($kind === 'reasons') {
                return ['status' => 'success', 'model' => 'Test model', 'items' => array_map(function ($i) { return ['id' => $i['id'], 'category' => 'no_longer_needed']; }, $body['items'])];
            }
            if ($kind === 'brief') {
                return ['status' => 'success', 'model' => 'Test model', 'lines' => ['"lines": [', $body['facts'][0], 'Call Client 1 first.', 'Revenue grew 999% this week.']];
            }
            return ['status' => 'success', 'model' => 'Test model', 'subject' => 'A quick note',
                'body' => "Hello Client 1,\n\nWe saw an unpaid invoice on your account. We can offer 20% off this month.\n\nExample Host"];
        }
    };
    function sent($ai, string $kind): array
    {
        return array_values(array_filter($ai->calls, function ($c) use ($kind) { return $c['kind'] === $kind; }));
    }

    bi_schema();
    Bi::ensureSchema();

    // ── The shop ─────────────────────────────────────────────────────────────────────────────
    Capsule::table('tblcurrencies')->insert([
        ['id' => 1, 'code' => 'USD', 'prefix' => '$', 'suffix' => ' USD', 'format' => 1, 'rate' => 1, 'default' => 1],
        ['id' => 2, 'code' => 'INR', 'prefix' => 'Rs.', 'suffix' => ' INR', 'format' => 2, 'rate' => 90, 'default' => 0],
    ]);
    Capsule::table('tblconfiguration')->insert(['setting' => 'CompanyName', 'value' => 'Example Host']);
    Capsule::table('tblclients')->insert([
        ['id' => 1, 'firstname' => 'Alpha', 'lastname' => 'Example', 'currency' => 1],
        ['id' => 2, 'firstname' => 'Beta', 'lastname' => 'Example', 'currency' => 1],
        ['id' => 3, 'firstname' => 'Gamma', 'lastname' => 'Example', 'currency' => 2],
        ['id' => 4, 'firstname' => 'Delta', 'lastname' => 'Example', 'currency' => 1],
        ['id' => 5, 'firstname' => 'Echo', 'lastname' => 'Example', 'currency' => 1],
        ['id' => 6, 'firstname' => 'Foxtrot', 'lastname' => 'Example', 'currency' => 1],
        ['id' => 7, 'firstname' => 'Golf', 'lastname' => 'Example', 'currency' => 1],
        ['id' => 8, 'firstname' => 'Henry', 'lastname' => 'Hotel', 'currency' => 1],
        ['id' => 9, 'firstname' => 'India', 'lastname' => 'Example', 'currency' => 2],
        ['id' => 10, 'firstname' => 'Juliet', 'lastname' => 'Example', 'currency' => 1],
    ]);
    Capsule::table('tblproducts')->insert([['id' => 1, 'name' => 'Starter'], ['id' => 2, 'name' => 'Business']]);
    Capsule::table('tblproduct_upgrade_products')->insert(['product_id' => 1, 'upgrade_product_id' => 2]);
    Capsule::table('tblpricing')->insert([
        ['type' => 'product', 'currency' => 1, 'relid' => 1, 'monthly' => 10, 'annually' => 120],
        ['type' => 'product', 'currency' => 2, 'relid' => 1, 'monthly' => 900, 'annually' => 10800],
        ['type' => 'product', 'currency' => 1, 'relid' => 2, 'monthly' => 20, 'annually' => 240],
        ['type' => 'product', 'currency' => 2, 'relid' => 2, 'monthly' => 1500, 'annually' => 18000],
    ]);
    $service = function (int $id, int $client, float $amount, string $cycle, int $dueIn, array $more = []) {
        Capsule::table('tblhosting')->insert($more + ['id' => $id, 'userid' => $client, 'packageid' => 1, 'regdate' => day(-400), 'domain' => 'site' . $id . '.example.com',
            'domainstatus' => 'Active', 'amount' => $amount, 'billingcycle' => $cycle, 'nextduedate' => day($dueIn)]);
    };
    $service(1, 1, 20, 'Monthly', 15, ['domain' => 'alpha.example.com']);
    $service(2, 2, 10, 'Monthly', 100);
    $service(3, 3, 900, 'Monthly', 40);
    $service(4, 3, 900, 'Monthly', -10, ['domainstatus' => 'Suspended']);
    $service(5, 4, 30, 'Monthly', -50, ['domainstatus' => 'Suspended']);
    $service(6, 5, 120, 'Annually', 20, ['domain' => 'echo.example.com']);
    $service(7, 5, 200, 'Annually', 80);
    $service(8, 5, 10, 'Monthly', 5);
    $service(9, 6, 25, 'Monthly', -100, ['domainstatus' => 'Cancelled']);
    $service(10, 7, 5, 'Monthly', -90, ['domainstatus' => 'Cancelled', 'termination_date' => day(-10)]);
    $service(11, 8, 40, 'Monthly', -60, ['domainstatus' => 'Cancelled']);
    $service(12, 9, 900, 'Monthly', 70, ['diskusage' => 900, 'disklimit' => 1000, 'bwusage' => 100, 'bwlimit' => 1000]);
    Capsule::table('tblhostingaddons')->insert(['id' => 1, 'hostingid' => 6, 'userid' => 5, 'name' => 'Backups', 'status' => 'Active', 'recurring' => 30, 'billingcycle' => 'Annually',
        'nextduedate' => day(-5), 'regdate' => day(-400)]);
    Capsule::table('tbldomains')->insert([
        ['id' => 1, 'userid' => 5, 'domain' => 'echo-example.com', 'status' => 'Active', 'recurringamount' => 15, 'registrationperiod' => 1, 'nextduedate' => day(10), 'donotrenew' => 1],
        ['id' => 2, 'userid' => 10, 'domain' => 'juliet-one.example', 'status' => 'Active', 'recurringamount' => 12, 'registrationperiod' => 1, 'nextduedate' => day(200), 'donotrenew' => 0],
        ['id' => 3, 'userid' => 10, 'domain' => 'juliet-two.example', 'status' => 'Active', 'recurringamount' => 12, 'registrationperiod' => 1, 'nextduedate' => day(200), 'donotrenew' => 0],
    ]);
    Capsule::table('tblinvoices')->insert([
        ['id' => 1, 'userid' => 1, 'date' => day(-55), 'duedate' => day(-45), 'total' => 20, 'status' => 'Unpaid'],
        ['id' => 2, 'userid' => 4, 'date' => day(-60), 'duedate' => day(-50), 'total' => 30, 'status' => 'Unpaid'],
    ]);
    $pay = function (int $client, float $amount, int $daysAgo) {
        Capsule::table('tblaccounts')->insert(['userid' => $client, 'currency' => 0, 'gateway' => 'bank', 'date' => day(-$daysAgo) . ' 10:00:00', 'description' => 'Invoice Payment',
            'amountin' => $amount, 'rate' => 1, 'transid' => 'TEST-' . $client . '-' . $daysAgo, 'invoiceid' => 0]);
    };
    $pay(6, 300, 100);
    $pay(7, 50, 90);
    $pay(8, 500, 10);
    Capsule::table('tblcancelrequests')->insert([
        ['id' => 1, 'date' => day(-2) . ' 09:00:00', 'relid' => 1, 'reason' => 'Moving to another host next month'],
        ['id' => 2, 'date' => day(-20) . ' 09:00:00', 'relid' => 9, 'reason' => 'Too expensive for us'],
        ['id' => 3, 'date' => date('Y-m-d H:i:s'), 'relid' => 11, 'reason' => 'We are restructuring our online presence. Regards, Henry Hotel, henry@hotel-example.com'],
    ]);
    foreach ([1, 2, 3] as $n) {
        Capsule::table('tbltickets')->insert(['userid' => 2, 'date' => day(-$n) . ' 08:00:00']);
    }

    echo "Without the add-on\n";
    runAll();
    $cat = BiReports::catalog();
    check(Capsule::table(Bi::FINDINGS)->whereIn('grp', BiFindings::SCOPES['clients'])->count() === 0 && Bi::get('brief') === null, 'without the add-on no client is checked and no brief is written');
    check(BiPage::op('findings', ['scope' => 'clients'], 1)['locked']['title'] === 'Clients and renewals' && BiPage::op('report', ['key' => 'brief'], 1)['locked']['title'] === 'Clients and renewals'
        && BiPage::op('findings', [], 1)['locked']['title'] === 'Money to act on', 'the new tabs say what they hold; the first list keeps its own text');
    check(BiPage::op('draft', ['id' => 1], 1)['locked']['feature'] === 'business_reports', 'no draft without the add-on');

    Capsule::table('tblsahdevcli_settings')->update(['business_reports' => 1]);
    runAll();
    // A downgrade in the ledger is one of the signs: the baseline run has none, so one is planted and the checks run again.
    Capsule::table(Bi::MOVES)->insert(['day' => day(-10), 'client_id' => 3, 'currency_id' => 2, 'kind' => 'h', 'rel_id' => 3, 'move' => 'contraction', 'delta' => -100, 'rate' => 90]);
    runAll();

    echo "Clients at risk\n";
    $risk = found('risk_client');
    check(array_keys($risk) === ['risk:1', 'risk:3'], 'two clients are listed: one with an unpaid invoice and a cancel request, one suspended after a downgrade');
    check(isset($risk['risk:1']) && $risk['risk:1']->subject === 'Risk 75 of 100 · 1 active item' && near($risk['risk:1']->amount, 20) && $risk['risk:1']->per === 'month',
        'the score adds the points of each sign, and the amount is what the client pays a month');
    check(isset($risk['risk:1']) && $risk['risk:1']->data['reasons'] === ['Asked to cancel alpha.example.com, which is still active (40 points)', 'An unpaid invoice, 45 days overdue (35 points)'],
        'every sign is shown with its points, the heaviest first');
    check(isset($risk['risk:3']) && (int) $risk['risk:3']->currency_id === 2 && near($risk['risk:3']->amount, 900), 'a client is counted in their own currency');
    check(!isset($risk['risk:2']), 'three tickets alone are under the limit');
    check(!isset($risk['risk:4']), 'a client who pays nothing now is not "at risk": there is nothing left to lose');

    echo "Renewals to look after\n";
    $renew = found('renew_due');
    check(array_keys($renew) === ['renew:a1:' . day(-5), 'renew:d1:' . day(10), 'renew:h6:' . day(20)], 'a yearly service, a domain and an overdue yearly addon are listed; monthly renewals and far ones are not');
    $one = $renew['renew:h6:' . day(20)] ?? null;
    check($one && near($one->amount, 120) && $one->per === 'once' && $one->subject === 'Starter (echo.example.com)' && $one->data['reasons'][0] === 'Due on ' . BiReports::day(day(20)) . ' (in 20 days)',
        'a renewal shows what it is, the amount and when it is due');
    check(in_array('Renewal is switched off in WHMCS: it will not be invoiced', $renew['renew:d1:' . day(10)]->data['reasons'] ?? [], true), 'a domain with renewal switched off says so');
    check(strpos($renew['renew:a1:' . day(-5)]->data['reasons'][0] ?? '', '5 days overdue') !== false, 'an overdue renewal says how late it is');

    echo "Clients to win back\n";
    $win = found('winback_client');
    check(array_keys($win) === ['winback:6'], 'one former client is worth a message; one paid too little and one left only days ago');
    check(isset($win['winback:6']) && near($win['winback:6']->amount, 25) && $win['winback:6']->data['reasons'][0] === 'Paid $300.00 USD in all'
        && in_array('Reason for leaving: Price', $win['winback:6']->data['reasons'], true) && in_array('Before you write: check that this is better now', $win['winback:6']->data['reasons'], true),
        'it shows what they paid, why they left and what to check first');

    echo "Upgrade chances\n";
    $up = found('up_usage');
    check(array_keys($up) === ['up:h12'] && near($up['up:h12']->amount, 600) && (int) $up['up:h12']->currency_id === 2
        && $up['up:h12']->data['reasons'] === ['Uses 900 MB of 1,000 MB disk space (90%)', 'Next plan: Business at Rs.1,500.00 INR monthly'],
        'a service at 90% of its disk space is listed with the next plan and what it would add a month');
    $dom = found('up_domain_only');
    check(array_keys($dom) === ['updom:10'] && $dom['updom:10']->subject === '2 domains, no hosting with you' && $dom['updom:10']->per === '', 'a client with only domains here is listed, with no amount made up');

    echo "The two lists\n";
    $cat = BiReports::catalog();
    $tabs = array_column($cat['tabs'], null, 'key');
    $clients = BiFindings::listFor(['scope' => 'clients']);
    $money = BiFindings::listFor([]);
    check($tabs['clients']['scope'] === 'clients' && $tabs['clients']['count'] === 8 && $clients['total'] === 8 && $clients['scope'] === 'clients', 'the tab "Clients to act on" counts its 8 findings');
    check(array_column($clients['groups'], 'open', 'key') === ['risk' => 2, 'renewal' => 3, 'winback' => 1, 'upgrade' => 2], 'grouped: at risk 2, renewals 3, win back 1, upgrades 2');
    check($money['scope'] === 'money' && array_column($money['groups'], 'key') === ['server', 'billing', 'lost'] && $tabs['inbox']['count'] === $money['total']
        && !array_intersect(array_column($money['items'], 'group'), BiFindings::SCOPES['clients']), 'a request without a scope is still "Money to act on", with none of the client findings in it');
    check(near($clients['summary']['monthly']['v'], 20 + 10 + 25 + 600 / 90, 0.02) && near($clients['summary']['once']['v'], 120 + 15 + 30), 'each list adds up only its own findings');
    $byKind = array_column($clients['items'], null, 'kind');
    check($byKind['risk_client']['draft'] === false && $byKind['risk_client']['outcome'] === null && $clients['summary']['labels']->once_sub === 'renewals that are coming up'
        && (array) $money['summary']['labels'] === [], 'no draft is offered while AI cannot write one; the list of clients names its own tiles');
    check(BiFindings::listFor(['scope' => 'clients', 'group' => 'server'])['group'] === '' && BiFindings::listFor(['group' => 'risk'])['group'] === '', 'a group of the other list is not accepted');

    echo "What became of a renewal\n";
    Capsule::table('tblhosting')->where('id', 6)->update(['nextduedate' => day(385)]);
    Capsule::table('tblhostingaddons')->where('id', 1)->update(['status' => 'Cancelled']);
    runAll();
    $gone = found('renew_due', ['cleared']);
    check(($gone['renew:h6:' . day(20)]->data['outcome'] ?? null) === ['d' => 'Renewed: $120.00 USD kept', 'tone' => 'good'], 'a renewal that was paid says so: Renewed, $120.00 kept');
    check(($gone['renew:a1:' . day(-5)]->data['outcome'] ?? null) === ['d' => 'Not renewed: $30.00 USD lost', 'tone' => 'bad'], 'a renewal that was cancelled says what was lost');
    $shown = BiFindings::listFor(['scope' => 'clients', 'state' => 'cleared']);
    check(count($shown['items']) === 2 && $shown['items'][0]['outcome']['tone'] !== '' && $shown['items'][0]['draft'] === false, 'the outcome is on the finding, and a closed one offers no draft');
    Capsule::table('tblhosting')->where('id', 6)->update(['nextduedate' => day(20)]);
    Capsule::table('tblhostingaddons')->where('id', 1)->update(['status' => 'Active']);
    runAll();

    echo "Renewal forecast\n";
    $view = Bi::view([]);
    $forecast = BiClientReports::renewals($view, []);
    check(near(tile($forecast, 'due30')['value']['v'], 150) && (tile($forecast, 'likely30')['state'] ?? '') === 'collecting' && (tile($forecast, 'rate')['state'] ?? '') === 'collecting',
        'due in 30 days: 150; with too few past renewals it gives no estimate');
    $bars = section($forecast, 'forecast')['chart'];
    check($bars['x'] === ['Next 30 days', '31 to 60 days', '61 to 90 days'] && count($bars['series']) === 1 && $bars['series'][0]['values'] === [150.0, 10.0, 210.0],
        'three windows: 150, then 10 (an INR service at that rate), then 210');
    check(near(tile($forecast, 'risk90')['value']['v'], 30), 'due from clients at risk: 30');
    for ($i = 0; $i < 25; $i++) {
        $id = (int) Capsule::table('tblinvoices')->insertGetId(['userid' => 2, 'date' => day(-70), 'duedate' => day(-60), 'total' => 10, 'status' => $i < 20 ? 'Paid' : 'Cancelled']);
        Capsule::table('tblinvoiceitems')->insert(['invoiceid' => $id, 'userid' => 2, 'type' => 'Hosting', 'relid' => 2, 'description' => 'Starter', 'amount' => 10]);
    }
    Bi::set('cache:renewal_rates', null);
    $forecast = BiClientReports::renewals($view, []);
    $bars = section($forecast, 'forecast')['chart'];
    check(near(tile($forecast, 'likely30')['value']['v'], 120) && near(tile($forecast, 'rate')['value']['v'], 80) && $bars['series'][0]['values'][0] === 120.0 && $bars['series'][1]['values'][0] === 30.0,
        'with 20 of 25 past renewals paid, 80% of what is due is likely: 120 of 150');
    $native = BiClientReports::renewals(Bi::view(['view' => 'native', 'currency' => 2]), []);
    check(near(section($native, 'forecast')['chart']['series'][0]['values'][1] + section($native, 'forecast')['chart']['series'][1]['values'][1], 900), 'per currency: the INR service is 900 in its own money');

    echo "Why clients leave\n";
    $leaving = BiClientReports::leaving($view, []);
    $reasons = array_column(section($leaving, 'reasons')['rows'], null, 'reason');
    check(tile($leaving, 'ended')['value']['v'] === 4 && near(tile($leaving, 'lost')['value']['v'], 90) && tile($leaving, 'saveable')['value']['v'] === 1, 'four services leaving, 90 a month, one can still be saved');
    check(near($reasons['Price']['value']['v'], 25) && near($reasons['Moved to another host']['value']['v'], 20) && near($reasons['Ended without a request']['value']['v'], 5)
        && near($reasons['Other or not said']['value']['v'], 40) && tile($leaving, 'top')['value'] === 'Other or not said', 'plain word rules sort "too expensive" and "moving to another host"; the rest is "Other"');
    $rows = section($leaving, 'requests')['rows'];
    check(count($rows) === 3 && $rows[0]['client']['d'] === 'Henry Hotel' && $rows[2]['now']['d'] === 'Still active', 'the latest requests are listed with the client and whether the service is still active');

    echo "AI text\n";
    check(BiAi::enabled() === false && sent($ai, 'reasons') === [], 'not connected to Sahdev Cloud: no AI, and everything above worked without it');
    CloudProvider::$testCurrent = function () use ($ai) { return $ai; };
    check(BiAi::enabled() === true, 'connected, with the add-on and AI on in Settings: AI text is available');
    BiFindings::reset();
    $byKind = array_column(BiFindings::listFor(['scope' => 'clients'])['items'], null, 'kind');
    check($byKind['risk_client']['draft'] === true && $byKind['renew_due']['draft'] === true && $byKind['up_domain_only']['draft'] === true && BiFindings::listFor([])['items'][0]['draft'] === false,
        'now a message can be drafted, for client findings only');
    check(BiAi::unknownNumbers('They pay $1,200.50 and 3 invoices are late', ['Pays 1200.5 a month', '3 invoices overdue']) === []
        && BiAi::unknownNumbers('We can offer 20% off', ['Pays 1200.5 a month']) === ['20'], 'a number counts as known however it is written, and an invented one is found');

    check(BiAi::sortReasons() === 1 && count(sent($ai, 'reasons')) === 1, 'only the request the word rules could not place is sent');
    $text = sent($ai, 'reasons')[0]['items'][0]['text'];
    check(strpos($text, 'Henry') === false && strpos($text, 'hotel-example.com') === false && strpos($text, 'Client 1') !== false && strpos($text, 'Address 1') !== false,
        'the client\'s name and email address leave WHMCS as tokens');
    BiClientReports::reset();
    $leaving = BiClientReports::leaving($view, []);
    check(tile($leaving, 'top')['value'] === 'No longer needed' && BiAi::sortReasons() === 0 && count(sent($ai, 'reasons')) === 1, 'AI\'s answer is kept: the reason moves out of "Other" and is never sent again');

    $mails = [];
    BiBrief::$mailer = function ($subject, $html) use (&$mails) { $mails[] = [$subject, $html]; return true; };
    Bi::saveSettings(['brief_email' => 1]);
    Bi::reset();
    $brief = BiBrief::build();
    $facts = implode("\n", $brief['facts']);
    check(strpos($facts, 'Recurring revenue is $') === 0 && strpos($facts, '2 clients are at risk of leaving. Together they pay $30.00 USD a month.') !== false
        && strpos($facts, 'The biggest client at risk is Alpha Example, who pays $20.00 USD a month.') !== false && strpos($facts, '1 yearly renewal is overdue and not paid yet.') !== false
        && strpos($facts, '1 client asked to cancel a service since yesterday.') !== false, 'the brief\'s facts are worked out here, in the main currency');
    $call = sent($ai, 'brief')[0];
    check(strpos(implode("\n", $call['facts']), 'Alpha') === false && strpos(implode("\n", $call['facts']), 'Client 1') !== false, 'the facts leave without the client\'s name');
    check(count($brief['lines']) === 2 && $brief['lines'][0] === $brief['facts'][0] && $brief['lines'][1] === 'Call Alpha Example first.' && $brief['model'] === 'Test model',
        'the name is put back, and the sentence with a number that is in no fact (999%) and the frame of a JSON answer are dropped');
    BiBrief::build();
    check(count(sent($ai, 'brief')) === 1 && count($mails) === 1 && strpos($mails[0][0], 'Sahdev morning brief: ') === 0 && strpos($mails[0][1], '<li>') !== false,
        'the same numbers are not sent to AI twice, and the brief is emailed once a day');
    $today = BiPage::op('report', ['key' => 'brief'], 1)['report'];
    check($today['sections'][0]['key'] === 'today' && strpos($today['sections'][0]['by'], 'Written by AI (Test model)') === 0 && count($today['tiles']) === 4 && tile($today, 'risk')['value'] === ['d' => '2', 'v' => 2, 'tone' => 'warn'],
        'the "Today" page shows the sentences, says AI wrote them, and has four tiles');

    $id = (int) $risk['risk:1']->id;
    $draft = BiPage::op('draft', ['id' => $id], 1);
    $call = sent($ai, 'draft')[0];
    check($draft['status'] === 'success' && strpos($draft['draft']['body'], 'Hello Alpha Example,') === 0 && $draft['draft']['subject'] === 'A quick note' && $draft['draft']['model'] === 'Test model'
        && substr($draft['draft']['body'], -12) === 'Example Host', 'a draft comes back with the client\'s real name, and other words stay as they were');
    check(strpos($draft['draft']['note'] ?? '', '20') !== false, 'a figure that is not in the facts (20% off) is pointed out to staff');
    check($call['purpose'] === 'risk' && $call['client'] === 'Client 1' && strpos(implode("\n", $call['facts']), 'points') === false && strpos(implode("\n", $call['facts']), 'Risk 75') === false
        && strpos(implode("\n", $call['facts']), 'alpha.example.com') === false && strpos(implode("\n", $call['facts']), 'Alpha') === false,
        'AI is told the purpose and the facts, not the risk score, the name or the domain');
    $moneyId = (int) Capsule::table(Bi::FINDINGS)->whereIn('grp', BiFindings::SCOPES['money'])->value('id');
    check(BiPage::op('draft', ['id' => $moneyId], 1)['code'] === 'bad_request' && BiPage::op('draft', ['id' => 999999], 1)['code'] === 'bad_request', 'no draft for a money finding or an unknown one');
    Bi::saveSettings(['ai_names' => 1]);
    Bi::reset();
    check(BiAi::masking([1])['hide']('Alpha Example at alpha.example.com') === 'Alpha Example at alpha.example.com', 'with "AI may see client names" on, text goes as it is');
    Bi::saveSettings(['ai_names' => 0]);
    Bi::reset();
    $ai->fail = true;
    $failed = BiPage::op('draft', ['id' => $id], 1);
    check($failed['status'] === 'error' && $failed['code'] === 'ai_unavailable' && $failed['message'] === 'Your Sahdev credits have run out.', 'when Sahdev Cloud refuses, staff see its reason');
    $ai->fail = false;
    Bi::saveSettings(['ai' => 0]);
    Bi::reset();
    $before = count($ai->calls);
    $off = BiPage::op('draft', ['id' => $id], 1);
    BiBrief::build();
    check($off['code'] === 'ai_unavailable' && count($ai->calls) === $before && Bi::get('brief')['lines'] !== [] , 'AI switched off in Settings: no call is made; today\'s sentences for unchanged numbers are kept');

    $json = json_encode([$clients, $forecast, $leaving, $today, $draft]);
    check($json !== false && array_filter(ModuleLogger::$lines, function ($l) { return strpos($l, 'credits') === false; }) === [], 'every answer is plain JSON and nothing but the refused draft was logged');

    echo "\n" . ($failures === 0 ? "PASS: all {$passes} checks" : "FAIL: {$failures} of " . ($passes + $failures)) . "\n";
    exit($failures === 0 ? 0 : 1);
}
