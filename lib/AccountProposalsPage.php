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
 * The markup is plain Bootstrap that WHMCS's own themes and third-party ones such as Lagom 2 style: card and panel
 * classes side by side (Bootstrap 4 and 3), and a few scoped sahdev-access rules.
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
        $good = false;
        if ($isPost) {
            if (!self::tokenOk($post)) {
                return self::wrap('<div class="alert alert-danger">This form has expired. Please open the page again.</div>');
            }
            $op = (string) ($post['sp_op'] ?? '');
            $r = ['ok' => false, 'message' => 'Unknown request.'];
            if ($op === 'approve') {
                $r = AccountProposals::approve($who, preg_replace('/\D/', '', (string) ($post['sp_pin'] ?? '')), 'page', $id);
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
        $out = $flash !== '' ? '<div class="alert alert-' . ($good ? 'success' : 'warning') . '" role="status">' . self::e($flash) . '</div>' : '';
        if ($page === 'approve') {
            $out .= self::approvePage($who, $id);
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
        // A link from a reply names one change: the history comes first, already on that change.
        $h = $id > 0 || $p > 1 ? $history : '';
        $h .= '<p class="sahdev-lead">Our support can fix things on your hosting for you, such as a PHP setting or a file that stops your site. '
            . 'Nothing changes until you approve it with your PIN. Here you see every change that was made, your PIN, who else may approve, and whether our support AI may check your hosting.</p>';
        if (!empty($who['masquerade'])) {
            return $h . '<div class="alert alert-info">You are logged in as this client from the admin area. Only the customer can see their PIN, approve, undo and change these settings.</div>'
                . ($id > 0 || $p > 1 ? '' : $history);
        }
        $open = ClientAccess::isOpen($who);
        $h .= self::offers($who) . self::card('Your PIN', self::pinCard($who, $open)) . ($id > 0 || $p > 1 ? '' : $history);
        if (!empty($who['owner'])) {
            $h .= self::card('Who may approve changes', self::aclCard($who, $open));
            $h .= self::card('Our support AI', self::aiCard($who, $open));
        }

        return $h;
    }

    /** The changes that wait for this client's approval; nothing when there is none. */
    private static function offers(array $who): string
    {
        $list = '';
        foreach (AccountProposals::ofClient((int) $who['client_id']) as $o) {
            if ($o->status === 'offered' && (int) $o->expires_at > AccountProposals::now()) {
                $list .= '<li><a href="' . self::e(self::url('approve', (int) $o->id)) . '">' . self::e((string) $o->label) . '</a> (' . self::e((string) $o->domain) . ')</li>';
            }
        }

        return $list === '' ? '' : self::card('Waiting for your approval', '<ul>' . $list . '</ul>');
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
                . '<p>Type it to approve a change: on the approval page, in a ticket reply from your client area as <code>YES, PIN: ' . self::e($pin) . '</code>, or in the chat. '
                . 'Never send it by email, and nobody from our team will ever ask you for it outside those places.</p>';
        } else {
            $h .= '<p class="sahdev-pin sahdev-pin-hidden" aria-label="PIN hidden">&bull; &bull; &bull; &bull; &bull; &bull;</p>';
        }
        if (!$open) {
            $other = empty($who['owner']);
            $h .= '<p>' . (ClientAccess::mayShow($who) ? 'To change your PIN or its settings' : 'To see your PIN') . ', ask for a one-time code. '
                . ($other ? 'It goes to the account owner\'s email; ask them for it.' : 'We email it to the address of your account.') . '</p>'
                . '<div class="sahdev-row">' . self::form(self::url('access'), 'code_send', '<button type="submit" class="btn btn-default btn-secondary">Email me a code</button>')
                . self::form(self::url('access'), 'code_check', '<label for="sp_code" class="sr-only">Code</label><input id="sp_code" name="sp_code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{6}" maxlength="6" required placeholder="6-digit code" class="form-control sahdev-code"> '
                    . '<button type="submit" class="btn btn-primary">Open</button>') . '</div>';

            return $h;
        }
        $mode = ClientAccess::mode($who);
        $radio = static function (string $value, string $label) use ($mode) {
            return '<div class="radio form-check"><label class="form-check-label"><input type="radio" class="form-check-input" name="sp_mode" value="' . $value . '"' . ($mode === $value ? ' checked' : '') . '> ' . $label . '</label></div>';
        };
        $h .= self::form(self::url('access'), 'mode', '<fieldset><legend class="sahdev-legend">Showing your PIN on this page</legend>'
            . $radio('code', 'Ask for a code every time (safest)')
            . $radio('always', 'Show it without a code (anyone who can log in to your client area sees it)')
            . '</fieldset><button type="submit" class="btn btn-default btn-secondary">Save</button>');
        $h .= '<div class="sahdev-row">' . self::form(self::url('access'), 'pin_reset', '<button type="submit" class="btn btn-default btn-secondary">Give me a new PIN</button>')
            . self::form(self::url('access'), 'lock', '<button type="submit" class="btn btn-link">Lock this page</button>') . '</div>'
            . '<p class="text-muted small">This page stays open for ' . (int) (ClientAccess::OPEN_SECONDS / 60) . ' minutes after a code.</p>';

        return $h;
    }

    private static function aclCard(array $who, bool $open): string
    {
        $rows = '';
        foreach (self::users((int) $who['client_id']) as $u) {
            $acl = Capsule::table(AccountProposals::ACL)->where('client_id', (int) $who['client_id'])->where('user_id', (int) $u->id)->first();
            $box = static function (string $what, $on, string $label) use ($u, $open) {
                return '<label class="sahdev-check"><input type="checkbox" name="sp_acl[' . (int) $u->id . '][' . $what . ']" value="1"' . ($on ? ' checked' : '') . ($open ? '' : ' disabled') . '> ' . $label . '</label>';
            };
            $rows .= '<tr><td>' . self::e(trim($u->first_name . ' ' . $u->last_name) . ' (' . $u->email . ')') . '</td><td>' . $box('approve', $acl && $acl->can_approve, 'Approve')
                . '</td><td>' . $box('undo', $acl && $acl->can_undo, 'Undo') . '</td></tr>';
        }
        $h = '<p>You, the account owner, always may. Another user of this account may only when you tick them here; each gets their own PIN, and the record shows who approved.</p>';
        if ($rows === '') {
            return $h . '<p class="text-muted">This account has no other users. You can invite users under your account\'s user management.</p>';
        }
        $table = '<div class="table-responsive"><table class="table"><thead><tr><th>User</th><th>Approve changes</th><th>Undo changes</th></tr></thead><tbody>' . $rows . '</tbody></table></div>';

        return $h . ($open ? self::form(self::url('access'), 'acl', $table . '<button type="submit" class="btn btn-default btn-secondary">Save</button>')
            : $table . '<p class="text-muted small">Open the page with a code (under Your PIN) to change this.</p>');
    }

    private static function aiCard(array $who, bool $open): string
    {
        $on = ClientAccess::aiAllowed((int) $who['client_id']);
        $h = '<p>When you write to us, our support AI can check your hosting (for example its error log and PHP settings) to find the cause faster. '
            . 'It only looks; any change still needs your PIN.</p>';
        $box = '<label class="sahdev-check"><input type="checkbox" name="sp_ai" value="1"' . ($on ? ' checked' : '') . ($open ? '' : ' disabled') . '> Let our support AI check my hosting for my tickets and chats</label>';

        return $h . ($open ? self::form(self::url('access'), 'ai', '<div>' . $box . '</div><button type="submit" class="btn btn-default btn-secondary">Save</button>')
            : '<div>' . $box . '</div><p class="text-muted small">Open the page with a code (under Your PIN) to change this.</p>');
    }

    // ---------------------------------------------------------------- approve one change

    private static function approvePage(array $who, int $id): string
    {
        $row = AccountProposals::find($id, $who);
        if (!$row) {
            return '<p>There is no such change for this account. <a href="' . self::e(self::url('changes')) . '">See all changes</a></p>';
        }
        $url = self::url('approve', (int) $row->id);
        $h = '<h3>' . self::e((string) $row->label) . '</h3>';
        $h .= '<p>Site: <strong>' . self::e((string) $row->domain) . '</strong>. State: <strong>' . self::e(AccountProposals::CLIENT_STATUSES[$row->status] ?? 'Closed') . '</strong>.'
            . ((int) $row->ticket_id > 0 ? ' Offered in your support ticket.' : '') . '</p>';
        $entry = in_array($row->fix, ['undo', 'redo'], true) ? (int) $row->undo_of : (int) $row->op_id;
        $see = '<a href="' . self::e(self::url('access', $entry) . '#change-' . $entry) . '">See it in your history</a>';
        if ($row->fix === 'undo') {
            $h .= '<p>This puts back the saved copy from before the change. Sahdev checks first that nobody changed it since.</p>';
        } elseif ($row->fix === 'redo') {
            $h .= '<p>This makes the change that you undid once more. You can undo it again for ' . AccountTransaction::UNDO_HOURS . ' hours.</p>';
        } elseif ($row->fix === 'mcp') {
            $h .= '<ol>';
            foreach ((array) json_decode((string) $row->input, true) as $s) {
                $h .= '<li>' . self::e((string) ($s['summary'] ?? '')) . '</li>';
            }
            $h .= '</ol><p>Sahdev makes these changes in this order, checks the result and tells you in the ticket. Most changes can be undone for ' . AccountTransaction::UNDO_HOURS
                . ' hours under <a href="' . self::e(self::url('changes')) . '">Changes</a>.</p>';
        } elseif ($row->one_way) {
            $h .= '<p><strong>This cannot be undone.</strong> Sahdev checks how the site answers before and after.</p>';
        } else {
            $h .= '<p>You can undo this change for ' . AccountTransaction::UNDO_HOURS . ' hours under <a href="' . self::e(self::url('changes')) . '">Changes</a>. After that the saved copy is deleted. '
                . 'Sahdev checks how the site answers before and after, and undoes the change at once if it answers worse.</p>';
        }
        // The journal's own result text can hold an answer of the server, so it stays with staff.
        if ($row->status === 'done' && $entry) {
            $h .= '<p>Finished. ' . $see . ', with the result.</p>';
        } elseif ($row->status === 'failed') {
            $h .= '<p>This was not done. ' . ((int) $row->ticket_id > 0 ? 'Our support team answers in your ticket.' : 'Please ask us in a ticket.') . '</p>';
        } elseif ($row->status === 'approved' || $row->status === 'running') {
            $h .= '<p role="status">This runs now. The page refreshes by itself.</p><meta http-equiv="refresh" content="10;url=' . self::e($url) . '">';
        }
        $why = $row->status === 'offered' ? AccountProposals::blocked($row, $who) : '';
        if ($row->status === 'offered' && $why === '') {
            $h .= '<p>The offer ends on ' . gmdate('j M Y H:i', (int) $row->expires_at) . ' UTC. Your PIN is under <a href="' . self::e(self::url('access')) . '" target="_blank" rel="noopener">Hosting Access &amp; PIN</a>.</p>';
            $h .= '<div class="sahdev-row">' . self::form($url, 'approve', '<label for="sp_pin">Your PIN</label> <input id="sp_pin" name="sp_pin" inputmode="numeric" autocomplete="off" pattern="[0-9]{6}" maxlength="6" required class="form-control sahdev-code"> '
                . '<button type="submit" class="btn btn-primary">Approve the change</button>')
                . self::form($url, 'decline', '<button type="submit" class="btn btn-link">Decline</button>') . '</div>';
        } elseif ($why !== '') {
            $h .= '<p>' . self::e($why) . '</p>';
        }

        return self::card('', $h . '<p><a href="' . self::e(self::url('changes')) . '">All changes to your hosting</a></p>');
    }

    // ---------------------------------------------------------------- changes made

    /** Every change on this client's services, newest first; $id opens the list on that change. */
    private static function history(array $who, string $page, int $id, int $p): string
    {
        $list = ChangeHistory::forClient($who, $p, $id);
        if (!empty($list['failed'])) {
            return self::card('History of changes', '<p>The history could not be loaded just now. Please try again in a minute.</p>');
        }
        $mayUndo = in_array(AccountProposals::level('undo'), ['pin', 'pin_staff'], true);
        $may = ['undo' => $mayUndo && AccountProposals::may($who, 'undo'), 'redo' => $mayUndo && AccountProposals::may($who, 'approve')];
        $h = '';
        $found = false;
        foreach ($list['entries'] as $c) {
            $found = $found || $c['id'] === $id;
            $h .= self::change($c, $c['id'] === $id, $may);
        }
        if ($h === '') {
            return self::card('History of changes', '<p>No change has been made on your hosting yet.</p>');
        }
        $h = ($id > 0 && !$found ? '<p>The change you are looking for is not in the history of this account.</p>' : '') . $h;
        if ($list['pages'] > 1) {
            $go = static function (int $n, string $text) use ($page) {
                return '<a class="btn btn-default btn-secondary btn-sm" href="' . self::e(self::url($page) . '&p=' . $n) . '">' . $text . '</a>';
            };
            $h .= '<div class="sahdev-row">' . ($list['page'] > 1 ? $go($list['page'] - 1, 'Newer') : '') . '<span>Page ' . $list['page'] . ' of ' . $list['pages'] . '</span>'
                . ($list['page'] < $list['pages'] ? $go($list['page'] + 1, 'Older') : '') . '</div>';
        }

        return self::card('History of changes', '<p>Every change that was made on your hosting, newest first. A change can be undone for ' . AccountTransaction::UNDO_HOURS
            . ' hours. It stays in this list after that. Times are in UTC.</p>' . $h);
    }

    /** One change, from the fields ChangeHistory::forClient() allows a client to see. */
    private static function change(array $c, bool $here, array $may): string
    {
        $time = static function (int $at) { return gmdate('j M Y H:i', $at); };
        $link = static function (int $id, string $text) { return '<a href="' . self::e(self::url('access', $id) . '#change-' . $id) . '">' . $text . '</a>'; };
        $button = static function (string $op, string $text) use ($c) {
            return self::form(self::url('access', $c['id']), $op, '<input type="hidden" name="sp_op_id" value="' . $c['id'] . '"><button type="submit" class="btn btn-default btn-secondary btn-sm">' . $text . '</button>');
        };
        $left = ChangeHistory::left($c['until']) . ' left (until ' . $time($c['until']) . ')';
        if ($c['can_undo']) {
            $back = $may['undo'] ? $button('undo', 'Undo') . '<span>' . $left . '</span>' : '<span>Can be undone: ' . $left . '</span>';
        } elseif ($c['can_redo']) {
            $back = $may['redo'] ? $button('redo', 'Redo') . '<span>' . $left . '</span>' : '<span>Can be made again: ' . $left . '</span>';
        } elseif ($c['redone_as']) {
            $back = '<span>' . $link($c['redone_as'], 'See when it was made again') . '</span>';
        } elseif ($c['ask_staff']) {
            $back = '<span>To undo this, please ask us in a ticket: ' . $left . '</span>';
        } else {
            $back = $c['over'] ? '<span>Can no longer be undone.</span>' : ($c['final'] ? '<span>This kind of change cannot be undone.</span>' : '');
        }
        $more = '';
        foreach (['why' => 'What we found and told you before the change', 'after' => 'What we checked and told you after the change'] as $k => $title) {
            $more .= $c[$k] !== '' ? '<h5>' . $title . '</h5><div class="sahdev-said">' . self::words($c[$k]) . '</div>' : '';
        }
        $more .= '<h5>What happened, step by step</h5><ul>';
        foreach ($c['events'] as $ev) {
            $more .= '<li>' . ($ev['at'] > 0 ? $time($ev['at']) . ': ' : '') . self::e($ev['what']) . '</li>';
        }

        return '<div class="sahdev-change' . ($here ? ' is-here' : '') . '" id="change-' . $c['id'] . '"><div class="sahdev-change-head"><h4>' . self::e($c['label']) . '</h4>'
            . '<span class="sahdev-state is-' . $c['tone'] . '">' . self::e($c['state']) . '</span></div>'
            . '<p class="sahdev-meta"><strong>' . self::e($c['domain']) . '</strong><span>' . $time($c['at']) . '</span>' . ($c['by'] !== '' ? '<span>Approved by ' . self::e($c['by']) . '</span>' : '')
            . ($c['ticket'] ? '<a href="' . self::e($c['ticket']['url']) . '">Ticket #' . self::e($c['ticket']['tid']) . '</a>' : '') . '</p>'
            . '<p>' . self::e($c['result']) . ($c['redo_of'] ? ' ' . $link($c['redo_of'], 'See the first time') . '.' : '') . '</p>'
            . ($back !== '' ? '<div class="sahdev-row">' . $back . '</div>' : '')
            . '<details' . ($here ? ' open' : '') . '><summary>Details</summary>' . $more . '</ul></details></div>';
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

    private static function wrap(string $inner): string
    {
        return '<style>.sahdev-access .sahdev-card{margin-bottom:20px}.sahdev-access .sahdev-pin{font-size:2em;font-weight:600;letter-spacing:.15em;font-family:monospace;margin:4px 0 10px}'
            . '.sahdev-access .sahdev-pin-hidden{opacity:.6}.sahdev-access .sahdev-row{display:flex;flex-wrap:wrap;gap:8px;align-items:center}.sahdev-access .sahdev-row form{margin:0}'
            . '.sahdev-access .sahdev-code{display:inline-block;width:10em;max-width:100%;vertical-align:middle}.sahdev-access .sahdev-check{font-weight:normal;margin:0}'
            . '.sahdev-access .sahdev-legend{font-size:1em;font-weight:600;border:0;margin-bottom:4px}.sahdev-access form{margin:8px 0}'
            . '.sahdev-access .sahdev-change{border:1px solid rgba(128,128,128,.35);border-radius:8px;padding:14px 16px;margin:0 0 12px;scroll-margin-top:90px}.sahdev-access .sahdev-change.is-here{border:2px solid #2f7de1}'
            . '.sahdev-access .sahdev-change-head{display:flex;gap:10px;align-items:flex-start;justify-content:space-between}.sahdev-access .sahdev-change h4{font-size:1.05em;font-weight:600;line-height:1.4;margin:0;overflow-wrap:anywhere}'
            . '.sahdev-access .sahdev-change h5{font-size:1em;font-weight:600;margin:12px 0 4px}.sahdev-access .sahdev-change p{margin:6px 0}.sahdev-access .sahdev-meta{display:flex;flex-wrap:wrap;gap:2px 14px}'
            . '.sahdev-access .sahdev-state{flex:none;border-radius:4px;padding:2px 8px;font-size:.85em;font-weight:600;color:#fff;background:#57606a}.sahdev-access .sahdev-state.is-ok{background:#1a7f37}'
            . '.sahdev-access .sahdev-state.is-wait{background:#8a5a00}.sahdev-access .sahdev-state.is-bad{background:#b42318}.sahdev-access .sahdev-said{border-left:3px solid rgba(128,128,128,.45);padding-left:12px;overflow-wrap:anywhere}'
            . '.sahdev-access details{margin-top:8px}.sahdev-access summary{display:list-item;cursor:pointer;padding:4px 0}.sahdev-access .sahdev-change ul{margin:0;padding-left:20px}'
            . '@media (max-width:575px){.sahdev-access .sahdev-change-head{flex-direction:column-reverse;gap:6px}}</style>'
            . '<div class="sahdev-access">' . $inner . '</div>';
    }

    /** A card in Bootstrap 4 themes (Twenty-One, Lagom 2) and a panel in Bootstrap 3 ones (Six). */
    private static function card(string $title, string $body): string
    {
        return '<div class="card panel panel-default sahdev-card">' . ($title !== '' ? '<div class="card-header panel-heading"><h3 class="card-title panel-title">' . self::e($title) . '</h3></div>' : '')
            . '<div class="card-body panel-body">' . $body . '</div></div>';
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
