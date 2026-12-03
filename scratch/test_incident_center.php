<?php
/**
 * Incident Center (6.1) on an in-memory SQLite database; never connects to WHMCS or Cloud.
 * Covers the migration, quiet-period auto-close, status changes, broadcast through AddTicketReply
 * (preview, skips, no double send, name fill), detection (merge, reopen, once per process) and the page HTML.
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
        public function incidents($rows, $threshold, $names) { self::$calls++; return ['clusters' => self::$clusters]; }
    }
}
namespace SahdevCloud\Lib {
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
    foreach (['IncidentCenterService', 'IncidentDetectionService', 'IncidentCenterPage'] as $file) {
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
    $S->create('tbladmins', function ($t) { $t->increments('id'); $t->text('username')->nullable(); });
    $S->create('tblticketstatuses', function ($t) { $t->increments('id'); $t->text('title'); $t->integer('sortorder')->default(0); $t->integer('showactive')->default(1); });
    $S->create('tblsahdevcli_sentiment', function ($t) { $t->increments('id'); foreach (['ticket_id', 'ai_tags_json', 'urgency', 'label'] as $c) { $t->text($c)->nullable(); } });
    $S->create('tblsahdevcli_settings', function ($t) { $t->increments('id'); foreach (['incident_detection_enabled' => 1, 'incident_threshold_tickets' => 3, 'incident_window_hours' => 3, 'incident_quiet_hours' => 6, 'incident_autoclose_hours' => 24] as $c => $d) { $t->integer($c)->default($d); } });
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
    Capsule::table('tbladmins')->insert(['id' => 1, 'username' => 'dhruval']);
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

    // 2. Quiet-period auto-close: 72 h quiet closes, 7 h quiet goes to Monitoring, 1 h quiet stays.
    $moved = Center::autoClose();
    check($moved === ['monitoring' => 1, 'resolved' => 1], 'auto-close moves one incident to Monitoring and resolves one: ' . json_encode($moved));
    $old = Capsule::table('tblsahdevcli_incidents')->where('id', $stuck)->first();
    check($old->status === 'Resolved' && (int) $old->auto_closed === 1 && $old->closed_by === 'Sahdev' && $old->resolved_at, 'a stuck incident is resolved automatically');
    check(Capsule::table('tblsahdevcli_incidents')->where('id', $quiet)->value('status') === 'Monitoring', 'a quiet incident moves to Monitoring');
    check(Capsule::table('tblsahdevcli_incidents')->where('id', $fresh)->value('status') === 'Active', 'a recent incident stays Active');
    check(strpos((string) Capsule::table('tblsahdevcli_incident_events')->where('incident_id', $stuck)->value('body'), 'no new tickets for 24 hours') !== false, 'auto-close writes an event');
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
    check($api[0]['cmd'] === 'AddTicketReply' && $api[0]['admin'] === 'dhruval' && $api[0]['params']['adminusername'] === 'dhruval', 'replies go through AddTicketReply as the staff member');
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

    // 5. Detection: declare once, merge new tickets, keep old ones, run once per cron process.
    $draft = ['title' => 'Surge on web07 (3 tickets)', 'severity' => 'High', 'server_id' => 7, 'server_name' => 'web07', 'root_cause_summary' => 'Sites down', 'action_plan' => 'Check Apache', 'broadcast_template' => 'Hello {{CLIENT_NAME}}'];
    CloudProvider::$clusters = [['cluster_key' => 'server_7', 'ticket_ids' => [5, 6, 7], 'draft' => $draft]];
    $before = Capsule::table('tblsahdevcli_incidents')->count();
    $res = Detect::evaluateClusters();
    check($res['incidents_declared'] === 1 && CloudProvider::$calls === 1, 'a cluster opens an incident: ' . json_encode($res));
    $new = Capsule::table('tblsahdevcli_incidents')->where('cluster_key', 'server_7')->first();
    check((bool) preg_match('/^INC-\d{8}-[0-9A-F]{6}$/', $new->incident_num) && $new->last_ticket_at, 'the new incident has a collision-safe number and a last ticket time');
    check(Capsule::table('tblsahdevcli_incident_events')->where('incident_id', $new->id)->where('kind', 'opened')->exists(), 'opening is logged');
    Detect::evaluateClusters();
    check(CloudProvider::$calls === 1, 'the CronJob and AfterCronJob hooks run detection once per process');

    CloudProvider::$clusters = [['cluster_key' => 'server_7', 'ticket_ids' => [6, 7], 'draft' => $draft]];
    Detect::evaluateClusters(true);
    check(Capsule::table('tblsahdevcli_incidents')->where('id', $new->id)->value('ticket_ids_json') === '[5,6,7]', 'a ticket that left the window stays on the incident');
    CloudProvider::$clusters = [['cluster_key' => 'server_7', 'ticket_ids' => [6, 7, 1], 'draft' => $draft]];
    Detect::evaluateClusters(true);
    check(Capsule::table('tblsahdevcli_incidents')->where('id', $new->id)->value('ticket_ids_json') === '[5,6,7,1]', 'new tickets are added');
    check(Capsule::table('tblsahdevcli_incidents')->count() === $before + 1, 'no duplicate incident for the same group');

    // 6. Cool-down: a resolved incident stays closed without new tickets, reopens with them, and a new one opens after the period.
    Center::setStatus($new->id, 'Resolved', 'dhruval');
    Detect::evaluateClusters(true);
    check(Capsule::table('tblsahdevcli_incidents')->where('id', $new->id)->value('status') === 'Resolved', 'the same old tickets do not reopen a resolved incident');
    CloudProvider::$clusters = [['cluster_key' => 'server_7', 'ticket_ids' => [6, 7, 2], 'draft' => $draft]];
    Detect::evaluateClusters(true);
    $r = Capsule::table('tblsahdevcli_incidents')->where('id', $new->id)->first();
    check($r->status === 'Active' && $r->ticket_ids_json === '[5,6,7,1,2]' && $r->resolved_at === null, 'a new ticket reopens a recently resolved incident');
    check(Capsule::table('tblsahdevcli_incidents')->count() === $before + 1, 'reopening does not open a second incident');
    Center::setStatus($new->id, 'Resolved', 'dhruval');
    Capsule::table('tblsahdevcli_incidents')->where('id', $new->id)->update(['resolved_at' => $ago(30)]);
    CloudProvider::$clusters = [['cluster_key' => 'server_7', 'ticket_ids' => [6, 7, 3], 'draft' => $draft]];
    Detect::evaluateClusters(true);
    check(Capsule::table('tblsahdevcli_incidents')->count() === $before + 2, 'after the auto-close period a new incident opens');

    // 7. One bad cluster does not stop the others.
    CloudProvider::$clusters = [['cluster_key' => 'bad', 'ticket_ids' => [1]], ['cluster_key' => 'tag_ai-mysql', 'ticket_ids' => [1, 2, 5], 'draft' => $draft]];
    $res = Detect::evaluateClusters(true);
    check($res['incidents_declared'] === 1 && Capsule::table('tblsahdevcli_incidents')->where('cluster_key', 'tag_ai-mysql')->exists(), 'the next cluster still opens after a failure');
    check(count(SahdevCloud\Lib\ModuleLogger::$warnings) === 1, 'the failure is logged once: ' . json_encode(SahdevCloud\Lib\ModuleLogger::$warnings));

    // 8. Page: escaping, permission-gated forms, preview, history.
    Capsule::table('tblsahdevcli_incidents')->where('id', $inc)->update(['title' => '<script>alert(1)</script>', 'action_plan' => "1. Check <b>logs</b>"]);
    Capsule::table('tblsahdevcli_incidents')->where('id', $quiet)->update(['last_ticket_at' => $ago(48)]);
    Center::autoClose();
    $active = Capsule::table('tblsahdevcli_incidents')->whereIn('status', Center::OPEN)->get()->all();
    $resolved = Capsule::table('tblsahdevcli_incidents')->where('status', 'Resolved')->get()->all();
    $ctx = ['action_url' => 'addonmodules.php?module=sahdevcloud&amp;action=incidents', 'csrf' => '<input type="hidden" name="token" value="t" />', 'can_manage' => true, 'active' => $active, 'resolved' => $resolved,
        'preview' => ['id' => $inc, 'message' => 'Hi <b>', 'after_status' => 'Answered', 'include_closed' => false, 'rows' => Center::broadcastTargets($inc, 'Hi <b>')]];
    $html = Page::render($ctx);
    check(strpos($html, '<script>alert(1)</script>') === false && strpos($html, '&lt;script&gt;') !== false, 'titles are escaped');
    check(strpos($html, 'Check &lt;b&gt;logs') !== false, 'suggested steps are shown and escaped');
    check(strpos($html, 'name="update_incident_status"') !== false && strpos($html, 'name="new_status"') !== false, 'the status form posts what the handler reads');
    check(strpos($html, 'name="broadcast_message"') !== false && strpos($html, 'Send to 2 ticket(s)') !== false, 'the preview offers a send to the two open tickets');
    check(strpos($html, 'supporttickets.php?action=view&amp;id=1"') !== false, 'tickets link to WHMCS');
    check(strpos($html, 'Automatically (quiet)') !== false && strpos($html, '>Reopen<') !== false, 'history shows auto-closed incidents and a reopen button');
    $ctx['can_manage'] = false;
    $ctx['preview'] = null;
    $html = Page::render($ctx);
    check(strpos($html, '<form') === false && strpos($html, 'Open incidents (') !== false, 'view-only staff see incidents without forms');

    echo "PASS: incident center ({$checks} checks: migration, auto-close, status, broadcast, detection, cool-down, page)\n";
}
