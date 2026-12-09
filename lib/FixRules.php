<?php
namespace SahdevCloud\Lib;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

/**
 * 6.9.60: Sahdev's own checks. Known signatures in the site's error lines, in how the site answers and in what the
 * survey read become plain findings: the cause, the one line that shows it (secrets hidden) and the fix card it leads
 * to. When a sure finding explains the problem, the fix chat answers from these without the AI; when none does, the
 * AI starts from them.
 */
class FixRules
{
    /** Findings per answer. */
    const MAX = 6;

    /**
     * Signatures of one error line: id => [pattern, cause ("$1" is the first group), sure, the fixes it may lead to].
     * Sure: the line names the cause. Not sure: a likely cause that a person or the AI confirms.
     */
    const RULES = [
        'php_removed' => ['/Call to undefined function (each|create_function|mysql_[a-z_]+|ereg[a-z_]*|split)\(\)/i',
            'The code calls $1(), which newer PHP versions removed. It needs an older PHP version, or an update of the code.', true, []],
        'php_extension' => ['/Call to undefined function (mysqli_[a-z_]+|curl_[a-z_]+|mb_[a-z_]+|image[a-z_]+|gd_info|simplexml_[a-z_]+|iconv|bc[a-z]+|sodium_[a-z_]+|zip_[a-z_]+|idn_to_ascii)\(\)/i',
            'A PHP extension the code needs is off for this site ($1() is missing). Switch it on in cPanel (Select PHP Version), or in MultiPHP and EasyApache in WHM.', true, []],
        'php_syntax' => ['/PHP Parse error:\s+syntax error, unexpected/i',
            'PHP cannot read the code (a syntax error). Code written for a newer PHP version fails like this.', false, ['php_version']],
        'memory' => ['/Allowed memory size of \d+ bytes exhausted/i', 'The site ran out of PHP memory.', true, ['php_ini', 'wp_memory']],
        'time' => ['/Maximum execution time of (\d+) seconds? exceeded/i', 'A PHP script of the site ran longer than PHP allows ($1 seconds).', true, ['php_ini']],
        'post_size' => ['/POST Content-Length of \d+ bytes exceeds the limit/i', 'A form or upload was larger than PHP accepts (post_max_size).', true, ['php_ini']],
        'upload_size' => ['/exceeds the upload_max_filesize/i', 'An uploaded file was larger than PHP accepts (upload_max_filesize).', true, ['php_ini']],
        'input_vars' => ['/Input variables exceeded (\d+)/i', 'A form sent more fields than PHP accepts (max_input_vars $1), so part of it was lost.', true, ['php_ini']],
        'htaccess' => ['/\.htaccess: (Invalid command \'[^\']{1,60}\'|[A-Za-z][A-Za-z0-9_]{0,59} not allowed here)/',
            'The web server rejects a line of .htaccess ($1) and answers every page with an error.', true, ['htaccess']],
        'db_unknown' => ['/Unknown database \'([^\']{1,64})\'/i', 'The site asks for database $1, which does not exist.', true, ['wp_db']],
        'db_denied' => ['/Access denied for user \'([^\']{1,64})\'@/i', 'The database refuses user $1 (a wrong password, or no rights on the database).', true, ['wp_db', 'db_password']],
        'db_busy' => ['/Too many connections/i', 'The database server had too many connections at once (a busy site, or a stuck process).', true, []],
        'db_gone' => ['/MySQL server has gone away/i', 'The database server closed the connection (a long query, or a restart).', false, []],
        'db_table' => ['/Table \'([^\']{1,130})\' doesn\'t exist/i', 'The site asks for table $1, which is missing from its database (an incomplete import, or a wrong table prefix).', true, []],
        'db_crashed' => ['/is marked as crashed|try to repair/i', 'A table of the site\'s database is crashed and needs a repair.', true, ['db_repair']],
        'disk_full' => ['/No space left on device|Disk quota exceeded/i', 'The account\'s disk is full, so the site cannot write files (sessions, cache, uploads).', true, []],
        'modsec' => ['/ModSecurity: Access denied.*?\[id "(\d{1,10})"\]/i',
            'The server\'s firewall (ModSecurity rule $1) blocked a request. If the request was right, the rule can be switched off for this site in cPanel or WHM.', true, []],
        'node_module' => ['/Cannot find module \'([^\']{1,80})\'/', 'The Node.js app is missing the package "$1".', true, ['node_deps']],
    ];

    /**
     * What Sahdev's checks found: up to MAX findings, what visitors see first, then the certificate, then the error
     * lines (newest first), then any fix whose cause no finding named yet.
     *
     * @param array $s     the survey facts (AccountFixes::survey), with offers
     * @param array $lines the site's error lines, newest first
     * @param array $probe how the site answers (AccountTransaction::probe)
     * @return array[] id, cause, evidence (one line, secrets hidden), sure, fix (an offered fix key, or '')
     */
    public static function findings(array $s, array $lines, array $probe): array
    {
        $out = [];
        $offered = array_column((array) ($s['offers'] ?? []), 'fix');
        $add = static function (string $id, string $cause, string $line, bool $sure, array $fixes) use (&$out, $offered) {
            if (isset($out[$id])) {
                return;
            }
            $fix = '';
            foreach ($fixes as $f) {
                if (in_array($f, $offered, true)) {
                    $fix = $f;
                    break;
                }
            }
            $line = trim((string) preg_replace('/\s+/', ' ', $line));
            $out[$id] = ['id' => $id, 'cause' => $cause, 'evidence' => $line === '' ? '' : mb_strimwidth(FixAgent::redact($line), 0, 200, '…'), 'sure' => $sure, 'fix' => $fix];
        };
        $host = (string) ($s['host'] ?? '');
        $kind = (string) ($probe['kind'] ?? '');
        if ($kind === 'suspended' || (string) ($s['suspended'] ?? '') !== '') {
            $why = (string) ($s['suspended'] ?? '');
            $add('suspended', 'The account is suspended' . ($why !== '' && $why !== '1' ? ' (' . $why . ')' : '') . ', so visitors see the suspended page. Unsuspend it in WHMCS or WHM first.', '', true, []);
        }
        if ($kind === 'limit') {
            $add('limit', 'The account reached its resource limit (error 508): too many visitors or processes at once. Its limits are in WHM (CloudLinux LVE Manager).', '', true, []);
        }
        if (!empty($probe['loop'])) {
            $add('loop', 'The site sends visitors round in a redirect loop (HTTPS or www rules in .htaccess, a plugin, or a proxy such as Cloudflare set to "Flexible").', '', true, []);
        }
        $final = (string) ($probe['final_host'] ?? '');
        if ($final !== '' && $host !== '' && $final !== preg_replace('/^www\./', '', $host)) {
            $add('redirect', 'The site sends visitors to ' . $final . '.' . (in_array('wp_url', $offered, true) ? ' The redirect comes from WordPress\'s own address setting.' : ''), '', in_array('wp_url', $offered, true), ['wp_url']);
        }
        if ($kind === 'listing') {
            $add('listing', 'The site shows a list of its files ("Index of /"): its folder has no start page.', '', true, ['index']);
        }
        if ($kind === 'placeholder') {
            $add('placeholder', in_array('dir_index', $offered, true) ? 'The site shows a hosting placeholder page (an index.html) instead of its own index.php.'
                : 'The site answers with the server\'s default page: the web server does not know the site under this address (DNS, a missing certificate, or the domain is not on this account).', '', in_array('dir_index', $offered, true), ['dir_index']);
        }
        if ($kind === 'maintenance') {
            $add('maintenance', 'WordPress is stuck in maintenance mode: an update left its .maintenance file in the site\'s folder. Deleting that file ends it.', '', true, []);
        }
        if ($kind === 'db_error') {
            $add('db_connect', 'WordPress cannot connect to its database.', '', true, ['wp_db', 'db_password']);
        }
        $cert = (string) ($s['cert'] ?? '');
        if ($cert !== '' && $cert !== 'valid') {
            $add('cert', ['none' => 'No SSL certificate covers the site', 'expired' => 'The site\'s SSL certificate has expired', 'self' => 'The site\'s SSL certificate is self-signed'][$cert] ?? 'The site\'s certificate is not valid',
                '', true, ['autossl', 'https']);
            $out['cert']['cause'] .= !empty($s['https']['on']) ? ', and the site sends every visitor to HTTPS, so browsers show a warning.' : ', so browsers warn on https://.';
        }
        foreach ($lines as $line) {
            $line = (string) $line;
            if (count($out) >= self::MAX * 2) {
                break;
            }
            // A plugin that ran out of memory or time is not broken itself: those lines are the memory and time rules'.
            if (!preg_match('/Allowed memory size|Maximum execution time/i', $line)) {
                if (preg_match('~(Parse|Fatal) error:.*? in /\S+?/wp-content/plugins/([A-Za-z0-9._-]{1,80})/~i', $line, $m)) {
                    $add('plugin_' . strtolower($m[2]), 'The plugin "' . $m[2] . '" stops the site: a PHP ' . strtolower($m[1]) . ' error in its code.', $line, true, ['plugin_off']);
                } elseif (preg_match('~(Parse|Fatal) error:.*? in /\S+?/wp-content/(mu-plugins/[A-Za-z0-9._-]{1,80}\.php|object-cache\.php|advanced-cache\.php|db\.php)\b~i', $line, $m)) {
                    $add('dropin_' . strtolower($m[2]), 'The WordPress file wp-content/' . $m[2] . ' stops the site: a PHP ' . strtolower($m[1]) . ' error in it.', $line, true, ['dropin_off']);
                }
            }
            foreach (self::RULES as $id => $r) {
                if (preg_match($r[0], $line, $m)) {
                    $add($id, str_replace('$1', (string) ($m[1] ?? ''), $r[1]), $line, $r[2], $r[3]);
                }
            }
        }
        if ($kind === 'wp_critical' && !array_filter($out, static function ($f) { return $f['evidence'] !== ''; })) {
            $add('wp_critical', 'WordPress shows "There has been a critical error", and the error lines of the last day do not name the cause.', '', false, []);
        }
        // Every fix card comes from evidence on the server: its reason is a finding too.
        $named = array_column($out, 'fix');
        foreach ((array) ($s['offers'] ?? []) as $o) {
            if (!in_array($o['fix'], $named, true)) {
                $named[] = $o['fix'];
                $add('fix_' . $o['fix'], (string) $o['why'], '', true, [$o['fix']]);
            }
        }

        return array_slice(array_values($out), 0, self::MAX);
    }

    /** Whether the findings explain the problem: one of them is sure. */
    public static function explains(array $findings): bool
    {
        foreach ($findings as $f) {
            if (!empty($f['sure'])) {
                return true;
            }
        }

        return false;
    }

    /** The findings as lines of a chat answer. */
    public static function text(array $findings): string
    {
        $lines = [];
        foreach ($findings as $f) {
            $lines[] = '- ' . ($f['sure'] ? '' : 'Maybe: ') . $f['cause'] . ($f['evidence'] !== '' ? "\n  `" . str_replace('`', "'", $f['evidence']) . '`' : '');
        }

        return implode("\n", $lines);
    }
}
