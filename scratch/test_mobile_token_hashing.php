<?php
/**
 * Offline regression: staff-app tokens are stored hashed (6.8.6). New sign-ins and QR pairings store
 * only sha256(token) in token_hash; a phone paired before 6.8.6 keeps working and its row is upgraded
 * on its next call; revoked, expired and placeholder values never sign in. Real SchemaManager and
 * MobileApiService on in-memory SQLite through illuminate/database (as test_incident_center.php).
 *
 *   php scratch/test_mobile_token_hashing.php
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

    $root = dirname(__DIR__);
    foreach (['SchemaManager', 'ChatService', 'MobileApiService'] as $file) { // ChatService: the sign-in limit (6.8.9)
        $src = preg_replace('/^\s*require_once [^\n]*\n/m', '', file_get_contents($root . "/lib/{$file}.php"));
        eval('?>' . $src);
    }

    use SahdevCloud\Lib\MobileApiService as M;
    use SahdevCloud\Lib\SchemaManager;
    use WHMCS\Database\Capsule;

    $failures = 0;
    $passes = 0;
    function check($cond, string $label): void
    {
        global $failures, $passes;
        if ($cond) { $passes++; echo "  [PASS] {$label}\n"; } else { $failures++; echo "  [FAIL] {$label}\n"; }
    }
    function tokenRow(int $id) { return Capsule::table('tblsahdevcli_mobile_tokens')->where('id', $id)->first(); }
    /** True when no column of any token row holds $raw. */
    function rawNowhere(string $raw): bool
    {
        foreach (Capsule::table('tblsahdevcli_mobile_tokens')->get() as $r) {
            foreach ((array) $r as $v) { if ((string) $v === $raw) { return false; } }
        }
        return true;
    }

    $s = Capsule::schema();
    $s->create('tbladmins', function ($t) { $t->increments('id'); $t->string('username'); $t->string('password'); $t->string('firstname'); $t->string('lastname'); $t->string('email'); $t->integer('disabled')->default(0); });
    $s->create('tblconfiguration', function ($t) { $t->string('setting'); $t->text('value')->nullable(); });
    Capsule::table('tbladmins')->insert(['username' => 'aarav', 'password' => password_hash('pw', PASSWORD_DEFAULT), 'firstname' => 'Aarav', 'lastname' => 'S', 'email' => 'a@example.test']);
    Capsule::table('tblconfiguration')->insert(['setting' => 'SystemURL', 'value' => 'https://whmcs.example.test/']);

    // The table as installs before 6.8.6 have it (SchemaManager's old create), with three phones paired then.
    $s->create('tblsahdevcli_mobile_tokens', function ($t) {
        $t->increments('id'); $t->integer('admin_id')->unsigned()->index(); $t->string('token', 128)->unique();
        $t->string('qr_pairing_code', 64)->nullable()->index(); $t->timestamp('qr_expires_at')->nullable();
        $t->string('device_name', 128)->nullable(); $t->string('device_id', 128)->nullable(); $t->string('last_ip', 64)->nullable();
        $t->timestamp('last_active_at')->nullable(); $t->timestamp('expires_at')->nullable(); $t->boolean('is_revoked')->default(0)->index(); $t->timestamps();
    });
    $legacy = 'sdvm_' . str_repeat('a1', 30);
    $legacyRevoked = 'sdvm_' . str_repeat('b2', 30);
    $legacyExpired = 'sdvm_' . str_repeat('c3', 30);
    $legacyLogout = 'sdvm_' . str_repeat('d4', 30);
    $legacyId = Capsule::table('tblsahdevcli_mobile_tokens')->insertGetId(['admin_id' => 1, 'token' => $legacy, 'device_name' => 'Old phone']);
    $revokedId = Capsule::table('tblsahdevcli_mobile_tokens')->insertGetId(['admin_id' => 1, 'token' => $legacyRevoked, 'device_name' => 'Lost phone', 'is_revoked' => 1]);
    $expiredId = Capsule::table('tblsahdevcli_mobile_tokens')->insertGetId(['admin_id' => 1, 'token' => $legacyExpired, 'device_name' => 'Expired', 'expires_at' => date('Y-m-d H:i:s', time() - 60)]);
    $logoutId = Capsule::table('tblsahdevcli_mobile_tokens')->insertGetId(['admin_id' => 1, 'token' => $legacyLogout, 'device_name' => 'Logs out']);

    echo "[1/5] Schema: the column is added to an existing table, once...\n";
    SchemaManager::ensureMobileTokensTable();
    SchemaManager::ensureMobileTokensTable();
    check($s->hasColumn('tblsahdevcli_mobile_tokens', 'token_hash'), 'token_hash added to the pre-6.8.6 table (second run is a no-op)');
    check(tokenRow($legacyId)->token === $legacy && tokenRow($legacyId)->token_hash === null, 'existing rows untouched by the schema step');

    echo "\n[2/5] New sign-in stores only the hash...\n";
    $login = M::authenticate('aarav', 'pw', 'Pixel');
    $token = $login['token'] ?? '';
    $row = Capsule::table('tblsahdevcli_mobile_tokens')->where('device_name', 'Pixel')->first();
    check($login['status'] === 'success' && strpos($token, 'sdvm_') === 0, 'login returns an sdvm_ token to the phone');
    check($row && $row->token_hash === hash('sha256', $token) && strpos($row->token, 'hashed_') === 0, 'row holds sha256(token) and a hashed_ placeholder');
    check(rawNowhere($token), 'the raw token is stored nowhere');
    $admin = M::validateToken($token);
    check($admin && (int) $admin->id === 1 && (int) $admin->mobile_token_id === (int) $row->id, 'the token signs in by its hash');
    check(M::validateToken($row->token) === null, 'the placeholder never signs in');
    check(M::validateToken($row->token_hash) === null, 'the stored hash never signs in');
    Capsule::table('tblsahdevcli_mobile_tokens')->where('id', $row->id)->update(['expires_at' => date('Y-m-d H:i:s', time() - 60)]);
    check(M::validateToken($token) === null, 'an expired hashed token is refused');
    Capsule::table('tblsahdevcli_mobile_tokens')->where('id', $row->id)->update(['expires_at' => null]);
    M::revokeToken($token);
    check(M::validateToken($token) === null && (int) tokenRow($row->id)->is_revoked === 1, 'logout revokes it by its hash');

    echo "\n[3/5] QR pairing stores only the hash...\n";
    $qr = M::generateQrPairingToken(1);
    $pending = tokenRow($qr['token_id']);
    check(strpos($pending->token, 'temp_') === 0 && $pending->token_hash === null, 'a pending QR row keeps its temp_ marker and no hash');
    check(M::validateToken($pending->token) === null, 'the pending temp_ value never signs in');
    check(M::checkQrStatus($qr['token_id'], 1)['status'] === 'pending', 'QR status: pending');
    $paired = M::verifyQrPairingToken($qr['pairing_code'], 'Galaxy');
    $pairedRow = tokenRow($qr['token_id']);
    check($paired['status'] === 'success' && $pairedRow->token_hash === hash('sha256', $paired['token']) && rawNowhere($paired['token']), 'the paired row holds only sha256(token)');
    check(M::checkQrStatus($qr['token_id'], 1)['status'] === 'paired', 'QR status: paired (the desktop console sees it)');
    check(M::validateToken($paired['token']) && in_array('Galaxy', array_column(M::getPairedDevices(1), 'device_name'), true), 'the paired phone signs in and is listed under paired devices');

    echo "\n[4/5] A phone paired before 6.8.6 keeps working and is upgraded...\n";
    $admin = M::validateToken($legacy);
    $up = tokenRow($legacyId);
    check($admin && (int) $admin->mobile_token_id === $legacyId, 'the old raw token still signs in (no re-pairing)');
    check($up->token_hash === hash('sha256', $legacy) && strpos($up->token, 'hashed_') === 0 && rawNowhere($legacy), 'its row is upgraded: hash stored, raw value gone');
    check(M::validateToken($legacy) && (int) M::validateToken($legacy)->mobile_token_id === $legacyId, 'the next call signs in by the hash');
    check(M::validateToken($legacyRevoked) === null && (int) tokenRow($revokedId)->is_revoked === 1, 'a revoked old token is refused');
    check(M::validateToken($legacyExpired) === null, 'an expired old token is refused');
    M::revokeToken($legacyLogout);
    $out = tokenRow($logoutId);
    check((int) $out->is_revoked === 1 && $out->token_hash === hash('sha256', $legacyLogout) && rawNowhere($legacyLogout), 'logout of an old token revokes it and removes the raw value');
    check(M::validateToken($legacyLogout) === null, 'the logged-out old token is refused');

    echo "\n[5/5] Paired-device counts still skip pending QR rows...\n";
    $count = Capsule::table('tblsahdevcli_mobile_tokens')->where('token', 'not like', 'temp_%')->where('is_revoked', 0)->count();
    check($count === 3, 'ajax.php paired count (token not like temp_%) sees the 3 unrevoked phones, not the pending QR row: ' . $count);

    echo "\n" . ($failures === 0 ? "PASS: all {$passes} checks\n" : "FAIL: {$failures} of " . ($passes + $failures) . " checks\n");
    exit($failures === 0 ? 0 : 1);
}
