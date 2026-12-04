<?php
/**
 * Offline regression: "Away" in the staff app (MobilePresence). Away for a set time, until back, or
 * back now; the state the app reads; the limits; and the admins all-staff phone alerts skip
 * (FirebasePushService::sendToAllStaff filters them). Real SQL on in-memory SQLite through
 * illuminate/database (as test_incident_center.php).
 *
 *   php scratch/test_mobile_presence.php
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

    require dirname(__DIR__) . '/lib/MobilePresence.php';

    use SahdevCloud\Lib\MobilePresence as P;
    use WHMCS\Database\Capsule;

    $failures = 0;
    $passes = 0;
    function check($cond, string $label): void
    {
        global $failures, $passes;
        if ($cond) { $passes++; echo "  [PASS] {$label}\n"; } else { $failures++; echo "  [FAIL] {$label}\n"; }
    }

    // The presence table as SchemaManager::ensureAdminPresenceTable leaves it (with the 6.7.1 column).
    Capsule::schema()->create('tblsahdevcli_admin_presence', function ($t) {
        $t->increments('id'); $t->integer('admin_id')->unique(); $t->string('admin_name')->nullable(); $t->timestamp('last_seen_at')->nullable();
        $t->boolean('is_online')->default(1); $t->integer('active_session_id')->default(0); $t->timestamps(); $t->dateTime('app_away_until')->nullable();
    });
    // Admin 1 is online in the WHMCS Live Console; the app's away must not change that.
    Capsule::table('tblsahdevcli_admin_presence')->insert(['admin_id' => 1, 'admin_name' => 'Aarav', 'is_online' => 1, 'last_seen_at' => date('Y-m-d H:i:s')]);

    echo "[1/3] Away for a time, until back, and back...\n";
    $r = P::handle(1, ['away_minutes' => '60'], 'POST');
    $until = strtotime($r['away_until']);
    check($r['away'] === true && $r['indefinite'] === false && abs($until - (time() + 3600)) < 5, 'away for an hour: away_until about an hour from now');
    check((int) Capsule::table('tblsahdevcli_admin_presence')->where('admin_id', 1)->value('is_online') === 1, 'the Live Console presence is left alone');
    $r = P::handle(2, ['away_minutes' => '-1'], 'POST');
    check($r['away'] === true && $r['indefinite'] === true && Capsule::table('tblsahdevcli_admin_presence')->where('admin_id', 2)->exists(), 'until back: a new row for an admin who never used the Live Console');
    check(P::awayAdminIds() === [1, 2], 'both admins are skipped by all-staff alerts');
    $r = P::handle(1, ['away_minutes' => '0'], 'POST');
    check($r['away'] === false && $r['away_until'] === null && P::awayAdminIds() === [2], 'back now: alerts reach admin 1 again');

    echo "\n[2/3] A timed away ends on its own...\n";
    Capsule::table('tblsahdevcli_admin_presence')->where('admin_id', 1)->update(['app_away_until' => date('Y-m-d H:i:s', time() - 60)]);
    check(P::state(1)['away'] === false && P::awayAdminIds() === [2], 'an away time in the past counts as back');

    echo "\n[3/3] Limits and reads...\n";
    check((P::handle(1, ['away_minutes' => '20000'], 'POST')['error_code'] ?? '') === 'invalid', 'longer than a week is refused');
    check((P::handle(1, ['away_minutes' => '-5'], 'POST')['error_code'] ?? '') === 'invalid', 'a negative time other than -1 is refused');
    check(P::handle(2, ['away_minutes' => '0'], 'GET')['away'] === true, 'a GET only reads (no change)');

    echo "\n" . ($failures === 0 ? "PASS: all {$passes} checks\n" : "FAIL: {$failures} of " . ($passes + $failures) . " checks\n");
    exit($failures === 0 ? 0 : 1);
}
