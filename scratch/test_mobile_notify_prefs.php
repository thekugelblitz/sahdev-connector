<?php
/**
 * Offline regression: the staff app's notification choices (MobileNotifyPrefs, 6.9.2). The schema
 * step adds prefs_json; a phone stores its choices; the admin's departments come back; and route()
 * decides per phone whether a push goes out and on which channel (its chosen sound). Real SQL on
 * in-memory SQLite through illuminate/database (as test_mobile_presence.php).
 *
 *   php scratch/test_mobile_notify_prefs.php
 */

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
}

namespace SahdevCloud\Lib {
    // Only the table this test needs, as SchemaManager::ensureMobileFcmTokensTable builds it (the real
    // method is checked for the 6.9.2 column by text below; the whole class needs WHMCS).
    class SchemaManager
    {
        public static function ensureMobileFcmTokensTable(): void
        {
            $s = \WHMCS\Database\Capsule::schema();
            if (!$s->hasTable('tblsahdevcli_mobile_fcm_tokens')) {
                $s->create('tblsahdevcli_mobile_fcm_tokens', function ($t) {
                    $t->increments('id'); $t->integer('admin_id'); $t->string('fcm_token', 512)->unique(); $t->string('device_name')->nullable();
                    $t->string('device_id')->nullable(); $t->string('platform')->default('android'); $t->string('app_version')->nullable();
                    $t->timestamp('last_seen_at')->nullable(); $t->boolean('is_active')->default(1); $t->timestamps();
                });
            }
            if (!$s->hasColumn('tblsahdevcli_mobile_fcm_tokens', 'prefs_json')) {
                $s->table('tblsahdevcli_mobile_fcm_tokens', function ($t) { $t->text('prefs_json')->nullable(); });
            }
        }
    }
}

namespace {
    require dirname(__DIR__) . '/lib/MobileNotifyPrefs.php';

    use SahdevCloud\Lib\MobileNotifyPrefs as N;
    use WHMCS\Database\Capsule;

    $failures = 0;
    $passes = 0;
    function check($cond, string $label): void
    {
        global $failures, $passes;
        if ($cond) { $passes++; echo "  [PASS] {$label}\n"; } else { $failures++; echo "  [FAIL] {$label}\n"; }
    }

    Capsule::schema()->create('tbladmins', function ($t) { $t->increments('id'); $t->string('supportdepts')->default(''); $t->boolean('disabled')->default(0); });
    Capsule::schema()->create('tblticketdepartments', function ($t) { $t->increments('id'); $t->string('name'); });
    Capsule::table('tbladmins')->insert([['id' => 1, 'supportdepts' => '2,1'], ['id' => 2, 'supportdepts' => '']]);
    Capsule::table('tblticketdepartments')->insert([['id' => 1, 'name' => 'Sales'], ['id' => 2, 'name' => 'Billing &amp; Accounts'], ['id' => 3, 'name' => 'Abuse']]);
    \SahdevCloud\Lib\SchemaManager::ensureMobileFcmTokensTable();
    Capsule::table('tblsahdevcli_mobile_fcm_tokens')->insert([
        ['admin_id' => 1, 'fcm_token' => 'tok-phone-a', 'device_id' => 'dev-a'],
        ['admin_id' => 1, 'fcm_token' => 'tok-phone-b', 'device_id' => 'dev-b'],
        ['admin_id' => 2, 'fcm_token' => 'tok-other', 'device_id' => 'dev-a'],
    ]);

    echo "[1/5] Schema...\n";
    $schema = file_get_contents(dirname(__DIR__) . '/lib/SchemaManager.php');
    check(strpos($schema, "hasColumn('tblsahdevcli_mobile_fcm_tokens', 'prefs_json')") !== false, 'SchemaManager adds prefs_json to the push token table, guarded');

    echo "\n[2/5] A phone stores its choices...\n";
    $prefs = ['summons' => true, 'visitors' => false, 'ticket_replies' => 'false', 'departments_off' => ['2', 'x', 0],
        'channels' => ['ticket' => 'sahdev_ticket_s_glass', 'chat' => 'evil channel', 'bogus' => 'sahdev_x']];
    $r = N::handle(1, ['prefs' => json_encode($prefs), 'device_id' => 'dev-a'], 'POST');
    check($r['status'] === 'success' && $r['saved'] === 1, 'POST stores on this admin\'s row for the phone only (not another admin on the same device id)');
    $stored = json_decode(Capsule::table('tblsahdevcli_mobile_fcm_tokens')->where('fcm_token', 'tok-phone-a')->value('prefs_json'), true);
    check($stored['visitors'] === false && $stored['ticket_replies'] === false && $stored['summons'] === true, 'kinds are kept as booleans ("false" too)');
    check($stored['departments_off'] === [2], 'department ids are kept, junk dropped');
    check($stored['channels'] === ['ticket' => 'sahdev_ticket_s_glass'], 'only channel ids of the app\'s own form, for known categories');
    // As WHMCS's input filter hands the app's form field over: every " as &quot; (6.9.7).
    $enc = N::handle(1, ['prefs' => htmlspecialchars(json_encode($prefs), ENT_QUOTES), 'device_id' => 'dev-b'], 'POST');
    $encoded = json_decode((string) Capsule::table('tblsahdevcli_mobile_fcm_tokens')->where('fcm_token', 'tok-phone-b')->value('prefs_json'), true);
    check($enc['status'] === 'success' && $enc['saved'] === 1 && $encoded === $stored, 'choices HTML-encoded by WHMCS are read and stored');
    check(Capsule::table('tblsahdevcli_mobile_fcm_tokens')->where('fcm_token', 'tok-other')->value('prefs_json') === null, 'the other admin\'s row is untouched');
    check(($r['departments'] ?? null) === [['id' => 2, 'name' => 'Billing & Accounts'], ['id' => 1, 'name' => 'Sales']], 'the admin\'s own departments come back, decoded and sorted');
    check(N::handle(2, [], 'GET')['departments'] === [], 'an admin with no departments gets none');
    check((N::handle(1, ['prefs' => 'not json', 'device_id' => 'dev-a'], 'POST')['error_code'] ?? '') === 'invalid', 'unreadable choices are refused');
    check(N::handle(1, ['prefs' => '{}'], 'POST')['saved'] === 0, 'no token and no device id: nothing is stored');

    echo "\n[3/5] Which kind of alert a push is...\n";
    check(N::kind(['event_type' => 'summon']) === 'summons' && N::kind(['event_type' => 'new_visitor']) === 'visitors', 'summons and visitors');
    check(N::kind(['event_type' => 'ticket', 'action_type' => 'reply']) === 'ticket_replies' && N::kind(['event_type' => 'ticket', 'action_type' => 'opened']) === 'new_tickets', 'ticket replies and new tickets');
    check(N::kind(['event_type' => 'incident']) === 'incidents' && N::kind(['event_type' => 'system_alert']) === 'system' && N::kind(['event_type' => 'other']) === '', 'incidents, system, unknown');

    echo "\n[4/5] Routing per phone...\n";
    $json = json_encode($stored);
    check(N::route(null, ['event_type' => 'new_visitor'], 'sahdev_messages_channel') === 'sahdev_messages_channel', 'a phone without choices gets every alert on the fixed channel, as before');
    check(N::route($json, ['event_type' => 'new_visitor'], 'sahdev_messages_channel') === null, 'a turned-off kind is not sent');
    check(N::route($json, ['event_type' => 'ticket', 'action_type' => 'reply', 'department_id' => '1'], 'sahdev_tickets_channel') === null, 'ticket replies off: not sent');
    check(N::route($json, ['event_type' => 'ticket', 'action_type' => 'opened', 'department_id' => '2'], 'sahdev_tickets_channel') === null, 'a turned-off department is not sent');
    check(N::route($json, ['event_type' => 'ticket', 'action_type' => 'opened', 'department_id' => '1'], 'sahdev_tickets_channel') === 'sahdev_ticket_s_glass', 'a wanted ticket goes on the phone\'s own channel (its sound)');
    check(N::route($json, ['event_type' => 'summon'], 'sahdev_summon_channel') === 'sahdev_summon_channel', 'no own channel for a category: the fixed one');
    check(N::route('{"chat_messages":true,"channels":{"chat":"bad id!"}}', ['event_type' => 'chat_message'], 'sahdev_messages_channel') === 'sahdev_messages_channel', 'a malformed stored channel id falls back to the fixed one');

    $push = file_get_contents(dirname(__DIR__) . '/lib/FirebasePushService.php');
    check(substr_count($push, 'self::deliver(self::tokenRows(') === 2 && strpos($push, 'MobileNotifyPrefs::route(') !== false, 'sendToAdmin and sendToAllStaff both deliver through route()');
    check(strpos($push, "'department_id' => (string) (\$departmentId ?: '')") !== false, 'ticket pushes carry their department id');

    echo "\n[5/5] Each kind of incident alert (6.9.28)...\n";
    $inc = N::clean(['incidents' => true, 'incident_kinds' => ['update' => false, 'warning' => 'false', 'opened' => true, 'bogus' => false],
        'channels' => ['system' => 'sahdev_system_s_aurora', 'incident_opened' => 'sahdev_inc_opened_s_siren', 'incident_help' => 'bad id!', 'incident_bogus' => 'sahdev_x']]);
    check($inc['incident_kinds'] === ['update' => false, 'warning' => false, 'opened' => true], 'incident kinds are kept as booleans, unknown kinds dropped');
    check($inc['channels'] === ['system' => 'sahdev_system_s_aurora', 'incident_opened' => 'sahdev_inc_opened_s_siren'], 'incident channels of known kinds and the app\'s own form are kept');
    check(!array_key_exists('incident_kinds', N::clean(['incidents' => true])), 'an app before 2.2.9 sends no incident kinds, and none are stored');
    $j = json_encode($inc);
    check(N::route($j, ['event_type' => 'incident', 'kind' => 'update'], 'sahdev_system_channel') === null, 'a turned-off kind of incident alert is not sent');
    check(N::route($j, ['event_type' => 'incident', 'kind' => 'warning'], 'sahdev_system_channel') === null, 'server warnings off ("false"): not sent');
    check(N::route($j, ['event_type' => 'incident', 'kind' => 'opened'], 'sahdev_system_channel') === 'sahdev_inc_opened_s_siren', 'a new incident goes on its own channel (its own sound)');
    check(N::route($j, ['event_type' => 'incident', 'kind' => 'recovered'], 'sahdev_system_channel') === 'sahdev_system_s_aurora', 'a kind without its own channel uses the phone\'s system channel, as before');
    check(N::route($j, ['event_type' => 'incident', 'kind' => 'help'], 'sahdev_system_channel') === 'sahdev_system_s_aurora', 'a malformed incident channel falls back');
    check(N::route($j, ['event_type' => 'system_alert', 'kind' => 'opened'], 'sahdev_system_channel') === 'sahdev_system_s_aurora', 'only incident pushes use the incident channels');
    check(N::route(json_encode(['incidents' => false, 'incident_kinds' => ['opened' => true]]), ['event_type' => 'incident', 'kind' => 'opened'], 'sahdev_system_channel') === null, 'incidents off still stops every kind');
    check(N::route(json_encode(['incidents' => true]), ['event_type' => 'incident', 'kind' => 'update'], 'sahdev_system_channel') === 'sahdev_system_channel', 'an older app\'s choices: every incident alert, on the fixed channel');
    check(N::tag(['incident_id' => '7', 'alert_id' => '90']) === 'incident_7' && N::tag(['incident_id' => '', 'alert_id' => '90']) === 'alert_90', 'an incident alert is tagged by its incident, a server warning by its alert (the app looks for it)');
    check(N::tag(['ticket_id' => '5']) === 'ticket_5' && N::tag(['session_id' => '3']) === 'session_3' && N::tag([]) === 'sahdev_alert', 'tickets, chats and the rest keep their tags');
    check(strpos($push, "'tag'                     => MobileNotifyPrefs::tag(\$stringData)") !== false, 'the push carries that tag');

    echo "\n" . ($failures === 0 ? "PASS: all {$passes} checks\n" : "FAIL: {$failures} of " . ($passes + $failures) . " checks\n");
    exit($failures === 0 ? 0 : 1);
}
