<?php

namespace SahdevCloud\Lib;

if (!defined("WHMCS")) {
    die("This file cannot be accessed directly");
}

use WHMCS\Database\Capsule;

/**
 * Business reports: income (6.10.29). Two views of one tab:
 *
 *   earned   money a client paid for a year is earned a month at a time. The nightly run spreads every paid
 *            recurring invoice line over the time it pays for, so the page can say what was earned each month
 *            and how much is paid for but not delivered yet.
 *   sources  how much of the income hangs on a few clients, one payment method, one country, one product
 *            group or one server.
 */
final class BiIncome
{
    /** Invoice line types that pay for a stretch of time, and the kind of item behind them. */
    const TYPES = ['Hosting' => 'h', 'PromoHosting' => 'h', 'Addon' => 'a', 'Domain' => 'd', 'DomainRegister' => 'd', 'DomainTransfer' => 'd', 'PromoDomain' => 'd'];
    const CHUNK = 1000;

    public static function report(array $view, array $params): array
    {
        $show = BiReports::picked($params, 'show', ['earned', 'sources'], 'earned');
        $report = $show === 'earned' ? self::earned($view) : self::sources($view);
        $report['controls'] = [BiReports::choice('show', 'Show', $show, ['earned' => 'Earned and prepaid', 'sources' => 'Where it comes from'])];

        return $report;
    }

    // ── The nightly spreading ─────────────────────────────────────────────────────────────────────────

    /**
     * One part of the spreading, until $deadline. Paid lines of the last 37 months are read (a three-year term
     * paid then still runs).
     *
     * @param array|null $state cursor and the sums so far
     * @return array{0: array|null, 1: bool} the state to carry on with, and whether it is done
     */
    public static function tick($state, float $deadline): array
    {
        $state = is_array($state) && isset($state['cursor']) ? $state : ['cursor' => 0, 'months' => [], 'prepaid' => []];
        $utc = new \DateTimeZone('UTC');
        $today = new \DateTimeImmutable(date('Y-m-d'), $utc);
        $since = $today->modify('-37 months')->format('Y-m-d');
        $lo = $today->modify('first day of this month')->modify('-12 months')->format('Y-m');
        $hi = $today->modify('first day of this month')->modify('+36 months')->format('Y-m');
        do {
            $rows = Capsule::table('tblinvoiceitems as i')->join('tblinvoices as v', 'v.id', '=', 'i.invoiceid')->join('tblclients as c', 'c.id', '=', 'v.userid')
                ->where('v.status', 'Paid')->where('v.datepaid', '>=', $since)->whereIn('i.type', array_keys(self::TYPES))->where('i.id', '>', $state['cursor'])
                ->orderBy('i.id')->limit(self::CHUNK)->get(['i.id', 'i.type', 'i.relid', 'i.amount', 'i.duedate', 'v.date', 'c.currency'])->all();
            $ids = ['h' => [], 'a' => [], 'd' => []];
            foreach ($rows as $r) {
                $ids[self::TYPES[(string) $r->type]][] = (int) $r->relid;
            }
            $months = ['h' => [], 'a' => [], 'd' => []];
            foreach (['h' => 'tblhosting', 'a' => 'tblhostingaddons'] as $kind => $table) {
                foreach (array_chunk(array_unique($ids[$kind]), 500) as $part) {
                    foreach (Capsule::table($table)->whereIn('id', $part)->pluck('billingcycle', 'id') as $id => $cycle) {
                        $months[$kind][(int) $id] = Bi::monthsOf((string) $cycle);
                    }
                }
            }
            foreach (array_chunk(array_unique($ids['d']), 500) as $part) {
                foreach (Capsule::table('tbldomains')->whereIn('id', $part)->pluck('registrationperiod', 'id') as $id => $years) {
                    $months['d'][(int) $id] = max(1, (int) $years) * 12;
                }
            }
            foreach ($rows as $r) {
                $start = substr((string) $r->duedate, 0, 10);
                if (!preg_match('/^[1-9]\d{3}-\d{2}-\d{2}$/', $start)) {
                    $start = substr((string) $r->date, 0, 10);
                }
                if (preg_match('/^[1-9]\d{3}-\d{2}-\d{2}$/', $start) && (float) $r->amount != 0.0) {
                    self::spread($state, (int) $r->currency, (float) $r->amount, new \DateTimeImmutable($start, $utc), (int) ($months[self::TYPES[(string) $r->type]][(int) $r->relid] ?? 0), $today, $lo, $hi);
                }
                $state['cursor'] = (int) $r->id;
            }
        } while (count($rows) === self::CHUNK && microtime(true) < $deadline);

        if (count($rows) === self::CHUNK) {
            return [$state, false];
        }
        $round = function (array $sums) { return array_map(function ($v) { return round($v, 2); }, $sums); };
        Bi::set('earned', ['day' => $today->format('Y-m-d'), 'months' => array_map($round, $state['months']), 'prepaid' => $round($state['prepaid'])]);

        return [null, true];
    }

    /** One paid line over the months it pays for, by days. A line for no stretch of time is earned on its day. */
    private static function spread(array &$state, int $currency, float $amount, \DateTimeImmutable $start, int $months, \DateTimeImmutable $today, string $lo, string $hi): void
    {
        $add = function (string $ym, float $part) use (&$state, $currency, $lo, $hi) {
            if ($ym >= $lo && $ym <= $hi) {
                $state['months'][$currency][$ym] = ($state['months'][$currency][$ym] ?? 0) + $part;
            }
        };
        if ($months <= 0) {
            $add($start->format('Y-m'), $amount);

            return;
        }
        $end = $start->modify('+' . $months . ' months');
        $days = max(1, (int) $start->diff($end)->days);
        for ($month = $start->modify('first day of this month'); $month < $end; $month = $next) {
            $next = $month->modify('first day of next month');
            $from = $start > $month ? $start : $month;
            $to = $end < $next ? $end : $next;
            if ($to > $from) {
                $add($month->format('Y-m'), $amount * $from->diff($to)->days / $days);
            }
        }
        // Not delivered yet: the days after today.
        $tomorrow = $today->modify('+1 day');
        $from = $start > $tomorrow ? $start : $tomorrow;
        if ($end > $from) {
            $state['prepaid'][$currency] = ($state['prepaid'][$currency] ?? 0) + $amount * $from->diff($end)->days / $days;
        }
    }

    // ── Earned and prepaid ────────────────────────────────────────────────────────────────────────────

    private static function earned(array $view): array
    {
        $how = BiReports::text('how', 'How this is counted', [
            'A client who pays a year in advance has paid for twelve months of service. That money is earned a month at a time; the rest is owed to the client as service.',
            'Earned: every paid invoice line for a service, an addon or a domain, spread by days over the time it pays for (the billing cycle from its due date).',
            'Paid for, not delivered yet: the part of those lines that pays for days after today. If you stopped trading today, this is the service you would still owe.',
            'Money received is everything that came in that month, tax included. Earned leaves out setup fees, one-time items and tax, so the two lines are not equal even over time.',
            'Refunds and credit notes are not taken off here.',
        ]);
        $e = Bi::get('earned');
        if (!is_array($e) || empty($e['day'])) {
            return ['notices' => [['tone' => 'info', 'text' => 'This fills in with the next nightly run. Press Refresh at the top to run it now.']], 'tiles' => [
                BiReports::tile('prepaid', 'Paid for, not delivered yet', '', ['state' => 'collecting', 'sub' => 'after the next run']),
                BiReports::tile('earned', 'Earned last month', '', ['state' => 'collecting', 'sub' => 'after the next run']),
            ], 'sections' => [$how]];
        }
        $today = $view['today'];
        $thisMonth = substr($today, 0, 7);
        $sum = function (string $ym, array $byCurrency) use ($view, $today) {
            // A month's amount at the rate of its last day, or of today for this month and later.
            $day = min($today, date('Y-m-t', strtotime($ym . '-01')));
            $total = 0.0;
            foreach ($byCurrency as $currency => $amount) {
                $total += (float) (Bi::conv($view, (float) $amount, (int) $currency, $day) ?? 0);
            }

            return $total;
        };
        $of = function (string $ym) use ($e, $sum) {
            $byCurrency = [];
            foreach ((array) $e['months'] as $currency => $months) {
                $byCurrency[$currency] = (float) ($months[$ym] ?? 0);
            }

            return $sum($ym, $byCurrency);
        };
        $received = self::received($today);
        $past = [];
        $next = [];
        for ($i = 12; $i >= 1; $i--) {
            $past[] = date('Y-m', strtotime($thisMonth . '-01 -' . $i . ' months'));
        }
        for ($i = 1; $i <= 12; $i++) {
            $next[] = date('Y-m', strtotime($thisMonth . '-01 +' . $i . ' months'));
        }
        $earnedPast = array_map($of, $past);
        $cashPast = array_map(function ($ym) use ($received, $sum) { return $sum($ym, (array) ($received[$ym] ?? [])); }, $past);
        $ahead = array_map($of, $next);
        $prepaid = 0.0;
        $byCurrency = [];
        foreach ((array) $e['prepaid'] as $currency => $amount) {
            $prepaid += (float) (Bi::conv($view, (float) $amount, (int) $currency, $today) ?? 0);
            if ((float) $amount > 0 && isset(Bi::currencies()[(int) $currency])) {
                $byCurrency[] = ['cur' => Bi::currencies()[(int) $currency]['code'], 'amount' => Bi::cell((float) $amount, (int) $currency)];
            }
        }
        $last = $past[11];
        $usual = array_sum(array_slice($earnedPast, 9)) / 3;
        $round = function (array $values) { return array_map(function ($v) { return round($v, 2); }, $values); };
        $sections = [
            BiReports::chart('earned', 'Earned and received, last 12 months', ['type' => 'line', 'unit' => Bi::unit($view), 'x' => $past,
                'series' => [['name' => 'Earned', 'values' => $round($earnedPast)], ['name' => 'Money received', 'values' => $round($cashPast)]]],
                ['note' => 'Received jumps when yearly invoices are paid. Earned is the steadier line: it is what your service was worth each month.']),
            BiReports::chart('ahead', 'Already paid for, next 12 months', ['type' => 'bars', 'unit' => Bi::unit($view), 'x' => $next, 'series' => [['name' => 'Paid in advance', 'values' => $round($ahead)]]],
                ['note' => 'Service you still have to deliver for money that is already in.']),
        ];
        if (count($byCurrency) > 1 && $view['mode'] !== 'native') {
            $sections[] = BiReports::table('prepaid', 'Paid for, not delivered yet, by currency', [['cur', 'Currency'], ['amount', 'Amount', 'money']], $byCurrency,
                ['note' => 'In each client\'s own currency. A moving exchange rate changes what this is worth to you, not what you owe.']);
        }
        $sections[] = $how;

        return [
            'notices' => [],
            'tiles' => [
                BiReports::tile('prepaid', 'Paid for, not delivered yet', Bi::viewCell($view, $prepaid), ['sub' => 'service time clients already paid for']),
                BiReports::tile('cover', 'That is', $usual > 0 ? ['d' => number_format($prepaid / $usual, 1) . ' months', 'v' => round($prepaid / $usual, 1)] : ['d' => "\u{2014}", 'v' => 0, 'tone' => 'muted'],
                    ['sub' => 'of what you usually earn in a month']),
                BiReports::tile('earned', 'Earned in ' . date('M Y', strtotime($last . '-01')), Bi::viewCell($view, $earnedPast[11]), ['delta' => BiReports::delta($earnedPast[11], $earnedPast[10], true, 'against the month before')]),
                BiReports::tile('cash', 'Received in ' . date('M Y', strtotime($last . '-01')), Bi::viewCell($view, $cashPast[11]), ['sub' => 'all payments, tax included']),
            ],
            'sections' => $sections,
        ];
    }

    /** @return array<string, array<int, float>> "2026-11" => currency id => money in minus money out, for the last 12 full months */
    private static function received(string $today): array
    {
        return (array) Bi::cached('received:' . substr($today, 0, 7), 21600, function () use ($today) {
            $out = [];
            for ($i = 12; $i >= 1; $i--) {
                $from = date('Y-m-01', strtotime(substr($today, 0, 7) . '-01 -' . $i . ' months'));
                $to = date('Y-m-01', strtotime($from . ' +1 month'));
                $rows = Capsule::table('tblaccounts as a')->join('tblclients as c', 'c.id', '=', 'a.userid')->where('a.date', '>=', $from)->where('a.date', '<', $to)->whereRaw('NOT ' . Bi::noteSql('a'))
                    ->groupBy('c.currency')->selectRaw('c.currency AS cur, SUM(a.amountin - a.amountout) AS total')->get();
                foreach ($rows as $r) {
                    $out[substr($from, 0, 7)][(int) $r->cur] = round((float) $r->total, 2);
                }
            }

            return $out;
        });
    }

    // ── Where the income comes from ───────────────────────────────────────────────────────────────────

    private static function sources(array $view): array
    {
        $today = $view['today'];
        $conv = function ($amount, $currency) use ($view, $today) { return (float) (Bi::conv($view, (float) $amount, (int) $currency, $today) ?? 0); };
        $items = function () { return Capsule::table(Bi::ITEMS . ' as i')->where('i.mrr', '>', 0); };

        // Clients
        $clients = [];
        foreach ($items()->groupBy('i.client_id', 'i.currency_id')->selectRaw('i.client_id AS id, i.currency_id AS cur, SUM(i.mrr) AS mrr')->get() as $r) {
            $clients[(int) $r->id] = ($clients[(int) $r->id] ?? 0) + $conv($r->mrr, $r->cur);
        }
        $clients = array_filter($clients);
        arsort($clients);
        $total = array_sum($clients);
        $share = function (float $part) use ($total) { return $total > 0 ? $part / $total * 100 : 0.0; };
        $top = array_slice($clients, 0, 10, true);
        $names = BiReports::clientNames(array_keys($top));
        $rows = [];
        $running = 0.0;
        foreach ($top as $id => $amount) {
            $running += $amount;
            $rows[] = ['client' => BiReports::clientCell((int) $id, $names), 'mrr' => Bi::viewCell($view, $amount), 'share' => BiReports::percent($share($amount), 1), 'sum' => BiReports::percent($share($running), 1)];
        }
        $first = $top ? (float) reset($top) : 0.0;
        $ten = array_sum($top);

        // One table per way of cutting the same recurring income.
        $cut = function (string $key, string $title, string $label, array $sums, int $keep = 10) use ($view, $share) {
            arsort($sums);
            $rows = [];
            $rest = 0.0;
            $i = 0;
            foreach ($sums as $name => $amount) {
                if ($amount <= 0) {
                    continue;
                }
                if (++$i > $keep) {
                    $rest += $amount;
                    continue;
                }
                $rows[] = ['name' => (string) $name, 'amount' => Bi::viewCell($view, $amount), 'share' => BiReports::percent($share($amount), 1)];
            }
            if ($rest > 0) {
                $rows[] = ['name' => ['d' => 'All others', 'tone' => 'muted'], 'amount' => Bi::viewCell($view, $rest), 'share' => BiReports::percent($share($rest), 1)];
            }

            return [BiReports::table($key, $title, [['name', $label], ['amount', 'A month', 'money'], ['share', 'Share', 'percent']], $rows, ['width' => 'half', 'empty' => 'No recurring income yet.']), $sums];
        };

        $byCountry = [];
        foreach ($items()->join('tblclients as c', 'c.id', '=', 'i.client_id')->groupBy('c.country', 'i.currency_id')->selectRaw('c.country AS name, i.currency_id AS cur, SUM(i.mrr) AS mrr')->get() as $r) {
            $name = trim((string) $r->name) !== '' ? strtoupper((string) $r->name) : 'Not set';
            $byCountry[$name] = ($byCountry[$name] ?? 0) + $conv($r->mrr, $r->cur);
        }
        $byGroup = ['Addons' => 0.0, 'Domains' => 0.0];
        foreach ($items()->where('i.kind', '<>', 'h')->groupBy('i.kind', 'i.currency_id')->selectRaw('i.kind AS kind, i.currency_id AS cur, SUM(i.mrr) AS mrr')->get() as $r) {
            $byGroup[$r->kind === 'a' ? 'Addons' : 'Domains'] += $conv($r->mrr, $r->cur);
        }
        $groupOf = [];
        try {
            $groups = array_map('html_entity_decode', Capsule::table('tblproductgroups')->pluck('name', 'id')->all());
            foreach (Capsule::table('tblproducts')->get(['id', 'gid']) as $p) {
                $groupOf[(int) $p->id] = (string) ($groups[(int) $p->gid] ?? '');
            }
        } catch (\Throwable $e) {
            // No product groups to read: every service counts under "Hosting".
        }
        $byServer = [];
        $serverNames = [];
        try {
            $serverNames = Capsule::table('tblservers')->pluck('name', 'id')->all();
        } catch (\Throwable $e) {
            // No server names: the numbers are shown.
        }
        $rowsH = $items()->where('i.kind', 'h')->groupBy('i.product_id', 'i.server_id', 'i.currency_id')->selectRaw('i.product_id AS pid, i.server_id AS sid, i.currency_id AS cur, SUM(i.mrr) AS mrr')->get();
        foreach ($rowsH as $r) {
            $amount = $conv($r->mrr, $r->cur);
            $group = ($groupOf[(int) $r->pid] ?? '') !== '' ? $groupOf[(int) $r->pid] : 'Hosting';
            $byGroup[$group] = ($byGroup[$group] ?? 0) + $amount;
            if ((int) $r->sid > 0) {
                $name = (string) ($serverNames[(int) $r->sid] ?? 'Server #' . (int) $r->sid);
                $byServer[$name] = ($byServer[$name] ?? 0) + $amount;
            }
        }

        // Payment methods: money in over 12 months, each payment at its own rate.
        $labels = [];
        try {
            $labels = Capsule::table('tblpaymentgateways')->where('setting', 'name')->pluck('value', 'gateway')->all();
        } catch (\Throwable $e) {
            // No names: the gateway's own key is shown.
        }
        $since = date('Y-m-d', strtotime($today . ' -365 days'));
        $byMethod = [];
        $paid = 0.0;
        $query = Capsule::table('tblaccounts as a')->join('tblclients as c', 'c.id', '=', 'a.userid')->where('a.date', '>=', $since)->where('a.amountin', '>', 0)->whereRaw('NOT ' . Bi::noteSql('a'));
        if ($view['mode'] === 'native') {
            $query->where('c.currency', $view['currency']);
        }
        $sql = $view['mode'] === 'native' ? 'SUM(a.amountin)' : 'SUM(a.amountin / CASE WHEN a.rate > 0 THEN a.rate ELSE 1 END)';
        foreach ($query->groupBy('a.gateway')->selectRaw('a.gateway AS name, ' . $sql . ' AS total')->get() as $r) {
            $key = trim((string) $r->name);
            $name = $key === '' ? 'Not recorded' : (string) ($labels[$key] ?? ucfirst($key));
            $amount = $view['mode'] === 'native' ? (float) $r->total : (float) $r->total * Bi::rateOn($view['currency'], $today);
            $byMethod[$name] = ($byMethod[$name] ?? 0) + $amount;
            $paid += $amount;
        }
        arsort($byMethod);
        $methodRows = [];
        foreach ($byMethod as $name => $amount) {
            $methodRows[] = ['name' => (string) $name, 'amount' => Bi::viewCell($view, $amount), 'share' => BiReports::percent($paid > 0 ? $amount / $paid * 100 : 0, 1)];
        }
        $topMethod = $byMethod ? (float) reset($byMethod) : 0.0;
        $methodShare = $paid > 0 ? $topMethod / $paid * 100 : 0.0;

        list($countryTable, $byCountry) = $cut('countries', 'By country', 'Country', $byCountry);
        list($groupTable) = $cut('groups', 'By product group', 'Group', $byGroup);
        list($serverTable, $byServer) = $cut('servers', 'By server', 'Server', $byServer);
        $topServer = $byServer ? (float) reset($byServer) : 0.0;

        $notices = [];
        if ($share($first) >= 10) {
            $notices[] = ['tone' => 'warn', 'text' => 'One client brings ' . number_format($share($first), 1) . '% of your recurring income. Losing that one client would be felt at once.'];
        }
        if ($methodShare >= 80 && count($byMethod) > 0) {
            $notices[] = ['tone' => 'warn', 'text' => number_format($methodShare, 0) . '% of your payments come in through ' . (string) key($byMethod) . '. If that account is frozen or closed, almost nothing comes in until another way is set up.'];
        }
        if ($share($topServer) >= 50 && count($byServer) > 1) {
            $notices[] = ['tone' => 'warn', 'text' => 'One server carries ' . number_format($share($topServer), 0) . '% of your recurring income. An outage there touches most of your clients.'];
        }

        return [
            'notices' => $notices,
            'tiles' => [
                BiReports::tile('one', 'Biggest client', BiReports::percent($share($first), 1) + ($share($first) >= 10 ? ['tone' => 'warn'] : []), ['sub' => 'of recurring income, ' . Bi::money($first, $view['currency']) . ' a month']),
                BiReports::tile('ten', 'Ten biggest clients', BiReports::percent($share($ten), 1), ['sub' => 'of recurring income, of ' . number_format(count($clients)) . ' paying clients']),
                BiReports::tile('method', 'Biggest payment method', BiReports::percent($methodShare) + ($methodShare >= 80 ? ['tone' => 'warn'] : []),
                    ['sub' => $byMethod ? (string) key($byMethod) . ', of money in over 12 months' : 'no payment in the last 12 months']),
                BiReports::tile('server', 'Busiest server', BiReports::percent($share($topServer)) + ($share($topServer) >= 50 && count($byServer) > 1 ? ['tone' => 'warn'] : []),
                    ['sub' => $byServer ? (string) key($byServer) . ', of recurring income' : 'no service is on a server']),
            ],
            'sections' => [
                BiReports::table('clients', 'Ten biggest clients', [['client', 'Client'], ['mrr', 'A month', 'money'], ['share', 'Share', 'percent'], ['sum', 'Together so far', 'percent']], $rows,
                    ['width' => 'half', 'empty' => 'No recurring income yet.']),
                BiReports::table('methods', 'By payment method, last 12 months', [['name', 'Payment method'], ['amount', 'Money in', 'money'], ['share', 'Share', 'percent']], $methodRows,
                    ['width' => 'half', 'empty' => 'No payment in the last 12 months.']),
                $countryTable, $groupTable, $serverTable,
                BiReports::text('how', 'How this is counted', [
                    'Clients, countries, product groups and servers: today\'s recurring income a month, from the last run.',
                    'Payment methods: money that came in over the last 12 months, by the method WHMCS recorded on each payment.',
                    'A warning shows when one client brings 10% or more, one payment method 80% or more, or one server half or more.',
                ]),
            ],
        ];
    }
}
