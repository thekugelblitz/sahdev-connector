<?php

namespace SahdevCloud\Lib;

use Carbon\Carbon;
use WHMCS\Database\Capsule;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

/**
 * 6.9.32: the history of the server checks, kept 90 days, so staff can see what Sahdev saw and why it did or did not
 * open an incident. MonitorEngine writes a row when a check starts failing, at each poll while an incident is still
 * being confirmed, when the incident opens, when the check is back, when a failure ends before its rule's minutes
 * ("no incident"), and when a panel login fails (the server's state is unknown then). Shown under each server on the
 * Servers tab and as the evidence of a server's incident.
 */
class ServerCheckLog
{
    const TABLE = 'tblsahdevcli_server_check_log';
    const KEEP_DAYS = 90;

    const EVENTS = [
        'problem' => 'Problem',
        'failed' => 'Failed again',
        'warning' => 'Warning',
        'incident' => 'Incident',
        'recovered' => 'Back',
        'cleared' => 'No incident',
        'unknown' => 'Unknown',
    ];

    public static function ensureSchema(): void
    {
        try {
            $schema = Capsule::schema();
            if (!$schema->hasTable(self::TABLE)) {
                $schema->create(self::TABLE, function ($t) {
                    $t->engine = 'InnoDB';
                    $t->increments('id');
                    $t->integer('server_id')->unsigned();
                    $t->string('check_key', 160);
                    $t->string('kind', 16);
                    $t->string('name', 128);
                    $t->string('event', 16);
                    $t->decimal('value', 10, 2)->nullable();
                    $t->string('detail', 255)->nullable();
                    $t->string('note', 255)->nullable();
                    $t->integer('response_ms')->unsigned()->nullable();
                    $t->integer('incident_id')->unsigned()->nullable();
                    $t->timestamp('at')->nullable();
                    $t->index(['server_id', 'at']);
                    $t->index('at');
                });
            }
        } catch (\Throwable $e) {
            ModuleLogger::warning('ServerCheckLog.schema', $e->getMessage(), null);
        }
    }

    /** One row; never throws (the poll must go on). $c is a MonitorEngine check or a stored check row as an array. */
    public static function add(int $sid, array $c, string $event, string $note = '', ?int $ms = null, ?int $incidentId = null): void
    {
        try {
            self::ensureSchema();
            Capsule::table(self::TABLE)->insert([
                'server_id' => $sid,
                'check_key' => mb_substr((string) ($c['key'] ?? $c['check_key'] ?? ''), 0, 160),
                'kind' => mb_substr((string) ($c['kind'] ?? ''), 0, 16),
                'name' => mb_substr((string) ($c['name'] ?? ''), 0, 128),
                'event' => $event,
                'value' => isset($c['value']) && is_numeric($c['value']) ? (float) $c['value'] : null,
                'detail' => trim((string) ($c['detail'] ?? '')) !== '' ? mb_strimwidth(trim((string) $c['detail']), 0, 255, '…') : null,
                'note' => $note !== '' ? mb_strimwidth($note, 0, 255, '…') : null,
                'response_ms' => $ms !== null ? max(0, min(600000, $ms)) : null,
                'incident_id' => $incidentId,
                'at' => Carbon::now()->format('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $e) {
            ModuleLogger::warning('ServerCheckLog.add', $e->getMessage(), null);
        }
    }

    /**
     * Rows for one server, newest first.
     * @param string|null $from oldest time (Y-m-d H:i:s), null for the whole 90 days
     * @param string|null $to   newest time, null for now
     */
    public static function rows(int $sid, int $limit = 30, ?string $from = null, ?string $to = null, ?string $checkKey = null): array
    {
        try {
            if (!Capsule::schema()->hasTable(self::TABLE)) {
                return [];
            }
            $q = Capsule::table(self::TABLE)->where('server_id', $sid);
            if ($from !== null) {
                $q->where('at', '>=', $from);
            }
            if ($to !== null) {
                $q->where('at', '<=', $to);
            }
            if ($checkKey !== null) {
                $q->where('check_key', $checkKey);
            }

            return $q->orderBy('at', 'desc')->orderBy('id', 'desc')->limit(max(1, min(500, $limit)))->get()->all();
        } catch (\Throwable $e) {
            return [];
        }
    }

    /** Drops rows older than 90 days; the poll calls it, a little at a time. */
    public static function prune(): int
    {
        try {
            if (!Capsule::schema()->hasTable(self::TABLE)) {
                return 0;
            }
            $ids = Capsule::table(self::TABLE)->where('at', '<', Carbon::now()->subDays(self::KEEP_DAYS)->format('Y-m-d H:i:s'))->orderBy('id')->limit(2000)->pluck('id')->all();

            return $ids ? Capsule::table(self::TABLE)->whereIn('id', $ids)->delete() : 0;
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /** One row in plain words: "Not reachable: Connection timed out (gave up after 20.0 s)". */
    public static function words($r): string
    {
        $r = (array) $r;
        if (!class_exists(__NAMESPACE__ . '\MonitorEngine', false)) {
            require_once __DIR__ . '/MonitorEngine.php'; // only when a row is shown: it loads the whole monitor chain
        }
        $label = MonitorEngine::label(['kind' => $r['kind'], 'name' => $r['name'], 'value' => $r['value']]);
        $back = in_array($r['event'], ['recovered', 'cleared'], true);
        $text = ucfirst($back ? self::backLabel($r) : $label);
        if (!$back && !empty($r['detail']) && $r['kind'] !== 'disk') {
            $text .= ': ' . $r['detail'];
        }
        if ($r['response_ms'] !== null && $r['response_ms'] !== '' && $r['kind'] === 'reachable') {
            $s = number_format(((int) $r['response_ms']) / 1000, 1);
            $text .= in_array($r['event'], ['recovered', 'cleared'], true) ? " (answered in {$s} s)" : " (gave up after {$s} s)";
        }

        return $text . (!empty($r['note']) ? '. ' . $r['note'] : '');
    }

    /** Evidence lines for the incident timeline: "19:04:22 Not reachable: …". Oldest first. */
    public static function evidence(array $rows): string
    {
        $lines = [];
        foreach (array_reverse($rows) as $r) {
            $lines[] = substr((string) $r->at, 11, 8) . ' ' . self::words($r);
        }

        return implode("\n", $lines);
    }

    /** The rows as the Incident Center's timeline list. */
    public static function html(array $rows, string $empty = 'Nothing recorded yet.'): string
    {
        if (!$rows) {
            return '<p class="ic-muted" style="margin: 0;">' . self::e($empty) . '</p>';
        }
        $tone = ['problem' => 'is-bad', 'failed' => 'is-bad', 'incident' => 'is-bad', 'warning' => 'is-warn', 'recovered' => 'is-ok', 'cleared' => 'is-ok', 'unknown' => ''];
        $h = '<ol class="ic-timeline">';
        foreach ($rows as $r) {
            $at = (string) $r->at;
            $h .= '<li class="ic-event"><time class="ic-mono" datetime="' . self::e($at) . '" title="' . self::e($at) . '">' . self::e(substr($at, 5, 14)) . '</time>'
                . '<div><span class="ic-pill ' . ($tone[$r->event] ?? '') . '">' . self::e(self::EVENTS[$r->event] ?? $r->event) . '</span> '
                . self::e(self::words($r)) . '</div></li>';
        }

        return $h . '</ol>';
    }

    private static function backLabel(array $r): string
    {
        $what = ['service' => $r['name'], 'custom' => $r['name'], 'disk' => 'disk ' . $r['name'], 'reachable' => 'the server'][$r['kind']] ?? $r['kind'];

        return $r['kind'] === 'reachable' ? 'reachable again' : $what . ' is back to normal';
    }

    private static function e($v): string
    {
        return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
    }
}
