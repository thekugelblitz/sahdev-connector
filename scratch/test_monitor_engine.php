<?php
/**
 * Monitoring rules and the server-check engine (6.3) on an in-memory SQLite database; never polls a server.
 * Covers the schema and default template, rule specificity (server before template, exact before category before *),
 * durations from timestamps, unknown results, opening / updating / recovering the server's incident, the push alert,
 * staff forms (templates, rules, apply to servers, per-server choice) and the page HTML.
 * Needs illuminate/database (Sahdev Cloud's vendor/, or set SAHDEV_VENDOR) and pdo_sqlite:
 *
 *   SAHDEV_VENDOR=/path/to/vendor/autoload.php php scratch/test_monitor_engine.php
 */
namespace SahdevCloud\Lib {
    class ModuleLogger
    {
        public static $warnings = [];
        public static function warning($source, $message, $ticketId = null) { self::$warnings[] = $source . ': ' . $message; }
        public static function debug(...$a) {}
        public static function error(...$a) {}
        public static function log(...$a) {}
    }
    class FirebasePushService
    {
        public static $alerts = [];
        public static function isConfigured() { return true; }
        public static function getSettings() { return ['enabled' => true, 'notify_system_alerts' => true]; }
        public static function sendToAdmin($adminId, $title, $body, $data = [], $channel = '') { self::$alerts[] = [$title, $body, $data, (int) $adminId, $channel]; return 1; }
    }
    class PermissionService
    {
        const PERM_INCIDENTS_MANAGE = 'incidents_manage';
        const PERM_SETTINGS_MANAGE = 'settings_manage';
        public static $allowed = [1, 2];
        public static function hasPermission($adminId, $perm) { return in_array((int) $adminId, self::$allowed, true); }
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
    require $root . '/lib/SchemaManager.php';
    require $root . '/lib/DiagnosticLock.php';
    require $root . '/lib/DisplayText.php';
    foreach (['IncidentCenterService', 'MonitorRules', 'ServerCheckLog', 'IncidentTickets', 'IncidentTeam', 'IncidentDetectionService', 'ServerTelemetryService', 'MonitorProbes', 'MonitorEngine', 'MonitorRulesPage', 'IncidentServersPage', 'IncidentCenterPage', 'StatusPageSync'] as$file) {
        $src = preg_replace('/^\s*require_once [^\n]*\n/m', '', file_get_contents($root . "/lib/{$file}.php"));
        eval('?>' . $src);
    }

    use Carbon\Carbon;
    use SahdevCloud\Lib\FirebasePushService as Push;
    use SahdevCloud\Lib\MonitorEngine as Engine;
    use SahdevCloud\Lib\MonitorRules as Rules;
    use SahdevCloud\Lib\MonitorRulesPage as Page;
    use SahdevCloud\Lib\SchemaManager;
    use WHMCS\Database\Capsule;

    $checks = 0;
    function check($ok, $msg) { global $checks; $checks++; if (!$ok) { fwrite(STDERR, "FAIL: {$msg}\n"); exit(1); } }
    // WHMCS's decrypt(): the test server 15 keeps its API token encrypted; everything else decrypts to itself.
    function decrypt($s) { return $s === 'ENCRYPTEDTOKEN' ? 'ABCDEFGHIJKLMNOPQRSTUVWXYZ012345' : $s; }

    $pdo = Capsule::connection()->getPdo();
    $pdo->sqliteCreateFunction('GET_LOCK', function ($name, $wait) { return 1; });
    $pdo->sqliteCreateFunction('RELEASE_LOCK', function ($name) { return 1; });
    $S = Capsule::schema();
    $S->create('tblsahdevcli_incidents', function ($t) {
        $t->increments('id');
        $t->string('incident_num', 32)->unique();
        $t->string('title', 255);
        $t->string('severity', 16)->default('Medium');
        $t->string('status', 32)->default('Active');
        $t->integer('server_id')->unsigned()->nullable();
        $t->string('server_name', 128)->nullable();
        $t->string('cluster_key', 128)->nullable();
        $t->text('root_cause_summary')->nullable();
        $t->text('action_plan')->nullable();
        $t->text('broadcast_template')->nullable();
        $t->longText('ticket_ids_json')->nullable();
        $t->timestamp('detected_at')->nullable();
        $t->timestamp('resolved_at')->nullable();
        $t->timestamps();
    });
    $S->create('tblsahdevcli_settings', function ($t) { $t->increments('id'); $t->integer('incident_quiet_hours')->default(6); $t->integer('incident_autoclose_hours')->default(24); });
    Capsule::table('tblsahdevcli_settings')->insert(['id' => 1]);
    $S->create('tbladmins', function ($t) { $t->increments('id'); foreach (['username', 'firstname', 'lastname'] as $c) { $t->text($c)->nullable(); } $t->integer('disabled')->default(0); });
    Capsule::table('tbladmins')->insert([['id' => 1, 'username' => 'dhruval', 'firstname' => 'Dhruval', 'lastname' => 'P'], ['id' => 2, 'username' => 'asha', 'firstname' => 'Asha', 'lastname' => 'R'], ['id' => 3, 'username' => 'billing', 'firstname' => 'Bill', 'lastname' => 'Ing']]);
    // How many "new incident" phone alerts went out (one per admin with Incident access: admins 1 and 2).
    $openedPushes = function () { return count(array_filter(Push::$alerts, function ($a) { return ($a[2]['kind'] ?? '') === 'opened'; })); };
    SchemaManager::ensureIncidentCenterTables();
    SahdevCloud\Lib\ServerTelemetryService::ensureSchema();

    // 1. Schema and the default template, seeded once.
    Rules::ensureSchema();
    Rules::ensureSchema();
    foreach ([Rules::TEMPLATES, Rules::RULES, Rules::CHECKS] as $table) {
        check($S->hasTable($table), "table {$table} is created");
    }
    check($S->hasColumn('tblsahdevcli_server_telemetry', 'monitor_template_id'), 'servers can carry a template');
    check($S->hasColumn('tblsahdevcli_server_telemetry', 'response_ms'), 'servers keep how long the last poll took (6.8.7)');
    foreach (['location_name', 'location_lat', 'location_lng', 'location_changed_at'] as $col) {
        check($S->hasColumn('tblsahdevcli_server_telemetry', $col), "servers keep {$col} for the status page map (6.9.16)");
    }
    $std = Capsule::table(Rules::TEMPLATES)->first();
    check(Capsule::table(Rules::TEMPLATES)->count() === 1 && $std->name === 'Standard hosting' && (int) $std->is_default === 1, 'one default template');
    check(Capsule::table(Rules::RULES)->where('template_id', $std->id)->count() === count(Rules::DEFAULT_RULES), 'its rules are seeded once');

    // 2. Rule specificity: this server's exact name, category, *; then the template the same way. Ignore wins in its level.
    $rules = Rules::rulesFor(7);
    $r = function ($kind, $name, $state = 'problem', $value = null) use (&$rules) { return Rules::resolve(['kind' => $kind, 'name' => $name, 'state' => $state, 'value' => $value], $rules); };
    check($r('service', 'mysql')['action'] === 'incident' && $r('service', 'mysql')['rule']->severity === 'Critical', 'a database service down opens a Critical incident');
    check($r('service', 'cpsrvd')['action'] === 'warning', 'a panel service down only warns');
    check($r('service', 'frobnicated')['action'] === 'warning' && $r('service', 'frobnicated')['rule']->pattern === '*', 'an unknown service falls to the rule for other services');
    check($r('service', 'mysql', 'ok')['action'] === 'none', 'a running service is fine');
    check($r('disk', '/home', 'ok', 90)['action'] === 'warning' && $r('disk', '/home', 'ok', 96)['action'] === 'incident' && $r('disk', '/', 'ok', 50)['action'] === 'none', 'disk: warn at 85%, incident at 95%');
    check($r('load', 'Load', 'ok', 3.5)['action'] === 'warning', 'load per CPU warns');
    Capsule::table(Rules::RULES)->insert(['template_id' => $std->id, 'kind' => 'service', 'pattern' => 'mysql', 'comparison' => 'problem', 'for_minutes' => 5, 'action' => 'warning', 'severity' => 'Low']);
    $rules = Rules::rulesFor(7);
    check($r('service', 'MySQL')['action'] === 'warning', 'an exact name in the template beats its category, whatever the case');
    Capsule::table(Rules::RULES)->insert(['server_id' => 7, 'kind' => 'service', 'pattern' => 'category:database', 'comparison' => 'problem', 'for_minutes' => 5, 'action' => 'ignore', 'severity' => 'Low']);
    $rules = Rules::rulesFor(7);
    check($r('service', 'mysql')['action'] === 'ignore', 'this server\'s category rule beats the template\'s exact name');
    check(Rules::resolve(['kind' => 'service', 'name' => 'mysql', 'state' => 'problem', 'value' => null], Rules::rulesFor(8))['action'] === 'warning', 'other servers keep the template');
    Capsule::table(Rules::RULES)->whereNotNull('server_id')->delete();
    Capsule::table(Rules::RULES)->where('pattern', 'mysql')->delete();

    // 3. The engine: durations from timestamps, open, update, unknown, recover, fail again, staff close.
    $server = (object) ['id' => 7, 'name' => 'web07'];
    $tel = function (array $over = []) {
        return $over + ['is_reachable' => true, 'error' => null, 'load' => '1.00', 'accounts' => [], 'flagged_account_notices' => ['Account x is 99% full'],
            'services' => [['name' => 'httpd', 'status' => 'ok', 'details' => 'up'], ['name' => 'mysql', 'status' => 'critical', 'details' => 'down', 'monitored' => true],
                ['name' => 'named', 'status' => 'critical', 'details' => 'down', 'monitored' => false]],
            'disks' => [['mount' => '/home', 'percent' => 96, 'details' => '96% (950G / 1T)']],
            'stats' => ['load_one' => 2.0, 'cpu_count' => 4, 'memory_used_percent' => 40]];
    };
    $incidents = function () { return Capsule::table('tblsahdevcli_incidents')->where('cluster_key', 'server_7')->where('source', 'server_check')->orderBy('id')->get()->all(); };
    $t0 = Carbon::parse('2026-12-04 10:00:00');
    Carbon::setTestNow($t0);
    $out = Engine::apply($server, $tel());
    check(!$incidents() && $out['flagged_service_outages'] === [], 'a problem younger than its rule opens nothing yet');
    check(in_array("Service 'mysql' is DOWN", $out['flagged_system_warnings'], true) && in_array('Disk /home is 96% full', $out['flagged_system_warnings'], true), 'meanwhile it shows as a warning');
    check(!in_array("Service 'named' is DOWN", array_merge($out['flagged_system_warnings'], $out['flagged_service_outages']), true), 'a service the panel does not watch (switched off) is no problem');
    check($out['flagged_account_notices'] === ['Account x is 99% full'], 'account notices pass through');
    $row = Capsule::table(Rules::CHECKS)->where('server_id', 7)->where('check_key', 'service:mysql')->first();
    check($row->level === 'incident' && $row->level_since === '2026-12-04 10:00:00' && (int) $row->alerted === 0, 'the check records since when');
    check(Capsule::table(Rules::CHECKS)->where('server_id', 7)->where('check_key', 'service:named')->value('state') === 'off', 'a stopped, unwatched service is stored as off');

    Carbon::setTestNow($t0->copy()->addMinutes(5));
    Engine::apply($server, $tel());
    check(!$incidents(), 'polling more often does not shorten the wait');
    Carbon::setTestNow($t0->copy()->addMinutes(10));
    $out = Engine::apply($server, $tel());
    $inc = $incidents();
    check(count($inc) === 1 && $inc[0]->status === 'Active' && $inc[0]->severity === 'Critical' && (int) $inc[0]->server_id === 7, 'after 10 minutes the server check opens an Active incident: ' . json_encode($inc));
    check($inc[0]->title === 'web07: 2 server checks failing' && strpos($inc[0]->root_cause_summary, "- mysql down since 10:00") !== false && strpos($inc[0]->root_cause_summary, 'disk /home 96% full since 10:00') !== false, 'title and summary say what failed: ' . $inc[0]->title . ' / ' . $inc[0]->root_cause_summary);
    check($out['flagged_service_outages'] === ["Service 'mysql' is DOWN", 'Disk /home is 96% full'], 'due problems become outages for the server cards and Cloud: ' . json_encode($out['flagged_service_outages']));
    $first = array_values(array_filter(Push::$alerts, function ($a) { return ($a[2]['kind'] ?? '') === 'opened'; }));
    check($openedPushes() === 2 && $first[0][3] === 1 && $first[1][3] === 2 && $first[0][2]['event_type'] === 'incident' && (int) $first[0][2]['incident_id'] === (int) $inc[0]->id && $first[0][4] === 'sahdev_system_channel',
        'every admin with Incident access gets one phone alert with the incident id; others none: ' . json_encode($first));
    check(Capsule::table('tblsahdevcli_staff_alerts')->where('kind', 'opened')->count() === 2 && Capsule::table('tblsahdevcli_staff_alerts')->where('admin_id', 3)->count() === 0, 'each alert is stored per admin for the browser and the app');
    $events = Capsule::table('tblsahdevcli_incident_events')->where('incident_id', $inc[0]->id)->pluck('body', 'id')->all();
    check(count(array_filter($events, function ($b) { return strpos($b, 'Mysql down since 10:00') === 0 || strpos($b, 'Disk /home 96% full since 10:00') === 0; })) === 2, 'each failing check is logged: ' . json_encode($events));

    Carbon::setTestNow($t0->copy()->addMinutes(12));
    $out = Engine::apply($server, ['is_reachable' => false, 'error' => 'Authentication rejected by WHM (Check API token / password)', 'services' => [], 'disks' => [], 'stats' => []]);
    check(count($incidents()) === 1 && $incidents()[0]->status === 'Active', 'a failed panel login neither opens nor closes anything');
    check($out['flagged_service_outages'] === ['Disk /home is 96% full', "Service 'mysql' is DOWN"], 'unreported checks keep their last state: ' . json_encode($out));
    check(Capsule::table(Rules::CHECKS)->where('server_id', 7)->where('check_key', 'reachable')->value('state') === 'unknown', 'reachability is unknown, not down');

    Carbon::setTestNow($t0->copy()->addMinutes(20));
    $up = $tel(['services' => [['name' => 'httpd', 'status' => 'ok', 'details' => 'up'], ['name' => 'mysql', 'status' => 'ok', 'details' => 'up', 'monitored' => true]]]);
    $out = Engine::apply($server, $up);
    $inc = $incidents()[0];
    check($inc->status === 'Active' && $inc->title === 'web07: disk /home 96% full', 'one check back: still Active, the title follows: ' . $inc->title);
    check(Capsule::table('tblsahdevcli_incident_events')->where('incident_id', $inc->id)->where('body', 'mysql is back to normal at 10:20 after 20 min.')->exists(), 'the recovery is logged with how long it lasted');
    $up['disks'] = [['mount' => '/home', 'percent' => 80, 'details' => '80%']];
    Carbon::setTestNow($t0->copy()->addMinutes(25));
    $out = Engine::apply($server, $up);
    $inc = $incidents()[0];
    check($inc->status === 'Monitoring' && $out['flagged_service_outages'] === [] && $out['flagged_system_warnings'] === [], 'all back: the incident moves to Monitoring and nothing is flagged');
    check(Capsule::table('tblsahdevcli_incident_events')->where('incident_id', $inc->id)->where('body', 'Active → Monitoring. All server checks are back at 10:25.')->exists(), 'the move is logged');

    Carbon::setTestNow($t0->copy()->addMinutes(30));
    Engine::apply($server, $tel());
    Carbon::setTestNow($t0->copy()->addMinutes(40));
    Engine::apply($server, $tel());
    $all = $incidents();
    check(count($all) === 1 && $all[0]->status === 'Active' && $openedPushes() === 4
        && Capsule::table('tblsahdevcli_staff_alerts')->where('kind', 'opened')->where('title', 'like', '% is back: %')->count() === 2,
        'failing again within Monitoring reopens the same incident, and everyone with access hears that it is back');
    Capsule::table('tblsahdevcli_incidents')->where('id', $all[0]->id)->update(['status' => 'Resolved']);
    Carbon::setTestNow($t0->copy()->addMinutes(45));
    Engine::apply($server, $tel());
    check(count($incidents()) === 1, 'staff closing it while the checks still fail does not open another one');
    Carbon::setTestNow($t0->copy()->addMinutes(50));
    Engine::apply($server, $up);
    Carbon::setTestNow($t0->copy()->addMinutes(55));
    Engine::apply($server, $tel());
    Carbon::setTestNow($t0->copy()->addMinutes(65));
    Engine::apply($server, $tel());
    check(count($incidents()) === 2 && $incidents()[1]->status === 'Active' && $openedPushes() === 6, 'a check that recovers and fails again opens a new incident');

    // 4. Staff forms: templates, rules, apply to servers, one server's choice.
    $res = Rules::handlePost(['monitor_action' => 'template_new', 'name' => 'Mail servers'], 'dhruval');
    $mail = Capsule::table(Rules::TEMPLATES)->where('name', 'Mail servers')->first();
    check($res['ok'] && $mail && Capsule::table(Rules::RULES)->where('template_id', $mail->id)->count() === count(Rules::DEFAULT_RULES), 'a new template starts as a copy of the default');
    $diskRule = Capsule::table(Rules::RULES)->where('template_id', $mail->id)->where('kind', 'disk')->where('action', 'incident')->first();
    $res = Rules::handlePost(['monitor_action' => 'rule_save', 'id' => $diskRule->id, 'kind' => 'disk', 'pattern' => '*', 'threshold' => '90', 'for_minutes' => '5', 'rule_action' => 'incident', 'severity' => 'Critical'], 'dhruval');
    $d = Capsule::table(Rules::RULES)->where('id', $diskRule->id)->first();
    check($res['ok'] && (float) $d->threshold === 90.0 && (int) $d->for_minutes === 5 && $d->severity === 'Critical' && $d->updated_by === 'dhruval', 'a rule is edited in its template');
    check(!Rules::handlePost(['monitor_action' => 'rule_save', 'id' => 0, 'template_id' => $mail->id, 'kind' => 'disk', 'pattern' => '*', 'threshold' => '0', 'rule_action' => 'incident', 'severity' => 'High'], 'dhruval')['ok'], 'a disk rule needs a limit');
    check(!Rules::handlePost(['monitor_action' => 'rule_save', 'id' => 0, 'template_id' => $mail->id, 'kind' => 'service', 'pattern' => 'exim', 'rule_action' => 'explode', 'severity' => 'High'], 'dhruval')['ok'], 'an unknown action is refused');
    $res = Rules::handlePost(['monitor_action' => 'rule_save', 'id' => 0, 'template_id' => $mail->id, 'kind' => 'service', 'pattern' => 'exim', 'threshold' => '55', 'for_minutes' => '3', 'rule_action' => 'incident', 'severity' => 'Critical'], 'dhruval');
    $ex = Capsule::table(Rules::RULES)->where('template_id', $mail->id)->where('pattern', 'exim')->first();
    check($res['ok'] && $ex && $ex->comparison === 'problem' && $ex->threshold === null, 'a service rule is added (no limit: down or up)');
    $res = Rules::handlePost(['monitor_action' => 'assign', 'template_id' => $mail->id, 'server_ids' => ['7', '8']], 'dhruval');
    check($res['ok'] && Rules::assignments([7, 8, 9]) === [7 => (int) $mail->id, 8 => (int) $mail->id, 9 => (int) $std->id], 'a template is applied to several servers; others keep the default');
    check(Rules::resolve(['kind' => 'disk', 'name' => '/', 'state' => 'ok', 'value' => 91], Rules::rulesFor(8))['action'] === 'incident'
        && Rules::resolve(['kind' => 'disk', 'name' => '/', 'state' => 'ok', 'value' => 91], Rules::rulesFor(9))['action'] === 'warning', 'its rules reach every server that uses it, and only those');
    $res = Rules::handlePost(['monitor_action' => 'override', 'server_id' => 8, 'kind' => 'service', 'name' => 'exim', 'rule_action' => 'ignore'], 'dhruval');
    check($res['ok'] && Rules::resolve(['kind' => 'service', 'name' => 'exim', 'state' => 'problem', 'value' => null], Rules::rulesFor(8))['action'] === 'ignore'
        && Rules::resolve(['kind' => 'service', 'name' => 'exim', 'state' => 'problem', 'value' => null], Rules::rulesFor(7))['action'] === 'incident', 'one server can ignore a service its template watches');
    Rules::handlePost(['monitor_action' => 'override', 'server_id' => 8, 'kind' => 'service', 'name' => 'exim', 'rule_action' => 'incident'], 'dhruval');
    check(Capsule::table(Rules::RULES)->where('server_id', 8)->count() === 1, 'changing the choice replaces it');
    Rules::handlePost(['monitor_action' => 'override', 'server_id' => 8, 'kind' => 'disk', 'name' => '/backup', 'rule_action' => 'warning'], 'dhruval');
    $bk = Capsule::table(Rules::RULES)->where('server_id', 8)->where('pattern', '/backup')->first();
    check($bk && $bk->comparison === 'gte' && (float) $bk->threshold === 85.0, 'a disk choice keeps the limit of the matching template rule');
    Rules::handlePost(['monitor_action' => 'override', 'server_id' => 8, 'kind' => 'service', 'name' => 'exim', 'rule_action' => 'template'], 'dhruval');
    check(!Capsule::table(Rules::RULES)->where('server_id', 8)->where('pattern', 'exim')->exists(), 'Follow template removes the choice');
    check(!Rules::handlePost(['monitor_action' => 'template_delete', 'id' => $std->id], 'dhruval')['ok'], 'the default template cannot be deleted');
    check(Rules::handlePost(['monitor_action' => 'rule_delete', 'id' => $ex->id], 'dhruval')['ok'] && !Capsule::table(Rules::RULES)->where('id', $ex->id)->exists(), 'a rule is removed');
    $res = Rules::handlePost(['monitor_action' => 'template_delete', 'id' => $mail->id], 'dhruval');
    check($res['ok'] && Rules::assignments([7, 8]) === [7 => (int) $std->id, 8 => (int) $std->id] && !Capsule::table(Rules::RULES)->where('template_id', $mail->id)->exists(), 'deleting a template moves its servers to the default');
    Rules::handlePost(['monitor_action' => 'template_new', 'name' => 'VPS nodes'], 'dhruval');
    $vps = Capsule::table(Rules::TEMPLATES)->where('name', 'VPS nodes')->first();
    check(Rules::handlePost(['monitor_action' => 'template_default', 'id' => $vps->id], 'dhruval')['ok'] && Rules::defaultTemplateId() === (int) $vps->id && Capsule::table(Rules::TEMPLATES)->where('is_default', 1)->count() === 1, 'another template can become the default');
    Rules::handlePost(['monitor_action' => 'template_rename', 'id' => $vps->id, 'name' => '<b>VPS</b>'], 'dhruval');

    // 5. The page: escaped names, templates with their rules, servers and their checks, forms only for managers.
    $servers = [(object) ['server_id' => 7, 'server_name' => 'web07', 'server_type' => 'cpanel'], (object) ['server_id' => 9, 'server_name' => 'db09', 'server_type' => 'plesk']];
    $html = Page::render(['action_url' => 'x#sdvMonitoringRules', 'csrf' => '<input type="hidden" name="token" value="t" />', 'can_manage' => true, 'servers' => $servers]);
    check(strpos($html, '<b>VPS</b>') === false && strpos($html, '&lt;b&gt;VPS&lt;/b&gt;') !== false, 'template names are escaped');
    check(strpos($html, 'Standard hosting') !== false && strpos($html, '>Default</span>') !== false && strpos($html, 'Databases services') !== false && strpos($html, 'Any other service') !== false, 'templates list their rules in plain words');
    check(strpos($html, 'name="monitor_action" value="assign"') !== false && strpos($html, 'name="server_ids[]" value="7" form="sdvMonBulk"') !== false, 'servers can be ticked and given a template');
    check(strpos($html, 'id="sdvMonAll"') !== false && strpos($html, "sdvMonPick('other');\">Other (2)</button>") !== false && strpos($html, 'data-role="other"') !== false
        && strpos($html, 'name="monitor_action" value="test_many"') !== false && strpos($html, 'name="monitor_action" value="compare"') !== false, 'one bar: tick all or a whole role, then test, combine or apply a template (6.9.17)');
    check(strpos($html, '<details class="ic-more ic-rules-template" id="sdvMonTpl') !== false && strpos($html, '<details class="ic-more" id="sdvMonRoles"') !== false
        && strpos($html, '<h4 style="margin-top: 0;">Servers</h4>') < strpos($html, '<h4>Templates</h4>'), 'servers come first; templates and role templates fold away until opened');
    check(strpos($html, 'Off (not watched by the panel)') !== false && strpos($html, 'Not checked yet') !== false, 'each server shows its checks, or that none ran yet');
    check(strpos($html, 'Template: Open incident when down for 10 min (Critical)') !== false, 'the rule in force is shown per check');
    check(strpos($html, 'min="0" max="100" value="80"') !== false && strpos($html, 'max="100" value="8"') === false, 'whole-number limits are shown whole (80, not 8)');
    check(strpos($html, 'name="monitor_action" value="override"') !== false && strpos($html, '>Follow template</option>') !== false, 'each check can be set for this server');
    $view = Page::render(['action_url' => 'x', 'csrf' => '', 'can_manage' => false, 'servers' => $servers]);
    check(strpos($view, '<form') === false && strpos($view, 'Standard hosting') !== false, 'view-only staff see the rules without forms');

    // 6. Templates by role (6.4): own template, then the role's, then the default; template 0 restores the role's.
    $vpsId = (int) $vps->id;
    $stdId = (int) $std->id;
    Capsule::table(Rules::TEMPLATES)->where('id', $vpsId)->update(['is_default' => 0]);
    Capsule::table(Rules::TEMPLATES)->where('id', $stdId)->update(['is_default' => 1]);
    foreach ([7 => 'root', 9 => 'reseller', 11 => 'vps_node', 12 => 'auto'] as $sid => $role) {
        Capsule::table('tblsahdevcli_server_telemetry')->updateOrInsert(['server_id' => $sid], ['server_role' => $role, 'monitor_template_id' => null]);
    }
    $res = Rules::handlePost(['monitor_action' => 'role_save', 'roles' => ['root' => $vpsId, 'reseller' => '0', 'bogus' => $vpsId]], 'dhruval');
    $d = Rules::assignmentDetail([7, 9, 11, 12]);
    check($res['ok'] && $d[7] === ['template' => $vpsId, 'via' => 'role', 'role' => 'root'] && $d[9]['via'] === 'default' && $d[12]['role'] === 'other', 'a role template reaches its servers; unknown roles count as other: ' . json_encode($d));
    check(Capsule::table(Rules::ROLE_TEMPLATES)->count() === 1, 'only known roles are saved');
    Rules::handlePost(['monitor_action' => 'assign', 'template_id' => $stdId, 'server_ids' => [7]], 'dhruval');
    check(Rules::assignmentDetail([7])[7]['via'] === 'server' && Rules::assignments([7])[7] === $stdId, 'a server\'s own template wins over its role');
    Rules::handlePost(['monitor_action' => 'assign', 'template_id' => 0, 'server_ids' => [7]], 'dhruval');
    check(Rules::assignmentDetail([7])[7] === ['template' => $vpsId, 'via' => 'role', 'role' => 'root'], '"Use role template" clears the server\'s own template');

    // 7. Custom checks: forms, the rule each carries, {host}, the address guard, and the engine.
    check(!Rules::handlePost(['monitor_action' => 'custom_save', 'template_id' => $vpsId, 'type' => 'port', 'label' => 'SMTP', 'target' => '{host}', 'rule_action' => 'incident', 'severity' => 'High'], 'dhruval')['ok'], 'a port check needs a port');
    check(!Rules::handlePost(['monitor_action' => 'custom_save', 'template_id' => $vpsId, 'type' => 'http', 'label' => 'Site', 'target' => 'ftp://x', 'rule_action' => 'incident', 'severity' => 'High'], 'dhruval')['ok'], 'a web check needs http or https');
    check(!Rules::handlePost(['monitor_action' => 'custom_save', 'template_id' => $vpsId, 'type' => 'ping', 'label' => 'Gw', 'target' => 'a b;rm', 'rule_action' => 'incident', 'severity' => 'High'], 'dhruval')['ok'], 'a host target allows only hostname characters');
    $res = Rules::handlePost(['monitor_action' => 'custom_save', 'template_id' => $vpsId, 'type' => 'port', 'label' => 'SMTP', 'target' => '{host}', 'port' => '25', 'for_minutes' => '5', 'rule_action' => 'incident', 'severity' => 'Critical'], 'dhruval');
    check($res['ok'] && !Rules::handlePost(['monitor_action' => 'custom_save', 'template_id' => $vpsId, 'type' => 'port', 'label' => 'SMTP', 'target' => '{host}', 'port' => '465', 'rule_action' => 'incident', 'severity' => 'High'], 'dhruval')['ok'], 'a custom check is added; its name is unique in its template');
    $smtp = Capsule::table(Rules::CUSTOM)->where('label', 'SMTP')->first();
    $own = Rules::rulesFor(7);
    $synthetic = array_values(array_filter($own, function ($r) { return $r->kind === 'custom'; }));
    check(count($synthetic) === 1 && $synthetic[0]->pattern === 'SMTP' && $synthetic[0]->action === 'incident' && $synthetic[0]->severity === 'Critical' && (int) $synthetic[0]->for_minutes === 5, 'a custom check carries its own rule');
    check(Rules::resolve(['kind' => 'custom', 'name' => 'SMTP', 'state' => 'problem', 'value' => null], Rules::rulesFor(9))['action'] === 'none', 'servers on other templates do not run it');
    SahdevCloud\Lib\MonitorProbes::$runner = function ($c, $target) { return ['state' => $target === 'srv7.example' ? 'problem' : 'ok', 'detail' => "target {$target}", 'method' => 'stub']; };
    $probe = SahdevCloud\Lib\MonitorProbes::run($smtp, 'srv7.example');
    check($probe['state'] === 'problem' && $probe['detail'] === 'target srv7.example', '{host} becomes each server\'s hostname');
    SahdevCloud\Lib\MonitorProbes::$runner = null;
    foreach (['127.0.0.1', '169.254.169.254', 'localhost', '::1', '224.0.0.1', '0.0.0.0'] as $bad) {
        check(SahdevCloud\Lib\MonitorProbes::resolve($bad)['refused'] !== null, "{$bad} is refused as a target");
    }
    check(SahdevCloud\Lib\MonitorProbes::resolve('10.0.0.5')['refused'] === null && SahdevCloud\Lib\MonitorProbes::resolve('8.8.8.8')['ips'] === ['8.8.8.8'], 'LAN and public addresses are allowed');
    check(SahdevCloud\Lib\MonitorProbes::run((object) ['type' => 'port', 'target' => '127.0.0.1', 'port' => 22, 'expect' => ''], 'x')['state'] === 'unknown', 'a refused target is not tested and stays unknown');

    $srv12 = (object) ['id' => 12, 'name' => 'mx12'];
    Capsule::table('tblsahdevcli_server_telemetry')->where('server_id', 12)->update(['server_role' => 'root']);
    $withCustom = function ($state) use ($smtp) { return ['is_reachable' => true, 'error' => null, 'services' => [], 'disks' => [], 'stats' => [],
        'custom' => [['id' => $smtp->id, 'label' => 'SMTP', 'type' => 'port', 'state' => $state, 'detail' => 'port 25 closed', 'method' => 'TCP']]]; };
    Carbon::setTestNow($t0->copy()->addHours(3));
    $out = Engine::apply($srv12, $withCustom('problem'));
    check(in_array("Check 'SMTP' failed (TCP: port 25 closed)", $out['flagged_system_warnings'], true), 'a failing custom check waits its minutes as a warning: ' . json_encode($out));
    Carbon::setTestNow($t0->copy()->addHours(3)->addMinutes(5));
    $out = Engine::apply($srv12, $withCustom('problem'));
    $mx = Capsule::table('tblsahdevcli_incidents')->where('cluster_key', 'server_12')->first();
    check($mx && $mx->title === 'mx12: SMTP failed' && $mx->severity === 'Critical', 'after its minutes it opens the server\'s incident with its own severity: ' . json_encode($mx));
    Rules::handlePost(['monitor_action' => 'override', 'server_id' => 12, 'kind' => 'custom', 'name' => 'SMTP', 'rule_action' => 'ignore'], 'dhruval');
    check(Rules::resolve(['kind' => 'custom', 'name' => 'SMTP', 'state' => 'problem', 'value' => null], Rules::rulesFor(12))['action'] === 'ignore', 'one server can ignore a template\'s custom check');
    Rules::handlePost(['monitor_action' => 'override', 'server_id' => 12, 'kind' => 'custom', 'name' => 'SMTP', 'rule_action' => 'template'], 'dhruval');

    // 8. Honest data: keys never recorded, WHM refusals are not successes, Test now writes nothing.
    $redacted = SahdevCloud\Lib\ServerTelemetryService::redact('https://h:4085/index.php?api=json&apikey=SECRET1&apipass=SECRET2&act=vs&token=SECRET3');
    check(strpos($redacted, 'SECRET') === false && strpos($redacted, 'act=vs') !== false, 'test calls are recorded without keys: ' . $redacted);
    $whm = new ReflectionMethod(SahdevCloud\Lib\ServerTelemetryService::class, 'whmAnswer');
    $whm->setAccessible(true);
    SahdevCloud\Lib\ServerTelemetryService::$trace = [['call' => 'servicestatus', 'code' => 200, 'ms' => 5, 'ok' => true, 'error' => '', 'bytes' => 80]];
    $denied = $whm->invoke(null, ['ok' => true, 'data' => json_encode(['metadata' => ['result' => 0, 'reason' => 'Access denied']]), 'error' => null], 'API token');
    check($denied['ok'] === false && !empty($denied['denied']) && $denied['error'] === 'WHM: Access denied', 'WHM "Access denied" inside an HTTP 200 answer is a refusal');
    check(SahdevCloud\Lib\ServerTelemetryService::$trace[0]['answer'] === 'WHM: Access denied' && SahdevCloud\Lib\ServerTelemetryService::$trace[0]['auth'] === 'API token', 'the refusal shows in Test now');
    check($whm->invoke(null, ['ok' => true, 'data' => json_encode(['metadata' => ['result' => 1], 'data' => []]), 'error' => null], 'password')['ok'] === true, 'a normal answer passes');
    SahdevCloud\Lib\ServerTelemetryService::$trace = null;

    $S->create('tblservers', function ($t) { $t->increments('id'); foreach (['name', 'hostname', 'ipaddress', 'type', 'username', 'password', 'accesshash', 'secure', 'port'] as $c) { $t->text($c)->nullable(); } $t->integer('disabled')->default(0); });
    Capsule::table('tblservers')->insert(['id' => 13, 'name' => 'wz13', 'hostname' => '', 'ipaddress' => '', 'type' => 'webuzo']);
    Capsule::table('tblsahdevcli_server_telemetry')->updateOrInsert(['server_id' => 13], ['server_role' => 'root', 'monitor_template_id' => null]);
    SahdevCloud\Lib\MonitorProbes::$runner = function ($c, $target) { return ['state' => 'problem', 'detail' => 'port 25 closed', 'method' => 'stub']; };
    $rowsBefore = Capsule::table(Rules::CHECKS)->count();
    $incBefore = Capsule::table('tblsahdevcli_incidents')->count();
    $test = SahdevCloud\Lib\ServerTelemetryService::testServer(13);
    SahdevCloud\Lib\MonitorProbes::$runner = null;
    $byName = [];
    foreach ($test['checks'] as $c) { $byName[$c['name']] = $c; }
    check($test['ok'] && $test['server'] === 'wz13' && in_array('Port 80/443 only (no panel API for this server type yet)', $test['sources'], true), 'Test now says what can be read: ' . json_encode($test['sources']));
    check(isset($byName['SMTP']) && $byName['SMTP']['verdict'] === 'Opens an incident after 5 more min', 'it says what the rules would do: ' . json_encode($byName['SMTP'] ?? null));
    check(Capsule::table(Rules::CHECKS)->count() === $rowsBefore && Capsule::table('tblsahdevcli_incidents')->count() === $incBefore, 'Test now saves nothing and opens no incident');
    check(SahdevCloud\Lib\ServerTelemetryService::detectServerRole((object) ['type' => 'webuzo', 'username' => 'root']) === 'webuzo', 'Webuzo servers get their own role');

    // 9. A whole cPanel poll on canned WHM answers (6.4.1): the API token is refused with HTTP 403 and the password
    // works, as on the owner's Kaiser server. The token is tried once, every later call uses the password, staff are
    // told, and CPU count and memory come from ServerInformation (WHM API 1 has no system_information).
    $ok = function ($data) { return json_encode(['metadata' => ['result' => 1, 'reason' => 'OK'], 'data' => $data]); };
    $calls = [];
    SahdevCloud\Lib\ServerTelemetryService::$curl = function ($url, $headers) use (&$calls, $ok) {
        $calls[] = $url;
        if (strpos(implode("\n", $headers), 'Authorization: Basic') === false && strpos(implode("\n", $headers), 'whm root:ABCDEFGHIJKLMNOPQRSTUVWXYZ012345') === false) {
            return ['', 403, ''];
        }
        $fn = preg_replace('~^.*/json-api/([a-z_]+).*$~', '$1', $url);
        switch ($fn) {
            case 'systemloadavg': return [$ok(['one' => '9.6', 'five' => '8.0', 'fifteen' => '7.5']), 200, ''];
            case 'myprivs': return [$ok(['privileges' => [['all' => 1]]]), 200, ''];
            case 'listaccts': return [$ok(['acct' => [['user' => 'alice', 'domain' => 'a.example', 'diskused' => '10M', 'disklimit' => '100M']]]), 200, ''];
            case 'servicestatus': return [$ok(['service' => [['name' => 'mysql', 'installed' => 1, 'monitored' => 1, 'running' => 0], ['name' => 'httpd', 'installed' => 1, 'monitored' => 1, 'running' => 1]]]), 200, ''];
            case 'uapi_cpanel': return [$ok(['uapi' => ['status' => 1, 'data' => [['name' => 'CPU Count', 'type' => 'metric', 'value' => '8'], ['name' => 'Memory Used', 'type' => 'device', 'value' => '44.12%'], ['name' => 'Swap', 'type' => 'device', 'value' => '0.73%'], ['name' => 'httpd', 'type' => 'service', 'value' => 'up']]]]), 200, ''];
            // The real WHM answers: partitions come from getdiskusage (sizes in kilobytes); get_disk_usage is the
            // per-account quota list, which the poll asked by mistake until 6.10.70 and so never saw a disk.
            case 'getdiskusage': return [$ok(['partition' => [['mount' => '/home', 'percentage' => 91, 'total' => 1073741824, 'used' => 977105060]]]), 200, ''];
            case 'get_disk_usage': return [$ok(['accounts' => [['user' => 'alice', 'blocks_used' => 10240, 'blocks_limit' => null]]]), 200, ''];
        }
        return [json_encode(['metadata' => ['result' => 0, 'reason' => "Unknown app (\"{$fn}\") requested for this version (1) of the API."]]), 200, ''];
    };
    Capsule::table('tblservers')->insert(['id' => 14, 'name' => 'kaiser', 'hostname' => 'cp14.example', 'ipaddress' => '', 'type' => 'cpanel', 'username' => 'root', 'password' => 'pw', 'accesshash' => 'OLDTOKEN', 'secure' => 'on', 'port' => '2087']);
    $cp = SahdevCloud\Lib\ServerTelemetryService::testServer(14);
    // 6.4.2: WHMCS keeps the token encrypted like the password; decrypted, it works from the first call.
    Capsule::table('tblservers')->insert(['id' => 15, 'name' => 'kaiser2', 'hostname' => 'cp15.example', 'ipaddress' => '', 'type' => 'cpanel', 'username' => 'root', 'password' => 'pw', 'accesshash' => 'ENCRYPTEDTOKEN', 'secure' => 'on', 'port' => '2087']);
    $before = count($calls);
    $cp15 = SahdevCloud\Lib\ServerTelemetryService::testServer(15);
    SahdevCloud\Lib\ServerTelemetryService::$curl = null;
    check(count($calls) - $before === 6 && $cp15['calls'][0]['auth'] === 'API token (decrypted)' && !array_filter($cp15['notes'], function ($n) { return strpos($n, 'API token') === 0; }),
        'a token WHMCS stores encrypted is decrypted and works from the first call: ' . json_encode(array_column($cp15['calls'], 'auth')));
    check(SahdevCloud\Lib\ServerTelemetryService::whmTokens('OLDTOKEN') === ['API token' => 'OLDTOKEN'] && SahdevCloud\Lib\ServerTelemetryService::whmTokens('') === [], 'a plain token is used as stored');
    $calls = array_slice($calls, 0, $before);
    $tokenTries = array_filter($cp['calls'], function ($c) { return strpos((string) ($c['auth'] ?? ''), 'API token') === 0; });
    check(count($calls) === 8 && count($tokenTries) === 2, 'the refused token is tried once (two header forms), then only the password: ' . count($calls) . ' calls');
    check(strpos(implode(' ', $cp['notes']), 'API token: WHM refused the token saved for this server in WHMCS (HTTP 403), so Sahdev used the saved password') === 0, 'staff are told the token was refused: ' . json_encode($cp['notes']));
    check($cp['access'] === 'root (all privileges)' && $cp['sources'] === ['WHM API as root (all privileges): load, accounts, services, CPU count, memory, disks'], 'what can be read: ' . json_encode($cp['sources']));
    check(count(array_filter($calls, function ($u) { return strpos($u, 'system_information') !== false; })) === 0
        && count(array_filter($cp['calls'], function ($c) { return strpos((string) ($c['answer'] ?? ''), '8 CPUs, memory 44.12%') !== false; })) === 1, 'CPU count and memory come from ServerInformation, and Test now shows them');
    $cpChecks = [];
    foreach ($cp['checks'] as $c) { $cpChecks[$c['key']] = $c; }
    check(($cpChecks['load']['value'] ?? null) === 1.2 && ($cpChecks['memory']['value'] ?? null) === 44.12 && ($cpChecks['swap']['value'] ?? null) === 0.73, 'load per CPU, memory and swap become checks: ' . json_encode([$cpChecks['load'] ?? null, $cpChecks['memory'] ?? null]));
    check(($cpChecks['service:mysql']['state'] ?? '') === 'problem' && ($cpChecks['disk:/home']['value'] ?? null) === 91.0, 'services and disks as before');
    check(($cpChecks['disk:/home']['detail'] ?? '') === '91% (931.8G / 1T)', 'disk sizes from WHM kilobytes: ' . ($cpChecks['disk:/home']['detail'] ?? ''));
    check(SahdevCloud\Lib\ServerTelemetryService::serverInformation(json_encode(['data' => ['uapi' => ['data' => ['result' => ['data' => [['name' => 'CPU Count', 'value' => '4']]]]]]])) === ['cpu_count' => 4], 'a nested UAPI answer is read too');

    $html = Page::render(['action_url' => 'x', 'csrf' => '', 'can_manage' => true, 'servers' => $servers, 'test' => $test]);
    check(strpos($html, 'Test now: wz13') !== false && strpos($html, 'nothing saved, no incident opened') !== false && strpos($html, 'Opens an incident after 5 more min') !== false, 'the test result shows on the page');
    check(strpos($html, 'name="action"') === false && strpos($html, 'name="rule_action"') !== false, 'no form field is named action: the addon reads that name to pick the page (6.4.0 bug)');
    check(strpos($html, 'Templates by server role') !== false && strpos($html, 'name="roles[root]"') !== false && strpos($html, 'Role template (removes the server') !== false, 'roles can be given templates');
    check(strpos($html, 'Custom checks') !== false && strpos($html, 'name="monitor_action" value="custom_save"') !== false && strpos($html, 'value="SMTP"') !== false, 'custom checks can be added and edited');
    check(strpos($html, 'value="test"') !== false && strpos($html, '(from role)') !== false, 'each server has Test now and shows where its template comes from');

    // 10. Build a template from servers: compare their checks (common first), decide per check, save and apply.
    foreach ([7 => 'web07', 9 => 'db09', 12 => 'mx12'] as $sid => $nm) {
        Capsule::table('tblservers')->insert(['id' => $sid, 'name' => $nm, 'hostname' => '', 'ipaddress' => '', 'type' => 'cpanel']);
    }
    check(!Rules::compare([])['ok'] && !Rules::compare([], 'plesk')['ok'], 'nothing ticked, or a role nobody has, says so');
    $cmp = Rules::compare([7, 12, 999]);
    check($cmp['ok'] && $cmp['total'] === 2 && array_keys($cmp['servers']) === [7, 12], 'unknown or disabled servers are left out');
    $byKey = [];
    foreach ($cmp['rows'] as $r) { $byKey[$r['kind'] . ':' . $r['name']] = $r; }
    check($cmp['rows'][0]['kind'] === 'reachable' && $cmp['rows'][0]['count'] === 2 && !isset($byKey['custom:SMTP']), 'checks on all servers come first; custom checks stay with their template');
    check(($byKey['service:mysql']['count'] ?? 0) === 1 && $byKey['service:mysql']['category'] === 'database' && $byKey['service:mysql']['suggest']['rule_action'] === 'incident' && $byKey['service:mysql']['suggest']['severity'] === 'Critical', 'each check says where it is and what the default template does: ' . json_encode($byKey['service:mysql'] ?? null));
    check((float) $byKey['disk:/home']['suggest']['threshold'] === 95.0 && $byKey['disk:/home']['suggest']['rule_action'] === 'incident', 'a disk suggests the default template\'s incident limit');
    $roleCmp = Rules::compare([], 'root');
    check($roleCmp['ok'] && in_array(7, array_keys($roleCmp['servers']), true) && !in_array(9, array_keys($roleCmp['servers']), true), 'a whole role can be compared at once');
    $rows = [
        ['kind' => 'service', 'name' => 'mysql', 'rule_action' => 'ignore', 'severity' => 'Low', 'for_minutes' => '10'],
        ['kind' => 'service', 'name' => 'httpd', 'rule_action' => 'incident', 'severity' => 'Critical', 'for_minutes' => '3'],
        ['kind' => 'disk', 'name' => '/home', 'rule_action' => 'warning', 'severity' => 'Medium', 'threshold' => '80', 'for_minutes' => '10'],
        ['kind' => 'reachable', 'name' => 'Server reachable', 'rule_action' => 'fallback', 'severity' => 'High', 'for_minutes' => '10'],
    ];
    $bad = $rows;
    $bad[2]['threshold'] = '0';
    $tplCount = Capsule::table(Rules::TEMPLATES)->count();
    check(!Rules::handlePost(['monitor_action' => 'template_from_servers', 'name' => 'Web pair', 'server_ids' => [7, 12], 'rows' => $bad, 'apply' => '1'], 'dhruval')['ok']
        && Capsule::table(Rules::TEMPLATES)->count() === $tplCount, 'a bad row stops the save before anything is written');
    $res = Rules::handlePost(['monitor_action' => 'template_from_servers', 'name' => 'Web pair', 'server_ids' => [7, 12], 'rows' => $rows, 'apply' => '1'], 'dhruval');
    $pair = Capsule::table(Rules::TEMPLATES)->where('name', 'Web pair')->first();
    check($res['ok'] && $pair && Rules::assignments([7, 12, 9]) === [7 => (int) $pair->id, 12 => (int) $pair->id, 9 => Rules::defaultTemplateId()], 'the template is saved and applied to the compared servers only: ' . $res['message']);
    check(Capsule::table(Rules::RULES)->where('template_id', $pair->id)->whereIn('pattern', ['mysql', 'httpd', '/home'])->count() === 3
        && Capsule::table(Rules::RULES)->where('template_id', $pair->id)->count() === 3 + Capsule::table(Rules::RULES)->where('template_id', Rules::defaultTemplateId())->whereNull('server_id')->count(), 'one exact rule per decided row, plus the default template\'s general rules');
    $r7 = Rules::rulesFor(7);
    $act = function ($kind, $name, $value = null) use ($r7) { return Rules::resolve(['kind' => $kind, 'name' => $name, 'state' => 'problem', 'value' => $value], $r7)['action']; };
    check($act('service', 'mysql') === 'ignore' && $act('service', 'httpd') === 'incident' && $act('disk', '/home', 82) === 'warning' && $act('service', 'exim') === 'incident' && $act('reachable', 'Server reachable') === 'incident',
        'the servers follow the decisions; new or left-out checks follow the general rules');
    check(!Rules::handlePost(['monitor_action' => 'template_from_servers', 'name' => 'Web pair', 'server_ids' => [7], 'rows' => $rows], 'dhruval')['ok'], 'a template name is used once');
    $cmpHtml = Page::render(['action_url' => 'x', 'csrf' => '', 'can_manage' => true, 'servers' => $servers, 'compare' => Rules::compare([7, 12])]);
    check(strpos($cmpHtml, 'Combined checks of 2 server(s)') !== false && strpos($cmpHtml, 'On all 2 servers') !== false && strpos($cmpHtml, 'Only on some servers') !== false
        && strpos($cmpHtml, 'name="rows[0][rule_action]"') !== false && strpos($cmpHtml, 'value="template_from_servers"') !== false && strpos($cmpHtml, 'name="action"') === false, 'the comparison shows on the page with a save form');
    check(strpos($cmpHtml, 'last poll') !== false && strpos($cmpHtml, 'tested just now') === false && strpos($cmpHtml, 'name="target_template"') !== false
        && strpos($cmpHtml, '<option value="0">a new template</option>') !== false, 'a last-poll table says so and saves into a new template by default');

    // 10b. Test ticked and combine (6.9.17): live answers replace the last poll; a server that fails or runs out of time
    // keeps its last poll and says why; the picked template fills in the suggestions; saving into it writes only changes.
    $fake = function ($sid) {
        if ($sid === 12) {
            return ['ok' => true, 'reachable' => false, 'error' => 'timed out', 'checks' => []];
        }
        return ['ok' => true, 'reachable' => true, 'error' => '', 'checks' => [
            ['kind' => 'reachable', 'name' => 'Server reachable', 'state' => 'ok', 'value' => null],
            ['kind' => 'service', 'name' => 'httpd', 'state' => 'ok', 'value' => null],
            ['kind' => 'service', 'name' => 'redis', 'state' => 'problem', 'value' => null],
            ['kind' => 'disk', 'name' => '/home', 'state' => 'ok', 'value' => 64.0],
            ['kind' => 'custom', 'name' => 'SMTP', 'state' => 'ok', 'value' => null]]];
    };
    check(!Rules::testAndCompare([])['ok'], 'testing nothing says so');
    $live = Rules::testAndCompare([7, 12, 999], (int) $pair->id, $fake);
    $lk = [];
    $on7 = [];
    foreach ($live['rows'] as $r) {
        $lk[$r['kind'] . ':' . $r['name']] = $r;
        if (isset($r['on'][7])) { $on7[] = $r['kind'] . ':' . $r['name']; }
    }
    sort($on7);
    check($live['ok'] && $live['tested'] === 1 && $live['total'] === 2 && $live['servers'][7]['live'] && !$live['servers'][12]['live']
        && strpos(implode(' ', $live['servers'][12]['notes']), 'Not reachable in the test (timed out). Its last poll is shown.') !== false, 'one server tested live; the one that did not answer keeps its last poll and says why: ' . json_encode($live['servers']));
    check($on7 === ['disk:/home', 'reachable:Server reachable', 'service:httpd', 'service:redis'] && $lk['service:redis']['on'][7]['state'] === 'problem' && (float) $lk['disk:/home']['on'][7]['value'] === 64.0,
        'the live answers replace the server\'s last poll, custom checks left out: ' . json_encode($on7));
    check($live['template_id'] === (int) $pair->id && $lk['service:httpd']['suggest']['severity'] === 'Critical' && $lk['service:httpd']['suggest']['for_minutes'] === 3
        && $lk['disk:/home']['suggest']['rule_action'] === 'warning' && (float) $lk['disk:/home']['suggest']['threshold'] === 80.0, 'the picked template fills in the suggestions');
    $late = Rules::testAndCompare([7, 12], 0, $fake, -1.0);
    $boom = Rules::testAndCompare([7], 0, function () { throw new \RuntimeException('no route'); });
    check($late['tested'] === 0 && strpos(implode(' ', $late['servers'][7]['notes']), 'ran out of time') !== false && $late['template_id'] === 0
        && $boom['tested'] === 0 && strpos(implode(' ', $boom['servers'][7]['notes']), 'The test failed (no route)') !== false, 'a server left out by the time limit, or whose test breaks, says so');
    $liveHtml = Page::render(['action_url' => 'x', 'csrf' => '', 'can_manage' => true, 'servers' => $servers, 'compare' => $live]);
    check(strpos($liveHtml, '1 tested live just now, nothing saved') !== false && strpos($liveHtml, 'tested just now)') !== false && strpos($liveHtml, '<option value="' . (int) $pair->id . '" selected>template Web pair') !== false,
        'the combined table says what was tested live and saves into the picked template');

    $tplCount = Capsule::table(Rules::TEMPLATES)->count();
    $pairCount = Capsule::table(Rules::RULES)->where('template_id', $pair->id)->count();
    $rows2 = [
        ['kind' => 'service', 'name' => 'httpd', 'rule_action' => 'incident', 'severity' => 'Critical', 'for_minutes' => '3'],
        ['kind' => 'disk', 'name' => '/home', 'rule_action' => 'warning', 'severity' => 'Medium', 'threshold' => '80', 'for_minutes' => '10'],
        ['kind' => 'service', 'name' => 'redis', 'rule_action' => 'warning', 'severity' => 'Low', 'for_minutes' => '5'],
        ['kind' => 'service', 'name' => 'mysql', 'rule_action' => 'incident', 'severity' => 'High', 'for_minutes' => '10'],
        ['kind' => 'load', 'name' => 'Load', 'rule_action' => 'fallback', 'severity' => 'High', 'for_minutes' => '10'],
    ];
    check(!Rules::handlePost(['monitor_action' => 'template_from_servers', 'target_template' => 9999, 'rows' => $rows2], 'dhruval')['ok']
        && !Rules::handlePost(['monitor_action' => 'template_from_servers', 'target_template' => 0, 'name' => '', 'rows' => $rows2], 'dhruval')['ok'], 'an unknown template, or a new one without a name, is refused');
    $res = Rules::handlePost(['monitor_action' => 'template_from_servers', 'target_template' => (int) $pair->id, 'name' => 'ignored', 'server_ids' => [9], 'rows' => $rows2, 'apply' => '1'], 'dhruval');
    $r9 = Rules::rulesFor(9);
    $act9 = function ($kind, $name) use ($r9) { return Rules::resolve(['kind' => $kind, 'name' => $name, 'state' => 'problem', 'value' => null], $r9)['action']; };
    check($res['ok'] && Capsule::table(Rules::TEMPLATES)->count() === $tplCount && Capsule::table(Rules::RULES)->where('template_id', $pair->id)->count() === $pairCount + 1
        && strpos($res['message'], 'Template "Web pair" updated with 2 rule(s). 2 row(s) already matched') === 0, 'saving into a template writes only the changed rows, no new template: ' . $res['message']);
    check(Rules::assignments([9]) === [9 => (int) $pair->id] && $act9('service', 'mysql') === 'incident' && $act9('service', 'redis') === 'warning' && $act9('service', 'httpd') === 'incident',
        'the template now says what was chosen, and server 9 follows it');


    // 11. A warning alerts everyone with Incident access once per episode (6.5.0): memory over 95% for 15 minutes.
    $srv21 = (object) ['id' => 21, 'name' => 'mail21'];
    $mem = function ($v) { return ['is_reachable' => true, 'error' => null, 'services' => [], 'disks' => [], 'stats' => ['memory_used_percent' => $v]]; };
    $warnPushes = function () { return array_values(array_filter(Push::$alerts, function ($a) { return ($a[2]['kind'] ?? '') === 'warning' && $a[2]['server_id'] === '21'; })); };
    $tw = $t0->copy()->addHours(5);
    Carbon::setTestNow($tw);
    Engine::apply($srv21, $mem(96));
    Carbon::setTestNow($tw->copy()->addMinutes(10));
    Engine::apply($srv21, $mem(97));
    check(!$warnPushes(), 'a warning younger than its minutes alerts nobody yet');
    Carbon::setTestNow($tw->copy()->addMinutes(15));
    Engine::apply($srv21, $mem(96));
    $w = $warnPushes();
    check(count($w) === 2 && $w[0][0] === 'Warning on mail21: memory 96% used' && $w[0][2]['incident_id'] === '' && strpos($w[0][2]['link'], 'tab=warnings') !== false, 'after its minutes, each admin with access gets one warning: ' . json_encode($w));
    Carbon::setTestNow($tw->copy()->addMinutes(20));
    Engine::apply($srv21, $mem(96));
    check(count($warnPushes()) === 2, 'the same warning is not sent again');
    Carbon::setTestNow($tw->copy()->addMinutes(25));
    Engine::apply($srv21, $mem(50));
    Carbon::setTestNow($tw->copy()->addMinutes(30));
    Engine::apply($srv21, $mem(96));
    Carbon::setTestNow($tw->copy()->addMinutes(45));
    Engine::apply($srv21, $mem(96));
    check(count($warnPushes()) === 4, 'after the check was fine, a new warning alerts again');
    check(!Capsule::table('tblsahdevcli_incidents')->where('cluster_key', 'server_21')->exists(), 'a warning opens no incident');
    check(!SahdevCloud\Lib\ModuleLogger::$warnings, 'no warnings logged: ' . json_encode(SahdevCloud\Lib\ModuleLogger::$warnings));

    // 12. 6.9.17: an ignored or vanished check stops warning; staff close a warning; the status page leaves out what staff hide.
    if (!$S->hasTable('tbladdonmodules')) {
        $S->create('tbladdonmodules', function ($t) { $t->string('module'); $t->string('setting'); $t->text('value')->nullable(); });
    }
    foreach (['dismissed', 'dismissed_by', 'status_page_skip'] as $col) {
        check($S->hasColumn(Rules::CHECKS, $col), "checks keep {$col}");
    }
    $srv31 = (object) ['id' => 31, 'name' => 'vps31'];
    $svc = function (array $list) {
        return ['is_reachable' => true, 'error' => null, 'disks' => [], 'stats' => [],
            'services' => array_map(function ($name, $status) { return ['name' => $name, 'status' => $status, 'details' => '', 'monitored' => true]; }, array_keys($list), $list)];
    };
    $row = function ($key) { return Capsule::table(Rules::CHECKS)->where('server_id', 31)->where('check_key', $key)->first(); };
    $post = function (array $p) { return Rules::handlePost($p + ['server_id' => 31], 'asha'); };
    $t12 = $t0->copy()->addDays(2);
    $now = ['crond' => 'critical', 'nscd' => 'critical', 'rsyslogd' => 'critical', 'SSH (port 22)' => 'ok'];
    Carbon::setTestNow($t12);
    Engine::apply($srv31, $svc(['sshd' => 'critical'] + $now));
    check($row('service:sshd')->level === 'warning' && $row('service:crond')->level === 'warning', 'stopped system services warn');
    // The panel stops listing sshd (it reports "SSH (port 22)" since 6.4.0): kept for a day, then it stops warning.
    Carbon::setTestNow($t12->copy()->addMinutes(5));
    Engine::apply($srv31, $svc($now));
    check($row('service:sshd')->level === 'warning', 'a check the panel stopped listing keeps its state for a day');
    Carbon::setTestNow($t12->copy()->addHours(25));
    $out = Engine::apply($srv31, $svc($now));
    check($row('service:sshd')->level === 'none' && !in_array('sshd down', $out['flagged_system_warnings'], true), 'after a day unseen it stops warning (the sshd that warned for days)');
    $page31 = function () {
        return Page::render(['action_url' => 'x', 'csrf' => '<input type="hidden" name="token" value="t" />', 'can_manage' => true,
            'servers' => [(object) ['server_id' => 31, 'server_name' => 'vps31', 'server_type' => 'cpanel']]]);
    };
    check(strpos($page31(), 'Not reported since') !== false, 'the page says when a vanished check was last seen');
    // Ignore takes effect at once, also for a check the panel no longer lists.
    Capsule::table(Rules::CHECKS)->where('server_id', 31)->where('check_key', 'service:sshd')->update(['level' => 'warning', 'level_since' => $t12, 'last_seen_at' => Carbon::now()]);
    $res = $post(['monitor_action' => 'override', 'kind' => 'service', 'name' => 'crond', 'rule_action' => 'ignore']);
    check($res['ok'] && $row('service:crond')->level === 'none', 'Ignore on this server stops the warning at once, without waiting for a poll');
    $res = $post(['monitor_action' => 'override', 'kind' => 'service', 'name' => 'sshd', 'rule_action' => 'ignore']);
    check($res['ok'] && $row('service:sshd')->level === 'none', 'Ignore also stops a check the panel no longer lists');
    // Unknown answers keep their problem: a rule save does not clear them.
    Capsule::table(Rules::CHECKS)->where('server_id', 31)->where('check_key', 'reachable')->update(['state' => 'unknown', 'level' => 'incident', 'level_since' => Carbon::now(), 'alerted' => 0]);
    Engine::refresh();
    check($row('reachable')->level === 'incident', 'a check whose last answer was unknown keeps its level on refresh');
    Capsule::table(Rules::CHECKS)->where('server_id', 31)->where('check_key', 'reachable')->update(['state' => 'ok', 'level' => 'none', 'level_since' => null]);

    // Resolved: closed now, stays closed while it still fails, warns again only after it was fine.
    $res = $post(['monitor_action' => 'check_dismiss', 'check_key' => 'service:nscd', 'how' => 'resolved']);
    $r = $row('service:nscd');
    check($res['ok'] && $r->level === 'none' && $r->dismissed === 'resolved' && $r->dismissed_by === 'asha' && (int) $r->status_page_skip === 0, 'staff close a warning as resolved');
    check(SahdevCloud\Lib\StatusPageSync::voids() === [], 'resolved leaves the status page history alone');
    Carbon::setTestNow($t12->copy()->addHours(26));
    $out = Engine::apply($srv31, $svc($now));
    check($row('service:nscd')->level === 'none' && $row('service:nscd')->dismissed === 'resolved' && !in_array('nscd down', $out['flagged_system_warnings'], true), 'a closed warning stays closed while the check still fails');
    check(strpos($page31(), '>Resolved</span>') !== false, 'the page shows it was closed as resolved');
    Carbon::setTestNow($t12->copy()->addHours(27));
    Engine::apply($srv31, $svc(['nscd' => 'ok'] + $now));
    check($row('service:nscd')->dismissed === null, 'when the check is fine again the close is forgotten');
    Carbon::setTestNow($t12->copy()->addHours(28));
    Engine::apply($srv31, $svc($now));
    check($row('service:nscd')->level === 'warning', 'failing again after that warns again');
    // False positive: closed, kept off the status page, and its time queued to come off the history.
    $since = (string) $row('service:rsyslogd')->level_since;
    $res = $post(['monitor_action' => 'check_dismiss', 'check_key' => 'service:rsyslogd', 'how' => 'false_positive']);
    $v = SahdevCloud\Lib\StatusPageSync::voids();
    check($res['ok'] && $row('service:rsyslogd')->dismissed === 'false_positive' && (int) $row('service:rsyslogd')->status_page_skip === 1, 'staff close a warning as a false positive');
    check(count($v) === 1 && $v[0]['key'] === 'server:31' && $v[0]['from'] === Carbon::parse($since)->utc()->toIso8601String() && $v[0]['to'] === Carbon::now()->utc()->toIso8601String(),
        'its time is queued for the status page history: ' . json_encode($v));
    $res = $post(['monitor_action' => 'check_dismiss', 'check_key' => 'service:rsyslogd', 'how' => 'resolved']);
    check(!$res['ok'], 'a check with no open warning cannot be closed again');
    Capsule::table(Rules::CHECKS)->where('server_id', 31)->where('check_key', 'service:nscd')->update(['alerted' => 1]);
    check(!$post(['monitor_action' => 'check_dismiss', 'check_key' => 'service:nscd', 'how' => 'resolved'])['ok'], 'an incident is not closed here');
    Capsule::table(Rules::CHECKS)->where('server_id', 31)->where('check_key', 'service:nscd')->update(['alerted' => 0]);
    // Hide from the status page: the admin still sees the warning, the status page sees a working server.
    $srvRow = [(object) ['server_id' => 31, 'server_name' => 'vps31', 'server_type' => 'cpanel', 'is_monitored' => 1, 'is_reachable' => 1,
        'server_stats_json' => json_encode(['flagged_system_warnings' => ['nscd down', 'sshd down']])]];
    $state = function ($statusPage) use ($srvRow) { return SahdevCloud\Lib\IncidentServersPage::summary($srvRow, $statusPage)[0]; };
    check($state(false)['state'] === 'warn' && $state(false)['text'] === '1 warning', 'the admin counts the stored checks, not a stale poll list: ' . json_encode($state(false)));
    Carbon::setTestNow($t12->copy()->addHours(29));
    $res = $post(['monitor_action' => 'check_status_page', 'check_key' => 'service:nscd', 'skip' => 1]);
    check($res['ok'] && (int) $row('service:nscd')->status_page_skip === 1 && count(SahdevCloud\Lib\StatusPageSync::voids()) === 2, 'hiding a warning from the status page also queues its time so far');
    check($state(false)['state'] === 'warn' && $state(true)['state'] === 'ok', 'hidden: the admin still sees the warning, the status page a working server');
    check(strpos($page31(), 'Count on status page') !== false && strpos($page31(), 'Not on status page') !== false, 'the page offers to count it again');
    $post(['monitor_action' => 'check_status_page', 'check_key' => 'service:nscd', 'skip' => 0]);
    check($state(true)['state'] === 'warn', 'counted again, the status page sees the warning');
    check(strpos($page31(), 'name="monitor_action" value="check_dismiss"') !== false && strpos($page31(), 'name="how" value="false_positive"') !== false, 'the page offers Resolved and False positive on an open warning');
    check(!SahdevCloud\Lib\ModuleLogger::$warnings, 'no warnings logged in the 6.9.17 checks: ' . json_encode(SahdevCloud\Lib\ModuleLogger::$warnings));

    // 6.9.32: the check history. A short failure is logged and says why it opened no incident; a long one opens the
    // incident with the failed checks as its evidence; the status page shows a server down only once WHMCS has that incident.
    $L = SahdevCloud\Lib\ServerCheckLog::class;
    $L::ensureSchema();
    check($S->hasTable($L::TABLE), 'the check history table is created');
    $arjun = (object) ['id' => 40, 'name' => 'arjun'];
    $need = (int) Rules::resolve(['kind' => 'reachable', 'name' => 'Server reachable', 'state' => 'problem', 'value' => null], Rules::rulesFor(40))['rule']->for_minutes;
    check($need >= 4, 'the reachability rule waits some minutes: ' . $need);
    $down = ['is_reachable' => false, 'error' => 'Connection timed out after 20001 milliseconds', 'elapsed_ms' => 20012, 'services' => [], 'disks' => [], 'stats' => []];
    $upTel = ['is_reachable' => true, 'error' => '', 'elapsed_ms' => 840, 'services' => [], 'disks' => [], 'stats' => []];
    $hist = function () use ($L) { return $L::rows(40, 100); };
    $arjunInc = function () { return Capsule::table('tblsahdevcli_incidents')->where('cluster_key', 'server_40')->get()->all(); };
    $tRow = function ($reach) { return [(object) ['server_id' => 40, 'server_name' => 'arjun', 'server_type' => 'virtualizor', 'server_role' => 'vps', 'hostname' => 'arjun.example', 'ipaddress' => '',
        'is_monitored' => 1, 'is_reachable' => $reach ? 1 : 0, 'server_load' => null, 'accounts_data_json' => null, 'server_stats_json' => null, 'reachability_error' => $reach ? '' : 'Connection timed out',
        'last_polled_at' => Carbon::now()->format('Y-m-d H:i:s')]]; };
    $b0 = Carbon::parse('2026-12-08 19:04:22');
    Carbon::setTestNow($b0);
    Engine::apply($arjun, $down);
    $h = $hist();
    check(count($h) === 1 && $h[0]->event === 'problem' && (int) $h[0]->response_ms === 20012
        && strpos($L::words($h[0]), 'Not reachable: Connection timed out after 20001 milliseconds (gave up after 20.0 s). An incident opens if it lasts ' . $need . ' min') === 0,
        'a failed check is logged with its error and how long Sahdev waited: ' . json_encode($h));
    check(SahdevCloud\Lib\IncidentServersPage::summary($tRow(false))[0]['text'] === 'Offline' && SahdevCloud\Lib\IncidentServersPage::summary($tRow(false), true)[0]['text'] !== 'Offline',
        'not confirmed yet: the admin sees it offline, the status page does not');
    Carbon::setTestNow($b0->copy()->addMinutes(2));
    Engine::apply($arjun, $upTel);
    $h = $hist();
    check(!$arjunInc() && $h[0]->event === 'cleared' && $h[0]->note === "It failed 1 check from 19:04 and passed at 19:06, before the rule's {$need} min, so no incident was opened.",
        'a short failure says why it opened no incident: ' . json_encode($h[0]));
    check(strpos($L::words($h[0]), 'Reachable again (answered in 0.8 s). It failed 1 check') === 0, 'in plain words: ' . $L::words($h[0]));

    $b1 = Carbon::parse('2026-12-08 21:00:00');
    for ($m = 0; $m < $need; $m += 2) {
        Carbon::setTestNow($b1->copy()->addMinutes($m));
        Engine::apply($arjun, $down);
    }
    check(!$arjunInc(), 'nothing opens before the rule\'s minutes');
    $failed = array_filter($hist(), function ($r) { return $r->event === 'failed'; });
    check(count($failed) === count(range(2, $need - 1, 2)) && strpos(reset($failed)->note, 'Failing since 21:00; an incident opens at ' . $b1->copy()->addMinutes($need)->format('H:i')) === 0,
        'each failed check while it is being confirmed is logged: ' . json_encode(array_values($failed)));
    Carbon::setTestNow($b1->copy()->addMinutes($need));
    Engine::apply($arjun, $down);
    $inc = $arjunInc();
    check(count($inc) === 1 && $inc[0]->severity === 'Critical' && $inc[0]->status === 'Active', 'after the rule\'s minutes the incident opens: ' . json_encode($inc));
    $h = $hist();
    check($h[0]->event === 'incident' && (int) $h[0]->incident_id === (int) $inc[0]->id && $h[0]->note === 'Incident ' . $inc[0]->incident_num . " opened after {$need} min.",
        'the history links the incident: ' . json_encode($h[0]));
    $ev = (string) Capsule::table('tblsahdevcli_incident_events')->where('incident_id', $inc[0]->id)->where('body', 'like', 'Server check log that confirmed it:%')->value('body');
    check(strpos($ev, "\n21:00:00 Not reachable: Connection timed out after 20001 milliseconds (gave up after 20.0 s)") !== false && strpos($ev, "\n21:02:00 Not reachable") !== false
        && substr_count($ev, "\n") === count($failed) + 2, 'the incident timeline carries the failed checks that confirmed it: ' . $ev);
    check(SahdevCloud\Lib\IncidentServersPage::summary($tRow(false), true)[0]['text'] === 'Offline', 'confirmed: now the status page shows it down too');
    Carbon::setTestNow($b1->copy()->addMinutes($need + 2));
    Engine::apply($arjun, $upTel);
    $h = $hist();
    check($h[0]->event === 'recovered' && $h[0]->note === 'Back after ' . ($need + 2) . ' min.' && strpos($L::words($h[0]), 'Reachable again (answered in 0.8 s)') === 0, 'the recovery is logged: ' . json_encode($h[0]));
    $login = ['is_reachable' => false, 'error' => 'Authentication rejected (check the API password)', 'services' => [], 'disks' => [], 'stats' => []];
    Carbon::setTestNow($b1->copy()->addMinutes($need + 4));
    Engine::apply($arjun, $login);
    Carbon::setTestNow($b1->copy()->addMinutes($need + 6));
    Engine::apply($arjun, $login);
    check(count(array_filter($hist(), function ($r) { return $r->event === 'unknown'; })) === 1 && count($arjunInc()) === 1, 'a failed panel login is logged once, as unknown, and opens nothing');
    $html = $L::html([(object) ['server_id' => 40, 'check_key' => 'reachable', 'kind' => 'reachable', 'name' => 'Server reachable', 'event' => 'problem', 'value' => null,
        'detail' => '<b>bad</b>', 'note' => '', 'response_ms' => null, 'incident_id' => null, 'at' => '2026-12-08 19:04:22']]);
    check(strpos($html, '&lt;b&gt;bad&lt;/b&gt;') !== false && strpos($html, '<b>bad') === false && strpos($html, 'ic-pill is-bad">Problem</span>') !== false, 'the history is escaped: ' . $html);
    $card = SahdevCloud\Lib\IncidentServersPage::render(['action_url' => 'x', 'csrf' => '', 'servers' => $tRow(true), 'can_manage' => false, 'can_access_server' => false]);
    check(strpos($card, '<summary>Check history <span class="ic-meta ic-num">' . count($hist()) . '</span>') !== false && strpos($card, '>No incident</span>') !== false
        && strpos($card, '>Incident</span>') !== false, 'the Servers tab shows each server\'s check history');
    Capsule::table($L::TABLE)->insert(['server_id' => 40, 'check_key' => 'reachable', 'kind' => 'reachable', 'name' => 'x', 'event' => 'problem', 'at' => Carbon::now()->subDays(91)->format('Y-m-d H:i:s')]);
    $before = Capsule::table($L::TABLE)->count();
    check($L::prune() === 1 && Capsule::table($L::TABLE)->count() === $before - 1, 'history older than 90 days is dropped');
    check(!SahdevCloud\Lib\ModuleLogger::$warnings, 'no warnings logged in the 6.9.32 checks: ' . json_encode(SahdevCloud\Lib\ModuleLogger::$warnings));
    // 20. Reliability: what a poll must never read as "fine", and what must always reach staff.
    $STS = 'SahdevCloud\Lib\ServerTelemetryService';
    $cpRow = function (int $id, int $port) { return (object) ['id' => $id, 'name' => 'cp' . $id, 'hostname' => '127.0.0.1', 'ipaddress' => '', 'type' => 'cpanel',
        'username' => 'root', 'password' => 'pw', 'accesshash' => '', 'secure' => 'on', 'port' => (string) $port]; };
    $listen = stream_socket_server('tcp://127.0.0.1:0', $en, $es);
    $openPort = (int) substr(strrchr((string) stream_socket_get_name($listen, false), ':'), 1);
    $tmp = stream_socket_server('tcp://127.0.0.1:0', $en, $es);
    $closedPort = (int) substr(strrchr((string) stream_socket_get_name($tmp, false), ':'), 1);
    fclose($tmp);

    // The port probes are silenced with @ in the code; this harness turns even those into exceptions.
    set_error_handler(function () { return true; });
    // A server that does not answer is down, not "login failed": one call, the real error, state "problem".
    $n = 0;
    $STS::$curl = function () use (&$n) { $n++; return [false, 0, 'Failed to connect to 127.0.0.1: Connection refused']; };
    $dead = $STS::collect($cpRow(50, $closedPort));
    check($n === 1 && $dead['is_reachable'] === false && strpos((string) $dead['error'], 'Connection refused') !== false && ($dead['unwatched'] ?? '') === ''
        && Engine::checks($dead)[0]['state'] === 'problem', 'a cPanel server that does not answer is down after one call: ' . json_encode([$n, $dead['error']]));

    // WHM refuses every login while its port answers: the server is up and NOT watched (never "reachable, fine").
    $STS::$curl = function () { return ['', 403, '']; };
    $locked = $STS::collect($cpRow(51, $openPort));
    check($locked['is_reachable'] === true && strpos((string) $locked['unwatched'], 'Authentication rejected') === 0 && Engine::checks($locked)[0]['state'] === 'unknown'
        && strpos(implode(' ', $locked['notes']), 'Not watched: ') !== false, 'a refused WHM login reads as not watched: ' . json_encode($locked['unwatched'] ?? null));

    // Real servicestatus rows: WHM leaves "running" out for a service it does not watch. Inodes and decimals count.
    $STS::$curl = function ($url) use ($ok) {
        $fn = preg_replace('~^.*/json-api/([a-z_]+).*$~', '$1', $url);
        switch ($fn) {
            case 'systemloadavg': return [$ok(['one' => '0.00', 'five' => '0.01', 'fifteen' => '0.05']), 200, ''];
            case 'myprivs': return [$ok(['privileges' => [['all' => 1]]]), 200, ''];
            case 'servicestatus': return [$ok(['service' => [
                ['name' => 'clamd', 'display_name' => 'ClamAV', 'installed' => 1, 'enabled' => 0, 'monitored' => 0],
                ['name' => 'mysql', 'installed' => 1, 'enabled' => 1, 'monitored' => 1, 'running' => 0],
                ['name' => 'httpd', 'installed' => 1, 'enabled' => 1, 'monitored' => 1, 'running' => 1]]]), 200, ''];
            case 'getdiskusage': return [$ok(['partition' => [
                ['mount' => '/', 'percentage' => '97.5', 'total' => 1048576, 'used' => 1022361, 'inodes_ipercentage' => 12],
                ['mount' => '/home', 'percentage' => 40, 'total' => 1048576, 'used' => 419430, 'inodes_ipercentage' => 99]]]), 200, ''];
        }
        return [$ok([]), 200, ''];
    };
    $real = $STS::collect($cpRow(52, $openPort));
    $svc = array_column($real['services'], null, 'name');
    $dsk = array_column($real['disks'], null, 'mount');
    $states = array_column(Engine::checks($real), 'state', 'key');
    check(($svc['clamd']['status'] ?? '') === 'off' && ($svc['clamd']['details'] ?? '') === 'not watched by WHM' && $states['service:clamd'] === 'off'
        && $svc['mysql']['status'] === 'critical' && $states['service:mysql'] === 'problem' && $svc['httpd']['status'] === 'ok',
        'a service WHM does not watch is "not watched", a watched one that stopped is down: ' . json_encode(array_column($real['services'], 'status', 'name')));
    check($dsk['/']['percent'] === 98 && $dsk['/home']['percent'] === 99 && strpos($dsk['/home']['details'], 'inodes') !== false && ($real['stats']['load_one'] ?? null) === 0.0,
        'decimals are rounded, a disk out of inodes counts as full, a load of 0 is kept: ' . json_encode([$dsk['/']['details'], $dsk['/home']['details']]));

    // Virtualizor, as its admin API documents it: adminapikey / adminapipass, act=manageserver, VPS list under "vs".
    $vUrls = [];
    $STS::$curl = function ($url) use (&$vUrls) {
        $vUrls[] = $url;
        if (strpos($url, 'adminapikey=KEY1') === false || strpos($url, 'adminapipass=PASS1') === false) {
            return ['<html><body>Login</body></html>', 200, ''];
        }
        if (strpos($url, 'act=manageserver') !== false) {
            return [json_encode(['title' => 'Manage Server', 'usage' => ['cpu' => ['percent' => 4.45], 'ram' => ['used' => 808, 'limit' => 1989, 'swap' => 2000, 'swap_used' => 500, 'percent' => 40.62],
                'disk' => ['/' => ['limit_gb' => 9.49, 'used_gb' => 9.15, 'percent' => 96.4], '/boot' => ['limit_gb' => 0.23, 'used_gb' => 0.05, 'percent' => 20.15]]]]), 200, ''];
        }
        return [json_encode(['vs' => ['1' => ['vpsid' => '1', 'hostname' => 'web01.example.com', 'ram' => '1024', 'space' => '20']], 'vs_count' => '1']), 200, ''];
    };
    $vRow = function (string $pass) { return (object) ['id' => 53, 'name' => 'node1', 'hostname' => '127.0.0.1', 'ipaddress' => '', 'type' => 'virtualizor', 'username' => 'KEY1', 'password' => $pass, 'accesshash' => '', 'port' => '']; };
    $node = $STS::collect($vRow('PASS1'));
    $vSigned = array_filter($vUrls, function ($u) { return preg_match('/[?&]apikey=([a-z0-9]{8})([a-f0-9]{32})(&|$)/', $u, $m) && $m[2] === md5('PASS1' . $m[1]); });
    check($vUrls && count($vSigned) === count($vUrls), 'every request to the node also carries the sign-in the WHMCS module sends (8 characters + md5 of password and them): ' . count($vSigned) . ' of ' . count($vUrls));
    $nd = array_column($node['disks'], null, 'mount');
    check($node['is_reachable'] === true && ($node['unwatched'] ?? 'x') === '' && $nd['/']['percent'] === 96 && $nd['/boot']['percent'] === 20 && $nd['/']['details'] === '96% (9.2G / 9.5G)'
        && $node['stats']['memory_used_percent'] === 40.62 && $node['stats']['swap_used_percent'] === 25.0 && $node['stats']['cpu_percent'] === 4.45
        && ($node['accounts']['vps_1']['domain'] ?? '') === 'web01.example.com' && !preg_grep('/:4082|act=server_stats/', $vUrls),
        'a Virtualizor node gives its real disk, memory, CPU and VPS list: ' . json_encode([$node['disks'], $node['stats'], $node['sources']]));
    check(strpos($STS::redact($vUrls[0]), 'PASS1') === false && strpos($STS::redact($vUrls[0]), 'KEY1') === false, 'the Virtualizor key and password never show in a call list');
    $wrong = $STS::collect($vRow('WRONG'));
    check($wrong['is_reachable'] === true && strpos((string) $wrong['unwatched'], 'not with API data') !== false && !$wrong['disks'] && Engine::checks($wrong)[0]['state'] === 'unknown',
        'a Virtualizor panel that does not accept the key is up and not watched: ' . json_encode($wrong['unwatched'] ?? null));
    // Seen live (6.10.72): a refused key gets an empty redirect to the login page, which read as "the API gave no answer".
    $STS::$curl = function () { return ['', 302, '']; };
    $redir = $STS::collect($vRow('PASS1'));
    check($redir['is_reachable'] === true && strpos((string) $redir['unwatched'], 'not with API data') !== false,
        'a Virtualizor panel that redirects to its login page is up and not watched, with the reason: ' . json_encode($redir['unwatched'] ?? null));
    // Seen live (6.10.73): a refusal comes as JSON with an "error" list. Its text is the reason, not the word "error".
    $STS::$curl = function () { return [json_encode(['error' => ['Your IP <b>is not</b> allowed']]), 200, '']; };
    $said = $STS::collect($vRow('PASS1'));
    check($said['is_reachable'] === true && strpos((string) $said['unwatched'], '(the panel said: Your IP is not allowed)') !== false,
        'a Virtualizor refusal shows what the panel said: ' . json_encode($said['unwatched'] ?? null));
    // Seen live (6.10.76): the panel locked its API after 5 refused logins, and a poll every 15 minutes kept it locked.
    // A refused login is asked again after LOGIN_RETRY_HOURS, or at once when the saved login changes.
    $vPanel = @stream_socket_server('tcp://127.0.0.1:4085'); // the port check must find the panel up
    $asked = 0;
    $STS::$curl = function () use (&$asked) { $asked++; return [json_encode(['error' => ['Invalid API key']]), 200, '']; };
    $t0 = Carbon::now();
    $STS::pollSingleServer($vRow('WRONG'));
    $first = $asked;
    Carbon::setTestNow($t0->copy()->addMinutes(15));
    $again = $STS::pollSingleServer($vRow('WRONG'));
    check($first > 0 && $asked === $first && $again['is_reachable'] === true && strpos((string) $again['unwatched'], 'the panel said: Invalid API key') !== false
        && strpos((string) $again['unwatched'], 'Sahdev asks the panel again at') !== false && Engine::checks($again)[0]['state'] === 'unknown',
        'a refused login is not asked again at the next poll: ' . json_encode([$first, $asked, $again['unwatched'] ?? null]));
    $STS::pollSingleServer($vRow('OTHER'));
    check($asked > $first, 'a changed login is tried at once');
    $mid = $asked;
    Carbon::setTestNow($t0->copy()->addMinutes(15 + $STS::LOGIN_RETRY_HOURS * 60 + 1));
    $STS::pollSingleServer($vRow('OTHER'));
    check($asked > $mid, 'the refused login is tried again after the wait');
    $STS::$curl = function ($url) { return strpos($url, 'act=manageserver') !== false ? [json_encode(['usage' => ['cpu' => ['percent' => 5]]]), 200, ''] : [json_encode(['vs' => []]), 200, '']; };
    Carbon::setTestNow($t0->copy()->addHours(2 * $STS::LOGIN_RETRY_HOURS + 1));
    $fine = $STS::pollSingleServer($vRow('OTHER'));
    $kept = json_decode((string) Capsule::table('tblsahdevcli_server_telemetry')->where('server_id', 53)->value('server_stats_json'), true);
    check(($fine['unwatched'] ?? 'x') === '' && empty($kept['login_refused']), 'a login that works again clears the wait');
    Carbon::setTestNow($t0);
    // 6.10.97: the same wait for cPanel/WHM. Each poll tried every saved login; a server that counts failed logins blocks WHMCS.
    $asked = 0;
    $STS::$curl = function () use (&$asked) { $asked++; return ['', 403, '']; };
    $wRow = function (string $pw, int $port) use ($cpRow) { $r = $cpRow(54, $port); $r->password = $pw; return $r; };
    $w1 = $STS::pollSingleServer($wRow('wrong', $openPort));
    $first = $asked;
    Carbon::setTestNow($t0->copy()->addMinutes(15));
    $w2 = $STS::pollSingleServer($wRow('wrong', $openPort));
    check($first > 0 && $asked === $first && $w2['is_reachable'] === true && strpos((string) $w2['unwatched'], 'Authentication rejected by WHM (Check API token / password). Sahdev asks the panel again at') === 0
        && Engine::checks($w2)[0]['state'] === 'unknown' && strpos((string) $w1['unwatched'], 'Sahdev asks') === false,
        'a login WHM refused is not sent again at the next poll: ' . json_encode([$first, $asked, $w2['unwatched'] ?? null]));
    $wNotes = (array) (json_decode((string) Capsule::table('tblsahdevcli_server_telemetry')->where('server_id', 54)->value('server_stats_json'), true)['notes'] ?? []);
    check(strpos(implode(' ', $wNotes), 'asks at once. The server answers on port') !== false && strpos(implode(' ', $wNotes), '..') === false, 'the note reads as sentences: ' . json_encode($wNotes));
    // The port closed while the login waits: the server is down, and that is said (the wait never hides an outage).
    $wDown = $STS::pollSingleServer($wRow('wrong', $closedPort));
    check($asked > $first && $wDown['is_reachable'] === false, 'a changed port is asked at once, and a server that is down reads as down');
    $STS::pollSingleServer($wRow('wrong', $openPort));
    $mid = $asked;
    $STS::pollSingleServer($wRow('wrong', $openPort));
    $STS::collect($wRow('wrong', $closedPort));
    check($asked > $mid, 'collect (Test now) asks at once, with no wait');
    $mid = $asked;
    $STS::pollSingleServer($wRow('other', $openPort));
    check($asked > $mid, 'a changed WHM login is tried at once');
    $mid = $asked;
    Carbon::setTestNow($t0->copy()->addMinutes(15 + $STS::LOGIN_RETRY_HOURS * 60 + 1));
    $STS::pollSingleServer($wRow('other', $openPort));
    check($asked > $mid, 'the refused WHM login is tried again after the wait');
    $STS::$curl = function ($url) use ($ok) { return [$ok(strpos($url, 'systemloadavg') !== false ? ['one' => '0.10', 'five' => '0.10', 'fifteen' => '0.10'] : []), 200, '']; };
    Carbon::setTestNow($t0->copy()->addHours(2 * $STS::LOGIN_RETRY_HOURS + 1));
    $wFine = $STS::pollSingleServer($wRow('other', $openPort));
    $kept = json_decode((string) Capsule::table('tblsahdevcli_server_telemetry')->where('server_id', 54)->value('server_stats_json'), true);
    check(($wFine['unwatched'] ?? 'x') === '' && empty($kept['login_refused']), 'a WHM login that works again clears the wait');
    Carbon::setTestNow($t0);
    $vPanel = null;
    $STS::$curl = null;
    restore_error_handler();
    fclose($listen);

    // The engine. Disk limits of the default template here: warning from 90%, incident from 95%, each after 10 minutes.
    $disk = function ($pct, array $over = []) { return $over + ['is_reachable' => true, 'error' => null, 'load' => '1.00', 'accounts' => [],
        'services' => [['name' => 'httpd', 'status' => 'ok', 'details' => 'up']], 'disks' => [['mount' => '/', 'percent' => $pct, 'details' => $pct . '%']], 'stats' => []]; };
    $incOf = function (int $sid) { return Capsule::table('tblsahdevcli_incidents')->where('cluster_key', 'server_' . $sid)->orderBy('id')->get()->all(); };
    $rowOf = function (int $sid, string $key) { return Capsule::table(Rules::CHECKS)->where('server_id', $sid)->where('check_key', $key)->first(); };
    $alertsOf = function (int $sid, string $like) { return Capsule::table('tblsahdevcli_staff_alerts')->where('server_id', $sid)->where('title', 'like', $like)->count(); };
    $r0 = Carbon::parse('2026-12-10 09:00:00');
    $at = function (int $min) use ($r0) { Carbon::setTestNow($r0->copy()->addMinutes($min)); };

    // Not watched: staff hear it once after 30 minutes, and the Servers page never says OK.
    $s60 = (object) ['id' => 60, 'name' => 'quiet60'];
    $at(0); Engine::apply($s60, $disk(50));
    foreach ([5, 20] as $m) { $at($m); Engine::apply($s60, ['is_reachable' => true, 'error' => null, 'unwatched' => 'Authentication rejected by WHM', 'services' => [], 'disks' => [], 'stats' => []]); }
    check($alertsOf(60, 'Not watched: quiet60') === 0, 'a server that cannot be read is not reported before 30 minutes');
    foreach ([40, 55, 70] as $m) { $at($m); Engine::apply($s60, ['is_reachable' => true, 'error' => null, 'unwatched' => 'Authentication rejected by WHM', 'services' => [], 'disks' => [], 'stats' => []]); }
    check($alertsOf(60, 'Not watched: quiet60') === 2 && !$incOf(60), 'after 30 minutes everyone with access hears once that the server is not watched, and no incident opens');
    $at(80); Engine::apply($s60, $disk(50));
    check((int) $rowOf(60, 'reachable')->warned === 0, 'once it can be read again, a later silence is reported again');
    $facts = SahdevCloud\Lib\IncidentServersPage::facts((object) ['is_monitored' => 1, 'is_reachable' => 1, 'server_stats_json' => json_encode(['unwatched' => 'x']), 'last_polled_at' => Carbon::now()->format('Y-m-d H:i:s')]);
    $old = SahdevCloud\Lib\IncidentServersPage::facts((object) ['is_monitored' => 1, 'is_reachable' => 1, 'server_stats_json' => '{}', 'last_polled_at' => Carbon::now()->subHours(3)->format('Y-m-d H:i:s')]);
    check($facts['unwatched'] === 'x' && $facts['stale'] === false && $old['stale'] === true, 'the page knows a server that is not watched and a check that stopped running');
    // The server's own card (seen live, 6.10.72): never "Online, all fine" for a server that is not watched, or above a row marked Problem.
    $cardOf = function (array $stats) use ($tRow) { $r = $tRow(true); $r[0]->server_stats_json = json_encode($stats);
        return SahdevCloud\Lib\IncidentServersPage::render(['action_url' => 'x', 'csrf' => '', 'servers' => $r, 'can_manage' => false, 'can_access_server' => false]); };
    $svc = [['name' => 'panel', 'details' => 'port open', 'status' => 'ok'], ['name' => 'ssh', 'details' => 'port closed', 'status' => 'critical']];
    $c1 = $cardOf(['unwatched' => 'login <refused>', 'services' => $svc]);
    check(strpos($c1, 'is-warn">Not watched</span>') !== false && strpos($c1, 'Not watched: login &lt;refused&gt;') !== false && strpos($c1, 'are fine') === false && strpos($c1, 'is-ok">Online</span>') === false,
        'the card of a server that is not watched says so, with the reason');
    $c2 = $cardOf(['services' => $svc]);
    check(strpos($c2, 'No rule is failing. 1 of 2 rows below are marked') !== false && strpos($c2, 'are fine') === false, 'the card does not say all fine above a row marked Problem');
    check(strpos($cardOf(['services' => [$svc[0]]]), 'All 1 services and disks are fine.') !== false, 'the card still says all fine when every row is fine');
    // The headline (seen live, 6.10.83): "All clear" stood above a server that was not watched.
    $blind = $tRow(true); $blind[0]->server_stats_json = json_encode(['unwatched' => 'login refused']);
    $paused = $tRow(true); $paused[0]->server_stats_json = json_encode(['unwatched' => 'x']); $paused[0]->is_monitored = 0;
    check(SahdevCloud\Lib\IncidentServersPage::unwatchedCount(array_merge($blind, $tRow(true), $tRow(false), $paused)) === 1,
        'only a watched server that answers but cannot be read counts as not watched');
    $headOf = function (int $u, int $warnings = 0) { return SahdevCloud\Lib\IncidentCenterPage::head(['action_url' => 'x', 'csrf' => '', 'can_manage' => false, 'can_settings' => false, 'poll_ids' => [],
        'unwatched' => $u, 'counts' => ['no_lead' => 0, 'possible' => 0, 'open' => 0, 'warnings' => $warnings, 'recovering' => 0, 'incidents' => 0]]); };
    check(strpos($headOf(1), '1 server not watched') !== false && strpos($headOf(1), 'All clear') === false && strpos($headOf(2), '2 servers not watched') !== false,
        'the headline names servers that are not watched and does not say All clear');
    check(strpos($headOf(0), 'All clear') !== false && strpos($headOf(1, 2), '2 warnings') !== false, 'with every server read it still says All clear, and warnings keep their own headline');

    // A closed warning does not silence the incident when the same check gets worse.
    $s61 = (object) ['id' => 61, 'name' => 'grow61'];
    $at(0); Engine::apply($s61, $disk(92));
    $at(10); Engine::apply($s61, $disk(92));
    Capsule::table(Rules::CHECKS)->where('server_id', 61)->where('check_key', 'disk:/')->update(['dismissed' => 'resolved', 'level' => 'none', 'level_since' => null, 'warned' => 0]);
    $at(15); $o = Engine::apply($s61, $disk(92));
    check($o['flagged_system_warnings'] === [], 'a closed warning stays closed while the check stays at its warning level');
    $at(20); Engine::apply($s61, $disk(100));
    $at(31); Engine::apply($s61, $disk(100));
    check(count($incOf(61)) === 1 && $incOf(61)[0]->status === 'Active', 'the disk filling up after its warning was closed still opens the incident');

    // An incident stays open while the check sits at its warning level; a further failing check reaches everyone.
    $s62 = (object) ['id' => 62, 'name' => 'flap62'];
    $at(0); Engine::apply($s62, $disk(97));
    $at(10); Engine::apply($s62, $disk(97));
    $at(15); $o = Engine::apply($s62, $disk(93));
    check($incOf(62)[0]->status === 'Active' && (int) $rowOf(62, 'disk:/')->alerted === 1 && count($o['flagged_service_outages']) === 1,
        'falling from the incident limit to the warning limit is not "back to normal"');
    $at(16); Engine::apply($s62, $disk(93, ['services' => [['name' => 'mysql', 'status' => 'critical', 'details' => 'down', 'monitored' => true]]]));
    $at(27); Engine::apply($s62, $disk(93, ['services' => [['name' => 'mysql', 'status' => 'critical', 'details' => 'down', 'monitored' => true]]]));
    check(count($incOf(62)) === 1 && Capsule::table('tblsahdevcli_staff_alerts')->where('incident_id', $incOf(62)[0]->id)->where('kind', 'update')->where('title', 'like', '%another check failed')->count() === 2,
        'a further check failing on an open incident reaches everyone with access');
    $at(30); Engine::apply($s62, $disk(50, ['services' => [['name' => 'mysql', 'status' => 'ok', 'details' => 'up', 'monitored' => true]]]));
    check($incOf(62)[0]->status === 'Monitoring', 'it moves to Monitoring once every check is fine');

    // An incident that could not be written is tried again at the next poll.
    $s63 = (object) ['id' => 63, 'name' => 'retry63'];
    Capsule::schema()->rename('tblsahdevcli_incidents', 'tblsahdevcli_incidents_away');
    $at(0); Engine::apply($s63, $disk(97));
    $at(10); Engine::apply($s63, $disk(97));
    $logged = count(SahdevCloud\Lib\ModuleLogger::$warnings);
    Capsule::schema()->rename('tblsahdevcli_incidents_away', 'tblsahdevcli_incidents');
    check((int) $rowOf(63, 'disk:/')->alerted === 0 && $logged > 0, 'an incident that could not be written is logged and not marked as reported');
    SahdevCloud\Lib\ModuleLogger::$warnings = [];
    $at(12); Engine::apply($s63, $disk(97));
    check(count($incOf(63)) === 1, 'and the next poll opens it');

    // An incident that closed by itself while its checks had stopped running opens again when they still fail.
    Capsule::table('tblsahdevcli_incidents')->where('id', $incOf(63)[0]->id)->update(['last_ticket_at' => $r0->copy()->subDays(3)]);
    SahdevCloud\Lib\IncidentCenterService::autoClose();
    check($incOf(63)[0]->status === 'Resolved' && (int) $rowOf(63, 'disk:/')->alerted === 0, 'closing by itself forgets that the still-failing check was reported');
    $at(14); Engine::apply($s63, $disk(97));
    check(count($incOf(63)) === 2 && $incOf(63)[1]->status === 'Active', 'so the problem that is still there opens a new incident');

    // An incident opened from tickets is not "back" while the failing check still waits for its minutes.
    $s64 = (object) ['id' => 64, 'name' => 'wait64'];
    Capsule::table('tblsahdevcli_incidents')->insert(['incident_num' => 'INC-W64', 'title' => 'wait64 down', 'severity' => 'High', 'status' => 'Active', 'source' => 'server_check',
        'server_id' => 64, 'server_name' => 'wait64', 'cluster_key' => 'server_64', 'ticket_ids_json' => '[]', 'detected_at' => Carbon::now(), 'last_ticket_at' => Carbon::now(), 'created_at' => Carbon::now()]);
    $at(16); Engine::apply($s64, ['is_reachable' => false, 'error' => 'Connection refused', 'services' => [], 'disks' => [], 'stats' => []]);
    check($incOf(64)[0]->status === 'Active', 'an incident from tickets stays Active while the server check is still confirming the outage');

    // A failing service the panel no longer lists ends after a day; before, its incident stayed open for ever.
    $s65 = (object) ['id' => 65, 'name' => 'gone65'];
    $down = $disk(50, ['services' => [['name' => 'httpd', 'status' => 'ok', 'details' => 'up'], ['name' => 'mysql', 'status' => 'critical', 'details' => 'down', 'monitored' => true]]]);
    $at(0); Engine::apply($s65, $down);
    $at(10); Engine::apply($s65, $down);
    check(count($incOf(65)) === 1 && $incOf(65)[0]->status === 'Active', 'the failing service opened its incident');
    $at(2 * 1440); Engine::apply($s65, $disk(50));
    check((int) ($rowOf(65, 'service:mysql')->alerted ?? 0) === 0 && $incOf(65)[0]->status === 'Monitoring', 'a failing service the panel stopped listing ends after a day');
    check(!SahdevCloud\Lib\ModuleLogger::$warnings, 'no warnings logged in the reliability checks: ' . json_encode(SahdevCloud\Lib\ModuleLogger::$warnings));
    Carbon::setTestNow();
    echo "PASS: monitor engine ({$checks} checks: schema, default template, rule specificity, durations, unknown results, open, recover, reopen, push, staff forms, templates across servers, page, role templates, custom checks, target guard, key redaction, WHM refusals, Test now, WHM login order and ServerInformation, template from servers, test ticked and combine, warning alerts, vanished and ignored checks, closing warnings, status page hiding, check history and evidence, reliability: dead and unreadable servers, real panel answers, alerts that must not be lost)\n";
}
