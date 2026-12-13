<?php

namespace SahdevCloud\Lib;

use WHMCS\Database\Capsule;

require_once __DIR__ . '/WhmcsTicketTagHelper.php';

/**
 * Stored AI insights per ticket (sentiment, urgency, tone, summary, tags), as the WHMCS ticket list
 * and the staff app show them. Tickets never analysed are left out.
 */
class TicketInsights
{
    /** @param int[] $ticketIds @return array<int, array<string, mixed>> keyed by ticket id */
    public static function forTickets(array $ticketIds): array
    {
        $ticketIds = array_values(array_unique(array_filter(array_map('intval', $ticketIds))));
        if ($ticketIds === []) {
            return [];
        }
        $selectCols = [
            'ticket_id', 'score', 'label', 'urgency', 'client_tone',
            'ticket_summary', 'admin_reply_count', 'last_admin_name', 'analyzed_at',
        ];
        if (Capsule::schema()->hasColumn('tblsahdevcli_sentiment', 'ai_tags_json')) {
            $selectCols[] = 'ai_tags_json';
        }

        $needBulk = [];
        $insights = [];
        foreach (Capsule::table('tblsahdevcli_sentiment')->whereIn('ticket_id', $ticketIds)->get($selectCols) as $row) {
            $tid = (int) $row->ticket_id;
            $tags = [];
            if (!empty($row->ai_tags_json)) {
                $decoded = json_decode($row->ai_tags_json, true);
                if (is_array($decoded)) {
                    $tags = array_values(array_filter($decoded));
                }
            }
            if ($tags === []) {
                $needBulk[] = $tid;
            }
            $insights[$tid] = [
                'sentiment_score'   => (int) $row->score,
                'sentiment_label'   => $row->label,
                'urgency'           => $row->urgency,
                'client_tone'       => $row->client_tone,
                'ticket_summary'    => $row->ticket_summary,
                'admin_reply_count' => (int) $row->admin_reply_count,
                'last_admin_name'   => $row->last_admin_name,
                'analyzed_at'       => $row->analyzed_at,
                'tags'              => $tags,
            ];
        }

        if ($needBulk !== []) {
            $bulk = WhmcsTicketTagHelper::getTagsForTickets($needBulk);
            foreach ($needBulk as $tid) {
                if (!empty($bulk[$tid])) {
                    $insights[$tid]['tags'] = $bulk[$tid];
                }
            }
        }

        return $insights;
    }
}
