<?php

namespace Sahdev\Lib\Cloud;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

use Sahdev\Lib\PermissionService;
use WHMCS\Database\Capsule;

/**
 * Workspace > Sahdev Cloud (addonmodules.php?module=sahdevcloud&action=sahdev_cloud): license key and
 * secret, activation, connection test, relay hosts, and the processing switch (local v5 or Cloud).
 */
class CloudSettingsPage
{
    public static function render(): string
    {
        $admin = PermissionService::resolveCurrentAdminId();
        if (!$admin || !PermissionService::hasPermission($admin, PermissionService::PERM_SETTINGS_MANAGE)) {
            return '<div class="alert alert-danger">Settings permission required.</div>';
        }
        try {
            \Sahdev\Lib\SchemaManager::ensureSettingsColumns();
        } catch (\Throwable $e) {
            // Columns may already exist; the page reads with fallbacks.
        }

        $notice = null;
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
            check_token('WHMCS.admin.default');
            try {
                $notice = self::handle((string) ($_POST['cloud_op'] ?? ''));
            } catch (\Throwable $e) {
                $notice = ['danger', 'The change could not be saved. Check the module logs and retry.'];
                error_log('Sahdev Cloud settings: ' . $e->getMessage());
            }
        }

        $s = Capsule::table('tblsahdevcli_settings')->first() ?: (object) [];
        $status = LicenseGuard::status($s);
        $payload = $status['payload'] ?: [];
        $esc = static function ($v) {
            return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        };
        $badge = [
            'active' => 'success', 'unverifiable' => 'warning', 'expired' => 'danger', 'not_activated' => 'default', 'unconfigured' => 'default',
        ][$status['state']] ?? 'default';
        $mode = (string) ($s->processing_mode ?? 'local');

        $html = '<div class="sahdev-page-container sahdev-ui"><h2>Sahdev Cloud</h2>'
            . '<p>With Sahdev Cloud, AI processing (prompts, providers, fallback and credits) runs on Sahdev Cloud. Ticket data is gathered and PII-scrubbed here first, and results, caches, summaries and logs stay in this WHMCS. Calls are outbound HTTPS only and signed with your license secret.</p>';
        if ($notice) {
            $html .= '<div class="alert alert-' . $esc($notice[0]) . '">' . $esc($notice[1]) . '</div>';
        }

        $html .= '<div class="panel panel-default"><div class="panel-body"><h4>License <span class="label label-' . $badge . '">' . $esc(str_replace('_', ' ', $status['state'])) . '</span></h4><p>' . $esc($status['message']) . '</p>';
        if ($payload) {
            $html .= '<table class="table table-condensed" style="max-width:640px"><tr><th>Plan</th><td>' . $esc($payload['plan'] ?? '') . '</td></tr>'
                . '<tr><th>Features</th><td>' . $esc(implode(', ', (array) ($payload['features'] ?? []))) . '</td></tr>'
                . '<tr><th>Credit balance</th><td>' . $esc(number_format((int) ($payload['credit_balance'] ?? 0))) . ' (at last heartbeat)</td></tr>'
                . '<tr><th>Domain / instance</th><td>' . $esc(($payload['domain'] ?? '') . ' / ' . ($payload['instance_id'] ?? '')) . '</td></tr></table>';
        }
        $html .= '<p class="text-muted">Last heartbeat: ' . $esc($s->cloud_last_heartbeat ?? 'never') . (($s->cloud_last_error ?? '') !== '' ? ' · Last error: ' . $esc($s->cloud_last_error) : '') . '</p></div></div>';

        $html .= '<form method="post" class="panel panel-default"><div class="panel-body">' . generate_token('form') . '<h4>Connection</h4>'
            . '<div class="form-group"><label for="sdv-cloud-url">Sahdev Cloud URL</label><input id="sdv-cloud-url" class="form-control" name="cloud_base_url" maxlength="255" placeholder="https://cloud.example.com" value="' . $esc($s->cloud_base_url ?? '') . '"></div>'
            . '<div class="form-group"><label for="sdv-cloud-key">License key</label><input id="sdv-cloud-key" class="form-control" name="cloud_key_id" maxlength="64" placeholder="sk_…" value="' . $esc($s->cloud_key_id ?? '') . '"></div>'
            . '<div class="form-group"><label for="sdv-cloud-secret">License secret</label><input id="sdv-cloud-secret" type="password" autocomplete="new-password" class="form-control" name="cloud_secret" maxlength="200" placeholder="' . (!empty($s->cloud_key_secret_encrypted) ? 'Stored. Leave empty to keep it.' : 'Shown once in the Sahdev portal') . '"></div>'
            . '<div class="form-group"><label for="sdv-cloud-relay">Relay hosts</label><textarea id="sdv-cloud-relay" class="form-control" name="cloud_relay_hosts" rows="2" placeholder="192.168.1.20:1234">' . $esc($s->cloud_relay_hosts ?? '') . '</textarea><p class="help-block">Private AI endpoints (LM Studio) Sahdev Cloud may ask this server to call, as host:port. Your local LM Studio providers are always allowed.</p></div>'
            . '<button class="btn btn-primary" name="cloud_op" value="save">Save</button> '
            . '<button class="btn btn-success" name="cloud_op" value="activate">Save &amp; activate</button> '
            . '<button class="btn btn-default" name="cloud_op" value="test">Test connection</button> '
            . '<button class="btn btn-default" name="cloud_op" value="refresh">Refresh license</button> '
            . '<button class="btn btn-danger" name="cloud_op" value="deactivate" onclick="return confirm(\'Deactivate this install? AI switches back to local processing.\')">Deactivate</button>'
            . '</div></form>';

        $canCloud = in_array($status['state'], ['active', 'unverifiable'], true);
        $scope = 'Ticket AI, cron insights, Autopilot, Copilot, live chat, reply drafts, the diagnostics planner, ToolsAPI calls and push notifications run on Sahdev Cloud. Prompts, intents and runbooks come from Sahdev Cloud (edit them here or in the Sahdev portal), and AI use is charged in Cloud credits.';
        if (CloudProvider::cloudEdition()) {
            // The v6 package has no local AI engine: activation is the switch.
            $html .= '<div class="panel panel-default"><div class="panel-body"><h4>AI processing</h4><p>'
                . ($mode === 'cloud' ? '<span class="label label-success">On</span> ' : '<span class="label label-danger">Off</span> Activate your license above to turn AI on. ')
                . $esc($scope) . '</p></div></div>';
        } else {
            $html .= '<form method="post" class="panel panel-default"><div class="panel-body">' . generate_token('form') . '<h4>AI processing</h4><fieldset>'
                . '<div class="radio"><label><input type="radio" name="processing_mode" value="local" ' . ($mode !== 'cloud' ? 'checked' : '') . '> Local (v5): this WHMCS calls your AI providers directly</label></div>'
                . '<div class="radio"><label><input type="radio" name="processing_mode" value="cloud" ' . ($mode === 'cloud' ? 'checked' : '') . ($canCloud ? '' : ' disabled') . '> Sahdev Cloud (activate the license first)</label></div>'
                . '</fieldset><p class="help-block">' . $esc($scope) . '</p>'
                . '<button class="btn btn-primary" name="cloud_op" value="mode">Save processing mode</button></div></form>';
        }

        $report = CloudMigrator::report($s);
        $html .= '<form method="post" class="panel panel-default"><div class="panel-body">' . generate_token('form') . '<h4>v5 → v6 import and library sync</h4>'
            . '<p>Switching to Sahdev Cloud copies this install\'s prompt overrides, client-chat prompts, intents, knowledgebase, AI providers and task routing to Cloud. Local copies are kept unchanged as a rollback source. Afterwards the Prompt Manager, Intents, Knowledgebase and Client Live Chat pages load from Sahdev Cloud and save back to it. Provider keys are sent over TLS, stored encrypted on Cloud and never sent back.</p>'
            . '<p class="text-muted">' . ($report
                ? 'Last import: ' . $esc($report['at'] ?? '') . ' · ' . $esc(CloudMigrator::summary($report)) . (!empty($report['ok']) ? ' · complete' : ' · with errors: ' . $esc(implode(' ', (array) ($report['errors'] ?? []))))
                : 'Not imported yet.') . '</p>'
            . '<button class="btn btn-default" name="cloud_op" value="sync"' . ($mode === 'cloud' || $canCloud ? '' : ' disabled') . '>Run the import again (safe to repeat)</button> '
            . '<button class="btn btn-default" name="cloud_op" value="verify"' . ($canCloud ? '' : ' disabled') . '>Check 1:1 with Sahdev Cloud</button></div></form>';
        $cursors = CloudLogShipper::cursors();
        $html .= '<form method="post" class="panel panel-default"><div class="panel-body">' . generate_token('form') . '<h4>Logs on Sahdev Cloud</h4>'
            . '<p>Module logs, AI requests and audit, quality scores, Autopilot decisions, tool runs and Copilot operations are sent to Sahdev Cloud (WHMCS logs in the portal). <strong>Metadata only:</strong> ticket and chat text, prompts, AI responses, payloads and tool bodies never leave WHMCS. Up to 2,000 rows per log are sent per run; repeat until nothing is pending.</p>'
            . '<p class="text-muted">' . ($cursors ? 'Sent up to row ' . $esc(implode(', ', array_map(function ($k, $v) { return "{$k} #{$v}"; }, array_keys($cursors), $cursors))) : 'Nothing sent yet.') . '</p>'
            . '<button class="btn btn-default" name="cloud_op" value="logs"' . ($canCloud ? '' : ' disabled') . '>Send logs now</button></div></form>';
        $html .= '</div>';

        return $html;
    }

    /** @return array{0:string,1:string} [alert class, message] */
    private static function handle(string $op): array
    {
        if (in_array($op, ['save', 'activate'], true)) {
            $url = rtrim(trim((string) ($_POST['cloud_base_url'] ?? '')), '/');
            $key = trim((string) ($_POST['cloud_key_id'] ?? ''));
            if ($url !== '' && !self::validUrl($url)) {
                return ['danger', 'Use an https:// Sahdev Cloud URL.'];
            }
            if ($key !== '' && !preg_match('/^[A-Za-z0-9_-]{4,64}$/', $key)) {
                return ['danger', 'That does not look like a Sahdev license key.'];
            }
            $old = Capsule::table('tblsahdevcli_settings')->first();
            $values = [
                'cloud_base_url' => $url !== '' ? $url : null,
                'cloud_key_id' => $key !== '' ? $key : null,
                'cloud_relay_hosts' => substr(trim((string) ($_POST['cloud_relay_hosts'] ?? '')), 0, 2000),
            ];
            $secret = trim((string) ($_POST['cloud_secret'] ?? ''));
            if ($secret !== '') {
                $values['cloud_key_secret_encrypted'] = encrypt($secret);
            }
            if ($secret !== '' || $key !== (string) ($old->cloud_key_id ?? '') || $url !== (string) ($old->cloud_base_url ?? '')) {
                $values['cloud_license_token'] = null; // the stored token belongs to the old key
            }
            Capsule::table('tblsahdevcli_settings')->update($values);
            if ($op === 'save') {
                return ['success', 'Saved.'];
            }
        }

        $client = CloudClient::fromSettings();
        if (in_array($op, ['activate', 'refresh', 'test', 'deactivate', 'sync', 'verify', 'logs'], true) || ($op === 'mode' && ($_POST['processing_mode'] ?? '') === 'cloud')) {
            if (!$client) {
                return ['warning', 'Enter the Sahdev Cloud URL, license key and secret first.'];
            }
        }
        if ($op === 'logs') {
            $r = (new CloudLogShipper($client))->ship();
            $msg = 'Sent ' . array_sum($r['shipped']) . ' log row(s); ' . array_sum($r['pending']) . ' still pending.';

            return $r['errors'] ? ['warning', $msg . ' ' . implode(' ', $r['errors'])] : ['success', $msg];
        }
        if ($op === 'verify') {
            $v = CloudMigrator::verify($client);
            if ($v['error']) {
                return ['danger', $v['error']];
            }
            $lines = array_map(function ($i) { return "{$i[0]} {$i[1]}: {$i[2]}"; }, array_slice($v['issues'], 0, 20));

            return $v['ok']
                ? ['success', 'Everything matches Sahdev Cloud (checked ' . CloudMigrator::summary($v) . ').']
                : ['warning', count($v['issues']) . ' difference(s): ' . implode('; ', $lines) . (count($v['issues']) > 20 ? '; …' : '')];
        }
        if ($op === 'sync') {
            $report = CloudMigrator::run($client);

            return $report['ok']
                ? ['success', 'Imported to Sahdev Cloud: ' . CloudMigrator::summary($report) . '.']
                : ['danger', 'Some items did not import: ' . implode(' ', $report['errors'])];
        }
        if (in_array($op, ['activate', 'refresh', 'test', 'deactivate'], true) && !$client) {
            return ['warning', 'Enter the Sahdev Cloud URL, license key and secret first.'];
        }
        switch ($op) {
            case 'activate':
            case 'refresh':
                $r = LicenseGuard::activate($client, $op === 'activate' ? 'activate' : 'heartbeat');
                if ($r['ok'] && $op === 'activate' && CloudProvider::cloudEdition()) {
                    // v6 package: activation imports the v5 setup (first time) and turns Cloud on.
                    return self::switchToCloud($client, $r['message'] . ' ');
                }

                return [$r['ok'] ? 'success' : 'danger', $r['message']];
            case 'test':
                $r = $client->get('intents');

                return $r['code'] === 200
                    ? ['success', 'Connected. Sahdev Cloud accepted this key, domain (' . $client->domain() . ') and signature.']
                    : ['danger', CloudErrorMapper::message($r['code'], $r['json'])];
            case 'deactivate':
                $r = LicenseGuard::deactivate($client);

                return [$r['ok'] ? 'success' : 'warning', $r['message']];
            case 'mode':
                $mode = ($_POST['processing_mode'] ?? '') === 'cloud' ? 'cloud' : 'local';
                $current = Capsule::table('tblsahdevcli_settings')->first();
                if ($mode === 'cloud' && !in_array(LicenseGuard::status($current)['state'], ['active', 'unverifiable'], true)) {
                    return ['warning', 'Activate the license before switching AI processing to Sahdev Cloud.'];
                }
                if ($mode === 'cloud') {
                    return self::switchToCloud($client, '');
                }
                Capsule::table('tblsahdevcli_settings')->update(['processing_mode' => 'local']);

                return ['success', 'AI now runs locally (v5).'];
        }

        return ['warning', 'Unknown action.'];
    }

    /** First switch: import the v5 setup, so Cloud starts from it; processing stays local if that fails. */
    private static function switchToCloud(CloudClient $client, string $prefix): array
    {
        $current = Capsule::table('tblsahdevcli_settings')->first();
        if (empty($current->cloud_synced_at)) {
            $report = CloudMigrator::run($client);
            if (!$report['ok']) {
                return ['danger', $prefix . 'Could not import your prompts, intents, knowledgebase and providers to Sahdev Cloud, so AI is not switched yet: ' . implode(' ', $report['errors'])];
            }
            $prefix .= 'Imported ' . CloudMigrator::summary($report) . '. ';
        }
        Capsule::table('tblsahdevcli_settings')->update(['processing_mode' => 'cloud']);

        return ['success', $prefix . 'AI now runs on Sahdev Cloud.'];
    }

    /** https, or http for a loopback host (local development). */
    private static function validUrl(string $url): bool
    {
        $p = parse_url($url);
        $scheme = strtolower((string) ($p['scheme'] ?? ''));
        $host = strtolower((string) ($p['host'] ?? ''));

        return $host !== '' && ($scheme === 'https' || ($scheme === 'http' && in_array($host, ['localhost', '127.0.0.1', '::1'], true)));
    }
}
