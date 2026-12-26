<?php

namespace SahdevCloud\Lib;

use WHMCS\Database\Capsule;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

/**
 * MobileAccess
 *
 * Who may call each staff-app action that MobileApiService serves. The mobile block of ajax.php
 * exits before $actionPermissionMap, so it asks denial() before it dispatches.
 *
 * WHMCS data needs the paired admin's own WHMCS role permissions (names as GetAdminDetails returns
 * them, read as that admin; unreadable means denied). Sahdev features need the same Sahdev
 * permission as their admin-area page. Ticket actions also keep to the admin's support departments,
 * like the ticket list. A denial is HTTP 200 JSON like the other mobile errors, because installed
 * apps treat 401/403 as a dead token and sign the user out.
 */
class MobileAccess
{
    /** action => [WHMCS permissions (all required), Sahdev permission or null, POST only] */
    private const RULES = [
        // Pairing, device and session upkeep: the caller's own token, nothing more.
        'mobile_login'                   => [[], null, false],
        'mobile_qr_verify'               => [[], null, false],
        'mobile_apk_download'            => [[], null, false],
        'mobile_qr_generate'             => [[], null, false],
        'mobile_qr_status'               => [[], null, false],
        'mobile_heartbeat'               => [[], null, false],
        'mobile_presence'                => [[], null, false],
        // Widget counts: each part checks its own screen's permission (MobileWidgetSummary).
        'mobile_widget_summary'          => [[], null, false],
        'mobile_notify_prefs'            => [[], null, false],
        'mobile_register_fcm'            => [[], null, false],
        'mobile_unregister_fcm'          => [[], null, false],
        'mobile_logout'                  => [[], null, false],
        // The caller's own weekly card; StaffStats only ever reads the token's admin.
        'mobile_my_stats'                => [[], null, false],
        // Copilot: the same Sahdev permissions as copilot_send_message, copilot_execute_op and copilot_rollback_op.
        'mobile_copilot_sessions'        => [[], PermissionService::PERM_COPILOT_USE, false],
        'mobile_copilot_history'         => [[], PermissionService::PERM_COPILOT_USE, false],
        'mobile_copilot_send'            => [[], PermissionService::PERM_COPILOT_USE, true],
        'mobile_copilot_image'           => [[], PermissionService::PERM_COPILOT_USE, false], // 6.10.91: reads one own screenshot
        'mobile_copilot_delete'          => [[], PermissionService::PERM_COPILOT_USE, true],
        'mobile_copilot_execute'         => [[], PermissionService::PERM_OPS_EXECUTE, true],
        'mobile_copilot_rollback'        => [[], PermissionService::PERM_OPS_ROLLBACK, true],
        // Topic counts and ticket numbers, like the ticket list's own counts.
        'mobile_top_problems'            => [['List Support Tickets'], null, false],

        // Live chat: same permission as the Live Console page and its admin_live_console_* actions.
        'mobile_poll'                    => [[], PermissionService::PERM_CLIENT_CHAT_MANAGE, false],
        'mobile_chat_history'            => [[], PermissionService::PERM_CLIENT_CHAT_MANAGE, false],
        'mobile_chat_image'              => [[], PermissionService::PERM_CLIENT_CHAT_MANAGE, false], // 6.10.88: reads one picture of a live chat
        'mobile_send'                    => [[], PermissionService::PERM_CLIENT_CHAT_MANAGE, false],
        'mobile_takeover'                => [[], PermissionService::PERM_CLIENT_CHAT_MANAGE, false],
        'mobile_chat_ban'                => [[], PermissionService::PERM_CLIENT_CHAT_MANAGE, false],
        'mobile_ai_suggest'              => [[], PermissionService::PERM_CLIENT_CHAT_MANAGE, false],
        'mobile_client_info'             => [[], PermissionService::PERM_CLIENT_CHAT_MANAGE, false],
        'mobile_chat_edit_msg'           => [[], PermissionService::PERM_CLIENT_CHAT_MANAGE, false],
        'mobile_chat_delete_msg'         => [[], PermissionService::PERM_CLIENT_CHAT_MANAGE, false],
        'mobile_canned_responses'        => [[], PermissionService::PERM_CLIENT_CHAT_MANAGE, false],
        'mobile_canned_responses_create' => [[], PermissionService::PERM_CLIENT_CHAT_MANAGE, false],
        'mobile_canned_responses_update' => [[], PermissionService::PERM_CLIENT_CHAT_MANAGE, false],
        'mobile_canned_responses_delete' => [[], PermissionService::PERM_CLIENT_CHAT_MANAGE, false],

        // Support tickets.
        'mobile_tickets'                 => [['List Support Tickets'], null, false],
        'mobile_ticket_detail'           => [['View Support Ticket'], null, false],
        'mobile_ticket_image'            => [['View Support Ticket'], null, false], // 6.10.91: reads one picture of a ticket
        'mobile_ticket_reply'            => [['View Support Ticket'], null, false],
        'mobile_ticket_update'           => [['View Support Ticket'], null, false],
        'mobile_ticket_create'           => [['Open New Ticket'], null, false],
        'mobile_ticket_ai_analyze'       => [['View Support Ticket'], PermissionService::PERM_TICKET_AI, false],
        'mobile_ticket_ai_options'       => [['View Support Ticket'], PermissionService::PERM_TICKET_AI, false],
        // Send draft from a ticket notification: the Autopilot draft becomes a public reply (AutopilotDrafts::send).
        'mobile_autopilot_send'          => [['View Support Ticket'], PermissionService::PERM_TICKET_AI, true],
        'mobile_autopilot_draft'         => [['View Support Ticket'], PermissionService::PERM_TICKET_AI, false],
        // A ticket's related service (MobileOpsService), kept to the admin's departments like the ticket.
        'mobile_ticket_service_options'  => [['View Support Ticket'], null, false],
        'mobile_ticket_set_service'      => [['View Support Ticket'], null, true],
        'mobile_client_service_options'  => [['Open New Ticket'], null, false], // a new ticket's related service
        // Predefined replies, KB links and the AI panel's extras (MobileTicketExtras checks each
        // op's Sahdev permission, as the WHMCS panel's actions do).
        'mobile_ticket_inserts'          => [['View Support Ticket'], null, false],
        'mobile_ticket_ai_tool'          => [['View Support Ticket'], null, false],
        'mobile_ticket_message'          => [['View Support Ticket'], null, false], // read / edit one message (edit needs POST)

        // Clients, services and invoices. The two WHMCS operations match MobileOpsService's
        // payment and module-command actions: ops_execute and POST as well.
        'mobile_clients'                 => [['List Clients'], null, false],
        'mobile_client_detail'           => [['View Clients Summary'], null, false],
        'mobile_client_add_note'         => [['Add/Edit Client Notes'], null, false],
        'mobile_services'                => [['List Services'], null, false],
        'mobile_service_sso'             => [['View Clients Products/Services'], PermissionService::PERM_SERVER_ACCESS, false],
        'mobile_service_update_status'   => [['View Clients Products/Services', 'Perform Server Operations'], PermissionService::PERM_OPS_EXECUTE, true],
        'mobile_invoices'                => [['List Invoices'], null, false],
        'mobile_invoice_detail'          => [['List Invoices'], null, false],
        'mobile_invoice_mark_paid'       => [['Manage Invoice', 'Add Transaction'], PermissionService::PERM_OPS_EXECUTE, true],

        // Incidents (IncidentFeed): the same Sahdev permission as the Incident Center page.
        'mobile_incidents'               => [[], PermissionService::PERM_INCIDENTS_MANAGE, false],
        'mobile_incident_detail'         => [[], PermissionService::PERM_INCIDENTS_MANAGE, false],
        'mobile_incident_action'         => [[], PermissionService::PERM_INCIDENTS_MANAGE, true],
        'mobile_alerts'                  => [[], PermissionService::PERM_INCIDENTS_MANAGE, false],
        // Servers and the status page (MobileStatus, 6.9.22). The status page's settings and services also need
        // Sahdev's Settings access, which MobileStatus checks.
        'mobile_servers'                 => [[], PermissionService::PERM_INCIDENTS_MANAGE, false],
        'mobile_server_action'           => [[], PermissionService::PERM_INCIDENTS_MANAGE, true],
        'mobile_status_page'             => [[], PermissionService::PERM_INCIDENTS_MANAGE, false],
        'mobile_status_action'           => [[], PermissionService::PERM_INCIDENTS_MANAGE, true],

        // Business reports (BiPage::mobile, 6.10.30): the same right as the Business page; writes POST only.
        'mobile_bi'                      => [[], PermissionService::PERM_METRICS_VIEW, false],
        'mobile_bi_write'                => [[], PermissionService::PERM_METRICS_VIEW, true],

        // Domain renewal watch (DomainWatch, 6.9.0): POST only. Registrar retries and tickets check their own
        // WHMCS permissions in DomainWatch::act().
        'mobile_domain_watch'            => [['List Domains'], PermissionService::PERM_INCIDENTS_MANAGE, true],
        'mobile_domain_watch_action'     => [['List Domains'], PermissionService::PERM_INCIDENTS_MANAGE, true],
        // Fix chat and hosting changes (FixChat, 6.9.44): the same right as Site fixes on the web, since a fix changes
        // a customer's site; writes POST only.
        'mobile_fix_chat_send'           => [[], PermissionService::PERM_SETTINGS_MANAGE, true],
        'mobile_fix_chat_get'            => [[], PermissionService::PERM_SETTINGS_MANAGE, false],
        'mobile_fix_apply'               => [[], PermissionService::PERM_SETTINGS_MANAGE, true],
        'mobile_fix_offer'               => [[], PermissionService::PERM_SETTINGS_MANAGE, true],
        'mobile_fix_places'              => [[], PermissionService::PERM_SETTINGS_MANAGE, false],
        'mobile_changes'                 => [[], PermissionService::PERM_SETTINGS_MANAGE, false],
        'mobile_change_undo'             => [[], PermissionService::PERM_SETTINGS_MANAGE, true],
        // 6.9.58: Redo an undone change, skip a fix step, choose which cPanel account holds the site.
        'mobile_change_redo'             => [[], PermissionService::PERM_SETTINGS_MANAGE, true],
        'mobile_fix_skip'                => [[], PermissionService::PERM_SETTINGS_MANAGE, true],
        'mobile_fix_use'                 => [[], PermissionService::PERM_SETTINGS_MANAGE, true],
        // 6.9.88: MCP connectors in the app (McpMobile): their settings, and the AI's MCP changes with Undo and Redo.
        'mobile_mcp_get'                 => [[], PermissionService::PERM_SETTINGS_MANAGE, false],
        'mobile_mcp_save'                => [[], PermissionService::PERM_SETTINGS_MANAGE, true],
        'mobile_mcp_actions'             => [[], PermissionService::PERM_SETTINGS_MANAGE, false],
        'mobile_mcp_action'              => [[], PermissionService::PERM_SETTINGS_MANAGE, true],
    ];

    /** Actions that open one ticket by ticket_id; they keep to the admin's support departments. */
    private const TICKET_ACTIONS = ['mobile_ticket_detail', 'mobile_ticket_image', 'mobile_ticket_reply', 'mobile_ticket_update', 'mobile_ticket_ai_analyze', 'mobile_ticket_service_options', 'mobile_ticket_set_service', 'mobile_ticket_inserts', 'mobile_ticket_ai_tool', 'mobile_ticket_message', 'mobile_autopilot_send', 'mobile_autopilot_draft', 'mobile_ticket_ai_options'];

    /** The only actions that run without the app's token: sign-in, the app download, and the QR pairing the WHMCS admin page starts. */
    private const NO_TOKEN_ACTIONS = ['mobile_login', 'mobile_qr_verify', 'mobile_apk_download', 'mobile_qr_generate', 'mobile_qr_status'];

    /** @var array<int, array<string, bool>|null> */
    private static $permCache = [];

    /** @return string[] every action with a rule */
    public static function actions(): array
    {
        return array_keys(self::RULES);
    }

    /**
     * The refusal for a call made without the app's token, or null. A browser sends the WHMCS admin
     * login cookie on its own, so with the cookie alone a link or a form on another site could reply
     * to a ticket or mark an invoice paid as a logged-in admin. The app always sends its token.
     */
    public static function tokenDenial(string $action, bool $hasToken): ?array
    {
        if ($hasToken || in_array($action, self::NO_TOKEN_ACTIONS, true)) {
            return null;
        }
        return ['status' => 'error', 'error_code' => 'token_required', 'message' => 'Sign in to the Sahdev staff app to use this.'];
    }

    /**
     * The error response that refuses this call, or null when it may run. An action without a rule
     * returns null: the dispatcher answers "Unknown mobile action", and MobileOpsService actions
     * check their own permissions.
     */
    public static function denial(string $action, int $adminId, array $input = []): ?array
    {
        if (!isset(self::RULES[$action])) {
            return null;
        }
        [$whmcsPerms, $sahdevPerm, $postOnly] = self::RULES[$action];

        if ($postOnly && strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') {
            return ['status' => 'error', 'error_code' => 'invalid', 'message' => 'Changes must be sent as POST.'];
        }
        if ($sahdevPerm !== null && !PermissionService::hasPermission($adminId, $sahdevPerm)) {
            return self::denied(["Sahdev: {$sahdevPerm}"]);
        }
        $missing = [];
        if ($whmcsPerms) {
            $have = self::whmcsPermissions($adminId);
            foreach ($whmcsPerms as $permission) {
                if ($have === null || !isset($have[$permission])) {
                    $missing[] = $permission;
                }
            }
        }
        if ($missing) {
            return self::denied($missing);
        }
        if (in_array($action, self::TICKET_ACTIONS, true) && !self::ticketInScope($adminId, (int) ($input['ticket_id'] ?? 0))) {
            return [
                'status'     => 'error',
                'error_code' => 'forbidden',
                'message'    => 'This ticket is in a support department you are not assigned to.',
            ];
        }
        return null;
    }

    /**
     * The admin's WHMCS role permissions as a name set, or null when they cannot be read
     * (callers then deny everything).
     */
    public static function whmcsPermissions(int $adminId): ?array
    {
        if (array_key_exists($adminId, self::$permCache)) {
            return self::$permCache[$adminId];
        }
        $perms = null;
        $res = self::runAs('GetAdminDetails', [], $adminId);
        if (($res['result'] ?? '') === 'success' && isset($res['allowedpermissions'])) {
            $names = array_filter(array_map('trim', explode(',', (string) $res['allowedpermissions'])), 'strlen');
            $perms = array_fill_keys($names, true);
        }
        return self::$permCache[$adminId] = $perms;
    }

    /**
     * Run a WHMCS API command as the paired admin, so WHMCS checks, hooks, emails and the activity
     * log behave as if that admin clicked it. Never runs without a known, enabled admin.
     */
    public static function runAs(string $command, array $params, int $adminId): array
    {
        if (!function_exists('localAPI')) {
            return ['result' => 'error', 'message' => 'The WHMCS API is not available here.'];
        }
        $username = (string) Capsule::table('tbladmins')->where('id', $adminId)->where('disabled', 0)->value('username');
        if ($username === '') {
            return ['result' => 'error', 'message' => 'Your admin account is disabled or no longer exists.'];
        }
        try {
            $res = localAPI($command, $params, $username);
        } catch (\Throwable $e) {
            ModuleLogger::error('mobile', "localAPI {$command} failed: " . $e->getMessage());
            return ['result' => 'error', 'message' => 'WHMCS could not run the request.'];
        }
        return is_array($res) ? $res : ['result' => 'error', 'message' => 'WHMCS returned an empty response.'];
    }

    /** A WHMCS API error as one short plain-text line. */
    public static function apiMessage(array $res): string
    {
        $msg = trim(strip_tags((string) ($res['message'] ?? '')));
        return $msg !== '' ? mb_strcut($msg, 0, 300, 'UTF-8') : 'WHMCS refused the request.';
    }

    private static function denied(array $missing): array
    {
        return [
            'status'              => 'error',
            'error_code'          => 'forbidden',
            'message'             => 'Your admin role does not allow this. Missing: ' . implode(', ', $missing) . '.',
            'missing_permissions' => array_values($missing),
        ];
    }

    /** The support departments assigned to the admin in WHMCS (Configuration > Manage Admins). */
    public static function departmentIds(int $adminId): array
    {
        $raw = (string) Capsule::table('tbladmins')->where('id', $adminId)->value('supportdepts');
        return array_values(array_unique(array_filter(array_map('intval', explode(',', $raw)))));
    }

    /**
     * As WHMCS: a ticket in one of the admin's departments opens; one in another department opens
     * only with the role permission "Access All Tickets Directly". No departments: only that permission.
     */
    private static function ticketInScope(int $adminId, int $ticketId): bool
    {
        $did = Capsule::table('tbltickets')->where('id', $ticketId)->value('did');
        // A missing ticket is the service's "Ticket not found", not a department question.
        if ($did === null || in_array((int) $did, self::departmentIds($adminId), true)) {
            return true;
        }
        $have = self::whmcsPermissions($adminId);
        return $have !== null && isset($have['Access All Tickets Directly']);
    }
}
