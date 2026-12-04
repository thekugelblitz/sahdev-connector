/* Sahdev insights in the WHMCS Support Tickets list (config: window.sahdevCloudTicketList, set in hooks.php). */
(function () {
    'use strict';
    var cfg = window.sahdevCloudTicketList;
    if (!cfg || cfg.started) return;
    cfg.started = true;
    var URGENCY = { critical: 4, high: 3, medium: 2, low: 1 };
    var LEVEL = { critical: 'critical', high: 'bad', medium: 'warn', low: 'good' };
    // Higher = more hostile; used for the dot and for sorting.
    var TONE = { threatening: 10, angry: 10, frustrated: 8, demanding: 8, impatient: 6, confused: 4, neutral: 2, polite: 1, appreciative: 0 };

    function post(action, fields) {
        var data = new FormData();
        data.append('action', action);
        var field = document.querySelector('input[name="token"]');
        data.append('token', (field && field.value) || cfg.token);
        Object.keys(fields || {}).forEach(function (k) { [].concat(fields[k]).forEach(function (v) { data.append(k, v); }); });
        return fetch(cfg.ajax, { method: 'POST', body: data, credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (d) {
            if (d.status !== 'success') throw new Error(d.message || 'The request failed.');
            return d;
        });
    }
    function make(tag, cls, text, parent) {
        var el = document.createElement(tag);
        if (cls) el.className = cls;
        if (text) el.textContent = text;
        if (parent) parent.appendChild(el);
        return el;
    }

    /* ── Rows: the ticket links say which table rows are tickets ── */
    function host() { return document.querySelector('#contentarea') || document.querySelector('.contentarea') || document.body; }
    function ticketRef(a) {
        var url;
        try { url = new URL(a.getAttribute('href'), location.href); } catch (e) { return null; }
        if ((url.pathname + url.search).toLowerCase().indexOf('supportticket') === -1) return null;
        var id = url.searchParams.get('id'), mask = url.searchParams.get('tid');
        return /^\d+$/.test(id || '') ? { id: id } : (mask ? { mask: mask } : null);
    }
    function tagRows() {
        host().querySelectorAll('table tbody tr:not([data-sdv-seen])').forEach(function (row) {
            row.setAttribute('data-sdv-seen', '');
            row.setAttribute('data-sdv-order', Array.prototype.indexOf.call(row.parentNode.children, row));
            Array.prototype.some.call(row.querySelectorAll('a[href]'), function (a) {
                var ref = ticketRef(a);
                if (!ref) return false;
                if (ref.id) row.setAttribute('data-sdv-tid', ref.id); else row.setAttribute('data-sdv-tmask', ref.mask);
                // The subject is the last cell that links to the ticket.
                row.querySelectorAll('a[href]').forEach(function (b) { var r = ticketRef(b); if (r && (r.id || r.mask) === (ref.id || ref.mask) && b.closest('td')) row.sdvCell = b.closest('td'); });
                return true;
            });
        });
        return Array.prototype.slice.call(host().querySelectorAll('tr[data-sdv-tid],tr[data-sdv-tmask]'));
    }

    /* ── Insight under the subject ── */
    function toneRank(tone) {
        var t = String(tone || '').toLowerCase();
        if (TONE[t] !== undefined) return TONE[t];
        if (/threat|angry|hostile/.test(t)) return 10;
        if (/frustrat|upset|annoy/.test(t)) return 8;
        if (/demand|impatient|urgent/.test(t)) return 6;
        return /polite|thank|appreciat|kind/.test(t) ? 1 : 3;
    }
    function pill(parent, text, level, title) {
        var el = make('span', 'sdv-pill', text, parent);
        if (level) el.setAttribute('data-level', level);
        if (title) el.title = title;
    }
    function draw(row, ins) {
        var old = row.querySelector('.sdv-insight-panel');
        if (old) old.remove();
        if (!row.sdvCell) return;
        var urgency = String(ins.urgency || 'medium').toLowerCase();
        var score = parseInt(ins.sentiment_score, 10), tone = ins.client_tone || '', replies = parseInt(ins.admin_reply_count, 10) || 0;
        var tags = Array.isArray(ins.tags) ? ins.tags : [];
        var panel = make('div', 'sdv-insight-panel', '', row.sdvCell);
        var bar = make('div', 'sdv-insight-bar', '', panel);
        pill(bar, ins.urgency || 'Medium', LEVEL[urgency] || 'warn', 'Urgency');
        if (ins.sentiment_label || score) pill(bar, (ins.sentiment_label || 'Sentiment') + (score ? ' ' + score + '/10' : ''), score > 6 ? 'bad' : score > 3 ? 'warn' : 'good', 'Sentiment, 0 to 10. Higher is more negative.');
        if (tone) pill(bar, tone, toneRank(tone) >= 8 ? 'bad' : toneRank(tone) >= 5 ? 'warn' : toneRank(tone) <= 1 ? 'good' : 'none', 'Client tone');
        if (replies) pill(bar, replies + (replies > 1 ? ' staff replies' : ' staff reply'), '', ins.last_admin_name ? 'Last reply by ' + ins.last_admin_name : '');
        tags.forEach(function (t) { pill(bar, String(t), '', 'Tag: ' + t); });

        var summary = String(ins.ticket_summary || '').trim();
        if (ins.analyzed_at || summary) {
            var meta = make('div', 'sdv-insight-meta', ins.analyzed_at ? 'Analyzed ' + ins.analyzed_at + ' ' : '', panel);
            if (summary) {
                var toggle = make('button', 'sdv-insight-summary-toggle', 'Show summary', meta);
                var body = make('div', 'sdv-insight-summary-body', summary.slice(0, 12000), panel);
                toggle.type = 'button';
                body.hidden = true;
                toggle.setAttribute('aria-expanded', 'false');
                toggle.addEventListener('click', function () {
                    body.hidden = !body.hidden;
                    toggle.setAttribute('aria-expanded', String(!body.hidden));
                    toggle.textContent = body.hidden ? 'Show summary' : 'Hide summary';
                });
            }
        }
        row.sdvRank = { score: score || 0, tone: toneRank(tone), urgency: URGENCY[urgency] || 0, tags: tags.length, severity: (score || 0) * 10 + toneRank(tone) };
    }
    function load(rows) {
        // Each row is asked for once; tickets without an insight must not be requested on every page change.
        rows = rows.filter(function (r) { return !r.sdvAsked; });
        if (!rows.length) return Promise.resolve();
        var ids = [], masks = [];
        rows.forEach(function (r) {
            r.sdvAsked = true;
            var id = r.getAttribute('data-sdv-tid');
            if (id) ids.push(id); else masks.push(r.getAttribute('data-sdv-tmask'));
        });
        return post('get_ticket_insights', { 'ticket_ids[]': ids, 'ticket_tids[]': masks }).then(function (d) {
            rows.forEach(function (r) {
                var mask = r.getAttribute('data-sdv-tmask');
                if (mask && d.mask_to_id && d.mask_to_id[mask]) r.setAttribute('data-sdv-tid', d.mask_to_id[mask]);
                var ins = (d.insights || {})[r.getAttribute('data-sdv-tid')];
                if (ins) draw(r, ins);
            });
            sort();
        }).catch(function (e) { say('Ticket insights did not load. ' + e.message, 'error'); });
    }

    /* ── Toolbar ── */
    var select, message, buttons = [];
    function say(text, kind) {
        if (!message) return;
        message.textContent = text;
        message.setAttribute('data-kind', kind || '');
    }
    function sort() {
        if (!select) return;
        var parts = select.value.split(':'), key = parts[0], dir = parts[1] === 'asc' ? 1 : -1;
        if (key === 'order' && !cfg.sorted) return;
        cfg.sorted = key !== 'order';
        var bodies = [];
        tagRows().forEach(function (r) { if (bodies.indexOf(r.parentNode) === -1) bodies.push(r.parentNode); });
        bodies.forEach(function (body) {
            Array.prototype.slice.call(body.children).sort(function (a, b) {
                var x = a.sdvRank && a.sdvRank[key], y = b.sdvRank && b.sdvRank[key];
                var byOrder = a.getAttribute('data-sdv-order') - b.getAttribute('data-sdv-order');
                if (key === 'order' || (x === undefined && y === undefined) || x === y) return byOrder;
                // Rows without an insight stay last in both directions.
                return x === undefined ? 1 : y === undefined ? -1 : (x - y) * dir;
            }).forEach(function (r) { body.appendChild(r); });
        });
    }
    function analyze(ids) {
        var done = 0, failed = [];
        buttons.forEach(function (b) { b.disabled = true; });
        return ids.reduce(function (chain, id, i) {
            return chain.then(function () {
                say('Analyzing ticket ' + (i + 1) + ' of ' + ids.length + '…');
                return post('analyze_single_insight', { ticket_id: id }).then(function () { done++; }, function (e) { failed.push(e.message); });
            });
        }, Promise.resolve()).then(function () {
            var rows = tagRows().filter(function (r) { return ids.indexOf(r.getAttribute('data-sdv-tid')) !== -1; });
            rows.forEach(function (r) { r.sdvAsked = false; });
            return load(rows);
        }).then(function () {
            say(done + ' of ' + ids.length + ' analyzed.' + (failed.length ? ' ' + failed.length + ' failed: ' + failed[0] : ''), failed.length ? 'error' : '');
        }).finally(function () { buttons.forEach(function (b) { b.disabled = false; }); });
    }
    function toolbar() {
        var bar = make('div', 'sdv-list-toolbar');
        bar.id = 'sdv-ticket-list-toolbar';
        bar.setAttribute('role', 'region');
        bar.setAttribute('aria-label', 'Sahdev ticket insights');
        var rgb = (getComputedStyle(document.body).color.match(/\d+/g) || []).map(Number);
        if ((rgb[0] * 299 + rgb[1] * 587 + rgb[2] * 114) / 1000 > 160) bar.classList.add('sdv-theme-dark');
        make('strong', '', 'Sahdev insights', bar);
        var queue = make('button', '', 'Analyze new tickets', bar), page = make('button', '', 'Re-analyze this page', bar);
        buttons = [queue, page];
        buttons.forEach(function (b) { b.type = 'button'; });
        select = make('select', 'sdv-sort-select', '', make('span', 'sdv-sort-wrap', '', bar));
        select.setAttribute('aria-label', 'Sort tickets by insight');
        [['order', 'WHMCS order'], ['severity:desc', 'Most severe first'], ['severity:asc', 'Calmest first'], ['urgency:desc', 'Most urgent first'], ['urgency:asc', 'Least urgent first'], ['score:desc', 'Worst sentiment first'], ['score:asc', 'Best sentiment first'],
            ['tone:desc', 'Most hostile tone first'], ['tone:asc', 'Friendliest tone first'], ['tags:desc', 'Most tags first'], ['tags:asc', 'Fewest tags first']].forEach(function (o) { make('option', '', o[1], select).value = o[0]; });
        message = make('p', 'sdv-list-msg', '', bar);
        message.setAttribute('role', 'status');
        host().insertBefore(bar, host().firstChild);
        select.addEventListener('change', sort);
        queue.addEventListener('click', function () {
            queue.disabled = true;
            say('Checking for tickets to analyze…');
            post('get_insights_queue').then(function (d) {
                var ids = (d.queue || []).map(String);
                if (ids.length) return analyze(ids);
                say('Nothing to analyze. All tickets are up to date.');
            }).catch(function (e) { say(e.message, 'error'); }).finally(function () { queue.disabled = false; });
        });
        page.addEventListener('click', function () {
            var ids = tagRows().map(function (r) { return r.getAttribute('data-sdv-tid'); }).filter(function (id, i, all) { return id && all.indexOf(id) === i; });
            if (!ids.length) return say('No tickets found on this page.', 'error');
            if (confirm('Re-analyze ' + ids.length + ' ticket(s)? Each one uses AI credit.')) analyze(ids);
        });
    }

    function start() {
        toolbar();
        load(tagRows());
        var timer = null;
        new MutationObserver(function () { clearTimeout(timer); timer = setTimeout(function () { load(tagRows()); }, 400); }).observe(host(), { childList: true, subtree: true });
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start); else start();
})();
