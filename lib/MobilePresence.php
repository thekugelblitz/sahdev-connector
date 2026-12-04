<?php

namespace SahdevCloud\Lib;

use WHMCS\Database\Capsule;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

/**
 * "Away" in the staff app, for a set time (30 minutes, an hour, until tomorrow morning) or until the
 * staff member comes back. Kept in tblsahdevcli_admin_presence.app_away_until, so phone alerts sent to
 * all staff skip an admin who is away (FirebasePushService::sendToAllStaff). The WHMCS Live Console's
 * own presence (is_online, last_seen_at) is not changed.
 */
final class MobilePresence
{
    /** "Until I turn it back on": a date far enough away. */
    public const UNTIL_BACK = '2099-12-31 23:59:59';
    /** The longest timed away: a week. */
    public const MAX_MINUTES = 10080;

    /** mobile_presence: GET reads it; POST sets away_minutes (0 = back now, -1 = until back, 1..10080). */
    public static function handle(int $adminId, array $in, string $method): array
    {
        if (strtoupper($method) === 'POST' && array_key_exists('away_minutes', $in)) {
            $minutes = (int) $in['away_minutes'];
            if ($minutes < -1 || $minutes > self::MAX_MINUTES) {
                return ['status' => 'error', 'error_code' => 'invalid', 'message' => 'Away can last up to a week.'];
            }
            self::set($adminId, $minutes);
        }
        return self::state($adminId);
    }

    public static function set(int $adminId, int $minutes): void
    {
        if (!self::ready()) {
            return;
        }
        $until = null;
        if ($minutes === -1) {
            $until = self::UNTIL_BACK;
        } elseif ($minutes > 0) {
            $until = date('Y-m-d H:i:s', time() + $minutes * 60);
        }
        $now = date('Y-m-d H:i:s');
        if (Capsule::table('tblsahdevcli_admin_presence')->where('admin_id', $adminId)->exists()) {
            Capsule::table('tblsahdevcli_admin_presence')->where('admin_id', $adminId)->update(['app_away_until' => $until, 'updated_at' => $now]);
        } else {
            Capsule::table('tblsahdevcli_admin_presence')->insert([
                'admin_id'       => $adminId,
                'is_online'      => 0,
                'app_away_until' => $until,
                'created_at'     => $now,
                'updated_at'     => $now,
            ]);
        }
    }

    public static function state(int $adminId): array
    {
        $until = self::ready() ? Capsule::table('tblsahdevcli_admin_presence')->where('admin_id', $adminId)->value('app_away_until') : null;
        $away = $until !== null && (string) $until > date('Y-m-d H:i:s');
        return [
            'status'     => 'success',
            'away'       => $away,
            'indefinite' => $away && (string) $until === self::UNTIL_BACK,
            'away_until' => $away ? date('c', strtotime((string) $until)) : null,
        ];
    }

    /** Admins away from the app right now (their phones get no all-staff alerts). */
    public static function awayAdminIds(): array
    {
        if (!self::ready()) {
            return [];
        }
        return array_map('intval', Capsule::table('tblsahdevcli_admin_presence')
            ->where('app_away_until', '>', date('Y-m-d H:i:s'))
            ->pluck('admin_id')
            ->all());
    }

    private static function ready(): bool
    {
        static $ready = null;
        if ($ready === null) {
            try {
                $ready = Capsule::schema()->hasColumn('tblsahdevcli_admin_presence', 'app_away_until');
            } catch (\Throwable $e) {
                $ready = false;
            }
        }
        return $ready;
    }
}
