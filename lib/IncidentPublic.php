<?php

namespace SahdevCloud\Lib;

use WHMCS\Database\Capsule;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

/**
 * 6.9.63: incidents customers already see on the Sahdev status page: confirmed, published by staff (or written in the
 * portal), not hidden and not left out. They drive the client area banner (home and ticket pages, only for clients with
 * a service on an affected server) and what the ticket AI hears about the client's servers. A published incident is a
 * public statement, so it needs no "Let AI mention it". Possible incidents never count.
 */
class IncidentPublic
{
    /** Stages that end an item on the status page. */
    const DONE = ['resolved', 'completed'];
    /** The AI also hears of an item that ended this recently, so it does not call a fixed problem ongoing. */
    const RECENT_HOURS = 24;

    /** The status page address for this incident (its own page once published from WHMCS, else the page); '' when none. */
    public static function url($inc): string
    {
        $url = '';
        try {
            $meta = Capsule::table(IncidentCenterService::EVENTS)->where('incident_id', (int) $inc->id)->where('kind', 'publish')->whereNotNull('meta_json')->orderBy('id', 'desc')->value('meta_json');
            $url = (string) ((json_decode((string) $meta, true) ?: [])['url'] ?? '');
            if ($url === '' && class_exists(__NAMESPACE__ . '\StatusPageSync')) {
                $url = (string) (StatusPageSync::state()['url'] ?? '');
            }
        } catch (\Throwable $e) {
        }

        return preg_match('#^https?://#i', $url) ? $url : '';
    }

    /**
     * Status page items on the servers this client uses (Active or Suspended services), newest first:
     * {id, title, stage, done, kind, url, update, ended_at}. Open ones only, unless $recentHours > 0.
     */
    public static function forClient(int $userId, int $recentHours = 0): array
    {
        if ($userId < 1) {
            return [];
        }
        try {
            if (!self::pageReady()) {
                return []; // no status page data, or the page is off, so customers see nothing
            }
            $servers = array_map('intval', Capsule::table('tblhosting')->where('userid', $userId)->whereIn('domainstatus', ['Active', 'Suspended'])
                ->where('server', '>', 0)->distinct()->pluck('server')->all());
            if (!$servers) {
                return [];
            }

            return self::items($servers, $recentHours);
        } catch (\Throwable $e) {
            return [];
        }
    }

    /** True when customers can see the status page and the incident table has the status page columns. */
    private static function pageReady(): bool
    {
        $T = IncidentCenterService::TABLE;
        $schema = Capsule::schema();
        if (!$schema->hasTable($T) || !$schema->hasColumn($T, 'status_page_state') || !$schema->hasColumn($T, 'status_page_hidden')) {
            return false;
        }
        if (!class_exists(__NAMESPACE__ . '\StatusPageSync')) {
            require_once __DIR__ . '/StatusPageSync.php';
        }
        $state = StatusPageSync::state();

        return !(isset($state['enabled']) && !$state['enabled']);
    }

    /** Published, visible, confirmed status page items, on the given servers (null: any server), newest first. */
    private static function items(?array $servers, int $recentHours): array
    {
        try {
            $T = IncidentCenterService::TABLE;
            $schema = Capsule::schema();
            $q = Capsule::table($T)->whereNotNull('status_page_state')->where('status_page_state', '!=', '')->where('status_page_hidden', 0)
                ->where('status', '!=', IncidentCenterService::POSSIBLE)->orderBy('id', 'desc')->limit(50);
            if ($schema->hasColumn($T, 'status_page_skip')) {
                $q->where(function ($w) { $w->whereNull('status_page_skip')->orWhere('status_page_skip', 0); });
            }
            $out = [];
            foreach ($q->get() as $inc) {
                $seen = StatusPageSync::seen($inc);
                $ids = [(int) $inc->server_id];
                foreach ((array) ($seen['components'] ?? []) as $c) {
                    if (preg_match('/^server:(\d+)$/', (string) $c, $m)) {
                        $ids[] = (int) $m[1];
                    }
                }
                if ($servers !== null && !array_intersect($servers, array_filter($ids))) {
                    continue;
                }
                $stage = (string) $inc->status_page_state;
                $done = in_array($stage, self::DONE, true);
                $ended = (string) (($inc->resolved_at ?? '') ?: ($inc->updated_at ?? ''));
                if ($done && ($recentHours < 1 || ($ended !== '' && strtotime($ended) < time() - $recentHours * 3600))) {
                    continue;
                }
                $update = Capsule::table(IncidentCenterService::EVENTS)->where('incident_id', (int) $inc->id)->whereIn('kind', ['publish', 'status_page'])
                    ->orderBy('id', 'desc')->value('body');
                $out[] = [
                    'id' => (int) $inc->id,
                    // What customers read on the page; never the internal title, which may name the server.
                    'title' => trim((string) ($seen['title'] ?? '')) ?: StatusPageSync::AUTO_TITLE,
                    'stage' => StatusPageSync::stageLabel($stage) ?: ucfirst($stage),
                    'done' => $done,
                    'kind' => IncidentCenterService::kindOf($inc),
                    'url' => self::url($inc),
                    'update' => mb_substr(trim((string) $update), 0, 600),
                    'ended_at' => $done ? $ended : '',
                ];
            }

            return $out;
        } catch (\Throwable $e) {
            return [];
        }
    }

    /** The client area banner (home and ticket pages): open items with a status page link; '' when there are none. */
    public static function banner(int $userId): string
    {
        $items = array_slice(array_filter(self::forClient($userId), function ($i) { return $i['url'] !== ''; }), 0, 3);
        if (!$items) {
            return '';
        }
        $e = function ($s) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); };
        $rows = '';
        foreach ($items as $i) {
            $rows .= '<div style="margin:2px 0;"><strong>' . $e($i['title']) . '</strong> <span style="opacity:.85;">(' . $e($i['stage']) . ')</span> '
                . '<a href="' . $e($i['url']) . '" target="_blank" rel="noopener" style="color:inherit;font-weight:600;text-decoration:underline;">Follow live updates on our status page</a></div>';
        }

        return '<div id="sahdev-incident-banner" role="status" style="background:#fff4e5;color:#5f3700;border-bottom:1px solid #f0c27b;padding:10px 16px;font-size:14px;line-height:1.45;text-align:center;">'
            . '<div>We are aware of a problem that may affect your services, and our team is working on it.</div>' . $rows . '</div>';
    }

    /** What the ticket AI hears about status page items on this client's servers (open, or ended in the last day). */
    public static function aiBlock(int $userId): string
    {
        $items = self::forClient($userId, self::RECENT_HOURS);
        if (!$items) {
            return '';
        }
        $lines = ["=== STATUS PAGE: PUBLIC INCIDENTS ON THIS CLIENT'S SERVERS ===",
            'Customers can already read these on the status page. Take them into account: mention one only when it fits the client\'s problem, '
            . 'never call an ended one ongoing, and give the status page link for live updates.'];
        foreach (array_slice($items, 0, 3) as $i) {
            $lines[] = '- ' . $i['title'] . ' | ' . ($i['kind'] === 'incident' ? 'Incident' : ucfirst($i['kind'])) . ' | Status: ' . $i['stage']
                . ($i['done'] ? ' (ended ' . $i['ended_at'] . ')' : ' (ongoing)')
                . ($i['url'] !== '' ? ' | Status page: ' . $i['url'] : '')
                . ($i['update'] !== '' ? "\n  Latest update: " . $i['update'] : '');
        }

        return implode("\n", $lines);
    }

    /**
     * 6.9.73: what the live chat AI hears about the status page. A client with items on their servers gets aiBlock();
     * anyone else gets the open published items on any server (at most 5), or a line saying there are none, with the
     * status page address. '' when the status page is off or not set up. Returns [block, isClientBlock].
     */
    public static function chatBlock(int $userId): array
    {
        if ($userId > 0) {
            $own = self::aiBlock($userId);
            if ($own !== '') {
                return [$own, true];
            }
        }
        try {
            if (!self::pageReady()) {
                return ['', false];
            }
            $page = (string) (StatusPageSync::state()['url'] ?? '');
            $page = preg_match('#^https?://#i', $page) ? $page : '';
            $items = array_slice(self::items(null, 0), 0, 5);
        } catch (\Throwable $e) {
            return ['', false];
        }
        $lines = ['=== STATUS PAGE: PUBLISHED INCIDENTS RIGHT NOW ===',
            'This is what our public status page shows. When asked about outages, server status or alerts, answer from it; never say you have no access to status information.'];
        if (!$items) {
            $lines[] = 'No incidents are reported on the status page right now.' . ($page !== '' ? ' Status page: ' . $page : '');
        } else {
            foreach ($items as $i) {
                $lines[] = '- ' . $i['title'] . ' | ' . ($i['kind'] === 'incident' ? 'Incident' : ucfirst($i['kind'])) . ' | Status: ' . $i['stage']
                    . (($i['url'] !== '' ? $i['url'] : $page) !== '' ? ' | Status page: ' . ($i['url'] !== '' ? $i['url'] : $page) : '')
                    . ($i['update'] !== '' ? "\n  Latest update: " . mb_substr($i['update'], 0, 300) : '');
            }
            if ($page !== '') {
                $lines[] = 'Status page: ' . $page;
            }
        }

        return [implode("\n", $lines), false];
    }
}
