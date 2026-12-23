<?php
/**
 * Offline regression: the staff app's Servers and Status page tabs (MobileStatus, 6.9.22). The server list and its
 * order, pausing, roles, locations and Test now; the status page read and every write through Sahdev Cloud's
 * /api/v1/status/admin (fields, booleans, empty values, Settings access for the page and services, the mirror pull
 * after a write, readable refusals); the incident settings; and the mobile access rules. Real SQL on in-memory
 * SQLite through illuminate/database; WHMCS-only classes and Sahdev Cloud are faked.
 *
 *   php scratch/test_mobile_status.php
 */

namespace SahdevCloud\Lib {
    class PermissionService
    {
        const PERM_INCIDENTS_MANAGE = 'incidents_manage';
        const PERM_OPS_EXECUTE = 'ops_execute';
        const PERM_COPILOT_USE = 'copilot_use';
        const PERM_OPS_ROLLBACK = 'ops_rollback';
        const PERM_CLIENT_CHAT_MANAGE = 'client_chat_manage';
        const PERM_TICKET_AI = 'ticket_ai';
        const PERM_SERVER_ACCESS = 'server_access';
        const PERM_SETTINGS_MANAGE = 'settings_manage';
        const PERM_TELEMETRY_VIEW = 'telemetry_view';
        const PERM_METRICS_VIEW = 'metrics_view';
        public static $deny = [];
        public static function hasPermission(int $adminId, string $perm): bool { return !in_array($perm, self::$deny[$adminId] ?? [], true); }
    }
    class ModuleLogger
    {
        public static $lines = [];
        public static function warning($ctx, $msg, $x = null) { self::$lines[] = "{$ctx}: {$msg}"; }
    }
    class ServerTelemetryService
    {
        public static $polled = 0;
        public static function ensureSchema() {}
        public static function detectServerRole($s) { return 'root'; }
        public static function pollActiveServers($force) { self::$polled++; return ['polled' => 3]; }
        public static function testServer(int $sid)
        {
            return ['ok' => true, 'server_id' => $sid, 'server' => 'Kaiser', 'type' => 'cpanel', 'ms' => 812, 'access' => 'root',
                'calls' => [['call' => 'https://kaiser.test:2087/json-api/loadavg?api.version=1', 'code' => 200, 'ms' => 120, 'ok' => true, 'error' => '', 'bytes' => 90]],
                'sources' => ['WHM API as root: load, disks'], 'notes' => [], 'reachable' => true, 'error' => '',
                'checks' => [['key' => 'disk:/', 'kind' => 'disk', 'name' => '/', 'state' => 'warn', 'value' => 91.5, 'detail' => '91.5% used', 'verdict' => 'Warning', 'level' => 'warning', 'rules' => [1]]]];
        }
    }
    class IncidentTeam
    {
        public static $remind = 15;
        public static function remindMinutes() { return self::$remind; }
        public static function setRemindMinutes(int $m) { self::$remind = max(0, min(1440, $m)); }
    }
    class IncidentCenterService
    {
        const TABLE = 'tblsahdevcli_incidents';
        public static function log(...$a) {}
        public static function alert(...$a) {}
        public static function existingColumns(array $a) { return $a; }
        public static function kindOf($inc) { return 'incident'; }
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
    require $root . '/lib/MobileAccess.php';
    require $root . '/lib/Cloud/CloudErrorMapper.php';
    require $root . '/lib/Cloud/CloudClient.php';
    require $root . '/lib/MobileStatus.php';

    use SahdevCloud\Lib\Cloud\CloudClient;
    use SahdevCloud\Lib\MobileStatus as M;
    use SahdevCloud\Lib\PermissionService;
    use WHMCS\Database\Capsule;

    $failures = 0;
    $passes = 0;
    function check($cond, string $label): void
    {
        global $failures, $passes;
        if ($cond) { $passes++; echo "  [PASS] {$label}\n"; } else { $failures++; echo "  [FAIL] {$label}\n"; }
    }

    $s = Capsule::schema();
    $s->create('tblservers', function ($t) { $t->increments('id'); $t->string('name'); $t->string('hostname')->default(''); $t->string('ipaddress')->default(''); $t->string('type')->default('cpanel'); $t->integer('disabled')->default(0); });
    $s->create('tblsahdevcli_server_telemetry', function ($t) {
        $t->integer('server_id')->unique(); $t->string('server_name')->nullable(); $t->string('server_host')->nullable(); $t->string('server_type')->nullable();
        $t->string('server_role')->default('auto'); $t->integer('is_monitored')->default(1); $t->string('server_load')->nullable(); $t->integer('is_reachable')->nullable();
        $t->string('reachability_error')->nullable(); $t->text('accounts_data_json')->nullable(); $t->text('server_stats_json')->nullable(); $t->string('last_polled_at')->nullable();
        $t->string('updated_at')->nullable(); $t->string('location_name')->nullable(); $t->decimal('location_lat', 9, 6)->nullable(); $t->decimal('location_lng', 9, 6)->nullable();
        $t->string('location_changed_at')->nullable();
    });
    $s->create('tblsahdevcli_server_checks', function ($t) {
        $t->increments('id'); $t->integer('server_id'); $t->string('check_key'); $t->string('kind'); $t->string('name'); $t->string('state')->default('ok');
        $t->decimal('value', 10, 2)->nullable(); $t->string('detail')->nullable(); $t->string('level')->default('none'); $t->string('level_since')->nullable();
        $t->integer('alerted')->default(0); $t->string('last_ok_at')->nullable(); $t->string('last_seen_at')->nullable(); $t->integer('status_page_skip')->default(0);
    });
    $s->create('tbladdonmodules', function ($t) { $t->string('module'); $t->string('setting'); $t->text('value')->nullable(); });
    // No Sahdev Cloud connection saved yet.
    $s->create('tblsahdevcli_settings', function ($t) { $t->increments('id'); $t->string('cloud_base_url')->nullable(); });
    $s->create('tblsahdevcli_incidents', function ($t) {
        $t->increments('id'); $t->string('incident_num'); $t->string('status_page_key')->nullable(); $t->string('kind')->nullable(); $t->string('starts_at')->nullable();
        $t->string('ends_at')->nullable(); $t->integer('status_page_hidden')->default(0);
    });

    Capsule::table('tblservers')->insert([
        ['id' => 1, 'name' => 'Alpha', 'hostname' => 'alpha.test', 'disabled' => 0],
        ['id' => 2, 'name' => 'Kaiser', 'hostname' => 'kaiser.test', 'disabled' => 0],
        ['id' => 3, 'name' => 'Old box', 'hostname' => 'old.test', 'disabled' => 1],
        ['id' => 4, 'name' => 'Zulu', 'hostname' => 'zulu.test', 'disabled' => 0],
    ]);
    $stats = function (array $extra = []) { return json_encode($extra + ['services' => [['name' => 'httpd', 'status' => 'ok', 'details' => 'up']], 'memory_used_percent' => 40]); };
    Capsule::table('tblsahdevcli_server_telemetry')->insert([
        ['server_id' => 1, 'server_role' => 'auto', 'is_monitored' => 1, 'is_reachable' => 1, 'server_load' => '0.40', 'server_stats_json' => $stats(), 'last_polled_at' => '2026-12-07 10:00:00', 'accounts_data_json' => '[1,2,3]'],
        ['server_id' => 2, 'server_role' => 'reseller', 'is_monitored' => 1, 'is_reachable' => 1, 'server_load' => '7.10', 'server_stats_json' => $stats(), 'last_polled_at' => '2026-12-07 10:00:00', 'accounts_data_json' => '[]'],
        ['server_id' => 4, 'server_role' => 'auto', 'is_monitored' => 0, 'is_reachable' => null, 'server_load' => null, 'server_stats_json' => null, 'last_polled_at' => null, 'accounts_data_json' => null],
    ]);
    Capsule::table('tblsahdevcli_server_checks')->insert([
        ['server_id' => 2, 'check_key' => 'load', 'kind' => 'load', 'name' => 'Load', 'state' => 'bad', 'value' => 7.1, 'detail' => '1.8 per CPU', 'level' => 'incident', 'alerted' => 1],
        ['server_id' => 2, 'check_key' => 'disk:/', 'kind' => 'disk', 'name' => '/', 'state' => 'ok', 'value' => 40, 'detail' => '', 'level' => 'none', 'alerted' => 0],
        ['server_id' => 2, 'check_key' => 'svc:exim', 'kind' => 'service', 'name' => 'exim', 'state' => 'warn', 'value' => null, 'detail' => '', 'level' => 'warning', 'alerted' => 0],
    ]);

    echo "=== MOBILE STATUS (servers and the status page in the app) ===\n\n";

    echo "[1/6] The server list: active servers only, problems first, with their checks...\n";
    $r = M::handle('mobile_servers', 1, []);
    $names = array_column($r['servers'], 'name');
    check($r['status'] === 'success' && $names === ['Kaiser', 'Zulu', 'Alpha'], 'problems first, then paused, then fine; disabled servers left out (' . implode(', ', $names) . ')');
    $k = $r['servers'][0];
    check($k['state'] === 'bad' && $k['text'] === '1 problem' && $k['role'] === 'reseller' && $k['role_label'] === 'Reseller' && $k['host'] === 'kaiser.test', 'a server with an open check incident is a problem, with its role and host');
    check(array_column($k['checks'], 'name') === ['Load', 'exim', '/'] && $k['checks'][0]['level'] === 'incident' && $k['checks'][1]['level'] === 'warning', 'checks: incidents, then warnings, then the rest');
    check($r['servers'][1]['monitored'] === false && $r['servers'][1]['text'] === 'Paused' && $r['servers'][2]['role_label'] === 'Root', 'a paused server says so; Auto-detect shows the role WHMCS gives');
    check($r['tally'] === ['watched' => 2, 'online' => 2, 'problems' => 1, 'warnings' => 0, 'paused' => 1], 'the tally counts watched, online, problems and paused servers');
    check(isset($r['roles']['vps_node']) && in_array('Frankfurt, DE', $r['cities'], true) && $k['location'] === ['name' => null, 'lat' => null, 'lng' => null], 'roles, map cities and an empty location come along');

    echo "\n[2/6] Pause, role, location and Test now...\n";
    $r = M::handle('mobile_server_action', 1, ['op' => 'watch', 'server_id' => '1', 'on' => '0']);
    check($r['status'] === 'success' && strpos($r['message'], 'Alpha is paused') === 0 && (int) Capsule::table('tblsahdevcli_server_telemetry')->where('server_id', 1)->value('is_monitored') === 0, 'pausing a server stops its polling');
    M::handle('mobile_server_action', 1, ['op' => 'watch', 'server_id' => '1', 'on' => '1']);
    check((int) Capsule::table('tblsahdevcli_server_telemetry')->where('server_id', 1)->value('is_monitored') === 1, 'and resuming starts it again');
    $r = M::handle('mobile_server_action', 1, ['op' => 'role', 'server_id' => '4', 'role' => 'vps_node']);
    $row = Capsule::table('tblsahdevcli_server_telemetry')->where('server_id', 4)->first();
    check($r['status'] === 'success' && $row->server_role === 'vps_node' && (int) $row->is_monitored === 0, 'a new role keeps the server paused');
    check(M::handle('mobile_server_action', 1, ['op' => 'role', 'server_id' => '4', 'role' => 'mainframe'])['status'] === 'error', 'an unknown role is refused');
    check(M::handle('mobile_server_action', 1, ['op' => 'watch', 'server_id' => '3', 'on' => '1'])['status'] === 'error', 'a disabled WHMCS server cannot be changed');
    $r = M::handle('mobile_server_action', 1, ['op' => 'location', 'server_id' => '2', 'name' => 'Frankfurt, DE']);
    check($r['status'] === 'success' && $r['servers'][0]['location']['name'] === 'Frankfurt, DE' && strpos($r['message'], 'Location saved') === 0, 'a location is saved for the status page map');
    check(M::handle('mobile_server_action', 1, ['op' => 'location', 'server_id' => '2', 'name' => 'Frankfurt, DE'])['message'] === 'Nothing changed.', 'the same location again changes nothing');
    $r = M::handle('mobile_server_action', 1, ['op' => 'test', 'server_id' => '2']);
    check($r['status'] === 'success' && $r['test']['ms'] === 812 && $r['test']['checks'][0]['verdict'] === 'Warning' && !isset($r['test']['checks'][0]['rules']) && $r['test']['calls'][0]['ok'] === true, 'Test now answers the live poll step by step, without rule internals');
    $r = M::handle('mobile_server_action', 1, ['op' => 'poll_all']);
    check($r['status'] === 'success' && $r['message'] === 'Checked 3 server(s) now.' && \SahdevCloud\Lib\ServerTelemetryService::$polled === 1, 'Check all now polls every watched server');

    echo "\n[3/6] The status page without a Cloud connection, then through Cloud...\n";
    $r = M::handle('mobile_status_page', 1, []);
    check($r['status'] === 'success' && $r['connected'] === false && strpos($r['note'], 'not connected') !== false && $r['settings']['remind_minutes'] === 15, 'without Sahdev Cloud the app is told how to connect, and still gets the incident settings');

    Capsule::table('tblsahdevcli_incidents')->insert([['incident_num' => 'INC-1', 'status_page_key' => null], ['incident_num' => 'INC-2', 'status_page_key' => 'p-7']]);
    $calls = [];
    $answer = null;
    $state = ['status' => 'success', 'page' => ['enabled' => true, 'title' => 'Acme status'], 'overall' => ['level' => 'ok', 'text' => 'All systems working'],
        'components' => [], 'items' => [['id' => 3, 'key' => 'INC-1'], ['id' => 7, 'key' => 'p-7'], ['id' => 9, 'key' => 'p-9']], 'announcements' => []];
    M::$cloud = new CloudClient('https://cloud.test', 'sk_test', 'secret', 'acme.test', 'inst-1', [], function ($method, $url, $h, $body, $t) use (&$calls, &$answer, $state) {
        $calls[] = [$method, parse_url($url, PHP_URL_PATH), $body === null ? null : json_decode($body, true)];
        if (strpos($url, '/api/v1/status/incidents') !== false) {
            return [200, json_encode(['status' => 'success', 'incidents' => [], 'cursor' => '', 'more' => false]), ''];
        }

        return $answer ?? [200, json_encode($state + ($method === 'GET' ? [] : ['message' => 'Saved.'])), ''];
    });
    $r = M::handle('mobile_status_page', 1, []);
    check($r['status'] === 'success' && $r['connected'] === true && $r['available'] === true && $r['page']['title'] === 'Acme status' && $calls[0][0] === 'GET' && $calls[0][1] === '/api/v1/status/admin', 'the page comes from GET status/admin');
    check((array) $r['incidents'] === ['INC-1' => 1, 'p-7' => 2] && $r['can'] === ['items' => true, 'page' => true], 'items link to their Incident Center incidents (own and mirrored)');
    PermissionService::$deny[5] = ['settings_manage'];
    check(M::handle('mobile_status_page', 5, [])['can']['page'] === false, 'staff without Settings access are told they cannot change the page itself');

    echo "\n[4/6] Writes: fields, booleans, empty values, and the mirror after each...\n";
    $calls = [];
    $r = M::handle('mobile_status_action', 1, ['op' => 'page', 'enabled' => '0', 'title' => 'Acme', 'banner' => '', 'slug' => 'hijack', 'show_map' => 'true']);
    check($r['status'] === 'success' && $r['message'] === 'Saved.' && $calls[0][0] === 'PUT' && $calls[0][1] === '/api/v1/status/admin/page', 'page settings go to PUT status/admin/page');
    check($calls[0][2] === ['enabled' => false, 'title' => 'Acme', 'banner' => null, 'show_map' => true], 'booleans are booleans, an empty banner clears it, and unknown fields stay behind');
    check(($calls[1][1] ?? '') === '/api/v1/status/incidents', 'the Incident Center mirror runs right after a change');
    $calls = [];
    check(M::handle('mobile_status_action', 5, ['op' => 'page', 'enabled' => '1'])['status'] === 'error' && !$calls, 'page settings need Settings access, and nothing reaches Cloud without it');
    check(M::handle('mobile_status_action', 5, ['op' => 'component', 'id' => '4', 'visible' => '1'])['status'] === 'error' && !$calls, 'so do services');
    M::handle('mobile_status_action', 1, ['op' => 'component', 'id' => '4', 'visible' => '1', 'pinned_status' => '', 'group' => 'Hosting']);
    check($calls[0][1] === '/api/v1/status/admin/components/4' && $calls[0][2] === ['visible' => true, 'group' => 'Hosting', 'pinned_status' => null], 'a service: shown, grouped, pin cleared');
    $calls = [];
    $r = M::handle('mobile_status_action', 5, ['op' => 'item_add', 'kind' => 'maintenance', 'title' => 'Disks', 'impact' => 'none', 'message' => 'New disks.', 'components' => '4, 5,x', 'ends_at' => '2026-12-08T10:00:00Z', 'starts_at' => '']);
    check($r['status'] === 'success' && $calls[0][0] === 'POST' && $calls[0][1] === '/api/v1/status/admin/items', 'staff with Incident access write items (POST status/admin/items)');
    check($calls[0][2] === ['kind' => 'maintenance', 'title' => 'Disks', 'impact' => 'none', 'message' => 'New disks.', 'components' => [4, 5], 'starts_at' => null, 'ends_at' => '2026-12-08T10:00:00Z'], 'services as ids, an empty start as none');
    $calls = [];
    M::handle('mobile_status_action', 1, ['op' => 'update_edit', 'id' => '7', 'update_id' => '31', 'message' => 'Fixed words.', 'status' => 'resolved']);
    M::handle('mobile_status_action', 1, ['op' => 'item_delete', 'id' => '7', 'title' => 'ignored']);
    M::handle('mobile_status_action', 1, ['op' => 'ann_hide', 'id' => '2', 'hidden' => 'on']);
    check($calls[0][1] === '/api/v1/status/admin/items/7/updates/31' && $calls[0][2] === ['message' => 'Fixed words.'], 'fixing an update sends only its words');
    check($calls[2][0] === 'DELETE' && $calls[2][1] === '/api/v1/status/admin/items/7' && $calls[2][2] === null, 'a delete sends no body');
    check($calls[4][1] === '/api/v1/status/admin/announcements/2/hidden' && $calls[4][2] === ['hidden' => true], 'announcements can be hidden');
    $calls = [];
    M::handle('mobile_status_action', 1, ['op' => 'item_update', 'id' => '7', 'status' => 'monitoring', 'message' => 'Back up.', 'posted_at' => '2026-12-08T09:15:00+05:30']);
    M::handle('mobile_status_action', 1, ['op' => 'update_edit', 'id' => '7', 'update_id' => '31', 'message' => 'Fixed words.', 'posted_at' => '']);
    check($calls[0][1] === '/api/v1/status/admin/items/7/updates' && $calls[0][2] === ['status' => 'monitoring', 'message' => 'Back up.', 'posted_at' => '2026-12-08T09:15:00+05:30']
        && $calls[2][2] === ['message' => 'Fixed words.', 'posted_at' => null], 'the time an update shows goes to Cloud as the app sent it; empty is now (6.9.25): ' . json_encode($calls));
    check(M::handle('mobile_status_action', 1, ['op' => 'drop_tables'])['status'] === 'error', 'an unknown action is refused');

    echo "\n[5/6] Refusals read well...\n";
    $answer = [422, json_encode(['message' => 'The ends at field is required.', 'errors' => ['ends_at' => ['The ends at field is required.']]]), ''];
    $r = M::handle('mobile_status_action', 1, ['op' => 'item_add', 'kind' => 'maintenance', 'title' => 'x', 'impact' => 'none', 'message' => 'x']);
    check($r['status'] === 'error' && $r['message'] === 'Sahdev Cloud did not accept this: The ends at field is required.', 'a Cloud validation error is shown in words');
    $answer = [403, json_encode(['status' => 'error', 'code' => 'feature_not_in_plan', 'message' => 'x']), ''];
    $r = M::handle('mobile_status_page', 1, []);
    check($r['status'] === 'success' && $r['available'] === false && strpos($r['note'], 'no Status page') !== false, 'without the Status page in the plan, the app shows why instead of an error');
    $answer = [404, '<html>Not found</html>', ''];
    check(M::handle('mobile_status_page', 1, [])['message'] === 'Sahdev Cloud does not offer this yet. Try again later.', 'an older Sahdev Cloud is named as such');
    $answer = null;

    echo "\n[6/6] Incident settings, and who may call...\n";
    $r = M::handle('mobile_status_action', 5, ['op' => 'settings', 'remind_minutes' => '30', 'auto_post' => '1']);
    check($r['status'] === 'success' && $r['settings'] === ['auto_post' => true, 'remind_minutes' => 30] && $r['message'] === 'Incident settings saved.','reminders and auto-posting are saved (with Incident access)');
    $rules = new ReflectionClassConstant(\SahdevCloud\Lib\MobileAccess::class, 'RULES');
    $rules = $rules->getValue();
    check($rules['mobile_servers'] === [[], 'incidents_manage', false] && $rules['mobile_status_page'] === [[], 'incidents_manage', false], 'reading needs Incident access');
    check($rules['mobile_server_action'] === [[], 'incidents_manage', true] && $rules['mobile_status_action'] === [[], 'incidents_manage', true], 'changes need Incident access and POST');
    $ajax = (string) file_get_contents($root . '/ajax.php');
    check(strpos($ajax, "\$action === 'mobile_status_action'") !== false && strpos($ajax, 'MobileStatus::handle(') !== false, 'ajax.php dispatches the four actions to MobileStatus');
    check(!\SahdevCloud\Lib\ModuleLogger::$lines, 'nothing was logged as a failure' . (\SahdevCloud\Lib\ModuleLogger::$lines ? ': ' . implode(' | ', \SahdevCloud\Lib\ModuleLogger::$lines) : ''));

    echo "\n" . ($failures ? "FAIL: {$failures} of " . ($failures + $passes) . " checks failed\n" : "PASS: all {$passes} checks\n");
    exit($failures ? 1 : 0);
}
