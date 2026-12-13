<?php
/**
 * Incident Center (6.1) on an in-memory SQLite database; never connects to WHMCS or Cloud.
 * Covers the migration, quiet-period auto-close, status changes, broadcast through AddTicketReply
 * (preview, skips, no double send, name fill), detection (merge, reopen, once per process), the page HTML and
 * the v2 request (6.2: new tickets only, ignored departments, server guess, usual ticket rate, server check).
 * Needs illuminate/database (Sahdev Cloud's vendor/, or set SAHDEV_VENDOR) and pdo_sqlite:
 *
 *   SAHDEV_VENDOR=/path/to/vendor/autoload.php php scratch/test_incident_center.php
 */
namespace SahdevCloud\Lib\Cloud {
    class CloudProvider
    {
        public static $clusters = [];
        public static $calls = 0;
        public static function required($settings) { return new self(); }
        public static $last = [];
        public function incidents($rows, $threshold, $names, $extra = []) { self::$calls++; self::$last = json_decode(json_encode(compact('rows', 'threshold', 'names', 'extra')), true); return ['clusters' => self::$clusters]; }
    }
}
namespace SahdevCloud\Lib {
    class PermissionService
    {
        const PERM_INCIDENTS_MANAGE = 'incidents_manage';
        const PERM_SETTINGS_MANAGE = 'settings_manage';
        public static $allowed = [1, 2];
        public static function hasPermission($adminId, $perm) { return in_array((int) $adminId, self::$allowed, true); }
    }
    class ModuleLogger
    {
        public static $warnings = [];
        public static function warning($source, $message, $ticketId = null) { self::$warnings[] = $source . ': ' . $message; }
        public static function debug(...$a) {}
        public static function error(...$a) {}
        public static function log(...$a) {}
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
    // The services load their own helpers; the doubles above stand in for ModuleLogger and CloudProvider.
    foreach (['IncidentPublic', 'IncidentCenterService', 'MonitorRules', 'ServerCheckLog', 'IncidentTickets', 'IncidentTeam', 'IncidentDetectionService', 'IncidentCenterPage'] as $file) {
        $src = preg_replace('/^\s*require_once [^\n]*\n/m', '', file_get_contents($root . "/lib/{$file}.php"));
        eval('?>' . $src);
    }

    use SahdevCloud\Lib\Cloud\CloudProvider;
    use SahdevCloud\Lib\IncidentCenterPage as Page;
    use SahdevCloud\Lib\IncidentCenterService as Center;
    use SahdevCloud\Lib\IncidentDetectionService as Detect;
    use SahdevCloud\Lib\SchemaManager;
    use WHMCS\Database\Capsule;

    $checks = 0;
    function check($ok, $msg) { global $checks; $checks++; if (!$ok) { fwrite(STDERR, "FAIL: {$msg}\n"); exit(1); } }

    $lockFree = true;
    $pdo = Capsule::connection()->getPdo();
    $pdo->sqliteCreateFunction('GET_LOCK', function ($name, $wait) use (&$lockFree) { return $lockFree ? 1 : 0; });
    $pdo->sqliteCreateFunction('RELEASE_LOCK', function ($name) { return 1; });

    $api = [];
    $failTicket = 0;
    function localAPI($cmd, $p, $admin = null) {
        global $api, $failTicket;
        $api[] = ['cmd' => $cmd, 'params' => $p, 'admin' => $admin];
        if ($cmd === 'AddTicketReply' && (int) $p['ticketid'] !== $failTicket) {
            return ['result' => 'success'];
        }
        return ['result' => 'error', 'message' => 'Ticket ID Not Found'];
    }

    $S = Capsule::schema();
    $S->create('tbltickets', function ($t) { $t->increments('id'); foreach (['tid', 'did', 'userid', 'name', 'title', 'status', 'service', 'lastreply', 'date'] as $c) { $t->text($c)->nullable(); } });
    $S->create('tblclients', function ($t) { $t->increments('id'); $t->text('firstname')->nullable(); $t->text('lastname')->nullable(); });
    $S->create('tbladmins', function ($t) { $t->increments('id'); foreach (['username', 'firstname', 'lastname'] as $c) { $t->text($c)->nullable(); } $t->integer('disabled')->default(0); });
    // Reminders (6.5.0) are tested in test_incident_team.php; off here so this file keeps its event counts.
    $S->create('tbladdonmodules', function ($t) { $t->text('module'); $t->text('setting'); $t->text('value')->nullable(); });
    Capsule::table('tbladdonmodules')->insert(['module' => 'sahdevcloud', 'setting' => 'incident_remind_minutes', 'value' => '0']);
    $S->create('tblticketstatuses', function ($t) { $t->increments('id'); $t->text('title'); $t->integer('sortorder')->default(0); $t->integer('showactive')->default(1); });
    $S->create('tblsahdevcli_sentiment', function ($t) { $t->increments('id'); foreach (['ticket_id', 'ai_tags_json', 'urgency', 'label'] as $c) { $t->text($c)->nullable(); } });
    $S->create('tblsahdevcli_settings', function ($t) { $t->increments('id'); foreach (['incident_detection_enabled' => 1, 'incident_threshold_tickets' => 3, 'incident_window_hours' => 3, 'incident_quiet_hours' => 6, 'incident_autoclose_hours' => 24, 'incident_new_tickets_only' => 1] as $c => $d) { $t->integer($c)->default($d); } $t->text('incident_ignore_departments')->nullable(); $t->float('incident_baseline_factor')->default(2); });
    // tblsahdevcli_incidents as sahdevcloud_activate() creates it in 6.0.x (before the Incident Center columns).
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

    $now = new DateTimeImmutable();
    $ago = function ($hours) use ($now) { return $now->modify("-{$hours} hours")->format('Y-m-d H:i:s'); };
    Capsule::table('tblsahdevcli_settings')->insert(['id' => 1]);
    Capsule::table('tbladmins')->insert([['id' => 1, 'username' => 'dhruval', 'firstname' => 'Dhruval', 'lastname' => 'P'], ['id' => 2, 'username' => 'asha', 'firstname' => 'Asha', 'lastname' => 'R']]);
    foreach (['Open', 'Answered', 'Customer-Reply', 'Closed'] as $i => $title) {
        Capsule::table('tblticketstatuses')->insert(['title' => $title, 'sortorder' => $i, 'showactive' => $title === 'Closed' ? 0 : 1]);
    }
    Capsule::table('tblticketstatuses')->insert(['title' => 'Done', 'sortorder' => 9, 'showactive' => 0]);
    Capsule::table('tblclients')->insert(['id' => 10, 'firstname' => 'Asha', 'lastname' => 'Rao']);
    $tickets = [
        1 => ['userid' => 10, 'name' => '', 'status' => 'Open'],
        2 => ['userid' => 0, 'name' => 'Ravi Kumar', 'status' => 'Customer-Reply'],
        3 => ['userid' => 10, 'name' => '', 'status' => 'Closed'],
        4 => ['userid' => 10, 'name' => '', 'status' => 'Done'],
        5 => ['userid' => 10, 'name' => '', 'status' => 'Open'],
        6 => ['userid' => 10, 'name' => '', 'status' => 'Open'],
        7 => ['userid' => 10, 'name' => '', 'status' => 'Open'],
    ];
    foreach ($tickets as $id => $t) {
        Capsule::table('tbltickets')->insert($t + ['id' => $id, 'tid' => 'T' . $id, 'title' => "Site down {$id}", 'lastreply' => $ago(1), 'date' => $ago(1)]);
    }
    $row = function ($num, $status, $hoursQuiet, array $ids, $extra = []) use ($ago) {
        return Capsule::table('tblsahdevcli_incidents')->insertGetId($extra + [
            'incident_num' => $num, 'title' => "Surge {$num}", 'severity' => 'High', 'status' => $status, 'cluster_key' => 'key_' . $num,
            'ticket_ids_json' => json_encode($ids), 'detected_at' => $ago($hoursQuiet + 1), 'created_at' => $ago($hoursQuiet + 1), 'updated_at' => $ago($hoursQuiet),
        ]);
    };

    // 1. Migration: columns and event table appear, last_ticket_at starts from updated_at, and a re-run changes nothing.
    $stuck = $row('OLD', 'Active', 72, [1]);
    $quiet = $row('QUIET', 'Investigating', 7, [1]);
    $fresh = $row('FRESH', 'Active', 1, [1]);
    SchemaManager::ensureIncidentCenterTables();
    SchemaManager::ensureIncidentCenterTables();
    check($S->hasTable('tblsahdevcli_incident_events'), 'the event table is created');
    foreach (['last_ticket_at', 'closed_by', 'auto_closed'] as $col) {
        check($S->hasColumn('tblsahdevcli_incidents', $col), "column {$col} is added");
    }
    check(Capsule::table('tblsahdevcli_incidents')->where('id', $stuck)->value('last_ticket_at') === $ago(72), 'last_ticket_at starts from updated_at for incidents from older versions');
    check($S->hasColumn('tblsahdevcli_incidents', 'source') && $S->hasColumn('tblsahdevcli_incidents', 'share_with_ai'), 'columns source and share_with_ai are added');
    $old3 = Capsule::table('tblsahdevcli_incidents')->whereIn('id', [$stuck, $quiet, $fresh])->get()->all();
    check(count(array_filter($old3, function ($r) { return $r->status === 'Resolved' && $r->closed_by === 'Sahdev (older rule)' && (int) $r->auto_closed === 0 && $r->resolved_at; })) === 3, 'open incidents from the older rule are dismissed on update');
    $bodies = Capsule::table('tblsahdevcli_incident_events')->where('incident_id', $quiet)->where('kind', 'status')->orderBy('id')->pluck('body')->all();
    check(count($bodies) === 2 && strpos($bodies[0], 'Investigating → Possible. Opened by ticket counting only') === 0
        && strpos($bodies[1], 'Possible → Resolved. Dismissed automatically: opened by the older ticket-counting rule') === 0, 'each step is logged once, also when the migration runs twice: ' . json_encode($bodies));
    check(Center::wasDismissed($quiet) && !Center::wasDismissed(9999), 'a dismissed incident is known as dismissed');
    check((int) Capsule::table('tblsahdevcli_incidents')->where('id', $fresh)->value('share_with_ai') === 0 && Capsule::table('tblsahdevcli_incidents')->where('id', $fresh)->value('source') === 'tickets', 'nothing is shared with the AI by default');
    // The sections below test the open statuses, so put them back without touching the quiet clock.
    foreach ([$stuck => 'Active', $quiet => 'Investigating', $fresh => 'Active'] as $id => $st) { Capsule::table('tblsahdevcli_incidents')->where('id', $id)->update(['status' => $st, 'resolved_at' => null, 'closed_by' => null, 'auto_closed' => 0]); }
    Capsule::table('tblsahdevcli_incident_events')->whereIn('incident_id', [$stuck, $quiet, $fresh])->delete();

    // 2. Quiet-period auto-close: 72 h quiet closes, 7 h quiet goes to Monitoring, 1 h quiet stays.
    $moved = Center::autoClose();
    check($moved === ['monitoring' => 1, 'resolved' => 1], 'auto-close moves one incident to Monitoring and resolves one: ' . json_encode($moved));
    $old = Capsule::table('tblsahdevcli_incidents')->where('id', $stuck)->first();
    check($old->status === 'Resolved' && (int) $old->auto_closed === 1 && $old->closed_by === 'Sahdev' && $old->resolved_at, 'a stuck incident is resolved automatically');
    check(Capsule::table('tblsahdevcli_incidents')->where('id', $quiet)->value('status') === 'Monitoring', 'a quiet incident moves to Monitoring');
    check(Capsule::table('tblsahdevcli_incidents')->where('id', $fresh)->value('status') === 'Active', 'a recent incident stays Active');
    check(strpos((string) Capsule::table('tblsahdevcli_incident_events')->where('incident_id', $stuck)->orderBy('id', 'desc')->value('body'), 'no new tickets for 24 hours') !== false, 'auto-close writes an event');
    check(Center::autoClose() === ['monitoring' => 0, 'resolved' => 0], 'auto-close is idempotent');

    // 3. Status changes.
    check(!Center::setStatus($fresh, 'Gone', 'dhruval')['ok'], 'an unknown status is refused');
    check(!Center::setStatus(9999, 'Resolved', 'dhruval')['ok'], 'an unknown incident is refused');
    check(Center::setStatus($fresh, 'Resolved', 'dhruval', 'Fixed MySQL')['ok'], 'staff can resolve');
    $r = Capsule::table('tblsahdevcli_incidents')->where('id', $fresh)->first();
    check($r->status === 'Resolved' && $r->closed_by === 'dhruval' && $r->resolved_at && (int) $r->auto_closed === 0, 'resolving records who and when');
    check(strpos((string) Capsule::table('tblsahdevcli_incident_events')->where('incident_id', $fresh)->orderBy('id', 'desc')->value('body'), 'Active → Resolved. Fixed MySQL') === 0, 'the status event holds the change and the note');
    Center::setStatus($stuck, 'Active', 'dhruval');
    $r = Capsule::table('tblsahdevcli_incidents')->where('id', $stuck)->first();
    check($r->status === 'Active' && $r->resolved_at === null && $r->closed_by === null && $r->last_ticket_at > $ago(1), 'reopening clears the close and restarts the quiet clock');
    check(Center::autoClose()['resolved'] === 0, 'a reopened incident is not closed again at once');

    // 4. Broadcast: preview, name fill, skip closed, no double send, failures can be retried.
    $inc = $row('BC', 'Active', 0, [1, 2, 3, 4]);
    $msg = "Hello {{CLIENT_NAME}},\nWe are fixing it.";
    $preview = Center::broadcastTargets($inc, $msg);
    $byId = [];
    foreach ($preview as $p) { $byId[$p['ticket_id']] = $p; }
    check($byId[1]['action'] === 'send' && $byId[2]['action'] === 'send', 'open tickets will be sent');
    check($byId[3]['reason'] === 'Ticket is closed' && $byId[4]['reason'] === 'Ticket is closed', 'Closed and hidden statuses are skipped by default');
    check($byId[2]['client'] === 'Ravi Kumar' && $byId[2]['first_name'] === 'Ravi', 'guest tickets use the name on the ticket');
    check(!Center::broadcast($inc, '   ', 1)['ok'], 'an empty message is refused');
    check(!Center::broadcast($inc, $msg, 1, 'Nonsense')['ok'], 'an unknown ticket status is refused');
    check(!Center::broadcast($inc, $msg, 99)['ok'], 'an unknown admin is refused');
    $lockFree = false;
    $busy = Center::broadcast($inc, $msg, 1);
    $lockFree = true;
    check(!$busy['ok'] && strpos($busy['message'], 'already running') !== false && !$api, 'a running broadcast blocks a second one');

    $failTicket = 2;
    $res = Center::broadcast($inc, $msg, 1);
    check($res['sent'] === 1 && $res['skipped'] === 2 && count($res['failed']) === 1 && !$res['ok'], 'a WHMCS refusal is reported: ' . json_encode($res));
    check($api[0]['cmd'] === 'AddTicketReply' && $api[0]['admin'] === 'dhruval' && $api[0]['params']['adminusername'] === 'Dhruval P', 'replies go through AddTicketReply as the staff member, shown by full name (6.9.25)');
    check($api[0]['params']['message'] === "Hello Asha,\nWe are fixing it." && $api[0]['params']['status'] === 'Answered', 'the client name is filled in and the status is set');
    $failTicket = 0;
    $api = [];
    $res = Center::broadcast($inc, $msg, 1);
    check($res['ok'] && $res['sent'] === 1 && count($api) === 1 && (int) $api[0]['params']['ticketid'] === 2, 'a retry sends only to the ticket that failed');
    check(strpos($api[0]['params']['message'], 'Hello Ravi,') === 0, 'guest name filled on retry');
    $api = [];
    $res = Center::broadcast($inc, $msg . "\r\n", 1);
    check($res['sent'] === 0 && $res['skipped'] === 4 && !$api, 'the same message is never sent twice, whatever the line endings');
    $res = Center::broadcast($inc, 'Fixed now.', 1, '', true);
    check($res['sent'] === 4 && !isset($api[0]['params']['status']), 'a new message with closed tickets included reaches all four and keeps statuses');
    check(Capsule::table('tblsahdevcli_incident_events')->where('incident_id', $inc)->where('kind', 'broadcast_sent')->count() === 4, 'each broadcast writes a summary event');
    check(count(Center::events($inc)) === 4, 'the activity list hides per-ticket send rows');
    // 6.9.25: the staff member's full name and WHMCS signature, like a reply typed on the ticket page.
    $S->table('tbladmins', function ($t) { $t->text('signature')->nullable(); });
    Capsule::table('tbladmins')->where('id', 1)->update(['signature' => 'Dhruval P &amp; the HostingSpell team']);
    $api = [];
    $res = Center::broadcast($inc, 'Hi {{CLIENT_NAME}}, all good.', 1, '', true);
    $sig = "\n\nDhruval P & the HostingSpell team";
    check($res['sent'] === 4 && count($api) === 4 && $api[0]['params']['adminusername'] === 'Dhruval P' && strpos($api[0]['params']['message'], 'Hi ') === 0
        && substr($api[0]['params']['message'], -strlen($sig)) === $sig, 'each reply carries the full name and the WHMCS signature: ' . json_encode($api[0]['params']));
    $api = [];
    Center::broadcast($inc, "Third.\n\nDhruval P & the HostingSpell team", 1, '', true);
    check(substr_count($api[0]['params']['message'], 'HostingSpell team') === 1, 'a signature staff typed is not added twice');
    Capsule::table('tbladmins')->where('id', 1)->update(['signature' => null]);
    // 6.9.63: staff tick who gets it.
    $api = [];
    $res = Center::broadcast($inc, 'Only some.', 1, '', true, []);
    check(!$res['ok'] && $res['message'] === 'Tick at least one ticket.' && !$api, 'nothing ticked sends nothing');
    $res = Center::broadcast($inc, 'Only some.', 1, '', true, ['3', 1]);
    check($res['sent'] === 2 && $res['skipped'] === 2 && array_map('intval', array_column(array_column($api, 'params'), 'ticketid')) === [1, 3], 'only the ticked tickets get it: ' . json_encode($res));
    $left = array_column(Center::broadcastTargets($inc, 'Other', true, [1]), 'reason', 'ticket_id');
    check($left[1] === '' && $left[2] === 'Left out', 'unticked tickets show as left out');
    $incRow = Capsule::table('tblsahdevcli_incidents')->where('id', $inc)->first();
    $drafts = Center::replyDrafts($incRow);
    check(array_keys($drafts) === ['update', 'resolved'] && strpos($drafts['resolved'][1], 'Hello {{CLIENT_NAME}},') === 0 && strpos($drafts['resolved'][1], 'http') === false,
        'ready replies: working on it and resolved; without a status page address, no link: ' . json_encode($drafts));
    Capsule::table('tblsahdevcli_incident_events')->insert(['incident_id' => $inc, 'kind' => 'publish', 'actor' => 'asha', 'body' => 'Published.',
        'meta_json' => json_encode(['url' => 'https://status.example.test/incidents/4']), 'created_at' => date('Y-m-d H:i:s')]);
    $drafts = Center::replyDrafts($incRow);
    check(isset($drafts['status_page']) && strpos($drafts['status_page'][1], 'follow live updates on our status page: https://status.example.test/incidents/4') !== false
        && strpos($drafts['resolved'][1], 'You can read what happened here: https://status.example.test/incidents/4') !== false, 'once published, a reply sends clients to its status page');
    $api = [];

    // 5. Detection: declare once, merge new tickets, keep old ones, run once per cron process.
    $draft = ['title' => 'Surge on web07 (3 tickets)', 'severity' => 'High', 'server_id' => 7, 'server_name' => 'web07', 'root_cause_summary' => 'Sites down', 'action_plan' => 'Check Apache', 'broadcast_template' => 'Hello {{CLIENT_NAME}}'];
    CloudProvider::$clusters = [['cluster_key' => 'server_7', 'ticket_ids' => [5, 6, 7], 'draft' => $draft]];
    $before = Capsule::table('tblsahdevcli_incidents')->count();
    $res = Detect::evaluateClusters();
    check($res['incidents_declared'] === 1 && CloudProvider::$calls === 1, 'a cluster opens an incident: ' . json_encode($res));
    $new = Capsule::table('tblsahdevcli_incidents')->where('cluster_key', 'server_7')->first();
    check((bool) preg_match('/^INC-\d{8}-[0-9A-F]{6}$/', $new->incident_num) && $new->last_ticket_at, 'the new incident has a collision-safe number and a last ticket time');
    check(Capsule::table('tblsahdevcli_incident_events')->where('incident_id', $new->id)->where('kind', 'opened')->exists(), 'opening is logged');
    check($new->status === 'Possible' && $new->source === 'tickets', 'ticket counting alone opens a Possible incident');
    $opened = Capsule::table('tblsahdevcli_staff_alerts')->where('incident_id', $new->id)->where('kind', 'opened')->orderBy('admin_id')->get()->all();
    check(array_map(function ($a) { return (int) $a->admin_id; }, $opened) === [1, 2] && $opened[0]->title === 'Possible incident, needs review: Surge on web07 (3 tickets)' && $opened[0]->body === 'Sites down',
        'staff with Incident access are alerted of the new incident (6.9.21): ' . json_encode($opened));
    Detect::evaluateClusters();
    check(CloudProvider::$calls === 1, 'the CronJob and AfterCronJob hooks run detection once per process');

    CloudProvider::$clusters = [['cluster_key' => 'server_7', 'ticket_ids' => [6, 7], 'draft' => $draft]];
    Detect::evaluateClusters(true);
    check(Capsule::table('tblsahdevcli_incidents')->where('id', $new->id)->value('ticket_ids_json') === '[5,6,7]', 'a ticket that left the window stays on the incident');
    CloudProvider::$clusters = [['cluster_key' => 'server_7', 'ticket_ids' => [6, 7, 1], 'draft' => $draft]];
    Detect::evaluateClusters(true);
    check(Capsule::table('tblsahdevcli_incidents')->where('id', $new->id)->value('ticket_ids_json') === '[5,6,7,1]', 'new tickets are added');
    check(Capsule::table('tblsahdevcli_incidents')->count() === $before + 1, 'no duplicate incident for the same group');

    // 6. Cool-down: a resolved incident stays closed without new tickets, reopens with them, and a new one opens after the
    // period. A dismissed one (resolved while Possible) never reopens: new tickets start a fresh incident.
    Center::setStatus($new->id, 'Active', 'dhruval', 'Confirmed by staff.');
    Center::setStatus($new->id, 'Resolved', 'dhruval');
    Detect::evaluateClusters(true);
    check(Capsule::table('tblsahdevcli_incidents')->where('id', $new->id)->value('status') === 'Resolved', 'the same old tickets do not reopen a resolved incident');
    CloudProvider::$clusters = [['cluster_key' => 'server_7', 'ticket_ids' => [6, 7, 2], 'draft' => $draft]];
    Detect::evaluateClusters(true);
    $r = Capsule::table('tblsahdevcli_incidents')->where('id', $new->id)->first();
    check($r->status === 'Possible' && $r->ticket_ids_json === '[5,6,7,1,2]' && $r->resolved_at === null, 'a new ticket reopens a recently resolved incident as Possible');
    check(Capsule::table('tblsahdevcli_incidents')->count() === $before + 1, 'reopening does not open a second incident');
    Center::setStatus($new->id, 'Resolved', 'dhruval');
    Capsule::table('tblsahdevcli_incidents')->where('id', $new->id)->update(['resolved_at' => $ago(30)]);
    CloudProvider::$clusters = [['cluster_key' => 'server_7', 'ticket_ids' => [6, 7, 3], 'draft' => $draft]];
    Detect::evaluateClusters(true);
    check(Capsule::table('tblsahdevcli_incidents')->count() === $before + 2, 'after the auto-close period a new incident opens');
    $fresh7 = Capsule::table('tblsahdevcli_incidents')->where('cluster_key', 'server_7')->orderBy('id', 'desc')->first();
    Center::setStatus((int) $fresh7->id, 'Resolved', 'dhruval', 'Dismissed: not a real incident.');
    CloudProvider::$clusters = [['cluster_key' => 'server_7', 'ticket_ids' => [6, 7, 3, 4], 'draft' => $draft]];
    Detect::evaluateClusters(true);
    $newest = Capsule::table('tblsahdevcli_incidents')->where('cluster_key', 'server_7')->orderBy('id', 'desc')->first();
    check(Capsule::table('tblsahdevcli_incidents')->where('id', $fresh7->id)->value('status') === 'Resolved' && (int) $newest->id !== (int) $fresh7->id
        && $newest->status === 'Possible' && $newest->ticket_ids_json === '[6,7,3,4]', 'a dismissed incident stays dismissed: new tickets open a fresh one');

    // 7. One bad cluster does not stop the others.
    CloudProvider::$clusters = [['cluster_key' => 'bad', 'ticket_ids' => [1]], ['cluster_key' => 'tag_ai-mysql', 'ticket_ids' => [1, 2, 5], 'draft' => $draft]];
    $res = Detect::evaluateClusters(true);
    check($res['incidents_declared'] === 1 && Capsule::table('tblsahdevcli_incidents')->where('cluster_key', 'tag_ai-mysql')->exists(), 'the next cluster still opens after a failure');
    check(count(SahdevCloud\Lib\ModuleLogger::$warnings) === 1, 'the failure is logged once: ' . json_encode(SahdevCloud\Lib\ModuleLogger::$warnings));

    // 8. Page (6.5.0): the list (groups, links, "I'm on it", reopen) and one incident's detail page (status form, AI
    // switch, tickets with match and reason, reply to all tickets, help, false positive, notes, publishing), escaped.
    Capsule::table('tblsahdevcli_incidents')->where('id', $inc)->update(['title' => '<script>alert(1)</script>', 'action_plan' => "1. Check <b>logs</b>"]);
    Capsule::table('tblsahdevcli_incidents')->where('id', $quiet)->update(['last_ticket_at' => $ago(48)]);
    Center::autoClose();
    $active = Capsule::table('tblsahdevcli_incidents')->whereIn('status', Center::OPEN)->get()->all();
    $resolved = Capsule::table('tblsahdevcli_incidents')->where('status', 'Resolved')->get()->all();
    $possible = Capsule::table('tblsahdevcli_incidents')->where('status', 'Possible')->get()->all();
    $ctx = ['action_url' => 'addonmodules.php?module=sahdevcloud&amp;action=incidents', 'csrf' => '<input type="hidden" name="token" value="t" />', 'can_manage' => true, 'admin_id' => 1, 'tab' => 'incidents', 'incident' => null,
        'possible' => $possible, 'active' => $active, 'resolved' => $resolved,
        'preview' => ['id' => $inc, 'message' => 'Hi <b>', 'after_status' => 'Answered', 'include_closed' => false, 'rows' => Center::broadcastTargets($inc, 'Hi <b>')]];
    $html = Page::render($ctx);
    check(strpos($html, '<script>alert(1)</script>') === false && strpos($html, '&lt;script&gt;') !== false, 'titles are escaped');
    check(strpos($html, '>Needs review <') !== false && strpos($html, '>Open <') !== false && strpos($html, '>Recently resolved <') !== false && strpos($html, '&amp;incident=' . $inc . '"') !== false, 'the list shows each group and links to each incident');
    $noLead = count(array_filter($active, function ($i) { return $i->status === 'Active' && empty($i->lead_admin_id); }));
    check(substr_count($html, 'name="incident_join"') === $noLead && $noLead > 0, 'open incidents nobody leads offer "I\'m on it" right in the list');
    check(strpos($html, '>Reopen<') !== false && strpos($html, 'Nobody yet') !== false, 'resolved ones can be reopened; unhandled ones say nobody is on them');
    $detail = Page::render(array_merge($ctx, ['incident' => Capsule::table('tblsahdevcli_incidents')->where('id', $inc)->first()]));
    check(strpos($detail, 'Check &lt;b&gt;logs') !== false && strpos($detail, '&lt;script&gt;') !== false, 'suggested steps are shown and escaped');
    check(strpos($detail, 'name="update_incident_status"') !== false && strpos($detail, 'name="new_status"') !== false, 'the status form posts what the handler reads');
    check(strpos($detail, 'name="broadcast_message"') !== false && strpos($detail, 'Send to ticked tickets') !== false && strpos($detail, 'name="pick" value="1"') !== false
        && substr_count($detail, 'name="ticket_ids[]"') === 2 && strpos($detail, 'name="add_tickets"') !== false, 'the preview ticks the two open tickets and offers adding more (6.9.63)');
    check(strpos($detail, 'Start from:') !== false && substr_count($detail, 'data-sdv-draft="') === 3 && strpos($detail, 'Your name and WHMCS signature') !== false,
        'the reply box offers the three ready replies (6.9.25)');
    check(strpos($detail, 'supporttickets.php?action=view&amp;id=1"') !== false, 'tickets link to WHMCS');
    check(substr_count($detail, 'name="set_incident_share"') === 1, 'an open incident has the AI switch');
    check(strpos($detail, '<th>Match</th><th>Why it is here</th>') !== false && strpos($detail, 'No server link (older rule)') !== false, 'tickets say how sure the link is and why');
    check(strpos($detail, 'name="incident_invite"') !== false && strpos($detail, 'name="incident_false_positive"') !== false && strpos($detail, 'name="note_text"') !== false
        && strpos($detail, 'name="incident_publish_issue"') !== false && strpos($detail, 'name="incident_publish_announcement"') !== false && strpos($detail, 'name="ticket_ref"') !== false, 'the detail page offers help, false positive, notes, publishing and adding tickets');
    check(strpos($html . $detail, 'name="action"') === false, 'no form field is named action (the addon routes on it)');
    $poss = Page::render(array_merge($ctx, ['incident' => $possible[0]]));
    check(strpos($poss, 'Confirm incident') !== false && strpos($poss, ' Dismiss</button>') !== false && strpos($poss, 'name="set_incident_share"') === false && strpos($poss, '>Not confirmed</span>') !== false, 'an incident to review offers confirm and dismiss, not the AI switch');
    $ctx['can_manage'] = false;
    $ctx['preview'] = null;
    $html = Page::render($ctx);
    check(strpos($html, '<form') === false && strpos($html, '>Open <') !== false, 'view-only staff see incidents without forms');

    // 9. v2 request: only new tickets in open statuses, ignored departments left out, a server only when the ticket
    // names a service or the client has one server, the usual rate for busy servers, and a fresh, real server check.
    $S->create('tblhosting', function ($t) { $t->increments('id'); $t->integer('userid'); $t->integer('server'); $t->text('domainstatus'); $t->text('domain')->nullable(); });
    $S->create('tblservers', function ($t) { $t->increments('id'); $t->text('name'); });
    $S->create('tblticketdepartments', function ($t) { $t->increments('id'); $t->text('name'); });
    $S->create('tblsahdevcli_server_telemetry', function ($t) { $t->increments('id'); $t->integer('server_id'); $t->integer('is_reachable')->default(1); $t->text('reachability_error')->nullable(); $t->text('server_stats_json')->nullable(); $t->text('last_polled_at')->nullable(); $t->integer('is_monitored')->default(1); });
    foreach ([7 => 'web07', 8 => 'web08', 9 => 'db09'] as $id => $name) { Capsule::table('tblservers')->insert(['id' => $id, 'name' => $name]); }
    // client 20: one server (7); client 21: servers 7 and 8; client 22: none; client 23: server 9 (and a cancelled one on 8)
    foreach ([[201, 20, 7, 'Active'], [211, 21, 7, 'Active'], [212, 21, 8, 'Suspended'], [231, 23, 9, 'Active'], [232, 23, 8, 'Cancelled']] as $h) {
        Capsule::table('tblhosting')->insert(['id' => $h[0], 'userid' => $h[1], 'server' => $h[2], 'domainstatus' => $h[3]]);
    }
    Capsule::table('tbltickets')->delete();
    $t = function ($id, $user, $extra = []) use ($ago) {
        Capsule::table('tbltickets')->insert($extra + ['id' => $id, 'tid' => 'T' . $id, 'userid' => $user, 'did' => 1, 'title' => "Ticket {$id}", 'status' => 'Open', 'service' => '', 'date' => $ago(1), 'lastreply' => $ago(1)]);
    };
    $t(101, 20); $t(102, 21, ['service' => 'S212']); $t(103, 21); $t(104, 22); $t(105, 20, ['did' => 4]);
    $t(106, 20, ['date' => $ago(400)]); $t(107, 20, ['status' => 'Done']); $t(108, 20, ['status' => 'Answered']); $t(109, 20); $t(110, 23);
    for ($i = 1; $i <= 56; $i++) { $t(1000 + $i, 20, ['status' => 'Closed', 'date' => $ago(4 + $i * 5)]); }   // 56 in 14 days = 0.5 per 3-hour window
    $t(1100, 20, ['status' => 'Closed', 'date' => $ago(10), 'did' => 9]);   // ignored department
    $t(1101, 21, ['status' => 'Closed', 'date' => $ago(10)]);                // server unknown
    $t(1102, 20, ['status' => 'Closed', 'date' => $ago(500)]);               // older than 14 days
    $stats = function (array $outages) { return json_encode(['flagged_service_outages' => $outages]); };
    Capsule::table('tblsahdevcli_server_telemetry')->insert([
        ['server_id' => 7, 'is_reachable' => 1, 'reachability_error' => null, 'server_stats_json' => $stats([]), 'last_polled_at' => $ago(0), 'is_monitored' => 1],
        ['server_id' => 8, 'is_reachable' => 0, 'reachability_error' => 'Authentication rejected by WHM (Check API token / password)', 'server_stats_json' => $stats(['Server is unreachable on port 2087']), 'last_polled_at' => $ago(0), 'is_monitored' => 1],
        ['server_id' => 9, 'is_reachable' => 0, 'reachability_error' => 'Connection timed out', 'server_stats_json' => $stats(['Server is unreachable on port 2087', "Service 'mysql' is DOWN", 'Missing credentials']), 'last_polled_at' => $ago(0), 'is_monitored' => 1],
    ]);
    Capsule::table('tblsahdevcli_settings')->update(['incident_ignore_departments' => '4, 9']);
    CloudProvider::$clusters = [];
    $send = function () { Detect::evaluateClusters(true); $map = []; foreach (CloudProvider::$last['rows'] as $r) { $map[$r['id']] = $r['server_id']; } ksort($map); return $map; };
    $map = $send();
    check($map === [101 => 7, 102 => 8, 103 => 0, 104 => 0, 108 => 7, 109 => 7, 110 => 9], 'new tickets in open statuses and watched departments, each with the server it is about: ' . json_encode($map));
    $x = CloudProvider::$last['extra'];
    check($x['v'] === 2 && $x['window_hours'] === 3 && (float) $x['baseline_factor'] === 2.0 && CloudProvider::$last['threshold'] === 3, 'the request is v2 with the window and factor: ' . json_encode($x));
    check($x['servers'] === ['7' => ['baseline' => 0.5], '9' => ['down' => true, 'error' => 'Connection timed out', 'outages' => ["Service 'mysql' is DOWN"]]],
        'busy server 7 gets its usual rate; down server 9 its check; a failed panel login on 8 is left out: ' . json_encode($x['servers']));
    check(CloudProvider::$last['names'] === ['7' => 'web07', '8' => 'web08', '9' => 'db09'], 'server names are sent');
    Capsule::table('tblsahdevcli_settings')->update(['incident_new_tickets_only' => 0]);
    check(array_key_exists(106, $send()), 'with "count only new tickets" off, an old ticket with a new reply counts');
    Capsule::table('tblsahdevcli_settings')->update(['incident_new_tickets_only' => 1, 'incident_ignore_departments' => '']);
    check(array_key_exists(105, $send()), 'with no ignored departments every department counts');
    Capsule::table('tblsahdevcli_server_telemetry')->where('server_id', 9)->update(['last_polled_at' => $ago(2)]);
    $send();
    check(!isset(CloudProvider::$last['extra']['servers']['9']), 'a check older than an hour is left out');
    Capsule::table('tblsahdevcli_server_telemetry')->where('server_id', 9)->update(['last_polled_at' => $ago(0), 'is_monitored' => 0]);
    $send();
    check(!isset(CloudProvider::$last['extra']['servers']['9']), 'a server with monitoring off is left out');

    // 10. Possible incidents: the server check confirms, staff confirm or dismiss, quiet ones are dismissed, the AI only
    // hears about confirmed incidents staff shared, and the page says why each ticket is there.
    Capsule::table('tblsahdevcli_incidents')->where('status', '!=', 'Resolved')->update(['status' => 'Resolved']);
    $draft9 = array_merge($draft, ['server_id' => 9, 'server_name' => 'db09']);
    CloudProvider::$clusters = [['cluster_key' => 'server_9', 'ticket_ids' => [101, 102], 'draft' => $draft9]];
    Detect::evaluateClusters(true);
    $p = Capsule::table('tblsahdevcli_incidents')->where('cluster_key', 'server_9')->first();
    check($p->status === 'Possible', 'a ticket surge on db09 opens as Possible');
    $b = Center::broadcast((int) $p->id, 'Hi', 1);
    check(!$b['ok'] && $b['message'] === 'Confirm the incident before writing to clients.', 'a Possible incident cannot be broadcast');
    Center::setShare((int) $p->id, true, 'dhruval');
    check(Detect::getActiveIncidentForTicket(101, true) === null && Detect::getActiveIncidentForTicket(101) === null, 'a Possible incident never reaches the AI or the staff banner, even when shared');
    // A server check problem on db09 opens its own incident: the ticket-counting one (maybe billing questions) is not taken over.
    CloudProvider::$clusters = [['cluster_key' => 'server_9', 'ticket_ids' => [110], 'draft' => array_merge($draft9, ['title' => 'db09 down (server check), 1 ticket', 'confirmed_by_check' => true])]];
    Detect::evaluateClusters(true);
    $sc = Capsule::table('tblsahdevcli_incidents')->where('cluster_key', 'server_9')->where('source', 'server_check')->first();
    check($sc && (int) $sc->id !== (int) $p->id && $sc->status === 'Active' && $sc->ticket_ids_json === '[110]' && $sc->title === 'db09 down (server check), 1 ticket', 'a server check problem opens its own incident, with its own title and tickets');
    $p = Capsule::table('tblsahdevcli_incidents')->where('id', $p->id)->first();
    check($p->status === 'Possible' && $p->source === 'tickets' && $p->ticket_ids_json === '[101,102]', 'the ticket-counting incident stays Possible with only its own tickets');
    CloudProvider::$clusters = [['cluster_key' => 'server_9', 'ticket_ids' => [110, 103], 'draft' => $draft9]];
    Detect::evaluateClusters(true);
    check(Capsule::table('tblsahdevcli_incidents')->where('id', $sc->id)->value('ticket_ids_json') === '[110,103]'
        && Capsule::table('tblsahdevcli_incidents')->where('id', $p->id)->value('ticket_ids_json') === '[101,102]', 'later tickets on db09 join the server-check incident');
    Center::setStatus((int) $p->id, 'Resolved', 'dhruval', 'Dismissed: not a real incident.');
    CloudProvider::$clusters = [['cluster_key' => 'server_9', 'ticket_ids' => [110, 104], 'draft' => array_merge($draft9, ['confirmed_by_check' => true])]];
    Detect::evaluateClusters(true);
    check(Capsule::table('tblsahdevcli_incidents')->where('id', $p->id)->value('status') === 'Resolved', 'a dismissed ticket-counting incident never comes back as a server problem');
    Center::setStatus((int) $p->id, 'Possible', 'dhruval');
    $p = $sc;
    Center::setShare((int) $p->id, true, 'dhruval');
    check((int) Detect::getActiveIncidentForTicket(110, true)['id'] === (int) $p->id, 'a confirmed incident that staff shared reaches the AI');
    Center::setShare((int) $p->id, false, 'dhruval');
    check(Detect::getActiveIncidentForTicket(110, true) === null && (int) Detect::getActiveIncidentForTicket(110)['id'] === (int) $p->id, 'unshared: staff still see it, the AI does not');
    check(Capsule::table('tblsahdevcli_incident_events')->where('incident_id', $p->id)->where('kind', 'share')->count() === 2, 'each AI switch is logged');
    check(!Center::setShare(9999, true, 'dhruval')['ok'], 'sharing an unknown incident is refused');
    $q = $row('POSS', 'Possible', 30, [101]);
    Capsule::table('tblsahdevcli_incidents')->where('id', $q)->update(['last_ticket_at' => $ago(30)]);
    Center::autoClose();
    check(Capsule::table('tblsahdevcli_incidents')->where('id', $q)->value('status') === 'Resolved'
        && strpos((string) Capsule::table('tblsahdevcli_incident_events')->where('incident_id', $q)->orderBy('id', 'desc')->value('body'), 'Possible → Resolved. Dismissed automatically') === 0, 'a quiet Possible incident is dismissed automatically');
    $c = $row('CONF', 'Possible', 0, [101]);
    check(Center::setStatus($c, 'Active', 'dhruval', 'Confirmed by staff.')['ok'] && Capsule::table('tblsahdevcli_incidents')->where('id', $c)->value('status') === 'Active', 'staff can confirm a Possible incident');
    Capsule::table('tblsahdevcli_incidents')->where('id', $c)->update(['status' => 'Resolved']);
    // 6.2.2 repair: an incident 6.2.1 turned Active on a server check goes back to Possible, once; a real server-check incident stays.
    $promoted = $row('PROMO', 'Active', 0, [101], ['source' => 'server_check', 'cluster_key' => 'server_77']);
    Center::log($promoted, 'status', 'Sahdev', 'Possible → Active. Confirmed by the server check.');
    SchemaManager::ensureIncidentCenterTables();
    SchemaManager::ensureIncidentCenterTables();
    $r = Capsule::table('tblsahdevcli_incidents')->where('id', $promoted)->first();
    check($r->status === 'Resolved' && $r->source === 'tickets' && $r->closed_by === 'Sahdev (older rule)', 'an incident 6.2.1 turned Active on a server check goes back to Possible, then is dismissed as older-rule');
    check(Capsule::table('tblsahdevcli_incident_events')->where('incident_id', $promoted)->where('body', 'like', 'Active → Possible. This incident came from ticket counting%')->count() === 1, 'the repair is logged once');
    check(Capsule::table('tblsahdevcli_incidents')->where('id', $sc->id)->value('status') === 'Active', 'a server-check incident of its own stays Active');
    Capsule::table('tblhosting')->where('id', 212)->update(['domain' => 'shop.example']);
    Capsule::table('tblsahdevcli_sentiment')->insert(['ticket_id' => 101, 'ai_tags_json' => json_encode(['ai-mysql'])]);
    Capsule::table('tblsahdevcli_incidents')->where('id', $p->id)->update(['share_with_ai' => 1]);
    Capsule::table('tblticketdepartments')->insert(['id' => 1, 'name' => 'Sales &amp; General Help']);
    $base = ['action_url' => 'x', 'csrf' => '', 'can_manage' => true, 'admin_id' => 1, 'resolved' => [], 'preview' => null,
        'possible' => Capsule::table('tblsahdevcli_incidents')->where('status', 'Possible')->get()->all(),
        'active' => Capsule::table('tblsahdevcli_incidents')->whereIn('status', Center::OPEN)->get()->all()];
    $html = Page::render($base + ['incident' => Capsule::table('tblsahdevcli_incidents')->where('cluster_key', 'server_9')->where('status', 'Possible')->first()])
        . Page::render($base + ['incident' => Capsule::table('tblsahdevcli_incidents')->where('id', $p->id)->first()]);
    check(strpos($html, "Client&#039;s only server (a different server); AI tags: ai-mysql") !== false, 'a client with one server on another machine is flagged, with its AI tags');
    check(strpos($html, 'Service named: shop.example (a different server)') !== false, 'a ticket naming a service shows that service');
    check(strpos($html, "Client&#039;s only server</td>") !== false, 'a ticket from a client whose only server is db09 says so');
    check(strpos($html, 'AI may mention it') !== false && strpos($html, 'Stop AI mentioning it') !== false, 'a shared incident shows the badge and the switch to stop');
    check(strpos($html, '<td>Sales &amp; General Help</td>') !== false && strpos($html, '&amp;amp;') === false, 'a department name WHMCS stored encoded is shown once escaped');

    echo "PASS: incident center ({$checks} checks: migration, auto-close, status, broadcast, detection, cool-down, page, v2 request, possible incidents and the AI gate)\n";
}
