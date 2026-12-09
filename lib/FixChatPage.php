<?php
namespace SahdevCloud\Lib;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

/**
 * 6.9.44: the chat on Addons > Sahdev > Site fixes (FixChat). The page's script posts fc_op to the same page;
 * AdminController::account_fixes checks the permission and CSRF first, then answers with json() as JSON.
 */
final class FixChatPage
{
    /** One request of the page's script. */
    public static function json(array $post, int $adminId): array
    {
        $actor = ['admin_id' => $adminId, 'via' => 'fix_chat'];
        $op = (string) ($post['fc_op'] ?? '');
        $uuid = (string) ($post['fc_chat'] ?? '');
        $key = (string) ($post['fc_key'] ?? '');
        switch ($op) {
            case 'get':
                $chat = FixChat::open($adminId, $uuid, !empty($post['fc_new']));
                if (!$chat) {
                    return ['ok' => false, 'message' => 'There is no such chat.'];
                }

                return ['ok' => true, 'chat_uuid' => (string) $chat->uuid, 'ticket' => (string) $chat->ticket_tid,
                    'messages' => FixChat::messages((string) $chat->uuid, (int) ($post['fc_after'] ?? 0)), 'chats' => FixChat::chats()];
            case 'send':
                return FixChat::send($actor, $uuid, (string) ($post['fc_text'] ?? ''), (string) ($post['fc_ticket'] ?? ''));
            case 'apply':
                return FixChat::apply($actor, $uuid, $key);
            case 'offer':
                return FixChat::offer($actor, $uuid, $key, (string) ($post['fc_where'] ?? ''));
            case 'undo':
                return FixChat::undo($actor, $uuid, (int) ($post['fc_op_id'] ?? 0));
        }

        return ['ok' => false, 'message' => 'Unknown request.'];
    }

    /** The chat panel; $url is the page's own address (escaped), $token the CSRF token. */
    public static function render(string $url, string $token): string
    {
        FixChat::ensureSchema();
        $u = htmlspecialchars(html_entity_decode($url, ENT_QUOTES, 'UTF-8'), ENT_QUOTES, 'UTF-8');
        $t = htmlspecialchars($token, ENT_QUOTES, 'UTF-8');

        return '<section class="ic-panel sdv-fc" data-url="' . $u . '" data-token="' . $t . '"><div class="ic-panel-head"><h3><i class="fas fa-comments" aria-hidden="true"></i> Fix chat</h3>'
            . '<span style="margin-left:auto;display:flex;gap:8px;align-items:center;"><label class="ic-hint" for="sdvFcChats" style="margin:0;">Chat</label>'
            . '<select id="sdvFcChats" class="form-control input-sm" style="max-width:260px;"></select><button type="button" class="ic-btn" data-fc="new">New chat</button></span></div>'
            . '<div class="ic-panel-body"><p class="ic-hint" style="margin-top:0;">Type a site or a problem, for example <code>kwikecom.com shows error 500</code> or <code>https://example.com/shop/</code>. '
            . 'Sahdev finds the account that holds the site (the one the public DNS points to, and names old copies), looks inside it, and offers fixes from its safe list. '
            . 'Apply runs a fix now with your name on it. Ask the customer sends it to a ticket or live chat, where the customer approves it with their PIN. Every change keeps an Undo for '
            . AccountTransaction::UNDO_HOURS . ' hours, here, in the client area, the staff app and Sahdev Cloud.</p>'
            . '<div class="sdv-fc-log" role="log" aria-live="polite"></div>'
            . '<form class="sdv-fc-form"><div class="sdv-fc-row"><label class="sr-only" for="sdvFcText">Message</label><textarea id="sdvFcText" class="form-control" rows="2" maxlength="' . FixChat::MAX_TEXT . '" placeholder="Site or problem"></textarea>'
            . '<div class="ic-field" style="margin:0;"><label for="sdvFcTicket">Ticket number (optional)</label><input id="sdvFcTicket" type="text" class="form-control" maxlength="20" /></div>'
            . '<button type="submit" class="ic-btn is-primary">Send</button></div></form></div></section>'
            . self::assets();
    }

    private static function assets(): string
    {
        return <<<'HTML'
<style>
.sdv-fc .sdv-fc-log{max-height:560px;overflow:auto;display:flex;flex-direction:column;gap:10px;padding:4px 2px 12px}
.sdv-fc .sdv-fc-msg{border:1px solid rgba(128,128,128,.35);border-radius:8px;padding:10px 12px;max-width:900px}
.sdv-fc .sdv-fc-msg.is-admin{align-self:flex-end;background:rgba(29,78,216,.08)}
.sdv-fc .sdv-fc-who{font-size:12px;opacity:.8;margin-bottom:4px}
.sdv-fc .sdv-fc-text ul{margin:4px 0 4px 18px;padding:0}
.sdv-fc .sdv-fc-card{border:1px solid rgba(128,128,128,.45);border-radius:8px;padding:10px 12px;margin-top:8px}
.sdv-fc .sdv-fc-card pre{white-space:pre-wrap;max-height:140px;overflow:auto;margin:6px 0}
.sdv-fc .sdv-fc-btns{display:flex;gap:8px;flex-wrap:wrap;margin-top:8px;align-items:center}
.sdv-fc .sdv-fc-row{display:flex;gap:8px;align-items:flex-end;flex-wrap:wrap}
.sdv-fc .sdv-fc-row textarea{flex:1 1 380px}
.sdv-fc .sdv-fc-busy{opacity:.7}
</style>
<script>
(function () {
    var root = document.querySelector('.sdv-fc');
    if (!root) return;
    var url = root.getAttribute('data-url'), token = root.getAttribute('data-token');
    var log = root.querySelector('.sdv-fc-log'), form = root.querySelector('.sdv-fc-form'), text = root.querySelector('#sdvFcText');
    var ticket = root.querySelector('#sdvFcTicket'), pick = root.querySelector('#sdvFcChats');
    var chat = '', last = 0, busy = false;
    function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return {'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c]; }); }
    function md(s) {
        var out = [], list = false;
        esc(s).split('\n').forEach(function (line) {
            var b = line.replace(/\*\*([^*]+)\*\*/g, '<strong>$1</strong>');
            if (/^- /.test(b)) { if (!list) { out.push('<ul>'); list = true; } out.push('<li>' + b.slice(2) + '</li>'); return; }
            if (list) { out.push('</ul>'); list = false; }
            out.push(b === '' ? '<br>' : '<div>' + b + '</div>');
        });
        if (list) out.push('</ul>');
        return out.join('');
    }
    function when(t) { return t ? new Date(t * 1000).toLocaleString() : ''; }
    function card(c) {
        if (c.type === 'fix') {
            var h = '<div class="sdv-fc-card"><strong>' + esc(c.title) + '</strong><div class="ic-hint">' + esc(c.why) + '</div>'
                + (c.lines && c.lines.length ? '<pre>' + esc(c.lines.join('\n')) + '</pre>' : '')
                + '<div class="ic-hint">' + (c.one_way ? '<strong>No undo for this one.</strong>' : 'Undo for ' + esc(c.undo_hours) + ' hours.') + ' Account ' + esc(c.account) + ' on ' + esc(c.server) + '.</div>';
            if (c.state === 'new' && c.ready) {
                h += '<div class="sdv-fc-btns"><button type="button" class="ic-btn is-primary" data-fc="apply" data-key="' + esc(c.key) + '">' + (c.one_way ? 'Do this now' : 'Apply this fix') + '</button>'
                    + (c.customer_may ? '<button type="button" class="ic-btn" data-fc="offer" data-key="' + esc(c.key) + '">Ask the customer</button>' : '') + '</div>';
            } else {
                h += '<div class="ic-hint">' + esc({new: 'Changes are off on this server until it passes "Test this server".', off: 'This change is switched off under "Who may make each change".',
                    applied: 'Applied (see below).', refused: 'Not applied (see below).', offered: 'Offered to the customer.'}[c.state] || c.state) + '</div>';
            }
            return h + '</div>';
        }
        if (c.type === 'change') {
            return '<div class="sdv-fc-card"><strong>' + esc(c.label) + '</strong> <span class="ic-hint">(' + esc(c.domain) + ', account ' + esc(c.account) + ')</span>'
                + '<div class="ic-hint">' + esc(c.status_text) + ' — by ' + esc(c.by) + ' via ' + esc(c.via) + ', ' + esc(when(c.at)) + (c.undone_by ? '. Undone by ' + esc(c.undone_by) : '') + '</div>'
                + (c.result ? '<div class="ic-hint">' + esc(c.result) + '</div>' : '')
                + (c.can_undo ? '<div class="sdv-fc-btns"><button type="button" class="ic-btn" data-fc="undo" data-op="' + esc(c.op_id) + '">Undo</button><span class="ic-hint">until ' + esc(when(c.undo_until)) + '</span></div>' : '')
                + '</div>';
        }
        return '';
    }
    function show(msgs, replace) {
        if (replace) { log.innerHTML = ''; last = 0; }
        (msgs || []).forEach(function (m) {
            var d = document.createElement('div');
            d.className = 'sdv-fc-msg' + (m.role === 'admin' ? ' is-admin' : '');
            d.innerHTML = '<div class="sdv-fc-who">' + esc(m.name) + ' · ' + esc(when(m.at)) + '</div><div class="sdv-fc-text">' + md(m.text) + '</div>' + (m.cards || []).map(card).join('');
            log.appendChild(d);
            last = Math.max(last, m.id);
        });
        log.scrollTop = log.scrollHeight;
    }
    function post(fields, done) {
        if (busy) return;
        busy = true; root.classList.add('sdv-fc-busy');
        var body = new URLSearchParams();
        body.append('token', token);
        Object.keys(fields).forEach(function (k) { body.append(k, fields[k]); });
        fetch(url, {method: 'POST', credentials: 'same-origin', body: body}).then(function (r) { return r.json(); }).then(function (j) {
            busy = false; root.classList.remove('sdv-fc-busy'); done(j);
        }).catch(function () {
            busy = false; root.classList.remove('sdv-fc-busy');
            done({ok: false, message: 'No answer. Your admin session may have ended: reload the page.'});
        });
    }
    function say(m) { if (m) show([{id: last, role: 'system', name: 'Sahdev', text: m, cards: [], at: Math.floor(Date.now() / 1000)}]); }
    function load(uuid, fresh) {
        post({fc_op: 'get', fc_chat: uuid || '', fc_new: fresh ? '1' : ''}, function (j) {
            if (!j.ok) { say(j.message); return; }
            chat = j.chat_uuid; ticket.value = j.ticket || '';
            pick.innerHTML = (j.chats || []).map(function (c) {
                return '<option value="' + esc(c.uuid) + '"' + (c.uuid === chat ? ' selected' : '') + '>' + esc(c.domain || 'New chat') + (c.ticket ? ' · #' + esc(c.ticket) : '') + ' · ' + esc(when(c.at)) + '</option>';
            }).join('');
            show(j.messages, true);
            if (!j.messages.length) say('Type a site or a problem to start.');
        });
    }
    function reload() { post({fc_op: 'get', fc_chat: chat}, function (j) { if (j.ok) show(j.messages, true); }); }
    form.addEventListener('submit', function (e) {
        e.preventDefault();
        var t = text.value.trim();
        if (!t) return;
        say('Looking… this takes up to a minute.');
        post({fc_op: 'send', fc_chat: chat, fc_text: t, fc_ticket: ticket.value.trim()}, function (j) {
            if (!j.ok) { say(j.message); return; }
            text.value = ''; reload();
        });
    });
    root.addEventListener('click', function (e) {
        var b = e.target.closest ? e.target.closest('[data-fc]') : null;
        if (!b) return;
        var what = b.getAttribute('data-fc');
        if (what === 'new') { load('', true); return; }
        if (what === 'apply') {
            if (!confirm('Apply this fix to the customer\'s account now? It is recorded with your name.')) return;
            post({fc_op: 'apply', fc_chat: chat, fc_key: b.getAttribute('data-key')}, function (j) { if (j.ok === false && !(j.messages || []).length) say(j.message); reload(); });
        } else if (what === 'offer') {
            var where = prompt('Ticket number, or the link to the live chat, where the customer approves it with their PIN:', ticket.value.trim());
            if (where === null) return;
            post({fc_op: 'offer', fc_chat: chat, fc_key: b.getAttribute('data-key'), fc_where: where}, function (j) { if (!j.ok && !(j.messages || []).length) say(j.message); reload(); });
        } else if (what === 'undo') {
            if (!confirm('Undo this change? The saved copy is put back.')) return;
            post({fc_op: 'undo', fc_chat: chat, fc_op_id: b.getAttribute('data-op')}, function (j) { if (!j.ok && !(j.messages || []).length) say(j.message); reload(); });
        }
    });
    pick.addEventListener('change', function () { load(pick.value, false); });
    load('', false);
})();
</script>
HTML;
    }
}
