<?php

namespace SahdevCloud\Lib;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

use WHMCS\Database\Capsule;

/**
 * Business reports: "Money to act on" (6.10.24). One list for everything the checks find: what, whose, how much,
 * why, and one next step. A finding is a note to staff; nothing here changes WHMCS's own records.
 *
 * States: open; done (staff fixed it: back to open when it is still found a week later); dismissed ("Not a
 * problem": never open again); cleared (the check no longer finds it; counted as fixed when it was open).
 */
final class BiFindings
{
    const GROUPS = ['server' => 'Server and billing match', 'billing' => 'Billing mistakes', 'lost' => 'Lost money',
        'risk' => 'Clients at risk', 'renewal' => 'Renewals to look after', 'winback' => 'Clients to win back', 'upgrade' => 'Upgrade chances'];
    /** The two lists of the page: "Money to act on" and, from 6.10.26, "Clients to act on". */
    const SCOPES = ['money' => ['server', 'billing', 'lost'], 'clients' => ['risk', 'renewal', 'winback', 'upgrade']];
    /** kind => the purpose of a message drafted for it (BiAi::draft). */
    const DRAFTS = ['risk_client' => 'risk', 'renew_due' => 'renewal', 'winback_client' => 'winback', 'up_usage' => 'upgrade', 'up_domain_only' => 'upgrade'];

    /** kind => group, title, next step */
    const KINDS = [
        'srv_unbilled' => ['server', 'On the server, not billed in WHMCS', 'Link the account to a service in WHMCS and bill it, or remove it from the server.'],
        'srv_billed_elsewhere' => ['server', 'On the server, probably billed under another service', 'Open the service and compare. If this account is an old copy, remove it from the server. If it is the one in use, correct the username or server of the service in WHMCS.'],
        'srv_after_cancel' => ['server', 'Cancelled in WHMCS, still on the server', 'Terminate the account on the server, or bill it again.'],
        'srv_missing' => ['server', 'Billed, but no account on the server', 'Check the server and username of the service in WHMCS. If the account is gone, create it again or stop billing.'],
        'srv_suspended_long' => ['server', 'Suspended and unpaid for months', 'Contact the client one last time, then terminate the service to free the space.'],
        'srv_bigger_plan' => ['server', 'Bigger package on the server than paid for', 'Move the account to the package it pays for, or upgrade the service in WHMCS.'],
        'bill_paid_missing' => ['billing', 'Marked Paid, but money is missing', 'Find the payment at the gateway and record it, or set the invoice back to Unpaid.'],
        'bill_covered_unpaid' => ['billing', 'Covered in full, still not Paid', 'Open the invoice and correct its status, so the client is not chased or suspended for money already paid.'],
        'bill_no_invoice' => ['billing', 'Payment on no invoice', 'Client\'s Transactions tab: link the payment to the invoice it paid.'],
        'bill_repeat_payment' => ['billing', 'Same payment recorded more than once', 'Check the gateway. If the client paid once, remove the extra transaction.'],
        'bill_repeat_credit' => ['billing', 'Credited more than the invoice total', 'Open the invoice and check that each credit note was meant.'],
        'bill_double_invoice' => ['billing', 'Same period invoiced twice', 'Cancel the extra invoice, or refund it if it was paid.'],
        'lost_not_invoiced' => ['lost', 'Active, but not invoiced', 'Check the next due date, then invoice it or cancel it.'],
        'lost_old_price' => ['lost', 'Clients on an old low price', 'Decide whether to move these clients to today\'s price.'],
        'lost_free' => ['lost', 'Active at no charge', 'Set a price and billing cycle, or choose "Not a problem" when it is meant to be free.'],
        'lost_no_followup' => ['lost', 'Overdue, and nobody followed up', 'Message or call the client about the unpaid invoices.'],
        'risk_client' => ['risk', 'May leave soon', 'Call or write to the client before the next invoice. Start with the first reason.'],
        'renew_due' => ['renewal', 'Yearly renewal coming up', 'Make sure the invoice reaches the client, and remind them a week before it is due.'],
        'winback_client' => ['winback', 'Former client worth a message', 'Check that the reason they left is fixed, then write to them.'],
        'up_usage' => ['upgrade', 'Close to the limit of the plan', 'Offer the next plan before the site runs out of room.'],
        'up_domain_only' => ['upgrade', 'Domains here, hosting somewhere else', 'Offer hosting for the domains they already keep with you.'],
    ];

    /** At most this many findings of one kind are kept (the biggest ones). */
    const PER_KIND = 500;
    /** A finding marked done that is still found after this many days is open again. */
    const DONE_GRACE_DAYS = 7;

    /**
     * What one check found for one kind, now. New ones open, known ones are refreshed, and open or done ones that
     * are no longer found become cleared. Clients in the skipped groups and amounts under the minimum are left out.
     *
     * @param array<int, array{ukey:string,client_id?:int,subject:string,amount?:float,currency_id?:int,per?:string,reasons?:array,links?:array,why?:array}> $found
     * @param array|null $scope key prefixes this run really looked at (for example one per server that answered).
     *                          Only findings under them can be cleared; null means the run looked at everything.
     * @param string $from where the check starts reading (a date, or an invoice number). A finding whose own "on"
     *                     value is before it only grew too old to be read: it is removed, not counted as fixed.
     * @param array<string, bool> $moved keys the same run found under another kind: removed, not counted as fixed.
     * @return array{new:int,open:int,cleared:int}
     */
    public static function sync(string $kind, array $found, ?array $scope = null, string $from = '', array $moved = []): array
    {
        if (!isset(self::KINDS[$kind])) {
            return ['new' => 0, 'open' => 0, 'cleared' => 0];
        }
        $settings = Bi::settings();
        $today = date('Y-m-d');
        $now = date('Y-m-d H:i:s');
        $found = self::withoutSkipped($found, $settings['skip_client_groups']);
        $rows = [];
        foreach ($found as $f) {
            $amount = round((float) ($f['amount'] ?? 0), 2);
            $currency = (int) ($f['currency_id'] ?? 0) ?: Bi::baseId();
            $per = in_array($f['per'] ?? '', ['month', 'once'], true) ? $f['per'] : '';
            $base = $per === '' ? 0.0 : round($amount / Bi::rateOn($currency, $today), 2);
            if ($per !== '' && $base < $settings['min_amount']) {
                continue;
            }
            $rows[substr((string) $f['ukey'], 0, 120)] = [
                'client_id' => (int) ($f['client_id'] ?? 0),
                'subject' => mb_substr((string) $f['subject'], 0, 255),
                'amount' => $per === '' ? 0 : $amount,
                'currency_id' => $currency,
                'per' => $per,
                'amount_base' => $base,
                'data' => json_encode(['reasons' => array_values((array) ($f['reasons'] ?? [])), 'links' => array_values((array) ($f['links'] ?? [])), 'why' => $f['why'] ?? null, 'on' => (string) ($f['on'] ?? '')]),
            ];
        }
        // Still found but outside the biggest PER_KIND: kept as it is, not counted as fixed.
        $stillFound = $rows;
        if (count($rows) > self::PER_KIND) {
            uasort($rows, function ($a, $b) { return $b['amount_base'] <=> $a['amount_base']; });
            Bi::set('more:' . $kind, count($rows) - self::PER_KIND);
            $rows = array_slice($rows, 0, self::PER_KIND, true);
        } else {
            Bi::set('more:' . $kind, 0);
        }

        $stats = ['new' => 0, 'open' => 0, 'cleared' => 0];
        $seen = [];
        $graceEnd = date('Y-m-d H:i:s', time() - self::DONE_GRACE_DAYS * 86400);
        foreach (Capsule::table(Bi::FINDINGS)->where('kind', $kind)->get() as $old) {
            $key = (string) $old->ukey;
            if (!isset($rows[$key])) {
                if (isset($stillFound[$key])) {
                    continue;
                }
                if (in_array($old->state, ['open', 'done'], true) && self::inScope($key, $scope)) {
                    // shortcut: something paid on the very day it grows too old is removed too, not counted; keep the paid state per finding if that ever matters.
                    if (isset($moved[$key]) || self::tooOld((string) (json_decode((string) $old->data, true)['on'] ?? ''), $from)) {
                        Capsule::table(Bi::FINDINGS)->where('id', $old->id)->delete();
                        continue;
                    }
                    Capsule::table(Bi::FINDINGS)->where('id', $old->id)->update(['state' => 'cleared', 'cleared_at' => $now, 'was_open' => $old->state === 'open' ? 1 : 0]);
                    $stats['cleared']++;
                }
                continue;
            }
            $seen[$key] = true;
            $update = $rows[$key] + ['last_seen' => $today];
            if ($old->state === 'cleared' || ($old->state === 'done' && (string) $old->state_at < $graceEnd)) {
                $update += ['state' => 'open', 'cleared_at' => null, 'state_at' => $now];
            }
            Capsule::table(Bi::FINDINGS)->where('id', $old->id)->update($update);
            $stats['open'] += in_array($update['state'] ?? $old->state, ['open'], true) ? 1 : 0;
        }
        $insert = [];
        foreach ($rows as $key => $row) {
            if (!isset($seen[$key])) {
                $insert[] = ['grp' => self::KINDS[$kind][0], 'kind' => $kind, 'ukey' => $key] + $row + ['state' => 'open', 'first_seen' => $today, 'last_seen' => $today, 'was_open' => 1];
            }
        }
        foreach (array_chunk($insert, 50) as $part) {
            Capsule::table(Bi::FINDINGS)->insert($part);
        }
        $stats['new'] = count($insert);
        $stats['open'] += count($insert);
        // History of what was fixed is kept for 90 days.
        Capsule::table(Bi::FINDINGS)->where('kind', $kind)->where('state', 'cleared')->where('cleared_at', '<', date('Y-m-d H:i:s', time() - 90 * 86400))->delete();

        return $stats;
    }

    private static function tooOld(string $on, string $from): bool
    {
        if ($on === '' || $from === '') {
            return false;
        }

        return is_numeric($from) ? (float) $on < (float) $from : strcmp($on, $from) < 0;
    }

    /**
     * Once, for findings cleared before 6.10.45: those that were not fixed (they grew too old to be read, or moved
     * to another kind) are removed, so "Fixed in 30 days" stops counting them.
     */
    public static function dropNotFixed(): void
    {
        $cleared = function (array $kinds) {
            return Capsule::table(Bi::FINDINGS)->whereIn('kind', $kinds)->where('state', 'cleared')->where('was_open', 1)->limit(5000)->get(['id', 'kind', 'ukey', 'client_id'])->all();
        };
        $drop = [];
        // Overdue with no follow-up: the client still owes on an unpaid invoice.
        $rows = $cleared(['lost_no_followup']);
        foreach (array_chunk($rows, 500) as $part) {
            $owing = array_flip(Capsule::table('tblinvoices as i')->where('i.status', 'Unpaid')->whereIn('i.userid', array_map(function ($r) { return (int) $r->client_id; }, $part))
                ->whereRaw('i.total - ' . Bi::paidSql() . ' > 0.005')->distinct()->pluck('i.userid')->all());
            foreach ($part as $r) {
                if (isset($owing[(int) $r->client_id])) {
                    $drop[] = (int) $r->id;
                }
            }
        }
        // Payment without an invoice: the payment still has none.
        $rows = $cleared(['bill_no_invoice']);
        foreach (array_chunk($rows, 500) as $part) {
            $ids = [];
            foreach ($part as $r) {
                $ids[(int) substr((string) $r->ukey, strlen('bill_no_invoice:'))] = (int) $r->id;
            }
            foreach (Capsule::table('tblaccounts')->whereIn('id', array_keys($ids))->where('invoiceid', 0)->pluck('id') as $id) {
                $drop[] = $ids[(int) $id];
            }
        }
        // Account on the server: it is listed under another of the three account kinds now.
        $trio = ['srv_unbilled', 'srv_billed_elsewhere', 'srv_after_cancel'];
        $listed = [];
        foreach (Capsule::table(Bi::FINDINGS)->whereIn('kind', $trio)->where('state', '<>', 'cleared')->pluck('ukey') as $key) {
            $listed[substr((string) $key, strpos((string) $key, ':') + 1)] = true;
        }
        foreach ($cleared($trio) as $r) {
            if (isset($listed[substr((string) $r->ukey, strlen((string) $r->kind) + 1)])) {
                $drop[] = (int) $r->id;
            }
        }
        foreach (array_chunk($drop, 500) as $part) {
            Capsule::table(Bi::FINDINGS)->whereIn('id', $part)->delete();
        }
    }

    private static function inScope(string $key, ?array $scope): bool
    {
        if ($scope === null) {
            return true;
        }
        foreach ($scope as $prefix) {
            if (strpos($key, (string) $prefix) === 0) {
                return true;
            }
        }

        return false;
    }

    public static function openCount(string $scope = 'money'): int
    {
        try {
            return (int) Capsule::table(Bi::FINDINGS)->where('state', 'open')->whereIn('grp', self::SCOPES[$scope] ?? self::SCOPES['money'])->count();
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /** The list for the pages (contract op "findings"). */
    public static function listFor(array $in): array
    {
        $state = in_array($in['state'] ?? '', ['open', 'done', 'dismissed', 'cleared'], true) ? (string) $in['state'] : 'open';
        // A request without a scope is the first list, "Money to act on" (what 6.10.24 clients ask for).
        $scope = isset(self::SCOPES[(string) ($in['scope'] ?? '')]) ? (string) $in['scope'] : 'money';
        $mine = self::SCOPES[$scope];
        $group = in_array((string) ($in['group'] ?? ''), $mine, true) ? (string) $in['group'] : '';
        $page = max(1, (int) ($in['page'] ?? 1));
        $per = max(1, min(50, (int) ($in['per_page'] ?? 25)));
        $display = (int) ($in['currency'] ?? 0);
        if (!isset(Bi::currencies()[$display])) {
            $display = Bi::baseId();
        }

        $open = Capsule::table(Bi::FINDINGS)->where('state', 'open')->groupBy('grp')->selectRaw('grp, COUNT(*) AS n')->pluck('n', 'grp')->all();
        $groups = [];
        foreach ($mine as $key) {
            $groups[] = ['key' => $key, 'title' => self::GROUPS[$key], 'open' => (int) ($open[$key] ?? 0)];
        }

        $query = Capsule::table(Bi::FINDINGS)->where('state', $state)->whereIn('grp', $group !== '' ? [$group] : $mine);
        $total = (clone $query)->count();
        $rows = $query->orderBy('amount_base', 'desc')->orderBy('id')->offset(($page - 1) * $per)->limit($per)->get()->all();
        $names = BiReports::clientNames(array_map(function ($r) { return (int) $r->client_id; }, $rows));
        $admins = self::adminNames(array_map(function ($r) { return (int) $r->admin_id; }, $rows));
        $items = [];
        foreach ($rows as $row) {
            $items[] = self::item($row, $names, $admins);
        }

        $notes = [];
        foreach (self::KINDS as $kind => $def) {
            $more = in_array($def[0], $mine, true) ? (int) Bi::get('more:' . $kind, 0) : 0;
            if ($more > 0) {
                $notes[] = number_format($more) . ' more of "' . self::KINDS[$kind][1] . '" are not listed: the ' . self::PER_KIND . ' biggest are shown first.';
            }
        }

        if ($scope === 'money' && ($group === '' || $group === 'server')) {
            foreach ((array) Bi::get('server_notes', []) as $line) {
                $notes[] = (string) $line;
            }
        }

        return ['status' => 'success', 'v' => 1, 'summary' => self::summary($display, $scope), 'groups' => $groups, 'state' => $state, 'group' => $group,
            'scope' => $scope, 'total' => $total, 'page' => $page, 'per_page' => $per, 'items' => $items, 'notes' => $notes];
    }

    /** Open findings of one list added up in one currency at today's rate, and what was fixed in the last 30 days. */
    public static function summary(int $display, string $scope = 'money'): array
    {
        $today = date('Y-m-d');
        $groups = self::SCOPES[$scope] ?? self::SCOPES['money'];
        $sum = function ($query) use ($display, $today, $groups) {
            $out = ['count' => 0, 'month' => 0.0, 'once' => 0.0];
            foreach ($query->whereIn('grp', $groups)->groupBy('currency_id', 'per')->selectRaw('currency_id, per, COUNT(*) AS n, SUM(amount) AS total')->get() as $r) {
                $out['count'] += (int) $r->n;
                if (isset($out[$r->per])) {
                    $out[$r->per] += (float) $r->total / Bi::rateOn((int) $r->currency_id, $today) * Bi::rateOn($display, $today);
                }
            }

            return $out;
        };
        $open = $sum(Capsule::table(Bi::FINDINGS)->where('state', 'open'));
        $fixed = $sum(Capsule::table(Bi::FINDINGS)->where('state', 'cleared')->where('was_open', 1)->where('cleared_at', '>=', date('Y-m-d H:i:s', time() - 30 * 86400)));

        // The list of clients names its own tiles; a page without these words uses those of "Money to act on".
        $labels = $scope === 'clients'
            ? ['monthly_sub' => 'what these clients pay or could add', 'once_sub' => 'renewals that are coming up']
            : [];

        return [
            'labels' => (object) $labels,
            'open' => $open['count'],
            'monthly' => Bi::cell($open['month'], $display),
            'once' => Bi::cell($open['once'], $display),
            'fixed' => ['count' => $fixed['count'], 'monthly' => Bi::cell($fixed['month'], $display), 'once' => Bi::cell($fixed['once'], $display), 'days' => 30],
            'checked_at' => (string) Bi::get('checks_at', ''),
        ];
    }

    /** Staff sets a finding to open, done or dismissed, with an optional note. */
    public static function set(int $id, string $state, string $note, int $adminId): array
    {
        if (!in_array($state, ['open', 'done', 'dismissed'], true)) {
            return ['status' => 'error', 'code' => 'bad_request', 'message' => 'Unknown state.'];
        }
        $row = Capsule::table(Bi::FINDINGS)->where('id', $id)->first();
        if (!$row) {
            return ['status' => 'error', 'code' => 'bad_request', 'message' => 'This finding no longer exists.'];
        }
        Capsule::table(Bi::FINDINGS)->where('id', $id)->update(['state' => $state, 'note' => mb_substr(trim($note), 0, 500), 'admin_id' => $adminId,
            'state_at' => date('Y-m-d H:i:s'), 'cleared_at' => null]);
        $row = Capsule::table(Bi::FINDINGS)->where('id', $id)->first();

        return ['status' => 'success', 'v' => 1, 'item' => self::item($row, BiReports::clientNames([(int) $row->client_id]), self::adminNames([(int) $row->admin_id]))];
    }

    private static $canDraft = null;

    private static function canDraft(): bool
    {
        if (self::$canDraft === null) {
            self::$canDraft = BiAi::enabled();
        }

        return self::$canDraft;
    }

    /** Forgets what one request remembered (tests, and a settings change in the same request). */
    public static function reset(): void
    {
        self::$canDraft = null;
    }

    private static function item($row, array $names, array $admins): array
    {
        $kind = self::KINDS[(string) $row->kind] ?? ['', (string) $row->kind, ''];
        $data = json_decode((string) $row->data, true) ?: [];
        $per = (string) $row->per;

        return [
            'id' => (int) $row->id,
            'group' => (string) $row->grp,
            'kind' => (string) $row->kind,
            'title' => $kind[1],
            'client' => (int) $row->client_id > 0 ? BiReports::clientCell((int) $row->client_id, $names) : null,
            'subject' => (string) $row->subject,
            'amount' => $per === '' ? ['d' => '', 'v' => 0, 'per' => ''] : Bi::cell((float) $row->amount, (int) $row->currency_id, ['per' => $per]),
            'reasons' => array_values((array) ($data['reasons'] ?? [])),
            'next' => $kind[2],
            'links' => array_values((array) ($data['links'] ?? [])),
            'why' => $data['why'] ?? null,
            'state' => (string) $row->state,
            'first_seen' => substr((string) $row->first_seen, 0, 10),
            'last_seen' => substr((string) $row->last_seen, 0, 10),
            'note' => (string) ($row->note ?? ''),
            'by' => (int) $row->admin_id > 0 ? ($admins[(int) $row->admin_id] ?? 'Staff') : '',
            'can_set' => $row->state !== 'cleared',
            // 6.10.26: what became of it (a renewal that was paid or not), and whether a message can be drafted for it.
            'outcome' => isset($data['outcome']['d']) ? ['d' => (string) $data['outcome']['d'], 'tone' => (string) ($data['outcome']['tone'] ?? 'muted')] : null,
            // Offered only while AI can write one: with AI off in Settings, or no connection to Sahdev Cloud, no button.
            'draft' => isset(self::DRAFTS[(string) $row->kind]) && $row->state !== 'cleared' && (int) $row->client_id > 0 && self::canDraft(),
        ];
    }

    /** One finding as it is stored, for the code that drafts a message about it. */
    public static function row(int $id)
    {
        return Capsule::table(Bi::FINDINGS)->where('id', $id)->first();
    }

    /** Saves what became of a finding (shown on its row). */
    public static function outcome(int $id, string $text, string $tone): void
    {
        $row = self::row($id);
        if ($row) {
            $data = json_decode((string) $row->data, true) ?: [];
            $data['outcome'] = ['d' => mb_substr($text, 0, 160), 'tone' => $tone];
            Capsule::table(Bi::FINDINGS)->where('id', $id)->update(['data' => json_encode($data)]);
        }
    }

    private static function adminNames(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if (!$ids) {
            return [];
        }
        $out = [];
        foreach (Capsule::table('tbladmins')->whereIn('id', $ids)->get(['id', 'firstname', 'lastname', 'username']) as $a) {
            $name = trim($a->firstname . ' ' . $a->lastname);
            $out[(int) $a->id] = $name !== '' ? $name : (string) $a->username;
        }

        return $out;
    }

    /** Findings of clients in the groups the owner chose to skip (staff, test accounts) are dropped. */
    private static function withoutSkipped(array $found, array $skipGroups): array
    {
        if (!$skipGroups || !$found) {
            return $found;
        }
        $ids = array_values(array_unique(array_filter(array_map(function ($f) { return (int) ($f['client_id'] ?? 0); }, $found))));
        $skip = [];
        foreach (array_chunk($ids, 500) as $part) {
            foreach (Capsule::table('tblclients')->whereIn('id', $part)->whereIn('groupid', $skipGroups)->pluck('id') as $id) {
                $skip[(int) $id] = true;
            }
        }

        return array_values(array_filter($found, function ($f) use ($skip) { return !isset($skip[(int) ($f['client_id'] ?? 0)]); }));
    }
}
