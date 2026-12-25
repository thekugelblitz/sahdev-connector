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

                if (!empty($post['fc_lite'])) {
                    // 6.9.58: only whether a request runs and what it does now (asked every few seconds while one runs).
                    return ['ok' => true] + FixChat::state($chat, true);
                }

                return ['ok' => true, 'chat_uuid' => (string) $chat->uuid, 'ticket' => (string) $chat->ticket_tid,
                    'messages' => FixChat::messages((string) $chat->uuid, (int) ($post['fc_after'] ?? 0)), 'chats' => FixChat::chats()] + FixChat::state($chat);
            case 'send':
                return FixChat::send($actor, $uuid, (string) ($post['fc_text'] ?? ''), (string) ($post['fc_ticket'] ?? ''));
            case 'apply':
                return FixChat::apply($actor, $uuid, $key);
            case 'offer':
                return FixChat::offer($actor, $uuid, $key, (string) ($post['fc_where'] ?? ''), ['chat' => (string) ($post['fc_live'] ?? ''),
                    'new_ticket' => !empty($post['fc_new_ticket']), 'dept' => (int) ($post['fc_dept'] ?? 0), 'no_chat' => !empty($post['fc_no_chat'])]);
            case 'places':
                return FixChat::places($adminId, $uuid);
            case 'undo':
                return FixChat::undo($actor, $uuid, (int) ($post['fc_op_id'] ?? 0));
            // 6.9.58: Redo, skipping a step, and choosing which account holds the site.
            case 'redo':
                return FixChat::redo($actor, $uuid, (int) ($post['fc_op_id'] ?? 0));
            case 'skip':
                return FixChat::skip($actor, $uuid, $key);
            case 'use':
                return FixChat::useAccount($actor, $uuid, (int) ($post['fc_service'] ?? 0));
        }

        return ['ok' => false, 'message' => 'Unknown request.'];
    }

    /** The chat panel; $url is the page's own address (escaped), $token the CSRF token. */
    public static function render(string $url, string $token, int $adminId = 0): string
    {
        FixChat::ensureSchema();
        $u = htmlspecialchars(html_entity_decode($url, ENT_QUOTES, 'UTF-8'), ENT_QUOTES, 'UTF-8');
        $t = htmlspecialchars($token, ENT_QUOTES, 'UTF-8');

        // 6.9.51: laid out like Sahdev's live chat: bubbles, a typing sign with what Sahdev is doing, suggestions, cards.
        $me = FixChat::person($adminId ?: (int) ($_SESSION['adminid'] ?? 0));

        return '<section class="ic-panel sdv-fc" data-url="' . $u . '" data-token="' . $t . '" data-me="' . htmlspecialchars($me['name'], ENT_QUOTES, 'UTF-8')
            . '" data-me-avatar="' . htmlspecialchars($me['avatar'], ENT_QUOTES, 'UTF-8') . '">'
            . '<header class="sdv-fc-head"><span class="sdv-fc-avatar is-bot" aria-hidden="true">S</span>'
            . '<div class="sdv-fc-title"><strong>Sahdev fix chat</strong><span><i class="sdv-fc-dot"></i> Reads the customer\'s cPanel account live</span></div>'
            . '<label class="sr-only" for="sdvFcChats">Earlier chats</label><select id="sdvFcChats" class="sdv-fc-pick"></select>'
            . '<button type="button" class="sdv-fc-ghost" data-fc="new"><i class="fas fa-plus" aria-hidden="true"></i> New chat</button></header>'
            // 6.9.58: every change of this chat with its state now, Undo and Redo while they last.
            . '<details class="sdv-fc-changes" hidden><summary>Changes in this chat <span class="sdv-fc-count"></span></summary><div class="sdv-fc-changes-list"></div></details>'
            . '<div class="sdv-fc-log" role="log" aria-live="polite"></div>'
            . '<div class="sdv-fc-typing" hidden><span class="sdv-fc-avatar is-bot" aria-hidden="true">S</span><div class="sdv-fc-bubble"><span class="sdv-fc-dots"><b></b><b></b><b></b></span> <span class="sdv-fc-doing">Finding the account…</span></div></div>'
            . '<div class="sdv-fc-chips" aria-label="Suggestions"></div>'
            . '<form class="sdv-fc-form"><label class="sr-only" for="sdvFcText">Message</label>'
            . '<textarea id="sdvFcText" rows="1" maxlength="' . FixChat::MAX_TEXT . '" placeholder="Type a site or a problem, or ask a question…"></textarea>'
            . '<label class="sdv-fc-ticket" title="Ticket number, with or without #, or its link: Ask the customer sends fixes there, and changes are noted in it">#<span class="sr-only">Ticket number or link (optional)</span><input id="sdvFcTicket" type="text" maxlength="300" placeholder="Ticket" /></label>'
            . '<button type="submit" class="sdv-fc-send" aria-label="Send"><i class="fas fa-paper-plane" aria-hidden="true"></i></button></form>'
            . '<details class="sdv-fc-how"><summary>How it works</summary><p>Sahdev finds the cPanel account that holds the site (the one the public DNS points to, and names old copies), '
            . 'reads what your question needs, and offers fixes from its safe list as cards. Apply runs a fix now with your name on it. Ask the customer sends it to a ticket or live chat, '
            . 'where the customer approves it with their PIN. Most changes keep an Undo for ' . AccountTransaction::UNDO_HOURS . ' hours, and a Redo after an undo until the same hour, '
            . 'here, in the client area, the staff app and Sahdev Cloud; then they stay as a record. Sahdev keeps the account it found for a site for '
            . (int) (FixChat::ACCOUNT_SECONDS / 3600) . ' hours ("Find the account again" searches anew). Suggestions add to the message box, so you can combine them. '
            . 'Enter sends, Shift+Enter starts a new line.</p></details>'
            // 6.9.56: the page's own windows for Apply, Undo and Ask the customer (no browser prompt boxes).
            . '<dialog class="sdv-fc-modal" aria-labelledby="sdvFcModalTitle"></dialog></section>'
            . self::assets();
    }

    private static function assets(): string
    {
        return <<<'HTML'
<style>
.sdv-fc{--fc-line:var(--sdv-border,rgba(128,128,128,.3));--fc-fg:var(--sdv-text-primary,inherit);--fc-mute:var(--sdv-text-muted,#6b7280);--fc-sheet:var(--sdv-bg-surface,transparent);--fc-nest:var(--sdv-bg-nested,rgba(128,128,128,.08));--fc-acc:var(--sdv-accent,#f97316);--fc-me:var(--sdv-link,#2563eb);display:flex;flex-direction:column;border-radius:18px;overflow:hidden;border:1px solid var(--fc-line);background:var(--fc-sheet);color:var(--fc-fg);max-width:1100px}
.sdv-fc *{box-sizing:border-box}
.sdv-fc .sdv-fc-head{display:flex;align-items:center;gap:12px;padding:14px 18px;border-bottom:1px solid var(--fc-line)}
.sdv-fc .sdv-fc-title{display:flex;flex-direction:column;line-height:1.25;margin-right:auto}
.sdv-fc .sdv-fc-title strong{font-size:15px}
.sdv-fc .sdv-fc-title span{font-size:12px;color:var(--fc-mute)}
.sdv-fc .sdv-fc-dot{display:inline-block;width:8px;height:8px;border-radius:50%;background:#22c55e;margin-right:4px;box-shadow:0 0 0 3px rgba(34,197,94,.18)}
.sdv-fc .sdv-fc-pick{max-width:260px;height:34px;border-radius:10px;border:1px solid var(--fc-line);background:var(--fc-nest);color:var(--fc-fg);padding:0 8px;font-size:13px}
.sdv-fc .sdv-fc-ghost{height:34px;border-radius:10px;border:1px solid var(--fc-line);background:transparent;color:var(--fc-fg);padding:0 12px;font-size:13px;cursor:pointer}
.sdv-fc .sdv-fc-ghost:hover{background:var(--fc-nest)}
.sdv-fc .sdv-fc-log{height:min(62vh,640px);overflow:auto;display:flex;flex-direction:column;gap:14px;padding:18px;scroll-behavior:smooth}
.sdv-fc .sdv-fc-row{display:flex;gap:10px;align-items:flex-end;max-width:88%;animation:sdvFcIn .18s ease-out}
.sdv-fc .sdv-fc-row.is-me{align-self:flex-end;flex-direction:row-reverse}
.sdv-fc .sdv-fc-row.is-note{align-self:center;max-width:100%}
.sdv-fc .sdv-fc-avatar{flex:0 0 32px;width:32px;height:32px;border-radius:50%;display:inline-flex;align-items:center;justify-content:center;font-weight:700;font-size:13px;background:var(--fc-nest);color:var(--fc-fg)}
.sdv-fc .sdv-fc-avatar{position:relative;overflow:hidden}
.sdv-fc .sdv-fc-avatar img{position:absolute;inset:0;width:100%;height:100%;object-fit:cover;border-radius:50%}
.sdv-fc .sdv-fc-avatar.is-bot{background:var(--fc-acc);color:#fff}
.sdv-fc .sdv-fc-bubble{min-width:0;padding:10px 14px;border-radius:16px 16px 16px 4px;background:var(--fc-nest);border:1px solid var(--fc-line);font-size:14px;line-height:1.5;overflow-wrap:anywhere}
.sdv-fc .is-me .sdv-fc-bubble{border-radius:16px 16px 4px 16px;background:var(--fc-me);border-color:transparent;color:#fff}
.sdv-fc .is-me .sdv-fc-bubble code{background:rgba(255,255,255,.18);color:#fff}
.sdv-fc .is-note .sdv-fc-bubble{background:transparent;border-style:dashed;font-size:13px;color:var(--fc-mute);border-radius:12px}
.sdv-fc .sdv-fc-meta{font-size:11px;color:var(--fc-mute);margin-top:4px}
.sdv-fc .is-me .sdv-fc-meta{text-align:right}
.sdv-fc .sdv-fc-text p{margin:0 0 8px}
.sdv-fc .sdv-fc-text p:last-child{margin-bottom:0}
.sdv-fc .sdv-fc-text h4{font-size:14px;margin:10px 0 4px}
.sdv-fc .sdv-fc-text ul,.sdv-fc .sdv-fc-text ol{margin:4px 0 8px 20px;padding:0}
.sdv-fc .sdv-fc-text li{margin:2px 0}
.sdv-fc .sdv-fc-text code{font-family:"Geist Mono",ui-monospace,Menlo,Consolas,monospace;font-size:12.5px;background:var(--fc-sheet);border:1px solid var(--fc-line);border-radius:6px;padding:1px 5px}
.sdv-fc .sdv-fc-text pre,.sdv-fc .sdv-fc-card pre{font-family:"Geist Mono",ui-monospace,Menlo,Consolas,monospace;font-size:12px;white-space:pre-wrap;background:var(--fc-sheet);border:1px solid var(--fc-line);border-radius:10px;padding:10px;margin:6px 0;max-height:220px;overflow:auto}
.sdv-fc .sdv-fc-read{display:flex;flex-wrap:wrap;gap:6px;margin-top:8px;font-size:11px;color:var(--fc-mute);align-items:center}
.sdv-fc .sdv-fc-read span{border:1px solid var(--fc-line);border-radius:999px;padding:1px 8px;background:var(--fc-sheet)}
.sdv-fc .sdv-fc-card{margin-top:10px;border:1px solid var(--fc-line);border-left:4px solid var(--fc-acc);border-radius:12px;padding:12px 14px;background:var(--fc-sheet);color:var(--fc-fg)}
.sdv-fc .sdv-fc-card.is-change{border-left-color:#22c55e}
.sdv-fc .sdv-fc-card.is-change.is-gone{border-left-color:var(--fc-mute)}
.sdv-fc .sdv-fc-card-head{display:flex;gap:8px;align-items:flex-start;justify-content:space-between}
.sdv-fc .sdv-fc-card-head strong{font-size:14px}
.sdv-fc .sdv-fc-badge{flex:0 0 auto;font-size:11px;border-radius:999px;padding:2px 8px;border:1px solid var(--fc-line);color:var(--fc-mute);white-space:nowrap}
.sdv-fc .sdv-fc-badge.is-warn{border-color:rgba(234,88,12,.5);color:#ea580c}
.sdv-fc .sdv-fc-badge.is-ok{border-color:rgba(34,197,94,.5);color:#16a34a}
.sdv-fc .sdv-fc-why{font-size:13px;color:var(--fc-mute);margin-top:6px}
.sdv-fc .sdv-fc-btns{display:flex;gap:8px;flex-wrap:wrap;margin-top:10px;align-items:center}
.sdv-fc .sdv-fc-btn{height:32px;border-radius:10px;border:1px solid var(--fc-line);background:transparent;color:var(--fc-fg);padding:0 12px;font-size:13px;cursor:pointer}
.sdv-fc .sdv-fc-btn.is-primary{background:var(--fc-acc);border-color:var(--fc-acc);color:#fff;font-weight:600}
.sdv-fc .sdv-fc-btn:hover{filter:brightness(1.06)}
.sdv-fc .sdv-fc-state{font-size:12px;color:var(--fc-mute);margin-top:8px}
.sdv-fc .sdv-fc-typing{display:flex;gap:10px;align-items:flex-end;padding:0 18px 12px}
.sdv-fc .sdv-fc-typing[hidden]{display:none}
.sdv-fc .sdv-fc-typing .sdv-fc-bubble{font-size:13px;color:var(--fc-mute)}
.sdv-fc .sdv-fc-dots b{display:inline-block;width:6px;height:6px;margin-right:3px;border-radius:50%;background:var(--fc-acc);animation:sdvFcDot 1.2s infinite ease-in-out}
.sdv-fc .sdv-fc-dots b:nth-child(2){animation-delay:.15s}
.sdv-fc .sdv-fc-dots b:nth-child(3){animation-delay:.3s}
.sdv-fc .sdv-fc-chips{display:flex;gap:8px;flex-wrap:wrap;padding:0 18px 10px}
.sdv-fc .sdv-fc-chip{border:1px solid var(--fc-line);background:var(--fc-sheet);color:var(--fc-fg);border-radius:999px;padding:5px 12px;font-size:12.5px;cursor:pointer}
.sdv-fc .sdv-fc-chip:hover{border-color:var(--fc-acc);color:var(--fc-acc)}
.sdv-fc .sdv-fc-form{display:flex;gap:8px;align-items:flex-end;margin:0 18px 12px;padding:8px;border:1px solid var(--fc-line);border-radius:16px;background:var(--fc-nest)}
.sdv-fc .sdv-fc-form:focus-within{border-color:var(--fc-acc)}
.sdv-fc .sdv-fc-form textarea{flex:1;border:0;background:transparent;color:var(--fc-fg);resize:none;outline:none;font:inherit;font-size:14px;line-height:1.45;padding:6px 8px;max-height:160px;min-height:34px}
.sdv-fc .sdv-fc-ticket{display:flex;align-items:center;gap:2px;margin:0;height:34px;padding:0 8px;border-radius:10px;border:1px solid var(--fc-line);color:var(--fc-mute);font-weight:400;font-size:13px}
.sdv-fc .sdv-fc-ticket input{width:82px;border:0;background:transparent;color:var(--fc-fg);outline:none;font-size:13px}
.sdv-fc .sdv-fc-send{flex:0 0 38px;height:38px;border-radius:12px;border:0;background:var(--fc-acc);color:#fff;cursor:pointer}
.sdv-fc .sdv-fc-send[disabled]{opacity:.5;cursor:default}
.sdv-fc .sdv-fc-how{margin:0 18px 14px;font-size:12px;color:var(--fc-mute)}
.sdv-fc .sdv-fc-how summary{cursor:pointer}
.sdv-fc .sdv-fc-how p{margin:6px 0 0}
.sdv-fc .sdv-fc-welcome{align-self:center;text-align:center;max-width:560px;margin:auto;color:var(--fc-mute);font-size:14px}
.sdv-fc .sdv-fc-welcome strong{display:block;color:var(--fc-fg);font-size:16px;margin:10px 0 4px}
.sdv-fc .sdv-fc-modal{border:1px solid var(--fc-line);border-radius:16px;padding:0;width:min(580px,calc(100vw - 32px));max-height:calc(100vh - 48px);background:var(--sdv-bg-surface,#fff);color:var(--sdv-text-primary,#111827);box-shadow:0 24px 64px rgba(0,0,0,.28)}
.sdv-fc .sdv-fc-modal::backdrop{background:rgba(15,23,42,.45)}
.sdv-fc .sdv-fc-modal-box{display:flex;flex-direction:column;max-height:calc(100vh - 50px);margin:0}
.sdv-fc .sdv-fc-modal h3{margin:0;padding:16px 20px;border-bottom:1px solid var(--fc-line);font-size:16px;font-weight:600;line-height:1.3}
.sdv-fc .sdv-fc-modal h3 small{display:block;font-size:12.5px;font-weight:400;color:var(--fc-mute);margin-top:4px}
.sdv-fc .sdv-fc-modal-body{padding:14px 20px;overflow:auto;font-size:13.5px;line-height:1.5}
.sdv-fc .sdv-fc-modal-body p{margin:0 0 8px}
.sdv-fc .sdv-fc-modal fieldset{border:0;margin:0 0 14px;padding:0;min-width:0}
.sdv-fc .sdv-fc-modal legend{font-size:12px;text-transform:uppercase;letter-spacing:.04em;color:var(--fc-mute);margin:0 0 6px;font-weight:600;border:0;padding:0;width:auto}
.sdv-fc .sdv-fc-opt{display:flex;gap:10px;align-items:flex-start;padding:8px 10px;border:1px solid var(--fc-line);border-radius:10px;margin:0 0 6px;font-weight:400;cursor:pointer;max-width:none}
.sdv-fc .sdv-fc-opt:has(input:checked){border-color:var(--fc-acc);background:var(--fc-nest)}
.sdv-fc .sdv-fc-opt input[type=radio]{margin:3px 0 0;accent-color:var(--fc-acc)}
.sdv-fc .sdv-fc-opt>span{display:flex;flex-direction:column;gap:2px;min-width:0;flex:1}
.sdv-fc .sdv-fc-opt small{color:var(--fc-mute);font-size:12px}
.sdv-fc .sdv-fc-opt input[type=text],.sdv-fc .sdv-fc-opt select{height:32px;border:1px solid var(--fc-line);border-radius:8px;background:var(--sdv-bg-surface,#fff);color:inherit;padding:0 8px;font-size:13px;width:100%;margin-top:4px}
.sdv-fc .sdv-fc-modal-note{color:#dc2626;font-size:13px;margin:0}
.sdv-fc .sdv-fc-modal-note:empty{display:none}
.sdv-fc .sdv-fc-modal-foot{display:flex;justify-content:flex-end;align-items:center;gap:8px;padding:12px 20px;border-top:1px solid var(--fc-line)}
.sdv-fc .sdv-fc-modal-foot .sdv-fc-modal-note{margin-right:auto}
.sdv-fc .sdv-fc-changes{margin:0 18px;border:1px solid var(--fc-line);border-radius:12px;background:var(--fc-nest);font-size:13px}
.sdv-fc .sdv-fc-changes[hidden]{display:none}
.sdv-fc .sdv-fc-changes summary{cursor:pointer;padding:8px 12px;font-weight:600}
.sdv-fc .sdv-fc-changes-list{max-height:260px;overflow:auto;padding:0 10px 10px}
.sdv-fc .sdv-fc-changes-list .sdv-fc-card{margin-top:8px}
.sdv-fc .sdv-fc-facts{display:grid;grid-template-columns:max-content 1fr;gap:4px 12px;margin:8px 0;font-size:13px}
.sdv-fc .sdv-fc-facts dt{color:var(--fc-mute);font-weight:400}
.sdv-fc .sdv-fc-facts dd{margin:0;word-break:break-word}
.sdv-fc .sdv-fc-copy{display:flex;gap:8px;align-items:center;flex-wrap:wrap;padding:8px 10px;border:1px solid var(--fc-line);border-radius:10px;margin-top:6px;font-size:13px}
.sdv-fc .sdv-fc-copy>div{flex:1;min-width:180px}
.sdv-fc .sdv-fc-copy small{display:block;color:var(--fc-mute);font-size:12px}
.sdv-fc .sdv-fc-copy.is-used{border-color:var(--fc-acc)}
.sdv-fc .sdv-fc-chip[aria-pressed=true]{border-color:var(--fc-acc);background:var(--fc-acc);color:#fff}
.sdv-fc .sdv-fc-chip[disabled],.sdv-fc .sdv-fc-btn[disabled]{opacity:.5;cursor:default}
.sdv-fc .sdv-fc-form textarea[disabled]{opacity:.6;cursor:not-allowed}
@keyframes sdvFcDot{0%,80%,100%{transform:scale(.6);opacity:.4}40%{transform:scale(1);opacity:1}}
@keyframes sdvFcIn{from{opacity:0;transform:translateY(4px)}to{opacity:1;transform:none}}
@media (prefers-reduced-motion:reduce){.sdv-fc .sdv-fc-row{animation:none}.sdv-fc .sdv-fc-dots b{animation:none}.sdv-fc .sdv-fc-log{scroll-behavior:auto}}
@media (max-width:640px){.sdv-fc .sdv-fc-row{max-width:100%}.sdv-fc .sdv-fc-pick{max-width:140px}.sdv-fc .sdv-fc-title span{display:none}}
</style>
<script>
(function () {
    var root = document.querySelector('.sdv-fc');
    if (!root) return;
    var url = root.getAttribute('data-url'), token = root.getAttribute('data-token');
    var log = root.querySelector('.sdv-fc-log'), form = root.querySelector('.sdv-fc-form'), text = root.querySelector('#sdvFcText');
    var ticket = root.querySelector('#sdvFcTicket'), pick = root.querySelector('#sdvFcChats'), chips = root.querySelector('.sdv-fc-chips');
    var typing = root.querySelector('.sdv-fc-typing'), doing = root.querySelector('.sdv-fc-doing'), send = root.querySelector('.sdv-fc-send');
    var chat = '', last = 0, busy = false, site = '', timer = null, meName = root.getAttribute('data-me') || 'Admin', meAvatar = root.getAttribute('data-me-avatar') || '';
    // 6.9.58: waiting = a request of this chat runs on the server (this page's, or one the browser stopped waiting for).
    var waiting = false, prog = null, latest = [], side = root.querySelector('.sdv-fc-changes'), sideList = root.querySelector('.sdv-fc-changes-list'), sideCount = root.querySelector('.sdv-fc-count');
    var STEPS = ['Finding the account that holds the site…', 'Reading the server…', 'Checking the error logs and settings…', 'Looking at the databases…', 'Working out the cause…', 'Writing the answer…'];
    function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return {'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c]; }); }
    function inline(s) {
        return s.replace(/`([^`]+)`/g, '<code>$1</code>').replace(/\*\*([^*]+)\*\*/g, '<strong>$1</strong>').replace(/(^|[\s(])\*([^*\s][^*]*)\*(?=[\s).,:;]|$)/g, '$1<em>$2</em>');
    }
    // Markdown the model and the looks write: paragraphs, headings, bullet and numbered lists, code blocks. Escaped first.
    function md(s) {
        var out = [], list = '', para = [], code = null;
        function flush() { if (para.length) { out.push('<p>' + para.join('<br>') + '</p>'); para = []; } }
        function close() { if (list) { out.push('</' + list + '>'); list = ''; } }
        esc(s).split('\n').forEach(function (raw) {
            if (/^\s*```/.test(raw)) { if (code === null) { flush(); close(); code = []; } else { out.push('<pre>' + code.join('\n') + '</pre>'); code = null; } return; }
            if (code !== null) { code.push(raw); return; }
            var line = raw.replace(/\s+$/, ''), m;
            if ((m = line.match(/^\s*[-*•]\s+(.*)$/))) { flush(); if (list !== 'ul') { close(); out.push('<ul>'); list = 'ul'; } out.push('<li>' + inline(m[1]) + '</li>'); return; }
            if ((m = line.match(/^\s*\d+[.)]\s+(.*)$/))) { flush(); if (list !== 'ol') { close(); out.push('<ol>'); list = 'ol'; } out.push('<li>' + inline(m[1]) + '</li>'); return; }
            if (/^\s{2,}\S/.test(line) && list) { out.push('<li style="list-style:none">' + inline(line.trim()) + '</li>'); return; }
            close();
            if ((m = line.match(/^#{1,4}\s+(.*)$/))) { flush(); out.push('<h4>' + inline(m[1]) + '</h4>'); return; }
            if (line === '') { flush(); return; }
            if (/^&lt;\/?[A-Za-z][^ ]*/.test(line.trim()) || /^(php_|Rewrite|Options|Order|Deny|Allow|Require)/.test(line.trim())) { flush(); out.push('<pre>' + line + '</pre>'); return; }
            para.push(inline(line));
        });
        if (code !== null) out.push('<pre>' + code.join('\n') + '</pre>');
        flush(); close();
        return out.join('').replace(/<\/pre><pre>/g, '\n');
    }
    function ago(t) {
        if (!t) return '';
        var s = Math.max(0, Math.floor(Date.now() / 1000) - t);
        if (s < 45) return 'just now';
        if (s < 3600) return Math.round(s / 60) + ' min ago';
        if (s < 86400) return Math.round(s / 3600) + ' h ago';
        return new Date(t * 1000).toLocaleString();
    }
    function full(t) { return t ? new Date(t * 1000).toLocaleString() : ''; }
    function who(m) { return m.who || String(m.name || '').replace(/^admin\s+/i, '').replace(/\s*\(#\d+\)$/, '').trim() || 'Admin'; }
    function initials(n) { var p = String(n || '').replace(/^admin\s+/i, '').replace(/\(#\d+\)/, '').trim().split(/\s+/); return ((p[0] || '?')[0] + ((p[1] || '')[0] || '')).toUpperCase(); }
    function card(c) {
        if (c.type === 'fix') {
            var badge = c.one_way ? '<span class="sdv-fc-badge is-warn">No undo</span>' : '<span class="sdv-fc-badge is-ok">Undo for ' + esc(c.undo_hours) + ' h</span>';
            var h = '<div class="sdv-fc-card"><div class="sdv-fc-card-head"><strong><i class="fas fa-wrench" aria-hidden="true"></i> ' + esc(c.title) + '</strong>'
                + (c.step ? '<span class="sdv-fc-badge">Step ' + esc(c.step) + ' of ' + esc(c.steps) + '</span>' : '') + badge + '</div>'
                + '<div class="sdv-fc-why">' + esc(c.why) + '</div>'
                + (c.lines && c.lines.length ? '<pre>' + esc(c.lines.join('\n')) + '</pre>' : '')
                + '<div class="sdv-fc-state">Account ' + esc(c.account) + ' on ' + esc(c.server) + '</div>';
            if (c.state === 'new' && c.ready) {
                h += '<div class="sdv-fc-btns"><button type="button" class="sdv-fc-btn is-primary" data-fc="apply" data-key="' + esc(c.key) + '"' + (c.one_way ? ' data-oneway="1"' : '') + '>' + (c.one_way ? 'Do this now' : 'Apply this fix') + '</button>'
                    + (c.customer_may ? '<button type="button" class="sdv-fc-btn" data-fc="offer" data-key="' + esc(c.key) + '">Ask the customer</button>' : '')
                    + (c.step ? '<button type="button" class="sdv-fc-btn" data-fc="skip" data-key="' + esc(c.key) + '">Skip this step</button>' : '') + '</div>';
            } else {
                h += '<div class="sdv-fc-state">' + esc({new: 'Changes are off on this server until it passes "Test this server".', off: 'This change is switched off under "Who may make each change".',
                    applied: '✓ Applied', refused: 'Not applied', offered: 'Offered to the customer', skipped: 'Skipped', superseded: 'Shown again further down'}[c.state] || c.state) + '</div>'
                    + (c.state === 'refused' && c.step ? '<div class="sdv-fc-btns"><button type="button" class="sdv-fc-btn" data-fc="skip" data-key="' + esc(c.key) + '">Skip this step</button></div>' : '');
            }
            return h + '</div>';
        }
        if (c.type === 'change') {
            // 6.9.58: Undo while the change is kept, Redo after an undo, both until the same hour; then a record only.
            var act = c.can_undo ? '<button type="button" class="sdv-fc-btn" data-fc="undo" data-op="' + esc(c.op_id) + '"><i class="fas fa-undo" aria-hidden="true"></i> Undo</button>'
                : (c.can_redo ? '<button type="button" class="sdv-fc-btn" data-fc="redo" data-op="' + esc(c.op_id) + '"><i class="fas fa-redo" aria-hidden="true"></i> Redo</button>' : '');
            return '<div class="sdv-fc-card is-change' + (act ? '' : ' is-gone') + '"><div class="sdv-fc-card-head"><strong><i class="fas fa-check-circle" aria-hidden="true"></i> ' + esc(c.label) + '</strong>'
                + '<span class="sdv-fc-badge">' + esc(c.status_text) + '</span></div>'
                + '<div class="sdv-fc-why">#' + esc(c.op_id) + ' · ' + esc(c.domain) + ', account ' + esc(c.account) + ' · by ' + esc(c.by) + ' via ' + esc(c.via) + ' · ' + esc(full(c.at)) + (c.undone_by ? ' · undone by ' + esc(c.undone_by) : '') + '</div>'
                + (c.result ? '<div class="sdv-fc-why">' + esc(c.result) + '</div>' : '')
                + (c.redone_as ? '<div class="sdv-fc-why">Made again as change #' + esc(c.redone_as) + '.</div>' : '')
                + (act ? '<div class="sdv-fc-btns">' + act + '<span class="sdv-fc-state" style="margin:0">until ' + esc(full(c.undo_until)) + '</span></div>'
                    : (c.record_only ? '<div class="sdv-fc-state">Record only: the undo hours are over.</div>' : ''))
                + '</div>';
        }
        if (c.type === 'site') {
            // 6.9.58: where the site is hosted, and every account that holds a copy of it.
            return '<div class="sdv-fc-card is-site"><div class="sdv-fc-card-head"><strong><i class="fas fa-globe" aria-hidden="true"></i> Where ' + esc(c.domain) + ' is hosted</strong>'
                + (c.cached ? '<span class="sdv-fc-badge" title="Found earlier in this chat. Find the account again searches anew.">Saved account</span>' : '')
                + (c.chosen ? '<span class="sdv-fc-badge is-warn">Chosen by staff</span>' : '') + '</div>'
                + '<dl class="sdv-fc-facts"><dt>DNS A record</dt><dd>' + esc((c.a || []).join(', ') || 'no answer') + '</dd>'
                + '<dt>Name servers</dt><dd>' + esc((c.ns || []).join(', ') || 'not found') + '</dd></dl>'
                + (c.copies || []).map(function (x) {
                    return '<div class="sdv-fc-copy' + (x.used ? ' is-used' : '') + '"><div><strong>' + esc(x.account) + '</strong> on ' + esc(x.server) + (x.ip && x.ip !== x.server ? ' (' + esc(x.ip) + ')' : '')
                        + '<small>' + (x.reseller ? 'Sub-account of reseller ' + esc(x.reseller) + ' · billed to ' : '') + (x.client ? esc(x.client) + ' · ' : '') + (x.client_id ? 'client #' + esc(x.client_id) + ' · ' : '') + 'service #' + esc(x.service_id) + (x.reseller ? ' (the reseller\'s)' : '') + '</small></div>'
                        + '<span class="sdv-fc-badge ' + (x.on_dns ? 'is-ok">DNS points here' : 'is-warn">DNS does not point here') + '</span>'
                        + (x.used ? '<span class="sdv-fc-badge">In use</span>' : '<button type="button" class="sdv-fc-btn" data-fc="use" data-sid="' + esc(x.service_id) + '" data-name="' + esc(x.account) + '">Use this account</button>')
                        + '</div>';
                }).join('')
                + (c.chosen ? '<div class="sdv-fc-btns"><button type="button" class="sdv-fc-btn" data-fc="use" data-sid="0" data-name="">Back to the account the DNS points to</button></div>' : '')
                + '</div>';
        }
        return '';
    }
    function body(m) {
        var t = String(m.text || ''), read = '';
        var r = t.match(/\n*Read on the server: ([^\n]+)\.\s*$/);
        if (r) { t = t.slice(0, r.index); read = '<div class="sdv-fc-read"><i class="fas fa-server" aria-hidden="true"></i> Read on the server:' + r[1].split(/,\s*/).map(function (x) { return ' <span>' + esc(x) + '</span>'; }).join('') + '</div>'; }
        return '<div class="sdv-fc-text">' + md(t) + '</div>' + read;
    }
    function row(m) {
        var me = m.role === 'admin', note = m.role === 'system';
        var d = document.createElement('div');
        d.className = 'sdv-fc-row' + (me ? ' is-me' : '') + (note ? ' is-note' : '');
        d.innerHTML = (note ? '' : '<span class="sdv-fc-avatar' + (me ? '' : ' is-bot') + '" title="' + esc(m.name) + '" aria-hidden="true">' + (me ? esc(initials(who(m))) + (m.avatar ? '<img src="' + esc(m.avatar) + '" alt="" loading="lazy" onerror="this.remove()">' : '') : 'S') + '</span>')
            + '<div style="min-width:0"><div class="sdv-fc-bubble">' + body(m) + (m.cards || []).map(card).join('') + allSteps(m) + '</div>'
            + (note ? '' : '<div class="sdv-fc-meta" title="' + esc(full(m.at)) + '">' + esc(me ? who(m) : 'Sahdev') + ' · ' + esc(ago(m.at))
                // 6.9.60: how the answer was made, so staff see when no AI was used.
                + (me ? '' : esc({rules: " · Sahdev's checks (no AI)", ai: ' · Sahdev AI', standard: ' · standard look (no AI)'}[m.how] || '')) + '</div>') + '</div>';
        return d;
    }
    function welcome() {
        log.innerHTML = '<div class="sdv-fc-welcome"><span class="sdv-fc-avatar is-bot" style="width:44px;height:44px;font-size:18px">S</span><strong>What should Sahdev look at?</strong>'
            + 'Type a site and what is wrong. Sahdev reads the account, finds the cause and offers fixes you can apply or send to the customer.</div>';
    }
    function show(msgs, replace) {
        if (replace) { log.innerHTML = ''; last = 0; latest = []; }
        (msgs || []).forEach(function (m) {
            if (m.id && m.id <= last) return;
            (m.cards || []).forEach(function (c) { if (c.type === 'chips') latest = c.items || []; });
            log.appendChild(row(m));
            if (m.id) last = Math.max(last, m.id);
        });
        if (!log.children.length) welcome();
        log.scrollTop = log.scrollHeight;
        suggest();
    }
    // 6.9.58: each answer brings its own suggestions; a click adds one to the message box (or takes it out), so several combine.
    function allSteps(m) {
        var s = (m.cards || []).filter(function (c) { return c.type === 'fix' && c.step && c.state === 'new' && c.ready; });
        return s.length > 1 ? '<div class="sdv-fc-btns"><button type="button" class="sdv-fc-btn is-primary" data-fc="all" data-keys="' + esc(s.map(function (c) { return c.key; }).join(','))
            + '" data-titles="' + esc(s.map(function (c) { return c.title; }).join('\n')) + '">Fix all ' + s.length + ' in order</button></div>' : '';
    }
    function lines() { return text.value.split('\n').map(function (x) { return x.trim(); }).filter(Boolean); }
    function pressed() {
        var have = lines();
        Array.prototype.forEach.call(chips.querySelectorAll('.sdv-fc-chip'), function (b) { b.setAttribute('aria-pressed', have.indexOf(b.getAttribute('data-say')) >= 0 ? 'true' : 'false'); });
    }
    function suggest() {
        var s = latest.length ? latest.map(function (x) { return [x, x]; })
            : site ? [['Check again', 'Look at ' + site + ' again'], ['Show the error log', 'Show me the newest error log lines of ' + site],
            ['Databases', 'Which databases and users does the account have, and which one does the site use?'], ['What next?', 'What should I do next?']]
            : [['Site shows error 500', 'example.com shows error 500'], ['Database connection error', 'example.com says "Error establishing a database connection"'],
               ['Site is slow', 'example.com is very slow'], ['403 Forbidden', 'example.com shows 403 Forbidden']];
        chips.innerHTML = s.map(function (x) { return '<button type="button" class="sdv-fc-chip" data-fc="chip" aria-pressed="false" data-say="' + esc(x[1]) + '">' + esc(x[0]) + '</button>'; }).join('');
        Array.prototype.forEach.call(chips.querySelectorAll('.sdv-fc-chip'), function (b) { b.disabled = waiting; });
        pressed();
    }
    function think(on) {
        clearInterval(timer);
        typing.hidden = !on; send.disabled = on;
        // 6.9.58: one request at a time: the box and the suggestions wait while Sahdev works.
        text.disabled = on;
        text.placeholder = on ? 'Sahdev is working. You can type when it has answered.' : 'Type a site or a problem, or ask a question…';
        Array.prototype.forEach.call(chips.querySelectorAll('.sdv-fc-chip'), function (b) { b.disabled = on; });
        if (!on) { text.focus(); return; }
        var i = 0;
        doing.textContent = STEPS[0];
        timer = setInterval(function () { i = Math.min(i + 1, STEPS.length - 1); doing.textContent = STEPS[i]; }, 6000);
        log.scrollTop = log.scrollHeight;
    }
    function req(fields, done) {
        var b = new URLSearchParams();
        b.append('token', token);
        Object.keys(fields).forEach(function (k) { b.append(k, fields[k]); });
        fetch(url, {method: 'POST', credentials: 'same-origin', body: b}).then(function (r) { return r.json(); }).then(function (j) { done(j && typeof j === 'object' ? j : null); }).catch(function () { done(null); });
    }
    function post(fields, done) {
        if (busy) return;
        busy = true;
        var mark = last, long = fields.fc_op !== 'get' && fields.fc_op !== 'places';
        // What the server is doing now, every 3 seconds (the session is free, so this answers at once).
        if (long) {
            clearInterval(prog);
            prog = setInterval(function () {
                req({fc_op: 'get', fc_chat: chat, fc_lite: '1'}, function (j) { if (j && j.ok && j.busy_what) { clearInterval(timer); doing.textContent = j.busy_what; } });
            }, 3000);
        }
        req(fields, function (j) {
            busy = false;
            clearInterval(prog);
            if (j) { done(j); if (j.busy) wait(mark, false); return; }
            // The browser or a proxy stopped waiting; the server goes on. Wait for its answer instead of giving up.
            if (long && chat) { wait(mark, true); return; }
            done({ok: false, message: 'WHMCS did not answer. Your admin session may have ended: reload the page.'});
        });
    }
    function wait(mark, lost) {
        if (waiting) return;
        waiting = true;
        think(true); clearInterval(timer);
        doing.textContent = 'Sahdev is still working on this chat. Its answer shows here when it is ready.';
        var fails = 0, t0 = Date.now();
        function end(note) {
            waiting = false; think(false);
            load(chat, false, function () { if (note && last <= mark) say(note); });
        }
        (function tick() {
            req({fc_op: 'get', fc_chat: chat, fc_lite: '1'}, function (j) {
                if (!j || !j.ok) {
                    if (++fails >= 4) { waiting = false; think(false); say('WHMCS stopped answering. Your admin session may have ended: reload the page.'); return; }
                } else {
                    fails = 0;
                    if (j.busy_what) doing.textContent = j.busy_what;
                    if (!j.busy) { end(lost ? 'Sahdev did not get that request. Send it again.' : ''); return; }
                }
                if (Date.now() - t0 > 420000) { end('Sahdev took more than 7 minutes. Reload the page to see where it stopped.'); return; }
                setTimeout(tick, 3000);
            });
        })();
    }
    function state(j) {
        if (!j || !j.ok || !j.changes) return;
        side.hidden = !j.changes.length;
        sideCount.textContent = j.changes.length ? '(' + j.changes.length + ')' : '';
        sideList.innerHTML = j.changes.map(card).join('');
        if (j.busy && !waiting && !busy) wait(last, false);
    }
    // 6.9.56: the page's own window (a <dialog>): Escape and Cancel close it, focus stays inside while it is open.
    var modal = root.querySelector('.sdv-fc-modal');
    function shut() {
        if (modal.open && typeof modal.close === 'function') modal.close();
        modal.removeAttribute('open'); modal.innerHTML = '';
    }
    function popup(head, body, foot, ready) {
        modal.innerHTML = '<form class="sdv-fc-modal-box" novalidate><h3 id="sdvFcModalTitle">' + head + '</h3><div class="sdv-fc-modal-body">' + body + '</div>'
            + '<div class="sdv-fc-modal-foot"><p class="sdv-fc-modal-note" role="alert"></p><button type="button" class="sdv-fc-btn" data-close="1">Cancel</button>' + foot + '</div></form>';
        if (typeof modal.showModal === 'function') { if (!modal.open) modal.showModal(); } else { modal.setAttribute('open', ''); }
        var f = modal.querySelector('form');
        ready(f, f.querySelector('.sdv-fc-modal-note'));
        var first = f.querySelector('input[type=radio]:checked') || f.querySelector('.is-primary');
        if (first) first.focus();
    }
    modal.addEventListener('click', function (e) {
        if (e.target === modal || (e.target.closest && e.target.closest('[data-close]'))) { e.preventDefault(); shut(); }
    });
    function confirmBox(head, body, ok, go) {
        popup(head, body, '<button type="submit" class="sdv-fc-btn is-primary">' + esc(ok) + '</button>', function (f) {
            f.addEventListener('submit', function (e) { e.preventDefault(); shut(); go(); });
        });
    }
    function cardOf(b) {
        var c = b.closest('.sdv-fc-card');
        return {title: c ? c.querySelector('strong').textContent.trim() : '', where: c ? ((c.querySelector('.sdv-fc-state') || {}).textContent || '') : ''};
    }
    function opt(name, value, on, label, sub) {
        return '<label class="sdv-fc-opt"><input type="radio" name="' + name + '" value="' + esc(value) + '"' + (on ? ' checked' : '') + ' />'
            + '<span><strong>' + label + '</strong>' + (sub ? '<small>' + sub + '</small>' : '') + '</span></label>';
    }
    // Ask the customer: the site's client, their open tickets and live chats to pick from; nothing picked opens a new ticket.
    function offerBox(key, title) {
        think(true); doing.textContent = 'Finding the client\'s tickets and live chats…';
        post({fc_op: 'places', fc_chat: chat}, function (p) {
            think(false);
            if (!p.ok) { say(p.message); return; }
            var known = p.client && p.client.id > 0, tks = p.tickets || [], chs = p.chats || [];
            var inT = tks.some(function (t) { return t.tid === p.ticket; }), inC = chs.some(function (c) { return c.uuid === p.chat; });
            var tSel = inT ? p.ticket : (p.ticket || !known ? 'other' : 'new');
            var cSel = inC ? p.chat : (chs.length ? chs[0].uuid : (known ? 'client' : 'none'));
            var deps = (p.departments || []).map(function (d) { return '<option value="' + esc(d.id) + '">' + esc(d.name) + '</option>'; }).join('');
            var body = '<p>' + (known ? 'For <strong>' + esc(p.client.name || 'client #' + p.client.id) + '</strong>, who owns ' + esc(p.domain) + '. '
                    : 'Sahdev does not know which client owns ' + esc(p.domain || 'this site') + ': type their ticket or paste their live chat\'s link. ')
                + 'The customer approves it with their PIN; nothing changes before that.</p>'
                + '<fieldset><legend>Ticket</legend>'
                + tks.map(function (t) { return opt('t', t.tid, tSel === t.tid, '#' + esc(t.tid) + ' ' + esc(t.title), esc(t.status) + (t.at ? ' · last reply ' + esc(t.at) : '')); }).join('')
                + (known ? opt('t', 'new', tSel === 'new', 'Open a new ticket for the client', (tks.length ? '' : 'The client has no open ticket. ') + 'Sahdev opens it in your name'
                    + (deps ? ' in <select name="dept" aria-label="Department">' + deps + '</select>' : '.')) : '')
                + opt('t', 'other', tSel === 'other', 'Another ticket', '<input type="text" name="tother" maxlength="300" value="' + esc(inT ? '' : p.ticket || '') + '" placeholder="#ABC-123456, the number alone, or the ticket\'s link" />')
                + opt('t', 'none', false, 'No ticket', 'Only the live chat below.')
                + '</fieldset><fieldset><legend>Live chat</legend>'
                + chs.map(function (c) { return opt('c', c.uuid, cSel === c.uuid, esc(c.title || 'Live chat'), (c.status === 'taken_over' ? 'Staff are in this chat' : 'Open') + (c.at ? ' · ' + esc(c.at) : '')); }).join('')
                + (known && !chs.length ? opt('c', 'client', cSel === 'client', 'Start a live chat for the client', 'They see the offer when they next open the chat on your site, logged in.') : '')
                + opt('c', 'other', cSel === 'other', 'Another live chat', '<input type="text" name="cother" maxlength="300" placeholder="Paste the chat\'s link from the live chat console, the staff app or Sahdev Cloud" />')
                + opt('c', 'none', cSel === 'none', 'No live chat', 'Only the ticket.')
                + '</fieldset>';
            popup('Ask the customer<small>' + esc(title) + '</small>', body, '<button type="submit" class="sdv-fc-btn is-primary">Send to the customer</button>', function (f, note) {
                // Typing in a box picks its option.
                f.addEventListener('focusin', function (e) {
                    var o = e.target.closest('.sdv-fc-opt');
                    if (o && e.target.type !== 'radio') o.querySelector('input[type=radio]').checked = true;
                });
                f.addEventListener('submit', function (e) {
                    e.preventDefault();
                    var t = (f.querySelector('input[name=t]:checked') || {}).value || 'none', c = (f.querySelector('input[name=c]:checked') || {}).value || 'none';
                    var x = {fc_op: 'offer', fc_chat: chat, fc_key: key, fc_where: '', fc_live: '', fc_new_ticket: '', fc_dept: '', fc_no_chat: ''};
                    if (t === 'new') { x.fc_new_ticket = '1'; x.fc_dept = f.elements.dept ? f.elements.dept.value : ''; }
                    else if (t === 'other') x.fc_where = f.elements.tother.value.trim();
                    else if (t !== 'none') x.fc_where = t;
                    if (c === 'other') x.fc_live = f.elements.cother.value.trim();
                    else if (c === 'none') x.fc_no_chat = '1';
                    else x.fc_live = c;
                    var bad = t === 'other' && !x.fc_where ? 'Type the ticket number or paste its link.'
                        : c === 'other' && !x.fc_live ? 'Paste the live chat\'s link or code.'
                        : t === 'none' && c === 'none' ? 'Choose a ticket or a live chat: the customer approves in one of them.' : '';
                    if (bad) { note.textContent = bad; return; }
                    shut(); think(true); doing.textContent = t === 'new' ? 'Opening the ticket and sending the offer…' : 'Sending the offer to the customer…';
                    post(x, function (j) { after(j); load(chat, false); });
                });
            });
        });
    }
    function say(m) { if (m) show([{id: 0, role: 'system', name: 'Sahdev', text: m, cards: [], at: Math.floor(Date.now() / 1000)}]); }
    function load(uuid, fresh, then) {
        post({fc_op: 'get', fc_chat: uuid || '', fc_new: fresh ? '1' : ''}, function (j) {
            if (!j.ok) { say(j.message); return; }
            chat = j.chat_uuid; ticket.value = j.ticket || '';
            site = ((j.chats || []).filter(function (c) { return c.uuid === chat; })[0] || {}).domain || '';
            pick.innerHTML = (j.chats || []).map(function (c) {
                return '<option value="' + esc(c.uuid) + '"' + (c.uuid === chat ? ' selected' : '') + '>' + esc(c.domain || 'New chat') + (c.ticket ? ' · #' + esc(c.ticket) : '') + ' · ' + esc(ago(c.at)) + '</option>';
            }).join('');
            show(j.messages, true);
            state(j);
            if (then) then();
        });
    }
    function after(j) {
        think(false);
        if (j.ok === false && !(j.messages || []).length) say(j.message);
        show(j.messages || []);
    }
    function ask(t) {
        t = String(t || '').trim();
        if (!t || busy || waiting) return;
        var w = log.querySelector('.sdv-fc-welcome');
        if (w) log.innerHTML = '';
        log.appendChild(row({role: 'admin', name: meName, who: meName, avatar: meAvatar, text: t, at: Math.floor(Date.now() / 1000)}));
        text.value = ''; grow();
        think(true);
        post({fc_op: 'send', fc_chat: chat, fc_text: t, fc_ticket: ticket.value.trim()}, function (j) {
            think(false);
            if (!j.ok) {
                // Another request of this chat runs: the message goes back into the box for later.
                if (j.busy) { var mine0 = log.querySelectorAll('.sdv-fc-row.is-me'); if (mine0.length) mine0[mine0.length - 1].remove(); text.value = t; grow(); }
                say(j.message); return;
            }
            chat = j.chat_uuid || chat;
            // The server sends the admin's message too; the bubble shown at once is replaced by it.
            var mine = log.querySelectorAll('.sdv-fc-row.is-me');
            if (mine.length) mine[mine.length - 1].remove();
            show(j.messages);
            var m = t.match(/(?:https?:\/\/)?((?:[a-z0-9-]+\.)+[a-z]{2,})/i);
            if (m) site = m[1].replace(/^www\./i, '').toLowerCase();
            suggest();
        });
    }
    function grow() { text.style.height = 'auto'; text.style.height = Math.min(160, text.scrollHeight) + 'px'; }
    text.addEventListener('input', function () { grow(); pressed(); });
    text.addEventListener('keydown', function (e) { if (e.key === 'Enter' && !e.shiftKey && !e.isComposing) { e.preventDefault(); ask(text.value); } });
    form.addEventListener('submit', function (e) { e.preventDefault(); ask(text.value); });
    root.addEventListener('click', function (e) {
        var b = e.target.closest ? e.target.closest('[data-fc]') : null;
        if (!b) return;
        var what = b.getAttribute('data-fc');
        if (what === 'new') { site = ''; load('', true); return; }
        if (what === 'chip') {
            var have = lines(), say0 = b.getAttribute('data-say'), at = have.indexOf(say0);
            if (at >= 0) have.splice(at, 1); else have.push(say0);
            text.value = have.join('\n'); grow(); text.focus(); pressed();
            return;
        }
        if (what === 'use') {
            var sid = b.getAttribute('data-sid'), nm = b.getAttribute('data-name');
            confirmBox(sid === '0' ? 'Go back to the account the DNS points to?' : 'Use account ' + nm + '?', '<p>' + (sid === '0' ? 'Sahdev looks at and changes the copy of the site that visitors see.'
                : 'From now on this chat looks at and changes the copy of ' + esc(site) + ' in cPanel account <strong>' + esc(nm) + '</strong>.') + ' Fixes already shown stay on the account they were made for.</p>',
                sid === '0' ? 'Go back' : 'Use this account', function () {
                post({fc_op: 'use', fc_chat: chat, fc_service: sid}, function (j) { after(j); load(chat, false); });
            });
            return;
        }
        if (what === 'all') {
            var keys = b.getAttribute('data-keys').split(','), titles = b.getAttribute('data-titles').split('\n');
            confirmBox('Fix all ' + keys.length + ' in order?', '<ol>' + titles.map(function (x) { return '<li>' + esc(x) + '</li>'; }).join('') + '</ol>'
                + '<p>One at a time, in this order. Sahdev checks the site before and after each step, and stops at the first step that does not work. Each is recorded with your name, ' + esc(meName) + '.</p>', 'Fix all in order', function () {
                b.disabled = true; think(true);
                (function step(i) {
                    if (i >= keys.length) { think(false); load(chat, false); return; }
                    clearInterval(timer); doing.textContent = 'Step ' + (i + 1) + ' of ' + keys.length + ': ' + titles[i] + '…';
                    post({fc_op: 'apply', fc_chat: chat, fc_key: keys[i]}, function (j) {
                        show(j.messages || []);
                        if (!j.ok) { think(false); if (!(j.messages || []).length) say(j.message); load(chat, false); return; }
                        step(i + 1);
                    });
                })(0);
            });
            return;
        }
        if (what === 'skip') {
            post({fc_op: 'skip', fc_chat: chat, fc_key: b.getAttribute('data-key')}, function (j) { after(j); load(chat, false); });
            return;
        }
        var info = cardOf(b);
        if (what === 'apply') {
            var oneWay = b.getAttribute('data-oneway') === '1';
            confirmBox(oneWay ? 'Do this now?' : 'Apply this fix now?', '<p><strong>' + esc(info.title) + '</strong></p><p>' + esc(info.where) + '.</p>'
                + '<p>' + (oneWay ? 'This cannot be undone. ' : 'Sahdev checks the site before and after, and undoes the change at once if the site answers worse. ')
                + 'It is recorded with your name, ' + esc(meName) + '.</p>', oneWay ? 'Do it now' : 'Apply the fix', function () {
                b.disabled = true; b.textContent = 'Applying…'; think(true); doing.textContent = 'Applying the fix and checking the site…';
                post({fc_op: 'apply', fc_chat: chat, fc_key: b.getAttribute('data-key')}, function (j) { after(j); load(chat, false); });
            });
        } else if (what === 'offer') {
            offerBox(b.getAttribute('data-key'), info.title);
        } else if (what === 'undo') {
            confirmBox('Undo this change?', '<p><strong>' + esc(info.title) + '</strong></p><p>The saved copy is put back and the site is checked again. '
                + 'The undo is recorded with your name, ' + esc(meName) + '.</p>', 'Undo the change', function () {
                b.disabled = true; think(true); doing.textContent = 'Undoing the change…';
                post({fc_op: 'undo', fc_chat: chat, fc_op_id: b.getAttribute('data-op')}, function (j) { after(j); load(chat, false); });
            });
        } else if (what === 'redo') {
            confirmBox('Make this change again?', '<p><strong>' + esc(info.title) + '</strong></p><p>Sahdev writes the changed version again, checks the site before and after, and keeps a new Undo. '
                + 'It is recorded with your name, ' + esc(meName) + '.</p>', 'Make it again', function () {
                b.disabled = true; think(true); doing.textContent = 'Making the change again…';
                post({fc_op: 'redo', fc_chat: chat, fc_op_id: b.getAttribute('data-op')}, function (j) { after(j); load(chat, false); });
            });
        }
    });
    pick.addEventListener('change', function () { load(pick.value, false); });
    // Changes made elsewhere (the app, Cloud, the customer) show up here while the page is open.
    setInterval(function () {
        if (busy || waiting || !chat || document.hidden) return;
        post({fc_op: 'get', fc_chat: chat, fc_after: last}, function (j) { if (j.ok) { if ((j.messages || []).length) show(j.messages); state(j); } });
    }, 15000);
    load('', false);
})();
</script>
HTML;
    }
}
