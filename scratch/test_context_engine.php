<?php
/**
 * Offline regression: Context Engine 2 (ContextEngine, ConversationMemory, ContextText).
 *
 * Engine 1 (context_engine = v1, the default) builds exactly the context it always did. Engine 2 cleans
 * messages (quoted replies, signatures, footers), keeps long ones at both ends, fills the replies Engine 1
 * leaves out with a digest or the ticket's own AI summary, adds a facts block and the customer's memory:
 * their recent live chats and tickets, with times. A chat gets the customer's tickets and chats the same
 * way. Memory never crosses customers, never holds guest chats or Copilot sessions, and the incremental
 * AI summary sends only the earlier summary and the new messages.
 *
 * TicketDataExtractor::getContext runs for real on in-memory SQLite through illuminate/database (as
 * test_mobile_ai.php); Sahdev Cloud and the account, incident, KB and timeline helpers are doubles.
 *
 *   php scratch/test_context_engine.php
 */

namespace SahdevCloud\Lib {
    class ModuleLogger
    {
        public static $lines = [];
        public static function log(...$a): void { self::$lines[] = $a; }
        public static function info(...$a): void { self::$lines[] = $a; }
        public static function debug(...$a): void { self::$lines[] = $a; }
        public static function warning(...$a): void { self::$lines[] = $a; }
        public static function error(...$a): void { self::$lines[] = $a; }
    }
    class DiagnosticLock
    {
        public static $held = false;
        public static function acquire(string $k, bool $onError = false, int $wait = 0): bool { if (self::$held) return false; self::$held = true; return true; }
        public static function release(string $k): void { self::$held = false; }
    }
    class ClientAccountEnrichment
    {
        public static $opts = null;
        public static function build(int $uid, array $opts, ?int $tid = null): string { self::$opts = $opts; return 'ACCOUNT SECTIONS'; }
    }
    class IncidentDetectionService { public static function getActiveIncidentForTicket(...$a) { return null; } }
    class IncidentPublic { public static function aiBlock(...$a): string { return ''; } }
    class RagKnowledgeService { public static function buildPromptBlock(...$a): string { return ''; } }
    class CaseTimeline { public static function promptBlock(...$a): string { return ''; } }
    class ServerTelemetryService {}
}

namespace SahdevCloud\Lib\Cloud {
    class CloudSync { public static function ref(int $id): string { return 'route-' . $id; } }
    class CloudProvider
    {
        public static $calls = [];
        public static $connected = true;
        public static $throw = null;
        public static $summary = 'SUMMARY-ONE: the site showed HTTP 500 after a plugin update; staff restored a backup on 2026-12-01.';
        public static function current() { return self::$connected ? new self() : null; }
        /** As the real CloudProvider::context: only the fields Cloud reads. */
        public static function context(array $c): array
        {
            $out = ['subject' => (string) ($c['subject'] ?? ''), 'client_name' => (string) ($c['client_name'] ?? ''), 'messages' => []];
            if (!empty($c['purpose'])) { $out['purpose'] = (string) $c['purpose']; }
            foreach ((array) ($c['messages'] ?? []) as $m) {
                $out['messages'][] = ['admin' => !empty($m['admin']), 'date' => (string) ($m['date'] ?? ''), 'message' => (string) ($m['message'] ?? '')];
            }
            return $out;
        }
        public function summarize(array $context): array
        {
            self::$calls[] = $context;
            if (self::$throw) {
                throw self::$throw;
            }
            return ['status' => 'success', 'summary' => self::$summary, 'tokens_used' => 120];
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

    $root = dirname(__DIR__);
    foreach (['ContextText', 'ConversationMemory', 'ClientMemory', 'ContextEngine', 'DraftRefine', 'TicketDataExtractor', 'ChatService'] as $file) {
        $src = preg_replace('/^\s*require_once [^\n]*\n/m', '', file_get_contents($root . "/lib/{$file}.php"));
        eval('?>' . $src);
    }

    use SahdevCloud\Lib\ContextEngine;
    use SahdevCloud\Lib\ContextText;
    use SahdevCloud\Lib\ConversationMemory as Memory;
    use SahdevCloud\Lib\ClientAccountEnrichment;
    use SahdevCloud\Lib\TicketDataExtractor;
    use SahdevCloud\Lib\Cloud\CloudProvider;
    use WHMCS\Database\Capsule;

    $failures = 0;
    $passes = 0;
    function check($cond, string $label): void
    {
        global $failures, $passes;
        if ($cond) { $passes++; echo "  [PASS] {$label}\n"; } else { $failures++; echo "  [FAIL] {$label}\n"; }
    }
    function ago(int $minutes): string { return date('Y-m-d H:i:s', time() - $minutes * 60); }
    function texts(array $messages): string { return implode("\n=====\n", array_column($messages, 'message')); }

    // ------------------------------------------------------------------ schema and data
    $s = Capsule::schema();
    $enrich = ['invoices', 'domains', 'hosting', 'addons', 'custom_fields', 'client_notes', 'orders', 'cancellations', 'transactions', 'invoice_items', 'emails', 'ticket_log', 'ssl', 'quotes', 'activity_log', 'contacts', 'client_profile'];
    $s->create('tblsahdevcli_settings', function ($t) use ($enrich) {
        $t->increments('id');
        foreach (['max_messages' => 6, 'max_attachment_chars' => 5000, 'max_images' => 3, 'context_enrichment_max_chars' => 2500, 'context_memory_days' => 30] as $c => $d) $t->integer($c)->default($d);
        $t->boolean('context_enrichment_enabled')->default(1);
        foreach ($enrich as $e) $t->boolean('context_enrichment_' . $e)->default(1);
        $t->text('context_enrichment_custom_field_allowlist')->nullable();
        $t->string('context_engine', 8)->default('v1');
        $t->boolean('context_memory_ai')->default(1);
        $t->integer('context_memory_keep_days')->default(90);
        $t->string('context_memory_scope', 16)->default('account');
        $t->integer('client_chat_provider_id')->default(3);
        $t->string('client_chat_model_name')->nullable();
        $t->string('custom_attachments_dir')->nullable();
    });
    Capsule::table('tblsahdevcli_settings')->insert(['id' => 1]);
    $s->create('tbltickets', function ($t) {
        $t->increments('id'); $t->string('tid'); $t->integer('did')->default(1); $t->integer('userid'); $t->integer('contactid')->default(0);
        $t->string('name')->default(''); $t->string('email')->default(''); $t->string('title'); $t->text('message'); $t->string('status');
        $t->string('urgency')->default('Medium'); $t->dateTime('lastreply')->nullable(); $t->dateTime('date'); $t->string('service')->default('');
        $t->text('attachment')->default(''); $t->string('admin')->default('');
    });
    $s->create('tblticketreplies', function ($t) {
        $t->increments('id'); $t->integer('tid'); $t->integer('userid')->default(0); $t->string('name')->default(''); $t->string('admin')->default(''); $t->text('message'); $t->dateTime('date'); $t->text('attachment')->default('');
    });
    $s->create('tblticketdepartments', function ($t) { $t->increments('id'); $t->string('name'); });
    $s->create('tblclients', function ($t) { $t->increments('id'); $t->string('firstname'); $t->string('lastname'); $t->string('companyname')->default(''); $t->string('email')->default(''); });
    $s->create('tbladmins', function ($t) { $t->increments('id'); $t->text('signature')->nullable(); });
    $s->create('tblconfiguration', function ($t) { $t->string('setting'); $t->text('value')->nullable(); });
    $s->create('tblproducts', function ($t) { $t->increments('id'); $t->string('name'); });
    $s->create('tblservers', function ($t) { $t->increments('id'); foreach (['name', 'ipaddress', 'hostname', 'nameserver1', 'nameserver2', 'nameserver3', 'nameserver4', 'nameserver5'] as $c) $t->string($c)->nullable(); });
    $s->create('tblhosting', function ($t) { $t->increments('id'); $t->integer('userid'); $t->integer('packageid'); $t->integer('server')->default(0); foreach (['domain', 'domainstatus', 'billingcycle', 'amount', 'nextduedate', 'suspendreason', 'dedicatedip', 'assignedips'] as $c) $t->string($c)->nullable(); });
    $s->create('tbldomains', function ($t) { $t->increments('id'); $t->integer('userid'); foreach (['domain', 'status', 'registrar', 'expirydate'] as $c) $t->string($c)->nullable(); $t->integer('autorenew')->default(1); });
    $s->create('tblsahdevcli_chat_sessions', function ($t) {
        $t->increments('id'); $t->string('session_uuid'); $t->string('session_type'); $t->integer('admin_id')->default(0); $t->integer('client_id')->default(0);
        $t->string('status')->default('active'); $t->string('title')->nullable(); $t->text('metadata_json')->nullable(); $t->timestamp('last_message_at')->nullable(); $t->timestamps();
    });
    $s->create('tblsahdevcli_chat_messages', function ($t) {
        $t->increments('id'); $t->integer('session_id'); $t->string('sender_type'); $t->integer('sender_id')->default(0); $t->string('sender_name')->nullable();
        $t->text('message_text')->nullable(); $t->tinyInteger('is_deleted')->default(0); $t->tinyInteger('is_silent')->default(0); $t->timestamp('created_at')->nullable();
    });

    Capsule::table('tblticketdepartments')->insert(['id' => 1, 'name' => 'Technical']);
    Capsule::table('tblclients')->insert([['id' => 7, 'firstname' => 'Asha', 'lastname' => 'Example'], ['id' => 8, 'firstname' => 'Ravi', 'lastname' => 'Other']]);

    $opening = "Hi team,\n\nMy site shop.example.com shows HTTP 500 since this morning.\n\nThanks\n--\nAsha Example\nCEO, Example Ltd\n\nSent from my iPhone\n\nOn Mon, Dec 1, 2026 at 9:00 AM Support <support@example.net> wrote:\n> Hello Asha, your order is ready.";
    Capsule::table('tbltickets')->insert(['id' => 100, 'tid' => 'ABC-100', 'userid' => 7, 'title' => 'Website down with 500 error', 'message' => $opening, 'status' => 'Open', 'date' => ago(3000), 'lastreply' => ago(60)]);
    for ($i = 1; $i <= 14; $i++) {
        $staff = $i % 2 === 0;
        $msg = $staff ? "Staff reply {$i}: we are checking the error log." : "Customer reply {$i}: still down.";
        if ($i === 13) {
            $msg = "Customer reply 13, the log:\n";
            for ($k = 1; $k <= 150; $k++) $msg .= "[notice] worker {$k} started ok\n";
            $msg .= "PHP Fatal error: Uncaught Error: FATAL_TAIL_MARKER in /home/user/public_html/wp-settings.php";
        }
        Capsule::table('tblticketreplies')->insert(['id' => $i, 'tid' => 100, 'admin' => $staff ? 'Priya' : '', 'message' => $msg, 'date' => ago(3000 - $i * 100)]);
    }
    Capsule::table('tbltickets')->insert(['id' => 101, 'tid' => 'ABC-101', 'userid' => 7, 'title' => 'Invoice question', 'message' => 'Why is invoice 55 higher this month?', 'status' => 'Closed', 'date' => ago(9000), 'lastreply' => ago(8000)]);
    Capsule::table('tblticketreplies')->insert([
        ['id' => 40, 'tid' => 101, 'admin' => 'Priya', 'message' => 'The renewal included the SSL add-on.', 'date' => ago(8500)],
        ['id' => 41, 'tid' => 101, 'admin' => '', 'message' => 'Understood, thank you.', 'date' => ago(8000)],
    ]);
    Capsule::table('tbltickets')->insert(['id' => 102, 'tid' => 'XYZ-102', 'userid' => 8, 'title' => 'OTHER_CLIENT_SECRET ticket', 'message' => 'other customer text', 'status' => 'Open', 'date' => ago(500), 'lastreply' => ago(400)]);

    $chat = function (int $id, string $type, int $client, string $status, int $lastAgo, array $msgs) {
        Capsule::table('tblsahdevcli_chat_sessions')->insert(['id' => $id, 'session_uuid' => 'uuid-' . $id . '-abcdef', 'session_type' => $type, 'client_id' => $client, 'status' => $status,
            'title' => null, 'last_message_at' => ago($lastAgo), 'created_at' => ago($lastAgo + count($msgs)), 'updated_at' => ago($lastAgo)]);
        foreach ($msgs as $k => $m) {
            Capsule::table('tblsahdevcli_chat_messages')->insert(['session_id' => $id, 'sender_type' => $m[0], 'message_text' => $m[1], 'is_deleted' => $m[2] ?? 0, 'created_at' => ago($lastAgo + count($msgs) - $k)]);
        }
    };
    $chat(50, 'client_livechat', 7, 'closed', 120, [
        ['user', 'Hello, shop.example.com shows a 500 error after I updated a plugin. My password: hunter2'],
        ['assistant', 'Sorry to hear that. I checked: the site returns HTTP 500.'],
        ['staff', 'DELETED_STAFF_TEXT', 1],
        ['user', 'Can you restore yesterday\'s backup?'],
        ['staff', 'I have opened a ticket for the restore.'],
    ]);
    $chat(51, 'client_livechat', 8, 'closed', 100, [['user', 'OTHER_CLIENT_CHAT_SECRET'], ['assistant', 'ok']]);
    $chat(52, 'client_livechat', 0, 'closed', 100, [['user', 'GUEST_CHAT_SECRET'], ['assistant', 'ok']]);
    $chat(53, 'admin_copilot', 7, 'active', 100, [['user', 'COPILOT_SECRET'], ['assistant', 'ok']]);

    // ------------------------------------------------------------------ 1. text helpers
    echo "Text helpers\n";
    $clean = ContextText::clean($opening);
    check(strpos($clean, 'shop.example.com shows HTTP 500') !== false, 'clean keeps what the customer wrote');
    check(strpos($clean, 'your order is ready') === false && strpos($clean, 'wrote:') === false, 'clean drops the quoted earlier message');
    check(strpos($clean, 'Sent from my iPhone') === false && strpos($clean, 'CEO, Example Ltd') === false, 'clean drops the signature and the phone footer');
    check(ContextText::clean("On Mon, Dec 1, 2026 Support <a@example.net>\nwrote:\n> old") !== '', 'a message with nothing above the quote is kept');
    $clipped = ContextText::clip(str_repeat('a', 5000) . 'END_MARKER', 300);
    check(mb_strlen($clipped) <= 300 && strpos($clipped, 'END_MARKER') !== false && strpos($clipped, 'characters left out') !== false, 'clip keeps the start and the end');
    $facts = ContextText::facts(["Site www.shop.example.com at 203.0.113.9, file wp-config.php, mail info@example.com", 'Error: 550 5.7.1 rejected']);
    check($facts['domains'] === ['shop.example.com'], 'facts: domains without file names or www');
    check($facts['ips'] === ['203.0.113.9'] && $facts['emails'] === ['info@example.com'], 'facts: IP and email address');
    check(count($facts['errors']) === 1 && strpos($facts['errors'][0], '550 5.7.1') !== false, 'facts: the quoted mail error');
    check(ContextText::hideSecrets('my password: hunter2') === 'my password: [hidden]', 'secrets after "password:" are hidden');
    $squeezed = explode("\n", ContextText::clean(str_repeat("same\n", 6) . 'x'));
    check(count(array_keys($squeezed, 'same')) === 1 && in_array('[same line repeated 5 more times]', $squeezed, true), 'a line repeated many times is kept once, with a count');

    // ------------------------------------------------------------------ 2. Engine 1 unchanged
    echo "Engine 1\n";
    ContextEngine::reset();
    check(ContextEngine::version() === 'v1', 'Engine 1 is the default');
    $v1 = (new TicketDataExtractor(100, 1))->getContext(false);
    check(count($v1['messages']) === 6, 'Engine 1: the opening message and the last 5 replies');
    check(array_keys($v1['messages'][1]) === ['date', 'message', 'admin'], 'Engine 1: messages keep their three fields');
    check(strpos($v1['messages'][0]['message'], 'your order is ready') !== false, 'Engine 1: messages are not cleaned');
    check(substr($v1['messages'][4]['message'], -14) === '...[truncated]', 'Engine 1: a long message is cut at the start only');
    check(strpos($v1['services_summary'], 'CUSTOMER MEMORY') === false && strpos($v1['services_summary'], 'TICKET FACTS') === false, 'Engine 1: no memory or facts block');
    check(!empty(ClientAccountEnrichment::$opts['context_enrichment_invoices']), 'Engine 1: every account section stays on');
    check(!isset($v1['context_engine']), 'Engine 1: context has no engine marker');

    // ------------------------------------------------------------------ 3. Engine 2 on a ticket (no summaries yet)
    echo "Engine 2, ticket\n";
    Capsule::table('tblsahdevcli_settings')->update(['context_engine' => 'v2']);
    ContextEngine::reset();
    Memory::ensureSchema();
    check(ContextEngine::isV2() && $s->hasTable('tblsahdevcli_conversation_memory'), 'Engine 2 is on and the memory table exists');
    $v2 = (new TicketDataExtractor(100, 1))->getContext(false);
    $all = texts($v2['messages']);
    check(strpos($v2['messages'][0]['message'], 'your order is ready') === false && strpos($v2['messages'][0]['message'], 'HTTP 500') !== false, 'Engine 2: the opening message is cleaned');
    check(strpos($all, 'FATAL_TAIL_MARKER') !== false && strpos($all, 'characters left out') !== false, 'Engine 2: the error at the end of a long log survives');
    check(strpos($v2['messages'][1]['message'], '[EARLIER REPLIES') === 0 && strpos($v2['messages'][1]['message'], '9 replies') !== false, 'Engine 2: a digest stands for the 9 replies Engine 1 leaves out');
    check((bool) preg_match('/- \d{4}-\d\d-\d\d \d\d:\d\d Staff: Staff reply 2/', $v2['messages'][1]['message']), 'Engine 2: the digest has times and who wrote');
    check(count($v2['messages']) === 7, 'Engine 2: opening, digest and the last 5 replies');
    $sum = $v2['services_summary'];
    check(strpos($sum, 'TICKET FACTS') !== false && strpos($sum, 'shop.example.com') !== false && strpos($sum, 'FATAL_TAIL_MARKER') !== false, 'Engine 2: facts block with the domain and the error');
    check(strpos($sum, 'CUSTOMER MEMORY') !== false && strpos($sum, 'Live chat, ') !== false, 'Engine 2: the customer\'s recent live chat is in the ticket context');
    check(strpos($sum, 'restore yesterday') !== false || strpos($sum, '500 error after I updated') !== false, 'Engine 2: the chat digest says what was asked');
    check(strpos($sum, 'Ticket #ABC-101') !== false, 'Engine 2: the customer\'s other ticket is in memory');
    check(strpos($sum, 'hunter2') === false, 'Engine 2: a password in a chat never reaches memory');
    check(strpos($sum, 'DELETED_STAFF_TEXT') === false, 'Engine 2: deleted chat messages are left out');
    foreach (['OTHER_CLIENT_SECRET', 'OTHER_CLIENT_CHAT_SECRET', 'GUEST_CHAT_SECRET', 'COPILOT_SECRET'] as $secret) {
        check(strpos($sum, $secret) === false, "Engine 2: memory never holds {$secret}");
    }
    check(strpos($sum, 'ABC-100') === false, 'Engine 2: the ticket is not in its own memory');
    check(ClientAccountEnrichment::$opts['context_enrichment_invoices'] === false && ClientAccountEnrichment::$opts['context_enrichment_hosting'] === true, 'Engine 2: a technical ticket skips billing sections, keeps hosting');
    check(($v2['context_engine'] ?? '') === 'v2', 'Engine 2: context says which engine built it');
    $gated = ContextEngine::gateEnrichment(['context_enrichment_invoices' => true, 'context_enrichment_ssl' => true], 'Refund for invoice 55 please');
    check($gated['context_enrichment_invoices'] === true && $gated['context_enrichment_ssl'] === false, 'Engine 2: a billing ticket keeps invoices, skips SSL');
    $mixed = ContextEngine::gateEnrichment(['context_enrichment_invoices' => true], 'Invoice unpaid and site down with error');
    check($mixed['context_enrichment_invoices'] === true, 'Engine 2: a mixed ticket keeps every section');

    // ------------------------------------------------------------------ 4. AI summaries by cron
    echo "Summaries\n";
    $cron = Memory::cron(true);
    // Ticket 100 (quiet), 101 (closed), chat 50 and client 8's chat 51 (ended); ticket 102 has one message, chat 60 is not there yet.
    check($cron['summarized'] === 4 && count(CloudProvider::$calls) === 4, 'cron summarizes quiet tickets and ended chats of logged-in clients only (' . json_encode($cron) . ')');
    check(strpos(json_encode(CloudProvider::$calls), 'GUEST_CHAT_SECRET') === false && strpos(json_encode(CloudProvider::$calls), 'COPILOT_SECRET') === false, 'guest chats and Copilot sessions are never summarized');
    $chatCall = null;
    $ticketCall = null;
    foreach (CloudProvider::$calls as $c) {
        if (strpos($c['subject'], 'Live chat') === 0) $chatCall = $c;
        if (strpos($c['subject'], 'Ticket #ABC-100') === 0) $ticketCall = $c;
    }
    check($chatCall && count($chatCall['messages']) === 4, 'the chat summary gets the 4 visible messages');
    check($ticketCall && count($ticketCall['messages']) === 15 && strpos($ticketCall['messages'][0]['message'], 'your order is ready') === false, 'the ticket summary gets all 15 cleaned messages');
    check($ticketCall && strpos(json_encode($ticketCall), 'OTHER_CLIENT') === false, 'a summary request holds only that conversation');
    $row = Memory::row('ticket', 100);
    check($row->ai_state === 'done' && (int) $row->summary_upto === 14 && strpos($row->summary, 'SUMMARY-ONE') === 0, 'the ticket memory has its summary up to reply 14');
    check(Memory::cron(true)['summarized'] === 0, 'nothing is summarized twice');
    $active = Memory::refreshChat(50);
    check($active && $active->ai_state === 'done', 'an unchanged chat stays summarized');

    // ------------------------------------------------------------------ 5. compaction with the summary
    echo "Compaction\n";
    $v2s = (new TicketDataExtractor(100, 1))->getContext(false);
    check(strpos($v2s['messages'][0]['message'], '[CONVERSATION SUMMARY') === 0 && strpos($v2s['messages'][0]['message'], 'SUMMARY-ONE') !== false, 'the summary stands in for the older messages');
    check(count($v2s['messages']) === 4 && strpos($v2s['messages'][3]['message'], 'Staff reply 14') !== false, 'the last 3 messages stay in full');
    $factsPart = substr($v2s['services_summary'], strpos($v2s['services_summary'], 'TICKET FACTS'));
    $factsPart = substr($factsPart, 0, (int) strpos($factsPart, 'CUSTOMER MEMORY'));
    check(strpos($factsPart, 'shop.example.com') !== false && strpos($factsPart, 'SUMMARY-ONE') === false, 'facts still name the domain from summarized messages, never quote the summary');
    check(strlen(texts($v2s['messages'])) < strlen(texts($v1['messages'])), 'Engine 2 sends fewer message characters than Engine 1 (' . strlen(texts($v2s['messages'])) . ' < ' . strlen(texts($v1['messages'])) . ')');
    $ex = new TicketDataExtractor(100, 1);
    $ex->excludeReplyIds = [11];
    $v2x = $ex->getContext(false);
    check(strpos(texts($v2x['messages']), 'SUMMARY-ONE') === false && strpos(texts($v2x['messages']), 'Customer reply 11') === false, 'with replies left out by staff, no summary brings them back');
    $raw = new TicketDataExtractor(100, 1);
    $raw->compactWithMemory = false;
    check(strpos(texts($raw->getContext(false)['messages']), 'SUMMARY-ONE') === false, 'summarizing the ticket itself never reads the old summary');

    // ------------------------------------------------------------------ 6. incremental summary
    echo "Incremental summary\n";
    Capsule::table('tblticketreplies')->insert(['id' => 15, 'tid' => 100, 'admin' => '', 'message' => 'Customer reply 15: works now, thanks!', 'date' => ago(30)]);
    Capsule::table('tbltickets')->where('id', 100)->update(['lastreply' => ago(30)]);
    $row = Memory::refreshTicket(100);
    check($row->ai_state === 'pending' && (int) $row->last_message_id === 15, 'a new reply marks the summary for update');
    CloudProvider::$calls = [];
    CloudProvider::$summary = 'SUMMARY-TWO: fixed after restore.';
    Memory::cron(true);
    $inc = CloudProvider::$calls[0] ?? null;
    check($inc && count($inc['messages']) === 2 && strpos($inc['messages'][0]['message'], '[EARLIER SUMMARY') === 0 && strpos($inc['messages'][1]['message'], 'reply 15') !== false, 'the update sends the earlier summary and only the new reply');
    check((int) Memory::row('ticket', 100)->summary_upto === 15, 'the summary now covers reply 15');

    // ------------------------------------------------------------------ 7. chat side
    echo "Engine 2, live chat\n";
    $msgs = [];
    for ($i = 1; $i <= 12; $i++) $msgs[] = [$i % 2 ? 'user' : 'assistant', $i === 1 ? 'FIRST_CHAT_LINE about shop.example.com' : "chat line {$i}"];
    $chat(60, 'client_livechat', 7, 'active', 1, $msgs);
    $ctx = ContextEngine::chatContext(60, 7, false, 'my site shop.example.com is down again');
    check(strpos($ctx, 'CUSTOMER MEMORY') !== false && strpos($ctx, 'Ticket #ABC-100') !== false && strpos($ctx, 'SUMMARY-TWO') !== false, 'a chat sees the customer\'s ticket summary');
    check(strpos($ctx, 'Live chat, ') !== false && strpos($ctx, 'uuid-60') === false, 'a chat sees the earlier chat, not itself');
    check(strpos($ctx, 'Ticket #ABC-100') < strpos($ctx, 'Ticket #ABC-101'), 'the related ticket (same domain) comes before the unrelated one');
    check(strpos($ctx, 'EARLIER IN THIS CHAT') !== false && strpos($ctx, 'FIRST_CHAT_LINE') !== false, 'messages older than the last 8 come back as a digest');
    foreach (['OTHER_CLIENT_SECRET', 'OTHER_CLIENT_CHAT_SECRET', 'GUEST_CHAT_SECRET', 'COPILOT_SECRET'] as $secret) {
        check(strpos($ctx, $secret) === false, "a chat never sees {$secret}");
    }
    if (getenv('SAHDEV_DUMP')) {
        echo "----- ticket messages (Engine 2, with summary) -----\n" . texts($v2s['messages']) . "\n----- ticket services_summary -----\n" . $v2s['services_summary'] . "\n----- chat context -----\n{$ctx}\n-----\n";
    }
    check(ContextEngine::chatContext(52, 0, false, 'hello') === '', 'a guest chat gets nothing from Engine 2');
    $conv = ContextEngine::chatContext(60, 7, true, 'thanks');
    check(strpos($conv, 'CUSTOMER MEMORY') === false && strpos($conv, 'EARLIER IN THIS CHAT') !== false, 'small talk gets no memory, only the earlier chat');
    $other = Memory::promptBlock(8, 'chat', 0, '');
    check(strpos($other, 'OTHER_CLIENT_SECRET') !== false && strpos($other, 'ABC-10') === false && strpos($other, 'shop.example.com') === false, 'another customer sees only their own conversations');
    check(mb_strlen(Memory::promptBlock(7, 'chat', 60, '', 600)) <= 700, 'memory stays inside its character budget');

    // ------------------------------------------------------------------ 8. failures
    echo "Failures\n";
    Capsule::table('tblticketreplies')->insert(['id' => 16, 'tid' => 100, 'admin' => 'Priya', 'message' => 'Glad it works.', 'date' => ago(20)]);
    Capsule::table('tbltickets')->where('id', 100)->update(['lastreply' => ago(20)]);
    Memory::refreshTicket(100);
    CloudProvider::$throw = new \Exception('Summaries are not in this plan.', 402);
    check(Memory::summarize(Memory::row('ticket', 100)) === 'stop', 'a plan without summaries stops the run');
    check(Memory::row('ticket', 100)->ai_state === 'pending', 'the row waits; its digest is still used');
    CloudProvider::$throw = new \Exception('Provider timed out.', 504);
    check(Memory::summarize(Memory::row('ticket', 100)) === false, 'a provider error is a failure');
    $failed = Memory::row('ticket', 100);
    check($failed->ai_state === 'failed' && (int) $failed->ai_attempts === 1 && strtotime($failed->ai_next_at) > time(), 'a failed summary waits before the next try');
    CloudProvider::$throw = null;
    CloudProvider::$connected = false;
    check(Memory::summarize(Memory::row('ticket', 100)) === 'stop', 'no Cloud connection: no summary, no error');
    \SahdevCloud\Lib\DiagnosticLock::$held = true;
    check(Memory::cron(true) === ['refreshed' => 0, 'summarized' => 0, 'errors' => 0, 'deleted' => 0], 'a second cron run at the same time does nothing');
    \SahdevCloud\Lib\DiagnosticLock::$held = false;

    // ------------------------------------------------------------------ 8b. long conversations, the summary queue
    echo "Long conversations and the summary queue\n";
    $kept = Capsule::table(Memory::TABLE)->get()->all();
    Capsule::table('tblclients')->insert(['id' => 9, 'firstname' => 'Long', 'lastname' => 'Thread']);
    Capsule::table('tbltickets')->insert(['id' => 300, 'tid' => 'LNG-300', 'userid' => 9, 'title' => 'Long thread', 'message' => 'OPENING-MARK the shop is down', 'status' => 'Closed', 'date' => ago(5000), 'lastreply' => ago(4000)]);
    for ($i = 1; $i <= 55; $i++) {
        Capsule::table('tblticketreplies')->insert(['id' => 3000 + $i, 'tid' => 300, 'admin' => $i % 2 ? 'Priya' : '', 'message' => "LONG-{$i}-MARK " . str_repeat("detail {$i} ", 50), 'date' => ago(5000 - $i)]);
    }
    Memory::refreshTicket(300);
    CloudProvider::$connected = true;
    CloudProvider::$throw = null;
    CloudProvider::$calls = [];
    $parts = 0;
    while ($parts < 10 && Memory::row('ticket', 300)->ai_state !== 'done') {
        Memory::summarize(Memory::row('ticket', 300));
        $parts++;
    }
    $seen = '';
    $fits = true;
    foreach (CloudProvider::$calls as $k => $call) {
        $bytes = 0;
        foreach ($call['messages'] as $m) {
            $bytes += strlen($m['message']) + 60;
            $seen .= "\n" . $m['message'];
        }
        $fits = $fits && $bytes <= 15000 && count($call['messages']) <= 41 && ($k === 0 || strpos($call['messages'][0]['message'], '[EARLIER SUMMARY') === 0);
    }
    $once = substr_count($seen, 'OPENING-MARK') === 1 && strpos(CloudProvider::$calls[0]['messages'][0]['message'] ?? '', 'OPENING-MARK') === 0;
    for ($i = 1; $i <= 55; $i++) {
        $once = $once && substr_count($seen, "LONG-{$i}-MARK") === 1;
    }
    check($parts >= 2 && $once, 'a long ticket is summarized in parts: every message once, the opening message first');
    check($fits, 'each part fits what Sahdev Cloud reads and carries the summary so far');
    check((CloudProvider::$calls[0]['purpose'] ?? '') === 'memory', 'the summary is asked for as customer memory');
    check((int) Memory::row('ticket', 300)->summary_upto === 3055, 'the summary covers the last reply');

    foreach ([301 => 20, 302 => 16] as $tid => $quiet) {
        Capsule::table('tbltickets')->insert(['id' => $tid, 'tid' => 'LNG-' . $tid, 'userid' => 9, 'title' => 'Due ticket', 'message' => 'It broke.', 'status' => 'Open', 'date' => ago(900), 'lastreply' => ago($quiet)]);
        Capsule::table('tblticketreplies')->insert([
            ['id' => $tid * 100 + 1, 'tid' => $tid, 'admin' => 'Priya', 'message' => 'Looking.', 'date' => ago(800)],
            ['id' => $tid * 100 + 2, 'tid' => $tid, 'admin' => '', 'message' => 'Thanks.', 'date' => ago($quiet)],
        ]);
    }
    Memory::refreshTicket(301);
    Memory::refreshTicket(302);
    for ($i = 0; $i < 30; $i++) {
        Capsule::table(Memory::TABLE)->insert(['source_type' => 'ticket', 'source_id' => 9000 + $i, 'client_id' => 9, 'status' => 'Open', 'message_count' => 1, 'ended_at' => ago(1), 'ai_state' => 'pending', 'sig' => 'x', 'created_at' => ago(1), 'updated_at' => ago(1)]);
    }
    $due = array_map(function ($r) { return (int) $r->source_id; }, Memory::dueForSummary(5));
    check(in_array(301, $due, true) && in_array(302, $due, true), 'short and still active conversations do not hold up a summary that is due');
    Capsule::table(Memory::TABLE)->where('source_id', '>=', 9000)->delete();

    Capsule::table(Memory::TABLE)->where('source_type', 'ticket')->where('source_id', 301)->update(['ai_state' => 'failed', 'ai_attempts' => 5, 'ai_next_at' => ago(-600)]);
    Capsule::table('tblticketreplies')->insert(['id' => 30103, 'tid' => 301, 'admin' => '', 'message' => 'One more thing.', 'date' => ago(18)]);
    Memory::refreshTicket(301);
    $again = Memory::row('ticket', 301);
    check((int) $again->ai_attempts === 0 && $again->ai_next_at === null && $again->ai_state === 'pending', 'a new message gives a summary that kept failing a fresh start');

    CloudProvider::$throw = new \Exception('Provider timed out.', 504);
    CloudProvider::$calls = [];
    $run = Memory::cron(true);
    check($run['errors'] === 1 && count(CloudProvider::$calls) === 1, 'one failed summary ends the run, so a slow Cloud cannot hold the cron');
    CloudProvider::$throw = null;
    check(Memory::cron(false)['refreshed'] === 0, 'a run with nothing changed rebuilds nothing');

    Memory::promptBlock(7, 'ticket', 100, 'site down'); // every row up to date
    Capsule::connection()->flushQueryLog();
    Capsule::connection()->enableQueryLog();
    Memory::promptBlock(7, 'ticket', 100, 'site down');
    $reads = count(Capsule::connection()->getQueryLog());
    Capsule::connection()->disableQueryLog();
    check($reads > 0 && $reads <= 10, "customer memory for a prompt takes few database reads ({$reads})");
    // Back to the state before this section.
    Capsule::table('tblticketreplies')->whereIn('tid', [300, 301, 302])->delete();
    Capsule::table('tbltickets')->whereIn('id', [300, 301, 302])->delete();
    Capsule::table('tblclients')->where('id', 9)->delete();
    Capsule::table(Memory::TABLE)->delete();
    foreach ($kept as $row) {
        Capsule::table(Memory::TABLE)->insert((array) $row);
    }
    CloudProvider::$connected = false;
    CloudProvider::$calls = [];

    // ------------------------------------------------------------------ 9. linked chat, per-person memory, panel, numbers, drafts, KB, keep age
    echo "Linked chat, per-person memory, panel\n";
    check(Memory::stampUser(['sahdev_user' => 99, 'sahdev_ticket' => 5, 'name' => 'x'], 7) === ['name' => 'x'], 'a visitor cannot set the connector\'s own chat keys');
    $chat(70, 'client_livechat', 7, 'escalated_ticket', 300, [['user', 'LINKED_CHAT_LINE billing question'], ['assistant', 'I opened a ticket for you']]);
    Memory::linkChat(70, 100);
    $mv = ContextEngine::memoryView(100);
    check($mv['engine'] === 'v2' && $mv['this'] && $mv['this']['type'] === 'ticket' && (int) $mv['this']['id'] === 100, 'the panel shows this ticket\'s own memory');
    check(!empty($mv['items']) && $mv['items'][0]['type'] === 'chat' && (int) $mv['items'][0]['id'] === 70 && $mv['items'][0]['linked'] === true, 'the chat that became this ticket comes first');
    $ids = array_map(function ($i) { return $i['type'] . $i['id']; }, $mv['items']);
    check(in_array('ticket101', $ids, true) && !in_array('ticket102', $ids, true), 'the panel lists the customer\'s other tickets, never another customer\'s');

    Capsule::table('tbltickets')->insert(['id' => 104, 'tid' => 'ABC-104', 'userid' => 7, 'contactid' => 3, 'title' => 'CONTACT_ONLY ticket', 'message' => 'contact person text', 'status' => 'Open', 'date' => ago(200), 'lastreply' => ago(100)]);
    check(strpos(Memory::promptBlock(7, 'ticket', 100, ''), 'ABC-104') !== false, 'account memory: the whole account\'s tickets');
    Capsule::table('tblsahdevcli_settings')->update(['context_memory_scope' => 'contact']); Memory::flush();
    $own = Memory::promptBlock(7, 'ticket', 100, '');
    check(strpos($own, 'ABC-104') === false && strpos($own, 'ABC-101') !== false, 'per-person memory: another contact\'s ticket is left out, the same person\'s stays');
    check(substr_count($own, 'Live chat, ') === 1 && strpos($own, 'LINKED_CHAT_LINE') !== false, 'per-person memory: chats of an unknown person are left out, the chat that became this ticket stays');
    $contact = Memory::promptBlock(7, 'ticket', 104, '');
    check(strpos($contact, 'ABC-100') === false && strpos($contact, 'ABC-101') === false, 'per-person memory: the contact sees only their own');
    Capsule::table('tblsahdevcli_settings')->update(['context_memory_scope' => 'account']); Memory::flush();

    echo "Engine numbers, staff drafts, knowledgebase\n";
    $st = ContextEngine::stats(30);
    check($st['ticket'] && $st['ticket']['n'] > 0 && $st['ticket']['before'] > 0 && $st['chat'] && $st['chat']['n'] > 0, 'Engine 1 vs Engine 2 sizes are counted for tickets and chats');
    check($st['memory'] && $st['memory']['rows'] > 0 && $st['keep_days'] === 90 && $st['scope'] === 'account', 'memory counts, keep age and scope are reported');
    $sug = \SahdevCloud\Lib\ChatService::suggestContext(60);
    check(!empty($sug['success']) && strpos((string) $sug['request']['client_context'], 'CUSTOMER MEMORY') !== false && $sug['request']['route_override'] === 'route-3', 'staff chat drafts get customer memory');
    $kb = ContextEngine::kbQuery(Capsule::table('tbltickets')->where('id', 100)->first());
    check(strpos($kb, 'Customer reply 15') !== false && strpos($kb, 'Sent from my iPhone') === false && mb_strlen($kb) <= 500, 'knowledgebase search reads the latest customer reply, cleaned');
    Capsule::table('tbltickets')->insert(['id' => 105, 'tid' => 'ABC-105', 'userid' => 7, 'title' => 'Site slow', 'message' => 'Hello, the site is slow today.', 'status' => 'Open', 'date' => ago(100), 'lastreply' => ago(90)]);
    Capsule::table('tblticketreplies')->insert(['id' => 60, 'tid' => 105, 'admin' => '', 'message' => "Now I see this:\nPHP Fatal error: Allowed memory size of 134217728 bytes exhausted", 'date' => ago(90)]);
    check(strpos(ContextEngine::kbQuery(Capsule::table('tbltickets')->where('id', 105)->first()), 'PHP Fatal error') === 0, 'knowledgebase search starts with the error line');

    echo "Keep age\n";
    Capsule::table('tblsahdevcli_settings')->update(['context_memory_keep_days' => 5000]); Memory::flush();
    check(Memory::keepDays() === 3650, 'the keep age is at most 3650 days');
    Capsule::table('tblsahdevcli_settings')->update(['context_memory_keep_days' => 0]); Memory::flush();
    check(Memory::keepDays() === 90, 'no keep age means 90 days');
    Capsule::table('tblsahdevcli_settings')->update(['context_memory_keep_days' => 1]); Memory::flush();
    check(Memory::keepDays() === 1 && Memory::days() === 1, 'prompts never look past the keep age');
    check(Memory::row('ticket', 101) !== null && Memory::row('ticket', 102) !== null, 'old and other memory exist before the cleanup');
    Capsule::table('tbltickets')->where('id', 102)->delete();
    check(Memory::purge() >= 2, 'the cleanup deletes rows');
    check(Memory::row('ticket', 101) === null && Memory::row('ticket', 100) !== null, 'memory older than the keep age is deleted, recent memory stays');
    check(Memory::row('ticket', 102) === null, 'memory of a ticket deleted in WHMCS is deleted');
    Memory::cron(false);
    check(Memory::row('ticket', 101) === null, 'the next run does not bring old memory back');
    check(Memory::forgetTicket(100) === 1 && Memory::row('ticket', 100) === null, 'a deleted ticket is forgotten at once');
    check(Memory::forgetClient(7) > 0 && Capsule::table(Memory::TABLE)->where('client_id', 7)->count() === 0, 'a deleted client is forgotten at once');
    Capsule::table('tblsahdevcli_settings')->update(['context_memory_keep_days' => 90]); Memory::flush();

    Capsule::table('tblsahdevcli_settings')->update(['context_engine' => 'v1']);
    ContextEngine::reset();
    check(!ContextEngine::isV2() && strpos((new TicketDataExtractor(100, 1))->getContext(false)['services_summary'], 'CUSTOMER MEMORY') === false, 'switching back to Engine 1 restores the old context');

    // ---- 12. A helpdesk's automatic staff message after every customer message is read once
    $auto = '<p>This ticket has been assigned to staff and is in their action list. Please reply only to add details.</p>';
    Capsule::table('tbltickets')->insert(['id' => 400, 'tid' => 'ABC-400', 'userid' => 8, 'title' => 'Mail bounces', 'message' => 'Mail to my client bounces.', 'status' => 'Open', 'date' => ago(500), 'lastreply' => ago(5)]);
    foreach ([
        4001 => ['System', $auto], 4002 => ['', 'It still bounces, see the error.'], 4003 => ['System', "This ticket has been assigned  to staff and is in their action list.\nPlease reply only to add details."],
        4004 => ['Priya', 'Done.'], 4005 => ['', 'Not fixed yet.'], 4006 => ['System', $auto], 4007 => ['Priya', 'Done.'],
    ] as $id => $r) {
        Capsule::table('tblticketreplies')->insert(['id' => $id, 'tid' => 400, 'admin' => $r[0], 'message' => $r[1], 'date' => ago(4500 - $id)]);
    }
    check(\SahdevCloud\Lib\DraftRefine::repeats(400) === [4003, 4006], 'copies of an automatic staff message are found, whatever their spacing; a short answer sent twice is not');
    $read = array_column((new TicketDataExtractor(400, 1))->getContext(false)['messages'], 'message');
    check(count($read) === 6 && count(preg_grep('/assigned to staff/', $read)) === 1, 'a draft reads the automatic message once, and real messages take the free places');
    $listed = array_column(\SahdevCloud\Lib\DraftRefine::messages(400), 'id');
    check($listed === [4007, 4005, 4004, 4002, 4001], '"Messages Sahdev reads" lists what a draft reads');
    check(\SahdevCloud\Lib\DraftRefine::repeats(100) === [] && \SahdevCloud\Lib\DraftRefine::repeats(0) === [], 'a ticket without repeats loses nothing');

    // ---- 13. A database that refuses 4-byte characters, as WHMCS's utf8mb3 connection does (6.10.48)
    $pdo = Capsule::connection()->getPdo();
    $pdo->sqliteCreateFunction('four_bytes', function ($v) { return preg_match('/[\x{10000}-\x{10FFFF}]/u', (string) $v) === 1 ? 1 : 0; }, 1);
    foreach (['INSERT', 'UPDATE'] as $on) {
        $pdo->exec("CREATE TRIGGER no4_{$on} BEFORE {$on} ON tblsahdevcli_conversation_memory WHEN four_bytes(NEW.digest) OR four_bytes(NEW.summary) OR NEW.ref = 'BROKEN' BEGIN SELECT RAISE(ABORT, 'Conversion from collation utf8mb3_unicode_ci impossible'); END");
    }
    $emoji = html_entity_decode('&#128545;');
    $texts = [500 => 'Still down &#128545;&#128545;', 501 => 'Cannot be saved', 502 => 'A quiet ticket'];
    foreach ($texts as $id => $text) {
        Capsule::table('tbltickets')->insert(['id' => $id, 'tid' => $id === 501 ? 'BROKEN' : 'ABC-' . $id, 'userid' => 8, 'title' => 'T' . $id, 'message' => $text, 'status' => 'Open', 'date' => ago(600 - $id + 1), 'lastreply' => ago(600 - $id)]);
    }
    Capsule::table('tbltickets')->where('id', 500)->update(['status' => 'Closed']);
    foreach ([5001, 5002] as $n) { Capsule::table('tblticketreplies')->insert(['id' => $n, 'tid' => 500, 'admin' => '', 'message' => 'Any news? ' . $n, 'date' => ago(100)]); }
    CloudProvider::$connected = true;
    CloudProvider::$throw = null;
    CloudProvider::$summary = 'The customer is angry ' . $emoji;
    \SahdevCloud\Lib\ModuleLogger::$lines = [];
    $run = Memory::cron(true);
    check($run['errors'] === 0, 'an emoji or a bad conversation does not stop the memory job: ' . json_encode($run));
    check(strpos((string) Memory::row('ticket', 500)->digest, 'Still down &#128545;&#128545;') !== false, 'the emoji is kept as its code');
    check(Memory::row('ticket', 502) !== null && Memory::row('ticket', 501) === null && !isset(Memory::ticketRows([501])[501]), 'only the conversation that cannot be saved is left out');
    check(strpos(json_encode(\SahdevCloud\Lib\ModuleLogger::$lines), 'Could not save ticket 501') !== false, 'the log names it');
    check(Memory::summarize(Memory::row('ticket', 500)) === true && Memory::row('ticket', 500)->summary === 'The customer is angry &#128545;', 'a summary with an emoji is saved too');
    check(\SahdevCloud\Lib\ChatService::safeStorageText("cut \xF0\x9F\x98 here") === 'cut ? here', 'half a character does not break it');

    echo $failures === 0 ? "PASS: all {$passes} checks\n" : "FAIL: {$failures} of " . ($passes + $failures) . " checks\n";
    exit($failures === 0 ? 0 : 1);
}
