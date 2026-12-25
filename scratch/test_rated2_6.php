<?php
// Run: php test_rated2_6.php (from scratch/)
namespace SahdevCloud\Lib;

if (!defined('WHMCS')) { define('WHMCS', true); }

class AccountOps { const RECENT_SECONDS = 86400; const MAX_FILE_BYTES = 1000000; }
class AccountProposals { static function now() { return 1800000000; } }
class AccountTransaction { static function serverReady($i) { return true; } }
class AccountGateway {
    const RESOLVE_SECONDS = 5;
    static $log = '';
    static function hostOf($d) { return strtolower($d); }
    static function resolve($h, $c, $s) { return ['acct' => ['homedir' => '/home/u', 'cp_user' => 'u', 'server_id' => 1, 'hostname' => 'h.example.com'], 'domain' => ['documentroot' => '/home/u/public_html'], 'error' => '']; }
    static function othersText($a) { return ''; }
    static function settingAccepts($a, $b) { return true; }
    static function listNames($d, $f = false) { return ['evil.php']; }
    static function fileGet($a, $d, $f, $s) { return ['ok' => true, 'bytes' => "<?php\n/*\nPlugin Name: x**//\n*/\n"]; }
    static function uapi($a, $m, $f, $p = [], $s = 0) {
        if ($f === 'php_get_vhost_versions') {
            return ['ok' => true, 'error' => '', 'data' => [
                ['vhost' => 'sub.example.com', 'version' => 'ea-php74', 'documentroot' => '/home/u/public_html'],
                ['vhost' => 'example.com', 'version' => 'ea-php82', 'documentroot' => '/home/u/public_html']]];
        }
        if ($f === 'get_file_information') { return ['ok' => true, 'error' => '', 'data' => ['size' => 500, 'mtime' => time() - 60]]; }
        if ($f === 'get_file_content') { return ['ok' => true, 'error' => '', 'data' => ['content' => self::$log]]; }
        return ['ok' => true, 'error' => '', 'data' => []];
    }
}
require __DIR__ . '/../lib/AccountFixes.php';

$bad = 0;
$check = function ($name, $ok) use (&$bad) { echo ($ok ? 'PASS' : 'FAIL') . ': ' . $name . "\n"; if (!$ok) { $bad++; } };

// r46
$m = new \ReflectionMethod(AccountFixes::class, 'facts'); $m->setAccessible(true);
list($acct, $s) = $m->invoke(null, 'example.com', '/', 'php_version', 1);
$check('r46 php vhost is the host itself', ($s['php']['vhost'] ?? '') === 'example.com');

// r47
AccountGateway::$log = "[01-Aug-2026 10:00:00 UTC] PHP Fatal error: old\nStack trace:\n#0 old\n[" . gmdate('d-M-Y H:i:s') . " UTC] PHP Notice: fresh\n";
$failed = [];
$out = AccountFixes::tail(['x' => 1], '/home/u/public_html', 'error_log', microtime(true) + 5, $failed);
$check('r47 old error line dropped, fresh kept', strpos($out, 'Aug-2026') === false && strpos($out, '#0 old') === false && strpos($out, 'fresh') !== false);

// r48
$m = new \ReflectionMethod(AccountFixes::class, 'switchOff'); $m->setAccessible(true);
$r = $m->invoke(null, ['homedir' => '/home/u'], '/home/u/public_html/wp-content', 'plugins/evil', microtime(true) + 5);
$tmp = tempnam(sys_get_temp_dir(), 'r48');
file_put_contents($tmp, is_array($r) ? $r['after'] : '<?php (');
exec('php -l ' . escapeshellarg($tmp), $o, $code);
unlink($tmp);
$check('r48 replacement plugin file is valid PHP', is_array($r) && $code === 0);

// r50
$cfg = "<?php\n// define('DB_NAME', 'old_copy');\ndefine('DB_NAME', 'u_old');\ndefine('DB_USER', 'u_user');\n";
$a = AccountFixes::wpDbAfter($cfg, 'u_new', 'u_newuser');
$check('r50 commented define ignored, real one changed', $a !== null && strpos($a, "// define('DB_NAME', 'old_copy');") !== false && strpos($a, "define('DB_NAME', 'u_new');") !== false && strpos($a, "'u_newuser'") !== false);
$check('r50 two real defines still refused', AccountFixes::wpDbAfter($cfg . "define('DB_NAME', 'again');\n", 'u_new', 'u_newuser') === null);

exit($bad ? 1 : 0);
