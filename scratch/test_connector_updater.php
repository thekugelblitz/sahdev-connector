<?php
/**
 * Offline regression for the Update button (lib/Cloud/ConnectorUpdater.php): signed manifest, download check,
 * backup, folder swap, self-check with roll-back, Roll back, unsafe zips. No WHMCS, network or real keys.
 *
 *   php scratch/test_connector_updater.php
 */
namespace WHMCS\Database {
    class Capsule
    {
        public static $settings = [];
        public static function table($name) { return new FakeQuery($name); }
    }
    class FakeQuery
    {
        private $t;
        public function __construct($t) { $this->t = $t; }
        public function where() { return $this; }
        public function value($c) { return null; }
        public function first() { return (object) Capsule::$settings; }
        public function update(array $v) { Capsule::$settings = array_merge(Capsule::$settings, $v); return 1; }
    }
}

namespace SahdevCloud\Lib {
    class PermissionService
    {
        public static function isSuperAdmin() { return true; }
    }
}

namespace {
    define('WHMCS', true);
    $root = dirname(__DIR__);
    require $root . '/lib/Cloud/CloudErrorMapper.php';
    require $root . '/lib/Cloud/CloudClient.php';
    require $root . '/lib/Cloud/Signature.php';
    require $root . '/lib/Cloud/LicenseGuard.php';
    require $root . '/lib/Cloud/ConnectorUpdater.php';
    require $root . '/lib/Cloud/BridgePage.php';
    require $root . '/lib/Cloud/CloudSettingsPage.php';

    function generate_token($type) { return '<input type="hidden" name="token" value="t">'; }
    // The Updates card (Workspace > Sahdev Cloud), rendered as a full administrator sees it.
    function card($s) {
        $m = new ReflectionMethod('SahdevCloud\Lib\Cloud\CloudSettingsPage', 'updatesCard');
        $m->setAccessible(true);
        return $m->invoke(null, $s, function ($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); }, true);
    }

    use SahdevCloud\Lib\Cloud\CloudClient;
    use SahdevCloud\Lib\Cloud\ConnectorUpdater as U;
    use SahdevCloud\Lib\Cloud\LicenseGuard;
    use SahdevCloud\Lib\Cloud\Signature;
    use WHMCS\Database\Capsule;

    $GLOBALS['installed'] = '6.9.1';
    function sahdevcloud_config() { return ['version' => $GLOBALS['installed']]; }

    $fail = 0;
    function check($ok, $label) { global $fail; echo ($ok ? 'PASS ' : 'FAIL ') . $label . PHP_EOL; if (!$ok) $fail++; }
    function b64u($s) { return rtrim(strtr(base64_encode($s), '+/', '-_'), '='); }

    // The plain-PHP fallback (servers without sodium): RFC 8032 section 7.1 TEST 2, then a tampered message and key.
    $rfcKey = hex2bin('3d4017c3e843895a92b70aa74d1b7ebc9c982ccf2ec4968cc0cd55f12af4660c');
    $rfcSig = hex2bin('92a009a9f0d4cab8720e820b5f642540a2b27b5416503f8fb3762223ebdb69da085ac1e43e15996e458f3613d0f11d8c387b2eaeb4302aeeb00d291612bb0c00');
    check(Signature::available() && Signature::verify($rfcSig, "\x72", $rfcKey, true), 'fallback verifies the RFC 8032 test vector');
    check(!Signature::verify($rfcSig, "\x73", $rfcKey, true) && !Signature::verify($rfcSig, "\x72", strrev($rfcKey), true), 'fallback refuses a changed message or key');
    check(!Signature::verify('short', "\x72", $rfcKey, true) && !Signature::verify(str_repeat("\xff", 64), "\x72", $rfcKey, true), 'fallback refuses a malformed signature without throwing');
    // A manifest-shaped token from a public test seed (32 bytes of 0x01): public key and signature only, built here so the real path runs whatever this PHP has.
    $vectorPub = base64_encode(hex2bin('8a88e3dd7409f195fd52db2d3cba5d72ca6709bf1d94121bf3748801b40f6f5c'));
    $vectorSig = b64u(hex2bin('634a7e930f8ddf7c416eac1499225d18f452b27d2aca3b1d15017db4b513c33a24b82e321a2acd03455be76d05b16821582d59342408af218b55075e30734c08'));
    $vectorSigned = b64u(json_encode(['version' => '9.9.9', 'sha256' => str_repeat('a', 64)])) . '.' . $vectorSig;
    check((LicenseGuard::signedPayload($vectorSigned, $vectorPub)['version'] ?? '') === '9.9.9', 'signedPayload() accepts a good token (' . (function_exists('sodium_crypto_sign_verify_detached') ? 'sodium' : 'no sodium: fallback') . ')');
    check(LicenseGuard::signedPayload(b64u(json_encode(['version' => '9.9.8', 'sha256' => str_repeat('a', 64)])) . '.' . $vectorSig, $vectorPub) === null, 'signedPayload() refuses a token whose payload was changed');
    $missing = sys_get_temp_dir() . '/sahdev-missing-' . uniqid() . '/sahdevcloud';
    check(strpos((string) U::byHand($missing), class_exists('ZipArchive') ? 'PHP cannot write to' : 'no PHP zip extension') !== false, 'byHand() says why updates must be uploaded by hand');
    if (!function_exists('sodium_crypto_sign_keypair') || !class_exists('ZipArchive')) {
        // CI also runs this with sodium's functions disabled; signing and zipping the test releases below need sodium and zip.
        echo ($fail ? 'FAILED' : 'PASSED (fallback only; run with -d extension=sodium -d extension=zip for the updater checks)') . PHP_EOL;
        exit($fail ? 1 : 0);
    }

    $keys = sodium_crypto_sign_keypair();
    $fresh = sodium_crypto_sign_detached('manifest', sodium_crypto_sign_secretkey($keys));
    check(Signature::verify($fresh, 'manifest', sodium_crypto_sign_publickey($keys), true) && !Signature::verify($fresh, 'manifesT', sodium_crypto_sign_publickey($keys), true), 'fallback agrees with sodium on a fresh signature');
    define('SAHDEV_RELEASE_PUBLIC_KEY', base64_encode(sodium_crypto_sign_publickey($keys)));
    $tmp = sys_get_temp_dir() . '/sahdev-updater-' . uniqid();
    define('SAHDEV_UPDATE_BACKUP_DIR', $tmp . '/backups');
    $dir = $tmp . '/modules/addons/sahdevcloud';
    define('SAHDEV_UPDATE_MODULE_DIR', $dir);

    function sign(array $payload, $secret) { $p = b64u(json_encode($payload)); return $p . '.' . b64u(sodium_crypto_sign_detached($p, $secret)); }
    function zipOf(array $files) { global $tmp; $p = $tmp . '/build-' . uniqid() . '.zip'; $z = new ZipArchive(); $z->open($p, ZipArchive::CREATE); foreach ($files as $n => $c) { $z->addFromString($n, $c); } $z->close(); $b = file_get_contents($p); unlink($p); return $b; }
    function moduleFile($v) { return "<?php\nfunction sahdevcloud_config() { return ['version' => '{$v}']; }\n"; }
    function installOld() {
        global $dir;
        @mkdir($dir . '/.git', 0777, true);
        file_put_contents($dir . '/sahdevcloud.php', moduleFile('6.9.1'));
        file_put_contents($dir . '/hooks.php', "<?php // old\n");
        file_put_contents($dir . '/CODEBASE.md', 'internal notes');
        file_put_contents($dir . '/.git/HEAD', 'ref: refs/heads/main');
    }
    function offer($zip, $version, $secret, $sha = null) {
        Capsule::$settings = [];
        U::remember(['latest_connector' => ['version' => $version, 'published_at' => '2026-12-06T09:00:00Z', 'size' => strlen($zip), 'sha256' => hash('sha256', $zip), 'notes' => '- Update button',
            'signed_manifest' => sign(['version' => $version, 'sha256' => $sha ?: hash('sha256', $zip), 'size' => strlen($zip), 'min_php' => '7.4'], $secret)],
            'latest_app' => ['version' => '2.2.1', 'build' => 11, 'published_at' => '2026-12-06T10:00:00Z', 'size' => 9, 'sha256' => str_repeat('a', 64), 'notes' => '', 'url' => 'https://cloud.test/app/android', 'page' => 'https://cloud.test/app']]);
        return (object) Capsule::$settings;
    }
    function client($body) { return new CloudClient('https://cloud.test', 'sk_test', 'secret', 'whmcs.test', 'inst-1', [], function ($m, $url, $h, $b, $t) use ($body) { return strpos($url, '/license/download') !== false ? [200, $body, ''] : [404, '{}', '']; }); }
    function leftovers() { global $dir; return glob(dirname($dir) . '/.sahdevcloud-*'); }
    function rrm($d) { if (!is_dir($d)) return; foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($d, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) { $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname()); } rmdir($d); }

    @mkdir($tmp, 0777, true);
    installOld();
    $zip = zipOf(['modules/addons/sahdevcloud/sahdevcloud.php' => moduleFile('6.9.2'), 'modules/addons/sahdevcloud/hooks.php' => "<?php // new\n", 'INSTALL.md' => 'guide']);
    $secret = sodium_crypto_sign_secretkey($keys);
    $yes = function () { return true; };

    // The heartbeat reply is kept, and the app part reaches mobile_heartbeat.
    $s = offer($zip, '6.9.2', $secret);
    $c = U::check($s);
    check($c['available'] && $c['installed'] === '6.9.1' && $c['latest']['version'] === '6.9.2', 'check() sees 6.9.2 over the installed 6.9.1');
    $app = U::appUpdate($s);
    check($app['build'] === 11 && $app['info_url'] === 'https://cloud.test/app/android/latest.json', 'appUpdate() gives the app its version and fresh-info URL');

    // A host that cannot update itself gets the reason and a Download zip link to Cloud instead of the Update button.
    check(U::byHand() === null && !is_dir(SAHDEV_UPDATE_BACKUP_DIR), 'byHand() is null on a writable install and creates nothing');
    $html = card($s);
    check(strpos($html, 'value="update_run"') !== false && strpos($html, 'Download zip') === false, 'a host that can update gets the Update button and no Download zip link');
    rename($dir, $dir . '-away');
    $html = card($s);
    rename($dir . '-away', $dir);
    check(strpos($html, 'uploaded by hand') !== false && strpos($html, 'value="update_run"') === false
        && strpos($html, 'href="https://sahdev.app/portal/connector/download"') !== false && strpos($html, 'href="https://sahdev.app/portal/connector"') !== false,
        'a host that must upload by hand gets the reason, Download zip and Install guide links, and no Update button');

    // Refusals change nothing.
    $other = sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair());
    $r = U::update(client($zip), offer($zip, '6.9.2', $other), $dir, $yes);
    check(!$r['ok'] && strpos($r['message'], 'not signed') !== false && strpos(file_get_contents($dir . '/hooks.php'), 'old') !== false, 'a manifest signed by another key is refused');
    $r = U::update(client($zip . 'x'), offer($zip, '6.9.2', $secret), $dir, $yes);
    check(!$r['ok'] && strpos($r['message'], 'does not match') !== false, 'a download that differs from the signed sha256 is refused');
    $r = U::update(client($zip), offer($zip, '6.9.1', $secret), $dir, $yes);
    check(!$r['ok'] && strpos($r['message'], 'not newer') !== false, 'the same or an older version is refused');
    $evil = zipOf(['modules/addons/sahdevcloud/sahdevcloud.php' => moduleFile('6.9.2'), 'modules/addons/sahdevcloud/../../evil.php' => '<?php']);
    $r = U::update(client($evil), offer($evil, '6.9.2', $secret), $dir, $yes);
    check(!$r['ok'] && strpos($r['message'], 'unsafe path') !== false && !file_exists($tmp . '/modules/evil.php'), 'a zip with ../ paths is refused');
    $wrong = zipOf(['modules/addons/sahdevcloud/sahdevcloud.php' => moduleFile('6.9.3')]);
    $r = U::update(client($wrong), offer($wrong, '6.9.2', $secret), $dir, $yes);
    check(!$r['ok'] && strpos($r['message'], 'does not hold version 6.9.2') !== false, 'a package whose own version differs from the manifest is refused');
    check(leftovers() === [] && U::backups() === [], 'refusals leave no folders and no backups');

    // A failed self-check puts the old folder back.
    $r = U::update(client($zip), offer($zip, '6.9.2', $secret), $dir, function () { return false; });
    check(!$r['ok'] && strpos($r['message'], 'put back') !== false && strpos(file_get_contents($dir . '/sahdevcloud.php'), "'6.9.1'") !== false && is_file($dir . '/.git/HEAD'), 'a failed self-check restores 6.9.1');
    check(leftovers() === [], 'no .sahdevcloud-new/old folders remain after the restore');
    // The folders cannot be moved back (a lock, a permission change): the message says so and where 6.9.1 is kept.
    // Linux as a normal user only: the test takes write permission from the addons folder.
    if (DIRECTORY_SEPARATOR === '/' && function_exists('posix_geteuid') && posix_geteuid() !== 0) {
        $parent = dirname($dir);
        $r = U::update(client($zip), offer($zip, '6.9.2', $secret), $dir, function () use ($parent) { chmod($parent, 0555); return false; });
        chmod($parent, 0755);
        $kept = glob($parent . '/.sahdevcloud-old-*');
        check(!$r['ok'] && strpos($r['message'], 'was put back') === false && count($kept) === 1 && strpos($r['message'], basename($kept[0])) !== false
            && strpos(file_get_contents($kept[0] . '/sahdevcloud.php'), "'6.9.1'") !== false, 'a failed self-check that cannot move the folders back says where 6.9.1 is kept');
        rrm($dir);
        rename($kept[0], $dir); // by hand, as the message says
    }
    foreach (U::backups() as $b) { unlink($b['path']); }

    // The real update.
    $r = U::update(client($zip), offer($zip, '6.9.2', $secret), $dir, $yes);
    check($r['ok'] && strpos($r['message'], 'Updated to 6.9.2') !== false, 'update succeeds: ' . $r['message']);
    check(strpos(file_get_contents($dir . '/sahdevcloud.php'), "'6.9.2'") !== false && strpos(file_get_contents($dir . '/hooks.php'), 'new') !== false, 'the new files are in place');
    check(!is_dir($dir . '/.git') && !is_file($dir . '/CODEBASE.md') && !is_file($dir . '/INSTALL.md'), '.git, developer files and zip extras are gone from the module folder');
    check(leftovers() === [], 'the old folder was removed');
    $b = U::backups();
    $z = new ZipArchive();
    check(count($b) === 1 && $b[0]['version'] === '6.9.1' && $z->open($b[0]['path']) === true && $z->locateName('hooks.php') !== false && $z->locateName('.git/HEAD') === false, 'a backup of 6.9.1 (without .git) was kept');
    $z->close();

    // Roll back.
    $GLOBALS['installed'] = '6.9.2';
    $r = U::rollback($dir, $yes);
    check($r['ok'] && strpos(file_get_contents($dir . '/sahdevcloud.php'), "'6.9.1'") !== false && strpos(file_get_contents($dir . '/hooks.php'), 'old') !== false, 'Roll back restores 6.9.1: ' . $r['message']);

    // LicenseGuard: the shared signature check still enforces expiry for license tokens.
    $token = sign(['exp' => time() - 1], $secret);
    check(LicenseGuard::signedPayload($token, SAHDEV_RELEASE_PUBLIC_KEY) !== null && LicenseGuard::verify($token, SAHDEV_RELEASE_PUBLIC_KEY) === null, 'verify() still refuses an expired token; signedPayload() does not check expiry');

    rrm($tmp);
    echo $fail ? "{$fail} FAILED" . PHP_EOL : 'ALL PASSED' . PHP_EOL;
    exit($fail ? 1 : 0);
}
