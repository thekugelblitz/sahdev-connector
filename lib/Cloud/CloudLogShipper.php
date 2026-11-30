<?php

namespace SahdevCloud\Lib\Cloud;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

use WHMCS\Database\Capsule;

/**
 * Phase 8.2: sends the plugin's logs to Sahdev Cloud, metadata only. Ticket and chat text, prompts,
 * AI responses, payloads, tool bodies and Copilot parameters/states never leave WHMCS: each source
 * below maps an explicit allowlist of columns. Debug-level module logs (rich payloads) are skipped.
 *
 * Bookmarks: cloud_log_cursors = {"source": last shipped local id}, saved after every batch, so an
 * interrupted run resumes and Cloud's idempotent insert absorbs a resent batch.
 */
class CloudLogShipper
{
    const BATCH = 500;

    /** @var CloudClient */
    private $client;

    public function __construct(CloudClient $client)
    {
        $this->client = $client;
    }

    /** source => [WHMCS table, row mapper]. A mapper returns null to skip a row (its id still advances). */
    public static function sources(): array
    {
        $at = function ($r, $col = 'created_at') {
            $v = $r->$col ?? null;

            return $v ? (string) $v : null;
        };
        $id = function ($v) {
            return $v ? (int) $v : null;
        };

        return [
            'module' => ['tblsahdevcli_module_logs', function ($r) use ($at, $id) {
                if (strtolower((string) ($r->level ?? '')) === 'debug') {
                    return null; // debug rows can hold full AI payloads
                }

                return ['occurred_at' => $at($r), 'level' => self::cut($r->level ?? null, 20), 'event' => self::cut($r->source ?? null, 100),
                    'message' => self::cut($r->message ?? null, 2000), 'ticket_id' => $id($r->ticket_id ?? null)];
            }],
            'ai' => ['tblsahdevcli_logs', function ($r) use ($at, $id) {
                return ['occurred_at' => $at($r), 'level' => 'info', 'event' => 'ai_request', 'ticket_id' => $id($r->ticket_id ?? null), 'admin_id' => $id($r->admin_id ?? null),
                    'context' => ['provider' => $r->provider_used ?? null, 'fallback' => !empty($r->used_fallback), 'cached' => !empty($r->is_cached),
                        'tokens' => (int) ($r->token_usage ?? 0), 'ms' => (int) ($r->execution_time_ms ?? 0)]];
            }],
            'audit' => ['tblsahdevcli_audit_trail', function ($r) use ($at, $id) {
                return ['occurred_at' => $at($r), 'level' => 'info', 'event' => self::cut($r->action ?? 'ai_action', 100), 'ticket_id' => $id($r->ticket_id ?? null),
                    'admin_id' => $id($r->admin_id ?? null), 'context' => ['provider' => $r->provider_used ?? null, 'tokens' => (int) ($r->tokens_used ?? 0)]];
            }],
            'quality' => ['tblsahdevcli_quality_scores', function ($r) use ($at, $id) {
                return ['occurred_at' => $at($r), 'level' => 'info', 'event' => 'quality_score', 'ticket_id' => $id($r->ticket_id ?? null), 'admin_id' => $id($r->admin_id ?? null),
                    'context' => ['score' => (int) ($r->score ?? 0), 'clarity' => (int) ($r->clarity ?? 0), 'tone' => (int) ($r->tone_score ?? 0),
                        'completeness' => (int) ($r->completeness ?? 0), 'ai_generated' => !empty($r->is_ai_generated)]];
            }],
            'autopilot' => ['tblsahdevcli_autopilot_log', function ($r) use ($at, $id) {
                return ['occurred_at' => $at($r), 'level' => self::cut($r->ai_decision ?? null, 20), 'event' => 'autopilot', 'message' => self::cut($r->skip_reason ?? null, 500),
                    'ticket_id' => $id($r->ticket_id ?? null), 'context' => ['reply_id' => $id($r->reply_id ?? null), 'tokens' => (int) ($r->tokens_used ?? 0)]];
            }],
            'tool_run' => ['tblsahdevcli_tool_runs', function ($r) use ($at, $id) {
                return ['occurred_at' => $at($r), 'level' => self::cut($r->status ?? null, 20), 'event' => self::cut(trim(($r->method ?? '') . ' ' . ($r->path ?? '')), 100),
                    'message' => self::cut($r->error_message ?? null, 1000), 'ticket_id' => $id($r->ticket_id ?? null),
                    'context' => ['http_status' => (int) ($r->http_status ?? 0), 'normalization' => $r->normalization_status ?? null]];
            }],
            'copilot' => ['tblsahdevcli_ops_journal', function ($r) use ($at, $id) {
                return ['occurred_at' => $at($r, 'executed_at') ?? $at($r), 'level' => self::cut($r->status ?? null, 20), 'event' => self::cut($r->action_key ?? null, 100),
                    'message' => self::cut($r->description ?? null, 500), 'admin_id' => $id($r->admin_id ?? null),
                    'context' => ['target' => $r->target_entity_type ?? null, 'target_id' => $id($r->target_entity_id ?? null), 'risk_tier' => (int) ($r->risk_tier ?? 0),
                        'rolled_back_at' => $at($r, 'rolled_back_at')]];
            }],
            'copilot_event' => ['tblsahdevcli_ops_events', function ($r) use ($at, $id) {
                return ['occurred_at' => $at($r), 'level' => 'info', 'event' => self::cut($r->event ?? null, 100), 'message' => self::cut($r->message ?? null, 500),
                    'admin_id' => $id($r->admin_id ?? null), 'context' => ['journal_id' => $id($r->journal_id ?? null)]];
            }],
        ];
    }

    /**
     * Ships new rows of every source, up to $maxPerSource each, within $budget seconds.
     *
     * @return array{shipped: array<string,int>, pending: array<string,int>, errors: list<string>}
     */
    public function ship(int $maxPerSource = 2000, float $budget = 20.0): array
    {
        $deadline = microtime(true) + $budget;
        $cursors = self::cursors();
        $report = ['shipped' => [], 'pending' => [], 'errors' => []];
        foreach (self::sources() as $source => $def) {
            list($table, $map) = $def;
            if (!Capsule::schema()->hasTable($table)) {
                continue;
            }
            $sent = 0;
            while ($sent < $maxPerSource && microtime(true) < $deadline) {
                $rows = Capsule::table($table)->where('id', '>', (int) ($cursors[$source] ?? 0))->orderBy('id')->limit(self::BATCH)->get();
                if (!count($rows)) {
                    break;
                }
                $payload = [];
                $last = 0;
                foreach ($rows as $r) {
                    $last = (int) $r->id;
                    $mapped = $map($r);
                    if ($mapped !== null) {
                        $payload[] = ['local_id' => $last] + array_filter($mapped, function ($v) { return $v !== null; });
                    }
                }
                if ($payload) {
                    $resp = $this->client->request('POST', 'logs', ['source' => $source, 'rows' => $payload], 30);
                    if ($resp['code'] !== 200) {
                        $report['errors'][] = "{$source}: " . CloudErrorMapper::message($resp['code'], $resp['json']);
                        break;
                    }
                }
                $cursors[$source] = $last;
                $sent += count($rows);
                self::saveCursors($cursors);
            }
            $report['shipped'][$source] = $sent;
            $report['pending'][$source] = (int) Capsule::table($table)->where('id', '>', (int) ($cursors[$source] ?? 0))->count();
        }

        return $report;
    }

    /** Cron, in Cloud mode: pull the settings (Cloud wins) and send new log rows. Null in local mode. */
    public static function cronTick(): ?array
    {
        $sync = CloudSync::forCurrentInstall();
        $client = $sync ? CloudClient::fromSettings() : null;
        if (!$sync || !$client) {
            return null;
        }
        $sync->pull(['settings']);
        $report = (new self($client))->ship();
        $report['errors'] = array_merge($sync->errors(), $report['errors']);

        return $report;
    }

    public static function cursors(): array
    {
        $s = Capsule::table('tblsahdevcli_settings')->first();
        $c = json_decode((string) ($s->cloud_log_cursors ?? ''), true);

        return is_array($c) ? $c : [];
    }

    private static function saveCursors(array $cursors): void
    {
        Capsule::table('tblsahdevcli_settings')->update(['cloud_log_cursors' => json_encode($cursors)]);
    }

    private static function cut($value, int $max): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return function_exists('mb_substr') ? mb_substr((string) $value, 0, $max) : substr((string) $value, 0, $max);
    }
}
