<?php
/**
 * Incident Center 2 (6.5.0) on an in-memory SQLite database; never connects to WHMCS, Cloud or Firebase.
 * Covers people (I'm on it, lead, helpers, ask for help, leave), alerts per admin with phone push, reminders timed
 * from timestamps, ticket matching for server problems (strong, likely, weak, billing left out, staff removal sticks,
 * link, move, add by number), false positives with a rule change, publishing to the WHMCS status page and as an
 * announcement, and the pages (overview, warnings, detail, ticket card).
 * Needs illuminate/database (Sahdev Cloud's vendor/, or set SAHDEV_VENDOR) and pdo_sqlite:
 *
 *   SAHDEV_VENDOR=/path/to/vendor/autoload.php php scratch/test_incident_team.php
 */
namespace SahdevCloud\Lib {
    class ModuleLogger
    {
        public static $warnings = [];
        public static function warning($source, $message, $ticketId = null) { self::$warnings[] = $source . ': ' . $message; }
        public static function debug(...$a) {}
        public static function error(...$a) {}
        public static function log(...$a) {}
        public static $infos = [];
        public static function info($source, $message, $ticketId = null) { self::$infos[] = $source . ': ' . $message; }
    }
    class FirebasePushService
    {
        public static $sent = [];
        public static function isConfigured() { return true; }
        public static function getSettings() { return ['enabled' => true, 'notify_system_alerts' => true]; }
        public static function sendToAdmin($adminId, $title, $body, $data = [], $channel = '') { self::$sent[] = compact('adminId', 'title', 'body', 'data', 'channel'); return 1; }
    }
    class PermissionService
    {
        const PERM_INCIDENTS_MANAGE = 'incidents_manage';
        const PERM_SETTINGS_MANAGE = 'settings_manage';
        public static $allowed = [1, 2, 3];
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
    foreach (['IncidentPublic', 'IncidentCenterService', 'MonitorRules', 'ServerCheckLog', 'MonitorEngine', 'IncidentTickets', 'IncidentTeam', 'IncidentServersPage', 'IncidentCenterPage', 'IncidentFeed'] as $file) {
        $src = preg_replace('/^\s*require_once [^\n]*\n/m', '', file_get_contents($root . "/lib/{$file}.php"));
        eval('?>' . $src);
    }
    $api = [];
    function localAPI($cmd, $params) { global $api; $api[] = [$cmd, $params]; if ($cmd === 'AddAnnouncement') { WHMCS\Database\Capsule::table('tblannouncements')->insert(['id' => 77, 'title' => $params['title'], 'announcement' => $params['announcement']]); return ['result' => 'success', 'announcementid' => 77]; } return ['result' => 'error']; }

    use Carbon\Carbon;
    use SahdevCloud\Lib\FirebasePushService as Push;
    use SahdevCloud\Lib\IncidentCenterPage as Page;
    use SahdevCloud\Lib\IncidentCenterService as Center;
    use SahdevCloud\Lib\IncidentFeed as Feed;
    use SahdevCloud\Lib\IncidentTeam as Team;
    use SahdevCloud\Lib\IncidentTickets as Tickets;
    use SahdevCloud\Lib\MonitorRules as Rules;
    use SahdevCloud\Lib\SchemaManager;
    use WHMCS\Database\Capsule;

    $checks = 0;
    function check($ok, $msg) { global $checks; $checks++; if (!$ok) { fwrite(STDERR, "FAIL: {$msg}\n"); exit(1); } }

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
    $S->create('tbladmins', function ($t) { $t->increments('id'); foreach (['username', 'firstname', 'lastname'] as $c) { $t->text($c)->nullable(); } $t->integer('disabled')->default(0); });
    Capsule::table('tbladmins')->insert([['id' => 1, 'username' => 'dhruval', 'firstname' => 'Dhruval', 'lastname' => 'P'], ['id' => 2, 'username' => 'asha', 'firstname' => 'Asha', 'lastname' => 'R'],
        ['id' => 3, 'username' => 'ravi', 'firstname' => 'Ravi', 'lastname' => 'K'], ['id' => 4, 'username' => 'billing', 'firstname' => 'Bill', 'lastname' => 'Ing']]);
    Capsule::table('tbladmins')->insert(['id' => 5, 'username' => 'gone', 'firstname' => 'Old', 'lastname' => 'Staff', 'disabled' => 1]);
    $S->create('tbladdonmodules', function ($t) { $t->text('module'); $t->text('setting'); $t->text('value')->nullable(); });
    $S->create('tblsahdevcli_settings', function ($t) { $t->increments('id'); $t->integer('incident_quiet_hours')->default(6); $t->integer('incident_autoclose_hours')->default(24); });
    Capsule::table('tblsahdevcli_settings')->insert(['id' => 1]);
    $S->create('tbltickets', function ($t) { $t->increments('id'); foreach (['tid', 'did', 'userid', 'name', 'title', 'status', 'service', 'message', 'lastreply', 'date'] as $c) { $t->text($c)->nullable(); } });
    $S->create('tblclients', function ($t) { $t->increments('id'); $t->text('firstname')->nullable(); $t->text('lastname')->nullable(); });
    $S->create('tblticketstatuses', function ($t) { $t->increments('id'); $t->text('title'); $t->integer('sortorder')->default(0); $t->integer('showactive')->default(1); });
    foreach (['Open', 'Answered', 'Customer-Reply', 'Closed'] as $i => $st) { Capsule::table('tblticketstatuses')->insert(['title' => $st, 'sortorder' => $i, 'showactive' => $st === 'Closed' ? 0 : 1]); }
    $S->create('tblhosting', function ($t) { $t->increments('id'); $t->integer('userid'); $t->integer('server'); $t->text('domainstatus'); $t->text('domain')->nullable(); });
    $S->create('tblsahdevcli_sentiment', function ($t) { $t->increments('id'); $t->text('ticket_id')->nullable(); $t->text('ai_tags_json')->nullable(); });
    $S->create('tblnetworkissues', function ($t) { $t->increments('id'); foreach (['title', 'description', 'type', 'affecting', 'priority', 'status'] as $c) { $t->text($c)->nullable(); } $t->integer('server')->default(0); foreach (['startdate', 'enddate', 'lastupdate'] as $c) { $t->text($c)->nullable(); } });
    $S->create('tblservers', function ($t) { $t->increments('id'); $t->text('name'); });
    foreach ([7 => 'Kaiser', 8 => 'db08', 9 => 'web09'] as $sid => $nm) { Capsule::table('tblservers')->insert(['id' => $sid, 'name' => $nm]); }
    $S->create('tblannouncements', function ($t) { $t->increments('id'); $t->text('title')->nullable(); $t->text('announcement')->nullable(); });
    $pdo = Capsule::connection()->getPdo();
    $pdo->sqliteCreateFunction('GET_LOCK', function ($n, $w) { return 1; });
    $pdo->sqliteCreateFunction('RELEASE_LOCK', function ($n) { return 1; });

    // 1. Schema: people, linked tickets (back-filled from ticket_ids_json), alerts, the new incident columns.
    $t0 = Carbon::parse('2026-12-04 10:00:00');
    Carbon::setTestNow($t0);
    $legacy = Capsule::table('tblsahdevcli_incidents')->insertGetId(['incident_num' => 'INC-OLD', 'title' => 'Old surge', 'status' => 'Active', 'ticket_ids_json' => '[501,502]', 'detected_at' => $t0, 'created_at' => $t0]);
    SchemaManager::ensureIncidentCenterTables();
    Rules::ensureSchema();
    foreach (['tblsahdevcli_incident_people', 'tblsahdevcli_incident_tickets', 'tblsahdevcli_staff_alerts'] as $tb) {
        check($S->hasTable($tb), "table {$tb} is created");
    }
    foreach (['lead_admin_id', 'false_positive', 'network_issue_id', 'announcement_id'] as $col) {
        check($S->hasColumn('tblsahdevcli_incidents', $col), "incidents gain {$col}");
    }
    check($S->hasColumn(Rules::CHECKS, 'warned'), 'server checks remember a warning was sent');
    check(Capsule::table(Tickets::TABLE)->where('incident_id', $legacy)->where('state', 'linked')->count() === 2, 'tickets linked before 6.5 keep their place');
    Capsule::table('tblsahdevcli_incidents')->where('id', $legacy)->update(['status' => 'Resolved']);

    // 2. Alerts and people.
    check(Team::staffWithAccess() === [1, 2, 3], 'alerts go to active admins with Incident access only');
    $incId = Capsule::table('tblsahdevcli_incidents')->insertGetId(['incident_num' => 'INC-1', 'title' => 'Kaiser: disk /home 98% full', 'severity' => 'High', 'status' => 'Active', 'source' => 'server_check',
        'server_id' => 7, 'server_name' => 'Kaiser', 'cluster_key' => 'server_7', 'ticket_ids_json' => '[]', 'detected_at' => $t0, 'last_ticket_at' => $t0, 'created_at' => $t0]);
    $inc = function () use ($incId) { return Capsule::table('tblsahdevcli_incidents')->where('id', $incId)->first(); };
    check(Team::notify('opened', $inc(), null, Team::staffWithAccess(), 'New incident: Kaiser', 'disk full') === 3, 'one alert per admin');
    $p0 = Push::$sent[0];
    check($p0['adminId'] === 1 && $p0['channel'] === 'sahdev_system_channel' && $p0['data']['event_type'] === 'incident' && $p0['data']['incident_id'] === (string) $incId && $p0['data']['kind'] === 'opened'
        && strpos($p0['data']['link'], 'incident=' . $incId) !== false, 'the phone alert carries the incident id and a link: ' . json_encode($p0));
    check(count(Team::unseen(2)) === 1 && Capsule::table(Team::ALERTS)->whereNotNull('pushed_at')->count() === 3, 'alerts are stored per admin, marked as pushed');
    Team::markSeen(2);
    check(count(Team::unseen(2)) === 0 && count(Team::unseen(1)) === 1, 'seeing alerts is per admin');

    Push::$sent = [];
    $r = Team::join($incId, 1);
    $i = $inc();
    check($r['ok'] && (int) $i->lead_admin_id === 1 && $i->status === 'Investigating', 'the first "I\'m on it" leads and the incident becomes Being handled: ' . $r['message']);
    check(count(Push::$sent) === 2 && !in_array(1, array_column(Push::$sent, 'adminId'), true) && Push::$sent[0]['title'] === 'INC-1: Dhruval P is on it', 'the others hear who is on it');
    check(Center::label($inc()) === 'Being handled', 'staff see "Being handled"');
    check(Team::join($incId, 1)['message'] === 'You are already handling INC-1.', 'joining twice changes nothing');
    $r = Team::invite($incId, 1, [2, 4, 5], 'Can you check the backups?');
    check($r['ok'] && Capsule::table(Team::PEOPLE)->where('incident_id', $incId)->where('role', 'invited')->pluck('admin_id')->map('intval')->all() === [2], 'ask for help reaches only chosen admins with access');
    check(Capsule::table(Team::ALERTS)->where('kind', 'help')->where('admin_id', 2)->value('body') === 'Can you check the backups?', 'they get the message');
    check(!Team::invite($incId, 1, [4], '')['ok'], 'admins without Incident access cannot be asked');
    check(Team::join($incId, 2)['message'] === 'You are helping with INC-1.' && Capsule::table(Team::PEOPLE)->where('incident_id', $incId)->where('admin_id', 2)->value('role') === 'helper', 'an invited admin who joins helps');
    $r = Team::leave($incId, 1);
    check($r['ok'] && (int) $inc()->lead_admin_id === 2 && Capsule::table(Team::PEOPLE)->where('admin_id', 2)->where('incident_id', $incId)->value('role') === 'lead', 'when the lead leaves, a helper leads: ' . $r['message']);
    $leftTo = Capsule::table(Team::ALERTS)->where('kind', 'update')->where('title', 'like', 'INC-1: Dhruval P left.%')->orderBy('admin_id')->pluck('admin_id')->all();
    $leftTo = array_map('intval', $leftTo); // not Collection::map('intval'): PHP 7.4 takes the key as the base
    check($leftTo === [2, 3] && Capsule::table(Team::ALERTS)->where('title', 'like', '%left.%')->value('title') === 'INC-1: ' . $r['message'], 'the others hear who left and who leads now (6.9.21): ' . json_encode($leftTo));
    check(!Team::join(999, 1)['ok'], 'an unknown incident is refused');

    // 3. Reminders: an open incident nobody leads, counted from its opening, then from the last reminder.
    $quiet = Capsule::table('tblsahdevcli_incidents')->insertGetId(['incident_num' => 'INC-2', 'title' => 'mysql down', 'severity' => 'Critical', 'status' => 'Active', 'source' => 'server_check',
        'server_id' => 8, 'server_name' => 'db08', 'cluster_key' => 'server_8', 'ticket_ids_json' => '[]', 'detected_at' => $t0, 'last_ticket_at' => $t0, 'created_at' => $t0]);
    check(Team::remindMinutes() === 15, 'reminders every 15 minutes by default');
    Carbon::setTestNow($t0->copy()->addMinutes(10));
    check(Team::remind() === 0, 'not before 15 minutes');
    Carbon::setTestNow($t0->copy()->addMinutes(16));
    check(Team::remind() === 1 && Capsule::table(Team::ALERTS)->where('kind', 'reminder')->where('incident_id', $quiet)->count() === 3, 'after 15 minutes everyone is reminded');
    Carbon::setTestNow($t0->copy()->addMinutes(20));
    check(Team::remind() === 0, 'once per period');
    Carbon::setTestNow($t0->copy()->addMinutes(32));
    check(Team::remind() === 1, 'again after the next period');
    // An incident whose lead left stays "Investigating" with nobody on it: it is reminded too.
    Capsule::table('tblsahdevcli_incidents')->where('id', $quiet)->update(['status' => 'Investigating']);
    Carbon::setTestNow($t0->copy()->addMinutes(48));
    check(Team::remind() === 1, 'an incident under investigation that nobody leads any more is reminded too');
    Capsule::table('tblsahdevcli_incidents')->where('id', $quiet)->update(['status' => 'Active']);
    $root = dirname(__DIR__);
    check(strpos((string) file_get_contents($root . '/hooks.php'), '$settings->incident_detection_enabled !== 0') === false,
        'the WHMCS cron runs reminders and auto-close even when ticket-surge detection is off');
    check(strpos((string) file_get_contents($root . '/lib/FirebasePushService.php'), "['UNREGISTERED', 'NOT_FOUND']") !== false,
        'a bad request (INVALID_ARGUMENT) does not switch a phone\'s pushes off');
    Team::setRemindMinutes(0);
    Carbon::setTestNow($t0->copy()->addMinutes(60));
    check(Team::remind() === 0, '0 turns reminders off');
    Team::setRemindMinutes(15);

    // 4. Tickets that report the server problem: strong, likely, maybe related; billing left out; staff decide.
    Carbon::setTestNow($t0->copy()->addMinutes(30));
    Capsule::table(Rules::CHECKS)->insert(['server_id' => 7, 'check_key' => 'disk:/home', 'kind' => 'disk', 'name' => '/home', 'state' => 'ok', 'value' => 98, 'level' => 'incident', 'level_since' => $t0->format('Y-m-d H:i:s'), 'alerted' => 1]);
    // client 20: one server (7), service 201 on it; client 21: servers 7 and 9; client 22: server 9 only
    foreach ([[201, 20, 7, 'shop.example'], [211, 21, 7, 'blog.example'], [212, 21, 9, 'other.example'], [221, 22, 9, 'x.example']] as $h) {
        Capsule::table('tblhosting')->insert(['id' => $h[0], 'userid' => $h[1], 'server' => $h[2], 'domainstatus' => 'Active', 'domain' => $h[3]]);
    }
    $tk = function ($id, $user, $title, $extra = []) use ($t0) {
        Capsule::table('tbltickets')->insert($extra + ['id' => $id, 'tid' => 'T-' . $id, 'userid' => $user, 'title' => $title, 'status' => 'Open', 'service' => '', 'message' => '', 'date' => $t0->copy()->addMinutes(5)->format('Y-m-d H:i:s')]);
    };
    $tk(601, 20, 'Uploads fail: disk full?', ['service' => 'S201']);                    // strong: names a service on Kaiser, disk words
    $tk(602, 20, 'Website error', ['message' => 'It says no space left on device']);    // likely: only server, words in the message
    $tk(603, 21, 'Quota exceeded on my site');                                           // two servers: maybe related
    $tk(604, 21, 'Change of nameservers', ['service' => 'S211']);                        // names a Kaiser service, other topic: maybe related
    $tk(605, 20, 'Wrong invoice amount');                                                // billing: left out
    $tk(606, 22, 'Disk full', ['service' => 'S221']);                                     // other server: never
    $tk(607, 20, 'Disk full again', ['status' => 'Closed']);                             // closed: never
    $tk(608, 20, 'Old disk issue', ['date' => $t0->copy()->subHours(2)->format('Y-m-d H:i:s')]); // before the problem: never
    $tk(609, 20, 'Need help', ['message' => 'site slow']);                               // tagged by the AI
    Capsule::table('tblsahdevcli_sentiment')->insert(['ticket_id' => 609, 'ai_tags_json' => json_encode(['ai-disk-full', 'ai-hosting'])]);
    $res = Tickets::matchServerProblem($inc());
    $state = function ($tid) use ($incId) { $r = Capsule::table(Tickets::TABLE)->where('incident_id', $incId)->where('ticket_id', $tid)->first(); return $r ? $r->state . '/' . $r->confidence : 'none'; };
    check($state(601) === 'linked/strong' && $state(602) === 'linked/likely' && $state(609) === 'linked/likely', 'tickets about the problem from clients on the server are linked: ' . json_encode([$state(601), $state(602), $state(609)]));
    check($state(603) === 'suggested/weak' && $state(604) === 'suggested/weak', 'weaker ones wait as maybe related');
    check($state(605) === 'none' && $state(606) === 'none' && $state(607) === 'none' && $state(608) === 'none', 'billing, other servers, closed and older tickets never join');
    check($res === ['linked' => 3, 'suggested' => 2] && json_decode($inc()->ticket_ids_json, true) === [601, 602, 609], 'ticket_ids_json is the linked tickets: ' . $inc()->ticket_ids_json);
    check(Capsule::table(Tickets::TABLE)->where('incident_id', $incId)->where('ticket_id', 601)->value('reason') === 'Service shop.example is on Kaiser; words: disk, full', 'each link says why');
    check(Tickets::matchServerProblem($inc()) === ['linked' => 0, 'suggested' => 0], 'matching again changes nothing');
    $r = Tickets::staffAction($incId, 'unlink', 'T-601', 'asha');
    check($r['ok'] && $state(601) === 'removed/staff' && json_decode($inc()->ticket_ids_json, true) === [602, 609], 'staff can say a ticket is not related');
    Tickets::matchServerProblem($inc());
    check($state(601) === 'removed/staff', 'a ticket staff removed is never linked again automatically');
    check(Tickets::staffAction($incId, 'link', '603', 'asha')['ok'] && $state(603) === 'linked/staff', 'staff can link a maybe-related ticket by its id');
    check(Tickets::staffAction($incId, 'link', 'T-604', 'asha')['ok'] && $state(604) === 'linked/staff', 'or by its number');
    check(!Tickets::staffAction($incId, 'link', 'NOPE-1', 'asha')['ok'], 'an unknown ticket is refused');
    $r = Tickets::staffAction($incId, 'move', 'T-604', 'asha', $quiet);
    check($r['ok'] && $state(604) === 'removed/staff' && Capsule::table(Tickets::TABLE)->where('incident_id', $quiet)->where('ticket_id', 604)->value('state') === 'linked' && json_decode(Capsule::table('tblsahdevcli_incidents')->where('id', $quiet)->value('ticket_ids_json'), true) === [604], 'a ticket can move to another incident');
    check(count(Tickets::forTicket(602)) === 1 && Tickets::forTicket(602)[0]->link_state === 'linked' && Tickets::forTicket(9999) === [], 'a ticket knows its incidents');

    // 5. False positive with a rule change; notes; publishing.
    check(Center::addNote($quiet, 'asha', 'Looks like a monitoring glitch')['ok'] && !Center::addNote($quiet, 'asha', '  ')['ok'], 'notes are added; empty ones refused');
    $noteAlerts = function () { return Capsule::table(Team::ALERTS)->where('title', 'INC-2: note from asha')->orderBy('admin_id')->get()->all(); };
    check(!$noteAlerts(), 'a note without the writer\'s admin id alerts nobody');
    check(Center::addNote($quiet, 'asha', 'Backups look fine', 2)['ok'] && array_map(function ($a) { return (int) $a->admin_id; }, $noteAlerts()) === [1, 3]
        && $noteAlerts()[0]->kind === 'update' && $noteAlerts()[0]->body === 'Backups look fine', 'a note alerts everyone with access but its writer (6.9.21)');
    Capsule::table(Rules::CHECKS)->insert(['server_id' => 8, 'check_key' => 'service:mysql', 'kind' => 'service', 'name' => 'mysql', 'state' => 'problem', 'level' => 'incident', 'level_since' => $t0->format('Y-m-d H:i:s'), 'alerted' => 1]);
    $r = Center::dismissFalsePositive($quiet, 'asha', 'mysql is off on purpose', ['change' => 'ignore', 'kind' => 'service', 'name' => 'mysql', 'server_id' => 8]);
    $q = Capsule::table('tblsahdevcli_incidents')->where('id', $quiet)->first();
    check($r['ok'] && $q->status === 'Resolved' && (int) $q->false_positive === 1 && Center::label($q) === 'False positive', 'a false positive is closed and labelled: ' . $r['message']);
    check(Rules::resolve(['kind' => 'service', 'name' => 'mysql', 'state' => 'problem', 'value' => null], Rules::rulesFor(8))['action'] === 'ignore', 'and the check is ignored on that server');
    check(Capsule::table(Center::EVENTS)->where('incident_id', $quiet)->where('kind', 'rule')->exists(), 'the rule change is in the timeline');
    $fp2 = Capsule::table('tblsahdevcli_incidents')->insertGetId(['incident_num' => 'INC-3', 'title' => 'disk', 'severity' => 'High', 'status' => 'Active', 'server_id' => 8, 'cluster_key' => 'server_8b', 'ticket_ids_json' => '[]', 'detected_at' => $t0, 'created_at' => $t0]);
    Center::dismissFalsePositive($fp2, 'asha', 'backup disk', ['change' => 'limit', 'kind' => 'disk', 'name' => '/backup', 'server_id' => 8, 'threshold' => '99']);
    check(Rules::resolve(['kind' => 'disk', 'name' => '/backup', 'state' => 'ok', 'value' => 98], Rules::rulesFor(8))['action'] === 'none'
        && Rules::resolve(['kind' => 'disk', 'name' => '/backup', 'state' => 'ok', 'value' => 99.5], Rules::rulesFor(8))['action'] === 'incident', 'or its limit is raised on that server');

    check(!Center::publishNetworkIssue($incId, 'asha', '', 'x')['ok'], 'publishing needs a title and text');
    $r = Center::publishNetworkIssue($incId, 'asha', 'Kaiser storage problem', 'Uploads may fail.');
    $ni = Capsule::table('tblnetworkissues')->first();
    check($r['ok'] && $ni && $ni->type === 'Server' && (int) $ni->server === 7 && $ni->priority === 'High' && $ni->status === 'Investigating' && (int) $inc()->network_issue_id === (int) $ni->id, 'the incident is published on the WHMCS status page: ' . json_encode($ni));
    check(Center::publishNetworkIssue($incId, 'asha', 'Kaiser storage problem', 'Fix in progress.')['message'] === 'Status page entry updated.' && Capsule::table('tblnetworkissues')->count() === 1
        && Capsule::table('tblnetworkissues')->value('description') === 'Fix in progress.', 'publishing again updates the same entry');
    $r = Center::publishAnnouncement($incId, 'asha', 'Storage maintenance', 'We are fixing storage on Kaiser.');
    check($r['ok'] && (int) $inc()->announcement_id === 77 && $api[0][0] === 'AddAnnouncement' && $api[0][1]['published'] === true, 'an announcement is published through WHMCS');
    check(Center::publishAnnouncement($incId, 'asha', 'Storage maintenance', 'Fixed.')['message'] === 'Announcement updated.' && Capsule::table('tblannouncements')->where('id', 77)->value('announcement') === 'Fixed.', 'and updated');
    Center::setStatus($incId, 'Resolved', 'asha', 'Disk cleaned');
    $ni = Capsule::table('tblnetworkissues')->first();
    check($ni->status === 'Resolved' && $ni->enddate, 'resolving the incident resolves the status page entry');
    Center::setStatus($incId, 'Investigating', 'asha');
    $poss = Capsule::table('tblsahdevcli_incidents')->insertGetId(['incident_num' => 'INC-4', 'title' => 'Surge', 'status' => 'Possible', 'ticket_ids_json' => '[]', 'detected_at' => $t0, 'created_at' => $t0]);
    check(!Center::publishNetworkIssue($poss, 'asha', 'x', 'y')['ok'] && !Team::join($poss, 1)['ok'], 'an incident to review is confirmed before anything is published or joined');
    $statusAlerts = Capsule::table(Team::ALERTS)->where('title', 'like', 'INC-1: % (asha)')->count();
    Center::setStatus($incId, 'Monitoring', 'asha', 'Fix in place', 3);
    $sa = Capsule::table(Team::ALERTS)->where('title', 'INC-1: Being handled → Recovering (asha)')->orderBy('admin_id')->get()->all();
    check($statusAlerts === 0 && array_map(function ($a) { return (int) $a->admin_id; }, $sa) === [1, 2] && $sa[0]->body === 'Fix in place',
        'a change of status by an admin alerts the others; changes without one alert nobody (6.9.21): ' . json_encode($sa));
    Center::setStatus($incId, 'Investigating', 'asha');

    // 6. Pages: overview, warnings, detail, ticket card.
    Capsule::table(Rules::CHECKS)->insert(['server_id' => 9, 'check_key' => 'memory', 'kind' => 'memory', 'name' => 'Memory', 'state' => 'ok', 'value' => 96, 'level' => 'warning', 'level_since' => $t0->format('Y-m-d H:i:s'), 'alerted' => 0]);
    $all = function ($st) { return Capsule::table('tblsahdevcli_incidents')->whereIn('status', (array) $st)->get()->all(); };
    $ctx = ['action_url' => 'x', 'csrf' => '<input type="hidden" name="token" value="t" />', 'can_manage' => true, 'admin_id' => 3, 'tab' => 'overview', 'incident' => null,
        'possible' => $all('Possible'), 'active' => $all(Center::OPEN), 'resolved' => $all('Resolved'), 'preview' => null];
    $ov = Page::render($ctx);
    check(strpos($ov, 'Needs attention') !== false && strpos($ov, 'Surge') !== false && strpos($ov, 'Warnings') !== false, 'the overview lists what needs attention: ' . strip_tags(substr($ov, 0, 600)));
    $w = Page::render(['tab' => 'warnings'] + $ctx);
    check(strpos($w, 'Memory') !== false && strpos($w, '96%') !== false && strpos($w, 'Adjust rule') !== false, 'warnings list checks over a warning limit');
    $d = Page::render(['incident' => $inc()] + $ctx);
    check(strpos($d, 'What Sahdev found') !== false && strpos($d, 'Disk /home') !== false && strpos($d, '98%') !== false, 'the detail page shows what the check found');
    SahdevCloud\Lib\ServerCheckLog::ensureSchema();
    Capsule::table(SahdevCloud\Lib\ServerCheckLog::TABLE)->insert(['server_id' => (int) $inc()->server_id, 'check_key' => 'disk:/home', 'kind' => 'disk', 'name' => '/home', 'event' => 'problem', 'value' => 98,
        'note' => 'An incident opens if it lasts 10 min (at 10:10).', 'at' => Carbon::parse((string) $inc()->detected_at)->subMinutes(10)->format('Y-m-d H:i:s')]);
    $d = Page::render(['incident' => $inc()] + $ctx);
    check(strpos($d, '<h3>Server check log</h3>') !== false && strpos($d, 'Disk /home 98% full. An incident opens if it lasts 10 min') !== false, '6.9.32: the detail page shows the server check log around the incident');
    check(strpos($d, 'Asha R') !== false && strpos($d, '>Lead<') !== false && strpos($d, 'name="incident_join"') !== false, 'who leads it, and "I\'m on it" for someone not in it yet');
    check(strpos($d, 'Strong match') === false && strpos($d, 'Likely match') !== false && strpos($d, 'Added by staff') !== false && strpos($d, 'name="move_to"') !== false, 'tickets with how sure, and move');
    check(strpos($d, 'WHMCS Network Issues') !== false && strpos($d, 'label-success">Published') !== false && strpos($d, 'Looks like') === false, 'publishing state shows');
    check(strpos($d, 'name="action"') === false && strpos($ov . $w, 'name="action"') === false, 'no form field is named action');
    $card = Page::ticketCard(602, 3, true);
    check(strpos($card, 'data-sdv-incident="' . $incId . '"') !== false && strpos($card, 'data-sdv-inc-op="join"') !== false && strpos($card, 'data-sdv-inc-op="reply"') !== false && strpos($card, 'Lead: Asha R') !== false, 'the ticket view shows the incident with I\'m on it and Draft reply');
    Tickets::put($incId, 606, 'suggested', 'weak', 'Client has a service on Kaiser; no matching words', 'Sahdev');
    $card = Page::ticketCard(606, 3, true);
    check(strpos($card, 'May be related') !== false && strpos($card, 'data-sdv-inc-op="link"') !== false && strpos($card, 'data-sdv-inc-op="reply"') === false, 'a maybe-related ticket offers Link / Not related');
    check(Page::ticketCard(605, 3, true) === '' && strpos(Page::ticketCard(602, 3, false), 'data-sdv-inc-op="join"') === false, 'no card without an incident; no buttons without Incident access');

    // 7. The feed for the header popover, browser alerts and the app (6.7.0).
    $fresh = Capsule::table('tblsahdevcli_incidents')->insertGetId(['incident_num' => 'INC-5', 'title' => 'mysql down again', 'severity' => 'Critical', 'status' => 'Active', 'source' => 'server_check',
        'server_id' => 8, 'server_name' => 'db08', 'cluster_key' => 'server_8c', 'ticket_ids_json' => '[]', 'detected_at' => Carbon::now(), 'last_ticket_at' => Carbon::now(), 'created_at' => Carbon::now()]);
    $byId =function (array $rows) { $out = []; foreach ($rows as $r) { $out[$r['id']] = $r; } return $out; };
    $s = Feed::summary(3);
    $rows = $byId($s['incidents']);
    $needIds = array_column($s['needs_you'], 'id');
    check($s['can_manage'] && in_array($poss, $needIds, true) && in_array($fresh, $needIds, true) && !in_array($incId, $needIds, true), 'needs you: the one to review and the open one nobody leads, not the one Asha leads: ' . json_encode($needIds));
    check($rows[$incId]['lead_name'] === 'Asha R' && !$rows[$incId]['can_join'] && $rows[$fresh]['can_join'] && !$rows[$poss]['can_join'], 'rows say who leads and when "I\'m on it" fits: ' . json_encode($rows[$incId]));
    check($rows[$poss]['label'] === 'Needs review' && $rows[$incId]['color'] === Page::TONES[$rows[$incId]['label']][0] && strpos($rows[$incId]['link'], 'incident=' . $incId) !== false, 'rows carry the label, its colour and the link');
    check($s['counts']['possible'] === 1 && $s['counts']['needs_you'] === count($s['needs_you']) && $s['counts']['warnings'] >= 1, 'counts match the lists: ' . json_encode($s['counts']));
    check(($s['counts']['unwatched'] ?? null) === 0, 'the feed carries the not-watched count for the app (0 here: no server gave nothing to read)');
    $mem = array_values(array_filter($s['warnings'], function ($w) { return $w['check'] === 'Memory'; }));
    check($mem && $mem[0]['value'] === '96%' && $mem[0]['server_id'] === 9 && $mem[0]['level'] === 'warning', 'warnings list the check, its reading and level: ' . json_encode($s['warnings']));
    $none = Feed::summary(4);
    check(!$none['can_manage'] && !$none['needs_you'] && !$none['alerts'] && !$none['incidents'][0]['can_join'], 'without Incident access: no needs you, no alerts, no buttons');

    $now = Carbon::now();
    Capsule::table(Team::ALERTS)->where('admin_id', 3)->update(['seen_at' => $now]);
    $old = Capsule::table(Team::ALERTS)->insertGetId(['admin_id' => 3, 'incident_id' => $fresh, 'kind' => 'reminder', 'title' => 'Old', 'body' => '', 'link' => 'x', 'created_at' => $now->copy()->subMinutes(90)]);
    $new = Capsule::table(Team::ALERTS)->insertGetId(['admin_id' => 3, 'incident_id' => $fresh, 'kind' => 'opened', 'title' => 'INC-2 opened', 'body' => 'mysql down', 'link' => 'x', 'created_at' => $now->copy()->subMinutes(2)]);
    $alerts = $byId(Feed::summary(3)['alerts']);
    check(count($alerts) === 2 && $alerts[$new]['popup'] && !$alerts[$old]['popup'] && $alerts[$new]['incident_id'] === (int) $fresh, 'unseen alerts: only recent ones pop up in the browser');
    Team::markSeen(3, [$new]);
    $list = $byId(Feed::alerts(3, false, 50));
    check($list[$new]['seen'] && !$list[$new]['popup'] && !$list[$old]['seen'] && count(Feed::alerts(3, true)) === 1, 'seen in one place is seen everywhere; the full list keeps seen ones');
    check(Feed::ids('3, 5,x') === [3, 5] && Feed::ids([7, '8', 0]) === [7, 8], 'ids come as a list or as "3,5" from the app');

    $d = Feed::detail($incId, 3);
    check($d['incident']['lead_name'] === 'Asha R' && $d['incident']['my_role'] === null && in_array('join', $d['actions'], true) && in_array('false_positive', $d['actions'], true), 'detail: someone not in it can join; staff actions offered: ' . json_encode($d['actions']));
    check(array_column($d['people'], 'role_label', 'name')['Asha R'] === 'Lead' && !in_array(3, array_column($d['staff'], 'admin_id'), true) && in_array(1, array_column($d['staff'], 'admin_id'), true), 'detail: people with roles, other staff to ask');
    check(in_array('Likely match', array_column($d['tickets'], 'confidence_label'), true) && in_array('linked', array_column($d['tickets'], 'state'), true), 'detail: tickets with how sure');
    check(in_array('ignore|disk|/home', array_column($d['rule_options'], 'value'), true) && in_array('Disk /home', array_column($d['checks'], 'check'), true), 'detail: what was found, and the rule changes for a false positive: ' . json_encode($d['checks']));
    check(Feed::detail(999, 3) === null && Feed::detail($incId, 4)['actions'] === [], 'unknown incident: nothing; no Incident access: no actions');
    check(Feed::actionsFor((object) ['status' => 'Possible'], null) === ['confirm', 'dismiss', 'note'] && Feed::actionsFor((object) ['status' => 'Resolved'], null) === ['reopen', 'note'], 'actions fit the state');

    $leadOf = function ($id) { return (int) Capsule::table('tblsahdevcli_incidents')->where('id', $id)->value('lead_admin_id'); };
    check(Feed::act(4, $fresh, 'join', [])['message'] === 'Your role does not include Incident access.', 'actions need Incident access');
    check(Feed::act(3, $fresh, 'invite', ['admin_ids' => '1,2', 'message' => 'help'])['ok'] && Capsule::table(Team::PEOPLE)->where('incident_id', $fresh)->where('role', 'invited')->count() === 2, 'ask for help from the app with "1,2"');
    check(Feed::act(3, $fresh, 'join', [])['ok'] && $leadOf($fresh) === 3 && in_array('leave', Feed::detail($fresh, 3)['actions'], true), 'I\'m on it from the app makes me the lead');
    check(Feed::act(3, $fresh, 'note', ['text' => 'Restarted mysql'])['ok'] && Capsule::table(Center::EVENTS)->where('incident_id', $fresh)->where('body', 'like', '%Restarted mysql%')->exists(), 'a note from the app lands on the timeline');
    check(Feed::act(3, $poss, 'confirm', [])['ok'] && Capsule::table('tblsahdevcli_incidents')->where('id', $poss)->value('status') === 'Active', 'confirm from the app');
    check(Feed::act(3, $poss, 'status', ['status' => 'Monitoring', 'note' => 'calmer'])['ok'] && Capsule::table('tblsahdevcli_incidents')->where('id', $poss)->value('status') === 'Monitoring', 'status from the app');
    check(!Feed::act(3, $fresh, 'bogus', [])['ok'] && !Feed::act(3, 999, 'join', [])['ok'], 'unknown action or incident is refused');

    // 8. Old incidents and clean-up (6.7.1): "Being handled" with nobody on it needs a person; false positive, resolve, delete in bulk.
    $mk = function ($num, $status, $extra = []) use ($t0) {
        return Capsule::table('tblsahdevcli_incidents')->insertGetId($extra + ['incident_num' => $num, 'title' => 'Old ' . $num, 'severity' => 'High', 'status' => $status, 'source' => 'tickets',
            'ticket_ids_json' => '[]', 'detected_at' => $t0, 'created_at' => $t0]);
    };
    $legacyA = $mk('INC-L1', 'Investigating');
    $legacyB = $mk('INC-L2', 'Investigating');
    $row = function ($id) { return Capsule::table('tblsahdevcli_incidents')->where('id', $id)->first(); };
    check(Center::needsLead($row($legacyA)) && !Center::needsLead($row($incId)) && !Center::needsLead((object) ['status' => 'Monitoring', 'lead_admin_id' => null]), 'being handled with nobody on it needs a person; recovering ones do not');
    $feedRows = $byId(Feed::summary(3)['incidents']);
    check($feedRows[$legacyA]['nobody_on_it'] && $feedRows[$legacyA]['needs_you'] && $feedRows[$legacyA]['can_join'] && !$feedRows[$incId]['nobody_on_it'], 'the feed says nobody is on the old ones');
    $ctx8 = ['possible' => $all('Possible'), 'active' => $all(Center::OPEN), 'resolved' => $all('Resolved'), 'tab' => 'overview'] + $ctx;
    $ov = Page::render($ctx8);
    check(strpos($ov, 'every open incident has someone on it') === false && strpos($ov, 'id="sdvNeeds"') !== false && strpos($ov, 'Old INC-L1') !== false, 'the overview lists old incidents nobody is on under Needs attention');
    check(strpos($ov, 'Other open incidents') !== false && strpos($ov, 'Kaiser: disk /home 98% full') !== false, 'open incidents someone is on are listed too');
    check(strpos($ov, '&amp;tab=warnings"') !== false && strpos($ov, '&amp;tab=incidents#sdvOpen"') !== false && strpos($ov, '&amp;tab=overview#sdvNeeds"') !== false, 'the number cards open what they count');
    check(substr_count($ov, 'Adjust rule') >= 1 && strpos($ov, 'Memory') !== false, 'warnings show on the overview');
    check(strpos($ov, 'name="incident_ids[]" value="' . $legacyA . '" form="sdvBulk') !== false && strpos($ov, 'name="bulk_op"') !== false && strpos($ov, 'name="incident_bulk"') !== false && strpos($ov, 'value="delete"') !== false, 'rows can be ticked for false positive, resolve or delete');
    check(strpos($ov, 'name="action"') === false && strpos($ov, 'Nobody yet') !== false, 'no field named action; nobody yet shown for the old ones');

    check(!Center::bulk([], 'delete', 'asha')['ok'] && !Center::bulk([$legacyA], 'explode', 'asha')['ok'], 'bulk needs ticked incidents and a known action');
    $r = Center::bulk([$legacyA, $legacyB], 'false_positive', 'asha', 'old surge rule');
    check($r['ok'] && $r['message'] === '2 incident(s) closed as false positives.' && Center::label($row($legacyA)) === 'False positive' && Center::label($row($legacyB)) === 'False positive', 'bulk false positive: ' . $r['message']);
    $p2 = $mk('INC-P2', 'Possible');
    check(Center::bulk([$p2], 'resolve', 'asha')['ok'] && Center::label($row($p2)) === 'Dismissed', 'bulk resolve dismisses one to review');
    check(Center::bulk([$p2], 'resolve', 'asha')['message'] === '1 incident(s) resolved.', 'resolving a resolved one changes nothing');
    $d = Page::render(['incident' => $row($p2)] + $ctx8);
    check(strpos($d, 'Clean up') !== false && strpos($d, 'name="incident_delete"') !== false && strpos($d, 'Mark as false positive') !== false, 'a closed incident can be marked false positive or deleted from its page');

    // Delete: the incident and everything hanging off it; its status page entry is resolved first.
    $del = $mk('INC-D1', 'Active', ['network_issue_id' => (int) Capsule::table('tblnetworkissues')->value('id')]);
    Center::log($del, 'note', 'asha', 'x');
    Capsule::table(Team::PEOPLE)->insert(['incident_id' => $del, 'admin_id' => 1, 'role' => 'lead', 'created_at' => $t0]);
    Tickets::put($del, 777, 'linked', 'staff', '', 'asha');
    Capsule::table(Team::ALERTS)->insert(['admin_id' => 1, 'incident_id' => $del, 'kind' => 'opened', 'title' => 't', 'body' => '', 'link' => '', 'created_at' => $t0]);
    Capsule::table('tblnetworkissues')->update(['status' => 'Investigating']);
    $r = Center::bulk([$del, $legacyA], 'delete', 'asha');
    $left = array_sum(array_map(function ($t) use ($del) { return Capsule::table($t)->where('incident_id', $del)->count(); }, [Center::EVENTS, Team::PEOPLE, Tickets::TABLE, Team::ALERTS]));
    check($r['message'] === '2 incident(s) deleted.' && !$row($del) && !$row($legacyA) && $left === 0, 'delete removes the incident, its timeline, people, ticket links and alerts');
    check(Capsule::table('tblnetworkissues')->value('status') === 'Resolved' && count(array_filter(SahdevCloud\Lib\ModuleLogger::$infos, function ($l) { return strpos($l, 'INC-D1') !== false && strpos($l, 'deleted by asha') !== false; })) === 1, 'its status page entry is resolved and the module log keeps a line');
    check(!Center::delete($del, 'asha')['ok'], 'deleting twice says not found');

    // 9. The redesigned page (6.8.0): head, tabs, server column and Servers tab, bulk bar hidden until a row is ticked.
    $srvRow = function ($id, $name, $extra) { return (object) ($extra + ['server_id' => $id, 'server_name' => $name, 'hostname' => strtolower($name) . '.example.net', 'ipaddress' => '', 'server_type' => 'cpanel',
        'server_role' => 'root', 'is_monitored' => 1, 'server_load' => '0.50', 'is_reachable' => 1, 'reachability_error' => null, 'accounts_data_json' => '[1,1]', 'server_stats_json' => '{}', 'last_polled_at' => date('Y-m-d H:i:s')]); };
    $srvRows = [$srvRow(21, 'Kaiser', ['server_stats_json' => json_encode(['flagged_system_warnings' => ['Disk /backup 96%']])]), $srvRow(22, 'db08', []),
        $srvRow(23, 'web<b>09</b>', ['is_reachable' => 0, 'reachability_error' => 'timed out']), $srvRow(24, 'old10', ['is_monitored' => 0])];
    $sum = SahdevCloud\Lib\IncidentServersPage::summary($srvRows);
    check(array_column($sum, 'state') === ['bad', 'warn', 'off', 'ok'] && $sum[0]['text'] === 'Offline' && $sum[2]['text'] === 'Paused', 'servers: offline first, then warnings, paused, fine: ' . json_encode(array_column($sum, 'text')));
    $col = SahdevCloud\Lib\IncidentServersPage::column($sum, 'x');
    check(strpos($col, 'web&lt;b&gt;09&lt;/b&gt;') !== false && strpos($col, '<b>09</b>') === false && strpos($col, 'x&amp;tab=servers#sdvSrv21') !== false && strpos($col, '2 of 3 online') !== false, 'the server column links each server, escaped');
    $sp = SahdevCloud\Lib\IncidentServersPage::render(['action_url' => 'x', 'csrf' => '<input type="hidden" name="token" value="t" />', 'servers' => $srvRows, 'can_manage' => true, 'can_access_server' => false, 'open_settings' => true]);
    check(strpos($sp, 'id="sdvServerSettings" open') !== false && strpos($sp, 'name="save_server_monitoring"') !== false && strpos($sp, 'name="monitored_servers[21]"') !== false && strpos($sp, 'name="server_roles[22]"') !== false, 'Polling and roles opens in place and posts what the handler reads');
    check(strpos($sp, 'id="sdvSrv23"') !== false && strpos($sp, 'timed out') !== false && strpos($sp, 'Paused') !== false && strpos($sp, '<b>09</b>') === false && strpos($sp, 'name="action"') === false, 'server cards: state, problems, escaped names, no field named action');
    $viewSp = SahdevCloud\Lib\IncidentServersPage::render(['action_url' => 'x', 'csrf' => '', 'servers' => $srvRows, 'can_manage' => false, 'can_access_server' => false]);
    check(strpos($viewSp, '<form') === false, 'without the permission there is no Polling and roles form');
    $c9 = Page::counts($ctx8);
    $head = Page::head(['action_url' => 'x', 'csrf' => '', 'counts' => $c9, 'can_manage' => true, 'can_settings' => true]);
    check(strpos($head, 'need a person') !== false && strpos($head, 'name="trigger_server_poll"') !== false && strpos($head, 'name="trigger_cluster_eval"') !== false && strpos($head, 'settings=1#sdvServerSettings') !== false, 'the head says what needs a person and keeps the actions');
    check(strpos(Page::head(['action_url' => 'x', 'csrf' => '', 'counts' => ['no_lead' => 0, 'possible' => 0, 'open' => 0, 'warnings' => 0], 'can_manage' => false]), 'All clear.') !== false, 'all clear says so');
    // 6.10.71: the poll button carries the watched servers for the background poll; without them it posts as before.
    check(strpos($head, 'data-sdv-poll') === false && strpos(Page::head(['action_url' => 'x', 'csrf' => '', 'counts' => $c9, 'can_manage' => false, 'poll_ids' => [3, '7', 0]]), 'name="trigger_server_poll" value="1" class="ic-btn is-primary is-sm" data-sdv-poll="3,7" data-sdv-token=""') !== false, 'the poll button lists the watched servers');
    check(strpos(Page::assets(), "fd.append('action', 'incident_poll_server')") !== false && strpos(file_get_contents(__DIR__ . '/../ajax.php'), "\$action === 'incident_poll_server'") !== false, 'the background poll script ships with the page and its action exists');
    // 6.8.4: recovering incidents nobody joined are not "someone is on each".
    $h2 = Page::head(['action_url' => 'x', 'csrf' => '', 'counts' => ['no_lead' => 0, 'possible' => 0, 'open' => 2, 'recovering' => 2, 'warnings' => 1], 'can_manage' => false]);
    $h3 = Page::head(['action_url' => 'x', 'csrf' => '', 'counts' => ['no_lead' => 0, 'possible' => 0, 'open' => 3, 'recovering' => 1, 'warnings' => 0], 'can_manage' => false]);
    check(strpos($h2, '<strong>2 open</strong> · 2 recovering · 1 warning') !== false && strpos($h2, 'being handled') === false && strpos($h3, '<strong>3 open</strong> · 2 being handled · 1 recovering<') !== false
        && strpos($h2 . $h3, 'someone is on') === false, 'the head line says how many are being handled and how many are recovering: ' . strip_tags($h2) . ' / ' . strip_tags($h3));
    $mon = (object) ['id' => 900, 'status' => 'Monitoring', 'lead_admin_id' => null];
    check(Page::counts(['active' => [$mon, (object) ['id' => 901, 'status' => 'Investigating', 'lead_admin_id' => 3]], 'possible' => []])['recovering'] === 1, 'counts tell recovering incidents apart');
    check(strpos(Page::tabs('warnings', 'x', $c9), '&amp;tab=warnings" aria-current="page"') !== false, 'the current tab is marked');
    $ov9 = Page::render(['tab' => 'overview', 'servers_summary' => $sum] + $ctx8);
    check(strpos($ov9, 'class="ic-split"') !== false && strpos($ov9, 'id="sdvIcServersHead"') !== false && strpos($ov9, 'class="ic-bulk" hidden') !== false && strpos($ov9, 'Select all') !== false, 'the overview puts servers beside the incidents; the bulk bar waits for a tick');

    // 10. The Sahdev status page (6.8.2): server statuses each cron run; staff publish, update and take down notices.
    require_once $root . '/lib/Cloud/CloudErrorMapper.php';
    require_once $root . '/lib/Cloud/CloudClient.php';
    eval('?>' . file_get_contents($root . '/lib/StatusPageSync.php'));
    $Sp = 'SahdevCloud\Lib\StatusPageSync';
    $S->table('tblservers', function ($t) { $t->integer('disabled')->default(0); $t->text('type')->nullable(); });
    $S->create('tblsahdevcli_server_telemetry', function ($t) { $t->integer('server_id'); $t->text('server_role')->nullable(); $t->integer('is_monitored')->nullable(); $t->text('server_load')->nullable();
        $t->integer('is_reachable')->nullable(); $t->text('reachability_error')->nullable(); $t->text('accounts_data_json')->nullable(); $t->text('server_stats_json')->nullable(); $t->text('last_polled_at')->nullable();
        $t->integer('response_ms')->nullable(); $t->string('location_name', 80)->nullable(); $t->decimal('location_lat', 7, 4)->nullable(); $t->decimal('location_lng', 7, 4)->nullable();
        $t->string('location_changed_at', 20)->nullable(); });
    foreach ([10 => 'Down10', 11 => 'Paused11', 12 => 'New12', 13 => 'Gone13'] as $sid => $nm) { Capsule::table('tblservers')->insert(['id' => $sid, 'name' => $nm, 'disabled' => $sid === 13 ? 1 : 0]); }
    $polled = ['is_monitored' => 1, 'is_reachable' => 1, 'server_stats_json' => '{}', 'last_polled_at' => date('Y-m-d H:i:s')];
    foreach ([7 => ['response_ms' => 120], 8 => [], 9 => [], 10 => ['is_reachable' => 0], 11 => ['is_monitored' => 0], 13 => []] as $sid => $over) {
        Capsule::table('tblsahdevcli_server_telemetry')->insert(['server_id' => $sid] + $over + $polled);
    }
    $calls = [];
    $replies = [];
    $transport = function ($method, $url, $headers, $body, $timeout) use (&$calls, &$replies) {
        $calls[] = ['method' => $method, 'path' => parse_url($url, PHP_URL_PATH), 'query' => (string) parse_url($url, PHP_URL_QUERY), 'body' => $body === null ? null : json_decode($body, true),
            'signed' => (bool) preg_grep('/^X-Sahdev-Signature: [0-9a-f]{64}$/', $headers)];
        $r = array_shift($replies) ?: [200, ['status' => 'success']];
        return [$r[0], json_encode($r[1]), ''];
    };
    $client = new SahdevCloud\Lib\Cloud\CloudClient('https://cloud.test', 'sk_test', 'secret', 'billing.acme.test', 'whmcs-abc', [], $transport);

    $comps = [];
    foreach ($Sp::components() as $c) { $comps[$c['key']] = $c['status']; }
    check($comps['server:10'] === 'operational', '6.9.32: a server offline at one check, with no incident in WHMCS yet, is not shown down: ' . json_encode($comps));
    Capsule::table(SahdevCloud\Lib\MonitorRules::CHECKS)->insert(['server_id' => 10, 'check_key' => 'reachable', 'kind' => 'reachable', 'name' => 'Server reachable', 'state' => 'problem',
        'level' => 'incident', 'level_since' => '2026-12-04 09:50:00', 'alerted' => 1]);
    $comps = [];
    foreach ($Sp::components() as $c) { $comps[$c['key']] = $c['status']; }
    ksort($comps);
    check($comps === ['server:10' => 'major_outage', 'server:7' => 'partial_outage', 'server:8' => 'major_outage', 'server:9' => 'degraded'],
        'components: offline and Critical are major outages, open incidents partial, warnings degraded; paused, never polled and disabled servers are left out: ' . json_encode($comps));
    $replies = [[200, ['status' => 'success', 'page_enabled' => false, 'accepted' => 4, 'visible' => 0]],
        [200, ['status' => 'success', 'page' => ['enabled' => false, 'slug' => 'acme', 'url' => 'https://sahdev.app/status/acme', 'domain' => null, 'domain_state' => 'none'], 'components' => [], 'incidents' => []]]];
    $st = $Sp::cron($client);
    check(count($calls) === 3 && $calls[0]['method'] === 'PUT' && $calls[0]['path'] === '/api/v1/status/components' && count($calls[0]['body']['components']) === 4 && $calls[0]['signed']
        && $calls[1]['method'] === 'GET' && $calls[1]['path'] === '/api/v1/status/page'
        && $calls[2]['method'] === 'GET' && $calls[2]['path'] === '/api/v1/status/incidents' && $calls[2]['query'] === 'since=&limit=100' && $calls[2]['signed'],
        'cron sends every server, signed, reads the page, then what changed on it: ' . json_encode($calls));
    $sent = array_column($calls[0]['body']['components'], null, 'key');
    check($sent['server:7']['response_ms'] === 120 && !array_key_exists('response_ms', $sent['server:10']) && !array_key_exists('response_ms', $sent['server:8']),
        'each server carries how long its last poll took, left out when it did not answer: ' . json_encode($sent));
    check($st['enabled'] === false && $st['visible'] === 0 && $st['url'] === 'https://sahdev.app/status/acme' && $Sp::state()['accepted'] === 4, 'what Cloud said is kept: ' . json_encode($st));
    check(strpos($Sp::note(), 'Your status page is off') !== false, 'staff are told the page is off');
    $calls = [];
    $replies = [[200, ['status' => 'success', 'page_enabled' => true, 'accepted' => 4, 'visible' => 2]]];
    $Sp::cron($client);
    check(count($calls) === 2 && $calls[1]['path'] === '/api/v1/status/incidents' && $Sp::state()['url'] === 'https://sahdev.app/status/acme' && strpos($Sp::note(), 'sahdev.app/status/acme</a>') !== false,
        'the next run sends statuses and reads changes, not the page; the page address is kept');
    $calls = [];
    $replies = [[403, ['status' => 'error', 'code' => 'feature_not_in_plan', 'message' => 'x']]];
    $Sp::cron($client);
    $skip = $Sp::cron($client);
    check(count($calls) === 1 && $skip === ['skipped' => 'waiting'] && strpos($Sp::note(), 'no Status page') !== false, 'without the add-on Sahdev waits six hours before asking again');
    Capsule::table('tbladdonmodules')->where('setting', $Sp::STATE_KEY)->delete();
    check($Sp::cron() === ['skipped' => 'not_connected'], 'nothing is sent before Sahdev Cloud is connected');

    // 6.9.17: false positives and incidents staff leave out stop colouring their server, and their time comes off the history.
    Capsule::table('tbladdonmodules')->where('setting', $Sp::VOIDS_KEY)->delete();
    $fp9 = Capsule::table('tblsahdevcli_incidents')->insertGetId(['incident_num' => 'INC-FP9', 'title' => 'glitch', 'severity' => 'High', 'status' => 'Active', 'server_id' => 9,
        'cluster_key' => 'server_9fp', 'ticket_ids_json' => '[]', 'detected_at' => Carbon::now()->subHour(), 'created_at' => Carbon::now()->subHour()]);
    check(Center::dismissFalsePositive($fp9, 'asha', 'monitoring glitch')['ok'] && count($Sp::voids()) === 1 && $Sp::voids()[0]['key'] === 'server:9'
        && $Sp::voids()[0]['from'] === Carbon::now()->subHour()->utc()->toIso8601String(), 'a false positive on a server queues its time for the status page history: ' . json_encode($Sp::voids()));
    $statusOf = function ($key) use ($Sp) { foreach ($Sp::components() as $c) { if ($c['key'] === $key) { return $c['status']; } } return null; };
    $onSeven = (int) Capsule::table('tblsahdevcli_incidents')->where('server_id', 7)->whereIn('status', Center::OPEN)->value('id');
    check($statusOf('server:7') === 'partial_outage', 'an open incident colours its server');
    $r = $Sp::skip($onSeven, 'asha', true);
    check($r['ok'] && $statusOf('server:7') === 'operational' && count($Sp::voids()) === 2 && $Sp::voids()[1]['key'] === 'server:7', 'left out: the server shows as working, and the incident\'s time is queued: ' . json_encode([$statusOf('server:7'), $Sp::voids()]));
    $voids = $Sp::voids();
    Capsule::table('tbladdonmodules')->updateOrInsert(['module' => 'sahdevcloud', 'setting' => $Sp::STATE_KEY], ['value' => json_encode(['url' => 'https://sahdev.app/status/acme', 'page_at' => time()])]);
    $calls = [];
    $replies = [[200, ['status' => 'success', 'page_enabled' => true, 'accepted' => 4, 'visible' => 2]], [404, ['message' => 'Not Found']]];
    $Sp::cron($client);
    check($calls[1]['method'] === 'POST' && $calls[1]['path'] === '/api/v1/status/components/void' && $calls[1]['body'] === ['windows' => $voids] && $calls[1]['signed'] && $Sp::voids() === $voids,
        'cron sends the windows, signed; a Cloud without the call keeps them waiting: ' . json_encode($calls[1] ?? null));
    $calls = [];
    $replies = [[200, ['status' => 'success', 'page_enabled' => true, 'accepted' => 4, 'visible' => 2]], [200, ['status' => 'success', 'changed' => 2, 'unknown' => []]]];
    $Sp::cron($client);
    check($calls[1]['path'] === '/api/v1/status/components/void' && $Sp::voids() === [], 'once Cloud confirms, the queue is empty');
    $calls = [];
    $replies = [[200, ['status' => 'success', 'page_enabled' => true, 'accepted' => 4, 'visible' => 2]]];
    $Sp::cron($client);
    check(!in_array('/api/v1/status/components/void', array_column($calls, 'path'), true), 'nothing waiting, no call');
    check($Sp::skip($onSeven, 'asha', false)['ok'] && $statusOf('server:7') === 'partial_outage' && $Sp::voids() === [], 'counted again, the incident colours its server again');
    check(!$Sp::skip($possSp ?? 0, 'asha', true)['ok'], 'an incident without a server is refused');
    foreach ([$Sp::STATE_KEY, $Sp::CURSOR_KEY, $Sp::VOIDS_KEY] as $key) {
        Capsule::table('tbladdonmodules')->where('setting', $key)->delete();
    }

    $calls = [];
    $possSp = Capsule::table('tblsahdevcli_incidents')->insertGetId(['incident_num' => 'INC-SP', 'title' => 'Surge', 'status' => 'Possible', 'ticket_ids_json' => '[]', 'detected_at' => $t0, 'created_at' => $t0]);
    check(!$Sp::publish($possSp, 'asha', ['title' => 'x', 'message' => 'y'], $client)['ok'] && !$Sp::publish($incId, 'asha', ['title' => 'Kaiser', 'message' => ' '], $client)['ok'] && !$calls, 'a Possible incident or an empty message is refused before any call');
    check($Sp::publish($incId, 'asha', ['title' => 'Kaiser', 'message' => 'Uploads fail.'])['message'] === $Sp::NOT_CONNECTED, 'publishing needs Sahdev Cloud');
    $replies = [[200, ['status' => 'success', 'incident' => ['key' => 'INC-1', 'status' => 'investigating', 'url' => 'https://sahdev.app/status/acme/incidents/7']]]];
    $r = $Sp::publish($incId, 'asha', ['title' => 'Storage problem on Kaiser', 'impact' => 'major', 'status' => 'investigating', 'message' => "Uploads may fail.\r\nWe are on it."], $client);
    $b = $calls[0]['body'];
    check($r['ok'] && $calls[0]['method'] === 'PUT' && $calls[0]['path'] === '/api/v1/status/incidents/INC-1' && $b['components'] === ['server:7'] && $b['impact'] === 'major'
        && $b['message'] === "Uploads may fail.\nWe are on it." && preg_match('/^u[0-9a-f]{24}$/', $b['update_key']) && preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $b['started_at']), 'publishing sends the notice, its server and the first update: ' . json_encode($b));
    check($inc()->status_page_state === 'investigating' && Capsule::table(Center::EVENTS)->where('incident_id', $incId)->where('body', 'like', 'Published on the Sahdev status page (Investigating)%')->exists(), 'the incident remembers it and the timeline says so');
    $calls = [];
    $Sp::publish($incId, 'asha', ['title' => 'Storage problem on Kaiser', 'impact' => 'major', 'status' => 'monitoring', 'message' => 'A fix is in place.'], $client);
    $Sp::publish($incId, 'asha', ['title' => 'Storage problem on Kaiser', 'impact' => 'major', 'status' => 'monitoring', 'message' => 'A fix is in place.'], $client);
    check(count($calls) === 2 && !isset($calls[0]['body']['started_at']) && $calls[0]['body']['update_key'] === $calls[1]['body']['update_key'] && $inc()->status_page_state === 'monitoring', 'an update keeps the start time; the same update twice has one key, so Cloud adds it once');
    $replies = [[422, ['message' => 'The title field is required.', 'errors' => ['title' => ['The title field is required.']]]], [403, ['status' => 'error', 'code' => 'feature_not_in_plan']]];
    $r1 = $Sp::publish($incId, 'asha', ['title' => 'x', 'message' => 'y', 'status' => 'resolved'], $client);
    $r2 = $Sp::publish($incId, 'asha', ['title' => 'x', 'message' => 'y', 'status' => 'resolved'], $client);
    check(!$r1['ok'] && $r1['message'] === 'Sahdev Cloud did not accept this: The title field is required.' && strpos($r2['message'], 'no Status page') !== false && $inc()->status_page_state === 'monitoring', 'refusals are explained and change nothing');
    $d10 = Page::render(['incident' => $inc()] + $ctx8);
    check(strpos($d10, 'Sahdev status page <span class="ic-pill is-warn">Monitoring</span>') !== false && strpos($d10, 'name="sp_message"') !== false && strpos($d10, 'name="incident_status_page_remove"') !== false
        && strpos($d10, 'Post update') !== false && strpos($d10, 'name="action"') === false, 'the incident page shows the notice, an update form and Take down');
    Capsule::table('tblsahdevcli_incidents')->where('id', $incId)->update(['status' => 'Resolved']);
    $d10 = Page::render(['incident' => $inc()] + $ctx8);
    check(strpos($d10, 'Still open for customers') !== false && strpos($d10, '<option value="resolved" selected>') !== false, 'resolved here but open for customers: the form offers Resolved');
    $calls = [];
    $replies = [[404, ['status' => 'error', 'code' => 'incident_not_found']]];
    $r = $Sp::remove($incId, 'asha', $client);
    check($r['ok'] && $calls[0]['method'] === 'DELETE' && $calls[0]['path'] === '/api/v1/status/incidents/INC-1' && $inc()->status_page_state === null && !$Sp::remove($incId, 'asha', $client)['ok'], 'take down clears it, also when Cloud no longer has it');

    // 10b. Status page 2 (6.8.7): incidents mirror both ways, Hide / Show again, posting server incidents by themselves.
    foreach (['status_page_key', 'status_page_hidden', 'kind', 'starts_at', 'ends_at'] as $col) {
        check($S->hasColumn('tblsahdevcli_incidents', $col), "incidents gain {$col}");
    }
    check(Capsule::table('tblsahdevcli_incidents')->where('id', $legacy)->value('kind') === 'incident', 'incidents from before 6.8.7 are incidents');
    $events = function ($id, $kind) { return Capsule::table(Center::EVENTS)->where('incident_id', $id)->where('kind', $kind)->count(); };
    $mirror = function ($key) { return Capsule::table('tblsahdevcli_incidents')->where('status_page_key', $key)->first(); };
    $own = Capsule::table('tblsahdevcli_incidents')->insertGetId(['incident_num' => 'INC-SP2', 'title' => 'db08 slow', 'severity' => 'High', 'status' => 'Active', 'source' => 'server_check',
        'server_id' => 8, 'server_name' => 'db08', 'cluster_key' => 'server_8sp', 'ticket_ids_json' => '[]', 'detected_at' => $t0, 'created_at' => $t0]);
    $calls = [];
    $replies = [];
    $Sp::publish($own, 'asha', ['title' => 'Database slowness', 'impact' => 'major', 'status' => 'investigating', 'message' => 'Some sites are slow.'], $client);
    $ownKey = $calls[0]['body']['update_key'];
    $feed1 = [
        ['key' => 'INC-SP2', 'origin' => 'whmcs', 'kind' => 'incident', 'title' => 'Database slowness', 'impact' => 'major', 'status' => 'identified', 'hidden' => false, 'deleted' => false, 'components' => ['server:8'],
            'updates' => [['key' => $ownKey, 'status' => 'investigating', 'message' => 'Some sites are slow.', 'origin' => 'whmcs'], ['key' => 'pu-1', 'status' => 'identified', 'message' => 'We found the cause.', 'origin' => 'portal']]],
        ['key' => 'p-1', 'origin' => 'portal', 'kind' => 'incident', 'title' => 'Network trouble', 'impact' => 'major', 'status' => 'investigating', 'hidden' => false, 'deleted' => false,
            'started_at' => '2026-12-04T09:30:00Z', 'components' => ['server:7', 'server:9'], 'updates' => [['key' => 'pu-2', 'status' => 'investigating', 'message' => 'Looking into it.', 'origin' => 'portal']]],
    ];
    $feed2 = [
        ['key' => 'p-2', 'origin' => 'portal', 'kind' => 'maintenance', 'title' => 'Kernel upgrade', 'impact' => 'none', 'status' => 'scheduled', 'hidden' => false, 'deleted' => false,
            'starts_at' => '2026-12-06T14:00:00Z', 'ends_at' => '2026-12-06T16:00:00Z', 'components' => ['server:8'], 'updates' => [['key' => 'pu-3', 'status' => 'scheduled', 'message' => 'Short reboot.', 'origin' => 'portal']]],
        ['key' => 'p-3', 'origin' => 'portal', 'kind' => 'notice', 'title' => 'New phone hours', 'impact' => 'none', 'status' => 'investigating', 'hidden' => false, 'deleted' => false, 'components' => [], 'updates' => []],
        ['key' => 'INC-GONE', 'origin' => 'whmcs', 'kind' => 'incident', 'title' => 'Deleted in WHMCS', 'status' => 'investigating', 'deleted' => false, 'components' => [], 'updates' => []],
    ];
    $count = Capsule::table('tblsahdevcli_incidents')->count();
    $calls = [];
    Push::$sent = [];
    $replies = [[200, ['incidents' => $feed1, 'cursor' => 'c1', 'more' => true]], [200, ['incidents' => $feed2, 'cursor' => 'c2', 'more' => false]]];
    $r = $Sp::pull($client);
    check($r === ['applied' => 4] && count($calls) === 2 && $calls[0]['query'] === 'since=&limit=100' && $calls[1]['query'] === 'since=c1&limit=100'
        && Capsule::table('tbladdonmodules')->where('setting', $Sp::CURSOR_KEY)->value('value') === 'c2', 'pull reads page after page while there is more, and keeps where it stopped: ' . json_encode([$r, $calls]));
    check($row($own)->status_page_state === 'identified' && $events($own, 'status_page') === 1
        && Capsule::table(Center::EVENTS)->where('incident_id', $own)->where('kind', 'status_page')->value('body') === 'Status page update from the portal (Identified): We found the cause.',
        'an update written in the portal lands on the timeline; ours do not come back');
    $p1 = $mirror('p-1');
    check($p1 && $p1->source === 'status_page' && $p1->kind === 'incident' && $p1->severity === 'High' && $p1->status === 'Active' && (int) $p1->server_id === 7 && $p1->server_name === 'Kaiser'
        && $p1->status_page_state === 'investigating' && $p1->detected_at === date('Y-m-d H:i:s', strtotime('2026-12-04T09:30:00Z')) && $events($p1->id, 'opened') === 1 && $events($p1->id, 'status_page') === 1,
        'an incident written in the portal appears here with its server, severity and updates: ' . json_encode($p1));
    $p2 = $mirror('p-2');
    $p3 = $mirror('p-3');
    $from = strtotime('2026-12-06T14:00:00Z');
    $to = strtotime('2026-12-06T16:00:00Z');
    check($p2->kind === 'maintenance' && $p2->status === 'Active' && $p2->severity === 'Low' && $p2->starts_at === date('Y-m-d H:i:s', $from) && $p2->ends_at === date('Y-m-d H:i:s', $to)
        && (int) $p2->server_id === 8 && $p2->status_page_state === 'scheduled', 'planned maintenance comes with its time window: ' . json_encode($p2));
    check($p3->kind === 'notice' && $p3->server_id === null && !Capsule::table('tblsahdevcli_incidents')->where('incident_num', 'INC-GONE')->orWhere('status_page_key', 'INC-GONE')->exists()
        && Capsule::table('tblsahdevcli_incidents')->count() === $count + 3, 'a notice without a server; an incident posted from WHMCS and deleted here is never brought back');
    // 6.9.21: what the tenant writes on the status page reaches staff like any other incident (browser, header, phone).
    $spAlert = function ($id, $kind) { return Capsule::table(Team::ALERTS)->where('incident_id', $id)->where('kind', $kind)->orderBy('admin_id')->get()->all(); };
    $a1 = $spAlert($p1->id, 'opened');
    check(array_map(function ($a) { return (int) $a->admin_id; }, $a1) === [1, 2, 3] && $a1[0]->title === 'Incident on your status page: Network trouble' && $a1[0]->body === 'Looking into it.'
        && count(array_filter(Push::$sent, function ($p) use ($p1) { return $p['data']['incident_id'] === (string) $p1->id && $p['data']['kind'] === 'opened'; })) === 3,
        'a new incident written on the status page alerts everyone with access, with a phone push: ' . json_encode($a1));
    check(($spAlert($p2->id, 'opened')[0]->title ?? '') === 'Planned maintenance on your status page: Kernel upgrade' && ($spAlert($p3->id, 'opened')[0]->title ?? '') === 'Notice on your status page: New phone hours',
        'maintenance and notices are announced with their kind');
    $ownUp = $spAlert($own, 'update');
    check(count($ownUp) === 3 && $ownUp[0]->title === 'INC-SP2: status page update (Identified)' && $ownUp[0]->body === 'We found the cause.', 'an update written in the portal alerts staff: ' . json_encode($ownUp));
    check(!$spAlert($p1->id, 'update'), 'a new item\'s first update is in its own alert, not a second one');
    $before = Capsule::table(Center::EVENTS)->count();
    $alertsBefore = Capsule::table(Team::ALERTS)->count();
    Capsule::table('tbladdonmodules')->where('setting', $Sp::CURSOR_KEY)->delete();
    $replies = [[200, ['incidents' => $feed1, 'cursor' => 'c1', 'more' => true]], [200, ['incidents' => $feed2, 'cursor' => 'c2', 'more' => false]]];
    check($Sp::pull($client) === ['applied' => 0] && Capsule::table(Center::EVENTS)->count() === $before && Capsule::table('tblsahdevcli_incidents')->count() === $count + 3
        && Capsule::table(Team::ALERTS)->count() === $alertsBefore, 'the same feed twice changes nothing and alerts nobody again');
    $old = Carbon::now()->subDays(3)->toIso8601String();
    $replies = [[200, ['incidents' => [['key' => 'p-8', 'origin' => 'portal', 'kind' => 'incident', 'title' => 'Old outage', 'impact' => 'minor', 'status' => 'investigating', 'hidden' => false, 'deleted' => false,
        'updated_at' => $old, 'components' => [], 'updates' => [['key' => 'pu-8', 'status' => 'investigating', 'message' => 'Old.', 'origin' => 'portal', 'posted_at' => $old]]],
        ['key' => 'p-3', 'origin' => 'portal', 'kind' => 'notice', 'title' => 'New phone hours', 'impact' => 'none', 'status' => 'investigating', 'hidden' => false, 'deleted' => false, 'updated_at' => $old,
            'components' => [], 'updates' => [['key' => 'pu-9', 'status' => 'investigating', 'message' => 'Old note.', 'origin' => 'portal', 'posted_at' => $old]]]], 'cursor' => 'c2', 'more' => false]]];
    check($Sp::pull($client) === ['applied' => 2] && $mirror('p-8') && Capsule::table(Team::ALERTS)->count() === $alertsBefore && $events($p3->id, 'status_page') === 1,
        'items and updates more than a day old are mirrored without alerts, so a first read of an old feed is quiet');
    $p8 = (int) $mirror('p-8')->id;
    Capsule::table(Team::ALERTS)->where('incident_id', $p8)->delete();
    Capsule::table(Center::EVENTS)->where('incident_id', $p8)->delete();
    Capsule::table('tblsahdevcli_incidents')->where('status_page_key', 'p-8')->delete();

    $ctx10 = ['possible' => $all('Possible'), 'active' => $all(Center::OPEN), 'resolved' => $all('Resolved'), 'tab' => 'incidents'] + $ctx;
    $c10 = Page::counts($ctx10);
    $openIncidents = count(array_filter($ctx10['active'], function ($i) { return $i->kind === 'incident'; }));
    check($c10['open'] === $openIncidents && $openIncidents === count($ctx10['active']) - 2 && !Center::needsLead($p2) && !Center::needsLead($p3) && Center::needsLead($p1),
        'maintenance and notices are not open incidents and need nobody: ' . json_encode($c10));
    check(Feed::summary(3)['counts']['open'] === $openIncidents, 'the header counts the same');
    Carbon::setTestNow($t0->copy()->addHours(5));
    Team::remind();
    check(Capsule::table(Team::ALERTS)->where('kind', 'reminder')->where('incident_id', $p1->id)->count() === 3
        && !Capsule::table(Team::ALERTS)->where('kind', 'reminder')->whereIn('incident_id', [$p2->id, $p3->id])->exists(), 'an incident from the status page nobody leads is reminded; maintenance and notices are not');
    Carbon::setTestNow($t0->copy()->addMinutes(30));
    $list = Page::render($ctx10);
    $win = date('j M H:i', $from) . '–' . date(date('Y-m-d', $from) === date('Y-m-d', $to) ? 'H:i' : 'j M H:i', $to);
    check(strpos($list, 'Planned maintenance · ' . $win) !== false && strpos($list, '>Notice</span>') !== false && substr_count($list, 'From the status page') === 3,
        'lists mark maintenance with its window, notices, and what came from the status page');
    check(strpos($list, 'name="status_page_auto" value="1" />') !== false && strpos($list, 'name="action"') === false, 'the incident settings offer posting by itself, off by default');
    $d2 = Page::render(['incident' => $p2] + $ctx10);
    check(strpos($d2, 'Written in the Sahdev portal') !== false && strpos($d2, '<option value="scheduled" selected>') !== false && strpos($d2, '<option value="completed">') !== false
        && strpos($d2, 'name="incident_status_page_hide"') !== false && strpos($d2, 'name="action"') === false, 'maintenance offers its own stages, Hide and Take down');

    $calls = [];
    $r = $Sp::hide($own, 'asha', true, $client);
    check($r['ok'] && $calls[0]['method'] === 'PUT' && $calls[0]['path'] === '/api/v1/status/incidents/INC-SP2' && $calls[0]['body'] === ['hidden' => true] && (int) $row($own)->status_page_hidden === 1,
        'Hide sends only hidden: true: ' . json_encode($calls));
    $dh = Page::render(['incident' => $row($own)] + $ctx10);
    check(strpos($dh, 'Hidden on your status page') !== false && strpos($dh, 'name="sp_hidden" value="0"') !== false && strpos($dh, 'Show again') !== false, 'the incident page says it is hidden and offers Show again');
    $calls = [];
    check($Sp::hide($own, 'asha', false, $client)['ok'] && $calls[0]['body'] === ['hidden' => false] && (int) $row($own)->status_page_hidden === 0
        && strpos(Page::render(['incident' => $row($own)] + $ctx10), 'name="sp_hidden" value="1"') !== false, 'Show again sends hidden: false');
    check(!$Sp::hide($incId, 'asha', true, $client)['ok'], 'only what is on the status page can be hidden');
    $calls = [];
    $Sp::publish((int) $p1->id, 'asha', ['title' => 'Network trouble', 'impact' => 'major', 'status' => 'identified', 'message' => 'A router was replaced.'], $client);
    $p1Key = $calls[0]['body']['update_key'];
    check($calls[0]['path'] === '/api/v1/status/incidents/p-1' && !isset($calls[0]['body']['started_at']), 'updates to a portal incident go to its own key');

    Capsule::table('tblsahdevcli_incidents')->where('id', $p3->id)->update(['status' => 'Investigating']);
    $feed3 = [
        array_merge($feed1[0], ['hidden' => true]),
        array_merge($feed1[1], ['status' => 'resolved', 'resolved_at' => '2026-12-04T11:00:00Z', 'updates' => array_merge($feed1[1]['updates'], [
            ['key' => $p1Key, 'status' => 'identified', 'message' => 'A router was replaced.', 'origin' => 'whmcs'], ['key' => 'pu-4', 'status' => 'resolved', 'message' => 'Fixed.', 'origin' => 'portal']])]),
        ['key' => 'p-2', 'origin' => 'portal', 'deleted' => true],
        array_merge($feed2[1], ['status' => 'identified']),
    ];
    $calls = [];
    $replies = [[200, ['incidents' => $feed3, 'cursor' => 'c3', 'more' => false]]];
    check($Sp::pull($client) === ['applied' => 4] && $calls[0]['query'] === 'since=c2&limit=100', 'the next run starts where the last one stopped');
    check((int) $row($own)->status_page_hidden === 1 && $events($own, 'status_page') === 2
        && Capsule::table(Center::EVENTS)->where('incident_id', $own)->where('kind', 'status_page')->orderBy('id', 'desc')->value('body') === 'Edited on the Sahdev status page: hidden from customers.',
        'hidden in the portal shows here, on the timeline too (6.9.25); no update repeats');
    $p1 = $row($p1->id);
    check($p1->status === 'Resolved' && $p1->resolved_at === date('Y-m-d H:i:s', strtotime('2026-12-04T11:00:00Z')) && $p1->closed_by === 'Sahdev status page' && $events($p1->id, 'status_page') === 2
        && Capsule::table(Center::EVENTS)->where('incident_id', $p1->id)->where('kind', 'status')->value('body') === 'Active → Resolved. Changed on the Sahdev status page.', 'resolved in the portal resolves it here, once: ' . json_encode($p1));
    $p2 = $row($p2->id);
    check($p2 && $p2->status === 'Resolved' && $p2->status_page_state === null && strpos((string) Capsule::table(Center::EVENTS)->where('incident_id', $p2->id)->where('kind', 'status')->value('body'), 'Deleted on the Sahdev status page') !== false,
        'deleted in the portal: resolved here with a note, never deleted');
    check($row($p3->id)->status === 'Investigating' && $row($p3->id)->status_page_state === 'identified', '"Being handled" stays while the page says it is still open');
    $replies = [[200, ['incidents' => [['key' => 'INC-SP2', 'origin' => 'whmcs', 'deleted' => true]], 'cursor' => 'c4', 'more' => false]]];
    $Sp::pull($client);
    check($row($own)->status_page_state === null && (int) $row($own)->status_page_hidden === 0
        && Capsule::table(Center::EVENTS)->where('incident_id', $own)->where('body', 'like', 'Taken down from the Sahdev status page in the Sahdev portal%')->exists(), 'taken down in the portal: the incident here knows');

    // 6.9.25: edits made in the portal (words and times of updates, title, impact, times, servers) reach the timeline;
    // staff choose the time an update shows.
    $whenOf = function ($v) { return date('Y-m-d H:i:s', strtotime($v)); };
    $ed = Capsule::table('tblsahdevcli_incidents')->insertGetId(['incident_num' => 'INC-ED1', 'title' => 'mx02 queue', 'severity' => 'High', 'status' => 'Active', 'source' => 'server_check',
        'server_id' => 8, 'server_name' => 'db08', 'cluster_key' => 'server_8ed', 'ticket_ids_json' => '[]', 'detected_at' => $t0, 'created_at' => $t0]);
    $calls = [];
    check($Sp::publish($ed, 'asha', ['title' => 'Mail delays', 'impact' => 'major', 'status' => 'investigating', 'message' => 'Looking.'], $client)['ok']
        && $calls[0]['body']['components'] === ['server:8'] && !isset($calls[0]['body']['posted_at'])
        && $Sp::seen($row($ed)) === ['title' => 'Mail delays', 'impact' => 'major', 'components' => ['server:8']], 'publishing keeps what customers see: ' . json_encode($Sp::seen($row($ed))));
    $k1 = $calls[0]['body']['update_key'];
    check(Capsule::table(Center::EVENTS)->where('incident_id', $ed)->where('kind', 'publish')->value('ref') === $k1, 'the timeline entry of a WHMCS post keeps its key');
    $local = Carbon::now()->subHour()->format('Y-m-d\TH:i');
    $calls = [];
    check($Sp::publish($ed, 'asha', ['title' => 'Mail delays', 'impact' => 'major', 'status' => 'investigating', 'message' => 'Still looking.', 'posted_at' => $local, 'tz_offset' => '-330'], $client)['ok']
        && !isset($calls[0]['body']['components']) && $calls[0]['body']['posted_at'] === gmdate('Y-m-d\TH:i:s\Z', strtotime($local . ' UTC') - 330 * 60),
        'a later update keeps the servers the page lists and sends the time staff picked, in UTC: ' . json_encode($calls[0]['body'] ?? null));
    $k2 = $calls[0]['body']['update_key'];
    $at2 = $calls[0]['body']['posted_at'];
    check(strpos((string) Capsule::table(Center::EVENTS)->where('ref', $k2)->value('body'), '(Investigating, shown at ' . date('j M Y, H:i', strtotime($at2)) . '): Still looking.') !== false, 'the timeline says when customers see it');
    $calls = [];
    $soon = $Sp::publish($ed, 'asha', ['title' => 'Mail delays', 'status' => 'investigating', 'message' => 'x', 'posted_at' => Carbon::now()->addHour()->toIso8601String()], $client);
    $long = $Sp::publish($ed, 'asha', ['title' => 'Mail delays', 'status' => 'investigating', 'message' => 'x', 'posted_at' => Carbon::now()->subDays(40)->toIso8601String()], $client);
    $junk = $Sp::publish($ed, 'asha', ['title' => 'Mail delays', 'status' => 'investigating', 'message' => 'x', 'posted_at' => 'soon-ish'], $client);
    check(!$soon['ok'] && $soon['message'] === 'The time of an update cannot be in the future.' && !$long['ok'] && $long['message'] === 'Pick a time in the last 30 days.'
        && !$junk['ok'] && !$calls, 'a time in the future, over 30 days back or unreadable is refused before anything is sent');
    check($Sp::postedAt('') === [null, ''] && $Sp::postedAt(Carbon::now()->subMinute()->toIso8601String()) === [null, ''], 'empty, or the last two minutes, is now');
    $edItem = ['key' => 'INC-ED1', 'origin' => 'whmcs', 'kind' => 'incident', 'title' => 'Mail delays', 'impact' => 'major', 'status' => 'investigating', 'hidden' => false, 'deleted' => false,
        'components' => ['server:8'], 'updates' => [['key' => $k1, 'status' => 'investigating', 'message' => 'Looking.', 'origin' => 'whmcs', 'posted_at' => $t0->toIso8601String()],
            ['key' => $k2, 'status' => 'investigating', 'message' => 'Still looking.', 'origin' => 'whmcs', 'posted_at' => $at2]]];
    $evs = function ($id) { return Capsule::table(Center::EVENTS)->where('incident_id', $id)->count(); };
    $before = $evs($ed);
    $replies = [[200, ['incidents' => [$edItem], 'cursor' => 'c4', 'more' => false]]];
    $Sp::pull($client);
    check($evs($ed) === $before && (json_decode((string) Capsule::table(Center::EVENTS)->where('ref', $k1)->value('meta_json'), true)['posted_at'] ?? '') === $whenOf($t0->toIso8601String()),
        'our own posts coming back add nothing; their times are kept for later');
    Push::$sent = [];
    Capsule::table(Team::ALERTS)->delete();
    $edited = array_merge($edItem, ['title' => 'Email delays', 'impact' => 'critical', 'updates' => [array_merge($edItem['updates'][0], ['message' => 'Looking into mail.']), $edItem['updates'][1]]]);
    $replies = [[200, ['incidents' => [$edited], 'cursor' => 'c4', 'more' => false]]];
    $Sp::pull($client);
    $news = Capsule::table(Center::EVENTS)->where('incident_id', $ed)->where('kind', 'status_page')->orderBy('id')->pluck('body')->all();
    check($news === ['Status page update (Investigating) changed in the portal: Looking into mail.', 'Edited on the Sahdev status page: title "Email delays"; impact Critical.'],
        'words, title and impact changed in the portal show on the timeline: ' . json_encode($news));
    $edAlerts = array_values(array_unique(Capsule::table(Team::ALERTS)->where('incident_id', $ed)->pluck('title')->all()));
    check($edAlerts === ['INC-ED1: status page update changed (Investigating)'], 'staff hear of it once: ' . json_encode($edAlerts));
    check($row($ed)->title === 'mx02 queue', 'the title staff gave it stays theirs');
    $dEd = Page::render(['incident' => $row($ed)] + $ctx10);
    check(strpos($dEd, 'name="sp_title" class="form-control input-sm" maxlength="200" value="Email delays"') !== false && strpos($dEd, '<option value="critical" selected>') !== false
        && strpos($dEd, 'name="sp_time"') !== false && strpos($dEd, 'name="sp_tz"') !== false && strpos($dEd, 'name="action"') === false,
        'the WHMCS form starts from what customers see, so its next post keeps the edit, and offers the time of the update');
    $replies = [[200, ['incidents' => [$edited], 'cursor' => 'c4', 'more' => false]]];
    $before = $evs($ed);
    $Sp::pull($client);
    check($evs($ed) === $before, 'reading the same edit again adds nothing');
    $moved = gmdate('Y-m-d\TH:i:s\Z', strtotime($at2) - 1800);
    $replies = [[200, ['incidents' => [array_merge($edited, ['updates' => [$edited['updates'][0], array_merge($edited['updates'][1], ['posted_at' => $moved])]])], 'cursor' => 'c4', 'more' => false]]];
    $Sp::pull($client);
    check(Capsule::table(Center::EVENTS)->where('incident_id', $ed)->orderBy('id', 'desc')->value('body') === 'Status page update (Investigating) changed in the portal, now shown at ' . date('j M Y, H:i', strtotime($moved)) . ': Still looking.',
        'a new time for an update shows too');
    // Posted from WHMCS before 6.9.25: its entry has no key, and is found by its words.
    Capsule::table(Center::EVENTS)->insert(['incident_id' => $ed, 'kind' => 'publish', 'actor' => 'asha', 'body' => 'Sahdev status page update (Monitoring): Old words.', 'created_at' => $t0]);
    $before = $evs($ed);
    $replies = [[200, ['incidents' => [array_merge($edited, ['updates' => [['key' => 'u-old', 'status' => 'monitoring', 'message' => 'Old words.', 'origin' => 'whmcs']]])], 'cursor' => 'c4', 'more' => false]]];
    $Sp::pull($client);
    check($evs($ed) === $before && Capsule::table(Center::EVENTS)->where('incident_id', $ed)->where('body', 'Sahdev status page update (Monitoring): Old words.')->value('ref') === 'u-old',
        'an older WHMCS post is matched by its words, not added again');
    // Written in the portal: the columns follow the page, and the change is noted and alerted.
    $replies = [[200, ['incidents' => [['key' => 'p-20', 'origin' => 'portal', 'kind' => 'maintenance', 'title' => 'Router swap', 'impact' => 'minor', 'status' => 'scheduled', 'hidden' => false,
        'deleted' => false, 'starts_at' => '2026-12-05T14:00:00Z', 'ends_at' => '2026-12-05T15:00:00Z', 'components' => ['server:8'], 'updates' => [['key' => 'pu-20', 'status' => 'scheduled', 'message' => 'Swap.', 'origin' => 'portal']]]],
        'cursor' => 'c4', 'more' => false]]];
    $Sp::pull($client);
    $p20 = $mirror('p-20');
    Capsule::table('tblsahdevcli_incidents')->where('id', $p20->id)->update(['status_page_seen' => null]); // as if mirrored before 6.9.25
    Capsule::table(Team::ALERTS)->delete();
    $replies = [[200, ['incidents' => [['key' => 'p-20', 'origin' => 'portal', 'kind' => 'maintenance', 'title' => 'Core router swap', 'impact' => 'minor', 'status' => 'scheduled', 'hidden' => false,
        'deleted' => false, 'starts_at' => '2026-12-05T14:00:00Z', 'ends_at' => '2026-12-05T16:00:00Z', 'components' => ['server:8'], 'updates' => [['key' => 'pu-20', 'status' => 'scheduled', 'message' => 'Swap.', 'origin' => 'portal']]]],
        'cursor' => 'c4', 'more' => false]]];
    $Sp::pull($client);
    $p20 = $mirror('p-20');
    $p20Note = Capsule::table(Center::EVENTS)->where('incident_id', $p20->id)->orderBy('id', 'desc')->value('body');
    check($p20->title === 'Core router swap' && $p20->ends_at === $whenOf('2026-12-05T16:00:00Z')
        && $p20Note === 'Edited on the Sahdev status page: title "Core router swap"; ends ' . date('j M Y, H:i', strtotime('2026-12-05T16:00:00Z')) . '.'
        && Capsule::table(Team::ALERTS)->where('incident_id', $p20->id)->where('title', $p20->incident_num . ': edited on your status page')->exists(),
        'an item written in the portal follows its edits, noted and alerted, also one mirrored before 6.9.25: ' . json_encode([$p20->title, $p20->ends_at, $p20Note]));
    $calls = [];
    $replies = [[200, ['incidents' => [], 'cursor' => 'c4', 'more' => true]]];
    check($Sp::pull($client) === ['applied' => 0] && count($calls) === 1, 'no new cursor: it stops instead of asking for the same page again');
    $calls = [];
    $replies = [];
    for ($i = 5; $i <= 11; $i++) {
        $replies[] = [200, ['incidents' => [], 'cursor' => 'c' . $i, 'more' => true]];
    }
    $Sp::pull($client);
    check(count($calls) === 5 && Capsule::table('tbladdonmodules')->where('setting', $Sp::CURSOR_KEY)->value('value') === 'c9', 'at most five pages per run; the rest waits for the next run');
    $replies = [[403, ['status' => 'error', 'code' => 'feature_not_in_plan']]];
    check($Sp::pull($client) === ['applied' => 0, 'error' => 'feature_not_in_plan'], 'a refusal is reported, for the six-hour wait');
    // 6.8.8: a cursor Cloud refuses is dropped, so the next run starts over instead of failing on it forever.
    Capsule::table('tbladdonmodules')->updateOrInsert(['module' => 'sahdevcloud', 'setting' => $Sp::CURSOR_KEY], ['value' => 'stale']);
    $calls = [];
    $replies = [[422, ['status' => 'error', 'code' => 'bad_cursor', 'message' => 'The cursor is not one this API gave. Start again without it.']], [200, ['status' => 'success', 'incidents' => [], 'cursor' => '', 'more' => false]]];
    check($Sp::pull($client) === ['applied' => 0, 'error' => 'bad_cursor'] && $calls[0]['query'] === 'since=stale&limit=100' && !Capsule::table('tbladdonmodules')->where('setting', $Sp::CURSOR_KEY)->exists(),
        'a cursor Cloud no longer accepts is dropped');
    check($Sp::pull($client) === ['applied' => 0] && $calls[1]['query'] === 'since=&limit=100', 'so the next run reads everything again');

    $calls = [];
    $replies = [];
    check($Sp::autoPublish($client) === ['published' => 0, 'resolved' => 0] && !$calls && !$Sp::autoOn(), 'posting by itself is off by default');
    Capsule::table('tblsahdevcli_incidents')->where('id', $fresh)->update(['status' => 'Resolved']);
    $mkA = function ($num, $status) use ($t0) {
        return Capsule::table('tblsahdevcli_incidents')->insertGetId(['incident_num' => $num, 'title' => 'web09: disk /home 99% full', 'severity' => 'Critical', 'status' => $status, 'source' => 'server_check',
            'server_id' => 9, 'server_name' => 'web09', 'cluster_key' => 'server_9' . $num, 'ticket_ids_json' => '[]', 'detected_at' => $t0, 'created_at' => $t0]);
    };
    $a1 = $mkA('INC-A1', 'Active');
    $a3 = $mkA('INC-A3', 'Possible');
    $Sp::setAuto(true);
    $r = $Sp::autoPublish($client);
    $b = $calls[0]['body'] ?? [];
    check($r === ['published' => 1, 'resolved' => 0] && count($calls) === 1 && $calls[0]['path'] === '/api/v1/status/incidents/INC-A1' && $b['title'] === 'Service disruption' && $b['impact'] === 'critical'
        && $b['status'] === 'investigating' && $b['components'] === ['server:9'] && strpos($b['message'], 'web09') === false && $row($a1)->status_page_state === 'investigating' && $row($a3)->status_page_state === null,
        'when on, a confirmed server incident is posted with a plain message that names no server; one to review is not: ' . json_encode($calls));
    $calls = [];
    check($Sp::autoPublish($client) === ['published' => 0, 'resolved' => 0] && !$calls, 'posted once');
    $Sp::remove($a1, 'asha', $client);
    $calls = [];
    check($Sp::autoPublish($client)['published'] === 0 && !$calls, 'taken down by staff: never posted again by itself');
    $a2 = $mkA('INC-A2', 'Active');
    $Sp::autoPublish($client);
    Capsule::table('tblsahdevcli_incidents')->where('id', $a2)->update(['status' => 'Resolved']);
    $calls = [];
    $r = $Sp::autoPublish($client);
    check($r === ['published' => 0, 'resolved' => 1] && $calls[0]['path'] === '/api/v1/status/incidents/INC-A2' && $calls[0]['body']['status'] === 'resolved' && !isset($calls[0]['body']['title'])
        && $row($a2)->status_page_state === 'resolved', 'resolved here: a Resolved update follows, keeping the title on the page: ' . json_encode($calls));
    $calls = [];
    check($Sp::autoPublish($client) === ['published' => 0, 'resolved' => 0] && !$calls, 'and only once');
    $a4 = $mkA('INC-A4', 'Active');
    $calls = [];
    $Sp::cron($client);
    $last = end($calls);
    check($last['method'] === 'PUT' && $last['path'] === '/api/v1/status/incidents/INC-A4', 'cron posts it with its run when on: ' . json_encode(array_column($calls, 'path')));
    $Sp::setAuto(false);

    // 10c. Server locations for the status page's map (6.9.16): typed on the Servers page, sent with each server, newer ones from the portal taken.
    $loc = function ($sid) { return Capsule::table('tblsahdevcli_server_telemetry')->where('server_id', $sid)->first(['location_name', 'location_lat', 'location_lng', 'location_changed_at']); };
    $sentLoc = function () use ($Sp) { $out = []; foreach ($Sp::components() as $c) { $out[$c['key']] = $c['location'] ?? null; } return $out; };
    check($Sp::saveLocations([7 => ' Frankfurt, DE ', 8 => ''], [7 => '', 8 => '10'], []) === 1 && $loc(7)->location_name === 'Frankfurt, DE' && $loc(7)->location_lat === null
        && preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $loc(7)->location_changed_at) && $loc(8)->location_changed_at === null,
        'a location typed on the Servers page is kept with the time it changed; an empty one never set is ignored');
    $at7 = $loc(7)->location_changed_at;
    check($Sp::saveLocations([7 => 'Frankfurt, DE', 8 => ''], [], []) === 0 && $loc(7)->location_changed_at === $at7, 'saving the page again changes nothing, so it never overrides a newer change from the portal');
    $s1 = $sentLoc();
    check($s1['server:7'] === ['name' => 'Frankfurt, DE', 'lat' => null, 'lng' => null, 'changed_at' => $at7] && $s1['server:8'] === null, 'each server carries its location; one never placed carries none: ' . json_encode($s1));
    $later = gmdate('Y-m-d\TH:i:s\Z', time() + 120);
    $taken = $Sp::takeLocations([['key' => 'server:7', 'name' => 'Berlin, DE', 'lat' => 52.52, 'lng' => 13.4, 'changed_at' => gmdate('Y-m-d\TH:i:s\Z', time() - 3600)],
        ['key' => 'server:9', 'name' => 'London, GB', 'lat' => 51.51, 'lng' => -0.13, 'changed_at' => $later], ['key' => 'site:1', 'name' => 'x', 'changed_at' => $later], 'junk']);
    check($taken === 1 && $loc(7)->location_name === 'Frankfurt, DE' && $loc(9)->location_name === 'London, GB' && (float) $loc(9)->location_lat === 51.51 && $loc(9)->location_changed_at === $later,
        'a newer location from the portal is taken with its own time; an older one is not');
    check($sentLoc()['server:9'] === ['name' => 'London, GB', 'lat' => 51.51, 'lng' => -0.13, 'changed_at' => $later]
        && $Sp::takeLocations([['key' => 'server:9', 'name' => 'London, GB', 'lat' => 51.51, 'lng' => -0.13, 'changed_at' => $later]]) === 0, 'and goes back with that same time, so neither side sees a change');
    check($Sp::saveLocations([9 => 'Paris, FR'], [9 => '51.51'], [9 => '-0.13']) === 1 && $loc(9)->location_name === 'Paris, FR' && $loc(9)->location_lat === null && $loc(9)->location_lng === null,
        'a new city with the old coordinates drops them, so Sahdev Cloud places the new city');
    check($Sp::saveLocations([10 => 'Rack 4, Pune office'], [10 => '18.5204'], [10 => ' 73.8567 ']) === 1 && (float) $loc(10)->location_lat === 18.5204 && (float) $loc(10)->location_lng === 73.8567,
        'any other place keeps the latitude and longitude typed');
    check($Sp::saveLocations([11 => 'Nowhere'], [11 => '95'], [11 => 'abc']) === 1 && $loc(11)->location_lat === null && $loc(11)->location_lng === null, 'coordinates out of range or not numbers are dropped');
    check($Sp::saveLocations([7 => ''], [], []) === 1 && $loc(7)->location_name === null && $sentLoc()['server:7']['name'] === null, 'clearing sends name null, so the map drops it');
    $Sp::takeLocations([['key' => 'server:10', 'name' => null, 'lat' => null, 'lng' => null, 'changed_at' => gmdate('Y-m-d\TH:i:s\Z', time() + 300)]]);
    check($loc(10)->location_name === null && $loc(10)->location_lat === null, 'cleared in the portal: cleared here');
    Capsule::table('tbladdonmodules')->where('setting', $Sp::STATE_KEY)->delete();
    $calls = [];
    $replies = [[200, ['status' => 'success', 'page_enabled' => true, 'accepted' => 4, 'visible' => 2,
        'locations' => [['key' => 'server:8', 'name' => 'Mumbai, IN', 'lat' => 19.08, 'lng' => 72.88, 'changed_at' => gmdate('Y-m-d\TH:i:s\Z', time() + 600)]]]]];
    $Sp::cron($client);
    $body = array_column($calls[0]['body']['components'], null, 'key');
    check($loc(8)->location_name === 'Mumbai, IN' && !isset($body['server:8']['location']) && $body['server:7']['location']['name'] === null && isset($body['server:9']['location']['changed_at']),
        'cron sends the locations and takes the newer ones from the answer: ' . json_encode($body));
    $spLoc = SahdevCloud\Lib\IncidentServersPage::render(['action_url' => 'x', 'csrf' => '', 'servers' => [$srvRow(8, 'db08', []), $srvRow(10, 'Down10', [])], 'can_manage' => true,
        'can_access_server' => false, 'open_settings' => true]);
    check(strpos($spLoc, 'name="server_location[8]" value="Mumbai, IN" list="sdvCities"') !== false && strpos($spLoc, 'name="server_lat[8]" value="19.08"') !== false
        && strpos($spLoc, 'name="server_location[10]" value=""') !== false && strpos($spLoc, '<datalist id="sdvCities">') !== false && strpos($spLoc, '<option value="Frankfurt, DE">') !== false
        && strpos($spLoc, 'Location on the status page') !== false && strpos($spLoc, 'name="action"') === false, 'the Servers page shows each location with a city list');

    // 6.9.63: client area banner and ticket AI from what customers see on the status page (clients 20: server 7; 21: 7 and 9; 22: 9).
    $Pub = 'SahdevCloud\Lib\IncidentPublic';
    Capsule::table('tblsahdevcli_incidents')->update(['status_page_state' => null]);
    Capsule::table('tbladdonmodules')->updateOrInsert(['module' => 'sahdevcloud', 'setting' => $Sp::STATE_KEY], ['value' => json_encode(['enabled' => true, 'url' => 'https://status.example.com'])]);
    $pub = function ($num, $status, $stage, $server, $seen, $extra = []) {
        return Capsule::table('tblsahdevcli_incidents')->insertGetId($extra + ['incident_num' => $num, 'title' => 'Kaiser internal ' . $num, 'status' => $status, 'server_id' => $server,
            'ticket_ids_json' => '[]', 'status_page_state' => $stage, 'status_page_hidden' => 0, 'status_page_seen' => json_encode($seen), 'detected_at' => date('Y-m-d H:i:s'), 'created_at' => date('Y-m-d H:i:s')]);
    };
    $pa = $pub('INC-PA', 'Active', 'investigating', 7, ['title' => 'Slow <b>websites</b>', 'impact' => 'major']);
    SahdevCloud\Lib\IncidentCenterService::log($pa, 'publish', 'dhruval', 'Published on the Sahdev status page (Investigating): We are on it.', null, 'u1', ['url' => 'https://status.example.com/incidents/pa']);
    $pub('INC-PB', 'Possible', 'investigating', 9, ['title' => 'Possible one']);
    $pub('INC-PC', 'Active', 'investigating', 9, ['title' => 'Hidden one'], ['status_page_hidden' => 1]);
    $pub('INC-PD', 'Resolved', 'resolved', 9, ['title' => 'Mail delays'], ['resolved_at' => date('Y-m-d H:i:s', time() - 7200)]);
    $pub('INC-PF', 'Resolved', 'resolved', 9, ['title' => 'Old fix'], ['resolved_at' => date('Y-m-d H:i:s', time() - 3 * 86400)]);
    $pub('INC-PE', 'Active', 'identified', 8, ['title' => 'Network trouble', 'components' => ['server:9']]);
    $b20 = $Pub::banner(20);
    check(strpos($b20, 'Slow &lt;b&gt;websites&lt;/b&gt;') !== false && strpos($b20, '(Investigating)') !== false && strpos($b20, 'href="https://status.example.com/incidents/pa"') !== false
        && strpos($b20, 'Kaiser') === false && strpos($b20, 'Network trouble') === false, 'client 20 sees the item on its server, escaped, with its status page link, never the internal title: ' . $b20);
    $b22 = $Pub::banner(22);
    check(strpos($b22, 'Network trouble') !== false && strpos($b22, '(Identified)') !== false && strpos($b22, 'href="https://status.example.com"') !== false
        && strpos($b22, 'Possible one') === false && strpos($b22, 'Hidden one') === false && strpos($b22, 'Mail delays') === false, 'client 22 sees the portal item listing its server; not Possible, hidden or ended ones');
    check($Pub::banner(99) === '' && $Pub::aiBlock(99) === '', 'a client with no services sees nothing');
    $ai22 = $Pub::aiBlock(22);
    check(strpos($ai22, 'Network trouble | Incident | Status: Identified (ongoing) | Status page: https://status.example.com') !== false
        && strpos($ai22, 'Mail delays') !== false && strpos($ai22, '(ended ') !== false && strpos($ai22, 'Old fix') === false && strpos($ai22, 'Possible one') === false,
        'the AI hears of open items and ones that ended in the last day, with their status: ' . $ai22);
    check(strpos($Pub::aiBlock(20), 'Latest update: Published on the Sahdev status page (Investigating): We are on it.') !== false, 'the AI gets the last words customers read');
    Capsule::table('tbladdonmodules')->where('setting', $Sp::STATE_KEY)->update(['value' => json_encode(['enabled' => false, 'url' => 'https://status.example.com'])]);
    check($Pub::banner(20) === '' && $Pub::aiBlock(20) === '', 'a status page that is off shows nothing');

    check(!SahdevCloud\Lib\ModuleLogger::$warnings, 'no warnings logged: ' . json_encode(SahdevCloud\Lib\ModuleLogger::$warnings));
    Carbon::setTestNow();

    echo "PASS: incident team ({$checks} checks: schema, alerts per admin, push payload, I'm on it, lead, helpers, ask for help, leave, reminders, ticket matching, staff ticket edits, notes, false positive with rule change, status page, announcement, overview, warnings, detail, ticket card, feed for header, browser and app, old incidents, bulk false positive, resolve and delete, redesigned page and servers, Sahdev status page sync and notices, both-way mirroring, hide, posting by itself)\n";
}
