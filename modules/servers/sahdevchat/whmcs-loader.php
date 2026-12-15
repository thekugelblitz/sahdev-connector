<?php
/**
 * Sahdev Chat server module, as WHMCS sees it: <whmcs>/modules/servers/sahdevchat/sahdevchat.php.
 * The Sahdev addon writes this file (and the release zip carries it); the module itself ships inside the addon,
 * so the addon's Update keeps it current. Without the addon this loads nothing.
 */
if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

$sahdevchatModule = dirname(__DIR__, 2) . '/addons/sahdevcloud/modules/servers/sahdevchat/sahdevchat.php';
if (is_file($sahdevchatModule)) {
    require_once $sahdevchatModule;
}
