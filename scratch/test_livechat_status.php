<?php
/**
 * 6.9.73: what the live chat AI hears about the status page (IncidentPublic::chatBlock and its place in ChatService).
 * Runs on an in-memory SQLite database with small stand-ins for the status page and Incident Center classes;
 * never connects to WHMCS or Cloud. Needs illuminate/database (Sahdev Cloud's vendor/, or set SAHDEV_VENDOR) and pdo_sqlite:
 *
 *   SAHDEV_VENDOR=/path/to/vendor/autoload.php php scratch/test_livechat_status.php
 */
namespace SahdevCloud\Lib {
    class StatusPageSync
    {
        const AUTO_TITLE = 'Service disruption';
        public static $state = ['enabled' => true, 'url' => 'https://status.example.test'];
        public static function state(): array { return self::$state; }
        public static function seen($inc): array { return ['title' => (string) ($inc->public_title ?? ''), 'components' => []]; }
        public static function stageLabel(string $stage): string { return ucfirst($stage); }
    }
    class IncidentCenterService
    {
        const TABLE = 'tblsahdevcli_incidents';
        const EVENTS = 'tblsahdevcli_incident_events';
        const POSSIBLE = 'Possible';
        public static function kindOf($incident): string { return 'incident'; }
    }
}
namespace {
    define('WHMCS', true);
    $vendor = getenv('SAHDEV_VENDOR') ?: dirname(__DIR__, 2) . '/sahdev-cloud/vendor/autoload.php';
    if (!is_file($vendor) || !extension_loaded('pdo_sqlite')) { echo "SKIP: needs illuminate/database and pdo_sqlite\n"; exit(0); }
    require $vendor;
    $db = new Illuminate\Database\Capsule\Manager();
    $db->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
    $db->setAsGlobal();
    class_alias('Illuminate\Database\Capsule\Manager', 'WHMCS\Database\Capsule');
    eval('?>' . preg_replace('/^\s*require_once.*$/m', '', file_get_contents(dirname(__DIR__) . '/lib/IncidentPublic.php')));

    use SahdevCloud\Lib\IncidentPublic;
    use SahdevCloud\Lib\StatusPageSync;
    use WHMCS\Database\Capsule;

    $failures = 0;
    function check($ok, $label) { global $failures; echo ($ok ? 'PASS' : 'FAIL') . ': ' . $label . "\n"; if (!$ok) $failures++; }

    $s = Capsule::schema();
    $s->create('tblhosting', function ($t) { $t->increments('id'); $t->integer('userid'); $t->integer('server'); $t->string('domainstatus'); });
    $s->create('tblsahdevcli_incidents', function ($t) {
        $t->increments('id'); $t->integer('server_id')->default(0); $t->string('status'); $t->string('status_page_state')->nullable();
        $t->integer('status_page_hidden')->default(0); $t->integer('status_page_skip')->nullable(); $t->string('public_title')->nullable();
        $t->string('resolved_at')->nullable(); $t->string('updated_at')->nullable();
    });
    $s->create('tblsahdevcli_incident_events', function ($t) { $t->increments('id'); $t->integer('incident_id'); $t->string('kind'); $t->text('body')->nullable(); $t->text('meta_json')->nullable(); });

    $now = date('Y-m-d H:i:s');
    $inc = function ($server, $status, $stage, $title, $extra = []) use ($now) {
        return Capsule::table('tblsahdevcli_incidents')->insertGetId(array_merge(['server_id' => $server, 'status' => $status, 'status_page_state' => $stage,
            'public_title' => $title, 'updated_at' => $now], $extra));
    };

    // No incidents yet: the block still answers, with the page address.
    [$b, $own] = IncidentPublic::chatBlock(0);
    check(!$own && strpos($b, 'No incidents are reported on the status page right now.') !== false && strpos($b, 'https://status.example.test') !== false, 'guest: no incidents line with the status page address');

    $open = $inc(1, 'Active', 'investigating', 'Email delays on Server A');
    Capsule::table('tblsahdevcli_incident_events')->insert(['incident_id' => $open, 'kind' => 'publish', 'body' => 'We are looking into slow email delivery.', 'meta_json' => json_encode(['url' => 'https://status.example.test/i/1'])]);
    $inc(2, 'Resolved', 'resolved', 'Old web outage', ['resolved_at' => $now]);
    $inc(3, 'Possible', 'investigating', 'Possible thing');
    $inc(4, 'Active', 'identified', 'Hidden one', ['status_page_hidden' => 1]);
    $inc(5, 'Active', 'identified', 'Left out', ['status_page_skip' => 1]);
    $inc(6, 'Active', '', 'Not published');

    [$b, $own] = IncidentPublic::chatBlock(0);
    check(!$own && strpos($b, 'Email delays on Server A') !== false && strpos($b, 'Investigating') !== false, 'guest: open published incident with its stage');
    check(strpos($b, 'https://status.example.test/i/1') !== false && strpos($b, 'We are looking into slow email delivery.') !== false, 'guest: incident link and last public update');
    foreach (['Old web outage', 'Possible thing', 'Hidden one', 'Left out', 'Not published', 'No incidents are reported'] as $t) {
        check(strpos($b, $t) === false, "guest: leaves out \"$t\"");
    }
    for ($i = 0; $i < 7; $i++) $inc(20 + $i, 'Active', 'monitoring', "Extra $i");
    [$b] = IncidentPublic::chatBlock(0);
    check(substr_count($b, "\n- ") === 5, 'guest: at most 5 incidents');

    // A client with a service on server 1 gets the ticket AI block (their servers, ended ones from the last day too).
    Capsule::table('tblhosting')->insert(['userid' => 7, 'server' => 2, 'domainstatus' => 'Active']);
    [$b, $own] = IncidentPublic::chatBlock(7);
    check($own && $b === IncidentPublic::aiBlock(7) && strpos($b, "ON THIS CLIENT'S SERVERS") !== false && strpos($b, 'Old web outage') !== false, 'client with items: the ticket AI block');
    // A client with nothing on their servers gets the public block.
    Capsule::table('tblhosting')->insert(['userid' => 8, 'server' => 99, 'domainstatus' => 'Active']);
    [$b, $own] = IncidentPublic::chatBlock(8);
    check(!$own && strpos($b, 'PUBLISHED INCIDENTS RIGHT NOW') !== false, 'client with nothing on their servers: the public block');

    StatusPageSync::$state = ['enabled' => false, 'url' => 'https://status.example.test'];
    check(IncidentPublic::chatBlock(0) === ['', false] && IncidentPublic::chatBlock(7) === ['', false], 'status page off: nothing');

    // ChatService places the block: client context for client items, otherwise ahead of the public context
    // (before the "OFFICIAL WEBSITE KNOWLEDGE" part that Sahdev Cloud replaces), and never for chit-chat.
    $src = file_get_contents(dirname(__DIR__) . '/lib/ChatService.php');
    $a = strpos($src, '// 3.5 Status page');
    $seg = $a === false ? '' : substr($src, $a, 1200);
    check($seg !== '' && strpos($seg, "if (!\$intent['is_conversational'])") !== false, 'chat: block skipped for chit-chat only');
    check(strpos($seg, "\$clientContext = trim(\$clientContext . \"\\n\\n\" . \$statusBlock);") !== false, 'chat: client items join the client context');
    check(strpos($seg, "\$publicContext = trim(\$statusBlock . \"\\n\\n\" . \$publicContext);") !== false, 'chat: public block leads the public context (before OFFICIAL WEBSITE KNOWLEDGE)');
    check($a > strpos($src, 'ClientChatScopeService::buildPublicScope()') && $a < strpos($src, 'return self::cloudClientReply($cloud'), 'chat: added after the public scope is built, before the request goes out');

    if ($failures) { echo "\nFAIL: $failures check(s) failed\n"; exit(1); }
    echo "\nPASS: live chat status\n";
}
