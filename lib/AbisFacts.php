<?php

namespace SahdevCloud\Lib;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

use WHMCS\Database\Capsule;

require_once __DIR__ . '/Abis.php';
require_once __DIR__ . '/AbisCopy.php';

/**
 * ABIS shelf 2: the dashboards. Every figure is worked out by a query on the warehouse, never by AI, and is
 * kept for 15 minutes. Money is shown in the main currency of this WHMCS: a payment at the rate saved with it,
 * anything else at today's rate of the client's currency.
 *
 * A dashboard is a "block": {key, title, note, cols:[{label,num}], rows:[[...]], bar: column index or null}.
 */
final class AbisFacts
{
    const KEEP = 900;
    /** Months in a WHMCS billing cycle; a cycle not listed here is not recurring. */
    const CYCLES = ['Monthly' => 1, 'Quarterly' => 3, 'Semi-Annually' => 6, 'Annually' => 12, 'Biennially' => 24, 'Triennially' => 36];

    public static function dashboards(): array
    {
        return Abis::cached('dash', self::KEEP, function () {
            $blocks = [];
            foreach (['ticketsByMonth', 'ticketsByDepartment', 'ticketsByHour', 'moneyByMonth', 'servicesByMonth', 'servicesByProduct', 'unpaidByAge', 'clientsByCountry', 'clientsByTickets', 'topics', 'moods'] as $make) {
                try {
                    $block = self::$make();
                    if ($block !== null && $block['rows']) {
                        $blocks[] = $block;
                    }
                } catch (\Throwable $e) {
                    ModuleLogger::warning('Abis.facts', $make . ': ' . $e->getMessage(), null);
                }
            }

            return ['tiles' => self::tiles(), 'blocks' => $blocks];
        });
    }

    public static function rows(string $sql, array $bind = []): array
    {
        return Capsule::connection()->select($sql, $bind);
    }

    public static function has(string $name): bool
    {
        return (bool) AbisCopy::columns($name);
    }

    /** SQL for "a recurring amount as one month's worth": 0 for a cycle that is not recurring. */
    public static function monthly(string $amount, string $cycle): string
    {
        $sql = 'CASE ' . $cycle;
        foreach (self::CYCLES as $name => $months) {
            $sql .= " WHEN '" . $name . "' THEN " . $amount . ' / ' . $months;
        }

        return $sql . ' ELSE 0 END';
    }

    public static function base(): array
    {
        try {
            $c = self::rows('SELECT `prefix`, `suffix` FROM ' . Abis::t('currencies') . ' ORDER BY `default` DESC, `id` LIMIT 1');

            return $c ? ['prefix' => (string) $c[0]->prefix, 'suffix' => (string) $c[0]->suffix] : ['prefix' => '', 'suffix' => ''];
        } catch (\Throwable $e) {
            return ['prefix' => '', 'suffix' => ''];
        }
    }

    public static function money($value): string
    {
        static $base = null;
        $base = $base ?? self::base();

        return $base['prefix'] . number_format((float) $value, 2) . ($base['suffix'] !== '' ? ' ' . trim($base['suffix']) : '');
    }

    private static function block(string $key, string $title, string $note, array $cols, array $rows, ?int $bar = null): array
    {
        return ['key' => $key, 'title' => $title, 'note' => $note, 'cols' => array_map(function ($c) {
            return is_array($c) ? ['label' => $c[0], 'num' => true] : ['label' => $c, 'num' => false];
        }, $cols), 'rows' => $rows, 'bar' => $bar];
    }

    /** Recurring revenue a month from active services, service add-ons and domains, in the main currency. */
    public static function mrr(): float
    {
        $cl = Abis::t('clients');
        $cur = Abis::t('currencies');
        $rate = 'CASE WHEN cur.`rate` > 0 THEN cur.`rate` ELSE 1 END';
        $total = 0.0;
        $parts = [
            'services' => [self::monthly('x.`amount`', 'x.`billingcycle`'), "x.`domainstatus` = 'Active'"],
            'service_addons' => [self::monthly('x.`recurring`', 'x.`billingcycle`'), "x.`status` = 'Active'"],
            'domains' => ['x.`recurringamount` / (CASE WHEN x.`registrationperiod` > 0 THEN x.`registrationperiod` ELSE 1 END * 12)', "x.`status` = 'Active'"],
        ];
        foreach ($parts as $name => $part) {
            if (!self::has($name)) {
                continue;
            }
            $row = self::rows('SELECT SUM((' . $part[0] . ') / ' . $rate . ') AS v FROM ' . Abis::t($name) . ' x JOIN ' . $cl . ' cl ON cl.`id` = x.`userid` JOIN ' . $cur . ' cur ON cur.`id` = cl.`currency` WHERE ' . $part[1]);
            $total += (float) ($row[0]->v ?? 0);
        }

        return round($total, 2);
    }

    private static function tiles(): array
    {
        $tiles = [];
        $one = function (string $sql, array $bind = []) {
            return self::rows($sql, $bind)[0]->v ?? 0;
        };
        $try = function (string $label, callable $value, string $sub = '') use (&$tiles) {
            try {
                $tiles[] = ['label' => $label, 'value' => (string) $value(), 'sub' => $sub];
            } catch (\Throwable $e) {
                // A table this WHMCS does not have: no tile.
            }
        };
        $try('Active clients', function () use ($one) { return number_format((int) $one('SELECT COUNT(*) AS v FROM ' . Abis::t('clients') . " WHERE `status` = 'Active'")); });
        $try('Active services', function () use ($one) { return number_format((int) $one('SELECT COUNT(*) AS v FROM ' . Abis::t('services') . " WHERE `domainstatus` = 'Active'")); });
        $try('Recurring revenue a month', function () { return self::money(self::mrr()); }, 'Services, add-ons and domains');
        $try('Money in, last 30 days', function () use ($one) {
            return self::money($one('SELECT SUM((`amountin` - `amountout`) / CASE WHEN `rate` > 0 THEN `rate` ELSE 1 END) AS v FROM ' . Abis::t('payments') . ' WHERE `date` >= ?', [date('Y-m-d', time() - 30 * 86400)]));
        });
        $try('Tickets in the warehouse', function () use ($one) { return number_format((int) $one('SELECT COUNT(*) AS v FROM ' . Abis::t('tickets'))); });
        if (Abis::get('cards_made')) {
            $try('Tickets read by AI', function () use ($one) { return number_format((int) $one('SELECT COUNT(*) AS v FROM ' . Abis::t('cards') . " WHERE `state` = 'done'")); });
        }

        return $tiles;
    }

    private static function ticketsByMonth(): array
    {
        $rows = self::rows('SELECT SUBSTR(`date`, 1, 7) AS m, COUNT(*) AS n FROM ' . Abis::t('tickets') . ' GROUP BY m ORDER BY m DESC LIMIT 36');

        return self::block('tickets_month', 'Tickets each month', '', ['Month', ['Tickets']], array_map(function ($r) { return [(string) $r->m, (int) $r->n]; }, array_reverse($rows)), 1);
    }

    private static function ticketsByDepartment(): array
    {
        $rows = self::rows('SELECT d.`name` AS name, COUNT(*) AS n FROM ' . Abis::t('tickets') . ' t LEFT JOIN ' . Abis::t('departments') . ' d ON d.`id` = t.`did` GROUP BY d.`name` ORDER BY n DESC LIMIT 12');

        return self::block('tickets_department', 'Tickets by department', '', ['Department', ['Tickets']], array_map(function ($r) { return [(string) ($r->name ?? 'Unknown'), (int) $r->n]; }, $rows), 1);
    }

    private static function ticketsByHour(): array
    {
        $rows = self::rows('SELECT SUBSTR(`date`, 12, 2) AS h, COUNT(*) AS n FROM ' . Abis::t('tickets') . ' GROUP BY h ORDER BY h');

        return self::block('tickets_hour', 'When tickets are opened', 'Hour of the day, in the time zone of this WHMCS.', ['Hour', ['Tickets']], array_map(function ($r) { return [(string) $r->h . ':00', (int) $r->n]; }, $rows), 1);
    }

    private static function moneyByMonth(): array
    {
        $rows = self::rows('SELECT SUBSTR(`date`, 1, 7) AS m, SUM((`amountin` - `amountout`) / CASE WHEN `rate` > 0 THEN `rate` ELSE 1 END) AS v, COUNT(*) AS n FROM ' . Abis::t('payments') . ' GROUP BY m ORDER BY m DESC LIMIT 36');

        return self::block('money_month', 'Money in each month', 'Payments less refunds, at the exchange rate saved with each payment.', ['Month', ['Money in'], ['Payments']],
            array_map(function ($r) { return [(string) $r->m, ['d' => self::money($r->v), 'v' => round((float) $r->v, 2)], (int) $r->n]; }, array_reverse($rows)), 1);
    }

    private static function servicesByMonth(): array
    {
        $t = Abis::t('services');
        $months = [];
        foreach (self::rows('SELECT SUBSTR(`regdate`, 1, 7) AS m, COUNT(*) AS n FROM ' . $t . ' WHERE `regdate` >= ? GROUP BY m', [date('Y-m-01', strtotime('-23 months'))]) as $r) {
            $months[(string) $r->m] = [(string) $r->m, (int) $r->n, 0];
        }
        foreach (self::rows('SELECT SUBSTR(`termination_date`, 1, 7) AS m, COUNT(*) AS n FROM ' . $t . " WHERE `termination_date` >= ? AND `domainstatus` IN ('Cancelled', 'Terminated') GROUP BY m", [date('Y-m-01', strtotime('-23 months'))]) as $r) {
            $months[(string) $r->m] = [(string) $r->m, $months[(string) $r->m][1] ?? 0, (int) $r->n];
        }
        ksort($months);

        return self::block('services_month', 'Services started and ended', 'Ended: cancelled or terminated, by its end date.', ['Month', ['Started'], ['Ended']], array_values($months), 1);
    }

    private static function servicesByProduct(): array
    {
        $rows = self::rows('SELECT p.`name` AS name, COUNT(*) AS n, SUM((' . self::monthly('s.`amount`', 's.`billingcycle`') . ') / CASE WHEN cur.`rate` > 0 THEN cur.`rate` ELSE 1 END) AS v FROM ' . Abis::t('services') . ' s JOIN ' . Abis::t('clients') . ' cl ON cl.`id` = s.`userid` JOIN '
            . Abis::t('currencies') . ' cur ON cur.`id` = cl.`currency` LEFT JOIN ' . Abis::t('products') . " p ON p.`id` = s.`packageid` WHERE s.`domainstatus` = 'Active' GROUP BY p.`name` ORDER BY v DESC LIMIT 15");

        return self::block('services_product', 'Active services by product', 'Worth a month: each recurring amount spread over its billing cycle.', ['Product', ['Active'], ['Worth a month']],
            array_map(function ($r) { return [(string) ($r->name ?? 'Unknown'), (int) $r->n, ['d' => self::money($r->v), 'v' => round((float) $r->v, 2)]]; }, $rows), 2);
    }

    private static function unpaidByAge(): array
    {
        $now = time();
        $d = function (int $days) use ($now) { return date('Y-m-d', $now - $days * 86400); };
        $v = '`total` / CASE WHEN cur.`rate` > 0 THEN cur.`rate` ELSE 1 END';
        $row = self::rows('SELECT SUM(CASE WHEN i.`duedate` >= ? THEN ' . $v . ' ELSE 0 END) AS a, SUM(CASE WHEN i.`duedate` < ? AND i.`duedate` >= ? THEN ' . $v . ' ELSE 0 END) AS b, SUM(CASE WHEN i.`duedate` < ? AND i.`duedate` >= ? THEN ' . $v . ' ELSE 0 END) AS c, SUM(CASE WHEN i.`duedate` < ? THEN ' . $v
            . ' ELSE 0 END) AS e, COUNT(*) AS n FROM ' . Abis::t('invoices') . ' i JOIN ' . Abis::t('clients') . ' cl ON cl.`id` = i.`userid` JOIN ' . Abis::t('currencies') . " cur ON cur.`id` = cl.`currency` WHERE i.`status` = 'Unpaid'", [$d(0), $d(0), $d(30), $d(30), $d(90), $d(90)])[0];
        if ((int) $row->n === 0) {
            return self::block('unpaid_age', 'Unpaid invoices by age', '', [], []);
        }
        $rows = [];
        foreach (['Not due yet' => $row->a, 'Up to 30 days late' => $row->b, '31 to 90 days late' => $row->c, 'More than 90 days late' => $row->e] as $label => $value) {
            $rows[] = [$label, ['d' => self::money($value), 'v' => round((float) $value, 2)]];
        }

        return self::block('unpaid_age', 'Unpaid invoices by age', 'Invoices inside the copied time range.', ['Age', ['Unpaid']], $rows, 1);
    }

    private static function clientsByCountry(): array
    {
        $rows = self::rows('SELECT `country` AS c, COUNT(*) AS n FROM ' . Abis::t('clients') . " WHERE `status` = 'Active' GROUP BY `country` ORDER BY n DESC LIMIT 12");

        return self::block('clients_country', 'Active clients by country', '', ['Country', ['Clients']], array_map(function ($r) { return [(string) $r->c, (int) $r->n]; }, $rows), 1);
    }

    private static function clientsByTickets(): array
    {
        $rows = self::rows('SELECT t.`userid` AS id, cl.`firstname` AS f, cl.`lastname` AS l, cl.`companyname` AS c, COUNT(*) AS n FROM ' . Abis::t('tickets') . ' t JOIN ' . Abis::t('clients') . ' cl ON cl.`id` = t.`userid` GROUP BY t.`userid`, cl.`firstname`, cl.`lastname`, cl.`companyname` ORDER BY n DESC LIMIT 10');

        return self::block('clients_tickets', 'Clients who open the most tickets', '', ['Client', ['Tickets']], array_map(function ($r) {
            return [['d' => trim((string) $r->c) !== '' ? (string) $r->c : trim($r->f . ' ' . $r->l), 'client' => (int) $r->id], (int) $r->n];
        }, $rows), 1);
    }

    private static function topics(): ?array
    {
        if (!Abis::get('cards_made')) {
            return null;
        }
        $rows = self::rows('SELECT `topic` AS t, COUNT(*) AS n, SUM(`solved`) AS s FROM ' . Abis::t('cards') . " WHERE `state` = 'done' AND `topic` <> '' GROUP BY `topic` ORDER BY n DESC LIMIT 15");

        return self::block('topics', 'What tickets are about', 'From the AI\'s note on each ticket it has read.', ['Topic', ['Tickets'], ['Solved']], array_map(function ($r) {
            return [(string) $r->t, (int) $r->n, round(100 * (int) $r->s / max(1, (int) $r->n)) . '%'];
        }, $rows), 1);
    }

    private static function moods(): ?array
    {
        if (!Abis::get('cards_made')) {
            return null;
        }
        $rows = self::rows('SELECT `mood` AS m, COUNT(*) AS n FROM ' . Abis::t('cards') . " WHERE `state` = 'done' AND `mood` <> '' GROUP BY `mood` ORDER BY n DESC");

        return self::block('moods', 'How clients sounded', 'From the AI\'s note on each ticket it has read.', ['Mood', ['Tickets']], array_map(function ($r) { return [ucfirst((string) $r->m), (int) $r->n]; }, $rows), 1);
    }
}
