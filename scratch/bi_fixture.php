<?php
/**
 * The WHMCS tables the Business reports read, as far as they read them, for the offline tests
 * (test_bi.php, test_bi_checks.php). Column names and meanings follow WHMCS 8; nothing here is real data.
 */

use WHMCS\Database\Capsule;

function bi_schema(): void
{
    $s = Capsule::schema();
    $s->create('tblcurrencies', function ($t) {
        $t->increments('id'); $t->string('code'); $t->string('prefix')->default(''); $t->string('suffix')->default('');
        $t->integer('format')->default(1); $t->decimal('rate', 10, 5)->default(1); $t->integer('default')->default(0);
    });
    $s->create('tblclients', function ($t) {
        $t->increments('id'); $t->string('firstname')->default(''); $t->string('lastname')->default(''); $t->string('companyname')->default('');
        $t->integer('currency')->default(1); $t->integer('groupid')->default(0); $t->string('status')->default('Active');
        $t->dateTime('lastlogin')->nullable(); $t->string('country')->default('');
    });
    $s->create('tblclientgroups', function ($t) { $t->increments('id'); $t->string('groupname'); $t->decimal('discountpercent', 10, 2)->default(0); });
    $s->create('tblproducts', function ($t) {
        $t->increments('id'); $t->string('name'); $t->string('type')->default('hostingaccount'); $t->string('servertype')->default('cpanel');
        $t->string('configoption1')->default(''); $t->string('paytype')->default('recurring'); $t->integer('gid')->default(0);
    });
    $s->create('tbladdons', function ($t) { $t->increments('id'); $t->string('name'); });
    $s->create('tblpricing', function ($t) {
        $t->increments('id'); $t->string('type')->default('product'); $t->integer('currency'); $t->integer('relid');
        foreach (['monthly', 'quarterly', 'semiannually', 'annually', 'biennially', 'triennially'] as $cycle) { $t->decimal($cycle, 16, 2)->default(-1); }
    });
    $s->create('tblhosting', function ($t) {
        $t->increments('id'); $t->integer('userid'); $t->integer('packageid')->default(0); $t->integer('server')->default(0);
        $t->date('regdate')->nullable(); $t->string('domain')->default(''); $t->string('domainstatus')->default('Active');
        $t->decimal('amount', 16, 2)->default(0); $t->string('billingcycle')->default('Monthly'); $t->date('nextduedate')->nullable();
        $t->string('username')->default(''); $t->integer('promoid')->default(0); $t->integer('diskusage')->default(0);
        $t->integer('disklimit')->default(0); $t->integer('bwusage')->default(0); $t->integer('bwlimit')->default(0); $t->date('termination_date')->nullable();
    });
    $s->create('tblhostingaddons', function ($t) {
        $t->increments('id'); $t->integer('hostingid')->default(0); $t->integer('userid'); $t->integer('addonid')->default(0); $t->string('name')->default('');
        $t->string('status')->default('Active'); $t->decimal('recurring', 16, 2)->default(0); $t->string('billingcycle')->default('Monthly'); $t->date('nextduedate')->nullable();
        $t->date('regdate')->nullable();
    });
    $s->create('tbldomains', function ($t) {
        $t->increments('id'); $t->integer('userid'); $t->string('domain'); $t->string('status')->default('Active');
        $t->decimal('recurringamount', 16, 2)->default(0); $t->integer('registrationperiod')->default(1); $t->date('nextduedate')->nullable(); $t->integer('donotrenew')->default(0);
        $t->date('registrationdate')->nullable();
    });
    $s->create('tblinvoices', function ($t) {
        $t->increments('id'); $t->integer('userid'); $t->date('date')->nullable(); $t->date('duedate')->nullable(); $t->dateTime('datepaid')->nullable();
        $t->dateTime('last_capture_attempt')->nullable(); $t->decimal('total', 16, 2)->default(0); $t->decimal('credit', 16, 2)->default(0); $t->string('status')->default('Unpaid');
    });
    $s->create('tblinvoiceitems', function ($t) {
        $t->increments('id'); $t->integer('invoiceid'); $t->integer('userid'); $t->string('type')->default(''); $t->integer('relid')->default(0);
        $t->string('description')->default(''); $t->decimal('amount', 16, 2)->default(0); $t->date('duedate')->nullable();
    });
    $s->create('tblaccounts', function ($t) {
        $t->increments('id'); $t->integer('userid'); $t->integer('currency')->default(0); $t->string('gateway')->default(''); $t->dateTime('date');
        $t->string('description')->default(''); $t->decimal('amountin', 16, 2)->default(0); $t->decimal('fees', 16, 2)->default(0); $t->decimal('amountout', 16, 2)->default(0);
        $t->decimal('rate', 16, 5)->default(1); $t->string('transid')->default(''); $t->integer('invoiceid')->default(0);
    });
    $s->create('tbltickets', function ($t) {
        $t->increments('id'); $t->integer('userid')->default(0); $t->dateTime('date'); $t->string('admin')->default(''); $t->dateTime('lastreply')->nullable();
        // 6.10.30: support quality
        $t->string('status')->default('Open'); $t->integer('did')->default(1); $t->integer('merged_ticket_id')->default(0);
    });
    $s->create('tblticketreplies', function ($t) { $t->increments('id'); $t->integer('tid'); $t->dateTime('date'); $t->string('admin')->default(''); $t->integer('rating')->default(0); });
    $s->create('tblticketdepartments', function ($t) { $t->increments('id'); $t->string('name'); });
    $s->create('tblsahdevcli_mobile_fcm_tokens', function ($t) { $t->increments('id'); $t->integer('admin_id'); $t->boolean('is_active')->default(1); });
    // 6.10.26: what the client reports read
    $s->create('tblcancelrequests', function ($t) { $t->increments('id'); $t->dateTime('date'); $t->integer('relid'); $t->text('reason')->nullable(); $t->string('type')->default('End of Billing Period'); });
    $s->create('tblproduct_upgrade_products', function ($t) { $t->increments('id'); $t->integer('product_id'); $t->integer('upgrade_product_id'); });
    $s->create('tblconfiguration', function ($t) { $t->increments('id'); $t->string('setting'); $t->text('value')->nullable(); });
    // 6.10.29: what the profit and pricing reports read
    $s->create('tblservers', function ($t) { $t->increments('id'); $t->string('name')->default(''); $t->string('ipaddress')->default(''); $t->string('hostname')->default(''); $t->decimal('monthlycost', 16, 2)->default(0); });
    $s->create('tblproductgroups', function ($t) { $t->increments('id'); $t->string('name'); });
    $s->create('tblpromotions', function ($t) {
        $t->increments('id'); $t->string('code'); $t->string('type')->default('Percentage'); $t->decimal('value', 16, 2)->default(0); $t->integer('recurring')->default(0);
    });
    $s->create('tblpaymentgateways', function ($t) { $t->increments('id'); $t->string('gateway'); $t->string('setting'); $t->text('value')->nullable(); });
    $s->create('tblsahdevcli_incident_tickets', function ($t) { $t->increments('id'); $t->integer('incident_id'); $t->integer('ticket_id'); });
    $s->create('tbladmins', function ($t) { $t->increments('id'); $t->string('username')->default(''); $t->string('firstname')->default(''); $t->string('lastname')->default(''); });
    $s->create('tblsahdevcli_settings', function ($t) { $t->increments('id'); $t->boolean('business_reports')->default(0); });
    Capsule::table('tblsahdevcli_settings')->insert(['business_reports' => 0]);
    $s->create('tblsahdevcli_server_telemetry', function ($t) {
        $t->increments('id'); $t->integer('server_id'); $t->string('server_name')->nullable(); $t->string('server_type')->default('cpanel');
        $t->boolean('is_reachable')->default(1); $t->longText('accounts_data_json')->nullable(); $t->dateTime('last_polled_at');
    });
}
