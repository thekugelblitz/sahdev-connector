<?php

namespace SahdevCloud\Lib;

if (!defined("WHMCS")) {
    die("This file cannot be accessed directly");
}

use WHMCS\Database\Capsule;

/**
 * Business reports: what things cost, and what is left (6.10.29).
 *
 * Costs are the owner's own figures, kept in Sahdev's table: what a server costs, what one account on it costs
 * (a control panel licence), what one active service of a product or addon costs, what the registrar takes for
 * a year of a domain ending. A server's cost in WHMCS (Servers > Monthly Cost) is used until one is set here.
 * Payment fees are read from the payments WHMCS recorded; support is staff replies times the minutes and the
 * hourly cost of the settings.
 *
 * Everything is "a month, at today's prices and costs": the recurring income of the last run against the costs
 * as they are now. It says where the business earns and loses today, not what a past month's books were.
 */
final class BiProfit
{
    const SCOPES = ['server', 'server_acct', 'product', 'addon', 'tld'];
    /** Clients kept at each end of the profit list: the page shows the ends, the totals count everyone. */
    const KEEP = 500;
    const SUPPORT_DAYS = 90;

    // ── Costs ─────────────────────────────────────────────────────────────────────────────────────────

    /** @return array<string, array<string, array{amount:float,currency:int,months:int}>> scope => ref => what was saved */
    public static function saved(): array
    {
        $out = [];
        foreach (Capsule::table(Bi::COSTS)->get() as $row) {
            $out[(string) $row->scope][(string) $row->ref] = ['amount' => (float) $row->amount, 'currency' => (int) $row->currency_id, 'months' => max(1, (int) $row->months)];
        }

        return $out;
    }

    /** The ending of a domain as the registrar prices it: ".com", ".co.uk". */
    public static function tld(string $domain): string
    {
        $domain = strtolower(trim($domain));
        $dot = strpos($domain, '.');

        return $dot === false ? '' : substr($domain, $dot);
    }

    /** The Costs screen: every server, and every product, addon and domain ending in use, with what is set. */
    public static function costs(): array
    {
        $saved = self::saved();
        $base = Bi::baseId();
        $row = function (string $scope, string $ref, string $label, string $sub, float $whmcs = 0.0) use ($saved, $base) {
            $s = $saved[$scope][$ref] ?? null;

            return ['scope' => $scope, 'ref' => $ref, 'label' => $label, 'sub' => $sub,
                'amount' => $s ? $s['amount'] : $whmcs, 'currency' => $s ? $s['currency'] : $base, 'months' => $s ? $s['months'] : ($scope === 'tld' ? 12 : 1),
                'source' => $s ? 'set' : ($whmcs > 0 ? 'whmcs' : '')];
        };
        $count = function (int $n, string $one, string $many) { return number_format($n) . ' ' . ($n === 1 ? $one : $many); };

        $accounts = self::accounts();
        $servers = [];
        $perAccount = [];
        foreach (self::servers() as $id => $s) {
            $sub = $count($accounts[$id] ?? 0, 'active account', 'active accounts');
            $servers[] = $row('server', (string) $id, $s['name'], $sub, $s['cost']);
            $perAccount[] = $row('server_acct', (string) $id, $s['name'], $sub);
        }
        $products = [];
        $names = Capsule::table('tblproducts')->pluck('name', 'id');
        foreach (Capsule::table('tblhosting')->where('domainstatus', 'Active')->groupBy('packageid')->selectRaw('packageid, COUNT(*) AS n')->get() as $r) {
            $products[] = $row('product', (string) (int) $r->packageid, (string) ($names[$r->packageid] ?? 'Product #' . (int) $r->packageid), $count((int) $r->n, 'active service', 'active services'));
        }
        $addons = [];
        $names = Capsule::table('tbladdons')->pluck('name', 'id');
        foreach (Capsule::table('tblhostingaddons')->where('status', 'Active')->where('addonid', '>', 0)->groupBy('addonid')->selectRaw('addonid, COUNT(*) AS n')->get() as $r) {
            $addons[] = $row('addon', (string) (int) $r->addonid, (string) ($names[$r->addonid] ?? 'Addon #' . (int) $r->addonid), $count((int) $r->n, 'active addon', 'active addons'));
        }
        $endings = [];
        self::domains(function ($d) use (&$endings) {
            $tld = self::tld((string) $d->domain);
            if ($tld !== '') {
                $endings[$tld] = ($endings[$tld] ?? 0) + 1;
            }
        });
        arsort($endings);
        $tlds = [];
        foreach ($endings as $tld => $n) {
            $tlds[] = $row('tld', (string) $tld, (string) $tld, $count($n, 'active domain', 'active domains'));
        }
        $byLabel = function ($a, $b) { return strcasecmp($a['label'], $b['label']); };
        usort($products, $byLabel);
        usort($addons, $byLabel);

        return ['status' => 'success', 'v' => 1, 'groups' => [
            ['key' => 'server', 'title' => 'Servers', 'per' => 'choose', 'rows' => $servers,
                'hint' => 'What each server costs you. The active accounts on it share it. Until you set one, the Monthly Cost from the server\'s page in WHMCS is used.'],
            ['key' => 'server_acct', 'title' => 'Per account on a server', 'per' => 'month', 'rows' => $perAccount,
                'hint' => 'A cost for every active account on a server, such as a control panel licence billed per account. Leave it empty when the licence is one flat fee: add that to the server.'],
            ['key' => 'product', 'title' => 'Products', 'per' => 'choose', 'rows' => $products,
                'hint' => 'What one active service of a product costs you besides the server: a licence, a reseller fee, a certificate.'],
            ['key' => 'addon', 'title' => 'Addons', 'per' => 'choose', 'rows' => $addons, 'hint' => 'What one active addon costs you.'],
            ['key' => 'tld', 'title' => 'Domains', 'per' => 'year', 'rows' => $tlds, 'hint' => 'What you pay the registrar for one year of each ending.'],
        ]];
    }

    /**
     * Saves what the Costs screen sent: rows of scope, ref, amount, currency and months. An empty or zero amount
     * removes the cost (a server then falls back to its Monthly Cost in WHMCS, unless zero was typed to say it costs nothing).
     */
    public static function saveCosts(array $rows, int $adminId): array
    {
        $currencies = Bi::currencies();
        $now = date('Y-m-d H:i:s');
        foreach (array_slice($rows, 0, 2000) as $r) {
            $scope = is_array($r) ? (string) ($r['scope'] ?? '') : '';
            $ref = is_array($r) ? strtolower(trim((string) ($r['ref'] ?? ''))) : '';
            $okRef = $scope === 'tld' ? (bool) preg_match('/^\.[a-z0-9.-]{1,62}$/', $ref) : (ctype_digit($ref) && (int) $ref > 0);
            if (!in_array($scope, self::SCOPES, true) || !$okRef) {
                continue;
            }
            $typed = trim((string) ($r['amount'] ?? ''));
            $amount = is_numeric($typed) ? max(0.0, min(1000000000.0, (float) $typed)) : 0.0;
            $where = Capsule::table(Bi::COSTS)->where('scope', $scope)->where('ref', $ref);
            // A typed 0 on a server is kept: it says the server costs nothing, whatever WHMCS has.
            if ($amount <= 0 && !($scope === 'server' && $typed !== '' && is_numeric($typed))) {
                $where->delete();
                continue;
            }
            $months = (int) ($r['months'] ?? 1);
            $values = [
                'amount' => $amount,
                'currency_id' => isset($currencies[(int) ($r['currency'] ?? 0)]) ? (int) $r['currency'] : Bi::baseId(),
                'months' => $scope === 'tld' ? 12 : ($scope === 'server_acct' ? 1 : (in_array($months, [1, 3, 6, 12, 24, 36], true) ? $months : 1)),
                'admin_id' => $adminId, 'updated_at' => $now,
            ];
            if ($where->exists()) {
                $where->update($values);
            } else {
                Capsule::table(Bi::COSTS)->insert(['scope' => $scope, 'ref' => $ref] + $values);
            }
        }
        Bi::set('costs_at', $now);

        return self::costs();
    }

    /** @return array<int, array{name:string,cost:float}> every server WHMCS knows, with its Monthly Cost there */
    private static function servers(): array
    {
        $out = [];
        try {
            foreach (Capsule::table('tblservers')->orderBy('name')->get(['id', 'name', 'monthlycost']) as $s) {
                $out[(int) $s->id] = ['name' => trim((string) $s->name) !== '' ? (string) $s->name : 'Server #' . (int) $s->id, 'cost' => max(0.0, (float) $s->monthlycost)];
            }
        } catch (\Throwable $e) {
            // No servers table to read: no server costs.
        }

        return $out;
    }

    /** @return array<int, int> server id => active accounts on it */
    private static function accounts(?int $currency = null): array
    {
        $out = [];
        $query = Capsule::table('tblhosting as h')->where('h.domainstatus', 'Active')->where('h.server', '>', 0)->groupBy('h.server')->selectRaw('h.server AS server, COUNT(*) AS n');
        if ($currency !== null) {
            $query->join('tblclients as c', 'c.id', '=', 'h.userid')->where('c.currency', $currency);
        }
        foreach ($query->get() as $r) {
            $out[(int) $r->server] = (int) $r->n;
        }

        return $out;
    }

    /** Every active domain with its client's currency, a part at a time. */
    private static function domains(callable $each): void
    {
        $last = 0;
        do {
            $rows = Capsule::table('tbldomains as d')->join('tblclients as c', 'c.id', '=', 'd.userid')->where('d.status', 'Active')->where('d.id', '>', $last)->orderBy('d.id')->limit(2000)
                ->get(['d.id', 'd.userid', 'd.domain', 'd.recurringamount', 'd.registrationperiod', 'c.currency'])->all();
            foreach ($rows as $row) {
                $each($row);
                $last = (int) $row->id;
            }
        } while (count($rows) === 2000);
    }

    // ── The numbers behind every profit report ────────────────────────────────────────────────────────

    /** Kept until the next run, a change of costs or settings, or the next day. */
    public static function data(array $view): array
    {
        $settings = Bi::settings();
        $stamp = md5(json_encode([Bi::get('costs_at', ''), BiSnapshot::state()['last'], $settings['staff_hour_cost'], $settings['support_minutes'], $view['today']]));
        $key = 'profit:' . $view['mode'] . ':' . $view['currency'];
        $hit = Bi::get($key);
        if (is_array($hit) && ($hit['stamp'] ?? '') === $stamp) {
            return $hit['data'];
        }
        $data = self::build($view, $settings);
        Bi::set($key, ['stamp' => $stamp, 'data' => $data]);

        return $data;
    }

    private static function build(array $view, array $settings): array
    {
        $today = $view['today'];
        $native = $view['mode'] === 'native';
        $toView = function (float $amount, int $currency) use ($view, $today) {
            return $amount / Bi::rateOn($currency, $today) * Bi::rateOn($view['currency'], $today);
        };

        // Costs a month, in the view's currency.
        $cost = array_fill_keys(self::SCOPES, []);
        foreach (self::saved() as $scope => $rows) {
            foreach ($rows as $ref => $s) {
                $cost[$scope][$ref] = $toView($s['amount'] / $s['months'], $s['currency']);
            }
        }
        $servers = self::servers();
        foreach ($servers as $id => $s) {
            if (!isset($cost['server'][$id]) && $s['cost'] > 0) {
                $cost['server'][$id] = $toView($s['cost'], Bi::baseId());
            }
        }
        $accounts = self::accounts();
        // Native view: a server counts only the accounts of clients billed in the view's currency, and only their part of its cost.
        $mine = $native ? self::accounts($view['currency']) : $accounts;
        $part = function (int $server) use ($accounts, $mine, $native) {
            $all = $accounts[$server] ?? 0;
            if (!$native) {
                return 1.0;
            }

            return $all > 0 ? ($mine[$server] ?? 0) / $all : 0.0;
        };
        $share = function (int $server) use ($cost, $accounts) {
            $n = $accounts[$server] ?? 0;

            return ($n > 0 ? ($cost['server'][$server] ?? 0) / $n : 0) + ($cost['server_acct'][$server] ?? 0);
        };

        // The share of each client's payments that the payment method kept, over a year.
        $feeRate = [];
        $fees = 0.0;
        $paid = 0.0;
        $since = date('Y-m-d', strtotime($today . ' -365 days'));
        $rows = Capsule::table('tblaccounts as a')->join('tblclients as c', 'c.id', '=', 'a.userid')->where('a.date', '>=', $since)->where('a.amountin', '>', 0)->whereRaw('NOT ' . Bi::noteSql('a'))
            ->groupBy('a.userid', 'c.currency')->selectRaw('a.userid, c.currency AS cur, SUM(a.fees) AS fees, SUM(a.amountin) AS paid')->get();
        foreach ($rows as $r) {
            if ((float) $r->paid <= 0) {
                continue;
            }
            $feeRate[(int) $r->userid] = max(0.0, min(0.25, (float) $r->fees / (float) $r->paid));
            $fees += (float) $r->fees / Bi::rateOn((int) $r->cur, $today);
            $paid += (float) $r->paid / Bi::rateOn((int) $r->cur, $today);
        }
        $usual = $paid > 0 ? max(0.0, min(0.25, $fees / $paid)) : 0.0;

        $clients = [];
        $products = [];
        $onServer = [];
        $add = function (int $client, string $product, float $income, float $server, float $unit, int $n) use (&$clients, &$products, $feeRate, $usual) {
            $fee = $income * ($feeRate[$client] ?? $usual);
            if (!isset($clients[$client])) {
                $clients[$client] = ['inc' => 0.0, 'srv' => 0.0, 'unit' => 0.0, 'fee' => 0.0, 'sup' => 0.0, 'rep' => 0, 'ours' => 0];
            }
            $clients[$client]['inc'] += $income;
            $clients[$client]['srv'] += $server;
            $clients[$client]['unit'] += $unit;
            $clients[$client]['fee'] += $fee;
            if (!isset($products[$product])) {
                $products[$product] = ['n' => 0, 'inc' => 0.0, 'cost' => 0.0];
            }
            $products[$product]['n'] += $n;
            $products[$product]['inc'] += $income;
            $products[$product]['cost'] += $server + $unit + $fee;
        };

        $rows = Capsule::table(Bi::ITEMS)->whereIn('kind', ['h', 'a'])->where('mrr', '>', 0)->groupBy('kind', 'client_id', 'currency_id', 'product_id', 'server_id')
            ->selectRaw('kind, client_id, currency_id, product_id, server_id, COUNT(*) AS n, SUM(mrr) AS mrr')->get();
        foreach ($rows as $r) {
            $income = Bi::conv($view, (float) $r->mrr, (int) $r->currency_id, $today);
            if ($income === null) {
                continue;
            }
            $n = (int) $r->n;
            $service = $r->kind === 'h';
            $server = $service ? $n * $share((int) $r->server_id) : 0.0;
            $add((int) $r->client_id, $r->kind . ':' . (int) $r->product_id, $income, $server, $n * ($cost[$service ? 'product' : 'addon'][(int) $r->product_id] ?? 0), $n);
            if ($service && (int) $r->server_id > 0) {
                $id = (int) $r->server_id;
                $onServer[$id] = ['paying' => ($onServer[$id]['paying'] ?? 0) + $n, 'inc' => ($onServer[$id]['inc'] ?? 0) + $income];
            }
        }
        self::domains(function ($d) use ($view, $today, $native, $cost, $add) {
            if ($native && (int) $d->currency !== $view['currency']) {
                return;
            }
            $tld = self::tld((string) $d->domain);
            $monthly = max(0.0, (float) $d->recurringamount) / (max(1, (int) $d->registrationperiod) * 12);
            $add((int) $d->userid, 'd:' . $tld, (float) Bi::conv($view, $monthly, (int) $d->currency, $today), 0.0, (float) ($cost['tld'][$tld] ?? 0), 1);
        });

        // Support: staff replies on tickets opened in the last 90 days, as a monthly cost.
        $from = date('Y-m-d', strtotime($today . ' -' . self::SUPPORT_DAYS . ' days'));
        $perReply = $settings['support_minutes'] / 60 * $toView((float) $settings['staff_hour_cost'], Bi::baseId());
        $replies = function (bool $incidents) use ($from, $native, $view) {
            $query = Capsule::table('tbltickets as t')->join('tblticketreplies as r', function ($j) { $j->on('r.tid', '=', 't.id')->where('r.admin', '<>', ''); })
                ->join('tblclients as c', 'c.id', '=', 't.userid')->where('t.date', '>=', $from)->groupBy('t.userid')->selectRaw('t.userid, COUNT(*) AS n');
            if ($native) {
                $query->where('c.currency', $view['currency']);
            }
            if ($incidents) {
                $query->whereIn('t.id', function ($q) { $q->from('tblsahdevcli_incident_tickets')->select('ticket_id'); });
            }

            return $query->get();
        };
        $blank = ['inc' => 0.0, 'srv' => 0.0, 'unit' => 0.0, 'fee' => 0.0, 'sup' => 0.0, 'rep' => 0, 'ours' => 0];
        foreach ($replies(false) as $r) {
            $id = (int) $r->userid;
            $clients[$id] = ($clients[$id] ?? $blank);
            $clients[$id]['rep'] = (int) $r->n;
            $clients[$id]['sup'] = (int) $r->n / (self::SUPPORT_DAYS / 30) * $perReply;
        }
        try {
            if (Capsule::schema()->hasTable('tblsahdevcli_incident_tickets')) {
                foreach ($replies(true) as $r) {
                    if (isset($clients[(int) $r->userid])) {
                        $clients[(int) $r->userid]['ours'] = (int) $r->n;
                    }
                }
            }
        } catch (\Throwable $e) {
            // No incident links to read: every reply counts as the client's own need.
        }

        $totals = ['inc' => 0.0, 'srv' => 0.0, 'unit' => 0.0, 'fee' => 0.0, 'sup' => 0.0, 'rep' => 0, 'ours' => 0, 'clients' => 0, 'losing' => 0, 'carried' => 0.0];
        $list = [];
        foreach ($clients as $id => $c) {
            $profit = $c['inc'] - $c['srv'] - $c['unit'] - $c['fee'] - $c['sup'];
            foreach (['inc', 'unit', 'fee', 'sup', 'rep', 'ours'] as $k) {
                $totals[$k] += $c[$k];
            }
            $totals['carried'] += $c['srv'];
            $totals['clients'] += $c['inc'] > 0 ? 1 : 0;
            $totals['losing'] += $profit < -0.005 ? 1 : 0;
            $list[] = [$id, round($c['inc'], 2), round($c['srv'], 2), round($c['unit'], 2), round($c['fee'], 2), round($c['sup'], 2), round($profit, 2), $c['rep'], $c['ours']];
        }
        // Every server's whole cost counts, also the part no paying service carries (free accounts, an empty server).
        foreach ($servers as $id => $s) {
            $totals['srv'] += ($cost['server'][$id] ?? 0) * $part($id) + ($cost['server_acct'][$id] ?? 0) * ($mine[$id] ?? 0);
        }
        $totals['fixed'] = array_sum($cost['server']);
        $totals['srv'] = max($totals['srv'], $totals['carried']);
        usort($list, function ($a, $b) { return $a[6] <=> $b[6] ?: $a[0] <=> $b[0]; });
        $support = $list;
        usort($support, function ($a, $b) { return $b[7] <=> $a[7] ?: $a[0] <=> $b[0]; });
        $support = array_values(array_filter(array_slice($support, 0, 200), function ($row) { return $row[7] > 0; }));

        $byServer = [];
        foreach ($servers as $id => $s) {
            $all = $mine[$id] ?? 0;
            $own = ($cost['server'][$id] ?? 0) * $part($id) + ($cost['server_acct'][$id] ?? 0) * $all;
            if ($all > 0 || $own > 0) {
                $byServer[] = [$id, $s['name'], $all, (int) ($onServer[$id]['paying'] ?? 0), round((float) ($onServer[$id]['inc'] ?? 0), 2), round($own, 2),
                    isset($cost['server'][$id]) || $own > 0];
            }
        }
        foreach ($products as $key => $p) {
            $products[$key] = ['n' => $p['n'], 'inc' => round($p['inc'], 2), 'cost' => round($p['cost'], 2)];
        }
        foreach ($totals as $k => $v) {
            $totals[$k] = is_float($v) ? round($v, 2) : $v;
        }

        return [
            'totals' => $totals,
            'count' => count($list),
            'low' => array_slice($list, 0, self::KEEP),
            'high' => array_slice(array_reverse($list), 0, self::KEEP),
            'support' => $support,
            'products' => $products,
            'servers' => $byServer,
            'fee_rate' => round($usual, 4),
            'has_costs' => array_sum(array_map('count', $cost)) > 0,
            'hour_cost' => $settings['staff_hour_cost'] > 0,
        ];
    }

    // ── The report ────────────────────────────────────────────────────────────────────────────────────

    public static function report(array $view, array $params): array
    {
        $show = BiReports::picked($params, 'show', ['clients', 'products', 'servers', 'support'], 'clients');
        $d = self::data($view);
        $t = $d['totals'];
        $costs = $t['srv'] + $t['unit'] + $t['fee'] + $t['sup'];
        $profit = $t['inc'] - $costs;
        $money = function (float $amount, array $more = []) use ($view) { return Bi::viewCell($view, $amount, $more); };
        $margin = function (float $profit, float $income) {
            return $income > 0 ? BiReports::percent($profit / $income * 100) + ($profit < 0 ? ['tone' => 'bad'] : []) : ['d' => "\u{2014}", 'v' => 0, 'tone' => 'muted'];
        };

        $controls = [BiReports::choice('show', 'Show', $show, ['clients' => 'Clients', 'products' => 'Products', 'servers' => 'Servers', 'support' => 'Support cost'])];
        $notices = [];
        if (!$d['has_costs']) {
            $notices[] = ['tone' => 'warn', 'text' => 'No costs are entered yet, so only payment fees are taken off. Enter what your servers, licences and domains cost: open Costs at the top of the Business page in WHMCS.'];
        }
        $loose = $t['srv'] - $t['carried'];
        if ($loose > 0.5) {
            $notices[] = ['tone' => 'info', 'text' => Bi::money($loose, $view['currency']) . ' a month of server cost is carried by no paying service (free accounts, or a server with nothing on it). It is in the totals, and in no client\'s row.'];
        }
        $tiles = [
            BiReports::tile('income', 'Income a month', $money($t['inc']), ['sub' => 'every active service, addon and domain']),
            BiReports::tile('costs', 'Costs a month', $money($costs), ['sub' => 'servers ' . Bi::money($t['srv'], $view['currency']) . ', licences and domains ' . Bi::money($t['unit'], $view['currency'])
                . ', payment fees ' . Bi::money($t['fee'], $view['currency']) . ', support ' . Bi::money($t['sup'], $view['currency'])]),
            BiReports::tile('profit', 'Left a month', $money($profit, $profit < 0 ? ['tone' => 'bad'] : []), ['sub' => 'income minus those costs']),
            BiReports::tile('margin', 'Margin', $margin($profit, $t['inc']), ['sub' => 'what is left of every 100 earned']),
        ];
        $how = [
            'Everything is a month, at today\'s prices and costs: the recurring income of the last run against the costs as they are entered now.',
            'A server\'s cost is shared equally by the active accounts on it. A cost per account, per product, per addon and per domain ending is added for each one.',
            'Payment fees: the share of each client\'s payments of the last 12 months that the payment method kept, as WHMCS recorded it. A client with no payment yet gets the usual share (' . number_format($d['fee_rate'] * 100, 1) . '%).',
            'Support: staff replies on tickets opened in the last ' . self::SUPPORT_DAYS . ' days, each counted as the minutes and at the hourly cost of the Business settings.',
            'Tax, salaries outside support, rent and other overheads are not in here.',
        ];

        if ($show === 'clients') {
            $sort = BiReports::picked($params, 'sort', ['low', 'high'], 'low');
            $controls[] = BiReports::choice('sort', 'Order', $sort, ['low' => 'Least left first', 'high' => 'Most left first']);
            $tiles[] = BiReports::tile('losing', 'Clients that cost more than they pay', ['d' => number_format($t['losing']), 'v' => $t['losing']] + ($t['losing'] > 0 ? ['tone' => 'warn'] : []),
                ['sub' => 'of ' . number_format($d['count']) . ' with income or support']);
            $page = BiReports::paged($d[$sort], $params);
            $names = BiReports::clientNames(array_map(function ($r) { return $r[0]; }, $page['rows']));
            $rows = [];
            foreach ($page['rows'] as $r) {
                $rows[] = ['client' => BiReports::clientCell($r[0], $names), 'inc' => $money($r[1]), 'srv' => $money($r[2]), 'unit' => $money($r[3]), 'fee' => $money($r[4]), 'sup' => $money($r[5]),
                    'left' => $money($r[6], $r[6] < 0 ? ['tone' => 'bad'] : []), 'margin' => $margin($r[6], $r[1])];
            }
            $section = BiReports::table('clients', $sort === 'low' ? 'Clients, least left first' : 'Clients, most left first',
                [['client', 'Client'], ['inc', 'Income a month', 'money'], ['srv', 'Servers', 'money'], ['unit', 'Licences and domains', 'money'], ['fee', 'Payment fees', 'money'],
                    ['sup', 'Support', 'money'], ['left', 'Left', 'money'], ['margin', 'Margin', 'percent']],
                $rows, $page['more'] + ['empty' => 'No client has recurring income yet.']
                    + ($d['count'] > self::KEEP ? ['note' => 'The ' . number_format(self::KEEP) . ' clients at this end of the list. The totals above count all ' . number_format($d['count']) . '.'] : []));
        } elseif ($show === 'products') {
            $names = ['h' => Capsule::table('tblproducts')->pluck('name', 'id'), 'a' => Capsule::table('tbladdons')->pluck('name', 'id')];
            $rows = [];
            foreach ($d['products'] as $key => $p) {
                list($kind, $ref) = explode(':', $key, 2);
                $label = $kind === 'd' ? ($ref !== '' ? $ref . ' domains' : 'Domains') : (($kind === 'a' ? 'Addon: ' : '') . (string) ($names[$kind][(int) $ref] ?? '#' . $ref));
                $left = $p['inc'] - $p['cost'];
                $rows[] = ['product' => $label, 'n' => ['d' => number_format($p['n']), 'v' => $p['n']], 'inc' => $money($p['inc']), 'cost' => $money($p['cost']),
                    'left' => $money($left, $left < 0 ? ['tone' => 'bad'] : []), 'margin' => $margin($left, $p['inc']), 'each' => $money($p['n'] > 0 ? $left / $p['n'] : 0)];
            }
            usort($rows, function ($a, $b) { return $b['inc']['v'] <=> $a['inc']['v']; });
            $page = BiReports::paged($rows, $params);
            $section = BiReports::table('products', 'Products, biggest income first',
                [['product', 'Product'], ['n', 'Active', 'number'], ['inc', 'Income a month', 'money'], ['cost', 'Costs', 'money'], ['left', 'Left', 'money'], ['margin', 'Margin', 'percent'], ['each', 'Left per item', 'money']],
                $page['rows'], $page['more'] + ['empty' => 'No product has recurring income yet.', 'note' => 'Costs here are the server share, the product\'s own cost and payment fees. Support is counted per client, not per product.']);
        } elseif ($show === 'servers') {
            $rows = [];
            foreach ($d['servers'] as $s) {
                $left = $s[4] - $s[5];
                $rows[] = ['server' => ['d' => $s[1], 'href' => 'configservers.php?action=manage&id=' . $s[0]], 'all' => ['d' => number_format($s[2]), 'v' => $s[2]],
                    'free' => ['d' => number_format(max(0, $s[2] - $s[3])), 'v' => max(0, $s[2] - $s[3])] + ($s[2] - $s[3] > 0 ? ['tone' => 'warn'] : []),
                    'inc' => $money($s[4]), 'cost' => ($s[6] ?? $s[5] > 0) ? $money($s[5]) : ['d' => 'Not set', 'v' => 0, 'tone' => 'muted'],
                    'left' => $money($left, $left < 0 ? ['tone' => 'bad'] : []), 'margin' => $margin($left, $s[4]), 'each' => $money($s[2] > 0 ? $s[4] / $s[2] : 0)];
            }
            usort($rows, function ($a, $b) { return $a['left']['v'] <=> $b['left']['v']; });
            $section = BiReports::table('servers', 'Servers, least left first',
                [['server', 'Server'], ['all', 'Active accounts', 'number'], ['free', 'Paying nothing', 'number'], ['inc', 'Income a month', 'money'], ['cost', 'Server cost', 'money'],
                    ['left', 'Left', 'money'], ['margin', 'Margin', 'percent'], ['each', 'Income per account', 'money']],
                $rows, ['empty' => 'No server has an active account or a cost.', 'note' => 'Income of the services on each server against the server\'s own cost. Product, payment and support costs are not in this table.']);
        } else {
            $hours = $t['rep'] * Bi::settings()['support_minutes'] / 60 / (self::SUPPORT_DAYS / 30);
            $tiles = [
                $d['hour_cost']
                    ? BiReports::tile('support', 'Support cost a month', $money($t['sup']), ['sub' => number_format($hours, 1) . ' staff hours a month'])
                    : BiReports::tile('support', 'Support time a month', ['d' => number_format($hours, 1) . ' h', 'v' => round($hours, 1)], ['sub' => 'set what an hour costs in Settings to see money']),
                BiReports::tile('share', 'Of your income', $t['inc'] > 0 && $d['hour_cost'] ? BiReports::percent($t['sup'] / $t['inc'] * 100, 1) : ['d' => "\u{2014}", 'v' => 0, 'tone' => 'muted'], ['sub' => 'goes into answering tickets']),
                BiReports::tile('replies', 'Staff replies', ['d' => number_format($t['rep']), 'v' => $t['rep']], ['sub' => 'on tickets opened in the last ' . self::SUPPORT_DAYS . ' days']),
                BiReports::tile('ours', 'During your own incidents', $t['rep'] > 0 ? BiReports::percent($t['ours'] / $t['rep'] * 100) : ['d' => "\u{2014}", 'v' => 0, 'tone' => 'muted'],
                    ['sub' => 'of those replies were on tickets linked to an incident']),
            ];
            if (!$d['hour_cost']) {
                $notices[] = ['tone' => 'info', 'text' => 'Support is shown in replies and hours. To see it as money, set what an hour of support costs you: Settings, at the top of the Business page in WHMCS.'];
            }
            $page = BiReports::paged($d['support'], $params);
            $names = BiReports::clientNames(array_map(function ($r) { return $r[0]; }, $page['rows']));
            $rows = [];
            foreach ($page['rows'] as $r) {
                $part = $r[1] > 0 ? $r[5] / $r[1] * 100 : null;
                $rows[] = ['client' => BiReports::clientCell($r[0], $names), 'rep' => ['d' => number_format($r[7]), 'v' => $r[7]], 'ours' => ['d' => number_format($r[8]), 'v' => $r[8]],
                    'sup' => $money($r[5]), 'inc' => $money($r[1]),
                    'part' => $part === null ? ['d' => $r[5] > 0 ? 'No income' : "\u{2014}", 'v' => 0, 'tone' => $r[5] > 0 ? 'bad' : 'muted'] : BiReports::percent($part) + ($part >= 50 ? ['tone' => 'bad'] : ($part >= 25 ? ['tone' => 'warn'] : []))];
            }
            $section = BiReports::table('support', 'Clients who take the most support',
                [['client', 'Client'], ['rep', 'Staff replies', 'number'], ['ours', 'During our incidents', 'number'], ['sup', 'Support cost a month', 'money'], ['inc', 'Income a month', 'money'], ['part', 'Support of income', 'percent']],
                $rows, $page['more'] + ['empty' => 'No staff reply on a ticket opened in the last ' . self::SUPPORT_DAYS . ' days.',
                    'note' => 'Replies during your own incidents are your cost to prevent, not the client\'s doing.']);
        }

        return ['controls' => $controls, 'notices' => $notices, 'tiles' => $tiles, 'sections' => [$section, BiReports::text('how', 'How this is counted', $how)]];
    }
}
