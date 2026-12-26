<?php

namespace SahdevCloud\Lib;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

require_once __DIR__ . '/Abis.php';
require_once __DIR__ . '/AbisCopy.php';
require_once __DIR__ . '/AbisFacts.php';

/**
 * ABIS what-ifs: "what would happen if..." worked out from the warehouse. Plain arithmetic on the copy, shown
 * with the figures it started from; no AI, and nothing is changed anywhere.
 *
 *  price  a price rise on one product or all, with a share of those clients leaving
 *  churn  fewer services ending each month, over the next 12 months
 *  staff  more tickets, and the staff hours they need
 */
final class AbisSim
{
    public static function products(): array
    {
        $out = [];
        try {
            foreach (AbisFacts::rows('SELECT p.`id` AS id, p.`name` AS name, COUNT(*) AS n FROM ' . Abis::t('services') . ' s JOIN ' . Abis::t('products') . " p ON p.`id` = s.`packageid` WHERE s.`domainstatus` = 'Active' GROUP BY p.`id`, p.`name` ORDER BY n DESC LIMIT 100") as $r) {
                $out[] = ['id' => (int) $r->id, 'name' => (string) $r->name, 'active' => (int) $r->n];
            }
        } catch (\Throwable $e) {
            // No products in the warehouse: "all products" still works.
        }

        return $out;
    }

    public static function run(string $what, array $in): array
    {
        $pct = function (string $key, float $default, float $max) use ($in): float {
            return max(0.0, min($max, isset($in[$key]) && is_numeric($in[$key]) ? (float) $in[$key] : $default));
        };
        switch ($what) {
            case 'price':
                return self::price((int) ($in['product'] ?? 0), $pct('rise', 10, 500), $pct('leave', 5, 100));
            case 'churn':
                return self::churn($pct('less', 20, 100));
            case 'staff':
                return self::staff($pct('growth', 25, 1000), max(1.0, $pct('minutes', 10, 240)));
        }

        return ['status' => 'error', 'code' => 'bad_request', 'message' => 'Unknown what-if.'];
    }

    /** Active recurring services (of one product, or all): how many, and what they bring a month in the main currency. */
    private static function recurring(int $product): array
    {
        $row = AbisFacts::rows('SELECT COUNT(*) AS n, SUM((' . AbisFacts::monthly('s.`amount`', 's.`billingcycle`') . ') / CASE WHEN cur.`rate` > 0 THEN cur.`rate` ELSE 1 END) AS v FROM ' . Abis::t('services') . ' s JOIN ' . Abis::t('clients') . ' cl ON cl.`id` = s.`userid` JOIN '
            . Abis::t('currencies') . " cur ON cur.`id` = cl.`currency` WHERE s.`domainstatus` = 'Active' AND s.`billingcycle` IN ('" . implode("', '", array_keys(AbisFacts::CYCLES)) . "')" . ($product > 0 ? ' AND s.`packageid` = ?' : ''), $product > 0 ? [$product] : [])[0];

        return [(int) $row->n, (float) $row->v];
    }

    private static function tile(string $label, string $value, string $sub = ''): array
    {
        return ['label' => $label, 'value' => $value, 'sub' => $sub];
    }

    private static function price(int $product, float $rise, float $leave): array
    {
        list($count, $now) = self::recurring($product);
        if ($count === 0) {
            return ['status' => 'success', 'tiles' => [], 'lines' => ['No active recurring services to raise the price of.'], 'blocks' => []];
        }
        $after = $now * (1 - $leave / 100) * (1 + $rise / 100);
        $even = 100 * (1 - 1 / (1 + $rise / 100));
        $diff = $after - $now;

        return ['status' => 'success', 'tiles' => [
            self::tile('Services affected', number_format($count), 'Active, with a recurring price'),
            self::tile('A month now', AbisFacts::money($now)),
            self::tile('A month after', AbisFacts::money($after), number_format($count * (1 - $leave / 100)) . ' services stay'),
            self::tile('Difference a year', ($diff >= 0 ? '+' : '-') . AbisFacts::money(abs($diff) * 12)),
        ], 'lines' => [
            'A ' . self::n($rise) . '% rise with ' . self::n($leave) . '% of these services leaving ' . ($diff >= 0 ? 'brings ' : 'loses ') . AbisFacts::money(abs($diff)) . ' a month.',
            'The rise pays for itself as long as fewer than ' . self::n($even) . '% leave because of it.',
            'Each service is counted at its own current price, spread over its billing cycle. A client on a yearly cycle pays the new price at the next renewal, not at once.',
        ], 'blocks' => []];
    }

    private static function churn(float $less): array
    {
        $t = Abis::t('services');
        $from = date('Y-m-d', time() - 90 * 86400);
        list($active, $mrr) = self::recurring(0);
        $ended = (int) AbisFacts::rows('SELECT COUNT(*) AS n FROM ' . $t . " WHERE `termination_date` >= ? AND `domainstatus` IN ('Cancelled', 'Terminated')", [$from])[0]->n;
        $started = (int) AbisFacts::rows('SELECT COUNT(*) AS n FROM ' . $t . ' WHERE `regdate` >= ?', [$from])[0]->n;
        if ($active === 0) {
            return ['status' => 'success', 'tiles' => [], 'lines' => ['No active recurring services to work from.'], 'blocks' => []];
        }
        $rate = $ended / 3 / $active;         // share of active services that end in a month
        $new = $started / 3;                  // services that start in a month
        $each = $mrr / $active;
        $rows = [];
        $a = $b = (float) $active;
        for ($m = 1; $m <= 12; $m++) {
            $a = $a * (1 - $rate) + $new;
            $b = $b * (1 - $rate * (1 - $less / 100)) + $new;
            $rows[] = [date('Y-m', strtotime('+' . $m . ' months')), (int) round($a), (int) round($b), ['d' => AbisFacts::money(($b - $a) * $each), 'v' => round(($b - $a) * $each, 2)]];
        }

        return ['status' => 'success', 'tiles' => [
            self::tile('Services ending a month', self::n($ended / 3), self::n(100 * $rate) . '% of ' . number_format($active) . ' active, last 90 days'),
            self::tile('Services starting a month', self::n($new), 'Last 90 days'),
            self::tile('Active in 12 months, as now', number_format((int) round($a))),
            self::tile('Active in 12 months, with ' . self::n($less) . '% fewer ending', number_format((int) round($b)), '+' . AbisFacts::money(($b - $a) * $each) . ' a month by then'),
        ], 'lines' => [
            'Assumes the same number of new services each month as in the last 90 days, and an average service worth ' . AbisFacts::money($each) . ' a month.',
        ], 'blocks' => [['key' => 'churn', 'title' => 'Active services, month by month', 'note' => '', 'cols' => [['label' => 'Month', 'num' => false], ['label' => 'As now', 'num' => true], ['label' => 'With fewer ending', 'num' => true], ['label' => 'Extra a month', 'num' => true]], 'rows' => $rows, 'bar' => 2]]];
    }

    private static function staff(float $growth, float $minutes): array
    {
        $from = date('Y-m-d', time() - 84 * 86400);
        $tickets = (int) AbisFacts::rows('SELECT COUNT(*) AS n FROM ' . Abis::t('tickets') . ' WHERE `date` >= ?', [$from])[0]->n;
        $replies = (int) AbisFacts::rows('SELECT COUNT(*) AS n FROM ' . Abis::t('replies') . " WHERE `date` >= ? AND `admin` <> ''", [$from])[0]->n;
        if ($tickets === 0) {
            return ['status' => 'success', 'tiles' => [], 'lines' => ['No tickets in the last 12 weeks to work from.'], 'blocks' => []];
        }
        $week = $tickets / 12;
        $per = $replies / $tickets;
        $hours = $replies / 12 * $minutes / 60;
        $after = $hours * (1 + $growth / 100);

        return ['status' => 'success', 'tiles' => [
            self::tile('Tickets a week now', self::n($week), 'Last 12 weeks'),
            self::tile('Staff replies per ticket', self::n($per)),
            self::tile('Staff hours a week now', self::n($hours), 'At ' . self::n($minutes) . ' minutes a reply'),
            self::tile('Staff hours a week after', self::n($after), self::n($week * (1 + $growth / 100)) . ' tickets a week'),
        ], 'lines' => [
            self::n($growth) . '% more tickets need about ' . self::n($after - $hours) . ' more staff hours a week, which is ' . self::n(($after - $hours) / 40) . ' of a full-time person.',
            'Counts replies written by staff. Replies sent by Sahdev Autopilot under a staff name are counted too.',
        ], 'blocks' => []];
    }

    private static function n(float $v): string
    {
        return rtrim(rtrim(number_format($v, 1), '0'), '.');
    }
}
