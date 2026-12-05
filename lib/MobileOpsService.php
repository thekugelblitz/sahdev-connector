<?php

namespace SahdevCloud\Lib;

use WHMCS\Database\Capsule;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

/**
 * MobileOpsService
 *
 * The WHMCS admin work the staff app needs beyond chat and tickets: a dashboard, orders, domains,
 * a global search, invoice payments/credit and service module commands.
 *
 * Every action checks the paired admin's own WHMCS role permissions (names as WHMCS stores them,
 * read through GetAdminDetails) and fails closed when they cannot be read. Writes also need the
 * Sahdev "ops_execute" permission and a POST, and go through WHMCS localAPI as that admin, so
 * WHMCS runs its normal hooks, emails, registrar/module calls and activity log entries.
 */
class MobileOpsService
{
    /** action => [method, WHMCS permissions (all required), Sahdev permission or null, is write] */
    private const ACTIONS = [
        'mobile_dashboard'            => ['dashboard', [], null, false],
        'mobile_search'               => ['search', [], null, false],
        'mobile_orders'               => ['orders', ['View Orders'], null, false],
        'mobile_order_detail'         => ['orderDetail', ['View Order Details'], null, false],
        'mobile_order_action'         => ['orderAction', ['View Order Details'], PermissionService::PERM_OPS_EXECUTE, true],
        'mobile_domains'              => ['domains', ['List Domains'], null, false],
        'mobile_domain_detail'        => ['domainDetail', ['View Clients Domains'], null, false],
        'mobile_domain_action'        => ['domainAction', ['View Clients Domains', 'Perform Registrar Operations'], PermissionService::PERM_OPS_EXECUTE, true],
        'mobile_invoice_billing'      => ['invoiceBilling', ['List Invoices'], null, false],
        'mobile_invoice_add_payment'  => ['addPayment', ['Manage Invoice', 'Add Transaction'], PermissionService::PERM_OPS_EXECUTE, true],
        'mobile_invoice_apply_credit' => ['applyCredit', ['Manage Invoice', 'Manage Credits'], PermissionService::PERM_OPS_EXECUTE, true],
        'mobile_invoice_edit'         => ['invoiceEdit', ['Manage Invoice'], PermissionService::PERM_OPS_EXECUTE, true],
        'mobile_invoice_publish'      => ['invoicePublish', ['Manage Invoice'], PermissionService::PERM_OPS_EXECUTE, true],
        'mobile_invoice_cancel'       => ['invoiceCancel', ['Manage Invoice'], PermissionService::PERM_OPS_EXECUTE, true],
        'mobile_invoice_reissue'      => ['invoiceReissue', ['Manage Invoice', 'Create Invoice'], PermissionService::PERM_OPS_EXECUTE, true],
        'mobile_invoice_view_as_client' => ['invoiceViewAsClient', ['List Invoices', 'Allow Login as Client'], null, true],
        'mobile_service_info'         => ['serviceInfo', ['View Clients Products/Services'], null, false],
        'mobile_service_command'      => ['serviceCommand', ['View Clients Products/Services', 'Perform Server Operations'], PermissionService::PERM_OPS_EXECUTE, true],
        'mobile_service_edit'         => ['serviceEdit', ['View Clients Products/Services', 'Edit Clients Products/Services'], PermissionService::PERM_OPS_EXECUTE, true],
        'mobile_client_edit_info'     => ['clientEditInfo', ['View Clients Summary'], null, false],
        'mobile_client_edit'          => ['clientEdit', ['View Clients Summary', 'Edit Clients Details'], PermissionService::PERM_OPS_EXECUTE, true],
        'mobile_ticket_service_options' => ['ticketServiceOptions', ['View Support Ticket'], null, false],
        'mobile_ticket_set_service'   => ['ticketSetService', ['View Support Ticket'], null, true],
        'mobile_client_service_options' => ['clientServiceOptions', ['Open New Ticket'], null, false],
    ];

    private const EDIT_SERVICE = 'Edit Clients Products/Services';

    /** @var array<int, array<string, bool>|null> */
    private static $permCache = [];
    /** @var array<int, string> */
    private static $usernames = [];
    /** @var array<int, object>|null */
    private static $currencies = null;

    /** Sahdev permission per write action, merged into ajax.php's $actionPermissionMap. */
    public static function sahdevPermissionMap(): array
    {
        $map = [];
        foreach (self::ACTIONS as $action => $def) {
            if ($def[2] !== null) {
                $map[$action] = $def[2];
            }
        }
        return $map;
    }

    public static function handle(string $action, int $adminId, array $input): array
    {
        if (!isset(self::ACTIONS[$action])) {
            return self::fail('Unknown action.', 'invalid');
        }
        [$method, $whmcsPerms, $sahdevPerm, $isWrite] = self::ACTIONS[$action];

        if ($isWrite && strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') {
            return self::fail('Changes must be sent as POST.', 'invalid');
        }
        if ($sahdevPerm !== null && !PermissionService::hasPermission($adminId, $sahdevPerm)) {
            return self::denied(["Sahdev: {$sahdevPerm}"]);
        }
        $missing = self::missingPermissions($adminId, $whmcsPerms);
        if ($missing) {
            return self::denied($missing);
        }

        try {
            return call_user_func([self::class, $method], $adminId, $input);
        } catch (\Throwable $e) {
            ModuleLogger::error('MobileOps', "{$action} failed: " . $e->getMessage());
            return self::fail('The request could not be completed. Details are in the Sahdev module log.', 'failed');
        }
    }

    // ── Permissions ───────────────────────────────────────────────────────────

    /**
     * The admin's WHMCS role permissions as a name set, or null when they cannot be read
     * (callers then deny everything).
     */
    public static function whmcsPermissions(int $adminId): ?array
    {
        if (array_key_exists($adminId, self::$permCache)) {
            return self::$permCache[$adminId];
        }
        $perms = null;
        if (self::adminUsername($adminId) !== '') {
            $res = self::api('GetAdminDetails', [], $adminId);
            if (($res['result'] ?? '') === 'success' && isset($res['allowedpermissions'])) {
                $names = array_filter(array_map('trim', explode(',', (string) $res['allowedpermissions'])), 'strlen');
                $perms = array_fill_keys($names, true);
            }
        }
        return self::$permCache[$adminId] = $perms;
    }

    private static function can(int $adminId, string $permission): bool
    {
        $perms = self::whmcsPermissions($adminId);
        return $perms !== null && isset($perms[$permission]);
    }

    private static function missingPermissions(int $adminId, array $required): array
    {
        $missing = [];
        foreach ($required as $permission) {
            if (!self::can($adminId, $permission)) {
                $missing[] = $permission;
            }
        }
        return $missing;
    }

    // ── Dashboard ─────────────────────────────────────────────────────────────

    private static function dashboard(int $adminId, array $in): array
    {
        $today = date('Y-m-d');
        $cur = self::defaultCurrency();
        $out = [
            'status'           => 'success',
            'generated_at'     => date('Y-m-d H:i:s'),
            'income'           => null,
            'orders_pending'   => null,
            'tickets_awaiting' => null,
            'invoices_overdue' => null,
            'domains_expiring' => null,
            'staff_online'     => null,
            'hidden'           => [],
        ];

        $sections = [
            'income' => ['View Income Totals', function () use ($today, $cur) {
                $sum = function (string $from) {
                    return (float) Capsule::table('tblaccounts')
                        ->where('date', '>=', $from)
                        ->where('rate', '>', 0)
                        ->sum(Capsule::raw('(amountin - fees - amountout) / rate'));
                };
                $day = $sum($today . ' 00:00:00');
                $month = $sum(date('Y-m-01') . ' 00:00:00');
                return [
                    'today'         => self::num($day),
                    'today_display' => self::money($day, $cur),
                    'month'         => self::num($month),
                    'month_display' => self::money($month, $cur),
                ];
            }],
            'orders_pending' => ['View Orders', function () {
                return Capsule::table('tblorders')->where('status', 'Pending')->count();
            }],
            'tickets_awaiting' => ['List Support Tickets', function () use ($adminId) {
                $q = Capsule::table('tbltickets')
                    ->whereIn('status', self::awaitingStatuses())
                    ->where('merged_ticket_id', 0);
                $depts = self::deptScope($adminId);
                if ($depts !== null) {
                    $q->whereIn('did', $depts ?: [0]);
                }
                return $q->count();
            }],
            'invoices_overdue' => ['List Invoices', function () use ($today) {
                return Capsule::table('tblinvoices')->where('status', 'Unpaid')->where('duedate', '<', $today)->count();
            }],
            'domains_expiring' => ['List Domains', function () use ($today) {
                return Capsule::table('tbldomains')
                    ->where('status', 'Active')
                    ->where('expirydate', '>=', $today)
                    ->where('expirydate', '<=', date('Y-m-d', strtotime('+30 days')))
                    ->count();
            }],
            'staff_online' => ['Main Homepage', function () {
                return self::staffOnline();
            }],
        ];

        foreach ($sections as $key => [$permission, $read]) {
            if (!self::can($adminId, $permission)) {
                $out['hidden'][] = $key;
                continue;
            }
            try {
                $out[$key] = $read();
            } catch (\Throwable $e) {
                ModuleLogger::warning('MobileOps', "dashboard {$key}: " . $e->getMessage());
            }
        }
        return $out;
    }

    private static function staffOnline(): array
    {
        $since = date('Y-m-d H:i:s', time() - 900);
        $people = [];
        $webUsers = Capsule::table('tbladminlog')->where('lastvisit', '>=', $since)->get(['adminusername']);
        $usernames = [];
        foreach ($webUsers as $row) {
            $usernames[(string) $row->adminusername] = true;
        }
        $appIds = [];
        try {
            foreach (Capsule::table('tblsahdevcli_mobile_tokens')->where('is_revoked', 0)->where('last_active_at', '>=', $since)->get(['admin_id']) as $row) {
                $appIds[(int) $row->admin_id] = true;
            }
        } catch (\Throwable $e) {
            // Table missing on a fresh install: only the web list counts.
        }
        if (!$usernames && !$appIds) {
            return [];
        }
        $admins = Capsule::table('tbladmins')->where('disabled', 0)->get(['id', 'username', 'firstname', 'lastname']);
        foreach ($admins as $a) {
            $web = isset($usernames[(string) $a->username]);
            $app = isset($appIds[(int) $a->id]);
            if ($web || $app) {
                $people[] = ['name' => trim($a->firstname . ' ' . $a->lastname) ?: (string) $a->username, 'web' => $web, 'app' => $app];
            }
        }
        return $people;
    }

    // ── Search ────────────────────────────────────────────────────────────────

    private static function search(int $adminId, array $in): array
    {
        $q = trim((string) ($in['q'] ?? ''));
        if (strlen($q) < 2 || strlen($q) > 100) {
            return self::fail('Type 2 to 100 characters to search.', 'invalid');
        }
        $like = '%' . addcslashes($q, '%_\\') . '%';
        $id = ctype_digit($q) ? (int) $q : 0;
        $out = ['status' => 'success', 'query' => $q, 'results' => [], 'hidden' => []];

        $groups = [
            'clients' => ['List Clients', function () use ($like, $id) {
                $rows = Capsule::table('tblclients')
                    ->where(function ($w) use ($like, $id) {
                        $w->where('firstname', 'like', $like)->orWhere('lastname', 'like', $like)
                            ->orWhere('companyname', 'like', $like)->orWhere('email', 'like', $like);
                        if ($id) {
                            $w->orWhere('id', $id);
                        }
                    })
                    ->orderBy('id', 'desc')->limit(5)
                    ->get(['id', 'firstname', 'lastname', 'companyname', 'email', 'status']);
                $items = [];
                foreach ($rows as $r) {
                    $items[] = ['id' => (int) $r->id, 'title' => self::clientName($r), 'subtitle' => (string) $r->email, 'status' => (string) $r->status];
                }
                return $items;
            }],
            'tickets' => ['List Support Tickets', function () use ($adminId, $like, $q) {
                $query = Capsule::table('tbltickets')
                    ->where('merged_ticket_id', 0)
                    ->where(function ($w) use ($like, $q) {
                        $w->where('tid', $q)->orWhere('title', 'like', $like);
                    });
                $depts = self::deptScope($adminId);
                if ($depts !== null) {
                    $query->whereIn('did', $depts ?: [0]);
                }
                $items = [];
                foreach ($query->orderBy('id', 'desc')->limit(5)->get(['id', 'tid', 'title', 'status']) as $r) {
                    $items[] = ['id' => (int) $r->id, 'title' => (string) $r->title, 'subtitle' => '#' . $r->tid, 'status' => (string) $r->status];
                }
                return $items;
            }],
            'invoices' => ['List Invoices', function () use ($id, $q) {
                $rows = Capsule::table('tblinvoices as i')
                    ->leftJoin('tblclients as c', 'i.userid', '=', 'c.id')
                    ->where(function ($w) use ($id, $q) {
                        $w->where('i.invoicenum', $q);
                        if ($id) {
                            $w->orWhere('i.id', $id);
                        }
                    })
                    ->orderBy('i.id', 'desc')->limit(5)
                    ->get(['i.id', 'i.invoicenum', 'i.total', 'i.status', 'c.firstname', 'c.lastname', 'c.companyname', 'c.currency']);
                $items = [];
                foreach ($rows as $r) {
                    $items[] = [
                        'id'       => (int) $r->id,
                        'title'    => 'Invoice #' . ($r->invoicenum ?: $r->id),
                        'subtitle' => self::clientName($r) . ' · ' . self::money($r->total, self::currency($r->currency)),
                        'status'   => (string) $r->status,
                    ];
                }
                return $items;
            }],
            'domains' => ['List Domains', function () use ($like) {
                $items = [];
                foreach (Capsule::table('tbldomains')->where('domain', 'like', $like)->orderBy('id', 'desc')->limit(5)->get(['id', 'domain', 'status', 'expirydate']) as $r) {
                    $items[] = ['id' => (int) $r->id, 'title' => (string) $r->domain, 'subtitle' => 'Expires ' . self::ymd($r->expirydate), 'status' => (string) $r->status];
                }
                return $items;
            }],
            'services' => ['List Services', function () use ($like, $q) {
                $rows = Capsule::table('tblhosting as h')
                    ->leftJoin('tblproducts as p', 'h.packageid', '=', 'p.id')
                    ->where(function ($w) use ($like, $q) {
                        $w->where('h.domain', 'like', $like)->orWhere('h.username', $q)->orWhere('h.dedicatedip', $q);
                    })
                    ->orderBy('h.id', 'desc')->limit(5)
                    ->get(['h.id', 'h.domain', 'h.domainstatus', 'p.name as product']);
                $items = [];
                foreach ($rows as $r) {
                    $items[] = ['id' => (int) $r->id, 'title' => (string) ($r->product ?: 'Service'), 'subtitle' => (string) $r->domain, 'status' => (string) $r->domainstatus];
                }
                return $items;
            }],
            'orders' => ['View Orders', function () use ($id, $q) {
                $rows = Capsule::table('tblorders as o')
                    ->leftJoin('tblclients as c', 'o.userid', '=', 'c.id')
                    ->where(function ($w) use ($id, $q) {
                        $w->where('o.ordernum', $q);
                        if ($id) {
                            $w->orWhere('o.id', $id);
                        }
                    })
                    ->orderBy('o.id', 'desc')->limit(5)
                    ->get(['o.id', 'o.ordernum', 'o.status', 'c.firstname', 'c.lastname', 'c.companyname']);
                $items = [];
                foreach ($rows as $r) {
                    $items[] = ['id' => (int) $r->id, 'title' => 'Order #' . $r->id, 'subtitle' => self::clientName($r), 'status' => (string) $r->status];
                }
                return $items;
            }],
        ];

        foreach ($groups as $key => [$permission, $find]) {
            if (!self::can($adminId, $permission)) {
                $out['hidden'][] = $key;
                continue;
            }
            $out['results'][$key] = $find();
        }
        return $out;
    }

    // ── Orders ────────────────────────────────────────────────────────────────

    private static function orders(int $adminId, array $in): array
    {
        $statuses = ['pending' => 'Pending', 'active' => 'Active', 'fraud' => 'Fraud', 'cancelled' => 'Cancelled'];
        $filter = strtolower((string) ($in['status'] ?? 'pending'));
        [$page, $limit] = self::paging($in);

        $q = Capsule::table('tblorders as o')
            ->leftJoin('tblclients as c', 'o.userid', '=', 'c.id')
            ->leftJoin('tblinvoices as i', 'o.invoiceid', '=', 'i.id');
        if (isset($statuses[$filter])) {
            $q->where('o.status', $statuses[$filter]);
        }
        $search = trim((string) ($in['search'] ?? ''));
        if ($search !== '') {
            $like = '%' . addcslashes($search, '%_\\') . '%';
            $q->where(function ($w) use ($search, $like) {
                $w->where('o.ordernum', $search)->orWhere('c.firstname', 'like', $like)
                    ->orWhere('c.lastname', 'like', $like)->orWhere('c.companyname', 'like', $like)->orWhere('c.email', 'like', $like);
                if (ctype_digit($search)) {
                    $w->orWhere('o.id', (int) $search);
                }
            });
        }
        $total = (clone $q)->count();
        $rows = $q->orderBy('o.id', 'desc')->offset(($page - 1) * $limit)->limit($limit)->get([
            'o.id', 'o.ordernum', 'o.date', 'o.amount', 'o.status', 'o.paymentmethod', 'o.invoiceid', 'o.userid',
            'c.firstname', 'c.lastname', 'c.companyname', 'c.currency', 'i.status as invoice_status',
        ]);

        $orders = [];
        foreach ($rows as $r) {
            $orders[] = [
                'id'             => (int) $r->id,
                'ordernum'       => (string) $r->ordernum,
                'date'           => self::ymd($r->date),
                'client_id'      => (int) $r->userid,
                'client_name'    => self::clientName($r),
                'amount'         => self::num($r->amount),
                'amount_display' => self::money($r->amount, self::currency($r->currency)),
                'status'         => (string) $r->status,
                'payment_method' => (string) $r->paymentmethod,
                'invoice_id'     => (int) $r->invoiceid,
                'invoice_status' => (string) ($r->invoice_status ?? ''),
            ];
        }
        return ['status' => 'success', 'orders' => $orders, 'total' => $total, 'page' => $page, 'limit' => $limit];
    }

    private static function orderDetail(int $adminId, array $in): array
    {
        $id = (int) ($in['order_id'] ?? 0);
        $o = Capsule::table('tblorders as o')
            ->leftJoin('tblclients as c', 'o.userid', '=', 'c.id')
            ->leftJoin('tblinvoices as i', 'o.invoiceid', '=', 'i.id')
            ->where('o.id', $id)
            ->first(['o.*', 'c.firstname', 'c.lastname', 'c.companyname', 'c.email', 'c.currency', 'i.status as invoice_status']);
        if (!$o) {
            return self::fail('Order not found.', 'not_found');
        }
        $cur = self::currency($o->currency);

        $items = [];
        $modules = [];
        $pendingDomain = false;
        $services = Capsule::table('tblhosting as h')->leftJoin('tblproducts as p', 'h.packageid', '=', 'p.id')
            ->where('h.orderid', $id)->get(['h.id', 'h.domain', 'h.billingcycle', 'h.firstpaymentamount', 'h.domainstatus', 'h.server', 'p.name as product', 'p.servertype']);
        foreach ($services as $s) {
            $module = (string) ($s->servertype ?? '');
            if ($module !== '' && $s->domainstatus === 'Pending') {
                $modules[$module] = true;
            }
            $items[] = ['type' => 'service', 'id' => (int) $s->id, 'title' => (string) ($s->product ?: 'Service'), 'subtitle' => trim($s->domain . ' · ' . $s->billingcycle, ' ·'), 'amount_display' => self::money($s->firstpaymentamount, $cur), 'status' => (string) $s->domainstatus, 'module' => $module, 'server_id' => (int) $s->server];
        }
        foreach (Capsule::table('tbldomains')->where('orderid', $id)->get(['id', 'domain', 'type', 'registrationperiod', 'firstpaymentamount', 'status', 'registrar']) as $d) {
            $pendingDomain = $pendingDomain || strpos((string) $d->status, 'Pending') === 0;
            $items[] = ['type' => 'domain', 'id' => (int) $d->id, 'title' => (string) $d->domain, 'subtitle' => $d->type . ' · ' . (int) $d->registrationperiod . ' yr', 'amount_display' => self::money($d->firstpaymentamount, $cur), 'status' => (string) $d->status, 'registrar' => (string) $d->registrar];
        }
        // What WHMCS's own order page offers when accepting: a server per new service, a registrar per new domain.
        $accept = null;
        if ($o->status === 'Pending') {
            $servers = [];
            foreach (array_keys($modules) as $module) {
                $servers[$module] = self::serversFor($module);
            }
            $accept = ['servers' => (object) $servers, 'registrars' => $pendingDomain ? self::registrars() : []];
        }
        foreach (Capsule::table('tblhostingaddons')->where('orderid', $id)->get(['id', 'name', 'addonid', 'setupfee', 'recurring', 'status']) as $a) {
            $name = (string) $a->name;
            if ($name === '' && (int) $a->addonid > 0) {
                $name = (string) Capsule::table('tbladdons')->where('id', (int) $a->addonid)->value('name');
            }
            $items[] = ['type' => 'addon', 'id' => (int) $a->id, 'title' => $name ?: 'Addon', 'subtitle' => 'Addon', 'amount_display' => self::money((float) $a->setupfee + (float) $a->recurring, $cur), 'status' => (string) $a->status];
        }

        return [
            'status' => 'success',
            'order'  => [
                'id'             => (int) $o->id,
                'ordernum'       => (string) $o->ordernum,
                'date'           => self::ymd($o->date),
                'status'         => (string) $o->status,
                'client_id'      => (int) $o->userid,
                'client_name'    => self::clientName($o),
                'client_email'   => (string) $o->email,
                'amount_display' => self::money($o->amount, $cur),
                'payment_method' => (string) $o->paymentmethod,
                'invoice_id'     => (int) $o->invoiceid,
                'invoice_status' => (string) ($o->invoice_status ?? ''),
                'promo_code'     => (string) ($o->promocode ?? ''),
                'ip_address'     => (string) ($o->ipaddress ?? ''),
                'fraud_module'   => (string) ($o->fraudmodule ?? ''),
                'fraud_output'   => substr((string) ($o->fraudoutput ?? ''), 0, 2000),
                'notes'          => (string) ($o->notes ?? ''),
                'items'          => $items,
                'accept'         => $accept,
            ],
        ];
    }

    /** Activated registrar modules (WHMCS keeps settings rows only for those), with their display names. */
    private static function registrars(): array
    {
        $out = [];
        foreach (Capsule::table('tblregistrars')->orderBy('registrar', 'asc')->get(['registrar']) as $r) {
            $module = (string) $r->registrar;
            if ($module === '' || isset($out[$module])) {
                continue;
            }
            $name = ucfirst($module);
            try {
                if (class_exists('\WHMCS\Module\Registrar')) {
                    $m = new \WHMCS\Module\Registrar();
                    if ($m->load($module)) {
                        $name = (string) ($m->getDisplayName() ?: $name);
                    }
                }
            } catch (\Throwable $e) {
                // The module name is good enough when the module will not load.
            }
            $out[$module] = ['module' => $module, 'name' => $name];
        }
        return array_values($out);
    }

    /**
     * The server and registrar picks from the app's accept form ("server_<serviceId>",
     * "registrar_<domainId>"), checked against this order's pending items. Returns
     * [services => [id => serverId], domains => [id => registrar]] or an error string.
     */
    private static function acceptPicks(int $orderId, array $in)
    {
        $services = [];
        $domains = [];
        $registrars = null;
        foreach ($in as $key => $value) {
            if (preg_match('/^server_(\d+)$/', (string) $key, $m)) {
                $s = Capsule::table('tblhosting as h')->leftJoin('tblproducts as p', 'h.packageid', '=', 'p.id')
                    ->where('h.id', (int) $m[1])->where('h.orderid', $orderId)->first(['h.id', 'h.server', 'h.domainstatus', 'p.servertype']);
                $serverId = (int) $value;
                if (!$s || $s->domainstatus !== 'Pending' || (string) $s->servertype === '') {
                    return 'Service #' . (int) $m[1] . ' is not a new service on this order.';
                }
                if (!Capsule::table('tblservers')->where('id', $serverId)->where('type', (string) $s->servertype)->exists()) {
                    return 'That server does not run this product\'s module.';
                }
                $services[(int) $s->id] = [$serverId, (int) $s->server];
            } elseif (preg_match('/^registrar_(\d+)$/', (string) $key, $m)) {
                $d = Capsule::table('tbldomains')->where('id', (int) $m[1])->where('orderid', $orderId)->first(['id', 'status', 'registrar']);
                $module = trim((string) $value);
                if (!$d || strpos((string) $d->status, 'Pending') !== 0) {
                    return 'Domain #' . (int) $m[1] . ' is not a new domain on this order.';
                }
                $registrars = $registrars ?? array_column(self::registrars(), 'module');
                if ($module !== '' && !in_array($module, $registrars, true)) {
                    return 'That registrar is not activated in WHMCS.';
                }
                $domains[(int) $d->id] = [$module, (string) $d->registrar];
            }
        }
        return ['services' => $services, 'domains' => $domains];
    }

    private static function orderAction(int $adminId, array $in): array
    {
        $commands = ['accept' => 'AcceptOrder', 'cancel' => 'CancelOrder', 'fraud' => 'FraudOrder', 'pending' => 'PendingOrder'];
        $op = strtolower((string) ($in['op'] ?? ''));
        $id = (int) ($in['order_id'] ?? 0);
        if (!isset($commands[$op])) {
            return self::fail('Choose accept, cancel, fraud or pending.', 'invalid');
        }
        $order = Capsule::table('tblorders')->where('id', $id)->first(['id', 'userid', 'status']);
        if (!$order) {
            return self::fail('Order not found.', 'not_found');
        }
        $params = ['orderid' => $id];
        $picked = [];
        if ($op === 'accept') {
            foreach (['send_email' => 'sendemail', 'autosetup' => 'autosetup', 'send_registrar' => 'sendregistrar'] as $key => $param) {
                if (array_key_exists($key, $in)) {
                    $params[$param] = self::flag($in[$key]);
                }
            }
            $picks = self::acceptPicks($id, $in);
            if (is_string($picks)) {
                return self::fail($picks, 'invalid');
            }
            // Each item keeps its own pick, as on WHMCS's order page; AcceptOrder then provisions with them.
            foreach ($picks['services'] as $serviceId => [$serverId, $was]) {
                if ($serverId !== $was) {
                    $set = self::api('UpdateClientProduct', ['serviceid' => $serviceId, 'serverid' => $serverId], $adminId);
                    if (($set['result'] ?? '') !== 'success') {
                        return self::fail('Could not set the server of service #' . $serviceId . ': ' . self::apiMessage($set), 'failed');
                    }
                    $picked[] = "service #{$serviceId} on server #{$serverId}";
                }
            }
            foreach ($picks['domains'] as $domainId => [$registrar, $was]) {
                if ($registrar !== $was) {
                    $set = self::api('UpdateClientDomain', ['domainid' => $domainId, 'registrar' => $registrar], $adminId);
                    if (($set['result'] ?? '') !== 'success') {
                        return self::fail('Could not set the registrar of domain #' . $domainId . ': ' . self::apiMessage($set), 'failed');
                    }
                    $picked[] = "domain #{$domainId} with " . ($registrar === '' ? 'no registrar' : $registrar);
                }
            }
            // When one pick covers every new item, AcceptOrder is told too, so it cannot fall back to another.
            $pendingServices = Capsule::table('tblhosting')->where('orderid', $id)->where('domainstatus', 'Pending')->count();
            $servers = array_unique(array_column($picks['services'], 0));
            if ($pendingServices > 0 && count($picks['services']) === $pendingServices && count($servers) === 1) {
                $params['serverid'] = reset($servers);
            }
            $pendingDomains = Capsule::table('tbldomains')->where('orderid', $id)->where('status', 'like', 'Pending%')->count();
            $regs = array_unique(array_column($picks['domains'], 0));
            if ($pendingDomains > 0 && count($picks['domains']) === $pendingDomains && count($regs) === 1 && reset($regs) !== '') {
                $params['registrar'] = reset($regs);
            }
        }
        $res = self::api($commands[$op], $params, $adminId);
        if (($res['result'] ?? '') !== 'success') {
            return self::fail(self::apiMessage($res), 'failed');
        }
        self::log($adminId, "{$commands[$op]} order #{$id}" . ($picked ? ' (' . implode(', ', $picked) . ')' : ''), (int) $order->userid);
        return [
            'status'     => 'success',
            'order_id'   => $id,
            'old_status' => (string) $order->status,
            'new_status' => (string) Capsule::table('tblorders')->where('id', $id)->value('status'),
        ];
    }

    // ── Domains ───────────────────────────────────────────────────────────────

    private static function domains(int $adminId, array $in): array
    {
        $filter = strtolower((string) ($in['status'] ?? 'expiring'));
        [$page, $limit] = self::paging($in);
        $today = date('Y-m-d');

        $q = Capsule::table('tbldomains as d')->leftJoin('tblclients as c', 'd.userid', '=', 'c.id');
        if ($filter === 'expiring') {
            $q->where('d.status', 'Active')->where('d.expirydate', '>=', $today)->where('d.expirydate', '<=', date('Y-m-d', strtotime('+30 days')));
        } elseif ($filter === 'expired') {
            $q->whereIn('d.status', ['Active', 'Expired', 'Grace', 'Redemption'])->where('d.expirydate', '<', $today)->where('d.expirydate', '>', '1971-01-01');
        } elseif (in_array($filter, ['active', 'pending', 'cancelled', 'transferred'], true)) {
            $q->where('d.status', $filter === 'pending' ? 'Pending' : ucfirst($filter));
        }
        $search = trim((string) ($in['search'] ?? ''));
        if ($search !== '') {
            $q->where('d.domain', 'like', '%' . addcslashes($search, '%_\\') . '%');
        }
        $total = (clone $q)->count();
        $rows = $q->orderBy($filter === 'expiring' ? 'd.expirydate' : 'd.id', $filter === 'expiring' ? 'asc' : 'desc')
            ->offset(($page - 1) * $limit)->limit($limit)
            ->get(['d.id', 'd.domain', 'd.status', 'd.expirydate', 'd.registrar', 'd.recurringamount', 'd.donotrenew', 'd.userid', 'c.firstname', 'c.lastname', 'c.companyname', 'c.currency']);

        $domains = [];
        foreach ($rows as $r) {
            $domains[] = [
                'id'                => (int) $r->id,
                'domain'            => (string) $r->domain,
                'status'            => (string) $r->status,
                'expiry_date'       => self::ymd($r->expirydate),
                'days_left'         => self::daysLeft($r->expirydate),
                'registrar'         => (string) $r->registrar,
                'recurring_display' => self::money($r->recurringamount, self::currency($r->currency)),
                'auto_renew'        => empty($r->donotrenew),
                'client_id'         => (int) $r->userid,
                'client_name'       => self::clientName($r),
            ];
        }
        return ['status' => 'success', 'domains' => $domains, 'total' => $total, 'page' => $page, 'limit' => $limit];
    }

    private static function domainDetail(int $adminId, array $in): array
    {
        $id = (int) ($in['domain_id'] ?? 0);
        $d = Capsule::table('tbldomains as d')->leftJoin('tblclients as c', 'd.userid', '=', 'c.id')
            ->where('d.id', $id)->first(['d.*', 'c.firstname', 'c.lastname', 'c.companyname', 'c.currency']);
        if (!$d) {
            return self::fail('Domain not found.', 'not_found');
        }
        $domain = [
            'id'                => (int) $d->id,
            'domain'            => (string) $d->domain,
            'status'            => (string) $d->status,
            'registration_date' => self::ymd($d->registrationdate),
            'expiry_date'       => self::ymd($d->expirydate),
            'next_due_date'     => self::ymd($d->nextduedate),
            'days_left'         => self::daysLeft($d->expirydate),
            'registrar'         => (string) $d->registrar,
            'period_years'      => (int) $d->registrationperiod,
            'recurring_display' => self::money($d->recurringamount, self::currency($d->currency)),
            'auto_renew'        => empty($d->donotrenew),
            'id_protection'     => !empty($d->idprotection),
            'dns_management'    => !empty($d->dnsmanagement),
            'client_id'         => (int) $d->userid,
            'client_name'       => self::clientName($d),
        ];

        // Lock and nameservers come live from the registrar, so only for admins allowed to run registrar commands.
        $live = null;
        if ((string) $d->registrar !== '' && self::can($adminId, 'Perform Registrar Operations')) {
            $live = ['lock' => null, 'nameservers' => [], 'error' => null];
            $lock = self::api('DomainGetLockingStatus', ['domainid' => $id], $adminId);
            if (($lock['result'] ?? '') === 'success') {
                $live['lock'] = strtolower((string) ($lock['lockstatus'] ?? '')) ?: null;
            } else {
                $live['error'] = self::apiMessage($lock);
            }
            $ns = self::api('DomainGetNameservers', ['domainid' => $id], $adminId);
            if (($ns['result'] ?? '') === 'success') {
                for ($i = 1; $i <= 5; $i++) {
                    if (!empty($ns["ns{$i}"])) {
                        $live['nameservers'][] = (string) $ns["ns{$i}"];
                    }
                }
            } elseif ($live['error'] === null) {
                $live['error'] = self::apiMessage($ns);
            }
        }
        return ['status' => 'success', 'domain' => $domain, 'registrar_live' => $live];
    }

    private static function domainAction(int $adminId, array $in): array
    {
        $op = strtolower((string) ($in['op'] ?? ''));
        $id = (int) ($in['domain_id'] ?? 0);
        $d = Capsule::table('tbldomains')->where('id', $id)->first(['id', 'userid', 'domain', 'registrar']);
        if (!$d) {
            return self::fail('Domain not found.', 'not_found');
        }
        if ((string) $d->registrar === '') {
            return self::fail('This domain has no registrar module set in WHMCS.', 'invalid');
        }

        $result = ['status' => 'success', 'domain_id' => $id, 'op' => $op];
        if ($op === 'lock' || $op === 'unlock') {
            $res = self::api('DomainUpdateLockingStatus', ['domainid' => $id, 'lockstatus' => $op === 'lock'], $adminId);
            $what = $op === 'lock' ? 'Locked' : 'Unlocked';
        } elseif ($op === 'nameservers') {
            $ns = self::nameservers($in['nameservers'] ?? []);
            if ($ns === null) {
                return self::fail('Give 2 to 5 valid nameserver hostnames.', 'invalid');
            }
            $params = ['domainid' => $id];
            foreach ($ns as $i => $host) {
                $params['ns' . ($i + 1)] = $host;
            }
            $res = self::api('DomainUpdateNameservers', $params, $adminId);
            $what = 'Changed nameservers of';
            $result['nameservers'] = $ns;
        } elseif ($op === 'renew') {
            $res = self::api('DomainRenew', ['domainid' => $id], $adminId);
            $what = 'Sent a registrar renewal for';
        } elseif ($op === 'epp') {
            $res = self::api('DomainRequestEPP', ['domainid' => $id], $adminId);
            $what = 'Requested the EPP code of';
            // Some registrars return the code, others email it to the registrant.
            $result['epp_code'] = ($res['result'] ?? '') === 'success' && !empty($res['eppcode']) ? (string) $res['eppcode'] : null;
        } else {
            return self::fail('Choose lock, unlock, nameservers, renew or epp.', 'invalid');
        }

        if (($res['result'] ?? '') !== 'success') {
            return self::fail(self::apiMessage($res), 'failed');
        }
        self::log($adminId, "{$what} domain {$d->domain} (#{$id})", (int) $d->userid);
        return $result;
    }

    /** Normalised nameserver list, or null when it is not 2 to 5 valid hostnames. */
    public static function nameservers($raw): ?array
    {
        $list = is_array($raw) ? $raw : preg_split('/[\s,]+/', (string) $raw);
        $hosts = [];
        foreach ($list as $host) {
            $host = rtrim(strtolower(trim((string) $host)), '.');
            if ($host === '') {
                continue;
            }
            if (strlen($host) > 253 || !preg_match('/^(?=.{1,253}$)([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9-]{2,63}$/', $host)) {
                return null;
            }
            $hosts[] = $host;
        }
        $hosts = array_values(array_unique($hosts));
        return count($hosts) >= 2 && count($hosts) <= 5 ? $hosts : null;
    }

    // ── Invoices: payments and credit ─────────────────────────────────────────

    private static function invoiceBilling(int $adminId, array $in): array
    {
        $inv = self::invoiceState((int) ($in['invoice_id'] ?? 0));
        if (!$inv) {
            return self::fail('Invoice not found.', 'not_found');
        }
        $gateways = [];
        foreach (Capsule::table('tblpaymentgateways')->where('setting', 'name')->orderBy('order', 'asc')->get(['gateway', 'value']) as $g) {
            $gateways[] = ['module' => (string) $g->gateway, 'name' => (string) $g->value];
        }
        $cur = self::currency($inv['currency_id']);
        return [
            'status'  => 'success',
            'invoice' => [
                'id'                     => $inv['id'],
                'invoicenum'             => $inv['invoicenum'],
                'status'                 => $inv['status'],
                'client_id'              => $inv['client_id'],
                'client_name'            => $inv['client_name'],
                'total'                  => self::num($inv['total']),
                'total_display'          => self::money($inv['total'], $cur),
                'balance'                => self::num($inv['balance']),
                'balance_display'        => self::money($inv['balance'], $cur),
                'client_credit'          => self::num($inv['client_credit']),
                'client_credit_display'  => self::money($inv['client_credit'], $cur),
                'payment_method'         => $inv['payment_method'],
                'can_take_payment'       => self::payable($inv),
            ],
            'gateways' => $gateways,
        ];
    }

    private static function addPayment(int $adminId, array $in): array
    {
        $inv = self::invoiceState((int) ($in['invoice_id'] ?? 0));
        if (!$inv) {
            return self::fail('Invoice not found.', 'not_found');
        }
        if (!self::payable($inv)) {
            return self::fail("Invoice is {$inv['status']} with nothing left to pay.", 'invalid');
        }
        $amount = round((float) ($in['amount'] ?? 0), 2);
        if ($amount <= 0 || $amount > round($inv['balance'], 2)) {
            return self::fail('Amount must be more than 0 and not above the balance of ' . self::num($inv['balance']) . '.', 'invalid');
        }
        $gateway = (string) ($in['gateway'] ?? '');
        $known = Capsule::table('tblpaymentgateways')->where('setting', 'name')->where('gateway', $gateway)->exists();
        if (!$known) {
            return self::fail('Choose an active payment gateway.', 'invalid');
        }
        $transId = substr(trim((string) ($in['transaction_id'] ?? '')), 0, 100) ?: 'SAHDEV-MOBILE-' . date('YmdHis');
        // The payment date and gateway fees, as on WHMCS's own Add Payment form (default: now, no fee).
        $when = date('Y-m-d H:i:s');
        if (!empty($in['date'])) {
            $d = \DateTime::createFromFormat('Y-m-d', (string) $in['date']);
            if (!$d || $d->format('Y-m-d') !== $in['date'] || $in['date'] > date('Y-m-d')) {
                return self::fail('The payment date must be YYYY-MM-DD and not in the future.', 'invalid');
            }
            $when = $in['date'] === date('Y-m-d') ? $when : $in['date'] . ' 12:00:00';
        }
        $fees = round((float) ($in['fees'] ?? 0), 2);
        if ($fees < 0 || $fees > $amount) {
            return self::fail('Fees must be between 0 and the payment amount.', 'invalid');
        }

        $params = [
            'invoiceid' => $inv['id'],
            'transid'   => $transId,
            'amount'    => $amount,
            'gateway'   => $gateway,
            'date'      => $when,
        ];
        if ($fees > 0) {
            $params['fees'] = $fees;
        }
        $res = self::api('AddInvoicePayment', $params, $adminId);
        if (($res['result'] ?? '') !== 'success') {
            return self::fail(self::apiMessage($res), 'failed');
        }
        self::log($adminId, "Added a payment of {$amount} ({$gateway}, {$transId}) to invoice #{$inv['id']}", $inv['client_id']);
        return self::invoiceAfter($inv['id']);
    }

    private static function applyCredit(int $adminId, array $in): array
    {
        $inv = self::invoiceState((int) ($in['invoice_id'] ?? 0));
        if (!$inv) {
            return self::fail('Invoice not found.', 'not_found');
        }
        if (!self::payable($inv)) {
            return self::fail("Invoice is {$inv['status']} with nothing left to pay.", 'invalid');
        }
        $amount = round((float) ($in['amount'] ?? 0), 2);
        $max = round(min($inv['balance'], $inv['client_credit']), 2);
        if ($amount <= 0 || $amount > $max) {
            return self::fail('Amount must be more than 0 and not above ' . self::num($max) . ' (the smaller of balance and client credit).', 'invalid');
        }
        $res = self::api('ApplyCredit', ['invoiceid' => $inv['id'], 'amount' => $amount], $adminId);
        if (($res['result'] ?? '') !== 'success') {
            return self::fail(self::apiMessage($res), 'failed');
        }
        self::log($adminId, "Applied {$amount} credit to invoice #{$inv['id']}", $inv['client_id']);
        return self::invoiceAfter($inv['id']);
    }

    // ── Invoices: changes the WHMCS 9 way ─────────────────────────────────────
    // WHMCS 9 keeps a published invoice as it is: only a Draft changes. A published, unpaid invoice
    // is cancelled, or reissued as a Draft copy that staff edit and publish. Credit and debit notes
    // have no WHMCS API, so the app sends staff to WHMCS for those.

    private const CANCELLABLE = ['Draft', 'Unpaid', 'Payment Pending', 'Collections'];
    private const REISSUABLE = ['Unpaid', 'Payment Pending', 'Collections'];

    private static function invoiceEdit(int $adminId, array $in): array
    {
        $inv = Capsule::table('tblinvoices')->where('id', (int) ($in['invoice_id'] ?? 0))->first(['id', 'userid', 'status']);
        if (!$inv) {
            return self::fail('Invoice not found.', 'not_found');
        }
        if ($inv->status !== 'Draft') {
            return self::fail('Only a Draft invoice can be changed: WHMCS keeps a published invoice as it is. Reissue it as a draft, or use a credit or debit note in WHMCS.', 'invalid');
        }
        $lineIds = array_map('intval', Capsule::table('tblinvoiceitems')->where('invoiceid', $inv->id)->pluck('id')->all());
        $params = ['invoiceid' => (int) $inv->id];

        foreach (self::listParam($in['items'] ?? []) as $it) {
            $id = (int) ($it['id'] ?? 0);
            $desc = trim((string) ($it['description'] ?? ''));
            if (!in_array($id, $lineIds, true)) {
                return self::fail('A line is not on this invoice.', 'invalid');
            }
            if ($desc === '' || !is_numeric($it['amount'] ?? null)) {
                return self::fail('Each line needs a description and an amount.', 'invalid');
            }
            $params['itemdescription'][$id] = substr($desc, 0, 2000);
            $params['itemamount'][$id] = round((float) $it['amount'], 2);
            $params['itemtaxed'][$id] = !empty($it['taxed']);
        }
        $added = 0;
        foreach (self::listParam($in['new_items'] ?? []) as $it) {
            $desc = trim((string) ($it['description'] ?? ''));
            if ($desc === '' || !is_numeric($it['amount'] ?? null)) {
                return self::fail('Each new line needs a description and an amount.', 'invalid');
            }
            $params['newitemdescription'][] = substr($desc, 0, 2000);
            $params['newitemamount'][] = round((float) $it['amount'], 2);
            $params['newitemtaxed'][] = !empty($it['taxed']);
            $added++;
        }
        $delete = [];
        foreach (self::listParam($in['delete_ids'] ?? []) as $id) {
            if (!in_array((int) $id, $lineIds, true)) {
                return self::fail('A line to remove is not on this invoice.', 'invalid');
            }
            $delete[] = (int) $id;
        }
        if ($delete) {
            $params['deletelineids'] = array_values(array_unique($delete));
        }
        if (count($lineIds) - count($params['deletelineids'] ?? []) + $added < 1) {
            return self::fail('An invoice needs at least one line.', 'invalid');
        }
        foreach (['date', 'duedate'] as $field) {
            if (isset($in[$field]) && $in[$field] !== '') {
                $d = \DateTime::createFromFormat('Y-m-d', (string) $in[$field]);
                if (!$d || $d->format('Y-m-d') !== $in[$field]) {
                    return self::fail('Dates must be YYYY-MM-DD.', 'invalid');
                }
                $params[$field] = (string) $in[$field];
            }
        }
        if (array_key_exists('notes', $in)) {
            $params['notes'] = substr((string) $in['notes'], 0, 5000);
        }
        if (!empty($in['paymentmethod'])) {
            if (!Capsule::table('tblpaymentgateways')->where('setting', 'name')->where('gateway', (string) $in['paymentmethod'])->exists()) {
                return self::fail('Choose an active payment gateway.', 'invalid');
            }
            $params['paymentmethod'] = (string) $in['paymentmethod'];
        }
        if (count($params) === 1) {
            return self::fail('Nothing to change.', 'invalid');
        }
        $res = self::api('UpdateInvoice', $params, $adminId);
        if (($res['result'] ?? '') !== 'success') {
            return self::fail(self::apiMessage($res), 'failed');
        }
        self::log($adminId, "Edited draft invoice #{$inv->id}", (int) $inv->userid);
        return self::invoiceAfter((int) $inv->id);
    }

    private static function invoicePublish(int $adminId, array $in): array
    {
        $inv = Capsule::table('tblinvoices')->where('id', (int) ($in['invoice_id'] ?? 0))->first(['id', 'userid', 'status']);
        if (!$inv) {
            return self::fail('Invoice not found.', 'not_found');
        }
        if ($inv->status !== 'Draft') {
            return self::fail("Invoice is {$inv->status}; only a Draft is published.", 'invalid');
        }
        $email = !empty($in['email']) && $in['email'] !== '0' && $in['email'] !== 'false';
        $res = self::api('UpdateInvoice', ['invoiceid' => (int) $inv->id, $email ? 'publishandsendemail' : 'publish' => true], $adminId);
        if (($res['result'] ?? '') !== 'success') {
            return self::fail(self::apiMessage($res), 'failed');
        }
        self::log($adminId, 'Published invoice #' . $inv->id . ($email ? ' and emailed it' : ''), (int) $inv->userid);
        return self::invoiceAfter((int) $inv->id);
    }

    private static function invoiceCancel(int $adminId, array $in): array
    {
        $inv = Capsule::table('tblinvoices')->where('id', (int) ($in['invoice_id'] ?? 0))->first(['id', 'userid', 'status']);
        if (!$inv) {
            return self::fail('Invoice not found.', 'not_found');
        }
        if (!in_array($inv->status, self::CANCELLABLE, true)) {
            return self::fail("Invoice is {$inv->status}; only a draft or unpaid invoice is cancelled. A paid one is refunded in WHMCS.", 'invalid');
        }
        $res = self::api('UpdateInvoice', ['invoiceid' => (int) $inv->id, 'status' => 'Cancelled'], $adminId);
        if (($res['result'] ?? '') !== 'success') {
            return self::fail(self::apiMessage($res), 'failed');
        }
        self::log($adminId, "Cancelled invoice #{$inv->id}", (int) $inv->userid);
        return self::invoiceAfter((int) $inv->id);
    }

    /**
     * WHMCS's "View as Client" on an invoice: a one-time sign-in as the invoice's client that lands
     * on the invoice (CreateSsoToken as the admin; WHMCS makes it expire within a minute). Needs
     * "Allow Login as Client", as in WHMCS. The address is never logged.
     */
    private static function invoiceViewAsClient(int $adminId, array $in): array
    {
        $inv = Capsule::table('tblinvoices')->where('id', (int) ($in['invoice_id'] ?? 0))->first(['id', 'userid']);
        if (!$inv || (int) $inv->userid <= 0) {
            return self::fail('Invoice not found.', 'not_found');
        }
        $res = self::api('CreateSsoToken', [
            'client_id'         => (int) $inv->userid,
            'destination'       => 'sso:custom_redirect',
            'sso_redirect_path' => 'viewinvoice.php?id=' . (int) $inv->id,
        ], $adminId);
        if (($res['result'] ?? '') !== 'success' || empty($res['redirect_url'])) {
            return self::fail(self::apiMessage($res), 'failed');
        }
        self::log($adminId, "Viewed invoice #{$inv->id} as the client", (int) $inv->userid);
        return ['status' => 'success', 'url' => (string) $res['redirect_url']];
    }

    /** A Draft copy of a published, unpaid invoice (same client, lines, gateway, tax rates and due date). */
    private static function invoiceReissue(int $adminId, array $in): array
    {
        $inv = Capsule::table('tblinvoices')->where('id', (int) ($in['invoice_id'] ?? 0))
            ->first(['id', 'invoicenum', 'userid', 'status', 'duedate', 'paymentmethod', 'taxrate', 'taxrate2']);
        if (!$inv) {
            return self::fail('Invoice not found.', 'not_found');
        }
        if (!in_array($inv->status, self::REISSUABLE, true)) {
            return self::fail("Invoice is {$inv->status}; only an unpaid invoice is reissued.", 'invalid');
        }
        $params = [
            'userid'        => (int) $inv->userid,
            'draft'         => true,
            'paymentmethod' => (string) $inv->paymentmethod,
            'taxrate'       => (float) $inv->taxrate,
            'taxrate2'      => (float) $inv->taxrate2,
            'date'          => date('Y-m-d'),
            'duedate'       => self::ymd($inv->duedate) ?: date('Y-m-d'),
            'notes'         => 'Reissue of invoice #' . ($inv->invoicenum ?: $inv->id),
        ];
        $n = 0;
        foreach (Capsule::table('tblinvoiceitems')->where('invoiceid', $inv->id)->orderBy('id', 'asc')->get(['description', 'amount', 'taxed']) as $item) {
            $n++;
            $params["itemdescription{$n}"] = (string) $item->description;
            $params["itemamount{$n}"] = (float) $item->amount;
            $params["itemtaxed{$n}"] = !empty($item->taxed);
        }
        if ($n === 0) {
            return self::fail('The invoice has no lines to copy.', 'invalid');
        }
        $res = self::api('CreateInvoice', $params, $adminId);
        $newId = (int) ($res['invoiceid'] ?? 0);
        if (($res['result'] ?? '') !== 'success' || $newId <= 0) {
            return self::fail(self::apiMessage($res), 'failed');
        }
        self::log($adminId, "Reissued invoice #{$inv->id} as draft #{$newId}", (int) $inv->userid);
        return ['status' => 'success', 'invoice_id' => (int) $inv->id, 'new_invoice_id' => $newId];
    }

    /** A list from a JSON string or an array (POST bodies from the app send JSON). */
    private static function listParam($value): array
    {
        if (is_string($value)) {
            // WHMCS HTML-encodes posted fields (" arrives as &quot;): undo it before reading the JSON.
            $value = json_decode(html_entity_decode($value, ENT_QUOTES), true);
        }
        return is_array($value) ? array_values($value) : [];
    }

    private static function invoiceState(int $invoiceId): ?array
    {
        $i = Capsule::table('tblinvoices as i')->leftJoin('tblclients as c', 'i.userid', '=', 'c.id')
            ->where('i.id', $invoiceId)
            ->first(['i.id', 'i.invoicenum', 'i.userid', 'i.total', 'i.status', 'i.paymentmethod', 'c.firstname', 'c.lastname', 'c.companyname', 'c.credit', 'c.currency']);
        if (!$i) {
            return null;
        }
        $paid = (float) Capsule::table('tblaccounts')->where('invoiceid', $invoiceId)->sum(Capsule::raw('amountin - amountout'));
        return [
            'id'             => (int) $i->id,
            'invoicenum'     => (string) ($i->invoicenum ?: $i->id),
            'client_id'      => (int) $i->userid,
            'client_name'    => self::clientName($i),
            'total'          => (float) $i->total,
            'balance'        => max(0.0, round((float) $i->total - $paid, 2)),
            'client_credit'  => (float) $i->credit,
            'currency_id'    => (int) $i->currency,
            'status'         => (string) $i->status,
            'payment_method' => (string) $i->paymentmethod,
        ];
    }

    private static function payable(array $inv): bool
    {
        return in_array($inv['status'], ['Unpaid', 'Payment Pending'], true) && $inv['balance'] > 0;
    }

    private static function invoiceAfter(int $invoiceId): array
    {
        $inv = self::invoiceState($invoiceId);
        $cur = self::currency($inv['currency_id']);
        return [
            'status'                => 'success',
            'invoice_id'            => $invoiceId,
            'invoice_status'        => $inv['status'],
            'balance'               => self::num($inv['balance']),
            'balance_display'       => self::money($inv['balance'], $cur),
            'client_credit_display' => self::money($inv['client_credit'], $cur),
        ];
    }

    // ── Services: module commands ─────────────────────────────────────────────

    private static function serviceInfo(int $adminId, array $in): array
    {
        $s = self::serviceRow((int) ($in['service_id'] ?? 0));
        if (!$s) {
            return self::fail('Service not found.', 'not_found');
        }
        $products = [];
        if ((int) $s->gid > 0) {
            foreach (Capsule::table('tblproducts')->where('gid', (int) $s->gid)->where('retired', 0)->where('servertype', (string) $s->servertype)->orderBy('order', 'asc')->get(['id', 'name']) as $p) {
                $products[] = ['id' => (int) $p->id, 'name' => (string) $p->name, 'current' => (int) $p->id === (int) $s->packageid];
            }
        }
        $canRun = self::can($adminId, 'Perform Server Operations') && PermissionService::hasPermission($adminId, PermissionService::PERM_OPS_EXECUTE);
        $canEdit = $canRun && self::can($adminId, self::EDIT_SERVICE);
        $commands = [];
        foreach (self::commandsFor($s) as $op) {
            $commands[] = ['op' => $op, 'allowed' => in_array($op, ['changepw', 'changepackage'], true) ? $canEdit : $canRun];
        }
        return [
            'status'  => 'success',
            'service' => [
                'id'             => (int) $s->id,
                'product'        => (string) $s->product,
                'group'          => (string) $s->group_name,
                'domain'         => (string) $s->domain,
                'status'         => (string) $s->domainstatus,
                'username'       => (string) $s->username,
                'server'         => (string) $s->server_name,
                'module'         => (string) $s->servertype,
                'billing_cycle'  => (string) $s->billingcycle,
                'next_due_date'  => self::ymd($s->nextduedate),
                'amount_display' => self::money($s->amount, self::currency($s->currency)),
                'client_id'      => (int) $s->userid,
                'client_name'    => self::clientName($s),
            ],
            'commands' => $commands,
            'products' => $products,
            // What WHMCS's service page edits (UpdateClientProduct), for mobile_service_edit.
            'can_edit' => self::can($adminId, self::EDIT_SERVICE) && PermissionService::hasPermission($adminId, PermissionService::PERM_OPS_EXECUTE),
            'edit'     => [
                'domain'               => (string) $s->domain,
                'username'             => (string) $s->username,
                'dedicated_ip'         => (string) $s->dedicatedip,
                'assigned_ips'         => (string) $s->assignedips,
                'server_id'            => (int) $s->server,
                'regdate'              => self::ymd($s->regdate),
                'nextduedate'          => self::ymd($s->nextduedate),
                'billingcycle'         => (string) $s->billingcycle,
                'firstpaymentamount'   => self::num($s->firstpaymentamount),
                'recurringamount'      => self::num($s->amount),
                'paymentmethod'        => (string) $s->paymentmethod,
                'overideautosuspend'   => !empty($s->overideautosuspend),
                'overidesuspenduntil'  => self::ymd($s->overidesuspenduntil),
                'notes'                => (string) $s->notes,
            ],
            'billing_cycles' => self::BILLING_CYCLES,
            'servers'  => self::serversFor((string) $s->servertype),
            'gateways' => self::gateways(),
        ];
    }

    private const BILLING_CYCLES = ['Free Account', 'One Time', 'Monthly', 'Quarterly', 'Semi-Annually', 'Annually', 'Biennially', 'Triennially'];

    // ── Clients: edit the profile as WHMCS's client summary does ───────────────

    private const CLIENT_STATUSES = ['Active', 'Inactive', 'Closed'];
    /** App field => [UpdateClient parameter, tblclients column, max length]. */
    private const CLIENT_FIELDS = [
        'firstname'   => ['firstname', 'firstname', 100],
        'lastname'    => ['lastname', 'lastname', 100],
        'companyname' => ['companyname', 'companyname', 200],
        'email'       => ['email', 'email', 255],
        'phonenumber' => ['phonenumber', 'phonenumber', 50],
        'address1'    => ['address1', 'address1', 255],
        'address2'    => ['address2', 'address2', 255],
        'city'        => ['city', 'city', 100],
        'state'       => ['state', 'state', 100],
        'postcode'    => ['postcode', 'postcode', 20],
        'country'     => ['country', 'country', 2],
        'tax_id'      => ['tax_id', 'tax_id', 128],
        'notes'       => ['notes', 'notes', 10000],
    ];
    /** The profile's switches: app field => [UpdateClient parameter, tblclients column, label]. */
    private const CLIENT_FLAGS = [
        'taxexempt'         => ['taxexempt', 'taxexempt', 'Tax exempt'],
        'latefeeoveride'    => ['latefeeoveride', 'latefeeoveride', 'No late fees'],
        'overideduenotices' => ['overideduenotices', 'overideduenotices', 'No overdue notices'],
        'separateinvoices'  => ['separateinvoices', 'separateinvoices', 'Separate invoices for each service'],
        'disableautocc'     => ['disableautocc', 'disableautocc', 'Do not charge the card on file automatically'],
        'overrideautoclose' => ['overrideautoclose', 'overrideautoclose', 'Never close the account automatically'],
        'marketingoptin'    => ['marketingoptin', 'marketing_emails_opt_in', 'Marketing emails'],
        'allowsso'          => ['allowSingleSignOn', 'allow_sso', 'Allow single sign-on'],
    ];
    /** WHMCS's email preferences (tblclients.email_preferences), as on the client profile. */
    private const EMAIL_PREFS = ['general' => 'General emails', 'invoice' => 'Invoice emails', 'support' => 'Support emails', 'product' => 'Product emails', 'domain' => 'Domain emails', 'affiliate' => 'Affiliate emails'];

    /** Client-area languages WHMCS offers ('' is the WHMCS default). */
    private static function clientLanguages(): array
    {
        try {
            if (class_exists('\WHMCS\Language\ClientLanguage')) {
                return array_values(array_map('strval', (array) \WHMCS\Language\ClientLanguage::getLanguages()));
            }
        } catch (\Throwable $e) {
        }
        return [];
    }

    private static function clientEditInfo(int $adminId, array $in): array
    {
        $c = Capsule::table('tblclients')->where('id', (int) ($in['client_id'] ?? 0))->first();
        if (!$c) {
            return self::fail('Client not found.', 'not_found');
        }
        $edit = [];
        foreach (self::CLIENT_FIELDS as $field => [, $column]) {
            $edit[$field] = (string) ($c->$column ?? '');
        }
        $edit['status'] = (string) ($c->status ?? 'Active');
        $edit['groupid'] = (int) ($c->groupid ?? 0);
        $edit['paymentmethod'] = (string) ($c->defaultgateway ?? '');
        $edit['currency'] = (int) ($c->currency ?? 0);
        $edit['language'] = (string) ($c->language ?? '');
        $flags = [];
        foreach (self::CLIENT_FLAGS as $field => [, $column, $label]) {
            if (property_exists($c, $column)) { // older WHMCS versions lack some switches
                $edit[$field] = !empty($c->$column);
                $flags[] = ['key' => $field, 'label' => $label];
            }
        }
        $emailPrefs = [];
        if (property_exists($c, 'email_preferences')) {
            $prefs = json_decode((string) $c->email_preferences, true);
            foreach (self::EMAIL_PREFS as $key => $label) {
                $edit['email_' . $key] = !is_array($prefs) || !array_key_exists($key, $prefs) || !empty($prefs[$key]);
                $emailPrefs[] = ['key' => 'email_' . $key, 'label' => $label];
            }
        }
        $groups = [];
        $currencies = [];
        $custom = [];
        try {
            foreach (Capsule::table('tblclientgroups')->orderBy('groupname', 'asc')->get(['id', 'groupname']) as $g) {
                $groups[] = ['id' => (int) $g->id, 'name' => (string) $g->groupname];
            }
            foreach (Capsule::table('tblcurrencies')->orderBy('id', 'asc')->get(['id', 'code']) as $cur) {
                $currencies[] = ['id' => (int) $cur->id, 'code' => (string) $cur->code];
            }
            // Client custom fields, as on the WHMCS profile; password fields stay off the phone.
            $values = Capsule::table('tblcustomfieldsvalues')->where('relid', (int) $c->id)->pluck('value', 'fieldid');
            foreach (Capsule::table('tblcustomfields')->where('type', 'client')->where('fieldtype', '!=', 'password')->orderBy('sortorder')->orderBy('id')->get() as $f) {
                $edit['cf_' . $f->id] = (string) ($values[$f->id] ?? '');
                $custom[] = [
                    'key'      => 'cf_' . $f->id,
                    'name'     => (string) $f->fieldname,
                    'type'     => (string) $f->fieldtype,
                    'options'  => array_values(array_filter(array_map('trim', explode(',', (string) $f->fieldoptions)), 'strlen')),
                    'required' => (string) $f->required === 'on',
                    'hint'     => (string) $f->description,
                ];
            }
        } catch (\Throwable $e) {
        }
        return [
            'status'        => 'success',
            'client'        => ['id' => (int) $c->id, 'name' => self::clientName($c)],
            'edit'          => $edit,
            'statuses'      => self::CLIENT_STATUSES,
            'groups'        => $groups,
            'currencies'    => $currencies,
            'languages'     => self::clientLanguages(),
            'flags'         => $flags,
            'email_prefs'   => $emailPrefs,
            'custom_fields' => $custom,
            'gateways'      => self::gateways(),
            'can_edit' => self::can($adminId, 'Edit Clients Details') && PermissionService::hasPermission($adminId, PermissionService::PERM_OPS_EXECUTE),
        ];
    }

    /** Only the fields sent change, through UpdateClient as the admin (WHMCS validates and logs it). */
    private static function clientEdit(int $adminId, array $in): array
    {
        $clientId = (int) ($in['client_id'] ?? 0);
        if (!Capsule::table('tblclients')->where('id', $clientId)->exists()) {
            return self::fail('Client not found.', 'not_found');
        }
        $params = ['clientid' => $clientId];
        foreach (self::CLIENT_FIELDS as $field => [$param, , $max]) {
            if (!array_key_exists($field, $in)) {
                continue;
            }
            $value = $field === 'notes' ? (string) $in[$field] : trim((string) $in[$field]);
            if (strlen($value) > $max) {
                return self::fail(ucfirst($field) . " is longer than {$max} characters.", 'invalid');
            }
            $params[$param] = $value;
        }
        if (isset($params['email']) && !filter_var($params['email'], FILTER_VALIDATE_EMAIL)) {
            return self::fail('Enter a valid email address.', 'invalid');
        }
        if (isset($params['firstname']) && $params['firstname'] === '') {
            return self::fail('First name cannot be empty.', 'invalid');
        }
        if (isset($params['country'])) {
            $params['country'] = strtoupper($params['country']);
            if (!preg_match('/^[A-Z]{2}$/', $params['country'])) {
                return self::fail('Country must be a two-letter code, such as IN or US.', 'invalid');
            }
        }
        if (array_key_exists('status', $in)) {
            if (!in_array((string) $in['status'], self::CLIENT_STATUSES, true)) {
                return self::fail('Choose Active, Inactive or Closed.', 'invalid');
            }
            $params['status'] = (string) $in['status'];
        }
        if (array_key_exists('groupid', $in)) {
            $gid = (int) $in['groupid'];
            if ($gid !== 0 && !Capsule::table('tblclientgroups')->where('id', $gid)->exists()) {
                return self::fail('Choose a client group.', 'invalid');
            }
            $params['groupid'] = $gid;
        }
        if (!empty($in['paymentmethod'])) {
            if (!Capsule::table('tblpaymentgateways')->where('setting', 'name')->where('gateway', (string) $in['paymentmethod'])->exists()) {
                return self::fail('Choose an active payment gateway.', 'invalid');
            }
            $params['paymentmethod'] = (string) $in['paymentmethod'];
        }
        if (array_key_exists('currency', $in)) {
            $currency = (int) $in['currency'];
            if (!Capsule::table('tblcurrencies')->where('id', $currency)->exists()) {
                return self::fail('Choose a currency set up in WHMCS.', 'invalid');
            }
            $params['currency'] = $currency;
        }
        if (array_key_exists('language', $in)) {
            $language = strtolower(trim((string) $in['language']));
            if ($language !== '' && !in_array($language, array_map('strtolower', self::clientLanguages()), true)) {
                return self::fail('Choose one of the WHMCS languages.', 'invalid');
            }
            $params['language'] = $language;
        }
        foreach (self::CLIENT_FLAGS as $field => [$param]) {
            if (array_key_exists($field, $in)) {
                $params[$param] = self::flag($in[$field]);
            }
        }
        $prefKeys = array_values(array_filter(array_keys(self::EMAIL_PREFS), function ($k) use ($in) {
            return array_key_exists('email_' . $k, $in);
        }));
        if ($prefKeys) {
            // WHMCS takes the whole set: keep the saved choices, change the ones sent.
            $saved = json_decode((string) Capsule::table('tblclients')->where('id', $clientId)->value('email_preferences'), true);
            $prefs = [];
            foreach (array_keys(self::EMAIL_PREFS) as $k) {
                $prefs[$k] = in_array($k, $prefKeys, true)
                    ? (int) self::flag($in['email_' . $k])
                    : (int) (!is_array($saved) || !array_key_exists($k, $saved) || !empty($saved[$k]));
            }
            $params['email_preferences'] = $prefs;
        }
        $custom = [];
        foreach ($in as $key => $value) {
            if (strpos((string) $key, 'cf_') === 0 && ctype_digit(substr((string) $key, 3))) {
                $custom[(int) substr((string) $key, 3)] = (string) $value;
            }
        }
        if ($custom) {
            $known = Capsule::table('tblcustomfields')->where('type', 'client')->where('fieldtype', '!=', 'password')->whereIn('id', array_keys($custom))->pluck('id')->all();
            if (count($known) !== count($custom)) {
                return self::fail('One of the custom fields is not a client field.', 'invalid');
            }
            $params['customfields'] = base64_encode(serialize($custom));
        }
        if (count($params) === 1) {
            return self::fail('Nothing to change.', 'invalid');
        }
        $res = self::api('UpdateClient', $params, $adminId);
        if (($res['result'] ?? '') !== 'success') {
            return self::fail(self::apiMessage($res), 'failed');
        }
        self::log($adminId, 'Edited client profile (' . implode(', ', array_keys(array_diff_key($params, ['clientid' => 1]))) . ')', $clientId);
        return self::clientEditInfo($adminId, ['client_id' => $clientId]);
    }

    // ── Tickets: the related service (WHMCS's "Related Service" on a ticket) ───

    /** A client's services ("S<id>") and domains ("D<id>"), as WHMCS lists them for a ticket's Related Service. */
    private static function clientServiceItems(int $clientId): array
    {
        $services = [];
        $domains = [];
        if ($clientId > 0) {
            foreach (Capsule::table('tblhosting as h')->leftJoin('tblproducts as p', 'h.packageid', '=', 'p.id')
                ->where('h.userid', $clientId)->orderBy('h.id', 'desc')->limit(100)
                ->get(['h.id', 'h.domain', 'h.domainstatus', 'p.name as product']) as $s) {
                $services[] = ['ref' => 'S' . $s->id, 'id' => (int) $s->id, 'title' => (string) ($s->product ?: 'Service'), 'subtitle' => (string) $s->domain, 'status' => (string) $s->domainstatus];
            }
            foreach (Capsule::table('tbldomains')->where('userid', $clientId)->orderBy('id', 'desc')->limit(100)->get(['id', 'domain', 'status']) as $d) {
                $domains[] = ['ref' => 'D' . $d->id, 'id' => (int) $d->id, 'title' => (string) $d->domain, 'subtitle' => 'Domain', 'status' => (string) $d->status];
            }
        }
        return [$services, $domains];
    }

    /** For a new ticket: the client's services and domains to pick its related service from. */
    private static function clientServiceOptions(int $adminId, array $in): array
    {
        $clientId = (int) ($in['client_id'] ?? 0);
        if (!Capsule::table('tblclients')->where('id', $clientId)->exists()) {
            return self::fail('Client not found.', 'not_found');
        }
        [$services, $domains] = self::clientServiceItems($clientId);
        return ['status' => 'success', 'client_id' => $clientId, 'services' => $services, 'domains' => $domains];
    }

    /** The ticket's related service or domain, and the client's services and domains to link. */
    private static function ticketServiceOptions(int $adminId, array $in): array
    {
        $t = Capsule::table('tbltickets')->where('id', (int) ($in['ticket_id'] ?? 0))->first(['id', 'userid', 'service']);
        if (!$t) {
            return self::fail('Ticket not found.', 'not_found');
        }
        [$services, $domains] = self::clientServiceItems((int) $t->userid);
        $current = null;
        foreach (array_merge($services, $domains) as $item) {
            if (strcasecmp($item['ref'], (string) $t->service) === 0) {
                $current = $item;
            }
        }
        return [
            'status'    => 'success',
            'ticket_id' => (int) $t->id,
            'client_id' => (int) $t->userid,
            'current'   => $current,
            'services'  => $services,
            'domains'   => $domains,
        ];
    }

    /**
     * Links the ticket to one of its client's services or domains, or unlinks it. WHMCS's API has no
     * call for this (UpdateTicket has no service field), so this writes tbltickets.service as WHMCS's
     * own ticket page does: "S<id>" or "D<id>", only for the ticket's own client, and logs it.
     */
    private static function ticketSetService(int $adminId, array $in): array
    {
        $t = Capsule::table('tbltickets')->where('id', (int) ($in['ticket_id'] ?? 0))->first(['id', 'tid', 'userid', 'service']);
        if (!$t) {
            return self::fail('Ticket not found.', 'not_found');
        }
        $ref = strtoupper(trim((string) ($in['ref'] ?? '')));
        if ($ref !== '') {
            if (!preg_match('/^([SD])(\d+)$/', $ref, $m) || (int) $t->userid <= 0) {
                return self::fail('Choose one of the client\'s services or domains.', 'invalid');
            }
            $owned = $m[1] === 'S'
                ? Capsule::table('tblhosting')->where('id', (int) $m[2])->where('userid', (int) $t->userid)->exists()
                : Capsule::table('tbldomains')->where('id', (int) $m[2])->where('userid', (int) $t->userid)->exists();
            if (!$owned) {
                return self::fail('That service or domain belongs to another client.', 'invalid');
            }
        }
        Capsule::table('tbltickets')->where('id', (int) $t->id)->update(['service' => $ref]);
        self::log($adminId, 'Set the related service of ticket #' . $t->tid . ' to ' . ($ref === '' ? 'none' : $ref), (int) $t->userid);
        return self::ticketServiceOptions($adminId, ['ticket_id' => (int) $t->id]);
    }

    /** Servers a service of this module may sit on (WHMCS lists only servers of the product's module). */
    private static function serversFor(string $module): array
    {
        $out = [];
        if ($module === '') {
            return $out;
        }
        foreach (Capsule::table('tblservers')->where('type', $module)->orderBy('name', 'asc')->get(['id', 'name', 'hostname', 'disabled']) as $sv) {
            $out[] = ['id' => (int) $sv->id, 'name' => (string) $sv->name, 'hostname' => (string) $sv->hostname, 'disabled' => !empty($sv->disabled)];
        }
        return $out;
    }

    private static function gateways(): array
    {
        $out = [];
        foreach (Capsule::table('tblpaymentgateways')->where('setting', 'name')->orderBy('order', 'asc')->get(['gateway', 'value']) as $g) {
            $out[] = ['module' => (string) $g->gateway, 'name' => (string) $g->value];
        }
        return $out;
    }

    /**
     * Edits a service's WHMCS record, as WHMCS's own service page does (UpdateClientProduct as the
     * admin). Only the fields sent change. This changes WHMCS only, not the server account: a new
     * domain or username on the server needs the server's own tools or a module command.
     */
    private static function serviceEdit(int $adminId, array $in): array
    {
        $s = self::serviceRow((int) ($in['service_id'] ?? 0));
        if (!$s) {
            return self::fail('Service not found.', 'not_found');
        }
        $params = ['serviceid' => (int) $s->id];
        foreach (['domain' => 'domain', 'username' => 'serviceusername', 'dedicated_ip' => 'dedicatedip'] as $key => $param) {
            if (array_key_exists($key, $in)) {
                $value = trim((string) $in[$key]);
                if (preg_match('/\s/', $value)) {
                    return self::fail(ucfirst(str_replace('_', ' ', $key)) . ' cannot contain spaces.', 'invalid');
                }
                $params[$param] = substr($value, 0, 255);
            }
        }
        if (array_key_exists('assigned_ips', $in)) {
            $params['assignedips'] = substr(trim((string) $in['assigned_ips']), 0, 5000);
        }
        if (array_key_exists('notes', $in)) {
            $params['notes'] = substr((string) $in['notes'], 0, 10000);
        }
        foreach (['regdate' => 'regdate', 'nextduedate' => 'nextduedate', 'overidesuspenduntil' => 'overidesuspenduntil'] as $key => $param) {
            if (array_key_exists($key, $in) && $in[$key] !== '') {
                $d = \DateTime::createFromFormat('Y-m-d', (string) $in[$key]);
                if (!$d || $d->format('Y-m-d') !== $in[$key]) {
                    return self::fail('Dates must be YYYY-MM-DD.', 'invalid');
                }
                $params[$param] = (string) $in[$key];
            }
        }
        if (array_key_exists('billingcycle', $in)) {
            if (!in_array((string) $in['billingcycle'], self::BILLING_CYCLES, true)) {
                return self::fail('Choose a WHMCS billing cycle.', 'invalid');
            }
            $params['billingcycle'] = (string) $in['billingcycle'];
        }
        foreach (['firstpaymentamount' => 'firstpaymentamount', 'recurringamount' => 'recurringamount'] as $key => $param) {
            if (array_key_exists($key, $in)) {
                if (!is_numeric($in[$key]) || (float) $in[$key] < 0) {
                    return self::fail('Amounts must be numbers of 0 or more.', 'invalid');
                }
                $params[$param] = round((float) $in[$key], 2);
            }
        }
        if (!empty($in['paymentmethod'])) {
            if (!Capsule::table('tblpaymentgateways')->where('setting', 'name')->where('gateway', (string) $in['paymentmethod'])->exists()) {
                return self::fail('Choose an active payment gateway.', 'invalid');
            }
            $params['paymentmethod'] = (string) $in['paymentmethod'];
        }
        if (array_key_exists('overideautosuspend', $in)) {
            $params['overideautosuspend'] = in_array((string) $in['overideautosuspend'], ['1', 'true', 'on'], true);
        }
        if (array_key_exists('server_id', $in)) {
            $serverId = (int) $in['server_id'];
            $ok = $serverId === 0 || Capsule::table('tblservers')->where('id', $serverId)->where('type', (string) $s->servertype)->exists();
            if (!$ok) {
                return self::fail('Choose a server of this product\'s module.', 'invalid');
            }
            $params['serverid'] = $serverId;
        }
        if (count($params) === 1) {
            return self::fail('Nothing to change.', 'invalid');
        }
        $res = self::api('UpdateClientProduct', $params, $adminId);
        if (($res['result'] ?? '') !== 'success') {
            return self::fail(self::apiMessage($res), 'failed');
        }
        $changed = implode(', ', array_keys(array_diff_key($params, ['serviceid' => 1])));
        self::log($adminId, "Edited service #{$s->id} ({$changed})", (int) $s->userid);
        return self::serviceInfo($adminId, ['service_id' => (int) $s->id]);
    }

    private static function serviceCommand(int $adminId, array $in): array
    {
        $op = strtolower((string) ($in['op'] ?? ''));
        $s = self::serviceRow((int) ($in['service_id'] ?? 0));
        if (!$s) {
            return self::fail('Service not found.', 'not_found');
        }
        if (!in_array($op, self::commandsFor($s), true)) {
            return self::fail("'{$op}' is not available for a {$s->domainstatus} service" . ((string) $s->servertype === '' ? ' without a server module' : '') . '.', 'invalid');
        }
        if (in_array($op, ['changepw', 'changepackage'], true) && !self::can($adminId, self::EDIT_SERVICE)) {
            return self::denied([self::EDIT_SERVICE]);
        }
        $id = (int) $s->id;
        $result = ['status' => 'success', 'service_id' => $id, 'op' => $op];

        if ($op === 'changepw') {
            $password = (string) ($in['password'] ?? '');
            if ($password === '') {
                $password = self::randomPassword();
            } elseif (strlen($password) < 8 || strlen($password) > 64) {
                return self::fail('Password must be 8 to 64 characters.', 'invalid');
            }
            $set = self::api('UpdateClientProduct', ['serviceid' => $id, 'servicepassword' => $password], $adminId);
            if (($set['result'] ?? '') !== 'success') {
                return self::fail(self::apiMessage($set), 'failed');
            }
            $res = self::api('ModuleChangePw', ['serviceid' => $id], $adminId);
            if (($res['result'] ?? '') !== 'success') {
                return self::fail('The new password is saved in WHMCS, but the server module refused it: ' . self::apiMessage($res), 'failed');
            }
            $result['password'] = $password;
        } elseif ($op === 'changepackage') {
            $pid = (int) ($in['product_id'] ?? 0);
            $allowed = (int) $s->gid > 0 && $pid !== (int) $s->packageid && Capsule::table('tblproducts')
                ->where('id', $pid)->where('gid', (int) $s->gid)->where('retired', 0)->where('servertype', (string) $s->servertype)->exists();
            if (!$allowed) {
                return self::fail('Choose another product from the same group and server module.', 'invalid');
            }
            $set = self::api('UpdateClientProduct', ['serviceid' => $id, 'pid' => $pid], $adminId);
            if (($set['result'] ?? '') !== 'success') {
                return self::fail(self::apiMessage($set), 'failed');
            }
            $res = self::api('ModuleChangePackage', ['serviceid' => $id], $adminId);
            if (($res['result'] ?? '') !== 'success') {
                return self::fail('The new product is saved in WHMCS, but the server module refused the change: ' . self::apiMessage($res), 'failed');
            }
            $result['product_id'] = $pid;
        } else {
            $commands = ['create' => 'ModuleCreate', 'suspend' => 'ModuleSuspend', 'unsuspend' => 'ModuleUnsuspend', 'terminate' => 'ModuleTerminate'];
            $params = ['serviceid' => $id];
            if ($op === 'suspend') {
                $params['suspendreason'] = substr(trim((string) ($in['reason'] ?? '')), 0, 200) ?: 'Suspended from the Sahdev staff app';
            }
            $res = self::api($commands[$op], $params, $adminId);
        }

        if (($res['result'] ?? '') !== 'success') {
            return self::fail(self::apiMessage($res), 'failed');
        }
        self::log($adminId, "Ran module command {$op} on service #{$id}", (int) $s->userid);
        $result['new_status'] = (string) Capsule::table('tblhosting')->where('id', $id)->value('domainstatus');
        return $result;
    }

    private static function serviceRow(int $serviceId): ?object
    {
        return Capsule::table('tblhosting as h')
            ->leftJoin('tblproducts as p', 'h.packageid', '=', 'p.id')
            ->leftJoin('tblproductgroups as g', 'p.gid', '=', 'g.id')
            ->leftJoin('tblservers as sv', 'h.server', '=', 'sv.id')
            ->leftJoin('tblclients as c', 'h.userid', '=', 'c.id')
            ->where('h.id', $serviceId)
            ->first([
                'h.id', 'h.userid', 'h.packageid', 'h.domain', 'h.domainstatus', 'h.username', 'h.billingcycle', 'h.nextduedate', 'h.amount',
                'h.regdate', 'h.firstpaymentamount', 'h.paymentmethod', 'h.notes', 'h.dedicatedip', 'h.assignedips', 'h.server',
                'h.overideautosuspend', 'h.overidesuspenduntil',
                'p.name as product', 'p.gid', 'p.servertype', 'g.name as group_name', 'sv.name as server_name',
                'c.firstname', 'c.lastname', 'c.companyname', 'c.currency',
            ]);
    }

    /** Module commands that make sense for this service's status; none without a server module. */
    public static function commandsFor(object $s): array
    {
        if ((string) ($s->servertype ?? '') === '') {
            return [];
        }
        $byStatus = [
            'Pending'   => ['create'],
            'Active'    => ['suspend', 'terminate', 'changepw', 'changepackage'],
            'Suspended' => ['unsuspend', 'terminate', 'changepackage'],
        ];
        return $byStatus[(string) $s->domainstatus] ?? [];
    }

    private static function randomPassword(): string
    {
        $chars = 'abcdefghijkmnopqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789!@#%^*-_';
        $out = '';
        for ($i = 0; $i < 16; $i++) {
            $out .= $chars[random_int(0, strlen($chars) - 1)];
        }
        return $out;
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    private static function api(string $command, array $params, int $adminId): array
    {
        if (!function_exists('localAPI')) {
            return ['result' => 'error', 'message' => 'The WHMCS API is not available here.'];
        }
        $res = localAPI($command, $params, self::adminUsername($adminId));
        return is_array($res) ? $res : ['result' => 'error', 'message' => 'WHMCS returned an empty response.'];
    }

    private static function apiMessage(array $res): string
    {
        $msg = trim(strip_tags((string) ($res['message'] ?? '')));
        return $msg !== '' ? substr($msg, 0, 300) : 'WHMCS refused the request.';
    }

    private static function adminUsername(int $adminId): string
    {
        if (!isset(self::$usernames[$adminId])) {
            self::$usernames[$adminId] = (string) Capsule::table('tbladmins')->where('id', $adminId)->where('disabled', 0)->value('username');
        }
        return self::$usernames[$adminId];
    }

    private static function log(int $adminId, string $what, int $clientId): void
    {
        if (function_exists('logActivity')) {
            logActivity('Sahdev staff app: ' . $what . ' by ' . self::adminUsername($adminId), $clientId);
        }
    }

    /**
     * Department IDs the admin may see. As WHMCS's ticket list (and MobileAccess::departmentIds):
     * an admin with no departments assigned sees no tickets, so this is never "all departments".
     */
    private static function deptScope(int $adminId): ?array
    {
        $raw = (string) Capsule::table('tbladmins')->where('id', $adminId)->value('supportdepts');
        return array_values(array_unique(array_filter(array_map('intval', explode(',', $raw)))));
    }

    private static function awaitingStatuses(): array
    {
        $titles = [];
        try {
            foreach (Capsule::table('tblticketstatuses')->where('showawaiting', 1)->get(['title']) as $row) {
                $titles[] = (string) $row->title;
            }
        } catch (\Throwable $e) {
        }
        return $titles ?: ['Open', 'Customer-Reply'];
    }

    private static function paging(array $in): array
    {
        $page = max(1, (int) ($in['page'] ?? 1));
        $limit = min(50, max(1, (int) ($in['limit'] ?? 25)));
        return [$page, $limit];
    }

    private static function currencies(): array
    {
        if (self::$currencies === null) {
            self::$currencies = [];
            foreach (Capsule::table('tblcurrencies')->get(['id', 'code', 'prefix', 'suffix', 'default']) as $c) {
                self::$currencies[(int) $c->id] = $c;
            }
        }
        return self::$currencies;
    }

    private static function currency($id): ?object
    {
        return self::currencies()[(int) $id] ?? self::defaultCurrency();
    }

    private static function defaultCurrency(): ?object
    {
        $all = self::currencies();
        foreach ($all as $c) {
            if (!empty($c->default)) {
                return $c;
            }
        }
        return $all ? reset($all) : null;
    }

    private static function money($amount, ?object $cur): string
    {
        $n = number_format((float) $amount, 2, '.', ',');
        return $cur ? trim($cur->prefix . $n . $cur->suffix) : $n;
    }

    private static function num($amount): string
    {
        return number_format((float) $amount, 2, '.', '');
    }

    private static function ymd($value): string
    {
        $value = (string) $value;
        return ($value === '' || strpos($value, '0000-00-00') === 0) ? '' : substr($value, 0, 10);
    }

    private static function daysLeft($expiry): ?int
    {
        $date = self::ymd($expiry);
        return $date === '' ? null : (int) floor((strtotime($date) - strtotime(date('Y-m-d'))) / 86400);
    }

    private static function clientName(object $row): string
    {
        $name = trim(($row->firstname ?? '') . ' ' . ($row->lastname ?? ''));
        $company = trim((string) ($row->companyname ?? ''));
        return $company !== '' ? ($name !== '' ? "{$name} ({$company})" : $company) : ($name ?: 'Client');
    }

    private static function flag($value): bool
    {
        return in_array(strtolower((string) $value), ['1', 'true', 'yes', 'on'], true) || $value === true;
    }

    private static function fail(string $message, string $code): array
    {
        return ['status' => 'error', 'error_code' => $code, 'message' => $message];
    }

    private static function denied(array $missing): array
    {
        return [
            'status'              => 'error',
            'error_code'          => 'forbidden',
            'message'             => 'Your admin role does not allow this. Missing: ' . implode(', ', $missing) . '.',
            'missing_permissions' => array_values($missing),
        ];
    }
}
