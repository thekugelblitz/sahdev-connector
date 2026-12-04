<?php

namespace SahdevCloud\Lib\Cloud;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

use SahdevCloud\Lib\DiagnosticPolicy;
use SahdevCloud\Lib\PermissionService;
use SahdevCloud\Lib\ProviderPicker;
use WHMCS\Database\Capsule;

/**
 * The connector's settings page (addonmodules.php?module=sahdevcloud, action "settings"). Sahdev Cloud
 * owns the AI settings, prompts, intents, runbooks, providers and billing; WHMCS keeps only the model
 * for each AI task (saved here, pushed to Cloud as routes by the page wrapper in sahdevcloud_output)
 * and the few install settings Cloud does not hold.
 */
class BridgePage
{
    const DEFAULT_CLOUD_URL = 'https://sahdev.fivecron.com';

    /** Cloud task => [label, primary column, fallback column or null]. Map tasks live in task_provider_map. */
    const TASKS = [
        'default'            => ['Default (every task without its own model)', 'primary_provider_id', 'fallback_provider_id'],
        'ticket_reply'       => ['Ticket analysis & reply', 'map', null],
        'summarizer'         => ['Summarizer', 'map', null],
        'historical_context' => ['Historical client context', 'map', null],
        'rewrite_reply'      => ['Rewrite / polish draft', 'map', null],
        'quality_score'      => ['Quality score', 'map', null],
        'canned_template'    => ['Canned template generator', 'map', null],
        'cron_insights'      => ['Cron insights (batch)', 'map', null],
        'autopilot'          => ['Autopilot auto-reply', 'map', null],
        'copilot'            => ['Admin Ops Copilot', 'copilot_primary_provider_id', 'copilot_fallback_provider_id'],
        'client_chat'        => ['Client live chat', 'client_chat_provider_id', 'client_chat_fallback_provider_id'],
        'planner'            => ['Diagnostics planner', 'planner_provider', 'planner_fallback'],
    ];

    /** Install settings Sahdev Cloud does not hold yet: column => label. */
    const LOCAL_FLAGS = [
        'scrub_emails'               => 'Scrub email addresses before AI processing',
        'scrub_cc'                   => 'Scrub card numbers before AI processing',
        'scrub_ips'                  => 'Scrub IP addresses before AI processing',
        'scrub_passwords'            => 'Scrub passwords before AI processing',
        'context_enrichment_hosting' => 'Account Context 360: include hosting and server suspend status',
    ];

    /** Pages that moved to Sahdev Cloud: label => portal path. */
    const CLOUD_LINKS = [
        'AI models and prices'   => '/portal/models',
        'AI settings'            => '/portal/sahdev/settings/settings',
        'Prompts & personas'     => '/portal/sahdev/knowledge/prompt_manager',
        'Intents & actions'      => '/portal/sahdev/knowledge/intents',
        'Runbook'                => '/portal/sahdev/runbook/runbook',
        'Updates & offers'       => '/portal/sahdev/runbook/updates',
        'Website sources'        => '/portal/sahdev/runbook/websites',
        'Diagnostic tools'       => '/portal/sahdev/operations/tools',
        'Own providers (BYOK)'   => '/portal/tenant-providers',
        'Usage'                  => '/portal/usage',
        'Credit ledger'          => '/portal/credit-ledger',
        'WHMCS logs'             => '/portal/whmcs-logs',
    ];

    /** The Sahdev Cloud address for a portal path, from the connection settings. */
    public static function cloudUrl(string $path): string
    {
        try {
            $base = (string) Capsule::table('tblsahdevcli_settings')->value('cloud_base_url');
        } catch (\Throwable $e) {
            $base = '';
        }
        $base = preg_match('~^https?://~i', $base) ? rtrim($base, '/') : self::DEFAULT_CLOUD_URL;

        return $base . $path;
    }

    /** "Open in Sahdev Cloud" button. */
    public static function cloudButton(string $label, string $path): string
    {
        return '<a class="btn btn-default" target="_blank" rel="noopener" href="' . self::esc(self::cloudUrl($path)) . '"><i class="fas fa-external-link-alt" aria-hidden="true"></i> ' . self::esc($label) . '</a>';
    }

    /** Card for a WHMCS page that moved to Sahdev Cloud. */
    public static function movedCard(string $title, string $path): string
    {
        return '<div class="sahdev-page-container sahdev-ui"><h2>' . self::esc($title) . '</h2>'
            . '<p>This page moved to Sahdev Cloud, which now holds this configuration for every WHMCS install on your license. Changes made there reach this install on the next page view or cron run.</p>'
            . '<p>' . self::cloudButton('Open in Sahdev Cloud', $path) . '</p></div>';
    }

    public static function render(): string
    {
        $admin = PermissionService::resolveCurrentAdminId();
        if (!$admin || !PermissionService::hasPermission($admin, PermissionService::PERM_SETTINGS_MANAGE)) {
            return '<div class="alert alert-danger">Settings permission required.</div>';
        }
        try {
            \SahdevCloud\Lib\SchemaManager::ensureSettingsColumns();
        } catch (\Throwable $e) {
            // Columns may already exist; the page reads with fallbacks.
        }

        $notice = null;
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
            check_token('WHMCS.admin.default');
            try {
                $notice = isset($_POST['save_models']) ? self::saveModels($_POST) : (isset($_POST['save_install']) ? self::saveInstall($_POST) : null);
            } catch (\InvalidArgumentException $e) {
                $notice = ['danger', $e->getMessage()];
            } catch (\Throwable $e) {
                $notice = ['danger', 'The change could not be saved. Check the module logs and retry.'];
                error_log('Sahdev bridge settings: ' . $e->getMessage());
            }
        }

        $s = Capsule::table('tblsahdevcli_settings')->first() ?: (object) [];
        $current = self::current($s);
        $rows = ProviderPicker::pickable();

        $status = LicenseGuard::status($s);
        $live = in_array($status['state'], ['active', 'unverifiable'], true);
        $html = '<div class="sahdev-page-container sahdev-ui"><div class="sdv-settings-header"><div><h2 class="sdv-settings-title">AI models</h2>'
            . '<p class="sdv-settings-subtitle">Choose which model runs each task. Prompts, limits and billing are in Sahdev Cloud.'
            . (ProviderPicker::byokAllowed() ? ' Your own (BYOK) providers are listed too.' : '') . '</p></div>'
            . '<a class="sdv-quick-stat-badge" href="addonmodules.php?module=sahdevcloud&amp;action=sahdev_cloud"><span class="text-' . ($live ? 'success">Connected to Sahdev Cloud' : 'danger">Not connected to Sahdev Cloud') . '</span></a></div>';
        if ($notice) {
            $html .= '<div class="alert alert-' . self::esc($notice[0]) . '" role="' . ($notice[0] === 'success' ? 'status' : 'alert') . '">' . self::esc($notice[1]) . '</div>';
        }
        if (!$rows) {
            $html .= '<div class="alert alert-warning">No models yet, so nothing can be saved here. Connect this install on the Sahdev Cloud page; the model library loads on the next page view.</div>';
        }

        $html .= '<form method="post" class="sdv-card" data-sdv-settings>' . generate_token('form') . '<div class="sdv-card-header"><h3 class="sdv-card-title">Model for each task</h3>'
            . self::cloudButton('Model prices in Sahdev Cloud', '/portal/models') . '</div><div class="sdv-card-body">'
            . '<div class="table-responsive"><table class="table"><thead><tr><th scope="col">Task</th><th scope="col">Model</th><th scope="col">Fallback</th></tr></thead><tbody>';
        foreach (self::TASKS as $task => $def) {
            $html .= '<tr><td>' . self::esc($def[0]) . '</td><td><select class="form-control" name="model[' . $task . ']" aria-label="' . self::esc($def[0] . ' model') . '">'
                . self::options($rows, $current[$task][0], $task === 'default' ? 'Sahdev Cloud recommendation' : 'Same as default') . '</select></td><td>';
            if ($def[2] !== null) {
                $html .= '<select class="form-control" name="fallback[' . $task . ']" aria-label="' . self::esc($def[0] . ' fallback') . '">' . self::options($rows, $current[$task][1], 'None') . '</select>';
            }
            $html .= '</td></tr>';
        }
        $html .= '</tbody></table></div><hr>'
            . '<div class="form-group"><label for="sdv-all-tasks">Use one model for every task</label>'
            . '<select id="sdv-all-tasks" name="all_tasks" class="form-control" style="max-width:520px">' . self::options($rows, 0, 'No, keep the choices above') . '</select>'
            . '<p class="help-block">Replaces every model above when you save. Fallbacks stay.</p></div>'
            . '<button class="btn btn-primary" name="save_models" value="1"' . ($rows ? '' : ' disabled') . '>Save models</button> <span data-sdv-dirty role="status" class="text-muted"></span></div></form>';

        $html .= '<form method="post" class="sdv-card" data-sdv-settings>' . generate_token('form')
            . '<div class="sdv-card-header"><h3 class="sdv-card-title">This WHMCS install</h3></div><div class="sdv-card-body">';
        foreach (self::LOCAL_FLAGS as $col => $label) {
            $on = !isset($s->$col) || !empty($s->$col); // the columns default to on
            $html .= '<div class="sdv-switch-row"><label class="sdv-switch-label" for="sdv-' . $col . '">' . self::esc($label) . '</label><input type="checkbox" id="sdv-' . $col . '" name="' . $col . '" value="1"' . ($on ? ' checked' : '') . '></div>';
        }
        $html .= '<div class="form-group"><label for="sdv-attach-dir">Custom attachments directory (optional)</label>'
            . '<input type="text" id="sdv-attach-dir" class="form-control" name="custom_attachments_dir" maxlength="1024" placeholder="/home/user/whmcsdata/attachments" value="' . self::esc($s->custom_attachments_dir ?? '') . '">'
            . '<p class="help-block">Leave empty to use the WHMCS configuration. Set it only if ticket images fail to load for AI vision analysis.</p></div>'
            . '<button class="btn btn-primary" name="save_install" value="1">Save install settings</button> <span data-sdv-dirty role="status" class="text-muted"></span></div></form>';

        $html .= '<div class="sdv-card"><div class="sdv-card-header"><h3 class="sdv-card-title">Mobile staff app</h3></div><div class="sdv-card-body">'
            . '<p>Send a test notification from this install to the paired staff devices.</p>'
            . '<button type="button" class="btn btn-default" id="btn-sdv-test-push">Send test push</button> <span id="sdv-test-push-status" role="status"></span></div></div></div>';

        return $html . self::script();
    }

    /** ui/connector-settings.js, for this page and the Sahdev Cloud page. */
    public static function script(): string
    {
        return '<script>' . file_get_contents(dirname(__DIR__, 2) . '/ui/connector-settings.js') . '</script>';
    }

    /** Task => [primary id, fallback id] from the settings row. */
    public static function current($s): array
    {
        $map = ProviderPicker::parseTaskProviderMap($s->task_provider_map ?? null);
        $policy = (array) json_decode((string) ($s->diagnostic_policy_json ?? ''), true);
        $out = [];
        foreach (self::TASKS as $task => $def) {
            if ($def[1] === 'map') {
                $out[$task] = [(int) ($map[$task] ?? 0), 0];
            } elseif ($task === 'planner') {
                $out[$task] = [(int) ($policy['planner_provider'] ?? 0), (int) ($policy['planner_fallback'] ?? 0)];
            } else {
                $out[$task] = [(int) ($s->{$def[1]} ?? 0), (int) ($s->{$def[2]} ?? 0)];
            }
        }

        return $out;
    }

    /**
     * The settings update for the posted model picks. Ids must be pickable models (or 0).
     *
     * @param int[] $allowed
     */
    public static function modelUpdate(array $post, array $allowed): array
    {
        $pick = static function ($v) use ($allowed) {
            $id = (int) $v;
            if ($id !== 0 && !in_array($id, $allowed, true)) {
                throw new \InvalidArgumentException('Choose a model from the Sahdev Cloud library.');
            }

            return $id;
        };
        $all = $pick($post['all_tasks'] ?? 0);
        $models = (array) ($post['model'] ?? []);
        $fallbacks = (array) ($post['fallback'] ?? []);
        $update = [];
        $map = [];
        $planner = null;
        foreach (self::TASKS as $task => $def) {
            $primary = $all ?: $pick($models[$task] ?? 0);
            $fallback = $def[2] !== null ? $pick($fallbacks[$task] ?? 0) : 0;
            if ($fallback === $primary) {
                $fallback = 0; // a fallback equal to the model adds nothing
            }
            if ($def[1] === 'map') {
                if ($primary > 0) {
                    $map[$task] = $primary;
                }
            } elseif ($task === 'planner') {
                $planner = [$primary, $fallback];
            } else {
                $update[$def[1]] = $primary;
                $update[$def[2]] = $fallback;
            }
        }
        $update['task_provider_map'] = $map ? json_encode($map) : null;
        $policy = DiagnosticPolicy::get();
        $policy['planner_provider'] = $planner[0];
        $policy['planner_fallback'] = $planner[1];
        $update['diagnostic_policy_json'] = json_encode($policy);

        return $update;
    }

    private static function saveModels(array $post): array
    {
        $allowed = array_map(function ($r) { return (int) $r->id; }, ProviderPicker::pickable());
        if (!$allowed) {
            // With no library loaded every pick posts as 0, which would clear all saved routes.
            throw new \InvalidArgumentException('No models are loaded, so nothing was saved. Connect to Sahdev Cloud first.');
        }
        Capsule::table('tblsahdevcli_settings')->update(self::modelUpdate($post, $allowed) + ['updated_at' => date('Y-m-d H:i:s')]);

        return ['success', 'Models saved. They are sent to Sahdev Cloud now; a sync problem shows above.'];
    }

    private static function saveInstall(array $post): array
    {
        $update = ['custom_attachments_dir' => trim(substr((string) ($post['custom_attachments_dir'] ?? ''), 0, 1024)), 'updated_at' => date('Y-m-d H:i:s')];
        foreach (array_keys(self::LOCAL_FLAGS) as $col) {
            $update[$col] = !empty($post[$col]) ? 1 : 0;
        }
        Capsule::table('tblsahdevcli_settings')->update($update);

        return ['success', 'Install settings saved.'];
    }

    private static function options(array $rows, int $selected, string $none): string
    {
        $html = '<option value="0">' . self::esc($none) . '</option>';
        $found = $selected <= 0;
        foreach ($rows as $r) {
            $id = (int) $r->id;
            $found = $found || $id === $selected;
            $html .= '<option value="' . $id . '"' . ($id === $selected ? ' selected' : '') . '>' . self::esc(ProviderPicker::label($r)) . '</option>';
        }
        if (!$found) {
            // A pick Cloud no longer offers: say so, since saving clears it.
            $html .= '<option value="0" selected>' . self::esc('No longer offered — choose another model') . '</option>';
        }

        return $html;
    }

    private static function esc($v): string
    {
        return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
    }
}
