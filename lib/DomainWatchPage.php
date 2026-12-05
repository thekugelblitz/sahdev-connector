<?php

namespace SahdevCloud\Lib;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

require_once __DIR__ . '/DomainWatch.php';
require_once __DIR__ . '/MobileAccess.php';

/**
 * 6.9.0: Addons > Sahdev > Domain renewal watch (AdminController::domain_watch). Lists DomainWatch entries with
 * filters, the three statuses, notes and the explicit staff actions. Every form posts dw_op (never "action", which
 * routes the addon) to the same page; AdminController checks the permission and CSRF before handle().
 */
final class DomainWatchPage
{
    /** @return array{ok:bool,message:string} */
    public static function handle(array $post, int $adminId, bool $canSettings): array
    {
        $op = (string) ($post['dw_op'] ?? '');
        if ($op === 'settings') {
            if (!$canSettings) {
                return ['ok' => false, 'message' => 'Only staff who manage Sahdev settings can change this.'];
            }
            DomainWatch::saveSettings(!empty($post['dw_enabled']), (int) ($post['dw_grace'] ?? DomainWatch::DEFAULT_GRACE_HOURS), (int) ($post['dw_digest'] ?? DomainWatch::DEFAULT_DIGEST_HOUR));

            return ['ok' => true, 'message' => 'Domain renewal watch settings saved.'];
        }
        if ($op === 'scan') {
            $r = DomainWatch::scan();

            return ['ok' => true, 'message' => "Checked {$r['candidates']} paid domain" . ($r['candidates'] === 1 ? '' : 's') . " ({$r['lookups']} registry lookups): {$r['found']} not right yet."];
        }

        return DomainWatch::act($adminId, (int) ($post['dw_id'] ?? 0), $op, [
            'status' => (string) ($post['dw_status'] ?? ''), 'note' => (string) ($post['dw_note'] ?? ''), 'deptid' => (int) ($post['dw_deptid'] ?? 0),
            'subject' => (string) ($post['dw_subject'] ?? ''), 'message' => (string) ($post['dw_message'] ?? ''),
        ]);
    }

    /**
     * @param array $ctx action_url (escaped), csrf (token), filter (status, reason, search), flash (handle() result or null),
     *                   can_registrar, can_ticket, can_settings
     */
    public static function render(array $ctx): string
    {
        DomainWatch::ensureSchema();
        $url = (string) $ctx['action_url'];
        $f = (array) $ctx['filter'];
        $status = isset(DomainWatch::STATUSES[$f['status'] ?? '']) || ($f['status'] ?? '') === 'all' ? (string) $f['status'] : 'investigate';
        try {
            $entries = DomainWatch::entries(['status' => $status, 'reason' => $f['reason'] ?? '', 'search' => $f['search'] ?? '']);
            $counts = DomainWatch::counts();
        } catch (\Throwable $e) {
            return '<div class="alert alert-warning">Domain renewal watch is not available yet: ' . self::e($e->getMessage()) . '</div>';
        }
        $state = DomainWatch::state();
        $token = self::e((string) $ctx['csrf']);
        $hidden = function (array $fields) use ($token) {
            $h = '<input type="hidden" name="token" value="' . $token . '" />';
            foreach ($fields as $k => $v) {
                $h .= '<input type="hidden" name="' . self::e($k) . '" value="' . self::e((string) $v) . '" />';
            }

            return $h;
        };

        // The Incident Center stylesheet (autoloaded in WHMCS), so the page looks like its neighbour in the menu.
        $h = (class_exists(__NAMESPACE__ . '\IncidentCenterPage') ? IncidentCenterPage::assets() : '') . '<div class="sdv-ic sdv-dw">';
        $h .= '<div class="ic-head"><div><h2 class="ic-title">Domain renewal watch</h2>'
            . '<p class="ic-hint" style="margin:6px 0 0;max-width:760px;">Domains a client has paid to register, renew or transfer that are not right at the registrar yet, '
            . 'for example because the registrar account ran out of credit. Sahdev only flags them here: nothing changes until you choose. '
            . (DomainWatch::enabled() ? 'Last check: ' . (empty($state['scanned_at']) ? 'not yet' : self::e(date('Y-m-d H:i', (int) $state['scanned_at']))) . '.' : '<strong>The check is turned off.</strong>')
            . '</p></div><form method="post" action="' . $url . '" class="ic-actions">' . $hidden(['dw_op' => 'scan'])
            . '<button type="submit" class="ic-btn"><i class="fas fa-sync" aria-hidden="true"></i> Check now</button></form></div>';
        if (!empty($ctx['flash'])) {
            $ok = !empty($ctx['flash']['ok']);
            $h .= '<div class="ic-notice ' . ($ok ? 'is-ok' : 'is-bad') . '" role="status"><i class="fas fa-' . ($ok ? 'check-circle' : 'exclamation-circle') . '" aria-hidden="true"></i><span>'
                . self::e((string) $ctx['flash']['message']) . '</span></div>';
        }

        // Status tabs, reason filter and search (links and a small script: no form field named "action").
        $tabs = DomainWatch::STATUSES + ['all' => 'All'];
        $h .= '<nav aria-label="Domain renewal watch"><ul class="ic-tabs">';
        foreach ($tabs as $key => $label) {
            $n = $key === 'all' ? array_sum($counts) : (int) ($counts[$key] ?? 0);
            $h .= '<li><a href="' . $url . '&amp;dw_status=' . $key . '"' . ($key === $status ? ' aria-current="page"' : '') . '>' . self::e($label)
                . ($n > 0 ? ' <span class="ic-count' . ($key === 'investigate' ? ' is-warn' : '') . '">' . $n . '</span>' : '') . '</a></li>';
        }
        $h .= '</ul></nav>';
        $reasonOptions = '<option value="">Every reason</option>';
        foreach (DomainWatch::REASONS as $key => $label) {
            $reasonOptions .= '<option value="' . $key . '"' . (($f['reason'] ?? '') === $key ? ' selected' : '') . '>' . self::e($label) . '</option>';
        }
        $h .= '<div class="ic-toolbar" style="display:flex;gap:8px;flex-wrap:wrap;margin:12px 0;">'
            . '<label class="sr-only" for="sdvDwReason">Reason</label><select id="sdvDwReason" class="form-control" style="max-width:320px;">' . $reasonOptions . '</select>'
            . '<label class="sr-only" for="sdvDwSearch">Domain</label><input id="sdvDwSearch" type="search" class="form-control" style="max-width:260px;" placeholder="Find a domain" value="' . self::e((string) ($f['search'] ?? '')) . '" />'
            . '<button type="button" class="ic-btn" id="sdvDwFind">Find</button></div>'
            . '<script>(function(){var base=' . json_encode(html_entity_decode($url, ENT_QUOTES, 'UTF-8') . '&dw_status=' . $status, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES) . ';'
            . 'function go(){location.href=base+"&dw_reason="+encodeURIComponent(document.getElementById("sdvDwReason").value)+"&dw_q="+encodeURIComponent(document.getElementById("sdvDwSearch").value);}'
            . 'document.getElementById("sdvDwReason").addEventListener("change",go);document.getElementById("sdvDwFind").addEventListener("click",go);'
            . 'document.getElementById("sdvDwSearch").addEventListener("keydown",function(e){if(e.key==="Enter"){e.preventDefault();go();}});})();</script>';

        if (!$entries) {
            $h .= '<div class="ic-empty" style="padding:24px;">' . ($status === 'investigate' ? 'Nothing to look at: every paid domain checked so far is right at the registrar.' : 'No entries here.') . '</div>';
        }
        $departments = !empty($ctx['can_ticket']) ? DomainWatch::departments() : [];
        foreach ($entries as $e) {
            $h .= self::entry($e, $url, $hidden, $ctx, $departments);
        }

        if (!empty($ctx['can_settings'])) {
            $hours = '';
            for ($i = -1; $i <= 23; $i++) {
                $hours .= '<option value="' . $i . '"' . (DomainWatch::digestHour() === $i ? ' selected' : '') . '>' . ($i < 0 ? 'Off' : sprintf('%02d:00', $i)) . '</option>';
            }
            $h .= '<section class="ic-panel" style="margin-top:18px;"><div class="ic-panel-head"><h3><i class="fas fa-cog" aria-hidden="true"></i> Settings</h3></div><div class="ic-panel-body">'
                . '<form method="post" action="' . $url . '">' . $hidden(['dw_op' => 'settings'])
                . '<label class="ic-checkline"><input type="checkbox" name="dw_enabled" value="1"' . (DomainWatch::enabled() ? ' checked' : '') . ' /> Check paid domains every hour</label>'
                . '<div class="ic-field" style="margin-top:10px;"><label for="sdvDwGrace">Wait this many hours after the payment before a domain counts as late</label>'
                . '<input id="sdvDwGrace" type="number" min="1" max="720" name="dw_grace" class="form-control" style="max-width:120px;" value="' . DomainWatch::graceHours() . '" />'
                . '<p class="ic-hint">Transfers always get at least 7 days.</p></div>'
                . '<div class="ic-field"><label for="sdvDwDigest">Daily phone summary (WHMCS server time) to staff with Incident access</label>'
                . '<select id="sdvDwDigest" name="dw_digest" class="form-control" style="max-width:120px;">' . $hours . '</select>'
                . '<p class="ic-hint">Sent only when something is waiting, and not to staff marked Away in the app.</p></div>'
                . '<button type="submit" class="ic-btn is-primary">Save</button></form></div></section>';
        }

        return $h . '</div>';
    }

    private static function entry(array $e, string $url, callable $hidden, array $ctx, array $departments): string
    {
        $ev = $e['evidence'];
        $tone = ['investigate' => 'is-warn', 'false_positive' => '', 'resolved' => 'is-ok'][$e['status']] ?? '';
        $facts = [
            'Client' => '<a href="clientssummary.php?userid=' . $e['client_id'] . '">' . self::e($e['client_name']) . '</a>',
            'Paid' => self::e(ucfirst($e['kind'])) . ' · invoice <a href="invoices.php?action=edit&amp;id=' . $e['invoice_id'] . '">#' . $e['invoice_id'] . '</a>' . (!empty($ev['paid_at']) ? ' · ' . self::e($ev['paid_at']) : ''),
            'WHMCS' => self::e(($ev['whmcs_status'] ?? '?') . ' · expires ' . ($ev['whmcs_expiry'] ?? 'not set') . ' · next due ' . ($ev['next_due'] ?? 'not set'))
                . (!empty($ev['registrar']) ? ' · ' . self::e($ev['registrar']) : ''),
        ];
        if (!empty($ev['registry'])) {
            $facts['Registry'] = self::e(strtoupper((string) $ev['registry']) . ': ' . ((int) ($ev['registry_code'] ?? 0) === 404 ? 'not registered' : 'registered, expires ' . ($ev['registry_expiry'] ?? 'unknown')));
        }
        if (!empty($ev['registrar_message'])) {
            $facts['Registrar said'] = self::e((string) $ev['registrar_message']);
        }
        $kv = '';
        foreach ($facts as $k => $v) {
            $kv .= '<div><dt>' . self::e($k) . '</dt><dd>' . $v . '</dd></div>';
        }

        $h = '<article class="ic-card" style="margin-bottom:12px;"><div class="ic-card-head" style="display:flex;justify-content:space-between;gap:10px;flex-wrap:wrap;">'
            . '<div><strong class="ic-mono">' . self::e($e['domain']) . '</strong> <span class="ic-pill">' . self::e($e['reason_label']) . '</span></div>'
            . '<div><span class="ic-pill ' . $tone . '">' . self::e($e['status_label']) . '</span> '
            . ($e['problem_now'] ? '<span class="ic-pill is-warn">Still seen</span>' : '<span class="ic-pill is-ok">Looks right at the last check</span>') . '</div></div>'
            . '<div class="ic-card-body"><dl class="ic-kv">' . $kv . '</dl>';
        if ($e['note'] !== '') {
            $h .= '<p class="ic-hint" style="margin:8px 0 0;"><i class="fas fa-sticky-note" aria-hidden="true"></i> ' . nl2br(self::e($e['note'])) . '</p>';
        }
        $h .= '<p class="ic-muted" style="margin:6px 0 0;font-size:12px;">First seen ' . self::e($e['first_seen_at'])
            . ($e['changed_by'] !== '' ? ' · last change by ' . self::e($e['changed_by']) . ' at ' . self::e($e['changed_at']) : '') . '</p></div>';

        // Status, note, then the actions that reach WHMCS or the registrar.
        $h .= '<div class="ic-card-foot" style="display:flex;flex-direction:column;gap:10px;">';
        $h .= '<form method="post" action="' . $url . '" style="display:flex;gap:6px;flex-wrap:wrap;align-items:flex-start;">' . $hidden(['dw_op' => 'status', 'dw_id' => $e['id']])
            . '<label class="sr-only" for="sdvDwNote' . $e['id'] . '">Note</label><input id="sdvDwNote' . $e['id'] . '" name="dw_note" class="form-control" style="flex:1 1 260px;" maxlength="2000" placeholder="Note (optional): what you found or did" />';
        foreach (DomainWatch::STATUSES as $key => $label) {
            $h .= '<button type="submit" name="dw_status" value="' . $key . '" class="ic-btn' . ($key === $e['status'] ? ' is-primary" aria-pressed="true' : '') . '">' . self::e($label) . '</button>';
        }
        $h .= '</form>';

        $links = '<a class="ic-btn" href="clientsdomains.php?userid=' . $e['client_id'] . '&amp;id=' . $e['domain_id'] . '"><i class="fas fa-globe" aria-hidden="true"></i> Open domain</a>'
            . '<a class="ic-btn" href="invoices.php?action=edit&amp;id=' . $e['invoice_id'] . '"><i class="fas fa-file-invoice" aria-hidden="true"></i> Open invoice</a>';
        $buttons = '';
        if (!empty($ctx['can_registrar'])) {
            $retry = ['register' => 'register', 'renew' => 'renew'][$e['kind']] ?? null;
            if ($retry) {
                $warn = "Send the {$retry} of {$e['domain']} to the registrar now? This uses your registrar balance.";
                $buttons .= '<form method="post" action="' . $url . '" onsubmit="return confirm(' . self::e(json_encode($warn)) . ');">' . $hidden(['dw_op' => $retry, 'dw_id' => $e['id']])
                    . '<button type="submit" class="ic-btn is-danger"><i class="fas fa-redo" aria-hidden="true"></i> Retry ' . $retry . '</button></form>';
            }
            $buttons .= '<form method="post" action="' . $url . '">' . $hidden(['dw_op' => 'sync', 'dw_id' => $e['id']])
                . '<button type="submit" class="ic-btn"><i class="fas fa-exchange-alt" aria-hidden="true"></i> Sync from registrar</button></form>';
        }
        $h .= '<div style="display:flex;gap:6px;flex-wrap:wrap;">' . $links . $buttons . '</div>';

        if ($departments) {
            $draft = DomainWatch::ticketDraft($e);
            $opts = '';
            foreach ($departments as $d) {
                $opts .= '<option value="' . $d['id'] . '">' . self::e($d['name']) . '</option>';
            }
            $h .= '<details><summary>Open a ticket to the client</summary><form method="post" action="' . $url . '" style="display:grid;gap:6px;margin-top:8px;max-width:680px;">'
                . $hidden(['dw_op' => 'ticket', 'dw_id' => $e['id']])
                . '<label for="sdvDwDept' . $e['id'] . '">Department</label><select id="sdvDwDept' . $e['id'] . '" name="dw_deptid" class="form-control">' . $opts . '</select>'
                . '<label for="sdvDwSubj' . $e['id'] . '">Subject</label><input id="sdvDwSubj' . $e['id'] . '" name="dw_subject" class="form-control" maxlength="200" value="' . self::e($draft['subject']) . '" />'
                . '<label for="sdvDwMsg' . $e['id'] . '">Message</label><textarea id="sdvDwMsg' . $e['id'] . '" name="dw_message" class="form-control" rows="5">' . self::e($draft['message']) . '</textarea>'
                . '<div><button type="submit" class="ic-btn is-primary">Open ticket</button></div></form></details>';
        }
        if ($e['history']) {
            $h .= '<details><summary>History</summary><ul class="ic-timeline" style="margin-top:8px;">';
            foreach ($e['history'] as $ev2) {
                $h .= '<li><span class="ic-muted">' . self::e((string) ($ev2['at'] ?? '')) . ' · ' . self::e((string) ($ev2['by'] ?? '')) . '</span> ' . self::e((string) ($ev2['what'] ?? '')) . '</li>';
            }
            $h .= '</ul></details>';
        }

        return $h . '</div></article>';
    }

    private static function e(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
    }
}
