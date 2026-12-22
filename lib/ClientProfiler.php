<?php
/** @package Sahdev */

namespace SahdevCloud\Lib;

use WHMCS\Database\Capsule;

if (!defined("WHMCS")) {
    die("This file cannot be accessed directly");
}

require_once __DIR__ . '/ClientMemory.php';
require_once __DIR__ . '/ContextEngine.php';
require_once __DIR__ . '/ConversationMemory.php';

/**
 * "Ask Sahdev to profile": the whole history of a client is read by the AI, oldest first and in parts, and what it
 * learns goes to ClientMemory. One part per step(): the open page asks for the next one, the cron goes on without it.
 * Staff notes and money facts have parts of their own, and everything learned from those is staff only.
 * Also teaches the memory from quiet customer AI assistant chats, which have no conversation note of their own.
 */
class ClientProfiler
{
    const TYPES = ['ticket', 'chat', 'client_ai'];
    const PART_BYTES = 200000; // Sahdev Cloud reads up to 300,000 with its own labels
    const PART_CONVERSATIONS = 100; // the answer holds one mood for each, and learn() reads 100
    const PART_MESSAGES = 900;
    const MESSAGE_CHARS = 4000;
    const READ = 200;
    const ITEMS = 40;
    const ASK_SECONDS = 180; // Cloud gives each of its two models 85
    const TRIES = 3;
    const CRON_SECONDS = 45;
    const START = ['at' => '1000-01-01 00:00:00', 'rank' => 0, 'id' => 0, 'after' => null, 'notes' => 0, 'fails' => 0, 'half' => 0, 'error' => ''];
    /** The only account facts a part may hold whose items can reach a client reply. */
    const OPEN_FACTS = ['Client since', 'Active services', 'Active domains'];

    // ------------------------------------------------------------------ staff: count, start, stop, progress

    /** What a profile of these clients would read, shown before it starts. */
    public static function count(array $ids): array
    {
        $out = ['clients' => 0, 'conversations' => 0, 'requests' => 0];
        foreach (self::ids($ids) as $id) {
            $n = 0;
            $bytes = 0;
            foreach (self::TYPES as $type) {
                $n += self::sum(function () use ($type, $id) { return self::query($type, $id)->count(); });
                $bytes += self::sum(function () use ($type, $id) { return self::bytes($type, $id); });
            }
            $notes = self::sum(function () use ($id) { return self::notesQuery($id)->sum(Capsule::raw('LENGTH(n.message)')); })
                + self::sum(function () use ($id) { return Capsule::table('tblclients')->where('id', $id)->sum(Capsule::raw('LENGTH(notes)')); });
            $out['clients']++;
            $out['conversations'] += $n;
            $out['requests'] += (int) max(ceil($bytes / self::PART_BYTES), ceil($n / self::PART_CONVERSATIONS)) + (int) ceil($notes / self::PART_BYTES);
        }

        return $out;
    }

    /** Start, or go on where it was stopped. Paused clients are left out. Returns how many were started. */
    public static function start(array $ids, int $adminId): int
    {
        $started = 0;
        foreach (self::ids($ids) as $id) {
            $p = ClientMemory::profile($id);
            if ($p && (!empty($p->paused) || $p->build_state === 'on')) {
                continue;
            }
            $values = ['build_state' => 'on', 'built_by' => $adminId];
            if (!$p || $p->build_state !== 'stopped') {
                $values += ['build_cursor' => null, 'build_done' => 0, 'build_total' => self::count([$id])['conversations']];
            }
            Capsule::table(ClientMemory::PROFILES)->updateOrInsert(['client_id' => $id], $values);
            $started++;
        }

        return $started;
    }

    /** Stop one client, or all with 0. Its place is kept. */
    public static function stop(int $clientId = 0): void
    {
        $q = self::waiting();
        if ($clientId > 0) {
            $q->where('client_id', $clientId);
        }
        $q->update(['build_state' => 'stopped']);
    }

    /** For the client's panel. */
    public static function state(int $clientId): array
    {
        $p = ClientMemory::profile($clientId);
        $admin = $p && (int) $p->built_by > 0 ? Capsule::table('tbladmins')->where('id', (int) $p->built_by)->first(['firstname', 'lastname']) : null;

        return ['state' => (string) ($p->build_state ?? ''), 'done' => (int) ($p->build_done ?? 0), 'total' => max((int) ($p->build_total ?? 0), (int) ($p->build_done ?? 0)),
            'at' => substr((string) ($p->built_at ?? ''), 0, 16), 'by' => $admin ? trim($admin->firstname . ' ' . $admin->lastname) : '', 'error' => self::cursor($p)['error']];
    }

    /** For the page with all clients. */
    public static function queue(): array
    {
        if (!ClientMemory::ready()) {
            return ['left' => 0];
        }
        $p = self::waiting()->orderBy('build_done', 'desc')->orderBy('id')->first();
        $c = $p ? Capsule::table('tblclients')->where('id', $p->client_id)->first(['firstname', 'lastname', 'companyname']) : null;

        return ['left' => self::waiting()->count(), 'name' => $c ? (trim($c->firstname . ' ' . $c->lastname) ?: (string) $c->companyname) : '',
            'done' => (int) ($p->build_done ?? 0), 'total' => max((int) ($p->build_total ?? 0), (int) ($p->build_done ?? 0))];
    }

    // ------------------------------------------------------------------ the work

    /**
     * Read one part of this client, or of the next one waiting with 0. One part at a time in the whole WHMCS.
     * @return bool false when there was nothing to do, another request is reading, or Cloud did not answer
     */
    public static function step(int $clientId = 0): bool
    {
        if (!ContextEngine::hasClientMemory() || !ClientMemory::ready() || !DiagnosticLock::acquire('client_profile', true)) {
            return false;
        }
        try {
            $q = self::waiting();
            if ($clientId > 0) {
                $q->where('client_id', $clientId);
            }
            $p = $q->orderBy('build_done', 'desc')->orderBy('id')->first();

            return $p ? self::readPart($p) : false;
        } finally {
            DiagnosticLock::release('client_profile');
        }
    }

    private static function readPart($p): bool
    {
        $id = (int) $p->client_id;
        $c = self::cursor($p);
        // After a failure the same place is tried with a smaller part: a long one may be what failed. The rest of the
        // profile keeps that size, so a slow model does not fail (and cost) again on every part.
        $part = self::part($id, $c, self::PART_BYTES >> $c['half']);
        if (!$part['messages']) {
            Capsule::table(ClientMemory::PROFILES)->where('id', $p->id)->where('build_state', 'on')
                ->update(['build_state' => '', 'build_cursor' => null, 'build_done' => (int) $p->build_done + $part['done'], 'built_at' => date('Y-m-d H:i:s')]);
            ModuleLogger::info('client_memory', "Full profile of client {$id} is ready, asked by admin {$p->built_by}.");

            return true;
        }
        // The first part of a profile starts the answering instructions again, from the whole history.
        $fresh = !$part['staff_only'] && $c['at'] === self::START['at'];
        $known = ClientMemory::known($id, (string) $part['person'], $part['staff_only'], $fresh);
        $asked = date('Y-m-d H:i:s');
        try {
            $result = self::ask($part['messages'], $known, self::facts($id, $part['staff_only']));
            $saved = ClientMemory::learn($id, $result, $part['sources'], ['known' => array_column($known, 'id'), 'max' => self::ITEMS, 'staff_only' => $part['staff_only'], 'fresh_style' => $fresh, 'asked' => $asked]);
        } catch (\Throwable $e) {
            // A database message holds the client's text: only its code is kept.
            $why = $e instanceof \PDOException ? 'The database did not save it (' . $e->getCode() . ').' : $e->getMessage();
            $c['fails']++;
            $c['half'] = min(self::TRIES, $c['half'] + 1);
            $c['error'] = '';
            $values = [];
            if ($c['fails'] >= self::TRIES) {
                $c = ['fails' => 0, 'half' => 0, 'error' => mb_substr($why, 0, 300, 'UTF-8')] + $c;
                $values = ['build_state' => 'stopped'];
            }
            Capsule::table(ClientMemory::PROFILES)->where('id', $p->id)->where('forgot_at', $p->forgot_at)->update($values + ['build_cursor' => json_encode($c)]);
            ModuleLogger::warning('client_memory', "A part of the profile of client {$id} was not read: " . $why);

            return false;
        }
        if ($saved < 0) {
            return true; // forgotten, paused or deleted while Cloud was reading: after a pause this part is read again
        }
        // The state is left alone: staff may have pressed Stop meanwhile.
        Capsule::table(ClientMemory::PROFILES)->where('id', $p->id)->where('forgot_at', $p->forgot_at)->update(['build_cursor' => json_encode(['fails' => 0, 'error' => ''] + $part['cursor']), 'build_done' => (int) $p->build_done + $part['done']]);

        return true;
    }

    /** Cron: quiet assistant chats, then the waiting profiles, for a limited time. */
    public static function cron(): array
    {
        $until = microtime(true) + self::CRON_SECONDS;
        $chats = self::assistantChats($until);
        $parts = 0;
        while (microtime(true) < $until && self::step()) {
            $parts++;
        }

        return ['assistant_chats' => $chats, 'profile_parts' => $parts];
    }

    /** Assistant chats that are quiet for 10 minutes and have something new teach what they hold. */
    private static function assistantChats(float $until): int
    {
        if (!ContextEngine::hasClientMemory() || !ClientMemory::ready() || !Capsule::schema()->hasTable(ClientAi::CHATS) || !Capsule::schema()->hasColumn(ClientAi::CHATS, 'learned_upto')) {
            return 0;
        }
        $n = 0;
        $rows = Capsule::table(ClientAi::CHATS . ' as c')->where('c.status', '<>', 'deleted')->where('c.updated_at', '<', time() - 600)->where('c.updated_at', '>', time() - 3 * 86400)
            ->whereExists(function ($q) { $q->select(Capsule::raw(1))->from(ClientAi::MESSAGES . ' as m')->whereRaw('m.chat_id = c.id')->whereRaw('m.id > c.learned_upto')->where('m.role', 'user'); })
            ->orderBy('c.updated_at')->limit(20)->get(['c.*']);
        foreach ($rows as $chat) {
            if (microtime(true) >= $until) {
                break;
            }
            $conv = self::conversation('client_ai', $chat);
            $learn = ClientMemory::learnContext((object) ['client_id' => $chat->client_id, 'person' => $conv['person'], 'ended_at' => $conv['ended']]);
            $messages = [self::head($conv)];
            $upto = (int) $chat->learned_upto;
            $used = 0;
            foreach (self::messages('client_ai', $conv['id'], $upto) as $m) {
                if ($used > 0 && $used + strlen($m['message']) > self::PART_BYTES) {
                    break; // the rest is for the next run
                }
                $used += strlen($m['message']) + 60;
                $upto = $m['id'];
                $messages[] = $m;
            }
            // shortcut: marked before Cloud is asked, so a chat that fails teaches nothing until it goes on; add tries if that is seen.
            Capsule::table(ClientAi::CHATS)->where('id', $chat->id)->update(['learned_upto' => $upto]);
            if (!$learn || count($messages) < 2) {
                continue;
            }
            $asked = date('Y-m-d H:i:s');
            try {
                $result = self::ask($messages, $learn['known'], '');
            } catch (\Throwable $e) {
                ModuleLogger::warning('client_memory', "Assistant chat {$chat->id} taught nothing: " . $e->getMessage());
                break;
            }
            if (ClientMemory::learn((int) $chat->client_id, $result, ['client_ai:' . $conv['id'] => ['at' => $conv['ended'], 'person' => $conv['person']]],
                ['known' => array_column($learn['known'], 'id'), 'asked' => $asked]) >= 0) {
                $n++;
            }
        }

        return $n;
    }

    /** One request to Sahdev Cloud. Never through its batch queue, which stores the text. */
    private static function ask(array $messages, array $known, string $facts): array
    {
        require_once __DIR__ . '/Cloud/CloudProvider.php';
        $cloud = Cloud\CloudProvider::current();
        if (!$cloud) {
            throw new \RuntimeException('Sahdev Cloud is not connected.');
        }

        return $cloud->summarize(Cloud\CloudProvider::context(['subject' => 'Client history', 'client_name' => 'Customer', 'purpose' => 'client_profile', 'known' => $known,
            'services_summary' => $facts, 'messages' => array_map(function ($m) { return ['admin' => $m['admin'], 'date' => $m['date'], 'message' => $m['message']]; }, $messages)]), self::ASK_SECONDS);
    }

    // ------------------------------------------------------------------ what is read

    /**
     * The next messages after the cursor, in date order over tickets, live chats and assistant chats; then the staff notes.
     * @return array messages, sources (for ClientMemory::learn), cursor (the place after them), done (conversations finished), person, staff_only
     */
    private static function part(int $clientId, array $c, int $max): array
    {
        $out = ['messages' => [], 'sources' => [], 'done' => 0, 'person' => '', 'staff_only' => false];
        $onePerson = ConversationMemory::scope() === 'contact';
        $used = 0;
        while (count($out['sources']) < self::PART_CONVERSATIONS >> $c['half']) {
            $conv = self::next($clientId, $c);
            if (!$conv && $c['after'] !== null) {
                $c['after'] = null; // it was deleted while being read
                continue;
            }
            if (!$conv) {
                return $out['messages'] ? $out + ['cursor' => $c] : self::notesPart($clientId, $c, $max) + $out;
            }
            // "Only the same person": one contact's words are never compared with another's.
            if ($onePerson && $out['messages'] && $conv['person'] !== $out['person']) {
                break;
            }
            $c = ['at' => $conv['at'], 'rank' => $conv['rank'], 'id' => $conv['id'], 'after' => $c['after'] ?? -1] + $c;
            $list = self::messages($conv['type'], $conv['id'], $c['after']);
            foreach ($list as $m) {
                $size = strlen($m['message']) + 60;
                if ($out['messages'] && ($used + $size + 200 > $max || count($out['messages']) >= self::PART_MESSAGES)) {
                    break 2;
                }
                if (!isset($out['sources'][$conv['key']])) {
                    $out['sources'][$conv['key']] = ['at' => $conv['ended'], 'person' => $conv['person']];
                    $out['messages'][] = self::head($conv);
                    $out['person'] = $conv['person'];
                    $used += 200;
                }
                $out['messages'][] = $m;
                $used += $size;
                $c['after'] = $m['id'];
            }
            if (count($list) < self::READ) {
                $c['after'] = null;
                $out['done']++;
            }
        }

        return $out + ['cursor' => $c];
    }

    /** Staff notes: on the client first, then on the tickets in the order they were written. Sahdev's own drafts are left out. */
    private static function notesPart(int $clientId, array $c, int $max): array
    {
        $out = ['messages' => [], 'sources' => [], 'staff_only' => true];
        $rows = [];
        if ($c['notes'] === 0) {
            $own = trim((string) Capsule::table('tblclients')->where('id', $clientId)->value('notes'));
            if ($own !== '') {
                $rows[] = (object) ['id' => 0, 'ticketid' => 0, 'date' => date('Y-m-d H:i:s'), 'message' => $own];
            }
        }
        foreach (self::notesQuery($clientId)->where('n.id', '>', $c['notes'])->orderBy('n.id')->limit(self::READ)->get(['n.id', 'n.ticketid', 'n.date', 'n.message']) as $r) {
            $rows[] = $r;
        }
        $used = 0;
        $last = '';
        foreach ($rows as $r) {
            $text = AutopilotDrafts::body((string) $r->message) === null ? self::text((string) $r->message) : '';
            if ($out['messages'] && $used + strlen($text) + 200 > $max) {
                break;
            }
            $c['notes'] = max(1, (int) $r->id);
            if ($text === '') {
                continue;
            }
            $key = 'notes:' . (int) $r->ticketid;
            if ($key !== $last) {
                $out['messages'][] = self::head(['key' => $key, 'at' => (string) $r->date, 'title' => (int) $r->ticketid ? 'Staff notes on a ticket' : 'Staff notes on the client']);
            }
            $last = $key;
            $out['sources'][$key] = ['at' => (string) $r->date, 'person' => ''];
            $out['messages'][] = ['id' => (int) $r->id, 'admin' => true, 'date' => (string) $r->date, 'message' => $text];
            $used += strlen($text) + 200;
        }
        if (!$out['messages'] && count($rows) >= self::READ) {
            return self::notesPart($clientId, $c, $max); // a page with nothing but drafts
        }

        return $out + ['cursor' => $c];
    }

    /** The conversation after the cursor, or the one the cursor is in the middle of. */
    private static function next(int $clientId, array $c)
    {
        $best = null;
        foreach (self::TYPES as $rank => $type) {
            if ($c['after'] !== null && $rank !== $c['rank']) {
                continue;
            }
            try {
                $q = self::query($type, $clientId);
                $col = $type === 'ticket' ? 'date' : 'created_at';
                if ($c['after'] !== null) {
                    $q->where('id', $c['id']);
                } else {
                    $at = $type === 'client_ai' ? (int) strtotime($c['at']) : $c['at'];
                    $id = $rank < $c['rank'] ? PHP_INT_MAX : ($rank === $c['rank'] ? $c['id'] : 0);
                    $q->where(function ($w) use ($col, $at, $id) {
                        $w->where($col, '>', $at)->orWhere(function ($s) use ($col, $at, $id) { $s->where($col, $at)->where('id', '>', $id); });
                    });
                }
                $row = $q->orderBy($col)->orderBy('id')->first();
            } catch (\Throwable $e) {
                $row = null; // this WHMCS has no such table
            }
            $conv = $row ? ['rank' => $rank] + self::conversation($type, $row) : null;
            if ($conv && (!$best || $conv['at'] < $best['at'])) {
                $best = $conv;
            }
        }

        return $best;
    }

    private static function conversation(string $type, $r): array
    {
        $out = ['type' => $type, 'id' => (int) $r->id, 'key' => $type . ':' . (int) $r->id, 'title' => trim((string) $r->title)];
        if ($type === 'ticket') {
            return $out + ['at' => (string) $r->date, 'ended' => self::date($r->lastreply) ?: (string) $r->date, 'person' => ConversationMemory::ticketPerson($r)];
        }
        if ($type === 'chat') {
            return $out + ['at' => (string) $r->created_at, 'ended' => self::date($r->last_message_at) ?: (string) $r->created_at, 'person' => ConversationMemory::chatPerson(json_decode((string) $r->metadata_json, true))];
        }

        return $out + ['at' => date('Y-m-d H:i:s', (int) $r->created_at), 'ended' => date('Y-m-d H:i:s', (int) $r->updated_at), 'person' => (int) $r->user_id > 0 ? 'u' . (int) $r->user_id : ''];
    }

    /** Up to READ messages after message id $after, oldest first (-1: from the start). */
    private static function messages(string $type, int $id, int $after): array
    {
        $out = [];
        if ($type === 'client_ai') {
            foreach (Capsule::table(ClientAi::MESSAGES)->where('chat_id', $id)->where('id', '>', $after)->whereIn('role', ['user', 'assistant'])->orderBy('id')->limit(self::READ)->get(['id', 'role', 'text', 'created_at']) as $m) {
                $out[] = ['id' => (int) $m->id, 'admin' => $m->role !== 'user', 'date' => date('Y-m-d H:i', (int) $m->created_at), 'message' => self::text(FixAgent::redact((string) $m->text))];
            }

            return $out;
        }
        foreach (ConversationMemory::messagesAfter($type, $id, $after, self::READ) as $m) {
            $out[] = ['id' => (int) $m['id'], 'admin' => (bool) $m['staff'], 'date' => (string) $m['at'], 'message' => ($m['staff'] ? $m['who'] . ': ' : '') . ContextText::clip($m['text'], self::MESSAGE_CHARS)];
        }

        return $out;
    }

    /** The line Sahdev Cloud reads the source of the following messages from (contracts/v1 "Learning"). */
    private static function head(array $conv): array
    {
        return ['id' => 0, 'admin' => true, 'date' => $conv['at'], 'message' => '[SOURCE ' . $conv['key'] . ' ' . substr($conv['at'], 0, 10) . "]\n" . ContextText::hideSecrets(ContextText::line($conv['title'], 200))];
    }

    private static function facts(int $clientId, bool $staffOnly): string
    {
        $out = [];
        foreach (ClientMemory::facts(ClientMemory::numbers($clientId)) as $f) {
            if ($staffOnly || in_array($f[0], self::OPEN_FACTS, true)) {
                $out[] = $f[0] . ': ' . $f[1];
            }
        }

        return implode("\n", $out);
    }

    // ------------------------------------------------------------------ helpers

    private static function query(string $type, int $clientId)
    {
        if ($type === 'ticket') {
            return Capsule::table('tbltickets')->where('userid', $clientId);
        }
        if ($type === 'chat') {
            return Capsule::table('tblsahdevcli_chat_sessions')->where('client_id', $clientId)->where('session_type', 'client_livechat');
        }

        return Capsule::table(ClientAi::CHATS)->where('client_id', $clientId)->where('status', '<>', 'deleted');
    }

    private static function bytes(string $type, int $clientId): int
    {
        $ids = self::query($type, $clientId)->select('id');
        if ($type === 'ticket') {
            return (int) self::query('ticket', $clientId)->sum(Capsule::raw('LENGTH(message)')) + (int) Capsule::table('tblticketreplies')->whereIn('tid', $ids)->sum(Capsule::raw('LENGTH(message)'));
        }

        return $type === 'chat' ? (int) Capsule::table('tblsahdevcli_chat_messages')->whereIn('session_id', $ids)->sum(Capsule::raw('LENGTH(message_text)'))
            : (int) Capsule::table(ClientAi::MESSAGES)->whereIn('chat_id', $ids)->whereIn('role', ['user', 'assistant'])->sum(Capsule::raw('LENGTH(text)'));
    }

    private static function notesQuery(int $clientId)
    {
        return Capsule::table('tblticketnotes as n')->join('tbltickets as t', 't.id', '=', 'n.ticketid')->where('t.userid', $clientId);
    }

    private static function waiting()
    {
        return Capsule::table(ClientMemory::PROFILES)->where('client_id', '>', 0)->where('build_state', 'on');
    }

    private static function cursor($p): array
    {
        $c = json_decode((string) ($p->build_cursor ?? ''), true);

        return (is_array($c) ? $c : []) + self::START;
    }

    /** Existing clients only. */
    private static function ids(array $ids): array
    {
        $out = [];
        foreach (Capsule::table('tblclients')->whereIn('id', array_slice(array_unique(array_map('intval', $ids)), 0, 200))->orderBy('id')->pluck('id') as $id) {
            $out[] = (int) $id;
        }

        return ClientMemory::ready() ? $out : [];
    }

    private static function sum(callable $q): int
    {
        try {
            return (int) $q();
        } catch (\Throwable $e) {
            return 0; // this WHMCS has no such table
        }
    }

    private static function text(string $raw): string
    {
        return ContextText::clip(ContextText::hideSecrets(ContextText::clean(strip_tags(str_replace(['<br>', '<br/>', '<br />', '</p>'], "\n", $raw)))), self::MESSAGE_CHARS);
    }

    private static function date($value): string
    {
        return $value && (int) strtotime((string) $value) > 0 ? (string) $value : '';
    }
}
