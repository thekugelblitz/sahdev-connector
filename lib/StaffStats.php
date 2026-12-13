<?php

namespace SahdevCloud\Lib;

use WHMCS\Database\Capsule;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

/**
 * A private weekly card for each staff member ("You solved 42 this week") and the team's
 * "time saved by Sahdev" this month. Each admin only ever reads their own card: callers pass the
 * admin id from the verified token, never one from the request.
 *
 * Weeks run Monday 00:00 to Monday 00:00 in the WHMCS server's time zone. A finished week is
 * stored once in tblsahdevcli_staff_stats; the current week is worked out fresh on each read.
 * Time saved is counted from 6.9.74 on ([bump]) because WHMCS keeps no record that tells an
 * Autopilot reply from a staff reply.
 */
final class StaffStats
{
    const TABLE = 'tblsahdevcli_staff_stats';

    /** Minutes one event saves a person, a careful estimate. */
    const SAVED_MINUTES = [
        'autopilot_reply' => 6,  // a reply written and sent for staff
        'autopilot_draft' => 4,  // a draft written for staff to check
        'fix_applied'     => 10, // a hosting-account fix done with undo instead of by hand
        'check_run'       => 3,  // a diagnostic check gathered for a ticket
    ];

    /** Client words that thank, matched case-insensitively. English and Hindi to start. */
    const THANKS = '/\b(thanks?|thank\s*you|thx|ty|cheers|appreciated?|dhanyavaa?d|shukriya)\b|धन्यवाद|शुक्रिया/iu';

    public static function ensureSchema(): void
    {
        try {
            $schema = Capsule::schema();
            if (!$schema->hasTable(self::TABLE)) {
                $schema->create(self::TABLE, function ($t) {
                    $t->engine = 'InnoDB';
                    $t->increments('id');
                    $t->integer('admin_id')->unsigned()->default(0); // 0: the whole team
                    $t->string('period', 10);                          // 2026-W51 or 2026-12
                    $t->string('metric', 32);
                    $t->double('value')->default(0);
                    $t->timestamp('updated_at')->nullable();
                    $t->unique(['admin_id', 'period', 'metric']);
                });
            }
        } catch (\Throwable $e) {
            // Stats are a nice-to-have: the next call tries again.
        }
    }

    /**
     * Counts one time-saving event for this month. Never throws: a missed count must not stop the
     * reply, draft or fix that triggered it.
     */
    public static function bump(string $metric, int $by = 1): void
    {
        if (!isset(self::SAVED_MINUTES[$metric]) || $by < 1) {
            return;
        }
        try {
            self::ensureSchema();
            $key = ['admin_id' => 0, 'period' => date('Y-m'), 'metric' => $metric];
            $now = date('Y-m-d H:i:s');
            $hit = Capsule::table(self::TABLE)->where($key)->increment('value', $by, ['updated_at' => $now]);
            if (!$hit) {
                Capsule::table(self::TABLE)->insertOrIgnore($key + ['value' => $by, 'updated_at' => $now]);
            }
        } catch (\Throwable $e) {
        }
    }

    /** The team's time saved in a month (YYYY-MM): minutes in all and per kind of event. */
    public static function timeSaved(?string $month = null): array
    {
        $month = $month ?: date('Y-m');
        $counts = array_fill_keys(array_keys(self::SAVED_MINUTES), 0);
        try {
            self::ensureSchema();
            $rows = Capsule::table(self::TABLE)->where('admin_id', 0)->where('period', $month)->pluck('value', 'metric');
            foreach ($rows as $metric => $value) {
                if (isset($counts[$metric])) {
                    $counts[$metric] = (int) $value;
                }
            }
        } catch (\Throwable $e) {
        }
        $minutes = 0;
        foreach ($counts as $metric => $n) {
            $minutes += $n * self::SAVED_MINUTES[$metric];
        }
        return ['month' => $month, 'minutes' => $minutes, 'hours' => round($minutes / 60, 1), 'counts' => $counts];
    }

    /**
     * The caller's own cards: this week so far and the $weeks - 1 weeks before it, newest first,
     * plus the team's time saved this month.
     */
    public static function forAdmin(int $adminId, int $weeks = 4): array
    {
        if ($adminId <= 0) {
            return ['status' => 'error', 'message' => 'Not signed in.'];
        }
        self::ensureSchema();
        $monday = strtotime('monday this week 00:00');
        $cards = [];
        for ($i = 0; $i < max(1, min(8, $weeks)); $i++) {
            $start = strtotime("-$i week", $monday);
            $cards[] = ['week' => date('o-\WW', $start), 'from' => date('Y-m-d', $start), 'to' => date('Y-m-d', strtotime('+6 days', $start)),
                'current' => $i === 0] + ($i === 0 ? self::week($adminId, $start) : self::stored($adminId, $start));
        }
        return ['status' => 'success', 'weeks' => $cards, 'time_saved' => self::timeSaved()];
    }

    /** A finished week: read it once worked out, else work it out and keep it. */
    private static function stored(int $adminId, int $start): array
    {
        $period = date('o-\WW', $start);
        try {
            $rows = Capsule::table(self::TABLE)->where('admin_id', $adminId)->where('period', $period)->pluck('value', 'metric')->all();
            if ($rows) {
                return self::shape($rows);
            }
            $stats = self::week($adminId, $start);
            $now = date('Y-m-d H:i:s');
            foreach ($stats as $metric => $value) {
                Capsule::table(self::TABLE)->insertOrIgnore(['admin_id' => $adminId, 'period' => $period, 'metric' => $metric,
                    'value' => $value ?? -1, 'updated_at' => $now]);
            }
            return $stats;
        } catch (\Throwable $e) {
            return self::week($adminId, $start);
        }
    }

    /** Stored numbers back to the card's shape; -1 stands for "nothing to show". */
    private static function shape(array $rows): array
    {
        $out = self::blank();
        foreach ($out as $k => $_) {
            if (isset($rows[$k])) {
                $v = (float) $rows[$k];
                $out[$k] = $v < 0 ? null : (int) round($v);
            }
        }
        return $out;
    }

    private static function blank(): array
    {
        return ['replies' => 0, 'tickets' => 0, 'solved' => 0, 'avg_first_reply_min' => null, 'fastest_fix_min' => null,
            'thanks' => 0, 'late_replies' => 0, 'late_alerts' => 0];
    }

    /** Works out one week (Monday $start, server time) for one admin from WHMCS's own tables. */
    public static function week(int $adminId, int $start): array
    {
        $out = self::blank();
        $from = date('Y-m-d H:i:s', $start);
        $to = date('Y-m-d H:i:s', strtotime('+1 week', $start));
        try {
            $admin = Capsule::table('tbladmins')->where('id', $adminId)->first(['firstname', 'lastname', 'username']);
            if (!$admin) {
                return $out;
            }
            // WHMCS writes the admin's full name on their replies; older rows may hold the username.
            $names = array_values(array_unique(array_filter([trim($admin->firstname . ' ' . $admin->lastname), (string) $admin->username])));

            $mine = Capsule::table('tblticketreplies')->whereIn('admin', $names)->where('date', '>=', $from)->where('date', '<', $to)
                ->get(['tid', 'date']);
            $out['replies'] = count($mine);
            $lastMine = [];
            foreach ($mine as $r) {
                $lastMine[(int) $r->tid] = max($lastMine[(int) $r->tid] ?? '', (string) $r->date);
                $h = (int) date('G', strtotime($r->date));
                if ($h >= 22 || $h < 7) {
                    $out['late_replies']++;
                }
            }
            $tids = array_keys($lastMine);
            $out['tickets'] = count($tids);

            if ($tids) {
                $tickets = Capsule::table('tbltickets')->whereIn('id', $tids)->get(['id', 'date', 'status']);
                $fastest = null;
                foreach ($tickets as $t) {
                    if ($t->status !== 'Closed') {
                        continue;
                    }
                    $out['solved']++;
                    $mins = (int) round((strtotime($lastMine[(int) $t->id]) - strtotime($t->date)) / 60);
                    if ($mins >= 0 && ($fastest === null || $mins < $fastest)) {
                        $fastest = $mins;
                    }
                }
                $out['fastest_fix_min'] = $fastest;

                // Client replies this week on tickets they helped with that say thank you.
                $clientReplies = Capsule::table('tblticketreplies')->whereIn('tid', $tids)->where('admin', '')
                    ->where('date', '>=', $from)->where('date', '<', $to)->pluck('message');
                foreach ($clientReplies as $m) {
                    if (preg_match(self::THANKS, mb_substr(strip_tags((string) $m), 0, 2000))) {
                        $out['thanks']++;
                    }
                }
            }

            // First reply: tickets opened this week whose first staff reply was theirs.
            $opened = Capsule::table('tbltickets')->where('date', '>=', $from)->where('date', '<', $to)
                ->limit(2000)->pluck('date', 'id');
            if (count($opened)) {
                $firsts = Capsule::table('tblticketreplies')->whereIn('tid', $opened->keys()->all())->where('admin', '!=', '')
                    ->orderBy('id')->get(['tid', 'admin', 'date']);
                $seen = [];
                $waits = [];
                foreach ($firsts as $r) {
                    if (isset($seen[$r->tid])) {
                        continue;
                    }
                    $seen[$r->tid] = true;
                    if (in_array($r->admin, $names, true)) {
                        $waits[] = max(0, (strtotime($r->date) - strtotime($opened[$r->tid])) / 60);
                    }
                }
                $out['avg_first_reply_min'] = $waits ? (int) round(array_sum($waits) / count($waits)) : null;
            }

            // Alerts they opened between 22:00 and 07:00.
            if (Capsule::schema()->hasTable('tblsahdevcli_staff_alerts')) {
                $alerts = Capsule::table('tblsahdevcli_staff_alerts')->where('admin_id', $adminId)->whereNotNull('seen_at')
                    ->where('created_at', '>=', $from)->where('created_at', '<', $to)->pluck('created_at');
                foreach ($alerts as $at) {
                    $h = (int) date('G', strtotime($at));
                    if ($h >= 22 || $h < 7) {
                        $out['late_alerts']++;
                    }
                }
            }
        } catch (\Throwable $e) {
            // Partial numbers are better than none; the card says what it has.
        }
        return $out;
    }
}
