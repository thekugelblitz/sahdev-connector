<?php
/**
 * mobile_widget_summary (lib/MobileWidgetSummary.php): the staff app's home-screen widget numbers.
 * In-memory SQLite through illuminate/database, like test_mobile_ticket_list.php.
 * Covers ticket counts in the admin's departments with the oldest wait, waiting live chats, the
 * active incident (maintenance left out), presence, a part hidden without its permission, and that
 * no client name, email or ticket subject reaches the response.
 *
 *   php scratch/test_mobile_widget_summary.php
 */

namespace SahdevCloud\Lib {
    class ModuleLogger
    {
        public static function warning(...$a) {}
        public static function debug(...$a) {}
        public static function error(...$a) {}
        public static function log(...$a) {}
    }
    class SchemaManager {}
    class ChatService {}
    class PermissionService
    {
        const PERM_CLIENT_CHAT_MANAGE = 'client_chat_manage';
        const PERM_TICKET_AI = 'ticket_ai';
        const PERM_SERVER_ACCESS = 'server_access';
        const PERM_OPS_EXECUTE = 'ops_execute';
        const PERM_COPILOT_USE = 'copilot_use';
        const PERM_METRICS_VIEW = 'metrics_view';
        const PERM_OPS_ROLLBACK = 'ops_rollback';
        const PERM_INCIDENTS_MANAGE = 'incidents_manage';
        const PERM_SETTINGS_MANAGE = 'settings_manage';
        public static function hasPermission(int $adminId, string $perm): bool { return in_array($perm, $GLOBALS['sahdev_perms'][$adminId] ?? [], true); }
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

    $GLOBALS['role'] = [
        'dave' => ['List Support Tickets', 'View Support Ticket'],
        'nora' => [],
    ];
    $GLOBALS['sahdev_perms'] = [
        2 => ['client_chat_manage', 'incidents_manage'],
        4 => [],
    ];
    function localAPI($command, $params = [], $admin = '')
    {
        if ($command === 'GetAdminDetails') {
            return ['result' => 'success', 'allowedpermissions' => implode(',', $GLOBALS['role'][$admin] ?? [])];
        }
        return ['result' => 'error', 'message' => "unexpected {$command}"];
    }

    $root = dirname(__DIR__);
    foreach (['MobileAccess', 'MobileApiService', 'MobilePresence', 'DisplayText', 'IncidentCenterService', 'IncidentServersPage', 'IncidentFeed', 'MobileWidgetSummary'] as $file) {
        $src = preg_replace('/^\s*require_once [^\n]*\n/m', '', file_get_contents($root . "/lib/{$file}.php"));
        eval('?>' . $src);
    }

    use SahdevCloud\Lib\MobileWidgetSummary as W;
    use WHMCS\Database\Capsule;

    $failures = 0;
    $passes = 0;
    function check($cond, string $label): void
    {
        global $failures, $passes;
        if ($cond) { $passes++; echo "  [PASS] {$label}\n"; } else { $failures++; echo "  [FAIL] {$label}\n"; }
    }
    $ago = function (int $minutes) { return date('Y-m-d H:i:s', time() - $minutes * 60); };

    $s = Capsule::schema();
    $s->create('tblticketstatuses', function ($t) { $t->increments('id'); $t->string('title'); $t->string('color'); $t->integer('sortorder'); $t->integer('showactive'); $t->integer('showawaiting'); $t->integer('autoclose')->default(0); });
    $s->create('tblticketdepartments', function ($t) { $t->increments('id'); $t->string('name'); });
    $s->create('tblclients', function ($t) { $t->increments('id'); $t->string('firstname'); $t->string('lastname'); });
    $s->create('tbladmins', function ($t) { $t->increments('id'); $t->string('username'); $t->string('firstname')->default(''); $t->string('lastname')->default(''); $t->integer('disabled')->default(0); $t->string('supportdepts')->default(''); });
    $s->create('tbltickets', function ($t) {
        $t->increments('id'); $t->string('tid'); $t->integer('did'); $t->integer('userid')->default(0); $t->string('name')->default(''); $t->string('email')->default('');
        $t->string('title'); $t->string('status'); $t->string('urgency')->default('Medium'); $t->integer('flag')->default(0);
        $t->dateTime('date'); $t->dateTime('lastreply')->nullable(); $t->integer('merged_ticket_id')->default(0);
    });
    $s->create('tblsahdevcli_chat_sessions', function ($t) {
        $t->increments('id'); $t->string('session_type'); $t->string('status'); $t->string('summon_status')->nullable(); $t->timestamp('summoned_at')->nullable(); $t->string('visitor_name')->default('');
    });
    $s->create('tblsahdevcli_incidents', function ($t) {
        $t->increments('id'); $t->string('incident_num')->default(''); $t->string('title'); $t->string('status'); $t->string('kind')->nullable(); $t->string('severity')->default('');
        $t->dateTime('detected_at')->nullable(); $t->dateTime('resolved_at')->nullable();
    });
    $s->create('tblsahdevcli_admin_presence', function ($t) {
        $t->increments('id'); $t->integer('admin_id')->unique(); $t->boolean('is_online')->default(1); $t->timestamps(); $t->dateTime('app_away_until')->nullable();
    });

    foreach ([['Open', 1, 1, 1], ['Answered', 2, 1, 0], ['Customer-Reply', 3, 1, 1], ['Closed', 4, 0, 0]] as [$title, $order, $active, $awaiting]) {
        Capsule::table('tblticketstatuses')->insert(['title' => $title, 'color' => '#000', 'sortorder' => $order, 'showactive' => $active, 'showawaiting' => $awaiting]);
    }
    Capsule::table('tblticketdepartments')->insert([['name' => 'Technical'], ['name' => 'Billing']]);
    Capsule::table('tbladmins')->insert([
        ['id' => 2, 'username' => 'dave', 'supportdepts' => '1'],
        ['id' => 4, 'username' => 'nora', 'supportdepts' => '1'],
    ]);
    $ticket = function ($did, $status, $lastMin, $flag = 0, $merged = 0) use ($ago) {
        return ['tid' => 'T' . mt_rand(1000, 9999), 'did' => $did, 'name' => 'Priya Clientname', 'email' => 'priya@client.example', 'title' => 'Secret subject line',
            'status' => $status, 'flag' => $flag, 'date' => $ago($lastMin + 5), 'lastreply' => $ago($lastMin), 'merged_ticket_id' => $merged];
    };
    Capsule::table('tbltickets')->insert([
        $ticket(1, 'Open', 30),
        $ticket(1, 'Customer-Reply', 125, 2),
        $ticket(1, 'Answered', 600, 2),
        $ticket(1, 'Closed', 900, 2),
        $ticket(2, 'Open', 5000),           // another department: never counted for dave
        $ticket(1, 'Open', 9000, 0, 1),     // merged into another ticket: left out
    ]);
    Capsule::table('tblsahdevcli_chat_sessions')->insert([
        ['session_type' => 'client_livechat', 'status' => 'active', 'summon_status' => 'requested', 'summoned_at' => $ago(7), 'visitor_name' => 'Priya Clientname'],
        ['session_type' => 'client_livechat', 'status' => 'active', 'summon_status' => 'requested', 'summoned_at' => $ago(2), 'visitor_name' => ''],
        ['session_type' => 'client_livechat', 'status' => 'closed', 'summon_status' => 'requested', 'summoned_at' => $ago(90), 'visitor_name' => ''],
        ['session_type' => 'client_livechat', 'status' => 'active', 'summon_status' => null, 'summoned_at' => null, 'visitor_name' => ''],
    ]);

    echo "[1/6] Tickets in dave's departments...\n";
    $r = W::forAdmin(2);
    check($r['status'] === 'success', 'answers success');
    check(($r['tickets']['open'] ?? null) === 2, 'open = Open + Customer-Reply in his department (2)');
    check(($r['tickets']['active'] ?? null) === 3, 'active = open, answered, customer-reply (3)');
    check(($r['tickets']['mine'] ?? null) === 2, 'mine = flagged to him and still active (2)');
    check(in_array($r['tickets']['oldest_wait_min'] ?? null, [125, 126], true), 'oldest wait is the 125-minute ticket, not other departments or merged ones');

    echo "[2/6] Live chats waiting for a person...\n";
    check(($r['chats']['waiting'] ?? null) === 2, 'two requested, open chats');
    check(in_array($r['chats']['longest_wait_min'] ?? null, [7, 8], true), 'longest wait 7 minutes; the closed chat is left out');

    echo "[3/6] Incidents...\n";
    check(($r['incidents']['open'] ?? null) === 0 && array_key_exists('active', $r['incidents']) && $r['incidents']['active'] === null, 'all clear when nothing is open');
    Capsule::table('tblsahdevcli_incidents')->insert([
        ['title' => 'Old one', 'status' => 'Resolved', 'kind' => 'incident', 'detected_at' => $ago(3000)],
        ['title' => 'Mail queue stuck on node 3', 'status' => 'Investigating', 'kind' => null, 'detected_at' => $ago(40)],
        ['title' => 'Planned kernel update', 'status' => 'Active', 'kind' => 'maintenance', 'detected_at' => $ago(10)],
    ]);
    $r = W::forAdmin(2);
    check(($r['incidents']['open'] ?? null) === 1, 'one open incident; maintenance is not an incident');
    check(($r['incidents']['active']['title'] ?? '') === 'Mail queue stuck on node 3', 'the active incident title');
    check(($r['incidents']['active']['status'] ?? '') === 'Investigating', 'its status');
    check(strtotime((string) ($r['incidents']['active']['since'] ?? '')) > 0, 'its start time');
    check(($r['incidents']['unwatched'] ?? null) === 0, 'no server tables: zero servers not watched, no error');
    $s->create('tblservers', function ($t) { $t->increments('id'); $t->string('name'); $t->integer('disabled')->default(0); });
    $s->create('tblsahdevcli_server_telemetry', function ($t) {
        $t->increments('id'); $t->integer('server_id'); $t->integer('is_monitored')->default(1); $t->integer('is_reachable')->nullable(); $t->text('server_stats_json')->nullable();
    });
    $blind = json_encode(['unwatched' => 'login refused']);
    // [name, disabled, monitored, reachable, stats]: only the first is watched, answers and gave nothing to read.
    foreach ([['blind', 0, 1, 1, $blind], ['fine', 0, 1, 1, json_encode(['cpu_count' => 4])], ['paused', 0, 0, 1, $blind], ['down', 0, 1, 0, $blind], ['removed', 1, 1, 1, $blind]] as [$name, $off, $mon, $up, $stats]) {
        $id = Capsule::table('tblservers')->insertGetId(['name' => $name, 'disabled' => $off]);
        Capsule::table('tblsahdevcli_server_telemetry')->insert(['server_id' => $id, 'is_monitored' => $mon, 'is_reachable' => $up, 'server_stats_json' => $stats]);
    }
    check((W::forAdmin(2)['incidents']['unwatched'] ?? null) === 1, 'one server not watched: paused, down and disabled servers are not counted');

    echo "[4/6] Presence...\n";
    check(($r['presence']['on_duty'] ?? null) === true, 'on duty with no away row');
    \SahdevCloud\Lib\MobilePresence::set(2, 60);
    $r = W::forAdmin(2);
    check(($r['presence']['on_duty'] ?? null) === false && !empty($r['presence']['away_until']), 'away for an hour');

    echo "[5/6] Permissions and privacy...\n";
    $json = json_encode($r);
    check(strpos($json, 'Priya') === false && strpos($json, 'client.example') === false && strpos($json, 'Secret subject') === false, 'no client name, email or ticket subject');
    $n = W::forAdmin(4);
    check($n['status'] === 'success' && $n['tickets'] === null && $n['chats'] === null && $n['incidents'] === null, 'without the permissions, each part is null');
    check(is_array($n['presence']), 'presence is always there');
    Capsule::schema()->drop('tblsahdevcli_chat_sessions');
    $r = W::forAdmin(2);
    check($r['chats'] === null && is_array($r['tickets']), 'a broken table blanks only its own part');

    echo "[6/6] My week (StaffStats)...\n";
    check(array_key_exists('my_week', $r) && $r['my_week'] === null, 'without StaffStats, my_week is null and the widget hides');
    // StaffStats::forAdmin's shape (newest week first), as mobile_my_stats returns it.
    eval('namespace SahdevCloud\Lib; class StaffStats { public static function forAdmin(int $a, int $w = 4): array {
        return ["status" => "success", "weeks" => [["current" => true, "solved" => 7, "replies" => 20, "avg_first_reply_min" => 42]], "time_saved" => ["minutes" => 5]]; } }');
    $r = W::forAdmin(2);
    check(($r['my_week'] ?? null) === ['solved' => 7, 'avg_first_reply_min' => 42], 'this week: solved and average first reply only');

    echo "\n" . ($failures === 0 ? "PASS: all {$passes} checks\n" : "FAIL: {$failures} failed, {$passes} passed\n");
    exit($failures === 0 ? 0 : 1);
}
