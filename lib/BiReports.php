<?php

namespace SahdevCloud\Lib;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

use WHMCS\Database\Capsule;

/**
 * Business reports: the list of reports and the one answer format they all use ("report v1",
 * docs/saas/contracts/business.md): tiles, then sections (chart, table, text) in the order they are drawn.
 * The WHMCS page, the Sahdev Cloud portal and the staff app each draw this format with one renderer, so a new
 * report is one method here and needs no change on the other sides.
 */
final class BiReports
{
    /** key => title, the method that builds it, and whether it needs the paid add-on. */
    const REPORTS = [
        'overview' => ['title' => 'Overview', 'call' => [BiRevenue::class, 'overview'], 'paid' => false],
        'team' => ['title' => 'Support and Sahdev', 'call' => [BiRevenue::class, 'team'], 'paid' => false],
        'mrr_change' => ['title' => 'Why recurring revenue changed', 'call' => [BiRevenue::class, 'mrrChange'], 'paid' => false],
        'income_change' => ['title' => 'Why money in changed', 'call' => [BiRevenue::class, 'incomeChange'], 'paid' => false],
        'unpaid' => ['title' => 'Overdue invoices', 'call' => [BiRevenue::class, 'unpaid'], 'paid' => false],
        'lost_clients' => ['title' => 'Clients lost', 'call' => [BiRevenue::class, 'lostClients'], 'paid' => false],
        'old_price' => ['title' => 'Services under today\'s price', 'call' => [BiChecks::class, 'oldPriceReport'], 'paid' => true],
        // 6.10.26
        'brief' => ['title' => 'Today', 'call' => [BiBrief::class, 'report'], 'paid' => true, 'locked' => 'clients'],
        'renewals' => ['title' => 'Renewal forecast', 'call' => [BiClientReports::class, 'renewals'], 'paid' => true, 'locked' => 'clients'],
        'leaving' => ['title' => 'Why clients leave', 'call' => [BiClientReports::class, 'leaving'], 'paid' => true, 'locked' => 'clients'],
        // 6.10.29
        'profit' => ['title' => 'Profit', 'call' => [BiProfit::class, 'report'], 'paid' => true, 'locked' => 'profit'],
        'pricing' => ['title' => 'Pricing', 'call' => [BiPricing::class, 'report'], 'paid' => true, 'locked' => 'profit'],
        'income' => ['title' => 'Income', 'call' => [BiIncome::class, 'report'], 'paid' => true, 'locked' => 'profit'],
        // 6.10.30
        'ask' => ['title' => 'Ask', 'call' => [BiAsk::class, 'report'], 'paid' => true, 'locked' => 'ask'],
    ];

    /** What the locked "Ask" tab of 6.10.30 says it holds. */
    const LOCKED_ASK = [
        'feature' => 'business_reports',
        'title' => 'Ask your business',
        'text' => 'Type a question in your own words. Sahdev picks the report that answers it and puts a short answer on top, from your own figures.',
        'points' => [
            'Ask: "Which clients cost me more than they pay?", "Why did recurring revenue change?", "How fast do we answer tickets?"',
            'Support quality: how long clients wait for a first reply, tickets with no reply yet, ratings, per department',
            'Sahdev\'s value: staff time saved and money found, next to what the AI cost',
            'Goals and notes: a target for recurring revenue, money in or clients, and your own notes marked on the charts',
        ],
    ];

    /** What a locked tab of the 6.10.29 reports says it holds. */
    const LOCKED_PROFIT = [
        'feature' => 'business_reports',
        'title' => 'Profit and pricing',
        'text' => 'Enter what your servers, licences and domains cost once, and Sahdev shows what is left: per client, per product and per server.',
        'points' => [
            'Profit: what each client, product and server leaves you after server, licence, domain, payment and support costs',
            'Pricing: prices that drifted with the exchange rate, what a price rise would bring and when, a "what if" test, and what each promo code really brought',
            'Income: what you earned each month against what was paid in, how much is paid for but not delivered yet, and how much hangs on one client, payment method or server',
        ],
    ];

    /** @return array the locked panel of a report's group */
    public static function lockedFor(string $group): array
    {
        $panels = ['profit' => self::LOCKED_PROFIT, 'clients' => self::LOCKED_CLIENTS, 'ask' => self::LOCKED_ASK];

        return $panels[$group] ?? self::LOCKED;
    }

    /** What a locked tab of the 6.10.26 reports says it holds. */
    const LOCKED_CLIENTS = [
        'feature' => 'business_reports',
        'title' => 'Clients and renewals',
        'text' => 'Sahdev reads your clients every night and tells you who may leave, which renewals need a look and who is worth winning back.',
        'points' => [
            'Today: a short morning brief of what changed and what to do first',
            'Clients to act on: clients at risk with the reasons, yearly renewals coming up, former clients to win back, upgrade chances',
            'Renewal forecast: what falls due in 30, 60 and 90 days and how much of it is usually paid',
            'Why clients leave: every cancellation sorted by reason, with the monthly value lost',
        ],
    ];

    const LOCKED = [
        'feature' => 'business_reports',
        'title' => 'Money to act on',
        'text' => 'Sahdev checks your servers and your billing every night and lists what costs you money, with the reason and one next step.',
        'points' => [
            'Server and billing match: accounts you host but do not bill, and services billed with no account',
            'Billing mistake watch: paid invoices with money missing, payments recorded twice, the same period invoiced twice',
            'Lost money finder: active services that are not invoiced, old low prices, overdue invoices nobody followed up',
        ],
    ];

    /** What the page offers: tabs in order, currencies, views, periods and the state of the nightly run. */
    public static function catalog(): array
    {
        $unlocked = Bi::unlocked();
        $currencies = [];
        foreach (Bi::currencies() as $c) {
            $currencies[] = ['id' => $c['id'], 'code' => $c['code'], 'prefix' => $c['prefix'], 'suffix' => $c['suffix'], 'default' => $c['default']];
        }
        $views = [];
        foreach (Bi::VIEWS as $key => $label) {
            $views[] = ['key' => $key, 'label' => $label];
        }
        $inbox = ['key' => 'inbox', 'title' => 'Money to act on', 'kind' => 'inbox', 'locked' => !$unlocked];
        if ($unlocked) {
            $inbox['count'] = BiFindings::openCount();
        }
        $clients = ['key' => 'clients', 'title' => 'Clients to act on', 'kind' => 'inbox', 'scope' => 'clients', 'locked' => !$unlocked];
        if ($unlocked) {
            $clients['count'] = BiFindings::openCount('clients');
        }
        $run = BiSnapshot::state();

        return [
            'status' => 'success', 'v' => 1,
            'unlocked' => $unlocked,
            'ready' => BiSnapshot::ready(),
            'as_of' => $run['last'],
            'currencies' => $currencies,
            'views' => $views,
            'periods' => Bi::PERIODS,
            'tabs' => [
                ['key' => 'overview', 'title' => 'Overview', 'kind' => 'report', 'locked' => false],
                ['key' => 'brief', 'title' => 'Today', 'kind' => 'report', 'locked' => !$unlocked],
                ['key' => 'ask', 'title' => 'Ask', 'kind' => 'report', 'locked' => !$unlocked],
                $inbox,
                $clients,
                ['key' => 'renewals', 'title' => 'Renewals', 'kind' => 'report', 'locked' => !$unlocked],
                ['key' => 'leaving', 'title' => 'Why clients leave', 'kind' => 'report', 'locked' => !$unlocked],
                ['key' => 'profit', 'title' => 'Profit', 'kind' => 'report', 'locked' => !$unlocked],
                ['key' => 'pricing', 'title' => 'Pricing', 'kind' => 'report', 'locked' => !$unlocked],
                ['key' => 'income', 'title' => 'Income', 'kind' => 'report', 'locked' => !$unlocked],
                ['key' => 'team', 'title' => 'Support and Sahdev', 'kind' => 'report', 'locked' => false],
            ],
            'run' => $run,
        ];
    }

    public static function run(string $key, array $in): array
    {
        $def = self::REPORTS[$key] ?? null;
        if ($def === null) {
            return ['status' => 'error', 'code' => 'bad_request', 'message' => 'Unknown report.'];
        }
        if ($def['paid'] && !Bi::unlocked()) {
            return ['status' => 'success', 'v' => 1, 'locked' => self::lockedFor((string) ($def['locked'] ?? ''))];
        }
        $view = Bi::view($in);
        $params = $in['params'] ?? [];
        if (is_string($params)) {
            $params = json_decode($params, true);
        }
        $report = call_user_func($def['call'], $view, is_array($params) ? $params : []);
        $currency = Bi::currencies()[$view['currency']] ?? ['code' => ''];

        return ['status' => 'success', 'v' => 1, 'report' => [
            'key' => $key,
            'title' => $def['title'],
            'as_of' => BiSnapshot::state()['last'],
            'view' => ['mode' => $view['mode'], 'currency' => ['id' => $view['currency'], 'code' => $currency['code']], 'period' => $view['period']],
        ] + $report + ['notices' => [], 'tiles' => [], 'sections' => []]];
    }

    // ── Pieces of the format ──────────────────────────────────────────────────────────────────────────

    /** @param array|string|int|float $value a cell */
    public static function tile(string $key, string $label, $value, array $more = []): array
    {
        return ['key' => $key, 'label' => $label, 'value' => $value] + array_filter($more, function ($v) { return $v !== null; });
    }

    /** Change from $was to $now in percent, or null when there is nothing to compare with. */
    public static function delta(float $now, float $was, bool $upIsGood, string $label): ?array
    {
        if (abs($was) < 0.005) {
            return null;
        }
        $pct = ($now - $was) / abs($was) * 100;
        $dir = abs($pct) < 0.05 ? 'flat' : ($pct > 0 ? 'up' : 'down');

        return [
            'd' => ($pct > 0 ? '+' : '') . number_format($pct, 1) . '%',
            'dir' => $dir,
            'tone' => $dir === 'flat' ? 'neutral' : (($dir === 'up') === $upIsGood ? 'good' : 'bad'),
            'label' => $label,
        ];
    }

    public static function chart(string $key, string $title, array $chart, array $more = []): array
    {
        return ['kind' => 'chart', 'key' => $key, 'title' => $title, 'chart' => $chart] + $more + ['width' => 'half'];
    }

    /** @param array<int, array{0:string,1:string,2:string}> $columns key, label, type */
    public static function table(string $key, string $title, array $columns, array $rows, array $more = []): array
    {
        $cols = [];
        foreach ($columns as $c) {
            $cols[] = ['key' => $c[0], 'label' => $c[1], 'type' => $c[2] ?? 'text'];
        }

        return ['kind' => 'table', 'key' => $key, 'title' => $title, 'columns' => $cols, 'rows' => array_values($rows)] + $more + ['width' => 'full', 'empty' => 'Nothing to show.'];
    }

    public static function text(string $key, string $title, array $lines, array $more = []): array
    {
        return ['kind' => 'text', 'key' => $key, 'title' => $title, 'lines' => array_values($lines)] + $more + ['width' => 'full'];
    }

    public static function percent(float $value, int $decimals = 0): array
    {
        return ['d' => number_format($value, $decimals) . '%', 'v' => round($value, 2)];
    }

    /** "20 Dec 2026" for a Y-m-d day. */
    public static function day(string $day): string
    {
        $time = strtotime(substr($day, 0, 10));

        return $time ? date('j M Y', $time) : '';
    }

    // ── Names for links ───────────────────────────────────────────────────────────────────────────────

    /** @return array<int, string> client id => name as WHMCS lists it */
    public static function clientNames(array $ids): array
    {
        $out = [];
        foreach (array_chunk(array_values(array_unique(array_filter(array_map('intval', $ids)))), 500) as $part) {
            foreach (Capsule::table('tblclients')->whereIn('id', $part)->get(['id', 'firstname', 'lastname', 'companyname']) as $c) {
                $name = trim((string) $c->companyname) !== '' ? trim((string) $c->companyname) : trim($c->firstname . ' ' . $c->lastname);
                // WHMCS keeps names HTML-escaped ("Smith &amp; Sons").
                $name = html_entity_decode($name, ENT_QUOTES, 'UTF-8');
                $out[(int) $c->id] = $name !== '' ? $name : 'Client #' . (int) $c->id;
            }
        }

        return $out;
    }

    public static function clientCell(int $id, array $names): array
    {
        return ['d' => $names[$id] ?? ('Client #' . $id), 'href' => 'clientssummary.php?userid=' . $id];
    }

    /**
     * What an item is, with its WHMCS link: "Product (example.com)", an addon's name or a domain.
     *
     * @param array<int, array{0:string,1:int}> $items kind and id
     * @return array<string, array{d:string,href:string}> keyed "h:12"
     */
    public static function itemCells(array $items): array
    {
        $ids = ['h' => [], 'a' => [], 'd' => []];
        foreach ($items as $item) {
            $ids[$item[0]][] = (int) $item[1];
        }
        $out = [];
        foreach (array_chunk(array_unique($ids['h']), 500) as $part) {
            $rows = Capsule::table('tblhosting as s')->leftJoin('tblproducts as p', 'p.id', '=', 's.packageid')->whereIn('s.id', $part)->get(['s.id', 's.userid', 's.domain', 'p.name']);
            foreach ($rows as $r) {
                $out['h:' . (int) $r->id] = ['d' => trim((string) ($r->name ?: 'Service') . (trim((string) $r->domain) !== '' ? ' (' . $r->domain . ')' : '')),
                    'href' => 'clientsservices.php?userid=' . (int) $r->userid . '&id=' . (int) $r->id];
            }
        }
        foreach (array_chunk(array_unique($ids['a']), 500) as $part) {
            $rows = Capsule::table('tblhostingaddons as s')->leftJoin('tbladdons as p', 'p.id', '=', 's.addonid')->leftJoin('tblhosting as hs', 'hs.id', '=', 's.hostingid')
                ->whereIn('s.id', $part)->get(['s.id', 'hs.userid', 's.hostingid', 's.name as own_name', 'p.name']);
            foreach ($rows as $r) {
                $out['a:' . (int) $r->id] = ['d' => 'Addon: ' . (trim((string) $r->own_name) !== '' ? $r->own_name : ($r->name ?: '#' . (int) $r->id)),
                    'href' => 'clientsservices.php?userid=' . (int) $r->userid . '&id=' . (int) $r->hostingid . '&aid=' . (int) $r->id];
            }
        }
        foreach (array_chunk(array_unique($ids['d']), 500) as $part) {
            foreach (Capsule::table('tbldomains')->whereIn('id', $part)->get(['id', 'userid', 'domain']) as $r) {
                $out['d:' . (int) $r->id] = ['d' => 'Domain: ' . $r->domain, 'href' => 'clientsdomains.php?userid=' . (int) $r->userid . '&id=' . (int) $r->id];
            }
        }

        return $out;
    }

    // ── Controls (6.10.29): the choices a person changes on the page, sent back as the report's params ──

    /** @param array<string, string> $options value => label */
    public static function choice(string $key, string $label, string $value, array $options, string $type = 'choice'): array
    {
        $list = [];
        foreach ($options as $v => $l) {
            $list[] = ['value' => (string) $v, 'label' => $l];
        }

        return ['key' => $key, 'label' => $label, 'type' => $type, 'value' => $value, 'options' => $list];
    }

    public static function number(string $key, string $label, $value, $min, $max, string $suffix = '', string $hint = ''): array
    {
        return array_filter(['key' => $key, 'label' => $label, 'type' => 'number', 'value' => $value, 'min' => $min, 'max' => $max, 'step' => 1, 'suffix' => $suffix, 'hint' => $hint],
            function ($v) { return $v !== ''; });
    }

    /** The value a person picked, when it is one of the allowed ones. */
    public static function picked(array $params, string $key, array $allowed, string $default): string
    {
        $value = isset($params[$key]) && is_scalar($params[$key]) ? (string) $params[$key] : '';

        return in_array($value, $allowed, true) ? $value : $default;
    }

    /** A number a person typed, held between $min and $max. */
    public static function between(array $params, string $key, float $min, float $max, float $default): float
    {
        $value = isset($params[$key]) && is_numeric($params[$key]) ? (float) $params[$key] : $default;

        return max($min, min($max, $value));
    }

    /** One page of rows, with what the pager needs. */
    public static function paged(array $rows, array $params, int $perPage = 50): array
    {
        $pages = max(1, (int) ceil(count($rows) / $perPage));
        $page = max(1, min($pages, (int) ($params['page'] ?? 1)));

        return ['rows' => array_slice($rows, ($page - 1) * $perPage, $perPage), 'more' => ['total' => count($rows), 'page' => $page, 'per_page' => $perPage]];
    }
}
