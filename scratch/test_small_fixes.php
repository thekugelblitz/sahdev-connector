<?php
/**
 * Four small corrections on an in-memory SQLite database; never connects to WHMCS or Cloud.
 * Needs illuminate/database (Sahdev Cloud's vendor/, or set SAHDEV_VENDOR) and pdo_sqlite:
 *
 *   SAHDEV_VENDOR=/path/to/sahdev-cloud/vendor/autoload.php php scratch/test_small_fixes.php
 *
 *  - ClientAi::claim: two chats of one client never answer at once, also when two requests overlap.
 *  - The messages limit: 0 or less no longer sends every reply to the AI, and the Draft refine list shows the same.
 *  - AccountProposals::offer: two different live chats in one offer are refused with a message.
 *  - Bi::monthsOf: a billing cycle in another letter case counts as the same cycle.
 */
namespace SahdevCloud\Lib {
    // offer()'s own checks are tested; the site survey behind them is replaced by a marker.
    class AccountFixes
    {
        public static function plan($domain, $fix, $input, $path, $clientId) { return ['ok' => false, 'message' => 'site check for client ' . $clientId]; }
    }
    class ChatService { public static function assistantName() { return 'Sahdev'; } }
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
    foreach (['ClientAi', 'DraftRefine', 'TicketDataExtractor', 'AccountProposals', 'Bi'] as $c) {
        require_once dirname(__DIR__) . '/lib/' . $c . '.php';
    }

    use Illuminate\Database\Capsule\Manager as DB;
    use SahdevCloud\Lib\AccountProposals;
    use SahdevCloud\Lib\Bi;
    use SahdevCloud\Lib\ClientAi;
    use SahdevCloud\Lib\DraftRefine;
    use SahdevCloud\Lib\TicketDataExtractor;

    $fail = 0;
    function check($ok, $label) { global $fail; echo ($ok ? 'PASS ' : 'FAIL ') . $label . PHP_EOL; if (!$ok) $fail++; }

    // ── One answer at a time per client ──────────────────────────────────────────────────────────────────
    DB::schema()->create(ClientAi::CHATS, function ($t) {
        $t->increments('id'); $t->integer('client_id'); $t->integer('busy_until')->default(0); $t->string('busy_what')->nullable();
    });
    DB::table(ClientAi::CHATS)->insert([['id' => 1, 'client_id' => 7], ['id' => 2, 'client_id' => 7], ['id' => 3, 'client_id' => 8]]);
    ClientAi::$clock = function () { return 1000; };
    $chat = function ($id) { return DB::table(ClientAi::CHATS)->where('id', $id)->first(); };
    $busy = function () { return DB::table(ClientAi::CHATS)->where('client_id', 7)->where('busy_until', '>', 1000)->count(); };

    check(ClientAi::claim($chat(1), 'Thinking') === '' && strpos(ClientAi::claim($chat(2), 'Thinking'), 'another chat') !== false && $busy() === 1, 'in turn: the second chat of a client waits');
    check(ClientAi::claim($chat(3), 'Thinking') === '', 'another client is not held up');

    // The request for chat 2 runs between chat 1's look at the other chats and chat 1's own take.
    DB::table(ClientAi::CHATS)->update(['busy_until' => 0, 'busy_what' => null]);
    $b = $chat(2);
    $second = null;
    DB::connection()->beforeExecuting(function ($sql) use (&$second, $b) {
        if ($second === null && stripos($sql, 'update') === 0) {
            $second = 'running';
            $second = ClientAi::claim($b, 'Thinking');
        }
    });
    $first = ClientAi::claim($chat(1), 'Thinking');
    check($busy() <= 1 && !($first === '' && $second === ''), 'overlapping requests: at most one chat of the client answers (' . $busy() . ' busy)');
    check(($first === '') === ((int) $chat(1)->busy_until > 1000) && ($second === '') === ((int) $chat(2)->busy_until > 1000), 'a chat that was told to wait is not left marked busy');

    // ── The messages limit ───────────────────────────────────────────────────────────────────────────────
    DB::schema()->create('tblsahdevcli_settings', function ($t) {
        $t->increments('id'); $t->integer('max_messages')->default(10); $t->integer('max_attachment_chars')->default(5000); $t->integer('max_images')->default(3);
    });
    DB::schema()->create('tblticketreplies', function ($t) {
        $t->increments('id'); $t->integer('tid'); $t->string('date'); $t->string('admin')->default(''); $t->string('name')->default(''); $t->text('message');
    });
    DB::table('tblsahdevcli_settings')->insert(['id' => 1]);
    for ($i = 1; $i <= 15; $i++) {
        DB::table('tblticketreplies')->insert(['tid' => 1, 'date' => '2026-12-01 10:' . sprintf('%02d', $i) . ':00', 'name' => 'Client', 'message' => 'reply number ' . $i]);
    }
    $ticket = (object) ['id' => 1, 'date' => '2026-12-01 09:00:00', 'message' => 'first message'];
    $counts = function ($limit) use ($ticket) {
        DB::table('tblsahdevcli_settings')->update(['max_messages' => $limit]);
        $listed = count(array_filter(DraftRefine::messages(1), function ($m) { return $m['sent_by_default']; }));
        $x = new TicketDataExtractor(1);
        $m = new ReflectionMethod($x, 'extractMessages');
        $m->setAccessible(true);

        return [$listed, count($m->invoke($x, $ticket)) - 1]; // minus the ticket's first message
    };
    check($counts(10) === [9, 9] && $counts(5) === [4, 4] && $counts(1) === [0, 0], 'a limit of 10, 5 or 1 sends 9, 4 or 0 replies, and the Draft refine list marks the same');
    check($counts(0) === [0, 0] && $counts(-3) === [0, 0], 'a limit of 0 or less counts as 1: no reply is sent, not all 15');

    // ── Two live chats in one offer ──────────────────────────────────────────────────────────────────────
    DB::schema()->create('tblsahdevcli_chat_sessions', function ($t) { $t->increments('id'); $t->string('session_uuid'); $t->integer('client_id'); });
    list($a, $b2, $c) = ['chat_' . str_repeat('a', 32), 'chat_' . str_repeat('b', 32), 'chat_' . str_repeat('c', 32)];
    DB::table('tblsahdevcli_chat_sessions')->insert([['session_uuid' => $a, 'client_id' => 7], ['session_uuid' => $b2, 'client_id' => 7], ['session_uuid' => $c, 'client_id' => 9]]);
    $offer = function ($where, $live) {
        return AccountProposals::offer('example.test', 'https', [], '', $where, 1, ['chat' => $live, 'client_id' => 7])['message'];
    };
    check($offer('https://x.test/chat?c=' . $a, $b2) === 'Two different live chats were named. Choose one live chat, or put a ticket in the ticket box.', 'a chat in the ticket box plus another chosen chat is refused');
    check(strpos($offer($c, $b2), 'Two different live chats') === 0, 'also when the chat in the ticket box is another client\'s');
    check($offer($a, '') === 'site check for client 7' && $offer($a, $a) === 'site check for client 7' && $offer('', $b2) === 'site check for client 7', 'one chat, typed or chosen or both, goes on as before');

    // ── Billing cycle letter case ────────────────────────────────────────────────────────────────────────
    check(Bi::monthsOf('Annually') === 12 && Bi::monthsOf('annually') === 12 && Bi::monthsOf('SEMI-ANNUALLY') === 6 && Bi::monthsOf(' monthly ') === 1, 'a billing cycle in another letter case is the same cycle');
    check(Bi::monthsOf('Free Account') === 0 && Bi::monthsOf('One Time') === 0 && Bi::monthsOf('') === 0, 'cycles without months stay 0');

    echo $fail ? "\nFAIL: {$fail} check(s) failed\n" : "\nPASS: small fixes\n";
    exit($fail ? 1 : 0);
}
