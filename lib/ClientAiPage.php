<?php

namespace SahdevCloud\Lib;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

use WHMCS\Database\Capsule;

/**
 * 6.9.94: the customer AI assistant page in the client area (index.php?m=sahdevcloud&page=ai) and its JSON calls
 * (the same address with POST ai_op=...; never "action", which goes to ajax.php). The page is a shell; ui/client-ai.js
 * draws the chats. Every call needs the logged-in WHMCS user (AccountProposals::who) and the client area's CSRF token,
 * and reaches only that client's own chats.
 */
final class ClientAiPage
{
    const OPS = ['list', 'open', 'send', 'poll', 'sync', 'manage', 'step', 'ticket', 'service', 'project_save', 'project_delete', 'project_note_delete', 'terms'];

    /**
     * 6.10.3: when PHP can finish the web request early (PHP-FPM), "send" answers at once and the AI runs after the
     * response (api() sets this); otherwise, and in tests, the answer runs inside the request as before.
     */
    public static $defer = false;

    /** The work to run after the response (set by send when $defer). */
    private static $after = null;

    /** Test seams: the CSRF token; callable(): ?array who. */
    public static $token = null;
    public static $who = null;

    /** WHMCS's client area page array. */
    public static function clientarea(string $modulelink): array
    {
        ClientAi::ensureSchema();
        $who = self::who();
        $s = ClientAi::settings();
        $html = $who ? self::render($who, $s) : '<div class="alert alert-info">Please log in to use the assistant.</div>';
        $name = (string) $s['client_ai_name'];

        return ['pagetitle' => $name, 'breadcrumb' => ['index.php?m=sahdevcloud&page=ai' => $name], 'templatefile' => 'templates/ai',
            'requirelogin' => true, 'forcessl' => true, 'vars' => ['sahdev_html' => $html]];
    }

    /** The page shell and the data ui/client-ai.js starts from. */
    public static function render(array $who, array $s): string
    {
        $refusal = ClientAi::refusal((int) $who['client_id'], $s);
        $name = (string) $s['client_ai_name'];
        if ($refusal !== '') {
            return '<div class="card panel panel-default"><div class="card-body panel-body"><h3>' . self::e($name) . '</h3><p>' . self::e($refusal) . '</p>'
                . '<a class="btn btn-default btn-outline-secondary" href="submitticket.php">Open a ticket</a></div></div>';
        }
        $usage = ClientAi::usage((int) $who['client_id']);
        $services = ClientAi::services((int) $who['client_id'], $s);
        $first = preg_split('/\s+/', trim((string) $who['name']))[0] ?? '';
        $base = self::basePath();
        $boot = [
            'api' => $base . 'index.php?m=sahdevcloud&page=ai',
            'token' => self::token(),
            'name' => $name,
            'tagline' => (string) $s['client_ai_tagline'],
            'disclaimer' => ClientAi::fill((string) $s['client_ai_disclaimer'], $s),
            'legal' => ClientAi::legalLinks($s),
            'first' => strpos($first, '@') !== false ? '' : $first,
            'starters' => ClientAi::starters($s),
            'hosting' => (string) $s['client_ai_hosting'],
            'services' => array_map(function ($v) { return ['id' => $v['id'], 'domain' => $v['domain'], 'product' => $v['product'], 'mcp' => $v['mcp'], 'changes' => !empty($v['changes'])]; }, $services),
            'limits' => ['day' => (int) $s['client_ai_day_messages'], 'month' => (int) $s['client_ai_month_messages'], 'chars' => (int) $s['client_ai_max_chars'],
                'used_day' => $usage['day'], 'used_month' => $usage['month']],
            'chats' => ClientAi::chats((int) $who['client_id']),
            'projects' => ClientAi::projects((int) $who['client_id']),
            'incidents' => self::incidents((int) $who['client_id']),
            // 6.10.59: the terms, accepted once per user before the first message (AutoResolve::pageSwitch).
            'accepted' => AutoResolve::pageAccepted($who) !== null,
            'may_accept' => empty($who['masquerade']),
            'terms_url' => (strpos($terms = AutoResolve::termsUrl(), 'https://') === 0 ? '' : $base) . $terms,
            'may_approve' => empty($who['masquerade']) && AccountProposals::may($who, 'approve'),
            'links' => ['pin' => $base . 'index.php?m=sahdevcloud&page=access', 'changes' => $base . 'index.php?m=sahdevcloud&page=changes',
                'tickets' => $base . 'supporttickets.php'],
            'version' => self::version(),
            // 6.10.5: pictures (screenshots): how many a day, per message, how big; where the page shows them from.
            'images' => ['day' => ClientAiImages::available() ? (int) $s['client_ai_images_day'] : 0, 'per' => ClientAiImages::PER_MESSAGE,
                'mb' => (int) (ClientAiImages::BYTES / 1048576), 'side' => ClientAiImages::SIDE],
            'image_url' => $base . 'index.php?m=sahdevcloud&page=ai&img=',
        ];
        $accent = (string) $s['client_ai_accent'];
        if ($accent === '') {
            $accent = (string) (Capsule::table('tblsahdevcli_settings')->value('client_chat_brand_color') ?? '');
        }
        $style = preg_match('/^#[0-9a-fA-F]{6}$/D', $accent) ? ' style="--sdai-accent:' . strtolower($accent) . '"' : '';
        $v = rawurlencode(self::version());

        return '<link rel="stylesheet" href="' . self::e($base) . 'modules/addons/sahdevcloud/ui/client-ai.css?v=' . $v . '">'
            . '<div class="sdai" id="sdai"' . $style . ' data-theme="auto"><noscript><p class="sdai-noscript">The assistant needs JavaScript.</p></noscript></div>'
            . '<script type="application/json" id="sdai-boot">' . json_encode($boot, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) . '</script>'
            . '<script src="' . self::e($base) . 'modules/addons/sahdevcloud/ui/client-ai.js?v=' . $v . '" defer></script>';
    }

    /** 6.10.5 GET &img=<chat uuid>&i=<picture id>: a picture of the logged-in customer's own chat. */
    public static function image(): void
    {
        $who = self::who();
        $chat = $who ? ClientAi::chat((string) ($_GET['img'] ?? ''), (int) $who['client_id']) : null;
        $file = $chat ? ClientAiImages::path((string) $chat->uuid, (string) ($_GET['i'] ?? '')) : null;
        if (!$file) {
            http_response_code(404);
            exit;
        }
        ClientAiImages::send($file);
    }

    /** Answers one POST ai_op call with JSON and ends the request. */
    public static function api(): void
    {
        while (ob_get_level() > 0) {
            @ob_end_clean();
        }
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        self::$defer = function_exists('fastcgi_finish_request');
        $out = self::handle($_POST, strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')));
        http_response_code((int) ($out['_code'] ?? 200));
        unset($out['_code']);
        echo json_encode($out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (self::$after) {
            // The page has its answer and polls; the AI works on after the response, even when the browser closes.
            @ignore_user_abort(true);
            @set_time_limit(ClientAgent::SECONDS + 90);
            if (function_exists('session_write_close') && session_status() === PHP_SESSION_ACTIVE) {
                session_write_close();
            }
            fastcgi_finish_request();
            call_user_func(self::$after);
        }
        exit;
    }

    /** The answer of one call (testable without exit). */
    public static function handle(array $post, string $method): array
    {
        $op = (string) ($post['ai_op'] ?? '');
        if ($method !== 'POST' || !in_array($op, self::OPS, true)) {
            return ['ok' => false, 'message' => 'Bad request.', '_code' => 400];
        }
        $who = self::who();
        if (!$who) {
            return ['ok' => false, 'message' => 'Please log in again.', '_code' => 401];
        }
        if (!self::tokenOk($post)) {
            return ['ok' => false, 'message' => 'This page is out of date. Reload it and try again.', '_code' => 403];
        }
        ClientAi::ensureSchema();
        $s = ClientAi::settings();
        $clientId = (int) $who['client_id'];
        if (($refusal = ClientAi::refusal($clientId, $s)) !== '') {
            return ['ok' => false, 'message' => $refusal, '_code' => 403];
        }
        foreach (['text', 'title', 'name', 'instructions'] as $k) {
            if (isset($post[$k])) { // 6.10.58: a PIN typed as a message is hidden before it is saved or sent to the AI
                $post[$k] = ClientAccess::hide($clientId, (string) $post[$k]);
            }
        }
        $uuid = (string) ($post['uuid'] ?? '');
        $chat = $uuid !== '' ? ClientAi::chat($uuid, $clientId) : null;
        if ($uuid !== '' && !$chat) {
            return ['ok' => false, 'message' => 'This chat is no longer here.', 'gone' => true, '_code' => 404];
        }
        if (($op === 'send' || ($op === 'step' && ($post['op'] ?? '') === 'approve')) && !AutoResolve::pageAccepted($who)) {
            return ['ok' => false, 'message' => 'Accept the AI support terms first.', 'terms' => true, '_code' => 403];
        }
        try {
            switch ($op) {
                case 'terms':
                    if (!AutoResolve::pageSwitch($who, !empty($post['on']))) {
                        return ['ok' => false, 'message' => 'Only the client can accept the terms.'];
                    }

                    return ['ok' => true, 'accepted' => AutoResolve::pageAccepted($who) !== null];
                case 'list':
                    return ['ok' => true, 'chats' => ClientAi::chats($clientId, !empty($post['archived']), ClientAi::plain($post['q'] ?? '')), 'projects' => ClientAi::projects($clientId)];
                case 'project_save':
                    $project = null;
                    if ((string) ($post['project'] ?? '') !== '' && !($project = ClientAi::project((string) $post['project'], $clientId))) {
                        return ['ok' => false, 'message' => 'This project is no longer here.', '_code' => 404];
                    }
                    $r = ClientAi::saveProject($clientId, $project, ClientAi::plain($post['name'] ?? ''), ClientAi::plain($post['group'] ?? ''),
                        self::ownService($clientId, (int) ($post['service_id'] ?? 0)), ClientAi::plain($post['instructions'] ?? ''));

                    return $r + ['projects' => ClientAi::projects($clientId)];
                case 'project_delete':
                    $project = ClientAi::project((string) ($post['project'] ?? ''), $clientId);
                    if (!$project) {
                        return ['ok' => false, 'message' => 'This project is no longer here.', '_code' => 404];
                    }
                    ClientAi::deleteProject($project);

                    return ['ok' => true, 'projects' => ClientAi::projects($clientId), 'chats' => ClientAi::chats($clientId)];
                case 'project_note_delete':
                    $project = ClientAi::project((string) ($post['project'] ?? ''), $clientId);
                    if (!$project) {
                        return ['ok' => false, 'message' => 'This project is no longer here.', '_code' => 404];
                    }
                    ClientAi::deleteNote($project, (string) ($post['note'] ?? ''));

                    return ['ok' => true, 'projects' => ClientAi::projects($clientId)];
                case 'open':
                    return $chat ? self::state($chat, 0) : ['ok' => false, 'message' => 'Choose a chat.', '_code' => 400];
                case 'poll':
                    return $chat ? self::state($chat, (int) ($post['after'] ?? 0)) : ['ok' => false, 'message' => 'Choose a chat.', '_code' => 400];
                case 'sync': // 6.10.62: all an open page shows; one short line while it is what the page already has
                    $r = ($chat ? self::state($chat, 0) : ['ok' => true]) + ['chats' => ClientAi::chats($clientId, !empty($post['archived'])), 'projects' => ClientAi::projects($clientId),
                        'usage' => self::used($clientId), 'accepted' => AutoResolve::pageAccepted($who) !== null];
                    $rev = md5((string) json_encode($r, JSON_PARTIAL_OUTPUT_ON_ERROR));

                    return $rev === (string) ($post['rev'] ?? '') ? ['ok' => true, 'rev' => $rev] : $r + ['rev' => $rev];
                case 'send':
                    $project = (string) ($post['project'] ?? '') !== '' ? ClientAi::project((string) $post['project'], $clientId) : null;

                    return self::send($who, $s, $chat, ClientAi::plain($post['text'] ?? ''), (int) ($post['service_id'] ?? 0), (int) ($post['after'] ?? 0), $project,
                        ClientAi::plain($post['images'] ?? ''));
                case 'manage':
                    if (!$chat) {
                        return ['ok' => false, 'message' => 'Choose a chat.', '_code' => 400];
                    }
                    $projectId = 0;
                    if ((string) ($post['op'] ?? '') === 'move' && (string) ($post['project'] ?? '') !== '') {
                        $to = ClientAi::project((string) $post['project'], $clientId);
                        if (!$to) {
                            return ['ok' => false, 'message' => 'This project is no longer here.', '_code' => 404];
                        }
                        $projectId = (int) $to->id;
                    }
                    $why = ClientAi::manage($chat, (string) ($post['op'] ?? ''), ClientAi::plain($post['title'] ?? ''), $projectId);

                    return $why === '' ? ['ok' => true, 'chats' => ClientAi::chats($clientId), 'projects' => ClientAi::projects($clientId)] : ['ok' => false, 'message' => $why];
                case 'service':
                    if (!$chat) {
                        return ['ok' => false, 'message' => 'Choose a chat.', '_code' => 400];
                    }
                    $sid = self::ownService($clientId, (int) ($post['service_id'] ?? 0));
                    Capsule::table(ClientAi::CHATS)->where('id', $chat->id)->update(['service_id' => $sid]);

                    return ['ok' => true];
                case 'step':
                    if (!$chat) {
                        return ['ok' => false, 'message' => 'Choose a chat.', '_code' => 400];
                    }
                    if (($busy = ClientAi::claim($chat, 'Making a change')) !== '') {
                        return ['ok' => false, 'message' => $busy];
                    }
                    try {
                        $r = ClientAi::step($who, $chat, (int) ($post['message_id'] ?? 0), (string) ($post['key'] ?? ''), (string) ($post['op'] ?? ''), (string) ($post['pin'] ?? ''));
                    } finally {
                        ClientAi::release((int) $chat->id);
                    }

                    // From the step's own message on, so the page gets its new state with the note after it.
                    return $r + self::state(ClientAi::chat($uuid, $clientId), max(0, min((int) ($post['after'] ?? 0), (int) ($post['message_id'] ?? 0) - 1)));
                case 'ticket':
                    if (!$chat) {
                        return ['ok' => false, 'message' => 'Choose a chat.', '_code' => 400];
                    }
                    if (!empty($who['masquerade'])) {
                        return ['ok' => false, 'message' => 'Staff logged in as the client cannot open a ticket from here.'];
                    }

                    return ClientAi::ticket($who, $chat) + self::state(ClientAi::chat($uuid, $clientId), (int) ($post['after'] ?? 0));
            }
        } catch (\Throwable $e) {
            ModuleLogger::error('client_ai', 'Customer assistant call ' . $op . ' failed: ' . $e->getMessage());

            return ['ok' => false, 'message' => 'Something went wrong. Please try again.', '_code' => 500];
        }

        return ['ok' => false, 'message' => 'Bad request.', '_code' => 400];
    }

    /** A message: a new chat when none is given, the limits checked, then the AI answers (the page polls meanwhile). */
    private static function send(array $who, array $s, $chat, string $text, int $serviceId, int $after, $project = null, string $images = ''): array
    {
        $clientId = (int) $who['client_id'];
        $text = trim(str_replace("\0", '', $text));
        $urls = $images !== '' ? json_decode($images, true) : [];
        if (!is_array($urls)) {
            return ['ok' => false, 'message' => 'Only pictures can be added (PNG, JPEG, WebP or GIF).'];
        }
        $urls = array_values($urls);
        if ($text === '' && !$urls) {
            return ['ok' => false, 'message' => 'Write a message first.'];
        }
        if ($urls) {
            $perDay = ClientAiImages::available() ? (int) $s['client_ai_images_day'] : 0;
            if ($perDay < 1) {
                return ['ok' => false, 'message' => 'Pictures cannot be added here. Describe what you see instead.'];
            }
            if (count($urls) > ClientAiImages::PER_MESSAGE) {
                return ['ok' => false, 'message' => 'Add at most ' . ClientAiImages::PER_MESSAGE . ' pictures to one message.'];
            }
            if (ClientAi::usage($clientId)['images'] + count($urls) > $perDay) {
                return ['ok' => false, 'message' => 'You have added the most pictures for today. Describe what you see, or add pictures again tomorrow.', 'limit' => true];
            }
        }
        if (mb_strlen($text) > (int) $s['client_ai_max_chars']) {
            return ['ok' => false, 'message' => 'Your message is too long: at most ' . (int) $s['client_ai_max_chars'] . ' characters.'];
        }
        if (($limit = ClientAi::overLimit($clientId, 'message', $s)) !== '') {
            return ['ok' => false, 'message' => $limit, 'limit' => true];
        }
        if ($chat && ($why = ClientAi::stopped($chat, $s)) !== '') {
            return ['ok' => false, 'message' => ClientAi::stoppedText($why, ClientAi::chatTicket((int) $chat->id) !== null)];
        }
        if (!$chat) {
            // A new chat in a project works on the project's account unless the customer picked another one.
            $sid = self::ownService($clientId, $serviceId) ?: ($project ? self::ownService($clientId, (int) $project->service_id) : 0);
            $chat = ClientAi::create($who, $sid, $text !== '' ? $text : 'Screenshot', $project ? (int) $project->id : 0);
            $fresh = true;
        }
        if (($busy = ClientAi::claim($chat, 'Thinking')) !== '') {
            return ['ok' => false, 'message' => $busy];
        }
        $pics = ClientAiImages::accept((string) $chat->uuid, $urls);
        if (!$pics['ok']) {
            ClientAi::release((int) $chat->id);
            if (!empty($fresh)) {
                Capsule::table(ClientAi::CHATS)->where('id', $chat->id)->delete();
            }

            return ['ok' => false, 'message' => $pics['error']];
        }
        ClientAi::add((int) $chat->id, 'user', $text, array_filter(['by_staff' => !empty($who['masquerade']), 'images' => $pics['images']]));
        ClientAi::count($clientId, ['messages' => 1, 'images' => count($pics['images'])]);
        try {
            // Cron answers it should this request end before the answer starts.
            Capsule::table(ClientAi::CHATS)->where('id', $chat->id)->update(['queued_at' => ClientAi::now()]);
        } catch (\Throwable $e) {
            // older table
        }
        if (self::$defer) {
            $chatId = (int) $chat->id;
            self::$after = function () use ($who, $chat, $s, $chatId) {
                try {
                    $r = ClientAgent::reply($who, $chat, $s);
                    if (empty($r['ok'])) {
                        ClientAi::add($chatId, 'note', (string) $r['error'], ['error' => true]);
                    }
                } catch (\Throwable $e) {
                    ClientAi::release($chatId);
                    ClientAi::add($chatId, 'note', 'The assistant could not answer just now. Please try again in a moment, or open a ticket.', ['error' => true]);
                    ModuleLogger::error('client_ai', 'Customer assistant failed after the response: ' . $e->getMessage());
                }
            };
            $fresh = ClientAi::chat((string) $chat->uuid, $clientId);

            return ['ok' => true, 'chat' => ClientAi::chatShape($fresh)] + self::state($fresh, $after) + ['usage' => self::used($clientId)];
        }
        // The answer takes a while: let the page's polls through (PHP keeps the session locked otherwise) and finish
        // the answer even when the browser stops waiting.
        if (function_exists('session_write_close') && session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        @ignore_user_abort(true);
        @set_time_limit(ClientAgent::SECONDS + 90);
        try {
            $r = ClientAgent::reply($who, $chat, $s);
        } catch (\Throwable $e) {
            ClientAi::release((int) $chat->id);
            throw $e;
        }
        if (empty($r['ok'])) {
            ClientAi::add((int) $chat->id, 'note', (string) $r['error'], ['error' => true]);
        }
        $fresh = ClientAi::chat((string) $chat->uuid, $clientId);

        return ['ok' => true, 'chat' => ClientAi::chatShape($fresh)] + self::state($fresh, $after) + ['usage' => self::used($clientId)];
    }

    /** New messages of a chat and whether the assistant is still working. */
    private static function state($chat, int $after): array
    {
        $busy = (int) $chat->busy_until > ClientAi::now();
        $why = $busy ? '' : ClientAi::stopped($chat);
        $ticket = $why !== '' && ClientAi::chatTicket((int) $chat->id) !== null;

        return ['ok' => true, 'chat' => ClientAi::chatShape($chat), 'stopped' => $why === '' ? null : ['text' => ClientAi::stoppedText($why, $ticket), 'ticket' => $ticket], 'messages' => ClientAi::messages((int) $chat->id, $after), 'busy' => $busy,
            'busy_what' => $busy ? (string) $chat->busy_what : '', 'draft' => $busy ? (string) ($chat->draft ?? '') : '']
            // 6.10.4: a finished answer may have saved project notes.
            + (!$busy && (int) ($chat->project_id ?? 0) > 0 ? ['projects' => ClientAi::projects((int) $chat->client_id)] : []);
    }

    /** 6.10.69: what the page may know of the client's use: messages only, never tokens or what the answers cost. */
    private static function used(int $clientId): array
    {
        $u = ClientAi::usage($clientId);

        return ['day' => $u['day'], 'month' => $u['month']];
    }

    /** 6.10.1: open status page incidents on this client's servers, for the banner above the chat. */
    private static function incidents(int $clientId): array
    {
        try {
            if (!class_exists(IncidentPublic::class)) {
                return [];
            }
            $out = [];
            foreach (array_slice(IncidentPublic::forClient($clientId), 0, 3) as $i) {
                if (empty($i['done'])) {
                    $out[] = ['title' => (string) $i['title'], 'stage' => (string) $i['stage'], 'url' => (string) $i['url']];
                }
            }

            return $out;
        } catch (\Throwable $e) {
            return [];
        }
    }

    /** The service id when it is this client's active service, else 0. */
    private static function ownService(int $clientId, int $serviceId): int
    {
        if ($serviceId < 1) {
            return 0;
        }

        return Capsule::table('tblhosting')->where('id', $serviceId)->where('userid', $clientId)->where('domainstatus', 'Active')->exists() ? $serviceId : 0;
    }

    private static function who(): ?array
    {
        if (self::$who) {
            return call_user_func(self::$who);
        }

        return AccountProposals::who();
    }

    private static function token(): string
    {
        if (self::$token !== null) {
            return self::$token;
        }

        return function_exists('generate_token') ? (string) generate_token('plain') : '';
    }

    private static function tokenOk(array $post): bool
    {
        if (self::$token !== null) {
            return hash_equals(self::$token, (string) ($post['token'] ?? ''));
        }
        if (!function_exists('check_token')) {
            return false;
        }
        try {
            check_token('WHMCS.default'); // stops the request when the token is wrong

            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** The WHMCS folder on the site ("/" or "/billing/"), so the page's files load from any client area address. */
    private static function basePath(): string
    {
        try {
            $path = (string) parse_url((string) Capsule::table('tblconfiguration')->where('setting', 'SystemURL')->value('value'), PHP_URL_PATH);
        } catch (\Throwable $e) {
            $path = '';
        }

        return rtrim($path, '/') . '/';
    }

    private static function version(): string
    {
        return class_exists('\SahdevCloud\Lib\Cloud\CloudMigrator') ? (string) Cloud\CloudMigrator::VERSION : '1';
    }

    private static function e(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
    }
}
