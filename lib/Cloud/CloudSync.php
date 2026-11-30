<?php

namespace Sahdev\Lib\Cloud;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

use WHMCS\Database\Capsule;

/**
 * Keeps the WHMCS Prompt Manager, Intents, Knowledgebase and Providers pages in step with Sahdev Cloud
 * (sahdev-cloud contracts/v1/sync.md) without changing those pages' forms:
 *
 *  - prompts, intents, runbooks: Cloud is the source of truth. A page view pulls Cloud into the local
 *    tables/files; a page save pushes only the items that changed (last write wins per item).
 *  - providers and routes: one way, WHMCS -> Cloud (keys are decrypted here and sent over TLS; Cloud
 *    never returns them).
 *
 * Nothing is pulled until this install has pushed once (cloud_synced_at), so switching to Cloud
 * never overwrites local work with an empty Cloud library.
 */
class CloudSync
{
    const KINDS = ['prompts', 'chat_prompts', 'intents', 'runbooks', 'providers', 'settings'];
    /** Phase 8: settings that stay with this install (its Cloud connection, machine paths, cron run state). */
    const LOCAL_SETTINGS = '/^(id|created_at|updated_at|processing_mode|cloud_\w+|custom_attachments_dir|\w+_cron_last_\w+|last_cron_success)$/';
    const DRIVERS = ['google', 'openrouter', 'lmstudio', 'replicate'];

    /** @var CloudClient */
    private $client;
    /** @var string */
    private $kbPath;
    /** @var string[] */
    private $errors = [];

    public function __construct(CloudClient $client, ?string $kbPath = null)
    {
        $this->client = $client;
        $this->kbPath = $kbPath ?: dirname(__DIR__, 2) . '/knowledgebase';
    }

    /** Only in Cloud processing mode with the Cloud page filled in. */
    public static function forCurrentInstall(): ?self
    {
        try {
            $s = Capsule::table('tblsahdevcli_settings')->first();
            if (!$s || ($s->processing_mode ?? 'local') !== 'cloud') {
                return null;
            }
            $client = CloudClient::fromSettings($s);

            return $client ? new self($client) : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    public function errors(): array
    {
        return $this->errors;
    }

    /**
     * Wrap an admin page: pull before a view, push the changed items after a save.
     * Returns the page HTML with a one-line sync notice when something went wrong.
     */
    public function aroundPage(array $kinds, callable $render): string
    {
        $isPost = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
        if (!$isPost) {
            $this->pull($kinds);
        }
        $before = $isPost ? $this->snapshot($kinds) : null;
        $html = (string) call_user_func($render);
        if ($isPost) {
            $this->pushChanges($before, $kinds);
        }
        if (!$this->errors) {
            return $html;
        }

        return '<div class="alert alert-warning sahdev-ui" role="status"><strong>Sahdev Cloud sync:</strong> '
            . htmlspecialchars(implode(' ', array_unique($this->errors)), ENT_QUOTES, 'UTF-8') . ' Local changes are saved; they sync on the next save or from the Sahdev Cloud page.</div>' . $html;
    }

    // ----------------------------------------------------------------- local state

    public function snapshot(array $kinds): array
    {
        $snap = [];
        foreach ($kinds as $kind) {
            try {
                $snap[$kind] = $this->read($kind);
            } catch (\Throwable $e) {
                $snap[$kind] = [];
            }
        }

        return $snap;
    }

    private function read(string $kind): array
    {
        $out = [];
        switch ($kind) {
            case 'prompts':
                foreach (Capsule::table('tblsahdevcli_prompt_templates')->get() as $r) {
                    $out[$r->prompt_key] = ['content' => (string) $r->content, 'default' => (string) $r->default_content];
                }
                break;
            case 'chat_prompts':
                // Client live-chat prompt components (Phase 4): the same Cloud prompt keys, from their own table.
                if (Capsule::schema()->hasTable('tblsahdevcli_client_chat_prompts')) {
                    foreach (Capsule::table('tblsahdevcli_client_chat_prompts')->get() as $r) {
                        $out[$r->prompt_key] = ['content' => (string) $r->content, 'default' => (string) $r->default_content];
                    }
                }
                break;
            case 'intents':
                foreach (Capsule::table('tblsahdevcli_intents')->get() as $r) {
                    $out[$r->intent_key] = ['label' => (string) $r->label, 'directive' => (string) $r->directive, 'is_active' => (bool) $r->is_active, 'sort_order' => (int) $r->sort_order];
                }
                break;
            case 'runbooks':
                foreach (is_dir($this->kbPath) ? (glob($this->kbPath . '/*.txt') ?: []) : [] as $file) {
                    $name = basename($file);
                    if (self::validRunbookName($name)) {
                        $out[$name] = ['content' => (string) file_get_contents($file)];
                    }
                }
                break;
            case 'settings':
                // Phase 8: Cloud owns these. *_encrypted columns hold WHMCS encrypt() values; Cloud gets the plain value.
                foreach ((array) Capsule::table('tblsahdevcli_settings')->first() as $key => $value) {
                    if (preg_match(self::LOCAL_SETTINGS, (string) $key)) {
                        continue;
                    }
                    $out[$key] = self::isEncryptedColumn((string) $key) ? self::plain($value) : $value;
                }
                break;
            case 'providers':
                foreach (Capsule::table('tblsahdevcli_providers')->get() as $r) {
                    $out[(string) $r->id] = (array) $r;
                }
                $s = Capsule::table('tblsahdevcli_settings')->first();
                $out['__routes'] = ['primary' => (int) ($s->primary_provider_id ?? 0), 'fallback' => (int) ($s->fallback_provider_id ?? 0), 'map' => (string) ($s->task_provider_map ?? '')];
                break;
        }

        return $out;
    }

    // ----------------------------------------------------------------- push

    /** Push every item that differs between $before and now. */
    public function pushChanges(array $before, array $kinds): void
    {
        $after = $this->snapshot($kinds);
        foreach ($kinds as $kind) {
            $old = $before[$kind] ?? [];
            $new = $after[$kind] ?? [];
            if ($kind === 'providers') {
                $this->pushProviders($old, $new);
                continue;
            }
            if ($kind === 'settings') {
                $changed = [];
                foreach ($new as $key => $value) {
                    if (!array_key_exists($key, $old) || $old[$key] !== $value) {
                        $changed[$key] = $value;
                    }
                }
                if ($changed) {
                    $this->call('PUT', 'settings', ['settings' => (object) $changed]);
                }
                continue;
            }
            foreach ($new as $key => $item) {
                if (!array_key_exists($key, $old) || $old[$key] !== $item) {
                    $this->pushItem($kind, (string) $key, $item);
                }
            }
            foreach (array_diff_key($old, $new) as $key => $item) {
                $this->deleteItem($kind, (string) $key);
            }
        }
    }

    /** "Sync now": push the whole local library, providers and routes, then mark the install synced. */
    public function pushAll(): bool
    {
        $now = $this->snapshot(self::KINDS);
        foreach (['prompts', 'chat_prompts', 'intents', 'runbooks'] as $kind) {
            foreach ($now[$kind] as $key => $item) {
                $this->pushItem($kind, (string) $key, $item);
            }
        }
        $this->pushProviders([], $now['providers'], true);
        $this->call('PUT', 'settings', ['settings' => (object) $now['settings']]);
        if (!$this->errors) {
            Capsule::table('tblsahdevcli_settings')->update(['cloud_synced_at' => date('Y-m-d H:i:s')]);
        }

        return !$this->errors;
    }

    private function pushItem(string $kind, string $key, array $item): void
    {
        switch ($kind) {
            case 'prompts':
            case 'chat_prompts':
                // An unchanged default is not an override; diagnostic prompts stay in WHMCS (Cloud answers 404; the planner prompt travels with each diagnostics/plan call).
                $content = $item['content'] === $item['default'] ? '' : $item['content'];
                $this->call('PUT', 'prompts/' . rawurlencode($key), ['content' => $content], [404]);
                break;
            case 'intents':
                $this->call('PUT', 'intents/' . rawurlencode($key), $item);
                break;
            case 'runbooks':
                $this->call('PUT', 'runbooks/' . rawurlencode($key), ['content' => $item['content']]);
                break;
        }
    }

    private function deleteItem(string $kind, string $key): void
    {
        if ($kind === 'prompts' || $kind === 'chat_prompts') {
            $this->call('PUT', 'prompts/' . rawurlencode($key), ['content' => ''], [404]);
        } elseif ($kind === 'intents' || $kind === 'runbooks') {
            $this->call('DELETE', $kind . '/' . rawurlencode($key), null);
        }
    }

    private function pushProviders(array $old, array $new, bool $all = false): void
    {
        $routesOld = $old['__routes'] ?? null;
        $routesNew = $new['__routes'] ?? null;
        unset($old['__routes'], $new['__routes']);
        $changed = false;
        foreach ($new as $id => $row) {
            if ($all || !isset($old[$id]) || $old[$id] !== $row) {
                $keyChanged = $all || !isset($old[$id]) || ($old[$id]['api_key'] ?? null) !== ($row['api_key'] ?? null);
                $this->pushProvider((string) $id, $row, $keyChanged);
                $changed = true;
            }
        }
        foreach (array_diff_key($old, $new) as $id => $row) {
            $this->call('DELETE', 'providers/' . rawurlencode((string) $id), null);
            $changed = true;
        }
        if ($all || $changed || $routesOld !== $routesNew) {
            $this->pushRoutes($routesNew ?: ['primary' => 0, 'fallback' => 0, 'map' => ''], array_keys($new));
        }
    }

    private function pushProvider(string $id, array $row, bool $sendKey): void
    {
        $body = self::providerBody($id, $row);
        if ($body === null) {
            $this->errors[] = "Provider '" . ($row['name'] ?? $id) . "' (" . ($row['provider_type'] ?? '') . ') is not supported on Sahdev Cloud and was not synced.';

            return;
        }
        if ($sendKey && !empty($row['api_key']) && function_exists('decrypt')) {
            $body['api_key'] = (string) decrypt($row['api_key']);
        }
        $this->call('PUT', 'providers/' . rawurlencode($id), $body);
    }

    /** The Cloud form of one tblsahdevcli_providers row (without the key), or null if Cloud has no such driver. */
    public static function providerBody(string $id, array $row): ?array
    {
        $url = trim((string) ($row['api_url'] ?? ''));
        $type = strtolower(trim((string) ($row['provider_type'] ?? '')));
        if (stripos($url, 'openrouter.ai') !== false) {
            $type = 'openrouter'; // v5 initializeProvider rule
        }
        if (!in_array($type, self::DRIVERS, true)) {
            return null;
        }

        return [
            'name' => substr((string) ($row['name'] ?? 'Provider ' . $id), 0, 120),
            'driver' => $type,
            'base_url' => $url !== '' ? $url : null,
            'model' => (string) ($row['model_name'] ?? '') !== '' ? (string) $row['model_name'] : null,
            'active' => !empty($row['is_active']),
        ];
    }

    private function pushRoutes(array $routes, array $providerIds): void
    {
        $this->call('PUT', 'routes', self::routesBody($routes, $providerIds));
    }

    /** primary/fallback/task_provider_map -> the Cloud routes body (only providers that exist locally). */
    public static function routesBody(array $routes, array $providerIds): array
    {
        $ref = function ($id) use ($providerIds) {
            // array_keys() turns numeric ids into ints, so compare as ints.
            return ((int) $id > 0 && in_array((int) $id, array_map('intval', $providerIds), true)) ? 'provider:' . (int) $id : null;
        };
        $tasks = [];
        foreach ((array) json_decode((string) ($routes['map'] ?? ''), true) as $task => $id) {
            if (is_string($task) && preg_match('/^[a-z_]{1,60}$/', $task)) {
                $tasks[$task] = $ref($id);
            }
        }
        $fallback = (int) ($routes['fallback'] ?? 0) !== (int) ($routes['primary'] ?? 0) ? $ref($routes['fallback'] ?? 0) : null;

        return ['default' => ['primary' => $ref($routes['primary'] ?? 0), 'fallback' => $fallback], 'tasks' => (object) $tasks];
    }

    // ----------------------------------------------------------------- pull

    /** Bring the local tables/files in line with Cloud. Skipped until the first push. */
    public function pull(array $kinds): void
    {
        $s = Capsule::table('tblsahdevcli_settings')->first();
        if (empty($s->cloud_synced_at)) {
            return;
        }
        if (in_array('settings', $kinds, true)) {
            $this->pullSettings((array) $s);
        }
        $kinds = array_values(array_intersect($kinds, ['prompts', 'chat_prompts', 'intents', 'runbooks']));
        if (!$kinds) {
            return;
        }
        $resp = $this->client->get('library');
        if ($resp['code'] !== 200) {
            $this->errors[] = 'Could not load from Sahdev Cloud: ' . CloudErrorMapper::message($resp['code'], $resp['json']) . ' Showing the local copy.';

            return;
        }
        $lib = $resp['json'];
        try {
            if (in_array('prompts', $kinds, true)) {
                $overrides = array_column((array) ($lib['prompts'] ?? []), 'content', 'key');
                foreach (Capsule::table('tblsahdevcli_prompt_templates')->get() as $r) {
                    $content = array_key_exists($r->prompt_key, $overrides) ? (string) $overrides[$r->prompt_key] : (string) $r->default_content;
                    // Only keys Cloud manages; diagnostic prompts stay in WHMCS.
                    if (in_array($r->prompt_key, (array) ($lib['prompt_keys'] ?? []), true) && $content !== (string) $r->content) {
                        Capsule::table('tblsahdevcli_prompt_templates')->where('id', $r->id)->update(['content' => $content, 'updated_at' => date('Y-m-d H:i:s')]);
                    }
                }
            }
            if (in_array('chat_prompts', $kinds, true) && Capsule::schema()->hasTable('tblsahdevcli_client_chat_prompts')) {
                $overrides = array_column((array) ($lib['prompts'] ?? []), 'content', 'key');
                foreach (Capsule::table('tblsahdevcli_client_chat_prompts')->get() as $r) {
                    $content = array_key_exists($r->prompt_key, $overrides) ? (string) $overrides[$r->prompt_key] : (string) $r->default_content;
                    if (in_array($r->prompt_key, (array) ($lib['prompt_keys'] ?? []), true) && $content !== (string) $r->content) {
                        Capsule::table('tblsahdevcli_client_chat_prompts')->where('id', $r->id)->update(['content' => $content, 'updated_at' => date('Y-m-d H:i:s')]);
                    }
                }
            }
            if (in_array('intents', $kinds, true)) {
                $remote = [];
                foreach ((array) ($lib['intents'] ?? []) as $i) {
                    $key = (string) ($i['key'] ?? '');
                    if ($key === '' || strlen($key) > 32) {
                        continue; // local intent_key is varchar(32)
                    }
                    $remote[$key] = true;
                    $row = ['label' => substr((string) $i['label'], 0, 64), 'directive' => (string) $i['directive'], 'is_active' => !empty($i['is_active']) ? 1 : 0, 'sort_order' => (int) $i['sort_order']];
                    if (Capsule::table('tblsahdevcli_intents')->where('intent_key', $key)->exists()) {
                        Capsule::table('tblsahdevcli_intents')->where('intent_key', $key)->update($row);
                    } else {
                        Capsule::table('tblsahdevcli_intents')->insert($row + ['intent_key' => $key, 'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s')]);
                    }
                }
                foreach (Capsule::table('tblsahdevcli_intents')->get() as $r) {
                    if (!isset($remote[$r->intent_key])) {
                        Capsule::table('tblsahdevcli_intents')->where('id', $r->id)->delete();
                    }
                }
            }
            if (in_array('runbooks', $kinds, true)) {
                if (!is_dir($this->kbPath)) {
                    @mkdir($this->kbPath, 0755, true);
                }
                $keep = [];
                foreach ((array) ($lib['runbooks'] ?? []) as $rb) {
                    $name = (string) ($rb['name'] ?? '');
                    if (!self::validRunbookName($name) || empty($rb['is_active'])) {
                        continue;
                    }
                    $keep[$name] = true;
                    $file = $this->kbPath . '/' . $name;
                    if (!is_file($file) || file_get_contents($file) !== (string) $rb['content']) {
                        file_put_contents($file, (string) $rb['content']);
                    }
                }
                foreach (glob($this->kbPath . '/*.txt') ?: [] as $file) {
                    if (!isset($keep[basename($file)])) {
                        @unlink($file);
                    }
                }
            }
        } catch (\Throwable $e) {
            $this->errors[] = 'Applying the Sahdev Cloud library failed locally.';
            error_log('Sahdev CloudSync pull: ' . $e->getMessage());
        }
    }

    // ----------------------------------------------------------------- helpers

    private function call(string $method, string $path, ?array $body, array $ignore = []): void
    {
        try {
            $resp = $method === 'GET' ? $this->client->get($path) : $this->client->request($method, $path, $body);
        } catch (\Throwable $e) {
            $resp = ['code' => 0, 'json' => []];
        }
        if ($resp['code'] !== 200 && !in_array($resp['code'], $ignore, true)) {
            $this->errors[] = CloudErrorMapper::message($resp['code'], $resp['json']);
        }
    }


    private static function validRunbookName(string $name): bool
    {
        return preg_match('/^[A-Za-z0-9_-]{1,100}\.txt$/', $name) === 1;
    }

    // ----------------------------------------------------------------- settings (Phase 8)

    /**
     * Cloud wins: write Cloud's value into every local column that differs, so all existing code keeps
     * reading tblsahdevcli_settings. Columns this install does not have (an older schema) are skipped.
     */
    private function pullSettings(array $local): void
    {
        $resp = $this->client->get('settings');
        if ($resp['code'] !== 200) {
            $this->errors[] = 'Could not load settings from Sahdev Cloud: ' . CloudErrorMapper::message($resp['code'], $resp['json']) . ' Using the local copy.';

            return;
        }
        $update = [];
        foreach ((array) ($resp['json']['settings'] ?? []) as $key => $value) {
            if (!array_key_exists($key, $local) || preg_match(self::LOCAL_SETTINGS, (string) $key)) {
                continue;
            }
            $encrypted = self::isEncryptedColumn((string) $key);
            if (self::sameSetting($encrypted ? self::plain($local[$key]) : $local[$key], $value)) {
                continue;
            }
            $db = is_bool($value) ? ($value ? 1 : 0) : $value;
            $update[$key] = $encrypted && $db !== null && $db !== '' && function_exists('encrypt') ? encrypt((string) $db) : $db;
        }
        if ($update) {
            Capsule::table('tblsahdevcli_settings')->update($update);
        }
    }

    /** A local column value and Cloud's typed value mean the same thing ('1' = true, '0.70' = 0.7, null = ''). */
    public static function sameSetting($local, $cloud): bool
    {
        if (is_bool($cloud)) {
            return (bool) (int) $local === $cloud;
        }
        if ($cloud === null || $cloud === '') {
            return $local === null || $local === '';
        }
        if ($local === null) {
            return false;
        }
        if (is_numeric($local) && is_numeric($cloud)) {
            return (float) $local == (float) $cloud;
        }

        return (string) $local === (string) $cloud;
    }

    private static function isEncryptedColumn(string $key): bool
    {
        return substr($key, -10) === '_encrypted';
    }

    private static function plain($value)
    {
        return $value !== null && $value !== '' && function_exists('decrypt') ? (string) decrypt((string) $value) : $value;
    }
}
