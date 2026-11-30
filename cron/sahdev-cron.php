<?php
/**
 * Sahdev standalone cron runner.
 *
 * Usage:
 *   php modules/addons/sahdevcloud/cron/sahdev-cron.php
 *   php modules/addons/sahdevcloud/cron/sahdev-cron.php --verbose
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "This script can only be run from CLI.\n";
    exit(1);
}

$rootInit = dirname(__DIR__, 4) . DIRECTORY_SEPARATOR . 'init.php';
if (!is_file($rootInit)) {
    fwrite(STDERR, "WHMCS init.php not found at expected path: {$rootInit}\n");
    exit(1);
}

require_once $rootInit;
require_once dirname(__DIR__) . '/autoload.php';
require_once dirname(__DIR__) . '/lib/AIProviderInterface.php';
require_once dirname(__DIR__) . '/lib/GoogleAIProvider.php';
require_once dirname(__DIR__) . '/lib/LMStudioAIProvider.php';
require_once dirname(__DIR__) . '/lib/ReplicateAIProvider.php';
require_once dirname(__DIR__) . '/lib/TicketDataExtractor.php';
require_once dirname(__DIR__) . '/lib/WhmcsTicketTagHelper.php';
require_once dirname(__DIR__) . '/lib/AIController.php';
require_once dirname(__DIR__) . '/lib/AutopilotProcessor.php';
require_once dirname(__DIR__) . '/lib/CronProcessor.php';
require_once dirname(__DIR__) . '/lib/ServerTelemetryService.php';
require_once dirname(__DIR__) . '/lib/IncidentDetectionService.php';
require_once dirname(__DIR__) . '/modules/ToolsExecution/ToolsExecutionService.php';

$argvList = isset($argv) && is_array($argv) ? $argv : [];
$verbose = in_array('--verbose', $argvList, true);

$exitCode = 0;
$summary = [
    'ran_at'    => date('c'),
    'telemetry' => null,
    'incidents' => null,
    'insights'  => null,
    'tools'     => null,
    'errors'    => [],
];

try {
    $summary['diagnostic_logs_cleaned'] = \Sahdev\Lib\DiagnosticTrace::automaticCleanup();
} catch (\Throwable $e) {
    $summary['errors'][] = 'Diagnostic log cleanup failed.';
    $exitCode = 1;
}

try {
    $summary['telemetry'] = \Sahdev\Lib\ServerTelemetryService::pollActiveServers($verbose);
} catch (\Throwable $e) {
    $summary['errors'][] = 'Server telemetry polling failed: ' . $e->getMessage();
    $exitCode = 1;
}

try {
    $summary['incidents'] = \Sahdev\Lib\IncidentDetectionService::evaluateClusters();
} catch (\Throwable $e) {
    $summary['errors'][] = 'Incident clustering failed: ' . $e->getMessage();
    $exitCode = 1;
}

try {
    $summary['tools'] = \Sahdev\Modules\ToolsExecution\ToolsExecutionService::runCron($verbose);
} catch (\Throwable $e) {
    $summary['errors'][] = 'Tools cron failed: ' . $e->getMessage();
    $exitCode = 1;
}

try {
    $processor = new \Sahdev\Lib\CronProcessor();
    $summary['insights'] = $processor->run($verbose);
} catch (\Throwable $e) {
    $summary['errors'][] = 'Insights cron failed: ' . $e->getMessage();
    $exitCode = 1;
}

try {
    // v6 Phase 8: in Cloud mode, pull the settings and send new log rows (metadata only).
    $summary['sahdev_cloud'] = \Sahdev\Lib\Cloud\CloudLogShipper::cronTick();
} catch (\Throwable $e) {
    $summary['errors'][] = 'Sahdev Cloud sync failed: ' . $e->getMessage();
}

if ($verbose || !empty($summary['errors'])) {
    echo json_encode($summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
}

// Update global "Last Cron Success" timestamp for WHMCS admin health alerts
try {
    \WHMCS\Database\Capsule::table('tblsahdevcli_settings')->where('id', 1)->update([
        'last_cron_success' => \Carbon\Carbon::now(),
        'updated_at'        => \Carbon\Carbon::now(),
    ]);
} catch (\Throwable $e) {
    if ($verbose) {
        echo "Failed to update global cron timestamp: " . $e->getMessage() . PHP_EOL;
    }
}

exit($exitCode);
