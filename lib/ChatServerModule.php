<?php
namespace SahdevCloud\Lib;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

/**
 * Puts the Sahdev Chat server module where WHMCS looks for it: <whmcs>/modules/servers/sahdevchat/sahdevchat.php.
 * That file is a loader for the module inside this addon (modules/servers/sahdevchat/), so the Update button,
 * which replaces only the addon folder, keeps the module current. Runs from SchemaManager::ensureAll().
 */
class ChatServerModule
{
    /** @return bool true when the loader is in place */
    public static function installLoader(?string $addonDir = null): bool
    {
        $addonDir = $addonDir ?? dirname(__DIR__);
        // Only a real install (<whmcs>/modules/addons/sahdevcloud), never a development checkout.
        if (basename($addonDir) !== 'sahdevcloud' || basename(dirname($addonDir)) !== 'addons') {
            return false;
        }
        $loader = (string) @file_get_contents($addonDir . '/modules/servers/sahdevchat/whmcs-loader.php');
        $target = dirname($addonDir, 2) . '/servers/sahdevchat/sahdevchat.php';
        if ($loader === '' || @file_get_contents($target) === $loader) {
            return $loader !== '';
        }
        if (!is_dir(dirname($target)) && !@mkdir(dirname($target), 0755, true)) {
            return false;
        }

        return @file_put_contents($target, $loader) === strlen($loader);
    }
}
