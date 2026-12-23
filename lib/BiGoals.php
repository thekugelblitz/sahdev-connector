<?php

namespace SahdevCloud\Lib;

use WHMCS\Database\Capsule;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

/**
 * Goals and notes on the Overview (6.10.30).
 *
 * A goal is a target for one Overview number, with an optional day to reach it by. A note is a short text on a
 * day ("Price change", "New data centre"), drawn as a mark on the Overview's charts so a bend in a line has its
 * reason next to it. Incidents of the Incident Center are marked the same way without anyone typing them.
 * Both are the owner's own words and figures: they are kept on this WHMCS only (bi_kv "goals").
 */
final class BiGoals
{
    /** metric => [label, is it money] */
    const METRICS = [
        'mrr' => ['Recurring revenue a month', true],
        'cash' => ['Money in, in one calendar month', true],
        'clients' => ['Paying clients', false],
    ];
    const MAX_NOTES = 60;
    const NOTE_LENGTH = 80;

    /** @return array{goals:array<string,array{target:float,by:string}>,notes:array<int,array{day:string,text:string}>} */
    public static function saved(): array
    {
        $kept = (array) Bi::get('goals', []);
        $goals = [];
        foreach (self::METRICS as $metric => $def) {
            $target = (float) ($kept['goals'][$metric]['target'] ?? 0);
            if ($target > 0) {
                $goals[$metric] = ['target' => $target, 'by' => (string) ($kept['goals'][$metric]['by'] ?? '')];
            }
        }
        $notes = [];
        foreach ((array) ($kept['notes'] ?? []) as $n) {
            if (self::isDay((string) ($n['day'] ?? '')) && trim((string) ($n['text'] ?? '')) !== '') {
                $notes[] = ['day' => (string) $n['day'], 'text' => (string) $n['text']];
            }
        }

        return ['goals' => $goals, 'notes' => $notes];
    }

    /** What the "Goals and notes" screen of the WHMCS page shows. */
    public static function screen(): array
    {
        $saved = self::saved();
        $base = Bi::currencies()[Bi::baseId()] ?? ['code' => '', 'prefix' => '', 'suffix' => ''];
        $goals = [];
        foreach (self::METRICS as $metric => $def) {
            $goals[] = ['metric' => $metric, 'label' => $def[0], 'money' => $def[1],
                'target' => $saved['goals'][$metric]['target'] ?? 0, 'by' => $saved['goals'][$metric]['by'] ?? ''];
        }

        return ['status' => 'success', 'v' => 1, 'goals' => $goals, 'notes' => $saved['notes'],
            'currency' => ['code' => $base['code'], 'prefix' => $base['prefix'], 'suffix' => $base['suffix']],
            'limits' => ['notes' => self::MAX_NOTES, 'note_length' => self::NOTE_LENGTH]];
    }

    /**
     * Saves the whole screen: every goal and every note as sent. A target of 0 removes that goal.
     *
     * @param array $in goals: [{metric, target, by}], notes: [{day, text}]
     */
    public static function save(array $in, int $adminId): array
    {
        $goals = [];
        foreach ((array) ($in['goals'] ?? []) as $g) {
            $metric = (string) ($g['metric'] ?? '');
            $target = round((float) ($g['target'] ?? 0), self::METRICS[$metric][1] ?? false ? 2 : 0);
            if (isset(self::METRICS[$metric]) && $target > 0 && $target < 1e12) {
                $by = (string) ($g['by'] ?? '');
                $goals[$metric] = ['target' => $target, 'by' => self::isDay($by) ? $by : ''];
            }
        }
        $notes = [];
        foreach ((array) ($in['notes'] ?? []) as $n) {
            $day = (string) ($n['day'] ?? '');
            $text = trim(mb_substr(preg_replace('/\s+/u', ' ', strip_tags((string) ($n['text'] ?? ''))), 0, self::NOTE_LENGTH));
            if (self::isDay($day) && $text !== '') {
                $notes[$day . '|' . $text] = ['day' => $day, 'text' => $text];
            }
        }
        krsort($notes);
        Bi::set('goals', ['goals' => $goals, 'notes' => array_slice(array_values($notes), 0, self::MAX_NOTES), 'by' => $adminId, 'at' => date('Y-m-d H:i:s')]);

        return self::screen();
    }

    /** Adds the goals table and the chart marks to the Overview. */
    public static function apply(array $report, array $view): array
    {
        if (!Bi::unlocked() || empty($report['tiles'])) {
            return $report;
        }
        $saved = self::saved();
        $now = [];
        foreach ($report['tiles'] as $tile) {
            $now[(string) $tile['key']] = (float) (is_array($tile['value']) ? ($tile['value']['v'] ?? 0) : $tile['value']);
        }
        $rows = [];
        $skipped = false;
        foreach ($saved['goals'] as $metric => $goal) {
            $money = self::METRICS[$metric][1];
            if ($money && $view['mode'] === 'native') {
                $skipped = true;
                continue;
            }
            if (!isset($now[$metric])) {
                continue;
            }
            // A money target is typed in the main currency and shown in the page's currency at today's rate.
            $target = $money ? $goal['target'] * Bi::rateOn($view['currency'], $view['today']) : $goal['target'];
            $rows[] = self::row($metric, $now[$metric], $target, $goal['by'], $view);
        }
        if ($rows || $skipped) {
            array_unshift($report['sections'], BiReports::table('goals', 'Your goals', [
                ['goal', 'Goal', 'text'], ['now', 'Now', 'number'], ['target', 'Target', 'number'], ['reached', 'Reached', 'percent'], ['by', 'By', 'date'], ['needs', 'What it takes', 'text'],
            ], $rows, ['empty' => 'Money goals are set in your main currency. Switch from "Per currency" to see them.',
                'note' => 'Set under "Goals and notes" on the Business page in WHMCS.']));
        }

        foreach ($report['sections'] as $i => $section) {
            if (($section['kind'] ?? '') !== 'chart' || !in_array($section['key'] ?? '', ['mrr_trend', 'cash_months'], true)) {
                continue;
            }
            $x = (array) ($section['chart']['x'] ?? []);
            if (!$x) {
                continue;
            }
            $byMonth = strlen((string) $x[0]) === 7;
            $at = [];
            foreach (array_merge($saved['notes'], self::incidents((string) min($x), $view['today'])) as $note) {
                $label = $byMonth ? substr($note['day'], 0, 7) : $note['day'];
                if (in_array($label, $x, true)) {
                    $at[$label][] = ($byMonth ? date('j M', strtotime($note['day'])) . ': ' : '') . $note['text'];
                }
            }
            if ($at) {
                ksort($at);
                $marks = [];
                foreach ($at as $label => $texts) {
                    $marks[] = ['x' => (string) $label, 'label' => mb_substr(implode('; ', array_slice($texts, 0, 4)), 0, 200)];
                }
                $report['sections'][$i]['chart']['marks'] = $marks;
            }
        }

        return $report;
    }

    private static function row(string $metric, float $now, float $target, string $by, array $view): array
    {
        $money = self::METRICS[$metric][1];
        $cell = function (float $v) use ($money, $view) {
            return $money ? Bi::viewCell($view, $v) : ['d' => number_format($v), 'v' => $v];
        };
        $reached = $target > 0 ? $now / $target * 100 : 0;
        $left = $target - $now;
        $daysLeft = $by !== '' ? (int) floor((strtotime($by) - strtotime($view['today'])) / 86400) : null;
        if ($left <= 0) {
            $needs = ['d' => 'Reached', 'tone' => 'good'];
        } elseif ($metric === 'cash') {
            $needs = ['d' => $cell($left)['d'] . ' more this month'];
        } elseif ($daysLeft === null) {
            $needs = ['d' => $cell($left)['d'] . ' more'];
        } elseif ($daysLeft < 0) {
            $needs = ['d' => 'The day has passed, ' . $cell($left)['d'] . ' short', 'tone' => 'bad'];
        } else {
            $months = max(1, (int) ceil($daysLeft / 30.44));
            $needs = ['d' => $cell($left / $months)['d'] . ' more each month for ' . $months . ' month' . ($months === 1 ? '' : 's')];
        }

        return [
            'goal' => self::METRICS[$metric][0],
            'now' => $cell($now),
            'target' => $cell($target),
            'reached' => ['d' => number_format(min(999, $reached), 0) . '%', 'v' => round($reached, 1), 'tone' => $reached >= 100 ? 'good' : 'muted'],
            'by' => $metric === 'cash' ? ['d' => 'every month', 'v' => ''] : ($by !== '' ? $by : ['d' => 'no day set', 'v' => '']),
            'needs' => $needs,
        ];
    }

    /** Incidents of the Incident Center between two days, newest 20, as notes. */
    private static function incidents(string $from, string $to): array
    {
        $out = [];
        try {
            if (!Capsule::schema()->hasTable('tblsahdevcli_incidents')) {
                return [];
            }
            $rows = Capsule::table('tblsahdevcli_incidents')->where('detected_at', '>=', substr($from, 0, 7) === $from ? $from . '-01' : $from)
                ->where('detected_at', '<', date('Y-m-d', strtotime($to . ' +1 day')))->whereNotIn('status', ['Dismissed', 'Possible'])
                ->orderBy('detected_at', 'desc')->limit(20)->get(['title', 'detected_at']);
            foreach ($rows as $r) {
                $out[] = ['day' => substr((string) $r->detected_at, 0, 10), 'text' => 'Incident: ' . mb_substr(trim(strip_tags((string) $r->title)), 0, 60)];
            }
        } catch (\Throwable $e) {
            // The Incident Center is not on this install.
        }

        return $out;
    }

    private static function isDay(string $day): bool
    {
        return (bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', $day) && strtotime($day) !== false;
    }
}
