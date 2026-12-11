<?php
/**
 * Offline regression: a refine round of the ticket panel revises the reply only (AIController::refineReply).
 * - Cloud reply/refine gets the edited draft, the requests in order, the base instruction and the ticket
 *   (left-out replies honoured, no tests or staff notes).
 * - The newest analysis of the ticket keeps its findings, takes the new reply and drops the old score.
 * - No analysis yet, or a Cloud without reply/refine (404): null, so the caller redrafts in full.
 * - Any other Cloud error is an error, never a quiet full redraft.
 * The real AIController on in-memory SQLite; the extractor and Cloud are recording doubles.
 *
 *   php scratch/test_draft_refine_fast.php
 */

namespace SahdevCloud\Lib {
    class TicketDataExtractor
    {
        public static $last;
        public $excludeReplyIds = [];
        public function __construct(int $ticketId, int $adminId) {}
        public function getContext(...$args): array
        {
            self::$last = [$this->excludeReplyIds, $args];
            return ['subject' => 'Site down', 'client_name' => 'Pinal', 'client_email' => 'kept@local.test', 'messages' => [['admin' => false, 'date' => '2026-12-09', 'message' => 'The site shows error 500']]];
        }
    }
}

namespace SahdevCloud\Lib\Cloud {
    class CloudProvider
    {
        public static $calls = [];
        public static $answer = ['status' => 'success', 'reply' => "Hello Pinal, thanks for waiting!\n\nThe site answers 500.", 'tokens_used' => 410, 'execution_time_ms' => 3200, 'provider' => 'openrouter', 'model' => 'm'];
        public static $throw = null;
        public static function required(array $settings): self { return new self(); }
        public static function context(array $c): array { unset($c['client_email']); return $c; }
        public function refine(string $draft, array $requests, string $tone, string $instruction, array $context, bool $full = false, array $findings = []): array
        {
            self::$calls[] = [$draft, $requests, $tone, $instruction, $context, $full, $findings];
            if (self::$throw) { throw self::$throw; }
            return self::$answer;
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

    require_once dirname(__DIR__) . '/lib/AnalysisText.php';
    $src = preg_replace('/^\s*require_once [^\n]*\n/m', '', file_get_contents(dirname(__DIR__) . '/lib/AIController.php'));
    eval('?>' . $src);

    use SahdevCloud\Lib\AIController;
    use SahdevCloud\Lib\Cloud\CloudProvider;
    use SahdevCloud\Lib\TicketDataExtractor;
    use WHMCS\Database\Capsule;

    $s = Capsule::schema();
    foreach (['providers', 'summaries', 'quality_scores', 'canned_responses'] as $t) {
        $s->create('tblsahdevcli_' . $t, function ($b) { $b->increments('id'); });
    }
    $s->create('tblsahdevcli_settings', function ($b) { $b->increments('id'); $b->integer('primary_provider_id')->nullable(); $b->string('tone_default')->nullable(); $b->integer('compliance_mode')->default(0); });
    $s->create('tblsahdevcli_cache', function ($b) { $b->increments('id'); $b->integer('ticket_id'); $b->string('hash_signature'); $b->text('ai_response'); $b->timestamp('created_at')->nullable(); });
    $s->create('tblsahdevcli_rate_limit', function ($b) { $b->integer('admin_id'); $b->integer('requests_count')->default(0); $b->timestamp('last_request_at')->nullable(); });
    $s->create('tblsahdevcli_audit_trail', function ($b) { $b->increments('id'); foreach (['ticket_id', 'admin_id', 'tokens_used', 'execution_time_ms'] as $c) { $b->integer($c)->nullable(); } foreach (['action_type', 'prompt_text', 'response_text', 'provider_used'] as $c) { $b->text($c)->nullable(); } $b->timestamp('created_at')->nullable(); });
    Capsule::table('tblsahdevcli_settings')->insert(['tone_default' => 'Professional']);
    Capsule::table('tblsahdevcli_rate_limit')->insert(['admin_id' => 1, 'requests_count' => 0]); // SQLite cannot run the first-use insert (MySQL can)

    $failures = 0;
    $passes = 0;
    function check($cond, string $label): void
    {
        global $failures, $passes;
        if ($cond) { $passes++; echo "  [PASS] {$label}\n"; } else { $failures++; echo "  [FAIL] {$label}\n"; }
    }

    $ai = new AIController(7, 1);
    $ai->excludeReplyIds = [12];
    $draft = "Hi Pinal,\n\nThe site answers 500.";
    $turns = ['Warmer greeting', 'Keep it short'];

    echo "[1/3] Nothing to build on: the caller redrafts in full...\n";
    check($ai->refineReply($draft, $turns, null, '') === null && CloudProvider::$calls === [], 'no analysis of this ticket yet: null, Cloud not asked');
    Capsule::table('tblsahdevcli_cache')->insert(['ticket_id' => 7, 'hash_signature' => 'a', 'ai_response' => json_encode(['ROOT_CAUSE' => 'old', 'CLIENT_REPLY' => 'old'])]);
    Capsule::table('tblsahdevcli_cache')->insert(['ticket_id' => 7, 'hash_signature' => 'b', 'ai_response' => json_encode(['ROOT_CAUSE' => 'PHP error', 'RISK_LEVEL' => 'High', 'CLIENT_REPLY' => 'Hi Pinal', 'SCORE' => 93, 'CLARITY' => 90, 'REPLY_NOTES' => 'Clear'])]);
    Capsule::table('tblsahdevcli_cache')->insert(['ticket_id' => 8, 'hash_signature' => 'c', 'ai_response' => json_encode(['ROOT_CAUSE' => 'another ticket'])]);
    check($ai->refineReply('  ', $turns, null, '') === null && $ai->refineReply($draft, [], null, '') === null, 'no draft or no request: null');

    echo "\n[2/3] A round: reply only, on the newest analysis...\n";
    $r = $ai->refineReply($draft, $turns, null, 'Mention the error log');
    [$sentDraft, $sentTurns, $tone, $instruction, $context] = CloudProvider::$calls[0];
    check($sentDraft === $draft && $sentTurns === $turns && $tone === 'Professional' && $instruction === 'Mention the error log', 'Cloud gets the edited draft, the requests in order, the default tone and the base instruction');
    check(TicketDataExtractor::$last[0] === [12] && TicketDataExtractor::$last[1] === [false, false, false], 'left-out replies honoured; no tests and no staff notes in a round');
    check(!isset($context['client_email']) && $context['subject'] === 'Site down', 'the ticket context as Cloud validates it');
    $d = $r['data'];
    check($r['status'] === 'success' && $r['refined'] === true && $d['CLIENT_REPLY'] === "Hello Pinal, thanks for waiting!\n\nThe site answers 500.", 'the revised reply comes back');
    check($d['ROOT_CAUSE'] === 'PHP error' && $d['RISK_LEVEL'] === 'High' && !isset($d['SCORE'], $d['CLARITY'], $d['REPLY_NOTES']), 'the newest analysis of this ticket keeps its findings; its score is dropped');
    check($r['tokens_used'] === 410 && $r['execution_time_ms'] === 3200, 'tokens and time for the panel footer');
    check(CloudProvider::$calls[0][5] === false && CloudProvider::$calls[0][6] === ['root_cause' => 'PHP error'], 'short ticket by default, with the findings Sahdev already wrote');
    $audit = Capsule::table('tblsahdevcli_audit_trail')->first();
    check($audit->action_type === 'refine' && strpos($audit->prompt_text, 'Warmer greeting | Keep it short') !== false && (int) Capsule::table('tblsahdevcli_rate_limit')->value('requests_count') === 1, 'audit trail and usage count, as other AI calls');
    check(count(Capsule::table('tblsahdevcli_cache')->get()) === 3, 'nothing new cached: the next round still builds on the same analysis');
    $ai->refineReply($draft, $turns, 'Friendly', '', true);
    check(CloudProvider::$calls[1][2] === 'Friendly' && CloudProvider::$calls[1][5] === true, 'a chosen tone and "Read the whole ticket" are sent');

    // Owner's report 2026-12-09: WHMCS html-encodes $_POST, so the request list arrived as [&quot;...&quot;] and was dropped.
    require_once dirname(__DIR__) . '/lib/DraftRefine.php';
    $posted = htmlspecialchars(json_encode(['database error was affecting https://kwikecom.com/', 'Say "thanks" & sign as Asha']), ENT_QUOTES);
    check(\SahdevCloud\Lib\DraftRefine::turns($posted) === ['database error was affecting https://kwikecom.com/', 'Say "thanks" & sign as Asha'], 'requests survive WHMCS\'s html-encoding of posted values');
    check(\SahdevCloud\Lib\DraftRefine::text('Tom &amp; Ann said &quot;hi&quot;') === 'Tom & Ann said "hi"', 'the posted draft is read as typed');
    $fallback = \SahdevCloud\Lib\DraftRefine::instruction('', 'Hi', ['Warmer greeting', 'Use kwikecom.com, not thedevallp.com']);
    check(strpos($fallback, "EARLIER REQUESTS (already in the draft; keep them):\n1. Warmer greeting") !== false && strpos($fallback, "NEW REQUEST: carry this out in CLIENT_REPLY now, in full:\nUse kwikecom.com, not thedevallp.com") !== false && strpos($fallback, 'corrects a fact') !== false, 'the full-redraft fallback marks the new request apart and lets a corrected fact win');

    echo "\n[3/3] Cloud without reply/refine, and real failures...\n";
    CloudProvider::$throw = new \Exception('Not found', 404);
    check($ai->refineReply($draft, $turns, null, '') === null, 'Cloud answers 404 (older than reply/refine): null, the caller redrafts in full');
    CloudProvider::$throw = new \Exception('Your plan limit is reached.', 402);
    try {
        $ai->refineReply($draft, $turns, null, '');
        check(false, 'other Cloud errors reach staff');
    } catch (\Exception $e) {
        check($e->getMessage() === 'Your plan limit is reached.', 'other Cloud errors reach staff, no quiet full redraft');
    }
    CloudProvider::$throw = null;
    CloudProvider::$answer = ['status' => 'success', 'reply' => '  '];
    check($ai->refineReply($draft, $turns, null, '') === null, 'an empty reply: null, the caller redrafts in full');

    echo "\n" . ($failures === 0 ? "PASS: all {$passes} checks\n" : "FAIL: {$failures} of " . ($passes + $failures) . " checks\n");
    exit($failures === 0 ? 0 : 1);
}
