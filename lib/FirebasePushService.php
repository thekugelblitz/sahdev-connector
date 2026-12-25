<?php

namespace SahdevCloud\Lib;

use WHMCS\Database\Capsule;
use Carbon\Carbon;

require_once __DIR__ . '/SchemaManager.php';
require_once __DIR__ . '/ModuleLogger.php';

/**
 * FirebasePushService
 *
 * Direct Firebase Cloud Messaging (FCM HTTP v1) push notification service for Sahdev Mobile.
 * Authenticates directly with Google via RS256 JWT OAuth 2.0 without external library dependencies,
 * dispatches high-priority pushes to wake Android devices in background/killed states,
 * automatically prunes dead tokens, and supports future cloud relay gateways.
 */
class FirebasePushService
{
    private static ?string $cachedAccessToken = null;
    private static int $cachedTokenExpiresAt = 0;
    /** v6: time of the last failed Cloud relay call, so one request never waits on Cloud once per staff device (retried after a minute). */
    private static int $cloudRelayFailed = 0;

    /**
     * Clean and decode HTML entities and slashes from JSON strings (fixes WHMCS $_POST entity encoding).
     */
    public static function cleanJsonString(string $input): string
    {
        $input = trim($input);
        if (empty($input)) {
            return '';
        }

        // Decode HTML entities if doubly or triply encoded by WHMCS (e.g. &quot;, &amp;quot;)
        $decoded = $input;
        $prev = '';
        $maxPasses = 3;
        while ($prev !== $decoded && $maxPasses-- > 0) {
            $prev = $decoded;
            $decoded = html_entity_decode($decoded, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }

        $test = json_decode($decoded, true);
        if (is_array($test)) {
            return $decoded;
        }

        if (strpos($decoded, '\"') !== false) {
            $stripped = stripslashes($decoded);
            if (is_array(json_decode($stripped, true))) {
                return $stripped;
            }
        }

        return trim($decoded);
    }

    /**
     * Get Firebase settings from database.
     */
    public static function getSettings(): array
    {
        SchemaManager::ensureAll();
        $settings = Capsule::table('tblsahdevcli_settings')->first();
        if (!$settings) {
            return [];
        }

        // The service account key is stored with WHMCS encrypt(). A plain JSON value (older versions saved it
        // as typed, sometimes with &quot; entities) is cleaned and stored encrypted the first time it is read.
        $rawDb = (string) ($settings->firebase_service_account_json ?? '');
        $isPlain = strpos(ltrim($rawDb), '{') === 0;
        $serviceAccountJson = self::cleanJsonString($isPlain || $rawDb === '' || !function_exists('decrypt') ? $rawDb : (string) decrypt($rawDb));
        if ($isPlain && $serviceAccountJson !== '' && (function_exists('encrypt') || strpos($rawDb, '&quot;') !== false)) {
            try {
                Capsule::table('tblsahdevcli_settings')
                    ->where('id', $settings->id ?? 1)
                    ->update(['firebase_service_account_json' => function_exists('encrypt') ? encrypt($serviceAccountJson) : $serviceAccountJson]);
            } catch (\Throwable $e) {}
        }

        $serviceAccount = [];
        if (!empty($serviceAccountJson)) {
            $decoded = json_decode($serviceAccountJson, true);
            if (is_array($decoded)) {
                $serviceAccount = $decoded;
            }
        }

        $projectId = !empty($settings->firebase_project_id)
            ? (string) $settings->firebase_project_id
            : ($serviceAccount['project_id'] ?? '');

        return [
            'enabled'               => !empty($settings->firebase_enabled),
            'project_id'            => $projectId,
            'client_email'          => $serviceAccount['client_email'] ?? '',
            'private_key'           => $serviceAccount['private_key'] ?? '',
            'raw_json'              => $serviceAccountJson,
            'gateway_url'           => (string) ($settings->firebase_gateway_url ?? ''),
            'notify_new_visitor'    => isset($settings->firebase_notify_new_visitor) ? (bool)$settings->firebase_notify_new_visitor : true,
            'notify_summons'        => isset($settings->firebase_notify_summons) ? (bool)$settings->firebase_notify_summons : true,
            'notify_chat_messages'  => isset($settings->firebase_notify_chat_messages) ? (bool)$settings->firebase_notify_chat_messages : true,
            'notify_tickets'        => isset($settings->firebase_notify_tickets) ? (bool)$settings->firebase_notify_tickets : true,
            'notify_system_alerts'  => isset($settings->firebase_notify_system_alerts) ? (bool)$settings->firebase_notify_system_alerts : true,
        ];
    }

    /**
     * Check if Firebase push is properly configured and enabled.
     */
    public static function isConfigured(): bool
    {
        $settings = self::getSettings();
        if (!$settings['enabled']) {
            return false;
        }

        if (!empty($settings['gateway_url'])) {
            return true;
        }

        return self::ownsServiceAccount($settings) || self::cloudRelay($settings) !== null;
    }

    /**
     * v6: Sahdev Cloud's push/send relay (vendor Firebase project) is the default in Cloud mode. A
     * custom gateway URL or the install's own service account still wins, as in v5.
     */
    public static function cloudRelay(array $settings): ?Cloud\CloudProvider
    {
        if (empty($settings['enabled']) || !empty($settings['gateway_url']) || self::ownsServiceAccount($settings)) {
            return null;
        }

        return Cloud\CloudProvider::current();
    }

    private static function ownsServiceAccount(array $settings): bool
    {
        return !empty($settings['project_id']) && !empty($settings['client_email']) && !empty($settings['private_key']);
    }

    /** The admin "Test" button with no device registered: can push credentials be used at all? */
    public static function verifyCredentials(): bool
    {
        $cloud = self::cloudRelay(self::getSettings());
        if ($cloud) {
            try {
                return !empty($cloud->push(['validate_only' => true])['verified']);
            } catch (\Throwable $e) {
                ModuleLogger::error('firebase', 'Sahdev Cloud push relay check failed: ' . $e->getMessage());
                return false;
            }
        }

        return self::getAccessToken() !== null;
    }

    /**
     * Obtain a valid Google OAuth 2.0 Bearer token for FCM HTTP v1 API.
     * Uses RS256 JWT self-signing with openssl.
     */
    public static function getAccessToken(): ?string
    {
        $now = time();
        if (self::$cachedAccessToken && self::$cachedTokenExpiresAt > ($now + 120)) {
            return self::$cachedAccessToken;
        }

        $settings = self::getSettings();
        $clientEmail = $settings['client_email'];
        $privateKey = $settings['private_key'];

        if (empty($clientEmail) || empty($privateKey)) {
            ModuleLogger::error('firebase', 'Missing client_email or private_key in Firebase Service Account credentials.');
            return null;
        }

        // Standard Google OAuth 2.0 JWT Bearer Grant
        $header = [
            'alg' => 'RS256',
            'typ' => 'JWT',
        ];

        $issuedAt = $now;
        $expiresAt = $issuedAt + 3600; // 1 hour

        $payload = [
            'iss'   => $clientEmail,
            'sub'   => $clientEmail,
            'aud'   => 'https://oauth2.googleapis.com/token',
            'iat'   => $issuedAt,
            'exp'   => $expiresAt,
            'scope' => 'https://www.googleapis.com/auth/firebase.messaging',
        ];

        $encodedHeader = self::base64UrlEncode(json_encode($header));
        $encodedPayload = self::base64UrlEncode(json_encode($payload));
        $signingInput = $encodedHeader . '.' . $encodedPayload;

        $signature = '';
        $success = @openssl_sign($signingInput, $signature, $privateKey, OPENSSL_ALGO_SHA256);
        if (!$success) {
            ModuleLogger::error('firebase', 'Failed to sign Google OAuth JWT with provided private key. Verify RSA private key format.');
            return null;
        }

        $jwt = $signingInput . '.' . self::base64UrlEncode($signature);

        // Exchange JWT for Bearer access token
        $ch = curl_init('https://oauth2.googleapis.com/token');
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query([
            'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
            'assertion'  => $jwt,
        ]));
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 15);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'Content-Type: application/x-www-form-urlencoded',
        ]);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);

        if ($curlError || $httpCode !== 200) {
            ModuleLogger::error('firebase', "Failed to obtain Google OAuth access token. HTTP {$httpCode}: {$response} - {$curlError}");
            return null;
        }

        $data = json_decode($response, true);
        if (empty($data['access_token'])) {
            ModuleLogger::error('firebase', "Malformed OAuth response from Google: {$response}");
            return null;
        }

        self::$cachedAccessToken = (string) $data['access_token'];
        self::$cachedTokenExpiresAt = $now + (int) ($data['expires_in'] ?? 3600);

        return self::$cachedAccessToken;
    }

    /**
     * Dispatch an FCM notification to a specific device registration token.
     *
     * @param string $deviceToken FCM registration token, or the Firebase Installation ID of app 2.2.4+
     * @param string $title Notification title
     * @param string $body Notification body
     * @param array $data Custom key-value data payload
     * @param string $channelId Android notification channel ID
     * @param string $priority 'high' or 'normal'
     * @return array Result ['success' => bool, 'status' => string, 'error' => ?string]
     */
    public static function sendToDevice(
        string $deviceToken,
        string $title,
        string $body,
        array $data = [],
        string $channelId = 'sahdev_messages_channel',
        string $priority = 'high'
    ): array {
        $settings = self::getSettings();
        if (!$settings['enabled']) {
            return ['success' => false, 'error' => 'Firebase notifications are disabled in settings.'];
        }

        // Ensure string-only values in data map for FCM compliance
        $stringData = [];
        foreach ($data as $k => $v) {
            $stringData[(string)$k] = is_scalar($v) ? (string)$v : json_encode($v);
        }
        $stringData['title'] = $title;
        $stringData['body'] = $body;
        $stringData['channel_id'] = $channelId;
        $stringData['timestamp'] = (string)time();

        // 1. Cloud Relay Gateway route (if configured)
        if (!empty($settings['gateway_url'])) {
            return self::sendViaGateway($settings['gateway_url'], $deviceToken, $title, $body, $stringData, $channelId);
        }

        // v6: Sahdev Cloud relay route (Cloud mode without own credentials)
        $cloud = self::cloudRelay($settings);
        if ($cloud) {
            return self::sendViaCloud($cloud, $deviceToken, $title, $body, $stringData, $channelId, $priority);
        }

        // 2. Direct FCM HTTP v1 route
        require_once __DIR__ . '/MobileNotifyPrefs.php';
        $accessToken = self::getAccessToken();
        if (!$accessToken) {
            return ['success' => false, 'error' => 'Could not obtain Google OAuth access token. Check credentials.'];
        }

        $projectId = $settings['project_id'];
        $url = "https://fcm.googleapis.com/v1/projects/{$projectId}/messages:send";

        $messagePayload = [
            'message' => self::fcmTarget($deviceToken) + [
                'notification' => [
                    'title' => $title,
                    'body'  => $body,
                ],
                'data' => $stringData,
                'android' => [
                    'priority' => (strtolower($priority) === 'high') ? 'HIGH' : 'NORMAL',
                    'ttl'      => '86400s',
                    'notification' => [
                        'channel_id'              => $channelId,
                        'notification_priority'   => (strtolower($priority) === 'high') ? 'PRIORITY_MAX' : 'PRIORITY_DEFAULT',
                        'default_sound'           => true,
                        'default_vibrate_timings' => true,
                        'click_action'            => 'FLUTTER_NOTIFICATION_CLICK',
                        'tag'                     => MobileNotifyPrefs::tag($stringData),
                    ],
                ],
                'apns' => [
                    'payload' => [
                        'aps' => [
                            'sound' => 'default',
                            'badge' => 1,
                            'content-available' => 1,
                        ],
                    ],
                ],
            ],
        ];
        // Phase 6: the app draws this alert itself (Send draft and Open buttons), so Android must not draw it first.
        if (($stringData['data_only'] ?? '') === '1') {
            unset($messagePayload['message']['notification'], $messagePayload['message']['android']['notification']);
        }

        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($messagePayload));
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 15);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            "Authorization: Bearer {$accessToken}",
            'Content-Type: application/json; charset=UTF-8',
        ]);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);

        if ($curlError) {
            ModuleLogger::error('firebase', "CURL error sending push to device: {$curlError}");
            return ['success' => false, 'error' => $curlError];
        }

        $resDecoded = json_decode($response, true);

        if ($httpCode === 200) {
            return ['success' => true, 'data' => $resDecoded];
        }

        // Stale token cleanup: If FCM reports token unregistered or not found, prune it. INVALID_ARGUMENT is a bad
        // request (for example a message that is too long), not a dead phone: that phone keeps its pushes.
        $errorCode = $resDecoded['error']['details'][0]['errorCode'] ?? ($resDecoded['error']['status'] ?? '');
        if ($httpCode === 404 || in_array($errorCode, ['UNREGISTERED', 'NOT_FOUND'], true)) {
            self::pruneToken($deviceToken);
        }

        $errMsg = $resDecoded['error']['message'] ?? "HTTP {$httpCode}: {$response}";
        ModuleLogger::error('firebase', "FCM dispatch error: {$errMsg}");
        return ['success' => false, 'error' => $errMsg, 'http_code' => $httpCode];
    }

    /**
     * FCM v1 target for a stored push address. Staff app 2.2.4+ registers its Firebase Installation ID
     * (exactly 22 characters of A-Z a-z 0-9 _ -), which FCM wants in `fid`; FCM accepts an FID in `token`
     * only for a transition period. Older apps register a much longer registration token (it holds a colon),
     * which stays in `token`.
     */
    public static function fcmTarget(string $address): array
    {
        return preg_match('/^[A-Za-z0-9_-]{22}\z/', $address) ? ['fid' => $address] : ['token' => $address];
    }

    private static function pruneToken(string $deviceToken): void
    {
        ModuleLogger::info('firebase', "Pruning expired or unregistered device token: " . substr($deviceToken, 0, 16) . '...');
        Capsule::table('tblsahdevcli_mobile_fcm_tokens')
            ->where('fcm_token', $deviceToken)
            ->update(['is_active' => 0, 'updated_at' => Carbon::now()]);
    }

    /** v6: push/send on Sahdev Cloud; same result shape as the direct route, and dead tokens are pruned here. */
    private static function sendViaCloud(Cloud\CloudProvider $cloud, string $deviceToken, string $title, string $body, array $stringData, string $channelId, string $priority): array
    {
        if (self::$cloudRelayFailed > time() - 60) {
            return ['success' => false, 'error' => 'Skipped: the Sahdev Cloud push relay failed earlier in this request.'];
        }
        try {
            $res = $cloud->push([
                'device_token' => $deviceToken,
                'title'        => $title,
                'body'         => $body,
                'data'         => (object) $stringData,
                'channel_id'   => $channelId,
                'priority'     => strtolower($priority) === 'high' ? 'high' : 'normal',
            ]);
        } catch (\Throwable $e) {
            self::$cloudRelayFailed = time();
            ModuleLogger::error('firebase', 'Sahdev Cloud push relay error: ' . $e->getMessage());
            return ['success' => false, 'error' => $e->getMessage()];
        }
        if (!empty($res['sent'])) {
            return ['success' => true, 'data' => $res];
        }
        if (!empty($res['unregistered'])) {
            self::pruneToken($deviceToken);
        }
        $errMsg = (string) ($res['error'] ?? 'Push relay failed.');
        ModuleLogger::error('firebase', "FCM dispatch error (Sahdev Cloud): {$errMsg}");
        return ['success' => false, 'error' => $errMsg, 'http_code' => (int) ($res['http_status'] ?? 0)];
    }

    /**
     * Dispatch push via a centralized cloud push relay gateway.
     */
    private static function sendViaGateway(
        string $gatewayUrl,
        string $deviceToken,
        string $title,
        string $body,
        array $stringData,
        string $channelId
    ): array {
        $payload = [
            'device_token' => $deviceToken,
            'title'        => $title,
            'body'         => $body,
            'data'         => $stringData,
            'channel_id'   => $channelId,
        ];

        $ch = curl_init($gatewayUrl);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 10);
        curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        $decoded = json_decode($response, true);
        return [
            'success' => ($httpCode === 200 && ($decoded['success'] ?? false)),
            'data'    => $decoded,
            'error'   => ($httpCode !== 200) ? "Gateway error HTTP {$httpCode}" : null,
        ];
    }

    /**
     * Dispatch notification to a specific admin's registered devices.
     */
    public static function sendToAdmin(int $adminId, string $title, string $body, array $data = [], string $channelId = 'sahdev_messages_channel'): int
    {
        if (!self::isConfigured()) {
            return 0;
        }

        $query = Capsule::table('tblsahdevcli_mobile_fcm_tokens')
            ->where('admin_id', $adminId)
            ->where('is_active', 1)
            ->orderBy('last_seen_at', 'desc');

        return self::deliver(self::tokenRows($query, ['fcm_token', 'device_id']), $title, $body, $data, $channelId);
    }

    /**
     * One push per phone (its newest token), on the channel the phone chose, and none where the phone
     * turned that alert or ticket department off (MobileNotifyPrefs, 6.9.2).
     */
    private static function deliver($rows, string $title, string $body, array $data, string $channelId): int
    {
        require_once __DIR__ . '/MobileNotifyPrefs.php';
        $seenDevices = [];
        $sentCount = 0;
        foreach ($rows as $t) {
            $devKey = !empty($t->device_id) ? $t->device_id : ('tok_' . md5($t->fcm_token));
            if (isset($seenDevices[$devKey])) {
                continue;
            }
            $seenDevices[$devKey] = true;
            $channel = MobileNotifyPrefs::route($t->prefs_json ?? null, $data, $channelId);
            if ($channel === null) {
                continue;
            }
            // "Hide details on lock screen" in the staff app: only what kind of alert it is, no subject or client.
            [$shownTitle, $shownBody] = MobileNotifyPrefs::hidesOnLockScreen($t->prefs_json ?? null)
                ? MobileNotifyPrefs::privateText($data) : [$title, $body];
            $res = self::sendToDevice($t->fcm_token, $shownTitle, $shownBody, $data, $channel);
            if ($res['success']) {
                $sentCount++;
            }
        }
        return $sentCount;
    }

    /** The token rows, with the phone's choices once the 6.9.2 schema step added their column. */
    private static function tokenRows($query, array $columns)
    {
        try {
            return (clone $query)->get(array_merge($columns, ['prefs_json']));
        } catch (\Throwable $e) {
            return $query->get($columns);
        }
    }

    /**
     * Dispatch notification to all active staff devices.
     */
    public static function sendToAllStaff(
        string $title,
        string $body,
        array $data = [],
        string $channelId = 'sahdev_messages_channel',
        ?int $departmentId = null
    ): int {
        if (!self::isConfigured()) {
            return 0;
        }

        $query = Capsule::table('tblsahdevcli_mobile_fcm_tokens')
            ->where('is_active', 1);

        // A ticket alert goes only to admins assigned to its department, as WHMCS notifies them and
        // as the app's ticket list shows tickets (6.7.2: no departments means none, not all).
        if ($departmentId !== null && $departmentId > 0) {
            $filteredAdminIds = [];
            foreach (Capsule::table('tbladmins')->where('disabled', 0)->get(['id', 'supportdepts']) as $adm) {
                $depts = array_map('trim', explode(',', (string) ($adm->supportdepts ?? '')));
                if (in_array((string) $departmentId, $depts, true)) {
                    $filteredAdminIds[] = (int) $adm->id;
                }
            }
            if (!$filteredAdminIds) {
                return 0; // nobody is assigned to that department: no phone to alert
            }
            $query->whereIn('admin_id', $filteredAdminIds);
        }

        // Staff who set "Away" in the app (for a set time or until they are back) get no all-staff alerts.
        try {
            require_once __DIR__ . '/MobilePresence.php';
            $away = MobilePresence::awayAdminIds();
            if ($away) {
                $query->whereNotIn('admin_id', $away);
            }
        } catch (\Throwable $e) {
            // Presence unknown: alert everyone, as before.
        }

        $query->orderBy('last_seen_at', 'desc');

        return self::deliver(self::tokenRows($query, ['fcm_token', 'device_id', 'admin_id']), $title, $body, $data, $channelId);
    }

    /**
     * Dispatch notification when a new visitor starts a live chat session.
     */
    public static function sendNewVisitorAlert(int $sessionId, string $clientName, string $domain): int
    {
        $settings = self::getSettings();
        if (empty($settings['notify_new_visitor'])) {
            return 0;
        }

        // 6.7.2: the same plain words the staff app uses for its own notifications (no emoji).
        $title = $domain !== '' ? "New visitor on {$domain}" : 'New visitor in live chat';
        $body = "{$clientName} opened the chat window";

        $data = [
            'event_type'    => 'new_visitor',
            'session_id'    => (string)$sessionId,
            'client_name'   => $clientName,
            'domain'        => $domain,
            'urgent'        => 'false',
            'sound'         => 'ping',
        ];

        return self::sendToAllStaff($title, $body, $data, 'sahdev_messages_channel');
    }

    /**
     * Dispatch high-priority urgent summon alert to all staff phones.
     */
    public static function sendSummonAlert(int $sessionId, string $clientName, string $domain): int
    {
        $settings = self::getSettings();
        if (!$settings['notify_summons']) {
            return 0;
        }

        $title = "{$clientName} asked for a person";
        $body = $domain !== '' ? "Waiting on {$domain}. Open the chat to answer." : 'Waiting in live chat. Open the chat to answer.';

        $data = [
            'event_type'    => 'summon',
            'session_id'    => (string)$sessionId,
            'client_name'   => $clientName,
            'domain'        => $domain,
            'urgent'        => 'true',
            'sound'         => 'alarm',
        ];

        return self::sendToAllStaff($title, $body, $data, 'sahdev_summon_channel');
    }

    /**
     * Dispatch alert for an incoming visitor message.
     */
    public static function sendChatMessageAlert(
        int $sessionId,
        string $senderName,
        string $messageText,
        ?int $assignedAdminId = null
    ): int {
        $settings = self::getSettings();
        if (!$settings['notify_chat_messages']) {
            return 0;
        }

        $cleanText = mb_substr(strip_tags($messageText), 0, 120);
        $title = "New message from {$senderName}";
        $body = $cleanText;

        $data = [
            'event_type'    => 'chat_message',
            'session_id'    => (string)$sessionId,
            'sender_name'   => $senderName,
            'message_text'  => $cleanText,
        ];

        if ($assignedAdminId !== null && $assignedAdminId > 0) {
            return self::sendToAdmin($assignedAdminId, $title, $body, $data, 'sahdev_messages_channel');
        }

        return self::sendToAllStaff($title, $body, $data, 'sahdev_messages_channel');
    }

    /**
     * Phase 6: Autopilot (Draft Mode) posted a draft note. Only phones with "Show Send draft button" on get it
     * (MobileNotifyPrefs::route), drawn by the app with Send draft and Open.
     */
    public static function sendDraftAlert(int $ticketId): int
    {
        $ticket = Capsule::table('tbltickets')->where('id', $ticketId)->first(['title', 'name', 'did']);
        if (!$ticket) {
            return 0;
        }
        return self::sendTicketAlert($ticketId, (string) $ticket->title, trim((string) $ticket->name), 'draft', (int) $ticket->did ?: null);
    }

    /**
     * Dispatch alert for a new WHMCS ticket or client reply.
     */
    public static function sendTicketAlert(
        int $ticketId,
        string $subject,
        string $clientName = '',
        string $actionType = 'opened',
        ?int $departmentId = null
    ): int {
        $settings = self::getSettings();
        if (!$settings['notify_tickets']) {
            return 0;
        }

        // The ticket number staff see in WHMCS (tid), not the internal id, and its department.
        $tid = (string) $ticketId;
        $dept = '';
        try {
            $row = Capsule::table('tbltickets as t')->leftJoin('tblticketdepartments as d', 't.did', '=', 'd.id')
                ->where('t.id', $ticketId)->first(['t.tid', 't.did', 'd.name as dept']);
            if ($row) {
                $tid = (string) ($row->tid ?: $ticketId);
                $departmentId = $departmentId ?: ((int) ($row->did ?? 0) ?: null);
                $dept = html_entity_decode((string) ($row->dept ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            }
        } catch (\Throwable $e) {
        }
        $subject = html_entity_decode($subject, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $hasRealName = !empty($clientName) && $clientName !== 'Client';
        $title = ($actionType === 'reply')
            ? ($hasRealName ? "{$clientName} replied" : "New reply on #{$tid}")
            : ($hasRealName ? "New ticket from {$clientName}" : "New ticket #{$tid}");
        if ($actionType === 'draft') {
            $title = "Autopilot draft ready on #{$tid}";
        }
        // Phase 6: the Autopilot draft the app can send from the notification. Its id only: the app fetches the text.
        $draftNoteId = 0;
        try {
            require_once __DIR__ . '/AutopilotDrafts.php';
            $draftNoteId = AutopilotDrafts::current($ticketId);
        } catch (\Throwable $e) {
        }
        if ($actionType === 'draft' && $draftNoteId <= 0) {
            return 0; // the draft is gone or the ticket moved on before the alert
        }

        $body = "#{$tid}" . ($dept !== '' ? " · {$dept}" : '') . " · {$subject}";

        $data = [
            'event_type'    => 'ticket',
            'ticket_id'     => (string)$ticketId,
            'ticketId'      => (string)$ticketId,
            'ticketid'      => (string)$ticketId,
            'id'            => (string)$ticketId,
            'tid'           => $tid,
            'department'    => $dept,
            // 6.9.2: phones that turned a department off get no alerts for it (MobileNotifyPrefs).
            'department_id' => (string) ($departmentId ?: ''),
            'client_name'   => $clientName,
            'action_type'   => $actionType,
            'subject'       => $subject,
            'click_action'  => 'FLUTTER_NOTIFICATION_CLICK',
        ];
        if ($draftNoteId > 0) {
            $data['draft_note_id'] = (string) $draftNoteId;
        }
        if ($actionType === 'draft') {
            $data['data_only'] = '1';
        }

        return self::sendToAllStaff($title, $body, $data, 'sahdev_tickets_channel', $departmentId);
    }

    /**
     * Dispatch autonomous AI or system critical alert.
     */
    public static function sendSystemAlert(string $title, string $message, string $level = 'warning'): int
    {
        $settings = self::getSettings();
        if (!$settings['notify_system_alerts']) {
            return 0;
        }

        $data = [
            'event_type' => 'system_alert',
            'level'      => $level,
        ];

        return self::sendToAllStaff($title, $message, $data, 'sahdev_system_channel');
    }

    /**
     * Helper to base64url encode a string.
     */
    private static function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }
}
