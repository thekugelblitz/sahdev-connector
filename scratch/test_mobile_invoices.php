<?php
/**
 * Offline regression: staff-app invoices the WHMCS 9 way. Invoice details carry the lines (inside
 * `invoice`), the ledger and the balance; only a Draft is edited (UpdateInvoice item arrays,
 * new lines, removed lines, dates, notes) or published; a draft or unpaid invoice is cancelled;
 * an unpaid one is reissued as a Draft copy (CreateInvoice draft); a payment records its date
 * and fees. Every write goes through localAPI as the paired admin. Real SQL on in-memory SQLite
 * through illuminate/database (as test_incident_center.php); localAPI is recorded and scripted.
 *
 *   php scratch/test_mobile_invoices.php
 */

namespace SahdevCloud\Lib {
    class ModuleLogger
    {
        public static $errors = [];
        public static function warning(...$a) {}
        public static function debug(...$a) {}
        public static function error($source, $message) { self::$errors[] = $message; }
        public static function log(...$a) {}
    }
    class SchemaManager {}
    class ChatService {}
    class PermissionService
    {
        const PERM_CLIENT_CHAT_MANAGE = 'client_chat_manage';
        const PERM_TICKET_AI = 'ticket_ai';
        const PERM_SERVER_ACCESS = 'server_access';
        const PERM_OPS_EXECUTE = 'ops_execute';
        public static function hasPermission(int $adminId, string $perm): bool { return true; }
    }
}

namespace {
    define('WHMCS', true);
    $vendor = getenv('SAHDEV_VENDOR') ?: dirname(__DIR__, 2) . '/sahdev-cloud/vendor/autoload.php';
    if (!is_file($vendor) || !extension_loaded('pdo_sqlite')) { echo "SKIP: no illuminate/database at {$vendor}, or no pdo_sqlite\n"; exit(0); }
    require $vendor;
    $capsule = new Illuminate\Database\Capsule\Manager();
    $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
    $capsule->setAsGlobal();
    class_alias(Illuminate\Database\Capsule\Manager::class, 'WHMCS\Database\Capsule');
    error_reporting(E_ALL);
    set_error_handler(function ($level, $message, $file, $line) { throw new ErrorException($message, 0, $level, $file, $line); });

    $GLOBALS['calls'] = [];
    $GLOBALS['answers'] = [];
    function localAPI($command, $params = [], $admin = '')
    {
        if ($command === 'GetAdminDetails') {
            return ['result' => 'success', 'allowedpermissions' => 'List Invoices,Manage Invoice,Create Invoice,Add Transaction,Manage Credits'];
        }
        $GLOBALS['calls'][] = [$command, $params, $admin];
        $answer = $GLOBALS['answers'][$command] ?? ['result' => 'success'];
        if (($answer['result'] ?? '') === 'success') {
            $db = \WHMCS\Database\Capsule::connection();
            if ($command === 'UpdateInvoice' && isset($params['status'])) {
                $db->table('tblinvoices')->where('id', $params['invoiceid'])->update(['status' => $params['status']]);
            }
            if ($command === 'UpdateInvoice' && (!empty($params['publish']) || !empty($params['publishandsendemail']))) {
                $db->table('tblinvoices')->where('id', $params['invoiceid'])->update(['status' => 'Unpaid']);
            }
            if ($command === 'CreateInvoice') {
                $id = $db->table('tblinvoices')->insertGetId(['invoicenum' => '', 'userid' => $params['userid'], 'status' => 'Draft', 'total' => 0, 'date' => $params['date'], 'duedate' => $params['duedate'], 'paymentmethod' => $params['paymentmethod'], 'taxrate' => 0, 'taxrate2' => 0]);
                $answer['invoiceid'] = $id;
            }
            if ($command === 'AddInvoicePayment') {
                $db->table('tblaccounts')->insert(['invoiceid' => $params['invoiceid'], 'userid' => 1, 'date' => $params['date'], 'gateway' => $params['gateway'], 'transid' => $params['transid'], 'amountin' => $params['amount'], 'fees' => $params['fees'] ?? 0, 'amountout' => 0, 'description' => 'Invoice Payment']);
            }
        }
        return $answer;
    }
    function logActivity($msg, $userId = 0) {}

    $root = dirname(__DIR__);
    foreach (['MobileAccess', 'MobileApiService', 'MobileOpsService'] as $file) {
        $src = preg_replace('/^\s*require_once [^\n]*\n/m', '', file_get_contents($root . "/lib/{$file}.php"));
        eval('?>' . $src);
    }

    use SahdevCloud\Lib\MobileApiService as Api;
    use SahdevCloud\Lib\MobileOpsService as Ops;
    use WHMCS\Database\Capsule;

    $failures = 0;
    $passes = 0;
    function check($cond, string $label): void
    {
        global $failures, $passes;
        if ($cond) { $passes++; echo "  [PASS] {$label}\n"; } else { $failures++; echo "  [FAIL] {$label}\n"; }
    }
    function post(string $action, array $in): array
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $GLOBALS['calls'] = [];
        return Ops::handle($action, 1, $in);
    }
    function lastCall(): array { return end($GLOBALS['calls']) ?: ['', [], '']; }

    $s = Capsule::schema();
    $s->create('tbladmins', function ($t) { $t->increments('id'); $t->string('username'); $t->integer('disabled')->default(0); $t->string('supportdepts')->default(''); });
    $s->create('tblclients', function ($t) { $t->increments('id'); $t->string('firstname'); $t->string('lastname'); $t->string('companyname')->default(''); $t->string('email')->default(''); $t->decimal('credit', 10, 2)->default(0); $t->integer('currency')->default(1); });
    $s->create('tblcurrencies', function ($t) { $t->increments('id'); $t->string('code'); $t->string('prefix'); $t->string('suffix'); $t->integer('default'); });
    $s->create('tblinvoices', function ($t) {
        $t->increments('id'); $t->string('invoicenum')->default(''); $t->integer('userid'); $t->string('status'); $t->date('date')->nullable(); $t->date('duedate')->nullable(); $t->date('datepaid')->nullable();
        $t->decimal('subtotal', 10, 2)->default(0); $t->decimal('credit', 10, 2)->default(0); $t->decimal('tax', 10, 2)->default(0); $t->decimal('tax2', 10, 2)->default(0); $t->decimal('total', 10, 2)->default(0);
        $t->string('paymentmethod')->default(''); $t->text('notes')->nullable(); $t->decimal('taxrate', 10, 2)->default(0); $t->decimal('taxrate2', 10, 2)->default(0);
    });
    $s->create('tblinvoiceitems', function ($t) { $t->increments('id'); $t->integer('invoiceid'); $t->string('type')->default(''); $t->integer('relid')->default(0); $t->text('description'); $t->decimal('amount', 10, 2); $t->integer('taxed')->default(0); });
    $s->create('tblaccounts', function ($t) { $t->increments('id'); $t->integer('userid'); $t->integer('invoiceid'); $t->dateTime('date'); $t->string('gateway'); $t->string('transid'); $t->decimal('amountin', 10, 2)->default(0); $t->decimal('fees', 10, 2)->default(0); $t->decimal('amountout', 10, 2)->default(0); $t->string('description')->default(''); });
    $s->create('tblpaymentgateways', function ($t) { $t->increments('id'); $t->string('gateway'); $t->string('setting'); $t->string('value'); $t->integer('order')->default(0); });

    Capsule::table('tbladmins')->insert(['id' => 1, 'username' => 'aarav']);
    Capsule::table('tblclients')->insert(['id' => 1, 'firstname' => 'Rohit', 'lastname' => 'Sharma', 'email' => 'rohit@example.in', 'credit' => 500]);
    Capsule::table('tblcurrencies')->insert(['id' => 1, 'code' => 'INR', 'prefix' => '₹', 'suffix' => '', 'default' => 1]);
    Capsule::table('tblpaymentgateways')->insert([['gateway' => 'razorpay', 'setting' => 'name', 'value' => 'Razorpay', 'order' => 1], ['gateway' => 'banktransfer', 'setting' => 'name', 'value' => 'Bank Transfer', 'order' => 2]]);
    Capsule::table('tblinvoices')->insert([
        ['id' => 10, 'userid' => 1, 'status' => 'Unpaid', 'date' => '2026-11-28', 'duedate' => '2026-12-05', 'subtotal' => 1499, 'total' => 1499, 'paymentmethod' => 'razorpay', 'notes' => ''],
        ['id' => 11, 'userid' => 1, 'status' => 'Draft', 'date' => '2026-12-04', 'duedate' => '2026-12-11', 'subtotal' => 900, 'total' => 900, 'paymentmethod' => 'banktransfer', 'notes' => 'old'],
        ['id' => 12, 'userid' => 1, 'status' => 'Paid', 'date' => '2026-11-01', 'duedate' => '2026-11-08', 'subtotal' => 749, 'total' => 749, 'paymentmethod' => 'razorpay', 'notes' => ''],
    ]);
    Capsule::table('tblinvoiceitems')->insert([
        ['id' => 100, 'invoiceid' => 10, 'type' => 'Hosting', 'description' => 'Starter Hosting (Dec)', 'amount' => 1499, 'taxed' => 1],
        ['id' => 110, 'invoiceid' => 11, 'type' => '', 'description' => 'Setup', 'amount' => 500, 'taxed' => 0],
        ['id' => 111, 'invoiceid' => 11, 'type' => '', 'description' => 'Migration', 'amount' => 400, 'taxed' => 0],
        ['id' => 120, 'invoiceid' => 12, 'type' => 'Hosting', 'description' => 'VPS', 'amount' => 749, 'taxed' => 0],
    ]);
    Capsule::table('tblaccounts')->insert([
        ['userid' => 1, 'invoiceid' => 10, 'date' => '2026-12-01 10:00:00', 'gateway' => 'razorpay', 'transid' => 'pay_A1', 'amountin' => 500, 'fees' => 12, 'amountout' => 0],
        ['userid' => 1, 'invoiceid' => 12, 'date' => '2026-11-02 10:00:00', 'gateway' => 'razorpay', 'transid' => 'pay_B1', 'amountin' => 749, 'fees' => 0, 'amountout' => 0],
        ['userid' => 1, 'invoiceid' => 12, 'date' => '2026-11-03 10:00:00', 'gateway' => 'razorpay', 'transid' => 'rfnd_B1', 'amountin' => 0, 'fees' => 0, 'amountout' => 100],
    ]);

    echo "[1/6] Invoice details: lines, ledger, balance and what may be done...\n";
    $d = Api::getInvoiceDetails(1, 10)['invoice'];
    check(count($d['items']) === 1 && $d['items'][0]['amount_raw'] === 1499.0 && $d['items'][0]['type'] === 'Hosting', 'the line is inside invoice.items, with its raw amount and type');
    check($d['balance'] === '999.00' && $d['amount_paid'] === '500.00', 'balance 999.00 after a 500.00 part payment');
    check(count($d['transactions']) === 1 && $d['transactions'][0]['gateway'] === 'Razorpay' && $d['transactions'][0]['transid'] === 'pay_A1' && $d['transactions'][0]['kind'] === 'payment', 'ledger: the payment, gateway by its display name');
    check($d['can_take_payment'] && $d['can_cancel'] && $d['can_reissue'] && !$d['can_edit'] && !$d['is_draft'], 'unpaid: take payment, cancel, reissue; no edit');
    $p = Api::getInvoiceDetails(1, 12)['invoice'];
    check($p['transactions'][1]['kind'] === 'refund' && $p['balance'] === '100.00' && !$p['can_cancel'] && !$p['can_edit'] && !$p['can_reissue'], 'paid with a refund: ledger shows it; no cancel, edit or reissue');
    $dr = Api::getInvoiceDetails(1, 11)['invoice'];
    check($dr['is_draft'] && $dr['can_edit'] && $dr['can_publish'] && $dr['can_cancel'] && !$dr['can_take_payment'] && $dr['due_date_raw'] === '2026-12-11', 'draft: edit, publish, cancel; raw due date for the editor');

    echo "\n[2/6] Only a Draft is edited, through UpdateInvoice...\n";
    $r = post('mobile_invoice_edit', ['invoice_id' => 10, 'notes' => 'x']);
    check(($r['error_code'] ?? '') === 'invalid' && strpos($r['message'], 'Draft') !== false && !$GLOBALS['calls'], 'a published invoice is refused before any WHMCS call');
    $r = post('mobile_invoice_edit', [
        'invoice_id' => 11,
        'items'      => json_encode([['id' => 110, 'description' => 'Setup fee', 'amount' => 550, 'taxed' => true]]),
        'new_items'  => json_encode([['description' => 'SSL', 'amount' => 999.5, 'taxed' => false]]),
        'delete_ids' => json_encode([111]),
        'duedate'    => '2026-12-15',
        'notes'      => 'Reissued after call',
    ]);
    [$cmd, $params, $as] = lastCall();
    check($r['status'] === 'success' && $cmd === 'UpdateInvoice' && $as === 'aarav', 'draft edit: UpdateInvoice as the paired admin');
    check($params['itemdescription'] === [110 => 'Setup fee'] && $params['itemamount'] === [110 => 550.0] && $params['itemtaxed'] === [110 => true], 'changed line keyed by its line id (itemdescription/itemamount/itemtaxed)');
    check($params['newitemdescription'] === ['SSL'] && $params['newitemamount'] === [999.5] && $params['newitemtaxed'] === [false], 'new line as newitem* arrays');
    check($params['deletelineids'] === [111] && $params['duedate'] === '2026-12-15' && $params['notes'] === 'Reissued after call' && !isset($params['date']), 'removed line, new due date and notes; the date left alone');
    $r = post('mobile_invoice_edit', ['invoice_id' => 11, 'items' => json_encode([['id' => 120, 'description' => 'x', 'amount' => 1]])]);
    check(($r['error_code'] ?? '') === 'invalid' && !$GLOBALS['calls'], 'a line from another invoice is refused');
    $r = post('mobile_invoice_edit', ['invoice_id' => 11, 'delete_ids' => json_encode([110, 111])]);
    check(($r['error_code'] ?? '') === 'invalid' && strpos($r['message'], 'at least one line') !== false, 'removing every line is refused');
    $r = post('mobile_invoice_edit', ['invoice_id' => 11, 'duedate' => '15/12/2026']);
    check(($r['error_code'] ?? '') === 'invalid' && !$GLOBALS['calls'], 'a date not in YYYY-MM-DD is refused');
    $_SERVER['REQUEST_METHOD'] = 'GET';
    check((Ops::handle('mobile_invoice_edit', 1, ['invoice_id' => 11, 'notes' => 'x'])['error_code'] ?? '') === 'invalid', 'a GET is refused (changes need POST)');

    echo "\n[3/6] Publish a Draft...\n";
    $r = post('mobile_invoice_publish', ['invoice_id' => 11, 'email' => '1']);
    [$cmd, $params] = lastCall();
    check($r['status'] === 'success' && $cmd === 'UpdateInvoice' && !empty($params['publishandsendemail']) && !isset($params['publish']) && $r['invoice_status'] === 'Unpaid', 'publish and email: publishandsendemail, now Unpaid');
    $r = post('mobile_invoice_publish', ['invoice_id' => 11]);
    check(($r['error_code'] ?? '') === 'invalid' && !$GLOBALS['calls'], 'publishing a published invoice is refused');

    echo "\n[4/6] Cancel...\n";
    $r = post('mobile_invoice_cancel', ['invoice_id' => 12]);
    check(($r['error_code'] ?? '') === 'invalid' && strpos($r['message'], 'refunded') !== false && !$GLOBALS['calls'], 'a paid invoice is not cancelled (refund it in WHMCS)');
    $r = post('mobile_invoice_cancel', ['invoice_id' => 11]);
    [$cmd, $params] = lastCall();
    check($r['status'] === 'success' && $params['status'] === 'Cancelled' && $r['invoice_status'] === 'Cancelled', 'an unpaid invoice is cancelled with UpdateInvoice status Cancelled');

    echo "\n[5/6] Reissue an unpaid invoice as a Draft copy...\n";
    $r = post('mobile_invoice_reissue', ['invoice_id' => 10]);
    [$cmd, $params, $as] = lastCall();
    check($r['status'] === 'success' && $cmd === 'CreateInvoice' && $as === 'aarav' && $params['draft'] === true, 'CreateInvoice draft as the paired admin');
    check($params['itemdescription1'] === 'Starter Hosting (Dec)' && $params['itemamount1'] === 1499.0 && $params['itemtaxed1'] === true && $params['userid'] === 1 && $params['paymentmethod'] === 'razorpay' && $params['duedate'] === '2026-12-05', 'same client, line, tax flag, gateway and due date');
    check(($r['new_invoice_id'] ?? 0) > 12 && Capsule::table('tblinvoices')->where('id', 10)->value('status') === 'Unpaid', 'the new draft id comes back; the original stays until staff cancel it');
    check((post('mobile_invoice_reissue', ['invoice_id' => 12])['error_code'] ?? '') === 'invalid', 'a paid invoice is not reissued');

    echo "\n[6/6] A payment records its date and fees...\n";
    $r = post('mobile_invoice_add_payment', ['invoice_id' => 10, 'amount' => '200', 'gateway' => 'banktransfer', 'transaction_id' => 'NEFT123', 'date' => '2026-12-02', 'fees' => '5']);
    [$cmd, $params] = lastCall();
    check($r['status'] === 'success' && $cmd === 'AddInvoicePayment' && $params['date'] === '2026-12-02 12:00:00' && $params['fees'] === 5.0 && $params['transid'] === 'NEFT123', 'AddInvoicePayment with the chosen date, fees and transaction id');
    check(($r['balance'] ?? '') === '799.00', 'balance now 799.00');
    check((post('mobile_invoice_add_payment', ['invoice_id' => 10, 'amount' => '10', 'gateway' => 'banktransfer', 'date' => '2099-01-01'])['error_code'] ?? '') === 'invalid', 'a payment date in the future is refused');
    check((post('mobile_invoice_add_payment', ['invoice_id' => 10, 'amount' => '10', 'gateway' => 'banktransfer', 'fees' => '11'])['error_code'] ?? '') === 'invalid', 'fees above the amount are refused');
    check(\SahdevCloud\Lib\ModuleLogger::$errors === [], 'no errors logged by the service');

    echo "\n" . ($failures === 0 ? "PASS: all {$passes} checks\n" : "FAIL: {$failures} of " . ($passes + $failures) . " checks\n");
    exit($failures === 0 ? 0 : 1);
}
