<?php

namespace SahdevCloud\Lib;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

use WHMCS\Database\Capsule;
use Carbon\Carbon;

require_once __DIR__ . '/IncidentCenterService.php';
require_once __DIR__ . '/ModuleLogger.php';
if (!class_exists(__NAMESPACE__ . '\PermissionService', false)) {
    require_once __DIR__ . '/PermissionService.php';
}

/**
 * The people who handle an incident and the alerts staff get.
 *
 * People (tblsahdevcli_incident_people): the first admin who clicks "I'm on it" leads it (an Open incident becomes
 * "Being handled"); others join as helpers or are invited ("Ask for help").
 *
 * Alerts (tblsahdevcli_staff_alerts): one row per admin, so the phone app, the browser and the header popover show the
 * same list. Each alert is also sent as a phone push (event_type "incident", with the incident id) when push is on.
 * Everyone with Incident access gets new incidents and warnings; an open incident nobody leads is reminded again
 * every incident_remind_minutes (stored with the addon's settings in tbladdonmodules; 0 turns reminders off).
 */
class IncidentTeam
{
    const PEOPLE = 'tblsahdevcli_incident_people';
    const ALERTS = 'tblsahdevcli_staff_alerts';
    const ROLES = ['lead' => 'Lead', 'helper' => 'Helping', 'invited' => 'Asked to help'];
    const REMIND_DEFAULT = 15;

    /** Active admins whose role may manage incidents. @return int[] */
    public static function staffWithAccess(): array
    {
        $out = [];
        try {
            foreach (Capsule::table('tbladmins')->where('disabled', 0)->pluck('id')->all() as $id) {
                if (PermissionService::hasPermission((int) $id, PermissionService::PERM_INCIDENTS_MANAGE)) {
                    $out[] = (int) $id;
                }
            }
        } catch (\Throwable $e) {
            ModuleLogger::warning('IncidentTeam.staff', $e->getMessage(), null);
        }

        return $out;
    }

    /** admin id => "First Last" (or username). */
    public static function names(array $adminIds): array
    {
        $out = [];
        if (!$adminIds) {
            return $out;
        }
        foreach (Capsule::table('tbladmins')->whereIn('id', array_unique(array_map('intval', $adminIds)))->get(['id', 'firstname', 'lastname', 'username']) as $a) {
            $out[(int) $a->id] = trim($a->firstname . ' ' . $a->lastname) ?: (string) $a->username;
        }

        return $out;
    }

    /** 6.9.25: an admin's WHMCS signature (My Account > Signature) as plain text; '' when none. */
    public static function signature(int $adminId): string
    {
        try {
            if (!Capsule::schema()->hasColumn('tbladmins', 'signature')) {
                return '';
            }

            return trim(html_entity_decode((string) Capsule::table('tbladmins')->where('id', $adminId)->value('signature'), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        } catch (\Throwable $e) {
            return '';
        }
    }

    /** The incident's people with their names, lead first. */
    public static function people(int $incidentId): array
    {
        try {
            $rows = Capsule::table(self::PEOPLE)->where('incident_id', $incidentId)
                ->orderByRaw("CASE role WHEN 'lead' THEN 0 WHEN 'helper' THEN 1 ELSE 2 END")->orderBy('id')->get()->all();
        } catch (\Throwable $e) {
            return [];
        }
        $names = self::names(array_map(function ($r) { return (int) $r->admin_id; }, $rows));
        foreach ($rows as $r) {
            $r->name = $names[(int) $r->admin_id] ?? ('Admin #' . $r->admin_id);
        }

        return $rows;
    }

    /**
     * "I'm on it": the first one leads; an Open incident becomes Being handled; the others are told who leads.
     * @return array{ok:bool,message:string}
     */
    public static function join(int $incidentId, int $adminId): array
    {
        $inc = Capsule::table(IncidentCenterService::TABLE)->where('id', $incidentId)->first();
        if (!$inc || $adminId < 1) {
            return ['ok' => false, 'message' => 'Incident not found.'];
        }
        if ($inc->status === IncidentCenterService::POSSIBLE || $inc->status === 'Resolved') {
            return ['ok' => false, 'message' => $inc->status === 'Resolved' ? 'This incident is resolved; reopen it first.' : 'Confirm the incident first.'];
        }
        $name = self::names([$adminId])[$adminId] ?? ('Admin #' . $adminId);
        $lead = (int) ($inc->lead_admin_id ?? 0);
        $role = $lead > 0 && $lead !== $adminId ? 'helper' : 'lead';
        $now = Carbon::now();
        $row = Capsule::table(self::PEOPLE)->where('incident_id', $incidentId)->where('admin_id', $adminId)->first();
        if ($row && $row->role !== 'invited') {
            return ['ok' => true, 'message' => 'You are already handling ' . $inc->incident_num . '.'];
        }
        if ($row) {
            Capsule::table(self::PEOPLE)->where('id', $row->id)->update(['role' => $role, 'joined_at' => $now]);
        } else {
            Capsule::table(self::PEOPLE)->insert(['incident_id' => $incidentId, 'admin_id' => $adminId, 'role' => $role, 'joined_at' => $now, 'created_at' => $now]);
        }
        if ($role === 'lead') {
            Capsule::table(IncidentCenterService::TABLE)->where('id', $incidentId)->update(IncidentCenterService::existingColumns(['lead_admin_id' => $adminId, 'updated_at' => $now]));
            if ($inc->status === 'Active') {
                IncidentCenterService::setStatus($incidentId, 'Investigating', $name, 'Taken by ' . $name . '.');
            }
        }
        IncidentCenterService::log($incidentId, 'people', $name, $role === 'lead' ? "{$name} leads this incident." : "{$name} is helping.");
        $others = array_values(array_diff(self::staffWithAccess(), [$adminId]));
        self::notify('update', $inc, null, $others, $inc->incident_num . ': ' . ($role === 'lead' ? "{$name} is on it" : "{$name} is helping"), (string) $inc->title);

        return ['ok' => true, 'message' => $role === 'lead' ? "You lead {$inc->incident_num}." : "You are helping with {$inc->incident_num}."];
    }

    /** @return array{ok:bool,message:string} */
    public static function leave(int $incidentId, int $adminId): array
    {
        $inc = Capsule::table(IncidentCenterService::TABLE)->where('id', $incidentId)->first();
        $row = $inc ? Capsule::table(self::PEOPLE)->where('incident_id', $incidentId)->where('admin_id', $adminId)->first() : null;
        if (!$row) {
            return ['ok' => false, 'message' => 'You are not part of this incident.'];
        }
        Capsule::table(self::PEOPLE)->where('id', $row->id)->delete();
        $name = self::names([$adminId])[$adminId] ?? ('Admin #' . $adminId);
        $msg = "{$name} left.";
        if ((int) ($inc->lead_admin_id ?? 0) === $adminId) {
            // The longest-serving helper takes over; without one the incident waits for someone again.
            $next = Capsule::table(self::PEOPLE)->where('incident_id', $incidentId)->where('role', 'helper')->orderBy('joined_at')->first();
            Capsule::table(IncidentCenterService::TABLE)->where('id', $incidentId)->update(IncidentCenterService::existingColumns(['lead_admin_id' => $next ? (int) $next->admin_id : null]));
            if ($next) {
                Capsule::table(self::PEOPLE)->where('id', $next->id)->update(['role' => 'lead']);
                $msg .= ' ' . (self::names([(int) $next->admin_id])[(int) $next->admin_id] ?? 'A helper') . ' leads now.';
            } else {
                $msg .= ' Nobody leads it now.';
            }
        }
        IncidentCenterService::log($incidentId, 'people', $name, $msg);
        self::notify('update', $inc, null, array_values(array_diff(self::staffWithAccess(), [$adminId])), $inc->incident_num . ': ' . $msg, (string) $inc->title);

        return ['ok' => true, 'message' => $msg];
    }

    /**
     * "Ask for help": the chosen admins (or everyone with access) get an alert with the message.
     * @return array{ok:bool,message:string}
     */
    public static function invite(int $incidentId, int $byAdmin, array $adminIds, string $message): array
    {
        $inc = Capsule::table(IncidentCenterService::TABLE)->where('id', $incidentId)->first();
        if (!$inc) {
            return ['ok' => false, 'message' => 'Incident not found.'];
        }
        $allowed = self::staffWithAccess();
        $ids = array_values(array_intersect(array_map('intval', $adminIds), $allowed));
        $ids = array_values(array_diff($ids, [$byAdmin]));
        if (!$ids) {
            return ['ok' => false, 'message' => 'Pick at least one other admin who can handle incidents.'];
        }
        $now = Carbon::now();
        foreach ($ids as $id) {
            if (!Capsule::table(self::PEOPLE)->where('incident_id', $incidentId)->where('admin_id', $id)->exists()) {
                Capsule::table(self::PEOPLE)->insert(['incident_id' => $incidentId, 'admin_id' => $id, 'role' => 'invited', 'invited_by' => $byAdmin, 'created_at' => $now]);
            }
        }
        $names = self::names(array_merge($ids, [$byAdmin]));
        $by = $names[$byAdmin] ?? ('Admin #' . $byAdmin);
        $message = trim(mb_substr($message, 0, 500));
        IncidentCenterService::log($incidentId, 'people', $by, "{$by} asked " . implode(', ', array_map(function ($id) use ($names) { return $names[$id] ?? "#{$id}"; }, $ids)) . ' for help.' . ($message !== '' ? ' "' . $message . '"' : ''));
        self::notify('help', $inc, null, $ids, "{$by} asks for your help: {$inc->incident_num}", $message !== '' ? $message : (string) $inc->title);

        return ['ok' => true, 'message' => 'Asked ' . count($ids) . ' admin(s) for help.'];
    }

    /**
     * One alert per admin (stored for the browser, the popover and the app) and a phone push when push is on.
     * @param object|null $incident  the incident row, or null for a server warning
     * @return int how many admins were alerted
     */
    public static function notify(string $kind, $incident, ?int $serverId, array $adminIds, string $title, string $body = ''): int
    {
        $adminIds = array_values(array_unique(array_filter(array_map('intval', $adminIds))));
        if (!$adminIds || !Capsule::schema()->hasTable(self::ALERTS)) {
            return 0;
        }
        $incidentId = $incident ? (int) $incident->id : null;
        $serverId = $serverId ?: ($incident ? ((int) ($incident->server_id ?? 0) ?: null) : null);
        $link = 'addonmodules.php?module=sahdevcloud&action=incidents' . ($incidentId ? '&incident=' . $incidentId : '&tab=warnings');
        $now = Carbon::now();
        $title = mb_strimwidth($title, 0, 250, '…');
        $body = mb_strimwidth(str_replace("\n", ' ', $body), 0, 500, '…');
        $push = self::pushOn();
        foreach ($adminIds as $adminId) {
            $id = (int) Capsule::table(self::ALERTS)->insertGetId(['admin_id' => $adminId, 'incident_id' => $incidentId, 'server_id' => $serverId,
                'kind' => $kind, 'title' => $title, 'body' => $body, 'link' => $link, 'created_at' => $now]);
            if ($push) {
                try {
                    $sent = FirebasePushService::sendToAdmin($adminId, $title, $body, ['event_type' => 'incident', 'kind' => $kind, 'incident_id' => (string) ($incidentId ?: ''),
                        'server_id' => (string) ($serverId ?: ''), 'alert_id' => (string) $id, 'link' => $link], 'sahdev_system_channel');
                    if ($sent > 0) {
                        Capsule::table(self::ALERTS)->where('id', $id)->update(['pushed_at' => $now]);
                    }
                } catch (\Throwable $e) {
                    ModuleLogger::warning('IncidentTeam.push', $e->getMessage(), null);
                }
            }
        }

        return count($adminIds);
    }

    /** This admin's alerts not seen yet, newest first. */
    public static function unseen(int $adminId, int $limit = 20): array
    {
        try {
            return Capsule::table(self::ALERTS)->where('admin_id', $adminId)->whereNull('seen_at')->orderBy('id', 'desc')->limit($limit)->get()->all();
        } catch (\Throwable $e) {
            return [];
        }
    }

    public static function markSeen(int $adminId, array $ids = []): void
    {
        $q = Capsule::table(self::ALERTS)->where('admin_id', $adminId)->whereNull('seen_at');
        if ($ids) {
            $q->whereIn('id', array_map('intval', $ids));
        }
        $q->update(['seen_at' => Carbon::now()]);
    }

    public static function remindMinutes(): int
    {
        try {
            $v = Capsule::table('tbladdonmodules')->where('module', 'sahdevcloud')->where('setting', 'incident_remind_minutes')->value('value');
        } catch (\Throwable $e) {
            $v = null;
        }

        return $v === null || $v === '' ? self::REMIND_DEFAULT : max(0, min(1440, (int) $v));
    }

    public static function setRemindMinutes(int $minutes): void
    {
        Capsule::table('tbladdonmodules')->updateOrInsert(['module' => 'sahdevcloud', 'setting' => 'incident_remind_minutes'], ['value' => (string) max(0, min(1440, $minutes))]);
    }

    /**
     * Open incidents nobody leads yet: remind everyone with access once per period (counted from when the incident
     * was opened, then from the last reminder). Called with the incident scan (IncidentDetectionService).
     */
    public static function remind(): int
    {
        $minutes = self::remindMinutes();
        if ($minutes < 1 || !Capsule::schema()->hasColumn(IncidentCenterService::TABLE, 'lead_admin_id')) {
            return 0;
        }
        $now = Carbon::now();
        $done = 0;
        foreach (Capsule::table(IncidentCenterService::TABLE)->whereIn('status', ['Active', 'Investigating'])->whereNull('lead_admin_id')->get() as $inc) {
            // Maintenance and notices need nobody. Since 6.9.21 an incident written on the status page is reminded too.
            if (!IncidentCenterService::needsLead($inc)) {
                continue;
            }
            $last =Capsule::table(IncidentCenterService::EVENTS)->where('incident_id', $inc->id)->where('kind', 'reminder')->orderBy('id', 'desc')->value('created_at');
            $from = Carbon::parse((string) ($last ?: ($inc->detected_at ?: $inc->created_at)));
            if ($from->diffInSeconds($now) < $minutes * 60) {
                continue;
            }
            IncidentCenterService::log((int) $inc->id, 'reminder', IncidentCenterService::SYSTEM_ACTOR, "Nobody is handling it yet: everyone with Incident access was reminded.");
            self::notify('reminder', $inc, null, self::staffWithAccess(), "Nobody is on {$inc->incident_num} yet", (string) $inc->title);
            $done++;
        }

        return $done;
    }

    private static function pushOn(): bool
    {
        try {
            if (!class_exists(FirebasePushService::class) || !FirebasePushService::isConfigured()) {
                return false;
            }
            $s = FirebasePushService::getSettings();

            return !empty($s['enabled']) && !empty($s['notify_system_alerts']);
        } catch (\Throwable $e) {
            return false;
        }
    }
}
