<?php
namespace SahdevCloud\Lib;

use WHMCS\Database\Capsule;
use WHMCS\User\Admin;

/** Editing a draft must never write to a public ticket reply. */
final class AutopilotDrafts
{
    const PREFIX = "[Sahdev Autopilot Draft] Review before sending - Draft Mode is ON\n\n---\n\n";

    public static function body(string $message): ?string
    {
        $message = str_replace("\r\n", "\n", $message);
        if (strpos($message, self::PREFIX) !== 0) {
            return null;
        }
        return substr($message, strlen(self::PREFIX));
    }

    private static function authorize(int $ticketId, int $adminId): void
    {
        $admin = Admin::find($adminId);
        if (!$admin || $admin->isDisabled || !$admin->hasPermission('View Support Ticket')
            || !PermissionService::hasPermission($adminId, PermissionService::PERM_TICKET_AI)) {
            throw new \RuntimeException('You do not have permission to access this draft.', 403);
        }
        $ticket = Capsule::table('tbltickets')->where('id', $ticketId)->first(['id', 'did', 'flag']);
        if (!$ticket) {
            throw new \RuntimeException('Ticket not found.', 404);
        }
        $departments = array_map('intval', $admin->getSupportDepartmentIds());
        if (!in_array((int) $ticket->did, $departments, true)
            && !((int) $ticket->flag === $adminId && $admin->hasPermission('View Flagged Tickets'))) {
            throw new \RuntimeException('You do not have access to this ticket department.', 403);
        }
    }

    private static function noteQuery(int $ticketId, int $noteId)
    {
        // Use the same note table as WHMCS. Never fall back to tblticketreplies.
        return Capsule::table('tblticketnotes')->where('ticketid', $ticketId)->where('id', $noteId);
    }

    private static function payload(int $noteId, string $body, string $message): array
    {
        // WHMCS bundles this Markdown parser. The browser also allowlists the
        // generated HTML before using it in a rich editor or note preview.
        $parser = new \Michelf\MarkdownExtra();
        $parser->no_markup = true;
        return ['note_id' => $noteId, 'body' => $body, 'html' => $parser->transform($body),
            'revision' => hash('sha256', $message)];
    }

    public static function read(int $ticketId, int $noteId, int $adminId): array
    {
        self::authorize($ticketId, $adminId);
        $note = self::noteQuery($ticketId, $noteId)->first(['id', 'message']);
        $body = $note ? self::body((string) $note->message) : null;
        if ($body === null) {
            throw new \RuntimeException('This Sahdev Autopilot draft no longer exists.', 404);
        }
        return self::payload($noteId, $body, $note->message);
    }

    public static function save(int $ticketId, int $noteId, int $adminId, string $body, string $revision): array
    {
        self::authorize($ticketId, $adminId);
        if (trim($body) === '') {
            throw new \InvalidArgumentException('The draft cannot be empty.', 422);
        }
        $message = self::PREFIX . $body;
        // WHMCS stores notes in a TEXT column (the limit is bytes, not characters).
        if (strlen($message) > 65535) {
            throw new \InvalidArgumentException('The draft is too long to save as a ticket note.', 422);
        }
        $result = self::payload($noteId, $body, $message);
        Capsule::connection()->transaction(function () use ($ticketId, $noteId, $message, $revision) {
            $note = self::noteQuery($ticketId, $noteId)->lockForUpdate()->first(['id', 'message']);
            if (!$note || self::body((string) $note->message) === null) {
                throw new \RuntimeException('This Sahdev Autopilot draft no longer exists.', 404);
            }
            if (!hash_equals(hash('sha256', $note->message), $revision)) {
                throw new \RuntimeException('Another administrator changed this draft. Copy your edits, cancel, and reopen Edit to load the latest version.', 409);
            }
            self::noteQuery($ticketId, $noteId)->update(['message' => $message, 'editor' => 'markdown']);
        });
        if (function_exists('logActivity')) {
            logActivity('Sahdev Autopilot draft note #' . $noteId . ' edited on ticket #' . $ticketId . ' by admin #' . $adminId);
        }
        return $result;
    }

    /** A reply or another note added after the draft: the draft may no longer fit the ticket. */
    private static function changedSince(int $ticketId, $note): bool
    {
        // A reply in the same second as the draft counts as newer: refusing is the safe side.
        return Capsule::table('tblticketnotes')->where('ticketid', $ticketId)->where('id', '>', (int) $note->id)->exists()
            || Capsule::table('tblticketreplies')->where('tid', $ticketId)->where('date', '>=', (string) $note->date)->exists();
    }

    /** The ticket's draft note id when its newest note is a draft and nothing was added after it; 0 otherwise. */
    public static function current(int $ticketId): int
    {
        $note = Capsule::table('tblticketnotes')->where('ticketid', $ticketId)->orderBy('id', 'desc')->first(['id', 'message', 'date']);
        if (!$note || self::body((string) $note->message) === null || self::changedSince($ticketId, $note)) {
            return 0;
        }
        return (int) $note->id;
    }

    /**
     * Staff app "Send draft" (mobile_autopilot_send): sends the draft exactly as stored, as a public reply through
     * the app's reply path, and removes the draft note. Refuses with 409 when the ticket moved on since the draft
     * (or the draft changed since the phone read it), 404 when the draft is gone, 403 outside the admin's departments.
     */
    public static function send(int $ticketId, int $noteId, int $adminId, string $revision = ''): array
    {
        self::authorize($ticketId, $adminId);
        $note = self::noteQuery($ticketId, $noteId)->first();
        $body = $note ? self::body((string) $note->message) : null;
        if ($body === null) {
            throw new \RuntimeException('This Sahdev Autopilot draft no longer exists.', 404);
        }
        if (($revision !== '' && !hash_equals(hash('sha256', (string) $note->message), $revision)) || self::changedSince($ticketId, $note)) {
            throw new \RuntimeException('Ticket changed, open to review.', 409);
        }
        // Claim the draft by removing it, so a second tap or a second phone finds no draft and sends nothing.
        if (self::noteQuery($ticketId, $noteId)->where('message', (string) $note->message)->delete() !== 1) {
            throw new \RuntimeException('This Sahdev Autopilot draft no longer exists.', 404);
        }
        try {
            $res = MobileApiService::replyTicket($adminId, $ticketId, $body);
        } catch (\Throwable $e) {
            Capsule::table('tblticketnotes')->insert((array) $note); // an error in WHMCS must not lose the draft
            throw $e;
        }
        if (($res['status'] ?? '') !== 'success') {
            Capsule::table('tblticketnotes')->insert((array) $note); // the draft comes back as it was
            throw new \RuntimeException((string) ($res['message'] ?? 'WHMCS did not send the reply.'), 502);
        }
        if (function_exists('logActivity')) {
            logActivity('Sahdev Autopilot draft note #' . $noteId . ' sent as a reply on ticket #' . $ticketId . ' by admin #' . $adminId . ' from the staff app');
        }
        return $res;
    }
}
