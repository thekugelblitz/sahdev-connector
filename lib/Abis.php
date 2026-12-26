<?php

namespace SahdevCloud\Lib;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

use WHMCS\Database\Capsule;

/**
 * Advance Business Intelligence Suite (ABIS): the shared pieces. A second set of tables, "the warehouse", holds a
 * one-way copy of this WHMCS: in a database of its own on the same MySQL server, or under a prefix inside the
 * WHMCS database. Everything in ABIS reads the warehouse; nothing is ever written back to a WHMCS table.
 *
 * Three shelves: the copy (AbisCopy), the dashboards computed from it (AbisFacts) and one short AI note per
 * ticket, the "cards" (AbisCards). This file keeps the add-on switch, the settings, the small key-value store
 * (which stays in the WHMCS database, so it is there before a warehouse is) and the table names.
 */
final class Abis
{
    const KV = 'tblsahdevcli_abis_kv';
    /** Warehouse tables inside the WHMCS database carry this prefix. In a database of their own they have plain names. */
    const PREFIX = 'tblsahdevcli_abis_';
    /** The table that marks a database as ours: a database with other tables and without this one is never touched. */
    const META = 'abis_meta';

    /** Months of tickets, invoices, orders and logs to copy; 0 is everything. */
    const RANGES = [12 => 'Last 12 months', 36 => 'Last 3 years', 0 => 'Everything'];

    const DEFAULTS = [
        'months' => 12,
        'history' => 0,      // the optional History pack: activity log, and the email log without bodies
        'ask_sql' => 1,      // Ask may run a read-only query the AI wrote, after AbisGuard checked it
        'ask_per_day' => 50,
    ];

    private static $ready = false;
    private static $kv = [];

    public static function ensureSchema(): void
    {
        if (self::$ready) {
            return;
        }
        try {
            $schema = Capsule::schema();
            if (!$schema->hasTable(self::KV)) {
                $schema->create(self::KV, function ($t) {
                    $t->engine = 'InnoDB';
                    $t->string('k', 64)->primary();
                    $t->longText('v')->nullable();
                    $t->dateTime('updated_at')->nullable();
                });
            }
            self::$ready = true;
        } catch (\Throwable $e) {
            // The admin area keeps working; the page says the table is missing.
        }
    }

    /** The paid add-on is on for this WHMCS (Sahdev Cloud sets the column). The size check needs no add-on. */
    public static function unlocked(): bool
    {
        try {
            return (int) Capsule::table('tblsahdevcli_settings')->value('abis') === 1;
        } catch (\Throwable $e) {
            return false; // column missing: not migrated yet
        }
    }

    // ── Small key-value store (where the warehouse is, run state, settings, cached answers) ───────────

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

    public static function forget(string $like): void
    {
        Capsule::table(self::KV)->where('k', 'like', $like)->delete();
        self::$kv = [];
    }

    /** A heavy answer kept for $seconds. */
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

    /** For tests. */
    public static function reset(): void
    {
        self::$kv = [];
        self::$ready = false;
    }

    public static function settings(): array
    {
        $s = array_merge(self::DEFAULTS, array_intersect_key((array) self::get('settings', []), self::DEFAULTS));
        $s['months'] = array_key_exists((int) $s['months'], self::RANGES) ? (int) $s['months'] : 12;
        foreach (['history', 'ask_sql'] as $flag) {
            $s[$flag] = empty($s[$flag]) ? 0 : 1;
        }
        $s['ask_per_day'] = max(0, min(500, (int) $s['ask_per_day']));

        return $s;
    }

    public static function saveSettings(array $values): void
    {
        $before = self::settings();
        self::set('settings', array_intersect_key($values, self::DEFAULTS) + (array) self::get('settings', []));
        $after = self::settings();
        if ($after['months'] !== $before['months'] || $after['history'] !== $before['history']) {
            // Another range or pack: the next run copies everything again and drops what is outside the range.
            $marks = (array) self::get('marks', []);
            $marks['full'] = 0;
            self::set('marks', $marks);
        }
    }

    // ── Where the warehouse is ──────────────────────────────────────────────────────────────

    /** ['route' => own|same, 'name' => database name] or null while no warehouse is set up. */
    public static function db(): ?array
    {
        $db = self::get('db');

        return is_array($db) && isset($db['route'], $db['name']) ? $db : null;
    }

    public static function validName(string $name): bool
    {
        return (bool) preg_match('/^[A-Za-z0-9_]{1,64}$/', $name);
    }

    /**
     * A warehouse table's name, quoted, for raw SQL. Table names come from AbisCopy::MAP and this class only, and
     * the database name was checked with validName() when it was saved.
     *
     * @throws \RuntimeException while no warehouse is set up
     */
    public static function t(string $name): string
    {
        $db = self::db();
        $own = $db !== null && $db['route'] === 'own';
        if ($db === null || ($own && !self::validName((string) $db['name'])) || !preg_match('/^[a-z_]{1,40}$/', $name)) {
            throw new \RuntimeException('The warehouse is not set up yet.');
        }

        return $own ? '`' . $db['name'] . '`.`' . $name . '`' : '`' . self::PREFIX . $name . '`';
    }

    public static function mysql(): bool
    {
        return Capsule::connection()->getDriverName() === 'mysql';
    }

    /** The first day of the chosen range, or '' for everything. */
    public static function cutoff(?int $months = null): string
    {
        $months = $months === null ? self::settings()['months'] : $months;

        return $months > 0 ? date('Y-m-d', strtotime('-' . $months . ' months')) : '';
    }

    // ── Cron ────────────────────────────────────────────────────────────────────────────────

    /** hooks.php: a part of the copy on each run, then tickets for the AI to read. */
    public static function cron(int $seconds = 15): array
    {
        try {
            self::ensureSchema();
            if (!self::unlocked() || self::db() === null) {
                return ['skipped' => true];
            }
            require_once __DIR__ . '/AbisCopy.php';
            require_once __DIR__ . '/AbisCards.php';
            $copy = AbisCopy::tick($seconds);
            $cards = AbisCards::tick(max(5, (int) ($seconds / 2)));

            return ['copy' => $copy, 'cards' => $cards];
        } catch (\Throwable $e) {
            ModuleLogger::warning('Abis.cron', $e->getMessage(), null);

            return ['error' => $e->getMessage()];
        }
    }
}
