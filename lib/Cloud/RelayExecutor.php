<?php

namespace SahdevCloud\Lib\Cloud;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

use WHMCS\Database\Capsule;

/**
 * Runs a Cloud relay_request against a private endpoint (LM Studio) that only this WHMCS server can
 * reach, and returns the raw outcome for relay/{id}/complete. Cloud parses it with the ported
 * LMStudioAIProvider, so behaviour matches v5's server-side LM Studio path.
 *
 * The connector never calls a host Cloud names unless an admin configured it here: the target must
 * be the host:port of a local LM Studio provider or listed in cloud_relay_hosts.
 */
class RelayExecutor
{
    const MAX_BODY_BYTES = 5000000;

    /** @return array{ok:bool,http_code:int,body:?string,error:?string} */
    public static function execute(array $http, array $allowedHosts, int $timeout, ?callable $transport = null): array
    {
        $url = (string) ($http['url'] ?? '');
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        if (!in_array($scheme, ['http', 'https'], true) || ($http['method'] ?? 'POST') !== 'POST') {
            return ['ok' => false, 'http_code' => 0, 'body' => null, 'error' => 'Relay refused: unsupported request.'];
        }
        if (!in_array(self::hostKey($url), $allowedHosts, true)) {
            return ['ok' => false, 'http_code' => 0, 'body' => null, 'error' => 'Relay refused: ' . self::hostKey($url) . ' is not an allowed relay host on this WHMCS. Add it under Sahdev Cloud > Relay hosts.'];
        }
        $headers = array_values(array_filter((array) ($http['headers'] ?? []), function ($h) {
            // Only what an OpenAI-compatible endpoint needs; nothing that could steer the request elsewhere.
            return is_string($h) && preg_match('/^(Content-Type|Authorization):/i', $h) && strpbrk($h, "\r\n") === false;
        }));
        list($code, $body, $error) = $transport
            ? call_user_func($transport, 'POST', $url, $headers, (string) ($http['body'] ?? ''), $timeout)
            : CloudClient::curl('POST', $url, $headers, (string) ($http['body'] ?? ''), $timeout);

        if ($code <= 0) {
            return ['ok' => false, 'http_code' => 0, 'body' => null, 'error' => $error !== '' ? $error : 'No response from the relay endpoint.'];
        }

        return ['ok' => true, 'http_code' => (int) $code, 'body' => substr((string) $body, 0, self::MAX_BODY_BYTES), 'error' => null];
    }

    /** host:port (default ports filled in), lower-case. */
    public static function hostKey(string $url): string
    {
        $parts = parse_url($url);
        $host = strtolower((string) ($parts['host'] ?? ''));
        $port = isset($parts['port']) ? (int) $parts['port'] : ((($parts['scheme'] ?? '') === 'https') ? 443 : 80);

        return $host . ':' . $port;
    }

    /** Local LM Studio providers plus the cloud_relay_hosts setting (comma/space separated host:port or URLs). */
    public static function allowedHosts($settings): array
    {
        $hosts = [];
        try {
            foreach (Capsule::table('tblsahdevcli_providers')->where('provider_type', 'lmstudio')->pluck('api_url') as $url) {
                if ((string) $url !== '') {
                    $hosts[] = self::hostKey(strpos($url, '://') === false ? 'http://' . $url : $url);
                }
            }
        } catch (\Throwable $e) {
            // No providers table: only the explicit list applies.
        }
        foreach (preg_split('/[\s,]+/', (string) ($settings->cloud_relay_hosts ?? ''), -1, PREG_SPLIT_NO_EMPTY) as $entry) {
            $hosts[] = self::hostKey(strpos($entry, '://') === false ? 'http://' . $entry : $entry);
        }

        return array_values(array_unique($hosts));
    }
}
