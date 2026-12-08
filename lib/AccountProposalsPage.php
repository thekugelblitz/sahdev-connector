<?php
namespace SahdevCloud\Lib;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

use WHMCS\Database\Capsule;

require_once __DIR__ . '/AccountProposals.php';

/**
 * The customer's pages in the WHMCS client area (login required):
 *   index.php?m=sahdevcloud&page=approve&id=N  one offered change: what changes, undo or not, ask for a PIN, approve
 *   index.php?m=sahdevcloud&page=changes       the changes made on the account (Undo needs a PIN again), the offers,
 *                                              and for the account owner: which other users may approve or undo.
 * Forms post sp_op (never "action", which WHMCS and Sahdev's AJAX routing use) with the client-area CSRF token.
 */
final class AccountProposalsPage
{
    /** Test seam: the CSRF token; null uses WHMCS's. */
    public static $token = null;

    public static function clientarea(string $page, string $modulelink): array
    {
        AccountTransaction::ensureSchema();
        AccountProposals::ensureSchema();
        $html = self::render($page, $_POST, ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST', (int) ($_GET['id'] ?? 0));

        return [
            'pagetitle' => $page === 'changes' ? 'Changes to your hosting' : 'Approve a change',
            'breadcrumb' => [$modulelink . '&page=changes' => 'Changes to your hosting'],
            'templatefile' => 'templates/account',
            'requirelogin' => true,
            'forcessl' => true,
            'vars' => ['sahdev_html' => $html],
        ];
    }

    public static function render(string $page, array $post, bool $isPost, int $id): string
    {
        $who = AccountProposals::who();
        if (!$who) {
            return '<div class="alert alert-info">Please log in to your client area to see changes to your hosting.</div>';
        }
        $flash = '';
        $good = false;
        $pin = '';
        if ($isPost) {
            if (!self::tokenOk($post)) {
                return '<div class="alert alert-danger">This form has expired. Please open the page again.</div>';
            }
            $op = (string) ($post['sp_op'] ?? '');
            $r = ['ok' => false, 'message' => 'Unknown request.'];
            if ($op === 'pin') {
                $r = AccountProposals::issue($id, $who);
                $pin = (string) ($r['pin'] ?? '');
            } elseif ($op === 'approve') {
                $r = AccountProposals::approve($who, preg_replace('/\D/', '', (string) ($post['sp_pin'] ?? '')), 'page');
            } elseif ($op === 'decline') {
                $r = AccountProposals::decline($id, $who);
            } elseif ($op === 'undo') {
                $r = AccountProposals::askUndo((int) ($post['sp_op_id'] ?? 0), $who);
                if ($r['ok']) {
                    $page = 'approve';
                    $id = (int) $r['id'];
                    $r['message'] = 'Ask for a PIN to approve the undo.';
                }
            } elseif ($op === 'acl') {
                $r = self::saveAcl($who, $post);
            }
            $flash = (string) $r['message'];
            $good = !empty($r['ok']);
        }
        $out = $flash !== '' ? '<div class="alert alert-' . ($good ? 'success' : 'warning') . '">' . self::e($flash) . '</div>' : '';

        return $out . ($page === 'approve' ? self::approvePage($who, $id, $pin) : self::changesPage($who));
    }

    private static function approvePage(array $who, int $id, string $pin): string
    {
        $row = AccountProposals::find($id, $who);
        if (!$row) {
            return '<p>There is no such change for this account. <a href="' . self::e(self::url('changes')) . '">See all changes</a></p>';
        }
        $url = self::url('approve', (int) $row->id);
        $h = '<div class="sahdev-approve">';
        $h .= '<h3>' . self::e((string) $row->label) . '</h3>';
        $h .= '<p>Site: <strong>' . self::e((string) $row->domain) . '</strong>. State: <strong>' . self::e(AccountProposals::STATUSES[$row->status] ?? (string) $row->status) . '</strong>.'
            . ((int) $row->ticket_id > 0 ? ' Offered in your support ticket.' : '') . '</p>';
        if ($row->fix === 'undo') {
            $h .= '<p>This puts back the saved copy from before the change. Sahdev checks first that nobody changed it since.</p>';
        } elseif ($row->one_way) {
            $h .= '<p><strong>This cannot be undone.</strong> Sahdev checks how the site answers before and after.</p>';
        } else {
            $h .= '<p>You can undo this change for ' . AccountTransaction::UNDO_HOURS . ' hours under <a href="' . self::e(self::url('changes')) . '">Changes</a>. After that the saved copy is deleted. '
                . 'Sahdev checks how the site answers before and after, and undoes the change at once if it answers worse.</p>';
        }
        if ($row->status === 'done' || $row->status === 'failed') {
            $h .= '<p>Result: ' . self::e((string) $row->result) . '</p>';
        }
        if ($pin !== '') {
            $h .= '<div class="alert alert-info">Your PIN: <strong style="font-size:1.4em;letter-spacing:.2em">' . self::e($pin) . '</strong></div>';
        }
        $why = $row->status === 'offered' ? AccountProposals::blocked($row, $who) : '';
        if ($row->status === 'offered' && $why === '') {
            $byEmail = AccountProposals::policy()['pin_delivery'] === 'email';
            $h .= '<p>The offer ends on ' . gmdate('j M Y H:i', (int) $row->expires_at) . ' UTC. A PIN is valid for ' . (int) (ClientPin::VALID_SECONDS / 60) . ' minutes and approves only this change.</p>';
            $h .= self::form($url, 'pin', '<button type="submit" class="btn btn-default">' . ($byEmail ? 'Email me a PIN' : 'Show me a PIN') . '</button>');
            $h .= self::form($url, 'approve', '<label for="sp_pin">PIN</label> <input id="sp_pin" name="sp_pin" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{6}" maxlength="6" required class="form-control" style="max-width:10em;display:inline-block"> '
                . '<button type="submit" class="btn btn-primary">Approve the change</button>');
            $h .= self::form($url, 'decline', '<button type="submit" class="btn btn-link">Decline</button>');
        } elseif ($why !== '') {
            $h .= '<p>' . self::e($why) . '</p>';
        }

        return $h . '<p><a href="' . self::e(self::url('changes')) . '">All changes to your hosting</a></p></div>';
    }

    private static function changesPage(array $who): string
    {
        $mayUndo = AccountProposals::may($who, 'undo');
        $h = '<h3>Changes Sahdev made on your hosting</h3>';
        $rows = '';
        foreach (AccountTransaction::recent(30, (int) $who['client_id']) as $c) {
            $undo = $c['can_undo'] && $mayUndo
                ? self::form(self::url('changes'), 'undo', '<input type="hidden" name="sp_op_id" value="' . (int) $c['id'] . '"><button type="submit" class="btn btn-default btn-sm">Undo</button>')
                : '';
            $rows .= '<tr><td>' . gmdate('j M Y H:i', (int) $c['at']) . '</td><td>' . self::e($c['domain']) . '</td><td>' . self::e($c['label']) . '</td><td>'
                . self::e(AccountTransaction::STATUSES[$c['status']] ?? $c['status']) . '</td><td>'
                . ($c['one_way'] ? 'Cannot be undone' : ($c['can_undo'] ? 'Until ' . gmdate('j M Y H:i', (int) $c['undo_until']) . ' UTC' : 'No longer')) . $undo . '</td></tr>';
        }
        $h .= $rows !== '' ? '<table class="table"><thead><tr><th>When (UTC)</th><th>Site</th><th>Change</th><th>State</th><th>Undo</th></tr></thead><tbody>' . $rows . '</tbody></table>'
            : '<p>No changes yet.</p>';
        $offers = '';
        foreach (AccountProposals::ofClient((int) $who['client_id']) as $p) {
            $offers .= '<li><a href="' . self::e(self::url('approve', (int) $p->id)) . '">' . self::e((string) $p->label) . '</a>: ' . self::e(AccountProposals::STATUSES[$p->status] ?? (string) $p->status) . '</li>';
        }
        if ($offers !== '') {
            $h .= '<h3>Changes offered to you</h3><ul>' . $offers . '</ul>';
        }
        if (!empty($who['owner']) && empty($who['masquerade'])) {
            $h .= self::aclForm($who);
        }

        return $h;
    }

    private static function aclForm(array $who): string
    {
        $rows = '';
        foreach (self::users((int) $who['client_id']) as $u) {
            $acl = Capsule::table(AccountProposals::ACL)->where('client_id', (int) $who['client_id'])->where('user_id', (int) $u->id)->first();
            $box = static function (string $what, $on) use ($u) {
                return '<input type="checkbox" name="sp_acl[' . (int) $u->id . '][' . $what . ']" value="1"' . ($on ? ' checked' : '') . '>';
            };
            $rows .= '<tr><td>' . self::e(trim($u->first_name . ' ' . $u->last_name) . ' (' . $u->email . ')') . '</td><td>' . $box('approve', $acl && $acl->can_approve)
                . '</td><td>' . $box('undo', $acl && $acl->can_undo) . '</td></tr>';
        }
        if ($rows === '') {
            return '';
        }

        return '<h3>Who may approve changes</h3><p>You, the account owner, always may. Other users of this account may only when you tick them here.</p>'
            . self::form(self::url('changes'), 'acl', '<table class="table"><thead><tr><th>User</th><th>Approve changes</th><th>Undo changes</th></tr></thead><tbody>' . $rows
                . '</tbody></table><button type="submit" class="btn btn-default">Save</button>');
    }

    private static function saveAcl(array $who, array $post): array
    {
        if (empty($who['owner']) || !empty($who['masquerade'])) {
            return ['ok' => false, 'message' => 'Only the owner of the account can change this.'];
        }
        $acl = (array) ($post['sp_acl'] ?? []);
        foreach (self::users((int) $who['client_id']) as $u) {
            $mine = (array) ($acl[(int) $u->id] ?? []);
            Capsule::table(AccountProposals::ACL)->updateOrInsert(['client_id' => (int) $who['client_id'], 'user_id' => (int) $u->id],
                ['can_approve' => !empty($mine['approve']) ? 1 : 0, 'can_undo' => !empty($mine['undo']) ? 1 : 0]);
        }

        return ['ok' => true, 'message' => 'Saved.'];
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

    private static function form(string $url, string $op, string $inner): string
    {
        return '<form method="post" action="' . self::e($url) . '" style="margin:8px 0"><input type="hidden" name="token" value="' . self::e(self::token()) . '">'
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
