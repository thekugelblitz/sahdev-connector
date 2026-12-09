<?php
namespace SahdevCloud\Lib;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

/**
 * Addons > Sahdev > Site fixes (AdminController::account_fixes): staff look at one hosted site, apply a fix from
 * AccountFixes, and see every change with its Undo. Every form posts af_op (never "action", which routes the
 * addon) to the same page; AdminController checks the permission and CSRF before handle().
 */
final class AccountFixesPage
{
    /** @return array{survey:?array,result:?array,domain:string,path:string} */
    public static function handle(array $post, int $adminId): array
    {
        $op = (string) ($post['af_op'] ?? '');
        $domain = trim((string) ($post['af_domain'] ?? ''));
        $path = trim((string) ($post['af_path'] ?? '')) ?: '/';
        $by = AccountProposals::adminActor($adminId); // 6.9.44: the admin's name, not only the number
        $for = trim((string) ($post['af_for'] ?? ''));
        $out = ['survey' => null, 'result' => null, 'domain' => $domain, 'path' => $path, 'for' => $for];
        $fix = (string) ($post['af_fix'] ?? '');
        $input = ['value' => (string) ($post['af_value'] ?? ''), 'directive' => (string) ($post['af_directive'] ?? ''), 'dir' => (string) ($post['af_dir'] ?? ''),
            'command' => (string) ($post['af_command'] ?? ''), 'target' => (string) ($post['af_target'] ?? ''), 'expect' => (string) ($post['af_expect'] ?? '')];
        $said = static function (array $r, string $status) {
            return ['ok' => !empty($r['ok']), 'status' => !empty($r['ok']) ? $status : 'refused', 'id' => 0, 'message' => (string) $r['message'], 'steps' => []];
        };
        if ($op === 'apply' && AccountProposals::level($fix) === 'off') {
            $out['result'] = $said(['message' => 'This change is switched off under "Who may make each change".'], '');
        } elseif ($op === 'apply') {
            $out['result'] = AccountFixes::apply($domain, $fix, $input, $by, $path);
        } elseif ($op === 'offer') {
            $out['result'] = $said(AccountProposals::offer($domain, $fix, $input, $path, $for, $adminId), 'offered');
        } elseif ($op === 'run_proposal') {
            $out['result'] = AccountProposals::staffRun((int) ($post['af_id'] ?? 0), $adminId);
        } elseif ($op === 'withdraw') {
            $out['result'] = $said(AccountProposals::withdraw((int) ($post['af_id'] ?? 0), $adminId), 'closed');
        } elseif ($op === 'policy') {
            AccountProposals::savePolicy(['levels' => (array) ($post['af_levels'] ?? [])]);
            $out['result'] = $said(['ok' => true, 'message' => 'Saved who may make each change.'], 'closed');
        } elseif ($op === 'undo') {
            $out['result'] = AccountTransaction::undo((int) ($post['af_id'] ?? 0), $by);
        } elseif ($op === 'leave' && empty($post['af_sure'])) {
            $out['result'] = ['ok' => false, 'status' => 'refused', 'id' => 0, 'message' => 'Tick the box first: closing deletes the saved copy for good.', 'steps' => []];
        } elseif ($op === 'restore' || $op === 'leave') {
            $out['result'] = AccountTransaction::resolve((int) ($post['af_id'] ?? 0), $op, $by);
        } elseif ($op === 'shell' && $domain !== '') {
            $out['shell'] = AccountShell::looks($domain);
        } elseif ($op === 'helper' && $domain !== '') {
            $out['helper'] = AccountHelper::looks($domain);
        }
        // Without the root helper on this server, the other looks still run, so staff get what they can find.
        $helperFailed = $op === 'helper' && !empty($out['helper']['error']);
        if ($domain !== '' && ($op === 'look' || $op === 'apply' || $op === 'offer' || $helperFailed)) {
            $out['survey'] = AccountFixes::survey($domain, $path);
        }

        return $out;
    }

    /** @param array $ctx action_url and tools_url (escaped), csrf (token), survey, result, domain, path */
    public static function render(array $ctx): string
    {
        AccountTransaction::ensureSchema();
        AccountProposals::ensureSchema();
        $url = (string) $ctx['action_url'];
        $token = self::e((string) $ctx['csrf']);
        $survey = $ctx['survey'] ?? null;
        $domain = (string) ($ctx['domain'] ?? '');
        $path = (string) ($ctx['path'] ?? '/');
        $for = (string) ($ctx['for'] ?? '');
        $form = static function (array $fields, string $inner, string $style = '') use ($url, $token, $domain, $path, $for) {
            $h = '<form method="post" action="' . $url . '"' . ($style !== '' ? ' style="' . $style . '"' : '') . '><input type="hidden" name="token" value="' . $token . '" />';
            foreach ($fields + ['af_domain' => $domain, 'af_path' => $path, 'af_for' => $for] as $k => $v) {
                $h .= '<input type="hidden" name="' . self::e($k) . '" value="' . self::e((string) $v) . '" />';
            }

            return $h . $inner . '</form>';
        };

        $changes = AccountTransaction::recent();
        $stuck = count(array_filter($changes, static function ($c) { return $c['status'] === 'stuck'; }));
        $h = (class_exists(__NAMESPACE__ . '\IncidentCenterPage') ? IncidentCenterPage::assets() : '') . '<div class="sdv-ic sdv-af">';
        $h .= '<div class="ic-head"><div><h2 class="ic-title">Site fixes</h2><p class="ic-hint" style="margin:6px 0 0;max-width:820px;">'
            . 'Change one thing in a customer\'s own hosting account, with a safety net. Sahdev saves the old state first, reads the change back, and asks the site how it answers before and after. '
            . 'If the site answers worse, the change is undone by itself, also when that only shows a few minutes later. Every other change keeps an Undo for ' . AccountTransaction::UNDO_HOURS . ' hours. '
            . 'It works as the customer\'s own cPanel user: nothing is installed on the server and no other account can be touched.</p></div></div>';
        if ($stuck > 0) {
            $h .= '<div class="ic-notice is-bad" role="alert"><i class="fas fa-exclamation-circle" aria-hidden="true"></i><span>' . $stuck . ' change' . ($stuck === 1 ? ' needs' : 's need')
                . ' a person: Sahdev could not put the original back or could not tell what state it is in. See "Changes" below.</span></div>';
        }
        if (!empty($ctx['result'])) {
            $h .= self::result($ctx['result']);
        }

        // 6.9.44: the fix chat comes first; the form stays below for one more release.
        $h .= FixChatPage::render($url, (string) $ctx['csrf']);
        $h .= '<details class="sdv-af-old" style="margin-top:18px;"' . (is_array($survey) || isset($ctx['shell']) || isset($ctx['helper']) || !empty($ctx['result']) ? ' open' : '')
            . '><summary style="cursor:pointer;font-weight:600;margin-bottom:10px;">Look without chat (the form)</summary>';
        $h .= '<section class="ic-panel"><div class="ic-panel-head"><h3><i class="fas fa-search" aria-hidden="true"></i> Look at a site</h3></div><div class="ic-panel-body">'
            . '<form method="post" action="' . $url . '" style="display:flex;gap:8px;flex-wrap:wrap;align-items:flex-end;"><input type="hidden" name="token" value="' . $token . '" /><input type="hidden" name="af_op" value="look" />'
            . '<div class="ic-field" style="margin:0;"><label for="sdvAfDomain">Main domain of the hosting service</label><input id="sdvAfDomain" type="text" name="af_domain" class="form-control" style="min-width:260px;" placeholder="example.com" value="' . self::e($domain) . '" /></div>'
            . '<div class="ic-field" style="margin:0;"><label for="sdvAfPath">Page to check before and after</label><input id="sdvAfPath" type="text" name="af_path" class="form-control" style="max-width:200px;" value="' . self::e($path) . '" /></div>'
            . '<div class="ic-field" style="margin:0;"><label for="sdvAfFor">Ticket number, or link to the chat (to ask the customer)</label><input id="sdvAfFor" type="text" name="af_for" class="form-control" style="max-width:240px;" placeholder="optional" value="' . self::e($for) . '" /></div>'
            . '<button type="submit" class="ic-btn is-primary">Look for fixes</button>'
            . '<button type="submit" name="af_op" value="shell" class="ic-btn">Look with the customer\'s shell (SSH)</button>'
            . '<button type="submit" name="af_op" value="helper" class="ic-btn">Look with the root helper</button></form>'
            . '<p class="ic-hint" style="margin-top:8px;">Looking changes nothing. The page to check is the one that shows the problem, for example / or /shop/. '
            . 'With a ticket number or the link to a live chat, each fix also gets "Ask the customer": the customer approves it with a PIN in the client area. '
            . 'The shell look logs in as the customer\'s own user with a key that is taken out again at once; it needs a server that passed "Test the customer\'s shell". '
            . 'The root helper look reads the server\'s logs and processes about this one account; it needs the helper installed and a server that passed "Test the root helper".</p></div></section>';

        if (is_array($survey) && !empty($survey['error'])) {
            $h .= '<div class="ic-notice is-bad" role="status"><i class="fas fa-exclamation-circle" aria-hidden="true"></i><span>' . self::e($survey['error']) . '</span></div>';
        } elseif (is_array($survey)) {
            $h .= self::survey($survey, $form, (string) ($ctx['tools_url'] ?? ''), $for);
        }
        $shell = $ctx['shell'] ?? null;
        if (is_array($shell) && !empty($shell['error'])) {
            $h .= '<div class="ic-notice is-bad" role="status"><i class="fas fa-exclamation-circle" aria-hidden="true"></i><span>' . self::e($shell['error']) . '</span></div>';
        } elseif (is_array($shell)) {
            $h .= self::shell($shell, $form, $for);
        }
        $helper = $ctx['helper'] ?? null;
        if (is_array($helper) && !empty($helper['error'])) {
            $h .= '<div class="ic-notice is-bad" role="status"><i class="fas fa-exclamation-circle" aria-hidden="true"></i><span>' . self::e($helper['error']) . '</span></div>';
        } elseif (is_array($helper)) {
            $h .= self::helper($helper, $form, $for);
        }
        $h .= '</details>';

        $h .= '<section class="ic-panel" style="margin-top:18px;"><div class="ic-panel-head"><h3><i class="fas fa-history" aria-hidden="true"></i> Changes</h3></div><div class="ic-panel-body">';
        if (!$changes) {
            $h .= '<div class="ic-empty" style="padding:16px;">Sahdev has not changed anything in a hosting account yet.</div>';
        } else {
            $h .= '<div style="overflow-x:auto;"><table class="table table-condensed"><thead><tr><th>When</th><th>Site</th><th>What</th><th>State</th><th>By</th><th></th></tr></thead><tbody>';
            foreach ($changes as $c) {
                $h .= self::change($c, $form);
            }
            $h .= '</tbody></table></div>';
        }

        return $h . '</div></section>' . self::approvals($form) . self::policy($form) . '</div>';
    }

    /** Changes offered to customers: those approved and waiting for staff first. */
    private static function approvals(callable $form): string
    {
        $rows = '';
        foreach (AccountProposals::forStaff() as $p) {
            $where = (int) $p->ticket_id > 0 ? 'Ticket #' . (string) \WHMCS\Database\Capsule::table('tbltickets')->where('id', (int) $p->ticket_id)->value('tid') : ($p->chat_uuid !== '' ? 'Chat' : 'Client area');
            $buttons = ($p->status === 'waiting' ? $form(['af_op' => 'run_proposal', 'af_id' => (int) $p->id], '<button type="submit" class="ic-btn is-primary">Start it now</button>', 'display:inline-block;') : '')
                . (in_array($p->status, ['offered', 'waiting'], true) ? $form(['af_op' => 'withdraw', 'af_id' => (int) $p->id], '<button type="submit" class="ic-btn">Withdraw</button>', 'display:inline-block;margin-left:6px;') : '');
            $events = '';
            foreach (array_slice((array) json_decode((string) $p->events, true), -8) as $ev) {
                $events .= date('Y-m-d H:i', (int) ($ev['at'] ?? 0)) . '  ' . ($ev['what'] ?? '') . "\n";
            }
            $rows .= '<tr><td>' . date('Y-m-d H:i', (int) $p->created_at) . '</td><td>' . self::e((string) $p->domain) . '</td><td>' . self::e((string) $p->label)
                . ($events !== '' ? '<details><summary class="ic-hint">History</summary><pre style="white-space:pre-wrap;">' . self::e($events) . '</pre></details>' : '') . '</td><td>' . self::e($where) . '</td><td>'
                . self::e(AccountProposals::STATUSES[$p->status] ?? (string) $p->status) . ((string) $p->result !== '' ? '<div class="ic-hint">' . self::e((string) $p->result) . '</div>' : '') . '</td><td>'
                . self::e((string) $p->approved_by) . '</td><td>' . $buttons . '</td></tr>';
        }

        return '<section class="ic-panel" style="margin-top:18px;"><div class="ic-panel-head"><h3><i class="fas fa-user-check" aria-hidden="true"></i> Customer approvals</h3></div><div class="ic-panel-body">'
            . ($rows === '' ? '<div class="ic-empty" style="padding:16px;">No change has been offered to a customer yet.</div>'
                : '<div style="overflow-x:auto;"><table class="table table-condensed"><thead><tr><th>Offered</th><th>Site</th><th>Change</th><th>Where</th><th>State</th><th>Approved by</th><th></th></tr></thead><tbody>' . $rows . '</tbody></table></div>')
            . '</div></section>';
    }

    /** Who may make each kind of change, and how the customer gets the PIN. */
    private static function policy(callable $form): string
    {
        $p = AccountProposals::policy();
        $rows = '';
        foreach (AccountProposals::KINDS as $kind => $label) {
            $options = '';
            foreach (AccountProposals::LEVELS as $level => $text) {
                $options .= '<option value="' . $level . '"' . ($p['levels'][$kind] === $level ? ' selected' : '') . '>' . self::e($text) . '</option>';
            }
            $rows .= '<tr><td><label for="sdvAfLv' . $kind . '">' . self::e($label) . '</label></td><td><select id="sdvAfLv' . $kind . '" name="af_levels[' . $kind . ']" class="form-control" style="max-width:320px;">' . $options . '</select></td></tr>';
        }
        return '<section class="ic-panel" style="margin-top:18px;"><div class="ic-panel-head"><h3><i class="fas fa-user-shield" aria-hidden="true"></i> Who may make each change</h3></div><div class="ic-panel-body">'
            . '<p class="ic-hint" style="margin-top:0;">A customer approves only when logged in to the client area and with their own PIN of 6 digits, found under Support &gt; Hosting Access &amp; PIN in the client area. '
            . 'Each PIN is different from every other client\'s; seeing it or changing its settings needs a one-time code by email. '
            . 'Three wrong PINs pause approvals for that client for 15 minutes and email the account owner. A PIN in an emailed ticket reply is never used and is replaced, and every PIN is masked in the ticket and the chat.</p>'
            . $form(['af_op' => 'policy'], '<div style="overflow-x:auto;"><table class="table table-condensed" style="max-width:720px;"><tbody>' . $rows . '</tbody></table></div>'
                . '<button type="submit" class="ic-btn is-primary">Save</button>')
            . '</div></section>';
    }

    /** What one apply, undo or decision did: its message and each step. */
    private static function result(array $r): string
    {
        $good = in_array($r['status'], ['kept', 'undone', 'closed', 'done', 'offered'], true) && ($r['status'] !== 'undone' || !empty($r['ok']));
        $h = '<div class="ic-notice ' . ($good ? 'is-ok' : 'is-bad') . '" role="status"><i class="fas fa-' . ($good ? 'check-circle' : 'exclamation-circle') . '" aria-hidden="true"></i><span>'
            . self::e((string) $r['message']) . '</span></div>';
        if (!empty($r['steps'])) {
            $h .= '<ol style="margin:0 0 14px 4px;">';
            foreach ($r['steps'] as $s) {
                $h .= '<li><strong>' . (!empty($s['ok']) ? 'OK' : 'NOT OK') . '</strong> ' . self::e((string) $s['name'])
                    . ((string) ($s['note'] ?? '') !== '' ? ' <span class="ic-hint">(' . self::e((string) $s['note']) . ')</span>' : '') . '</li>';
            }
            $h .= '</ol>';
        }

        return $h;
    }

    private static function survey(array $s, callable $form, string $toolsUrl, string $for = ''): string
    {
        $off = $s['ready'] ? '' : ' disabled';
        // The clicked button's af_op comes after the hidden one in the form, so it wins.
        $ask = $for !== '' ? ' <button type="submit" name="af_op" value="offer" class="ic-btn"' . $off . '>Ask the customer</button>' : '';
        $h = '<section class="ic-panel" style="margin-top:18px;"><div class="ic-panel-head"><h3><i class="fas fa-globe" aria-hidden="true"></i> ' . self::e($s['host']) . '</h3></div><div class="ic-panel-body">'
            . '<p style="margin-top:0;">cPanel account <strong>' . self::e($s['account']) . '</strong> on server <strong>' . self::e($s['server']) . '</strong>. Checked page: <code>' . self::e($s['url']) . '</code></p>'
            . (($s['others'] ?? '') !== '' ? '<div class="ic-notice" role="status"><i class="fas fa-clone" aria-hidden="true"></i><span>' . self::e((string) $s['others']) . '</span></div>' : '');
        if (!$s['ready']) {
            $h .= '<div class="ic-notice is-bad" role="status"><i class="fas fa-lock" aria-hidden="true"></i><span>This server has not passed "Test this server" yet, so Sahdev changes nothing on it. '
                . 'Run the test once' . ($toolsUrl !== '' ? ' on <a href="' . $toolsUrl . '">Diagnostic Tools</a>' : ' on Diagnostic Tools') . ', with a test hosting account of this server.</span></div>';
        }

        $h .= '<h4 style="margin:14px 0 6px;">What the site\'s own error lines suggest</h4>';
        if (!$s['offers']) {
            $h .= '<p class="ic-hint">Nothing: the web server\'s newest error lines for this site name no problem Sahdev has a fix for.</p>';
        }
        foreach ($s['offers'] as $o) {
            $lines = '';
            foreach ($o['lines'] as $line) {
                $lines .= 'line ' . (int) $line[0] . ':  ' . $line[1] . "\n";
            }
            $h .= '<div style="border:1px solid rgba(128,128,128,.35);border-radius:8px;padding:12px 14px;margin-bottom:10px;"><strong>' . self::e($o['title']) . '</strong>'
                . '<p class="ic-hint" style="margin:4px 0 8px;">' . self::e($o['why']) . '</p>'
                . (!empty($o['one_way']) ? '<p class="ic-hint" style="margin:0 0 8px;"><strong>This cannot be undone.</strong> Sahdev still checks the site before and after, and a person is told when it answers worse.</p>' : '')
                . ($lines !== '' ? '<pre style="white-space:pre-wrap;max-height:180px;overflow:auto;margin-bottom:8px;">' . self::e($lines) . '</pre>' : '')
                . $form(['af_op' => 'apply', 'af_fix' => $o['fix'], 'af_expect' => $o['expect'], 'af_value' => $o['input']['value'] ?? '', 'af_directive' => $o['input']['directive'] ?? '',
                    'af_dir' => $o['input']['dir'] ?? '', 'af_command' => $o['input']['command'] ?? '', 'af_target' => $o['input']['target'] ?? ''],
                    '<button type="submit" class="ic-btn is-primary"' . $off . '>' . (!empty($o['one_way']) ? 'Do this now' : 'Apply this fix') . '</button>' . $ask) . '</div>';
        }

        $h .= '<h4 style="margin:18px 0 6px;">Other changes you can make</h4><div style="overflow-x:auto;"><table class="table table-condensed" style="max-width:820px;"><thead><tr><th>Setting</th><th>Now</th><th>Change to</th></tr></thead><tbody>';
        $rows = 0;
        if ($s['php'] && count($s['php']['versions']) > 1) {
            $options = '';
            foreach ($s['php']['versions'] as $v) {
                if ($v !== $s['php']['version']) {
                    $options .= '<option value="' . self::e($v) . '">' . self::e($v) . '</option>';
                }
            }
            $h .= '<tr><td><label for="sdvAfPhp">PHP version</label></td><td>' . self::e($s['php']['version']) . '</td><td>'
                . $form(['af_op' => 'apply', 'af_fix' => 'php_version', 'af_expect' => $s['php']['expect']],
                    '<select id="sdvAfPhp" name="af_value" class="form-control" style="max-width:160px;">' . $options . '</select> <button type="submit" class="ic-btn"' . $off . '>Change</button>' . $ask, 'display:flex;gap:8px;') . '</td></tr>';
            $rows++;
        }
        foreach ($s['directives'] as $name => $d) {
            $id = 'sdvAf' . preg_replace('/[^a-z]/', '', $name);
            $h .= '<tr><td><label for="' . $id . '">PHP ' . self::e($name) . '</label></td><td>' . self::e($d['value']) . '</td><td>'
                . $form(['af_op' => 'apply', 'af_fix' => 'php_ini', 'af_directive' => $name, 'af_expect' => $d['expect']],
                    '<input id="' . $id . '" type="text" name="af_value" class="form-control" style="max-width:160px;" placeholder="' . self::e($d['value']) . '" /> <button type="submit" class="ic-btn"' . $off . '>Change</button>' . $ask, 'display:flex;gap:8px;') . '</td></tr>';
            $rows++;
        }
        if ($s['https']) {
            $to = $s['https']['on'] ? '0' : '1';
            $h .= '<tr><td>Redirect to HTTPS</td><td>' . ($s['https']['on'] ? 'On' : 'Off') . '</td><td>'
                . ($to === '1' && !$s['https']['can'] ? '<span class="ic-hint">Not possible: the site has no valid certificate.</span>'
                    : $form(['af_op' => 'apply', 'af_fix' => 'https', 'af_value' => $to, 'af_expect' => $s['https']['expect']], '<button type="submit" class="ic-btn"' . $off . '>Switch ' . ($to === '1' ? 'on' : 'off') . '</button>' . $ask)) . '</td></tr>';
            $rows++;
        }
        $h .= ($rows === 0 ? '<tr><td colspan="3" class="ic-hint">The server did not list a setting Sahdev can change for this site.</td></tr>' : '') . '</tbody></table></div>';
        if ($s['failed']) {
            $h .= '<details><summary>What the server did not answer (' . count($s['failed']) . ')</summary><pre style="white-space:pre-wrap;">' . self::e(implode("\n", $s['failed'])) . '</pre></details>';
        }

        return $h . '</div></section>';
    }

    private static function change(array $c, callable $form): string
    {
        $buttons = '';
        if ($c['can_undo']) {
            $buttons = $form(['af_op' => 'undo', 'af_id' => $c['id']], '<button type="submit" class="ic-btn">Undo</button>');
        } elseif ($c['status'] === 'stuck') {
            $buttons = $form(['af_op' => 'restore', 'af_id' => $c['id']], '<button type="submit" class="ic-btn is-primary">Put the saved copy back</button>', 'margin-bottom:6px;')
                . $form(['af_op' => 'leave', 'af_id' => $c['id']], '<label class="ic-hint" style="display:block;font-weight:normal;"><input type="checkbox" name="af_sure" value="1" required /> '
                    . 'I looked at it myself. Delete the saved copy.</label><button type="submit" class="ic-btn">Close, leave it as it is now</button>');
        }
        $steps = '';
        foreach ($c['steps'] as $s) {
            $steps .= (!empty($s['ok']) ? 'OK      ' : 'NOT OK  ') . (string) ($s['name'] ?? '') . ((string) ($s['note'] ?? '') !== '' ? ' (' . $s['note'] . ')' : '') . "\n";
        }
        $state = AccountTransaction::STATUSES[$c['status']] ?? $c['status'];
        if ($c['can_undo']) {
            $state .= ', undo until ' . date('Y-m-d H:i', $c['undo_until']);
        }

        return '<tr><td style="white-space:nowrap;">' . self::e(date('Y-m-d H:i', $c['at'])) . '</td><td>' . self::e($c['domain']) . '<br><span class="ic-hint">' . self::e($c['account']) . '</span></td>'
            . '<td>' . self::e($c['label']) . ($steps !== '' ? '<details><summary class="ic-hint">Steps</summary><pre style="white-space:pre-wrap;">' . self::e($steps) . '</pre></details>' : '') . '</td>'
            . '<td><strong>' . self::e($state) . '</strong><br><span class="ic-hint">' . self::e($c['result']) . '</span></td><td>' . self::e($c['by']) . '</td><td>' . $buttons . '</td></tr>';
    }

    /** 6.9.38: what the shell look found, and a permissions fix for each file or folder others may write to. */
    private static function shell(array $s, callable $form, string $for): string
    {
        $ask = $for !== '' ? ' <button type="submit" name="af_op" value="offer" class="ic-btn">Ask the customer</button>' : '';
        $h = '<section class="ic-panel" style="margin-top:18px;"><div class="ic-panel-head"><h3><i class="fas fa-terminal" aria-hidden="true"></i> ' . self::e($s['host'])
            . ' through the customer\'s shell</h3></div><div class="ic-panel-body"><p style="margin-top:0;">Logged in as <strong>' . self::e($s['account']) . '</strong> on <strong>'
            . self::e($s['server']) . '</strong> with a key of Sahdev\'s, taken out again at the end (' . self::e((string) $s['seconds']) . ' seconds). Site folder: <code>' . self::e($s['root']) . '</code></p>';
        $h .= '<h4 style="margin:14px 0 6px;">Files and folders others may write to</h4>';
        if ($s['writable_error'] !== '') {
            $h .= '<p class="ic-hint">The list may not be complete: ' . self::e($s['writable_error']) . '</p>';
        }
        if (!$s['writable']) {
            $h .= '<p class="ic-hint">None in the site folder, four levels deep.</p>';
        } else {
            $h .= '<p class="ic-hint">cPanel\'s PHP refuses to run a file that others may write to, and the site answers 500. Sahdev takes that write access away: folders become 755, files 644 '
                . '(755 when the owner may run the file). Each change is checked against the site and can be undone for ' . AccountTransaction::UNDO_HOURS . ' hours.</p>'
                . '<div style="overflow-x:auto;"><table class="table table-condensed"><thead><tr><th>Path</th><th>Now</th><th>Becomes</th><th></th></tr></thead><tbody>';
            foreach ($s['writable'] as $w) {
                $h .= '<tr><td><code>' . self::e($w['path']) . '</code> (' . ($w['type'] === 'dir' ? 'folder' : 'file') . ')</td><td>' . self::e($w['mode']) . '</td><td>' . self::e($w['to']) . '</td><td>'
                    . $form(['af_op' => 'apply', 'af_fix' => 'mode', 'af_target' => $w['path'], 'af_value' => $w['to'], 'af_expect' => $w['expect']],
                        '<button type="submit" class="ic-btn is-primary">Apply this fix</button>' . $ask, 'display:inline-block;') . '</td></tr>';
            }
            $h .= '</tbody></table></div>' . ($s['more'] > 0 ? '<p class="ic-hint">' . (int) $s['more'] . ' more are not listed. Fix these first and look again.</p>' : '');
        }
        $h .= '<h4 style="margin:14px 0 6px;">What the shell showed</h4>';
        foreach ($s['items'] as $i) {
            $h .= '<details style="margin-bottom:6px;"><summary>' . ($i['ok'] ? '' : '<strong>Did not work:</strong> ') . self::e($i['title']) . '</summary>'
                . '<pre style="white-space:pre-wrap;max-height:260px;overflow:auto;">' . self::e($i['text']) . '</pre></details>';
        }

        return $h . '</div></section>';
    }

    /** 6.9.39: what the root helper read, a give-back for each file of root or nobody, and Stop for each process. */
    private static function helper(array $s, callable $form, string $for): string
    {
        $ask = $for !== '' ? ' <button type="submit" name="af_op" value="offer" class="ic-btn">Ask the customer</button>' : '';
        $h = '<section class="ic-panel" style="margin-top:18px;"><div class="ic-panel-head"><h3><i class="fas fa-user-shield" aria-hidden="true"></i> ' . self::e($s['host'])
            . ' through the root helper</h3></div><div class="ic-panel-body"><p style="margin-top:0;">About the account <strong>' . self::e($s['account']) . '</strong> on <strong>'
            . self::e($s['server']) . '</strong> only (' . self::e((string) $s['seconds']) . ' seconds).</p>';

        $h .= '<h4 style="margin:14px 0 6px;">Files and folders in the web folders the account does not own</h4>';
        if ($s['owners_error'] !== '') {
            $h .= '<p class="ic-hint">Could not list them: ' . self::e($s['owners_error']) . '</p>';
        } elseif (!$s['owners']) {
            $h .= '<p class="ic-hint">None: the account owns everything in its web folders.</p>';
        } else {
            $h .= '<p class="ic-hint">A file of root or nobody often makes the site answer 500 or stops the customer from changing it. Sahdev gives such a file or folder back to the account, '
                . 'checks the site and can undo it for ' . AccountTransaction::UNDO_HOURS . ' hours. Files of other users, setuid or setgid files and files with a second name are listed only.</p>'
                . '<div style="overflow-x:auto;"><table class="table table-condensed"><thead><tr><th>Path</th><th>Owner now</th><th>Permissions</th><th>Becomes</th><th></th></tr></thead><tbody>';
            foreach ($s['owners'] as $o) {
                $fix = $o['to'] !== '' ? $form(['af_op' => 'apply', 'af_fix' => 'owner', 'af_target' => $o['path'], 'af_value' => $o['to'], 'af_expect' => $o['expect']],
                    '<button type="submit" class="ic-btn is-primary">Apply this fix</button>' . $ask, 'display:inline-block;') : '<span class="ic-hint">for a person</span>';
                $h .= '<tr><td><code>' . self::e($o['path']) . '</code> (' . ($o['type'] === 'dir' ? 'folder' : 'file') . ')</td><td>' . self::e($o['owner']) . '</td><td>' . self::e($o['mode'])
                    . '</td><td>' . self::e($o['to'] !== '' ? $o['to'] : '-') . '</td><td>' . $fix . '</td></tr>';
            }
            $h .= '</tbody></table></div>' . ($s['owners_more'] ? '<p class="ic-hint">The list stops here; more may follow. Fix these first and look again.</p>' : '');
        }

        $h .= '<h4 style="margin:14px 0 6px;">Processes of the account</h4>';
        if (!$s['procs']) {
            $h .= '<p class="ic-hint">None running, or they could not be read (see below).</p>';
        } else {
            $h .= '<p class="ic-hint">Stopping a process cannot be undone: it is asked to end, and ended at once after 3 seconds if it does not. The site is checked before and after.</p>'
                . '<div style="overflow-x:auto;"><table class="table table-condensed"><thead><tr><th>Number</th><th>Command</th><th>CPU seconds</th><th>Running for</th><th>Memory</th><th></th></tr></thead><tbody>';
            foreach ($s['procs'] as $p) {
                $h .= '<tr><td>' . (int) $p['pid'] . '</td><td><code>' . self::e($p['command']) . '</code></td><td>' . (int) $p['cpu'] . '</td><td>' . self::e(self::duration((int) $p['seconds']))
                    . '</td><td>' . self::e(round($p['rss_kb'] / 1024, 1) . ' MB') . '</td><td>'
                    . $form(['af_op' => 'apply', 'af_fix' => 'proc_stop', 'af_target' => (string) $p['pid'], 'af_value' => $p['start'], 'af_expect' => hash('sha256', $p['pid'] . ':' . $p['start'])],
                        '<button type="submit" class="ic-btn">Stop</button>' . $ask, 'display:inline-block;') . '</td></tr>';
            }
            $h .= '</tbody></table></div>' . ($s['procs_more'] > 0 ? '<p class="ic-hint">' . (int) $s['procs_more'] . ' more are not listed.</p>' : '');
        }

        $h .= '<h4 style="margin:14px 0 6px;">What the root helper read</h4>';
        foreach ($s['items'] as $i) {
            $h .= '<details style="margin-bottom:6px;"><summary>' . ($i['ok'] ? '' : '<strong>Did not work:</strong> ') . self::e($i['title']) . '</summary>'
                . '<pre style="white-space:pre-wrap;max-height:260px;overflow:auto;">' . self::e($i['text']) . '</pre></details>';
        }

        return $h . '</div></section>';
    }

    private static function duration(int $s): string
    {
        return $s >= 86400 ? floor($s / 86400) . ' d' : ($s >= 3600 ? floor($s / 3600) . ' h' : ($s >= 60 ? floor($s / 60) . ' min' : $s . ' s'));
    }

    private static function e(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
    }
}
