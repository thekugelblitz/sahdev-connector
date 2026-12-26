<?php

namespace SahdevCloud\Lib;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

use WHMCS\Database\Capsule;

/**
 * 6.10.91: pictures of a support ticket in the staff app: it shows the ones attached in WHMCS, and staff add some to a
 * reply or note. Checks and redraw are ClientAiImages' (pictures only, checked by their bytes, drawn again). WHMCS keeps
 * the files: reads and writes go through its API, so any attachment storage works.
 */
final class TicketPictures
{
    /** letter in a picture's name => [table, its ticket id column, type for GetTicketAttachment] */
    const KINDS = ['t' => ['tbltickets', 'id', 'ticket'], 'r' => ['tblticketreplies', 'tid', 'reply'], 'n' => ['tblticketnotes', 'ticketid', 'note']];

    /** The picture names of one ticket, reply or note row ("r12-0": reply 12, its first attachment). Other files are left out. */
    public static function names(string $kind, $row): array
    {
        $out = [];
        if (!empty($row->attachments_removed) || !ClientAiImages::available()) {
            return $out;
        }
        foreach (explode('|', (string) ($row->attachment ?? '')) as $i => $file) {
            if (preg_match('/\.(png|jpe?g|webp|gif)$/iD', trim($file))) {
                $out[] = $kind . (int) $row->id . '-' . $i;
            }
        }

        return $out;
    }

    /** One picture of this ticket for the staff app, as JSON like its other calls (the caller checked access to the ticket). */
    public static function forApp(int $adminId, int $ticketId, string $name): array
    {
        $gone = ['status' => 'error', 'message' => 'That picture is not here.'];
        if (!preg_match('/^([trn])(\d{1,10})-(\d{1,2})$/D', $name, $m)) {
            return $gone;
        }
        [$table, $column, $type] = self::KINDS[$m[1]];
        $row = Capsule::table($table)->where('id', (int) $m[2])->where($column, $ticketId)->first();
        if (!$row || !in_array($name, self::names($m[1], $row), true)) {
            return $gone;
        }
        $res = MobileAccess::runAs('GetTicketAttachment', ['relatedid' => (int) $m[2], 'type' => $type, 'index' => (int) $m[3]], $adminId);
        $bytes = ($res['result'] ?? '') === 'success' ? base64_decode((string) ($res['data'] ?? ''), true) : false;
        if (!$bytes) {
            return $gone;
        }
        $drawn = ClientAiImages::redraw($bytes);

        return $drawn['error'] === ''
            ? ['status' => 'success', 'type' => $drawn['ext'] === 'png' ? 'image/png' : 'image/jpeg', 'data' => base64_encode($drawn['bytes'])]
            : ['status' => 'error', 'message' => $drawn['error']];
    }

    /**
     * Pictures staff add to a reply or note, as the `attachments` value of AddTicketReply and AddTicketNote.
     *
     * @return array error ('' when fine), attachments ('' without pictures)
     */
    public static function attachments(array $urls): array
    {
        if (!$urls) {
            return ['error' => '', 'attachments' => ''];
        }
        $drawn = ClientAiImages::drawn($urls);
        $files = [];
        foreach ($drawn['pictures'] as $i => $p) {
            $files[] = ['name' => 'picture-' . ($i + 1) . '.' . $p['ext'], 'data' => base64_encode($p['bytes'])];
        }

        return ['error' => $drawn['error'], 'attachments' => $files ? base64_encode(json_encode($files)) : ''];
    }
}
