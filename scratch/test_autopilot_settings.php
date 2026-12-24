<?php
/**
 * Offline regression: the Autopilot settings on WHMCS's Ticket Autopilot page (AutopilotSettings): what a posted form
 * saves, Cloud's maximums, and what the page leaves alone when Cloud or WHMCS does not give it.
 *
 *   SAHDEV_VENDOR=/path/vendor/autoload.php php scratch/test_autopilot_settings.php
 */
use Illuminate\Database\Capsule\Manager as Capsule;
use SahdevCloud\Lib\AutopilotSettings;

define('WHMCS', true);
error_reporting(E_ALL & ~E_DEPRECATED);
$root = dirname(__DIR__);
require getenv('SAHDEV_VENDOR') ?: $root . '/vendor/autoload.php';
require $root . '/lib/AutopilotSettings.php';
$db = new Capsule();
$db->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
$db->setAsGlobal();
function check($ok, $what) { if (!$ok) { echo "FAIL: $what\n"; exit(1); } }

$post = ['autopilot_mode' => 'send', 'autopilot_max_replies' => '9', 'autopilot_ticket_cents' => '900', 'autopilot_client_daily' => '0', 'autopilot_max_sentiment' => '8',
    'autopilot_delay_min_sec' => '600', 'autopilot_delay_max_sec' => '60', 'autopilot_cron_max_per_run' => '5', 'autopilot_only_first_reply' => '1',
    'autopilot_blocked_topics' => ' refund, legal ', 'autopilot_allowed_depts' => ['2', '1', 'x'], 'autopilot_admin_id' => '7',
    'autopilot_client_choice' => '1', 'autopilot_choice_clients' => '301, 12  12', 'autopilot_terms_url' => 'https://example.com/terms'];
$s = ['autopilot_enabled' => 1, 'autopilot_draft_mode' => 1, 'autopilot_allowed_depts' => '2', 'autopilot_admin_id' => 7,
    'autopilot_limits' => json_encode(['choice' => true, 'attempts' => 5, 'cents' => 50, 'daily' => 4])];

// Without the WHMCS tables the saved departments and account stay.
$out = AutopilotSettings::fromPost($post, $s);
check(!isset($out['autopilot_allowed_depts']) && !isset($out['autopilot_blocked_depts']) && !isset($out['autopilot_admin_id']), 'no departments, no accounts: both stay as saved');

Capsule::schema()->create('tblticketdepartments', function ($t) { $t->increments('id'); $t->string('name'); $t->integer('order'); });
Capsule::table('tblticketdepartments')->insert([['id' => 1, 'name' => 'Sales &amp; <b>', 'order' => 1], ['id' => 2, 'name' => 'Support', 'order' => 2]]);
Capsule::schema()->create('tbladmins', function ($t) { $t->increments('id'); $t->string('username'); $t->string('firstname'); $t->string('lastname'); $t->integer('disabled'); });
Capsule::table('tbladmins')->insert([['id' => 7, 'username' => 'ai', 'firstname' => 'Help', 'lastname' => 'Desk', 'disabled' => 0], ['id' => 8, 'username' => 'gone', 'firstname' => '', 'lastname' => '', 'disabled' => 1]]);

$out = AutopilotSettings::fromPost($post, $s);
check($out['autopilot_enabled'] === 1 && $out['autopilot_draft_mode'] === 0, 'answer by itself');
check($out['autopilot_max_replies'] === 5 && $out['autopilot_ticket_cents'] === 50 && $out['autopilot_client_daily'] === 1, 'never above Cloud\'s maximum, never below 1: ' . json_encode($out));
check($out['autopilot_delay_min_sec'] === 600 && $out['autopilot_delay_max_sec'] === 600, 'the longest wait is not shorter than the shortest');
check($out['autopilot_allowed_depts'] === '2,1' && $out['autopilot_blocked_depts'] === '' && $out['autopilot_admin_id'] === 7 && $out['autopilot_blocked_topics'] === 'refund, legal', 'departments as the portal saves them');
check($out['autopilot_client_choice'] === 1 && $out['autopilot_choice_clients'] === '301,12' && $out['autopilot_only_first_reply'] === 1 && $out['autopilot_tag_skipped'] === 0, 'the client\'s choice');

check(AutopilotSettings::fromPost(['autopilot_mode' => 'draft'] + $post, $s)['autopilot_draft_mode'] === 1, 'drafts');
$ask = AutopilotSettings::fromPost(['autopilot_mode' => 'ask'] + $post, $s);
check($ask['autopilot_enabled'] === 0 && !isset($ask['autopilot_draft_mode']), 'only when asked: Draft Mode stays as it was, like in the portal');
check(AutopilotSettings::fromPost(['autopilot_draft_mode' => '1'], $s) === [], 'a page from before the update changes nothing');
check(!isset(AutopilotSettings::fromPost(['autopilot_admin_id' => '8'] + $post, $s)['autopilot_admin_id']), 'a disabled account is not taken');

// A wrong list or address is refused: an emptied list would mean every client.
foreach ([['autopilot_choice_clients' => 'client 301'], ['autopilot_terms_url' => 'http://example.com'], ['autopilot_terms_url' => 'javascript:alert(1)']] as $bad) {
    $said = '';
    try { AutopilotSettings::fromPost($bad + $post, $s); } catch (\InvalidArgumentException $e) { $said = $e->getMessage(); }
    check(strpos($said, 'Nothing was saved') !== false, 'refused: ' . json_encode($bad));
}

// The choice is not offered by Cloud: not shown, not saved.
$closed = ['autopilot_limits' => json_encode(['choice' => false, 'attempts' => 5, 'cents' => 50, 'daily' => 5])] + $s;
check(!isset(AutopilotSettings::fromPost($post, $closed)['autopilot_client_choice']) && strpos(AutopilotSettings::html($closed), 'Let the client choose') === false, 'not offered: not there');
$old = ['autopilot_limits' => null] + $s; // a Cloud that does not send its maximums
check(!isset(AutopilotSettings::fromPost($post, $old)['autopilot_ticket_cents']) && strpos(AutopilotSettings::html($old), 'autopilot_ticket_cents') === false, 'an older Cloud: no money limit shown');

$h = AutopilotSettings::html($s);
check(strpos($h, 'value="draft" checked') !== false && strpos($h, 'Let the client choose') !== false && strpos($h, 'The most you can set is 4.') !== false && strpos($h, 'Sales &amp; &lt;b&gt;') !== false
    && strpos($h, 'name="autopilot_allowed_depts[]" value="2" checked') !== false && strpos($h, 'name="autopilot_allowed_depts[]" value="1" checked') === false && strpos($h, '<option value="7" selected>Help Desk') !== false, 'the page shows what is saved');
check(strpos(AutopilotSettings::html(['autopilot_enabled' => 0] + $s), 'value="ask" checked') !== false && strpos(AutopilotSettings::html(['autopilot_draft_mode' => null] + $s), 'value="draft" checked') !== false, 'no Draft Mode value counts as drafts');
// Everything the page shows can be saved, and the other way round.
preg_match_all('/name="(autopilot_\w+)(?:\[\])?"/', $h, $m);
$shown = array_diff(array_unique($m[1]), ['autopilot_mode']);
$saved = array_diff(array_keys($out), ['autopilot_enabled', 'autopilot_draft_mode']);
sort($shown); sort($saved);
check($shown === $saved, 'shown and saved are the same settings: ' . json_encode([array_diff($shown, $saved), array_diff($saved, $shown)]));
echo "PASS: the Autopilot settings in WHMCS\n";
