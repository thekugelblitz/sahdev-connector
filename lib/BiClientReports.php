<?php

namespace SahdevCloud\Lib;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

use WHMCS\Database\Capsule;

/**
 * Business reports (6.10.26): "Renewal forecast" and "Why clients leave".
 *
 * Both only read WHMCS. The forecast multiplies what falls due by the share of past renewal invoices that were
 * paid. Leaving reasons are sorted by plain word rules first; when AI is on, BiAi sorts the ones the rules could
 * not place and the answer is kept, so each request is sent once.
 */
final class BiClientReports
{
    /** Reason for leaving => how the page names it. `no_request` is never an AI answer: the service ended with no request. */
    const REASONS = [
        'price' => 'Price', 'moved_host' => 'Moved to another host', 'no_longer_needed' => 'No longer needed', 'support' => 'Support',
        'downtime' => 'Downtime', 'performance' => 'Speed', 'missing_feature' => 'Missing feature', 'payment_trouble' => 'Payment trouble',
        'business_closed' => 'Business closed', 'other' => 'Other or not said', 'no_request' => 'Ended without a request',
    ];

    /** Words that place a reason, first match wins. */
    const WORDS = [
        'price' => ['expensive', 'price', 'pricing', 'cost', 'cheaper', 'afford', 'budget'],
        'moved_host' => ['moved to', 'moving to', 'migrat', 'another host', 'other host', 'another provider', 'other provider', 'switch'],
        'business_closed' => ['closing down', 'closed down', 'shut down', 'shutting', 'out of business', 'business closed', 'bankrupt'],
        'no_longer_needed' => ['no longer', 'not need', 'dont need', 'don\'t need', 'not required', 'not using', 'no use', 'project ended', 'project is over'],
        'downtime' => ['downtime', 'down time', 'outage', 'offline', 'was down', 'is down', 'uptime'],
        'performance' => ['slow', 'speed', 'performance', 'loading'],
        'support' => ['support', 'no response', 'no reply', 'nobody answered', 'rude'],
        'missing_feature' => ['feature', 'not supported', 'does not support', 'doesn\'t support', 'missing'],
        'payment_trouble' => ['payment', 'card', 'paypal', 'refund', 'charged'],
    ];

    const TYPES = ['Hosting' => 'Services', 'Addon' => 'Addons', 'Domain' => 'Domains'];

    // ── Renewal forecast ─────────────────────────────────────────────────────────────────────

    public static function renewals(array $view, array $params): array
    {
        $today = $view['today'];
        $day = function (int $n) use ($today) { return date('Y-m-d', strtotime($today . ' +' . $n . ' days')); };
        $windows = [[$today, $day(30)], [$day(31), $day(60)], [$day(61), $day(90)]];
        $labels = ['Next 30 days', '31 to 60 days', '61 to 90 days'];
        $rates = self::renewalRates();

        $due = [];
        foreach (array_keys(self::TYPES) as $type) {
            foreach ($windows as $i => $w) {
                $sum = 0.0;
                foreach (self::dueQuery($type, $w[0], $w[1])->groupBy('c.currency')->selectRaw('c.currency AS cur, SUM(' . self::amountColumn($type) . ') AS total')->get() as $r) {
                    $sum += (float) (Bi::conv($view, (float) $r->total, (int) $r->cur, $today) ?? 0);
                }
                $due[$type][$i] = $sum;
            }
        }
        $total = [0.0, 0.0, 0.0];
        $likely = [0.0, 0.0, 0.0];
        $known = true;
        foreach ($due as $type => $sums) {
            foreach ($sums as $i => $sum) {
                $total[$i] += $sum;
                $likely[$i] += $sum * ($rates[$type]['rate'] ?? 1);
            }
            $known = $known && ($rates[$type]['rate'] !== null || array_sum($sums) <= 0);
        }

        $riskIds = array_map('intval', Capsule::table(Bi::FINDINGS)->where('kind', 'risk_client')->where('state', 'open')->pluck('client_id')->all());
        $atRisk = 0.0;
        foreach (array_chunk($riskIds, 500) as $part) {
            foreach (array_keys(self::TYPES) as $type) {
                $rows = self::dueQuery($type, $today, $day(90))->whereIn('c.id', $part)->groupBy('c.currency')->selectRaw('c.currency AS cur, SUM(' . self::amountColumn($type) . ') AS total')->get();
                foreach ($rows as $r) {
                    $atRisk += (float) (Bi::conv($view, (float) $r->total, (int) $r->cur, $today) ?? 0);
                }
            }
        }

        $all = self::overallRate($rates);
        $tiles = [
            BiReports::tile('due30', 'Due in 30 days', Bi::viewCell($view, $total[0]), ['sub' => 'services, addons and domains that renew']),
            $known
                ? BiReports::tile('likely30', 'Likely to be paid', Bi::viewCell($view, $likely[0]), ['sub' => 'of that, going by past renewals'])
                : BiReports::tile('likely30', 'Likely to be paid', '', ['state' => 'collecting', 'sub' => 'too few past renewals to say yet']),
            $all === null
                ? BiReports::tile('rate', 'Usual renewal rate', '', ['state' => 'collecting', 'sub' => 'too few past renewals to say yet'])
                : BiReports::tile('rate', 'Usual renewal rate', BiReports::percent($all), ['sub' => 'of renewal invoices due in the last 6 months were paid']),
            BiReports::tile('risk90', 'Due from clients at risk', Bi::viewCell($view, $atRisk, $atRisk > 0 ? ['tone' => 'warn'] : []), ['sub' => 'in the next 90 days, from the at-risk list']),
        ];

        $round = function (array $values) { return array_map(function ($v) { return round($v, 2); }, $values); };
        $series = $known
            ? [['name' => 'Likely to be paid', 'values' => $round($likely)], ['name' => 'May not be paid', 'values' => $round([$total[0] - $likely[0], $total[1] - $likely[1], $total[2] - $likely[2]])]]
            : [['name' => 'Due', 'values' => $round($total)]];
        $rows = [];
        foreach (self::TYPES as $type => $label) {
            $rate = $rates[$type]['rate'];
            $rows[] = [
                'type' => $label,
                'd30' => Bi::viewCell($view, $due[$type][0]), 'd60' => Bi::viewCell($view, $due[$type][1]), 'd90' => Bi::viewCell($view, $due[$type][2]),
                'rate' => $rate === null ? ['d' => 'Too few to say', 'v' => 0, 'tone' => 'muted'] : BiReports::percent($rate * 100),
                'seen' => ['d' => number_format($rates[$type]['seen']), 'v' => $rates[$type]['seen']],
            ];
        }

        return [
            'tiles' => $tiles,
            'sections' => [
                BiReports::chart('forecast', 'What falls due, and what is likely to be paid', ['type' => 'bars', 'unit' => Bi::unit($view), 'x' => $labels, 'series' => $series],
                    ['width' => 'full', 'note' => 'Each bar is what renews in that window at today\'s prices.']),
                BiReports::table('by_type', 'By kind of item', [['type', 'Kind', 'text'], ['d30', $labels[0], 'money'], ['d60', $labels[1], 'money'], ['d90', $labels[2], 'money'],
                    ['rate', 'Usual renewal rate', 'percent'], ['seen', 'Past renewals counted', 'number']], $rows),
                BiReports::text('how', 'How this is counted', [
                    'Due: every active service, addon and domain with a next due date in the window, at the amount WHMCS will invoice.',
                    'Usual renewal rate: of the renewal invoice lines that fell due between 6 months and 2 weeks ago, the share that was paid. First invoices of new orders are left out.',
                    'Likely to be paid is the amount due times that rate. It is an estimate from your own past, not a promise.',
                    'The yearly renewals worth a personal look are listed one by one under "Clients to act on".',
                ]),
            ],
        ];
    }

    private static function amountColumn(string $type): string
    {
        return $type === 'Hosting' ? 's.amount' : ($type === 'Addon' ? 's.recurring' : 's.recurringamount');
    }

    /** Active items of one kind with a next due date in the window, joined to their client as c. */
    private static function dueQuery(string $type, string $from, string $to)
    {
        if ($type === 'Hosting') {
            $query = Capsule::table('tblhosting as s')->join('tblclients as c', 'c.id', '=', 's.userid')->where('s.domainstatus', 'Active')->where('s.amount', '>', 0)
                ->whereNotIn('s.billingcycle', ['Free Account', 'One Time']);
        } elseif ($type === 'Addon') {
            $query = Capsule::table('tblhostingaddons as s')->join('tblhosting as hs', 'hs.id', '=', 's.hostingid')->join('tblclients as c', 'c.id', '=', 'hs.userid')
                ->where('s.status', 'Active')->where('s.recurring', '>', 0)->whereNotIn('s.billingcycle', ['Free Account', 'One Time']);
        } else {
            $query = Capsule::table('tbldomains as s')->join('tblclients as c', 'c.id', '=', 's.userid')->where('s.status', 'Active')->where('s.recurringamount', '>', 0)
                ->where('s.donotrenew', 0);
        }

        return $query->whereBetween('s.nextduedate', [$from, $to]);
    }

    /**
     * Of the renewal invoice lines due between 180 and 14 days ago, the share that was paid, per kind of item.
     * Counted in lines, not money, so currencies do not mix. Under 20 lines there is no rate (null).
     *
     * @return array<string, array{rate:?float,seen:int}>
     */
    public static function renewalRates(): array
    {
        return Bi::cached('renewal_rates', 21600, function () {
            $from = date('Y-m-d', time() - 180 * 86400);
            $to = date('Y-m-d', time() - 14 * 86400);
            $first = ['Hosting' => ['tblhosting', 'regdate'], 'Addon' => ['tblhostingaddons', 'regdate'], 'Domain' => ['tbldomains', 'registrationdate']];
            $out = [];
            foreach ($first as $type => $source) {
                $paid = 0;
                $seen = 0;
                try {
                    $query = Capsule::table('tblinvoiceitems as l')->join('tblinvoices as i', 'i.id', '=', 'l.invoiceid')->where('l.type', $type)
                        ->whereBetween('i.duedate', [$from, $to])->whereIn('i.status', ['Paid', 'Unpaid', 'Cancelled', 'Collections']);
                    if (BiClients::has($source[0], $source[1])) {
                        // The first invoice of an order is not a renewal: it is dated the day the item was added.
                        $query->join($source[0] . ' as s', 's.id', '=', 'l.relid')->whereRaw('i.date > s.' . $source[1]);
                    }
                    foreach ($query->groupBy('i.status')->selectRaw('i.status, COUNT(*) AS n')->get() as $r) {
                        $seen += (int) $r->n;
                        $paid += $r->status === 'Paid' ? (int) $r->n : 0;
                    }
                } catch (\Throwable $e) {
                    $seen = 0;
                }
                $out[$type] = ['rate' => $seen >= 20 ? round($paid / $seen, 4) : null, 'seen' => $seen];
            }

            return $out;
        });
    }

    private static function overallRate(array $rates): ?float
    {
        $seen = 0;
        $paid = 0.0;
        foreach ($rates as $r) {
            if ($r['rate'] !== null) {
                $seen += $r['seen'];
                $paid += $r['rate'] * $r['seen'];
            }
        }

        return $seen > 0 ? $paid / $seen * 100 : null;
    }

    // ── Why clients leave ────────────────────────────────────────────────────────────────────

    public static function leaving(array $view, array $params): array
    {
        $today = $view['today'];
        $from = date('Y-m-d', strtotime($today . ' -' . $view['period'] . ' days'));
        $sum = [];
        $bump = function (string $category, float $value) use (&$sum) {
            $sum[$category] = ['n' => ($sum[$category]['n'] ?? 0) + 1, 'value' => ($sum[$category]['value'] ?? 0) + $value];
        };
        $rows = [];
        $saveable = 0;
        $asked = 0;
        if (BiClients::has('tblcancelrequests')) {
            $list = Capsule::table('tblcancelrequests as q')->join('tblhosting as h', 'h.id', '=', 'q.relid')->join('tblclients as c', 'c.id', '=', 'h.userid')
                ->where('q.date', '>=', $from)->orderBy('q.id', 'desc')->limit(2000)
                ->get(['q.id', 'q.date', 'q.reason', 'h.id as service_id', 'h.userid', 'h.amount', 'h.billingcycle', 'h.domainstatus', 'c.currency'])->all();
            $names = BiReports::clientNames(array_map(function ($r) { return (int) $r->userid; }, array_slice($list, 0, 50)));
            $items = BiReports::itemCells(array_map(function ($r) { return ['h', (int) $r->service_id]; }, array_slice($list, 0, 50)));
            foreach ($list as $i => $r) {
                $months = Bi::monthsOf((string) $r->billingcycle);
                $value = Bi::conv($view, $months > 0 ? (float) $r->amount / $months : 0.0, (int) $r->currency, substr((string) $r->date, 0, 10));
                if ($value === null) {
                    continue; // another currency than the one this view shows
                }
                $category = self::category((int) $r->id, (string) $r->reason);
                $bump($category, $value);
                $asked++;
                $active = in_array($r->domainstatus, ['Active', 'Suspended'], true);
                $saveable += $active ? 1 : 0;
                if ($i < 50) {
                    $rows[] = [
                        'date' => BiReports::day((string) $r->date),
                        'client' => BiReports::clientCell((int) $r->userid, $names),
                        'item' => $items['h:' . (int) $r->service_id] ?? ['d' => 'Service #' . (int) $r->service_id],
                        'reason' => self::REASONS[$category],
                        'words' => mb_substr(trim(preg_replace('/\s+/', ' ', (string) $r->reason)), 0, 160),
                        'value' => Bi::viewCell($view, $value),
                        'now' => $active ? ['d' => 'Still active', 'tone' => 'warn'] : ['d' => (string) $r->domainstatus, 'tone' => 'muted'],
                    ];
                }
            }
        }

        // Services that ended in the period with no request: mostly unpaid ones WHMCS or staff terminated.
        if (BiClients::has('tblhosting', 'termination_date')) {
            $gone = Capsule::table('tblhosting as h')->join('tblclients as c', 'c.id', '=', 'h.userid')->whereIn('h.domainstatus', ['Cancelled', 'Terminated'])
                ->whereBetween('h.termination_date', [$from, $today])->where('h.amount', '>', 0);
            if (BiClients::has('tblcancelrequests')) {
                $gone->whereNotExists(function ($q) { $q->select(Capsule::raw('1'))->from('tblcancelrequests as q')->whereRaw('q.relid = h.id'); });
            }
            foreach ($gone->groupBy('c.currency', 'h.billingcycle')->selectRaw('c.currency AS cur, h.billingcycle, SUM(h.amount) AS total, COUNT(*) AS n')->get() as $r) {
                $months = Bi::monthsOf((string) $r->billingcycle);
                $value = Bi::conv($view, $months > 0 ? (float) $r->total / $months : 0.0, (int) $r->cur, $today);
                if ($value !== null) {
                    $sum['no_request'] = ['n' => ($sum['no_request']['n'] ?? 0) + (int) $r->n, 'value' => ($sum['no_request']['value'] ?? 0) + $value];
                }
            }
        }

        uasort($sum, function ($a, $b) { return $b['value'] <=> $a['value']; });
        $lost = array_sum(array_map(function ($s) { return $s['value']; }, $sum));
        $ended = array_sum(array_map(function ($s) { return $s['n']; }, $sum));
        $top = $sum ? self::REASONS[array_keys($sum)[0]] : '';
        $byReason = [];
        foreach ($sum as $category => $s) {
            $byReason[] = ['reason' => self::REASONS[$category], 'n' => ['d' => number_format($s['n']), 'v' => $s['n']], 'value' => Bi::viewCell($view, $s['value']),
                'share' => BiReports::percent($lost > 0 ? $s['value'] / $lost * 100 : 0)];
        }
        $words = $view['period'] === 365 ? '12 months' : $view['period'] . ' days';
        $pending = BiAi::enabled() ? count(self::unsorted(1)) > 0 : false;

        return [
            'notices' => $pending ? [['tone' => 'info', 'text' => 'Some reasons are still being sorted. They move out of "Other or not said" over the next hours.']] : [],
            'tiles' => [
                BiReports::tile('ended', 'Services leaving', ['d' => number_format($ended), 'v' => $ended], ['sub' => 'asked to cancel or ended in ' . $words]),
                BiReports::tile('lost', 'Monthly value leaving', Bi::viewCell($view, $lost, $lost > 0 ? ['tone' => 'bad'] : []), ['sub' => 'what these services paid a month']),
                BiReports::tile('top', 'Top reason', $top !== '' ? $top : ['d' => 'None', 'tone' => 'muted'], ['sub' => 'by monthly value']),
                BiReports::tile('saveable', 'Can still be saved', ['d' => number_format($saveable), 'v' => $saveable] + ($saveable > 0 ? ['tone' => 'warn'] : []),
                    ['sub' => 'asked to cancel, and the service is still active']),
            ],
            'sections' => [
                BiReports::chart('by_reason', 'Monthly value leaving, by reason', ['type' => 'bars', 'unit' => Bi::unit($view),
                    'x' => array_map(function ($r) { return $r['reason']; }, $byReason),
                    'series' => [['name' => 'Monthly value', 'values' => array_map(function ($r) { return round($r['value']['v'], 2); }, $byReason)]]], ['width' => 'full']),
                BiReports::table('reasons', 'Reasons', [['reason', 'Reason', 'text'], ['n', 'Services', 'number'], ['value', 'Monthly value', 'money'], ['share', 'Share', 'percent']],
                    $byReason, ['empty' => 'Nobody asked to cancel in ' . $words . '.']),
                BiReports::table('requests', 'Latest cancellation requests', [['date', 'Date', 'date'], ['client', 'Client', 'text'], ['item', 'Service', 'text'],
                    ['reason', 'Reason', 'text'], ['words', 'In their words', 'text'], ['value', 'Monthly value', 'money'], ['now', 'Now', 'text']],
                    $rows, ['empty' => 'No cancellation requests in ' . $words . '.']),
                BiReports::text('how', 'How this is counted', [
                    'Every cancellation request of the period, with what its service paid a month.',
                    '"Ended without a request" are services cancelled or terminated with no request, mostly after non-payment.',
                    BiAi::enabled()
                        ? 'Reasons are sorted by plain word rules first. The ones the rules cannot place are sorted by AI, once each; client names and domains are removed first unless you allowed them in Settings.'
                        : 'Reasons are sorted by plain word rules. Turn on AI in Settings to sort the ones the rules cannot place.',
                ]),
            ],
        ];
    }

    // ── Reasons ──────────────────────────────────────────────────────────────────────────────

    /** The category of one cancellation request: the kept AI answer when there is one, else the word rules. */
    public static function category(int $requestId, string $text): string
    {
        $kept = self::kept();
        if (isset($kept[$requestId]) && isset(self::REASONS[$kept[$requestId]])) {
            return $kept[$requestId];
        }

        return self::byWords($text);
    }

    public static function byWords(string $text): string
    {
        $text = function_exists('mb_strtolower') ? mb_strtolower($text) : strtolower($text);
        foreach (self::WORDS as $category => $words) {
            foreach ($words as $word) {
                if (strpos($text, $word) !== false) {
                    return $category;
                }
            }
        }

        return 'other';
    }

    private static $kept = null;

    /** @return array<int, string> request id => category, as AI sorted it */
    private static function kept(): array
    {
        if (self::$kept === null) {
            self::$kept = (array) Bi::get('leave_reasons', []);
        }

        return self::$kept;
    }

    /**
     * Requests of the last year the word rules could not place and AI has not seen yet, newest first.
     *
     * @return array<int, array{id:int,text:string,client_id:int,domain:string}>
     */
    public static function unsorted(int $limit): array
    {
        if (!BiClients::has('tblcancelrequests')) {
            return [];
        }
        $kept = self::kept();
        $out = [];
        $rows = Capsule::table('tblcancelrequests as q')->join('tblhosting as h', 'h.id', '=', 'q.relid')->where('q.date', '>=', date('Y-m-d', time() - 365 * 86400))
            ->orderBy('q.id', 'desc')->limit(1000)->get(['q.id', 'q.reason', 'h.userid', 'h.domain']);
        foreach ($rows as $r) {
            $text = trim((string) $r->reason);
            if (isset($kept[(int) $r->id]) || mb_strlen($text) < 8 || self::byWords($text) !== 'other') {
                continue;
            }
            $out[] = ['id' => (int) $r->id, 'text' => $text, 'client_id' => (int) $r->userid, 'domain' => (string) $r->domain];
            if (count($out) >= $limit) {
                break;
            }
        }

        return $out;
    }

    /** Keeps AI's answers (request id => category). Answers older than the newest 5,000 are dropped. */
    public static function keep(array $answers): void
    {
        $kept = self::kept();
        foreach ($answers as $id => $category) {
            $kept[(int) $id] = isset(self::REASONS[$category]) && $category !== 'no_request' ? (string) $category : 'other';
        }
        krsort($kept);
        self::$kept = array_slice($kept, 0, 5000, true);
        Bi::set('leave_reasons', self::$kept);
    }

    public static function reset(): void
    {
        self::$kept = null;
    }
}
