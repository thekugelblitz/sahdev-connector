/* Advance Business Intelligence Suite: the page (lib/AbisPage.php). Draws the answers of ajax.php action "abis":
   the size check, the warehouse set-up and copy, dashboards, Ask anything, content drafts and what-ifs.
   Every text from the server is set with textContent. */
(function () {
    'use strict';
    var cfg = window.sahdevCloudAbisConfig || {}, root = document.getElementById('sdab-root');
    if (!root || root.getAttribute('data-ready')) { return; }
    root.setAttribute('data-ready', '1');
    root.textContent = '';

    var state = { status: cfg.status || {}, tab: 'overview', asked: [], copyTimer: null };
    var TABS = [['overview', 'Overview'], ['dash', 'Dashboards'], ['ask', 'Ask anything'], ['content', 'Content drafts'], ['whatif', 'What-if']];

    // ── Small tools ─────────────────────────────────────────────────────────────────────────
    function el(tag, className, text, attrs) {
        var node = document.createElement(tag);
        if (className) { node.className = className; }
        if (text !== undefined && text !== null) { node.textContent = text; }
        Object.keys(attrs || {}).forEach(function (key) { node.setAttribute(key, attrs[key]); });
        return node;
    }
    function add(parent) {
        for (var i = 1; i < arguments.length; i++) { if (arguments[i]) { parent.appendChild(arguments[i]); } }
        return parent;
    }
    function button(className, text, onClick) {
        var node = el('button', className, text);
        node.type = 'button';
        node.addEventListener('click', function () { onClick(node); });
        return node;
    }
    function api(op, data) {
        var body = new URLSearchParams();
        body.set('action', 'abis');
        body.set('token', cfg.token || '');
        body.set('op', op);
        Object.keys(data || {}).forEach(function (key) {
            var value = data[key];
            body.set(key, value !== null && typeof value === 'object' ? JSON.stringify(value) : String(value));
        });
        return fetch(cfg.ajaxUrl, { method: 'POST', credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' }, body: body })
            .then(function (response) { return response.json(); })
            .then(function (answer) {
                if (!answer || answer.status !== 'success') { throw new Error((answer && answer.message) || 'This did not work. Try again in a minute.'); }
                return answer;
            });
    }
    /** Runs a call from a button: the button waits, an error shows under `where`. */
    function act(btn, where, op, data, then) {
        var old = where.querySelector('.sdbi-error');
        if (old) { old.remove(); }
        btn.disabled = true;
        return api(op, data).then(function (answer) { btn.disabled = false; then(answer); })
            .catch(function (e) { btn.disabled = false; add(where, el('div', 'sdbi-error', e.message)); });
    }
    function num(n) { return Number(n || 0).toLocaleString('en-US'); }
    function usd(n) { return '$' + Number(n || 0).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); }
    function mb(bytes) { var m = (bytes || 0) / 1048576; return m >= 1024 ? (m / 1024).toFixed(1) + ' GB' : Math.round(m) + ' MB'; }
    function section(title, note, full) {
        var sec = el('div', 'sdbi-sec' + (full ? ' is-full' : ''));
        add(sec, add(el('div', 'sdbi-sec-head'), el('h3', 'sdbi-sec-title', title)));
        if (note) { add(sec, el('p', 'sdbi-sec-note', note)); }
        return sec;
    }
    function tiles(list) {
        var box = el('div', 'sdbi-tiles');
        (list || []).forEach(function (t) {
            add(box, add(el('div', 'sdbi-tile'), el('span', 'sdbi-tile-label', t.label), el('span', 'sdbi-tile-value', t.value), t.sub ? el('span', 'sdbi-tile-sub', t.sub) : null));
        });
        return list && list.length ? box : null;
    }
    function facts(pairs) {
        var box = el('div', 'sdab-facts');
        pairs.forEach(function (p) { add(box, add(el('div'), el('b', '', p[1]), el('span', '', p[0]))); });
        return box;
    }
    /** A block {title, note, cols, rows, bar}: a table, with a bar beside the column named by `bar`. */
    function block(b, full) {
        var sec = section(b.title, b.note, full), table = el('table', 'sdbi-table'), head = el('tr'), max = 0;
        var value = function (cell) { return cell !== null && typeof cell === 'object' ? Number(cell.v || 0) : Number(cell) || 0; };
        if (b.bar !== null && b.bar !== undefined) { b.rows.forEach(function (r) { max = Math.max(max, value(r[b.bar])); }); }
        b.cols.forEach(function (c, i) {
            add(head, el('th', c.num ? 'is-num' : '', c.label));
            if (i === b.bar) { add(head, el('th', '', '')); }
        });
        add(table, add(el('thead'), head));
        var body = el('tbody');
        b.rows.forEach(function (r) {
            var tr = el('tr');
            r.forEach(function (cell, i) {
                var td = el('td', b.cols[i] && b.cols[i].num ? 'is-num' : '');
                if (cell !== null && typeof cell === 'object' && cell.client) {
                    add(td, el('a', 'sdbi-link', cell.d, { href: 'clientssummary.php?userid=' + encodeURIComponent(cell.client) }));
                } else {
                    td.textContent = cell !== null && typeof cell === 'object' ? cell.d : (typeof cell === 'number' ? num(cell) : (cell === null ? '' : String(cell)));
                }
                add(tr, td);
                if (i === b.bar) {
                    var mark = el('i', 'sdab-mark');
                    mark.style.width = (max > 0 ? Math.max(1, Math.round(100 * Math.max(0, value(cell)) / max)) : 0) + '%';
                    add(tr, add(el('td', 'sdab-barcell'), mark));
                }
            });
            add(body, tr);
        });
        add(sec, add(el('div', 'sdbi-scroll'), add(table, body)));
        return sec;
    }
    function lockedPanel(locked) {
        var panel = el('div', 'sdbi-panel'), list = el('ul');
        add(panel, el('h3', '', locked.title), el('p', '', locked.text));
        (locked.points || []).forEach(function (p) { add(list, el('li', '', p)); });
        add(panel, list);
        if (cfg.addonsUrl) { add(panel, el('a', 'sdbi-btn is-main', 'See the add-on in Sahdev Cloud', { href: cfg.addonsUrl, target: '_blank', rel: 'noopener' })); }
        return panel;
    }
    function ticketLink(id) { return el('a', 'sdbi-link', 'Ticket ' + id, { href: 'supporttickets.php?action=view&id=' + encodeURIComponent(id), target: '_blank', rel: 'noopener' }); }

    // ── Frame ───────────────────────────────────────────────────────────────────────────────
    var body = el('div', 'sdbi-body');
    function draw() {
        var s = state.status, head = el('div', 'sdbi-head'), tabs = el('div', 'sdbi-tabs', null, { role: 'tablist' });
        root.textContent = '';
        add(head, add(el('div'), el('h2', 'sdab-title', 'Advance Business Intelligence Suite'),
            el('p', 'sdbi-asof', s.copy && s.copy.upto ? 'Copied up to ' + s.copy.upto + '. Nothing is ever written back to WHMCS.' : 'A one-way copy of your WHMCS that Sahdev can study without touching WHMCS.')));
        TABS.forEach(function (t) {
            var open = t[0] === 'overview' || (s.unlocked && s.warehouse);
            var tab = button('sdbi-tab', t[1], function () { state.tab = t[0]; draw(); });
            tab.setAttribute('role', 'tab');
            tab.setAttribute('aria-selected', state.tab === t[0] ? 'true' : 'false');
            tab.disabled = !open;
            add(tabs, tab);
        });
        body = el('div', 'sdbi-body sdbi-main');
        add(root, head, tabs, body);
        ({ overview: overview, dash: dash, ask: ask, content: content, whatif: whatif })[state.tab]();
    }
    function loading(text) { body.textContent = ''; add(body, el('div', 'sdbi-empty', text || 'Working...')); }
    function failed(e) { body.textContent = ''; add(body, el('div', 'sdbi-error', e.message)); }

    // ── Overview: size check, set-up, the copy, the reading ───────────────────────────────────────
    function overview() {
        var s = state.status, stack = el('div', 'sdab-stack');
        body.textContent = '';
        add(body, stack);
        if (!s.unlocked && s.locked) { add(stack, lockedPanel(s.locked)); }
        if (s.unlocked && s.warehouse) { add(stack, copyBox(), readingBox()); }
        add(stack, sizeBox());
        if (s.unlocked && !s.warehouse) { add(stack, setupBox()); }
        if (s.unlocked) { add(stack, settingsBox()); }
        if (s.unlocked && s.warehouse && s.can_manage) { add(stack, removeBox()); }
        if (s.copy && s.copy.state === 'running') { keepCopying(); }
    }

    function sizeBox() {
        var sec = section('Size check', 'Free. It only counts: nothing is copied and nothing is sent anywhere.'), out = el('div');
        add(sec, button('sdbi-btn', 'Check my WHMCS', function (btn) {
            act(btn, sec, 'size', {}, function (a) {
                var z = a.size, rate = a.usage ? a.usage.rate_usd_per_1000 : null, table = { title: '', note: '', bar: null,
                    cols: [{ label: 'Time range', num: false }, { label: 'Tickets for the AI to read', num: true }, { label: 'One-time reading, about', num: true }], rows: [] };
                out.textContent = '';
                add(out, facts([['Your WHMCS database', z.total_bytes ? mb(z.total_bytes) + ' in ' + num(z.table_count) + ' tables' : 'Size not shown by this server'],
                    ['The warehouse would hold about', z.copy_bytes ? mb(z.copy_bytes) : 'A small part of it'],
                    ['Email log, left behind', z.email_bytes ? mb(z.email_bytes) : '-']].concat(z.counts.map(function (c) { return [c.label, num(c.rows)]; }))));
                z.ranges.forEach(function (r) { table.rows.push([r.label, r.tickets, rate === null ? 'Price not known yet' : usd(r.tickets * rate / 1000)]); });
                add(out, block(table));
                add(out, el('p', 'sdbi-sec-note', rate === null ? 'Sahdev Cloud did not answer with the reading price.'
                    : 'Reading is priced per ticket the AI reads, not per GB: ' + usd(rate) + ' per 1,000 tickets' + (a.usage.model ? ' on ' + a.usage.model : '') + '. The copy and the dashboards cost nothing to run. You approve the amount before any ticket is read.'));
            });
        }), out);
        return sec;
    }

    function setupBox() {
        var s = state.status, sec = section('Set up the warehouse', 'Three ways to give the copy a home. All three hold the same data.'), ways = el('div', 'sdab-ways');
        var done = function (a) { state.status = a; draw(); };
        var way = function (title, text, input, label, op) {
            var box = add(el('div', 'sdab-way'), el('h4', '', title), el('p', '', text), input);
            add(box, button('sdbi-btn' + (op === 'db_create' ? ' is-main' : ''), label, function (btn) { act(btn, box, op, input ? { name: input.value.trim() } : {}, done); }));
            return box;
        };
        var name = function () { var i = el('input', 'sdbi-input', null, { type: 'text', maxlength: '64', 'aria-label': 'Database name' }); i.value = s.suggest || ''; return i; };
        if (!s.can_manage) { add(sec, el('p', 'sdbi-sec-note', 'Your admin role needs the Manage Settings permission to set this up.')); return sec; }
        add(ways, way('A. Create it for me', 'Sahdev creates a new database next to WHMCS. Works when the WHMCS database user is allowed to create databases, as on most VPS servers.', name(), 'Create the database', 'db_create'),
            way('B. I created one', 'On cPanel: create an empty database, add the WHMCS database user to it with all privileges, then type its name here.', name(), 'Use this database', 'db_connect'),
            way('C. Inside the WHMCS database', 'No second database. The warehouse keeps its own tables in the WHMCS database, so the WHMCS backup grows by the size of the copy.', null, 'Keep it in WHMCS', 'db_same'));
        return add(sec, ways);
    }

    function copyBox() {
        var s = state.status, c = s.copy || {}, sec = section('The copy', s.warehouse.route === 'own' ? 'In its own database: ' + s.warehouse.name : 'Inside the WHMCS database, in its own tables');
        var text = c.state === 'running' ? (c.first ? 'First copy: ' : 'Refreshing: ') + c.step : (c.state === 'idle' ? 'Complete. New records arrive on every cron run.' : 'Waiting for the first run.');
        var bar = el('div', 'sdbi-progress'), fill = el('i');
        fill.style.width = (c.percent || 0) + '%';
        add(sec, el('p', 'sdbi-sec-note', text, { id: 'sdab-copy-text' }), add(bar, fill));
        var table = { title: '', note: '', bar: 1, cols: [{ label: 'Table', num: false }, { label: 'Records', num: true }], rows: (s.tables || []).map(function (t) { return [t.table.replace(/_/g, ' '), t.rows]; }) };
        var inner = block(table);
        inner.className = '';
        add(sec, inner);
        var row = el('div', 'sdab-row');
        if (c.state !== 'running') {
            add(row, button('sdbi-btn', c.state === 'never' ? 'Start the first copy now' : 'Check for new records now', function (btn) { act(btn, sec, 'copy', {}, function (a) { s.copy = a.copy; s.tables = a.tables; draw(); }); }));
            if (s.can_manage && c.state === 'idle') {
                add(row, button('sdbi-quiet', 'Copy everything again', function (btn) { act(btn, sec, 'recopy', {}, function (a) { s.copy = a.copy; s.tables = a.tables; draw(); }); }));
            }
        }
        return add(sec, row);
    }
    /** While a copy runs and this tab is open, each call does a few seconds of it. */
    function keepCopying() {
        if (state.copyTimer) { return; }
        state.copyTimer = window.setTimeout(function () {
            api('copy', {}).then(function (a) {
                state.copyTimer = null;
                state.status.copy = a.copy;
                state.status.tables = a.tables;
                if (state.tab === 'overview') { draw(); }
            }).catch(function () { state.copyTimer = null; });
        }, 1500);
    }

    function readingBox() {
        var s = state.status, r = s.reading || {}, sec = section('Tickets read by AI', 'The AI reads each ticket once and keeps a short note: the problem, the cause, the fix. Ask anything and Content drafts work from these notes.');
        var out = el('div');
        add(sec, facts([['Tickets read', num(r.read)], ['At Sahdev Cloud now', num(r.at_cloud)], ['Could not be read', num(r.failed)],
            ['Approved so far', usd(r.approved_usd)], ['Charged so far', r.spent_usd === null || r.spent_usd === undefined ? 'Not known' : usd(r.spent_usd)]]));
        if (r.paused) { add(sec, el('div', 'sdbi-notice is-warn-line', 'Reading is paused: ' + r.paused)); }
        if (!s.can_manage) { return sec; }
        add(sec, button('sdbi-btn', 'Get a price for the tickets waiting', function (btn) {
            act(btn, sec, 'quote', {}, function (q) {
                out.textContent = '';
                if (!q.tickets) { add(out, el('p', 'sdbi-sec-note', 'No ticket is waiting to be read. A ticket is read when it is closed or 3 days quiet.')); return; }
                add(out, el('p', 'sdbi-sec-note', num(q.tickets) + ' tickets are waiting. At ' + usd(q.rate_usd_per_1000) + ' per 1,000 tickets' + (q.model ? ' on ' + q.model : '') + ' that is about ' + usd(q.usd)
                    + '. The real charge is by what each ticket needs; reading stops at the amount you approve, and goes on when you approve more.'));
                var amount = el('input', 'sdbi-input', null, { type: 'number', min: '0.01', step: '0.01', 'aria-label': 'Amount in USD' });
                amount.value = Math.max(0.01, q.usd).toFixed(2);
                amount.style.flex = '0 0 120px';
                add(out, add(el('div', 'sdab-row'), el('span', '', 'Approve up to $'), amount, button('sdbi-btn is-main', 'Approve and start reading', function (b2) {
                    if (!window.confirm('Approve up to $' + Number(amount.value).toFixed(2) + ' of your Sahdev Cloud balance for reading tickets?')) { return; }
                    act(b2, sec, 'approve', { usd: amount.value }, function (a) { s.reading = a.state; draw(); });
                })));
            });
        }), out);
        return sec;
    }

    function settingsBox() {
        var s = state.status, v = s.settings || {}, sec = section('Settings', ''), form = el('div', 'sdbi-form');
        var range = el('select', 'sdbi-select');
        Object.keys(s.ranges || {}).forEach(function (m) { var o = el('option', '', s.ranges[m], { value: m }); o.selected = String(v.months) === String(m); add(range, o); });
        var check = function (label, on) { var i = el('input', '', null, { type: 'checkbox' }); i.checked = !!on; return [add(el('label', 'sdab-check'), i, el('span', '', label)), i]; };
        var history = check('Also copy the History pack: the activity log, and the email log as date, client and subject (never the email text)', v.history);
        var sql = check('Ask anything may run a read-only query the AI wrote, after Sahdev checked it', v.ask_sql);
        var perDay = el('input', 'sdbi-input', null, { type: 'number', min: '0', max: '500' });
        perDay.value = v.ask_per_day;
        add(form, add(el('div', 'sdbi-field'), el('label', '', 'Time range'), range, el('small', '', 'Applies to tickets, invoices, orders, payments and logs. Clients, services and domains are always copied in full.')),
            add(el('div', 'sdbi-field'), history[0]), add(el('div', 'sdbi-field'), sql[0], el('small', '', 'The AI sees table and column names only, never a record. Off: Ask anything answers from ticket notes only.')),
            add(el('div', 'sdbi-field'), el('label', '', 'Questions a day'), perDay));
        if (s.can_manage) {
            add(form, add(el('div'), button('sdbi-btn', 'Save settings', function (btn) {
                act(btn, sec, 'settings_save', { values: { months: Number(range.value), history: history[1].checked ? 1 : 0, ask_sql: sql[1].checked ? 1 : 0, ask_per_day: Number(perDay.value) } }, function (a) { state.status = a; draw(); });
            })));
        }
        return add(sec, form);
    }

    function removeBox() {
        var sec = section('Remove data', ''), id = el('input', 'sdbi-input', null, { type: 'number', min: '1', placeholder: 'Client ID', 'aria-label': 'Client ID' });
        id.style.flex = '0 0 130px';
        add(sec, add(el('div', 'sdab-row'), id, button('sdbi-btn', 'Remove this client from the warehouse', function (btn) {
            if (!id.value || !window.confirm('Remove client ' + id.value + ' and their tickets, invoices and services from the warehouse? WHMCS itself is not changed.')) { return; }
            act(btn, sec, 'forget_client', { client: id.value }, function (a) { add(sec, el('p', 'sdbi-sec-note', num(a.removed) + ' records removed.')); });
        })), el('p', 'sdbi-sec-note', 'For a client who asked to be forgotten. A client deleted in WHMCS also leaves the warehouse within a week.'));
        add(sec, button('sdbi-quiet sdab-danger', 'Remove the whole warehouse', function (btn) {
            if (!window.confirm('Remove the warehouse? Its tables, the AI notes on tickets and the copy are deleted. WHMCS itself is not changed. Reading the tickets again would cost again.')) { return; }
            act(btn, sec, 'remove', {}, function (a) { state.status = a; draw(); });
        }));
        return sec;
    }

    // ── Dashboards ──────────────────────────────────────────────────────────────────────────
    function dash() {
        loading('Working out the dashboards...');
        api('dash', {}).then(function (a) {
            if (state.tab !== 'dash') { return; }
            body.textContent = '';
            if (a.locked) { add(body, lockedPanel(a.locked)); return; }
            var grid = el('div', 'sdbi-grid');
            add(body, tiles(a.dash.tiles));
            if (!a.dash.blocks.length) { add(body, el('div', 'sdbi-empty', 'Nothing to show yet. The first copy is still running, or the warehouse is empty.')); }
            a.dash.blocks.forEach(function (b) { add(grid, block(b, b.rows.length > 14)); });
            add(body, grid, el('p', 'sdbi-sec-note', 'Every figure is worked out from the warehouse by a query. No figure here comes from AI.'));
        }).catch(failed);
    }

    // ── Ask anything ────────────────────────────────────────────────────────────────────────
    function ask() {
        var s = state.status, input = el('input', 'sdbi-input', null, { type: 'text', maxlength: '300', placeholder: 'Ask about clients, services, invoices, payments or tickets', 'aria-label': 'Your question' });
        var answers = el('div', 'sdab-stack'), chips = el('div', 'sdbi-chips'), top = section('Ask anything', 'Number questions are answered by a query on the warehouse. Why and how questions are answered from the AI\'s notes on your tickets.');
        var send = function (btn) {
            var q = input.value.trim();
            if (q.length < 5) { return; }
            act(btn, top, 'ask', { q: q }, function (a) { state.asked.unshift(a); input.value = ''; show(); });
        };
        var go = button('sdbi-btn is-main', 'Ask', send);
        var show = function () {
            answers.textContent = '';
            state.asked.forEach(function (a) { add(answers, answer(a)); });
        };
        input.addEventListener('keydown', function (e) { if (e.key === 'Enter') { send(go); } });
        (s.examples || []).forEach(function (x) { add(chips, button('sdbi-chip', x, function () { input.value = x; input.focus(); })); });
        body.textContent = '';
        add(body, add(el('div', 'sdab-stack'), add(top, add(el('div', 'sdab-ask'), input, go), el('p', 'sdbi-sec-note', 'Try:'), chips), answers));
        show();
    }
    function answer(a) {
        if (a.locked) { return lockedPanel(a.locked); }
        var sec = section(a.question, a.title || '', true);
        if (a.kind === 'table') {
            if (!a.rows.length) { add(sec, el('div', 'sdbi-empty', 'The query ran and found nothing.')); }
            else {
                var inner = block({ title: '', note: '', bar: null, cols: a.cols.map(function (c, i) { return { label: c, num: typeof a.rows[0][i] === 'number' }; }), rows: a.rows });
                inner.className = '';
                add(sec, inner);
            }
            if (a.more) { add(sec, el('p', 'sdbi-sec-note', 'Only the first 200 rows are shown.')); }
        } else {
            var text = el('div', 'sdab-answer');
            (a.lines || []).forEach(function (l) { add(text, el('p', '', l)); });
            add(sec, text);
            if (a.sources && a.sources.length) {
                var list = el('table', 'sdbi-table'), tb = el('tbody');
                a.sources.forEach(function (c) { add(tb, add(el('tr'), add(el('td', 'is-date'), ticketLink(c.id)), el('td', 'is-date', c.day), el('td', '', c.topic), el('td', '', c.problem))); });
                add(sec, el('p', 'sdbi-sec-note', 'Written from these tickets:'), add(el('div', 'sdbi-scroll'), add(list, tb)));
            }
        }
        if (a.query) { add(sec, add(el('details', 'sdab-how'), el('summary', '', 'How this was worked out'), el('pre', '', a.query))); }
        if (a.model) { add(sec, el('p', 'sdbi-sec-note', (a.kind === 'table' ? 'Query written by ' : 'Worded by ') + a.model + (a.kind === 'table' ? '. The figures come from your warehouse, not from the AI.' : '. Check it against the tickets before you rely on it.'))); }
        return sec;
    }

    // ── Content drafts ──────────────────────────────────────────────────────────────────────
    function content() {
        loading('Looking at what tickets are about...');
        api('topics', {}).then(function (a) {
            if (state.tab !== 'content') { return; }
            body.textContent = '';
            if (a.locked) { add(body, lockedPanel(a.locked)); return; }
            var sec = section('What clients ask about', 'From the AI\'s notes on your tickets. A draft is written from how your staff solved those tickets; read and correct it before you use it.', true);
            var out = el('div', 'sdab-stack');
            if (!a.topics.length) { add(sec, el('div', 'sdbi-empty', 'No ticket has been read yet. Approve the reading on the Overview tab.')); }
            else {
                var table = el('table', 'sdbi-table'), tb = el('tbody');
                add(table, add(el('thead'), add(el('tr'), el('th', '', 'Topic'), el('th', 'is-num', 'Tickets'), el('th', 'is-num', 'Solved'), el('th', '', 'You already have'), el('th', '', 'Draft'))));
                a.topics.forEach(function (t) {
                    var acts = el('td');
                    Object.keys(a.kinds).forEach(function (k) {
                        add(acts, button('sdbi-quiet', a.kinds[k], function (btn) {
                            act(btn, sec, 'draft', { topic: t.topic, as: k }, function (d) { out.textContent = ''; add(out, draftBox(d, a.kinds)); out.scrollIntoView({ behavior: 'smooth', block: 'start' }); });
                        }), document.createTextNode(' '));
                    });
                    add(tb, add(el('tr'), el('td', '', t.topic), el('td', 'is-num', num(t.tickets)), el('td', 'is-num', num(t.solved)),
                        el('td', '', [t.article ? 'Article: ' + t.article : '', t.reply ? 'Reply: ' + t.reply : ''].filter(Boolean).join(' / ') || 'Nothing on this'), acts));
                });
                add(sec, add(el('div', 'sdbi-scroll'), add(table, tb)));
            }
            add(body, add(el('div', 'sdab-stack'), sec, out));
        }).catch(failed);
    }
    function draftBox(d, kinds) {
        var sec = section(kinds[d.as] + ': ' + d.title, 'A first draft. Nothing is saved in WHMCS: copy it to where it belongs.', true), area = el('textarea', 'sdab-draft', null, { 'aria-label': 'Draft text' });
        var from = el('p', 'sdbi-sec-note', 'Written from: ');
        area.value = d.title + '\n\n' + d.body;
        (d.tickets || []).forEach(function (id) { add(from, ticketLink(id), document.createTextNode(' ')); });
        return add(sec, area, add(el('div', 'sdab-row'), button('sdbi-btn', 'Copy the text', function (btn) {
            area.select();
            (navigator.clipboard ? navigator.clipboard.writeText(area.value) : Promise.reject()).catch(function () { document.execCommand('copy'); });
            btn.textContent = 'Copied';
        }), d.model ? el('span', 'sdbi-sec-note', 'Written by ' + d.model) : null), from);
    }

    // ── What-if ─────────────────────────────────────────────────────────────────────────────
    function whatif() {
        var out = el('div', 'sdab-stack'), stack = el('div', 'sdab-stack'), products = el('select', 'sdbi-select');
        add(products, el('option', '', 'All products', { value: '0' }));
        var field = function (label, value, suffix) {
            var i = el('input', 'sdbi-input', null, { type: 'number', min: '0', step: 'any', 'aria-label': label });
            i.value = value;
            return [add(el('div', 'sdbi-control'), el('span', 'sdbi-control-label', label), add(el('div', 'sdbi-control-line'), i, el('span', 'sdbi-control-suffix', suffix))), i];
        };
        var run = function (what, params) {
            return function (btn) {
                act(btn, out, 'sim', { what: what, params: params() }, function (a) {
                    out.textContent = '';
                    if (a.locked) { add(out, lockedPanel(a.locked)); return; }
                    var text = el('div', 'sdbi-text');
                    (a.lines || []).forEach(function (l) { add(text, el('p', '', l)); });
                    add(out, tiles(a.tiles), add(section('What this means', '', true), text));
                    (a.blocks || []).forEach(function (b) { add(out, block(b, true)); });
                    if (products.options.length === 1) { (a.products || []).forEach(function (p) { add(products, el('option', '', p.name + ' (' + num(p.active) + ')', { value: p.id })); }); }
                });
            };
        };
        var form = function (title, note, controls, what, params) {
            var sec = section(title, note, true), bar = el('div', 'sdbi-bar');
            controls.forEach(function (c) { add(bar, c); });
            add(bar, add(el('div', 'sdbi-control is-acts'), button('sdbi-btn is-main', 'Work it out', run(what, params))));
            return add(sec, bar);
        };
        var rise = field('Price rise', 10, '%'), leave = field('Of them leave', 5, '%'), less = field('Fewer services ending', 20, '%'), growth = field('More tickets', 25, '%'), minutes = field('Staff time a reply', 10, 'minutes');
        var product = add(el('div', 'sdbi-control'), el('span', 'sdbi-control-label', 'Product'), add(el('div', 'sdbi-control-line'), products));
        body.textContent = '';
        add(stack, form('A price rise', 'What a rise brings when some clients leave because of it.', [product, rise[0], leave[0]], 'price', function () { return { product: Number(products.value), rise: Number(rise[1].value), leave: Number(leave[1].value) }; }),
            form('Keeping more clients', 'What the next 12 months look like when fewer services end each month.', [less[0]], 'churn', function () { return { less: Number(less[1].value) }; }),
            form('More tickets', 'The staff hours a busier help desk needs.', [growth[0], minutes[0]], 'staff', function () { return { growth: Number(growth[1].value), minutes: Number(minutes[1].value) }; }),
            out, el('p', 'sdbi-sec-note', 'Plain arithmetic on your warehouse, with the figures it started from. Nothing is changed anywhere.'));
        add(body, stack);
        // The product list for the first form.
        api('sim', { what: 'price', params: { product: 0, rise: 0, leave: 0 } }).then(function (a) {
            if (products.options.length === 1) { (a.products || []).forEach(function (p) { add(products, el('option', '', p.name + ' (' + num(p.active) + ')', { value: p.id })); }); }
        }).catch(function () {});
    }

    draw();
})();
