<?php

namespace SahdevCloud\Lib;

use WHMCS\Database\Capsule;
use Carbon\Carbon;

require_once __DIR__ . '/ProviderPicker.php';
require_once __DIR__ . '/StaffStats.php';


require_once __DIR__ . '/TicketDataExtractor.php';

// Safe check for ToolsExecution module
$toolsSvcPath = dirname(__DIR__) . '/modules/ToolsExecution/ToolsExecutionService.php';
if (file_exists($toolsSvcPath)) {
    require_once $toolsSvcPath;
}

/**
 * AutopilotProcessor
 *
 * Automated first-response engine. Reads the AI insights already written by
 * CronProcessor (tblsahdevcli_sentiment) and posts a reply on behalf of a
 * designated WHMCS admin account when a ticket passes all eligibility checks.
 *
 * Design principles:
 *  - Zero double-billing: analysis is reused from the cron insights call.
 *    A second focused AI call generates only the reply text.
 *  - Idempotent: every attempt is stamped with the ticket's lastreply snapshot.
 *    Running the cron twice never produces duplicate replies.
 *  - Hard safety rules: a ticket above the admin's "Maximum allowed urgency
 *    level" skips to a human (Critical is skipped unless the admin sets that
 *    maximum to Critical), and so does a high sentiment score.
 *  - Per-ticket reply cap: stops auto-replying after N consecutive replies
 *    (default 3, max 10) to prevent infinite AI loops.
 */
class AutopilotProcessor
{
    /** WHMCS's own statuses for a ticket that waits for an answer. Every other status is found by automaticStatuses(). */
    const OPEN_STATUSES = ['Open', 'Customer-Reply', 'Awaiting Reply', 'In Progress'];
    /** An older ticket is staff's backlog: it is not answered because a status was added or Autopilot was switched on. */
    const MAX_AGE_DAYS = 7;
    /** No new ticket is started after this many seconds, so one run never runs into the next. */
    const RUN_BUDGET_SEC = 240;
    /** Never answered, whatever an admin adds: finished tickets and a draft that waits for staff. */
    const NEVER_ANSWERED = ['Answered', 'Closed', 'On Hold', 'Reply-Drafting', self::SOLVED];

    /** 6.10.47: where a ticket goes when Autopilot answered it, unless an admin picked another status. Created in WHMCS when missing. */
    const SOLVED = 'AI Answered';
    /** ... and when staff must act: only if this WHMCS has it, else Customer-Reply. */
    const ESCALATED = 'Escalation';
    /** WHMCS's "started making a reply" notice: another admin's older one is a page left open, our older one a run that died. */
    const NOTICE_MINUTES = 10;
    /** Attempts at one ticket when Cloud sent no number. */
    const ATTEMPTS = 5;

    private array $settings;

    /** @var array Result counters returned to the cron summary */
    private array $result = [
        'enabled'       => false,
        'tickets_found' => 0,
        'replied'       => 0,
        'skipped'       => 0,
        'waiting'       => 0,
        'errors'        => [],
    ];

    public function __construct(array $settings)
    {
        $this->settings = $settings;
    }

    // -------------------------------------------------------------------------
    // Public entry point
    // -------------------------------------------------------------------------

    /**
     * @param int[] $analyzedTicketIds  Ticket IDs CronProcessor just analyzed (used as priority hint).
     * @param bool  $verbose
     * @return array
     */
    public function run(array $analyzedTicketIds, bool $verbose = false): array
    {
        $this->ensureSchema();

        if (empty($this->settings['autopilot_enabled'])) {
            $this->result['errors'][] = 'Autopilot is disabled.';
            return $this->result;
        }

        $this->result['enabled'] = true;

        $autopilotAdminId = (int) ($this->settings['autopilot_admin_id'] ?? 0);
        if ($autopilotAdminId <= 0) {
            $this->result['errors'][] = 'Autopilot admin account is not configured.';
            return $this->result;
        }

        $maxPerRun = max(1, (int) ($this->settings['autopilot_cron_max_per_run'] ?? 5));

        $this->clearDeadNotice($autopilotAdminId);
        $this->noteLeftTickets();

        // Independent query: don't rely solely on what insights analyzed this run.
        // Autopilot finds any ticket that has sentiment data + still needs a reply.
        $candidateIds = $this->fetchEligibleCandidates($analyzedTicketIds, max(200, $maxPerRun * 4)); // skipped tickets are cheap and must not crowd out new ones

        if (empty($candidateIds)) {
            $this->persistRunStatus();
            return $this->result;
        }

        $processed = 0;
        $deadline = time() + self::RUN_BUDGET_SEC;
        foreach ($candidateIds as $ticketId) {
            if ($processed >= $maxPerRun || time() >= $deadline) break; // the rest wait for the next run

            // Each ticket on its own: one already being worked (staff, another run) is left alone this time.
            $lock = 'ticket-work:' . (int) $ticketId;
            if (!DiagnosticLock::acquire($lock, true)) continue;
            try {
                $outcome = $this->processTicket((int) $ticketId, $autopilotAdminId);
                if ($outcome === 'replied') {
                    $this->result['replied']++;
                    $processed++;
                } elseif ($outcome === 'waiting') {
                    $this->result['waiting']++;
                } else {
                    $this->result['skipped']++;
                }
                $this->result['tickets_found']++;
            } catch (\Throwable $e) {
                $this->result['errors'][] = "Ticket #{$ticketId}: " . $e->getMessage();
                $this->result['skipped']++;
                $this->result['tickets_found']++;
                $this->logAttempt($ticketId, 'skipped', 'error: ' . substr($e->getMessage(), 0, 120), null, null);
            } finally {
                $this->showWorking((int) $ticketId, $autopilotAdminId, false);
                DiagnosticLock::release($lock);
            }
        }

        $this->persistRunStatus();
        return $this->result;
    }

    /**
     * Independently query all tickets eligible for autopilot reply.
     *
     * Finds tickets that:
     * - Have a tblsahdevcli_sentiment row (have been AI-analyzed at some point)
     * - Are in an open/active status (not closed or on hold)
     * - Are not merged into another ticket (WHMCS hides those, with their old status) and not older than MAX_AGE_DAYS
     * - Have NOT already received an autopilot reply to this exact lastreply snapshot
     * - Are under the per-ticket reply cap
     *
     * Fresh tickets from the current cron run are sorted first via FIELD().
     */
    private function fetchEligibleCandidates(array $freshIds, int $limit): array
    {
        $orderRaw = empty($freshIds)
            ? 't.lastreply ASC'
            : 'FIELD(t.id, ' . implode(',', array_map('intval', $freshIds)) . ') DESC, t.lastreply ASC';

        $query = Capsule::table('tbltickets as t')
            ->join('tblsahdevcli_sentiment as s', 's.ticket_id', '=', 't.id')
            ->whereIn('t.status', self::openStatuses($this->settings))
            ->where('t.lastreply', '>=', Carbon::now()->subDays(self::MAX_AGE_DAYS)->toDateTimeString())
            ->select('t.id', 't.lastreply')
            ->orderByRaw($orderRaw . ', t.id ASC');
        $query = self::withoutMerged($query);

        $candidates = [];
        // Page on: open tickets that are always skipped (handed over, already replied) must not hide newer ones.
        // shortcut: stops after 10 pages so one cron run never reads every open ticket; raise if a helpdesk keeps more always-skipped open tickets than that.
        for ($offset = 0; count($candidates) < $limit && $offset < $limit * 10; $offset += $limit) {
            $rows = (clone $query)->offset($offset)->limit($limit)->get();
            foreach ($rows as $row) {
                $ticketId  = (int) $row->id;
                $lastreply = $row->lastreply;

                // Idempotency: already replied to this exact lastreply snapshot?
                $alreadyReplied = Capsule::table('tblsahdevcli_autopilot_log')
                    ->where('ticket_id', $ticketId)
                    ->where('ticket_lastreply_snapshot', $lastreply)
                    ->where('ai_decision', 'replied')
                    ->exists();

                if ($alreadyReplied) continue;

                // After its last attempt a ticket comes up once more, to be handed to staff.
                if ($this->isHandedOver($ticketId)) continue;

                $candidates[] = $ticketId;
            }
            if (count($rows) < $limit) break;
        }

        return $candidates;
    }



    /** A merged ticket keeps the status it had, but the conversation goes on in another ticket. */
    public static function withoutMerged($query)
    {
        try {
            if (!Capsule::schema()->hasColumn('tbltickets', 'merged_ticket_id')) return $query;
        } catch (\Throwable $e) {
            return $query;
        }

        return $query->where(function ($w) { $w->whereNull('t.merged_ticket_id')->orWhere('t.merged_ticket_id', 0); });
    }

    /**
     * Force-run autopilot for a specific ticket ID, bypassing the insights sentiment requirement.
     * Used for manual test runs from the admin UI.
     *
     * @param int  $ticketId
     * @param bool $bypassSafetyChecks  When true, skips urgency/sentiment thresholds (for testing)
     * @param bool $send 6.10.34: the reply goes to the client also in Draft Mode, for this ticket only. A reply that fails its check stays a draft.
     * @param string $changes what was just changed for this ticket (reportChange)
     * @return array
     */
    public function runForceTicket(int $ticketId, bool $bypassSafetyChecks = false, bool $send = false, string $changes = ''): array
    {
        $this->ensureSchema();

        $autopilotAdminId = (int) ($this->settings['autopilot_admin_id'] ?? 0);
        if ($autopilotAdminId <= 0) {
            return ['status' => 'error', 'message' => 'Autopilot admin account is not configured.'];
        }

        $ticket = Capsule::table('tbltickets')
            ->select('id', 'tid', 'did', 'userid', 'name', 'title', 'status', 'lastreply')
            ->where('id', $ticketId)
            ->first();

        if (!$ticket) {
            return ['status' => 'error', 'message' => "Ticket ID #{$ticketId} not found."];
        }

        // For manual test: temporarily override sentiment with neutral values
        if ($bypassSafetyChecks) {
            $this->forcedBypassSafety = true;
        }

        $this->byStaff = true;
        try {
            $this->showWorking($ticketId, $autopilotAdminId, true);
            // Build the reply text
            $isDraftMode = !$send && !AutoResolve::maySend($this->settings, $ticketId);
            $replyText = $this->generateReply($ticketId, $ticket, !$isDraftMode, $changes);

            if (empty(trim($replyText))) {
                return ['status' => 'error', 'message' => 'AI returned an empty reply. Check your provider and prompt settings.'];
            }

            if ($isDraftMode || $this->problems) {
                // Draft Mode, or the reply did not pass its check: post as internal admin note
                $noteId = $this->postInternalNote($ticketId, $replyText . ($this->footer !== '' ? "\n\n" . $this->footer : ''), $autopilotAdminId);
                $this->logAttempt($ticketId, 'drafted', $this->lastHandover ? 'handover' : ($this->problems ? 'check_failed' : 'manual_test'), $noteId, $ticket->lastreply);
                $this->setTicketStatus($ticketId, 'Reply-Drafting');
                $this->settleTicket($ticketId, false);
                return [
                    'status'   => 'success',
                    'sent'     => false,
                    'message'  => "Draft note posted to ticket #{$ticket->tid} (" . ($isDraftMode ? 'Draft Mode is ON' : 'the reply did not pass the check') . ' — not a public reply).',
                    'reply_id' => $noteId,
                    'preview'  => substr($replyText, 0, 300) . (strlen($replyText) > 300 ? '...' : ''),
                ];
            }

            $replyId = $this->publish($ticketId, $replyText, $autopilotAdminId);
            $this->logAttempt($ticketId, 'replied', $this->lastHandover ? 'handover' : 'manual_test', $replyId, $ticket->lastreply);
            $this->settleTicket($ticketId, true);

            return [
                'status'   => 'success',
                'sent'     => true,
                'message'  => "Reply posted successfully to ticket #{$ticket->tid}.",
                'reply_id' => $replyId,
                'preview'  => substr($replyText, 0, 300) . (strlen($replyText) > 300 ? '...' : ''),
            ];
        } catch (\Throwable $e) {
            return ['status' => 'error', 'message' => $e->getMessage()];
        } finally {
            $this->forcedBypassSafety = false;
            $this->byStaff = false;
            $this->showWorking($ticketId, $autopilotAdminId, false);
        }
    }

    /** A run that staff started, or the look after an approved change: not one of the ticket's attempts. */
    private $byStaff = false;

    /** Cloud's reason when it refused a new attempt at this ticket (the number of attempts or the money limit). */
    private $refused = '';

    /** @var bool Internal flag for manual test bypass */
    private bool $forcedBypassSafety = false;

    /** @var int Tokens reported by Sahdev Cloud for the last reply (v6 Cloud mode) */
    private int $lastTokens = 0;

    /** @var bool The last reply passes the ticket to staff */
    private bool $lastHandover = false;

    /** @var string[] Why the last reply may not go out by itself (TicketAgent::problems); empty = it may. */
    private array $problems = [];

    /** @var string an attempt to misuse Sahdev that the look found, for staff only */
    private string $abuse = '';

    /** @var callable|null fn(int $adminId, string $title, string $body, array $data) replaces the phone alert to seniors in tests */
    public static $alert = null;

    /** @var array[] The change prepared for the client's approval (TicketAgent::investigate); only when the reply goes to the client. */
    private array $steps = [];

    /** @var array What the last look did and found (TicketAgent::investigate), kept with the change for staff. */
    private array $detail = [];

    /** @var string Put under the next reply: the links to what was changed (reportChange). */
    private string $footer = '';

    /** @var string The last reply that went to the client, without what was added below it. */
    private string $sentText = '';

    // -------------------------------------------------------------------------
    // Per-ticket processing
    // -------------------------------------------------------------------------

    /**
     * @return string 'replied'|'skipped'
     */
    private function processTicket(int $ticketId, int $autopilotAdminId): string
    {
        // Load ticket
        $ticket = Capsule::table('tbltickets')
            ->select('id', 'tid', 'did', 'userid', 'name', 'title', 'status', 'lastreply')
            ->where('id', $ticketId)
            ->first();

        if (!$ticket) {
            $this->logAttempt($ticketId, 'skipped', 'ticket_not_found', null, null);
            return 'skipped';
        }

        if ($this->isHandedOver($ticketId)) {
            return 'skipped'; // staff have it; no log row per cron run
        }

        // Load sentiment from insights cron
        $sentiment = Capsule::table('tblsahdevcli_sentiment')
            ->where('ticket_id', $ticketId)
            ->first();

        if (!$sentiment) {
            $this->logAttempt($ticketId, 'skipped', 'no_sentiment_data', null, $ticket->lastreply);
            return 'skipped';
        }

        // --- Eligibility checks (fail-fast) ---

        // 1. Ticket must not be closed/deleted
        $closedStatuses = ['Closed', 'On Hold'];
        if (in_array($ticket->status, $closedStatuses, true)) {
            $this->logAttempt($ticketId, 'skipped', 'ticket_closed', null, $ticket->lastreply);
            return 'skipped';
        }

        // A colleague who moved the ticket to a status by hand has it. A WHMCS rule that moved it has not.
        if ($this->movedByColleague($ticketId, (string) $ticket->status)) {
            $this->logAttempt($ticketId, 'skipped', 'status_by_colleague', null, $ticket->lastreply);
            return 'skipped';
        }

        // 2. Department blocked?
        $deptId = (int) $ticket->did;
        if ($this->isDepartmentBlocked($deptId)) {
            $this->logAttempt($ticketId, 'skipped', 'dept_blocked', null, $ticket->lastreply);
            $this->tagTicketIfEnabled($ticketId);
            return 'skipped';
        }

        // 3. Department allowed? (if allowlist is configured)
        if (!$this->isDepartmentAllowed($deptId)) {
            $this->logAttempt($ticketId, 'skipped', 'dept_not_in_allowlist', null, $ticket->lastreply);
            return 'skipped';
        }

        // 4. Subject/ticket blocked by keyword?
        if ($this->isBlockedByKeyword($ticket->title)) {
            $this->logAttempt($ticketId, 'skipped', 'blocked_keyword', null, $ticket->lastreply);
            $this->tagTicketIfEnabled($ticketId);
            return 'skipped';
        }

        // The limits below must judge the client's newest message. Scores of an older one wait for the next analysis
        // (a run that a staff member started is theirs to judge).
        if (!$this->byStaff && $this->scoresAreOld($ticketId, $sentiment)) {
            $this->logAttempt($ticketId, 'skipped', 'waiting_analysis', null, $ticket->lastreply);
            return 'skipped';
        }

        // 5. Urgency threshold check (hard rule)
        $urgency      = strtolower($sentiment->urgency ?? 'medium');
        $maxUrgency   = strtolower($this->settings['autopilot_max_urgency'] ?? 'high');
        $urgencyOrder = ['low' => 1, 'medium' => 2, 'high' => 3, 'critical' => 4];
        $ticketUrgencyLevel = $urgencyOrder[$urgency] ?? 2;
        $maxUrgencyLevel    = $urgencyOrder[$maxUrgency] ?? 3;

        if ($ticketUrgencyLevel > $maxUrgencyLevel) {
            $this->logAttempt($ticketId, 'skipped', 'urgency_too_high:' . $urgency, null, $ticket->lastreply);
            $this->tagTicketIfEnabled($ticketId);
            return 'skipped';
        }

        // 6. Sentiment score threshold (hard rule)
        $sentimentScore    = (int) ($sentiment->score ?? 5);
        $maxSentimentScore = (int) ($this->settings['autopilot_max_sentiment'] ?? 7);
        if ($sentimentScore >= $maxSentimentScore) {
            $this->logAttempt($ticketId, 'skipped', 'sentiment_too_high:' . $sentimentScore, null, $ticket->lastreply);
            $this->tagTicketIfEnabled($ticketId);
            return 'skipped';
        }

        // 7. Only-first-reply mode: check zero admin replies exist (excluding System/Automation)
        $onlyFirst = !empty($this->settings['autopilot_only_first_reply']);
        
        // Build list of ignored admin names (System + Autopilot identity itself)
        $ignoredAdminNames = ['System', 'system', 'Automation', 'Autopilot', 'sahdev', 'Sahdev'];
        $autopilotAdmin = Capsule::table('tbladmins')->where('id', $autopilotAdminId)->first();
        if ($autopilotAdmin) {
            $ignoredAdminNames[] = $autopilotAdmin->username;
            $displayName = trim($this->settings['autopilot_display_name'] ?? '');
            if (!$displayName) $displayName = trim(($autopilotAdmin->firstname ?? '') . ' ' . ($autopilotAdmin->lastname ?? ''));
            if ($displayName) $ignoredAdminNames[] = $displayName;
        }
        $ignoredAdminNames = array_unique(array_filter($ignoredAdminNames));

        $adminReplyCount = Capsule::table('tblticketreplies')
            ->where('tid', $ticketId)
            ->whereNotNull('admin')
            ->where('admin', '!=', '')
            ->whereNotIn('admin', $ignoredAdminNames)
            ->count();
 
        if ($onlyFirst && $adminReplyCount > 0) {
            $this->logAttempt($ticketId, 'skipped', 'has_admin_reply', null, $ticket->lastreply);
            return 'skipped';
        }
 
        // 8. How often Autopilot worked on this ticket (the limit is checked last, below)
        $attempts = $this->attempts($ticketId);
 
        // 9. Idempotency: has this exact lastreply already been replied to (or drafted)?
        $alreadyActioned = Capsule::table('tblsahdevcli_autopilot_log')
            ->where('ticket_id', $ticketId)
            ->where('ticket_lastreply_snapshot', $ticket->lastreply)
            ->where(function ($q) { $q->whereIn('ai_decision', ['replied', 'drafted'])->orWhere('skip_reason', 'settled'); })
            ->exists();
 
        if ($alreadyActioned) {
            // Not a skip — just already done, silent pass
            return 'skipped';
        }
 
        // 10. If there was a previous autopilot reply, check that the LAST reply to
        //     this ticket is from the client (ignoring automated system messages).
        if ($attempts > 0) {
            $lastNonSystemReply = Capsule::table('tblticketreplies')
                ->where('tid', $ticketId)
                ->whereNotIn('admin', $ignoredAdminNames) // Ignore System
                ->orderBy('id', 'desc')
                ->first();
 
            if ($lastNonSystemReply && !empty($lastNonSystemReply->admin)) {
                // A real human admin (not System) replied — hand off
                $this->logAttempt($ticketId, 'skipped', 'human_replied_after_autopilot', null, $ticket->lastreply);
                return 'skipped';
            }
        }

        // 11. Staff wrote last: the ticket waits for the customer, whatever its status is.
        $last = Capsule::table('tblticketreplies')->where('tid', $ticketId)->orderBy('id', 'desc')->get(['admin'])
            ->first(function ($r) use ($ignoredAdminNames) { return !in_array((string) $r->admin, $ignoredAdminNames, true); });
        if ($last && (string) $last->admin !== '') {
            $this->logAttempt($ticketId, 'skipped', 'staff_replied_last', null, $ticket->lastreply);
            return 'skipped';
        }

        $settled = $this->seemsSettled($ticketId);
        $noMore = "Sahdev has worked on this ticket {$attempts} times, the most your settings allow.";
        if (!$settled && $attempts >= $this->maxAttempts()) {
            return $this->handToStaff($ticketId, $ticket, $autopilotAdminId, $noMore);
        }

        // A colleague is writing a reply right now: WHMCS shows it on the ticket page, and Autopilot respects it.
        if ($this->colleagueIsReplying($ticketId, $autopilotAdminId)) {
            return 'waiting';
        }

        // --- All checks passed — generate and post the reply (or draft) ---

        $before = $this->ticketState($ticketId);
        if (!$this->pauseDone($ticketId, $ticket->lastreply, $before)) {
            return 'waiting';
        }

        $isDraftMode = !AutoResolve::maySend($this->settings, $ticketId); // Draft Mode, or the client did not choose it
        $this->showWorking($ticketId, $autopilotAdminId, true);
        $replyText = $settled ? $this->settledReply($ticketId, $ticket) : '';
        $settled = $replyText !== '';
        if (!$settled) { // something is open after all: the full look, within the limit
            if ($attempts >= $this->maxAttempts()) {
                return $this->handToStaff($ticketId, $ticket, $autopilotAdminId, $noMore);
            }
            $replyText = $this->generateReply($ticketId, $ticket, !$isDraftMode);
        }

        if ($this->refused !== '') {
            return $this->handToStaff($ticketId, $ticket, $autopilotAdminId, $this->refused);
        }
        if (empty(trim($replyText))) {
            $this->logAttempt($ticketId, 'skipped', 'empty_reply_generated', null, $ticket->lastreply);
            return 'skipped';
        }

        if (!$this->untouched($ticketId, $before, $this->ticketState($ticketId))) {
            $this->logAttempt($ticketId, 'skipped', 'changed_while_writing', null, $ticket->lastreply);
            return 'skipped';
        }

        $tokensUsed = $this->lastTokens;
        $isDraftMode = $isDraftMode || !AutoResolve::maySend($this->settings, $ticketId); // switched off meanwhile

        // One friendly word is enough: thanks for thanks, or an auto-responder, would go on forever.
        if ($settled && $this->lastWasSettled($ticketId)) {
            $this->logAttempt($ticketId, 'skipped', 'settled', null, $ticket->lastreply, $tokensUsed);
            $this->settleTicket($ticketId, !$isDraftMode);
            return 'skipped';
        }

        if ($isDraftMode || $this->problems) {
            // Draft Mode, or the reply did not pass its check: an internal admin note instead of a public reply
            $noteId = $this->postInternalNote($ticketId, $replyText, $autopilotAdminId);
            $this->logAttempt($ticketId, 'drafted', $this->lastHandover ? 'handover' : ($this->problems ? 'check_failed' : ($settled ? 'settled' : null)), $noteId, $ticket->lastreply, $tokensUsed);
            // Change ticket status to 'Reply-Drafting' so staff know a draft is waiting
            $this->setTicketStatus($ticketId, 'Reply-Drafting');
            $this->settleTicket($ticketId, false);
            return 'replied'; // Count as "processed" in cron summary
        }

        $replyId = $this->publish($ticketId, $replyText, $autopilotAdminId);
        $this->logAttempt($ticketId, 'replied', $this->lastHandover ? 'handover' : ($settled ? 'settled' : null), $replyId, $ticket->lastreply, $tokensUsed);
        $this->settleTicket($ticketId, true);

        return 'replied';
    }

    /**
     * 6.10.61: the insights AI read the client's newest message and found nothing open in the ticket. WHMCS's own automatic
     * replies after that message change nothing about it.
     */
    private function seemsSettled(int $ticketId): bool
    {
        $row = Capsule::table('tblsahdevcli_sentiment')->where('ticket_id', $ticketId)->first();
        if ((string) ($row->autopilot_route ?? '') !== 'settled') {
            return false;
        }
        $last = Capsule::table('tblticketreplies')->where('tid', $ticketId)
            ->where(function ($q) { $q->whereNull('admin')->orWhereNotIn('admin', ['System', 'system', 'Automation']); })->orderBy('id', 'desc')->first();

        // Without a reply of the client there was nothing to settle.
        return $last && (string) $last->admin === '' && (string) $last->date <= (string) $row->ticket_last_reply_at;
    }

    /** The last thing Autopilot wrote here was already such a short answer. */
    private function lastWasSettled(int $ticketId): bool
    {
        $last = Capsule::table('tblsahdevcli_autopilot_log')->where('ticket_id', $ticketId)->whereIn('ai_decision', ['replied', 'drafted'])->orderBy('id', 'desc')->first();

        return $last && (string) $last->skip_reason === 'settled';
    }

    /** One short friendly answer, without looks at the account. '' when the writer sees something open (or fails): the ticket then gets the full look. */
    private function settledReply(int $ticketId, $ticket): string
    {
        $this->startReply();
        try {
            $scrubPII = !empty($this->settings['compliance_mode']) || !empty($this->settings['pii_scrub_enabled']);
            $context = (new TicketDataExtractor($ticketId, (int) ($this->settings['autopilot_admin_id'] ?? 0)))->getContext($scrubPII, false);
            $cloud = Cloud\CloudProvider::required($this->settings);
            $cloud->forTicket($ticketId, ''); // not an attempt
            $result = $cloud->autopilot(Cloud\CloudProvider::context($context + ['tools_output' => '']), (string) ($this->settings['autopilot_tone'] ?? 'Friendly'),
                max(1024, (int) ($this->settings['max_tokens_fallback'] ?? 2048)), 'settled');
            $this->lastTokens = (int) ($result['tokens_used'] ?? 0);

            return ($result['settled'] ?? false) === true ? trim((string) ($result['reply'] ?? '')) : '';
        } catch (\Throwable $e) {
            ModuleLogger::log('warning', 'Autopilot.Settled', 'No short answer, the ticket gets a full look: ' . $e->getMessage(), $ticketId);

            return '';
        }
    }

    /** Nothing of the ticket before stays in the next one. */
    private function startReply(): void
    {
        $this->lastTokens = 0;
        $this->lastHandover = false;
        $this->problems = [];
        $this->abuse = '';
        $this->refused = '';
        $this->steps = [];
        $this->detail = [];
    }

    // -------------------------------------------------------------------------
    // AI reply generation
    // -------------------------------------------------------------------------

    private function generateReply(int $ticketId, $ticket, bool $live = false, string $changes = ''): string
    {
        $autopilotAdminId = (int) ($this->settings['autopilot_admin_id'] ?? 0);
        $extractor = new TicketDataExtractor($ticketId, $autopilotAdminId);
        // Respect PII scrubbing settings — same logic as AIController.php
        $scrubPII = !empty($this->settings['compliance_mode']) || !empty($this->settings['pii_scrub_enabled']);
        $context = $extractor->getContext($scrubPII, false);

        $toolsContext = '';
        if (class_exists('\SahdevCloud\Modules\ToolsExecution\ToolsExecutionService')) {
            // PROACTIVE DIAGNOSTICS: Ensure tools have run for this ticket's current state
            try {
                \SahdevCloud\Modules\ToolsExecution\ToolsExecutionService::runTicket($ticketId, 0, $this->forcedBypassSafety, ['automatic' => true]);
                ModuleLogger::debug('Autopilot.DataFetch.Tools', "Proactively triggered diagnostic tools for ticket #{$ticketId}", $ticketId);
            } catch (\Throwable $e) {
                ModuleLogger::debug('Autopilot.DataFetch.Tools', "Tools execution skipped/failed: " . $e->getMessage(), $ticketId);
            }
            $toolsContext = \SahdevCloud\Modules\ToolsExecution\ToolsExecutionService::buildPromptContextBlock($ticketId);
        }
        $context['tools_output'] = $toolsContext;

        $tone = $this->settings['autopilot_tone'] ?? 'Friendly';

        // The Autopilot prompt, route ('autopilot' task) and model call run on Sahdev Cloud.
        $this->startReply();
        $canChange = $live && in_array(AccountProposals::level('mcp'), ['pin', 'pin_staff'], true);
        $agent = !empty($this->settings['autopilot_agent']);
        try {
            $cloud = Cloud\CloudProvider::required($this->settings);
            $cloud->forTicket($ticketId, $this->byStaff ? '' : bin2hex(random_bytes(8)));
            if ($agent) {
                $found = TicketAgent::investigate($cloud, $ticketId, (int) $ticket->userid, $context, $scrubPII,
                    $canChange, $changes);
                $this->steps = $found['steps'] ?? [];
                $this->detail = $found['detail'] ?? [];
                $this->abuse = (string) ($found['abuse'] ?? '');
                $this->lastTokens += $found['tokens'];
                $context['tools_output'] = trim($toolsContext . "\n\n" . $found['evidence']);
            }
            $sent = Cloud\CloudProvider::context($context);
            $result = $cloud->autopilot($sent, (string) $tone, max(1024, (int) ($this->settings['max_tokens_fallback'] ?? 2048)), $this->insightsRoute($ticketId, $ticket->lastreply), $agent && $canChange);
            $this->lastTokens += (int) ($result['tokens_used'] ?? 0);
            $this->lastHandover = !empty($result['handover']);
            $reply = trim((string) ($result['reply'] ?? ''));
            if ($this->lastHandover) {
                $this->steps = []; // staff take over, the client is asked nothing
            }
            if ($agent && $reply !== '' && !$this->lastHandover) {
                $seen = TicketAgent::problems($cloud, $sent, $reply);
                $this->lastTokens += $seen['tokens'];
                $this->problems = $seen['problems'];
                $this->detail += ['reply_problems' => $seen['problems']];
            }
            // Cloud left out or replaced a sentence: staff get all of what the AI wrote, with what to check. Never sent by itself.
            $original = trim((string) ($result['original'] ?? ''));
            if ($original !== '') {
                $reply = $original;
                $flags = array_map('strval', (array) ($result['problems'] ?? [])) ?: ['Sahdev held this reply back.'];
                $this->problems = array_merge($this->problems, $flags);
                $this->detail['reply_problems'] = $this->problems;
                // logPayload: log() cuts at 2000 bytes, and this is the record of what was written.
                ModuleLogger::logPayload('Autopilot.Flagged', FixAgent::redact("Held for staff:\n- " . implode("\n- ", $flags) . "\n\nThe whole reply:\n" . $original), $ticketId);
            }
            if ($this->abuse !== '') {
                $this->problems[] = 'Possible misuse of Sahdev, see the note for senior staff.'; // never sent by itself
            }

            return $reply;
        } catch (\Exception $e) {
            $this->refused = isset($cloud) ? $cloud->ticketLimit : '';
            ModuleLogger::error('Autopilot.generateReply', $e->getMessage(), $ticketId);

            return '';
        }
    }

    /** What the look found, for the staff member who takes the draft. Before the draft: only the newest note can be sent as one (AutopilotDrafts::current). */
    private function noteFindings(int $ticketId, string $admin): void
    {
        $found = trim((string) ($this->detail['findings'] ?? ''));
        if ($found === '') {
            return;
        }
        try {
            localAPI('AddTicketNote', ['ticketid' => $ticketId, 'markdown' => true,
                'message' => "[Sahdev Autopilot] What Sahdev found, for staff only:\n\n" . mb_strimwidth(FixAgent::redact($found), 0, 4000, '…')], $admin);
        } catch (\Throwable $e) {
            ModuleLogger::log('warning', 'Autopilot.Findings', 'Could not note the findings: ' . $e->getMessage(), $ticketId);
        }
    }

    /** A reply that did not pass its check: the reasons in a note of their own, posted before the draft so the draft stays the newest note and ready to send, and the staff tag. */
    private function noteProblems(int $ticketId, int $adminId): void
    {
        if (!$this->problems) {
            return;
        }
        try {
            WhmcsTicketTagHelper::addTagIfMissing($ticketId, WhmcsTicketTagHelper::NEEDS_HUMAN_TAG);
            $admin = (string) Capsule::table('tbladmins')->where('id', $adminId)->value('username');
            localAPI('AddTicketNote', ['ticketid' => $ticketId, 'markdown' => true,
                'message' => "[Sahdev Autopilot] Check this draft before you send it. The automatic check found:\n\n- " . implode("\n- ", $this->problems)], $admin);
        } catch (\Throwable $e) {
            ModuleLogger::log('warning', 'Autopilot.Check', 'Could not note the check result: ' . $e->getMessage(), $ticketId);
        }
    }

    /** Someone tried to make Sahdev break its rules, or it looks like it: a private note, a tag, and an alert to the Full Administrators. */
    private function warnSeniors(int $ticketId, string $admin): void
    {
        if ($this->abuse === '') {
            return;
        }
        ModuleLogger::log('warning', 'Autopilot.Misuse', 'Possible misuse of Sahdev: ' . $this->abuse, $ticketId);
        WhmcsTicketTagHelper::addTagIfMissing($ticketId, 'possible-misuse');
        localAPI('AddTicketNote', ['ticketid' => $ticketId, 'markdown' => true, 'message' => "[Sahdev] For senior staff: possible misuse of Sahdev\n\n" . $this->abuse
            . "\n\nSahdev did not do what the text asks. The reply above was not sent, and no change was offered to the client.\n\n"
            . '- **An attempt:** decide how to answer, and check who could write that text. A text inside a website file can also mean that the website was hacked.' . "\n"
            . '- **A mistake:** correct the draft if needed and send it.'], $admin);
        $tid = (string) Capsule::table('tbltickets')->where('id', $ticketId)->value('tid');
        self::alertSeniors("Possible misuse of Sahdev on #{$tid}", 'The reply is on hold. Please read the private note.',
            ['event_type' => 'ticket', 'ticket_id' => (string) $ticketId, 'tid' => $tid, 'action_type' => 'misuse', 'click_action' => 'FLUTTER_NOTIFICATION_CLICK']);
    }

    /** A phone alert to every active Full Administrator. */
    public static function alertSeniors(string $title, string $body, array $data): void
    {
        require_once __DIR__ . '/FirebasePushService.php';
        $alert = self::$alert ?: [FirebasePushService::class, 'sendToAdmin'];
        foreach (Capsule::table('tbladmins')->where('roleid', 1)->where('disabled', 0)->pluck('id')->all() as $senior) {
            $alert((int) $senior, $title, $body, $data, 'sahdev_tickets_channel');
        }
    }

    /** A ticket Sahdev opened because it could not go on (the AI assistant page): the handover status and the staff tag, as Autopilot sets them. */
    public static function escalateNew(int $ticketId): void
    {
        (new self(AutoResolve::settings()))->escalate($ticketId, false);
    }

    // -------------------------------------------------------------------------
    // WHMCS API — post reply
    // -------------------------------------------------------------------------

    /** The reply as the client gets it: with the change that waits for their approval, and the signature. */
    private function publish(int $ticketId, string $replyText, int $adminId): ?int
    {
        $offer = $this->steps ? AccountProposals::offerSteps($ticketId, $this->steps, $adminId) : ['id' => 0, 'text' => ''];
        $signature = $this->getAdminSignature($adminId);
        try {
            $id = $this->postReply($ticketId, $replyText . ($this->footer !== '' ? "\n\n" . $this->footer : '') . ($offer['id'] ? "\n\n" . $offer['text'] : '')
                . ($signature ? "\n\n" . $signature : ''), $adminId);
        } catch (\Throwable $e) {
            if ($offer['id']) {
                AccountProposals::dropOffer($offer['id'], 'The reply with the offer could not be posted.');
            }
            throw $e;
        }
        $this->sentText = $replyText;
        if ($offer['id']) {
            ChangeHistory::said($offer['id'], 'said_before', $replyText);
            ChangeHistory::keep('look', $offer['id'], 0, $this->detail);
        }

        return $id;
    }

    /** 6.10.34: a short message to the client under Autopilot's name (the answer to a PIN). */
    public static function say(int $ticketId, string $text): bool
    {
        try {
            $settings = (array) Capsule::table('tblsahdevcli_settings')->first();

            return (new self($settings))->postReply($ticketId, $text, (int) ($settings['autopilot_admin_id'] ?? 0)) !== null;
        } catch (\Throwable $e) {
            ModuleLogger::error('Autopilot.Say', $e->getMessage(), $ticketId);

            return false;
        }
    }

    /** 6.10.34: after a change the client approved: look whether it helped and tell them. False when no reply went out. */
    public static function reportChange($row, array $r): bool
    {
        if ((int) $row->ticket_id <= 0) {
            return false;
        }
        try {
            $lines = [];
            foreach ((array) ($r['steps'] ?? []) as $s) {
                $lines[] = '- ' . $s['name'] . ': ' . (!empty($s['ok']) ? 'done. ' : 'NOT done. ') . $s['note'];
            }
            if (!$lines) {
                return false;
            }
            $lines[] = '- The exact link to this change, with its undo, is added below the reply by itself. Do not write where to see or undo it, and give no steps to edit files by hand.';
            $autopilot = new self((array) Capsule::table('tblsahdevcli_settings')->first());
            $autopilot->footer = AccountProposals::historyText((int) $row->id);
            $sent = !empty($autopilot->runForceTicket((int) $row->ticket_id, true, true, implode("\n", $lines))['sent']);
            ChangeHistory::keep('check', (int) $row->id, 0, $autopilot->detail);
            if ($sent) {
                ChangeHistory::said((int) $row->id, 'said_after', $autopilot->sentText);
            }

            return $sent;
        } catch (\Throwable $e) {
            ModuleLogger::error('Autopilot.Report', $e->getMessage(), (int) $row->ticket_id);

            return false;
        }
    }

    private function postReply(int $ticketId, string $replyText, int $adminId): ?int
    {
        // Fetch full admin row — WHMCS AddTicketReply requires name + email even for admin replies
        $admin = Capsule::table('tbladmins')->where('id', $adminId)->first();
        if (!$admin) {
            throw new \Exception("Autopilot admin (ID: {$adminId}) not found.");
        }

        $adminName = trim($admin->firstname . ' ' . $admin->lastname) ?: $admin->username;

        // Fetch clientid from the ticket (needed for proper reply association)
        $ticketClientId = Capsule::table('tbltickets')
            ->where('id', $ticketId)
            ->value('userid');

        $apiParams = [
            'ticketid'      => $ticketId,
            'message'       => $replyText,
            // 6.9.25: the full name, as on replies typed on the ticket page (WHMCS keeps this text on the reply).
            'adminusername' => $adminName,
            'markdown'      => true,
        ];

        $result = localAPI('AddTicketReply', $apiParams, $admin->username);

        if (($result['result'] ?? '') !== 'success') {
            $err = $result['message'] ?? json_encode($result);
            throw new \Exception("WHMCS localAPI AddTicketReply failed: {$err}");
        }

        // --- STEP 2: FIND AND FIX THE IDENTITY (HARDCODE OVERRIDE) ---
        $replyRow = Capsule::table('tblticketreplies')
            ->where('tid', $ticketId)
            ->whereIn('admin', [$admin->username, $adminName])
            ->orderBy('id', 'desc')
            ->first();

        if ($replyRow) {
            // IDENTITY SYNC: WHMCS often leaves the 'name' column blank for staff.
            // We automatically patch it using the Profile Names (First + Last) or the optional override.
            $displayName = trim($this->settings['autopilot_display_name'] ?? '');
            
            if (!$displayName) {
                $displayName = trim(($admin->firstname ?? '') . ' ' . ($admin->lastname ?? ''));
            }

            // Fallback to username only if everything else is empty
            if (!$displayName) {
                $displayName = $admin->username;
            }

            Capsule::table('tblticketreplies')
                ->where('id', $replyRow->id)
                ->update([
                    'name'  => '', // Human staff typically have a blank 'name' column in your DB
                    'admin' => $displayName // YOUR DB uses the Full Name in the 'admin' column
                ]);
                
            ModuleLogger::log('debug', 'Autopilot.Identity.Sync', "Aligned reply identity to Human Pattern: '{$displayName}'", $ticketId);

            StaffStats::bump('autopilot_reply'); // time saved this month
            return (int) $replyRow->id;
        }

        return null;
    }


    // -------------------------------------------------------------------------
    // Admin signature
    // -------------------------------------------------------------------------

    /**
     * Post a private internal admin note (Draft Mode).
     *
     * Uses WHMCS localAPI AddTicketNote with 'message' parameter (confirmed from
     * official WHMCS API docs: https://developers.whmcs.com/api-reference/addticketnote/)
     * Notes are stored in tblticketnotes, NOT tblticketreplies.
     */
    private function postInternalNote(int $ticketId, string $replyText, int $adminId): ?int
    {
        $admin = Capsule::table('tbladmins')->where('id', $adminId)->first();
        if (!$admin) {
            throw new \Exception("Autopilot admin (ID: {$adminId}) not found.");
        }

        $displayName = trim($this->settings['autopilot_display_name'] ?? '');
        if (!$displayName) {
            $displayName = trim(($admin->firstname ?? '') . ' ' . ($admin->lastname ?? ''));
        }
        if (!$displayName) {
            $displayName = $admin->username;
        }

        $this->noteFindings($ticketId, (string) $admin->username);
        $this->noteProblems($ticketId, $adminId); // before the draft: only the newest note can be sent (AutopilotDrafts::current)
        $draftPrefix = AutopilotDrafts::PREFIX;
        $noteText    = $draftPrefix . $replyText;

        // WHMCS AddTicketNote: 'message' is the correct content parameter (not 'note')
        $result = localAPI('AddTicketNote', [
            'ticketid' => $ticketId,
            'message'  => $noteText,
            'markdown' => true,
        ], $admin->username);

        if (($result['result'] ?? '') !== 'success') {
            $err = $result['message'] ?? json_encode($result);
            throw new \Exception("WHMCS AddTicketNote failed: {$err}");
        }

        // Retrieve the note ID from tblticketnotes (WHMCS notes table, column ticketid, as AutopilotDrafts reads it)
        $noteId = null;
        try {
            $noteRow = Capsule::table('tblticketnotes')
                ->where('ticketid', $ticketId)
                ->orderBy('id', 'desc')
                ->first();
            $noteId = $noteRow ? (int) $noteRow->id : null;
        } catch (\Throwable $e) {
            // the note id is only for the log row — non-fatal
        }

        ModuleLogger::log('debug', 'Autopilot.DraftMode', "Posted draft note to ticket #{$ticketId}", $ticketId);
        try {
            require_once __DIR__ . '/FirebasePushService.php';
            FirebasePushService::sendDraftAlert($ticketId); // Phase 6: Send draft from the staff app's notification
        } catch (\Throwable $e) {
            // A push problem never fails the draft.
        }
        if ($this->problems) {
            // After the draft and its push, as before: a reply held for possible misuse is not sent from the push, staff open the ticket first.
            try {
                $this->warnSeniors($ticketId, (string) $admin->username);
            } catch (\Throwable $e) {
                ModuleLogger::log('warning', 'Autopilot.Check', 'Could not note the check result: ' . $e->getMessage(), $ticketId);
            }
        }

        StaffStats::bump('autopilot_draft'); // time saved this month
        return $noteId;
    }

    /**
     * Set a ticket's status. Only sets if the status exists in tblticketstatuses.
     * Guards against tickets disappearing due to unknown statuses.
     */
    private function setTicketStatus(int $ticketId, string $status): bool
    {
        try {
            // Only set status if it's registered in WHMCS — prevents tickets disappearing
            $exists = Capsule::table('tblticketstatuses')->where('title', $status)->exists();
            if (!$exists) {
                ModuleLogger::log('warning', 'Autopilot.StatusChange', "Status '{$status}' not found in tblticketstatuses — skipping status update for ticket #{$ticketId}", $ticketId);
                return false;
            }
            Capsule::table('tbltickets')->where('id', $ticketId)->update(['status' => $status]);
            ModuleLogger::log('debug', 'Autopilot.StatusChange', "Ticket #{$ticketId} status set to '{$status}'", $ticketId);
            return true;
        } catch (\Throwable $e) {
            ModuleLogger::log('warning', 'Autopilot.StatusChange', "Failed to set status: " . $e->getMessage(), $ticketId);
            return false;
        }
    }


    private function getAdminSignature(int $adminId): string
    {
        $raw = Capsule::table('tbladmins')->where('id', $adminId)->value('signature');
        return $raw ? trim(strip_tags($raw, '<br><p><a><b><strong><i><em>')) : '';
    }

    // -------------------------------------------------------------------------
    // Eligibility helpers
    // -------------------------------------------------------------------------

    private function isDepartmentBlocked(int $deptId): bool
    {
        $blocked = $this->parseIntList($this->settings['autopilot_blocked_depts'] ?? '');
        return !empty($blocked) && in_array($deptId, $blocked, true);
    }

    private function isDepartmentAllowed(int $deptId): bool
    {
        $allowed = $this->parseIntList($this->settings['autopilot_allowed_depts'] ?? '');
        if (empty($allowed)) return true; // empty = all allowed
        return in_array($deptId, $allowed, true);
    }

    private function isBlockedByKeyword(string $subject): bool
    {
        $raw = $this->settings['autopilot_blocked_topics'] ?? '';
        if (empty($raw)) return false;

        $keywords = array_filter(array_map('trim', explode(',', strtolower($raw))));
        $subjectLower = strtolower($subject);

        foreach ($keywords as $kw) {
            if ($kw !== '' && strpos($subjectLower, $kw) !== false) {
                return true;
            }
        }
        return false;
    }

    private function parseIntList(string $raw): array
    {
        if (empty($raw)) return [];
        return array_values(array_filter(array_map('intval', explode(',', $raw))));
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    /**
     * A human-like pause before replying, without holding cron (it used to sleep() up to 15 minutes per
     * ticket while every other ticket waited). The first pass logs a 'waiting' row with the due time and
     * the ticket's state; a later run replies once due. Anyone acting on the ticket meanwhile changes the
     * state, which starts a new pause.
     */
    private function pauseDone(int $ticketId, $lastreply, string $state): bool
    {
        $min = max(0, (int) ($this->settings['autopilot_delay_min_sec'] ?? 180));
        $max = max($min, (int) ($this->settings['autopilot_delay_max_sec'] ?? 900));
        if ($max <= 0) return true;
        $row = Capsule::table('tblsahdevcli_autopilot_log')->where('ticket_id', $ticketId)->where('ai_decision', 'waiting')
            ->orderBy('id', 'desc')->first();
        $parts = $row ? explode('|', (string) $row->skip_reason, 2) : []; // "due:<unix>|<state>"
        if (count($parts) === 2 && strpos($parts[0], 'due:') === 0 && $this->untouched($ticketId, $parts[1], $state)) {
            return time() >= (int) substr($parts[0], 4);
        }
        $this->logAttempt($ticketId, 'waiting', 'due:' . (time() + rand($min, $max)) . '|' . $state, null, $lastreply);
        return false;
    }

    /** Changes when someone replies to the ticket or moves it to another status. WHMCS's own automatic replies do not count. */
    private function ticketState(int $ticketId): string
    {
        return Capsule::table('tbltickets')->where('id', $ticketId)->value('status')
            . '|' . Capsule::table('tblticketreplies')->where('tid', $ticketId)
                ->where(function ($q) { $q->whereNull('admin')->orWhereNotIn('admin', ['System', 'system', 'Automation']); })->max('id');
    }

    /** Nobody acted between two states: they are the same, or only an escalation rule of this WHMCS moved the ticket on. */
    private function untouched(int $ticketId, string $before, string $now): bool
    {
        if ($before === $now) return true;
        $cut = strrpos($before, '|');
        $status = substr($now, 0, (int) strrpos($now, '|'));

        return substr($before, (int) $cut) === substr($now, strlen($status)) // the same last reply
            && !in_array($status, self::OPEN_STATUSES, true) // a colleague who takes a ticket uses these
            && in_array($status, self::openStatuses($this->settings), true)
            && in_array($status, self::ruleTargets([substr($before, 0, (int) $cut)]), true)
            && !$this->movedByColleague($ticketId, $status);
    }

    /** The insights decision, only when insights saw the latest message. */
    private function insightsRoute(int $ticketId, $lastreply): ?string
    {
        $row = Capsule::table('tblsahdevcli_sentiment')->where('ticket_id', $ticketId)->first();
        $route = (string) ($row->autopilot_route ?? '');

        return in_array($route, ['guide', 'human'], true) && (string) $row->ticket_last_reply_at === (string) $lastreply ? $route : null;
    }

    /** The client wrote after the message the insights scores were made for. */
    private function scoresAreOld(int $ticketId, $sentiment): bool
    {
        return Capsule::table('tblticketreplies')->where('tid', $ticketId)
            ->where(function ($q) { $q->whereNull('admin')->orWhere('admin', ''); })
            ->where('date', '>', (string) ($sentiment->ticket_last_reply_at ?? ''))->exists();
    }

    private function isHandedOver(int $ticketId): bool
    {
        // A run that staff started (counted 0) is a test, not one of the ticket's attempts: it hands nothing over.
        $q = Capsule::table('tblsahdevcli_autopilot_log')->where('ticket_id', $ticketId)->whereIn('skip_reason', ['handover', 'limit_reached'])->where('counted', 1);
        $again = AutoResolve::reopenedAt($ticketId); // staff gave the ticket back

        return ($again === '' ? $q : $q->where('created_at', '>', $again))->exists();
    }

    /**
     * Statuses an admin may pick on the Autopilot page. After an ordinary reply: not the ones Autopilot itself
     * answers, or it would look at its own reply again. After a handover: not the ones that hide the ticket.
     */
    public static function selectableStatuses(string $setting): array
    {
        $never = $setting === 'autopilot_status_reply'
            ? array_merge(self::OPEN_STATUSES, array_keys(self::savedStatuses(null), true, true), ['Answered', 'Closed', 'Reply-Drafting'])
            : ['Answered', 'Closed', 'Reply-Drafting', self::SOLVED];
        $out = [];
        foreach (Capsule::table('tblticketstatuses')->orderBy('sortorder')->get() as $row) {
            if (!in_array((string) $row->title, $never, true)) {
                $out[(string) $row->title] = !empty($row->showawaiting);
            }
        }

        return $out;
    }

    /**
     * The statuses Autopilot answers: WHMCS's own open ones, those this WHMCS itself uses for tickets that wait
     * for an answer, and what an admin changed on the Autopilot page.
     */
    public static function openStatuses(?array $settings = null): array
    {
        $saved = self::savedStatuses($settings);
        $auto = array_diff(self::automaticStatuses($settings), array_keys($saved, false, true));

        return array_values(array_unique(array_merge(self::OPEN_STATUSES, $auto, array_diff(array_keys($saved, true, true), self::NEVER_ANSWERED))));
    }

    /**
     * Read from this WHMCS, no names in code: a status counts when WHMCS shows it under "Awaiting Reply", or when an
     * escalation rule moves waiting tickets to it. Not the statuses that Autopilot itself gives a ticket.
     */
    public static function automaticStatuses(?array $settings = null): array
    {
        try {
            $own = $settings ?? (array) Capsule::table('tblsahdevcli_settings')->first();
            $never = array_merge(self::OPEN_STATUSES, self::NEVER_ANSWERED, [(string) ($own['autopilot_status_handover'] ?? '') ?: self::ESCALATED, (string) ($own['autopilot_status_reply'] ?? '')]);
            $rows = Capsule::table('tblticketstatuses')->orderBy('sortorder')->get();
        } catch (\Throwable $e) {
            return []; // the built-in statuses still work
        }
        $waiting = self::OPEN_STATUSES;
        foreach ($rows as $row) {
            if (!empty($row->showawaiting)) $waiting[] = (string) $row->title;
        }
        $byRule = self::ruleTargets($waiting);
        $out = [];
        foreach ($rows as $row) {
            $title = (string) $row->title;
            if (!in_array($title, $never, true) && (in_array($title, $waiting, true) || (!empty($row->showactive) && in_array($title, $byRule, true)))) $out[] = $title;
        }

        return $out;
    }

    /** The statuses to which this WHMCS's escalation rules move tickets that are in one of $from. */
    private static function ruleTargets(array $from): array
    {
        $out = [];
        try {
            foreach (Capsule::table('tblticketescalations')->get(['statuses', 'newstatus']) as $rule) {
                if (array_intersect(array_map('trim', explode(',', (string) $rule->statuses)), $from)) $out[] = (string) $rule->newstatus;
            }
        } catch (\Throwable $e) {
            // no rules to read: the "Awaiting Reply" mark decides alone
        }

        return $out;
    }

    /** What an admin set by hand, as status => answer it or not. 6.10.23 saved a plain list of the added ones. */
    private static function savedStatuses(?array $settings): array
    {
        try {
            $raw = $settings === null || !array_key_exists('autopilot_statuses', $settings)
                ? Capsule::table('tblsahdevcli_settings')->value('autopilot_statuses') : $settings['autopilot_statuses'];
        } catch (\Throwable $e) {
            $raw = null; // column not added yet
        }
        $out = [];
        foreach ((array) json_decode((string) $raw, true) as $key => $value) {
            if (is_string($value)) $out[$value] = true;
            elseif (is_bool($value)) $out[(string) $key] = $value;
        }

        return $out;
    }

    /** The value to save for the ticked boxes: only what differs from the automatic choice, so a new rule or status still counts. */
    public static function statusesToSave(array $settings, array $ticked): ?string
    {
        $auto = self::automaticStatuses($settings);
        $out = [];
        foreach (array_keys(self::statusChoices($settings)) as $title) {
            $on = in_array((string) $title, $ticked, true);
            if ($on !== in_array((string) $title, $auto, true)) $out[(string) $title] = $on;
        }

        return $out ? json_encode($out) : null;
    }

    /** WHMCS writes "Status changed to X (by Name)" for a person and nothing like it for an escalation rule. */
    private function movedByColleague(int $ticketId, string $status): bool
    {
        // A status an admin ticked against the automatic choice is meant for Autopilot, whoever moves tickets there.
        if (in_array($status, self::OPEN_STATUSES, true) || (self::savedStatuses($this->settings)[$status] ?? false)) return false;
        try {
            $moved = Capsule::table('tblticketlog')->where('tid', $ticketId)->orderBy('id', 'desc')->limit(100)->get(['date', 'action'])
                ->first(function ($r) use ($status) { return strpos((string) $r->action, "Status changed to {$status} (by ") === 0; });
            if (!$moved) return false;
            $asked = Capsule::table('tblticketreplies')->where('tid', $ticketId)->where(function ($q) { $q->whereNull('admin')->orWhere('admin', ''); })->max('date')
                ?: Capsule::table('tbltickets')->where('id', $ticketId)->value('date');

            return (string) $moved->date >= (string) $asked; // moved after the customer's last message
        } catch (\Throwable $e) {
            return false; // no ticket log to read
        }
    }

    /** WHMCS statuses an admin may add: true for the chosen ones. Not those that Autopilot itself gives a ticket. */
    public static function statusChoices(array $settings): array
    {
        $never = array_merge(self::OPEN_STATUSES, self::NEVER_ANSWERED, array_filter([(string) ($settings['autopilot_status_handover'] ?? ''), (string) ($settings['autopilot_status_reply'] ?? '')]));
        $chosen = self::openStatuses($settings);
        $out = [];
        foreach (Capsule::table('tblticketstatuses')->orderBy('sortorder')->pluck('title')->all() as $title) {
            if (!in_array((string) $title, $never, true)) $out[(string) $title] = in_array((string) $title, $chosen, true);
        }

        return $out;
    }

    /**
     * A ticket that was waiting for its reply and then moved to a status Autopilot does not answer (a WHMCS escalation
     * rule, a colleague) used to vanish without a word: say in the log where it went.
     */
    private function noteLeftTickets(): void
    {
        try {
            $last = Capsule::table('tblsahdevcli_autopilot_log')->where('created_at', '>=', Carbon::now()->subDay())
                ->selectRaw('MAX(id) as id')->groupBy('ticket_id')->pluck('id')->all();
            $rows = Capsule::table('tblsahdevcli_autopilot_log as l')->join('tbltickets as t', 't.id', '=', 'l.ticket_id')
                ->whereIn('l.id', $last)->where('l.ai_decision', 'waiting')->whereNotIn('t.status', self::openStatuses($this->settings))
                ->get(['t.id', 't.status', 't.lastreply']);
            foreach ($rows as $t) {
                $this->logAttempt((int) $t->id, 'skipped', 'status_left:' . $t->status, null, $t->lastreply);
            }
        } catch (\Throwable $e) {
            ModuleLogger::log('warning', 'Autopilot.LeftTickets', $e->getMessage());
        }
    }

    /** The log's reason in words staff understand. */
    public static function reasonText(string $decision, ?string $reason): string
    {
        $reason = (string) $reason;
        if ($decision === 'waiting' && preg_match('/^due:(\d+)/', $reason, $m)) {
            return 'Replies after ' . date('Y-m-d H:i', (int) $m[1]) . ' if nobody acts first';
        }
        if (strpos($reason, 'status_left:') === 0) {
            $status = substr($reason, 12);

            return $status === 'Answered' || $status === 'Closed' ? 'Your team handled it first (' . $status . ')'
                : 'Moved to "' . $status . '", a status Autopilot does not answer. Tick it under "Tickets Autopilot answers" if it should.';
        }
        $words = ['status_by_colleague' => 'A colleague moved this ticket to its status', 'staff_replied_last' => 'Your team wrote last; waiting for the customer', 'has_admin_reply' => 'Your team already replied',
            'dept_not_in_allowlist' => 'This department is not chosen for Autopilot', 'dept_blocked' => 'This department is blocked for Autopilot',
            'handover' => 'Handed over to your team', 'settled' => 'Nothing left to do: a short friendly answer is enough', 'limit_reached' => 'Limit for this ticket reached: your team takes over', 'check_failed' => 'Held for your team: the reply did not pass the check'];

        return $words[$reason] ?? ($reason === '' ? '—' : $reason);
    }

    /** The saved choice, or '' when it is empty or (set in Cloud, or deleted since) not one an admin may pick. */
    private function chosenStatus(string $setting): string
    {
        $status = trim((string) ($this->settings[$setting] ?? ''));
        try {
            if ($status !== '' && !array_key_exists($status, self::selectableStatuses($setting))) {
                ModuleLogger::log('warning', 'Autopilot.StatusChange', "Status '{$status}' ({$setting}) cannot be used: it does not exist in WHMCS or is not allowed here. The default is used.");
                return '';
            }
        } catch (\Throwable $e) {
            return '';
        }

        return $status;
    }

    /** After a reply or draft: the admin's chosen status, and for a handover the staff tag whatever "Tag skipped tickets" says. */
    private function settleTicket(int $ticketId, bool $live): void
    {
        // Staff must act: Autopilot handed over, someone tried to misuse it, or a reply meant for the client was held back.
        $held = $this->problems && AutoResolve::maySend($this->settings, $ticketId);
        if (!$this->lastHandover && $this->abuse === '' && !$held) {
            if ($live) {
                $this->setTicketStatus($ticketId, $this->chosenStatus('autopilot_status_reply') ?: self::SOLVED); // without it WHMCS leaves "Answered"
            }
            return;
        }
        $this->escalate($ticketId, $live);
    }

    private function escalate(int $ticketId, bool $live): void
    {
        try {
            WhmcsTicketTagHelper::addTagIfMissing($ticketId, WhmcsTicketTagHelper::NEEDS_HUMAN_TAG);
        } catch (\Throwable $e) {
            ModuleLogger::log('warning', 'Autopilot.Handover', 'Could not tag the ticket: ' . $e->getMessage(), $ticketId);
        }
        $status = $this->chosenStatus('autopilot_status_handover') ?: (Capsule::table('tblticketstatuses')->where('title', self::ESCALATED)->exists() ? self::ESCALATED : '');
        if ($status !== '' && $this->setTicketStatus($ticketId, $status)) {
            return;
        }
        if ($live) {
            $this->setTicketStatus($ticketId, 'Customer-Reply'); // a staff reply made it "Answered", which hides it from the queue
        }
    }

    // ------------------------------------------------------------------ attempts

    private function maxAttempts(): int
    {
        return max(1, min(10, (int) ($this->settings['autopilot_max_replies'] ?? self::ATTEMPTS)));
    }

    /** Replies and drafts Autopilot made by itself in this ticket. */
    public static function attempts(int $ticketId): int
    {
        return Capsule::table('tblsahdevcli_autopilot_log')->where('ticket_id', $ticketId)->whereIn('ai_decision', ['replied', 'drafted'])->where('counted', 1)
            ->where(function ($q) { $q->whereNull('skip_reason')->orWhere('skip_reason', '!=', 'manual_test'); })->count();
    }

    /** No further attempt at this ticket: staff get it with the reason, and outside Draft Mode the client is told. No AI is asked. */
    private function handToStaff(int $ticketId, $ticket, int $adminId, string $why): string
    {
        // First the record: without it the client would get this message again on every cron run.
        $this->logAttempt($ticketId, 'skipped', 'limit_reached', null, $ticket->lastreply);
        if (!$this->isHandedOver($ticketId)) {
            return 'skipped';
        }
        $live = AutoResolve::maySend($this->settings, $ticketId);
        $this->steps = [];
        try {
            if ($live) {
                $name = trim((string) strtok(trim((string) $ticket->name), ' '));
                $this->publish($ticketId, 'Hello' . ($name !== '' ? ' ' . $name : '') . ",\n\nI am an AI assistant, and I could not settle this with what I can check. "
                    . "Our support team needs to handle it now. They can see everything in this ticket.\n\nIf you have more details that may help, please reply here.", $adminId);
            }
            localAPI('AddTicketNote', ['ticketid' => $ticketId, 'markdown' => true, 'message' => "[Sahdev Autopilot] Your team takes over.\n\n" . $why
                . "\n\nWhat Sahdev found is in the notes above. It starts no new attempt in this ticket."], (string) Capsule::table('tbladmins')->where('id', $adminId)->value('username'));
        } catch (\Throwable $e) {
            ModuleLogger::log('warning', 'Autopilot.Limit', 'Could not write that staff take over: ' . $e->getMessage(), $ticketId);
        }
        $this->escalate($ticketId, $live);

        return 'skipped';
    }

    // ------------------------------------------------------------------ WHMCS's own "started making a reply" notice

    /** WHMCS keeps who is replying on the ticket itself. It is not documented: without these columns nothing is shown and nothing breaks. */
    private static function hasNotice(): bool
    {
        static $has = null;
        try {
            return $has ?? ($has = Capsule::schema()->hasColumn('tbltickets', 'replyingadmin') && Capsule::schema()->hasColumn('tbltickets', 'replyingtime'));
        } catch (\Throwable $e) {
            return false;
        }
    }

    private function colleagueIsReplying(int $ticketId, int $adminId): bool
    {
        return self::hasNotice() && Capsule::table('tbltickets')->where('id', $ticketId)->where('replyingadmin', '>', 0)->where('replyingadmin', '!=', $adminId)
            ->where('replyingtime', '>=', Carbon::now()->subMinutes(self::NOTICE_MINUTES)->toDateTimeString())->exists();
    }

    /** Shows staff that Sahdev is on the ticket, or takes that away again. Never touches a colleague's notice. */
    private function showWorking(int $ticketId, int $adminId, bool $on): void
    {
        try {
            if (!self::hasNotice() || $adminId <= 0 || ($on && $this->colleagueIsReplying($ticketId, $adminId))) {
                return;
            }
            $row = Capsule::table('tbltickets')->where('id', $ticketId);
            $on ? $row->update(['replyingadmin' => $adminId, 'replyingtime' => Carbon::now()->toDateTimeString()])
                : $row->where('replyingadmin', $adminId)->update(['replyingadmin' => 0]);
        } catch (\Throwable $e) {
            ModuleLogger::log('warning', 'Autopilot.Notice', 'Could not set the reply notice: ' . $e->getMessage(), $ticketId);
        }
    }

    /** A run that was killed leaves its notice behind. */
    private function clearDeadNotice(int $adminId): void
    {
        try {
            if (self::hasNotice()) {
                Capsule::table('tbltickets')->where('replyingadmin', $adminId)->where('replyingtime', '<', Carbon::now()->subMinutes(self::NOTICE_MINUTES)->toDateTimeString())
                    ->update(['replyingadmin' => 0]);
            }
        } catch (\Throwable $e) {
            ModuleLogger::log('warning', 'Autopilot.Notice', 'Could not clear an old reply notice: ' . $e->getMessage());
        }
    }

    private function tagTicketIfEnabled(int $ticketId, string $tag = 'ai-needs-human'): void
    {
        if (empty($this->settings['autopilot_tag_skipped'])) return;
        try {
            WhmcsTicketTagHelper::addTagIfMissing($ticketId, $tag);
        } catch (\Throwable $e) {
            // Never break cron
        }
    }

    private function logAttempt(int $ticketId, string $decision, ?string $reason, ?int $replyId, $lastreplySnapshot, int $tokensUsed = 0): void
    {
        try {
            // The same skip for the same message is one line, not one per cron run.
            if ($decision === 'skipped') {
                $same = Capsule::table('tblsahdevcli_autopilot_log')->where('ticket_id', $ticketId)->orderBy('id', 'desc')->first();
                if ($same && $same->ai_decision === 'skipped' && (string) $same->skip_reason === substr((string) $reason, 0, 128)
                    && (string) $same->ticket_lastreply_snapshot === (string) $lastreplySnapshot) return;
            }
            Capsule::table('tblsahdevcli_autopilot_log')->insert([
                'ticket_id'                  => $ticketId,
                'reply_id'                   => $replyId,
                'ticket_lastreply_snapshot'  => $lastreplySnapshot,
                'ai_decision'                => $decision,
                'skip_reason'                => $reason ? substr($reason, 0, 128) : null,
                'tokens_used'                => $tokensUsed > 0 ? $tokensUsed : null,
                'created_at'                 => Carbon::now(),
            ] + ($this->byStaff || $reason === 'settled' ? ['counted' => 0] : []));
        } catch (\Throwable $e) {
            // Logging must never crash the cron
        }
    }

    private function persistRunStatus(): void
    {
        try {
            $replied  = $this->result['replied'];
            $skipped  = $this->result['skipped'];
            $errCount = count($this->result['errors']);

            $msg = $replied > 0 || $this->result['waiting'] > 0
                ? "Autopilot: {$replied} replied, {$skipped} skipped, {$this->result['waiting']} waiting to reply."
                : ($errCount > 0 ? 'Autopilot: ' . implode(' | ', array_slice($this->result['errors'], 0, 2)) : 'Autopilot: no eligible tickets.');

            Capsule::table('tblsahdevcli_settings')->where('id', 1)->update([
                'autopilot_cron_last_run_at'  => Carbon::now(),
                'autopilot_cron_last_message' => substr($msg, 0, 512),
                'updated_at'                  => Carbon::now(),
            ]);
        } catch (\Throwable $e) {
            // Never break cron
        }
    }

    // -------------------------------------------------------------------------
    // Schema
    // -------------------------------------------------------------------------

    private function ensureSchema(): void
    {
        try {
            if (!Capsule::schema()->hasTable('tblsahdevcli_autopilot_log')) {
                Capsule::schema()->create('tblsahdevcli_autopilot_log', function ($table) {
                    $table->increments('id');
                    $table->integer('ticket_id')->unsigned()->index();
                    $table->integer('reply_id')->unsigned()->nullable();
                    $table->timestamp('ticket_lastreply_snapshot')->nullable();
                    $table->string('ai_decision', 16)->index(); // replied | skipped | limit_reached
                    $table->string('skip_reason', 128)->nullable();
                    $table->integer('tokens_used')->nullable();
                    $table->timestamp('created_at')->useCurrent();
                });
            }
        } catch (\Throwable $e) {
            // If concurrent — table already exists, fine
        }
        try {
            if (!Capsule::schema()->hasColumn('tblsahdevcli_autopilot_log', 'counted')) {
                Capsule::schema()->table('tblsahdevcli_autopilot_log', function ($table) { $table->boolean('counted')->default(1); }); // 0 = staff started it
            }
        } catch (\Throwable $e) {
            // The same race
        }

        // Ensure autopilot settings columns exist
        $cols = [
            'autopilot_enabled'          => ['type' => 'boolean', 'default' => 0],
            'autopilot_admin_id'         => ['type' => 'integer', 'default' => null, 'nullable' => true],
            'autopilot_max_replies'      => ['type' => 'integer', 'default' => self::ATTEMPTS],
            'autopilot_delay_min_sec'    => ['type' => 'integer', 'default' => 180],
            'autopilot_delay_max_sec'    => ['type' => 'integer', 'default' => 900],
            'autopilot_allowed_depts'    => ['type' => 'text', 'nullable' => true],
            'autopilot_blocked_depts'    => ['type' => 'text', 'nullable' => true],
            'autopilot_blocked_topics'   => ['type' => 'text', 'nullable' => true],
            'autopilot_max_urgency'      => ['type' => 'string', 'default' => 'High'],
            'autopilot_max_sentiment'    => ['type' => 'integer', 'default' => 7],
            'autopilot_only_first_reply' => ['type' => 'boolean', 'default' => 1],
            'autopilot_tone'             => ['type' => 'string', 'default' => 'Friendly'],
            'autopilot_cron_max_per_run' => ['type' => 'integer', 'default' => 5],
            'autopilot_tag_skipped'      => ['type' => 'boolean', 'default' => 1],
            'autopilot_cron_last_run_at' => ['type' => 'timestamp', 'nullable' => true],
            'autopilot_cron_last_message'=> ['type' => 'string', 'default' => null, 'nullable' => true],
            'autopilot_draft_mode'       => ['type' => 'boolean', 'default' => 1],
            'autopilot_display_name'     => ['type' => 'string', 'default' => null, 'nullable' => true],
            'autopilot_client_choice'    => ['type' => 'boolean', 'default' => 0],
            'autopilot_choice_clients'   => ['type' => 'text', 'nullable' => true],
            'autopilot_terms_url'        => ['type' => 'text', 'nullable' => true],
            'autopilot_client_daily'     => ['type' => 'integer', 'default' => 5],

        ];

        foreach ($cols as $col => $def) {
            try {
                Capsule::table('tblsahdevcli_settings')->select($col)->first();
            } catch (\Exception $e) {
                try {
                    Capsule::schema()->table('tblsahdevcli_settings', function ($table) use ($col, $def) {
                        $nullable = !empty($def['nullable']);
                        $default  = $def['default'] ?? null;

                        switch ($def['type']) {
                            case 'boolean':
                                $c = $table->boolean($col)->default($default ?? 0);
                                break;
                            case 'integer':
                                $c = $table->integer($col);
                                if ($nullable) $c->nullable();
                                elseif ($default !== null) $c->default($default);
                                break;
                            case 'text':
                                $c = $table->text($col)->nullable();
                                break;
                            case 'timestamp':
                                $c = $table->timestamp($col)->nullable();
                                break;
                            default:
                                $c = $table->string($col, 128)->nullable();
                                if ($default !== null) $c->default($default);
                        }
                    });
                } catch (\Throwable $e2) {
                    // Column may already exist via a race
                }
            }
        }

        SchemaManager::ensureAutopilotStatusColumns();

        // Drafts wait for staff. An answered ticket does not, and closes by itself like WHMCS's own "Answered".
        $this->ensureStatus('Reply-Drafting', '#8b5cf6', 1, 0);
        $this->ensureStatus(self::SOLVED, '#1f7a4d', 0, 1);
    }

    /**
     * Create a custom ticket status of ours in WHMCS if it doesn't exist.
     * Column names confirmed from tblticketstatuses schema:
     * id, title, color, sortorder, showactive, showawaiting, autoclose
     */
    private function ensureStatus(string $title, string $color, int $awaiting, int $autoclose): void
    {
        try {
            $exists = Capsule::table('tblticketstatuses')
                ->where('title', $title)
                ->exists();

            if (!$exists) {
                $maxSort = (int) Capsule::table('tblticketstatuses')->max('sortorder');
                Capsule::table('tblticketstatuses')->insert([
                    'title'        => $title,
                    'color'        => $color,
                    'sortorder'    => $maxSort + 10,
                    'showactive'   => 1,           // Appears in active/open ticket views
                    'showawaiting' => $awaiting,   // Appears in awaiting-reply views
                    'autoclose'    => $autoclose,
                ]);
                ModuleLogger::log('info', 'Autopilot.Schema', "Created '{$title}' ticket status in WHMCS.");
            }
        } catch (\Throwable $e) {
            ModuleLogger::log('warning', 'Autopilot.Schema', "Could not ensure {$title} status: " . $e->getMessage());
        }
    }
}
