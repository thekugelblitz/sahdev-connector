<?php

namespace SahdevCloud\Lib;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

require_once __DIR__ . '/Abis.php';
require_once __DIR__ . '/AbisCopy.php';
require_once __DIR__ . '/AbisGuard.php';
require_once __DIR__ . '/AbisCards.php';
require_once __DIR__ . '/BiAi.php';

/**
 * ABIS "Ask anything": a question in the owner's own words, answered from the warehouse.
 *
 * One AI call on Sahdev Cloud sorts the question. The AI gets the warehouse's table and column names, never a row.
 *  - A number question ("how many...", "which product...") comes back as one read-only query. AbisGuard checks
 *    it, this WHMCS runs it, and the rows are shown as they are. No figure ever comes from the AI, and no row
 *    leaves this server.
 *  - A knowledge question ("why do clients...", "how did we fix...") comes back as search words. The best 20
 *    cards are found here and a second call words the answer from them; a sentence with a number that is in
 *    no card is left out, and the tickets behind the answer are listed.
 */
final class AbisAsk
{
    const MAX = 300;
    const TIMEOUT = 25;
    const CARDS = 20;

    /** What the column names do not say. Sent with the table list. */
    const NOTES = [
        'Dates are text like 2026-03-31 or 2026-03-31 14:05:00. For a month use SUBSTR(col, 1, 7). Do not use EXTRACT or DATE_FORMAT.',
        'Write text values in single quotes. Use only common functions: COUNT, SUM, AVG, MIN, MAX, ROUND, COALESCE, IF, CONCAT, SUBSTR, DATE, DATEDIFF, DATE_SUB, NOW.',
        'The text of tickets and replies is not in these tables. A question about what tickets say is answered from cards, not by a query.',
        'clients.status: Active, Inactive, Closed. clients.currency = currencies.id.',
        'services.domainstatus: Pending, Active, Suspended, Terminated, Cancelled, Fraud, Completed. services.packageid = products.id. services.userid = clients.id.',
        'services.amount is the recurring amount per services.billingcycle (Monthly, Quarterly, Semi-Annually, Annually, Biennially, Triennially, One Time, Free Account).',
        'domains.status: Pending, Active, Grace, Redemption, Expired, Transferred Away, Cancelled, Fraud. domains.recurringamount is per registrationperiod years.',
        'invoices.status: Draft, Unpaid, Paid, Cancelled, Refunded, Collections. invoice_items.invoiceid = invoices.id.',
        'payments: amountin is money received and amountout a refund, in the client\'s currency; divide by payments.rate for the main currency.',
        'Other amounts are in the client\'s currency: join clients then currencies and divide by currencies.rate for the main currency.',
        'tickets.status: Open, Answered, Customer-Reply, On Hold, In Progress, Closed. tickets.did = departments.id. replies.tid = tickets.id. replies.admin is the staff member\'s name, empty for the client.',
        'cards: one AI note per ticket (cards.id = tickets.id): topic, problem, cause, fix, mood (calm, worried, upset, angry, happy), solved (1 or 0), state (use state = \'done\').',
    ];

    const EXAMPLES = [
        'How many tickets did each department get per month this year?',
        'Which products have the most cancelled services?',
        'Which 10 clients paid us the most in the last 12 months?',
        'Why do clients cancel?',
        'How did we fix email delivery problems?',
        'What are clients most upset about?',
    ];

    /** The tables and columns the AI may use, one table per line. */
    public static function schema(): string
    {
        $lines = [];
        foreach (array_keys(AbisGuard::tables()) as $name) {
            $columns = $name === 'cards' ? ['id', 'day', 'did', 'topic', 'problem', 'cause', 'fix', 'mood', 'solved', 'state'] : array_values(array_diff(AbisCopy::columns($name), AbisGuard::HIDDEN_COLUMNS));
            $lines[] = $name . '(' . implode(', ', $columns) . ')';
        }

        return implode("\n", $lines) . "\n\n" . implode("\n", self::NOTES);
    }

    public static function ask(string $question, int $adminId): array
    {
        $q = trim(mb_substr((string) preg_replace('/\s+/u', ' ', $question), 0, self::MAX));
        if (mb_strlen($q) < 5) {
            return self::no('bad_request', 'Type a question first.');
        }
        try {
            $cloud = Cloud\CloudProvider::current();
        } catch (\Throwable $e) {
            return self::no('no_cloud', 'This WHMCS is not connected to Sahdev Cloud.');
        }
        $settings = Abis::settings();
        $day = 'asks:' . date('Y-m-d');
        $asked = (int) Abis::get($day, 0);
        if ($asked >= $settings['ask_per_day']) {
            return self::no('limit', 'Today\'s ' . $settings['ask_per_day'] . ' questions are used. The limit is in the settings of this page.');
        }
        Abis::set($day, $asked + 1);
        try {
            $plan = $cloud->abis('plan', ['question' => $q, 'schema' => self::schema(), 'today' => date('Y-m-d'), 'sql' => $settings['ask_sql'] === 1], self::TIMEOUT);
        } catch (\Throwable $e) {
            return self::no('ai_failed', 'The AI did not answer: ' . self::plain($e));
        }
        $type = (string) ($plan['type'] ?? '');
        $model = (string) ($plan['model'] ?? '');
        if ($type === 'sql' && $settings['ask_sql'] === 1) {
            return self::number($q, (string) ($plan['sql'] ?? ''), (string) ($plan['title'] ?? ''), $model);
        }
        if ($type === 'cards') {
            return self::knowledge($cloud, $q, (string) ($plan['search'] ?? $q), $model);
        }

        return ['status' => 'success', 'kind' => 'none', 'question' => $q, 'lines' => ['The warehouse cannot answer this question. Ask about clients, services, domains, invoices, payments or tickets.'], 'model' => $model];
    }

    private static function number(string $q, string $sql, string $title, string $model): array
    {
        $checked = AbisGuard::check($sql);
        if (!$checked['ok']) {
            ModuleLogger::warning('Abis.ask', 'Query refused: ' . $checked['why'], null);

            return ['status' => 'success', 'kind' => 'none', 'question' => $q, 'lines' => ['The AI wrote a query that the guard did not let through, so nothing was run. Try asking in other words.'], 'why' => $checked['why'], 'model' => $model];
        }
        try {
            $result = AbisGuard::run($checked['sql']);
        } catch (\Throwable $e) {
            ModuleLogger::warning('Abis.ask', 'Query failed: ' . self::plain($e), null);

            return ['status' => 'success', 'kind' => 'none', 'question' => $q, 'lines' => ['The query for this question did not run. Try asking in other words.'], 'query' => $sql, 'model' => $model];
        }

        return ['status' => 'success', 'kind' => 'table', 'question' => $q, 'title' => mb_substr($title, 0, 120), 'cols' => $result['cols'], 'rows' => $result['rows'], 'more' => $result['more'], 'query' => $sql, 'model' => $model];
    }

    private static function knowledge($cloud, string $q, string $search, string $model): array
    {
        $cards = AbisCards::search($search . ' ' . $q, self::CARDS);
        if (!$cards) {
            return ['status' => 'success', 'kind' => 'none', 'question' => $q, 'lines' => ['No ticket the AI has read is about this. Tickets are read after you approve the reading on the Overview tab.'], 'model' => $model];
        }
        $facts = array_map([AbisCards::class, 'fact'], $cards);
        try {
            $answer = $cloud->abis('answer', ['question' => $q, 'facts' => $facts], self::TIMEOUT);
        } catch (\Throwable $e) {
            return self::no('ai_failed', 'The AI did not answer: ' . self::plain($e));
        }
        $lines = [];
        foreach ((array) ($answer['lines'] ?? []) as $line) {
            $line = trim((string) $line);
            // The AI words what the cards say. A number that is in no card is not from this WHMCS: the sentence leaves.
            if ($line !== '' && !BiAi::unknownNumbers($line, array_merge($facts, [$q]))) {
                $lines[] = $line;
            }
        }
        if (!$lines) {
            $lines = ['The tickets found do not answer this clearly. They are listed below.'];
        }

        return ['status' => 'success', 'kind' => 'text', 'question' => $q, 'lines' => $lines, 'model' => (string) ($answer['model'] ?? $model),
            'sources' => array_map(function ($c) { return ['id' => $c['id'], 'day' => $c['day'], 'topic' => $c['topic'], 'problem' => $c['problem'], 'solved' => $c['solved']]; }, array_slice($cards, 0, 8))];
    }

    private static function no(string $code, string $message): array
    {
        return ['status' => 'error', 'code' => $code, 'message' => $message];
    }

    private static function plain(\Throwable $e): string
    {
        return mb_substr((string) preg_replace('/\s+/', ' ', $e->getMessage()), 0, 200);
    }
}
