<?php

namespace SahdevCloud\Lib;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

use WHMCS\Database\Capsule;

require_once __DIR__ . '/Abis.php';
require_once __DIR__ . '/AbisCopy.php';

/**
 * ABIS: the size check, and the three ways to get a warehouse.
 *
 *  A  create()  Sahdev creates a new database (works when the WHMCS database user may).
 *  B  connect() the owner made an empty database (cPanel) and gave the WHMCS database user access to it.
 *  C  same()    the tables live inside the WHMCS database under Abis::PREFIX.
 *
 * With A and B both databases are on one MySQL server and one login, so no second connection is opened:
 * tables are addressed as `database`.`table` and MySQL copies the rows itself (INSERT ... SELECT).
 * A database that holds tables which are not ours is refused: the copy deletes and refills its tables.
 */
final class AbisDb
{
    const SYSTEM = ['mysql', 'information_schema', 'performance_schema', 'sys'];

    /** What this WHMCS holds and what ABIS would copy. Free, needs no add-on, copies nothing. */
    public static function size(): array
    {
        $tables = [];
        try {
            if (Abis::mysql()) {
                $rows = Capsule::connection()->select('SELECT table_name AS n, table_rows AS r, data_length + index_length AS b FROM information_schema.TABLES WHERE table_schema = ?', [Capsule::connection()->getDatabaseName()]);
                foreach ($rows as $row) {
                    $tables[(string) $row->n] = ['rows' => (int) $row->r, 'bytes' => (int) $row->b];
                }
            }
        } catch (\Throwable $e) {
            // No right to read the sizes: the counts below still answer.
        }
        $total = 0;
        foreach ($tables as $t) {
            $total += $t['bytes'];
        }
        $packs = ['core' => 0, 'support' => 0, 'history' => 0];
        foreach (AbisCopy::MAP as $def) {
            // The email log is copied without its bodies, which are nearly all of its size.
            $packs[$def[2]] += $def[0] === 'tblemails' ? 0 : ($tables[$def[0]]['bytes'] ?? 0);
        }
        $counts = [];
        foreach (['tblclients' => 'Clients', 'tblhosting' => 'Services', 'tbldomains' => 'Domains', 'tblinvoices' => 'Invoices', 'tblaccounts' => 'Payments', 'tbltickets' => 'Tickets', 'tblticketreplies' => 'Ticket replies'] as $table => $label) {
            $counts[] = ['label' => $label, 'rows' => self::count($table)];
        }
        $ranges = [];
        foreach (Abis::RANGES as $months => $label) {
            $ranges[] = ['months' => $months, 'label' => $label, 'tickets' => self::count('tbltickets', Abis::cutoff($months))];
        }

        return [
            'total_bytes' => $total,
            'table_count' => count($tables),
            'copy_bytes' => $packs['core'] + $packs['support'],
            'history_bytes' => $packs['history'],
            'email_bytes' => $tables['tblemails']['bytes'] ?? 0,
            'counts' => $counts,
            'ranges' => $ranges,
        ];
    }

    private static function count(string $table, string $from = ''): int
    {
        try {
            $q = Capsule::table($table);

            return (int) ($from !== '' ? $q->where('date', '>=', $from) : $q)->count();
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /** A name to offer: the WHMCS database's own name with "_abis" (cPanel keeps the account prefix that way). */
    public static function suggest(): string
    {
        return substr((string) Capsule::connection()->getDatabaseName(), 0, 59) . '_abis';
    }

    /** Way A. */
    public static function create(string $name): array
    {
        if ($refusal = self::refuseName($name)) {
            return self::no($refusal);
        }
        try {
            Capsule::connection()->statement('CREATE DATABASE IF NOT EXISTS `' . $name . '` CHARACTER SET utf8mb4');
        } catch (\Throwable $e) {
            return self::no('MySQL did not let Sahdev create a database. That is normal on cPanel hosts: create an empty database there, add the WHMCS database user to it, and use "I created one".', 'no_create');
        }

        return self::adopt($name);
    }

    /** Way B. */
    public static function connect(string $name): array
    {
        return ($refusal = self::refuseName($name)) ? self::no($refusal) : self::adopt($name);
    }

    /** Way C. */
    public static function same(): array
    {
        if (Abis::db() !== null) {
            return self::no('A warehouse is already set up. Remove it first to move it.');
        }
        Abis::set('db', ['route' => 'same', 'name' => (string) Capsule::connection()->getDatabaseName(), 'at' => time()]);

        return ['status' => 'success'];
    }

    private static function refuseName(string $name): string
    {
        if (Abis::db() !== null) {
            return 'A warehouse is already set up. Remove it first to move it.';
        }
        if (!Abis::validName($name)) {
            return 'A database name has only letters, numbers and underscores, up to 64.';
        }
        if (in_array(strtolower($name), self::SYSTEM, true)) {
            return 'That is a database of MySQL itself.';
        }
        if (strtolower($name) === strtolower((string) Capsule::connection()->getDatabaseName())) {
            return 'That is the WHMCS database. Choose "Inside the WHMCS database" to keep the warehouse there.';
        }

        return '';
    }

    /** Takes a database as the warehouse when it is empty or already ours, and proves the login may write there. */
    private static function adopt(string $name): array
    {
        $db = Capsule::connection();
        try {
            $found = array_map(function ($r) { return strtolower((string) $r->n); }, $db->select('SELECT table_name AS n FROM information_schema.TABLES WHERE table_schema = ?', [$name]));
            $exists = (bool) $db->select('SELECT schema_name AS n FROM information_schema.SCHEMATA WHERE schema_name = ?', [$name]);
        } catch (\Throwable $e) {
            return self::no('The database list could not be read: ' . self::plain($e));
        }
        if (!$exists) {
            return self::no('The WHMCS database user cannot see a database named "' . $name . '". Check the name, and that the user was added to it with all privileges.', 'not_found');
        }
        if ($found && !in_array(Abis::META, $found, true)) {
            return self::no('That database already holds ' . count($found) . ' tables that are not from Sahdev. The warehouse needs an empty database, so nothing of yours can be overwritten.', 'not_empty');
        }
        $meta = '`' . $name . '`.`' . Abis::META . '`';
        try {
            $db->statement('CREATE TABLE IF NOT EXISTS ' . $meta . ' (k VARCHAR(64) NOT NULL PRIMARY KEY, v TEXT NULL)');
            $db->statement('DELETE FROM ' . $meta . " WHERE k = 'made_by'");
            $db->statement('INSERT INTO ' . $meta . " (k, v) VALUES ('made_by', 'Sahdev ABIS')");
        } catch (\Throwable $e) {
            return self::no('The WHMCS database user may not create tables in "' . $name . '". Add the user to that database with all privileges. MySQL said: ' . self::plain($e), 'no_write');
        }
        Abis::set('db', ['route' => 'own', 'name' => $name, 'at' => time()]);

        return ['status' => 'success'];
    }

    /**
     * Removes the warehouse: drops the tables ABIS made (never the database, never another table) and forgets the
     * run state. The settings stay.
     */
    public static function remove(): array
    {
        $db = Abis::db();
        if ($db === null) {
            return ['status' => 'success'];
        }
        $names = array_merge(array_keys(AbisCopy::MAP), ['cards']);
        if ($db['route'] === 'own') {
            $names[] = Abis::META;
        }
        foreach ($names as $name) {
            try {
                Capsule::connection()->statement('DROP TABLE IF EXISTS ' . Abis::t($name));
            } catch (\Throwable $e) {
                return self::no('A table could not be removed: ' . self::plain($e));
            }
        }
        Capsule::table(Abis::KV)->where('k', '!=', 'settings')->delete();
        Abis::reset();

        return ['status' => 'success'];
    }

    private static function no(string $message, string $code = 'refused'): array
    {
        return ['status' => 'error', 'code' => $code, 'message' => $message];
    }

    /** MySQL's own words, without the SQL. */
    private static function plain(\Throwable $e): string
    {
        return mb_substr((string) preg_replace('/\s*\((SQL|Connection):.*$/s', '', $e->getMessage()), 0, 200);
    }
}
