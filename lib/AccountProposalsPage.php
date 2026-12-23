<?php
namespace SahdevCloud\Lib;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

use WHMCS\Database\Capsule;

require_once __DIR__ . '/AccountProposals.php';
require_once __DIR__ . '/ClientAccess.php';
require_once __DIR__ . '/ChangeHistory.php';

/**
 * The customer's pages in the WHMCS client area (login required):
 *   index.php?m=sahdevcloud&page=access         Hosting Access & PIN (Support menu): the user's PIN, who may approve,
 *                                               and the consent to Sahdev's AI (6.9.41), and the history of every change
 *                                               (6.10.39; &id=N shows one change first: the link in a ticket reply)
 *   index.php?m=sahdevcloud&page=approve&id=N   one offered change: what changes, undo or not, approve with the PIN
 *   index.php?m=sahdevcloud&page=changes        the same history alone, Undo and Redo need the PIN (older replies link here)
 * What a client may see of a change is decided in ChangeHistory::forClient(), never here.
 * Forms post sp_op (never "action", which WHMCS and Sahdev's AJAX routing use) with the client-area CSRF token.
 * The surfaces, buttons and inputs are the theme's own (card and panel classes side by side, for Bootstrap 4 and 3), so
 * the pages look like the host's site. wrap() adds the layout and tints that work on a light and on a dark page.
 */
final class AccountProposalsPage
{
    /** Test seam: the CSRF token; null uses WHMCS's. */
    public static $token = null;

    const TITLES = ['access' => 'Hosting Access & PIN', 'approve' => 'Approve a change', 'changes' => 'Changes to your hosting'];

    public static function clientarea(string $page, string $modulelink): array
    {
        AccountTransaction::ensureSchema();
        AccountProposals::ensureSchema();
        ClientAccess::ensureSchema();
        $page = isset(self::TITLES[$page]) ? $page : 'access';
        $html = self::render($page, $_POST, ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST', (int) ($_GET['id'] ?? 0), (int) ($_GET['p'] ?? 1));
        $crumbs = ['index.php?m=sahdevcloud&page=access' => self::TITLES['access']];
        if ($page !== 'access') {
            $crumbs[$modulelink . '&page=' . $page] = self::TITLES[$page];
        }

        return [
            'pagetitle' => self::TITLES[$page],
            'breadcrumb' => $crumbs,
            'templatefile' => 'templates/account',
            'requirelogin' => true,
            'forcessl' => true,
            'vars' => ['sahdev_html' => $html],
        ];
    }

    public static function render(string $page, array $post, bool $isPost, int $id, int $p = 1): string
    {
        $who = AccountProposals::who();
        if (!$who) {
            return self::wrap('<div class="alert alert-info">Please log in to your client area.</div>');
        }
        $flash = '';
        $good = $beside = false;
        if ($isPost) {
            if (!self::tokenOk($post)) {
                return self::wrap('<div class="alert alert-danger">This form has expired. Please open the page again.</div>');
            }
            $op = (string) ($post['sp_op'] ?? '');
            $r = ['ok' => false, 'message' => 'Unknown request.'];
            if ($op === 'approve') {
                $r = AccountProposals::approve($who, preg_replace('/\D/', '', (string) ($post['sp_pin'] ?? '')), 'page', $id);
                $beside = !$r['ok']; // said where the PIN is typed
            } elseif ($op === 'decline') {
                $r = AccountProposals::decline($id, $who);
            } elseif ($op === 'undo' || $op === 'redo') {
                $change = (int) ($post['sp_op_id'] ?? 0);
                $r = $op === 'undo' ? AccountProposals::askUndo($change, $who) : AccountProposals::askRedo($change, $who);
                if ($r['ok']) {
                    $page = 'approve';
                    $id = (int) $r['id'];
                    $r['message'] = 'Type your PIN to ' . ($op === 'undo' ? 'undo the change.' : 'make the change again.');
                }
            } elseif ($op === 'code_send') {
                $r = ClientAccess::sendCode($who);
            } elseif ($op === 'code_check') {
                $r = ClientAccess::verify($who, (string) ($post['sp_code'] ?? ''));
            } elseif ($op === 'lock') {
                ClientAccess::close($who);
                $r = ['ok' => true, 'message' => 'Locked. A code is needed again to see your PIN' . (ClientAccess::mode($who) === 'always' ? ' settings.' : '.')];
            } elseif ($op === 'pin_reset') {
                $r = ClientAccess::isOpen($who) ? ['ok' => ClientAccess::reset($who) !== '', 'message' => 'You have a new PIN. The old one no longer works.']
                    : ['ok' => false, 'message' => 'Enter a code first.'];
            } elseif ($op === 'mode') {
                $r = ClientAccess::setMode($who, (string) ($post['sp_mode'] ?? 'code'));
            } elseif ($op === 'acl') {
                $r = self::saveAcl($who, $post);
            } elseif ($op === 'ai') {
                $r = ClientAccess::setAi($who, !empty($post['sp_ai']));
            }
            $flash = (string) $r['message'];
            $good = !empty($r['ok']);
        }
        $said = $flash !== '' ? '<div class="alert alert-' . ($good ? 'success' : 'warning') . '" role="' . ($good ? 'status' : 'alert') . '">' . self::e($flash) . '</div>' : '';
        $out = $beside ? '' : $said;
        if ($page === 'approve') {
            $out .= self::approvePage($who, $id, $beside ? $said : '');
        } elseif ($page === 'changes') {
            $out .= self::offers($who) . self::history($who, 'changes', $id, $p) . '<p><a href="' . self::e(self::url('access')) . '">Hosting Access &amp; PIN</a></p>';
        } else {
            $out .= self::accessPage($who, $id, $p);
        }

        return self::wrap($out);
    }

    // ---------------------------------------------------------------- Hosting Access & PIN

    private static function accessPage(array $who, int $id, int $p): string
    {
        $history = self::history($who, 'access', $id, $p);
        $lead = '<p class="sahdev-lead">Our support can fix things on your hosting for you. Nothing changes until you approve it with your PIN, and every change is listed here.</p>';
        if (!empty($who['masquerade'])) {
            return $lead . '<div class="alert alert-info">You are logged in as this client from the admin area. Only the customer can see their PIN, approve, undo and change these settings.</div>' . $history;
        }
        $open = ClientAccess::isOpen($who);
        $side = self::card('Your PIN', self::pinCard($who, $open));
        if (!empty($who['owner'])) {
            $side .= self::card('', self::aclCard($who, $open) . self::aiCard($who, $open), 'sahdev-settings');
        }
        // A link from a reply names one change: on a phone the history then comes before the PIN too.
        $first = $id > 0 || $p > 1;

        return ($first ? '' : $lead) . self::offers($who) . '<div class="sahdev-cols' . ($first ? '' : ' is-side-first') . '">'
            . ($first ? '<div class="sahdev-main">' . $history . '</div><div class="sahdev-side">' . $side . '</div>' : '<div class="sahdev-side">' . $side . '</div><div class="sahdev-main">' . $history . '</div>') . '</div>';
    }

    /** The changes that wait for this client's approval; nothing when there is none. */
    private static function offers(array $who): string
    {
        $list = '';
        foreach (AccountProposals::ofClient((int) $who['client_id']) as $o) {
            if ($o->status === 'offered' && (int) $o->expires_at > AccountProposals::now()) {
                $list .= '<li><div><strong>' . self::e((string) $o->label) . '</strong><span>' . self::e((string) $o->domain) . ', offer ends in ' . ChangeHistory::left((int) $o->expires_at) . '</span></div>'
                    . '<a class="btn btn-primary" href="' . self::e(self::url('approve', (int) $o->id)) . '">Look and decide</a></li>';
            }
        }

        return $list === '' ? '' : self::card('Waiting for your approval', '<ul class="sahdev-offers">' . $list . '</ul>', 'sahdev-waits');
    }

    private static function pinCard(array $who, bool $open): string
    {
        if (!ClientAccess::eligible($who)) {
            return '<p>The owner of this account has not allowed you to approve changes. They can allow it on this page.</p>';
        }
        ClientAccess::pin($who); // made the first time its user opens this page
        $h = '';
        if (ClientAccess::mayShow($who)) {
            $pin = ClientAccess::pin($who);
            $h .= '<p class="sahdev-pin" aria-label="Your PIN">' . self::e(implode(' ', str_split($pin))) . '</p>'
                . '<p>Type it on the approval page or in the chat, or answer a ticket from your client area with <code>YES, PIN: ' . self::e($pin) . '</code>.</p>'
                . '<p>Never send it by email. Nobody from our team asks you for it anywhere else.</p>';
        } else {
            $h .= '<p class="sahdev-pin sahdev-pin-hidden" aria-label="PIN hidden">&bull; &bull; &bull; &bull; &bull; &bull;</p>';
        }
        if (!$open) {
            $other = empty($who['owner']);
            $h .= '<p>' . (ClientAccess::mayShow($who) ? 'To change your PIN or its settings' : 'To see your PIN') . ', ask for a one-time code. '
                . ($other ? 'It goes to the account owner\'s email; ask them for it.' : 'We email it to the address of your account.') . '</p>'
                . '<ol class="sahdev-steps"><li>' . self::form(self::url('access'), 'code_send', '<button type="submit" class="btn sahdev-quiet">Email me a code</button>') . '</li>'
                . '<li>' . self::form(self::url('access'), 'code_check', '<label for="sp_code">Type the 6 digits of the code</label><div class="sahdev-row"><input id="sp_code" name="sp_code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9 ]{6,11}" maxlength="11" required class="form-control sahdev-code"> '
                    . '<button type="submit" class="btn btn-primary">Open</button></div>') . '</li></ol>';

            return $h;
        }
        $mode = ClientAccess::mode($who);
        $radio = static function (string $value, string $label) use ($mode) {
            return '<label class="sahdev-check"><input type="radio" name="sp_mode" value="' . $value . '"' . ($mode === $value ? ' checked' : '') . '> <span>' . $label . '</span></label>';
        };
        $h .= self::form(self::url('access'), 'mode', '<fieldset><legend class="sahdev-legend">Showing your PIN on this page</legend>'
            . $radio('code', 'Ask for a code every time (safest)')
            . $radio('always', 'Show it without a code (anyone who can log in to your client area sees it)')
            . '</fieldset><button type="submit" class="btn sahdev-quiet">Save</button>');
        $h .= '<div class="sahdev-row">' . self::form(self::url('access'), 'pin_reset', '<button type="submit" class="btn sahdev-quiet">Give me a new PIN</button>')
            . self::form(self::url('access'), 'lock', '<button type="submit" class="btn btn-link">Lock this page</button>') . '</div>'
            . '<p class="sahdev-small">This page stays open for ' . (int) (ClientAccess::OPEN_SECONDS / 60) . ' minutes after a code.</p>';

        return $h;
    }

    /** A setting that shows its value while it is closed. */
    private static function setting(string $title, string $value, string $body, bool $open): string
    {
        return '<details class="sahdev-set"' . ($open ? ' open' : '') . '><summary><strong>' . $title . '</strong><span>' . $value . '</span></summary>' . $body
            . ($open ? '' : '<p class="sahdev-small">To change this, open the page with a code first (under Your PIN).</p>') . '</details>';
    }

    private static function aclCard(array $who, bool $open): string
    {
        $rows = '';
        $n = 0;
        foreach (self::users((int) $who['client_id']) as $u) {
            $acl = Capsule::table(AccountProposals::ACL)->where('client_id', (int) $who['client_id'])->where('user_id', (int) $u->id)->first();
            $n += $acl && $acl->can_approve ? 1 : 0;
            $box = static function (string $what, $on, string $label) use ($u, $open) {
                return '<label class="sahdev-check"><input type="checkbox" name="sp_acl[' . (int) $u->id . '][' . $what . ']" value="1"' . ($on ? ' checked' : '') . ($open ? '' : ' disabled') . '> <span>' . $label . '</span></label>';
            };
            $rows .= '<li><p>' . self::e(trim($u->first_name . ' ' . $u->last_name) . ' (' . $u->email . ')') . '</p>' . $box('approve', $acl && $acl->can_approve, 'May approve changes')
                . $box('undo', $acl && $acl->can_undo, 'May undo changes') . '</li>';
        }
        $h = '<p>You, the account owner, always may. Another user of this account may only when you tick them here; each gets their own PIN, and the history shows who approved.</p>'
            . ($rows === '' ? '<p>This account has no other users. You can invite users under your account\'s user management.</p>' : '<ul class="sahdev-users">' . $rows . '</ul>');
        if ($open && $rows !== '') {
            $h = self::form(self::url('access'), 'acl', $h . '<button type="submit" class="btn sahdev-quiet">Save</button>');
        }

        return self::setting('Who may approve changes', $n ? 'You and ' . $n . ' more' : 'Only you', $h, $open);
    }

    private static function aiCard(array $who, bool $open): string
    {
        $on = ClientAccess::aiAllowed((int) $who['client_id']);
        $h = '<p>When you write to us, our support AI can check your hosting (for example its error log and PHP settings) to find the cause faster. '
            . 'It only looks; any change still needs your PIN.</p>'
            . '<label class="sahdev-check"><input type="checkbox" name="sp_ai" value="1"' . ($on ? ' checked' : '') . ($open ? '' : ' disabled') . '> <span>Let our support AI check my hosting for my tickets and chats</span></label>';

        return self::setting('Our support AI', $on ? 'May look' : 'May not look', $open ? self::form(self::url('access'), 'ai', $h . '<button type="submit" class="btn sahdev-quiet">Save</button>') : $h, $open);
    }

    // ---------------------------------------------------------------- approve one change

    /** $said: the answer to a PIN that was not accepted; it stands where the PIN is typed. */
    private static function approvePage(array $who, int $id, string $said = ''): string
    {
        $row = AccountProposals::find($id, $who);
        if (!$row) {
            return self::card('', '<p>There is no such change for this account. <a href="' . self::e(self::url('changes')) . '">See all changes</a></p>');
        }
        $url = self::url('approve', (int) $row->id);
        $o = ChangeHistory::forOffer($row, $who);
        $open = $o['tone'] === 'wait' && $row->status === 'offered';
        $broken = $open && ChangeSteps::broken($o['steps']);
        $why = $open ? AccountProposals::blocked($row, $who) : '';
        $form = $open && $why === '' && !$broken;

        $main = '<div class="sahdev-hero"><p class="sahdev-now is-' . $o['tone'] . '">' . self::icon($o['tone']) . '<strong>' . self::e($o['state']) . '</strong></p><h2>' . self::e((string) $row->label) . '</h2>'
            . '<p class="sahdev-meta"><strong>' . self::e((string) $row->domain) . '</strong>' . ($o['ticket'] ? '<a href="' . self::e($o['ticket']['url']) . '">Ticket #' . self::e($o['ticket']['tid']) . '</a>' : '') . '</p>'
            . '<p' . ($o['tone'] === 'run' ? ' role="status"' : '') . '>' . self::e($o['text']) . '</p>' . ($form ? '<p class="sahdev-jump"><a class="btn btn-primary" href="#approve">Go to your PIN</a></p>' : '') . '</div>';
        // "Why" is the text of our own reply: open while the client decides, folded once it is history.
        if ($o['why'] !== '') {
            $main .= $open ? '<section><h3>What we found</h3><div class="sahdev-said">' . self::words($o['why']) . '</div></section>'
                : '<details class="sahdev-more"><summary>What we found before the change</summary><div class="sahdev-said">' . self::words($o['why']) . '</div></details>';
        }
        $steps = ChangeSteps::html($o['steps']);
        if ($steps !== '') {
            $main .= '<section><h3>' . ($row->fix === 'undo' ? 'The change that is taken back' : ($open ? 'What will change' : ($o['entry'] || $o['tone'] === 'run' ? 'The change' : 'What was offered'))) . '</h3>' . $steps . '</section>';
        }
        if ($o['entry'] && $o['entry']['after'] !== '' && !$open) {
            $main .= '<section><h3>What we checked after the change</h3><div class="sahdev-said">' . self::words($o['entry']['after']) . '</div></section>';
        }
        if ($open) {
            $main .= '<section><h3>After you approve</h3><ul class="sahdev-next">';
            foreach (self::next($row, count($o['steps'])) as $line) {
                $main .= '<li>' . $line . '</li>';
            }
            $main .= '</ul></section>';
        }

        if ($form) {
            $side = '<h3>Your decision</h3>' . $said . self::form($url . '#approve', 'approve', '<label for="sp_pin">Type your PIN of 6 digits</label><input id="sp_pin" name="sp_pin" inputmode="numeric" autocomplete="off" pattern="[0-9 ]{6,11}" maxlength="11" required class="form-control sahdev-code is-big">'
                . '<button type="submit" class="btn btn-primary">' . ($row->fix === 'undo' ? 'Undo the change' : 'Approve the change') . '</button>')
                . '<p class="sahdev-small"><a href="' . self::e(self::url('access')) . '" target="_blank" rel="noopener">Where is my PIN?</a> It opens in a new tab.</p>'
                . self::form($url . '#approve', 'decline', '<button type="submit" class="btn sahdev-quiet">' . ($row->fix === 'undo' ? 'Keep the change' : 'No, do not change it') . '</button>')
                . '<p class="sahdev-small">The offer ends in ' . ChangeHistory::left((int) $row->expires_at) . ' (' . self::time((int) $row->expires_at) . ' UTC).</p>';
        } elseif ($open) {
            $side = '<h3>Your decision</h3>' . $said . '<p>' . self::e($broken ? 'This offer is not complete, so it cannot be approved. ' . ($o['ticket'] ? 'Please tell us in your ticket.' : 'Please tell us in a ticket.') : $why) . '</p>';
        } else {
            $side = '<h3>What happened</h3>' . $said . '<ol class="sahdev-trail">' . self::trail($row, $o) . '</ol>' . self::entryLinks($o['entry'], $who);
        }
        if ($o['tone'] === 'run') {
            $side .= '<meta http-equiv="refresh" content="10;url=' . self::e($url) . '">';
        }

        return '<div class="sahdev-cols"><div class="sahdev-main">' . self::card('', $main) . '</div><div class="sahdev-side" id="approve">' . self::card('', $side, 'sahdev-decide') . '</div></div>'
            // A newer offer may have taken the place of this one.
            . ($open || $o['tone'] !== 'off' ? '' : self::offers($who))
            . '<p><a href="' . self::e(self::url('access')) . '">All changes to your hosting</a></p>';
    }

    /** What follows an approval, one line for each thing the client can count on. */
    private static function next($row, int $steps): array
    {
        $hours = AccountTransaction::UNDO_HOURS;
        $told = (int) $row->ticket_id > 0 ? 'We tell you the result in your ticket.' : 'You see the result on this page.';
        $start = AccountProposals::level((string) $row->fix) === 'pin_staff' ? 'A member of our support team starts it.' : 'It starts at once and takes a few minutes at most.';
        if ($row->fix === 'undo') {
            return [$start, 'We check first that nobody changed it since. Then this puts back the saved copy from before the change.', $told];
        }
        if ($row->fix === 'redo') {
            return [$start, 'This makes the change that you undid once more.', 'You can undo it again for ' . $hours . ' hours.', $told];
        }
        if ($row->fix === 'mcp') {
            return array_merge([$start], $steps > 1 ? ['The steps are made in this order. If one does not work, the ones after it are not made.'] : [],
                ['We check the result. ' . $told, 'Most changes can be undone for ' . $hours . ' hours. If this one can, your history shows an Undo button.']);
        }

        return $row->one_way ? [$start, 'We check how the site answers before and after.', '<strong>This cannot be undone.</strong>', $told]
            : [$start, 'We check how the site answers before and after. If it answers worse, we undo the change at once.', 'You can undo it for ' . $hours . ' hours. After that the saved copy is deleted.', $told];
    }

    /** The way of one offer until now. */
    private static function trail($row, array $o): string
    {
        $li = static function (string $tone, string $what, int $at) { return '<li class="is-' . $tone . '"><strong>' . self::e($what) . '</strong>' . ($at > 0 ? '<span>' . self::time($at) . ' UTC</span>' : '') . '</li>'; };
        $h = $li('ok', in_array($row->fix, ['undo', 'redo'], true) ? 'You asked for it' : 'We offered it', (int) $row->created_at);
        if ((int) $row->approved_at > 0) {
            $h .= $li('ok', 'Approved by ' . $row->approved_by, (int) $row->approved_at);
        }

        return $o['state'] === 'Approved' ? $h . $li('wait', 'Our support team starts it', 0) : $h . $li($o['tone'], $o['state'], $o['tone'] === 'run' ? 0 : (int) ($row->status === 'offered' ? $row->expires_at : $row->touched_at));
    }

    private static function entryLinks(?array $c, array $who): string
    {
        return $c ? self::back($c, self::rights($who)) . '<p><a href="' . self::e(self::url('access', $c['id']) . '#change-' . $c['id']) . '">See it in your history</a></p>' : '';
    }

    // ---------------------------------------------------------------- changes made

    private static function rights(array $who): array
    {
        $on = in_array(AccountProposals::level('undo'), ['pin', 'pin_staff'], true);

        return ['undo' => $on && AccountProposals::may($who, 'undo'), 'redo' => $on && AccountProposals::may($who, 'approve')];
    }

    /** Every change on this client's services, newest first; $id opens the list on that change. */
    private static function history(array $who, string $page, int $id, int $p): string
    {
        $list = ChangeHistory::forClient($who, $p, $id);
        if (!empty($list['failed'])) {
            return self::card('History of changes', '<p>The history could not be loaded just now. Please try again in a minute.</p>');
        }
        $may = self::rights($who);
        $h = $day = '';
        $found = false;
        foreach ($list['entries'] as $c) {
            $found = $found || $c['id'] === $id;
            $on = gmdate('j F Y', $c['at']);
            $h .= ($on !== $day ? ($day !== '' ? '</div>' : '') . '<h3 class="sahdev-day">' . $on . '</h3><div class="sahdev-line">' : '') . self::change($c, $c['id'] === $id, $may);
            $day = $on;
        }
        if ($h === '') {
            return self::card('History of changes', '<p>No change has been made on your hosting yet. When we fix something for you, you see here what was changed, and you can undo it.</p>');
        }
        $h = ($id > 0 && !$found ? '<div class="alert alert-info">The change you are looking for is not in the history of this account.</div>' : '') . $h . '</div>';
        if ($list['pages'] > 1) {
            $go = static function (int $n, string $text) use ($page) {
                return '<a class="btn sahdev-quiet btn-sm" href="' . self::e(self::url($page) . '&p=' . $n) . '">' . $text . '</a>';
            };
            $h .= '<div class="sahdev-row">' . ($list['page'] > 1 ? $go($list['page'] - 1, 'Newer') : '') . '<span>Page ' . $list['page'] . ' of ' . $list['pages'] . '</span>'
                . ($list['page'] < $list['pages'] ? $go($list['page'] + 1, 'Older') : '') . '</div>';
        }

        return self::card('History of changes', '<p>Newest first, times in UTC. You can undo a change for ' . AccountTransaction::UNDO_HOURS . ' hours; it stays in this list after that.</p>' . $h);
    }

    /** One change, from the fields ChangeHistory::forClient() allows a client to see. */
    private static function change(array $c, bool $here, array $may): string
    {
        $more = $c['steps'] ? '<h5>What was changed</h5>' . ChangeSteps::html($c['steps']) : '';
        foreach (['why' => 'What we found and told you before the change', 'after' => 'What we checked and told you after the change'] as $k => $title) {
            $more .= $c[$k] !== '' ? '<h5>' . $title . '</h5><div class="sahdev-said">' . self::words($c[$k]) . '</div>' : '';
        }
        $more .= '<h5>What happened, step by step</h5><ul>';
        foreach ($c['events'] as $ev) {
            $more .= '<li>' . ($ev['at'] > 0 ? self::time($ev['at']) . ': ' : '') . self::e($ev['what']) . '</li>';
        }

        return '<article class="sahdev-change is-' . $c['tone'] . ($here ? ' is-here' : '') . '" id="change-' . $c['id'] . '"><div class="sahdev-change-head"><h4>' . self::e($c['label']) . '</h4>'
            . '<span class="sahdev-state is-' . $c['tone'] . '">' . self::e($c['state']) . '</span></div>'
            . '<p class="sahdev-meta"><strong>' . self::e($c['domain']) . '</strong><span>' . gmdate('H:i', $c['at']) . '</span>' . ($c['by'] !== '' ? '<span>Approved by ' . self::e($c['by']) . '</span>' : '')
            . ($c['ticket'] ? '<a href="' . self::e($c['ticket']['url']) . '">Ticket #' . self::e($c['ticket']['tid']) . '</a>' : '') . '</p>'
            // "Done" says it already.
            . ($c['tone'] !== 'ok' || $c['redo_of'] ? '<p>' . self::e($c['result']) . ($c['redo_of'] ? ' ' . self::toChange($c['redo_of'], 'See the first time') . '.' : '') . '</p>' : '')
            . self::back($c, $may) . '<details' . ($here ? ' open' : '') . '><summary>Details</summary>' . $more . '</ul></details></article>';
    }

    /** Undo, Redo, or why there is neither. */
    private static function back(array $c, array $may): string
    {
        $button = static function (string $op, string $text) use ($c) {
            return self::form(self::url('access', $c['id']), $op, '<input type="hidden" name="sp_op_id" value="' . $c['id'] . '"><button type="submit" class="btn sahdev-quiet btn-sm">' . $text . '</button>');
        };
        $left = ChangeHistory::left($c['until']) . ' left (until ' . self::time($c['until']) . ')';
        if ($c['can_undo']) {
            $h = $may['undo'] ? $button('undo', 'Undo') . '<span>' . $left . '</span>' : '<span>Can be undone: ' . $left . '</span>';
        } elseif ($c['can_redo']) {
            $h = $may['redo'] ? $button('redo', 'Redo') . '<span>' . $left . '</span>' : '<span>Can be made again: ' . $left . '</span>';
        } elseif ($c['redone_as']) {
            $h = '<span>' . self::toChange($c['redone_as'], 'See when it was made again') . '</span>';
        } elseif ($c['ask_staff']) {
            $h = '<span>To undo this, please ask us in a ticket: ' . $left . '</span>';
        } else {
            $h = $c['over'] ? '<span>Can no longer be undone.</span>' : ($c['final'] ? '<span>This kind of change cannot be undone.</span>' : '');
        }

        return $h === '' ? '' : '<div class="sahdev-row">' . $h . '</div>';
    }

    private static function toChange(int $id, string $text): string
    {
        return '<a href="' . self::e(self::url('access', $id) . '#change-' . $id) . '">' . $text . '</a>';
    }

    private static function time(int $at): string
    {
        return gmdate('j M Y H:i', $at);
    }

    /** The words of a ticket reply: escaped first, then only bold, code and line breaks. */
    private static function words(string $s): string
    {
        return nl2br(preg_replace(['/^#{1,6} (.+)$/m', '/\*\*([^*\n]+)\*\*/', '/`([^`\n]+)`/'], ['<strong>$1</strong>', '<strong>$1</strong>', '<code>$1</code>'], self::e(trim($s))));
    }

    private static function saveAcl(array $who, array $post): array
    {
        if (empty($who['owner']) || !empty($who['masquerade'])) {
            return ['ok' => false, 'message' => 'Only the owner of the account can change this.'];
        }
        if (!ClientAccess::isOpen($who)) {
            return ['ok' => false, 'message' => 'Enter a code first.'];
        }
        $acl = (array) ($post['sp_acl'] ?? []);
        foreach (self::users((int) $who['client_id']) as $u) {
            $mine = (array) ($acl[(int) $u->id] ?? []);
            Capsule::table(AccountProposals::ACL)->updateOrInsert(['client_id' => (int) $who['client_id'], 'user_id' => (int) $u->id],
                ['can_approve' => !empty($mine['approve']) ? 1 : 0, 'can_undo' => !empty($mine['undo']) ? 1 : 0]);
        }
        ClientAccess::prune((int) $who['client_id']);

        return ['ok' => true, 'message' => 'Saved. Users you switched off no longer have a PIN.'];
    }

    /** The other users of this client account (not the owner). */
    private static function users(int $clientId): array
    {
        $out = [];
        foreach (Capsule::table('tblusers_clients as uc')->leftJoin('tblusers as u', 'uc.auth_user_id', '=', 'u.id')
            ->where('uc.client_id', $clientId)->where('uc.owner', 0)->limit(50)->get(['u.id as id', 'u.first_name as first_name', 'u.last_name as last_name', 'u.email as email']) as $u) {
            if ((int) $u->id > 0) {
                $out[] = $u;
            }
        }

        return $out;
    }

    // ---------------------------------------------------------------- markup

    /** Drawn in the colour of its text, so it fits a light and a dark page. */
    private static function icon(string $tone): string
    {
        $path = ['ok' => 'M7 12.5l3.2 3.2L17 9', 'bad' => 'M8.5 8.5l7 7m0-7l-7 7', 'off' => 'M8 12h8'][$tone] ?? 'M12 7v5l3.2 2';

        return '<svg class="sahdev-icon" viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><path d="' . $path . '"/></svg>';
    }

    private static function wrap(string $inner): string
    {
        $line = 'rgba(128,128,128,.35)';
        $css = '@{container-type:inline-size}@.sahdev-card{margin:0 0 20px}@.sahdev-card>.card-body{padding:24px}@h2{font-size:1.4em;font-weight:600;line-height:1.35;margin:0 0 12px;overflow-wrap:anywhere;text-wrap:balance}@h3{font-size:1.1em;font-weight:600;line-height:1.4;margin:0 0 8px}'
            . '@p{margin:0 0 10px}@form{margin:0 0 12px}@.alert{color:inherit}@a:not(.btn){text-decoration:underline}@.sahdev-lead{max-width:70ch;margin-bottom:20px}@.sahdev-small{font-size:.93em}@.sahdev-row{display:flex;flex-wrap:wrap;gap:8px 12px;align-items:center}@.sahdev-row form{margin:0}@a:focus-visible,@summary:focus-visible,@.cs-text:focus-visible{outline:2px solid currentColor;outline-offset:2px}'
            . '@.sahdev-code{display:inline-block;width:9em;max-width:100%;font-variant-numeric:tabular-nums}@.sahdev-check{display:flex;gap:10px;align-items:flex-start;font-weight:normal;margin:0;padding:6px 0;cursor:pointer}@.sahdev-check input{flex:none;position:static;width:18px;height:18px;margin:2px 0 0}'
            . '@.sahdev-legend{font-size:1em;font-weight:600;border:0;margin:0 0 4px}@fieldset{border:0;padding:0;margin:0 0 10px;min-width:0}'
            . '@.sahdev-pin{font-size:1.9em;line-height:1.3;font-weight:600;white-space:nowrap;font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace}@.sahdev-pin-hidden{opacity:.6}'
            . '@.sahdev-steps{margin:0;padding-left:20px}@.sahdev-steps li{padding-left:4px;margin-bottom:12px}@.sahdev-steps label{display:block;margin:0 0 6px;font-weight:normal}'
            // Lagom paints its secondary button as strong as the main one; "No" and "Undo" stand back.
            . '@.btn.sahdev-quiet,@.btn.sahdev-quiet:focus{color:inherit;background:transparent;border:1px solid rgba(128,128,128,.65);box-shadow:none}@.btn.sahdev-quiet:hover{color:inherit;background:rgba(128,128,128,.16);border-color:currentColor}'
            // Waiting offers.
            . '@.sahdev-offers,@.sahdev-users,@.sahdev-trail{list-style:none;margin:0;padding:0}@.sahdev-offers li{display:flex;flex-wrap:wrap;gap:12px 20px;align-items:center;padding:14px 0;border-top:1px solid ' . $line . '}@.sahdev-offers li:last-child{padding-bottom:0}'
            . '@.sahdev-offers div{flex:1 1 260px;min-width:0;overflow-wrap:anywhere}@.sahdev-offers div span{display:block}@.sahdev-waits{background-image:linear-gradient(rgba(210,140,0,.12),rgba(210,140,0,.12))}'
            // Settings that show their value while closed.
            . '@.sahdev-set+.sahdev-set{border-top:1px solid ' . $line . ';margin-top:14px;padding-top:14px}@summary{display:list-item;cursor:pointer;padding:4px 0}@.sahdev-set summary{display:flex;flex-wrap:wrap;justify-content:space-between;gap:2px 12px;list-style:none}@.sahdev-set summary::-webkit-details-marker{display:none}'
            . '@.sahdev-set summary span:after{content:"";display:inline-block;width:7px;height:7px;margin:0 3px 3px 10px;border:solid currentColor;border-width:0 2px 2px 0;transform:rotate(45deg)}@.sahdev-set[open] summary{margin-bottom:8px}@.sahdev-set[open] summary span:after{transform:rotate(225deg);margin-bottom:-1px}'
            . '@.sahdev-users li{padding:10px 0;border-top:1px solid ' . $line . '}@.sahdev-users p{margin:0 0 2px;font-weight:600;overflow-wrap:anywhere}'
            // One offer.
            . '@section{margin-top:26px}@.sahdev-more{margin-top:20px}@.sahdev-meta{display:flex;flex-wrap:wrap;gap:2px 16px}@.sahdev-now{display:flex;gap:8px;align-items:center;width:fit-content;max-width:100%;border-radius:20px;padding:5px 14px 5px 7px;color:#fff;background:#57606a}@.sahdev-now.is-ok{background:#1a7f37}@.sahdev-now.is-wait{background:#8a5a00}@.sahdev-now.is-run{background:#0a5fc2}@.sahdev-now.is-bad{background:#b42318}'
            . '@.sahdev-icon{flex:none}@.is-run .sahdev-icon path{transform-origin:12px 12px;animation:sahdev-turn 2s linear infinite}@keyframes sahdev-turn{to{transform:rotate(360deg)}}'
            . '@.sahdev-next{margin:0;padding-left:20px}@.sahdev-next li{margin-bottom:6px}@.sahdev-said{overflow-wrap:anywhere;max-width:75ch}@code{color:inherit;background:rgba(128,128,128,.16);border:0;border-radius:4px;padding:1px 5px}@#approve{scroll-margin-top:90px}@.sahdev-decide form>label{display:block;margin:0 0 6px}'
            . '@.sahdev-code.is-big{display:block;width:100%;height:54px;font-size:1.6em;letter-spacing:.22em;text-align:center;margin:0 0 10px}@.sahdev-decide form .btn:not(.btn-sm){display:block;width:100%;white-space:normal}'
            . '@.sahdev-trail{margin:0 0 14px}@.sahdev-trail li{position:relative;padding:0 0 16px 24px;overflow-wrap:anywhere}@.sahdev-trail li span{display:block}@.sahdev-trail li:last-child{padding-bottom:0}'
            // The dots and the line of the history and of one offer's way.
            . '@.sahdev-trail li:before,@.sahdev-change:before{content:"";position:absolute;left:0;top:.35em;width:12px;height:12px;border-radius:50%;background:#8b949e}@.sahdev-trail li:not(:last-child):after{content:"";position:absolute;left:5px;top:1.6em;bottom:0;width:2px;background:' . $line . '}'
            . '@.sahdev-trail .is-ok:before,@.sahdev-change.is-ok:before{background:#2da44e}@.sahdev-trail .is-wait:before,@.sahdev-change.is-wait:before{background:#c98500}@.sahdev-trail .is-run:before{background:#2f7de1}@.sahdev-trail .is-bad:before,@.sahdev-change.is-bad:before{background:#e5534b}'
            . '@.sahdev-day{margin:24px 0 12px;font-size:1em}@.sahdev-line{position:relative}@.sahdev-line:before{content:"";position:absolute;left:5px;top:8px;bottom:0;width:2px;background:' . $line . '}'
            . '@.sahdev-change{position:relative;padding:0 0 22px 28px;scroll-margin-top:90px}@.sahdev-change p{margin:4px 0}@.sahdev-change .sahdev-row{margin:8px 0}@.sahdev-change-head{display:flex;gap:4px 12px;align-items:flex-start;justify-content:space-between}'
            . '@.sahdev-change.is-here{background:rgba(47,125,225,.12);border-radius:8px;padding:14px 16px 14px 28px;margin:0 0 18px}@.sahdev-change.is-here:before{top:calc(14px + .35em)}'
            . '@h4{font-size:1.05em;font-weight:600;line-height:1.4;margin:0;overflow-wrap:anywhere}@h5{font-size:1em;font-weight:600;margin:16px 0 6px}@.sahdev-change ul{margin:0;padding-left:20px}'
            . '@.sahdev-state{flex:none;border-radius:4px;padding:2px 8px;font-size:.85em;font-weight:600;color:#fff;background:#57606a}@.sahdev-state.is-ok{background:#1a7f37}@.sahdev-state.is-wait{background:#8a5a00}@.sahdev-state.is-bad{background:#b42318}'
            // Two columns where the page itself has room, whatever the theme puts beside it.
            . '@container (min-width:760px){@.sahdev-cols{display:grid;grid-template-columns:minmax(0,1fr) 310px;gap:20px;align-items:start}@.is-side-first>.sahdev-main{grid-column:1;grid-row:1}@.is-side-first>.sahdev-side{grid-column:2;grid-row:1}@.sahdev-jump{display:none}}'
            . '@container (max-width:520px){@.sahdev-card>.card-body{padding:18px 16px}@.sahdev-change-head{flex-direction:column}@.sahdev-offers .btn{width:100%}}'
            . '@media (prefers-reduced-motion:reduce){@.sahdev-icon path{animation:none!important}}';
        $css = str_replace(['@{', '@container', '@keyframes', '@media', '@'], ["\1{", "\2container", "\2keyframes", "\2media", '.sahdev-access '], $css);

        return '<style>' . str_replace(["\1", "\2"], ['.sahdev-access', '@'], $css) . ChangeSteps::css('.sahdev-access') . '</style><div class="sahdev-access">' . $inner . '</div>';
    }

    /** A card in Bootstrap 4 themes (Twenty-One, Lagom 2) and a panel in Bootstrap 3 ones (Six). */
    private static function card(string $title, string $body, string $class = ''): string
    {
        return '<div class="card panel panel-default sahdev-card' . ($class !== '' ? ' ' . $class : '') . '"><div class="card-body panel-body">' . ($title !== '' ? '<h2>' . self::e($title) . '</h2>' : '') . $body . '</div></div>';
    }

    private static function form(string $url, string $op, string $inner): string
    {
        return '<form method="post" action="' . self::e($url) . '"><input type="hidden" name="token" value="' . self::e(self::token()) . '">'
            . '<input type="hidden" name="sp_op" value="' . self::e($op) . '">' . $inner . '</form>';
    }

    private static function url(string $page, int $id = 0): string
    {
        return 'index.php?m=sahdevcloud&page=' . $page . ($id ? '&id=' . $id : '');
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

    private static function e(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
    }
}
