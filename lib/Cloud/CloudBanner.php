<?php

namespace SahdevCloud\Lib\Cloud;

use SahdevCloud\Lib\AdminPreferences;
use SahdevCloud\Lib\PermissionService;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

/**
 * One admin header alert for Sahdev Cloud license or balance problems (Cloud mode only). Reads the
 * stored token and last error; never calls Cloud, so it costs nothing per page view.
 *
 * Yellow (a low balance, a failed check) can be snoozed per admin for a few hours; red (balance under
 * $1, used up, license off, not connected) always shows. ui/cloud-banner.js moves the banner into the
 * page content, because admin themes with a fixed top bar cover anything printed at the top of <body>.
 */
class CloudBanner
{
    /** shortcut: fixed thresholds on the balance at the last heartbeat; make them settings if tenants ask. */
    const LOW_USD = 5;      // yellow under $5
    const CRITICAL_USD = 1; // red under $1
    const SNOOZE_HOURS = [4 => 'For 4 hours', 24 => 'Until tomorrow', 72 => 'For 3 days'];
    const SNOOZE_KEY = 'cloud_banner_snooze_until';

    /** The balance as the workspace sees it: "INR 412.50" (tokens from before currencies show USD). */
    public static function money(array $payload): string
    {
        $currency = isset($payload['currency']) ? (string) $payload['currency'] : 'USD';
        $amount = isset($payload['balance']) ? (float) $payload['balance'] : (float) ($payload['credit_balance'] ?? 0);

        return $currency . ' ' . number_format($amount, 2);
    }

    /**
     * @param int|null $snoozedUntil unix time this admin hid yellow banners until; null reads it from their preferences
     */
    public static function render($settings, ?int $now = null, ?int $snoozedUntil = null): string
    {
        if (!$settings) {
            return '';
        }
        $now = $now ?? time();
        $status = LicenseGuard::status($settings, $now);
        $balance = isset($status['payload']['credit_balance']) ? (float) $status['payload']['credit_balance'] : null;
        $cloud = 'addonmodules.php?module=sahdevcloud&action=sahdev_cloud';
        $addFunds = ['Add funds', BridgePage::cloudUrl('/portal/billing'), true];
        $banner = null;

        if (!CloudClient::fromSettings($settings)) {
            // The connector has no local AI engine.
            $banner = ['danger', 'fa-plug', 'AI features are off', 'Connect this install to Sahdev Cloud: enter and activate your license. Tickets, live chat and replies keep working.', ['Connect', $cloud, false]];
        } elseif (in_array($status['state'], ['expired', 'not_activated', 'unconfigured'], true)) {
            $banner = ['danger', 'fa-key', 'The Sahdev Cloud license is not active', $status['message'] . ' AI actions may fail until it is fixed; tickets, live chat and replies keep working.', ['Open Sahdev Cloud', $cloud, false]];
        } elseif ($balance !== null && $balance <= 0) {
            $banner = ['danger', 'fa-wallet', 'Sahdev Cloud balance is used up', 'AI actions will fail until you add funds. Tickets, live chat and replies keep working.', $addFunds];
        } elseif ($balance !== null && $balance < self::CRITICAL_USD) {
            $banner = ['danger', 'fa-wallet', 'Sahdev Cloud balance is almost used up', 'Only ' . self::money($status['payload']) . ' left at the last check. Add funds so AI actions keep working.', $addFunds];
        } elseif ($balance !== null && $balance < self::LOW_USD) {
            $banner = ['warning', 'fa-wallet', 'Sahdev Cloud balance is running low', self::money($status['payload']) . ' left at the last check.', $addFunds];
        } elseif (trim((string) ($settings->cloud_last_error ?? '')) !== '') {
            $banner = ['warning', 'fa-cloud', 'The last Sahdev Cloud license check failed', trim((string) $settings->cloud_last_error), ['Open Sahdev Cloud', $cloud, false]];
        }
        if ($banner === null) {
            return self::updateNotice($settings);
        }
        [$level, $icon, $title, $text, $action] = $banner;
        if ($level === 'warning' && ($snoozedUntil ?? self::snoozedUntil()) > $now) {
            return self::updateNotice($settings);
        }

        return self::box($level, $icon, $title, $text, [$action], $level === 'warning');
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

        return self::box('info', 'fa-download', 'Update ready', $text, [['See what\'s new', 'addonmodules.php?module=sahdevcloud&action=sahdev_cloud#sahdev-updates', false]]);
    }

    /**
     * One banner. Self-contained styles (it sits outside the themed Sahdev pages) and moved into the page
     * content by ui/cloud-banner.js. Snoozable banners post snooze_cloud_banner with the CSRF token.
     *
     * @param string $level warning|danger|info
     * @param array<int,array{0:string,1:string,2:bool}> $actions [label, url, opens in a new tab]
     */
    public static function box(string $level, string $icon, string $title, string $text, array $actions = [], bool $snoozable = false): string
    {
        $e = function (string $s): string { return htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); };
        $level = in_array($level, ['warning', 'danger', 'info'], true) ? $level : 'warning';
        $buttons = '';
        foreach ($actions as $i => [$label, $url, $newTab]) {
            $buttons .= '<a class="sdv-cb-btn' . ($i === 0 ? ' is-primary' : '') . '" href="' . $e($url) . '"' . ($newTab ? ' target="_blank" rel="noopener"' : '') . '>' . $e($label) . '</a>';
        }
        if ($snoozable) {
            $buttons .= '<details class="sdv-cb-snooze"><summary class="sdv-cb-btn">Remind me later</summary><div class="sdv-cb-menu" role="menu">';
            foreach (self::SNOOZE_HOURS as $hours => $label) {
                $buttons .= '<button type="button" role="menuitem" data-sdv-cb-hours="' . (int) $hours . '">' . $e($label) . '</button>';
            }
            $buttons .= '</div></details>';
        }
        $token = function_exists('generate_token') ? (string) generate_token('plain') : '';

        return self::assets()
            . '<div class="sdv-cb is-' . $level . '" data-sdv-banner role="' . ($level === 'danger' ? 'alert' : 'status') . '"'
            . ($snoozable ? ' data-sdv-cb-token="' . $e($token) . '"' : '') . '>'
            . '<span class="sdv-cb-icon" aria-hidden="true"><i class="fas ' . $e($icon) . '"></i></span>'
            . '<div class="sdv-cb-text"><strong>' . $e($title) . '</strong> <span>' . $e($text) . '</span></div>'
            . ($buttons !== '' ? '<div class="sdv-cb-actions">' . $buttons . '</div>' : '')
            . '</div>';
    }

    /** Hides yellow banners for this admin for one of SNOOZE_HOURS. Returns the end time, or 0 when refused. */
    public static function snooze(int $adminId, int $hours, ?int $now = null): int
    {
        if ($adminId <= 0 || !isset(self::SNOOZE_HOURS[$hours])) {
            return 0;
        }
        $until = ($now ?? time()) + $hours * 3600;
        $prefs = AdminPreferences::load($adminId);
        $prefs[self::SNOOZE_KEY] = $until;
        AdminPreferences::save($adminId, $prefs);

        return $until;
    }

    private static function snoozedUntil(): int
    {
        $adminId = (int) ($_SESSION['adminid'] ?? 0);
        if ($adminId <= 0) {
            return 0;
        }
        try {
            return (int) (AdminPreferences::load($adminId)[self::SNOOZE_KEY] ?? 0);
        } catch (\Throwable $e) {
            return 0; // never hide a banner because preferences could not be read
        }
    }

    private static function assets(): string
    {
        static $done = false;
        if ($done) {
            return '';
        }
        $done = true;
        $ui = dirname(__DIR__, 2) . '/ui/';

        return '<style>' . @file_get_contents($ui . 'cloud-banner.css') . '</style>'
            . '<script>' . @file_get_contents($ui . 'cloud-banner.js') . '</script>';
    }
}
