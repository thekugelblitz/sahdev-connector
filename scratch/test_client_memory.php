<?php
/**
 * Offline regression: Context Engine 4 client memory (ClientMemory, ClientMemoryPage and their use in
 * ConversationMemory::summarize, ContextEngine::ticket and the live chat).
 *
 * The memory only grows: repeats are counted, changes replace, what staff removed or corrected is not learned
 * again. Nothing private (mood score, spending, type, habits, moments, staff-only text) is ever part of what a
 * client-facing request carries. With Engine 4 off nothing is learned and requests stay as they were.
 *
 * In-memory SQLite through illuminate/database, as test_context_engine.php. Sahdev Cloud is a double.
 *
 *   SAHDEV_VENDOR=<illuminate>/vendor/autoload.php php scratch/test_client_memory.php
 */

namespace SahdevCloud\Lib {
    class ModuleLogger
    {
        public static $lines = [];
        public static function info(...$a): void { self::$lines[] = $a; }
        public static function debug(...$a): void { self::$lines[] = $a; }
        public static function warning(...$a): void { self::$lines[] = $a; }
        public static function error(...$a): void { self::$lines[] = $a; }
    }
    class DiagnosticLock
    {
        public static function acquire(string $k, bool $onError = false, int $wait = 0): bool { return true; }
        public static function release(string $k): void {}
    }
    class ClientAi { const CHATS = 'tblsahdevcli_client_ai_chats'; const MESSAGES = 'tblsahdevcli_client_ai_messages'; }
    class FixAgent { public static function redact(string $t): string { return str_replace('hunter-fake', '[hidden]', $t); } }
    class AutopilotDrafts { public static function body(string $m): ?string { return strpos($m, 'DRAFT ') === 0 ? substr($m, 6) : null; } }
    class DraftRefine { public static function repeats(int $id): array { return []; } }
    class TicketDataExtractor { public static function scrubPII(string $t, $s = null): string { return str_replace('asha@example.com', '[EMAIL]', $t); } }
    class PermissionService
    {
        const PERM_CLIENT_MEMORY = 'client_memory';
        public static function hasPermission(int $adminId, string $p): bool { return $adminId === 1 && $p === 'client_memory'; }
    }
}

namespace SahdevCloud\Lib\Cloud {
    class CloudProvider
    {
        public static $calls = [];
        public static $answer = [];
        public static $wait = 0;
        public static function current() { return new self(); }
        public static function context(array $c): array { return $c; }
        public function summarize(array $context, int $timeout = 0): array
        {
            self::$calls[] = $context;
            self::$wait = $timeout;
            if (self::$answer instanceof \Closure) {
                return (self::$answer)($context) + ['status' => 'success', 'summary' => ''];
            }

            return self::$answer + ['status' => 'success', 'summary' => "Problem: mail down.\nOutcome: not resolved, waiting for staff"];
        }
    }
}

namespace SahdevCloud\Lib {
    class ChatService { public static function safeStorageText(string $t): string { return str_replace(html_entity_decode('&#128545;'), '&#128545;', $t); } }
}

namespace {
    define('WHMCS', true);
    date_default_timezone_set('UTC');
    error_reporting(E_ALL & ~E_DEPRECATED);
    require getenv('SAHDEV_VENDOR') ?: dirname(__DIR__) . '/vendor/autoload.php';

    use Illuminate\Database\Capsule\Manager as Capsule;
    use SahdevCloud\Lib\ClientMemory as M;
    use SahdevCloud\Lib\ClientMemoryPage as Page;
    use SahdevCloud\Lib\ClientProfiler as Profiler;
    use SahdevCloud\Lib\Cloud\CloudProvider as Cloud;
    use SahdevCloud\Lib\ContextEngine;
    use SahdevCloud\Lib\ConversationMemory;

    $db = new Capsule();
    $db->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
    $db->setAsGlobal();
    class_alias(Capsule::class, 'WHMCS\Database\Capsule');
    set_error_handler(function ($level, $message, $file, $line) { if (error_reporting() & $level) { throw new ErrorException($message, 0, $level, $file, $line); } return true; });
    foreach (['ContextText', 'ConversationMemory', 'ClientMemory', 'ContextEngine', 'ClientProfiler', 'ChatAgentProfile', 'ClientMemoryDetails', 'ClientMemoryPage'] as $file) {
        // Without their own require lines, which would load the real classes over the doubles. __DIR__ is lib/.
        $src = preg_replace('/^\s*require_once [^\n]*\n/m', '', file_get_contents(dirname(__DIR__) . "/lib/{$file}.php"));
        eval('?>' . str_replace('dirname(__DIR__)', var_export(dirname(__DIR__), true), $src));
    }

    $checks = 0;
    $failed = 0;
    function check(string $what, $ok, $got = null): void
    {
        global $checks, $failed;
        $checks++;
        if (!$ok) {
            $failed++;
        }
        echo '  [' . ($ok ? 'PASS' : 'FAIL') . '] ' . $what . ($ok ? '' : ' - got ' . json_encode($got)) . "\n";
    }
    function ago(int $minutes): string { return date('Y-m-d H:i:s', time() - $minutes * 60); }
    function items(string $state = 'active', int $client = 7): array
    {
        return Capsule::table(M::TABLE)->where('client_id', $client)->where('state', $state)->where('kind', '<>', 'mood')->orderBy('id')->pluck('text', 'id')->all();
    }
    function texts(array $items): string { return json_encode($items); }

    // ------------------------------------------------------------------ schema and data
    $s = Capsule::schema();
    $s->create('tblsahdevcli_settings', function ($t) {
        $t->increments('id'); $t->string('context_engine', 8)->default('v2'); $t->boolean('client_memory')->default(1); $t->integer('context_memory_days')->default(30);
        $t->integer('context_memory_keep_days')->default(90); $t->string('context_memory_scope', 16)->default('account');
    });
    Capsule::table('tblsahdevcli_settings')->insert(['id' => 1]);
    $s->create('tblclients', function ($t) { $t->increments('id'); foreach (['firstname', 'lastname', 'companyname', 'email'] as $c) $t->string($c)->default(''); $t->string('status')->default('Active'); $t->date('datecreated')->nullable(); $t->integer('currency')->default(1); });
    $s->create('tbladmins', function ($t) { $t->increments('id'); $t->string('firstname'); $t->string('lastname'); });
    $s->create('tblcurrencies', function ($t) { $t->increments('id'); $t->string('prefix'); $t->string('suffix'); $t->float('rate'); });
    $s->create('tblaccounts', function ($t) { $t->increments('id'); $t->integer('userid'); $t->dateTime('date'); $t->float('amountin')->default(0); $t->float('amountout')->default(0); });
    $s->create('tblinvoices', function ($t) { $t->increments('id'); $t->integer('userid'); $t->string('status'); $t->float('total'); $t->date('duedate'); $t->dateTime('datepaid')->nullable(); });
    $s->create('tblproducts', function ($t) { $t->increments('id'); $t->string('name'); $t->string('type')->default('hostingaccount'); });
    $s->create('tblhosting', function ($t) { $t->increments('id'); $t->integer('userid'); $t->integer('packageid'); $t->string('domainstatus'); $t->string('domain')->default(''); $t->float('amount')->default(0); $t->string('billingcycle')->default('Monthly'); $t->string('nextduedate')->default('0000-00-00'); $t->string('regdate')->default('0000-00-00'); });
    $s->create('tbladdons', function ($t) { $t->increments('id'); $t->string('name'); });
    $s->create('tblhostingaddons', function ($t) { $t->increments('id'); $t->integer('hostingid'); $t->integer('addonid')->default(0); $t->string('name')->default(''); $t->string('status')->default('Active'); });
    $s->create('tbldomains', function ($t) { $t->increments('id'); $t->integer('userid'); $t->string('status'); $t->string('domain')->default(''); $t->string('expirydate')->default('0000-00-00'); $t->float('recurringamount')->default(0); $t->string('donotrenew')->default(''); });
    $s->create('tblcancelrequests', function ($t) { $t->increments('id'); $t->integer('relid'); });
    $s->create('tbltickets', function ($t) {
        $t->increments('id'); $t->string('tid'); $t->integer('userid'); $t->integer('contactid')->default(0); $t->string('title'); $t->text('message'); $t->string('status');
        $t->string('admin')->default(''); $t->string('name')->default(''); $t->string('email')->default(''); $t->dateTime('lastreply'); $t->dateTime('date');
    });
    $s->create('tblticketreplies', function ($t) {
        $t->increments('id'); $t->integer('tid'); $t->integer('userid')->default(0); $t->integer('contactid')->default(0); $t->string('name')->default(''); $t->string('email')->default('');
        $t->string('admin')->default(''); $t->text('message'); $t->dateTime('date'); $t->integer('rating')->default(0);
    });
    $s->create('tblsahdevcli_chat_sessions', function ($t) {
        $t->increments('id'); $t->string('session_uuid')->default(''); $t->string('session_type')->default('client_livechat'); $t->integer('client_id')->default(0);
        $t->string('status')->default('active'); $t->string('title')->nullable(); $t->text('metadata_json')->nullable(); $t->timestamp('last_message_at')->nullable(); $t->timestamps();
    });
    $s->create('tblsahdevcli_chat_messages', function ($t) {
        $t->increments('id'); $t->integer('session_id'); $t->string('sender_type'); $t->integer('sender_id')->default(0); $t->string('sender_name')->nullable();
        $t->text('message_text')->nullable(); $t->tinyInteger('is_deleted')->default(0); $t->tinyInteger('is_silent')->default(0); $t->timestamp('created_at')->nullable();
    });
    ConversationMemory::ensureSchema();
    M::ensureSchema();
    M::ensureSchema(); // twice, as every upgrade does

    Capsule::table('tbladmins')->insert(['id' => 1, 'firstname' => 'Priya', 'lastname' => 'Staff']);
    Capsule::table('tblcurrencies')->insert(['id' => 1, 'prefix' => '$', 'suffix' => ' USD', 'rate' => 1]);
    Capsule::table('tblclients')->insert([['id' => 7, 'firstname' => 'Asha', 'lastname' => 'Example', 'datecreated' => date('Y-m-d', time() - 500 * 86400)],
        ['id' => 8, 'firstname' => 'Ravi', 'lastname' => 'Other', 'datecreated' => date('Y-m-d', time() - 10 * 86400)]]);
    function ticket(int $id, int $client, string $title, string $message, int $minutes, string $status = 'Open'): void
    {
        Capsule::table('tbltickets')->insert(['id' => $id, 'tid' => 'ABC-' . $id, 'userid' => $client, 'title' => $title, 'message' => $message, 'status' => $status, 'date' => ago($minutes + 60), 'lastreply' => ago($minutes)]);
        Capsule::table('tblticketreplies')->insert([['tid' => $id, 'admin' => 'Priya', 'message' => 'We are checking.', 'date' => ago($minutes + 30)], ['tid' => $id, 'admin' => '', 'message' => 'Any news?', 'date' => ago($minutes)]]);
    }
    /** One quiet conversation summarized with this answer; returns the request Cloud got. */
    function teach(string $type, int $id, array $answer): array
    {
        Cloud::$answer = $answer;
        Cloud::$calls = [];
        $row = $type === 'ticket' ? ConversationMemory::refreshTicket($id) : ConversationMemory::refreshChat($id);
        ConversationMemory::summarize($row);

        return Cloud::$calls[0] ?? [];
    }
    function learned(string $kind, string $text, array $more = []): array { return $more + ['kind' => $kind, 'text' => $text, 'source' => '', 'same_as' => null, 'replaces' => null]; }

    echo "Learning\n";
    ticket(100, 7, 'Mailbox stopped', 'My mailbox sales stopped receiving mail.', 60);
    ticket(200, 8, 'Hello', 'A question.', 60);
    $req = teach('ticket', 100, ['learned' => [learned('style', 'Wants short, numbered steps'), learned('business', 'Runs an online shop'), learned('habit', 'Pays by bank transfer'),
        learned('promise', 'Staff promised a call back on Friday'), learned('moment', 'Was very happy with the fast move'), learned('like', 'one item too many')],
        'moods' => [['source' => '', 'score' => 8, 'advice' => 'Own the delay first and be brief']]]);
    check('a memory request asks to learn and lists what is known', $req['learn'] === true && $req['known'] === [], $req);
    check('at most 5 items are learned from one conversation', count(items()) === 5, items());
    $row = Capsule::table(M::TABLE)->where('kind', 'style')->first();
    check('an item keeps its source and date', $row->source_type === 'ticket' && (int) $row->source_id === 100 && $row->first_seen_at === (string) Capsule::table(ConversationMemory::TABLE)->where('source_id', 100)->value('ended_at'), $row);
    check('the note itself is saved as before', strpos((string) ConversationMemory::row('ticket', 100)->summary, 'Problem: mail down.') === 0);
    $ids = array_flip(items());
    teach('ticket', 200, ['learned' => [learned('like', 'Likes phone calls')], 'moods' => []]);
    $other = (int) array_search('Likes phone calls', items('active', 8), true);

    Capsule::table('tblticketreplies')->insert(['tid' => 100, 'admin' => '', 'message' => 'Password: hunter-example and thanks', 'date' => ago(20)]);
    Capsule::table('tbltickets')->where('id', 100)->update(['lastreply' => ago(20)]);
    $req = teach('ticket', 100, ['learned' => [
        learned('style', '', ['same_as' => $ids['Wants short, numbered steps']]),
        learned('moment', 'Staff called back as promised', ['replaces' => $ids['Staff promised a call back on Friday']]),
        learned('style', '', ['same_as' => $other]), // another client's id
        learned('business', 'Runs an online shop.'),  // the same in other words
        learned('person', 'Tom, password: hunter-example, is their developer', ['replaces' => $other]),
    ], 'moods' => [['source' => '', 'score' => 9, 'advice' => 'Be brief']]]);
    check('known items are sent with their ids', in_array(['id' => $ids['Runs an online shop'], 'kind' => 'business', 'text' => 'Runs an online shop'], $req['known'], false), $req['known']);
    check('an item seen again is counted, not repeated', (int) Capsule::table(M::TABLE)->where('id', $ids['Wants short, numbered steps'])->value('seen_count') === 2
        && (int) Capsule::table(M::TABLE)->where('id', $ids['Runs an online shop'])->value('seen_count') === 2 && count(array_keys(items(), 'Runs an online shop.')) === 0, items());
    check('a kept promise is replaced and stays in the history', items('replaced') === [$ids['Staff promised a call back on Friday'] => 'Staff promised a call back on Friday'], items('replaced'));
    check('ids of another client change nothing', items('active', 8) === [$other => 'Likes phone calls'] && (int) Capsule::table(M::TABLE)->where('id', $other)->value('seen_count') === 1);
    check('no password is kept', strpos(texts(items()), 'hunter-example') === false && strpos(texts(items()), '[hidden]') !== false, items());
    check('the mood is a list with times', Capsule::table(M::TABLE)->where('client_id', 7)->where('kind', 'mood')->pluck('score')->map('intval')->all() === [8, 9]);
    check('the profile holds the mood now', (int) M::profile(7)->mood_now === 9);

    $before = items();
    Capsule::table('tblticketreplies')->insert(['tid' => 100, 'admin' => '', 'message' => 'ok', 'date' => ago(18)]);
    Capsule::table('tbltickets')->where('id', 100)->update(['lastreply' => ago(18)]);
    teach('ticket', 100, ['learned' => [], 'moods' => [], 'learn_ok' => false, 'summary' => "Problem: mail down.\nOutcome: not resolved"]);
    check('a broken learning part saves the note and learns nothing', items() === $before && strpos((string) ConversationMemory::row('ticket', 100)->summary, 'Outcome: not resolved') !== false);
    foreach ([['learned' => 'text', 'moods' => 5], ['learned' => [null, 7, ['kind' => []]], 'moods' => [null]]] as $bad) {
        @M::learn(7, $bad, ['ticket:100' => ['at' => ago(1), 'person' => '']]);
    }
    check('nonsense from the AI is ignored', items() === $before, items());

    echo "What the AI that answers clients gets\n";
    $private = ['Pays by bank transfer', 'Was very happy', 'called back as promised', 'at_risk', 'At risk', '"score"', '$', 'mood', 'STAFF SECRET'];
    M::add(7, 'note', 'STAFF SECRET one', false, 1);
    M::add(7, 'business', 'STAFF SECRET two', true, 1);
    M::add(7, 'person', 'Write to asha@example.com first', false, 1);
    M::numbers(7, true);
    $ai = M::forAi(7, 'ticket', 100, 'Mailbox stopped', false, true);
    $leaks = array_filter($private, function ($p) use ($ai) { return strpos(texts($ai), $p) !== false; });
    check('nothing private is in it', !$leaks, [$leaks, $ai]);
    check('only the kinds Cloud accepts', !array_diff(array_column($ai, 'kind'), ['tone', 'style', 'like', 'dislike', 'business', 'person', 'promise', 'carry_on', 'conversation']), array_column($ai, 'kind'));
    check('an unhappy client is answered with the advice only', $ai[0] === ['kind' => 'tone', 'text' => 'Be brief', 'always' => true], $ai[0]);
    check('what staff wrote for the AI is used, without personal data when that is hidden', strpos(texts($ai), 'Write to [EMAIL] first') !== false, $ai);
    check('style is always sent', in_array(['kind' => 'style', 'text' => 'Wants short, numbered steps', 'always' => true], $ai, true), $ai);
    Capsule::table(M::TABLE)->where('id', $ids['Runs an online shop'])->update(['last_seen_at' => ago(400 * 1440)]);
    check('an item not seen for a year is not sent', strpos(texts(M::forAi(7, 'ticket', 100, '')), 'Runs an online shop') === false);
    check('staff still see it', strpos(texts(M::view(7)), 'Runs an online shop') !== false);

    echo "Carry on\n";
    Capsule::table('tblsahdevcli_chat_sessions')->insert(['id' => 5, 'client_id' => 7, 'status' => 'closed', 'title' => 'Chat', 'created_at' => ago(30), 'last_message_at' => ago(12)]);
    Capsule::table('tblsahdevcli_chat_messages')->insert([['session_id' => 5, 'sender_type' => 'user', 'message_text' => 'Invoice download gives a blank page', 'created_at' => ago(14)],
        ['session_id' => 5, 'sender_type' => 'admin', 'message_text' => 'Please try another browser', 'created_at' => ago(12)]]);
    ticket(101, 7, 'Invoice download blank page', 'The invoice download still gives a blank page.', 1);
    $carry = function (array $ai) { return array_values(array_filter($ai, function ($i) { return $i['kind'] === 'carry_on'; })); };
    $c = $carry(M::forAi(7, 'ticket', 101, "Invoice download blank page\nThe invoice download still gives a blank page."));
    check('a ticket on the same matter carries on from the chat', count($c) === 1 && strpos($c[0]['label'], 'Live chat') === 0 && strpos($c[0]['label'], '12 minutes ago') !== false && strpos($c[0]['text'], 'another browser') !== false, $c);
    check('a ticket on something else does not', !$carry(M::forAi(7, 'ticket', 101, 'Please move my domain to another registrar')));
    Capsule::table('tblsahdevcli_chat_sessions')->insert(['id' => 6, 'client_id' => 7, 'status' => 'active', 'title' => 'Chat', 'created_at' => ago(0), 'last_message_at' => ago(0)]);
    Capsule::table('tblsahdevcli_chat_messages')->insert(['session_id' => 6, 'sender_type' => 'user', 'message_text' => 'hi', 'created_at' => ago(0)]);
    ContextEngine::reset();
    check('a first "hi" in live chat carries on from the last open matter', strpos($carry(ContextEngine::chatMemory(6, 7, true, 'hi'))[0]['label'] ?? '', 'Ticket #ABC-101') === 0, ContextEngine::chatMemory(6, 7, true, 'hi'));
    Capsule::table('tblsahdevcli_chat_messages')->insert(['session_id' => 6, 'sender_type' => 'user', 'message_text' => 'thanks', 'created_at' => ago(0)]);
    check('a later "thanks" does not start it again', !$carry(ContextEngine::chatMemory(6, 7, true, 'thanks')));
    Capsule::table(ConversationMemory::TABLE)->where('source_type', 'chat')->where('source_id', 5)->update(['summary' => "Problem: blank page.\nOutcome: resolved, another browser worked", 'summary_upto' => 99]);
    check('a solved conversation is not carried on', !$carry(M::forAi(7, 'ticket', 101, 'Invoice download blank page')));
    check('a guest gets nothing', ContextEngine::chatMemory(6, 0, false, 'hello') === []);

    echo "The engines\n";
    $ticket = Capsule::table('tbltickets')->where('id', 101)->first();
    $context = ['subject' => 'Invoice download blank page', 'services_summary' => 'Service: Starter', 'messages' => [['admin' => false, 'rid' => 0, 'date' => ago(61), 'message' => 'The invoice download still gives a blank page.']]];
    $four = ContextEngine::ticket($context, $ticket, []);
    check('Engine 4 sends the items on their own, not as text too', !empty($four['client_memory']) && strpos($four['services_summary'], 'CUSTOMER MEMORY') === false, $four);
    Capsule::table('tblsahdevcli_settings')->update(['client_memory' => 0]);
    ContextEngine::reset();
    $three = ContextEngine::ticket($context, $ticket, []);
    check('Engines 2 and 3 send the text as before', !isset($three['client_memory']) && strpos($three['services_summary'], 'CUSTOMER MEMORY') !== false, $three);
    $before = items();
    Capsule::table('tblticketreplies')->insert(['tid' => 100, 'admin' => '', 'message' => 'again', 'date' => ago(17)]);
    Capsule::table('tbltickets')->where('id', 100)->update(['lastreply' => ago(17)]);
    $req = teach('ticket', 100, ['learned' => [learned('like', 'Must not be learned')]]);
    check('with Engine 4 off nothing is asked or learned, and nothing is lost', !isset($req['learn']) && items() === $before && ContextEngine::chatMemory(6, 7, false, 'x') === [], $req);
    Capsule::table('tblsahdevcli_settings')->update(['client_memory' => 1]);
    ContextEngine::reset();

    echo "Staff\n";
    $edit = $ids['Pays by bank transfer'];
    check('a correction replaces the old text', M::edit(7, $edit, 'Pays by card', 1) === '' && in_array('Pays by card', items(), true) && isset(items('replaced')[$edit]));
    check('another client\'s item cannot be changed', M::edit(7, $other, 'x', 1) !== '' && M::remove(7, $other) !== '' && items('active', 8) === [$other => 'Likes phone calls']);
    $gone = (int) array_search('Was very happy with the fast move', items(), true);
    M::remove(7, $gone);
    M::learn(7, ['learned' => [learned('moment', 'Was very happy with the fast move.'), learned('habit', 'Pays by bank transfer')]], ['ticket:100' => ['at' => ago(1), 'person' => '']]);
    check('what staff removed or corrected is not learned again', !in_array('Was very happy with the fast move.', items(), true) && !in_array('Pays by bank transfer', items(), true), items());
    $mine = (int) array_search('Pays by card', items(), true);
    M::learn(7, ['learned' => [learned('habit', 'Now pays yearly by cheque', ['replaces' => $mine])]], ['ticket:100' => ['at' => ago(1), 'person' => '']], ['known' => [$mine]]);
    check('the AI never replaces what staff wrote', isset(items()[$mine]));
    $r = Page::ajax(['op' => 'pause', 'client_id' => 7, 'paused' => 1], 1);
    check('the panel answers with the client as it is now', $r['status'] === 'success' && $r['client']['paused'] === true && $r['client']['name'] === 'Asha Example' && $r['client']['mood'] !== '', $r);
    check('a paused client teaches nothing', M::learnContext(ConversationMemory::row('ticket', 100)) === []);
    Page::ajax(['op' => 'pause', 'client_id' => 7], 1);
    M::add(7, 'promise', 'Send the invoice copy', false, 1);
    M::remove(7, (int) array_search('Send the invoice copy', items(), true));
    check('the timeline keeps a promise that was kept', strpos(json_encode(M::view(7)['timeline']), 'Open promises: Send the invoice copy (done)') !== false, M::view(7)['timeline']);
    check('an unknown operation is refused', Page::ajax(['op' => 'drop', 'client_id' => 7], 1)['status'] === 'error' && Page::ajax(['op' => 'view', 'client_id' => 999], 1)['status'] === 'error');
    check('only a role with the permission may use it', Page::mayUse(1) && !Page::mayUse(2) && !Page::mayUse(0));
    $_GET = ['q' => 'Asha'];
    $html = Page::render('addonmodules.php?module=sahdevcloud&amp;action=client_memory');
    check('the page finds a client by name', strpos($html, 'Asha Example') !== false && strpos($html, 'Ravi') === false, $html);
    $_GET = ['q' => '<script>'];
    check('the page escapes the search', strpos(Page::render('x'), '"><script>') === false);
    $_GET = [];

    echo "Only the same person\n";
    Capsule::table('tblsahdevcli_settings')->update(['context_memory_scope' => 'contact']);
    ConversationMemory::flush();
    Capsule::table(M::TABLE)->where('client_id', 7)->where('admin_id', 0)->update(['person' => 'c55']);
    $ai = M::forAi(7, 'ticket', 101, 'x');
    check('another contact\'s items are not used, what staff wrote is', strpos(texts($ai), 'Wants short, numbered steps') === false && strpos(texts($ai), 'asha@example.com') !== false, $ai);
    Capsule::table('tblsahdevcli_settings')->update(['context_memory_scope' => 'account']);
    ConversationMemory::flush();

    echo "Numbers\n";
    Capsule::table('tblaccounts')->insert([['userid' => 7, 'date' => ago(1440 * 10), 'amountin' => 120, 'amountout' => 0], ['userid' => 7, 'date' => ago(1440 * 400), 'amountin' => 50, 'amountout' => 0], ['userid' => 7, 'date' => ago(1440 * 5), 'amountin' => 0, 'amountout' => 20]]);
    Capsule::table('tblinvoices')->insert([['userid' => 7, 'status' => 'Paid', 'total' => 10, 'duedate' => '2026-06-10', 'datepaid' => '2026-06-07 15:00:00'], ['userid' => 7, 'status' => 'Paid', 'total' => 10, 'duedate' => '2026-07-10', 'datepaid' => '2026-07-09 09:00:00']]);
    Capsule::table('tblproducts')->insert([['id' => 1, 'name' => 'Starter', 'type' => 'hostingaccount'], ['id' => 2, 'name' => 'Reseller S', 'type' => 'reselleraccount']]);
    Capsule::table('tblhosting')->insert([['id' => 1, 'userid' => 7, 'packageid' => 1, 'domainstatus' => 'Active'], ['id' => 2, 'userid' => 7, 'packageid' => 1, 'domainstatus' => 'Active'], ['id' => 3, 'userid' => 8, 'packageid' => 2, 'domainstatus' => 'Active']]);
    $n = M::numbers(7, true);
    check('money, payment days and services', (float) $n['paid'] === 150.0 && (float) $n['paid_year'] === 100.0 && $n['pay_days'] === -2 && $n['services'] === 2 && $n['products'] === ['Starter' => 2], $n);
    M::numbers(8, true);
    check('types follow fixed rules', M::profile(7)->type === 'at_risk' && M::profile(8)->type === 'reseller', [M::profile(7)->type, M::profile(8)->type]);
    Capsule::table(M::PROFILES)->where('client_id', 7)->update(['mood_now' => 3, 'mood_trend' => '']);
    M::numbers(7, true);
    check('a content client of 500 days is regular', M::profile(7)->type === 'regular', M::profile(7)->type);
    Capsule::schema()->drop('tblcancelrequests');
    check('a table this WHMCS lacks loses only its own number', (float) M::numbers(7, true)['paid'] === 150.0);
    Capsule::table(M::PROFILES)->update(['numbers_at' => ago(3000)]);
    check('the cron works the numbers out again', M::cron()['numbers'] === 2 && M::cron()['numbers'] === 0);

    echo "Forgetting\n";
    Capsule::table('tbltickets')->where('id', 100)->delete();
    M::forgetTicket(100);
    check('a deleted ticket takes what only it taught, not what staff wrote', !in_array('Wants short, numbered steps', items(), true) && in_array('Pays by card', items(), true), items());
    M::forget(7);
    check('Forget deletes everything', items() === [] && items('replaced') === [] && items('removed') === [] && Capsule::table(M::TABLE)->where('client_id', 7)->count() === 0);
    check('older conversations do not teach it again', M::learnContext(ConversationMemory::row('ticket', 101)) === []);
    check('other clients keep theirs', items('active', 8) === [$other => 'Likes phone calls']);
    Capsule::table('tblclients')->where('id', 8)->delete();
    M::purge();
    check('a client deleted without the hook is cleaned up', Capsule::table(M::TABLE)->count() === 0 && M::profile(8) === null);
    M::forgetClient(7);
    check('a deleted client leaves nothing', M::profile(7) === null);

    echo "Full profile\n";
    $s->table('tblclients', function ($t) { $t->text('notes')->nullable(); });
    $s->create('tblticketnotes', function ($t) { $t->increments('id'); $t->integer('ticketid'); $t->string('admin')->default(''); $t->dateTime('date'); $t->text('message'); });
    $s->create('tblsahdevcli_client_ai_chats', function ($t) {
        $t->increments('id'); $t->integer('client_id'); $t->integer('user_id')->default(0); $t->string('title')->default('New chat'); $t->string('status')->default('active');
        $t->integer('learned_upto')->default(0); $t->integer('created_at'); $t->integer('updated_at');
    });
    $s->create('tblsahdevcli_client_ai_messages', function ($t) { $t->increments('id'); $t->integer('chat_id'); $t->string('role'); $t->text('text'); $t->integer('created_at'); });
    /** Two years of history for a client: 8 tickets (one with 470 KB), a live chat, an assistant chat, a deleted one, staff notes. Every message has its own mark. */
    function history(int $client): array
    {
        $day = 1440;
        $marks = [];
        $mark = function () use (&$marks, $client) { $marks[] = $m = 'mark-' . $client . '-' . count($marks) . '-end'; return $m; };
        Capsule::table('tblclients')->insert(['id' => $client, 'firstname' => 'Mira', 'lastname' => 'Test', 'datecreated' => date('Y-m-d', time() - 800 * 86400), 'notes' => 'Private: always pays late']);
        for ($i = 0; $i < 8; $i++) {
            $at = (700 - $i * 80) * $day;
            // Two tickets of the same second: neither may be skipped.
            $id = Capsule::table('tbltickets')->insertGetId(['tid' => 'P-' . $client . $i, 'userid' => $client, 'contactid' => $i % 2 ? 5 : 0, 'title' => 'Ticket ' . $i, 'message' => $mark(), 'status' => 'Closed',
                'date' => date('Y-m-d H:i:s', 1700000000 - ($i === 1 ? 700 : 700 - $i) * 86400), 'lastreply' => ago($at)]);
            for ($r = 0; $r < ($i === 3 ? 120 : 2); $r++) {
                Capsule::table('tblticketreplies')->insert(['tid' => $id, 'admin' => $r % 2 ? '' : 'Priya', 'message' => $mark() . ($i === 3 ? str_repeat(' lamp', 780) : ''), 'date' => ago($at)]);
            }
            Capsule::table('tblticketnotes')->insert([['ticketid' => $id, 'admin' => 'Priya', 'date' => ago($at), 'message' => 'SECRETNOTE ' . $i], ['ticketid' => $id, 'admin' => '', 'date' => ago($at), 'message' => 'DRAFT Dear client']]);
        }
        $chat = Capsule::table('tblsahdevcli_chat_sessions')->insertGetId(['client_id' => $client, 'status' => 'closed', 'title' => 'Chat', 'created_at' => date('Y-m-d H:i:s', 1700000000 - 695 * 86400 + 60), 'last_message_at' => ago(500 * $day)]);
        Capsule::table('tblsahdevcli_chat_messages')->insert(['session_id' => $chat, 'sender_type' => 'user', 'message_text' => $mark(), 'created_at' => ago(500 * $day)]);
        foreach (['active', 'deleted'] as $status) {
            $ai = Capsule::table('tblsahdevcli_client_ai_chats')->insertGetId(['client_id' => $client, 'user_id' => 3, 'title' => 'AI', 'status' => $status, 'created_at' => time() - 7200, 'updated_at' => time() - 3600]);
            Capsule::table('tblsahdevcli_client_ai_messages')->insert([['chat_id' => $ai, 'role' => 'user', 'text' => ($status === 'active' ? $mark() : 'DELETEDCHAT') . ' hunter-fake', 'created_at' => time() - 7200],
                ['chat_id' => $ai, 'role' => 'activity', 'text' => 'TOOLRUN', 'created_at' => time() - 7100]]);
        }

        return $marks;
    }
    /** Every mark once, in the order it was read. */
    function marksRead(): array
    {
        $out = [];
        foreach (Cloud::$calls as $c) {
            preg_match_all('/mark-\d+-\d+-end/', json_encode($c['messages']), $m);
            $out = array_merge($out, $m[0]);
        }

        return $out;
    }
    function sourcesRead(): array
    {
        $out = [];
        foreach (Cloud::$calls as $c) {
            foreach ($c['messages'] as $m) {
                if (preg_match('/^\[SOURCE ((ticket|chat|client_ai|notes):\d+) (\d{4}-\d\d-\d\d)\]/', $m['message'], $x)) $out[] = [$x[2], $x[3], $x[1]];
            }
        }

        return $out;
    }
    function size(array $call): int { return array_sum(array_map(function ($m) { return strlen($m['message']) + 40; }, $call['messages'])); }
    $marks = history(20);
    $count = Profiler::count([20, 20, 999]);
    check('the count comes first: one client, 8 tickets, 1 chat and 1 assistant chat', $count['clients'] === 1 && $count['conversations'] === 10 && $count['requests'] >= 4 && $count['requests'] <= 6, $count);
    Cloud::$calls = [];
    Cloud::$answer = function ($c) {
        preg_match_all('/\[SOURCE (\S+) /', implode(' ', array_column($c['messages'], 'message')), $all);
        $m = [1 => end($all[1])];
        $staff = strpos($m[1], 'notes:') === 0;
        return ['learned' => [learned($staff ? 'person' : 'style', ($staff ? 'Has a brother in ' : 'Likes ') . $m[1], ['source' => $m[1]])], 'moods' => [['source' => $m[1], 'score' => 4, 'advice' => 'Be brief']]];
    };
    check('it does not start by itself', !Profiler::step() && !Cloud::$calls);
    check('staff start it', Profiler::start([20], 1) === 1 && Profiler::start([20], 1) === 0 && Profiler::state(20)['state'] === 'on' && Profiler::state(20)['total'] === 10, Profiler::state(20));
    Profiler::step(20);
    Profiler::stop(20);
    check('stopped, nothing more is read', !Profiler::step(20) && !Profiler::step() && count(Cloud::$calls) === 1 && Profiler::state(20)['state'] === 'stopped');
    $good = Cloud::$answer;
    Cloud::$answer = function () { throw new \Exception('Your workspace has no credits left.'); };
    Profiler::start([20], 1);
    $before = count(Cloud::$calls);
    for ($i = 0; $i < 5; $i++) Profiler::step(20);
    $tries = array_splice(Cloud::$calls, $before);
    check('after three failures it stops and says why', count($tries) === 3 && Profiler::state(20)['state'] === 'stopped' && Profiler::state(20)['error'] === 'Your workspace has no credits left.', [count($tries), Profiler::state(20)]);
    check('a failed part is tried smaller', size($tries[2]) < size($tries[0]) / 2, array_map('size', $tries));
    check('a part is long and gets the time for it', size($tries[0]) > 150000 && Cloud::$wait === 180, [size($tries[0]), Cloud::$wait]);
    Cloud::$answer = $good;
    Profiler::start([20], 1);
    for ($i = 0; $i < 30 && Profiler::state(20)['state'] === 'on'; $i++) Profiler::step();
    check('it goes on to the end', Profiler::state(20)['state'] === '' && Profiler::state(20)['done'] === 10 && Profiler::state(20)['at'] !== '' && Profiler::state(20)['by'] === 'Priya Staff', Profiler::state(20));
    check('every message is read once', count(marksRead()) === count($marks) && !array_diff($marks, marksRead()), [count($marks), count(marksRead()), array_values(array_diff($marks, marksRead()))]);
    $read = array_values(array_filter(sourcesRead(), function ($r) { return $r[0] !== 'notes'; }));
    $dates = array_column($read, 1);
    $sorted = $dates;
    sort($sorted);
    check('oldest first over tickets and chats', $dates === $sorted && array_unique(array_column($read, 0)) == [0 => 'ticket', array_search('chat', array_column($read, 0), true) => 'chat', count($read) - 1 => 'client_ai'], $read);
    check('no part is larger than Cloud reads', max(array_map('size', Cloud::$calls)) < 215000, array_map('size', Cloud::$calls));
    check('the count was right', abs(count(Cloud::$calls) - $count['requests']) <= 1, [count(Cloud::$calls), $count]);
    $all = json_encode(Cloud::$calls);
    check('deleted chats, tool runs, drafts and secrets stay out', !preg_match('/DELETEDCHAT|TOOLRUN|Dear client|hunter-fake/', $all));
    $open = array_filter(Cloud::$calls, function ($c) { return strpos($c['messages'][0]['message'], '[SOURCE notes:') !== 0; });
    $staff = array_diff_key(Cloud::$calls, $open);
    check('staff notes and money have their own part', !preg_match('/SECRETNOTE|pays late|Paid in|Pays/', json_encode($open)) && preg_match_all('/SECRETNOTE/', json_encode($staff)) === 8 && strpos(json_encode($staff), 'pays late') !== false
        && strpos(json_encode($staff), 'Paid in total') !== false, [count($open), count($staff)]);
    check('what notes teach is staff only', (int) Capsule::table(M::TABLE)->where('client_id', 20)->where('kind', 'person')->value('staff_only') === 1
        && strpos(json_encode(M::forAi(20, 'ticket', 0, 'brother', true)), 'brother') === false && strpos(json_encode(M::forAi(20, 'ticket', 0, 'likes', true)), 'Likes ') !== false, M::forAi(20, 'ticket', 0, 'brother', true));
    check('staff items are never shown to an open part', strpos(json_encode(array_column($open, 'known')), 'brother') === false);
    M::learn(20, ['learned' => [learned('habit', 'Pays late every winter')]], ['notes:0' => ['at' => ago(5), 'person' => '']], ['staff_only' => true]);
    M::purge();
    check('cleaning up keeps what the notes on the client taught', in_array('Pays late every winter', items('active', 20), true), items('active', 20));

    echo "While Cloud is answering\n";
    ticket(900, 9, 'First', 'Please call me.', 60);
    ticket(901, 9, 'Second', 'Hello again.', 60);
    Capsule::table('tblclients')->insert(['id' => 9, 'firstname' => 'Mina', 'lastname' => 'Example', 'datecreated' => date('Y-m-d', time() - 86400)]);
    $late = ['summary' => 'A note.', 'learned' => [learned('style', 'Too late')], 'moods' => [['source' => '', 'score' => 9, 'advice' => 'x']]];
    $rows9 = function () { return Capsule::table(M::TABLE)->where('client_id', 9)->count(); };
    teach('ticket', 900, ['learned' => [learned('style', 'Wants a call')], 'moods' => []] + $late);
    check('a summary teaches', items('active', 9) !== []);
    $race = function (callable $press) use ($late) {
        Cloud::$answer = function () use ($press, $late) { $press(); return $late; };
        Capsule::table('tblticketreplies')->insert(['tid' => 901, 'admin' => '', 'message' => 'More ' . uniqid(), 'date' => ago(50)]);
        ConversationMemory::summarize(ConversationMemory::refreshTicket(901));
    };
    $race(function () { M::pause(9, true); });
    check('Pause pressed meanwhile: not learned', !in_array('Too late', items('active', 9), true), items('active', 9));
    M::pause(9, false);
    $race(function () { M::forget(9); sleep(1); });
    check('Forget pressed meanwhile: nothing comes back', $rows9() === 0, items('active', 9));
    check('and the note written then counts as from before it', M::beforeForget(9, (string) ConversationMemory::row('ticket', 901)->summary_at));
    Capsule::table(M::PROFILES)->where('client_id', 9)->update(['forgot_at' => null]);
    $race(function () { Capsule::table('tbltickets')->where('id', 901)->delete(); M::forgetTicket(901); });
    check('ticket deleted meanwhile: nothing comes back', $rows9() === 0, items('active', 9));
    ticket(902, 9, 'Third', 'x', 60);
    check('one deleted ticket of a part does not stop the others', M::learn(9, ['learned' => [learned('like', 'From the deleted one', ['source' => 'ticket:901']), learned('like', 'From the other', ['source' => 'ticket:902'])], 'moods' => [['source' => 'ticket:901', 'score' => 9, 'advice' => '']]],
        ['ticket:901' => ['at' => ago(5), 'person' => ''], 'ticket:902' => ['at' => ago(5), 'person' => '']]) === 1 && $rows9() === 1, items('active', 9));
    M::forgetClient(9);
    Capsule::table('tblclients')->where('id', 9)->delete();
    check('client deleted meanwhile: nothing comes back', M::learn(9, $late, ['ticket:902' => ['at' => ago(5), 'person' => '']]) === -1 && $rows9() === 0);
    Capsule::table('tblclients')->insert(['id' => 9, 'firstname' => 'Mina', 'lastname' => 'Example', 'datecreated' => date('Y-m-d', time() - 86400)]);

    echo "Old notes after Forget\n";
    teach('ticket', 902, ['summary' => 'Secretly loves blue widgets.', 'learned' => [], 'moods' => []]);
    Capsule::table(ConversationMemory::TABLE)->where('source_id', 902)->update(['summary_at' => ago(30)]);
    $reopen = function () { Capsule::table('tblticketreplies')->insert(['tid' => 902, 'admin' => '', 'message' => 'New words ' . uniqid(), 'date' => ago(20)]); };
    $reopen();
    check('the earlier note is sent on', strpos(texts(teach('ticket', 902, $late)), 'EARLIER SUMMARY') !== false);
    Capsule::table(ConversationMemory::TABLE)->where('source_id', 902)->update(['summary' => 'Secretly loves blue widgets.', 'summary_at' => ago(30)]);
    M::forget(9);
    $reopen();
    check('a note from before Forget is not', strpos(texts(teach('ticket', 902, $late)), 'blue widgets') === false);

    echo "Which item, whose item\n";
    M::forgetClient(9);
    $at = ['ticket:902' => ['at' => ago(5), 'person' => 'c1']];
    M::learn(9, ['learned' => [learned('promise', 'Staff will refund invoice 1023 by Friday'), learned('promise', 'Staff will refund invoice 1024 by Friday'), learned('promise', 'Staff will refund the invoice 1023 by Friday')]], $at);
    check('another number is another promise, other words are not', count(items('active', 9)) === 2, items('active', 9));
    M::learn(9, ['learned' => [learned('habit', 'Renews in March'), learned('moment', 'Loved the fast move')]], $at);
    check('a memory request does not get habits or moments', array_unique(array_column(M::learnContext((object) ['client_id' => 9, 'person' => '', 'ended_at' => ago(0)])['known'], 'kind')) === ['promise']);
    Capsule::table('tblsahdevcli_settings')->update(['context_memory_scope' => 'contact']);
    ConversationMemory::flush();
    M::learn(9, ['learned' => [learned('style', 'Wants short answers')]], $at);
    M::edit(9, (int) array_search('Wants short answers', items('active', 9), true), 'Wants very short answers', 1);
    $sees = function (string $person) { return array_column(M::known(9, $person), 'text'); };
    check('what staff corrected stays with its person', in_array('Wants very short answers', $sees('c1'), true) && !in_array('Wants very short answers', $sees('c2'), true), $sees('c2'));
    M::learn(9, ['learned' => [learned('style', 'Wants very short answers')]], ['ticket:902' => ['at' => ago(5), 'person' => 'c2']]);
    check('another person can have the same style', in_array('Wants very short answers', $sees('c2'), true));
    Capsule::table('tblsahdevcli_settings')->update(['context_memory_scope' => 'account']);
    ConversationMemory::flush();
    M::add(9, 'note', 'The oldest note', true, 1);
    Capsule::table(M::TABLE)->where('text', 'The oldest note')->update(['first_seen_at' => ago(900000), 'last_seen_at' => ago(900000)]);
    $moods = [];
    for ($i = 0; $i < 450; $i++) $moods[] = ['client_id' => 9, 'person' => '', 'kind' => 'mood', 'text' => '', 'score' => 4, 'source_type' => 'ticket', 'source_id' => $i, 'first_seen_at' => ago($i), 'last_seen_at' => ago($i), 'state' => 'active'];
    foreach (array_chunk($moods, 50) as $some) Capsule::table(M::TABLE)->insert($some);
    $seen = M::view(9);
    check('staff see every item in use, however many moods came after', strpos(texts($seen['groups']), 'The oldest note') !== false && count($seen['timeline']) <= 100);
    Capsule::table('tbltickets')->where('userid', 9)->delete();
    M::forgetClient(9);
    Capsule::table('tblclients')->where('id', 9)->delete();
    Cloud::$answer = [];
    Cloud::$calls = [];

    echo "Full profile: forget, pause, one person\n";
    history(21);
    Profiler::start([21], 1);
    Cloud::$answer = function () { M::forget(21); return ['learned' => [learned('style', 'Too late')], 'moods' => []]; };
    Profiler::step(21);
    check('forgotten while Cloud was reading: nothing comes back', items('active', 21) === [] && Profiler::state(21)['state'] === '', [items('active', 21), Profiler::state(21)]);
    Capsule::table(M::PROFILES)->where('client_id', 21)->update(['forgot_at' => ago(1)]);
    Profiler::start([21], 1);
    Cloud::$answer = function () { Profiler::stop(21); return ['learned' => [learned('style', 'Paid for already')], 'moods' => []]; };
    Profiler::step(21);
    check('Stop while Cloud is reading: that part is kept, the next is not asked for', Profiler::state(21)['state'] === 'stopped' && Profiler::state(21)['done'] > 0 && items('active', 21) !== [], Profiler::state(21));
    M::forget(21);
    Capsule::table(M::PROFILES)->where('client_id', 21)->update(['forgot_at' => ago(1)]);
    Profiler::start([21], 1);
    check('the page is told what is being read', (Page::ajax(['op' => 'queue'], 1)['queue']['left'] ?? 0) === 1, Page::ajax(['op' => 'queue'], 1));
    $from = Profiler::state(21)['done'];
    Cloud::$answer = function () { M::pause(21, true); return ['learned' => [learned('style', 'Too late')], 'moods' => []]; };
    Profiler::step(21);
    check('Pause while Cloud is reading: nothing saved, the part is read again later', items('active', 21) === [] && Profiler::state(21)['done'] === $from, [items('active', 21), Profiler::state(21)]);
    M::pause(21, true);
    check('a paused client is not profiled', Profiler::start([21], 1) === 0);
    M::pause(21, false);
    Profiler::start([21], 1);
    M::pause(21, true);
    check('pausing stops it', Profiler::state(21)['state'] === 'stopped');
    M::pause(21, false);
    Capsule::table('tblsahdevcli_settings')->update(['context_memory_scope' => 'contact']);
    ConversationMemory::flush();
    Cloud::$answer = [];
    Cloud::$calls = [];
    Profiler::start([21], 1);
    for ($i = 0; $i < 40 && Profiler::state(21)['state'] === 'on'; $i++) Profiler::step();
    $mixed = array_filter(Cloud::$calls, function ($c) {
        preg_match_all('/\[SOURCE ticket:(\d+) /', json_encode($c['messages']), $m);
        return count(array_unique(Capsule::table('tbltickets')->whereIn('id', $m[1])->pluck('contactid')->all())) > 1;
    });
    check('"Only the same person": a part never mixes two people', Profiler::state(21)['state'] === '' && !$mixed && count(marksRead()) === count($marks), [Profiler::state(21), count($mixed), count(marksRead())]);
    Capsule::table('tblsahdevcli_settings')->update(['context_memory_scope' => 'account']);
    ConversationMemory::flush();

    echo "Full profile: many short tickets, a slow model\n";
    Capsule::table('tblclients')->insert(['id' => 23, 'firstname' => 'Noor', 'lastname' => 'Test', 'datecreated' => date('Y-m-d', time() - 400 * 86400)]);
    for ($i = 0; $i < 230; $i++) {
        Capsule::table('tbltickets')->insert(['tid' => 'S-' . $i, 'userid' => 23, 'contactid' => 0, 'title' => 'Short', 'message' => 'mark-23-' . $i . '-end', 'status' => 'Closed', 'date' => ago((300 - $i) * 1440), 'lastreply' => ago((300 - $i) * 1440)]);
    }
    $sources = function () { return array_map(function ($c) { return count(preg_grep('/^\[SOURCE /', array_column($c['messages'], 'message'))); }, Cloud::$calls); };
    Cloud::$answer = ['learned' => [], 'moods' => []];
    Cloud::$calls = [];
    Profiler::start([23], 1);
    for ($i = 0; $i < 20 && Profiler::state(23)['state'] === 'on'; $i++) Profiler::step(23);
    check('100 conversations in one request at most', $sources() === [100, 100, 30] && Profiler::count([23])['requests'] === 3, [$sources(), Profiler::count([23])]);
    Cloud::$calls = [];
    $slow = 0;
    Cloud::$answer = function ($c) use (&$slow) {
        if (count($c['messages']) > 120) { $slow++; throw new \Exception('The model took too long.'); }
        return ['learned' => [], 'moods' => []];
    };
    Profiler::start([23], 1);
    for ($i = 0; $i < 20 && Profiler::state(23)['state'] === 'on'; $i++) Profiler::step(23);
    check('after a failure the rest is read in smaller parts, without failing again', $slow === 1 && $sources() === [100, 50, 50, 50, 50, 30] && count(array_unique(marksRead())) === 230 && Profiler::state(23)['done'] === 230, [$slow, $sources(), Profiler::state(23)]);
    \SahdevCloud\Lib\ModuleLogger::$lines = array_filter(\SahdevCloud\Lib\ModuleLogger::$lines, function ($l) { return strpos(json_encode($l), 'took too long') === false; });

    echo "Custom fields with a ticket\n";
    eval('?>' . preg_replace('/^\s*require_once [^\n]*\n/m', '', file_get_contents(dirname(__DIR__) . '/lib/ClientAccountEnrichment.php')));
    $s->create('tblcustomfields', function ($t) { $t->increments('id'); $t->string('type'); $t->string('fieldname'); $t->string('adminonly')->nullable(); });
    $s->create('tblcustomfieldsvalues', function ($t) { $t->integer('fieldid'); $t->integer('relid'); $t->text('value'); });
    Capsule::table('tblhosting')->insert(['id' => 230, 'userid' => 23, 'packageid' => 1, 'domainstatus' => 'Active']);
    foreach ([['client', 'Tax number', '', 'TAX-OPEN'], ['client', 'Risk', 'on', 'RISK-STAFF'], ['product', 'Server name', '', 'NAME-OPEN'], ['product', 'Node note', 'on', 'NODE-STAFF'], ['client', 'Referral', null, 'REF-OPEN']] as $i => $f) {
        Capsule::table('tblcustomfields')->insert(['id' => $i + 1, 'type' => $f[0], 'fieldname' => $f[1], 'adminonly' => $f[2]]);
        Capsule::table('tblcustomfieldsvalues')->insert(['fieldid' => $i + 1, 'relid' => $f[0] === 'client' ? 23 : 230, 'value' => $f[3]]);
    }
    $fields = function (string $only) { return \SahdevCloud\Lib\ClientAccountEnrichment::build(23, ['context_enrichment_enabled' => 1, 'context_enrichment_custom_fields' => 1, 'context_enrichment_custom_field_allowlist' => $only]); };
    check('fields only staff see are left out; the heading Sahdev Cloud looks for', $fields('') === "=== ACCOUNT DATA (read-only) ===\nCustom fields (client can see):\n- Tax number: TAX-OPEN\n- Server name: NAME-OPEN\n- Referral: REF-OPEN", $fields(''));
    check('also when the list in Settings names one', strpos($fields('Risk, Tax number'), 'RISK-STAFF') === false && strpos($fields('Risk, Tax number'), 'TAX-OPEN') !== false, $fields('Risk, Tax number'));

    echo "Assistant chats and the page\n";
    history(22);
    Cloud::$calls = [];
    Cloud::$answer = ['learned' => [learned('business', 'Builds a shop')], 'moods' => []];
    $did = Profiler::cron();
    check('quiet assistant chats teach the memory, deleted ones do not', $did['assistant_chats'] === 2 && in_array('Builds a shop', items('active', 20), true) && in_array('Builds a shop', items('active', 22), true) && strpos(json_encode(Cloud::$calls), 'DELETEDCHAT') === false, [$did, items('active', 22)]);
    check('a client who was forgotten is not learned again from an old chat', !in_array('Builds a shop', items('active', 21), true));
    check('each is read once', Profiler::cron()['assistant_chats'] === 0 && count(Cloud::$calls) === 2);
    Capsule::table('tblsahdevcli_client_ai_chats')->where('client_id', 22)->update(['status' => 'deleted']);
    M::purge();
    check('a chat the customer deletes takes what it taught', !in_array('Builds a shop', items('active', 22), true) && in_array('Builds a shop', items('active', 20), true));
    $r = Page::ajax(['op' => 'count', 'ids' => ['20', '21']], 1);
    check('the page counts several clients', $r['status'] === 'success' && $r['count']['clients'] === 2, $r);
    $r = Page::ajax(['op' => 'profile', 'ids' => ['20', '21']], 1);
    check('and starts them', $r['status'] === 'success' && $r['queue']['left'] === 2 && $r['queue']['name'] === 'Mira Test', $r);
    $r = Page::ajax(['op' => 'step', 'client_id' => 0], 1);
    check('one client at a time', Profiler::state(20)['done'] + Profiler::state(21)['done'] > 0 && min(Profiler::state(20)['done'], Profiler::state(21)['done']) === 0, $r);
    check('Stop all', Page::ajax(['op' => 'stop'], 1)['queue']['left'] === 0);
    check('one client\'s panel knows its state', Page::ajax(['op' => 'view', 'client_id' => 20], 1)['client']['build']['state'] === 'stopped');
    check('other operations need a client', Page::ajax(['op' => 'pause', 'paused' => 1], 1)['status'] === 'error');
    Profiler::start([20], 1);
    Cloud::$calls = [];
    Capsule::table('tblsahdevcli_settings')->update(['client_memory' => 0]);
    ContextEngine::reset();
    check('with Engine 4 off nothing starts and nothing is read', Page::ajax(['op' => 'profile', 'client_id' => 22], 1)['status'] === 'error' && !Profiler::step(20) && Profiler::cron() === ['assistant_chats' => 0, 'profile_parts' => 0] && !Cloud::$calls);
    Capsule::table('tblsahdevcli_settings')->update(['client_memory' => 1]);
    ContextEngine::reset();
    \SahdevCloud\Lib\ModuleLogger::$lines = array_filter(\SahdevCloud\Lib\ModuleLogger::$lines, function ($l) { return strpos(json_encode($l), 'was not read: Your workspace') === false; });

    echo "What leaves WHMCS\n";
    // The real CloudProvider in its own process (this one has a double): the new keys pass, everything else stays.
    $code = '<?php define("WHMCS", true); spl_autoload_register(function ($c) { $f = ' . var_export(dirname(__DIR__), true) . ' . "/lib/" . str_replace(["SahdevCloud\\\\Lib\\\\", "\\\\"], ["", "/"], $c) . ".php"; if (is_file($f)) require $f; });'
        . 'echo json_encode(SahdevCloud\Lib\Cloud\CloudProvider::context(["subject" => "s", "client_email" => "x@example.com", "learn" => true, "known" => [["id" => 3]], "client_memory" => [["kind" => "style", "text" => "short"]], "messages" => []]));'
        . 'echo "\n" . json_encode(SahdevCloud\Lib\Cloud\CloudProvider::context(["subject" => "s", "client_memory" => [], "messages" => []]));';
    $p = proc_open([PHP_BINARY], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
    fwrite($pipes[0], $code);
    fclose($pipes[0]);
    $out = explode("\n", trim(stream_get_contents($pipes[1])));
    proc_close($p);
    check('the new keys are sent', json_decode($out[0], true) === ['subject' => 's', 'client_memory' => [['kind' => 'style', 'text' => 'short']], 'learn' => true, 'known' => [['id' => 3]], 'messages' => []], $out);
    check('a request without memory is as before', ($out[1] ?? '') === '{"subject":"s","messages":[]}', $out);

    // ------------------------------------------------------------------ 6.10.21: summaries, fresh answering rules, the page
    Capsule::table('tblclients')->insert([['id' => 30, 'firstname' => 'Mira', 'lastname' => 'Ünal <b>', 'companyname' => 'Lamps Test', 'currency' => 1], ['id' => 31, 'firstname' => 'Other', 'lastname' => 'Client', 'companyname' => '', 'currency' => 1]]);
    foreach ([[7930, 30, 'Site down'], [7931, 30, 'Invoice'], [7932, 31, 'Private question']] as $t) {
        Capsule::table('tbltickets')->insert(['id' => $t[0], 'tid' => 'T' . $t[0], 'userid' => $t[1], 'title' => $t[2], 'message' => 'Hello', 'status' => 'Closed', 'date' => ago(6), 'lastreply' => ago(5)]);
    }
    $gist = 'Shop was down; staff fixed it. password: hunter-fake';
    teach('ticket', 7930, ['summary' => 'A note.', 'learned' => [learned('style', 'Asked about PHP')], 'moods' => [['source' => '', 'score' => 7, 'advice' => 'Be brief', 'gist' => $gist]]]);
    $mood = Capsule::table(M::TABLE)->where('client_id', 30)->where('kind', 'mood')->first();
    check('the short summary is kept with the mood, without the password', strpos((string) $mood->gist, 'Shop was down') === 0 && strpos((string) $mood->gist, 'hunter-fake') === false, $mood);
    check('the short summary never goes to the AI', strpos(json_encode(M::forAi(30, 'ticket', 7931, 'Site down again, the shop was down')), 'Shop was down') === false);
    M::add(30, 'style', 'Call before changes', false, 1);
    $style = function () { return Capsule::table(M::TABLE)->where('client_id', 30)->where('kind', 'style')->where('state', 'active')->orderBy('id')->pluck('text')->all(); };
    $asked = [];
    $profile = function (array $learned) use (&$asked) {
        Cloud::$answer = function ($c) use ($learned, &$asked) { $asked[] = array_column((array) ($c['known'] ?? []), 'text'); return ['learned' => $learned, 'moods' => []]; };
        Profiler::start([30], 1);
        for ($i = 0; $i < 10 && Profiler::state(30)['state'] === 'on'; $i++) Profiler::step(30);
    };
    $profile([learned('business', 'Sells lamps')]);
    check('a profile that says nothing on answering keeps what was there', $style() === ['Asked about PHP', 'Call before changes'], $style());
    check('it is not shown the old answering rules of the AI, only those of staff', $asked && !in_array('Asked about PHP', $asked[0], true) && in_array('Call before changes', $asked[0], true), $asked);
    $profile([learned('style', 'Give the exact file path first')]);
    check('a new profile replaces the old answering rules, not those of staff', $style() === ['Call before changes', 'Give the exact file path first'], $style());
    teach('ticket', 7931, ['summary' => 'A note.', 'learned' => [learned('style', 'Skip greetings')], 'moods' => []]);
    check('a single ticket only adds', count($style()) === 3, $style());

    Capsule::table('tblproducts')->insert(['id' => 930, 'name' => 'Hosting Test']);
    Capsule::table('tblhosting')->insert([['id' => 930, 'userid' => 30, 'packageid' => 930, 'domainstatus' => 'Terminated', 'domain' => 'old.example.test', 'amount' => 5, 'nextduedate' => '0000-00-00'],
        ['id' => 929, 'userid' => 30, 'packageid' => 930, 'domainstatus' => 'Active', 'domain' => 'shop.example.test', 'amount' => 5, 'nextduedate' => '2027-01-02'], ['id' => 931, 'userid' => 31, 'packageid' => 930, 'domainstatus' => 'Active', 'domain' => 'other.example.test', 'amount' => 5, 'nextduedate' => '2027-01-02']]);
    Capsule::table('tblhostingaddons')->insert(['hostingid' => 929, 'name' => 'Backups']);
    Capsule::table('tbldomains')->insert(['id' => 930, 'userid' => 30, 'status' => 'Active', 'domain' => 'shop.example.test', 'expirydate' => '2027-05-01', 'recurringamount' => 12, 'donotrenew' => 'on']);
    Capsule::table('tblinvoices')->insert(['id' => 9300, 'userid' => 30, 'status' => 'Unpaid', 'total' => 20, 'duedate' => '2026-01-01']);
    M::numbers(30, true);
    $d = \SahdevCloud\Lib\ClientMemoryDetails::of(30);
    check('who it is', $d['who']['name'] === 'Mira Ünal <b>' && $d['who']['initials'] === 'M<' && \SahdevCloud\Lib\ClientMemoryPage::initials('ömer ünal') === 'ÖÜ', $d['who']);
    check('every product, active first, with addons and links', array_column($d['services'], 'domain') === ['shop.example.test', 'old.example.test'] && $d['services'][0]['addons'][0]['name'] === 'Backups'
        && $d['services'][0]['url'] === 'clientsservices.php?userid=30&id=929' && $d['services'][1]['due'] === '', $d['services']);
    check('domains and unpaid invoices', $d['domains'][0]['renews'] === false && $d['domains'][0]['url'] === 'clientsdomains.php?userid=30&id=930' && $d['invoices'][0]['late'] === true, [$d['domains'], $d['invoices']]);
    $talks = array_column($d['conversations'], null, 'key');
    check('each ticket with its summary, mood and note', $talks['ticket:7930']['gist'] === $mood->gist && $talks['ticket:7930']['tone'] === 'warn' && $talks['ticket:7930']['note'] === 'A note.' && isset($talks['ticket:7931']), $talks);
    check('nothing of another client', !isset($talks['ticket:7932']) && strpos(json_encode($d), 'other.example.test') === false && strpos(json_encode($d), 'Private question') === false);
    Capsule::schema()->drop('tblhostingaddons');
    Capsule::schema()->drop('tbldomains');
    $d = \SahdevCloud\Lib\ClientMemoryDetails::of(30);
    check('a missing table loses only its own part', $d['domains'] === [] && count($d['services']) === 2 && count($d['conversations']) === 2);
    check('a client that does not exist', \SahdevCloud\Lib\ClientMemoryDetails::of(99999) === []);
    $asPage = \SahdevCloud\Lib\ClientMemoryPage::ajax(['op' => 'view', 'client_id' => 30], 1);
    check('the page gets it all in one answer', $asPage['client']['who']['company'] === 'Lamps Test' && isset($asPage['client']['groups'], $asPage['client']['build'], $asPage['client']['conversations']), array_keys($asPage['client']));
    $GLOBALS['_GET'] = ['q' => 'Mira'];
    $list = \SahdevCloud\Lib\ClientMemoryPage::render('x.php?a=1');
    Capsule::table('tblclients')->where('id', 30)->update(['email' => ' Mira@Example.test ']);
    $url = 'https://www.gravatar.com/avatar/' . md5('mira@example.test') . '?s=128&d=404';
    check('the Gravatar of the client, never the address itself', \SahdevCloud\Lib\ClientMemoryDetails::of(30)['who']['photo'] === $url && stripos(json_encode(\SahdevCloud\Lib\ClientMemoryDetails::of(30)), 'mira@') === false);
    $faces = \SahdevCloud\Lib\ClientMemoryPage::render('x.php?a=1');
    check('and in the list, with initials behind it', strpos($faces, 'src="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '"') !== false && strpos($faces, 'M&lt;<img') !== false && substr_count($list, '<img') === 0, substr($faces, 0, 300));
    check('names are escaped in the list', strpos($list, 'Ünal &lt;b&gt;') !== false && strpos($list, 'Ünal <b>') === false);
    // An installation from before 6.10.21: files are new, the column is not there yet.
    Capsule::schema()->table(M::TABLE, function ($t) { $t->dropColumn('gist'); });
    $fresh = function (string $p) { $r = new ReflectionProperty(M::class, $p); $r->setAccessible(true); $r->setValue(null, null); };
    $fresh('gist');
    M::learn(30, ['learned' => [], 'moods' => [['source' => 'ticket:7931', 'score' => 3, 'advice' => 'x', 'gist' => 'y']]], ['ticket:7931' => ['at' => ago(4), 'person' => '']]);
    check('without the column the mood is still saved', Capsule::table(M::TABLE)->where('client_id', 30)->where('source_id', 7931)->where('kind', 'mood')->value('score') == 3);
    M::ensureSchema();
    M::ensureSchema();
    check('the update adds the column once and keeps the rows', Capsule::schema()->hasColumn(M::TABLE, 'gist') && count($style()) === 3);

    $warnings = array_filter(\SahdevCloud\Lib\ModuleLogger::$lines, function ($l) { return strpos(json_encode($l), 'left out of a request') !== false || strpos(json_encode($l), 'Nothing learned') !== false || strpos(json_encode($l), 'fell back') !== false; });
    check('nothing failed quietly on the way', !$warnings, array_values($warnings));

    echo ($failed ? "FAIL: {$failed} of {$checks} checks\n" : "PASS: all {$checks} checks\n");
    exit($failed ? 1 : 0);
}
