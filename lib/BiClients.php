<?php

namespace SahdevCloud\Lib;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

use WHMCS\Database\Capsule;

/**
 * Business reports: the nightly checks behind "Clients to act on" (6.10.26).
 *
 *  - Clients at risk: paying clients with signs of leaving, each sign worth points that are shown.
 *  - Renewals to look after: yearly (or longer) services, addons and domains due soon or just overdue.
 *  - Clients to win back: former clients who paid a fair amount and left in the last 18 months.
 *  - Upgrade chances: services close to their plan's limit, and clients who keep only domains here.
 *
 * Like BiChecks, every check only reads WHMCS in set-based queries and hands what it found to BiFindings::sync.
 * A check that fails is skipped and leaves its findings as they were.
 */
final class BiClients
{
    const STEPS = ['risk', 'renewals', 'winback', 'upgrades'];

    const LIVE = ['Active', 'Suspended', 'Pending'];
    const ENDED = ['Cancelled', 'Terminated', 'Fraud'];
    /** Billing cycles of a year or more: their renewals are rare and large, so each one gets a look. */
    const LONG = ['Annually', 'Biennially', 'Triennially'];
    /** A former client is worth a message for this long after the last payment, and not before a month has passed. */
    const WINBACK_DAYS = [30, 540];
    /** A renewal that is overdue stays listed this long. */
    const OVERDUE_DAYS = 30;
    /** A service that uses this share of its disk space or traffic is close to its limit. */
    const NEAR_LIMIT = 0.85;

    /**
     * The next checks, until $deadline.
     *
     * @param array|null $state where the last tick stopped
     * @return array{0:array,1:bool} the state to keep, and whether every check has run
     */
    public static function tick($state, float $deadline): array
    {
        $state = is_array($state) ? $state : ['i' => 0];
        while ($state['i'] < count(self::STEPS) && microtime(true) < $deadline) {
            $step = self::STEPS[$state['i']];
            try {
                self::{$step}();
            } catch (\Throwable $e) {
                ModuleLogger::warning('Bi.clients', $step . ': ' . $e->getMessage(), null);
            }
            $state['i']++;
        }

        return [$state, $state['i'] >= count(self::STEPS)];
    }

    // ── Clients at risk ──────────────────────────────────────────────────────────────────────

    /** Signs that a paying client may leave. Each sign has points; a client at or over the limit is listed. */
    private static function risk(): void
    {
        $settings = Bi::settings();
        $today = date('Y-m-d');
        $ago = function (int $days) use ($today) { return date('Y-m-d', strtotime($today . ' -' . $days . ' days')); };
        $signs = [];
        $add = function (int $client, int $points, string $text) use (&$signs) {
            if ($client > 0) {
                $signs[$client][] = [$points, $text];
            }
        };

        $rows = Capsule::table('tblinvoices')->where('status', 'Unpaid')->where('duedate', '<', $ago(7))->where('duedate', '>=', $ago($settings['lookback_days']))
            ->groupBy('userid')->selectRaw('userid, COUNT(*) AS n, MIN(duedate) AS oldest')->get();
        foreach ($rows as $r) {
            $days = self::daysBetween(substr((string) $r->oldest, 0, 10), $today);
            $add((int) $r->userid, $days > 30 ? 35 : 25, (int) $r->n > 1
                ? number_format((int) $r->n) . ' unpaid invoices, the oldest ' . number_format($days) . ' days overdue'
                : 'An unpaid invoice, ' . number_format($days) . ' days overdue');
        }

        if (self::has('tblcancelrequests')) {
            $rows = Capsule::table('tblcancelrequests as q')->join('tblhosting as h', 'h.id', '=', 'q.relid')->whereIn('h.domainstatus', ['Active', 'Suspended'])
                ->where('q.date', '>=', $ago(120))->groupBy('h.userid')->selectRaw('h.userid, COUNT(DISTINCT h.id) AS n, MAX(h.domain) AS domain')->get();
            foreach ($rows as $r) {
                $add((int) $r->userid, 40, (int) $r->n > 1 ? 'Asked to cancel ' . (int) $r->n . ' services that are still active'
                    : 'Asked to cancel ' . (trim((string) $r->domain) !== '' ? $r->domain : 'a service') . ', which is still active');
            }
        }

        $rows = Capsule::table('tbltickets')->where('userid', '>', 0)->where('date', '>=', $ago(30))->groupBy('userid')->havingRaw('COUNT(*) >= 3')
            ->selectRaw('userid, COUNT(*) AS n')->get();
        foreach ($rows as $r) {
            $add((int) $r->userid, 15, number_format((int) $r->n) . ' tickets in the last 30 days');
        }

        foreach (Capsule::table('tblhosting')->where('domainstatus', 'Suspended')->groupBy('userid')->selectRaw('userid, COUNT(*) AS n')->get() as $r) {
            $add((int) $r->userid, 20, (int) $r->n > 1 ? (int) $r->n . ' services are suspended' : 'A service is suspended');
        }

        $rows = Capsule::table(Bi::MOVES)->where('move', 'contraction')->where('day', '>=', $ago(90))->groupBy('client_id')->selectRaw('client_id, COUNT(*) AS n')->get();
        foreach ($rows as $r) {
            $add((int) $r->client_id, 20, 'Moved to a smaller plan or dropped an item in the last 90 days');
        }

        $rows = Capsule::table('tbldomains')->where('status', 'Active')->where('donotrenew', 1)->where('nextduedate', '>=', $today)
            ->where('nextduedate', '<=', date('Y-m-d', strtotime($today . ' +60 days')))->groupBy('userid')->selectRaw('userid, COUNT(*) AS n, MAX(domain) AS domain')->get();
        foreach ($rows as $r) {
            $add((int) $r->userid, 15, (int) $r->n > 1 ? 'Renewal is switched off for ' . (int) $r->n . ' domains due soon' : 'Renewal is switched off for ' . $r->domain);
        }

        // "Has not signed in" says little alone, so it is only read for clients who already show a sign.
        if ($signs && self::has('tblclients', 'lastlogin')) {
            foreach (array_chunk(array_keys($signs), 500) as $part) {
                $quiet = Capsule::table('tblclients')->whereIn('id', $part)->where('lastlogin', '>', '1971-01-01')->where('lastlogin', '<', $ago(180))->pluck('id');
                foreach ($quiet as $id) {
                    $add((int) $id, 10, 'Has not signed in for six months');
                }
            }
        }

        $found = [];
        $paying = self::payingNow(array_keys($signs));
        foreach ($signs as $client => $list) {
            $score = min(100, array_sum(array_map(function ($s) { return $s[0]; }, $list)));
            if ($score < $settings['risk_points'] || !isset($paying[$client])) {
                continue;
            }
            usort($list, function ($a, $b) { return $b[0] <=> $a[0]; });
            $found[] = [
                'ukey' => 'risk:' . $client, 'client_id' => $client,
                'subject' => 'Risk ' . $score . ' of 100 · ' . $paying[$client]['n'] . ($paying[$client]['n'] === 1 ? ' active item' : ' active items'),
                'amount' => $paying[$client]['mrr'], 'currency_id' => $paying[$client]['currency'], 'per' => 'month',
                'reasons' => array_map(function ($s) { return $s[1] . ' (' . $s[0] . ' points)'; }, $list),
                'links' => [['label' => 'Open client', 'href' => 'clientssummary.php?userid=' . $client], ['label' => 'Invoices', 'href' => 'clientsinvoices.php?userid=' . $client]],
            ];
        }
        BiFindings::sync('risk_client', $found);
    }

    /** @return array<int, array{mrr:float,n:int,currency:int}> what each of these clients pays a month now, from the last snapshot */
    private static function payingNow(array $clientIds): array
    {
        $out = [];
        foreach (array_chunk($clientIds, 500) as $part) {
            $rows = Capsule::table(Bi::ITEMS)->whereIn('client_id', $part)->where('mrr', '>', 0)->groupBy('client_id', 'currency_id')
                ->selectRaw('client_id, currency_id, SUM(mrr) AS mrr, COUNT(*) AS n')->get();
            foreach ($rows as $r) {
                $out[(int) $r->client_id] = ['mrr' => round((float) $r->mrr, 2), 'n' => (int) $r->n, 'currency' => (int) $r->currency_id];
            }
        }

        return $out;
    }

    // ── Renewals to look after ────────────────────────────────────────────────────────────────

    /** Yearly or longer items due within the window, or overdue by up to a month. Monthly renewals are left to WHMCS. */
    private static function renewals(): void
    {
        $settings = Bi::settings();
        $today = date('Y-m-d');
        $from = date('Y-m-d', strtotime($today . ' -' . self::OVERDUE_DAYS . ' days'));
        $to = date('Y-m-d', strtotime($today . ' +' . $settings['renewal_days'] . ' days'));
        $startedAt = date('Y-m-d H:i:s');

        $due = [];
        // A source cut at its limit may hide items that are still due: those must not be cleared as "no longer due".
        $scope = ['h' => 'renew:h', 'a' => 'renew:a', 'd' => 'renew:d'];
        $rows = Capsule::table('tblhosting as s')->join('tblclients as c', 'c.id', '=', 's.userid')->where('s.domainstatus', 'Active')->whereIn('s.billingcycle', self::LONG)
            ->where('s.amount', '>', 0)->whereBetween('s.nextduedate', [$from, $to])->orderBy('s.amount', 'desc')->limit(1500)
            ->get(['s.id', 's.userid', 's.amount', 's.billingcycle', 's.nextduedate', 'c.currency']);
        if (count($rows) >= 1500) {
            unset($scope['h']);
        }
        foreach ($rows as $r) {
            $due[] = ['h', $r, 'Pays ' . self::cycleWord((string) $r->billingcycle), false];
        }
        $rows = Capsule::table('tblhostingaddons as s')->join('tblhosting as hs', 'hs.id', '=', 's.hostingid')->join('tblclients as c', 'c.id', '=', 'hs.userid')
            ->where('s.status', 'Active')->whereIn('s.billingcycle', self::LONG)->where('s.recurring', '>', 0)->whereBetween('s.nextduedate', [$from, $to])
            ->orderBy('s.recurring', 'desc')->limit(1500)->get(['s.id', 'hs.userid', 's.recurring as amount', 's.billingcycle', 's.nextduedate', 'c.currency']);
        if (count($rows) >= 1500) {
            unset($scope['a']);
        }
        foreach ($rows as $r) {
            $due[] = ['a', $r, 'Pays ' . self::cycleWord((string) $r->billingcycle), false];
        }
        $rows = Capsule::table('tbldomains as s')->join('tblclients as c', 'c.id', '=', 's.userid')->where('s.status', 'Active')->where('s.recurringamount', '>', 0)
            ->whereBetween('s.nextduedate', [$from, $to])->orderBy('s.recurringamount', 'desc')->limit(1500)
            ->get(['s.id', 's.userid', 's.recurringamount as amount', 's.registrationperiod', 's.nextduedate', 's.donotrenew', 'c.currency']);
        if (count($rows) >= 1500) {
            unset($scope['d']);
        }
        foreach ($rows as $r) {
            $years = max(1, (int) $r->registrationperiod);
            $due[] = ['d', $r, 'Renews for ' . $years . ($years === 1 ? ' year' : ' years'), (int) $r->donotrenew === 1];
        }

        $atRisk = array_flip(array_map('intval', Capsule::table(Bi::FINDINGS)->where('kind', 'risk_client')->where('state', 'open')->pluck('client_id')->all()));
        $cells = BiReports::itemCells(array_map(function ($d) { return [$d[0], (int) $d[1]->id]; }, $due));
        $found = [];
        foreach ($due as $d) {
            list($kind, $r, $how, $off) = $d;
            $day = substr((string) $r->nextduedate, 0, 10);
            $days = self::daysBetween($today, $day);
            $cell = $cells[$kind . ':' . (int) $r->id] ?? ['d' => 'Item #' . (int) $r->id, 'href' => 'clientssummary.php?userid=' . (int) $r->userid];
            $reasons = [$days >= 0
                ? 'Due on ' . BiReports::day($day) . ($days === 0 ? ' (today)' : ' (in ' . $days . ($days === 1 ? ' day)' : ' days)'))
                : 'Was due on ' . BiReports::day($day) . ' and is ' . abs($days) . (abs($days) === 1 ? ' day' : ' days') . ' overdue', $how];
            if ($off) {
                $reasons[] = 'Renewal is switched off in WHMCS: it will not be invoiced';
            }
            if (isset($atRisk[(int) $r->userid])) {
                $reasons[] = 'This client is on the at-risk list';
            }
            $found[] = [
                'ukey' => 'renew:' . $kind . (int) $r->id . ':' . $day, 'client_id' => (int) $r->userid, 'subject' => $cell['d'],
                'amount' => (float) $r->amount, 'currency_id' => (int) $r->currency, 'per' => 'once', 'reasons' => $reasons,
                'links' => [['label' => $kind === 'd' ? 'Open domain' : 'Open service', 'href' => $cell['href']], ['label' => 'Invoices', 'href' => 'clientsinvoices.php?userid=' . (int) $r->userid]],
            ];
        }
        BiFindings::sync('renew_due', $found, count($scope) === 3 ? null : array_values($scope));
        self::renewalOutcomes($startedAt);
    }

    /** What became of the renewals this run stopped finding: paid (the next due date moved on) or not. */
    private static function renewalOutcomes(string $since): void
    {
        $tables = ['h' => ['tblhosting', 'domainstatus'], 'a' => ['tblhostingaddons', 'status'], 'd' => ['tbldomains', 'status']];
        $rows = Capsule::table(Bi::FINDINGS)->where('kind', 'renew_due')->where('state', 'cleared')->where('cleared_at', '>=', $since)->limit(500)->get();
        foreach ($rows as $row) {
            if (!preg_match('/^renew:([had])(\d+):(\d{4}-\d{2}-\d{2})$/', (string) $row->ukey, $m)) {
                continue;
            }
            $item = Capsule::table($tables[$m[1]][0])->where('id', (int) $m[2])->first();
            $status = $item ? (string) $item->{$tables[$m[1]][1]} : '';
            if ($item && $status === 'Active' && substr((string) $item->nextduedate, 0, 10) > $m[3]) {
                BiFindings::outcome((int) $row->id, 'Renewed: ' . Bi::money((float) $row->amount, (int) $row->currency_id) . ' kept', 'good');
            } elseif (!$item || in_array($status, array_merge(self::ENDED, ['Expired', 'Transferred Away', 'Redemption']), true)) {
                BiFindings::outcome((int) $row->id, 'Not renewed: ' . Bi::money((float) $row->amount, (int) $row->currency_id) . ' lost', 'bad');
            } else {
                BiFindings::outcome((int) $row->id, 'No longer due', 'muted');
            }
        }
    }

    // ── Clients to win back ──────────────────────────────────────────────────────────────────

    /** Former clients: nothing live now, a fair amount paid in all, and the last payment one to eighteen months ago. */
    private static function winback(): void
    {
        $settings = Bi::settings();
        $today = date('Y-m-d');
        $oldest = date('Y-m-d', strtotime($today . ' -' . self::WINBACK_DAYS[1] . ' days'));
        $newest = date('Y-m-d', strtotime($today . ' -' . self::WINBACK_DAYS[0] . ' days'));

        // What their ended services paid a month, in their own currency.
        $was = [];
        $rows = Capsule::table('tblhosting')->whereIn('domainstatus', ['Cancelled', 'Terminated'])->where('nextduedate', '>=', $oldest)->where('amount', '>', 0)
            ->groupBy('userid', 'billingcycle')->selectRaw('userid, billingcycle, SUM(amount) AS total, COUNT(*) AS n')->get();
        foreach ($rows as $r) {
            $months = Bi::monthsOf((string) $r->billingcycle);
            if ($months > 0) {
                $was[(int) $r->userid] = ['mrr' => ($was[(int) $r->userid]['mrr'] ?? 0) + (float) $r->total / $months, 'n' => ($was[(int) $r->userid]['n'] ?? 0) + (int) $r->n];
            }
        }
        if (!$was) {
            BiFindings::sync('winback_client', []);

            return;
        }

        $found = [];
        foreach (array_chunk(array_keys($was), 500) as $part) {
            $live = array_flip(array_map('intval', Capsule::table('tblhosting')->whereIn('userid', $part)->whereIn('domainstatus', self::LIVE)->distinct()->pluck('userid')->all()))
                + array_flip(array_map('intval', Capsule::table('tbldomains')->whereIn('userid', $part)->whereIn('status', ['Active', 'Pending'])->distinct()->pluck('userid')->all()));
            $clients = Capsule::table('tblclients')->whereIn('id', $part)->where('status', '<>', 'Closed')->pluck('currency', 'id')->all();
            $paid = Capsule::table('tblaccounts as a')->whereIn('a.userid', $part)->whereRaw('NOT ' . Bi::noteSql('a'))->groupBy('a.userid')
                ->selectRaw('a.userid, SUM((a.amountin - a.amountout) / CASE WHEN a.rate > 0 THEN a.rate ELSE 1 END) AS base, MAX(CASE WHEN a.amountin > 0 THEN a.date END) AS last')->get();
            $why = self::lastReasons($part);
            foreach ($paid as $p) {
                $id = (int) $p->userid;
                $last = substr((string) $p->last, 0, 10);
                if (isset($live[$id]) || !isset($clients[$id]) || (float) $p->base < $settings['winback_min'] || $last === '' || $last < $oldest || $last > $newest) {
                    continue;
                }
                $currency = (int) $clients[$id];
                $reasons = [
                    'Paid ' . Bi::money((float) $p->base * Bi::rateOn($currency, $today), $currency) . ' in all',
                    'Last payment on ' . BiReports::day($last),
                ];
                if (isset($why[$id])) {
                    $category = BiClientReports::category($why[$id]['id'], $why[$id]['text']);
                    $reasons[] = 'Reason for leaving: ' . BiClientReports::REASONS[$category];
                    if (trim($why[$id]['text']) !== '') {
                        $reasons[] = 'They wrote: "' . mb_substr(trim(preg_replace('/\s+/', ' ', $why[$id]['text'])), 0, 140) . '"';
                    }
                    if (in_array($category, ['price', 'support', 'downtime', 'performance', 'missing_feature'], true)) {
                        $reasons[] = 'Before you write: check that this is better now';
                    }
                }
                $found[] = [
                    'ukey' => 'winback:' . $id, 'client_id' => $id,
                    'subject' => $was[$id]['n'] . ($was[$id]['n'] === 1 ? ' service ended' : ' services ended'),
                    'amount' => round($was[$id]['mrr'], 2), 'currency_id' => $currency, 'per' => 'month', 'reasons' => $reasons,
                    'links' => [['label' => 'Open client', 'href' => 'clientssummary.php?userid=' . $id]],
                ];
            }
        }
        BiFindings::sync('winback_client', $found);
    }

    /** @return array<int, array{id:int,text:string}> client id => their newest cancellation request */
    private static function lastReasons(array $clientIds): array
    {
        $out = [];
        if (!self::has('tblcancelrequests')) {
            return $out;
        }
        $rows = Capsule::table('tblcancelrequests as q')->join('tblhosting as h', 'h.id', '=', 'q.relid')->whereIn('h.userid', $clientIds)->orderBy('q.id')
            ->get(['q.id', 'q.reason', 'h.userid']);
        foreach ($rows as $r) {
            $out[(int) $r->userid] = ['id' => (int) $r->id, 'text' => (string) $r->reason];
        }

        return $out;
    }

    // ── Upgrade chances ──────────────────────────────────────────────────────────────────────

    private static function upgrades(): void
    {
        $found = [];
        // A read cut at its limit may hide rows that still qualify: then nothing is cleared as fixed.
        $scope = null;
        if (self::has('tblhosting', 'disklimit') && self::has('tblhosting', 'bwlimit')) {
            $near = self::NEAR_LIMIT;
            $rows = Capsule::table('tblhosting as h')->join('tblclients as c', 'c.id', '=', 'h.userid')->leftJoin('tblproducts as p', 'p.id', '=', 'h.packageid')
                ->where('h.domainstatus', 'Active')
                ->whereRaw('((h.disklimit > 0 AND h.diskusage >= h.disklimit * ' . $near . ') OR (h.bwlimit > 0 AND h.bwusage >= h.bwlimit * ' . $near . '))')
                ->orderBy('h.amount', 'desc')->limit(1500)
                ->get(['h.id', 'h.userid', 'h.packageid', 'h.domain', 'h.amount', 'h.billingcycle', 'h.diskusage', 'h.disklimit', 'h.bwusage', 'h.bwlimit', 'c.currency', 'p.name']);
            $scope = count($rows) >= 1500 ? [] : null;
            $paths = self::upgradePaths();
            foreach ($rows as $s) {
                $reasons = [];
                if ((int) $s->disklimit > 0 && (int) $s->diskusage >= (int) $s->disklimit * $near) {
                    $reasons[] = 'Uses ' . self::megabytes((int) $s->diskusage) . ' of ' . self::megabytes((int) $s->disklimit) . ' disk space (' . round((int) $s->diskusage / (int) $s->disklimit * 100) . '%)';
                }
                if ((int) $s->bwlimit > 0 && (int) $s->bwusage >= (int) $s->bwlimit * $near) {
                    $reasons[] = 'Used ' . self::megabytes((int) $s->bwusage) . ' of ' . self::megabytes((int) $s->bwlimit) . ' traffic this month (' . round((int) $s->bwusage / (int) $s->bwlimit * 100) . '%)';
                }
                $months = Bi::monthsOf((string) $s->billingcycle);
                $gain = 0.0;
                $next = null;
                foreach ($paths[(int) $s->packageid] ?? [] as $candidate) {
                    $price = BiChecks::price($candidate['id'], (int) $s->currency, (string) $s->billingcycle);
                    if ($price > (float) $s->amount && ($next === null || $price < $next['price'])) {
                        $next = ['price' => $price, 'name' => $candidate['name']];
                    }
                }
                if ($next !== null && $months > 0) {
                    $gain = round(($next['price'] - (float) $s->amount) / $months, 2);
                    $reasons[] = 'Next plan: ' . $next['name'] . ' at ' . Bi::money($next['price'], (int) $s->currency) . ' ' . self::cycleWord((string) $s->billingcycle);
                }
                $found[] = [
                    'ukey' => 'up:h' . (int) $s->id, 'client_id' => (int) $s->userid,
                    'subject' => trim((string) ($s->name ?: 'Service') . ' ' . (trim((string) $s->domain) !== '' ? '(' . $s->domain . ')' : '')),
                    'amount' => $gain, 'currency_id' => (int) $s->currency, 'per' => $gain > 0 ? 'month' : '', 'reasons' => $reasons,
                    'links' => [['label' => 'Open service', 'href' => 'clientsservices.php?userid=' . (int) $s->userid . '&id=' . (int) $s->id]],
                ];
            }
        }
        BiFindings::sync('up_usage', $found, $scope);

        $found = [];
        $rows = Capsule::table('tbldomains as d')->where('d.status', 'Active')
            ->whereNotExists(function ($q) { $q->select(Capsule::raw('1'))->from('tblhosting as h')->whereRaw('h.userid = d.userid')->whereIn('h.domainstatus', self::LIVE); })
            ->groupBy('d.userid')->selectRaw('d.userid, COUNT(*) AS n, MAX(d.domain) AS domain')->orderBy('n', 'desc')->limit(600)->get();
        foreach ($rows as $r) {
            $n = (int) $r->n;
            $found[] = [
                'ukey' => 'updom:' . (int) $r->userid, 'client_id' => (int) $r->userid,
                'subject' => $n . ($n === 1 ? ' domain' : ' domains') . ', no hosting with you', 'per' => '',
                'reasons' => ['Keeps ' . $r->domain . ($n > 1 ? ' and ' . ($n - 1) . ' more' : '') . ' here', 'Has no hosting service in WHMCS'],
                'links' => [['label' => 'Open client', 'href' => 'clientssummary.php?userid=' . (int) $r->userid]],
            ];
        }
        BiFindings::sync('up_domain_only', $found, count($rows) >= 600 ? [] : null);
    }

    /** @return array<int, array<int, array{id:int,name:string}>> product id => the products WHMCS lets it upgrade to */
    private static function upgradePaths(): array
    {
        $out = [];
        if (!self::has('tblproduct_upgrade_products')) {
            return $out;
        }
        $rows = Capsule::table('tblproduct_upgrade_products as u')->join('tblproducts as p', 'p.id', '=', 'u.upgrade_product_id')->get(['u.product_id', 'p.id', 'p.name']);
        foreach ($rows as $r) {
            $out[(int) $r->product_id][] = ['id' => (int) $r->id, 'name' => (string) $r->name];
        }

        return $out;
    }

    // ── Shared ───────────────────────────────────────────────────────────────────────────────

    private static $has = [];

    /** A WHMCS table (and column) is there: versions differ, and a missing one only skips its sign. */
    public static function has(string $table, string $column = ''): bool
    {
        $key = $table . '.' . $column;
        if (!isset(self::$has[$key])) {
            try {
                $schema = Capsule::schema();
                self::$has[$key] = $column === '' ? $schema->hasTable($table) : $schema->hasColumn($table, $column);
            } catch (\Throwable $e) {
                self::$has[$key] = false;
            }
        }

        return self::$has[$key];
    }

    /** Whole days from one Y-m-d day to another (negative when $to is earlier). */
    public static function daysBetween(string $from, string $to): int
    {
        return (int) round((strtotime($to) - strtotime($from)) / 86400);
    }

    public static function cycleWord(string $cycle): string
    {
        $words = ['Monthly' => 'monthly', 'Quarterly' => 'every 3 months', 'Semi-Annually' => 'every 6 months', 'Annually' => 'yearly', 'Biennially' => 'every 2 years', 'Triennially' => 'every 3 years'];

        return $words[$cycle] ?? strtolower($cycle);
    }

    private static function megabytes(int $mb): string
    {
        return $mb >= 1024 ? number_format($mb / 1024, 1) . ' GB' : number_format($mb) . ' MB';
    }

    public static function reset(): void
    {
        self::$has = [];
    }
}
