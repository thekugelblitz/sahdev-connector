<?php
/**
 * Offline regression: Business reports, profit and pricing (BiProfit, BiPricing, BiIncome; 6.10.29).
 *
 * A small shop in two currencies with figures that can be checked by hand: what the servers, licences and
 * domains cost and how that is shared, payment fees and support per client, a client that only costs, prices
 * that drifted with the exchange rate, a price rise plan and its notice, the "what if" sums, promo codes, paid
 * invoices spread over the time they pay for, and how much of the income hangs on one client or server.
 * Real SQL on in-memory SQLite (or MySQL / MariaDB with SAHDEV_BI_MYSQL_DB); Sahdev Cloud is a stub.
 *
 *   php scratch/test_bi_profit.php
 */

namespace SahdevCloud\Lib {
    class ModuleLogger
    {
        public static $lines = [];
        public static function warning($ctx, $msg, $x = null) { self::$lines[] = "{$ctx}: {$msg}"; }
    }
    class PermissionService
    {
        const PERM_METRICS_VIEW = 'metrics_view';
        const PERM_SETTINGS_MANAGE = 'settings_manage';
        /** admin 1 may do everything, admin 2 may only view */
        public static function hasPermission($adminId, $permission)
        {
            return (int) $adminId === 1 || ((int) $adminId === 2 && $permission === self::PERM_METRICS_VIEW);
        }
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
    date_default_timezone_set('UTC');

    $root = dirname(__DIR__);
    foreach (['DiagnosticLock', 'Bi', 'BiSnapshot', 'BiReports', 'BiRevenue', 'BiFindings', 'BiChecks', 'BiClients', 'BiClientReports', 'BiAi', 'BiBrief', 'BiProfit', 'BiPricing', 'BiIncome', 'BiAsk', 'BiSupport', 'BiGoals', 'BiPage', 'Cloud/CloudProvider'] as $class) {
        require $root . '/lib/' . $class . '.php';
    }
    require __DIR__ . '/bi_fixture.php';

    use SahdevCloud\Lib\Bi;
    use SahdevCloud\Lib\BiChecks;
    use SahdevCloud\Lib\BiClientReports;
    use SahdevCloud\Lib\BiClients;
    use SahdevCloud\Lib\BiFindings;
    use SahdevCloud\Lib\BiIncome;
    use SahdevCloud\Lib\BiPage;
    use SahdevCloud\Lib\BiProfit;
    use SahdevCloud\Lib\BiSnapshot;
    use SahdevCloud\Lib\Cloud\CloudProvider;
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
    function runAll(): void
    {
        BiChecks::reset();
        BiClients::reset();
        BiClientReports::reset();
        BiFindings::reset();
        Bi::reset();
        for ($i = 0; $i < 8; $i++) {
            if (BiSnapshot::tick(60, $i === 0)['done']) { return; }
        }
        throw new RuntimeException('the run did not finish');
    }
    function report(string $key, array $params = [], array $view = []): array
    {
        $answer = BiPage::op('report', ['key' => $key, 'params' => $params] + $view, 1);
        if (!isset($answer['report'])) { throw new RuntimeException($key . ': ' . json_encode($answer)); }
        return $answer['report'];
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
    /** The row of a table whose column holds $text. */
    function row(array $section, string $column, string $text): array
    {
        foreach ($section['rows'] ?? [] as $r) {
            $cell = $r[$column];
            if ((is_array($cell) ? $cell['d'] : (string) $cell) === $text) { return $r; }
        }
        return [];
    }
    function control(array $report, string $key): array
    {
        foreach ($report['controls'] ?? [] as $c) { if ($c['key'] === $key) { return $c; } }
        return [];
    }

    /** Sahdev Cloud's AI endpoint: remembers what it was sent. */
    $ai = new class extends CloudProvider {
        public $calls = [];
        public function __construct() {}
        public function business(string $kind, array $body, int $timeout = 40): array
        {
            $this->calls[] = ['kind' => $kind] + $body;
            if ($kind === 'brief') { return ['status' => 'success', 'model' => 'Test model', 'lines' => [$body['facts'][0]]]; }
            if ($kind === 'reasons') { return ['status' => 'success', 'model' => 'Test model', 'items' => []]; }
            return ['status' => 'success', 'model' => 'Test model', 'subject' => 'Our prices from next month, Client 1',
                'body' => "Hello Client 1,\n\nOur prices rise by 15%. As a thank you, take 20% off your next order.\n\nExample Host"];
        }
    };

    bi_schema();
    Bi::ensureSchema();

    // ── The shop ──────────────────────────────────────────────────────────────────────────────────────
    Capsule::table('tblcurrencies')->insert([
        ['id' => 1, 'code' => 'USD', 'prefix' => '$', 'suffix' => ' USD', 'format' => 1, 'rate' => 1, 'default' => 1],
        ['id' => 2, 'code' => 'INR', 'prefix' => 'Rs.', 'suffix' => ' INR', 'format' => 2, 'rate' => 90, 'default' => 0],
    ]);
    Capsule::table('tblconfiguration')->insert(['setting' => 'CompanyName', 'value' => 'Example Host']);
    Capsule::table('tblservers')->insert([['id' => 1, 'name' => 'alpha', 'monthlycost' => 100], ['id' => 2, 'name' => 'beta', 'monthlycost' => 0]]);
    Capsule::table('tblproductgroups')->insert([['id' => 1, 'name' => 'Shared hosting'], ['id' => 2, 'name' => 'VPS']]);
    Capsule::table('tblproducts')->insert([
        ['id' => 1, 'name' => 'Starter', 'gid' => 1], ['id' => 2, 'name' => 'Business', 'gid' => 1], ['id' => 3, 'name' => 'VPS One', 'gid' => 2],
    ]);
    Capsule::table('tbladdons')->insert(['id' => 1, 'name' => 'Backups']);
    $price = function (int $product, int $currency, array $prices) {
        Capsule::table('tblpricing')->insert(['type' => 'product', 'currency' => $currency, 'relid' => $product] + $prices);
    };
    $price(1, 1, ['monthly' => 10, 'annually' => 100]);
    $price(1, 2, ['monthly' => 800, 'annually' => 9000]);   // monthly is worth 8.89: 11.1% under; yearly is worth 100: no gap
    $price(2, 1, ['monthly' => 20, 'annually' => 300]);
    $price(2, 2, ['monthly' => 1900]);                      // worth 21.11: 5.6% over
    $price(3, 1, ['monthly' => 50]);
    Capsule::table('tblclients')->insert([
        ['id' => 1, 'firstname' => 'Ada', 'lastname' => 'Example', 'companyname' => 'Example One Ltd', 'currency' => 1, 'country' => 'US'],
        ['id' => 2, 'firstname' => 'Ravi', 'lastname' => 'Example', 'companyname' => '', 'currency' => 2, 'country' => 'IN'],
        ['id' => 3, 'firstname' => 'Cora', 'lastname' => 'Example', 'companyname' => '', 'currency' => 1, 'country' => 'US'],
        ['id' => 4, 'firstname' => 'Dan', 'lastname' => 'Example', 'companyname' => '', 'currency' => 1, 'country' => 'US'],
    ]);
    Capsule::table('tblpromotions')->insert(['id' => 1, 'code' => 'WELCOME20', 'type' => 'Percentage', 'value' => 20, 'recurring' => 1]);
    $service = function (array $row) {
        Capsule::table('tblhosting')->insert($row + ['regdate' => day(-400), 'domain' => 'site' . $row['id'] . '.example.com']);
    };
    $service(['id' => 1, 'userid' => 1, 'packageid' => 1, 'server' => 1, 'amount' => 10, 'billingcycle' => 'Monthly', 'nextduedate' => day(10), 'promoid' => 1]);
    $service(['id' => 2, 'userid' => 1, 'packageid' => 3, 'server' => 2, 'amount' => 50, 'billingcycle' => 'Monthly', 'nextduedate' => day(40)]);
    $service(['id' => 3, 'userid' => 2, 'packageid' => 1, 'server' => 1, 'amount' => 800, 'billingcycle' => 'Monthly', 'nextduedate' => day(5)]);
    $service(['id' => 4, 'userid' => 3, 'packageid' => 2, 'server' => 1, 'amount' => 240, 'billingcycle' => 'Annually', 'nextduedate' => day(200), 'promoid' => 1]);
    $service(['id' => 5, 'userid' => 3, 'packageid' => 1, 'server' => 1, 'amount' => 0, 'billingcycle' => 'Free Account']);   // on the server, pays nothing
    $service(['id' => 6, 'userid' => 4, 'packageid' => 1, 'server' => 1, 'amount' => 10, 'billingcycle' => 'Monthly', 'domainstatus' => 'Cancelled', 'promoid' => 1]);
    $service(['id' => 7, 'userid' => 3, 'packageid' => 1, 'server' => 1, 'amount' => 10, 'billingcycle' => 'Monthly', 'domainstatus' => 'Terminated']);
    Capsule::table('tblhostingaddons')->insert(['id' => 1, 'hostingid' => 1, 'userid' => 1, 'addonid' => 1, 'recurring' => 5, 'billingcycle' => 'Monthly', 'nextduedate' => day(10), 'regdate' => day(-400)]);
    Capsule::table('tbldomains')->insert([
        ['id' => 1, 'userid' => 1, 'domain' => 'example.com', 'recurringamount' => 15, 'registrationperiod' => 1, 'nextduedate' => day(100), 'registrationdate' => day(-265)],
        ['id' => 2, 'userid' => 2, 'domain' => 'example.org', 'recurringamount' => 900, 'registrationperiod' => 1, 'nextduedate' => day(100), 'registrationdate' => day(-265)],
    ]);
    // Payments of the last year: client 1 lost 3% to fees, client 2 lost 2%, client 3 paid nothing yet.
    Capsule::table('tblpaymentgateways')->insert(['gateway' => 'paypal', 'setting' => 'name', 'value' => 'PayPal']);
    Capsule::table('tblaccounts')->insert([
        ['userid' => 1, 'gateway' => 'paypal', 'date' => day(-40) . ' 10:00:00', 'amountin' => 100, 'fees' => 3, 'rate' => 1, 'invoiceid' => 0],
        ['userid' => 2, 'gateway' => 'banktransfer', 'date' => day(-40) . ' 10:00:00', 'amountin' => 9000, 'fees' => 180, 'rate' => 90, 'invoiceid' => 0],
    ]);
    // Support: 3 staff replies for client 1 on a ticket linked to an incident, 6 for a former client who pays nothing.
    Capsule::table('tbltickets')->insert([['id' => 1, 'userid' => 1, 'date' => day(-10) . ' 09:00:00'], ['id' => 2, 'userid' => 4, 'date' => day(-5) . ' 09:00:00'], ['id' => 3, 'userid' => 1, 'date' => day(-200) . ' 09:00:00']]);
    foreach ([1 => 3, 2 => 6, 3 => 9] as $ticket => $n) {
        for ($i = 0; $i < $n; $i++) {
            Capsule::table('tblticketreplies')->insert(['tid' => $ticket, 'date' => day(-4) . ' 12:00:00', 'admin' => 'Staff Example']);
        }
        Capsule::table('tblticketreplies')->insert(['tid' => $ticket, 'date' => day(-4) . ' 11:00:00', 'admin' => '']);   // the client's own reply
    }
    Capsule::table('tblsahdevcli_incident_tickets')->insert(['incident_id' => 1, 'ticket_id' => 1]);
    // Paid invoices to spread: a year paid 30 days ago, a domain year that ended, a month, and lines that are not for a stretch of time.
    Capsule::table('tblinvoices')->insert([
        ['id' => 1, 'userid' => 3, 'date' => day(-35), 'duedate' => day(-30), 'datepaid' => day(-30) . ' 08:00:00', 'total' => 240, 'status' => 'Paid'],
        ['id' => 2, 'userid' => 2, 'date' => day(-405), 'duedate' => day(-400), 'datepaid' => day(-400) . ' 08:00:00', 'total' => 900, 'status' => 'Paid'],
        ['id' => 3, 'userid' => 1, 'date' => day(-12), 'duedate' => day(-10), 'datepaid' => day(-10) . ' 08:00:00', 'total' => 35, 'status' => 'Paid'],
        ['id' => 4, 'userid' => 1, 'date' => day(-2), 'duedate' => day(10), 'datepaid' => null, 'total' => 10, 'status' => 'Unpaid'],
    ]);
    Capsule::table('tblinvoiceitems')->insert([
        ['invoiceid' => 1, 'userid' => 3, 'type' => 'Hosting', 'relid' => 4, 'amount' => 240, 'duedate' => day(-30)],
        ['invoiceid' => 2, 'userid' => 2, 'type' => 'Domain', 'relid' => 2, 'amount' => 900, 'duedate' => day(-400)],
        ['invoiceid' => 3, 'userid' => 1, 'type' => 'Hosting', 'relid' => 1, 'amount' => 10, 'duedate' => day(-10)],
        ['invoiceid' => 3, 'userid' => 1, 'type' => 'Setup', 'relid' => 1, 'amount' => 25, 'duedate' => day(-10)],
        ['invoiceid' => 4, 'userid' => 1, 'type' => 'Hosting', 'relid' => 1, 'amount' => 10, 'duedate' => day(10)],
    ]);

    // ── Without the add-on ────────────────────────────────────────────────────────────────────────────
    echo "Locked\n";
    $locked = BiPage::op('report', ['key' => 'profit'], 1);
    check(($locked['locked']['title'] ?? '') === 'Profit and pricing' && !isset($locked['report']), 'the Profit tab says what it holds, and shows no number');
    check((BiPage::op('draft', ['report' => 'pricing', 'params' => []], 1)['locked']['feature'] ?? '') === 'business_reports', 'no price notice without the add-on');
    check(isset(BiPage::ajax(['op' => 'costs'], 1)['locked']), 'the Costs screen is locked too');
    Capsule::table('tblsahdevcli_settings')->update(['business_reports' => 1]);
    $tabs = array_column(BiPage::op('catalog', [], 1)['tabs'], 'key');
    check(array_slice($tabs, -4) === ['profit', 'pricing', 'income', 'team'], 'the three new tabs come before Support and Sahdev');

    Bi::saveSettings(['staff_hour_cost' => 12, 'support_minutes' => 10, 'ai' => 0]);
    runAll();

    // ── Costs ─────────────────────────────────────────────────────────────────────────────────────────
    echo "Costs\n";
    check((BiPage::ajax(['op' => 'costs'], 2)['code'] ?? '') === 'forbidden', 'an admin who may only view cannot open the costs');
    $costs = BiPage::ajax(['op' => 'costs'], 1);
    $groups = array_column($costs['groups'], null, 'key');
    $alpha = $groups['server']['rows'][0];
    check($alpha['label'] === 'alpha' && near($alpha['amount'], 100) && $alpha['source'] === 'whmcs' && $alpha['sub'] === '4 active accounts', 'a server starts with its Monthly Cost from WHMCS and its account count');
    check(array_column($groups['tld']['rows'], 'ref') === ['.com', '.org'] && array_column($groups['product']['rows'], 'label') === ['Business', 'Starter', 'VPS One'], 'only products and endings in use are listed');
    $save = [
        ['scope' => 'server', 'ref' => '2', 'amount' => '20', 'currency' => 1, 'months' => 1],
        ['scope' => 'server_acct', 'ref' => '1', 'amount' => '2', 'currency' => 1, 'months' => 12],   // always a month
        ['scope' => 'product', 'ref' => '3', 'amount' => '30', 'currency' => 1, 'months' => 1],
        ['scope' => 'addon', 'ref' => '1', 'amount' => '12', 'currency' => 1, 'months' => 12],
        ['scope' => 'tld', 'ref' => '.com', 'amount' => '9', 'currency' => 1, 'months' => 1],          // always a year
        ['scope' => 'tld', 'ref' => '.org', 'amount' => '450', 'currency' => 2],
        ['scope' => 'product', 'ref' => '1', 'amount' => '', 'currency' => 1],                         // empty: nothing saved
        ['scope' => 'nonsense', 'ref' => '1', 'amount' => '5'], ['scope' => 'tld', 'ref' => 'com; DROP', 'amount' => '5'], ['scope' => 'product', 'ref' => '0', 'amount' => '5'],
    ];
    $after = BiPage::ajax(['op' => 'costs_save', 'rows' => htmlspecialchars(json_encode($save), ENT_QUOTES)], 1);
    $saved = BiProfit::saved();
    check(Capsule::table(Bi::COSTS)->count() === 6, 'six costs are saved, the empty and the malformed ones are not');
    check($saved['server_acct']['1']['months'] === 1 && $saved['tld']['.com']['months'] === 12 && $saved['addon']['1']['months'] === 12, 'a cost per account is a month, a domain cost a year');
    check(array_column($after['groups'], null, 'key')['server']['rows'][1]['source'] === 'set', 'the screen comes back with what was saved');
    BiPage::ajax(['op' => 'costs_save', 'rows' => json_encode([['scope' => 'product', 'ref' => '3', 'amount' => '0']])], 1);
    check(!isset(BiProfit::saved()['product']['3']), 'a zero removes a cost');
    BiPage::ajax(['op' => 'costs_save', 'rows' => json_encode([['scope' => 'product', 'ref' => '3', 'amount' => '30', 'currency' => 1, 'months' => 1]])], 1);
    check((BiPage::ajax(['op' => 'costs_save', 'rows' => '[]'], 2)['code'] ?? '') === 'forbidden' && Capsule::table(Bi::COSTS)->count() === 6, 'a viewer cannot save costs');

    // ── Profit ────────────────────────────────────────────────────────────────────────────────────────
    echo "Profit\n";
    $r = report('profit');
    check(near(tile($r, 'income')['value']['v'], 95.97), 'income a month: 66.25 + 9.72 + 20.00');
    // servers 128.00 (alpha 100 + 4 x 2, beta 20), licences and domains 32.17, fees 2.68, support 6.00
    check(near(tile($r, 'costs')['value']['v'], 168.85) && near(tile($r, 'profit')['value']['v'], -72.88) && tile($r, 'profit')['value']['tone'] === 'bad', 'costs and what is left, in the red');
    check(strpos(tile($r, 'costs')['sub'], 'servers $128.00 USD') === 0, 'the cost tile says what it is made of');
    check(tile($r, 'losing')['value']['v'] === 4, 'four clients cost more than they pay');
    $loose = array_values(array_filter($r['notices'], function ($n) { return strpos($n['text'], 'carried by no paying service') !== false; }));
    check(count($loose) === 1 && strpos($loose[0]['text'], '$27.00 USD') === 0, 'the free account\'s share of the server is named, in no client\'s row');
    $clients = section($r, 'clients');
    check(array_map(function ($row) { return $row['client']['d']; }, $clients['rows']) === ['Ravi Example', 'Example One Ltd', 'Cora Example', 'Dan Example'], 'least left first');
    $one = row($clients, 'client', 'Example One Ltd');
    check(near($one['inc']['v'], 66.25) && near($one['srv']['v'], 47) && near($one['unit']['v'], 31.75) && near($one['fee']['v'], 1.99) && near($one['sup']['v'], 2) && near($one['left']['v'], -16.49),
        'client 1: servers 27 + 20, licences 30 + 1 + 0.75, 3% fees, 3 replies of 10 minutes at 12 an hour');
    check(near(row($clients, 'client', 'Cora Example')['fee']['v'], 0.5), 'a client with no payment yet gets the usual 2.5% fee');
    $dan = row($clients, 'client', 'Dan Example');
    check(near($dan['inc']['v'], 0) && near($dan['left']['v'], -4) && $dan['margin']['tone'] === 'muted', 'a former client who only takes support shows as a cost');
    check(control($r, 'show')['value'] === 'clients' && control($r, 'sort')['value'] === 'low', 'the controls say what is shown');
    $high = report('profit', ['show' => 'clients', 'sort' => 'high']);
    check(section($high, 'clients')['rows'][0]['client']['d'] === 'Dan Example', 'the other end of the list on request');
    check(control(report('profit', ['show' => 'x; DROP', 'sort' => ['a']]), 'show')['value'] === 'clients', 'a made-up choice falls back to the default');

    $products = section(report('profit', ['show' => 'products']), 'products');
    $vps = row($products, 'product', 'VPS One');
    check(near($vps['inc']['v'], 50) && near($vps['cost']['v'], 51.5) && $vps['left']['tone'] === 'bad', 'a product that costs more than it brings: 20 server + 30 licence + 1.50 fees');
    check(near(row($products, 'product', 'Addon: Backups')['cost']['v'], 1.15) && near(row($products, 'product', '.org domains')['cost']['v'], 0.43), 'addons and domain endings have their own rows');
    $servers = section(report('profit', ['show' => 'servers']), 'servers');
    $a = row($servers, 'server', 'alpha');
    check($a['all']['v'] === 4 && $a['free']['v'] === 1 && near($a['inc']['v'], 38.89) && near($a['cost']['v'], 108) && near($a['left']['v'], -69.11), 'a server: 4 accounts, 1 paying nothing, 108 against 38.89');
    $support = report('profit', ['show' => 'support']);
    check(near(tile($support, 'support')['value']['v'], 6) && tile($support, 'replies')['value']['v'] === 9 && near(tile($support, 'ours')['value']['v'], 33.33), 'support: 9 replies in 90 days, a third during our own incident');
    $rows = section($support, 'support')['rows'];
    check($rows[0]['client']['d'] === 'Dan Example' && $rows[0]['part']['d'] === 'No income' && $rows[1]['ours']['v'] === 3, 'who takes the most support, and what of it was our doing');
    check(tile($support, 'replies')['sub'] === 'on tickets opened in the last 90 days', 'old tickets are not counted');

    $inr = report('profit', [], ['view' => 'native', 'currency' => 2]);
    check(near(tile($inr, 'income')['value']['v'], 875) && count(section($inr, 'clients')['rows']) === 1 && near(section($inr, 'clients')['rows'][0]['srv']['v'], 2430), 'per currency: the INR client alone, costs turned into INR');

    Bi::saveSettings(['staff_hour_cost' => 0]);
    $hours = report('profit', ['show' => 'support']);
    check(tile($hours, 'support')['label'] === 'Support time a month' && near(tile($hours, 'support')['value']['v'], 0.5), 'with no hourly cost set, support is shown in hours');
    check(near(tile(report('profit'), 'costs')['value']['v'], 162.85), 'a changed setting is used at once, not a kept answer');
    Bi::saveSettings(['staff_hour_cost' => 12]);

    // ── Pricing ───────────────────────────────────────────────────────────────────────────────────────
    echo "Pricing\n";
    $r = report('pricing');
    check(control($r, 'show')['value'] === 'gaps' && count(control($r, 'show')['options']) === 4, 'the Pricing tab opens on the price gaps');
    $gaps = section($r, 'gaps');
    check(count($gaps['rows']) === 2 && $gaps['rows'][0]['product']['d'] === 'Starter' && $gaps['rows'][0]['cycle'] === 'Monthly' && near($gaps['rows'][0]['gap']['v'], -11.11), 'INR 800 is worth 8.89 against 10.00: 11.1% under');
    check(near($gaps['rows'][0]['diff']['v'], -1.11) && $gaps['rows'][0]['n']['v'] === 1 && near(tile($r, 'under')['value']['v'], 1.11), 'the gap times the one service at that price');
    check(near($gaps['rows'][1]['gap']['v'], 5.56) && !isset($gaps['rows'][1]['gap']['tone']), 'a price above the base is listed without alarm');
    Bi::saveSettings(['price_gap_percent' => 8]);
    check(count(section(report('pricing'), 'gaps')['rows']) === 1, 'the limit of the settings decides what counts as a gap');
    Bi::saveSettings(['price_gap_percent' => 5]);

    // A client on the at-risk list (set after the run: the nightly check would clear a hand-made finding).
    Capsule::table(Bi::FINDINGS)->insert(['grp' => 'risk', 'kind' => 'risk_client', 'ukey' => 'risk_client:3', 'client_id' => 3, 'subject' => 'Cora Example', 'state' => 'open', 'first_seen' => day(0), 'last_seen' => day(0)]);
    $from = day(30);
    $r = report('pricing', ['show' => 'rise']);
    check(control($r, 'percent')['value'] === 10 && control($r, 'from')['value'] === $from && control($r, 'scope')['value'] === 'all', 'the plan starts at 10%, a month from now, for everything');
    check(tile($r, 'reach')['value']['v'] === 4 && near(tile($r, 'extra')['value']['v'], 8.89) && near(tile($r, 'risk')['value']['v'], 2), 'four paid services, 8.89 more a month, 2.00 of it from a client at risk');
    $table = section($r, 'clients');
    check($table['rows'][0]['client']['d'] === 'Example One Ltd' && near($table['rows'][0]['extra']['v'], 6) && near($table['rows'][0]['after']['v'], 66), 'the client it reaches most first');
    check(row($table, 'client', 'Cora Example')['risk']['d'] === 'At risk' && row($table, 'client', 'Cora Example')['first'] === date('j M Y', strtotime(day(200))), 'a yearly service changes at its renewal, the at-risk client is marked');
    $bars = section($r, 'reach')['chart'];
    check(count($bars['x']) === 12 && $bars['x'][0] === substr($from, 0, 7) && near(end($bars['series'][0]['values']), 8.89) && $bars['series'][0]['values'][0] < 8.89, 'the rise arrives month by month, and in full within the year');
    check(($r['actions'] ?? []) === [], 'no notice button while AI text is off');
    $r = report('pricing', ['show' => 'rise', 'scope' => 'g1', 'percent' => 250, 'from' => '1999-01-01']);
    check(control($r, 'percent')['value'] === 100 && control($r, 'from')['value'] === day(0) && tile($r, 'reach')['value']['v'] === 3, 'what is typed is held to what is allowed; a group reaches its own services');
    check(tile(report('pricing', ['show' => 'rise', 'scope' => 'p3', 'percent' => 10]), 'extra')['value']['v'] == 5.0, 'one product alone');
    check(in_array(['value' => 'g2', 'label' => 'Group: VPS'], control($r, 'scope')['options'], true) && in_array(['value' => 'p2', 'label' => 'Business'], control($r, 'scope')['options'], true), 'groups and products can be picked');

    // The notice
    Bi::saveSettings(['ai' => 1]);
    CloudProvider::$testCurrent = function () use ($ai) { return $ai; };
    BiFindings::reset();
    $r = report('pricing', ['show' => 'rise', 'scope' => 'g1', 'percent' => 15, 'from' => $from]);
    check(($r['actions'][0]['kind'] ?? '') === 'draft' && $r['actions'][0]['params'] === ['scope' => 'g1', 'percent' => 15, 'from' => $from], 'with AI on, the plan offers its notice with the plan\'s own values');
    $draft = BiPage::op('draft', ['report' => 'pricing', 'params' => json_encode($r['actions'][0]['params'])], 1);
    $call = end($ai->calls);
    check($call['purpose'] === 'price' && $call['client'] === 'Client 1' && in_array('Prices rise by 15%.', $call['facts'], true) && in_array('The rise applies to: Shared hosting.', $call['facts'], true)
        && in_array('The message is from: Example Host', $call['facts'], true), 'the AI gets the plan as facts, and no client');
    check(strpos($draft['draft']['body'], 'Hello {$client_name},') === 0 && strpos($draft['draft']['subject'], '{$client_name}') !== false && strpos($draft['draft']['hint'], '{$client_name} is filled in by WHMCS') === 0,
        'the notice names the client with WHMCS\'s merge field, and says so');
    check(strpos($draft['draft']['note'] ?? '', '20') !== false, 'a discount the AI made up is flagged');
    check((BiPage::op('draft', ['report' => 'profit', 'params' => []], 1)['code'] ?? '') === 'bad_request', 'a report without a draft refuses');
    check(Capsule::table('tblhosting')->where('id', 1)->value('amount') == 10 && Capsule::table('tblpricing')->where('relid', 1)->where('currency', 1)->value('monthly') == 10, 'nothing in WHMCS changed');

    // What if
    $r = report('pricing', ['show' => 'whatif', 'price' => 10, 'leave' => 0, 'costs' => 0]);
    $steps = section($r, 'bridge')['chart']['steps'];
    $feeRate = 2.6819 / 95.9722;
    check(near($steps[0]['value'], -72.88) && near($steps[1]['value'], 95.9722 * 0.1 * (1 - $feeRate)) && near($steps[4]['value'], $steps[0]['value'] + $steps[1]['value']), 'a 10% rise with nobody leaving: the rise, less its payment fees');
    $r = report('pricing', ['show' => 'whatif', 'price' => 20, 'leave' => 10, 'costs' => 5]);
    $steps = section($r, 'bridge')['chart']['steps'];
    check(near($steps[0]['value'] + $steps[1]['value'] + $steps[2]['value'] + $steps[3]['value'], $steps[4]['value'], 0.03), 'the steps add up to what is left after');
    // fixed 120 (servers), moving 8 + 32.17 + 6 = 46.17
    $incomeAfter = 95.9722 * 1.2 * 0.9;
    $leftAfter = $incomeAfter * (1 - $feeRate) - (120 + 46.1667 * 0.9) * 1.05;
    check(near(tile($r, 'income')['value']['v'], $incomeAfter) && near(tile($r, 'left')['value']['v'], $leftAfter, 0.02), 'leavers take their income and their own costs, servers stay');
    check(near(section($r, 'sides')['rows'][2]['after']['v'], $leftAfter, 0.02) && control($r, 'leave')['value'] === 10, 'the table says the same as the tiles');
    $room = tile(report('pricing', ['show' => 'whatif', 'price' => 50, 'leave' => 0, 'costs' => 0]), 'room')['value']['v'];
    $at = report('pricing', ['show' => 'whatif', 'price' => 50, 'leave' => (int) floor($room), 'costs' => 0]);
    $past = report('pricing', ['show' => 'whatif', 'price' => 50, 'leave' => (int) ceil($room) + 1, 'costs' => 0]);
    check($room > 0 && tile($at, 'left')['value']['v'] >= -72.88 && tile($past, 'left')['value']['v'] < -72.88, 'the share of clients who may leave is where the change stops paying');

    // Promo codes
    $r = report('pricing', ['show' => 'promos']);
    $promo = section($r, 'promos')['rows'][0];
    check($promo['code']['d'] === 'WELCOME20' && $promo['offer'] === '20% off, on every renewal' && $promo['sold']['v'] === 3 && $promo['kept']['v'] === 2 && near($promo['part']['v'], 66.67), 'a code: sold three times, two still here');
    check(near($promo['inc']['v'], 30) && near($promo['off']['v'], 5), 'they pay 30 a month; the yearly one still gets 5 a month off today\'s price');
    check(near(tile($r, 'with')['value']['v'], 66.67) && near(tile($r, 'without')['value']['v'], 75), 'kept with a code against kept without one');

    // ── Income ────────────────────────────────────────────────────────────────────────────────────────
    echo "Income\n";
    $e = Bi::get('earned');
    $utc = new DateTimeZone('UTC');
    $today = new DateTimeImmutable(day(0), $utc);
    $left = function (int $startDays, int $months, float $amount) use ($today, $utc) {
        $start = new DateTimeImmutable(day($startDays), $utc);
        $end = $start->modify('+' . $months . ' months');
        return $amount * $today->modify('+1 day')->diff($end)->days / $start->diff($end)->days;
    };
    check($e['day'] === day(0) && near(array_sum($e['months'][1]), 250, 0.05), 'the nightly run spread the paid year and the paid month: 240 + 10, the setup fee and the unpaid invoice left out');
    check(near($e['prepaid'][1], $left(-30, 12, 240) + $left(-10, 1, 10), 0.02) && !isset($e['prepaid'][2]), 'paid for but not delivered: the days after today; a year that ended owes nothing');
    check(near(array_sum($e['months'][2]), 900 * (365 - (400 - 365) - 0) / 365, 80) && max($e['months'][2]) < 80, 'a past year is earned about a twelfth a month');
    $r = report('income');
    check(control($r, 'show')['value'] === 'earned' && near(tile($r, 'prepaid')['value']['v'], $e['prepaid'][1], 0.02), 'the Income tab opens on earned and prepaid');
    $line = section($r, 'earned')['chart'];
    check(count($line['x']) === 12 && $line['series'][0]['name'] === 'Earned' && $line['series'][1]['name'] === 'Money received' && array_sum($line['series'][1]['values']) > 0, 'twelve months of earned against received');
    check(near(array_sum(section($r, 'ahead')['chart']['series'][0]['values']), $e['prepaid'][1], 25), 'the months ahead hold what is paid in advance');
    Capsule::table(Bi::KV)->where('k', 'earned')->delete();
    Bi::reset();
    check((tile(report('income'), 'prepaid')['state'] ?? '') === 'collecting', 'before the first run it says so instead of showing zeros');

    $r = report('income', ['show' => 'sources']);
    check(near(tile($r, 'one')['value']['v'], 69.03) && tile($r, 'one')['value']['tone'] === 'warn' && near(tile($r, 'ten')['value']['v'], 100), 'one client brings 69% of the income');
    check(near(tile($r, 'method')['value']['v'], 50) && near(tile($r, 'server')['value']['v'], 52.1, 0.06), 'payment methods share evenly; one server carries just over half');
    $warn = array_column($r['notices'], 'text');
    check(count($warn) === 2 && strpos($warn[0], 'One client brings 69.0%') === 0 && strpos($warn[1], 'One server carries 52%') === 0, 'the page warns about the client and the server, not about payment methods');
    check(row(section($r, 'methods'), 'name', 'PayPal') !== [] && row(section($r, 'methods'), 'name', 'Banktransfer') !== [], 'payment methods by the name WHMCS shows, or their own key');
    check(near(row(section($r, 'countries'), 'name', 'US')['amount']['v'], 86.25) && near(row(section($r, 'groups'), 'name', 'VPS')['amount']['v'], 50) && near(row(section($r, 'groups'), 'name', 'Domains')['amount']['v'], 2.08),
        'the same income by country and by product group');

    // ── The run and the page ──────────────────────────────────────────────────────────────────────────
    echo "Run\n";
    check(in_array('earned', array_column(BiSnapshot::STEPS, 0), true) && array_search('earned', array_column(BiSnapshot::STEPS, 0), true) < array_search('brief', array_column(BiSnapshot::STEPS, 0), true),
        'the spreading runs before the brief closes the day');
    $rows = Capsule::table('tblhosting')->count() . '/' . Capsule::table('tblinvoices')->count() . '/' . Capsule::table('tblpricing')->count() . '/' . Capsule::table('tblpromotions')->count();
    runAll();
    check(is_array(Bi::get('earned')) && $rows === Capsule::table('tblhosting')->count() . '/' . Capsule::table('tblinvoices')->count() . '/' . Capsule::table('tblpricing')->count() . '/' . Capsule::table('tblpromotions')->count(),
        'a second run fills it again and writes nothing to WHMCS\'s own tables');
    check(SahdevCloud\Lib\ModuleLogger::$lines === [], 'nothing was logged as a problem: ' . implode(' | ', array_slice(SahdevCloud\Lib\ModuleLogger::$lines, 0, 3)));

    echo "\n" . ($failures === 0 ? "PASS: all {$passes} checks" : "FAIL: {$failures} of " . ($passes + $failures)) . "\n";
    exit($failures === 0 ? 0 : 1);
}
