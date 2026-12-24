<?php
/**
 * Offline regression: the client's choice per ticket (AutoResolve): who gets it, who may switch, the daily limit,
 * the record with the terms, offers that end when it is switched off, and what the three places show.
 *
 *   SAHDEV_VENDOR=/path/vendor/autoload.php php scratch/test_auto_resolve.php
 */
namespace SahdevCloud\Lib {
    class ChatService { public static function assistantName(): string { return 'Sah<dev'; } }
    class AccountTransaction { public static $now = null; }
    class ModuleLogger { public static $lines = []; public static function __callStatic($m, $a) { self::$lines[] = $a; } }
    class AutopilotProcessor { const ATTEMPTS = 5; public static $n = 0; public static function attempts(int $id): int { return self::$n; } }
}

namespace {
    use Illuminate\Database\Capsule\Manager as Capsule;
    use SahdevCloud\Lib\AccountProposals;
    use SahdevCloud\Lib\AccountProposalsPage;
    use SahdevCloud\Lib\AutopilotProcessor;
    use SahdevCloud\Lib\AutoResolve;
    use SahdevCloud\Lib\ModuleLogger;

    define('WHMCS', true);
    error_reporting(E_ALL & ~E_DEPRECATED);
    $root = dirname(__DIR__);
    require getenv('SAHDEV_VENDOR') ?: $root . '/vendor/autoload.php';
    function generate_token($t) { return 'staff-token'; }
    $db = new Capsule();
    $db->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
    $db->setAsGlobal();
    class_alias(Capsule::class, 'WHMCS\Database\Capsule');
    foreach (['AccountProposals', 'AccountProposalsPage', 'AutoResolve'] as $c) {
        eval('?>' . preg_replace('/^\s*require_once [^\n]*\n/m', '', str_replace("\r\n", "\n", file_get_contents("$root/lib/$c.php"))));
    }
    $failed = 0;
    function check($ok, string $what) { global $failed; if (!$ok) { $failed++; echo "FAIL $what\n"; } }

    $s = Capsule::schema();
    $s->create('tbltickets', function ($t) { $t->increments('id'); foreach (['tid', 'c', 'status'] as $c) { $t->string($c); } $t->integer('did'); $t->integer('userid'); });
    $s->create('tbladmins', function ($t) { $t->increments('id'); $t->string('firstname'); $t->string('lastname'); });
    $s->create('tblsahdevcli_settings', function ($t) {
        $t->increments('id');
        foreach (['autopilot_enabled', 'autopilot_draft_mode', 'autopilot_client_choice', 'autopilot_client_daily', 'autopilot_max_replies'] as $c) { $t->integer($c)->nullable(); }
        foreach (['autopilot_choice_clients', 'autopilot_allowed_depts', 'autopilot_blocked_depts', 'autopilot_terms_url'] as $c) { $t->text($c)->nullable(); }
    });
    $s->create(AccountProposals::TABLE, function ($t) { $t->increments('id'); $t->integer('ticket_id'); $t->string('status'); $t->string('result')->nullable(); $t->dateTime('touched_at')->nullable(); });
    Capsule::table('tbladmins')->insert(['firstname' => 'Priya', 'lastname' => 'S']);
    Capsule::table('tblsahdevcli_settings')->insert(['autopilot_enabled' => 1, 'autopilot_draft_mode' => 0, 'autopilot_client_choice' => 0, 'autopilot_client_daily' => 2, 'autopilot_max_replies' => 5, 'autopilot_allowed_depts' => '1,3']);
    $set = function (array $v) { Capsule::table('tblsahdevcli_settings')->update($v); };
    $n = 0;
    $ticket = function (int $client = 7, int $dept = 1) use (&$n) { $n++; Capsule::table('tbltickets')->insert(['id' => $n, 'tid' => "T-$n", 'c' => "code$n", 'status' => 'Open', 'did' => $dept, 'userid' => $client]); return Capsule::table('tbltickets')->find($n); };
    $who = ['user_id' => 70, 'client_id' => 7, 'owner' => true, 'tickets' => true, 'name' => 'Ann <b>', 'masquerade' => false];
    AccountProposals::$who = $who;
    AccountProposalsPage::$token = 'tok';
    $form = ['templatefile' => 'supportticketsubmit-steptwo', 'deptid' => 1];

    // Off: nothing shows, nothing changes.
    $t = $ticket();
    check(AutoResolve::ticketBox($form) === '' && AutoResolve::clientRow(['tid' => 'T-1', 'c' => 'code1']) === '' && AutoResolve::staffPanel(1) === '', 'off: nothing shows');
    check(AutoResolve::byClient($t, $who, true) === 'no', 'off: cannot be switched on');
    check(AutoResolve::maySend(AutoResolve::settings(), 1), 'off: Autopilot sends as before');
    check(!AutoResolve::maySend([], 1), 'no settings: a draft');

    $set(['autopilot_client_choice' => 1]);
    $box = AutoResolve::ticketBox($form);
    check(strpos($box, 'sahdev_auto_resolve') !== false && strpos($box, ' checked') === false && strpos($box, 'page=ai-terms') !== false, 'the box shows, not ticked, with the terms');
    check(strpos($box, '<dev') === false && substr_count($box, '</script>') === 1, 'names are escaped inside the script');
    check(AutoResolve::ticketBox(['templatefile' => 'viewticket'] + $form) === '' && AutoResolve::ticketBox(['deptid' => 2] + $form) === '', 'only on the form, only in departments Autopilot answers');
    AccountProposals::$who = false;
    check(AutoResolve::ticketBox($form) === '', 'a guest gets no box');
    AutoResolve::opened(1, ['sahdev_auto_resolve' => '1']);
    check(!AutoResolve::isOn(1), 'a guest cannot switch it on with a made-up field');
    AccountProposals::$who = $who;

    // Ticked on a new ticket.
    AutoResolve::opened(1, []);
    check(AutoResolve::last(1) === null, 'not ticked: no record');
    AutoResolve::opened(1, ['sahdev_auto_resolve' => '1']);
    $row = AutoResolve::last(1);
    check($row->is_on == 1 && $row->by_type === 'client' && $row->by_id == 70 && $row->terms === AutoResolve::TERMS_VERSION, 'ticked: who, when and which terms');
    check(AutoResolve::maySend(AutoResolve::settings(), 1), 'Autopilot may answer this one');
    $set(['autopilot_draft_mode' => 1]);
    check(!AutoResolve::maySend(AutoResolve::settings(), 1), 'Draft Mode stays above it');
    check(strpos(AutoResolve::staffPanel(1), 'still drafts') !== false, 'staff see that');
    $set(['autopilot_draft_mode' => 0]);

    // Another client's ticket, and staff inside the client area.
    $other = $ticket(8);
    check(AutoResolve::byClient($other, $who, true) === 'no' && AutoResolve::byClient($other, $who, false) === 'no', 'not another client\'s ticket');
    check(AutoResolve::clientRow(['tid' => 'T-2', 'c' => 'code2']) === '' && AutoResolve::clientRow(['tid' => 'T-1', 'c' => 'wrong']) === '' && AutoResolve::clientRow(['tid' => ['x'], 'c' => 'y']) === '', 'nor its switch');
    check(AutoResolve::byClient($ticket(), ['masquerade' => true] + $who, true) === 'client', 'staff logged in as the client cannot accept the terms');

    check(AutoResolve::byClient($t, ['owner' => false, 'tickets' => false] + $who, true) === 'no', 'a user without the ticket right cannot');

    // The daily limit, and the same ticket again.
    check(AutoResolve::byClient($ticket(), $who, true) === 'on' && AutoResolve::byClient($ticket(), $who, true) === 'limit', 'two tickets a day, not three');
    Capsule::table(AccountProposals::TABLE)->insert([['ticket_id' => 1, 'status' => 'offered'], ['ticket_id' => 1, 'status' => 'done'], ['ticket_id' => 2, 'status' => 'offered']]);
    check(AutoResolve::clientPost(['token' => 'bad', 'sp_tid' => 'T-1', 'sp_c' => 'code1', 'sp_on' => '0']) === 'viewticket.php?tid=T-1&c=code1&sahdev_note=no' && AutoResolve::isOn(1), 'a wrong token changes nothing');
    check(AutoResolve::clientPost(['token' => 'tok', 'sp_tid' => 'T-1', 'sp_c' => 'code1', 'sp_on' => '0']) === 'viewticket.php?tid=T-1&c=code1&sahdev_note=off' && !AutoResolve::isOn(1), 'switched off in the ticket');
    check(Capsule::table(AccountProposals::TABLE)->orderBy('id')->pluck('status')->all() === ['withdrawn', 'done', 'offered'], 'its open offer ends, others stay');
    check(AutoResolve::clientPost(['sp_tid' => 'x', 'sp_c' => 'y', 'token' => 'tok']) === 'supporttickets.php', 'an unknown ticket goes to the list');
    $r = AutoResolve::clientRow(['tid' => 'T-1', 'c' => 'code1', 'sahdev_note' => 'off']);
    $sw = AutoResolve::ticketSwitch(['templatefile' => 'viewticket'], ['tid' => 'T-1', 'c' => 'code1']);
    check(strpos($sw, 'Switch on') !== false && substr_count($sw, '</script>') === 1 && strpos($sw, '<dev') === false && AutoResolve::ticketSwitch(['templatefile' => 'clientareahome'], ['tid' => 'T-1', 'c' => 'code1']) === '', 'the switch goes into the ticket page only');
    check(strpos($r, 'Switched off.') !== false && strpos($r, 'Switch on</button>') !== false && strpos($r, 'AI support terms') !== false, 'the ticket shows it with the way back');
    check(AutoResolve::byClient(Capsule::table('tbltickets')->find(1), $who, true) === 'on', 'the same ticket again does not count twice');

    // Staff.
    check(AutoResolve::byStaff($other, 1, true) === 'client', 'staff cannot switch it on for a client who never accepted');
    check(strpos(AutoResolve::staffPanel(2), 'did not choose') !== false && strpos(AutoResolve::staffPanel(2), '<button') === false, 'staff see that the client did not choose, without a button');
    check(AutoResolve::byStaff(Capsule::table('tbltickets')->find(1), 1, false) === 'off' && AutoResolve::byStaff(Capsule::table('tbltickets')->find(1), 1, true) === 'on', 'staff switch it off and on again');
    check(AutoResolve::reopenedAt(1) !== '' && AutoResolve::reopenedAt(2) === '', 'and that is remembered');
    AutopilotProcessor::$n = 5;
    AutoResolve::byStaff(Capsule::table('tbltickets')->find(1), 1, false);
    check(AutoResolve::byStaff(Capsule::table('tbltickets')->find(1), 1, true) === 'spent', 'not past the last attempt');
    $p = AutoResolve::staffPanel(1);
    check(strpos($p, 'Switched off by Priya S') !== false && strpos($p, 'version 2') !== false && strpos($p, '5 of 5') !== false && strpos($p, 'Ann <b>') === false, 'staff see who, the terms and the attempts');

    // Only some clients; the company's own terms.
    $set(['autopilot_choice_clients' => '8, 9']);
    check(AutoResolve::ticketBox($form) === '' && AutoResolve::byClient($ticket(), $who, true) === 'no', 'a client who is not on the list has no choice');
    $set(['autopilot_choice_clients' => '7', 'autopilot_client_daily' => 9, 'autopilot_terms_url' => 'https://example.test/ai-terms']);
    $t = $ticket();
    check(AutoResolve::byClient($t, $who, true) === 'on' && AutoResolve::last((int) $t->id)->terms === 'https://example.test/ai-terms', 'own terms page is what was accepted');
    $set(['autopilot_terms_url' => 'javascript:alert(1)']);
    check(AutoResolve::termsUrl() === 'index.php?m=sahdevcloud&page=ai-terms', 'only an https address counts');
    check(strpos(AutoResolve::termsHtml(), '<dev') === false && AutoResolve::termsPage()['requirelogin'] === false, 'the terms open without login');

    echo $failed ? "FAIL: $failed check(s)\n" : "PASS: the client's choice per ticket\n";
    exit($failed ? 1 : 0);
}
