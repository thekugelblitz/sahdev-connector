<?php
/**
 * Offline regression: Domain renewal watch (DomainWatch, 6.9.0). Detection over paid domain invoices (WHMCS status,
 * registrar error in the activity log, expiry not extended, RDAP and the WHOIS fallback), one entry per domain and
 * reason, reopen after resolved, staff actions through localAPI, the staff-app actions, the daily phone summary,
 * the Sahdev Cloud mirror (push + since=<cursor> pull) and the admin page. Real SQL on in-memory SQLite through
 * illuminate/database (as test_incident_center.php); RDAP, WHOIS, localAPI and Cloud are faked.
 *
 *   php scratch/test_domain_watch.php
 */

namespace SahdevCloud\Lib {
    // Only what DomainWatch calls; the real classes need WHMCS.
    class PermissionService
    {
        const PERM_INCIDENTS_MANAGE = 'incidents_manage';
        const PERM_OPS_EXECUTE = 'ops_execute';
        const PERM_COPILOT_USE = 'copilot_use';
        const PERM_OPS_ROLLBACK = 'ops_rollback';
        const PERM_CLIENT_CHAT_MANAGE = 'client_chat_manage';
        const PERM_TICKET_AI = 'ticket_ai';
        const PERM_SERVER_ACCESS = 'server_access';
        const PERM_SETTINGS_MANAGE = 'settings_manage';
        const PERM_METRICS_VIEW = 'metrics_view';
        const PERM_TELEMETRY_VIEW = 'telemetry_view';
        public static $deny = [];
        public static function hasPermission(int $adminId, string $perm): bool { return !in_array($perm, self::$deny[$adminId] ?? [], true); }
    }
    class ModuleLogger
    {
        public static $lines = [];
        public static function warning($ctx, $msg, $x = null) { self::$lines[] = "{$ctx}: {$msg}"; }
        public static function error($ctx, $msg) { self::$lines[] = "{$ctx}: {$msg}"; }
    }
    class FirebasePushService
    {
        public static $sent = [];
        public static $on = true;
        public static function isConfigured() { return true; }
        public static function getSettings() { return ['enabled' => self::$on ? 1 : 0, 'notify_system_alerts' => 1]; }
        public static function sendToAdmin($id, $title, $body, $data = [], $channel = '') { self::$sent[] = compact('id', 'title', 'body', 'data', 'channel'); return 1; }
    }
    class IncidentTeam { public static function staffWithAccess() { return [1, 2, 3]; } }
    class IncidentCenterPage { public static function assets() { return '<style></style>'; } }
    class MobilePresence { public static function awayAdminIds() { return [3]; } }
}

namespace {
    define('WHMCS', true);
    $vendor = getenv('SAHDEV_VENDOR') ?: dirname(__DIR__, 2) . '/sahdev-cloud/vendor/autoload.php';
    if (!is_file($vendor) || !extension_loaded('pdo_sqlite')) { echo "SKIP: no illuminate/database at {$vendor}, or no pdo_sqlite\n"; exit(0); }
    require $vendor;
    $capsule = new Illuminate\Database\Capsule\Manager();
    $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
    $capsule->setAsGlobal();
    class_alias(Illuminate\Database\Capsule\Manager::class, 'WHMCS\Database\Capsule');
    error_reporting(E_ALL);
    set_error_handler(function ($level, $message, $file, $line) { throw new ErrorException($message, 0, $level, $file, $line); });

    $root = dirname(__DIR__);
    require $root . '/lib/MobileAccess.php';
    require $root . '/lib/Cloud/CloudClient.php';
    require $root . '/lib/DomainWatch.php';

    use SahdevCloud\Lib\DomainWatch as W;
    use WHMCS\Database\Capsule;

    $failures = 0;
    $passes = 0;
    function check($cond, string $label): void
    {
        global $failures, $passes;
        if ($cond) { $passes++; echo "  [PASS] {$label}\n"; } else { $failures++; echo "  [FAIL] {$label}\n"; }
    }

    // localAPI as WHMCS runs it: every call is recorded; GetAdminDetails answers each admin's role permissions.
    $api = [];
    $perms = [1 => 'List Domains,Perform Registrar Operations,Open New Ticket', 2 => 'List Domains'];
    function localAPI($cmd, $params, $user = null)
    {
        global $api, $perms;
        if ($cmd === 'GetAdminDetails') {
            $id = (int) Capsule::table('tbladmins')->where('username', $user)->value('id');
            return ['result' => 'success', 'allowedpermissions' => $perms[$id] ?? ''];
        }
        $api[] = [$cmd, $params, $user];
        if ($cmd === 'DomainRenew') { return ['result' => 'error', 'message' => 'Insufficient funds at the registrar']; }
        if ($cmd === 'OpenTicket') { return ['result' => 'success', 'id' => 77, 'tid' => 'ABC-123']; }
        return ['result' => 'success'];
    }

    $S = Capsule::schema();
    $S->create('tbladdonmodules', function ($t) { $t->string('module'); $t->string('setting'); $t->text('value')->nullable(); });
    $S->create('tbladmins', function ($t) { $t->increments('id'); $t->string('username'); $t->string('firstname')->default(''); $t->string('lastname')->default(''); $t->integer('disabled')->default(0); $t->string('supportdepts')->default(''); });
    $S->create('tblclients', function ($t) { $t->increments('id'); $t->string('firstname'); $t->string('lastname'); $t->string('companyname')->default(''); });
    $S->create('tbldomains', function ($t) { $t->increments('id'); $t->integer('userid'); $t->string('domain'); $t->string('status'); $t->string('expirydate'); $t->string('nextduedate'); $t->string('registrar')->default(''); });
    $S->create('tblinvoices', function ($t) { $t->increments('id'); $t->integer('userid'); $t->string('status'); $t->string('datepaid')->nullable(); });
    $S->create('tblinvoiceitems', function ($t) { $t->increments('id'); $t->integer('invoiceid'); $t->string('type'); $t->integer('relid'); });
    $S->create('tblactivitylog', function ($t) { $t->increments('id'); $t->string('date'); $t->text('description'); });
    $S->create('tblticketdepartments', function ($t) { $t->increments('id'); $t->string('name'); $t->integer('order')->default(0); });
    Capsule::table('tbladmins')->insert([['id' => 1, 'username' => 'aarav', 'firstname' => 'Aarav', 'lastname' => 'Shah'], ['id' => 2, 'username' => 'mira', 'firstname' => 'Mira', 'lastname' => '']]);
    Capsule::table('tblclients')->insert([['id' => 5, 'firstname' => 'Riya', 'lastname' => 'Patel', 'companyname' => 'Patel <Hosting>'], ['id' => 6, 'firstname' => 'Om', 'lastname' => 'Rao', 'companyname' => '']]);
    Capsule::table('tblticketdepartments')->insert([['id' => 2, 'name' => 'Billing', 'order' => 1], ['id' => 1, 'name' => 'Support', 'order' => 2]]);
    W::ensureSchema();
    W::ensureSchema(); // twice: idempotent
    check($S->hasTable(W::TABLE) && $S->hasTable(W::LOOKUPS), 'ensureSchema creates both tables and can run again');

    $now = strtotime('2026-12-05 10:00:00');
    $ago = function ($hours) use ($now) { return date('Y-m-d H:i:s', $now - $hours * 3600); };
    // id => [client, domain, status, expiry, next due, invoice type, invoice status, paid hours ago]
    $fixture = [
        1 => [5, 'alpha.com', 'Pending', '0000-00-00', '2027-12-03', 'DomainRegister', 'Paid', 48],
        2 => [5, 'beta.com', 'Active', '2026-12-10', '2027-12-10', 'Domain', 'Paid', 30],
        3 => [6, 'gamma.com', 'Active', '2027-12-10', '2027-12-10', 'Domain', 'Paid', 30],
        4 => [6, 'delta.com', 'Pending', '0000-00-00', '2027-12-05', 'DomainRegister', 'Paid', 1],       // in its grace period
        5 => [6, 'epsilon.com', 'Pending Transfer', '2026-12-20', '2027-12-20', 'DomainTransfer', 'Paid', 72], // transfers wait 7 days
        6 => [6, 'zeta.zz', 'Active', '2027-06-01', '2027-06-01', 'DomainRegister', 'Paid', 30],            // no RDAP: WHOIS
        7 => [6, 'eta.com', 'Pending', '0000-00-00', '2027-12-01', 'DomainRegister', 'Unpaid', 0],
        8 => [6, 'theta.com', 'Cancelled', '0000-00-00', '2027-12-01', 'DomainRegister', 'Paid', 30],
        9 => [6, 'iota.com', 'Pending', '0000-00-00', '2027-12-01', 'DomainRegister', 'Paid', 24 * 60], // paid too long ago
    ];
    foreach ($fixture as $id => $f) {
        Capsule::table('tbldomains')->insert(['id' => $id, 'userid' => $f[0], 'domain' => $f[1], 'status' => $f[2], 'expirydate' => $f[3], 'nextduedate' => $f[4], 'registrar' => 'resellerclub']);
        Capsule::table('tblinvoices')->insert(['id' => 100 + $id, 'userid' => $f[0], 'status' => $f[6], 'datepaid' => $f[6] === 'Paid' ? $ago($f[7]) : null]);
        Capsule::table('tblinvoiceitems')->insert(['invoiceid' => 100 + $id, 'type' => $f[5], 'relid' => $id]);
    }
    // An older paid renewal of beta.com: only the newest invoice counts.
    Capsule::table('tblinvoices')->insert(['id' => 90, 'userid' => 5, 'status' => 'Paid', 'datepaid' => $ago(40 * 24)]);
    Capsule::table('tblinvoiceitems')->insert(['invoiceid' => 90, 'type' => 'Domain', 'relid' => 2]);
    Capsule::table('tblactivitylog')->insert([
        ['date' => $ago(29), 'description' => 'Domain Renewal Failed - Domain ID: 2 - Domain: beta.com - Error: Insufficient balance'],
        ['date' => $ago(29), 'description' => 'Domain Renewal Failed - Domain: xbeta.com - Error: Insufficient balance'],
        ['date' => $ago(29), 'description' => 'Domain Renewal Failed - Domain: gamma.com - Error: timeout'],
        ['date' => $ago(28), 'description' => 'Domain Renewal Successful - Domain: gamma.com'],
    ]);

    // RDAP and WHOIS as the registries answer.
    $calls = [];
    $rdap = [
        'alpha.com' => [404, ''],
        'beta.com' => [200, json_encode(['events' => [['eventAction' => 'registration', 'eventDate' => '2020-12-10T00:00:00Z'], ['eventAction' => 'expiration', 'eventDate' => '2026-12-10T00:00:00Z']]])],
        'gamma.com' => [200, json_encode(['events' => [['eventAction' => 'expiration', 'eventDate' => '2027-12-10T00:00:00Z']]])],
    ];
    W::$http = function ($url) use (&$calls, &$rdap) {
        $calls[] = $url;
        if ($url === W::BOOTSTRAP_URL) {
            return [200, json_encode(['services' => [[['net', 'com'], ['http://insecure.example/', 'https://rdap.verisign.com/com/v1/']]]])];
        }
        $name = substr($url, strrpos($url, '/') + 1);
        return $rdap[$name] ?? [500, ''];
    };
    W::$whois = function ($host, $query) use (&$calls) {
        $calls[] = "whois:{$host}:{$query}";
        if ($host === 'whois.iana.org') { return "domain: ZZ\nwhois: whois.nic.zz\nstatus: ACTIVE\n"; }
        return $host === 'whois.nic.zz' && $query === 'zeta.zz' ? "No match for \"ZETA.ZZ\".\n" : '';
    };
    $entries = function () {
        $out = [];
        foreach (Capsule::table(W::TABLE)->orderBy('domain_id')->orderBy('reason')->get() as $r) { $out[] = $r->domain . ':' . $r->reason; }
        return $out;
    };

    echo "[1/7] Detection...\n";
    $r = W::scan($now);
    $found = $entries();
    check($found === ['alpha.com:rdap_not_registered', 'alpha.com:whmcs_pending', 'beta.com:expiry_not_extended', 'beta.com:rdap_expiry_short', 'beta.com:registrar_error', 'zeta.zz:rdap_not_registered'],
        'pending, not registered, not extended, registry expiry short, registrar error and the WHOIS fallback are found; the rest are not: ' . json_encode($found));
    check($r['candidates'] === 5 && $r['found'] === 6, 'grace period, unpaid, cancelled and old invoices are not checked; a transfer waits 7 days: ' . json_encode($r));
    $beta = Capsule::table(W::TABLE)->where('domain_id', 2)->where('reason', 'registrar_error')->first();
    $ev = json_decode($beta->evidence, true);
    check((int) $beta->invoice_id === 102 && $beta->kind === 'renew' && $beta->status === 'investigate' && (int) $beta->client_id === 5
        && strpos($ev['registrar_message'], 'Insufficient balance') !== false && $ev['next_due'] === '2027-12-10' && $ev['registry_expiry'] === '2026-12-10' && $ev['registry'] === 'rdap',
        'an entry holds the newest invoice, the client, the registrar\'s message and WHMCS vs registry dates: ' . $beta->evidence);
    check(in_array('https://rdap.verisign.com/com/v1/domain/alpha.com', $calls, true) && !preg_grep('/insecure/', $calls)
        && in_array('whois:whois.iana.org:zz', $calls, true) && in_array('whois:whois.nic.zz:zeta.zz', $calls, true),
        'RDAP from the IANA bootstrap (https only), WHOIS where the TLD has none: ' . json_encode($calls));
    $n = count($calls);
    $revs = Capsule::table(W::TABLE)->pluck('rev', 'id')->all();
    W::scan($now + 600);
    check($entries() === $found && count($calls) === $n && Capsule::table(W::TABLE)->pluck('rev', 'id')->all() === $revs,
        'a second scan adds nothing, asks no registry again (cached), and changes no revision');
    check(Capsule::table(W::LOOKUPS)->where('domain', '.com')->value('detail') === 'https://rdap.verisign.com/com/v1/'
        && Capsule::table(W::LOOKUPS)->where('domain', '.zz')->value('detail') === 'whois:whois.nic.zz', 'the server per TLD is kept');
    // Budget: only LOOKUPS_PER_RUN registry questions per run.
    $budget = 0;
    check(W::lookup('fresh-domain.com', $now, $budget) === null && $budget === 0, 'no lookups left: unknown, nothing asked');

    echo "\n[2/7] Statuses, notes, reopen...\n";
    $alpha = Capsule::table(W::TABLE)->where('domain_id', 1)->where('reason', 'rdap_not_registered')->first();
    $res = W::setStatus((int) $alpha->id, 'resolved', 'Aarav Shah', 'Renewed by hand at the registrar');
    $row = W::find((int) $alpha->id);
    check($res['ok'] && $row->status === 'resolved' && $row->note === 'Renewed by hand at the registrar' && $row->changed_by === 'Aarav Shah' && (int) $row->rev === 2
        && !Capsule::table(W::LOOKUPS)->where('domain', 'alpha.com')->exists(), 'resolve keeps who, when and the note, and forgets the cached registry answer');
    check(!W::setStatus((int) $alpha->id, 'done', 'x')['ok'] && !W::addNote((int) $alpha->id, '  ', 'x')['ok'] && !W::setStatus(999, 'resolved', 'x')['ok'],
        'an unknown status, an empty note or a missing entry is refused');
    Capsule::table(W::TABLE)->where('id', $alpha->id)->update(['changed_at' => $ago(1)]);
    W::scan($now + 3600);
    $row = W::find((int) $alpha->id);
    check($row->status === 'investigate' && $row->changed_by === 'Sahdev' && strpos($row->history, 'Came back after it was marked resolved') !== false,
        'still not registered at a fresh check after it was resolved: it reopens');
    $fp = Capsule::table(W::TABLE)->where('domain_id', 2)->where('reason', 'rdap_expiry_short')->first();
    W::setStatus((int) $fp->id, 'false_positive', 'Mira');
    $rdap['beta.com'] = [200, json_encode(['events' => [['eventAction' => 'expiration', 'eventDate' => '2027-12-10T00:00:00Z']]])];
    W::scan($now + 13 * 3600);
    $fp = W::find((int) $fp->id);
    check($fp->status === 'false_positive' && (int) $fp->problem_now === 0, 'a false positive stays; when the registry is right again it is marked not seen now');
    check(W::addNote((int) $fp->id, 'Registrar shows it fine', 'Mira')['ok'] && W::find((int) $fp->id)->note === 'Registrar shows it fine', 'a note is saved');
    check(count(json_decode(W::find((int) $fp->id)->history, true)) === 3, 'the history lists found, marked and the note');

    echo "\n[3/7] Staff actions through WHMCS localAPI...\n";
    $api = [];
    $res = W::act(1, (int) $alpha->id, 'register', []);
    check($res['ok'] && $api === [['DomainRegister', ['domainid' => 1], 'aarav']], 'retry register runs DomainRegister as the admin: ' . json_encode($api));
    $renew = Capsule::table(W::TABLE)->where('domain_id', 2)->where('reason', 'expiry_not_extended')->first();
    $res = W::act(1, (int) $renew->id, 'renew', []);
    check(!$res['ok'] && strpos($res['message'], 'Insufficient funds') !== false && strpos(W::find((int) $renew->id)->history, 'Insufficient funds') !== false,
        'a refused renewal shows the registrar\'s answer and is written to the history');
    $api = [];
    $res = W::act(2, (int) $renew->id, 'renew', []);
    check(!$res['ok'] && $api === [] && strpos($res['message'], 'Perform Registrar Operations') !== false, 'without "Perform Registrar Operations" nothing is sent');
    \SahdevCloud\Lib\PermissionService::$deny = [1 => ['ops_execute']];
    check(!W::act(1, (int) $renew->id, 'register', [])['ok'] && $api === [], 'without Sahdev Operations nothing is sent');
    \SahdevCloud\Lib\PermissionService::$deny = [];
    check(!W::act(1, (int) $renew->id, 'sync', [])['ok'] && strpos(W::act(1, (int) $renew->id, 'sync', [])['message'], 'domain page') !== false, 'sync without the WHMCS registrar class says where to sync instead');
    $res = W::act(1, (int) $renew->id, 'ticket', ['deptid' => 2, 'subject' => 'Your domain beta.com', 'message' => 'Hello']);
    check($res['ok'] && $res['message'] === 'Ticket #ABC-123 opened.' && $api[0][0] === 'OpenTicket' && $api[0][1]['clientid'] === 5 && $api[0][1]['deptid'] === 2 && $api[0][1]['domainid'] === 2,
        'a ticket to the client opens through OpenTicket with the domain: ' . json_encode($api));
    check(!W::act(1, (int) $renew->id, 'ticket', ['deptid' => 99, 'subject' => 'x', 'message' => 'y'])['ok'] && !W::act(2, (int) $renew->id, 'ticket', ['deptid' => 2, 'subject' => 'x', 'message' => 'y'])['ok'],
        'a ticket needs a real department and "Open New Ticket"');
    check(!W::act(1, (int) $renew->id, 'delete', [])['ok'], 'an unknown action is refused');

    echo "\n[4/7] Staff app actions...\n";
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $list = W::mobile('mobile_domain_watch', 1, ['status' => 'all']);
    check($list['status'] === 'success' && count($list['entries']) === 6 && $list['can_registrar'] === true && $list['can_ticket'] === true
        && array_column($list['departments'], 'name') === ['Billing', 'Support'] && isset($list['entries'][0]['ticket_draft']['message']) && $list['counts']['false_positive'] === 1,
        'the list: entries, counts, what this admin may do, departments and a ticket draft');
    $mira = W::mobile('mobile_domain_watch', 2, []);
    check($mira['can_registrar'] === false && $mira['can_ticket'] === false && $mira['departments'] === [] && count($mira['entries']) === 5, 'another admin sees what they may do; the default list is Investigate');
    check(W::mobile('mobile_domain_watch', 1, ['search' => 'zeta'])['entries'][0]['domain'] === 'zeta.zz', 'search by domain');
    $act = W::mobile('mobile_domain_watch_action', 1, ['entry_id' => (string) $renew->id, 'op' => 'status', 'status' => 'resolved', 'note' => 'Paid the registrar']);
    check($act['status'] === 'success' && $act['entry']['status'] === 'resolved' && $act['entry']['note'] === 'Paid the registrar' && $act['entry']['changed_by'] === 'Aarav Shah',
        'an app action answers with the updated entry');
    check(W::mobile('mobile_domain_watch_action', 1, ['entry_id' => '999', 'op' => 'status'])['status'] === 'error', 'a missing entry is an error (HTTP 200 JSON)');
    $rules = new ReflectionClassConstant(\SahdevCloud\Lib\MobileAccess::class, 'RULES');
    $rule = $rules->getValue();
    check($rule['mobile_domain_watch'] === [['List Domains'], 'incidents_manage', true] && $rule['mobile_domain_watch_action'] === [['List Domains'], 'incidents_manage', true],
        'both actions are POST only, need "List Domains" and Incident access');
    $_SERVER['REQUEST_METHOD'] = 'GET';
    check((\SahdevCloud\Lib\MobileAccess::denial('mobile_domain_watch', 1)['message'] ?? '') === 'Changes must be sent as POST.', 'a GET is refused');
    check((\SahdevCloud\Lib\MobileAccess::tokenDenial('mobile_domain_watch', false)['error_code'] ?? '') === 'token_required', 'the app token is required');

    echo "\n[5/7] Sahdev Cloud mirror...\n";
    $cloud = [];
    $replies = [];
    $transport = function ($method, $url, $headers, $body, $timeout) use (&$cloud, &$replies) {
        $cloud[] = ['method' => $method, 'path' => parse_url($url, PHP_URL_PATH), 'query' => (string) parse_url($url, PHP_URL_QUERY), 'body' => $body === null ? null : json_decode($body, true)];
        $r = array_shift($replies) ?: [200, ['status' => 'success', 'entries' => [], 'cursor' => '', 'more' => false]];
        return [$r[0], json_encode($r[1]), ''];
    };
    $client = new SahdevCloud\Lib\Cloud\CloudClient('https://cloud.test', 'sk_test', 'secret', 'billing.acme.test', 'whmcs-abc', [], $transport);
    $replies = [[200, ['status' => 'success', 'accepted' => 6]], [200, ['status' => 'success', 'entries' => [], 'cursor' => 'c1', 'more' => false]]];
    $out = W::sync($client);
    $sent = $cloud[0]['body']['entries'];
    $byKey = array_column($sent, null, 'key');
    check($cloud[0]['method'] === 'PUT' && $cloud[0]['path'] === '/api/v1/domain-watch/entries' && count($sent) === 6 && $out['pushed'] === 6
        && $byKey['d2-expiry_not_extended']['status'] === 'resolved' && $byKey['d2-expiry_not_extended']['note'] === 'Paid the registrar'
        && $byKey['d6-rdap_not_registered']['domain'] === 'zeta.zz' && is_array($byKey['d6-rdap_not_registered']['evidence']) && strpos((string) $byKey['d2-registrar_error']['first_seen_at'], '2026-12-05T') === 0,
        'every changed entry is sent with its key, status, note and evidence: ' . json_encode($out));
    check($cloud[1]['method'] === 'GET' && $cloud[1]['path'] === '/api/v1/domain-watch/entries' && $cloud[1]['query'] === 'since=&limit=100', 'then the portal changes are read from the start');
    $cloud = [];
    W::sync($client);
    check(count($cloud) === 1 && $cloud[0]['method'] === 'GET' && $cloud[0]['query'] === 'since=c1&limit=100', 'nothing changed: nothing is sent, and reading goes on from the cursor');
    $key = 'd1-whmcs_pending';
    $target = Capsule::table(W::TABLE)->where('domain_id', 1)->where('reason', 'whmcs_pending')->first();
    $future = date('c', time() + 60);
    $replies = [[200, ['status' => 'success', 'entries' => [
        ['key' => $key, 'status' => 'false_positive', 'note' => 'Registered at another registrar', 'changed_by' => 'Owner', 'changed_at' => $future, 'origin' => 'portal'],
        ['key' => 'd6-rdap_not_registered', 'status' => 'resolved', 'changed_at' => $future, 'origin' => 'whmcs'],
        ['key' => 'd2-rdap_expiry_short', 'status' => 'investigate', 'changed_at' => '2020-01-01T00:00:00Z', 'origin' => 'portal'],
        ['key' => 'bad key', 'status' => 'resolved', 'origin' => 'portal'],
    ], 'cursor' => 'c2', 'more' => false]]];
    $cloud = [];
    $out = W::sync($client);
    $t = W::find((int) $target->id);
    check($out['applied'] === 1 && $t->status === 'false_positive' && $t->note === 'Registered at another registrar' && $t->changed_by === 'Owner (Sahdev portal)'
        && (int) $t->pushed_rev === (int) $t->rev, 'a portal change lands here, named, and is not sent back: ' . json_encode($out));
    check(W::find((int) Capsule::table(W::TABLE)->where('domain_id', 6)->value('id'))->status === 'investigate'
        && Capsule::table(W::TABLE)->where('domain_id', 2)->where('reason', 'rdap_expiry_short')->value('status') === 'false_positive',
        'what this connector sent (origin whmcs) and an older portal change are ignored');
    $replies = [[422, ['status' => 'error', 'code' => 'bad_cursor']]];
    W::sync($client);
    check(Capsule::table('tbladdonmodules')->where('setting', W::CURSOR_KEY)->doesntExist(), 'a cursor Cloud refuses is dropped: the next read starts over');
    W::setStatus((int) $target->id, 'investigate', 'Aarav Shah');
    $replies = [[409, ['status' => 'error', 'code' => 'not_activated']]];
    $out = W::sync($client);
    check(($out['error'] ?? '') === 'not_activated' && (int) W::state()['retry_after'] > time() && W::find((int) $target->id)->pushed_rev < W::find((int) $target->id)->rev,
        'not activated: nothing is marked sent and Cloud is asked again in 6 hours');
    $cloud = [];
    check(W::sync($client) === ['skipped' => 'waiting'] && $cloud === [], 'while waiting nothing is sent');

    echo "\n[6/7] Daily phone summary...\n";
    Capsule::table('tbladdonmodules')->where('setting', W::STATE_KEY)->delete();
    $morning = strtotime('2026-12-06 08:30:00');
    check(W::digest($morning) === ['skipped' => 'not_now'] && \SahdevCloud\Lib\FirebasePushService::$sent === [], 'not before the set hour (09:00)');
    $open = (int) Capsule::table(W::TABLE)->where('status', 'investigate')->count();
    $d = W::digest(strtotime('2026-12-06 09:05:00'));
    $sent = \SahdevCloud\Lib\FirebasePushService::$sent;
    check($d['sent'] === 2 && array_column($sent, 'id') === [1, 2] && strpos($sent[0]['title'], "{$open} domains need a look") !== false
        && $sent[0]['data']['event_type'] === 'domain_watch' && $sent[0]['data']['open'] === (string) $open && $sent[0]['channel'] === 'sahdev_system_channel',
        "staff with Incident access get the count ({$open} open), the away admin does not: " . json_encode($sent[0] ?? null));
    check(W::digest(strtotime('2026-12-06 15:00:00')) === ['skipped' => 'not_now'] && count(\SahdevCloud\Lib\FirebasePushService::$sent) === 2, 'once a day');
    Capsule::table(W::TABLE)->update(['status' => 'resolved']);
    check(W::digest(strtotime('2026-12-07 09:00:00')) === ['skipped' => 'nothing_open'] && count(\SahdevCloud\Lib\FirebasePushService::$sent) === 2, 'nothing open: no message');
    W::saveSettings(true, 24, -1);
    check(W::digest(strtotime('2026-12-08 12:00:00')) === ['skipped' => 'not_now'] && W::digestHour() === -1, 'the summary can be turned off');
    W::saveSettings(false, 5000, 30);
    check(!W::enabled() && W::graceHours() === 720 && W::digestHour() === 23, 'settings are kept within limits');
    $scanned = (int) (W::state()['scanned_at'] ?? 0);
    W::cron($client, $now + 7200);
    check((int) (W::state()['scanned_at'] ?? 0) === $scanned, 'turned off: cron does not scan');

    echo "\n[7/7] The admin page...\n";
    require $root . '/lib/DomainWatchPage.php';
    W::saveSettings(true, 24, 9);
    Capsule::table(W::TABLE)->where('domain_id', 1)->update(['status' => 'investigate', 'note' => '<script>x</script>']);
    $html = SahdevCloud\Lib\DomainWatchPage::render(['action_url' => 'addonmodules.php?module=sahdevcloud&amp;action=domain_watch', 'csrf' => 'tok', 'flash' => ['ok' => true, 'message' => 'Saved <b>'],
        'filter' => ['status' => 'investigate'], 'can_registrar' => true, 'can_ticket' => true, 'can_settings' => true]);
    check(strpos($html, 'alpha.com') !== false && strpos($html, 'zeta.zz') === false && strpos($html, '&lt;script&gt;x') !== false && strpos($html, '<script>x') === false
        && strpos($html, 'Saved &lt;b&gt;') !== false && strpos($html, 'Patel &lt;Hosting&gt;') !== false, 'lists Investigate entries, escaped');
    check(!preg_match('/name="action"/', $html) && substr_count($html, 'name="token" value="tok"') >= 4 && strpos($html, 'name="dw_op" value="register"') !== false
        && strpos($html, 'uses your registrar balance') !== false && strpos($html, 'clientsdomains.php?userid=5&amp;id=1') !== false && strpos($html, 'name="dw_digest"') !== false,
        'no form field named "action"; every form carries the token; retry asks first; links open the domain; settings shown');
    $none = SahdevCloud\Lib\DomainWatchPage::render(['action_url' => 'x', 'csrf' => 't', 'flash' => null, 'filter' => ['status' => 'investigate'], 'can_registrar' => false, 'can_ticket' => false, 'can_settings' => false]);
    check(strpos($none, 'dw_op" value="register"') === false && strpos($none, 'Open a ticket') === false && strpos($none, 'dw_digest') === false, 'without the permissions the buttons and settings are hidden');
    $res = SahdevCloud\Lib\DomainWatchPage::handle(['dw_op' => 'settings', 'dw_enabled' => '1', 'dw_grace' => '12', 'dw_digest' => '8'], 1, false);
    check(!$res['ok'] && W::graceHours() === 24, 'settings need the Sahdev settings permission');

    echo "\n" . ($failures === 0 ? "PASS: all {$passes} checks\n" : "FAIL: {$failures} of " . ($passes + $failures) . " checks\n");
    exit($failures === 0 ? 0 : 1);
}
