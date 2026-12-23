<?php
/**
 * Offline regression for the staff-app actions MobileApiService serves: the permission gate
 * (MobileAccess), service status through WHMCS module commands, mark-paid without a direct
 * invoice write, argument order in ajax.php and no error detail sent to the phone.
 * Real SQL on in-memory SQLite through a small Capsule shim; localAPI is recorded and scripted.
 *
 *   php scratch/test_mobile_access.php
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
        private $limit = null;

        public function __construct($table) { $this->from = self::name($table); }
        private static function name($t) { return preg_replace('/\s+as\s+/i', ' AS ', $t); }
        private static function col($c) { return $c instanceof Raw ? (string) $c : preg_replace('/\s+as\s+/i', ' AS ', $c); }

        public function leftJoin($table, $a, $op, $b) { $this->joins .= ' LEFT JOIN ' . self::name($table) . " ON {$a} {$op} {$b}"; return $this; }
        public function where($col, $op = null, $val = null)
        {
            if (func_num_args() === 2) { $val = $op; $op = '='; }
            $this->wheres[] = self::col($col) . ' ' . strtoupper($op) . ' ?';
            $this->bindings[] = is_bool($val) ? (int) $val : $val;
            return $this;
        }
        private function base() { return ' FROM ' . $this->from . $this->joins . ($this->wheres ? ' WHERE ' . implode(' AND ', $this->wheres) : ''); }
        public function get($cols = ['*'])
        {
            $sql = 'SELECT ' . implode(', ', array_map([self::class, 'col'], (array) $cols)) . $this->base() . ($this->limit !== null ? ' LIMIT ' . (int) $this->limit : '');
            $q = Capsule::$db->prepare($sql);
            $q->execute($this->bindings);
            return $q->fetchAll(\PDO::FETCH_OBJ);
        }
        public function first($cols = ['*']) { $this->limit = 1; $rows = $this->get($cols); return $rows[0] ?? null; }
        public function value($col) { $r = $this->first([$col]); $k = preg_replace('/^.*\./', '', $col); return $r ? $r->$k : null; }
    }
}

namespace SahdevCloud\Lib {
    class PermissionService
    {
        const PERM_CLIENT_CHAT_MANAGE = 'client_chat_manage';
        const PERM_TICKET_AI = 'ticket_ai';
        const PERM_SERVER_ACCESS = 'server_access';
        const PERM_OPS_EXECUTE = 'ops_execute';
        const PERM_COPILOT_USE = 'copilot_use';
        const PERM_OPS_ROLLBACK = 'ops_rollback';
        const PERM_INCIDENTS_MANAGE = 'incidents_manage';
        const PERM_SETTINGS_MANAGE = 'settings_manage';
        const PERM_METRICS_VIEW = 'metrics_view';
        public static $granted = [];
        public static function hasPermission(int $adminId, string $perm): bool { return !empty(self::$granted[$perm]); }
    }
}

namespace {
    define('WHMCS', true);

    $GLOBALS['api_calls'] = [];
    $GLOBALS['api_answers'] = [];
    $GLOBALS['perms'] = [];

    function localAPI($command, $params = [], $admin = '')
    {
        $GLOBALS['api_calls'][] = [$command, $params, $admin];
        if ($command === 'GetAdminDetails') {
            return $GLOBALS['perms'] === null ? ['result' => 'error', 'message' => 'no admin'] : ['result' => 'success', 'allowedpermissions' => implode(',', $GLOBALS['perms'])];
        }
        $answer = $GLOBALS['api_answers'][$command] ?? ['result' => 'success'];
        if ($answer instanceof \Throwable) {
            throw $answer;
        }
        if (($answer['result'] ?? '') === 'success') {
            $db = \WHMCS\Database\Capsule::$db;
            $moduleStatus = ['ModuleSuspend' => 'Suspended', 'ModuleUnsuspend' => 'Active', 'ModuleCreate' => 'Active', 'ModuleTerminate' => 'Terminated'];
            $status = $moduleStatus[$command] ?? ($command === 'UpdateClientProduct' ? ($params['status'] ?? null) : null);
            if ($status !== null) {
                $db->prepare('UPDATE tblhosting SET domainstatus = ? WHERE id = ?')->execute([$status, $params['serviceid']]);
            }
            if ($command === 'AddInvoicePayment') {
                $db->prepare("UPDATE tblinvoices SET status = 'Paid' WHERE id = ?")->execute([$params['invoiceid']]);
            }
        }
        return $answer;
    }
    function logActivity($msg, $userId = 0) {}

    $failures = 0;
    $passes = 0;
    function check($cond, string $label): void
    {
        global $failures, $passes;
        if ($cond) { $passes++; echo "  [PASS] {$label}\n"; } else { $failures++; echo "  [FAIL] {$label}\n"; }
    }
    function calls(string $command = ''): array
    {
        return array_values(array_filter($GLOBALS['api_calls'], function ($c) use ($command) { return $command === '' ? $c[0] !== 'GetAdminDetails' : $c[0] === $command; }));
    }
    function reset_perms(?array $names, array $sahdev = []): void
    {
        $GLOBALS['perms'] = $names;
        $GLOBALS['api_calls'] = [];
        \SahdevCloud\Lib\PermissionService::$granted = array_fill_keys($sahdev, true);
        $r = new ReflectionProperty(\SahdevCloud\Lib\MobileAccess::class, 'permCache');
        $r->setAccessible(true);
        $r->setValue(null, []);
    }
    function gate(string $action, array $in = [], string $method = 'GET', int $adminId = 1): ?array
    {
        $_SERVER['REQUEST_METHOD'] = $method;
        return \SahdevCloud\Lib\MobileAccess::denial($action, $adminId, $in);
    }
    function status_of(string $table, string $col, int $id): string
    {
        $q = \WHMCS\Database\Capsule::$db->prepare("SELECT {$col} FROM {$table} WHERE id = ?");
        $q->execute([$id]);
        return (string) $q->fetchColumn();
    }

    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    \WHMCS\Database\Capsule::$db = $pdo;
    foreach ([
        'CREATE TABLE tbladmins (id INTEGER PRIMARY KEY, username TEXT, firstname TEXT, lastname TEXT, disabled INT DEFAULT 0, supportdepts TEXT DEFAULT "")',
        'CREATE TABLE tbltickets (id INTEGER PRIMARY KEY, did INT)',
        'CREATE TABLE tblproducts (id INTEGER PRIMARY KEY, servertype TEXT)',
        'CREATE TABLE tblhosting (id INTEGER PRIMARY KEY, userid INT, packageid INT, domainstatus TEXT)',
        'CREATE TABLE tblinvoices (id INTEGER PRIMARY KEY, userid INT, status TEXT, paymentmethod TEXT)',
        "INSERT INTO tbladmins VALUES (1, 'alice', 'Alice', 'Admin', 0, ''), (2, 'dave', 'Dave', 'Desk', 0, '1,3'), (3, 'carol', 'Carol', 'Gone', 1, '')",
        'INSERT INTO tbltickets VALUES (1, 1), (2, 2)',
        "INSERT INTO tblproducts VALUES (1, 'cpanel'), (2, '')",
        "INSERT INTO tblhosting VALUES (1, 1, 1, 'Active'), (2, 1, 1, 'Suspended'), (3, 1, 1, 'Pending'), (4, 1, 1, 'Terminated'), (5, 1, 2, 'Active'), (6, 1, 1, 'Active'), (7, 1, 1, 'Active')",
        "INSERT INTO tblinvoices VALUES (1, 1, 'Unpaid', 'paypal'), (2, 1, 'Paid', 'paypal'), (3, 1, 'Cancelled', 'paypal'), (4, 1, 'Unpaid', 'paypal'), (5, 1, 'Unpaid', '')",
    ] as $sql) {
        $pdo->exec($sql);
    }

    require_once __DIR__ . '/../lib/MobileAccess.php';
    require_once __DIR__ . '/../lib/MobileApiService.php';
    $access = \SahdevCloud\Lib\MobileAccess::class;
    $api = \SahdevCloud\Lib\MobileApiService::class;

    $ajax = str_replace("\r\n", "\n", file_get_contents(__DIR__ . '/../ajax.php'));
    $start = strpos($ajax, "if (\$isMobileAction) {\n    try {");
    $end = strpos($ajax, '// ── Dedicated Client-Side Live Chat Handler');
    $mobileBlock = ($start !== false && $end !== false) ? substr($ajax, $start, $end - $start) : '';

    $chat = 'client_chat_manage';
    $allWhmcs = [
        'List Support Tickets', 'View Support Ticket', 'Open New Ticket', 'List Clients', 'View Clients Summary', 'Add/Edit Client Notes',
        'List Services', 'View Clients Products/Services', 'Perform Server Operations', 'List Invoices', 'Manage Invoice', 'Add Transaction',
    ];
    $allSahdev = ['client_chat_manage', 'ticket_ai', 'server_access', 'ops_execute', 'incidents_manage'];

    echo "=== MOBILE ACCESS (staff app: older actions) ===\n\n";

    echo "[1/8] Every action the mobile block dispatches has a rule...\n";
    check($mobileBlock !== '', 'mobile block found in ajax.php');
    preg_match_all("/\\\$action === '(mobile_[a-z_]+)'/", $mobileBlock, $m);
    $dispatched = array_values(array_unique($m[1]));
    $missing = array_diff($dispatched, $access::actions());
    check(count($dispatched) >= 30 && !$missing, count($dispatched) . ' dispatched actions all have a rule' . ($missing ? ' (missing: ' . implode(', ', $missing) . ')' : ''));
    $stale = array_diff($access::actions(), $dispatched);
    check(!$stale, 'every rule names a dispatched action' . ($stale ? ' (stale: ' . implode(', ', $stale) . ')' : ''));

    echo "\n[2/8] WHMCS permissions fail closed and are read as the paired admin...\n";
    reset_perms(null, $allSahdev);
    $r = gate('mobile_tickets');
    check(($r['status'] ?? '') === 'error' && $r['error_code'] === 'forbidden' && $r['missing_permissions'] === ['List Support Tickets'], 'unreadable WHMCS permissions deny the ticket list');
    check((calls('GetAdminDetails')[0][2] ?? '') === 'alice', 'permissions are read as the paired admin (GetAdminDetails as alice)');
    reset_perms($allWhmcs, $allSahdev);
    $r = gate('mobile_clients', [], 'GET', 3);
    check(($r['error_code'] ?? '') === 'forbidden' && !calls('GetAdminDetails'), 'a disabled admin is denied and WHMCS is never called without a username');
    reset_perms(['List Support Tickets'], $allSahdev);
    check(gate('mobile_tickets') === null, 'admin with "List Support Tickets" may list tickets');
    $r = gate('mobile_ticket_detail', ['ticket_id' => 1]);
    check(($r['missing_permissions'] ?? null) === ['View Support Ticket'] && strpos($r['message'], 'View Support Ticket') !== false, 'the same admin cannot open a ticket and is told which permission is missing');
    reset_perms(null, []);
    foreach (['mobile_heartbeat', 'mobile_logout', 'mobile_register_fcm', 'mobile_qr_generate'] as $action) {
        check(gate($action) === null, "{$action} needs only the admin's own token");
    }
    check(gate('mobile_login', [], 'POST', 0) === null && gate('mobile_qr_verify', [], 'POST', 0) === null, 'sign-in actions run before there is an admin');
    check(gate('mobile_nope') === null, 'an action without a rule is left to the dispatcher ("Unknown mobile action")');

    echo "\n[3/8] Each action asks for its own WHMCS permissions...\n";
    $expect = [
        'mobile_clients'               => ['GET', ['List Clients']],
        'mobile_client_detail'         => ['GET', ['View Clients Summary']],
        'mobile_client_add_note'       => ['POST', ['Add/Edit Client Notes']],
        'mobile_services'              => ['GET', ['List Services']],
        'mobile_service_sso'           => ['POST', ['View Clients Products/Services']],
        'mobile_service_update_status' => ['POST', ['View Clients Products/Services', 'Perform Server Operations']],
        'mobile_invoices'              => ['GET', ['List Invoices']],
        'mobile_invoice_detail'        => ['GET', ['List Invoices']],
        'mobile_invoice_mark_paid'     => ['POST', ['Manage Invoice', 'Add Transaction']],
        'mobile_ticket_create'         => ['POST', ['Open New Ticket']],
        'mobile_ticket_reply'          => ['POST', ['View Support Ticket']],
        'mobile_ticket_update'         => ['POST', ['View Support Ticket']],
    ];
    foreach ($expect as $action => [$method, $names]) {
        // dave: ticket 1 is in his department, so only the role permissions decide here.
        reset_perms([], $allSahdev);
        $denied = gate($action, ['ticket_id' => 1], $method, 2);
        reset_perms($allWhmcs, $allSahdev);
        $allowed = gate($action, ['ticket_id' => 1], $method, 2);
        check(($denied['missing_permissions'] ?? null) === $names && $allowed === null, "{$action} needs " . implode(' + ', $names));
    }

    echo "\n[4/8] Sahdev permissions match the admin-area pages, and the two WHMCS operations need POST...\n";
    reset_perms($allWhmcs, []);
    foreach (['mobile_poll', 'mobile_send', 'mobile_chat_edit_msg', 'mobile_client_info', 'mobile_canned_responses_create', 'mobile_ai_suggest'] as $action) {
        check((gate($action)['missing_permissions'] ?? null) === ["Sahdev: {$chat}"], "{$action} needs Sahdev {$chat} (like the Live Console)");
    }
    check((gate('mobile_ticket_ai_analyze', ['ticket_id' => 1])['missing_permissions'] ?? null) === ['Sahdev: ticket_ai'], 'ticket AI needs Sahdev ticket_ai');
    check((gate('mobile_service_sso', [], 'POST')['missing_permissions'] ?? null) === ['Sahdev: server_access'], 'control panel sign-in needs Sahdev server_access');
    check((gate('mobile_invoice_mark_paid', [], 'POST')['missing_permissions'] ?? null) === ['Sahdev: ops_execute'], 'mark paid needs Sahdev ops_execute (as MobileOpsService payments do)');
    check((gate('mobile_service_update_status', [], 'POST')['missing_permissions'] ?? null) === ['Sahdev: ops_execute'], 'service status needs Sahdev ops_execute (as MobileOpsService module commands do)');
    reset_perms($allWhmcs, $allSahdev);
    check((gate('mobile_invoice_mark_paid', [], 'GET')['error_code'] ?? '') === 'invalid', 'mark paid refuses a GET');
    check((gate('mobile_service_update_status', [], 'GET')['error_code'] ?? '') === 'invalid', 'service status refuses a GET');
    // Incidents (6.7.0): Incident access like the Incident Center page; actions are changes, so POST.
    check(gate('mobile_incidents') === null && gate('mobile_alerts') === null && gate('mobile_incident_action', [], 'POST') === null, 'incident screens open with Incident access');
    check((gate('mobile_incident_action', [], 'GET')['error_code'] ?? '') === 'invalid', 'incident actions refuse a GET');
    reset_perms($allWhmcs, ['client_chat_manage']);
    foreach (['mobile_incidents', 'mobile_incident_detail', 'mobile_alerts'] as $action) {
        check((gate($action)['missing_permissions'] ?? null) === ['Sahdev: incidents_manage'], "{$action} needs Sahdev incidents_manage");
    }
    reset_perms($allWhmcs, $allSahdev);

    // Copilot (6.9.85): the same Sahdev permissions as the admin-area Copilot; sending and changes are POST.
    reset_perms($allWhmcs, array_merge($allSahdev, ['copilot_use', 'ops_rollback']));
    check(gate('mobile_copilot_sessions') === null && gate('mobile_copilot_send', [], 'POST') === null, 'Copilot opens with Copilot access');
    check((gate('mobile_copilot_send', [], 'GET')['error_code'] ?? '') === 'invalid', 'Copilot send refuses a GET');
    reset_perms($allWhmcs, ['client_chat_manage']);
    check((gate('mobile_copilot_history')['missing_permissions'] ?? null) === ['Sahdev: copilot_use'], 'Copilot history needs Sahdev copilot_use');
    check((gate('mobile_copilot_execute', [], 'POST')['missing_permissions'] ?? null) === ['Sahdev: ops_execute'], 'Copilot changes need Sahdev ops_execute');
    check((gate('mobile_copilot_rollback', [], 'POST')['missing_permissions'] ?? null) === ['Sahdev: ops_rollback'], 'Copilot rollback needs Sahdev ops_rollback');
    reset_perms($allWhmcs, $allSahdev);

    echo "\n[5/8] Ticket actions keep to the admin's support departments...\n";
    reset_perms($allWhmcs, $allSahdev);
    check(gate('mobile_ticket_detail', ['ticket_id' => 1], 'GET', 2) === null, 'dave (departments 1,3) opens a ticket in department 1');
    $r = gate('mobile_ticket_reply', ['ticket_id' => 2], 'POST', 2);
    check(($r['error_code'] ?? '') === 'forbidden' && strpos($r['message'], 'department') !== false, 'dave cannot reply to a ticket in department 2');
    check(gate('mobile_ticket_detail', ['ticket_id' => 99], 'GET', 2) === null, 'a missing ticket is left to "Ticket not found"');
    check((gate('mobile_ticket_detail', ['ticket_id' => 2])['error_code'] ?? '') === 'forbidden', 'alice (no departments assigned) cannot open a ticket, as in WHMCS');
    reset_perms(array_merge($allWhmcs, ['Access All Tickets Directly']), $allSahdev);
    check(gate('mobile_ticket_detail', ['ticket_id' => 2]) === null, 'with "Access All Tickets Directly" she can, as in WHMCS');

    echo "\n[6/8] Service status runs the WHMCS module command as the admin...\n";
    $steps = [
        [1, 'suspended', 'Abuse report', 'ModuleSuspend', 'Suspended'],
        [2, 'Active', '', 'ModuleUnsuspend', 'Active'],
        [3, 'Active', '', 'ModuleCreate', 'Active'],
        [1, 'Terminated', '', 'ModuleTerminate', 'Terminated'],
        [5, 'Suspended', 'Late', 'UpdateClientProduct', 'Suspended'],
        [6, 'Cancelled', '', 'UpdateClientProduct', 'Cancelled'],
        [6, 'Fraud', '', 'UpdateClientProduct', 'Fraud'],
    ];
    foreach ($steps as [$id, $to, $reason, $command, $after]) {
        $GLOBALS['api_calls'] = [];
        $r = $api::updateServiceStatus(1, $id, $to, $reason ?: null);
        $call = calls()[0] ?? [null, [], ''];
        check($r['status'] === 'success' && $r['new_status'] === $after && $r['command'] === $command && $call[0] === $command && $call[1]['serviceid'] === $id && $call[2] === 'alice' && count(calls()) === 1,
            "service #{$id} to {$to}: {$command} as alice, status read back ({$after})");
    }
    $GLOBALS['api_calls'] = [];
    $r = $api::updateServiceStatus(1, 7, 'Suspended', null);
    check($r['status'] === 'success' && (calls('ModuleSuspend')[0][1]['suspendreason'] ?? '') !== '', 'a suspend without a reason still sends one');
    $pdo->exec("UPDATE tblhosting SET domainstatus = 'Active' WHERE id = 7");
    $GLOBALS['api_calls'] = [];
    $r = $api::updateServiceStatus(1, 4, 'Active', null);
    check($r['status'] === 'error' && $r['error_code'] === 'invalid' && !calls(), 'a Terminated module service cannot be set to Active, and WHMCS is not called');
    $GLOBALS['api_answers']['ModuleSuspend'] = ['result' => 'error', 'message' => '<b>Server timeout</b>'];
    $r = $api::updateServiceStatus(1, 7, 'Suspended', null);
    check($r['status'] === 'error' && strpos($r['message'], 'Server timeout') !== false && strpos($r['message'], '<b>') === false, 'a module refusal is reported in plain text');
    check(status_of('tblhosting', 'domainstatus', 7) === 'Active', 'and the service is left Active (no direct table write)');
    unset($GLOBALS['api_answers']['ModuleSuspend']);
    $GLOBALS['api_calls'] = [];
    check($api::updateServiceStatus(1, 7, 'Bogus', null)['status'] === 'error' && !calls(), 'an unknown status is refused');
    check($api::updateServiceStatus(1, 7, 'Active', null) === ['status' => 'success', 'new_status' => 'Active'] && !calls(), 'the same status is a no-op');
    check($api::updateServiceStatus(1, 99, 'Active', null)['message'] === 'Service not found.', 'a missing service is "Service not found."');

    echo "\n[7/8] Mark paid records a WHMCS payment and never writes the invoice directly...\n";
    $GLOBALS['api_calls'] = [];
    $r = $api::markInvoicePaid(1, 1);
    $call = calls('AddInvoicePayment')[0] ?? [null, [], ''];
    check($r === ['status' => 'success', 'new_status' => 'Paid'], 'invoice #1 is Paid, as read back from WHMCS');
    check($call[2] === 'alice' && $call[1]['invoiceid'] === 1 && $call[1]['gateway'] === 'paypal' && !isset($call[1]['amount']), 'AddInvoicePayment as alice on the invoice gateway, amount left to WHMCS (the balance)');
    $GLOBALS['api_calls'] = [];
    check($api::markInvoicePaid(1, 5)['status'] === 'success' && calls('AddInvoicePayment')[0][1]['gateway'] === 'mailin', 'an invoice without a gateway is paid as mailin');
    $GLOBALS['api_answers']['AddInvoicePayment'] = ['result' => 'error', 'message' => 'Gateway Module Not Found'];
    $r = $api::markInvoicePaid(1, 4);
    check($r['status'] === 'error' && $r['error_code'] === 'failed' && strpos($r['message'], 'Gateway Module Not Found') !== false, 'a WHMCS refusal is reported');
    check(status_of('tblinvoices', 'status', 4) === 'Unpaid', 'and the invoice stays Unpaid (no fallback write)');
    $GLOBALS['api_answers']['AddInvoicePayment'] = new RuntimeException('DB gone at /home/whmcs/includes/x.php');
    $r = $api::markInvoicePaid(1, 4);
    check($r['status'] === 'error' && strpos($r['message'], '/home/') === false && status_of('tblinvoices', 'status', 4) === 'Unpaid', 'an exception inside WHMCS is an error without its detail, invoice unchanged');
    unset($GLOBALS['api_answers']['AddInvoicePayment']);
    $GLOBALS['api_calls'] = [];
    check($api::markInvoicePaid(1, 2) === ['status' => 'success', 'already_paid' => true] && !calls(), 'a paid invoice answers already_paid without a call');
    $r = $api::markInvoicePaid(1, 3);
    check($r['status'] === 'error' && $r['error_code'] === 'invalid' && !calls(), 'a Cancelled invoice is not marked paid');
    check($api::markInvoicePaid(1, 99)['message'] === 'Invoice not found.', 'a missing invoice is "Invoice not found."');
    foreach (['updateServiceStatus', 'markInvoicePaid'] as $method) {
        $rm = new ReflectionMethod($api, $method);
        $body = implode('', array_slice(file($rm->getFileName()), $rm->getStartLine() - 1, $rm->getEndLine() - $rm->getStartLine() + 1));
        check(strpos($body, '->update(') === false && strpos($body, '->insert') === false, "{$method} has no direct table write");
    }

    echo "\n[8/8] ajax.php wiring...\n";
    $gatePos = strpos($mobileBlock, 'MobileAccess::denial(');
    check($gatePos !== false && $gatePos < strpos($mobileBlock, "\$action === 'mobile_login'"), 'the mobile block asks MobileAccess::denial() before it dispatches');
    preg_match_all('/MobileApiService::(\w+)\((.*?)\);/s', $mobileBlock, $calls, PREG_SET_ORDER);
    $swapped = [];
    foreach ($calls as [, $method, $args]) {
        if (!method_exists($api, $method)) {
            $swapped[] = "{$method} (no such method)";
            continue;
        }
        $params = array_map(function ($p) { return $p->getName(); }, (new ReflectionMethod($api, $method))->getParameters());
        foreach (array_map('trim', explode(',', $args)) as $i => $arg) {
            if (preg_match('/\$(\w+)/', $arg, $v) && ($pos = array_search($v[1], $params, true)) !== false && $pos !== $i) {
                $swapped[] = "{$method}: \${$v[1]} passed as argument " . ($i + 1) . ', expected ' . ($pos + 1);
            }
        }
    }
    check(count($calls) >= 30 && !$swapped, count($calls) . ' MobileApiService calls pass each named variable in its own position' . ($swapped ? ' (' . implode('; ', $swapped) . ')' : ''));
    check(strpos($mobileBlock, 'MobileApiService::editMessage($messageId, (int)$adminId,') !== false
        && strpos($mobileBlock, 'MobileApiService::deleteMessage($messageId, (int)$adminId,') !== false
        && strpos($mobileBlock, 'MobileApiService::createCannedResponse((int)$adminId, $title,') !== false, 'edit/delete message and create canned response pass their arguments in order');
    $catch = substr($mobileBlock, (int) strrpos($mobileBlock, 'catch (\Throwable $e)'));
    $echo = substr($catch, (int) strpos($catch, 'echo json_encode'));
    check(strpos($catch, 'ModuleLogger::error') !== false && strpos($echo, 'getMessage') === false && strpos($echo, 'getFile') === false && strpos($echo, 'getLine') === false,
        'the mobile catch block logs the error and sends the phone no message, file or line');

    echo "\n" . ($failures ? "FAILED: {$failures} failing, {$passes} passing\n" : "PASS: all {$passes} checks\n");
    exit($failures ? 1 : 0);
}
