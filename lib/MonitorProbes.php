<?php

namespace SahdevCloud\Lib;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

/**
 * Custom checks staff add in Monitoring rules, run from the WHMCS server: port open, ping, web address, DNS name.
 * Every probe has a short timeout. Targets on loopback, link-local (cloud metadata), "this host" and multicast
 * addresses are refused; private LAN addresses are allowed. A web check reports only the status code, whether the
 * expected word was found and the time, never the page itself, and does not follow redirects.
 */
class MonitorProbes
{
    const TIMEOUT = 3;

    /** shortcut: test seam, the fixture sets callable($check, $target): array instead of the network; null in production. */
    public static $runner = null;

    /**
     * @param object $c a tblsahdevcli_monitor_custom_checks row
     * @return array{state:string, detail:string, method:string} state ok, problem, or unknown (could not be tested)
     */
    public static function run($c, string $serverHost): array
    {
        $target = str_replace('{host}', $serverHost, (string) $c->target);
        if (self::$runner) {
            return call_user_func(self::$runner, $c, $target);
        }
        try {
            switch ($c->type) {
                case 'port':
                    return self::port($target, (int) $c->port);
                case 'ping':
                    return self::ping($target, (int) $c->port);
                case 'http':
                    return self::http($target, (string) $c->expect);
                case 'dns':
                    return self::dns($target, (string) $c->expect);
            }
        } catch (\Throwable $e) {
            return ['state' => 'unknown', 'detail' => 'Check failed: ' . $e->getMessage(), 'method' => (string) $c->type];
        }

        return ['state' => 'unknown', 'detail' => 'Unknown check type', 'method' => (string) $c->type];
    }

    /** The addresses a host resolves to, or why it may not be tested from here. @return array{ips:list<string>, refused:?string} */
    public static function resolve(string $host): array
    {
        $host = trim($host, '[] ');
        if ($host === '' || strtolower($host) === 'localhost') {
            return ['ips' => [], 'refused' => 'localhost is not allowed'];
        }
        $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : (gethostbynamel($host) ?: []);
        if (!$ips) {
            return ['ips' => [], 'refused' => "{$host} does not resolve"];
        }
        foreach ($ips as $ip) {
            $multicast = (bool) preg_match('/^(22[4-9]|23\d)\./', $ip) || stripos($ip, 'ff') === 0;
            if ($multicast || filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_RES_RANGE) === false) {
                return ['ips' => [], 'refused' => "{$ip} is a loopback, link-local or reserved address"];
            }
        }

        return ['ips' => $ips, 'refused' => null];
    }

    private static function port(string $host, int $port): array
    {
        $r = self::resolve($host);
        if ($r['refused']) {
            return ['state' => 'unknown', 'detail' => 'Not tested: ' . $r['refused'], 'method' => 'TCP'];
        }
        $start = microtime(true);
        $fp = @fsockopen($r['ips'][0], $port, $errno, $errstr, self::TIMEOUT);
        $ms = (int) round((microtime(true) - $start) * 1000);
        if (is_resource($fp)) {
            fclose($fp);
            return ['state' => 'ok', 'detail' => "port {$port} open ({$ms} ms)", 'method' => 'TCP'];
        }

        return ['state' => 'problem', 'detail' => "port {$port} closed: " . ($errstr ?: 'no answer') . " ({$ms} ms)", 'method' => 'TCP'];
    }

    /** ICMP through the system ping command when PHP may run it, else a TCP connect (port, or 80 then 443). */
    private static function ping(string $host, int $port): array
    {
        $r = self::resolve($host);
        if ($r['refused']) {
            return ['state' => 'unknown', 'detail' => 'Not tested: ' . $r['refused'], 'method' => 'ping'];
        }
        $ip = $r['ips'][0];
        $disabled = array_map('trim', explode(',', (string) ini_get('disable_functions')));
        if (function_exists('exec') && !in_array('exec', $disabled, true) && DIRECTORY_SEPARATOR === '/') {
            $out = [];
            $code = 1;
            $start = microtime(true);
            @exec('ping -c 1 -W ' . self::TIMEOUT . ' ' . escapeshellarg($ip) . ' 2>&1', $out, $code);
            $ms = (int) round((microtime(true) - $start) * 1000);
            if ($code === 0) {
                return ['state' => 'ok', 'detail' => "replied ({$ms} ms)", 'method' => 'ICMP ping'];
            }
            if ($code === 1) {
                return ['state' => 'problem', 'detail' => "no reply ({$ms} ms)", 'method' => 'ICMP ping'];
            }
            // Other codes: ping missing or not permitted here; fall through to TCP.
        }
        foreach ($port > 0 ? [$port] : [80, 443] as $p) {
            $start = microtime(true);
            $fp = @fsockopen($ip, $p, $errno, $errstr, self::TIMEOUT);
            if (is_resource($fp)) {
                fclose($fp);
                return ['state' => 'ok', 'detail' => 'replied on port ' . $p . ' (' . (int) round((microtime(true) - $start) * 1000) . ' ms)', 'method' => 'TCP (ICMP not available here)'];
            }
        }

        return ['state' => 'problem', 'detail' => 'no reply on port ' . implode(' or ', $port > 0 ? [$port] : [80, 443]), 'method' => 'TCP (ICMP not available here)'];
    }

    /** expect: a status code (e.g. 200), or a word that must be on the page; empty: any 2xx or 3xx answer. */
    private static function http(string $url, string $expect): array
    {
        $parts = parse_url($url);
        $host = (string) ($parts['host'] ?? '');
        $r = self::resolve($host);
        if ($r['refused'] || !in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)) {
            return ['state' => 'unknown', 'detail' => 'Not tested: ' . ($r['refused'] ?: 'only http and https'), 'method' => 'HTTP'];
        }
        $port = (int) ($parts['port'] ?? (strtolower($parts['scheme']) === 'https' ? 443 : 80));
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => self::TIMEOUT, CURLOPT_CONNECTTIMEOUT => self::TIMEOUT,
            CURLOPT_USERAGENT => 'Sahdev-Monitor/1.0', CURLOPT_RESOLVE => ["{$host}:{$port}:" . (strpos($r['ips'][0], ':') !== false ? '[' . $r['ips'][0] . ']' : $r['ips'][0])], // the address checked above, no second lookup
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
        ]);
        $start = microtime(true);
        $body = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        $ms = (int) round((microtime(true) - $start) * 1000);
        if ($body === false || $code === 0) {
            return ['state' => 'problem', 'detail' => 'no answer: ' . ($err ?: 'connection failed') . " ({$ms} ms)", 'method' => 'HTTP'];
        }
        if (preg_match('/^\d{3}$/', $expect)) {
            return ['state' => $code === (int) $expect ? 'ok' : 'problem', 'detail' => "HTTP {$code} (expected {$expect}) in {$ms} ms", 'method' => 'HTTP'];
        }
        $okCode = $code >= 200 && $code < 400;
        if ($expect !== '') {
            $found = stripos((string) $body, $expect) !== false;
            return ['state' => $okCode && $found ? 'ok' : 'problem', 'detail' => "HTTP {$code} in {$ms} ms, " . ($found ? 'expected word found' : 'expected word not found'), 'method' => 'HTTP'];
        }

        return ['state' => $okCode ? 'ok' : 'problem', 'detail' => "HTTP {$code} in {$ms} ms", 'method' => 'HTTP'];
    }

    /** expect: an IP address the name must resolve to; empty: any answer. */
    private static function dns(string $name, string $expect): array
    {
        $ips = gethostbynamel($name) ?: [];
        if (!$ips) {
            return ['state' => 'problem', 'detail' => "{$name} does not resolve", 'method' => 'DNS'];
        }
        if ($expect !== '' && !in_array($expect, $ips, true)) {
            return ['state' => 'problem', 'detail' => "{$name} resolves to " . implode(', ', array_slice($ips, 0, 4)) . ", not {$expect}", 'method' => 'DNS'];
        }

        return ['state' => 'ok', 'detail' => "{$name} resolves to " . implode(', ', array_slice($ips, 0, 4)), 'method' => 'DNS'];
    }
}
