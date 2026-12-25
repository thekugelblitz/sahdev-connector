<?php

namespace SahdevCloud\Lib;

use SahdevCloud\Lib\Cloud\CloudClient;
use WHMCS\Database\Capsule;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

/**
 * 6.9.0: Domain renewal watch.
 *
 * Finds domains whose register, renew or transfer invoice is Paid but which are still not right at the registrar after
 * a grace period: still Pending in WHMCS, a registrar error logged after the payment, a registrar expiry date that was
 * not extended, or the public registry (RDAP, WHOIS where the TLD has no RDAP server) showing the domain not
 * registered or expiring before the paid-for term. Usually the registrar account ran out of credit.
 *
 * Each finding is a soft entry: it only flags, nothing changes by itself. Staff mark it investigate, false positive or
 * resolved, and act (retry register/renew, sync from the registrar, open a ticket) by explicit clicks that run through
 * WHMCS localAPI as that admin. Entries and status changes mirror both ways with Sahdev Cloud
 * (contracts/v1/domain-watch.md): a push of changed rows plus a since=<cursor> pull, like StatusPageSync.
 */
final class DomainWatch
{
    const TABLE = 'tblsahdevcli_domain_watch';
    /** Registry answers per domain, and the RDAP/WHOIS server per TLD (domain = ".tld"). */
    const LOOKUPS = 'tblsahdevcli_domain_lookups';
    const STATUSES = ['investigate' => 'Investigate', 'false_positive' => 'False positive', 'resolved' => 'Resolved'];
    const REASONS = [
        'whmcs_pending' => 'Paid, but still pending in WHMCS',
        'registrar_error' => 'The registrar refused it after payment',
        'expiry_not_extended' => 'Expiry date not extended after the renewal',
        'rdap_not_registered' => 'Registry: not registered',
        'rdap_expiry_short' => 'Registry: expires before the paid term',
    ];
    /** WHMCS invoice item types; a renewal is type "Domain". */
    const KINDS = ['DomainRegister' => 'register', 'DomainTransfer' => 'transfer', 'Domain' => 'renew', 'DomainRenew' => 'renew'];
    const PENDING = ['Pending', 'Pending Registration', 'Pending Transfer'];
    const SKIP = ['Cancelled', 'Fraud', 'Transferred Away'];

    const STATE_KEY = 'domain_watch_state';
    const CURSOR_KEY = 'domain_watch_cursor';
    const ENABLED_KEY = 'domain_watch_enabled';
    const GRACE_KEY = 'domain_watch_grace_hours';
    const DIGEST_KEY = 'domain_watch_digest_hour';
    const DEFAULT_GRACE_HOURS = 24;
    const DEFAULT_DIGEST_HOUR = 9;
    /** A transfer takes days at the registry: never flag one sooner than this. */
    const TRANSFER_GRACE_HOURS = 168;
    /** Invoices paid this long ago or less are checked. */
    const LOOKBACK_DAYS = 45;
    /** Registrar and WHMCS dates differ by a few days; an expiry a month or more before the paid term is a miss. */
    const TOLERANCE_DAYS = 31;
    const SCAN_EVERY = 3600;
    const RECHECK_SECONDS = 43200;
    /** A registry that did not answer is asked again after this. */
    const RETRY_SECONDS = 3600;
    const LOOKUPS_PER_RUN = 20;
    const BOOTSTRAP_URL = 'https://data.iana.org/rdap/dns.json';
    const SERVER_TTL = 604800;
    const BACKOFF_SECONDS = 21600;
    const PULL_PAGES = 5;
    const PUSH_BATCH = 100;
    const ACTOR = 'Sahdev';
    const PORTAL = 'Sahdev portal';
    const HISTORY_MAX = 30;

    /** Tests answer here instead of the network: fn(string $url): array{0:int,1:string} for RDAP and the bootstrap. */
    public static $http = null;
    /** Tests: fn(string $host, string $query): string for WHOIS. */
    public static $whois = null;
    /** @var array<string,float> host => time of the last request, to space requests to one registry */
    private static $lastHit = [];
    /** @var array|null the IANA bootstrap, read once per run */
    private static $bootstrap = null;

    public static function ensureSchema(): void
    {
        try {
            $schema = Capsule::schema();
            if (!$schema->hasTable(self::TABLE)) {
                $schema->create(self::TABLE, function ($t) {
                    $t->engine = 'InnoDB';
                    $t->increments('id');
                    $t->integer('domain_id')->unsigned();
                    $t->string('domain', 255);
                    $t->integer('client_id')->unsigned()->default(0)->index();
                    $t->integer('invoice_id')->unsigned()->default(0);
                    $t->string('kind', 10)->default('renew');
                    $t->string('reason', 32);
                    $t->text('evidence')->nullable();
                    $t->string('status', 16)->default('investigate')->index();
                    $t->text('note')->nullable();
                    $t->text('history')->nullable();
                    $t->string('changed_by', 128)->nullable();
                    $t->dateTime('changed_at')->nullable();
                    $t->dateTime('first_seen_at')->nullable();
                    $t->dateTime('last_seen_at')->nullable();
                    $t->boolean('problem_now')->default(1);
                    // rev moves on every change worth mirroring; pushed_rev is the last one Sahdev Cloud accepted.
                    $t->integer('rev')->unsigned()->default(1);
                    $t->integer('pushed_rev')->unsigned()->default(0);
                    $t->timestamps();
                    $t->unique(['domain_id', 'reason']);
                });
            }
            if (!$schema->hasTable(self::LOOKUPS)) {
                $schema->create(self::LOOKUPS, function ($t) {
                    $t->engine = 'InnoDB';
                    $t->increments('id');
                    $t->string('domain', 255)->unique();
                    $t->string('source', 8)->default('');
                    $t->integer('code')->default(0);
                    $t->boolean('registered')->nullable();
                    $t->date('expires_at')->nullable();
                    $t->string('detail', 255)->nullable();
                    $t->dateTime('checked_at')->nullable();
                });
            }
        } catch (\Throwable $e) {
            ModuleLogger::warning('DomainWatch.schema', $e->getMessage(), null);
        }
    }

    // ── Settings (tbladdonmodules, module sahdevcloud) ─────────────────────────

    private static function setting(string $key): string
    {
        try {
            return (string) Capsule::table('tbladdonmodules')->where('module', 'sahdevcloud')->where('setting', $key)->value('value');
        } catch (\Throwable $e) {
            return '';
        }
    }

    private static function put(string $key, string $value): void
    {
        Capsule::table('tbladdonmodules')->updateOrInsert(['module' => 'sahdevcloud', 'setting' => $key], ['value' => $value]);
    }

    /** On by default: it only reads WHMCS and asks public registries. */
    public static function enabled(): bool
    {
        return self::setting(self::ENABLED_KEY) !== '0';
    }

    public static function graceHours(): int
    {
        $v = self::setting(self::GRACE_KEY);

        return $v === '' ? self::DEFAULT_GRACE_HOURS : max(1, min(720, (int) $v));
    }

    /** The hour (server time) of the daily phone summary; -1 = off. */
    public static function digestHour(): int
    {
        $v = self::setting(self::DIGEST_KEY);

        return $v === '' ? self::DEFAULT_DIGEST_HOUR : max(-1, min(23, (int) $v));
    }

    public static function saveSettings(bool $enabled, int $graceHours, int $digestHour): void
    {
        self::put(self::ENABLED_KEY, $enabled ? '1' : '0');
        self::put(self::GRACE_KEY, (string) max(1, min(720, $graceHours)));
        self::put(self::DIGEST_KEY, (string) max(-1, min(23, $digestHour)));
    }

    /** What the last runs learned: scanned_at, synced_at, error, retry_after, digest_on, digest_at. */
    public static function state(): array
    {
        $state = json_decode(self::setting(self::STATE_KEY), true);

        return is_array($state) ? $state : [];
    }

    private static function saveState(array $changes): void
    {
        self::put(self::STATE_KEY, (string) json_encode($changes + self::state()));
    }

    // ── The cron step ───────────────────────────────────────────────────────────

    /** Every cron run: an hourly scan, the daily phone summary, and the mirror with Sahdev Cloud. */
    public static function cron(?CloudClient $client = null, ?int $now = null): array
    {
        $now = $now ?: time();
        self::ensureSchema();
        $out = [];
        if (self::enabled() && $now - (int) (self::state()['scanned_at'] ?? 0) >= self::SCAN_EVERY) {
            $out['scan'] = self::scan($now);
        }
        try {
            $out['digest'] = self::digest($now);
        } catch (\Throwable $e) {
            ModuleLogger::warning('DomainWatch.digest', $e->getMessage(), null);
        }
        $out['sync'] = self::sync($client);

        return $out;
    }

    /**
     * Check every domain with a register, renew or transfer invoice paid in the last LOOKBACK_DAYS, once its grace
     * period is over, and record what is not right.
     * @return array{candidates:int,found:int,lookups:int}
     */
    public static function scan(?int $now = null): array
    {
        $now = $now ?: time();
        $done = ['candidates' => 0, 'found' => 0, 'lookups' => 0];
        $grace = self::graceHours() * 3600;
        $rows = Capsule::table('tblinvoiceitems as ii')
            ->join('tblinvoices as i', 'i.id', '=', 'ii.invoiceid')
            ->join('tbldomains as d', 'd.id', '=', 'ii.relid')
            ->whereIn('ii.type', array_keys(self::KINDS))
            ->where('i.status', 'Paid')
            ->where('i.datepaid', '>=', date('Y-m-d H:i:s', $now - self::LOOKBACK_DAYS * 86400))
            ->where('i.datepaid', '<=', date('Y-m-d H:i:s', $now - $grace))
            ->whereNotIn('d.status', self::SKIP)
            ->orderBy('i.datepaid', 'desc')
            ->get(['ii.type', 'i.id as invoice_id', 'i.datepaid', 'd.id', 'd.userid', 'd.domain', 'd.status', 'd.expirydate', 'd.nextduedate', 'd.registrar']);
        $latest = [];
        foreach ($rows as $r) {
            if (!isset($latest[(int) $r->id])) {
                $latest[(int) $r->id] = $r; // the newest paid invoice per domain
            }
        }
        $done['candidates'] = count($latest);
        $errors = self::registrarErrors(array_values($latest));
        $budget = self::LOOKUPS_PER_RUN;
        foreach ($latest as $id => $d) {
            $kind = self::KINDS[(string) $d->type];
            $paidAt = (int) strtotime((string) $d->datepaid);
            if ($kind === 'transfer' && $now - $paidAt < max($grace, self::TRANSFER_GRACE_HOURS * 3600)) {
                continue;
            }
            $termEnd = self::ymd($d->nextduedate) ? (int) strtotime(self::ymd($d->nextduedate)) : 0;
            $short = function ($date) use ($termEnd) {
                return $termEnd > 0 && $date && strtotime($date) < $termEnd - self::TOLERANCE_DAYS * 86400;
            };
            $evidence = ['whmcs_status' => (string) $d->status, 'whmcs_expiry' => self::ymd($d->expirydate), 'next_due' => self::ymd($d->nextduedate),
                'paid_at' => date('Y-m-d', $paidAt), 'registrar' => (string) $d->registrar];
            $hits = [];
            $checked = ['whmcs_pending', 'registrar_error', 'expiry_not_extended'];
            if (in_array((string) $d->status, self::PENDING, true)) {
                $hits['whmcs_pending'] = [];
            }
            if (isset($errors[$id])) {
                $hits['registrar_error'] = ['registrar_message' => $errors[$id]];
            }
            if ($kind === 'renew' && $short(self::ymd($d->expirydate))) {
                $hits['expiry_not_extended'] = [];
            }
            $seenAt = $now;
            $before = $budget;
            $look = self::lookup((string) $d->domain, $now, $budget);
            $done['lookups'] += $before - $budget;
            if ($look !== null) {
                $checked[] = 'rdap_not_registered';
                $checked[] = 'rdap_expiry_short';
                $evidence += ['registry' => $look['source'], 'registry_code' => (int) $look['code'], 'registry_expiry' => $look['expires_at']];
                if ($look['registered'] === false) {
                    $hits['rdap_not_registered'] = [];
                } elseif ($short($look['expires_at'])) {
                    $hits['rdap_expiry_short'] = [];
                }
                $seenAt = (int) strtotime((string) $look['checked_at']);
            }
            $base = ['domain_id' => (int) $id, 'domain' => mb_substr((string) $d->domain, 0, 255), 'client_id' => (int) $d->userid,
                'invoice_id' => (int) $d->invoice_id, 'kind' => $kind];
            foreach ($hits as $reason => $extra) {
                self::record($base + ['reason' => $reason], $evidence + $extra, strpos($reason, 'rdap_') === 0 ? $seenAt : $now, $now);
                $done['found']++;
            }
            self::notSeen((int) $id, array_values(array_diff($checked, array_keys($hits))), $now);
        }
        self::saveState(['scanned_at' => $now]);

        return $done;
    }

    /**
     * The registrar's own error, from the WHMCS activity log: the newest line about the domain since its payment,
     * when that line is a failure (a later success line wins).
     * @return array<int,string> domain id => the log line
     */
    private static function registrarErrors(array $domains): array
    {
        if (!$domains) {
            return [];
        }
        $since = min(array_map(function ($d) { return (int) strtotime((string) $d->datepaid); }, $domains));
        try {
            $lines = Capsule::table('tblactivitylog')->where('date', '>=', date('Y-m-d H:i:s', $since))->where('description', 'like', '%domain%')
                ->where(function ($q) {
                    foreach (['%fail%', '%error%', '%success%', '%renewed%', '%registered%', '%transferred%'] as $word) {
                        $q->orWhere('description', 'like', $word);
                    }
                })->orderBy('id', 'desc')->limit(5000)->get(['date', 'description'])->reverse()->values()->all();
        } catch (\Throwable $e) {
            return [];
        }
        $out = [];
        foreach ($domains as $d) {
            $name = strtolower((string) $d->domain);
            $pattern = '/(?<![a-z0-9.-])' . preg_quote($name, '/') . '(?![a-z0-9-]|\.[a-z0-9])/i';
            $paid = (int) strtotime((string) $d->datepaid);
            $last = null;
            foreach ($lines as $l) {
                if (stripos((string) $l->description, $name) !== false && strtotime((string) $l->date) >= $paid && preg_match($pattern, (string) $l->description)) {
                    $last = $l;
                }
            }
            if ($last && preg_match('/fail|error/i', (string) $last->description)) {
                $out[(int) $d->id] = mb_substr(trim(strip_tags((string) $last->description)), 0, 300);
            }
        }

        return $out;
    }

    private static function record(array $base, array $evidence, int $seenAt, int $now): void
    {
        $at = date('Y-m-d H:i:s', $now);
        $json = (string) json_encode($evidence);
        $row = Capsule::table(self::TABLE)->where('domain_id', $base['domain_id'])->where('reason', $base['reason'])->first();
        if (!$row) {
            Capsule::table(self::TABLE)->insert($base + ['evidence' => $json, 'status' => 'investigate',
                'history' => json_encode([self::event($at, self::ACTOR, 'Found: ' . self::REASONS[$base['reason']])]),
                'first_seen_at' => $at, 'last_seen_at' => $at, 'problem_now' => 1, 'rev' => 1, 'pushed_rev' => 0, 'created_at' => $at, 'updated_at' => $at]);

            return;
        }
        $set = ['domain' => $base['domain'], 'client_id' => $base['client_id'], 'invoice_id' => $base['invoice_id'], 'kind' => $base['kind'], 'evidence' => $json,
            'last_seen_at' => $at, 'problem_now' => 1, 'updated_at' => $at];
        $bump = $json !== (string) $row->evidence || empty($row->problem_now) || (int) $row->client_id !== (int) $base['client_id'];
        // Reopen only on a check made after staff marked it resolved (resolving drops the cached registry answer).
        if ($row->status === 'resolved' && $seenAt > (int) strtotime((string) $row->changed_at)) {
            $set += ['status' => 'investigate', 'changed_by' => self::ACTOR, 'changed_at' => $at,
                'history' => self::pushEvent((string) $row->history, self::event($at, self::ACTOR, 'Came back after it was marked resolved'))];
            $bump = true;
        }
        if ($bump) {
            $set['rev'] = (int) $row->rev + 1;
        }
        Capsule::table(self::TABLE)->where('id', $row->id)->update($set);
    }

    /** The check for these reasons ran and found nothing: the problem is not seen now (the entry stays for staff). */
    private static function notSeen(int $domainId, array $reasons, int $now): void
    {
        if (!$reasons) {
            return;
        }
        foreach (Capsule::table(self::TABLE)->where('domain_id', $domainId)->whereIn('reason', $reasons)->where('problem_now', 1)->get(['id', 'rev']) as $r) {
            Capsule::table(self::TABLE)->where('id', $r->id)->update(['problem_now' => 0, 'rev' => (int) $r->rev + 1, 'updated_at' => date('Y-m-d H:i:s', $now)]);
        }
    }

    // ── Public registry: RDAP, WHOIS where a TLD has no RDAP ────────────────────

    /**
     * The registry's answer for the domain, cached; null when unknown (no lookups left this run, or no answer).
     * @return array{source:string,code:int,registered:bool,expires_at:?string,checked_at:string}|null
     */
    public static function lookup(string $domain, int $now, int &$budget, bool $fresh = false): ?array
    {
        $name = self::ascii($domain);
        if ($name === '' || strpos($name, '.') === false) {
            return null;
        }
        $row = Capsule::table(self::LOOKUPS)->where('domain', $name)->first();
        if ($row && !$fresh) {
            $unknown = $row->registered === null;
            if ($now - (int) strtotime((string) $row->checked_at) < ($unknown ? self::RETRY_SECONDS : self::RECHECK_SECONDS)) {
                return $unknown ? null : self::answer($row);
            }
        }
        if ($budget <= 0) {
            return null;
        }
        $budget--;
        $res = self::query($name, $now, $budget);
        $values = ['source' => $res['source'], 'code' => $res['code'], 'registered' => $res['registered'] === null ? null : ($res['registered'] ? 1 : 0),
            'expires_at' => $res['expires_at'], 'detail' => mb_substr($res['detail'], 0, 255), 'checked_at' => date('Y-m-d H:i:s', $now)];
        Capsule::table(self::LOOKUPS)->updateOrInsert(['domain' => $name], $values);

        return $res['registered'] === null ? null : self::answer((object) $values);
    }

    private static function answer($row): array
    {
        return ['source' => (string) $row->source, 'code' => (int) $row->code, 'registered' => (bool) $row->registered,
            'expires_at' => $row->expires_at ? substr((string) $row->expires_at, 0, 10) : null, 'checked_at' => (string) $row->checked_at];
    }

    /** @return array{source:string,code:int,registered:?bool,expires_at:?string,detail:string} */
    private static function query(string $name, int $now, int &$budget): array
    {
        $tld = substr((string) strrchr($name, '.'), 1);
        $server = self::server($tld, $now, $budget);
        if (strpos($server, 'http') === 0) {
            list($code, $body) = self::get(rtrim($server, '/') . '/domain/' . rawurlencode($name));
            if ($code === 404) {
                return ['source' => 'rdap', 'code' => 404, 'registered' => false, 'expires_at' => null, 'detail' => 'Not found at the registry'];
            }
            $json = $code === 200 ? json_decode($body, true) : null;
            if (is_array($json)) {
                $exp = null;
                foreach ((array) ($json['events'] ?? []) as $ev) {
                    if (is_array($ev) && ($ev['eventAction'] ?? '') === 'expiration') {
                        $exp = self::ymd($ev['eventDate'] ?? '');
                    }
                }

                return ['source' => 'rdap', 'code' => 200, 'registered' => true, 'expires_at' => $exp, 'detail' => ''];
            }

            return ['source' => 'rdap', 'code' => $code, 'registered' => null, 'expires_at' => null, 'detail' => 'The registry answered HTTP ' . $code];
        }
        if (strpos($server, 'whois:') === 0) {
            $text = self::whoisQuery(substr($server, 6), $name);
            if (trim($text) === '') {
                return ['source' => 'whois', 'code' => 0, 'registered' => null, 'expires_at' => null, 'detail' => 'The WHOIS server did not answer'];
            }
            if (preg_match('/no match|not found|no entries found|no data found|no object found|status:\s*(free|available)|is available|domain not registered/i', $text)) {
                return ['source' => 'whois', 'code' => 404, 'registered' => false, 'expires_at' => null, 'detail' => 'Not found at the registry'];
            }
            $exp = null;
            // Same line only ([ \t], not \s), and the first line that holds a real date wins.
            if (preg_match_all('/(?:registry expiry date|registrar registration expiration date|expiration date|expiry date|expires on|expire date|paid-till|renewal date)[ \t]*:[ \t]*([^\r\n]*)/i', $text, $m)) {
                foreach ($m[1] as $line) {
                    if (($exp = self::ymd(trim($line))) !== null && $exp !== '') {
                        break;
                    }
                    $exp = null;
                }
            }

            return ['source' => 'whois', 'code' => 200, 'registered' => true, 'expires_at' => $exp, 'detail' => ''];
        }

        return ['source' => 'none', 'code' => 0, 'registered' => null, 'expires_at' => null, 'detail' => "No RDAP or WHOIS server is known for .{$tld}"];
    }

    /** The TLD's RDAP base URL, "whois:<host>", or "" (none), from the IANA bootstrap; kept a week. */
    private static function server(string $tld, int $now, int &$budget): string
    {
        $key = '.' . $tld;
        $row = Capsule::table(self::LOOKUPS)->where('domain', $key)->first();
        if ($row && $now - (int) strtotime((string) $row->checked_at) < self::SERVER_TTL) {
            return (string) $row->detail;
        }
        if (self::$bootstrap === null) {
            list($code, $body) = self::get(self::BOOTSTRAP_URL);
            $json = $code === 200 ? json_decode($body, true) : null;
            self::$bootstrap = is_array($json) ? (array) ($json['services'] ?? []) : [];
        }
        if (!self::$bootstrap) {
            return $row ? (string) $row->detail : ''; // IANA unreachable: keep the old answer
        }
        $server = '';
        foreach (self::$bootstrap as $service) {
            if (is_array($service) && in_array($tld, array_map('strtolower', (array) ($service[0] ?? [])), true)) {
                foreach ((array) ($service[1] ?? []) as $url) {
                    if (is_string($url) && strpos($url, 'https://') === 0) {
                        $server = $url;
                        break 2;
                    }
                }
            }
        }
        if ($server === '') {
            // No RDAP for this TLD: IANA's WHOIS names the registry's WHOIS server.
            $answer = '';
            if ($budget > 0) {
                $budget--;
                $answer = trim((string) self::whoisQuery('whois.iana.org', $tld));
                if (preg_match('/^whois:\s*(\S+)/mi', $answer, $m)) {
                    $server = 'whois:' . strtolower($m[1]);
                }
            }
            if ($answer === '') {
                return $row ? (string) $row->detail : ''; // not asked (budget used up) or no answer: "no server" is not kept for a week
            }
        }
        Capsule::table(self::LOOKUPS)->updateOrInsert(['domain' => $key], ['source' => 'server', 'detail' => $server, 'checked_at' => date('Y-m-d H:i:s', $now)]);

        return $server;
    }

    private static function get(string $url): array
    {
        if (self::$http) {
            $r = call_user_func(self::$http, $url);

            return [(int) ($r[0] ?? 0), (string) ($r[1] ?? '')];
        }
        if (!function_exists('curl_init')) {
            return [0, ''];
        }
        self::space((string) parse_url($url, PHP_URL_HOST));
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 3, CURLOPT_TIMEOUT => 10,
            CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP, CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
            CURLOPT_HTTPHEADER => ['Accept: application/rdap+json, application/json'], CURLOPT_USERAGENT => 'Sahdev-DomainWatch/1.0']);
        $body = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        return $body === false ? [0, ''] : [$code, (string) $body];
    }

    private static function whoisQuery(string $host, string $query): string
    {
        if (self::$whois) {
            return (string) call_user_func(self::$whois, $host, $query);
        }
        if (!preg_match('/^[a-z0-9.-]{1,253}$/i', $host)) {
            return '';
        }
        self::space($host);
        $fp = @fsockopen($host, 43, $errno, $errstr, 8);
        if (!$fp) {
            return '';
        }
        stream_set_timeout($fp, 8);
        fwrite($fp, $query . "\r\n");
        $out = '';
        while (!feof($fp) && strlen($out) < 65536) {
            $chunk = fread($fp, 8192);
            if ($chunk === false || ($chunk === '' && !empty(stream_get_meta_data($fp)['timed_out']))) {
                break;
            }
            $out .= $chunk;
        }
        fclose($fp);

        return $out;
    }

    /** At most one request a second to one registry host. */
    private static function space(string $host): void
    {
        $wait = (self::$lastHit[$host] ?? 0.0) + 1.0 - microtime(true);
        if ($wait > 0) {
            usleep((int) ($wait * 1000000));
        }
        self::$lastHit[$host] = microtime(true);
    }

    private static function ascii(string $domain): string
    {
        $d = strtolower(trim($domain, " .\t\n\r"));
        if ($d !== '' && preg_match('/[^\x20-\x7e]/', $d) && function_exists('idn_to_ascii')) {
            $a = defined('INTL_IDNA_VARIANT_UTS46') ? @idn_to_ascii($d, 0, INTL_IDNA_VARIANT_UTS46) : @idn_to_ascii($d);
            $d = is_string($a) ? $a : $d;
        }

        return preg_match('/^[a-z0-9.-]{1,253}$/', $d) ? $d : '';
    }

    /** "2027-03-01" from a WHMCS or ISO date; null for empty and WHMCS's 0000-00-00. */
    private static function ymd($value): ?string
    {
        $v = trim((string) $value);
        if ($v === '' || strpos($v, '0000-00-00') === 0) {
            return null;
        }
        // strtotime reads 01/12/2027 as month/day; registries that write slashes (WHOIS-only ccTLDs) mean day/month.
        if (preg_match('~^(\d{1,2})/(\d{1,2})/(\d{4})\b~', $v, $m)) {
            return checkdate((int) $m[2], (int) $m[1], (int) $m[3]) ? sprintf('%04d-%02d-%02d', $m[3], $m[2], $m[1]) : null;
        }
        $t = strtotime($v);

        return $t ? date('Y-m-d', $t) : null;
    }

    // ── Staff decisions and actions ─────────────────────────────────────────────

    public static function find(int $id)
    {
        return Capsule::table(self::TABLE)->where('id', $id)->first();
    }

    /** @return array{ok:bool,message:string} */
    public static function setStatus(int $id, string $status, string $actor, string $note = ''): array
    {
        $row = self::find($id);
        if (!$row) {
            return ['ok' => false, 'message' => 'This entry no longer exists.'];
        }
        if (!isset(self::STATUSES[$status])) {
            return ['ok' => false, 'message' => 'Choose Investigate, False positive or Resolved.'];
        }
        $note = trim(mb_substr(str_replace("\r\n", "\n", $note), 0, 2000));
        if ($row->status === $status && $note === '') {
            return ['ok' => true, 'message' => 'It was already ' . self::STATUSES[$status] . '.'];
        }
        $set = ['status' => $status] + ($note !== '' ? ['note' => $note] : []);
        self::change($row, $set, $actor, 'Marked ' . self::STATUSES[$status] . ($note !== '' ? ': ' . $note : ''), true);
        if ($status === 'resolved') {
            self::forget((string) $row->domain);
        }

        return ['ok' => true, 'message' => "{$row->domain}: marked " . self::STATUSES[$status] . '.'];
    }

    /** @return array{ok:bool,message:string} */
    public static function addNote(int $id, string $note, string $actor): array
    {
        $row = self::find($id);
        $note = trim(mb_substr(str_replace("\r\n", "\n", $note), 0, 2000));
        if (!$row || $note === '') {
            return ['ok' => false, 'message' => $row ? 'Write a note first.' : 'This entry no longer exists.'];
        }
        self::change($row, ['note' => $note], $actor, 'Note: ' . $note, true);

        return ['ok' => true, 'message' => 'Note saved.'];
    }

    /** One change by staff (mirror = true) or from the Sahdev portal (already in Cloud: nothing to send back). */
    private static function change($row, array $set, string $actor, string $what, bool $mirror, ?string $at = null): void
    {
        $at = $at ?: date('Y-m-d H:i:s');
        $rev = (int) $row->rev + 1;
        $set += ['changed_by' => mb_substr($actor, 0, 128), 'changed_at' => $at, 'rev' => $rev, 'updated_at' => date('Y-m-d H:i:s'),
            'history' => self::pushEvent((string) $row->history, self::event($at, $actor, $what))];
        if (!$mirror && (int) $row->pushed_rev >= (int) $row->rev) {
            // Already in Cloud, unless an earlier change here was not pushed yet: then this rev still goes.
            $set['pushed_rev'] = $rev;
        }
        Capsule::table(self::TABLE)->where('id', $row->id)->update($set);
    }

    /** Drop the cached registry answer, so the next scan asks again. */
    private static function forget(string $domain): void
    {
        Capsule::table(self::LOOKUPS)->where('domain', self::ascii($domain))->delete();
    }

    /**
     * One staff action, as WHMCS admin $adminId. Ops: status (status, note), note (note), register, renew, sync,
     * ticket (deptid, subject, message). Registrar ops need "Perform Registrar Operations" and Sahdev Operations;
     * a ticket needs "Open New Ticket". Nothing here runs by itself.
     * @return array{ok:bool,message:string}
     */
    public static function act(int $adminId, int $id, string $op, array $in): array
    {
        $row = self::find($id);
        if (!$row) {
            return ['ok' => false, 'message' => 'This entry no longer exists.'];
        }
        $actor = self::adminName($adminId);
        if ($op === 'status') {
            return self::setStatus($id, (string) ($in['status'] ?? ''), $actor, (string) ($in['note'] ?? ''));
        }
        if ($op === 'note') {
            return self::addNote($id, (string) ($in['note'] ?? ''), $actor);
        }
        if (in_array($op, ['register', 'renew', 'sync'], true)) {
            if (!self::can($adminId, 'Perform Registrar Operations') || !PermissionService::hasPermission($adminId, PermissionService::PERM_OPS_EXECUTE)) {
                return ['ok' => false, 'message' => 'Your admin role does not allow registrar commands (WHMCS "Perform Registrar Operations" and Sahdev Operations).'];
            }
            $d = Capsule::table('tbldomains')->where('id', $row->domain_id)->first(['id', 'domain', 'registrar', 'userid']);
            if (!$d) {
                return ['ok' => false, 'message' => 'The domain no longer exists in WHMCS.'];
            }
            if ((string) $d->registrar === '') {
                return ['ok' => false, 'message' => 'This domain has no registrar module set in WHMCS.'];
            }
            if ($op === 'sync') {
                $res = self::registrarSync($d, $adminId);
            } else {
                $api = MobileAccess::runAs($op === 'register' ? 'DomainRegister' : 'DomainRenew', ['domainid' => (int) $d->id], $adminId);
                $res = ($api['result'] ?? '') === 'success'
                    ? ['ok' => true, 'message' => 'WHMCS sent the ' . ($op === 'register' ? 'registration' : 'renewal') . " of {$d->domain} to the registrar. The next check confirms it."]
                    : ['ok' => false, 'message' => 'The registrar did not accept it: ' . MobileAccess::apiMessage($api)];
            }
            self::change($row, [], $actor, ucfirst($op === 'sync' ? 'synced from the registrar' : "retried {$op}") . ': ' . $res['message'], true);
            if ($res['ok']) {
                self::forget((string) $row->domain);
            }

            return $res;
        }
        if ($op === 'ticket') {
            if (!self::can($adminId, 'Open New Ticket')) {
                return ['ok' => false, 'message' => 'Your admin role does not allow opening tickets (WHMCS "Open New Ticket").'];
            }
            $subject = trim(mb_substr((string) ($in['subject'] ?? ''), 0, 200));
            $message = trim(mb_substr(str_replace("\r\n", "\n", (string) ($in['message'] ?? '')), 0, 10000));
            $dept = (int) ($in['deptid'] ?? 0);
            if ($subject === '' || $message === '' || !Capsule::table('tblticketdepartments')->where('id', $dept)->exists()) {
                return ['ok' => false, 'message' => 'Choose a department and write a subject and a message.'];
            }
            $api = MobileAccess::runAs('OpenTicket', ['clientid' => (int) $row->client_id, 'deptid' => $dept, 'subject' => $subject, 'message' => $message,
                'priority' => 'Medium', 'domainid' => (int) $row->domain_id, 'admin' => true, 'markdown' => true], $adminId);
            if (($api['result'] ?? '') !== 'success') {
                return ['ok' => false, 'message' => 'WHMCS did not open the ticket: ' . MobileAccess::apiMessage($api)];
            }
            $tid = (string) ($api['tid'] ?? $api['id'] ?? '');
            self::change($row, [], $actor, "Opened ticket #{$tid} to the client", true);

            return ['ok' => true, 'message' => "Ticket #{$tid} opened.", 'ticket_id' => (int) ($api['id'] ?? 0)];
        }

        return ['ok' => false, 'message' => 'Choose status, note, register, renew, sync or ticket.'];
    }

    /**
     * Ask the registrar module for the domain's state (its Sync function, as WHMCS's domain sync does) and save the
     * expiry date and status it reports through UpdateClientDomain.
     */
    private static function registrarSync($d, int $adminId): array
    {
        if (!class_exists('\WHMCS\Module\Registrar')) {
            return ['ok' => false, 'message' => 'This WHMCS cannot sync one domain from here. Use the domain page in WHMCS.'];
        }
        try {
            $reg = new \WHMCS\Module\Registrar();
            if (!$reg->load((string) $d->registrar)) {
                return ['ok' => false, 'message' => "The {$d->registrar} registrar module is not installed."];
            }
            if (method_exists($reg, 'functionExists') && !$reg->functionExists('Sync')) {
                return ['ok' => false, 'message' => "The {$d->registrar} registrar module cannot sync domains."];
            }
            if (method_exists($reg, 'setDomainID')) {
                $reg->setDomainID((int) $d->id);
            }
            $parts = explode('.', (string) $d->domain, 2);
            $params = ['domainid' => (int) $d->id, 'domain' => (string) $d->domain, 'sld' => $parts[0], 'tld' => $parts[1] ?? '', 'registrar' => (string) $d->registrar];
            if (method_exists($reg, 'getSettings')) {
                $params += (array) $reg->getSettings();
            }
            $res = $reg->call('Sync', $params);
        } catch (\Throwable $e) {
            return ['ok' => false, 'message' => 'The registrar module failed: ' . mb_substr($e->getMessage(), 0, 200)];
        }
        if (!is_array($res)) {
            return ['ok' => false, 'message' => 'The registrar module gave no answer.'];
        }
        if (!empty($res['error'])) {
            return ['ok' => false, 'message' => 'The registrar said: ' . mb_substr(strip_tags((string) $res['error']), 0, 300)];
        }
        $update = ['domainid' => (int) $d->id];
        if (self::ymd($res['expirydate'] ?? '')) {
            $update['expirydate'] = self::ymd($res['expirydate']);
        }
        if (!empty($res['active'])) {
            $update['status'] = 'Active';
        } elseif (!empty($res['expired'])) {
            $update['status'] = 'Expired';
        } elseif (!empty($res['transferredAway'])) {
            $update['status'] = 'Transferred Away';
        }
        if (count($update) > 1) {
            $api = MobileAccess::runAs('UpdateClientDomain', $update, $adminId);
            if (($api['result'] ?? '') !== 'success') {
                return ['ok' => false, 'message' => 'WHMCS did not save what the registrar said: ' . MobileAccess::apiMessage($api)];
            }
        }

        return ['ok' => true, 'message' => 'The registrar says: ' . (isset($update['status']) ? $update['status'] : 'no status') . ', expires ' . ($update['expirydate'] ?? 'unknown') . '.'];
    }

    private static function can(int $adminId, string $permission): bool
    {
        $have = MobileAccess::whmcsPermissions($adminId);

        return $have !== null && isset($have[$permission]);
    }

    private static function adminName(int $adminId): string
    {
        $a = Capsule::table('tbladmins')->where('id', $adminId)->first(['firstname', 'lastname', 'username']);
        $name = $a ? trim($a->firstname . ' ' . $a->lastname) : '';

        return $name !== '' ? $name : ($a ? (string) $a->username : 'Admin #' . $adminId);
    }

    private static function event(string $at, string $by, string $what): array
    {
        return ['at' => $at, 'by' => $by, 'what' => mb_substr($what, 0, 500)];
    }

    private static function pushEvent(string $history, array $event): string
    {
        $list = json_decode($history, true);
        $list = is_array($list) ? $list : [];
        $list[] = $event;

        return (string) json_encode(array_slice($list, -self::HISTORY_MAX));
    }

    // ── Lists for the admin page and the staff app ──────────────────────────────

    /** @return array<string,int> entries per status */
    public static function counts(): array
    {
        $out = array_fill_keys(array_keys(self::STATUSES), 0);
        try {
            foreach (Capsule::table(self::TABLE)->selectRaw('status, count(*) as n')->groupBy('status')->get() as $r) {
                $out[(string) $r->status] = (int) $r->n;
            }
        } catch (\Throwable $e) {
        }

        return $out;
    }

    /** Entries for a status (investigate by default, or all), reason and domain search, problems seen now first. */
    public static function entries(array $filter, int $limit = 200): array
    {
        $q = Capsule::table(self::TABLE . ' as w')->leftJoin('tblclients as c', 'c.id', '=', 'w.client_id')
            ->select('w.*', 'c.firstname', 'c.lastname', 'c.companyname');
        $status = (string) ($filter['status'] ?? 'investigate');
        if ($status !== 'all') {
            $q->where('w.status', isset(self::STATUSES[$status]) ? $status : 'investigate');
        }
        if (isset(self::REASONS[(string) ($filter['reason'] ?? '')])) {
            $q->where('w.reason', (string) $filter['reason']);
        }
        $search = trim((string) ($filter['search'] ?? ''));
        if ($search !== '') {
            $q->where('w.domain', 'like', '%' . addcslashes(mb_substr($search, 0, 100), '%_\\') . '%');
        }
        $rows = $q->orderBy('w.problem_now', 'desc')->orderBy('w.last_seen_at', 'desc')->orderBy('w.id', 'desc')->limit(max(1, min(500, $limit)))->get()->all();

        return array_map([self::class, 'view'], $rows);
    }

    public static function view($r): array
    {
        $client = trim((string) ($r->firstname ?? '') . ' ' . (string) ($r->lastname ?? ''));
        if (!empty($r->companyname)) {
            $client .= ($client !== '' ? ' · ' : '') . $r->companyname;
        }
        $history = json_decode((string) $r->history, true);

        return ['id' => (int) $r->id, 'key' => self::key($r), 'domain' => (string) $r->domain, 'domain_id' => (int) $r->domain_id,
            'client_id' => (int) $r->client_id, 'client_name' => $client !== '' ? $client : 'Client #' . (int) $r->client_id,
            'invoice_id' => (int) $r->invoice_id, 'kind' => (string) $r->kind, 'reason' => (string) $r->reason,
            'reason_label' => self::REASONS[(string) $r->reason] ?? (string) $r->reason, 'evidence' => (array) json_decode((string) $r->evidence, true),
            'status' => (string) $r->status, 'status_label' => self::STATUSES[(string) $r->status] ?? (string) $r->status,
            'note' => (string) ($r->note ?? ''), 'changed_by' => (string) ($r->changed_by ?? ''), 'changed_at' => (string) ($r->changed_at ?? ''),
            'first_seen_at' => (string) $r->first_seen_at, 'last_seen_at' => (string) $r->last_seen_at, 'problem_now' => !empty($r->problem_now),
            'history' => array_reverse(array_slice(is_array($history) ? $history : [], -10))];
    }

    /** One entry as view() shows it, or null. */
    public static function entry(int $id): ?array
    {
        $r = Capsule::table(self::TABLE . ' as w')->leftJoin('tblclients as c', 'c.id', '=', 'w.client_id')
            ->select('w.*', 'c.firstname', 'c.lastname', 'c.companyname')->where('w.id', $id)->first();

        return $r ? self::view($r) : null;
    }

    /**
     * The staff app's two actions. MobileAccess already checked the token, POST, "List Domains" and Incident access.
     * mobile_domain_watch: status (investigate|false_positive|resolved|all), reason, search.
     * mobile_domain_watch_action: entry_id, op and the op's fields (see act()); answers with the updated entry.
     */
    public static function mobile(string $action, int $adminId, array $in): array
    {
        self::ensureSchema();
        if ($action === 'mobile_domain_watch_action') {
            $id = (int) ($in['entry_id'] ?? 0);
            $res = self::act($adminId, $id, (string) ($in['op'] ?? ''), $in);
            $entry = self::entry($id);

            return ['status' => $res['ok'] ? 'success' : 'error', 'message' => $res['message']] + ($entry ? ['entry' => $entry] : []);
        }
        $perm = MobileAccess::whmcsPermissions($adminId) ?? [];
        $canTicket = isset($perm['Open New Ticket']);
        $entries = self::entries(['status' => (string) ($in['status'] ?? 'investigate'), 'reason' => (string) ($in['reason'] ?? ''), 'search' => (string) ($in['search'] ?? '')], 100);
        foreach ($entries as &$e) {
            $e['ticket_draft'] = self::ticketDraft($e);
        }
        unset($e);
        $state = self::state();

        return ['status' => 'success', 'entries' => $entries, 'counts' => self::counts(), 'statuses' => self::STATUSES, 'reasons' => self::REASONS,
            'can_registrar' => isset($perm['Perform Registrar Operations']) && PermissionService::hasPermission($adminId, PermissionService::PERM_OPS_EXECUTE),
            'can_ticket' => $canTicket, 'departments' => $canTicket ? self::departments() : [], 'enabled' => self::enabled(),
            'scanned_at' => empty($state['scanned_at']) ? null : date('c', (int) $state['scanned_at'])];
    }

    /** Ticket departments, for "Open a ticket to the client". */
    public static function departments(): array
    {
        try {
            return array_map(function ($d) { return ['id' => (int) $d->id, 'name' => (string) $d->name]; },
                Capsule::table('tblticketdepartments')->orderBy('order')->orderBy('name')->get(['id', 'name'])->all());
        } catch (\Throwable $e) {
            return [];
        }
    }

    /** The text staff start from when they open a ticket to the client. */
    public static function ticketDraft(array $entry): array
    {
        return ['subject' => "Your domain {$entry['domain']}",
            'message' => "Hello,\n\nThank you for your payment for {$entry['domain']}. We are completing the " . ($entry['kind'] === 'register' ? 'registration' : ($entry['kind'] === 'transfer' ? 'transfer' : 'renewal'))
                . " with the registry and will update you here as soon as it is done. You do not need to do anything.\n"];
    }

    // ── Daily phone summary ─────────────────────────────────────────────────────

    /**
     * Once a day, at the first run from the set hour: "N domains need a look (M new)" to staff with Incident access
     * who are not away in the app. Nothing when no entry is open, or when phone alerts are off.
     * @return array{sent:int,open?:int,new?:int}|array{skipped:string}
     */
    public static function digest(?int $now = null): array
    {
        $now = $now ?: time();
        $hour = self::digestHour();
        $state = self::state();
        if ($hour < 0 || (int) date('G', $now) < $hour || ($state['digest_on'] ?? '') === date('Y-m-d', $now)) {
            return ['skipped' => 'not_now'];
        }
        $open = (int) Capsule::table(self::TABLE)->where('status', 'investigate')->count();
        $since = (int) ($state['digest_at'] ?? ($now - 86400));
        $new = (int) Capsule::table(self::TABLE)->where('status', 'investigate')->where('first_seen_at', '>=', date('Y-m-d H:i:s', $since))->count();
        self::saveState(['digest_on' => date('Y-m-d', $now), 'digest_at' => $now]);
        if ($open === 0 || !self::pushOn()) {
            return ['skipped' => $open === 0 ? 'nothing_open' : 'push_off'];
        }
        $title = "Domain renewal watch: {$open} domain" . ($open === 1 ? ' needs' : 's need') . ' a look';
        $body = ($new > 0 ? "{$new} new since yesterday. " : '') . 'Paid, but not yet right at the registrar. Tap to review.';
        $away = class_exists(__NAMESPACE__ . '\MobilePresence') ? MobilePresence::awayAdminIds() : [];
        $sent = 0;
        foreach (array_diff(self::staffWithAccess(), $away) as $adminId) {
            try {
                $sent += FirebasePushService::sendToAdmin((int) $adminId, $title, $body,
                    ['event_type' => 'domain_watch', 'open' => (string) $open, 'new' => (string) $new, 'link' => 'addonmodules.php?module=sahdevcloud&action=domain_watch'],
                    'sahdev_system_channel') > 0 ? 1 : 0;
            } catch (\Throwable $e) {
                ModuleLogger::warning('DomainWatch.push', $e->getMessage(), null);
            }
        }

        return ['sent' => $sent, 'open' => $open, 'new' => $new];
    }

    private static function pushOn(): bool
    {
        try {
            if (!class_exists(__NAMESPACE__ . '\FirebasePushService') || !FirebasePushService::isConfigured()) {
                return false;
            }
            $s = FirebasePushService::getSettings();

            return !empty($s['enabled']) && !empty($s['notify_system_alerts']);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** @return int[] admins with Incident access, the same people the Incident Center alerts */
    private static function staffWithAccess(): array
    {
        if (class_exists(__NAMESPACE__ . '\IncidentTeam')) {
            return array_map('intval', IncidentTeam::staffWithAccess());
        }

        return [];
    }

    // ── Mirror with Sahdev Cloud ────────────────────────────────────────────────

    private static function key($r): string
    {
        return 'd' . (int) $r->domain_id . '-' . $r->reason;
    }

    private static function iso($local): ?string
    {
        $t = $local ? strtotime((string) $local) : false;

        return $t ? date('c', $t) : null;
    }

    /** Send what changed here, then apply what changed in the Sahdev portal. */
    public static function sync(?CloudClient $client = null): array
    {
        try {
            if (!Capsule::table(self::TABLE)->exists()) {
                return ['skipped' => 'empty'];
            }
        } catch (\Throwable $e) {
            return ['skipped' => 'schema'];
        }
        $state = self::state();
        if (!empty($state['retry_after']) && time() < (int) $state['retry_after']) {
            return ['skipped' => 'waiting'];
        }
        $client = $client ?: (class_exists(CloudClient::class) ? CloudClient::fromSettings() : null);
        if (!$client) {
            return ['skipped' => 'not_connected'];
        }
        $out = ['pushed' => 0, 'applied' => 0];
        $rows = Capsule::table(self::TABLE)->whereColumn('rev', '>', 'pushed_rev')->orderBy('id')->limit(self::PUSH_BATCH)->get()->all();
        if ($rows) {
            $resp = $client->request('PUT', 'domain-watch/entries', ['entries' => array_map([self::class, 'payload'], $rows)], 20);
            if ($resp['code'] === 200 && (($resp['json']['status'] ?? '') === 'success')) {
                foreach ($rows as $r) {
                    Capsule::table(self::TABLE)->where('id', $r->id)->update(['pushed_rev' => (int) $r->rev]);
                }
                $out['pushed'] = count($rows);
            } else {
                $out['error'] = (string) ($resp['json']['code'] ?? '') ?: 'http_' . $resp['code'];
            }
        }
        if (!isset($out['error'])) {
            $pulled = self::pull($client);
            $out['applied'] = $pulled['applied'];
            if (isset($pulled['error'])) {
                $out['error'] = $pulled['error'];
            }
        }
        $changes = ['synced_at' => time(), 'error' => $out['error'] ?? ''];
        if (in_array($out['error'] ?? '', ['feature_not_in_plan', 'not_activated'], true)) {
            $changes['retry_after'] = time() + self::BACKOFF_SECONDS;
        }
        self::saveState($changes);

        return $out;
    }

    public static function payload($r): array
    {
        return ['key' => self::key($r), 'domain' => (string) $r->domain, 'domain_id' => (int) $r->domain_id, 'client_id' => (int) $r->client_id,
            'invoice_id' => (int) $r->invoice_id, 'kind' => (string) $r->kind, 'reason' => (string) $r->reason,
            'evidence' => (object) (array) json_decode((string) $r->evidence, true), 'status' => (string) $r->status, 'note' => (string) ($r->note ?? ''),
            'changed_by' => (string) ($r->changed_by ?? ''), 'changed_at' => self::iso($r->changed_at), 'first_seen_at' => self::iso($r->first_seen_at),
            'last_seen_at' => self::iso($r->last_seen_at), 'problem_now' => !empty($r->problem_now)];
    }

    /**
     * Status and note changes made in the Sahdev portal since the last read. Changes this connector sent come back
     * marked origin "whmcs" and are skipped; a portal change older than the last change here loses.
     * @return array{applied:int,error?:string}
     */
    public static function pull(CloudClient $client): array
    {
        $done = ['applied' => 0];
        $cursor = self::setting(self::CURSOR_KEY);
        for ($page = 0; $page < self::PULL_PAGES; $page++) {
            $resp = $client->get('domain-watch/entries?' . http_build_query(['since' => $cursor, 'limit' => 100]), 20);
            $json = (array) $resp['json'];
            if ($resp['code'] !== 200 || !isset($json['entries']) || !is_array($json['entries'])) {
                $code = (string) ($json['code'] ?? '');
                if ($code === 'bad_cursor') {
                    Capsule::table('tbladdonmodules')->where('module', 'sahdevcloud')->where('setting', self::CURSOR_KEY)->delete();
                }

                return $done + ['error' => $code !== '' ? $code : 'http_' . $resp['code']];
            }
            foreach ($json['entries'] as $item) {
                try {
                    $done['applied'] += is_array($item) && self::apply($item) ? 1 : 0;
                } catch (\Throwable $e) {
                    ModuleLogger::warning('DomainWatch.apply', $e->getMessage(), null);
                }
            }
            $next = is_scalar($json['cursor'] ?? null) ? (string) $json['cursor'] : '';
            if ($next === '' || $next === $cursor) {
                break;
            }
            $cursor = $next;
            self::put(self::CURSOR_KEY, $cursor);
            if (empty($json['more'])) {
                break;
            }
        }

        return $done;
    }

    private static function apply(array $item): bool
    {
        if (($item['origin'] ?? '') !== 'portal' || !preg_match('/^d(\d{1,10})-([a-z_]{1,32})$/', (string) ($item['key'] ?? ''), $m)) {
            return false;
        }
        $row = Capsule::table(self::TABLE)->where('domain_id', (int) $m[1])->where('reason', $m[2])->first();
        if (!$row) {
            return false;
        }
        $at = !empty($item['changed_at']) ? (int) strtotime((string) $item['changed_at']) : time();
        if ($at <= 0 || ($row->changed_at && strtotime((string) $row->changed_at) >= $at)) {
            return false; // the change made here is newer
        }
        $set = [];
        $what = [];
        $status = (string) ($item['status'] ?? '');
        if (isset(self::STATUSES[$status]) && $status !== $row->status) {
            $set['status'] = $status;
            $what[] = 'Marked ' . self::STATUSES[$status];
        }
        $note = trim(mb_substr(str_replace("\r\n", "\n", (string) ($item['note'] ?? '')), 0, 2000));
        if ($note !== '' && $note !== (string) $row->note) {
            $set['note'] = $note;
            $what[] = 'Note: ' . $note;
        }
        if (!$set) {
            return false;
        }
        $by = trim(mb_substr((string) ($item['changed_by'] ?? ''), 0, 90));
        self::change($row, $set, $by !== '' ? "{$by} (" . self::PORTAL . ')' : self::PORTAL, implode('; ', $what), false, date('Y-m-d H:i:s', $at));
        if (($set['status'] ?? '') === 'resolved') {
            self::forget((string) $row->domain);
        }

        return true;
    }
}
