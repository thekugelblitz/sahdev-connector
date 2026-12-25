<?php
namespace SahdevCloud\Lib;

use WHMCS\Database\Capsule;

/**
 * Copilot's "Trace billing": one client's or one invoice's money, cross-checked. Reads only, through
 * CopilotDatabasePolicy (role grants and client scope apply). The sums are done here, in cents, never by the AI.
 *
 * WHMCS 9 books credit notes (money in) and debit notes (money out) in tblaccounts; WHMCS 8 lowers the invoice
 * total by the credit used. In both, what is owed = total - (money in - money out) of all rows of the invoice.
 */
final class BillingTrace
{
    private const NEEDS = [
        'invoices' => ['userid','invoicenum','date','datepaid','subtotal','tax','tax2','credit','total','status'],
        'transactions' => ['userid','invoiceid','date','gateway','transid','amountin','amountout','description','billingnoteid'],
        'credit_ledger' => ['clientid','date','description','amount'],
        'clients' => ['credit','currency'],
        'invoice_items' => ['invoiceid','amount'],
    ];
    private const MAX_INVOICES = 200;
    private const MAX_ROWS = 5000;
    private const MAX_FINDINGS = 40;
    private const MAX_EVENTS = 50;
    private const LEVELS = ['Problem', 'Check', 'Info'];

    private $adminId;
    private $currency = '';
    private $findings = [];
    private $notChecked = [];

    private function __construct(int $adminId) { $this->adminId = $adminId; }

    public static function run(array $params, int $adminId): array
    {
        return (new self($adminId))->trace((int) ($params['client_id'] ?? 0), (int) ($params['invoice_id'] ?? 0));
    }

    private function trace(int $clientId, int $invoiceId): array
    {
        if ($clientId <= 0 && $invoiceId <= 0) throw new \InvalidArgumentException('Give a client ID or an invoice ID.');
        foreach (['invoices', 'transactions'] as $resource) if ($why = $this->denied($resource)) throw new \RuntimeException($why);

        // 1. The invoices.
        $q = $this->query('invoices');
        if ($invoiceId > 0) {
            $invoices = $this->rows('invoices', $q->where('id', $invoiceId));
            if (!$invoices || ($clientId > 0 && (int) $invoices[0]->userid !== $clientId)) throw new \RuntimeException('Invoice not found in your permitted scope' . ($clientId > 0 ? ' for this client.' : '.'));
            $clientId = (int) $invoices[0]->userid;
        } else {
            $q->where('userid', $clientId);
            $count = (clone $q)->count();
            $invoices = $this->rows('invoices', $q->orderBy('id', 'desc')->limit(self::MAX_INVOICES));
            if ($count > self::MAX_INVOICES) $this->notChecked[] = 'Only the newest ' . self::MAX_INVOICES . ' of ' . $count . ' invoices. Trace an older invoice by its ID.';
        }
        $byId = [];
        foreach ($invoices as $invoice) $byId[(int) $invoice->id] = $invoice;

        // 2. Every payment, refund and note of those invoices, and the client's own newest ones (unlinked, repeated).
        $rows = [];
        if ($byId) foreach ($this->rows('transactions', $this->query('transactions')->whereIn('invoiceid', array_keys($byId))) as $row) $rows[(int) $row->id] = $row;
        $own = $this->query('transactions')->where('userid', $clientId);
        if ((clone $own)->count() > self::MAX_ROWS) $this->notChecked[] = 'Repeated and unlinked payments older than the newest ' . self::MAX_ROWS . ' transactions.';
        foreach ($this->rows('transactions', $own->orderBy('id', 'desc')->limit(self::MAX_ROWS)) as $row) $rows[(int) $row->id] = $row;
        ksort($rows);

        // 3. The client's credit.
        $client = null;
        if ($why = $this->denied('clients')) $this->notChecked[] = 'Client credit balance and currency. ' . $why;
        else {
            $client = $this->rows('clients', $this->query('clients')->where('id', $clientId))[0] ?? null;
            if ($client) $this->currency = (string) Capsule::table('tblcurrencies')->where('id', (int) $client->currency)->value('code');
            elseif ($invoiceId <= 0) throw new \RuntimeException('Client not found in your permitted scope.');
        }
        $ledger = null;
        if ($why = $this->denied('credit_ledger')) $this->notChecked[] = 'Client credit history. ' . $why;
        else {
            $ledger = $this->rows('credit_ledger', $this->query('credit_ledger')->where('clientid', $clientId)->orderBy('id', 'desc')->limit(self::MAX_ROWS + 1));
            if (count($ledger) > self::MAX_ROWS) { $ledger = null; $this->notChecked[] = 'Client credit history: more than ' . self::MAX_ROWS . ' lines.'; }
        }

        // 4. The checks.
        $lines = $this->lineTotals(array_keys($byId));
        $byInvoice = [];
        foreach ($rows as $row) $byInvoice[(int) $row->invoiceid][] = $row;
        $owed = [];
        foreach ($byId as $id => $invoice) $owed[$id] = $this->checkInvoice($invoice, $byInvoice[$id] ?? [], $ledger, $lines);
        $this->checkRepeated($rows, $invoiceId);
        $this->checkLinks($rows, $byId, $clientId, $invoiceId, $invoiceId > 0 ? $owed[$invoiceId] : 0);
        $this->checkCredit($client, $ledger, $clientId);

        return $this->result($clientId, $invoiceId, $byId, $rows, $client, $ledger, $owed);
    }

    /** Why this resource cannot be used for a trace by this role, or '' when it can. */
    private function denied(string $resource): string
    {
        $label = CopilotDatabasePolicy::resources()[$resource]['label'];
        try { $fields = CopilotDatabasePolicy::readFields($this->adminId, $resource); }
        catch (\Throwable $e) { return 'Trace billing needs read access to "' . $label . '" in Copilot Database Access.'; }
        $missing = array_diff(self::NEEDS[$resource], $fields, CopilotDatabasePolicy::missingFields($resource));
        return $missing ? 'Trace billing needs these fields of "' . $label . '" in Copilot Database Access: ' . implode(', ', $missing) . '.' : '';
    }

    private function query(string $resource) { return CopilotDatabasePolicy::query($this->adminId, $resource); }

    private function rows(string $resource, $query): array
    {
        return $query->get(CopilotDatabasePolicy::readFields($this->adminId, $resource))->toArray();
    }

    /** Sum of the lines per invoice ID, or null when the role cannot read them. */
    private function lineTotals(array $ids): ?array
    {
        if ($why = $this->denied('invoice_items')) { $this->notChecked[] = 'Invoice lines against the subtotal. ' . $why; return null; }
        $sums = [];
        if ($ids) foreach ($this->rows('invoice_items', $this->query('invoice_items')->whereIn('invoiceid', $ids)) as $line) $sums[(int) $line->invoiceid] = ($sums[(int) $line->invoiceid] ?? 0) + self::cents($line->amount);
        return $sums;
    }

    /** Checks one invoice against its rows; returns what is owed, in cents. */
    private function checkInvoice(object $invoice, array $rows, ?array $ledger, ?array $lines): int
    {
        $id = (int) $invoice->id;
        $status = (string) $invoice->status;
        $total = self::cents($invoice->total);
        $credit = self::cents($invoice->credit);
        $in = $out = $notes = 0; // payments, refunds, credit notes less debit notes
        foreach ($rows as $row) {
            if (self::isNote($row)) $notes += self::cents($row->amountin) - self::cents($row->amountout);
            else { $in += self::cents($row->amountin); $out += self::cents($row->amountout); }
        }
        $owed = $total - ($in - $out) - $notes;
        if ($status === 'Draft') return $owed;
        $kept = $in - $out;
        $fix = 'Open the invoice and compare its payments, refunds and notes.';

        if ($status === 'Paid' && $owed > 0) {
            if ($out >= $owed) $this->add('Info', 'Paid, with a refund', "{$this->money($out)} of the {$this->money($in)} paid was refunded and the invoice still says Paid. That is normal for a part refund.", 'Nothing to fix if the refund was meant.', [$id]);
            else $this->add('Problem', 'Marked Paid but money is missing', "The invoice total is {$this->money($total)}, but only {$this->money($total - $owed)} is recorded: {$this->money($owed)} is missing.", 'Find the payment at the gateway, then record it on the invoice in WHMCS.', [$id]);
        }
        if (in_array($status, ['Unpaid', 'Payment Pending', 'Collections'], true) && $owed <= 0 && ($kept + $notes > 0 || $credit > 0)) {
            $this->add('Problem', "Covered in full but still {$status}", "Payments, credit and notes cover the whole total of {$this->money($total)}, so the client may be chased for money already paid.", $fix . ' Then correct its status in WHMCS.', [$id]);
        }
        if ($owed < 0 && !in_array($status, ['Cancelled', 'Refunded'], true)) {
            $over = -$owed;
            // Notes, not cash, made the extra: a refund would give away money that never came in.
            if ($kept < $over) $this->add('Problem', 'Credited more than the total', "Credit notes and payments are {$this->money($over)} above the total, but only {$this->money($kept)} of payments came in.", 'Compare the credit notes in the invoice ledger: one may be applied twice. Do not refund.', [$id]);
            elseif ($ledger === null) $this->add('Check', 'Paid too much', "{$this->money($over)} more than the total was recorded. The credit history could not be read, so it is not known whether it became client credit.", $fix, [$id]);
            elseif (self::creditedFor($ledger, $id) >= $over) $this->add('Info', 'Paid too much, kept as credit', "{$this->money($over)} more than the total was paid, and the credit history shows it was added to the client's credit.", 'Nothing to fix.', [$id]);
            else $this->add('Problem', 'Paid too much, not given back', "{$this->money($over)} more than the total was recorded, and no credit line for this invoice covers it.", 'First check at the gateway that all of it really arrived. If so, refund the extra from the invoice or add it as client credit in WHMCS; if not, remove the extra payment line.', [$id]);
        }
        if (in_array($status, ['Cancelled', 'Refunded'], true) && $kept > 0 && ($ledger === null || self::creditedFor($ledger, $id) < $kept)) {
            $this->add($ledger === null ? 'Check' : 'Problem', "{$status}, but money was kept", "{$this->money($kept)} of payments was not refunded" . ($ledger === null ? '; the credit history could not be read.' : ', and no credit line for this invoice covers it.'), 'Check at the gateway that the money arrived, then refund it from the invoice or add it as client credit in WHMCS.', [$id]);
        }
        $same = [];
        foreach ($rows as $row) if (self::isNote($row) && self::cents($row->amountin) > 0) $same[self::cents($row->amountin)][] = (int) $row->id;
        foreach ($same as $cents => $ids) {
            if (count($ids) > 1) $this->add('Check', 'Same credit note amount applied ' . count($ids) . ' times', count($ids) . " credit notes of {$this->money($cents)} each lower this invoice.", 'Open the invoice ledger and check that each note was meant.', [$id], $ids);
        }
        if ($out > $in) $this->add('Check', 'Refunds are higher than payments', "{$this->money($out)} was refunded but {$this->money($in)} of payments is recorded.", 'Compare the refunds with the gateway. A payment may be missing or a refund recorded twice.', [$id]);

        $gross = self::cents($invoice->subtotal) + self::cents($invoice->tax) + self::cents($invoice->tax2);
        if ($total !== $gross && $total !== $gross - $credit) $this->add('Check', 'Total does not match its parts', "Subtotal and tax make {$this->money($gross)}, credit used is {$this->money($credit)}, but the total says {$this->money($total)}.", 'Open the invoice and check its lines and tax.', [$id]);
        // With tax included in the prices, lines and subtotal differ rightly: compare untaxed invoices only.
        elseif ($lines !== null && $gross === self::cents($invoice->subtotal) && ($lines[$id] ?? 0) !== $gross) $this->add('Check', 'Lines do not add up to the subtotal', "The lines make {$this->money($lines[$id] ?? 0)}, the subtotal says {$this->money($gross)}.", 'Open the invoice and check its lines.', [$id]);

        return $owed;
    }

    /** The same gateway transaction ID recorded more than once. */
    private function checkRepeated(array $rows, int $invoiceId): void
    {
        $groups = [];
        foreach ($rows as $row) {
            if (!self::isNote($row) && trim((string) $row->transid) !== '' && self::cents($row->amountin) > 0) $groups[strtolower($row->gateway . '|' . trim((string) $row->transid))][] = $row;
        }
        foreach ($groups as $group) {
            $invoices = array_values(array_unique(array_map(function ($row) { return (int) $row->invoiceid; }, $group)));
            if (count($group) < 2 || ($invoiceId > 0 && !in_array($invoiceId, $invoices, true))) continue;
            $same = count(array_unique(array_map(function ($row) { return self::cents($row->amountin); }, $group))) === 1;
            $this->add($same ? 'Problem' : 'Check', $same ? 'Same payment recorded ' . count($group) . ' times' : 'One transaction ID on several payments',
                'Transaction ID ' . $group[0]->transid . ' appears as: ' . implode('; ', array_map(function ($row) { return $this->money(self::cents($row->amountin)) . ((int) $row->invoiceid ? ' on invoice #' . (int) $row->invoiceid : ' on no invoice'); }, array_slice($group, 0, 5))) . '.',
                'Check the gateway: if the client paid once, remove the extra one under the client\'s Transactions tab.', array_values(array_filter($invoices)), array_map(function ($row) { return (int) $row->id; }, $group));
        }
    }

    /** Money on no invoice, on a missing one, or on another client's. */
    private function checkLinks(array $rows, array $byId, int $clientId, int $invoiceId, int $owed): void
    {
        $unknown = [];
        foreach ($rows as $row) {
            $id = (int) $row->invoiceid;
            if ($id > 0 && isset($byId[$id])) {
                if ((int) $row->userid > 0 && (int) $row->userid !== $clientId) $this->add('Problem', 'Recorded under another client', "Transaction #{$row->id} is on invoice #{$id} but belongs to client #{$row->userid}, not to client #{$clientId}.", 'Edit the transaction in WHMCS so that client and invoice match.', [$id], [(int) $row->id]);
            } elseif ($id > 0) $unknown[$id][] = (int) $row->id;
            elseif (!self::isNote($row)) {
                $in = self::cents($row->amountin); $out = self::cents($row->amountout);
                if ($invoiceId > 0 && ($owed <= 0 || $in !== $owed)) continue; // for one invoice: only a payment that would settle it
                if ($in > 0) $this->add('Check', 'Payment on no invoice', "{$this->money($in)} on " . substr((string) $row->date, 0, 10) . ($invoiceId > 0 ? ' is exactly what this invoice still needs.' : ' is not linked to an invoice.'), 'Client\'s Transactions tab: link it to its invoice if it belongs to one.', [], [(int) $row->id]);
                elseif ($out > 0) $this->add('Check', 'Refund on no invoice', "{$this->money($out)} on " . substr((string) $row->date, 0, 10) . ' is not linked to an invoice.', 'Client\'s Transactions tab: link it to the invoice it refunds.', [], [(int) $row->id]);
            }
        }
        if ($invoiceId > 0 || !$unknown) return;
        $owners = [];
        foreach ($this->rows('invoices', $this->query('invoices')->whereIn('id', array_keys($unknown))) as $invoice) $owners[(int) $invoice->id] = (int) $invoice->userid;
        foreach ($unknown as $id => $transactions) {
            if (!isset($owners[$id])) $this->add('Check', 'Invoice not found', "Transactions of this client point to invoice #{$id}, which was deleted or is outside your permitted scope.", 'Client\'s Transactions tab: check which invoice they belong to.', [], $transactions);
            elseif ($owners[$id] !== $clientId) $this->add('Problem', 'Paid on another client\'s invoice', "Money of this client is recorded on invoice #{$id} of client #{$owners[$id]}.", 'Edit the transaction in WHMCS so that client and invoice match.', [$id], $transactions);
        }
    }

    private function checkCredit(?object $client, ?array $ledger, int $clientId): void
    {
        if (!$client) return;
        $balance = self::cents($client->credit);
        if ($balance < 0) $this->add('Problem', 'Credit balance below zero', "The client's credit is {$this->money($balance)}.", 'Client profile > Manage Credits.');
        if ($ledger === null) return;
        $sum = self::ledgerSum($ledger);
        if ($sum !== $balance) $this->add('Check', 'Credit history and balance differ', "The credit history adds up to {$this->money($sum)}, but the balance says {$this->money($balance)}: a difference of {$this->money(abs($balance - $sum))}. Someone may have changed the balance or a line directly.", 'Client profile > Manage Credits. The activity log can show who changed it.');
    }

    private function add(string $level, string $title, string $detail, string $fix, array $invoices = [], array $transactions = []): void
    {
        $this->findings[] = ['level'=>$level, 'title'=>$title, 'detail'=>$detail, 'where_to_fix'=>$fix, 'invoice_ids'=>$invoices, 'transaction_ids'=>array_slice($transactions, 0, 20)];
    }

    private function result(int $clientId, int $invoiceId, array $invoices, array $rows, ?object $client, ?array $ledger, array $owed): array
    {
        $order = array_flip(self::LEVELS);
        $keyed = [];
        foreach ($this->findings as $i => $finding) $keyed[sprintf('%d-%06d', $order[$finding['level']], $i)] = $finding;
        ksort($keyed);
        $count = count($keyed);
        $findings = array_slice(array_values($keyed), 0, self::MAX_FINDINGS);
        if ($count > self::MAX_FINDINGS) $this->notChecked[] = 'Shown: the first ' . self::MAX_FINDINGS . ' of ' . $count . ' findings, most serious first.';

        $events = $this->events($invoiceId, $invoices, $rows, $ledger ?? []);
        $eventCount = count($events);
        $events = array_slice($events, -self::MAX_EVENTS);
        $totals = ['invoices'=>count($invoices), 'payments'=>0, 'refunds'=>0, 'credit_notes'=>0, 'debit_notes'=>0, 'still_owed'=>0];
        foreach ($rows as $row) {
            if ($invoiceId > 0 && (int) $row->invoiceid !== $invoiceId) continue;
            $totals[self::isNote($row) ? 'credit_notes' : 'payments'] += self::cents($row->amountin);
            $totals[self::isNote($row) ? 'debit_notes' : 'refunds'] += self::cents($row->amountout);
        }
        foreach ($invoices as $id => $invoice) if (in_array((string) $invoice->status, ['Unpaid', 'Payment Pending', 'Collections'], true)) $totals['still_owed'] += max(0, $owed[$id]);
        foreach ($totals as $key => $value) if ($key !== 'invoices') $totals[$key] = $this->money($value);
        if ($client) $totals['client_credit_balance'] = $this->money(self::cents($client->credit));
        if ($ledger !== null) $totals['client_credit_history_sum'] = $this->money(self::ledgerSum($ledger));

        $subject = $invoiceId > 0 ? "Invoice #{$invoiceId}" : "Client #{$clientId}";
        $context = array_filter(['resource'=>'billing_trace', 'client_id'=>$clientId, 'invoice_id'=>$invoiceId]);
        $invoiceCell = function ($id) use ($invoices) {
            // Another client's invoice was read through the same policy, so its link is permitted too.
            return ['text'=>$id ? '#' . $id : '', 'url'=>$id ? CopilotRecords::url('invoices', ['id'=>$id]) : null, 'badge'=>false];
        };
        $text = function ($value, $badge = false) { return ['text'=>(string) $value, 'url'=>null, 'badge'=>$badge]; };
        $findingRows = [];
        foreach ($findings as $i => $f) $findingRows[] = ['id'=>$i + 1, 'cells'=>[$text($f['level'], true), $text($f['title']), $invoiceCell($f['invoice_ids'][0] ?? 0), $text($f['detail']), $text($f['where_to_fix'])], 'details'=>[]];
        if (!$findingRows) $findingRows[] = ['id'=>1, 'cells'=>[$text('OK', true), $text('Everything checked adds up'), $invoiceCell(0), $text($this->notChecked ? 'Some things were not checked, see above.' : ''), $text('')], 'details'=>[]];
        $eventRows = [];
        foreach ($events as $i => $e) $eventRows[] = ['id'=>$i + 1, 'cells'=>[$text($e['date']), $text($e['event']), $invoiceCell($e['invoice_id']), $text($e['amount']), ['url'=>$e['url']] + $text($e['reference'])], 'details'=>[]];
        $card = ['kind'=>'records', 'resource'=>'billing_trace', 'next_prompt'=>'', 'page'=>1, 'context'=>$context];
        $links = [['text'=>'Open client #' . $clientId, 'url'=>CopilotRecords::url('clients', ['id'=>$clientId])]];

        return ['success'=>true, 'data'=>[
            'resource'=>'billing_trace', 'client_id'=>$clientId, 'invoice_id'=>$invoiceId ?: null, 'currency'=>$this->currency, 'total'=>$count,
            'totals'=>$totals, 'findings'=>$findings, 'not_checked'=>$this->notChecked, 'timeline'=>$events, 'timeline_total'=>$eventCount,
            'instruction'=>'The findings and the timeline are shown to the administrator as tables. Explain in plain words what happened and what to do first. Use only these figures: do no sums of your own. Say what was not checked. Fixes are made by staff in WHMCS; do not prepare a credit or an invoice change as a fix unless the administrator asks for exactly that. To see who made a change, use activity_search.',
        ], 'result_cards'=>[
            ['title'=>'Trace billing: ' . $subject, 'subtitle'=>$count . ' finding' . ($count === 1 ? '' : 's') . ($this->notChecked ? '. Not checked: ' . implode(' ', $this->notChecked) : ''), 'links'=>$links,
                'columns'=>['Level', 'Finding', 'Invoice', 'Detail', 'Where to fix'], 'rows'=>$findingRows, 'total'=>$count] + $card,
            ['title'=>'Billing timeline: ' . $subject, 'subtitle'=>'Showing the newest ' . count($events) . ' of ' . $eventCount . ' events, oldest first',
                'columns'=>['Date', 'Event', 'Invoice', 'Amount', 'Reference'], 'rows'=>$eventRows, 'total'=>$eventCount, 'context'=>null] + $card,
        ]];
    }

    /** Invoices, payments, refunds, notes and credit lines in one list, oldest first. */
    private function events(int $invoiceId, array $invoices, array $rows, array $ledger): array
    {
        $events = [];
        $event = function ($date, $what, $invoice, $cents, $reference = '', $url = null) use (&$events) {
            $events[] = ['date'=>substr((string) $date, 0, 16), 'event'=>$what, 'invoice_id'=>(int) $invoice, 'amount'=>$this->money($cents), 'reference'=>mb_substr((string) $reference, 0, 160), 'url'=>$url];
        };
        foreach ($invoices as $id => $invoice) $event($invoice->date, 'Invoice, now ' . $invoice->status, $id, self::cents($invoice->total), (string) $invoice->invoicenum !== '' ? 'Number ' . $invoice->invoicenum : '');
        foreach ($rows as $row) {
            if ($invoiceId > 0 && (int) $row->invoiceid !== $invoiceId) continue;
            $out = self::cents($row->amountout) > 0;
            $event($row->date, self::isNote($row) ? ($out ? 'Debit note' : 'Credit note') : ($out ? 'Refund' : 'Payment'), $row->invoiceid, self::cents($out ? $row->amountout : $row->amountin),
                self::isNote($row) ? trim((empty($row->billingnoteid) ? '' : 'Note #' . (int) $row->billingnoteid . ' ') . $row->description) : trim($row->gateway . ' ' . $row->transid),
                empty($row->billingnoteid) ? null : 'billing/billingnote/' . ($out ? 'debit' : 'credit') . '/' . (int) $row->billingnoteid);
        }
        foreach ($ledger as $line) {
            if ($invoiceId > 0 && !self::mentions($line, $invoiceId)) continue;
            $cents = self::cents($line->amount);
            $event($line->date, $cents < 0 ? 'Client credit used' : 'Client credit added', $invoiceId, abs($cents), $line->description);
        }
        // PHP 7.4 does not keep the order of equal dates by itself.
        $keyed = [];
        foreach ($events as $i => $e) $keyed[(strlen((string) $e['date']) <= 10 ? $e['date'] . ' 00:00:00' : $e['date']) . sprintf('|%06d', $i)] = $e; // a date with no time is the start of its day
        ksort($keyed, SORT_STRING);
        return array_values($keyed);
    }

    private static function cents($amount): int { return (int) round((float) $amount * 100); }
    private function money(int $cents): string { return trim(number_format($cents / 100, 2, '.', '') . ' ' . $this->currency); }
    /** Many real payments have no gateway name either, so only the note number or WHMCS's own note text counts. */
    private static function isNote(object $row): bool
    {
        return (int) ($row->billingnoteid ?? 0) > 0 || (trim((string) $row->transid) === '' && preg_match('/^Applied (Credit|Debit) Note\b/i', (string) $row->description));
    }
    private static function mentions(object $line, int $invoiceId): bool { return (bool) preg_match('/\bInvoice\s*#\s*' . $invoiceId . '(?!\d)/i',(string) $line->description); }

    private static function ledgerSum(array $ledger): int
    {
        return array_sum(array_map(function ($line) { return self::cents($line->amount); }, $ledger));
    }

    /** Credit added by lines that name this invoice ("Invoice #12 Overpayment"). */
    private static function creditedFor(array $ledger, int $invoiceId): int
    {
        return array_sum(array_map(function ($line) use ($invoiceId) { return self::mentions($line, $invoiceId) ? max(0, self::cents($line->amount)) : 0; }, $ledger));
    }
}
