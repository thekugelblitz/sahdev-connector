<?php
namespace SahdevCloud\Lib;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

use WHMCS\Database\Capsule;

require_once __DIR__ . '/AccountProposals.php';
require_once __DIR__ . '/ClientAccess.php';

/**
 * The customer's pages in the WHMCS client area (login required):
 *   index.php?m=sahdevcloud&page=access         Hosting Access & PIN (Support menu): the user's PIN, who may approve,
 *                                               and the consent to Sahdev's AI (6.9.41)
 *   index.php?m=sahdevcloud&page=approve&id=N   one offered change: what changes, undo or not, approve with the PIN
 *   index.php?m=sahdevcloud&page=changes        the changes made on the account (Undo needs the PIN) and the offers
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
        $html = self::render($page, $_POST, ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST', (int) ($_GET['id'] ?? 0));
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

    public static function render(string $page, array $post, bool $isPost, int $id): string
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
            } elseif ($op === 'undo') {
                $r = AccountProposals::askUndo((int) ($post['sp_op_id'] ?? 0), $who);
                if ($r['ok']) {
                    $page = 'approve';
                    $id = (int) $r['id'];
                    $r['message'] = 'Type your PIN to approve the undo.';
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
            $out .= self::changesPage($who);
        } else {
            $out .= self::accessPage($who);
        }

        return self::wrap($out);
    }

    // ---------------------------------------------------------------- Hosting Access & PIN

    private static function accessPage(array $who): string
    {
        $h = '<p class="sahdev-lead">Our support can fix things on your hosting for you, such as a PHP setting or a file that stops your site. '
            . 'Nothing changes until you approve it with your PIN. Here you see your PIN, choose who else may approve, and decide whether our support AI may check your hosting.</p>';
        if (!empty($who['masquerade'])) {
            return $h . '<div class="alert alert-info">You are logged in as this client from the admin area. Only the customer can see their PIN and change these settings.</div>';
        }
        $open = ClientAccess::isOpen($who);
        $h .= self::card('Your PIN', self::pinCard($who, $open));
        if (!empty($who['owner'])) {
            $h .= self::card('Who may approve changes', self::aclCard($who, $open));
            $h .= self::card('Our support AI', self::aiCard($who, $open));
        }
        $offers = '';
        foreach (AccountProposals::ofClient((int) $who['client_id']) as $p) {
            if ($p->status === 'offered') {
                $offers .= '<li><a href="' . self::e(self::url('approve', (int) $p->id)) . '">' . self::e((string) $p->label) . '</a></li>';
            }
        }
        $h .= self::card('Changes', ($offers !== '' ? '<p>Waiting for your approval:</p><ul>' . $offers . '</ul>' : '<p>No change is waiting for your approval.</p>')
            . '<p><a href="' . self::e(self::url('changes')) . '">Changes made to your hosting, with Undo</a></p>');

        return $h;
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
        $h .= '<p>Site: <strong>' . self::e((string) $row->domain) . '</strong>. State: <strong>' . self::e(AccountProposals::STATUSES[$row->status] ?? (string) $row->status) . '</strong>.'
            . ((int) $row->ticket_id > 0 ? ' Offered in your support ticket.' : '') . '</p>';
        if ($row->fix === 'undo') {
            $h .= '<p>This puts back the saved copy from before the change. Sahdev checks first that nobody changed it since.</p>';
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
        if ($row->status === 'done' || $row->status === 'failed') {
            $h .= '<p>Result: ' . self::e((string) $row->result) . '</p>';
        }
        $why = $row->status === 'offered' ? AccountProposals::blocked($row, $who) : '';
        if ($row->status === 'offered' && $why === '') {
            $h .= '<p>The offer ends on ' . gmdate('j M Y H:i', (int) $row->expires_at) . ' UTC. Your PIN is under <a href="' . self::e(self::url('access')) . '">Hosting Access &amp; PIN</a>.</p>';
            $h .= '<div class="sahdev-row">' . self::form($url, 'approve', '<label for="sp_pin">Your PIN</label> <input id="sp_pin" name="sp_pin" inputmode="numeric" autocomplete="off" pattern="[0-9]{6}" maxlength="6" required class="form-control sahdev-code"> '
                . '<button type="submit" class="btn btn-primary">Approve the change</button>')
                . self::form($url, 'decline', '<button type="submit" class="btn btn-link">Decline</button>') . '</div>';
        } elseif ($why !== '') {
            $h .= '<p>' . self::e($why) . '</p>';
        }

        return self::card('', $h . '<p><a href="' . self::e(self::url('changes')) . '">All changes to your hosting</a></p>');
    }

    // ---------------------------------------------------------------- changes made

    private static function changesPage(array $who): string
    {
        $mayUndo = AccountProposals::may($who, 'undo');
        $rows = '';
        foreach (AccountTransaction::recent(30, (int) $who['client_id']) as $c) {
            $undo = $c['can_undo'] && $mayUndo
                ? self::form(self::url('changes'), 'undo', '<input type="hidden" name="sp_op_id" value="' . (int) $c['id'] . '"><button type="submit" class="btn btn-default btn-secondary btn-sm">Undo</button>')
                : '';
            $rows .= '<tr><td>' . gmdate('j M Y H:i', (int) $c['at']) . '</td><td>' . self::e($c['domain']) . '</td><td>' . self::e($c['label']) . '</td><td>'
                . self::e(AccountTransaction::STATUSES[$c['status']] ?? $c['status']) . '</td><td>'
                . ($c['one_way'] ? 'Cannot be undone' : ($c['can_undo'] ? 'Until ' . gmdate('j M Y H:i', (int) $c['undo_until']) . ' UTC' : 'No longer')) . $undo . '</td></tr>';
        }
        $h = self::card('Changes Sahdev made on your hosting', $rows !== ''
            ? '<div class="table-responsive"><table class="table"><thead><tr><th>When (UTC)</th><th>Site</th><th>Change</th><th>State</th><th>Undo</th></tr></thead><tbody>' . $rows . '</tbody></table></div>'
            : '<p>No changes yet.</p>');
        $offers = '';
        foreach (AccountProposals::ofClient((int) $who['client_id']) as $p) {
            $offers .= '<li><a href="' . self::e(self::url('approve', (int) $p->id)) . '">' . self::e((string) $p->label) . '</a>: ' . self::e(AccountProposals::STATUSES[$p->status] ?? (string) $p->status) . '</li>';
        }
        if ($offers !== '') {
            $h .= self::card('Changes offered to you', '<ul>' . $offers . '</ul>');
        }

        return $h . '<p><a href="' . self::e(self::url('access')) . '">Hosting Access &amp; PIN</a></p>';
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
            . '.sahdev-access .sahdev-legend{font-size:1em;font-weight:600;border:0;margin-bottom:4px}.sahdev-access form{margin:8px 0}</style>'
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
