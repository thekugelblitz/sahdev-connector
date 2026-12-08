<?php

namespace SahdevCloud\Lib\Cloud;

use SahdevCloud\Lib\AdminPreferences;
use SahdevCloud\Lib\PermissionService;
use WHMCS\Database\Capsule;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

/**
 * One admin header alert for Sahdev Cloud license or balance problems (Cloud mode only), and under it the
 * connector update prompt. Reads the stored token, last error and release info; never calls Cloud, so it
 * costs nothing per page view.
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
    const UPDATE_SNOOZE_KEY = 'cloud_update_snooze_until'; // its own key: hiding the update prompt never hides a balance warning
    const RECHECK_SECONDS = 15; // Check now asks Cloud at most this often; a quicker click shows the last answer

    /** The credit balance in USD from the stored license token (the last heartbeat), or null when it is not known. */
    public static function balance($settings): ?float
    {
        if (!$settings) {
            return null;
        }
        $status = LicenseGuard::status($settings);

        return isset($status['payload']['credit_balance']) ? (float) $status['payload']['credit_balance'] : null;
    }

    /**
     * Check now on a balance banner, also sent when the admin comes back from Add funds: one heartbeat (its signed
     * token carries the balance), then the problem banner as it stands now, '' when the balance is fine.
     *
     * @return array{ok: bool, message: string, html: string}
     */
    public static function checkNow(?int $now = null): array
    {
        $now = $now ?? time();
        $settings = Capsule::table('tblsahdevcli_settings')->first();
        $client = $settings ? CloudClient::fromSettings($settings) : null;
        if (!$client) {
            return ['ok' => false, 'message' => 'Connect this install to Sahdev Cloud first.', 'html' => ''];
        }
        if ($now - (strtotime((string) ($settings->cloud_last_heartbeat ?? '')) ?: 0) >= self::RECHECK_SECONDS) {
            $r = LicenseGuard::activate($client, 'heartbeat');
            if (!$r['ok']) {
                return ['ok' => false, 'message' => $r['message'], 'html' => ''];
            }
            $settings = Capsule::table('tblsahdevcli_settings')->first();
        }

        return ['ok' => true, 'message' => '', 'html' => self::problem($settings, $now)];
    }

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

        // The update prompt shows under any problem banner, never instead of it.
        return self::problem($settings, $now, $snoozedUntil) . self::updateNotice($settings, $now);
    }

    /** The license or balance banner alone ('' when there is none, or a yellow one this admin snoozed). */
    private static function problem($settings, int $now, ?int $snoozedUntil = null): string
    {
        $status = LicenseGuard::status($settings, $now);
        $balance = isset($status['payload']['credit_balance']) ? (float) $status['payload']['credit_balance'] : null;
        $cloud = 'addonmodules.php?module=sahdevcloud&action=sahdev_cloud';
        $addFunds = ['Add funds', BridgePage::cloudUrl('/portal/billing'), true];
        // Asks Cloud for the balance now (ui/cloud-banner.js); the cron asks every few minutes while a balance banner shows.
        $checkNow = ['Check now', '', false, ['check' => true]];
        $banner = null;

        if (!CloudClient::fromSettings($settings)) {
            // The connector has no local AI engine.
            $banner = ['danger', 'fa-plug', 'AI features are off', 'Connect this install to Sahdev Cloud: enter and activate your license. Tickets, live chat and replies keep working.', ['Connect', $cloud, false]];
        } elseif (in_array($status['state'], ['expired', 'not_activated', 'unconfigured'], true)) {
            $banner = ['danger', 'fa-key', 'The Sahdev Cloud license is not active', $status['message'] . ' AI actions may fail until it is fixed; tickets, live chat and replies keep working.', ['Open Sahdev Cloud', $cloud, false]];
        } elseif ($balance !== null && $balance <= 0) {
            $banner = ['danger', 'fa-wallet', 'Sahdev Cloud balance is used up', 'AI actions will fail until you add funds. Tickets, live chat and replies keep working.', $addFunds, $checkNow];
        } elseif ($balance !== null && $balance < self::CRITICAL_USD) {
            $banner = ['danger', 'fa-wallet', 'Sahdev Cloud balance is almost used up', 'Only ' . self::money($status['payload']) . ' left at the last check. Add funds so AI actions keep working.', $addFunds, $checkNow];
        } elseif ($balance !== null && $balance < self::LOW_USD) {
            $banner = ['warning', 'fa-wallet', 'Sahdev Cloud balance is running low', self::money($status['payload']) . ' left at the last check.', $addFunds, $checkNow];
        } elseif (trim((string) ($settings->cloud_last_error ?? '')) !== '') {
            $banner = ['warning', 'fa-cloud', 'The last Sahdev Cloud license check failed', trim((string) $settings->cloud_last_error), ['Open Sahdev Cloud', $cloud, false]];
        }
        if ($banner === null) {
            return '';
        }
        [$level, $icon, $title, $text] = $banner;
        if ($level === 'warning' && ($snoozedUntil ?? self::snoozedUntil(self::SNOOZE_KEY)) > $now) {
            return '';
        }

        return self::box($level, $icon, $title, $text, array_slice($banner, 4), $level === 'warning');
    }

    /**
     * "Sahdev Connector X is ready" for full administrators, from the release the last heartbeat named, with
     * Update now (the Updates card's own update_run, CSRF token included) like Add funds on the balance banner.
     * When this server cannot update itself, How to update opens the Updates card with the zip and the steps.
     *
     * @param int|null $snoozedUntil unix time this admin hid the update prompt until; null reads it from their preferences
     */
    public static function updateNotice($settings, ?int $now = null, ?int $snoozedUntil = null): string
    {
        $u = ConnectorUpdater::check($settings);
        if (!$u['available'] || $u['installed'] === '' || !PermissionService::isSuperAdmin()) {
            return '';
        }
        if (($snoozedUntil ?? self::snoozedUntil(self::UPDATE_SNOOZE_KEY)) > ($now ?? time())) {
            return '';
        }
        $version = (string) $u['latest']['version'];
        $title = 'Sahdev Connector ' . $version . ' is ready';
        $card = 'addonmodules.php?module=sahdevcloud&action=sahdev_cloud#sahdev-updates';
        $byHand = ConnectorUpdater::byHand();
        if ($byHand !== null) {
            return self::box('info', 'fa-download', $title, 'This install runs ' . $u['installed'] . '. ' . $byHand . ' The Updates box has the zip and the steps.', [['How to update', $card, false]], true, 'update');
        }
        $update = ['Update now', $card, false, ['cloud_op' => 'update_run', 'confirm' => 'Update the Sahdev Connector to ' . $version . ' now? It takes a few seconds.']];

        return self::box('info', 'fa-download', $title, 'This install runs ' . $u['installed'] . '. Update now installs it here in a few seconds. The current version is zipped first, so you can go back.', [$update, ['What\'s new', $card, false]], true, 'update');
    }

    /**
     * One banner. Self-contained styles (it sits outside the themed Sahdev pages) and moved into the page
     * content by ui/cloud-banner.js. Snoozable banners post snooze_cloud_banner, Check now refresh_cloud_balance, with the CSRF token.
     *
     * @param string $level warning|danger|info
     * @param array<int,array> $actions [label, url, opens in a new tab, optional POST ['cloud_op' => ..., 'confirm' => ...] or ['check' => true]]
     * @param string $kind '' for problem banners, 'update' for the update prompt (snoozed apart)
     */
    public static function box(string $level, string $icon, string $title, string $text, array $actions = [], bool $snoozable = false, string $kind = ''): string
    {
        $e = function (string $s): string { return htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); };
        $level = in_array($level, ['warning', 'danger', 'info'], true) ? $level : 'warning';
        $token = function_exists('generate_token') ? (string) generate_token('plain') : '';
        $buttons = '';
        $usesToken = $snoozable;
        foreach ($actions as $i => $action) {
            [$label, $url, $newTab] = $action;
            $class = 'sdv-cb-btn' . ($i === 0 ? ' is-primary' : '');
            $post = $action[3] ?? null;
            if (!empty($post['check'])) {
                // Check now: ui/cloud-banner.js posts refresh_cloud_balance with the banner's CSRF token.
                $usesToken = true;
                $buttons .= '<button type="button" class="' . $class . '" data-sdv-cb-check>' . $e($label) . '</button>';
                continue;
            }
            if (is_array($post)) {
                // A POST to a Sahdev page's own handler, with the WHMCS CSRF token; ui/cloud-banner.js asks to confirm.
                $buttons .= '<form method="post" action="' . $e($url) . '" class="sdv-cb-form"' . (isset($post['confirm']) ? ' data-sdv-cb-confirm="' . $e((string) $post['confirm']) . '"' : '') . '>'
                    . '<input type="hidden" name="token" value="' . $e($token) . '">'
                    . '<button type="submit" class="' . $class . '" name="cloud_op" value="' . $e((string) $post['cloud_op']) . '">' . $e($label) . '</button></form>';
                continue;
            }
            $buttons .= '<a class="' . $class . '" href="' . $e($url) . '"' . ($newTab ? ' target="_blank" rel="noopener"' : '') . '>' . $e($label) . '</a>';
        }
        if ($snoozable) {
            $buttons .= '<details class="sdv-cb-snooze"><summary class="sdv-cb-btn">Remind me later</summary><div class="sdv-cb-menu" role="menu">';
            foreach (self::SNOOZE_HOURS as $hours => $label) {
                $buttons .= '<button type="button" role="menuitem" data-sdv-cb-hours="' . (int) $hours . '">' . $e($label) . '</button>';
            }
            $buttons .= '</div></details>';
        }

        return self::assets()
            . '<div class="sdv-cb is-' . $level . '" data-sdv-banner role="' . ($level === 'danger' ? 'alert' : 'status') . '"'
            . ($usesToken ? ' data-sdv-cb-token="' . $e($token) . '"' : '')
            . ($kind !== '' ? ' data-sdv-cb-kind="' . $e($kind) . '"' : '') . '>'
            . '<span class="sdv-cb-icon" aria-hidden="true"><i class="fas ' . $e($icon) . '"></i></span>'
            . '<div class="sdv-cb-text"><strong>' . $e($title) . '</strong> <span>' . $e($text) . '</span></div>'
            . ($buttons !== '' ? '<div class="sdv-cb-actions">' . $buttons . '</div>' : '')
            . '</div>';
    }

    /**
     * Hides yellow banners (or, with $kind 'update', the update prompt) for this admin for one of SNOOZE_HOURS.
     * Returns the end time, or 0 when refused.
     */
    public static function snooze(int $adminId, int $hours, ?int $now = null, string $kind = ''): int
    {
        if ($adminId <= 0 || !isset(self::SNOOZE_HOURS[$hours])) {
            return 0;
        }
        $until = ($now ?? time()) + $hours * 3600;
        $prefs = AdminPreferences::load($adminId);
        $prefs[$kind === 'update' ? self::UPDATE_SNOOZE_KEY : self::SNOOZE_KEY] = $until;
        AdminPreferences::save($adminId, $prefs);

        return $until;
    }

    private static function snoozedUntil(string $key): int
    {
        $adminId = (int) ($_SESSION['adminid'] ?? 0);
        if ($adminId <= 0) {
            return 0;
        }
        try {
            return (int) (AdminPreferences::load($adminId)[$key] ?? 0);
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
