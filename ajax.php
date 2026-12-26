<?php

use WHMCS\Database\Capsule;

require_once __DIR__ . '/autoload.php';

/**
 * Sahdev AI - AJAX Endpoint
 * Secured entry point for analyzing tickets.
 */

// Initialize WHMCS securely if not already initialized
if (!defined("WHMCS")) {
    require_once dirname(__DIR__, 3) . '/init.php';
}

$action = isset($_REQUEST['action']) && $_REQUEST['action'] !== '' && $_REQUEST['action'] !== 'ajax_handler'
    ? (string) $_REQUEST['action']
    : (string) ($_REQUEST['sahdev_act'] ?? '');

// ── Cross-Origin Resource Sharing (CORS) for External Embed ────────────────
// Only the chat widget's own actions answer other sites (ChatService::corsOrigin).
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if (!empty($origin) && strpos($action, 'client_chat_') === 0) {
    try {
        $settings = Capsule::table('tblsahdevcli_settings')->first();
        $corsOrigin = \SahdevCloud\Lib\ChatService::corsOrigin(
            $origin,
            $action,
            !empty($settings->client_chat_external_embed_enabled),
            (string) ($settings->client_chat_cors_origins ?? '*')
        );

        if ($corsOrigin !== '') {
            header("Access-Control-Allow-Origin: {$corsOrigin}");
            header("Access-Control-Allow-Credentials: true");
            header("Access-Control-Allow-Methods: GET, POST, OPTIONS");
            header("Access-Control-Allow-Headers: Content-Type, X-Requested-With, Authorization, visitor-token, X-Visitor-Token");
            
            if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
                http_response_code(200);
                exit;
            }
        }
    } catch (\Throwable $e) {}
}

// Always ensure JSON output for this endpoint
header('Content-Type: application/json; charset=utf-8');
while (ob_get_level() > 0) {
    @ob_end_clean();
}

$isMobileAction = strpos($action, 'mobile_') === 0;

// Mobile CORS & Authorization headers
if ($isMobileAction || !empty($_SERVER['HTTP_AUTHORIZATION']) || !empty($_REQUEST['mobile_token']) || !empty($_SERVER['HTTP_X_MOBILE_TOKEN'])) {
    header("Access-Control-Allow-Origin: *");
    header("Access-Control-Allow-Methods: GET, POST, OPTIONS");
    header("Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With, mobile_token, X-Mobile-Token");
    if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
        http_response_code(200);
        exit;
    }
}

// Check if admin is logged in securely via session, WHMCS auth, or mobile bearer token
require_once __DIR__ . '/lib/PermissionService.php';
$adminId = \SahdevCloud\Lib\PermissionService::resolveCurrentAdminId();
if (!$adminId && !empty($_SESSION['adminid'])) {
    $adminId = (int) $_SESSION['adminid'];
}
$mobileToken = (string)($_REQUEST['mobile_token'] ?? '');
if (empty($mobileToken)) {
    $authHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? ($_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
    if (preg_match('/Bearer\s+(\S+)/i', $authHeader, $matches)) {
        $mobileToken = $matches[1];
    }
}
if (empty($mobileToken)) {
    $mobileToken = (string)($_SERVER['HTTP_X_MOBILE_TOKEN'] ?? ($_SERVER['HTTP_MOBILE_TOKEN'] ?? ''));
}
if (empty($mobileToken) && function_exists('apache_request_headers')) {
    $reqHeaders = apache_request_headers();
    if (isset($reqHeaders['Authorization']) && preg_match('/Bearer\s+(\S+)/i', $reqHeaders['Authorization'], $matches)) {
        $mobileToken = $matches[1];
    } elseif (isset($reqHeaders['X-Mobile-Token'])) {
        $mobileToken = (string)$reqHeaders['X-Mobile-Token'];
    } elseif (isset($reqHeaders['mobile_token'])) {
        $mobileToken = (string)$reqHeaders['mobile_token'];
    }
}

if (!empty($mobileToken)) {
    require_once __DIR__ . '/lib/MobileApiService.php';
    $mobileAdmin = \SahdevCloud\Lib\MobileApiService::validateToken($mobileToken);
    if ($mobileAdmin) {
        $adminId = (int) $mobileAdmin->id;
    }
}

// ── External Live Chat Embed Widget Script Serving (WHMCS-Synchronized) ───────
if ($action === 'embed_js' || $action === 'embed.js') {
    require_once __DIR__ . '/hooks.php';
    sahdevcloud_serve_embed_js();
    exit;
}
$isClientChatAction = in_array($action, [
    'client_chat_init', 'client_chat_message', 'client_chat_escalate',
    'client_chat_get_history', 'client_chat_load_session', 'client_chat_new_session',
    'client_chat_poll', 'client_chat_kb_search', 'client_chat_typing',
    'client_chat_summon', 'client_chat_rate_message', 'client_chat_fix',
    'client_chat_image', // 6.10.88: shows a visitor a picture of their own chat; reads only
], true);

$isPublicMobileAuth = in_array($action, ['mobile_login', 'mobile_qr_verify', 'mobile_apk_download'], true);

if (!$adminId && !$isClientChatAction && !$isPublicMobileAuth) {
    header('HTTP/1.1 403 Forbidden');
    echo json_encode([
        'status' => 'error',
        'message' => $isMobileAction ? 'Unauthorized: Mobile session expired or invalid. Please re-authenticate.' : 'Unauthorized Access. Please login as admin.'
    ]);
    exit;
}

// ── Dedicated Sahdev Mobile Live Support Handler (Android / Flutter) ────────
if ($isMobileAction) {
    try {
        require_once __DIR__ . '/lib/MobileApiService.php';

        // The app's token (not the WHMCS login cookie), then the WHMCS role and Sahdev permission per
        // action (MobileAccess::RULES): this block exits before the CSRF check and $actionPermissionMap.
        $accessBody = json_decode((string) @file_get_contents('php://input'), true);
        $response = \SahdevCloud\Lib\MobileAccess::tokenDenial($action, !empty($mobileAdmin))
            ?? \SahdevCloud\Lib\MobileAccess::denial($action, (int) $adminId, $_REQUEST + (is_array($accessBody) ? $accessBody : []));

        if ($response !== null) {
            // Denied: answered by the JSON echo below.
        } elseif ($action === 'mobile_login') {
            $username = (string)($_REQUEST['username'] ?? ($_POST['username'] ?? ''));
            $password = (string)($_REQUEST['password'] ?? ($_POST['password'] ?? ''));
            $deviceName = (string)($_REQUEST['device_name'] ?? ($_POST['device_name'] ?? 'Android Staff Phone'));
            if (empty($username) || empty($password)) {
                $rawInput = @file_get_contents('php://input');
                if (!empty($rawInput)) {
                    $jsonData = @json_decode($rawInput, true);
                    if (is_array($jsonData)) {
                        $username = $username ?: ($jsonData['username'] ?? '');
                        $password = $password ?: ($jsonData['password'] ?? '');
                        $deviceName = $deviceName ?: ($jsonData['device_name'] ?? 'Android Staff Phone');
                    }
                }
            }
            $response = \SahdevCloud\Lib\MobileApiService::authenticate($username, $password, $deviceName);
        } elseif ($action === 'mobile_qr_generate') {
            $response = \SahdevCloud\Lib\MobileApiService::generateQrPairingToken((int)$adminId);
        } elseif ($action === 'mobile_qr_status') {
            $tokenId = (int)($_REQUEST['token_id'] ?? 0);
            $response = \SahdevCloud\Lib\MobileApiService::checkQrStatus($tokenId, (int)$adminId);
        } elseif ($action === 'mobile_qr_verify') {
            $code = (string)($_REQUEST['code'] ?? ($_POST['code'] ?? ''));
            $deviceName = (string)($_REQUEST['device_name'] ?? ($_POST['device_name'] ?? 'Android Staff Phone'));
            if (empty($code)) {
                $rawInput = @file_get_contents('php://input');
                if (!empty($rawInput)) {
                    $jsonData = @json_decode($rawInput, true);
                    if (is_array($jsonData)) {
                        $code = $code ?: ($jsonData['code'] ?? '');
                        $deviceName = $deviceName ?: ($jsonData['device_name'] ?? 'Android Staff Phone');
                    }
                }
            }
            $response = \SahdevCloud\Lib\MobileApiService::verifyQrPairingToken($code, $deviceName);
        } elseif ($action === 'mobile_poll') {
            $filter = (string)($_REQUEST['filter'] ?? 'all');
            $afterMsgId = (int)($_REQUEST['after_msg_id'] ?? 0);
            $response = \SahdevCloud\Lib\MobileApiService::pollQueue((int)$adminId, $filter, $afterMsgId);
        } elseif ($action === 'mobile_chat_history') {
            $sessionId = (int)($_REQUEST['session_id'] ?? 0);
            $limit = (int)($_REQUEST['limit'] ?? 60);
            $response = \SahdevCloud\Lib\MobileApiService::getChatHistory($sessionId, $limit);
        } elseif ($action === 'mobile_chat_image') {
            // 6.10.88: one picture of a live chat for the staff app, as JSON like its other calls. Reads only.
            $response = \SahdevCloud\Lib\ChatImages::forApp((int) ($_REQUEST['session_id'] ?? 0), trim((string) ($_REQUEST['i'] ?? '')));
        } elseif ($action === 'mobile_send') {
            $sessionId = (int)($_REQUEST['session_id'] ?? 0);
            $message = (string)($_REQUEST['message'] ?? '');
            if (empty($message)) {
                $rawInput = @file_get_contents('php://input');
                if (!empty($rawInput)) {
                    $jsonData = @json_decode($rawInput, true);
                    if (is_array($jsonData)) {
                        $sessionId = $sessionId ?: (int)($jsonData['session_id'] ?? 0);
                        $message = $message ?: (string)($jsonData['message'] ?? '');
                    }
                }
            }
            // 6.10.94: pictures for the visitor, a JSON list of data: URLs, only from the POST body.
            $images = \SahdevCloud\Lib\CopilotImages::posted($_POST['images'] ?? null);
            $response = $images === null
                ? ['status' => 'error', 'message' => 'Only pictures can be added (PNG, JPEG, WebP or GIF).']
                : \SahdevCloud\Lib\MobileApiService::sendMessage($sessionId, (int)$adminId, $message, $images);
        } elseif ($action === 'mobile_chat_ban') {
            // 6.10.14: the staff app bans (hours 0), suspends (hours 1+) or lifts (lift=1) the chat's visitor.
            $in = $_POST;
            $raw = @file_get_contents('php://input');
            if ($raw !== false && $raw !== '' && is_array($json = json_decode($raw, true))) $in += $json;
            $res = \SahdevCloud\Lib\ChatService::banVisitor((int)($in['session_id'] ?? 0), (int)$adminId, !empty($in['lift']) ? null : (int)($in['hours'] ?? 0));
            $response = array_merge(['status' => ($res['success'] ?? false) ? 'success' : 'error'], $res);
        } elseif ($action === 'mobile_takeover') {
            $sessionId = (int)($_REQUEST['session_id'] ?? 0);
            $takeoverVal = $_REQUEST['takeover'] ?? ($_POST['takeover'] ?? '');
            if ($takeoverVal === '') {
                $rawInput = @file_get_contents('php://input');
                if (!empty($rawInput)) {
                    $jsonData = @json_decode($rawInput, true);
                    if (is_array($jsonData)) {
                        $sessionId = $sessionId ?: (int)($jsonData['session_id'] ?? 0);
                        $takeoverVal = $jsonData['takeover'] ?? false;
                    }
                }
            }
            $takeover = ($takeoverVal === '1' || $takeoverVal === 'true' || $takeoverVal === true);
            $response = \SahdevCloud\Lib\MobileApiService::takeoverSession($sessionId, (int)$adminId, $takeover);
        } elseif ($action === 'mobile_ai_suggest') {
            $sessionId = (int)($_REQUEST['session_id'] ?? 0);
            if ($sessionId <= 0) {
                $rawInput = @file_get_contents('php://input');
                if (!empty($rawInput)) {
                    $jsonData = @json_decode($rawInput, true);
                    if (is_array($jsonData)) {
                        $sessionId = (int)($jsonData['session_id'] ?? 0);
                    }
                }
            }
            $response = \SahdevCloud\Lib\MobileApiService::generateAiSuggestion($sessionId, (int)$adminId);
        } elseif ($action === 'mobile_client_info') {
            $clientId = (int)($_REQUEST['client_id'] ?? 0);
            $sessionId = (int)($_REQUEST['session_id'] ?? 0);
            $response = \SahdevCloud\Lib\MobileApiService::getClientDetails($clientId, $sessionId);
        } elseif ($action === 'mobile_chat_edit_msg') {
            $rawInput = @file_get_contents('php://input');
            $jsonData = !empty($rawInput) ? (@json_decode($rawInput, true) ?: []) : [];
            $sessionId = (int)($_REQUEST['session_id'] ?? ($jsonData['session_id'] ?? 0));
            $messageId = (int)($_REQUEST['message_id'] ?? ($jsonData['message_id'] ?? 0));
            $newText = (string)($_REQUEST['new_text'] ?? ($jsonData['new_text'] ?? ''));
            $notifyClient = !empty($_REQUEST['notify_client']) || !empty($jsonData['notify_client']);
            $response = \SahdevCloud\Lib\MobileApiService::editMessage($messageId, (int)$adminId, $newText, (bool)$notifyClient);
        } elseif ($action === 'mobile_chat_delete_msg') {
            $rawInput = @file_get_contents('php://input');
            $jsonData = !empty($rawInput) ? (@json_decode($rawInput, true) ?: []) : [];
            $sessionId = (int)($_REQUEST['session_id'] ?? ($jsonData['session_id'] ?? 0));
            $messageId = (int)($_REQUEST['message_id'] ?? ($jsonData['message_id'] ?? 0));
            $notifyClient = !empty($_REQUEST['notify_client']) || !empty($jsonData['notify_client']);
            $response = \SahdevCloud\Lib\MobileApiService::deleteMessage($messageId, (int)$adminId, (bool)$notifyClient);
        } elseif ($action === 'mobile_canned_responses') {
            $response = \SahdevCloud\Lib\MobileApiService::getCannedResponses();
        } elseif ($action === 'mobile_canned_responses_create') {
            $rawInput = @file_get_contents('php://input');
            $jsonData = !empty($rawInput) ? (@json_decode($rawInput, true) ?: []) : [];
            $title = (string)($_REQUEST['title'] ?? ($jsonData['title'] ?? ''));
            $shortcut = (string)($_REQUEST['shortcut'] ?? ($jsonData['shortcut'] ?? ''));
            $content = (string)($_REQUEST['content'] ?? ($jsonData['content'] ?? ''));
            $category = (string)($_REQUEST['category'] ?? ($jsonData['category'] ?? 'General'));
            $response = \SahdevCloud\Lib\MobileApiService::createCannedResponse((int)$adminId, $title, $shortcut, $content, $category);
        } elseif ($action === 'mobile_canned_responses_update') {
            $rawInput = @file_get_contents('php://input');
            $jsonData = !empty($rawInput) ? (@json_decode($rawInput, true) ?: []) : [];
            $id = (int)($_REQUEST['id'] ?? ($jsonData['id'] ?? 0));
            $title = (string)($_REQUEST['title'] ?? ($jsonData['title'] ?? ''));
            $shortcut = (string)($_REQUEST['shortcut'] ?? ($jsonData['shortcut'] ?? ''));
            $content = (string)($_REQUEST['content'] ?? ($jsonData['content'] ?? ''));
            $category = (string)($_REQUEST['category'] ?? ($jsonData['category'] ?? 'General'));
            $response = \SahdevCloud\Lib\MobileApiService::updateCannedResponse($id, $title, $shortcut, $content, $category);
        } elseif ($action === 'mobile_canned_responses_delete') {
            $rawInput = @file_get_contents('php://input');
            $jsonData = !empty($rawInput) ? (@json_decode($rawInput, true) ?: []) : [];
            $id = (int)($_REQUEST['id'] ?? ($jsonData['id'] ?? 0));
            $response = \SahdevCloud\Lib\MobileApiService::deleteCannedResponse($id);
        } elseif ($action === 'mobile_service_sso') {
            $rawInput = @file_get_contents('php://input');
            $jsonData = !empty($rawInput) ? (@json_decode($rawInput, true) ?: []) : [];
            $serviceId = (int)($_REQUEST['service_id'] ?? ($jsonData['service_id'] ?? 0));
            $response = \SahdevCloud\Lib\MobileApiService::getServiceSsoUrl((int)$adminId, $serviceId);
        } elseif ($action === 'mobile_my_stats') {
            // Only the signed-in admin's own card: the id comes from the token, never the request.
            $response = \SahdevCloud\Lib\StaffStats::forAdmin((int)$adminId, (int)($_REQUEST['weeks'] ?? 4));
        } elseif (strpos($action, 'mobile_copilot_') === 0) {
            // The admin-area Copilot (lib/MobileCopilot.php); the admin comes from the token, never the request.
            $cp = static function (string $k) { return $_POST[$k] ?? ($_REQUEST[$k] ?? ''); };
            $cpJson = static function ($v) { return is_array($v) ? $v : (json_decode((string) $v, true) ?: []); };
            try {
                if ($action === 'mobile_copilot_sessions') {
                    $response = \SahdevCloud\Lib\MobileCopilot::sessions((int) $adminId);
                } elseif ($action === 'mobile_copilot_history') {
                    $response = \SahdevCloud\Lib\MobileCopilot::history((int) $adminId, trim((string) $cp('session_uuid')));
                } elseif ($action === 'mobile_copilot_send') {
                    $response = \SahdevCloud\Lib\MobileCopilot::send((int) $adminId, trim((string) $cp('session_uuid')), (string) $cp('message'), $cpJson($cp('page_context')), \SahdevCloud\Lib\CopilotImages::posted($_POST['images'] ?? null) ?? ['']);
                } elseif ($action === 'mobile_copilot_image') {
                    $response = \SahdevCloud\Lib\CopilotImages::forApp((int) $adminId, trim((string) $cp('session_uuid')), trim((string) $cp('i')));
                } elseif ($action === 'mobile_copilot_delete') {
                    $response = \SahdevCloud\Lib\MobileCopilot::delete((int) $adminId, trim((string) $cp('session_uuid')));
                } elseif ($action === 'mobile_copilot_execute') {
                    $pwd = (string) $cp('admin_password');
                    $response = \SahdevCloud\Lib\MobileCopilot::execute((int) $adminId, trim((string) $cp('action_key')), $cpJson($cp('params')), (int) $cp('session_id'), $pwd === '' ? null : $pwd, (string) $cp('proposal_id'));
                } elseif ($action === 'mobile_copilot_rollback') {
                    $response = \SahdevCloud\Lib\MobileCopilot::rollback((int) $adminId, (int) $cp('journal_id'));
                } else {
                    $response = ['status' => 'error', 'message' => 'Unknown Copilot action.'];
                }
            } catch (\Throwable $e) {
                $response = ['status' => 'error', 'message' => $e->getMessage() === 'Copilot access is not permitted.' ? $e->getMessage() : 'Copilot could not answer. Try again.'];
            }
        } elseif ($action === 'mobile_top_problems') {
            // Last week's five biggest ticket topics (lib/TopProblems.php); no AI call.
            $response = \SahdevCloud\Lib\TopProblems::week();
        } elseif ($action === 'mobile_tickets') {
            $status = (string)($_REQUEST['status'] ?? ($jsonData['status'] ?? 'all'));
            $search = (string)($_REQUEST['search'] ?? ($jsonData['search'] ?? ''));
            $page = (int)($_REQUEST['page'] ?? ($jsonData['page'] ?? 1));
            $limit = (int)($_REQUEST['limit'] ?? ($jsonData['limit'] ?? 25));
            $sort = (string)($_REQUEST['sort'] ?? ($jsonData['sort'] ?? ''));
            $updatedSince = (string)($_REQUEST['updated_since'] ?? ($jsonData['updated_since'] ?? ''));
            $response = \SahdevCloud\Lib\MobileApiService::getTickets((int)$adminId, $status, $search, $page, $limit, $sort, $updatedSince);
        } elseif ($action === 'mobile_ticket_detail') {
            $ticketId = (int)($_REQUEST['ticket_id'] ?? ($jsonData['ticket_id'] ?? 0));
            $response = \SahdevCloud\Lib\MobileApiService::getTicketDetails((int)$adminId, $ticketId);
        } elseif ($action === 'mobile_ticket_image') {
            // 6.10.94: one picture attached to this ticket (MobileAccess::denial checked access to the ticket). Reads only.
            $response = \SahdevCloud\Lib\TicketPictures::forApp((int) $adminId, (int) ($_REQUEST['ticket_id'] ?? 0), trim((string) ($_REQUEST['i'] ?? '')));
        } elseif ($action === 'mobile_ticket_reply') {
            $rawInput = @file_get_contents('php://input');
            $jsonData = !empty($rawInput) ? (@json_decode($rawInput, true) ?: []) : [];
            $ticketId = (int)($_REQUEST['ticket_id'] ?? ($jsonData['ticket_id'] ?? 0));
            $message = (string)($_REQUEST['message'] ?? ($jsonData['message'] ?? ''));
            $isNote = !empty($_REQUEST['is_note']) || !empty($jsonData['is_note']);
            $newStatus = (string)($_REQUEST['status'] ?? ($jsonData['status'] ?? ''));
            // A reply queued in the app's offline mode names the last reply it saw (conflict rule in replyTicket).
            $basedOn = $_REQUEST['based_on_reply_id'] ?? ($jsonData['based_on_reply_id'] ?? null);
            $basedOn = ($basedOn === null || $basedOn === '') ? null : max(0, (int)$basedOn);
            $images = \SahdevCloud\Lib\CopilotImages::posted($_POST['images'] ?? null); // 6.10.94: only from the POST body
            $response = $images === null
                ? ['status' => 'error', 'message' => 'Only pictures can be added (PNG, JPEG, WebP or GIF).']
                : \SahdevCloud\Lib\MobileApiService::replyTicket((int)$adminId, $ticketId, $message, (bool)$isNote, $newStatus ?: null, $basedOn, $images);
        } elseif ($action === 'mobile_autopilot_send' || $action === 'mobile_autopilot_draft') {
            // "Send draft" from a ticket notification: the app reads the draft (its text and revision), then
            // sends that exact Autopilot draft as the reply.
            $rawInput = @file_get_contents('php://input');
            $jsonData = !empty($rawInput) ? (@json_decode($rawInput, true) ?: []) : [];
            $in = $_REQUEST + $jsonData;
            try {
                $response = $action === 'mobile_autopilot_draft'
                    ? ['status' => 'success'] + \SahdevCloud\Lib\AutopilotDrafts::read((int) ($in['ticket_id'] ?? 0), (int) ($in['note_id'] ?? 0), (int) $adminId)
                    : \SahdevCloud\Lib\AutopilotDrafts::send((int) ($in['ticket_id'] ?? 0), (int) ($in['note_id'] ?? 0), (int) $adminId, (string) ($in['revision'] ?? ''));
            } catch (\RuntimeException $e) {
                $codes = [403 => 'forbidden', 404 => 'not_found', 409 => 'ticket_changed'];
                $response = ['status' => 'error', 'error_code' => $codes[$e->getCode()] ?? 'failed', 'message' => $e->getMessage()];
            }
        } elseif ($action === 'mobile_ticket_create') {
            $rawInput = @file_get_contents('php://input');
            $jsonData = !empty($rawInput) ? (@json_decode($rawInput, true) ?: []) : [];
            $clientId = (int)($_REQUEST['client_id'] ?? ($jsonData['client_id'] ?? 0));
            $deptId = (int)($_REQUEST['dept_id'] ?? ($jsonData['dept_id'] ?? 1));
            $subject = (string)($_REQUEST['subject'] ?? ($jsonData['subject'] ?? ''));
            $message = (string)($_REQUEST['message'] ?? ($jsonData['message'] ?? ''));
            $priority = (string)($_REQUEST['priority'] ?? ($jsonData['priority'] ?? 'Medium'));
            $serviceRef = (string)($_REQUEST['service'] ?? ($jsonData['service'] ?? '')); // related service: "S12" or "D7"
            $response = \SahdevCloud\Lib\MobileApiService::createTicket((int)$adminId, $clientId, $deptId, $subject, $message, $priority, $serviceRef);
        } elseif ($action === 'mobile_ticket_ai_analyze') {
            // The WHMCS ticket panel's AI (AIController) with the panel's options; see lib/MobileTicketAi.php.
            $rawInput = @file_get_contents('php://input');
            $jsonData = !empty($rawInput) ? (@json_decode($rawInput, true) ?: []) : [];
            require_once __DIR__ . '/lib/MobileTicketAi.php';
            $response = \SahdevCloud\Lib\MobileTicketAi::handle((int)$adminId, $_REQUEST + (is_array($jsonData) ? $jsonData : []));
        } elseif ($action === 'mobile_ticket_ai_options') {
            require_once __DIR__ . '/lib/MobileTicketAi.php';
            $response = \SahdevCloud\Lib\MobileTicketAi::options((int)$adminId, (int)($_REQUEST['ticket_id'] ?? 0));
        } elseif ($action === 'mobile_ticket_update') {
            $rawInput = @file_get_contents('php://input');
            $jsonData = !empty($rawInput) ? (@json_decode($rawInput, true) ?: []) : [];
            $ticketId = (int)($_REQUEST['ticket_id'] ?? ($jsonData['ticket_id'] ?? 0));
            $status = isset($_REQUEST['status']) ? (string)$_REQUEST['status'] : ($jsonData['status'] ?? null);
            $priority = isset($_REQUEST['priority']) ? (string)$_REQUEST['priority'] : ($jsonData['priority'] ?? null);
            $deptId = isset($_REQUEST['dept_id']) ? (int)$_REQUEST['dept_id'] : ($jsonData['dept_id'] ?? null);
            $flag = isset($_REQUEST['flag']) ? (int)$_REQUEST['flag'] : (isset($jsonData['flag']) ? (int)$jsonData['flag'] : null);
            $response = \SahdevCloud\Lib\MobileApiService::updateTicketStatus((int)$adminId, $ticketId, $status, $priority, $deptId, $flag);
        } elseif ($action === 'mobile_client_add_note') {
            $rawInput = @file_get_contents('php://input');
            $jsonData = !empty($rawInput) ? (@json_decode($rawInput, true) ?: []) : [];
            $clientId = (int)($_REQUEST['client_id'] ?? ($jsonData['client_id'] ?? 0));
            $note = (string)($_REQUEST['note'] ?? ($jsonData['note'] ?? ''));
            $response = \SahdevCloud\Lib\MobileApiService::addClientNote((int)$adminId, $clientId, $note);
        } elseif ($action === 'mobile_service_update_status') {
            $rawInput = @file_get_contents('php://input');
            $jsonData = !empty($rawInput) ? (@json_decode($rawInput, true) ?: []) : [];
            $serviceId = (int)($_REQUEST['service_id'] ?? ($jsonData['service_id'] ?? 0));
            $status = (string)($_REQUEST['status'] ?? ($jsonData['status'] ?? ''));
            $reason = (string)($_REQUEST['reason'] ?? ($jsonData['reason'] ?? ''));
            $response = \SahdevCloud\Lib\MobileApiService::updateServiceStatus((int)$adminId, $serviceId, $status, $reason ?: null);
        } elseif ($action === 'mobile_invoice_detail') {
            $invoiceId = (int)($_REQUEST['invoice_id'] ?? ($jsonData['invoice_id'] ?? 0));
            $response = \SahdevCloud\Lib\MobileApiService::getInvoiceDetails((int)$adminId, $invoiceId);
        } elseif ($action === 'mobile_invoice_mark_paid') {
            $invoiceId = (int)($_REQUEST['invoice_id'] ?? ($jsonData['invoice_id'] ?? 0));
            $response = \SahdevCloud\Lib\MobileApiService::markInvoicePaid((int)$adminId, $invoiceId);
        } elseif ($action === 'mobile_clients') {
            $search = (string)($_REQUEST['search'] ?? ($jsonData['search'] ?? ''));
            $status = (string)($_REQUEST['status'] ?? ($jsonData['status'] ?? 'all'));
            $page = (int)($_REQUEST['page'] ?? ($jsonData['page'] ?? 1));
            $limit = (int)($_REQUEST['limit'] ?? ($jsonData['limit'] ?? 25));
            $sort = (string)($_REQUEST['sort'] ?? ($jsonData['sort'] ?? ''));
            $response = \SahdevCloud\Lib\MobileApiService::getClientsList((int)$adminId, $search, $status, $page, $limit, $sort);
        } elseif ($action === 'mobile_client_detail') {
            $clientId = (int)($_REQUEST['client_id'] ?? ($jsonData['client_id'] ?? 0));
            $response = \SahdevCloud\Lib\MobileApiService::getClientProfile((int)$adminId, $clientId);
        } elseif ($action === 'mobile_services') {
            $search = (string)($_REQUEST['search'] ?? ($jsonData['search'] ?? ''));
            $status = (string)($_REQUEST['status'] ?? ($jsonData['status'] ?? 'all'));
            $page = (int)($_REQUEST['page'] ?? ($jsonData['page'] ?? 1));
            $limit = (int)($_REQUEST['limit'] ?? ($jsonData['limit'] ?? 25));
            $sort = (string)($_REQUEST['sort'] ?? ($jsonData['sort'] ?? ''));
            $response = \SahdevCloud\Lib\MobileApiService::getServicesList((int)$adminId, $search, $status, $page, $limit, $sort);
        } elseif ($action === 'mobile_invoices') {
            $status = (string)($_REQUEST['status'] ?? ($jsonData['status'] ?? 'all'));
            $search = (string)($_REQUEST['search'] ?? ($jsonData['search'] ?? ''));
            $page = (int)($_REQUEST['page'] ?? ($jsonData['page'] ?? 1));
            $limit = (int)($_REQUEST['limit'] ?? ($jsonData['limit'] ?? 25));
            $sort = (string)($_REQUEST['sort'] ?? ($jsonData['sort'] ?? ''));
            $response = \SahdevCloud\Lib\MobileApiService::getInvoicesList((int)$adminId, $status, $search, $page, $limit, $sort);
        } elseif ($action === 'mobile_ticket_service_options' || $action === 'mobile_ticket_set_service' || $action === 'mobile_client_service_options') {
            // A ticket's related service; MobileAccess already kept it to the admin's departments.
            $rawInput = @file_get_contents('php://input');
            $jsonData = !empty($rawInput) ? (@json_decode($rawInput, true) ?: []) : [];
            $response = \SahdevCloud\Lib\MobileOpsService::handle($action, (int)$adminId, $_REQUEST + (is_array($jsonData) ? $jsonData : []));
        } elseif ($action === 'mobile_ticket_inserts' || $action === 'mobile_ticket_ai_tool' || $action === 'mobile_ticket_message') {
            // Predefined replies, KB links and the AI panel's extras; see lib/MobileTicketExtras.php.
            $rawInput = @file_get_contents('php://input');
            $jsonData = !empty($rawInput) ? (@json_decode($rawInput, true) ?: []) : [];
            require_once __DIR__ . '/lib/MobileTicketExtras.php';
            $response = \SahdevCloud\Lib\MobileTicketExtras::handle($action, (int)$adminId, $_REQUEST + (is_array($jsonData) ? $jsonData : []));
        } elseif (in_array($action, [
            'mobile_dashboard', 'mobile_search', 'mobile_orders', 'mobile_order_detail', 'mobile_order_action',
            'mobile_domains', 'mobile_domain_detail', 'mobile_domain_action',
            'mobile_invoice_billing', 'mobile_invoice_add_payment', 'mobile_invoice_apply_credit',
            'mobile_invoice_edit', 'mobile_invoice_publish', 'mobile_invoice_cancel', 'mobile_invoice_reissue', 'mobile_invoice_view_as_client',
            'mobile_service_info', 'mobile_service_command', 'mobile_service_edit', 'mobile_client_edit_info', 'mobile_client_edit',
        ], true)) {
            // WHMCS admin parity (dashboard, orders, domains, search, payments, module commands).
            $rawInput = @file_get_contents('php://input');
            $jsonData = !empty($rawInput) ? (@json_decode($rawInput, true) ?: []) : [];
            $response = \SahdevCloud\Lib\MobileOpsService::handle($action, (int)$adminId, $_REQUEST + (is_array($jsonData) ? $jsonData : []));
        } elseif ($action === 'mobile_heartbeat') {
            // The WHMCS company name (General Settings) for the app's account sheet.
            $company = (string) \WHMCS\Database\Capsule::table('tblconfiguration')->where('setting', 'CompanyName')->value('value');
            $response = ['status' => 'success', 'timestamp' => time(), 'company' => html_entity_decode($company, ENT_QUOTES | ENT_HTML5, 'UTF-8')];
            // 6.9.5: the app says plainly when this connector is older than it needs (kMinConnector).
            $response['connector_version'] = \SahdevCloud\Lib\Cloud\CloudMigrator::VERSION;
            // The newest staff app on Sahdev Cloud: the app offers it as an in-app update (version, build, url, info_url).
            $response['app_update'] = \SahdevCloud\Lib\Cloud\ConnectorUpdater::appUpdate(\WHMCS\Database\Capsule::table('tblsahdevcli_settings')->first());
        } elseif ($action === 'mobile_notify_prefs') {
            // The phone's notification choices (6.9.2): pushes it shows by itself follow them too.
            $rawInput = @file_get_contents('php://input');
            $jsonData = !empty($rawInput) ? (@json_decode($rawInput, true) ?: []) : [];
            require_once __DIR__ . '/lib/MobileNotifyPrefs.php';
            $response = \SahdevCloud\Lib\MobileNotifyPrefs::handle((int)$adminId, $_REQUEST + (is_array($jsonData) ? $jsonData : []), (string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        } elseif ($action === 'mobile_presence') {
            // Away in the staff app for a set time; all-staff phone alerts skip an admin who is away.
            $rawInput = @file_get_contents('php://input');
            $jsonData = !empty($rawInput) ? (@json_decode($rawInput, true) ?: []) : [];
            require_once __DIR__ . '/lib/MobilePresence.php';
            $response = \SahdevCloud\Lib\MobilePresence::handle((int)$adminId, $_REQUEST + (is_array($jsonData) ? $jsonData : []), (string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        } elseif ($action === 'mobile_widget_summary') {
            // Home-screen widgets: counts only, each part behind its own screen's permission (lib/MobileWidgetSummary.php).
            $response = \SahdevCloud\Lib\MobileWidgetSummary::forAdmin((int)$adminId);
        } elseif ($action === 'mobile_register_fcm') {
            $fcmToken = (string)($_REQUEST['fcm_token'] ?? ($jsonData['fcm_token'] ?? ''));
            $deviceName = (string)($_REQUEST['device_name'] ?? ($jsonData['device_name'] ?? 'Android Staff Device'));
            $platform = (string)($_REQUEST['platform'] ?? ($jsonData['platform'] ?? 'android'));
            $appVersion = (string)($_REQUEST['app_version'] ?? ($jsonData['app_version'] ?? '1.0.0'));
            $deviceId = (string)($_REQUEST['device_id'] ?? ($jsonData['device_id'] ?? ''));
            $response = \SahdevCloud\Lib\MobileApiService::registerFcmToken((int)$adminId, $fcmToken, $deviceName, $platform, $appVersion, $deviceId);
        } elseif ($action === 'mobile_unregister_fcm') {
            $fcmToken = (string)($_REQUEST['fcm_token'] ?? ($jsonData['fcm_token'] ?? ''));
            $response = \SahdevCloud\Lib\MobileApiService::unregisterFcmToken($fcmToken);
        } elseif ($action === 'mobile_logout') {
            $fcmToken = (string)($_REQUEST['fcm_token'] ?? ($jsonData['fcm_token'] ?? ''));
            $response = \SahdevCloud\Lib\MobileApiService::revokeToken($mobileToken, $fcmToken);
        } elseif ($action === 'mobile_apk_download') {
            // v6: with the Cloud push relay, only the vendor-signed app (vendor Firebase project) can receive pushes.
            require_once __DIR__ . '/lib/FirebasePushService.php';
            $cloudPush = \SahdevCloud\Lib\FirebasePushService::cloudRelay(\SahdevCloud\Lib\FirebasePushService::getSettings());
            if ($cloudPush) {
                while (ob_get_level()) {
                    ob_end_clean();
                }
                header('Location: ' . $cloudPush->appUrl(), true, 302);
                exit;
            }
            $apkPath = __DIR__ . '/mobile/app-release.apk';
            if (!file_exists($apkPath)) {
                $apkPath = __DIR__ . '/mobile_apk/app-release.apk';
            }
            if (!file_exists($apkPath)) {
                header("HTTP/1.1 404 Not Found");
                echo "APK file not found on server.";
                exit;
            }
            while (ob_get_level()) {
                ob_end_clean();
            }
            header('Content-Description: File Transfer');
            header('Content-Type: application/vnd.android.package-archive');
            header('Content-Disposition: attachment; filename="sahdev-livechat.apk"');
            header('Content-Transfer-Encoding: binary');
            header('Expires: 0');
            header('Cache-Control: must-revalidate, post-check=0, pre-check=0');
            header('Pragma: public');
            header('Content-Length: ' . filesize($apkPath));
            readfile($apkPath);
            exit;
        } elseif (in_array($action, ['mobile_incidents', 'mobile_incident_detail', 'mobile_incident_action', 'mobile_alerts'], true)) {
            // Incident Center for the app (6.7.0): the same data and actions as the WHMCS pages, Incident access only.
            require_once __DIR__ . '/lib/IncidentFeed.php';
            $rawInput = @file_get_contents('php://input');
            $jsonData = !empty($rawInput) ? (@json_decode($rawInput, true) ?: []) : [];
            $in = array_merge($_REQUEST, is_array($jsonData) ? $jsonData : []);
            $incId = (int) ($in['incident_id'] ?? 0);
            if (!\SahdevCloud\Lib\IncidentFeed::canManage((int) $adminId)) {
                $response = ['status' => 'error', 'message' => 'Your role does not include Incident access.'];
            } elseif ($action === 'mobile_incidents') {
                $response = ['status' => 'success'] + \SahdevCloud\Lib\IncidentFeed::summary((int) $adminId);
            } elseif ($action === 'mobile_incident_detail') {
                $detail = \SahdevCloud\Lib\IncidentFeed::detail($incId, (int) $adminId);
                $response = $detail ? ['status' => 'success'] + $detail : ['status' => 'error', 'message' => 'Incident not found.'];
            } elseif ($action === 'mobile_incident_action') {
                $res = \SahdevCloud\Lib\IncidentFeed::act((int) $adminId, $incId, (string) ($in['op'] ?? ''), $in);
                $detail = $res['ok'] ? \SahdevCloud\Lib\IncidentFeed::detail($incId, (int) $adminId) : null;
                $response = ['status' => $res['ok'] ? 'success' : 'error', 'message' => $res['message']] + ($detail ?: []);
            } elseif ($action === 'mobile_alerts') {
                if (($in['op'] ?? 'list') === 'seen') {
                    // No ids = "mark all as seen" (the app's button); otherwise only those listed.
                    \SahdevCloud\Lib\IncidentTeam::markSeen((int) $adminId, \SahdevCloud\Lib\IncidentFeed::ids($in['ids'] ?? []));
                }
                $response = ['status' => 'success', 'alerts' => \SahdevCloud\Lib\IncidentFeed::alerts((int) $adminId, false, (int) ($in['limit'] ?? 50))];
            }
        } elseif ($action === 'mobile_fix_chat_send' || $action === 'mobile_fix_chat_get' || $action === 'mobile_fix_apply' || $action === 'mobile_fix_offer'
            || $action === 'mobile_changes' || $action === 'mobile_change_undo' || $action === 'mobile_fix_places'
            || $action === 'mobile_change_redo' || $action === 'mobile_fix_skip' || $action === 'mobile_fix_use') {
            // Fix chat and hosting changes (6.9.44; Redo, skip a step and choose the account 6.9.58); MobileAccess::RULES already
            // required the Site fixes right (and POST for writes).
            @set_time_limit(\SahdevCloud\Lib\FixChat::BUSY_SECONDS + 30);
            $rawInput = @file_get_contents('php://input');
            $jsonData = !empty($rawInput) ? (@json_decode($rawInput, true) ?: []) : [];
            $response = \SahdevCloud\Lib\FixChat::mobile($action, (int) $adminId, array_merge($_REQUEST, is_array($jsonData) ? $jsonData : []));
        } elseif ($action === 'mobile_mcp_get' || $action === 'mobile_mcp_save' || $action === 'mobile_mcp_actions' || $action === 'mobile_mcp_action') {
            // MCP connectors in the app (6.9.88); MobileAccess::RULES already required the Site fixes right (and POST for writes).
            @set_time_limit(180);
            $rawInput = @file_get_contents('php://input');
            $jsonData = !empty($rawInput) ? (@json_decode($rawInput, true) ?: []) : [];
            $response = \SahdevCloud\Lib\McpMobile::handle($action, (int) $adminId, array_merge($_REQUEST, is_array($jsonData) ? $jsonData : []));
        } elseif ($action === 'mobile_bi' || $action === 'mobile_bi_write') {
            // Business reports in the app (6.10.30); MobileAccess::RULES already required the Business right (and POST for writes).
            @set_time_limit(90);
            require_once __DIR__ . '/lib/BiPage.php';
            $rawInput = @file_get_contents('php://input');
            $jsonData = !empty($rawInput) ? (@json_decode($rawInput, true) ?: []) : [];
            $response = \SahdevCloud\Lib\BiPage::mobile($action, (int) $adminId, array_merge($_REQUEST, is_array($jsonData) ? $jsonData : []));
        } elseif ($action === 'mobile_domain_watch' || $action === 'mobile_domain_watch_action') {
            // Domain renewal watch (6.9.0); MobileAccess::RULES already required POST, List Domains and Incident access.
            require_once __DIR__ . '/lib/DomainWatch.php';
            $rawInput = @file_get_contents('php://input');
            $jsonData = !empty($rawInput) ? (@json_decode($rawInput, true) ?: []) : [];
            $response = \SahdevCloud\Lib\DomainWatch::mobile($action, (int) $adminId, array_merge($_REQUEST, is_array($jsonData) ? $jsonData : []));
        } elseif ($action === 'mobile_servers' || $action === 'mobile_server_action' || $action === 'mobile_status_page' || $action === 'mobile_status_action') {
            // Servers and the status page for the app (6.9.22); MobileAccess::RULES already required Incident access (and POST for actions).
            require_once __DIR__ . '/lib/MobileStatus.php';
            $rawInput = @file_get_contents('php://input');
            $jsonData = !empty($rawInput) ? (@json_decode($rawInput, true) ?: []) : [];
            $response = \SahdevCloud\Lib\MobileStatus::handle($action, (int) $adminId, array_merge($_REQUEST, is_array($jsonData) ? $jsonData : []));
        } else {
            $response = ['status' => 'error', 'message' => "Unknown mobile action: {$action}"];
        }

        while (ob_get_level() > 0) {
            @ob_end_clean();
        }
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($response);
        exit;
    } catch (\Throwable $e) {
        // The detail (message, file, line) goes to the module log only, never to the phone.
        try {
            \SahdevCloud\Lib\ModuleLogger::error('mobile', "{$action} failed: " . $e->getMessage() . ' in ' . basename($e->getFile()) . ':' . $e->getLine());
        } catch (\Throwable $logError) {
        }
        while (ob_get_level() > 0) {
            @ob_end_clean();
        }
        header('Content-Type: application/json; charset=utf-8');
        header('HTTP/1.1 500 Internal Server Error');
        echo json_encode([
            'status' => 'error',
            'message' => 'Sahdev Mobile Error: the request could not be completed. Details are in the Sahdev module log.'
        ]);
        exit;
    }
}

// ── Dedicated Client-Side Live Chat Handler ──────────────────────────────────
// Full tenant isolation: Zero admin privilege, zero mutating WHMCS tools or SafeOps,
// strictly scoped to the authenticated client's read-only profile.
if ($isClientChatAction) {
    try {
        require_once __DIR__ . '/lib/ModuleLogger.php';
        require_once __DIR__ . '/lib/SchemaManager.php';
        require_once __DIR__ . '/lib/ChatService.php';

        \SahdevCloud\Lib\SchemaManager::ensureChatSessionsTable();
        \SahdevCloud\Lib\SchemaManager::ensureChatMessagesTable();
        \SahdevCloud\Lib\ChatService::ensureUtf8mb4Connection();

        $settings = Capsule::table('tblsahdevcli_settings')->first();
        if (!$settings || empty($settings->client_chat_enabled)) {
            \SahdevCloud\Lib\ModuleLogger::warning('client_chat', 'Live chat request rejected: client_chat_enabled is disabled.');
            echo json_encode(['status' => 'error', 'message' => 'Live chat is currently unavailable.']);
            exit;
        }

        // ── Security Barrier: Origin & CSRF Validation for Mutating Actions ──
        if (in_array($action, ['client_chat_message', 'client_chat_escalate', 'client_chat_new_session'], true)) {
            $embedEnabled = !empty($settings->client_chat_external_embed_enabled);
            if (!$embedEnabled) {
                $systemUrl = \SahdevCloud\Lib\ChatService::getWhmcsSystemUrl();
                $whmcsHost = !empty($systemUrl) ? parse_url($systemUrl, PHP_URL_HOST) : ($_SERVER['HTTP_HOST'] ?? '');
                
                $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
                $referer = $_SERVER['HTTP_REFERER'] ?? '';
                $requestHost = '';
                if (!empty($origin)) {
                    $requestHost = parse_url($origin, PHP_URL_HOST);
                } elseif (!empty($referer)) {
                    $requestHost = parse_url($referer, PHP_URL_HOST);
                }

                if (!empty($whmcsHost) && !empty($requestHost) && strcasecmp($whmcsHost, $requestHost) !== 0) {
                    \SahdevCloud\Lib\ModuleLogger::warning('client_chat_security', "Cross-origin live chat request blocked from [{$requestHost}] (expected [{$whmcsHost}])");
                    header('HTTP/1.1 403 Forbidden');
                    echo json_encode(['status' => 'error', 'message' => 'Cross-origin requests are forbidden.']);
                    exit;
                }
            }
        }

        $clientId = !empty($_SESSION['uid']) ? (int) $_SESSION['uid'] : null;
        // 6.9.5: a site allowed only by "any site" chats as a guest (ChatService::originMayIdentify).
        if ($clientId && !\SahdevCloud\Lib\ChatService::originMayIdentify((string) ($_SERVER['HTTP_ORIGIN'] ?? ''), (string) ($settings->client_chat_cors_origins ?? ''))) {
            $clientId = null;
        }
        if (!empty($settings->client_chat_require_auth) && (!$clientId || $clientId <= 0)) {
            \SahdevCloud\Lib\ModuleLogger::info('client_chat', 'Live chat request rejected: user authentication required.');
            echo json_encode(['status' => 'error', 'message' => 'Please log in to your account to use live chat.']);
            exit;
        }

        // ── Secure Visitor Token Extraction & Sanitization ───────────────────
        $rawVisitorToken = trim((string) ($_REQUEST['visitor_token'] ?? ''));
        $visitorToken = '';
        if (!empty($rawVisitorToken) && preg_match('/^[a-zA-Z0-9_\-]{16,64}$/', $rawVisitorToken)) {
            $visitorToken = $rawVisitorToken;
        } else {
            $visitorToken = bin2hex(random_bytes(16));
        }

        $clientIp = \SahdevCloud\Lib\ChatService::clientIp();

        if ($action === 'client_chat_init') {
            $metadata = [
                'ip'         => $clientIp,
                'user_agent' => $_SERVER['HTTP_USER_AGENT'] ?? '',
                'page'       => $_REQUEST['page_url'] ?? '',
            ];

            if ($clientId > 0) {
                $client = Capsule::table('tblclients')->where('id', $clientId)->first();
                if ($client) {
                    $metadata['name']  = trim(($client->firstname ?? '') . ' ' . ($client->lastname ?? ''));
                    $metadata['email'] = $client->email ?? '';
                }
            }

            $sessionUuid = trim((string) ($_REQUEST['session_uuid'] ?? ''));
            $session = \SahdevCloud\Lib\ChatService::getOrCreateClientSession($visitorToken, $clientId, $metadata, $sessionUuid);

            if (empty($metadata['name']) && !empty($session['metadata_json'])) {
                $sessMeta = is_string($session['metadata_json']) ? json_decode($session['metadata_json'], true) : $session['metadata_json'];
                if (!empty($sessMeta['name']) && trim($sessMeta['name']) !== '') {
                    $metadata['name'] = trim($sessMeta['name']);
                }
            }

            $messages = \SahdevCloud\Lib\ChatService::getSessionMessages((int) $session['id'], 50);
            $greeting = !empty($settings->client_chat_welcome_message)
                ? $settings->client_chat_welcome_message
                : (!empty($settings->client_chat_greeting)
                    ? $settings->client_chat_greeting
                    : "Hi there! 👋 Need help with your hosting, domains, or billing? Chat with our AI assistant or open a ticket anytime.");

            \SahdevCloud\Lib\ModuleLogger::info('client_chat', "Live chat initialized for session {$session['session_uuid']} (visitor: " . substr($visitorToken, 0, 8) . "..., client: " . ($clientId ?: 'guest') . ")");

            $quotaStatus = \SahdevCloud\Lib\ChatService::checkClientChatLimits($visitorToken, $clientId, (int) $session['id']);
            $maxMsgChars = (int) \SahdevCloud\Lib\ChatService::getChatSetting('client_chat_max_msg_chars', 1000);
            $starterChips = \SahdevCloud\Lib\ChatService::getStarterPrompts($clientId);
            $csatEnabled = (bool) \SahdevCloud\Lib\ChatService::getChatSetting('client_chat_csat_enabled', 1);
            $soundEnabled = (bool) \SahdevCloud\Lib\ChatService::getChatSetting('client_chat_sound_enabled', 1);

            // The name and photo the visitor sees (an alias hides the real name, 6.10.10).
            $shownAgent = \SahdevCloud\Lib\ChatAgentProfile::shown($session);
            $assignedAdminName = $shownAgent['name'];
            $isHuman = \SahdevCloud\Lib\ChatService::isHumanAgentSession($session);
            $botTitle = \SahdevCloud\Lib\ChatService::getChatSetting('client_chat_title', 'Hosting Support Assistant'); // same default as the widget header

            echo json_encode([
                'status'              => 'success',
                'visitor_token'       => $visitorToken,
                'session_uuid'        => $session['session_uuid'],
                'greeting'            => $greeting,
                'messages'            => $messages,
                'is_logged_in'        => ($clientId > 0),
                'client_name'         => $metadata['name'] ?? null,
                // The session state goes in status_chat only: a second 'status' key replaced 'success',
                // so the widget never restored the open chat after a page reload.
                'status_chat'         => $session['status'] ?? 'active',
                'is_human'            => $isHuman,
                'assigned_admin_id'   => (int) ($session['assigned_admin_id'] ?? 0),
                'assigned_admin_name' => $assignedAdminName,
                'assigned_admin_photo' => $shownAgent['photo'],
                'chat_title'          => $botTitle,
                'summon_status'       => $session['summon_status'] ?? 'none',
                'limit_status'        => $quotaStatus,
                'max_msg_chars'       => $maxMsgChars,
                'starter_chips'       => $starterChips,
                'csat_enabled'        => $csatEnabled,
                'sound_enabled'       => $soundEnabled,
            ]);
            exit;
        }

        if ($action === 'client_chat_get_history') {
            $history = \SahdevCloud\Lib\ChatService::getClientSessionList($visitorToken, $clientId);
            echo json_encode([
                'status'  => 'success',
                'history' => $history,
            ]);
            exit;
        }

        if ($action === 'client_chat_load_session') {
            $sessionUuid = trim((string) ($_REQUEST['session_uuid'] ?? ''));
            $res = \SahdevCloud\Lib\ChatService::loadSessionMessages($sessionUuid, $visitorToken, $clientId);
            echo json_encode(array_merge(['status' => ($res['success'] ?? false) ? 'success' : 'error'], $res));
            exit;
        }

        if ($action === 'client_chat_new_session') {
            $metadata = [
                'ip'         => $clientIp,
                'user_agent' => $_SERVER['HTTP_USER_AGENT'] ?? '',
                'page'       => $_REQUEST['page_url'] ?? '',
            ];

            if ($clientId > 0) {
                $client = Capsule::table('tblclients')->where('id', $clientId)->first();
                if ($client) {
                    $metadata['name']  = trim(($client->firstname ?? '') . ' ' . ($client->lastname ?? ''));
                    $metadata['email'] = $client->email ?? '';
                }
            }

            $session = \SahdevCloud\Lib\ChatService::startNewClientSession($visitorToken, $clientId, $metadata);
            $greeting = !empty($settings->client_chat_welcome_message)
                ? $settings->client_chat_welcome_message
                : (!empty($settings->client_chat_greeting)
                    ? $settings->client_chat_greeting
                    : "Hi there! 👋 Need help with your hosting, domains, or billing? Chat with our AI assistant or open a ticket anytime.");

            \SahdevCloud\Lib\ModuleLogger::info('client_chat', "New chat thread created for session {$session['session_uuid']} (client: " . ($clientId ?: 'guest') . ")");

            $quotaStatus = \SahdevCloud\Lib\ChatService::checkClientChatLimits($visitorToken, $clientId, (int) ($session['id'] ?? 0));
            $maxMsgChars = (int) \SahdevCloud\Lib\ChatService::getChatSetting('client_chat_max_msg_chars', 1000);
            $starterChips = \SahdevCloud\Lib\ChatService::getStarterPrompts($clientId);
            $csatEnabled = (bool) \SahdevCloud\Lib\ChatService::getChatSetting('client_chat_csat_enabled', 1);
            $soundEnabled = (bool) \SahdevCloud\Lib\ChatService::getChatSetting('client_chat_sound_enabled', 1);

            echo json_encode([
                'status'        => 'success',
                'visitor_token' => $visitorToken,
                'session_uuid'  => $session['session_uuid'],
                'greeting'      => $greeting,
                'messages'      => [],
                'is_logged_in'  => ($clientId > 0),
                'client_name'   => $metadata['name'] ?? null,
                'limit_status'  => $quotaStatus,
                'max_msg_chars' => $maxMsgChars,
                'starter_chips' => $starterChips,
                'csat_enabled'  => $csatEnabled,
                'sound_enabled' => $soundEnabled,
            ]);
            exit;
        }

        if ($action === 'client_chat_message') {
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                header('HTTP/1.1 405 Method Not Allowed');
                echo json_encode(['status' => 'error', 'message' => 'Invalid Request Method. POST required.']);
                exit;
            }

            $messageText = html_entity_decode(trim((string) ($_POST['message'] ?? '')), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $sessionUuid = trim((string) ($_POST['session_uuid'] ?? ''));

            // 6.10.88: pictures the visitor attached (a JSON list of data: URLs). Answered as JSON, not as an HTTP
            // error, so the widget can show the reason. A message may be pictures only.
            $images = \SahdevCloud\Lib\CopilotImages::posted($_POST['images'] ?? null);
            if ($images === null) {
                echo json_encode(['status' => 'error', 'success' => false, 'error' => 'Only pictures can be added (PNG, JPEG, WebP or GIF).']);
                exit;
            }
            if ($images && !\SahdevCloud\Lib\ChatImages::visitorMay($clientId)) {
                echo json_encode(['status' => 'error', 'success' => false, 'error' => 'Pictures cannot be added in this chat. Please describe what you see instead.']);
                exit;
            }
            // Across chats too: 30 messages with pictures a day for one customer, or one address for a guest.
            if ($images && !\SahdevCloud\Lib\ChatService::checkRateLimit('pics_' . ($clientId ? 'c' . (int) $clientId : md5($clientIp)), 'chat_pictures', 30, 86400)['allowed']) {
                echo json_encode(['status' => 'error', 'success' => false, 'error' => 'You have sent the most pictures for today. Please describe what you see instead.']);
                exit;
            }
            if ($messageText === '' && $images) {
                $messageText = \SahdevCloud\Lib\ChatImages::ONLY_PICTURES;
            }

            if (empty($messageText)) {
                header('HTTP/1.1 400 Bad Request');
                echo json_encode(['status' => 'error', 'message' => 'Message cannot be empty.']);
                exit;
            }

            // ── Rate Limiting: 10 messages per minute per IP / visitor ONLY for AI conversations ─
            // Human agent conversations (staff takeover, summoned, or assigned admin) are exempt from rate limiting
            $isHumanSession = false;
            if (!empty($sessionUuid)) {
                $isHumanSession = \SahdevCloud\Lib\ChatService::isHumanAgentSession($sessionUuid);
            }

            if (!$isHumanSession) {
                $limited = \SahdevCloud\Lib\ChatService::messageLimit($clientIp, $visitorToken, $clientId);
                if ($limited !== null) {
                    header('HTTP/1.1 429 Too Many Requests');
                    header('Retry-After: ' . $limited['retry_after']);
                    echo json_encode(['status' => 'error', 'message' => $limited['message']]);
                    exit;
                }
            }

            $preview = strlen($messageText) > 60 ? substr($messageText, 0, 60) . '...' : $messageText;
            \SahdevCloud\Lib\ModuleLogger::info('client_chat', "Received user message: \"{$preview}\" (visitor: " . substr($visitorToken, 0, 8) . "...)");

            $res = \SahdevCloud\Lib\ChatService::handleClientMessage($visitorToken, $messageText, $clientId, $sessionUuid, (string) ($_POST['client_message_id'] ?? ''), $images);
            echo json_encode(array_merge(['status' => ($res['success'] ?? false) ? 'success' : 'error'], $res));
            exit;
        }

        if ($action === 'client_chat_fix') {
            // 6.9.44: a button on a fix card (FixChat::clientAction). POST, from the WHMCS site itself only (never an
            // embedding site), by the logged-in client of the chat; the PIN and the card's nonce guard the change.
            $systemUrl = \SahdevCloud\Lib\ChatService::getWhmcsSystemUrl();
            $whmcsHost = !empty($systemUrl) ? (string) parse_url($systemUrl, PHP_URL_HOST) : (string) ($_SERVER['HTTP_HOST'] ?? '');
            $from = (string) (($_SERVER['HTTP_ORIGIN'] ?? '') !== '' ? $_SERVER['HTTP_ORIGIN'] : ($_SERVER['HTTP_REFERER'] ?? ''));
            $fromHost = $from !== '' ? (string) parse_url($from, PHP_URL_HOST) : '';
            if ($_SERVER['REQUEST_METHOD'] !== 'POST' || $whmcsHost === '' || $fromHost === '' || strcasecmp($whmcsHost, $fromHost) !== 0) {
                header('HTTP/1.1 403 Forbidden');
                echo json_encode(['status' => 'error', 'message' => 'Approve changes in the live chat of our client area.']);
                exit;
            }
            $rl = \SahdevCloud\Lib\ChatService::checkRateLimit('fix_' . md5($clientIp . '_' . (int) $clientId), 'fix', 10, 60);
            if (!$rl['allowed']) {
                header('HTTP/1.1 429 Too Many Requests');
                echo json_encode(['status' => 'error', 'message' => 'Too many tries. Wait a minute.']);
                exit;
            }
            $res = \SahdevCloud\Lib\FixChat::clientAction(trim((string) ($_POST['session_uuid'] ?? '')), (int) $clientId, (int) ($_POST['message_id'] ?? 0),
                (string) ($_POST['nonce'] ?? ''), (string) ($_POST['op'] ?? ''), (string) ($_POST['pin'] ?? ''));
            echo json_encode(['status' => $res['success'] ? 'success' : 'error'] + $res);
            exit;
        }

        if ($action === 'client_chat_image') {
            // 6.10.88: one picture of the visitor's own chat. POST only: the visitor token must not travel in an address.
            $rl = \SahdevCloud\Lib\ChatService::checkRateLimit('img_' . md5($clientIp . '_' . $visitorToken), 'chat_image', 120, 60);
            if ($_SERVER['REQUEST_METHOD'] === 'POST' && $rl['allowed']) {
                \SahdevCloud\Lib\ChatImages::serveVisitor(trim((string) ($_POST['session_uuid'] ?? '')), $visitorToken, $clientId, trim((string) ($_POST['i'] ?? '')));
            }
            header('HTTP/1.1 404 Not Found');
            echo json_encode(['status' => 'error', 'message' => 'That picture is not here.']);
            exit;
        }

        if ($action === 'client_chat_poll') {
            $sessionUuid = trim((string) ($_REQUEST['session_uuid'] ?? ''));
            $afterId = (int) ($_REQUEST['after_id'] ?? 0);

            if (empty($sessionUuid)) {
                echo json_encode(['status' => 'error', 'message' => 'Missing session_uuid.']);
                exit;
            }

            // ── Active Rate Limiting: Max 60 polls per minute per session/IP (the widget's fastest pace is 40) ─
            $rateKey = 'poll_' . md5($clientIp . '_' . $sessionUuid);
            $rl = \SahdevCloud\Lib\ChatService::checkRateLimit($rateKey, 'poll', 60, 60);
            if (!$rl['allowed']) {
                header('HTTP/1.1 429 Too Many Requests');
                echo json_encode(['status' => 'error', 'message' => 'Polling rate exceeded.']);
                exit;
            }

            $res = \SahdevCloud\Lib\ChatService::pollSessionMessages($sessionUuid, $visitorToken, $clientId, $afterId);
            echo json_encode(array_merge(['status' => ($res['success'] ?? false) ? 'success' : 'error'], $res));
            exit;
        }

        if ($action === 'client_chat_escalate') {
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                header('HTTP/1.1 405 Method Not Allowed');
                echo json_encode(['status' => 'error', 'message' => 'Invalid Request Method. POST required.']);
                exit;
            }

            $sessionUuid = trim((string) ($_POST['session_uuid'] ?? ''));
            if (empty($sessionUuid)) {
                header('HTTP/1.1 400 Bad Request');
                echo json_encode(['status' => 'error', 'message' => 'Missing session_uuid.']);
                exit;
            }

            // ── Active Rate Limiting: Max 3 ticket escalations per hour per session/IP ─
            $rateKey = 'esc_' . md5($clientIp . '_' . $sessionUuid);
            $rl = \SahdevCloud\Lib\ChatService::checkRateLimit($rateKey, 'escalate', 3, 3600);
            if (!$rl['allowed']) {
                header('HTTP/1.1 429 Too Many Requests');
                header('Retry-After: ' . $rl['retry_after']);
                echo json_encode([
                    'status'  => 'error',
                    'message' => "Ticket escalation rate limit reached. Please wait before creating another support ticket."
                ]);
                exit;
            }

            $customName = trim((string) ($_POST['name'] ?? ($_POST['client_name'] ?? '')));
            $customEmail = trim((string) ($_POST['email'] ?? ($_POST['client_email'] ?? '')));

            \SahdevCloud\Lib\ModuleLogger::info('client_chat', "Escalating session {$sessionUuid} to support ticket (client: " . ($clientId ?: 'guest') . ", email: " . ($customEmail ?: 'n/a') . ")");

            $res = \SahdevCloud\Lib\ChatService::escalateChatToTicket($sessionUuid, $clientId, $visitorToken, 'Support', $customName, $customEmail);
            echo json_encode(array_merge(['status' => ($res['success'] ?? false) ? 'success' : 'error'], $res));
            exit;
        }

        if ($action === 'client_chat_kb_search') {
            $query = trim((string) ($_REQUEST['query'] ?? ''));
            // Rate limiting: max 60 KB queries per minute per IP
            $rateKey = 'kb_' . md5($clientIp . '_' . $visitorToken);
            $rl = \SahdevCloud\Lib\ChatService::checkRateLimit($rateKey, 'kb_search', 60, 60);
            if (!$rl['allowed']) {
                header('HTTP/1.1 429 Too Many Requests');
                echo json_encode(['status' => 'error', 'message' => 'Knowledgebase search rate limit exceeded.']);
                exit;
            }

            $res = \SahdevCloud\Lib\ChatService::getClientKnowledgeBaseArticles($query, 10);
            echo json_encode(array_merge(['status' => ($res['success'] ?? false) ? 'success' : 'error'], $res));
            exit;
        }

        if ($action === 'client_chat_rate_message') {
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                header('HTTP/1.1 405 Method Not Allowed');
                echo json_encode(['status' => 'error', 'message' => 'POST required.']);
                exit;
            }

            // Rate limit: 20 rating events per minute per IP
            $rateKey = 'rate_' . md5($clientIp . '_' . $visitorToken);
            $rl = \SahdevCloud\Lib\ChatService::checkRateLimit($rateKey, 'rate_msg', 20, 60);
            if (!$rl['allowed']) {
                header('HTTP/1.1 429 Too Many Requests');
                echo json_encode(['status' => 'error', 'message' => 'Rate limit exceeded.']);
                exit;
            }

            $messageId = (int) ($_POST['message_id'] ?? 0);
            $rating = (int) ($_POST['rating'] ?? 0);
            $feedback = trim((string) ($_POST['feedback'] ?? ''));

            if ($messageId <= 0 || !in_array($rating, [1, -1, 0], true)) {
                echo json_encode(['status' => 'error', 'message' => 'Invalid parameters.']);
                exit;
            }

            $res = \SahdevCloud\Lib\ChatService::rateChatMessage($messageId, $rating, $feedback, $visitorToken, $clientId);
            echo json_encode(array_merge(['status' => ($res['success'] ?? false) ? 'success' : 'error'], $res));
            exit;
        }

        if ($action === 'client_chat_typing') {
            echo json_encode(['status' => 'success', 'updated' => true]);
            exit;
        }

        if ($action === 'client_chat_summon') {
            $sessionUuid = trim((string) ($_REQUEST['session_uuid'] ?? ''));
            $reason = trim((string) ($_REQUEST['reason'] ?? 'User requested live human agent'));
            $session = Capsule::table('tblsahdevcli_chat_sessions')->where('session_uuid', $sessionUuid)->first();
            if ($session) {
                $summonRes = \SahdevCloud\Lib\ChatService::triggerHumanSummon((int)$session->id, $reason);
                $msgId = is_numeric($summonRes) ? (int)$summonRes : 0;
                echo json_encode([
                    'status'     => 'success',
                    'message'    => 'Live human agent has been requested.',
                    'message_id' => $msgId,
                ]);
            } else {
                echo json_encode(['status' => 'error', 'message' => 'Session not found.']);
            }
            exit;
        }
    } catch (\Throwable $e) {
        \SahdevCloud\Lib\ModuleLogger::error('client_chat', "Fatal live chat endpoint error: " . $e->getMessage() . " in " . $e->getFile() . ":" . $e->getLine());
        header('HTTP/1.1 500 Internal Server Error');
        echo json_encode([
            'status'  => 'error',
            'message' => 'Live chat service encountered a temporary issue. Please try again or open a support ticket.'
        ]);
        exit;
    }
}

// Actions allowed via GET (no ticket/POST needed). These skip the CSRF check, so never list one that changes
// anything or runs AI tools (copilot_stream can change hosting accounts: it stays POST + CSRF).
$getAllowedActions = [
    'get_analytics_period', 'get_header_server_widget', 'server_sso',
    'get_metrics_data', 'client_chat_init',
    'client_chat_get_history', 'client_chat_load_session', 'client_chat_poll',
    'admin_heartbeat', 'admin_live_console_poll', 'admin_live_console_account_info',
    'admin_live_console_canned_responses',
    'copilot_image', // shows a staff member a screenshot of their own Copilot thread; reads only
    'admin_live_console_image', // shows staff a picture of a live chat; reads only
    'mobile_poll', 'mobile_chat_history', 'mobile_chat_image', 'mobile_client_info', 'mobile_canned_responses', 'mobile_heartbeat', 'mobile_presence', 'mobile_notify_prefs', 'mobile_apk_download', 'mobile_qr_status'
];
$isGetAllowed = in_array($action, $getAllowedActions, true);

if ($_SERVER['REQUEST_METHOD'] !== 'POST' && !$isGetAllowed) {
    header('HTTP/1.1 405 Method Not Allowed');
    echo json_encode(['status' => 'error', 'message' => 'Invalid Request Method. POST required.']);
    exit;
}

$allowedActions = [
    'get_autopilot_draft', 'save_autopilot_draft',
    'incident_ticket_op', 'incident_feed_op', 'incident_poll_server',
    'get_case_timeline', 'ticket_ai_messages', 'ticket_memory', 'client_memory',
    // 6.10.24: Business reports (lib/BiPage.php).
    'business',
    // Advance Business Intelligence Suite (lib/AbisPage.php).
    'abis',
    'get_analytics_period', 'get_open_payload', 'analyze_open_context', 'get_payload', 'save_response',
    'get_rewrite_payload', 'rewrite_reply', 'auto_analyze', 'analyze_ticket',
    'generate_summary', 'get_summary', 'delete_summary',
    'generate_historical_context', 'get_historical_context', 'delete_historical_context',
    'score_reply', 'delete_audit_entries', 'search_canned_responses', 'generate_canned_template',
    'save_canned_response', 'save_kb_article', 'get_analytics', 'get_ticket_insights',
    'trigger_cron_run', 'get_insights_queue', 'analyze_single_insight', 'test_whmcs_cron_http',
    'run_tools_for_ticket', 'get_tools_ticket_status', 'run_tools_queue', 'get_tools_operations', 'get_diagnostic_method',
    'run_manual_tool', 'autopilot_test_run', 'auto_resolve_switch', 'set_ui_theme', 'set_theme_mode', 'get_header_server_widget', 'snooze_cloud_banner', 'refresh_cloud_balance',
    'server_sso',
    // Sahdev 3.2 Organization Assistant: Copilot, Safe Ops, Chat, Metrics
    'copilot_send_message', 'copilot_image', 'copilot_stream', 'copilot_execute_op', 'copilot_rollback_op',
    'chat_takeover', 'fetch_openrouter_models', 'get_metrics_data',
    'client_chat_init', 'client_chat_message', 'client_chat_escalate',
    'client_chat_get_history', 'client_chat_load_session', 'client_chat_new_session',
    'client_chat_poll', 'client_chat_typing', 'client_chat_summon',
    'client_chat_rate_message',
    // Live Agent Console & Global Alerts
    'admin_heartbeat', 'admin_ack_new_visitor', 'admin_live_console_poll', 'admin_live_console_send', 'admin_live_console_image',
    'admin_live_console_takeover', 'admin_live_console_release', 'admin_live_console_ban', 'admin_live_console_suggest_reply',
    'admin_live_console_convert_ticket', 'admin_live_console_account_info', 'admin_live_console_link_email',
    // Handlers existed below but were missing here, so the UI got 400 "Unsupported action".
    'admin_claim_summon', 'admin_dismiss_summon', 'admin_live_console_dismiss_summon',
    'admin_live_console_edit_msg', 'admin_live_console_delete_msg',
    'admin_live_console_canned_responses', 'admin_live_console_canned_create',
    'admin_live_console_canned_update', 'admin_live_console_canned_delete',
    // Sahdev Mobile Support App (Android/Flutter)
    'mobile_login', 'mobile_qr_generate', 'mobile_qr_verify', 'mobile_qr_status',
    'mobile_poll', 'mobile_chat_history', 'mobile_chat_image', 'mobile_send', 'mobile_takeover', 'mobile_chat_ban', 'mobile_ai_suggest',
    'mobile_client_info', 'mobile_canned_responses', 'mobile_heartbeat', 'mobile_presence', 'mobile_widget_summary', 'mobile_notify_prefs', 'mobile_logout',
    'mobile_tickets', 'mobile_ticket_detail', 'mobile_ticket_image', 'mobile_ticket_reply', 'mobile_ticket_create', 'mobile_ticket_ai_analyze', 'mobile_ticket_ai_options', 'mobile_ticket_update', 'mobile_autopilot_send', 'mobile_autopilot_draft',
    'mobile_clients', 'mobile_client_detail', 'mobile_client_add_note',
    'mobile_services', 'mobile_service_update_status',
    'mobile_invoices', 'mobile_invoice_detail', 'mobile_invoice_mark_paid',
    'mobile_register_fcm', 'mobile_unregister_fcm',
    'mobile_dashboard', 'mobile_my_stats', 'mobile_top_problems',
    'mobile_copilot_sessions', 'mobile_copilot_history', 'mobile_copilot_image', 'mobile_copilot_send', 'mobile_copilot_delete', 'mobile_copilot_execute', 'mobile_copilot_rollback', 'mobile_search', 'mobile_orders', 'mobile_order_detail', 'mobile_order_action',
    'mobile_domains', 'mobile_domain_detail', 'mobile_domain_action',
    'mobile_invoice_billing', 'mobile_invoice_add_payment', 'mobile_invoice_apply_credit',
    'mobile_invoice_edit', 'mobile_invoice_publish', 'mobile_invoice_cancel', 'mobile_invoice_reissue', 'mobile_invoice_view_as_client',
    'mobile_service_info', 'mobile_service_command', 'mobile_service_edit', 'mobile_client_edit_info', 'mobile_client_edit', 'mobile_ticket_service_options', 'mobile_ticket_set_service', 'mobile_client_service_options',
    'mobile_ticket_inserts', 'mobile_ticket_ai_tool', 'mobile_ticket_message',
    'admin_test_firebase_push',
    'mobile_apk_download'
];
if (!in_array($action, $allowedActions, true)) {
    header('HTTP/1.1 400 Bad Request');
    echo json_encode(['status' => 'error', 'message' => 'Unsupported action.']);
    exit;
}

if ($action === 'server_sso') {
    require_once __DIR__ . '/lib/PermissionService.php';
    if (!\SahdevCloud\Lib\PermissionService::hasPermission((int) $adminId, \SahdevCloud\Lib\PermissionService::PERM_SERVER_ACCESS)) {
        header('HTTP/1.1 403 Forbidden');
        header('Content-Type: text/html; charset=utf-8');
        echo '<!DOCTYPE html><html><head><title>Access Denied</title><style>body{font-family:-apple-system,sans-serif;text-align:center;padding:50px;color:#333;}h2{color:#e53e3e;}</style></head><body><h2>Access Denied</h2><p>Your WHMCS admin role does not have permission to access server control panels.</p><p><a href="javascript:window.close();" style="color:#3182ce;">Close Window</a></p></body></html>';
        exit;
    }

    $serverId = (int) ($_REQUEST['server_id'] ?? ($_GET['server_id'] ?? 0));
    require_once __DIR__ . '/lib/ServerTelemetryService.php';
    \SahdevCloud\Lib\ServerTelemetryService::performServerSso($serverId);
    exit;
}

// Every admin POST needs the CSRF token, the global alert toast's too (hooks.php). Skipped only for
// the actions allowed by GET above and the chat widget; mobile actions exited above with the app's token.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$isGetAllowed && !$isClientChatAction && !$isMobileAction) {
    $requestToken = (string) ($_REQUEST['token'] ?? '');
    if ($requestToken !== '' && strpos($requestToken, '<') !== false) {
        // Some callers may accidentally pass the full generate_token("form") HTML.
        if (preg_match('/name=["\']token["\'][^>]*value=["\']([^"\']+)["\']/i', $requestToken, $m)) {
            $requestToken = (string) ($m[1] ?? '');
        } elseif (preg_match('/value=["\']([^"\']+)["\']/i', $requestToken, $m)) {
            $requestToken = (string) ($m[1] ?? '');
        }
    }
    $candidateTokens = [];
    if (!empty($_SESSION['token'])) {
        $candidateTokens[] = (string) $_SESSION['token'];
    }
    if (!empty($_SESSION['tkval'])) {
        $candidateTokens[] = (string) $_SESSION['tkval'];
    }
    if (function_exists('generate_token')) {
        try {
            $generatedToken = (string) generate_token('plain');
            if ($generatedToken !== '') {
                $candidateTokens[] = $generatedToken;
            }
        } catch (\Throwable $e) {
            // Ignore token helper failures and rely on session candidates.
        }
    }
    $candidateTokens = array_values(array_unique(array_filter($candidateTokens, static function ($v) {
        return is_string($v) && $v !== '';
    })));

    $isTokenValid = false;
    foreach ($candidateTokens as $candidate) {
        if (hash_equals($candidate, $requestToken)) {
            $isTokenValid = true;
            break;
        }
    }

    if ($requestToken === '' || !$isTokenValid) {
        header('HTTP/1.1 403 Forbidden');
        echo json_encode(['status' => 'error', 'message' => 'Invalid CSRF token. Please refresh the page and try again.']);
        exit;
    }
}

// The work below can wait minutes on Sahdev Cloud. Holding the PHP session that long kept every other
// WHMCS admin page of this admin loading, so let it go: nothing below writes $_SESSION (reads still work).
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}
// Leaving the page must not stop paid AI work half way: it finishes and is saved for the next visit.
if (in_array($action, ['business', 'abis', 'client_memory', 'analyze_ticket', 'auto_analyze', 'analyze_open_context', 'generate_summary', 'generate_historical_context', 'rewrite_reply', 'generate_canned_template', 'score_reply', 'run_tools_for_ticket', 'run_tools_queue', 'run_manual_tool', 'copilot_send_message', 'copilot_stream'], true)) {
    @ignore_user_abort(true);
    @set_time_limit(360);
}

$ticketId = (int) ($_REQUEST['ticket_id'] ?? 0);
$userId = (int) ($_POST['userid'] ?? 0);
$tone = strip_tags($_POST['tone'] ?? '');
$instruction = strip_tags($_POST['instruction'] ?? '');
$intensity = (int) ($_POST['intensity'] ?? 3);
$intent = strip_tags($_POST['intent'] ?? 'AUTO');
$technicalContext = $_POST['technical_context'] ?? '';

// Inject dive intensity context if higher than normal
if ($intensity > 3) {
    $intensityLabels = [
        4 => "Deep Dive (Be highly rigorous and exhaustive)",
        5 => "Maximum Intensity (Leave absolutely no stone unturned, hyper-detailed and rigorous analysis)"
    ];
    $label = $intensityLabels[$intensity] ?? "Deep rigorous focus";
    $intensityContext = "DIVE INTENSITY RULE: The admin has requested an intensity level of {$intensity}/5. {$label}. Please ensure your ROOT_CAUSE and INTERNAL_ACTION_PLAN are profoundly detailed and rigorous.";
    $instruction = empty($instruction) ? $intensityContext : $instruction . "\n\n" . $intensityContext;
}

// Refining a draft in rounds (ticket panel): the edited draft and the requests so far; replies left out.
require_once __DIR__ . '/lib/DraftRefine.php';
$refineDraft = \SahdevCloud\Lib\DraftRefine::text($_POST['refine_draft'] ?? '');
$refineFull = !empty($_POST['refine_full']) && $_POST['refine_full'] !== '0' && $_POST['refine_full'] !== 'false'; // "Read the whole ticket"
$refineTurns = \SahdevCloud\Lib\DraftRefine::turns($_POST['refine_turns'] ?? '');
$refineRound = trim($refineDraft) !== '' || $refineTurns;
$refineBase = $instruction; // the reply-only round sends the requests apart
if ($refineRound) {
    $instruction = \SahdevCloud\Lib\DraftRefine::instruction($instruction, $refineDraft, $refineTurns);
}
$excludeReplyIds = \SahdevCloud\Lib\DraftRefine::excluded($_POST['exclude_messages'] ?? '');

    $ticketNotRequiredActions = [
        'search_canned_responses', 'generate_canned_template', 'save_canned_response', 'save_kb_article', 'delete_audit_entries',
        'get_analytics', 'get_ticket_insights', 'trigger_cron_run', 'get_insights_queue', 'analyze_single_insight',
        'test_whmcs_cron_http', 'run_tools_queue', 'get_tools_operations',
        'get_open_payload', 'analyze_open_context',
        'business', 'abis', 'client_memory', 'autopilot_test_run', 'set_ui_theme', 'set_theme_mode', 'get_header_server_widget', 'incident_feed_op', 'incident_poll_server', 'snooze_cloud_banner', 'refresh_cloud_balance',
        'copilot_send_message', 'copilot_image', 'copilot_stream', 'copilot_execute_op', 'copilot_rollback_op',
        'chat_takeover', 'fetch_openrouter_models', 'get_metrics_data',
        'client_chat_init', 'client_chat_message', 'client_chat_escalate',
        'client_chat_get_history', 'client_chat_load_session', 'client_chat_new_session',
        'client_chat_poll', 'client_chat_typing', 'client_chat_summon',
        'client_chat_rate_message',
        'admin_heartbeat', 'admin_ack_new_visitor', 'admin_live_console_poll', 'admin_live_console_send', 'admin_live_console_image',
        'admin_live_console_takeover', 'admin_live_console_release', 'admin_live_console_ban', 'admin_live_console_suggest_reply',
        'admin_live_console_convert_ticket', 'admin_live_console_account_info', 'admin_live_console_link_email',
        'admin_claim_summon', 'admin_dismiss_summon', 'admin_live_console_dismiss_summon',
        'admin_live_console_edit_msg', 'admin_live_console_delete_msg',
        'admin_live_console_canned_responses', 'admin_live_console_canned_create',
        'admin_live_console_canned_update', 'admin_live_console_canned_delete',
        // Sahdev Mobile Live Chat / Support App (Android/Flutter)
        'mobile_login', 'mobile_qr_generate', 'mobile_qr_verify', 'mobile_qr_status',
        'mobile_poll', 'mobile_chat_history', 'mobile_chat_image', 'mobile_send', 'mobile_takeover', 'mobile_chat_ban',
        'mobile_ai_suggest', 'mobile_client_info', 'mobile_canned_responses',
        'mobile_heartbeat', 'mobile_presence', 'mobile_widget_summary', 'mobile_notify_prefs', 'mobile_logout',
        'mobile_tickets', 'mobile_ticket_detail', 'mobile_ticket_image', 'mobile_ticket_reply', 'mobile_ticket_create', 'mobile_ticket_ai_analyze', 'mobile_ticket_ai_options', 'mobile_ticket_update', 'mobile_autopilot_send', 'mobile_autopilot_draft',
        'mobile_clients', 'mobile_client_detail', 'mobile_client_add_note',
        'mobile_services', 'mobile_service_update_status',
        'mobile_invoices', 'mobile_invoice_detail', 'mobile_invoice_mark_paid',
        'mobile_register_fcm', 'mobile_unregister_fcm', 'mobile_my_stats', 'mobile_top_problems',
        'mobile_copilot_sessions', 'mobile_copilot_history', 'mobile_copilot_image', 'mobile_copilot_send', 'mobile_copilot_delete', 'mobile_copilot_execute', 'mobile_copilot_rollback',
        'admin_test_firebase_push',
        'mobile_apk_download'
    ];
    if (!$ticketId && !in_array($action, $ticketNotRequiredActions, true) && !$isGetAllowed && !$isMobileAction) {
        header('HTTP/1.1 400 Bad Request');
        echo json_encode(['status' => 'error', 'message' => 'Missing Ticket ID.']);
        exit;
    }

    // Role-Based Access Control (RBAC) Permission Enforcement
    require_once __DIR__ . '/lib/PermissionService.php';
    \SahdevCloud\Lib\PermissionService::ensureSchema();

    $actionPermissionMap = [
        'get_autopilot_draft'        => \SahdevCloud\Lib\PermissionService::PERM_TICKET_AI,
        'save_autopilot_draft'       => \SahdevCloud\Lib\PermissionService::PERM_TICKET_AI,
        'get_header_server_widget'    => \SahdevCloud\Lib\PermissionService::PERM_TELEMETRY_VIEW,
        'incident_ticket_op'          => \SahdevCloud\Lib\PermissionService::PERM_INCIDENTS_MANAGE,
        'incident_feed_op'            => \SahdevCloud\Lib\PermissionService::PERM_INCIDENTS_MANAGE,
        'incident_poll_server'        => \SahdevCloud\Lib\PermissionService::PERM_TELEMETRY_VIEW,
        'analyze_ticket'              => \SahdevCloud\Lib\PermissionService::PERM_TICKET_AI,
        'get_payload'                 => \SahdevCloud\Lib\PermissionService::PERM_TICKET_AI,
        'get_case_timeline'           => \SahdevCloud\Lib\PermissionService::PERM_TICKET_AI,
        'ticket_ai_messages'          => \SahdevCloud\Lib\PermissionService::PERM_TICKET_AI,
        'ticket_memory'               => \SahdevCloud\Lib\PermissionService::PERM_TICKET_AI,
        'client_memory'               => \SahdevCloud\Lib\PermissionService::PERM_CLIENT_MEMORY,
        'business'                    => \SahdevCloud\Lib\PermissionService::PERM_METRICS_VIEW,
        'abis'                        => \SahdevCloud\Lib\PermissionService::PERM_METRICS_VIEW,
        'auto_analyze'                => \SahdevCloud\Lib\PermissionService::PERM_TICKET_AI,
        'get_open_payload'            => \SahdevCloud\Lib\PermissionService::PERM_TICKET_AI,
        'analyze_open_context'        => \SahdevCloud\Lib\PermissionService::PERM_TICKET_AI,
        'save_response'               => \SahdevCloud\Lib\PermissionService::PERM_TICKET_AI,
        'score_reply'                 => \SahdevCloud\Lib\PermissionService::PERM_ANALYTICS_VIEW,
        'get_rewrite_payload'         => \SahdevCloud\Lib\PermissionService::PERM_REWRITE_REPLY,
        'rewrite_reply'               => \SahdevCloud\Lib\PermissionService::PERM_REWRITE_REPLY,
        'generate_summary'            => \SahdevCloud\Lib\PermissionService::PERM_SUMMARIZER,
        'get_summary'                 => \SahdevCloud\Lib\PermissionService::PERM_SUMMARIZER,
        'delete_summary'              => \SahdevCloud\Lib\PermissionService::PERM_SUMMARIZER,
        'generate_historical_context' => \SahdevCloud\Lib\PermissionService::PERM_HISTORICAL_CTX,
        'get_historical_context'      => \SahdevCloud\Lib\PermissionService::PERM_HISTORICAL_CTX,
        'delete_historical_context'   => \SahdevCloud\Lib\PermissionService::PERM_HISTORICAL_CTX,
        'search_canned_responses'     => \SahdevCloud\Lib\PermissionService::PERM_CANNED_KB,
        'generate_canned_template'    => \SahdevCloud\Lib\PermissionService::PERM_KNOWLEDGE_MANAGE,
        'save_canned_response'        => \SahdevCloud\Lib\PermissionService::PERM_KNOWLEDGE_MANAGE,
        'save_kb_article'             => \SahdevCloud\Lib\PermissionService::PERM_KNOWLEDGE_MANAGE,
        'run_tools_for_ticket'        => \SahdevCloud\Lib\PermissionService::PERM_TOOLS_EXECUTE,
        'get_diagnostic_method'       => \SahdevCloud\Lib\PermissionService::PERM_TOOLS_EXECUTE,
        'get_tools_ticket_status'     => \SahdevCloud\Lib\PermissionService::PERM_TOOLS_EXECUTE,
        'run_tools_queue'             => \SahdevCloud\Lib\PermissionService::PERM_TOOLS_EXECUTE,
        'get_tools_operations'        => \SahdevCloud\Lib\PermissionService::PERM_TOOLS_EXECUTE,
        'run_manual_tool'             => \SahdevCloud\Lib\PermissionService::PERM_TOOLS_EXECUTE,
        'autopilot_test_run'          => \SahdevCloud\Lib\PermissionService::PERM_SETTINGS_MANAGE,
        'auto_resolve_switch'         => \SahdevCloud\Lib\PermissionService::PERM_TICKET_AI,
        'trigger_cron_run'            => \SahdevCloud\Lib\PermissionService::PERM_SETTINGS_MANAGE,
        'test_whmcs_cron_http'        => \SahdevCloud\Lib\PermissionService::PERM_SETTINGS_MANAGE,
        'analyze_single_insight'      => \SahdevCloud\Lib\PermissionService::PERM_TICKET_AI,
        'get_ticket_insights'         => \SahdevCloud\Lib\PermissionService::PERM_TICKET_AI,
        'get_insights_queue'          => \SahdevCloud\Lib\PermissionService::PERM_TICKET_AI,
        'get_analytics'               => \SahdevCloud\Lib\PermissionService::PERM_ANALYTICS_VIEW,
        'get_analytics_period'        => \SahdevCloud\Lib\PermissionService::PERM_ANALYTICS_VIEW,
        'delete_audit_entries'        => \SahdevCloud\Lib\PermissionService::PERM_AUDIT_MANAGE,
        'copilot_send_message'        => \SahdevCloud\Lib\PermissionService::PERM_COPILOT_USE,
        'copilot_image'               => \SahdevCloud\Lib\PermissionService::PERM_COPILOT_USE,
        'copilot_stream'              => \SahdevCloud\Lib\PermissionService::PERM_COPILOT_USE,
        'copilot_execute_op'          => \SahdevCloud\Lib\PermissionService::PERM_OPS_EXECUTE,
        'copilot_rollback_op'         => \SahdevCloud\Lib\PermissionService::PERM_OPS_ROLLBACK,
        'chat_takeover'               => \SahdevCloud\Lib\PermissionService::PERM_CLIENT_CHAT_MANAGE,
        'fetch_openrouter_models'     => \SahdevCloud\Lib\PermissionService::PERM_SETTINGS_MANAGE,
        'get_metrics_data'            => \SahdevCloud\Lib\PermissionService::PERM_METRICS_VIEW,
        // Live Console actions: same permission as the live_console page, their only caller.
        // admin_claim_summon and admin_dismiss_summon stay unmapped, because the global alert
        // toast is shown to ticket_ai/settings admins too.
        'admin_live_console_poll'             => \SahdevCloud\Lib\PermissionService::PERM_CLIENT_CHAT_MANAGE,
        'admin_live_console_send'             => \SahdevCloud\Lib\PermissionService::PERM_CLIENT_CHAT_MANAGE,
        'admin_live_console_image'            => \SahdevCloud\Lib\PermissionService::PERM_CLIENT_CHAT_MANAGE,
        'admin_live_console_takeover'         => \SahdevCloud\Lib\PermissionService::PERM_CLIENT_CHAT_MANAGE,
        'admin_live_console_release'          => \SahdevCloud\Lib\PermissionService::PERM_CLIENT_CHAT_MANAGE,
        'admin_live_console_ban'              => \SahdevCloud\Lib\PermissionService::PERM_CLIENT_CHAT_MANAGE,
        'admin_live_console_dismiss_summon'   => \SahdevCloud\Lib\PermissionService::PERM_CLIENT_CHAT_MANAGE,
        'admin_live_console_suggest_reply'    => \SahdevCloud\Lib\PermissionService::PERM_CLIENT_CHAT_MANAGE,
        'admin_live_console_convert_ticket'   => \SahdevCloud\Lib\PermissionService::PERM_CLIENT_CHAT_MANAGE,
        'admin_live_console_account_info'     => \SahdevCloud\Lib\PermissionService::PERM_CLIENT_CHAT_MANAGE,
        'admin_live_console_link_email'       => \SahdevCloud\Lib\PermissionService::PERM_CLIENT_CHAT_MANAGE,
        'admin_live_console_edit_msg'         => \SahdevCloud\Lib\PermissionService::PERM_CLIENT_CHAT_MANAGE,
        'admin_live_console_delete_msg'       => \SahdevCloud\Lib\PermissionService::PERM_CLIENT_CHAT_MANAGE,
        'admin_live_console_canned_responses' => \SahdevCloud\Lib\PermissionService::PERM_CLIENT_CHAT_MANAGE,
        'admin_live_console_canned_create'    => \SahdevCloud\Lib\PermissionService::PERM_CLIENT_CHAT_MANAGE,
        'admin_live_console_canned_update'    => \SahdevCloud\Lib\PermissionService::PERM_CLIENT_CHAT_MANAGE,
        'admin_live_console_canned_delete'    => \SahdevCloud\Lib\PermissionService::PERM_CLIENT_CHAT_MANAGE,
    ];
    // Staff-app WHMCS writes (orders, domains, payments, module commands) need ops_execute; the mobile
    // dispatcher above enforces this map plus the admin's WHMCS role permissions in MobileOpsService.
    $actionPermissionMap += \SahdevCloud\Lib\MobileOpsService::sahdevPermissionMap();

    if (isset($actionPermissionMap[$action]) && $adminId) {
        $requiredPerm = $actionPermissionMap[$action];
        if (!\SahdevCloud\Lib\PermissionService::hasPermission((int) $adminId, $requiredPerm)) {
            header('HTTP/1.1 403 Forbidden');
            echo json_encode([
                'status' => 'error',
                'message' => "Access Denied: Your WHMCS admin role does not have permission for '{$requiredPerm}'."
            ]);
            exit;
        }
    }

try {
    // These actions need no AI provider. Keep note reads/writes behind the
    // existing admin-session, POST and CSRF guards above.
    if (in_array($action, ['get_autopilot_draft', 'save_autopilot_draft'], true)) {
        try {
            $noteId = (int) ($_POST['note_id'] ?? 0);
            if ($ticketId <= 0 || $noteId <= 0) {
                throw new \InvalidArgumentException('A ticket and draft note are required.', 422);
            }
            $draft = $action === 'save_autopilot_draft'
                ? \SahdevCloud\Lib\AutopilotDrafts::save($ticketId, $noteId, (int) $adminId, (string) ($_POST['body'] ?? ''), (string) ($_POST['revision'] ?? ''))
                : \SahdevCloud\Lib\AutopilotDrafts::read($ticketId, $noteId, (int) $adminId);
            echo json_encode(['status' => 'success', 'data' => $draft]);
        } catch (\Throwable $e) {
            $code = (int) $e->getCode();
            http_response_code(in_array($code, [403, 404, 409, 422], true) ? $code : 500);
            echo json_encode(['status' => 'error', 'message' => in_array($code, [403, 404, 409, 422], true)
                ? $e->getMessage() : 'Unable to load or save the draft. Please try again.']);
        }
        exit;
    }

    require_once __DIR__ . '/lib/TicketDataExtractor.php';
    require_once __DIR__ . '/lib/AdminPreferences.php';
    require_once __DIR__ . '/lib/AIController.php';
    require_once __DIR__ . '/lib/SchemaManager.php';
    require_once __DIR__ . '/lib/SafeOpsService.php';
    require_once __DIR__ . '/lib/ChatService.php';
    require_once __DIR__ . '/lib/MetricsIntelligenceService.php';
    require_once __DIR__ . '/modules/ToolsExecution/ToolsExecutionService.php';

    $forceRegenerate = !empty($_POST['force_regenerate']) && $_POST['force_regenerate'] === 'true';
    $forceFallback = !empty($_POST['force_fallback']) && $_POST['force_fallback'] === 'true';
    $useSummaryRaw = $_POST['use_summary'] ?? '1';
    $useSummary = ($useSummaryRaw === '1' || $useSummaryRaw === 'true' || $useSummaryRaw === 'on' || $useSummaryRaw === true);
    
    $includeHistoryRaw = $_POST['include_historical_context'] ?? '0';
    $includeHistory = ($includeHistoryRaw === '1' || $includeHistoryRaw === 'true' || $includeHistoryRaw === 'on' || $includeHistoryRaw === true);
    $includeToolsRaw = $_POST['include_tools_context'] ?? '1';
    $includeTools = ($includeToolsRaw === '1' || $includeToolsRaw === 'true' || $includeToolsRaw === 'on' || $includeToolsRaw === true);
    $includeAdminNotesRaw = $_POST['include_admin_notes'] ?? '0';
    $includeAdminNotes = ($includeAdminNotesRaw === '1' || $includeAdminNotesRaw === 'true' || $includeAdminNotesRaw === 'on' || $includeAdminNotesRaw === true);

    // The ticket panel's "Test method" for this run. Choosing one needs the same permission as running tools.
    $diagnosticMethod = is_string($_POST['diagnostic_method'] ?? null) ? $_POST['diagnostic_method'] : '';
    if (!$includeTools || !isset(\SahdevCloud\Lib\DiagnosticWorkflow::METHODS[$diagnosticMethod])
        || !\SahdevCloud\Lib\PermissionService::hasPermission((int) $adminId, \SahdevCloud\Lib\PermissionService::PERM_TOOLS_EXECUTE)) {
        $diagnosticMethod = '';
    }
    if ($diagnosticMethod !== '') {
        $forceRegenerate = true; // a reply cached from another method's tests is not the answer
    }

    $postOverrideProviderId = (int) ($_POST['override_provider_id'] ?? 0);
    $postOverrideProviderId = $postOverrideProviderId > 0 ? $postOverrideProviderId : null;

    // Auto-migration for overwrites without reactivation, specifically for AJAX calls
    try {
        \WHMCS\Database\Capsule::table('tblsahdevcli_providers')->first();
        \WHMCS\Database\Capsule::table('tblsahdevcli_settings')->select('primary_provider_id')->first();
        \WHMCS\Database\Capsule::table('tblsahdevcli_client_context_cache')->first();
    } catch (\Exception $e) {
        require_once __DIR__ . '/sahdevcloud.php';
        if (function_exists('sahdevcloud_activate')) {
            sahdevcloud_activate();
        }
    }

    \SahdevCloud\Lib\AdminPreferences::ensureSchema();
    $settingsRow = \WHMCS\Database\Capsule::table('tblsahdevcli_settings')->first();
    $settingsArray = $settingsRow ? (array) $settingsRow : [];

    $overrideProviderId = \SahdevCloud\Lib\AdminPreferences::mergeEffectiveOverride(
        $postOverrideProviderId,
        (int) $adminId,
        $settingsArray
    );

    $skipPrefGuardActions = [
        'copilot_send_message', 'copilot_image', 'copilot_stream', 'copilot_execute_op', 'copilot_rollback_op',
        'chat_takeover', 'fetch_openrouter_models', 'get_metrics_data', 'business', 'abis',
        'client_chat_init', 'client_chat_message', 'client_chat_escalate',
        'client_chat_get_history', 'client_chat_load_session', 'client_chat_new_session',
        // Sahdev Mobile Support App (Android/Flutter)
        'mobile_login', 'mobile_qr_generate', 'mobile_qr_verify', 'mobile_qr_status',
        'mobile_poll', 'mobile_chat_history', 'mobile_chat_image', 'mobile_send', 'mobile_takeover', 'mobile_chat_ban',
        'mobile_ai_suggest', 'mobile_client_info', 'mobile_canned_responses',
        'mobile_heartbeat', 'mobile_presence', 'mobile_notify_prefs', 'mobile_logout', 'mobile_register_fcm', 'mobile_unregister_fcm',
        'admin_test_firebase_push',
        'mobile_apk_download'
    ];
    $actionMap = \SahdevCloud\Lib\AdminPreferences::actionFeatureMap();
    if (!$isMobileAction && !in_array($action, \SahdevCloud\Lib\AdminPreferences::unguardedActions(), true) && !in_array($action, $skipPrefGuardActions, true)) {
        $featureKey = $actionMap[$action] ?? \SahdevCloud\Lib\AdminPreferences::FEATURE_TICKET_AI;
        try {
            \SahdevCloud\Lib\AdminPreferences::assertFeatureOrThrow($featureKey, (int) $adminId, $settingsRow);
        } catch (\RuntimeException $e) {
            header('HTTP/1.1 403 Forbidden');
            echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
            exit;
        }
    }

    // Ops uses its own provider routing. A missing Ticket AI provider must not
    // prevent Copilot, confirmed operations, or rollback from reaching their handlers.
    $isCopilotAction = in_array($action, [
        'copilot_send_message', 'copilot_image', 'copilot_stream', 'copilot_execute_op', 'copilot_rollback_op', 'chat_takeover',
    ], true);
    // v6 Phase 8: settings this action changes are sent to Sahdev Cloud, the source of truth.
    $cloudSettingsSync = \SahdevCloud\Lib\Cloud\CloudSync::forCurrentInstall();
    $cloudSettingsBefore = $cloudSettingsSync ? $cloudSettingsSync->snapshot(['settings']) : null;

    $controller = ($isCopilotAction || $action === 'get_case_timeline') ? null : new \SahdevCloud\Lib\AIController($ticketId, $adminId);
    if ($controller) {
        $controller->diagnosticMethod = $diagnosticMethod;
        $controller->excludeReplyIds = $excludeReplyIds;
    }
    if ($refineRound) {
        $forceRegenerate = true; // each round is a new draft, never the cached one
    }

    if ($action === 'get_analytics_period') {
        // AJAX: return period-filtered KPI data for the analytics dashboard
        require_once __DIR__ . '/controllers/AdminController.php';
        $vars = ['modulelink' => 'addonmodules.php?module=sahdevcloud'];
        $adminCtrl = new \SahdevCloud\Controllers\AdminController($vars);
        echo $adminCtrl->analytics_data();
        exit;
    } elseif ($action === 'ticket_ai_messages') {
        $response = ['status' => 'success', 'messages' => \SahdevCloud\Lib\DraftRefine::messages((int) $ticketId)];
    } elseif ($action === 'ticket_memory') {
        require_once __DIR__ . '/lib/ContextEngine.php';
        $response = ['status' => 'success', 'memory' => \SahdevCloud\Lib\ContextEngine::memoryView((int) $ticketId)];
    } elseif ($action === 'client_memory') {
        $response = \SahdevCloud\Lib\ClientMemoryPage::ajax($_POST, (int) $adminId);
    } elseif ($action === 'business') {
        require_once __DIR__ . '/lib/BiPage.php';
        $response = \SahdevCloud\Lib\BiPage::ajax($_POST, (int) $adminId);
    } elseif ($action === 'abis') {
        require_once __DIR__ . '/lib/AbisPage.php';
        $response = \SahdevCloud\Lib\AbisPage::ajax($_POST, (int) $adminId);
    } elseif ($action === 'get_case_timeline') {
        $response = ['status'=>'success', 'data'=>\SahdevCloud\Lib\CaseTimeline::view((int)$ticketId)];
    } elseif ($action === 'get_open_payload') {
        if ($userId <= 0) {
            throw new \Exception('Missing or invalid userid.');
        }
        $response = $controller->getOpenContextPayload($userId, $tone, $instruction, $forceRegenerate, $intent, $technicalContext, $overrideProviderId, $includeTools, $includeAdminNotes);
    } elseif ($action === 'analyze_open_context') {
        if ($userId <= 0) {
            throw new \Exception('Missing or invalid userid.');
        }
        $response = $controller->getOpenContextAnalysis($userId, $tone, $instruction, $forceRegenerate, false, $intent, $technicalContext, $overrideProviderId, $includeTools, $includeAdminNotes);
    } elseif ($action === 'get_payload') {
        $response = $controller->getPayload($tone, $instruction, $forceRegenerate, $intent, $useSummary, $includeHistory, $technicalContext, $overrideProviderId, $includeTools, $includeAdminNotes);
    } elseif ($action === 'save_response') {
        $hashSignature = $_POST['hash_signature'] ?? '';
        $aiResponseRaw = $_POST['ai_response'] ?? '{}';
        $tokenUsage = (int) ($_POST['token_usage'] ?? 0);
        $execTime = (int) ($_POST['exec_time'] ?? 0);
        $tokenDetails = $_POST['token_details'] ?? [];
        if (!is_array($tokenDetails)) {
            $tokenDetails = json_decode($tokenDetails, true) ?: [];
        }

        $aiResponseStr = trim($aiResponseRaw);
        // Decode base64 if it's not starting with a JSON brace
        if (!empty($aiResponseStr) && !str_starts_with($aiResponseStr, '{') && !str_starts_with($aiResponseStr, '[')) {
            $decoded = base64_decode($aiResponseStr);
            if ($decoded !== false) {
                $aiResponseStr = $decoded;
            }
        }

        $aiResponse = json_decode($aiResponseStr, true);
        if (!$aiResponse) {
            $err = json_last_error_msg();
            throw new \Exception("Invalid JSON response payload provided. Error: {$err} | Raw: " . substr($aiResponseStr, 0, 800));
        }

        $response = $controller->saveResponse($hashSignature, $aiResponse, $tokenUsage, $execTime, $tokenDetails);
    } elseif ($action === 'get_rewrite_payload') {
        // Returns provider info + rewrite prompt so browser can call LM Studio directly
        $draftText = $_POST['draft_text'] ?? '';
        $response = $controller->getRewritePayload($draftText, $tone ?: 'Professional', $instruction);
    } elseif ($action === 'rewrite_reply') {
        // Server-side rewrite — used for Google providers only
        $draftText = $_POST['draft_text'] ?? '';
        $response = $controller->rewriteReply($draftText, $tone ?: 'Professional', $instruction);
    } elseif ($action === 'auto_analyze') {
        // Feature: Auto-load AI Snapshot on ticket page load (always cached-first, no rate limit penalty on hit)
        $response = $controller->getAnalysis($tone, $instruction, false, false, $intent, $useSummary, $includeHistory, $technicalContext, $overrideProviderId, $includeTools, $includeAdminNotes);
    } elseif ($action === 'generate_summary') {
        // Feature: AI Ticket Summarizer — generate and save a condensed summary
        $response = $controller->generateSummary();
    } elseif ($action === 'get_summary') {
        // Feature: AI Ticket Summarizer — fetch existing summary for a ticket
        $summary = $controller->getSummary();
        $response = $summary
            ? ['status' => 'success', 'summary' => $summary]
            : ['status' => 'not_found', 'summary' => null];
    } elseif ($action === 'delete_summary') {
        // Feature: AI Ticket Summarizer — delete saved summary
        $response = $controller->deleteSummary();
    } elseif ($action === 'generate_historical_context') {
        $limit = (int) ($_POST['limit'] ?? 7);
        $response = $controller->generateHistoricalContext($limit);
    } elseif ($action === 'get_historical_context') {
        $context = $controller->getHistoricalContext();
        $response = $context
            ? ['status' => 'success', 'historical_context' => $context]
            : ['status' => 'not_found', 'historical_context' => null];
    } elseif ($action === 'delete_historical_context') {
        $response = $controller->deleteHistoricalContext();
    } elseif ($action === 'score_reply') {
        // Feature: Response Quality Scorer
        $replyText = $_POST['reply_text'] ?? '';
        $isAiGenerated = !empty($_POST['is_ai_generated']) && $_POST['is_ai_generated'] === 'true';
        $response = $controller->scoreReply($replyText, $isAiGenerated);
    } elseif ($action === 'delete_audit_entries') {
        // Feature: AI Audit Trail — delete entries older than X days via AJAX
        $days = (int) ($_POST['days'] ?? 30);
        if ($days > 0) {
            $cutoffDate = \Carbon\Carbon::now()->subDays($days);
            $deleted = \WHMCS\Database\Capsule::table('tblsahdevcli_audit_trail')
                ->where('created_at', '<', $cutoffDate)
                ->delete();
            $response = ['status' => 'success', 'message' => "Deleted {$deleted} audit entries.", 'deleted_count' => $deleted];
        } else {
            $response = ['status' => 'error', 'message' => 'Invalid days parameter.'];
        }
    } elseif ($action === 'search_canned_responses') {
        // Feature: Canned Response Generator — search combinations of tables
        $query = $_POST['query'] ?? '';
        $response = $controller->searchCannedResponses($query);
    } elseif ($action === 'generate_canned_template') {
        // Feature: Canned Response Generator — turn a draft into a general template
        $draftText = $_POST['draft_text'] ?? '';
        $response = $controller->generateCannedTemplate($draftText);
    } elseif ($action === 'save_canned_response') {
        // Feature: Canned Response Generator — save generated template into the DB
        $title = $_POST['title'] ?? '';
        $templateText = $_POST['template_text'] ?? '';
        $response = $controller->saveCannedResponse($title, $templateText);
    } elseif ($action === 'save_kb_article') {
        // Feature: Canned Response Generator — save generated template as a KB article
        $title = $_POST['title'] ?? '';
        $templateText = $_POST['template_text'] ?? '';
        $response = $controller->saveKbArticle($title, $templateText);
    } elseif ($action === 'get_analytics') {
        // Feature 8: AI Performance Analytics
        $response = $controller->getAnalyticsData();
    } elseif ($action === 'get_ticket_insights') {
        // Ticket Insights: fetch bulk sentiment/urgency data for ticket list badges
        $rawIds = $_POST['ticket_ids'] ?? [];
        if (!is_array($rawIds)) {
            $rawIds = json_decode($rawIds, true) ?: [];
        }
        $rawTids = $_POST['ticket_tids'] ?? [];
        if (!is_array($rawTids)) {
            $rawTids = json_decode($rawTids, true) ?: [];
        }

        $ticketIds = array_map('intval', array_filter($rawIds));
        $maskToId  = [];

        if (!empty($rawTids)) {
            $masks = array_unique(array_filter(array_map('trim', array_map('strval', $rawTids))));
            if (!empty($masks)) {
                $pairs = \WHMCS\Database\Capsule::table('tbltickets')
                    ->whereIn('tid', $masks)
                    ->get(['id', 'tid']);
                foreach ($pairs as $p) {
                    $maskToId[(string) $p->tid] = (int) $p->id;
                    $ticketIds[]               = (int) $p->id;
                }
            }
        }

        $ticketIds = array_values(array_unique(array_filter($ticketIds)));

        if (empty($ticketIds)) {
            $response = [
                'status'     => 'success',
                'insights'   => [],
                'mask_to_id' => new \stdClass(),
            ];
        } else {
            require_once __DIR__ . '/lib/TicketInsights.php';
            $insights = \SahdevCloud\Lib\TicketInsights::forTickets($ticketIds);
            $response = [
                'status'     => 'success',
                'insights'   => $insights,
                'mask_to_id' => empty($maskToId) ? new \stdClass() : $maskToId,
            ];
        }
    } elseif ($action === 'get_insights_queue') {
        // Returns the list of ticket IDs that need analysis (used by the incremental manual trigger)
        require_once __DIR__ . '/lib/TicketDataExtractor.php';
        require_once __DIR__ . '/lib/AIController.php';
        require_once __DIR__ . '/lib/CronProcessor.php';

        $processor = new \SahdevCloud\Lib\CronProcessor();
        $queue     = $processor->getQueue();
        $response  = ['status' => 'success', 'queue' => $queue, 'total' => count($queue)];

    } elseif ($action === 'analyze_single_insight') {
        // Processes ONE ticket for insights — called repeatedly by the incremental JS loop
        $singleTicketId = (int) ($_POST['ticket_id'] ?? 0);
        if (!$singleTicketId) {
            $response = ['status' => 'error', 'message' => 'Missing ticket_id'];
        } else {
            require_once __DIR__ . '/lib/TicketDataExtractor.php';
            require_once __DIR__ . '/lib/AIController.php';
            require_once __DIR__ . '/lib/CronProcessor.php';

            // Give a single ticket plenty of time (Replicate can be slow)
            @set_time_limit(180);
            @ignore_user_abort(true);

            $processor = new \SahdevCloud\Lib\CronProcessor();
            try {
                $processor->analyzeTicket($singleTicketId);
                $response = ['status' => 'success', 'ticket_id' => $singleTicketId];
            } catch (\Throwable $e) {
                $response = ['status' => 'error', 'ticket_id' => $singleTicketId, 'message' => $e->getMessage()];
            }
        }

    } elseif ($action === 'test_whmcs_cron_http') {
        // Admin-only: GET the configured WHMCS cron.php over HTTP for debugging (may run full WHMCS cron).
        require_once __DIR__ . '/lib/CronUrlHelper.php';

        $posted = trim((string) ($_POST['test_url'] ?? ''));
        $row    = \WHMCS\Database\Capsule::table('tblsahdevcli_settings')->first();
        $saved  = trim((string) ($row->insights_cron_http_url ?? ''));
        $url    = $posted !== '' ? $posted : \SahdevCloud\Lib\CronUrlHelper::effectiveHttpUrl($saved ?: null);

        if ($url === '' || !preg_match('#^https?://#i', $url)) {
            $response = [
                'status'  => 'error',
                'message' => 'No valid HTTP(S) URL. Enter a full URL (include https:// and any token query string WHMCS requires), or save a default under Ticket Insights settings.',
            ];
        } else {
            $t0 = microtime(true);
            $body = false;
            $code = 0;
            $err  = '';

            if (function_exists('curl_init')) {
                $ch = curl_init($url);
                curl_setopt_array($ch, [
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_FOLLOWLOCATION => true,
                    CURLOPT_MAXREDIRS      => 5,
                    CURLOPT_TIMEOUT        => 120,
                    CURLOPT_CONNECTTIMEOUT => 20,
                    CURLOPT_SSL_VERIFYPEER => true,
                    CURLOPT_USERAGENT      => 'SahdevAddon/WHMCS-Cron-Test',
                ]);
                $body = curl_exec($ch);
                $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
                $err  = (string) curl_error($ch);
                curl_close($ch);
            } else {
                $ctx = stream_context_create([
                    'http' => [
                        'timeout'         => 120,
                        'follow_location' => 1,
                        'user_agent'      => 'SahdevAddon/WHMCS-Cron-Test',
                    ],
                    'ssl'  => [
                        'verify_peer'      => true,
                        'verify_peer_name' => true,
                    ],
                ]);
                $body = @file_get_contents($url, false, $ctx);
                if ($body === false) {
                    $err = 'file_get_contents failed (enable curl or check allow_url_fopen)';
                } else {
                    $code = 200;
                    if (isset($http_response_header[0]) && preg_match('#\s(\d{3})\s#', $http_response_header[0], $m)) {
                        $code = (int) $m[1];
                    }
                }
            }

            $ms      = (int) round((microtime(true) - $t0) * 1000);
            $rawLen  = is_string($body) ? strlen($body) : 0;
            $preview = is_string($body) ? mb_substr(trim(strip_tags($body)), 0, 2000) : '';

            $response = [
                'status'       => ($err !== '' && $body === false) ? 'error' : 'success',
                'message'      => $err !== '' ? $err : 'Request finished.',
                'url_tested'   => $url,
                'http_code'    => $code,
                'duration_ms'  => $ms,
                'bytes'        => $rawLen,
                'body_preview' => $preview,
                'curl_error'   => $err,
            ];
        }

    } elseif ($action === 'trigger_cron_run') {
        // Manually trigger full background cron suite from admin UI
        @set_time_limit(600);
        @ignore_user_abort(true);
        require_once __DIR__ . '/lib/TicketDataExtractor.php';
        require_once __DIR__ . '/lib/AIController.php';
        require_once __DIR__ . '/lib/CronProcessor.php';
        require_once __DIR__ . '/lib/ServerTelemetryService.php';
        require_once __DIR__ . '/lib/IncidentDetectionService.php';
        require_once __DIR__ . '/modules/ToolsExecution/ToolsExecutionService.php';

        $cronSummary = [
            'telemetry' => null,
            'incidents' => null,
            'insights'  => null,
            'tools'     => null,
            'errors'    => [],
        ];

        try {
            $cronSummary['telemetry'] = \SahdevCloud\Lib\ServerTelemetryService::pollActiveServers(true);
        } catch (\Throwable $te) {
            $cronSummary['errors'][] = 'Telemetry error: ' . $te->getMessage();
        }

        try {
            $cronSummary['incidents'] = \SahdevCloud\Lib\IncidentDetectionService::evaluateClusters();
        } catch (\Throwable $ie) {
            $cronSummary['errors'][] = 'Incident clustering error: ' . $ie->getMessage();
        }

        try {
            $processor = new \SahdevCloud\Lib\CronProcessor();
            $cronSummary['insights'] = $processor->run(true);
        } catch (\Throwable $pe) {
            $cronSummary['errors'][] = 'Insights error: ' . $pe->getMessage();
        }

        try {
            $cronSummary['tools'] = \SahdevCloud\Modules\ToolsExecution\ToolsExecutionService::runCron(true);
        } catch (\Throwable $txe) {
            $cronSummary['errors'][] = 'Tools execution error: ' . $txe->getMessage();
        }

        // Record successful heartbeat after manual run
        try {
            \WHMCS\Database\Capsule::table('tblsahdevcli_settings')->where('id', 1)->update([
                'last_cron_success' => \Carbon\Carbon::now(),
                'updated_at'        => \Carbon\Carbon::now(),
            ]);
        } catch (\Throwable $e) {}

        $insightsResult = $cronSummary['insights'] ?? [];
        $analyzed = $insightsResult['analyzed'] ?? 0;
        $found = $insightsResult['tickets_found'] ?? 0;
        $telemetryResult = $cronSummary['telemetry'] ?? [];
        $polledServers = $telemetryResult['polled'] ?? 0;

        $msgParts = [];
        if ($polledServers > 0) {
            $msgParts[] = "Polled {$polledServers} server(s)";
        }
        if (!empty($insightsResult['already_running'])) {
            $msgParts[] = "tickets skipped because another run is still working on them";
        } elseif ($analyzed > 0) {
            $msgParts[] = "analyzed {$analyzed} of {$found} ticket(s)";
        } else {
            $msgParts[] = "0 tickets queued";
        }

        $msg = "Cron run complete! " . implode(', ', $msgParts) . ".";
        if (!empty($cronSummary['errors'])) {
            $msg .= ' Warnings: ' . implode(' | ', $cronSummary['errors']);
        }

        $response = ['status' => 'success', 'message' => $msg, 'result' => $cronSummary];
    } elseif ($action === 'run_tools_for_ticket') {
        $runTicketId = (int) ($_POST['ticket_id'] ?? 0);
        $force = !empty($_POST['force']) && $_POST['force'] === '1';
        if ($runTicketId <= 0) {
            $response = ['status' => 'error', 'message' => 'Missing ticket_id'];
        } else {
            $result = \SahdevCloud\Modules\ToolsExecution\ToolsExecutionService::runTicket($runTicketId, (int) $adminId, $force, ['method' => $diagnosticMethod]);
            $summary = \SahdevCloud\Modules\ToolsExecution\ToolsExecutionService::getLatestRunSummary($runTicketId);
            $response = ['status' => 'success', 'result' => $result, 'summary' => $summary];
        }
    } elseif ($action === 'get_diagnostic_method') {
        $response = ['status' => 'success', 'diagnostic' => \SahdevCloud\Modules\ToolsExecution\ToolsExecutionService::diagnosticMethod((int) $ticketId)];
    } elseif ($action === 'get_tools_ticket_status') {
        $runTicketId = (int) ($_POST['ticket_id'] ?? 0);
        if ($runTicketId <= 0) {
            $response = ['status' => 'error', 'message' => 'Missing ticket_id'];
        } else {
            $summary = \SahdevCloud\Modules\ToolsExecution\ToolsExecutionService::getLatestRunSummary($runTicketId);
            $response = ['status' => 'success', 'summary' => $summary];
        }
    } elseif ($action === 'run_tools_queue') {
        $result = \SahdevCloud\Modules\ToolsExecution\ToolsExecutionService::runCron(true);
        $response = ['status' => 'success', 'result' => $result];
    } elseif ($action === 'get_tools_operations') {
        $ops = \SahdevCloud\Modules\ToolsExecution\ToolsExecutionService::listOperations();
        $smart = \SahdevCloud\Modules\ToolsExecution\ToolsExecutionService::inferSmartValues((int) $ticketId, (int) $adminId);
        $response = ['status' => 'success', 'operations' => $ops, 'smart' => $smart];
    } elseif ($action === 'run_manual_tool') {
        $runTicketId = (int) ($_POST['ticket_id'] ?? 0);
        $method = (string) ($_POST['method'] ?? 'GET');
        $path = html_entity_decode((string) ($_POST['path'] ?? ''), ENT_QUOTES);
        $pathParamsRaw = $_POST['path_params'] ?? '{}';
        if (is_string($pathParamsRaw)) $pathParamsRaw = html_entity_decode($pathParamsRaw, ENT_QUOTES);
        $queryRaw = $_POST['query'] ?? '{}';
        if (is_string($queryRaw)) $queryRaw = html_entity_decode($queryRaw, ENT_QUOTES);
        $bodyRaw = $_POST['body'] ?? '{}';
        if (is_string($bodyRaw)) $bodyRaw = html_entity_decode($bodyRaw, ENT_QUOTES);

        $pathParams = is_array($pathParamsRaw) ? $pathParamsRaw : (json_decode($pathParamsRaw, true) ?: []);
        $query = is_array($queryRaw) ? $queryRaw : (json_decode($queryRaw, true) ?: []);
        $body = is_array($bodyRaw) ? $bodyRaw : (json_decode($bodyRaw, true) ?: []);

        // Debug trace: Log what the backend received
        try {
            \WHMCS\Database\Capsule::table('tblsahdevcli_module_logs')->insert([
                'level' => 'debug',
                'source' => 'AJAX::run_manual_tool',
                'message' => sprintf('Manual Tool Request Trace: ticket=%d, path=%s, params=%s', $runTicketId, $path, (string)$pathParamsRaw),
                'ticket_id' => $runTicketId,
                'created_at' => \Carbon\Carbon::now(),
            ]);
        } catch (\Throwable $e) {}

        $manual = \SahdevCloud\Modules\ToolsExecution\ToolsExecutionService::runManualTool($runTicketId, (int) $adminId, $method, $path, $pathParams, $query, $body);
        $summary = \SahdevCloud\Modules\ToolsExecution\ToolsExecutionService::getLatestRunSummary($runTicketId);
        $response = ['status' => 'success', 'result' => $manual, 'summary' => $summary];
    } elseif ($action === 'autopilot_test_run') {
        // ── Manual autopilot test for a specific ticket ──────────────────────
        require_once __DIR__ . '/lib/AutopilotProcessor.php';
        require_once __DIR__ . '/lib/WhmcsTicketTagHelper.php';
        require_once __DIR__ . '/lib/CronProcessor.php';

        $forceTicketId = (int) ($_POST['force_ticket_id'] ?? 0);
        if ($forceTicketId <= 0) {
            $response = ['status' => 'error', 'message' => 'No ticket ID provided for test run.'];
        } else {
            // The reply is generated on Sahdev Cloud (route: the 'autopilot' task).
            $bypassSafety = !empty($_POST['bypass_safety']) && $_POST['bypass_safety'] === '1';
            $autopilot = new \SahdevCloud\Lib\AutopilotProcessor($settingsArray);
            $response = $autopilot->runForceTicket($forceTicketId, $bypassSafety, ($_POST['send_live'] ?? '') === '1');
        }
    } elseif ($action === 'auto_resolve_switch') {
        $note = \SahdevCloud\Lib\AutoResolve::byStaff(\WHMCS\Database\Capsule::table('tbltickets')->where('id', (int) ($_POST['ticket_id'] ?? 0))->first(), (int) $adminId, ($_POST['on'] ?? '') === '1');
        $response = ['status' => in_array($note, ['on', 'off'], true) ? 'success' : 'error', 'message' => \SahdevCloud\Lib\AutoResolve::NOTES[$note]];
    } elseif ($action === 'set_ui_theme') {
        // Quick-switch UI theme preference (classic / remastered)
        $theme = strtolower(trim((string) ($_POST['theme'] ?? '')));
        $allowed = [\SahdevCloud\Lib\AdminPreferences::THEME_CLASSIC, \SahdevCloud\Lib\AdminPreferences::THEME_REMASTERED];
        if (!in_array($theme, $allowed, true)) {
            $response = ['status' => 'error', 'message' => 'Invalid theme value.'];
        } else {
            $prefs = \SahdevCloud\Lib\AdminPreferences::load((int) $adminId);
            $prefs['ui_theme'] = $theme;
            \SahdevCloud\Lib\AdminPreferences::save((int) $adminId, $prefs);
            $response = ['status' => 'success', 'theme' => $theme];
        }
    } elseif ($action === 'snooze_cloud_banner') {
        // Header banner "Remind me later": hides a low-balance or check warning (or, kind=update, the update prompt) for this admin only; red banners ignore it.
        try {
            $until = \SahdevCloud\Lib\Cloud\CloudBanner::snooze((int) $adminId, (int) ($_POST['hours'] ?? 0), null, (string) ($_POST['kind'] ?? ''));
        } catch (\Throwable $e) {
            $until = -1;
        }
        $response = $until > 0
            ? ['status' => 'success', 'until' => $until]
            : ['status' => 'error', 'message' => $until < 0 ? 'The reminder could not be saved. Try again.' : 'Choose 4 hours, 1 day or 3 days.'];
    } elseif ($action === 'refresh_cloud_balance') {
        // Balance banner "Check now", also sent when the admin comes back from Add funds: one heartbeat, then the banner as it stands now.
        try {
            $r = \SahdevCloud\Lib\Cloud\CloudBanner::checkNow();
        } catch (\Throwable $e) {
            $r = ['ok' => false, 'message' => 'Sahdev Cloud could not be asked. Try again in a minute.', 'html' => ''];
        }
        $response = $r['ok'] ? ['status' => 'success', 'html' => $r['html']] : ['status' => 'error', 'message' => $r['message']];
    } elseif ($action === 'set_theme_mode') {
        // Switch color scheme: white, dark, black (Charcoal Black #222222 & #000000)
        $mode = strtolower(trim((string) ($_POST['theme_mode'] ?? $_POST['mode'] ?? 'black')));
        $allowed = [
            \SahdevCloud\Lib\AdminPreferences::THEME_MODE_WHITE,
            \SahdevCloud\Lib\AdminPreferences::THEME_MODE_DARK,
            \SahdevCloud\Lib\AdminPreferences::THEME_MODE_BLACK
        ];
        if (!in_array($mode, $allowed, true)) {
            $response = ['status' => 'error', 'message' => 'Invalid theme mode. Allowed: white, dark, black'];
        } elseif (!empty($_POST['save_global']) && !\SahdevCloud\Lib\PermissionService::hasPermission((int) $adminId, \SahdevCloud\Lib\PermissionService::PERM_SETTINGS_MANAGE)) {
            $response = ['status' => 'error', 'message' => 'You do not have permission to change workspace settings.'];
        } else {
            if (!empty($_POST['save_global'])) {
                // DDL must run before the transaction (MySQL may implicitly commit it).
                \SahdevCloud\Lib\SchemaManager::ensureSettingsColumns();
            }
            Capsule::connection()->transaction(function () use ($adminId, $mode) {
                $prefs = \SahdevCloud\Lib\AdminPreferences::load((int) $adminId);
                $prefs['theme_mode'] = $mode;
                \SahdevCloud\Lib\AdminPreferences::save((int) $adminId, $prefs);
                if (!empty($_POST['save_global'])) {
                    $settings = Capsule::table('tblsahdevcli_settings')->first();
                    Capsule::table('tblsahdevcli_settings')->updateOrInsert(['id' => $settings ? $settings->id : 1], ['ui_theme_mode' => $mode]);
                }
            });
            $response = ['status' => 'success', 'theme_mode' => $mode];
        }
    } elseif ($action === 'get_header_server_widget') {
        require_once __DIR__ . '/lib/ServerTelemetryService.php';

        $pollNow = !empty($_REQUEST['poll_now']) && $_REQUEST['poll_now'] == '1';
        try {
            // If pollNow is true, force poll all servers immediately.
            // Otherwise, pollActiveServers(false) automatically checks and polls any stale/unpolled servers respecting the cache TTL!
            \SahdevCloud\Lib\ServerTelemetryService::pollActiveServers($pollNow);
        } catch (\Throwable $e) {}

        // Determine context server (from service_id or ticket_id)
        $contextServiceId = (int) ($_REQUEST['service_id'] ?? 0);
        $contextTicketId = (int) ($_REQUEST['ticket_id'] ?? 0);
        $contextServerId = 0;
        $contextAccountUsername = '';
        $contextAccountData = null;

        if ($contextServiceId > 0) {
            $hRow = \WHMCS\Database\Capsule::table('tblhosting')->where('id', $contextServiceId)->first();
            if ($hRow) {
                $contextServerId = (int) ($hRow->server ?? 0);
                $contextAccountUsername = (string) ($hRow->username ?? '');
            }
        } elseif ($contextTicketId > 0) {
            $ticketRow = \WHMCS\Database\Capsule::table('tbltickets')->where('id', $contextTicketId)->first();
            if ($ticketRow && !empty($ticketRow->userid)) {
                $hRow = \WHMCS\Database\Capsule::table('tblhosting')
                    ->where('userid', (int) $ticketRow->userid)
                    ->whereIn('domainstatus', ['Active', 'Suspended'])
                    ->orderBy('id', 'desc')
                    ->first();
                if ($hRow) {
                    $contextServerId = (int) ($hRow->server ?? 0);
                    $contextAccountUsername = (string) ($hRow->username ?? '');
                }
            }
        }

        // Fetch active incidents
        $activeIncidents = \WHMCS\Database\Capsule::table('tblsahdevcli_incidents')
            ->whereIn('status', ['Active', 'Investigating', 'Monitoring'])
            ->orderBy('id', 'desc')
            ->get()
            ->map(function ($inc) {
                return [
                    'id' => (int) $inc->id,
                    'incident_num' => (string) $inc->incident_num,
                    'title' => (string) $inc->title,
                    'severity' => (string) $inc->severity,
                    'status' => (string) $inc->status,
                    'server_id' => (int) ($inc->server_id ?? 0),
                    'server_name' => (string) ($inc->server_name ?? ''),
                    'root_cause' => (string) ($inc->root_cause_summary ?? ''),
                    'detected_at' => (string) $inc->detected_at,
                ];
            })
            ->toArray();

        // Ensure schema is fully migrated before querying
        require_once __DIR__ . '/lib/ServerTelemetryService.php';
        \SahdevCloud\Lib\ServerTelemetryService::ensureSchema();

        if (!empty($_GET['poll_now'])) {
            try {
                \SahdevCloud\Lib\ServerTelemetryService::pollActiveServers(true);
            } catch (\Throwable $e) {}
        }

        // Fetch all servers with fallback protection
        try {
            $serversDb = \WHMCS\Database\Capsule::table('tblservers as s')
                ->leftJoin('tblsahdevcli_server_telemetry as st', 's.id', '=', 'st.server_id')
                ->where('s.disabled', 0)
                ->select(
                    's.id as server_id',
                    's.name as server_name',
                    's.hostname',
                    's.ipaddress',
                    's.type as server_type',
                    's.username',
                    \WHMCS\Database\Capsule::raw('COALESCE(st.server_role, "auto") as server_role'),
                    \WHMCS\Database\Capsule::raw('COALESCE(st.is_monitored, 1) as is_monitored'),
                    'st.server_load',
                    'st.is_reachable',
                    'st.reachability_error',
                    'st.accounts_data_json',
                    'st.server_stats_json',
                    'st.last_polled_at'
                )
                ->orderBy('s.name', 'asc')
                ->get();
        } catch (\Throwable $dbEx) {
            \SahdevCloud\Lib\ServerTelemetryService::ensureSchema();
            $serversDb = \WHMCS\Database\Capsule::table('tblservers as s')
                ->leftJoin('tblsahdevcli_server_telemetry as st', 's.id', '=', 'st.server_id')
                ->where('s.disabled', 0)
                ->select(
                    's.id as server_id',
                    's.name as server_name',
                    's.hostname',
                    's.ipaddress',
                    's.type as server_type',
                    's.username',
                    'st.server_load',
                    'st.is_reachable',
                    'st.reachability_error',
                    'st.accounts_data_json',
                    'st.server_stats_json',
                    'st.last_polled_at'
                )
                ->orderBy('s.name', 'asc')
                ->get();
        }

        $serverList = [];
        $totalOutagesCount = 0;
        $totalWarningsCount = 0;
        $reachableCount = 0;
        $monitoredCount = 0;
        $unwatchedCount = 0;
        $canAccessServer = \SahdevCloud\Lib\PermissionService::hasPermission((int) $adminId, \SahdevCloud\Lib\PermissionService::PERM_SERVER_ACCESS);

        foreach ($serversDb as $srv) {
            $sId = (int) $srv->server_id;
            $isMon = !isset($srv->is_monitored) || (int) $srv->is_monitored === 1;
            $isReachable = !empty($srv->is_reachable);
            // Only watched servers count: an unwatched one has no fresh poll (it read "11/5 online").
            if ($isMon) $monitoredCount++;
            if ($isMon && $isReachable) $reachableCount++;

            $statsPayload = !empty($srv->server_stats_json) ? json_decode($srv->server_stats_json, true) : [];
            // The server answers, but Sahdev could read nothing on it: the badge must not say "All clear".
            if ($isMon && $isReachable && !empty($statsPayload['unwatched'])) $unwatchedCount++;
            $serviceOutages = $statsPayload['flagged_service_outages'] ?? [];
            $systemWarnings = $statsPayload['flagged_system_warnings'] ?? [];
            $accountNotices = $statsPayload['flagged_account_notices'] ?? [];

            // Backward compatibility for old payloads
            if (empty($serviceOutages) && empty($systemWarnings) && !empty($statsPayload['flagged_items'])) {
                foreach ($statsPayload['flagged_items'] as $fi) {
                    if (strpos($fi, 'Account') !== false) {
                        $accountNotices[] = $fi;
                    } elseif (strpos($fi, 'DOWN') !== false || strpos($fi, 'unreachable') !== false || strpos($fi, 'Critical') !== false) {
                        $serviceOutages[] = $fi;
                    } else {
                        $systemWarnings[] = $fi;
                    }
                }
            }

            if (!$isMon) {
                // Listed for SSO, never counted.
            } elseif (!$isReachable) {
                $totalOutagesCount++;
            } else {
                $totalOutagesCount += count($serviceOutages);
                $totalWarningsCount += count($systemWarnings);
            }

            // Role detection
            $curRole = (string) ($srv->server_role ?? 'auto');
            if ($curRole === 'auto' || empty($curRole)) {
                $curRole = \SahdevCloud\Lib\ServerTelemetryService::detectServerRole($srv);
            }

            // Check if context account is on this server
            $accountInfo = null;
            if ($sId === $contextServerId && $contextAccountUsername !== '') {
                $accounts = !empty($srv->accounts_data_json) ? json_decode($srv->accounts_data_json, true) : [];
                if (is_array($accounts)) {
                    foreach ($accounts as $acct) {
                        if (strtolower($acct['user'] ?? '') === strtolower($contextAccountUsername)) {
                            $accountInfo = $acct;
                            break;
                        }
                    }
                }
            }

            $serverItem = [
                'server_id' => $sId,
                'server_name' => (string) ($srv->server_name ?: 'Server #' . $sId),
                'server_host' => (string) ($srv->hostname ?: $srv->ipaddress),
                'server_type' => (string) ($srv->server_type ?: 'cpanel'),
                'server_role' => $curRole,
                'is_monitored' => $isMon,
                'is_reachable' => $isReachable,
                'reachability_error' => (string) ($srv->reachability_error ?? ''),
                // Why Sahdev could read nothing on a server that answers (the Servers tab shows the same words).
                'unwatched' => $isMon && $isReachable ? (string) ($statsPayload['unwatched'] ?? '') : '',
                'server_load' => (string) ($srv->server_load ?? 'N/A'),
                'last_polled_at' => !empty($srv->last_polled_at) ? substr((string) $srv->last_polled_at, 0, 16) : 'Never',
                'service_outages' => $serviceOutages,
                'system_warnings' => $systemWarnings,
                'account_notices_count' => count($accountNotices),
                'access_url' => $canAccessServer ? \SahdevCloud\Lib\ServerTelemetryService::getServerAccessUrl($sId) : '',
                'is_context_pinned' => ($sId === $contextServerId),
                'context_account' => $accountInfo,
            ];

            if ($sId === $contextServerId) {
                // Pin context server to the very top
                array_unshift($serverList, $serverItem);
            } else {
                $serverList[] = $serverItem;
            }
        }

        $overallStatus = 'healthy';
        if ($totalOutagesCount > 0 || count($activeIncidents) > 0 || $reachableCount < $monitoredCount) {
            $overallStatus = 'critical';
        } elseif ($totalWarningsCount > 0 || $unwatchedCount > 0) {
            $overallStatus = 'warning';
        }

        $response = [
            'status' => 'success',
            'summary' => [
                'total_servers' => count($serversDb),
                'monitored_servers' => $monitoredCount,
                'reachable_servers' => $reachableCount,
                'unwatched_servers' => $unwatchedCount,
                'total_outages' => $totalOutagesCount,
                'total_warnings' => $totalWarningsCount,
                'active_incidents_count' => count($activeIncidents),
                // Ticket surges waiting for staff to confirm or dismiss (Incident Center)
                'possible_incidents_count' => (int) \WHMCS\Database\Capsule::table('tblsahdevcli_incidents')->where('status', 'Possible')->count(),
                'overall_status' => $overallStatus,
            ],
            'context_server_id' => $contextServerId,
            'servers' => $serverList,
            'active_incidents' => $activeIncidents,
        ];
        // 6.7.0: what needs this admin, open incidents with their lead, warnings, and new alerts for browser notifications.
        try {
            require_once __DIR__ . '/lib/IncidentFeed.php';
            $response['incident_feed'] = \SahdevCloud\Lib\IncidentFeed::summary((int) $adminId);
        } catch (\Throwable $e) {
        }
    } elseif ($action === 'incident_poll_server') {
        // "Poll servers now" on the Incident Center (ui/incident-poll.js): one server per request, so the page
        // stays usable and no request runs as long as a poll of every server.
        require_once __DIR__ . '/lib/ServerTelemetryService.php';
        \SahdevCloud\Lib\ServerTelemetryService::ensureSchema();
        $pollId = (int) ($_POST['server_id'] ?? 0);
        $pollSrv = \WHMCS\Database\Capsule::table('tblservers')->where('id', $pollId)->where('disabled', 0)->first();
        $pollRow = \WHMCS\Database\Capsule::table('tblsahdevcli_server_telemetry')->where('server_id', $pollId)->first();
        if (!$pollSrv || ($pollRow && isset($pollRow->is_monitored) && (int) $pollRow->is_monitored === 0)) {
            $response = ['status' => 'error', 'message' => 'This server is not watched.'];
        } else {
            try {
                \SahdevCloud\Lib\ServerTelemetryService::pollSingleServer($pollSrv);
                $response = ['status' => 'success'];
            } catch (\Throwable $e) {
                // The button only counts failures, so the reason is kept here.
                \SahdevCloud\Lib\ModuleLogger::warning('incident_poll_server', 'Server ' . $pollId . ': ' . $e->getMessage());
                $response = ['status' => 'error', 'message' => 'The check failed: ' . $e->getMessage()];
            }
        }
    } elseif ($action === 'incident_feed_op') {
        // The header popover: "I'm on it" and marking alerts as seen once the browser has shown them.
        require_once __DIR__ . '/lib/IncidentFeed.php';
        $op = (string) ($_POST['op'] ?? '');
        if ($op === 'seen') {
            $seenIds = array_values(array_filter(array_map('intval', explode(',', (string) ($_POST['ids'] ?? '')))));
            if ($seenIds) {
                // markSeen() with no ids marks every alert, so only call it with the ones the browser showed.
                \SahdevCloud\Lib\IncidentTeam::markSeen((int) $adminId, $seenIds);
            }
            $res = ['ok' => true, 'message' => 'Seen.'];
        } elseif ($op === 'join') {
            $res = \SahdevCloud\Lib\IncidentFeed::act((int) $adminId, (int) ($_POST['incident_id'] ?? 0), 'join', []);
        } else {
            $res = ['ok' => false, 'message' => 'Unknown incident action.'];
        }
        $response = ['status' => $res['ok'] ? 'success' : 'error', 'message' => $res['message']];
    } elseif ($action === 'incident_ticket_op') {
        // The incident card in the ticket view: I'm on it, link this ticket, not related.
        require_once __DIR__ . '/lib/IncidentTeam.php';
        require_once __DIR__ . '/lib/IncidentTickets.php';
        $incId = (int) ($_POST['incident_id'] ?? 0);
        $op = (string) ($_POST['op'] ?? '');
        $actor = (string) (\WHMCS\Database\Capsule::table('tbladmins')->where('id', $adminId)->value('username') ?: 'admin #' . $adminId);
        if ($op === 'join') {
            $res = \SahdevCloud\Lib\IncidentTeam::join($incId, (int) $adminId);
        } elseif ($op === 'link' || $op === 'unlink') {
            $res = \SahdevCloud\Lib\IncidentTickets::staffAction($incId, $op, (string) $ticketId, $actor);
        } else {
            $res = ['ok' => false, 'message' => 'Unknown incident action.'];
        }
        $response = ['status' => $res['ok'] ? 'success' : 'error', 'message' => $res['message']];
    } elseif ($action === 'copilot_send_message') {
        $sessionUuid = trim((string) ($_POST['session_uuid'] ?? ''));
        $userMessageText = trim((string) ($_POST['message'] ?? ''));
        $pageContextRaw = $_POST['page_context'] ?? [];
        $pageContext = is_array($pageContextRaw) ? $pageContextRaw : (json_decode((string) $pageContextRaw, true) ?: []);

        // 6.10.80: screenshots, a JSON list of data: URLs. Only from the POST body (this action is POST + CSRF).
        $images = \SahdevCloud\Lib\CopilotImages::posted($_POST['images'] ?? null);
        if ($images === null) {
            header('HTTP/1.1 400 Bad Request');
            echo json_encode(['status' => 'error', 'message' => 'Only pictures can be added (PNG, JPEG, WebP or GIF).']);
            exit;
        }
        if ($userMessageText === '' && $images) {
            $userMessageText = 'Screenshot attached.';
        }

        if (empty($userMessageText)) {
            header('HTTP/1.1 400 Bad Request');
            echo json_encode(['status' => 'error', 'message' => 'Message cannot be empty.']);
            exit;
        }

        $result = \SahdevCloud\Lib\ChatService::handleAdminMessage((int) $adminId, $sessionUuid, $userMessageText, $pageContext, $images);
        $response = array_merge(['status' => ($result['success'] ?? false) ? 'success' : 'error'], $result);
    } elseif ($action === 'copilot_image') {
        // Sends the picture and ends the request when it is a screenshot of this staff member's own thread.
        \SahdevCloud\Lib\CopilotImages::serve((int) $adminId, trim((string) ($_GET['session_uuid'] ?? '')), trim((string) ($_GET['i'] ?? '')));
        header('HTTP/1.1 404 Not Found');
        $response = ['status' => 'error', 'message' => 'That picture is not here.'];
    } elseif ($action === 'copilot_stream') {
        // Real-time SSE streaming
        header('Content-Type: text/event-stream; charset=utf-8');
        header('Cache-Control: no-cache, no-transform');
        header('X-Accel-Buffering: no');
        header('Connection: keep-alive');

        while (ob_get_level()) {
            ob_end_clean();
        }

        $sessionUuid = trim((string) ($_REQUEST['session_uuid'] ?? ''));
        $userMessageText = trim((string) ($_REQUEST['message'] ?? ''));
        $pageContextRaw = $_REQUEST['page_context'] ?? [];
        $pageContext = is_array($pageContextRaw) ? $pageContextRaw : (json_decode((string) $pageContextRaw, true) ?: []);

        if (empty($userMessageText)) {
            echo "data: " . json_encode(['error' => 'Message cannot be empty.', 'done' => true]) . "\n\n";
            exit;
        }

        \SahdevCloud\Lib\ChatService::streamAdminMessage((int) $adminId, $sessionUuid, $userMessageText, $pageContext, function ($chunk, $meta = []) {
            $payload = json_encode(['chunk' => $chunk, 'meta' => $meta]);
            echo "data: {$payload}\n\n";
            if (ob_get_level()) {
                ob_flush();
            }
            flush();
        });

        echo "data: [DONE]\n\n";
        if (ob_get_level()) {
            ob_flush();
        }
        flush();
        exit;
    } elseif ($action === 'copilot_execute_op') {
        $actionKey = trim((string) ($_POST['action_key'] ?? ''));
        $paramsRaw = $_POST['params'] ?? [];
        $params = is_array($paramsRaw) ? $paramsRaw : (json_decode((string) $paramsRaw, true) ?: []);
        $sessionId = (int) ($_POST['session_id'] ?? 0);
        $adminPassword = isset($_POST['admin_password']) ? (string) $_POST['admin_password'] : null;

        if (empty($actionKey)) {
            header('HTTP/1.1 400 Bad Request');
            echo json_encode(['status' => 'error', 'message' => 'Missing action_key.']);
            exit;
        }

        $res = \SahdevCloud\Lib\SafeOpsService::executeConfirmedOperation($actionKey, $params, (int) $adminId, $sessionId, $adminPassword, (string) ($_POST['proposal_id'] ?? ''));
        $response = array_merge(['status' => ($res['success'] ?? false) ? 'success' : 'error'], $res);
    } elseif ($action === 'copilot_rollback_op') {
        $journalId = (int) ($_POST['journal_id'] ?? 0);
        if ($journalId <= 0) {
            header('HTTP/1.1 400 Bad Request');
            echo json_encode(['status' => 'error', 'message' => 'Missing journal_id.']);
            exit;
        }

        $res = \SahdevCloud\Lib\SafeOpsService::rollbackOperation($journalId, (int) $adminId);
        $response = array_merge(['status' => ($res['success'] ?? false) ? 'success' : 'error'], $res);
    } elseif ($action === 'chat_takeover') {
        $sessionUuid = trim((string) ($_POST['session_uuid'] ?? ''));
        if (empty($sessionUuid)) {
            header('HTTP/1.1 400 Bad Request');
            echo json_encode(['status' => 'error', 'message' => 'Missing session_uuid.']);
            exit;
        }

        $res = \SahdevCloud\Lib\ChatService::takeoverSession($sessionUuid, (int) $adminId, isset($_POST['join_as']) ? (string) $_POST['join_as'] : null);
        $response = array_merge(['status' => ($res['success'] ?? false) ? 'success' : 'error'], $res);
    } elseif ($action === 'fetch_openrouter_models') {
        // The model list comes from Sahdev Cloud.
        $cloud = \SahdevCloud\Lib\Cloud\CloudProvider::current();
        if (!$cloud) {
            $response = ['status' => 'error', 'message' => \SahdevCloud\Lib\Cloud\CloudProvider::NOT_CONNECTED];
        } else {
            $models = $cloud->models();
            $response = [
                'status' => 'success',
                'models' => $models,
                'count'  => count($models),
            ];
        }
    } elseif ($action === 'get_metrics_data') {
        $forceRecalculate = !empty($_REQUEST['force_recalculate']) && ($_REQUEST['force_recalculate'] === 'true' || $_REQUEST['force_recalculate'] === '1');
        $metrics = \SahdevCloud\Lib\MetricsIntelligenceService::getMetricsSnapshot($forceRecalculate);
        $response = [
            'status'  => 'success',
            'metrics' => $metrics,
        ];
    } elseif ($action === 'admin_heartbeat') {
        $activeSessionId = (int)($_REQUEST['active_session_id'] ?? 0);
        $res = \SahdevCloud\Lib\ChatService::adminHeartbeat((int)$adminId, $activeSessionId > 0 ? $activeSessionId : null);
        $settings = Capsule::table('tblsahdevcli_settings')->first();
        $res['sound_enabled'] = !isset($settings->client_chat_sound_admin_alert) || !empty($settings->client_chat_sound_admin_alert); // NULL = on, as everywhere
        $res['sound_type'] = $settings->client_chat_sound_type ?? 'chime';
        $res['alert_duration'] = max(3, min(120, (int)($settings->client_chat_alert_duration ?? 15)));
        $response = $res;
    } elseif ($action === 'admin_ack_new_visitor') {
        $sessionId = (int)($_REQUEST['session_id'] ?? 0);
        $sessionUuid = trim((string)($_REQUEST['session_uuid'] ?? ''));
        if ($sessionId > 0) {
            Capsule::table('tblsahdevcli_chat_sessions')->where('id', $sessionId)->update(['new_visitor_alerted' => 1]);
        } elseif (!empty($sessionUuid)) {
            Capsule::table('tblsahdevcli_chat_sessions')->where('session_uuid', $sessionUuid)->update(['new_visitor_alerted' => 1]);
        } else {
            Capsule::table('tblsahdevcli_chat_sessions')
                ->where('session_type', 'client_livechat')
                ->where('new_visitor_alerted', 0)
                ->update(['new_visitor_alerted' => 1]);
        }
        $response = ['status' => 'success', 'acknowledged' => true];
    } elseif ($action === 'admin_live_console_poll') {
        $response = \SahdevCloud\Lib\ChatService::consolePoll(
            (int)$adminId,
            (string)($_REQUEST['filter'] ?? 'all'),
            trim((string)($_REQUEST['search'] ?? '')),
            trim((string)($_REQUEST['selected_uuid'] ?? '')),
            (int)($_REQUEST['after_msg_id'] ?? 0),
            preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', (string)($_REQUEST['changed_since'] ?? '')) ? (string)$_REQUEST['changed_since'] : '',
            !isset($_REQUEST['with_list']) || !empty($_REQUEST['with_list'])
        );
    } elseif ($action === 'admin_claim_summon') {
        $sessionUuid = trim((string)($_POST['session_uuid'] ?? ''));
        $timeoutMins = (int)($_POST['timeout_mins'] ?? 0);
        $res = \SahdevCloud\Lib\ChatService::claimTakeover($sessionUuid, (int)$adminId, $timeoutMins);
        $response = array_merge(['status' => ($res['success'] ?? false) ? 'success' : 'error'], $res);
    } elseif ($action === 'admin_dismiss_summon' || $action === 'admin_live_console_dismiss_summon') {
        $sessionUuid = trim((string)($_POST['session_uuid'] ?? ''));
        $res = \SahdevCloud\Lib\ChatService::dismissSummon($sessionUuid, (int)$adminId);
        $response = array_merge(['status' => ($res['success'] ?? false) ? 'success' : 'error'], $res);
    } elseif ($action === 'admin_live_console_send') {
        $sessionUuid = trim((string)($_POST['session_uuid'] ?? ''));
        $messageText = trim((string)($_POST['message'] ?? ''));
        // join_as: "Join as" pick (own name or an alias) when this reply also joins the chat (6.10.10)
        // 6.10.88: pictures for the visitor (a JSON list of data: URLs). A message may be pictures only.
        $images = \SahdevCloud\Lib\CopilotImages::posted($_POST['images'] ?? null);
        if ($images === null) {
            $res = ['success' => false, 'error' => 'Only pictures can be added (PNG, JPEG, WebP or GIF).'];
        } else {
            if ($messageText === '' && $images) $messageText = \SahdevCloud\Lib\ChatImages::ONLY_PICTURES;
            $res = \SahdevCloud\Lib\ChatService::recordStaffMessage($sessionUuid, (int)$adminId, $messageText, null, isset($_POST['join_as']) ? (string) $_POST['join_as'] : null, null, $images);
        }
        $response = array_merge(['status' => ($res['success'] ?? false) ? 'success' : 'error'], $res);
    } elseif ($action === 'admin_live_console_image') {
        // Sends the picture and ends the request when a message of that live chat holds it.
        \SahdevCloud\Lib\ChatImages::serveStaff(trim((string) ($_GET['session_uuid'] ?? '')), trim((string) ($_GET['i'] ?? '')));
        header('HTTP/1.1 404 Not Found');
        $response = ['status' => 'error', 'message' => 'That picture is not here.'];
    } elseif ($action === 'admin_live_console_edit_msg') {
        $messageId = (int)($_POST['message_id'] ?? ($_REQUEST['message_id'] ?? 0));
        $newText = trim((string)($_POST['message'] ?? ($_REQUEST['message'] ?? '')));
        $notifyClient = !empty($_POST['notify_client']) || !empty($_REQUEST['notify_client']);
        $res = \SahdevCloud\Lib\ChatService::editStaffMessage($messageId, (int)$adminId, $newText, (bool)$notifyClient);
        $response = array_merge(['status' => ($res['success'] ?? false) ? 'success' : 'error'], $res);
    } elseif ($action === 'admin_live_console_delete_msg') {
        $messageId = (int)($_POST['message_id'] ?? ($_REQUEST['message_id'] ?? 0));
        $notifyClient = !empty($_POST['notify_client']) || !empty($_REQUEST['notify_client']);
        $res = \SahdevCloud\Lib\ChatService::deleteStaffMessage($messageId, (int)$adminId, (bool)$notifyClient);
        $response = array_merge(['status' => ($res['success'] ?? false) ? 'success' : 'error'], $res);
    } elseif ($action === 'admin_live_console_canned_responses') {
        $response = \SahdevCloud\Lib\MobileApiService::getCannedResponses();
    } elseif ($action === 'admin_live_console_canned_create') {
        $title = trim((string)($_POST['title'] ?? ''));
        $shortcut = trim((string)($_POST['shortcut'] ?? ''));
        $content = trim((string)($_POST['content'] ?? ''));
        $category = trim((string)($_POST['category'] ?? 'General'));
        $response = \SahdevCloud\Lib\MobileApiService::createCannedResponse((int)$adminId, $title, $shortcut, $content, $category);
    } elseif ($action === 'admin_live_console_canned_update') {
        $id = (int)($_POST['id'] ?? 0);
        $title = trim((string)($_POST['title'] ?? ''));
        $shortcut = trim((string)($_POST['shortcut'] ?? ''));
        $content = trim((string)($_POST['content'] ?? ''));
        $category = trim((string)($_POST['category'] ?? 'General'));
        $response = \SahdevCloud\Lib\MobileApiService::updateCannedResponse($id, $title, $shortcut, $content, $category);
    } elseif ($action === 'admin_live_console_canned_delete') {
        $id = (int)($_POST['id'] ?? 0);
        $response = \SahdevCloud\Lib\MobileApiService::deleteCannedResponse($id);
    } elseif ($action === 'admin_live_console_takeover') {
        $sessionUuid = trim((string)($_POST['session_uuid'] ?? ''));
        $timeoutMins = (int)($_POST['timeout_mins'] ?? 0);
        $res = \SahdevCloud\Lib\ChatService::claimTakeover($sessionUuid, (int)$adminId, $timeoutMins, null, isset($_POST['join_as']) ? (string) $_POST['join_as'] : null);
        $response = array_merge(['status' => ($res['success'] ?? false) ? 'success' : 'error'], $res);
    } elseif ($action === 'admin_live_console_ban') {
        // 6.10.14: hours 0 bans for good, 1+ suspends; lift=1 lifts the ban.
        $sessionUuid = trim((string)($_POST['session_uuid'] ?? ''));
        $res = \SahdevCloud\Lib\ChatService::banVisitor($sessionUuid, (int)$adminId, !empty($_POST['lift']) ? null : (int)($_POST['hours'] ?? 0));
        $response = array_merge(['status' => ($res['success'] ?? false) ? 'success' : 'error'], $res);
    } elseif ($action === 'admin_live_console_release') {
        $sessionUuid = trim((string)($_POST['session_uuid'] ?? ''));
        $res = \SahdevCloud\Lib\ChatService::releaseTakeover($sessionUuid, (int)$adminId);
        $response = array_merge(['status' => ($res['success'] ?? false) ? 'success' : 'error'], $res);
    } elseif ($action === 'admin_live_console_suggest_reply') {
        $sessionId = (int)($_REQUEST['session_id'] ?? 0);
        $res = \SahdevCloud\Lib\ChatService::suggestCoPilotReply($sessionId, (int)$adminId);
        $response = array_merge(['status' => ($res['success'] ?? false) ? 'success' : 'error'], $res);
    } elseif ($action === 'admin_live_console_convert_ticket') {
        $sessionUuid = trim((string)($_POST['session_uuid'] ?? ''));
        $res = \SahdevCloud\Lib\ChatService::convertChatToTicket($sessionUuid, (int)$adminId, $_POST);
        $response = array_merge(['status' => ($res['success'] ?? false) ? 'success' : 'error'], $res);
    } elseif ($action === 'admin_live_console_link_email') {
        $res = \SahdevCloud\Lib\ChatService::linkVisitorEmail(trim((string)($_POST['session_uuid'] ?? '')), trim((string)($_POST['email'] ?? '')));
        $response = array_merge(['status' => ($res['success'] ?? false) ? 'success' : 'error'], $res);
    } elseif ($action === 'admin_live_console_account_info') {
        $sessionId = (int)($_REQUEST['session_id'] ?? 0);
        $clientId = !empty($_REQUEST['client_id']) ? (int)$_REQUEST['client_id'] : null;
        $visitorToken = !empty($_REQUEST['visitor_token']) ? (string)$_REQUEST['visitor_token'] : null;
        $data = \SahdevCloud\Lib\ChatService::getVisitorAccountDetails($clientId, $visitorToken, $sessionId);
        $response = array_merge(['status' => 'success'], $data);
    } elseif ($action === 'admin_test_firebase_push') {
        require_once __DIR__ . '/lib/FirebasePushService.php';
        $testToken = trim((string)($_REQUEST['fcm_token'] ?? ''));
        if (empty($testToken)) {
            $recent = \WHMCS\Database\Capsule::table('tblsahdevcli_mobile_fcm_tokens')
                ->where('is_active', 1)
                ->orderBy('updated_at', 'desc')
                ->first();
            if ($recent) {
                $testToken = $recent->fcm_token;
            }
        }

        if (empty($testToken)) {
            $pairedCount = 0;
            try {
                $pairedCount = (int) \WHMCS\Database\Capsule::table('tblsahdevcli_mobile_tokens')
                    ->where('token', 'not like', 'temp_%')
                    ->where('is_revoked', 0)
                    ->count();
            } catch (\Throwable $e) {}

            // Verify Google OAuth 2.0 credentials directly with Google (v6: or the Sahdev Cloud relay)
            if (\SahdevCloud\Lib\FirebasePushService::verifyCredentials()) {
                if ($pairedCount > 0) {
                    $msg = "Firebase credentials verified successfully! Google OAuth2 connected. ($pairedCount staff phone(s) are paired with WHMCS, but have not registered an FCM push token yet. Please install the updated app build with Firebase support and open it once to activate push notifications).";
                } else {
                    $msg = 'Firebase credentials verified successfully! Google OAuth2 connected. (No staff phones are paired yet - install the app and scan the QR code to receive notifications on your phone).';
                }
                $response = [
                    'status'         => 'success',
                    'message'        => $msg,
                    'oauth_verified' => true,
                    'paired_count'   => $pairedCount,
                ];
            } else {
                $response = [
                    'status'  => 'error',
                    'message' => 'Could not authenticate with Google Firebase. Please ensure your Service Account JSON has valid credentials and Google Cloud FCM API is enabled.',
                ];
            }
        } else {
            $res = \SahdevCloud\Lib\FirebasePushService::sendToDevice(
                $testToken,
                '🔥 Sahdev Push Test',
                'Firebase Cloud Messaging HTTP v1 connection is active and working!',
                ['event_type' => 'test_push', 'timestamp' => (string)time()],
                'sahdev_system_channel',
                'high'
            );
            $response = [
                'status'  => $res['success'] ? 'success' : 'error',
                'message' => $res['success'] ? 'Test push notification dispatched successfully via FCM to registered staff phone!' : ($res['error'] ?? 'Push failed'),
                'details' => $res
            ];
        }
    } else {
        // Default analyze_ticket (server-side generation). A refine round revises the reply only when it can.
        $response = $refineRound ? $controller->refineReply($refineDraft, $refineTurns, $tone ?: null, $refineBase, $refineFull) : null;
        $response = $response ?: $controller->getAnalysis($tone, $instruction, $forceRegenerate, $forceFallback, $intent, $useSummary, $includeHistory, $technicalContext, $overrideProviderId, $includeTools, $includeAdminNotes);
    }

    if (\SahdevCloud\Modules\ToolsExecution\ToolsExecutionService::$methodLine !== '' && is_array($response)) {
        $response['diagnostic_line'] = \SahdevCloud\Modules\ToolsExecution\ToolsExecutionService::$methodLine;
    }

    if ($cloudSettingsSync) {
        try {
            $cloudSettingsSync->pushChanges($cloudSettingsBefore, ['settings']);
        } catch (\Throwable $e) {
            // Saved locally; the next settings save or the Sahdev Cloud page syncs it.
        }
    }

    // Clean any prior output to prevent malformed JSON
    while (ob_get_level() > 0) {
        @ob_end_clean();
    }
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($response);

} catch (\Throwable $e) {
    while (ob_get_level() > 0) {
        @ob_end_clean();
    }
    header('Content-Type: application/json; charset=utf-8');
    header('HTTP/1.1 500 Internal Server Error');
    echo json_encode([
        'status' => 'error',
        'message' => 'Sahdev AI Error: ' . $e->getMessage() . ' in ' . basename($e->getFile()) . ':' . $e->getLine()
    ]);
}

exit;
