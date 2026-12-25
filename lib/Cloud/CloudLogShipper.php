<?php

namespace SahdevCloud\Lib\Cloud;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

use WHMCS\Database\Capsule;

/**
 * Phase 8.2: sends the plugin's logs to Sahdev Cloud with the same detail the v5 plugin kept locally:
 * each row's summary fields plus the whole row in 'details' (prompt and response, AI request/response
 * payloads, tool request/response bodies, Copilot parameters and before/after state, debug module logs).
 * Secrets are masked here before sending (and again by Cloud); long values are cut at MAX_VALUE.
 *
 * Bookmarks: cloud_log_cursors = {"source": last shipped local id}, saved after every accepted POST, so
 * an interrupted run resumes and Cloud's idempotent insert absorbs a resent batch.
 */
class CloudLogShipper
{
    const BATCH = 500;
    /** Per request body, so rows with large prompts or tool bodies go in several smaller POSTs. */
    const MAX_BYTES = 2000000;
    const MAX_VALUE = 200000;
    // "token" only as a whole key or suffix (access_token, fcm_token), so counts like tokens_used stay visible.
    const SECRET_KEY = '/pass(word|wd)?|secret|(^|[_-])token$|api[_-]?key|authorization|private[_-]?key|credential|cookie|signature|cvv|card[_-]?number/i';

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
            // Every time sent here was written by PHP (Carbon::now(), date()), so it is this WHMCS's PHP clock.
            // It goes out with that zone: without one, Sahdev Cloud read it as UTC.
            $t = $v ? strtotime((string) $v) : false;

            return $t > 0 ? date('c', $t) : ($v ? (string) $v : null);
        };
        $id = function ($v) {
            return $v ? (int) $v : null;
        };

        return [
            'module' => ['tblsahdevcli_module_logs', function ($r) use ($at, $id) {
                return ['occurred_at' => $at($r), 'level' => self::cut($r->level ?? null, 20), 'event' => self::cut($r->source ?? null, 100),
                    'message' => self::cut(self::redactText((string) ($r->message ?? '')), 65000), 'ticket_id' => $id($r->ticket_id ?? null)];
            }],
            'ai' => ['tblsahdevcli_logs', function ($r) use ($at, $id) {
                $request = json_decode((string) ($r->request_payload ?? ''), true);
                $error = is_array($request) && !empty($request['error']) ? (is_string($request['error']) ? $request['error'] : json_encode($request['error'])) : null;

                return ['occurred_at' => $at($r), 'level' => $error ? 'error' : 'info', 'event' => 'ai_request', 'message' => self::cut(self::redactText((string) $error), 4000),
                    'ticket_id' => $id($r->ticket_id ?? null), 'admin_id' => $id($r->admin_id ?? null),
                    'context' => ['provider' => $r->provider_used ?? null, 'fallback' => !empty($r->used_fallback), 'cached' => !empty($r->is_cached),
                        'tokens' => (int) ($r->token_usage ?? 0), 'ms' => (int) ($r->execution_time_ms ?? 0)], 'details' => self::details($r)];
            }],
            'audit' => ['tblsahdevcli_audit_trail', function ($r) use ($at, $id) {
                return ['occurred_at' => $at($r), 'level' => 'info', 'event' => self::cut($r->action ?? 'ai_action', 100), 'ticket_id' => $id($r->ticket_id ?? null),
                    'admin_id' => $id($r->admin_id ?? null), 'context' => ['provider' => $r->provider_used ?? null, 'tokens' => (int) ($r->tokens_used ?? 0)],
                    'details' => self::details($r)];
            }],
            'quality' => ['tblsahdevcli_quality_scores', function ($r) use ($at, $id) {
                return ['occurred_at' => $at($r), 'level' => 'info', 'event' => 'quality_score', 'ticket_id' => $id($r->ticket_id ?? null), 'admin_id' => $id($r->admin_id ?? null),
                    'context' => ['score' => (int) ($r->score ?? 0), 'clarity' => (int) ($r->clarity ?? 0), 'tone' => (int) ($r->tone_score ?? 0),
                        'completeness' => (int) ($r->completeness ?? 0), 'ai_generated' => !empty($r->is_ai_generated)], 'details' => self::details($r)];
            }],
            'autopilot' => ['tblsahdevcli_autopilot_log', function ($r) use ($at, $id) {
                return ['occurred_at' => $at($r), 'level' => self::cut($r->ai_decision ?? null, 20), 'event' => 'autopilot', 'message' => self::cut($r->skip_reason ?? null, 500),
                    'ticket_id' => $id($r->ticket_id ?? null), 'context' => ['reply_id' => $id($r->reply_id ?? null), 'tokens' => (int) ($r->tokens_used ?? 0)],
                    'details' => self::details($r)];
            }],
            'tool_run' => ['tblsahdevcli_tool_runs', function ($r) use ($at, $id) {
                return ['occurred_at' => $at($r), 'level' => self::cut($r->status ?? null, 20), 'event' => self::cut(trim(($r->method ?? '') . ' ' . ($r->path ?? '')), 100),
                    'message' => self::cut($r->error_message ?? null, 4000), 'ticket_id' => $id($r->ticket_id ?? null),
                    'context' => ['http_status' => (int) ($r->http_status ?? 0), 'normalization' => $r->normalization_status ?? null], 'details' => self::details($r)];
            }],
            'copilot' => ['tblsahdevcli_ops_journal', function ($r) use ($at, $id) {
                return ['occurred_at' => $at($r, 'executed_at') ?? $at($r), 'level' => self::cut($r->status ?? null, 20), 'event' => self::cut($r->action_key ?? null, 100),
                    'message' => self::cut($r->description ?? null, 500), 'admin_id' => $id($r->admin_id ?? null),
                    'context' => ['target' => $r->target_entity_type ?? null, 'target_id' => $id($r->target_entity_id ?? null), 'risk_tier' => (int) ($r->risk_tier ?? 0),
                        'rolled_back_at' => $at($r, 'rolled_back_at')], 'details' => self::details($r)];
            }],
            'copilot_event' => ['tblsahdevcli_ops_events', function ($r) use ($at, $id) {
                return ['occurred_at' => $at($r), 'level' => 'info', 'event' => self::cut($r->event ?? null, 100), 'message' => self::cut($r->message ?? null, 4000),
                    'admin_id' => $id($r->admin_id ?? null), 'context' => ['journal_id' => $id($r->journal_id ?? null)], 'details' => self::details($r)];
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
            $failed = false;
            while (!$failed && $sent < $maxPerSource && microtime(true) < $deadline) {
                $rows = Capsule::table($table)->where('id', '>', (int) ($cursors[$source] ?? 0))->orderBy('id')->limit(self::BATCH)->get();
                if (!count($rows)) {
                    break;
                }
                $payload = [];
                $bytes = 0;
                $pendingCursor = (int) ($cursors[$source] ?? 0);
                foreach ($rows as $r) {
                    $mapped = $map($r);
                    $row = $mapped === null ? null : ['local_id' => (int) $r->id] + array_filter($mapped, function ($v) { return $v !== null; });
                    $size = $row === null ? 0 : strlen((string) json_encode($row));
                    if ($payload && $bytes + $size > self::MAX_BYTES) {
                        if (!$this->post($source, $payload, $report)) {
                            $failed = true;
                            break;
                        }
                        $cursors[$source] = $pendingCursor; // only what Cloud accepted is bookmarked
                        self::saveCursors($cursors);
                        $payload = [];
                        $bytes = 0;
                    }
                    if ($row !== null) {
                        $payload[] = $row;
                        $bytes += $size;
                    }
                    $pendingCursor = (int) $r->id; // advances past skipped rows too
                    $sent++;
                }
                if (!$failed && $payload && !$this->post($source, $payload, $report)) {
                    $failed = true;
                }
                if (!$failed) {
                    $cursors[$source] = $pendingCursor;
                    self::saveCursors($cursors);
                }
            }
            $report['shipped'][$source] = $sent;
            $report['pending'][$source] = (int) Capsule::table($table)->where('id', '>', (int) ($cursors[$source] ?? 0))->count();
        }

        return $report;
    }

    private function post(string $source, array $payload, array &$report): bool
    {
        $resp = $this->client->request('POST', 'logs', ['source' => $source, 'rows' => $payload], 60);
        if ($resp['code'] !== 200) {
            $report['errors'][] = "{$source}: " . CloudErrorMapper::message($resp['code'], $resp['json']);

            return false;
        }

        return true;
    }

    /** The whole local row, JSON columns decoded, secrets masked, long values cut. */
    public static function details($row): array
    {
        $out = [];
        foreach ((array) $row as $key => $value) {
            if ($key === 'id' || $value === null || $value === '') {
                continue;
            }
            if (is_string($value) && strlen($value) > 1 && ($value[0] === '{' || $value[0] === '[')) {
                $decoded = json_decode($value, true);
                if (is_array($decoded)) {
                    $value = $decoded;
                }
            }
            $out[$key] = $value;
        }

        return self::redact($out);
    }

    public static function redact($value, int $depth = 0)
    {
        if (is_array($value)) {
            if ($depth > 12) {
                return '[depth limit]';
            }
            foreach ($value as $k => $v) {
                $value[$k] = is_string($k) && preg_match(self::SECRET_KEY, $k) && !is_array($v) && $v !== null && $v !== '' && !is_bool($v)
                    ? '[redacted]' : self::redact($v, $depth + 1);
            }

            return $value;
        }
        if (!is_string($value)) {
            return $value;
        }
        $value = self::redactText($value);

        return strlen($value) > self::MAX_VALUE ? self::cut($value, self::MAX_VALUE) . ' …[cut]' : $value;
    }

    /** Bearer/API-key-shaped strings and "password": "..." pairs inside free text (log messages, raw bodies). */
    public static function redactText(string $text): string
    {
        $clean = preg_replace([
            '/\b(Bearer|Basic)\s+[A-Za-z0-9._~+\/=-]{12,}/i',
            '/\b(sk|pk|rk)-[A-Za-z0-9_-]{16,}/',
            '/\bAIza[0-9A-Za-z_-]{30,}/',
            '/-----BEGIN [A-Z ]*PRIVATE KEY-----.*?-----END [A-Z ]*PRIVATE KEY-----/s',
            '/("(?:password[a-z]*|passwd|authdata|api_?key|secret|access_token|refresh_token)"\s*:\s*)"[^"]*"/i',
        ], ['$1 [redacted]', '[redacted]', '[redacted]', '[redacted private key]', '$1"[redacted]"'], $text);

        return $clean === null ? $text : $clean;
    }

    /** @var string[]|null sync errors of cronPull(), null before it ran */
    private static $pulled = null;

    /** Cron, before insights and Autopilot: a setting changed in Cloud (Draft Mode, statuses) counts for this run. */
    public static function cronPull(): void
    {
        $sync = CloudSync::forCurrentInstall();
        if ($sync) {
            $sync->pull(CloudSync::MIRROR);
            self::$pulled = $sync->errors();
        }
    }

    /** Cron, in Cloud mode: pull the settings and library (Cloud wins) and send new log rows. Null in local mode. */
    public static function cronTick(): ?array
    {
        $sync = CloudSync::forCurrentInstall();
        $client = $sync ? CloudClient::fromSettings() : null;
        if (!$sync || !$client) {
            return null;
        }
        ConnectorUpdater::refreshIfDue($client, Capsule::table('tblsahdevcli_settings')->first());
        if (self::$pulled === null) {
            $sync->pull(CloudSync::MIRROR);
        }
        $report = (new self($client))->ship();
        $report['errors'] = array_merge(self::$pulled ?? $sync->errors(), $report['errors']);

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
