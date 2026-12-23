<?php
/**
 * Offline regression: Business reports, who may ask what (BiPage, ConsoleGateway bi_read / bi_write; 6.10.24).
 *
 * The page's operations and the portal's console actions answer the same "report v1" JSON. Checked here: reading
 * and writing are separate console actions, an unknown operation is refused, the portal gets the WHMCS admin
 * address for its links, settings need the Manage Settings permission, posted text arrives un-escaped, and the
 * older recurring revenue function (Copilot's figures) now reads the saved numbers. Real SQL on in-memory SQLite.
 *
 *   php scratch/test_bi_page.php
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
        /** admin 1 may do everything, admin 2 may only view, admin 3 nothing */
        public static function hasPermission($adminId, $permission)
        {
            return (int) $adminId === 1 || ((int) $adminId === 2 && $permission === self::PERM_METRICS_VIEW);
        }
    }
}

namespace SahdevCloud\Lib\Cloud {
    class CloudClient
    {
        public static function systemUrl() { return 'https://whmcs.example.test/'; }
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
    foreach (['DiagnosticLock', 'Bi', 'BiSnapshot', 'BiReports', 'BiRevenue', 'BiFindings', 'BiChecks', 'BiClients', 'BiClientReports', 'BiAi', 'BiBrief', 'BiProfit', 'BiPricing', 'BiIncome', 'BiAsk', 'BiSupport', 'BiGoals', 'BiPage', 'Cloud/ConsoleGateway'] as $class) {
        require $root . '/lib/' . $class . '.php';
    }
    require __DIR__ . '/bi_fixture.php';

    use SahdevCloud\Lib\Bi;
    use SahdevCloud\Lib\BiPage;
    use SahdevCloud\Lib\BiRevenue;
    use SahdevCloud\Lib\BiSnapshot;
    use SahdevCloud\Lib\Cloud\ConsoleGateway;
    use WHMCS\Database\Capsule;

    $failures = 0;
    $passes = 0;
    function check($cond, string $label): void
    {
        global $failures, $passes;
        if ($cond) { $passes++; echo "  [PASS] {$label}\n"; } else { $failures++; echo "  [FAIL] {$label}\n"; }
    }
    $dispatch = new ReflectionMethod(ConsoleGateway::class, 'dispatch');
    $dispatch->setAccessible(true);
    $console = function (string $action, array $in) use ($dispatch): array { return $dispatch->invoke(null, $action, $in, 1, 'Sample Owner'); };

    bi_schema();
    Bi::ensureSchema();
    Capsule::table('tblcurrencies')->insert([
        ['id' => 1, 'code' => 'USD', 'prefix' => '$', 'suffix' => ' USD', 'format' => 1, 'rate' => 1, 'default' => 1],
        ['id' => 2, 'code' => 'INR', 'prefix' => 'Rs.', 'suffix' => ' INR', 'format' => 2, 'rate' => 100, 'default' => 0],
    ]);
    Capsule::table('tblclients')->insert([['id' => 1, 'firstname' => 'Alpha', 'lastname' => 'Example', 'currency' => 1], ['id' => 2, 'firstname' => 'Beta', 'lastname' => 'Example', 'currency' => 2]]);
    Capsule::table('tblclientgroups')->insert(['id' => 1, 'groupname' => 'Staff']);
    Capsule::table('tbladmins')->insert(['id' => 1, 'username' => 'demo', 'firstname' => 'Demo', 'lastname' => 'Admin']);
    Capsule::table('tblproducts')->insert(['id' => 1, 'name' => 'Starter']);
    $service = ['packageid' => 1, 'server' => 0, 'regdate' => '2025-01-01', 'nextduedate' => date('Y-m-d', strtotime('+200 days')), 'username' => '', 'billingcycle' => 'Monthly', 'domainstatus' => 'Active'];
    Capsule::table('tblhosting')->insert([['id' => 1, 'userid' => 1, 'domain' => 'alpha.example.com', 'amount' => 10] + $service, ['id' => 2, 'userid' => 2, 'domain' => 'beta.example.com', 'amount' => 900] + $service]);
    // One mistake for the inbox: an invoice marked Paid with money missing.
    Capsule::table('tblinvoices')->insert(['id' => 11, 'userid' => 1, 'date' => date('Y-m-d', strtotime('-30 days')), 'duedate' => date('Y-m-d', strtotime('-20 days')), 'datepaid' => date('Y-m-d H:i:s', strtotime('-20 days')), 'total' => 80, 'status' => 'Paid']);
    Capsule::table('tblaccounts')->insert(['userid' => 1, 'date' => date('Y-m-d H:i:s', strtotime('-20 days')), 'gateway' => 'examplepay', 'description' => 'Invoice Payment', 'amountin' => 30, 'rate' => 1, 'transid' => 'EX-1', 'invoiceid' => 11]);

    echo "Before the first run, and the old recurring revenue function\n";
    require $root . '/lib/MetricsIntelligenceService.php';
    check(BiRevenue::mrrNow() === null, 'no saved numbers yet');
    check(abs(SahdevCloud\Lib\MetricsIntelligenceService::calculateMRR() - 910.0) < 0.01, 'without saved numbers the older sum still answers (and still adds two currencies as one: the bug the page fixes)');
    $first = BiPage::ajax(['op' => 'catalog'], 2);
    check($first['status'] === 'success' && $first['ready'] === false && $first['can_manage'] === false, 'the catalogue says nothing is ready, and that this admin cannot change settings');
    $step = BiPage::ajax(['op' => 'refresh', 'start' => '1'], 2);
    check($step['status'] === 'success' && $step['v'] === 1 && $step['done'] === true, 'Refresh runs the first reading');
    check(abs(BiRevenue::mrrNow() - 19.0) < 0.01 && abs(BiRevenue::mrrNow(2) - 900.0) < 0.01, 'saved recurring revenue: 10 USD + 900 INR at 100 = 19.00 USD; INR alone 900');
    check(abs(SahdevCloud\Lib\MetricsIntelligenceService::calculateMRR() - 19.0) < 0.01 && abs(SahdevCloud\Lib\MetricsIntelligenceService::calculateMRR(2) - 900.0) < 0.01,
        'the older function (Copilot\'s financial figures) now gives the same numbers');

    echo "The page (ajax.php action \"business\")\n";
    $report = BiPage::ajax(['op' => 'report', 'key' => 'overview', 'view' => 'actual', 'period' => '30'], 2);
    check($report['status'] === 'success' && $report['v'] === 1 && $report['report']['key'] === 'overview' && count($report['report']['tiles']) >= 4, 'a report answers in the report v1 shape');
    check(BiPage::ajax(['op' => 'report', 'key' => 'nope'], 2)['code'] === 'bad_request' && BiPage::ajax(['op' => 'explode'], 2)['code'] === 'bad_request', 'an unknown report or operation is refused');
    check(isset(BiPage::ajax(['op' => 'findings'], 2)['locked']['points']), 'without the add-on Money to act on answers "locked" with what it holds');
    check(isset(BiPage::ajax(['op' => 'finding_set', 'id' => 1, 'state' => 'done'], 2)['locked']), 'and nothing can be marked');
    check(BiPage::ajax(['op' => 'settings'], 2)['code'] === 'forbidden' && BiPage::ajax(['op' => 'settings_save', 'values' => '{"min_amount":50}'], 2)['code'] === 'forbidden'
        && Bi::settings()['min_amount'] === 1, 'settings need the Manage Settings permission; a refused save changes nothing');
    $settings = BiPage::ajax(['op' => 'settings'], 1);
    check($settings['settings']['suspended_days'] === 60 && $settings['client_groups'] === [['id' => 1, 'name' => 'Staff']], 'an admin who may manage settings gets them, with the client groups to choose from');
    // WHMCS hands the module HTML-escaped input.
    $saved = BiPage::ajax(['op' => 'settings_save', 'values' => htmlspecialchars('{"suspended_days":45,"skip_client_groups":[1],"min_amount":0,"lookback_days":99999}', ENT_QUOTES)], 1);
    check($saved['settings']['suspended_days'] === 45 && $saved['settings']['skip_client_groups'] === [1] && $saved['settings']['lookback_days'] <= 1095, 'saved values are read from escaped JSON and kept inside their limits');

    Capsule::table('tblsahdevcli_settings')->update(['business_reports' => 1]);
    Bi::reset();
    BiPage::ajax(['op' => 'refresh', 'start' => '1'], 1);
    $list = BiPage::ajax(['op' => 'findings', 'state' => 'open'], 2);
    check($list['status'] === 'success' && count($list['items']) === 1 && $list['items'][0]['kind'] === 'bill_paid_missing', 'with the add-on a forced Refresh runs the checks and the inbox lists the planted mistake');
    $id = (int) $list['items'][0]['id'];
    $set = BiPage::ajax(['op' => 'finding_set', 'id' => $id, 'state' => 'done', 'note' => htmlspecialchars('Called "Alpha" & they pay <Friday>', ENT_QUOTES)], 2);
    $done = BiPage::ajax(['op' => 'findings', 'state' => 'done'], 2);
    check($set['status'] === 'success' && $done['items'][0]['note'] === 'Called "Alpha" & they pay <Friday>', 'a note is stored as typed, not as HTML entities');
    check(BiPage::ajax(['op' => 'catalog'], 1)['can_manage'] === true && BiPage::ajax(['op' => 'catalog'], 1)['tabs'][3]['count'] === 0, 'the tab counts open findings only');

    echo "The portal (console actions bi_read and bi_write)\n";
    check(in_array('bi_read', ConsoleGateway::ACTIONS, true) && in_array('bi_write', ConsoleGateway::ACTIONS, true)
        && !in_array('bi_read', ConsoleGateway::SESSION_ACTIONS, true) && !in_array('bi_write', ConsoleGateway::SESSION_ACTIONS, true), 'both are console actions that need no chat session');
    list($code, $catalog) = $console('bi_read', ['op' => 'catalog']);
    check($code === 200 && $catalog['ok'] === true && $catalog['v'] === 1 && $catalog['admin_url'] === 'https://whmcs.example.test/admin/', 'the catalogue carries the WHMCS admin address for the portal\'s links');
    check(!isset($catalog['can_manage']), 'and nothing about WHMCS permissions: the portal has its own roles');
    list($code, $portal) = $console('bi_read', ['op' => 'report', 'key' => 'overview', 'view' => 'native', 'currency' => 2, 'period' => 90, 'params' => new stdClass()]);
    check($code === 200 && $portal['report']['view'] === ['mode' => 'native', 'currency' => ['id' => 2, 'code' => 'INR'], 'period' => 90], 'a report is read in the view the portal asked for');
    list($code, $refused) = $console('bi_read', ['op' => 'finding_set', 'id' => $id, 'state' => 'open']);
    check($code === 400 && $refused['code'] === 'bad_request' && BiPage::ajax(['op' => 'findings', 'state' => 'open'], 2)['total'] === 0, 'bi_read cannot write');
    list($code, $refused) = $console('bi_write', ['op' => 'report', 'key' => 'overview']);
    check($code === 400, 'bi_write answers only its own operations');
    list($code, $refused) = $console('bi_write', ['op' => 'settings_save', 'values' => '{"min_amount":50}']);
    check($code === 400 && Bi::settings()['min_amount'] === 0, 'the portal cannot change the settings of the checks');
    list($code, $reopened) = $console('bi_write', ['op' => 'finding_set', 'id' => $id, 'state' => 'open']);
    check($code === 200 && $reopened['ok'] === true && BiPage::ajax(['op' => 'findings', 'state' => 'open'], 2)['total'] === 1, 'bi_write marks a finding');
    // 6.10.26: the second list and the message draft go the same way.
    list($code, $people) = $console('bi_read', ['op' => 'findings', 'scope' => 'clients']);
    check($code === 200 && $people['scope'] === 'clients' && $people['total'] === 0 && array_column($people['groups'], 'key') === ['risk', 'renewal', 'winback', 'upgrade'],
        'bi_read lists the findings about clients by scope');
    list($code, $refused) = $console('bi_read', ['op' => 'draft', 'id' => $id]);
    list($code2, $draft) = $console('bi_write', ['op' => 'draft', 'id' => $id]);
    check($code === 400 && $code2 === 200 && $draft['ok'] === false && $draft['code'] === 'bad_request', 'a draft is a bi_write operation, and a money finding gets none');
    list($code, $again) = $console('bi_write', ['op' => 'refresh']);
    check($code === 200 && $again['done'] === true && $again['percent'] === 100, 'a second Refresh within a minute starts no new run');
    check(json_encode([$catalog, $portal, $list]) !== false, 'every answer is plain JSON');
    check(SahdevCloud\Lib\ModuleLogger::$lines === [], 'nothing failed quietly: ' . implode(' / ', SahdevCloud\Lib\ModuleLogger::$lines));

    echo $failures === 0 ? "\nPASS: all {$passes} checks\n" : "\nFAIL: {$failures} of " . ($passes + $failures) . " checks\n";
    exit($failures === 0 ? 0 : 1);
}
