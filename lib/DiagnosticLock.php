<?php
namespace SahdevCloud\Lib;
use WHMCS\Database\Capsule;

/** Connection-owned MySQL advisory locks; no lease expires during an upstream call. */
class DiagnosticLock
{
    private static $held = [];
    /**
     * @param bool $onError the answer when the database has no working GET_LOCK (some clusters)
     * @param int $wait seconds to wait for the current holder to finish (0: answer at once)
     */
    public static function acquire(string $key, bool $onError = false, int $wait = 0): bool
    {
        $name = self::name($key);
        if (isset(self::$held[$name])) return false;
        try {
            $row = Capsule::connection()->selectOne('SELECT GET_LOCK(?, ?) AS acquired', [$name, max(0, $wait)]);
            if ((int) ($row->acquired ?? 0) !== 1) return false;
            self::$held[$name] = true;
            return true;
        } catch (\Throwable $e) { return $onError; }
    }
    public static function release(string $key): void
    {
        $name = self::name($key);
        if (!isset(self::$held[$name])) return;
        try { Capsule::connection()->selectOne('SELECT RELEASE_LOCK(?) AS released', [$name]); }
        catch (\Throwable $e) { /* Connection close also releases advisory locks. */ }
        finally { unset(self::$held[$name]); }
    }
    /** GET_LOCK names are server-wide: two WHMCS installs on one MySQL server must not share them. */
    private static function name(string $key): string
    {
        try { $db = (string) Capsule::connection()->getDatabaseName(); } catch (\Throwable $e) { $db = ''; }
        return 'sdv5:' . substr(hash('sha256', $db . '|' . $key), 0, 54);
    }
}
