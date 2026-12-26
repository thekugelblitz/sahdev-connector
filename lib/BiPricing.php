<?php

namespace SahdevCloud\Lib;

if (!defined("WHMCS")) {
    die("This file cannot be accessed directly");
}

use WHMCS\Database\Capsule;

/**
 * Business reports: prices (6.10.29). Four views of one tab, picked on the page:
 *
 *   gaps    prices in another currency that drifted from the base price as the exchange rate moved
 *   rise    what a price rise would bring, when, and which clients it reaches (nothing is changed)
 *   whatif  the whole business after a price change, with clients leaving and costs moving
 *   promos  what each promo code brought: who stayed, what they pay, what the discount still costs
 *
 * All of it reads; none of it writes to WHMCS. Prices are changed by the owner in WHMCS itself.
 */
final class BiPricing
{
    const SHOWS = ['gaps' => 'Price gaps', 'rise' => 'Price rise', 'whatif' => 'What if', 'promos' => 'Promo codes'];
    /** Statuses of a service that was sold and is still a client's. */
    const KEPT = ['Active', 'Suspended'];
    const LEFT = ['Cancelled', 'Terminated'];

    public static function report(array $view, array $params): array
    {
        $show = BiReports::picked($params, 'show', array_keys(self::SHOWS), 'gaps');
        $report = call_user_func([self::class, $show], $view, $params);
        array_unshift($report['controls'], BiReports::choice('show', 'Show', $show, self::SHOWS));

        return $report;
    }

    // ── Price gaps ────────────────────────────────────────────────────────────────────────────────────

    private static function gaps(array $view, array $params): array
    {
        $limit = Bi::settings()['price_gap_percent'];
        $base = Bi::baseId();
        $currencies = Bi::currencies();
        $query = Capsule::table('tblproducts');
        try {
            if (Capsule::schema()->hasColumn('tblproducts', 'retired')) {
                $query->where('retired', 0);
            }
        } catch (\Throwable $e) {
            // Every product is looked at.
        }
        $products = $query->pluck('name', 'id');
        $active = [];
        $rows = Capsule::table('tblhosting as s')->join('tblclients as c', 'c.id', '=', 's.userid')->where('s.domainstatus', 'Active')
            ->groupBy('s.packageid', 's.billingcycle', 'c.currency')->selectRaw('s.packageid AS pid, s.billingcycle AS cycle, c.currency AS cur, COUNT(*) AS n')->get();
        foreach ($rows as $r) {
            $active[(int) $r->pid . '|' . $r->cycle . '|' . (int) $r->cur] = (int) $r->n;
        }

        $list = [];
        $under = 0.0;
        $over = 0.0;
        $widest = null;
        foreach ($products as $pid => $name) {
            foreach (Bi::CYCLE_MONTHS as $cycle => $months) {
                $basePrice = BiChecks::price((int) $pid, $base, $cycle);
                if ($basePrice <= 0) {
                    continue;
                }
                foreach ($currencies as $cid => $c) {
                    $there = $cid === $base ? 0.0 : BiChecks::price((int) $pid, $cid, $cycle);
                    if ($there <= 0) {
                        continue;
                    }
                    $worth = $there / $c['rate'];
                    $gap = ($worth - $basePrice) / $basePrice * 100;
                    if (abs($gap) < $limit) {
                        continue;
                    }
                    $n = $active[(int) $pid . '|' . $cycle . '|' . $cid] ?? 0;
                    $diff = ($worth - $basePrice) / $months * $n;
                    $under += $diff < 0 ? -$diff : 0;
                    $over += $diff > 0 ? $diff : 0;
                    $row = [
                        'product' => ['d' => (string) $name, 'href' => 'configproducts.php?action=edit&id=' . (int) $pid . '&tab=2'],
                        'cycle' => $cycle, 'cur' => $c['code'],
                        'there' => Bi::cell($there, $cid), 'worth' => Bi::cell($worth, $base), 'base' => Bi::cell($basePrice, $base),
                        'gap' => ['d' => ($gap > 0 ? '+' : '') . number_format($gap, 1) . '%', 'v' => round($gap, 2)] + ($gap < 0 ? ['tone' => 'bad'] : []),
                        'n' => ['d' => number_format($n), 'v' => $n],
                        'diff' => Bi::cell($diff, $base, $diff < 0 ? ['tone' => 'bad'] : []),
                    ];
                    $list[] = $row;
                    if ($widest === null || abs($gap) > abs($widest['gap']['v'])) {
                        $widest = $row;
                    }
                }
            }
        }
        usort($list, function ($a, $b) { return abs($b['diff']['v']) <=> abs($a['diff']['v']) ?: abs($b['gap']['v']) <=> abs($a['gap']['v']); });
        $page = BiReports::paged($list, $params);
        $baseCode = $currencies[$base]['code'] ?? '';

        return [
            'controls' => [],
            'notices' => count($list) > 0 ? [['tone' => 'info', 'text' => 'To close a gap, change that price on the product\'s Pricing tab in WHMCS. WHMCS can also work out every price again from the '
                . $baseCode . ' price at today\'s rate (Currencies > Update Product Prices): that overwrites prices you set by hand, and existing services keep what they pay.']] : [],
            'tiles' => [
                BiReports::tile('count', 'Prices that drifted', ['d' => number_format(count($list)), 'v' => count($list)], ['sub' => 'at least ' . $limit . '% from the ' . $baseCode . ' price']),
                BiReports::tile('under', 'You charge less than your base price', Bi::cell($under, $base, $under > 0 ? ['tone' => 'bad'] : []), ['sub' => 'a month, on the active services at those prices']),
                BiReports::tile('over', 'You charge more than your base price', Bi::cell($over, $base), ['sub' => 'a month, on the active services at those prices']),
                BiReports::tile('widest', 'Widest gap', $widest ? $widest['gap'] : ['d' => 'None', 'v' => 0, 'tone' => 'muted'],
                    ['sub' => $widest ? $widest['product']['d'] . ', ' . $widest['cycle'] . ', ' . $widest['cur'] : 'every price is within ' . $limit . '% of the base price']),
            ],
            'sections' => [
                BiReports::table('gaps', 'Prices far from the base price',
                    [['product', 'Product'], ['cycle', 'Billing cycle'], ['cur', 'Currency'], ['there', 'Price there', 'money'], ['worth', 'Worth today', 'money'], ['base', 'Base price', 'money'],
                        ['gap', 'Gap', 'percent'], ['n', 'Active services', 'number'], ['diff', 'Difference a month', 'money']],
                    $page['rows'], $page['more'] + ['empty' => 'Every price is within ' . $limit . '% of what the base price is worth at today\'s rate.']),
                BiReports::text('how', 'How this is counted', [
                    'Worth today: the price in the other currency, turned into ' . $baseCode . ' at the rate WHMCS holds now (Currencies).',
                    'Gap: how far that is from the ' . $baseCode . ' price of the same product and billing cycle. Minus means clients in that currency pay less than your base price.',
                    'A gap opens when the exchange rate moves after the prices were set: a rate that went from 85 to 95 leaves every price in that currency about 10% short.',
                    'Difference a month: the gap times the active services at that price. Services still on an older price are listed under Money to act on.',
                    'Gaps under ' . $limit . '% are left out. Change that limit in Settings.',
                ]),
            ],
        ];
    }

    // ── Price rise planner ────────────────────────────────────────────────────────────────────────────

    /** scope key => [label, product ids or null for every product] for the products that have active services. */
    private static function scopes(): array
    {
        $out = ['all' => ['Every hosting product', null]];
        $inUse = array_map('intval', Capsule::table('tblhosting')->where('domainstatus', 'Active')->where('amount', '>', 0)->distinct()->pluck('packageid')->all());
        $groups = [];
        try {
            $groups = array_map('html_entity_decode', Capsule::table('tblproductgroups')->pluck('name', 'id')->all());
        } catch (\Throwable $e) {
            // No groups to offer: products only.
        }
        $products = [];
        $columns = ['id', 'name'];
        try {
            if (Capsule::schema()->hasColumn('tblproducts', 'gid')) {
                $columns[] = 'gid';
            }
        } catch (\Throwable $e) {
            // Products without groups.
        }
        foreach (Capsule::table('tblproducts')->whereIn('id', $inUse ?: [0])->orderBy('name')->get($columns) as $p) {
            $products[(int) $p->id] = (string) $p->name;
            $gid = (int) ($p->gid ?? 0);
            if (isset($groups[$gid])) {
                $out['g' . $gid] = ['Group: ' . $groups[$gid], array_merge($out['g' . $gid][1] ?? [], [(int) $p->id])];
            }
        }
        foreach ($products as $id => $name) {
            $out['p' . $id] = [$name, [$id]];
        }

        return $out;
    }

    /** What a person asked of the planner, held to what is allowed. */
    private static function plan(array $view, array $params): array
    {
        $scopes = self::scopes();
        $from = isset($params['from']) && is_string($params['from']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $params['from'])
            && checkdate((int) substr($params['from'], 5, 2), (int) substr($params['from'], 8, 2), (int) substr($params['from'], 0, 4)) ? $params['from'] : '';
        $soonest = $view['today'];
        $latest = date('Y-m-d', strtotime($view['today'] . ' +2 years'));

        return [
            'scopes' => $scopes,
            'scope' => BiReports::picked($params, 'scope', array_map('strval', array_keys($scopes)), 'all'),
            'percent' => (int) round(BiReports::between($params, 'percent', 1, 100, 10)),
            'from' => $from === '' ? date('Y-m-d', strtotime($view['today'] . ' +30 days')) : max($soonest, min($latest, $from)),
        ];
    }

    private static function rise(array $view, array $params): array
    {
        $plan = self::plan($view, $params);
        $today = $view['today'];
        $from = $plan['from'];
        $rise = $plan['percent'] / 100;
        $ids = $plan['scopes'][$plan['scope']][1];

        $query = Capsule::table('tblhosting as s')->join('tblclients as c', 'c.id', '=', 's.userid')->where('s.domainstatus', 'Active')->where('s.amount', '>', 0)
            ->whereIn('s.billingcycle', array_keys(Bi::CYCLE_MONTHS));
        if ($ids !== null) {
            $query->whereIn('s.packageid', $ids);
        }
        $rows = $query->groupBy('s.userid', 'c.currency', 's.billingcycle', 's.nextduedate')
            ->selectRaw('s.userid, c.currency AS cur, s.billingcycle AS cycle, s.nextduedate AS due, COUNT(*) AS n, SUM(s.amount) AS amount')->get();

        $months = [];
        $start = new \DateTimeImmutable(substr($from, 0, 7) . '-01');
        for ($i = 0; $i < 12; $i++) {
            $months[$start->modify('+' . $i . ' months')->format('Y-m')] = 0.0;
        }
        $yearEnd = strtotime($from . ' +12 months');
        $clients = [];
        $services = 0;
        $extraAll = 0.0;
        $firstYear = 0.0;
        foreach ($rows as $r) {
            $cycle = Bi::monthsOf((string) $r->cycle);
            if ($cycle <= 0) {
                continue;
            }
            $now = Bi::conv($view, (float) $r->amount / $cycle, (int) $r->cur, $today);
            if ($now === null) {
                continue;
            }
            // The first renewal on or after the day the new prices start.
            $due = substr((string) $r->due, 0, 10);
            $first = preg_match('/^[1-9]\d{3}-\d{2}-\d{2}$/', $due) ? $due : $from;
            for ($i = 0; $first < $from && $i < 600; $i++) {
                $first = date('Y-m-d', strtotime($first . ' +' . $cycle . ' months'));
            }
            $extra = $now * $rise;
            $services += (int) $r->n;
            $extraAll += $extra;
            $firstYear += $extra * max(0, $yearEnd - strtotime($first)) / 86400 / 30.4375;
            foreach ($months as $ym => $sum) {
                if (substr($first, 0, 7) <= $ym) {
                    $months[$ym] += $extra;
                }
            }
            $id = (int) $r->userid;
            $c = $clients[$id] ?? ['n' => 0, 'now' => 0.0, 'extra' => 0.0, 'first' => $first];
            $clients[$id] = ['n' => $c['n'] + (int) $r->n, 'now' => $c['now'] + $now, 'extra' => $c['extra'] + $extra, 'first' => min($c['first'], $first)];
        }
        $risky = array_flip(array_map('intval', Capsule::table(Bi::FINDINGS)->where('kind', 'risk_client')->where('state', 'open')->pluck('client_id')->all()));
        $atRisk = 0.0;
        $list = [];
        foreach ($clients as $id => $c) {
            $atRisk += isset($risky[$id]) ? $c['extra'] : 0;
            $list[] = [$id, $c['n'], $c['now'], $c['extra'], $c['first'], isset($risky[$id])];
        }
        usort($list, function ($a, $b) { return $b[3] <=> $a[3] ?: $a[0] <=> $b[0]; });
        $page = BiReports::paged($list, $params);
        $names = BiReports::clientNames(array_map(function ($r) { return $r[0]; }, $page['rows']));
        $table = [];
        foreach ($page['rows'] as $r) {
            $table[] = ['client' => BiReports::clientCell($r[0], $names), 'n' => ['d' => number_format($r[1]), 'v' => $r[1]], 'now' => Bi::viewCell($view, $r[2]), 'after' => Bi::viewCell($view, $r[2] + $r[3]),
                'extra' => Bi::viewCell($view, $r[3]), 'first' => BiReports::day($r[4]), 'risk' => $r[5] ? ['d' => 'At risk', 'tone' => 'warn'] : ''];
        }
        $options = [];
        foreach ($plan['scopes'] as $key => $s) {
            $options[(string) $key] = $s[0];
        }
        $label = $plan['scopes'][$plan['scope']][0];

        return [
            'controls' => [
                BiReports::choice('scope', 'Applies to', $plan['scope'], $options, 'select'),
                BiReports::number('percent', 'Price rise', $plan['percent'], 1, 100, '%'),
                ['key' => 'from', 'label' => 'New prices from', 'type' => 'date', 'value' => $from, 'hint' => 'Each service changes at its first renewal on or after this day.'],
            ],
            'actions' => BiAi::enabled() && $services > 0 ? [['kind' => 'draft', 'label' => 'Draft the price notice', 'params' => ['scope' => $plan['scope'], 'percent' => $plan['percent'], 'from' => $from]]] : [],
            'notices' => [['tone' => 'info', 'text' => 'This is a plan: nothing changes in WHMCS. To raise prices, change them on each product\'s Pricing tab; what existing services pay is changed with WHMCS\'s Bulk Pricing Updater.']],
            'tiles' => [
                BiReports::tile('reach', 'Services it reaches', ['d' => number_format($services), 'v' => $services], ['sub' => number_format(count($clients)) . (count($clients) === 1 ? ' client' : ' clients') . ', ' . $label]),
                BiReports::tile('extra', 'Extra income a month', Bi::viewCell($view, $extraAll), ['sub' => 'once every service has renewed at the new price']),
                BiReports::tile('year', 'Extra in the first 12 months', Bi::viewCell($view, $firstYear), ['sub' => 'from ' . BiReports::day($from) . ', as renewals come up']),
                BiReports::tile('risk', 'Of it from clients at risk', Bi::viewCell($view, $atRisk, $atRisk > 0 ? ['tone' => 'warn'] : []), ['sub' => 'a month, from clients on the at-risk list']),
            ],
            'sections' => [
                BiReports::chart('reach', 'Extra income a month, as services renew', ['type' => 'bars', 'unit' => Bi::unit($view), 'x' => array_keys($months),
                    'series' => [['name' => 'Extra a month', 'values' => array_map(function ($v) { return round($v, 2); }, array_values($months))]]],
                    ['width' => 'full', 'note' => 'A yearly service pays the new price only from its next renewal, so the rise takes up to a year to arrive in full.']),
                BiReports::table('clients', 'Clients it reaches',
                    [['client', 'Client'], ['n', 'Services', 'number'], ['now', 'Pays now a month', 'money'], ['after', 'After', 'money'], ['extra', 'Extra a month', 'money'],
                        ['first', 'First renewal at the new price', 'date'], ['risk', 'Note']],
                    $table, $page['more'] + ['empty' => 'No active paid service in this choice.']),
                BiReports::text('how', 'How this is counted', [
                    'Every active service with a recurring price in the choice above, at what it pays today. Addons and domains are not part of the plan.',
                    'The rise is applied to what each service pays now, also where that is an older or a discounted price.',
                    'First renewal at the new price: the service\'s next due date, moved on by its billing cycle until it falls on or after the day you chose.',
                    'Clients at risk come from "Clients to act on". A rise can be the last push for them: talk to them first, or leave them out.',
                ]),
            ],
        ];
    }

    /**
     * The facts of a price notice for the plan a person set, for the AI that words it (BiAi::draftReport).
     *
     * @return string[]|null null when the plan reaches nothing
     */
    public static function noticeFacts(array $params): ?array
    {
        $plan = self::plan(Bi::view([]), $params);
        $ids = $plan['scopes'][$plan['scope']][1];
        $query = Capsule::table('tblhosting')->where('domainstatus', 'Active')->where('amount', '>', 0)->whereIn('billingcycle', array_keys(Bi::CYCLE_MONTHS));
        if ($ids !== null) {
            $query->whereIn('packageid', $ids);
        }
        if (!$query->exists()) {
            return null;
        }
        $what = $plan['scope'] === 'all' ? 'all hosting plans' : preg_replace('/^Group: /', '', $plan['scopes'][$plan['scope']][0]);

        return [
            'Prices rise by ' . $plan['percent'] . '%.',
            'The rise applies to: ' . $what . '.',
            'The new prices start on ' . BiReports::day($plan['from']) . '.',
            'Each service keeps its current price until its first renewal on or after that day.',
            'Service time that is already paid for does not change.',
        ];
    }

    // ── What if ───────────────────────────────────────────────────────────────────────────────────────

    private static function whatif(array $view, array $params): array
    {
        $price = (int) round(BiReports::between($params, 'price', -50, 100, 10));
        $leave = (int) round(BiReports::between($params, 'leave', 0, 60, 3));
        $costs = (int) round(BiReports::between($params, 'costs', -50, 100, 0));
        $d = BiProfit::data($view);
        $t = $d['totals'];
        $p = $price / 100;
        $l = $leave / 100;
        $c = $costs / 100;

        // Fixed: what the servers cost whoever is on them. Moving: what goes with each client. Fees go with income.
        $income = $t['inc'];
        $fixed = $t['fixed'];
        $moving = max(0.0, $t['srv'] - $fixed) + $t['unit'] + $t['sup'];
        $feeRate = $income > 0 ? $t['fee'] / $income : 0.0;
        $leftNow = $income * (1 - $feeRate) - $fixed - $moving;
        $incomeAfter = $income * (1 + $p) * (1 - $l);
        $costsAfter = ($fixed + $moving * (1 - $l)) * (1 + $c) + $incomeAfter * $feeRate;
        $leftAfter = $incomeAfter - $costsAfter;
        $costsNow = $income - $leftNow;

        // How many clients may leave before the change earns less than today (the answer is a straight line).
        $perClientShare = $income * (1 + $p) * (1 - $feeRate) - $moving * (1 + $c);
        $room = $perClientShare > 0 ? (1 - ($leftNow + $fixed * (1 + $c)) / $perClientShare) * 100 : null;

        $cell = function (float $amount) use ($view) { return Bi::viewCell($view, $amount, $amount < 0 ? ['tone' => 'bad'] : []); };
        $pct = function (float $left, float $inc) { return $inc > 0 ? BiReports::percent($left / $inc * 100, 1) : ['d' => "\u{2014}", 'v' => 0, 'tone' => 'muted']; };
        $change = function (float $after, float $now) use ($view) {
            $diff = $after - $now;

            return ['d' => ($diff > 0 ? '+' : '') . Bi::money($diff, $view['currency']), 'v' => round($diff, 2)];
        };
        $steps = [
            ['label' => 'Left now', 'value' => round($leftNow, 2), 'kind' => 'total'],
            ['label' => 'Price change', 'value' => round($income * $p * (1 - $feeRate), 2), 'kind' => 'delta'],
            ['label' => 'Clients who leave', 'value' => round(-$l * ($income * (1 + $p) * (1 - $feeRate) - $moving), 2), 'kind' => 'delta'],
            ['label' => 'Cost change', 'value' => round(-($fixed + $moving * (1 - $l)) * $c, 2), 'kind' => 'delta'],
            ['label' => 'Left after', 'value' => round($leftAfter, 2), 'kind' => 'total'],
        ];

        return [
            'controls' => [
                BiReports::number('price', 'Prices change by', $price, -50, 100, '%'),
                BiReports::number('leave', 'Clients who leave because of it', $leave, 0, 60, '%'),
                BiReports::number('costs', 'Your costs change by', $costs, -50, 100, '%'),
            ],
            'notices' => $d['has_costs'] ? [] : [['tone' => 'warn', 'text' => 'No costs are entered yet, so this only knows your payment fees. Enter your costs first (Costs, at the top of the Business page in WHMCS) for an answer you can use.']],
            'tiles' => [
                BiReports::tile('income', 'Income a month after', $cell($incomeAfter), ['sub' => 'now ' . Bi::money($income, $view['currency']), 'delta' => BiReports::delta($incomeAfter, $income, true, 'against today')]),
                BiReports::tile('left', 'Left a month after', $cell($leftAfter), ['sub' => 'now ' . Bi::money($leftNow, $view['currency']), 'delta' => BiReports::delta($leftAfter, $leftNow, true, 'against today')]),
                BiReports::tile('year', 'Difference over a year', $change($leftAfter * 12, $leftNow * 12) + ($leftAfter < $leftNow ? ['tone' => 'bad'] : []), ['sub' => 'left after, minus left now, times 12']),
                BiReports::tile('room', 'Clients who may leave', $room === null || $price <= 0 ? ['d' => "\u{2014}", 'v' => 0, 'tone' => 'muted'] : ($room > 0 ? BiReports::percent($room, 1) : ['d' => 'None', 'v' => 0, 'tone' => 'bad']),
                    ['sub' => $price <= 0 ? 'only counted for a price rise' : ($room !== null && $room > 0 ? 'before you are left with less than today' : 'this leaves you with less than today even if nobody leaves')]),
            ],
            'sections' => [
                BiReports::chart('bridge', 'From what is left now to what is left after', ['type' => 'waterfall', 'unit' => Bi::unit($view), 'steps' => $steps], ['width' => 'half']),
                BiReports::table('sides', 'Now and after', [['what', ''], ['now', 'Now', 'money'], ['after', 'After', 'money'], ['change', 'Change', 'money']], [
                    ['what' => 'Income a month', 'now' => $cell($income), 'after' => $cell($incomeAfter), 'change' => $change($incomeAfter, $income)],
                    ['what' => 'Costs a month', 'now' => $cell($costsNow), 'after' => $cell($costsAfter), 'change' => $change($costsAfter, $costsNow)],
                    ['what' => 'Left a month', 'now' => $cell($leftNow), 'after' => $cell($leftAfter), 'change' => $change($leftAfter, $leftNow)],
                    ['what' => 'Margin', 'now' => $pct($leftNow, $income), 'after' => $pct($leftAfter, $incomeAfter), 'change' => ''],
                ], ['width' => 'half']),
                BiReports::text('how', 'How this is counted', [
                    'It starts from the Profit tab: your recurring income a month and the costs you entered.',
                    'Prices change for everyone at once. In real life a rise arrives over up to a year, as services renew: the Price rise view shows that.',
                    'Clients who leave take their income with them, and the costs that go with a client: licences, domains, the per-account cost and support. What a server costs stays.',
                    'Payment fees move with income. Your cost change is applied to servers, licences, domains and support.',
                    'Clients who may leave: the share of clients you can lose before this change leaves you with less than today.',
                ]),
            ],
        ];
    }

    // ── Promo codes ───────────────────────────────────────────────────────────────────────────────────

    private static function promos(array $view, array $params): array
    {
        $today = $view['today'];
        $promos = [];
        try {
            foreach (Capsule::table('tblpromotions')->get(array_merge(['id', 'code', 'type', 'value', 'recurring'], BiClients::has('tblpromotions', 'recurfor') ? ['recurfor'] : [])) as $p) {
                $promos[(int) $p->id] = $p;
            }
        } catch (\Throwable $e) {
            // No promotions table: codes show by their number.
        }
        $stat = [];
        $plain = ['kept' => 0, 'left' => 0];
        foreach (Capsule::table('tblhosting')->groupBy('promoid', 'domainstatus')->selectRaw('promoid, domainstatus AS status, COUNT(*) AS n')->get() as $r) {
            $side = in_array($r->status, self::KEPT, true) ? 'kept' : (in_array($r->status, self::LEFT, true) ? 'left' : null);
            if ($side === null) {
                continue;
            }
            if ((int) $r->promoid === 0) {
                $plain[$side] += (int) $r->n;
            } else {
                $stat[(int) $r->promoid] = ($stat[(int) $r->promoid] ?? ['kept' => 0, 'left' => 0, 'inc' => 0.0, 'off' => 0.0]);
                $stat[(int) $r->promoid][$side] += (int) $r->n;
            }
        }
        $rows = Capsule::table('tblhosting as s')->join(Bi::ITEMS . ' as i', function ($j) { $j->on('i.rel_id', '=', 's.id')->where('i.kind', '=', 'h'); })
            ->where('s.promoid', '>', 0)->where('i.mrr', '>', 0)->groupBy('s.promoid', 'i.currency_id')->selectRaw('s.promoid, i.currency_id AS cur, SUM(i.mrr) AS mrr')->get();
        foreach ($rows as $r) {
            if (isset($stat[(int) $r->promoid])) {
                $stat[(int) $r->promoid]['inc'] += (float) (Bi::conv($view, (float) $r->mrr, (int) $r->cur, $today) ?? 0);
            }
        }
        // What the code still takes off every month: today's list price minus what the service pays.
        $rows = Capsule::table('tblhosting as s')->join('tblclients as c', 'c.id', '=', 's.userid')->where('s.promoid', '>', 0)->where('s.domainstatus', 'Active')->where('s.amount', '>', 0)
            ->whereIn('s.billingcycle', array_keys(Bi::CYCLE_MONTHS))->orderBy('s.id')->limit(5000)->get(['s.promoid', 's.packageid', 's.amount', 's.billingcycle', 'c.currency']);
        foreach ($rows as $r) {
            $promo = $promos[(int) $r->promoid] ?? null;
            $list = BiChecks::price((int) $r->packageid, (int) $r->currency, (string) $r->billingcycle);
            // A code limited to some renewals (recurfor > 0) may have ended already: only codes that last forever are counted.
            if ($promo === null || (int) $promo->recurring !== 1 || (int) ($promo->recurfor ?? 0) > 0 || $list <= (float) $r->amount || !isset($stat[(int) $r->promoid])
                || Bi::monthsOf((string) $r->billingcycle) <= 0) {
                continue;
            }
            $stat[(int) $r->promoid]['off'] += (float) (Bi::conv($view, ($list - (float) $r->amount) / Bi::monthsOf((string) $r->billingcycle), (int) $r->currency, $today) ?? 0);
        }

        $share = function (int $kept, int $left) { return $kept + $left > 0 ? $kept / ($kept + $left) * 100 : null; };
        $list = [];
        $sold = 0;
        $kept = 0;
        $off = 0.0;
        foreach ($stat as $id => $s) {
            $promo = $promos[$id] ?? null;
            $part = $share($s['kept'], $s['left']);
            $sold += $s['kept'] + $s['left'];
            $kept += $s['kept'];
            $off += $s['off'];
            $list[] = [
                'code' => $promo ? ['d' => (string) $promo->code, 'href' => 'configpromotions.php?action=manage&id=' . $id] : ['d' => 'Deleted code #' . $id, 'tone' => 'muted'],
                'offer' => $promo ? self::offer($promo) : '',
                'sold' => ['d' => number_format($s['kept'] + $s['left']), 'v' => $s['kept'] + $s['left']],
                'kept' => ['d' => number_format($s['kept']), 'v' => $s['kept']],
                'part' => $part === null ? '' : BiReports::percent($part),
                'inc' => Bi::viewCell($view, $s['inc']),
                'off' => Bi::viewCell($view, $s['off'], $s['off'] > 0 ? ['tone' => 'warn'] : []),
            ];
        }
        usort($list, function ($a, $b) { return $b['sold']['v'] <=> $a['sold']['v']; });
        $page = BiReports::paged($list, $params);
        $with = $share($kept, $sold - $kept);
        $without = $share($plain['kept'], $plain['left']);
        $none = ['d' => "\u{2014}", 'v' => 0, 'tone' => 'muted'];

        return [
            'controls' => [],
            'notices' => [],
            'tiles' => [
                BiReports::tile('sold', 'Services sold with a code', ['d' => number_format($sold), 'v' => $sold], ['sub' => number_format(count($stat)) . (count($stat) === 1 ? ' code' : ' codes') . ' used so far']),
                BiReports::tile('with', 'Still with you, with a code', $with === null ? $none : BiReports::percent($with) + ($without !== null && $with < $without - 10 ? ['tone' => 'warn'] : []),
                    ['sub' => 'of the services sold with a code']),
                BiReports::tile('without', 'Still with you, without a code', $without === null ? $none : BiReports::percent($without), ['sub' => 'of the services sold at the full price']),
                BiReports::tile('off', 'Discounts still running', Bi::viewCell($view, $off), ['sub' => 'a month, on active services with a lasting code']),
            ],
            'sections' => [
                BiReports::table('promos', 'Promo codes, most used first',
                    [['code', 'Code', 'mono'], ['offer', 'What it gives'], ['sold', 'Services sold', 'number'], ['kept', 'Still with you', 'number'], ['part', 'Kept', 'percent'],
                        ['inc', 'They pay a month', 'money'], ['off', 'Discount a month', 'money']],
                    $page['rows'], $page['more'] + ['empty' => 'No service was sold with a promo code.']),
                BiReports::text('how', 'How this is counted', [
                    'Services sold: hosting services that carry the code and are active, suspended, cancelled or terminated. Pending and fraud orders are left out.',
                    'Still with you: active or suspended today. Compare it with the services sold without a code: a code that brings clients who leave sooner costs more than its discount.',
                    'Discount a month: for a code that lasts on every renewal, today\'s price of the product minus what the service pays. A code for the first invoice only costs nothing more. A code for a set number of renewals is left out: it may have ended.',
                    'Older codes had more time to lose clients than new ones: compare codes of a similar age.',
                ]),
            ],
        ];
    }

    private static function offer($promo): string
    {
        $value = rtrim(rtrim(number_format((float) $promo->value, 2, '.', ''), '0'), '.');
        $times = (int) ($promo->recurfor ?? 0);
        $how = (int) $promo->recurring !== 1 ? ', first invoice only' : ($times > 0 ? ', recurs ' . $times . ($times === 1 ? ' time' : ' times') : ', on every renewal');
        switch ((string) $promo->type) {
            case 'Percentage': return $value . '% off' . $how;
            case 'Fixed Amount': return $value . ' off' . $how;
            case 'Price Override': return 'Price set to ' . $value . $how;
            case 'Free Setup': return 'No setup fee';
        }

        return (string) $promo->type;
    }
}
