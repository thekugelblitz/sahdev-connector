<?php

namespace SahdevCloud\Lib;

use WHMCS\Database\Capsule;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

require_once __DIR__ . '/AIController.php';
require_once __DIR__ . '/ModuleLogger.php';
require_once __DIR__ . '/PermissionService.php';

/**
 * The rest of the WHMCS ticket page for the staff app. For the reply box: WHMCS predefined replies
 * (with WHMCS's [NAME], [FIRSTNAME] and [EMAIL] merge fields filled in), knowledge base article
 * links and Sahdev saved replies. For the AI panel: the ticket summary, the client's history, saved
 * replies and KB drafts made from a reply, and server checks. Each uses the same AIController or
 * ToolsExecutionService call and the same Sahdev permission as the WHMCS ticket panel (ajax.php).
 * MobileAccess has already kept the ticket to the admin's support departments.
 */
final class MobileTicketExtras
{
    /** mobile_ticket_ai_tool ops and the Sahdev permission each needs, as the WHMCS panel's actions. */
    private const OPS = [
        'state'          => null,
        'summary_make'   => PermissionService::PERM_SUMMARIZER,
        'summary_delete' => PermissionService::PERM_SUMMARIZER,
        'history_make'   => PermissionService::PERM_HISTORICAL_CTX,
        'history_delete' => PermissionService::PERM_HISTORICAL_CTX,
        'template'       => PermissionService::PERM_KNOWLEDGE_MANAGE,
        'save_reply'     => PermissionService::PERM_KNOWLEDGE_MANAGE,
        'save_kb'        => PermissionService::PERM_KNOWLEDGE_MANAGE,
        'checks_run'     => PermissionService::PERM_TOOLS_EXECUTE,
        'memory'         => PermissionService::PERM_TICKET_AI, // 6.9.67: "What Sahdev remembers"
    ];

    private const LIMIT = 60;

    public static function handle(string $action, int $adminId, array $in): array
    {
        $ticketId = (int) ($in['ticket_id'] ?? 0);
        if ($ticketId <= 0 || !Capsule::table('tbltickets')->where('id', $ticketId)->exists()) {
            return ['status' => 'error', 'error_code' => 'not_found', 'message' => 'Ticket not found.'];
        }
        try {
            if ($action === 'mobile_ticket_message') {
                return self::message($adminId, $ticketId, $in);
            }
            return $action === 'mobile_ticket_inserts'
                ? self::inserts($adminId, $ticketId, trim((string) ($in['q'] ?? '')))
                : self::tool($adminId, $ticketId, (string) ($in['op'] ?? 'state'), $in);
        } catch (\Throwable $e) {
            ModuleLogger::error('MobileTicketExtras', "{$action} for ticket #{$ticketId} failed: " . $e->getMessage());
            return ['status' => 'error', 'error_code' => 'failed', 'message' => 'Sahdev could not do that. Try again.'];
        }
    }

    /** mobile_ticket_inserts: what the reply box can insert, filtered by q (name or text). */
    public static function inserts(int $adminId, int $ticketId, string $q): array
    {
        $like = '%' . str_replace(['%', '_'], ['\%', '\_'], $q) . '%';
        $schema = Capsule::schema();

        $predefined = [];
        if ($schema->hasTable('tblticketpredefinedreplies')) {
            $merge = self::mergeFields($ticketId);
            $query = Capsule::table('tblticketpredefinedreplies as r')
                ->leftJoin('tblticketpredefinedcats as c', 'c.id', '=', 'r.catid')
                ->orderBy('c.name')->orderBy('r.name')->limit(self::LIMIT)
                ->select(['r.id', 'r.name', 'r.reply', 'c.name as category']);
            if ($q !== '') {
                $query->where(function ($w) use ($like) {
                    $w->where('r.name', 'LIKE', $like)->orWhere('r.reply', 'LIKE', $like);
                });
            }
            foreach ($query->get() as $r) {
                $predefined[] = [
                    'id'       => (int) $r->id,
                    'title'    => self::plain((string) $r->name),
                    'category' => self::plain((string) ($r->category ?? '')),
                    'text'     => strtr(self::plain((string) $r->reply), $merge),
                ];
            }
        }

        $kb = [];
        if ($schema->hasTable('tblknowledgebase')) {
            $query = Capsule::table('tblknowledgebase')->orderBy('title')->limit(self::LIMIT)->select(['id', 'title']);
            if ($schema->hasColumn('tblknowledgebase', 'parentid')) {
                $query->where('parentid', 0); // translations hang off the original article
            }
            if ($q !== '') {
                $query->where(function ($w) use ($like) {
                    $w->where('title', 'LIKE', $like)->orWhere('article', 'LIKE', $like);
                });
            }
            foreach ($query->get() as $a) {
                $kb[] = ['id' => (int) $a->id, 'title' => self::plain((string) $a->title), 'url' => self::kbUrl((int) $a->id, (string) $a->title)];
            }
        }

        $saved = [];
        if (PermissionService::hasPermission($adminId, PermissionService::PERM_CANNED_KB) && $schema->hasTable('tblsahdevcli_canned_responses')) {
            $query = Capsule::table('tblsahdevcli_canned_responses')->orderBy('title')->limit(self::LIMIT)->select(['id', 'title', 'template_text']);
            if ($q !== '') {
                $query->where(function ($w) use ($like) {
                    $w->where('title', 'LIKE', $like)->orWhere('template_text', 'LIKE', $like);
                });
            }
            foreach ($query->get() as $s) {
                $saved[] = ['id' => (int) $s->id, 'title' => self::plain((string) $s->title), 'text' => self::plain((string) $s->template_text)];
            }
        }

        return ['status' => 'success', 'predefined' => $predefined, 'kb' => $kb, 'saved' => $saved];
    }

    /** mobile_ticket_ai_tool: the WHMCS panel's summary, history, saved-reply and server-check actions. */
    public static function tool(int $adminId, int $ticketId, string $op, array $in): array
    {
        if (!array_key_exists($op, self::OPS)) {
            return ['status' => 'error', 'error_code' => 'invalid', 'message' => 'Unknown action.'];
        }
        $perm = self::OPS[$op];
        if ($perm !== null && !PermissionService::hasPermission($adminId, $perm)) {
            return ['status' => 'error', 'error_code' => 'forbidden', 'message' => 'Your Sahdev role does not allow this.'];
        }
        if ($op === 'memory') {
            require_once __DIR__ . '/ContextEngine.php';
            $memory = ContextEngine::memoryView($ticketId);
            // 6.10.16: the client memory of Context Engine 4, only with its own permission.
            if (ContextEngine::hasClientMemory() && ClientMemoryPage::mayUse($adminId)) {
                $memory['client'] = array_diff_key(ClientMemory::view((int) Capsule::table('tbltickets')->where('id', $ticketId)->value('userid')), ['kinds' => 1, 'safe' => 1]);
            }
            return ['status' => 'success', 'memory' => $memory];
        }
        $ai = new AIController($ticketId, $adminId);
        $title = trim(strip_tags((string) ($in['title'] ?? '')));
        $text = trim((string) ($in['text'] ?? ''));

        switch ($op) {
            case 'summary_make':
                $res = $ai->generateSummary();
                break;
            case 'summary_delete':
                $res = $ai->deleteSummary();
                break;
            case 'history_make':
                $res = $ai->generateHistoricalContext(7);
                break;
            case 'history_delete':
                $res = $ai->deleteHistoricalContext();
                break;
            case 'template':
                $res = $ai->generateCannedTemplate($text);
                break;
            case 'save_reply':
                $res = $ai->saveCannedResponse($title, $text);
                break;
            case 'save_kb':
                $res = $ai->saveKbArticle($title, $text);
                break;
            case 'checks_run':
                $res = self::runChecks($adminId, $ticketId, (string) ($in['method'] ?? ''));
                break;
            default:
                $res = ['status' => 'success'];
        }
        if (($res['status'] ?? '') !== 'success') {
            return ['status' => 'error', 'error_code' => 'failed', 'message' => (string) ($res['message'] ?? 'Sahdev could not do that. Try again.')];
        }
        if ($op === 'template') {
            return ['status' => 'success', 'template' => (string) ($res['template'] ?? '')];
        }
        if ($op === 'save_reply' || $op === 'save_kb') {
            return ['status' => 'success', 'message' => (string) ($res['message'] ?? 'Saved.')];
        }
        return self::state($adminId, $ticketId, $ai);
    }

    /** What the panel shows: the admin's options, the saved summary and history, the latest server checks. */
    private static function state(int $adminId, int $ticketId, AIController $ai): array
    {
        $can = [
            'summary'   => PermissionService::hasPermission($adminId, PermissionService::PERM_SUMMARIZER),
            'history'   => PermissionService::hasPermission($adminId, PermissionService::PERM_HISTORICAL_CTX),
            'knowledge' => PermissionService::hasPermission($adminId, PermissionService::PERM_KNOWLEDGE_MANAGE),
            'checks'    => PermissionService::hasPermission($adminId, PermissionService::PERM_TOOLS_EXECUTE) && self::toolsClass() !== '',
            'memory'    => PermissionService::hasPermission($adminId, PermissionService::PERM_TICKET_AI) && (int) Capsule::table('tbltickets')->where('id', $ticketId)->value('userid') > 0,
        ];
        return [
            'status'    => 'success',
            'can'       => $can,
            'is_client' => (int) Capsule::table('tbltickets')->where('id', $ticketId)->value('userid') > 0, // history needs a WHMCS client
            'summary' => $can['summary'] ? (string) ($ai->getSummary() ?? '') : '',
            'history' => $can['history'] ? (string) ($ai->getHistoricalContext() ?? '') : '',
            'checks'  => $can['checks'] ? self::checks($ticketId) : null,
        ];
    }

    private static function toolsClass(): string
    {
        $class = '\SahdevCloud\Modules\ToolsExecution\ToolsExecutionService';
        return class_exists($class) ? $class : '';
    }

    private static function runChecks(int $adminId, int $ticketId, string $method): array
    {
        $class = self::toolsClass();
        if ($class === '') {
            return ['status' => 'error', 'message' => 'Server checks are not installed on this WHMCS.'];
        }
        $res = $class::runTicket($ticketId, $adminId, true, ['method' => $method]);
        if (($res['status'] ?? '') === 'error') {
            return ['status' => 'error', 'message' => (string) ($res['evidence']['notice'] ?? $res['message'] ?? 'The server checks did not run. Try again.')];
        }
        return ['status' => 'success'];
    }

    /** The newest run as the WHMCS panel's "readable" view: one line per check. */
    private static function checks(int $ticketId): ?array
    {
        $class = self::toolsClass();
        $s = $class === '' ? null : $class::getLatestRunSummary($ticketId);
        if (!$s) {
            return null;
        }
        $runs = [];
        foreach ($s['runs'] as $r) {
            $text = trim((string) ($r->normalized_summary ?? ''));
            if ($text === '') {
                $text = trim((string) ($r->error_message ?? '')) ?: trim((string) ($r->normalization_error ?? ''));
            }
            $runs[] = [
                'check'  => trim((string) $r->method . ' ' . (string) $r->path),
                'ok'     => (string) $r->status === 'ok',
                'status' => (string) $r->status,
                'http'   => (int) ($r->http_status ?? 0),
                'text'   => mb_substr($text, 0, 800),
            ];
        }
        return ['status' => (string) $s['status'], 'at' => (string) $s['updated_at'], 'runs' => $runs];
    }

    /** WHMCS keeps admin input HTML-escaped ("Smith &amp; Co"); the reply box needs the plain text. */
    /**
     * mobile_ticket_message: the edit button on each message of the WHMCS ticket page. op "get" reads
     * the message as stored, op "edit" (POST) saves new text as the admin through UpdateTicketReply,
     * or UpdateTicket for the opening message (reply_id 0). Staff notes are edited in WHMCS.
     */
    public static function message(int $adminId, int $ticketId, array $in): array
    {
        $replyId = (int) ($in['reply_id'] ?? 0);
        $row = $replyId > 0
            ? Capsule::table('tblticketreplies')->where('id', $replyId)->where('tid', $ticketId)->first()
            : Capsule::table('tbltickets')->where('id', $ticketId)->first();
        if (!$row) {
            return ['status' => 'error', 'error_code' => 'not_found', 'message' => 'That message is not on this ticket.'];
        }
        $markdown = (string) ($row->editor ?? '') === 'markdown';
        $op = (string) ($in['op'] ?? 'get');
        if ($op === 'get') {
            return ['status' => 'success', 'reply_id' => $replyId, 'message' => self::plain((string) $row->message), 'markdown' => $markdown];
        }
        if ($op !== 'edit') {
            return ['status' => 'error', 'error_code' => 'invalid', 'message' => 'Choose get or edit.'];
        }
        if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') {
            return ['status' => 'error', 'error_code' => 'method_not_allowed', 'message' => 'Saving a message needs a POST request.'];
        }
        $text = trim((string) ($in['message'] ?? ''));
        if ($text === '') {
            return ['status' => 'error', 'error_code' => 'invalid', 'message' => 'The message cannot be empty.'];
        }
        // A message written in WHMCS's Markdown editor stays Markdown; the app writes Markdown too.
        $markdown = $markdown || !empty($in['markdown']);
        $res = $replyId > 0
            ? MobileAccess::runAs('UpdateTicketReply', ['replyid' => $replyId, 'message' => $text, 'markdown' => $markdown], $adminId)
            : MobileAccess::runAs('UpdateTicket', ['ticketid' => $ticketId, 'message' => $text, 'markdown' => $markdown], $adminId);
        if (($res['result'] ?? '') !== 'success') {
            return ['status' => 'error', 'error_code' => 'failed', 'message' => MobileAccess::apiMessage($res)];
        }
        if (function_exists('logActivity')) {
            $tid = (string) Capsule::table('tbltickets')->where('id', $ticketId)->value('tid');
            logActivity('Sahdev app: edited ' . ($replyId > 0 ? "reply #{$replyId}" : 'the opening message') . " of ticket #{$tid}");
        }
        return ['status' => 'success', 'reply_id' => $replyId];
    }

    private static function plain(string $text): string
    {
        return html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /** WHMCS fills these in when staff insert a predefined reply on the ticket page. */
    private static function mergeFields(int $ticketId): array
    {
        $t = Capsule::table('tbltickets')->where('id', $ticketId)->first(['userid', 'name', 'email']);
        $first = '';
        $last = '';
        $email = (string) ($t->email ?? '');
        if ($t && (int) $t->userid > 0) {
            $c = Capsule::table('tblclients')->where('id', (int) $t->userid)->first(['firstname', 'lastname', 'email']);
            if ($c) {
                $first = (string) $c->firstname;
                $last = (string) $c->lastname;
                $email = (string) $c->email;
            }
        } elseif ($t) {
            $parts = preg_split('/\s+/', trim((string) $t->name), 2);
            $first = (string) ($parts[0] ?? '');
            $last = (string) ($parts[1] ?? '');
        }
        return ['[NAME]' => trim($first . ' ' . $last), '[FIRSTNAME]' => $first, '[EMAIL]' => $email];
    }

    /** The client-area address of an article, as WHMCS's own "Insert KB link" gives it. */
    private static function kbUrl(int $id, string $title): string
    {
        $slug = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($title)), '-');
        try {
            if (function_exists('fqdnRoutePath')) {
                $url = (string) fqdnRoutePath('knowledgebase-article-view', $id, $slug);
                if ($url !== '') {
                    return $url;
                }
            }
        } catch (\Throwable $e) {
        }
        $base = (string) Capsule::table('tblconfiguration')->where('setting', 'SystemURL')->value('value');
        return rtrim($base, '/') . '/knowledgebase.php?action=displayarticle&id=' . $id;
    }
}
