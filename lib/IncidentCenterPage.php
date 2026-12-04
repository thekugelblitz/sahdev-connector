<?php

namespace SahdevCloud\Lib;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

use WHMCS\Database\Capsule;

/**
 * HTML for the incident part of the Incident & Server Monitoring page: open incidents with status, tickets,
 * broadcast (write → preview → send) and recent activity, then the resolved history.
 */
class IncidentCenterPage
{
    /**
     * @param array $ctx action_url (escaped), csrf (token HTML), can_manage, possible, active and resolved (lists of rows),
     *                   preview (null or id, message, after_status, include_closed, rows)
     */
    public static function render(array $ctx): string
    {
        $possible = array_values($ctx['possible'] ?? []);
        $active = array_values($ctx['active']);
        $resolved = array_values($ctx['resolved']);
        $allIds = [];
        foreach (array_merge($possible, $active) as $inc) {
            $allIds = array_merge($allIds, IncidentCenterService::ticketIds($inc));
        }
        $ticketMap = self::tickets($allIds);
        $statuses = IncidentCenterService::ticketStatuses();
        $h = '';
        if ($possible) {
            $h .= '<div class="panel panel-default" style="border-radius: 6px; border: 1px solid var(--sdv-border, #e2e8f0); margin-bottom: 25px;">'
                . '<div class="panel-heading" style="background: var(--sdv-bg-surface, #fff); border-bottom: 2px solid #d69e2e; font-weight: 700; color: #b7791f;">'
                . '<i class="fas fa-question-circle"></i> Possible incidents (' . count($possible) . ')'
                . '<div style="font-weight: normal; font-size: 12px; color: var(--sdv-text-muted, #718096); margin-top: 3px;">Found by counting tickets only, with no server problem confirmed. Check the tickets below, then confirm or dismiss. Never shown to the AI or clients.</div></div><div class="panel-body">';
            foreach ($possible as $inc) {
                $h .= self::card($inc, $ctx, $ticketMap, $statuses);
            }
            $h .= '</div></div>';
        }
        $h .= '<div class="panel panel-default" style="border-radius: 6px; border: 1px solid var(--sdv-border, #e2e8f0); margin-bottom: 25px;">'
            . '<div class="panel-heading" style="background: var(--sdv-bg-surface, #fff); border-bottom: 2px solid #e53e3e; font-weight: 700; color: #e53e3e;">'
            . '<i class="fas fa-exclamation-circle"></i> Open incidents (' . count($active) . ')</div><div class="panel-body">';
        if (!$active) {
            $h .= '<div style="text-align: center; padding: 30px 15px; color: var(--sdv-text-muted, #718096);">'
                . '<i class="fas fa-shield-alt" style="font-size: 40px; color: #48bb78; margin-bottom: 10px; display: block;"></i>'
                . '<strong>No open incidents.</strong> Ticket flow looks normal.</div>';
        }
        foreach ($active as $inc) {
            $h .= self::card($inc, $ctx, $ticketMap, $statuses);
        }
        $h .= '</div></div>';

        return $h . self::history($resolved, $ctx);
    }

    private static function card($inc, array $ctx, array $ticketMap, array $statuses): string
    {
        $id = (int) $inc->id;
        $ids = IncidentCenterService::ticketIds($inc);
        $preview = (isset($ctx['preview']['id']) && (int) $ctx['preview']['id'] === $id) ? $ctx['preview'] : null;
        $form = '<form method="post" action="' . $ctx['action_url'] . '" style="margin:0;">' . $ctx['csrf'] . '<input type="hidden" name="incident_id" value="' . $id . '" />';
        $possible = $inc->status === IncidentCenterService::POSSIBLE;
        $shared = !empty($inc->share_with_ai);
        $h = '<div class="sahdev-incident" style="background: var(--sdv-bg-surface, #fffaf0); border: 1px solid #feebc8; border-left: 4px solid ' . ($possible ? '#d69e2e' : '#dd6b20') . '; border-radius: 6px; padding: 15px; margin-bottom: 15px;">'
            . '<div style="display: flex; justify-content: space-between; align-items: flex-start; gap: 12px; flex-wrap: wrap;"><div>'
            . ($possible ? '<span class="label label-default" style="font-size: 11px;">Not confirmed</span> '
                : '<span class="label label-danger" style="font-size: 11px;">' . self::e($inc->severity) . '</span> ')
            . '<span class="label label-warning" style="font-size: 11px;">' . self::e($inc->status) . '</span>'
            . ($shared && !$possible ? ' <span class="label label-info" style="font-size: 11px;">AI may mention it</span>' : '')
            . '<strong style="font-size: 16px; margin-left: 8px; color: var(--sdv-text-primary, #2d3748);">[' . self::e($inc->incident_num) . '] ' . DisplayText::label($inc->title) . '</strong>'
            . '<div style="font-size: 12px; color: var(--sdv-text-muted, #718096); margin-top: 4px;">Detected ' . self::e(substr((string) $inc->detected_at, 0, 16))
            . ' · Server <strong>' . self::e($inc->server_name ?: 'not known') . '</strong> · <strong>' . count($ids) . '</strong> ticket(s)'
            . (!empty($inc->last_ticket_at) ? ' · last new ticket ' . self::e(substr((string) $inc->last_ticket_at, 0, 16)) : '') . '</div></div>';
        if (!empty($ctx['can_manage']) && $possible) {
            $h .= '<div style="display: flex; gap: 6px; align-items: center;">'
                . $form . '<input type="hidden" name="new_status" value="Active" /><input type="hidden" name="status_note" value="Confirmed by staff." />'
                . '<button type="submit" name="update_incident_status" value="1" class="btn btn-danger btn-sm"><i class="fas fa-check"></i> Confirm incident</button></form>'
                . $form . '<input type="hidden" name="new_status" value="Resolved" /><input type="hidden" name="status_note" value="Dismissed: not a real incident." />'
                . '<button type="submit" name="update_incident_status" value="1" class="btn btn-default btn-sm"><i class="fas fa-times"></i> Dismiss</button></form></div>';
        } elseif (!empty($ctx['can_manage'])) {
            $h .= '<div style="display: flex; flex-direction: column; gap: 6px; align-items: flex-end;">' . $form . '<div style="display: flex; gap: 6px; align-items: center;">'
                . '<label class="sr-only" for="sdvIncStatus' . $id . '">Status</label><select id="sdvIncStatus' . $id . '" name="new_status" class="form-control input-sm" style="width: auto;">';
            foreach (IncidentCenterService::STATUSES as $s) {
                if ($s !== IncidentCenterService::POSSIBLE) {
                    $h .= '<option value="' . $s . '"' . ($s === $inc->status ? ' selected' : '') . '>' . $s . '</option>';
                }
            }
            $h .= '</select><input type="text" name="status_note" class="form-control input-sm" placeholder="Note (optional)" maxlength="500" style="width: 160px;" aria-label="Status note" />'
                . '<button type="submit" name="update_incident_status" value="1" class="btn btn-default btn-sm">Update</button></div></form>'
                . $form . '<input type="hidden" name="share_with_ai" value="' . ($shared ? '0' : '1') . '" />'
                . '<button type="submit" name="set_incident_share" value="1" class="btn btn-' . ($shared ? 'default' : 'info') . ' btn-xs" title="'
                . ($shared ? 'The ticket AI tells clients on these tickets about this incident. Click to stop.' : 'Off: only staff see this incident. On: the ticket AI may tell clients on these tickets about it.') . '">'
                . '<i class="fas fa-robot"></i> ' . ($shared ? 'Stop AI mentioning it' : 'Let AI mention it') . '</button></form></div>';
        }
        $h .= '</div>';

        if (!empty($inc->root_cause_summary)) {
            $h .= '<div style="margin-top: 10px; font-size: 13px;"><strong>Summary:</strong> ' . nl2br(self::e($inc->root_cause_summary)) . '</div>';
        }
        if (!empty($inc->action_plan) && !$possible) {
            $h .= '<div style="margin-top: 6px; font-size: 13px;"><strong>Suggested steps:</strong><br>' . nl2br(self::e($inc->action_plan)) . '</div>';
        }

        $h .= '<details open style="margin-top: 10px;"><summary style="cursor: pointer; font-size: 12px; font-weight: 600;">Tickets (' . count($ids) . ')</summary>'
            . '<div class="table-responsive"><table class="table table-condensed" style="font-size: 12px; margin: 6px 0 0;"><thead><tr><th>Ticket</th><th>Subject</th><th>Client</th><th>Department</th><th>Opened</th><th>Status</th><th>Why it is here</th></tr></thead><tbody>';
        foreach (array_slice($ids, 0, 50) as $tid) {
            $t = $ticketMap[$tid] ?? null;
            $h .= $t
                ? '<tr><td><a href="supporttickets.php?action=view&amp;id=' . (int) $tid . '" target="_blank">#' . self::e($t->tid) . '</a></td><td>' . DisplayText::label($t->title) . '</td><td>' . DisplayText::label($t->client) . '</td>'
                    . '<td>' . DisplayText::label($t->department) . '</td><td>' . self::e(substr((string) $t->date, 0, 16)) . '</td><td>' . self::e($t->status) . '</td><td>' . self::e(self::reason($t, $inc)) . '</td></tr>'
                : '<tr><td colspan="7">Ticket ' . (int) $tid . ' no longer exists</td></tr>';
        }
        if (count($ids) > 50) {
            $h .= '<tr><td colspan="7">and ' . (count($ids) - 50) . ' more</td></tr>';
        }
        $h .= '</tbody></table></div></details>';

        if (!empty($ctx['can_manage']) && !$possible) {
            $h .= self::broadcastBox($inc, $ctx, $preview, $form, $statuses);
        }

        $events = IncidentCenterService::events($id, 8);
        if ($events) {
            $h .= '<details style="margin-top: 8px;"><summary style="cursor: pointer; font-size: 12px; font-weight: 600;">Activity</summary><ul style="font-size: 12px; margin: 6px 0 0; padding-left: 18px;">';
            foreach ($events as $ev) {
                $h .= '<li>' . self::e(substr((string) $ev->created_at, 0, 16)) . ' · ' . self::e($ev->actor) . ': ' . self::e(mb_strimwidth((string) $ev->body, 0, 300, '…')) . '</li>';
            }
            $h .= '</ul></details>';
        }

        return $h . '</div>';
    }

    private static function broadcastBox($inc, array $ctx, ?array $preview, string $form, array $statuses): string
    {
        $message = $preview ? (string) $preview['message'] : (string) ($inc->broadcast_template ?? '');
        $after = $preview ? (string) $preview['after_status'] : 'Answered';
        $closed = $preview && !empty($preview['include_closed']);
        $id = (int) $inc->id;
        $options = '<option value=""' . ($after === '' ? ' selected' : '') . '>Keep each ticket\'s status</option>';
        foreach ($statuses as $s) {
            $options .= '<option value="' . self::e($s) . '"' . ($s === $after ? ' selected' : '') . '>Set to ' . self::e($s) . '</option>';
        }
        $h = '<div style="margin-top: 12px; background: var(--sdv-bg-surface, #fff); border: 1px solid var(--sdv-border, #edf2f7); border-radius: 5px; padding: 10px;">'
            . '<div style="font-size: 12px; font-weight: 700; color: #2b6cb0; margin-bottom: 5px;"><i class="fas fa-bullhorn"></i> Reply to all tickets</div>'
            . $form
            . '<label class="sr-only" for="sdvIncMsg' . $id . '">Message</label><textarea id="sdvIncMsg' . $id . '" name="broadcast_message" class="form-control" rows="5" maxlength="20000" style="font-size: 12px;">' . self::e($message) . '</textarea>'
            . '<div style="font-size: 11px; color: var(--sdv-text-muted, #718096); margin: 4px 0 6px;">{{CLIENT_NAME}} becomes each client\'s first name. Each client gets the normal WHMCS reply email.</div>'
            . '<div style="display: flex; gap: 10px; align-items: center; flex-wrap: wrap;">'
            . '<label class="sr-only" for="sdvIncAfter' . $id . '">Ticket status after reply</label><select id="sdvIncAfter' . $id . '" name="after_status" class="form-control input-sm" style="width: auto;">' . $options . '</select>'
            . '<label style="font-size: 12px; font-weight: normal; margin: 0;"><input type="checkbox" name="include_closed" value="1"' . ($closed ? ' checked' : '') . ' /> Include closed tickets</label>'
            . '<button type="submit" name="broadcast_preview" value="1" class="btn btn-default btn-sm"><i class="fas fa-eye"></i> Preview</button></div></form>';

        if ($preview) {
            $send = array_filter($preview['rows'], function ($r) { return $r['action'] === 'send'; });
            $h .= '<table class="table table-condensed" style="font-size: 12px; margin: 10px 0 6px;"><thead><tr><th>Ticket</th><th>Client</th><th>Status</th><th>Result</th></tr></thead><tbody>';
            foreach ($preview['rows'] as $r) {
                $h .= '<tr><td>#' . self::e($r['tid']) . '</td><td>' . DisplayText::label($r['client']) . '</td><td>' . self::e($r['status']) . '</td><td>'
                    . ($r['action'] === 'send' ? '<span style="color: #2f855a;">Will send</span>' : '<span style="color: #718096;">Skip: ' . self::e($r['reason']) . '</span>') . '</td></tr>';
            }
            $h .= '</tbody></table>';
            if ($send) {
                $h .= $form . '<input type="hidden" name="broadcast_message" value="' . self::e($message) . '" />'
                    . '<input type="hidden" name="after_status" value="' . self::e($after) . '" />'
                    . ($closed ? '<input type="hidden" name="include_closed" value="1" />' : '')
                    . '<button type="submit" name="apply_broadcast_reply" value="1" class="btn btn-primary btn-sm" onclick="return confirm(\'Send this reply to ' . count($send) . ' ticket(s)? Clients get it by email.\');">'
                    . '<i class="fas fa-paper-plane"></i> Send to ' . count($send) . ' ticket(s)</button></form>';
            } else {
                $h .= '<div style="font-size: 12px;">No ticket would receive this message.</div>';
            }
        }

        return $h . '</div>';
    }

    private static function history(array $resolved, array $ctx): string
    {
        if (!$resolved) {
            return '';
        }
        $h = '<div class="panel panel-default" style="border-radius: 6px; border: 1px solid var(--sdv-border, #e2e8f0); margin-bottom: 25px;">'
            . '<div class="panel-heading" style="font-weight: 700;"><i class="fas fa-history"></i> Recently resolved</div>'
            . '<div class="panel-body" style="padding: 0;"><table class="table table-condensed" style="font-size: 12px; margin: 0;"><thead><tr><th>Incident</th><th>Detected</th><th>Resolved</th><th>Closed by</th><th>Tickets</th>'
            . (!empty($ctx['can_manage']) ? '<th></th>' : '') . '</tr></thead><tbody>';
        foreach ($resolved as $inc) {
            $closedBy = !empty($inc->auto_closed) ? 'Automatically (quiet)' : (string) ($inc->closed_by ?? '');
            $h .= '<tr><td>[' . self::e($inc->incident_num) . '] ' . DisplayText::label($inc->title) . '</td><td>' . self::e(substr((string) $inc->detected_at, 0, 16)) . '</td>'
                . '<td>' . self::e(substr((string) ($inc->resolved_at ?? ''), 0, 16)) . '</td><td>' . self::e($closedBy) . '</td><td>' . count(IncidentCenterService::ticketIds($inc)) . '</td>';
            if (!empty($ctx['can_manage'])) {
                $h .= '<td><form method="post" action="' . $ctx['action_url'] . '" style="margin:0;">' . $ctx['csrf']
                    . '<input type="hidden" name="incident_id" value="' . (int) $inc->id . '" /><input type="hidden" name="new_status" value="Active" />'
                    . '<button type="submit" name="update_incident_status" value="1" class="btn btn-default btn-xs">Reopen</button></form></td>';
            }
            $h .= '</tr>';
        }

        return $h . '</tbody></table></div></div>';
    }

    /**
     * id => {tid, title, status, client, department, date, plus what links it to a server: domain and server of the
     * service it names, the client's active servers and its AI tags} for the listed tickets.
     */
    private static function tickets(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if (!$ids) {
            return [];
        }
        $out = [];
        try {
            $schema = Capsule::schema();
            $query = Capsule::table('tbltickets as t')->leftJoin('tblclients as c', 'c.id', '=', 't.userid')->whereIn('t.id', $ids);
            $cols = ['t.id', 't.tid', 't.title', 't.status', 't.name', 't.date', 't.userid', 't.service', 'c.firstname', 'c.lastname'];
            if ($schema->hasTable('tblticketdepartments')) {
                $query->leftJoin('tblticketdepartments as d', 'd.id', '=', 't.did');
                $cols[] = 'd.name as department';
            }
            if ($schema->hasTable('tblsahdevcli_sentiment') && $schema->hasColumn('tblsahdevcli_sentiment', 'ai_tags_json')) {
                $query->leftJoin('tblsahdevcli_sentiment as s', 's.ticket_id', '=', 't.id');
                $cols[] = 's.ai_tags_json';
            }
            $hostIds = [];
            $userIds = [];
            foreach ($query->get($cols) as $r) {
                $r->client = trim(((string) ($r->firstname ?? '')) . ' ' . ((string) ($r->lastname ?? ''))) ?: (string) ($r->name ?? '');
                $r->department = (string) ($r->department ?? '');
                $tags = json_decode((string) ($r->ai_tags_json ?? ''), true);
                $r->tags = is_array($tags) ? array_values(array_filter($tags, 'is_string')) : [];
                $r->host_id = preg_match('/^S([0-9]+)$/i', (string) $r->service, $m) ? (int) $m[1] : 0;
                $r->servers = [];
                $hostIds[] = $r->host_id;
                $userIds[] = (int) $r->userid;
                $out[(int) $r->id] = $r;
            }
        } catch (\Throwable $e) {
            return $out;
        }
        // Separate, so the table above still shows when the server links cannot be read.
        try {
            if (Capsule::schema()->hasTable('tblhosting')) {
                $hosts = Capsule::table('tblhosting')->whereIn('id', array_filter($hostIds))->get(['id', 'domain', 'server'])->keyBy('id');
                $byUser = [];
                foreach (Capsule::table('tblhosting')->whereIn('userid', array_filter($userIds))->whereIn('domainstatus', ['Active', 'Suspended'])
                    ->where('server', '>', 0)->get(['userid', 'server']) as $h) {
                    $byUser[(int) $h->userid][(int) $h->server] = true;
                }
                foreach ($out as $r) {
                    $r->host = $hosts[$r->host_id] ?? null;
                    $r->servers = array_keys($byUser[(int) $r->userid] ?? []);
                }
            }
        } catch (\Throwable $e) {
        }

        return $out;
    }

    /** Why a ticket is in an incident, by the same links IncidentDetectionService::serverIdsFor() uses. */
    private static function reason($t, $inc): string
    {
        $sid = (int) ($inc->server_id ?? 0);
        $other = function ($server) use ($sid) {
            return $sid > 0 && (int) $server !== $sid ? ' (a different server)' : '';
        };
        if (!empty($t->host)) {
            $why = 'Service named: ' . ((string) $t->host->domain !== '' ? $t->host->domain : 'service ' . (int) $t->host_id) . $other($t->host->server);
        } elseif (count($t->servers ?? []) === 1) {
            $why = "Client's only server" . $other($t->servers[0]);
        } elseif (count($t->servers ?? []) > 1) {
            $why = 'Client has services on ' . count($t->servers) . ' servers (older rule)';
        } else {
            $why = 'No server link (older rule)';
        }

        return $why . (!empty($t->tags) ? '; AI tags: ' . implode(', ', array_slice($t->tags, 0, 4)) : '');
    }

    private static function e($v): string
    {
        return htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
