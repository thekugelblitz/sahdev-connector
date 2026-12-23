<?php

namespace SahdevCloud\Lib;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

use WHMCS\Database\Capsule;

require_once __DIR__ . '/Bi.php';
require_once __DIR__ . '/BiSnapshot.php';
require_once __DIR__ . '/BiReports.php';
require_once __DIR__ . '/BiRevenue.php';
require_once __DIR__ . '/BiFindings.php';
require_once __DIR__ . '/BiChecks.php';

/**
 * Business reports: the WHMCS page Workspace > Business (ui/business.js draws it), its ajax.php action "business",
 * and the same operations for the Sahdev Cloud portal (ConsoleGateway bi_read / bi_write), which only shows
 * what this answers. The answers are the "report v1" format of docs/saas/contracts/business.md.
 */
final class BiPage
{
    const READS = ['catalog', 'report', 'findings'];
    const WRITES = ['finding_set', 'refresh', 'draft'];

    public static function mayUse(int $adminId): bool
    {
        return $adminId > 0 && PermissionService::hasPermission($adminId, PermissionService::PERM_METRICS_VIEW);
    }

    /** Thresholds of the checks are settings of the module. */
    public static function mayManage(int $adminId): bool
    {
        return self::mayUse($adminId) && PermissionService::hasPermission($adminId, PermissionService::PERM_SETTINGS_MANAGE);
    }

    /** ajax.php (action "business"): the page's operations. The caller has checked the session, the token and the permission. */
    public static function ajax(array $in, int $adminId): array
    {
        $op = (string) ($in['op'] ?? 'catalog');
        if ($op === 'settings' || $op === 'settings_save') {
            if (!self::mayManage($adminId)) {
                return ['status' => 'error', 'code' => 'forbidden', 'message' => 'Your admin role needs the Manage Settings permission to change these.'];
            }
            if ($op === 'settings_save') {
                $values = json_decode(html_entity_decode((string) ($in['values'] ?? ''), ENT_QUOTES, 'UTF-8'), true);
                Bi::saveSettings(is_array($values) ? $values : []);
            }

            return ['status' => 'success', 'v' => 1, 'settings' => Bi::settings(), 'client_groups' => self::clientGroups()];
        }
        // 6.10.29: what things cost is the owner's own figure, typed on this WHMCS only.
        if ($op === 'costs' || $op === 'costs_save') {
            if (!self::mayManage($adminId)) {
                return ['status' => 'error', 'code' => 'forbidden', 'message' => 'Your admin role needs the Manage Settings permission to see and change costs.'];
            }
            if (!Bi::unlocked()) {
                return ['status' => 'success', 'v' => 1, 'locked' => BiReports::LOCKED_PROFIT];
            }
            try {
                Bi::ensureSchema();
                if ($op === 'costs_save') {
                    $rows = json_decode(html_entity_decode((string) ($in['rows'] ?? ''), ENT_QUOTES, 'UTF-8'), true);

                    return BiProfit::saveCosts(is_array($rows) ? $rows : [], $adminId);
                }

                return BiProfit::costs();
            } catch (\Throwable $e) {
                ModuleLogger::warning('Bi.page', $op . ': ' . $e->getMessage(), null);

                return ['status' => 'error', 'code' => 'failed', 'message' => 'The costs could not be read or saved just now. Try again in a minute.'];
            }
        }
        // 6.10.30: the owner's goals and chart notes, typed on this WHMCS only.
        if ($op === 'goals' || $op === 'goals_save') {
            if (!self::mayManage($adminId)) {
                return ['status' => 'error', 'code' => 'forbidden', 'message' => 'Your admin role needs the Manage Settings permission to see and change goals.'];
            }
            if (!Bi::unlocked()) {
                return ['status' => 'success', 'v' => 1, 'locked' => BiReports::LOCKED_ASK];
            }
            try {
                Bi::ensureSchema();
                if ($op === 'goals_save') {
                    $values = json_decode(html_entity_decode((string) ($in['values'] ?? ''), ENT_QUOTES, 'UTF-8'), true);

                    return BiGoals::save(is_array($values) ? $values : [], $adminId);
                }

                return BiGoals::screen();
            } catch (\Throwable $e) {
                ModuleLogger::warning('Bi.page', $op . ': ' . $e->getMessage(), null);

                return ['status' => 'error', 'code' => 'failed', 'message' => 'The goals could not be read or saved just now. Try again in a minute.'];
            }
        }
        // WHMCS has HTML-escaped every posted value: text and JSON are turned back before use.
        foreach (['params', 'note'] as $field) {
            if (isset($in[$field]) && is_string($in[$field])) {
                $in[$field] = html_entity_decode($in[$field], ENT_QUOTES, 'UTF-8');
            }
        }
        $answer = self::op($op, $in, $adminId);
        if ($op === 'catalog' && ($answer['status'] ?? '') === 'success') {
            $answer['can_manage'] = self::mayManage($adminId);
        }

        return $answer;
    }

    /**
     * The staff app (6.10.30, actions mobile_bi and mobile_bi_write): the same operations with the admin's staff
     * token. MobileAccess has checked the role and, for writes, the method. The app sends a JSON body, so values
     * arrive as typed.
     */
    public static function mobile(string $action, int $adminId, array $in): array
    {
        $op = (string) ($in['op'] ?? ($action === 'mobile_bi' ? 'catalog' : ''));
        if (!in_array($op, $action === 'mobile_bi' ? self::READS : ['finding_set', 'draft'], true)) {
            return ['status' => 'error', 'error_code' => 'bad_request', 'message' => 'Unknown business operation.'];
        }
        // The app posts form fields, which WHMCS has HTML-escaped: text and JSON are turned back before use, as on the page.
        foreach (['params', 'note'] as $field) {
            if (isset($in[$field]) && is_string($in[$field])) {
                $in[$field] = html_entity_decode($in[$field], ENT_QUOTES, 'UTF-8');
            }
        }
        $answer = self::op($op, $in, $adminId);
        if (($answer['status'] ?? '') !== 'success') {
            return $answer + ['error_code' => (string) ($answer['code'] ?? 'failed')];
        }
        if ($op === 'catalog') {
            // Links in the answers are relative to the WHMCS admin area: the app puts this in front.
            $answer['admin_url'] = Cloud\ConsoleGateway::adminUrl();
        }

        return $answer;
    }

    /**
     * One operation, for the page and for the portal alike.
     *
     * @param array $in the request: view, currency, period, key, params, group, state, page, per_page, id, note
     */
    public static function op(string $op, array $in, int $adminId): array
    {
        try {
            Bi::ensureSchema();
            switch ($op) {
                case 'catalog':
                    return BiReports::catalog();
                case 'report':
                    return BiReports::run((string) ($in['key'] ?? ''), $in);
                case 'findings':
                    return Bi::unlocked() ? BiFindings::listFor($in) : self::locked((string) ($in['scope'] ?? ''));
                case 'finding_set':
                    return Bi::unlocked()
                        ? BiFindings::set((int) ($in['id'] ?? 0), (string) ($in['state'] ?? ''), (string) ($in['note'] ?? ''), $adminId)
                        : self::locked();
                case 'draft':
                    // 6.10.26: a message for one finding, written by AI on Sahdev Cloud. Nothing is sent or saved.
                    if (isset($in['report']) && !isset($in['id'])) {
                        // 6.10.29: a report's own draft (the price notice of the price rise plan).
                        $params = $in['params'] ?? [];
                        $params = is_string($params) ? json_decode($params, true) : $params;

                        return Bi::unlocked() ? BiAi::draftReport((string) $in['report'], is_array($params) ? $params : []) : self::locked('profit');
                    }

                    return Bi::unlocked() ? BiAi::draft((int) ($in['id'] ?? 0)) : self::locked('clients');
                case 'refresh':
                    return ['status' => 'success', 'v' => 1] + BiSnapshot::refresh(15, !empty($in['start']));
            }
        } catch (\Throwable $e) {
            ModuleLogger::warning('Bi.page', $op . ': ' . $e->getMessage(), null);

            return ['status' => 'error', 'code' => 'failed', 'message' => 'This could not be worked out just now. Try again in a minute.'];
        }

        return ['status' => 'error', 'code' => 'bad_request', 'message' => 'Unknown operation.'];
    }

    private static function locked(string $scope = ''): array
    {
        return ['status' => 'success', 'v' => 1, 'locked' => BiReports::lockedFor($scope)];
    }

    /** @return array<int, array{id:int,name:string}> */
    private static function clientGroups(): array
    {
        $out = [];
        try {
            foreach (Capsule::table('tblclientgroups')->orderBy('groupname')->get(['id', 'groupname']) as $g) {
                $out[] = ['id' => (int) $g->id, 'name' => (string) $g->groupname];
            }
        } catch (\Throwable $e) {
            // No client groups table: nothing to choose.
        }

        return $out;
    }

    /** The page: an empty shell with the catalogue inside it, so the first paint needs no extra request. */
    public static function render(int $adminId): string
    {
        $catalog = self::ajax(['op' => 'catalog'], $adminId);
        $config = json_encode([
            'ajaxUrl' => '../modules/addons/sahdevcloud/ajax.php',
            'token' => function_exists('generate_token') ? generate_token('plain') : '',
            'catalog' => $catalog,
            'addonsUrl' => class_exists(__NAMESPACE__ . '\Cloud\BridgePage') ? Cloud\BridgePage::cloudUrl('/portal/addons') : '',
            'copilotUrl' => 'addonmodules.php?module=sahdevcloud&action=admin_copilot',
        ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        $ui = dirname(__DIR__) . '/ui/';

        return '<style>' . file_get_contents($ui . 'business.css') . '</style>'
            . '<div class="sdbi" id="sdbi-root"><noscript>The Business page needs JavaScript.</noscript></div>'
            . '<script>window.sahdevCloudBusinessConfig=' . $config . ';' . file_get_contents($ui . 'business-charts.js') . file_get_contents($ui . 'business.js') . '</script>';
    }
}
