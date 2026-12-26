<?php

namespace SahdevCloud\Lib;

use WHMCS\Database\Capsule;
use Carbon\Carbon;

require_once __DIR__ . '/ModuleLogger.php';

/**
 * ServerTelemetryService
 *
 * Ultra-reliable, 100% dynamic server health and service telemetry.
 * Queries real-time API endpoints for cPanel/WHM, Virtualizor, Plesk, and DirectAdmin.
 * No hardcoded static service lists or fake fallback percentages.
 */
class ServerTelemetryService
{
    private const DEFAULT_CACHE_TTL_MINS = 2;
    /** 6.9.32: a server with a failing check that may open an incident is checked again this soon, not at the next interval. */
    const RECHECK_MINS = 2;
    private const HTTP_TIMEOUT_SEC = 7;
    /** A panel that refused the saved login is asked again this late: repeated refusals make a panel lock its API for this address. */
    const LOGIN_RETRY_HOURS = 6;
    /** callWhmApi's answer when WHM refused every saved login (HTTP 401 or 403 each time). */
    private const WHM_REJECTED = 'Authentication rejected by WHM (Check API token / password)';
    /** Set by pollSingleServer while a refused login is not asked again: the reason to show. Empty otherwise, and in "Test now". */
    private static $heldLogin = '';

    /** "Test now" records each call here (URL without keys, HTTP code, time); null during normal polls. */
    public static $trace = null;

    /** A change (a call with a POST body) may take this long; reads keep HTTP_TIMEOUT_SEC. */
    private const CHANGE_TIMEOUT_SEC = 20;

    /** shortcut: test seam, callable($url, $headers, $body) returning [body|false, http code, curl error]; null in production. */
    public static $curl = null;

    /** Set by AccountGateway around one call (microtime): no request outlasts it and no further login is tried after it. Null in polls. */
    public static $giveUpAt = null;

    /** Per WHM base URL and user in this run: the login that worked, and the HTTP code WHM refused the API token with. */
    private static $whmLogin = [];
    private static $whmTokenRefused = [];

    /**
     * Ensure tblsahdevcli_server_telemetry table and all required columns exist.
     */
    public static function ensureSchema(): void
    {
        try {
            if (!Capsule::schema()->hasTable('tblsahdevcli_server_telemetry')) {
                Capsule::schema()->create('tblsahdevcli_server_telemetry', function ($table) {
                    $table->increments('id');
                    $table->integer('server_id')->unsigned()->index();
                    $table->string('server_name', 128)->nullable();
                    $table->string('server_host', 255)->nullable();
                    $table->string('server_type', 32)->default('cpanel');
                    $table->string('server_role', 32)->default('auto');
                    $table->boolean('is_monitored')->default(1);
                    $table->string('server_load', 64)->nullable();
                    $table->boolean('is_reachable')->default(1);
                    $table->string('reachability_error', 255)->nullable();
                    $table->integer('response_ms')->nullable();
                    $table->string('location_name', 80)->nullable();
                    $table->decimal('location_lat', 7, 4)->nullable();
                    $table->decimal('location_lng', 7, 4)->nullable();
                    $table->string('location_changed_at', 20)->nullable();
                    $table->longText('accounts_data_json')->nullable();
                    $table->longText('server_stats_json')->nullable();
                    $table->timestamp('last_polled_at')->useCurrent()->index();
                    $table->timestamps();
                });
                return;
            }

            // Verify and add missing columns dynamically on existing tables
            try {
                if (!Capsule::schema()->hasColumn('tblsahdevcli_server_telemetry', 'is_monitored')) {
                    Capsule::schema()->table('tblsahdevcli_server_telemetry', function ($table) {
                        $table->boolean('is_monitored')->default(1)->after('server_type');
                    });
                }
            } catch (\Throwable $e) {
                try {
                    Capsule::statement("ALTER TABLE `tblsahdevcli_server_telemetry` ADD COLUMN IF NOT EXISTS `is_monitored` TINYINT(1) DEFAULT 1 AFTER `server_type`");
                } catch (\Throwable $ex) {}
            }

            try {
                if (!Capsule::schema()->hasColumn('tblsahdevcli_server_telemetry', 'server_role')) {
                    Capsule::schema()->table('tblsahdevcli_server_telemetry', function ($table) {
                        $table->string('server_role', 32)->default('auto')->after('server_type');
                    });
                }
            } catch (\Throwable $e) {
                try {
                    Capsule::statement("ALTER TABLE `tblsahdevcli_server_telemetry` ADD COLUMN IF NOT EXISTS `server_role` VARCHAR(32) DEFAULT 'auto' AFTER `server_type`");
                } catch (\Throwable $ex) {}
            }

            // 6.8.7: how long the last poll took (ms), sent to the Sahdev status page; null when the server did not answer.
            try {
                if (!Capsule::schema()->hasColumn('tblsahdevcli_server_telemetry', 'response_ms')) {
                    Capsule::schema()->table('tblsahdevcli_server_telemetry', function ($table) {
                        $table->integer('response_ms')->nullable();
                    });
                }
            } catch (\Throwable $e) {
                // Benign failure: polls are saved without the time and the status page shows none.
            }

            // 6.9.16: where the server is, for the status page's network map (StatusPageSync); synced both ways with
            // the Sahdev portal, the newer location_changed_at (ISO 8601 UTC) wins.
            $location = [
                'location_name' => function ($t) { $t->string('location_name', 80)->nullable(); },
                'location_lat' => function ($t) { $t->decimal('location_lat', 7, 4)->nullable(); },
                'location_lng' => function ($t) { $t->decimal('location_lng', 7, 4)->nullable(); },
                'location_changed_at' => function ($t) { $t->string('location_changed_at', 20)->nullable(); },
            ];
            foreach ($location as $col => $add) {
                try {
                    if (!Capsule::schema()->hasColumn('tblsahdevcli_server_telemetry', $col)) {
                        Capsule::schema()->table('tblsahdevcli_server_telemetry', $add);
                    }
                } catch (\Throwable $e) {
                    // Benign failure: the Servers page hides the location fields and the sync sends none.
                }
            }
        } catch (\Throwable $e) {
            ModuleLogger::warning('ServerTelemetry.ensureSchema', $e->getMessage(), null);
        }
    }

    /**
     * Poll all active servers in WHMCS.
     */
    public static function pollActiveServers(bool $forcePoll = false): array
    {
        self::ensureSchema();

        $summary = [
            'polled' => 0,
            'skipped' => 0,
            'errors' => [],
        ];

        try {
            self::ensureSchema();

            if (!Capsule::schema()->hasTable('tblservers') || !Capsule::schema()->hasTable('tblsahdevcli_server_telemetry')) {
                return $summary;
            }

            $settings = Capsule::table('tblsahdevcli_settings')->first();
            if ($settings && isset($settings->telemetry_enabled) && (int) $settings->telemetry_enabled === 0) {
                return $summary;
            }

            $pollIntervalMins = ($settings && !empty($settings->telemetry_poll_interval_mins)) ? (int) $settings->telemetry_poll_interval_mins : self::DEFAULT_CACHE_TTL_MINS;
            if ($pollIntervalMins <= 0) $pollIntervalMins = self::DEFAULT_CACHE_TTL_MINS;
            $cacheCutoff = Carbon::now()->subMinutes($pollIntervalMins);
            // 6.9.32: servers whose check is failing (an incident is being confirmed, or is open) are checked again within
            // minutes, so a short failure is cleared fast and a real one is confirmed fast. Old check history goes.
            $recheck = [];
            $recheckCutoff = Carbon::now()->subMinutes(min($pollIntervalMins, self::RECHECK_MINS));
            try {
                require_once __DIR__ . '/MonitorRules.php';
                require_once __DIR__ . '/ServerCheckLog.php';
                if (Capsule::schema()->hasTable(MonitorRules::CHECKS)) {
                    $recheck = array_flip(array_map('intval', Capsule::table(MonitorRules::CHECKS)->where('level', 'incident')->distinct()->pluck('server_id')->all()));
                }
                ServerCheckLog::prune();
            } catch (\Throwable $e) {
                $recheck = [];
            }

            $servers = Capsule::table('tblservers')
                ->where('disabled', 0)
                ->get();

            if ($servers->isEmpty()) {
                return $summary;
            }

            foreach ($servers as $srv) {
                $serverId = (int) $srv->id;

                // Check if server monitoring is disabled for this server
                $existingRow = Capsule::table('tblsahdevcli_server_telemetry')
                    ->where('server_id', $serverId)
                    ->first();

                if ($existingRow && isset($existingRow->is_monitored) && (int) $existingRow->is_monitored === 0) {
                    $summary['skipped']++;
                    continue;
                }

                if (!$forcePoll && $existingRow && !empty($existingRow->last_polled_at)) {
                    if (Carbon::parse($existingRow->last_polled_at)->greaterThan(isset($recheck[$serverId]) ? $recheckCutoff : $cacheCutoff)) {
                        $summary['skipped']++;
                        continue;
                    }
                }

                try {
                    self::pollSingleServer($srv);
                    $summary['polled']++;
                } catch (\Throwable $e) {
                    $summary['errors'][] = "Server #{$serverId} ({$srv->name}): " . $e->getMessage();
                    ModuleLogger::warning('ServerTelemetry.poll', $e->getMessage(), null);
                }
            }
        } catch (\Throwable $e) {
            ModuleLogger::warning('ServerTelemetry.pollAll', $e->getMessage(), null);
        }

        return $summary;
    }

    /**
     * Poll a single server record and persist its telemetry snapshot.
     */
    public static function pollSingleServer(\stdClass $server): array
    {
        $serverId = (int) $server->id;
        $serverName = (string) ($server->name ?? 'Server #' . $serverId);
        $serverHost = (string) ($server->hostname ?: $server->ipaddress);
        $serverType = strtolower((string) ($server->type ?? 'cpanel'));

        // Retrieve existing role preference if set
        $existingRow = Capsule::table('tblsahdevcli_server_telemetry')->where('server_id', $serverId)->first();
        $configuredRole = (string) ($existingRow->server_role ?? 'auto');

        // A refused login is not repeated at every poll (seen live, 6.10.76: the panel locked its API after 5 refusals).
        $prev = !empty($existingRow->server_stats_json) ? (array) json_decode((string) $existingRow->server_stats_json, true) : [];
        $was = (array) ($prev['login_refused'] ?? []);
        $fp = sha1(implode('|', [$serverHost, (string) ($server->username ?? ''), (string) ($server->password ?? ''), (string) ($server->accesshash ?? ''), (string) ($server->port ?? ''),
            // A new Sahdev version may sign in differently, so it asks once more.
            class_exists('\SahdevCloud\Lib\Cloud\CloudMigrator') ? Cloud\CloudMigrator::VERSION : '']));
        $nowTs = Carbon::now()->getTimestamp();
        $holdUntil = (int) ($was['at'] ?? 0) + self::LOGIN_RETRY_HOURS * 3600;
        $hold = !empty($was['why']) && ($was['fp'] ?? '') === $fp && $nowTs < $holdUntil;
        self::$heldLogin = $hold ? rtrim((string) $was['why'], '. ') . '. Sahdev asks the panel again at ' . Carbon::createFromTimestamp($holdUntil)->format('H:i')
            . ', or at once when the login saved for this server changes: a panel locks its API when a refused login is repeated. Test now asks at once.' : '';

        $started = microtime(true);
        try {
            $telemetry = self::collect($server);
        } finally {
            self::$heldLogin = '';
        }
        $refusedWhy = (string) ($telemetry['login_refused'] ?? '');
        $elapsedMs = (int) round((microtime(true) - $started) * 1000);
        $telemetry['elapsed_ms'] = $elapsedMs;

        // Staff's monitoring rules decide what is a problem (flagged_* arrays) and open the server's incident.
        require_once __DIR__ . '/MonitorEngine.php';
        $telemetry = MonitorEngine::apply($server, $telemetry);

        $detectedRole = self::detectServerRole($server, $configuredRole);

        $now = Carbon::now();
        $statsPayload = array_merge($telemetry['stats'] ?? [], [
            'services' => $telemetry['services'] ?? [],
            'disks' => $telemetry['disks'] ?? [],
            'flagged_service_outages' => $telemetry['flagged_service_outages'] ?? [],
            'flagged_system_warnings' => $telemetry['flagged_system_warnings'] ?? [],
            'flagged_account_notices' => $telemetry['flagged_account_notices'] ?? [],
            'sources' => $telemetry['sources'] ?? [],
            'access' => $telemetry['access'] ?? '',
            'notes' => $telemetry['notes'] ?? [],
            'custom' => $telemetry['custom'] ?? [],
            'unwatched' => (string) ($telemetry['unwatched'] ?? ''),
            'login_refused' => $hold ? $was : ($refusedWhy !== '' ? ['at' => $nowTs, 'fp' => $fp, 'why' => $refusedWhy] : null),
        ]);

        $row = [
            'server_name' => $serverName,
            'server_host' => $serverHost,
            'server_type' => $serverType,
            'server_role' => $detectedRole,
            'server_load' => $telemetry['load'],
            'is_reachable' => !empty($telemetry['is_reachable']) ? 1 : 0,
            'reachability_error' => $telemetry['error'],
            'accounts_data_json' => !empty($telemetry['accounts']) ? json_encode($telemetry['accounts']) : null,
            'server_stats_json' => !empty($statsPayload) ? json_encode($statsPayload) : null,
            'last_polled_at' => $now,
            'updated_at' => $now,
        ];
        if (self::hasResponseMs()) {
            $row['response_ms'] = !empty($telemetry['is_reachable']) ? max(0, min(600000, $elapsedMs)) : null;
        }
        Capsule::table('tblsahdevcli_server_telemetry')->updateOrInsert(['server_id' => $serverId], $row);

        return $telemetry;
    }

    /** 6.8.7: whether the telemetry table has response_ms yet (asked once per request). */
    private static function hasResponseMs(): bool
    {
        static $has = null;
        if ($has === null) {
            try {
                $has = Capsule::schema()->hasColumn('tblsahdevcli_server_telemetry', 'response_ms');
            } catch (\Throwable $e) {
                $has = false;
            }
        }

        return $has;
    }

    /**
     * One poll without saving: the panel poller for the server's type, then staff's custom checks (MonitorProbes).
     * Adds sources (what could be read), notes (what the panel refused) and access (the login's level).
     */
    public static function collect(\stdClass $server): array
    {
        $type = strtolower((string) ($server->type ?? 'cpanel'));
        if (strpos($type, 'virtualizor') !== false) {
            $t = self::pollVirtualizorServer($server);
        } elseif (strpos($type, 'cpanel') !== false || $type === '') {
            $t = self::pollCpanelServer($server);
        } elseif (strpos($type, 'plesk') !== false) {
            $t = self::pollPleskServer($server);
        } elseif (strpos($type, 'directadmin') !== false) {
            $t = self::pollDirectAdminServer($server);
        } else {
            $t = self::pollGenericServer($server);
        }
        $t += ['sources' => [], 'notes' => [], 'access' => '', 'custom' => []];
        require_once __DIR__ . '/MonitorRules.php';
        require_once __DIR__ . '/MonitorProbes.php';
        try {
            MonitorRules::ensureSchema();
            $host = trim((string) ($server->hostname ?: $server->ipaddress));
            foreach (MonitorRules::customFor((int) $server->id) as $c) {
                $t['custom'][] = ['id' => (int) $c->id, 'label' => (string) $c->label, 'type' => (string) $c->type] + MonitorProbes::run($c, $host);
            }
        } catch (\Throwable $e) {
            ModuleLogger::warning('ServerTelemetry.custom', $e->getMessage(), null);
        }
        if ($t['custom']) {
            $t['sources'][] = count($t['custom']) . ' custom check(s) run from WHMCS';
        }

        return $t;
    }

    /**
     * "Test now": one live poll of a server, shown step by step. Saves nothing and opens no incident.
     */
    public static function testServer(int $serverId): array
    {
        $server = Capsule::table('tblservers')->where('id', $serverId)->first();
        if (!$server) {
            return ['ok' => false, 'message' => 'Server not found.'];
        }
        require_once __DIR__ . '/MonitorEngine.php';
        self::$trace = [];
        $start = microtime(true);
        try {
            $t = self::collect($server);
        } finally {
            $calls = self::$trace;
            self::$trace = null;
        }

        return ['ok' => true, 'server_id' => $serverId, 'server' => (string) $server->name, 'type' => (string) ($server->type ?? ''),
            'ms' => (int) round((microtime(true) - $start) * 1000), 'calls' => $calls, 'access' => (string) $t['access'],
            'sources' => $t['sources'], 'notes' => $t['notes'], 'reachable' => !empty($t['is_reachable']), 'error' => (string) ($t['error'] ?? ''),
            'checks' => MonitorEngine::preview($server, $t)];
    }

    /**
     * Auto-detect or resolve server role (Root, Reseller, Virtualizor, etc.)
     */
    public static function detectServerRole(\stdClass $server, string $configuredRole = 'auto'): string
    {
        if ($configuredRole !== '' && $configuredRole !== 'auto') {
            return $configuredRole;
        }

        $type = strtolower((string) ($server->type ?? 'cpanel'));
        $username = strtolower(trim((string) ($server->username ?? '')));

        if (strpos($type, 'virtualizor') !== false) {
            return 'vps_node';
        }
        if (strpos($type, 'plesk') !== false) {
            return 'plesk';
        }
        if (strpos($type, 'directadmin') !== false) {
            return 'directadmin';
        }
        if (strpos($type, 'webuzo') !== false) {
            return 'webuzo';
        }

        // cPanel / WHM heuristic
        if ($username === 'root') {
            return 'root';
        }

        return 'reseller';
    }

    /**
     * Resolve default server control panel port based on module type and TLS setting.
     */
    public static function getDefaultServerPort(string $serverType, bool $isSecure = true): int
    {
        $type = strtolower(trim($serverType));
        if (strpos($type, 'virtualizor') !== false) {
            return $isSecure ? 4085 : 4084;
        }
        if (strpos($type, 'plesk') !== false) {
            return 8443;
        }
        if (strpos($type, 'directadmin') !== false) {
            return 2222;
        }
        if (strpos($type, 'solus') !== false) {
            return $isSecure ? 5656 : 5353;
        }
        if (strpos($type, 'proxmox') !== false) {
            return 8006;
        }
        if (strpos($type, 'centova') !== false) {
            return $isSecure ? 2198 : 2199;
        }
        if (strpos($type, 'cpanel') !== false || $type === 'whm' || empty($type)) {
            return $isSecure ? 2087 : 2086;
        }
        return $isSecure ? 443 : 80;
    }

    /**
     * Build WHMCS single-sign-on or panel access URL.
     */
    public static function getServerAccessUrl(int $serverId): string
    {
        if ($serverId <= 0) return '';
        $version = time();
        return "addonmodules.php?module=sahdevcloud&sahdev_act=ajax_handler&action=server_sso&server_id={$serverId}&v={$version}";
    }

    /**
     * Perform Single Sign-On into server control panel (cPanel/WHM, Plesk, Virtualizor, DirectAdmin).
     * Creates a one-time session token using WHM/cPanel API or module SingleSignOn and redirects.
     */
    public static function performServerSso(int $serverId): void
    {
        if (ob_get_length()) ob_clean();

        if ($serverId <= 0) {
            header('Location: index.php');
            exit;
        }

        try {
            $server = Capsule::table('tblservers')->where('id', $serverId)->first();
            if (!$server) {
                header('Content-Type: text/html; charset=utf-8');
                echo '<!DOCTYPE html><html><head><title>Server Not Found</title><style>body{font-family:-apple-system,sans-serif;text-align:center;padding:50px;color:#333;}h2{color:#e53e3e;}</style></head><body><h2>Server Not Found</h2><p>The requested server record #' . (int)$serverId . ' could not be located in WHMCS.</p><p><a href="javascript:window.close();" style="color:#3182ce;">Close Window</a></p></body></html>';
                exit;
            }

            $type = strtolower((string) ($server->type ?? 'cpanel'));
            $host = trim((string) ($server->hostname ?: $server->ipaddress));
            $secure = !isset($server->secure) || $server->secure === 'on' || $server->secure === '1' || $server->secure === 1 || $server->secure === true;
            $port = !empty($server->port) ? (int) $server->port : self::getDefaultServerPort($type, $secure);
            $user = trim((string) ($server->username ?? ''));
            $pass = self::safeDecrypt($server->password ?? '');
            $token = self::whmTokens($server->accesshash ?? '');

            $scheme = $secure ? 'https://' : 'http://';
            $baseUrl = "{$scheme}{$host}:{$port}/json-api/";

            // For cPanel / WHM servers: Use official WHM API create_user_session
            if ($type === 'cpanel' || $type === 'whm' || empty($type)) {
                $sessionRes = self::callWhmApi(
                    $baseUrl,
                    'create_user_session?api.version=1&user=' . urlencode($user ?: 'root') . '&service=whostmgrd&app=whostmgr',
                    $user,
                    $token,
                    $pass
                );

                if ($sessionRes['ok'] && !empty($sessionRes['data'])) {
                    $json = json_decode($sessionRes['data'], true);
                    if (!empty($json['data']['url'])) {
                        $ssoUrl = (string) $json['data']['url'];
                        header('Location: ' . $ssoUrl);
                        exit;
                    }
                }
            }

            // Fallback 1: Try native WHMCS Module Single Sign-On function if available
            $moduleName = $server->type ?: 'cpanel';
            $ssoFn = $moduleName . '_AdminSingleSignOn';
            $moduleFile = dirname(__DIR__, 3) . "/modules/servers/{$moduleName}/{$moduleName}.php";
            if (file_exists($moduleFile)) {
                require_once $moduleFile;
            }
            if (function_exists($ssoFn)) {
                $params = [
                    'server'           => true,
                    'serverid'         => $server->id,
                    'serverip'         => $server->ipaddress,
                    'serverhostname'   => $server->hostname,
                    'serverusername'   => $server->username,
                    'serverpassword'   => $pass,
                    'serveraccesshash' => (string) (reset($token) ?: ''),
                    'serversecure'     => $secure,
                    'serverport'       => $port,
                ];
                try {
                    $ssoResult = $ssoFn($params);
                    if (is_array($ssoResult) && !empty($ssoResult['redirectTo'])) {
                        header('Location: ' . $ssoResult['redirectTo']);
                        exit;
                    }
                } catch (\Throwable $e) {}
            }

            // Fallback 2: Direct control panel URL
            $directUrl = "{$scheme}{$host}:{$port}";
            header('Location: ' . $directUrl);
            exit;

        } catch (\Throwable $e) {
            header('Content-Type: text/html; charset=utf-8');
            echo '<!DOCTYPE html><html><head><title>Single Sign-On Error</title><style>body{font-family:-apple-system,sans-serif;text-align:center;padding:50px;color:#333;}h2{color:#e53e3e;}</style></head><body><h2>Single Sign-On Failed</h2><p>' . htmlspecialchars($e->getMessage()) . '</p><p><a href="javascript:window.close();" style="color:#3182ce;">Close Window</a></p></body></html>';
            exit;
        }
    }

    public static function safeDecrypt(?string $encrypted): string
    {
        if (empty($encrypted)) return '';
        if (function_exists('decrypt')) {
            try {
                return (string) decrypt($encrypted);
            } catch (\Throwable $e) {}
        }
        return (string) $encrypted;
    }

    /**
     * cPanel / WHM Poller: 100% Dynamic Discovery based on actual installed stack.
     * Supports LiteSpeed, Nginx, Apache, PHP-FPM, MariaDB, MySQL, ClamAV, JetBackup, LFD, etc.
     */
    private static function pollCpanelServer(\stdClass $server): array
    {
        $host = trim((string) ($server->hostname ?: $server->ipaddress));
        $secure = !isset($server->secure) || $server->secure === 'on' || $server->secure === '1' || $server->secure === 1 || $server->secure === true;
        $port = !empty($server->port) ? (int) $server->port : ($secure ? 2087 : 2086);
        $user = trim((string) ($server->username ?? ''));
        $pass = self::safeDecrypt($server->password ?? '');
        $token = self::whmTokens($server->accesshash ?? '');

        $scheme = $secure ? 'https://' : 'http://';
        $baseUrl = "{$scheme}{$host}:{$port}/json-api/";

        $services = [];
        $disks = [];
        $stats = [];
        $accounts = [];
        $serviceOutages = [];
        $systemWarnings = [];
        $accountNotices = [];
        $reachable = false;
        $loadStr = null;
        $lastError = null;
        $notes = [];
        $read = [];
        $note = function (string $what, array $res, string $hint = '') use (&$notes, &$read) {
            if (!empty($res['denied'])) {
                $notes[] = $what . ': ' . preg_replace('/^WHM: /', '', (string) $res['error']) . $hint;
            } elseif (!empty($res['ok'])) {
                $read[] = strtolower($what);
            }
        };

        // 1. Fetch systemloadavg (Primary liveness & load averages)
        // 6.10.97: a login WHM refused is not sent again at every poll (pollSingleServer holds the reason): each poll
        // tried every saved login, and a server that counts failed logins blocks the WHMCS address for all of WHMCS.
        $held = self::$heldLogin;
        $loadRes = $held !== '' ? ['ok' => false, 'data' => '', 'error' => $held] : self::callWhmApi($baseUrl, 'systemloadavg?api.version=1', $user, $token, $pass);
        $note('Load', $loadRes);
        $rejected = $held === '' && (string) $loadRes['error'] === self::WHM_REJECTED;

        // The login's level: root (all privileges) or a reseller, and whether it may view server status.
        $access = strtolower($user) === 'root' ? 'root' : '';
        // A server that gave no answer at all is not asked four more times (each would wait for its own timeout).
        $dead = $held !== '' || (!$loadRes['ok'] && !preg_match('/HTTP error/', (string) $loadRes['error']));
        $none = ['ok' => false, 'data' => '', 'error' => (string) $loadRes['error']];
        $privRes = $dead ? $none : self::callWhmApi($baseUrl, 'myprivs?api.version=1', $user, $token, $pass);
        if ($privRes['ok']) {
            $pj = json_decode($privRes['data'], true);
            $privs = $pj['data']['privileges'][0] ?? $pj['data']['privileges'] ?? [];
            $on = is_array($privs) ? array_keys(array_filter($privs)) : [];
            $access = in_array('all', $on, true) ? 'root (all privileges)' : 'reseller (' . (in_array('status', $on, true) ? 'may view server status' : 'may not view server status') . ')';
        }
        if ($loadRes['ok'] && !empty($loadRes['data'])) {
            $reachable = true;
            $json = json_decode($loadRes['data'], true);
            if (isset($json['data']['one']) && is_numeric($json['data']['one'])) {
                $one = (float) $json['data']['one'];
                $five = (float) $json['data']['five'];
                $fifteen = (float) $json['data']['fifteen'];
                $loadStr = sprintf('%.2f, %.2f, %.2f', $one, $five, $fifteen);
                $stats['load_one'] = $one;
                $stats['load_five'] = $five;
                $stats['load_fifteen'] = $fifteen;
                $stats['server_load_val'] = $one;
            }
        } else {
            $lastError = $loadRes['error'];
        }

        // 2. Fetch listaccts (Hosted accounts & quotas)
        $acctRes = $dead ? $none : self::callWhmApi($baseUrl, 'listaccts?api.version=1', $user, $token, $pass);
        $note('Accounts', $acctRes);
        if ($acctRes['ok'] && !empty($acctRes['data'])) {
            $reachable = true;
            $json = json_decode($acctRes['data'], true);
            $acctList = $json['data']['acct'] ?? [];
            foreach ($acctList as $a) {
                $u = strtolower((string) ($a['user'] ?? ''));
                if ($u === '') continue;

                $diskUsed = (string) ($a['diskused'] ?? '0M');
                $diskLimit = (string) ($a['disklimit'] ?? '0M');
                $isSuspended = !empty($a['suspended']);
                $suspendReason = (string) ($a['suspendreason'] ?? '');
                $plan = (string) ($a['plan'] ?? '');
                $domain = (string) ($a['domain'] ?? '');

                $percent = 0;
                $usedMb = self::parseMegabytes($diskUsed);
                $limitMb = self::parseMegabytes($diskLimit);
                if ($limitMb > 0) {
                    $percent = round(($usedMb / $limitMb) * 100);
                }

                $accounts[$u] = [
                    'user' => $u,
                    'domain' => $domain,
                    'disk_used' => $diskUsed,
                    'disk_limit' => $diskLimit,
                    'percent' => $percent,
                    'suspended' => $isSuspended,
                    'suspend_reason' => $suspendReason,
                    'plan' => $plan,
                    // 6.10.24, Business reports (BiChecks): who owns the account (a reseller's accounts are not
                    // billed one by one), when it was made and since when it is suspended.
                    'owner' => strtolower((string) ($a['owner'] ?? '')),
                    'start' => (int) ($a['unix_startdate'] ?? 0),
                    'suspended_at' => (int) ($a['suspendtime'] ?? 0),
                ];

                if ($percent >= 98) {
                    $accountNotices[] = "Account '{$u}' is {$percent}% full ({$diskUsed} / {$diskLimit})";
                }
            }
        }

        // 3. Dynamic Service Discovery via WHM servicestatus API
        $servRes = $dead ? $none : self::callWhmApi($baseUrl, 'servicestatus?api.version=1', $user, $token, $pass);
        $note('Services', $servRes, ' (needs root, or a reseller with the View Server Status privilege)');
        if ($servRes['ok'] && !empty($servRes['data'])) {
            $reachable = true;
            $json = json_decode($servRes['data'], true);
            $rawList = $json['data']['service'] ?? $json['data']['services'] ?? [];

            if (is_array($rawList) && count($rawList) > 0) {
                foreach ($rawList as $s) {
                    $name = (string) ($s['name'] ?? '');
                    if ($name === '') continue;

                    $installed = !empty($s['installed']);
                    // WHM watches a service only when it is enabled and monitored; for the others it does not say
                    // whether they run, so a missing "running" there is "not watched", not "down".
                    $monitored = !empty($s['monitored']) && (!array_key_exists('enabled', $s) || !empty($s['enabled']));
                    $running = !empty($s['running']);
                    $version = !empty($s['version']) ? " ({$s['version']})" : '';

                    if (!$installed && !$monitored && !$running) continue;

                    $isUp = $running;
                    $status = $isUp ? 'ok' : ($monitored ? 'critical' : 'off');
                    $msg = "“{$name}” is " . ($isUp ? 'ok.' : ($monitored ? 'DOWN.' : 'not watched by WHM.'));

                    $services[] = [
                        'name' => $name,
                        'details' => ($isUp ? 'up' : ($monitored ? 'down' : 'not watched by WHM')) . $version,
                        'status' => $status,
                        'message' => $msg,
                        'monitored' => $monitored,
                    ];

                    if (!$isUp && $monitored) {
                        $serviceOutages[] = "Service '{$name}' is DOWN";
                    }
                }
            }
        }

        // 4. CPU count, memory and swap. WHM API 1 has no such function ("system_information" does not exist), so
        //    UAPI ServerInformation::get_information runs through WHM (uapi_cpanel) as one cPanel account.
        $acctUser = (string) (array_keys($accounts)[0] ?? '');
        if ($acctUser !== '') {
            $sysRes = self::callWhmApi($baseUrl, 'uapi_cpanel?api.version=1&cpanel.user=' . rawurlencode($acctUser) . '&cpanel.module=ServerInformation&cpanel.function=get_information', $user, $token, $pass);
            $info = $sysRes['ok'] ? self::serverInformation((string) $sysRes['data']) : [];
            $stats += $info;
            if (is_array(self::$trace) && self::$trace && $sysRes['ok']) {
                self::$trace[count(self::$trace) - 1]['answer'] = (self::$trace[count(self::$trace) - 1]['answer'] ?? '') . ($info ? ' (' . ($info['cpu_count'] ?? '?') . ' CPUs, memory ' . ($info['memory_used_percent'] ?? '?') . '%)' : ' (no CPU or memory values in the answer)');
            }
            if ($info) {
                $read[] = 'CPU count, memory';
            } else {
                $notes[] = 'CPU count and memory: ' . (!empty($sysRes['denied']) ? preg_replace('/^WHM: /', '', (string) $sysRes['error']) : 'WHM gave no values (ServerInformation)');
            }
        } else {
            $notes[] = 'CPU count and memory: need at least one cPanel account on this server to read them';
        }

        // 5. Fetch Real Filesystem & Partitions (whmapi1 getdiskusage; get_disk_usage is the per-account quota list)
        $diskRes = $dead ? $none : self::callWhmApi($baseUrl, 'getdiskusage?api.version=1', $user, $token, $pass);
        $note('Disks', $diskRes);
        if ($diskRes['ok'] && !empty($diskRes['data'])) {
            $reachable = true;
            $json = json_decode($diskRes['data'], true);
            $partitionList = $json['data']['partition'] ?? $json['data']['partitions'] ?? $json['data']['disk'] ?? [];
            // WHM gives sizes in kilobytes.
            $size = function ($v): string {
                if (!is_numeric($v)) {
                    return (string) $v;
                }
                $v = (float) $v;
                foreach (['K', 'M', 'G'] as $unit) {
                    if ($v < 1024) {
                        return round($v, 1) . $unit;
                    }
                    $v /= 1024;
                }
                return round($v, 1) . 'T';
            };

            if (!is_array($partitionList) || !$partitionList) {
                // An answer without a disk list must not read as "disks are fine".
                $read = array_values(array_diff($read, ['disks']));
                $notes[] = 'Disks: WHM answered without a disk list, so disk space is not watched on this server';
            }
            if (is_array($partitionList) && count($partitionList) > 0) {
                foreach ($partitionList as $p) {
                    $mount = (string) ($p['mount'] ?? $p['mountpoint'] ?? '');
                    if ($mount === '') continue;

                    $percentVal = (int) round((float) preg_replace('/[^0-9.]/', '', (string) ($p['percentage'] ?? $p['percent'] ?? '0')));
                    $total = $size($p['total'] ?? $p['size'] ?? '');
                    $used = $size($p['used'] ?? '');
                    $humanSize = ($used !== '' && $total !== '') ? " ({$used} / {$total})" : '';
                    // A disk out of file slots (inodes) is as full as one out of space: the worse figure counts.
                    $inodes = (int) round((float) preg_replace('/[^0-9.]/', '', (string) ($p['inodes_ipercentage'] ?? '0')));
                    if ($inodes > $percentVal) {
                        $percentVal = $inodes;
                        $humanSize = ' of its file slots (inodes)';
                    }

                    $status = 'ok';
                    $msg = "“Disk {$mount} ({$mount})” is ok.";
                    if ($percentVal >= 90) {
                        $status = 'critical';
                        $msg = "“Disk {$mount} ({$mount})” is CRITICALLY FULL ({$percentVal}%).";
                        $serviceOutages[] = "Disk {$mount} ({$mount}) is {$percentVal}% full (Critical)";
                    } elseif ($percentVal >= 80) {
                        $status = 'warning';
                        $msg = "“Disk {$mount} ({$mount})” is reporting warnings ({$percentVal}%).";
                        $systemWarnings[] = "Disk {$mount} ({$mount}) is {$percentVal}% full (Warning)";
                    }

                    $disks[] = [
                        'name' => "Disk {$mount} ({$mount})",
                        'mount' => $mount,
                        'percent' => $percentVal,
                        'details' => "{$percentVal}%" . $humanSize,
                        'status' => $status,
                        'message' => $msg,
                    ];
                }
            }
        }

        // Evaluate high load warning if applicable
        if (isset($stats['server_load_val']) && !empty($stats['cpu_count'])) {
            if ($stats['server_load_val'] > ($stats['cpu_count'] * 2.5)) {
                $systemWarnings[] = "High Server Load: {$stats['server_load_val']} on {$stats['cpu_count']} CPUs";
            }
        }

        // The port answers but WHM gave nothing (login refused, or WHM hangs): the server is up, and nothing on it
        // is being read. That is "not watched", never "fine".
        $unwatched = '';
        if (!$reachable) {
            $fp = @fsockopen($host, $port, $errno, $errstr, 2);
            if (is_resource($fp)) {
                fclose($fp);
                $reachable = true;
                $unwatched = (string) ($lastError ?: 'WHM gave no answer');
                $notes[] = 'Not watched: ' . rtrim($unwatched, '.') . '. The server answers on port ' . $port . ', but Sahdev cannot read anything on it.';
                $lastError = null;
            }
        }

        if (!$reachable) {
            $serviceOutages[] = "Server is unreachable on port {$port}";
        }

        return [
            'load' => $loadStr,
            'is_reachable' => $reachable,
            'unwatched' => $unwatched,
            // WHM refused every saved login just now: pollSingleServer does not ask again for LOGIN_RETRY_HOURS.
            'login_refused' => ($rejected && $unwatched !== '') ? $unwatched : '',
            'error' => !$reachable ? ($lastError ?: "Failed to connect to {$host} on port {$port}") : null,
            'accounts' => $accounts,
            'stats' => $stats,
            'services' => $services,
            'disks' => $disks,
            'flagged_service_outages' => $serviceOutages,
            'flagged_system_warnings' => $systemWarnings,
            'flagged_account_notices' => $accountNotices,
            'access' => $access,
            'notes' => array_merge(self::tokenNote($baseUrl, $user), $notes),
            'sources' => ['WHM API' . ($access !== '' ? " as {$access}" : '') . ': ' . ($read ? implode(', ', $read) : 'nothing readable')],
        ];
    }

    /**
     * Virtualizor Master/Slave Node Poller.
     */
    private static function pollVirtualizorServer(\stdClass $server): array
    {
        $host = trim((string) ($server->hostname ?: $server->ipaddress));
        $apiKey = trim((string) ($server->username ?? ''));
        $decPass = self::safeDecrypt($server->password ?? '');
        $apiPass = $decPass !== '' ? $decPass : trim((string) ($server->accesshash ?? ''));

        // The admin API listens on 4085 (https) and 4084 (http); 4083 and 4082 are the end-user panel.
        $portsToTry = [4085, 4084];
        if (!empty($server->port) && !in_array((int) $server->port, $portsToTry, true)) {
            array_unshift($portsToTry, (int) $server->port);
        }
        $apiAnswered = false;
        $panelUp = false;
        $answerKeys = '';

        $reachable = false;
        $loadStr = null;
        $stats = [];
        $accounts = [];
        $services = [];
        $disks = [];
        $serviceOutages = [];
        $systemWarnings = [];
        $accountNotices = [];
        $lastError = null;

        $held = self::$heldLogin;
        $refused = false;
        foreach ($held !== '' ? [] : $portsToTry as $port) {
            $scheme = $port === 4084 ? 'http://' : 'https://';
            // The admin API signs in with adminapikey and adminapipass (Virtualizor docs: Admin API > Authentication).
            $baseUrl = "{$scheme}{$host}:{$port}/index.php?api=json&adminapikey=" . rawurlencode($apiKey) . "&adminapipass=" . rawurlencode($apiPass);
            // The Virtualizor module of WHMCS sends this second form in the same request (8 random characters, then
            // md5 of password + those characters); a node that refuses the pair above signs in by it.
            $salt = bin2hex(random_bytes(4));
            $baseUrl .= '&apikey=' . rawurlencode($salt . md5($apiPass . $salt));

            // act=manageserver is the node's CPU, RAM and disk use right now (act=server_stats is a month's history).
            $statRes = self::curlGet($baseUrl . "&act=manageserver");
            if ($statRes['ok']) {
                $json = json_decode((string) $statRes['data'], true);
                if (!is_array($json)) {
                    // A login page, or an empty redirect to it, instead of API data: the panel is up, the API key or password is not accepted.
                    $lastError = 'the panel answered, but not with API data (check the API key and API password of this server in WHMCS)';
                    $panelUp = true;
                    $refused = true;
                }
                if (is_array($json)) {
                    $reachable = true;
                    $apiAnswered = true;
                    $usage = is_array($json['usage'] ?? null) ? $json['usage'] : $json;
                    if (is_numeric($usage['cpu']['percent'] ?? null)) {
                        $stats['cpu_percent'] = (float) $usage['cpu']['percent'];
                    }
                    if (is_numeric($usage['ram']['percent'] ?? null)) {
                        $stats['memory_used_percent'] = (float) $usage['ram']['percent'];
                    }
                    if (is_numeric($usage['ram']['swap'] ?? null) && (float) $usage['ram']['swap'] > 0 && is_numeric($usage['ram']['swap_used'] ?? null)) {
                        $stats['swap_used_percent'] = round((float) $usage['ram']['swap_used'] / (float) $usage['ram']['swap'] * 100, 2);
                    }
                    foreach ((array) ($usage['disk'] ?? []) as $mount => $d) {
                        if (!is_array($d) || !is_numeric($d['percent'] ?? null) || strpos((string) $mount, '/') !== 0) {
                            continue;
                        }
                        $dVal = (int) round((float) $d['percent']);
                        $status = $dVal >= 90 ? 'critical' : ($dVal >= 80 ? 'warning' : 'ok');
                        $human = (is_numeric($d['used_gb'] ?? null) && is_numeric($d['limit_gb'] ?? null)) ? ' (' . round((float) $d['used_gb'], 1) . 'G / ' . round((float) $d['limit_gb'], 1) . 'G)' : '';
                        $disks[] = [
                            'name' => "Disk {$mount}",
                            'mount' => (string) $mount,
                            'percent' => $dVal,
                            'details' => "{$dVal}%" . $human,
                            'status' => $status,
                            'message' => "“Disk {$mount}” is " . ($status !== 'ok' ? 'reporting warnings.' : 'ok.'),
                        ];
                    }
                    if (!$stats && !$disks) {
                        $answerKeys = implode(', ', array_slice(array_map('strval', array_keys($json)), 0, 12));
                        // Seen live (6.10.73): the panel answers a refused request with its own "error" text. Show it, never only the word.
                        $said = array_filter((array) ($json['error'] ?? []), 'is_scalar');
                        if ($said) {
                            $refused = true;
                            $answerKeys = 'the panel said: ' . substr(trim(strip_tags(self::redact(implode('; ', array_map('strval', $said))))), 0, 200);
                        }
                    }

                    // Fetch VPS list
                    $vsRes = self::curlGet($baseUrl . "&act=vs");
                    if ($vsRes['ok'] && !empty($vsRes['data'])) {
                        $vJson = json_decode($vsRes['data'], true);
                        $vpsList = (array) ($vJson['vs'] ?? []);
                        foreach ($vpsList as $vpsId => $v) {
                            $vHost = (string) ($v['hostname'] ?? $v['vps_name'] ?? 'VPS #' . $vpsId);
                            $ram = (string) ($v['ram'] ?? '0') . ' MB';
                            $disk = (string) ($v['space'] ?? '0') . ' GB';
                            $isSusp = !empty($v['suspended']);
                            $accounts['vps_' . $vpsId] = [
                                'user' => $vHost,
                                'domain' => $vHost,
                                'disk_used' => $disk,
                                'disk_limit' => $disk,
                                'percent' => 0,
                                'suspended' => $isSusp,
                                'suspend_reason' => $isSusp ? 'Suspended' : '',
                                'plan' => "RAM: {$ram}, Disk: {$disk}",
                            ];
                        }
                    }

                    break;
                }
            } else {
                $lastError = $statRes['error'];
            }
        }

        $vNodeOnline = $apiAnswered || $panelUp;
        foreach ($vNodeOnline ? [] : $portsToTry as $p) {
            $vNodeOnline = $vNodeOnline || self::probeHostAlive($host, (int) $p);
        }
        if ($vNodeOnline) {
            $reachable = true;
        }

        // Port checks only: the Virtualizor API reports no service states.
        $sshUp = self::probeHostAlive($host, 22);
        $services[] = [
            'name' => 'Virtualizor panel (port 4085/4084)',
            'details' => $vNodeOnline ? 'port open' : 'port closed',
            'status' => $vNodeOnline ? 'ok' : 'critical',
            'message' => $vNodeOnline ? 'Virtualizor panel port is open.' : 'Virtualizor panel port is closed.',
        ];
        $services[] = [
            'name' => 'SSH (port 22)',
            'details' => $sshUp ? 'port open' : 'port closed',
            'status' => $sshUp ? 'ok' : 'critical',
            'message' => $sshUp ? 'SSH port is open.' : 'SSH port is closed.',
        ];
        $vRead = array_keys(array_filter(['CPU' => isset($stats['cpu_percent']), 'RAM' => isset($stats['memory_used_percent']), 'disk' => (bool) $disks]));
        $vWhy = $held !== '' ? $held : ($apiAnswered ? ('the answer had no CPU, RAM or disk figures' . ($answerKeys !== '' ? (strpos($answerKeys, 'the panel said: ') === 0 ? " ({$answerKeys})" : " (it had: {$answerKeys})") : '')) : ($lastError ?: 'the API gave no answer'));

        if (!$reachable) {
            $serviceOutages[] = "Virtualizor node unreachable on port 4085/4084";
        }

        return [
            'load' => $loadStr,
            'is_reachable' => $reachable,
            // The panel port is open but the API gave nothing: up, and not watched.
            'unwatched' => ($reachable && !$vRead) ? $vWhy : '',
            // The panel refused the login just now: pollSingleServer does not ask again for LOGIN_RETRY_HOURS.
            'login_refused' => ($held === '' && $refused && !$vRead) ? $vWhy : '',
            'error' => !$reachable ? ($lastError ?: "Virtualizor node unreachable on port 4085/4084") : null,
            'accounts' => $accounts,
            'stats' => $stats,
            'services' => $services,
            'disks' => $disks,
            'flagged_service_outages' => $serviceOutages,
            'flagged_system_warnings' => $systemWarnings,
            'flagged_account_notices' => $accountNotices,
            'sources' => ['Virtualizor API: ' . ($vRead ? implode(', ', $vRead) : 'no node stats') . '; port checks: 4085/4084, 22'],
            'notes' => $vRead ? [] : ['Node stats: ' . $vWhy],
        ];
    }

    /**
     * Plesk REST Poller
     */
    private static function pollPleskServer(\stdClass $server): array
    {
        $host = trim((string) ($server->hostname ?: $server->ipaddress));
        $pass = self::safeDecrypt($server->password ?? '');
        $user = trim((string) ($server->username ?? ''));

        if (empty($host) || empty($user) || empty($pass)) {
            return ['load' => null, 'is_reachable' => false, 'error' => 'Missing Plesk credentials', 'accounts' => [], 'stats' => [], 'services' => [], 'disks' => [], 'flagged_service_outages' => ['Missing credentials'], 'flagged_system_warnings' => [], 'flagged_account_notices' => []];
        }

        $url = 'https://' . $host . ':8443/api/v2/server';
        $headers = [
            'Authorization: Basic ' . base64_encode("{$user}:{$pass}"),
            'Accept: application/json',
        ];

        $res = self::curlGet($url, $headers);
        $reachable = $res['ok'];
        $loadStr = null;
        $stats = [];
        $services = [];
        $disks = [];
        $serviceOutages = [];
        $systemWarnings = [];

        if ($res['ok'] && !empty($res['data'])) {
            $json = json_decode($res['data'], true);
            if (isset($json['stat']['loadAvg'])) {
                $loadStr = (string) $json['stat']['loadAvg'];
                $stats['load_one'] = (float) $loadStr;
            }
            // Service states come with the real Plesk poller (6.5.0); until then only "the API answers".
        } else {
            $serviceOutages[] = "Plesk server unreachable on port 8443";
        }

        return [
            'load' => $loadStr,
            'is_reachable' => $reachable,
            'error' => $res['error'],
            'accounts' => [],
            'stats' => $stats,
            'services' => $services,
            'disks' => $disks,
            'flagged_service_outages' => $serviceOutages,
            'flagged_system_warnings' => $systemWarnings,
            'flagged_account_notices' => [],
            'sources' => [$reachable ? 'Plesk API answers: reachability only (service status comes later)' : 'Plesk API did not answer'],
        ];
    }

    /**
     * DirectAdmin API Poller
     */
    private static function pollDirectAdminServer(\stdClass $server): array
    {
        $host = trim((string) ($server->hostname ?: $server->ipaddress));
        $user = trim((string) ($server->username ?? ''));
        $pass = self::safeDecrypt($server->password ?? '');

        if (empty($host) || empty($user) || empty($pass)) {
            return ['load' => null, 'is_reachable' => false, 'error' => 'Missing DirectAdmin credentials', 'accounts' => [], 'stats' => [], 'services' => [], 'disks' => [], 'flagged_service_outages' => ['Missing credentials'], 'flagged_system_warnings' => [], 'flagged_account_notices' => []];
        }

        $url = 'https://' . $host . ':2222/CMD_API_SYSTEM_INFO';
        $headers = [
            'Authorization: Basic ' . base64_encode("{$user}:{$pass}"),
        ];

        $res = self::curlGet($url, $headers);
        $loadStr = null;
        $stats = [];
        $services = [];
        $disks = [];
        $serviceOutages = [];
        $systemWarnings = [];

        if ($res['ok'] && !empty($res['data'])) {
            parse_str($res['data'], $parsed);
            if (!empty($parsed['load'])) {
                $loadStr = (string) $parsed['load'];
                $stats['load_one'] = (float) $loadStr;
            }
            // Service states come with the real DirectAdmin poller (6.5.0); until then only "the API answers".
        } else {
            $serviceOutages[] = "DirectAdmin server unreachable on port 2222";
        }

        return [
            'load' => $loadStr,
            'is_reachable' => $res['ok'],
            'error' => $res['error'],
            'accounts' => [],
            'stats' => $stats,
            'services' => $services,
            'disks' => $disks,
            'flagged_service_outages' => $serviceOutages,
            'flagged_system_warnings' => $systemWarnings,
            'flagged_account_notices' => [],
            'sources' => [$res['ok'] ? 'DirectAdmin API answers: reachability only (service status comes later)' : 'DirectAdmin API did not answer'],
        ];
    }

    /**
     * Generic server port probe.
     */
    private static function pollGenericServer(\stdClass $server): array
    {
        $host = trim((string) ($server->hostname ?: $server->ipaddress));
        $reachable = self::probeHostAlive($host, 80) || self::probeHostAlive($host, 443);

        return [
            'load' => null,
            'is_reachable' => $reachable,
            'error' => !$reachable ? "Host unreachable on port 80/443" : null,
            'accounts' => [],
            'stats' => [],
            'services' => [
                ['name' => 'Web Service', 'details' => $reachable ? 'up' : 'down', 'status' => $reachable ? 'ok' : 'critical', 'message' => $reachable ? '“Web Service” is ok.' : 'Web Service is down']
            ],
            'disks' => [],
            'sources' => ['Port 80/443 only (no panel API for this server type yet)'],
            'flagged_service_outages' => !$reachable ? ["🚨 Host unreachable on port 80/443"] : [],
            'flagged_system_warnings' => [],
            'flagged_account_notices' => [],
        ];
    }

    /**
     * Execute WHM API call with automatic authorization failover.
     */
    /**
     * The API token WHMCS keeps for a server (tblservers.accesshash) as login candidates for callWhmApi: the value
     * decrypted the way WHMCS decrypts the server password first (when it decrypts to a token), then the stored text.
     */
    public static function whmTokens($accesshash): array
    {
        $raw = preg_replace('/\s+/', '', (string) $accesshash);
        $dec = preg_replace('/\s+/', '', self::safeDecrypt((string) $accesshash));
        $out = [];
        if ($dec !== '' && $dec !== $raw && preg_match('/^[A-Za-z0-9]{16,}$/', $dec)) {
            $out['API token (decrypted)'] = $dec;
        }
        if ($raw !== '') {
            $out['API token'] = $raw;
        }

        return $out;
    }

    /**
     * @param string|array $token one token, or whmTokens() candidates (label => token)
     * @param string|null  $body  form fields for a POST (a change). A change is never sent twice: only a login WHM
     *                            refused outright (401/403, so nothing ran) lets the next login try.
     */
    public static function callWhmApi(string $baseUrl, string $endpoint, string $user, $token, string $pass, ?string $body = null): array
    {
        $url = $baseUrl . $endpoint;
        $key = $baseUrl . '|' . $user;
        $tokens = is_array($token) ? $token : ['API token' => preg_replace('/\r|\n/', '', trim((string) $token))];
        // Each API token ("whm", then the older "WHM" prefix), then the password.
        $logins = [];
        foreach ($tokens as $label => $value) {
            if ((string) $value !== '') {
                $logins[$label] = "Authorization: whm {$user}:{$value}";
                $logins[$label . ' (WHM prefix)'] = "Authorization: WHM {$user}:{$value}";
            }
        }
        if ($user !== '' && $pass !== '') {
            $logins['password'] = 'Authorization: Basic ' . base64_encode("{$user}:{$pass}");
        }
        // The login that worked earlier in this run goes first; a token WHM refused is not tried again.
        $known = self::$whmLogin[$key] ?? null;
        if ($known !== null && isset($logins[$known])) {
            $logins = $known === 'password' ? ['password' => $logins['password']] : [$known => $logins[$known]] + $logins;
        }
        foreach ($logins as $label => $header) {
            if (self::$giveUpAt !== null && microtime(true) >= self::$giveUpAt) {
                return ['ok' => false, 'data' => '', 'error' => 'WHM did not answer in time'];
            }
            $res = self::curlGet($url, [$header, 'Accept: application/json'], $body);
            if (is_array(self::$trace) && self::$trace) {
                self::$trace[count(self::$trace) - 1]['auth'] = $label;
            }
            if ($res['ok']) {
                self::$whmLogin[$key] = $label;
                return self::whmAnswer($res, $label);
            }
            // Only a refused login is worth trying the next login. A server that does not answer is not a wrong
            // password: say what really happened, so a server that is down counts as down.
            if (!preg_match('/HTTP error 40[13]/', (string) $res['error'])) {
                return ['ok' => false, 'data' => '', 'error' => (string) ($res['error'] ?: 'no answer')];
            }
            if ($label !== 'password' && preg_match('/HTTP error (40[13])/', (string) $res['error'], $m)) {
                self::$whmTokenRefused[$key] = (int) $m[1];
            }
        }

        return [
            'ok' => false,
            'data' => '',
            'error' => self::WHM_REJECTED,
        ];
    }

    /** A note when WHM refused the server's API token in this run but the password worked. */
    private static function tokenNote(string $baseUrl, string $user): array
    {
        $key = $baseUrl . '|' . $user;
        $code = self::$whmTokenRefused[$key] ?? 0;
        if (!$code || (self::$whmLogin[$key] ?? '') !== 'password') {
            return [];
        }

        return ["API token: WHM refused the token saved for this server in WHMCS (HTTP {$code}), so Sahdev used the saved password. Monitoring works; the token itself may be expired or limited to other IP addresses in WHM."];
    }

    /**
     * CPU count, memory and swap (percent) from UAPI ServerInformation::get_information as returned through WHM's
     * uapi_cpanel: items like {"name":"CPU Count","value":"2"} and {"name":"Memory Used","value":"44.12%"}.
     */
    public static function serverInformation(string $json): array
    {
        $j = json_decode($json, true);
        $items = $j['data']['uapi']['data'] ?? [];
        if (isset($items['result']['data'])) {
            $items = $items['result']['data'];
        }
        $out = [];
        foreach (is_array($items) ? $items : [] as $it) {
            $name = strtolower(trim((string) ($it['name'] ?? '')));
            $val = rtrim(trim((string) ($it['value'] ?? '')), '% ');
            if ($name === 'cpu count' && (int) $val > 0) {
                $out['cpu_count'] = (int) $val;
            } elseif ($name === 'memory used' && is_numeric($val)) {
                $out['memory_used_percent'] = (float) $val;
            } elseif ($name === 'swap' && is_numeric($val)) {
                $out['swap_used_percent'] = (float) $val;
            }
        }

        return $out;
    }

    /** WHM refuses a function it does not allow with HTTP 200 and metadata.result 0 ("Access denied"): not a success. */
    private static function whmAnswer(array $res, string $auth): array
    {
        $json = json_decode((string) $res['data'], true);
        $refused = is_array($json) && isset($json['metadata']['result']) && (int) $json['metadata']['result'] === 0;
        $reason = $refused ? (string) ($json['metadata']['reason'] ?? 'refused') : '';
        if (is_array(self::$trace) && self::$trace) {
            self::$trace[count(self::$trace) - 1] += ['auth' => $auth, 'answer' => $refused ? 'WHM: ' . mb_strimwidth($reason, 0, 160, '…') : 'WHM: OK'];
        }

        return $refused ? ['ok' => false, 'data' => $res['data'], 'error' => 'WHM: ' . $reason, 'denied' => true] : $res;
    }

    /**
     * Fast TCP Socket Liveness probe
     */
    private static function probeHostAlive(string $host, int $port = 80): bool
    {
        if (empty($host)) return false;
        $start = microtime(true);
        $fp = @fsockopen($host, $port, $errno, $errstr, 2);
        $ok = is_resource($fp);
        if ($ok) {
            fclose($fp);
        }
        if (is_array(self::$trace)) {
            self::$trace[] = ['call' => "tcp://{$host}:{$port}", 'code' => 0, 'ms' => (int) round((microtime(true) - $start) * 1000), 'ok' => $ok, 'error' => $ok ? '' : (string) $errstr, 'bytes' => 0];
        }
        return $ok;
    }

    /** A URL for "Test now": key, password and token values replaced by ***. Headers are never recorded. */
    public static function redact(string $url): string
    {
        return preg_replace('/([?&](?:adminapikey|adminapipass|apikey|apipass|api_key|apiuser|token|password|pass|passwd|key|hash)=)[^&#]*/i', '$1***', $url);
    }

    /**
     * Retrieve cached server health snapshot.
     */
    public static function getServerHealth(int $serverId): ?array
    {
        if ($serverId <= 0 || !Capsule::schema()->hasTable('tblsahdevcli_server_telemetry')) {
            return null;
        }

        $row = Capsule::table('tblsahdevcli_server_telemetry')->where('server_id', $serverId)->first();
        if (!$row) {
            return null;
        }

        $statsParsed = !empty($row->server_stats_json) ? json_decode($row->server_stats_json, true) : [];

        return [
            'server_id' => (int) $row->server_id,
            'server_name' => (string) $row->server_name,
            'server_host' => (string) $row->server_host,
            'server_type' => (string) $row->server_type,
            'server_load' => (string) $row->server_load,
            'is_reachable' => (bool) $row->is_reachable,
            'error' => (string) $row->reachability_error,
            'accounts' => !empty($row->accounts_data_json) ? json_decode($row->accounts_data_json, true) : [],
            'stats' => $statsParsed,
            'services' => $statsParsed['services'] ?? [],
            'disks' => $statsParsed['disks'] ?? [],
            'flagged_service_outages' => $statsParsed['flagged_service_outages'] ?? [],
            'flagged_system_warnings' => $statsParsed['flagged_system_warnings'] ?? [],
            'flagged_account_notices' => $statsParsed['flagged_account_notices'] ?? [],
            'last_polled_at' => (string) $row->last_polled_at,
        ];
    }

    /**
     * Retrieve specific account quota & status snapshot.
     */
    public static function getAccountHealth(int $serverId, string $username): ?array
    {
        $srv = self::getServerHealth($serverId);
        if (!$srv || empty($username)) {
            return null;
        }

        $u = strtolower(trim($username));
        $accts = $srv['accounts'] ?? [];
        if (isset($accts[$u])) {
            $accts[$u]['server_load'] = $srv['server_load'];
            $accts[$u]['server_name'] = $srv['server_name'];
            $accts[$u]['is_reachable'] = $srv['is_reachable'];
            return $accts[$u];
        }

        return null;
    }

    /**
     * Build concise health summary string for prompt context & UI badge.
     */
    public static function formatHealthSummary(int $serverId, string $username = ''): string
    {
        $srv = self::getServerHealth($serverId);
        if (!$srv) {
            return '';
        }

        $parts = [];
        $srvName = $srv['server_name'] ?: 'Server #' . $serverId;

        if (!$srv['is_reachable']) {
            return "⚠️ [SERVER STATUS ALERT: {$srvName} is UNREACHABLE or timed out]";
        }

        if (!empty($srv['server_load'])) {
            $parts[] = "Server Load: {$srv['server_load']}";
        }

        $disks = $srv['disks'] ?? [];
        foreach ($disks as $d) {
            if (($d['status'] ?? '') === 'warning' || ($d['status'] ?? '') === 'critical') {
                $parts[] = "⚠️ Disk {$d['mount']} is {$d['percent']}% full";
            }
        }

        if (!empty($username)) {
            $acct = self::getAccountHealth($serverId, $username);
            if ($acct) {
                if (!empty($acct['suspended'])) {
                    $reason = !empty($acct['suspend_reason']) ? " ({$acct['suspend_reason']})" : '';
                    $parts[] = "⚠️ ACCOUNT IS SUSPENDED IN CONTROL PANEL{$reason}";
                }
                if (!empty($acct['percent'])) {
                    $parts[] = "Disk Quota: {$acct['percent']}% used ({$acct['disk_used']} / {$acct['disk_limit']})";
                }
            }
        }

        return $parts !== [] ? ("[LIVE SERVER TELEMETRY ({$srvName}) — " . implode(' | ', $parts) . "]") : '';
    }

    private static function parseMegabytes(string $sizeStr): float
    {
        $s = trim(strtoupper($sizeStr));
        if (is_numeric($s)) return (float) $s;
        if (strpos($s, 'G') !== false) return (float) $s * 1024;
        if (strpos($s, 'T') !== false) return (float) $s * 1024 * 1024;
        if (strpos($s, 'K') !== false) return (float) $s / 1024;
        return (float) $s;
    }

    /** @param string|null $body form fields: the request is a POST then */
    private static function curlGet(string $url, array $headers = [], ?string $body = null): array
    {
        if (self::$curl) {
            $start = microtime(true);
            list($res, $code, $err) = call_user_func(self::$curl, $url, $headers, $body);
            return self::curlResult($url, $res, (int) $code, (string) $err, $start);
        }
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        $limit = $body !== null ? self::CHANGE_TIMEOUT_SEC : self::HTTP_TIMEOUT_SEC;
        $left = self::$giveUpAt !== null ? max(1, (int) ceil(self::$giveUpAt - microtime(true))) : $limit;
        // A caller that set its own give-up time has chosen the limit (the error log read may wait longer than the usual cap).
        curl_setopt($ch, CURLOPT_TIMEOUT, self::$giveUpAt !== null ? $left : $limit);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, min(3, $left));
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
            $headers[] = 'Expect:'; // no "100-continue" round trip: some servers answer it late or not at all
        }
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 0);
        curl_setopt($ch, CURLOPT_USERAGENT, 'Sahdev-ServerTelemetry/1.0');
        if (!empty($headers)) {
            curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        }

        $start = microtime(true);
        $res = curl_exec($ch);
        $err = curl_error($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        return self::curlResult($url, $res, (int) $code, (string) $err, $start);
    }

    /** @param string|false $res */
    private static function curlResult(string $url, $res, int $code, string $err, float $start): array
    {
        $ok = ($res !== false && $code >= 200 && $code < 400);
        if (is_array(self::$trace)) {
            self::$trace[] = ['call' => self::redact($url), 'code' => (int) $code, 'ms' => (int) round((microtime(true) - $start) * 1000),
                'ok' => $ok, 'error' => (string) ($err ?: ($code >= 400 ? "HTTP error {$code}" : '')), 'bytes' => strlen((string) $res)];
        }

        return [
            'ok' => $ok,
            'data' => $res ?: '',
            'error' => $err ?: ($code >= 400 ? "HTTP error {$code}" : null),
        ];
    }
}
