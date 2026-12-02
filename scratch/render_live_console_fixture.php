<?php
/** Offline render of the live console (default) or a settings page: php render_live_console_fixture.php [console|models|cloud] [black|dark|white] */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
require __DIR__ . '/copilot_fixture.php';
define('WHMCS', true);
$page = $argv[1] ?? 'console';
$_SERVER['REQUEST_METHOD'] = 'GET';
$rows = &\WHMCS\Database\Capsule::$rows;
foreach ($rows['tbladmins'] as &$admin) $admin += ['firstname' => 'Asha', 'lastname' => 'Rao'];
unset($admin);
$rows['tblticketdepartments'] = [['id' => 1, 'name' => 'Support', 'order' => 1], ['id' => 2, 'name' => 'Billing', 'order' => 2]];
$rows['tblsahdevcli_providers'] = [['id' => 1, 'name' => 'Sahdev Cloud · Gemini Pro', 'model_name' => 'gemini-pro', 'is_active' => 1, 'cloud_model_id' => 13], ['id' => 2, 'name' => 'Sahdev Cloud · Fast', 'model_name' => 'fast-1', 'is_active' => 1, 'cloud_model_id' => 14]];
require_once dirname(__DIR__) . '/autoload.php';
if ($page === 'models') $html = \SahdevCloud\Lib\Cloud\BridgePage::render();
elseif ($page === 'cloud') $html = \SahdevCloud\Lib\Cloud\CloudSettingsPage::render();
else $html = \SahdevCloud\Lib\LiveConsolePage::render(1, 'addonmodules.php?module=sahdevcloud');
$html = \SahdevCloud\Lib\AdminTheme::wrap($html, 1);
$html = preg_replace('/(<div class="sahdev-ui[^>]* data-sahdev-theme=)"\w+"/', '$1"' . ($argv[2] ?? 'white') . '"', $html, 1);
$html = str_replace('<input name="token"', '<input type="hidden" name="token"', $html);
// The parts of WHMCS's Bootstrap 3 these pages rely on.
$host = 'input,select,textarea,button{font-family:inherit}body{margin:0;padding:16px;font-family:Arial,sans-serif}.form-control{display:block;width:100%;padding:6px 12px}.form-group{margin-bottom:15px}label{display:inline-block;font-weight:700;margin-bottom:5px}.btn{display:inline-block;padding:6px 12px;border:1px solid #ccc;cursor:pointer;text-decoration:none}.btn-sm{padding:5px 10px;font-size:12px}.btn-danger{background:#b52b27;color:#fff}.sr-only{position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0,0,0,0)}.alert{padding:15px;border:1px solid;margin-bottom:20px}.table{width:100%;border-collapse:collapse}.table td,.table th{padding:8px;text-align:left}.label{padding:3px 7px;border-radius:3px;font-size:11px;color:#fff}.label-success{background:#2f7d32}.label-danger{background:#b52b27}.label-default{background:#777}';
echo '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Fixture</title><style>' . $host . '</style><!--head--></head><body>' . $html . '</body></html>';
