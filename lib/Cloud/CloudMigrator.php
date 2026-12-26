<?php

namespace SahdevCloud\Lib\Cloud;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

use WHMCS\Database\Capsule;

/**
 * The v5 → v6 import (MIGRATION-PLAN §4): copies this install's prompt overrides, client-chat
 * prompts, intents, knowledgebase runbooks, AI providers (keys over TLS) and task routing to Sahdev
 * Cloud, so Cloud starts from the setup the install already has. verify() then compares every item
 * with what Cloud holds, so the move can be proven 1:1 before switching.
 *
 * Idempotent: every push is an upsert, so running it twice (or after a second upgrade) changes
 * nothing new. Local rows are never modified or deleted; they stay as the v5 rollback source.
 * Not imported, on purpose: prompt presets (loading one already writes synced prompts), the unused
 * personas table, and the diagnostic prompts (they stay in WHMCS and travel with each planner call).
 * Settings (tone, limits, toggles) stay in WHMCS too: Cloud receives what it needs with each call.
 */
class CloudMigrator
{
    const VERSION = '6.10.101';

    /** @return array{version:string, at:string, ok:bool, counts:array<string,int>, errors:list<string>} the stored report */
    public static function run(CloudClient $client, ?CloudSync $sync = null): array
    {
        $sync = $sync ?: new CloudSync($client);
        $counts = [];
        foreach ($sync->snapshot(CloudSync::KINDS) as $kind => $items) {
            unset($items['__routes']);
            // Prompts equal to their default are sent as resets, not counted as overrides.
            $counts[$kind] = in_array($kind, ['prompts', 'chat_prompts'], true)
                ? count(array_filter($items, function ($i) { return ($i['content'] ?? '') !== ($i['default'] ?? ''); }))
                : count($items);
        }
        $ok = $sync->pushAll();
        $report = [
            'version' => self::VERSION,
            'at' => gmdate('Y-m-d H:i:s') . ' UTC',
            'ok' => $ok,
            'counts' => $counts,
            'errors' => array_values(array_unique($sync->errors())),
        ];
        Capsule::table('tblsahdevcli_settings')->update(['cloud_migration_state' => json_encode($report)]);

        return $report;
    }

    /**
     * Compares this install with what Cloud holds, item by item.
     *
     * @return array{ok:bool, at:string, error:?string, checked:array<string,int>, issues:list<array{0:string,1:string,2:string}>}
     *               issues are [kind, item, what differs]
     */
    public static function verify(CloudClient $client, ?CloudSync $sync = null): array
    {
        $sync = $sync ?: new CloudSync($client);
        $result = ['ok' => false, 'at' => gmdate('Y-m-d H:i:s') . ' UTC', 'error' => null, 'checked' => [], 'issues' => []];
        $resp = $client->get('library');
        if ($resp['code'] !== 200) {
            $result['error'] = CloudErrorMapper::message($resp['code'], $resp['json']);

            return $result;
        }
        $lib = $resp['json'];
        $local = $sync->snapshot(CloudSync::KINDS);
        $issue = function ($kind, $key, $what) use (&$result) { $result['issues'][] = [$kind, (string) $key, $what]; };

        // Prompts and client-chat prompts: only keys Cloud manages (diagnostic prompts stay in WHMCS).
        $managed = array_flip((array) ($lib['prompt_keys'] ?? []));
        $defaults = (array) ($lib['prompt_default_hashes'] ?? []);
        $cloudPrompts = [];
        foreach ((array) ($lib['prompts'] ?? []) as $p) {
            $cloudPrompts[(string) $p['key']] = (string) $p['content'];
        }
        foreach (['prompts', 'chat_prompts'] as $kind) {
            $n = 0;
            foreach ($local[$kind] as $key => $item) {
                if (!isset($managed[$key])) {
                    continue;
                }
                $n++;
                $override = $item['content'] !== $item['default'] ? $item['content'] : null;
                $cloud = isset($cloudPrompts[$key]) ? $cloudPrompts[$key] : null;
                if ($override !== null && $cloud === null && sha1($override) === ($defaults[$key] ?? '')) {
                    continue; // same text as Cloud's built-in default: nothing to store
                }
                if ($override !== $cloud) {
                    $issue($kind, $key, $cloud === null ? 'WHMCS has an override that Cloud does not' : ($override === null ? 'Cloud has an override, WHMCS uses its default' : 'text differs'));
                }
            }
            $result['checked'][$kind] = $n;
        }

        // Intents: every field; an active intent that exists only on Cloud is an issue too.
        $cloudIntents = [];
        foreach ((array) ($lib['intents'] ?? []) as $i) {
            $cloudIntents[(string) $i['key']] = $i;
        }
        foreach ($local['intents'] as $key => $item) {
            $c = $cloudIntents[$key] ?? null;
            if (!$c) {
                $issue('intents', $key, 'missing on Cloud');
                continue;
            }
            foreach (['label', 'directive', 'is_active', 'sort_order'] as $f) {
                $a = $item[$f];
                $b = $f === 'is_active' ? (bool) $c[$f] : ($f === 'sort_order' ? (int) $c[$f] : (string) $c[$f]);
                if ($a !== $b) {
                    $issue('intents', $key, "{$f} differs");
                }
            }
        }
        foreach (array_diff_key($cloudIntents, $local['intents']) as $key => $c) {
            if (!empty($c['is_active'])) {
                $issue('intents', $key, 'active on Cloud only');
            }
        }
        $result['checked']['intents'] = count($local['intents']);

        // Runbooks (knowledgebase files).
        $cloudRunbooks = [];
        foreach ((array) ($lib['runbooks'] ?? []) as $r) {
            if (!empty($r['is_active'])) {
                $cloudRunbooks[(string) $r['name']] = (string) $r['content'];
            }
        }
        foreach ($local['runbooks'] as $name => $item) {
            if (!isset($cloudRunbooks[$name])) {
                $issue('runbooks', $name, 'missing on Cloud');
            } elseif ($cloudRunbooks[$name] !== $item['content']) {
                $issue('runbooks', $name, 'text differs');
            }
        }
        foreach (array_diff_key($cloudRunbooks, $local['runbooks']) as $name => $c) {
            $issue('runbooks', $name, 'on Cloud only');
        }
        $result['checked']['runbooks'] = count($local['runbooks']);

        // Providers (never the keys themselves: only whether Cloud holds one) and routes.
        $routes = $local['providers']['__routes'] ?? ['primary' => 0, 'fallback' => 0, 'map' => ''];
        unset($local['providers']['__routes']);
        $cloudProviders = [];
        foreach ((array) ($lib['providers'] ?? []) as $p) {
            $cloudProviders[(string) $p['external_id']] = $p;
        }
        foreach ($local['providers'] as $id => $row) {
            $want = CloudSync::providerBody((string) $id, $row);
            $c = $cloudProviders[(string) $id] ?? null;
            if ($want === null) {
                $issue('providers', ($row['name'] ?? $id) . " (#{$id})", 'type not supported on Cloud');
                continue;
            }
            if (!$c) {
                $issue('providers', $want['name'] . " (#{$id})", 'missing on Cloud');
                continue;
            }
            foreach (['name', 'driver', 'model', 'base_url', 'active'] as $f) {
                if ($want[$f] !== ($f === 'active' ? (bool) $c[$f] : $c[$f])) {
                    $issue('providers', $want['name'] . " (#{$id})", "{$f} differs");
                }
            }
            if (!empty($row['api_key']) && empty($c['has_key'])) {
                $issue('providers', $want['name'] . " (#{$id})", 'API key not stored on Cloud');
            }
        }
        foreach (array_diff_key($cloudProviders, $local['providers']) as $id => $c) {
            $issue('providers', $c['name'] . " (#{$id})", 'on Cloud only');
        }
        $result['checked']['providers'] = count($local['providers']);

        $want = CloudSync::routesBody($routes, array_keys($local['providers']));
        $expected = [];
        if ($want['default']['primary']) {
            $expected['default'] = $want['default'];
        }
        foreach ((array) $want['tasks'] as $task => $ref) {
            if ($ref) {
                $expected[$task] = ['primary' => $ref, 'fallback' => null];
            }
        }
        $cloudRoutes = (array) ($lib['routes'] ?? []);
        foreach ($expected as $task => $r) {
            $c = $cloudRoutes[$task] ?? null;
            if (!$c || ($c['primary'] ?? null) !== $r['primary'] || ($c['fallback'] ?? null) !== $r['fallback']) {
                $issue('routes', $task, $c ? 'route differs' : 'missing on Cloud');
            }
        }
        foreach (array_diff_key($cloudRoutes, $expected) as $task => $c) {
            $issue('routes', $task, 'on Cloud only');
        }
        $result['checked']['routes'] = count($expected);

        // Settings (Phase 8): every local column Cloud manages, compared by meaning ('1' = true,
        // '0.70' = 0.7). Secret values are compared but never shown.
        $resp = $client->get('settings');
        if ($resp['code'] === 200) {
            $cloudSettings = (array) ($resp['json']['settings'] ?? []);
            $n = 0;
            foreach ($local['settings'] as $key => $value) {
                if (!array_key_exists($key, $cloudSettings)) {
                    continue; // not a Cloud-managed setting
                }
                $n++;
                if (!CloudSync::sameSetting($value, $cloudSettings[$key])) {
                    $issue('settings', $key, 'value differs');
                }
            }
            $result['checked']['settings'] = $n;
        } else {
            $issue('settings', '(all)', 'could not be read: ' . CloudErrorMapper::message($resp['code'], $resp['json']));
        }

        $result['ok'] = !$result['issues'];

        return $result;
    }

    /** The last report, or null before the first import. */
    public static function report($settings): ?array
    {
        $report = json_decode((string) ($settings->cloud_migration_state ?? ''), true);

        return is_array($report) ? $report : null;
    }

    /** "12 prompts, 3 intents, …" for the Cloud page. */
    public static function summary(array $report): string
    {
        $labels = ['prompts' => 'prompt overrides', 'chat_prompts' => 'client-chat prompts', 'intents' => 'intents', 'runbooks' => 'runbooks', 'providers' => 'providers', 'routes' => 'routes', 'settings' => 'settings'];
        $parts = [];
        foreach ((array) ($report['counts'] ?? $report['checked'] ?? []) as $kind => $n) {
            $parts[] = (int) $n . ' ' . ($labels[$kind] ?? $kind);
        }

        return implode(', ', $parts);
    }
}
