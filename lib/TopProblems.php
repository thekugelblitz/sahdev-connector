<?php

namespace SahdevCloud\Lib;

use WHMCS\Database\Capsule;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

/**
 * "Top 5 problems this week": what customers asked about most, so it gets fixed at the source.
 * Tickets opened in a week are grouped by topic: the first Sahdev insight tag when the ticket has
 * one (tblsahdevcli_sentiment.ai_tags_json), else department plus the main word of the subject.
 * No AI call and no ticket text leaves WHMCS. Each group says what to do next: a group whose
 * tickets are linked to an incident looks like a server or product issue; any other group is a
 * candidate for a knowledge-base article.
 */
final class TopProblems
{
    const STOP = ['about', 'after', 'again', 'also', 'cannot', 'could', 'dear', 'does', 'domain', 'from', 'have', 'hello',
        'help', 'issue', 'need', 'please', 'problem', 'regarding', 'request', 'should', 'some', 'support', 'that', 'there',
        'this', 'ticket', 'urgent', 'when', 'with', 'website', 'what', 'working', 'would', 'your'];

    /** The week starting Monday $start (default: the last full week), biggest groups first. */
    public static function week(?int $start = null, int $top = 5): array
    {
        $start = $start ?: strtotime('monday last week 00:00');
        $now = self::groups($start);
        $before = self::groups(strtotime('-1 week', $start));
        $total = array_sum(array_map('count', $now));
        uasort($now, function ($a, $b) { return count($b) <=> count($a); });

        $incidentTickets = [];
        try {
            if (Capsule::schema()->hasTable('tblsahdevcli_incident_tickets')) {
                $ids = array_merge([], ...array_values($now)) ?: [0];
                $incidentTickets = array_flip(Capsule::table('tblsahdevcli_incident_tickets')->whereIn('ticket_id', $ids)
                    ->where('state', '!=', 'unlinked')->pluck('ticket_id')->all());
            }
        } catch (\Throwable $e) {
        }

        $out = [];
        foreach (array_slice($now, 0, max(1, $top), true) as $key => $ids) {
            $linked = count(array_filter($ids, function ($id) use ($incidentTickets) { return isset($incidentTickets[$id]); }));
            $out[] = [
                'topic'      => self::label($key),
                'count'      => count($ids),
                'last_week'  => count($before[$key] ?? []),
                'examples'   => array_slice(array_reverse($ids), 0, 3),
                // Half or more linked to an incident: fix the server or product, not the docs.
                'suggestion' => $linked * 2 >= count($ids) ? 'incident' : 'kb_article',
            ];
        }

        return ['status' => 'success', 'from' => date('Y-m-d', $start), 'to' => date('Y-m-d', strtotime('+6 days', $start)),
            'tickets' => $total, 'problems' => $out];
    }

    /** topic key => ticket ids opened in that week. */
    private static function groups(int $start): array
    {
        $from = date('Y-m-d H:i:s', $start);
        $to = date('Y-m-d H:i:s', strtotime('+1 week', $start));
        $groups = [];
        try {
            $tickets = Capsule::table('tbltickets')->where('date', '>=', $from)->where('date', '<', $to)->limit(5000)
                ->get(['id', 'did', 'title']);
            if (!count($tickets)) {
                return [];
            }
            $ids = [];
            foreach ($tickets as $t) {
                $ids[] = (int) $t->id;
            }
            $tags = [];
            $schema = Capsule::schema();
            if ($schema->hasTable('tblsahdevcli_sentiment') && $schema->hasColumn('tblsahdevcli_sentiment', 'ai_tags_json')) {
                foreach (Capsule::table('tblsahdevcli_sentiment')->whereIn('ticket_id', $ids)->pluck('ai_tags_json', 'ticket_id') as $tid => $json) {
                    $tags[(int) $tid] = json_decode((string) $json, true) ?: [];
                }
            }
            $depts = Capsule::table('tblticketdepartments')->pluck('name', 'id')->all();
            foreach ($tickets as $t) {
                $key = self::key($tags[(int) $t->id] ?? [], (string) ($depts[$t->did] ?? 'Support'), (string) $t->title);
                $groups[$key][] = (int) $t->id;
            }
        } catch (\Throwable $e) {
        }
        return $groups;
    }

    /** "tag:email-delivery", or "subject:Billing|invoice" when the ticket has no topic tag. */
    public static function key(array $tags, string $department, string $subject): string
    {
        foreach ($tags as $tag) {
            $tag = strtolower(trim((string) $tag));
            if (strpos($tag, WhmcsTicketTagHelper::AI_TAG_PREFIX) === 0) {
                $tag = substr($tag, strlen(WhmcsTicketTagHelper::AI_TAG_PREFIX));
            }
            if ($tag !== '' && $tag !== 'needs-human') {
                return 'tag:' . $tag;
            }
        }
        $word = '';
        foreach (preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($subject)) as $w) {
            if (mb_strlen($w) >= 4 && !ctype_digit($w) && !in_array($w, self::STOP, true)) {
                $word = $w;
                break;
            }
        }
        return 'subject:' . $department . '|' . $word;
    }

    /** A key in words: "Email delivery", "Billing: invoice", "Billing". */
    public static function label(string $key): string
    {
        if (strpos($key, 'tag:') === 0) {
            return ucfirst(str_replace(['-', '_'], ' ', substr($key, 4)));
        }
        [$dept, $word] = array_pad(explode('|', substr($key, 8), 2), 2, '');
        return $word === '' ? $dept : $dept . ': ' . $word;
    }
}
