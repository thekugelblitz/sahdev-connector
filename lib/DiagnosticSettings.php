<?php
namespace SahdevCloud\Lib;
use WHMCS\Database\Capsule;
require_once __DIR__ . '/DiagnosticPolicy.php';
require_once __DIR__ . '/DiagnosticTrace.php';

class DiagnosticSettings
{
    public static function save(array $post): void
    {
        if (!isset($post['diagnostic_policy_present'])) return;
        $p = (array) ($post['diagnostics'] ?? []);
        foreach (['enabled', 'emergency_stop', 'tickets', 'livechat', 'enrichment', 'telemetry', 'logs_enabled', 'logs_auto_cleanup', 'account_looks'] as $k) $p[$k] = !empty($p[$k]);
        $p['categories'] = (array) ($p['categories'] ?? []);
        $p['disabled_tools'] = (array) ($p['disabled_tools'] ?? []);
        $current = DiagnosticPolicy::get();
        foreach (['planner_provider', 'planner_fallback'] as $k) {
            if (!array_key_exists($k, $p)) $p[$k] = $current[$k]; // picked on the AI Models page
        }
        $p = DiagnosticPolicy::normalize($p);
        foreach (['planner_provider', 'planner_fallback'] as $k) {
            if ($p[$k] && !ProviderPicker::isValidActiveProviderId($p[$k])) throw new \RuntimeException('Select an active diagnostic provider.');
        }
        $update = ['diagnostic_policy_json' => json_encode($p)];
        if (isset($post['diagnostic_livechat_gate_present'])) $update['client_chat_tools_enabled'] = !empty($post['client_chat_tools_enabled']) ? 1 : 0;
        Capsule::table('tblsahdevcli_settings')->where('id', 1)->update($update);
    }
    public static function readiness($settings, array $policy): array
    {
        $common = [];
        if (!$policy['enabled']) $common[] = 'Shared diagnostic automation is off';
        if ($policy['emergency_stop']) $common[] = 'Emergency stop is enabled';
        if (empty($settings->tools_api_key_encrypted)) $common[] = 'ToolsAPI key is missing';
        if (!$policy['categories']) $common[] = 'All automatic categories are disabled';
        foreach (['tblsahdevcli_diagnostic_state', 'tblsahdevcli_diagnostic_runs'] as $table) {
            if (!Capsule::schema()->hasTable($table)) $common[] = 'Diagnostic storage is missing; run the module upgrade';
        }
        $result = [];
        foreach (['livechat'=>'client_chat_tools_enabled', 'tickets'=>'tools_execution_enabled'] as $channel=>$field) {
            $blockers = $common;
            if (!$policy[$channel]) $blockers[] = ucfirst($channel) . ' automation is off';
            if (empty($settings->$field)) $blockers[] = $channel === 'livechat' ? 'Enable Diagnostic Tool Calling in Live Chat is off' : 'Tools execution module is off';
            $result[$channel] = array_values(array_unique($blockers));
        }
        return $result;
    }
    /** The "look inside the hosting account" switch, its Try it box and, after a try, what each look found. */
    private static function renderAccountLooks(array $p, ?array $test, callable $escape): void
    {
        echo '<hr><h4>Look inside the customer\'s hosting account (read only)</h4>';
        echo '<div class="checkbox"><label><input type="checkbox" name="diagnostics[account_looks]" value="1" ' . (!empty($p['account_looks']) ? 'checked' : '') . '> For a website, SSL or email question, read the customer\'s own cPanel account before the reply is written</label></div>';
        echo '<p class="help-block">Sahdev reads the site\'s error lines, PHP error_log, .htaccess, PHP version, Node.js apps, certificate and disk use, as the customer\'s own cPanel user, with the server key WHMCS already holds. Nothing is installed on the server, nothing is changed, and no other account can be read. Only services of the client who wrote in are looked at. Passwords and keys are removed before the findings go to the AI. cPanel servers only.</p>';
        echo '<div class="form-inline" style="margin-bottom:10px"><input type="text" class="form-control" style="min-width:260px" name="account_test_domain" placeholder="main domain of a hosting service" value="' . $escape($test['host'] ?? '') . '"> <button type="submit" class="btn btn-default" name="account_test" value="1">Try it</button> <span class="help-block" style="display:inline-block;margin:0 0 0 8px">Works while the switch is off. Unsaved changes on this page are not kept.</span></div>';
        if ($test === null) return;
        if (!empty($test['error'])) {
            echo '<div class="alert alert-warning">' . $escape($test['error']) . '</div>';

            return;
        }
        echo '<div class="alert ' . ($test['checks'] ? 'alert-success' : 'alert-warning') . '">' . $escape($test['checks']
            ? count($test['checks']) . ' findings from cPanel account ' . $test['account'] . ' in ' . $test['seconds'] . ' seconds (' . $test['calls'] . ' reads).'
            : 'Nothing could be read. ' . $test['note']) . '</div>';
        foreach ($test['checks'] as $check) {
            echo '<p style="margin-bottom:2px"><strong>' . $escape(ucfirst(str_replace('_', ' ', preg_replace('/^account_/', '', $check['tool'])))) . '</strong></p><pre style="white-space:pre-wrap;max-height:240px;overflow:auto">' . $escape($check['evidence']) . '</pre>';
        }
        if ($test['failed']) {
            echo '<p style="margin-bottom:2px"><strong>Not read</strong></p><pre style="white-space:pre-wrap">' . $escape(implode("\n", $test['failed'])) . '</pre>';
        }
        $calls = [];
        foreach ($test['trace'] as $t) {
            $calls[] = (int) $t['code'] . '  ' . (int) $t['ms'] . ' ms  ' . preg_replace('~^https?://[^/]+/json-api/uapi_cpanel\?api\.version=1&~', '', (string) $t['call']) . (!empty($t['error']) ? '  ' . $t['error'] : '');
        }
        echo '<details><summary>Each read sent to the server (' . count($calls) . ')</summary><pre style="white-space:pre-wrap">' . $escape(implode("\n", $calls)) . '</pre></details>';
    }
    public static function render(string $moduleLink = 'addonmodules.php?module=sahdevcloud', ?array $accountTest = null): void
    {
        $p = DiagnosticPolicy::get();
        $escape = static function ($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); };
        $settings = Capsule::table('tblsahdevcli_settings')->first();
        echo '<div class="panel panel-default"><div class="panel-heading"><strong>Diagnostic workflow v' . DiagnosticPolicy::VERSION . '</strong></div><div class="panel-body">';
        echo '<input type="hidden" name="diagnostic_policy_present" value="1"><p>Shared evidence for tickets and live chat. Existing channel enable switches also apply. Manual ticket tools remain available when automation is off.</p>';
        foreach (self::readiness($settings, $p) as $channel=>$blockers) {
            echo '<div class="alert ' . ($blockers ? 'alert-warning' : 'alert-success') . '"><strong>' . ($channel === 'livechat' ? 'Live chat' : 'Tickets') . ':</strong> ' . $escape($blockers ? implode('; ', $blockers) : 'Configuration ready — credentials and connectivity are verified when a check runs.') . '</div>';
        }
        echo '<input type="hidden" name="diagnostic_livechat_gate_present" value="1"><div class="checkbox"><label><input type="checkbox" name="client_chat_tools_enabled" value="1" ' . (!empty($settings->client_chat_tools_enabled) ? 'checked' : '') . '> Enable Diagnostic Tool Calling in Live Chat</label></div><p class="help-block">This is the same switch shown in Live Chat settings. Choosing an AI model does not enable external checks. Basic DNS checks run locally selected recipes without a reconnaissance model call.</p>';
        foreach (['enabled'=>'Enable shared diagnostic automation', 'emergency_stop'=>'Emergency stop: block ALL diagnostic execution, including manual tools', 'tickets'=>'Automatic ticket diagnostics', 'livechat'=>'Automatic live-chat diagnostics', 'enrichment'=>'Include matched customer service configuration', 'telemetry'=>'Include matched server telemetry snapshots'] as $key => $label) {
            echo '<div class="checkbox"><label><input type="checkbox" name="diagnostics[' . $key . ']" value="1" ' . ($p[$key] ? 'checked' : '') . '> ' . $escape($label) . '</label></div>';
        }
        echo '<div class="form-group"><label>Reconnaissance mode</label><select class="form-control" name="diagnostics[planner]">';
        foreach (['auto'=>'Auto: use the planner for complex requests', 'always'=>'Always: use the selected planner', 'off'=>'Off: local diagnostic recipes only'] as $key => $label) echo '<option value="' . $key . '" ' . ($p['planner'] === $key ? 'selected' : '') . '>' . $escape($label) . '</option>';
        echo '</select></div>';
        echo '<p class="help-block">The reconnaissance (planner) model and its fallback are chosen with the other task models on <a href="' . $escape($moduleLink) . '">AI Models</a>. Final replies use the Ticket Reply task model or the Live Chat model. Edit the diagnostic instructions below. Credentials and execution permissions never come from prompts.</p>';
        foreach (['max_checks'=>['Maximum checks per request',1,5], 'deadline_seconds'=>['Total diagnostic deadline (seconds, including planner)',5,30]] as $key => $def) echo '<div class="form-group"><label>' . $def[0] . '</label><input class="form-control" type="number" name="diagnostics[' . $key . ']" min="' . $def[1] . '" max="' . $def[2] . '" value="' . (int) $p[$key] . '"></div>';
        echo '<label>Automatic diagnostic categories</label>';
        foreach (DiagnosticPolicy::defaults()['categories'] as $category) echo '<label class="checkbox-inline"><input type="checkbox" name="diagnostics[categories][]" value="' . $category . '" ' . (in_array($category, $p['categories'], true) ? 'checked' : '') . '> ' . $escape(ucfirst($category)) . '</label>';
        echo '<div class="form-group" style="margin-top:16px"><label>Disabled individual tools</label><select multiple size="8" class="form-control" name="diagnostics[disabled_tools][]">';
        foreach (LiveChatToolService::getToolRegistry() as $name => $tool) echo '<option value="' . $escape($name) . '" ' . (in_array($name, $p['disabled_tools'], true) ? 'selected' : '') . '>' . $escape($name) . '</option>';
        echo '</select><small>Select tools to block in both automatic and matching manual requests.</small></div>';
        self::renderAccountLooks($p, $accountTest, $escape);
        echo '<hr><h4>Diagnostic logging and cleanup</h4>';
        foreach (['logs_enabled'=>'Record diagnostic decisions and tool outcomes', 'logs_auto_cleanup'=>'Automatically clean expired diagnostic logs during Sahdev cron'] as $key=>$label) {
            echo '<div class="checkbox"><label><input type="checkbox" name="diagnostics[' . $key . ']" value="1" ' . ($p[$key] ? 'checked' : '') . '> ' . $escape($label) . '</label></div>';
        }
        echo '<div class="form-group"><label>Keep diagnostic logs for days</label><input type="number" min="1" max="90" class="form-control" name="diagnostics[log_retention_days]" value="' . (int) $p['log_retention_days'] . '"></div>';
        echo '<p class="help-block">Logs contain routing reasons, trace/session IDs, target hosts, HTTP status and timings. No full messages, prompts, API keys or response bodies. These controls leave other module logs and debug-payload settings unchanged. Cleanup uses saved settings and still works when recording is off. Automatic cleanup removes up to 1,000 rows per cron run.</p>';
        echo '<p><a class="btn btn-default" href="' . $escape($moduleLink . '&action=module_logs&diagnostics_only=1') . '">View diagnostic logs</a> <button type="submit" class="btn btn-default" name="diagnostic_log_cleanup" value="expired">Clean expired logs (up to 5,000)</button> <button type="submit" class="btn btn-warning" name="diagnostic_log_cleanup" value="all" onclick="return confirm(\'Delete up to 5,000 diagnostic logs, including recent entries? Other module logs are kept.\')">Clear diagnostic logs (up to 5,000)</button></p>';
        echo '</div></div>';
    }
}
