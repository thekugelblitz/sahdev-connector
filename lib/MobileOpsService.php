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
        'mobile_service_info'         => ['serviceInfo', ['View Clients Products/Services'], null, false],
        'mobile_service_command'      => ['serviceCommand', ['View Clients Products/Services', 'Perform Server Operations'], PermissionService::PERM_OPS_EXECUTE, true],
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
        $services = Capsule::table('tblhosting as h')->leftJoin('tblproducts as p', 'h.packageid', '=', 'p.id')
            ->where('h.orderid', $id)->get(['h.id', 'h.domain', 'h.billingcycle', 'h.firstpaymentamount', 'h.domainstatus', 'p.name as product']);
        foreach ($services as $s) {
            $items[] = ['type' => 'service', 'id' => (int) $s->id, 'title' => (string) ($s->product ?: 'Service'), 'subtitle' => trim($s->domain . ' · ' . $s->billingcycle, ' ·'), 'amount_display' => self::money($s->firstpaymentamount, $cur), 'status' => (string) $s->domainstatus];
        }
        foreach (Capsule::table('tbldomains')->where('orderid', $id)->get(['id', 'domain', 'type', 'registrationperiod', 'firstpaymentamount', 'status']) as $d) {
            $items[] = ['type' => 'domain', 'id' => (int) $d->id, 'title' => (string) $d->domain, 'subtitle' => $d->type . ' · ' . (int) $d->registrationperiod . ' yr', 'amount_display' => self::money($d->firstpaymentamount, $cur), 'status' => (string) $d->status];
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
            ],
        ];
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
        if ($op === 'accept' && array_key_exists('send_email', $in)) {
            $params['sendemail'] = self::flag($in['send_email']);
        }
        $res = self::api($commands[$op], $params, $adminId);
        if (($res['result'] ?? '') !== 'success') {
            return self::fail(self::apiMessage($res), 'failed');
        }
        self::log($adminId, "{$commands[$op]} order #{$id}", (int) $order->userid);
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

        $res = self::api('AddInvoicePayment', [
            'invoiceid' => $inv['id'],
            'transid'   => $transId,
            'amount'    => $amount,
            'gateway'   => $gateway,
            'date'      => date('Y-m-d H:i:s'),
        ], $adminId);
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
        ];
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

    /** Department IDs the admin may see, or null for all departments. */
    private static function deptScope(int $adminId): ?array
    {
        $raw = (string) Capsule::table('tbladmins')->where('id', $adminId)->value('supportdepts');
        $ids = array_values(array_filter(array_map('intval', explode(',', $raw))));
        return trim($raw, ', ') === '' ? null : $ids;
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
