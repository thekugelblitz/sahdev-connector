<?php

namespace SahdevCloud\Lib;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

use WHMCS\Database\Capsule;

require_once __DIR__ . '/Abis.php';
require_once __DIR__ . '/AbisCopy.php';

/**
 * ABIS: the guard between a query the AI wrote and the database.
 *
 * The AI sees only the warehouse's table and column names (never a row) and writes one SELECT with the short
 * names (tickets, clients...). check() lets through a single read-only statement that names nothing but warehouse
 * tables, and puts the real table names in. run() then executes it inside a read-only transaction with a time
 * and a row limit. The WHMCS login can also read the WHMCS tables themselves, so the guard is strict on names:
 * any word that is a real table of the WHMCS database, a database name or a system schema refuses the query.
 */
final class AbisGuard
{
    const ROWS = 200;
    const SECONDS = 8;

    /** Words that have no place in a question's query: writes, files, locks, waits, other schemas, server facts. */
    const DENIED = ['insert', 'update', 'delete', 'replace into', 'drop', 'alter', 'create', 'truncate', 'rename', 'grant', 'revoke', 'call', 'handler', 'load', 'set', 'show', 'describe',
        'explain', 'use', 'lock', 'unlock', 'into', 'outfile', 'dumpfile', 'load_file', 'sleep', 'benchmark', 'get_lock', 'release_lock', 'information_schema', 'mysql', 'performance_schema',
        'sys', 'procedure', 'prepare', 'execute', 'user', 'current_user', 'session_user', 'system_user', 'database', 'schema', 'version', 'connection_id', 'uuid', 'table'];

    /**
     * @return array{ok:bool,sql?:string,why?:string} sql has the real table names and a row limit
     */
    public static function check(string $sql): array
    {
        $sql = trim(rtrim(trim($sql), ';'));
        if ($sql === '' || strlen($sql) > 4000) {
            return self::no('The query is empty or too long.');
        }
        // Text in quotes is set aside first: a word inside a value is not a table or a command.
        $texts = [];
        $bare = preg_replace_callback('/\'(?:[^\'\\\\]|\\\\.|\'\')*\'|"(?:[^"\\\\]|\\\\.|"")*"/s', function ($m) use (&$texts) {
            $texts[] = $m[0];

            return ' __abis_text_' . (count($texts) - 1) . '__ ';
        }, $sql);
        if ($bare === null || strpos($bare, "'") !== false || strpos($bare, '"') !== false) {
            return self::no('The query has an open quote.');
        }
        if (preg_match('/;|--|#|\/\*|`|@|\\\\/', $bare)) {
            return self::no('The query holds a second statement, a comment, a variable or a quoted name.');
        }
        if (!preg_match('/^\s*(select|with)\b/i', $bare)) {
            return self::no('Only a SELECT is allowed.');
        }
        $lower = strtolower($bare);
        foreach (self::DENIED as $word) {
            if (preg_match('/\b' . str_replace(' ', '\s+', preg_quote($word, '/')) . '\b/', $lower)) {
                return self::no('The query uses "' . $word . '", which is not allowed.');
            }
        }
        $allowed = self::tables();
        $real = self::realTables();
        foreach (array_unique(preg_split('/[^a-z0-9_]+/', $lower, -1, PREG_SPLIT_NO_EMPTY)) as $word) {
            if (isset($real[$word]) || strpos($word, 'tbl') === 0 || strpos($word, 'mod_') === 0) {
                return self::no('The query names "' . $word . '", which is not a warehouse table.');
            }
        }
        // Every table reference follows FROM or JOIN (a comma join is refused: the AI is told to write JOIN).
        // A name the query itself defines with "name AS (" (WITH ...) is its own and stays as written.
        preg_match_all('/\b([a-z_][a-z0-9_]*)\s+as\s*\(/i', $bare, $own);
        $own = array_flip(array_map('strtolower', $own[1]));
        $missing = '';
        $out = preg_replace_callback('/\b(from|join)(\s+)([a-z_][a-z0-9_]*)/i', function ($m) use ($allowed, $own, &$missing) {
            $name = strtolower($m[3]);
            if (isset($own[$name]) && !isset($allowed[$name])) {
                return $m[0];
            }
            if (!isset($allowed[$name])) {
                $missing = $missing !== '' ? $missing : $name;

                return $m[0];
            }

            return $m[1] . $m[2] . $allowed[$name];
        }, $bare);
        if ($missing !== '') {
            return self::no('The query reads "' . $missing . '", which is not a warehouse table.');
        }
        if (preg_match('/\b(from|join)\s+[^(\s][^\s]*\s*(?:(?:as\s+)?[a-z_][a-z0-9_]*\s*)?,/i', $bare)) {
            return self::no('The query joins tables with a comma. It must use JOIN.');
        }
        if (preg_match('/\blimit\s+\d+\s*,/i', (string) $out)) {
            return self::no('The query must write its limit as LIMIT n.');
        }
        // At most ROWS rows come back, whatever the query asks for.
        $out = preg_replace_callback('/\blimit\s+(\d+)(\s+offset\s+\d+)?\s*$/i', function ($m) {
            return 'LIMIT ' . min(self::ROWS, (int) $m[1]) . ($m[2] ?? '');
        }, (string) $out, 1, $limited);
        if (!$limited) {
            $out .= ' LIMIT ' . self::ROWS;
        }
        $out = preg_replace_callback('/ __abis_text_(\d+)__ /', function ($m) use ($texts) { return $texts[(int) $m[1]]; }, $out);

        return ['ok' => true, 'sql' => trim((string) $out)];
    }

    /**
     * Runs a checked query. Nothing can be written: the transaction is read-only and is rolled back.
     *
     * @return array{cols:string[],rows:array<int,array<int,mixed>>,more:bool}
     */
    public static function run(string $sql): array
    {
        $db = Capsule::connection();
        $mysql = Abis::mysql();
        $maria = false;
        if ($mysql) {
            try {
                $maria = stripos((string) $db->selectOne('SELECT VERSION() AS v')->v, 'maria') !== false;
            } catch (\Throwable $e) {
                // Unknown server: the query runs without a time limit hint.
            }
        }
        // The time limit, in the server's own way. A server that knows neither runs the plain query.
        $timed = $maria ? 'SET STATEMENT max_statement_time=' . self::SECONDS . ' FOR ' . $sql : preg_replace('/^\s*select\b/i', 'SELECT /*+ MAX_EXECUTION_TIME(' . (self::SECONDS * 1000) . ') */', $sql, 1);
        if ($mysql) {
            $db->statement('START TRANSACTION READ ONLY');
        }
        try {
            try {
                $rows = $db->select($mysql ? $timed : $sql);
            } catch (\Throwable $e) {
                if (!$mysql || stripos($e->getMessage(), 'syntax') === false) {
                    throw $e;
                }
                $rows = $db->select($sql);
            }
        } finally {
            if ($mysql) {
                $db->statement('ROLLBACK');
            }
        }
        $cols = $rows ? array_keys((array) $rows[0]) : [];
        $out = [];
        foreach (array_slice($rows, 0, self::ROWS) as $row) {
            $out[] = array_map(function ($v) { return is_string($v) ? mb_substr($v, 0, 300) : $v; }, array_values((array) $row));
        }

        return ['cols' => $cols, 'rows' => $out, 'more' => count($rows) >= self::ROWS];
    }

    /** Short name => real, quoted name, for the warehouse tables that exist. */
    public static function tables(): array
    {
        $out = [];
        foreach (array_keys(AbisCopy::tables()) as $name) {
            if (AbisCopy::columns($name)) {
                $out[$name] = Abis::t($name);
            }
        }
        if (Abis::get('cards_made')) {
            $out['cards'] = Abis::t('cards');
        }

        return $out;
    }

    /** Lower-case names of the tables in the WHMCS database, and of both databases: none may appear in a query. */
    private static function realTables(): array
    {
        $out = [];
        $db = Capsule::connection();
        try {
            $rows = Abis::mysql() ? $db->select('SELECT table_name AS n FROM information_schema.TABLES WHERE table_schema = ?', [$db->getDatabaseName()]) : $db->select("SELECT name AS n FROM sqlite_master WHERE type = 'table'");
            foreach ($rows as $row) {
                $out[strtolower((string) $row->n)] = true;
            }
        } catch (\Throwable $e) {
            // The prefix rules in check() still hold.
        }
        try {
            // Every database this login can see: a query can then name no table outside the warehouse, in any of them.
            foreach (Abis::mysql() ? $db->select('SELECT schema_name AS n FROM information_schema.SCHEMATA') : [] as $row) {
                $out[strtolower((string) $row->n)] = true;
            }
        } catch (\Throwable $e) {
            // As above.
        }
        $out[strtolower((string) $db->getDatabaseName())] = true;
        $warehouse = Abis::db();
        if ($warehouse !== null) {
            $out[strtolower((string) $warehouse['name'])] = true;
        }
        unset($out['']);

        return $out;
    }

    private static function no(string $why): array
    {
        return ['ok' => false, 'why' => $why];
    }
}
