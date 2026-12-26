<?php

namespace SahdevCloud\Lib;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

require_once __DIR__ . '/Abis.php';
require_once __DIR__ . '/AbisCopy.php';
require_once __DIR__ . '/AbisDb.php';
require_once __DIR__ . '/AbisGuard.php';
require_once __DIR__ . '/AbisFacts.php';
require_once __DIR__ . '/AbisCards.php';
require_once __DIR__ . '/AbisAsk.php';
require_once __DIR__ . '/AbisDrafts.php';
require_once __DIR__ . '/AbisSim.php';

/**
 * Advance Business Intelligence Suite: the WHMCS page Workspace > Intelligence Suite (ui/abis.js draws it) and
 * its ajax.php action "abis". The size check is free; everything else needs the add-on (Abis::unlocked).
 */
final class AbisPage
{
    /** Operations that set up, pay or remove: they need the Manage Settings permission as well. */
    const MANAGE = ['db_create', 'db_connect', 'db_same', 'remove', 'settings_save', 'approve', 'recopy', 'forget_client'];
    /** Operations that work without the add-on. */
    const FREE = ['status', 'size'];

    const LOCKED = ['feature' => 'abis', 'title' => 'Advance Business Intelligence Suite',
        'text' => 'A warehouse beside your WHMCS: a one-way copy of clients, services, invoices and tickets that Sahdev can study without touching WHMCS.',
        'points' => ['Dashboards on your whole history', 'Ask anything in your own words', 'AI reads every ticket once and remembers how it was solved', 'Drafts for articles, predefined replies and blog posts', 'What-if: prices, churn and staffing']];

    public static function mayUse(int $adminId): bool
    {
        return $adminId > 0 && PermissionService::hasPermission($adminId, PermissionService::PERM_METRICS_VIEW);
    }

    public static function mayManage(int $adminId): bool
    {
        return self::mayUse($adminId) && PermissionService::hasPermission($adminId, PermissionService::PERM_SETTINGS_MANAGE);
    }

    /** ajax.php (action "abis"). The caller has checked the session, the token and the View permission. */
    public static function ajax(array $in, int $adminId): array
    {
        $op = (string) ($in['op'] ?? 'status');
        if (in_array($op, self::MANAGE, true) && !self::mayManage($adminId)) {
            return ['status' => 'error', 'code' => 'forbidden', 'message' => 'Your admin role needs the Manage Settings permission for this.'];
        }
        try {
            Abis::ensureSchema();
            if (!in_array($op, self::FREE, true) && !Abis::unlocked()) {
                return ['status' => 'success', 'v' => 1, 'locked' => self::LOCKED];
            }
            if (!in_array($op, array_merge(self::FREE, ['db_create', 'db_connect', 'db_same', 'settings_save']), true) && Abis::db() === null) {
                return ['status' => 'error', 'code' => 'no_warehouse', 'message' => 'Set up the warehouse first, on the Overview tab.'];
            }

            return self::op($op, $in, $adminId) + ['v' => 1];
        } catch (\Throwable $e) {
            ModuleLogger::warning('Abis.page', $op . ': ' . $e->getMessage(), null);

            return ['status' => 'error', 'code' => 'failed', 'message' => 'This could not be done just now. Try again in a minute.'];
        }
    }

    private static function text(array $in, string $key): string
    {
        // WHMCS escapes request text; the page sends plain text.
        return html_entity_decode((string) ($in[$key] ?? ''), ENT_QUOTES, 'UTF-8');
    }

    private static function op(string $op, array $in, int $adminId): array
    {
        switch ($op) {
            case 'status':
                return self::status($adminId);
            case 'size':
                return ['status' => 'success', 'size' => AbisDb::size(), 'usage' => AbisCards::usage()];
            case 'db_create':
                return self::after(AbisDb::create(trim(self::text($in, 'name'))), $adminId);
            case 'db_connect':
                return self::after(AbisDb::connect(trim(self::text($in, 'name'))), $adminId);
            case 'db_same':
                return self::after(AbisDb::same(), $adminId);
            case 'remove':
                return self::after(AbisDb::remove(), $adminId);
            case 'settings_save':
                $values = json_decode(self::text($in, 'values'), true);
                Abis::saveSettings(is_array($values) ? $values : []);

                return self::status($adminId);
            case 'copy':
                // The page calls this again and again while a copy is running, so the owner can watch the first one.
                return ['status' => 'success', 'copy' => AbisCopy::tick(12), 'tables' => AbisCopy::counts()];
            case 'recopy':
                return ['status' => 'success', 'copy' => AbisCopy::tick(8, true), 'tables' => AbisCopy::counts()];
            case 'dash':
                return ['status' => 'success', 'dash' => AbisFacts::dashboards(), 'copy' => AbisCopy::state()];
            case 'quote':
                return AbisCards::quote();
            case 'approve':
                return AbisCards::approve((float) ($in['usd'] ?? 0), $adminId);
            case 'ask':
                return AbisAsk::ask(self::text($in, 'q'), $adminId);
            case 'topics':
                return ['status' => 'success', 'topics' => AbisDrafts::topics(), 'kinds' => AbisDrafts::KINDS];
            case 'draft':
                return AbisDrafts::draft(self::text($in, 'topic'), (string) ($in['as'] ?? ''));
            case 'sim':
                $params = json_decode(self::text($in, 'params'), true);

                return AbisSim::run((string) ($in['what'] ?? ''), is_array($params) ? $params : []) + ['products' => AbisSim::products()];
            case 'forget_client':
                return ['status' => 'success', 'removed' => AbisCopy::forgetClient((int) ($in['client'] ?? 0))];
        }

        return ['status' => 'error', 'code' => 'bad_request', 'message' => 'Unknown operation.'];
    }

    private static function after(array $answer, int $adminId): array
    {
        return $answer['status'] === 'success' ? self::status($adminId) : $answer;
    }

    /** Everything the Overview needs in one answer. */
    private static function status(int $adminId): array
    {
        $db = Abis::db();
        $out = [
            'status' => 'success',
            'unlocked' => Abis::unlocked(),
            'locked' => Abis::unlocked() ? null : self::LOCKED,
            'can_manage' => self::mayManage($adminId),
            'warehouse' => $db === null ? null : ['route' => $db['route'], 'name' => $db['route'] === 'own' ? $db['name'] : ''],
            'suggest' => AbisDb::suggest(),
            'settings' => Abis::settings(),
            'ranges' => Abis::RANGES,
            'examples' => AbisAsk::EXAMPLES,
        ];
        if ($db !== null && $out['unlocked']) {
            $out['copy'] = AbisCopy::state();
            $out['tables'] = AbisCopy::counts();
            $out['reading'] = AbisCards::state();
        }

        return $out;
    }

    /** The page: an empty shell with the status inside it, so the first paint needs no extra request. */
    public static function render(int $adminId): string
    {
        $config = json_encode([
            'ajaxUrl' => '../modules/addons/sahdevcloud/ajax.php',
            'token' => function_exists('generate_token') ? generate_token('plain') : '',
            'status' => self::ajax(['op' => 'status'], $adminId),
            'addonsUrl' => class_exists(__NAMESPACE__ . '\Cloud\BridgePage') ? Cloud\BridgePage::cloudUrl('/portal/addons') : '',
        ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        $ui = dirname(__DIR__) . '/ui/';

        // The Business page's stylesheet is the house style for report pages; abis.css only adds what is new here.
        return '<style>' . file_get_contents($ui . 'business.css') . file_get_contents($ui . 'abis.css') . '</style>'
            . '<div class="sdbi sdab" id="sdab-root"><noscript>This page needs JavaScript.</noscript></div>'
            . '<script>window.sahdevCloudAbisConfig=' . $config . ';' . file_get_contents($ui . 'abis.js') . '</script>';
    }
}
