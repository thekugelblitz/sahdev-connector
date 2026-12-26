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
        echo '<p class="help-block">Sahdev asks the site how it answers, then reads the site\'s error lines, .htaccess, PHP error_log, PHP version, Node.js apps, certificate and disk use, as the customer\'s own cPanel user, with the server key WHMCS already holds. For a site that answers 403 or 404 it also lists the site folder, to see whether the start page is there. Nothing is installed on the server, nothing is changed, and no other account can be read. Only services of the client who wrote in are looked at. Passwords and keys are removed before the findings go to the AI. cPanel servers only.</p>';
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
        if (!empty($test['batch'])) {
            echo '<p class="help-block">Several reads go out in one request. The server marked that request as failed: ' . $escape($test['batch']) . '</p>';
        }
        echo '<details><summary>Each read sent to the server (' . count($calls) . ')</summary><pre style="white-space:pre-wrap">' . $escape(implode("\n", $calls)) . '</pre></details>';
    }
    /** "Test this server": the proof a server needs before Sahdev may change anything in an account on it, and which servers have it. */
    private static function renderServerTest(?array $test, callable $escape): void
    {
        echo '<hr><h4>Change things in the customer\'s hosting account (with undo)</h4>';
        echo '<p class="help-block">Every change Sahdev makes, from Site Fixes or approved by a customer with a PIN, works like this: the file is copied first, the change is read back, the site is checked, a change that makes the site answer worse is undone by itself, and any other change can be undone for ' . AccountTransaction::UNDO_HOURS . ' hours. The copy is kept encrypted in WHMCS, not in the customer\'s account, and is deleted after those ' . AccountTransaction::UNDO_HOURS . ' hours.</p>';
        echo '<p class="help-block">A server takes part only after it passed this test. Enter the main domain of a <strong>test</strong> hosting account on the server. Sahdev writes one small file (' . $escape(AccountGateway::SELFTEST_FILE) . ') in that account\'s home folder, changes it, undoes the change, and removes the file. Nothing else in the account is touched, and nothing is installed on the server.</p>';
        echo '<div class="form-inline" style="margin-bottom:10px"><input type="text" class="form-control" style="min-width:260px" name="account_server_test_domain" placeholder="main domain of a test hosting account" value="' . $escape($test['host'] ?? '') . '"> <button type="submit" class="btn btn-default" name="account_server_test" value="1">Test this server</button> <span class="help-block" style="display:inline-block;margin:0 0 0 8px">Unsaved changes on this page are not kept.</span></div>';
        // 6.9.38: lane B, SSH as the customer's own user.
        echo '<p class="help-block">After that, <strong>Test the customer\'s shell</strong> lets Sahdev look and fix permissions as the customer\'s own Linux user over SSH. It adds a key of Sahdev\'s to the test account\'s <code>.ssh/authorized_keys</code> (every line of the customer kept), logs in, learns the address WHMCS connects from, and from then on adds keys that work from that address only and are taken out again at the end of each visit. It also keeps the server\'s own SSH key: a later login to a server that shows another key is refused. The account must be allowed to use a shell.</p>';
        echo '<div class="form-inline" style="margin-bottom:10px"><label for="sdvShellPort" style="margin-right:6px">SSH port</label><input id="sdvShellPort" type="number" min="1" max="65535" class="form-control" style="width:100px" name="account_shell_port" value="' . (int) ($test['port'] ?? 22) . '"> '
            . '<label style="font-weight:normal;margin:0 8px"><input type="checkbox" name="account_shell_new_key" value="1"> The server\'s SSH key changed on purpose (server reinstalled)</label> '
            . '<button type="submit" class="btn btn-default" name="account_shell_test" value="1">Test the customer\'s shell</button></div>';
        // 6.9.39: lane C, the root helper the owner installs on a server.
        $ship = AccountHelper::shipped();
        echo '<p class="help-block"><strong>Test the root helper</strong> is for servers where you installed Sahdev\'s root helper. It reads the server\'s error, ModSecurity and mail log lines, the processes, the CloudLinux limits and the file owners of one account only, '
            . 'gives files of root or nobody back to the account (with undo), and stops one of its processes. Every call names the account\'s cPanel username, and the helper refuses any other. '
            . 'Install, update and remove it under <strong>Root helpers</strong> below, or by hand: copy the folder <code>' . $escape($ship['folder']) . '</code> to the cPanel server and run <code>bash install.sh</code> in it as root (<code>bash uninstall.sh</code> takes it out). '
            . 'This release ships helper version ' . $escape($ship['version']) . ' (fingerprints ' . $escape(substr($ship['admin'], 0, 12)) . ' and ' . $escape(substr($ship['uapi'], 0, 12)) . '; install.sh prints them in full).</p>';
        echo '<div class="form-inline" style="margin-bottom:10px"><button type="submit" class="btn btn-default" name="account_helper_test" value="1">Test the root helper</button></div>';
        if ($test !== null && !empty($test['error'])) {
            echo '<div class="alert alert-warning">' . $escape($test['error']) . '</div>';
        } elseif ($test !== null) {
            $lane = (string) ($test['lane'] ?? 'a');
            echo '<div class="alert ' . ($test['passed'] ? 'alert-success' : 'alert-danger') . '">' . $escape('Server ' . $test['server'] . ($lane === 'b'
                ? ($test['passed'] ? ' passed the shell test: Sahdev can log in as an account\'s own user there, look, and change permissions with undo.' : ' did not pass the shell test. Sahdev will not log in to its accounts.')
                : ($lane === 'c'
                ? ($test['passed'] ? ' passed the root helper test: Sahdev can read an account\'s logs and processes there, give files back with undo, and stop a process.' : ' did not pass the root helper test. Sahdev will not use the root helper there.')
                : ($test['passed'] ? ' passed: Sahdev can change a file in an account there and undo it.' : ' did not pass. Sahdev will not change anything on it.')))
                . ' Tested with cPanel account ' . $test['account'] . ' in ' . $test['seconds'] . ' seconds.') . '</div><ol>';
            foreach ($test['steps'] as $s) {
                echo '<li><strong>' . ($s['ok'] ? 'OK' : 'FAILED') . '</strong> ' . $escape($s['name']) . ($s['note'] !== '' ? '<br><span class="text-muted">' . $escape($s['note']) . '</span>' : '') . '</li>';
            }
            echo '</ol>';
            $calls = [];
            foreach ($test['trace'] as $t) {
                $calls[] = (int) $t['code'] . '  ' . (int) $t['ms'] . ' ms  ' . preg_replace('~^https?://[^/]+/json-api/uapi_cpanel\??(api\.version=1&)?~', '', (string) $t['call']) . (!empty($t['error']) ? '  ' . $t['error'] : '');
            }
            echo '<details><summary>Each call sent to the server (' . count($calls) . ')</summary><pre style="white-space:pre-wrap">' . $escape(implode("\n", $calls)) . '</pre></details>';
        }
        $servers = AccountTransaction::servers();
        if ($servers) {
            echo '<table class="table table-condensed" style="max-width:980px"><thead><tr><th>Server</th><th>Test</th><th>When</th><th>Test account</th><th>By</th><th>Customer\'s shell (SSH)</th><th>Root helper</th></tr></thead><tbody>';
            foreach ($servers as $s) {
                $ssh = $s['ssh_tested_at'] > 0 ? ($s['ssh_passed'] ? 'Passed' : 'Did not pass') . ' ' . date('Y-m-d H:i', $s['ssh_tested_at']) . ', port ' . $s['ssh_port']
                    . ($s['ssh_from'] !== '' ? ', from ' . $s['ssh_from'] : '') . ($s['ssh_key'] !== '' ? ', server key ' . $s['ssh_key'] : '') : 'Not tested';
                $helper = $s['helper_tested_at'] > 0 ? ($s['helper_passed'] ? 'Passed' : 'Did not pass') . ' ' . date('Y-m-d H:i', $s['helper_tested_at'])
                    . ($s['helper_version'] !== '' ? ', version ' . $s['helper_version'] : '') : 'Not tested';
                echo '<tr><td>' . $escape($s['server']) . '</td><td>' . ($s['passed'] ? 'Passed' : 'Did not pass') . '</td><td>' . $escape(date('Y-m-d H:i', $s['tested_at'])) . '</td><td>' . $escape($s['account']) . '</td><td>' . $escape($s['tested_by']) . '</td><td>' . $escape($ssh) . '</td><td>' . $escape($helper) . '</td></tr>';
            }
            echo '</tbody></table>';
        }
    }

    /** 6.9.43: install, update and remove the root helper on each cPanel server (HelperInstaller). */
    private static function renderHelpers(?array $r, callable $escape): void
    {
        $servers = HelperInstaller::servers();
        if (!$servers) {
            return;
        }
        $ship = HelperInstaller::manifest();
        echo '<h4 style="margin-top:18px">Root helpers</h4><p class="help-block">Install: Sahdev logs in to the server as root over SSH once, with the password or key you type. It does not keep, log or show them. '
            . 'Before that you see the server\'s SSH key, and Sahdev refuses a server whose key is not the one it saw before. Updates go through the helper itself, without a password: '
            . 'the server installs only files signed with the Sahdev release key, and only a newer version. With <em>Updates by itself</em> on, the cron does that once a day. '
            . 'Updates and removals use the test account of the last "Test the root helper" on that server.</p>';
        if (!$ship['ok']) {
            echo '<div class="alert alert-warning" style="max-width:980px">' . $escape($ship['error']) . ' Installing and updating from here is off; installing by hand still works.</div>';
        }
        if ($r !== null) {
            $ok = !empty($r['ok']);
            $text = (string) ($r['message'] ?? '');
            if ($text !== '' || !$ok) {
                echo '<div class="alert alert-' . ($ok ? 'success' : 'danger') . '" style="max-width:980px">' . $escape($text !== '' ? $text : 'It did not work.') . '</div>';
            }
            if (!empty($r['steps'])) {
                echo '<ul style="max-width:980px">';
                foreach ($r['steps'] as $s) {
                    echo '<li>' . (!empty($s['ok']) ? '&#10003; ' : '&#10007; ') . $escape((string) $s['name']) . ((string) ($s['note'] ?? '') !== '' ? ': <code style="white-space:pre-wrap">' . $escape((string) $s['note']) . '</code>' : '') . '</li>';
                }
                echo '</ul>';
            }
            if (($r['action'] ?? '') === 'check' || ($r['action'] ?? '') === 'check_remove') {
                if ($ok) {
                    $id = (int) $r['server_id'];
                    $remove = !empty($r['remove']);
                    echo '<div class="panel panel-default" style="max-width:980px"><div class="panel-body">'
                        . '<p><strong>' . $escape((string) $r['server']) . '</strong> port ' . (int) $r['port'] . ' shows this SSH key: <code>' . $escape((string) $r['fingerprint']) . '</code><br>' . $escape((string) $r['known']) . '</p>'
                        . '<input type="hidden" name="helper_key_sha" value="' . $escape((string) $r['key_sha']) . '"><input type="hidden" name="helper_port_checked" value="' . (int) $r['port'] . '">'
                        . '<div class="form-group"><label for="sahdev-helper-pw">Root password</label> <input type="password" id="sahdev-helper-pw" name="helper_root_password" class="form-control" style="max-width:320px" autocomplete="new-password"></div>'
                        . '<div class="form-group"><label for="sahdev-helper-key">Or root\'s private key</label><textarea id="sahdev-helper-key" name="helper_root_key" class="form-control" rows="4" style="max-width:620px;font-family:monospace" autocomplete="off" spellcheck="false" placeholder="-----BEGIN OPENSSH PRIVATE KEY-----"></textarea></div>'
                        . '<div class="form-group"><label for="sahdev-helper-pass">Key passphrase (if any)</label> <input type="password" id="sahdev-helper-pass" name="helper_root_passphrase" class="form-control" style="max-width:320px" autocomplete="new-password"></div>'
                        . ($remove
                            ? '<button type="submit" class="btn btn-danger" name="helper_manage" value="remove_root:' . $id . '" onclick="return confirm(\'Remove the root helper from this server? Its record of files it gave back goes too, so those can no longer be undone.\')">Remove the helper as root</button>'
                            : '<button type="submit" class="btn btn-primary" name="helper_manage" value="install:' . $id . '"' . ($ship['ok'] ? '' : ' disabled') . '>This is the server\'s key: install helper ' . $escape(AccountHelper::VERSION) . '</button>')
                        . '</div></div>';
                }
            }
        }
        echo '<table class="table table-condensed" style="max-width:980px"><thead><tr><th>Server</th><th>Helper</th><th>Installed</th><th>Last update</th><th>SSH port</th><th></th></tr></thead><tbody>';
        foreach ($servers as $s) {
            $id = (int) $s['id'];
            $state = $s['version'] === '' ? 'Not installed or not tested' : 'Version ' . $s['version'] . ($s['behind'] ? ' (this release ships ' . AccountHelper::VERSION . ')' : '')
                . ($s['tested_at'] > 0 ? ', test ' . ($s['passed'] ? 'passed' : 'did not pass') . ' ' . date('Y-m-d H:i', $s['tested_at']) : '');
            $installed = $s['installed_at'] > 0 ? date('Y-m-d H:i', $s['installed_at']) . ' by ' . $s['installed_by'] : ($s['version'] !== '' ? 'by hand' : '');
            $note = $s['update_at'] > 0 ? date('Y-m-d H:i', $s['update_at']) . ': ' . $s['update_note'] : $s['update_note'];
            $button = static function (string $value, string $label, string $class = 'btn-default', string $confirm = '') use ($id) {
                return '<button type="submit" class="btn btn-xs ' . $class . '" name="helper_manage" value="' . $value . ':' . $id . '"'
                    . ($confirm !== '' ? ' onclick="return confirm(\'' . $confirm . '\')"' : '') . '>' . $label . '</button> ';
            };
            echo '<tr><td>' . $escape($s['name']) . '<br><small>' . $escape($s['host']) . '</small></td><td>' . $escape($state) . '</td><td>' . $escape($installed) . '</td><td><small>' . $escape($note) . '</small></td>'
                . '<td><input type="number" name="helper_port[' . $id . ']" value="' . (int) $s['ssh_port'] . '" min="1" max="65535" class="form-control input-sm" style="width:80px"></td><td style="white-space:nowrap">'
                . $button('check', $s['version'] === '' ? 'Install&hellip;' : 'Reinstall&hellip;')
                . ($s['version'] !== '' ? $button('update', 'Update now') : '')
                . ($s['owner'] ? $button('remove', 'Remove', 'btn-danger', 'Remove the root helper from this server? Its record of files it gave back goes too, so those can no longer be undone.') : '')
                . ($s['version'] !== '' && !$s['owner'] ? $button('check_remove', 'Remove with root password&hellip;', 'btn-danger') : '')
                . ($s['version'] !== '' ? ($s['auto'] ? $button('auto_off', 'Updates by itself: on') : $button('auto_on', 'Updates by itself: off')) : '')
                . '</td></tr>';
        }
        echo '</tbody></table>';
    }

    public static function render(string $moduleLink = 'addonmodules.php?module=sahdevcloud', ?array $accountTest = null, ?array $serverTest = null, ?array $helperResult = null): void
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
        self::renderServerTest($serverTest, $escape);
        self::renderHelpers($helperResult, $escape);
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
