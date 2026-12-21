<?php
// A fresh process is required because the production endpoint exits after its JSON response.
require __DIR__ . '/copilot_fixture.php';
$mode = $argv[1] ?? 'message';
$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST = ['action' => 'copilot_send_message', 'token' => 'fixture-csrf', 'message' => 'Hello'];
\SahdevCloud\Lib\CopilotHttpFixture::$responses = [['status' => 'success', 'content' => 'Copilot works without Ticket AI', 'tool_calls' => []]];
if ($mode === 'missing_token') unset($_POST['token']);
if ($mode === 'invalid_token') $_POST['token'] = 'wrong';
if ($mode === 'forbidden') {
    $_SESSION['adminid'] = 2;
    \WHMCS\Database\Capsule::$rows['tblsahdevcli_role_permissions'] = [['id'=>1, 'role_id'=>2, 'permissions_json'=>json_encode(['copilot_use'=>false])]];
}
if ($mode === 'empty_message') $_POST['message'] = '';
// What ui/client-memory.js sends: no ticket_id. The answer must come from ClientMemoryPage, past every gate of ajax.php.
if (strpos($mode, 'client_memory') === 0) {
    $_POST = ['sahdev_act' => 'client_memory', 'token' => 'fixture-csrf', 'op' => 'view', 'client_id' => 0];
    if ($mode === 'client_memory_forbidden') {
        $_SESSION['adminid'] = 2;
        \WHMCS\Database\Capsule::$rows['tblsahdevcli_role_permissions'] = [['id'=>1, 'role_id'=>2, 'permissions_json'=>json_encode(['client_memory'=>false])]];
    }
}
// copilot_stream runs the same tools (hosting-panel changes too): never by GET, never without the CSRF token.
if ($mode === 'stream_get') { $_SERVER['REQUEST_METHOD'] = 'GET'; $_POST['action'] = 'copilot_stream'; unset($_POST['token']); }
if ($mode === 'stream_no_token') { $_POST['action'] = 'copilot_stream'; unset($_POST['token']); }
if ($mode === 'execute' || $mode === 'rollback') {
    $session = \SahdevCloud\Lib\ChatService::getOrCreateAdminSession(1);
    $_POST['action'] = 'copilot_execute_op';
    $_POST['action_key'] = 'ticket_change_status';
    $_POST['session_id'] = $session['id'];
    $_POST['params'] = json_encode(['ticket_id' => 12, 'status' => 'Closed']);
    $proposal = \SahdevCloud\Lib\SafeOpsService::handleOperationRequest('ticket_change_status', ['ticket_id'=>12, 'status'=>'Closed'], 1, $session['id']);
    $_POST['proposal_id'] = $proposal['proposal_id'];
    if ($mode === 'rollback') {
        $result = \SahdevCloud\Lib\SafeOpsService::executeConfirmedOperation('ticket_change_status', ['ticket_id' => 12, 'status' => 'Closed'], 1, $session['id'], null, $proposal['proposal_id']);
        $_POST['action'] = 'copilot_rollback_op';
        $_POST['journal_id'] = $result['journal_id'];
    }
}
$_REQUEST = $_POST;
require dirname(__DIR__) . '/ajax.php';
