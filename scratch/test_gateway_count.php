<?php
// Payment gateway counts (MetricsIntelligenceService): which gateway log lines are payment attempts, which of them
// worked, and that a gateway warning the latest check no longer finds is closed. No database: php test_gateway_count.php
namespace WHMCS\Database {
    class Capsule
    {
        public static $calls = [];
        public static function table($name)
        {
            self::$calls[] = ['table', $name];

            return new class {
                public function __call($method, $args)
                {
                    Capsule::$calls[] = [$method, $args];

                    return $this;
                }
            };
        }
    }
}
namespace Carbon {
    class Carbon
    {
        public static function now() { return '2026-01-01 00:00:00'; }
    }
}
namespace {
    use SahdevCloud\Lib\MetricsIntelligenceService as M;
    use WHMCS\Database\Capsule;

    define('WHMCS', true);
    require dirname(__DIR__) . '/lib/MetricsIntelligenceService.php';

    $checks = 0;
    function check($cond, string $label): void
    {
        global $checks;
        $checks++;
        if (!$cond) {
            echo "FAIL: {$label}\n";
            exit(1);
        }
    }

    foreach (['Success', 'Successful', 'Subscription Payment: Success', 'Subscription Payment: Credited', 'Payment Captured', 'Approved', 'Paid'] as $r) {
        check(M::gatewayResultKind($r) === 'worked', "\"{$r}\" is a payment that worked");
    }
    foreach (['Declined', 'Unsuccessful', 'Error', 'Failed', 'Payment Failed', 'Invalid Hash', 'Rejected', 'Refused', 'Access Denied'] as $r) {
        check(M::gatewayResultKind($r) === 'failed', "\"{$r}\" is a payment that failed");
    }
    foreach (['Remote Storage Success', 'Remote Storage Failed', 'Subscription Created', 'Subscription Cancelled', 'Subscription Payment: Transaction ID already exists', 'Unpaid', 'Pending', ''] as $r) {
        check(M::gatewayResultKind($r) === '', "\"{$r}\" is a notice, not a payment attempt");
    }

    // The shape seen on a real helpdesk: one gateway writes "Successful", one sends subscription notices, one saves cards.
    $tally = M::gatewayTallyFrom([
        (object) ['gateway' => 'payone', 'result' => 'Successful', 'n' => 27],
        ['gateway' => 'paytwo', 'result' => 'Subscription Created', 'n' => 3],
        ['gateway' => 'paytwo', 'result' => 'Subscription Payment: Credited', 'n' => 2],
        ['gateway' => 'paythree', 'result' => 'Success', 'n' => 2],
        ['gateway' => 'paythree', 'result' => 'Remote Storage Success', 'n' => 3],
        ['gateway' => 'paythree', 'result' => 'Declined', 'n' => 1],
        ['gateway' => 'payfour', 'result' => 'Subscription Cancelled', 'n' => 4],
    ]);
    check($tally['payone'] === ['total' => 27, 'successes' => 27], '27 "Successful" payments are 27 that worked, not 27 failed');
    check($tally['paytwo'] === ['total' => 2, 'successes' => 2], 'subscription notices are not attempts; a credited payment worked');
    check($tally['paythree'] === ['total' => 3, 'successes' => 2], 'a saved card is not an attempt; one decline of three attempts');
    check(!isset($tally['payfour']), 'a gateway with only notices has no attempts');
    check(M::gatewayTallyFrom([]) === [], 'no rows, no gateways');

    // Closing warnings: only gateway warnings, only active ones, never one the latest check still finds.
    $methods = function () {
        return array_column(Capsule::$calls, 1, 0);
    };
    Capsule::$calls = [];
    M::closeGatewayWarnings([]);
    $m = $methods();
    check(Capsule::$calls[0] === ['table', 'tblsahdevcli_metrics_anomalies'], 'the warnings table is the one written');
    check(in_array(['where', ['category', 'gateways']], Capsule::$calls, true) && in_array(['where', ['status', 'active']], Capsule::$calls, true), 'only active gateway warnings are closed');
    check(!isset($m['whereNotIn']) && ($m['update'][0]['status'] ?? '') === 'resolved' && !empty($m['update'][0]['resolved_at']), 'with no gateway warning found, all of them are closed');

    Capsule::$calls = [];
    M::closeGatewayWarnings([
        ['category' => 'gateways', 'title' => 'Payment Gateway Spike: paythree failure rate is 33.3%'],
        ['category' => 'financial', 'title' => 'Revenue Leakage'],
    ]);
    $m = $methods();
    check(($m['whereNotIn'] ?? null) === ['title', ['Payment Gateway Spike: paythree failure rate is 33.3%']], 'a warning the check still finds stays open; other kinds are not named');
    check(($m['update'][0]['status'] ?? '') === 'resolved', 'the rest are closed');

    echo "PASS: all {$checks} gateway count checks\n";
}
