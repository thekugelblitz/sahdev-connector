<?php
/**
 * Sahdev Cloud live chat console endpoint. Only signed requests from Sahdev Cloud are served
 * (lib/Cloud/ConsoleGateway): no WHMCS admin session, no CORS.
 */

if (!defined('WHMCS')) {
    require_once dirname(__DIR__, 3) . '/init.php';
}
require_once __DIR__ . '/autoload.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
while (ob_get_level() > 0) {
    @ob_end_clean();
}

\SahdevCloud\Lib\SchemaManager::ensureCloudNoncesTable();
list($status, $body) = \SahdevCloud\Lib\Cloud\ConsoleGateway::handle($_SERVER, (string) file_get_contents('php://input'));
http_response_code($status);
echo json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
