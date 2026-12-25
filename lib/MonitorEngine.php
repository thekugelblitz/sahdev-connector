<?php

namespace SahdevCloud\Lib;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

use WHMCS\Database\Capsule;
use Carbon\Carbon;

require_once __DIR__ . '/DiagnosticLock.php';
require_once __DIR__ . '/ModuleLogger.php';
require_once __DIR__ . '/MonitorRules.php';
require_once __DIR__ . '/IncidentCenterService.php';
require_once __DIR__ . '/IncidentDetectionService.php';
require_once __DIR__ . '/IncidentTickets.php';
require_once __DIR__ . '/IncidentTeam.php';
require_once __DIR__ . '/ServerCheckLog.php';

/**
 * Runs after every server poll (ServerTelemetryService::pollSingleServer): turns the poll into checks, applies the
 * monitoring rules (MonitorRules), and opens, updates or recovers that server's incident.
 *
 * Durations come from stored timestamps (level_since), never from how often polls run. A check whose result is
 * unknown (panel login failed, credentials missing) neither starts nor clears a problem. A check that reached its
 * incident rule is "alerted"; a new alert opens the server's incident (cluster_key server_<id>, source server_check)
 * or adds to it; when no alert is left the incident moves to Monitoring. Staff closing it while a check still
 * fails does not reopen it: only a check that fails again does.
 */
class MonitorEngine
{
    const SEVERITY_RANK = ['Low' => 1, 'Medium' => 2, 'High' => 3, 'Critical' => 4];
    /** A server that cannot be read for this long is reported to staff once as "not watched". */
    const UNWATCHED_MINS = 30;

    /** @return array the telemetry with flagged_service_outages / flagged_system_warnings taken from the rules */
    public static function apply(\stdClass $server, array $telemetry): array
    {
        $sid = (int) ($server->id ?? 0);
        if ($sid < 1) {
            return $telemetry;
        }
        // A database without working locks still runs the rules (onError true): monitoring must not stop silently.
        if (!DiagnosticLock::acquire('monitor-' . $sid, true)) {
            // Another poll of this server is running, and its verdict stands. The collector's own built-in limits
            // are not the staff's rules, so they are never stored as problems.
            try {
                $rows = Capsule::table(MonitorRules::CHECKS)->where('server_id', $sid)->where('level', '!=', 'none')->get()->all();
            } catch (\Throwable $e) {
                $rows = [];
            }
            $telemetry['flagged_service_outages'] = array_values(array_map(function ($r) { return self::text((array) $r); }, array_filter($rows, function ($r) { return (int) $r->alerted === 1; })));
            $telemetry['flagged_system_warnings'] = array_values(array_map(function ($r) { return self::text((array) $r); }, array_filter($rows, function ($r) { return (int) $r->alerted !== 1; })));

            return $telemetry;
        }
        try {
            MonitorRules::ensureSchema();
            $now = Carbon::now();
            $rules = MonitorRules::rulesFor($sid);
            $prev = [];
            foreach (Capsule::table(MonitorRules::CHECKS)->where('server_id', $sid)->get() as $row) {
                $prev[$row->check_key] = $row;
            }
            $outages = [];
            $warnings = [];
            $opened = [];
            $recovered = [];
            $warned = [];
            $unwatched = null;
            $hasWarned =Capsule::schema()->hasColumn(MonitorRules::CHECKS, 'warned');
            $hasDismiss = Capsule::schema()->hasColumn(MonitorRules::CHECKS, 'dismissed');
            // 6.9.32: how long this poll took, for the check history (reachability only).
            $ms = isset($telemetry['elapsed_ms']) && is_numeric($telemetry['elapsed_ms']) ? (int) $telemetry['elapsed_ms'] : null;
            foreach (self::checks($telemetry) as $c) {
                $p = $prev[$c['key']] ?? null;
                $row = ['kind' => $c['kind'], 'name' => $c['name'], 'state' => $c['state'], 'value' => $c['value'],
                    'detail' => mb_strimwidth((string) $c['detail'], 0, 250, '…'), 'last_seen_at' => $now];
                if ($c['state'] === 'unknown') {
                    if ($c['key'] === 'reachable' && (!$p || $p->state !== 'unknown')) {
                        ServerCheckLog::add($sid, $c, 'unknown', 'The panel login failed, so Sahdev cannot tell whether the server works; not counted as down.', $ms);
                    }
                    // No answer this time: keep what was known.
                    if ($p && (int) $p->alerted === 1) {
                        $outages[] = self::text((array) $p);
                    } elseif ($p && $p->level !== 'none') {
                        $warnings[] = self::text((array) $p);
                    }
                    // A server Sahdev cannot read is not watched: after UNWATCHED_MINS staff hear it once, so the
                    // silence is never mistaken for "all fine". An open problem keeps its own alert.
                    if ($c['key'] === 'reachable' && $hasWarned && $p && $p->state === 'unknown' && (int) $p->alerted !== 1 && (int) ($p->warned ?? 0) !== 1
                        && (empty($p->last_ok_at) || Carbon::parse($p->last_ok_at)->diffInSeconds($now) >= 60 * self::UNWATCHED_MINS)) {
                        $row['warned'] = 1;
                        $unwatched = (string) $c['detail'];
                    }
                    Capsule::table(MonitorRules::CHECKS)->updateOrInsert(['server_id' => $sid, 'check_key' => $c['key']], $row);
                    continue;
                }
                $res = MonitorRules::resolve($c, $rules);
                $level = in_array($res['action'], ['incident', 'warning'], true) ? $res['action'] : 'none';
                $wasAlerted = $p && (int) $p->alerted === 1;
                // 6.9.17: a warning staff closed (resolved or false positive) stays closed until the check is fine again.
                // Only a warning can be closed this way: a check that got worse and reached its incident limit still
                // opens the incident.
                $dismissed = $hasDismiss && $p && !empty($p->dismissed) && $level === 'warning' && !$wasAlerted;
                if ($dismissed) {
                    $level = 'none';
                }
                $since = ($p && $p->level === $level && !empty($p->level_since)) ? Carbon::parse($p->level_since) : ($level === 'none' ? null : $now);
                $due = $level !== 'none' && $since->diffInSeconds($now) >= 60 * (int) $res['rule']->for_minutes;
                // A problem that fell back to its warning limit is not over: it stays in the incident until it is fine.
                $alerted = ($level === 'incident' && ($due || $wasAlerted)) || ($level === 'warning' && $wasAlerted);
                $cms = $c['key'] === 'reachable' ? $ms : null;
                if ($alerted && !$wasAlerted) {
                    $opened[] = $c + ['severity' => (string) $res['rule']->severity, 'since' => $since, 'ms' => $cms];
                }
                if ($wasAlerted && !$alerted) {
                    $recovered[] = $c + ['since' => $p->level_since];
                }
                self::history($sid, $c, $p, $level, $since, $alerted, $wasAlerted, $dismissed, $res, $rules, $now, $cms);
                if ($alerted) {
                    $outages[] = self::text($c);
                } elseif ($level !== 'none') {
                    $warnings[] = self::text($c);
                }
                // A warning that lasted its minutes alerts staff once; it may alert again after the check was fine.
                $wasWarned = $p && (int) ($p->warned ?? 0) === 1;
                $warnNow = $level === 'warning' && $due && !$alerted;
                if ($warnNow && !$wasWarned) {
                    $warned[] = $c;
                }
                Capsule::table(MonitorRules::CHECKS)->updateOrInsert(['server_id' => $sid, 'check_key' => $c['key']], $row + [
                    'level' => $level, 'level_since' => $since, 'alerted' => $alerted ? 1 : 0,
                    'last_ok_at' => $level === 'none' && !$dismissed ? $now : ($p->last_ok_at ?? null),
                ] + ($hasWarned ? ['warned' => $level === 'none' ? 0 : (($wasWarned || $warnNow) ? 1 : 0)] : [])
                  + ($hasDismiss && $level === 'none' && !$dismissed ? ['dismissed' => null, 'dismissed_by' => null, 'status_page_skip' => 0] : []));
            }
            // Checks this poll did not report (the panel API failed) keep their last known state for a day. 6.9.17: one
            // the rules no longer raise (staff ignore it now) stops at once, and a warning the panel stopped listing (a
            // renamed service) stops after that day, instead of warning for ever.
            // A failing check the panel stopped listing a day ago (a removed service, an unmounted disk) ends
            // too, when this poll did read that kind of check; before, it kept its incident open for ever.
            $kindsRead = array_flip(array_column(self::checks($telemetry), 'kind')) + ['custom' => 1];
            foreach (array_diff_key($prev, array_flip(array_column(self::checks($telemetry), 'key'))) as $p) {
                if ($p->level === 'none') {
                    continue;
                }
                $stale = empty($p->last_seen_at) || Carbon::parse($p->last_seen_at)->lessThan($now->copy()->subDay());
                $wasAlerted = (int) $p->alerted === 1;
                if (!self::raised($p, $rules) || ($stale && (!$wasAlerted || isset($kindsRead[$p->kind])))) {
                    self::clear($p);
                    if ($wasAlerted) {
                        $recovered[] = ['key' => $p->check_key] + (array) $p + ['since' => $p->level_since];
                    }
                    continue;
                }
                if ($stale) {
                    continue;
                }
                if ($wasAlerted) {
                    $outages[] = self::text((array) $p);
                } elseif ($p->level !== 'none') {
                    $warnings[] = self::text((array) $p);
                }
            }
            $telemetry['flagged_service_outages'] = $outages;
            $telemetry['flagged_system_warnings'] = $warnings;
            try {
                self::incident($server, $sid, $opened, $recovered, $now);
            } catch (\Throwable $e) {
                // The incident was not written: forget "alerted", so the next poll opens it instead of staying silent.
                if ($opened) {
                    Capsule::table(MonitorRules::CHECKS)->where('server_id', $sid)->whereIn('check_key', array_column($opened, 'key'))->update(['alerted' => 0]);
                }
                throw $e;
            }
            if ($unwatched !== null) {
                $name = (string) ($server->name ?? ('Server #' . $sid));
                IncidentTeam::notify('warning', null, $sid, IncidentTeam::staffWithAccess(), "Not watched: {$name}",
                    'Sahdev cannot read this server' . ($unwatched !== '' ? " ({$unwatched})" : '') . '. A problem on it raises no alert until this is fixed.');
            }
            if ($warned) {
                $name = (string) ($server->name ?? ('Server #' . $sid));
                IncidentTeam::notify('warning', null, $sid, IncidentTeam::staffWithAccess(),
                    count($warned) === 1 ? "Warning on {$name}: " . self::label($warned[0]) : "Warning on {$name}: " . count($warned) . ' checks',
                    implode('; ', array_map(function ($w) { return self::text($w); }, $warned)));
            }
        } catch (\Throwable $e) {
            ModuleLogger::warning('MonitorEngine.apply', $e->getMessage(), null);
        } finally {
            DiagnosticLock::release('monitor-' . $sid);
        }

        return $telemetry;
    }

    /**
     * 6.9.17: after staff change a rule, a warning the rules no longer raise (an ignored check, a higher limit) stops
     * now instead of at the next poll. Incidents wait for that poll, which also moves the server's incident on.
     * @return int warnings stopped
     */
    public static function refresh(): int
    {
        $n = 0;
        try {
            $rules = [];
            foreach (Capsule::table(MonitorRules::CHECKS)->where('level', '!=', 'none')->where('alerted', 0)->get() as $p) {
                $sid = (int) $p->server_id;
                $rules[$sid] = $rules[$sid] ?? MonitorRules::rulesFor($sid);
                if (!self::raised($p, $rules[$sid])) {
                    self::clear($p);
                    $n++;
                }
            }
        } catch (\Throwable $e) {
            ModuleLogger::warning('MonitorEngine.refresh', $e->getMessage(), null);
        }

        return $n;
    }

    /** Whether the rules in force still warn or open an incident for a stored check, from its last known result. */
    private static function raised($p, array $rules): bool
    {
        // A check whose last answer was unknown keeps the problem it had before (see apply()).
        $state = $p->state === 'unknown' ? 'problem' : $p->state;
        $res = MonitorRules::resolve(['kind' => $p->kind, 'name' => $p->name, 'state' => $state, 'value' => $p->value], $rules);

        return in_array($res['action'], ['incident', 'warning'], true);
    }

    /** A stored check back to "nothing to report"; the next poll takes it from there. */
    private static function clear($p): void
    {
        $schema = Capsule::schema();
        $up = ['level' => 'none', 'level_since' => null, 'alerted' => 0];
        if ($schema->hasColumn(MonitorRules::CHECKS, 'warned')) {
            $up['warned'] = 0;
        }
        if ($schema->hasColumn(MonitorRules::CHECKS, 'dismissed')) {
            $up += ['dismissed' => null, 'dismissed_by' => null, 'status_page_skip' => 0];
        }
        Capsule::table(MonitorRules::CHECKS)->where('id', $p->id)->update($up);
    }

    /** The poll as checks: reachability, each service, each disk, load per CPU, memory and swap. */
    public static function checks(array $telemetry): array
    {
        // "unwatched": the server answers, but its panel gave Sahdev nothing to read (login refused, API hangs).
        $unwatched = (string) ($telemetry['unwatched'] ?? '');
        $error = $unwatched !== '' ? $unwatched : (string) ($telemetry['error'] ?? '');
        $out = [['key' => 'reachable', 'kind' => 'reachable', 'name' => 'Server reachable', 'value' => null, 'detail' => $error,
            'state' => $unwatched !== '' ? 'unknown' : (!empty($telemetry['is_reachable']) ? 'ok' : ((preg_match(IncidentDetectionService::LOGIN_ERROR, $error) || stripos($error, 'missing') !== false) ? 'unknown' : 'problem'))]];
        foreach ((array) ($telemetry['services'] ?? []) as $s) {
            $name = trim((string) ($s['name'] ?? ''));
            if ($name === '') {
                continue;
            }
            // WHM reports a stopped service it does not watch as installed: switched off on purpose, not a problem.
            $state = ($s['status'] ?? '') === 'ok' ? 'ok' : ((array_key_exists('monitored', $s) && !$s['monitored']) ? 'off' : 'problem');
            $out[] = ['key' => mb_substr('service:' . strtolower($name), 0, 160), 'kind' => 'service', 'name' => mb_substr($name, 0, 128), 'state' => $state, 'value' => null, 'detail' => (string) ($s['details'] ?? '')];
        }
        foreach ((array) ($telemetry['disks'] ?? []) as $d) {
            $mount = trim((string) ($d['mount'] ?? ''));
            if ($mount !== '') {
                $out[] = ['key' => mb_substr('disk:' . $mount, 0, 160), 'kind' => 'disk', 'name' => mb_substr($mount, 0, 128), 'state' => 'ok', 'value' => (float) ($d['percent'] ?? 0), 'detail' => (string) ($d['details'] ?? '')];
            }
        }
        $stats = (array) ($telemetry['stats'] ?? []);
        if (isset($stats['load_one']) && !empty($stats['cpu_count'])) {
            $out[] = ['key' => 'load', 'kind' => 'load', 'name' => 'Load', 'state' => 'ok', 'value' => round((float) $stats['load_one'] / (int) $stats['cpu_count'], 2),
                'detail' => $stats['load_one'] . ' on ' . (int) $stats['cpu_count'] . ' CPUs'];
        }
        foreach (['memory' => 'memory_used_percent', 'swap' => 'swap_used_percent'] as $kind => $field) {
            if (isset($stats[$field])) {
                $out[] = ['key' => $kind, 'kind' => $kind, 'name' => ucfirst($kind), 'state' => 'ok', 'value' => (float) $stats[$field], 'detail' => ''];
            }
        }
        foreach ((array) ($telemetry['custom'] ?? []) as $c) {
            $state = in_array($c['state'] ?? '', ['ok', 'problem', 'unknown'], true) ? $c['state'] : 'unknown';
            $out[] = ['key' => 'custom:' . (int) $c['id'], 'kind' => 'custom', 'name' => mb_substr((string) $c['label'], 0, 128), 'state' => $state, 'value' => null,
                'detail' => trim(($c['method'] ?? '') . ': ' . ($c['detail'] ?? ''), ': ')];
        }

        return $out;
    }

    /**
     * "Test now": what the rules make of a poll, without writing anything. Uses the stored level_since to say how
     * long a problem still has to last.
     * @return list<array> each check plus verdict (plain words), level and the rules in force
     */
    public static function preview(\stdClass $server, array $telemetry): array
    {
        $sid = (int) ($server->id ?? 0);
        MonitorRules::ensureSchema();
        $rules = MonitorRules::rulesFor($sid);
        $prev = [];
        foreach (Capsule::table(MonitorRules::CHECKS)->where('server_id', $sid)->get() as $row) {
            $prev[$row->check_key] = $row;
        }
        $now = Carbon::now();
        $out = [];
        foreach (self::checks($telemetry) as $c) {
            $p = $prev[$c['key']] ?? null;
            $res = MonitorRules::resolve($c, $rules);
            $level = in_array($res['action'], ['incident', 'warning'], true) ? $res['action'] : 'none';
            if ($c['state'] === 'unknown') {
                $verdict = 'Could not be read: keeps its last state';
                $level = 'none';
            } elseif ($c['state'] === 'off') {
                $verdict = 'Switched off in the panel: never alerts';
            } elseif ($res['action'] === 'ignore') {
                $verdict = 'Ignored';
            } elseif ($level === 'none') {
                $verdict = $res['rules'] ? 'OK' : 'OK (no rule)';
            } else {
                $since = ($p && $p->level === $level && !empty($p->level_since)) ? Carbon::parse($p->level_since) : $now;
                $left = (int) ceil((60 * (int) $res['rule']->for_minutes - $since->diffInSeconds($now)) / 60);
                if ($level === 'incident') {
                    $verdict = $left > 0 ? "Opens an incident after {$left} more min" : (($p && (int) $p->alerted === 1) ? 'Incident open' : 'Opens an incident now');
                } else {
                    $verdict = $left > 0 ? "Warning after {$left} more min" : 'Warning';
                }
            }
            $out[] = $c + ['verdict' => $verdict, 'level' => $level, 'rules' => $res['rules']];
        }

        return $out;
    }

    /** The line the server cards, the header popover and Sahdev Cloud's grouping read (flagged_* arrays). */
    public static function text(array $c): string
    {
        $v = isset($c['value']) && $c['value'] !== null ? rtrim(rtrim(number_format((float) $c['value'], 2, '.', ''), '0'), '.') : '';
        switch ($c['kind']) {
            case 'service':
                return "Service '{$c['name']}' is DOWN";
            case 'disk':
                return "Disk {$c['name']} is {$v}% full";
            case 'load':
                return 'High server load: ' . ($c['detail'] !== '' ? $c['detail'] : $v . ' per CPU');
            case 'memory':
            case 'swap':
                return ucfirst($c['kind']) . " {$v}% used";
            case 'custom':
                return "Check '{$c['name']}' failed" . (!empty($c['detail']) ? ' (' . $c['detail'] . ')' : '');
            default:
                return 'Server is unreachable' . (!empty($c['detail']) ? ' (' . $c['detail'] . ')' : '');
        }
    }

    /** Short label for titles and the activity log. */
    public static function label(array $c): string
    {
        $v = isset($c['value']) && $c['value'] !== null ? rtrim(rtrim(number_format((float) $c['value'], 2, '.', ''), '0'), '.') : '';
        switch ($c['kind']) {
            case 'service':
                return "{$c['name']} down";
            case 'disk':
                return "disk {$c['name']} {$v}% full";
            case 'load':
                return "load {$v}× CPUs";
            case 'memory':
            case 'swap':
                return "{$c['kind']} {$v}% used";
            case 'custom':
                return "{$c['name']} failed";
            default:
                return 'not reachable';
        }
    }

    /**
     * 6.9.32: one check's row in the server's check history (ServerCheckLog), when something worth knowing happened: it
     * started failing, it failed again while an incident is still being confirmed, it is back, or it ended before its
     * rule's minutes (and why that opened no incident). The incident itself is written by incident().
     */
    private static function history(int $sid, array $c, $p, string $level, $since, bool $alerted, bool $wasAlerted, bool $dismissed, array $res, array $rules, Carbon $now, ?int $ms): void
    {
        $wasLevel = $p ? (string) $p->level : 'none';
        $mins = !empty($res['rule']) ? (int) $res['rule']->for_minutes : 0;
        if ($level !== 'none' && !$alerted) {
            if ($wasLevel !== $level) {
                ServerCheckLog::add($sid, $c, $level === 'incident' ? 'problem' : 'warning', $level === 'incident'
                    ? "An incident opens if it lasts {$mins} min (at " . $since->copy()->addMinutes($mins)->format('H:i') . ').'
                    : "Staff hear about it if it lasts {$mins} min.", $ms);
            } elseif ($level === 'incident') {
                ServerCheckLog::add($sid, $c, 'failed', 'Failing since ' . $since->format('H:i') . '; an incident opens at ' . $since->copy()->addMinutes($mins)->format('H:i') . '.', $ms);
            }
            return;
        }
        if ($level !== 'none' || !$p || $wasLevel === 'none' || $dismissed) {
            return;
        }
        $from = !empty($p->level_since) ? Carbon::parse($p->level_since) : $now;
        $lasted = (int) floor($from->diffInSeconds($now) / 60);
        if ($wasAlerted) {
            ServerCheckLog::add($sid, $c, 'recovered', "Back after {$lasted} min.", $ms);
            return;
        }
        if ($wasLevel !== 'incident') {
            ServerCheckLog::add($sid, $c, 'recovered', "The warning ended after {$lasted} min.", $ms);
            return;
        }
        $before = MonitorRules::resolve(['kind' => $p->kind, 'name' => $p->name, 'state' => $p->state === 'unknown' ? 'problem' : $p->state, 'value' => $p->value], $rules);
        $need = !empty($before['rule']) ? (int) $before['rule']->for_minutes : 0;
        $failed = count(array_filter(ServerCheckLog::rows($sid, 500, $from->format('Y-m-d H:i:s'), null, (string) $c['key']), function ($r) {
            return in_array($r->event, ['problem', 'failed'], true);
        }));
        ServerCheckLog::add($sid, $c, 'cleared', 'It failed ' . max(1, $failed) . ' check' . ($failed > 1 ? 's' : '') . ' from ' . $from->format('H:i') . " and passed at {$now->format('H:i')}"
            . ($need > 0 ? ", before the rule's {$need} min, so no incident was opened." : '; no incident was opened.'), $ms);
    }

    private static function incident(\stdClass $server, int $sid, array $opened, array $recovered, Carbon $now): void
    {
        $T = IncidentCenterService::TABLE;
        if (!Capsule::schema()->hasColumn($T, 'source')) {
            if ($opened) {
                // Said out loud (apply() logs it and tries again at the next poll), never skipped in silence.
                throw new \RuntimeException('The incident table is not ready, so no incident could be opened for server ' . $sid . '.');
            }

            return;
        }
        $inc = Capsule::table($T)->where('cluster_key', 'server_' . $sid)->where('source', 'server_check')
            ->whereIn('status', IncidentCenterService::OPEN)->orderBy('id', 'desc')->first();
        if (!$inc && !$opened) {
            return;
        }
        $alerted = array_map(function ($r) { return (array) $r; }, Capsule::table(MonitorRules::CHECKS)->where('server_id', $sid)->where('alerted', 1)->get()->all());
        $name = (string) ($server->name ?? ('Server #' . $sid));
        $title = count($alerted) === 1 ? "{$name}: " . self::label($alerted[0]) : "{$name}: " . count($alerted) . ' server checks failing';
        $lines = [];
        foreach ($alerted as $a) {
            $lines[] = '- ' . self::label($a) . ' since ' . substr((string) $a['level_since'], 11, 5) . (!empty($a['detail']) && $a['kind'] !== 'disk' ? ' (' . $a['detail'] . ')' : '');
        }
        $summary = "Found by the server check on {$name}:\n" . implode("\n", $lines);
        $actor = IncidentCenterService::SYSTEM_ACTOR;

        if ($opened) {
            $severity = $inc ? (string) $inc->severity : 'Low';
            foreach ($opened as $o) {
                if ((self::SEVERITY_RANK[$o['severity']] ?? 0) > (self::SEVERITY_RANK[$severity] ?? 0)) {
                    $severity = $o['severity'];
                }
            }
            if (!$inc) {
                $num = IncidentCenterService::newNumber();
                $id = (int) Capsule::table($T)->insertGetId(IncidentCenterService::existingColumns([
                    'incident_num' => $num, 'title' => mb_substr($title, 0, 255), 'severity' => $severity,
                    'status' => 'Active', 'source' => 'server_check', 'server_id' => $sid, 'server_name' => $name, 'cluster_key' => 'server_' . $sid,
                    'root_cause_summary' => $summary,
                    'action_plan' => "1. Check the items above on the server and fix or restart them\n2. Watch the activity below: each one is marked when it is back\n3. If clients are affected, reply to their tickets from here",
                    'broadcast_template' => "Hello {{CLIENT_NAME}},\n\nOur systems engineering team is actively investigating a service disruption that may be affecting your services. We are working to resolve this as quickly as possible.\n\nWe will update you as soon as normal operations are restored. Thank you for your patience.",
                    'ticket_ids_json' => '[]', 'detected_at' => $now, 'last_ticket_at' => $now, 'created_at' => $now, 'updated_at' => $now,
                ]));
                IncidentCenterService::log($id, 'opened', $actor, 'Server check: ' . $title);
                IncidentTeam::notify('opened', Capsule::table($T)->where('id', $id)->first(), $sid, IncidentTeam::staffWithAccess(), 'New incident: ' . $title, $summary);
            } else {
                $id = (int) $inc->id;
                $num = (string) $inc->incident_num;
                $up = ['title' => mb_substr($title, 0, 255), 'severity' => $severity, 'root_cause_summary' => $summary, 'last_ticket_at' => $now, 'updated_at' => $now];
                $back = $inc->status === 'Monitoring';
                if ($back) {
                    $up['status'] = 'Active';
                    IncidentCenterService::log($id, 'status', $actor, 'Monitoring → Active. A server check failed again.');
                }
                Capsule::table($T)->where('id', $id)->update(IncidentCenterService::existingColumns($up));
                // A problem that came back, or a further check failing, reaches everyone with access; before,
                // only a brand-new incident did.
                IncidentTeam::notify($back ? 'opened' : 'update', Capsule::table($T)->where('id', $id)->first(), $sid, IncidentTeam::staffWithAccess(),
                    $back ? "{$num} is back: {$title}" : "{$num}: another check failed", $summary);
            }
            $evidence = [];
            foreach ($opened as $o) {
                IncidentCenterService::log($id, 'check', $actor, ucfirst(self::label($o)) . ' since ' . $o['since']->format('H:i') . '.');
                $mins = (int) floor($o['since']->diffInSeconds($now) / 60);
                ServerCheckLog::add($sid, $o, 'incident', $inc ? "Added to incident {$num}." : "Incident {$num} opened after {$mins} min.", $o['ms'] ?? null, $id);
                $rows = ServerCheckLog::rows($sid, 40, $o['since']->format('Y-m-d H:i:s'), null, (string) $o['key']);
                if ($rows) {
                    $evidence[] = ServerCheckLog::evidence($rows);
                }
            }
            if ($evidence) {
                // 6.9.32: the checks that confirmed it, so staff see what Sahdev saw.
                IncidentCenterService::log($id, 'check', $actor, "Server check log that confirmed it:\n" . implode("\n", $evidence));
            }
        } else {
            $id = (int) $inc->id;
        }
        if ($inc) {
            foreach ($recovered as $r) {
                $mins = $r['since'] ? (int) floor(Carbon::parse($r['since'])->diffInSeconds($now) / 60) : 0;
                $what = ['service' => $r['name'], 'custom' => $r['name'], 'disk' => 'Disk ' . $r['name'], 'reachable' => 'The server'][$r['kind']] ?? ucfirst($r['kind']);
                IncidentCenterService::log($id, 'check', $actor, "{$what} is back to normal at {$now->format('H:i')} after {$mins} min.");
            }
            if (!$opened) {
                $up = ['updated_at' => $now];
                if ($alerted) {
                    // Still failing: keep it open past the quiet-period auto-close.
                    $up += ['last_ticket_at' => $now, 'title' => mb_substr($title, 0, 255), 'root_cause_summary' => $summary];
                } elseif (in_array($inc->status, ['Active', 'Investigating'], true)
                    // An incident opened from customer tickets while a failing check still waits for its minutes is not "back".
                    && !Capsule::table(MonitorRules::CHECKS)->where('server_id', $sid)->where('level', 'incident')->exists()) {
                    $up['status'] = 'Monitoring';
                    IncidentCenterService::log($id, 'status', $actor, "{$inc->status} → Monitoring. All server checks are back at {$now->format('H:i')}.");
                    // The people handling it hear that the server is back.
                    $people = array_map(function ($p) { return (int) $p->admin_id; }, array_filter(IncidentTeam::people($id), function ($p) { return $p->role !== 'invited'; }));
                    IncidentTeam::notify('recovered', $inc, $sid, $people, "{$inc->incident_num}: all server checks are back", (string) $inc->title);
                }
                Capsule::table($T)->where('id', $id)->update(IncidentCenterService::existingColumns($up));
            }
        }
        // Customer tickets that report this problem join it (strong and likely matches) or wait as "maybe related".
        if ($alerted && !empty($id)) {
            try {
                IncidentTickets::matchServerProblem(Capsule::table($T)->where('id', $id)->first());
            } catch (\Throwable $e) {
                ModuleLogger::warning('MonitorEngine.tickets', $e->getMessage(), null);
            }
        }
    }
}
