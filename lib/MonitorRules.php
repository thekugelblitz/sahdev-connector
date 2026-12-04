<?php

namespace SahdevCloud\Lib;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

use WHMCS\Database\Capsule;
use Carbon\Carbon;

/**
 * Monitoring rules held as data: templates (named rule sets applied to many servers), per-server overrides, the
 * built-in service categories, and the resolver MonitorEngine uses. Nothing here decides per service in code.
 *
 * A rule matches checks of one kind (service, disk, load, memory, swap, reachable) by exact name, by
 * `category:<name>` (services only) or `*`. The most specific level with any matching rule wins:
 * this server's exact name, category, `*`; then the server's template (or the default template) the same way.
 * Within that level an `ignore` rule wins, else the strongest action whose condition holds (incident > warning).
 */
class MonitorRules
{
    const TEMPLATES = 'tblsahdevcli_monitor_templates';
    const RULES = 'tblsahdevcli_monitor_rules';
    const CHECKS = 'tblsahdevcli_server_checks';
    const KINDS = ['service', 'disk', 'load', 'memory', 'swap', 'reachable'];
    const ACTIONS = ['incident', 'warning', 'ignore'];
    const SEVERITIES = ['Low', 'Medium', 'High', 'Critical'];
    const CATEGORY_NAMES = ['web' => 'Websites', 'database' => 'Databases', 'mail' => 'Email', 'dns' => 'DNS', 'ftp' => 'FTP',
        'panel' => 'Control panel', 'security' => 'Security', 'system' => 'System'];

    /** Built-in meaning of service names WHM, Virtualizor and the generic poller report (lower case). */
    const CATEGORIES = [
        'httpd' => 'web', 'apache' => 'web', 'apache_php_fpm' => 'web', 'litespeed' => 'web', 'lsws' => 'web', 'lshttpd' => 'web',
        'openlitespeed' => 'web', 'nginx' => 'web', 'web service' => 'web', 'php-fpm' => 'web',
        'mysql' => 'database', 'mysqld' => 'database', 'mariadb' => 'database', 'postgresql' => 'database', 'postgres' => 'database',
        'exim' => 'mail', 'imap' => 'mail', 'pop' => 'mail', 'dovecot' => 'mail', 'lmtp' => 'mail', 'spamd' => 'mail',
        'mailman' => 'mail', 'cpgreylistd' => 'mail', 'postfix' => 'mail',
        'named' => 'dns', 'pdns' => 'dns', 'powerdns' => 'dns', 'bind' => 'dns',
        'ftpd' => 'ftp', 'ftpserver' => 'ftp', 'pure-ftpd' => 'ftp', 'proftpd' => 'ftp',
        'cpsrvd' => 'panel', 'cpanel_php_fpm' => 'panel', 'cpanellogd' => 'panel', 'cpdavd' => 'panel', 'queueprocd' => 'panel',
        'tailwatchd' => 'panel', 'dnsadmin' => 'panel', 'cpanel_dovecot_solr' => 'panel', 'virtualizor daemon' => 'panel',
        'plesk core engine' => 'panel', 'sw-cp-server' => 'panel', 'sw-engine' => 'panel', 'directadmin core engine' => 'panel',
        'directadmin daemon' => 'panel',
        'cphulkd' => 'security', 'imunify360' => 'security', 'imunify360-webshield' => 'security', 'csf' => 'security',
        'lfd' => 'security', 'clamd' => 'security', 'modsecurity' => 'security',
        'sshd' => 'system', 'crond' => 'system', 'rsyslogd' => 'system', 'nscd' => 'system', 'ipaliases' => 'system',
        'p0f' => 'system', 'cpipv6' => 'system', 'libvirtd / qemu-kvm' => 'system', 'redis' => 'system', 'memcached' => 'system',
    ];

    /** Seeded once into the first template; staff change them in the Incident Center. */
    const DEFAULT_RULES = [
        ['service', 'category:web', 'problem', null, 10, 'incident', 'Critical'],
        ['service', 'category:database', 'problem', null, 10, 'incident', 'Critical'],
        ['service', 'category:mail', 'problem', null, 10, 'incident', 'Critical'],
        ['service', 'category:dns', 'problem', null, 10, 'incident', 'Critical'],
        ['service', 'category:ftp', 'problem', null, 10, 'incident', 'High'],
        ['service', 'category:panel', 'problem', null, 10, 'warning', 'Medium'],
        ['service', 'category:security', 'problem', null, 10, 'warning', 'Medium'],
        ['service', 'category:system', 'problem', null, 10, 'warning', 'Medium'],
        ['service', '*', 'problem', null, 10, 'warning', 'Medium'],
        ['disk', '*', 'gte', 95, 10, 'incident', 'High'],
        ['disk', '*', 'gte', 85, 10, 'warning', 'Medium'],
        ['load', '*', 'gte', 3, 15, 'warning', 'Medium'],
        ['memory', '*', 'gte', 95, 15, 'warning', 'Medium'],
        ['swap', '*', 'gte', 80, 15, 'warning', 'Medium'],
        ['reachable', '*', 'problem', null, 10, 'incident', 'Critical'],
    ];

    public static function ensureSchema(): void
    {
        try {
            $schema = Capsule::schema();
            if (!$schema->hasTable(self::TEMPLATES)) {
                $schema->create(self::TEMPLATES, function ($t) {
                    $t->engine = 'InnoDB';
                    $t->increments('id');
                    $t->string('name', 100);
                    $t->boolean('is_default')->default(0);
                    $t->string('updated_by', 128)->nullable();
                    $t->timestamps();
                });
            }
            if (!$schema->hasTable(self::RULES)) {
                $schema->create(self::RULES, function ($t) {
                    $t->engine = 'InnoDB';
                    $t->increments('id');
                    $t->integer('template_id')->unsigned()->nullable()->index();
                    $t->integer('server_id')->unsigned()->nullable()->index();
                    $t->string('kind', 16);
                    $t->string('pattern', 128);
                    $t->string('comparison', 8)->default('problem');
                    $t->decimal('threshold', 8, 2)->nullable();
                    $t->integer('for_minutes')->default(10);
                    $t->string('action', 16)->default('warning');
                    $t->string('severity', 16)->default('Medium');
                    $t->string('updated_by', 128)->nullable();
                    $t->timestamps();
                });
            }
            if (!$schema->hasTable(self::CHECKS)) {
                $schema->create(self::CHECKS, function ($t) {
                    $t->engine = 'InnoDB';
                    $t->increments('id');
                    $t->integer('server_id')->unsigned();
                    $t->string('check_key', 160);
                    $t->string('kind', 16);
                    $t->string('name', 128);
                    $t->string('state', 12)->default('ok');
                    $t->decimal('value', 10, 2)->nullable();
                    $t->string('detail', 255)->nullable();
                    $t->string('level', 12)->default('none');
                    $t->timestamp('level_since')->nullable();
                    $t->boolean('alerted')->default(0);
                    $t->timestamp('last_ok_at')->nullable();
                    $t->timestamp('last_seen_at')->nullable();
                    $t->unique(['server_id', 'check_key']);
                });
            }
            if ($schema->hasTable('tblsahdevcli_server_telemetry') && !$schema->hasColumn('tblsahdevcli_server_telemetry', 'monitor_template_id')) {
                $schema->table('tblsahdevcli_server_telemetry', function ($t) {
                    $t->integer('monitor_template_id')->unsigned()->nullable();
                });
            }
            if (!Capsule::table(self::TEMPLATES)->exists()) {
                $id = (int) Capsule::table(self::TEMPLATES)->insertGetId(['name' => 'Standard hosting', 'is_default' => 1, 'updated_by' => 'Sahdev',
                    'created_at' => Carbon::now(), 'updated_at' => Carbon::now()]);
                foreach (self::DEFAULT_RULES as $r) {
                    self::insertRule(['template_id' => $id, 'kind' => $r[0], 'pattern' => $r[1], 'comparison' => $r[2], 'threshold' => $r[3],
                        'for_minutes' => $r[4], 'action' => $r[5], 'severity' => $r[6]], 'Sahdev');
                }
            }
        } catch (\Throwable $e) {
            ModuleLogger::warning('MonitorRules.ensureSchema', $e->getMessage(), null);
        }
    }

    public static function category(string $name): string
    {
        return self::CATEGORIES[strtolower(trim($name))] ?? '';
    }

    public static function templates(): array
    {
        return Capsule::table(self::TEMPLATES)->orderBy('is_default', 'desc')->orderBy('name')->get()->all();
    }

    public static function defaultTemplateId(): int
    {
        return (int) (Capsule::table(self::TEMPLATES)->where('is_default', 1)->value('id') ?: Capsule::table(self::TEMPLATES)->orderBy('id')->value('id'));
    }

    /** server id => template id it uses (the default one when none is set or the set one is gone). */
    public static function assignments(array $serverIds): array
    {
        $known = Capsule::table(self::TEMPLATES)->pluck('id')->all();
        $set = Capsule::schema()->hasColumn('tblsahdevcli_server_telemetry', 'monitor_template_id')
            ? Capsule::table('tblsahdevcli_server_telemetry')->whereIn('server_id', $serverIds ?: [0])->pluck('monitor_template_id', 'server_id')->all() : [];
        $default = self::defaultTemplateId();
        $out = [];
        foreach ($serverIds as $sid) {
            $tid = (int) ($set[$sid] ?? 0);
            $out[(int) $sid] = in_array($tid, array_map('intval', $known), true) ? $tid : $default;
        }

        return $out;
    }

    /** The rules that can apply to one server: its overrides and its template's rules. */
    public static function rulesFor(int $serverId): array
    {
        $tid = self::assignments([$serverId])[$serverId] ?? 0;

        return Capsule::table(self::RULES)->where(function ($q) use ($serverId, $tid) {
            $q->where('server_id', $serverId)->orWhere(function ($q2) use ($tid) {
                $q2->whereNull('server_id')->where('template_id', $tid);
            });
        })->get()->all();
    }

    /**
     * The rule level in force for a check and what it says now.
     * @param array $check kind, name, state (ok|problem|off|unknown), value
     * @return array{action:string, rule:?object, rules:array} action: incident, warning, ignore or none
     */
    public static function resolve(array $check, array $rules): array
    {
        $cat = $check['kind'] === 'service' ? self::category((string) $check['name']) : '';
        $name = strtolower((string) $check['name']);
        $matches = [];
        foreach ([true, false] as $serverLevel) {
            foreach ([$name, $cat !== '' ? 'category:' . $cat : null, '*'] as $want) {
                if ($want === null) {
                    continue;
                }
                $matches = array_values(array_filter($rules, function ($r) use ($check, $serverLevel, $want) {
                    return $r->kind === $check['kind'] && (($r->server_id !== null) === $serverLevel) && strtolower((string) $r->pattern) === $want;
                }));
                if ($matches) {
                    break 2;
                }
            }
        }
        $rank = ['none' => 0, 'warning' => 1, 'incident' => 2];
        $action = 'none';
        $rule = null;
        foreach ($matches as $r) {
            if ($r->action === 'ignore') {
                return ['action' => 'ignore', 'rule' => $r, 'rules' => $matches];
            }
            $holds = $r->comparison === 'gte'
                ? ($check['value'] !== null && (float) $check['value'] >= (float) $r->threshold)
                : ($check['state'] === 'problem');
            if ($holds && $rank[$r->action] > $rank[$action]) {
                $action = $r->action;
                $rule = $r;
            }
        }

        return ['action' => $action, 'rule' => $rule ?: ($matches[0] ?? null), 'rules' => $matches];
    }

    /** One line saying what a rule does, for the page and the incident summary. */
    public static function describe($r): string
    {
        $what = ['incident' => 'Open incident', 'warning' => 'Warn only', 'ignore' => 'Ignore'][$r->action] ?? $r->action;
        if ($r->action === 'ignore') {
            return $what;
        }
        $when = $r->comparison === 'gte' ? ' at ' . rtrim(rtrim(number_format((float) $r->threshold, 2, '.', ''), '0'), '.') . ($r->kind === 'load' ? '× CPUs' : '%') . ' or more' : ' when down';

        return $what . $when . ' for ' . (int) $r->for_minutes . ' min' . ($r->action === 'incident' ? ' (' . $r->severity . ')' : '');
    }

    /**
     * The Incident Center's monitoring forms (field monitor_action). Callers check the permission and CSRF first.
     * @return array{ok:bool,message:string}
     */
    public static function handlePost(array $post, string $actor): array
    {
        self::ensureSchema();
        $op = (string) ($post['monitor_action'] ?? '');
        $id = (int) ($post['id'] ?? 0);
        try {
            if ($op === 'template_new' || $op === 'template_copy') {
                $from = $op === 'template_copy' ? $id : self::defaultTemplateId();
                $src = Capsule::table(self::TEMPLATES)->where('id', $from)->first();
                $name = trim((string) ($post['name'] ?? '')) ?: ($src ? 'Copy of ' . $src->name : 'New template');
                $new = (int) Capsule::table(self::TEMPLATES)->insertGetId(['name' => mb_substr($name, 0, 100), 'is_default' => 0, 'updated_by' => $actor,
                    'created_at' => Carbon::now(), 'updated_at' => Carbon::now()]);
                foreach (Capsule::table(self::RULES)->where('template_id', $from)->whereNull('server_id')->get() as $r) {
                    self::insertRule(['template_id' => $new] + (array) $r, $actor);
                }
                return ['ok' => true, 'message' => "Template \"{$name}\" created with the rules of " . ($src ? "\"{$src->name}\"" : 'the default template') . '.'];
            }
            if ($op === 'template_rename') {
                $name = trim((string) ($post['name'] ?? ''));
                if ($name === '' || !Capsule::table(self::TEMPLATES)->where('id', $id)->exists()) {
                    return ['ok' => false, 'message' => 'Give the template a name.'];
                }
                Capsule::table(self::TEMPLATES)->where('id', $id)->update(['name' => mb_substr($name, 0, 100), 'updated_by' => $actor, 'updated_at' => Carbon::now()]);
                return ['ok' => true, 'message' => 'Template renamed.'];
            }
            if ($op === 'template_default') {
                if (!Capsule::table(self::TEMPLATES)->where('id', $id)->exists()) {
                    return ['ok' => false, 'message' => 'Template not found.'];
                }
                Capsule::table(self::TEMPLATES)->update(['is_default' => 0]);
                Capsule::table(self::TEMPLATES)->where('id', $id)->update(['is_default' => 1, 'updated_by' => $actor, 'updated_at' => Carbon::now()]);
                return ['ok' => true, 'message' => 'Servers without a template now use this one.'];
            }
            if ($op === 'template_delete') {
                $t = Capsule::table(self::TEMPLATES)->where('id', $id)->first();
                if (!$t || $t->is_default) {
                    return ['ok' => false, 'message' => 'The default template cannot be deleted. Make another one the default first.'];
                }
                Capsule::table(self::RULES)->where('template_id', $id)->whereNull('server_id')->delete();
                Capsule::table(self::TEMPLATES)->where('id', $id)->delete();
                if (Capsule::schema()->hasColumn('tblsahdevcli_server_telemetry', 'monitor_template_id')) {
                    Capsule::table('tblsahdevcli_server_telemetry')->where('monitor_template_id', $id)->update(['monitor_template_id' => null]);
                }
                return ['ok' => true, 'message' => "Template \"{$t->name}\" deleted. Its servers now use the default template."];
            }
            if ($op === 'rule_save') {
                $row = self::ruleFromPost($post);
                if (is_string($row)) {
                    return ['ok' => false, 'message' => $row];
                }
                if ($id > 0) {
                    Capsule::table(self::RULES)->where('id', $id)->update(['comparison' => $row['comparison'], 'threshold' => $row['threshold'], 'for_minutes' => $row['for_minutes'],
                        'action' => $row['action'], 'severity' => $row['severity'], 'updated_by' => $actor, 'updated_at' => Carbon::now()]);
                    return ['ok' => true, 'message' => 'Rule saved.'];
                }
                self::insertRule($row, $actor);
                return ['ok' => true, 'message' => 'Rule added.'];
            }
            if ($op === 'rule_delete') {
                Capsule::table(self::RULES)->where('id', $id)->delete();
                return ['ok' => true, 'message' => 'Rule removed.'];
            }
            if ($op === 'assign') {
                $tid = (int) ($post['template_id'] ?? 0);
                $sids = array_values(array_filter(array_map('intval', (array) ($post['server_ids'] ?? []))));
                if (!$sids || !Capsule::table(self::TEMPLATES)->where('id', $tid)->exists()) {
                    return ['ok' => false, 'message' => 'Pick a template and at least one server.'];
                }
                foreach ($sids as $sid) {
                    Capsule::table('tblsahdevcli_server_telemetry')->updateOrInsert(['server_id' => $sid], ['monitor_template_id' => $tid, 'updated_at' => Carbon::now()]);
                }
                return ['ok' => true, 'message' => 'Template applied to ' . count($sids) . ' server(s). It takes effect at the next poll.'];
            }
            if ($op === 'override') {
                // One server, one check: follow the template, or open/warn/ignore with the limit and minutes in force now.
                $sid = (int) ($post['server_id'] ?? 0);
                $kind = (string) ($post['kind'] ?? '');
                $name = trim((string) ($post['name'] ?? ''));
                $action = (string) ($post['action'] ?? '');
                if ($sid < 1 || $name === '' || !in_array($kind, self::KINDS, true)) {
                    return ['ok' => false, 'message' => 'Unknown check.'];
                }
                Capsule::table(self::RULES)->where('server_id', $sid)->where('kind', $kind)->where('pattern', $name)->delete();
                if ($action === 'template') {
                    return ['ok' => true, 'message' => "{$name} follows the template again."];
                }
                if (!in_array($action, self::ACTIONS, true)) {
                    return ['ok' => false, 'message' => 'Unknown action.'];
                }
                $inForce = self::resolve(['kind' => $kind, 'name' => $name, 'state' => 'problem', 'value' => null], self::rulesFor($sid))['rules'];
                $base = $inForce ? (array) $inForce[0] : [];
                foreach ($inForce as $r) {
                    if ($r->action === $action) {
                        $base = (array) $r;
                    }
                }
                self::insertRule(['server_id' => $sid, 'kind' => $kind, 'pattern' => $name,
                    'comparison' => in_array($kind, ['service', 'reachable'], true) ? 'problem' : 'gte',
                    'threshold' => $base['threshold'] ?? (in_array($kind, ['service', 'reachable'], true) ? null : 90),
                    'for_minutes' => $base['for_minutes'] ?? 10, 'action' => $action, 'severity' => $base['severity'] ?? 'High'], $actor);
                return ['ok' => true, 'message' => "{$name} on this server: " . ['incident' => 'opens an incident', 'warning' => 'warns only', 'ignore' => 'is ignored'][$action] . '.'];
            }
        } catch (\Throwable $e) {
            ModuleLogger::warning('MonitorRules.handlePost', $e->getMessage(), null);
            return ['ok' => false, 'message' => 'Could not save: ' . $e->getMessage()];
        }

        return ['ok' => false, 'message' => 'Unknown monitoring action.'];
    }

    /** @return array|string the rule row, or what is wrong with the form */
    private static function ruleFromPost(array $post)
    {
        $kind = (string) ($post['kind'] ?? '');
        $match = trim((string) ($post['pattern'] ?? '')) ?: '*';
        $action = (string) ($post['action'] ?? '');
        $severity = (string) ($post['severity'] ?? 'High');
        if (!in_array($kind, self::KINDS, true) || !in_array($action, self::ACTIONS, true) || !in_array($severity, self::SEVERITIES, true)) {
            return 'Pick what to check, the action and the severity.';
        }
        $tid = (int) ($post['template_id'] ?? 0);
        $sid = (int) ($post['server_id'] ?? 0);
        if ((int) ($post['id'] ?? 0) === 0 && !($tid > 0 && Capsule::table(self::TEMPLATES)->where('id', $tid)->exists()) && $sid < 1) {
            return 'Template not found.';
        }
        $valueKind = !in_array($kind, ['service', 'reachable'], true);
        $threshold = $valueKind ? (float) ($post['threshold'] ?? 0) : null;
        if ($valueKind && $action !== 'ignore' && ($threshold <= 0 || $threshold > 100)) {
            return 'Give a limit above 0' . ($kind === 'load' ? ' (times the CPU count).' : ' and up to 100%.');
        }

        return ['template_id' => $sid > 0 ? null : $tid, 'server_id' => $sid > 0 ? $sid : null, 'kind' => $kind, 'pattern' => mb_substr($match, 0, 128),
            'comparison' => $valueKind ? 'gte' : 'problem', 'threshold' => $threshold,
            'for_minutes' => max(0, min(1440, (int) ($post['for_minutes'] ?? 10))), 'action' => $action, 'severity' => $severity];
    }

    private static function insertRule(array $r, string $actor): void
    {
        Capsule::table(self::RULES)->insert(['template_id' => $r['template_id'] ?? null, 'server_id' => $r['server_id'] ?? null, 'kind' => $r['kind'],
            'pattern' => $r['pattern'], 'comparison' => $r['comparison'], 'threshold' => $r['threshold'], 'for_minutes' => (int) $r['for_minutes'],
            'action' => $r['action'], 'severity' => $r['severity'], 'updated_by' => $actor, 'created_at' => Carbon::now(), 'updated_at' => Carbon::now()]);
    }
}
