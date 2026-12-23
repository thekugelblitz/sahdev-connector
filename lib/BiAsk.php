<?php

namespace SahdevCloud\Lib;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

/**
 * "Ask your business" (6.10.30): a question in the owner's own words, answered from one of the reports.
 *
 * Two AI calls on Sahdev Cloud. The first only chooses which report answers the question (from the list in
 * CATALOG, with the values each report offers). This WHMCS then builds that report and sends its figures as
 * short facts; the second call words the answer. The AI never supplies a figure: a sentence that holds a number
 * this WHMCS did not send is left out, and the report itself is shown under the answer.
 */
final class BiAsk
{
    /** Longest question. */
    const MAX = 200;
    /** Seconds per AI call: both must fit in the time the portal waits for a report. */
    const TIMEOUT = 9;
    /** An answer is kept this long, so going back to a question asks nothing again. */
    const KEEP = 1800;
    /** Answers kept and questions remembered. */
    const KEPT = 8;

    /** What the AI may choose from: key => [what it answers, values it offers]. `list_*` are the two inboxes. */
    const CATALOG = [
        'overview' => ['Recurring revenue a month, growth, money in, new and lost clients, overdue invoices, split by currency', []],
        'mrr_change' => ['Why recurring revenue went up or down: new, upgrades, downgrades, lost, exchange rate', []],
        'income_change' => ['Why the money that came in changed between two periods', []],
        'unpaid' => ['Overdue invoices: how much, how old, which clients', []],
        'lost_clients' => ['Clients who left in the period and what they paid', []],
        'list_money' => ['Money to act on: accounts hosted but not billed, billing mistakes, services not invoiced, old low prices', []],
        'list_clients' => ['Clients to act on: clients at risk of leaving, yearly renewals coming up, former clients to win back, upgrade chances', []],
        'renewals' => ['Renewals falling due in the next 30, 60 and 90 days and how much of it is usually paid', []],
        'leaving' => ['Why clients cancel: reasons with the monthly value lost', []],
        'profit' => ['Profit after costs. show=clients: per client, and clients who cost more than they pay. show=products: per product. show=servers: per server. show=support: what support costs against income. sort=low: least profit first. sort=high: most profit first',
            ['show' => ['clients', 'products', 'servers', 'support'], 'sort' => ['low', 'high']]],
        'pricing' => ['Pricing. show=gaps: prices in other currencies that drifted from the main price. show=rise: what a price rise would bring. show=promos: what each promo code brought',
            ['show' => ['gaps', 'rise', 'promos']]],
        'income' => ['Income. show=earned: income earned each month against money received, and prepaid income. show=sources: how much income hangs on one client, payment method, country, product group or server',
            ['show' => ['earned', 'sources']]],
        'team' => ['Support and Sahdev. show=quality: how fast staff answer tickets, tickets with no reply, tickets solved with one reply, client ratings, per department. show=week: the top ticket problems of last week. show=value: staff time Sahdev saved and what its AI cost',
            ['show' => ['week', 'quality', 'value']]],
    ];

    const EXAMPLES = [
        'Which clients cost me more than they pay?',
        'Why did my recurring revenue change this month?',
        'How much is overdue, and who owes the most?',
        'What would a 10% price rise bring?',
        'Which server earns the least?',
        'How fast do we answer tickets?',
    ];

    public static function report(array $view, array $params): array
    {
        $q = trim(mb_substr(preg_replace('/\s+/u', ' ', (string) ($params['q'] ?? '')), 0, self::MAX));
        $out = ['controls' => [[
            'key' => 'q', 'label' => 'Your question', 'type' => 'text', 'value' => $q, 'max' => self::MAX,
            'placeholder' => self::EXAMPLES[0], 'button' => 'Ask',
        ]]];
        if ($q === '') {
            return $out + ['sections' => self::start()];
        }
        if (!BiAi::enabled()) {
            return $out + ['notices' => [['tone' => 'warn', 'text' => Bi::settings()['ai'] === 1
                ? 'Ask needs a working connection to Sahdev Cloud. Check Sahdev Cloud > Connection.'
                : 'AI is switched off in the Business settings, so Ask is off too.']], 'sections' => self::start()];
        }

        $id = sha1(mb_strtolower($q) . '|' . $view['mode'] . '|' . $view['currency'] . '|' . $view['period'] . '|' . $view['today']);
        $kept = (array) Bi::get('ask_kept', []);
        $found = isset($kept[$id]) && (int) ($kept[$id]['at'] ?? 0) > time() - self::KEEP ? $kept[$id] : null;
        if ($found === null) {
            $limit = (int) Bi::settings()['ask_per_day'];
            $used = (array) Bi::get('ask_day', []);
            $count = ($used['day'] ?? '') === $view['today'] ? (int) ($used['n'] ?? 0) : 0;
            if ($count >= $limit) {
                return $out + ['notices' => [['tone' => 'warn', 'text' => 'Today\'s ' . $limit . ' questions are used up. The limit is in the Business settings ("Questions a day").']],
                    'sections' => self::start()];
            }
            Bi::set('ask_day', ['day' => $view['today'], 'n' => $count + 1]);
            $found = self::work($q, $view);
            if (!empty($found['failed'])) {
                return $out + ['notices' => [['tone' => 'warn', 'text' => 'The AI did not answer just now. Ask again in a minute.']], 'sections' => self::start()];
            }
            $found['at'] = time();
            $found['q'] = $q;
            $kept = [$id => $found] + $kept;
            Bi::set('ask_kept', array_slice($kept, 0, self::KEPT, true));
        }

        return $out + self::show($found, $view);
    }

    /** The two AI calls: which report, then the sentences. */
    private static function work(string $q, array $view): array
    {
        $reports = [];
        foreach (self::CATALOG as $key => $def) {
            $reports[] = ['key' => $key, 'about' => $def[0]] + ($def[1] ? ['params' => $def[1]] : []);
        }
        try {
            $picked = BiAi::call('pick', ['language' => 'English', 'question' => $q, 'reports' => $reports], self::TIMEOUT);
        } catch (\Throwable $e) {
            ModuleLogger::warning('Bi.ask', 'pick: ' . $e->getMessage(), null);

            return ['failed' => true];
        }
        $key = (string) ($picked['report'] ?? '');
        if (!isset(self::CATALOG[$key])) {
            return ['report' => '', 'params' => [], 'lines' => [], 'model' => (string) ($picked['model'] ?? '')];
        }
        $params = [];
        foreach ((array) ($picked['params'] ?? []) as $name => $value) {
            if (isset(self::CATALOG[$key][1][$name]) && in_array($value, self::CATALOG[$key][1][$name], true)) {
                $params[$name] = $value;
            }
        }
        $found = ['report' => $key, 'params' => $params, 'lines' => [], 'model' => (string) ($picked['model'] ?? '')];

        $body = self::body($key, $params, $view);
        $facts = self::facts($body);
        if (!$facts) {
            return $found;
        }
        $mask = BiAi::masking(self::clientIds($body));
        $sent = [];
        foreach ($facts as $fact) {
            $sent[] = mb_substr($mask['hide']($fact), 0, 300);
        }
        try {
            $answer = BiAi::call('answer', ['language' => 'English', 'question' => mb_substr($mask['hide']($q), 0, 300), 'facts' => $sent], self::TIMEOUT);
        } catch (\Throwable $e) {
            // The report is still the answer: it is shown without sentences.
            ModuleLogger::warning('Bi.ask', 'answer: ' . $e->getMessage(), null);

            return $found;
        }
        $known = array_merge($sent, [$q]);
        foreach ((array) ($answer['lines'] ?? []) as $line) {
            $line = trim((string) $line);
            if ($line !== '' && !BiAi::unknownNumbers($line, $known)) {
                $found['lines'][] = mb_substr($mask['show']($line), 0, 400);
            }
        }
        $found['lines'] = array_slice($found['lines'], 0, 4);
        $found['model'] = (string) ($answer['model'] ?? $found['model']);

        return $found;
    }

    /** The chosen report as this page draws it: `title`, `tiles`, `sections`, `notices`. */
    private static function body(string $key, array $params, array $view): array
    {
        if (strpos($key, 'list_') === 0) {
            $scope = substr($key, 5);
            $list = BiFindings::listFor(['scope' => $scope, 'currency' => $view['currency'], 'per_page' => 15]);
            $s = $list['summary'];
            $tiles = [
                BiReports::tile('open', 'Open', ['d' => number_format((int) $s['open']), 'v' => (int) $s['open']]),
                BiReports::tile('monthly', 'A month', $s['monthly']),
                BiReports::tile('once', 'One time', $s['once']),
            ];
            foreach ($list['groups'] as $g) {
                $tiles[] = BiReports::tile('g_' . $g['key'], $g['title'], ['d' => number_format((int) $g['open']) . ' open', 'v' => (int) $g['open']]);
            }
            $rows = [];
            foreach ($list['items'] as $item) {
                $rows[] = ['what' => $item['title'], 'client' => $item['client'] ?: '', 'subject' => $item['subject'],
                    'amount' => ['d' => $item['amount']['d'] . ($item['amount']['per'] === 'month' ? ' a month' : ''), 'v' => $item['amount']['v']],
                    'next' => $item['next']];
            }
            $title = $scope === 'clients' ? 'Clients to act on' : 'Money to act on';

            return ['title' => $title, 'notices' => [], 'tiles' => $tiles, 'sections' => [BiReports::table('list', 'The ' . count($rows) . ' biggest, open',
                [['what', 'What', 'text'], ['client', 'Client', 'text'], ['subject', 'About', 'text'], ['amount', 'Amount', 'money'], ['next', 'Next step', 'text']], $rows,
                ['empty' => 'Nothing is open.', 'note' => 'Open the tab "' . $title . '" to work through the list.'])]];
        }
        $run = BiReports::run($key, ['view' => $view['mode'], 'currency' => $view['currency'], 'period' => $view['period'], 'params' => $params]);
        $report = (array) ($run['report'] ?? []);
        foreach ($report['sections'] ?? [] as $i => $section) {
            // The answer shows a table's first page; the report's own tab pages through all of it.
            if (isset($section['page'])) {
                unset($report['sections'][$i]['page'], $report['sections'][$i]['per_page'], $report['sections'][$i]['total']);
            }
        }

        return $report + ['title' => '', 'notices' => [], 'tiles' => [], 'sections' => []];
    }

    /** What the page shows for an answer. */
    private static function show(array $found, array $view): array
    {
        if ($found['report'] === '') {
            return ['notices' => [['tone' => 'info', 'text' => 'No report answers this question. Ask about money, clients, renewals, prices, costs or support.']],
                'sections' => self::start()];
        }
        $body = self::body($found['report'], (array) $found['params'], $view);
        $from = 'Taken from "' . $body['title'] . '". The figures below are that report, as it is now.';
        $sections = [];
        if ($found['lines']) {
            $sections[] = BiReports::text('answer', (string) $found['q'], $found['lines'],
                ['by' => 'Written by AI' . ($found['model'] !== '' ? ' (' . $found['model'] . ')' : '') . ' from the figures below. Every figure comes from your WHMCS.']);
        } else {
            $sections[] = BiReports::text('answer', (string) $found['q'], ['The AI wrote no usable sentence for this, so here is the report that answers it.']);
        }
        // The answer is read first: a renderer that knows "lead" draws it above the tiles, an older one below them.
        $sections[0]['lead'] = true;

        return [
            'notices' => array_merge([['tone' => 'info', 'text' => $from]], (array) $body['notices']),
            'tiles' => $body['tiles'],
            'sections' => array_merge($sections, $body['sections']),
        ];
    }

    /** The page before a question: what to ask, and what was asked. */
    private static function start(): array
    {
        $sections = [BiReports::text('examples', 'Ask in your own words', array_merge(self::EXAMPLES, [
            'Sahdev picks the report that answers your question and shows it with a short answer on top. It answers from your figures only.',
        ]))];
        $asked = [];
        foreach ((array) Bi::get('ask_kept', []) as $kept) {
            if (!empty($kept['q'])) {
                $asked[] = (string) $kept['q'];
            }
        }
        if ($asked) {
            $sections[] = BiReports::text('asked', 'Asked lately', $asked);
        }

        return $sections;
    }

    /**
     * A report's figures as short plain facts for the AI: tiles, the first rows of each table, the last points of
     * each chart.
     *
     * @return string[] at most 60
     */
    public static function facts(array $report): array
    {
        $cell = function ($c): string {
            if (is_array($c)) {
                $links = [];
                foreach ((array) ($c['links'] ?? []) as $l) {
                    $links[] = (string) ($l['d'] ?? '');
                }

                return trim((string) ($c['d'] ?? '') . ' ' . implode(' ', $links));
            }

            return (string) $c;
        };
        $out = [];
        foreach ((array) ($report['tiles'] ?? []) as $t) {
            if (($t['state'] ?? '') === 'collecting') {
                continue;
            }
            $out[] = $t['label'] . ': ' . $cell($t['value']) . (isset($t['delta']['d']) ? ' (' . $t['delta']['d'] . ' ' . ($t['delta']['label'] ?? '') . ')' : '')
                . (!empty($t['sub']) ? '. ' . $t['sub'] : '');
        }
        foreach ((array) ($report['sections'] ?? []) as $s) {
            $title = (string) ($s['title'] ?? '');
            if (($s['kind'] ?? '') === 'table') {
                $rows = (array) ($s['rows'] ?? []);
                $all = (int) ($s['total'] ?? count($rows));
                foreach (array_slice($rows, 0, 12) as $row) {
                    $parts = [];
                    foreach ((array) ($s['columns'] ?? []) as $col) {
                        $value = $cell($row[$col['key']] ?? '');
                        if ($value !== '') {
                            $parts[] = $col['label'] . ' ' . $value;
                        }
                    }
                    $out[] = $title . ': ' . implode('; ', $parts);
                }
                if ($all > 12) {
                    $out[] = $title . ': ' . number_format($all) . ' rows in all, the first 12 are listed.';
                }
            } elseif (($s['kind'] ?? '') === 'chart') {
                $chart = (array) ($s['chart'] ?? []);
                $unit = (array) ($chart['unit'] ?? []);
                $num = function ($v) use ($unit): string {
                    return ($unit['prefix'] ?? '') . number_format((float) $v, (int) ($unit['decimals'] ?? 0)) . ($unit['suffix'] ?? '');
                };
                foreach ((array) ($chart['steps'] ?? []) as $step) {
                    $out[] = $title . ': ' . $step['label'] . ' ' . $num($step['value']);
                }
                $x = (array) ($chart['x'] ?? []);
                foreach ((array) ($chart['series'] ?? []) as $series) {
                    $points = [];
                    foreach (array_slice((array) ($series['values'] ?? []), -6, 6, true) as $i => $v) {
                        if ($v !== null) {
                            $points[] = ($x[$i] ?? '') . ' ' . $num($v);
                        }
                    }
                    if ($points) {
                        $out[] = $title . ', ' . ($series['name'] ?? '') . ': ' . implode('; ', $points);
                    }
                }
            } elseif (($s['kind'] ?? '') === 'text' && ($s['key'] ?? '') !== 'how') {
                foreach (array_slice((array) ($s['lines'] ?? []), 0, 4) as $line) {
                    $out[] = $title . ': ' . $line;
                }
            }
        }

        return array_slice(array_values(array_filter($out, function ($f) { return trim((string) $f) !== ''; })), 0, 60);
    }

    /** Clients a report links to, so their names can leave as tokens. */
    private static function clientIds(array $report): array
    {
        preg_match_all('/userid=(\d+)/', (string) json_encode($report), $m);

        return array_values(array_unique(array_map('intval', $m[1])));
    }

    /**
     * Copilot's read-only question (6.10.30): one report's figures as plain facts, for an admin who may see
     * Business reports. No AI call is made here.
     */
    public static function forCopilot(array $params): array
    {
        $key = (string) ($params['report'] ?? '');
        if (!isset(self::CATALOG[$key])) {
            return ['success' => false, 'message' => 'Unknown report. Use one of: ' . implode(', ', array_keys(self::CATALOG)) . '.'];
        }
        if (!Bi::unlocked() && !in_array($key, ['overview', 'mrr_change', 'income_change', 'unpaid', 'lost_clients'], true)) {
            return ['success' => false, 'message' => 'This report needs the "Business reports" add-on (Sahdev Cloud portal > Add-ons).'];
        }
        $picked = [];
        foreach (self::CATALOG[$key][1] as $name => $allowed) {
            if (isset($params[$name]) && in_array((string) $params[$name], $allowed, true)) {
                $picked[$name] = (string) $params[$name];
            }
        }
        Bi::ensureSchema();
        $view = Bi::view(['currency' => (int) ($params['currency_id'] ?? 0), 'period' => (int) ($params['days'] ?? 30)]);
        $body = self::body($key, $picked, $view);
        $currency = Bi::currencies()[$view['currency']]['code'] ?? '';

        return ['success' => true, 'data' => [
            'resource' => 'business_report', 'report' => $key, 'title' => $body['title'], 'currency' => $currency, 'days' => $view['period'],
            'as_of' => (string) BiSnapshot::state()['last'],
            'instruction' => 'Answer from these facts only and quote figures as written. Amounts are in ' . $currency . ' at each day\'s exchange rate. For more, the admin opens Workspace > Business.',
            'notices' => array_map(function ($n) { return (string) ($n['text'] ?? ''); }, (array) $body['notices']),
            'facts' => self::facts($body),
            'total' => count($body['tiles']) + count($body['sections']),
        ]];
    }
}
