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

        $html = '<div class="sahdev-page-container sahdev-ui"><h2>AI models</h2>'
            . '<p>Sahdev Cloud runs every AI task and holds the AI settings, prompts, intents, runbooks and billing. Choose here which model runs each task. Only models your Sahdev Cloud administrator lists are offered'
            . (ProviderPicker::byokAllowed() ? ', plus your own (BYOK) providers' : '') . '. Saving sends the choice to Sahdev Cloud straight away; a choice made in the Sahdev portal shows here on the next page view.</p>';
        if ($notice) {
            $html .= '<div class="alert alert-' . self::esc($notice[0]) . '">' . self::esc($notice[1]) . '</div>';
        }
        if (!$rows) {
            $html .= '<div class="alert alert-warning">No models yet. Connect this install on the Sahdev Cloud page; the model library loads on the next page view.</div>';
        }

        $html .= '<form method="post" class="panel panel-default"><div class="panel-body">' . generate_token('form')
            . '<div class="form-group"><label for="sdv-all-tasks">One model for all tasks</label>'
            . '<select id="sdv-all-tasks" name="all_tasks" class="form-control" style="max-width:520px">' . self::options($rows, 0, '— Keep the choice per task —') . '</select>'
            . '<p class="help-block">Sets the model of every task below on save. Fallbacks stay as chosen.</p></div>'
            . '<table class="table table-condensed"><thead><tr><th>Task</th><th>Model</th><th>Fallback</th></tr></thead><tbody>';
        foreach (self::TASKS as $task => $def) {
            $html .= '<tr><td>' . self::esc($def[0]) . '</td><td><select class="form-control input-sm" name="model[' . $task . ']" aria-label="' . self::esc($def[0] . ' model') . '">'
                . self::options($rows, $current[$task][0], $task === 'default' ? '— Sahdev Cloud recommendation —' : '— Same as default —') . '</select></td><td>';
            if ($def[2] !== null) {
                $html .= '<select class="form-control input-sm" name="fallback[' . $task . ']" aria-label="' . self::esc($def[0] . ' fallback') . '">' . self::options($rows, $current[$task][1], '— None —') . '</select>';
            }
            $html .= '</td></tr>';
        }
        $html .= '</tbody></table><button class="btn btn-primary" name="save_models" value="1">Save and send to Sahdev Cloud</button> '
            . self::cloudButton('AI models in Sahdev Cloud', '/portal/models') . '</div></form>';

        $html .= '<div class="panel panel-default"><div class="panel-body"><h4>Managed in Sahdev Cloud</h4><p>';
        foreach (self::CLOUD_LINKS as $label => $path) {
            $html .= self::cloudButton($label, $path) . ' ';
        }
        $html .= '</p></div></div>';

        $html .= '<form method="post" class="panel panel-default"><div class="panel-body">' . generate_token('form')
            . '<h4>This install</h4><p class="text-muted">Settings that belong to this WHMCS server and are not held in Sahdev Cloud.</p>'
            . '<div class="form-group"><label for="sdv-attach-dir">Custom attachments directory (optional)</label>'
            . '<input id="sdv-attach-dir" class="form-control" name="custom_attachments_dir" maxlength="1024" placeholder="/home/user/whmcsdata/attachments" value="' . self::esc($s->custom_attachments_dir ?? '') . '">'
            . '<p class="help-block">Leave empty to use the WHMCS configuration. Set it only if ticket images fail to load for AI vision analysis.</p></div>';
        foreach (self::LOCAL_FLAGS as $col => $label) {
            $on = !isset($s->$col) || !empty($s->$col); // the columns default to on
            $html .= '<div class="checkbox"><label><input type="checkbox" name="' . $col . '" value="1"' . ($on ? ' checked' : '') . '> ' . self::esc($label) . '</label></div>';
        }
        $html .= '<button class="btn btn-primary" name="save_install" value="1">Save</button></div></form>';

        $html .= '<div class="panel panel-default"><div class="panel-body"><h4>Mobile staff app push</h4>'
            . '<p>Firebase settings are in Sahdev Cloud. Send a test notification to the paired staff devices from this install.</p>'
            . '<button type="button" class="btn btn-default" id="btn-sdv-test-push">Send test push</button> <span id="sdv-test-push-status" role="status"></span></div></div></div>'
            . '<script>(function(){var b=document.getElementById("btn-sdv-test-push"),s=document.getElementById("sdv-test-push-status");if(!b)return;'
            . 'b.addEventListener("click",function(){b.disabled=true;s.textContent="Sending…";var d=new URLSearchParams();d.append("action","admin_test_firebase_push");d.append("sahdev_act","ajax_handler");'
            . 'var t=document.querySelector("input[name=token]");if(t&&t.value)d.append("token",t.value);'
            . 'fetch("addonmodules.php?module=sahdevcloud&sahdev_act=ajax_handler&action=admin_test_firebase_push",{method:"POST",headers:{"Content-Type":"application/x-www-form-urlencoded","Accept":"application/json"},body:d.toString()})'
            . '.then(function(r){return r.text();}).then(function(x){b.disabled=false;var j;try{j=JSON.parse(x);}catch(e){s.textContent="Unexpected response: "+(x||"empty").substring(0,100);return;}s.textContent=j.message||(j.status==="success"?"Sent.":"Push failed.");})'
            . '.catch(function(e){b.disabled=false;s.textContent="Network error: "+e.message;});});})();</script>';

        return $html;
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
