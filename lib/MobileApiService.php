<?php

namespace SahdevCloud\Lib;

use WHMCS\Database\Capsule;
use Carbon\Carbon;

require_once __DIR__ . '/SchemaManager.php';
require_once __DIR__ . '/ChatService.php';
require_once __DIR__ . '/ModuleLogger.php';

/**
 * MobileApiService
 *
 * Dedicated backend service powering the Sahdev Mobile Support App (Android/Flutter).
 * Supports token authentication, one-tap QR pairing, queue polling, live typing sneak peeks,
 * AI Co-Pilot drafting, and WHMCS client context cards.
 */
class MobileApiService
{
    /**
     * Authenticate WHMCS Admin credentials and return a secure Bearer token.
     */
    public static function authenticate(string $username, string $password, ?string $deviceName = 'Android Staff Phone'): array
    {
        SchemaManager::ensureMobileTokensTable();

        $username = trim($username);
        if (empty($username) || empty($password)) {
            return ['status' => 'error', 'message' => 'Username and password are required.'];
        }

        // WHMCS bans an address after failed admin logins; this sign-in is outside WHMCS, so it keeps its
        // own count: 10 tries per 15 minutes for each address and for each username.
        foreach (['ip:' . ChatService::clientIp(), 'user:' . strtolower($username)] as $who) {
            $rl = ChatService::checkRateLimit('mobile_login_' . md5($who), 'mobile_login', 10, 900);
            if (!$rl['allowed']) {
                return [
                    'status'     => 'error',
                    'error_code' => 'rate_limited',
                    'message'    => 'Too many sign-in attempts. Try again in ' . max(1, (int) ceil($rl['retry_after'] / 60)) . ' minutes, or pair the app with the QR code in WHMCS.',
                ];
            }
        }

        $admin = Capsule::table('tbladmins')
            ->where('username', $username)
            ->first();

        if (!$admin) {
            return ['status' => 'error', 'message' => 'Invalid admin username or password.'];
        }

        if (!empty($admin->disabled)) {
            return ['status' => 'error', 'message' => 'This administrator account is disabled.'];
        }

        // Verify password using standard password_verify (WHMCS stores bcrypt/argon2 hashes)
        $passwordValid = false;
        if (password_verify($password, $admin->password)) {
            $passwordValid = true;
        } elseif (class_exists('\WHMCS\Auth\Admin') && method_exists('\WHMCS\Auth\Admin', 'verifyPassword')) {
            try {
                $passwordValid = \WHMCS\Auth\Admin::verifyPassword($password, $admin->password);
            } catch (\Throwable $e) {
                $passwordValid = false;
            }
        }

        if (!$passwordValid) {
            return ['status' => 'error', 'message' => 'Invalid admin username or password.'];
        }

        // A password alone must not get past WHMCS two-factor sign-in. QR pairing starts from a WHMCS
        // admin login that already passed it.
        if (trim((string) ($admin->authmodule ?? '')) !== '') {
            return [
                'status'     => 'error',
                'error_code' => 'two_factor',
                'message'    => 'Your WHMCS account uses two-factor sign-in. Pair the app instead: in WHMCS open the Mobile Staff App page and scan its QR code.',
            ];
        }

        // Generate 64-character cryptographically secure token
        $token = 'sdvm_' . bin2hex(random_bytes(30));
        $ip = $_SERVER['REMOTE_ADDR'] ?? '';

        Capsule::table('tblsahdevcli_mobile_tokens')->insert([
            'admin_id'       => (int) $admin->id,
            'token'          => self::tokenPlaceholder(),
            'token_hash'     => self::tokenHash($token),
            'device_name'    => $deviceName ?: 'Android Staff Device',
            'last_ip'        => $ip,
            'last_active_at' => Carbon::now(),
            'created_at'     => Carbon::now(),
            'updated_at'     => Carbon::now(),
        ]);

        return [
            'status' => 'success',
            'token'  => $token,
            'admin'  => [
                'id'       => (int) $admin->id,
                'username' => $admin->username,
                'name'     => trim($admin->firstname . ' ' . $admin->lastname),
                'email'    => $admin->email,
            ],
        ];
    }

    /**
     * Generate a short-lived QR pairing token for 1-tap desktop console linking.
     */
    public static function generateQrPairingToken(int $adminId): array
    {
        SchemaManager::ensureMobileTokensTable();

        $admin = Capsule::table('tbladmins')->where('id', $adminId)->first(['id', 'username', 'firstname', 'lastname']);
        if (!$admin) {
            return ['status' => 'error', 'message' => 'Admin not found.'];
        }

        $pairingCode = 'sdv_pair_' . bin2hex(random_bytes(16));
        $expiresAt = Carbon::now()->addMinutes(10);
        $tempToken = 'temp_' . bin2hex(random_bytes(24));

        $id = Capsule::table('tblsahdevcli_mobile_tokens')->insertGetId([
            'admin_id'        => $adminId,
            'token'           => $tempToken,
            'qr_pairing_code' => $pairingCode,
            'qr_expires_at'   => $expiresAt,
            'device_name'     => 'Pending QR Scan',
            'created_at'      => Carbon::now(),
            'updated_at'      => Carbon::now(),
        ]);

        // Discover base URL for WHMCS (prefer SystemSSLURL or upgrade to https if admin is on HTTPS)
        $whmcsUrl = '';
        if (class_exists('\WHMCS\Config\Setting')) {
            $whmcsUrl = \WHMCS\Config\Setting::getValue('SystemSSLURL') ?: \WHMCS\Config\Setting::getValue('SystemURL');
        }
        if (empty($whmcsUrl)) {
            $sslUrl = Capsule::table('tblconfiguration')->where('setting', 'SystemSSLURL')->value('value');
            $normUrl = Capsule::table('tblconfiguration')->where('setting', 'SystemURL')->value('value');
            $whmcsUrl = !empty($sslUrl) ? $sslUrl : $normUrl;
        }
        $whmcsUrl = rtrim((string) $whmcsUrl, '/');

        $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https')
            || (!empty($_SERVER['SERVER_PORT']) && (int)$_SERVER['SERVER_PORT'] === 443);

        if (empty($whmcsUrl)) {
            $proto = $isHttps ? 'https://' : 'http://';
            $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
            $whmcsUrl = $proto . $host;
        } elseif ($isHttps && strpos($whmcsUrl, 'http://') === 0) {
            // Automatically upgrade to https if the current session is HTTPS to avoid 301/302 redirects
            $whmcsUrl = 'https://' . substr($whmcsUrl, 7);
        }

        $pairingPayload = [
            'type'        => 'sahdev_mobile_pair',
            'url'         => $whmcsUrl,
            // The addon that issued the code: the app calls it first, since the legacy sahdev addon may run beside it.
            'module'      => 'sahdevcloud',
            'code'        => $pairingCode,
            'admin_name'  => trim($admin->firstname . ' ' . $admin->lastname),
            'expires_at'  => $expiresAt->toIso8601String(),
        ];

        return [
            'status'          => 'success',
            'token_id'        => (int) $id,
            'pairing_code'    => $pairingCode,
            'pairing_payload' => json_encode($pairingPayload),
            'expires_in_secs' => 600,
        ];
    }

    /**
     * Verify QR pairing code scanned by the mobile phone and exchange for permanent token.
     */
    public static function verifyQrPairingToken(string $pairingCode, ?string $deviceName = 'Android Staff Device'): array
    {
        SchemaManager::ensureMobileTokensTable();

        $pairingCode = trim($pairingCode);
        if (empty($pairingCode)) {
            return ['status' => 'error', 'message' => 'Pairing code is required.'];
        }

        $row = Capsule::table('tblsahdevcli_mobile_tokens')
            ->where('qr_pairing_code', $pairingCode)
            ->where('is_revoked', 0)
            ->first();

        if (!$row) {
            return ['status' => 'error', 'message' => 'Invalid pairing code.'];
        }

        if ($row->qr_expires_at && Carbon::parse($row->qr_expires_at)->isPast()) {
            return ['status' => 'error', 'message' => 'Pairing code has expired. Please refresh the QR code on your computer.'];
        }

        $admin = Capsule::table('tbladmins')->where('id', $row->admin_id)->first();
        if (!$admin || !empty($admin->disabled)) {
            return ['status' => 'error', 'message' => 'Administrator account not authorized.'];
        }

        $permanentToken = 'sdvm_' . bin2hex(random_bytes(30));
        $ip = $_SERVER['REMOTE_ADDR'] ?? '';

        Capsule::table('tblsahdevcli_mobile_tokens')
            ->where('id', $row->id)
            ->update([
                'token'           => self::tokenPlaceholder(),
                'token_hash'      => self::tokenHash($permanentToken),
                'qr_pairing_code' => null,
                'qr_expires_at'   => null,
                'device_name'     => $deviceName ?: 'Android Staff Device',
                'last_ip'         => $ip,
                'last_active_at'  => Carbon::now(),
                'updated_at'      => Carbon::now(),
            ]);

        return [
            'status' => 'success',
            'token'  => $permanentToken,
            'admin'  => [
                'id'       => (int) $admin->id,
                'username' => $admin->username,
                'name'     => trim($admin->firstname . ' ' . $admin->lastname),
                'email'    => $admin->email,
            ],
        ];
    }

    /**
     * Validate an incoming Bearer or request token and return the authenticated admin.
     */
    public static function validateToken(?string $token): ?object
    {
        if (empty($token)) {
            return null;
        }

        SchemaManager::ensureMobileTokensTable();

        $tokenRow = self::findTokenRow($token);

        if (!$tokenRow || !empty($tokenRow->is_revoked)) {
            return null;
        }

        if (!empty($tokenRow->expires_at) && Carbon::parse($tokenRow->expires_at)->isPast()) {
            return null;
        }

        $admin = Capsule::table('tbladmins')
            ->where('id', $tokenRow->admin_id)
            ->where('disabled', 0)
            ->first();

        if (!$admin) {
            return null;
        }

        // Touch last_active at most once a minute, or on a new IP: the app polls every few seconds and
        // a write per poll only loads the WHMCS database ("online" lists count in minutes).
        $ip = $_SERVER['REMOTE_ADDR'] ?? $tokenRow->last_ip;
        $seen = empty($tokenRow->last_active_at) ? 0 : (int) strtotime((string) $tokenRow->last_active_at);
        if ($ip !== $tokenRow->last_ip || time() - $seen >= 60) {
            Capsule::table('tblsahdevcli_mobile_tokens')
                ->where('id', $tokenRow->id)
                ->update([
                    'last_active_at' => Carbon::now(),
                    'last_ip'        => $ip,
                ]);
        }

        $admin->mobile_token_id = $tokenRow->id;
        $admin->device_name = $tokenRow->device_name;
        return $admin;
    }

    /** The SHA-256 of a staff-app token: only this is stored, so a copy of the database holds no working sign-in. */
    private static function tokenHash(string $token): string
    {
        return hash('sha256', $token);
    }

    /** What the old `token` column (unique, NOT NULL) holds once the hash is stored: random, never accepted as a sign-in. */
    private static function tokenPlaceholder(): string
    {
        return 'hashed_' . bin2hex(random_bytes(16));
    }

    /**
     * The token's row, found by its hash. A phone paired before 6.8.6 still has its raw token stored:
     * that row is found by the raw value once and upgraded (hash stored, raw value replaced by a
     * placeholder), so the phone keeps working without pairing again.
     */
    private static function findTokenRow(string $token): ?object
    {
        $hash = self::tokenHash($token);
        $row = Capsule::table('tblsahdevcli_mobile_tokens')->where('token_hash', $hash)->first();
        // Only issued tokens start with sdvm_: a placeholder or a pending QR row's temp_ value never signs in.
        if ($row || strpos($token, 'sdvm_') !== 0) {
            return $row;
        }

        $row = Capsule::table('tblsahdevcli_mobile_tokens')->where('token', $token)->first();
        if ($row) {
            $row->token = self::tokenPlaceholder();
            $row->token_hash = $hash;
            Capsule::table('tblsahdevcli_mobile_tokens')
                ->where('id', $row->id)
                ->update(['token' => $row->token, 'token_hash' => $hash]);
        }
        return $row;
    }

    /**
     * Poll the visitor live chat queue with urgent summon detection and sneak-peek keystrokes.
     */
    public static function pollQueue(int $adminId, string $filter = 'all', int $afterMessageId = 0): array
    {
        ChatService::ensureUtf8mb4Connection();
        ChatService::checkTakeoverTimeouts();
        ChatService::adminHeartbeat($adminId);

        // Calculate urgent summons
        $urgentSummonsCount = Capsule::table('tblsahdevcli_chat_sessions')
            ->where('session_type', 'client_livechat')
            ->where('summon_status', 'requested')
            ->whereNotIn('status', ['closed', 'escalated_ticket'])
            ->count();

        // Check if there is an active summon within the last 5 minutes that needs an alert sound
        $activeSummonAlert = Capsule::table('tblsahdevcli_chat_sessions')
            ->where('session_type', 'client_livechat')
            ->where('summon_status', 'requested')
            ->whereNotIn('status', ['closed', 'escalated_ticket'])
            ->where('last_message_at', '>=', Carbon::now()->subMinutes(5))
            ->exists();

        $q = Capsule::table('tblsahdevcli_chat_sessions')
            ->where('session_type', 'client_livechat');

        if ($filter === 'summoned') {
            $q->where('summon_status', 'requested')
              ->whereNotIn('status', ['closed', 'escalated_ticket']);
        } elseif ($filter === 'active') {
            $q->where('status', 'active');
        } elseif ($filter === 'taken_over') {
            $q->where('status', 'taken_over');
        } elseif ($filter === 'my_chats') {
            $q->where('assigned_admin_id', $adminId)
              ->whereNotIn('status', ['closed', 'escalated_ticket']);
        } elseif ($filter === 'closed') {
            $q->whereIn('status', ['closed', 'escalated_ticket']);
        } else {
            // 'all': Show open chats
            $q->whereNotIn('status', ['closed', 'escalated_ticket']);
        }

        $sessions = $q->orderByRaw("CASE WHEN summon_status = 'requested' THEN 0 WHEN status = 'taken_over' THEN 1 ELSE 2 END")
            ->orderBy('last_message_at', 'desc')
            ->limit(50)
            ->get();

        $now = Carbon::now();
        $sessionList = [];

        foreach ($sessions as $s) {
            $clientName = 'Guest Visitor';
            $clientEmail = '';
            $isWhmcsClient = ($s->client_id > 0);

            if ($isWhmcsClient) {
                $cl = Capsule::table('tblclients')->where('id', $s->client_id)->first(['firstname', 'lastname', 'email']);
                if ($cl) {
                    $clientName = trim($cl->firstname . ' ' . $cl->lastname);
                    $clientEmail = $cl->email;
                }
            } else {
                $meta = json_decode($s->metadata_json ?? '', true) ?: [];
                if (!empty($meta['name'])) $clientName = $meta['name'];
                if (!empty($meta['email'])) $clientEmail = $meta['email'];
            }

            // Typing preview sneak-peek
            $isTyping = false;
            $typingPreview = $s->typing_preview ?? '';
            if (!empty($s->typing_at)) {
                $typingAt = Carbon::parse($s->typing_at);
                if ($typingAt->diffInSeconds($now) <= 7 && !empty($typingPreview)) {
                    $isTyping = true;
                }
            }

            // Last message
            $lastMsg = Capsule::table('tblsahdevcli_chat_messages')
                ->where('session_id', $s->id)
                ->orderBy('id', 'desc')
                ->first(['id', 'sender_type', 'sender_name', 'message_text', 'created_at']);

            $unreadCount = 0;
            if ($lastMsg && $lastMsg->sender_type === 'client') {
                $unreadCount = Capsule::table('tblsahdevcli_chat_messages')
                    ->where('session_id', $s->id)
                    ->where('sender_type', 'client')
                    ->where('created_at', '>=', Carbon::parse($s->updated_at)->subMinutes(15))
                    ->count();
            }

            $sessionList[] = [
                'id'                => (int) $s->id,
                'uuid'              => $s->session_uuid,
                'title'             => $s->title ?: ('Chat with ' . $clientName),
                'status'            => $s->status,
                'summon_status'     => $s->summon_status,
                'assigned_admin_id' => (int) $s->assigned_admin_id,
                'is_my_chat'        => ((int) $s->assigned_admin_id === $adminId),
                'client'            => [
                    'id'            => (int) $s->client_id,
                    'name'          => $clientName,
                    'email'         => $clientEmail,
                    'is_registered' => $isWhmcsClient,
                ],
                'source'            => [
                    'domain'        => $s->source_domain ?: 'WHMCS',
                    'page'          => $s->source_page ?: '/',
                    'ip'            => $s->ip_address,
                ],
                'typing'            => [
                    'is_typing'     => $isTyping,
                    'preview'       => $isTyping ? $typingPreview : '',
                ],
                'last_message'      => $lastMsg ? [
                    'id'          => (int) $lastMsg->id,
                    'sender_type' => $lastMsg->sender_type,
                    'sender_name' => $lastMsg->sender_name,
                    'text'        => ChatService::safeDisplayText($lastMsg->message_text),
                    'created_at'  => $lastMsg->created_at,
                    'time_ago'    => Carbon::parse($lastMsg->created_at)->diffForHumans(),
                ] : null,
                'unread_count'      => max(0, $unreadCount),
                'last_message_at'   => $s->last_message_at,
                'created_at'        => $s->created_at,
            ];
        }

        return [
            'status'               => 'success',
            'sessions'             => $sessionList,
            'urgent_summons_count' => $urgentSummonsCount,
            'should_alert'         => $activeSummonAlert,
            'polled_at'            => Carbon::now()->toIso8601String(),
        ];
    }

    /**
     * Fetch formatted chat messages for a specific session.
     */
    public static function getChatHistory(int $sessionId, int $limit = 60): array
    {
        ChatService::ensureUtf8mb4Connection();

        $session = Capsule::table('tblsahdevcli_chat_sessions')
            ->where('id', $sessionId)
            ->first();

        if (!$session) {
            return ['status' => 'error', 'message' => 'Chat session not found.'];
        }

        $rawMessages = Capsule::table('tblsahdevcli_chat_messages')
            ->where('session_id', $sessionId)
            ->orderBy('id', 'desc')
            ->limit($limit)
            ->get()
            ->reverse()
            ->values();

        $messages = [];
        foreach ($rawMessages as $m) {
            $isStaff = ($m->sender_type === 'admin' || $m->sender_type === 'staff');
            $isAi = ($m->sender_type === 'ai' || $m->sender_type === 'assistant');
            $isClient = ($m->sender_type === 'client' || $m->sender_type === 'user');
            $isSystem = ($m->sender_type === 'system' || $m->sender_type === 'event');

            $senderName = trim((string)($m->sender_name ?? ''));
            if (empty($senderName)) {
                if ($isStaff) {
                    $senderId = (int)($m->sender_id ?? 0);
                    if ($senderId > 0) {
                        $adm = Capsule::table('tbladmins')->where('id', $senderId)->first(['firstname', 'lastname']);
                        $senderName = $adm ? trim($adm->firstname . ' ' . $adm->lastname) : 'Support Staff';
                    } else {
                        $senderName = 'Support Staff';
                    }
                } elseif ($isAi) {
                    $senderName = ChatService::assistantName();
                } elseif ($isClient) {
                    $senderName = 'Visitor';
                } else {
                    $senderName = 'System';
                }
            }

            if (!empty($m->is_deleted) && !empty($m->is_silent)) {
                // Silently deleted message - omit from mobile view
                continue;
            }

            $msgText = !empty($m->is_deleted)
                ? '[Message deleted by support staff]'
                : ChatService::safeDisplayText($m->message_text);

            $messages[] = [
                'id'          => (int) $m->id,
                'session_id'  => (int) $m->session_id,
                'sender_type' => $m->sender_type,
                'sender_name' => $senderName,
                'text'        => $msgText,
                'images'      => ChatImages::ids($m), // 6.10.88: picture names, read with mobile_chat_image
                'is_staff'    => $isStaff,
                'is_ai'       => $isAi,
                'is_client'   => $isClient,
                'is_system'   => $isSystem,
                'is_edited'   => !empty($m->is_edited),
                'is_deleted'  => !empty($m->is_deleted),
                'edited_at'   => !empty($m->edited_at) ? Carbon::parse($m->edited_at)->diffForHumans() : null,
                'created_at'  => $m->created_at,
                'time_format' => Carbon::parse($m->created_at)->format('g:i A'),
            ];
        }

        // Live typing sneak-peek state
        $isTyping = false;
        $typingPreview = $session->typing_preview ?? '';
        if (!empty($session->typing_at)) {
            if (Carbon::parse($session->typing_at)->diffInSeconds(Carbon::now()) <= 7 && !empty($typingPreview)) {
                $isTyping = true;
            }
        }

        return [
            'status'         => 'success',
            'session_id'     => (int) $session->id,
            'session_uuid'   => $session->session_uuid,
            'session_status' => $session->status,
            'summon_status'  => $session->summon_status,
            'assigned_admin' => (int) $session->assigned_admin_id,
            'can_send_images' => ChatImages::staffMay(), // 6.10.94: the app offers "Add a picture"
            'typing'         => [
                'is_typing' => $isTyping,
                'preview'   => $isTyping ? $typingPreview : '',
            ],
            'messages'       => $messages,
        ];
    }

    /**
     * Send message as human staff member and mark session as taken over.
     */
    public static function sendMessage(int $sessionId, int $adminId, string $text, array $images = []): array
    {
        ChatService::ensureUtf8mb4Connection();

        $text = ChatService::cleanInputText($text);
        if ($text === '' && $images) {
            $text = ChatImages::ONLY_PICTURES;
        }
        if (empty($text)) {
            return ['status' => 'error', 'message' => 'Message text cannot be empty.'];
        }

        // Auto-expand shortcut if staff typed /hi, /wait, etc.
        $text = ChatService::expandCannedShortcut($text);

        $session = Capsule::table('tblsahdevcli_chat_sessions')->where('id', $sessionId)->first();
        if (!$session) {
            return ['status' => 'error', 'message' => 'Session not found.'];
        }
        // 6.10.94: pictures for the visitor, checked and drawn again like the console's (ChatImages).
        $pics = ChatImages::accept($session, $images, true);
        if (!$pics['ok']) {
            return ['status' => 'error', 'message' => $pics['error']];
        }

        // The name this admin shows in this chat, else their last "join as" pick (6.10.10).
        $who = ChatAgentProfile::join($session, $adminId);
        $adminName = $who['name'];

        $safeText = ChatService::safeStorageText($text);

        $msgId = Capsule::table('tblsahdevcli_chat_messages')->insertGetId(ChatService::withSenderPhoto([
            'session_id'   => $sessionId,
            'sender_type'  => 'staff',
            'sender_id'    => $adminId,
            'sender_name'  => $adminName,
            'message_text' => $safeText,
            'created_at'   => Carbon::now(),
        ] + ($pics['images'] ? ['images_json' => json_encode($pics['images'])] : []), $who['photo']));
        BotLinks::pushChat($session, $text, $adminName);

        // Multi-agent active admins array
        $activeAdmins = !empty($session->active_admin_ids) ? json_decode($session->active_admin_ids, true) : [];
        if (!is_array($activeAdmins)) $activeAdmins = [];
        if (!in_array($adminId, $activeAdmins)) {
            $activeAdmins[] = $adminId;
        }

        Capsule::table('tblsahdevcli_chat_sessions')
            ->where('id', $sessionId)
            ->update([
                'status'                => 'taken_over',
                'summon_status'         => 'claimed',
                'assigned_admin_id'     => $adminId,
                'active_admin_ids'      => json_encode(array_values($activeAdmins)),
                'typing_preview'        => null,
                'last_staff_message_at' => Carbon::now(),
                'last_message_at'       => Carbon::now(),
                'updated_at'            => Carbon::now(),
            ]);

        return [
            'status'  => 'success',
            'message' => [
                'id'          => $msgId,
                'session_id'  => $sessionId,
                'sender_type' => 'staff',
                'sender_name' => $adminName,
                'text'        => $text,
                'images'      => array_column($pics['images'], 'id'),
                'is_staff'    => true,
                'is_edited'   => false,
                'is_deleted'  => false,
                'created_at'  => Carbon::now()->toIso8601String(),
                'time_format' => Carbon::now()->format('g:i A'),
            ],
        ];
    }

    /**
     * Edit a chat message from mobile app.
     */
    public static function editMessage(int $messageId, int $adminId, string $newText, bool $notifyClient = false): array
    {
        return ChatService::editStaffMessage($messageId, $adminId, $newText, $notifyClient);
    }

    /**
     * Delete a chat message from mobile app.
     */
    public static function deleteMessage(int $messageId, int $adminId, bool $notifyClient = false): array
    {
        return ChatService::deleteStaffMessage($messageId, $adminId, $notifyClient);
    }

    /**
     * Take over conversation from AI, or release back to AI autopilot.
     */
    public static function takeoverSession(int $sessionId, int $adminId, bool $takeover): array
    {
        ChatService::ensureUtf8mb4Connection();

        $session = Capsule::table('tblsahdevcli_chat_sessions')->where('id', $sessionId)->first();
        if (!$session) {
            return ['status' => 'error', 'message' => 'Session not found.'];
        }

        if ($takeover) {
            $adminName = ChatAgentProfile::join($session, $adminId)['name'];
            Capsule::table('tblsahdevcli_chat_sessions')
                ->where('id', $sessionId)
                ->update([
                    'status'                => 'taken_over',
                    'summon_status'         => 'claimed',
                    'assigned_admin_id'     => $adminId,
                    'last_staff_message_at' => Carbon::now(),
                    'last_message_at'       => Carbon::now(),
                    'updated_at'            => Carbon::now(),
                ]);

            Capsule::table('tblsahdevcli_chat_messages')->insert([
                'session_id'   => $sessionId,
                'sender_type'  => 'system',
                'sender_name'  => 'System',
                'message_text' => "{$adminName} has joined the conversation and taken over support.",
                'created_at'   => Carbon::now(),
            ]);
        } else {
            Capsule::table('tblsahdevcli_chat_sessions')
                ->where('id', $sessionId)
                ->update([
                    'status'            => 'active',
                    'summon_status'     => 'none',
                    'assigned_admin_id' => 0,
                    'updated_at'        => Carbon::now(),
                ]);

            Capsule::table('tblsahdevcli_chat_messages')->insert([
                'session_id'   => $sessionId,
                'sender_type'  => 'system',
                'sender_name'  => 'System',
                'message_text' => "Conversation released back to Autonomous AI Assistant.",
                'created_at'   => Carbon::now(),
            ]);
        }

        return [
            'status'         => 'success',
            'session_status' => $takeover ? 'taken_over' : 'active',
            'is_taken_over'  => $takeover,
        ];
    }

    /**
     * Generate an AI Co-Pilot reply suggestion for staff to review and send with 1 tap.
     */
    public static function generateAiSuggestion(int $sessionId, int $adminId = 0): array
    {
        // The WHMCS Live Console's co-pilot draft (operator voice, the client's account in scope), not
        // the AI agent's own reply. A failure is an error: the app never offers text the AI did not write.
        $res = ChatService::suggestCoPilotReply($sessionId, $adminId);
        $draft = trim((string) ($res['draft'] ?? ''));
        if (empty($res['success']) || $draft === '') {
            return ['status' => 'error', 'message' => (string) ($res['error'] ?? 'The AI did not suggest a reply. Try again.')];
        }
        return ['status' => 'success', 'suggestion' => $draft];
    }

    /**
     * Get WHMCS client profile details, hosting services, unpaid invoices, and open tickets.
     */
    public static function getClientDetails(int $clientId, ?int $sessionId = null): array
    {
        if ($clientId <= 0 && $sessionId > 0) {
            $session = Capsule::table('tblsahdevcli_chat_sessions')->where('id', $sessionId)->first();
            if ($session) {
                $clientId = (int) $session->client_id;
            }
        }

        if ($clientId > 0) {
            $client = Capsule::table('tblclients')->where('id', $clientId)->first();
            if (!$client) {
                return ['status' => 'error', 'message' => 'Client not found.'];
            }

            // Active services
            $services = Capsule::table('tblhosting')
                ->join('tblproducts', 'tblhosting.packageid', '=', 'tblproducts.id')
                ->where('tblhosting.userid', $clientId)
                ->whereIn('tblhosting.domainstatus', ['Active', 'Suspended'])
                ->select([
                    'tblhosting.id',
                    'tblhosting.domain',
                    'tblhosting.domainstatus',
                    'tblhosting.billingcycle',
                    'tblhosting.nextduedate',
                    'tblproducts.name as product_name',
                ])
                ->limit(10)
                ->get();

            // Unpaid invoices
            $unpaidInvoices = Capsule::table('tblinvoices')
                ->where('userid', $clientId)
                ->where('status', 'Unpaid')
                ->select(['id', 'invoicenum', 'total', 'duedate'])
                ->get();

            $unpaidTotal = $unpaidInvoices->sum('total');

            // Open tickets count
            $openTicketsCount = Capsule::table('tbltickets')
                ->where('userid', $clientId)
                ->whereIn('status', ['Open', 'Customer-Reply', 'In Progress'])
                ->count();

            return [
                'status'         => 'success',
                'is_registered'  => true,
                'client'         => [
                    'id'         => (int) $client->id,
                    'name'       => trim($client->firstname . ' ' . $client->lastname),
                    'company'    => $client->companyname ?: 'Individual',
                    'email'      => $client->email,
                    'status'     => $client->status,
                    'created_at' => Carbon::parse($client->datecreated)->format('M d, Y'),
                ],
                'summary'        => [
                    'services_count'     => $services->count(),
                    'unpaid_invoices'    => $unpaidInvoices->count(),
                    'unpaid_total'       => number_format((float) $unpaidTotal, 2),
                    'unpaid_total_display' => self::money($unpaidTotal, (int) ($client->currency ?? 0)),
                    'open_tickets_count' => $openTicketsCount,
                ],
                'services'       => $services,
                'invoices'       => self::withMoney($unpaidInvoices, 'total', (int) ($client->currency ?? 0)),
            ];
        }

        // Guest visitor profile from session metadata
        $meta = [];
        $domain = 'WHMCS';
        $page = '/';
        $ip = '';
        if ($sessionId > 0) {
            $session = Capsule::table('tblsahdevcli_chat_sessions')->where('id', $sessionId)->first();
            if ($session) {
                $meta = json_decode($session->metadata_json ?? '', true) ?: [];
                $domain = $session->source_domain ?: 'WHMCS';
                $page = $session->source_page ?: '/';
                $ip = $session->ip_address ?: '';
            }
        }

        return [
            'status'        => 'success',
            'is_registered' => false,
            'client'        => [
                'id'         => 0,
                'name'       => $meta['name'] ?? 'Guest Visitor',
                'company'    => 'Website Visitor',
                'email'      => $meta['email'] ?? 'Not provided',
                'status'     => 'Guest',
                'created_at' => 'Today',
            ],
            'summary'       => [
                'services_count'     => 0,
                'unpaid_invoices'    => 0,
                'unpaid_total'       => '0.00',
                'open_tickets_count' => 0,
            ],
            'visitor_meta'  => [
                'ip'            => $ip,
                'source_domain' => $domain,
                'source_page'   => $page,
                'user_agent'    => $meta['user_agent'] ?? 'Mobile / Web Browser',
            ],
            'services'      => [],
            'invoices'      => [],
        ];
    }

    /**
     * Pre-saved quick canned responses for common support scenarios, merged from database and WHMCS predefined replies.
     */
    public static function getCannedResponses(): array
    {
        SchemaManager::ensureCannedResponsesTable();

        $dbResponses = [];
        $dbReadable = false;
        try {
            $rows = Capsule::table('tblsahdevcli_canned_responses')
                ->orderBy('id', 'asc')
                ->get();
            foreach ($rows as $r) {
                $dbResponses[] = [
                    'id'        => (int) $r->id,
                    'title'     => (string) $r->title,
                    'shortcut'  => (string) ($r->shortcut ?: ('/macro' . $r->id)),
                    'text'      => ChatService::cleanInputText((string) $r->template_text),
                    'category'  => (string) ($r->category ?: 'General'),
                    'is_custom' => true,
                ];
            }
            $dbReadable = true;
        } catch (\Throwable $e) {}

        // The macros table could not be read: still offer the stock macros (id 0, so they cannot be edited).
        if (!$dbReadable) {
            foreach (SchemaManager::CANNED_DEFAULTS as $def) {
                $dbResponses[] = [
                    'id'        => 0,
                    'title'     => $def['title'],
                    'shortcut'  => $def['shortcut'],
                    'text'      => $def['template_text'],
                    'category'  => $def['category'],
                    'is_custom' => false,
                ];
            }
        }

        $whmcsReplies = [];
        try {
            if (Capsule::schema()->hasTable('tblticketpredefinedreplies')) {
                $rows = Capsule::table('tblticketpredefinedreplies')
                    ->orderBy('name', 'asc')
                    ->limit(50)
                    ->get(['id', 'name', 'reply']);

                foreach ($rows as $r) {
                    $slug = strtolower(preg_replace('/[^a-zA-Z0-9]/', '', (string)$r->name));
                    $whmcsReplies[] = [
                        'id'        => 1000 + (int)$r->id,
                        'title'     => (string)$r->name,
                        'shortcut'  => '/' . (!empty($slug) ? $slug : ('reply' . $r->id)),
                        'text'      => ChatService::cleanInputText((string)$r->reply),
                        'category'  => 'Predefined Reply',
                        'is_custom' => false,
                    ];
                }
            }
        } catch (\Throwable $e) {}

        return [
            'status'    => 'success',
            'responses' => array_merge($dbResponses, $whmcsReplies),
        ];
    }

    /**
     * Create a new canned response from mobile app or WHMCS console.
     */
    public static function createCannedResponse(int $adminId, string $title, string $shortcut, string $text, string $category = 'General'): array
    {
        SchemaManager::ensureCannedResponsesTable();

        $title = ChatService::cleanInputText($title);
        $shortcut = trim($shortcut);
        if (!empty($shortcut) && strpos($shortcut, '/') !== 0) {
            $shortcut = '/' . $shortcut;
        }
        $text = ChatService::cleanInputText($text);
        $category = ChatService::cleanInputText($category) ?: 'General';

        if (empty($title) || empty($text)) {
            return ['status' => 'error', 'message' => 'Title and response text are required.'];
        }

        try {
            $id = Capsule::table('tblsahdevcli_canned_responses')->insertGetId([
                'admin_id'        => $adminId,
                'title'           => $title,
                'shortcut'        => $shortcut ?: null,
                'template_text'   => $text,
                'category'        => $category,
                'is_ai_generated' => 0,
                'created_at'      => Carbon::now(),
                'updated_at'      => Carbon::now(),
            ]);

            return [
                'status'   => 'success',
                'message'  => 'Canned response created successfully.',
                'response' => [
                    'id'        => $id,
                    'title'     => $title,
                    'shortcut'  => $shortcut,
                    'text'      => $text,
                    'category'  => $category,
                    'is_custom' => true,
                ],
            ];
        } catch (\Throwable $e) {
            return ['status' => 'error', 'message' => $e->getMessage()];
        }
    }

    /**
     * Update an existing canned response.
     */
    public static function updateCannedResponse(int $id, string $title, string $shortcut, string $text, string $category = 'General'): array
    {
        SchemaManager::ensureCannedResponsesTable();

        $title = ChatService::cleanInputText($title);
        $shortcut = trim($shortcut);
        if (!empty($shortcut) && strpos($shortcut, '/') !== 0) {
            $shortcut = '/' . $shortcut;
        }
        $text = ChatService::cleanInputText($text);
        $category = ChatService::cleanInputText($category) ?: 'General';

        if (empty($title) || empty($text)) {
            return ['status' => 'error', 'message' => 'Title and response text are required.'];
        }

        try {
            Capsule::table('tblsahdevcli_canned_responses')->where('id', $id)->update([
                'title'         => $title,
                'shortcut'      => $shortcut ?: null,
                'template_text' => $text,
                'category'      => $category,
                'updated_at'    => Carbon::now(),
            ]);

            return [
                'status'   => 'success',
                'message'  => 'Canned response updated successfully.',
                'response' => [
                    'id'        => $id,
                    'title'     => $title,
                    'shortcut'  => $shortcut,
                    'text'      => $text,
                    'category'  => $category,
                    'is_custom' => true,
                ],
            ];
        } catch (\Throwable $e) {
            return ['status' => 'error', 'message' => $e->getMessage()];
        }
    }

    /**
     * Delete a canned response.
     */
    public static function deleteCannedResponse(int $id): array
    {
        SchemaManager::ensureCannedResponsesTable();

        try {
            Capsule::table('tblsahdevcli_canned_responses')->where('id', $id)->delete();
            return ['status' => 'success', 'message' => 'Canned response deleted successfully.'];
        } catch (\Throwable $e) {
            return ['status' => 'error', 'message' => $e->getMessage()];
        }
    }

    /**
     * Revoke a mobile token on logout.
     */
    public static function revokeToken(string $token, ?string $fcmToken = null): array
    {
        SchemaManager::ensureMobileTokensTable();

        $row = self::findTokenRow($token);
        if ($row) {
            Capsule::table('tblsahdevcli_mobile_tokens')
                ->where('id', $row->id)
                ->update(['is_revoked' => 1, 'updated_at' => Carbon::now()]);
        }

        if (!empty($fcmToken)) {
            self::unregisterFcmToken($fcmToken);
        }

        return ['status' => 'success', 'message' => 'Logged out successfully.'];
    }

    /**
     * Register or update an FCM push notification device token for an admin.
     */
    public static function registerFcmToken(
        int $adminId,
        string $fcmToken,
        string $deviceName = 'Android Staff Device',
        string $platform = 'android',
        string $appVersion = '1.0.0',
        ?string $deviceId = null
    ): array {
        SchemaManager::ensureMobileFcmTokensTable();

        $fcmToken = trim($fcmToken);
        if (empty($fcmToken)) {
            return ['status' => 'error', 'message' => 'FCM token is required.'];
        }

        // Deactivate any prior tokens for this same physical device to eliminate duplicate push notifications
        if (!empty($deviceId)) {
            Capsule::table('tblsahdevcli_mobile_fcm_tokens')
                ->where('device_id', $deviceId)
                ->where('fcm_token', '!=', $fcmToken)
                ->update(['is_active' => 0, 'updated_at' => Carbon::now()]);
        }

        $existing = Capsule::table('tblsahdevcli_mobile_fcm_tokens')
            ->where('fcm_token', $fcmToken)
            ->first();

        if ($existing) {
            Capsule::table('tblsahdevcli_mobile_fcm_tokens')
                ->where('fcm_token', $fcmToken)
                ->update([
                    'admin_id'     => $adminId,
                    'device_name'  => $deviceName ?: $existing->device_name,
                    'device_id'    => $deviceId ?: $existing->device_id,
                    'platform'     => $platform ?: $existing->platform,
                    'app_version'  => $appVersion ?: $existing->app_version,
                    'last_seen_at' => Carbon::now(),
                    'is_active'    => 1,
                    'updated_at'   => Carbon::now(),
                ]);
        } else {
            Capsule::table('tblsahdevcli_mobile_fcm_tokens')->insert([
                'admin_id'     => $adminId,
                'fcm_token'    => $fcmToken,
                'device_name'  => $deviceName,
                'device_id'    => $deviceId,
                'platform'     => $platform,
                'app_version'  => $appVersion,
                'last_seen_at' => Carbon::now(),
                'is_active'    => 1,
                'created_at'   => Carbon::now(),
                'updated_at'   => Carbon::now(),
            ]);
        }

        return ['status' => 'success', 'message' => 'FCM token registered successfully.'];
    }

    /**
     * Unregister an FCM push notification device token.
     */
    public static function unregisterFcmToken(string $fcmToken): array
    {
        SchemaManager::ensureMobileFcmTokensTable();

        $fcmToken = trim($fcmToken);
        if (!empty($fcmToken)) {
            Capsule::table('tblsahdevcli_mobile_fcm_tokens')
                ->where('fcm_token', $fcmToken)
                ->update(['is_active' => 0, 'updated_at' => Carbon::now()]);
        }

        return ['status' => 'success', 'message' => 'FCM token unregistered successfully.'];
    }

    /**
     * Check if a pending QR code has been scanned and verified by the mobile phone.
     */
    public static function checkQrStatus(int $tokenId, int $adminId): array
    {
        SchemaManager::ensureMobileTokensTable();

        if ($tokenId <= 0) {
            return ['status' => 'error', 'message' => 'Invalid token ID.'];
        }

        $row = Capsule::table('tblsahdevcli_mobile_tokens')
            ->where('id', $tokenId)
            ->where('admin_id', $adminId)
            ->first();

        if (!$row) {
            return ['status' => 'not_found', 'message' => 'Token not found.'];
        }

        if ($row->is_revoked) {
            return ['status' => 'revoked', 'message' => 'Pairing session was revoked.'];
        }

        // Successfully paired if permanent token assigned and device name updated
        if (strpos($row->token, 'temp_') !== 0 && !empty($row->device_name) && $row->device_name !== 'Pending QR Scan') {
            return [
                'status'      => 'paired',
                'device_name' => $row->device_name,
                'last_ip'     => $row->last_ip ?: 'Unknown',
                'paired_at'   => $row->updated_at ? Carbon::parse($row->updated_at)->toIso8601String() : Carbon::now()->toIso8601String(),
            ];
        }

        if ($row->qr_expires_at && Carbon::parse($row->qr_expires_at)->isPast()) {
            return ['status' => 'expired', 'message' => 'Pairing code has expired.'];
        }

        return ['status' => 'pending'];
    }

    /**
     * Revoke a mobile token by its primary key ID.
     */
    public static function revokeTokenById(int $tokenId, int $adminId, bool $isSuperAdmin = false): bool
    {
        SchemaManager::ensureMobileTokensTable();

        $query = Capsule::table('tblsahdevcli_mobile_tokens')->where('id', $tokenId);
        if (!$isSuperAdmin) {
            $query->where('admin_id', $adminId);
        }

        $affected = $query->update([
            'is_revoked' => 1,
            'updated_at' => Carbon::now(),
        ]);

        return $affected > 0;
    }

    /**
     * List all paired devices for an admin or all admins.
     */
    public static function getPairedDevices(int $adminId, bool $isSuperAdmin = false): array
    {
        SchemaManager::ensureMobileTokensTable();

        $query = Capsule::table('tblsahdevcli_mobile_tokens as mt')
            ->leftJoin('tbladmins as a', 'a.id', '=', 'mt.admin_id')
            ->select([
                'mt.id',
                'mt.admin_id',
                'mt.device_name',
                'mt.device_id',
                'mt.last_ip',
                'mt.last_active_at',
                'mt.is_revoked',
                'mt.created_at',
                'mt.updated_at',
                'a.firstname',
                'a.lastname',
                'a.username',
            ])
            ->where('mt.token', 'not like', 'temp_%'); // Only real authenticated tokens

        if (!$isSuperAdmin) {
            $query->where('mt.admin_id', $adminId);
        }

        $rows = $query->orderBy('mt.last_active_at', 'desc')->get();

        $devices = [];
        foreach ($rows as $r) {
            $adminName = trim(($r->firstname ?? '') . ' ' . ($r->lastname ?? ''));
            if (empty($adminName)) {
                $adminName = $r->username ?? ('Admin #' . $r->admin_id);
            }

            $devices[] = [
                'id'             => (int) $r->id,
                'admin_id'       => (int) $r->admin_id,
                'admin_name'     => $adminName,
                'device_name'    => $r->device_name ?: 'Android Device',
                'last_ip'        => $r->last_ip ?: '—',
                'last_active_at' => $r->last_active_at,
                'created_at'     => $r->created_at,
                'is_revoked'     => (bool) $r->is_revoked,
            ];
        }

        return $devices;
    }

    // ═════════════════════════════════════════════════════════════════════════
    // WHMCS Full Functionality Extensions: Tickets, Clients, Services & Billing
    // ═════════════════════════════════════════════════════════════════════════

    /** Ticket list sorts the app offers (key => [column, direction]); the default is WHMCS's own. */
    private const TICKET_SORTS = [
        'lastreply_asc'  => ['t.lastreply', 'asc'],
        'lastreply_desc' => ['t.lastreply', 'desc'],
        'date_desc'      => ['t.date', 'desc'],
        'date_asc'       => ['t.date', 'asc'],
        'priority'       => ['priority', 'asc'],
    ];

    /**
     * The staff ticket list, as WHMCS admin's Support Tickets page (supporttickets.php) shows it:
     * only tickets in the admin's support departments (none assigned: none, as WHMCS's "You are not
     * assigned to any ticket departments"), merged tickets left out, the same views (Awaiting Reply,
     * All Active, My Flagged, each status from tblticketstatuses, Any) and, by default, the oldest
     * last reply first. `filters` lists those views with their counts, in WHMCS's order, for the app
     * to show as they are.
     *
     * $updatedSince (offline mode's sync, a WHMCS-time 'Y-m-d H:i:s' from an earlier `server_time`) keeps
     * only tickets with a reply (or, where WHMCS has the column, a change) since then; counts stay whole.
     */
    public static function getTickets(int $adminId, string $status = 'all', string $search = '', int $page = 1, int $limit = 25, string $sort = '', string $updatedSince = ''): array
    {
        $serverTime = Carbon::now()->format('Y-m-d H:i:s'); // read first, so nothing between it and the query is missed
        $since = trim($updatedSince) !== '' && strtotime($updatedSince) !== false ? date('Y-m-d H:i:s', strtotime($updatedSince)) : '';
        $page = max(1, $page);
        $limit = max(5, min(100, $limit));
        $offset = ($page - 1) * $limit;

        // 1. WHMCS ticket statuses (tblticketstatuses), in their configured order.
        $whmcsStatuses = [];
        try {
            foreach (Capsule::table('tblticketstatuses')->orderBy('sortorder', 'asc')->get() as $st) {
                $whmcsStatuses[] = [
                    'id'           => (int)$st->id,
                    'title'        => (string)$st->title,
                    'color'        => !empty($st->color) ? (string)$st->color : '#64748b',
                    'showactive'   => !empty($st->showactive),
                    'showawaiting' => !empty($st->showawaiting),
                    'sortorder'    => (int)$st->sortorder,
                ];
            }
        } catch (\Throwable $e) {}
        if (empty($whmcsStatuses)) {
            $whmcsStatuses = [
                ['id' => 1, 'title' => 'Open', 'color' => '#779500', 'showactive' => true, 'showawaiting' => true, 'sortorder' => 1],
                ['id' => 2, 'title' => 'Answered', 'color' => '#000000', 'showactive' => true, 'showawaiting' => false, 'sortorder' => 2],
                ['id' => 3, 'title' => 'Customer-Reply', 'color' => '#ff0000', 'showactive' => true, 'showawaiting' => true, 'sortorder' => 3],
                ['id' => 4, 'title' => 'Closed', 'color' => '#888888', 'showactive' => false, 'showawaiting' => false, 'sortorder' => 4],
                ['id' => 5, 'title' => 'On Hold', 'color' => '#224488', 'showactive' => true, 'showawaiting' => false, 'sortorder' => 5],
                ['id' => 6, 'title' => 'In Progress', 'color' => '#cc0000', 'showactive' => true, 'showawaiting' => false, 'sortorder' => 6],
            ];
        }
        $statusColorMap = [];
        $awaitingTitles = [];
        $activeTitles = [];
        foreach ($whmcsStatuses as $st) {
            $statusColorMap[$st['title']] = $st['color'];
            if ($st['showawaiting']) {
                $awaitingTitles[] = $st['title'];
            }
            if ($st['showactive']) {
                $activeTitles[] = $st['title'];
            }
        }
        $norm = function (string $s): string {
            return strtolower(str_replace([' ', '-'], '_', trim($s)));
        };

        // 2. Which view: awaiting_reply, active, flagged, all, or one status (its title or key).
        $view = $norm($status);
        if ($view === 'awaiting' || $view === 'awaiting_reply') {
            $view = 'awaiting_reply';
        }
        $statusTitle = null;
        if (!in_array($view, ['awaiting_reply', 'active', 'flagged', 'all', ''], true)) {
            foreach ($whmcsStatuses as $st) {
                if ($norm($st['title']) === $view) {
                    $statusTitle = $st['title'];
                    break;
                }
            }
            if ($statusTitle === null) {
                $statusTitle = trim($status);
            }
        }

        $depts = $adminId > 0 ? MobileAccess::departmentIds($adminId) : [];
        $hasMerged = false;
        try {
            $hasMerged = Capsule::schema()->hasColumn('tbltickets', 'merged_ticket_id');
        } catch (\Throwable $e) {}
        // Every ticket WHMCS would list for this admin, before the view and search.
        $base = function () use ($depts, $hasMerged) {
            $q = Capsule::table('tbltickets as t')->whereIn('t.did', $depts ?: [0]);
            if ($hasMerged) {
                $q->where(function ($w) {
                    $w->whereNull('t.merged_ticket_id')->orWhere('t.merged_ticket_id', 0);
                });
            }
            return $q;
        };

        // 3. Counts per view (search does not change them, as in WHMCS's menu).
        $byStatus = [];
        foreach ($base()->select('t.status', Capsule::raw('COUNT(*) as n'))->groupBy('t.status')->get() as $row) {
            $byStatus[(string)$row->status] = (int)$row->n;
        }
        $sumOf = function (array $titles) use ($byStatus): int {
            $n = 0;
            foreach ($titles as $t) {
                $n += $byStatus[$t] ?? 0;
            }
            return $n;
        };
        $flagged = $adminId > 0 ? $base()->where('t.flag', $adminId)->whereIn('t.status', $activeTitles ?: ['']) ->count() : 0;
        $counts = [
            'awaiting_reply' => $sumOf($awaitingTitles),
            'active'         => $sumOf($activeTitles),
            'flagged'        => $flagged,
            'total'          => array_sum($byStatus),
        ];
        $filters = [
            ['key' => 'awaiting_reply', 'label' => 'Awaiting Reply', 'count' => $counts['awaiting_reply']],
            ['key' => 'active', 'label' => 'All Active', 'count' => $counts['active']],
            ['key' => 'flagged', 'label' => 'My Flagged', 'count' => $counts['flagged']],
        ];
        foreach ($whmcsStatuses as $st) {
            $key = $norm($st['title']);
            $counts[$key] = $byStatus[$st['title']] ?? 0;
            $filters[] = ['key' => $key, 'label' => $st['title'], 'count' => $counts[$key], 'color' => $st['color']];
        }
        $filters[] = ['key' => 'all', 'label' => 'Any Status', 'count' => $counts['total']];

        if (!$depts) {
            return [
                'status'   => 'success',
                'tickets'  => [],
                'statuses' => $whmcsStatuses,
                'counts'   => $counts,
                'filters'  => $filters,
                'sort'     => 'lastreply_asc',
                'notice'   => 'You are not assigned to any ticket departments in WHMCS. An administrator can add them under Configuration > Manage Admins.',
                'page'     => 1,
                'limit'    => $limit,
                'total'    => 0,
            ];
        }

        // 4. The page of tickets.
        $q = $base()
            ->leftJoin('tblticketdepartments as d', 't.did', '=', 'd.id')
            ->select(['t.id', 't.tid', 't.did', 't.userid', 't.name', 't.email', 't.title', 't.status', 't.urgency', 't.flag', 't.date', 't.lastreply', 'd.name as dept_name']);
        if ($view === 'awaiting_reply') {
            $q->whereIn('t.status', $awaitingTitles ?: ['']);
        } elseif ($view === 'active') {
            $q->whereIn('t.status', $activeTitles ?: ['']);
        } elseif ($view === 'flagged') {
            $q->where('t.flag', $adminId)->whereIn('t.status', $activeTitles ?: ['']);
        } elseif ($statusTitle !== null) {
            $q->where('t.status', $statusTitle);
        }

        if ($since !== '') {
            $hasUpdatedAt = false;
            try {
                $hasUpdatedAt = Capsule::schema()->hasColumn('tbltickets', 'updated_at');
            } catch (\Throwable $e) {}
            // shortcut: without tbltickets.updated_at a status-only change waits for the ticket's next reply.
            $q->where(function ($w) use ($since, $hasUpdatedAt) {
                $w->where('t.lastreply', '>=', $since);
                if ($hasUpdatedAt) {
                    $w->orWhere('t.updated_at', '>=', $since);
                }
            });
        }

        $search = trim($search);
        if ($search !== '') {
            $like = '%' . $search . '%';
            $q->where(function ($sub) use ($like) {
                $sub->where('t.tid', 'like', $like)
                    ->orWhere('t.title', 'like', $like)
                    ->orWhere('t.name', 'like', $like)
                    ->orWhere('t.email', 'like', $like);
            });
        }

        $total = (clone $q)->count();
        $sortKey = isset(self::TICKET_SORTS[$sort]) ? $sort : 'lastreply_asc';
        [$column, $direction] = self::TICKET_SORTS[$sortKey];
        if ($column === 'priority') {
            $q->orderByRaw("CASE t.urgency WHEN 'High' THEN 0 WHEN 'Medium' THEN 1 ELSE 2 END")->orderBy('t.lastreply', 'asc');
        } else {
            $q->orderBy($column, $direction);
        }
        $rows = $q->orderBy('t.id', 'desc')->offset($offset)->limit($limit)->get();

        // Who each ticket is assigned to, and the AI insight the WHMCS ticket list shows (Ticket AI permission only).
        $assignees = [];
        $flags = array_values(array_unique(array_filter(array_map(fn ($r) => (int) $r->flag, $rows->all()))));
        if ($flags) {
            foreach (Capsule::table('tbladmins')->whereIn('id', $flags)->get(['id', 'firstname', 'lastname', 'username']) as $a) {
                $assignees[(int) $a->id] = html_entity_decode(trim($a->firstname . ' ' . $a->lastname) ?: (string) $a->username, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            }
        }
        $insights = [];
        try {
            if ($adminId > 0 && PermissionService::hasPermission($adminId, PermissionService::PERM_TICKET_AI)) {
                require_once __DIR__ . '/TicketInsights.php';
                $insights = TicketInsights::forTickets(array_map(fn ($r) => (int) $r->id, $rows->all()));
            }
        } catch (\Throwable $e) {} // the list still loads without insights

        $tickets = [];
        foreach ($rows as $r) {
            $clientName = trim((string)$r->name);
            if ($clientName === '' && $r->userid > 0) {
                $cl = Capsule::table('tblclients')->where('id', $r->userid)->first(['firstname', 'lastname']);
                if ($cl) {
                    $clientName = trim($cl->firstname . ' ' . $cl->lastname);
                }
            }
            $isAwaiting = in_array($r->status, $awaitingTitles, true);
            $tickets[] = [
                'id'                => (int) $r->id,
                'tid'               => $r->tid,
                'client_id'         => (int) $r->userid,
                'client_name'       => html_entity_decode((string)($clientName ?: ($r->email ?: 'Client')), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                'client_email'      => $r->email,
                'department'        => html_entity_decode((string)($r->dept_name ?: 'Support'), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                'dept_id'           => (int) $r->did,
                'title'             => html_entity_decode((string)$r->title, ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                'status'            => $r->status,
                'status_color'      => $statusColorMap[$r->status] ?? ($isAwaiting ? '#ef4444' : '#64748b'),
                'is_awaiting_reply' => $isAwaiting,
                'priority'          => $r->urgency ?: 'Medium',
                'flag'              => (int) ($r->flag ?? 0),
                'assigned_staff'    => $assignees[(int) $r->flag] ?? '',
                'insight'           => $insights[(int) $r->id] ?? null,
                'last_reply'        => $r->lastreply ? Carbon::parse($r->lastreply)->diffForHumans() : 'Never',
                'last_reply_at'     => $r->lastreply ? Carbon::parse($r->lastreply)->toIso8601String() : '',
                'created_at'        => $r->date ? Carbon::parse($r->date)->format('M d, Y g:i A') : '',
            ];
        }

        return [
            'status'   => 'success',
            'tickets'  => $tickets,
            'statuses' => $whmcsStatuses,
            'counts'   => $counts,
            'filters'  => $filters,
            'sort'     => $sortKey,
            'page'     => $page,
            'limit'    => $limit,
            'total'    => $total,
            'server_time' => $serverTime, // the next sync's updated_since
        ];
    }

    /**
     * Fetch complete ticket details, client card, and entire chronological conversation thread.
     */
    public static function getTicketDetails(int $adminId, int $ticketId): array
    {
        $ticket = Capsule::table('tbltickets as t')
            ->leftJoin('tblticketdepartments as d', 't.did', '=', 'd.id')
            ->where('t.id', $ticketId)
            ->select([
                't.*',
                'd.name as dept_name',
            ])
            ->first();

        if (!$ticket) {
            return ['status' => 'error', 'message' => 'Ticket not found.'];
        }

        $clientName = trim((string)$ticket->name);
        $clientEmail = $ticket->email;
        $clientCompany = '';
        if ($ticket->userid > 0) {
            $cl = Capsule::table('tblclients')->where('id', $ticket->userid)->first();
            if ($cl) {
                $clientName = trim($cl->firstname . ' ' . $cl->lastname);
                $clientEmail = $cl->email;
                $clientCompany = $cl->companyname ?: '';
            }
        }

        // 1. Initial ticket opening message
        $thread = [];
        $thread[] = [
            'id'          => 0,
            'type'        => 'client',
            'sender_name' => html_entity_decode((string)($clientName ?: 'Client'), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
            'date'        => $ticket->date ? Carbon::parse($ticket->date)->format('M d, Y g:i A') : '',
            'time_ago'    => $ticket->date ? Carbon::parse($ticket->date)->diffForHumans() : '',
            'message'     => html_entity_decode(strip_tags((string)$ticket->message, '<br><p><a><b><strong><i><em><ul><ol><li><code><pre>'), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
            'is_staff'    => false,
            'is_note'     => false,
            'images'      => TicketPictures::names('t', $ticket), // 6.10.94: read with mobile_ticket_image
            'raw_date'    => $ticket->date,
        ];

        // 2. Fetch replies
        $replies = Capsule::table('tblticketreplies')
            ->where('tid', $ticketId)
            ->orderBy('date', 'asc')
            ->get();

        foreach ($replies as $rep) {
            $isStaff = !empty($rep->admin);
            $sName = $isStaff ? $rep->admin : ($rep->name ?: $clientName);
            $thread[] = [
                'id'          => (int) $rep->id,
                'type'        => $isStaff ? 'staff' : 'client',
                'sender_name' => html_entity_decode((string)$sName, ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                'date'        => $rep->date ? Carbon::parse($rep->date)->format('M d, Y g:i A') : '',
                'time_ago'    => $rep->date ? Carbon::parse($rep->date)->diffForHumans() : '',
                'message'     => html_entity_decode(strip_tags((string)$rep->message, '<br><p><a><b><strong><i><em><ul><ol><li><code><pre>'), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                'is_staff'    => $isStaff,
                'is_note'     => false,
                'images'      => TicketPictures::names('r', $rep),
                'raw_date'    => $rep->date,
            ];
        }

        // 3. Fetch private admin notes
        $notes = Capsule::table('tblticketnotes')
            ->where('ticketid', $ticketId)
            ->orderBy('date', 'asc')
            ->get();

        foreach ($notes as $note) {
            $sName = $note->admin ? "Staff Note ({$note->admin})" : "Internal Staff Note";
            $thread[] = [
                'id'          => (int) $note->id,
                'type'        => 'note',
                'sender_name' => html_entity_decode((string)$sName, ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                'date'        => $note->date ? Carbon::parse($note->date)->format('M d, Y g:i A') : '',
                'time_ago'    => $note->date ? Carbon::parse($note->date)->diffForHumans() : '',
                'message'     => html_entity_decode(strip_tags((string)$note->message, '<br><p><a><b><strong><i><em><ul><ol><li><code><pre>'), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                'is_staff'    => true,
                'is_note'     => true,
                'images'      => TicketPictures::names('n', $note),
                'raw_date'    => $note->date,
            ];
        }

        // Sort thread chronologically
        usort($thread, function ($a, $b) {
            return strcmp((string)($a['raw_date'] ?? ''), (string)($b['raw_date'] ?? ''));
        });

        // Departments for transfer
        $departments = Capsule::table('tblticketdepartments')->select(['id', 'name'])->get();

        // Dynamic statuses from tblticketstatuses
        $whmcsStatuses = [];
        $awaitingStatusTitles = [];
        $statusColorMap = [];
        try {
            $statusRows = Capsule::table('tblticketstatuses')
                ->orderBy('sortorder', 'asc')
                ->get();
            foreach ($statusRows as $st) {
                $whmcsStatuses[] = [
                    'id'           => (int)$st->id,
                    'title'        => (string)$st->title,
                    'color'        => !empty($st->color) ? (string)$st->color : '#64748b',
                    'showactive'   => !empty($st->showactive),
                    'showawaiting' => !empty($st->showawaiting),
                    'sortorder'    => (int)$st->sortorder,
                ];
                $statusColorMap[$st->title] = !empty($st->color) ? (string)$st->color : '#64748b';
                if (!empty($st->showawaiting)) {
                    $awaitingStatusTitles[] = $st->title;
                }
            }
        } catch (\Throwable $e) {}

        if (empty($whmcsStatuses)) {
            $whmcsStatuses = [
                ['id' => 1, 'title' => 'Open', 'color' => '#779500', 'showactive' => true, 'showawaiting' => true, 'sortorder' => 1],
                ['id' => 2, 'title' => 'Customer-Reply', 'color' => '#ff0000', 'showactive' => true, 'showawaiting' => true, 'sortorder' => 2],
                ['id' => 3, 'title' => 'In Progress', 'color' => '#990000', 'showactive' => true, 'showawaiting' => false, 'sortorder' => 3],
                ['id' => 4, 'title' => 'On Hold', 'color' => '#224488', 'showactive' => true, 'showawaiting' => false, 'sortorder' => 4],
                ['id' => 5, 'title' => 'Answered', 'color' => '#000000', 'showactive' => true, 'showawaiting' => false, 'sortorder' => 5],
                ['id' => 6, 'title' => 'Closed', 'color' => '#888888', 'showactive' => false, 'showawaiting' => false, 'sortorder' => 6],
            ];
            $awaitingStatusTitles = ['Customer-Reply', 'Open'];
        }

        // Active staff list for assignment
        $staffList = [];
        try {
            $adminRows = Capsule::table('tbladmins')
                ->where('disabled', 0)
                ->select(['id', 'firstname', 'lastname', 'username'])
                ->get();
            foreach ($adminRows as $a) {
                $staffList[] = [
                    'id'   => (int)$a->id,
                    'name' => trim($a->firstname . ' ' . $a->lastname) ?: $a->username,
                ];
            }
        } catch (\Throwable $e) {}

        // Assigned staff name
        $assignedStaff = 'Unassigned';
        if (!empty($ticket->flag)) {
            $adm = Capsule::table('tbladmins')->where('id', $ticket->flag)->first(['firstname', 'lastname', 'username']);
            if ($adm) {
                $assignedStaff = trim($adm->firstname . ' ' . $adm->lastname) ?: $adm->username;
            }
        }

        $isAwaiting = in_array($ticket->status, $awaitingStatusTitles, true);
        $color = $statusColorMap[$ticket->status] ?? ($isAwaiting ? '#ef4444' : '#64748b');

        return [
            'status'      => 'success',
            'ticket'      => [
                'id'                => (int) $ticket->id,
                'tid'               => $ticket->tid,
                'subject'           => html_entity_decode((string)$ticket->title, ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                'status'            => $ticket->status,
                'status_color'      => $color,
                'is_awaiting_reply' => $isAwaiting,
                'priority'          => $ticket->urgency ?: 'Medium',
                'department'        => html_entity_decode((string)($ticket->dept_name ?: 'Support'), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                'dept_id'           => (int) $ticket->did,
                'flag'              => (int) ($ticket->flag ?? 0),
                'assigned_staff'    => html_entity_decode((string)$assignedStaff, ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                'client_id'         => (int) $ticket->userid,
                'client_name'       => html_entity_decode((string)$clientName, ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                'client_email'      => $clientEmail,
                'company'           => html_entity_decode((string)$clientCompany, ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                'created_at'        => $ticket->date ? Carbon::parse($ticket->date)->format('M d, Y g:i A') : '',
                'last_reply'        => $ticket->lastreply ? Carbon::parse($ticket->lastreply)->diffForHumans() : '',
            ],
            'thread'      => $thread,
            'departments' => $departments,
            'statuses'    => $whmcsStatuses,
            'staff_list'  => $staffList,
            'priorities'  => ['Low', 'Medium', 'High', 'Critical'],
            'signature'   => self::adminSignature($adminId), // added below each reply when sent
            'can_send_images' => ClientAiImages::available(), // 6.10.94: pictures with a reply or note
        ];
    }

    /** The admin's WHMCS signature (My Account > Signature), as plain text; '' when none. */
    private static function adminSignature(int $adminId): string
    {
        try {
            if (!Capsule::schema()->hasColumn('tbladmins', 'signature')) {
                return '';
            }
            $sig = (string) Capsule::table('tbladmins')->where('id', $adminId)->value('signature');
            return trim(html_entity_decode($sig, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        } catch (\Throwable $e) {
            return '';
        }
    }

    /**
     * Submit a staff reply or private internal note to a ticket, through WHMCS (AddTicketReply /
     * AddTicketNote) as the paired admin, so WHMCS hooks, the client email and the activity log run.
     *
     * $basedOnReplyId (a reply queued in the app's offline mode: the last reply the phone had seen, 0 for
     * the opening message) turns on the owner's conflict rule: when a newer reply, or another admin's
     * note, arrived after it, or the ticket was closed or merged, the text is saved as a private note and
     * the answer says `saved_as_note`. The same text already there from this admin (a retry whose first
     * answer was lost) is not saved again: the answer says `already_sent`.
     */
    public static function replyTicket(int $adminId, int $ticketId, string $message, bool $isNote = false, ?string $newStatus = null, ?int $basedOnReplyId = null, array $images = []): array
    {
        $message = ChatService::cleanInputText(trim($message));
        if ($message === '' && $images) {
            $message = ChatImages::ONLY_PICTURES;
        }
        if (empty($message)) {
            return ['status' => 'error', 'message' => 'Reply message cannot be empty.'];
        }

        $ticket = Capsule::table('tbltickets')->where('id', $ticketId)->first();
        if (!$ticket) {
            return ['status' => 'error', 'message' => 'Ticket not found.'];
        }

        $admin = Capsule::table('tbladmins')->where('id', $adminId)->first(['firstname', 'lastname', 'username']);
        $adminName = $admin ? trim($admin->firstname . ' ' . $admin->lastname) : 'Support Specialist';
        if (empty($adminName) && $admin) {
            $adminName = $admin->username;
        }

        $pics = $images ? TicketPictures::attachments($images) : ['attachments' => '', 'error' => ''];
        if ($pics['error'] !== '') {
            return ['status' => 'error', 'message' => $pics['error']];
        }
        $attach = $pics['attachments'] !== '' ? ['attachments' => $pics['attachments']] : [];
        // WHMCS leaves out a file type its settings do not allow without an error, so the saved row is read back.
        $kept = static function (string $kind, int $id) use ($attach): array {
            if (!$attach) {
                return [];
            }
            $row = Capsule::table(TicketPictures::KINDS[$kind][0])->where('id', $id)->first();
            $names = $row ? TicketPictures::names($kind, $row) : [];
            return ['images' => $names] + (!$names ? ['pictures_missing' => true] : []);
        };

        $savedAsNote = '';
        if ($basedOnReplyId !== null) {
            $check = self::offlineReplyCheck($ticket, max(0, $basedOnReplyId), $message, $adminName);
            if ($check['already']) {
                return [
                    'status'       => 'success',
                    'already_sent' => true,
                    'message_id'   => $check['already']['id'],
                    'is_note'      => $check['already']['is_note'],
                    'saved_as_note' => $check['already']['is_note'] && !$isNote,
                    'admin'        => $adminName,
                    'date'         => Carbon::now()->format('M d, Y g:i A'),
                ];
            }
            $ticketId = $check['ticket_id'];
            if ($check['reason'] !== '' && !$isNote) {
                $savedAsNote = $check['reason'];
                $isNote = true;
                $message = $check['note_lead'] . "\n\n" . $message;
            }
        }

        // WHMCS answers these two without the new row's ID; the app only uses it to key the new bubble.
        if ($isNote) {
            $res = MobileAccess::runAs('AddTicketNote', ['ticketid' => $ticketId, 'message' => $message, 'markdown' => true] + $attach, $adminId);
            if (($res['result'] ?? '') !== 'success') {
                return ['status' => 'error', 'error_code' => 'failed', 'message' => 'WHMCS did not save the note: ' . MobileAccess::apiMessage($res)];
            }

            $out = [
                'status'     => 'success',
                'message_id' => (int) Capsule::table('tblticketnotes')->where('ticketid', $ticketId)->orderBy('id', 'desc')->value('id'),
                'is_note'    => true,
                'admin'      => $adminName,
                'date'       => Carbon::now()->format('M d, Y g:i A'),
            ];
            $out += $kept('n', $out['message_id']);
            if ($savedAsNote !== '') {
                $out['saved_as_note'] = true;
                $out['reason'] = $savedAsNote; // newer_reply, closed or merged
                $out['ticket_id'] = $ticketId;
            }

            return $out;
        }

        // Public Staff Reply. WHMCS adds the admin's signature (My Account) below replies made on the
        // ticket page; AddTicketReply does not, so add it here unless staff already typed it.
        $signature = self::adminSignature($adminId);
        if ($signature !== '' && strpos($message, $signature) === false) {
            $message .= "\n\n" . $signature;
        }
        $status = $newStatus ?: 'Answered';
        $params = [
            'ticketid'      => $ticketId,
            'message'       => $message,
            // 6.9.25: the full name, as on replies typed on the ticket page (WHMCS keeps this text on the reply).
            'adminusername' => $admin ? $adminName : '',
            'markdown'      => true, // the app's reply box writes Markdown, like the WHMCS editor
            'status'        => $status,
        ];
        $res = MobileAccess::runAs('AddTicketReply', $params + $attach, $adminId);
        if (($res['result'] ?? '') !== 'success') {
            return ['status' => 'error', 'error_code' => 'failed', 'message' => 'WHMCS did not send the reply: ' . MobileAccess::apiMessage($res)];
        }
        $replyId = (int) Capsule::table('tblticketreplies')->where('tid', $ticketId)->orderBy('id', 'desc')->value('id');

        return $kept('r', $replyId) + [
            'status'     => 'success',
            'message_id' => $replyId,
            'is_note'    => false,
            'admin'      => $adminName,
            'new_status' => $status,
            'date'       => Carbon::now()->format('M d, Y g:i A'),
        ];
    }

    /**
     * replyTicket's conflict rule for a reply queued offline, based on reply $basedOn (0: the opening message).
     * Newer means a reply with a higher id, or a note dated after that reply by another admin (the staff
     * member's own notes, queued before this reply, do not count). The ticket a merged one went into gets
     * the note. Returns the earlier copy when the same text from this admin is already there.
     */
    private static function offlineReplyCheck(object $ticket, int $basedOn, string $message, string $adminName): array
    {
        $ticketId = (int) $ticket->id;
        $mergedInto = (int) ($ticket->merged_ticket_id ?? 0);
        $basisDate = (string) $ticket->date;
        if ($basedOn > 0) {
            $basisDate = (string) (Capsule::table('tblticketreplies')->where('tid', $ticketId)->where('id', $basedOn)->value('date') ?: $basisDate);
        }
        $newerReplies = Capsule::table('tblticketreplies')->where('tid', $ticketId)->where('id', '>', $basedOn)->orderBy('id')->get(['id', 'admin', 'message']);
        $newerNotes = Capsule::table('tblticketnotes')->where('ticketid', $mergedInto ?: $ticketId)->where('date', '>', $basisDate)->orderBy('id')->get(['id', 'admin', 'message']);

        $plain = function ($s): string {
            return trim(html_entity_decode((string) $s, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        };
        $text = $plain($message);
        $mine = function ($row) use ($plain, $adminName): bool {
            return $plain($row->admin ?? '') === $plain($adminName);
        };
        foreach ([[$newerReplies, false], [$newerNotes, true]] as [$rows, $isNote]) {
            foreach ($rows as $row) {
                if ($text !== '' && $mine($row) && strpos($plain($row->message), $text) !== false) {
                    return ['already' => ['id' => (int) $row->id, 'is_note' => $isNote], 'reason' => '', 'note_lead' => '', 'ticket_id' => $ticketId];
                }
            }
        }

        $reason = '';
        $lead = '';
        if ($mergedInto > 0) {
            $reason = 'merged';
            $lead = 'Written offline, not sent because the ticket was merged into #' . (string) (Capsule::table('tbltickets')->where('id', $mergedInto)->value('tid') ?: $mergedInto) . '.';
        } elseif (strcasecmp((string) $ticket->status, 'Closed') === 0) {
            $reason = 'closed';
            $lead = 'Written offline, not sent because the ticket was closed.';
        } else {
            $othersNotes = array_filter($newerNotes->all(), function ($n) use ($mine) { return !$mine($n); });
            if (count($newerReplies) > 0 || $othersNotes) {
                $reason = 'newer_reply';
                $lead = 'Written offline, not sent because a newer reply arrived.';
            }
        }

        return ['already' => null, 'reason' => $reason, 'note_lead' => $lead, 'ticket_id' => $mergedInto ?: $ticketId];
    }

    /**
     * Create a new ticket on behalf of a client from the mobile app, through WHMCS OpenTicket as the
     * paired admin. A WHMCS refusal is the answer; nothing is written around it.
     */
    public static function createTicket(int $adminId, int $clientId, int $deptId, string $subject, string $message, string $priority = 'Medium', string $serviceRef = ''): array
    {
        $subject = ChatService::cleanInputText(trim($subject));
        $message = ChatService::cleanInputText(trim($message));
        if (empty($subject) || empty($message)) {
            return ['status' => 'error', 'message' => 'Subject and message are required.'];
        }

        $client = Capsule::table('tblclients')->where('id', $clientId)->first();
        if (!$client) {
            return ['status' => 'error', 'message' => 'Client not found.'];
        }

        // The related service or domain ("S12" / "D7", as WHMCS keeps it), only the client's own.
        $related = [];
        $serviceRef = strtoupper(trim($serviceRef));
        if ($serviceRef !== '') {
            $owned = preg_match('/^([SD])(\d+)$/', $serviceRef, $m) && ($m[1] === 'S'
                ? Capsule::table('tblhosting')->where('id', (int) $m[2])->where('userid', $clientId)->exists()
                : Capsule::table('tbldomains')->where('id', (int) $m[2])->where('userid', $clientId)->exists());
            if (!$owned) {
                return ['status' => 'error', 'error_code' => 'invalid', 'message' => 'Choose one of the client\'s services or domains.'];
            }
            $related = $m[1] === 'S' ? ['serviceid' => (int) $m[2]] : ['domainid' => (int) $m[2]];
        }

        // As on WHMCS's Open New Ticket page: the admin's signature below the message.
        $signature = self::adminSignature($adminId);
        if ($signature !== '' && strpos($message, $signature) === false) {
            $message .= "\n\n" . $signature;
        }

        $res = MobileAccess::runAs('OpenTicket', [
            'clientid' => $clientId,
            'deptid'   => $deptId > 0 ? $deptId : 1,
            'subject'  => $subject,
            'message'  => $message,
            'priority' => $priority,
            'admin'    => true,
            'markdown' => true, // the app's message box writes Markdown, like the WHMCS editor
        ] + $related, $adminId);
        if (($res['result'] ?? '') !== 'success') {
            return ['status' => 'error', 'error_code' => 'failed', 'message' => 'WHMCS did not open the ticket: ' . MobileAccess::apiMessage($res)];
        }

        return [
            'status'    => 'success',
            'ticket_id' => (int)($res['id'] ?? $res['ticketid'] ?? 0),
            'tid'       => $res['tid'] ?? '',
        ];
    }

    /**
     * The ticket AI for the staff app: the same as the WHMCS ticket panel (MobileTicketAi). Kept with
     * its old arguments for callers of this method; mobile_ticket_ai_analyze calls MobileTicketAi.
     */
    public static function analyzeTicketAi(
        int $adminId,
        int $ticketId,
        string $tone = 'Professional',
        string $intent = 'auto',
        int $intensity = 3,
        string $customInstruction = '',
        string $modelOverride = '',
        string $technicalContext = '',
        bool $feedSummary = true,
        bool $includeNotes = true,
        bool $includeTools = true,
        string $rewriteDraft = '',
        bool $scoreDraft = false
    ): array {
        require_once __DIR__ . '/MobileTicketAi.php';
        return MobileTicketAi::handle($adminId, [
            'ticket_id'           => $ticketId,
            'tone'                => $tone,
            'intent'              => $intent,
            'intensity'           => $intensity,
            'instruction'         => $customInstruction,
            'technical_context'   => $technicalContext,
            'use_summary'         => $feedSummary ? '1' : '0',
            'include_admin_notes' => $includeNotes ? '1' : '0',
            'include_tools'       => $includeTools ? '1' : '0',
            'rewrite_draft'       => $rewriteDraft,
        ]);
    }

    /**
     * Update ticket priority, status, department, or assigned staff, through WHMCS UpdateTicket as
     * the paired admin. Flag 0 (or less) removes the assignment.
     */
    public static function updateTicketStatus(
        int $adminId,
        int $ticketId,
        ?string $status = null,
        ?string $priority = null,
        ?int $deptId = null,
        ?int $flag = null
    ): array
    {
        // 'updated' keeps the tbltickets column names it has always listed (status, urgency, did, flag).
        $params = [];
        $updated = [];
        if ($status !== null && !empty($status)) {
            $params['status'] = $status;
            $updated[] = 'status';
        }
        if ($priority !== null && !empty($priority)) {
            $params['priority'] = $priority;
            $updated[] = 'urgency';
        }
        if ($deptId !== null && $deptId > 0) {
            $params['deptid'] = $deptId;
            $updated[] = 'did';
        }
        if ($flag !== null) {
            $params += $flag > 0 ? ['flag' => (int) $flag] : ['removeFlag' => true];
            $updated[] = 'flag';
        }

        if (!empty($params)) {
            $res = MobileAccess::runAs('UpdateTicket', ['ticketid' => $ticketId] + $params, $adminId);
            if (($res['result'] ?? '') !== 'success') {
                return ['status' => 'error', 'error_code' => 'failed', 'message' => 'WHMCS did not update the ticket: ' . MobileAccess::apiMessage($res)];
            }

            if (function_exists('logActivity')) {
                logActivity("Ticket #{$ticketId} updated via Sahdev Mobile App by Admin ID {$adminId}");
            }
        }

        return ['status' => 'success', 'updated' => $updated];
    }

    /**
     * Fetch WHMCS client list with quick metrics (services, tickets, unpaid invoices).
     */
    /** List sorts the app offers: key => [[column, direction], ...]. The first key is the default. */
    private const LIST_SORTS = [
        'clients'  => [
            'newest'  => [['c.id', 'desc']],
            'oldest'  => [['c.id', 'asc']],
            'name'    => [['c.firstname', 'asc'], ['c.lastname', 'asc']],
            'company' => [['c.companyname', 'asc'], ['c.firstname', 'asc']],
        ],
        'services' => [
            'newest'   => [['h.id', 'desc']],
            'next_due' => [['h.nextduedate', 'asc']],
            'domain'   => [['h.domain', 'asc']],
            'amount'   => [['h.amount', 'desc']],
        ],
        'invoices' => [
            'newest'      => [['inv.id', 'desc']],
            'due_soonest' => [['inv.duedate', 'asc']],
            'due_latest'  => [['inv.duedate', 'desc']],
            'total_high'  => [['inv.total', 'desc']],
        ],
    ];

    /** Orders a list query by a known sort key only (no free-form ORDER BY from the phone). */
    private static function applyListSort($q, string $list, string $sort)
    {
        $sorts = self::LIST_SORTS[$list];
        foreach ($sorts[$sort] ?? reset($sorts) as [$column, $direction]) {
            $q->orderBy($column, $direction);
        }
        return $q;
    }

    public static function getClientsList(int $adminId, string $search = '', string $status = 'all', int $page = 1, int $limit = 25, string $sort = ''): array
    {
        $page = max(1, $page);
        $limit = max(5, min(100, $limit));
        $offset = ($page - 1) * $limit;

        $q = Capsule::table('tblclients as c')
            ->select([
                'c.id',
                'c.firstname',
                'c.lastname',
                'c.companyname',
                'c.email',
                'c.phonenumber',
                'c.status',
                'c.datecreated',
            ]);

        $search = trim($search);
        if (!empty($search)) {
            $q->where(function ($sub) use ($search) {
                $sub->where('c.firstname', 'like', "%{$search}%")
                    ->orWhere('c.lastname', 'like', "%{$search}%")
                    ->orWhere('c.email', 'like', "%{$search}%")
                    ->orWhere('c.companyname', 'like', "%{$search}%");
                if (is_numeric($search)) {
                    $sub->orWhere('c.id', '=', (int)$search);
                }
            });
        }

        if ($status !== 'all' && !empty($status)) {
            $q->where('c.status', ucfirst(strtolower($status)));
        }

        $total = $q->count();
        $rows = self::applyListSort($q, 'clients', $sort)->orderBy('c.id', 'desc')->offset($offset)->limit($limit)->get();

        $clients = [];
        foreach ($rows as $r) {
            $servCount = Capsule::table('tblhosting')->where('userid', $r->id)->where('domainstatus', 'Active')->count();
            $tickCount = Capsule::table('tbltickets')->where('userid', $r->id)->whereIn('status', ['Open', 'Customer-Reply', 'In Progress'])->count();
            $invUnpaid = Capsule::table('tblinvoices')->where('userid', $r->id)->where('status', 'Unpaid')->count();

            $clients[] = [
                'id'             => (int) $r->id,
                'name'           => trim($r->firstname . ' ' . $r->lastname),
                'company'        => $r->companyname ?: 'Individual',
                'email'          => $r->email,
                'phone'          => $r->phonenumber ?: '—',
                'status'         => $r->status,
                'created_at'     => $r->datecreated ? Carbon::parse($r->datecreated)->format('M d, Y') : '',
                'active_services'=> $servCount,
                'open_tickets'   => $tickCount,
                'unpaid_invoices'=> $invUnpaid,
            ];
        }

        return [
            'status'  => 'success',
            'clients' => $clients,
            'page'    => $page,
            'limit'   => $limit,
            'total'   => $total,
        ];
    }

    /**
     * Fetch full WHMCS client profile with active services, open tickets, and unpaid invoices.
     */
    public static function getClientProfile(int $adminId, int $clientId): array
    {
        $client = Capsule::table('tblclients')->where('id', $clientId)->first();
        if (!$client) {
            return ['status' => 'error', 'message' => 'Client not found.'];
        }

        // Active products / hosting
        $services = Capsule::table('tblhosting as h')
            ->join('tblproducts as p', 'h.packageid', '=', 'p.id')
            ->where('h.userid', $clientId)
            ->select([
                'h.id',
                'h.userid',
                'h.domain',
                'h.domainstatus',
                'h.billingcycle',
                'h.amount',
                'h.nextduedate',
                'h.regdate',
                'h.paymentmethod',
                'h.dedicatedip',
                'h.username',
                'p.name as product_name',
            ])
            ->orderBy('h.id', 'desc')
            ->get();

        // Tickets
        $tickets = Capsule::table('tbltickets')
            ->where('userid', $clientId)
            ->select(['id', 'tid', 'title', 'status', 'urgency', 'lastreply'])
            ->orderBy('lastreply', 'desc')
            ->limit(20)
            ->get();

        // Invoices
        $invoices = Capsule::table('tblinvoices')
            ->where('userid', $clientId)
            ->select(['id', 'invoicenum', 'date', 'duedate', 'total', 'status'])
            ->orderBy('id', 'desc')
            ->limit(20)
            ->get();

        $unpaidSum = Capsule::table('tblinvoices')
            ->where('userid', $clientId)
            ->where('status', 'Unpaid')
            ->sum('total');

        // Staff notes for this client
        $notes = [];
        try {
            $noteRows = Capsule::table('tblnotes as n')
                ->leftJoin('tbladmins as a', 'n.adminid', '=', 'a.id')
                ->where('n.userid', $clientId)
                ->select([
                    'n.id', 'n.note', 'n.created', 'n.adminid',
                    Capsule::raw("CONCAT(a.firstname, ' ', a.lastname) as admin_name")
                ])
                ->orderBy('n.id', 'desc')
                ->limit(20)
                ->get();
            foreach ($noteRows as $nr) {
                $notes[] = [
                    'id'         => (int)$nr->id,
                    'note'       => (string)$nr->note,
                    'admin_name' => trim((string)$nr->admin_name) ?: 'Staff',
                    'date'       => !empty($nr->created) ? Carbon::parse($nr->created)->format('M d, Y g:i A') : '',
                ];
            }
        } catch (\Throwable $e) {}

        return [
            'status'   => 'success',
            'client'   => [
                'id'          => (int) $client->id,
                'name'        => trim($client->firstname . ' ' . $client->lastname),
                'company'     => $client->companyname ?: 'Individual',
                'email'       => $client->email,
                'phone'       => $client->phonenumber ?: '—',
                'address'     => trim(($client->address1 ?? '') . ' ' . ($client->city ?? '') . ', ' . ($client->state ?? '') . ' ' . ($client->country ?? '')),
                'credit'      => number_format((float)($client->credit ?? 0), 2),
                'status'      => $client->status,
                'created_at'  => $client->datecreated ? Carbon::parse($client->datecreated)->format('M d, Y') : '',
                'unpaid_total'=> number_format((float)$unpaidSum, 2),
                'credit_display'       => self::money($client->credit ?? 0, (int) ($client->currency ?? 0)),
                'unpaid_total_display' => self::money($unpaidSum, (int) ($client->currency ?? 0)),
            ],
            'services' => self::withMoney($services, 'amount', (int) ($client->currency ?? 0)),
            'tickets'  => $tickets,
            'invoices' => self::withMoney($invoices, 'total', (int) ($client->currency ?? 0)),
            'notes'    => $notes,
        ];
    }

    /**
     * Fetch WHMCS services and hosting accounts with domain, package, client, and status.
     */
    public static function getServicesList(int $adminId, string $search = '', string $status = 'all', int $page = 1, int $limit = 25, string $sort = ''): array
    {
        $page = max(1, $page);
        $limit = max(5, min(100, $limit));
        $offset = ($page - 1) * $limit;

        $q = Capsule::table('tblhosting as h')
            ->join('tblproducts as p', 'h.packageid', '=', 'p.id')
            ->leftJoin('tblclients as c', 'h.userid', '=', 'c.id')
            ->leftJoin('tblservers as s', 'h.server', '=', 's.id')
            ->select([
                'h.id',
                'h.userid',
                'h.domain',
                'h.domainstatus',
                'h.billingcycle',
                'h.amount',
                'h.nextduedate',
                'h.regdate',
                'h.paymentmethod',
                'h.dedicatedip',
                'h.username',
                'h.server as server_id',
                'h.diskusage',
                'h.disklimit',
                'h.bwusage',
                'h.bwlimit',
                'p.name as product_name',
                'p.servertype as product_servertype',
                'c.firstname',
                'c.lastname',
                'c.companyname',
                'c.email as client_email',
                'c.currency as client_currency',
                's.name as server_name',
                's.ipaddress as server_ip',
                's.hostname as server_hostname',
                's.nameserver1',
                's.nameserver2',
                's.type as server_type',
            ]);

        $search = trim($search);
        if (!empty($search)) {
            $q->where(function ($sub) use ($search) {
                $sub->where('h.domain', 'like', "%{$search}%")
                    ->orWhere('p.name', 'like', "%{$search}%")
                    ->orWhere('c.firstname', 'like', "%{$search}%")
                    ->orWhere('c.lastname', 'like', "%{$search}%");
            });
        }

        if ($status !== 'all' && !empty($status)) {
            $q->where('h.domainstatus', ucfirst(strtolower($status)));
        }

        $total = $q->count();
        $rows = self::applyListSort($q, 'services', $sort)->orderBy('h.id', 'desc')->offset($offset)->limit($limit)->get();

        $services = [];
        foreach ($rows as $r) {
            $srvType = strtolower((string)($r->server_type ?: ($r->product_servertype ?: 'cpanel')));
            $hasSso = in_array($srvType, ['cpanel', 'whm', 'plesk', 'directadmin']) || !empty($r->server_id);

            $services[] = [
                'id'            => (int) $r->id,
                'client_id'     => (int) $r->userid,
                'client_name'   => html_entity_decode(trim(($r->firstname ?? '') . ' ' . ($r->lastname ?? '')), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                'client_email'  => $r->client_email ?? '',
                'product_name'  => html_entity_decode((string)$r->product_name, ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                'domain'        => $r->domain ?: '—',
                'status'        => $r->domainstatus,
                'price'         => number_format((float)$r->amount, 2),
                'price_display' => self::money($r->amount, (int) ($r->client_currency ?? 0)),
                'billing_cycle' => $r->billingcycle,
                'payment_method'=> $r->paymentmethod ?: '—',
                'dedicated_ip'  => $r->dedicatedip ?: '',
                'username'      => $r->username ?: '',
                'server_id'     => (int)($r->server_id ?? 0),
                'server_name'   => $r->server_name ?: '',
                'server_ip'     => $r->server_ip ?: '',
                'server_hostname'=> $r->server_hostname ?: '',
                'nameserver1'   => $r->nameserver1 ?: '',
                'nameserver2'   => $r->nameserver2 ?: '',
                'disk_usage'    => (int)($r->diskusage ?? 0),
                'disk_limit'    => (int)($r->disklimit ?? 0),
                'bw_usage'      => (int)($r->bwusage ?? 0),
                'bw_limit'      => (int)($r->bwlimit ?? 0),
                'server_type'   => $srvType,
                'has_sso'       => $hasSso,
                'reg_date'      => $r->regdate ? Carbon::parse($r->regdate)->format('M d, Y') : '—',
                'next_due_date' => $r->nextduedate ? Carbon::parse($r->nextduedate)->format('M d, Y') : '—',
            ];
        }

        return [
            'status'   => 'success',
            'services' => $services,
            'page'     => $page,
            'limit'    => $limit,
            'total'    => $total,
        ];
    }

    /**
     * Generate 1-click Single Sign-On (SSO) URL for a client's hosting service / cPanel account.
     */
    public static function getServiceSsoUrl(int $adminId, int $serviceId): array
    {
        try {
            $service = Capsule::table('tblhosting as h')
                ->leftJoin('tblservers as s', 'h.server', '=', 's.id')
                ->leftJoin('tblproducts as p', 'h.packageid', '=', 'p.id')
                ->where('h.id', $serviceId)
                ->select([
                    'h.id',
                    'h.userid',
                    'h.domain',
                    'h.username',
                    'h.server as server_id',
                    'h.domainstatus',
                    's.type as server_type',
                    's.ipaddress as server_ip',
                    's.hostname as server_hostname',
                    's.username as server_username',
                    's.password as server_password',
                    's.accesshash as server_accesshash',
                    's.secure as server_secure',
                    's.port as server_port',
                    'p.servertype as product_servertype',
                ])
                ->first();

            if (!$service) {
                return ['status' => 'error', 'message' => 'Hosting service not found.'];
            }

            $cpanelUser = trim((string)($service->username ?? ''));
            $serverType = strtolower((string)($service->server_type ?: ($service->product_servertype ?: 'cpanel')));
            $host = trim((string)($service->server_hostname ?: $service->server_ip));
            if (empty($host) && !empty($service->domain)) {
                $host = $service->domain;
            }

            // 1. If cPanel / WHM server with server credentials, use WHM API create_user_session
            if (!empty($cpanelUser) && (strpos($serverType, 'cpanel') !== false || empty($serverType)) && !empty($service->server_id)) {
                require_once __DIR__ . '/ServerTelemetryService.php';
                $secure = !isset($service->server_secure) || $service->server_secure === 'on' || $service->server_secure === '1' || $service->server_secure === 1 || $service->server_secure === true;
                $port = !empty($service->server_port) ? (int)$service->server_port : ($secure ? 2087 : 2086);
                $serverUser = trim((string)($service->server_username ?? 'root'));
                $serverPass = ServerTelemetryService::safeDecrypt($service->server_password ?? '');
                $token = ServerTelemetryService::whmTokens($service->server_accesshash ?? '');
                $scheme = $secure ? 'https://' : 'http://';
                $baseUrl = "{$scheme}{$host}:{$port}/json-api/";

                $sessionRes = ServerTelemetryService::callWhmApi(
                    $baseUrl,
                    'create_user_session?api.version=1&user=' . urlencode($cpanelUser) . '&service=cpaneld&app=cpanel',
                    $serverUser,
                    $token,
                    $serverPass
                );

                if (!empty($sessionRes['ok']) && !empty($sessionRes['data'])) {
                    $json = json_decode($sessionRes['data'], true);
                    if (!empty($json['data']['url'])) {
                        return [
                            'status'   => 'success',
                            'sso_url'  => (string)$json['data']['url'],
                            'service'  => $service->domain ?: "Service #{$serviceId}",
                            'type'     => 'cpanel_session',
                        ];
                    }
                }
            }

            // 2. WHMCS native module ClientAreaSingleSignOn / Login link if available
            $moduleName = $service->product_servertype ?: ($service->server_type ?: 'cpanel');
            $moduleFile = dirname(__DIR__, 3) . "/modules/servers/{$moduleName}/{$moduleName}.php";
            if (file_exists($moduleFile)) {
                require_once $moduleFile;
                $ssoFn = $moduleName . '_ClientAreaSingleSignOn';
                if (function_exists($ssoFn) && function_exists('ModuleBuildParams')) {
                    try {
                        $params = \ModuleBuildParams($serviceId);
                        $ssoResult = $ssoFn($params);
                        if (is_array($ssoResult) && !empty($ssoResult['redirectTo'])) {
                            return [
                                'status'  => 'success',
                                'sso_url' => $ssoResult['redirectTo'],
                                'service' => $service->domain ?: "Service #{$serviceId}",
                                'type'    => 'module_sso',
                            ];
                        }
                    } catch (\Throwable $e) {}
                }
            }

            // 3. Fallback: Direct cPanel / Plesk / DirectAdmin link
            $port = 2083;
            if (strpos($serverType, 'plesk') !== false) $port = 8443;
            elseif (strpos($serverType, 'directadmin') !== false) $port = 2222;

            $scheme = 'https://';
            $directUrl = "{$scheme}{$host}:{$port}";
            if (!empty($cpanelUser)) {
                $directUrl .= "/?user=" . urlencode($cpanelUser);
            }

            return [
                'status'  => 'success',
                'sso_url' => $directUrl,
                'service' => $service->domain ?: "Service #{$serviceId}",
                'type'    => 'direct_url',
            ];
        } catch (\Throwable $e) {
            return [
                'status'  => 'error',
                'message' => 'Failed to generate SSO URL: ' . $e->getMessage(),
            ];
        }
    }

    /**
     * Fetch WHMCS invoices list with client, status, amount, and due date.
     */
    public static function getInvoicesList(int $adminId, string $status = 'all', string $search = '', int $page = 1, int $limit = 25, string $sort = ''): array
    {
        $page = max(1, $page);
        $limit = max(5, min(100, $limit));
        $offset = ($page - 1) * $limit;

        $q = Capsule::table('tblinvoices as inv')
            ->leftJoin('tblclients as c', 'inv.userid', '=', 'c.id')
            ->select([
                'inv.id',
                'inv.invoicenum',
                'inv.userid',
                'inv.date',
                'inv.duedate',
                'inv.total',
                'inv.status',
                'inv.paymentmethod',
                'c.currency as client_currency',
                'c.firstname',
                'c.lastname',
                'c.companyname',
            ]);

        $search = trim($search);
        if (!empty($search)) {
            $q->where(function ($sub) use ($search) {
                $sub->where('inv.id', 'like', "%{$search}%")
                    ->orWhere('inv.invoicenum', 'like', "%{$search}%")
                    ->orWhere('c.firstname', 'like', "%{$search}%")
                    ->orWhere('c.lastname', 'like', "%{$search}%");
            });
        }

        if ($status !== 'all' && !empty($status)) {
            $q->where('inv.status', ucfirst(strtolower($status)));
        }

        $total = $q->count();
        $rows = self::applyListSort($q, 'invoices', $sort)->orderBy('inv.id', 'desc')->offset($offset)->limit($limit)->get();

        $invoices = [];
        foreach ($rows as $r) {
            $invoices[] = [
                'id'            => (int) $r->id,
                'invoice_num'   => $r->invoicenum ?: (string)$r->id,
                'client_id'     => (int) $r->userid,
                'client_name'   => trim(($r->firstname ?? '') . ' ' . ($r->lastname ?? '')),
                'date'          => $r->date ? Carbon::parse($r->date)->format('M d, Y') : '',
                'due_date'      => $r->duedate ? Carbon::parse($r->duedate)->format('M d, Y') : '',
                'total'         => number_format((float)$r->total, 2),
                'total_display' => self::money($r->total, (int) ($r->client_currency ?? 0)),
                'currency_code' => (string) (self::currencyFor((int) ($r->client_currency ?? 0))->code ?? ''),
                'status'        => $r->status,
                'payment_method'=> $r->paymentmethod ?: '—',
            ];
        }

        return [
            'status'   => 'success',
            'invoices' => $invoices,
            'page'     => $page,
            'limit'    => $limit,
            'total'    => $total,
        ];
    }

    /**
     * Add a private staff note to a client profile, through WHMCS AddClientNote as the paired admin.
     */
    public static function addClientNote(int $adminId, int $clientId, string $note): array
    {
        $note = trim($note);
        if (empty($note)) {
            return ['status' => 'error', 'message' => 'Note cannot be empty.'];
        }

        $admin = Capsule::table('tbladmins')->where('id', $adminId)->first(['firstname', 'lastname', 'username']);
        $adminName = $admin ? trim($admin->firstname . ' ' . $admin->lastname) : 'Staff';

        $res = MobileAccess::runAs('AddClientNote', ['userid' => $clientId, 'notes' => $note], $adminId);
        if (($res['result'] ?? '') !== 'success') {
            return ['status' => 'error', 'error_code' => 'failed', 'message' => 'WHMCS did not save the note: ' . MobileAccess::apiMessage($res)];
        }

        return [
            'status'     => 'success',
            'note_id'    => (int)($res['noteid'] ?? 0),
            'admin_name' => $adminName,
            'date'       => Carbon::now()->format('M d, Y g:i A'),
        ];
    }

    /**
     * Change a service's status through WHMCS, as the paired admin. On a service with a server
     * module, Suspended/Active/Terminated run the module command (ModuleSuspend, ModuleUnsuspend,
     * ModuleCreate, ModuleTerminate), so the account on the server really changes. Other statuses,
     * and services without a module, are a WHMCS field change (UpdateClientProduct).
     */
    public static function updateServiceStatus(int $adminId, int $serviceId, string $status, ?string $reason = null): array
    {
        $service = Capsule::table('tblhosting as h')
            ->leftJoin('tblproducts as p', 'h.packageid', '=', 'p.id')
            ->where('h.id', $serviceId)
            ->first(['h.id', 'h.userid', 'h.domainstatus', 'p.servertype']);
        if (!$service) {
            return ['status' => 'error', 'message' => 'Service not found.'];
        }

        $newStatus = ucfirst(strtolower(trim($status)));
        if (!in_array($newStatus, ['Active', 'Suspended', 'Pending', 'Terminated', 'Cancelled', 'Fraud'], true)) {
            return ['status' => 'error', 'error_code' => 'invalid', 'message' => "Invalid service status: {$status}"];
        }
        $current = (string) $service->domainstatus;
        if ($newStatus === $current) {
            return ['status' => 'success', 'new_status' => $current];
        }

        // target status => [current status => module command]
        $moduleCommands = [
            'Suspended'  => ['Active' => 'ModuleSuspend'],
            'Active'     => ['Suspended' => 'ModuleUnsuspend', 'Pending' => 'ModuleCreate'],
            'Terminated' => ['Active' => 'ModuleTerminate', 'Suspended' => 'ModuleTerminate'],
        ];
        $reason = substr(trim((string) $reason), 0, 200);
        if ((string) ($service->servertype ?? '') !== '' && isset($moduleCommands[$newStatus])) {
            $command = $moduleCommands[$newStatus][$current] ?? '';
            if ($command === '') {
                return ['status' => 'error', 'error_code' => 'invalid', 'message' => "A {$current} service cannot be set to {$newStatus} from the app. Use the WHMCS admin area."];
            }
            $params = ['serviceid' => $serviceId];
            if ($command === 'ModuleSuspend') {
                $params['suspendreason'] = $reason !== '' ? $reason : 'Suspended from the Sahdev staff app';
            }
        } else {
            $command = 'UpdateClientProduct';
            $params = ['serviceid' => $serviceId, 'status' => $newStatus];
            if ($newStatus === 'Suspended' && $reason !== '') {
                $params['suspendreason'] = $reason;
            }
        }

        $res = MobileAccess::runAs($command, $params, $adminId);
        if (($res['result'] ?? '') !== 'success') {
            return ['status' => 'error', 'error_code' => 'failed', 'message' => 'WHMCS did not change the service: ' . MobileAccess::apiMessage($res)];
        }

        $after = (string) Capsule::table('tblhosting')->where('id', $serviceId)->value('domainstatus');
        if (function_exists('logActivity')) {
            logActivity("Service #{$serviceId} set to {$newStatus} ({$command}) via Sahdev Mobile App by Admin ID {$adminId}", (int) $service->userid);
        }

        return ['status' => 'success', 'new_status' => $after, 'command' => $command];
    }

    /** @var array<int, object>|null tblcurrencies by id, read once per request */
    private static $currencies = null;

    /** A WHMCS currency (code, prefix, suffix) by id; an unknown id is the default currency. */
    private static function currencyFor(int $currencyId): ?object
    {
        if (!self::$currencies) {
            self::$currencies = [];
            try {
                foreach (Capsule::table('tblcurrencies')->get(['id', 'code', 'prefix', 'suffix', 'default']) as $c) {
                    self::$currencies[(int) $c->id] = $c;
                }
            } catch (\Throwable $e) {
            }
        }
        if (isset(self::$currencies[$currencyId])) {
            return self::$currencies[$currencyId];
        }
        foreach (self::$currencies as $c) {
            if (!empty($c->default)) {
                return $c;
            }
        }
        return null;
    }

    /** An amount in a WHMCS currency, as WHMCS shows it ("₹1,180.00", "$30.00 USD"). */
    private static function money($amount, int $currencyId): string
    {
        $cur = self::currencyFor($currencyId);
        $n = number_format((float) $amount, 2, '.', ',');
        return $cur ? trim($cur->prefix . $n . $cur->suffix) : $n;
    }

    /** Rows as arrays with "<field>_display" added: the amount in the client's currency. */
    private static function withMoney($rows, string $field, int $currencyId): array
    {
        $out = [];
        foreach ($rows as $r) {
            $a = (array) $r;
            $a[$field . '_display'] = self::money($a[$field] ?? 0, $currencyId);
            $out[] = $a;
        }
        return $out;
    }

    /** The client-area address of an invoice: what WHMCS emails the client ({$invoice_link}). */
    private static function invoiceLink(int $invoiceId): string
    {
        try {
            $base = (string) Capsule::table('tblconfiguration')->where('setting', 'SystemURL')->value('value');
        } catch (\Throwable $e) {
            return '';
        }
        return $base === '' ? '' : rtrim($base, '/') . '/viewinvoice.php?id=' . $invoiceId;
    }

    /**
     * Fetch complete invoice details with line items, tax, and client information.
     */
    public static function getInvoiceDetails(int $adminId, int $invoiceId): array
    {
        $inv = Capsule::table('tblinvoices as inv')
            ->leftJoin('tblclients as c', 'inv.userid', '=', 'c.id')
            ->where('inv.id', $invoiceId)
            ->select([
                'inv.*',
                'c.firstname',
                'c.lastname',
                'c.companyname',
                'c.email as client_email',
                'c.currency as client_currency',
            ])
            ->first();

        if (!$inv) {
            return ['status' => 'error', 'message' => 'Invoice not found.'];
        }

        $clientName = trim(($inv->firstname ?? '') . ' ' . ($inv->lastname ?? ''));
        $cur = (int) ($inv->client_currency ?? 0);
        $items = Capsule::table('tblinvoiceitems')
            ->where('invoiceid', $invoiceId)
            ->select(['id', 'type', 'relid', 'description', 'amount', 'taxed'])
            ->get();

        $lineItems = [];
        foreach ($items as $item) {
            $lineItems[] = [
                'id'          => (int)$item->id,
                'description' => (string)$item->description,
                'amount'      => number_format((float)$item->amount, 2),
                'amount_display' => self::money($item->amount, $cur),
                'amount_raw'  => round((float)$item->amount, 2),
                'type'        => (string)$item->type,
                'relid'       => (int)$item->relid, // the service or domain the line is for (by type)
                'taxed'       => !empty($item->taxed),
            ];
        }

        return [
            'status'  => 'success',
            'invoice' => [
                'id'             => (int)$inv->id,
                'invoicenum'     => $inv->invoicenum ?: (string)$inv->id,
                'client_id'      => (int)$inv->userid,
                'client_name'    => $clientName ?: 'Client',
                'client_email'   => $inv->client_email ?? '',
                'company'        => $inv->companyname ?: '',
                'date'           => $inv->date ? Carbon::parse($inv->date)->format('M d, Y') : '',
                'due_date'       => $inv->duedate ? Carbon::parse($inv->duedate)->format('M d, Y') : '',
                'date_paid'      => $inv->datepaid ? Carbon::parse($inv->datepaid)->format('M d, Y') : '—',
                'subtotal'       => number_format((float)($inv->subtotal ?? 0), 2),
                'credit'         => number_format((float)($inv->credit ?? 0), 2),
                'tax'            => number_format((float)(($inv->tax ?? 0) + ($inv->tax2 ?? 0)), 2),
                'total'          => number_format((float)($inv->total ?? 0), 2),
                // The same amounts in the client's currency, as WHMCS shows the invoice.
                'subtotal_display' => self::money($inv->subtotal ?? 0, $cur),
                'credit_display'   => self::money($inv->credit ?? 0, $cur),
                'tax_display'      => self::money(($inv->tax ?? 0) + ($inv->tax2 ?? 0), $cur),
                'total_display'    => self::money($inv->total ?? 0, $cur),
                'currency_code'    => (string) (self::currencyFor($cur)->code ?? ''),
                'status'         => $inv->status,
                'payment_method' => $inv->paymentmethod ?: '—',
                'notes'          => (string)($inv->notes ?? ''),
                'items'          => $lineItems,
                // WHMCS's "View as Client": the link the client gets by email; they sign in to see it.
                'client_link'    => self::invoiceLink((int) $inv->id),
            ] + self::invoiceLedger($inv),
        ];
    }

    /**
     * The WHMCS 9 view of an invoice: its ledger (payments and refunds, tblaccounts), the balance,
     * raw dates for editing a Draft, and what staff may do at this status. Additive fields.
     */
    private static function invoiceLedger(object $inv): array
    {
        $gatewayNames = [];
        $ledger = [];
        $paid = 0.0;
        try {
            foreach (Capsule::table('tblpaymentgateways')->where('setting', 'name')->get(['gateway', 'value']) as $g) {
                $gatewayNames[(string)$g->gateway] = (string)$g->value;
            }
            foreach (Capsule::table('tblaccounts')->where('invoiceid', $inv->id)->orderBy('date', 'asc')->orderBy('id', 'asc')
                ->get(['id', 'date', 'gateway', 'transid', 'amountin', 'fees', 'amountout', 'description']) as $t) {
                $in = (float)$t->amountin;
                $out = (float)$t->amountout;
                $paid += $in - $out;
                $ledger[] = [
                    'id'          => (int)$t->id,
                    'date'        => $t->date ? Carbon::parse($t->date)->format('M d, Y') : '',
                    'kind'        => $out > 0 ? 'refund' : 'payment',
                    'gateway'     => $gatewayNames[(string)$t->gateway] ?? (string)$t->gateway,
                    'transid'     => (string)$t->transid,
                    'amount'      => number_format($out > 0 ? $out : $in, 2),
                    'amount_display' => self::money($out > 0 ? $out : $in, (int) ($inv->client_currency ?? 0)),
                    'fees'        => number_format((float)$t->fees, 2),
                    'description' => (string)$t->description,
                ];
            }
        } catch (\Throwable $e) {}
        $status = (string)$inv->status;
        $balance = max(0.0, round((float)($inv->total ?? 0) - $paid, 2));
        $ymd = function ($v) {
            $v = (string)$v;
            return ($v === '' || strpos($v, '0000-00-00') === 0) ? '' : substr($v, 0, 10);
        };
        return [
            'balance'          => number_format($balance, 2),
            'amount_paid'      => number_format($paid, 2),
            'balance_display'  => self::money($balance, (int) ($inv->client_currency ?? 0)),
            'amount_paid_display' => self::money($paid, (int) ($inv->client_currency ?? 0)),
            'transactions'     => $ledger,
            'date_raw'         => $ymd($inv->date),
            'due_date_raw'     => $ymd($inv->duedate),
            'payment_method_raw' => (string)($inv->paymentmethod ?? ''),
            'is_draft'         => $status === 'Draft',
            'can_edit'         => $status === 'Draft',
            'can_publish'      => $status === 'Draft',
            'can_take_payment' => in_array($status, ['Unpaid', 'Payment Pending', 'Collections'], true) && $balance > 0,
            'can_cancel'       => in_array($status, ['Draft', 'Unpaid', 'Payment Pending', 'Collections'], true),
            'can_reissue'      => in_array($status, ['Unpaid', 'Payment Pending', 'Collections'], true),
        ];
    }

    /**
     * Mark an invoice paid by recording a payment for its balance through WHMCS (AddInvoicePayment
     * as the paired admin, amount left to WHMCS), so the transaction, balance, hooks and emails are
     * right. When WHMCS refuses, the invoice stays as it is: there is no direct table write.
     */
    public static function markInvoicePaid(int $adminId, int $invoiceId): array
    {
        $inv = Capsule::table('tblinvoices')->where('id', $invoiceId)->first(['id', 'userid', 'status', 'paymentmethod']);
        if (!$inv) {
            return ['status' => 'error', 'message' => 'Invoice not found.'];
        }

        if (strtolower((string) $inv->status) === 'paid') {
            return ['status' => 'success', 'already_paid' => true];
        }
        if (!in_array((string) $inv->status, ['Unpaid', 'Payment Pending', 'Collections'], true)) {
            return ['status' => 'error', 'error_code' => 'invalid', 'message' => "Invoice is {$inv->status}; only an unpaid invoice can be marked paid."];
        }

        $res = MobileAccess::runAs('AddInvoicePayment', [
            'invoiceid' => $invoiceId,
            'transid'   => 'MOBILE_STAFF_' . time(),
            'gateway'   => $inv->paymentmethod ?: 'mailin',
            'date'      => date('Y-m-d H:i:s'),
        ], $adminId);
        if (($res['result'] ?? '') !== 'success') {
            return ['status' => 'error', 'error_code' => 'failed', 'message' => 'WHMCS did not record the payment: ' . MobileAccess::apiMessage($res)];
        }

        if (function_exists('logActivity')) {
            logActivity("Invoice #{$invoiceId} paid via Sahdev Mobile App by Admin ID {$adminId}", (int) $inv->userid);
        }

        return ['status' => 'success', 'new_status' => (string) Capsule::table('tblinvoices')->where('id', $invoiceId)->value('status')];
    }
}
