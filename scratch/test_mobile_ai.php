<?php
/**
 * Offline regression: the staff app's AI works like the WHMCS panels.
 * Tickets (MobileTicketAi): AIController::getAnalysis with the panel's reply kinds (tblsahdevcli_intents),
 * tones, dive intensity, toggles, provider choice and Regenerate with further instructions; the old
 * app's field names still map; rewrite and score go to the panel's methods; a failure is an error,
 * never a made-up reply. Live chat (MobileApiService::generateAiSuggestion): the Live Console's
 * co-pilot draft (ChatService::suggestCoPilotReply), not the AI agent's own reply, and errors as errors.
 * AIController, ChatService and the helpers are recording doubles; the settings and intents tables are
 * real SQL on in-memory SQLite through illuminate/database (as test_incident_center.php).
 *
 *   php scratch/test_mobile_ai.php
 */

namespace SahdevCloud\Lib {
    class AIController
    {
        public static $calls = [];
        public static $answer = ['status' => 'success', 'data' => []];
        public static $throw = null;
        public $diagnosticMethod = '';
        public $excludeReplyIds = [];
        private $ticketId;
        public function __construct(int $ticketId, int $adminId) { $this->ticketId = $ticketId; self::$calls[] = ['new', $ticketId, $adminId]; }
        public function getAnalysis(...$args)
        {
            if (self::$throw) { throw self::$throw; }
            self::$calls[] = ['getAnalysis', $args, $this->diagnosticMethod, $this->excludeReplyIds];
            return self::$answer;
        }
        public static $refined = null; // null: no reply-only round (no analysis yet, or an older Cloud)
        public function refineReply(string $draft, array $turns, ?string $tone, string $instruction)
        {
            self::$calls[] = ['refineReply', $draft, $turns, $tone, $instruction, $this->excludeReplyIds, func_get_args()[4] ?? false];
            return self::$refined;
        }
        public function rewriteReply(string $draft, string $tone, string $instruction)
        {
            self::$calls[] = ['rewriteReply', $draft, $tone, $instruction];
            return ['status' => 'success', 'reply' => 'Polished: ' . $draft];
        }
        public function scoreReply(string $text, bool $ai)
        {
            self::$calls[] = ['scoreReply', $text, $ai];
            return ['status' => 'success', 'data' => ['SCORE' => 88]];
        }
    }
    class AdminPreferences
    {
        public static function mergeEffectiveOverride(?int $post, int $adminId, array $settings): ?int { return $post ?? 7; }
    }
    class DiagnosticWorkflow
    {
        public const METHODS = ['rules' => 'Fast rules', 'rules_ai' => 'AI check', 'ai' => 'AI decides'];
    }
    class DisplayText
    {
        public static function plain($v): string { return trim(strip_tags((string) $v)); }
    }
    class ModuleLogger
    {
        public static $errors = [];
        public static function error(string $s, string $m, ?int $t = null): void { self::$errors[] = $m; }
        public static function warning(...$a) {}
        public static function debug(...$a) {}
        public static function log(...$a) {}
    }
    class PermissionService
    {
        const PERM_TOOLS_EXECUTE = 'tools_execute';
        const PERM_TICKET_AI = 'ticket_ai';
        const PERM_CLIENT_CHAT_MANAGE = 'client_chat_manage';
        const PERM_SERVER_ACCESS = 'server_access';
        const PERM_OPS_EXECUTE = 'ops_execute';
        public static $granted = [];
        public static function hasPermission(int $adminId, string $perm): bool { return !empty(self::$granted[$perm]); }
    }
    class ProviderPicker
    {
        public static function listActiveProvidersForRouting(): array { return [['id' => 3, 'name' => 'GPT-4o mini'], ['id' => 4, 'name' => 'Gemini Flash']]; }
    }
    class SchemaManager {}
    class ChatService
    {
        public static $answer = ['success' => true, 'draft' => 'Hi Rohit, I have checked your invoice and the payment is showing now.'];
        public static $calls = [];
        public static function suggestCoPilotReply(int $sessionId, int $adminId): array { self::$calls[] = [$sessionId, $adminId]; return self::$answer; }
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

    $root = dirname(__DIR__);
    foreach (['AnalysisText', 'DraftRefine', 'ContextText', 'ConversationMemory', 'ContextEngine', 'TicketDataExtractor', 'MobileTicketAi', 'MobileApiService'] as $file) {
        $src = preg_replace('/^\s*require_once [^\n]*\n/m', '', file_get_contents($root . "/lib/{$file}.php"));
        eval('?>' . $src);
    }

    use SahdevCloud\Lib\AIController;
    use SahdevCloud\Lib\ChatService;
    use SahdevCloud\Lib\MobileApiService;
    use SahdevCloud\Lib\MobileTicketAi as Ai;
    use SahdevCloud\Lib\PermissionService;
    use WHMCS\Database\Capsule;

    $failures = 0;
    $passes = 0;
    function check($cond, string $label): void
    {
        global $failures, $passes;
        if ($cond) { $passes++; echo "  [PASS] {$label}\n"; } else { $failures++; echo "  [FAIL] {$label}\n"; }
    }
    function lastAnalysis(): array
    {
        foreach (array_reverse(AIController::$calls) as $c) {
            if ($c[0] === 'getAnalysis') { return $c; }
        }
        return ['', [], ''];
    }

    $s = Capsule::schema();
    $s->create('tblsahdevcli_settings', function ($t) { $t->increments('id'); $t->string('tone_default')->default('Professional'); $t->integer('max_messages')->default(3); });
    $s->create('tblticketreplies', function ($t) { $t->increments('id'); $t->integer('tid'); $t->string('date'); $t->string('admin')->default(''); $t->string('name')->default(''); $t->text('message'); });
    Capsule::table('tblticketreplies')->insert([
        ['tid' => 48213, 'date' => '2026-12-01 10:00:00', 'admin' => '', 'name' => 'Rohit', 'message' => '<p>Paid by UPI &amp; still unpaid</p>'],
        ['tid' => 48213, 'date' => '2026-12-01 11:00:00', 'admin' => 'Asha', 'name' => '', 'message' => 'Checking it now'],
        ['tid' => 48213, 'date' => '2026-12-02 09:00:00', 'admin' => '', 'name' => 'Rohit', 'message' => 'Any update?'],
        ['tid' => 999, 'date' => '2026-12-02 09:00:00', 'admin' => '', 'name' => 'Other', 'message' => 'another ticket'],
    ]);
    $s->create('tblsahdevcli_intents', function ($t) { $t->increments('id'); $t->string('intent_key'); $t->string('label'); $t->integer('is_active')->default(1); $t->integer('sort_order')->default(0); });
    Capsule::table('tblsahdevcli_settings')->insert(['tone_default' => 'Friendly']);
    Capsule::table('tblsahdevcli_intents')->insert([
        ['intent_key' => 'AUTO', 'label' => 'Auto (AI decides)', 'is_active' => 1, 'sort_order' => 1],
        ['intent_key' => 'RESOLVE', 'label' => '<b>Resolve</b> the issue', 'is_active' => 1, 'sort_order' => 2],
        ['intent_key' => 'ASK_INFO', 'label' => 'Ask for more info', 'is_active' => 1, 'sort_order' => 3],
        ['intent_key' => 'OLD', 'label' => 'Switched off', 'is_active' => 0, 'sort_order' => 4],
    ]);

    echo "[1/5] The panel's options...\n";
    $o = Ai::options(1);
    check(array_column($o['intents'], 'key') === ['AUTO', 'RESOLVE', 'ASK_INFO'] && $o['intents'][1]['label'] === 'Resolve the issue', 'reply kinds from tblsahdevcli_intents: active only, in order, labels as plain text');
    check($o['tones'] === ['Professional', 'Technical', 'Friendly', 'Strict', 'Custom'] && $o['defaults']['tone'] === 'Friendly' && $o['defaults']['intent'] === 'AUTO', "the panel's tones; the admin's default tone and the first reply kind");
    check($o['defaults']['use_summary'] === true && $o['defaults']['include_tools'] === true && $o['defaults']['include_admin_notes'] === false && $o['defaults']['include_history'] === false && $o['defaults']['intensity'] === 3, "the panel's default toggles and intensity");
    check(count($o['providers']) === 2 && $o['methods'] === [], 'providers listed; no test methods without the tools permission');
    PermissionService::$granted = ['tools_execute' => true];
    check(array_column(Ai::options(1)['methods'], 'key') === ['rules', 'rules_ai', 'ai'], 'test methods offered with the tools permission');

    echo "\n[2/5] A draft goes through AIController::getAnalysis with the panel's arguments...\n";
    AIController::$answer = ['status' => 'success', 'cached' => false, 'data' => [
        'ROOT_CAUSE' => 'Payment not matched', 'INTERNAL_ACTION_PLAN' => 'Match UPI ref 4471', 'CLIENT_REPLY' => 'Hi Rohit, the payment is now applied.',
        'REPLY_NOTES' => 'Confirm the UPI reference', 'RISK_LEVEL' => 'Low', 'SCORE' => '91', 'CLARITY' => 9, 'COMPLETENESS' => 8, 'RESPONSIBILITY' => 9, 'TONE_SCORE' => 10,
    ]];
    $r = Ai::handle(1, ['ticket_id' => 48213, 'tone' => 'Technical', 'intent' => 'resolve', 'intensity' => '5', 'instruction' => 'Mention the UPI ref', 'use_summary' => '1', 'include_tools' => '1', 'include_admin_notes' => '1', 'include_history' => '1', 'technical_context' => 'ERR 500', 'provider_id' => '4', 'diagnostic_method' => 'rules']);
    [, $a, $method] = lastAnalysis();
    check($r['status'] === 'success' && $r['client_reply'] === 'Hi Rohit, the payment is now applied.' && $r['root_cause'] === 'Payment not matched' && $r['reply_notes'] === 'Confirm the UPI reference' && $r['risk_level'] === 'Low', 'the panel\'s result: cause, plan, reply, notes and risk');
    check($r['score'] === 91 && $r['score_details'] === ['clarity' => 9, 'completeness' => 8, 'responsibility' => 9, 'tone' => 10], 'score and its parts');
    check($a[0] === 'Technical' && $a[4] === 'RESOLVE', 'tone as chosen; reply kind matched to its WHMCS key (any case)');
    check(strpos($a[1], 'Mention the UPI ref') === 0 && strpos($a[1], 'DIVE INTENSITY RULE: The admin has requested an intensity level of 5/5. Maximum Intensity') !== false, 'instruction plus the panel\'s words for intensity 5');
    check($a[2] === true && $method === 'rules', 'a test method runs (with the tools permission) and skips the cache, as the panel');
    check($a[5] === true && $a[6] === true && $a[7] === 'ERR 500' && $a[8] === 4 && $a[9] === true && $a[10] === true, 'summary, past tickets, technical details, chosen provider, server checks and staff notes reach getAnalysis');

    echo "\n[3/5] Regenerate with further instructions, and the old app's fields...\n";
    Ai::handle(1, ['ticket_id' => 48213, 'tone' => 'Friendly', 'refine' => 'Shorter, and ask for the transaction screenshot']);
    [, $a] = lastAnalysis();
    check($a[2] === true && strpos($a[1], "NEW REQUEST: carry this out in CLIENT_REPLY now, in full:\nShorter, and ask for the transaction screenshot") !== false && strpos($a[1], 'EARLIER REQUESTS') === false && strpos($a[1], 'check that the new request is plainly visible') !== false && strpos($a[1], 'CURRENT DRAFT') === false, 'app 2.2.9 "Change the draft": skips the cache and passes the one change, no draft');
    Ai::handle(1, ['ticket_id' => 48213, 'instruction' => 'Mention the UPI ref', 'refine_draft' => "Hi Rohit,\n\nPayment applied.", 'refine_turns' => json_encode(['Warmer greeting', '<b>Drop</b> the old DNS steps']), 'refine' => 'Sign as Asha', 'exclude_messages' => '1, 2,x,-4']);
    [, $a, , $excluded] = lastAnalysis();
    check($a[2] === true && strpos($a[1], 'Mention the UPI ref') === 0 && strpos($a[1], "=== CURRENT DRAFT ===\nHi Rohit,\n\nPayment applied.\n=== END OF CURRENT DRAFT ===") !== false, 'a round: the edited draft after the instruction, cache skipped');
    check(strpos($a[1], "EARLIER REQUESTS (already in the draft; keep them):\n1. Warmer greeting\n2. Drop the old DNS steps\nNEW REQUEST: carry this out in CLIENT_REPLY now, in full:\nSign as Asha") !== false, 'every request so far, oldest first, as plain text; the old "refine" field is the new one');
    check($excluded === [1, 2], 'left-out replies reach AIController (positive ids only)');
    $calls = count(AIController::$calls);
    AIController::$refined = ['status' => 'success', 'data' => ['ROOT_CAUSE' => 'Unpaid', 'CLIENT_REPLY' => "Hello Rohit!\n\nPayment applied."], 'refined' => true];
    $r = Ai::handle(1, ['ticket_id' => 48213, 'tone' => 'Friendly', 'instruction' => 'Mention the UPI ref', 'refine_draft' => "Hi Rohit,\n\nPayment applied.", 'refine_turns' => json_encode(['Warmer greeting']), 'exclude_messages' => '2', 'refine_full' => '1']);
    $new = array_slice(AIController::$calls, $calls);
    check($new[1][0] === 'refineReply' && $new[1][1] === "Hi Rohit,\n\nPayment applied." && $new[1][2] === ['Warmer greeting'] && $new[1][3] === 'Friendly' && $new[1][4] === 'Mention the UPI ref' && $new[1][5] === [2] && $new[1][6] === true, 'a round with a draft asks for the reply only: draft, requests, tone, the plain instruction, left-out replies, "Read the whole ticket"');
    check(count($new) === 2 && $r['client_reply'] === "Hello Rohit!\n\nPayment applied." && $r['root_cause'] === 'Unpaid' && $r['score'] === null, 'the reply-only answer is the result, no full redraft; no stale score');
    AIController::$refined = null;
    $turns = \SahdevCloud\Lib\DraftRefine::turns(array_merge(array_map('strval', range(1, 12)), [str_repeat('a', 700), 5, '  ']));
    check(count($turns) === 10 && $turns[0] === '4' && mb_strlen($turns[9]) === 501 && \SahdevCloud\Lib\DraftRefine::turns('not json') === [], 'requests capped: the last 10, 500 chars each; bad input is no request');
    $m = Ai::options(1, 48213)['messages'];
    check(array_column($m, 'id') === [3, 2, 1] && $m[2]['snippet'] === 'Paid by UPI & still unpaid' && $m[1]['admin'] === true && $m[1]['author'] === 'Asha' && $m[0]['author'] === 'Rohit', "options list the ticket's replies newest first, as plain text, with who wrote them");
    check(array_column($m, 'sent_by_default') === [true, true, false] && Ai::options(1)['messages'] === [], 'replies past max_messages are marked as not sent; no ticket, no list');
    $x = new \SahdevCloud\Lib\TicketDataExtractor(48213, 1);
    (function () { $this->maxMessages = 3; })->call($x);
    $extract = function ($ticket) { return $this->extractMessages($ticket); };
    $ticket = (object) ['id' => 48213, 'date' => '2026-11-30 09:00:00', 'message' => 'Invoice still unpaid'];
    $texts = function ($msgs) { return array_column($msgs, 'message'); };
    check($texts($extract->call($x, $ticket)) === ['Invoice still unpaid', 'Checking it now', 'Any update?'], 'the extractor: original message plus the newest replies that fit');
    $x->excludeReplyIds = [3];
    check($texts($extract->call($x, $ticket)) === ['Invoice still unpaid', 'Paid by UPI &amp; still unpaid', 'Checking it now'], 'a left-out reply is skipped and an older one fills its place; the original always stays');
    PermissionService::$granted = [];
    Ai::handle(1, ['ticket_id' => 48213, 'tone' => 'Empathetic', 'intent' => 'solution', 'custom_instruction' => 'old field', 'feed_summary' => '0', 'include_notes' => '1', 'include_tools' => '0', 'diagnostic_method' => 'rules']);
    [, $a, $method] = lastAnalysis();
    check($a[0] === null && $a[4] === 'AUTO', 'an unknown tone uses the admin\'s default; an unknown reply kind the first one');
    check($a[1] === 'old field' && $a[5] === false && $a[10] === true && $a[9] === false && $a[2] === false && $method === '', 'the old app\'s custom_instruction, feed_summary and include_notes still map; no test method without tools');
    check($a[8] === 7, 'no provider chosen: the admin\'s saved choice (AdminPreferences)');

    echo "\n[4/5] Failures are errors, never a made-up reply...\n";
    AIController::$answer = ['status' => 'success', 'data' => ['ROOT_CAUSE' => 'x', 'CLIENT_REPLY' => '  ']];
    $r = Ai::handle(1, ['ticket_id' => 1]);
    check($r['status'] === 'error' && !isset($r['client_reply']), 'an answer without a reply is an error');
    // 2026-12-11: Gemini 2.5 Flash-Lite answered with only the scorer JSON, which showed as the draft.
    AIController::$answer = ['status' => 'success', 'data' => ['ROOT_CAUSE' => '', 'CLIENT_REPLY' => "{\n  \"SCORE\": 95,\n  \"CLARITY\": 100,\n  \"REPLY_NOTES\": \"My response confirms understanding.\"\n}"]];
    $r = Ai::handle(1, ['ticket_id' => 1]);
    check($r['status'] === 'error' && !isset($r['client_reply']), 'a model\'s scorer JSON is never shown as the draft');
    // A reply or plan sent as a list showed as "Array".
    AIController::$answer = ['status' => 'success', 'data' => ['ROOT_CAUSE' => ['PHP version'], 'INTERNAL_ACTION_PLAN' => ['Confirm', 'Close'], 'CLIENT_REPLY' => ['Hello Ana,', 'Glad it works.'], 'REPLY_NOTES' => ['Clear']]];
    $r = Ai::handle(1, ['ticket_id' => 1]);
    check($r['status'] === 'success' && $r['client_reply'] === "Hello Ana,\n\nGlad it works." && $r['internal_action_plan'] === "1. Confirm\n2. Close" && $r['root_cause'] === 'PHP version' && strpos(json_encode($r), 'Array') === false, 'lists become text, never "Array"');
    AIController::$answer = ['status' => 'success', 'data' => ['CLIENT_REPLY' => "```json\n{\"CLIENT_REPLY\": \"Hi Ana\", \"SCORE\": 80}\n```"]];
    check(Ai::handle(1, ['ticket_id' => 1])['client_reply'] === 'Hi Ana', 'a reply wrapped in JSON is unwrapped');
    AIController::$throw = new \RuntimeException('Sahdev Cloud is not connected. Add the license in Sahdev Cloud settings.');
    $r = Ai::handle(1, ['ticket_id' => 1]);
    check($r['status'] === 'error' && strpos($r['message'], 'Sahdev Cloud is not connected') === 0 && !isset($r['client_reply']), 'a Cloud failure comes back as an error with its reason');
    AIController::$throw = null;
    AIController::$answer = ['status' => 'error', 'message' => 'Rate limit reached. Try again in a minute.'];
    check(Ai::handle(1, ['ticket_id' => 1])['message'] === 'Rate limit reached. Try again in a minute.', 'the panel\'s own error message passes through');
    $src = file_get_contents($root . '/lib/MobileApiService.php');
    check(strpos($src, 'Thank you for reaching out') === false && strpos($src, 'Thank you for holding') === false && strpos($src, 'I am reviewing your request') === false, 'no canned fallback replies left in MobileApiService');
    $r = Ai::handle(1, ['ticket_id' => 9, 'rewrite_draft' => 'paid now', 'tone' => 'Strict', 'instruction' => 'be brief']);
    $c = end(AIController::$calls);
    check($r['client_reply'] === 'Polished: paid now' && $c[0] === 'rewriteReply' && $c[2] === 'Strict' && $c[3] === 'be brief', 'polish goes to the panel\'s rewriteReply');
    $r = Ai::handle(1, ['ticket_id' => 9, 'score_draft' => '1', 'reply_text' => 'Hello']);
    check($r['status'] === 'success' && $r['score']['SCORE'] === 88, 'score goes to the panel\'s scoreReply');

    echo "\n[5/5] Live chat: the Live Console's co-pilot draft for the staff member...\n";
    $r = MobileApiService::generateAiSuggestion(12, 3);
    check($r === ['status' => 'success', 'suggestion' => 'Hi Rohit, I have checked your invoice and the payment is showing now.'] && ChatService::$calls[0] === [12, 3], 'suggestCoPilotReply for the session, as the paired admin');
    ChatService::$answer = ['success' => false, 'error' => 'No active AI Provider configured.'];
    check(MobileApiService::generateAiSuggestion(12, 3) === ['status' => 'error', 'message' => 'No active AI Provider configured.'], 'its error comes back as an error, with no stand-in text');

    echo "\n" . ($failures === 0 ? "PASS: all {$passes} checks\n" : "FAIL: {$failures} of " . ($passes + $failures) . " checks\n");
    exit($failures === 0 ? 0 : 1);
}
