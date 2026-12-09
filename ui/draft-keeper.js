/*
 * Unsent text survives leaving the page (6.9.51). What staff type in a reply box, Copilot, the live chat
 * console or the Sahdev ticket panel is kept in this browser, per admin, until it is sent, erased or
 * discarded; it comes back when the page is opened again. Kept for 7 days at most.
 *
 * A box takes part through data-sdv-draft="<key>" or through RULES below (WHMCS's own boxes and Sahdev
 * boxes whose markup has no attribute). Other scripts use window.SahdevDrafts: get, set, clear, attach.
 */
(function () {
    'use strict';
    if (window.SahdevDrafts) return;
    var PREFIX = 'sdv_draft_' + (Number(window.sahdevDraftAdmin) || 0) + '_';
    var MAX_AGE = 7 * 864e5;
    var q = new URLSearchParams(location.search);
    var page = location.pathname.split('/').pop();
    var ticketId = function () { var f = document.getElementById('sahdev_ticket_id'); return (f && f.value) || q.get('id') || ''; };
    var on = function (file, action) { return page === file && (q.get('action') || '') === action; };
    // selector, key (empty: not this page)
    var RULES = [
        ['#replymessage', function () { return on('supporttickets.php', 'view') && q.get('id') ? 'ticket-reply-' + q.get('id') : ''; }],
        ['#sahdev_instruction', function () { return ticketId() ? 'ticket-instruction-' + ticketId() : ''; }],
        ['#sahdev_technical_context', function () { return ticketId() ? 'ticket-context-' + ticketId() : ''; }],
        ['textarea[name="message"]', function () { return on('supporttickets.php', 'open') ? 'open-ticket-message-' + (q.get('userid') || '0') : ''; }],
        ['input[name="subject"]', function () { return on('supporttickets.php', 'open') ? 'open-ticket-subject-' + (q.get('userid') || '0') : ''; }],
        ['#sdv-copilot-input', function () { return 'copilot-drawer'; }],
        ['#copilot-input', function () { return 'copilot-' + (q.get('session') || 'new'); }],
        ['textarea[name="staff_message"]', function () { return q.get('view_session') ? 'chat-staff-' + q.get('view_session') : ''; }]
    ];
    var ANY = RULES.map(function (r) { return r[0]; }).concat('[data-sdv-draft]').join(',');

    function get(k) { try { return localStorage.getItem(k); } catch (e) { return null; } }
    function put(k, v) { try { if (v === null) localStorage.removeItem(k); else localStorage.setItem(k, v); } catch (e) { /* private mode */ } }

    function read(key) {
        var raw = get(PREFIX + key);
        if (!raw) return '';
        try {
            var d = JSON.parse(raw);
            if (Date.now() - d.at <= MAX_AGE) return String(d.v || '');
        } catch (e) { /* unreadable: dropped below */ }
        put(PREFIX + key, null);
        return '';
    }
    /** Empty text removes the draft: erasing the box is discarding it. */
    function write(key, value) {
        if (!key) return;
        value = String(value == null ? '' : value);
        put(PREFIX + key, value.trim() ? JSON.stringify({ at: Date.now(), v: value }) : null);
    }
    function keyFor(el) {
        if (!el || el.nodeType !== 1 || !el.matches) return '';
        if (el.getAttribute('data-sdv-draft')) return el.getAttribute('data-sdv-draft');
        for (var i = 0; i < RULES.length; i++) if (el.matches(RULES[i][0])) return RULES[i][1](el) || '';
        return '';
    }
    function setValue(el, value) {
        el.value = value;
        el.dispatchEvent(new Event('input', { bubbles: true }));
        el.dispatchEvent(new Event('change', { bubbles: true }));
    }

    var tracked = [];
    function track(el, key) {
        if (el.__sdvDraftKey === undefined) tracked.push(el);
        el.__sdvDraftKey = key;
    }
    function note(el, key) {
        var n = document.createElement('div');
        n.className = 'sdv-draft-note';
        n.setAttribute('role', 'status');
        n.style.cssText = 'font-size:12px;margin:4px 0;opacity:.85';
        n.appendChild(document.createTextNode('Unsent text restored. '));
        var a = document.createElement('a');
        a.href = '#';
        a.setAttribute('role', 'button');
        a.textContent = 'Discard';
        a.addEventListener('click', function (e) {
            e.preventDefault();
            write(key, '');
            setValue(el, '');
            n.remove();
            el.focus();
        });
        n.appendChild(a);
        el.insertAdjacentElement('afterend', n);
        el.addEventListener('input', function gone() {
            if (!el.value.trim()) { n.remove(); el.removeEventListener('input', gone); }
        });
    }
    /** Fills an empty box (or any box, with prefer) with its kept draft and remembers it from now on. */
    function attach(el, key, prefer) {
        if (!el || !key) return false;
        el.setAttribute('data-sdv-draft', key);
        track(el, key);
        var kept = read(key);
        if (!kept || kept === el.value || (!prefer && el.value.trim())) return false;
        setValue(el, kept);
        el.__sdvDirty = true;
        note(el, key);
        return true;
    }
    function scan(root) {
        var list = root.matches && root.matches(ANY) ? [root] : [];
        if (root.querySelectorAll) list = list.concat(Array.prototype.slice.call(root.querySelectorAll(ANY)));
        list.forEach(function (el) {
            var key = keyFor(el);
            if (key && el.__sdvDraftKey !== key) attach(el, key, false);
        });
    }

    var timers = {};
    document.addEventListener('input', function (e) {
        var el = e.target, key = keyFor(el);
        if (!key) return;
        track(el, key);
        el.__sdvSentValue = undefined;
        el.__sdvDirty = true;
        clearTimeout(timers[key]);
        var value = el.value; // the box may belong to another key by the time this runs (live chat console)
        timers[key] = setTimeout(function () { write(key, value); }, 300);
    }, true);
    // A form post sends the text: forget it, and do not keep it again on the way out.
    document.addEventListener('submit', function (e) {
        tracked.forEach(function (el) {
            if (e.target.contains && e.target.contains(el)) {
                clearTimeout(timers[el.__sdvDraftKey]);
                write(el.__sdvDraftKey, '');
                el.__sdvSentValue = el.value;
            }
        });
    }, true);
    // Leaving or hiding the page keeps what is in the boxes now (a box a script emptied after sending is dropped).
    function flush() {
        tracked.forEach(function (el) {
            if (!el.__sdvDirty || !el.isConnected || el.value === el.__sdvSentValue) return; // untouched boxes keep their page text
            clearTimeout(timers[el.__sdvDraftKey]);
            write(el.__sdvDraftKey, el.value);
        });
    }
    window.addEventListener('pagehide', flush);
    document.addEventListener('visibilitychange', function () { if (document.hidden) flush(); });

    function start() {
        scan(document);
        if (window.MutationObserver) {
            new MutationObserver(function (records) {
                records.forEach(function (r) { Array.prototype.forEach.call(r.addedNodes, function (n) { if (n.nodeType === 1) scan(n); }); });
            }).observe(document.body, { childList: true, subtree: true });
        }
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start); else start();

    window.SahdevDrafts = {
        get: read,
        set: function (key, value) { clearTimeout(timers[key]); write(key, value); },
        clear: function (key) { clearTimeout(timers[key]); write(key, ''); },
        attach: attach
    };
})();
