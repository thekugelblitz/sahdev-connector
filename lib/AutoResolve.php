<?php

namespace SahdevCloud\Lib;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

use WHMCS\Database\Capsule;

/**
 * 6.10.50: the client decides per ticket whether Autopilot may answer by itself: a box on the new ticket page, a switch
 * in the ticket for client and staff, and the terms the client accepts. Off until autopilot_client_choice is on; without it
 * Autopilot works as before. Draft Mode stays above it: while it is on, chosen tickets are drafts too.
 */
class AutoResolve
{
    /** One row per switch, never changed: who, when, which terms. The newest row of a ticket is its state. */
    const TABLE = 'tblsahdevcli_auto_resolve';

    /** Raise it when the meaning of termsHtml() changes: the record says which text a client accepted. */
    const TERMS_VERSION = '2'; // 2: also covers the AI assistant page

    const NOTES = [
        'on' => 'Switched on.',
        'off' => 'Switched off. Our support team handles this ticket.',
        'limit' => 'You reached the number of tickets for today. Our support team handles this ticket.',
        'client' => 'Only the client can accept the terms.',
        'spent' => 'Every attempt of this ticket is used. To allow more, raise the attempts per ticket in the Sahdev portal.',
        'no' => 'This could not be changed. Please open the ticket again.',
    ];

    public static function ensureSchema(): void
    {
        if (Capsule::schema()->hasTable(self::TABLE)) {
            return;
        }
        try {
            Capsule::schema()->create(self::TABLE, function ($t) {
                $t->increments('id');
                $t->integer('ticket_id')->unsigned()->index();
                $t->integer('client_id')->unsigned()->default(0)->index();
                $t->boolean('is_on')->default(0);
                $t->string('by_type', 8); // client or staff
                $t->integer('by_id')->unsigned()->default(0);
                $t->string('by_name', 120)->default('');
                $t->string('terms', 190)->default(''); // version of our page, or the address of the company's own
                $t->dateTime('created_at')->nullable();
            });
        } catch (\Throwable $e) {
            // Another request made it first
        }
    }

    public static function settings(): array
    {
        try {
            return (array) Capsule::table('tblsahdevcli_settings')->first();
        } catch (\Throwable $e) {
            return [];
        }
    }

    // ------------------------------------------------------------------ the rules

    /** Whether this client gets the choice for a ticket in this department. */
    public static function offered(array $s, int $clientId, int $dept = 0): bool
    {
        if (empty($s['autopilot_enabled']) || empty($s['autopilot_client_choice']) || $clientId <= 0) {
            return false;
        }
        $only = self::ids($s['autopilot_choice_clients'] ?? '');
        $allowed = self::ids($s['autopilot_allowed_depts'] ?? '');

        return (!$only || in_array($clientId, $only, true))
            && ($dept <= 0 || ((!$allowed || in_array($dept, $allowed, true)) && !in_array($dept, self::ids($s['autopilot_blocked_depts'] ?? ''), true)));
    }

    /** May Autopilot send its reply to the client of this ticket, or is it a draft for staff? */
    public static function maySend(array $s, int $ticketId): bool
    {
        if (!empty($s['autopilot_draft_mode'] ?? 1)) { // a missing setting counts as Draft Mode
            return false;
        }
        if (empty($s['autopilot_client_choice'])) {
            return true;
        }
        $clientId = (int) Capsule::table('tbltickets')->where('id', $ticketId)->value('userid');

        return self::offered($s, $clientId) && self::isOn($ticketId);
    }

    public static function isOn(int $ticketId): bool
    {
        $row = self::last($ticketId);

        return $row && (int) $row->is_on === 1;
    }

    public static function last(int $ticketId)
    {
        self::ensureSchema();

        return Capsule::table(self::TABLE)->where('ticket_id', $ticketId)->orderBy('id', 'desc')->first();
    }

    /** The client's own acceptance in this ticket, or null. */
    private static function accepted(int $ticketId)
    {
        return Capsule::table(self::TABLE)->where('ticket_id', $ticketId)->where('by_type', 'client')->where('is_on', 1)->orderBy('id', 'desc')->first();
    }

    /** When staff switched it on again: a handover before that no longer keeps Autopilot out. '' when they did not. */
    public static function reopenedAt(int $ticketId): string
    {
        self::ensureSchema();

        return (string) Capsule::table(self::TABLE)->where('ticket_id', $ticketId)->where('by_type', 'staff')->where('is_on', 1)->max('created_at');
    }

    /** The client switches it in their own ticket. @return string a NOTES key */
    public static function byClient($ticket, ?array $who, bool $on): string
    {
        self::ensureSchema();
        if (!$ticket || !$who || (int) $ticket->userid <= 0 || (int) $ticket->userid !== (int) $who['client_id']
            || (empty($who['owner']) && empty($who['tickets']))) { // a user of the account without the ticket right
            return 'no';
        }
        if (!$on) {
            return self::write($ticket, false, 'client', (int) $who['user_id'], (string) $who['name']);
        }
        if (!empty($who['masquerade'])) {
            return 'client'; // staff in the client's area cannot accept for them
        }
        $s = self::settings();
        if (!self::offered($s, (int) $who['client_id'], (int) $ticket->did)) {
            return 'no';
        }
        $today = Capsule::table(self::TABLE)->where('client_id', (int) $who['client_id'])->where('by_type', 'client')->where('is_on', 1)
            ->where('created_at', '>=', date('Y-m-d') . ' 00:00:00')->whereNotIn('ticket_id', [self::PAGE, (int) $ticket->id])->distinct()->count('ticket_id');
        if ($today >= max(1, (int) ($s['autopilot_client_daily'] ?? 5))) {
            return 'limit';
        }

        return self::write($ticket, true, 'client', (int) $who['user_id'], (string) $who['name']);
    }

    /** Staff may always switch it off, and on again only where the client accepted the terms. @return string a NOTES key */
    public static function byStaff($ticket, int $adminId, bool $on): string
    {
        self::ensureSchema();
        if (!$ticket || $adminId <= 0) {
            return 'no';
        }
        if ($on && !self::accepted((int) $ticket->id)) {
            return 'client';
        }
        if ($on && AutopilotProcessor::attempts((int) $ticket->id) >= self::attemptsMax(self::settings())) {
            return 'spent';
        }
        $a = Capsule::table('tbladmins')->where('id', $adminId)->first();

        return self::write($ticket, $on, 'staff', $adminId, $a ? trim($a->firstname . ' ' . $a->lastname) : '');
    }

    private static function write($ticket, bool $on, string $type, int $byId, string $name): string
    {
        Capsule::table(self::TABLE)->insert(['ticket_id' => (int) $ticket->id, 'client_id' => (int) $ticket->userid, 'is_on' => $on ? 1 : 0,
            'by_type' => $type, 'by_id' => $byId, 'by_name' => mb_substr($name, 0, 120), 'terms' => $on && $type === 'client' ? self::termsId() : '',
            'created_at' => date('Y-m-d H:i:s')]);
        if (!$on) {
            AccountProposals::withdrawTicket((int) $ticket->id, 'Sahdev was switched off for this ticket.');
        }
        ModuleLogger::info('AutoResolve', 'Switched ' . ($on ? 'on' : 'off') . " by {$type} {$byId}", (int) $ticket->id);

        return $on ? 'on' : 'off';
    }

    // ------------------------------------------------------------------ the AI assistant page (page=ai): one yes per user, apart from tickets

    /** The ticket_id of the rows about the AI assistant page. */
    const PAGE = 0;

    /** The newest rows of the client's users for the AI assistant page: user id => row. */
    private static function pageRows(int $clientId): array
    {
        self::ensureSchema();
        $rows = [];
        foreach (Capsule::table(self::TABLE)->where('ticket_id', self::PAGE)->where('client_id', $clientId)->orderBy('id')->get() as $row) {
            $rows[(int) $row->by_id] = $row;
        }

        return $rows;
    }

    /** The acceptance of today's terms that lets this user write to the assistant, or null. Staff logged in as the client go by any user's. */
    public static function pageAccepted(array $who)
    {
        foreach (self::pageRows((int) $who['client_id']) as $userId => $row) {
            if ((int) $row->is_on === 1 && $row->terms === self::termsId() && (!empty($who['masquerade']) || $userId === (int) $who['user_id'])) {
                return $row;
            }
        }

        return null;
    }

    /** The user accepts the terms for the AI assistant page, or stops. Staff logged in as the client can do neither. */
    public static function pageSwitch(array $who, bool $on): bool
    {
        self::ensureSchema();
        if (!empty($who['masquerade'])) {
            return false;
        }
        Capsule::table(self::TABLE)->insert(['ticket_id' => self::PAGE, 'client_id' => (int) $who['client_id'], 'is_on' => $on ? 1 : 0, 'by_type' => 'client',
            'by_id' => (int) $who['user_id'], 'by_name' => mb_substr((string) $who['name'], 0, 120), 'terms' => $on ? self::termsId() : '', 'created_at' => date('Y-m-d H:i:s')]);
        ModuleLogger::info('AutoResolve', 'AI assistant page switched ' . ($on ? 'on' : 'off') . ' by user ' . (int) $who['user_id'] . ' of client ' . (int) $who['client_id'], null);

        return true;
    }

    /** TicketOpen: the box was ticked on the new ticket page. */
    public static function opened(int $ticketId, array $post): void
    {
        if (empty($post['sahdev_auto_resolve']) || defined('ADMINAREA')) {
            return;
        }
        $note = self::byClient(Capsule::table('tbltickets')->where('id', $ticketId)->first(), AccountProposals::who(), true);
        if ($note !== 'on') {
            ModuleLogger::info('AutoResolve', 'The box was ticked, but not switched on: ' . self::NOTES[$note], $ticketId);
        }
    }

    // ------------------------------------------------------------------ the client's side

    private static function name(): string
    {
        return ChatService::assistantName();
    }

    /** The company's own page when it is an https address, else ours. */
    public static function termsUrl(?array $s = null): string
    {
        $own = trim((string) (($s ?? self::settings())['autopilot_terms_url'] ?? ''));

        return preg_match('~^https://[^\s"\'<>]+$~i', $own) ? $own : 'index.php?m=sahdevcloud&page=ai-terms';
    }

    private static function termsId(): string
    {
        $url = self::termsUrl();

        return strpos($url, 'https://') === 0 ? mb_substr($url, 0, 190) : self::TERMS_VERSION;
    }

    /** The box on the new ticket page. WHMCS has no place for it, so a script adds it; without the form nothing shows and it stays off. */
    public static function ticketBox(array $vars): string
    {
        if (($vars['templatefile'] ?? '') !== 'supportticketsubmit-steptwo') {
            return '';
        }
        $who = AccountProposals::who();
        if (!$who || !self::offered(self::settings(), (int) $who['client_id'], (int) ($vars['deptid'] ?? $_REQUEST['deptid'] ?? 0))) {
            return '';
        }
        $html = '<div class="sahdev-auto-resolve" style="border:1px solid rgba(128,128,128,.35);border-radius:6px;padding:14px 16px;margin:0 0 20px">'
            . '<label style="display:flex;gap:10px;align-items:flex-start;margin:0;font-weight:400;cursor:pointer">'
            . '<input type="checkbox" name="sahdev_auto_resolve" value="1"' . (!empty($_POST['sahdev_auto_resolve']) ? ' checked' : '') . ' style="margin-top:4px;flex:none">'
            . '<span><strong>Let ' . self::e(self::name()) . ', our AI engineer, work on this ticket</strong><br>'
            . 'It can check my hosting account and reply to me here. It changes nothing without my PIN. I can switch it off at any time. I accept the '
            . '<a href="' . self::e(self::termsUrl()) . '" target="_blank" rel="noopener">AI support terms and disclaimer</a> (opens in a new tab).</span></label></div>';

        return '<script>(function(){var m=document.querySelector(\'form[action*="submitticket"] textarea[name="message"]\'),f=m&&m.form;'
            . 'if(!f||f.querySelector(\'[name="sahdev_auto_resolve"]\'))return;var s=f.querySelectorAll(\'[type="submit"]\'),b=s[s.length-1];if(!b)return;'
            . 'var d=document.createElement("div");d.innerHTML=' . json_encode($html, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) . ';'
            . 'var p=b.parentNode===f?b:b.parentNode;p.parentNode.insertBefore(d.firstChild,p);})();</script>';
    }

    /** Puts clientRow() into WHMCS's "Ticket Information" boxes (some themes have a second one for phones), else above the reply form. */
    public static function ticketSwitch(array $vars, array $q): string
    {
        $row = ($vars['templatefile'] ?? '') === 'viewticket' ? self::clientRow($q) : '';

        return $row === '' ? '' : '<script>(function(){var h=' . json_encode($row, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) . ','
            . 'p=document.querySelectorAll(\'[menuitemname^="Ticket Information"]\'),m=document.querySelector(\'textarea[name="replymessage"]\');'
            . 'function add(to,before){var d=document.createElement("div");d.className="list-group-item";d.innerHTML=h;to.insertBefore(d,before||null)}'
            . 'p.forEach(function(e){add(e.querySelector(".panel-body")||e.querySelector(".list-group")||e)});'
            . 'if(!p.length&&m&&m.form)add(m.form.parentNode,m.form)})();</script>';
    }

    /** The switch itself. $q: tid, c and note of the page's address. */
    public static function clientRow(array $q): string
    {
        $who = AccountProposals::who();
        $t = $who ? self::ticket($q) : null;
        if (!$t || (int) $t->userid !== (int) $who['client_id']) {
            return '';
        }
        $s = self::settings();
        $on = self::isOn((int) $t->id);
        if (!self::offered($s, (int) $who['client_id'], (int) $t->did) || ($t->status === 'Closed' && !$on)) {
            return '';
        }
        $note = self::NOTES[$q['sahdev_note'] ?? ''] ?? '';
        $max = self::attemptsMax($s);

        return '<div class="sahdev-auto-resolve"><strong>AI engineer ' . self::e(self::name()) . ': ' . ($on ? 'on' : 'off') . '</strong>'
            . ($note !== '' ? '<div role="status" style="margin:6px 0">' . self::e($note) . '</div>' : '')
            . '<div style="margin:4px 0 8px;font-size:.92em">' . ($on
                ? min($max, AutopilotProcessor::attempts((int) $t->id)) . ' of ' . $max . ' attempts used. It changes nothing without your PIN.'
                : 'Switch it on and it can check your hosting and reply here. It changes nothing without your PIN. Switching on accepts the <a href="' . self::e(self::termsUrl($s))
                    . '" target="_blank" rel="noopener">AI support terms</a>.') . '</div>'
            . '<form method="post" action="index.php?m=sahdevcloud&amp;page=autoresolve" style="margin:0">'
            . '<input type="hidden" name="token" value="' . self::e(AccountProposalsPage::token()) . '"><input type="hidden" name="sp_tid" value="' . self::e((string) $t->tid) . '">'
            . '<input type="hidden" name="sp_c" value="' . self::e((string) $t->c) . '"><input type="hidden" name="sp_on" value="' . ($on ? '0' : '1') . '">'
            . '<button type="submit" class="btn btn-default btn-sm">' . ($on ? 'Switch off' : 'Switch on') . '</button></form></div>';
    }

    /** The switch was pressed: where to send the client back to. */
    public static function clientPost(array $post): string
    {
        $q = ['tid' => (string) ($post['sp_tid'] ?? ''), 'c' => (string) ($post['sp_c'] ?? '')];
        $t = self::ticket($q);
        $note = AccountProposalsPage::tokenOk($post) ? self::byClient($t, AccountProposals::who(), ($post['sp_on'] ?? '') === '1') : 'no';

        return $t ? 'viewticket.php?' . http_build_query($q + ['sahdev_note' => $note]) : 'supporttickets.php';
    }

    /** By number and access code together, as WHMCS's own ticket address has them. */
    private static function ticket(array $q)
    {
        $tid = is_string($q['tid'] ?? null) ? $q['tid'] : '';
        $c = is_string($q['c'] ?? null) ? $q['c'] : '';

        return $tid === '' || $c === '' ? null : Capsule::table('tbltickets')->where('tid', $tid)->where('c', $c)->first(['id', 'tid', 'c', 'did', 'userid', 'status']);
    }

    public static function termsPage(): array
    {
        return ['pagetitle' => 'AI support terms', 'breadcrumb' => ['index.php?m=sahdevcloud&page=ai-terms' => 'AI support terms'], 'templatefile' => 'templates/account',
            'requirelogin' => false, 'vars' => ['sahdev_html' => self::termsHtml()]];
    }

    public static function termsHtml(): string
    {
        $n = self::e(self::name());
        $list = function (string $title, array $lines) { return '<h2 style="font-size:1.3em;margin:24px 0 8px">' . $title . '</h2><ul><li>' . implode('</li><li>', $lines) . '</li></ul>'; };

        return '<div style="max-width:72ch"><p>' . $n . ' is an AI engineer that can work on your support tickets and answer you in the AI assistant of this client area. It is software, not a person. '
            . 'It works on a ticket only after you switch it on there, and in the assistant only after you accept these terms there. One yes never counts for the other.</p>'
            . $list('What it can read', ['The messages and details of the ticket or chat, pictures you add, and earlier contact you had with our support.', 'Your services with us, for example domain, plan and dates.',
                'The files, settings, databases and logs of your hosting account, to find the cause. Your account page &ldquo;Hosting Access &amp; PIN&rdquo; can switch this off for all tickets and chats.'])
            . $list('What it can change', ['Nothing by itself. It writes in the ticket or chat what it wants to change.', 'It makes that change only after you approve it with your PIN, each time again. Accepting these terms is not an approval.',
                'It tells you whether a change can be undone and for how long. Some changes cannot be undone.'])
            . $list('What you should know', [$n . ' can be wrong or incomplete. Check important results, and ask our team when you are not sure.', 'Keep your own backup of your website and data.',
                'Never send your PIN by email. Write it only when you are logged in to this client area, and in the assistant only in the PIN box.', 'It cannot promise refunds, credits, discounts or a time by which something is done. Only our staff can.',
                'It refuses requests that break our rules, such as access to somebody else&rsquo;s account, and our senior staff are told.'])
            . $list('Your data', ['To write an answer, the text of the ticket or chat and what was found are processed by companies that provide AI models to us. Passwords that are recognised are hidden before that.',
                'We keep a record of what was checked, offered, approved and changed, and of when you switched ' . $n . ' on or off. Our privacy policy applies.'])
            . $list('How to stop it', ['Press &ldquo;Switch off&rdquo; in the ticket at any time. Offers that wait for your approval are then withdrawn.',
                'In the assistant, press &ldquo;Switch off&rdquo; under the message box. It then answers nothing and changes nothing until you accept again.',
                'Or ask for a person in the ticket or chat. After a few attempts without a solution, our team takes over by itself.'])
            . '<p style="margin-top:24px;opacity:.8">Version ' . self::TERMS_VERSION . '. Our general terms of service also apply.</p></div>';
    }

    // ------------------------------------------------------------------ the staff side

    public static function staffPanel(int $ticketId): string
    {
        $t = Capsule::table('tbltickets')->where('id', $ticketId)->first(['id', 'did', 'userid']);
        $row = $t ? self::last($ticketId) : null;
        $s = self::settings();
        if (!$t || (!$row && !self::offered($s, (int) $t->userid, (int) $t->did))) {
            return '';
        }
        $yes = self::accepted($ticketId);
        $on = $row && (int) $row->is_on === 1;
        $max = self::attemptsMax($s);
        $by = function ($r) { return self::e($r->by_type === 'client' ? 'the client (' . $r->by_name . ')' : $r->by_name) . ' on ' . self::e(date('j M Y H:i', strtotime((string) $r->created_at))); };
        $text = $row ? ($on ? 'Switched on by ' : 'Switched off by ') . $by($row) . '. ' : 'The client did not choose it. Autopilot writes drafts only. ';
        if ($yes) {
            $text .= 'Terms accepted: ' . self::e(strpos((string) $yes->terms, 'https://') === 0 ? (string) $yes->terms : 'version ' . $yes->terms) . '. ';
        }
        $text .= min($max, AutopilotProcessor::attempts($ticketId)) . ' of ' . $max . ' attempts used.';
        if ($on && !self::maySend($s, $ticketId)) {
            $text .= ' Replies are still drafts for staff, because Draft Mode is on or the choice is off.';
        }

        return '<div class="panel panel-default sahdev-auto-resolve" data-sdv-auto-resolve="' . $ticketId . '"><div class="panel-body" style="display:flex;gap:12px;align-items:center;flex-wrap:wrap">'
            . '<div style="flex:1 1 320px"><strong>Client lets ' . self::e(self::name()) . ' answer: ' . ($on ? 'on' : 'off') . '</strong><div>' . $text . '</div><div role="alert"></div></div>'
            . ($on || $yes ? '<button type="button" class="btn btn-default btn-sm" data-on="' . ($on ? '0' : '1') . '">' . ($on ? 'Switch off' : 'Switch on again') . '</button>' : '')
            . '</div></div>'
            . '<script>(function(){var p=document.querySelector("[data-sdv-auto-resolve]"),b=p&&p.querySelector("button");if(!b)return;b.onclick=function(){b.disabled=true;'
            . 'var d=new URLSearchParams({action:"auto_resolve_switch",ticket_id:p.getAttribute("data-sdv-auto-resolve"),on:b.getAttribute("data-on"),token:' . json_encode(generate_token('plain'), JSON_HEX_TAG) . '});'
            . 'fetch("addonmodules.php?module=sahdevcloud&sahdev_act=ajax_handler",{method:"POST",credentials:"same-origin",body:d}).then(function(r){return r.json()}).then(function(r){'
            . 'if(r.status==="success"){location.reload();return}throw new Error(r.message)}).catch(function(e){b.disabled=false;p.querySelector("[role=alert]").textContent=e.message||"This could not be changed."})}})();</script>';
    }

    // ------------------------------------------------------------------

    private static function attemptsMax(array $s): int
    {
        return max(1, min(10, (int) ($s['autopilot_max_replies'] ?? AutopilotProcessor::ATTEMPTS)));
    }

    /** @return int[] */
    private static function ids($csv): array
    {
        return array_values(array_filter(array_map('intval', explode(',', (string) $csv))));
    }

    private static function e(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
    }
}
