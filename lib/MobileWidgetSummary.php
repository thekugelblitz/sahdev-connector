<?php

namespace SahdevCloud\Lib;

use WHMCS\Database\Capsule;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

/**
 * mobile_widget_summary: the small numbers the staff app's home-screen widgets show. Numbers only,
 * plus the active incident's title: no client names, emails or ticket subjects, because a home
 * screen is visible to anyone holding the phone.
 *
 * Each part follows the same permission as its screen in the app; a part the admin may not see is
 * null, and a part that fails is null too, so one broken table never blanks the other widgets.
 */
final class MobileWidgetSummary
{
    public static function forAdmin(int $adminId): array
    {
        return [
            'status'       => 'success',
            'generated_at' => date('c'),
            'tickets'      => self::safe(function () use ($adminId) { return self::tickets($adminId); }),
            'chats'        => self::safe(function () use ($adminId) { return self::chats($adminId); }),
            'incidents'    => self::safe(function () use ($adminId) { return self::incidents($adminId); }),
            'presence'     => self::safe(function () use ($adminId) { return self::presence($adminId); }),
            'my_week'      => self::safe(function () use ($adminId) { return self::myWeek($adminId); }),
        ];
    }

    /**
     * This week's solved count and average first reply, from the same numbers as mobile_my_stats
     * (lib/StaffStats.php). Null where that class is not installed, so the widget hides.
     */
    public static function myWeek(int $adminId): ?array
    {
        $class = __NAMESPACE__ . '\\StaffStats';
        if (!class_exists($class)) {
            return null;
        }
        $week = $class::forAdmin($adminId, 1)['weeks'][0] ?? null;
        if (!is_array($week)) {
            return null;
        }
        $first = $week['avg_first_reply_min'] ?? null;
        return [
            'solved'              => (int) ($week['solved'] ?? 0),
            'avg_first_reply_min' => $first === null ? null : (int) $first,
        ];
    }

    /** Awaiting reply, all active, flagged to me, and how long the oldest awaiting ticket has waited. */
    public static function tickets(int $adminId): ?array
    {
        // Same rule and department scope as the app's ticket list.
        if (MobileAccess::denial('mobile_tickets', $adminId) !== null) {
            return null;
        }
        $list = MobileApiService::getTickets($adminId, 'awaiting_reply', '', 1, 1, 'lastreply_asc');
        $counts = (array) ($list['counts'] ?? []);
        $oldest = (string) ($list['tickets'][0]['last_reply_at'] ?? '');
        return [
            'open'            => (int) ($counts['awaiting_reply'] ?? 0),
            'active'          => (int) ($counts['active'] ?? 0),
            'mine'            => (int) ($counts['flagged'] ?? 0),
            'oldest_wait_min' => $oldest !== '' ? self::minutesSince($oldest) : null,
        ];
    }

    /** Live chats where the visitor asked for a person and nobody has closed it yet. */
    public static function chats(int $adminId): ?array
    {
        if (!PermissionService::hasPermission($adminId, PermissionService::PERM_CLIENT_CHAT_MANAGE)) {
            return null;
        }
        $q = function () {
            return Capsule::table('tblsahdevcli_chat_sessions')
                ->where('session_type', 'client_livechat')
                ->where('summon_status', 'requested')
                ->whereNotIn('status', ['closed', 'escalated_ticket']);
        };
        $waiting = (int) $q()->count();
        $first = $waiting > 0 ? $q()->whereNotNull('summoned_at')->min('summoned_at') : null;
        return [
            'waiting'          => $waiting,
            'longest_wait_min' => $first ? self::minutesSince((string) $first) : null,
        ];
    }

    /** The newest open incident (planned maintenance and notices left out), or active => null when all is clear. */
    public static function incidents(int $adminId): ?array
    {
        if (!IncidentFeed::canManage($adminId)) {
            return null;
        }
        $open = Capsule::table(IncidentCenterService::TABLE)
            ->whereIn('status', IncidentCenterService::OPEN)
            ->orderBy('id', 'desc')
            ->limit(50)
            ->get()
            ->all();
        $open = array_values(array_filter($open, function ($inc) { return IncidentCenterService::kindOf($inc) === 'incident'; }));
        $top = $open[0] ?? null;
        return [
            'open'   => count($open),
            // 6.10.88: the card does not say "All clear" while a server cannot be read (app 2.2.43 reads it).
            'unwatched' => IncidentServersPage::unwatchedNow(),
            'active' => $top ? [
                'title' => DisplayText::plain($top->title),
                'status' => (string) $top->status,
                'since' => $top->detected_at ? date('c', strtotime((string) $top->detected_at)) : null,
            ] : null,
        ];
    }

    /** On duty unless the admin set "Away" in the app (MobilePresence). */
    public static function presence(int $adminId): array
    {
        $state = MobilePresence::state($adminId);
        return [
            'on_duty'    => empty($state['away']),
            'away_until' => $state['away_until'] ?? null,
            'indefinite' => !empty($state['indefinite']),
        ];
    }

    private static function minutesSince(string $when): ?int
    {
        $ts = strtotime($when);
        return $ts ? max(0, (int) floor((time() - $ts) / 60)) : null;
    }

    private static function safe(callable $part): ?array
    {
        try {
            return $part();
        } catch (\Throwable $e) {
            return null;
        }
    }
}
