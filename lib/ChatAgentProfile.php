<?php

namespace SahdevCloud\Lib;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

use WHMCS\Database\Capsule;

/**
 * 6.10.10: how a staff member appears to live chat visitors: their own name with a photo (initials, Gravatar or a
 * picture address), or one of up to 10 aliases ("join as"). Kept in AdminPreferences under chat_profile.
 *
 * Every staff path (WHMCS console, takeover, staff app, Sahdev Cloud) calls join() before it writes, so the session
 * remembers the name and photo each admin showed (agent_profiles_json) and visitor-facing answers read shown().
 * A visitor never gets the real name of an admin who joined under an alias.
 */
final class ChatAgentProfile
{
    const MAX_ALIASES = 10;
    const PHOTO_MODES = ['initials', 'gravatar', 'url'];
    const SELF = 'self';

    /** The stored chat profile, cleaned: unknown keys dropped, bad values reset, at most MAX_ALIASES aliases. */
    public static function clean($raw): array
    {
        $raw = is_array($raw) ? $raw : [];
        $mode = (string) ($raw['photo_mode'] ?? 'initials');
        $out = [
            'photo_mode' => in_array($mode, self::PHOTO_MODES, true) ? $mode : 'initials',
            'photo_url' => self::httpsUrl($raw['photo_url'] ?? ''),
            'aliases' => [],
            'join_as' => self::SELF,
        ];
        if ($out['photo_mode'] === 'url' && $out['photo_url'] === '') {
            $out['photo_mode'] = 'initials';
        }
        $seen = [];
        foreach (is_array($raw['aliases'] ?? null) ? $raw['aliases'] : [] as $a) {
            if (!is_array($a) || count($out['aliases']) >= self::MAX_ALIASES) {
                continue;
            }
            $name = self::validName($a['name'] ?? '');
            if ($name === '' || isset($seen[mb_strtolower($name)])) {
                continue;
            }
            $id = (string) ($a['id'] ?? '');
            if (!preg_match('/^[a-z0-9]{6,16}$/', $id) || $id === self::SELF) {
                $id = bin2hex(random_bytes(4));
            }
            $email = strtolower(trim((string) ($a['gravatar_email'] ?? '')));
            $seen[mb_strtolower($name)] = true;
            $out['aliases'][] = [
                'id' => $id,
                'name' => $name,
                'photo_url' => self::httpsUrl($a['photo_url'] ?? ''),
                'gravatar_email' => strlen($email) <= 190 && filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : '',
            ];
        }
        $join = (string) ($raw['join_as'] ?? self::SELF);
        foreach ($out['aliases'] as $a) {
            if ($a['id'] === $join) {
                $out['join_as'] = $join;
            }
        }

        return $out;
    }

    /** 2 to 40 letters, digits, spaces and . - ' (single spaces), else ''. */
    public static function validName($name): string
    {
        $name = trim(preg_replace('/\s+/u', ' ', (string) $name));
        return preg_match("/^[\\p{L}\\p{M}\\p{N} .'\\-]{2,40}$/u", $name) && preg_match('/[\p{L}\p{N}]/u', $name) ? $name : '';
    }

    /** An https picture address of at most 500 characters, else ''. */
    public static function httpsUrl($url): string
    {
        $url = is_scalar($url) ? trim((string) $url) : '';
        if ($url === '' || strlen($url) > 500 || stripos($url, 'https://') !== 0 || preg_match('/[\s"\'<>\\\\`]/', $url)) {
            return '';
        }

        return filter_var($url, FILTER_VALIDATE_URL) && (string) parse_url($url, PHP_URL_HOST) !== '' ? $url : '';
    }

    /** Gravatar's picture for an email; d=404 so the widget falls back to initials when there is none. */
    public static function gravatar(string $email): string
    {
        $email = strtolower(trim($email));
        return $email === '' ? '' : 'https://www.gravatar.com/avatar/' . md5($email) . '?s=128&d=404';
    }

    public static function load(int $adminId): array
    {
        try {
            return self::clean(AdminPreferences::load($adminId)['chat_profile'] ?? []);
        } catch (\Throwable $e) {
            return self::clean([]);
        }
    }

    /** Saves the chat profile, keeping the admin's other preferences. */
    public static function save(int $adminId, array $profile): void
    {
        $prefs = AdminPreferences::load($adminId);
        $prefs['chat_profile'] = self::clean($profile);
        AdminPreferences::save($adminId, $prefs);
    }

    /**
     * Who the admin can join as: their own name first, then the aliases.
     * @return array<int,array{key:string,name:string,photo:string,alias:bool}>
     */
    public static function identities(int $adminId, ?array $profile = null): array
    {
        $profile = $profile ?? self::load($adminId);
        $admin = null;
        try {
            $admin = Capsule::table('tbladmins')->where('id', $adminId)->first(['firstname', 'lastname', 'email']);
        } catch (\Throwable $e) {
        }
        $real = $admin ? trim(($admin->firstname ?? '') . ' ' . ($admin->lastname ?? '')) : '';
        $photo = '';
        if ($profile['photo_mode'] === 'gravatar') {
            $photo = self::gravatar((string) ($admin->email ?? ''));
        } elseif ($profile['photo_mode'] === 'url') {
            $photo = $profile['photo_url'];
        }
        $list = [['key' => self::SELF, 'name' => $real !== '' ? $real : 'Support Agent', 'photo' => $photo, 'alias' => false]];
        foreach ($profile['aliases'] as $a) {
            $list[] = ['key' => $a['id'], 'name' => $a['name'], 'alias' => true,
                'photo' => $a['photo_url'] !== '' ? $a['photo_url'] : self::gravatar($a['gravatar_email'])];
        }

        return $list;
    }

    /**
     * The identity for $joinAs (an alias id or 'self'), else the admin's last pick. A valid new pick is remembered.
     * @return array{key:string,name:string,photo:string,alias:bool}
     */
    public static function pick(int $adminId, ?string $joinAs = null): array
    {
        $profile = self::load($adminId);
        $all = self::identities($adminId, $profile);
        $want = $joinAs !== null && $joinAs !== '' ? $joinAs : $profile['join_as'];
        foreach ($all as $who) {
            if ($who['key'] === $want) {
                if ($joinAs !== null && $joinAs !== '' && $want !== $profile['join_as']) {
                    try {
                        $profile['join_as'] = $want;
                        self::save($adminId, $profile);
                    } catch (\Throwable $e) {
                        // The pick still applies to this chat.
                    }
                }

                return $who;
            }
        }

        return $all[0];
    }

    /**
     * The name and photo a staff action shows, recorded on the session. Sahdev Cloud passes its user's name and
     * avatar ($actorName, $actorAvatar); WHMCS passes the admin's pick ($joinAs) or nothing (then the name this
     * admin already shows in this chat, else their last pick).
     * @return array{name:string,photo:string}
     */
    public static function join($session, int $adminId, ?string $joinAs = null, ?string $actorName = null, ?string $actorAvatar = null): array
    {
        $s = (object) $session;
        if ($actorName !== null && trim($actorName) !== '') {
            $who = ['name' => trim($actorName), 'photo' => self::httpsUrl($actorAvatar)];
        } else {
            $map = self::sessionMap($s);
            if (($joinAs === null || $joinAs === '') && isset($map[$adminId])) {
                $who = $map[$adminId];
            } else {
                $p = self::pick($adminId, $joinAs);
                $who = ['name' => $p['name'], 'photo' => $p['photo']];
            }
        }
        self::record($s, $adminId, $who);

        return $who;
    }

    /** The name and photo this admin shows in this chat (for "left the chat"), without recording. */
    public static function nameIn($session, int $adminId): array
    {
        $map = self::sessionMap((object) $session);
        if (isset($map[$adminId])) {
            return $map[$adminId];
        }
        $p = self::pick($adminId);

        return ['name' => $p['name'], 'photo' => $p['photo']];
    }

    /**
     * Visitor-facing: the staff member the visitor is talking to (name null when no staff member joined yet).
     * @return array{name:?string,photo:string}
     */
    public static function shown($session): array
    {
        $s = (object) $session;
        $assigned = (int) ($s->assigned_admin_id ?? 0);
        if ($assigned > 0) {
            return self::nameIn($s, $assigned);
        }
        try {
            $last = Capsule::table('tblsahdevcli_chat_messages')->where('session_id', (int) ($s->id ?? 0))
                ->whereIn('sender_type', ['staff', 'admin'])->orderBy('id', 'desc')->first();
            if ($last && !empty($last->sender_name)) {
                return ['name' => (string) $last->sender_name, 'photo' => self::httpsUrl($last->sender_photo ?? '')];
            }
        } catch (\Throwable $e) {
        }

        return ['name' => null, 'photo' => ''];
    }

    /** Visitor-facing list of the staff in a chat. @return array<int,array{id:int,name:string,photo:string}> */
    public static function activeAgents($session, array $adminIds): array
    {
        $out = [];
        foreach (array_unique(array_map('intval', $adminIds)) as $id) {
            if ($id > 0) {
                $who = self::nameIn($session, $id);
                $out[] = ['id' => $id, 'name' => $who['name'], 'photo' => $who['photo']];
            }
        }

        return $out;
    }

    /** Alias names of an admin (lower case), for the staff-side "Alias (real name)" labels. */
    public static function aliasNames(int $adminId): array
    {
        $names = [];
        foreach (self::load($adminId)['aliases'] as $a) {
            $names[mb_strtolower($a['name'])] = true;
        }

        return $names;
    }

    /** @return array<int,array{name:string,photo:string}> */
    private static function sessionMap($s): array
    {
        $map = json_decode((string) ($s->agent_profiles_json ?? ''), true);
        $out = [];
        foreach (is_array($map) ? $map : [] as $id => $who) {
            if ((int) $id > 0 && is_array($who) && trim((string) ($who['name'] ?? '')) !== '') {
                $out[(int) $id] = ['name' => (string) $who['name'], 'photo' => self::httpsUrl($who['photo'] ?? '')];
            }
        }

        return $out;
    }

    private static function record($s, int $adminId, array $who): void
    {
        if ($adminId <= 0 || empty($s->id)) {
            return;
        }
        $map = self::sessionMap($s);
        if (isset($map[$adminId]) && $map[$adminId] === $who && (string) ($s->agent_display_name ?? '') === $who['name']) {
            return;
        }
        unset($map[$adminId]);
        $map[$adminId] = $who;
        $map = array_slice($map, -20, null, true);
        $s->agent_profiles_json = json_encode($map);
        $s->agent_display_name = $who['name'];
        try {
            Capsule::table('tblsahdevcli_chat_sessions')->where('id', (int) $s->id)->update([
                'agent_display_name' => mb_substr($who['name'], 0, 120),
                'agent_photo' => $who['photo'],
                'agent_profiles_json' => $s->agent_profiles_json,
            ]);
        } catch (\Throwable $e) {
            // Columns arrive with the 6.10.10 migration; until then the message rows still carry the name.
        }
    }
}
