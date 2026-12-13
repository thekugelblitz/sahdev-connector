<?php
/**
 * Offline regression: the staff app's ticket extras (lib/MobileTicketExtras.php).
 * mobile_ticket_inserts: WHMCS predefined replies with [NAME], [FIRSTNAME] and [EMAIL] filled in and
 * WHMCS's HTML escaping undone, knowledge base links (translations left out), Sahdev saved replies
 * only with the canned_kb permission, and a search. mobile_ticket_ai_tool: each op needs the same
 * Sahdev permission as the WHMCS panel's action; unknown ops and tickets are refused; the state
 * answer says what this admin may use. Real SQL on in-memory SQLite through illuminate/database.
 *
 *   php scratch/test_mobile_ticket_extras.php
 */

namespace SahdevCloud\Lib {
    class ModuleLogger
    {
        public static $errors = [];
        public static function error($source, $message) { self::$errors[] = $message; }
    }
    class PermissionService
    {
        const PERM_SUMMARIZER = 'summarizer';
        const PERM_HISTORICAL_CTX = 'historical_context';
        const PERM_CANNED_KB = 'canned_kb';
        const PERM_TOOLS_EXECUTE = 'tools_execute';
        const PERM_KNOWLEDGE_MANAGE = 'knowledge_manage';
        const PERM_TICKET_AI = 'ticket_ai';
        public static $perms = [];
        public static function hasPermission(int $adminId, string $perm): bool { return in_array($perm, self::$perms, true); }
    }
    class AIController
    {
        public static $calls = [];
        private $ticketId;
        public function __construct($ticketId, $adminId) { $this->ticketId = $ticketId; }
        public function generateSummary() { self::$calls[] = 'generateSummary'; return ['status' => 'success', 'summary' => 'New summary']; }
        public function deleteSummary() { self::$calls[] = 'deleteSummary'; return ['status' => 'success']; }
        public function getSummary() { return 'Saved summary'; }
        public function generateHistoricalContext($limit) { self::$calls[] = "generateHistoricalContext:{$limit}"; return ['status' => 'error', 'message' => 'No previous tickets found for this client.']; }
        public function deleteHistoricalContext() { return ['status' => 'success']; }
        public function getHistoricalContext() { return null; }
        public function generateCannedTemplate($text) { self::$calls[] = 'generateCannedTemplate'; return ['status' => 'success', 'template' => 'Hi {name}, ' . $text]; }
        public function saveCannedResponse($title, $text) { self::$calls[] = "saveCannedResponse:{$title}"; return ['status' => 'success', 'message' => 'Canned response saved successfully.']; }
        public function saveKbArticle($title, $text) { self::$calls[] = "saveKbArticle:{$title}"; return ['status' => 'success', 'message' => 'Saved as a KB draft.']; }
    }
    class MobileAccess
    {
        public static $calls = [];
        public static $answer = ['result' => 'success'];
        public static function runAs($command, array $params, int $adminId): array { self::$calls[] = [$command, $params, $adminId]; return self::$answer; }
        public static function apiMessage(array $res): string { return (string) ($res['message'] ?? 'WHMCS refused the request.'); }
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

    $src = preg_replace('/^\s*require_once [^\n]*\n/m', '', file_get_contents(dirname(__DIR__) . '/lib/MobileTicketExtras.php'));
    eval('?>' . $src);

    use SahdevCloud\Lib\AIController;
    use SahdevCloud\Lib\MobileTicketExtras as X;
    use SahdevCloud\Lib\PermissionService as P;
    use WHMCS\Database\Capsule;

    $failures = 0;
    $passes = 0;
    function check($cond, string $label): void
    {
        global $failures, $passes;
        if ($cond) { $passes++; echo "  [PASS] {$label}\n"; } else { $failures++; echo "  [FAIL] {$label}\n"; }
    }

    $s = Capsule::schema();
    $s->create('tbltickets', function ($t) { $t->increments('id'); $t->string('tid')->default(''); $t->integer('userid'); $t->string('name')->default(''); $t->string('email')->default(''); $t->text('message')->default(''); $t->string('editor')->default('plain'); });
    $s->create('tblticketreplies', function ($t) { $t->increments('id'); $t->integer('tid'); $t->text('message'); $t->string('editor')->default('plain'); });
    $s->create('tblclients', function ($t) { $t->increments('id'); $t->string('firstname'); $t->string('lastname'); $t->string('email'); });
    $s->create('tblticketpredefinedcats', function ($t) { $t->increments('id'); $t->integer('parentid')->default(0); $t->string('name'); });
    $s->create('tblticketpredefinedreplies', function ($t) { $t->increments('id'); $t->integer('catid'); $t->string('name'); $t->text('reply'); });
    $s->create('tblknowledgebase', function ($t) { $t->increments('id'); $t->string('title'); $t->text('article'); $t->integer('parentid')->default(0); });
    $s->create('tblconfiguration', function ($t) { $t->string('setting'); $t->text('value'); });
    $s->create('tblsahdevcli_canned_responses', function ($t) { $t->increments('id'); $t->string('title'); $t->text('template_text'); });

    Capsule::table('tblclients')->insert(['id' => 1, 'firstname' => 'Ananya', 'lastname' => 'Iyer', 'email' => 'ananya@example.in']);
    Capsule::table('tbltickets')->insert([['id' => 10, 'userid' => 1, 'name' => '', 'email' => ''], ['id' => 11, 'userid' => 0, 'name' => 'Ravi Kumar', 'email' => 'ravi@example.com']]);
    Capsule::table('tblticketpredefinedcats')->insert(['id' => 1, 'name' => 'Billing &amp; refunds']);
    Capsule::table('tblticketpredefinedreplies')->insert([
        ['id' => 1, 'catid' => 1, 'name' => 'Refund sent', 'reply' => 'Hi [FIRSTNAME], your refund is on its way to [EMAIL]. Thanks &amp; regards'],
        ['id' => 2, 'catid' => 1, 'name' => 'DNS change', 'reply' => 'Dear [NAME], DNS changes take up to 24 hours.'],
    ]);
    Capsule::table('tblknowledgebase')->insert([
        ['id' => 3, 'title' => 'Point your domain', 'article' => 'Set the nameservers', 'parentid' => 0],
        ['id' => 4, 'title' => 'Dirigez votre domaine', 'article' => 'FR', 'parentid' => 3],
    ]);
    Capsule::table('tblconfiguration')->insert(['setting' => 'SystemURL', 'value' => 'https://billing.example.com/']);
    Capsule::table('tbltickets')->where('id', 10)->update(['tid' => 'ABC-10', 'message' => 'My site is down &amp; slow', 'editor' => 'markdown']);
    Capsule::table('tblticketreplies')->insert([['id' => 70, 'tid' => 10, 'message' => 'We are on it.', 'editor' => 'plain'], ['id' => 71, 'tid' => 11, 'message' => 'Other ticket', 'editor' => 'plain']]);
    $GLOBALS['activity'] = [];
    function logActivity($msg) { $GLOBALS['activity'][] = $msg; }
    Capsule::table('tblsahdevcli_canned_responses')->insert(['id' => 1, 'title' => 'Server reboot', 'template_text' => 'We rebooted it.']);

    echo "=== STAFF APP TICKET EXTRAS ===\n\n[1/4] Insert: predefined replies, knowledge base, saved replies...\n";
    $r = X::handle('mobile_ticket_inserts', 1, ['ticket_id' => 10]);
    $byId = array_column($r['predefined'], null, 'id');
    check($r['status'] === 'success' && count($r['predefined']) === 2, 'both predefined replies are offered');
    check($byId[1]['text'] === 'Hi Ananya, your refund is on its way to ananya@example.in. Thanks & regards', '[FIRSTNAME] and [EMAIL] filled from the client; WHMCS escaping undone');
    check($byId[2]['text'] === 'Dear Ananya Iyer, DNS changes take up to 24 hours.' && $byId[1]['category'] === 'Billing & refunds', '[NAME] is the full name; the category comes along');
    check(array_column($r['kb'], 'id') === [3], 'a translation is not listed as its own article');
    check($r['kb'][0]['url'] === 'https://billing.example.com/knowledgebase.php?action=displayarticle&id=3', 'the article link is the WHMCS client-area address');
    check($r['saved'] === [], 'Sahdev saved replies need the canned_kb permission');
    P::$perms = ['canned_kb'];
    $r = X::handle('mobile_ticket_inserts', 1, ['ticket_id' => 10, 'q' => 'refund']);
    check(array_column($r['predefined'], 'id') === [1] && $r['kb'] === [] && $r['saved'] === [], 'a search narrows every list');
    check(count(X::handle('mobile_ticket_inserts', 1, ['ticket_id' => 10])['saved']) === 1, 'with canned_kb the saved replies come along');
    $g = X::handle('mobile_ticket_inserts', 1, ['ticket_id' => 11]);
    check(array_column($g['predefined'], 'text', 'id')[1] === 'Hi Ravi, your refund is on its way to ravi@example.com. Thanks & regards', 'a guest ticket fills the fields from the name and email on the ticket');
    check((X::handle('mobile_ticket_inserts', 1, ['ticket_id' => 99])['error_code'] ?? '') === 'not_found', 'an unknown ticket is refused');

    echo "\n[2/4] AI panel extras keep to the WHMCS panel's permissions...\n";
    P::$perms = [];
    $st = X::handle('mobile_ticket_ai_tool', 1, ['ticket_id' => 10, 'op' => 'state']);
    check($st['status'] === 'success' && $st['can'] === ['summary' => false, 'history' => false, 'knowledge' => false, 'checks' => false, 'memory' => false], 'state with no Sahdev permissions offers nothing');
    check((X::handle('mobile_ticket_ai_tool', 1, ['ticket_id' => 10, 'op' => 'memory'])['error_code'] ?? '') === 'forbidden', 'the memory tab needs the ticket AI permission');
    check($st['summary'] === '' && $st['checks'] === null && $st['is_client'] === true, 'nothing is read that the admin may not see');
    check((X::handle('mobile_ticket_ai_tool', 1, ['ticket_id' => 10, 'op' => 'summary_make'])['error_code'] ?? '') === 'forbidden' && !AIController::$calls, 'summary_make needs the summarizer permission');
    check((X::handle('mobile_ticket_ai_tool', 1, ['ticket_id' => 10, 'op' => 'drop_tables'])['error_code'] ?? '') === 'invalid', 'an unknown op is refused');
    P::$perms = ['summarizer', 'historical_context', 'knowledge_manage'];
    $st = X::handle('mobile_ticket_ai_tool', 1, ['ticket_id' => 10, 'op' => 'summary_make']);
    check(AIController::$calls === ['generateSummary'] && $st['summary'] === 'Saved summary' && $st['can']['summary'] === true, 'summary_make runs the panel summary and answers the new state');
    $h = X::handle('mobile_ticket_ai_tool', 1, ['ticket_id' => 10, 'op' => 'history_make']);
    check(($h['error_code'] ?? '') === 'failed' && $h['message'] === 'No previous tickets found for this client.', 'a refusal from the AI comes back as its message');
    check(X::handle('mobile_ticket_ai_tool', 1, ['ticket_id' => 11, 'op' => 'state'])['is_client'] === false, 'a guest ticket is marked, so the app explains there is no history');

    echo "\n[3/4] Saved replies and KB drafts...\n";
    AIController::$calls = [];
    $t = X::handle('mobile_ticket_ai_tool', 1, ['ticket_id' => 10, 'op' => 'template', 'text' => 'your refund is sent']);
    check($t === ['status' => 'success', 'template' => 'Hi {name}, your refund is sent'], 'template answers the general version');
    $sv = X::handle('mobile_ticket_ai_tool', 1, ['ticket_id' => 10, 'op' => 'save_reply', 'title' => '<b>Refund</b>', 'text' => 'Sent.']);
    check($sv['status'] === 'success' && in_array('saveCannedResponse:Refund', AIController::$calls, true), 'save_reply stores it, title without markup');
    $kb = X::handle('mobile_ticket_ai_tool', 1, ['ticket_id' => 10, 'op' => 'save_kb', 'title' => 'Refunds', 'text' => 'How refunds work']);
    check($kb['status'] === 'success' && in_array('saveKbArticle:Refunds', AIController::$calls, true), 'save_kb stores a KB draft');

    echo "\n[4/4] Editing a message, as on the WHMCS ticket page...\n";
    $g = X::handle('mobile_ticket_message', 1, ['ticket_id' => 10, 'reply_id' => 0]);
    check($g === ['status' => 'success', 'reply_id' => 0, 'message' => 'My site is down & slow', 'markdown' => true], 'the opening message is read as stored, WHMCS escaping undone');
    check((X::handle('mobile_ticket_message', 1, ['ticket_id' => 10, 'reply_id' => 71])['error_code'] ?? '') === 'not_found', 'a reply of another ticket is refused');
    $_SERVER['REQUEST_METHOD'] = 'GET';
    check((X::handle('mobile_ticket_message', 1, ['ticket_id' => 10, 'reply_id' => 70, 'op' => 'edit', 'message' => 'x'])['error_code'] ?? '') === 'method_not_allowed' && \SahdevCloud\Lib\MobileAccess::$calls === [], 'saving needs POST');
    $_SERVER['REQUEST_METHOD'] = 'POST';
    check((X::handle('mobile_ticket_message', 1, ['ticket_id' => 10, 'reply_id' => 70, 'op' => 'edit', 'message' => '  '])['error_code'] ?? '') === 'invalid', 'an empty message is refused');
    $e = X::handle('mobile_ticket_message', 3, ['ticket_id' => 10, 'reply_id' => 70, 'op' => 'edit', 'message' => ' We fixed it. ', 'markdown' => '1']);
    check($e['status'] === 'success' && \SahdevCloud\Lib\MobileAccess::$calls[0] === ['UpdateTicketReply', ['replyid' => 70, 'message' => 'We fixed it.', 'markdown' => true], 3], 'a reply is saved by UpdateTicketReply as the admin');
    X::handle('mobile_ticket_message', 3, ['ticket_id' => 10, 'reply_id' => 0, 'op' => 'edit', 'message' => 'Site down']);
    check(\SahdevCloud\Lib\MobileAccess::$calls[1] === ['UpdateTicket', ['ticketid' => 10, 'message' => 'Site down', 'markdown' => true], 3], 'the opening message is saved by UpdateTicket and stays Markdown');
    check($GLOBALS['activity'][0] === 'Sahdev app: edited reply #70 of ticket #ABC-10', 'the edit is in the WHMCS activity log');
    \SahdevCloud\Lib\MobileAccess::$answer = ['result' => 'error', 'message' => 'Reply ID Not Found'];
    check(X::handle('mobile_ticket_message', 3, ['ticket_id' => 10, 'reply_id' => 70, 'op' => 'edit', 'message' => 'y'])['message'] === 'Reply ID Not Found', 'a WHMCS refusal comes back as its message');
    check(\SahdevCloud\Lib\ModuleLogger::$errors === [], 'no errors logged');

    echo "\n" . ($failures === 0 ? "PASS: all {$passes} checks\n" : "FAILED: {$failures} failing, {$passes} passing\n");
    exit($failures === 0 ? 0 : 1);
}
