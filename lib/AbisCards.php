<?php

namespace SahdevCloud\Lib;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

use WHMCS\Database\Capsule;

require_once __DIR__ . '/Abis.php';
require_once __DIR__ . '/AbisCopy.php';

/**
 * ABIS shelf 3: one short AI note per ticket, the "card": topic, problem, cause, fix, mood, solved.
 *
 * The AI reads a ticket once, when it is closed or has been quiet for 3 days, and again only when a reply
 * arrived after the ticket was sent (the card keeps the last-reply time it saw). Tickets go to Sahdev Cloud in batches without hurry (half price on Claude) and come back on a
 * later cron run. Reading costs money, so nothing is sent before the owner approved an amount; reading stops
 * when Sahdev Cloud says that amount is spent, and goes on after the next approval.
 *
 * Cards are found again with MySQL's full-text search (a LIKE search where the server has none).
 */
final class AbisCards
{
    /** Tickets per call to Cloud, and calls per run. */
    const PER_CALL = 50;
    const CALLS = 10;
    /** A ticket is read when closed, or when its last reply is this many days old. */
    const QUIET_DAYS = 3;
    /** Longest text of one message and of a whole ticket that is sent. */
    const MESSAGE = 2000;
    const TICKET = 12000;
    /** A ticket sent this long ago with no card back is sent again. */
    const LOST = 2 * 86400;

    const MOODS = ['calm', 'worried', 'upset', 'angry', 'happy'];

    private static function cloud()
    {
        try {
            return Cloud\CloudProvider::current();
        } catch (\Throwable $e) {
            return null;
        }
    }

    public static function ensureTable(): void
    {
        if (Abis::get('cards_made')) {
            return;
        }
        $t = Abis::t('cards');
        $columns = '`id` INT NOT NULL PRIMARY KEY, `day` VARCHAR(10) NOT NULL DEFAULT \'\', `did` INT NOT NULL DEFAULT 0, `topic` VARCHAR(120) NOT NULL DEFAULT \'\', `problem` TEXT NULL, `cause` TEXT NULL, `fix` TEXT NULL, '
            . '`mood` VARCHAR(16) NOT NULL DEFAULT \'\', `solved` INT NOT NULL DEFAULT 0, `state` VARCHAR(10) NOT NULL DEFAULT \'queued\', `upto` INT NOT NULL DEFAULT 0, `sent_at` INT NOT NULL DEFAULT 0, `seen` VARCHAR(19) NOT NULL DEFAULT \'\', `read_at` VARCHAR(19) NOT NULL DEFAULT \'\'';
        $db = Capsule::connection();
        $fulltext = 0;
        if (Abis::mysql()) {
            try {
                $db->statement('CREATE TABLE IF NOT EXISTS ' . $t . ' (' . $columns . ', FULLTEXT KEY `abis_cards_text` (`topic`, `problem`, `cause`, `fix`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
                $fulltext = 1;
            } catch (\Throwable $e) {
                // An old server without full-text search on InnoDB: the same table without it.
            }
        }
        if (!$fulltext) {
            $db->statement('CREATE TABLE IF NOT EXISTS ' . $t . ' (' . $columns . ')');
        }
        Abis::set('cards_fulltext', $fulltext);
        Abis::set('cards_made', 1);
    }

    // ── Money: the quote, the approval and what is spent ─────────────────────────────────────

    /**
     * What Sahdev Cloud charges and has charged: {rate_usd_per_1000, spent_usd, model, basis}, or null when Cloud
     * did not answer. Kept 10 minutes.
     */
    public static function usage(bool $fresh = false): ?array
    {
        $read = (array) Abis::get('read', []);
        $make = function () use ($read) {
            $cloud = self::cloud();
            if ($cloud === null) {
                return null;
            }
            try {
                $u = $cloud->abisUsage((string) ($read['since'] ?? ''));

                return isset($u['rate_usd_per_1000']) ? ['rate_usd_per_1000' => (float) $u['rate_usd_per_1000'], 'spent_usd' => (float) ($u['spent_usd'] ?? 0), 'model' => (string) ($u['model'] ?? ''), 'basis' => (string) ($u['basis'] ?? '')] : null;
            } catch (\Throwable $e) {
                return null;
            }
        };
        if ($fresh) {
            Abis::set('cache:usage', null);
        }
        $hit = Abis::get('cache:usage');
        if (is_array($hit) && is_array($hit['data'] ?? null) && (time() - (int) $hit['at']) < 600) {
            return $hit['data'];
        }
        $data = $make();
        if ($data !== null) {
            Abis::set('cache:usage', ['at' => time(), 'data' => $data]);
        }

        return $data;
    }

    /** Tickets waiting to be read now, in the copied range. */
    public static function waiting(): int
    {
        self::ensureTable();

        return (int) Capsule::connection()->selectOne('SELECT COUNT(*) AS n FROM ' . Abis::t('tickets') . ' t LEFT JOIN ' . Abis::t('cards') . ' c ON c.`id` = t.`id` WHERE ' . self::due(), self::dueBind())->n;
    }

    private static function due(): string
    {
        return "(t.`status` = 'Closed' OR t.`lastreply` < ?) AND (c.`id` IS NULL OR (c.`state` = 'done' AND t.`lastreply` > c.`seen`))";
    }

    private static function dueBind(): array
    {
        return [date('Y-m-d H:i:s', time() - self::QUIET_DAYS * 86400)];
    }

    /** The price before anything is sent: {tickets, usd, rate_usd_per_1000, model, basis} or an error. */
    public static function quote(): array
    {
        $usage = self::usage(true);
        if ($usage === null) {
            return ['status' => 'error', 'code' => 'no_cloud', 'message' => 'Sahdev Cloud did not answer with the price. Try again in a minute.'];
        }
        $tickets = self::waiting();

        return ['status' => 'success', 'tickets' => $tickets, 'usd' => round($tickets * $usage['rate_usd_per_1000'] / 1000, 2)] + $usage + ['state' => self::state()];
    }

    /**
     * The owner's yes to an amount in USD. It adds to what was approved before; reading never goes past the total.
     */
    public static function approve(float $usd, int $adminId): array
    {
        if ($usd <= 0 || $usd > 5000) {
            return ['status' => 'error', 'code' => 'bad_amount', 'message' => 'The amount to approve is between 0.01 and 5,000 USD.'];
        }
        $read = (array) Abis::get('read', []);
        $read['usd'] = round((float) ($read['usd'] ?? 0) + $usd, 2);
        $read['since'] = (string) ($read['since'] ?? gmdate('Y-m-d H:i:s'));
        $read['by'] = $adminId;
        $read['at'] = time();
        Abis::set('read', $read);
        Abis::set('cache:usage', null);

        return ['status' => 'success', 'state' => self::state()];
    }

    /** For the page: what is approved, spent, read and waiting. */
    public static function state(): array
    {
        $read = (array) Abis::get('read', []);
        $counts = ['done' => 0, 'queued' => 0, 'failed' => 0];
        try {
            self::ensureTable();
            foreach (Capsule::connection()->select('SELECT `state` AS s, COUNT(*) AS n FROM ' . Abis::t('cards') . ' GROUP BY `state`') as $row) {
                $counts[(string) $row->s] = (int) $row->n;
            }
        } catch (\Throwable $e) {
            // No warehouse yet.
        }
        $usage = self::usage();

        return [
            'approved_usd' => round((float) ($read['usd'] ?? 0), 2),
            'spent_usd' => $usage === null ? null : round($usage['spent_usd'], 4),
            'read' => $counts['done'], 'at_cloud' => $counts['queued'], 'failed' => $counts['failed'],
            'paused' => (string) Abis::get('read_paused', ''),
        ];
    }

    // ── The run ─────────────────────────────────────────────────────────────────────────────

    /** Cron: takes the cards Cloud has finished, then sends the next tickets while the approved amount lasts. */
    public static function tick(int $seconds): array
    {
        $cloud = self::cloud();
        if ($cloud === null || Abis::db() === null || !AbisCopy::columns('tickets')) {
            return ['skipped' => true];
        }
        self::ensureTable();
        $deadline = microtime(true) + max(1, $seconds);
        $out = ['collected' => self::collect($cloud), 'sent' => 0];
        $db = Capsule::connection();
        $db->statement('DELETE FROM ' . Abis::t('cards') . " WHERE `state` = 'queued' AND `sent_at` < ?", [time() - self::LOST]);

        $read = (array) Abis::get('read', []);
        $usage = self::usage();
        if (empty($read['usd']) || $usage === null) {
            return $out;
        }
        $each = max(0.0001, $usage['rate_usd_per_1000'] / 1000);
        $atCloud = (int) $db->selectOne('SELECT COUNT(*) AS n FROM ' . Abis::t('cards') . " WHERE `state` = 'queued'")->n;
        // What is left after the bill so far and the tickets still at Cloud, counted at the quoted rate.
        $room = (int) floor(((float) $read['usd'] - $usage['spent_usd']) / $each) - $atCloud;
        if ($room < 1) {
            Abis::set('read_paused', $atCloud > 0 ? '' : 'The approved amount is used up.');

            return $out;
        }
        Abis::set('read_paused', '');
        for ($call = 0; $call < self::CALLS && $room > 0 && microtime(true) < $deadline; $call++) {
            $tickets = $db->select('SELECT t.`id`, t.`did`, t.`date`, t.`title`, t.`message`, t.`lastreply` FROM ' . Abis::t('tickets') . ' t LEFT JOIN ' . Abis::t('cards') . ' c ON c.`id` = t.`id` WHERE ' . self::due() . ' ORDER BY t.`id` DESC LIMIT ' . min(self::PER_CALL, $room), self::dueBind());
            if (!$tickets) {
                break;
            }
            $items = [];
            foreach ($tickets as $ticket) {
                $items[] = ['ref' => 'abis:' . (int) $ticket->id, 'purpose' => 'abis_card', 'context' => ['subject' => mb_substr((string) $ticket->title, 0, 300), 'messages' => self::messages($ticket)]];
            }
            try {
                if ($cloud->batchQueue($items) < 1) {
                    break;
                }
            } catch (\Throwable $e) {
                Abis::set('read_paused', self::plain($e));
                break;
            }
            $now = time();
            foreach ($tickets as $ticket) {
                $db->statement('DELETE FROM ' . Abis::t('cards') . ' WHERE `id` = ?', [(int) $ticket->id]);
                $db->statement('INSERT INTO ' . Abis::t('cards') . " (`id`, `day`, `did`, `state`, `sent_at`, `seen`) VALUES (?, ?, ?, 'queued', ?, ?)", [(int) $ticket->id, substr((string) $ticket->date, 0, 10), (int) $ticket->did, $now, (string) $ticket->lastreply]);
            }
            $out['sent'] += count($tickets);
            $room -= count($tickets);
        }

        return $out;
    }

    /** The ticket as the AI gets it: the question, replies and staff notes in order, each cut to MESSAGE, all to TICKET. */
    private static function messages($ticket): array
    {
        $db = Capsule::connection();
        $rows = [['admin' => false, 'date' => (string) $ticket->date, 'message' => (string) $ticket->message]];
        foreach ($db->select('SELECT `date`, `message`, `admin` FROM ' . Abis::t('replies') . ' WHERE `tid` = ? ORDER BY `id`', [(int) $ticket->id]) as $r) {
            $rows[] = ['admin' => trim((string) $r->admin) !== '', 'date' => (string) $r->date, 'message' => (string) $r->message];
        }
        if (AbisCopy::columns('notes')) {
            foreach ($db->select('SELECT `date`, `message` FROM ' . Abis::t('notes') . ' WHERE `ticketid` = ? ORDER BY `id`', [(int) $ticket->id]) as $n) {
                $rows[] = ['admin' => true, 'date' => (string) $n->date, 'message' => '[Staff note] ' . $n->message];
            }
        }
        usort($rows, function ($a, $b) { return strcmp($a['date'], $b['date']); });
        $left = self::TICKET;
        $out = [];
        foreach ($rows as $row) {
            $text = mb_substr(trim((string) preg_replace('/\s+/u', ' ', strip_tags($row['message']))), 0, min(self::MESSAGE, $left));
            if ($text === '') {
                continue;
            }
            $out[] = ['admin' => $row['admin'], 'date' => $row['date'], 'message' => $text];
            $left -= mb_strlen($text);
            if ($left < 200) {
                break;
            }
        }

        return $out ?: [['admin' => false, 'date' => (string) $ticket->date, 'message' => '(empty)']];
    }

    /** Writes the cards Cloud finished. A card that could not be read as one is marked failed and is not asked for again. */
    private static function collect($cloud): int
    {
        try {
            $items = $cloud->batchCollect('abis_card');
        } catch (\Throwable $e) {
            return 0;
        }
        $db = Capsule::connection();
        $n = 0;
        foreach ($items as $item) {
            if (!preg_match('/^abis:(\d+)$/', (string) ($item['ref'] ?? ''), $m)) {
                continue;
            }
            $card = ($item['status'] ?? '') === 'done' ? self::parse((string) ($item['summary'] ?? '')) : null;
            if ($card === null) {
                $db->statement('UPDATE ' . Abis::t('cards') . " SET `state` = 'failed', `read_at` = ? WHERE `id` = ?", [date('Y-m-d H:i:s'), (int) $m[1]]);
                continue;
            }
            $db->statement('UPDATE ' . Abis::t('cards') . " SET `topic` = ?, `problem` = ?, `cause` = ?, `fix` = ?, `mood` = ?, `solved` = ?, `state` = 'done', `read_at` = ? WHERE `id` = ?",
                [$card['topic'], $card['problem'], $card['cause'], $card['fix'], $card['mood'], $card['solved'], date('Y-m-d H:i:s'), (int) $m[1]]);
            $n++;
        }
        if ($n > 0) {
            Abis::forget('cache:dash');
        }

        return $n;
    }

    /** A card from the model's JSON, or null. */
    public static function parse(string $text): ?array
    {
        if (!preg_match('/\{.*\}/s', $text, $m)) {
            return null;
        }
        $j = json_decode($m[0], true);
        if (!is_array($j) || trim((string) ($j['problem'] ?? '')) === '') {
            return null;
        }
        $line = function ($v, int $max) { return mb_substr(trim((string) preg_replace('/\s+/u', ' ', is_scalar($v) ? (string) $v : '')), 0, $max); };
        $mood = strtolower($line($j['mood'] ?? '', 16));

        return [
            'topic' => strtolower($line($j['topic'] ?? '', 120)), 'problem' => $line($j['problem'], 600), 'cause' => $line($j['cause'] ?? '', 600), 'fix' => $line($j['fix'] ?? '', 800),
            'mood' => in_array($mood, self::MOODS, true) ? $mood : '', 'solved' => empty($j['solved']) ? 0 : 1,
        ];
    }

    // ── Finding cards again ─────────────────────────────────────────────────────────────────

    /**
     * The cards that fit the words best, newest first among equals.
     *
     * @return array<int, array{id:int,day:string,topic:string,problem:string,cause:string,fix:string,solved:int}>
     */
    public static function search(string $words, int $limit = 20, bool $solvedOnly = false): array
    {
        self::ensureTable();
        $terms = array_values(array_unique(array_filter(preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($words)), function ($w) { return mb_strlen($w) >= 3; })));
        $terms = array_slice($terms, 0, 8);
        if (!$terms) {
            return [];
        }
        $t = Abis::t('cards');
        $where = "`state` = 'done'" . ($solvedOnly ? ' AND `solved` = 1' : '');
        $limit = max(1, min(50, $limit));
        $db = Capsule::connection();
        $rows = [];
        if (Abis::get('cards_fulltext')) {
            try {
                $rows = $db->select('SELECT `id`, `day`, `topic`, `problem`, `cause`, `fix`, `solved` FROM ' . $t . ' WHERE ' . $where . ' AND MATCH (`topic`, `problem`, `cause`, `fix`) AGAINST (? IN NATURAL LANGUAGE MODE) ORDER BY MATCH (`topic`, `problem`, `cause`, `fix`) AGAINST (? IN NATURAL LANGUAGE MODE) DESC, `id` DESC LIMIT ' . $limit, [implode(' ', $terms), implode(' ', $terms)]);
            } catch (\Throwable $e) {
                $rows = [];
            }
        }
        if (!$rows) {
            // Without full-text search (or when it found nothing, as with words it skips): cards that hold the most of the words.
            $score = [];
            $bind = [];
            foreach ($terms as $term) {
                $like = '%' . $term . '%'; // letters and digits only (the split above)
                $score[] = '(CASE WHEN `topic` LIKE ? OR `problem` LIKE ? OR `cause` LIKE ? OR `fix` LIKE ? THEN 1 ELSE 0 END)';
                array_push($bind, $like, $like, $like, $like);
            }
            $sum = implode(' + ', $score);
            $rows = $db->select('SELECT `id`, `day`, `topic`, `problem`, `cause`, `fix`, `solved` FROM ' . $t . ' WHERE ' . $where . ' AND (' . $sum . ') > 0 ORDER BY (' . $sum . ') DESC, `id` DESC LIMIT ' . $limit, array_merge($bind, $bind));
        }

        return array_map(function ($r) {
            return ['id' => (int) $r->id, 'day' => (string) $r->day, 'topic' => (string) $r->topic, 'problem' => (string) $r->problem, 'cause' => (string) $r->cause, 'fix' => (string) $r->fix, 'solved' => (int) $r->solved];
        }, $rows);
    }

    /** A card as one fact line for the AI. No client name is in a card: the reader is told to leave names out. */
    public static function fact(array $card): string
    {
        return 'Ticket ' . $card['id'] . ' (' . $card['day'] . ', ' . ($card['solved'] ? 'solved' : 'not solved') . '): ' . $card['topic'] . '. Problem: ' . $card['problem']
            . ($card['cause'] !== '' ? ' Cause: ' . $card['cause'] : '') . ($card['fix'] !== '' ? ' Fix: ' . $card['fix'] : '');
    }

    private static function plain(\Throwable $e): string
    {
        return mb_substr((string) preg_replace('/\s+/', ' ', $e->getMessage()), 0, 200);
    }
}
