<?php

ob_start(); // the [FAIL] lines are collected so the script can exit non-zero
defined('WHMCS') || define('WHMCS', true); // without it the lib/ guards end the process with exit code 0

echo "=== SAHDEV MOBILE SUPPORT API & FLUTTER INTEGRATION TEST ===\n\n";

// 1. Check MobileApiService Methods & Signatures
require_once __DIR__ . '/../lib/MobileApiService.php';

$class = new ReflectionClass(\SahdevCloud\Lib\MobileApiService::class);
$requiredMethods = [
    'authenticate',
    'generateQrPairingToken',
    'verifyQrPairingToken',
    'validateToken',
    'pollQueue',
    'getChatHistory',
    'sendMessage',
    'takeoverSession',
    'generateAiSuggestion',
    'getClientDetails',
    'getCannedResponses',
    'revokeToken',
];

echo "[1/4] Checking MobileApiService methods...\n";
$allMethodsPresent = true;
foreach ($requiredMethods as $mName) {
    if ($class->hasMethod($mName)) {
        $m = $class->getMethod($mName);
        $params = array_map(fn($p) => ($p->hasType() ? $p->getType() . ' ' : '') . '$' . $p->getName(), $m->getParameters());
        echo "  [PASS] {$mName}(" . implode(', ', $params) . ")\n";
    } else {
        echo "  [FAIL] Missing method: {$mName}\n";
        $allMethodsPresent = false;
    }
}

// 2. Check SchemaManager for Mobile Tokens Table
echo "\n[2/4] Checking SchemaManager for Mobile Tokens table migration...\n";
require_once __DIR__ . '/../lib/SchemaManager.php';
$schemaClass = new ReflectionClass(\SahdevCloud\Lib\SchemaManager::class);
if ($schemaClass->hasMethod('ensureMobileTokensTable')) {
    echo "  [PASS] SchemaManager::ensureMobileTokensTable() exists\n";
} else {
    echo "  [FAIL] Missing SchemaManager::ensureMobileTokensTable()\n";
}

// 3. Verify ajax.php Mobile Endpoints
echo "\n[3/4] Verifying ajax.php mobile action handlers...\n";
$ajaxContent = file_get_contents(__DIR__ . '/../ajax.php');
$mobileActions = [
    'mobile_login',
    'mobile_qr_generate',
    'mobile_qr_verify',
    'mobile_poll',
    'mobile_chat_history',
    'mobile_send',
    'mobile_takeover',
    'mobile_ai_suggest',
    'mobile_client_info',
    'mobile_canned_responses',
    'mobile_heartbeat',
    'mobile_logout',
    'mobile_qr_status',
    'mobile_apk_download'
];

foreach ($mobileActions as $act) {
    if (strpos($ajaxContent, "'{$act}'") !== false || strpos($ajaxContent, "\"{$act}\"") !== false) {
        echo "  [PASS] Action routed in ajax.php: {$act}\n";
    } else {
        echo "  [FAIL] Missing action in ajax.php: {$act}\n";
    }
}

// 4. Verify AdminController Mobile Pairing Modal & Dedicated Screen
echo "\n[4/5] Verifying AdminController Dedicated QR Screen & Mobile Hub...\n";
$adminContent = file_get_contents(__DIR__ . '/../controllers/AdminController.php');
if (strpos($adminContent, 'public function mobile_app()') !== false) {
    echo "  [PASS] 'mobile_app()' action method implemented in AdminController\n";
} else {
    echo "  [FAIL] Missing 'mobile_app()' method in AdminController\n";
}

if (strpos($adminContent, 'sdvPairQrImg') !== false && strpos($adminContent, 'sdvDownloadQrImg') !== false) {
    echo "  [PASS] Dedicated QR Pairing terminal & Download QR elements present\n";
} else {
    echo "  [FAIL] Missing QR elements in mobile_app screen\n";
}

if (strpos(file_get_contents(__DIR__ . '/../lib/LiveConsolePage.php'), 'action=mobile_app') !== false) {
    echo "  [PASS] Live console links to the QR pairing page\n";
} else {
    echo "  [FAIL] Live console has no link to the QR pairing page\n";
}

// 5. Verify APK download: the vendor-signed APK is served by Sahdev Cloud (/app/android); a local copy is optional.
echo "\n[5/5] Verifying Android APK download and pairing payload...\n";
$apk1 = dirname(__DIR__) . '/mobile/app-release.apk';
$apk2 = dirname(__DIR__) . '/mobile_apk/app-release.apk';
$apkBlock = substr($ajaxContent, (int) strpos($ajaxContent, "\$action === 'mobile_apk_download'"), 1500);
$providerContent = file_get_contents(__DIR__ . '/../lib/Cloud/CloudProvider.php');
if (strpos($apkBlock, '->appUrl()') !== false && strpos($providerContent, "'/app/android'") !== false) {
    echo "  [PASS] mobile_apk_download redirects to Sahdev Cloud /app/android when the Cloud relay is configured\n";
} else {
    echo "  [FAIL] mobile_apk_download does not redirect to the Cloud-served APK\n";
}
if (file_exists($apk1) || file_exists($apk2)) {
    $apkPath = file_exists($apk1) ? $apk1 : $apk2;
    $sizeMb = round(filesize($apkPath) / 1048576, 2);
    echo "  [PASS] Local fallback APK exists at {$apkPath} (Size: {$sizeMb} MB)\n";
} else {
    echo "  [INFO] No local fallback APK (expected: the CI build is published on Sahdev Cloud)\n";
}

// Test canned responses helper directly (no database here: the stock macros must still be offered)
$canned = \SahdevCloud\Lib\MobileApiService::getCannedResponses();
if (!empty($canned['responses']) && count($canned['responses']) >= 5) {
    echo "  [PASS] MobileApiService::getCannedResponses() returned " . count($canned['responses']) . " pre-saved macros\n";
} else {
    echo "  [FAIL] Canned responses empty\n";
}

// The pairing QR names the issuing addon so the app never sends the code to the legacy sahdev addon
$serviceContent = file_get_contents(__DIR__ . '/../lib/MobileApiService.php');
if (preg_match("/'type'\s*=>\s*'sahdev_mobile_pair'.*?'module'\s*=>\s*'sahdevcloud'/s", $serviceContent)) {
    echo "  [PASS] QR pairing payload carries module 'sahdevcloud'\n";
} else {
    echo "  [FAIL] QR pairing payload does not name the sahdevcloud module\n";
}
$directUrlOk = strpos($adminContent, "/modules/addons/sahdevcloud/ajax.php?action=mobile_apk_download") !== false
    && strpos($adminContent, '/modules/addons/sahdev/') === false;
echo $directUrlOk
    ? "  [PASS] Admin download QR targets modules/addons/sahdevcloud\n"
    : "  [FAIL] Admin download QR still targets the legacy sahdev addon\n";

$output = ob_get_contents();
ob_end_flush();
if (strpos($output, '[FAIL]') !== false) {
    echo "\n=== SAHDEV MOBILE VERIFICATION FAILED ===\n";
    exit(1);
}
echo "\n=== ALL SAHDEV MOBILE & DEDICATED QR BACKEND VERIFICATIONS COMPLETED SUCCESSFULLY ===\n";
