<?php

namespace SahdevCloud\Lib;

use WHMCS\Database\Capsule;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

require_once __DIR__ . '/ClientMemory.php';
require_once __DIR__ . '/ClientMemoryDetails.php';
require_once __DIR__ . '/ContextEngine.php';
require_once __DIR__ . '/ClientProfiler.php';

/**
 * Client memory for staff: the page Workspace > Client memory, the panel on a client's Summary and beside a
 * ticket (ui/client-memory.js draws both), and the ajax.php action client_memory behind them.
 * All of it needs PermissionService::PERM_CLIENT_MEMORY.
 */
class ClientMemoryPage
{
    const PER_PAGE = 50;
    const FILTERS = ['' => 'All clients', 'unhappy' => 'Unhappy or angry', 'worse' => 'Mood getting worse'];

    public static function mayUse(int $adminId): bool
    {
        return $adminId > 0 && PermissionService::hasPermission($adminId, PermissionService::PERM_CLIENT_MEMORY);
    }

    /** ajax.php: every operation answers with the client's memory as it is now. */
    public static function ajax(array $in, int $adminId): array
    {
        $clientId = (int) ($in['client_id'] ?? 0);
        $id = (int) ($in['id'] ?? 0);
        $text = (string) ($in['text'] ?? '');
        $ids = array_map('intval', (array) ($in['ids'] ?? [$clientId]));
        $error = '';
        $op = (string) ($in['op'] ?? 'view');
        if ($clientId <= 0 && !in_array($op, ['queue', 'count', 'profile', 'step', 'stop'], true)) {
            return ['status' => 'error', 'message' => 'This client no longer exists.'];
        }
        switch ($op) {
            case 'queue':
                return ['status' => 'success', 'queue' => ClientProfiler::queue()];
            case 'count':
                return ['status' => 'success', 'count' => ClientProfiler::count($ids)];
            case 'profile':
                if (!ContextEngine::hasClientMemory()) {
                    $error = 'AI Context Engine 4 is off.';
                } elseif (!ClientProfiler::start($ids, $adminId)) {
                    $error = 'Nothing was started: learning is paused, or Sahdev is reading already.';
                }
                break;
            case 'step':
                ClientProfiler::step($clientId);
                break;
            case 'stop':
                ClientProfiler::stop($clientId);
                break;
            case 'view':
                break;
            case 'refresh':
                ClientMemory::numbers($clientId, true);
                break;
            case 'add':
                $error = ClientMemory::add($clientId, (string) ($in['kind'] ?? ''), $text, !empty($in['staff_only']), $adminId);
                break;
            case 'edit':
                $error = ClientMemory::edit($clientId, $id, $text, $adminId);
                break;
            case 'remove':
                $error = ClientMemory::remove($clientId, $id);
                break;
            case 'pause':
                ClientMemory::pause($clientId, !empty($in['paused']));
                break;
            case 'forget':
                $n = ClientMemory::forget($clientId);
                ModuleLogger::info('client_memory', "Admin {$adminId} made Sahdev forget client {$clientId}: {$n} items deleted.");
                break;
            default:
                $error = 'Unknown request.';
        }
        if ($error !== '') {
            return ['status' => 'error', 'message' => $error];
        }
        if ($clientId === 0) {
            return ['status' => 'success', 'queue' => ClientProfiler::queue()];
        }
        $view = ClientMemory::view($clientId);

        return $view ? ['status' => 'success', 'client' => $view + ClientMemoryDetails::of($clientId) + ['on' => ContextEngine::hasClientMemory(), 'build' => ClientProfiler::state($clientId)]] : ['status' => 'error', 'message' => 'This client no longer exists.'];
    }

    /** The panel for one client; the script loads the rest. */
    public static function panel(int $clientId, bool $open = false): string
    {
        return self::style() . '<div class="sahdev-client-memory" data-client="' . $clientId . '" data-open="' . ($open ? 1 : 0) . '"></div>' . self::script();
    }

    private static function script(): string
    {
        $config = json_encode(['ajaxUrl' => '../modules/addons/sahdevcloud/ajax.php', 'token' => function_exists('generate_token') ? generate_token('plain') : ''],
            JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);

        return '<script>window.sahdevCloudClientMemoryConfig=' . $config . ';' . file_get_contents(dirname(__DIR__) . '/ui/client-memory.js') . '</script>';
    }

    public static function style(): string
    {
        return '<style>' . file_get_contents(dirname(__DIR__) . '/ui/client-memory.css') . '</style>';
    }

    /** The client's Gravatar over the initials; without one the picture removes itself and the initials stay. */
    private static function photo(string $email): string
    {
        $url = ChatAgentProfile::gravatar($email);

        return $url === '' ? '' : '<img src="' . self::e($url) . '" alt="" loading="lazy" referrerpolicy="no-referrer" onerror="this.remove()">';
    }

    /** Initials for the round mark before a name. */
    public static function initials(string $name): string
    {
        $words = preg_split('/\s+/u', trim($name), -1, PREG_SPLIT_NO_EMPTY) ?: ['?'];
        $last = count($words) > 1 ? mb_substr(end($words), 0, 1, 'UTF-8') : '';

        return mb_strtoupper(mb_substr($words[0], 0, 1, 'UTF-8') . $last, 'UTF-8');
    }

    public static function render(string $url): string
    {
        $clientId = (int) ($_GET['client'] ?? 0);
        $h = '<div class="sahdev-ui sdcm-page">' . ($clientId > 0 ? '<p class="sdcm-back"><a href="' . $url . '"><i class="fas fa-arrow-left" aria-hidden="true"></i> All clients</a></p>' : '<h2>Client memory</h2>'
            . '<p class="text-muted">What Sahdev knows about each client. It adds to this by itself after each ticket and chat. Mood, money, client type and staff notes stay here: they are never given to the AI that answers clients.</p>');
        if (!ContextEngine::hasClientMemory()) {
            $h .= '<div class="alert alert-info">Client memory is part of AI Context Engine 4 (ACE 4), which is off. Nothing is learned or used until you choose it in Sahdev Cloud: Settings &rsaquo; Privacy &amp; AI context &rsaquo; Context Engine.</div>';
        }
        if ($clientId > 0) {
            return $h . self::panel($clientId, true) . '</div>';
        }
        $h = self::style() . $h;
        $q = trim((string) ($_GET['q'] ?? ''));
        $filter = (string) ($_GET['show'] ?? '');
        $page = max(1, (int) ($_GET['p'] ?? 1));
        $list = self::search($q, $filter, $page);
        $h .= '<form method="get" style="display:flex;flex-wrap:wrap;gap:8px;max-width:760px;margin-bottom:14px"><input type="hidden" name="module" value="sahdevcloud"><input type="hidden" name="action" value="client_memory">'
            . '<input class="form-control" style="flex:1 1 260px" name="q" aria-label="Search clients" value="' . self::e($q) . '" placeholder="Name, company, email or client id">'
            . '<select class="form-control" style="flex:0 1 200px" name="show" aria-label="Which clients">';
        foreach (self::FILTERS + ClientMemory::TYPES as $k => $label) {
            $h .= '<option value="' . $k . '"' . ($filter === (string) $k ? ' selected' : '') . '>' . self::e($label) . '</option>';
        }
        $h .= '</select><button class="btn btn-default">Search</button></form>';
        if (!$list['rows']) {
            return $h . '<p class="text-muted">No clients match.</p></div>';
        }
        $on = ContextEngine::hasClientMemory();
        if ($on) {
            $h .= '<div class="sahdev-client-profiles"></div>';
        }
        $h .= '<div class="table-responsive"><table class="table sdcm-list"><thead><tr>' . ($on ? '<th style="width:30px"><input type="checkbox" class="sahdev-client-pick-all" aria-label="Tick all clients on this page"></th>' : '') . '<th>Client</th><th>Type</th><th>Mood</th><th>Known items</th><th>Last learned</th></tr></thead><tbody>';
        foreach ($list['rows'] as $r) {
            $name = trim($r->firstname . ' ' . $r->lastname);
            $h .= '<tr>' . ($on ? '<td><input type="checkbox" class="sahdev-client-pick" value="' . (int) $r->id . '" aria-label="Tick ' . self::e($name !== '' ? $name : '#' . $r->id) . '"></td>' : '') . '<td><div class="sdcm-who"><span class="sdcm-avatar" aria-hidden="true">' . self::e(self::initials($name !== '' ? $name : (string) $r->companyname)) . self::photo((string) $r->email) . '</span><div><a class="sdcm-name" href="' . $url . '&amp;client=' . (int) $r->id . '">' . self::e($name !== '' ? $name : '#' . $r->id) . '</a>'
                . '<div class="sdcm-sub">' . ((string) $r->companyname !== '' ? self::e($r->companyname) . ' &middot; ' : '') . '<a href="clientssummary.php?userid=' . (int) $r->id . '" target="_blank" rel="noopener noreferrer">Client #' . (int) $r->id . ' <i class="fas fa-external-link-alt" aria-hidden="true"></i><span class="sr-only"> in WHMCS, opens in a new window</span></a></div></div></div></td>'
                . '<td>' . (isset(ClientMemory::TYPES[(string) $r->type]) ? '<span class="sdcm-pill">' . self::e(ClientMemory::TYPES[(string) $r->type]) . '</span>' : '') . '</td>'
                . '<td><span class="sdcm-dot sdcm-' . ClientMemoryDetails::tone((int) $r->mood_now) . '" aria-hidden="true"></span>' . self::e(ClientMemory::moodWords($r)) . '</td>'
                . '<td>' . (int) ($list['items'][(int) $r->id]->n ?? 0) . '</td><td>' . self::e(substr((string) ($list['items'][(int) $r->id]->at ?? ''), 0, 10)) . '</td></tr>';
        }
        $h .= '</tbody></table></div>';
        $link = $url . self::e('&' . http_build_query(['q' => $q, 'show' => $filter]));
        $pages = [];
        if ($page > 1) {
            $pages[] = '<a class="btn btn-default btn-sm" href="' . $link . '&amp;p=' . ($page - 1) . '">Previous</a>';
        }
        if ($list['more']) {
            $pages[] = '<a class="btn btn-default btn-sm" href="' . $link . '&amp;p=' . ($page + 1) . '">Next</a>';
        }

        return $h . implode(' ', $pages) . '</div>' . ($on ? self::script() : '');
    }

    /** One page of clients, the unhappiest first. */
    private static function search(string $q, string $filter, int $page): array
    {
        $query = Capsule::table('tblclients')->leftJoin(ClientMemory::PROFILES . ' as p', 'p.client_id', '=', 'tblclients.id');
        foreach (array_slice(preg_split('/\s+/', $q, -1, PREG_SPLIT_NO_EMPTY), 0, 5) as $word) {
            $like = '%' . addcslashes($word, '%_') . '%';
            $query->where(function ($w) use ($word, $like) {
                foreach (['firstname', 'lastname', 'companyname', 'email'] as $c) {
                    $w->orWhere('tblclients.' . $c, 'like', $like);
                }
                if (ctype_digit($word)) {
                    $w->orWhere('tblclients.id', (int) $word);
                }
            });
        }
        if ($filter === 'worse') {
            $query->where('p.mood_trend', 'worse');
        } elseif ($filter === 'unhappy') {
            $query->where('p.mood_now', '>=', 6);
        } elseif (isset(ClientMemory::TYPES[$filter])) {
            $query->where('p.type', $filter);
        }
        $rows = [];
        foreach ($query->orderBy('p.mood_now', 'desc')->orderBy('tblclients.id', 'desc')->offset(($page - 1) * self::PER_PAGE)->limit(self::PER_PAGE + 1)
            ->get(['tblclients.id', 'tblclients.firstname', 'tblclients.lastname', 'tblclients.companyname', 'tblclients.email', 'p.type', 'p.mood_now', 'p.mood_trend']) as $r) {
            $rows[] = $r;
        }
        $more = count($rows) > self::PER_PAGE;
        $rows = array_slice($rows, 0, self::PER_PAGE);
        $items = [];
        foreach (Capsule::table(ClientMemory::TABLE)->whereIn('client_id', array_map(function ($r) { return (int) $r->id; }, $rows))->where('state', 'active')->where('kind', '<>', 'mood')
            ->groupBy('client_id')->selectRaw('client_id, COUNT(*) AS n, MAX(last_seen_at) AS at')->get() as $c) {
            $items[(int) $c->client_id] = $c;
        }

        return ['rows' => $rows, 'more' => $more, 'items' => $items];
    }

    private static function e($v): string
    {
        return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
    }
}
