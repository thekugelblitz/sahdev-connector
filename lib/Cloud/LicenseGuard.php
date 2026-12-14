<?php

namespace SahdevCloud\Lib\Cloud;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

use WHMCS\Database\Capsule;

/**
 * License activation, heartbeat and the signed license token (sahdev-cloud contracts/v1/README.md).
 *
 * The token is base64url(payload) "." base64url(Ed25519 signature), valid for 72 h: it carries plan,
 * features and balance, and is the grace period when Cloud is unreachable. Cloud enforces the
 * license on every request regardless; the token is what this install shows and trusts offline.
 */
class LicenseGuard
{
    /**
     * Production public key (php artisan sahdev:license-keys on Cloud), set at release packaging.
     * Staging and tests may define SAHDEV_CLOUD_PUBLIC_KEY in configuration.php instead.
     */
    // Ed25519 public key of the production Sahdev Cloud (sahdev.app). Tests override it with SAHDEV_CLOUD_PUBLIC_KEY.
    const PUBLIC_KEY = 'zOeN0CDp8ltlMufzAkQMNjKId31Z/AnCwV8oHFay1ik=';

    const REFRESH_AFTER_SECONDS = 43200; // heartbeat when the token is older than 12 h

    public static function publicKey(): string
    {
        return defined('SAHDEV_CLOUD_PUBLIC_KEY') ? (string) constant('SAHDEV_CLOUD_PUBLIC_KEY') : self::PUBLIC_KEY;
    }

    /** Payload if the signature checks out with $publicKeyB64 and it has not expired, else null. */
    public static function verify(string $token, string $publicKeyB64, ?int $now = null): ?array
    {
        $payload = self::signedPayload($token, $publicKeyB64);

        return $payload !== null && (int) ($payload['exp'] ?? 0) > ($now ?? time()) ? $payload : null;
    }

    /** Payload of base64url(JSON).base64url(Ed25519 signature) when the signature checks out, else null (no expiry check). */
    public static function signedPayload(string $token, string $publicKeyB64): ?array
    {
        if (!Signature::available() || $publicKeyB64 === '') {
            return null;
        }
        $parts = explode('.', $token, 2);
        if (count($parts) !== 2) {
            return null;
        }
        $signature = self::unb64($parts[1]);
        $key = base64_decode($publicKeyB64, true);
        if (strlen($signature) !== 64 || $key === false || strlen($key) !== 32) {
            return null;
        }
        if (!Signature::verify($signature, $parts[0], $key)) {
            return null;
        }
        $payload = json_decode(self::unb64($parts[0]), true);

        return is_array($payload) ? $payload : null;
    }

    /**
     * What the Cloud page and the header banner show.
     *
     * @return array{state:string,message:string,payload:?array}
     *   state: unconfigured | not_activated | active | expired | unverifiable
     */
    public static function status($settings, ?int $now = null): array
    {
        if (trim((string) ($settings->cloud_key_id ?? '')) === '' || trim((string) ($settings->cloud_base_url ?? '')) === '') {
            return ['state' => 'unconfigured', 'message' => 'Enter your Sahdev Cloud license key and secret.', 'payload' => null];
        }
        $token = (string) ($settings->cloud_license_token ?? '');
        if ($token === '') {
            return ['state' => 'not_activated', 'message' => 'Not activated yet.', 'payload' => null];
        }
        if (!Signature::available() || self::publicKey() === '') {
            return ['state' => 'unverifiable', 'message' => 'This server cannot verify the license token (no PHP sodium extension on 32-bit PHP, or no embedded public key). Cloud still checks the license on every request.', 'payload' => self::decodeUnverified($token)];
        }
        $payload = self::verify($token, self::publicKey(), $now);
        if ($payload === null) {
            return ['state' => 'expired', 'message' => 'The license token is expired or invalid. It renews automatically when Sahdev Cloud is reachable.', 'payload' => null];
        }
        if (($payload['key_id'] ?? '') !== (string) $settings->cloud_key_id || ($payload['instance_id'] ?? '') !== (string) ($settings->cloud_instance_id ?? '')) {
            return ['state' => 'expired', 'message' => 'The stored token belongs to another key or install. Activate again.', 'payload' => null];
        }

        return ['state' => 'active', 'message' => 'Active until ' . gmdate('Y-m-d H:i', (int) $payload['exp']) . ' UTC (renews automatically).', 'payload' => $payload];
    }

    /** license/activate (or heartbeat): store the token when it verifies, or report why not. */
    public static function activate(CloudClient $client, string $endpoint = 'activate'): array
    {
        $resp = $client->post('license/' . $endpoint, [
            'whmcs_version' => substr(self::whmcsVersion(), 0, 32),
            'connector_version' => substr(self::connectorVersion(), 0, 32),
            // Where Cloud reaches the signed live chat console endpoint (ConsoleGateway, console.php).
            'system_url' => substr(CloudClient::systemUrl(), 0, 255),
        ], $endpoint === 'heartbeat' ? 8 : 20, $endpoint !== 'heartbeat'); // a background heartbeat never holds a page long
        if ($resp['code'] !== 200 || empty($resp['json']['token'])) {
            self::store(['cloud_last_error' => substr(CloudErrorMapper::message($resp['code'], $resp['json']), 0, 500)]);

            return ['ok' => false, 'message' => CloudErrorMapper::message($resp['code'], $resp['json'])];
        }
        $token = (string) $resp['json']['token'];
        $key = self::publicKey();
        if ($key !== '' && Signature::available()) {
            $payload = self::verify($token, $key);
            if ($payload === null || ($payload['key_id'] ?? '') !== $client->keyId() || ($payload['instance_id'] ?? '') !== $client->instanceId() || ($payload['domain'] ?? '') !== $client->domain()) {
                return ['ok' => false, 'message' => 'Sahdev Cloud answered with a license token this install could not verify. Nothing was saved.'];
            }
        }
        self::store(['cloud_license_token' => $token, 'cloud_last_heartbeat' => date('Y-m-d H:i:s'), 'cloud_last_error' => null]);
        // Separate write: a missing column must never cost the license token.
        ConnectorUpdater::remember($resp['json']);

        return ['ok' => true, 'message' => $endpoint === 'activate' ? 'Activated.' : 'License refreshed.', 'license' => (array) ($resp['json']['license'] ?? [])];
    }

    public static function deactivate(CloudClient $client): array
    {
        $resp = $client->post('license/deactivate', [], 20);
        self::store(['cloud_license_token' => null]);

        return ['ok' => $resp['code'] === 200, 'message' => $resp['code'] === 200 ? 'Deactivated. AI features are off until you activate again.' : 'Deactivated locally; Sahdev Cloud could not be told: ' . CloudErrorMapper::message($resp['code'], $resp['json'])];
    }

    /** Best effort, before AI calls: keep the 72 h token fresh. Never throws. */
    public static function refreshIfStale(CloudClient $client, $settings): void
    {
        $last = strtotime((string) ($settings->cloud_last_heartbeat ?? '')) ?: 0;
        if (time() - $last < self::REFRESH_AFTER_SECONDS) {
            return;
        }
        // While Cloud is down, try at most every 10 minutes: not before every chat message and push.
        $tried = 'SahdevCloudHeartbeatTried';
        try {
            if (time() - (int) Capsule::table('tblconfiguration')->where('setting', $tried)->value('value') < 600) {
                return;
            }
            Capsule::table('tblconfiguration')->updateOrInsert(['setting' => $tried], ['value' => (string) time()]);
        } catch (\Throwable $e) {
            // No marker: fall through and try now.
        }
        try {
            self::activate($client, 'heartbeat');
        } catch (\Throwable $e) {
            // Offline: the stored token is the grace period.
        }
    }

    public static function whmcsVersion(): string
    {
        return (string) ($GLOBALS['CONFIG']['Version'] ?? '');
    }

    public static function connectorVersion(): string
    {
        if (function_exists('sahdevcloud_config')) {
            return (string) (sahdevcloud_config()['version'] ?? '');
        }
        // Cron and ajax.php do not load sahdevcloud.php: the files' own version (test_help_page.php keeps it
        // equal to sahdevcloud.php). tbladdonmodules changes only when WHMCS runs the upgrade, so after a
        // file update (git pull, Update button) it still named the old version to Cloud and the updater.
        return CloudMigrator::VERSION;
    }

    private static function store(array $values): void
    {
        try {
            Capsule::table('tblsahdevcli_settings')->update($values);
        } catch (\Throwable $e) {
            error_log('Sahdev Cloud: could not store license state: ' . $e->getMessage());
        }
    }

    /** For display only when verification is impossible. */
    private static function decodeUnverified(string $token): ?array
    {
        $payload = json_decode(self::unb64((string) strtok($token, '.')), true);

        return is_array($payload) ? $payload : null;
    }

    private static function unb64(string $s): string
    {
        return (string) base64_decode(strtr($s, '-_', '+/'), true);
    }
}
