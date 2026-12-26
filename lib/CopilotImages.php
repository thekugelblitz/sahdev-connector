<?php

namespace SahdevCloud\Lib;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

use Carbon\Carbon;
use WHMCS\Database\Capsule;

/**
 * 6.10.80: screenshots staff give Ops Copilot (the drawer and the Copilot page). The checks, the redraw and the
 * folder are ClientAiImages' (pictures only, checked by their bytes, drawn again, kept outside the web root). A
 * picture is shown only to the staff member whose Copilot thread it is, and is deleted with the thread.
 */
final class CopilotImages
{
    /** Pictures one staff member may add in a day. shortcut: a fixed number, make it a setting when a team asks. */
    const PER_DAY = 40;
    /** Picture data (base64) in one request: Sahdev Cloud takes 2 MB, and the tool results need room too. */
    const SEND_BUDGET = 1200000;
    /** Only pictures in this many newest messages of a thread go to the AI again (each costs tokens every round). */
    const NEWEST_MESSAGES = 4;

    /** The folder name of a thread's pictures (ClientAiImages takes 36 characters of a-f, 0-9 and -). */
    public static function key(string $sessionUuid): string
    {
        return substr(hash('sha256', 'copilot:' . $sessionUuid), 0, 36);
    }

    /** The pictures a request carries (a JSON list of data: URLs in one POST field), or null when it is anything else. */
    public static function posted($raw): ?array
    {
        if ($raw === null || $raw === '') {
            return [];
        }
        // WHMCS escapes quotes in every posted value (" arrives as &quot;), so the JSON is unescaped first.
        $urls = is_string($raw) ? json_decode(html_entity_decode($raw, ENT_QUOTES | ENT_HTML5, 'UTF-8'), true) : null;

        return is_array($urls) ? array_values($urls) : null;
    }

    /** Pictures this staff member added today. Counted from the messages, so deleting a thread gives none back. */
    public static function usedToday(int $adminId): int
    {
        $threads = [];
        foreach (Capsule::table('tblsahdevcli_chat_sessions')->where('session_type', 'admin_copilot')->where('admin_id', $adminId)->get(['id']) as $s) {
            $threads[] = (int) $s->id;
        }
        if (!$threads) {
            return 0;
        }
        $n = 0;
        $rows = Capsule::table('tblsahdevcli_chat_messages')->whereIn('session_id', $threads)->where('sender_type', 'user')
            ->where('created_at', '>=', Carbon::now()->format('Y-m-d') . ' 00:00:00')->get(['images_json']);
        foreach ($rows as $m) {
            $n += count((array) json_decode((string) ($m->images_json ?? ''), true));
        }

        return $n;
    }

    /**
     * Checks and keeps the pictures of one Copilot message.
     *
     * @return array ok, error, images: [[id, type, w, h]]
     */
    public static function accept(int $adminId, string $sessionUuid, array $urls): array
    {
        if (!$urls) {
            return ['ok' => true, 'error' => '', 'images' => []];
        }
        if (count($urls) > ClientAiImages::PER_MESSAGE) {
            return ['ok' => false, 'error' => 'Add at most ' . ClientAiImages::PER_MESSAGE . ' screenshots to one message.', 'images' => []];
        }
        if (self::usedToday($adminId) + count($urls) > self::PER_DAY) {
            return ['ok' => false, 'error' => 'You have added the most screenshots for today (' . self::PER_DAY . '). Describe what you see, or add screenshots again tomorrow.', 'images' => []];
        }

        return ClientAiImages::accept(self::key($sessionUuid), $urls);
    }

    /**
     * The pictures that go to the AI with a thread's messages: from the newest messages, newest first, within the
     * request budget.
     *
     * @param array $rows the thread's message rows, oldest first
     * @return array message id => list of data: URLs
     */
    public static function forModel(string $sessionUuid, array $rows, ?string $key = null): array
    {
        $out = [];
        $budget = self::SEND_BUDGET;
        $key = $key ?? self::key($sessionUuid); // 6.10.88: live chat keeps its pictures in its own folder (ChatImages)
        foreach (array_slice(array_reverse($rows), 0, self::NEWEST_MESSAGES) as $r) {
            if (($r->sender_type ?? '') !== 'user' || empty($r->images_json)) {
                continue;
            }
            foreach ((array) json_decode((string) $r->images_json, true) as $im) {
                $u = ClientAiImages::dataUrl($key, (string) ($im['id'] ?? ''));
                if ($u && strlen($u) <= $budget) {
                    $out[(int) $r->id][] = $u;
                    $budget -= strlen($u);
                }
            }
        }

        return $out;
    }

    /** Sends one picture of the staff member's own thread and ends the request. Returns when there is none. */
    public static function serve(int $adminId, string $sessionUuid, string $id): void
    {
        // Their own thread only, and only with the Copilot permission (findAdminSession checks both).
        $session = ChatService::findAdminSession($adminId, $sessionUuid);
        $file = $session ? ClientAiImages::path(self::key((string) $session['session_uuid']), $id) : null;
        if ($file) {
            ClientAiImages::send($file);
        }
    }

    /** One picture of the staff member's own thread for the staff app, whose calls all answer JSON. */
    public static function forApp(int $adminId, string $sessionUuid, string $id): array
    {
        $session = ChatService::findAdminSession($adminId, $sessionUuid);
        $file = $session ? ClientAiImages::path(self::key((string) $session['session_uuid']), $id) : null;
        $bytes = $file ? @file_get_contents($file) : false;

        return $bytes
            ? ['status' => 'success', 'type' => substr($file, -3) === 'png' ? 'image/png' : 'image/jpeg', 'data' => base64_encode($bytes)]
            : ['status' => 'error', 'message' => 'That picture is not here.'];
    }

    /** Deletes the pictures of a thread. */
    public static function remove(string $sessionUuid): void
    {
        ClientAiImages::remove(self::key($sessionUuid));
    }
}
