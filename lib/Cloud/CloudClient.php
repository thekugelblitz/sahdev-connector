<?php

namespace SahdevCloud\Lib\Cloud;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

use WHMCS\Database\Capsule;

/**
 * Signed, outbound-only HTTPS client for Sahdev Cloud (sahdev-cloud contracts/v1/README.md).
 *
 * Every request carries X-Sahdev-Key / -Domain / -Instance / -Timestamp / -Nonce and
 * X-Sahdev-Signature = hex HMAC-SHA256(secret, METHOD|/path|ts|nonce|hex sha256(body)).
 * A 202 relay_request is executed locally (RelayExecutor) and completed transparently, so callers
 * always get the final result. Never echoes; safe inside output-buffered ajax handlers.
 */
class CloudClient
{
    /** @var string */
    private $baseUrl;
    /** @var string */
    private $keyId;
    /** @var string */
    private $secret;
    /** @var string */
    private $domain;
    /** @var string */
    private $instanceId;
    /** @var callable|null fn(string $method, string $url, array $headers, ?string $body, int $timeout): array{0:int,1:string,2:string} */
    private $transport;
    /** @var array<int,string> host:port pairs RelayExecutor may call */
    private $relayHosts;

    public function __construct(string $baseUrl, string $keyId, string $secret, string $domain, string $instanceId, array $relayHosts = [], ?callable $transport = null)
    {
        $this->baseUrl = rtrim($baseUrl, '/');
        $this->keyId = $keyId;
        $this->secret = $secret;
        $this->domain = $domain;
        $this->instanceId = $instanceId;
        $this->relayHosts = $relayHosts;
        $this->transport = $transport;
    }

    /** Built from tblsahdevcli_settings; null when the Cloud page has not been filled in. */
    public static function fromSettings($settings = null): ?self
    {
        $settings = $settings ?: Capsule::table('tblsahdevcli_settings')->first();
        $base = trim((string) ($settings->cloud_base_url ?? ''));
        $keyId = trim((string) ($settings->cloud_key_id ?? ''));
        $secretEnc = (string) ($settings->cloud_key_secret_encrypted ?? '');
        if ($base === '' || $keyId === '' || $secretEnc === '' || !function_exists('decrypt')) {
            return null;
        }
        $secret = (string) decrypt($secretEnc);
        if ($secret === '') {
            return null;
        }

        return new self($base, $keyId, $secret, self::localDomain(), self::resolveInstanceId($settings), RelayExecutor::allowedHosts($settings));
    }

    public function keyId(): string
    {
        return $this->keyId;
    }

    public function domain(): string
    {
        return $this->domain;
    }

    public function instanceId(): string
    {
        return $this->instanceId;
    }

    /**
     * POST and return ['code' => int, 'json' => array]. Relay requests are executed and completed
     * here (at most two hand-offs: primary and a relay fallback).
     */
    public function post(string $path, array $body, int $timeout = 90, bool $retry = true): array
    {
        return $this->relayHandOff($this->send('POST', $path, $body, $timeout, $retry), $timeout);
    }

    /** Runs the relay hand-offs Cloud asks for (at most two) and returns the last answer. */
    private function relayHandOff(array $result, int $timeout): array
    {
        for ($hops = 0; $hops < 2 && $result['code'] === 202 && ($result['json']['type'] ?? '') === 'relay_request'; $hops++) {
            $outcome = RelayExecutor::execute((array) ($result['json']['http'] ?? []), $this->relayHosts, $timeout, $this->transport);
            $result = $this->send('POST', 'relay/' . rawurlencode((string) $result['json']['relay_id']) . '/complete', $outcome, $timeout);
        }

        return $result;
    }

    /**
     * 6.10.2: several POSTs to one path at once (curl_multi), each signed on its own; no retry and no relay hand-off
     * (only for calls Cloud never relays, such as mcp/call). Answers in the order of $bodies.
     *
     * @return array[] ['code' => int, 'json' => array]
     */
    public function postMany(string $path, array $bodies, int $timeout = 90): array
    {
        if ($this->transport || !function_exists('curl_multi_init') || count($bodies) < 2) {
            return array_map(function ($b) use ($path, $timeout) { return $this->send('POST', $path, $b, $timeout, false); }, array_values($bodies));
        }
        $urlPath = '/api/v1/' . ltrim($path, '/');
        $url = $this->baseUrl . $urlPath;
        $signedPath = (string) parse_url($url, PHP_URL_PATH);
        $mh = curl_multi_init();
        $handles = [];
        foreach (array_values($bodies) as $i => $body) {
            $raw = (string) json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => 'POST', CURLOPT_HTTPHEADER => $this->headers('POST', $signedPath, $raw),
                CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => max(5, $timeout), CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_FOLLOWLOCATION => false, CURLOPT_POSTFIELDS => $raw,
            ]);
            curl_multi_add_handle($mh, $ch);
            $handles[$i] = $ch;
        }
        do {
            $status = curl_multi_exec($mh, $running);
            if ($running) {
                curl_multi_select($mh, 1.0);
            }
        } while ($running && $status === CURLM_OK);
        $out = [];
        foreach ($handles as $i => $ch) {
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $resp = (string) curl_multi_getcontent($ch);
            $json = json_decode($resp, true);
            $out[$i] = $code > 0 ? ['code' => $code, 'json' => is_array($json) ? $json : [], 'raw' => $resp]
                : ['code' => 0, 'json' => ['status' => 'error', 'code' => 'unreachable', 'message' => curl_error($ch)]];
            curl_multi_remove_handle($mh, $ch);
            curl_close($ch);
        }
        curl_multi_close($mh);

        return $out;
    }

    /**
     * 6.10.3: POST that reads a server-sent-event answer: $onEvent(string $event, array $data) gets each "delta" as it
     * arrives; the "done" event's body is returned like post() would (its http_status as the code). A JSON answer (an
     * older Cloud, a refusal) is returned as it is; a relay hand-off is run like post() does. No retry.
     */
    public function stream(string $path, array $body, callable $onEvent, int $timeout = 90): array
    {
        $raw = (string) json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        $url = $this->baseUrl . '/api/v1/' . ltrim($path, '/');
        $signedPath = (string) parse_url($url, PHP_URL_PATH);
        $buffer = '';
        $all = '';
        $done = null;
        $feed = function (string $chunk) use (&$buffer, &$all, &$done, $onEvent) {
            $all .= $chunk;
            $buffer .= $chunk;
            $buffer = self::parseSse($buffer, function ($event, $data) use (&$done, $onEvent) {
                if ($event === 'done') {
                    $done = $data;
                } else {
                    $onEvent($event, $data);
                }
            });
        };
        if ($this->transport) {
            list($code, $resp) = call_user_func($this->transport, 'POST', $url, $this->headers('POST', $signedPath, $raw), $raw, $timeout);
            $feed((string) $resp);
        } else {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_CUSTOMREQUEST => 'POST', CURLOPT_HTTPHEADER => array_merge($this->headers('POST', $signedPath, $raw), ['Accept: text/event-stream, application/json']),
                CURLOPT_POSTFIELDS => $raw, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => max(5, $timeout), CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_WRITEFUNCTION => function ($ch, $chunk) use ($feed) {
                    $feed($chunk);

                    return strlen($chunk);
                },
            ]);
            curl_exec($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $error = curl_error($ch);
            curl_close($ch);
            if ($code === 0) {
                return ['code' => 0, 'json' => ['status' => 'error', 'code' => 'unreachable', 'message' => (string) $error]];
            }
        }
        if (is_array($done)) {
            $status = (int) ($done['http_status'] ?? 200);
            unset($done['http_status']);

            return $this->relayHandOff(['code' => $status, 'json' => $done], $timeout);
        }
        $json = json_decode($all, true);

        return $this->relayHandOff(['code' => (int) $code, 'json' => is_array($json) ? $json : ['status' => 'error', 'message' => 'Sahdev Cloud ended the answer early.']], $timeout);
    }

    /** Feeds whole server-sent events of $buffer to $each(event, data array); returns what is left (an unfinished event). */
    public static function parseSse(string $buffer, callable $each): string
    {
        $buffer = str_replace("\r\n", "\n", $buffer);
        while (($end = strpos($buffer, "\n\n")) !== false) {
            $block = substr($buffer, 0, $end);
            $buffer = substr($buffer, $end + 2);
            $event = 'message';
            $data = '';
            foreach (explode("\n", $block) as $line) {
                if (strpos($line, 'event:') === 0) {
                    $event = trim(substr($line, 6));
                } elseif (strpos($line, 'data:') === 0) {
                    $data .= ltrim(substr($line, 5));
                }
            }
            $json = json_decode($data, true);
            if (is_array($json)) {
                $each($event, $json);
            }
        }

        return $buffer;
    }

    /** The signed request headers for one call. */
    private function headers(string $method, string $signedPath, string $raw): array
    {
        $ts = (string) time();
        $nonce = bin2hex(random_bytes(16));

        return [
            'Content-Type: application/json',
            'Accept: application/json',
            'X-Sahdev-Key: ' . $this->keyId,
            'X-Sahdev-Domain: ' . $this->domain,
            'X-Sahdev-Instance: ' . $this->instanceId,
            'X-Sahdev-Timestamp: ' . $ts,
            'X-Sahdev-Nonce: ' . $nonce,
            'X-Sahdev-Signature: ' . hash_hmac('sha256', self::canonical($method, $signedPath, $ts, $nonce, $raw), $this->secret),
        ];
    }

    /** PUT / DELETE / POST without relay handling (sync calls). */
    public function request(string $method, string $path, ?array $body, int $timeout = 30): array
    {
        return $this->send(strtoupper($method), $path, $body, $timeout);
    }

    public function get(string $path, int $timeout = 20): array
    {
        return $this->send('GET', $path, null, $timeout);
    }

    /** The exact string the HMAC covers; must match the Cloud's VerifySahdevSignature::canonical(). */
    public static function canonical(string $method, string $path, string $ts, string $nonce, string $body): string
    {
        return implode('|', [strtoupper($method), $path, $ts, $nonce, hash('sha256', $body)]);
    }

    private function send(string $method, string $path, ?array $body, int $timeout, bool $retry = true): array
    {
        $raw = $body === null ? '' : (string) json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        $urlPath = '/api/v1/' . ltrim($path, '/');
        $url = $this->baseUrl . $urlPath;
        $signedPath = (string) parse_url($url, PHP_URL_PATH);

        // One retry, only when the request never reached Cloud (connect/DNS/TLS); a fresh nonce each time.
        // A read timeout is not retried: Cloud may still be running (and charging) the first call.
        for ($attempt = 0; $attempt < ($retry ? 2 : 1); $attempt++) {
            $ts = (string) time();
            $nonce = bin2hex(random_bytes(16));
            $headers = [
                'Content-Type: application/json',
                'Accept: application/json',
                'X-Sahdev-Key: ' . $this->keyId,
                'X-Sahdev-Domain: ' . $this->domain,
                'X-Sahdev-Instance: ' . $this->instanceId,
                'X-Sahdev-Timestamp: ' . $ts,
                'X-Sahdev-Nonce: ' . $nonce,
                'X-Sahdev-Signature: ' . hash_hmac('sha256', self::canonical($method, $signedPath, $ts, $nonce, $raw), $this->secret),
            ];
            $res = $this->transport
                ? call_user_func($this->transport, $method, $url, $headers, $body === null ? null : $raw, $timeout)
                : self::curl($method, $url, $headers, $body === null ? null : $raw, $timeout);
            list($code, $respBody, $error) = $res;
            if ($code > 0) {
                $json = json_decode((string) $respBody, true);

                // raw: the body as sent, for the one binary reply (license/download, ConnectorUpdater).
                return ['code' => (int) $code, 'json' => is_array($json) ? $json : [], 'raw' => (string) $respBody];
            }
            if (!empty($res[3])) {
                break; // sent, then no answer in time
            }
        }

        return ['code' => 0, 'json' => ['status' => 'error', 'code' => 'unreachable', 'message' => (string) $error]];
    }

    /** @return array{0:int,1:string,2:string,3:bool} 3: the connection was made, so the request may have reached Cloud */
    public static function curl(string $method, string $url, array $headers, ?string $body, int $timeout): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => max(5, $timeout),
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_FOLLOWLOCATION => false,
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $resp = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        $sent = (float) curl_getinfo($ch, CURLINFO_PRETRANSFER_TIME) > 0;
        curl_close($ch);

        return [$resp === false ? 0 : $code, $resp === false ? '' : (string) $resp, (string) $error, $sent];
    }

    /** WHMCS SystemURL as configured (may be empty); Cloud calls the console endpoint under it. */
    public static function systemUrl(): string
    {
        $url = '';
        if (class_exists('\WHMCS\Config\Setting')) {
            try {
                $url = (string) (\WHMCS\Config\Setting::getValue('SystemURL') ?: '');
            } catch (\Throwable $e) {
                $url = '';
            }
        }
        if ($url === '' && !empty($GLOBALS['CONFIG']['SystemURL'])) {
            $url = (string) $GLOBALS['CONFIG']['SystemURL'];
        }

        return trim($url);
    }

    /** WHMCS SystemURL host, normalised the way Cloud normalises X-Sahdev-Domain. */
    public static function localDomain(): string
    {
        $url = self::systemUrl();
        $host = strtolower((string) parse_url(strpos($url, '://') === false ? 'http://' . $url : $url, PHP_URL_HOST));

        return preg_replace('/^www\./', '', rtrim($host, '.'));
    }

    /** Stable per-install id, created once and stored in settings. */
    public static function resolveInstanceId($settings): string
    {
        $id = (string) ($settings->cloud_instance_id ?? '');
        if (preg_match('/^[A-Za-z0-9._-]{1,64}$/', $id)) {
            return $id;
        }
        $id = 'whmcs-' . bin2hex(random_bytes(8));
        try {
            Capsule::table('tblsahdevcli_settings')->update(['cloud_instance_id' => $id]);
        } catch (\Throwable $e) {
            // Column not migrated yet: the id is regenerated next time, which only re-registers the install.
        }

        return $id;
    }
}
