<?php

namespace SahdevCloud\Lib;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

use WHMCS\Database\Capsule;

/**
 * 6.9.94: Workspace > Customer AI Assistant: the hosting company's settings for its customers' assistant (ClientAi),
 * every customer's chats (deleted ones too, until the keep time ends) and this month's use per customer.
 */
final class ClientAiAdminPage
{
    /** 6.9.95: who may read customers' chats (and usage): the right to manage live chat; settings admins get it in render(). */
    public static function mayRead(int $adminId): bool
    {
        $P = '\\SahdevCloud\\Lib\\PermissionService';
        try {
            return $adminId === 1 || $P::isSuperAdmin($adminId) || $P::hasPermission($adminId, $P::PERM_CLIENT_CHAT_MANAGE)
                || $P::hasPermission($adminId, $P::PERM_SETTINGS_MANAGE);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** $settings false: staff who only read chats (no Settings tab, no saving). */
    public static function render(string $url, bool $settings = true): string
    {
        ClientAi::ensureSchema();
        $tab = in_array($_GET['tab'] ?? '', ['settings', 'chats', 'usage'], true) ? (string) $_GET['tab'] : ($settings ? 'settings' : 'chats');
        if (!$settings && $tab === 'settings') {
            $tab = 'chats';
        }
        $notice = '';
        if ($settings && $tab === 'settings' && strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST' && isset($_POST['client_ai_save'])) {
            check_token('WHMCS.admin.default');
            try {
                ClientAi::save($_POST);
                $notice = 'Saved. Customers see the change the next time they open the assistant.';
            } catch (\Throwable $e) {
                $notice = 'Could not save: ' . $e->getMessage();
            }
        }
        $chatId = (int) ($_GET['chat'] ?? 0);
        // 6.10.5: a picture a customer added, for staff who may read the chats.
        if ($chatId > 0 && isset($_GET['img'])) {
            $c = Capsule::table(ClientAi::CHATS)->where('id', $chatId)->first();
            $file = $c ? ClientAiImages::path((string) $c->uuid, (string) $_GET['img']) : null;
            if ($file) {
                ClientAiImages::send($file);
            }

            return '<div class="alert alert-warning" style="margin:20px">This picture is no longer here.</div>';
        }
        $h = '<div class="sahdev-ui sahdev-client-ai" style="padding:16px;max-width:1150px">' . self::style()
            . '<h2>Customer AI Assistant</h2><p class="text-muted">Your own AI assistant for your customers, in the client area. It reaches only the customer\'s own services, '
            . 'and does on their hosting only what you allow here. Each answer uses your Sahdev Cloud AI credits; the model is the one in Sahdev Cloud › AI models '
            . '(task "Customer AI assistant", else the Copilot model).</p>';
        $tabs = ($settings ? ['settings' => 'Settings'] : []) + ['chats' => 'Chats', 'usage' => 'Usage this month'];
        $h .= '<ul class="nav nav-tabs" style="margin-bottom:16px">';
        foreach ($tabs as $k => $label) {
            $h .= '<li class="nav-item' . ($k === $tab ? ' active' : '') . '"><a class="nav-link' . ($k === $tab ? ' active' : '') . '" href="' . $url . '&tab=' . $k . '">' . self::e($label) . '</a></li>';
        }
        $h .= '</ul>';
        if ($notice !== '') {
            $h .= '<div class="alert alert-info">' . self::e($notice) . '</div>';
        }
        if ($tab === 'chats') {
            $h .= $chatId > 0 ? self::chat($url, $chatId) : self::chats($url);
        } elseif ($tab === 'usage') {
            $h .= self::usage();
        } else {
            $h .= self::settings();
        }

        return $h . '</div>';
    }

    private static function settings(): string
    {
        $s = ClientAi::settings();
        $token = function_exists('generate_token') ? generate_token('form') : '';
        $h = '<form method="post">' . $token . '<input type="hidden" name="client_ai_save" value="1">';

        $h .= '<div class="sdai-a-card"><label class="sdai-a-switch"><input type="checkbox" name="enabled" value="1"' . (!empty($s['client_ai_enabled']) ? ' checked' : '') . '> '
            . '<strong>Show the assistant to customers</strong></label><div class="text-muted small">Adds it to the client area menu (Support) and opens '
            . '<code>index.php?m=sahdevcloud&amp;page=ai</code>. Off: the page says it is not available.</div></div>';

        $h .= '<h3>How it looks</h3><div class="sdai-a-card sdai-a-grid">'
            . self::field('Name', '<input class="form-control" name="name" maxlength="40" value="' . self::e($s['client_ai_name']) . '">', 'Shown in the menu and on the page.')
            . self::field('Colour', '<input type="color" name="accent" value="' . self::e($s['client_ai_accent'] ?: '#e8590c') . '" style="width:70px;height:34px">'
                . ' <label class="small"><input type="checkbox" name="accent_clear" value="1" onchange="this.form.accent.disabled=this.checked"' . ($s['client_ai_accent'] === '' ? ' checked' : '') . '> use the live chat colour</label>', '')
            . self::field('Welcome line', '<input class="form-control" name="tagline" maxlength="200" value="' . self::e($s['client_ai_tagline']) . '">', 'Under "Hi, I\'m …".')
            . self::field('Note under the message box', '<input class="form-control" name="disclaimer" maxlength="200" value="' . self::e($s['client_ai_disclaimer']) . '">', '{name} is the assistant\'s name.')
            . self::field('Terms of Service address', '<input type="url" class="form-control" name="terms_url" maxlength="240" placeholder="https://" value="' . self::e($s['client_ai_terms_url']) . '">', 'Linked under the AI chats: "By chatting here you agree to our Terms of Service and Privacy Policy." Empty = the terms address set in WHMCS.')
            . self::field('Privacy Policy address', '<input type="url" class="form-control" name="privacy_url" maxlength="240" placeholder="https://" value="' . self::e($s['client_ai_privacy_url']) . '">', 'Linked next to the Terms of Service. Empty = not linked.')
            . '</div>';

        $h .= '<h3>Starter questions</h3><div class="sdai-a-card"><p class="text-muted small">Cards on an empty chat. A customer clicks one to send it. Leave all empty for the built-in four.</p>';
        $starters = json_decode((string) $s['client_ai_starters_json'], true);
        $starters = is_array($starters) && $starters ? $starters : ClientAi::STARTERS;
        for ($i = 0; $i < 6; $i++) {
            $st = $starters[$i] ?? ['title' => '', 'prompt' => ''];
            $h .= '<div class="sdai-a-row"><input class="form-control" name="starters[' . $i . '][title]" maxlength="60" placeholder="Card title" value="' . self::e($st['title']) . '">'
                . '<input class="form-control" name="starters[' . $i . '][prompt]" maxlength="500" placeholder="The message it sends" value="' . self::e($st['prompt']) . '"></div>';
        }
        $h .= '</div>';

        $h .= '<h3>Who may use it</h3><div class="sdai-a-card">';
        foreach (ClientAi::ACCESS as $k => $label) {
            $h .= '<label class="sdai-a-radio"><input type="radio" name="access" value="' . $k . '"' . ($s['client_ai_access'] === $k ? ' checked' : '') . '> ' . self::e($label) . '</label>';
        }
        $chosen = ClientAi::ids($s['client_ai_products']);
        $h .= '<details' . ($s['client_ai_access'] === 'products' ? ' open' : '') . '><summary>Products (for "Clients with one of these products")</summary><div class="sdai-a-checks">';
        try {
            $products = Capsule::table('tblproducts as p')->leftJoin('tblproductgroups as g', 'g.id', '=', 'p.gid')->where('p.retired', 0)
                ->orderBy('g.order')->orderBy('p.order')->limit(300)->get(['p.id', 'p.name', 'g.name as grp']);
        } catch (\Throwable $e) {
            $products = [];
        }
        foreach ($products as $p) {
            $h .= '<label><input type="checkbox" name="products[]" value="' . (int) $p->id . '"' . (in_array((int) $p->id, $chosen, true) ? ' checked' : '') . '> '
                . self::e(($p->grp ? $p->grp . ' › ' : '') . $p->name) . '</label>';
        }
        $h .= '</div><p class="text-muted small">Sell it as part of a plan: only customers with an active service of a ticked product get the assistant.</p></details></div>';

        $h .= '<h3>What it may do on a customer\'s hosting</h3><div class="sdai-a-card">';
        $help = ['off' => 'It reads the customer\'s services, domains, invoices and tickets in WHMCS and checks their websites from outside, and explains what to do.',
            'look' => 'It also looks inside the customer\'s cPanel account through MCP connectors (files, error logs, PHP version, email, DNS) but changes nothing.',
            'approve' => 'It may also prepare changes (fix a setting, write a website file). Each change waits as a step until the customer approves it with their PIN; it can be undone for 48 hours in Changes to your hosting.'];
        foreach (ClientAi::HOSTING as $k => $label) {
            $h .= '<label class="sdai-a-radio"><input type="radio" name="hosting" value="' . $k . '"' . ($s['client_ai_hosting'] === $k ? ' checked' : '') . '> <strong>' . self::e($label) . '</strong>'
                . '<span class="text-muted small"> ' . self::e($help[$k]) . '</span></label>';
        }
        $mcpOn = McpTools::on('fix_chat') || McpTools::on('copilot') || !empty(Capsule::table('tblsahdevcli_settings')->value('mcp_tools_enabled'));
        $h .= '<label class="sdai-a-switch" style="margin-top:10px"><input type="checkbox" name="mcp" value="1"' . (!empty($s['mcp_tools_client_ai']) ? ' checked' : '') . '> Use MCP connectors for the assistant</label>';
        if (!$mcpOn) {
            $h .= '<div class="alert alert-warning small" style="margin-top:8px">MCP tools are off. Turn them on in Workspace › MCP connectors to let the assistant look into hosting accounts.</div>';
        } elseif (empty(Capsule::table('tblsahdevcli_settings')->value('mcp_tools_changes'))) {
            $h .= '<div class="text-muted small">"AI may change things" is off in MCP connectors, so the assistant only looks even when changes are allowed here.</div>';
        }
        // 6.10.0: the assistant uses exactly the servers that are on in MCP connectors (no second list to keep in step).
        $h .= '<p style="margin:12px 0 4px"><strong>Servers it works on</strong> <span class="text-muted small">— every server that is on in '
            . '<a href="addonmodules.php?module=sahdevcloud&amp;action=mcp_connectors">MCP connectors</a>; turn one off there to keep the assistant out. Safe mode = look only.</span></p><div class="sdai-a-checks">';
        $any = false;
        foreach (McpServers::servers() as $server) {
            if (empty($server['enabled'])) {
                continue;
            }
            $any = true;
            $h .= '<span><i class="fas fa-check" style="color:#15803d"></i> ' . self::e($server['name']) . ' <span class="text-muted small">(' . self::e(McpServers::rules($server)['mode'] === 'full' ? 'Full' : 'Safe: look only') . ')</span></span>';
        }
        if (!$any) {
            $h .= '<span class="text-muted small">No server is on in MCP connectors yet.</span>';
        }
        $h .= '</div>' . self::field('Tools it may never use', '<textarea class="form-control" name="blocked" rows="2" placeholder="cpanel_email_delete_* cpanel_mysql_delete_*">' . self::e($s['client_ai_blocked']) . '</textarea>',
                'Tool names or patterns with *, on top of the server\'s block template. Changing passwords, keys and server access is always blocked.') . '</div>';

        $h .= '<h3>Limits per customer</h3><div class="sdai-a-card sdai-a-grid">'
            . self::field('Messages a day', '<input type="number" class="form-control" name="day_messages" min="0" max="' . ClientAi::highest('client_ai_day_messages') . '" value="' . (int) $s['client_ai_day_messages'] . '">', '0 = no limit.')
            . self::field('Messages a month', '<input type="number" class="form-control" name="month_messages" min="0" max="30000" value="' . (int) $s['client_ai_month_messages'] . '">', '0 = no limit.')
            . self::field('Changes approved a day', '<input type="number" class="form-control" name="day_changes" min="0" max="' . ClientAi::highest('client_ai_day_changes') . '" value="' . (int) $s['client_ai_day_changes'] . '">', '0 = no limit.')
            . self::field('Failed changes before your team takes over', '<input type="number" class="form-control" name="max_failed" min="1" max="' . ClientAi::highest('client_ai_max_failed') . '" value="' . (int) $s['client_ai_max_failed'] . '">',
                'Counted in one chat. Sahdev then opens a ticket with what it found, with the status for tickets your team must take over. The most you can set is ' . ClientAi::highest('client_ai_max_failed') . '.')
            . self::field('Most AI credit for one chat (US cents)', '<input type="number" class="form-control" name="chat_cents" min="1" max="' . ClientAi::highest('client_ai_chat_cents') . '" value="' . (int) $s['client_ai_chat_cents'] . '">',
                'The chat then stops and the customer can send it to your team or start a new one. The most you can set is ' . ClientAi::highest('client_ai_chat_cents') . '.')
            . self::field('Longest message (characters)', '<input type="number" class="form-control" name="max_chars" min="200" max="20000" value="' . (int) $s['client_ai_max_chars'] . '">', '')
            . self::field('Cost a day per customer (USD)', '<input type="number" step="0.01" class="form-control" name="day_usd" min="0" value="' . self::e($s['client_ai_day_usd']) . '">', 'What Sahdev Cloud charges for one customer\'s answers in a day. 0 = no limit.')
            . self::field('Cost a month per customer (USD)', '<input type="number" step="0.01" class="form-control" name="month_usd" min="0" value="' . self::e($s['client_ai_month_usd']) . '">', '0 = no limit. Customers see "allowance used", never amounts.')
            . self::field('Pictures a day per customer', '<input type="number" class="form-control" name="images_day" min="0" max="200" value="' . (int) $s['client_ai_images_day'] . '">', 'Screenshots customers may add (PNG, JPEG, WebP or GIF only, at most 3 per message and 4 MB each). 0 = customers cannot add pictures.')
            . self::field('Keep chats (days)', '<input type="number" class="form-control" name="keep_days" min="7" max="3650" value="' . (int) $s['client_ai_keep_days'] . '">', 'Then they are removed, deleted ones too.')
            . '</div><p class="text-muted small">One answer may take as many AI steps as Sahdev Cloud › AI models › Steps and answer length sets for "Customer AI assistant".</p>';

        $h .= '<h3>Your instructions</h3><div class="sdai-a-card">' . self::field('', '<textarea class="form-control" name="instructions" rows="6" maxlength="6000" placeholder="For example: We are HostCo. Our support is open 24/7. Recommend our Business plan for online shops.">'
            . self::e($s['client_ai_instructions']) . '</textarea>', 'The assistant follows these after its own safety rules (only the customer\'s own accounts, no secrets, nothing harmful).') . '</div>';

        return $h . '<p><button type="submit" class="btn btn-primary">Save</button> <a class="btn btn-default" target="_blank" rel="noopener" href="' . self::e(self::systemUrl() . 'index.php?m=sahdevcloud&page=ai')
            . '">Open the customer page</a></p></form>';
    }

    private static function chats(string $url): string
    {
        $q = (string) ($_GET['q'] ?? '');
        $status = (string) ($_GET['status'] ?? '');
        $page = max(1, (int) ($_GET['p'] ?? 1));
        $client = max(0, (int) ($_GET['client'] ?? 0));
        $list = ClientAi::staffChats($q, $status, $page, 50, $client);
        $h = '<form method="get" class="sdai-a-row" style="max-width:720px">';
        foreach (['module' => 'sahdevcloud', 'action' => 'client_ai', 'tab' => 'chats'] + ($client ? ['client' => $client] : []) as $k => $v) {
            $h .= '<input type="hidden" name="' . $k . '" value="' . $v . '">';
        }
        $h .= '<input class="form-control" name="q" value="' . self::e($q) . '" placeholder="Client name, email, client id or chat title">'
            . '<select class="form-control" name="status" style="max-width:160px"><option value="">All chats</option>';
        foreach (['active' => 'Open', 'archived' => 'Archived', 'deleted' => 'Deleted by the customer', 'misuse' => 'Possible misuse'] as $k => $label) {
            $h .= '<option value="' . $k . '"' . ($status === $k ? ' selected' : '') . '>' . $label . '</option>';
        }
        $h .= '</select><button class="btn btn-default">Search</button></form>';
        if ($client) {
            $h .= '<p>Only the chats of client #' . $client . '. <a href="' . $url . '&tab=chats">Show every client</a></p>';
        }
        if (!$list['rows']) {
            return $h . '<p class="text-muted">No chats yet.</p>';
        }
        $h .= '<table class="table table-striped"><thead><tr><th>Customer</th><th>Chat</th><th>Project</th><th>Status</th><th>Messages</th><th>Tokens</th><th>Last message</th></tr></thead><tbody>';
        foreach ($list['rows'] as $c) {
            $who = trim($c->firstname . ' ' . $c->lastname) . ($c->companyname ? ' (' . $c->companyname . ')' : '');
            $h .= '<tr><td><a href="clientssummary.php?userid=' . (int) $c->client_id . '">' . self::e($who ?: '#' . $c->client_id) . '</a></td>'
                . '<td><a href="' . $url . '&tab=chats&chat=' . (int) $c->id . '">' . self::e($c->title) . '</a>' . (ClientAi::misuses($c) ? ' <span class="label label-danger">Possible misuse</span>' : '') . '</td><td>' . self::e((string) ($c->project_name ?? '')) . '</td>'
                . '<td>' . self::e(['active' => 'Open', 'archived' => 'Archived', 'deleted' => 'Deleted'][$c->status] ?? $c->status) . '</td>'
                . '<td>' . (int) $c->messages . '</td><td>' . number_format((int) $c->tokens_in + (int) $c->tokens_out) . '</td>'
                . '<td>' . self::e(date('Y-m-d H:i', (int) $c->updated_at)) . '</td></tr>';
        }
        $h .= '</tbody></table>';
        $pages = (int) ceil($list['total'] / 50);
        if ($pages > 1) {
            $h .= '<p>Page ' . $page . ' of ' . $pages . ' ';
            if ($page > 1) {
                $h .= '<a href="' . $url . '&tab=chats&q=' . rawurlencode($q) . '&status=' . rawurlencode($status) . '&p=' . ($page - 1) . '">Newer</a> ';
            }
            if ($page < $pages) {
                $h .= '<a href="' . $url . '&tab=chats&q=' . rawurlencode($q) . '&status=' . rawurlencode($status) . '&p=' . ($page + 1) . '">Older</a>';
            }
            $h .= '</p>';
        }

        return $h;
    }

    private static function chat(string $url, int $id): string
    {
        $c = Capsule::table(ClientAi::CHATS)->where('id', $id)->first();
        if (!$c) {
            return '<p>No such chat. <a href="' . $url . '&tab=chats">Back</a></p>';
        }
        $client = Capsule::table('tblclients')->where('id', $c->client_id)->first(['firstname', 'lastname', 'companyname']);
        $project = (int) ($c->project_id ?? 0) > 0 ? Capsule::table(ClientAi::PROJECTS)->where('id', (int) $c->project_id)->first(['name', 'grp', 'instructions']) : null;
        $h = '<p><a href="' . $url . '&tab=chats">← All chats</a></p><h3>' . self::e($c->title) . '</h3><p class="text-muted">'
            . '<a href="clientssummary.php?userid=' . (int) $c->client_id . '">' . self::e($client ? trim($client->firstname . ' ' . $client->lastname) : '#' . $c->client_id) . '</a>'
            . ($project ? ' · project ' . self::e(($project->grp ? $project->grp . ' › ' : '') . $project->name) : '')
            . ((int) $c->service_id > 0 ? ' · <a href="clientsservices.php?userid=' . (int) $c->client_id . '&id=' . (int) $c->service_id . '">service #' . (int) $c->service_id . '</a>' : '')
            . ' · started ' . self::e(date('Y-m-d H:i', (int) $c->created_at)) . ' · ' . self::e($c->status)
            . ((int) $c->deleted_at ? ' on ' . self::e(date('Y-m-d H:i', (int) $c->deleted_at)) : '') . ' · ' . number_format((int) $c->tokens_in + (int) $c->tokens_out) . ' tokens</p>';
        foreach (ClientAi::misuses($c) as $m) {
            $h .= '<div class="alert alert-danger"><strong>Possible misuse of Sahdev, looks like ' . ($m['looks'] === 'mistake' ? 'a mistake' : 'an exploit') . '</strong> (' . date('Y-m-d H:i', (int) $m['at']) . ')<br>'
                . self::e($m['what']) . '<br><em>' . self::e($m['why']) . '</em><br>Sahdev did not do what was asked and offered no change.'
                . (!empty($m['held']) ? ' Prepared but not offered: ' . self::e(implode('; ', (array) $m['held'])) . '.' : '') . '</div>';
        }
        $h .= '<div class="sdai-a-thread">';
        foreach (ClientAi::messages((int) $c->id) as $m) {
            $data = (array) $m['data'];
            $time = date('H:i', (int) $m['at']);
            if ($m['role'] === 'activity') {
                $h .= '<details class="sdai-a-act"><summary>' . ($data['ok'] ?? true ? '✓' : '✕') . ' ' . self::e($m['text']) . ' <span class="text-muted">' . $time . '</span></summary>'
                    . '<pre>' . self::e((string) ($data['detail'] ?? '')) . '</pre></details>';
                continue;
            }
            $h .= '<div class="sdai-a-msg sdai-a-' . self::e($m['role']) . '"><div class="sdai-a-who">' . self::e(['user' => 'Customer' . (!empty($data['by_staff']) ? ' (staff logged in as client)' : ''), 'assistant' => 'Assistant', 'note' => 'Sahdev'][$m['role']] ?? $m['role'])
                . ' <span class="text-muted">' . $time . '</span></div><div class="sdai-a-text">' . nl2br(self::e($m['text'])) . '</div>';
            foreach ((array) ($data['images'] ?? []) as $im) {
                $src = $url . '&tab=chats&chat=' . (int) $c->id . '&img=' . rawurlencode((string) ($im['id'] ?? ''));
                $h .= '<a href="' . $src . '" target="_blank" rel="noopener"><img src="' . $src . '" alt="Picture the customer added" loading="lazy" style="max-height:160px;max-width:240px;border-radius:8px;border:1px solid #ddd;margin:6px 6px 0 0"></a>';
            }
            foreach ((array) ($data['steps'] ?? []) as $st) {
                $h .= '<div class="sdai-a-step"><strong>' . self::e($st['title'] ?? '') . '</strong> · ' . self::e($st['state'] ?? 'new') . ' · <code>' . self::e($st['tool'] ?? '') . '</code>'
                    . (!empty($st['result']) ? '<div class="small">' . self::e($st['result']) . '</div>' : '') . '</div>';
            }
            $h .= '</div>';
        }

        return $h . '</div>';
    }

    /**
     * 6.9.95: the client's assistant chats on their WHMCS profile (Summary), newest first, each opening its transcript.
     */
    public static function clientPanel(int $clientId, string $url): string
    {
        ClientAi::ensureSchema();
        $list = ClientAi::staffChats('', '', 1, 8, $clientId);
        if (!$list['total']) {
            return '';
        }
        $h = '<div class="clientssummarybox sahdev-client-ai-panel" style="margin:10px 0;padding:12px 14px;border:1px solid #ddd;border-radius:8px">'
            . '<div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:6px"><strong><i class="fas fa-robot"></i> AI assistant chats (' . (int) $list['total'] . ')</strong>'
            . '<a href="' . self::e($url . '&tab=chats&client=' . $clientId) . '">All of them</a></div><table class="table table-condensed" style="margin:0"><tbody>';
        foreach ($list['rows'] as $c) {
            $status = ['active' => '', 'archived' => ' (archived)', 'deleted' => ' (deleted by the client)'][$c->status] ?? '';
            $h .= '<tr><td><a href="' . self::e($url . '&tab=chats&chat=' . (int) $c->id) . '">' . self::e($c->title) . '</a>' . self::e($status)
                . ((string) ($c->project_name ?? '') !== '' ? ' <span class="label label-default">' . self::e($c->project_name) . '</span>' : '') . '</td>'
                . '<td style="text-align:right;white-space:nowrap">' . (int) $c->messages . ' messages · ' . self::e(date('Y-m-d H:i', (int) $c->updated_at)) . '</td></tr>';
        }

        return $h . '</tbody></table></div>';
    }

    private static function usage(): string
    {
        $rows = ClientAi::staffUsage();
        if (!$rows) {
            return '<p class="text-muted">No use this month yet.</p>';
        }
        $h = '<table class="table table-striped"><thead><tr><th>Customer</th><th>Messages</th><th>AI steps</th><th>Changes</th><th>Tokens</th><th>From cache</th><th>Cost (USD)</th></tr></thead><tbody>';
        $t = ['m' => 0, 's' => 0, 'c' => 0, 'k' => 0, 'usd' => 0.0];
        foreach ($rows as $r) {
            $tokens = (int) $r->tokens_in + (int) $r->tokens_out;
            $t['m'] += (int) $r->messages;
            $t['s'] += (int) $r->steps;
            $t['c'] += (int) $r->changes;
            $t['k'] += $tokens;
            $usd = (int) ($r->cost_micro ?? 0) / 1000000;
            $t['usd'] += $usd;
            $cached = (int) $r->tokens_in > 0 ? (int) round(100 * (int) ($r->tokens_cached ?? 0) / (int) $r->tokens_in) : 0;
            $h .= '<tr><td><a href="clientssummary.php?userid=' . (int) $r->client_id . '">' . self::e(trim($r->firstname . ' ' . $r->lastname) ?: '#' . $r->client_id) . '</a></td>'
                . '<td>' . (int) $r->messages . '</td><td>' . (int) $r->steps . '</td><td>' . (int) $r->changes . '</td><td>' . number_format($tokens) . '</td>'
                . '<td>' . $cached . '%</td><td>' . number_format($usd, 4) . '</td></tr>';
        }

        return $h . '</tbody><tfoot><tr><th>Top ' . count($rows) . '</th><th>' . $t['m'] . '</th><th>' . $t['s'] . '</th><th>' . $t['c'] . '</th><th>' . number_format($t['k']) . '</th><th></th><th>' . number_format($t['usd'], 4) . '</th></tr></tfoot></table>'
            . '<p class="text-muted small">What it cost: Sahdev Cloud › Usage.</p>';
    }

    private static function field(string $label, string $input, string $help): string
    {
        return '<div class="sdai-a-field">' . ($label !== '' ? '<label><strong>' . self::e($label) . '</strong></label>' : '') . $input
            . ($help !== '' ? '<div class="text-muted small">' . self::e($help) . '</div>' : '') . '</div>';
    }

    private static function style(): string
    {
        return '<style>.sahdev-client-ai h3{margin:22px 0 8px;font-size:1.15em}.sdai-a-card{border:1px solid var(--sdv-line,#ddd);border-radius:10px;padding:14px 16px;background:var(--sdv-surface,transparent)}'
            . '.sdai-a-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(240px,1fr));gap:14px}.sdai-a-field label{display:block;margin-bottom:4px}'
            . '.sdai-a-row{display:flex;gap:8px;margin-bottom:8px}.sdai-a-row .form-control:first-child{max-width:240px}.sdai-a-radio{display:block;font-weight:normal;margin:6px 0}'
            . '.sdai-a-switch{font-weight:normal}.sdai-a-checks{display:grid;grid-template-columns:repeat(auto-fill,minmax(260px,1fr));gap:4px 16px;margin:8px 0}.sdai-a-checks label{font-weight:normal;margin:0}'
            . '.sdai-a-thread{max-width:860px}.sdai-a-msg{border:1px solid var(--sdv-line,#ddd);border-radius:10px;padding:10px 12px;margin:8px 0}.sdai-a-user{background:rgba(127,127,127,.08)}'
            . '.sdai-a-note{font-style:italic}.sdai-a-who{font-weight:600;margin-bottom:4px}.sdai-a-act{margin:2px 0 2px 12px;font-size:.92em}.sdai-a-act pre{max-height:260px;overflow:auto;white-space:pre-wrap}'
            . '.sdai-a-step{border-left:3px solid var(--sdv-accent,#e8590c);padding:4px 10px;margin-top:8px}</style>';
    }

    private static function systemUrl(): string
    {
        try {
            $u = (string) Capsule::table('tblconfiguration')->where('setting', 'SystemURL')->value('value');
        } catch (\Throwable $e) {
            $u = '';
        }

        return $u !== '' ? rtrim($u, '/') . '/' : '../';
    }

    private static function e($s): string
    {
        return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
    }
}
