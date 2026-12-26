<?php

namespace SahdevCloud\Lib;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

use WHMCS\Database\Capsule;

/**
 * Business reports (6.10.24): the shared pieces. Tables, the add-on switch, WHMCS currencies with their saved
 * daily rates, the three views (actual rates, fixed rate, per currency) and the cron entry.
 *
 * Everything is computed and kept in this WHMCS (tblsahdevcli_bi_*). WHMCS's own tables are only read.
 * The WHMCS page, the Sahdev Cloud portal and the staff app all read the same answers (BiPage::op,
 * docs/saas/contracts/business.md).
 */
final class Bi
{
    const FX = 'tblsahdevcli_bi_fx';
    const ITEMS = 'tblsahdevcli_bi_items';
    const MOVES = 'tblsahdevcli_bi_moves';
    const DAILY = 'tblsahdevcli_bi_daily';
    const FINDINGS = 'tblsahdevcli_bi_findings';
    const KV = 'tblsahdevcli_bi_kv';
    const COSTS = 'tblsahdevcli_bi_costs'; // 6.10.29: what a server, a product, an addon or a domain ending costs

    const VIEWS = ['actual' => 'Actual rates', 'fixed' => 'Fixed rate', 'native' => 'Per currency'];
    const PERIODS = [30, 90, 365];

    /** Months in a WHMCS billing cycle; a cycle not listed here is not recurring. */
    const CYCLE_MONTHS = ['Monthly' => 1, 'Quarterly' => 3, 'Semi-Annually' => 6, 'Annually' => 12, 'Biennially' => 24, 'Triennially' => 36];

    /** Owner-set limits of the checks, with their defaults (Bi::settings). */
    const DEFAULTS = [
        'lookback_days' => 365,     // how far back the billing checks read
        'suspended_days' => 60,     // a suspended service unpaid this long is flagged
        'old_price_percent' => 5,   // a service this much under today's price is flagged
        'followup_days' => 7,       // an invoice overdue this long with no contact is flagged
        'min_amount' => 1,          // findings under this amount (base currency) are skipped
        'skip_client_groups' => [], // client group ids never flagged (staff, family, test accounts)
        // 6.10.26: clients and renewals
        'risk_points' => 40,       // a client with at least this many risk points is listed
        'renewal_days' => 45,      // yearly renewals due within this many days are listed
        'winback_min' => 100,      // a former client who paid at least this much in all (base currency) is listed
        'ai' => 1,                 // AI writes the brief, sorts leaving reasons and drafts messages (0 or 1)
        'ai_names' => 0,           // AI may see client names and domains (0: they are swapped for tokens first)
        'brief_email' => 0,        // email the morning brief to the admins who get WHMCS system emails (0 or 1)
        // 6.10.29: profit and pricing
        'staff_hour_cost' => 0,    // what an hour of support costs (base currency, whole units); 0: support is counted in hours only
        'support_minutes' => 10,   // minutes a staff reply takes on average
        'price_gap_percent' => 5,  // a price in another currency this far from the base price is listed
        // 6.10.30: Ask and the staff app
        'ask_per_day' => 40,       // questions "Ask" sends to the AI in a day (0: Ask is off)
        'brief_push' => 0,         // send the morning brief to the staff app as a notification (0 or 1)
    ];

    private static $ready = false;
    private static $currencies = null;
    private static $rates = [];
    private static $kv = [];
    private static $noteColumn = null;

    public static function ensureSchema(): void
    {
        if (self::$ready) {
            return;
        }
        try {
            $schema = Capsule::schema();
            // The table made last: when it is there the others are, and a page request costs one check, not seven.
            if ($schema->hasTable(self::COSTS)) {
                self::$ready = true;

                return;
            }
            if (!$schema->hasTable(self::FX)) {
                $schema->create(self::FX, function ($t) {
                    $t->engine = 'InnoDB';
                    $t->increments('id');
                    $t->date('day');
                    $t->integer('currency_id')->unsigned();
                    $t->decimal('rate', 16, 6)->default(1);
                    $t->string('source', 10)->default('whmcs');
                    $t->unique(['day', 'currency_id'], 'sdv_bi_fx_day');
                });
            }
            if (!$schema->hasTable(self::ITEMS)) {
                $schema->create(self::ITEMS, function ($t) {
                    $t->engine = 'InnoDB';
                    $t->increments('id');
                    $t->char('kind', 1); // h service, a addon, d domain
                    $t->integer('rel_id')->unsigned();
                    $t->integer('client_id')->unsigned()->default(0)->index();
                    $t->integer('currency_id')->unsigned()->default(0)->index();
                    $t->integer('product_id')->unsigned()->default(0);
                    $t->integer('server_id')->unsigned()->default(0);
                    // mrr: the monthly amount as of the last finished run; mrr_next: what the running one reads.
                    $t->decimal('mrr', 14, 4)->default(0);
                    $t->decimal('mrr_next', 14, 4)->default(0);
                    $t->dateTime('created_at')->nullable();
                    $t->unique(['kind', 'rel_id'], 'sdv_bi_item');
                });
            }
            if (!$schema->hasTable(self::MOVES)) {
                $schema->create(self::MOVES, function ($t) {
                    $t->engine = 'InnoDB';
                    $t->increments('id');
                    $t->date('day')->index();
                    $t->integer('client_id')->unsigned()->default(0)->index();
                    $t->integer('currency_id')->unsigned()->default(0);
                    $t->char('kind', 1);
                    $t->integer('rel_id')->unsigned();
                    $t->string('move', 14); // new, expansion, contraction, churn, reactivation (the client's, not the item's)
                    $t->decimal('delta', 14, 4)->default(0);
                    $t->decimal('rate', 16, 6)->default(1);
                    $t->dateTime('created_at')->nullable();
                });
            }
            if (!$schema->hasTable(self::DAILY)) {
                $schema->create(self::DAILY, function ($t) {
                    $t->engine = 'InnoDB';
                    $t->increments('id');
                    $t->date('day');
                    $t->string('metric', 32);
                    $t->string('dim', 32)->default('');
                    $t->decimal('value', 18, 4)->default(0);
                    $t->unique(['day', 'metric', 'dim'], 'sdv_bi_daily');
                });
            }
            if (!$schema->hasTable(self::FINDINGS)) {
                $schema->create(self::FINDINGS, function ($t) {
                    $t->engine = 'InnoDB';
                    $t->increments('id');
                    $t->string('grp', 12)->index();
                    $t->string('kind', 32)->index();
                    $t->string('ukey', 120)->unique();
                    $t->integer('client_id')->unsigned()->default(0)->index();
                    $t->string('subject', 255)->default('');
                    $t->decimal('amount', 14, 2)->default(0);
                    $t->integer('currency_id')->unsigned()->default(0);
                    $t->string('per', 6)->default(''); // month, once or ''
                    $t->decimal('amount_base', 14, 2)->default(0); // for sorting only
                    $t->longText('data')->nullable(); // JSON: reasons, links, why
                    $t->string('state', 12)->default('open')->index();
                    $t->string('note', 500)->nullable();
                    $t->integer('admin_id')->unsigned()->default(0);
                    $t->dateTime('state_at')->nullable();
                    $t->date('first_seen')->nullable();
                    $t->date('last_seen')->nullable();
                    $t->dateTime('cleared_at')->nullable();
                    $t->boolean('was_open')->default(1); // open when it stopped being found: counts as fixed
                });
            }
            if (!$schema->hasTable(self::KV)) {
                $schema->create(self::KV, function ($t) {
                    $t->engine = 'InnoDB';
                    $t->string('k', 64)->primary();
                    $t->longText('v')->nullable();
                    $t->dateTime('updated_at')->nullable();
                });
            }
            if (!$schema->hasTable(self::COSTS)) {
                $schema->create(self::COSTS, function ($t) {
                    $t->engine = 'InnoDB';
                    $t->increments('id');
                    $t->string('scope', 16); // server, server_acct (per account on it), product, addon, tld
                    $t->string('ref', 64);   // the id, or the ending such as ".com"
                    $t->decimal('amount', 14, 4)->default(0);
                    $t->integer('currency_id')->unsigned()->default(0);
                    $t->smallInteger('months')->unsigned()->default(1); // the amount is per this many months
                    $t->integer('admin_id')->unsigned()->default(0);
                    $t->dateTime('updated_at')->nullable();
                    $t->unique(['scope', 'ref'], 'sdv_bi_cost');
                });
            }
            self::$ready = true;
        } catch (\Throwable $e) {
            // The admin area keeps working; the page says the tables are missing.
        }
    }

    /** The paid add-on "Business reports" is on for this WHMCS (Sahdev Cloud sets the column). */
    public static function unlocked(): bool
    {
        try {
            return (int) Capsule::table('tblsahdevcli_settings')->value('business_reports') === 1;
        } catch (\Throwable $e) {
            return false; // column missing: not migrated yet
        }
    }

    // ── Small key-value store (run state, settings, cached heavy answers) ─────────────────────────────

    public static function get(string $key, $default = null)
    {
        if (!array_key_exists($key, self::$kv)) {
            $raw = Capsule::table(self::KV)->where('k', $key)->value('v');
            self::$kv[$key] = $raw === null ? null : json_decode((string) $raw, true);
        }

        return self::$kv[$key] === null ? $default : self::$kv[$key];
    }

    public static function set(string $key, $value): void
    {
        $row = ['v' => json_encode($value), 'updated_at' => date('Y-m-d H:i:s')];
        if (Capsule::table(self::KV)->where('k', $key)->exists()) {
            Capsule::table(self::KV)->where('k', $key)->update($row);
        } else {
            Capsule::table(self::KV)->insert(['k' => $key] + $row);
        }
        self::$kv[$key] = $value;
    }

    /** A heavy answer kept for $seconds: $make() runs again after that. */
    public static function cached(string $key, int $seconds, callable $make)
    {
        $hit = self::get('cache:' . $key);
        if (is_array($hit) && isset($hit['at']) && (time() - (int) $hit['at']) < $seconds) {
            return $hit['data'];
        }
        $data = $make();
        self::set('cache:' . $key, ['at' => time(), 'data' => $data]);

        return $data;
    }

    public static function settings(): array
    {
        $saved = (array) self::get('settings', []);
        $out = self::DEFAULTS;
        foreach ($out as $key => $default) {
            if (!array_key_exists($key, $saved)) {
                continue;
            }
            $out[$key] = is_array($default)
                ? array_values(array_unique(array_filter(array_map('intval', (array) $saved[$key]))))
                : max(0, (int) $saved[$key]);
        }
        $out['lookback_days'] = max(30, min(1095, $out['lookback_days']));
        $out['suspended_days'] = max(7, $out['suspended_days']);
        $out['old_price_percent'] = max(1, min(90, $out['old_price_percent']));
        $out['followup_days'] = max(1, $out['followup_days']);
        $out['risk_points'] = max(20, min(100, $out['risk_points']));
        $out['renewal_days'] = max(7, min(120, $out['renewal_days']));
        $out['support_minutes'] = max(1, min(120, $out['support_minutes']));
        $out['price_gap_percent'] = max(1, min(50, $out['price_gap_percent']));
        $out['ask_per_day'] = max(0, min(500, $out['ask_per_day']));
        foreach (['ai', 'ai_names', 'brief_email', 'brief_push'] as $flag) {
            $out[$flag] = $out[$flag] ? 1 : 0;
        }

        return $out;
    }

    public static function saveSettings(array $in): array
    {
        self::set('settings', array_intersect_key($in, self::DEFAULTS) + (array) self::get('settings', []));

        return self::settings();
    }

    // ── Currencies and rates ──────────────────────────────────────────────────────────────────────────

    /** @return array<int, array{id:int,code:string,prefix:string,suffix:string,format:int,rate:float,default:bool}> */
    public static function currencies(): array
    {
        if (self::$currencies === null) {
            self::$currencies = [];
            foreach (Capsule::table('tblcurrencies')->orderBy('id')->get() as $c) {
                $rate = (float) $c->rate;
                self::$currencies[(int) $c->id] = [
                    'id' => (int) $c->id, 'code' => (string) $c->code, 'prefix' => (string) $c->prefix, 'suffix' => (string) $c->suffix,
                    'format' => (int) ($c->format ?? 1), 'rate' => $rate > 0 ? $rate : 1.0, 'default' => (int) $c->default === 1,
                ];
            }
        }

        return self::$currencies;
    }

    public static function baseId(): int
    {
        foreach (self::currencies() as $id => $c) {
            if ($c['default']) {
                return $id;
            }
        }

        return (int) (array_key_first(self::currencies()) ?? 1);
    }

    /** Amount as WHMCS shows it for that currency (prefix, the currency's number format, suffix). */
    public static function money(float $amount, int $currencyId): string
    {
        $c = self::currencies()[$currencyId] ?? ['prefix' => '', 'suffix' => '', 'format' => 1];
        $n = abs($amount);
        switch ($c['format']) {
            case 2: $text = number_format($n, 2, '.', ','); break;
            case 3: $text = number_format($n, 2, ',', '.'); break;
            case 4: $text = number_format($n, 0, '', ','); break;
            default: $text = number_format($n, 2, '.', '');
        }

        return ($amount < 0 ? '-' : '') . $c['prefix'] . $text . $c['suffix'];
    }

    /** A money cell of the report format: the text and the number behind it. */
    public static function cell(float $amount, int $currencyId, array $more = []): array
    {
        return $more + ['d' => self::money($amount, $currencyId), 'v' => round($amount, 2)];
    }

    /**
     * The rate of a currency on a day: the saved one of that day, else the nearest earlier saved one, else the first
     * saved one, else today's rate in WHMCS. Days before Sahdev started saving rates use the first saved rate.
     */
    public static function rateOn(int $currencyId, string $day): float
    {
        if (!isset(self::$rates[$currencyId])) {
            self::$rates[$currencyId] = [];
            foreach (Capsule::table(self::FX)->where('currency_id', $currencyId)->orderBy('day')->get(['day', 'rate']) as $row) {
                self::$rates[$currencyId][substr((string) $row->day, 0, 10)] = (float) $row->rate;
            }
        }
        $saved = self::$rates[$currencyId];
        if (isset($saved[$day])) {
            return $saved[$day];
        }
        $rate = 0.0;
        foreach ($saved as $d => $r) {
            if ($d > $day) {
                break;
            }
            $rate = $r;
        }
        if ($rate <= 0 && $saved) {
            $rate = (float) reset($saved);
        }

        return $rate > 0 ? $rate : (float) (self::currencies()[$currencyId]['rate'] ?? 1.0);
    }

    /** Tests and a new run: read rates, currencies and stored values again. */
    public static function reset(): void
    {
        self::$currencies = null;
        self::$rates = [];
        self::$kv = [];
    }

    // ── Views ─────────────────────────────────────────────────────────────────────────────────────────

    /**
     * The view of a request: mode (actual, fixed, native), currency (display currency, or for native the one
     * currency shown) and period in days. Unknown values fall back to the defaults.
     */
    public static function view(array $in): array
    {
        $mode = isset(self::VIEWS[(string) ($in['view'] ?? '')]) ? (string) $in['view'] : 'actual';
        $currency = (int) ($in['currency'] ?? 0);
        if (!isset(self::currencies()[$currency])) {
            $currency = $mode === 'native' ? self::biggestCurrency() : self::baseId();
        }
        $period = (int) ($in['period'] ?? 30);

        return ['mode' => $mode, 'currency' => $currency, 'period' => in_array($period, self::PERIODS, true) ? $period : 30, 'today' => date('Y-m-d')];
    }

    /** The currency that carries most recurring revenue (the default of the per-currency view). */
    public static function biggestCurrency(): int
    {
        $best = self::baseId();
        $max = -1.0;
        $sum = [];
        $day = Capsule::table(self::DAILY)->max('day');
        if ($day) {
            foreach (Capsule::table(self::DAILY)->where('day', $day)->where('metric', 'like', 'mrr.%')->get(['dim', 'value']) as $row) {
                $id = (int) substr((string) $row->dim, 4);
                $base = (float) $row->value / self::rateOn($id, substr((string) $day, 0, 10));
                $sum[$id] = ($sum[$id] ?? 0) + $base;
            }
            foreach ($sum as $id => $base) {
                if ($base > $max && isset(self::currencies()[$id])) {
                    $max = $base;
                    $best = $id;
                }
            }
        }

        return $best;
    }

    /**
     * An amount of one currency on one day, as the view shows it. Actual: at that day's rates. Fixed: at today's
     * rates. Native: unchanged for the view's currency, and null for every other currency (not part of the view).
     */
    public static function conv(array $view, float $amount, int $currencyId, string $day): ?float
    {
        if ($view['mode'] === 'native') {
            return $currencyId === $view['currency'] ? $amount : null;
        }
        $at = $view['mode'] === 'fixed' ? $view['today'] : $day;

        return $amount / self::rateOn($currencyId, $at) * self::rateOn($view['currency'], $at);
    }

    public static function viewCell(array $view, float $amount, array $more = []): array
    {
        return self::cell($amount, $view['currency'], $more);
    }

    /** Axis unit of a chart in the view's currency. */
    public static function unit(array $view): array
    {
        $c = self::currencies()[$view['currency']] ?? ['prefix' => '', 'suffix' => ''];

        return ['prefix' => $c['prefix'], 'suffix' => trim($c['prefix']) === '' ? $c['suffix'] : '', 'decimals' => 0];
    }

    // ── Cron ──────────────────────────────────────────────────────────────────────────────────────────

    /** One cron tick: the next part of the run, for at most $seconds. Never throws. */
    public static function cron(int $seconds = 20): array
    {
        try {
            self::ensureSchema();
            self::recheckOnce();

            return BiSnapshot::tick($seconds, false);
        } catch (\Throwable $e) {
            ModuleLogger::warning('Bi.cron', $e->getMessage(), null);

            return ['error' => $e->getMessage()];
        }
    }

    /**
     * 6.10.31 changed how four checks decide, 6.10.43 how "not billed" decides. Their open findings from the older
     * rule are removed once, so they are not counted as "fixed" when the new rule no longer finds them; the next run
     * finds the true ones again. What staff marked Done or Not a problem stays.
     */
    private static function recheckOnce(): void
    {
        $changed = ['recheck_61031' => ['srv_unbilled', 'srv_after_cancel', 'bill_repeat_credit', 'bill_repeat_payment'], 'recheck_61043' => ['srv_unbilled']];
        foreach ($changed as $done => $kinds) {
            if (self::get($done)) {
                continue;
            }
            Capsule::table(self::FINDINGS)->whereIn('kind', $kinds)->where('state', 'open')->delete();
            foreach ($kinds as $kind) {
                self::set('more:' . $kind, 0);
            }
            self::set('checks_day', '');
            self::set($done, 1);
        }
        if (!self::get('refix_61045')) {
            BiFindings::dropNotFixed();
            self::set('refix_61045', 1);
        }
    }

    public static function monthsOf(string $cycle): int
    {
        // MySQL matches "annually" where a query asks for "Annually", so the same text is accepted here.
        return self::CYCLE_MONTHS[ucwords(strtolower(trim($cycle)), ' -')] ?? 0;
    }

    /**
     * SQL that is true for a transaction row that is a credit or debit note, not money (WHMCS 9 keeps notes in
     * tblaccounts; the rule is BillingTrace::isNote). $a is the table alias, written by our own code only.
     */
    public static function noteSql(string $a): string
    {
        if (self::$noteColumn === null) {
            try {
                self::$noteColumn = Capsule::schema()->hasColumn('tblaccounts', 'billingnoteid');
            } catch (\Throwable $e) {
                self::$noteColumn = false;
            }
        }
        $text = "(COALESCE({$a}.transid, '') = '' AND (COALESCE({$a}.description, '') LIKE 'Applied Credit Note%' OR COALESCE({$a}.description, '') LIKE 'Applied Debit Note%'))";

        return self::$noteColumn ? "(COALESCE({$a}.billingnoteid, 0) > 0 OR {$text})" : $text;
    }

    /** SQL for everything recorded on invoice alias $i: payments less refunds, plus notes. */
    public static function paidSql(string $i = 'i'): string
    {
        return "COALESCE((SELECT SUM(p.amountin - p.amountout) FROM tblaccounts p WHERE p.invoiceid = {$i}.id), 0)";
    }
}
