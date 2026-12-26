<?php

namespace SahdevCloud\Lib;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

use WHMCS\Database\Capsule;

require_once __DIR__ . '/Abis.php';
require_once __DIR__ . '/DiagnosticLock.php';

/**
 * ABIS shelf 1: the one-way copy of WHMCS into the warehouse.
 *
 * Only the columns listed in MAP are copied, so a password, a card, a key or a secret column that a later WHMCS
 * adds is left behind by default. WHMCS tables are only read. A piece of work is "delete ids A..B in the
 * warehouse, insert ids A..B from WHMCS" in one transaction, which also carries changes and deletions; it is
 * done by MySQL itself (INSERT ... SELECT), newest ids first, a part on each cron run, and goes on where it stopped.
 *
 *  fill    the first copy of everything in the chosen range
 *  full    the same again every 7 days (changed and deleted old records), and after a settings change
 *  recent  every night: the last 90 days of the tables that have a time range
 *  whole   every hour: the tables copied in full (clients, services, domains, products...)
 * New records of every table are added on each run in between.
 */
final class AbisCopy
{
    /** Ids per piece. */
    const CHUNK = 2000;
    /** A run that did not move for this long is taken over. */
    const STALE = 3600;

    /**
     * Warehouse table => [WHMCS table, allowed columns, pack, range, indexed columns].
     * range: null = copied in full; ['date' => column] = from the first record inside the chosen range;
     * ['of' => table, 'by' => column] = the records of a table above (replies of the copied tickets).
     * A table named in 'of' stands before the tables that use it.
     */
    const MAP = [
        'currencies' => ['tblcurrencies', ['id', 'code', 'prefix', 'suffix', 'format', 'rate', 'default'], 'core', null, []],
        'clients' => ['tblclients', ['id', 'firstname', 'lastname', 'companyname', 'email', 'city', 'state', 'postcode', 'country', 'currency', 'groupid', 'credit', 'taxexempt', 'datecreated', 'lastlogin', 'status', 'language', 'marketing_emails_opt_in', 'created_at', 'updated_at'], 'core', null, []],
        'contacts' => ['tblcontacts', ['id', 'userid', 'firstname', 'lastname', 'companyname', 'email', 'country', 'subaccount', 'created_at'], 'core', null, ['userid']],
        'product_groups' => ['tblproductgroups', ['id', 'name', 'hidden', 'order'], 'core', null, []],
        'products' => ['tblproducts', ['id', 'type', 'gid', 'name', 'paytype', 'hidden', 'servertype', 'retired', 'stockcontrol', 'qty', 'created_at', 'updated_at'], 'core', null, []],
        'addons' => ['tbladdons', ['id', 'name', 'billingcycle', 'hidden', 'retired'], 'core', null, []],
        'pricing' => ['tblpricing', ['id', 'type', 'currency', 'relid', 'msetupfee', 'qsetupfee', 'ssetupfee', 'asetupfee', 'bsetupfee', 'tsetupfee', 'monthly', 'quarterly', 'semiannually', 'annually', 'biennially', 'triennially'], 'core', null, []],
        'servers' => ['tblservers', ['id', 'name', 'type', 'monthlycost', 'maxaccounts', 'active', 'disabled'], 'core', null, []],
        'services' => ['tblhosting', ['id', 'userid', 'orderid', 'packageid', 'server', 'regdate', 'domain', 'paymentmethod', 'firstpaymentamount', 'amount', 'billingcycle', 'nextduedate', 'nextinvoicedate', 'termination_date', 'completed_date', 'domainstatus', 'username', 'promoid', 'suspendreason', 'diskusage', 'disklimit', 'bwusage', 'bwlimit', 'lastupdate', 'created_at', 'updated_at'], 'core', null, ['userid']],
        'service_addons' => ['tblhostingaddons', ['id', 'orderid', 'hostingid', 'addonid', 'userid', 'name', 'setupfee', 'recurring', 'billingcycle', 'status', 'regdate', 'nextduedate', 'nextinvoicedate', 'termination_date', 'paymentmethod'], 'core', null, ['userid']],
        'domains' => ['tbldomains', ['id', 'userid', 'orderid', 'type', 'registrationdate', 'domain', 'firstpaymentamount', 'recurringamount', 'registrar', 'registrationperiod', 'expirydate', 'status', 'nextduedate', 'nextinvoicedate', 'paymentmethod', 'dnsmanagement', 'emailforwarding', 'idprotection', 'is_premium', 'donotrenew'], 'core', null, ['userid']],
        'cancellations' => ['tblcancelrequests', ['id', 'date', 'relid', 'reason', 'type'], 'core', null, []],
        'upgrades' => ['tblupgrades', ['id', 'userid', 'orderid', 'type', 'date', 'relid', 'originalvalue', 'newvalue', 'amount', 'recurringchange', 'status', 'paid'], 'core', null, []],
        'credits' => ['tblcredit', ['id', 'clientid', 'date', 'description', 'amount', 'relid'], 'core', null, []],
        'orders' => ['tblorders', ['id', 'ordernum', 'userid', 'contactid', 'date', 'promocode', 'promotype', 'promovalue', 'amount', 'paymentmethod', 'invoiceid', 'status'], 'core', ['date' => 'date'], ['userid']],
        'invoices' => ['tblinvoices', ['id', 'userid', 'invoicenum', 'date', 'duedate', 'datepaid', 'last_capture_attempt', 'subtotal', 'credit', 'tax', 'tax2', 'total', 'taxrate', 'taxrate2', 'status', 'paymentmethod', 'created_at', 'updated_at'], 'core', ['date' => 'date'], ['userid']],
        'invoice_items' => ['tblinvoiceitems', ['id', 'invoiceid', 'userid', 'type', 'relid', 'description', 'amount', 'taxed', 'duedate', 'paymentmethod'], 'core', ['of' => 'invoices', 'by' => 'invoiceid'], ['invoiceid']],
        'payments' => ['tblaccounts', ['id', 'userid', 'currency', 'gateway', 'date', 'description', 'amountin', 'fees', 'amountout', 'rate', 'invoiceid', 'refundid'], 'core', ['date' => 'date'], ['userid']],
        'departments' => ['tblticketdepartments', ['id', 'name', 'description', 'hidden', 'order'], 'support', null, []],
        'tickets' => ['tbltickets', ['id', 'tid', 'did', 'userid', 'contactid', 'date', 'title', 'message', 'status', 'urgency', 'admin', 'attachment', 'lastreply', 'flag', 'service', 'merged_ticket_id'], 'support', ['date' => 'date'], ['userid']],
        'replies' => ['tblticketreplies', ['id', 'tid', 'userid', 'contactid', 'date', 'message', 'admin', 'attachment', 'rating'], 'support', ['of' => 'tickets', 'by' => 'tid'], ['tid']],
        'notes' => ['tblticketnotes', ['id', 'ticketid', 'admin', 'date', 'message'], 'support', ['of' => 'tickets', 'by' => 'ticketid'], ['ticketid']],
        'tags' => ['tbltickettags', ['id', 'ticketid', 'tag'], 'support', ['of' => 'tickets', 'by' => 'ticketid'], ['ticketid']],
        'kb_categories' => ['tblknowledgebasecats', ['id', 'parentid', 'name', 'description', 'hidden'], 'support', null, []],
        'kb_articles' => ['tblknowledgebase', ['id', 'title', 'article', 'views', 'votes', 'useful', 'private', 'order', 'parentid', 'language'], 'support', null, []],
        'predefined_categories' => ['tblticketpredefinedcats', ['id', 'parentid', 'name'], 'support', null, []],
        'predefined_replies' => ['tblticketpredefinedreplies', ['id', 'catid', 'name', 'reply'], 'support', null, []],
        'activity' => ['tblactivitylog', ['id', 'date', 'description', 'userid'], 'history', ['date' => 'date'], []],
        // The email log: when, to which client, and the subject. Never the body.
        'emails' => ['tblemails', ['id', 'userid', 'subject', 'date'], 'history', ['date' => 'date'], []],
    ];

    /** Column names that are never copied, whatever a later edit of MAP says (scratch/test_abis.php checks MAP against it). */
    const NEVER = '/pass|secret|securityq|card|cvv|bank|token|accesshash|apikey|api_key|pwreset|authdata|gatewayid|^c$|ipaddress|transid|subscriptionid/i';

    private static $columns = [];

    /** The tables of the packs that are switched on. */
    public static function tables(): array
    {
        $history = Abis::settings()['history'] === 1;

        return array_filter(self::MAP, function ($def) use ($history) { return $def[2] !== 'history' || $history; });
    }

    /**
     * The next part of the copy, for at most $seconds. $force starts a full copy now.
     *
     * @return array{state:string,step:string,percent:int,upto:string}
     */
    public static function tick(int $seconds, bool $force = false): array
    {
        if (Abis::db() === null) {
            return self::state();
        }
        if (!DiagnosticLock::acquire('abis-copy', true)) {
            return ['state' => 'running', 'step' => 'Another run is working', 'percent' => 0, 'upto' => (string) Abis::get('upto', '')];
        }
        try {
            $deadline = microtime(true) + max(1, $seconds);
            self::ensureTables();
            $job = Abis::get('job');
            $working = is_array($job) && empty($job['finished']);
            if (!$working || $force) {
                // New records first: they are few, and the page's "Copied up to" is about them.
                $whole = !$working && self::topUp($deadline);
                $next = self::next($force);
                if ($next !== null && (!$working || $force)) {
                    $job = $next;
                    $working = true;
                    Abis::set('job', $job);
                } elseif ($whole && !empty((array) Abis::get('marks', []))) {
                    Abis::set('upto', date('Y-m-d H:i:s'));
                }
            }
            while ($working && empty($job['finished']) && microtime(true) < $deadline) {
                $job = self::step($job);
                Abis::set('job', $job);
            }

            return self::state();
        } finally {
            DiagnosticLock::release('abis-copy');
        }
    }

    /** For the page: never | running | idle, the step a running copy is at, and the time the copy is complete up to. */
    public static function state(): array
    {
        $job = Abis::get('job');
        $marks = (array) Abis::get('marks', []);
        $running = is_array($job) && empty($job['finished']);
        $percent = 0;
        $step = '';
        if ($running) {
            $count = max(1, count($job['tables']));
            $percent = (int) floor(100 * $job['i'] / $count);
            $step = 'Copying ' . str_replace('_', ' ', (string) ($job['tables'][$job['i']][0] ?? '')) . ' (' . ($job['i'] + 1) . ' of ' . $count . ')';
        }

        return [
            'state' => $running ? 'running' : (empty($marks['fill']) ? 'never' : 'idle'),
            'step' => $step,
            'percent' => $running ? $percent : (empty($marks['fill']) ? 0 : 100),
            'upto' => (string) Abis::get('upto', ''),
            'first' => $running && $job['kind'] === 'fill',
        ];
    }

    /** Rows in each warehouse table, for the status screen. */
    public static function counts(): array
    {
        $out = [];
        foreach (self::tables() as $name => $def) {
            try {
                $out[] = ['table' => $name, 'rows' => (int) Capsule::connection()->selectOne('SELECT COUNT(*) AS n FROM ' . Abis::t($name))->n];
            } catch (\Throwable $e) {
                $out[] = ['table' => $name, 'rows' => 0];
            }
        }

        return $out;
    }

    /** The columns of a warehouse table: the allowed ones this WHMCS has, as they were when the table was made. */
    public static function columns(string $name): array
    {
        if (!isset(self::$columns[$name])) {
            $made = Abis::get('cols:' . $name);
            self::$columns[$name] = is_array($made) ? $made : [];
        }

        return self::$columns[$name];
    }

    public static function reset(): void
    {
        self::$columns = [];
    }

    private static function quoted(array $columns): string
    {
        return '`' . implode('`, `', $columns) . '`';
    }

    /** Makes the warehouse tables that are missing: the allowed columns with WHMCS's own types, and no rows. */
    private static function ensureTables(): void
    {
        $db = Capsule::connection();
        foreach (self::tables() as $name => $def) {
            if (self::columns($name)) {
                continue;
            }
            $have = Capsule::schema()->getColumnListing($def[0]);
            $columns = array_values(array_filter($def[1], function ($c) use ($have) { return in_array($c, $have, true) && !preg_match(self::NEVER, $c); }));
            if (!in_array('id', $columns, true)) {
                continue; // this WHMCS has no such table
            }
            $t = Abis::t($name);
            try {
                $db->statement('CREATE TABLE IF NOT EXISTS ' . $t . ' AS SELECT ' . self::quoted($columns) . ' FROM `' . $def[0] . '` WHERE 1 = 0');
            } catch (\Throwable $e) {
                if (!Abis::mysql()) {
                    throw $e;
                }
                // A server that refuses CREATE ... SELECT (GTID replication): the same shape, then the other columns leave.
                $db->statement('CREATE TABLE IF NOT EXISTS ' . $t . ' LIKE `' . $def[0] . '`');
                $extra = array_diff($have, $columns);
                if ($extra) {
                    $db->statement('ALTER TABLE ' . $t . ' DROP COLUMN `' . implode('`, DROP COLUMN `', $extra) . '`');
                }
            }
            foreach (array_merge(['id'], $def[4]) as $i => $column) {
                if (!in_array($column, $columns, true)) {
                    continue;
                }
                try {
                    $db->statement('CREATE ' . ($i === 0 ? 'UNIQUE ' : '') . 'INDEX `abis_' . $name . '_' . $column . '` ON ' . $t . ' (`' . $column . '`)');
                } catch (\Throwable $e) {
                    // The index is there from an earlier try.
                }
            }
            Abis::set('cols:' . $name, $columns);
            self::$columns[$name] = $columns;
        }
    }

    /** The run that is due, or null. */
    private static function next(bool $force): ?array
    {
        $marks = (array) Abis::get('marks', []);
        $now = time();
        if (empty($marks['fill'])) {
            $kind = 'fill';
        } elseif ($force || ($now - (int) ($marks['full'] ?? 0)) > 7 * 86400) {
            $kind = 'full';
        } elseif ((string) ($marks['recent'] ?? '') !== date('Y-m-d')) {
            $kind = 'recent';
        } elseif (($now - (int) ($marks['whole'] ?? 0)) > 3600) {
            $kind = 'whole';
        } else {
            return null;
        }
        $cutoff = Abis::cutoff();
        $recent = date('Y-m-d', $now - 90 * 86400);
        $tables = [];
        $inRange = []; // table => the first id inside the chosen range
        $inRun = [];   // table => the first id this run copies again (the last 90 days for "recent")
        foreach (self::tables() as $name => $def) {
            $range = $def[3];
            if (!self::columns($name) || ($kind === 'whole' ? $range !== null : ($kind === 'recent' && $range === null))) {
                continue;
            }
            $inRange[$name] = $inRun[$name] = 0;
            $where = '';
            if (isset($range['date'])) {
                $by = '`' . $range['date'] . '` >= ?';
                $inRange[$name] = $inRun[$name] = $cutoff === '' ? 0 : self::firstId($def[0], $by, [$cutoff]);
                if ($kind === 'recent') {
                    $inRun[$name] = self::firstId($def[0], $by, [max($cutoff, $recent)]);
                }
            } elseif (isset($range['of'])) {
                $by = '`' . $range['by'] . '` >= ?';
                $parent = (int) ($inRange[$range['of']] ?? 0);
                $inRange[$name] = $inRun[$name] = $parent > 0 ? self::firstId($def[0], $by, [$parent]) : 0;
                if ($kind === 'recent' && !empty($inRun[$range['of']])) {
                    $inRun[$name] = self::firstId($def[0], $by, [(int) $inRun[$range['of']]]);
                }
                // A new reply on a ticket older than the range has a high id: the range of the parent decides, not the id.
                $where = $parent > 0 ? '`' . $range['by'] . '` >= ' . $parent : '';
            }
            // $trim: this run owns the whole table, so rows below its first id have left the range.
            $tables[] = [$name, $inRun[$name], $where, $kind !== 'recent' && $range !== null];
        }

        return ['kind' => $kind, 'tables' => $tables, 'i' => 0, 'cur' => null, 'started' => $now, 'rows' => 0];
    }

    /** The first id that matches, or one above the last id when nothing does (so nothing is copied). */
    private static function firstId(string $table, string $where, array $bind): int
    {
        $db = Capsule::connection();
        $first = $db->selectOne('SELECT MIN(`id`) AS n FROM `' . $table . '` WHERE ' . $where, $bind)->n;

        return $first !== null ? (int) $first : (int) $db->selectOne('SELECT MAX(`id`) AS n FROM `' . $table . '`')->n + 1;
    }

    /** One piece of one table. */
    private static function step(array $job): array
    {
        if (!isset($job['tables'][$job['i']])) {
            return self::finish($job);
        }
        list($name, $lo, $where, $trim) = $job['tables'][$job['i']];
        $def = self::MAP[$name];
        $db = Capsule::connection();
        $t = Abis::t($name);
        $src = '`' . $def[0] . '`';
        $cur = $job['cur'];
        if ($cur === null) {
            if ($trim && $lo > 0) {
                $db->statement('DELETE FROM ' . $t . ' WHERE `id` < ?', [$lo]);
            }
            $cur = self::top($src, $t, null);
        }
        if ($cur === null || $cur < max(1, $lo)) {
            $job['i']++;
            $job['cur'] = null;

            return isset($job['tables'][$job['i']]) ? $job : self::finish($job);
        }
        $from = max($lo, $cur - self::CHUNK + 1, 1);
        $columns = self::quoted(self::columns($name));
        $db->transaction(function () use ($db, $t, $src, $columns, $from, $cur, $where, &$job) {
            $db->statement('DELETE FROM ' . $t . ' WHERE `id` BETWEEN ? AND ?', [$from, $cur]);
            $job['rows'] += $db->affectingStatement('INSERT INTO ' . $t . ' (' . $columns . ') SELECT ' . $columns . ' FROM ' . $src . ' WHERE `id` BETWEEN ? AND ?' . ($where !== '' ? ' AND ' . $where : ''), [$from, $cur]);
        });
        // The next piece starts at the highest id still below this one, on either side: gaps in the ids cost nothing.
        $job['cur'] = self::top($src, $t, $from);
        if ($job['cur'] === null) {
            $job['cur'] = 0;
        }

        return $job;
    }

    /** The highest id in WHMCS or the warehouse, below $below when given. */
    private static function top(string $src, string $t, ?int $below): ?int
    {
        $db = Capsule::connection();
        $found = null;
        foreach ([$src, $t] as $table) {
            $n = $below === null
                ? $db->selectOne('SELECT MAX(`id`) AS n FROM ' . $table)->n
                : $db->selectOne('SELECT MAX(`id`) AS n FROM ' . $table . ' WHERE `id` < ?', [$below])->n;
            if ($n !== null && ($found === null || (int) $n > $found)) {
                $found = (int) $n;
            }
        }

        return $found;
    }

    private static function finish(array $job): array
    {
        $now = time();
        $marks = (array) Abis::get('marks', []);
        if ($job['kind'] === 'fill' || $job['kind'] === 'full') {
            $marks['fill'] = $marks['fill'] ?? $now;
            $marks['full'] = $now;
            $marks['recent'] = date('Y-m-d', $now);
            $marks['whole'] = $now;
        } elseif ($job['kind'] === 'recent') {
            $marks['recent'] = date('Y-m-d', $now);
        } else {
            $marks['whole'] = $now;
        }
        Abis::set('marks', $marks);
        Abis::set('upto', date('Y-m-d H:i:s', (int) $job['started']));
        Abis::forget('cache:%');
        $job['finished'] = $now;

        return $job;
    }

    /**
     * Adds the records made since the last run to every table that already has rows.
     *
     * @return bool every table was reached in time
     */
    private static function topUp(float $deadline): bool
    {
        if (empty(((array) Abis::get('marks', []))['fill'])) {
            return true; // the first copy brings them
        }
        $db = Capsule::connection();
        foreach (self::tables() as $name => $def) {
            $columns = self::columns($name);
            if (!$columns) {
                continue;
            }
            $t = Abis::t($name);
            $list = self::quoted($columns);
            do {
                if (microtime(true) > $deadline) {
                    return false;
                }
                $max = (int) $db->selectOne('SELECT MAX(`id`) AS n FROM ' . $t)->n;
                $added = $db->affectingStatement('INSERT INTO ' . $t . ' (' . $list . ') SELECT ' . $list . ' FROM `' . $def[0] . '` WHERE `id` > ? AND `id` <= ?', [$max, $max + self::CHUNK]);
                $more = $added > 0 || $db->selectOne('SELECT MAX(`id`) AS n FROM `' . $def[0] . '`')->n > $max + self::CHUNK;
            } while ($more);
        }

        return true;
    }

    /**
     * "Remove now" for a client who asked to be forgotten: their rows leave the warehouse at once (the weekly run
     * would also remove them once WHMCS no longer has the client).
     */
    public static function forgetClient(int $clientId): int
    {
        if ($clientId < 1 || Abis::db() === null) {
            return 0;
        }
        $db = Capsule::connection();
        $n = 0;
        $tickets = Abis::t('tickets');
        foreach (['replies' => 'tid', 'notes' => 'ticketid', 'tags' => 'ticketid', 'cards' => 'id'] as $name => $column) {
            if ($name !== 'cards' && !self::columns($name)) {
                continue;
            }
            try {
                $n += $db->affectingStatement('DELETE FROM ' . Abis::t($name) . ' WHERE `' . $column . '` IN (SELECT `id` FROM ' . $tickets . ' WHERE `userid` = ?)', [$clientId]);
            } catch (\Throwable $e) {
                // No cards table yet.
            }
        }
        foreach (self::MAP as $name => $def) {
            $columns = self::columns($name);
            $by = $name === 'clients' ? 'id' : ($name === 'credits' ? 'clientid' : 'userid');
            if ($columns && in_array($by, $columns, true)) {
                $n += $db->affectingStatement('DELETE FROM ' . Abis::t($name) . ' WHERE `' . $by . '` = ?', [$clientId]);
            }
        }
        Abis::forget('cache:%');

        return $n;
    }
}
