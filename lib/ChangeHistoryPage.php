<?php

namespace SahdevCloud\Lib;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

use WHMCS\Database\Capsule;

/**
 * 6.10.39, staff: Addons > Sahdev > Hosting changes (AdminController::account_changes, which checks the right and the
 * token): every change in a hosting account with search, Undo and Redo, the raw record behind it (ChangeHistory::details),
 * and the changes offered to clients. ticketPanel() is the short list in the Sahdev panel of a ticket.
 * The client's own page is AccountProposalsPage; it never calls this class.
 */
final class ChangeHistoryPage
{
    const URL = 'addonmodules.php?module=sahdevcloud&action=account_changes';
    const STATES = ['kept' => 'Can be undone', 'undone' => 'Undone', 'closed' => 'Undo time over', 'done' => 'Done, no undo', 'failed' => 'Not changed',
        'stuck' => 'Needs a person', 'open' => 'Running now'];
    const DAYS = [7 => 'Last 7 days', 30 => 'Last 30 days', 90 => 'Last 90 days'];
    const PILLS = ['kept' => 'is-ok', 'done' => 'is-ok', 'closed' => 'is-ok', 'failed' => 'is-bad', 'stuck' => 'is-bad', 'open' => 'is-warn', 'undoing' => 'is-warn'];
    const PER = 20;

    /** The buttons of this page and of the short list on Site fixes. @return array AccountTransaction::run()'s shape, or [] */
    public static function handle(array $post, int $adminId): array
    {
        $op = (string) ($post['af_op'] ?? '');
        $id = (int) ($post['af_id'] ?? 0);
        $actor = ['admin_id' => $adminId, 'via' => 'site_fixes'];
        if ($op === 'undo') {
            return AccountTransaction::undoAs($actor, $id);
        }
        if ($op === 'redo') {
            return AccountTransaction::redoAs($actor, $id);
        }
        if ($op === 'leave' && empty($post['af_sure'])) {
            return ['ok' => false, 'status' => 'refused', 'id' => 0, 'message' => 'Tick the box first: closing deletes the saved copy for good.', 'steps' => []];
        }
        if ($op === 'restore' || $op === 'leave') {
            return AccountTransaction::resolve($id, $op, AccountProposals::adminActor($adminId));
        }
        if ($op === 'run_proposal') {
            return AccountProposals::staffRun($id, $adminId);
        }
        if ($op === 'withdraw') {
            $r = AccountProposals::withdraw($id, $adminId);

            return ['ok' => !empty($r['ok']), 'status' => !empty($r['ok']) ? 'closed' : 'refused', 'id' => 0, 'message' => (string) $r['message'], 'steps' => []];
        }

        return [];
    }

    /** @param array $get q, state, who, days, ticket, p, change, offer, tab */
    public static function render(array $get, string $csrf, array $result = []): string
    {
        AccountTransaction::ensureSchema();
        AccountProposals::ensureSchema();
        ChangeHistory::ensureSchema();
        $get = array_filter(array_map(static function ($v) { return is_scalar($v) ? trim((string) $v) : ''; }, $get), 'strlen');
        $offers = ($get['tab'] ?? '') === 'offers';
        $h = IncidentCenterPage::assets() . self::style() . '<div class="sdv-ic sdv-ch"><div class="ic-head"><div><h2 class="ic-title">Hosting changes</h2>'
            . '<p class="ic-hint" style="margin:6px 0 0;">Every change Sahdev made in a customer\'s hosting account: what, who approved it, the ticket, and the record behind it. A change can be undone, and made again, for '
            . AccountTransaction::UNDO_HOURS . ' hours; after that it stays here as a record.</p></div></div>';
        if ($result) {
            $h .= AccountFixesPage::result($result);
        }
        $stuck = AccountTransaction::entries(['state' => 'stuck', 'per_page' => 1])['total'];
        $waiting = count(array_filter(AccountProposals::forStaff(50), static function ($p) { return $p->status === 'waiting'; }));
        $h .= self::alerts($stuck, $waiting);
        $h .= '<nav class="ic-tabs" aria-label="Hosting changes"><a href="' . self::e(self::URL) . '"' . ($offers ? '' : ' aria-current="page"') . '>Changes</a>'
            . '<a href="' . self::e(self::URL . '&tab=offers') . '"' . ($offers ? ' aria-current="page"' : '') . '>Offers to clients' . ($waiting ? ' <span class="ic-count is-warn">' . $waiting . '</span>' : '') . '</a></nav>';
        if ((int) ($get['change'] ?? 0) > 0) {
            $h .= self::detail((int) $get['change'], 0, $get, $csrf);
        } elseif ((int) ($get['offer'] ?? 0) > 0) {
            $h .= self::detail(0, (int) $get['offer'], $get, $csrf);
        }

        return $h . ($offers ? self::offers($get, $csrf) : self::changes($get, $csrf)) . '</div>';
    }

    /** What waits for a person; also on Site fixes. */
    public static function alerts(int $stuck, int $waiting): string
    {
        $line = static function (string $text, string $link, string $label) {
            return '<div class="ic-notice is-bad" role="alert"><i class="fas fa-exclamation-circle" aria-hidden="true"></i><span>' . $text . ' <a href="' . self::e(self::URL . $link) . '">' . $label . '</a></span></div>';
        };

        return ($stuck > 0 ? $line($stuck . ' change' . ($stuck === 1 ? ' needs' : 's need') . ' a person: Sahdev could not put the original back or could not tell what state it is in.', '&state=stuck', 'Show') : '')
            . ($waiting > 0 ? $line($waiting . ' change' . ($waiting === 1 ? ' is approved by the client and waits' : 's are approved by the client and wait') . ' for staff to start.', '&tab=offers', 'Show') : '');
    }

    // ------------------------------------------------------------------ lists

    private static function changes(array $get, string $csrf): string
    {
        $page = max(1, (int) ($get['p'] ?? 1));
        $list = AccountTransaction::entries(['q' => $get['q'] ?? '', 'state' => $get['state'] ?? '', 'who' => $get['who'] ?? '', 'days' => $get['days'] ?? 0,
            'ticket_id' => $get['ticket'] ?? 0, 'page' => $page, 'per_page' => self::PER]);
        $h = '<section class="ic-panel"><div class="ic-panel-head"><h3><i class="fas fa-history" aria-hidden="true"></i> Changes <span class="ic-meta">' . $list['total'] . '</span></h3></div><div class="ic-panel-body">'
            . '<form method="get" action="addonmodules.php" class="ch-find" role="search"><input type="hidden" name="module" value="sahdevcloud"><input type="hidden" name="action" value="account_changes">'
            . '<div class="ic-field ch-q"><label for="chQ">Search</label><input id="chQ" class="form-control" type="text" name="q" value="' . self::e($get['q'] ?? '') . '" placeholder="Site, ticket number, client, cPanel account, change or #number"></div>'
            . self::pick('state', 'State', ['' => 'All states'] + self::STATES, $get) . self::pick('who', 'Approved by', ['' => 'Everybody', 'customer' => 'The client, with the PIN', 'staff' => 'Staff'], $get)
            . self::pick('days', 'When', ['' => 'Any time'] + self::DAYS, $get)
            . '<button type="submit" class="ic-btn is-primary">Search</button>'
            . (array_intersect_key($get, ['q' => 1, 'state' => 1, 'who' => 1, 'days' => 1, 'ticket' => 1]) ? '<a class="ic-btn is-quiet" href="' . self::e(self::URL) . '">Clear</a>' : '') . '</form>'
            . ((int) ($get['ticket'] ?? 0) > 0 ? '<p class="ic-hint">Only the changes of ticket ' . self::ticket((int) $get['ticket']) . '.</p>' : '');
        $h .= self::table($list['entries'], $csrf, $get, count($get) > 0 ? 'No change matches this search.' : 'Sahdev has not changed anything in a hosting account yet.');
        $pages = (int) ceil($list['total'] / self::PER);
        if ($pages > 1) {
            $h .= '<nav class="ic-actions" aria-label="Pages" style="margin-top:12px;">' . ($page > 1 ? '<a class="ic-btn is-sm" href="' . self::e(self::url(['p' => $page - 1] + $get)) . '">Newer</a>' : '')
                . '<span class="ic-muted">Page ' . $page . ' of ' . $pages . '</span>' . ($page < $pages ? '<a class="ic-btn is-sm" href="' . self::e(self::url(['p' => $page + 1] + $get)) . '">Older</a>' : '') . '</nav>';
        }

        return $h . '</div></section>';
    }

    /** Changes as a table, for this page and the short list on Site fixes. */
    public static function table(array $entries, string $csrf, array $get = [], string $empty = 'Sahdev has not changed anything in a hosting account yet.'): string
    {
        if (!$entries) {
            return '<div class="ic-empty" style="padding:16px;">' . self::e($empty) . '</div>';
        }
        $rows = '';
        foreach ($entries as $c) {
            $rows .= '<tr' . ((int) ($get['change'] ?? 0) === $c['id'] ? ' class="ch-on"' : '') . '><td class="ic-mono">#' . $c['id'] . '<br>' . date('Y-m-d H:i', $c['at']) . '</td><td>' . self::e($c['domain']) . '<div class="ic-hint ic-mono">' . self::e($c['account']) . '</div></td>'
                . '<td style="min-width:200px;"><a href="' . self::e(self::url(['change' => $c['id']] + array_diff_key($get, ['offer' => 1]))) . '#sdv-change">' . self::e($c['label']) . '</a><div class="ic-hint">' . self::e($c['by']) . ', ' . self::e($c['via_text']) . '</div></td>'
                . '<td>' . ($c['ticket_id'] ? self::ticket($c['ticket_id']) : '<span class="ic-muted">None</span>') . '</td><td>' . self::state($c) . '</td><td style="min-width:150px;white-space:normal;">' . self::buttons($c, $csrf, $get) . '</td></tr>';
        }

        // The hidden heading is placed absolutely: without a positioned box it leaves the scroll area and widens the whole page.
        return '<div style="overflow-x:auto;position:relative;"><table class="table table-condensed"><thead><tr><th>Number, time</th><th>Site</th><th>Change</th><th>Ticket</th><th>State</th><th><span class="sr-only">Undo or redo</span></th></tr></thead><tbody>' . $rows . '</tbody></table></div>';
    }

    private static function state(array $c): string
    {
        $more = $c['can_undo'] ? 'Undo until ' . date('Y-m-d H:i', $c['undo_until']) . ' (' . ChangeHistory::left($c['undo_until']) . ' left)'
            : ($c['can_redo'] ? 'Redo until ' . date('Y-m-d H:i', $c['undo_until']) . ' (' . ChangeHistory::left($c['undo_until']) . ' left)'
            : ($c['redone_as'] ? 'Made again as #' . $c['redone_as'] : ($c['redo_of'] ? 'Again, after #' . $c['redo_of'] : '')));

        return '<span class="ic-pill ' . (self::PILLS[$c['status']] ?? '') . '">' . self::e(AccountTransaction::STATUSES[$c['status']] ?? $c['status']) . '</span>'
            . ($c['undone_by'] !== '' && $c['status'] === 'undone' ? '<div class="ic-hint">by ' . self::e($c['undone_by']) . '</div>' : '') . ($more !== '' ? '<div class="ic-hint">' . self::e($more) . '</div>' : '');
    }

    private static function buttons(array $c, string $csrf, array $get): string
    {
        $h = $c['can_undo'] ? self::form($csrf, $get, 'undo', $c['id'], '<button type="submit" class="ic-btn is-sm">Undo</button>') : '';
        $h .= $c['can_redo'] ? self::form($csrf, $get, 'redo', $c['id'], '<button type="submit" class="ic-btn is-sm">Redo</button>') : '';
        if ($c['status'] === 'stuck') {
            $h .= ($c['kind'] !== 'mcp' ? self::form($csrf, $get, 'restore', $c['id'], '<button type="submit" class="ic-btn is-sm">Put the saved copy back</button>') : '')
                . self::form($csrf, $get, 'leave', $c['id'], '<label class="ic-hint" style="display:block;font-weight:normal;"><input type="checkbox" name="af_sure" value="1" required> I checked the site. Delete the saved copy.</label>'
                    . '<button type="submit" class="ic-btn is-sm" style="white-space:normal;height:auto;">Close, leave it as it is now</button>');
        }

        return $h;
    }

    /** Changes offered to clients: those approved and waiting for staff first. */
    private static function offers(array $get, string $csrf): string
    {
        $rows = '';
        foreach (AccountProposals::forStaff(50) as $p) {
            $id = (int) $p->id;
            $rows .= '<tr><td class="ic-mono">' . date('Y-m-d H:i', (int) $p->created_at) . '</td><td>' . self::e((string) $p->domain) . '</td><td class="ch-what"><a href="' . self::e(self::url(['tab' => 'offers', 'offer' => $id])) . '#sdv-change">' . self::e((string) $p->label) . '</a></td><td>'
                . ((int) $p->ticket_id > 0 ? self::ticket((int) $p->ticket_id) : ((string) $p->chat_uuid !== '' ? 'Chat' : 'Client area')) . '</td><td>'
                . self::e(AccountProposals::STATUSES[$p->status] ?? (string) $p->status) . ((string) $p->result !== '' ? '<div class="ic-hint">' . self::e((string) $p->result) . '</div>' : '') . '</td><td>'
                . self::e((string) $p->approved_by) . '</td><td>' . ($p->status === 'waiting' ? self::form($csrf, $get, 'run_proposal', $id, '<button type="submit" class="ic-btn is-sm is-primary">Start it now</button>') : '')
                . (in_array($p->status, ['offered', 'waiting'], true) ? self::form($csrf, $get, 'withdraw', $id, '<button type="submit" class="ic-btn is-sm">Withdraw</button>') : '') . '</td></tr>';
        }

        return '<section class="ic-panel"><div class="ic-panel-head"><h3><i class="fas fa-user-check" aria-hidden="true"></i> Offers to clients</h3></div><div class="ic-panel-body">'
            . ($rows === '' ? '<div class="ic-empty" style="padding:16px;">No change has been offered to a client yet.</div>'
                : '<div style="overflow-x:auto;"><table class="table table-condensed"><thead><tr><th>Offered</th><th>Site</th><th>Change</th><th>Where</th><th>State</th><th>Approved by</th><th></th></tr></thead><tbody>' . $rows . '</tbody></table></div>')
            . '</div></section>';
    }

    // ------------------------------------------------------------------ one change

    /** One change, or one offer nothing was made from yet, with everything kept about it. */
    private static function detail(int $opId, int $offerId, array $get, string $csrf): string
    {
        $c = $opId > 0 ? AccountTransaction::entry($opId) : null;
        $op = $c ? Capsule::table(AccountTransaction::TABLE)->where('id', $opId)->first() : null;
        $offer = Capsule::table(AccountProposals::TABLE)->where('id', $c ? $c['proposal_id'] : $offerId)->first();
        if (!$c && !$offer) {
            return '<div class="ic-notice is-bad" role="status"><span>There is no such change.</span></div>';
        }
        $clientId = (int) ($c ? $c['client_id'] : $offer->client_id);
        $client = $clientId > 0 ? Capsule::table('tblclients')->where('id', $clientId)->first(['firstname', 'lastname', 'companyname']) : null;
        $facts = ['Site' => self::e((string) ($c ? $c['domain'] : $offer->domain)),
            'Client' => $client ? '<a href="clientssummary.php?userid=' . $clientId . '">' . self::e(html_entity_decode(trim($client->firstname . ' ' . $client->lastname) . ($client->companyname ? ' (' . $client->companyname . ')' : ''), ENT_QUOTES, 'UTF-8')) . '</a>' : '',
            'Hosting account' => $c ? self::e($c['account'] . ($c['server'] !== '' ? ' on ' . $c['server'] : '')) : '',
            'Ticket' => ($t = $c ? $c['ticket_id'] : (int) $offer->ticket_id) ? self::ticket($t) : '', 'Made by' => $c ? self::e($c['by']) : '', 'Asked in' => $c ? self::e($c['via_text']) : '',
            'Result' => self::e($c ? $c['result'] : (string) $offer->result)];
        $h = '<section class="ic-panel" id="sdv-change" style="margin-bottom:16px;"><div class="ic-panel-head"><h3>' . ($c ? '#' . $c['id'] . ' ' : '') . self::e($c ? $c['label'] : (string) $offer->label) . '</h3>'
            . '<a class="ic-btn is-sm is-quiet" href="' . self::e(self::url(array_diff_key($get, ['change' => 1, 'offer' => 1]))) . '">Close</a></div><div class="ic-panel-body"><dl class="ch-facts">';
        foreach (array_filter($facts, 'strlen') as $name => $value) {
            $h .= '<div><dt>' . $name . '</dt><dd>' . $value . '</dd></div>';
        }
        $h .= '<div><dt>State</dt><dd>' . ($c ? self::state($c) : self::e(AccountProposals::STATUSES[$offer->status] ?? (string) $offer->status)) . '</dd></div></dl>'
            . ($c ? '<div class="ic-actions">' . self::buttons($c, $csrf, $get) . '</div>' : '');

        $kept = ChangeHistory::details($offer ? (int) $offer->id : 0, $opId);
        $h .= self::block('Approval and history', self::trail($offer, $op), true);
        foreach ($kept as $k) {
            if ($k['kind'] === 'look') {
                $h .= self::block('Before the change: what Sahdev checked and found', self::look($k['data']), true);
            }
        }
        // 6.10.40: the same view the client approves from, not the AI's summary of it.
        $steps = $offer ? ChangeSteps::html(ChangeSteps::of((string) $offer->fix, $offer->input)) : '';
        if ($steps !== '') {
            $h .= self::block($c ? 'What was approved, as the client saw it' : 'What will change, as the client sees it', $steps, true);
        }
        if (!$c && (string) $offer->input !== '' && $offer->input !== '[]') {
            $h .= self::block('What is offered: tool and inputs', self::raw(ChangeHistory::mask((array) json_decode((string) $offer->input, true))));
        }
        foreach ($kept as $k) {
            if ($k['kind'] === 'run' || $k['kind'] === 'undo' || $k['kind'] === 'redo') {
                $d = $k['data'];
                $title = ['run' => 'The change: tool, inputs and the server\'s answer', 'undo' => 'Undo: Sahdev Cloud\'s answer', 'redo' => 'Redo: Sahdev Cloud\'s answer'][$k['kind']];
                $h .= self::block($title, ($k['kind'] === 'run' ? '<h5>Tool</h5><p class="ic-mono">' . self::e((string) ($d['tool'] ?? '')) . '</p><h5>Inputs</h5>' . self::raw($d['input'] ?? []) : '')
                    . '<h5>Answer, ' . date('Y-m-d H:i:s', $k['at']) . '</h5>' . self::raw($d['answer'] ?? []));
            }
        }
        if ($op) {
            $h .= self::block('Steps of the change', self::steps($op));
        }
        foreach ($kept as $k) {
            if ($k['kind'] === 'check') {
                $h .= self::block('After the change: what Sahdev checked and found', self::look($k['data']), true);
            }
        }
        if ($offer && ((string) ($offer->said_before ?? '') !== '' || (string) ($offer->said_after ?? '') !== '')) {
            $h .= self::block('What the client was told', ((string) ($offer->said_before ?? '') !== '' ? '<h5>With the offer</h5><div class="ch-text">' . self::e((string) $offer->said_before) . '</div>' : '')
                . ((string) ($offer->said_after ?? '') !== '' ? '<h5>After the change</h5><div class="ch-text">' . self::e((string) $offer->said_after) . '</div>' : ''));
        }

        return $h . '<p class="ic-hint" style="margin-top:12px;">' . ($kept ? 'Only staff see this. Passwords and keys are hidden, long texts are cut. The record behind a change is deleted after ' . ChangeHistory::KEEP_DAYS . ' days; the change itself stays in the list.'
            : 'There is no detailed record for this one: it was made before version 6.10.39, or the record is older than ' . ChangeHistory::KEEP_DAYS . ' days.') . '</p></div></section>';
    }

    /** Offer, approval, undo and redo in the order they happened. */
    private static function trail($offer, $op): string
    {
        $events = [];
        $from = $offer ? [$offer] : [];
        if ($op) {
            foreach (Capsule::table(AccountProposals::TABLE)->where('undo_of', (int) $op->id)->orderBy('id')->limit(20)->get() as $p) {
                $from[] = $p;
            }
            $events[] = [(int) $op->opened_at, 'Change made by ' . $op->approved_by];
            foreach ((array) json_decode((string) $op->steps, true) as $s) {
                if (!empty($s['ev'])) {
                    $events[] = [(int) $s['at'], (string) $s['name']];
                }
            }
        }
        foreach ($from as $p) {
            foreach ((array) json_decode((string) $p->events, true) as $e) {
                $events[] = [(int) ($e['at'] ?? 0), ((int) $p->undo_of > 0 ? ($p->fix === 'redo' ? 'Redo: ' : 'Undo: ') : '') . ($e['what'] ?? '')];
            }
        }
        usort($events, static function ($a, $b) { return $a[0] <=> $b[0]; });
        $h = '';
        foreach ($events as [$at, $what]) {
            $h .= '<li><span class="ic-mono">' . date('Y-m-d H:i:s', $at) . '</span> ' . self::e($what) . '</li>';
        }

        return '<ol class="ch-trail">' . $h . '</ol>';
    }

    /** TicketAgent::investigate()'s detail: the findings, then each round with its checks. */
    private static function look(array $d): string
    {
        $h = '<div class="ch-text">' . self::e(trim((string) ($d['findings'] ?? '')) ?: 'No findings were written.') . '</div>';
        if (!empty($d['reply_problems'])) {
            $h .= '<h5>The check of the reply found</h5><ul><li>' . implode('</li><li>', array_map([self::class, 'e'], array_map('strval', (array) $d['reply_problems']))) . '</li></ul>';
        }
        $n = 0;
        $checks = '';
        foreach ((array) ($d['rounds'] ?? []) as $round) {
            if (trim((string) ($round['said'] ?? '')) !== '') {
                $checks .= '<div class="ch-text ch-said">' . self::e((string) $round['said']) . '</div>';
            }
            foreach ((array) ($round['calls'] ?? []) as $call) {
                $input = (array) ($call['input'] ?? []);
                $checks .= '<details><summary>' . (++$n) . '. <span class="ic-mono">' . self::e(trim(($call['tool'] ?? '') . ' ' . (is_scalar($input['tool'] ?? null) ? $input['tool'] : ''))) . '</span></summary><h5>Inputs</h5>'
                    . self::raw($input) . '<h5>Answer</h5>' . self::raw($call['answer'] ?? '') . '</details>';
            }
        }

        return $h . ($checks !== '' ? '<h5>The checks, with what Sahdev thought in between</h5>' . $checks : '')
            . '<p class="ic-hint" style="margin-top:10px;">' . self::e(implode(', ', array_filter([(string) ($d['model'] ?? ''), number_format((int) ($d['tokens'] ?? 0)) . ' tokens',
                !empty($d['credits']) ? '$' . rtrim(number_format((float) $d['credits'], 4), '0') : '', (int) ($d['seconds'] ?? 0) . ' s']))) . '</p>';
    }

    private static function steps($op): string
    {
        $h = '';
        foreach ((array) json_decode((string) $op->steps, true) as $s) {
            $h .= empty($s['ev']) ? '<li><strong>' . (!empty($s['ok']) ? 'OK' : 'NOT OK') . '</strong> ' . self::e((string) ($s['name'] ?? '')) . (($s['note'] ?? '') !== '' ? ': ' . self::e((string) $s['note']) : '') . '</li>' : '';
        }
        $target = (array) json_decode((string) $op->target, true);

        return ($h !== '' ? '<ol>' . $h . '</ol>' : '')
            . ($op->check_before !== null ? '<p>The site before and after, from 0 (no answer) to 4 (fine): ' . (int) $op->check_before . ' and ' . ($op->check_after !== null ? (int) $op->check_after : 'not read') . '.</p>' : '')
            . '<h5>Target</h5>' . self::raw(ChangeHistory::mask($target));
    }

    // ------------------------------------------------------------------ the ticket page

    /** The changes of one ticket for its Sahdev panel, '' when there are none. $mayOpen: this admin may open the page with the record. */
    public static function ticketPanel(int $ticketId, bool $mayOpen): string
    {
        $entries = AccountTransaction::entries(['ticket_id' => $ticketId, 'per_page' => 10])['entries'];
        $rows = '';
        $line = static function (string $label, string $url, string $tone, string $state, string $hint) use ($mayOpen) {
            return '<li style="padding:8px 0;border-top:1px solid var(--sdv-border,#e4dbcb);"><div>' . ($mayOpen ? '<a href="' . self::e($url) . '">' . self::e($label) . '</a>' : self::e($label)) . '</div>'
                . '<div style="font-size:12px;margin-top:3px;"><span class="label label-' . $tone . '">' . self::e($state) . '</span> <span class="text-muted">' . self::e($hint) . '</span></div></li>';
        };
        foreach (Capsule::schema()->hasTable(AccountProposals::TABLE) ? Capsule::table(AccountProposals::TABLE)->where('ticket_id', $ticketId)->whereIn('status', ['offered', 'waiting', 'approved', 'running'])->orderBy('id', 'desc')->limit(5)->get() : [] as $p) {
            $rows .= $line((string) $p->label, self::URL . '&tab=offers&offer=' . (int) $p->id . '#sdv-change', 'warning', AccountProposals::STATUSES[$p->status],
                $p->status === 'offered' ? 'Offer ends ' . date('Y-m-d H:i', (int) $p->expires_at) : '');
        }
        $tones = ['is-ok' => 'success', 'is-bad' => 'danger', 'is-warn' => 'warning'];
        foreach ($entries as $c) {
            $rows .= $line($c['label'], self::URL . '&ticket=' . $ticketId . '&change=' . $c['id'] . '#sdv-change', $tones[self::PILLS[$c['status']] ?? ''] ?? 'default', AccountTransaction::STATUSES[$c['status']] ?? $c['status'],
                date('Y-m-d H:i', $c['at']) . ', ' . $c['by'] . ($c['can_undo'] ? ', undo for ' . ChangeHistory::left($c['undo_until']) : ($c['can_redo'] ? ', redo for ' . ChangeHistory::left($c['undo_until']) : '')));
        }

        return $rows === '' ? '' : '<section id="sahdev-changes" class="panel panel-default" style="margin-bottom:14px;"><div class="panel-heading"><h4 class="panel-title" style="margin:0;font-size:14px;font-weight:700;">'
            . '<i class="fas fa-history" aria-hidden="true" style="margin-right:6px;"></i>Hosting changes of this ticket</h4></div><div class="panel-body" style="padding:4px 14px 8px;"><ul class="list-unstyled" style="margin:0;">' . $rows . '</ul></div></section>';
    }

    // ------------------------------------------------------------------ markup

    /** @param array $get the list as it is now, so a button comes back to it */
    private static function form(string $csrf, array $get, string $op, int $id, string $inner): string
    {
        return '<form method="post" action="' . self::e(self::url($get)) . '" style="display:inline-block;margin:0 6px 4px 0;"><input type="hidden" name="token" value="' . self::e($csrf) . '"><input type="hidden" name="af_op" value="' . $op . '">'
            . '<input type="hidden" name="af_id" value="' . $id . '">' . $inner . '</form>';
    }

    private static function url(array $get): string
    {
        $get = array_intersect_key($get, ['q' => 1, 'state' => 1, 'who' => 1, 'days' => 1, 'ticket' => 1, 'p' => 1, 'change' => 1, 'offer' => 1, 'tab' => 1]);

        return self::URL . ($get ? '&' . http_build_query($get) : '');
    }

    private static function pick(string $name, string $label, array $options, array $get): string
    {
        $h = '';
        foreach ($options as $value => $text) {
            $h .= '<option value="' . $value . '"' . ((string) ($get[$name] ?? '') === (string) $value ? ' selected' : '') . '>' . self::e($text) . '</option>';
        }

        return '<div class="ic-field"><label for="ch-' . $name . '">' . $label . '</label><select id="ch-' . $name . '" name="' . $name . '" class="form-control">' . $h . '</select></div>';
    }

    private static function ticket(int $id): string
    {
        static $tid = [];
        $tid[$id] = $tid[$id] ?? (string) Capsule::table('tbltickets')->where('id', $id)->value('tid');

        return $tid[$id] !== '' ? '<a class="ic-mono" href="supporttickets.php?action=view&amp;id=' . $id . '">#' . self::e($tid[$id]) . '</a>' : 'Deleted ticket';
    }

    private static function block(string $title, string $body, bool $open = false): string
    {
        return '<details class="ch-block"' . ($open ? ' open' : '') . '><summary>' . $title . '</summary>' . $body . '</details>';
    }

    private static function raw($value): string
    {
        // An answer that is JSON text itself is easier to read as lines.
        $json = is_string($value) ? json_decode($value, true) : $value;

        return '<pre class="ch-raw">' . self::e(is_array($json) ? str_replace(['\n', '\t'], ["\n", '    '], (string) json_encode($json, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) : (string) $value) . '</pre>';
    }

    private static function style(): string
    {
        return '<style>.sdv-ch .ch-find{display:flex;flex-wrap:wrap;gap:10px;align-items:flex-end;margin:0 0 14px}.sdv-ch .ch-find .ic-field{margin:0}.sdv-ch .ch-q{flex:1 1 280px}'
            . '.sdv-ch td .ic-hint{margin:2px 0 0}.sdv-ch tr.ch-on td{background:var(--ic-hover)}'
            . '.sdv-ch .ch-facts{display:grid;grid-template-columns:repeat(auto-fit,minmax(190px,1fr));gap:12px 20px;margin:0 0 14px}.sdv-ch .ch-facts dt{font-size:12.5px;font-weight:600;color:var(--ic-mute)}.sdv-ch .ch-facts dd{margin:0;overflow-wrap:anywhere}'
            . '.sdv-ch .ch-block{border-top:1px solid var(--ic-line);padding:12px 0}.sdv-ch summary{cursor:pointer;font-weight:600}.sdv-ch .ch-block>summary{font-size:14.5px}.sdv-ch .ch-block[open]>summary{margin-bottom:8px}'
            . '.sdv-ch details details{margin:6px 0}.sdv-ch h5{margin:12px 0 4px;font-size:12.5px;font-weight:600;color:var(--ic-mute)}.sdv-ch .ch-text{white-space:pre-wrap;overflow-wrap:anywhere;max-width:85ch}.sdv-ch .ch-said{margin:10px 0 4px;color:var(--ic-mute)}'
            . '.sdv-ch .ch-raw{white-space:pre-wrap;overflow-wrap:anywhere;max-height:420px;overflow:auto;margin:0;padding:10px 12px;border:1px solid var(--ic-line);border-radius:10px;background:var(--ic-sand);color:var(--ic-fg);font-family:var(--ic-mono);font-size:12px}'
            . '.sdv-ch .ch-trail{list-style:none;padding:0;margin:0}.sdv-ch .ch-trail li{padding:3px 0}' . ChangeSteps::css('.sdv-ch') . '</style>';
    }

    private static function e(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
    }
}
