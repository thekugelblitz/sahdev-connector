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
        $by = 'admin ' . $adminId;
        $out = ['survey' => null, 'result' => null, 'domain' => $domain, 'path' => $path];
        if ($op === 'apply') {
            $out['result'] = AccountFixes::apply($domain, (string) ($post['af_fix'] ?? ''), ['value' => (string) ($post['af_value'] ?? ''),
                'directive' => (string) ($post['af_directive'] ?? ''), 'dir' => (string) ($post['af_dir'] ?? ''), 'command' => (string) ($post['af_command'] ?? ''),
                'target' => (string) ($post['af_target'] ?? ''),
                'expect' => (string) ($post['af_expect'] ?? '')], $by, $path);
        } elseif ($op === 'undo') {
            $out['result'] = AccountTransaction::undo((int) ($post['af_id'] ?? 0), $by);
        } elseif ($op === 'leave' && empty($post['af_sure'])) {
            $out['result'] = ['ok' => false, 'status' => 'refused', 'id' => 0, 'message' => 'Tick the box first: closing deletes the saved copy for good.', 'steps' => []];
        } elseif ($op === 'restore' || $op === 'leave') {
            $out['result'] = AccountTransaction::resolve((int) ($post['af_id'] ?? 0), $op, $by);
        }
        if ($domain !== '' && ($op === 'look' || $op === 'apply')) {
            $out['survey'] = AccountFixes::survey($domain, $path);
        }

        return $out;
    }

    /** @param array $ctx action_url and tools_url (escaped), csrf (token), survey, result, domain, path */
    public static function render(array $ctx): string
    {
        AccountTransaction::ensureSchema();
        $url = (string) $ctx['action_url'];
        $token = self::e((string) $ctx['csrf']);
        $survey = $ctx['survey'] ?? null;
        $domain = (string) ($ctx['domain'] ?? '');
        $path = (string) ($ctx['path'] ?? '/');
        $form = static function (array $fields, string $inner, string $style = '') use ($url, $token, $domain, $path) {
            $h = '<form method="post" action="' . $url . '"' . ($style !== '' ? ' style="' . $style . '"' : '') . '><input type="hidden" name="token" value="' . $token . '" />';
            foreach ($fields + ['af_domain' => $domain, 'af_path' => $path] as $k => $v) {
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

        $h .= '<section class="ic-panel"><div class="ic-panel-head"><h3><i class="fas fa-search" aria-hidden="true"></i> Look at a site</h3></div><div class="ic-panel-body">'
            . '<form method="post" action="' . $url . '" style="display:flex;gap:8px;flex-wrap:wrap;align-items:flex-end;"><input type="hidden" name="token" value="' . $token . '" /><input type="hidden" name="af_op" value="look" />'
            . '<div class="ic-field" style="margin:0;"><label for="sdvAfDomain">Main domain of the hosting service</label><input id="sdvAfDomain" type="text" name="af_domain" class="form-control" style="min-width:260px;" placeholder="example.com" value="' . self::e($domain) . '" /></div>'
            . '<div class="ic-field" style="margin:0;"><label for="sdvAfPath">Page to check before and after</label><input id="sdvAfPath" type="text" name="af_path" class="form-control" style="max-width:200px;" value="' . self::e($path) . '" /></div>'
            . '<button type="submit" class="ic-btn is-primary">Look for fixes</button></form>'
            . '<p class="ic-hint" style="margin-top:8px;">Looking changes nothing. The page to check is the one that shows the problem, for example / or /shop/.</p></div></section>';

        if (is_array($survey) && !empty($survey['error'])) {
            $h .= '<div class="ic-notice is-bad" role="status"><i class="fas fa-exclamation-circle" aria-hidden="true"></i><span>' . self::e($survey['error']) . '</span></div>';
        } elseif (is_array($survey)) {
            $h .= self::survey($survey, $form, (string) ($ctx['tools_url'] ?? ''));
        }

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

        return $h . '</div></section></div>';
    }

    /** What one apply, undo or decision did: its message and each step. */
    private static function result(array $r): string
    {
        $good = in_array($r['status'], ['kept', 'undone', 'closed', 'done'], true) && ($r['status'] !== 'undone' || !empty($r['ok']));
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

    private static function survey(array $s, callable $form, string $toolsUrl): string
    {
        $off = $s['ready'] ? '' : ' disabled';
        $h = '<section class="ic-panel" style="margin-top:18px;"><div class="ic-panel-head"><h3><i class="fas fa-globe" aria-hidden="true"></i> ' . self::e($s['host']) . '</h3></div><div class="ic-panel-body">'
            . '<p style="margin-top:0;">cPanel account <strong>' . self::e($s['account']) . '</strong> on server <strong>' . self::e($s['server']) . '</strong>. Checked page: <code>' . self::e($s['url']) . '</code></p>';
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
                    '<button type="submit" class="ic-btn is-primary"' . $off . '>' . (!empty($o['one_way']) ? 'Do this now' : 'Apply this fix') . '</button>') . '</div>';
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
                    '<select id="sdvAfPhp" name="af_value" class="form-control" style="max-width:160px;">' . $options . '</select> <button type="submit" class="ic-btn"' . $off . '>Change</button>', 'display:flex;gap:8px;') . '</td></tr>';
            $rows++;
        }
        foreach ($s['directives'] as $name => $d) {
            $id = 'sdvAf' . preg_replace('/[^a-z]/', '', $name);
            $h .= '<tr><td><label for="' . $id . '">PHP ' . self::e($name) . '</label></td><td>' . self::e($d['value']) . '</td><td>'
                . $form(['af_op' => 'apply', 'af_fix' => 'php_ini', 'af_directive' => $name, 'af_expect' => $d['expect']],
                    '<input id="' . $id . '" type="text" name="af_value" class="form-control" style="max-width:160px;" placeholder="' . self::e($d['value']) . '" /> <button type="submit" class="ic-btn"' . $off . '>Change</button>', 'display:flex;gap:8px;') . '</td></tr>';
            $rows++;
        }
        if ($s['https']) {
            $to = $s['https']['on'] ? '0' : '1';
            $h .= '<tr><td>Redirect to HTTPS</td><td>' . ($s['https']['on'] ? 'On' : 'Off') . '</td><td>'
                . ($to === '1' && !$s['https']['can'] ? '<span class="ic-hint">Not possible: the site has no valid certificate.</span>'
                    : $form(['af_op' => 'apply', 'af_fix' => 'https', 'af_value' => $to, 'af_expect' => $s['https']['expect']], '<button type="submit" class="ic-btn"' . $off . '>Switch ' . ($to === '1' ? 'on' : 'off') . '</button>')) . '</td></tr>';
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

    private static function e(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
    }
}
