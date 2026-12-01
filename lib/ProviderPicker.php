<?php

namespace SahdevCloud\Lib;

use WHMCS\Database\Capsule;

/**
 * Screen helpers for the model pickers (AI Models page, ticket override, preferences). Routing itself is decided
 * on Sahdev Cloud (its task routes); the WHMCS form edits those routes and CloudSync keeps the
 * provider list here in step with Cloud.
 */
class ProviderPicker
{
    /** Task map rows: task key => label (Cloud's routable tasks). */
    private const TASKS = [
        'ticket_reply'       => 'Ticket analysis & reply',
        'summarizer'         => 'Summarizer',
        'historical_context' => 'Historical client context',
        'rewrite_reply'      => 'Rewrite / polish draft',
        'quality_score'      => 'Quality score',
        'canned_template'    => 'Canned template generator',
        'cron_insights'      => 'Cron insights (batch)',
        'autopilot'          => 'Autopilot auto-reply',
    ];

    /** @return string[] */
    public static function canonicalTaskKeys(): array
    {
        return array_keys(self::TASKS);
    }

    /** @return array<string, string> task_key => short label */
    public static function taskKeyLabels(): array
    {
        return self::TASKS;
    }

    /**
     * The saved task map (JSON, array or null) as task => provider id, known tasks only.
     *
     * @param mixed $raw
     * @return array<string, int>
     */
    public static function parseTaskProviderMap($raw): array
    {
        $data = is_array($raw) ? $raw : json_decode((string) $raw, true);
        $out = [];
        foreach (is_array($data) ? $data : [] as $k => $v) {
            if (isset(self::TASKS[$k]) && (int) $v > 0) {
                $out[$k] = (int) $v;
            }
        }

        return $out;
    }

    public static function isValidActiveProviderId(int $id): bool
    {
        if ($id <= 0) {
            return false;
        }
        try {
            return Capsule::table('tblsahdevcli_providers')->where('id', $id)->where('is_active', 1)->exists();
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Active providers for the picker dropdowns (ticket override, Copilot, diagnostics): the Sahdev Cloud
     * model library, plus this tenant's own (BYOK) providers while Cloud reports the BYOK add-on.
     *
     * @return array<int, array{id:int,name:string,model_name:string,provider_type:string}>
     */
    public static function listActiveProvidersForRouting(): array
    {
        $out = [];
        foreach (self::pickable() as $r) {
            // provider_type stays empty: pickers show the model name and model ID, never the AI vendor.
            $out[] = ['id' => (int) $r->id, 'name' => self::modelName($r), 'model_name' => (string) ($r->model_name ?? ''), 'provider_type' => ''];
        }

        return $out;
    }

    /** Provider rows a picker may offer, ordered by name. */
    public static function pickable(): array
    {
        try {
            $byok = self::byokAllowed();
            $rows = Capsule::table('tblsahdevcli_providers')->where('is_active', 1)->orderBy('name')->get();
        } catch (\Throwable $e) {
            return [];
        }
        $out = [];
        foreach ($rows as $r) {
            if (!empty($r->cloud_model_id) || $byok) {
                $out[] = $r;
            }
        }

        return $out;
    }

    /** Own providers are a paid Cloud add-on. Unknown (Cloud has not said) keeps them, as before. */
    public static function byokAllowed(): bool
    {
        try {
            $flag = Capsule::table('tblsahdevcli_settings')->value('cloud_byok');
        } catch (\Throwable $e) {
            return true;
        }

        return $flag === null || (int) $flag !== 0;
    }

    /** The model's display name without the library prefix CloudSync::pullModels adds. */
    public static function modelName($row): string
    {
        $name = (string) ($row->name ?? '');

        return strpos($name, 'Sahdev Cloud · ') === 0 ? substr($name, strlen('Sahdev Cloud · ')) : $name;
    }

    /** Picker label: model name and model ID. */
    public static function label($row): string
    {
        $name = self::modelName($row);
        $model = (string) ($row->model_name ?? '');

        return $model !== '' && $model !== $name ? $name . ' — ' . $model : $name;
    }
}
