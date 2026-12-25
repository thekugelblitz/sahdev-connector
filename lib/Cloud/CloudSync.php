<?php

namespace SahdevCloud\Lib\Cloud;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

use WHMCS\Database\Capsule;

/**
 * Keeps the local prompt, intent, runbook, provider and settings copies in step with Sahdev Cloud
 * (sahdev-cloud contracts/v1/sync.md). WHMCS has no editor for most of them any more (lib/Cloud/BridgePage):
 *
 *  - prompts, intents, runbooks: Cloud is the source of truth. Every page view and cron run pulls Cloud into the local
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
    /** What every admin page view and cron run pulls: WHMCS has no editor for these, so it mirrors all of Cloud's (one library call). */
    const MIRROR = ['settings', 'prompts', 'chat_prompts', 'intents', 'runbooks'];
    /** Phase 8: settings that stay with this install (its Cloud connection, machine paths, cron run state). */
    const LOCAL_SETTINGS = '/^(id|created_at|updated_at|processing_mode|cloud_\w+|custom_attachments_dir|scrub_\w+|context_enrichment_hosting|diagnostic_policy_json|tools_execution_cron_lock_until|\w+_cron_last_\w+|last_cron_success|primary_provider_id|fallback_provider_id|task_provider_map|copilot_primary_provider_id|copilot_fallback_provider_id|client_chat_provider_id|client_chat_fallback_provider_id)$/';
    /** Tasks with their own primary and fallback pickers outside the task map: Cloud task => [settings primary, settings fallback]. */
    const ROLE_TASKS = ['copilot' => ['copilot_primary_provider_id', 'copilot_fallback_provider_id'], 'client_chat' => ['client_chat_provider_id', 'client_chat_fallback_provider_id'], 'planner' => ['planner_provider', 'planner_fallback']];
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

    /** Once the Cloud page is filled in. */
    public static function forCurrentInstall(): ?self
    {
        try {
            $s = Capsule::table('tblsahdevcli_settings')->first();
            if (!$s) {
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
            . htmlspecialchars(implode(' ', array_unique($this->errors)), ENT_QUOTES, 'UTF-8') . ' Local changes are saved. Settings are sent again on the next Sahdev page view or cron run; other items sync on the next save or from the Sahdev Cloud page.</div>' . $html;
    }

    /**
     * Sahdev Cloud owns the providers and the task routes; the AI Providers page and the provider
     * pickers show Cloud's list. Rows match on the WHMCS provider id (Cloud's external id). API keys
     * never come back from Cloud, so stored keys are left alone; a provider Cloud no longer has is
     * switched off here, not deleted.
     */
    private function pullProviders(array $providers, array $routes): void
    {
        $now = date('Y-m-d H:i:s');
        $seen = [];
        foreach ($providers as $p) {
            $id = (int) ($p['external_id'] ?? 0);
            if ($id <= 0) {
                continue;
            }
            $seen[$id] = true;
            $row = ['name' => mb_substr((string) ($p['name'] ?? ''), 0, 255), 'model_name' => (string) ($p['model'] ?? ''), 'is_active' => !empty($p['active']) ? 1 : 0, 'updated_at' => $now];
            if (Capsule::table('tblsahdevcli_providers')->where('id', $id)->exists()) {
                Capsule::table('tblsahdevcli_providers')->where('id', $id)->update($row);
            } else {
                Capsule::table('tblsahdevcli_providers')->insert($row + ['id' => $id, 'provider_type' => (string) ($p['driver'] ?? ''), 'api_key' => '', 'api_url' => (string) ($p['base_url'] ?? ''), 'created_at' => $now]);
            }
        }
        foreach (Capsule::table('tblsahdevcli_providers')->where('is_active', 1)->whereNull('cloud_model_id')->pluck('id') as $id) {
            if (!isset($seen[(int) $id])) {
                Capsule::table('tblsahdevcli_providers')->where('id', $id)->update(['is_active' => 0, 'updated_at' => $now]);
            }
        }
        // Cloud's routes back into the form: default primary/fallback and the per-task map.
        $ref = function ($r) {
            if (preg_match('/^platform_model:(\d+)$/', (string) $r, $m)) {
                return (int) Capsule::table('tblsahdevcli_providers')->where('cloud_model_id', (int) $m[1])->value('id');
            }

            return preg_match('/^provider:(\d+)$/', (string) $r, $m) ? (int) $m[1] : 0;
        };
        $map = [];
        foreach ($routes as $task => $route) {
            if ($task !== 'default' && !isset(self::ROLE_TASKS[$task]) && ($id = $ref($route['primary'] ?? null)) > 0) {
                $map[$task] = $id;
            }
        }
        $update = ['task_provider_map' => $map ? json_encode($map) : null];
        if (($primary = $ref($routes['default']['primary'] ?? null)) > 0) {
            $update['primary_provider_id'] = $primary;
            $update['fallback_provider_id'] = $ref($routes['default']['fallback'] ?? null);
        }
        // Copilot, live chat and planner. Until this install first pushed them, its own picks stand
        // (and go up below); after that Cloud's routes win, so a choice made in the portal lands here.
        $s = Capsule::table('tblsahdevcli_settings')->first();
        if (!empty($s->cloud_routes_synced_at)) {
            $policy = (array) json_decode((string) ($s->diagnostic_policy_json ?? ''), true);
            foreach (self::ROLE_TASKS as $task => $keys) {
                $pick = [$ref($routes[$task]['primary'] ?? null), $ref($routes[$task]['fallback'] ?? null)];
                if ($task === 'planner') {
                    // A fresh install has no saved policy yet: the pick still lands (DiagnosticPolicy fills in the
                    // rest), or the diagnostics planner never ran there.
                    $policy['planner_provider'] = $pick[0];
                    $policy['planner_fallback'] = $pick[1];
                    $update['diagnostic_policy_json'] = json_encode($policy);
                } else {
                    $update[$keys[0]] = $pick[0];
                    $update[$keys[1]] = $pick[1];
                }
            }
        }
        Capsule::table('tblsahdevcli_settings')->update($update);
        if (empty($s->cloud_routes_synced_at)) {
            $this->pushRoutes(self::routesState());
            if (!$this->errors) {
                Capsule::table('tblsahdevcli_settings')->update(['cloud_routes_synced_at' => date('Y-m-d H:i:s')]);
            }
        }
    }

    /**
     * The Sahdev Cloud model library as provider rows, so every provider picker offers it. They match
     * on cloud_model_id, carry no key, and a model Cloud stops offering is switched off here.
     * shortcut: an install that also gets another install's WHMCS provider ids from Cloud could collide
     * with a library row's local id; only matters for tenants with several WHMCS installs.
     */
    private function pullModels(array $models): void
    {
        $now = date('Y-m-d H:i:s');
        $seen = [];
        foreach ($models as $m) {
            $cid = (int) ($m['id'] ?? 0);
            if ($cid <= 0) {
                continue;
            }
            $seen[$cid] = true;
            $row = ['name' => mb_substr('Sahdev Cloud · ' . (string) ($m['name'] ?? ''), 0, 255), 'model_name' => (string) ($m['model'] ?? ''),
                'context_window' => max(0, (int) ($m['context'] ?? 0)) ?: 32768, 'is_active' => 1, 'updated_at' => $now];
            if (Capsule::table('tblsahdevcli_providers')->where('cloud_model_id', $cid)->exists()) {
                Capsule::table('tblsahdevcli_providers')->where('cloud_model_id', $cid)->update($row);
            } else {
                Capsule::table('tblsahdevcli_providers')->insert($row + ['cloud_model_id' => $cid, 'provider_type' => 'sahdev_cloud', 'api_key' => '', 'api_url' => '', 'created_at' => $now]);
            }
        }
        foreach (Capsule::table('tblsahdevcli_providers')->whereNotNull('cloud_model_id')->where('is_active', 1)->get() as $r) {
            if (!isset($seen[(int) $r->cloud_model_id])) {
                Capsule::table('tblsahdevcli_providers')->where('id', $r->id)->update(['is_active' => 0, 'updated_at' => $now]);
            }
        }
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
                $out['__routes'] = self::routesState();
                break;
            case 'providers':
                foreach (Capsule::table('tblsahdevcli_providers')->get() as $r) {
                    if (empty($r->cloud_model_id)) { // library models come from Cloud, never go back
                        $out[(string) $r->id] = (array) $r;
                    }
                }
                $out['__routes'] = self::routesState();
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
                $routesOld = $old['__routes'] ?? null;
                $routesNew = $new['__routes'] ?? null;
                unset($old['__routes'], $new['__routes']);
                if ($routesOld !== $routesNew && !in_array('providers', $kinds, true)) {
                    $this->pushRoutes($routesNew);
                }
                $changed = [];
                foreach ($new as $key => $value) {
                    if (!array_key_exists($key, $old) || $old[$key] !== $value) {
                        $changed[$key] = $value;
                    }
                }
                if ($changed) {
                    $this->putSettings($changed);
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
        unset($now['settings']['__routes']);
        $this->putSettings($now['settings']);
        if (!$this->errors) {
            Capsule::table('tblsahdevcli_settings')->update(['cloud_synced_at' => date('Y-m-d H:i:s'), 'cloud_routes_synced_at' => date('Y-m-d H:i:s')]);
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
            $this->pushRoutes($routesNew ?: self::routesState());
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
            // LM Studio addresses may be saved without a scheme; Cloud requires a full URL.
            'base_url' => $url === '' ? null : (preg_match('#^https?://#i', $url) ? $url : 'http://' . $url),
            'model' => (string) ($row['model_name'] ?? '') !== '' ? (string) $row['model_name'] : null,
            'active' => !empty($row['is_active']),
        ];
    }

    private function pushRoutes(array $routes): void
    {
        $ids = [];
        foreach (Capsule::table('tblsahdevcli_providers')->get() as $r) {
            $ids[(int) $r->id] = empty($r->cloud_model_id) ? 0 : (int) $r->cloud_model_id;
        }
        $this->call('PUT', 'routes', self::routesBody($routes, array_keys(array_filter($ids, function ($c) { return $c === 0; })), array_filter($ids)));
    }

    /** Which provider runs each task, from the settings: default, the task map and the Copilot, live chat and planner pickers. */
    public static function routesState(): array
    {
        $s = Capsule::table('tblsahdevcli_settings')->first();
        $policy = (array) json_decode((string) ($s->diagnostic_policy_json ?? ''), true);
        $out = ['primary' => (int) ($s->primary_provider_id ?? 0), 'fallback' => (int) ($s->fallback_provider_id ?? 0), 'map' => (string) ($s->task_provider_map ?? '')];
        foreach (self::ROLE_TASKS as $task => $keys) {
            $out[$task] = $task === 'planner'
                ? [(int) ($policy['planner_provider'] ?? 0), (int) ($policy['planner_fallback'] ?? 0)]
                : [(int) ($s->{$keys[0]} ?? 0), (int) ($s->{$keys[1]} ?? 0)];
        }

        return $out;
    }

    /** The Cloud route reference for a local provider row: a library model is platform_model:<id>, anything else provider:<id>. */
    public static function ref($id): ?string
    {
        $id = (int) $id;
        if ($id <= 0) {
            return null;
        }
        $model = Capsule::table('tblsahdevcli_providers')->where('id', $id)->value('cloud_model_id');

        return $model ? 'platform_model:' . (int) $model : 'provider:' . $id;
    }

    /**
     * The routes state -> the Cloud routes body. Only providers that exist locally; a library model
     * (local id => Cloud model id in $cloudModels) goes as platform_model:<id>.
     */
    public static function routesBody(array $routes, array $providerIds, array $cloudModels = []): array
    {
        $ref = function ($id) use ($providerIds, $cloudModels) {
            if (isset($cloudModels[(int) $id])) {
                return 'platform_model:' . (int) $cloudModels[(int) $id];
            }
            // array_keys() turns numeric ids into ints, so compare as ints.
            return ((int) $id > 0 && in_array((int) $id, array_map('intval', $providerIds), true)) ? 'provider:' . (int) $id : null;
        };
        $tasks = [];
        foreach ((array) json_decode((string) ($routes['map'] ?? ''), true) as $task => $id) {
            if (is_string($task) && preg_match('/^[a-z_]{1,60}$/', $task)) {
                $tasks[$task] = $ref($id);
            }
        }
        foreach (array_keys(self::ROLE_TASKS) as $task) {
            if (isset($routes[$task])) {
                [$p, $f] = $routes[$task];
                $pick = ['primary' => $ref($p), 'fallback' => (int) $f !== (int) $p ? $ref($f) : null];
                if ($pick['primary'] || $pick['fallback']) { // nothing picked: no route (Cloud uses its recommendation)
                    $tasks[$task] = $pick;
                }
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
        // Settings pages carry provider pickers (Copilot, live chat, planner), so they pull the routes too.
        if (in_array('settings', $kinds, true) && !in_array('providers', $kinds, true)) {
            $kinds[] = 'providers';
        }
        $kinds = array_values(array_intersect($kinds, ['prompts', 'chat_prompts', 'intents', 'runbooks', 'providers']));
        if (!$kinds) {
            return;
        }
        $resp = $this->client->get('library');
        if ($resp['code'] !== 200) {
            $this->errors[] = 'Could not load from Sahdev Cloud: ' . CloudErrorMapper::message($resp['code'], $resp['json']) . ' Showing the local copy.';

            return;
        }
        $lib = $resp['json'];
        $this->handOverWebsiteSources();
        if (array_key_exists('byok', $lib)) {
            try {
                Capsule::table('tblsahdevcli_settings')->update(['cloud_byok' => !empty($lib['byok']) ? 1 : 0]);
            } catch (\Throwable $e) {
                // Older schema without the column: the pickers keep offering own providers.
            }
        }
        if (array_key_exists('tlds', $lib)) {
            // The super admin's top-level domains (DiagnosticWorkflow::entities); empty keeps the built-in list.
            $tlds = preg_grep('/^[a-z]{2,63}$/D', preg_split('/\s+/', strtolower(trim((string) $lib['tlds']))));
            try {
                Capsule::table('tblsahdevcli_settings')->update(['cloud_tlds' => implode(' ', $tlds)]);
            } catch (\Throwable $e) {
                // Older schema without the column: the built-in list stays in use.
            }
        }
        if (array_key_exists('agent_name', $lib)) {
            // The name the workspace gave its AI in Sahdev Cloud: the AI already answers as it, so chats label it the same.
            $agent = mb_substr(trim(strip_tags((string) $lib['agent_name'])), 0, 64);
            try {
                Capsule::table('tblsahdevcli_settings')->update(['cloud_agent_name' => $agent === '' ? null : $agent]);
            } catch (\Throwable $e) {
                // Older schema without the column: chats keep the default name.
            }
        }
        try {
            if (in_array('providers', $kinds, true)) {
                $this->pullModels((array) ($lib['models'] ?? []));
                $this->pullProviders((array) ($lib['providers'] ?? []), (array) ($lib['routes'] ?? []));
            }
            // Sahdev Cloud's prompt catalog is the only source of prompt texts: every prompt's label,
            // description, default and current text. Live chat (chat_*) prompts have their own table;
            // diagnostic prompts are not in the catalog and stay with the diagnostic policy.
            foreach ((array) ($lib['prompt_catalog'] ?? []) as $p) {
                $key = (string) ($p['key'] ?? '');
                $chat = strpos($key, 'chat_') === 0;
                $table = $chat ? 'tblsahdevcli_client_chat_prompts' : 'tblsahdevcli_prompt_templates';
                if ($key === '' || strlen($key) > 64 || !in_array($chat ? 'chat_prompts' : 'prompts', $kinds, true) || !Capsule::schema()->hasTable($table)) {
                    continue;
                }
                $row = ['label' => mb_substr((string) ($p['label'] ?? $key), 0, 128), 'description' => (string) ($p['description'] ?? ''),
                    'default_content' => (string) ($p['default'] ?? ''), 'content' => (string) ($p['content'] ?? ''), 'updated_at' => date('Y-m-d H:i:s')];
                $existing = Capsule::table($table)->where('prompt_key', $key)->first();
                if (!$existing) {
                    Capsule::table($table)->insert($row + ['prompt_key' => $key, 'created_at' => date('Y-m-d H:i:s')]);
                } elseif ((string) $existing->content !== $row['content'] || (string) $existing->default_content !== $row['default_content'] || (string) $existing->label !== $row['label'] || (string) $existing->description !== $row['description']) {
                    Capsule::table($table)->where('id', $existing->id)->update($row);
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
                    // only names we could ever have pushed: a hand-placed file Cloud never saw stays
                    if (self::validRunbookName(basename($file)) && !isset($keep[basename($file)])) {
                        @unlink($file);
                    }
                }
            }
        } catch (\Throwable $e) {
            $this->errors[] = 'Applying the Sahdev Cloud library failed locally.';
            error_log('Sahdev CloudSync pull: ' . $e->getMessage());
        }
    }

    /** Cloud owns website sources: send the enabled local ones once (they arrive switched off), then disable them here. Rows are kept. */
    private function handOverWebsiteSources(): void
    {
        try {
            if (!Capsule::schema()->hasTable('tblsahdevcli_website_datasources')) {
                return;
            }
            $rows = Capsule::table('tblsahdevcli_website_datasources')->where('is_enabled', 1)->orderBy('id')->limit(50)->get();
            $sources = [];
            $ids = [];
            foreach ($rows as $r) {
                $custom = $r->source_type === 'custom';
                $sources[] = ['name' => mb_substr((string) ($r->name ?: 'Website'), 0, 150), 'url' => $custom ? null : ((string) $r->source_url ?: null),
                    'content' => (string) ($custom ? $r->custom_content : $r->cached_content) ?: null];
                $ids[] = $r->id;
            }
            if ($sources && $this->client->request('POST', 'sources/import', ['sources' => $sources])['code'] === 200) {
                Capsule::table('tblsahdevcli_website_datasources')->whereIn('id', $ids)->update(['is_enabled' => 0]);
            }
        } catch (\Throwable $e) {
            error_log('Sahdev CloudSync website sources: ' . $e->getMessage()); // tried again on the next pull
        }
    }

    // ----------------------------------------------------------------- helpers

    /** Send settings. What Cloud did not take for a passing reason is remembered, so a later pull cannot undo a WHMCS save. */
    private function putSettings(array $values): bool
    {
        $code = $this->call('PUT', 'settings', ['settings' => (object) $values]);
        $keys = array_keys($values);
        if (count($values) > 1 && in_array($code, [413, 422], true)) { // Cloud refuses the whole batch for one bad key: send singly so the good ones arrive
            $ok = true;
            foreach ($values as $k => $v) {
                $ok = $this->putSettings([$k => $v]) && $ok;
            }

            return $ok;
        }
        if ($code === 200 || in_array($code, [400, 404, 413, 422], true)) { // refused for good: sending it again would never work
            self::setPending(array_diff(self::pending(), $keys));
        } else {
            self::addPending($keys);
        }

        return $code === 200;
    }

    /** @return string[] settings saved here that Cloud does not have yet */
    private static function pending(): array
    {
        $s = Capsule::table('tblsahdevcli_settings')->first();

        return array_values(array_filter((array) json_decode((string) ($s->cloud_pending_settings ?? ''), true), 'is_string'));
    }

    public static function addPending(array $keys): void
    {
        self::setPending(array_merge(self::pending(), array_map('strval', $keys)));
    }

    private static function setPending(array $keys): void
    {
        $keys = array_values(array_unique($keys));
        try {
            if ($keys !== self::pending()) {
                Capsule::table('tblsahdevcli_settings')->update(['cloud_pending_settings' => $keys ? json_encode($keys) : null]);
            }
        } catch (\Throwable $e) {
            error_log('Sahdev CloudSync pending settings: ' . $e->getMessage()); // column not there yet
        }
    }

    /** The ticket statuses an admin may pick, for the dropdowns in the Cloud portal. shortcut: the last install to sync wins, split per install when a workspace has several WHMCS with different statuses. */
    private function sendTicketStatuses(array $cloud): void
    {
        if (!array_key_exists('autopilot_ticket_statuses', $cloud)) {
            return; // an older Cloud
        }
        try {
            $list = [];
            foreach (['autopilot_status_handover', 'autopilot_status_reply'] as $key) {
                $list[$key] = (object) \SahdevCloud\Lib\AutopilotProcessor::selectableStatuses($key);
            }
            $json = (string) json_encode($list, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
            if ((array) $list['autopilot_status_handover'] && $json !== (string) $cloud['autopilot_ticket_statuses']) {
                $this->client->request('PUT', 'settings', ['settings' => (object) ['autopilot_ticket_statuses' => $json]]);
            }
        } catch (\Throwable $e) {
            error_log('Sahdev CloudSync ticket statuses: ' . $e->getMessage()); // tried again on the next pull
        }
    }

    /** @return int the HTTP code, 0 when Cloud did not answer */
    private function call(string $method, string $path, ?array $body, array $ignore = []): int
    {
        try {
            $resp = $method === 'GET' ? $this->client->get($path) : $this->client->request($method, $path, $body);
        } catch (\Throwable $e) {
            $resp = ['code' => 0, 'json' => []];
        }
        if ($resp['code'] !== 200 && !in_array($resp['code'], $ignore, true)) {
            $this->errors[] = CloudErrorMapper::message($resp['code'], $resp['json']);
        }

        return (int) $resp['code'];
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
        $pending = self::pending();
        $waiting = $pending ? array_intersect_key($this->snapshot(['settings'])['settings'], array_flip($pending)) : [];
        if ($waiting && !$this->putSettings($waiting) && self::pending()) {
            return; // Cloud still lacks a local save: keep the local copy
        }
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
        $this->sendTicketStatuses((array) ($resp['json']['settings'] ?? []));
        $this->sendClientAi((array) ($resp['json']['settings'] ?? []), $local);
    }

    /**
     * 6.10.59: the AI assistant page's settings lived only in WHMCS. Cloud leaves them out until this install has sent its
     * own once (client_ai_synced), so Cloud's defaults never replace them; after that they follow Cloud like the others.
     */
    private function sendClientAi(array $cloud, array $local): void
    {
        if (!array_key_exists('client_ai_limits', $cloud) || !empty($cloud['client_ai_synced']) || !array_key_exists('client_ai_chat_cents', $local)) {
            return;
        }
        $own = array_filter($local, function ($key) { return strpos((string) $key, 'client_ai_') === 0 && $key !== 'client_ai_limits'; }, ARRAY_FILTER_USE_KEY);
        try {
            $this->client->request('PUT', 'settings', ['settings' => $own + ['client_ai_synced' => 1]]);
        } catch (\Throwable $e) {
            error_log('Sahdev CloudSync AI assistant settings: ' . $e->getMessage()); // tried again on the next pull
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
        if (is_numeric($local) && (is_int($cloud) || is_float($cloud))) {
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
