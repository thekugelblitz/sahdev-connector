<?php
// Opening the Admin Ops Copilot page adds no thread; the first message creates or reuses exactly one.
require __DIR__ . '/copilot_fixture.php';
require dirname(__DIR__) . '/hooks.php';
require dirname(__DIR__) . '/controllers/AdminController.php';
use WHMCS\Database\Capsule;
use SahdevCloud\Lib\ChatService;
use SahdevCloud\Lib\CopilotHttpFixture as Http;

error_reporting(E_ALL);
set_error_handler(function ($level, $message, $file, $line) {
    if ($level & error_reporting()) throw new ErrorException($message, 0, $level, $file, $line);
});
$checks = 0;
function expect($condition, $message) { global $checks; $checks++; if (!$condition) throw new RuntimeException($message); }
function reply($content) { return ['status' => 'success', 'content' => $content, 'tool_calls' => []]; }
function sessions() { return Capsule::$rows['tblsahdevcli_chat_sessions']; }
function emptySessions() {
    $used = array_column(Capsule::$rows['tblsahdevcli_chat_messages'], 'session_id');
    return array_values(array_filter(sessions(), function ($s) use ($used) { return !in_array($s['id'], $used); }));
}

$reflection = new ReflectionClass(\SahdevCloud\Controllers\AdminController::class);
$controller = $reflection->newInstanceWithoutConstructor();
$property = $reflection->getProperty('moduleVars');
$property->setAccessible(true);
$property->setValue($controller, ['modulelink' => 'addonmodules.php?module=sahdevcloud']);
function visit($controller, array $get) { $_GET = $get; return $controller->admin_copilot(); }
$noThread = 'let copilotSessionUuid = "";';

// 1. Menu clicks and tab visits without &session= add no thread.
visit($controller, []);
$console = visit($controller, ['subtab' => 'console']);
visit($controller, ['subtab' => 'console', 'new_session' => '1']);
visit($controller, ['subtab' => 'journal']);
visit($controller, ['subtab' => 'takeover']);
expect(count(sessions()) === 0, 'Opening the page twice, and each tab, without a session adds no thread');
expect(strpos($console, $noThread) !== false, 'The console starts with no thread, so its first message creates one');
expect(strpos($console, 'New Ops Thread</strong>') !== false && strpos($console, 'Session UUID:') === false, 'A console with no thread yet shows no session id');

// 2. The first message creates exactly one thread; the next one stays in it.
Http::$responses = [reply('First reply')];
$one = ChatService::handleAdminMessage(1, '', 'Fixture first message');
expect(count(sessions()) === 1 && $one['session_uuid'] === sessions()[0]['session_uuid'], 'The first message creates exactly one thread and returns it');
Http::$responses = [reply('Second reply')];
$two = ChatService::handleAdminMessage(1, $one['session_uuid'], 'Fixture follow-up');
expect(count(sessions()) === 1 && $two['session_id'] === $one['session_id'], 'The next message stays in that thread');
expect(emptySessions() === [], 'No empty thread is left behind');

// 3. A link to the thread opens it and adds nothing; another admin's link opens nothing.
$html = visit($controller, ['subtab' => 'console', 'session' => $one['session_uuid']]);
expect(strpos($html, 'let copilotSessionUuid = ' . json_encode($one['session_uuid']) . ';') !== false && strpos($html, 'Fixture first message') !== false, 'A &session= link opens its thread');
visit($controller, ['subtab' => 'console']);
expect(count(sessions()) === 1, 'Revisiting without a session still adds no thread');
$_SESSION['adminid'] = 2;
$foreign = visit($controller, ['subtab' => 'console', 'session' => $one['session_uuid']]);
$_SESSION['adminid'] = 1;
expect(strpos($foreign, $noThread) !== false && strpos($foreign, 'Fixture first message') === false && count(sessions()) === 1, "Another admin's thread link opens nothing and adds nothing");

// 4. A thread left empty by an older version is reused by its first message, not duplicated.
$legacy = ChatService::getOrCreateAdminSession(1);
visit($controller, ['subtab' => 'console', 'session' => $legacy['session_uuid']]);
visit($controller, ['subtab' => 'console', 'session' => $legacy['session_uuid']]);
expect(count(sessions()) === 2 && count(emptySessions()) === 1, 'Opening an empty thread twice keeps one empty thread');
Http::$responses = [reply('Reused reply')];
$reused = ChatService::handleAdminMessage(1, $legacy['session_uuid'], 'Fixture reuse');
expect($reused['session_id'] === (int) $legacy['id'] && count(sessions()) === 2 && emptySessions() === [], 'The first message reuses the empty thread it was sent from');

echo "PASS: $checks Copilot empty-thread checks (page visits add no thread, the first message creates or reuses one, thread links, other admins).\n";
