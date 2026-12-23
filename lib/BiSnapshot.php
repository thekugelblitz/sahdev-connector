<?php

namespace SahdevCloud\Lib;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

use WHMCS\Database\Capsule;

/**
 * Business reports: the run that keeps the numbers (6.10.24). In order: save today's exchange rates, read the
 * monthly amount of every active service, addon and domain in its own currency, work out what changed since the
 * last run (the ledger: new, expansion, contraction, churn, reactivation, per client), save the day's totals,
 * then the checks behind "Money to act on" (BiChecks).
 *
 * A run works in parts: each cron tick or page refresh does what fits in its seconds and the next one goes on
 * (the place is kept in the run state). Past days are never worked out again: what a day's rate and totals were
 * stays as saved. WHMCS's own tables are only read, 500 rows at a time by their primary key.
 */
final class BiSnapshot
{
    const CHUNK = 500;
    /** A new run starts this long after the last one, and on the first tick of a new day. */
    const EVERY = 21600;
    /** A run that has not finished after this long is started again. */
    const STALE = 7200;

    const STEPS = [
        ['fx', 'Saving exchange rates'],
        ['items_h', 'Reading services'],
        ['items_a', 'Reading addons'],
        ['items_d', 'Reading domains'],
        ['close', 'Working out what changed'],
        ['checks', 'Looking for money to act on'],
        // 6.10.26, with the add-on: the leaving reasons AI was not asked about yet, the client checks, the brief.
        ['reasons', 'Sorting the reasons clients gave for leaving'],
        ['clients', 'Looking at clients and renewals'],
        // 6.10.29: paid invoices spread over the time they pay for (BiIncome).
        ['earned', 'Working out what was earned each month'],
        ['brief', 'Writing the brief'],
    ];

    /** Where an item's "still active" is read, for items that left WHMCS's active lists. */
    const SOURCES = ['h' => ['tblhosting', 'domainstatus'], 'a' => ['tblhostingaddons', 'status'], 'd' => ['tbldomains', 'status']];

    /**
     * The next part of the run, for at most $seconds. $force starts a run now (the page's Refresh), with the checks.
     *
     * @return array{done:bool,step:string,percent:int}
     */
    public static function tick(int $seconds, bool $force): array
    {
        if (!DiagnosticLock::acquire('bi-run', true)) {
            return ['done' => false, 'step' => 'Another run is working', 'percent' => 0];
        }
        try {
            $deadline = microtime(true) + max(1, $seconds);
            $run = Bi::get('run');
            $now = time();
            $working = is_array($run) && empty($run['finished']) && ($now - (int) ($run['started'] ?? 0)) < self::STALE;
            if (!$working) {
                $last = is_array($run) ? (int) (!empty($run['finished']) ? $run['finished'] : ($run['last'] ?? 0)) : 0;
                if (!$force && $last > 0 && ($now - $last) < self::EVERY && date('Y-m-d', $last) === date('Y-m-d', $now)) {
                    return ['done' => true, 'step' => '', 'percent' => 100];
                }
                $run = self::start($last, $now, $force);
                Bi::set('run', $run);
            }
            while (empty($run['finished']) && microtime(true) < $deadline) {
                $run = self::step($run, $deadline);
                // A step that waited for AI ends this tick: a page's Refresh must answer in time.
                $pause = !empty($run['pause']);
                unset($run['pause']);
                Bi::set('run', $run);
                if ($pause) {
                    break;
                }
            }

            return self::progress($run);
        } finally {
            DiagnosticLock::release('bi-run');
        }
    }

    /**
     * The page's Refresh, safe to call again and again until it answers done: it goes on with a run that is
     * working, starts one with the checks when none is, and starts no second run within a minute of the last
     * (unless $start says this is the first call of a new Refresh).
     */
    public static function refresh(int $seconds, bool $start = false): array
    {
        $run = Bi::get('run');
        $now = time();
        $working = is_array($run) && empty($run['finished']) && ($now - (int) ($run['started'] ?? 0)) < self::STALE;
        $justDone = is_array($run) && !empty($run['finished']) && ($now - (int) $run['finished']) < 60;

        // $start: the person pressed Refresh just now, so a run a few seconds old is not an answer.
        return self::tick($seconds, !$working && ($start || !$justDone));
    }

    /** For the pages: never | running | idle, when the last run finished, and the step a running one is at. */
    public static function state(): array
    {
        $run = Bi::get('run');
        if (!is_array($run)) {
            return ['state' => 'never', 'last' => '', 'step' => '', 'percent' => 0];
        }
        $last = (int) (!empty($run['finished']) ? $run['finished'] : ($run['last'] ?? 0));
        $running = empty($run['finished']) && (time() - (int) ($run['started'] ?? 0)) < self::STALE;
        $progress = self::progress($run);

        return [
            'state' => $running ? 'running' : ($last > 0 ? 'idle' : 'never'),
            'last' => $last > 0 ? date('Y-m-d H:i:s', $last) : '',
            'step' => $running ? $progress['step'] : '',
            'percent' => $running ? $progress['percent'] : ($last > 0 ? 100 : 0),
        ];
    }

    /** The first run has finished: there are numbers to show. */
    public static function ready(): bool
    {
        return (string) Bi::get('baseline_at', '') !== '';
    }

    private static function start(int $last, int $now, bool $force): array
    {
        $today = date('Y-m-d', $now);
        $newDay = $last > 0 && date('Y-m-d', $last) < $today;

        return [
            'started' => $now,
            'last' => $last,
            'day' => $today,
            // The first run of a day closes yesterday: what changed since the last run happened before midnight.
            'move_day' => $newDay ? date('Y-m-d', strtotime($today . ' -1 day')) : $today,
            'close_prev' => $newDay,
            'baseline' => !self::ready(),
            'checks' => Bi::unlocked() && ($force || (string) Bi::get('checks_day', '') !== $today),
            'i' => 0,
            'cursor' => 0,
            'check' => null,
            'finished' => 0,
        ];
    }

    private static function step(array $run, float $deadline): array
    {
        $key = self::STEPS[$run['i']][0] ?? '';
        switch ($key) {
            case 'fx':
                self::fx($run['day']);
                $run['i']++;
                break;
            case 'items_h':
            case 'items_a':
            case 'items_d':
                $next = self::items(substr($key, -1), (int) $run['cursor'], $deadline);
                $run['cursor'] = $next === null ? 0 : $next;
                $run['i'] += $next === null ? 1 : 0;
                break;
            case 'close':
                self::close($run);
                $run['i']++;
                break;
            case 'checks':
                if (empty($run['checks'])) {
                    $run['i']++;
                    break;
                }
                list($run['check'], $done) = BiChecks::tick($run['check'], $deadline);
                if ($done) {
                    Bi::set('checks_at', date('Y-m-d H:i:s'));
                    $run['check'] = null;
                    $run['i']++;
                }
                break;
            case 'reasons':
            case 'brief':
                if (!empty($run['checks'])) {
                    $began = microtime(true);
                    try {
                        $key === 'reasons' ? BiAi::sortReasons() : BiBrief::build();
                    } catch (\Throwable $e) {
                        ModuleLogger::warning('Bi.run', $key . ': ' . $e->getMessage(), null);
                    }
                    $run['pause'] = microtime(true) - $began > 2;
                    if ($key === 'brief') {
                        // Only now is the day's work with the add-on done: a run that broke before this starts it again.
                        Bi::set('checks_day', $run['day']);
                    }
                }
                $run['i']++;
                break;
            case 'clients':
            case 'earned':
                if (empty($run['checks'])) {
                    $run['i']++;
                    break;
                }
                list($run['check'], $done) = $key === 'clients' ? BiClients::tick($run['check'], $deadline) : BiIncome::tick($run['check'], $deadline);
                if ($done) {
                    $run['check'] = null;
                    $run['i']++;
                }
                break;
            default:
                $run['finished'] = time();
        }
        if ($run['i'] >= count(self::STEPS)) {
            $run['finished'] = time();
        }

        return $run;
    }

    private static function progress(array $run): array
    {
        $done = !empty($run['finished']);
        $i = min((int) ($run['i'] ?? 0), count(self::STEPS) - 1);

        return ['done' => $done, 'step' => $done ? '' : self::STEPS[$i][1], 'percent' => $done ? 100 : (int) round($i / count(self::STEPS) * 100)];
    }

    /** Today's rate of every WHMCS currency, as WHMCS has it now. The day's last run sets its closing rate. */
    private static function fx(string $day): void
    {
        foreach (Bi::currencies() as $id => $currency) {
            $row = Capsule::table(Bi::FX)->where('day', $day)->where('currency_id', $id);
            if ($row->exists()) {
                $row->update(['rate' => $currency['rate'], 'source' => 'whmcs']);
            } else {
                Capsule::table(Bi::FX)->insert(['day' => $day, 'currency_id' => $id, 'rate' => $currency['rate'], 'source' => 'whmcs']);
            }
        }
        Bi::reset();
    }

    /** Stages mrr_next for the active rows after $cursor. Returns the next cursor, or null when the source is read. */
    private static function items(string $kind, int $cursor, float $deadline): ?int
    {
        do {
            $rows = self::source($kind, $cursor);
            if (!$rows) {
                return null;
            }
            self::stage($kind, $rows);
            $cursor = (int) end($rows)->id;
            if (count($rows) < self::CHUNK) {
                return null;
            }
        } while (microtime(true) < $deadline);

        return $cursor;
    }

    private static function source(string $kind, int $cursor): array
    {
        if ($kind === 'h') {
            $query = Capsule::table('tblhosting as s')->where('s.domainstatus', 'Active')
                ->select(['s.id', 's.userid as client_id', 'c.currency', 's.packageid as product_id', 's.server as server_id', 's.amount', 's.billingcycle as cycle']);
        } elseif ($kind === 'a') {
            // The client is read from the addon's service: every WHMCS version has that link.
            $query = Capsule::table('tblhostingaddons as s')->join('tblhosting as hs', 'hs.id', '=', 's.hostingid')->where('s.status', 'Active')
                ->select(['s.id', 'hs.userid as client_id', 'c.currency', 's.addonid as product_id', 'hs.server as server_id', 's.recurring as amount', 's.billingcycle as cycle']);
        } else {
            $query = Capsule::table('tbldomains as s')->where('s.status', 'Active')
                ->select(['s.id', 's.userid as client_id', 'c.currency', 's.recurringamount as amount', 's.registrationperiod as years']);
        }

        return $query->join('tblclients as c', 'c.id', '=', $kind === 'a' ? 'hs.userid' : 's.userid')->where('s.id', '>', $cursor)->orderBy('s.id')->limit(self::CHUNK)->get()->all();
    }

    /** What one active row earns in a month, in its own currency. Not recurring (free, one time): 0. */
    public static function monthly(string $kind, $row): float
    {
        $amount = (float) $row->amount;
        if ($amount <= 0) {
            return 0.0;
        }
        $months = $kind === 'd' ? max(1, (int) $row->years) * 12 : Bi::monthsOf((string) $row->cycle);

        return $months > 0 ? round($amount / $months, 4) : 0.0;
    }

    private static function stage(string $kind, array $rows): void
    {
        $ids = array_map(function ($r) { return (int) $r->id; }, $rows);
        $have = [];
        foreach (Capsule::table(Bi::ITEMS)->where('kind', $kind)->whereIn('rel_id', $ids)->get() as $item) {
            $have[(int) $item->rel_id] = $item;
        }
        $now = date('Y-m-d H:i:s');
        $insert = [];
        foreach ($rows as $row) {
            $value = self::monthly($kind, $row);
            $facts = ['client_id' => (int) $row->client_id, 'currency_id' => (int) $row->currency,
                'product_id' => (int) ($row->product_id ?? 0), 'server_id' => (int) ($row->server_id ?? 0)];
            $old = $have[(int) $row->id] ?? null;
            if ($old === null) {
                if ($value > 0) {
                    $insert[] = ['kind' => $kind, 'rel_id' => (int) $row->id] + $facts + ['mrr' => 0, 'mrr_next' => $value, 'created_at' => $now];
                }
                continue;
            }
            $same = abs((float) $old->mrr_next - $value) < 0.00005;
            foreach ($facts as $column => $fact) {
                $same = $same && (int) $old->{$column} === $fact;
            }
            if (!$same) {
                Capsule::table(Bi::ITEMS)->where('id', $old->id)->update($facts + ['mrr_next' => $value]);
            }
        }
        foreach (array_chunk($insert, 100) as $part) {
            Capsule::table(Bi::ITEMS)->insert($part);
        }
    }

    /** Ends the reading: items that left go to 0, the ledger gets what changed, and the day's totals are saved. */
    private static function close(array $run): void
    {
        foreach (self::SOURCES as $kind => $source) {
            list($table, $column) = $source;
            Capsule::table(Bi::ITEMS)->where('kind', $kind)->where('mrr_next', '>', 0)
                ->whereNotExists(function ($q) use ($table, $column) {
                    $q->select(Capsule::raw('1'))->from($table)->whereRaw($table . '.id = ' . Bi::ITEMS . '.rel_id')->where($table . '.' . $column, 'Active');
                })->update(['mrr_next' => 0]);
        }
        $now = date('Y-m-d H:i:s');
        Capsule::connection()->transaction(function () use ($run, $now) {
            if (empty($run['baseline'])) {
                self::recordMoves($run, $now);
            }
            Capsule::table(Bi::ITEMS)->whereColumn('mrr', '<>', 'mrr_next')->update(['mrr' => Capsule::raw('mrr_next')]);
            if (!empty($run['close_prev'])) {
                self::daily($run['move_day']);
            }
            self::daily($run['day']);
        });
        if (!empty($run['baseline'])) {
            // The first run is the starting point: nothing "changed", so it writes no ledger lines.
            Bi::set('baseline_at', $now);
            Bi::set('baseline_day', $run['day']);
        }
    }

    /**
     * One ledger line per changed item, labelled with what happened to its client as a whole: a client who drops
     * one plan and takes a bigger one the same day is one expansion, not a loss and a new sale.
     */
    private static function recordMoves(array $run, string $now): void
    {
        $changed = Capsule::table(Bi::ITEMS)->whereColumn('mrr', '<>', 'mrr_next')->get(['kind', 'rel_id', 'client_id', 'currency_id', 'mrr', 'mrr_next'])->all();
        if (!$changed) {
            return;
        }
        $since = date('Y-m-d H:i:s', (int) ($run['last'] ?? 0));
        $class = [];
        $clients = array_values(array_unique(array_map(function ($r) { return (int) $r->client_id; }, $changed)));
        foreach (array_chunk($clients, 500) as $part) {
            $sums = Capsule::table(Bi::ITEMS)->whereIn('client_id', $part)->groupBy('client_id')
                ->selectRaw('client_id, SUM(mrr) AS mrr_was, SUM(mrr_next) AS mrr_is, MIN(created_at) AS first_at')->get();
            foreach ($sums as $c) {
                $was = round((float) $c->mrr_was, 4);
                $is = round((float) $c->mrr_is, 4);
                if (abs($is - $was) < 0.00005) {
                    $class[(int) $c->client_id] = '';
                } elseif ($was <= 0) {
                    $class[(int) $c->client_id] = (string) $c->first_at < $since ? 'reactivation' : 'new';
                } elseif ($is <= 0) {
                    $class[(int) $c->client_id] = 'churn';
                } else {
                    $class[(int) $c->client_id] = $is > $was ? 'expansion' : 'contraction';
                }
            }
        }
        $lines = [];
        foreach ($changed as $item) {
            $move = $class[(int) $item->client_id] ?? '';
            $delta = round((float) $item->mrr_next - (float) $item->mrr, 4);
            if ($move === '' || abs($delta) < 0.00005) {
                continue;
            }
            $lines[] = ['day' => $run['move_day'], 'client_id' => (int) $item->client_id, 'currency_id' => (int) $item->currency_id,
                'kind' => (string) $item->kind, 'rel_id' => (int) $item->rel_id, 'move' => $move, 'delta' => $delta,
                'rate' => Bi::rateOn((int) $item->currency_id, $run['move_day']), 'created_at' => $now];
        }
        foreach (array_chunk($lines, 100) as $part) {
            Capsule::table(Bi::MOVES)->insert($part);
        }
    }

    /** The day's totals per currency: monthly amount and item count per kind, and paying clients. */
    private static function daily(string $day): void
    {
        $rows = [['day' => $day, 'metric' => 'snap', 'dim' => '', 'value' => 1]];
        $byKind = Capsule::table(Bi::ITEMS)->where('mrr', '>', 0)->groupBy('currency_id', 'kind')
            ->selectRaw('currency_id, kind, SUM(mrr) AS total, COUNT(*) AS n')->get();
        foreach ($byKind as $r) {
            $rows[] = ['day' => $day, 'metric' => 'mrr.' . $r->kind, 'dim' => 'cur:' . (int) $r->currency_id, 'value' => round((float) $r->total, 4)];
            $rows[] = ['day' => $day, 'metric' => 'items.' . $r->kind, 'dim' => 'cur:' . (int) $r->currency_id, 'value' => (int) $r->n];
        }
        $clients = Capsule::table(Bi::ITEMS)->where('mrr', '>', 0)->groupBy('currency_id')->selectRaw('currency_id, COUNT(DISTINCT client_id) AS n')->get();
        foreach ($clients as $r) {
            $rows[] = ['day' => $day, 'metric' => 'clients', 'dim' => 'cur:' . (int) $r->currency_id, 'value' => (int) $r->n];
        }
        // Only this function's own metrics: later reports save other metrics for the same day.
        Capsule::table(Bi::DAILY)->where('day', $day)->whereIn('metric', ['snap', 'clients', 'mrr.h', 'mrr.a', 'mrr.d', 'items.h', 'items.a', 'items.d'])->delete();
        foreach (array_chunk($rows, 100) as $part) {
            Capsule::table(Bi::DAILY)->insert($part);
        }
    }
}
