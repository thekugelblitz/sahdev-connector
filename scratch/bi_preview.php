<?php
/**
 * Developer preview of the Business page (lib/BiPage.php) with an invented shop, without WHMCS.
 *
 * Not a test and never loaded by the module. It runs the real page, the real reports and the real checks on a
 * SQLite file filled with invented clients (example.com addresses), so the screens can be looked at in a browser:
 *
 *   php -S 127.0.0.1:8177 scratch/bi_preview.php
 *   http://127.0.0.1:8177/admin/addonmodules.php            Dark theme, add-on on
 *   ...?theme=white | dark | black    ...?addon=0 (the locked tabs)    ...?fresh=1 (before the first run)    ...?reseed=1
 *   POST /modules/addons/sahdevcloud/console.php    what the Sahdev Cloud portal asks (bi_read, bi_write), unsigned
 *
 * The shop sells in USD, INR and EUR. Over its 90 days the INR rate goes from 85 to 95 per dollar: the case the
 * currency views exist for.
 */

namespace SahdevCloud\Lib {
    class ModuleLogger
    {
        public static function warning($ctx, $msg, $x = null) { error_log("{$ctx}: {$msg}"); }
    }
    class PermissionService
    {
        const PERM_METRICS_VIEW = 'metrics_view';
        const PERM_SETTINGS_MANAGE = 'settings_manage';
        public static function hasPermission($adminId, $permission) { return true; }
    }
    class StaffStats
    {
        const SAVED_MINUTES = ['autopilot_reply' => 6, 'autopilot_draft' => 4, 'fix_applied' => 10, 'check_run' => 3];
        public static function timeSaved($month = null)
        {
            // The current month as it was, earlier months a little less each (6.10.30: Sahdev's value, six months).
            $back = $month ? max(0, (int) round((strtotime(date('Y-m-01')) - strtotime($month . '-01')) / (30 * 86400))) : 0;
            $part = 1 - 0.12 * $back;

            return ['month' => $month, 'minutes' => (int) round(2490 * $part), 'hours' => round(41.5 * $part, 1),
                'counts' => ['autopilot_reply' => (int) round(96 * $part), 'autopilot_draft' => (int) round(58 * $part), 'check_run' => (int) round(143 * $part), 'fix_applied' => (int) round(17 * $part)]];
        }
    }
    class TopProblems
    {
        public static function week()
        {
            return ['tickets' => 64, 'from' => date('Y-m-d', strtotime('-7 days')), 'to' => date('Y-m-d', strtotime('-1 day')), 'problems' => [
                ['topic' => 'Email not sending', 'count' => 14, 'last_week' => 6, 'examples' => [1, 2, 3], 'suggestion' => 'incident'],
                ['topic' => 'How to point a domain', 'count' => 9, 'last_week' => 8, 'examples' => [4, 5], 'suggestion' => 'kb'],
                ['topic' => 'Site slow after a plugin update', 'count' => 7, 'last_week' => 3, 'examples' => [6], 'suggestion' => 'kb'],
            ]];
        }
    }
    class MetricsIntelligenceService
    {
        public static function getActiveAnomalies() { return [(object) ['severity' => 'warning', 'title' => 'Card payments failing more often', 'description' => 'Failures doubled against last week on examplepay.']]; }
        public static function getGatewayHealthMetrics()
        {
            return ['gateways' => ['examplepay' => ['total' => 212, 'failures' => 9, 'success_rate' => 95.8], 'banktransfer' => ['total' => 38, 'failures' => 0, 'success_rate' => 100.0]]];
        }
    }
}

namespace SahdevCloud\Lib\Cloud {
    class BridgePage
    {
        public static function cloudUrl($path) { return 'https://sahdev.app' . $path; }
    }
    class CloudClient
    {
        public static function systemUrl() { return 'https://whmcs.example.test'; }
    }
}

namespace {
    use SahdevCloud\Lib\Bi;
    use SahdevCloud\Lib\BiPage;
    use SahdevCloud\Lib\BiSnapshot;
    use WHMCS\Database\Capsule;

    $root = dirname(__DIR__);
    $path = (string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
    // Fonts and other files of the module, at the address the theme's CSS asks for.
    if (strpos($path, '/modules/addons/sahdevcloud/ui/') === 0 && strpos($path, '..') === false && is_file($root . substr($path, 27))) {
        $types = ['woff2' => 'font/woff2', 'css' => 'text/css', 'js' => 'text/javascript', 'svg' => 'image/svg+xml'];
        header('Content-Type: ' . ($types[pathinfo($path, PATHINFO_EXTENSION)] ?? 'application/octet-stream'));
        readfile($root . substr($path, 27));

        return;
    }

    define('WHMCS', true);
    $vendor = getenv('SAHDEV_VENDOR') ?: dirname(__DIR__, 2) . '/sahdev-cloud/vendor/autoload.php';
    if (!is_file($vendor) || !extension_loaded('pdo_sqlite')) {
        http_response_code(500);
        echo "The preview needs illuminate/database (set SAHDEV_VENDOR to a vendor/autoload.php) and pdo_sqlite.";

        return;
    }
    require $vendor;
    $file = sys_get_temp_dir() . '/sahdev-bi-preview.sqlite';
    if (isset($_GET['reseed']) && is_file($file)) {
        unlink($file);
    }
    $seeded = is_file($file);
    if (!$seeded) {
        touch($file);
    }
    $capsule = new Illuminate\Database\Capsule\Manager();
    $capsule->addConnection(['driver' => 'sqlite', 'database' => $file]);
    $capsule->setAsGlobal();
    class_alias(Illuminate\Database\Capsule\Manager::class, 'WHMCS\Database\Capsule');
    foreach (['DiagnosticLock', 'Bi', 'BiSnapshot', 'BiReports', 'BiRevenue', 'BiFindings', 'BiChecks', 'BiClients', 'BiClientReports', 'BiAi', 'BiBrief', 'BiProfit', 'BiPricing', 'BiIncome', 'BiAsk', 'BiSupport', 'BiGoals', 'BiPage'] as $class) {
        require_once $root . '/lib/' . $class . '.php';
    }
    // 6.10.30: a stand-in for Sahdev Cloud's AI, so Ask and "Sahdev's value" can be looked at. Its answers are sample
    // text built from what it was sent; SAHDEV_BI_PREVIEW_NO_AI=1 shows the pages as they are with no AI.
    if (!getenv('SAHDEV_BI_PREVIEW_NO_AI')) {
        require_once $root . '/lib/Cloud/CloudProvider.php';
        SahdevCloud\Lib\Cloud\CloudProvider::$testCurrent = function () {
            return new class extends SahdevCloud\Lib\Cloud\CloudProvider {
                public function __construct() {}
                public function business(string $kind, array $body, int $timeout = 40): array
                {
                    $facts = array_values((array) ($body['facts'] ?? []));
                    if ($kind === 'pick') {
                        $q = strtolower((string) ($body['question'] ?? ''));
                        $report = strpos($q, 'ticket') !== false || strpos($q, 'support') !== false ? ['report' => 'team', 'params' => ['show' => 'quality']]
                            : (strpos($q, 'leav') !== false || strpos($q, 'cancel') !== false ? ['report' => 'leaving', 'params' => []]
                            : (strpos($q, 'overdue') !== false || strpos($q, 'unpaid') !== false ? ['report' => 'unpaid', 'params' => []]
                            : ['report' => 'profit', 'params' => ['show' => 'clients', 'sort' => 'low']]));

                        return ['status' => 'success', 'model' => 'Sample model (preview)'] + $report;
                    }
                    if ($kind === 'answer' || $kind === 'brief') {
                        return ['status' => 'success', 'model' => 'Sample model (preview)', 'lines' => array_slice($facts, 0, 3)];
                    }
                    if ($kind === 'reasons') { return ['status' => 'success', 'model' => 'Sample model (preview)', 'items' => []]; }

                    return ['status' => 'success', 'model' => 'Sample model (preview)', 'subject' => 'A sample subject', 'body' => "Hello,\n\nThis is sample text from the preview.\n\nExample Host"];
                }
                public function businessUsage(): array
                {
                    $months = [];
                    for ($i = 5; $i >= 0; $i--) {
                        $months[] = ['month' => date('Y-m', strtotime(date('Y-m-01') . ' -' . $i . ' months')), 'charged' => round(7.4 - $i * 0.9, 2), 'calls' => 2600 - $i * 310];
                    }

                    return ['status' => 'success', 'currency' => 'USD', 'months' => $months];
                }
            };
        };
    }
    if (!$seeded) {
        set_time_limit(300);
        require __DIR__ . '/bi_fixture.php';
        bi_schema();
        Bi::ensureSchema();
        bi_preview_seed();
    }

    if (substr($path, -11) === 'console.php') {
        // What the Sahdev Cloud portal asks, through the real ConsoleGateway but without the signature check: a local
        // Cloud copy whose install points at this preview shows these numbers (SAHDEV_BI_PREVIEW_DOWN=1 answers like an older connector).
        require_once $root . '/lib/Cloud/ConsoleGateway.php';
        $in = json_decode((string) file_get_contents('php://input'), true) ?: [];
        $answer = [400, ['status' => 'error', 'code' => 'bad_action', 'message' => 'Unknown console action.']];
        if (in_array($in['action'] ?? '', ['bi_read', 'bi_write'], true) && !getenv('SAHDEV_BI_PREVIEW_DOWN')) {
            $dispatch = new ReflectionMethod(SahdevCloud\Lib\Cloud\ConsoleGateway::class, 'dispatch');
            $dispatch->setAccessible(true);
            $answer = $dispatch->invoke(null, (string) $in['action'], $in, 1, 'Preview');
        }
        http_response_code($answer[0]);
        header('Content-Type: application/json');
        echo json_encode($answer[1]);

        return;
    }

    if (substr($path, -8) === 'ajax.php') {
        header('Content-Type: application/json');
        // WHMCS hands the module HTML-escaped input: the preview does the same, so the page's decoding is exercised.
        $in = array_map(function ($v) { return is_string($v) ? htmlspecialchars($v, ENT_QUOTES, 'UTF-8') : $v; }, $_POST);
        echo json_encode(BiPage::ajax($in, 1));

        return;
    }

    if (isset($_GET['addon'])) {
        Capsule::table('tblsahdevcli_settings')->update(['business_reports' => (int) $_GET['addon'] === 1 ? 1 : 0]);
    }
    if (isset($_GET['fresh'])) {
        foreach ([Bi::FX, Bi::ITEMS, Bi::MOVES, Bi::DAILY, Bi::FINDINGS, Bi::KV] as $table) {
            Capsule::table($table)->delete();
        }
    }
    $theme = in_array($_GET['theme'] ?? '', ['white', 'dark', 'black'], true) ? $_GET['theme'] : 'dark';
    $host = ['white' => '#f4f1ea', 'dark' => '#1b1a18', 'black' => '#0c0c0b'][$theme];
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Business (preview, invented data)</title>'
        . '<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/5.15.4/css/all.min.css">'
        . '<style>body{margin:0;background:' . $host . ';font-family:Arial,sans-serif}'
        // What a WHMCS admin theme does to our markup: its own heading, link, button and table colours.
        . '#contentarea h2,#contentarea h3{color:#c00;font-family:Georgia,serif}#contentarea a{color:#06c}#contentarea button{color:#333;background:#eee}#contentarea table td{color:#333;background:#fff}</style>'
        . '<style>' . file_get_contents($root . '/ui/admin-theme.css') . '</style></head><body><div id="contentarea">'
        . '<div class="sahdev-ui sdv-workspace" data-sahdev-theme="' . $theme . '"><div class="sdv-workspace-content">'
        . BiPage::render(1) . '</div></div></div></body></html>';

    /** An invented shop: about 60 clients in three currencies, 90 days of changes, a year of payments, and one planted case per check. */
    function bi_preview_seed(): void
    {
        mt_srand(11);
        $day = function (int $offset): string { return date('Y-m-d', strtotime(($offset >= 0 ? '+' : '') . $offset . ' days')); };
        $pick = function (array $list) { return $list[mt_rand(0, count($list) - 1)]; };

        Capsule::table('tblcurrencies')->insert([
            ['id' => 1, 'code' => 'USD', 'prefix' => '$', 'suffix' => ' USD', 'format' => 2, 'rate' => 1, 'default' => 1],
            ['id' => 2, 'code' => 'INR', 'prefix' => "\u{20B9}", 'suffix' => ' INR', 'format' => 2, 'rate' => 85, 'default' => 0],
            ['id' => 3, 'code' => 'EUR', 'prefix' => "\u{20AC}", 'suffix' => ' EUR', 'format' => 2, 'rate' => 0.92, 'default' => 0],
        ]);
        Capsule::table('tblclientgroups')->insert([['id' => 1, 'groupname' => 'Staff', 'discountpercent' => 0], ['id' => 2, 'groupname' => 'Partners', 'discountpercent' => 20]]);
        Capsule::table('tbladmins')->insert(['id' => 1, 'username' => 'demo', 'firstname' => 'Demo', 'lastname' => 'Admin']);
        Capsule::table('tblproducts')->insert([
            ['id' => 1, 'name' => 'Starter', 'type' => 'hostingaccount', 'servertype' => 'cpanel', 'configoption1' => 'starter'],
            ['id' => 2, 'name' => 'Business', 'type' => 'hostingaccount', 'servertype' => 'cpanel', 'configoption1' => 'business'],
            ['id' => 3, 'name' => 'Reseller', 'type' => 'reselleraccount', 'servertype' => 'cpanel', 'configoption1' => 'reseller'],
            ['id' => 4, 'name' => 'Cloud VPS', 'type' => 'server', 'servertype' => 'virtualizor', 'configoption1' => ''],
        ]);
        Capsule::table('tbladdons')->insert([['id' => 1, 'name' => 'Daily backups'], ['id' => 2, 'name' => 'Priority support']]);
        // 6.10.29: what the profit and pricing reports read.
        Capsule::table('tblservers')->insert([['id' => 1, 'name' => 'web1.example.net', 'monthlycost' => 120], ['id' => 2, 'name' => 'web2.example.net', 'monthlycost' => 95], ['id' => 3, 'name' => 'cloud1.example.net', 'monthlycost' => 0]]);
        Capsule::table('tblproductgroups')->insert([['id' => 1, 'name' => 'Shared hosting'], ['id' => 2, 'name' => 'Reseller hosting'], ['id' => 3, 'name' => 'Cloud servers']]);
        Capsule::table('tblproducts')->whereIn('id', [1, 2])->update(['gid' => 1]);
        Capsule::table('tblproducts')->where('id', 3)->update(['gid' => 2]);
        Capsule::table('tblproducts')->where('id', 4)->update(['gid' => 3]);
        Capsule::table('tblpromotions')->insert(['id' => 1, 'code' => 'WELCOME20', 'type' => 'Percentage', 'value' => 20, 'recurring' => 0]);
        Capsule::table('tblpaymentgateways')->insert(['gateway' => 'examplepay', 'setting' => 'name', 'value' => 'Example Pay']);
        // Monthly price per product in USD, INR, EUR; a year costs ten months.
        $price = [1 => [1 => 6, 2 => 499, 3 => 5.5], 2 => [1 => 15, 2 => 1299, 3 => 14], 3 => [1 => 30, 2 => 2499, 3 => 28], 4 => [1 => 25, 2 => 2199, 3 => 23]];
        foreach ($price as $product => $byCurrency) {
            foreach ($byCurrency as $currency => $monthly) {
                Capsule::table('tblpricing')->insert(['type' => 'product', 'currency' => $currency, 'relid' => $product, 'monthly' => $monthly, 'annually' => $monthly * 10]);
            }
        }
        $addonPrice = [1 => 2, 2 => 149, 3 => 1.8];
        $domainPrice = [1 => 14, 2 => 1099, 3 => 13];

        $first = ['Asha', 'Bilal', 'Chen', 'Divya', 'Emeka', 'Farah', 'Goran', 'Hana', 'Ivan', 'Jaya', 'Kofi', 'Lena', 'Mateo', 'Nadia', 'Omar', 'Priya', 'Quinn', 'Rosa', 'Sven', 'Tara'];
        $last = ['Sample', 'Example', 'Demo', 'Placeholder'];
        $clients = 0;
        $services = 0;
        $accounts = [1 => [], 2 => []];
        $live = [];
        $addClient = function (int $currency, int $group = 0) use (&$clients, $first, $last, $pick): int {
            $clients++;
            $company = mt_rand(0, 3) === 0 ? 'Example Studio ' . $clients : '';
            Capsule::table('tblclients')->insert(['id' => $clients, 'firstname' => $pick($first), 'lastname' => $pick($last), 'companyname' => $company, 'currency' => $currency, 'groupid' => $group, 'country' => [1 => 'US', 2 => 'IN', 3 => 'DE'][$currency] ?? '']);

            return $clients;
        };
        $plans = [1 => 'starter', 2 => 'business', 3 => 'reseller'];
        $addService = function (int $client, int $currency, int $product, array $more = []) use (&$services, &$accounts, &$live, $price, $plans, $day): int {
            $services++;
            $yearly = mt_rand(0, 9) < 3;
            $monthly = $price[$product][$currency];
            $server = $product === 4 ? 3 : ($services % 3 === 0 ? 2 : 1);
            $row = $more + ['id' => $services, 'userid' => $client, 'packageid' => $product, 'server' => $server, 'regdate' => $day(-mt_rand(100, 900)),
                'domain' => "site{$services}.example.com", 'domainstatus' => 'Active', 'amount' => $yearly ? $monthly * 10 : $monthly,
                'billingcycle' => $yearly ? 'Annually' : 'Monthly', 'nextduedate' => $day(mt_rand(3, 28)), 'username' => $product === 4 ? '' : 'u' . $services, 'promoid' => mt_rand(0, 6) === 0 ? 1 : 0, 'diskusage' => 0];
            Capsule::table('tblhosting')->insert($row);
            if ($product !== 4 && isset($accounts[$row['server']])) {
                $accounts[$row['server']][$row['username']] = ['user' => $row['username'], 'domain' => $row['domain'], 'disk_used' => mt_rand(80, 4000) . ' MB', 'plan' => $plans[$product],
                    'suspended' => false, 'owner' => $product === 3 ? $row['username'] : 'root', 'start' => strtotime($row['regdate']), 'suspended_at' => 0];
            }
            if ($row['domainstatus'] === 'Active') {
                $live[$services] = ['client' => $client, 'currency' => $currency, 'product' => $product];
            }

            return $services;
        };

        // The shop on day one.
        for ($i = 0; $i < 46; $i++) {
            $roll = mt_rand(1, 100);
            $currency = $roll <= 55 ? 2 : ($roll <= 90 ? 1 : 3);
            $client = $addClient($currency);
            $product = $pick([1, 1, 1, 2, 2, 3, 4]);
            $service = $addService($client, $currency, $product);
            if (mt_rand(0, 9) < 3) {
                Capsule::table('tblhostingaddons')->insert(['hostingid' => $service, 'userid' => $client, 'addonid' => mt_rand(1, 2), 'name' => '', 'status' => 'Active',
                    'recurring' => $addonPrice[$currency], 'billingcycle' => 'Monthly', 'nextduedate' => $day(mt_rand(3, 28))]);
            }
            if (mt_rand(0, 9) < 5) {
                Capsule::table('tbldomains')->insert(['userid' => $client, 'domain' => "site{$service}.example.com", 'status' => 'Active', 'recurringamount' => $domainPrice[$currency],
                    'registrationperiod' => 1, 'nextduedate' => $day(mt_rand(20, 330)), 'donotrenew' => 0]);
            }
            if (mt_rand(0, 9) < 2) {
                $addService($client, $currency, 1);
            }
        }
        // Clients still on a price from before a rise (the "old price" check).
        foreach ([[2, 1, 399], [2, 1, 399], [2, 1, 399], [1, 1, 4.5], [1, 2, 11], [2, 2, 999]] as $old) {
            $client = $addClient($old[0]);
            $addService($client, $old[0], $old[1], ['amount' => $old[2], 'billingcycle' => 'Monthly', 'regdate' => $day(-1100)]);
        }
        $staff = $addClient(1, 1);
        $addService($staff, 1, 2, ['amount' => 0, 'billingcycle' => 'Free Account']);

        // 90 days, three at a time: the first run is the starting point, then clients join, leave and change plan while INR slides to 95.
        BiSnapshot::tick(120, false);
        for ($step = 1; $step <= 30; $step++) {
            foreach ([Bi::FX, Bi::DAILY, Bi::MOVES] as $table) {
                // In two statements: moving the days one row at a time would run into the day another row still has.
                Capsule::statement("UPDATE {$table} SET day = 'x' || date(day, '-3 days')");
                Capsule::statement("UPDATE {$table} SET day = substr(day, 2)");
            }
            $run = Bi::get('run');
            $run['finished'] -= 3 * 86400;
            Bi::set('run', $run);
            Bi::set('baseline_day', date('Y-m-d', strtotime((string) Bi::get('baseline_day') . ' -3 days')));
            Capsule::statement('UPDATE ' . Bi::ITEMS . " SET created_at = datetime(created_at, '-3 days')");
            Bi::reset();

            Capsule::table('tblcurrencies')->where('id', 2)->update(['rate' => round(85 + $step / 3, 2)]);
            Capsule::table('tblcurrencies')->where('id', 3)->update(['rate' => round(0.92 - $step * 0.0007, 4)]);
            for ($n = mt_rand(0, 2); $n > 0; $n--) {
                $roll = mt_rand(1, 100);
                $currency = $roll <= 55 ? 2 : ($roll <= 90 ? 1 : 3);
                $addService($addClient($currency), $currency, $pick([1, 1, 2, 2, 3, 4]), ['regdate' => $day(-1)]);
            }
            if ($live && mt_rand(0, 9) < 4) {
                $id = array_rand($live);
                Capsule::table('tblhosting')->where('id', $id)->update(['domainstatus' => 'Cancelled']);
                $server = (int) Capsule::table('tblhosting')->where('id', $id)->value('server');
                unset($accounts[$server]['u' . $id], $live[$id]);
            }
            if ($live && mt_rand(0, 9) < 3) {
                $id = array_rand($live);
                if ($live[$id]['product'] === 1) {
                    $cycle = (string) Capsule::table('tblhosting')->where('id', $id)->value('billingcycle');
                    $monthly = $price[2][$live[$id]['currency']];
                    Capsule::table('tblhosting')->where('id', $id)->update(['packageid' => 2, 'amount' => $cycle === 'Annually' ? $monthly * 10 : $monthly]);
                    $server = (int) Capsule::table('tblhosting')->where('id', $id)->value('server');
                    if (isset($accounts[$server]['u' . $id])) {
                        $accounts[$server]['u' . $id]['plan'] = 'business';
                    }
                    $live[$id]['product'] = 2;
                }
            }
            BiSnapshot::tick(120, false);
        }

        // A year of money in, each payment at the rate of its day.
        $transaction = 9000;
        $pay = function (int $client, int $currency, float $amount, string $date, array $more = []) use (&$transaction): int {
            $rate = [1 => 1, 2 => 95, 3 => 0.9][$currency];
            if ($currency === 2) {
                $age = max(0, (int) ((time() - strtotime($date)) / 86400));
                $rate = $age >= 90 ? round(82 + (365 - min(365, $age)) * 3 / 275, 2) : round(95 - $age / 9, 2);
            }
            $invoice = (int) Capsule::table('tblinvoices')->insertGetId(['userid' => $client, 'date' => $date, 'duedate' => $date, 'datepaid' => $date . ' 10:00:00', 'total' => $amount, 'credit' => 0, 'status' => 'Paid']);
            Capsule::table('tblaccounts')->insert($more + ['userid' => $client, 'date' => $date . ' 10:00:00', 'gateway' => mt_rand(0, 5) === 0 ? 'banktransfer' : 'examplepay',
                'description' => 'Invoice Payment', 'amountin' => $amount, 'amountout' => 0, 'fees' => round($amount * 0.02, 2), 'rate' => $rate, 'transid' => 'EX-' . (++$transaction), 'invoiceid' => $invoice]);

            return $invoice;
        };
        foreach (Capsule::table('tblhosting')->join('tblclients', 'tblclients.id', '=', 'tblhosting.userid')->where('tblhosting.amount', '>', 0)
            ->get(['tblhosting.id', 'tblhosting.userid', 'tblhosting.amount', 'tblhosting.billingcycle', 'tblhosting.regdate', 'tblhosting.domainstatus', 'tblclients.currency']) as $s) {
            $age = (int) ((time() - strtotime((string) $s->regdate)) / 86400);
            if ($s->billingcycle === 'Annually') {
                $pay((int) $s->userid, (int) $s->currency, (float) $s->amount, $day(-min(360, max(1, $age % 365))));
                continue;
            }
            for ($month = 0; $month < 12; $month++) {
                $offset = $month * 30 + ((int) $s->id % 27);
                if ($offset > $age || ($s->domainstatus !== 'Active' && $offset < 45)) {
                    continue;
                }
                $pay((int) $s->userid, (int) $s->currency, (float) $s->amount, $day(-$offset));
            }
        }

        // Unpaid invoices of different ages, and tickets with their first replies.
        $late = Capsule::table('tblclients')->where('groupid', 0)->orderBy('id')->limit(9)->get(['id', 'currency']);
        foreach ([4, 9, 16, 24, 38, 52, 75, 110, 150] as $i => $age) {
            $c = $late[$i];
            Capsule::table('tblinvoices')->insert(['userid' => $c->id, 'date' => $day(-$age - 10), 'duedate' => $day(-$age), 'total' => $price[($i % 3) + 1][(int) $c->currency] * ($i % 2 ? 10 : 1), 'credit' => 0, 'status' => 'Unpaid',
                'last_capture_attempt' => $day(-$age + 1) . ' 03:00:00']);
        }
        // 6.10.30: two departments, tickets of this period and the one before, some closed in one reply, some
        // rated, a few never answered: what "Support quality" reads.
        Capsule::table('tblticketdepartments')->insert([['id' => 1, 'name' => 'Technical support'], ['id' => 2, 'name' => 'Billing']]);
        for ($t = 1; $t <= 150; $t++) {
            $opened = time() - mt_rand(3600, ($t <= 90 ? 29 : 59) * 86400);
            $closed = $t % 4 !== 0 && time() - $opened > 2 * 86400;
            $answered = $closed || $t % 9 !== 0;
            $id = (int) Capsule::table('tbltickets')->insertGetId(['userid' => mt_rand(1, 40), 'date' => date('Y-m-d H:i:s', $opened), 'admin' => '', 'did' => $t % 5 === 0 ? 2 : 1,
                'status' => $closed ? 'Closed' : ($answered ? 'Answered' : 'Open'), 'lastreply' => date('Y-m-d H:i:s', $opened + 7200)]);
            if (!$answered) { continue; }
            $first = $opened + mt_rand(600, ($t % 7 === 0 ? 26 : 5) * 3600);
            Capsule::table('tblticketreplies')->insert(['tid' => $id, 'date' => date('Y-m-d H:i:s', $first), 'admin' => 'Demo Admin', 'rating' => $t % 6 === 0 ? mt_rand(3, 5) : ($t % 31 === 0 ? 1 : 0)]);
            if ($t % 3 === 0) {
                Capsule::table('tblticketreplies')->insert(['tid' => $id, 'date' => date('Y-m-d H:i:s', $first + 5400), 'admin' => 'Demo Admin']);
                Capsule::table('tbltickets')->where('id', $id)->update(['lastreply' => date('Y-m-d H:i:s', $first + 5400)]);
            } else {
                Capsule::table('tbltickets')->where('id', $id)->update(['lastreply' => date('Y-m-d H:i:s', $first)]);
            }
        }

        // One planted case per check, as a host would find them.
        $some = array_keys($live);
        $a = $live[$some[0]]; $b = $live[$some[1]]; $c = $live[$some[2]];
        $accounts[1]['ghost1'] = ['user' => 'ghost1', 'domain' => 'forgotten.example.com', 'disk_used' => '2300 MB', 'plan' => 'business', 'suspended' => false, 'owner' => 'root', 'start' => strtotime('-400 days'), 'suspended_at' => 0];
        $gone = $addService($a['client'], $a['currency'], 2, ['domainstatus' => 'Cancelled', 'server' => 1]);
        $accounts[1]['u' . $gone] = ['user' => 'u' . $gone, 'domain' => "site{$gone}.example.com", 'disk_used' => '900 MB', 'plan' => 'business', 'suspended' => false, 'owner' => 'root', 'start' => strtotime('-300 days'), 'suspended_at' => 0];
        $big = $addService($b['client'], $b['currency'], 1, ['server' => 1, 'billingcycle' => 'Monthly', 'amount' => $price[1][$b['currency']]]);
        $accounts[1]['u' . $big]['plan'] = 'business';
        $missing = $addService($c['client'], $c['currency'], 1, ['server' => 2, 'billingcycle' => 'Monthly', 'amount' => $price[1][$c['currency']]]);
        unset($accounts[2]['u' . $missing]);
        $asleep = $addService($a['client'], $a['currency'], 1, ['domainstatus' => 'Suspended', 'server' => 1, 'nextduedate' => $day(-95)]);
        $accounts[1]['u' . $asleep]['suspended'] = true;
        $accounts[1]['u' . $asleep]['suspended_at'] = strtotime('-88 days');
        Capsule::table('tblinvoices')->insert(['userid' => $a['client'], 'date' => $day(-105), 'duedate' => $day(-95), 'total' => $price[1][$a['currency']], 'credit' => 0, 'status' => 'Unpaid']);
        $unbilled = $addService($b['client'], $b['currency'], 2, ['billingcycle' => 'Monthly', 'amount' => $price[2][$b['currency']], 'nextduedate' => $day(-12)]);
        $addService($c['client'], $c['currency'], 2, ['amount' => 0, 'billingcycle' => 'Free Account']);
        $polled = date('Y-m-d H:i:s', time() - 1800);
        Capsule::table('tblsahdevcli_server_telemetry')->insert([
            ['server_id' => 1, 'server_name' => 'web1.example.com', 'accounts_data_json' => json_encode($accounts[1]), 'last_polled_at' => $polled],
            ['server_id' => 2, 'server_name' => 'web2.example.com', 'accounts_data_json' => json_encode($accounts[2]), 'last_polled_at' => $polled],
        ]);
        // Billing: marked Paid with money missing; one gateway payment recorded twice; the same period invoiced twice;
        // paid in full but still Unpaid; a payment on no invoice; the same credit note amount applied twice.
        $short = $pay($a['client'], $a['currency'], $price[2][$a['currency']] * 10, $day(-18));
        Capsule::table('tblaccounts')->where('invoiceid', $short)->update(['amountin' => $price[2][$a['currency']] * 4]);
        $one = $pay($b['client'], $b['currency'], $price[1][$b['currency']], $day(-9), ['transid' => 'EX-TWICE-1']);
        $two = $pay($b['client'], $b['currency'], $price[1][$b['currency']], $day(-9), ['transid' => 'EX-TWICE-1']);
        foreach ([$one, $two] as $invoice) {
            Capsule::table('tblinvoiceitems')->insert(['invoiceid' => $invoice, 'userid' => $b['client'], 'type' => 'Hosting', 'relid' => $big, 'amount' => $price[1][$b['currency']], 'duedate' => $day(-9)]);
        }
        $covered = (int) Capsule::table('tblinvoices')->insertGetId(['userid' => $c['client'], 'date' => $day(-40), 'duedate' => $day(-30), 'total' => $price[3][$c['currency']], 'credit' => 0, 'status' => 'Unpaid']);
        Capsule::table('tblaccounts')->insert(['userid' => $c['client'], 'date' => $day(-29) . ' 12:00:00', 'gateway' => 'banktransfer', 'description' => 'Invoice Payment', 'amountin' => $price[3][$c['currency']],
            'rate' => [1 => 1, 2 => 92, 3 => 0.91][$c['currency']], 'transid' => 'EX-BANK-77', 'invoiceid' => $covered]);
        Capsule::table('tblaccounts')->insert(['userid' => $a['client'], 'date' => $day(-6) . ' 15:00:00', 'gateway' => 'banktransfer', 'description' => 'Bank transfer', 'amountin' => $price[2][$a['currency']] * 3,
            'rate' => [1 => 1, 2 => 94, 3 => 0.9][$a['currency']], 'transid' => 'EX-BANK-91', 'invoiceid' => 0]);
        $inr = (int) Capsule::table('tblclients')->where('currency', 2)->where('groupid', 0)->orderBy('id', 'desc')->value('id');
        $noted = (int) Capsule::table('tblinvoices')->insertGetId(['userid' => $inr, 'date' => $day(-14), 'duedate' => $day(-14), 'total' => 0, 'credit' => 0, 'status' => 'Paid']);
        foreach (['CN-31', 'CN-32'] as $note) {
            Capsule::table('tblaccounts')->insert(['userid' => $inr, 'date' => $day(-14) . ' 11:00:00', 'gateway' => '', 'description' => "Applied Credit Note {$note} to Invoice #{$noted}", 'amountin' => 2499, 'rate' => 94, 'transid' => '', 'invoiceid' => $noted]);
        }

        Capsule::table('tblsahdevcli_settings')->update(['business_reports' => 1]);
        Bi::reset();
        Bi::saveSettings(['staff_hour_cost' => 9]);
        \SahdevCloud\Lib\BiProfit::saveCosts([
            ['scope' => 'server', 'ref' => '3', 'amount' => '240', 'currency' => 1, 'months' => 1], ['scope' => 'server_acct', 'ref' => '1', 'amount' => '0.35', 'currency' => 1],
            ['scope' => 'product', 'ref' => '4', 'amount' => '11', 'currency' => 1, 'months' => 1], ['scope' => 'tld', 'ref' => '.com', 'amount' => '10.5', 'currency' => 1],
        ], 1);
        BiSnapshot::tick(300, true);
        // 6.10.30: sample goals, two notes and one incident, so the Overview shows its goals and chart marks.
        $mrr = 0;
        foreach (BiPage::op('report', ['key' => 'overview'], 1)['report']['tiles'] as $tile) {
            if ($tile['key'] === 'mrr') { $mrr = (float) $tile['value']['v']; }
        }
        \SahdevCloud\Lib\BiGoals::save([
            'goals' => [['metric' => 'mrr', 'target' => round($mrr * 1.2, -1), 'by' => date('Y-m-d', strtotime('+5 months'))], ['metric' => 'cash', 'target' => round($mrr * 1.5, -1), 'by' => ''],
                ['metric' => 'clients', 'target' => 30, 'by' => date('Y-m-d', strtotime('+2 months'))]],
            'notes' => [['day' => date('Y-m-d', strtotime('-9 days')), 'text' => 'Price change on shared hosting'], ['day' => date('Y-m-d', strtotime('-70 days')), 'text' => 'New data centre']],
        ], 1);
        if (!Capsule::schema()->hasTable('tblsahdevcli_incidents')) {
            Capsule::schema()->create('tblsahdevcli_incidents', function ($t) { $t->increments('id'); $t->string('title'); $t->string('status')->default('Active'); $t->dateTime('detected_at'); });
        }
        Capsule::table('tblsahdevcli_incidents')->insert(['title' => 'Mail queue stuck on one server', 'status' => 'Resolved', 'detected_at' => date('Y-m-d H:i:s', strtotime('-21 days'))]);
    }
}
