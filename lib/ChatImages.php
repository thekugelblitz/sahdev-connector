<?php

namespace SahdevCloud\Lib;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

use WHMCS\Database\Capsule;

/**
 * 6.10.88: pictures in the website live chat, both ways: a visitor sends one to staff and the AI, and staff send one
 * to the visitor. The checks, the redraw and the folder are ClientAiImages' (pictures only, checked by their bytes,
 * drawn again, kept outside the web root). A picture is shown only to the visitor whose chat it is and to staff who
 * may manage live chat; the picture of a deleted message is not shown to the visitor.
 */
final class ChatImages
{
    /** The setting client_chat_images: who may attach a picture in the widget. Staff may always, unless it is off. */
    const MODES = ['off', 'clients', 'everyone'];
    /** Pictures a visitor may send in one chat in 24 hours. shortcut: fixed numbers, make them settings when asked. */
    const VISITOR_DAY = 12;
    /** Pictures staff may send in one chat in 24 hours. */
    const STAFF_DAY = 40;
    /** The text of a message that is only pictures: every reader of a chat (transcripts, memory, alerts) needs text. */
    const ONLY_PICTURES = 'Picture attached.';

    public static function mode(): string
    {
        $mode = (string) ChatService::getChatSetting('client_chat_images', 'clients');

        return in_array($mode, self::MODES, true) ? $mode : 'clients';
    }

    /** Whether this visitor may attach pictures: the setting, and a server that can draw pictures again. */
    public static function visitorMay(?int $clientId): bool
    {
        $mode = self::mode();

        return ($mode === 'everyone' || ($mode === 'clients' && (int) $clientId > 0)) && ClientAiImages::available();
    }

    public static function staffMay(): bool
    {
        return self::mode() !== 'off' && ClientAiImages::available();
    }

    /** The folder name of a chat's pictures (ClientAiImages takes 36 characters of a-f, 0-9 and -). */
    public static function key(string $sessionUuid): string
    {
        return substr(hash('sha256', 'livechat:' . $sessionUuid), 0, 36);
    }

    /** Pictures one side added to this chat in the last 24 hours, counted from the messages. */
    public static function usedToday(int $sessionId, bool $staff): int
    {
        $n = 0;
        $rows = Capsule::table('tblsahdevcli_chat_messages')->where('session_id', $sessionId)->where('sender_type', $staff ? 'staff' : 'user')
            ->where('created_at', '>=', date('Y-m-d H:i:s', time() - 86400))->get(['images_json']);
        foreach ($rows as $m) {
            $n += count((array) json_decode((string) ($m->images_json ?? ''), true));
        }

        return $n;
    }

    /**
     * Checks and keeps the pictures of one live chat message.
     *
     * @param object|array $session the chat's row (id and session_uuid)
     * @return array ok, error, images: [[id, type, w, h]]
     */
    public static function accept($session, array $urls, bool $staff, ?int $clientId = null): array
    {
        $no = function (string $why) { return ['ok' => false, 'error' => $why, 'images' => []]; };
        $session = (array) $session;
        if (!$urls) {
            return ['ok' => true, 'error' => '', 'images' => []];
        }
        if ($staff ? !self::staffMay() : !self::visitorMay($clientId)) {
            return $no('Pictures cannot be added in this chat. Please describe what you see instead.');
        }
        if (count($urls) > ClientAiImages::PER_MESSAGE) {
            return $no('Add at most ' . ClientAiImages::PER_MESSAGE . ' pictures to one message.');
        }
        $most = $staff ? self::STAFF_DAY : self::VISITOR_DAY;
        if (self::usedToday((int) ($session['id'] ?? 0), $staff) + count($urls) > $most) {
            return $no('This chat has the most pictures for today (' . $most . '). Please describe what you see instead.');
        }

        return ClientAiImages::accept(self::key((string) ($session['session_uuid'] ?? '')), $urls);
    }

    /** The pictures of a message row, as the widget, the console and the app get them: ids only. None when deleted. */
    public static function ids($message): array
    {
        $ids = [];
        if (empty($message->is_deleted)) {
            foreach ((array) json_decode((string) ($message->images_json ?? ''), true) as $im) {
                if (!empty($im['id'])) {
                    $ids[] = (string) $im['id'];
                }
            }
        }

        return $ids;
    }

    /** The visitor's pictures that go to the AI with the chat (CopilotImages::forModel, with this chat's folder). */
    public static function forModel(string $sessionUuid, array $rows): array
    {
        return CopilotImages::forModel($sessionUuid, $rows, self::key($sessionUuid));
    }

    /** The file of one picture of this chat, when a message that is not deleted holds it. */
    public static function file($session, string $id): ?string
    {
        if (!$session || !preg_match('/^[a-f0-9]{8,64}$/D', $id)) {
            return null;
        }
        foreach (Capsule::table('tblsahdevcli_chat_messages')->where('session_id', (int) $session->id)->get() as $m) {
            if (in_array($id, self::ids($m), true)) {
                return ClientAiImages::path(self::key((string) $session->session_uuid), $id);
            }
        }

        return null;
    }

    /** The file of one picture, for the visitor whose chat it is; null for anyone else. */
    public static function visitorFile(string $sessionUuid, string $visitorToken, ?int $clientId, string $id): ?string
    {
        $session = Capsule::table('tblsahdevcli_chat_sessions')->where('session_uuid', $sessionUuid)->where('session_type', 'client_livechat')->first();
        // The same proof as reading the chat: the signed-in client's own chat, or a guest chat with its visitor token.
        $own = $session && ((int) $clientId > 0
            ? (int) ($session->client_id ?? 0) === (int) $clientId
            : (int) ($session->client_id ?? 0) === 0 && $visitorToken !== '' && hash_equals((string) $session->visitor_token, $visitorToken));

        return $own ? self::file($session, $id) : null;
    }

    /** The file of one picture of a live chat, for staff (the caller has checked the live chat permission). */
    public static function staffFile(string $sessionUuid, string $id): ?string
    {
        return self::file(Capsule::table('tblsahdevcli_chat_sessions')->where('session_uuid', $sessionUuid)->where('session_type', 'client_livechat')->first(), $id);
    }

    /** One picture of a live chat for the staff app, whose calls all answer JSON (the caller checked the permission). */
    public static function forApp(int $sessionId, string $id): array
    {
        $file = self::file(Capsule::table('tblsahdevcli_chat_sessions')->where('id', $sessionId)->where('session_type', 'client_livechat')->first(), $id);
        $bytes = $file ? @file_get_contents($file) : false;

        return $bytes
            ? ['status' => 'success', 'type' => substr($file, -3) === 'png' ? 'image/png' : 'image/jpeg', 'data' => base64_encode($bytes)]
            : ['status' => 'error', 'message' => 'That picture is not here.'];
    }

    /** Sends one picture to the visitor whose chat it is and ends the request. Returns when there is none. */
    public static function serveVisitor(string $sessionUuid, string $visitorToken, ?int $clientId, string $id): void
    {
        $file = self::visitorFile($sessionUuid, $visitorToken, $clientId, $id);
        if ($file) {
            ClientAiImages::send($file);
        }
    }

    /** Sends one picture of a live chat to staff and ends the request. Returns when there is none. */
    public static function serveStaff(string $sessionUuid, string $id): void
    {
        $file = self::staffFile($sessionUuid, $id);
        if ($file) {
            ClientAiImages::send($file);
        }
    }
}
