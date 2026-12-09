/*
 * Ticket panel: work on Sahdev's draft in rounds.
 * - The draft shows as paragraphs. Staff remove (with Undo) or edit any of them; Copy and Insert use the result.
 * - Staff ask for changes in a short thread (or pick a suggestion). Each round sends the edited draft and every
 *   request so far; Sahdev revises the reply only (AIController::refineReply), or redrafts in full when it cannot.
 * - **bold** shows as bold; the text keeps the asterisks, the WHMCS reply box reads Markdown.
 * - "Messages Sahdev reads" lists the ticket's replies; unticked ones are left out of every draft. Kept per ticket.
 * Config: window.sahdevCloudDraftRefineConfig = {ticketId, ajaxUrl}. Needs hooks.php: sahdevCloudRefineDraft.
 */
(function (root) {
    'use strict';

    var SUGGESTIONS = ['Shorter', 'Warmer greeting', 'Remove old context', 'Drop the step-by-step guide',
        'More formal', 'Simpler words', 'Ask for the details we still need', 'Add next steps'];

    function split(text) {
        return String(text || '').replace(/\r\n?/g, '\n').split(/\n[ \t]*\n+/)
            .map(function (p) { return p.replace(/^\n+|\s+$/g, ''); })
            .filter(function (p) { return p.trim() !== ''; });
    }

    function join(parts) {
        return parts.join('\n\n');
    }

    if (typeof module === 'object' && module.exports) {
        module.exports = { split: split, join: join, SUGGESTIONS: SUGGESTIONS };
    }
    var $ = root.jQuery;
    if (!$) return;

    var cfg = root.sahdevCloudDraftRefineConfig || {};
    var storeKey = 'sahdevDraftRefine:excluded:' + (cfg.ticketId || 0);
    var fullKey = 'sahdevDraftRefine:fullTicket';
    var state = { parts: [], removed: [], turns: [], pending: null, excluded: [], messages: null, full: false };
    // "Read the whole ticket": off = the client's newest message and Sahdev's findings (faster, cheaper). Kept per browser.
    try { state.full = root.localStorage.getItem(fullKey) === '1'; } catch (e) { state.full = false; }

    try { state.excluded = JSON.parse(root.sessionStorage.getItem(storeKey) || '[]') || []; } catch (e) { state.excluded = []; }

    function saveExcluded() {
        try { root.sessionStorage.setItem(storeKey, JSON.stringify(state.excluded)); } catch (e) { /* private mode */ }
    }

    function fill($el, text) {
        String(text).split(/\*\*([^\n]+?)\*\*/).forEach(function (s, i) {
            if (s) $el.append(i % 2 ? $('<strong></strong>').text(s) : document.createTextNode(s));
        });
        return $el;
    }

    function drawDraft() {
        var $out = $('#sahdev-out-reply').empty().css('white-space', '');
        if (state.removed.length) {
            var last = state.removed[state.removed.length - 1];
            $('<div class="sahdev-dr-undo text-muted small" style="margin-bottom:6px;"></div>')
                .text('Paragraph removed. ')
                .append($('<a href="#" class="sahdev-dr-undo-link">Undo</a>'))
                .attr('title', last.text.slice(0, 200))
                .appendTo($out);
        }
        state.parts.forEach(function (text, i) {
            // Text and buttons side by side: the buttons never cover a line, whatever size the theme gives them.
            var $p = $('<div class="sahdev-dr-part" style="display:flex; align-items:flex-start; gap:8px; padding:4px 0 6px; border-bottom:1px dashed rgba(128,128,128,.35);"></div>').attr('data-i', i);
            fill($('<div class="sahdev-dr-text" style="white-space:pre-wrap; flex:1 1 auto; min-width:0;"></div>'), text).appendTo($p);
            $('<div class="sahdev-dr-tools" style="flex:0 0 auto; display:flex; gap:2px;"></div>')
                .append($('<button type="button" class="btn btn-xs btn-default sahdev-dr-edit" title="Edit this paragraph" aria-label="Edit this paragraph"><i class="fas fa-pen"></i></button>'))
                .append($('<button type="button" class="btn btn-xs btn-default sahdev-dr-remove" title="Remove this paragraph" aria-label="Remove this paragraph"><i class="fas fa-times"></i></button>'))
                .appendTo($p);
            $p.appendTo($out);
        });
        if (!state.parts.length) $('<div class="text-muted"></div>').text('Every paragraph is removed. Undo, or ask Sahdev for a new draft.').appendTo($out);
    }

    function drawBox() {
        var $box = $('#sahdev-dr-box');
        if (!$box.length) return;
        var $thread = $('<div class="sahdev-dr-thread" style="margin-bottom:6px;"></div>');
        state.turns.forEach(function (t, i) {
            $('<div class="small" style="margin:2px 0;"></div>')
                .append($('<span class="label label-default" style="white-space:normal; display:inline-block; text-align:left; font-weight:500;"></span>').text('You: ' + t))
                .append($('<span class="text-muted" style="margin-left:6px;"></span>').text('Draft ' + (i + 2)))
                .appendTo($thread);
        });
        var $chips = $('<div class="sahdev-dr-chips" style="display:flex; flex-wrap:wrap; gap:4px; margin-bottom:6px;"></div>');
        SUGGESTIONS.forEach(function (s) {
            $('<button type="button" class="btn btn-xs btn-default sahdev-dr-chip"></button>').text(s).attr('data-text', s).appendTo($chips);
        });
        var $form = $('<div style="display:flex; gap:6px; align-items:flex-start;"></div>')
            .append($('<textarea id="sahdev-dr-input" class="form-control input-sm" rows="2" aria-label="What should change in the draft?" placeholder="What should change? e.g. Drop the old refund details, keep the steps."></textarea>'))
            .append($('<button type="button" id="sahdev-dr-send" class="btn btn-sm btn-primary" style="white-space:nowrap;"><i class="fas fa-paper-plane"></i> Redraft</button>'));
        var $ctx = !(parseInt(cfg.ticketId, 10) > 0) ? $() : $('<div style="margin-top:6px;"></div>')
            .append($('<a href="#" id="sahdev-dr-ctx-toggle" class="small"></a>').text(contextLabel()))
            .append($('<div id="sahdev-dr-ctx" style="display:none; max-height:200px; overflow-y:auto; margin-top:4px;"></div>'));
        var $full = $('<label class="small sahdev-dr-full" style="display:inline-flex; align-items:center; gap:5px; font-weight:normal; margin:6px 12px 0 0; cursor:pointer;" title="Off: Sahdev reads the client\'s newest message and its findings, which is faster. It reads the whole ticket by itself when your request is about what the client said or asked, a date, an amount or an invoice number."></label>')
            .append($('<input type="checkbox" id="sahdev-dr-full">').prop('checked', state.full))
            .append(document.createTextNode('Read the whole ticket'));
        $box.empty().append($thread, $chips, $form, $full, $ctx.css('display', 'inline-block'));
        if (state.pending) $('#sahdev-dr-input').val(state.pending);
    }

    function contextLabel() {
        var n = state.excluded.length;
        return 'Messages Sahdev reads' + (n ? ' (' + n + ' left out)' : '');
    }

    function drawMessages() {
        var $list = $('#sahdev-dr-ctx').empty();
        if (!state.messages) { $list.text('Loading…'); return; }
        if (!state.messages.length) { $list.addClass('text-muted small').text('This ticket has no replies yet. Sahdev always reads the first message.'); return; }
        $('<div class="text-muted small" style="margin-bottom:4px;"></div>')
            .text('Sahdev always reads the first message, then the newest ticked replies up to your limit. Untick old or misleading ones.')
            .appendTo($list);
        state.messages.forEach(function (m) {
            var $l = $('<label class="small" style="display:flex; gap:6px; font-weight:normal; margin:2px 0; cursor:pointer;"></label>');
            $('<input type="checkbox" class="sahdev-dr-msg">').val(m.id).prop('checked', state.excluded.indexOf(m.id) === -1).appendTo($l);
            var who = (m.admin ? 'Staff: ' : 'Client: ') + m.author + ' · ' + m.date + (m.sent_by_default ? '' : ' · older');
            $('<span></span>').append($('<strong></strong>').text(who)).append(document.createTextNode(' ' + m.snippet)).appendTo($l);
            $l.appendTo($list);
        });
    }

    function loadMessages() {
        drawMessages();
        if (state.messages) return;
        $.ajax({
            url: cfg.ajaxUrl, type: 'POST', dataType: 'json',
            data: { action: 'ticket_ai_messages', ticket_id: cfg.ticketId, token: $('input[name="token"]').val() },
            success: function (res) {
                state.messages = res && res.status === 'success' ? (res.messages || []) : [];
                drawMessages();
            },
            error: function () { $('#sahdev-dr-ctx').text('Could not load the messages. Try again.'); }
        });
    }

    var api = {
        split: split,
        join: join,
        /** Show a new draft. A refine round's request joins the thread once its draft arrives. */
        render: function (reply) {
            state.parts = split(reply);
            state.removed = [];
            if (state.pending) { state.turns.push(state.pending); state.pending = null; }
            drawDraft();
            drawBox();
        },
        /** A fresh Analyze or Regenerate: a new thread. Left-out messages stay left out. */
        reset: function () { state.turns = []; state.pending = null; state.removed = []; },
        text: function () { return join(state.parts); },
        excluded: function () { return state.excluded.slice(); },
        turns: function () { return state.turns.slice(); }
    };
    root.SahdevDraftRefine = api;

    $(document).on('click', '#sahdev-out-reply .sahdev-dr-remove', function () {
        var i = +$(this).closest('.sahdev-dr-part').attr('data-i');
        state.removed.push({ i: i, text: state.parts[i] });
        state.parts.splice(i, 1);
        drawDraft();
    });
    $(document).on('click', '#sahdev-out-reply .sahdev-dr-undo-link', function (e) {
        e.preventDefault();
        var r = state.removed.pop();
        if (r) state.parts.splice(Math.min(r.i, state.parts.length), 0, r.text);
        drawDraft();
    });
    $(document).on('click', '#sahdev-out-reply .sahdev-dr-edit', function () {
        var $p = $(this).closest('.sahdev-dr-part');
        var i = +$p.attr('data-i');
        var $t = $('<textarea class="form-control input-sm" aria-label="Edit paragraph"></textarea>').val(state.parts[i])
            .attr('rows', Math.min(10, Math.max(2, state.parts[i].split('\n').length + 1)));
        $p.find('.sahdev-dr-text').replaceWith($t);
        $p.find('.sahdev-dr-edit, .sahdev-dr-remove').hide();
        $t.trigger('focus').on('blur', function () {
            var parts = split($t.val());
            state.parts.splice.apply(state.parts, [i, 1].concat(parts)); // emptied: removed; blank line added: two paragraphs
            drawDraft();
        });
    });
    $(document).on('click', '#sahdev-dr-box .sahdev-dr-chip', function () {
        var $in = $('#sahdev-dr-input');
        var cur = $.trim($in.val());
        $in.val(cur ? cur + '. ' + $(this).attr('data-text') : $(this).attr('data-text')).trigger('focus');
    });
    $(document).on('click', '#sahdev-dr-send', function () {
        var ask = $.trim($('#sahdev-dr-input').val());
        if (!ask) { $('#sahdev-dr-input').attr('placeholder', 'Say what should change, or pick a suggestion.').trigger('focus'); return; }
        if (typeof root.sahdevCloudRefineDraft !== 'function') return;
        state.pending = ask;
        var $btn = $(this).prop('disabled', true);
        root.sahdevCloudRefineDraft({
            refine_draft: api.text(),
            refine_turns: JSON.stringify(state.turns.concat([ask])),
            refine_full: state.full ? '1' : '0'
        }, $btn);
    });
    $(document).on('change', '#sahdev-dr-full', function () {
        state.full = this.checked;
        try { root.localStorage.setItem(fullKey, state.full ? '1' : '0'); } catch (e) { /* private mode */ }
    });
    $(document).on('keydown', '#sahdev-dr-input', function (e) {
        if (e.key === 'Enter' && (e.ctrlKey || e.metaKey)) { e.preventDefault(); $('#sahdev-dr-send').trigger('click'); }
    });
    $(document).on('click', '#sahdev-dr-ctx-toggle', function (e) {
        e.preventDefault();
        $('#sahdev-dr-ctx').slideToggle(150);
        loadMessages();
    });
    $(document).on('change', '#sahdev-dr-ctx .sahdev-dr-msg', function () {
        var id = parseInt(this.value, 10);
        state.excluded = state.excluded.filter(function (x) { return x !== id; });
        if (!this.checked) state.excluded.push(id);
        saveExcluded();
        $('#sahdev-dr-ctx-toggle').text(contextLabel());
    });
})(typeof window !== 'undefined' ? window : globalThis);
