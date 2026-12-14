<?php

namespace SahdevCloud\Lib;

use WHMCS\Database\Capsule;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

/**
 * The staff app's notification choices for one phone (6.9.2): which alerts it wants, which ticket
 * departments it hears about, and the Android channel (that is, the sound) for each kind of alert.
 * The phone keeps them and sends them here, because a push the phone shows by itself (app closed)
 * cannot be filtered on the phone: FirebasePushService asks route() for every device before sending.
 * Kept in tblsahdevcli_mobile_fcm_tokens.prefs_json; a phone that never sent any gets every alert on
 * the connector's fixed channels, as before.
 */
final class MobileNotifyPrefs
{
    /** Alert kinds, as the app's notification settings name them. */
    public const KINDS = ['summons', 'visitors', 'chat_messages', 'new_tickets', 'ticket_replies', 'incidents', 'system', 'account_changes', 'autopilot_drafts'];

    /** The connector's fixed channel per category; the phone may name its own channel instead. */
    public const CATEGORIES = [
        'sahdev_summon_channel'   => 'summon',
        'sahdev_messages_channel' => 'chat',
        'sahdev_tickets_channel'  => 'ticket',
        'sahdev_system_channel'   => 'system',
    ];

    /**
     * Kinds of incident alert (IncidentTeam::notify), each with its own on/off and channel (sound) from app
     * 2.2.9 on: stored as incident_kinds[kind] and channels['incident_' . kind] (6.9.30).
     */
    public const INCIDENT_KINDS = ['opened', 'warning', 'update', 'recovered', 'help', 'reminder'];

    private const CHANNEL_ID = '/^sahdev_[a-z0-9_]{1,60}$/';

    /** mobile_notify_prefs: GET lists the admin's ticket departments; POST also stores this phone's choices. */
    public static function handle(int $adminId, array $in, string $method): array
    {
        SchemaManager::ensureMobileFcmTokensTable();
        $saved = 0;
        if (strtoupper($method) === 'POST') {
            $raw = $in['prefs'] ?? null;
            // WHMCS HTML-encodes posted fields (" arrives as &quot;): undo it before reading the JSON.
            $prefs = self::clean(is_array($raw) ? $raw : json_decode(html_entity_decode((string) $raw, ENT_QUOTES), true));
            if ($prefs === null) {
                return ['status' => 'error', 'error_code' => 'invalid', 'message' => 'The notification choices could not be read.'];
            }
            $saved = self::store($adminId, trim((string) ($in['fcm_token'] ?? '')), trim((string) ($in['device_id'] ?? '')), $prefs);
        }
        return ['status' => 'success', 'departments' => self::departments($adminId), 'saved' => $saved];
    }

    /** Only known kinds as booleans, department ids, and channel ids of the app's own form. */
    public static function clean($raw): ?array
    {
        if (!is_array($raw)) {
            return null;
        }
        $out = [];
        foreach (self::KINDS as $kind) {
            if (array_key_exists($kind, $raw)) {
                $v = $raw[$kind];
                $out[$kind] = !($v === false || $v === 0 || $v === '0' || $v === 'false');
            }
        }
        $off = [];
        foreach ((array) ($raw['departments_off'] ?? []) as $id) {
            if ((int) $id > 0) {
                $off[] = (int) $id;
            }
        }
        $out['departments_off'] = array_values(array_unique($off));
        $incidentKinds = [];
        foreach ((array) ($raw['incident_kinds'] ?? []) as $kind => $v) {
            if (in_array($kind, self::INCIDENT_KINDS, true)) {
                $incidentKinds[$kind] = !($v === false || $v === 0 || $v === '0' || $v === 'false');
            }
        }
        if ($incidentKinds) {
            $out['incident_kinds'] = $incidentKinds;
        }
        $channels = [];
        foreach ((array) ($raw['channels'] ?? []) as $category => $id) {
            $known = in_array($category, self::CATEGORIES, true)
                || (strpos((string) $category, 'incident_') === 0 && in_array(substr((string) $category, 9), self::INCIDENT_KINDS, true));
            if ($known && is_string($id) && preg_match(self::CHANNEL_ID, $id)) {
                $channels[$category] = $id;
            }
        }
        $out['channels'] = $channels;
        if (array_key_exists('hide_on_lock_screen', $raw)) {
            $v = $raw['hide_on_lock_screen'];
            $out['hide_on_lock_screen'] = !($v === false || $v === 0 || $v === '0' || $v === 'false');
        }
        return $out;
    }

    /** Stores the choices on this admin's rows for the phone (its push token or its device id). */
    public static function store(int $adminId, string $fcmToken, string $deviceId, array $prefs): int
    {
        if ($fcmToken === '' && $deviceId === '') {
            return 0;
        }
        return (int) Capsule::table('tblsahdevcli_mobile_fcm_tokens')
            ->where('admin_id', $adminId)
            ->where(function ($w) use ($fcmToken, $deviceId) {
                if ($fcmToken !== '') {
                    $w->orWhere('fcm_token', $fcmToken);
                }
                if ($deviceId !== '') {
                    $w->orWhere('device_id', $deviceId);
                }
            })
            ->update(['prefs_json' => json_encode($prefs), 'updated_at' => date('Y-m-d H:i:s')]);
    }

    /** The admin's ticket departments (tbladmins.supportdepts), the ones ticket alerts reach them for. */
    public static function departments(int $adminId): array
    {
        $row = Capsule::table('tbladmins')->where('id', $adminId)->first(['supportdepts']);
        $ids = array_values(array_filter(array_map('intval', explode(',', (string) ($row->supportdepts ?? '')))));
        if (!$ids) {
            return [];
        }
        $out = [];
        foreach (Capsule::table('tblticketdepartments')->whereIn('id', $ids)->get(['id', 'name']) as $d) {
            $out[] = ['id' => (int) $d->id, 'name' => html_entity_decode((string) $d->name, ENT_QUOTES | ENT_HTML5, 'UTF-8')];
        }
        usort($out, function ($a, $b) {
            return strcasecmp($a['name'], $b['name']);
        });
        return $out;
    }

    /**
     * The tag a push carries in the phone's notification shade: a newer alert on the same incident, ticket or
     * chat replaces the older one. An incident alert without an incident (a server warning) is tagged by its
     * alert (6.9.30): app 2.2.9 looks for that tag to stop its extra beeps once the alert is opened.
     */
    public static function tag(array $data): string
    {
        foreach (['incident_id' => 'incident_', 'ticket_id' => 'ticket_', 'session_id' => 'session_', 'alert_id' => 'alert_'] as $field => $prefix) {
            if (!empty($data[$field])) {
                return $prefix . $data[$field];
            }
        }
        return 'sahdev_alert';
    }

    /** The kind of alert a push carries, as the app names it; '' for anything else. */
    public static function kind(array $data): string
    {
        switch ((string) ($data['event_type'] ?? '')) {
            case 'summon':
                return 'summons';
            case 'new_visitor':
                return 'visitors';
            case 'chat_message':
                return 'chat_messages';
            case 'ticket':
                if (($data['action_type'] ?? '') === 'draft') {
                    return 'autopilot_drafts'; // Phase 6: "Autopilot draft ready", with Send draft
                }
                return ($data['action_type'] ?? '') === 'reply' ? 'ticket_replies' : 'new_tickets';
            case 'incident':
                return 'incidents';
            case 'account_change':
                return 'account_changes'; // 6.9.44: a customer approved, a change failed, or one was undone
            case 'system_alert':
                return 'system';
        }
        return '';
    }

    /** True when the phone turned on "Hide details on lock screen": its alerts show only their kind ([privateText]). */
    public static function hidesOnLockScreen(?string $prefsJson): bool
    {
        $prefs = $prefsJson ? json_decode($prefsJson, true) : null;
        return is_array($prefs) && ($prefs['hide_on_lock_screen'] ?? false) === true;
    }

    /** [title, body] naming only the kind of alert, as the app's NotificationService.privateText words it. */
    public static function privateText(array $data): array
    {
        $titles = [
            'new_tickets'      => 'New ticket',
            'ticket_replies'   => 'Customer replied',
            'autopilot_drafts' => 'Autopilot draft ready',
            'summons'          => 'Someone asks for a person',
            'visitors'         => 'New chat',
            'chat_messages'    => 'New chat',
            'incidents'        => 'Incident alert',
            'account_changes'  => 'Hosting account change',
        ];
        return [$titles[self::kind($data)] ?? 'Sahdev alert', 'Open Sahdev to read it.'];
    }

    /**
     * The channel this phone wants the alert on, or null when it turned that kind of alert (or that
     * ticket department) off. No stored choices: the connector's own channel, as before 6.9.2.
     */
    public static function route(?string $prefsJson, array $data, string $channelId): ?string
    {
        $prefs = $prefsJson ? json_decode($prefsJson, true) : null;
        $kind = self::kind($data);
        // Off unless the phone turned "Show Send draft button" on: older apps and other phones never get these.
        if ($kind === 'autopilot_drafts' && (!is_array($prefs) || ($prefs['autopilot_drafts'] ?? false) !== true)) {
            return null;
        }
        if (!is_array($prefs)) {
            return $channelId;
        }
        if ($kind !== '' && array_key_exists($kind, $prefs) && $prefs[$kind] === false) {
            return null;
        }
        $department = (int) ($data['department_id'] ?? 0);
        if ($department > 0 && in_array($department, array_map('intval', (array) ($prefs['departments_off'] ?? [])), true)) {
            return null;
        }
        // 6.9.30: one kind of incident alert turned off, or on its own channel (the sound the phone chose for it).
        $incidentKind = $kind === 'incidents' ? (string) ($data['kind'] ?? '') : '';
        if ($incidentKind !== '' && ($prefs['incident_kinds'][$incidentKind] ?? true) === false) {
            return null;
        }
        $own = $incidentKind !== '' ? (string) ($prefs['channels']['incident_' . $incidentKind] ?? '') : '';
        if (preg_match(self::CHANNEL_ID, $own)) {
            return $own;
        }
        $category = self::CATEGORIES[$channelId] ?? '';
        $own = $category !== '' ? (string) ($prefs['channels'][$category] ?? '') : '';
        return preg_match(self::CHANNEL_ID, $own) ? $own : $channelId;
    }
}
