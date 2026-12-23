<?php
/**
 * Offline regression: the staff app's ticket list matches WHMCS admin's Support Tickets page
 * (supporttickets.php). Only the admin's support departments (none: none), merged tickets left
 * out, WHMCS's views (Awaiting Reply, All Active, My Flagged, each status, Any) with the same
 * counts and nothing more, the oldest last reply first by default, and the other sorts. Also the
 * rule for opening one ticket outside the admin's departments ("Access All Tickets Directly").
 * Real SQL on in-memory SQLite through illuminate/database (as test_incident_center.php).
 *
 *   php scratch/test_mobile_ticket_list.php
 */

namespace SahdevCloud\Lib {
    class ModuleLogger
    {
        public static function warning(...$a) {}
        public static function debug(...$a) {}
        public static function error(...$a) {}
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
        const PERM_OPS_ROLLBACK = 'ops_rollback';
        const PERM_INCIDENTS_MANAGE = 'incidents_manage';
        const PERM_SETTINGS_MANAGE = 'settings_manage';
        const PERM_METRICS_VIEW = 'metrics_view';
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

    // Role permissions per admin username, as GetAdminDetails returns them.
    $GLOBALS['role'] = [
        'alice' => ['List Support Tickets', 'View Support Ticket'],
        'dave'  => ['List Support Tickets', 'View Support Ticket'],
        'erin'  => ['List Support Tickets', 'View Support Ticket', 'Access All Tickets Directly'],
    ];
    function localAPI($command, $params = [], $admin = '')
    {
        if ($command === 'GetAdminDetails') {
            return ['result' => 'success', 'allowedpermissions' => implode(',', $GLOBALS['role'][$admin] ?? [])];
        }
        return ['result' => 'error', 'message' => "unexpected {$command}"];
    }

    $root = dirname(__DIR__);
    foreach (['MobileAccess', 'MobileApiService'] as $file) {
        $src = preg_replace('/^\s*require_once [^\n]*\n/m', '', file_get_contents($root . "/lib/{$file}.php"));
        eval('?>' . $src);
    }

    use SahdevCloud\Lib\MobileAccess;
    use SahdevCloud\Lib\MobileApiService as Api;
    use WHMCS\Database\Capsule;

    $failures = 0;
    $passes = 0;
    function check($cond, string $label): void
    {
        global $failures, $passes;
        if ($cond) { $passes++; echo "  [PASS] {$label}\n"; } else { $failures++; echo "  [FAIL] {$label}\n"; }
    }
    function ids(array $r): array { return array_map(function ($t) { return $t['id']; }, $r['tickets']); }

    $s = Capsule::schema();
    $s->create('tblticketstatuses', function ($t) { $t->increments('id'); $t->string('title'); $t->string('color'); $t->integer('sortorder'); $t->integer('showactive'); $t->integer('showawaiting'); $t->integer('autoclose')->default(0); });
    $s->create('tblticketdepartments', function ($t) { $t->increments('id'); $t->string('name'); });
    $s->create('tblclients', function ($t) { $t->increments('id'); $t->string('firstname'); $t->string('lastname'); });
    $s->create('tbladmins', function ($t) { $t->increments('id'); $t->string('username'); $t->string('firstname')->default(''); $t->string('lastname')->default(''); $t->integer('disabled')->default(0); $t->string('supportdepts')->default(''); });
    $s->create('tbltickets', function ($t) {
        $t->increments('id'); $t->string('tid'); $t->integer('did'); $t->integer('userid')->default(0); $t->string('name')->default(''); $t->string('email')->default('');
        $t->string('title'); $t->string('status'); $t->string('urgency')->default('Medium'); $t->integer('flag')->default(0);
        $t->dateTime('date'); $t->dateTime('lastreply')->nullable(); $t->integer('merged_ticket_id')->default(0);
    });

    // WHMCS's own statuses plus one an admin added, in a sort order that is not the id order.
    Capsule::table('tblticketstatuses')->insert([
        ['id' => 1, 'title' => 'Open', 'color' => '#779500', 'sortorder' => 1, 'showactive' => 1, 'showawaiting' => 1],
        ['id' => 2, 'title' => 'Answered', 'color' => '#000000', 'sortorder' => 2, 'showactive' => 1, 'showawaiting' => 0],
        ['id' => 3, 'title' => 'Customer-Reply', 'color' => '#ff0000', 'sortorder' => 3, 'showactive' => 1, 'showawaiting' => 1],
        ['id' => 4, 'title' => 'Closed', 'color' => '#888888', 'sortorder' => 10, 'showactive' => 0, 'showawaiting' => 0],
        ['id' => 5, 'title' => 'On Hold', 'color' => '#224488', 'sortorder' => 5, 'showactive' => 1, 'showawaiting' => 0],
        ['id' => 6, 'title' => 'In Progress', 'color' => '#cc0000', 'sortorder' => 6, 'showactive' => 1, 'showawaiting' => 0],
        ['id' => 7, 'title' => 'Waiting on Vendor', 'color' => '#aa7700', 'sortorder' => 4, 'showactive' => 1, 'showawaiting' => 0],
    ]);
    Capsule::table('tblticketdepartments')->insert([['id' => 1, 'name' => 'Technical'], ['id' => 2, 'name' => 'Billing'], ['id' => 3, 'name' => 'Sales']]);
    Capsule::table('tblclients')->insert([['id' => 1, 'firstname' => 'Ann', 'lastname' => 'Lee']]);
    Capsule::table('tbladmins')->insert([
        ['id' => 1, 'username' => 'alice', 'firstname' => '', 'lastname' => '', 'supportdepts' => ''],
        ['id' => 2, 'username' => 'dave', 'firstname' => 'Dave', 'lastname' => 'Ng', 'supportdepts' => '1,3'],
        ['id' => 3, 'username' => 'erin', 'firstname' => '', 'lastname' => '', 'supportdepts' => ''],
    ]);
    $t = function ($id, $did, $status, $lastreply, $extra = []) {
        return array_merge([
            'id' => $id, 'tid' => 'TCK-' . $id, 'did' => $did, 'userid' => 1, 'title' => "Ticket {$id}", 'status' => $status,
            'urgency' => 'Medium', 'flag' => 0, 'date' => '2026-12-01 09:00:' . sprintf('%02d', $id), 'lastreply' => $lastreply, 'merged_ticket_id' => 0,
        ], $extra);
    };
    Capsule::table('tbltickets')->insert([
        $t(1, 1, 'Open', '2026-12-04 10:00:00'),
        $t(2, 1, 'Customer-Reply', '2026-12-04 08:00:00', ['urgency' => 'High']),
        $t(3, 1, 'Answered', '2026-12-04 09:00:00'),
        $t(4, 3, 'Waiting on Vendor', '2026-12-03 12:00:00', ['flag' => 2]),
        $t(5, 3, 'Closed', '2026-12-02 12:00:00', ['flag' => 2]),
        $t(6, 2, 'Open', '2026-12-04 07:00:00'),                               // Billing: not dave's
        $t(7, 1, 'Open', '2026-12-04 06:00:00', ['merged_ticket_id' => 1]),    // merged into #1
        $t(8, 1, 'In Progress', '2026-12-04 11:00:00', ['urgency' => 'Low', 'flag' => 2, 'title' => 'Mail bounce']),
    ]);

    echo "[1/6] Only the admin's departments, merged tickets left out...\n";
    $all = Api::getTickets(2, 'all');
    check(ids($all) === [5, 4, 2, 3, 1, 8], 'Any Status for dave (Technical, Sales): no Billing ticket, no merged ticket, oldest last reply first');
    check($all['total'] === 6 && $all['counts']['total'] === 6, 'the total counts the same tickets (6)');
    $byId = array_column($all['tickets'], null, 'id');
    check($byId[4]['assigned_staff'] === 'Dave Ng' && $byId[1]['assigned_staff'] === '', 'each ticket names who it is assigned to');
    check(array_key_exists('insight', $byId[1]), 'each ticket carries an insight key (null when none)');
    check($all['sort'] === 'lastreply_asc', 'the default sort is WHMCS\'s: oldest last reply first');

    echo "\n[2/6] WHMCS's views and counts, no more and no less...\n";
    $aw = Api::getTickets(2, 'awaiting_reply');
    check(ids($aw) === [2, 1], 'Awaiting Reply = statuses marked "Include in Awaiting Reply" (Customer-Reply, Open)');
    $act = Api::getTickets(2, 'active');
    check(ids($act) === [4, 2, 3, 1, 8], 'All Active = statuses marked active, the added "Waiting on Vendor" included, Closed left out');
    $fl = Api::getTickets(2, 'flagged');
    check(ids($fl) === [4, 8], 'My Flagged = active tickets flagged to dave (the closed one left out)');
    $wv = Api::getTickets(2, 'waiting_on_vendor');
    check(ids($wv) === [4], 'one status by its key: Waiting on Vendor');
    $byTitle = Api::getTickets(2, 'Customer-Reply');
    check(ids($byTitle) === [2], 'one status by its title: Customer-Reply');
    $labels = array_map(function ($f) { return $f['label'] . '=' . $f['count']; }, $all['filters']);
    check($labels === ['Awaiting Reply=2', 'All Active=5', 'My Flagged=2', 'Open=1', 'Answered=1', 'Customer-Reply=1', 'Waiting on Vendor=1', 'On Hold=0', 'In Progress=1', 'Closed=1', 'Any Status=6'],
        'filters: WHMCS\'s views, then each status in its sort order, then Any Status, with counts: ' . implode(', ', $labels));

    echo "\n[3/6] Search narrows the list, not the counts...\n";
    $sr = Api::getTickets(2, 'all', 'Mail bounce');
    check(ids($sr) === [8] && $sr['total'] === 1 && $sr['counts']['total'] === 6, 'search finds #8; the view counts stay as they were');

    echo "\n[4/6] Sorts...\n";
    check(ids(Api::getTickets(2, 'all', '', 1, 25, 'lastreply_desc')) === [8, 1, 3, 2, 4, 5], 'newest last reply first');
    check(ids(Api::getTickets(2, 'all', '', 1, 25, 'date_desc')) === [8, 5, 4, 3, 2, 1], 'newest opened first');
    check(array_slice(ids(Api::getTickets(2, 'active', '', 1, 25, 'priority')), 0, 1) === [2] && ids(Api::getTickets(2, 'active', '', 1, 25, 'priority'))[4] === 8, 'priority: High first, Low last');
    check(ids(Api::getTickets(2, 'all', '', 1, 25, 'drop table')) === [5, 4, 2, 3, 1, 8], 'an unknown sort falls back to the default (no free-form ORDER BY)');
    $p2 = Api::getTickets(2, 'all', '', 2, 5);
    check(ids($p2) === [8] && $p2['total'] === 6, 'page 2 of 5 holds the sixth ticket');

    echo "\n[5/6] No departments assigned: no tickets, and why...\n";
    $none = Api::getTickets(1, 'all');
    check($none['tickets'] === [] && $none['total'] === 0 && strpos($none['notice'] ?? '', 'not assigned to any ticket departments') !== false, 'alice (no departments) sees no tickets and the WHMCS reason');
    check($none['counts']['total'] === 0 && count($none['filters']) === 11, 'her counts are zero; the views are still listed');

    echo "\n[6/6] Opening one ticket outside the admin's departments...\n";
    check(MobileAccess::denial('mobile_ticket_detail', 2, ['ticket_id' => 1]) === null, 'dave opens a Technical ticket');
    $d = MobileAccess::denial('mobile_ticket_detail', 2, ['ticket_id' => 6]);
    check(($d['error_code'] ?? '') === 'forbidden', 'dave cannot open a Billing ticket');
    check(MobileAccess::denial('mobile_ticket_detail', 1, ['ticket_id' => 6])['error_code'] === 'forbidden', 'alice (no departments, no "Access All Tickets Directly") cannot open one');
    check(MobileAccess::denial('mobile_ticket_detail', 3, ['ticket_id' => 6]) === null, 'erin (no departments, "Access All Tickets Directly") opens it, as in WHMCS');

    echo "\n" . ($failures === 0 ? "PASS: all {$passes} checks\n" : "FAIL: {$failures} of " . ($passes + $failures) . " checks\n");
    exit($failures === 0 ? 0 : 1);
}
