<?php
/**
 * Signs the root helper's files (server-helper/) for the release, so a server can check an update itself (6.9.43).
 * Prints base64url(JSON {kind: "helper", version, files: {name: sha256}}) . '.' . base64url(Ed25519 signature), the
 * format of release-manifest.txt. The release job writes it to server-helper/helper-manifest.txt before packaging:
 *
 *   SAHDEV_RELEASE_SIGNING_KEY=<base64 secret key> php scripts/sign_helper.php > server-helper/helper-manifest.txt
 *
 * The helper's UPDATE action installs only files named in such a manifest, signed with the release key it carries,
 * and only a newer version. Refuses when the key is missing or not the release key, or when the three version
 * numbers (Helper, SahdevHelper.pm, AccountHelper::VERSION) differ.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

$root = dirname(__DIR__);
$secret = base64_decode((string) getenv('SAHDEV_RELEASE_SIGNING_KEY'), true);
if ($secret === false || strlen($secret) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
    fwrite(STDERR, "SAHDEV_RELEASE_SIGNING_KEY is missing or not a base64 Ed25519 secret key.\n");
    exit(1);
}
preg_match("/const RELEASE_KEY = '([^']*)'/", (string) file_get_contents("{$root}/lib/Cloud/ConnectorUpdater.php"), $m);
if (base64_encode(sodium_crypto_sign_publickey_from_secretkey($secret)) !== ($m[1] ?? '')) {
    fwrite(STDERR, "The signing key does not match ConnectorUpdater::RELEASE_KEY; servers could not verify this helper.\n");
    exit(1);
}
$dir = "{$root}/server-helper";
$version = static function (string $file, string $pattern): string {
    return preg_match($pattern, (string) @file_get_contents($file), $v) ? $v[1] : '';
};
$helper = $version("{$dir}/Helper", "/^our \\\$VERSION = '([0-9.]+)';/m");
$uapi = $version("{$dir}/SahdevHelper.pm", "/^our \\\$VERSION = '([0-9.]+)';/m");
$connector = $version("{$root}/lib/AccountHelper.php", "/const VERSION = '([0-9.]+)';/");
if ($helper === '' || $helper !== $uapi || $helper !== $connector) {
    fwrite(STDERR, "The helper versions differ: Helper {$helper}, SahdevHelper.pm {$uapi}, AccountHelper::VERSION {$connector}.\n");
    exit(1);
}
$files = [];
foreach (['Helper', 'Helper.conf', 'SahdevHelper.pm'] as $name) {
    $bytes = (string) @file_get_contents("{$dir}/{$name}");
    if ($bytes === '' || strpos($bytes, "\r") !== false) {
        fwrite(STDERR, "server-helper/{$name} is missing or has Windows line ends.\n");
        exit(1);
    }
    $files[$name] = hash('sha256', $bytes);
}
$b64u = function ($s) {
    return rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
};
$payload = $b64u(json_encode(['kind' => 'helper', 'version' => $helper, 'files' => $files]));
echo $payload . '.' . $b64u(sodium_crypto_sign_detached($payload, $secret)) . "\n";
