<?php
namespace SahdevCloud\Lib;

use WHMCS\Database\Capsule;

/** Relational result cards use verified record IDs and never depend on model-generated URLs. */
final class CopilotRecords
{
    public static function url(string $resource, array $row): ?string
    {
        $id = (int) ($row['id'] ?? 0);
        if ($id <= 0) return null;
        switch ($resource) {
            case 'clients': return 'clientssummary.php?userid=' . $id;
            case 'invoices': return 'invoices.php?action=edit&id=' . $id;
            case 'services': return isset($row['userid']) ? 'clientsservices.php?userid=' . (int) $row['userid'] . '&id=' . $id : null;
            case 'products': return 'configproducts.php?action=edit&id=' . $id;
            case 'tickets': return 'supporttickets.php?action=view&id=' . $id;
            case 'ticket_notes': return isset($row['ticketid']) ? 'supporttickets.php?action=view&id=' . (int) $row['ticketid'] : null;
            case 'transactions': return !empty($row['userid']) ? 'clientstransactions.php?userid=' . (int) $row['userid'] : null;
            case 'invoice_items': return !empty($row['invoiceid']) ? 'invoices.php?action=edit&id=' . (int) $row['invoiceid'] : null;
            case 'client_notes': return isset($row['userid']) ? 'clientsnotes.php?userid=' . (int) $row['userid'] : null;
        }
        return null;
    }

    private static function relatedUrl(int $adminId, string $resource, int $id): ?string
    {
        return self::relatedUrls($adminId, $resource, [$id])[$id] ?? null;
    }

    /** URLs of the permitted records among $ids, in one query (a card used to run one per cell). */
    private static function relatedUrls(int $adminId, string $resource, array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), function ($id) { return $id > 0; })));
        if (!$ids) return [];
        try {
            $urls = [];
            foreach (CopilotDatabasePolicy::query($adminId, $resource)->whereIn('id', $ids)->get(CopilotDatabasePolicy::readFields($adminId, $resource)) as $row) {
                $urls[(int) $row->id] = self::url($resource, (array) $row);
            }
            return $urls;
        } catch (\Throwable $denied) { return []; }
    }

    public static function card(array $result, int $adminId, string $nextPrompt = ''): array
    {
        $resource = $result['resource'];
        $fields = CopilotDatabasePolicy::readFields($adminId, $resource);
        $primary = [
            'clients'=>['id','firstname','lastname','companyname','email','status','credit','currency'],
            'invoices'=>['id','invoicenum','status','total','duedate','userid'],
            'services'=>['id','domain','packageid','domainstatus','amount','billingcycle','nextduedate','userid'],
            'products'=>['id','name','type','hidden'],
            'tickets'=>['id','tid','title','status','urgency','flag','userid'],
            'transactions'=>['id','date','invoiceid','amountin','amountout','gateway','transid','userid'],
            'activity_log'=>['date','user','description','userid','ipaddr'],
        ];
        $columns = array_values(array_intersect($primary[$resource] ?? $fields, $fields));
        $labels = ['id'=>'ID','userid'=>'Client','clientid'=>'Client','packageid'=>'Product','ticketid'=>'Ticket','tid'=>'Ticket number',
            'firstname'=>'First name','lastname'=>'Last name','companyname'=>'Company','invoicenum'=>'Invoice number',
            'domainstatus'=>'Status','duedate'=>'Due date','datepaid'=>'Paid on','paymentmethod'=>'Payment method',
            'nextduedate'=>'Next due date','billingcycle'=>'Billing cycle','urgency'=>'Priority','flag'=>'Assigned admin',
            'adminid'=>'Created by admin','lastreply'=>'Last reply','did'=>'Department','suspendreason'=>'Suspension reason',
            'invoiceid'=>'Invoice','amountin'=>'Money in','amountout'=>'Money out','transid'=>'Transaction ID','refundid'=>'Refund of transaction','billingnoteid'=>'Credit or debit note',
            'relid'=>'Related item','user'=>'Done by','ipaddr'=>'IP address'];
        $related = [];
        foreach (array_intersect_key(['userid'=>'clients', 'clientid'=>'clients', 'packageid'=>'products', 'ticketid'=>'tickets', 'invoiceid'=>'invoices'], array_flip($columns)) as $field => $target) {
            $related[$field] = self::relatedUrls($adminId, $target, array_map(function ($row) use ($field) { return ((array) $row)[$field] ?? 0; }, $result['rows']));
        }
        $rows = [];
        foreach ($result['rows'] as $record) {
            $record = array_intersect_key((array) $record, array_flip($fields));
            $cells = [];
            foreach ($columns as $field) {
                $url = null;
                if ($field === 'id') $url = self::url($resource, $record);
                elseif (isset($related[$field])) $url = $related[$field][(int) ($record[$field] ?? 0)] ?? null;
                $cells[] = ['text'=>(string) ($record[$field] ?? ''), 'url'=>$url, 'badge'=>in_array($field, ['status','domainstatus','urgency'], true)];
            }
            $details = [];
            foreach (array_diff($fields, $columns) as $field) if (isset($record[$field]) && (string) $record[$field] !== '') $details[$labels[$field] ?? ucfirst($field)] = (string) $record[$field];
            $rows[] = ['id'=>(int) $record['id'], 'cells'=>$cells, 'details'=>$details];
        }
        $first = $rows ? (($result['page'] - 1) * $result['page_size'] + 1) : 0;
        $last = $rows ? $first + count($rows) - 1 : 0;
        return ['kind'=>'records', 'resource'=>$resource, 'title'=>CopilotDatabasePolicy::resources()[$resource]['label'],
            'subtitle'=>"Showing {$first}–{$last} of {$result['total']} permitted records", 'columns'=>array_map(function ($field) use ($labels) { return $labels[$field] ?? ucfirst($field); }, $columns), 'rows'=>$rows,
            'next_prompt'=>$result['has_more'] ? $nextPrompt : '', 'page'=>$result['page'], 'total'=>$result['total'],
            'context'=>['resource'=>$resource, 'record_ids'=>array_column($rows, 'id'), 'total'=>$result['total'], 'page'=>$result['page']]];
    }

    public static function read(string $action, array $params, int $adminId): array
    {
        if ($action === 'database_capabilities') return ['success'=>true, 'data'=>CopilotDatabasePolicy::capabilities($adminId)];
        $page = max(1, min(10000, (int) ($params['page'] ?? 1)));
        $next = '';
        if ($action === 'client_lookup') {
            $search = trim((string) ($params['search'] ?? ''));
            if ($search === '') throw new \InvalidArgumentException('A client ID, name, company, or email is required.');
            $fields = CopilotDatabasePolicy::readFields($adminId, 'clients');
            $q = CopilotDatabasePolicy::query($adminId, 'clients');
            if (ctype_digit($search)) $q->where('id', (int) $search);
            else $q->where(function ($nested) use ($search, $fields) {
                // % and _ in the search are literal ("john_doe@" must not match every client); the same in MySQL and SQLite.
                $like = function (string $text) { return '%' . strtr($text, ['!'=>'!!', '%'=>'!%', '_'=>'!_']) . '%'; };
                $nested->where('id', 0);
                foreach (['email','companyname','firstname','lastname'] as $field) {
                    if (in_array($field, $fields, true)) $nested->orWhereRaw($field . " LIKE ? ESCAPE '!'", [$like($search)]);
                }
                if (in_array('firstname', $fields, true) && in_array('lastname', $fields, true)) {
                    $words = preg_split('/\s+/', $search, 2);
                    if (count($words) === 2) $nested->orWhere(function ($both) use ($words, $like) { $both->whereRaw("firstname LIKE ? ESCAPE '!'", [$like($words[0])])->whereRaw("lastname LIKE ? ESCAPE '!'", [$like($words[1])]); });
                }
            });
            $total = (clone $q)->count();
            $limit = CopilotDatabasePolicy::rule($adminId, 'clients', 'select')['limit'];
            $result = ['resource'=>'clients', 'rows'=>$q->orderBy('id', 'desc')->offset(($page-1)*$limit)->limit($limit)->get($fields)->toArray(), 'total'=>$total, 'page'=>$page, 'page_size'=>$limit, 'has_more'=>$page*$limit<$total];
            $next = 'Find clients matching ' . $search . ', page ' . ($page+1);
        } elseif (in_array($action, ['client_invoices','client_services'], true)) {
            $resource = $action === 'client_invoices' ? 'invoices' : 'services';
            $clientId = (int) ($params['client_id'] ?? 0);
            if (!CopilotDatabasePolicy::query($adminId, 'clients')->where('id', $clientId)->exists()) throw new \RuntimeException('Client is outside your permitted scope.');
            $filters = ['userid'=>$clientId];
            if (!empty($params['status'])) $filters[$resource === 'invoices' ? 'status' : 'domainstatus'] = $params['status'];
            $result = CopilotDatabasePolicy::select($adminId, $resource, $filters, $page);
            $result['client_id'] = $clientId;
            $next = 'Show ' . $resource . ' for client #' . $clientId . ', page ' . ($page+1) . (!empty($params['status']) ? ', status ' . $params['status'] : '');
        } elseif ($action === 'activity_search') {
            [$result, $next] = self::activity($params, $adminId, $page);
        } elseif ($action === 'open_tickets') {
            $fields = CopilotDatabasePolicy::readFields($adminId, 'tickets');
            if (!in_array('status', $fields, true)) throw new \RuntimeException('Ticket status is not readable for this role.');
            $q = CopilotDatabasePolicy::query($adminId, 'tickets')->whereIn('status', ['Open','Customer-Reply','In Progress','On Hold']);
            $limit = min(CopilotDatabasePolicy::rule($adminId, 'tickets', 'select')['limit'], max(1, min(50, (int) ($params['limit'] ?? 20))));
            $total = (clone $q)->count();
            $result = ['resource'=>'tickets', 'rows'=>$q->orderBy('id', 'desc')->offset(($page-1)*$limit)->limit($limit)->get($fields)->toArray(), 'total'=>$total, 'page'=>$page, 'page_size'=>$limit, 'has_more'=>$page*$limit<$total];
            $next = 'Show open tickets page ' . ($page+1);
        } else {
            $map = ['invoice_lookup'=>['invoices','invoice_id'], 'service_lookup'=>['services','service_id'], 'product_lookup'=>['products','product_id'], 'ticket_lookup'=>['tickets','ticket_id']];
            if (isset($map[$action])) {
                [$resource, $idKey] = $map[$action]; $filters = ['id'=>(int) ($params[$idKey] ?? 0)];
            } elseif ($action === 'gateway_diagnostics') {
                $resource = 'gateway_logs'; $filters = empty($params['gateway']) ? [] : ['gateway'=>$params['gateway']];
            } elseif ($action === 'database_select') {
                $resource = (string) ($params['resource'] ?? '');
                $filters = json_decode((string) ($params['filters_json'] ?? '{}'), true);
                if (!is_array($filters)) throw new \InvalidArgumentException('filters_json must be an object of equality filters.');
            } else throw new \RuntimeException('Unsupported records tool.');
            $result = CopilotDatabasePolicy::select($adminId, $resource, $filters, $page);
            $next = 'Query ' . $resource . ' with equality filters ' . json_encode($filters) . ', page ' . ($page+1);
        }
        $card = self::card($result, $adminId, $next);
        if (!empty($result['client_id'])) {
            $card['context']['client_id'] = $result['client_id'];
            $card['links'][] = ['text'=>'Open client #' . $result['client_id'], 'url'=>self::relatedUrl($adminId, 'clients', $result['client_id'])];
            $card['subtitle'] .= ' · Client #' . $result['client_id'];
        }
        if ($action === 'client_lookup' && $result['total'] > 1) $result['instruction'] = 'Multiple clients match. Ask the administrator to choose a client ID before accessing related records or proposing changes.';
        return ['success'=>true, 'data'=>$result, 'result_cards'=>[$card]];
    }

    /** The WHMCS activity log by client, person, text and dates. Without a client it covers 30 days unless dates are given. */
    private static function activity(array $params, int $adminId, int $page): array
    {
        $limit = CopilotDatabasePolicy::rule($adminId, 'activity_log', 'select')['limit'];
        $fields = CopilotDatabasePolicy::readFields($adminId, 'activity_log');
        $clientId = (int) ($params['client_id'] ?? 0);
        $staff = trim((string) ($params['done_by'] ?? ''));
        $search = trim((string) ($params['search'] ?? ''));
        $dates = [];
        foreach (['from', 'to'] as $key) {
            $dates[$key] = trim((string) ($params[$key] ?? ''));
            if ($dates[$key] !== '' && (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $dates[$key], $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1]))) throw new \InvalidArgumentException('Dates must look like 2026-12-31.');
        }
        if ($dates['from'] === '' && $clientId <= 0) $dates['from'] = date('Y-m-d', strtotime(($dates['to'] ?: 'today') . ' -30 days'));
        $needed = array_keys(array_filter(['date'=>$dates['from'] . $dates['to'] !== '', 'userid'=>$clientId > 0, 'user'=>$staff !== '', 'description'=>$search !== '']));
        if ($denied = array_diff($needed, $fields)) throw new \RuntimeException('This role may not read these activity log fields: ' . implode(', ', $denied) . '.');

        $q = CopilotDatabasePolicy::query($adminId, 'activity_log');
        if ($clientId > 0) $q->where('userid', $clientId);
        if ($dates['from'] !== '') {
            $q->where('date', '>=', $dates['from'] . ' 00:00:00');
            // The date has no index: start after the last older row, so a big log is not scanned from its first line.
            if ($clientId <= 0) $q->where('id', '>', (int) Capsule::table('tblactivitylog')->where('date', '<', $dates['from'] . ' 00:00:00')->orderBy('id', 'desc')->value('id'));
        }
        if ($dates['to'] !== '') $q->where('date', '<=', $dates['to'] . ' 23:59:59');
        foreach (['user'=>$staff, 'description'=>$search] as $field => $text) {
            if ($text !== '') $q->whereRaw($field . " LIKE ? ESCAPE '!'", ['%' . strtr($text, ['!'=>'!!', '%'=>'!%', '_'=>'!_']) . '%']);
        }
        $total = (clone $q)->count();
        $rows = CopilotDatabasePolicy::redactRows('activity_log', $q->orderBy('id', 'desc')->offset(($page - 1) * $limit)->limit($limit)->get($fields)->toArray());
        $used = array_filter(['client_id'=>$clientId, 'done_by'=>$staff, 'search'=>$search] + $dates);
        return [['resource'=>'activity_log', 'rows'=>$rows, 'page'=>$page, 'page_size'=>$limit, 'total'=>$total, 'has_more'=>$page * $limit < $total, 'searched'=>$used],
            'Search the activity log with ' . json_encode($used) . ', page ' . ($page + 1)];
    }
}
