<?php

namespace SahdevCloud\Lib;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

use WHMCS\Database\Capsule;

/**
 * Business reports: the nightly checks behind "Money to act on" (6.10.24).
 *
 *  - Server and billing match: the cPanel account lists Sahdev already reads (ServerTelemetryService) against
 *    WHMCS's services.
 *  - Billing mistake watch: the rules of Copilot's billing trace (BillingTrace), run over every client at once.
 *  - Lost money finder: active items nobody invoices, prices under today's list, overdue invoices with no contact.
 *
 * Every check only reads WHMCS, in set-based queries bounded by a date or an id range, and hands what it found
 * to BiFindings::sync. A check that fails is skipped and leaves its findings as they were.
 */
final class BiChecks
{
    const STEPS = ['server', 'suspended', 'paidMissing', 'covered', 'payments', 'doubleInvoice', 'notInvoiced', 'prices', 'followUp'];

    /** A server reading older than this is not compared (its findings stay as they are). */
    const SERVER_FRESH_HOURS = 48;
    /** Invoice ids read per query in the "marked Paid" scan. */
    const INVOICE_WINDOW = 20000;

    const LIVE = ['Active', 'Suspended', 'Pending', 'Completed'];
    const ENDED = ['Cancelled', 'Terminated', 'Fraud'];
    const OPEN_INVOICE = ['Unpaid', 'Payment Pending', 'Collections', 'Draft'];

    private static $prices = null;
    private static $products = null;

    /**
     * The next checks, until $deadline.
     *
     * @param array|null $state where the last tick stopped
     * @return array{0:array,1:bool} the state to keep, and whether every check has run
     */
    public static function tick($state, float $deadline): array
    {
        $state = is_array($state) ? $state : ['i' => 0, 'cursor' => 0];
        while ($state['i'] < count(self::STEPS) && microtime(true) < $deadline) {
            $step = self::STEPS[$state['i']];
            try {
                $more = (bool) self::{$step}($state, $deadline);
            } catch (\Throwable $e) {
                ModuleLogger::warning('Bi.check', $step . ': ' . $e->getMessage(), null);
                $more = false;
            }
            if (!$more) {
                $state['i']++;
                $state['cursor'] = 0;
            }
        }

        return [$state, $state['i'] >= count(self::STEPS)];
    }

    // ── Server and billing match ──────────────────────────────────────────────────────────────────────

    private static function server(array &$state, float $deadline): bool
    {
        $found = ['srv_unbilled' => [], 'srv_billed_elsewhere' => [], 'srv_after_cancel' => [], 'srv_missing' => [], 'srv_bigger_plan' => []];
        $scope = ['srv_unbilled' => [], 'srv_billed_elsewhere' => [], 'srv_after_cancel' => [], 'srv_missing' => [], 'srv_bigger_plan' => []];
        $servers = Capsule::table('tblsahdevcli_server_telemetry')->where('server_type', 'cpanel')->where('is_reachable', 1)->whereNotNull('accounts_data_json')
            ->where('last_polled_at', '>=', date('Y-m-d H:i:s', time() - self::SERVER_FRESH_HOURS * 3600))->get(['server_id', 'server_name', 'accounts_data_json']);
        $products = self::products();
        $base = Bi::baseId();
        $notes = [];
        foreach (self::machines($servers) as $group) {
            $sids = array_map(function ($s) { return (int) $s->server_id; }, $group);
            $sid = $sids[0];
            $name = trim((string) $group[0]->server_name) !== '' ? (string) $group[0]->server_name : 'server #' . $sid;
            $accounts = [];
            foreach ($group as $server) {
                foreach ((array) json_decode((string) $server->accounts_data_json, true) as $key => $a) {
                    $user = strtolower((string) ($a['user'] ?? $key));
                    if ($user !== '' && !isset($accounts[$user])) {
                        $accounts[$user] = (array) $a;
                    }
                }
            }
            if (!$accounts) {
                continue;
            }
            $services = Capsule::table('tblhosting as h')->join('tblclients as c', 'c.id', '=', 'h.userid')->leftJoin('tblclientgroups as g', 'g.id', '=', 'c.groupid')->whereIn('h.server', $sids)->where('h.username', '<>', '')
                ->get(['h.id', 'h.userid', 'h.server', 'h.username', 'h.domain', 'h.domainstatus', 'h.packageid', 'h.amount', 'h.billingcycle', 'h.promoid', 'c.currency', 'g.discountpercent'])->all();
            $byUser = [];
            $resellers = [];
            foreach ($services as $s) {
                $user = strtolower((string) $s->username);
                $byUser[$user][] = $s;
                if (in_array($s->domainstatus, self::LIVE, true) && ($products[(int) $s->packageid]['type'] ?? '') === 'reselleraccount') {
                    $resellers[$user] = true;
                }
            }

            // Accounts on the server: billed? cancelled but still there?
            $hasOwner = false;
            foreach ($accounts as $a) {
                $hasOwner = $hasOwner || array_key_exists('owner', $a);
            }
            $unmatched = [];
            foreach ($accounts as $user => $a) {
                $list = $byUser[$user] ?? [];
                $live = array_filter($list, function ($s) { return in_array($s->domainstatus, self::LIVE, true); });
                if ($live) {
                    continue;
                }
                $facts = self::accountFacts($a, $name);
                if ($list) {
                    usort($list, function ($x, $y) { return (int) $y->id <=> (int) $x->id; });
                    $s = $list[0];
                    if (in_array($s->domainstatus, self::ENDED, true)) {
                        $found['srv_after_cancel'][] = [
                            'ukey' => "srv_after_cancel:{$sid}:{$user}", 'client_id' => (int) $s->userid,
                            'subject' => self::accountLabel($user, $a, $name),
                            'amount' => self::monthly($s->amount, $s->billingcycle), 'currency_id' => (int) $s->currency, 'per' => 'month',
                            'reasons' => array_merge(['WHMCS says this service is ' . $s->domainstatus . '.'], $facts),
                            'links' => [['label' => 'Open service', 'href' => 'clientsservices.php?userid=' . (int) $s->userid . '&id=' . (int) $s->id]],
                        ];
                    }
                    continue;
                }
                $owner = strtolower((string) ($a['owner'] ?? ''));
                // A reseller's accounts are paid for by the reseller's own service, not one by one.
                if (!$hasOwner || ($owner !== '' && $owner !== $user && isset($resellers[$owner]))) {
                    continue;
                }
                $unmatched[$user] = $a;
            }
            if ($unmatched) {
                // What else WHMCS holds for these accounts: the same username under another server, or the same domain under
                // any username. Both equal and live: billed (only the server field is off). One of the two equal and live:
                // probably billed there (an old copy after a move, or a field that differs). Only ended ones: a cancelled
                // service whose account stayed.
                $domains = [];
                foreach ($unmatched as $a) {
                    $domain = strtolower(trim((string) ($a['domain'] ?? '')));
                    if ($domain !== '') {
                        $domains[$domain] = true;
                    }
                }
                $held = Capsule::table('tblhosting as h')->join('tblclients as c', 'c.id', '=', 'h.userid')->leftJoin('tblservers as sv', 'sv.id', '=', 'h.server')
                    ->whereIn('h.domainstatus', array_merge(self::LIVE, self::ENDED))->orderBy('h.id');
                $columns = ['h.id', 'h.userid', 'h.server', 'h.username', 'h.domain', 'h.domainstatus', 'h.amount', 'h.billingcycle', 'c.currency', 'sv.name as server_name'];
                $byName = [];
                foreach (array_chunk(array_keys($unmatched), 500) as $part) {
                    foreach ((clone $held)->whereIn('h.username', $part)->whereNotIn('h.server', $sids)->get($columns) as $s) {
                        $byName[strtolower((string) $s->username)][(int) $s->id] = $s;
                    }
                }
                $byDomain = [];
                foreach (array_chunk(array_keys($domains), 500) as $part) {
                    foreach ((clone $held)->whereIn('h.domain', $part)->get($columns) as $s) {
                        // A service whose own account is on this machine pays for that account, not for this one.
                        if (!in_array((int) $s->server, $sids, true) || !isset($accounts[strtolower((string) $s->username)])) {
                            $byDomain[strtolower((string) $s->domain)][(int) $s->id] = $s;
                        }
                    }
                }
                foreach ($unmatched as $user => $a) {
                    $domain = strtolower(trim((string) ($a['domain'] ?? '')));
                    $billed = false;
                    $live = null;
                    $ended = null;
                    $endedBoth = false;
                    foreach (($byName[$user] ?? []) + ($domain !== '' ? ($byDomain[$domain] ?? []) : []) as $s) {
                        $both = strtolower((string) $s->username) === $user && strtolower((string) $s->domain) === $domain;
                        if (in_array($s->domainstatus, self::LIVE, true)) {
                            $billed = $billed || $both;
                            $live = $live === null || (int) $s->id > (int) $live->id ? $s : $live;
                        } elseif ($ended === null || ($both && !$endedBoth) || ($both === $endedBoth && (int) $s->id > (int) $ended->id)) {
                            $ended = $s;
                            $endedBoth = $both;
                        }
                    }
                    if ($billed) {
                        continue;
                    }
                    $other = $live !== null ? $live : $ended;
                    if ($other !== null) {
                        $sameUser = strtolower((string) $other->username) === $user;
                        $where = trim((string) $other->server_name) !== '' ? ' on ' . trim((string) $other->server_name) : '';
                        $differs = $sameUser && strtolower((string) $other->domain) === $domain ? []
                            : [$sameUser ? 'That service has this username with another domain (' . $other->domain . ')' . $where . '.'
                                : 'That service has this domain with ' . ((string) $other->username !== '' ? 'username ' . $other->username : 'no username') . $where . '.'];
                        $link = [['label' => 'Open service', 'href' => 'clientsservices.php?userid=' . (int) $other->userid . '&id=' . (int) $other->id]];
                    }
                    if ($live !== null) {
                        $found['srv_billed_elsewhere'][] = [
                            'ukey' => "srv_billed_elsewhere:{$sid}:{$user}", 'client_id' => (int) $live->userid,
                            'subject' => self::accountLabel($user, $a, $name), 'amount' => 0, 'currency_id' => (int) $live->currency, 'per' => '',
                            'reasons' => array_merge(['WHMCS has a live service (' . $live->domainstatus . ') that probably pays for this account.'], $differs, self::accountFacts($a, $name),
                                in_array((int) $live->server, $sids, true) ? [] : ['If the client moved, this account is an old copy.']),
                            'links' => $link,
                        ];
                        continue;
                    }
                    if ($ended !== null) {
                        $found['srv_after_cancel'][] = [
                            'ukey' => "srv_after_cancel:{$sid}:{$user}", 'client_id' => (int) $ended->userid,
                            'subject' => self::accountLabel($user, $a, $name),
                            'amount' => self::monthly($ended->amount, $ended->billingcycle), 'currency_id' => (int) $ended->currency, 'per' => 'month',
                            'reasons' => array_merge(['WHMCS says this service is ' . $ended->domainstatus . '.'], $differs, self::accountFacts($a, $name)),
                            'links' => $link,
                        ];
                        continue;
                    }
                    $guess = self::packagePrice((string) ($a['plan'] ?? ''), $base);
                    $found['srv_unbilled'][] = [
                        'ukey' => "srv_unbilled:{$sid}:{$user}", 'subject' => self::accountLabel($user, $a, $name),
                        'amount' => $guess, 'currency_id' => $base, 'per' => $guess > 0 ? 'month' : '',
                        'reasons' => array_merge(['No service in WHMCS uses this username, so nobody is billed for it.'], self::accountFacts($a, $name),
                            $guess > 0 ? ['The amount is today\'s monthly price of the product sold with this package.'] : []),
                        'links' => [],
                    ];
                }
            }
            foreach ($sids as $id) {
                // Without an owner field the unbilled checks above skipped every account: nothing was looked at.
                if ($hasOwner) {
                    $scope['srv_unbilled'][] = "srv_unbilled:{$id}:";
                    $scope['srv_billed_elsewhere'][] = "srv_billed_elsewhere:{$id}:";
                }
                $scope['srv_after_cancel'][] = "srv_after_cancel:{$id}:";
            }

            // Services WHMCS bills on this server: is the account there, and on the package it pays for?
            $missing = [];
            $active = 0;
            foreach ($services as $s) {
                $product = $products[(int) $s->packageid] ?? null;
                if ($s->domainstatus !== 'Active' || !$product || $product['module'] !== 'cpanel' || !in_array($product['type'], ['hostingaccount', 'reselleraccount'], true)) {
                    continue;
                }
                $active++;
                $user = strtolower((string) $s->username);
                $a = $accounts[$user] ?? null;
                $link = [['label' => 'Open service', 'href' => 'clientsservices.php?userid=' . (int) $s->userid . '&id=' . (int) $s->id]];
                if ($a === null) {
                    $missing[] = [
                        'ukey' => 'srv_missing:' . (int) $s->server . ':' . (int) $s->id, 'client_id' => (int) $s->userid,
                        'subject' => trim($product['name'] . ' ' . ($s->domain !== '' ? '(' . $s->domain . ')' : '')) . ', username ' . $user . ' on ' . $name,
                        'amount' => self::monthly($s->amount, $s->billingcycle), 'currency_id' => (int) $s->currency, 'per' => 'month',
                        'reasons' => ['The service is Active in WHMCS on ' . $name . '.', 'That server has no cPanel account named ' . $user . '.'],
                        'links' => $link,
                    ];
                    continue;
                }
                $plan = strtolower(trim((string) ($a['plan'] ?? '')));
                $want = strtolower(trim($product['package']));
                if ($plan === '' || $want === '' || $plan === $want || substr($plan, -strlen('_' . $want)) === '_' . $want) {
                    continue;
                }
                $other = self::productOfPackage($plan);
                // The service amount is after the client group's discount; a promotion code changes it in ways not known here.
                $price = $other && !(int) $s->promoid ? round(self::price($other, (int) $s->currency, (string) $s->billingcycle) * (1 - (float) $s->discountpercent / 100), 2) : 0.0;
                $months = Bi::monthsOf((string) $s->billingcycle);
                if ($price > (float) $s->amount + 0.01 && $months > 0) {
                    $found['srv_bigger_plan'][] = [
                        'ukey' => 'srv_bigger_plan:' . (int) $s->server . ':' . (int) $s->id, 'client_id' => (int) $s->userid,
                        'subject' => trim($product['name'] . ' ' . ($s->domain !== '' ? '(' . $s->domain . ')' : '')) . ' on ' . $name,
                        'amount' => round(($price - (float) $s->amount) / $months, 2), 'currency_id' => (int) $s->currency, 'per' => 'month',
                        'reasons' => ['Pays ' . Bi::money((float) $s->amount, (int) $s->currency) . ' ' . strtolower((string) $s->billingcycle) . ' for ' . $product['name'] . ' (package ' . $product['package'] . ').',
                            'On ' . $name . ' the account has package ' . (string) $a['plan'] . ', sold as ' . $products[$other]['name'] . ' for ' . Bi::money($price, (int) $s->currency) . '.'],
                        'links' => $link,
                    ];
                }
            }
            foreach ($sids as $id) {
                $scope['srv_bigger_plan'][] = "srv_bigger_plan:{$id}:";
            }
            // Many missing at once means the list is not whole (a failed read), not that the accounts are gone.
            if (count($missing) > max(5, (int) ceil($active * 0.3))) {
                $notes[] = $name . ': ' . count($missing) . ' of ' . $active . ' billed accounts were not in the server\'s list, so that list was not trusted this time.';
                continue;
            }
            $found['srv_missing'] = array_merge($found['srv_missing'], $missing);
            foreach ($sids as $id) {
                $scope['srv_missing'][] = "srv_missing:{$id}:";
            }
        }
        Bi::set('server_notes', $notes);
        // An account that only changed between the three account kinds is still there: not fixed.
        $trio = ['srv_unbilled', 'srv_billed_elsewhere', 'srv_after_cancel'];
        $listed = [];
        foreach ($trio as $kind) {
            foreach ($found[$kind] ?? [] as $f) {
                $listed[substr($f['ukey'], strlen($kind) + 1)] = $kind;
            }
        }
        foreach ($found as $kind => $rows) {
            $moved = [];
            foreach (in_array($kind, $trio, true) ? $listed : [] as $account => $now) {
                if ($now !== $kind) {
                    $moved[$kind . ':' . $account] = true;
                }
            }
            BiFindings::sync($kind, $rows, $scope[$kind], '', $moved);
        }

        return false;
    }

    /**
     * Telemetry rows grouped by machine: WHMCS may hold two server entries for one machine (same IP address or
     * hostname), and both then list the same accounts. Each group is sorted by server id.
     */
    private static function machines($servers): array
    {
        $host = [];
        try {
            foreach (Capsule::table('tblservers')->get(['id', 'ipaddress', 'hostname']) as $s) {
                $ip = strtolower(trim((string) $s->ipaddress));
                $host[(int) $s->id] = $ip !== '' ? $ip : strtolower(trim((string) $s->hostname));
            }
        } catch (\Throwable $e) {
            $host = [];
        }
        $groups = [];
        foreach ($servers as $server) {
            $sid = (int) $server->server_id;
            $groups[($host[$sid] ?? '') !== '' ? $host[$sid] : '#' . $sid][] = $server;
        }
        foreach ($groups as &$group) {
            usort($group, function ($a, $b) { return (int) $a->server_id <=> (int) $b->server_id; });
        }
        unset($group);

        return array_values($groups);
    }

    private static function accountLabel(string $user, array $a, string $server): string
    {
        $domain = trim((string) ($a['domain'] ?? ''));

        return ($domain !== '' ? $domain . ' (' . $user . ')' : $user) . ' on ' . $server;
    }

    private static function accountFacts(array $a, string $server): array
    {
        $facts = [];
        $used = trim((string) ($a['disk_used'] ?? ''));
        $plan = trim((string) ($a['plan'] ?? ''));
        $line = 'On ' . $server . ' the account is ' . (!empty($a['suspended']) ? 'suspended' : 'active');
        $line .= $plan !== '' ? ', package ' . $plan : '';
        $line .= $used !== '' ? ', ' . $used . ' used' : '';
        $facts[] = $line . '.';
        if ((int) ($a['start'] ?? 0) > 0) {
            $facts[] = 'Created on the server on ' . date('j M Y', (int) $a['start']) . '.';
        }

        return $facts;
    }

    /** Suspended services nobody paid for in months: income gone, space still used. Works for every server module. */
    private static function suspended(array &$state, float $deadline): bool
    {
        $settings = Bi::settings();
        $today = date('Y-m-d');
        $rows = Capsule::table('tblhosting as h')->join('tblclients as c', 'c.id', '=', 'h.userid')->leftJoin('tblproducts as p', 'p.id', '=', 'h.packageid')
            ->where('h.domainstatus', 'Suspended')->where('h.nextduedate', '<', date('Y-m-d', strtotime($today . ' -' . $settings['suspended_days'] . ' days')))
            ->where('h.nextduedate', '>', '1971-01-01')->orderBy('h.nextduedate')
            ->get(['h.id', 'h.userid', 'h.domain', 'h.amount', 'h.billingcycle', 'h.nextduedate', 'h.diskusage', 'c.currency', 'p.name']);
        $found = [];
        foreach ($rows as $s) {
            $days = (int) round((strtotime($today) - strtotime(substr((string) $s->nextduedate, 0, 10))) / 86400);
            $reasons = ['Suspended, and unpaid since ' . BiReports::day((string) $s->nextduedate) . ' (' . number_format($days) . ' days).'];
            if ((int) $s->diskusage > 0) {
                $reasons[] = 'It still uses ' . self::megabytes((int) $s->diskusage) . ' on the server.';
            }
            $found[] = [
                'ukey' => 'srv_suspended_long:' . (int) $s->id, 'client_id' => (int) $s->userid,
                'subject' => trim((string) ($s->name ?: 'Service') . ' ' . (trim((string) $s->domain) !== '' ? '(' . $s->domain . ')' : '')),
                'amount' => self::monthly($s->amount, $s->billingcycle), 'currency_id' => (int) $s->currency, 'per' => 'month',
                'reasons' => $reasons,
                'links' => [['label' => 'Open service', 'href' => 'clientsservices.php?userid=' . (int) $s->userid . '&id=' . (int) $s->id]],
            ];
        }
        BiFindings::sync('srv_suspended_long', $found);

        return false;
    }

    // ── Billing mistake watch ─────────────────────────────────────────────────────────────────────────

    /**
     * Invoices marked Paid whose payments, refunds and notes do not reach the total. Read in id windows; the
     * candidates wait in the store until the last window.
     */
    private static function paidMissing(array &$state, float $deadline): bool
    {
        $max = (int) Capsule::table('tblinvoices')->max('id');
        if ((int) $state['cursor'] === 0) {
            $first = (int) Capsule::table('tblinvoices')->where('date', '>=', self::lookback())->min('id');
            if ($first <= 0) {
                BiFindings::sync('bill_paid_missing', [], null, (string) ($max + 1));

                return false;
            }
            $state['cursor'] = $first - 1;
            Bi::set('check:paid', []);
        }
        $candidates = (array) Bi::get('check:paid', []);
        while ((int) $state['cursor'] < $max && microtime(true) < $deadline) {
            $to = (int) $state['cursor'] + self::INVOICE_WINDOW;
            $rows = Capsule::table('tblinvoices as i')->join('tblclients as c', 'c.id', '=', 'i.userid')
                ->where('i.id', '>', (int) $state['cursor'])->where('i.id', '<=', $to)->where('i.status', 'Paid')->where('i.total', '>', 0)
                ->whereRaw('i.total - ' . Bi::paidSql() . ' > 0.005')
                ->selectRaw('i.id, i.userid, i.total, i.datepaid, c.currency, ' . Bi::paidSql() . ' AS paid')->get();
            foreach ($rows as $r) {
                $candidates[] = [(int) $r->id, (int) $r->userid, (float) $r->total, (float) $r->paid, (int) $r->currency, substr((string) $r->datepaid, 0, 10)];
            }
            $state['cursor'] = $to;
        }
        if ((int) $state['cursor'] < $max) {
            Bi::set('check:paid', $candidates);

            return true;
        }
        Bi::set('check:paid', []);

        $ids = array_map(function ($c) { return $c[0]; }, $candidates);
        $refunded = [];
        $viaMassPay = [];
        foreach (array_chunk($ids, 500) as $part) {
            $out = Capsule::table('tblaccounts as a')->whereIn('a.invoiceid', $part)->whereRaw('NOT ' . Bi::noteSql('a'))->groupBy('a.invoiceid')->selectRaw('a.invoiceid, SUM(a.amountout) AS refunded')->get();
            foreach ($out as $r) {
                $refunded[(int) $r->invoiceid] = (float) $r->refunded;
            }
            // An invoice paid through a mass-payment invoice carries no payment of its own.
            foreach (Capsule::table('tblinvoiceitems')->where('type', 'Invoice')->whereIn('relid', $part)->pluck('relid') as $id) {
                $viaMassPay[(int) $id] = true;
            }
        }
        $found = [];
        foreach ($candidates as $c) {
            list($id, $client, $total, $paid, $currency, $datePaid) = $c;
            $owed = round($total - $paid, 2);
            // A part refund leaves a Paid invoice "short" by what was given back: normal.
            if (isset($viaMassPay[$id]) || ($refunded[$id] ?? 0) >= $owed - 0.005) {
                continue;
            }
            $found[] = [
                'ukey' => 'bill_paid_missing:' . $id, 'client_id' => $client, 'subject' => 'Invoice #' . $id, 'on' => (string) $id,
                'amount' => $owed, 'currency_id' => $currency, 'per' => 'once',
                'reasons' => ['The invoice total is ' . Bi::money($total, $currency) . ', but only ' . Bi::money($paid, $currency) . ' is recorded on it.',
                    $datePaid > '1971-01-01' ? 'It was marked Paid on ' . BiReports::day($datePaid) . '.' : 'It is marked Paid.'],
                'links' => [['label' => 'Open invoice', 'href' => 'invoices.php?action=edit&id=' . $id]],
            ];
        }
        BiFindings::sync('bill_paid_missing', $found, null, (string) (int) Capsule::table('tblinvoices')->where('date', '>=', self::lookback())->min('id'));

        return false;
    }

    /** Open invoices that payments, credit and notes already cover: the client may be chased for money already paid. */
    private static function covered(array &$state, float $deadline): bool
    {
        $rows = Capsule::table('tblinvoices as i')->join('tblclients as c', 'c.id', '=', 'i.userid')->whereIn('i.status', ['Unpaid', 'Payment Pending', 'Collections'])
            ->where('i.date', '>=', self::lookback())->whereRaw('i.total - ' . Bi::paidSql() . ' <= 0.005')->whereRaw('(' . Bi::paidSql() . ' > 0.005 OR i.credit > 0)')
            ->selectRaw('i.id, i.userid, i.date, i.total, i.credit, i.status, c.currency, ' . Bi::paidSql() . ' AS paid')->get();
        $found = [];
        foreach ($rows as $r) {
            $covered = (float) $r->paid + (float) $r->credit;
            $found[] = [
                // No amount: nothing is lost yet. The risk is a client chased or suspended for money they paid.
                'ukey' => 'bill_covered_unpaid:' . (int) $r->id, 'client_id' => (int) $r->userid, 'subject' => 'Invoice #' . (int) $r->id, 'on' => substr((string) $r->date, 0, 10),
                'reasons' => ['Payments, credit and notes of ' . Bi::money($covered, (int) $r->currency) . ' cover the whole total of ' . Bi::money((float) $r->total + (float) $r->credit, (int) $r->currency) . '.',
                    'WHMCS still shows it as ' . $r->status . '.'],
                'links' => [['label' => 'Open invoice', 'href' => 'invoices.php?action=edit&id=' . (int) $r->id]],
            ];
        }
        BiFindings::sync('bill_covered_unpaid', $found, null, self::lookback());

        return false;
    }

    /** Transactions: money on no invoice, one gateway payment recorded twice, one credit note applied twice. */
    private static function payments(array &$state, float $deadline): bool
    {
        $since = self::lookback();
        $notNote = 'NOT ' . Bi::noteSql('a');
        $byRate = 'a.amountin / CASE WHEN a.rate > 0 THEN a.rate ELSE 1 END DESC';

        $found = [];
        $loose = Capsule::table('tblaccounts as a')->join('tblclients as c', 'c.id', '=', 'a.userid')->where('a.date', '>=', $since)->where('a.amountin', '>', 0)->whereRaw($notNote)
            ->where(function ($q) {
                $q->where('a.invoiceid', 0)->orWhereNotExists(function ($n) { $n->select(Capsule::raw('1'))->from('tblinvoices as v')->whereRaw('v.id = a.invoiceid'); });
            })->orderByRaw($byRate) // no limit: sync keeps the PER_KIND biggest and must see the rest as still found
            ->get(['a.id', 'a.userid', 'a.date', 'a.gateway', 'a.transid', 'a.amountin', 'a.invoiceid', 'c.currency']);
        foreach ($loose as $r) {
            $found[] = [
                'ukey' => 'bill_no_invoice:' . (int) $r->id, 'client_id' => (int) $r->userid, 'subject' => 'Transaction #' . (int) $r->id . ' of ' . BiReports::day((string) $r->date), 'on' => substr((string) $r->date, 0, 10),
                'amount' => (float) $r->amountin, 'currency_id' => (int) $r->currency, 'per' => 'once',
                'reasons' => [Bi::money((float) $r->amountin, (int) $r->currency) . ' came in' . (trim((string) $r->gateway) !== '' ? ' by ' . $r->gateway : '')
                    . (trim((string) $r->transid) !== '' ? ', transaction ID ' . $r->transid : '') . '.',
                    (int) $r->invoiceid > 0 ? 'It points to invoice #' . (int) $r->invoiceid . ', which no longer exists.' : 'It is not linked to any invoice.'],
                'links' => [['label' => 'Client\'s transactions', 'href' => 'clientstransactions.php?userid=' . (int) $r->userid]],
            ];
        }
        BiFindings::sync('bill_no_invoice', $found, null, $since);

        $found = [];
        $repeats = Capsule::table('tblaccounts as a')->where('a.date', '>=', $since)->where('a.amountin', '>', 0)->where('a.transid', '<>', '')->whereRaw($notNote)
            ->groupBy('a.gateway', 'a.transid')->havingRaw('COUNT(*) > 1')
            ->selectRaw('a.gateway, a.transid, COUNT(*) AS n, MIN(a.amountin) AS low, MAX(a.amountin) AS high, MAX(a.userid) AS userid, MIN(a.invoiceid) AS first_invoice, MAX(a.invoiceid) AS last_invoice, MIN(a.date) AS first_date')
            ->get()->all();
        $currency = self::currencyOf(array_map(function ($r) { return (int) $r->userid; }, $repeats));
        // Money that already left those invoices again (a refund, or a debit note that took the extra payment back).
        $back = self::takenBack(array_merge(array_map(function ($r) { return (int) $r->first_invoice; }, $repeats), array_map(function ($r) { return (int) $r->last_invoice; }, $repeats)));
        foreach ($repeats as $r) {
            // One gateway payment split over invoices has different amounts: that is how mass payments look.
            if (abs((float) $r->high - (float) $r->low) > 0.005) {
                continue;
            }
            $returned = array_sum(array_intersect_key($back, array_flip(array_unique([(int) $r->first_invoice, (int) $r->last_invoice]))));
            $extra = round((float) $r->low * ((int) $r->n - 1) - $returned, 2);
            if ($extra < 0.01) {
                continue;
            }
            $cur = $currency[(int) $r->userid] ?? Bi::baseId();
            $found[] = [
                'ukey' => 'bill_repeat_payment:' . md5(strtolower($r->gateway . '|' . $r->transid)), 'client_id' => (int) $r->userid, 'on' => substr((string) $r->first_date, 0, 10),
                'subject' => 'Transaction ID ' . $r->transid . (trim((string) $r->gateway) !== '' ? ' (' . $r->gateway . ')' : ''),
                'amount' => $extra, 'currency_id' => $cur, 'per' => 'once',
                'reasons' => array_merge(['The same transaction ID is recorded ' . (int) $r->n . ' times, each for ' . Bi::money((float) $r->low, $cur) . '.',
                    'A gateway gives one ID to one payment, so the client probably paid once.'],
                    $returned > 0 ? [Bi::money($returned, $cur) . ' was already taken back on the invoice by a refund or a debit note.'] : []),
                'links' => array_merge([['label' => 'Client\'s transactions', 'href' => 'clientstransactions.php?userid=' . (int) $r->userid]], self::invoiceLinks([(int) $r->first_invoice, (int) $r->last_invoice])),
            ];
        }
        BiFindings::sync('bill_repeat_payment', $found, null, $since);

        $found = [];
        $notes = Capsule::table('tblaccounts as a')->where('a.date', '>=', $since)->where('a.amountin', '>', 0)->where('a.invoiceid', '>', 0)->whereRaw(Bi::noteSql('a'))
            ->groupBy('a.invoiceid', 'a.amountin')->havingRaw('COUNT(*) > 1')->selectRaw('a.invoiceid, a.amountin, COUNT(*) AS n, MAX(a.userid) AS userid, MIN(a.date) AS first_date')->get()->all();
        $currency = self::currencyOf(array_map(function ($r) { return (int) $r->userid; }, $notes));
        // Equal credit notes are normal where each line of an invoice gets its own note. They are a mistake only
        // when the invoice ends up with more taken off than it was worth.
        $over = self::overBooked(array_map(function ($r) { return (int) $r->invoiceid; }, $notes));
        foreach ($notes as $r) {
            $tooMuch = min($over[(int) $r->invoiceid] ?? 0.0, (float) $r->amountin * ((int) $r->n - 1));
            if ($tooMuch < 0.01) {
                continue;
            }
            $cur = $currency[(int) $r->userid] ?? Bi::baseId();
            $found[] = [
                'ukey' => 'bill_repeat_credit:' . (int) $r->invoiceid . ':' . (int) round((float) $r->amountin * 100), 'client_id' => (int) $r->userid, 'subject' => 'Invoice #' . (int) $r->invoiceid, 'on' => substr((string) $r->first_date, 0, 10),
                'amount' => $tooMuch, 'currency_id' => $cur, 'per' => 'once',
                'reasons' => [(int) $r->n . ' credit notes of ' . Bi::money((float) $r->amountin, $cur) . ' each lower this invoice.',
                    'Payments and notes together are ' . Bi::money($over[(int) $r->invoiceid], $cur) . ' more than the invoice total.'],
                'links' => self::invoiceLinks([(int) $r->invoiceid]),
            ];
        }
        BiFindings::sync('bill_repeat_credit', $found, null, $since);

        return false;
    }

    /** Money out per invoice (refunds, and debit notes that took a payment back), for the given invoices. */
    private static function takenBack(array $invoiceIds): array
    {
        $out = [];
        foreach (array_chunk(array_values(array_unique(array_filter($invoiceIds))), 500) as $part) {
            foreach (Capsule::table('tblaccounts')->whereIn('invoiceid', $part)->where('amountout', '>', 0)->groupBy('invoiceid')->selectRaw('invoiceid, SUM(amountout) AS back')->get() as $r) {
                $out[(int) $r->invoiceid] = (float) $r->back;
            }
        }

        return $out;
    }

    /** By how much everything recorded on an invoice (payments less refunds, plus notes) is above its total; only invoices that are above. */
    private static function overBooked(array $invoiceIds): array
    {
        $out = [];
        foreach (array_chunk(array_values(array_unique(array_filter($invoiceIds))), 500) as $part) {
            foreach (Capsule::table('tblinvoices as i')->whereIn('i.id', $part)->selectRaw('i.id, i.total, ' . Bi::paidSql() . ' AS booked')->get() as $r) {
                $above = round((float) $r->booked - (float) $r->total, 2);
                if ($above >= 0.01) {
                    $out[(int) $r->id] = $above;
                }
            }
        }

        return $out;
    }

    /** One service, addon or domain invoiced twice for the same due date, on two invoices that both count. */
    private static function doubleInvoice(array &$state, float $deadline): bool
    {
        $first = (int) Capsule::table('tblinvoices')->where('date', '>=', self::lookback())->min('id');
        if ($first <= 0) {
            BiFindings::sync('bill_double_invoice', [], null, (string) ((int) Capsule::table('tblinvoices')->max('id') + 1));

            return false;
        }
        $rows = Capsule::table('tblinvoiceitems as ii')->join('tblinvoices as v', 'v.id', '=', 'ii.invoiceid')->where('ii.invoiceid', '>=', $first)
            ->whereIn('ii.type', ['Hosting', 'Addon', 'Domain'])->where('ii.relid', '>', 0)->where('ii.amount', '>', 0)->where('ii.duedate', '>', '1971-01-01')
            ->whereIn('v.status', ['Paid', 'Unpaid', 'Payment Pending', 'Collections'])
            ->groupBy('ii.type', 'ii.relid', 'ii.duedate')->havingRaw('COUNT(DISTINCT ii.invoiceid) > 1')
            ->selectRaw('ii.type, ii.relid, ii.duedate, COUNT(DISTINCT ii.invoiceid) AS n, SUM(ii.amount) AS total, MAX(ii.userid) AS userid, MIN(ii.invoiceid) AS first_invoice, MAX(ii.invoiceid) AS last_invoice')
            ->get()->all();
        $kindOf = ['Hosting' => 'h', 'Addon' => 'a', 'Domain' => 'd'];
        $cells = BiReports::itemCells(array_map(function ($r) use ($kindOf) { return [$kindOf[$r->type], (int) $r->relid]; }, $rows));
        $currency = self::currencyOf(array_map(function ($r) { return (int) $r->userid; }, $rows));
        $found = [];
        foreach ($rows as $r) {
            $cur = $currency[(int) $r->userid] ?? Bi::baseId();
            $cell = $cells[$kindOf[$r->type] . ':' . (int) $r->relid] ?? null;
            $each = (float) $r->total / max(1, (int) $r->n);
            $found[] = [
                'ukey' => 'bill_double_invoice:' . $kindOf[$r->type] . ':' . (int) $r->relid . ':' . substr((string) $r->duedate, 0, 10), 'client_id' => (int) $r->userid, 'on' => (string) (int) $r->first_invoice,
                'subject' => ($cell['d'] ?? $r->type . ' #' . (int) $r->relid) . ', due ' . BiReports::day((string) $r->duedate),
                'amount' => $each * ((int) $r->n - 1), 'currency_id' => $cur, 'per' => 'once',
                'reasons' => [(int) $r->n . ' invoices bill this for the same due date, ' . BiReports::day((string) $r->duedate) . '.', 'Neither invoice is cancelled or refunded.'],
                'links' => array_merge(self::invoiceLinks([(int) $r->first_invoice, (int) $r->last_invoice]), $cell ? [['label' => 'Open item', 'href' => $cell['href']]] : []),
            ];
        }
        BiFindings::sync('bill_double_invoice', $found, null, (string) $first);

        return false;
    }

    // ── Lost money finder ─────────────────────────────────────────────────────────────────────────────

    /** Active recurring items whose due date passed with no open invoice for them: they run for free. */
    private static function notInvoiced(array &$state, float $deadline): bool
    {
        $today = date('Y-m-d');
        $before = date('Y-m-d', strtotime($today . ' -2 days'));
        // What open invoices already bill: a small set, read once.
        $billed = [];
        $open = Capsule::table('tblinvoices as v')->join('tblinvoiceitems as ii', 'ii.invoiceid', '=', 'v.id')->whereIn('v.status', self::OPEN_INVOICE)
            ->whereIn('ii.type', ['Hosting', 'Addon', 'Domain', 'DomainRegister', 'DomainTransfer'])->where('ii.relid', '>', 0)->get(['ii.type', 'ii.relid']);
        foreach ($open as $r) {
            $billed[($r->type === 'Hosting' ? 'h' : ($r->type === 'Addon' ? 'a' : 'd')) . ':' . (int) $r->relid] = true;
        }
        $cycles = array_keys(Bi::CYCLE_MONTHS);
        $sources = [
            'h' => Capsule::table('tblhosting as s')->where('s.domainstatus', 'Active')->where('s.amount', '>', 0)->whereIn('s.billingcycle', $cycles)
                ->select(['s.id', 's.userid', 's.nextduedate', 's.amount', 's.billingcycle as cycle', 'c.currency']),
            'a' => Capsule::table('tblhostingaddons as s')->join('tblhosting as hs', 'hs.id', '=', 's.hostingid')->where('s.status', 'Active')->where('s.recurring', '>', 0)
                ->whereIn('s.billingcycle', $cycles)->select(['s.id', 'hs.userid', 's.nextduedate', 's.recurring as amount', 's.billingcycle as cycle', 'c.currency']),
            'd' => Capsule::table('tbldomains as s')->where('s.status', 'Active')->where('s.recurringamount', '>', 0)->where('s.donotrenew', 0)
                ->select(['s.id', 's.userid', 's.nextduedate', 's.recurringamount as amount', 's.registrationperiod as years', 'c.currency']),
        ];
        $late = [];
        foreach ($sources as $kind => $query) {
            foreach ($query->join('tblclients as c', 'c.id', '=', $kind === 'a' ? 'hs.userid' : 's.userid')->where('s.nextduedate', '<', $before)->where('s.nextduedate', '>', '1971-01-01')->orderBy('s.nextduedate')->get() as $s) {
                if (!isset($billed[$kind . ':' . (int) $s->id])) {
                    $late[] = [$kind, $s];
                }
            }
        }
        $cells = BiReports::itemCells(array_map(function ($l) { return [$l[0], (int) $l[1]->id]; }, $late));
        $found = [];
        foreach ($late as $l) {
            list($kind, $s) = $l;
            $monthly = BiSnapshot::monthly($kind, $s);
            $days = (int) round((strtotime($today) - strtotime(substr((string) $s->nextduedate, 0, 10))) / 86400);
            $cell = $cells[$kind . ':' . (int) $s->id] ?? ['d' => 'Item #' . (int) $s->id, 'href' => ''];
            $found[] = [
                'ukey' => 'lost_not_invoiced:' . $kind . ':' . (int) $s->id, 'client_id' => (int) $s->userid, 'subject' => $cell['d'],
                'amount' => $monthly, 'currency_id' => (int) $s->currency, 'per' => 'month',
                'reasons' => ['It is Active, and its due date ' . BiReports::day((string) $s->nextduedate) . ' passed ' . number_format($days) . ' days ago.',
                    'No unpaid invoice bills it, so nothing asks the client to pay.',
                    'About ' . Bi::money($monthly * $days / 30, (int) $s->currency) . ' was not billed so far.'],
                'links' => $cell['href'] !== '' ? [['label' => 'Open item', 'href' => $cell['href']]] : [],
            ];
        }
        BiFindings::sync('lost_not_invoiced', $found);

        return false;
    }

    /** Per product: clients who pay less than today's price list, and active services with no charge at all. */
    private static function prices(array &$state, float $deadline): bool
    {
        $settings = Bi::settings();
        $products = self::products();
        $price = self::priceSql();
        $old = self::priceBase()->where('h.amount', '>', 0)->whereIn('h.billingcycle', array_keys(Bi::CYCLE_MONTHS))
            ->where(function ($q) { $q->whereNull('h.promoid')->orWhere('h.promoid', 0); })
            ->whereRaw("({$price}) > 0")->whereRaw("h.amount < ({$price}) * ?", [1 - $settings['old_price_percent'] / 100])
            ->groupBy('h.packageid', 'c.currency', 'h.billingcycle')
            ->selectRaw("h.packageid, c.currency, h.billingcycle, COUNT(*) AS n, SUM(({$price}) - h.amount) AS gap, MAX(({$price}) - h.amount) AS top, MAX({$price}) AS price")->get();
        $found = [];
        foreach ($old as $r) {
            $months = Bi::monthsOf((string) $r->billingcycle);
            $cur = (int) $r->currency;
            $name = $products[(int) $r->packageid]['name'] ?? 'Product #' . (int) $r->packageid;
            $found[] = [
                'ukey' => 'lost_old_price:' . (int) $r->packageid . ':' . $cur . ':' . $r->billingcycle,
                'subject' => $name . ', ' . strtolower((string) $r->billingcycle) . ', ' . (Bi::currencies()[$cur]['code'] ?? ''),
                'amount' => round((float) $r->gap / $months, 2), 'currency_id' => $cur, 'per' => 'month',
                'reasons' => [number_format((int) $r->n) . ((int) $r->n === 1 ? ' active service pays' : ' active services pay') . ' at least ' . $settings['old_price_percent'] . '% less than today\'s price of ' . Bi::money((float) $r->price, $cur) . '.',
                    'The biggest gap is ' . Bi::money((float) $r->top, $cur) . ' per ' . self::cycleWord((string) $r->billingcycle) . '.',
                    'Services with a promotion code are not counted.'],
                'links' => [['label' => 'Product pricing', 'href' => 'configproducts.php?action=edit&id=' . (int) $r->packageid]],
                'why' => ['key' => 'old_price', 'params' => ['product' => (int) $r->packageid, 'currency' => $cur, 'cycle' => (string) $r->billingcycle, 'mode' => 'old']],
            ];
        }
        BiFindings::sync('lost_old_price', $found);

        $free = self::priceBase()->join('tblproducts as pr', 'pr.id', '=', 'h.packageid')->where('pr.paytype', 'recurring')
            ->where(function ($q) { $q->where('h.billingcycle', 'Free Account')->orWhere('h.amount', '<=', 0); })
            ->where(function ($q) { $q->whereNull('h.promoid')->orWhere('h.promoid', 0); })->whereRaw('(p.monthly > 0 OR p.annually > 0)')
            ->groupBy('h.packageid', 'c.currency')->selectRaw('h.packageid, c.currency, COUNT(*) AS n, MAX(p.monthly) AS monthly, MAX(p.annually) AS annually')->get();
        $found = [];
        foreach ($free as $r) {
            $cur = (int) $r->currency;
            $monthly = (float) $r->monthly > 0 ? (float) $r->monthly : (float) $r->annually / 12;
            $name = $products[(int) $r->packageid]['name'] ?? 'Product #' . (int) $r->packageid;
            $found[] = [
                'ukey' => 'lost_free:' . (int) $r->packageid . ':' . $cur,
                'subject' => $name . ', ' . (Bi::currencies()[$cur]['code'] ?? ''),
                'amount' => round($monthly * (int) $r->n, 2), 'currency_id' => $cur, 'per' => 'month',
                'reasons' => [number_format((int) $r->n) . ((int) $r->n === 1 ? ' active service is' : ' active services are') . ' billed nothing, on a product that sells for ' . Bi::money($monthly, $cur) . ' a month.',
                    'A free billing cycle or a zero price is often left over from a trial or a manual fix.'],
                'links' => [['label' => 'Product pricing', 'href' => 'configproducts.php?action=edit&id=' . (int) $r->packageid]],
                'why' => ['key' => 'old_price', 'params' => ['product' => (int) $r->packageid, 'currency' => $cur, 'cycle' => '', 'mode' => 'free']],
            ];
        }
        BiFindings::sync('lost_free', $found);

        return false;
    }

    /** The services behind one "old low price" or "no charge" finding (drill-down report old_price). */
    public static function oldPriceReport(array $view, array $params): array
    {
        $product = (int) ($params['product'] ?? 0);
        $currency = (int) ($params['currency'] ?? 0);
        $cycle = (string) ($params['cycle'] ?? '');
        $free = ($params['mode'] ?? 'old') === 'free';
        $page = max(1, (int) ($params['page'] ?? 1));
        $per = 25;
        $price = self::priceSql();
        $query = self::priceBase()->where('h.packageid', $product)->where('c.currency', $currency);
        if ($free) {
            $query->where(function ($q) { $q->where('h.billingcycle', 'Free Account')->orWhere('h.amount', '<=', 0); })
                ->where(function ($q) { $q->whereNull('h.promoid')->orWhere('h.promoid', 0); });
        } else {
            $query->where('h.amount', '>', 0)->where('h.billingcycle', isset(Bi::CYCLE_MONTHS[$cycle]) ? $cycle : 'Monthly')
                ->where(function ($q) { $q->whereNull('h.promoid')->orWhere('h.promoid', 0); })
                ->whereRaw("h.amount < ({$price}) * ?", [1 - Bi::settings()['old_price_percent'] / 100]);
        }
        $total = (clone $query)->count();
        $list = $query->orderByRaw($free ? 'h.regdate' : "({$price}) - h.amount DESC")->orderBy('h.id')->offset(($page - 1) * $per)->limit($per)
            ->selectRaw("h.id, h.userid, h.domain, h.regdate, h.amount, h.billingcycle, p.monthly, p.annually, ({$price}) AS price")->get()->all();
        $names = BiReports::clientNames(array_map(function ($r) { return (int) $r->userid; }, $list));
        $rows = [];
        foreach ($list as $r) {
            $today = $free ? ((float) $r->monthly > 0 ? (float) $r->monthly : (float) $r->annually / 12) : (float) $r->price;
            $months = $free ? 1 : max(1, Bi::monthsOf((string) $r->billingcycle));
            $rows[] = [
                'client' => BiReports::clientCell((int) $r->userid, $names),
                'service' => ['d' => trim((string) $r->domain) !== '' ? (string) $r->domain : 'Service #' . (int) $r->id, 'href' => 'clientsservices.php?userid=' . (int) $r->userid . '&id=' . (int) $r->id],
                'since' => BiReports::day((string) $r->regdate),
                'pays' => Bi::cell((float) $r->amount, $currency),
                'price' => Bi::cell($today, $currency),
                'gap' => Bi::cell(($today - (float) $r->amount) / $months, $currency, ['tone' => 'bad']),
            ];
        }
        $name = self::products()[$product]['name'] ?? 'Product #' . $product;

        return ['sections' => [BiReports::table('services', $name . ($free ? ': active at no charge' : ', ' . strtolower($cycle) . ': under today\'s price'),
            [['client', 'Client', 'text'], ['service', 'Service', 'text'], ['since', 'Since', 'date'], ['pays', 'Pays', 'money'], ['price', $free ? 'Price a month' : 'Price today', 'money'], ['gap', 'Gap a month', 'money']],
            $rows, ['empty' => 'No service matches any more.', 'total' => $total, 'page' => $page, 'per_page' => $per])]];
    }

    /** Clients with invoices overdue for days and no ticket since: nobody asked them. */
    private static function followUp(array &$state, float $deadline): bool
    {
        $settings = Bi::settings();
        $today = date('Y-m-d');
        $rows = Capsule::table('tblinvoices as i')->join('tblclients as c', 'c.id', '=', 'i.userid')->where('i.status', 'Unpaid')->where('c.status', '<>', 'Closed')
            ->where('i.duedate', '<', date('Y-m-d', strtotime($today . ' -' . $settings['followup_days'] . ' days')))->where('i.duedate', '>=', date('Y-m-d', strtotime($today . ' -120 days')))
            ->groupBy('i.userid', 'c.currency')
            ->selectRaw('i.userid, c.currency, COUNT(*) AS n, MIN(i.duedate) AS oldest, MAX(i.last_capture_attempt) AS tried, SUM(i.total - ' . Bi::paidSql() . ') AS owed')
            ->get()->all();
        $spoken = [];
        foreach (array_chunk(array_map(function ($r) { return (int) $r->userid; }, $rows), 500) as $part) {
            foreach (Capsule::table('tbltickets')->whereIn('userid', $part)->groupBy('userid')->selectRaw('userid, MAX(lastreply) AS latest')->get() as $t) {
                $spoken[(int) $t->userid] = substr((string) $t->latest, 0, 10);
            }
        }
        $found = [];
        foreach ($rows as $r) {
            $oldest = substr((string) $r->oldest, 0, 10);
            if ((float) $r->owed <= 0.005 || ($spoken[(int) $r->userid] ?? '') >= $oldest) {
                continue;
            }
            $days = (int) round((strtotime($today) - strtotime($oldest)) / 86400);
            $reasons = [(int) $r->n . ((int) $r->n === 1 ? ' invoice is' : ' invoices are') . ' unpaid; the oldest was due on ' . BiReports::day($oldest) . ' (' . number_format($days) . ' days ago).'];
            $tried = substr((string) $r->tried, 0, 10);
            if ($tried > '1971-01-01') {
                $reasons[] = 'The last automatic payment attempt was on ' . BiReports::day($tried) . ' and did not pay it.';
            }
            $reasons[] = 'No ticket with this client since the due date.';
            $found[] = [
                'ukey' => 'lost_no_followup:' . (int) $r->userid, 'client_id' => (int) $r->userid, 'subject' => (int) $r->n . ((int) $r->n === 1 ? ' overdue invoice' : ' overdue invoices'), 'on' => $oldest,
                'amount' => (float) $r->owed, 'currency_id' => (int) $r->currency, 'per' => 'once',
                'reasons' => $reasons,
                'links' => [['label' => 'Client\'s invoices', 'href' => 'clientsinvoices.php?userid=' . (int) $r->userid]],
            ];
        }
        BiFindings::sync('lost_no_followup', $found, null, date('Y-m-d', strtotime($today . ' -120 days')));

        return false;
    }

    // ── Shared ────────────────────────────────────────────────────────────────────────────────────────

    private static function lookback(): string
    {
        return date('Y-m-d', time() - Bi::settings()['lookback_days'] * 86400);
    }

    private static function monthly($amount, $cycle): float
    {
        $months = Bi::monthsOf((string) $cycle);

        return $months > 0 && (float) $amount > 0 ? round((float) $amount / $months, 2) : 0.0;
    }

    private static function megabytes(int $mb): string
    {
        return $mb >= 1024 ? number_format($mb / 1024, 1) . ' GB' : $mb . ' MB';
    }

    private static function cycleWord(string $cycle): string
    {
        $words = ['Monthly' => 'month', 'Quarterly' => 'quarter', 'Semi-Annually' => 'half year', 'Annually' => 'year', 'Biennially' => 'two years', 'Triennially' => 'three years'];

        return $words[$cycle] ?? 'cycle';
    }

    private static function invoiceLinks(array $ids): array
    {
        $links = [];
        foreach (array_unique(array_filter($ids)) as $id) {
            $links[] = ['label' => 'Invoice #' . (int) $id, 'href' => 'invoices.php?action=edit&id=' . (int) $id];
        }

        return $links;
    }

    /** @return array<int, int> client id => currency id */
    public static function currencyOf(array $clientIds): array
    {
        $out = [];
        foreach (array_chunk(array_values(array_unique(array_filter($clientIds))), 500) as $part) {
            foreach (Capsule::table('tblclients')->whereIn('id', $part)->pluck('currency', 'id') as $id => $currency) {
                $out[(int) $id] = (int) $currency;
            }
        }

        return $out;
    }

    /** @return array<int, array{name:string,type:string,module:string,package:string}> */
    private static function products(): array
    {
        if (self::$products === null) {
            self::$products = [];
            foreach (Capsule::table('tblproducts')->get(['id', 'name', 'type', 'servertype', 'configoption1']) as $p) {
                self::$products[(int) $p->id] = ['name' => (string) $p->name, 'type' => (string) $p->type, 'module' => strtolower((string) $p->servertype), 'package' => trim((string) $p->configoption1)];
            }
        }

        return self::$products;
    }

    /** Today's price of a product in a currency for a billing cycle; 0 when it is not sold that way. */
    public static function price(int $productId, int $currencyId, string $cycle): float
    {
        if (self::$prices === null) {
            self::$prices = [];
            foreach (Capsule::table('tblpricing')->where('type', 'product')->get() as $p) {
                self::$prices[(int) $p->relid][(int) $p->currency] = ['Monthly' => (float) $p->monthly, 'Quarterly' => (float) $p->quarterly, 'Semi-Annually' => (float) $p->semiannually,
                    'Annually' => (float) $p->annually, 'Biennially' => (float) $p->biennially, 'Triennially' => (float) $p->triennially];
            }
        }
        $price = (float) (self::$prices[$productId][$currencyId][$cycle] ?? 0);

        return $price > 0 ? $price : 0.0;
    }

    /** The cPanel product sold with a package name: the cheapest one when several share it. */
    private static function productOfPackage(string $package): int
    {
        $best = 0;
        $low = 0.0;
        foreach (self::products() as $id => $p) {
            if ($p['module'] !== 'cpanel' || strtolower($p['package']) !== strtolower(trim($package)) || $p['package'] === '') {
                continue;
            }
            $price = self::price($id, Bi::baseId(), 'Monthly') ?: self::price($id, Bi::baseId(), 'Annually') / 12;
            if ($best === 0 || ($price > 0 && ($low <= 0 || $price < $low))) {
                $best = $id;
                $low = $price;
            }
        }

        return $best;
    }

    private static function packagePrice(string $package, int $currencyId): float
    {
        $id = self::productOfPackage($package);
        if ($id === 0) {
            return 0.0;
        }

        return round(self::price($id, $currencyId, 'Monthly') ?: self::price($id, $currencyId, 'Annually') / 12, 2);
    }

    /** Active services joined to today's price row of their product in the client's currency (and the client's group, for its discount), minus the skipped client groups. */
    private static function priceBase()
    {
        $query = Capsule::table('tblhosting as h')->join('tblclients as c', 'c.id', '=', 'h.userid')
            ->join('tblpricing as p', function ($j) { $j->on('p.relid', '=', 'h.packageid')->on('p.currency', '=', 'c.currency')->where('p.type', 'product'); })
            ->leftJoin('tblclientgroups as g', 'g.id', '=', 'c.groupid')
            ->where('h.domainstatus', 'Active');
        $skip = Bi::settings()['skip_client_groups'];
        if ($skip) {
            $query->whereNotIn('c.groupid', $skip);
        }

        return $query;
    }

    private static function priceSql(): string
    {
        // Today's list price for the service's cycle, less the discount of the client's group.
        return "(CASE h.billingcycle WHEN 'Monthly' THEN p.monthly WHEN 'Quarterly' THEN p.quarterly WHEN 'Semi-Annually' THEN p.semiannually "
            . "WHEN 'Annually' THEN p.annually WHEN 'Biennially' THEN p.biennially WHEN 'Triennially' THEN p.triennially ELSE 0 END"
            . ' * (1 - COALESCE(g.discountpercent, 0) / 100.0))';
    }

    /** Tests: forget the price list and products read earlier. */
    public static function reset(): void
    {
        self::$prices = null;
        self::$products = null;
    }
}
