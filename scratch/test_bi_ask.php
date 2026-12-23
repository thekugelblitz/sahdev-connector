<?php
/**
 * Offline regression: Business reports, release 4 (BiAsk, BiSupport, BiGoals, the staff app's actions and the
 * brief notification; 6.10.30).
 *
 * A small shop with tickets whose waiting times can be checked by hand. Ask is run against a stub of Sahdev
 * Cloud's AI that remembers what it was sent, so the test can see that names leave as tokens, that a sentence
 * with an invented figure is dropped and that the AI can only choose from what it was offered.
 * Real SQL on in-memory SQLite (or MySQL / MariaDB with SAHDEV_BI_MYSQL_DB).
 *
 *   php scratch/test_bi_ask.php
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
        /** admin 1 may do everything, admin 2 may only view, admin 3 may do nothing */
        public static function hasPermission($adminId, $permission)
        {
            return (int) $adminId === 1 || ((int) $adminId === 2 && $permission === self::PERM_METRICS_VIEW);
        }
    }
    /** Time saved: 4 hours this month, nothing before. */
    class StaffStats
    {
        const SAVED_MINUTES = ['autopilot_reply' => 6, 'autopilot_draft' => 4, 'fix_applied' => 10, 'check_run' => 3];
        public static function timeSaved(?string $month = null): array
        {
            $now = ($month ?: date('Y-m')) === date('Y-m');
            $counts = ['autopilot_reply' => $now ? 10 : 0, 'autopilot_draft' => $now ? 15 : 0, 'fix_applied' => $now ? 6 : 0, 'check_run' => $now ? 20 : 0];

            return ['month' => $month, 'minutes' => $now ? 240 : 0, 'hours' => $now ? 4.0 : 0.0, 'counts' => $counts];
        }
    }
}

namespace SahdevCloud\Lib\Cloud {
    class ConsoleGateway
    {
        public static function adminUrl(): string { return 'https://whmcs.example.com/admin/'; }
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
    foreach (['DiagnosticLock', 'Bi', 'BiSnapshot', 'BiReports', 'BiRevenue', 'BiFindings', 'BiChecks', 'BiClients', 'BiClientReports', 'BiAi', 'BiBrief', 'BiProfit', 'BiPricing', 'BiIncome',
        'BiAsk', 'BiSupport', 'BiGoals', 'BiPage', 'Cloud/CloudProvider'] as $class) {
        require $root . '/lib/' . $class . '.php';
    }
    require __DIR__ . '/bi_fixture.php';

    use SahdevCloud\Lib\Bi;
    use SahdevCloud\Lib\BiAsk;
    use SahdevCloud\Lib\BiBrief;
    use SahdevCloud\Lib\BiChecks;
    use SahdevCloud\Lib\BiClientReports;
    use SahdevCloud\Lib\BiClients;
    use SahdevCloud\Lib\BiFindings;
    use SahdevCloud\Lib\BiGoals;
    use SahdevCloud\Lib\BiPage;
    use SahdevCloud\Lib\BiSnapshot;
    use SahdevCloud\Lib\BiSupport;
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
    function row(array $section, string $column, string $text): array
    {
        foreach ($section['rows'] ?? [] as $r) {
            $cell = $r[$column];
            if ((is_array($cell) ? $cell['d'] : (string) $cell) === $text) { return $r; }
        }
        return [];
    }
    function notice(array $report): string
    {
        return implode(' | ', array_map(function ($n) { return $n['text']; }, $report['notices'] ?? []));
    }

    /** Sahdev Cloud: remembers what it was sent and answers what the test tells it to. */
    $ai = new class extends CloudProvider {
        public $calls = [];
        public $pick = ['report' => 'profit', 'params' => ['show' => 'clients', 'sort' => 'low']];
        public $lines = [];
        public $fail = [];
        public $usage = null;
        public $usageCalls = 0;
        public function __construct() {}
        public function business(string $kind, array $body, int $timeout = 40): array
        {
            $this->calls[] = ['kind' => $kind, 'timeout' => $timeout] + $body;
            if (in_array($kind, $this->fail, true)) { throw new \Exception('The AI did not answer.', 502); }
            if ($kind === 'pick') { return ['status' => 'success', 'model' => 'Test model'] + $this->pick; }
            if ($kind === 'answer') { return ['status' => 'success', 'model' => 'Test model', 'lines' => $this->lines]; }
            if ($kind === 'brief') { return ['status' => 'success', 'model' => 'Test model', 'lines' => [$body['facts'][0]]]; }

            return ['status' => 'success', 'model' => 'Test model', 'items' => []];
        }
        public function businessUsage(): array
        {
            $this->usageCalls++;
            if ($this->usage === null) { throw new \Exception('Sahdev Cloud did not answer.', 502); }

            return ['status' => 'success', 'currency' => 'USD', 'months' => $this->usage];
        }
        public function kinds(): array { return array_column($this->calls, 'kind'); }
    };
    CloudProvider::$testCurrent = function () use ($ai) { return $ai; };

    bi_schema();
    Bi::ensureSchema();

    // ── The shop ──────────────────────────────────────────────────────────────────────────────────────
    Capsule::table('tblcurrencies')->insert([
        ['id' => 1, 'code' => 'USD', 'prefix' => '$', 'suffix' => ' USD', 'format' => 1, 'rate' => 1, 'default' => 1],
        ['id' => 2, 'code' => 'INR', 'prefix' => 'Rs.', 'suffix' => ' INR', 'format' => 2, 'rate' => 90, 'default' => 0],
    ]);
    Capsule::table('tblconfiguration')->insert(['setting' => 'CompanyName', 'value' => 'Example Host']);
    Capsule::table('tblservers')->insert(['id' => 1, 'name' => 'alpha', 'monthlycost' => 30]);
    Capsule::table('tblproductgroups')->insert(['id' => 1, 'name' => 'Shared hosting']);
    Capsule::table('tblproducts')->insert([['id' => 1, 'name' => 'Starter', 'gid' => 1], ['id' => 2, 'name' => 'Business', 'gid' => 1]]);
    Capsule::table('tblpricing')->insert(['type' => 'product', 'currency' => 1, 'relid' => 1, 'monthly' => 10]);
    Capsule::table('tblclients')->insert([
        ['id' => 1, 'firstname' => 'Ada', 'lastname' => 'Example', 'companyname' => 'Example One Ltd', 'currency' => 1, 'country' => 'US'],
        ['id' => 2, 'firstname' => 'Ravi', 'lastname' => 'Sample', 'companyname' => '', 'currency' => 2, 'country' => 'IN'],
    ]);
    $service = function (array $row) {
        Capsule::table('tblhosting')->insert($row + ['regdate' => day(-400), 'domain' => 'site' . $row['id'] . '.example.com', 'server' => 1, 'billingcycle' => 'Monthly', 'nextduedate' => day(10)]);
    };
    $service(['id' => 1, 'userid' => 1, 'packageid' => 1, 'amount' => 10]);
    $service(['id' => 2, 'userid' => 1, 'packageid' => 2, 'amount' => 40]);
    $service(['id' => 3, 'userid' => 2, 'packageid' => 1, 'amount' => 900]);
    Capsule::table('tblaccounts')->insert(['userid' => 1, 'gateway' => 'paypal', 'date' => date('Y-m-d') . ' 00:00:01', 'amountin' => 50, 'fees' => 1, 'rate' => 1, 'invoiceid' => 0]);

    // Tickets. Waiting times for a first staff reply in the last 30 days: 1, 2, 3 and 10 hours; one ticket has none.
    Capsule::table('tblticketdepartments')->insert([['id' => 1, 'name' => 'Support'], ['id' => 2, 'name' => 'Billing']]);
    $ticket = function (int $id, int $days, array $more = []) {
        Capsule::table('tbltickets')->insert($more + ['id' => $id, 'userid' => 1, 'date' => day($days) . ' 09:00:00', 'did' => 1, 'status' => 'Open']);
    };
    $reply = function (int $ticket, int $days, string $time, int $rating = 0, string $admin = 'Staff Example') {
        Capsule::table('tblticketreplies')->insert(['tid' => $ticket, 'date' => day($days) . ' ' . $time, 'admin' => $admin, 'rating' => $rating]);
    };
    $ticket(1, -3, ['status' => 'Closed', 'lastreply' => day(-3) . ' 10:00:00']);
    $reply(1, -3, '10:00:00', 5);
    $ticket(2, -4, ['status' => 'Closed', 'lastreply' => day(-4) . ' 11:00:00']);
    $reply(2, -4, '11:00:00', 4);
    $ticket(3, -5, ['status' => 'Closed', 'lastreply' => day(-5) . ' 15:00:00']);
    $reply(3, -5, '10:30:00', 0, '');           // the client's own reply is not a staff reply
    $reply(3, -5, '12:00:00', 1);
    $reply(3, -5, '15:00:00');
    $ticket(4, -6, ['did' => 2]);
    $reply(4, -6, '19:00:00');
    $ticket(5, -1);                             // nobody answered yet
    $ticket(6, -2, ['admin' => 'Staff Example']);   // opened by staff for a client: not counted
    $ticket(7, -2, ['merged_ticket_id' => 1]);      // merged into another ticket: not counted
    $ticket(8, -40, ['status' => 'Closed', 'lastreply' => day(-40) . ' 13:00:00']);
    $reply(8, -40, '13:00:00');
    $ticket(9, -41, ['status' => 'Closed', 'lastreply' => day(-41) . ' 13:00:00']);
    $reply(9, -41, '13:00:00');

    // ── Without the add-on ─────────────────────────────────────────────────────────────────────────────
    echo "Locked\n";
    $locked = BiPage::op('report', ['key' => 'ask', 'params' => ['q' => 'How much is overdue?']], 1);
    check(($locked['locked']['title'] ?? '') === 'Ask your business' && !isset($locked['report']) && $ai->calls === [], 'the Ask tab says what it holds and asks the AI nothing');
    $tabs = BiPage::op('catalog', [], 1)['tabs'];
    check(array_column($tabs, 'key')[2] === 'ask' && $tabs[2]['locked'] === true, 'Ask is the third tab and shows as locked');
    $free = BiPage::op('report', ['key' => 'team', 'params' => ['show' => 'quality']], 1)['report'];
    check(!isset($free['controls']) && !tile($free, 'first_reply_slow'), 'without the add-on "Support and Sahdev" is what it was, with no views to choose');
    check(isset(BiPage::ajax(['op' => 'goals'], 1)['locked']), 'the Goals screen is locked too');
    check(BiAsk::forCopilot(['report' => 'profit'])['success'] === false && strpos(BiAsk::forCopilot(['report' => 'profit'])['message'], 'add-on') !== false, 'Copilot is told that a paid report needs the add-on');

    Capsule::table('tblsahdevcli_settings')->update(['business_reports' => 1]);
    Bi::saveSettings(['staff_hour_cost' => 9, 'ai' => 0]);
    runAll();
    Bi::saveSettings(['ai' => 1]);

    // ── Ask ─────────────────────────────────────────────────────────────────────────────────────────
    echo "Ask\n";
    $ai->calls = [];
    $start = report('ask');
    $q = $start['controls'][0];
    check($q['type'] === 'text' && $q['key'] === 'q' && $q['value'] === '' && $q['max'] === 200 && $q['button'] === 'Ask' && $q['placeholder'] !== '', 'the page starts with one text field and its Ask button');
    check($ai->calls === [] && section($start, 'examples') && !section($start, 'asked'), 'with no question it lists what to ask and calls no AI');

    $ai->lines = ['Example One Ltd is not named here, but Client 1 leaves the least.', 'An invented figure of 987,654 does not belong here.', '  '];
    $asked = report('ask', ['q' => '  Which clients   cost me more than they pay?  ']);
    $pick = $ai->calls[0];
    $answer = $ai->calls[1];
    check($ai->kinds() === ['pick', 'answer'], 'a question is two AI calls: which report, then the sentences');
    check($pick['question'] === 'Which clients cost me more than they pay?' && $asked['controls'][0]['value'] === $pick['question'], 'the question is trimmed and its spaces tidied');
    check(count($pick['reports']) === count(BiAsk::CATALOG) && $pick['timeout'] === BiAsk::TIMEOUT && $answer['timeout'] === BiAsk::TIMEOUT, 'the AI is offered every report, and each call has a short time limit');
    $offered = array_column($pick['reports'], null, 'key');
    check($offered['profit']['params'] === ['show' => ['clients', 'products', 'servers', 'support'], 'sort' => ['low', 'high']] && !isset($offered['overview']['params']), 'each report says which values it offers');
    check(strpos(json_encode($pick), 'Example One') === false && strpos(json_encode($pick), '$') === false, 'the first call carries no client name and no figure');
    $facts = implode("\n", $answer['facts']);
    check(count($answer['facts']) >= 3 && count($answer['facts']) <= 60 && strpos($facts, 'Example One') === false && strpos($facts, 'Client 1') !== false, 'the facts leave with client names as tokens');
    check(strpos($facts, '$50.00') !== false, 'the facts are the report\'s own figures (income of the first client: $50.00)');
    $said = section($asked, 'answer');
    check($said['lines'] === ['Example One Ltd is not named here, but Example One Ltd leaves the least.'], 'the name is put back, and the sentence with an invented figure is left out');
    check(strpos($said['by'], 'Test model') !== false && $said['title'] === 'Which clients cost me more than they pay?', 'the answer says who wrote it and repeats the question');
    check($said['lead'] === true && $asked['sections'][0]['key'] === 'answer' && !isset(section($asked, 'clients')['lead']), 'the answer is marked to be read before the numbers; the report\'s own sections are not');
    check(strpos(notice($asked), 'Taken from "Profit"') !== false && tile($asked, 'profit') === tile(report('profit', ['show' => 'clients', 'sort' => 'low']), 'profit') && section($asked, 'clients'),
        'under the answer is the report it came from, with the same figures');
    check(!isset(section($asked, 'clients')['page']), 'a paged table shows its first page only');

    $ai->calls = [];
    $again = report('ask', ['q' => 'which clients cost me more than they pay?']);
    check($ai->calls === [] && section($again, 'answer')['lines'] === $said['lines'], 'the same question within half an hour asks the AI nothing again');
    check(section(report('ask'), 'asked')['lines'] === ['Which clients cost me more than they pay?'], 'the start page remembers what was asked');
    check(count($ai->calls) === 0 && Bi::get('ask_day')['n'] === 1, 'one question was counted for today');
    report('ask', ['q' => 'Which clients cost me more than they pay?'], ['period' => 90]);
    check($ai->kinds() === ['pick', 'answer'], 'the same question for another period is a new question');

    // What the AI chooses is checked against what it was offered.
    $ai->calls = [];
    $ai->pick = ['report' => 'profit', 'params' => ['show' => 'servers; DROP', 'sort' => 'high', 'page' => 9]];
    $ai->lines = ['Server alpha is the only one.'];
    $odd = report('ask', ['q' => 'Which server earns the least?']);
    check(section($odd, 'clients') && !section($odd, 'servers'), 'a value that was not offered is dropped: the report keeps its own default');
    $ai->pick = ['report' => 'settings', 'params' => []];
    $none = report('ask', ['q' => 'What is the admin password?']);
    check(strpos(notice($none), 'No report answers this question') !== false && !section($none, 'answer') && count($ai->calls) === 3, 'a report that was not offered is no report: one call, no answer');
    $ai->pick = ['report' => 'list_money', 'params' => []];
    $ai->lines = [];
    $list = report('ask', ['q' => 'What money am I losing?']);
    check(section($list, 'list')['kind'] === 'table' && tile($list, 'open') && strpos(notice($list), 'Money to act on') !== false, '"Money to act on" can answer too, as its biggest open items');
    check(section($list, 'answer')['lines'] === ['The AI wrote no usable sentence for this, so here is the report that answers it.'], 'with no usable sentence the report alone is the answer');

    $ai->calls = [];
    $ai->fail = ['answer'];
    $ai->pick = ['report' => 'overview', 'params' => []];
    $half = report('ask', ['q' => 'How is my recurring revenue?']);
    check(tile($half, 'mrr') && count(section($half, 'answer')['lines']) === 1, 'when only the wording fails, the report is still shown');
    $ai->fail = ['pick'];
    $kept = count(Bi::get('ask_kept'));
    $down = report('ask', ['q' => 'Is the AI there?']);
    check(strpos(notice($down), 'did not answer') !== false && count(Bi::get('ask_kept')) === $kept, 'when the AI is down the page says so and keeps nothing');
    $ai->fail = [];

    $used = Bi::get('ask_day')['n'];
    Bi::saveSettings(['ask_per_day' => $used]);
    $ai->calls = [];
    $over = report('ask', ['q' => 'One question too many?']);
    check($ai->calls === [] && strpos(notice($over), 'used up') !== false, 'past the daily limit no AI call is made');
    check(section(report('ask', ['q' => 'How is my recurring revenue?']), 'answer') !== [], 'an answer that is kept still shows past the limit');
    Bi::saveSettings(['ask_per_day' => 9999, 'ai' => 0]);
    check(Bi::settings()['ask_per_day'] === 500, 'the limit is at most 500 a day');
    check($ai->calls === [] && strpos(notice(report('ask', ['q' => 'Anyone?'])), 'switched off') !== false, 'with AI off in Settings, Ask asks nothing');
    Bi::saveSettings(['ai' => 1, 'ask_per_day' => 40]);
    check(count(Bi::get('ask_kept')) <= BiAsk::KEPT, 'only the last few answers are kept');

    // ── Copilot ───────────────────────────────────────────────────────────────────────────────────────
    echo "Copilot\n";
    $ai->calls = [];
    $facts = BiAsk::forCopilot(['report' => 'profit', 'show' => 'servers', 'sort' => 'sideways', 'days' => 90]);
    check($facts['success'] && $facts['data']['report'] === 'profit' && $facts['data']['currency'] === 'USD' && $facts['data']['days'] === 90 && $ai->calls === [], 'Copilot gets a report as facts, with no AI call here');
    check(strpos(implode("\n", $facts['data']['facts']), 'alpha') !== false, 'the view it asked for is the one it gets (the server "alpha")');
    check(BiAsk::forCopilot(['report' => 'costs'])['success'] === false, 'a report that is not on the list is refused');

    // ── Support quality ───────────────────────────────────────────────────────────────────────────────
    echo "Support quality\n";
    check(BiSupport::percentile([10, 1, 3, 2], 50) === 2.0 && BiSupport::percentile([10, 1, 3, 2], 90) === 10.0 && BiSupport::percentile([], 50) === 0.0 && BiSupport::percentile([7], 90) === 7.0, 'percentiles by nearest rank');
    $team = report('team');
    check(array_column($team['controls'][0]['options'], 'value') === ['week', 'quality', 'value'] && $team['controls'][0]['value'] === 'week', 'with the add-on the tab offers three views and opens on the old one');
    $quality = report('team', ['show' => 'quality']);
    check(tile($quality, 'new')['value']['v'] === 5 && tile($quality, 'new')['delta']['d'] === '+150.0%' && tile($quality, 'new')['delta']['tone'] === 'neutral', 'new tickets: 5 against 2 before, and more is not called good');
    check(tile($quality, 'first_reply')['value']['d'] === '2.0 h' && tile($quality, 'first_reply')['delta']['d'] === '-50.0%' && tile($quality, 'first_reply')['delta']['tone'] === 'good', 'first reply: half within 2 hours, down from 4, and faster is good');
    check(tile($quality, 'first_reply_slow')['value']['d'] === '10.0 h' && !isset(tile($quality, 'first_reply_slow')['value']['tone']), 'the slowest tenth waits 10 hours');
    check(tile($quality, 'unanswered')['value']['v'] === 1 && tile($quality, 'unanswered')['value']['tone'] === 'warn', 'one ticket has no staff reply yet');
    check(near(tile($quality, 'one_reply')['value']['v'], 66.67) && strpos(tile($quality, 'one_reply')['sub'], '2 of 3') !== false, 'two of three closed tickets needed one reply');
    check(tile($quality, 'to_close')['value']['d'] === '2.0 h', 'open to last reply: half within 2 hours');
    check(tile($quality, 'rating')['value']['d'] === '3.3 of 5' && strpos(tile($quality, 'rating')['sub'], '3 rated replies, 1 with 1 or 2 stars') !== false, 'ratings: 5, 4 and 1 star');
    $depts = section($quality, 'departments');
    check(row($depts, 'dept', 'Support')['new'] === 4 && row($depts, 'dept', 'Support')['median']['d'] === '2.0 h' && row($depts, 'dept', 'Support')['unanswered']['v'] === 1
        && row($depts, 'dept', 'Billing')['new'] === 1 && row($depts, 'dept', 'Billing')['slow']['d'] === '10.0 h', 'the same per department');
    check(section($quality, 'by_hour')['chart']['series'][0]['values'][9] === 5 && array_sum(section($quality, 'by_hour')['chart']['series'][0]['values']) === 5, 'all five arrived in the 09:00 hour');
    check(section($quality, 'open_age')['chart']['series'][0]['values'] === [0, 2, 1, 0], 'open tickets by age: two of 1 to 3 days, one of 3 to 7 days');
    check(strpos(json_encode($quality), 'Staff Example') === false, 'no staff member is named anywhere on the page');
    check(strpos(notice(report('team', ['show' => 'quality'], ['period' => 365])), '90 days') !== false, 'a year\'s view says that wait times cover 90 days');

    // ── Sahdev's value ────────────────────────────────────────────────────────────────────────────────
    echo "Sahdev's value\n";
    $months = [];
    for ($i = 5; $i >= 0; $i--) {
        $months[] = ['month' => date('Y-m', strtotime(date('Y-m-01') . ' -' . $i . ' months')), 'charged' => $i === 0 ? 3.0 : 0.5, 'calls' => $i === 0 ? 120 : 10];
    }
    $down = report('team', ['show' => 'value']);
    check(!tile($down, 'ai_charged') && tile($down, 'time_saved')['value']['v'] === 4.0 && strpos(json_encode(section($down, 'how')), 'could not be read') !== false, 'when Cloud does not answer, the page still shows the time saved and says so');
    check($ai->usageCalls === 1 && report('team', ['show' => 'value']) && $ai->usageCalls === 1, 'a failed read is not tried again with every view');
    Bi::set('ai_usage', null);
    $ai->usage = $months;
    $value = report('team', ['show' => 'value']);
    check(tile($value, 'time_worth')['value']['d'] === '$36.00 USD' && tile($value, 'time_worth')['value']['tone'] === 'good', '4 hours at $9 an hour are worth $36');
    check(tile($value, 'ai_charged')['value']['d'] === '$3.00 USD' && strpos(tile($value, 'ai_charged')['sub'], '120 AI calls') !== false, 'the AI was charged $3.00 this month');
    check(tile($value, 'ratio')['value']['d'] === '$12.00', '$12 of staff time for each $1 of AI');
    check(count(section($value, 'months')['rows']) === 6 && section($value, 'months')['rows'][0]['month'] === date('Y-m') && section($value, 'months')['rows'][0]['calls'] === 120, 'month by month, newest first');
    check($ai->usageCalls === 2 && report('team', ['show' => 'value']) && $ai->usageCalls === 2, 'the answer is kept for hours');
    Bi::saveSettings(['staff_hour_cost' => 0]);
    $plain = report('team', ['show' => 'value']);
    check(tile($plain, 'time_worth')['value']['d'] === '—' && !tile($plain, 'ratio'), 'with no hourly cost the time is not turned into money');
    Bi::saveSettings(['staff_hour_cost' => 9]);

    // ── Goals and notes ───────────────────────────────────────────────────────────────────────────────
    echo "Goals and notes\n";
    $before = report('overview');
    check(!section($before, 'goals') && !isset(section($before, 'cash_months')['chart']['marks']), 'with no goal and no note the Overview is unchanged');
    check((BiPage::ajax(['op' => 'goals'], 2)['code'] ?? '') === 'forbidden' && (BiPage::ajax(['op' => 'goals_save', 'values' => '{}'], 2)['code'] ?? '') === 'forbidden', 'an admin who may only view cannot open or save goals');
    $mrr = tile($before, 'mrr')['value']['v'];
    $clients = tile($before, 'clients')['value']['v'];
    $screen = BiPage::ajax(['op' => 'goals_save', 'values' => htmlspecialchars(json_encode([
        'goals' => [['metric' => 'mrr', 'target' => $mrr * 2, 'by' => day(61)], ['metric' => 'cash', 'target' => 1000, 'by' => day(5)], ['metric' => 'clients', 'target' => $clients, 'by' => 'soon'],
            ['metric' => 'profit', 'target' => 5], ['metric' => 'mrr2', 'target' => -1]],
        'notes' => [['day' => date('Y-m-d'), 'text' => '<b>Price change</b>'], ['day' => 'yesterday', 'text' => 'no day'], ['day' => day(-1), 'text' => str_repeat('long ', 40)], ['day' => day(-2), 'text' => '   ']],
    ]), ENT_QUOTES)], 1);
    $saved = array_column($screen['goals'], null, 'metric');
    check(near($saved['mrr']['target'], $mrr * 2) && $saved['mrr']['by'] === day(61) && $saved['clients']['by'] === '' && count($screen['goals']) === 3, 'three goals are saved; a day that is no day is left empty, an unknown goal is left out');
    check(array_column($screen['notes'], 'text')[0] === 'Price change' && count($screen['notes']) === 2 && mb_strlen($screen['notes'][1]['text']) <= 80, 'notes: tags removed, cut to 80 characters, bad days and empty notes left out');
    $over = report('overview');
    $goals = $over['sections'][0];
    check($goals['key'] === 'goals' && count($goals['rows']) === 3, 'the Overview opens with the goals');
    $g = row($goals, 'goal', 'Recurring revenue a month');
    check(near($g['reached']['v'], 50, 0.1) && $g['by'] === day(61) && $g['needs']['d'] === Bi::money($mrr / 3, 1) . ' more each month for 3 months', 'half way to twice the recurring revenue: a third of the rest each month for 3 months');
    check(row($goals, 'goal', 'Paying clients')['needs'] === ['d' => 'Reached', 'tone' => 'good'] && row($goals, 'goal', 'Paying clients')['reached']['tone'] === 'good', 'a goal that is met says so');
    check(row($goals, 'goal', 'Money in, in one calendar month')['needs']['d'] === '$950.00 USD more this month' && row($goals, 'goal', 'Money in, in one calendar month')['by']['d'] === 'every month', 'money in: $50 of $1,000 so far this month');
    Capsule::schema()->create('tblsahdevcli_incidents', function ($t) { $t->increments('id'); $t->string('title'); $t->string('status')->default('Active'); $t->dateTime('detected_at'); });
    Capsule::table('tblsahdevcli_incidents')->insert([['title' => 'Server alpha down', 'status' => 'Resolved', 'detected_at' => date('Y-m-d') . ' 03:00:00'], ['title' => 'Maybe nothing', 'status' => 'Possible', 'detected_at' => date('Y-m-d') . ' 04:00:00']]);
    $marks = section(report('overview'), 'cash_months')['chart']['marks'];
    $now = array_column($marks, 'label', 'x')[date('Y-m')] ?? '';
    check(strpos($now, date('j M') . ': Price change') !== false && strpos($now, 'Incident: Server alpha down') !== false && strpos($now, 'Maybe nothing') === false, 'the month\'s bar carries the note and the incident, each with its day; a possible incident is not marked');
    $inr = report('overview', [], ['view' => 'fixed', 'currency' => 2]);
    check(near(row($inr['sections'][0], 'goal', 'Recurring revenue a month')['target']['v'], $mrr * 2 * 90, 0.5), 'a money target is shown in the page\'s currency at today\'s rate');
    $native = report('overview', [], ['view' => 'native', 'currency' => 2]);
    check(count($native['sections'][0]['rows']) === 1 && $native['sections'][0]['rows'][0]['goal'] === 'Paying clients', 'in one currency alone only the goal that is not money is shown');
    BiPage::ajax(['op' => 'goals_save', 'values' => '{&quot;goals&quot;:[],&quot;notes&quot;:[]}'], 1);
    check(!section(report('overview'), 'goals'), 'saving empty goals removes them');

    // ── The staff app ─────────────────────────────────────────────────────────────────────────────────
    echo "Staff app\n";
    $catalog = BiPage::mobile('mobile_bi', 2, []);
    check($catalog['status'] === 'success' && $catalog['admin_url'] === 'https://whmcs.example.com/admin/' && in_array('ask', array_column($catalog['tabs'], 'key'), true), 'the app gets the tabs and where WHMCS links start');
    $mobile = BiPage::mobile('mobile_bi', 2, ['op' => 'report', 'key' => 'team', 'params' => ['show' => 'quality'], 'period' => 30]);
    check(tile($mobile['report'], 'first_reply')['value']['d'] === '2.0 h', 'a report with its values is the same answer as on the page');
    check(BiPage::mobile('mobile_bi', 2, ['op' => 'report', 'key' => 'team', 'params' => '{"show":"value"}'])['report']['controls'][0]['value'] === 'value', 'values sent as JSON text work too');
    // The app posts a form field, which WHMCS escapes before the module sees it.
    $escaped = htmlspecialchars(json_encode(['q' => 'How is my "recurring" revenue & more?']), ENT_QUOTES, 'UTF-8');
    $ai->calls = [];
    $ai->pick = ['report' => 'overview', 'params' => []];
    $ai->lines = ['Recurring revenue is as the report shows.'];
    $fromApp = BiPage::mobile('mobile_bi', 2, ['op' => 'report', 'key' => 'ask', 'params' => $escaped]);
    check(($ai->calls[0]['question'] ?? '') === 'How is my "recurring" revenue & more?' && $fromApp['report']['controls'][0]['value'] === 'How is my "recurring" revenue & more?'
        && $fromApp['report']['sections'][0]['lead'] === true, 'a question from the app arrives with its quotes and ampersand, and gets its answer');
    check((BiPage::mobile('mobile_bi', 2, ['op' => 'findings', 'scope' => 'clients'])['scope'] ?? '') === 'clients', 'the lists are read the same way');
    foreach (['finding_set', 'draft', 'refresh', 'costs', 'goals_save', 'settings_save'] as $op) {
        $refused[] = BiPage::mobile('mobile_bi', 1, ['op' => $op])['error_code'] ?? '';
    }
    check($refused === array_fill(0, 6, 'bad_request'), 'the reading action changes nothing: no write runs through it');
    foreach (['catalog', 'refresh', 'costs_save', 'goals_save', 'settings_save', ''] as $op) {
        $denied[] = BiPage::mobile('mobile_bi_write', 1, ['op' => $op])['error_code'] ?? '';
    }
    check($denied === array_fill(0, 6, 'bad_request'), 'the writing action offers only "done / not a problem" and a draft');
    $gone = BiPage::mobile('mobile_bi_write', 1, ['op' => 'finding_set', 'id' => 999999, 'state' => 'done']);
    check($gone['error_code'] === 'bad_request' && $gone['message'] === 'This finding no longer exists.'
        && (BiPage::mobile('mobile_bi', 1, ['op' => 'report', 'key' => 'nope'])['error_code'] ?? '') === 'bad_request', 'a refusal carries an error code and a sentence the app can show');

    // ── The brief on the phone ────────────────────────────────────────────────────────────────────────
    echo "Brief notification\n";
    Capsule::table('tblsahdevcli_mobile_fcm_tokens')->insert([['admin_id' => 1, 'is_active' => 1], ['admin_id' => 1, 'is_active' => 1], ['admin_id' => 2, 'is_active' => 0], ['admin_id' => 3, 'is_active' => 1]]);
    $pushed = [];
    BiBrief::$pusher = function (int $adminId, string $title, string $body, array $data) use (&$pushed) { $pushed[] = [$adminId, $title, $body, $data]; return 1; };
    BiBrief::build();
    check($pushed === [] && Bi::settings()['brief_push'] === 0, 'the notification is off until Settings ask for it');
    Bi::saveSettings(['brief_push' => 1]);
    $brief = BiBrief::build();
    check(count($pushed) === 1 && $pushed[0][0] === 1, 'one notification per admin who may see Business and has the app: not the one without the right, not the one with no active phone');
    check($pushed[0][3] === ['event_type' => 'business_brief', 'day' => date('Y-m-d'), 'link' => 'addonmodules.php?module=sahdevcloud&action=business']
        && strpos($pushed[0][1], 'Morning brief') === 0 && $pushed[0][2] === ($brief['lines'][0] ?? $brief['facts'][0]) && mb_strlen($pushed[0][2]) <= 180, 'it carries the day, the link and the brief\'s first sentence');
    BiBrief::build();
    check(count($pushed) === 1, 'a second run on the same day sends nothing again');

    $problems = array_values(array_filter(SahdevCloud\Lib\ModuleLogger::$lines, function ($line) { return strpos($line, 'The AI did not answer') === false && strpos($line, 'Sahdev Cloud did not answer') === false; }));
    check($problems === [], 'nothing unexpected was logged: ' . implode(' | ', array_slice($problems, 0, 3)));

    echo "\n" . ($failures === 0 ? "PASS: all {$passes} checks" : "FAIL: {$failures} of " . ($passes + $failures)) . "\n";
    exit($failures === 0 ? 0 : 1);
}
