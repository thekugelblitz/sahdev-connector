<?php

namespace SahdevCloud\Lib;

use WHMCS\Database\Capsule;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

require_once __DIR__ . '/AIController.php';
require_once __DIR__ . '/AdminPreferences.php';
require_once __DIR__ . '/DiagnosticWorkflow.php';
require_once __DIR__ . '/DisplayText.php';
require_once __DIR__ . '/DraftRefine.php';
require_once __DIR__ . '/ModuleLogger.php';
require_once __DIR__ . '/PermissionService.php';
require_once __DIR__ . '/ProviderPicker.php';

/**
 * The staff app's ticket AI, the same as the WHMCS ticket panel: AIController::getAnalysis, so Sahdev
 * Cloud gets the same ticket context (summary, past tickets, server checks, staff notes) and the
 * admin's provider choice; the panel's reply kinds (tblsahdevcli_intents), tones and dive intensity;
 * Regenerate (skips the cache) with further instructions; and the panel's rewrite and score. A
 * failure comes back as an error: the app never shows a reply the AI did not write.
 */
final class MobileTicketAi
{
    /** The WHMCS panel's tone list (hooks.php, #sahdev_tone). */
    public const TONES = ['Professional', 'Technical', 'Friendly', 'Strict', 'Custom'];

    /** mobile_ticket_ai_analyze: a draft (default), a rewrite of the staff member's text, or a score. */
    public static function handle(int $adminId, array $in): array
    {
        if (trim((string) ($in['rewrite_draft'] ?? '')) !== '') {
            return self::rewrite($adminId, $in);
        }
        if (!empty($in['score_draft']) && trim((string) ($in['reply_text'] ?? '')) !== '') {
            return self::score($adminId, $in);
        }
        return self::analyze($adminId, $in);
    }

    /** mobile_ticket_ai_options: what the panel offers this admin, with the panel's defaults. */
    public static function options(int $adminId, int $ticketId = 0): array
    {
        $intents = self::intents();
        $settings = (array) (Capsule::table('tblsahdevcli_settings')->first() ?: []);
        $toneDefault = in_array($settings['tone_default'] ?? '', self::TONES, true) ? (string) $settings['tone_default'] : 'Professional';
        $providers = [];
        try {
            foreach (ProviderPicker::listActiveProvidersForRouting() as $p) {
                $providers[] = ['id' => (int) $p['id'], 'name' => (string) $p['name']];
            }
        } catch (\Throwable $e) {
        }
        $methods = [];
        if (PermissionService::hasPermission($adminId, PermissionService::PERM_TOOLS_EXECUTE)) {
            foreach (DiagnosticWorkflow::METHODS as $key => $label) {
                $methods[] = ['key' => $key, 'label' => $label];
            }
        }
        return [
            'status'    => 'success',
            'intents'   => $intents,
            'tones'     => self::TONES,
            'providers' => $providers,
            'methods'   => $methods,
            'messages'  => DraftRefine::messages($ticketId), // "Messages Sahdev reads": replies staff can leave out
            'defaults'  => [
                'tone'                => $toneDefault,
                'intent'              => $intents[0]['key'],
                'intensity'           => 3,
                'use_summary'         => true,
                'include_tools'       => true,
                'include_admin_notes' => false,
                'include_history'     => false,
            ],
        ];
    }

    public static function analyze(int $adminId, array $in): array
    {
        $ticketId = (int) ($in['ticket_id'] ?? 0);
        $tone = in_array((string) ($in['tone'] ?? ''), self::TONES, true) ? (string) $in['tone'] : ''; // '' = the admin's default
        $intent = self::intentKey((string) ($in['intent'] ?? ''));
        $intensity = max(1, min(5, (int) ($in['intensity'] ?? 3)));
        $instruction = trim(strip_tags((string) ($in['instruction'] ?? ($in['custom_instruction'] ?? ''))));
        $force = self::flag($in, 'force_regenerate', false);
        $instruction = self::withIntensity($instruction, $intensity);
        // Refining in rounds (DraftRefine): the edited draft and the requests so far. App 2.2.9 and older send
        // one "refine" request and no draft; it counts as the last request.
        $turns = DraftRefine::turns($in['refine_turns'] ?? '');
        $refine = trim(strip_tags((string) ($in['refine'] ?? '')));
        if ($refine !== '') {
            $turns = DraftRefine::turns(array_merge($turns, [$refine]));
        }
        $draft = DraftRefine::text($in['refine_draft'] ?? '');
        $full = self::flag($in, 'refine_full', false); // "Read the whole ticket"
        $base = $instruction; // the reply-only round sends the requests apart
        if ($turns || trim($draft) !== '') {
            $instruction = DraftRefine::instruction($instruction, $draft, $turns);
            $force = true;
        }
        $exclude = DraftRefine::excluded($in['exclude_messages'] ?? '');
        $useSummary = self::flag($in, 'use_summary', self::flag($in, 'feed_summary', true));
        $includeTools = self::flag($in, 'include_tools', true);
        $includeNotes = self::flag($in, 'include_admin_notes', self::flag($in, 'include_notes', false));
        $includeHistory = self::flag($in, 'include_history', false);
        $technical = (string) ($in['technical_context'] ?? '');

        $method = (string) ($in['diagnostic_method'] ?? '');
        if (!$includeTools || !isset(DiagnosticWorkflow::METHODS[$method]) || !PermissionService::hasPermission($adminId, PermissionService::PERM_TOOLS_EXECUTE)) {
            $method = '';
        }
        if ($method !== '') {
            $force = true; // as the panel: a reply cached from another method's tests is not the answer
        }
        $provider = (int) ($in['provider_id'] ?? 0);
        $settings = (array) (Capsule::table('tblsahdevcli_settings')->first() ?: []);
        $override = AdminPreferences::mergeEffectiveOverride($provider > 0 ? $provider : null, $adminId, $settings);

        try {
            $ai = new AIController($ticketId, $adminId);
            $ai->diagnosticMethod = $method;
            $ai->excludeReplyIds = $exclude;
            // A round with a draft revises the reply only when it can; else, and for app 2.2.9 and older, a full redraft.
            $res = $ai->refineReply($draft, $turns, $tone !== '' ? $tone : null, $base, $full) ?: $ai->getAnalysis($tone !== '' ? $tone : null, $instruction, $force, false, $intent, $useSummary, $includeHistory, $technical, $override, $includeTools, $includeNotes);
        } catch (\Throwable $e) {
            return self::failed("draft for ticket #{$ticketId}", $e);
        }
        if (($res['status'] ?? '') !== 'success') {
            return ['status' => 'error', 'error_code' => 'failed', 'message' => (string) ($res['message'] ?? 'The AI did not answer. Try again.')];
        }
        $d = AnalysisText::analysis((array) ($res['data'] ?? []));
        $reply = $d['CLIENT_REPLY'];
        if ($reply === '') {
            return ['status' => 'error', 'error_code' => 'failed', 'message' => 'The AI answered without a reply. Try again, or change the instructions.'];
        }
        $num = function ($v) {
            return is_numeric($v) ? (int) $v : null;
        };
        return [
            'status'               => 'success',
            'root_cause'           => (string) ($d['ROOT_CAUSE'] ?? ''),
            'internal_action_plan' => (string) ($d['INTERNAL_ACTION_PLAN'] ?? ''),
            'client_reply'         => $reply,
            'reply_notes'          => (string) ($d['REPLY_NOTES'] ?? ''),
            'risk_level'           => (string) ($d['RISK_LEVEL'] ?? ''),
            'score'                => $num($d['SCORE'] ?? null),
            'score_details'        => array_filter([
                'clarity'        => $num($d['CLARITY'] ?? null),
                'completeness'   => $num($d['COMPLETENESS'] ?? null),
                'responsibility' => $num($d['RESPONSIBILITY'] ?? null),
                'tone'           => $num($d['TONE_SCORE'] ?? null),
            ], function ($v) {
                return $v !== null;
            }),
            'cached'               => !empty($res['cached']),
            'diagnostic_line'      => class_exists('\SahdevCloud\Modules\ToolsExecution\ToolsExecutionService') ? (string) \SahdevCloud\Modules\ToolsExecution\ToolsExecutionService::$methodLine : '',
            'tone'                 => $tone !== '' ? $tone : (string) ($settings['tone_default'] ?? 'Professional'),
            'intent'               => $intent,
            'intensity'            => $intensity,
        ];
    }

    /** The panel's "polish my draft": the staff member's own text, written out in full. */
    public static function rewrite(int $adminId, array $in): array
    {
        $ticketId = (int) ($in['ticket_id'] ?? 0);
        $tone = in_array((string) ($in['tone'] ?? ''), self::TONES, true) ? (string) $in['tone'] : 'Professional';
        $instruction = self::withIntensity(trim(strip_tags((string) ($in['instruction'] ?? ($in['custom_instruction'] ?? '')))), (int) ($in['intensity'] ?? 3));
        try {
            $res = (new AIController($ticketId, $adminId))->rewriteReply((string) $in['rewrite_draft'], $tone, $instruction);
        } catch (\Throwable $e) {
            return self::failed("rewrite for ticket #{$ticketId}", $e);
        }
        $reply = trim((string) ($res['reply'] ?? ''));
        if (($res['status'] ?? '') !== 'success' || $reply === '') {
            return ['status' => 'error', 'error_code' => 'failed', 'message' => (string) ($res['message'] ?? 'The AI did not rewrite the draft. Try again.')];
        }
        return ['status' => 'success', 'action' => 'rewrite', 'client_reply' => $reply];
    }

    /** The panel's reply score (clarity, completeness, responsibility, tone). */
    public static function score(int $adminId, array $in): array
    {
        $ticketId = (int) ($in['ticket_id'] ?? 0);
        try {
            $res = (new AIController($ticketId, $adminId))->scoreReply((string) $in['reply_text'], self::flag($in, 'is_ai_generated', true));
        } catch (\Throwable $e) {
            return self::failed("score for ticket #{$ticketId}", $e);
        }
        if (($res['status'] ?? '') !== 'success') {
            return ['status' => 'error', 'error_code' => 'failed', 'message' => (string) ($res['message'] ?? 'The reply was not scored.')];
        }
        return ['status' => 'success', 'action' => 'score', 'score' => (array) ($res['data'] ?? [])];
    }

    /** Active reply kinds as the panel lists them; AUTO when none are set up. */
    private static function intents(): array
    {
        $out = [];
        try {
            foreach (Capsule::table('tblsahdevcli_intents')->where('is_active', 1)->orderBy('sort_order', 'asc')->get(['intent_key', 'label']) as $i) {
                $out[] = ['key' => (string) $i->intent_key, 'label' => DisplayText::plain((string) $i->label)];
            }
        } catch (\Throwable $e) {
        }
        return $out ?: [['key' => 'AUTO', 'label' => 'Auto (AI decides)']];
    }

    /** A known reply kind (any case), else the first one, as the panel starts with it. */
    private static function intentKey(string $key): string
    {
        $intents = self::intents();
        foreach ($intents as $i) {
            if (strcasecmp($i['key'], $key) === 0) {
                return $i['key'];
            }
        }
        return $intents[0]['key'];
    }

    /** The same words the WHMCS panel adds for an intensity above 3 (ajax.php, before the panel actions). */
    private static function withIntensity(string $instruction, int $intensity): string
    {
        if ($intensity <= 3) {
            return $instruction;
        }
        $labels = [
            4 => 'Deep Dive (Be highly rigorous and exhaustive)',
            5 => 'Maximum Intensity (Leave absolutely no stone unturned, hyper-detailed and rigorous analysis)',
        ];
        $label = $labels[min(5, $intensity)];
        $rule = "DIVE INTENSITY RULE: The admin has requested an intensity level of {$intensity}/5. {$label}. Please ensure your ROOT_CAUSE and INTERNAL_ACTION_PLAN are profoundly detailed and rigorous.";
        return $instruction === '' ? $rule : $instruction . "\n\n" . $rule;
    }

    private static function flag(array $in, string $key, bool $default): bool
    {
        if (!array_key_exists($key, $in)) {
            return $default;
        }
        return in_array(strtolower((string) $in[$key]), ['1', 'true', 'on', 'yes'], true);
    }

    /** Logged in full; the phone gets the reason without file or line. */
    private static function failed(string $what, \Throwable $e): array
    {
        ModuleLogger::error('MobileTicketAi', "{$what} failed: " . $e->getMessage());
        $reason = trim(strip_tags($e->getMessage()));
        return [
            'status'     => 'error',
            'error_code' => 'failed',
            'message'    => $reason !== '' ? substr($reason, 0, 300) : 'The AI could not answer. Try again.',
        ];
    }
}
