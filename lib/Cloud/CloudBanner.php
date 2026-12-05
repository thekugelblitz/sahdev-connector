<?php

namespace SahdevCloud\Lib\Cloud;

use SahdevCloud\Lib\PermissionService;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

/**
 * One admin header alert for Sahdev Cloud license or balance problems (Cloud mode only). Reads the
 * stored token and last error; never calls Cloud, so it costs nothing per page view.
 */
class CloudBanner
{
    /** shortcut: fixed threshold on the balance at the last heartbeat; make it a setting if tenants ask. */
    const LOW_USD = 5; // warn when the balance is under $5

    /** The balance as the workspace sees it: "INR 412.50" (tokens from before currencies show USD). */
    public static function money(array $payload): string
    {
        $currency = isset($payload['currency']) ? (string) $payload['currency'] : 'USD';
        $amount = isset($payload['balance']) ? (float) $payload['balance'] : (float) ($payload['credit_balance'] ?? 0);

        return $currency . ' ' . number_format($amount, 2);
    }

    public static function render($settings, ?int $now = null): string
    {
        if (!$settings) {
            return '';
        }
        $status = LicenseGuard::status($settings, $now);
        $balance = isset($status['payload']['credit_balance']) ? (float) $status['payload']['credit_balance'] : null;
        $message = null;
        $level = 'warning';

        if (!CloudClient::fromSettings($settings)) {
            // The connector has no local AI engine.
            $message = 'AI features are off until this install is connected to Sahdev Cloud: enter and activate your license. Tickets, live chat and replies keep working.';
            $level = 'danger';
        } elseif (in_array($status['state'], ['expired', 'not_activated', 'unconfigured'], true)) {
            $message = 'The Sahdev Cloud license is not active: ' . $status['message'] . ' AI actions may fail until it is fixed; tickets, live chat and replies keep working.';
            $level = 'danger';
        } elseif ($balance !== null && $balance <= 0) {
            $message = 'Your Sahdev Cloud balance is used up, so AI actions will fail. Add funds in the Sahdev portal.';
            $level = 'danger';
        } elseif ($balance !== null && $balance < self::LOW_USD) {
            $message = 'Your Sahdev Cloud balance is running low (' . self::money($status['payload']) . ' left at the last check).';
        } elseif (trim((string) ($settings->cloud_last_error ?? '')) !== '') {
            $message = 'Last Sahdev Cloud license check failed: ' . trim((string) $settings->cloud_last_error);
        }
        if ($message === null) {
            return self::updateNotice($settings);
        }
        $color = $level === 'danger' ? '#c0392b' : '#f39c12';

        return '<div class="alert alert-' . $level . ' sahdev-cloud-alert" role="status" style="margin: 15px 20px 5px 20px; padding: 10px 15px; border-left: 5px solid ' . $color . '; font-size: 13px;">'
            . '<div style="display:flex; align-items:center; justify-content:space-between; gap:12px;">'
            . '<span><i class="fas fa-cloud" style="margin-right:8px;" aria-hidden="true"></i> <strong>Sahdev Cloud:</strong> ' . htmlspecialchars($message, ENT_QUOTES, 'UTF-8') . '</span>'
            . '<a href="addonmodules.php?module=sahdevcloud&amp;action=sahdev_cloud" class="btn btn-xs btn-' . $level . '" style="font-weight:600; text-transform:uppercase; font-size:10px;">Open Sahdev Cloud</a>'
            . '</div></div>';
    }

    /**
     * "Connector X is ready" for full administrators, from the release the last heartbeat named.
     * Lowest priority: render() shows it only when nothing is wrong.
     */
    public static function updateNotice($settings): string
    {
        $u = ConnectorUpdater::check($settings);
        if (!$u['available'] || $u['installed'] === '' || !PermissionService::isSuperAdmin()) {
            return '';
        }
        $text = 'Sahdev Connector ' . $u['latest']['version'] . ' is ready (this install runs ' . $u['installed'] . '). One click installs it; the current version is backed up first.';

        return '<div class="alert alert-info sahdev-cloud-alert" role="status" style="margin: 15px 20px 5px 20px; padding: 10px 15px; border-left: 5px solid #2980b9; font-size: 13px;">'
            . '<div style="display:flex; align-items:center; justify-content:space-between; gap:12px;">'
            . '<span><i class="fas fa-download" style="margin-right:8px;" aria-hidden="true"></i> <strong>Update ready:</strong> ' . htmlspecialchars($text, ENT_QUOTES, 'UTF-8') . '</span>'
            . '<a href="addonmodules.php?module=sahdevcloud&amp;action=sahdev_cloud#sahdev-updates" class="btn btn-xs btn-info" style="font-weight:600; text-transform:uppercase; font-size:10px;">See what\'s new</a>'
            . '</div></div>';
    }
}
