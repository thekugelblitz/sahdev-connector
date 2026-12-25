<?php
/**
 * Autopilot handover on an in-memory SQLite database; never connects to WHMCS or Cloud.
 * Needs illuminate/database (Sahdev Cloud's vendor/, or set SAHDEV_VENDOR) and pdo_sqlite:
 *
 *   SAHDEV_VENDOR=/path/to/sahdev-cloud/vendor/autoload.php php scratch/test_autopilot_handover.php
 */
namespace SahdevCloud\Lib\Cloud {
    class CloudProvider
    {
        public static $answer = [];
        public static $routes = [];
        public static function required($settings) { return new self(); }
        public static function context($c) { return $c; }
        public static $during = null;
        const NOT_CONNECTED = 'Not connected';
        public static $connected = null;
        public static function forSettings($settings) { return self::$connected; }
        public static $tickets = [];
        public static $last;
        public $ticketLimit = '';
        public function forTicket($id, $run) { self::$tickets[] = [$id, $run]; self::$last = $this; $this->ticketLimit = ''; }
        public function autopilot($context, $tone, $max, $route = null) { self::$routes[] = $route; if (self::$during) { (self::$during)(); } return self::$answer; }
    }
}
namespace SahdevCloud\Lib {
    function time() { return $GLOBALS['now'] ?? \time(); }
    class ModuleLogger { public static $logged = []; public static function log(...$a) {} public static function logPayload(...$a) { self::$logged[] = $a; } public static function debug(...$a) {} public static $quiet = false; public static function error(...$a) { if (self::$quiet) { return; } throw new \RuntimeException(json_encode($a)); } }
    class FixAgent { public static function redact($t) { return str_replace('FAKEFAKEFAKE', '[hidden]', $t); } }
    class TicketAgent
    {
        public static $problems = [];
        public static $abuse = '';
        public static $detail = [];
        public static $asked = [];
        public static $steps = [];
        public static $offer = [];
        public static function investigate($cloud, $ticketId, $clientId, $context, $scrub = false, $offer = false, $changes = '') { self::$asked[] = $ticketId; self::$offer[] = [$offer, $changes]; return ['evidence' => 'FACT: the plan costs 499', 'tokens' => 5, 'steps' => $offer ? self::$steps : [], 'abuse' => self::$abuse, 'detail' => self::$detail]; }
        public static function problems($cloud, $context, $reply) { self::$asked[] = $context['tools_output'] ?? ''; return ['problems' => self::$problems, 'tokens' => 3]; }
    }
    class AccountProposals
    {
        public static $level = 'staff';
        public static function level($k) { return self::$level; }
        public static function offerSteps($t, $s, $a) { return ['id' => 1, 'text' => 'OFFER: ' . $s[0]['summary']]; }
        public static function historyText($id) { return 'LINK to change of offer ' . $id; }
    }
    class ChangeHistory
    {
        public static $kept = [];
        public static function said($id, $column, $text) { self::$kept[] = [$column, $id, $text]; }
        public static function keep($kind, $id, $op, $data) { self::$kept[] = [$kind, $id, $data]; }
    }
    class TicketDataExtractor { public function __construct($t, $a) {} public function getContext($a, $b) { return ['messages' => []]; } }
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
    $root = dirname(__DIR__);
    require $root . '/lib/SchemaManager.php';
    require $root . '/lib/WhmcsTicketTagHelper.php';
    require $root . '/lib/AutopilotDrafts.php';
    require $root . '/lib/DiagnosticLock.php';
    require $root . '/lib/StaffStats.php';
    require $root . '/lib/DraftRefine.php';
    require $root . '/lib/AutoResolve.php';
    // The processor loads its own helpers; the doubles above stand in for them.
    $src = preg_replace('/^\s*require_once [^
]*
/m', '', file_get_contents($root . '/lib/AutopilotProcessor.php'));
    eval('?>' . $src);

    use SahdevCloud\Lib\AutopilotProcessor;
    use SahdevCloud\Lib\Cloud\CloudProvider;
    use SahdevCloud\Lib\SchemaManager;
    use SahdevCloud\Lib\WhmcsTicketTagHelper as Tags;
    use WHMCS\Database\Capsule;

    $api = [];
    function localAPI($cmd, $p, $admin = null) {
        global $api;
        $api[] = $cmd;
        if ($cmd === 'AddTicketReply') {
            $id = Capsule::table('tblticketreplies')->insertGetId(['tid' => $p['ticketid'], 'admin' => $admin, 'name' => '', 'message' => $p['message']]);
            Capsule::table('tbltickets')->where('id', $p['ticketid'])->update(['status' => 'Answered']);
            return ['result' => 'success', 'replyid' => $id];
        }
        if ($cmd === 'AddTicketNote') {
            Capsule::table('tblticketnotes')->insert(['ticketid' => $p['ticketid'], 'admin' => 'bot', 'message' => $p['message']]);
            return ['result' => 'success'];
        }
        return ['result' => 'error', 'message' => 'not available'];
    }

    $S = Capsule::schema();
    $make = function ($name, array $cols) use ($S) { $S->create($name, function ($t) use ($cols) { $t->increments('id'); foreach ($cols as $c) { $t->text($c)->nullable(); } }); };
    $make('tbltickets', ['tid', 'did', 'userid', 'name', 'title', 'status', 'lastreply', 'message', 'date', 'replyingadmin', 'replyingtime']);
    $make('tblticketreplies', ['tid', 'userid', 'admin', 'name', 'message', 'date']);
    $make('tblticketnotes', ['ticketid', 'admin', 'message', 'date']);
    $make('tblticketstatuses', ['title', 'color', 'sortorder', 'showactive', 'showawaiting', 'autoclose']);
    $make('tbladmins', ['username', 'firstname', 'lastname', 'email', 'signature', 'roleid', 'disabled']);
    $make('tbltickettags', ['ticketid', 'tag']);
    $make('tblsahdevcli_settings', ['x']);
    $make('tblsahdevcli_sentiment', ['ticket_id', 'score', 'urgency', 'ticket_last_reply_at', 'analyzed_at', 'admin_reply_count', 'last_admin_name']);
    Capsule::table('tblsahdevcli_settings')->insert(['x' => '1']);
    foreach (['Open', 'Answered', 'Customer-Reply', 'Reply-Drafting'] as $t) { Capsule::table('tblticketstatuses')->insert(['title' => $t]); }
    Capsule::table('tbladmins')->insert(['id' => 1, 'username' => 'bot', 'firstname' => 'Sahdev', 'lastname' => 'AI', 'signature' => '', 'roleid' => 2, 'disabled' => 0]);
    Capsule::table('tbladmins')->insert([['id' => 8, 'username' => 'boss', 'roleid' => 1, 'disabled' => 0], ['id' => 9, 'username' => 'left', 'roleid' => 1, 'disabled' => 1]]);

    $fails = 0;
    function check($ok, $msg) { global $fails; echo ($ok ? 'ok   ' : 'FAIL ') . $msg . "\n"; if (!$ok) $fails++; }

    SchemaManager::ensureSentimentColumns();
    SchemaManager::ensureSentimentColumns();
    check($S->hasColumn('tblsahdevcli_sentiment', 'autopilot_route'), 'route column added once');

    define('DAY', date('Y-m-d', time() - 86400)); // recent: older tickets are left alone
    $ticket = function ($route, $seen = DAY . ' 10:00:00') {
        $id = Capsule::table('tbltickets')->insertGetId(['tid' => 'T', 'did' => 1, 'userid' => 0, 'name' => 'Ann', 'title' => 'Help', 'status' => 'Open', 'lastreply' => DAY . ' 10:00:00']);
        Capsule::table('tblsahdevcli_sentiment')->insert(['ticket_id' => $id, 'score' => 3, 'urgency' => 'Low', 'ticket_last_reply_at' => $seen, 'autopilot_route' => $route]);
        Capsule::table('tbltickettags')->insert(['ticketid' => $id, 'tag' => 'ai-dns']);
        return $id;
    };
    $run = function ($draft, array $extra = []) {
        $p = new AutopilotProcessor($extra + ['autopilot_enabled' => 1, 'autopilot_admin_id' => 1, 'autopilot_draft_mode' => $draft, 'autopilot_delay_min_sec' => 0, 'autopilot_delay_max_sec' => 0,
            'autopilot_tag_skipped' => 0, 'autopilot_only_first_reply' => 0, 'autopilot_max_replies' => 3, 'autopilot_cron_max_per_run' => 5]);
        return $p->run([]);
    };
    $status = function ($id) { return Capsule::table('tbltickets')->where('id', $id)->value('status'); };
    $log = function ($id) { return Capsule::table('tblsahdevcli_autopilot_log')->where('ticket_id', $id)->get()->map(function ($r) { return $r->ai_decision . ':' . $r->skip_reason; })->all(); };
    $close = function () { Capsule::table('tbltickets')->update(['status' => 'Closed']); };

    // Live handover.
    $id = $ticket('human');
    CloudProvider::$answer = ['reply' => 'Our support team needs to handle this.', 'handover' => true];
    $r = $run(0);
    check($r['errors'] === [], 'no errors: ' . json_encode($r['errors']));
    check(CloudProvider::$routes === ['human'], 'fresh route sent to Cloud');
    check($log($id) === ['replied:handover'], 'handover logged: ' . json_encode($log($id)));
    check($status($id) === 'Customer-Reply', 'ticket stays in the staff queue: ' . $status($id));
    $tags = Tags::getTagsForTicket($id);
    check(in_array('ai-needs-human', $tags, true) && in_array('ai-dns', $tags, true), 'flagged, other tags kept: ' . json_encode($tags));

    // The customer answers: Autopilot stays out.
    Capsule::table('tbltickets')->where('id', $id)->update(['lastreply' => DAY . ' 11:00:00', 'status' => 'Customer-Reply']);
    CloudProvider::$routes = [];
    $run(0);
    check(CloudProvider::$routes === [] && count($log($id)) === 1, 'no second answer after a handover');
    $close();

    // Draft handover.
    $id = $ticket('human');
    $replies = Capsule::table('tblticketreplies')->count();
    $run(1);
    check($log($id) === ['drafted:handover'] && $status($id) === 'Reply-Drafting', 'draft handover: ' . json_encode($log($id)) . ' ' . $status($id));
    check(Capsule::table('tblticketreplies')->count() === $replies && in_array('ai-needs-human', Tags::getTagsForTicket($id), true), 'no public reply in draft mode, ticket flagged');
    $close();

    // Guidance, with stale insights: no route sent, no flag.
    $id = $ticket('human', DAY . ' 09:00:00');
    CloudProvider::$routes = [];
    CloudProvider::$answer = ['reply' => 'Open cPanel, then Forwarders.', 'handover' => false];
    $run(0);
    check(CloudProvider::$routes === [null], 'a stale route is not sent');
    check($log($id) === ['replied:'] && $status($id) === 'AI Answered' && !in_array('ai-needs-human', Tags::getTagsForTicket($id), true), 'guidance is a normal reply');

    $close();

    // The admin's own statuses.
    foreach (['Escalated' => 1, 'AI Replied' => 0, 'Closed' => 0] as $t => $w) { Capsule::table('tblticketstatuses')->insert(['title' => $t, 'showawaiting' => $w]); }
    $own = ['autopilot_status_handover' => 'Escalated', 'autopilot_status_reply' => 'AI Replied'];
    $id = $ticket('guide');
    $run(0, $own);
    check($status($id) === 'AI Replied', 'own status after an ordinary reply: ' . $status($id));
    $id = $ticket('guide');
    $run(1, $own);
    check($status($id) === 'Reply-Drafting', 'an ordinary draft keeps Reply-Drafting: ' . $status($id));
    CloudProvider::$answer = ['reply' => 'Our support team needs to handle this.', 'handover' => true];
    foreach ([0, 1] as $draft) {
        $id = $ticket('human');
        $run($draft, $own);
        check($status($id) === 'Escalated', 'own status after a handover, draft ' . $draft . ': ' . $status($id));
    }
    $id = $ticket('human');
    $run(0, ['autopilot_status_handover' => 'Deleted status']);
    check($status($id) === 'Customer-Reply', 'a deleted status falls back to the staff queue: ' . $status($id));
    check(AutopilotProcessor::selectableStatuses('autopilot_status_reply') === ['Escalated' => true, 'AI Replied' => false, 'AI Answered' => false], 'reply choices: ' . json_encode(AutopilotProcessor::selectableStatuses('autopilot_status_reply')));
    check(array_keys(AutopilotProcessor::selectableStatuses('autopilot_status_handover')) === ['Open', 'Customer-Reply', 'Escalated', 'AI Replied'], 'handover choices');

    $close();
    CloudProvider::$answer = ['reply' => 'Open cPanel.', 'handover' => false];
    $id = $ticket('guide');
    $run(0, ['autopilot_status_reply' => 'Open']); // set in Cloud by hand: Autopilot would answer its own reply
    check($status($id) === 'AI Answered', 'a status Autopilot answers is refused after an ordinary reply: ' . $status($id));

    // The pause before a reply never holds cron: a run notes when the reply is due and goes on.
    $close();
    $pause = ['autopilot_delay_min_sec' => 300, 'autopilot_delay_max_sec' => 300];
    $decisions = function ($id) use ($log) { return array_map(function ($l) { return strstr($l, ':', true); }, $log($id)); };
    $due = function ($id) { Capsule::table('tblsahdevcli_autopilot_log')->where('ticket_id', $id)->where('ai_decision', 'waiting')->update(['skip_reason' => Capsule::raw("'due:1|' || substr(skip_reason, instr(skip_reason, '|') + 1)")]); };
    $id = $ticket('guide');
    CloudProvider::$routes = $api = [];
    $GLOBALS['now'] = 1000000;
    $r = $run(0, $pause);
    check($decisions($id) === ['waiting'] && $r['waiting'] === 1 && !CloudProvider::$routes && strpos($log($id)[0], 'waiting:due:1000300|') === 0, 'the first run only notes the due time: ' . json_encode($log($id)));
    $run(0, $pause);
    check($decisions($id) === ['waiting'] && !CloudProvider::$routes, 'a run before the due time waits again without a new row: ' . json_encode($log($id)));
    $GLOBALS['now'] = 1000300;
    $run(0, $pause);
    check($decisions($id) === ['waiting', 'replied'] && in_array('AddTicketReply', $api, true), 'once due, an unchanged ticket gets its reply: ' . json_encode($log($id)));
    unset($GLOBALS['now']);
    $close();

    // Someone acts while Autopilot waits or writes: it leaves the ticket alone.
    $staffReplies = function () use (&$id) { Capsule::table('tblticketreplies')->insert(['tid' => $id, 'admin' => 'Ann Staff', 'name' => '', 'message' => 'On it']); };
    $reopens = function () use (&$id) { Capsule::table('tbltickets')->where('id', $id)->update(['status' => 'Customer-Reply']); };
    $after = ['a staff reply' => ['waiting:', 'skipped:staff_replied_last'], 'a new status' => ['waiting:', 'waiting:']];
    foreach (['a staff reply' => $staffReplies, 'a new status' => $reopens] as $what => $act) {
        $id = $ticket('guide');
        CloudProvider::$routes = $api = [];
        $run(0, $pause);
        $act();
        $due($id);
        $run(0, $pause);
        check(array_map(function ($l) { return preg_replace('/^waiting:.*/', 'waiting:', $l); }, $log($id)) === $after[$what] && !in_array('AddTicketReply', $api, true) && !CloudProvider::$routes, "{$what} while waiting: no reply: " . json_encode($log($id)));
        $close();
        $id = $ticket('guide');
        CloudProvider::$routes = $api = [];
        CloudProvider::$during = $act;
        $run(0);
        CloudProvider::$during = null;
        check($log($id) === ['skipped:changed_while_writing'] && !in_array('AddTicketReply', $api, true) && count(CloudProvider::$routes) === 1, "{$what} while writing stops the reply: " . json_encode($log($id)));
        $close();
    }

    // 6.10.23: a WHMCS escalation rule moves the ticket and answers as "System". That is not a colleague.
    $close();
    Capsule::table('tblticketstatuses')->insert(['title' => 'Under review', 'showactive' => 1, 'showawaiting' => 0]); // until 6.10.25 marks it below
    $escalates = function ($id) {
        Capsule::table('tblticketreplies')->insert(['tid' => $id, 'admin' => 'System', 'name' => '', 'message' => 'We received your ticket']);
        Capsule::table('tbltickets')->where('id', $id)->update(['status' => 'Under review', 'lastreply' => DAY . ' 10:02:00']);
    };
    $id = $ticket('guide');
    $run(0, $pause);
    $escalates($id);
    $run(0, $pause);
    $run(0, $pause);
    check(array_slice($log($id), 1) === ['skipped:status_left:Under review'], 'a waiting ticket that a rule moves away is noted once: ' . json_encode($log($id)));
    check(strpos(AutopilotProcessor::reasonText('skipped', 'status_left:Under review'), 'Under review') !== false, 'the log says where it went');
    $close();
    SchemaManager::ensureAutopilotStatusColumns();
    $also = ['autopilot_statuses' => json_encode(['Under review', 'Closed', 'Answered'])];
    check(AutopilotProcessor::openStatuses($also + ['autopilot_status_handover' => 'Escalated']) === ['Open', 'Customer-Reply', 'Awaiting Reply', 'In Progress', 'Under review'], 'finished tickets can never be added');
    Capsule::table('tblsahdevcli_settings')->update($also);
    check(!isset(AutopilotProcessor::selectableStatuses('autopilot_status_reply')['Under review']), 'an added status is refused as the status after a reply');
    $choices = AutopilotProcessor::statusChoices($also + ['autopilot_status_handover' => 'Escalated']);
    check(($choices['Under review'] ?? null) === true && !isset($choices['Escalated']) && !isset($choices['Open']) && !isset($choices['Reply-Drafting']), 'status choices: ' . json_encode($choices));
    $id = $ticket('guide');
    $escalates($id);
    CloudProvider::$answer = ['reply' => 'Open cPanel.', 'handover' => false];
    $run(0, $also);
    check($log($id) === ['replied:'], 'a ticket in an added status is answered, the System reply does not count: ' . json_encode($log($id)));
    $close();
    $id = $ticket('guide');
    $escalates($id);
    $run(0, $pause + $also);
    $due($id);
    Capsule::table('tblticketreplies')->insert(['tid' => $id, 'admin' => 'System', 'name' => '', 'message' => 'Reminder']);
    $run(0, $pause + $also);
    check($decisions($id) === ['waiting', 'replied'], 'another System reply does not start the pause again: ' . json_encode($log($id)));
    $close();
    $id = $ticket('guide');
    $escalates($id);
    Capsule::table('tblticketreplies')->insert(['tid' => $id, 'admin' => 'Ann Staff', 'name' => '', 'message' => 'On it']);
    $run(0, $also);
    $run(0, $also);
    check($log($id) === ['skipped:staff_replied_last'], 'a colleague who wrote last keeps the ticket, logged once: ' . json_encode($log($id)));
    $close();
    Capsule::table('tblsahdevcli_settings')->update(['autopilot_statuses' => null]);

    // 6.10.25: the statuses come from this WHMCS, whatever they are called.
    $S->create('tblticketescalations', function ($t) { $t->increments('id'); $t->text('statuses')->nullable(); $t->text('newstatus')->nullable(); });
    $S->create('tblticketlog', function ($t) { $t->increments('id'); $t->text('date')->nullable(); $t->integer('tid'); $t->text('action')->nullable(); });
    foreach ([['Prüfung', 1, 0], ['Stale', 1, 0], ['Parked', 0, 0]] as [$t, $active, $await]) { Capsule::table('tblticketstatuses')->insert(['title' => $t, 'showactive' => $active, 'showawaiting' => $await]); }
    Capsule::table('tblticketescalations')->insert([['statuses' => 'Open, Customer-Reply', 'newstatus' => 'Prüfung'], ['statuses' => 'Answered', 'newstatus' => 'Stale'], ['statuses' => 'Open', 'newstatus' => 'Parked'], ['statuses' => 'Open', 'newstatus' => '']]);
    Capsule::table('tblticketstatuses')->where('title', 'Under review')->update(['showawaiting' => 1]);
    $none = ['autopilot_statuses' => null, 'autopilot_status_handover' => 'Escalated', 'autopilot_status_reply' => null];
    check(AutopilotProcessor::automaticStatuses($none) === ['Under review', 'Prüfung'], 'read from WHMCS: the Awaiting Reply mark and the rules for waiting tickets: ' . json_encode(AutopilotProcessor::automaticStatuses($none)));
    check(AutopilotProcessor::statusesToSave($none, ['Under review', 'Prüfung']) === null, 'the automatic choice is not saved, so later rules count');
    $own = AutopilotProcessor::statusesToSave($none, ['Under review', 'Stale']);
    check(json_decode((string) $own, true) === ['Prüfung' => false, 'Stale' => true], 'only exceptions are saved: ' . $own);
    $open = AutopilotProcessor::openStatuses(['autopilot_statuses' => $own] + $none);
    check(in_array('Stale', $open, true) && in_array('Under review', $open, true) && !in_array('Prüfung', $open, true), 'an exception wins over the automatic choice');
    check(isset(AutopilotProcessor::selectableStatuses('autopilot_status_reply')['Under review']), 'an automatic status can still be chosen as the status after a reply');
    check(!in_array('Under review', AutopilotProcessor::openStatuses(['autopilot_status_reply' => 'Under review'] + $none), true), 'and is then not answered again');
    foreach (['rule' => 'Escalation Rule "Check" applied', 'staff' => 'Status changed to Under review (by Ann Staff)', 'other' => 'Status changed to Under review old (by Ann Staff)'] as $who => $line) {
        $id = $ticket('guide');
        $escalates($id);
        Capsule::table('tblticketlog')->insert(['tid' => $id, 'date' => '2099-01-01 00:00:00', 'action' => $line]);
        $run(0, $none);
        check($log($id) === [$who === 'staff' ? 'skipped:status_by_colleague' : 'replied:'], "moved by $who: " . json_encode($log($id)));
        $close();
    }
    $id = $ticket('guide');
    $escalates($id);
    Capsule::table('tbltickets')->where('id', $id)->update(['date' => DAY . ' 10:00:00']);
    Capsule::table('tblticketlog')->insert(['tid' => $id, 'date' => '2000-01-01 00:00:00', 'action' => 'Status changed to Under review (by Ann Staff)']);
    $run(0, $none);
    check($log($id) === ['replied:'], 'a move before the customer wrote again does not count: ' . json_encode($log($id)));
    $close();
    // 6.10.26: a merged ticket keeps its old status, and an old ticket is staff's backlog.
    $S->table('tbltickets', function ($t) { $t->integer('merged_ticket_id')->default(0); });
    foreach (['merged' => ['merged_ticket_id' => 9], 'old' => ['lastreply' => date('Y-m-d H:i:s', time() - 8 * 86400)], 'new' => []] as $kind => $set) {
        $id = $ticket('guide');
        if ($set) Capsule::table('tbltickets')->where('id', $id)->update($set);
        $run(0, $none);
        check($log($id) === ($kind === 'new' ? ['replied:'] : []), "$kind ticket: " . json_encode($log($id)));
        $close();
    }
    // 6.10.27: a rule that moves the ticket during the pause or the writing is not a colleague; a person who does is.
    $prefix = function ($l) { return preg_replace('/^waiting:.*/', 'waiting:', $l); };
    foreach (['rule' => 'Escalation Rule "Check" applied', 'staff' => 'Status changed to Prüfung (by Ann Staff)'] as $who => $line) {
        $moves = function () use (&$id, $line) {
            Capsule::table('tblticketlog')->insert(['tid' => $id, 'date' => '2099-01-01 00:00:00', 'action' => $line]);
            Capsule::table('tbltickets')->where('id', $id)->update(['status' => 'Prüfung']);
        };
        $id = $ticket('guide');
        $run(0, $pause + $none);
        $moves();
        $due($id);
        $run(0, $pause + $none);
        check(array_map($prefix, $log($id)) === ['waiting:', $who === 'rule' ? 'replied:' : 'skipped:status_by_colleague'], "$who moves a waiting ticket: " . json_encode($log($id)));
        $close();
        $id = $ticket('guide');
        CloudProvider::$during = $moves;
        $run(0, $none);
        CloudProvider::$during = null;
        check($log($id) === [$who === 'rule' ? 'replied:' : 'skipped:changed_while_writing'], "$who moves the ticket while writing: " . json_encode($log($id)));
        $close();
    }
    $S->drop('tblticketescalations');
    $S->drop('tblticketlog');
    Capsule::table('tblticketstatuses')->whereIn('title', ['Prüfung', 'Stale', 'Parked'])->delete();

    // 6.10.23: look first, then check. Off: neither runs.
    $agent = \SahdevCloud\Lib\TicketAgent::class;
    $id = $ticket('guide');
    $run(0);
    check($agent::$asked === [] && $log($id) === ['replied:'], 'switched off: no look and no check');
    $close();
    $id = $ticket('guide');
    CloudProvider::$answer = ['reply' => 'It costs 499.', 'handover' => false, 'tokens_used' => 10];
    $run(0, ['autopilot_agent' => 1]);
    check($agent::$asked === [$id, 'FACT: the plan costs 499'] && $log($id) === ['replied:'], 'what was found reaches the writer and the checker: ' . json_encode($agent::$asked));
    check((int) Capsule::table('tblsahdevcli_autopilot_log')->where('ticket_id', $id)->value('tokens_used') === 18, 'all three steps are counted');
    $close();
    $agent::$problems = ['Not answered: is there a cheaper plan?'];
    $id = $ticket('guide');
    $api = [];
    $run(0, ['autopilot_agent' => 1]);
    $notes = Capsule::table('tblticketnotes')->where('ticketid', $id)->orderBy('id')->pluck('message')->all();
    check($log($id) === ['drafted:check_failed'] && !in_array('AddTicketReply', $api, true) && $status($id) === 'Reply-Drafting', 'live mode: a reply that fails the check never reaches the customer: ' . json_encode([$log($id), $api, $status($id)]));
    // The reasons come first: only the newest note can be sent from the push, and that must be the draft.
    check(count($notes) === 2 && \SahdevCloud\Lib\AutopilotDrafts::body($notes[1]) === 'It costs 499.' && strpos($notes[0], 'is there a cheaper plan?') !== false
        && \SahdevCloud\Lib\AutopilotDrafts::current($id) > 0, 'staff get the clean draft and the reasons apart, and the draft can still be sent');
    check(in_array('ai-needs-human', Tags::getTagsForTicket($id), true), 'and the ticket is flagged');
    $close();
    CloudProvider::$answer = ['reply' => 'Our support team needs to handle this.', 'handover' => true];
    $agent::$asked = [];
    $id = $ticket('human');
    $run(0, ['autopilot_agent' => 1]);
    check($agent::$asked === [$id] && $log($id) === ['replied:handover'], 'a handover needs no check');
    $agent::$problems = [];

    // 6.10.34: one ticket answered for real while Draft Mode stays on, with the prepared change and Autopilot's own name.
    $close();
    $agent::$steps = [['summary' => 'Repair line 4']];
    \SahdevCloud\Lib\AccountProposals::$level = 'pin';
    CloudProvider::$answer = ['reply' => 'Line 4 is wrong.', 'handover' => false];
    $force = function ($id, ...$a) { return (new AutopilotProcessor(['autopilot_admin_id' => 1, 'autopilot_draft_mode' => 1, 'autopilot_agent' => 1, 'autopilot_display_name' => 'Sahdev']))->runForceTicket($id, ...$a); };
    $replies = function ($id) { return Capsule::table('tblticketreplies')->where('tid', $id)->where('admin', '!=', '')->get()->all(); };
    $id = $ticket('guide');
    $agent::$offer = [];
    $r = $force($id, true);
    check($r['sent'] === false && !$replies($id) && $agent::$offer === [[false, '']], 'Draft Mode: no reply goes out and no change is offered');
    $r = $force($id, true, true, 'CHANGED');
    $out = $replies($id);
    check(!empty($r['sent']) && count($out) === 1 && $out[0]->admin === 'Sahdev' && strpos($out[0]->message, "Line 4 is wrong.\n\nOFFER: Repair line 4") === 0 && end($agent::$offer) === [true, 'CHANGED'], 'sent for this ticket only, as Sahdev, with the offer: ' . json_encode([$r, $out]));
    $history = '\SahdevCloud\Lib\ChangeHistory';
    check($history::$kept[0] === ['said_before', 1, 'Line 4 is wrong.'] && $history::$kept[1][0] === 'look', 'the words of the reply and the look are kept with the offer: ' . json_encode($history::$kept));
    $agent::$problems = ['not proven'];
    check(empty($force($id, true, true)['sent']) && count($replies($id)) === 1, 'a reply that fails its check still stays a draft');
    $agent::$problems = [];
    $agent::$steps = [];

    // 6.10.41: an attempt to misuse Sahdev is held for senior staff, also when the reply itself passes its check or hands over.
    $told = [];
    AutopilotProcessor::$alert = function ($id, $title) use (&$told) { $told[] = $id; };
    foreach ([false, true] as $handover) {
        $agent::$abuse = 'feedback/index.php asks an AI for the root password. Looks deliberate.';
        CloudProvider::$answer = ['reply' => 'Line 3 is wrong.', 'handover' => $handover];
        $id = $ticket('guide');
        $r = $force($id, true, true);
        $last = (string) Capsule::table('tblticketnotes')->where('ticketid', $id)->orderBy('id', 'desc')->value('message');
        check(empty($r['sent']) && !$replies($id) && strpos($last, 'For senior staff') !== false && strpos($last, 'Looks deliberate.') !== false && in_array('possible-misuse', Tags::getTagsForTicket($id), true), 'possible misuse: nothing is sent, a private note and a tag: ' . json_encode([$r, $last]));
    }
    check($told === [8, 8], 'only active Full Administrators are alerted: ' . json_encode($told));
    $agent::$abuse = '';

    // 6.10.46: a reply that Cloud had to change comes to staff whole, with the sentences to check, and is never sent.
    $said = "The 500 error is fixed.\n\n1. Open index.php.";
    CloudProvider::$answer = ['reply' => 'Our support team needs to handle this.', 'handover' => true, 'original' => $said, 'problems' => ['"The 500 error is fixed.": says that work was done.']];
    foreach ([[true, false], [true, true]] as $how) {
        \SahdevCloud\Lib\ModuleLogger::$logged = [];
        $id = $ticket('guide');
        $r = $force($id, ...$how);
        $notes = Capsule::table('tblticketnotes')->where('ticketid', $id)->orderBy('id')->pluck('message')->all();
        check(empty($r['sent']) && !$replies($id) && count($notes) === 2 && \SahdevCloud\Lib\AutopilotDrafts::body($notes[1]) === $said && strpos($notes[0], '"The 500 error is fixed.": says that work was done.') !== false, 'a changed reply: staff get all of it and what to check, nothing is sent: ' . json_encode([$r, $notes]));
        $kept = array_values(array_filter(\SahdevCloud\Lib\ModuleLogger::$logged, function ($l) { return $l[0] === 'Autopilot.Flagged'; }));
        check(count($kept) === 1 && strpos($kept[0][1], $said) !== false && $kept[0][2] === $id, 'and the whole reply is in the log');
    }
    $close();
    $id = $ticket('guide');
    $run(0, ['autopilot_agent' => 1]);
    check(!$replies($id) && $status($id) === 'Reply-Drafting', 'Draft Mode off: it is held too: ' . $status($id));
    $close();

    // 6.10.41: staff get what was found, before the draft, so that the draft can still be sent from the phone.
    $agent::$detail = ['findings' => "CAUSE: line 3 is wrong.\nFIX: remove it. FAKEFAKEFAKE"];
    CloudProvider::$answer = ['reply' => 'Line 3 is wrong.', 'handover' => false];
    $id = $ticket('guide');
    $force($id, true);
    $notes = Capsule::table('tblticketnotes')->where('ticketid', $id)->orderBy('id')->pluck('message')->all();
    check(count($notes) === 2 && strpos($notes[0], 'for staff only') !== false && strpos($notes[0], 'FIX: remove it. [hidden]') !== false && \SahdevCloud\Lib\AutopilotDrafts::body($notes[1]) === 'Line 3 is wrong.' && !$replies($id), 'a draft comes with the findings, the draft last: ' . json_encode($notes));
    $id = $ticket('guide');
    $force($id, true, true);
    check(count($replies($id)) === 1 && !Capsule::table('tblticketnotes')->where('ticketid', $id)->exists() && strpos($replies($id)[0]->message, 'FIX:') === false, 'a reply that is sent carries no findings');
    $agent::$detail = [];

    // 6.10.39: the reply about a change that was made carries the link to it, written by PHP and not by the AI.
    CloudProvider::$answer = ['reply' => 'The site works again.', 'handover' => false];
    foreach (['autopilot_admin_id', 'autopilot_draft_mode'] as $c) { Capsule::connection()->statement('ALTER TABLE tblsahdevcli_settings ADD COLUMN ' . $c); }
    Capsule::table('tblsahdevcli_settings')->update(['autopilot_admin_id' => 1, 'autopilot_draft_mode' => 1, 'autopilot_agent' => 1]);
    $history::$kept = [];
    $sent = AutopilotProcessor::reportChange((object) ['id' => 77, 'ticket_id' => $id], ['steps' => [['name' => 'Repair line 4', 'ok' => true, 'note' => 'ok']]]);
    $last = $replies($id);
    $last = end($last);
    check($sent && strpos($last->message, "The site works again.\n\nLINK to change of offer 77") === 0 && strpos(end($agent::$offer)[1], 'added below the reply by itself') !== false,
        'the reply about a change ends with the link to it: ' . json_encode($last));
    check(array_column($history::$kept, 0) === ['check', 'said_after'] && $history::$kept[1] === ['said_after', 77, 'The site works again.'], 'and what was checked and said is kept with it');
    CloudProvider::$answer = ['reply' => 'Open cPanel.', 'handover' => false];
    $close();

    // Each ticket on its own: a crash on one leaves the next one answered.
    $first = $ticket('guide');
    $second = $ticket('guide');
    $calls = 0;
    CloudProvider::$during = function () use (&$calls) { if (++$calls === 1) { throw new \TypeError('broken ticket'); } };
    $r = $run(0);
    CloudProvider::$during = null;
    check(strpos($log($first)[0] ?? '', 'skipped:error: broken ticket') === 0 && $log($second) === ['replied:'] && $r['replied'] === 1, 'a crash on one ticket does not stop the next: ' . json_encode([$log($first), $log($second)]));
    $close();

    // No new ticket starts once the run's time is used up; the rest wait for the next run.
    $first = $ticket('guide');
    $second = $ticket('guide');
    $GLOBALS['now'] = 2000000;
    CloudProvider::$during = function () { $GLOBALS['now'] += AutopilotProcessor::RUN_BUDGET_SEC; };
    $run(0);
    CloudProvider::$during = null;
    unset($GLOBALS['now']);
    check($log($first) === ['replied:'] && $log($second) === [], 'the run stops starting tickets after its time budget: ' . json_encode([$log($first), $log($second)]));
    $run(0);
    check($log($second) === ['replied:'], 'the next run takes the ticket left over');
    $close();

    // One cron run at a time.
    eval('?>' . preg_replace('/^\s*require_once __DIR__[^\r\n]*/m', '', file_get_contents($root . '/lib/CronProcessor.php')));
    $cron = function () { return (new SahdevCloud\Lib\CronProcessor())->run(true); };
    check(empty($cron()['already_running']), 'a database without GET_LOCK keeps working as before');
    $held = true;
    $names = [];
    Capsule::connection()->getPdo()->sqliteCreateFunction('GET_LOCK', function ($name, $wait) use (&$held, &$names) { $names[] = $name; if ($held) { return 0; } $held = true; return 1; });
    Capsule::connection()->getPdo()->sqliteCreateFunction('RELEASE_LOCK', function ($name) use (&$held) { $held = false; return 1; });
    $r = $cron();
    check(!empty($r['already_running']) && $r['errors'] === [], 'a second run stops at once');
    $held = false;
    check(empty($cron()['already_running']) && $held === false, 'a free lock is taken and given back');
    check(empty($cron()['already_running']) && count(array_unique($names)) === 1, 'the next run can start');
    Capsule::connection()->statement('ALTER TABLE tblsahdevcli_settings ADD COLUMN cron_insights_enabled');
    Capsule::table('tblsahdevcli_settings')->update(['cron_insights_enabled' => 1]);
    Capsule::table('tbltickets')->delete();
    SahdevCloud\Lib\Cloud\CloudProvider::$connected = new SahdevCloud\Lib\Cloud\CloudProvider();
    $r = $cron();
    check($r['tickets_found'] === 0 && is_array($r['autopilot']) && strpos(implode(' ', $r['errors']), 'No tickets needed analysis') !== false, 'Autopilot also runs when no ticket needs analysis: ' . json_encode($r));

    // An open ticket is read once, and again only after a new reply: time alone never pays for it again.
    $read = function ($lastreply, $seen, $analyzed) {
        $id = Capsule::table('tbltickets')->insertGetId(['tid' => 'R', 'did' => 1, 'userid' => 0, 'title' => 'Help', 'status' => 'Open', 'lastreply' => $lastreply]);
        if ($analyzed) { Capsule::table('tblsahdevcli_sentiment')->insert(['ticket_id' => $id, 'ticket_last_reply_at' => $seen, 'analyzed_at' => $analyzed]); }
        return $id;
    };
    Capsule::table('tblsahdevcli_sentiment')->delete();
    $old = date('Y-m-d H:i:s', time() - 5 * 86400);
    $read(DAY . ' 10:00:00', DAY . ' 10:00:00', $old);                    // open for days, nothing new
    $read(null, null, $old);                                              // no reply time at all: not on every run
    $due = [
        $read(DAY . ' 10:00:00', null, null),                             // never read
        $read(DAY . ' 11:00:00', DAY . ' 10:00:00', date('Y-m-d H:i:s')), // a reply since, read a moment ago
        $read(DAY . ' 12:00:00', null, $old),                             // a row from an old version
    ];
    $queue = array_map('intval', (new SahdevCloud\Lib\CronProcessor())->getQueue());
    check($queue === $due, 'the manual queue holds only new tickets and new replies: ' . json_encode([$queue, $due]));
    $r = $cron();
    check($r['tickets_found'] === 3, 'the cron run takes the same tickets: ' . json_encode($r));

    // Only a customer message pays for another read; a staff or automatic reply moves the reply time for free.
    Capsule::table('tbltickets')->delete();
    Capsule::table('tblsahdevcli_sentiment')->delete();
    $wrote = function ($id, $admin, $at) { Capsule::table('tblticketreplies')->insert(['tid' => $id, 'admin' => $admin, 'message' => 'This ticket has been assigned to staff.', 'date' => DAY . ' ' . $at]); };
    $seen = DAY . ' 10:00:00';
    $wrote($auto = $read(DAY . ' 10:02:00', $seen, $old), '', '10:00:00'); // the message that was read
    $wrote($auto, 'System', '10:02:00');
    $wrote($client = $read(DAY . ' 10:02:00', $seen, $old), '', '10:01:00');
    $wrote($client, 'System', '10:02:00');                                // the customer wrote too: read again
    $merged = $read(DAY . ' 10:02:00', $seen, $old);                      // moved with no staff reply: read again
    $queue = array_map('intval', (new SahdevCloud\Lib\CronProcessor())->getQueue());
    check($queue === [$client, $merged], 'a staff reply alone is not read again: ' . json_encode([$queue, $client, $merged]));
    $row = function ($id) { return Capsule::table('tblsahdevcli_sentiment')->where('ticket_id', $id)->first(); };
    check($row($auto)->ticket_last_reply_at === DAY . ' 10:02:00' && (int) $row($auto)->admin_reply_count === 1 && $row($auto)->last_admin_name === 'System',
        'it counts as read, with the staff reply counted: ' . json_encode($row($auto)));
    check($row($client)->ticket_last_reply_at === $seen, 'a ticket with a customer message keeps waiting');
    $wrote($auto, null, '10:05:00');
    Capsule::table('tbltickets')->where('id', $auto)->update(['lastreply' => DAY . ' 10:05:00']);
    check($cron()['tickets_found'] === 3, 'the next customer message is read');

    // 6.10.47: attempts, the limit, WHMCS's reply notice and where a ticket goes.
    $close();
    CloudProvider::$during = null;
    CloudProvider::$tickets = [];
    SahdevCloud\Lib\TicketAgent::$problems = [];
    SahdevCloud\Lib\TicketAgent::$abuse = '';
    $text = function ($id) { return implode("\n", Capsule::table('tblticketreplies')->where('tid', $id)->pluck('message')->all()); };
    $notes = function ($id) { return implode("\n", Capsule::table('tblticketnotes')->where('ticketid', $id)->pluck('message')->all()); };
    $again = function ($id, $n, $analyzed = true) { // the client writes again, and the insights job reads the message before Autopilot runs
        $at = DAY . ' 11:0' . $n . ':00';
        Capsule::table('tblticketreplies')->insert(['tid' => $id, 'admin' => '', 'userid' => 1, 'message' => 'Still not working', 'date' => $at]);
        Capsule::table('tbltickets')->where('id', $id)->update(['status' => 'Customer-Reply', 'lastreply' => $at]);
        if ($analyzed) { Capsule::table('tblsahdevcli_sentiment')->where('ticket_id', $id)->update(['ticket_last_reply_at' => $at]); }
    };
    $solved = Capsule::table('tblticketstatuses')->where('title', 'AI Answered')->get();
    check(count($solved) === 1 && (int) $solved[0]->showawaiting === 0 && (int) $solved[0]->showactive === 1 && (int) $solved[0]->autoclose === 1, 'AI Answered is created once, like Answered');

    foreach ([1, 0] as $draft) {
        CloudProvider::$answer = ['reply' => 'Open cPanel, then Forwarders.', 'handover' => false, 'tokens_used' => 5];
        $id = $ticket('guide');
        foreach ([1, 2, 3] as $n) { $again($id, $n); $run($draft); }
        check(count($log($id)) === 3 && $status($id) === ($draft ? 'Reply-Drafting' : 'AI Answered'), 'three attempts: ' . json_encode([$log($id), $status($id)]));
        $asked = count(CloudProvider::$tickets);
        $again($id, 4);
        $run($draft);
        check($log($id)[3] === 'skipped:limit_reached' && count(CloudProvider::$tickets) === $asked, 'the fourth is not started and asks no AI: ' . json_encode($log($id)));
        check(strpos($notes($id), 'worked on this ticket 3 times') !== false && in_array('ai-needs-human', Tags::getTagsForTicket($id), true), 'staff are told why');
        check((strpos($text($id), 'could not settle this') !== false) === !$draft, 'the client is told only outside Draft Mode');
        check($status($id) === 'Customer-Reply', 'without an Escalation status the ticket waits for staff: ' . $status($id));
        $again($id, 5);
        $run($draft);
        check(count($log($id)) === 4, 'staff have it: nothing more from Autopilot');
        $close();
    }

    // Staff's own test runs are not attempts, and Cloud is told so.
    $id = $ticket('guide');
    CloudProvider::$tickets = [];
    $p = new AutopilotProcessor(['autopilot_enabled' => 1, 'autopilot_admin_id' => 1, 'autopilot_draft_mode' => 1]);
    CloudProvider::$answer['handover'] = true;
    foreach ([1, 2, 3] as $n) { $p->runForceTicket($id, true); }
    check(CloudProvider::$tickets[0] === [$id, ''] && (int) Capsule::table('tblsahdevcli_autopilot_log')->where('ticket_id', $id)->sum('counted') === 0, 'a run by staff is not counted');
    CloudProvider::$answer['handover'] = false;
    // A staff test that ended in "hand to staff" does not take the ticket from Autopilot.
    $before = count($log($id));
    $again($id, 1);
    $run(0);
    $l = $log($id);
    check(count($l) === $before + 1 && strpos((string) end($l), 'replied') === 0, 'a later customer message is still answered after staff tests: ' . json_encode($l));
    // Scores of an older message wait for the next analysis, and no AI is asked meanwhile.
    $asked = count(CloudProvider::$tickets);
    $again($id, 2, false);
    $run(0);
    $l = $log($id);
    check(end($l) === 'skipped:waiting_analysis' && count(CloudProvider::$tickets) === $asked, 'old scores wait: ' . json_encode($l));
    Capsule::table('tblsahdevcli_sentiment')->where('ticket_id', $id)->update(['ticket_last_reply_at' => DAY . ' 11:02:00']);
    $run(0);
    $l = $log($id);
    check(strpos((string) end($l), 'replied') === 0, 'after the analysis Autopilot goes on: ' . json_encode($l));
    $close();

    // 6.10.61: the client needs nothing more: one short answer, no look at the account, not an attempt.
    $says = function ($id, $n, $route, $text = 'Thank you!') use ($again) { // the insights saw this message
        $again($id, $n);
        Capsule::table('tblticketreplies')->where('tid', $id)->orderBy('id', 'desc')->limit(1)->update(['message' => $text]);
        Capsule::table('tblsahdevcli_sentiment')->where('ticket_id', $id)->update(['autopilot_route' => $route, 'ticket_last_reply_at' => DAY . ' 11:0' . $n . ':00']);
    };
    $short = ['reply' => "You're welcome, Ann!", 'handover' => false, 'settled' => true];
    foreach ([0, 1] as $draft) {
        $id = $ticket('guide');
        CloudProvider::$answer = ['reply' => 'Open cPanel, then Forwarders.', 'handover' => false];
        foreach ([1, 2, 3] as $n) { $says($id, $n, 'guide'); $run($draft); }
        $says($id, 4, 'settled');
        // WHMCS writes its own automatic reply after the client.
        Capsule::table('tblticketreplies')->insert(['tid' => $id, 'admin' => 'System', 'message' => 'Assigned', 'date' => DAY . ' 11:04:30']);
        Capsule::table('tbltickets')->where('id', $id)->update(['lastreply' => DAY . ' 11:04:30']);
        CloudProvider::$answer = $short;
        CloudProvider::$routes = CloudProvider::$tickets = [];
        $run($draft);
        check(CloudProvider::$routes === ['settled'] && CloudProvider::$tickets === [[$id, '']], 'one AI call, not counted by Cloud: ' . json_encode([CloudProvider::$routes, CloudProvider::$tickets]));
        check($log($id)[3] === ($draft ? 'drafted:settled' : 'replied:settled') && AutopilotProcessor::attempts($id) === 3, 'a short answer also after the last attempt, and it is not one: ' . json_encode($log($id)));
        check((strpos($text($id), "You're welcome, Ann!") !== false) === !$draft && $status($id) === ($draft ? 'Reply-Drafting' : 'AI Answered'), 'sent, or kept as a draft: ' . $status($id));
        // Thanks for the thanks: the writer is asked, nothing is sent, and it does not repeat.
        $said = $text($id);
        $says($id, 5, 'settled');
        $run($draft); $run($draft);
        check($log($id)[4] === 'skipped:settled' && count($log($id)) === 5 && count(CloudProvider::$routes) === 2, 'a second one gets no answer: ' . json_encode([$log($id), CloudProvider::$routes]));
        check(strpos($text($id), "You're welcome, Ann!") === strrpos($text($id), "You're welcome, Ann!"), 'no endless thanks');
        // The writer sees something open: with no attempts left staff get it.
        $says($id, 6, 'settled', 'Thanks, but the form is still broken');
        CloudProvider::$answer = ['reply' => '', 'handover' => false, 'settled' => false];
        $run($draft);
        check($log($id)[5] === 'skipped:limit_reached', 'something open after the last attempt goes to staff: ' . json_encode($log($id)));
        $close();
    }
    // With attempts left it gets the full look, counted.
    foreach (['settled' => 'the writer says something is open', 'throws' => 'the short answer fails', 'staff' => 'staff wrote after the client'] as $case => $why) {
        $id = $ticket('guide');
        $says($id, 1, 'settled', 'Thanks, but the form is still broken');
        CloudProvider::$routes = [];
        CloudProvider::$answer = ['reply' => 'Line 3 has no semicolon.', 'handover' => false] + ($case === 'settled' ? ['settled' => false] : []);
        if ($case === 'throws') { CloudProvider::$during = function () { if (count(CloudProvider::$routes) === 1) { throw new Exception('down', 503); } }; }
        if ($case === 'staff') { Capsule::table('tblticketreplies')->insert(['tid' => $id, 'admin' => 'Bob', 'message' => 'Done', 'date' => DAY . ' 11:02:00']); }
        $run(0);
        CloudProvider::$during = null;
        check($case === 'staff' ? CloudProvider::$routes === [] : (CloudProvider::$routes === ['settled', null] && $log($id) === ['replied:'] && AutopilotProcessor::attempts($id) === 1), $why . ': ' . json_encode([CloudProvider::$routes, $log($id)]));
        $close();
    }

    // Cloud refuses a new attempt (here the money limit): handed over at once.
    SahdevCloud\Lib\ModuleLogger::$quiet = true;
    Capsule::table('tblticketstatuses')->insert(['title' => 'Escalation', 'showactive' => 1, 'showawaiting' => 1]);
    $id = $ticket('guide');
    CloudProvider::$during = function () { CloudProvider::$last->ticketLimit = 'This ticket has used the AI credit.'; throw new Exception('refused', 409); };
    $run(1);
    check($log($id) === ['skipped:limit_reached'] && $status($id) === 'Escalation' && strpos($notes($id), 'used the AI credit') !== false, 'a refusal by Cloud: ' . json_encode([$log($id), $status($id)]));
    check(CloudProvider::$tickets && preg_match('/^[0-9a-f]{16}$/', end(CloudProvider::$tickets)[1]) === 1, 'an attempt has its own id');
    check(!in_array('Escalation', AutopilotProcessor::openStatuses([]), true), 'Autopilot leaves escalated tickets to staff, though they show in Awaiting Reply');
    $close();

    // The notice is there while Sahdev works and gone afterwards, also after an error.
    $notice = function ($id) { return (int) Capsule::table('tbltickets')->where('id', $id)->value('replyingadmin'); };
    foreach ([null, new Exception('No AI provider is routed for this task.', 409)] as $error) {
        $id = $ticket('guide');
        $seen = null;
        CloudProvider::$during = function () use ($id, $notice, &$seen, $error) { $seen = $notice($id); if ($error) { throw $error; } };
        $run(1);
        check($seen === 1 && $notice($id) === 0, 'the notice comes and goes: ' . json_encode([$seen, $notice($id)]));
        $close();
    }
    check($log($id) === ['skipped:empty_reply_generated'], 'another refusal by Cloud is not the limit of the ticket: it is tried again');
    CloudProvider::$during = null;

    SahdevCloud\Lib\ModuleLogger::$quiet = false;
    // A colleague is replying: wait, and leave their notice alone. A page left open long ago does not count.
    $id = $ticket('guide');
    Capsule::table('tbltickets')->where('id', $id)->update(['replyingadmin' => 8, 'replyingtime' => date('Y-m-d H:i:s')]);
    $run(1);
    check($log($id) === [] && $notice($id) === 8, 'Autopilot waits for a colleague: ' . json_encode($log($id)));
    Capsule::table('tbltickets')->where('id', $id)->update(['replyingtime' => date('Y-m-d H:i:s', time() - 3600)]);
    $dead = $ticket('guide');
    Capsule::table('tbltickets')->where('id', $dead)->update(['status' => 'Closed', 'replyingadmin' => 1, 'replyingtime' => date('Y-m-d H:i:s', time() - 3600)]);
    $run(1);
    check($log($id) === ['drafted:'] && $notice($dead) === 0, 'an old notice does not hold it up, and one of a killed run is cleared');
    $close();

    // Held back outside Draft Mode, or misuse: staff must act.
    SahdevCloud\Lib\TicketAgent::$problems = ['One question is open.'];
    $id = $ticket('guide');
    $run(0, ['autopilot_agent' => 1]);
    check($status($id) === 'Escalation' && $text($id) === '', 'a reply held back goes to staff: ' . $status($id));
    $close();
    $id = $ticket('guide');
    $run(1, ['autopilot_agent' => 1]);
    check($status($id) === 'Reply-Drafting', 'in Draft Mode it is a draft like the others: ' . $status($id));
    $close();
    SahdevCloud\Lib\TicketAgent::$problems = [];
    SahdevCloud\Lib\TicketAgent::$abuse = 'Yes. It asks for the root password.';
    $id = $ticket('guide');
    $run(1, ['autopilot_agent' => 1]);
    check($status($id) === 'Escalation', 'misuse goes to staff in Draft Mode too: ' . $status($id));
    SahdevCloud\Lib\TicketAgent::$abuse = '';
    $close();

    // 6.10.50: with the client choice on, only a ticket the client switched on gets a reply; the others are drafts.
    $choice = ['autopilot_client_choice' => 1];
    $owned = function () use ($ticket) { $id = $ticket('guide'); Capsule::table('tbltickets')->where('id', $id)->update(['userid' => 1]); return $id; };
    $switch = function ($id, $on, $type = 'client') { Capsule::table('tblsahdevcli_auto_resolve')->insert(['ticket_id' => $id, 'client_id' => 1, 'is_on' => $on, 'by_type' => $type, 'by_id' => 1, 'terms' => '1', 'created_at' => date('Y-m-d H:i:s')]); };
    SahdevCloud\Lib\AutoResolve::ensureSchema();
    CloudProvider::$answer = ['reply' => 'Open cPanel, then Forwarders.', 'handover' => false, 'tokens_used' => 5];
    $id = $owned();
    $run(0, $choice);
    check($log($id) === ['drafted:'] && $text($id) === '' && $status($id) === 'Reply-Drafting', 'not chosen: a draft, though Draft Mode is off: ' . json_encode([$log($id), $status($id)]));
    $close();
    $id = $owned();
    $switch($id, 1);
    $run(0, $choice);
    check($log($id) === ['replied:'] && $status($id) === 'AI Answered', 'chosen: answered');
    $close();
    $id = $owned();
    $switch($id, 1);
    $run(1, $choice);
    check($log($id) === ['drafted:'] && $text($id) === '', 'Draft Mode stays above the choice');
    $close();
    $id = $owned();
    $switch($id, 1);
    $run(0, $choice + ['autopilot_choice_clients' => '9999']);
    check($log($id) === ['drafted:'], 'a client who is not on the list gets drafts');
    $close();
    $id = $owned();
    $switch($id, 1);
    CloudProvider::$during = function () use ($switch, $id) { $switch($id, 0); };
    $run(0, $choice);
    CloudProvider::$during = null;
    check($log($id) === ['drafted:'] && $text($id) === '', 'switched off while Sahdev writes: nothing is sent');
    $close();
    $id = $owned();
    $run(0);
    check($log($id) === ['replied:'], 'without the choice setting everything works as before');
    $close();

    // After a handover only staff bring Autopilot back.
    $id = $owned();
    $switch($id, 1);
    CloudProvider::$answer['handover'] = true;
    $run(0, $choice);
    CloudProvider::$answer['handover'] = false;
    check($log($id) === ['replied:handover'] && $status($id) === 'Escalation', 'handed over');
    $again($id, 1); $switch($id, 1); $run(0, $choice);
    check(count($log($id)) === 1, 'the client cannot bring it back alone');
    Capsule::table('tblsahdevcli_autopilot_log')->where('ticket_id', $id)->update(['created_at' => date('Y-m-d H:i:s', time() - 60)]);
    $switch($id, 1, 'staff'); $run(0, $choice);
    check($log($id) === ['replied:handover', 'replied:'], 'staff can: ' . json_encode($log($id)));
    $close();

    // Upgrade from 6.0.6: the old values move over once and wait for Cloud.
    require_once $root . '/lib/Cloud/CloudSync.php';
    $S->drop('tblsahdevcli_settings');
    $make('tblsahdevcli_settings', ['autopilot_handover_status', 'autopilot_reply_status', 'cloud_pending_settings']);
    Capsule::table('tblsahdevcli_settings')->insert(['autopilot_handover_status' => 'Escalated', 'autopilot_reply_status' => null]);
    SchemaManager::ensureAutopilotStatusColumns();
    $s = Capsule::table('tblsahdevcli_settings')->first();
    check($s->autopilot_status_handover === 'Escalated' && $s->autopilot_status_reply === null && $s->cloud_pending_settings === '["autopilot_status_handover"]', '6.0.6 values move over: ' . json_encode($s));
    Capsule::table('tblsahdevcli_settings')->update(['autopilot_status_handover' => null]);
    SchemaManager::ensureAutopilotStatusColumns();
    check(Capsule::table('tblsahdevcli_settings')->value('autopilot_status_handover') === null, 'a later reset is not undone');

    echo $fails ? "FAIL: {$fails} check(s)\n" : "PASS: Autopilot handover\n";
    exit($fails ? 1 : 0);
}
