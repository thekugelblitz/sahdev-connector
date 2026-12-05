<?php

namespace SahdevCloud\Lib\Cloud;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

/**
 * Ed25519 signature check for license tokens and connector releases. Uses PHP's sodium extension, or the
 * bundled sodium_compat subset (lib/vendor/sodium_compat, ISC) on servers without it.
 */
final class Signature
{
    /** @var array<string, bool> */
    private static $memo = [];

    /** True when this server can check a signature: sodium, or 64-bit PHP with the bundled fallback in place. */
    public static function available(): bool
    {
        return function_exists('sodium_crypto_sign_verify_detached')
            || (PHP_INT_SIZE === 8 && is_file(dirname(__DIR__) . '/vendor/sodium_compat/src/Core/Ed25519.php'));
    }

    /** Raw 64-byte signature, message, raw 32-byte public key. Never throws. */
    public static function verify(string $signature, string $message, string $publicKey, bool $forceFallback = false): bool
    {
        if (strlen($signature) !== 64 || strlen($publicKey) !== 32) {
            return false;
        }
        try {
            if (!$forceFallback && function_exists('sodium_crypto_sign_verify_detached')) {
                return sodium_crypto_sign_verify_detached($signature, $message, $publicKey);
            }
            if (PHP_INT_SIZE !== 8) {
                return false; // shortcut: only the 64-bit core is bundled; add src/Core32 if WHMCS ever runs on 32-bit PHP.
            }
            // shortcut: about 60 ms per check without sodium, so remember results for this request only; cache across requests if admins notice.
            $key = hash('sha256', $signature . $publicKey . $message);
            if (!isset(self::$memo[$key])) {
                self::loadFallback();
                self::$memo[$key] = \ParagonIE_Sodium_Core_Ed25519::verify_detached($signature, $message, $publicKey) === true;
            }

            return self::$memo[$key];
        } catch (\Throwable $e) {
            return false;
        }
    }

    private static function loadFallback(): void
    {
        static $loaded = false;
        if ($loaded) {
            return;
        }
        $loaded = true;
        $dir = dirname(__DIR__) . '/vendor/sodium_compat/src/';
        if (!class_exists('SodiumException', false)) {
            require_once $dir . 'SodiumException.php';
        }
        // After any autoloader WHMCS already has, so an installed copy of the library wins over this one.
        spl_autoload_register(function ($class) use ($dir) {
            if (strpos($class, 'ParagonIE_Sodium_') !== 0) {
                return;
            }
            $file = $dir . str_replace('_', '/', substr($class, 17)) . '.php';
            if (is_file($file)) {
                require_once $file;
            }
        });
    }
}
