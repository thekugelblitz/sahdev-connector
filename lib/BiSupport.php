<?php

namespace SahdevCloud\Lib;

use WHMCS\Database\Capsule;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

/**
 * Two views of the "Support and Sahdev" tab for the paid add-on (6.10.30).
 *
 * quality(): how fast and how well the team answers, for the team as a whole and per department. No figure is
 * broken down per staff member: this page is about the service clients get, not about ranking people.
 * value(): what Sahdev saved (staff time, money found) next to what its AI cost on Sahdev Cloud.
 *
 * WHMCS tables are read only, with one grouped query per figure and a bounded number of rows.
 */
final class BiSupport
{
    /** Tickets read for the wait times: the newest this many of the period and the period before it. */
    const ROWS = 20000;
    /** Wait times look at most this far back, whatever period the page shows. */
    const MAX_DAYS = 90;
    /** Open tickets read for the backlog. */
    const OPEN_ROWS = 5000;

    // ── Support quality ──────────────────────────────────────────────────────────────────────────────

    public static function quality(array $view): array
    {
        $days = min(self::MAX_DAYS, (int) $view['period']);
        $now = strtotime($view['today'] . ' 23:59:59');
        $from = $now - $days * 86400;
        $before = $from - $days * 86400;
        $notices = [];
        if ((int) $view['period'] > self::MAX_DAYS) {
            $notices[] = ['tone' => 'info', 'text' => 'Wait times are worked out for the last ' . self::MAX_DAYS . ' days at most.'];
        }

        $schema = Capsule::schema();
        $merged = $schema->hasColumn('tbltickets', 'merged_ticket_id');
        $hasDept = $schema->hasColumn('tbltickets', 'did');
        $query = Capsule::table('tbltickets as t')
            ->leftJoin('tblticketreplies as r', function ($j) { $j->on('r.tid', '=', 't.id')->where('r.admin', '<>', ''); })
            ->where('t.date', '>=', date('Y-m-d H:i:s', $before))->where('t.date', '<=', date('Y-m-d H:i:s', $now))->where('t.admin', '');
        if ($merged) {
            $query->where('t.merged_ticket_id', 0);
        }
        $group = ['t.id', 't.date', 't.status', 't.lastreply'];
        $select = 't.id, t.date AS opened, t.status, t.lastreply, MIN(r.date) AS first_reply, COUNT(r.id) AS replies';
        if ($hasDept) {
            $group[] = 't.did';
            $select .= ', t.did';
        }
        $rows = $query->groupBy($group)->selectRaw($select)->orderBy('t.id', 'desc')->limit(self::ROWS)->get();
        if (count($rows) >= self::ROWS) {
            $notices[] = ['tone' => 'info', 'text' => 'Only the newest ' . number_format(self::ROWS) . ' tickets were read.'];
        }

        $waits = [];      // hours to the first staff reply, this period
        $waitsBefore = [];
        $closes = [];     // hours from open to the last reply, closed tickets of this period
        $new = 0;
        $newBefore = 0;
        $unanswered = 0;  // opened in this period, still open, no staff reply yet
        $closed = 0;
        $oneReply = 0;
        $byDept = [];
        $byHour = array_fill(0, 24, 0);
        $weeks = [];
        foreach ($rows as $r) {
            $opened = strtotime((string) $r->opened);
            $first = $r->first_reply ? strtotime((string) $r->first_reply) : 0;
            $wait = $first >= $opened && $first > 0 ? ($first - $opened) / 3600 : null;
            if ($opened < $from) {
                $newBefore++;
                if ($wait !== null) {
                    $waitsBefore[] = $wait;
                }
                continue;
            }
            $new++;
            $dept = $hasDept ? (int) $r->did : 0;
            if (!isset($byDept[$dept])) {
                $byDept[$dept] = ['new' => 0, 'waits' => [], 'unanswered' => 0];
            }
            $byDept[$dept]['new']++;
            $byHour[(int) date('G', $opened)]++;
            $week = date('Y-m-d', strtotime('monday this week', $opened));
            if (!isset($weeks[$week])) {
                $weeks[$week] = ['new' => 0, 'waits' => []];
            }
            $weeks[$week]['new']++;
            $isClosed = (string) $r->status === 'Closed';
            if ($wait !== null) {
                $waits[] = $wait;
                $byDept[$dept]['waits'][] = $wait;
                $weeks[$week]['waits'][] = $wait;
            } elseif (!$isClosed) {
                $unanswered++;
                $byDept[$dept]['unanswered']++;
            }
            if ($isClosed && (int) $r->replies > 0) {
                $closed++;
                if ((int) $r->replies === 1) {
                    $oneReply++;
                }
                $last = strtotime((string) $r->lastreply);
                if ($last >= $opened) {
                    $closes[] = ($last - $opened) / 3600;
                }
            }
        }

        $median = self::percentile($waits, 50);
        $medianBefore = self::percentile($waitsBefore, 50);
        $slow = self::percentile($waits, 90);
        $since = 'vs the ' . $days . ' days before';
        $tiles = [
            BiReports::tile('new', 'New tickets', ['d' => number_format($new), 'v' => $new], [
                'sub' => 'opened by clients in ' . $days . ' days',
                // More tickets is neither good nor bad by itself.
                'delta' => self::neutral(BiReports::delta($new, $newBefore, true, $since)),
            ]),
            BiReports::tile('first_reply', 'First reply', ['d' => $waits ? self::hours($median) : '—', 'v' => round($median, 2)], [
                'sub' => $waits ? 'half of all tickets get a reply within this time' : 'no answered tickets in this period',
                'delta' => $waits && $waitsBefore ? BiReports::delta($median, $medianBefore, false, $since) : null,
            ]),
            BiReports::tile('first_reply_slow', 'Slowest tenth', ['d' => $waits ? self::hours($slow) : '—', 'v' => round($slow, 2), 'tone' => $slow > 24 ? 'warn' : null], [
                'sub' => 'one ticket in ten waits longer than this for its first reply',
            ]),
            BiReports::tile('unanswered', 'No reply yet', ['d' => number_format($unanswered), 'v' => $unanswered, 'tone' => $unanswered > 0 ? 'warn' : 'good'], [
                'sub' => 'opened in this period, still open, no staff reply',
            ]),
            BiReports::tile('one_reply', 'Solved with one reply', BiReports::percent($closed > 0 ? $oneReply / $closed * 100 : 0), [
                'sub' => $closed > 0 ? number_format($oneReply) . ' of ' . number_format($closed) . ' closed tickets' : 'no closed tickets in this period',
            ]),
            BiReports::tile('to_close', 'Open to last reply', ['d' => $closes ? self::hours(self::percentile($closes, 50)) : '—', 'v' => round(self::percentile($closes, 50), 2)], [
                'sub' => 'half of the closed tickets were finished within this time',
            ]),
        ];
        foreach ($tiles as $i => $tile) {
            if (is_array($tile['value']) && array_key_exists('tone', $tile['value']) && $tile['value']['tone'] === null) {
                unset($tiles[$i]['value']['tone']);
            }
        }
        $rating = self::rating($from, $now);
        if ($rating !== null) {
            $tiles[] = BiReports::tile('rating', 'Client rating', ['d' => $rating['count'] > 0 ? number_format($rating['average'], 1) . ' of 5' : '—', 'v' => $rating['average']], [
                'sub' => $rating['count'] > 0
                    ? number_format($rating['count']) . ' rated replies, ' . number_format($rating['low']) . ' with 1 or 2 stars'
                    : 'no reply was rated in this period',
            ]);
        }

        $sections = [];
        ksort($weeks);
        if (count($weeks) > 1) {
            $x = array_keys($weeks);
            $unit = ['prefix' => '', 'suffix' => '', 'decimals' => 0];
            $sections[] = BiReports::chart('per_week', 'New tickets per week', ['type' => 'bars', 'unit' => $unit, 'x' => $x,
                'series' => [['name' => 'New tickets', 'values' => array_values(array_map(function ($w) { return $w['new']; }, $weeks))]]],
                ['note' => 'Each bar is a week, named by its Monday. The newest week may still be filling.']);
            $medians = array_values(array_map(function ($w) { return $w['waits'] ? self::percentile($w['waits'], 50) : null; }, $weeks));
            // A team that answers within the hour gets the line in minutes: in hours it would sit on zero.
            $inMinutes = max(array_merge([0.0], array_filter($medians))) < 1;
            $sections[] = BiReports::chart('wait_per_week', 'First reply per week', ['type' => 'line',
                'unit' => ['prefix' => '', 'suffix' => $inMinutes ? ' min' : ' h', 'decimals' => $inMinutes ? 0 : 1], 'x' => $x,
                'series' => [['name' => 'Half answered within (' . ($inMinutes ? 'minutes' : 'hours') . ')', 'values' => array_map(function ($m) use ($inMinutes) {
                    return $m === null ? null : ($inMinutes ? (float) round($m * 60) : round($m, 1));
                }, $medians)]]], ['note' => ($inMinutes ? 'Minutes' : 'Hours') . ' until the first staff reply, for the tickets opened in that week.']);
        }
        $hours = [];
        for ($h = 0; $h < 24; $h++) {
            $hours[] = sprintf('%02d:00', $h);
        }
        $sections[] = BiReports::chart('by_hour', 'When tickets arrive', ['type' => 'bars', 'unit' => ['prefix' => '', 'suffix' => '', 'decimals' => 0], 'x' => $hours,
            'series' => [['name' => 'New tickets', 'values' => $byHour]]], ['note' => 'By the hour a ticket was opened, in your WHMCS server\'s time. Use it to plan who is on when.']);
        $sections[] = self::backlog($merged, $now);
        if ($hasDept && $byDept) {
            $sections[] = self::departments($byDept);
        }
        $sections[] = BiReports::text('how', 'How this is counted', [
            'Only tickets a client opened are counted, not tickets staff opened for a client' . ($merged ? ', and not tickets merged into another one' : '') . '.',
            'First reply: the time from the ticket to the first staff reply, around the clock. Office hours are not taken out, because the client waits at night too.',
            'These figures are for the team. Nothing on this page is split per staff member.',
        ]);

        return ['notices' => $notices, 'tiles' => $tiles, 'sections' => $sections];
    }

    /** Open tickets by how long they have been open. */
    private static function backlog(bool $merged, int $now): array
    {
        $query = Capsule::table('tbltickets')->where('status', '<>', 'Closed');
        if ($merged) {
            $query->where('merged_ticket_id', 0);
        }
        $ages = [0, 0, 0, 0];
        $count = 0;
        foreach ($query->orderBy('id', 'desc')->limit(self::OPEN_ROWS)->pluck('date') as $date) {
            $age = ($now - strtotime((string) $date)) / 86400;
            $ages[$age < 1 ? 0 : ($age < 3 ? 1 : ($age < 7 ? 2 : 3))]++;
            $count++;
        }

        return BiReports::chart('open_age', 'Open tickets by age', ['type' => 'bars', 'unit' => ['prefix' => '', 'suffix' => '', 'decimals' => 0],
            'x' => ['Under 1 day', '1 to 3 days', '3 to 7 days', 'Over 7 days'], 'series' => [['name' => 'Open tickets', 'values' => $ages]]],
            ['note' => number_format($count) . ' tickets are not closed right now' . ($count >= self::OPEN_ROWS ? ' (the newest ' . number_format(self::OPEN_ROWS) . ' are counted)' : '') . ', by the day they were opened.']);
    }

    private static function departments(array $byDept): array
    {
        $names = [];
        try {
            $names = Capsule::table('tblticketdepartments')->whereIn('id', array_keys($byDept))->pluck('name', 'id')->all();
        } catch (\Throwable $e) {
            // Departments are named by number then.
        }
        $rows = [];
        foreach ($byDept as $id => $d) {
            $slow = self::percentile($d['waits'], 90);
            $rows[] = [
                // WHMCS keeps the name HTML-escaped ("Sales &amp; Billing").
                'dept' => html_entity_decode((string) ($names[$id] ?? 'Department ' . $id), ENT_QUOTES, 'UTF-8'),
                'new' => $d['new'],
                'median' => $d['waits'] ? ['d' => self::hours(self::percentile($d['waits'], 50)), 'v' => round(self::percentile($d['waits'], 50), 2)] : ['d' => '—', 'v' => 0],
                'slow' => $d['waits'] ? ['d' => self::hours($slow), 'v' => round($slow, 2)] + ($slow > 24 ? ['tone' => 'warn'] : []) : ['d' => '—', 'v' => 0],
                'unanswered' => ['d' => number_format($d['unanswered']), 'v' => $d['unanswered']] + ($d['unanswered'] > 0 ? ['tone' => 'warn'] : []),
            ];
        }
        usort($rows, function ($a, $b) { return $b['new'] <=> $a['new']; });

        return BiReports::table('departments', 'By department', [['dept', 'Department', 'text'], ['new', 'New tickets', 'number'], ['median', 'First reply', 'number'],
            ['slow', 'Slowest tenth', 'number'], ['unanswered', 'No reply yet', 'number']], $rows);
    }

    /** Stars clients gave to staff replies, or null when this WHMCS keeps no ratings. */
    private static function rating(int $from, int $to): ?array
    {
        try {
            if (!Capsule::schema()->hasColumn('tblticketreplies', 'rating')) {
                return null;
            }
            $row = Capsule::table('tblticketreplies')->where('admin', '<>', '')->where('rating', '>', 0)
                ->where('date', '>=', date('Y-m-d H:i:s', $from))->where('date', '<=', date('Y-m-d H:i:s', $to))
                ->selectRaw('COUNT(*) AS n, AVG(rating) AS average, SUM(CASE WHEN rating <= 2 THEN 1 ELSE 0 END) AS low')->first();

            return ['count' => (int) ($row->n ?? 0), 'average' => round((float) ($row->average ?? 0), 2), 'low' => (int) ($row->low ?? 0)];
        } catch (\Throwable $e) {
            return null;
        }
    }

    // ── Sahdev's value ────────────────────────────────────────────────────────────────────────────────

    public static function value(array $view): array
    {
        $settings = Bi::settings();
        $base = Bi::baseId();
        $hourCost = (float) $settings['staff_hour_cost'];
        $months = [];
        for ($i = 5; $i >= 0; $i--) {
            $months[] = date('Y-m', strtotime(date('Y-m-01', strtotime($view['today'])) . ' -' . $i . ' months'));
        }
        $saved = [];
        foreach ($months as $month) {
            $saved[$month] = StaffStats::timeSaved($month);
        }
        $usage = self::usage();
        $charged = [];
        foreach ((array) ($usage['months'] ?? []) as $m) {
            $charged[(string) ($m['month'] ?? '')] = ['charged' => (float) ($m['charged'] ?? 0), 'calls' => (int) ($m['calls'] ?? 0)];
        }
        $this_ = end($months);
        $hours = (float) $saved[$this_]['hours'];
        $c = $saved[$this_]['counts'];
        $usd = function (float $v): string { return '$' . number_format($v, 2) . ' USD'; };

        $tiles = [BiReports::tile('time_saved', 'Staff time saved this month', ['d' => number_format($hours, 1) . ' hrs', 'v' => $hours], [
            'sub' => (int) $c['autopilot_reply'] . ' Autopilot replies, ' . (int) $c['autopilot_draft'] . ' drafts, ' . (int) $c['check_run'] . ' checks, ' . (int) $c['fix_applied'] . ' fixes',
        ])];
        $tiles[] = $hourCost > 0
            ? BiReports::tile('time_worth', 'Worth', Bi::cell($hours * $hourCost, $base, ['tone' => 'good']), ['sub' => 'at ' . Bi::money($hourCost, $base) . ' for an hour of support'])
            : BiReports::tile('time_worth', 'Worth', ['d' => '—', 'v' => 0], ['sub' => 'Set what an hour of support costs in Settings to see this as money']);
        if ($usage) {
            $now = $charged[$this_] ?? ['charged' => 0.0, 'calls' => 0];
            $tiles[] = BiReports::tile('ai_charged', 'AI charged this month', ['d' => $usd($now['charged']), 'v' => round($now['charged'], 4)], [
                'sub' => number_format($now['calls']) . ' AI calls on Sahdev Cloud',
            ]);
            // Compared only when this WHMCS has US dollars as a currency, so the rate is the owner's own.
            $usdId = 0;
            foreach (Bi::currencies() as $cur) {
                if (strtoupper((string) $cur['code']) === 'USD') {
                    $usdId = (int) $cur['id'];
                }
            }
            if ($hourCost > 0 && $usdId > 0 && $now['charged'] > 0) {
                $worthUsd = $hours * $hourCost * Bi::rateOn($usdId, $view['today']);
                $tiles[] = BiReports::tile('ratio', 'Saved for each $1 of AI', ['d' => '$' . number_format($worthUsd / $now['charged'], 2), 'v' => round($worthUsd / $now['charged'], 2),
                    'tone' => $worthUsd >= $now['charged'] ? 'good' : 'warn'], ['sub' => 'staff time saved this month, at today\'s rate, against what the AI was charged']);
            }
        }
        $fixed = BiFindings::summary($base)['fixed'];
        $tiles[] = BiReports::tile('found', 'Money found and fixed', $fixed['monthly'], [
            'sub' => $fixed['count'] . ' items from "Money to act on" fixed in ' . $fixed['days'] . ' days' . ((float) $fixed['once']['v'] > 0 ? ', plus ' . $fixed['once']['d'] . ' one time' : '') . '; this amount is per month',
        ]);

        $sections = [BiReports::chart('hours', 'Staff time saved per month', ['type' => 'bars', 'unit' => ['prefix' => '', 'suffix' => ' h', 'decimals' => 1], 'x' => $months,
            'series' => [['name' => 'Hours saved', 'values' => array_map(function ($m) use ($saved) { return (float) $saved[$m]['hours']; }, $months)]]])];
        if ($usage) {
            $sections[] = BiReports::chart('ai', 'AI charged per month', ['type' => 'bars', 'unit' => ['prefix' => '$', 'suffix' => '', 'decimals' => 2], 'x' => $months,
                'series' => [['name' => 'Charged (USD)', 'values' => array_map(function ($m) use ($charged) { return round($charged[$m]['charged'] ?? 0, 2); }, $months)]]],
                ['note' => 'What left your Sahdev Cloud credits for AI, in US dollars. Calls on your own AI key are counted but cost nothing here.']);
        }
        $rows = [];
        foreach (array_reverse($months) as $m) {
            $k = $saved[$m]['counts'];
            $row = ['month' => $m, 'replies' => (int) $k['autopilot_reply'], 'drafts' => (int) $k['autopilot_draft'], 'checks' => (int) $k['check_run'], 'fixes' => (int) $k['fix_applied'],
                'hours' => ['d' => number_format((float) $saved[$m]['hours'], 1), 'v' => (float) $saved[$m]['hours']],
                'worth' => $hourCost > 0 ? Bi::cell((float) $saved[$m]['hours'] * $hourCost, $base) : ['d' => '—', 'v' => 0]];
            if ($usage) {
                $row['charged'] = ['d' => $usd($charged[$m]['charged'] ?? 0), 'v' => round($charged[$m]['charged'] ?? 0, 4)];
                $row['calls'] = (int) ($charged[$m]['calls'] ?? 0);
            }
            $rows[] = $row;
        }
        $columns = [['month', 'Month', 'date'], ['replies', 'Autopilot replies', 'number'], ['drafts', 'Drafts', 'number'], ['checks', 'Checks', 'number'], ['fixes', 'Fixes', 'number'],
            ['hours', 'Hours saved', 'number'], ['worth', 'Worth', 'money']];
        if ($usage) {
            $columns[] = ['charged', 'AI charged', 'money'];
            $columns[] = ['calls', 'AI calls', 'number'];
        }
        $sections[] = BiReports::table('months', 'Month by month', $columns, $rows);
        $minutes = StaffStats::SAVED_MINUTES;
        $sections[] = BiReports::text('how', 'How this is counted', [
            'Time saved is a careful estimate: ' . $minutes['autopilot_reply'] . ' minutes for a reply Autopilot wrote and sent, ' . $minutes['autopilot_draft'] . ' for a draft staff checked, '
                . $minutes['check_run'] . ' for a check gathered for a ticket, ' . $minutes['fix_applied'] . ' for a hosting fix done with undo.',
            $usage
                ? 'AI charged comes from Sahdev Cloud and is refreshed every 6 hours. Your plan and add-on fees are not in it: see Billing in the portal.'
                : 'What the AI was charged could not be read from Sahdev Cloud just now. It appears here when the connection answers.',
            'Money found and fixed: findings from "Money to act on" that were open and are now solved, by their monthly amount.',
        ]);

        return ['notices' => [], 'tiles' => $tiles, 'sections' => $sections];
    }

    /** What Sahdev Cloud charged this workspace for AI in the last 6 months, kept for 6 hours. Empty when it cannot be read. */
    public static function usage(): array
    {
        $kept = Bi::get('ai_usage');
        if (is_array($kept) && (int) ($kept['at'] ?? 0) > time() - 6 * 3600) {
            return (array) $kept['usage'];
        }
        $usage = [];
        try {
            $cloud = Cloud\CloudProvider::current();
            if ($cloud) {
                $answer = $cloud->businessUsage();
                $usage = ['currency' => (string) ($answer['currency'] ?? 'USD'), 'months' => array_slice((array) ($answer['months'] ?? []), -6)];
            }
        } catch (\Throwable $e) {
            ModuleLogger::warning('Bi.usage', $e->getMessage(), null);
        }
        // A failure is kept for 10 minutes only, so the page does not wait on Cloud with every view.
        Bi::set('ai_usage', ['at' => $usage ? time() : time() - 6 * 3600 + 600, 'usage' => $usage]);

        return $usage;
    }

    // ── Helpers ───────────────────────────────────────────────────────────────────────────────────────

    /** The value below which $p percent of the list falls (nearest rank). 0 for an empty list. */
    public static function percentile(array $values, int $p): float
    {
        $n = count($values);
        if ($n === 0) {
            return 0.0;
        }
        sort($values);

        return (float) $values[max(0, min($n - 1, (int) ceil($p / 100 * $n) - 1))];
    }

    private static function hours(float $hours): string
    {
        if ($hours < 1) {
            return max(1, (int) round($hours * 60)) . ' min';
        }

        return $hours < 48 ? number_format($hours, 1) . ' h' : number_format($hours / 24, 1) . ' days';
    }

    private static function neutral(?array $delta): ?array
    {
        return $delta === null ? null : ['tone' => 'neutral'] + $delta;
    }
}
