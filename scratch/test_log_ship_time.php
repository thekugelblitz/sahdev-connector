<?php
/**
 * Offline check: the times of log rows sent to Sahdev Cloud carry this WHMCS's time zone.
 * A plain "2026-12-24 15:30:00" was read as UTC there, so a WHMCS on India time showed every log 5.5 hours late.
 *
 *   php scratch/test_log_ship_time.php
 */
namespace WHMCS\Database {
    class Capsule
    {
        public static function __callStatic($n, $a) { throw new \RuntimeException('no database in this test'); }
    }
}

namespace {
    define('WHMCS', true);
    require dirname(__DIR__) . '/lib/Cloud/CloudLogShipper.php';

    use SahdevCloud\Lib\Cloud\CloudLogShipper;

    $fails = 0;
    $check = function ($ok, $what) use (&$fails) {
        echo ($ok ? 'ok   ' : 'FAIL ') . $what . "\n";
        $fails += $ok ? 0 : 1;
    };
    $was = date_default_timezone_get();
    $sources = CloudLogShipper::sources();
    $row = function ($source, array $r) use ($sources) { return $sources[$source][1]((object) $r); };

    date_default_timezone_set('Asia/Kolkata');
    $sent = $row('autopilot', ['id' => 1, 'ticket_id' => 5, 'ai_decision' => 'replied', 'created_at' => '2026-12-24 15:30:00'])['occurred_at'];
    $check($sent === '2026-12-24T15:30:00+05:30' && gmdate('Y-m-d H:i', strtotime($sent)) === '2026-12-24 10:00', 'a WHMCS on India time sends its zone: ' . $sent);

    $j = $row('copilot', ['id' => 2, 'status' => 'rolled_back', 'action_key' => 'x', 'created_at' => '2026-12-24 15:00:00', 'executed_at' => '2026-12-24 15:01:00', 'rolled_back_at' => '2026-12-24 15:02:00']);
    $check($j['occurred_at'] === '2026-12-24T15:01:00+05:30' && $j['context']['rolled_back_at'] === '2026-12-24T15:02:00+05:30', 'the Copilot journal times too: ' . json_encode([$j['occurred_at'], $j['context']['rolled_back_at']]));

    date_default_timezone_set('America/New_York');
    $summer = $row('module', ['id' => 3, 'level' => 'info', 'source' => 's', 'created_at' => '2026-07-01 12:00:00'])['occurred_at'];
    $winter = $row('module', ['id' => 4, 'level' => 'info', 'source' => 's', 'created_at' => '2026-12-01 12:00:00'])['occurred_at'];
    $check($summer === '2026-07-01T12:00:00-04:00' && $winter === '2026-12-01T12:00:00-05:00', 'summer and winter time each get their own offset: ' . $summer . ' ' . $winter);

    date_default_timezone_set('UTC');
    $check($row('module', ['id' => 5, 'created_at' => '2026-12-24 10:00:00'])['occurred_at'] === '2026-12-24T10:00:00+00:00', 'a WHMCS on UTC sends the same moment as before');
    $check($row('module', ['id' => 6, 'created_at' => null])['occurred_at'] === null, 'no time stays no time');
    $check($row('module', ['id' => 7, 'created_at' => '0000-00-00 00:00:00'])['occurred_at'] === '0000-00-00 00:00:00', 'an empty database time is passed on as it is');

    date_default_timezone_set($was);
    echo $fails ? "FAIL: {$fails} check(s)\n" : "PASS: log times carry the zone\n";
    exit($fails ? 1 : 0);
}
