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
        'sys', 'procedure', 'prepare', 'execute', 'user', 'current_user', 'session_user', 'system_user', 'database', 'schema', 'version', 'connection_id', 'uuid', 'table',
        'straight_join', 'recursive'];

    /**
     * Free text that people type secrets into (a password in a ticket, a server login in a staff note, a login
     * name in the activity log). The page needs only "View Business reports", which is not the right to read
     * tickets: a query may count these tables' rows where they are offered, never read this text. The AI's own
     * ticket notes (cards) are the way to ask about what tickets say.
     */
    const HIDDEN_TABLES = ['notes', 'activity'];
    const HIDDEN_COLUMNS = ['message'];

    /** The only functions a query may call. A name before "(" that is neither here nor a keyword refuses the query. */
    const FUNCTIONS = ['count', 'sum', 'avg', 'min', 'max', 'round', 'floor', 'ceil', 'ceiling', 'abs', 'mod', 'power', 'sqrt', 'greatest', 'least', 'coalesce', 'ifnull', 'nullif', 'if',
        'concat', 'concat_ws', 'substr', 'substring', 'left', 'right', 'lower', 'upper', 'trim', 'ltrim', 'rtrim', 'length', 'char_length', 'replace', 'instr', 'locate', 'lpad', 'rpad', 'format',
        'date', 'year', 'month', 'day', 'hour', 'minute', 'week', 'quarter', 'dayofweek', 'dayofmonth', 'dayofyear', 'dayname', 'monthname', 'last_day', 'to_days', 'datediff', 'date_add',
        'date_sub', 'date_format', 'timestampdiff', 'str_to_date', 'now', 'curdate', 'current_date', 'unix_timestamp', 'from_unixtime', 'cast', 'convert', 'group_concat',
        'row_number', 'rank', 'dense_rank', 'lag', 'lead'];
    const KEYWORDS = ['select', 'from', 'join', 'where', 'having', 'on', 'as', 'in', 'exists', 'and', 'or', 'not', 'over', 'using', 'when', 'then', 'else', 'by', 'union', 'all', 'any',
        'distinct', 'between', 'like', 'interval', 'case', 'is'];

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
        // "name" is a text to the guard, but a table name to a server in ANSI_QUOTES mode: there it is refused.
        foreach ($texts as $text) {
            if ($text[0] === '"' && self::ansiQuotes()) {
                return self::no('The query uses double quotes, which this database server reads as a name.');
            }
        }
        $lower = strtolower($bare);
        foreach (self::HIDDEN_COLUMNS as $word) {
            if (preg_match('/\b' . $word . '\b/', $lower)) {
                return self::no('The query reads "' . $word . '": the text of tickets is not open to queries.');
            }
        }
        preg_match_all('/\b([a-z_][a-z0-9_]*)\s*\(/', $lower, $called);
        foreach (array_unique($called[1]) as $word) {
            if (!in_array($word, self::FUNCTIONS, true) && !in_array($word, self::KEYWORDS, true)) {
                return self::no('The query calls "' . $word . '", which is not allowed.');
            }
        }
        foreach (self::DENIED as $word) {
            if (preg_match('/\b' . str_replace(' ', '\s+', preg_quote($word, '/')) . '\b/', $lower)) {
                return self::no('The query uses "' . $word . '", which is not allowed.');
            }
        }
        $allowed = self::tables();
        $real = self::realTables();
        if ($real === null) {
            return self::no('The table names of this database could not be read, so no query is run.');
        }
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
        // The time limit, in the server's own way, for every query (also one that starts with WITH). A server that
        // cannot limit a query's time runs none: the error goes to the caller.
        $before = null;
        if ($mysql && stripos((string) $db->selectOne('SELECT VERSION() AS v')->v, 'maria') !== false) {
            $sql = 'SET STATEMENT max_statement_time=' . self::SECONDS . ' FOR ' . $sql;
        } elseif ($mysql) {
            $before = (int) $db->selectOne('SELECT @@SESSION.max_execution_time AS t')->t;
            $db->statement('SET SESSION max_execution_time = ' . (self::SECONDS * 1000));
        }
        if ($mysql) {
            $db->statement('START TRANSACTION READ ONLY');
        }
        try {
            $rows = $db->select($sql);
        } finally {
            if ($mysql) {
                $db->statement('ROLLBACK');
            }
            if ($before !== null) {
                $db->statement('SET SESSION max_execution_time = ' . $before);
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
            if (!in_array($name, self::HIDDEN_TABLES, true) && AbisCopy::columns($name)) {
                $out[$name] = Abis::t($name);
            }
        }
        if (Abis::get('cards_made')) {
            $out['cards'] = Abis::t('cards');
        }

        return $out;
    }

    /** Whether this server reads "x" as a name (sql_mode ANSI_QUOTES). When that cannot be read: yes. */
    private static function ansiQuotes(): bool
    {
        if (!Abis::mysql()) {
            return false;
        }
        try {
            return stripos((string) Capsule::connection()->selectOne('SELECT @@SESSION.sql_mode AS m')->m, 'ANSI') !== false;
        } catch (\Throwable $e) {
            return true;
        }
    }

    /**
     * Lower-case names of the tables in the WHMCS database, and of every database this login can see: none may
     * appear in a query. Null when they cannot be read: check() then lets nothing through.
     */
    private static function realTables(): ?array
    {
        $out = [];
        $db = Capsule::connection();
        try {
            $rows = Abis::mysql() ? $db->select('SELECT table_name AS n FROM information_schema.TABLES WHERE table_schema = ?', [$db->getDatabaseName()]) : $db->select("SELECT name AS n FROM sqlite_master WHERE type = 'table'");
            foreach ($rows as $row) {
                $out[strtolower((string) $row->n)] = true;
            }
            // A query can then name no table outside the warehouse, in any database.
            foreach (Abis::mysql() ? $db->select('SELECT schema_name AS n FROM information_schema.SCHEMATA') : [] as $row) {
                $out[strtolower((string) $row->n)] = true;
            }
        } catch (\Throwable $e) {
            return null;
        }
        if (!$out) {
            return null;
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
