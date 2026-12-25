<?php

namespace SahdevCloud\Lib;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

use WHMCS\Database\Capsule;

/**
 * Business reports: the Overview and its "Why did this change?" drill-downs (6.10.24).
 *
 * Recurring revenue comes from the saved daily totals (BiSnapshot), per currency. What changed between two days
 * is the ledger; in the "actual rates" view the part no client caused is shown on its own line, "Exchange rate":
 *   closing - opening = new + expansion + reactivation - contraction - churn + exchange rate.
 * Money in is read from WHMCS's transactions, each at the rate WHMCS saved on it, and a part month is compared
 * with the same days of the month before.
 */
final class BiRevenue
{
    const MOVES = ['new' => 'New clients', 'expansion' => 'Upgrades and added items', 'reactivation' => 'Clients who came back',
        'contraction' => 'Downgrades and removed items', 'churn' => 'Clients lost'];
    const KINDS = ['h' => 'Hosting and services', 'a' => 'Addons', 'd' => 'Domains'];

    public static function overview(array $view, array $params): array
    {
        $span = self::span($view);
        if ($span === null) {
            return ['notices' => [['tone' => 'info', 'text' => 'Sahdev is reading your services for the first time. The numbers appear when that is done.']]];
        }
        list($then, $last) = $span;
        $today = $view['today'];
        $now = self::snap($last);
        $was = self::snap($then);
        $mrrNow = self::total($view, $now['mrr'], $last);
        $mrrWas = self::total($view, $was['mrr'], $then);
        $hasHistory = $then < $last;
        $sinceLabel = self::sinceLabel($view, $then);

        $notices = [];
        if (!$hasHistory || $then > date('Y-m-d', strtotime($today . ' -' . $view['period'] . ' days'))) {
            $notices[] = ['tone' => 'info', 'text' => 'Sahdev started keeping these numbers on ' . BiReports::day((string) Bi::get('baseline_day', $then))
                . '. Changes and trends are counted from that day and fill in day by day.'];
        }
        if ($view['mode'] === 'native') {
            $notices[] = ['tone' => 'info', 'text' => 'Per currency: only clients billed in ' . self::code($view['currency']) . ', in ' . self::code($view['currency']) . '. Nothing is converted.'];
        } elseif ($view['mode'] === 'fixed') {
            $notices[] = ['tone' => 'info', 'text' => 'Fixed rate: every day is converted at today\'s exchange rates, so a change here is a real change, not a rate change.'];
        }

        // Tiles
        $cash = self::cashTile($view);
        $lost = self::lostCount($view, $then, $last);
        $startClients = self::clients($view, $was['clients']);
        $lostStart = self::lostCount($view, $then, $last, true);
        $nowClients = self::clients($view, $now['clients']);
        $overdue = self::overdue($view);
        $frt = self::firstReply();

        $tiles = [
            BiReports::tile('mrr', 'Recurring revenue', Bi::viewCell($view, $mrrNow), [
                'sub' => 'per month: services, addons and domains',
                'delta' => $hasHistory ? BiReports::delta($mrrNow, $mrrWas, true, $sinceLabel) : null,
                'why' => ['key' => 'mrr_change', 'params' => (object) []],
            ]),
            BiReports::tile('cash', 'Money in this month', Bi::viewCell($view, $cash['this']), [
                'sub' => $cash['label'],
                'delta' => BiReports::delta($cash['this'], $cash['last'], true, 'vs the same days last month'),
                'why' => ['key' => 'income_change', 'params' => (object) []],
            ]),
            BiReports::tile('lost', 'Clients lost', ['d' => (string) $lost, 'v' => $lost, 'tone' => $lost > 0 ? 'bad' : 'good'], [
                'sub' => $hasHistory
                    ? ($startClients > 0 && $lostStart <= $startClients ? number_format($lostStart / $startClients * 100, 1) . '% of ' . number_format($startClients) . ' paying clients, ' : '') . $sinceLabel
                    : 'counted from today',
                'why' => $lost > 0 ? ['key' => 'lost_clients', 'params' => (object) []] : null,
            ]),
            BiReports::tile('overdue', 'Overdue invoices', Bi::viewCell($view, $overdue['total'], $overdue['total'] > 0 ? ['tone' => 'warn'] : []), [
                'sub' => number_format($overdue['count']) . ($overdue['count'] === 1 ? ' invoice' : ' invoices') . ' past the due date'
                    . ($overdue['coming'] > 0 ? '; ' . Bi::money($overdue['coming'], $view['currency']) . ' more is not due yet' : ''),
                'why' => $overdue['count'] > 0 ? ['key' => 'unpaid', 'params' => (object) []] : null,
            ]),
            BiReports::tile('clients', 'Paying clients', ['d' => number_format($nowClients), 'v' => $nowClients], [
                'sub' => $nowClients > 0 ? 'average ' . Bi::money($mrrNow / $nowClients, $view['currency']) . ' a month each' : 'no recurring income yet',
                'delta' => $hasHistory ? BiReports::delta($nowClients, $startClients, true, $sinceLabel) : null,
            ]),
            BiReports::tile('first_reply', 'First reply', ['d' => $frt['count'] > 0 ? self::hours($frt['median']) : '—', 'v' => $frt['median']], [
                'sub' => $frt['count'] > 0 ? 'median, ' . number_format($frt['count']) . ' tickets in 30 days' : 'no answered tickets in 30 days',
            ]),
        ];

        // Sections
        $sections = [];
        $trend = self::trend($view, $then, $last);
        $sections[] = count($trend['x']) > 1
            ? BiReports::chart('mrr_trend', 'Recurring revenue', ['type' => 'line', 'unit' => Bi::unit($view), 'x' => $trend['x'],
                'series' => [['name' => 'Recurring revenue', 'values' => $trend['values']]]], ['note' => 'One point per day, ' . $sinceLabel . '.'])
            : BiReports::text('mrr_trend', 'Recurring revenue', ['The trend line starts tomorrow: Sahdev saves one point per day from ' . BiReports::day($then) . '.'], ['width' => 'half']);
        $sections[] = $hasHistory
            ? BiReports::chart('movement', 'What changed, ' . $sinceLabel, ['type' => 'waterfall', 'unit' => Bi::unit($view),
                'steps' => self::waterfall($view, $then, $last, $mrrWas, $mrrNow)], ['note' => 'Open "Why?" on Recurring revenue for the clients behind each step.'])
            : BiReports::text('movement', 'What changed', ['New clients, upgrades, downgrades, clients lost and the exchange-rate effect are listed here from tomorrow.'], ['width' => 'half']);

        $months = self::cashMonths($view);
        $sections[] = BiReports::chart('cash_months', 'Money in per month', ['type' => 'bars', 'unit' => Bi::unit($view), 'x' => $months['x'],
            'series' => [['name' => 'Money in', 'values' => $months['values']]]],
            ['note' => 'Payments less refunds, each at the exchange rate WHMCS saved on it. ' . date('M Y', strtotime($today)) . ' is the month so far.']);
        $sections[] = BiReports::chart('overdue_age', 'Overdue invoices by age', ['type' => 'bars', 'unit' => Bi::unit($view),
            'x' => ['1 to 30 days', '31 to 60 days', '61 to 90 days', 'Over 90 days'], 'series' => [['name' => 'Overdue', 'values' => $overdue['buckets']]]],
            ['note' => 'Counted from the due date. Invoices that are not due yet are left out.']);

        $sections[] = self::byCurrency($view, $now, $was, $then, $last);
        $sections[] = self::byKind($view, $now, $last, $mrrNow);
        $sections[] = self::topProducts($view, $last, $mrrNow);
        $sections[] = BiReports::text('how', 'How this is counted', [
            'Recurring revenue: every active service, addon and domain with a recurring price, as a monthly amount (a yearly price divided by 12). Suspended, cancelled, free and one-time items are not counted.',
            'Each amount stays in the client\'s own currency. Sahdev saves the exchange rates of each day, so an old day is never recalculated with a new rate.',
            'Clients lost: clients whose recurring income went to zero. A client who drops one plan and keeps another is a downgrade, not a lost client.',
        ]);

        // 6.10.30: the owner's goals as a table, and their notes as marks on the charts.
        return BiGoals::apply(['notices' => $notices, 'tiles' => $tiles, 'sections' => $sections], $view);
    }

    /** Why recurring revenue changed: the steps, then the biggest single changes with their clients. */
    public static function mrrChange(array $view, array $params): array
    {
        $span = self::span($view);
        if ($span === null || $span[0] >= $span[1]) {
            return ['notices' => [['tone' => 'info', 'text' => 'Changes are listed from the day after Sahdev started keeping these numbers.']]];
        }
        list($then, $last) = $span;
        $mrrNow = self::total($view, self::snap($last)['mrr'], $last);
        $mrrWas = self::total($view, self::snap($then)['mrr'], $then);

        $query = Capsule::table(Bi::MOVES)->where('day', '>', $then)->where('day', '<=', $last);
        if ($view['mode'] === 'native') {
            $query->where('currency_id', $view['currency']);
        }
        $lines = $query->orderByRaw('ABS(delta / rate) DESC')->limit(50)->get()->all();
        $names = BiReports::clientNames(array_map(function ($l) { return (int) $l->client_id; }, $lines));
        $items = BiReports::itemCells(array_map(function ($l) { return [(string) $l->kind, (int) $l->rel_id]; }, $lines));
        $rows = [];
        foreach ($lines as $l) {
            $delta = (float) $l->delta;
            $rows[] = [
                'day' => BiReports::day((string) $l->day),
                'client' => BiReports::clientCell((int) $l->client_id, $names),
                'item' => $items[$l->kind . ':' . (int) $l->rel_id] ?? ['d' => self::KINDS[$l->kind] ?? 'Item'],
                'move' => self::MOVES[$l->move] ?? (string) $l->move,
                'delta' => Bi::cell($delta, (int) $l->currency_id, ['d' => ($delta > 0 ? '+' : '') . Bi::money($delta, (int) $l->currency_id), 'tone' => $delta > 0 ? 'good' : 'bad']),
            ];
        }
        $lines = ['Each change is in the client\'s own currency, per month.'];
        if ($view['mode'] === 'actual') {
            $lines[] = 'Exchange rate: the part of the change that no client caused. The same ' . self::code(self::otherCurrency($view['currency']))
                . ' income is worth more or less in ' . self::code($view['currency']) . ' when the rate moves. Choose "Fixed rate" to see the change without it.';
        }

        return ['sections' => [
            BiReports::chart('movement', 'From ' . BiReports::day($then) . ' to ' . BiReports::day($last), ['type' => 'waterfall', 'unit' => Bi::unit($view),
                'steps' => self::waterfall($view, $then, $last, $mrrWas, $mrrNow)], ['width' => 'full']),
            BiReports::table('moves', 'The biggest changes', [['day', 'Day', 'date'], ['client', 'Client', 'text'], ['item', 'What', 'text'], ['move', 'Counted as', 'text'], ['delta', 'Change a month', 'money']],
                $rows, ['empty' => 'No client changed anything in this time.']),
            BiReports::text('how', 'How to read this', $lines),
        ]];
    }

    /** Why money in changed: per currency, the same days of this and last month, and how much of it is the rate. */
    public static function incomeChange(array $view, array $params): array
    {
        $ranges = self::monthRanges($view['today']);
        $this_ = self::cash($ranges['this'][0], $ranges['this'][1]);
        $last = self::cash($ranges['last'][0], $ranges['last'][1]);
        $base = Bi::baseId();
        $rows = [];
        $volume = $rate = 0.0;
        foreach (Bi::currencies() as $id => $c) {
            $t = $this_[$id] ?? ['native' => 0.0, 'base' => 0.0];
            $l = $last[$id] ?? ['native' => 0.0, 'base' => 0.0];
            if (abs($t['native']) < 0.005 && abs($l['native']) < 0.005) {
                continue;
            }
            // The rate each period's money really came in at: its own amount over its base-currency value.
            $rateThis = abs($t['base']) > 0.005 ? $t['native'] / $t['base'] : $c['rate'];
            $rateLast = abs($l['base']) > 0.005 ? $l['native'] / $l['base'] : $rateThis;
            $volumePart = ($t['native'] - $l['native']) / $rateLast;
            $ratePart = $t['native'] * (1 / $rateThis - 1 / $rateLast);
            $volume += $volumePart;
            $rate += $ratePart;
            $growth = BiReports::delta($t['native'], $l['native'], true, '');
            $rows[] = [
                'code' => $c['code'],
                'this' => Bi::cell($t['native'], $id),
                'last' => Bi::cell($l['native'], $id),
                'growth' => $growth ? ['d' => $growth['d'], 'tone' => $growth['tone']] : '—',
                'rate_this' => $id === $base ? '—' : number_format($rateThis, 2),
                'rate_last' => $id === $base ? '—' : number_format($rateLast, 2),
                'rate_effect' => $id === $base ? '—' : Bi::cell($ratePart, $base, ['tone' => abs($ratePart) < 0.005 ? 'muted' : ($ratePart > 0 ? 'good' : 'bad')]),
            ];
        }
        $baseCode = self::code($base);

        return [
            'notices' => [['tone' => 'info', 'text' => 'Compared: ' . self::rangeLabel($ranges['this']) . ' with ' . self::rangeLabel($ranges['last']) . '. Payments less refunds.']],
            'tiles' => [
                BiReports::tile('volume', 'Real change', Bi::cell($volume, $base, ['tone' => $volume >= 0 ? 'good' : 'bad']), ['sub' => 'clients paid more or less, in ' . $baseCode]),
                BiReports::tile('rate', 'Exchange rate effect', Bi::cell($rate, $base, ['tone' => abs($rate) < 0.005 ? 'muted' : ($rate > 0 ? 'good' : 'bad')]),
                    ['sub' => 'the same money is worth more or less in ' . $baseCode]),
            ],
            'sections' => [
                BiReports::table('by_currency', 'By currency', [['code', 'Currency', 'text'], ['this', 'This month so far', 'money'], ['last', 'Same days last month', 'money'],
                    ['growth', 'Change', 'percent'], ['rate_this', 'Rate now', 'number'], ['rate_last', 'Rate then', 'number'], ['rate_effect', 'Rate effect in ' . $baseCode, 'money']],
                    $rows, ['empty' => 'No payments in these days.']),
                BiReports::text('how', 'How to read this', [
                    '"Change" compares each currency with itself, so an exchange rate cannot make it look better or worse.',
                    'Rate: how many units of the currency made one ' . $baseCode . ' on the payments of those days, as WHMCS saved it on each payment.',
                    'Rate effect: what the rate change alone added to or took from the ' . $baseCode . ' total.',
                ]),
            ],
        ];
    }

    /** Overdue invoices, biggest first (in the base currency), with what is still owed. */
    public static function unpaid(array $view, array $params): array
    {
        $today = $view['today'];
        $page = max(1, (int) ($params['page'] ?? 1));
        $per = 25;
        $query = Capsule::table('tblinvoices as i')->join('tblclients as c', 'c.id', '=', 'i.userid')->leftJoin('tblcurrencies as cu', 'cu.id', '=', 'c.currency')
            ->where('i.status', 'Unpaid')->where('i.duedate', '<', $today)->whereRaw(self::owedSql() . ' > 0.004');
        if ($view['mode'] === 'native') {
            $query->where('c.currency', $view['currency']);
        }
        $total = (clone $query)->count();
        $list = $query->orderByRaw(self::owedSql() . ' / CASE WHEN cu.rate > 0 THEN cu.rate ELSE 1 END DESC')->orderBy('i.id')->offset(($page - 1) * $per)->limit($per)
            ->selectRaw('i.id, i.userid, i.duedate, i.total, c.currency, ' . Bi::paidSql() . ' AS paid')->get()->all();
        $names = BiReports::clientNames(array_map(function ($r) { return (int) $r->userid; }, $list));
        $rows = [];
        foreach ($list as $r) {
            $days = (int) round((strtotime($today) - strtotime(substr((string) $r->duedate, 0, 10))) / 86400); // round: a clock change makes a day 23 or 25 hours
            $rows[] = [
                'invoice' => ['d' => '#' . (int) $r->id, 'href' => 'invoices.php?action=edit&id=' . (int) $r->id],
                'client' => BiReports::clientCell((int) $r->userid, $names),
                'due' => BiReports::day((string) $r->duedate),
                'days' => ['d' => number_format($days), 'v' => $days, 'tone' => $days > 60 ? 'bad' : ($days > 30 ? 'warn' : 'muted')],
                'owed' => Bi::cell((float) $r->total - (float) $r->paid, (int) $r->currency),
            ];
        }

        return ['sections' => [BiReports::table('invoices', 'Unpaid and past the due date', [['invoice', 'Invoice', 'mono'], ['client', 'Client', 'text'], ['due', 'Due', 'date'],
            ['days', 'Days late', 'number'], ['owed', 'Still owed', 'money']], $rows, ['empty' => 'No invoice is overdue.', 'total' => $total, 'page' => $page, 'per_page' => $per])]];
    }

    /** The clients whose recurring income went to zero in the period. */
    public static function lostClients(array $view, array $params): array
    {
        $span = self::span($view);
        if ($span === null) {
            return [];
        }
        $query = Capsule::table(Bi::MOVES)->where('move', 'churn')->where('day', '>', $span[0])->where('day', '<=', $span[1]);
        if ($view['mode'] === 'native') {
            $query->where('currency_id', $view['currency']);
        }
        $list = $query->groupBy('client_id', 'currency_id')->selectRaw('client_id, currency_id, SUM(delta) AS lost, MAX(day) AS day, COUNT(*) AS items')
            ->orderByRaw('MAX(day) DESC')->limit(100)->get()->all();
        $names = BiReports::clientNames(array_map(function ($r) { return (int) $r->client_id; }, $list));
        $rows = [];
        foreach ($list as $r) {
            $rows[] = [
                'day' => BiReports::day((string) $r->day),
                'client' => BiReports::clientCell((int) $r->client_id, $names),
                'items' => (int) $r->items,
                'lost' => Bi::cell(abs((float) $r->lost), (int) $r->currency_id, ['tone' => 'bad']),
            ];
        }

        return ['sections' => [
            BiReports::table('lost', 'Clients with no recurring income left', [['day', 'Day', 'date'], ['client', 'Client', 'text'], ['items', 'Items ended', 'number'], ['lost', 'Lost a month', 'money']],
                $rows, ['empty' => 'No client was lost in this time.']),
            BiReports::text('how', 'How this is counted', ['A client is lost on the day their last recurring service, addon or domain stops being active. If they come back, they are counted under "Clients who came back".']),
        ]];
    }

    /** What the old Organization Intelligence page showed about the team and Sahdev itself. */
    public static function team(array $view, array $params): array
    {
        // 6.10.30: with the add-on, two more views. Without it this tab is what it was.
        if (!Bi::unlocked()) {
            return self::teamWeek();
        }
        $show = BiReports::picked($params, 'show', ['week', 'quality', 'value'], 'week');
        $controls = [BiReports::choice('show', 'Show', $show, ['week' => 'This week', 'quality' => 'Support quality', 'value' => 'Sahdev\'s value'])];

        return ['controls' => $controls] + ($show === 'quality' ? BiSupport::quality($view) : ($show === 'value' ? BiSupport::value($view) : self::teamWeek()));
    }

    private static function teamWeek(): array
    {
        $notices = [];
        $tiles = [];
        $sections = [];
        try {
            $saved = StaffStats::timeSaved();
            $c = $saved['counts'];
            $tiles[] = BiReports::tile('time_saved', 'Time saved by Sahdev this month', ['d' => $saved['hours'] . ' hrs', 'v' => (float) $saved['hours']], [
                'sub' => (int) $c['autopilot_reply'] . ' Autopilot replies, ' . (int) $c['autopilot_draft'] . ' drafts, ' . (int) $c['check_run'] . ' checks, ' . (int) $c['fix_applied'] . ' fixes. A careful estimate.',
            ]);
        } catch (\Throwable $e) {
            // Staff stats are not on this install yet.
        }
        try {
            $top = TopProblems::week();
            $rows = [];
            foreach ($top['problems'] as $p) {
                $links = [];
                foreach ($p['examples'] as $tid) {
                    $links[] = ['d' => '#' . (int) $tid, 'href' => 'supporttickets.php?action=view&id=' . (int) $tid];
                }
                $rows[] = [
                    'topic' => (string) $p['topic'],
                    'count' => (int) $p['count'],
                    'before' => (int) $p['last_week'],
                    'examples' => ['d' => '', 'links' => $links],
                    'next' => $p['suggestion'] === 'incident'
                        ? ['d' => 'Server or product issue: open Incident Center', 'href' => 'addonmodules.php?module=sahdevcloud&action=incidents']
                        : ['d' => 'Write a knowledge-base article', 'href' => 'supportkb.php'],
                ];
            }
            $sections[] = BiReports::table('top_problems', 'Top problems last week', [['topic', 'Topic', 'text'], ['count', 'Tickets', 'number'], ['before', 'Week before', 'number'],
                ['examples', 'Examples', 'text'], ['next', 'Next step', 'text']], $rows,
                ['empty' => 'No new tickets last week.', 'note' => (int) $top['tickets'] . ' new tickets, ' . BiReports::day((string) $top['from']) . ' to ' . BiReports::day((string) $top['to']) . '. Fix the cause once and these tickets stop coming.']);
        } catch (\Throwable $e) {
            // Top problems are not on this install yet.
        }
        try {
            foreach (MetricsIntelligenceService::getActiveAnomalies() as $a) {
                $notices[] = ['tone' => in_array($a->severity, ['critical', 'warning'], true) ? 'warn' : 'info',
                    'text' => trim(strip_tags((string) $a->title)) . ': ' . trim(strip_tags((string) $a->description))];
            }
            if (!$notices) {
                $notices[] = ['tone' => 'good', 'text' => 'No payment gateway spikes, ageing debt or slow-reply alerts right now.'];
            }
            $gateways = MetricsIntelligenceService::getGatewayHealthMetrics();
            $rows = [];
            foreach ((array) ($gateways['gateways'] ?? []) as $name => $g) {
                $rows[] = ['gateway' => ucfirst((string) $name), 'total' => (int) $g['total'], 'failed' => (int) $g['failures'],
                    'rate' => ['d' => $g['success_rate'] . '%', 'v' => (float) $g['success_rate'], 'tone' => $g['success_rate'] >= 85 ? 'good' : 'bad']];
            }
            $sections[] = BiReports::table('gateways', 'Payment gateways, last 30 days', [['gateway', 'Gateway', 'text'], ['total', 'Attempts', 'number'], ['failed', 'Failed', 'number'], ['rate', 'Worked', 'percent']],
                $rows, ['empty' => 'No gateway activity in the last 30 days.']);
        } catch (\Throwable $e) {
            // The gateway log could not be read.
        }

        return ['notices' => $notices, 'tiles' => $tiles, 'sections' => $sections];
    }

    // ── Recurring revenue ─────────────────────────────────────────────────────────────────────────────

    /** [opening day, closing day] of the view's period among the saved days, or null before the first run. */
    public static function span(array $view): ?array
    {
        $last = Capsule::table(Bi::DAILY)->where('metric', 'snap')->where('day', '<=', $view['today'])->max('day');
        if (!$last) {
            return null;
        }
        $last = substr((string) $last, 0, 10);
        $target = date('Y-m-d', strtotime($view['today'] . ' -' . $view['period'] . ' days'));
        $then = Capsule::table(Bi::DAILY)->where('metric', 'snap')->where('day', '>=', $target)->min('day');

        return [min(substr((string) ($then ?: $last), 0, 10), $last), $last];
    }

    /**
     * Recurring revenue a month as last saved: of one currency in that currency, or of all in the main currency at
     * that day's rates. Null before the first run. For the older callers (Copilot's financial figures).
     */
    public static function mrrNow(?int $currencyId = null): ?float
    {
        $span = self::span(Bi::view([]));
        if ($span === null) {
            return null;
        }
        $mrr = self::snap($span[1])['mrr'];
        if ($currencyId !== null) {
            return round((float) array_sum($mrr[$currencyId] ?? []), 2);
        }

        return round(self::total(Bi::view(['view' => 'actual']), $mrr, $span[1]), 2);
    }

    /** The saved totals of one day: ['mrr' => [currency => [kind => amount]], 'items' => ..., 'clients' => [currency => n]]. */
    public static function snap(string $day): array
    {
        $out = ['mrr' => [], 'items' => [], 'clients' => []];
        foreach (Capsule::table(Bi::DAILY)->where('day', $day)->get(['metric', 'dim', 'value']) as $r) {
            $currency = (int) substr((string) $r->dim, 4);
            $metric = (string) $r->metric;
            if (strpos($metric, 'mrr.') === 0) {
                $out['mrr'][$currency][substr($metric, 4)] = (float) $r->value;
            } elseif (strpos($metric, 'items.') === 0) {
                $out['items'][$currency][substr($metric, 6)] = (int) $r->value;
            } elseif ($metric === 'clients') {
                $out['clients'][$currency] = (int) $r->value;
            }
        }

        return $out;
    }

    /** Recurring revenue of a day in the view: all kinds, or one kind. */
    public static function total(array $view, array $mrr, string $day, ?string $kind = null): float
    {
        $sum = 0.0;
        foreach ($mrr as $currency => $kinds) {
            $amount = $kind === null ? array_sum($kinds) : (float) ($kinds[$kind] ?? 0);
            $sum += (float) Bi::conv($view, $amount, (int) $currency, $day);
        }

        return $sum;
    }

    private static function clients(array $view, array $byCurrency): int
    {
        return $view['mode'] === 'native' ? (int) ($byCurrency[$view['currency']] ?? 0) : (int) array_sum($byCurrency);
    }

    /** The ledger between two days (after $from, up to $to) per kind of change, in the view. */
    private static function moves(array $view, string $from, string $to): array
    {
        $out = array_fill_keys(array_keys(self::MOVES), 0.0);
        $rows = Capsule::table(Bi::MOVES)->where('day', '>', $from)->where('day', '<=', $to)->groupBy('move', 'currency_id', 'day')
            ->selectRaw('move, currency_id, day, SUM(delta) AS total')->get();
        foreach ($rows as $r) {
            $value = Bi::conv($view, (float) $r->total, (int) $r->currency_id, substr((string) $r->day, 0, 10));
            if ($value !== null && isset($out[$r->move])) {
                $out[$r->move] += $value;
            }
        }

        return $out;
    }

    private static function waterfall(array $view, string $then, string $last, float $was, float $now): array
    {
        $moves = self::moves($view, $then, $last);
        $steps = [['label' => BiReports::day($then), 'value' => round($was, 2), 'kind' => 'total']];
        foreach (self::MOVES as $key => $label) {
            if (abs($moves[$key]) >= 0.005) {
                $steps[] = ['label' => $label, 'value' => round($moves[$key], 2), 'kind' => 'delta'];
            }
        }
        // What is left after every client's change is the rate: closing - opening - changes.
        $fx = $now - $was - array_sum($moves);
        if ($view['mode'] === 'actual' && abs($fx) >= 0.005) {
            $steps[] = ['label' => 'Exchange rate', 'value' => round($fx, 2), 'kind' => 'delta', 'tone' => 'muted'];
        }
        $steps[] = ['label' => $last === $view['today'] ? 'Now' : BiReports::day($last), 'value' => round($now, 2), 'kind' => 'total'];

        return $steps;
    }

    private static function trend(array $view, string $then, string $last): array
    {
        $days = [];
        $rows = Capsule::table(Bi::DAILY)->where('day', '>=', $then)->where('day', '<=', $last)->where('metric', 'like', 'mrr.%')->orderBy('day')->get(['day', 'dim', 'value']);
        foreach ($rows as $r) {
            $day = substr((string) $r->day, 0, 10);
            $days[$day] = ($days[$day] ?? 0.0) + (float) Bi::conv($view, (float) $r->value, (int) substr((string) $r->dim, 4), $day);
        }
        // A day with a run but no recurring item is a real zero, not a gap.
        foreach (Capsule::table(Bi::DAILY)->where('day', '>=', $then)->where('day', '<=', $last)->where('metric', 'snap')->pluck('day') as $day) {
            $days += [substr((string) $day, 0, 10) => 0.0];
        }
        ksort($days);

        return ['x' => array_keys($days), 'values' => array_map(function ($v) { return round($v, 2); }, array_values($days))];
    }

    private static function lostCount(array $view, string $then, string $last, bool $fromStart = false): int
    {
        $query = Capsule::table(Bi::MOVES)->where('move', 'churn')->where('day', '>', $then)->where('day', '<=', $last);
        if ($view['mode'] === 'native') {
            $query->where('currency_id', $view['currency']);
        }
        if (!$fromStart) {
            return (int) $query->distinct()->count('client_id');
        }
        // Only clients paying on the opening day: one whose first move in the period is new or reactivation was not.
        $first = [];
        foreach (Capsule::table(Bi::MOVES)->whereIn('client_id', $query->select('client_id'))->where('day', '>', $then)->where('day', '<=', $last)
            ->orderBy('day')->orderBy('id')->get(['client_id', 'move']) as $m) {
            $first[(int) $m->client_id] = $first[(int) $m->client_id] ?? (string) $m->move;
        }

        return count(array_filter($first, function ($move) { return !in_array($move, ['new', 'reactivation'], true); }));
    }

    private static function byCurrency(array $view, array $now, array $was, string $then, string $last): array
    {
        $base = Bi::baseId();
        $atBase = ['mode' => 'actual', 'currency' => $base, 'today' => $view['today']];
        $totalBase = self::total($atBase, $now['mrr'], $last);
        $rows = [];
        foreach (Bi::currencies() as $id => $c) {
            $native = array_sum($now['mrr'][$id] ?? []);
            $before = array_sum($was['mrr'][$id] ?? []);
            if ($native <= 0 && $before <= 0) {
                continue;
            }
            $inBase = $native / Bi::rateOn($id, $last);
            $rateNow = Bi::rateOn($id, $last);
            $rateThen = Bi::rateOn($id, $then);
            $change = BiReports::delta($native, $before, true, '');
            $rows[] = [
                'code' => $c['code'],
                'mrr' => Bi::cell($native, $id),
                'change' => $change ? ['d' => $change['d'], 'tone' => $change['tone']] : '—',
                'in_base' => Bi::cell($inBase, $base),
                'share' => BiReports::percent($totalBase > 0 ? $inBase / $totalBase * 100 : 0),
                'clients' => (int) ($now['clients'][$id] ?? 0),
                'rate' => $id === $base ? '—' : ['d' => number_format($rateNow, 2) . (abs($rateNow - $rateThen) >= 0.005 ? ' (was ' . number_format($rateThen, 2) . ')' : ''), 'v' => $rateNow],
            ];
        }
        usort($rows, function ($a, $b) { return $b['in_base']['v'] <=> $a['in_base']['v']; });

        return BiReports::table('by_currency', 'By currency', [['code', 'Currency', 'text'], ['mrr', 'Recurring revenue', 'money'], ['change', 'Change in its own currency', 'percent'],
            ['in_base', 'In ' . self::code($base), 'money'], ['share', 'Share', 'percent'], ['clients', 'Paying clients', 'number'], ['rate', 'Rate per ' . self::code($base), 'number']],
            $rows, ['empty' => 'No recurring income yet.', 'note' => '"Change in its own currency" is the growth a rate cannot fake.']);
    }

    private static function byKind(array $view, array $now, string $last, float $mrrNow): array
    {
        $rows = [];
        foreach (self::KINDS as $kind => $label) {
            $amount = self::total($view, $now['mrr'], $last, $kind);
            $count = 0;
            foreach ($now['items'] as $currency => $kinds) {
                if ($view['mode'] !== 'native' || (int) $currency === $view['currency']) {
                    $count += (int) ($kinds[$kind] ?? 0);
                }
            }
            $rows[] = ['kind' => $label, 'items' => $count, 'mrr' => Bi::viewCell($view, $amount), 'share' => BiReports::percent($mrrNow > 0 ? $amount / $mrrNow * 100 : 0)];
        }

        return BiReports::table('by_kind', 'Where it comes from', [['kind', 'Type', 'text'], ['items', 'Active', 'number'], ['mrr', 'A month', 'money'], ['share', 'Share', 'percent']],
            $rows, ['width' => 'half']);
    }

    private static function topProducts(array $view, string $last, float $mrrNow): array
    {
        $groups = Capsule::table(Bi::ITEMS)->where('mrr', '>', 0)->whereIn('kind', ['h', 'a'])->groupBy('kind', 'product_id', 'currency_id')
            ->selectRaw('kind, product_id, currency_id, SUM(mrr) AS total, COUNT(*) AS n')->get();
        $sum = [];
        foreach ($groups as $g) {
            $value = Bi::conv($view, (float) $g->total, (int) $g->currency_id, $last);
            if ($value === null) {
                continue;
            }
            $key = $g->kind . ':' . (int) $g->product_id;
            $sum[$key] = ['mrr' => ($sum[$key]['mrr'] ?? 0) + $value, 'n' => ($sum[$key]['n'] ?? 0) + (int) $g->n];
        }
        uasort($sum, function ($a, $b) { return $b['mrr'] <=> $a['mrr']; });
        $sum = array_slice($sum, 0, 10, true);
        $names = ['h' => [], 'a' => []];
        foreach (['h' => 'tblproducts', 'a' => 'tbladdons'] as $kind => $table) {
            $ids = [];
            foreach (array_keys($sum) as $key) {
                if ($key[0] === $kind) {
                    $ids[] = (int) substr($key, 2);
                }
            }
            if ($ids) {
                try {
                    $names[$kind] = Capsule::table($table)->whereIn('id', $ids)->pluck('name', 'id')->all();
                } catch (\Throwable $e) {
                    // Names are optional.
                }
            }
        }
        $rows = [];
        foreach ($sum as $key => $s) {
            $kind = $key[0];
            $id = (int) substr($key, 2);
            $name = (string) ($names[$kind][$id] ?? ('#' . $id));
            $rows[] = ['product' => ($kind === 'a' ? 'Addon: ' : '') . $name, 'items' => $s['n'], 'mrr' => Bi::viewCell($view, $s['mrr']),
                'share' => BiReports::percent($mrrNow > 0 ? $s['mrr'] / $mrrNow * 100 : 0)];
        }

        return BiReports::table('top_products', 'Top products', [['product', 'Product', 'text'], ['items', 'Active', 'number'], ['mrr', 'A month', 'money'], ['share', 'Share', 'percent']],
            $rows, ['width' => 'half', 'empty' => 'No recurring products yet.', 'note' => 'Yearly prices are counted as a twelfth per month, so plans compare fairly.']);
    }

    // ── Money in ──────────────────────────────────────────────────────────────────────────────────────

    /** Transactions that are money, not credit or debit notes (WHMCS 9 keeps notes in the same table). */
    private static function cashOnly($query): void
    {
        $query->whereRaw('NOT ' . Bi::noteSql('a'));
    }

    /** Money in less refunds between two moments, per currency: its own amount, and its value in the base currency at each payment's saved rate. */
    public static function cash(string $from, string $to): array
    {
        $query = Capsule::table('tblaccounts as a')->leftJoin('tblclients as c', 'c.id', '=', 'a.userid')->where('a.date', '>=', $from)->where('a.date', '<', $to);
        self::cashOnly($query);
        $out = [];
        $rows = $query->groupBy('cur')->selectRaw('COALESCE(c.currency, a.currency) AS cur, SUM(a.amountin - a.amountout) AS native, '
            . 'SUM((a.amountin - a.amountout) / CASE WHEN a.rate > 0 THEN a.rate ELSE 1 END) AS base')->get();
        foreach ($rows as $r) {
            $id = isset(Bi::currencies()[(int) $r->cur]) ? (int) $r->cur : Bi::baseId();
            $out[$id] = ['native' => ($out[$id]['native'] ?? 0.0) + (float) $r->native, 'base' => ($out[$id]['base'] ?? 0.0) + (float) $r->base];
        }

        return $out;
    }

    /** Per-currency money of a period as the view shows it. $day: the day whose rate turns the base value into another display currency. */
    private static function cashIn(array $view, array $byCurrency, string $day): float
    {
        $sum = 0.0;
        foreach ($byCurrency as $id => $c) {
            if ($view['mode'] === 'native') {
                $sum += $id === $view['currency'] ? $c['native'] : 0.0;
            } elseif ($view['mode'] === 'fixed') {
                $sum += $c['native'] / Bi::rateOn($id, $view['today']) * Bi::rateOn($view['currency'], $view['today']);
            } else {
                $sum += $c['base'] * Bi::rateOn($view['currency'], $day);
            }
        }

        return $sum;
    }

    /** This month so far, and the same days of last month (the 31st has no twin in a 30-day month: last month ends at its last day). */
    private static function monthRanges(string $today): array
    {
        $first = date('Y-m-01', strtotime($today));
        $days = (int) date('j', strtotime($today));
        $lastFirst = date('Y-m-01', strtotime($first . ' -1 month'));
        $lastDays = min($days, (int) date('t', strtotime($lastFirst)));

        return [
            'this' => [$first . ' 00:00:00', date('Y-m-d', strtotime($today . ' +1 day')) . ' 00:00:00'],
            'last' => [$lastFirst . ' 00:00:00', date('Y-m-d', strtotime($lastFirst . ' +' . $lastDays . ' days')) . ' 00:00:00'],
        ];
    }

    private static function rangeLabel(array $range): string
    {
        $from = strtotime($range[0]);
        $to = strtotime($range[1] . ' -1 day');

        return date('j', $from) === date('j', $to) ? date('j M Y', $from) : date('j', $from) . ' to ' . date('j M Y', $to);
    }

    private static function cashTile(array $view): array
    {
        $ranges = self::monthRanges($view['today']);

        return [
            'this' => self::cashIn($view, self::cash($ranges['this'][0], $ranges['this'][1]), $view['today']),
            'last' => self::cashIn($view, self::cash($ranges['last'][0], $ranges['last'][1]), $view['today']),
            'label' => self::rangeLabel($ranges['this']) . ', payments less refunds',
        ];
    }

    /** Twelve months of money in, the current month so far. The raw sums are kept for ten minutes. */
    private static function cashMonths(array $view): array
    {
        $first = date('Y-m-01', strtotime(date('Y-m-01', strtotime($view['today'])) . ' -11 months'));
        $raw = Bi::cached('cash12:' . $first, 600, function () use ($first, $view) {
            $query = Capsule::table('tblaccounts as a')->leftJoin('tblclients as c', 'c.id', '=', 'a.userid')->where('a.date', '>=', $first . ' 00:00:00')
                ->where('a.date', '<', date('Y-m-d', strtotime($view['today'] . ' +1 day')) . ' 00:00:00');
            self::cashOnly($query);
            $rows = $query->groupBy('ym', 'cur')->selectRaw('SUBSTR(a.date, 1, 7) AS ym, COALESCE(c.currency, a.currency) AS cur, SUM(a.amountin - a.amountout) AS native, '
                . 'SUM((a.amountin - a.amountout) / CASE WHEN a.rate > 0 THEN a.rate ELSE 1 END) AS base')->get();
            $out = [];
            foreach ($rows as $r) {
                $out[] = [(string) $r->ym, (int) $r->cur, round((float) $r->native, 2), round((float) $r->base, 2)];
            }

            return $out;
        });
        $months = [];
        for ($i = 0; $i < 12; $i++) {
            $months[date('Y-m', strtotime($first . ' +' . $i . ' months'))] = [];
        }
        foreach ($raw as $r) {
            if (isset($months[$r[0]])) {
                $id = isset(Bi::currencies()[$r[1]]) ? $r[1] : Bi::baseId();
                $months[$r[0]][$id] = ['native' => ($months[$r[0]][$id]['native'] ?? 0.0) + $r[2], 'base' => ($months[$r[0]][$id]['base'] ?? 0.0) + $r[3]];
            }
        }
        $values = [];
        foreach ($months as $ym => $byCurrency) {
            $values[] = round(self::cashIn($view, $byCurrency, min(date('Y-m-t', strtotime($ym . '-01')), $view['today'])), 2);
        }

        return ['x' => array_keys($months), 'values' => $values];
    }

    // ── Unpaid invoices ───────────────────────────────────────────────────────────────────────────────

    /** Unpaid invoices past their due date: what is still owed in the view, by age, and what is not due yet. */
    /** What is still owed on invoice alias i. An invoice paid in full by notes can stay "Unpaid" in WHMCS: it owes nothing. */
    private static function owedSql(): string
    {
        return '(i.total - ' . Bi::paidSql() . ')';
    }

    public static function overdue(array $view): array
    {
        $today = $view['today'];
        $cut = [date('Y-m-d', strtotime($today . ' -30 days')), date('Y-m-d', strtotime($today . ' -60 days')), date('Y-m-d', strtotime($today . ' -90 days'))];
        $rows = Capsule::table('tblinvoices as i')->join('tblclients as c', 'c.id', '=', 'i.userid')->where('i.status', 'Unpaid')->whereRaw(self::owedSql() . ' > 0.004')->groupBy('cur', 'bucket')
            ->selectRaw('c.currency AS cur, CASE WHEN i.duedate >= ? THEN 0 WHEN i.duedate >= ? THEN 1 WHEN i.duedate >= ? THEN 2 WHEN i.duedate >= ? THEN 3 ELSE 4 END AS bucket, '
                . 'COUNT(*) AS n, SUM(i.total - ' . Bi::paidSql() . ') AS owed', [$today, $cut[0], $cut[1], $cut[2]])->get();
        $out = ['total' => 0.0, 'count' => 0, 'coming' => 0.0, 'buckets' => [0.0, 0.0, 0.0, 0.0]];
        foreach ($rows as $r) {
            $value = Bi::conv($view, (float) $r->owed, (int) $r->cur, $today);
            if ($value === null) {
                continue;
            }
            if ((int) $r->bucket === 0) {
                $out['coming'] += $value;
                continue;
            }
            $out['total'] += $value;
            $out['count'] += (int) $r->n;
            $out['buckets'][(int) $r->bucket - 1] += $value;
        }
        $out['buckets'] = array_map(function ($v) { return round($v, 2); }, $out['buckets']);

        return $out;
    }

    // ── Support ───────────────────────────────────────────────────────────────────────────────────────

    /** Median hours from a client opening a ticket to the first staff reply, tickets of the last 30 days (newest 5,000). One query. */
    public static function firstReply(): array
    {
        try {
            $rows = Capsule::table('tbltickets as t')->join('tblticketreplies as r', function ($j) { $j->on('r.tid', '=', 't.id')->where('r.admin', '<>', ''); })
                ->where('t.date', '>=', date('Y-m-d H:i:s', time() - 30 * 86400))->where('t.admin', '')
                ->groupBy('t.id', 't.date')->selectRaw('t.id, t.date AS opened, MIN(r.date) AS first_reply')->orderBy('t.id', 'desc')->limit(5000)->get();
        } catch (\Throwable $e) {
            return ['median' => 0.0, 'count' => 0];
        }
        $hours = [];
        foreach ($rows as $r) {
            $wait = strtotime((string) $r->first_reply) - strtotime((string) $r->opened);
            if ($wait >= 0) {
                $hours[] = $wait / 3600;
            }
        }
        sort($hours);
        $n = count($hours);

        return ['median' => $n === 0 ? 0.0 : round($n % 2 ? $hours[($n - 1) / 2] : ($hours[$n / 2 - 1] + $hours[$n / 2]) / 2, 2), 'count' => $n];
    }

    private static function hours(float $hours): string
    {
        if ($hours < 1) {
            return max(1, (int) round($hours * 60)) . ' min';
        }

        return $hours < 48 ? number_format($hours, 1) . ' h' : number_format($hours / 24, 1) . ' days';
    }

    // ── Words ─────────────────────────────────────────────────────────────────────────────────────────

    private static function code(int $currencyId): string
    {
        return (string) (Bi::currencies()[$currencyId]['code'] ?? '');
    }

    /** A currency other than $not, for the example sentence about rates: the base one when it can be. */
    private static function otherCurrency(int $not): int
    {
        if ($not !== Bi::baseId()) {
            return Bi::baseId();
        }
        foreach (Bi::currencies() as $id => $c) {
            if (!$c['default']) {
                return $id;
            }
        }

        return Bi::baseId();
    }

    private static function sinceLabel(array $view, string $then): string
    {
        $target = date('Y-m-d', strtotime($view['today'] . ' -' . $view['period'] . ' days'));
        if ($then > $target) {
            return 'since ' . BiReports::day($then);
        }

        return $view['period'] === 365 ? 'in 12 months' : 'in ' . $view['period'] . ' days';
    }
}
