<?php
/**
 * Offline regression for the v6 push route (FirebasePushService::cloudRelay / sendViaCloud):
 * custom gateway first, then the install's own Firebase account, then (Cloud mode, push on) the
 * Sahdev Cloud relay; and one failed relay call per request stops the per-device retries.
 *
 *   php scratch/test_fcm_cloud_relay.php
 */
namespace WHMCS\Database {
    class Capsule
    {
        public static $settings = [];
        public static function table($name)
        {
            return new class ($name) {
                private $t;
                public function __construct($t) { $this->t = $t; }
                public function first() { return $this->t === 'tblsahdevcli_settings' ? (object) Capsule::$settings : null; }
            };
        }
        public static function schema() { throw new \RuntimeException('no schema in this fixture'); }
    }
}

namespace {
    if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
    define('WHMCS', true);
    function encrypt($s) { return 'enc:' . base64_encode($s); }
    function decrypt($s) { return base64_decode(substr((string) $s, 4)); }
    function expect($cond, $msg) { if (!$cond) { fwrite(STDERR, "FAIL: {$msg}\n"); exit(1); } }

    require __DIR__ . '/../autoload.php';
    require_once __DIR__ . '/../lib/FirebasePushService.php';

    use SahdevCloud\Lib\Cloud\CloudClient;
    use SahdevCloud\Lib\Cloud\CloudProvider;
    use SahdevCloud\Lib\FirebasePushService as Push;
    use WHMCS\Database\Capsule;

    $GLOBALS['CONFIG']['SystemURL'] = 'https://billing.acme.test';
    $cloudRow = ['processing_mode' => 'cloud', 'cloud_base_url' => 'https://cloud.test', 'cloud_key_id' => 'sk_x',
        'cloud_key_secret_encrypted' => encrypt('secret'), 'cloud_instance_id' => 'whmcs-1', 'cloud_last_heartbeat' => date('Y-m-d H:i:s')];
    $own = ['project_id' => 'p', 'client_email' => 'e@p.iam.test', 'private_key' => 'k'];
    $on = ['enabled' => true, 'gateway_url' => '', 'project_id' => '', 'client_email' => '', 'private_key' => ''];

    Capsule::$settings = $cloudRow;
    expect(Push::cloudRelay($on) instanceof CloudProvider, 'Cloud mode, push on, no own account: the Cloud relay');
    expect(Push::cloudRelay(['gateway_url' => 'https://gw.test/push'] + $on) === null, 'a custom gateway URL wins');
    expect(Push::cloudRelay($own + $on) === null, 'the install\'s own Firebase account wins');
    expect(Push::cloudRelay(['enabled' => false] + $on) === null, 'push off: no relay (and no redirect to the Cloud app)');
    Capsule::$settings = ['cloud_key_id' => ''] + $cloudRow;
    expect(Push::cloudRelay($on) === null, 'not connected to Cloud: no relay');

    // Cloud unreachable: the first device fails, the rest of the request skips the relay.
    $calls = 0;
    $down = function () use (&$calls) { $calls++; return [0, '', 'Connection timed out']; };
    $cloud = new CloudProvider(new CloudClient('https://cloud.test', 'sk_x', 'secret', 'billing.acme.test', 'whmcs-1', [], $down), []);
    $send = new \ReflectionMethod(Push::class, 'sendViaCloud');
    $send->setAccessible(true);
    $first = $send->invoke(null, $cloud, 'tok-1', 't', 'b', [], 'sahdev_messages_channel', 'high');
    $second = $send->invoke(null, $cloud, 'tok-2', 't', 'b', [], 'sahdev_messages_channel', 'high');
    expect($first['success'] === false && $calls === 2, 'first device: one call plus the client retry, then a failure');
    expect($second['success'] === false && strpos($second['error'], 'Skipped') === 0 && $calls === 2, 'later devices in the same request do not call Cloud again');

    echo "PASS: FCM push route (gateway, own account, Cloud relay, push off, not connected) and the per-request relay failure stop\n";
}
