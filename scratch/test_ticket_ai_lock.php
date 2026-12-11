<?php
/**
 * Offline regression: one AI reply run per ticket at a time (AIController::cloudAnalysis).
 * - A second request for the same ticket waits for the running one (GET_LOCK with a wait) and is told to
 *   try again if it is still running, without a second paid Cloud call.
 * - The lock is per ticket and per WHMCS database, and given back on success and on a Cloud error.
 * - Open-context drafts (no ticket) take no lock.
 * The real AIController and DiagnosticLock on in-memory SQLite (GET_LOCK/RELEASE_LOCK as recording
 * functions); Cloud is a recording double.
 *
 *   php scratch/test_ticket_ai_lock.php
 */

namespace SahdevCloud\Lib\Cloud {
    class CloudProvider
    {
        public static $analyzed = 0;
        public static $throw = null;
        public static function required(array $settings): self { return new self(); }
        public static function context(array $c): array { return $c; }
        public function payload(array $fields): array { return ['hash_signature' => 'h-' . $fields['tone']]; }
        public function analyze(array $fields): array
        {
            self::$analyzed++;
            if (self::$throw) { throw self::$throw; }
            return ['data' => ['CLIENT_REPLY' => 'Hello'], 'hash_signature' => 'h-' . $fields['tone']];
        }
    }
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

    require dirname(__DIR__) . '/lib/DiagnosticLock.php';
    require_once dirname(__DIR__) . '/lib/AnalysisText.php';
    $src = preg_replace('/^\s*require_once [^\n]*\n/m', '', file_get_contents(dirname(__DIR__) . '/lib/AIController.php'));
    eval('?>' . $src);

    use SahdevCloud\Lib\AIController;
    use SahdevCloud\Lib\Cloud\CloudProvider;
    use WHMCS\Database\Capsule;

    $s = Capsule::schema();
    $s->create('tblsahdevcli_settings', function ($b) { $b->increments('id'); $b->string('tone_default')->nullable(); });
    $s->create('tblsahdevcli_cache', function ($b) { $b->increments('id'); $b->integer('ticket_id'); $b->string('hash_signature'); $b->text('ai_response'); $b->timestamp('created_at')->nullable(); });
    Capsule::table('tblsahdevcli_settings')->insert(['tone_default' => 'Professional']);
    $s->create('tblsahdevcli_rate_limit', function ($b) { $b->integer('admin_id'); $b->integer('requests_count')->default(0); $b->timestamp('last_request_at')->nullable(); });
    $s->create('tblsahdevcli_audit_trail', function ($b) { $b->increments('id'); foreach (['ticket_id', 'admin_id', 'tokens_used', 'execution_time_ms'] as $c) { $b->integer($c)->nullable(); } foreach (['action_type', 'prompt_text', 'response_text', 'provider_used'] as $c) { $b->text($c)->nullable(); } $b->timestamp('created_at')->nullable(); });
    $s->create('tblsahdevcli_logs', function ($b) { $b->increments('id'); foreach (['ticket_id', 'admin_id', 'token_usage', 'execution_time_ms'] as $c) { $b->integer($c)->nullable(); } foreach (['request_payload', 'response_payload'] as $c) { $b->text($c)->nullable(); } $b->timestamp('created_at')->nullable(); });
    Capsule::table('tblsahdevcli_rate_limit')->insert(['admin_id' => 1, 'requests_count' => 0]); // SQLite cannot run the first-use insert (MySQL can)

    // Advisory locks as recording SQLite functions: $busy names a lock another request holds.
    $locks = [];
    $busy = null;
    $pdo = Capsule::connection()->getPdo();
    $pdo->sqliteCreateFunction('GET_LOCK', function ($name, $wait) use (&$locks, &$busy) { $locks[] = ['get', $name, (int) $wait]; return $name === $busy ? 0 : 1; });
    $pdo->sqliteCreateFunction('RELEASE_LOCK', function ($name) use (&$locks) { $locks[] = ['release', $name]; return 1; });

    $failures = 0;
    $passes = 0;
    function check($cond, string $label): void
    {
        global $failures, $passes;
        if ($cond) { $passes++; echo "  [PASS] {$label}\n"; } else { $failures++; echo "  [FAIL] {$label}\n"; }
    }

    $run = function (int $ticketId, string $mode = 'reply', bool $skipCache = false) {
        $ai = new AIController($ticketId, 1);
        $m = new ReflectionMethod(AIController::class, 'cloudAnalysis');
        $m->setAccessible(true);
        $fields = ['mode' => $mode, 'tone' => 'Professional', 'custom_instruction' => '', 'intent' => 'AUTO', 'context' => [], '_summary_used' => false, '_raw_context' => []];
        return $m->invoke($ai, new CloudProvider(), $fields, $skipCache, 'analysis');
    };
    $name = function (int $ticketId) { return 'sdv5:' . substr(hash('sha256', Capsule::connection()->getDatabaseName() . '|ticket-ai:' . $ticketId), 0, 54); };

    echo "[1/3] A cached reply: lock taken with a wait, given back, no Cloud call...\n";
    Capsule::table('tblsahdevcli_cache')->insert(['ticket_id' => 7, 'hash_signature' => 'h-Professional', 'ai_response' => '{"CLIENT_REPLY":"Cached"}']);
    $r = $run(7);
    check(($r['cached'] ?? false) === true && CloudProvider::$analyzed === 0, 'cache hit answered without a Cloud analysis');
    check($locks === [['get', $name(7), 300], ['release', $name(7)]], 'ticket lock waited for up to 300 s and was given back: ' . json_encode($locks));

    echo "[2/3] The same ticket is busy elsewhere: no second paid call...\n";
    $locks = [];
    $busy = $name(7);
    try {
        $run(7, 'reply', true);
        check(false, 'a busy ticket refuses a second run');
    } catch (\Exception $e) {
        check(strpos($e->getMessage(), 'still writing a reply for this ticket') !== false && CloudProvider::$analyzed === 0, 'a busy ticket refuses a second run: ' . $e->getMessage());
    }
    check(count(array_filter($locks, function ($l) { return $l[0] === 'release'; })) === 0, 'a lock never taken is not given back');
    $locks = [];
    $r = $run(8, 'reply', true);
    check(CloudProvider::$analyzed === 1 && $r['data']['CLIENT_REPLY'] === 'Hello' && $locks[0][1] === $name(8), 'another ticket runs meanwhile');
    $busy = null;

    echo "[3/3] A Cloud error gives the lock back; open-context drafts take none...\n";
    $locks = [];
    CloudProvider::$throw = new \Exception('Cloud down');
    try { $run(9, 'reply', true); } catch (\Exception $e) { }
    CloudProvider::$throw = null;
    check(end($locks) === ['release', $name(9)], 'lock given back after a Cloud error');
    $locks = [];
    $run(0, 'open_context', true);
    check($locks === [], 'open-context draft (no ticket) takes no lock');
    check($name(7) !== 'sdv5:' . substr(hash('sha256', 'ticket-ai:7'), 0, 54), 'lock names carry the WHMCS database, so two installs on one MySQL server never share them');

    echo "\n" . ($failures === 0 ? "PASS: all {$passes} checks\n" : "FAIL: {$failures} of " . ($passes + $failures) . " checks\n");
    exit($failures === 0 ? 0 : 1);
}
