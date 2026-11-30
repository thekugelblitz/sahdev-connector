<?php

namespace SahdevCloud\Lib;

use WHMCS\Database\Capsule;

/**
 * Screen helpers for the provider pickers and the AI Providers task map. Routing itself is decided
 * on Sahdev Cloud (its task routes); the WHMCS form edits those routes and CloudSync keeps the
 * provider list here in step with Cloud.
 */
class ProviderPicker
{
    /** Task map rows on the AI Providers page: task key => label (Cloud's routable tasks). */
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
     * Active providers for the picker dropdowns (ticket override, Copilot, diagnostics).
     *
     * @return array<int, array{id:int,name:string,model_name:string,provider_type:string}>
     */
    public static function listActiveProvidersForRouting(): array
    {
        try {
            $rows = Capsule::table('tblsahdevcli_providers')->where('is_active', 1)->orderBy('name')->get(['id', 'name', 'model_name', 'provider_type']);
        } catch (\Throwable $e) {
            return [];
        }
        $out = [];
        foreach ($rows as $r) {
            $out[] = ['id' => (int) $r->id, 'name' => (string) $r->name, 'model_name' => (string) ($r->model_name ?? ''), 'provider_type' => (string) $r->provider_type];
        }

        return $out;
    }
}
