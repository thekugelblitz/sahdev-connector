<?php

namespace SahdevCloud\Lib;

use WHMCS\Database\Capsule;
use Carbon\Carbon;

/**
 * Class MetricsIntelligenceService
 *
 * Native MetricsCube-Style Business Intelligence & AI Pattern Engine for WHMCS.
 * Computes financial KPIs (MRR, ARR, LTV, Churn, Aging Debt), gateway health,
 * support velocity, infrastructure usage, and detects operational anomalies with
 * actionable 1-click Copilot recommendations.
 */
class MetricsIntelligenceService
{
    /**
     * Compute and return complete 360° metrics snapshot for dashboard rendering.
     */
    public static function getMetricsSnapshot(bool $forceRecalculate = false): array
    {
        SchemaManager::ensureMetricsTables();

        $today = Carbon::today()->toDateString();

        // Check if we have cached daily rollups
        $cachedCount = Capsule::table('tblsahdevcli_metrics_daily')
            ->where('metric_date', $today)
            ->count();

        if ($cachedCount === 0 || $forceRecalculate) {
            self::runDailyAggregation($today);
        }

        return [
            'financial'     => self::getFinancialMetrics(),
            'clients'       => self::getClientMetrics(),
            'gateways'      => self::getGatewayHealthMetrics(),
            'support'       => self::getSupportVelocityMetrics(),
            'anomalies'     => self::getActiveAnomalies(),
            'mrr_trend'     => self::getMrrTrendData(),
            'aging_debt'    => self::getAgingInvoicesBuckets(),
            'top_products'  => self::getTopProductsByRevenue(),
        ];
    }

    /**
     * Nightly / On-Demand aggregation that stores metrics in tblsahdevcli_metrics_daily.
     */
    public static function runDailyAggregation(?string $date = null): void
    {
        SchemaManager::ensureMetricsTables();
        SchemaManager::ensureSettingsColumns();

        $settings = null;
        try {
            $settings = Capsule::table('tblsahdevcli_settings')->first();
        } catch (\Throwable $e) {}

        // If invoked by automated daily cron without explicit date, honor metrics_cron_enabled
        if ($date === null && $settings && isset($settings->metrics_cron_enabled) && !$settings->metrics_cron_enabled) {
            return;
        }

        $targetDate = $date ?: Carbon::today()->toDateString();

        // 1. Calculate MRR
        $mrr = self::calculateMRR();
        self::saveMetric($targetDate, 'financial', 'mrr', $mrr);
        self::saveMetric($targetDate, 'financial', 'arr', $mrr * 12);

        // 2. Unpaid Aging Debt
        $unpaidTotal = (float) Capsule::table('tblinvoices')->where('status', 'Unpaid')->sum('total');
        self::saveMetric($targetDate, 'financial', 'unpaid_invoices_total', $unpaidTotal);

        // 3. Active Clients & Subscriptions
        $activeClients = (int) Capsule::table('tblclients')->where('status', 'Active')->count();
        self::saveMetric($targetDate, 'clients', 'active_clients', $activeClients);

        $activeServices = (int) Capsule::table('tblhosting')->where('domainstatus', 'Active')->count();
        self::saveMetric($targetDate, 'clients', 'active_services', $activeServices);

        // 4. ARPU & LTV
        $arpu = $activeClients > 0 ? round($mrr / $activeClients, 2) : 0;
        self::saveMetric($targetDate, 'clients', 'arpu', $arpu);

        $totalRevenueAllTime = (float) Capsule::table('tblinvoices')->where('status', 'Paid')->sum('total');
        $allClientsCount = (int) Capsule::table('tblclients')->count();
        $ltv = $allClientsCount > 0 ? round($totalRevenueAllTime / $allClientsCount, 2) : 0;
        self::saveMetric($targetDate, 'clients', 'ltv', $ltv);

        // 5. Gateway Success Rate (last 7 days)
        $gwStats = self::calculateGatewaySuccessRate(7);
        self::saveMetric($targetDate, 'gateways', 'success_rate', $gwStats['rate'], ['details' => $gwStats]);

        // 6. Support Ticket First Response Time
        $frtHours = self::calculateAverageFirstResponseHours(30);
        self::saveMetric($targetDate, 'support', 'avg_frt_hours', $frtHours);

        // 7. Run AI Anomaly & Pattern Detector
        self::detectAnomaliesAndPatterns();

        // 8. Enforce historical snapshot retention
        try {
            $retentionDays = max(30, (int) ($settings->metrics_retention_days ?? 365));
            $cutoff = Carbon::today()->subDays($retentionDays)->toDateString();
            Capsule::table('tblsahdevcli_metrics_daily')->where('metric_date', '<', $cutoff)->delete();
        } catch (\Throwable $e) {}
    }

    /**
     * Compute Monthly Recurring Revenue (MRR) from active hosting services.
     * A currency ID restricts the calculation to clients using that currency.
     */
    public static function calculateMRR(?int $currencyId = null): float
    {
        // 6.10.24: the Business reports numbers when they exist: hosting, addons and domains, and several
        // currencies turned into the main one at the day's rates instead of added as if they were one.
        try {
            require_once __DIR__ . '/BiRevenue.php';
            $saved = BiRevenue::mrrNow($currencyId);
            if ($saved !== null) {
                return $saved;
            }
        } catch (\Throwable $e) {
            // No Business reports tables yet: the older sum below.
        }
        try {
            $query = Capsule::table('tblhosting')->where('domainstatus', 'Active');
            if ($currencyId !== null) {
                $query->join('tblclients', 'tblclients.id', '=', 'tblhosting.userid')
                    ->where('tblclients.currency', $currencyId);
            }
            $services = $query->get(['tblhosting.amount', 'tblhosting.billingcycle']);

            $mrr = 0.0;
            foreach ($services as $s) {
                $amt = (float) $s->amount;
                switch (strtolower(trim($s->billingcycle))) {
                    case 'monthly':
                        $mrr += $amt;
                        break;
                    case 'quarterly':
                        $mrr += ($amt / 3);
                        break;
                    case 'semi-annually':
                    case 'semiannually':
                        $mrr += ($amt / 6);
                        break;
                    case 'annually':
                        $mrr += ($amt / 12);
                        break;
                    case 'biennially':
                        $mrr += ($amt / 24);
                        break;
                    case 'triennially':
                        $mrr += ($amt / 36);
                        break;
                }
            }

            return round($mrr, 2);
        } catch (\Throwable $e) {
            if ($currencyId !== null) {
                throw $e;
            }
            return 0.0;
        }
    }

    /**
     * Financial KPI Summary.
     */
    public static function getFinancialMetrics(?int $currencyId = null): array
    {
        $mrr = self::calculateMRR($currencyId);
        $arr = $mrr * 12;

        $invoices = Capsule::table('tblinvoices');
        if ($currencyId !== null) {
            $invoices->join('tblclients', 'tblclients.id', '=', 'tblinvoices.userid')
                ->where('tblclients.currency', $currencyId);
        }
        $unpaidInvoices = (clone $invoices)->where('tblinvoices.status', 'Unpaid')->count();
        $unpaidAmount = (float) (clone $invoices)->where('tblinvoices.status', 'Unpaid')->sum('tblinvoices.total');

        $thisMonthPaid = (float) (clone $invoices)
            ->where('tblinvoices.status', 'Paid')
            ->where('datepaid', '>=', Carbon::now()->startOfMonth()->toDateTimeString())
            ->sum('tblinvoices.total');

        $lastMonthPaid = (float) (clone $invoices)
            ->where('tblinvoices.status', 'Paid')
            ->whereBetween('datepaid', [
                Carbon::now()->subMonth()->startOfMonth()->toDateTimeString(),
                Carbon::now()->subMonth()->endOfMonth()->toDateTimeString(),
            ])
            ->sum('tblinvoices.total');

        $growthPct = $lastMonthPaid > 0 ? round((($thisMonthPaid - $lastMonthPaid) / $lastMonthPaid) * 100, 1) : 0.0;

        $metrics = [
            'mrr'                => $mrr,
            'arr'                => $arr,
            'this_month_paid'    => $thisMonthPaid,
            'last_month_paid'    => $lastMonthPaid,
            'growth_percentage'  => $growthPct,
            'unpaid_count'       => $unpaidInvoices,
            'unpaid_amount'      => round($unpaidAmount, 2),
        ];
        if ($currencyId !== null) {
            $metrics['today_paid'] = (float) (clone $invoices)
                ->where('tblinvoices.status', 'Paid')
                ->where('datepaid', '>=', Carbon::today()->toDateTimeString())
                ->where('datepaid', '<', Carbon::today()->addDay()->toDateTimeString())
                ->sum('tblinvoices.total');
        }
        return $metrics;
    }

    /**
     * Client & Churn Metrics.
     */
    public static function getClientMetrics(): array
    {
        $activeClients = (int) Capsule::table('tblclients')->where('status', 'Active')->count();
        $totalClients = (int) Capsule::table('tblclients')->count();

        // New clients this month
        $newThisMonth = (int) Capsule::table('tblclients')
            ->where('datecreated', '>=', Carbon::now()->startOfMonth()->toDateString())
            ->count();

        // Cancellations / Suspensions this month
        $cancelledThisMonth = (int) Capsule::table('tblhosting')
            ->whereIn('domainstatus', ['Cancelled', 'Terminated'])
            ->where('updated_at', '>=', Carbon::now()->startOfMonth()->toDateTimeString())
            ->count();

        $activeServices = (int) Capsule::table('tblhosting')->where('domainstatus', 'Active')->count();

        $mrr = self::calculateMRR();
        $arpu = $activeClients > 0 ? round($mrr / $activeClients, 2) : 0;

        $totalPaid = (float) Capsule::table('tblinvoices')->where('status', 'Paid')->sum('total');
        $ltv = $totalClients > 0 ? round($totalPaid / $totalClients, 2) : 0;

        // Churn rate estimate
        $churnRate = ($activeServices + $cancelledThisMonth) > 0
            ? round(($cancelledThisMonth / ($activeServices + $cancelledThisMonth)) * 100, 2)
            : 0.0;

        return [
            'active_clients'       => $activeClients,
            'total_clients'        => $totalClients,
            'new_clients_month'    => $newThisMonth,
            'cancellations_month'  => $cancelledThisMonth,
            'churn_rate_pct'       => $churnRate,
            'arpu'                 => $arpu,
            'ltv'                  => $ltv,
        ];
    }

    /**
     * Aging Unpaid Invoices Buckets (1-30, 31-60, 61-90, 90+ days overdue).
     */
    public static function getAgingInvoicesBuckets(): array
    {
        $now = Carbon::today();

        $b1_30 = 0.0;
        $b31_60 = 0.0;
        $b61_90 = 0.0;
        $b90_plus = 0.0;

        $unpaids = Capsule::table('tblinvoices')
            ->where('status', 'Unpaid')
            ->get(['duedate', 'total']);

        foreach ($unpaids as $inv) {
            $due = Carbon::parse($inv->duedate);
            $total = (float) $inv->total;

            if ($due->gte($now)) {
                $b1_30 += $total; // not yet overdue or within current cycle
            } else {
                $daysOverdue = $now->diffInDays($due);
                if ($daysOverdue <= 30) {
                    $b1_30 += $total;
                } elseif ($daysOverdue <= 60) {
                    $b31_60 += $total;
                } elseif ($daysOverdue <= 90) {
                    $b61_90 += $total;
                } else {
                    $b90_plus += $total;
                }
            }
        }

        return [
            '1_to_30_days'  => round($b1_30, 2),
            '31_to_60_days' => round($b31_60, 2),
            '61_to_90_days' => round($b61_90, 2),
            '90_plus_days'  => round($b90_plus, 2),
            'total_aging'   => round($b1_30 + $b31_60 + $b61_90 + $b90_plus, 2),
        ];
    }

    /**
     * Gateway Health & Success Rate Analysis.
     */
    public static function getGatewayHealthMetrics(): array
    {
        $stats = self::calculateGatewaySuccessRate(30);

        $breakdown = [];
        try {
            foreach (self::gatewayTally(Carbon::now()->subDays(30)->toDateTimeString()) as $name => $gw) {
                $total = (int) $gw['total'];
                $succ = (int) $gw['successes'];
                $rate = $total > 0 ? round(($succ / $total) * 100, 1) : 0;
                $breakdown[$name] = [
                    'total'        => $total,
                    'successes'    => $succ,
                    'failures'     => $total - $succ,
                    'success_rate' => $rate,
                ];
            }
        } catch (\Throwable $e) {}

        return [
            'overall_rate' => $stats['rate'],
            'total_trans'  => $stats['total'],
            'failed_trans' => $stats['failures'],
            'gateways'     => $breakdown,
        ];
    }

    /**
     * Support Ticket Velocity & First Response Times.
     */
    public static function getSupportVelocityMetrics(): array
    {
        $openTickets = (int) Capsule::table('tbltickets')->whereIn('status', ['Open', 'Customer-Reply', 'In Progress'])->count();
        $avgFrt = self::calculateAverageFirstResponseHours(30);

        $deptBreakdown = [];
        try {
            $depts = Capsule::table('tbltickets')
                ->join('tblticketdepartments', 'tbltickets.did', '=', 'tblticketdepartments.id')
                ->whereIn('tbltickets.status', ['Open', 'Customer-Reply', 'In Progress'])
                ->groupBy('tblticketdepartments.name')
                ->selectRaw('tblticketdepartments.name, COUNT(*) as count')
                ->get();

            foreach ($depts as $d) {
                $deptBreakdown[$d->name] = (int) $d->count;
            }
        } catch (\Throwable $e) {}

        return [
            'open_tickets'        => $openTickets,
            'avg_frt_hours'       => $avgFrt,
            'department_backlog'  => $deptBreakdown,
        ];
    }

    /**
     * Top Hosting Products by Recurring Revenue.
     */
    public static function getTopProductsByRevenue(): array
    {
        try {
            return Capsule::table('tblhosting')
                ->join('tblproducts', 'tblhosting.packageid', '=', 'tblproducts.id')
                ->where('tblhosting.domainstatus', 'Active')
                ->groupBy('tblproducts.id', 'tblproducts.name')
                ->selectRaw('tblproducts.name, COUNT(tblhosting.id) as accounts, SUM(tblhosting.amount) as revenue')
                ->orderBy('revenue', 'desc')
                ->limit(6)
                ->get()
                ->toArray();
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * Historical MRR trend for Chart.js rendering (past 6 months).
     */
    public static function getMrrTrendData(): array
    {
        $labels = [];
        $values = [];

        for ($i = 5; $i >= 0; $i--) {
            $m = Carbon::now()->subMonths($i);
            $labels[] = $m->format('M Y');

            // Check if stored in daily rollups
            $saved = Capsule::table('tblsahdevcli_metrics_daily')
                ->where('metric_category', 'financial')
                ->where('metric_key', 'mrr')
                ->whereYear('metric_date', $m->year)
                ->whereMonth('metric_date', $m->month)
                ->orderBy('metric_date', 'desc')
                ->value('metric_value');

            $values[] = $saved !== null ? (float) $saved : self::calculateMRR();
        }

        return [
            'labels' => $labels,
            'values' => $values,
        ];
    }

    /**
     * AI Pattern & Anomaly Engine: Scans logs and metrics for bottlenecks, payment failures, and churn surges.
     */
    public static function detectAnomaliesAndPatterns(): array
    {
        SchemaManager::ensureMetricsTables();
        $inputs = self::anomalyInputs();

        // The anomaly rules run on Sahdev Cloud; only these aggregates are sent.
        try {
            $cloud = Cloud\CloudProvider::required((array) Capsule::table('tblsahdevcli_settings')->first());
            $detected = (array) ($cloud->anomalies($inputs)['anomalies'] ?? []);
            if ($inputs['gateways'] !== null) {
                try {
                    self::closeGatewayWarnings($detected);
                } catch (\Throwable $e) {
                    // The warnings table could not be written: the old warning stays until the next check.
                }
            }
        } catch (\Throwable $e) {
            ModuleLogger::warning('Metrics.anomalies', 'Sahdev Cloud anomaly check failed: ' . $e->getMessage(), null);
            $detected = [];
        }

        // Persist new anomalies without duplicates
        foreach ($detected as $item) {
            $exists = Capsule::table('tblsahdevcli_metrics_anomalies')
                ->where('title', $item['title'])
                ->where('status', 'active')
                ->exists();

            if (!$exists) {
                Capsule::table('tblsahdevcli_metrics_anomalies')->insert([
                    'detected_at'              => Carbon::now(),
                    'category'                 => $item['category'],
                    'severity'                 => $item['severity'],
                    'title'                    => $item['title'],
                    'description'              => $item['description'],
                    'suggested_action_key'     => $item['suggested_action_key'],
                    'suggested_action_payload' => $item['suggested_action_payload'],
                    'status'                   => 'active',
                    'created_at'               => Carbon::now(),
                    'updated_at'               => Carbon::now(),
                ]);
            }
        }

        return $detected;
    }

    /** Aggregates the anomaly rules read. A source that cannot be read is null and its rule is skipped. */
    private static function anomalyInputs(): array
    {
        $gateways = null;
        try {
            $gateways = [];
            foreach (self::gatewayTally(Carbon::now()->subHours(48)->toDateTimeString()) as $name => $gw) {
                $gateways[] = ['gateway' => (string) $name, 'total' => (int) $gw['total'], 'successes' => (int) $gw['successes']];
            }
        } catch (\Throwable $e) {
            $gateways = null;
        }

        $aging = self::getAgingInvoicesBuckets();

        $suspensions = null;
        try {
            $suspensions = Capsule::table('tblhosting')
                ->where('domainstatus', 'Suspended')
                ->where('updated_at', '>=', Carbon::now()->subHours(72)->toDateTimeString())
                ->count();
        } catch (\Throwable $e) {
            $suspensions = null;
        }

        return [
            'gateways' => $gateways,
            'aging' => ['61_to_90_days' => (float) $aging['61_to_90_days'], '90_plus_days' => (float) $aging['90_plus_days']],
            'frt_hours' => (float) self::calculateAverageFirstResponseHours(7),
            'suspensions_72h' => $suspensions === null ? null : (int) $suspensions,
        ];
    }

    public static function getActiveAnomalies(int $limit = 10): array
    {
        return Capsule::table('tblsahdevcli_metrics_anomalies')
            ->where('status', 'active')
            ->orderByRaw("FIELD(severity, 'critical', 'warning', 'info')")
            ->orderBy('id', 'desc')
            ->limit($limit)
            ->get()
            ->toArray();
    }

    /**
     * What one gateway log line says, from the result text its gateway module wrote: 'worked', 'failed', or ''
     * for a notice (a saved card, a subscription event) that is no payment attempt. Gateways word a payment
     * differently ("Success", "Successful", "Subscription Payment: Credited"); counting only the exact word
     * "Success" made every other gateway look 100% failed.
     */
    public static function gatewayResultKind(string $result): string
    {
        $r = strtolower($result);
        if (strpos($r, 'storage') !== false) {
            return '';
        }
        if (preg_match('/unsuccess|declin|fail|error|invalid|denied|reject|refus/', $r)) {
            return 'failed';
        }

        return preg_match('/success|credited|captured|approved|\bpaid\b/', $r) ? 'worked' : '';
    }

    /**
     * Payment attempts and how many worked, per gateway, from rows of (gateway, result, n). Notices are left out.
     *
     * @return array<string, array{total:int, successes:int}>
     */
    public static function gatewayTallyFrom($rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            $row = (array) $row;
            $kind = self::gatewayResultKind((string) ($row['result'] ?? ''));
            if ($kind === '') {
                continue;
            }
            $name = (string) ($row['gateway'] ?? '');
            if (!isset($out[$name])) {
                $out[$name] = ['total' => 0, 'successes' => 0];
            }
            $out[$name]['total'] += (int) ($row['n'] ?? 0);
            $out[$name]['successes'] += $kind === 'worked' ? (int) ($row['n'] ?? 0) : 0;
        }

        return $out;
    }

    private static function gatewayTally(string $since): array
    {
        return self::gatewayTallyFrom(Capsule::table('tblgatewaylog')
            ->where('date', '>=', $since)
            ->groupBy('gateway', 'result')
            ->selectRaw('gateway, result, COUNT(*) as n')
            ->get());
    }

    /** A gateway warning that the latest check no longer finds is closed, so it leaves the page. */
    public static function closeGatewayWarnings(array $detected): void
    {
        $still = [];
        foreach ($detected as $item) {
            if (($item['category'] ?? '') === 'gateways') {
                $still[] = (string) ($item['title'] ?? '');
            }
        }
        $query = Capsule::table('tblsahdevcli_metrics_anomalies')->where('category', 'gateways')->where('status', 'active');
        if ($still) {
            $query->whereNotIn('title', $still);
        }
        $query->update(['status' => 'resolved', 'resolved_at' => Carbon::now(), 'updated_at' => Carbon::now()]);
    }

    private static function calculateGatewaySuccessRate(int $days = 30): array
    {
        try {
            $tally = self::gatewayTally(Carbon::now()->subDays($days)->toDateTimeString());
            $total = (int) array_sum(array_column($tally, 'total'));
            $success = (int) array_sum(array_column($tally, 'successes'));

            $rate = $total > 0 ? round(($success / $total) * 100, 1) : 100.0;

            return [
                'total'     => $total,
                'success'   => $success,
                'failures'  => $total - $success,
                'rate'      => $rate,
            ];
        } catch (\Throwable $e) {
            return ['total' => 0, 'success' => 0, 'failures' => 0, 'rate' => 100.0];
        }
    }

    private static function calculateAverageFirstResponseHours(int $days = 30): float
    {
        try {
            $tickets = Capsule::table('tbltickets')
                ->where('date', '>=', Carbon::now()->subDays($days)->toDateTimeString())
                ->limit(50)
                ->get(['id', 'date']);

            if ($tickets->isEmpty()) return 1.5;

            $totalHours = 0.0;
            $count = 0;

            foreach ($tickets as $t) {
                $firstReply = Capsule::table('tblticketreplies')
                    ->where('tid', $t->id)
                    ->where('admin', '!=', '')
                    ->orderBy('id', 'asc')
                    ->value('date');

                if ($firstReply) {
                    $created = Carbon::parse($t->date);
                    $replied = Carbon::parse($firstReply);
                    $diff = $replied->diffInMinutes($created) / 60;
                    $totalHours += $diff;
                    $count++;
                }
            }

            return $count > 0 ? round($totalHours / $count, 1) : 1.5;
        } catch (\Throwable $e) {
            return 1.5;
        }
    }

    private static function saveMetric(string $date, string $category, string $key, float $val, array $meta = []): void
    {
        try {
            Capsule::table('tblsahdevcli_metrics_daily')->updateOrInsert(
                [
                    'metric_date'     => $date,
                    'metric_category' => $category,
                    'metric_key'      => $key,
                ],
                [
                    'metric_value'    => $val,
                    'metadata_json'   => !empty($meta) ? json_encode($meta) : null,
                    'updated_at'      => Carbon::now(),
                ]
            );
        } catch (\Throwable $e) {}
    }
}
