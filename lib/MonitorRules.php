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
    const ROLE_TEMPLATES = 'tblsahdevcli_monitor_roles';
    const CUSTOM = 'tblsahdevcli_monitor_custom_checks';
    const KINDS = ['service', 'disk', 'load', 'memory', 'swap', 'reachable', 'custom'];
    /** Server roles as ServerTelemetryService::detectServerRole() stores them; anything else counts as other. */
    const ROLES = ['root' => 'Root (cPanel/WHM)', 'reseller' => 'Reseller (cPanel/WHM)', 'vps_node' => 'VPS node (Virtualizor)', 'plesk' => 'Plesk',
        'directadmin' => 'DirectAdmin', 'webuzo' => 'Webuzo', 'other' => 'Other'];
    const CUSTOM_TYPES = ['port' => 'Port open', 'ping' => 'Ping', 'http' => 'Web address', 'dns' => 'DNS name'];
    const CUSTOM_MAX = 20;
    /** Kinds that are up or down (no limit); the others compare a value with a limit. */
    const STATE_KINDS = ['service', 'reachable', 'custom'];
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
        'virtualizor panel (port 4085/4084)' => 'panel', 'ssh (port 22)' => 'system',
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
            if (!$schema->hasTable(self::ROLE_TEMPLATES)) {
                $schema->create(self::ROLE_TEMPLATES, function ($t) {
                    $t->engine = 'InnoDB';
                    $t->increments('id');
                    $t->string('role', 32)->unique();
                    $t->integer('template_id')->unsigned();
                    $t->string('updated_by', 128)->nullable();
                    $t->timestamps();
                });
            }
            if (!$schema->hasTable(self::CUSTOM)) {
                $schema->create(self::CUSTOM, function ($t) {
                    $t->engine = 'InnoDB';
                    $t->increments('id');
                    $t->integer('template_id')->unsigned()->nullable()->index();
                    $t->integer('server_id')->unsigned()->nullable()->index();
                    $t->string('type', 8);
                    $t->string('label', 100);
                    $t->string('target', 255);
                    $t->integer('port')->unsigned()->nullable();
                    $t->string('expect', 255)->nullable();
                    $t->string('action', 16)->default('incident');
                    $t->string('severity', 16)->default('High');
                    $t->integer('for_minutes')->default(5);
                    $t->boolean('enabled')->default(1);
                    $t->string('updated_by', 128)->nullable();
                    $t->timestamps();
                });
            }
            if (!$schema->hasColumn(self::CHECKS, 'warned')) {
                // 6.5.0: a warning alerts staff once per episode.
                $schema->table(self::CHECKS, function ($t) {
                    $t->boolean('warned')->default(0);
                });
            }
            // 6.9.17: staff close one warning (resolved or a false positive), or keep it off the status page.
            $more = [
                'dismissed' => function ($t) { $t->string('dismissed', 16)->nullable(); },
                'dismissed_by' => function ($t) { $t->string('dismissed_by', 128)->nullable(); },
                'status_page_skip' => function ($t) { $t->boolean('status_page_skip')->default(0); },
            ];
            foreach ($more as $col => $add) {
                if (!$schema->hasColumn(self::CHECKS, $col)) {
                    $schema->table(self::CHECKS, $add);
                }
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

    /** server id => template id it uses: its own template, else its role's template, else the default one. */
    public static function assignments(array $serverIds): array
    {
        $out = [];
        foreach (self::assignmentDetail($serverIds) as $sid => $d) {
            $out[$sid] = $d['template'];
        }

        return $out;
    }

    /** server id => template (id), via (server, role or default) and role. */
    public static function assignmentDetail(array $serverIds): array
    {
        $known = array_map('intval', Capsule::table(self::TEMPLATES)->pluck('id')->all());
        $rows = [];
        if (Capsule::schema()->hasColumn('tblsahdevcli_server_telemetry', 'monitor_template_id')) {
            foreach (Capsule::table('tblsahdevcli_server_telemetry')->whereIn('server_id', $serverIds ?: [0])->get(['server_id', 'monitor_template_id', 'server_role']) as $r) {
                $rows[(int) $r->server_id] = $r;
            }
        }
        $byRole = Capsule::schema()->hasTable(self::ROLE_TEMPLATES) ? Capsule::table(self::ROLE_TEMPLATES)->pluck('template_id', 'role')->all() : [];
        $default = self::defaultTemplateId();
        $out = [];
        foreach ($serverIds as $sid) {
            $sid = (int) $sid;
            $role = (string) ($rows[$sid]->server_role ?? '');
            $role = isset(self::ROLES[$role]) ? $role : 'other';
            $own = (int) ($rows[$sid]->monitor_template_id ?? 0);
            $viaRole = (int) ($byRole[$role] ?? 0);
            if (in_array($own, $known, true)) {
                $out[$sid] = ['template' => $own, 'via' => 'server', 'role' => $role];
            } elseif (in_array($viaRole, $known, true)) {
                $out[$sid] = ['template' => $viaRole, 'via' => 'role', 'role' => $role];
            } else {
                $out[$sid] = ['template' => $default, 'via' => 'default', 'role' => $role];
            }
        }

        return $out;
    }

    /** Enabled custom checks for one server: its own and its template's (target {host} not yet filled in). */
    public static function customFor(int $serverId, ?int $templateId = null): array
    {
        if (!Capsule::schema()->hasTable(self::CUSTOM)) {
            return [];
        }
        $tid = $templateId ?? (self::assignments([$serverId])[$serverId] ?? 0);

        return Capsule::table(self::CUSTOM)->where('enabled', 1)->where(function ($q) use ($serverId, $tid) {
            $q->where('server_id', $serverId)->orWhere(function ($q2) use ($tid) {
                $q2->whereNull('server_id')->where('template_id', $tid);
            });
        })->orderBy('id')->limit(self::CUSTOM_MAX)->get()->all();
    }

    /** The rules that can apply to one server: its overrides, its template's rules, and one rule per custom check. */
    public static function rulesFor(int $serverId): array
    {
        $tid = self::assignments([$serverId])[$serverId] ?? 0;
        $rules = Capsule::table(self::RULES)->where(function ($q) use ($serverId, $tid) {
            $q->where('server_id', $serverId)->orWhere(function ($q2) use ($tid) {
                $q2->whereNull('server_id')->where('template_id', $tid);
            });
        })->get()->all();
        // A custom check carries its own action, minutes and severity; a server choice on a template's check still wins.
        foreach (self::customFor($serverId, $tid) as $c) {
            $rules[] = (object) ['id' => 0, 'custom_id' => (int) $c->id, 'template_id' => $c->template_id, 'server_id' => $c->server_id, 'kind' => 'custom',
                'pattern' => (string) $c->label, 'comparison' => 'problem', 'threshold' => null, 'for_minutes' => (int) $c->for_minutes,
                'action' => (string) $c->action, 'severity' => (string) $c->severity];
        }

        return $rules;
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
        $res = self::handleOp($post, $actor);
        // 6.9.17: a rule change takes effect at once: a check staff now ignore stops warning without waiting for a poll.
        if ($res['ok'] && !in_array((string) ($post['monitor_action'] ?? ''), ['check_dismiss', 'check_status_page'], true)) {
            require_once __DIR__ . '/MonitorEngine.php';
            if (class_exists(__NAMESPACE__ . '\MonitorEngine')) {
                MonitorEngine::refresh();
            }
        }

        return $res;
    }

    private static function handleOp(array $post, string $actor): array
    {
        self::ensureSchema();
        $op = (string) ($post['monitor_action'] ?? '');
        $id = (int) ($post['id'] ?? 0);
        try {
            if ($op === 'check_dismiss' || $op === 'check_status_page') {
                return self::checkOp($op, $post, $actor);
            }
            if ($op === 'template_new' || $op === 'template_copy') {
                $from = $op === 'template_copy' ? $id : self::defaultTemplateId();
                $src = Capsule::table(self::TEMPLATES)->where('id', $from)->first();
                $name = trim((string) ($post['name'] ?? '')) ?: ($src ? 'Copy of ' . $src->name : 'New template');
                $new = (int) Capsule::table(self::TEMPLATES)->insertGetId(['name' => mb_substr($name, 0, 100), 'is_default' => 0, 'updated_by' => $actor,
                    'created_at' => Carbon::now(), 'updated_at' => Carbon::now()]);
                foreach (Capsule::table(self::RULES)->where('template_id', $from)->whereNull('server_id')->get() as $r) {
                    self::insertRule(['template_id' => $new] + (array) $r, $actor);
                }
                foreach (Capsule::table(self::CUSTOM)->where('template_id', $from)->whereNull('server_id')->get() as $c) {
                    $row = (array) $c;
                    unset($row['id']);
                    Capsule::table(self::CUSTOM)->insert(['template_id' => $new, 'updated_by' => $actor, 'created_at' => Carbon::now(), 'updated_at' => Carbon::now()] + $row);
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
                Capsule::table(self::CUSTOM)->where('template_id', $id)->whereNull('server_id')->delete();
                Capsule::table(self::ROLE_TEMPLATES)->where('template_id', $id)->delete();
                Capsule::table(self::TEMPLATES)->where('id', $id)->delete();
                if (Capsule::schema()->hasColumn('tblsahdevcli_server_telemetry', 'monitor_template_id')) {
                    Capsule::table('tblsahdevcli_server_telemetry')->where('monitor_template_id', $id)->update(['monitor_template_id' => null]);
                }
                return ['ok' => true, 'message' => "Template \"{$t->name}\" deleted. Its servers and roles now use the default template."];
            }
            if ($op === 'template_from_servers') {
                // The combined table of the ticked servers, saved into a new template (the default template's rules as
                // the fallback for anything not listed) or into an existing one (6.9.17). Only rows staff changed from
                // what the template already does become exact rules, so an untouched row adds nothing.
                $name = trim((string) ($post['name'] ?? ''));
                $target = (int) ($post['target_template'] ?? 0);
                $sids = array_values(array_filter(array_map('intval', (array) ($post['server_ids'] ?? []))));
                $rows = array_values(array_filter((array) ($post['rows'] ?? []), 'is_array'));
                $into = $target > 0 ? Capsule::table(self::TEMPLATES)->where('id', $target)->first() : null;
                if ($target > 0 && !$into) {
                    return ['ok' => false, 'message' => 'Template not found.'];
                }
                if (!$rows || (!$into && $name === '')) {
                    return ['ok' => false, 'message' => 'Give the new template a name and test or compare at least one server first.'];
                }
                if (!$into && Capsule::table(self::TEMPLATES)->where('name', mb_substr($name, 0, 100))->exists()) {
                    return ['ok' => false, 'message' => "There is already a template called \"{$name}\". Choose another name."];
                }
                $from = $into ? (int) $into->id : self::defaultTemplateId();
                $base = Capsule::table(self::RULES)->whereNull('server_id')->where('template_id', $from)->get()->all();
                $exact = [];
                $same = 0;
                foreach ($rows as $row) {
                    if (($row['rule_action'] ?? '') === 'fallback') {
                        continue;
                    }
                    if (self::unchanged($row, $base)) {
                        $same++;
                        continue;
                    }
                    $kind = (string) ($row['kind'] ?? '');
                    $rule = $kind === 'custom' ? 'Custom checks are kept with their own template.' : self::ruleFromPost([
                        'id' => 1, 'kind' => $kind, 'pattern' => trim((string) ($row['name'] ?? '')), 'rule_action' => $row['rule_action'] ?? '',
                        'severity' => $row['severity'] ?? 'High', 'threshold' => $row['threshold'] ?? null, 'for_minutes' => $row['for_minutes'] ?? 10,
                    ]);
                    if (is_string($rule) || trim((string) ($row['name'] ?? '')) === '') {
                        return ['ok' => false, 'message' => 'Row "' . ($row['name'] ?? '?') . '": ' . (is_string($rule) ? $rule : 'no name')];
                    }
                    $exact[] = $rule;
                }
                if ($into) {
                    $new = (int) $into->id;
                    $name = (string) $into->name;
                    Capsule::table(self::TEMPLATES)->where('id', $new)->update(['updated_by' => $actor, 'updated_at' => Carbon::now()]);
                } else {
                    $new = (int) Capsule::table(self::TEMPLATES)->insertGetId(['name' => mb_substr($name, 0, 100), 'is_default' => 0, 'updated_by' => $actor,
                        'created_at' => Carbon::now(), 'updated_at' => Carbon::now()]);
                    foreach ($base as $r) {
                        self::insertRule(['template_id' => $new] + (array) $r, $actor);
                    }
                }
                foreach ($exact as $r) {
                    // An exact rule replaces the template's own rule for the same check, if it has one.
                    Capsule::table(self::RULES)->where('template_id', $new)->whereNull('server_id')->where('kind', $r['kind'])->where('pattern', $r['pattern'])->delete();
                    self::insertRule(['template_id' => $new, 'server_id' => null] + $r, $actor);
                }
                $applied = $sids && !empty($post['apply']);
                if ($applied) {
                    foreach ($sids as $sid) {
                        Capsule::table('tblsahdevcli_server_telemetry')->updateOrInsert(['server_id' => $sid], ['monitor_template_id' => $new, 'updated_at' => Carbon::now()]);
                    }
                }
                $kept = $same ? " {$same} row(s) already matched the template and were left as they were." : '';
                $tail = $applied ? ' Applied to ' . count($sids) . ' server(s); it takes effect at the next poll.' : '';
                return ['ok' => true, 'message' => ($into ? "Template \"{$name}\" updated with " . count($exact) . ' rule(s).'
                    : "Template \"{$name}\" created with " . count($exact) . ' rule(s) for the listed checks, plus the default template\'s rules for anything new.') . $kept . $tail];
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
                if (!$sids || ($tid !== 0 && !Capsule::table(self::TEMPLATES)->where('id', $tid)->exists())) {
                    return ['ok' => false, 'message' => 'Pick a template and at least one server.'];
                }
                foreach ($sids as $sid) {
                    Capsule::table('tblsahdevcli_server_telemetry')->updateOrInsert(['server_id' => $sid], ['monitor_template_id' => $tid ?: null, 'updated_at' => Carbon::now()]);
                }
                return ['ok' => true, 'message' => ($tid ? 'Template applied to ' : 'Role template restored on ') . count($sids) . ' server(s). It takes effect at the next poll.'];
            }
            if ($op === 'role_save') {
                $saved = 0;
                foreach ((array) ($post['roles'] ?? []) as $role => $tid) {
                    $tid = (int) $tid;
                    if (!isset(self::ROLES[$role])) {
                        continue;
                    }
                    Capsule::table(self::ROLE_TEMPLATES)->where('role', $role)->delete();
                    if ($tid > 0 && Capsule::table(self::TEMPLATES)->where('id', $tid)->exists()) {
                        Capsule::table(self::ROLE_TEMPLATES)->insert(['role' => $role, 'template_id' => $tid, 'updated_by' => $actor, 'created_at' => Carbon::now(), 'updated_at' => Carbon::now()]);
                        $saved++;
                    }
                }
                return ['ok' => true, 'message' => "Role templates saved ({$saved} set, the rest use the default template). Servers without their own template follow them at the next poll."];
            }
            if ($op === 'custom_save') {
                $row = self::customFromPost($post, $id);
                if (is_string($row)) {
                    return ['ok' => false, 'message' => $row];
                }
                if ($id > 0) {
                    unset($row['template_id'], $row['server_id']);
                    Capsule::table(self::CUSTOM)->where('id', $id)->update($row + ['updated_by' => $actor, 'updated_at' => Carbon::now()]);
                    return ['ok' => true, 'message' => "Custom check \"{$row['label']}\" saved."];
                }
                Capsule::table(self::CUSTOM)->insert($row + ['updated_by' => $actor, 'created_at' => Carbon::now(), 'updated_at' => Carbon::now()]);
                return ['ok' => true, 'message' => "Custom check \"{$row['label']}\" added. It runs from the next poll; Test now shows it at once."];
            }
            if ($op === 'custom_delete') {
                Capsule::table(self::CUSTOM)->where('id', $id)->delete();
                return ['ok' => true, 'message' => 'Custom check removed.'];
            }
            if ($op === 'override') {
                // One server, one check: follow the template, or open/warn/ignore with the limit and minutes in force now.
                $sid = (int) ($post['server_id'] ?? 0);
                $kind = (string) ($post['kind'] ?? '');
                $name = trim((string) ($post['name'] ?? ''));
                $action = (string) ($post['rule_action'] ?? '');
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
                    'comparison' => in_array($kind, self::STATE_KINDS, true) ? 'problem' : 'gte',
                    'threshold' => $base['threshold'] ?? (in_array($kind, self::STATE_KINDS, true) ? null : 90),
                    'for_minutes' => $base['for_minutes'] ?? 10, 'action' => $action, 'severity' => $base['severity'] ?? 'High'], $actor);
                return ['ok' => true, 'message' => "{$name} on this server: " . ['incident' => 'opens an incident', 'warning' => 'warns only', 'ignore' => 'is ignored'][$action] . '.'];
            }
        } catch (\Throwable $e) {
            ModuleLogger::warning('MonitorRules.handlePost', $e->getMessage(), null);
            return ['ok' => false, 'message' => 'Could not save: ' . $e->getMessage()];
        }

        return ['ok' => false, 'message' => 'Unknown monitoring action.'];
    }

    /**
     * 6.9.17: one check on one server. check_dismiss closes its warning as resolved or a false positive; it stays
     * closed until the check is fine again (MonitorEngine). check_status_page keeps it off the status page, or counts
     * it again. A false positive and a hidden entry also take the time it was wrong off the status page's history.
     */
    private static function checkOp(string $op, array $post, string $actor): array
    {
        require_once __DIR__ . '/StatusPageSync.php';
        $sid = (int) ($post['server_id'] ?? 0);
        $c = Capsule::table(self::CHECKS)->where('server_id', $sid)->where('check_key', (string) ($post['check_key'] ?? ''))->first();
        if (!$c) {
            return ['ok' => false, 'message' => 'Unknown check.'];
        }
        $name = (string) $c->name;
        $since = (string) ($c->level_since ?? '');
        if ($op === 'check_status_page') {
            $skip = !empty($post['skip']);
            Capsule::table(self::CHECKS)->where('id', $c->id)->update(['status_page_skip' => $skip ? 1 : 0]);
            if ($skip && $since !== '') {
                StatusPageSync::queueVoid($sid, $since);
            }

            return ['ok' => true, 'message' => $skip ? "{$name} is left out of the status page." : "{$name} counts on the status page again."];
        }
        $how = (string) ($post['how'] ?? '');
        if (!in_array($how, ['resolved', 'false_positive'], true)) {
            return ['ok' => false, 'message' => 'Unknown action.'];
        }
        if ($c->level === 'none' || (int) $c->alerted === 1) {
            return ['ok' => false, 'message' => "{$name} has no open warning. An incident is closed in the Incident Center."];
        }
        if ($c->level !== 'warning') {
            return ['ok' => false, 'message' => "{$name} is about to open an incident, so it cannot be closed as a warning. If it is not a real problem, change its rule."];
        }
        Capsule::table(self::CHECKS)->where('id', $c->id)->update(['dismissed' => $how, 'dismissed_by' => mb_substr($actor, 0, 128),
            'level' => 'none', 'level_since' => null, 'warned' => 0] + ($how === 'false_positive' ? ['status_page_skip' => 1] : []));
        if ($how === 'false_positive' && $since !== '') {
            StatusPageSync::queueVoid($sid, $since);
        }

        return ['ok' => true, 'message' => $how === 'resolved'
            ? "{$name}: warning closed as resolved. It warns again only if the check fails after it was fine."
            : "{$name}: warning closed as a false positive and taken off the status page. It warns again only if the check fails after it was fine."];
    }

    /**
     * The combined table of some servers (or of every server of one role): every check they report, side by side,
     * with how many have it, their states, and what the template does today (the default template unless one is
     * given). $live holds checks a live test just found (server id => MonitorEngine::preview() rows); the other
     * servers show their last poll.
     * @return array{ok:bool, message?:string, servers?:array, rows?:array, total?:int, template_id?:int}
     */
    public static function compare(array $serverIds, string $role = '', array $live = [], int $templateId = 0): array
    {
        self::ensureSchema();
        $all = array_map('intval', Capsule::table('tblservers')->where('disabled', 0)->pluck('id')->all());
        $detail = self::assignmentDetail($role !== '' ? $all : array_values(array_intersect($all, array_map('intval', $serverIds))));
        if ($role !== '') {
            $detail = array_filter($detail, function ($d) use ($role) { return $d['role'] === $role; });
        }
        $sids = array_keys($detail);
        if (!$sids) {
            return ['ok' => false, 'message' => $role !== '' ? 'No active servers have that role.' : 'Tick at least one server.'];
        }
        $names = Capsule::table('tblservers')->whereIn('id', $sids)->pluck('name', 'id')->all();
        $tel = [];
        foreach (Capsule::table('tblsahdevcli_server_telemetry')->whereIn('server_id', $sids)->get(['server_id', 'server_stats_json', 'last_polled_at']) as $t) {
            $tel[(int) $t->server_id] = $t;
        }
        $servers = [];
        foreach ($sids as $sid) {
            $stats = (array) json_decode((string) ($tel[$sid]->server_stats_json ?? ''), true);
            $servers[$sid] = ['name' => (string) ($names[$sid] ?? "Server #{$sid}"), 'role' => $detail[$sid]['role'], 'polled' => (string) ($tel[$sid]->last_polled_at ?? ''),
                'notes' => (array) ($stats['notes'] ?? []), 'checks' => 0, 'live' => isset($live[$sid])];
        }
        $found = [];
        foreach (Capsule::table(self::CHECKS)->whereIn('server_id', $sids)->where('kind', '!=', 'custom')->orderBy('kind')->orderBy('name')->get() as $c) {
            if (!isset($live[(int) $c->server_id])) {
                $found[] = [(int) $c->server_id, (string) $c->kind, (string) $c->name, (string) $c->state, $c->value];
            }
        }
        foreach ($live as $sid => $list) {
            foreach (isset($servers[$sid]) ? (array) $list : [] as $c) {
                if (($c['kind'] ?? 'custom') !== 'custom' && trim((string) ($c['name'] ?? '')) !== '') {
                    $found[] = [(int) $sid, (string) $c['kind'], (string) $c['name'], (string) ($c['state'] ?? 'unknown'), $c['value'] ?? null];
                }
            }
        }
        $rows = [];
        foreach ($found as list($sid, $kind, $name, $state, $value)) {
            $key = $kind . ':' . strtolower($name);
            if (!isset($rows[$key])) {
                $rows[$key] = ['kind' => $kind, 'name' => $name, 'category' => $kind === 'service' ? self::category($name) : '', 'on' => []];
            }
            if (!isset($rows[$key]['on'][$sid])) {
                $servers[$sid]['checks']++;
            }
            $rows[$key]['on'][$sid] = ['state' => $state, 'value' => $value];
        }
        $tid = $templateId > 0 && Capsule::table(self::TEMPLATES)->where('id', $templateId)->exists() ? $templateId : self::defaultTemplateId();
        $base = Capsule::table(self::RULES)->whereNull('server_id')->where('template_id', $tid)->get()->all();
        foreach ($rows as &$r) {
            $r['suggest'] = self::suggest($r['kind'], $r['name'], $base);
            $r['count'] = count($r['on']);
        }
        unset($r);
        uasort($rows, function ($a, $b) {
            return [$b['count'], $a['kind'], strtolower($a['name'])] <=> [$a['count'], $b['kind'], strtolower($b['name'])];
        });

        return ['ok' => true, 'servers' => $servers, 'rows' => array_values($rows), 'total' => count($sids), 'template_id' => $templateId > 0 ? $tid : 0];
    }

    /**
     * "Test selected and combine" (6.9.17): a live test of each ticked server (nothing saved, no incident opened),
     * then the combined table of what the tests found. A server the time budget leaves out, or that does not answer,
     * shows its last poll and says why.
     * @param callable|null $test server id => ServerTelemetryService::testServer() result; the tests pass a fake
     */
    public static function testAndCompare(array $serverIds, int $templateId = 0, ?callable $test = null, float $budget = 40.0): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $serverIds))));
        // Only active servers are tested: unknown or disabled ones cost no call.
        $sids = $ids ? array_map('intval', Capsule::table('tblservers')->where('disabled', 0)->whereIn('id', $ids)->orderBy('id')->pluck('id')->all()) : [];
        if (!$sids) {
            return ['ok' => false, 'message' => 'Tick at least one server.'];
        }
        $test = $test ?: function ($sid) { return ServerTelemetryService::testServer($sid); };
        $start = microtime(true);
        $live = [];
        $notes = [];
        foreach ($sids as $sid) {
            if (microtime(true) - $start > $budget) {
                $notes[$sid] = 'Not tested: this run ran out of time. Its last poll is shown; test it again on its own.';
                continue;
            }
            try {
                $t = $test($sid);
            } catch (\Throwable $e) {
                $t = ['ok' => false, 'message' => $e->getMessage()];
            }
            if (empty($t['ok'])) {
                $notes[$sid] = 'The test failed (' . ($t['message'] ?? 'no answer') . '). Its last poll is shown.';
            } elseif (empty($t['reachable'])) {
                $notes[$sid] = 'Not reachable in the test' . (!empty($t['error']) ? ' (' . $t['error'] . ')' : '') . '. Its last poll is shown.';
            } else {
                $live[$sid] = (array) ($t['checks'] ?? []);
            }
        }
        $out = self::compare($sids, '', $live, $templateId);
        if (!empty($out['ok'])) {
            foreach ($notes as $sid => $n) {
                if (isset($out['servers'][$sid])) {
                    $out['servers'][$sid]['notes'][] = $n;
                }
            }
            $out['tested'] = count($live);
        }

        return $out;
    }

    /** What a template does when this check fails (a value far over any limit picks its strongest rule); real: a rule exists. */
    private static function suggest(string $kind, string $name, array $rules): array
    {
        $res = self::resolve(['kind' => $kind, 'name' => $name, 'state' => 'problem', 'value' => 1000000], $rules);
        $rule = $res['rule'];

        return ['rule_action' => $res['action'] === 'none' ? 'warning' : $res['action'], 'threshold' => $rule ? $rule->threshold : null,
            'for_minutes' => $rule ? (int) $rule->for_minutes : 10, 'severity' => $rule ? (string) $rule->severity : 'Medium', 'real' => (bool) $res['rules']];
    }

    /** A posted row that says what the template already does: saving it would add nothing. */
    private static function unchanged(array $row, array $rules): bool
    {
        $sg = self::suggest((string) ($row['kind'] ?? ''), trim((string) ($row['name'] ?? '')), $rules);
        $action = (string) ($row['rule_action'] ?? '');
        if (!$sg['real'] || $action !== $sg['rule_action']) {
            return false;
        }
        if ($action === 'ignore') {
            return true;
        }

        return (string) ($row['severity'] ?? '') === $sg['severity'] && (int) ($row['for_minutes'] ?? -1) === $sg['for_minutes']
            && (in_array((string) ($row['kind'] ?? ''), self::STATE_KINDS, true) || abs((float) ($row['threshold'] ?? 0) - (float) $sg['threshold']) < 0.001);
    }

    /** @return array|string the custom check row, or what is wrong with the form */
    private static function customFromPost(array $post, int $id)
    {
        $type = (string) ($post['type'] ?? '');
        $label = trim((string) ($post['label'] ?? ''));
        $target = trim((string) ($post['target'] ?? ''));
        $action = (string) ($post['rule_action'] ?? '');
        $severity = (string) ($post['severity'] ?? 'High');
        if (!isset(self::CUSTOM_TYPES[$type]) || $label === '' || $target === '' || !in_array($action, self::ACTIONS, true) || !in_array($severity, self::SEVERITIES, true)) {
            return 'Give the check a type, a name, a target, an action and a severity.';
        }
        $port = (int) ($post['port'] ?? 0);
        if ($type === 'port' && ($port < 1 || $port > 65535)) {
            return 'Give a port from 1 to 65535.';
        }
        if ($type === 'http' && !preg_match('~^https?://~i', $target)) {
            return 'A web address starts with http:// or https:// (use {host} for each server, for example https://{host}/).';
        }
        if ($type !== 'http' && !preg_match('/^(\{host\}|[A-Za-z0-9.\-:\[\]]+)$/', $target)) {
            return 'The target is a hostname, an IP address or {host}.';
        }
        $existing = $id > 0 ? Capsule::table(self::CUSTOM)->where('id', $id)->first() : null;
        $tid = $existing ? (int) $existing->template_id : (int) ($post['template_id'] ?? 0);
        $sid = $existing ? (int) $existing->server_id : (int) ($post['server_id'] ?? 0);
        if (!$existing && $sid < 1 && !Capsule::table(self::TEMPLATES)->where('id', $tid)->exists()) {
            return 'Template not found.';
        }
        // The label names the check in rules and per-server choices, so it is unique where it applies.
        $dup = Capsule::table(self::CUSTOM)->where('label', $label)->where('id', '!=', $id);
        $sid > 0 ? $dup->where('server_id', $sid) : $dup->whereNull('server_id')->where('template_id', $tid);
        if ($dup->exists()) {
            return "There is already a custom check called \"{$label}\" here.";
        }

        return ['template_id' => $sid > 0 ? null : $tid, 'server_id' => $sid > 0 ? $sid : null, 'type' => $type, 'label' => mb_substr($label, 0, 100),
            'target' => mb_substr($target, 0, 255), 'port' => $port > 0 ? $port : null, 'expect' => mb_substr(trim((string) ($post['expect'] ?? '')), 0, 255) ?: null,
            'action' => $action, 'severity' => $severity, 'for_minutes' => max(0, min(1440, (int) ($post['for_minutes'] ?? 5))),
            'enabled' => !isset($post['enabled']) || !empty($post['enabled']) ? 1 : 0];
    }

    /** @return array|string the rule row, or what is wrong with the form */
    private static function ruleFromPost(array $post)
    {
        $kind = (string) ($post['kind'] ?? '');
        $match = trim((string) ($post['pattern'] ?? '')) ?: '*';
        $action = (string) ($post['rule_action'] ?? '');
        $severity = (string) ($post['severity'] ?? 'High');
        if (!in_array($kind, self::KINDS, true) || !in_array($action, self::ACTIONS, true) || !in_array($severity, self::SEVERITIES, true)) {
            return 'Pick what to check, the action and the severity.';
        }
        $tid = (int) ($post['template_id'] ?? 0);
        $sid = (int) ($post['server_id'] ?? 0);
        if ((int) ($post['id'] ?? 0) === 0 && !($tid > 0 && Capsule::table(self::TEMPLATES)->where('id', $tid)->exists()) && $sid < 1) {
            return 'Template not found.';
        }
        $valueKind = !in_array($kind, self::STATE_KINDS, true);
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
