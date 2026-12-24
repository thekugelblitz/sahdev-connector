<?php
namespace SahdevCloud\Lib;

use WHMCS\Database\Capsule;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

/**
 * 6.9.82: Site fixes on servers that use MCP connectors. The fix chat's AI reads the account through MCP and proposes
 * each change as a step; staff apply it here. It runs through Sahdev Cloud (mcp/call, journaled there with undo) and
 * is written to this WHMCS's own change history (AccountTransaction, kind "mcp"), which Site fixes, the staff app and
 * Sahdev Cloud's Hosting changes page show. Undo and redo of such a line go to Cloud (mcp/actions/{id}/undo|redo).
 */
class McpChanges
{
    /** Test seam: callable(int $actionId, string $op, string $by): array ['code', 'json']. */
    public static $cloudAction = null;

    /** Whether the fix chat works on this account through MCP: the fix chat switch, and its server on for this admin. */
    public static function forSite(array $acct, int $adminId): bool
    {
        return (int) ($acct['service_id'] ?? 0) > 0 && $adminId > 0 && McpTools::on('fix_chat')
            && McpServers::usableBy((int) ($acct['server_id'] ?? 0), $adminId) !== null;
    }

    /**
     * Runs one step staff applied, and writes it to the change history.
     *
     * @param array $step service_id, tool, arguments, summary (McpTools proposal)
     * @param array $meta via (fix_chat, app), source_id (the chat), domain
     * @return array AccountTransaction::run()'s shape: ok, status, id, message
     */
    public static function apply(int $adminId, array $step, array $meta): array
    {
        $serviceId = (int) ($step['service_id'] ?? 0);
        $acct = McpBinding::account($serviceId, (string) ($step['cp_user'] ?? ''));
        if (!$acct) {
            return ['ok' => false, 'status' => 'refused', 'id' => 0, 'message' => 'The hosting service of this step is no longer active.'];
        }
        $by = AccountProposals::adminActor($adminId) . (($meta['via'] ?? '') === 'app' ? ' (staff app)' : '');
        $r = McpTools::run('fix_chat', McpTools::CALL, ['service_id' => $serviceId, 'tool' => (string) $step['tool'], 'arguments' => (array) ($step['arguments'] ?? []), 'edit' => $step['edit'] ?? null],
            'Fix chat: ' . $by, ['admin_id' => $adminId, 'services' => [$serviceId], 'acct' => $acct]);

        return self::record($acct, $step, $r, $by, $meta + ['via' => 'fix_chat']);
    }

    /**
     * 6.10.34: the steps a client approved in a ticket with their PIN (AccountProposals, fix "mcp"), in order. The first
     * one that does not work ends it. Everything is checked again here: the service, its server and the switches.
     *
     * @return array AccountTransaction::run()'s shape: ok, status, id, message, steps (name, ok, note)
     */
    public static function forCustomer($row, string $by): array
    {
        $out = ['ok' => false, 'status' => 'refused', 'id' => 0, 'message' => 'There is nothing to change.', 'steps' => []];
        $s = ClientAi::settings();
        foreach ((array) json_decode((string) $row->input, true) as $step) {
            $serviceId = (int) ($step['service_id'] ?? 0);
            $own = Capsule::table('tblhosting')->where('id', $serviceId)->where('userid', (int) $row->client_id)->where('domainstatus', 'Active')->first(['server']);
            $acct = $own && ClientAccess::aiAllowed((int) $row->client_id) && ClientAi::mcpServer((int) $own->server, $s) !== null
                ? McpBinding::account($serviceId, (string) ($step['cp_user'] ?? '')) : null;
            if ($acct) {
                $r = self::record($acct + ['client_id' => (int) $row->client_id], $step, McpTools::run(TicketAgent::SURFACE, McpTools::CALL,
                    ['service_id' => $serviceId, 'tool' => (string) $step['tool'], 'arguments' => (array) ($step['arguments'] ?? []), 'edit' => $step['edit'] ?? null], mb_strimwidth($by, 0, 100, '…'),
                    ['client' => (int) $row->client_id, 'admin_id' => 0, 'services' => [$serviceId], 'may_change' => true, 'acct' => $acct,
                        'blocked' => McpServers::patterns((string) ($s['client_ai_blocked'] ?? ''))]),
                    $by, ['via' => 'ticket', 'source' => 'customer', 'source_id' => (int) $row->id, 'domain' => (string) $row->domain]);
            } else {
                $r = ['ok' => false, 'status' => 'refused', 'id' => 0, 'message' => ChatService::assistantName() . ' may no longer work on this hosting account.'];
            }
            $out['steps'][] = ['name' => (string) $step['summary'], 'ok' => $r['ok'], 'note' => $r['message']];
            // A refused step after one that ran: the history line of the one that ran stays the id.
            $out = ['ok' => $r['ok'], 'status' => $r['id'] || !$out['id'] ? $r['status'] : 'failed', 'id' => $r['id'] ?: $out['id'], 'message' => $r['message']] + $out;
            if (!$r['ok']) {
                break;
            }
        }

        return $out;
    }

    /** Cloud's answer to one step, written to the change history. */
    private static function record(array $acct, array $step, array $r, string $by, array $meta): array
    {
        if (empty($r['action_id'])) {
            // Refused before anything ran (switch off, server off for this role, tool not allowed): no history line.
            return ['ok' => false, 'status' => 'refused', 'id' => 0, 'message' => (string) ($r['error'] ?? 'Sahdev Cloud did not run the step.')];
        }
        $outcome = (string) $r['outcome'];
        $status = $outcome === 'done' ? (!empty($r['reversible']) ? 'kept' : 'done') : ($outcome === 'unknown' ? 'stuck' : 'failed');
        $id = AccountTransaction::recordMcp($acct, [
            'label' => (string) ($step['summary'] ?? $step['tool']), 'tool' => (string) $step['tool'], 'fields' => array_keys((array) ($step['arguments'] ?? [])),
            'action_id' => (int) $r['action_id'], 'connection_id' => (int) $r['connection_id'], 'status' => $status,
            'result' => $outcome === 'done' ? ($status === 'kept' ? 'Done. It can be undone for ' . AccountTransaction::UNDO_HOURS . ' hours.' : 'Done. This change cannot be undone.')
                : (string) ($r['error'] ?? 'The panel reported an error.'),
            'input' => (array) ($step['arguments'] ?? []) + (isset($step['edit']) ? ['edit' => $step['edit']] : []), 'answer' => $r,
            'by' => $by, 'source' => (string) ($meta['source'] ?? 'staff'), 'via' => (string) $meta['via'], 'source_id' => (int) ($meta['source_id'] ?? 0), 'domain' => (string) ($meta['domain'] ?? $acct['domain']),
        ]);
        $message = $outcome === 'done' ? ((string) $step['summary'] . ': done.' . ($status === 'kept' ? ' It can be undone for ' . AccountTransaction::UNDO_HOURS . ' hours.' : ' It cannot be undone.'))
            : ($outcome === 'unknown' ? 'No answer from the panel: the change may or may not have happened. Check the panel before trying again.' : 'Not done: ' . (string) ($r['error'] ?? 'the panel refused it.'));

        return ['ok' => $outcome === 'done', 'status' => $status, 'id' => $id, 'message' => $message];
    }

    /** Undo of an "mcp" history line (AccountTransaction::undo): a fresh key for the account, then Cloud undoes it. */
    public static function undo($row, string $by, int $adminId): array
    {
        return self::again($row, 'undo', $by, $adminId);
    }

    /** Redo of an undone "mcp" line (AccountTransaction::redo): Cloud makes it again on the same action. */
    public static function redo($row, string $by, int $adminId): array
    {
        return self::again($row, 'redo', $by, $adminId);
    }

    private static function again($row, string $op, string $by, int $adminId): array
    {
        $no = static function (string $message) use ($row) {
            return ['ok' => false, 'status' => 'refused', 'id' => (int) $row->id, 'message' => $message, 'steps' => []];
        };
        // 6.9.94: a change the customer's own AI assistant made (6.10.34: or Autopilot, approved in a ticket), the customer may undo too (client area, with their PIN),
        // while its server is still allowed for the assistant.
        $server = $adminId <= 0 && in_array((string) ($row->via ?? ''), ['client_ai', 'ticket'], true) ? ClientAi::mcpServer((int) ($row->server_id ?? 0)) : null;
        if ($adminId <= 0 && !$server) {
            return $no('Only our support team can ' . ($op === 'undo' ? 'undo this change' : 'make this change again') . '. Please ask us in a ticket.');
        }
        $t = (array) json_decode((string) $row->target, true);
        try {
            McpBinding::connection((int) $row->service_id, $adminId, false, (string) $row->cp_user, $server, true); // a full key with time left, so Cloud can reach the account
            $resp = self::$cloudAction ? call_user_func(self::$cloudAction, (int) ($t['action_id'] ?? 0), $op, $by)
                : self::cloud()->mcpAction((int) ($t['action_id'] ?? 0), $op, $by);
        } catch (\Throwable $e) {
            return $no(mb_strimwidth($e->getMessage(), 0, 300, '…'));
        }
        $json = (array) ($resp['json'] ?? []);
        $now = AccountProposals::now();
        ChangeHistory::keep($op, 0, (int) $row->id, ['by' => $by, 'http' => (int) ($resp['code'] ?? 0), 'answer' => $json]);
        if (($resp['code'] ?? 0) === 200 && ($json['status'] ?? '') === 'success' && ($json['action']['outcome'] ?? '') === 'done') {
            if ($op === 'undo') {
                Capsule::table(AccountTransaction::TABLE)->where('id', (int) $row->id)->update(['status' => 'undone', 'undone_by' => mb_strimwidth($by, 0, 120, '…'),
                    'result' => 'Undone through Sahdev Cloud.', 'touched_at' => $now]);
                AccountTransaction::mark((int) $row->id, 'undone', $by);

                return ['ok' => true, 'status' => 'undone', 'id' => (int) $row->id, 'message' => 'Undone: ' . $row->label . '.', 'steps' => []];
            }
            Capsule::table(AccountTransaction::TABLE)->where('id', (int) $row->id)->update(['status' => 'kept', 'undone_by' => '', 'result' => 'Made again by ' . mb_strimwidth($by, 0, 100, '…') . '.', 'touched_at' => $now]);
            AccountTransaction::mark((int) $row->id, 'redone', $by);

            return ['ok' => true, 'status' => 'kept', 'id' => (int) $row->id, 'redo_of' => (int) $row->id, 'message' => 'Made again: ' . $row->label . '.', 'steps' => []];
        }
        // Undone or made again in Sahdev Cloud already: the history follows what Cloud holds.
        $state = (string) ($json['action_status'] ?? '');
        if ($op === 'undo' && $state === 'undone' || $op === 'redo' && $state === 'done') {
            $status = $op === 'undo' ? 'undone' : 'kept';
            Capsule::table(AccountTransaction::TABLE)->where('id', (int) $row->id)->update(['status' => $status, 'result' => 'Already ' . ($op === 'undo' ? 'undone' : 'made again') . ' in Sahdev Cloud.', 'touched_at' => $now]);
            AccountTransaction::mark((int) $row->id, $op === 'undo' ? 'undone' : 'redone', 'Sahdev Cloud');

            return ['ok' => true, 'status' => $status, 'id' => (int) $row->id, 'message' => 'It was already ' . ($op === 'undo' ? 'undone' : 'made again') . ' in Sahdev Cloud.', 'steps' => []];
        }
        $why = (string) ($json['message'] ?? $json['action']['error'] ?? 'Sahdev Cloud did not ' . $op . ' it (HTTP ' . (int) ($resp['code'] ?? 0) . ').');

        return $no(mb_strimwidth($why, 0, 300, '…'));
    }

    private static function cloud(): Cloud\CloudProvider
    {
        $cloud = Cloud\CloudProvider::current();
        if (!$cloud) {
            throw new \RuntimeException('Sahdev Cloud is not connected.');
        }

        return $cloud;
    }
}
