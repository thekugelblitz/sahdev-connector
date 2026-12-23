<?php

namespace SahdevCloud\Lib\Cloud;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

use SahdevCloud\Lib\PermissionService;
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
            \SahdevCloud\Lib\SchemaManager::ensureSettingsColumns();
        } catch (\Throwable $e) {
            // Columns may already exist; the page reads with fallbacks.
        }

        $notice = null;
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
            check_token('WHMCS.admin.default');
            $op = (string) ($_POST['cloud_op'] ?? '');
            try {
                $notice = self::handle($op);
            } catch (\Throwable $e) {
                $notice = ['danger', 'The change could not be saved. Check the module logs and retry.'];
                error_log('Sahdev Cloud settings: ' . $e->getMessage());
            }
            if ($notice[0] === 'success' && in_array($op, ['update_run', 'update_rollback'], true)) {
                // This request still runs the old code; reload so the page comes from the new files.
                $_SESSION['sahdev_update_notice'] = $notice[1];

                return '<div class="sahdev-ui"><div class="alert alert-success" role="status">' . htmlspecialchars($notice[1], ENT_QUOTES, 'UTF-8') . ' Reloading…</div></div>'
                    . '<script>location.replace("addonmodules.php?module=sahdevcloud&action=sahdev_cloud");</script>';
            }
        } elseif (!empty($_SESSION['sahdev_update_notice'])) {
            $notice = ['success', (string) $_SESSION['sahdev_update_notice']];
            unset($_SESSION['sahdev_update_notice']);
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

        $canCloud = in_array($status['state'], ['active', 'unverifiable'], true);
        $html = '<div class="sahdev-page-container sahdev-ui"><div class="sdv-settings-header"><div><h2 class="sdv-settings-title">Sahdev Cloud</h2>'
            . '<p class="sdv-settings-subtitle">AI runs on Sahdev Cloud. Ticket data is gathered and scrubbed here first, and calls are signed, outbound HTTPS only.</p></div></div>';
        if ($notice) {
            $html .= '<div class="alert alert-' . $esc($notice[0]) . '" role="' . ($notice[0] === 'success' ? 'status' : 'alert') . '">' . $esc($notice[1]) . '</div>';
        }

        // The connector has no local AI engine: an active license is what turns AI on.
        $html .= '<form method="post" class="sdv-card" data-sdv-settings>' . generate_token('form') . '<div class="sdv-card-header"><h3 class="sdv-card-title">Status</h3><span><span class="label label-' . ($canCloud ? 'success">AI is on' : 'danger">AI is off') . '</span> '
            . '<span class="label label-' . $badge . '">License ' . $esc(str_replace('_', ' ', $status['state'])) . '</span></span></div><div class="sdv-card-body"><p>' . $esc($status['message']) . ($canCloud ? '' : ' Activate your license below to turn AI on.') . '</p>';
        if ($payload) {
            $html .= '<div class="table-responsive"><table class="table"><tr><th scope="row">Plan</th><td>' . $esc($payload['plan'] ?? '') . '</td></tr>'
                . '<tr><th scope="row">Balance</th><td>' . $esc(CloudBanner::money($payload)) . ' at the last check</td></tr>'
                . '<tr><th scope="row">Features</th><td>' . $esc(implode(', ', (array) ($payload['features'] ?? []))) . '</td></tr>'
                . '<tr><th scope="row">Domain and instance</th><td>' . $esc(($payload['domain'] ?? '') . ' / ' . ($payload['instance_id'] ?? '')) . '</td></tr></table></div>';
        }
        $html .= '<p class="text-muted">Last check: ' . $esc($s->cloud_last_heartbeat ?? 'never') . '</p>'
            . (($s->cloud_last_error ?? '') !== '' ? '<p class="text-danger">Last error: ' . $esc($s->cloud_last_error) . '</p>' : '')
            . '<button class="btn btn-default" name="cloud_op" value="test">Test connection</button> '
            . '<button class="btn btn-default" name="cloud_op" value="refresh">Refresh license</button> '
            . BridgePage::cloudButton('Open Sahdev Cloud', '/portal') . '</div></form>';

        $html .= self::updatesCard($s, $esc, $canCloud);
        $html .= self::contextCard($esc);

        $html .= '<form method="post" class="sdv-card" data-sdv-settings>' . generate_token('form') . '<div class="sdv-card-header"><h3 class="sdv-card-title">Connection</h3><span data-sdv-dirty role="status" class="text-muted"></span></div><div class="sdv-card-body">'
            . '<div class="form-group"><label for="sdv-cloud-url">Sahdev Cloud URL</label><input type="url" id="sdv-cloud-url" class="form-control" name="cloud_base_url" maxlength="255" placeholder="' . $esc(BridgePage::DEFAULT_CLOUD_URL) . '" value="' . $esc($s->cloud_base_url ?? '') . '"></div>'
            . '<div class="form-group"><label for="sdv-cloud-key">License key</label><input type="text" id="sdv-cloud-key" class="form-control" name="cloud_key_id" maxlength="64" placeholder="sk_…" autocomplete="off" spellcheck="false" value="' . $esc($s->cloud_key_id ?? '') . '"></div>'
            . '<div class="form-group"><label for="sdv-cloud-secret">License secret</label><input id="sdv-cloud-secret" type="password" autocomplete="new-password" class="form-control" name="cloud_secret" maxlength="200" placeholder="' . (!empty($s->cloud_key_secret_encrypted) ? 'Stored. Leave empty to keep it.' : 'Shown once in the Sahdev portal') . '"></div>'
            . '<div class="form-group"><label for="sdv-cloud-relay">Relay hosts (optional)</label><textarea id="sdv-cloud-relay" class="form-control" name="cloud_relay_hosts" rows="2" placeholder="192.168.1.20:1234">' . $esc($s->cloud_relay_hosts ?? '') . '</textarea><p class="help-block">Private AI endpoints (LM Studio) that Sahdev Cloud may ask this server to call, as host:port. Your local LM Studio providers are always allowed.</p></div>'
            // First button: what Enter in a field does.
            . '<button class="btn ' . ($canCloud ? 'btn-primary' : 'btn-default') . '" name="cloud_op" value="save">Save</button> '
            . '<button class="btn ' . ($canCloud ? 'btn-default' : 'btn-primary') . '" name="cloud_op" value="activate">Save and activate</button></div></form>';

        $report = CloudMigrator::report($s);
        $cursors = CloudLogShipper::cursors();
        $html .= '<details class="sdv-card"' . ($report && empty($report['ok']) ? ' open' : '') . '><summary class="sdv-card-header"><span class="sdv-card-title">Maintenance</span><span class="text-muted">Import, logs, deactivation <i class="fas fa-chevron-down" aria-hidden="true"></i></span></summary><div class="sdv-card-body">'
            . '<form method="post" data-sdv-settings>' . generate_token('form') . '<h4>Import to Sahdev Cloud</h4>'
            . '<p>Copies this install\'s prompt overrides, client-chat prompts, intents, knowledgebase, AI providers and task routing to Sahdev Cloud. Safe to repeat; local copies are kept. Provider keys are sent over TLS, stored encrypted and never sent back.</p>'
            . '<p class="text-muted">' . ($report
                ? 'Last import: ' . $esc($report['at'] ?? '') . ' · ' . $esc(CloudMigrator::summary($report)) . (!empty($report['ok']) ? ' · complete' : ' · with errors: ' . $esc(implode(' ', (array) ($report['errors'] ?? []))))
                : 'Not imported yet.') . '</p>'
            . '<button class="btn btn-default" name="cloud_op" value="sync"' . ($canCloud ? '' : ' disabled') . '>Run the import again</button> '
            . '<button class="btn btn-default" name="cloud_op" value="verify"' . ($canCloud ? '' : ' disabled') . '>Compare with Sahdev Cloud</button></form><hr>'
            . '<form method="post" data-sdv-settings>' . generate_token('form') . '<h4>Logs on Sahdev Cloud</h4>'
            . '<p>Module logs, AI requests and audit, quality scores, Autopilot decisions, tool runs and Copilot operations are sent to Sahdev Cloud (WHMCS logs in the portal). Each entry is sent in full, as this plugin logs it (prompts and AI responses, tool request and response bodies, Copilot parameters and state); keys and passwords are masked first. Up to 2,000 rows per log are sent per run; repeat until nothing is pending.</p>'
            . '<p class="text-muted">' . ($cursors ? 'Sent up to row ' . $esc(implode(', ', array_map(function ($k, $v) { return "{$k} #{$v}"; }, array_keys($cursors), $cursors))) : 'Nothing sent yet.') . '</p>'
            . '<button class="btn btn-default" name="cloud_op" value="logs"' . ($canCloud ? '' : ' disabled') . '>Send logs now</button></form><hr>'
            . '<form method="post" data-sdv-settings>' . generate_token('form') . '<h4>Deactivate this install</h4><p>AI features stop until you activate again. Tickets and live chat with staff keep working.</p>'
            . '<button class="btn btn-danger" name="cloud_op" value="deactivate" onclick="return confirm(\'Deactivate this install? AI features stop until you activate again.\')">Deactivate</button></form>'
            . '</div></details></div>';

        return $html . BridgePage::script();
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
        if (in_array($op, ['activate', 'refresh', 'test', 'deactivate', 'sync', 'verify', 'logs'], true)) {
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
        if (in_array($op, ['activate', 'refresh', 'test', 'deactivate', 'update_check', 'update_run'], true) && !$client) {
            return ['warning', 'Enter the Sahdev Cloud URL, license key and secret first.'];
        }
        if (in_array($op, ['update_run', 'update_rollback'], true) && !PermissionService::isSuperAdmin()) {
            return ['danger', 'Only a full administrator can install or roll back updates.'];
        }
        switch ($op) {
            case 'update_check':
                $r = LicenseGuard::activate($client, 'heartbeat');
                if (!$r['ok']) {
                    return ['danger', $r['message']];
                }
                $u = ConnectorUpdater::check(Capsule::table('tblsahdevcli_settings')->first());

                return $u['available']
                    ? ['info', 'Version ' . $u['latest']['version'] . ' is available. You have ' . $u['installed'] . '.']
                    : ['success', 'You have the latest version (' . $u['installed'] . ').'];
            case 'update_run':
                $r = ConnectorUpdater::update($client, Capsule::table('tblsahdevcli_settings')->first());

                return [$r['ok'] ? 'success' : 'danger', $r['message']];
            case 'update_rollback':
                $r = ConnectorUpdater::rollback();

                return [$r['ok'] ? 'success' : 'danger', $r['message']];
            case 'activate':
            case 'refresh':
                $r = LicenseGuard::activate($client, $op === 'activate' ? 'activate' : 'heartbeat');
                if ($r['ok'] && $op === 'activate') {
                    // First activation sends this install's setup to Cloud, so Cloud starts from it.
                    return self::firstSync($client, $r['message'] . ' ');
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

        }

        return ['warning', 'Unknown action.'];
    }

    /**
     * Engine 1 vs Engine 2 over the last 30 days: what each would send per ticket, what chats gained, and
     * the customer memory kept. Sizes are counted only while Engine 2 runs.
     */
    private static function contextCard(callable $esc): string
    {
        require_once dirname(__DIR__) . '/ContextEngine.php';
        $st = \SahdevCloud\Lib\ContextEngine::stats(30);
        $v2 = $st['engine'] === \SahdevCloud\Lib\ContextEngine::V2;
        // Sahdev Cloud names the engines ACE 1 to 4. ACE 3 and 4 run on Engine 2 here; only ACE 4 (client memory) is told to WHMCS.
        $ace4 = $v2 && \SahdevCloud\Lib\ContextEngine::hasClientMemory();
        $tokens = function (int $chars) { return number_format((int) round($chars / 4)); };
        $rows = '';
        if ($st['ticket']) {
            $t = $st['ticket'];
            $change = $t['before'] > 0 ? (int) round(($t['after'] - $t['before']) * 100 / $t['before']) : 0;
            $rows .= '<tr><th scope="row">Tickets</th><td>' . number_format($t['n']) . ' AI requests. Engine 1 would send about ' . $tokens($t['before'])
                . ' tokens of ticket context each; Engine 2 sent about ' . $tokens($t['after']) . ' (' . ($change >= 0 ? '+' : '') . $change . '%), with customer memory and facts added and long tickets shortened.</td></tr>';
        }
        if ($st['chat']) {
            $rows .= '<tr><th scope="row">Live chats</th><td>' . number_format($st['chat']['n']) . ' AI replies and staff drafts. Engine 2 added about ' . $tokens($st['chat']['after']) . ' tokens of customer memory each.</td></tr>';
        }
        if ($st['memory']) {
            $m = $st['memory'];
            $rows .= '<tr><th scope="row">Memory</th><td>' . number_format($m['rows']) . ' conversations kept, ' . number_format($m['summarized']) . ' with an AI summary'
                . ($m['failed'] ? ', ' . number_format($m['failed']) . ' could not be summarized' : '') . '. Kept ' . (int) $st['keep_days'] . ' days'
                . ($m['oldest'] !== '' ? ' (oldest from ' . $esc(substr($m['oldest'], 0, 10)) . ')' : '') . ', ' . ($st['scope'] === 'contact' ? 'per person' : 'per client account') . '.</td></tr>';
        }

        return '<div class="sdv-card"><div class="sdv-card-header"><h3 class="sdv-card-title">Context Engine</h3><span class="label label-' . ($ace4 ? 'success">ACE 4 on' : ($v2 ? 'success">Engine 2 on' : 'default">Engine 1 on')) . '</span></div><div class="sdv-card-body">'
            . '<p>What the AI reads about tickets and live chats, last 30 days. Change the engine, how long memory is kept and whose conversations it holds in Sahdev Cloud: Settings &gt; Privacy &amp; AI context.'
            . ($ace4 ? ' ACE 4 is Engine 2 in WHMCS, plus client memory and a picking step in Sahdev Cloud, so the rows below still say Engine 2.'
                : ($v2 ? ' ACE 3 in Sahdev Cloud also shows as Engine 2 here: its extra step runs in Sahdev Cloud.' : '')) . '</p>'
            . ($rows !== '' ? '<div class="table-responsive"><table class="table">' . $rows . '</table></div>'
                : '<p class="text-muted">' . ($v2 ? 'No numbers yet. They appear after the next AI request.' : 'Engine 1 does not measure this. Turn on Engine 2 to compare.') . '</p>')
            . '</div></div>';
    }

    /** Installed and latest version, What's new, and the Update / Roll back buttons (full administrators only). */
    private static function updatesCard($s, callable $esc, bool $canCloud): string
    {
        $u = ConnectorUpdater::check($s);
        $latest = $u['latest'];
        $checked = ConnectorUpdater::latest($s)['checked_at'];
        $super = PermissionService::isSuperAdmin();
        $backup = ConnectorUpdater::backups()[0] ?? null;
        $byHand = ConnectorUpdater::byHand();
        $released = $latest && !empty($latest['published_at']) ? ' · released ' . date('j M Y', (int) strtotime((string) $latest['published_at'])) : '';

        $html = '<form method="post" class="sdv-card" id="sahdev-updates" data-sdv-settings>' . generate_token('form')
            . '<div class="sdv-card-header"><h3 class="sdv-card-title">Updates</h3><span class="label label-' . ($u['available'] ? 'warning">Update available' : ($latest ? 'success">Up to date' : 'default">Not checked yet')) . '</span></div><div class="sdv-card-body">'
            . '<div class="table-responsive"><table class="table"><tr><th scope="row">Installed</th><td>' . $esc($u['installed'] !== '' ? $u['installed'] : 'unknown') . '</td></tr>'
            . '<tr><th scope="row">Latest</th><td>' . ($latest ? $esc($latest['version'] . $released) : 'Not known yet') . '</td></tr></table></div>';
        if ($u['available'] && trim((string) ($latest['notes'] ?? '')) !== '') {
            $html .= '<details open><summary>What\'s new in ' . $esc($latest['version']) . '</summary><div style="white-space:pre-wrap" class="text-muted">' . $esc($latest['notes']) . '</div></details>';
        }
        $html .= '<p class="text-muted">Checked ' . $esc($checked ?: 'never') . '. Updates come only from Sahdev Cloud and must carry the Sahdev release signature. The installed version is zipped first, so you can go back.</p>'
            . '<button class="btn btn-default" name="cloud_op" value="update_check"' . ($canCloud ? '' : ' disabled') . '>Check for updates</button> ';
        if ($u['available'] && $super && $byHand === null) {
            $html .= '<button class="btn btn-primary" name="cloud_op" value="update_run" onclick="return confirm(' . $esc(json_encode('Update the Sahdev Connector to ' . $latest['version'] . ' now? It takes a few seconds.')) . ')">Update to ' . $esc($latest['version']) . '</button> ';
        }
        if ($backup && $super) {
            $html .= '<button class="btn btn-default" name="cloud_op" value="update_rollback" onclick="return confirm(' . $esc(json_encode('Go back to version ' . $backup['version'] . '?')) . ')">Roll back to ' . $esc($backup['version']) . '</button>';
        }
        if ($u['available'] && !$super) {
            $html .= '<p class="text-muted">Only a full administrator can install updates.</p>';
        }
        if ($byHand !== null) {
            // The Update button would only fail here, so hand over the zip instead (Cloud asks for the portal sign-in).
            $html .= '<div class="alert alert-warning" role="status" style="margin-top:12px">' . $esc($byHand)
                . ' Download the zip from Sahdev Cloud, back up <code>modules/addons/sahdevcloud</code>, then upload the zip\'s <code>modules</code> folder into your WHMCS folder over the old one. Do not deactivate the addon.'
                . '<p style="margin:10px 0 0">' . BridgePage::cloudButton('Download zip', ConnectorUpdater::DOWNLOAD_PATH) . ' '
                . BridgePage::cloudButton('Install guide', ConnectorUpdater::GUIDE_PATH) . '</p></div>';
        }

        return $html . '</div></form>';
    }

    /** First activation: send this install's prompts, intents, knowledgebase and providers to Cloud (once). */
    private static function firstSync(CloudClient $client, string $prefix): array
    {
        $current = Capsule::table('tblsahdevcli_settings')->first();
        if (empty($current->cloud_synced_at)) {
            $report = CloudMigrator::run($client);
            if (!$report['ok']) {
                return ['warning', $prefix . 'Activated, but some of your setup did not reach Sahdev Cloud yet (use "Run the import again" below): ' . implode(' ', $report['errors'])];
            }
            $prefix .= 'Imported ' . CloudMigrator::summary($report) . '. ';
        }

        return ['success', $prefix . 'AI runs on Sahdev Cloud.'];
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
