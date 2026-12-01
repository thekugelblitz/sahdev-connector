<?php

namespace SahdevCloud\Lib\Cloud;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

/** Cloud error responses -> the friendly text staff see in the existing {"status":"error","message":…} shape. */
class CloudErrorMapper
{
    public static function message(int $httpCode, array $json): string
    {
        $code = (string) ($json['code'] ?? '');
        $cloudMessage = trim((string) ($json['message'] ?? ''));

        if ($httpCode === 0) {
            return 'Sahdev Cloud is unreachable right now. Ticket tools, live chat and replies keep working; try the AI action again shortly.';
        }
        if ($httpCode === 402 || $code === 'insufficient_credits') {
            return 'Your Sahdev Cloud balance is too low. Add funds in the Sahdev portal to continue using AI.';
        }
        if ($code === 'rate_limited' || $httpCode === 429) {
            return 'Sahdev Cloud is receiving too many requests from your account. Please wait a moment and try again.';
        }
        if ($code === 'domain_not_allowed') {
            return 'This WHMCS domain is not allowed for your Sahdev license. Add it in the Sahdev portal under Licenses.';
        }
        if ($code === 'license_inactive') {
            return 'Your Sahdev license is suspended, revoked or expired. Contact your Sahdev provider.';
        }
        if ($code === 'clock_skew') {
            return 'This server clock differs from Sahdev Cloud by more than five minutes. Fix the server time (NTP) and retry.';
        }
        if (in_array($code, ['unknown_key', 'bad_signature', 'bad_auth_headers', 'replayed_nonce'], true)) {
            return 'Sahdev Cloud did not accept this license key and secret. Re-enter them on the Sahdev Cloud page.';
        }
        if ($code === 'no_route') {
            return 'No AI provider is set up for this task in Sahdev Cloud. Add a task route in the Sahdev portal.';
        }
        // Task-level errors already carry v5 wording (for example "Draft text is empty.").
        if (($cloudMessage !== '' && $httpCode < 500) || in_array($code, ['provider_error', 'empty_result', 'provider_blocked', 'provider_misconfigured', 'tools_unavailable', 'push_unavailable'], true)) {
            return $cloudMessage !== '' ? $cloudMessage : 'The AI provider failed to answer.';
        }

        return 'Sahdev Cloud could not complete the request (HTTP ' . $httpCode . '). Please try again.';
    }
}
