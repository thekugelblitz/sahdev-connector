<?php
/**
 * Offline regression: staff-app invoices the WHMCS 9 way. Invoice details carry the lines (inside
 * `invoice`), the ledger and the balance; only a Draft is edited (UpdateInvoice item arrays,
 * new lines, removed lines, dates, notes) or published; a draft or unpaid invoice is cancelled;
 * an unpaid one is reissued as a Draft copy (CreateInvoice draft); a payment records its date
 * and fees. Every write goes through localAPI as the paired admin. Real SQL on in-memory SQLite
 * through illuminate/database (as test_incident_center.php); localAPI is recorded and scripted.
 * Services, as WHMCS's service page: mobile_service_info carries the editable fields, the servers of
 * the product's module and the gateways; mobile_service_edit sends only the changed fields to
 * UpdateClientProduct and refuses bad dates, cycles, servers and gateways.
 *
 *   php scratch/test_mobile_admin_edits.php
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
        const PERM_COPILOT_USE = 'copilot_use';
        const PERM_METRICS_VIEW = 'metrics_view';
        const PERM_OPS_ROLLBACK = 'ops_rollback';
        const PERM_INCIDENTS_MANAGE = 'incidents_manage';
        const PERM_SETTINGS_MANAGE = 'settings_manage';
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
            return ['result' => 'success', 'allowedpermissions' => 'List Invoices,Manage Invoice,Create Invoice,Add Transaction,Manage Credits,View Clients Products/Services,Edit Clients Products/Services,Perform Server Operations,View Clients Summary,Edit Clients Details,View Support Ticket,Allow Login as Client,Open New Ticket'];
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
    $s->create('tblconfiguration', function ($t) { $t->string('setting'); $t->text('value'); });
    Capsule::table('tblconfiguration')->insert(['setting' => 'SystemURL', 'value' => 'https://billing.example.in/']);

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

    echo "[1/10] Invoice details: lines, ledger, balance and what may be done...\n";
    $d = Api::getInvoiceDetails(1, 10)['invoice'];
    check(count($d['items']) === 1 && $d['items'][0]['amount_raw'] === 1499.0 && $d['items'][0]['type'] === 'Hosting', 'the line is inside invoice.items, with its raw amount and type');
    check($d['balance'] === '999.00' && $d['amount_paid'] === '500.00', 'balance 999.00 after a 500.00 part payment');
    check(count($d['transactions']) === 1 && $d['transactions'][0]['gateway'] === 'Razorpay' && $d['transactions'][0]['transid'] === 'pay_A1' && $d['transactions'][0]['kind'] === 'payment', 'ledger: the payment, gateway by its display name');
    check($d['can_take_payment'] && $d['can_cancel'] && $d['can_reissue'] && !$d['can_edit'] && !$d['is_draft'], 'unpaid: take payment, cancel, reissue; no edit');
    $p = Api::getInvoiceDetails(1, 12)['invoice'];
    check($p['transactions'][1]['kind'] === 'refund' && $p['balance'] === '100.00' && !$p['can_cancel'] && !$p['can_edit'] && !$p['can_reissue'], 'paid with a refund: ledger shows it; no cancel, edit or reissue');
    $dr = Api::getInvoiceDetails(1, 11)['invoice'];
    check($dr['is_draft'] && $dr['can_edit'] && $dr['can_publish'] && $dr['can_cancel'] && !$dr['can_take_payment'] && $dr['due_date_raw'] === '2026-12-11', 'draft: edit, publish, cancel; raw due date for the editor');
    check($d['total_display'] === '₹1,499.00' && $d['items'][0]['amount_display'] === '₹1,499.00' && $d['balance_display'] === '₹999.00' && $d['transactions'][0]['amount_display'] === '₹500.00' && $d['currency_code'] === 'INR', 'every amount carries the client\'s currency, as WHMCS shows the invoice');
    check($d['client_link'] === 'https://billing.example.in/viewinvoice.php?id=10', 'the client link is the WHMCS invoice address the client gets by email');
    $GLOBALS['answers']['CreateSsoToken'] = ['result' => 'success', 'redirect_url' => 'https://billing.example.in/oauth/singlesignon.php?access_token=one-time'];
    $v = post('mobile_invoice_view_as_client', ['invoice_id' => 10]);
    [$cmd, $params, $as] = lastCall();
    check($v['status'] === 'success' && $v['url'] === 'https://billing.example.in/oauth/singlesignon.php?access_token=one-time', 'View as client answers WHMCS\'s one-time sign-in address');
    check($cmd === 'CreateSsoToken' && $as === 'aarav' && $params === ['client_id' => 1, 'destination' => 'sso:custom_redirect', 'sso_redirect_path' => 'viewinvoice.php?id=10'], 'CreateSsoToken as the admin, for the invoice\'s client, landing on the invoice');
    unset($GLOBALS['answers']['CreateSsoToken']);
    check((post('mobile_invoice_view_as_client', ['invoice_id' => 999])['error_code'] ?? '') === 'not_found', 'an unknown invoice is refused');

    echo "\n[2/10] Only a Draft is edited, through UpdateInvoice...\n";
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
    // As WHMCS's input filter hands the app's form fields over: every " as &quot; (6.9.7).
    $r = post('mobile_invoice_edit', [
        'invoice_id' => 11,
        'items'      => htmlspecialchars(json_encode([['id' => 110, 'description' => 'Setup "fast" & more', 'amount' => 550, 'taxed' => true]]), ENT_QUOTES),
        'new_items'  => htmlspecialchars(json_encode([['description' => 'SSL', 'amount' => 999.5, 'taxed' => false]]), ENT_QUOTES),
    ]);
    [$cmd, $params] = lastCall();
    check($r['status'] === 'success' && $params['itemdescription'] === [110 => 'Setup "fast" & more'] && $params['newitemdescription'] === ['SSL'], 'line lists HTML-encoded by WHMCS are read, quotes and & kept');
    $r = post('mobile_invoice_edit', ['invoice_id' => 11, 'items' => json_encode([['id' => 120, 'description' => 'x', 'amount' => 1]])]);
    check(($r['error_code'] ?? '') === 'invalid' && !$GLOBALS['calls'], 'a line from another invoice is refused');
    $r = post('mobile_invoice_edit', ['invoice_id' => 11, 'delete_ids' => json_encode([110, 111])]);
    check(($r['error_code'] ?? '') === 'invalid' && strpos($r['message'], 'at least one line') !== false, 'removing every line is refused');
    $r = post('mobile_invoice_edit', ['invoice_id' => 11, 'duedate' => '15/12/2026']);
    check(($r['error_code'] ?? '') === 'invalid' && !$GLOBALS['calls'], 'a date not in YYYY-MM-DD is refused');
    $_SERVER['REQUEST_METHOD'] = 'GET';
    check((Ops::handle('mobile_invoice_edit', 1, ['invoice_id' => 11, 'notes' => 'x'])['error_code'] ?? '') === 'invalid', 'a GET is refused (changes need POST)');

    echo "\n[3/10] Publish a Draft...\n";
    $r = post('mobile_invoice_publish', ['invoice_id' => 11, 'email' => '1']);
    [$cmd, $params] = lastCall();
    check($r['status'] === 'success' && $cmd === 'UpdateInvoice' && !empty($params['publishandsendemail']) && !isset($params['publish']) && $r['invoice_status'] === 'Unpaid', 'publish and email: publishandsendemail, now Unpaid');
    $r = post('mobile_invoice_publish', ['invoice_id' => 11]);
    check(($r['error_code'] ?? '') === 'invalid' && !$GLOBALS['calls'], 'publishing a published invoice is refused');

    echo "\n[4/10] Cancel...\n";
    $r = post('mobile_invoice_cancel', ['invoice_id' => 12]);
    check(($r['error_code'] ?? '') === 'invalid' && strpos($r['message'], 'refunded') !== false && !$GLOBALS['calls'], 'a paid invoice is not cancelled (refund it in WHMCS)');
    $r = post('mobile_invoice_cancel', ['invoice_id' => 11]);
    [$cmd, $params] = lastCall();
    check($r['status'] === 'success' && $params['status'] === 'Cancelled' && $r['invoice_status'] === 'Cancelled', 'an unpaid invoice is cancelled with UpdateInvoice status Cancelled');

    echo "\n[5/10] Reissue an unpaid invoice as a Draft copy...\n";
    $r = post('mobile_invoice_reissue', ['invoice_id' => 10]);
    [$cmd, $params, $as] = lastCall();
    check($r['status'] === 'success' && $cmd === 'CreateInvoice' && $as === 'aarav' && $params['draft'] === true, 'CreateInvoice draft as the paired admin');
    check($params['itemdescription1'] === 'Starter Hosting (Dec)' && $params['itemamount1'] === 1499.0 && $params['itemtaxed1'] === true && $params['userid'] === 1 && $params['paymentmethod'] === 'razorpay' && $params['duedate'] === '2026-12-05', 'same client, line, tax flag, gateway and due date');
    check(($r['new_invoice_id'] ?? 0) > 12 && Capsule::table('tblinvoices')->where('id', 10)->value('status') === 'Unpaid', 'the new draft id comes back; the original stays until staff cancel it');
    check((post('mobile_invoice_reissue', ['invoice_id' => 12])['error_code'] ?? '') === 'invalid', 'a paid invoice is not reissued');

    echo "\n[6/10] A payment records its date and fees...\n";
    $r = post('mobile_invoice_add_payment', ['invoice_id' => 10, 'amount' => '200', 'gateway' => 'banktransfer', 'transaction_id' => 'NEFT123', 'date' => '2026-12-02', 'fees' => '5']);
    [$cmd, $params] = lastCall();
    check($r['status'] === 'success' && $cmd === 'AddInvoicePayment' && $params['date'] === '2026-12-02 12:00:00' && $params['fees'] === 5.0 && $params['transid'] === 'NEFT123', 'AddInvoicePayment with the chosen date, fees and transaction id');
    check(($r['balance'] ?? '') === '799.00', 'balance now 799.00');
    check((post('mobile_invoice_add_payment', ['invoice_id' => 10, 'amount' => '10', 'gateway' => 'banktransfer', 'date' => '2099-01-01'])['error_code'] ?? '') === 'invalid', 'a payment date in the future is refused');
    check((post('mobile_invoice_add_payment', ['invoice_id' => 10, 'amount' => '10', 'gateway' => 'banktransfer', 'fees' => '11'])['error_code'] ?? '') === 'invalid', 'fees above the amount are refused');

    echo "\n[7/10] Service edits, as WHMCS's service page...\n";
    $s->create('tblproductgroups', function ($t) { $t->increments('id'); $t->string('name'); });
    $s->create('tblproducts', function ($t) { $t->increments('id'); $t->integer('gid'); $t->string('name'); $t->string('servertype')->default(''); $t->integer('retired')->default(0); $t->integer('order')->default(0); });
    $s->create('tblservers', function ($t) { $t->increments('id'); $t->string('name'); $t->string('hostname')->default(''); $t->string('type'); $t->integer('disabled')->default(0); });
    $s->create('tblhosting', function ($t) {
        $t->increments('id'); $t->integer('userid'); $t->integer('packageid'); $t->integer('server')->default(0); $t->string('domain')->default(''); $t->string('username')->default('');
        $t->string('domainstatus'); $t->string('billingcycle'); $t->date('regdate')->nullable(); $t->date('nextduedate')->nullable(); $t->decimal('amount', 10, 2)->default(0); $t->decimal('firstpaymentamount', 10, 2)->default(0);
        $t->string('paymentmethod')->default(''); $t->text('notes')->nullable(); $t->string('dedicatedip')->default(''); $t->text('assignedips')->nullable();
        $t->integer('overideautosuspend')->default(0); $t->date('overidesuspenduntil')->nullable();
    });
    Capsule::table('tblproductgroups')->insert(['id' => 1, 'name' => 'Shared Hosting']);
    Capsule::table('tblproducts')->insert([['id' => 1, 'gid' => 1, 'name' => 'Business Hosting', 'servertype' => 'cpanel'], ['id' => 2, 'gid' => 1, 'name' => 'Business Plus', 'servertype' => 'cpanel']]);
    Capsule::table('tblservers')->insert([['id' => 1, 'name' => 'cp1', 'hostname' => 'cp1.example.in', 'type' => 'cpanel'], ['id' => 2, 'name' => 'cp2', 'hostname' => 'cp2.example.in', 'type' => 'cpanel'], ['id' => 3, 'name' => 'plesk1', 'hostname' => 'p1.example.in', 'type' => 'plesk']]);
    Capsule::table('tblhosting')->insert(['id' => 12, 'userid' => 1, 'packageid' => 1, 'server' => 2, 'domain' => 'ananya.design', 'username' => 'ananyad', 'domainstatus' => 'Active', 'billingcycle' => 'Annually',
        'regdate' => '2025-03-14', 'nextduedate' => '2027-03-14', 'amount' => 6999, 'firstpaymentamount' => 6999, 'paymentmethod' => 'razorpay', 'notes' => 'VIP', 'dedicatedip' => '']);
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $info = Ops::handle('mobile_service_info', 1, ['service_id' => 12]);
    check($info['can_edit'] === true && $info['edit']['nextduedate'] === '2027-03-14' && $info['edit']['recurringamount'] === '6999.00' && $info['edit']['server_id'] === 2 && $info['edit']['notes'] === 'VIP', 'service info carries the editable fields');
    check(array_column($info['servers'], 'name') === ['cp1', 'cp2'] && in_array('Biennially', $info['billing_cycles'], true) && count($info['gateways']) === 2, 'servers of the cPanel module only, WHMCS billing cycles, active gateways');
    $r = post('mobile_service_edit', ['service_id' => 12, 'nextduedate' => '2027-04-14', 'recurringamount' => '7499', 'billingcycle' => 'Biennially', 'server_id' => '1', 'notes' => 'VIP, moved', 'overideautosuspend' => '1', 'overidesuspenduntil' => '2027-01-01']);
    [$cmd, $params, $as] = lastCall();
    check($r['status'] === 'success' && $cmd === 'UpdateClientProduct' && $as === 'aarav' && $params['serviceid'] === 12, 'UpdateClientProduct as the paired admin');
    check($params['nextduedate'] === '2027-04-14' && $params['recurringamount'] === 7499.0 && $params['billingcycle'] === 'Biennially' && $params['serverid'] === 1 && $params['notes'] === 'VIP, moved' && $params['overideautosuspend'] === true && $params['overidesuspenduntil'] === '2027-01-01', 'only the sent fields, in WHMCS\'s parameter names');
    check(!isset($params['domain']) && !isset($params['serviceusername']) && !isset($params['paymentmethod']), 'fields not sent are left alone');
    check((post('mobile_service_edit', ['service_id' => 12, 'server_id' => '3'])['error_code'] ?? '') === 'invalid' && !$GLOBALS['calls'], 'a Plesk server for a cPanel product is refused');
    check((post('mobile_service_edit', ['service_id' => 12, 'billingcycle' => 'Weekly'])['error_code'] ?? '') === 'invalid', 'a cycle WHMCS does not have is refused');
    check((post('mobile_service_edit', ['service_id' => 12, 'nextduedate' => '14/04/2027'])['error_code'] ?? '') === 'invalid', 'a date not in YYYY-MM-DD is refused');
    check((post('mobile_service_edit', ['service_id' => 12, 'paymentmethod' => 'stripe'])['error_code'] ?? '') === 'invalid', 'an inactive gateway is refused');
    check((post('mobile_service_edit', ['service_id' => 12, 'domain' => 'two words.com'])['error_code'] ?? '') === 'invalid', 'a domain with spaces is refused');
    check((post('mobile_service_edit', ['service_id' => 12])['error_code'] ?? '') === 'invalid', 'nothing to change is refused');

    echo "\n[8/10] List sorts come only from the known keys...\n";
    $sortWith = function (string $list, string $sort): array {
        $rec = new class {
            public $order = [];
            public function orderBy($column, $direction) { $this->order[] = "{$column} {$direction}"; return $this; }
        };
        $m = new ReflectionMethod(Api::class, 'applyListSort');
        $m->setAccessible(true);
        $m->invoke(null, $rec, $list, $sort);
        return $rec->order;
    };
    check($sortWith('clients', 'name') === ['c.firstname asc', 'c.lastname asc'], 'clients by name');
    check($sortWith('clients', '') === ['c.id desc'] && $sortWith('clients', 'c.id; DROP TABLE x') === ['c.id desc'], 'no or unknown sort: the old order (newest first), nothing free-form');
    check($sortWith('services', 'next_due') === ['h.nextduedate asc'] && $sortWith('services', 'amount') === ['h.amount desc'], 'services by next due date and by amount');
    check($sortWith('invoices', 'due_soonest') === ['inv.duedate asc'] && $sortWith('invoices', 'total_high') === ['inv.total desc'], 'invoices by due date and by total');

    echo "\n[9/10] Client profile edits go through UpdateClient...\n";
    foreach (['phonenumber', 'address1', 'address2', 'city', 'state', 'postcode', 'country', 'tax_id', 'notes', 'status', 'defaultgateway'] as $col) {
        $s->table('tblclients', function ($t) use ($col) { $t->string($col)->default($col === 'status' ? 'Active' : ''); });
    }
    $s->table('tblclients', function ($t) { $t->integer('groupid')->default(0); });
    $s->create('tblclientgroups', function ($t) { $t->increments('id'); $t->string('groupname'); });
    Capsule::table('tblclientgroups')->insert([['id' => 2, 'groupname' => 'Resellers']]);
    Capsule::table('tblclients')->where('id', 1)->update(['phonenumber' => '+91 98450 00000', 'city' => 'Pune', 'country' => 'IN', 'notes' => 'Prefers email']);
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $ci = Ops::handle('mobile_client_edit_info', 1, ['client_id' => 1]);
    check($ci['can_edit'] === true && $ci['edit']['city'] === 'Pune' && $ci['edit']['country'] === 'IN' && $ci['edit']['notes'] === 'Prefers email' && $ci['edit']['status'] === 'Active', 'edit info carries the current profile');
    check($ci['statuses'] === ['Active', 'Inactive', 'Closed'] && $ci['groups'] === [['id' => 2, 'name' => 'Resellers']] && count($ci['gateways']) === 2, 'statuses, client groups and gateways to choose from');
    $r = post('mobile_client_edit', ['client_id' => 1, 'companyname' => 'Sharma Traders LLP', 'email' => 'accounts@sharmatraders.in', 'country' => 'in', 'groupid' => '2', 'notes' => "Prefers email\nVIP"]);
    [$cmd, $params, $as] = lastCall();
    check($r['status'] === 'success' && $cmd === 'UpdateClient' && $as === 'aarav' && $params['clientid'] === 1, 'UpdateClient as the paired admin');
    check($params['companyname'] === 'Sharma Traders LLP' && $params['email'] === 'accounts@sharmatraders.in' && $params['country'] === 'IN' && $params['groupid'] === 2 && $params['notes'] === "Prefers email\nVIP", 'only the sent fields; country upper-cased; notes kept as typed');
    check(!isset($params['firstname']) && !isset($params['status']), 'fields not sent are left alone');
    check((post('mobile_client_edit', ['client_id' => 1, 'email' => 'not-an-email'])['error_code'] ?? '') === 'invalid' && !$GLOBALS['calls'], 'a bad email is refused before WHMCS');
    check((post('mobile_client_edit', ['client_id' => 1, 'country' => 'India'])['error_code'] ?? '') === 'invalid', 'a country that is not a two-letter code is refused');
    check((post('mobile_client_edit', ['client_id' => 1, 'status' => 'Deleted'])['error_code'] ?? '') === 'invalid', 'an unknown status is refused');
    check((post('mobile_client_edit', ['client_id' => 1, 'groupid' => '9'])['error_code'] ?? '') === 'invalid', 'an unknown client group is refused');
    check((post('mobile_client_edit', ['client_id' => 1, 'firstname' => ''])['error_code'] ?? '') === 'invalid', 'an empty first name is refused');

    // The rest of WHMCS's profile: currency, language, switches, email preferences and custom fields.
    $s->table('tblclients', function ($t) { $t->string('language')->default(''); $t->integer('taxexempt')->default(0); $t->integer('latefeeoveride')->default(0); $t->integer('allow_sso')->default(1); $t->text('email_preferences')->nullable(); });
    $s->create('tblcustomfields', function ($t) { $t->increments('id'); $t->string('type'); $t->string('fieldname'); $t->string('fieldtype'); $t->text('fieldoptions')->default(''); $t->string('required')->default(''); $t->string('description')->default(''); $t->integer('sortorder')->default(0); });
    $s->create('tblcustomfieldsvalues', function ($t) { $t->increments('id'); $t->integer('fieldid'); $t->integer('relid'); $t->text('value'); });
    Capsule::table('tblcurrencies')->insert(['id' => 2, 'code' => 'USD', 'prefix' => '$', 'suffix' => '', 'default' => 0]);
    Capsule::table('tblcustomfields')->insert([
        ['id' => 5, 'type' => 'client', 'fieldname' => 'GSTIN', 'fieldtype' => 'text'],
        ['id' => 6, 'type' => 'client', 'fieldname' => 'Panel PIN', 'fieldtype' => 'password'],
        ['id' => 7, 'type' => 'product', 'fieldname' => 'Hostname', 'fieldtype' => 'text'],
    ]);
    Capsule::table('tblcustomfieldsvalues')->insert([['fieldid' => 5, 'relid' => 1, 'value' => '27AAAAA0000A1Z5'], ['fieldid' => 6, 'relid' => 1, 'value' => 'secret-pin']]);
    Capsule::table('tblclients')->where('id', 1)->update(['email_preferences' => json_encode(['general' => 1, 'invoice' => 0])]);
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $ci = Ops::handle('mobile_client_edit_info', 1, ['client_id' => 1]);
    check($ci['edit']['currency'] === 1 && $ci['edit']['taxexempt'] === false && $ci['edit']['allowsso'] === true && $ci['edit']['email_invoice'] === false && $ci['edit']['email_support'] === true, 'edit info carries currency, switches and email preferences (unset = on)');
    check(array_column($ci['flags'], 'key') === ['taxexempt', 'latefeeoveride', 'allowsso'], 'only the switches this WHMCS has are offered');
    check($ci['edit']['cf_5'] === '27AAAAA0000A1Z5' && !isset($ci['edit']['cf_6']) && array_column($ci['custom_fields'], 'name') === ['GSTIN'], 'client custom fields come along; password and product fields stay off the phone');
    check(count($ci['currencies']) === 2, 'currencies to choose from');
    $r = post('mobile_client_edit', ['client_id' => 1, 'currency' => '2', 'taxexempt' => '1', 'allowsso' => '0', 'email_invoice' => '1', 'cf_5' => '29BBBBB1111B1Z5']);
    [, $params] = lastCall();
    check($r['status'] === 'success' && $params['currency'] === 2 && $params['taxexempt'] === true && $params['allowSingleSignOn'] === false, 'currency and switches go to UpdateClient under WHMCS names');
    check($params['email_preferences'] === ['general' => 1, 'invoice' => 1, 'support' => 1, 'product' => 1, 'domain' => 1, 'affiliate' => 1], 'email preferences go as the whole set with the change');
    check(unserialize(base64_decode($params['customfields'])) === [5 => '29BBBBB1111B1Z5'], 'custom fields go as WHMCS customfields');
    check((post('mobile_client_edit', ['client_id' => 1, 'cf_6' => 'x'])['error_code'] ?? '') === 'invalid', 'a password custom field cannot be written from the phone');
    check((post('mobile_client_edit', ['client_id' => 1, 'currency' => '9'])['error_code'] ?? '') === 'invalid', 'an unknown currency is refused');

    echo "\n[10/10] A ticket's related service...\n";
    $s->create('tbltickets', function ($t) { $t->increments('id'); $t->string('tid'); $t->integer('userid'); $t->string('service')->default(''); });
    $s->create('tbldomains', function ($t) { $t->increments('id'); $t->integer('userid'); $t->string('domain'); $t->string('status'); });
    Capsule::table('tbltickets')->insert(['id' => 48213, 'tid' => 'WXT-482130', 'userid' => 1, 'service' => '']);
    Capsule::table('tbldomains')->insert([['id' => 7, 'userid' => 1, 'domain' => 'ananya.design', 'status' => 'Active'], ['id' => 8, 'userid' => 9, 'domain' => 'other.in', 'status' => 'Active']]);
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $o = Ops::handle('mobile_ticket_service_options', 1, ['ticket_id' => 48213]);
    check($o['current'] === null && array_column($o['services'], 'ref') === ['S12'] && array_column($o['domains'], 'ref') === ['D7'], 'no related service yet; the client\'s service and domain are offered');
    // A new ticket has no ticket yet: the same list comes by client.
    $co = Ops::handle('mobile_client_service_options', 1, ['client_id' => 1]);
    check($co['status'] === 'success' && array_column($co['services'], 'ref') === ['S12'] && array_column($co['domains'], 'ref') === ['D7'], 'a new ticket gets the client\'s services and domains by client');
    check((Ops::handle('mobile_client_service_options', 1, ['client_id' => 404])['error_code'] ?? '') === 'not_found', 'an unknown client is refused');
    $r = post('mobile_ticket_set_service', ['ticket_id' => 48213, 'ref' => 's12']);
    check($r['current']['ref'] === 'S12' && Capsule::table('tbltickets')->where('id', 48213)->value('service') === 'S12', 'linked to the client\'s service (S12)');
    check((post('mobile_ticket_set_service', ['ticket_id' => 48213, 'ref' => 'D8'])['error_code'] ?? '') === 'invalid' && Capsule::table('tbltickets')->where('id', 48213)->value('service') === 'S12', 'another client\'s domain is refused');
    check((post('mobile_ticket_set_service', ['ticket_id' => 48213, 'ref' => 'X1'])['error_code'] ?? '') === 'invalid', 'a reference that is not S or D is refused');
    $r = post('mobile_ticket_set_service', ['ticket_id' => 48213, 'ref' => '']);
    check($r['current'] === null && Capsule::table('tbltickets')->where('id', 48213)->value('service') === '', 'unlinked');
    $_SERVER['REQUEST_METHOD'] = 'GET';
    check((Ops::handle('mobile_ticket_set_service', 1, ['ticket_id' => 48213, 'ref' => 'D7'])['error_code'] ?? '') === 'invalid', 'a GET is refused (changes need POST)');

    check(\SahdevCloud\Lib\ModuleLogger::$errors === [], 'no errors logged by the service');

    echo "\n" . ($failures === 0 ? "PASS: all {$passes} checks\n" : "FAIL: {$failures} of " . ($passes + $failures) . " checks\n");
    exit($failures === 0 ? 0 : 1);
}
