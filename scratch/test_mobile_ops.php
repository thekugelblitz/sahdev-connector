<?php
/**
 * Offline regression for MobileOpsService (staff app: dashboard, orders, domains, search,
 * invoice payments/credit, service module commands). Real SQL on in-memory SQLite through a
 * small Capsule shim; localAPI is recorded and answered from a script.
 *
 *   php scratch/test_mobile_ops.php
 */

namespace WHMCS\Database {
    class Capsule
    {
        public static $db;
        public static function table($table) { return new Query($table); }
        public static function raw($sql) { return new Raw($sql); }
    }
    class Raw
    {
        public $sql;
        public function __construct($sql) { $this->sql = $sql; }
        public function __toString() { return $this->sql; }
    }
    class Query
    {
        private $from;
        private $joins = '';
        private $wheres = [];
        private $bindings = [];
        private $order = '';
        private $limit = null;
        private $offset = 0;

        public function __construct($table) { $this->from = self::name($table); }
        private static function name($t) { return preg_replace('/\s+as\s+/i', ' AS ', $t); }
        private static function col($c) { return $c instanceof Raw ? (string) $c : preg_replace('/^(\w+\.)?(order|default)$/', '$1`$2`', preg_replace('/\s+as\s+/i', ' AS ', $c)); }

        public function leftJoin($table, $a, $op, $b) { $this->joins .= ' LEFT JOIN ' . self::name($table) . " ON {$a} {$op} {$b}"; return $this; }

        public function where($col, $op = null, $val = null, $bool = 'AND')
        {
            if ($col instanceof \Closure) {
                $sub = new self('x');
                $col($sub);
                if ($sub->wheres) {
                    $this->add($bool, '(' . $sub->conditions() . ')', $sub->bindings);
                }
                return $this;
            }
            if (func_num_args() === 2) { $val = $op; $op = '='; }
            $op = strtoupper($op);
            $this->add($bool, self::col($col) . " {$op} ?" . ($op === 'LIKE' ? " ESCAPE '\\'" : ''), [$val]);
            return $this;
        }
        public function orWhere($col, $op = null, $val = null)
        {
            if (func_num_args() === 2) { $val = $op; $op = '='; }
            return $col instanceof \Closure ? $this->where($col, null, null, 'OR') : $this->where($col, $op, $val, 'OR');
        }
        public function whereIn($col, $vals)
        {
            $vals = array_values($vals);
            $this->add('AND', $vals ? self::col($col) . ' IN (' . implode(',', array_fill(0, count($vals), '?')) . ')' : '0 = 1', $vals);
            return $this;
        }
        private function add($bool, $sql, $bindings)
        {
            $this->wheres[] = [$bool, $sql];
            foreach ($bindings as $b) { $this->bindings[] = is_bool($b) ? (int) $b : $b; }
        }
        private function conditions()
        {
            $sql = '';
            foreach ($this->wheres as $i => [$bool, $clause]) { $sql .= ($i ? " {$bool} " : '') . $clause; }
            return $sql;
        }
        public function orderBy($c, $d = 'asc') { $this->order = ' ORDER BY ' . self::col($c) . ' ' . $d; return $this; }
        public function limit($n) { $this->limit = $n; return $this; }
        public function offset($n) { $this->offset = $n; return $this; }

        private function base() { return ' FROM ' . $this->from . $this->joins . ($this->wheres ? ' WHERE ' . $this->conditions() : ''); }
        private function run($sql) { $q = Capsule::$db->prepare($sql); $q->execute($this->bindings); return $q; }

        public function get($cols = ['*'])
        {
            $sql = 'SELECT ' . implode(', ', array_map([self::class, 'col'], (array) $cols)) . $this->base() . $this->order
                . ($this->limit !== null ? ' LIMIT ' . (int) $this->limit . ' OFFSET ' . (int) $this->offset : '');
            return $this->run($sql)->fetchAll(\PDO::FETCH_OBJ);
        }
        public function first($cols = ['*']) { $this->limit = 1; $rows = $this->get($cols); return $rows[0] ?? null; }
        public function value($col) { $r = $this->first([$col]); $k = preg_replace('/^.*\./', '', $col); return $r ? $r->$k : null; }
        public function exists() { return $this->first() !== null; }
        public function count() { return (int) $this->run('SELECT COUNT(*)' . $this->base())->fetchColumn(); }
        public function sum($expr) { return (float) $this->run('SELECT SUM(' . self::col($expr) . ')' . $this->base())->fetchColumn(); }
    }
}

namespace SahdevCloud\Lib {
    class PermissionService
    {
        const PERM_OPS_EXECUTE = 'ops_execute';
        public static $granted = ['ops_execute' => true];
        public static function hasPermission(int $adminId, string $perm): bool { return !empty(self::$granted[$perm]); }
    }
    class ModuleLogger
    {
        public static $lines = [];
        public static function error($s, $m) { self::$lines[] = "E {$s}: {$m}"; }
        public static function warning($s, $m) { self::$lines[] = "W {$s}: {$m}"; }
    }
}

namespace {
    define('WHMCS', true);

    $GLOBALS['api_calls'] = [];
    $GLOBALS['api_answers'] = [];
    $GLOBALS['activity'] = [];
    $GLOBALS['perms'] = [];

    function localAPI($command, $params = [], $admin = '')
    {
        $GLOBALS['api_calls'][] = [$command, $params, $admin];
        if ($command === 'GetAdminDetails') {
            return $GLOBALS['perms'] === null ? ['result' => 'error', 'message' => 'no admin'] : ['result' => 'success', 'allowedpermissions' => implode(',', $GLOBALS['perms'])];
        }
        $answer = $GLOBALS['api_answers'][$command] ?? ['result' => 'success'];
        if ($command === 'AcceptOrder' && ($answer['result'] ?? '') === 'success') {
            \WHMCS\Database\Capsule::$db->exec("UPDATE tblorders SET status = 'Active' WHERE id = " . (int) $params['orderid']);
        }
        if ($command === 'AddInvoicePayment' && ($answer['result'] ?? '') === 'success') {
            $q = \WHMCS\Database\Capsule::$db->prepare('INSERT INTO tblaccounts (userid, date, amountin, fees, amountout, rate, invoiceid) VALUES (1, ?, ?, 0, 0, 1, ?)');
            $q->execute([date('Y-m-d H:i:s'), $params['amount'], $params['invoiceid']]);
        }
        if ($command === 'ModuleSuspend' && ($answer['result'] ?? '') === 'success') {
            \WHMCS\Database\Capsule::$db->exec("UPDATE tblhosting SET domainstatus = 'Suspended' WHERE id = " . (int) $params['serviceid']);
        }
        return $answer;
    }
    function logActivity($msg, $userId = 0) { $GLOBALS['activity'][] = [$msg, $userId]; }

    $failures = 0;
    $passes = 0;
    function check($cond, string $label): void
    {
        global $failures, $passes;
        if ($cond) { $passes++; echo "  [PASS] {$label}\n"; } else { $failures++; echo "  [FAIL] {$label}\n"; }
    }
    function calls(string $command): array
    {
        return array_values(array_filter($GLOBALS['api_calls'], function ($c) use ($command) { return $c[0] === $command; }));
    }
    function run(string $action, array $in = [], string $method = 'GET'): array
    {
        $_SERVER['REQUEST_METHOD'] = $method;
        return \SahdevCloud\Lib\MobileOpsService::handle($action, 1, $in);
    }
    function reset_perms(array $names): void
    {
        $GLOBALS['perms'] = $names;
        $r = new ReflectionProperty(\SahdevCloud\Lib\MobileOpsService::class, 'permCache');
        $r->setAccessible(true);
        $r->setValue(null, []);
    }

    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    \WHMCS\Database\Capsule::$db = $pdo;
    $today = date('Y-m-d');
    $in = function ($days) { return date('Y-m-d', strtotime(($days >= 0 ? '+' : '') . $days . ' days')); };
    foreach ([
        'CREATE TABLE tbladmins (id INTEGER PRIMARY KEY, username TEXT, firstname TEXT, lastname TEXT, disabled INT DEFAULT 0, supportdepts TEXT DEFAULT "")',
        'CREATE TABLE tbladminlog (id INTEGER PRIMARY KEY, adminusername TEXT, lastvisit TEXT)',
        'CREATE TABLE tblsahdevcli_mobile_tokens (id INTEGER PRIMARY KEY, admin_id INT, is_revoked INT DEFAULT 0, last_active_at TEXT)',
        'CREATE TABLE tblcurrencies (id INTEGER PRIMARY KEY, code TEXT, prefix TEXT, suffix TEXT, `default` INT)',
        'CREATE TABLE tblclients (id INTEGER PRIMARY KEY, firstname TEXT, lastname TEXT, companyname TEXT, email TEXT, status TEXT, credit REAL DEFAULT 0, currency INT DEFAULT 1)',
        'CREATE TABLE tblaccounts (id INTEGER PRIMARY KEY, userid INT, date TEXT, amountin REAL, fees REAL, amountout REAL, rate REAL, invoiceid INT DEFAULT 0)',
        'CREATE TABLE tblorders (id INTEGER PRIMARY KEY, ordernum TEXT, userid INT, date TEXT, amount REAL, status TEXT, paymentmethod TEXT, invoiceid INT, promocode TEXT, ipaddress TEXT, fraudmodule TEXT, fraudoutput TEXT, notes TEXT)',
        'CREATE TABLE tblinvoices (id INTEGER PRIMARY KEY, invoicenum TEXT, userid INT, duedate TEXT, total REAL, status TEXT, paymentmethod TEXT)',
        'CREATE TABLE tbltickets (id INTEGER PRIMARY KEY, tid TEXT, did INT, title TEXT, status TEXT, merged_ticket_id INT DEFAULT 0)',
        'CREATE TABLE tblticketstatuses (id INTEGER PRIMARY KEY, title TEXT, showawaiting INT)',
        'CREATE TABLE tbldomains (id INTEGER PRIMARY KEY, userid INT, orderid INT, type TEXT, domain TEXT, status TEXT, registrationdate TEXT, expirydate TEXT, nextduedate TEXT, registrar TEXT, registrationperiod INT, firstpaymentamount REAL, recurringamount REAL, donotrenew INT DEFAULT 0, idprotection INT DEFAULT 0, dnsmanagement INT DEFAULT 0)',
        'CREATE TABLE tblproductgroups (id INTEGER PRIMARY KEY, name TEXT)',
        'CREATE TABLE tblproducts (id INTEGER PRIMARY KEY, gid INT, name TEXT, servertype TEXT, retired INT DEFAULT 0, `order` INT DEFAULT 0)',
        'CREATE TABLE tblservers (id INTEGER PRIMARY KEY, name TEXT, hostname TEXT DEFAULT "", type TEXT DEFAULT "cpanel", disabled INT DEFAULT 0)',
        'CREATE TABLE tblhosting (id INTEGER PRIMARY KEY, userid INT, orderid INT, packageid INT, server INT, domain TEXT, username TEXT, dedicatedip TEXT, billingcycle TEXT, nextduedate TEXT, amount REAL, firstpaymentamount REAL, domainstatus TEXT, regdate TEXT DEFAULT "2026-01-01", paymentmethod TEXT DEFAULT "paypal", notes TEXT DEFAULT "", assignedips TEXT DEFAULT "", overideautosuspend INT DEFAULT 0, overidesuspenduntil TEXT DEFAULT "0000-00-00")',
        'CREATE TABLE tblhostingaddons (id INTEGER PRIMARY KEY, orderid INT, addonid INT, name TEXT, setupfee REAL, recurring REAL, status TEXT)',
        'CREATE TABLE tbladdons (id INTEGER PRIMARY KEY, name TEXT)',
        'CREATE TABLE tblpaymentgateways (id INTEGER PRIMARY KEY, gateway TEXT, setting TEXT, value TEXT, `order` INT DEFAULT 0)',
    ] as $ddl) {
        $pdo->exec($ddl);
    }
    $now = date('Y-m-d H:i:s');
    $old = date('Y-m-d H:i:s', time() - 7200);
    foreach ([
        "INSERT INTO tbladmins VALUES (1, 'alice', 'Alice', 'Admin', 0, '1'), (2, 'bob', 'Bob', 'Billing', 0, ''), (3, 'carol', 'Carol', 'Gone', 1, '')",
        "INSERT INTO tbladminlog (adminusername, lastvisit) VALUES ('alice', '{$now}'), ('carol', '{$old}')",
        "INSERT INTO tblsahdevcli_mobile_tokens (admin_id, last_active_at) VALUES (2, '{$now}')",
        "INSERT INTO tblcurrencies VALUES (1, 'USD', '$', ' USD', 1), (2, 'EUR', '€', ' EUR', 0)",
        "INSERT INTO tblclients VALUES (1, 'Ann', 'Lee', '', 'ann@example.com', 'Active', 20, 1), (2, 'Raj', 'Patel', 'Patel Hosting', 'raj@example.com', 'Active', 0, 2), (3, 'Joe', '100%Real', '', 'joe@example.com', 'Active', 0, 1)",
        "INSERT INTO tblaccounts (userid, date, amountin, fees, amountout, rate, invoiceid) VALUES (1, '{$today} 09:00:00', 100, 2, 0, 1, 0), (2, '{$today} 10:00:00', 50, 0, 0, 0.5, 0), (1, '" . date('Y-m-01') . " 00:00:01', 10, 0, 0, 1, 0)",
        "INSERT INTO tblorders VALUES (1, '1111', 1, '{$today}', 30, 'Pending', 'paypal', 1, '', '1.2.3.4', 'maxmind', 'Risk: 0.1', ''), (2, '2222', 2, '{$today}', 40, 'Active', 'stripe', 2, '', '', '', '', ''), (3, '3333', 1, '{$today}', 5, 'Pending', 'paypal', 0, '', '', '', '', '')",
        "INSERT INTO tblinvoices VALUES (1, '', 1, '" . $in(-3) . "', 30, 'Unpaid', 'paypal'), (2, 'INV-2', 2, '" . $in(5) . "', 40, 'Paid', 'stripe'), (3, '', 1, '" . $in(-1) . "', 12.5, 'Cancelled', 'paypal')",
        "INSERT INTO tbltickets VALUES (1, 'ABC-1', 1, 'Site down', 'Open', 0), (2, 'ABC-2', 2, 'Billing q', 'Customer-Reply', 0), (3, 'ABC-3', 1, 'Merged', 'Open', 1), (4, 'ABC-4', 1, 'Answered', 'Answered', 0)",
        "INSERT INTO tblticketstatuses VALUES (1, 'Open', 1), (2, 'Customer-Reply', 1), (3, 'Answered', 0)",
        "INSERT INTO tbldomains VALUES (1, 1, 1, 'Register', 'soon.com', 'Active', '2025-01-01', '" . $in(10) . "', '" . $in(10) . "', 'enom', 1, 12, 12, 0, 1, 0), (2, 2, 2, 'Transfer', 'later.net', 'Active', '2025-01-01', '" . $in(200) . "', '" . $in(200) . "', 'enom', 1, 9, 9, 1, 0, 0), (3, 1, 0, 'Register', 'lapsed.org', 'Expired', '2024-01-01', '" . $in(-20) . "', '" . $in(-20) . "', '', 1, 9, 9, 0, 0, 0)",
        "INSERT INTO tblproductgroups VALUES (1, 'Shared')",
        "INSERT INTO tblproducts VALUES (1, 1, 'Starter', 'cpanel', 0, 1), (2, 1, 'Pro', 'cpanel', 0, 2), (3, 1, 'Old', 'cpanel', 1, 3), (4, 1, 'Plesk Pro', 'plesk', 0, 4), (5, 0, 'Manual', '', 0, 5)",
        "INSERT INTO tblservers (id, name) VALUES (1, 'web01')",
        "INSERT INTO tblhosting (id, userid, orderid, packageid, server, domain, username, dedicatedip, billingcycle, nextduedate, amount, firstpaymentamount, domainstatus) VALUES (1, 1, 1, 1, 1, 'ann.com', 'annuser', '10.0.0.1', 'Monthly', '" . $in(20) . "', 10, 10, 'Active'), (2, 2, 2, 1, 1, 'raj.com', 'rajuser', '', 'Annually', '" . $in(20) . "', 99, 99, 'Pending'), (3, 1, 0, 5, 0, 'manual.com', '', '', 'Monthly', '" . $in(20) . "', 1, 1, 'Active')",
        "INSERT INTO tblhostingaddons VALUES (1, 1, 7, '', 1, 2, 'Pending')",
        "INSERT INTO tbladdons VALUES (7, 'SSL')",
        "INSERT INTO tblpaymentgateways (gateway, setting, value, `order`) VALUES ('paypal', 'name', 'PayPal', 2), ('paypal', 'type', 'Invoices', 0), ('banktransfer', 'name', 'Bank Transfer', 1)",
    ] as $sql) {
        $pdo->exec($sql);
    }

    require_once __DIR__ . '/../lib/MobileOpsService.php';

    $all = [
        'Main Homepage', 'View Income Totals', 'View Orders', 'View Order Details', 'List Domains', 'View Clients Domains',
        'Perform Registrar Operations', 'List Clients', 'List Services', 'View Clients Products/Services', 'Edit Clients Products/Services',
        'Perform Server Operations', 'List Invoices', 'Manage Invoice', 'Add Transaction', 'Manage Credits', 'List Support Tickets',
    ];

    echo "=== MOBILE OPS (staff app WHMCS parity) ===\n\n";

    echo "[1/9] Permissions fail closed...\n";
    reset_perms([]);
    $GLOBALS['perms'] = null;
    $r = run('mobile_orders');
    check($r['status'] === 'error' && $r['error_code'] === 'forbidden' && $r['missing_permissions'] === ['View Orders'], 'unreadable WHMCS permissions deny the orders list');
    check(calls('GetAdminDetails')[0][2] === 'alice', 'permissions are read as the paired admin (GetAdminDetails as alice)');
    reset_perms(['List Invoices']);
    $r = run('mobile_orders');
    check($r['error_code'] === 'forbidden', 'admin without "View Orders" cannot list orders');
    check(run('mobile_nope')['error_code'] === 'invalid', 'unknown action is refused');
    reset_perms($all);
    \SahdevCloud\Lib\PermissionService::$granted = [];
    $r = run('mobile_order_action', ['op' => 'accept', 'order_id' => 1], 'POST');
    check($r['error_code'] === 'forbidden' && strpos($r['message'], 'ops_execute') !== false, 'write without Sahdev ops_execute is refused');
    \SahdevCloud\Lib\PermissionService::$granted = ['ops_execute' => true];
    $r = run('mobile_order_action', ['op' => 'accept', 'order_id' => 1], 'GET');
    check($r['error_code'] === 'invalid' && !calls('AcceptOrder'), 'write over GET is refused before any WHMCS call');
    $map = \SahdevCloud\Lib\MobileOpsService::sahdevPermissionMap();
    check(count($map) === 11 && $map['mobile_client_edit'] === 'ops_execute' && !isset($map['mobile_ticket_set_service']) && $map['mobile_service_command'] === 'ops_execute' && $map['mobile_service_edit'] === 'ops_execute' && $map['mobile_invoice_reissue'] === 'ops_execute' && !isset($map['mobile_orders']), 'ajax permission map lists exactly the 11 writes that need ops_execute');

    echo "\n[2/9] Dashboard...\n";
    reset_perms(['Main Homepage', 'View Orders', 'List Support Tickets', 'List Invoices', 'List Domains']);
    $d = run('mobile_dashboard');
    check($d['income'] === null && in_array('income', $d['hidden'], true), 'income hidden without "View Income Totals"');
    check($d['orders_pending'] === 2, 'pending orders = 2');
    check($d['tickets_awaiting'] === 1, 'awaiting tickets = 1 (dept scope 1, merged and answered excluded)');
    check($d['invoices_overdue'] === 1, 'overdue unpaid invoices = 1 (cancelled ignored)');
    check($d['domains_expiring'] === 1, 'domains expiring in 30 days = 1');
    $names = array_column($d['staff_online'], 'name');
    check($names === ['Alice Admin', 'Bob Billing'] && $d['staff_online'][1]['app'] === true && $d['staff_online'][1]['web'] === false, 'staff online: Alice on web, Bob in the app, idle/disabled Carol absent');
    reset_perms($all);
    $d = run('mobile_dashboard');
    $expectToday = date('j') === '1' ? '208.00' : '198.00'; // on the 1st the month-start row is also today's
    check($d['income']['today'] === $expectToday && $d['income']['today_display'] === '$' . $expectToday . ' USD', 'income today converts by rate and nets fees (98 + 100)');
    check($d['income']['month'] === '208.00', 'income this month includes the 1st');

    echo "\n[3/9] Orders...\n";
    $o = run('mobile_orders');
    check($o['total'] === 2 && $o['orders'][0]['id'] === 3 && $o['orders'][1]['invoice_status'] === 'Unpaid', 'pending filter, newest first, invoice status joined');
    $o = run('mobile_orders', ['status' => 'all', 'search' => 'patel']);
    check($o['total'] === 1 && $o['orders'][0]['client_name'] === 'Raj Patel (Patel Hosting)' && $o['orders'][0]['amount_display'] === '€40.00 EUR', 'search by company; client currency used');
    $o = run('mobile_orders', ['status' => 'all', 'limit' => 1, 'page' => 2]);
    check(count($o['orders']) === 1 && $o['orders'][0]['id'] === 2 && $o['total'] === 3, 'paging');
    $det = run('mobile_order_detail', ['order_id' => 1]);
    $types = array_column($det['order']['items'], 'type');
    check($types === ['service', 'domain', 'addon'] && $det['order']['items'][2]['title'] === 'SSL', 'detail lists service, domain and addon (addon name from tbladdons)');
    check($det['order']['fraud_output'] === 'Risk: 0.1', 'fraud output shown');
    check(run('mobile_order_detail', ['order_id' => 99])['error_code'] === 'not_found', 'missing order is not_found');

    echo "\n[4/9] Order actions...\n";
    $r = run('mobile_order_action', ['op' => 'accept', 'order_id' => 1, 'send_email' => '0'], 'POST');
    $call = calls('AcceptOrder')[0];
    check($r['status'] === 'success' && $r['old_status'] === 'Pending' && $r['new_status'] === 'Active', 'accept returns old and new status');
    check($call[1] === ['orderid' => 1, 'sendemail' => false] && $call[2] === 'alice', 'AcceptOrder sent as alice with sendemail=false');
    check(strpos(end($GLOBALS['activity'])[0], 'AcceptOrder order #1 by alice') !== false, 'activity log written');
    $GLOBALS['api_answers']['FraudOrder'] = ['result' => 'error', 'message' => 'Order ID Not Found'];
    $r = run('mobile_order_action', ['op' => 'fraud', 'order_id' => 3], 'POST');
    check($r['status'] === 'error' && $r['message'] === 'Order ID Not Found', 'WHMCS error message passed through');
    check(run('mobile_order_action', ['op' => 'delete', 'order_id' => 3], 'POST')['error_code'] === 'invalid', 'delete is not offered');
    // Accepting with WHMCS's per-item picks: a server per new service, a registrar per new domain.
    foreach ([
        'CREATE TABLE tblregistrars (id INTEGER PRIMARY KEY, registrar TEXT, setting TEXT, value TEXT)',
        "INSERT INTO tblregistrars (registrar, setting, value) VALUES ('resellerclub', 'ResellerID', 'x'), ('enom', 'Username', 'x'), ('enom', 'Password', 'x')",
        "INSERT INTO tblservers (id, name, type) VALUES (2, 'web02', 'cpanel'), (3, 'plesk1', 'plesk')",
        "INSERT INTO tblorders VALUES (4, '4444', 1, '{$today}', 50, 'Pending', 'paypal', 0, '', '', '', '', '')",
        "INSERT INTO tblhosting (id, userid, orderid, packageid, server, domain, username, dedicatedip, billingcycle, nextduedate, amount, firstpaymentamount, domainstatus) VALUES (41, 1, 4, 1, 1, 'new.com', '', '', 'Monthly', '{$today}', 10, 10, 'Pending'), (42, 1, 4, 4, 0, 'plesk.com', '', '', 'Monthly', '{$today}', 20, 20, 'Pending')",
        "INSERT INTO tbldomains VALUES (41, 1, 4, 'Register', 'new.com', 'Pending', '{$today}', '{$today}', '{$today}', 'enom', 1, 20, 20, 0, 0, 0)",
    ] as $sql) {
        $pdo->exec($sql);
    }
    $det = run('mobile_order_detail', ['order_id' => 4]);
    $acc = $det['order']['accept'];
    check(array_keys((array) $acc['servers']) === ['cpanel', 'plesk'] && array_column($acc['servers']->cpanel, 'name') === ['web01', 'web02'], 'pending order offers the servers of each new service\'s module');
    check(array_column($acc['registrars'], 'module') === ['enom', 'resellerclub'] && $acc['registrars'][0]['name'] === 'Enom', 'activated registrars listed once each, by name');
    check($det['order']['items'][0]['server_id'] === 1 && $det['order']['items'][2]['registrar'] === 'enom', 'items carry their current server and registrar');
    check(run('mobile_order_detail', ['order_id' => 2])['order']['accept'] === null, 'an order that is not pending offers no accept picks');

    $GLOBALS['api_calls'] = [];
    $r = run('mobile_order_action', ['op' => 'accept', 'order_id' => 4, 'server_41' => '2', 'server_42' => '3', 'registrar_41' => 'resellerclub', 'autosetup' => '1', 'send_registrar' => '0'], 'POST');
    check($r['status'] === 'success', 'accept with picks succeeds');
    check(calls('UpdateClientProduct') === [['UpdateClientProduct', ['serviceid' => 41, 'serverid' => 2], 'alice'], ['UpdateClientProduct', ['serviceid' => 42, 'serverid' => 3], 'alice']], 'each new service is moved to its picked server first');
    check(calls('UpdateClientDomain') === [['UpdateClientDomain', ['domainid' => 41, 'registrar' => 'resellerclub'], 'alice']], 'the new domain gets its picked registrar');
    check(calls('AcceptOrder')[0][1] === ['orderid' => 4, 'autosetup' => true, 'sendregistrar' => false, 'registrar' => 'resellerclub'], 'AcceptOrder gets the switches, the single registrar, and no serverid when servers differ');
    check(strpos(end($GLOBALS['activity'])[0], 'service #41 on server #2') !== false, 'activity log names the picks');

    $pdo->exec("UPDATE tblorders SET status = 'Pending' WHERE id = 4");
    $GLOBALS['api_calls'] = [];
    $r = run('mobile_order_action', ['op' => 'accept', 'order_id' => 4, 'server_41' => '3'], 'POST');
    check($r['error_code'] === 'invalid' && calls('AcceptOrder') === [] && calls('UpdateClientProduct') === [], 'a server of another module is refused before anything changes');
    $r = run('mobile_order_action', ['op' => 'accept', 'order_id' => 4, 'registrar_41' => 'godaddy'], 'POST');
    check($r['error_code'] === 'invalid', 'a registrar that is not activated is refused');
    $r = run('mobile_order_action', ['op' => 'accept', 'order_id' => 4, 'server_1' => '2'], 'POST');
    check($r['error_code'] === 'invalid', 'a service from another order is refused');
    $pdo->exec('DELETE FROM tblhosting WHERE id = 42');
    $r = run('mobile_order_action', ['op' => 'accept', 'order_id' => 4, 'server_41' => '1'], 'POST');
    check(calls('UpdateClientProduct') === [] && calls('AcceptOrder')[0][1] === ['orderid' => 4, 'serverid' => 1], 'an unchanged server is not rewritten; one server for every new service goes to AcceptOrder');
    foreach (['DELETE FROM tblorders WHERE id = 4', 'DELETE FROM tblhosting WHERE orderid = 4', 'DELETE FROM tbldomains WHERE orderid = 4', 'DELETE FROM tblservers WHERE id > 1'] as $sql) {
        $pdo->exec($sql);
    }

    echo "\n[5/9] Domains...\n";
    $l = run('mobile_domains');
    check($l['total'] === 1 && $l['domains'][0]['domain'] === 'soon.com' && $l['domains'][0]['days_left'] === 10, 'expiring filter with days left');
    check(run('mobile_domains', ['status' => 'expired'])['domains'][0]['domain'] === 'lapsed.org', 'expired filter');
    $GLOBALS['api_answers']['DomainGetLockingStatus'] = ['result' => 'success', 'lockstatus' => 'locked'];
    $GLOBALS['api_answers']['DomainGetNameservers'] = ['result' => 'success', 'ns1' => 'ns1.host.com', 'ns2' => 'ns2.host.com', 'ns3' => ''];
    $dd = run('mobile_domain_detail', ['domain_id' => 1]);
    check($dd['registrar_live']['lock'] === 'locked' && $dd['registrar_live']['nameservers'] === ['ns1.host.com', 'ns2.host.com'], 'live lock and nameservers for registrar-permitted admin');
    reset_perms(array_diff($all, ['Perform Registrar Operations']));
    $before = count(calls('DomainGetLockingStatus'));
    $dd = run('mobile_domain_detail', ['domain_id' => 1]);
    check($dd['registrar_live'] === null && count(calls('DomainGetLockingStatus')) === $before, 'no registrar call without "Perform Registrar Operations"');
    check(run('mobile_domain_action', ['op' => 'lock', 'domain_id' => 1], 'POST')['error_code'] === 'forbidden', 'domain change needs registrar permission');
    reset_perms($all);
    $r = run('mobile_domain_action', ['op' => 'unlock', 'domain_id' => 1], 'POST');
    check($r['status'] === 'success' && calls('DomainUpdateLockingStatus')[0][1] === ['domainid' => 1, 'lockstatus' => false], 'unlock sends lockstatus=false');
    $r = run('mobile_domain_action', ['op' => 'nameservers', 'domain_id' => 1, 'nameservers' => "NS1.Example.com.\nns2.example.com"], 'POST');
    check($r['nameservers'] === ['ns1.example.com', 'ns2.example.com'] && calls('DomainUpdateNameservers')[0][1]['ns2'] === 'ns2.example.com', 'nameservers normalised and sent');
    check(run('mobile_domain_action', ['op' => 'nameservers', 'domain_id' => 1, 'nameservers' => ['ns1.example.com']], 'POST')['error_code'] === 'invalid', 'one nameserver is refused');
    $GLOBALS['api_answers']['DomainRequestEPP'] = ['result' => 'success', 'eppcode' => 'S3cr3t-EPP'];
    $r = run('mobile_domain_action', ['op' => 'epp', 'domain_id' => 1], 'POST');
    check($r['epp_code'] === 'S3cr3t-EPP', 'EPP code returned to the app');
    check(strpos(json_encode($GLOBALS['activity']), 'S3cr3t') === false, 'EPP code never written to the activity log');
    check(run('mobile_domain_action', ['op' => 'renew', 'domain_id' => 3], 'POST')['error_code'] === 'invalid', 'domain without registrar refused');
    check(\SahdevCloud\Lib\MobileOpsService::nameservers('a.b.com, c.d.com, e.f.com, g.h.com, i.j.com, k.l.com') === null, '6 nameservers refused');
    check(\SahdevCloud\Lib\MobileOpsService::nameservers(['ns1.ok.com', 'bad_host.com']) === null, 'invalid hostname refused');

    echo "\n[6/9] Search...\n";
    reset_perms(['List Clients', 'List Domains', 'List Invoices', 'List Services', 'View Orders']);
    $s = run('mobile_search', ['q' => 'ann']);
    check(array_column($s['results']['clients'], 'id') === [1] && $s['results']['services'][0]['subtitle'] === 'ann.com', 'clients and services found');
    check(in_array('tickets', $s['hidden'], true) && !isset($s['results']['tickets']), 'tickets group hidden without "List Support Tickets"');
    $s = run('mobile_search', ['q' => '%']);
    check($s['status'] === 'error', 'one-character query refused');
    $s = run('mobile_search', ['q' => '0%']);
    check(array_column($s['results']['clients'], 'id') === [3], 'LIKE wildcards are escaped ("0%" matches only the literal text)');
    $s = run('mobile_search', ['q' => '2']);
    check($s['status'] === 'error', 'short numeric query refused');
    $s = run('mobile_search', ['q' => 'INV-2']);
    check($s['results']['invoices'][0]['id'] === 2 && $s['results']['invoices'][0]['subtitle'] === 'Raj Patel (Patel Hosting) · €40.00 EUR', 'invoice by number');
    reset_perms($all);
    $s = run('mobile_search', ['q' => 'site']);
    check(array_column($s['results']['tickets'], 'id') === [1], 'ticket search respects the dept scope');

    echo "\n[7/9] Invoice payments and credit...\n";
    $b = run('mobile_invoice_billing', ['invoice_id' => 1]);
    check($b['invoice']['balance'] === '30.00' && $b['invoice']['client_credit'] === '20.00' && $b['invoice']['can_take_payment'] === true, 'billing summary: balance and credit');
    check(array_column($b['gateways'], 'module') === ['banktransfer', 'paypal'], 'active gateways in WHMCS order');
    check(run('mobile_invoice_add_payment', ['invoice_id' => 1, 'amount' => '31', 'gateway' => 'paypal'], 'POST')['error_code'] === 'invalid', 'payment above balance refused');
    check(run('mobile_invoice_add_payment', ['invoice_id' => 1, 'amount' => '5', 'gateway' => 'bitcoin'], 'POST')['error_code'] === 'invalid', 'unknown gateway refused');
    check(run('mobile_invoice_add_payment', ['invoice_id' => 2, 'amount' => '5', 'gateway' => 'paypal'], 'POST')['error_code'] === 'invalid', 'paid invoice refused');
    $r = run('mobile_invoice_add_payment', ['invoice_id' => 1, 'amount' => '10', 'gateway' => 'paypal', 'transaction_id' => 'TX9'], 'POST');
    $call = calls('AddInvoicePayment')[0][1];
    check($r['status'] === 'success' && $r['balance'] === '20.00', 'partial payment leaves 20.00');
    check($call['invoiceid'] === 1 && $call['amount'] === 10.0 && $call['gateway'] === 'paypal' && $call['transid'] === 'TX9', 'AddInvoicePayment params');
    check(run('mobile_invoice_apply_credit', ['invoice_id' => 1, 'amount' => '20.01'], 'POST')['error_code'] === 'invalid', 'credit above min(balance, credit) refused');
    $r = run('mobile_invoice_apply_credit', ['invoice_id' => 1, 'amount' => '20'], 'POST');
    check($r['status'] === 'success' && calls('ApplyCredit')[0][1] === ['invoiceid' => 1, 'amount' => 20.0], 'ApplyCredit params');
    reset_perms(array_diff($all, ['Manage Credits']));
    check(run('mobile_invoice_apply_credit', ['invoice_id' => 1, 'amount' => '1'], 'POST')['missing_permissions'] === ['Manage Credits'], 'apply credit needs "Manage Credits"');
    reset_perms($all);

    echo "\n[8/9] Service module commands...\n";
    $i = run('mobile_service_info', ['service_id' => 1]);
    check(array_column($i['commands'], 'op') === ['suspend', 'terminate', 'changepw', 'changepackage'], 'active cPanel service offers suspend/terminate/password/package');
    check(array_column($i['products'], 'id') === [1, 2] && $i['products'][0]['current'] === true, 'package choices: same group and module, not retired');
    check($i['service']['server'] === 'web01' && $i['service']['group'] === 'Shared', 'server and group joined');
    check(run('mobile_service_info', ['service_id' => 3])['commands'] === [], 'no commands without a server module');
    check(run('mobile_service_command', ['op' => 'terminate', 'service_id' => 2], 'POST')['error_code'] === 'invalid', 'terminate refused on a Pending service');
    $r = run('mobile_service_command', ['op' => 'suspend', 'service_id' => 1, 'reason' => 'Abuse'], 'POST');
    check($r['new_status'] === 'Suspended' && calls('ModuleSuspend')[0][1] === ['serviceid' => 1, 'suspendreason' => 'Abuse'], 'suspend with reason');
    $pdo->exec("UPDATE tblhosting SET domainstatus = 'Active' WHERE id = 1");
    check(run('mobile_service_command', ['op' => 'changepackage', 'service_id' => 1, 'product_id' => 4], 'POST')['error_code'] === 'invalid', 'package from another module refused');
    check(run('mobile_service_command', ['op' => 'changepackage', 'service_id' => 1, 'product_id' => 3], 'POST')['error_code'] === 'invalid', 'retired package refused');
    $r = run('mobile_service_command', ['op' => 'changepackage', 'service_id' => 1, 'product_id' => 2], 'POST');
    check($r['status'] === 'success' && calls('UpdateClientProduct')[0][1] === ['serviceid' => 1, 'pid' => 2] && count(calls('ModuleChangePackage')) === 1, 'change package: UpdateClientProduct then ModuleChangePackage');
    $r = run('mobile_service_command', ['op' => 'changepw', 'service_id' => 1], 'POST');
    check(strlen($r['password']) === 16 && calls('UpdateClientProduct')[1][1]['servicepassword'] === $r['password'], 'reset password generates 16 chars and stores it');
    check(strpos(json_encode($GLOBALS['activity']), $r['password']) === false, 'password never written to the activity log');
    $GLOBALS['api_answers']['ModuleChangePw'] = ['result' => 'error', 'message' => 'Server timeout'];
    $r = run('mobile_service_command', ['op' => 'changepw', 'service_id' => 1, 'password' => 'Longenough1'], 'POST');
    check($r['status'] === 'error' && strpos($r['message'], 'saved in WHMCS') !== false && strpos($r['message'], 'Server timeout') !== false, 'module refusal after the save says so');
    reset_perms(array_diff($all, ['Edit Clients Products/Services']));
    check(run('mobile_service_command', ['op' => 'changepw', 'service_id' => 1], 'POST')['missing_permissions'] === ['Edit Clients Products/Services'], 'password reset needs "Edit Clients Products/Services"');
    $i = run('mobile_service_info', ['service_id' => 1]);
    $allowed = array_column($i['commands'], 'allowed', 'op');
    check($allowed['suspend'] === true && $allowed['changepw'] === false, 'info marks edit-only commands as not allowed');
    reset_perms($all);

    echo "\n[9/9] ajax.php wiring...\n";
    $ajax = file_get_contents(__DIR__ . '/../ajax.php');
    $r = new ReflectionClassConstant(\SahdevCloud\Lib\MobileOpsService::class, 'ACTIONS');
    foreach (array_keys($r->getValue()) as $action) {
        check(substr_count($ajax, "'{$action}'") >= 2, "{$action} is dispatched and allowlisted in ajax.php");
    }
    check(strpos($ajax, 'MobileOpsService::sahdevPermissionMap()') !== false, 'permission map merged into $actionPermissionMap');
    check(!\SahdevCloud\Lib\ModuleLogger::$lines, 'no errors logged by the service during the run');

    echo "\n" . ($failures ? "FAILED: {$failures} failing, {$passes} passing\n" : "PASS: all {$passes} checks\n");
    exit($failures ? 1 : 0);
}
