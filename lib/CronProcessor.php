<?php

namespace SahdevCloud\Lib;

use WHMCS\Database\Capsule;
use Carbon\Carbon;

require_once __DIR__ . '/ProviderPicker.php';
require_once __DIR__ . '/WhmcsTicketTagHelper.php';
require_once __DIR__ . '/TicketDataExtractor.php';
require_once __DIR__ . '/AutopilotProcessor.php';
require_once __DIR__ . '/DiagnosticLock.php';

/**
 * CronProcessor
 *
 * Batch-analyzes tickets via AI to extract sentiment, urgency, client tone,
 * and a ticket summary.  Triggered by the WHMCS CronJob hook.
 *
 * Re-analysis logic (smart, reply-driven):
 *  - A ticket is SKIPPED if it was already analyzed AND tbltickets.lastreply
 *    has not changed since the last analysis.  No new reply = no re-analysis.
 *  - A ticket IS re-analyzed when a new reply/note is added (lastreply changed)
 *    AND the minimum cooldown (cron_insights_interval_hours) has elapsed since
 *    the last analysis, preventing rapid-fire processing on busy tickets.
 *  - A ticket that has never been analyzed is always queued.
 */
class CronProcessor
{
    private $settings;
    /** @var Cloud\CloudProvider|null null until this install is connected to Sahdev Cloud */
    private $cloud = null;

    public function __construct()
    {
        $this->loadSettings();
    }

    // -------------------------------------------------------------------------
    // Public entry point
    // -------------------------------------------------------------------------

    /**
     * @param bool $verbose  When true (manual "Run Now" button) returns a rich
     *                       diagnostic array.  When false (CronJob hook) all
     *                       exceptions are swallowed to protect the WHMCS cron.
     * @return array{tickets_found:int, analyzed:int, skipped:int, errors:string[]}
     */
    public function run(bool $verbose = false): array
    {
        if (!$verbose) {
            @set_time_limit(600);
            @ignore_user_abort(true);
        }

        $result = [
            'tickets_found'    => 0,
            'analyzed'         => 0,
            'skipped'          => 0,
            'errors'           => [],
            'statuses_checked' => [],
            'autopilot'        => null,
        ];
        $analyzedTicketIds = [];

        // One run at a time, also with two crons. GET_LOCK is server-wide, so the name holds this WHMCS's database.
        $lock = 'cron-run:' . Capsule::connection()->getDatabaseName();
        if (!DiagnosticLock::acquire($lock, true)) {
            $result['already_running'] = true;
            return $result; // before the try: the running one stores its own status
        }

        try {
            $settings = $this->settings;

            if (empty($settings['cron_insights_enabled'])) {
                $result['errors'][] = 'Cron insights are disabled in settings.';
                return $result;
            }

            if (!$this->cloud) {
                $msg = Cloud\CloudProvider::NOT_CONNECTED;
                $result['errors'][] = $msg;
                $this->logError(0, $msg);
                return $result;
            }

            $statuses      = $insightStatuses = $this->getTicketStatuses();
            // Autopilot needs the insights of every ticket it may answer, also in a status added for it.
            if (!empty($this->settings['autopilot_enabled'])) {
                $statuses = array_values(array_unique(array_merge($statuses, array_diff(AutopilotProcessor::openStatuses($this->settings), AutopilotProcessor::OPEN_STATUSES))));
            }
            $maxPerRun     = max(1, (int) ($settings['cron_insights_max_per_run'] ?? 20));
            $cooldownHours = (int) ($settings['cron_insights_interval_hours'] ?? 6);
            $cooldownCutoff = Carbon::now()->subHours($cooldownHours);

            $result['statuses_checked'] = $statuses;

            // Find tickets that need analysis:
            //  1. Status matches configured list
            //  2. Either never analyzed OR lastreply changed since last analysis
            //     AND minimum cooldown has passed (prevents reprocessing on every
            //     rapid successive reply)
            //
            // We join tblsahdevcli_sentiment to compare lastreply vs ticket_last_reply_at.

            $tickets = Capsule::table('tbltickets as t')
                ->leftJoin('tblsahdevcli_sentiment as s', 's.ticket_id', '=', 't.id')
                ->whereIn('t.status', $statuses)
                ->where(function ($q) use ($cooldownCutoff, $insightStatuses) {
                    $q->whereNull('s.ticket_id') // Never analyzed
                      ->orWhere(function ($inner) {
                          // Bypass cooldown if there is a new reply
                          $inner->whereRaw('t.lastreply > s.ticket_last_reply_at');
                      })
                      ->orWhere(function ($stale) use ($cooldownCutoff, $insightStatuses) {
                          // Stale analysis; a status added only for Autopilot is not paid for again and again
                          $stale->where('s.analyzed_at', '<', $cooldownCutoff)->whereIn('t.status', $insightStatuses);
                      });
                })
                ->orderBy('t.lastreply', 'asc')
                ->limit($maxPerRun);
            $tickets = AutopilotProcessor::withoutMerged($tickets)->pluck('t.id')->toArray();

            $result['tickets_found'] = count($tickets);

            if (empty($tickets)) {
                $result['errors'][] =
                    'No tickets needed analysis. Either no tickets have the configured statuses (' .
                    implode(', ', $statuses) . '), or all analyzed tickets have no new replies since the last run.';
            }

            // Each ticket on its own: a failure is logged and the next goes on; a ticket someone is working
            // on right now is left for the next run; no new ticket starts once the run's time is used up.
            $deadline = time() + AutopilotProcessor::RUN_BUDGET_SEC;
            foreach ($tickets as $ticketId) {
                if (time() >= $deadline) {
                    $result['skipped']++;
                    continue;
                }
                $ticketLock = 'ticket-work:' . (int) $ticketId;
                if (!DiagnosticLock::acquire($ticketLock, true)) {
                    $result['skipped']++;
                    continue;
                }
                try {
                    $this->analyzeTicket((int) $ticketId);
                    $result['analyzed']++;
                    $analyzedTicketIds[] = (int) $ticketId;
                } catch (\Throwable $e) {
                    $msg = "Ticket #{$ticketId}: " . $e->getMessage();
                    $result['errors'][] = $msg;
                    $result['skipped']++;
                    $this->logError($ticketId, $e->getMessage());
                } finally {
                    DiagnosticLock::release($ticketLock);
                }
            }

            // Autopilot runs every time, also with nothing new to analyze: tickets it paused on, or left for the next run, wait for it.
            try {
                $autopilot = new AutopilotProcessor($this->settings);
                $result['autopilot'] = $autopilot->run($analyzedTicketIds, $verbose);
            } catch (\Throwable $e) {
                $result['autopilot'] = ['enabled' => false, 'errors' => ['Autopilot fatal: ' . $e->getMessage()]];
            }

            if (empty($tickets)) {
                return $result;
            }

            // Proactive Server Telemetry & Incident Cluster Evaluation
            try {
                require_once __DIR__ . '/ServerTelemetryService.php';
                require_once __DIR__ . '/IncidentDetectionService.php';
                ServerTelemetryService::pollActiveServers(false);
                IncidentDetectionService::evaluateClusters();
            } catch (\Throwable $e) {
                // Background telemetry/incident detection is best-effort and must never fail cron
            }
        } catch (\Throwable $e) {
            $result['errors'][] = 'Fatal error: ' . $e->getMessage();
            $this->logError(0, 'CronProcessor::run() fatal: ' . $e->getMessage());
        } finally {
            DiagnosticLock::release($lock);
            if (!$verbose) {
                $this->persistInsightsCronRun($result);
            }
        }

        return $result;
    }

    /**
     * Records the outcome of the automatic WHMCS CronJob run so admins can verify
     * batch processing in Ticket Insights.
     */
    private function persistInsightsCronRun(array $result): void
    {
        try {
            $found    = (int) ($result['tickets_found'] ?? 0);
            $analyzed = (int) ($result['analyzed'] ?? 0);
            $skipped  = (int) ($result['skipped'] ?? 0);
            $errCount = count($result['errors'] ?? []);

            if ($found === 0 && $analyzed === 0) {
                $msg = ($errCount > 0)
                    ? implode(' ', array_slice($result['errors'], 0, 2))
                    : 'No tickets in queue (all up to date or no matching statuses).';
            } else {
                $msg = sprintf(
                    'Batch: %d in queue, %d analyzed successfully, %d failed.',
                    $found,
                    $analyzed,
                    $skipped
                );
            }

            Capsule::table('tblsahdevcli_settings')->where('id', 1)->update([
                'insights_cron_last_run_at'   => Carbon::now(),
                'insights_cron_last_found'    => $found,
                'insights_cron_last_analyzed'  => $analyzed,
                'insights_cron_last_skipped'   => $skipped,
                'insights_cron_last_message'   => substr($msg, 0, 500),
                'updated_at'                   => Carbon::now(),
            ]);
        } catch (\Throwable $e) {
            // Never break WHMCS cron
        }
    }

    // -------------------------------------------------------------------------
    // Per-ticket analysis
    // -------------------------------------------------------------------------

    public function analyzeTicket(int $ticketId): void
    {
        if (!$this->cloud) {
            throw new \Exception(Cloud\CloudProvider::NOT_CONNECTED);
        }

        $adminStats = $this->collectAdminStats($ticketId);
        $context    = $this->buildLightContext($ticketId);
        // Insights reuse recorded diagnostics; they never launch a second tool pipeline.
        require_once dirname(__DIR__) . '/modules/ToolsExecution/ToolsExecutionService.php';
        $evidence = \SahdevCloud\Modules\ToolsExecution\ToolsExecutionService::buildPromptContextBlock($ticketId);
        if ($evidence !== '') $context['services_summary'] .= "\n" . mb_substr($evidence, 0, 4000);

        // Capture the ticket's current lastreply so we can store it
        $ticketLastReply = Capsule::table('tbltickets')
            ->where('id', $ticketId)
            ->value('lastreply');

        // The global max_tokens, else the fallback floor with a minimum of 4096 (v5 rule).
        $maxTokens = ((int) ($this->settings['max_tokens'] ?? 0)) > 0
            ? (int) $this->settings['max_tokens']
            : max(4096, (int) ($this->settings['max_tokens_fallback'] ?? 4096));
        $startTime = microtime(true);
        // Prompts, route, fallback and parsing run on Sahdev Cloud; failures throw like a provider error.
        $cloudResult = $this->cloud->insights(Cloud\CloudProvider::context($context), $maxTokens);
        $insights = (array) ($cloudResult['insights'] ?? []);
        $tokensUsed = (int) ($cloudResult['tokens_used'] ?? 0);
        $providerUsed = 'Sahdev Cloud: ' . ($cloudResult['provider'] ?? 'unknown');
        $execMs = round((microtime(true) - $startTime) * 1000);
        $tagList = WhmcsTicketTagHelper::normalizeTagList($insights['TAGS'] ?? []);

        $now      = Carbon::now();
        $existing = Capsule::table('tblsahdevcli_sentiment')->where('ticket_id', $ticketId)->first();

        $data = [
            'score'                  => max(1, min(10, (int) ($insights['SENTIMENT_SCORE'] ?? 5))),
            'label'                  => $this->sanitizeString($insights['SENTIMENT_LABEL'] ?? 'Neutral', 32),
            'urgency'                => $this->sanitizeString($insights['URGENCY'] ?? 'Medium', 16),
            'client_tone'            => $this->sanitizeString($insights['CLIENT_TONE'] ?? 'Neutral', 64),
            'ticket_summary'         => substr($insights['TICKET_SUMMARY'] ?? '', 0, 65000),
            'admin_reply_count'      => $adminStats['admin_reply_count'],
            'last_admin_name'        => $adminStats['last_admin_name'],
            'ticket_last_reply_at'   => $ticketLastReply,  // store lastreply snapshot
            'analyzed_at'            => $now,
            'updated_at'             => $now,
        ];
        if (Capsule::schema()->hasTable('tblsahdevcli_sentiment') && Capsule::schema()->hasColumn('tblsahdevcli_sentiment', 'ai_tags_json')) {
            $data['ai_tags_json'] = $tagList === [] ? null : json_encode($tagList);
        }
        if (Capsule::schema()->hasColumn('tblsahdevcli_sentiment', 'autopilot_route')) {
            $route = strtolower(trim((string) (is_scalar($insights['AUTOPILOT_ROUTE'] ?? null) ? $insights['AUTOPILOT_ROUTE'] : '')));
            $data['autopilot_route'] = in_array($route, ['guide', 'human'], true) ? $route : null;
        }

        if ($existing) {
            Capsule::table('tblsahdevcli_sentiment')->where('ticket_id', $ticketId)->update($data);
        } else {
            $data['ticket_id']  = $ticketId;
            $data['created_at'] = $now;
            Capsule::table('tblsahdevcli_sentiment')->insert($data);
        }

        // Audit trail (best-effort)
        try {
            Capsule::table('tblsahdevcli_audit_trail')->insert([
                'ticket_id'         => $ticketId,
                'admin_id'          => 0,
                'action_type'       => 'cron_insights',
                'provider_used'     => $providerUsed,
                'prompt_text'       => null,
                'response_text'     => json_encode($insights),
                'tokens_used'       => $tokensUsed,
                'execution_time_ms' => $execMs,
                'created_at'        => $now,
            ]);
        } catch (\Throwable $e) {
            // Best-effort only
        }

        // WHMCS Tag Cloud: replace ai-* tags from last run with fresh AI tags (when enabled)
        if (!empty($this->settings['auto_tagging'])) {
            try {
                // The sync replaces every ai-* tag; the staff flag must survive it.
                if (in_array(WhmcsTicketTagHelper::NEEDS_HUMAN_TAG, WhmcsTicketTagHelper::getTagsForTicket($ticketId), true)) {
                    $tagList = array_merge([WhmcsTicketTagHelper::NEEDS_HUMAN_TAG], $tagList);
                }
                WhmcsTicketTagHelper::syncSahdevAiTags($ticketId, $tagList);
            } catch (\Throwable $e) {
                // Never break cron
            }
        }
    }

    // -------------------------------------------------------------------------
    // Queue helper — returns ticket IDs needing analysis (used by manual trigger)
    // -------------------------------------------------------------------------

    /**
     * Returns array of ticket IDs that need (re-)analysis, using the same
     * logic as run() but without processing them.
     */
    public function getQueue(): array
    {
        $settings      = $this->settings;
        $statuses      = $this->getTicketStatuses();
        $cooldownHours = (int) ($settings['cron_insights_interval_hours'] ?? 6);
        $maxPerRun     = max(1, (int) ($settings['cron_insights_max_per_run'] ?? 20));
        $cooldownCutoff = Carbon::now()->subHours($cooldownHours);

        return Capsule::table('tbltickets as t')
            ->leftJoin('tblsahdevcli_sentiment as s', 's.ticket_id', '=', 't.id')
            ->whereIn('t.status', $statuses)
            ->where(function ($q) use ($cooldownCutoff) {
                $q->whereNull('s.ticket_id')
                  ->orWhere(function ($inner) {
                      $inner->whereRaw('t.lastreply > s.ticket_last_reply_at');
                  })
                  ->orWhere('s.analyzed_at', '<', $cooldownCutoff);
            })
            ->orderBy('t.lastreply', 'asc')
            ->limit($maxPerRun)
            ->pluck('t.id')
            ->toArray();
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    public function getTicketStatuses(): array
    {
        $raw = $this->settings['cron_insights_statuses'] ?? '';
        if (!empty($raw)) {
            return array_values(array_filter(array_map('trim', explode(',', $raw))));
        }
        return ['Customer-Reply', 'Awaiting Reply', 'Open'];
    }

    private function loadSettings(): void
    {
        $this->settings = (array) Capsule::table('tblsahdevcli_settings')->first();

        if (empty($this->settings)) {
            throw new \Exception('Sahdev settings not found. Please activate the module.');
        }

        // The insights prompts and model live on Sahdev Cloud.
        $this->cloud = Cloud\CloudProvider::forSettings($this->settings);
    }

    private function buildLightContext(int $ticketId): array
    {
        $ticket = Capsule::table('tbltickets')
            ->select('id', 'tid', 'did', 'userid', 'name', 'title', 'message', 'status', 'urgency', 'lastreply', 'date')
            ->where('id', $ticketId)
            ->first();

        if (!$ticket) {
            throw new \Exception("Ticket #{$ticketId} not found.");
        }

        $department = Capsule::table('tblticketdepartments')
            ->where('id', $ticket->did)
            ->value('name') ?? 'General';

        $clientName = $ticket->name ?: 'Unknown Client';
        if ($ticket->userid) {
            $client = Capsule::table('tblclients')
                ->select('firstname', 'lastname')
                ->where('id', $ticket->userid)
                ->first();
            if ($client) {
                $clientName = trim($client->firstname . ' ' . $client->lastname) ?: $clientName;
            }
        }

        $messages   = [];
        $messages[] = [
            'admin'   => false,
            'date'    => $ticket->date,
            'message' => $ticket->message,
        ];

        // Use 'admin' column (WHMCS stores admin username string, not an ID)
        $replies = Capsule::table('tblticketreplies')
            ->select('userid', 'admin', 'message', 'date')
            ->where('tid', $ticketId)
            ->whereNotIn('id', DraftRefine::repeats($ticketId))
            ->orderBy('id', 'asc')
            ->limit(30)
            ->get();

        foreach ($replies as $reply) {
            $messages[] = [
                'admin'   => !empty($reply->admin),   // non-empty string = admin reply
                'date'    => $reply->date,
                'message' => $reply->message,
            ];
        }

        $scrub = !empty($this->settings['compliance_mode']) || !empty($this->settings['pii_scrub_enabled']);
        $globalMax = (int) ($this->settings['context_enrichment_max_chars'] ?? 2500);
        $cronServicesCap = min(800, max(300, $globalMax));

        $servicesSummary = '';
        try {
            $extractor = new TicketDataExtractor($ticketId, null);
            $servicesSummary = $extractor->buildServicesSummaryForTicket($ticket, $scrub, $cronServicesCap);
        } catch (\Throwable $e) {
            $servicesSummary = '';
        }

        return [
            'subject'            => $ticket->title,
            'priority'           => $ticket->urgency,
            'department'         => $department,
            'client_name'        => $clientName,
            'services_summary'   => $servicesSummary,
            'messages'           => $messages,
            'attachments_text'   => '',
            'attachments_images' => [],
        ];
    }

    /**
     * Count admin replies and get last admin name.
     * WHMCS uses the `admin` column (username string) in tblticketreplies —
     * there is NO `adminid` column in that table.
     */
    private function collectAdminStats(int $ticketId): array
    {
        // Fetch all replies where admin username is set (non-empty string)
        $adminReplies = Capsule::table('tblticketreplies')
            ->where('tid', $ticketId)
            ->whereNotIn('id', DraftRefine::repeats($ticketId)) // an automatic message after each customer message is not a staff answer
            ->whereNotNull('admin')
            ->where('admin', '!=', '')
            ->orderBy('id', 'desc')
            ->pluck('admin')
            ->toArray();

        $adminReplyCount = count($adminReplies);
        $lastAdminName   = $adminReplyCount > 0 ? $adminReplies[0] : null;

        return [
            'admin_reply_count' => $adminReplyCount,
            'last_admin_name'   => $lastAdminName,
        ];
    }

    private function sanitizeString(?string $value, int $maxLen): string
    {
        if ($value === null) return '';
        return substr(strip_tags($value), 0, $maxLen);
    }

    private function logError(int $ticketId, string $message): void
    {
        try {
            Capsule::table('tblsahdevcli_audit_trail')->insert([
                'ticket_id'     => $ticketId,
                'admin_id'      => 0,
                'action_type'   => 'cron_insights_error',
                'response_text' => $message,
                'created_at'    => Carbon::now(),
            ]);
        } catch (\Throwable $e) {
            // Swallow — logging must never crash the cron
        }
    }

    // -------------------------------------------------------------------------
    // Default prompts
    // -------------------------------------------------------------------------
}
