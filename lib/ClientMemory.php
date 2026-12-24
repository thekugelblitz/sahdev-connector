<?php

namespace SahdevCloud\Lib;

use WHMCS\Database\Capsule;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

require_once __DIR__ . '/ContextText.php';
require_once __DIR__ . '/ConversationMemory.php';
require_once __DIR__ . '/ModuleLogger.php';

/**
 * Context Engine 4: what Sahdev knows about each client, kept in WHMCS while they are a client.
 *
 * The memory is a list that only grows: an item learned again is counted, a changed one is replaced and stays
 * in the timeline, a removed one is not learned again. ConversationMemory::summarize() teaches it in the same
 * AI request that writes a conversation's note. The numbers and the client type come from WHMCS, without AI.
 *
 * forAi() is the only way out to a client-facing reply. It never returns a mood score, spending, the client
 * type, habits, moments or anything marked staff only: what the AI never receives, it cannot repeat.
 */
class ClientMemory
{
    const TABLE = 'tblsahdevcli_client_memory';
    const PROFILES = 'tblsahdevcli_client_profiles';
    /** Kinds the AI may teach (Sahdev Cloud ClientMemory::LEARNS), with their heading for staff. */
    const KINDS = [
        'style' => 'How to answer this client', 'like' => 'Likes', 'dislike' => 'Dislikes', 'business' => 'Their business',
        'person' => 'People', 'habit' => 'Habits', 'promise' => 'Open promises', 'moment' => 'Key moments', 'note' => 'Staff notes',
    ];
    /** Kinds that may reach a client-facing reply. */
    const SAFE = ['style', 'promise', 'like', 'dislike', 'business', 'person'];
    const TYPES = ['at_risk' => 'At risk', 'reseller' => 'Reseller', 'top' => 'Top spender', 'long' => 'Long-time', 'new' => 'New', 'regular' => 'Regular'];
    const TEXT_CHARS = 200;
    const PER_CONVERSATION = 5;
    /** Items not seen for this long stay visible to staff but are not sent to the AI. */
    const FRESH_DAYS = 365;
    /** A promise nobody mentioned for this long is not pressed on the client any more. */
    const PROMISE_DAYS = 60;
    const CARRY_ON_HOURS = 48;
    const CRON_CLIENTS = 300;
    const CRON_SECONDS = 10;

    /** @var bool|null */
    private static $ready = null;
    private static $gist = null;
    /** @var float|null */
    private static $topLine = null;

    public static function ensureSchema(): void
    {
        try {
            if (!Capsule::schema()->hasTable(self::TABLE)) {
                Capsule::schema()->create(self::TABLE, function ($t) {
                    $t->engine = 'InnoDB';
                    $t->increments('id');
                    $t->integer('client_id')->unsigned();
                    $t->string('person', 40)->default('');
                    $t->string('kind', 16);
                    $t->text('text')->nullable();
                    $t->integer('score')->nullable(); // mood only: 1 very satisfied, 10 very angry
                    $t->text('gist')->nullable(); // mood only: the conversation in one sentence, for staff
                    $t->string('source_type', 16)->default('');
                    $t->integer('source_id')->unsigned()->default(0);
                    $t->integer('admin_id')->unsigned()->default(0); // written or corrected by staff
                    $t->boolean('staff_only')->default(0);
                    $t->integer('seen_count')->default(1);
                    $t->dateTime('first_seen_at')->nullable();
                    $t->dateTime('last_seen_at')->nullable();
                    $t->string('state', 16)->default('active'); // active, replaced, removed
                    $t->integer('replaced_by')->unsigned()->default(0);
                    $t->index(['client_id', 'state', 'kind'], 'sdv_climem_client');
                    $t->index(['source_type', 'source_id'], 'sdv_climem_source');
                });
                self::utf8(self::TABLE);
            }
            if (!Capsule::schema()->hasTable(self::PROFILES)) {
                Capsule::schema()->create(self::PROFILES, function ($t) {
                    $t->engine = 'InnoDB';
                    $t->increments('id');
                    $t->integer('client_id')->unsigned()->unique('sdv_cliprof_client'); // 0 = the top spender line
                    $t->text('numbers_json')->nullable();
                    $t->dateTime('numbers_at')->nullable()->index('sdv_cliprof_numbers');
                    $t->string('type', 16)->default('');
                    $t->integer('mood_now')->nullable();
                    $t->string('mood_trend', 8)->default(''); // better, worse, steady
                    $t->boolean('paused')->default(0);
                    $t->dateTime('forgot_at')->nullable(); // conversations that ended before this teach nothing
                    $t->string('build_state', 16)->default('');
                    $t->text('build_cursor')->nullable();
                    $t->integer('build_done')->default(0);
                    $t->integer('build_total')->default(0);
                    $t->dateTime('built_at')->nullable();
                    $t->integer('built_by')->unsigned()->default(0);
                });
                self::utf8(self::PROFILES);
            }
            if (!Capsule::schema()->hasColumn(self::TABLE, 'gist')) { // 6.10.21
                Capsule::schema()->table(self::TABLE, function ($t) { $t->text('gist')->nullable(); });
                self::utf8(self::TABLE);
            }
            self::$gist = null;
            self::$ready = true;
        } catch (\Throwable $e) {
            self::$ready = false;
            ModuleLogger::warning('client_memory', 'Client memory tables could not be created: ' . substr($e->getMessage(), 0, 300));
        }
    }

    private static function utf8(string $table): void
    {
        try {
            Capsule::statement('ALTER TABLE ' . $table . ' CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
        } catch (\Throwable $e) { /* SQLite and older MySQL keep their charset */ }
    }

    /** Files are replaced before the tables: until then a conversation is saved without its gist. */
    public static function hasGist(): bool
    {
        if (self::$gist === null) {
            self::$gist = Capsule::schema()->hasColumn(self::TABLE, 'gist');
        }

        return self::$gist;
    }

    public static function ready(): bool
    {
        if (self::$ready === null) {
            try {
                self::$ready = Capsule::schema()->hasTable(self::TABLE) && Capsule::schema()->hasTable(self::PROFILES);
            } catch (\Throwable $e) {
                self::$ready = false;
            }
        }

        return self::$ready;
    }

    // ------------------------------------------------------------------ learning

    /**
     * What a summary request adds so the same answer also teaches: the learn flag and the items known already.
     * Empty when this conversation must teach nothing (paused, forgotten, no client).
     */
    public static function learnContext($row): array
    {
        $clientId = (int) $row->client_id;
        if ($clientId <= 0 || !self::ready()) {
            return [];
        }
        $p = self::profile($clientId);
        if ($p && (!empty($p->paused) || ($p->forgot_at && (string) $row->ended_at <= (string) $p->forgot_at))) {
            return [];
        }

        // The same answer is the note that client replies read later, so it only gets what those may hold.
        $known = array_filter(self::known($clientId, (string) ($row->person ?? '')), function ($k) { return in_array($k['kind'], self::SAFE, true); });

        return ['learn' => true, 'known' => array_values($known)];
    }

    /** Active items for the AI to compare with. Staff-only ones only for a staff-only part: the note it writes reaches client replies. */
    public static function known(int $clientId, string $person = '', bool $staffOnly = false, bool $freshStyle = false): array
    {
        $q = self::active($clientId)->whereNotIn('kind', ['mood', 'note']);
        if ($freshStyle) {
            $q->where(function ($w) { $w->where('kind', '<>', 'style')->orWhere('admin_id', '>', 0); });
        }
        if (!$staffOnly) {
            $q->where('staff_only', 0);
            self::samePerson($q, $person);
        }
        $out = [];
        foreach ($q->orderBy('last_seen_at', 'desc')->limit(60)->get(['id', 'kind', 'text']) as $r) {
            $out[] = ['id' => (int) $r->id, 'kind' => (string) $r->kind, 'text' => (string) $r->text];
        }

        return $out;
    }

    /**
     * Save what an AI answer taught. Every item is checked here: known kind, length, ids that were sent for this
     * client, no secrets. Items staff wrote are never replaced by the AI.
     * @param array $result Cloud's answer: learned [{kind, text, source, same_as, replaces}], moods [{source, score, advice, gist}]
     * @param array $sources "ticket:12" => ['at' => last message time, 'person' => ...], the conversations that were read
     * @param array $opts known (ids sent), max, staff_only, fresh_style (what the AI wrote on how to answer is replaced by this answer's), mood (false: leave the mood out), asked (when Cloud was asked)
     * @return int items saved, or -1 when staff pressed Forget or Pause, or the client was deleted, while Cloud was answering
     */
    public static function learn(int $clientId, array $result, array $sources, array $opts = []): int
    {
        if ($clientId <= 0 || !$sources || !self::ready()) {
            return 0;
        }
        $known = array_map('intval', (array) ($opts['known'] ?? []));
        $staffOnly = !empty($opts['staff_only']);
        $asked = (string) ($opts['asked'] ?? date('Y-m-d H:i:s'));
        $saved = 0;
        Capsule::connection()->transaction(function () use ($clientId, $result, $sources, $opts, $known, $staffOnly, $asked, &$saved) {
            $saved = 0;
            // Locked, so a Forget pressed now waits and then deletes what is saved here.
            $p = Capsule::table('tblclients')->where('id', $clientId)->exists() ? self::lockProfile($clientId) : null;
            if (!$p || !empty($p->paused) || (string) $p->forgot_at >= $asked) {
                $saved = -1;

                return;
            }
            $gone = self::goneTickets($sources);
            $sources = array_diff_key($sources, $gone);
            if (!$sources) {
                return;
            }
            $rows = [];
            foreach (Capsule::table(self::TABLE)->where('client_id', $clientId)->where('kind', '<>', 'mood')->get() as $r) {
                $rows[(int) $r->id] = $r;
            }
            // Only when there is something to put in its place.
            if (!empty($opts['fresh_style']) && in_array('style', array_column((array) ($result['learned'] ?? []), 'kind'), true)) {
                foreach ($rows as $r) {
                    if ($r->kind === 'style' && $r->state === 'active' && (int) $r->admin_id === 0 && (int) $r->staff_only === ($staffOnly ? 1 : 0)) {
                        Capsule::table(self::TABLE)->where('id', $r->id)->update(['state' => 'replaced']);
                        $r->state = 'replaced';
                    }
                }
            }
            foreach (array_slice((array) ($result['learned'] ?? []), 0, (int) ($opts['max'] ?? self::PER_CONVERSATION)) as $it) {
                if (isset($gone[(string) ($it['source'] ?? '')])) {
                    continue;
                }
                $src = self::source((string) ($it['source'] ?? ''), $sources);
                $same = (int) ($it['same_as'] ?? 0);
                if ($same > 0 && in_array($same, $known, true) && isset($rows[$same]) && $rows[$same]->state === 'active') {
                    self::seenAgain($rows[$same], $src['at']);
                    $saved++;
                    continue;
                }
                $kind = (string) ($it['kind'] ?? '');
                $text = ChatService::safeStorageText(ContextText::hideSecrets(ContextText::line((string) ($it['text'] ?? ''), self::TEXT_CHARS)));
                if ($text === '' || $kind === 'note' || !isset(self::KINDS[$kind])) {
                    continue;
                }
                $twin = self::twin($rows, $kind, $text, $staffOnly, $src['person']);
                if ($twin) {
                    if ($twin->state === 'active') {
                        self::seenAgain($twin, $src['at']);
                        $saved++;
                    }
                    continue; // staff removed or corrected it: not learned again
                }
                $row = ['client_id' => $clientId, 'person' => $src['person'], 'kind' => $kind, 'text' => $text, 'source_type' => $src['type'], 'source_id' => $src['id'],
                    'staff_only' => $staffOnly ? 1 : 0, 'first_seen_at' => $src['at'], 'last_seen_at' => $src['at'], 'state' => 'active'];
                $id = (int) Capsule::table(self::TABLE)->insertGetId($row);
                $rows[$id] = (object) ($row + ['id' => $id, 'admin_id' => 0, 'seen_count' => 1, 'replaced_by' => 0]);
                $saved++;
                $old = (int) ($it['replaces'] ?? 0);
                if ($old > 0 && in_array($old, $known, true) && isset($rows[$old]) && $rows[$old]->state === 'active' && (int) $rows[$old]->admin_id === 0) {
                    Capsule::table(self::TABLE)->where('id', $old)->update(['state' => 'replaced', 'replaced_by' => $id]);
                    $rows[$old]->state = 'replaced';
                    $rows[$old]->replaced_by = $id;
                }
            }
            if (($opts['mood'] ?? true) && !$staffOnly) {
                foreach (array_slice((array) ($result['moods'] ?? []), 0, 100) as $m) {
                    if (isset($gone[(string) ($m['source'] ?? '')])) {
                        continue;
                    }
                    self::saveMood($clientId, self::source((string) ($m['source'] ?? ''), $sources), (int) ($m['score'] ?? 0), (string) ($m['advice'] ?? ''), (string) ($m['gist'] ?? ''));
                }
                self::refreshMood($clientId);
            }
        }, 3);

        return $saved;
    }

    /** Sources whose ticket was deleted while Cloud was answering. */
    private static function goneTickets(array $sources): array
    {
        $ids = [];
        foreach (array_keys($sources) as $key) {
            list($type, $id) = explode(':', (string) $key) + [1 => 0];
            if (in_array($type, ['ticket', 'notes'], true) && (int) $id > 0) {
                $ids[$key] = (int) $id;
            }
        }

        return $ids ? array_diff($ids, Capsule::table('tbltickets')->whereIn('id', $ids)->pluck('id')->all()) : [];
    }

    /** The conversation an item came from. An id the answer made up counts as none (or as the only one that was read). */
    private static function source(string $key, array $sources): array
    {
        if (!isset($sources[$key])) {
            if (count($sources) > 1) {
                return ['type' => 'profile', 'id' => 0, 'person' => '', 'at' => max(array_column($sources, 'at'))];
            }
            $key = (string) key($sources);
        }
        list($type, $id) = explode(':', $key) + [1 => 0];

        return ['type' => $type, 'id' => (int) $id, 'person' => (string) ($sources[$key]['person'] ?? ''), 'at' => (string) $sources[$key]['at']];
    }

    /** The item that already says this: an active one, or one staff removed or corrected. */
    private static function twin(array $rows, string $kind, string $text, bool $staffOnly, string $person)
    {
        $text = mb_strtolower($text, 'UTF-8');
        $onePerson = ConversationMemory::scope() === 'contact';
        foreach ($rows as $r) {
            // What staff wrote in private does not stop Sahdev from learning it from the client.
            if ($r->kind !== $kind || (!$staffOnly && (int) $r->staff_only === 1 && $r->state === 'active')) {
                continue;
            }
            if ($r->state === 'replaced' && (int) ($rows[(int) $r->replaced_by]->admin_id ?? 0) === 0) {
                continue; // the client changed their mind before and may do so again
            }
            if ($onePerson && (string) $r->person !== $person && !((int) $r->admin_id > 0 && (string) $r->person === '')) {
                continue; // another contact's item
            }
            $old = mb_strtolower((string) $r->text, 'UTF-8');
            similar_text($text, $old, $percent);
            if ($percent >= 85 && self::names($text) === self::names($old)) {
                return $r;
            }
        }

        return null;
    }

    /** Numbers and domains in a text: "refund invoice 1023" and "refund invoice 1024" are two things. */
    private static function names(string $text): array
    {
        preg_match_all('/[a-z0-9-]+(?:\.[a-z0-9-]+)+|\d+/', $text, $m);
        sort($m[0]);

        return $m[0];
    }

    private static function seenAgain($row, string $at): void
    {
        Capsule::table(self::TABLE)->where('id', $row->id)->update(['seen_count' => Capsule::raw('seen_count + 1'), 'last_seen_at' => max((string) $row->last_seen_at, $at)]);
    }

    private static function saveMood(int $clientId, array $src, int $score, string $advice, string $gist): void
    {
        if ($score < 1 || $score > 10 || $src['id'] <= 0) {
            return;
        }
        $values = ['score' => $score, 'text' => ChatService::safeStorageText(ContextText::hideSecrets(ContextText::line($advice, 150))), 'last_seen_at' => $src['at']];
        $gist = ChatService::safeStorageText(ContextText::hideSecrets(ContextText::line($gist, self::TEXT_CHARS)));
        if ($gist !== '' && self::hasGist()) {
            $values['gist'] = $gist;
        }
        $last = Capsule::table(self::TABLE)->where('client_id', $clientId)->where('kind', 'mood')->where('source_type', $src['type'])->where('source_id', $src['id'])->orderBy('id', 'desc')->first();
        // The same conversation read again with nothing new in it.
        if ($last && ((int) $last->score === $score || (string) $last->last_seen_at === $src['at'])) {
            Capsule::table(self::TABLE)->where('id', $last->id)->update($values);

            return;
        }
        Capsule::table(self::TABLE)->insert($values + ['client_id' => $clientId, 'person' => $src['person'], 'kind' => 'mood', 'source_type' => $src['type'],
            'source_id' => $src['id'], 'first_seen_at' => $src['at'], 'state' => 'active']);
    }

    /** Mood now = the last conversation; the direction compares the last two with the up to four before them. */
    private static function refreshMood(int $clientId): void
    {
        $scores = [];
        foreach (self::active($clientId)->where('kind', 'mood')->orderBy('last_seen_at', 'desc')->orderBy('id', 'desc')->limit(6)->pluck('score') as $s) {
            $scores[] = (int) $s;
        }
        $trend = '';
        if (count($scores) >= 3) {
            $before = array_slice($scores, 2);
            $diff = ($scores[0] + $scores[1]) / 2 - array_sum($before) / count($before);
            $trend = $diff >= 1.5 ? 'worse' : ($diff <= -1.5 ? 'better' : 'steady');
        }
        self::saveProfile($clientId, ['mood_now' => $scores[0] ?? null, 'mood_trend' => $trend]);
    }

    // ------------------------------------------------------------------ for the AI

    /**
     * The client's items for a client-facing request; Sahdev Cloud picks what fits the question.
     * @param string $type the current conversation: ticket, chat or client_ai
     * @param string $text its subject and words, to find the conversation to carry on from
     * @param bool $hello a chat's first message that is only a greeting: carry on from the last open matter
     */
    public static function forAi(int $clientId, string $type, int $id, string $text, bool $hello = false, bool $scrub = false): array
    {
        if ($clientId <= 0 || !self::ready()) {
            return [];
        }
        $out = [];
        try {
            $current = $type === 'ticket' || $type === 'chat' ? ConversationMemory::row($type, $id) : null;
            $person = $current ? (string) ($current->person ?? '') : '';
            $base = function () use ($clientId, $person) {
                $q = self::active($clientId)->where('staff_only', 0);
                self::samePerson($q, $person);

                return $q;
            };
            $mood = $base()->where('kind', 'mood')->where('last_seen_at', '>=', self::ago(30))->orderBy('last_seen_at', 'desc')->orderBy('id', 'desc')->first();
            if ($mood && (int) $mood->score >= 6 && trim((string) $mood->text) !== '') {
                $out[] = ['kind' => 'tone', 'text' => (string) $mood->text, 'always' => true];
            }
            $promises = 0;
            $styles = 0;
            foreach ($base()->whereIn('kind', self::SAFE)->where('last_seen_at', '>=', self::ago(self::FRESH_DAYS))
                ->orderBy('seen_count', 'desc')->orderBy('last_seen_at', 'desc')->limit(60)->get() as $r) {
                $item = ['kind' => (string) $r->kind, 'text' => (string) $r->text];
                if ($r->kind === 'promise') {
                    if ((string) $r->last_seen_at < self::ago(self::PROMISE_DAYS) || ++$promises > 5) {
                        continue;
                    }
                    $item += ['label' => substr((string) $r->first_seen_at, 0, 10), 'always' => true];
                } elseif ($r->kind === 'style' && ++$styles <= 6) {
                    $item['always'] = true;
                }
                $out[] = $item;
            }
            $out = array_merge($out, self::conversations($clientId, $type, $id, $text, $hello));
            if ($scrub) {
                foreach ($out as $i => $item) {
                    $out[$i]['text'] = TicketDataExtractor::scrubPII($item['text']);
                    if (isset($item['label'])) {
                        $out[$i]['label'] = TicketDataExtractor::scrubPII($item['label']);
                    }
                }
            }
        } catch (\Throwable $e) {
            ModuleLogger::warning('client_memory', 'Client memory left out of a request: ' . substr($e->getMessage(), 0, 300)); // a help, never a reason to fail
        }

        return $out;
    }

    /** Notes of the client's other conversations, most related first; at most one is marked to carry on from. */
    private static function conversations(int $clientId, string $type, int $id, string $text, bool $hello): array
    {
        $out = [];
        $carry = null;
        $since = self::ago(self::CARRY_ON_HOURS / 24);
        $rows = array_slice(ConversationMemory::related($clientId, $type, $id, $text, 12), 0, 12);
        foreach ($rows as $i => $row) {
            $solved = preg_match('/^\s*Outcome:\W*resolved\b/mi', (string) $row->summary) === 1;
            $linked = $type === 'ticket' && (int) ($row->link_id ?? 0) === $id;
            if (!$solved && (string) $row->ended_at >= $since && ($linked || $hello || (int) ($row->match ?? 0) >= 2)
                && ($carry === null || ($hello && (string) $row->ended_at > (string) $rows[$carry]->ended_at))) {
                $carry = $i;
            }
        }
        foreach ($rows as $i => $row) {
            $body = trim((string) $row->summary) !== '' ? trim((string) $row->summary) : trim((string) $row->digest);
            $item = ['kind' => 'conversation', 'label' => ContextText::clip(ConversationMemory::label($row), 250), 'text' => ContextText::clip($body, 1200)];
            if ($i === $carry) {
                $item = ['kind' => 'carry_on', 'label' => ContextText::clip(ConversationMemory::label($row) . ', last message ' . self::since((string) $row->ended_at), 290), 'always' => true] + $item;
            }
            $out[] = $item;
        }

        return $out;
    }

    // ------------------------------------------------------------------ numbers from WHMCS, no AI

    /** The client's numbers, worked out again when older than a day (or $fresh). */
    public static function numbers(int $clientId, bool $fresh = false): array
    {
        $p = self::profile($clientId);
        if (!$fresh && $p && $p->numbers_at && (string) $p->numbers_at > self::ago(1)) {
            return (array) json_decode((string) $p->numbers_json, true);
        }
        // One missing column on an old WHMCS must not lose the other numbers.
        $read = function (callable $q, $default) {
            try {
                return $q();
            } catch (\Throwable $e) {
                return $default;
            }
        };
        $year = self::ago(365);
        $client = Capsule::table('tblclients')->where('id', $clientId)->first(['datecreated', 'currency']);
        if (!$client) {
            return [];
        }
        $cur = $read(function () use ($client) { return Capsule::table('tblcurrencies')->where('id', (int) $client->currency)->first(); }, null);
        $paid = function ($since = null) use ($clientId) {
            $q = Capsule::table('tblaccounts')->where('userid', $clientId);
            if ($since !== null) {
                $q->where('date', '>=', $since);
            }

            return round((float) $q->sum('amountin') - (float) (clone $q)->sum('amountout'), 2);
        };
        $n = [
            'since' => (string) $client->datecreated, 'prefix' => (string) ($cur->prefix ?? ''), 'suffix' => (string) ($cur->suffix ?? ''),
            'paid' => $read($paid, 0.0), 'paid_year' => $read(function () use ($paid, $year) { return $paid($year); }, 0.0),
        ];
        $rate = (float) ($cur->rate ?? 1) ?: 1.0;
        $late = [];
        foreach ($read(function () use ($clientId) {
            return Capsule::table('tblinvoices')->where('userid', $clientId)->where('status', 'Paid')->where('total', '>', 0)
                ->orderBy('datepaid', 'desc')->limit(24)->get(['duedate', 'datepaid']);
        }, []) as $i) {
            $due = strtotime((string) $i->duedate);
            $at = strtotime(substr((string) $i->datepaid, 0, 10));
            if ($due > 0 && $at > 0) {
                $late[] = ($at - $due) / 86400;
            }
        }
        $n['pay_days'] = $late ? (int) round(array_sum($late) / count($late)) : null; // below 0 = before the due date
        $n['overdue'] = $read(function () use ($clientId) {
            return (int) Capsule::table('tblinvoices')->where('userid', $clientId)->where('status', 'Unpaid')->where('duedate', '<', date('Y-m-d', time() - 30 * 86400))->count();
        }, 0);
        $n['services'] = 0;
        $n['products'] = [];
        $reseller = false;
        foreach ($read(function () use ($clientId) {
            return Capsule::table('tblhosting')->join('tblproducts', 'tblproducts.id', '=', 'tblhosting.packageid')->where('tblhosting.userid', $clientId)
                ->where('tblhosting.domainstatus', 'Active')->get(['tblproducts.name', 'tblproducts.type']);
        }, []) as $h) {
            $n['services']++;
            $n['products'][(string) $h->name] = ($n['products'][(string) $h->name] ?? 0) + 1;
            $reseller = $reseller || $h->type === 'reselleraccount';
        }
        arsort($n['products']);
        $n['products'] = array_slice($n['products'], 0, 5, true);
        $n['domains'] = $read(function () use ($clientId) { return (int) Capsule::table('tbldomains')->where('userid', $clientId)->where('status', 'Active')->count(); }, 0);
        $n['cancelling'] = $read(function () use ($clientId) {
            return (int) Capsule::table('tblcancelrequests')->join('tblhosting', 'tblhosting.id', '=', 'tblcancelrequests.relid')
                ->where('tblhosting.userid', $clientId)->where('tblhosting.domainstatus', 'Active')->count();
        }, 0);
        $n['tickets'] = $read(function () use ($clientId) { return (int) Capsule::table('tbltickets')->where('userid', $clientId)->count(); }, 0);
        $n['chats'] = $read(function () use ($clientId) {
            return (int) Capsule::table('tblsahdevcli_chat_sessions')->where('client_id', $clientId)->where('session_type', 'client_livechat')->count();
        }, 0);
        $n['rating'] = $read(function () use ($clientId) {
            $avg = Capsule::table('tblticketreplies')->join('tbltickets', 'tbltickets.id', '=', 'tblticketreplies.tid')
                ->where('tbltickets.userid', $clientId)->where('tblticketreplies.rating', '>', 0)->avg('tblticketreplies.rating');

            return $avg === null ? null : round((float) $avg, 1);
        }, null);
        $top = self::topLine();
        $type = self::type($n, $reseller, $top > 0 && $n['paid_year'] / $rate >= $top, $p);
        self::saveProfile($clientId, ['numbers_json' => json_encode($n), 'numbers_at' => date('Y-m-d H:i:s'), 'type' => $type]);

        return $n;
    }

    /** The client type by fixed rules, the most useful one for staff first. */
    private static function type(array $n, bool $reseller, bool $top, $profile): string
    {
        $since = strtotime((string) $n['since']) ?: time();
        if ($n['cancelling'] > 0 || $n['overdue'] > 0 || ($profile && (int) $profile->mood_now >= 8)
            || ($profile && $profile->mood_trend === 'worse' && (int) $profile->mood_now >= 6)) {
            return 'at_risk';
        }
        if ($reseller || $n['services'] >= 10) {
            return 'reseller';
        }
        if ($top) {
            return 'top';
        }

        return $since < time() - 3 * 365 * 86400 ? 'long' : ($since > time() - 90 * 86400 ? 'new' : 'regular');
    }

    /** What the top 5% of paying clients paid in 12 months, in the base currency; 0 with fewer than 20 of them. Once a day. */
    private static function topLine(): float
    {
        if (self::$topLine !== null) {
            return self::$topLine;
        }
        $kept = self::profile(0);
        if ($kept && (string) $kept->numbers_at > self::ago(1)) {
            return self::$topLine = (float) $kept->numbers_json;
        }
        self::$topLine = 0.0;
        try {
            $sums = [];
            foreach (Capsule::table('tblaccounts')->join('tblclients', 'tblclients.id', '=', 'tblaccounts.userid')
                ->leftJoin('tblcurrencies', 'tblcurrencies.id', '=', 'tblclients.currency')->where('tblaccounts.date', '>=', self::ago(365))
                ->groupBy('tblaccounts.userid')->selectRaw('SUM((tblaccounts.amountin - tblaccounts.amountout) / COALESCE(NULLIF(tblcurrencies.rate, 0), 1)) AS paid')->get() as $r) {
                if ((float) $r->paid > 0) {
                    $sums[] = (float) $r->paid;
                }
            }
            rsort($sums);
            self::$topLine = count($sums) >= 20 ? round($sums[(int) floor(count($sums) * 0.05)], 2) : 0.0;
            self::saveProfile(0, ['numbers_json' => (string) self::$topLine, 'numbers_at' => date('Y-m-d H:i:s')]);
        } catch (\Throwable $e) {
            ModuleLogger::warning('client_memory', 'Top spender line not worked out: ' . substr($e->getMessage(), 0, 200));
        }

        return self::$topLine;
    }

    /** Cron: numbers of a few clients per run (each active client about once a day) and memory whose client or ticket is gone. */
    public static function cron(): array
    {
        if (!self::ready()) {
            return [];
        }
        $ids = [];
        foreach (Capsule::table('tblclients')->leftJoin(self::PROFILES . ' as p', 'p.client_id', '=', 'tblclients.id')->where('tblclients.status', 'Active')
            ->where(function ($w) { $w->whereNull('p.numbers_at')->orWhere('p.numbers_at', '<', self::ago(1)); })
            ->orderBy('p.numbers_at')->limit(self::CRON_CLIENTS)->pluck('tblclients.id') as $id) {
            $ids[] = (int) $id;
        }
        $n = 0;
        $until = microtime(true) + self::CRON_SECONDS;
        foreach ($ids as $id) {
            self::numbers($id, true);
            $n++;
            if (microtime(true) >= $until) {
                break;
            }
        }

        return ['numbers' => $n];
    }

    // ------------------------------------------------------------------ for staff

    /** Everything about one client for the staff panel. The caller checks PERM_CLIENT_MEMORY. */
    public static function view(int $clientId): array
    {
        $client = Capsule::table('tblclients')->where('id', $clientId)->first(['id', 'firstname', 'lastname', 'companyname']);
        if (!$client || !self::ready()) {
            return [];
        }
        $n = self::numbers($clientId);
        $p = self::profile($clientId);
        $admins = [];
        foreach (Capsule::table('tbladmins')->get(['id', 'firstname', 'lastname']) as $a) {
            $admins[(int) $a->id] = trim($a->firstname . ' ' . $a->lastname);
        }
        $groups = [];
        $events = [];
        $refs = self::ticketNumbers($clientId);
        $item = function ($r) use ($admins, $refs) {
            return ['id' => (int) $r->id, 'kind' => (string) $r->kind, 'text' => (string) $r->text, 'at' => substr((string) $r->last_seen_at, 0, 16), 'first' => substr((string) $r->first_seen_at, 0, 16), 'key' => $r->source_type . ':' . (int) $r->source_id, 'seen' => (int) $r->seen_count,
                'staff_only' => (int) $r->staff_only === 1 || !in_array($r->kind, self::SAFE, true), 'by' => $admins[(int) $r->admin_id] ?? '', 'source' => self::sourceLink($r, $refs)];
        };
        // Every active item: what the AI may use, staff can see and remove.
        foreach (self::active($clientId)->whereIn('kind', array_keys(self::KINDS))->orderBy('last_seen_at', 'desc')->orderBy('id', 'desc')->get() as $r) {
            $groups[$r->kind][] = $item($r);
        }
        foreach (Capsule::table(self::TABLE)->where('client_id', $clientId)->orderBy('first_seen_at', 'desc')->orderBy('id', 'desc')->limit(100)->get() as $r) {
            $i = $item($r);
            $what = $r->kind === 'mood' ? 'Mood ' . (int) $r->score . ' of 10' . ($i['text'] !== '' ? ': ' . $i['text'] : '') : (self::KINDS[$r->kind] ?? '') . ': ' . $i['text'];
            $events[] = ['at' => substr((string) $r->first_seen_at, 0, 16), 'kind' => (string) $r->kind, 'what' => $what . ($r->state === 'replaced' ? ' (changed later)' : ($r->state === 'removed' ? ($r->kind === 'promise' ? ' (done)' : ' (removed)') : '')), 'source' => $i['source']];
        }
        if (ConversationMemory::ready()) {
            foreach (Capsule::table(ConversationMemory::TABLE)->where('client_id', $clientId)->orderBy('ended_at', 'desc')->limit(60)->get() as $r) {
                $events[] = ['at' => substr((string) $r->ended_at, 0, 16), 'kind' => 'conversation', 'what' => ConversationMemory::label($r), 'source' => self::sourceLink($r, $refs)];
            }
        }
        usort($events, function ($a, $b) { return strcmp($b['at'], $a['at']); });
        $list = [];
        foreach (self::KINDS as $kind => $title) {
            if (!empty($groups[$kind])) {
                $list[] = ['kind' => $kind, 'title' => $title, 'items' => $groups[$kind]];
            }
        }

        return [
            'client_id' => $clientId, 'name' => trim($client->firstname . ' ' . $client->lastname) ?: (string) $client->companyname,
            'type' => self::TYPES[$p->type ?? ''] ?? '', 'mood' => self::moodWords($p), 'paused' => !empty($p->paused),
            'facts' => self::facts($n), 'groups' => $list, 'timeline' => array_slice($events, 0, 100), 'kinds' => self::KINDS, 'safe' => self::SAFE,
        ];
    }

    /** "Unhappy (8 of 10), getting worse" */
    public static function moodWords($p): string
    {
        if (!$p || (int) ($p->mood_now ?? 0) < 1) {
            return 'Not known yet';
        }
        $s = (int) $p->mood_now;
        $trend = ['worse' => ', getting worse', 'better' => ', getting better', 'steady' => ', steady'][(string) $p->mood_trend] ?? '';

        return ($s <= 3 ? 'Happy' : ($s <= 5 ? 'Neutral' : ($s <= 7 ? 'Unhappy' : 'Angry'))) . ' (' . $s . ' of 10)' . $trend;
    }

    /** The numbers as label and value pairs. */
    public static function facts(array $n): array
    {
        if (!$n) {
            return [];
        }
        $money = function ($v) use ($n) { return $n['prefix'] . number_format((float) $v, 2) . $n['suffix']; };
        $products = [];
        foreach ($n['products'] as $name => $count) {
            $products[] = $name . ($count > 1 ? ' ×' . $count : '');
        }
        $days = $n['pay_days'];
        $out = [
            ['Client since', substr((string) $n['since'], 0, 10)], ['Paid in total', $money($n['paid'])], ['Paid in 12 months', $money($n['paid_year'])],
            ['Pays', $days === null ? 'No paid invoices yet' : ($days === 0 ? 'On the due date' : abs($days) . (abs($days) === 1 ? ' day ' : ' days ') . ($days < 0 ? 'before' : 'after') . ' the due date')],
            ['Active services', $n['services'] . ($products ? ': ' . implode(', ', $products) : '')], ['Active domains', (string) $n['domains']],
            ['Tickets and chats', $n['tickets'] . ' and ' . $n['chats']], ['Average rating', $n['rating'] === null ? 'None given' : $n['rating'] . ' of 5'],
        ];
        if ($n['overdue'] > 0) {
            $out[] = ['Overdue over 30 days', $n['overdue'] . ($n['overdue'] === 1 ? ' invoice' : ' invoices')];
        }
        if ($n['cancelling'] > 0) {
            $out[] = ['Asked to cancel', $n['cancelling'] . ($n['cancelling'] === 1 ? ' service' : ' services')];
        }

        return $out;
    }

    private static function ticketNumbers(int $clientId): array
    {
        $out = [];
        foreach (Capsule::table('tbltickets')->where('userid', $clientId)->orderBy('id', 'desc')->limit(1000)->get(['id', 'tid']) as $t) {
            $out[(int) $t->id] = (string) $t->tid;
        }

        return $out;
    }

    /** The transcript of a live chat, also of one that ended long ago. */
    public static function chatUrl(int $id): string
    {
        return 'addonmodules.php?module=sahdevcloud&action=client_chat&tab=sessions&view_session=' . $id;
    }

    private static function sourceLink($r, array $refs): array
    {
        $id = (int) $r->source_id;
        switch ((string) $r->source_type) {
            case 'ticket':
                return ['label' => 'Ticket #' . ($refs[$id] ?? $id), 'url' => 'supporttickets.php?action=view&id=' . $id];
            case 'chat':
                return ['label' => 'Live chat ' . $id, 'url' => self::chatUrl($id)];
            case 'client_ai':
                return ['label' => 'Assistant chat ' . $id, 'url' => 'addonmodules.php?module=sahdevcloud&action=client_ai&tab=chats&chat=' . $id];
            case 'notes':
                return $id > 0 ? ['label' => 'Staff notes, ticket #' . ($refs[$id] ?? $id), 'url' => 'supporttickets.php?action=view&id=' . $id] : ['label' => 'Staff notes on the client', 'url' => ''];
            case 'profile':
                return ['label' => 'Full profile', 'url' => ''];
        }

        return ['label' => '', 'url' => ''];
    }

    /** Staff write an item. A "note" and anything marked staff only never reaches a client-facing reply. */
    public static function add(int $clientId, string $kind, string $text, bool $staffOnly, int $adminId): string
    {
        $text = ContextText::hideSecrets(ContextText::line($text, 500));
        if ($text === '' || !isset(self::KINDS[$kind])) {
            return 'Write the note first.';
        }
        if (!Capsule::table('tblclients')->where('id', $clientId)->exists()) {
            return 'This client no longer exists.';
        }
        self::insertByStaff($clientId, $kind, $text, $staffOnly || $kind === 'note', $adminId);

        return '';
    }

    /** A correction: the old wording stays in the timeline and is not learned again. */
    public static function edit(int $clientId, int $id, string $text, int $adminId): string
    {
        $text = ContextText::hideSecrets(ContextText::line($text, 500));
        $old = self::active($clientId)->where('id', $id)->where('kind', '<>', 'mood')->first();
        if ($text === '' || !$old) {
            return $old ? 'Write the text first.' : 'This item has changed. Refresh and try again.';
        }
        Capsule::connection()->transaction(function () use ($clientId, $old, $text, $adminId) {
            $new = self::insertByStaff($clientId, (string) $old->kind, $text, (int) $old->staff_only === 1, $adminId, $old);
            Capsule::table(self::TABLE)->where('id', $old->id)->update(['state' => 'replaced', 'replaced_by' => $new]);
        });

        return '';
    }

    public static function remove(int $clientId, int $id): string
    {
        return self::active($clientId)->where('id', $id)->update(['state' => 'removed']) ? '' : 'This item has changed. Refresh and try again.';
    }

    public static function pause(int $clientId, bool $paused): void
    {
        self::saveProfile($clientId, ['paused' => $paused ? 1 : 0]);
        if ($paused) {
            ClientProfiler::stop($clientId);
        }
    }

    /** Staff "Forget this client": everything learned goes, and older conversations do not teach it again. */
    public static function forget(int $clientId): int
    {
        if ($clientId <= 0 || !self::ready()) {
            return 0;
        }

        // The row is emptied, not replaced: whoever holds its lock is waited for, so what is being saved now is deleted here too.
        return (int) Capsule::connection()->transaction(function () use ($clientId) {
            self::lockProfile($clientId);
            self::saveProfile($clientId, ['numbers_json' => null, 'numbers_at' => null, 'type' => '', 'mood_now' => null, 'mood_trend' => '', 'forgot_at' => date('Y-m-d H:i:s'),
                'build_state' => '', 'build_cursor' => null, 'build_done' => 0, 'build_total' => 0, 'built_at' => null, 'built_by' => 0]);

            return Capsule::table(self::TABLE)->where('client_id', $clientId)->delete();
        }, 3);
    }

    /** The client's profile row, made first when missing: locking a row that is not there makes two savers block each other. */
    private static function lockProfile(int $clientId)
    {
        Capsule::table(self::PROFILES)->insertOrIgnore(['client_id' => $clientId]);

        return Capsule::table(self::PROFILES)->where('client_id', $clientId)->lockForUpdate()->first();
    }

    /** Was this written before staff pressed Forget? */
    public static function beforeForget(int $clientId, string $at): bool
    {
        $p = $clientId > 0 ? self::profile($clientId) : null;

        return $p && $p->forgot_at && $at <= (string) $p->forgot_at;
    }

    /** WHMCS ClientDelete: nothing stays. */
    public static function forgetClient(int $clientId): int
    {
        if ($clientId <= 0 || !self::ready()) {
            return 0;
        }
        Capsule::table(self::PROFILES)->where('client_id', $clientId)->delete();

        return (int) Capsule::table(self::TABLE)->where('client_id', $clientId)->delete();
    }

    /** WHMCS TicketDelete: what only this ticket taught goes with it. */
    public static function forgetTicket(int $ticketId): int
    {
        return $ticketId > 0 && self::ready()
            ? (int) Capsule::table(self::TABLE)->whereIn('source_type', ['ticket', 'notes'])->where('source_id', $ticketId)->where('admin_id', 0)->delete() : 0;
    }

    /** Daily cron: memory whose client or ticket was deleted without its hook. Also runs while Engine 4 is off. */
    public static function purge(): int
    {
        if (!self::ready()) {
            return 0;
        }
        $clients = function ($q) { $q->select('id')->from('tblclients'); };
        $n = Capsule::table(self::TABLE)->whereNotIn('client_id', $clients)->delete();
        $n += Capsule::table(self::TABLE)->whereIn('source_type', ['ticket', 'notes'])->where('source_id', '>', 0)->where('admin_id', 0)
            ->whereNotIn('source_id', function ($q) { $q->select('id')->from('tbltickets'); })->delete();
        Capsule::table(self::PROFILES)->where('client_id', '>', 0)->whereNotIn('client_id', $clients)->delete();
        if (Capsule::schema()->hasTable(ClientAi::CHATS)) {
            // The customer deleted the assistant chat: what only it taught goes too.
            $n += Capsule::table(self::TABLE)->where('source_type', 'client_ai')->where('admin_id', 0)
                ->whereIn('source_id', function ($q) { $q->select('id')->from(ClientAi::CHATS)->where('status', 'deleted'); })->delete();
        }

        return (int) $n;
    }

    // ------------------------------------------------------------------ helpers

    public static function profile(int $clientId)
    {
        return self::ready() ? Capsule::table(self::PROFILES)->where('client_id', $clientId)->first() : null;
    }

    private static function saveProfile(int $clientId, array $values): void
    {
        Capsule::table(self::PROFILES)->updateOrInsert(['client_id' => $clientId], $values);
    }

    private static function active(int $clientId)
    {
        return Capsule::table(self::TABLE)->where('client_id', $clientId)->where('state', 'active');
    }

    /** With "Only the same person", one contact's items are not used with another, also after staff corrected one; what staff added counts for all. */
    private static function samePerson($q, string $person): void
    {
        if (ConversationMemory::scope() === 'contact') {
            $q->where(function ($w) use ($person) {
                $w->where(function ($s) { $s->where('admin_id', '>', 0)->where('person', ''); });
                if ($person !== '') {
                    $w->orWhere('person', $person);
                }
            });
        }
    }

    private static function insertByStaff(int $clientId, string $kind, string $text, bool $staffOnly, int $adminId, $from = null): int
    {
        $now = date('Y-m-d H:i:s');

        return (int) Capsule::table(self::TABLE)->insertGetId(['client_id' => $clientId, 'person' => (string) ($from->person ?? ''), 'kind' => $kind, 'text' => ChatService::safeStorageText($text),
            'source_type' => (string) ($from->source_type ?? ''), 'source_id' => (int) ($from->source_id ?? 0), 'admin_id' => max(1, $adminId), 'staff_only' => $staffOnly ? 1 : 0,
            'seen_count' => (int) ($from->seen_count ?? 1), 'first_seen_at' => $from->first_seen_at ?? $now, 'last_seen_at' => $now, 'state' => 'active']);
    }

    private static function ago(float $days): string
    {
        return date('Y-m-d H:i:s', time() - (int) round($days * 86400));
    }

    /** "12 minutes ago", for the conversation to carry on from. */
    private static function since(string $at): string
    {
        $min = max(1, (int) round((time() - (strtotime($at) ?: time())) / 60));

        return $min < 90 ? $min . ($min === 1 ? ' minute' : ' minutes') . ' ago' : (int) round($min / 60) . ' hours ago';
    }
}
