<?php
/** @package Sahdev */

namespace SahdevCloud\Lib;

use WHMCS\Database\Capsule;

if (!defined("WHMCS")) {
    die("This file cannot be accessed directly");
}

require_once __DIR__ . '/ClientMemory.php';
require_once __DIR__ . '/ConversationMemory.php';
require_once __DIR__ . '/ChatAgentProfile.php';

/**
 * 6.10.21: what the client's page shows around the memory: who it is, products and domains, tickets and chats with one
 * short summary each, and what an item said before. Read only, and only for staff with PERM_CLIENT_MEMORY (the caller
 * checks). Nothing here goes to an AI.
 */
class ClientMemoryDetails
{
    const TICKETS = 150;
    const CHATS = 100;

    public static function of(int $clientId): array
    {
        $client = Capsule::table('tblclients')->where('id', $clientId)->first(['firstname', 'lastname', 'companyname', 'email', 'status']);
        if (!$client) {
            return [];
        }
        $n = ClientMemory::numbers($clientId);
        $p = ClientMemory::profile($clientId);
        $money = function ($v) use ($n) { return ($n['prefix'] ?? '') . number_format((float) $v, 2) . ($n['suffix'] ?? ''); };
        $name = trim($client->firstname . ' ' . $client->lastname);
        $invoices = 'clientsinvoices.php?userid=' . $clientId;

        $days = $n['pay_days'] ?? null;
        $stats = [
            ['label' => 'Paid in total', 'value' => $money($n['paid'] ?? 0), 'url' => 'clientstransactions.php?userid=' . $clientId],
            ['label' => 'Paid in 12 months', 'value' => $money($n['paid_year'] ?? 0), 'url' => $invoices],
            ['label' => 'Pays', 'value' => $days === null ? 'No paid invoices yet' : ($days === 0 ? 'On the due date' : abs($days) . (abs($days) === 1 ? ' day ' : ' days ') . ($days < 0 ? 'early' : 'late')), 'url' => $invoices],
        ];
        if (($n['rating'] ?? null) !== null) {
            $stats[] = ['label' => 'Average rating', 'value' => $n['rating'] . ' of 5', 'url' => ''];
        }

        return [
            'who' => ['name' => $name !== '' ? $name : ((string) $client->companyname ?: 'Client #' . $clientId), 'company' => $name !== '' ? (string) $client->companyname : '',
                'initials' => ClientMemoryPage::initials($name !== '' ? $name : (string) $client->companyname), 'photo' => ChatAgentProfile::gravatar((string) $client->email), 'status' => (string) $client->status,
                'since' => substr((string) ($n['since'] ?? ''), 0, 10), 'url' => 'clientssummary.php?userid=' . $clientId],
            'now' => date('Y-m-d H:i'),
            'score' => (int) ($p->mood_now ?? 0), 'trend' => (string) ($p->mood_trend ?? ''),
            'stats' => $stats,
            'cancelling' => (int) ($n['cancelling'] ?? 0),
            'invoices' => self::invoices($clientId, $money),
            'services' => self::services($clientId, $money),
            'domains' => self::domains($clientId, $money),
            'conversations' => self::conversations($clientId),
            'tickets' => (int) ($n['tickets'] ?? 0),
            'was' => self::was($clientId),
        ];
    }

    /** The word for a mood score that the page's colours use. */
    public static function tone(int $score): string
    {
        return $score < 1 ? 'none' : ($score <= 3 ? 'good' : ($score <= 5 ? 'even' : ($score <= 7 ? 'warn' : 'bad')));
    }

    /** One missing table or column on an old WHMCS must not lose the rest of the page. */
    private static function read(callable $q): array
    {
        try {
            return $q();
        } catch (\Throwable $e) {
            ModuleLogger::warning('client_memory', 'A part of the client page was not read (' . $e->getCode() . ').');

            return [];
        }
    }

    private static function day($value): string
    {
        $d = substr((string) $value, 0, 10);

        return $d === '0000-00-00' ? '' : $d;
    }

    private static function price($amount, $cycle, callable $money): string
    {
        $cycle = (string) $cycle;
        if ((float) $amount <= 0 || $cycle === 'Free Account' || $cycle === 'Free') {
            return 'Free';
        }

        return $money($amount) . ($cycle === 'One Time' || $cycle === 'onetime' ? ' once' : ($cycle !== '' ? ', ' . strtolower($cycle) : ''));
    }

    private static function services(int $clientId, callable $money): array
    {
        return self::read(function () use ($clientId, $money) {
            $out = [];
            $url = 'clientsservices.php?userid=' . $clientId . '&id=';
            foreach (Capsule::table('tblhosting')->leftJoin('tblproducts', 'tblproducts.id', '=', 'tblhosting.packageid')->where('tblhosting.userid', $clientId)->orderBy('tblhosting.id', 'desc')->limit(300)
                ->get(['tblhosting.id', 'tblhosting.domain', 'tblhosting.domainstatus', 'tblhosting.amount', 'tblhosting.billingcycle', 'tblhosting.nextduedate', 'tblhosting.regdate', 'tblproducts.name']) as $h) {
                $out[(int) $h->id] = ['name' => (string) $h->name !== '' ? (string) $h->name : 'Service #' . $h->id, 'domain' => (string) $h->domain, 'status' => (string) $h->domainstatus, 'price' => self::price($h->amount, $h->billingcycle, $money),
                    'due' => self::day($h->nextduedate), 'since' => self::day($h->regdate), 'url' => $url . (int) $h->id, 'addons' => []];
            }
            foreach ($out ? self::read(function () use ($out) {
                return Capsule::table('tblhostingaddons')->leftJoin('tbladdons', 'tbladdons.id', '=', 'tblhostingaddons.addonid')->whereIn('tblhostingaddons.hostingid', array_keys($out))
                    ->get(['tblhostingaddons.hostingid', 'tblhostingaddons.name', 'tblhostingaddons.status', 'tbladdons.name as addon'])->all();
            }) : [] as $a) {
                $out[(int) $a->hostingid]['addons'][] = ['name' => (string) $a->name !== '' ? (string) $a->name : (string) $a->addon, 'status' => (string) $a->status];
            }

            return self::activeFirst(array_values($out));
        });
    }

    private static function domains(int $clientId, callable $money): array
    {
        return self::read(function () use ($clientId, $money) {
            $out = [];
            foreach (Capsule::table('tbldomains')->where('userid', $clientId)->orderBy('id', 'desc')->limit(300)->get(['id', 'domain', 'status', 'expirydate', 'recurringamount', 'donotrenew']) as $d) {
                $out[] = ['name' => (string) $d->domain, 'domain' => (string) $d->domain, 'status' => (string) $d->status, 'expires' => self::day($d->expirydate), 'price' => self::price($d->recurringamount, '', $money),
                    'renews' => empty($d->donotrenew), 'url' => 'clientsdomains.php?userid=' . $clientId . '&id=' . (int) $d->id];
            }

            return self::activeFirst($out);
        });
    }

    private static function activeFirst(array $rows): array
    {
        $rank = ['Active' => 0, 'Suspended' => 1, 'Pending' => 2];
        $order = [];
        foreach ($rows as $i => $r) {
            $order[] = [$rank[$r['status']] ?? 3, $i]; // the sort of PHP 7.4 does not keep equal rows in place
        }
        array_multisort(array_column($order, 0), array_column($order, 1), $rows);

        return $rows;
    }

    private static function invoices(int $clientId, callable $money): array
    {
        return self::read(function () use ($clientId, $money) {
            $out = [];
            foreach (Capsule::table('tblinvoices')->where('userid', $clientId)->where('status', 'Unpaid')->orderBy('duedate')->limit(20)->get(['id', 'total', 'duedate']) as $i) {
                $out[] = ['id' => (int) $i->id, 'total' => $money($i->total), 'due' => self::day($i->duedate), 'late' => self::day($i->duedate) !== '' && self::day($i->duedate) < date('Y-m-d'), 'url' => 'invoices.php?action=edit&id=' . (int) $i->id];
            }

            return $out;
        });
    }

    /** Tickets, live chats and assistant chats, newest first, each with its summary, mood and note. */
    private static function conversations(int $clientId): array
    {
        $out = [];
        foreach (self::read(function () use ($clientId) {
            return Capsule::table('tbltickets')->where('userid', $clientId)->orderBy('lastreply', 'desc')->limit(self::TICKETS)->get(['id', 'tid', 'title', 'status', 'date', 'lastreply'])->all();
        }) as $t) {
            $out['ticket:' . $t->id] = ['type' => 'ticket', 'label' => 'Ticket #' . $t->tid, 'title' => (string) $t->title, 'status' => (string) $t->status, 'started' => substr((string) $t->date, 0, 16),
                'at' => substr((string) $t->lastreply, 0, 16), 'url' => 'supporttickets.php?action=view&id=' . (int) $t->id];
        }
        foreach (self::read(function () use ($clientId) {
            return Capsule::table('tblsahdevcli_chat_sessions')->where('client_id', $clientId)->where('session_type', 'client_livechat')->orderBy('id', 'desc')->limit(self::CHATS)
                ->get(['id', 'title', 'status', 'created_at', 'last_message_at'])->all();
        }) as $c) {
            $out['chat:' . $c->id] = ['type' => 'chat', 'label' => 'Live chat ' . $c->id, 'title' => (string) $c->title, 'status' => $c->status === 'escalated_ticket' ? 'Became a ticket' : ucfirst(str_replace('_', ' ', (string) $c->status)),
                'started' => substr((string) $c->created_at, 0, 16), 'at' => substr((string) ($c->last_message_at ?: $c->created_at), 0, 16), 'url' => ClientMemory::chatUrl((int) $c->id)];
        }
        if (Capsule::schema()->hasTable('tblsahdevcli_client_ai_chats')) {
            foreach (self::read(function () use ($clientId) {
                return Capsule::table('tblsahdevcli_client_ai_chats')->where('client_id', $clientId)->where('status', '<>', 'deleted')->orderBy('id', 'desc')->limit(self::CHATS)->get(['id', 'title', 'created_at', 'updated_at'])->all();
            }) as $c) {
                $out['client_ai:' . $c->id] = ['type' => 'client_ai', 'label' => 'Assistant chat ' . $c->id, 'title' => (string) $c->title, 'status' => '', 'started' => date('Y-m-d H:i', (int) $c->created_at),
                    'at' => date('Y-m-d H:i', (int) $c->updated_at), 'url' => 'addonmodules.php?module=sahdevcloud&action=client_ai&tab=chats&chat=' . (int) $c->id];
            }
        }
        foreach (Capsule::table(ClientMemory::TABLE)->where('client_id', $clientId)->where('kind', 'mood')->where('state', 'active')->orderBy('id')->get() as $m) {
            $key = $m->source_type . ':' . (int) $m->source_id;
            if (isset($out[$key])) {
                $out[$key] = ['score' => (int) $m->score, 'tone' => self::tone((int) $m->score), 'advice' => (string) $m->text, 'gist' => (string) ($m->gist ?? '')] + $out[$key];
            }
        }
        if (ConversationMemory::ready()) {
            foreach (Capsule::table(ConversationMemory::TABLE)->where('client_id', $clientId)->whereNotNull('summary')->get(['source_type', 'source_id', 'summary']) as $r) {
                $key = $r->source_type . ':' . (int) $r->source_id;
                if (isset($out[$key])) {
                    $out[$key]['note'] = trim((string) $r->summary);
                }
            }
        }
        $list = [];
        foreach ($out as $key => $c) {
            $list[] = ['key' => $key] + $c;
        }
        usort($list, function ($a, $b) { return strcmp($b['at'], $a['at']) ?: strcmp($b['key'], $a['key']); });

        return $list;
    }

    /** What an item said before it changed: id of the item now => the older sentences. */
    private static function was(int $clientId): array
    {
        $out = [];
        foreach (Capsule::table(ClientMemory::TABLE)->where('client_id', $clientId)->where('state', 'replaced')->where('replaced_by', '>', 0)->orderBy('id', 'desc')->limit(200)->get(['replaced_by', 'text', 'last_seen_at']) as $r) {
            $out[(int) $r->replaced_by][] = ['text' => (string) $r->text, 'at' => substr((string) $r->last_seen_at, 0, 16)];
        }

        return $out;
    }
}
