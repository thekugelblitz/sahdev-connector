<?php

namespace SahdevCloud\Lib;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

use WHMCS\Database\Capsule;

require_once __DIR__ . '/ChangeSteps.php';

/**
 * 6.10.39: the history of changes in hosting accounts, told twice from the same journal (AccountTransaction).
 *
 * The client reads forClient(): a fixed list of fields, only for their own client id, in words made here. The staff read
 * AccountTransaction::entries() and details(): what was sent, what came back, and what the AI found. That record is a
 * table of its own, so no query of the client area can bring it along (docs/change-history.md says who sees what).
 */
final class ChangeHistory
{
    /** Staff only. Never read it for a page a client can open. */
    const TABLE = 'tblsahdevcli_change_details';
    const KEEP_DAYS = 90;
    /** JSON bytes of one record before it is packed. */
    const MAX_BYTES = 200000;
    const SAID_CHARS = 4000;

    public static function ensureSchema(): void
    {
        try {
            $schema = Capsule::schema();
            if (!$schema->hasTable(self::TABLE)) {
                $schema->create(self::TABLE, function ($t) {
                    $t->engine = 'InnoDB';
                    $t->increments('id');
                    // look: before the offer; run: the change itself; check: the look after it; undo, redo: Sahdev Cloud's answer.
                    $t->string('kind', 16);
                    $t->integer('proposal_id')->unsigned()->default(0)->index();
                    $t->integer('op_id')->unsigned()->default(0)->index();
                    $t->mediumText('data')->nullable();
                    $t->integer('created_at')->unsigned()->default(0)->index();
                });
            }
        } catch (\Throwable $e) {
            // Without the table nothing is kept; the change itself does not depend on it.
        }
    }

    // ------------------------------------------------------------------ staff only

    /** Keeps what a change was made from, masked, packed and encrypted. Never throws: the change is worth more than its record. */
    public static function keep(string $kind, int $proposalId, int $opId, array $data): void
    {
        if (!$data || ($proposalId <= 0 && $opId <= 0)) {
            return;
        }
        try {
            self::ensureSchema();
            $data = self::mask($data);
            $json = '';
            foreach ([6000, 2000, 500, 100] as $chars) {
                $json = (string) json_encode(self::cut($data, $chars), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
                if (strlen($json) <= self::MAX_BYTES) {
                    break;
                }
            }
            if (strlen($json) > self::MAX_BYTES) { // many short strings: shortening cannot help, keep a note instead of an oversized row
                $json = (string) json_encode(['note' => 'The record was too large to keep (' . strlen($json) . ' bytes).']);
            }
            Capsule::table(self::TABLE)->insert(['kind' => $kind, 'proposal_id' => $proposalId, 'op_id' => $opId,
                'data' => AccountTransaction::seal((string) gzcompress($json)), 'created_at' => AccountProposals::now()]);
        } catch (\Throwable $e) {
            ModuleLogger::log('warning', 'ChangeHistory', 'The record of a change could not be kept: ' . $e->getMessage());
        }
    }

    /** What is kept about one offer and the changes made from it, oldest first. @return array[] id, kind, op_id, at, data */
    public static function details(int $proposalId, int $opId): array
    {
        $out = [];
        try {
            foreach (['proposal_id' => $proposalId, 'op_id' => $opId] as $column => $id) {
                if ($id <= 0) {
                    continue;
                }
                foreach (Capsule::table(self::TABLE)->where($column, $id)->orderBy('id')->limit(30)->get() as $r) {
                    $json = @gzuncompress((string) AccountTransaction::unseal($r->data));
                    $out[(int) $r->id] = ['id' => (int) $r->id, 'kind' => (string) $r->kind, 'op_id' => (int) $r->op_id, 'at' => (int) $r->created_at,
                        'data' => (array) json_decode((string) $json, true)];
                }
            }
        } catch (\Throwable $e) {
            return [];
        }
        ksort($out);

        return array_values($out);
    }

    public static function prune(): void
    {
        if (Capsule::schema()->hasTable(self::TABLE)) {
            Capsule::table(self::TABLE)->where('created_at', '<', AccountProposals::now() - self::KEEP_DAYS * 86400)->delete();
        }
    }

    /** Values of passwords, keys and tokens never reach the record, whether they stand under an input's name, in a file or in JSON text. */
    public static function mask($v, string $key = '')
    {
        $secret = (bool) preg_match('/(pass(word|wd|phrase)?|secret|token|api[_-]?key|private[_-]?key|salt|_key)s?$/i', $key);
        if (is_array($v)) {
            $out = [];
            foreach ($v as $k => $x) {
                // A list or a set under a secret name ('passwords' => ['x'], 'token' => ['a' => 'x']) is secret all the way down.
                $out[$k] = self::mask($x, $secret || is_int($k) ? $key : (string) $k);
            }

            return $out;
        }
        if ($secret && $v !== '' && (is_string($v) || is_int($v) || is_float($v))) {
            return '[hidden]'; // a number is a secret too ('password' => 12345); a true/false flag is not
        }
        if (!is_string($v) || $v === '') {
            return $v;
        }
        // "DB_PASSWORD", "x" and "password":"x", also with the quotes escaped inside JSON text.
        $masked = preg_replace('/([A-Za-z0-9_]*(?:pass(?:word|wd)?|secret|token|api[_-]?key|salt|_key)[A-Za-z0-9_]*\\\\*["\']\s*(?:[:,]|=>)\s*\\\\*["\'])(?:(?!\\\\*["\']).)+/i', '$1[hidden]', $v);
        // AUTH_KEY=x and NONCE_SALT = "x", as an .env or .ini file writes them ("==" and "=>" are code, not a value).
        // FixAgent::redact below does the same for password=, secret=, token= and api_key=.
        $masked = preg_replace('/\b([A-Za-z0-9_]*(?:salt|_key)[A-Za-z0-9_]*\s*=(?![=>])\s*)(?:"[^"\r\n]*"|\'[^\'\r\n]*\'|\S+)/i', '$1[hidden]', (string) ($masked ?? $v));

        return FixAgent::redact((string) ($masked ?? $v));
    }

    private static function cut($v, int $chars)
    {
        if (is_array($v)) {
            return array_map(static function ($x) use ($chars) { return self::cut($x, $chars); }, $v);
        }

        return is_string($v) && mb_strlen($v) > $chars ? mb_substr($v, 0, $chars) . '… (' . mb_strlen($v) . ' characters)' : $v;
    }

    // ------------------------------------------------------------------ both

    /** The words Sahdev wrote to the client in the ticket, kept with the offer: the client read them there already. */
    public static function said(int $proposalId, string $column, string $text): void
    {
        try {
            $text = trim($text);
            Capsule::table(AccountProposals::TABLE)->where('id', $proposalId)
                ->update([$column === 'said_after' ? 'said_after' : 'said_before' => mb_strlen($text) > self::SAID_CHARS ? mb_substr($text, 0, self::SAID_CHARS - 1) . '…' : $text]);
        } catch (\Throwable $e) {
            // the ticket has the text
        }
    }

    /** The offer each change was made from: a change a client approved names it, one made again leads to the first. @return object[] by change id */
    public static function offers(array $rows): array
    {
        $ids = [];
        foreach ($rows as $row) {
            $id = (int) $row->id;
            for ($i = 0; $i < 10 && $row && (int) ($row->redo_of ?? 0) > 0; $i++) {
                $row = Capsule::table(AccountTransaction::TABLE)->where('id', (int) $row->redo_of)->first(['id', 'client_id', 'source', 'source_id', 'redo_of']);
            }
            if ($row && $row->source === 'customer' && (int) $row->source_id > 0) {
                $ids[$id] = [(int) $row->source_id, (int) $row->client_id];
            }
        }
        if (!$ids || !Capsule::schema()->hasTable(AccountProposals::TABLE)) {
            return [];
        }
        $found = $out = [];
        foreach (Capsule::table(AccountProposals::TABLE)->whereIn('id', array_values(array_unique(array_column($ids, 0))))->get() as $p) {
            $found[(int) $p->id] = $p;
        }
        foreach ($ids as $id => [$offer, $client]) {
            if (isset($found[$offer]) && (int) $found[$offer]->client_id === $client) {
                $out[$id] = $found[$offer];
            }
        }

        return $out;
    }

    /** The ticket each change belongs to: of its offer, or of the fix chat staff made it in. @return int[] by change id, 0 for none */
    public static function tickets(array $rows, array $offers): array
    {
        $out = $chats = [];
        foreach ($rows as $r) {
            $id = (int) $r->id;
            $out[$id] = isset($offers[$id]) ? (int) $offers[$id]->ticket_id : 0;
            if (!isset($offers[$id]) && in_array((string) ($r->via ?? ''), ['fix_chat', 'app'], true) && (int) $r->source_id > 0) {
                $chats[$id] = (int) $r->source_id;
            }
        }
        if ($chats && Capsule::schema()->hasTable(FixChat::CHATS)) {
            $of = [];
            foreach (Capsule::table(FixChat::CHATS)->whereIn('id', array_values(array_unique($chats)))->get(['id', 'ticket_id']) as $c) {
                $of[(int) $c->id] = (int) $c->ticket_id;
            }
            foreach ($chats as $id => $chat) {
                $out[$id] = $of[$chat] ?? 0;
            }
        }

        return $out;
    }

    // ------------------------------------------------------------------ client

    /** Whether a client may undo or redo this kind of line at all: a change staff made through MCP connectors only staff can take back. */
    public static function clientMay($op): bool
    {
        return (string) $op->kind !== 'mcp' || in_array((string) ($op->via ?? ''), ['client_ai', 'ticket'], true);
    }

    /** A client makes again only what a client undid: when staff or the site check undid it, there was a reason. */
    public static function clientMayRedo($op): bool
    {
        return self::clientMay($op) && strpos((string) ($op->undone_by ?? ''), 'customer ') === 0;
    }

    /**
     * The history as the client may read it. Only this client's lines, only these fields: no panel answer, no step, no
     * staff name, no account name. Everything new for staff goes into details(), not here.
     *
     * @param array $who AccountProposals::who()
     * @param int $id the entry a link asks for: the page it is on is returned
     * @return array{entries:array,total:int,page:int,pages:int}
     */
    public static function forClient(array $who, int $page = 1, int $id = 0, int $per = 10): array
    {
        $none = ['entries' => [], 'total' => 0, 'page' => 1, 'pages' => 1];
        $clientId = (int) ($who['client_id'] ?? 0);
        try {
            if ($clientId <= 0 || !Capsule::schema()->hasTable(AccountTransaction::TABLE)) {
                return $none;
            }
            $mine = static function () use ($clientId) {
                return Capsule::table(AccountTransaction::TABLE)->where('client_id', $clientId)->where('source', '!=', 'selftest');
            };
            $total = (int) $mine()->count();
            $pages = max(1, (int) ceil($total / $per));
            if ($id > 0 && $mine()->where('id', $id)->first(['id'])) {
                $page = intdiv((int) $mine()->where('id', '>', $id)->count(), $per) + 1;
            }
            $page = max(1, min($pages, $page));
            $rows = $ids = [];
            foreach ($mine()->orderBy('id', 'desc')->offset(($page - 1) * $per)->limit($per)->get(['id', 'client_id', 'domain', 'kind', 'label', 'status', 'one_way', 'opened_at',
                'touched_at', 'undo_until', 'approved_by', 'undone_by', 'source', 'source_id', 'via', 'redo_of', 'after_state', 'steps']) as $r) {
                $rows[] = $r;
                $ids[] = (int) $r->id;
            }
            if (!$rows) {
                return $none;
            }
            $offers = self::offers($rows);
            // Another user of the account sees the ticket and its words only with the owner's right to tickets.
            $ticketOf = !empty($who['owner']) || !empty($who['tickets']) ? self::tickets($rows, $offers) : [];
            $tickets = $redone = [];
            if (array_filter($ticketOf)) {
                foreach (Capsule::table('tbltickets')->whereIn('id', array_values(array_filter($ticketOf)))->where('userid', $clientId)->get(['id', 'tid', 'c']) as $t) {
                    $tickets[(int) $t->id] = ['tid' => (string) $t->tid, 'url' => 'viewticket.php?tid=' . rawurlencode((string) $t->tid) . '&c=' . rawurlencode((string) $t->c)];
                }
            }
            foreach (Capsule::table(AccountTransaction::TABLE)->whereIn('redo_of', $ids)->get(['id', 'redo_of']) as $x) {
                $redone[(int) $x->redo_of] = (int) $x->id;
            }
            $entries = [];
            $texts = self::seesText($who);
            foreach ($rows as $r) {
                $offer = $offers[(int) $r->id] ?? null;
                $entries[] = self::clientEntry($r, $offer, $tickets[$ticketOf[(int) $r->id] ?? 0] ?? null, $redone[(int) $r->id] ?? 0)
                    + ['steps' => $texts && $offer ? ChangeSteps::of((string) $offer->fix, $offer->input) : []];
            }

            return ['entries' => $entries, 'total' => $total, 'page' => $page, 'pages' => $pages];
        } catch (\Throwable $e) {
            ModuleLogger::error('Changes.Client', $e->getMessage());

            return ['failed' => true] + $none;
        }
    }

    /** 6.10.40: the text of a file is for the people who may approve or undo a change; the others see what was done, not the text. */
    private static function seesText(array $who): bool
    {
        return !empty($who['owner']) || AccountProposals::may($who, 'approve') || AccountProposals::may($who, 'undo');
    }

    /**
     * 6.10.40: one offer as its client sees it on the approval page. $row belongs to this client (AccountProposals::find()).
     *
     * @return array state, tone, text (what the state means), ticket, why (what we told them), steps (ChangeSteps::of()), entry (its line of forClient(), or null)
     */
    public static function forOffer($row, array $who): array
    {
        $entryId = $row->fix === 'undo' ? (int) $row->undo_of : ((int) $row->op_id ?: (int) $row->undo_of);
        $entry = null;
        foreach ($entryId > 0 ? self::forClient($who, 1, $entryId)['entries'] : [] as $c) {
            $entry = $c['id'] === $entryId ? $c : $entry;
        }
        $back = in_array($row->fix, ['undo', 'redo'], true);
        $steps = $back ? ($entry['steps'] ?? []) : (self::seesText($who) ? ChangeSteps::of((string) $row->fix, $row->input) : []);
        $ticket = null;
        if ((int) $row->ticket_id > 0 && (!empty($who['owner']) || !empty($who['tickets']))) {
            $t = Capsule::table('tbltickets')->where('id', (int) $row->ticket_id)->where('userid', (int) $row->client_id)->first(['tid', 'c']);
            $ticket = $t ? ['tid' => (string) $t->tid, 'url' => 'viewticket.php?tid=' . rawurlencode((string) $t->tid) . '&c=' . rawurlencode((string) $t->c)] : null;
        }
        [$state, $tone, $text] = self::offerState($row, $entry);

        return ['state' => $state, 'tone' => $tone, 'text' => $text, 'ticket' => $ticket, 'why' => $ticket ? trim((string) ($row->said_before ?? '')) : '', 'steps' => $steps, 'entry' => $entry];
    }

    private static function offerState($row, ?array $entry): array
    {
        $undo = $row->fix === 'undo';
        $help = (int) $row->ticket_id > 0 ? 'Our support team answers in your ticket.' : 'Please ask us in a ticket.';
        $status = $row->status === 'offered' && (int) $row->expires_at <= AccountProposals::now() ? 'expired' : (string) $row->status;
        switch ($status) {
            case 'offered':
                return ['Waiting for your approval', 'wait', 'Nothing changes until you approve it.'];
            case 'waiting':
                return ['Approved', 'wait', 'Our support team starts the change.'];
            case 'approved':
            case 'running':
                return ['Running now', 'run', 'This runs now. The page refreshes by itself.'];
            case 'declined':
                return ['Declined', 'off', 'Nothing was changed.'];
            case 'expired':
                return ['The offer has ended', 'off', 'Nothing was changed. Ask us ' . ((int) $row->ticket_id > 0 ? 'in your ticket' : 'in a ticket') . ' to offer it again.'];
            case 'withdrawn':
                return ['No longer offered', 'off', 'Nothing was changed.'];
        }
        if ($undo) {
            return $status === 'done' && $entry && $entry['state'] === self::CLIENT_STATES['undone'][0]
                ? ['Undone', 'ok', 'It is as it was before the change.'] : ['Not undone', 'bad', 'The change is still there. ' . $help];
        }
        // An offer of several steps that stopped on the way: the journal line is that of one step only.
        $events = array_column((array) json_decode((string) $row->events, true), 'what');
        $ran = preg_grep('/^(Ran|Not done): (failed|stuck)/', $events);
        if ($ran && count((array) json_decode((string) $row->input, true)) > 1 && $row->fix === 'mcp') {
            return ['Not finished', 'bad', 'Not every step worked. ' . $help];
        }
        if ($status === 'done' && $entry) {
            return [$entry['state'], $entry['tone'], $entry['result'] . ($entry['tone'] === 'bad' ? ' ' . $help : '')];
        }

        return $status === 'done' ? ['Done', 'ok', 'The change was made.'] : ['Not done', 'bad', 'This was not done. ' . $help];
    }

    /** What a line's state means to a client: a word, its colour, a sentence. The journal's own result text can hold a panel error. */
    const CLIENT_STATES = [
        'open' => ['In progress', 'wait', 'The change is running now.'],
        'undoing' => ['Being undone', 'wait', 'The undo is running now.'],
        'kept' => ['Done', 'ok', 'The change was made.'],
        'closed' => ['Done', 'ok', 'The change was made.'],
        'done' => ['Done', 'ok', 'The change was made.'],
        'undone' => ['Undone', 'off', 'The change was undone. It is as it was before.'],
        'failed' => ['Not changed', 'bad', 'The change did not work.'],
        'stuck' => ['Our team is checking it', 'wait', 'We could not confirm the result by ourselves. Our support team is looking at it.'],
    ];

    private static function clientEntry($r, $offer, ?array $ticket, int $redoneAs): array
    {
        $status = isset(self::CLIENT_STATES[$r->status]) ? (string) $r->status : 'closed';
        [$state, $tone, $result] = self::CLIENT_STATES[$status];
        $open = (int) $r->undo_until > AccountProposals::now();
        $events = [];
        if ($offer && (int) $offer->approved_at > 0) {
            $events[] = ['at' => (int) $offer->approved_at, 'what' => 'Approved with the PIN by ' . $offer->approved_by];
        }
        $events[] = ['at' => (int) $r->opened_at, 'what' => $status === 'failed' ? 'Tried, but it did not work' : ((int) $r->redo_of > 0 ? 'Made again' : 'Changed')];
        $marked = false;
        foreach ((array) json_decode((string) $r->steps, true) as $s) {
            if (in_array($s['ev'] ?? '', ['undone', 'redone'], true)) { // every other step is for staff
                $events[] = ['at' => (int) ($s['at'] ?? 0), 'what' => ($s['ev'] === 'undone' ? 'Undone by ' : 'Made again by ') . (self::person((string) ($s['by'] ?? '')) ?: 'our support team')];
                $marked = true;
            }
        }
        if ($status === 'undone' && !$marked) {
            $by = self::person((string) $r->undone_by);
            $events[] = ['at' => (int) $r->touched_at, 'what' => $by !== '' ? 'Undone by ' . $by : 'Undone at once, because the site did not answer as well as before'];
        }

        return ['id' => (int) $r->id, 'domain' => (string) $r->domain,
            // A tool without a description of its own is journalled under its bare name.
            'label' => preg_match('/^[a-z0-9]+(_[a-z0-9]+)+$/', (string) $r->label) ? ucfirst(str_replace('_', ' ', (string) $r->label)) : (string) $r->label, 'at' => (int) $r->opened_at,
            'state' => $state, 'tone' => $tone, 'result' => $result,
            'by' => $offer && (string) $offer->approved_by !== '' ? (string) $offer->approved_by : self::person((string) $r->approved_by),
            'why' => $offer && $ticket ? (string) ($offer->said_before ?? '') : '', 'after' => $offer && $ticket ? (string) ($offer->said_after ?? '') : '',
            'ticket' => $ticket, 'events' => $events, 'redone_as' => $redoneAs, 'redo_of' => (int) $r->redo_of, 'until' => (int) $r->undo_until,
            'can_undo' => $status === 'kept' && $open && self::clientMay($r),
            'can_redo' => $status === 'undone' && $open && !$redoneAs && !empty($r->after_state) && self::clientMayRedo($r),
            'ask_staff' => $status === 'kept' && $open && !self::clientMay($r),
            'over' => $status === 'closed' || ($status === 'kept' && !$open), 'final' => $status === 'done'];
    }

    /** "customer Ann Lee (PIN, ticket)" is Ann Lee; everybody else is the support team, without a name. */
    private static function person(string $by): string
    {
        if (preg_match('/^customer (.+?)(?: \((?:PIN|AI assistant)\b.*)?$/su', $by, $m)) {
            return $m[1];
        }

        return $by === '' ? '' : 'our support team';
    }

    /** "1 day 6 hours", for the time that is left. */
    public static function left(int $until): string
    {
        $s = max(0, $until - AccountProposals::now());
        $n = static function (int $x, string $unit) { return $x . ' ' . $unit . ($x === 1 ? '' : 's'); };
        if ($s >= 86400) {
            return $n(intdiv($s, 86400), 'day') . ($s % 86400 >= 3600 ? ' ' . $n(intdiv($s % 86400, 3600), 'hour') : '');
        }

        return $s >= 3600 ? $n(intdiv($s, 3600), 'hour') : $n(max(1, intdiv($s, 60)), 'minute');
    }
}
