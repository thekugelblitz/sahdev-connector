<?php
/**
 * Signs build/release/release.json for the Update button (lib/Cloud/ConnectorUpdater.php). Prints
 * base64url(JSON {version, sha256, size, min_php}) . '.' . base64url(Ed25519 signature), the format of the license token.
 *
 *   SAHDEV_RELEASE_SIGNING_KEY=<base64 secret key> php scripts/sign_release.php > build/release/release-manifest.txt
 *
 * Refuses when the key is missing or does not match ConnectorUpdater::RELEASE_KEY, so a release that the
 * installs cannot verify is never published. The key comes from scripts/new-release-signing-key.ps1.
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
    fwrite(STDERR, "The signing key does not match ConnectorUpdater::RELEASE_KEY; installs could not verify this release.\n");
    exit(1);
}
$release = json_decode((string) file_get_contents("{$root}/build/release/release.json"), true);
if (!is_array($release) || empty($release['version']) || empty($release['sha256'])) {
    fwrite(STDERR, "build/release/release.json is missing; run scripts/package_release.php first.\n");
    exit(1);
}
$b64u = function ($s) {
    return rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
};
$payload = $b64u(json_encode(['version' => $release['version'], 'sha256' => $release['sha256'], 'size' => (int) $release['size'], 'min_php' => '7.4']));
echo $payload . '.' . $b64u(sodium_crypto_sign_detached($payload, $secret)) . "\n";
