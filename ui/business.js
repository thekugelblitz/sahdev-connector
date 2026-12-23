/* Business reports: the page (lib/BiPage.php). Draws the "report v1" answers of ajax.php action "business":
   tiles, charts, tables, the "Why?" drawer and Money to act on. Every text from the server is set with textContent. */
(function () {
    'use strict';
    var cfg = window.sahdevCloudBusinessConfig || {}, root = document.getElementById('sdbi-root'), Charts = window.SahdevBiCharts;
    if (!root || root.getAttribute('data-ready')) { return; }
    root.setAttribute('data-ready', '1');
    root.textContent = '';

    var saved = {};
    try { saved = JSON.parse(window.localStorage.getItem('sahdevBusiness') || '{}') || {}; } catch (e) { saved = {}; }
    var state = {
        catalog: cfg.catalog || {}, tab: 'overview', view: saved.view || 'actual', currency: saved.currency || 0, period: saved.period || 30,
        inbox: { group: '', state: 'open', page: 1 }, drill: [], refreshing: false,
        // What a person chose on a tab's own controls (6.10.29), kept while the page is open.
        params: {},
    };
    var STATES = { open: 'Open', done: 'Done', dismissed: 'Not a problem', cleared: 'Fixed' };
    var PERIODS = { 30: '30 days', 90: '90 days', 365: '12 months' };

    // ── Small tools ───────────────────────────────────────────────────────────────────────────────────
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
    function button(className, text, onClick, attrs) {
        var node = el('button', className, text, attrs);
        node.type = 'button';
        node.addEventListener('click', onClick);
        return node;
    }
    function api(op, data) {
        var body = new URLSearchParams();
        body.set('action', 'business');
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
    function viewParams() { return { view: state.view, currency: state.currency, period: state.period }; }
    function remember() {
        try { window.localStorage.setItem('sahdevBusiness', JSON.stringify({ view: state.view, currency: state.currency, period: state.period })); } catch (e) { /* private mode */ }
    }
    function when(text) {
        var m = /^(\d{4})-(\d{2})-(\d{2})(?: (\d{2}):(\d{2}))?/.exec(String(text || ''));
        if (!m) { return ''; }
        var months = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
        return parseInt(m[3], 10) + ' ' + months[parseInt(m[2], 10) - 1] + ' ' + m[1] + (m[4] ? ', ' + m[4] + ':' + m[5] : '');
    }
    function link(text, href, className) {
        return el('a', className || 'sdbi-link', text, { href: href, target: '_blank', rel: 'noopener' });
    }
    function fail(holder, error) {
        holder.textContent = '';
        holder.appendChild(el('div', 'sdbi-error', error && error.message ? error.message : 'This did not work. Try again in a minute.', { role: 'alert' }));
    }
    /** A cell of the format: plain text or number, or {d, v, href, tone, links}. */
    function cell(value) {
        if (value === null || value === undefined) { return document.createTextNode(''); }
        if (typeof value !== 'object') { return document.createTextNode(typeof value === 'number' ? value.toLocaleString('en-US') : String(value)); }
        var node = value.href ? link(value.d, value.href) : el('span', '', value.d || '');
        if (value.tone) { node.className += ' is-' + value.tone; }
        if (value.links && value.links.length) {
            value.links.forEach(function (item) { node.appendChild(link(item.d, item.href)); node.appendChild(document.createTextNode(' ')); });
        }
        return node;
    }
    function cellText(value) {
        if (value === null || value === undefined) { return ''; }
        if (typeof value !== 'object') { return String(value); }
        return value.d || (value.links || []).map(function (item) { return item.d; }).join(' ');
    }

    // ── A report: notices, tiles, sections ────────────────────────────────────────────────────────────
    function renderNotices(holder, notices) {
        if (!notices || !notices.length) { return; }
        var box = el('div', 'sdbi-notices');
        notices.forEach(function (notice) { box.appendChild(el('div', 'sdbi-notice' + (notice.tone === 'warn' ? ' is-warn-line' : (notice.tone === 'good' ? ' is-good-line' : '')), notice.text)); });
        holder.appendChild(box);
    }
    function renderTile(tile) {
        var box = el('div', 'sdbi-tile');
        box.appendChild(el('div', 'sdbi-tile-label', tile.label));
        add(box, add(el('div', 'sdbi-tile-value'), cell(tile.value)));
        if (tile.delta) {
            var arrow = tile.delta.dir === 'up' ? '\u2191 ' : (tile.delta.dir === 'down' ? '\u2193 ' : '');
            var delta = el('div', 'sdbi-delta is-' + (tile.delta.tone === 'neutral' ? 'neutral' : tile.delta.tone), arrow + tile.delta.d);
            if (tile.delta.label) { delta.appendChild(el('small', '', tile.delta.label)); }
            box.appendChild(delta);
        }
        if (tile.sub) { box.appendChild(el('div', 'sdbi-tile-sub', tile.sub)); }
        if (tile.why) { box.appendChild(button('sdbi-quiet sdbi-why', 'Why? See what is behind it', function () { openDrill(tile.why, tile.label); })); }
        return box;
    }
    function csv(section) {
        var quote = function (text) { return '"' + String(text).replace(/"/g, '""') + '"'; };
        var lines = [section.columns.map(function (c) { return quote(c.label); }).join(',')];
        section.rows.forEach(function (row) {
            lines.push(section.columns.map(function (c) {
                var value = row[c.key];
                return quote(value !== null && typeof value === 'object' && typeof value.v === 'number' && (c.type === 'money' || c.type === 'number') ? value.v : cellText(value));
            }).join(','));
        });
        var a = el('a', '', '', { href: URL.createObjectURL(new Blob(['\ufeff' + lines.join('\r\n')], { type: 'text/csv' })), download: section.key + '.csv' });
        document.body.appendChild(a);
        a.click();
        a.remove();
    }
    function renderTable(box, section, reload) {
        if (!section.rows.length) { box.appendChild(el('div', 'sdbi-empty', section.empty || 'Nothing to show.')); return; }
        var table = el('table', 'sdbi-table'), head = el('tr');
        section.columns.forEach(function (c) { head.appendChild(el('th', c.type === 'money' || c.type === 'number' || c.type === 'percent' ? 'is-num' : '', c.label, { scope: 'col' })); });
        add(table, add(el('thead'), head));
        var body = el('tbody');
        section.rows.forEach(function (row) {
            var tr = el('tr');
            section.columns.forEach(function (c) {
                var numeric = c.type === 'money' || c.type === 'number' || c.type === 'percent';
                add(tr, add(el('td', numeric ? 'is-num' : (c.type === 'mono' ? 'is-mono' : (c.type === 'date' ? 'is-date' : ''))), cell(row[c.key])));
            });
            body.appendChild(tr);
        });
        table.appendChild(body);
        add(box, add(el('div', 'sdbi-scroll'), table));
        if (section.total > section.per_page && reload) {
            var pages = Math.ceil(section.total / section.per_page), pager = el('div', 'sdbi-pager');
            pager.appendChild(el('span', '', 'Page ' + section.page + ' of ' + pages + ' \u00b7 ' + section.total.toLocaleString('en-US') + ' in all'));
            var prev = button('sdbi-btn is-small', 'Previous', function () { reload(section.page - 1); });
            var next = button('sdbi-btn is-small', 'Next', function () { reload(section.page + 1); });
            prev.disabled = section.page <= 1;
            next.disabled = section.page >= pages;
            add(pager, prev, next);
            box.appendChild(pager);
        }
    }
    function renderSection(section, reload) {
        var box = el('section', 'sdbi-sec' + (section.width === 'full' ? ' is-full' : '')), head = el('div', 'sdbi-sec-head'), tools = el('div', 'sdbi-sec-tools');
        head.appendChild(el('h3', 'sdbi-sec-title', section.title));
        head.appendChild(tools);
        box.appendChild(head);
        if (section.note) { box.appendChild(el('p', 'sdbi-sec-note', section.note)); }
        if (section.kind === 'chart') {
            var holder = el('div', 'sdbi-chart'), asTable = false;
            box.appendChild(holder);
            if (section.chart.type !== 'waterfall') {
                var toggle = button('sdbi-quiet', 'Show as table', function () {
                    asTable = !asTable;
                    toggle.textContent = asTable ? 'Show as chart' : 'Show as table';
                    Charts.draw(holder, section.chart, asTable);
                });
                tools.appendChild(toggle);
            }
            // Drawn once the box is on the page: the chart needs its real width.
            window.requestAnimationFrame(function () { Charts.draw(holder, section.chart, false); });
        } else if (section.kind === 'table') {
            if (section.rows.length) { tools.appendChild(button('sdbi-quiet', 'Download CSV', function () { csv(section); })); }
            renderTable(box, section, reload);
        } else if (section.kind === 'text') {
            var text = el('div', 'sdbi-text');
            (section.lines || []).forEach(function (line) { text.appendChild(el('p', '', line)); });
            box.appendChild(text);
            // Who wrote the lines, when it was not the report itself (AI text says so).
            if (section.by) { box.appendChild(el('p', 'sdbi-by', section.by)); }
        }
        return box;
    }
    /** A report's own choices and buttons (6.10.29). A changed choice asks for the report again with every value. */
    function renderControls(holder, report, key, apply) {
        var controls = report.controls || [], actions = (report.actions || []).filter(function (a) { return a.kind === 'draft'; });
        if (!controls.length && !actions.length) { return; }
        var bar = el('div', 'sdbi-bar'), values = {};
        controls.forEach(function (c) { values[c.key] = c.value; });
        var set = function (name, value) {
            if (String(values[name]) === String(value)) { return; }
            values[name] = value;
            apply(values, name);
        };
        controls.forEach(function (c) {
            var box = el('div', 'sdbi-control'), id = 'sdbi-control-' + c.key, input, go = null;
            if (c.type === 'text') {
                // 6.10.30: one line of free text (the question of "Ask"). It applies on Enter or its button only.
                box.className += ' is-text';
                box.appendChild(el('label', 'sdbi-control-label', c.label, { 'for': id }));
                input = el('input', 'sdbi-input', null, { type: 'text', id: id, value: String(c.value || ''), maxlength: String(c.max || 200), placeholder: c.placeholder || '', autocomplete: 'off', enterkeyhint: 'send' });
                var send = function () { set(c.key, input.value.trim().slice(0, c.max || 200)); };
                input.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); send(); } });
                go = button('sdbi-btn is-main', c.button || 'Apply', send);
            } else if (c.type === 'choice') {
                box.appendChild(el('span', 'sdbi-control-label', c.label));
                input = segmented(c.label, (c.options || []).map(function (o) { return [o.value, o.label]; }), c.value, function (value) { set(c.key, value); });
            } else if (c.type === 'select') {
                box.appendChild(el('label', 'sdbi-control-label', c.label, { 'for': id }));
                input = el('select', 'sdbi-select', null, { id: id });
                (c.options || []).forEach(function (o) { var option = el('option', '', o.label, { value: o.value }); option.selected = String(o.value) === String(c.value); input.appendChild(option); });
                input.addEventListener('change', function () { set(c.key, input.value); });
            } else if (c.type === 'number' || c.type === 'date') {
                box.appendChild(el('label', 'sdbi-control-label', c.label, { 'for': id }));
                input = el('input', 'sdbi-input', null, { type: c.type, id: id, value: String(c.value) });
                ['min', 'max', 'step'].forEach(function (name) { if (typeof c[name] !== 'undefined') { input.setAttribute(name, String(c[name])); } });
                // "change" comes on Enter or on leaving the field, so a half-typed number asks for nothing.
                input.addEventListener('change', function () { if (input.value !== '') { set(c.key, input.value); } });
            } else {
                return;
            }
            input.setAttribute('data-control', c.key);
            var line = add(el('div', 'sdbi-control-line'), input, c.suffix ? el('span', 'sdbi-control-suffix', c.suffix) : null, go);
            add(box, line, c.hint ? el('small', '', c.hint) : null);
            bar.appendChild(box);
        });
        if (actions.length) {
            var acts = el('div', 'sdbi-control is-acts');
            actions.forEach(function (a) { acts.appendChild(button('sdbi-btn is-main', a.label, function () { openDraft({ report: key, params: a.params || {}, label: a.label }); })); });
            bar.appendChild(acts);
        }
        holder.appendChild(bar);
    }
    function renderReport(holder, report, reload, key, apply) {
        holder.textContent = '';
        if (apply) { renderControls(holder, report, key, apply); }
        renderNotices(holder, report.notices);
        // 6.10.30: a section marked "lead" (the answer of "Ask") is read before the numbers.
        var sections = report.sections || [];
        var grid = function (list, more) {
            if (!list.length) { return; }
            var box = el('div', 'sdbi-grid' + more);
            list.forEach(function (section) { box.appendChild(renderSection(section, reload)); });
            holder.appendChild(box);
        };
        grid(sections.filter(function (s) { return s.lead; }), ' is-lead');
        if (report.tiles && report.tiles.length) {
            var tiles = el('div', 'sdbi-tiles');
            report.tiles.forEach(function (tile) { tiles.appendChild(renderTile(tile)); });
            holder.appendChild(tiles);
        }
        grid(sections.filter(function (s) { return !s.lead; }), '');
    }
    function lockedPanel(locked) {
        var panel = el('div', 'sdbi-panel'), list = el('ul');
        panel.appendChild(el('h3', '', locked.title || 'Part of the Business reports add-on'));
        panel.appendChild(el('p', '', locked.text || ''));
        (locked.points || []).forEach(function (point) { list.appendChild(el('li', '', point)); });
        panel.appendChild(list);
        if (cfg.addonsUrl) { panel.appendChild(link('Turn it on in Sahdev Cloud', cfg.addonsUrl, 'sdbi-btn is-main')); }
        return panel;
    }

    // ── The "Why?" drawer: a report behind a number, and the report behind that ───────────────────────
    var drawer = null;
    function closeDrawer() {
        if (!drawer) { return; }
        drawer.back.remove();
        drawer.box.remove();
        if (drawer.from && drawer.from.focus) { drawer.from.focus(); }
        drawer = null;
        state.drill = [];
        document.removeEventListener('keydown', drawerKeys);
    }
    function drawerKeys(e) { if (e.key === 'Escape') { closeDrawer(); } }
    function openDrawer(title) {
        var from = document.activeElement;
        if (drawer) { drawer.back.remove(); drawer.box.remove(); from = drawer.from; }
        var back = el('div', 'sdbi-drawer-back'), box = el('div', 'sdbi-drawer', null, { role: 'dialog', 'aria-modal': 'true', 'aria-label': title });
        var head = el('div', 'sdbi-drawer-head'), body = el('div', 'sdbi-drawer-body');
        var close = button('sdbi-btn is-small', 'Close', closeDrawer);
        add(head, el('h3', 'sdbi-drawer-title', title), close);
        add(box, head, body);
        back.addEventListener('click', closeDrawer);
        add(root, back, box);
        document.addEventListener('keydown', drawerKeys);
        close.focus();
        drawer = { back: back, box: box, body: body, from: from };
        return body;
    }
    function openDrill(why, label) {
        state.drill.push({ why: why, label: label });
        var body = openDrawer(label || 'Details');
        var load = function (page) {
            var params = {};
            Object.keys(why.params || {}).forEach(function (key) { params[key] = why.params[key]; });
            if (page) { params.page = page; }
            body.className = 'sdbi-drawer-body sdbi-body is-loading';
            var request = viewParams();
            request.key = why.key;
            request.params = params;
            api('report', request).then(function (answer) {
                body.className = 'sdbi-drawer-body';
                if (answer.locked) { body.textContent = ''; body.appendChild(lockedPanel(answer.locked)); return; }
                renderReport(body, answer.report, load);
                var title = drawer && drawer.box.querySelector('.sdbi-drawer-title');
                if (title) { title.textContent = answer.report.title; }
            }).catch(function (error) { body.className = 'sdbi-drawer-body'; fail(body, error); });
        };
        load(0);
    }

    // ── Money to act on ───────────────────────────────────────────────────────────────────────────────
    function tabNow() { return (state.catalog.tabs || []).filter(function (t) { return t.key === state.tab; })[0] || {}; }
    function copyText(text, node) {
        var done = function () { var old = node.textContent; node.textContent = 'Copied'; window.setTimeout(function () { node.textContent = old; }, 1600); };
        if (navigator.clipboard && navigator.clipboard.writeText) { navigator.clipboard.writeText(text).then(done, function () {}); return; }
        var area = el('textarea');
        area.value = text;
        document.body.appendChild(area);
        area.select();
        try { document.execCommand('copy'); done(); } catch (e) { /* the text stays selectable in the dialog */ }
        area.remove();
    }
    /** A message for one finding, or for a report's own button (6.10.29: the price notice), written by AI.
        Staff read it, change it and copy it: nothing is sent from here. */
    function openDraft(item) {
        var body = openDrawer(item.report ? item.label : 'Message for ' + (item.client ? item.client.d : 'the client'));
        var write = function () {
            body.textContent = '';
            body.appendChild(el('div', 'sdbi-empty', item.report ? 'Writing the message\u2026' : 'Writing a message from this finding\u2026'));
            api('draft', item.report ? { report: item.report, params: item.params } : { id: item.id }).then(function (answer) {
                var d = answer.draft, form = el('div', 'sdbi-form sdbi-draft');
                body.textContent = '';
                if (d.note) { renderNotices(body, [{ tone: 'warn', text: d.note }]); }
                var subject = el('input', 'sdbi-input', null, { type: 'text', id: 'sdbi-draft-subject', value: d.subject || '' });
                var text = el('textarea', 'sdbi-input', null, { id: 'sdbi-draft-body', rows: '14' });
                text.value = d.body || '';
                var copySubject = button('sdbi-btn is-small', 'Copy subject', function () { copyText(subject.value, copySubject); });
                var copyBody = button('sdbi-btn is-main', 'Copy message', function () { copyText(text.value, copyBody); });
                add(form, add(el('div', 'sdbi-field'), el('label', '', 'Subject', { 'for': 'sdbi-draft-subject' }), subject),
                    add(el('div', 'sdbi-field'), el('label', '', 'Message', { 'for': 'sdbi-draft-body' }), text),
                    add(el('div', 'sdbi-draft-acts'), copyBody, copySubject, button('sdbi-btn is-small', 'Write another', write)));
                body.appendChild(form);
                if (d.hint) { body.appendChild(el('p', 'sdbi-sec-note sdbi-draft-hint', d.hint)); }
                body.appendChild(el('p', 'sdbi-by', 'Nothing is sent. Read it, change what you want, then copy it into your own email or ticket.'
                    + (d.model ? ' Written by AI (' + d.model + ').' : ' Written by AI.')));
            }).catch(function (error) {
                body.textContent = '';
                fail(body, error);
                body.appendChild(button('sdbi-btn', 'Try again', write));
            });
        };
        write();
    }
    function summaryTile(label, value, sub) {
        var box = el('div', 'sdbi-tile');
        box.appendChild(el('div', 'sdbi-tile-label', label));
        add(box, add(el('div', 'sdbi-tile-value'), typeof value === 'string' ? document.createTextNode(value) : cell(value)));
        if (sub) { box.appendChild(el('div', 'sdbi-tile-sub', sub)); }
        return box;
    }
    function setFinding(item, next, note, card) {
        card.style.opacity = '.5';
        api('finding_set', { id: item.id, state: next, note: note || '' }).then(function () {
            loadInbox();
            loadCatalog();
            if (window.SahdevNotify && window.SahdevNotify.success) { window.SahdevNotify.success(next === 'open' ? 'Opened again.' : 'Saved.'); }
        }).catch(function (error) {
            card.style.opacity = '';
            if (window.SahdevNotify && window.SahdevNotify.error) { window.SahdevNotify.error(error.message); } else { window.alert(error.message); }
        });
    }
    function renderFinding(item) {
        var card = el('article', 'sdbi-finding'), top = el('div'), body = el('div', 'sdbi-finding-body');
        top.appendChild(el('div', 'sdbi-finding-kind', item.title));
        var title = el('h3', 'sdbi-finding-title');
        if (item.client) { add(title, cell(item.client), document.createTextNode(' \u00b7 ')); }
        title.appendChild(document.createTextNode(item.subject));
        top.appendChild(title);
        card.appendChild(top);
        var amount = el('div', 'sdbi-finding-amount');
        if (item.amount && item.amount.per) {
            amount.appendChild(el('b', '', item.amount.d));
            amount.appendChild(el('span', '', item.amount.per === 'month' ? 'a month' : 'one time'));
        }
        card.appendChild(amount);
        if (item.reasons && item.reasons.length) {
            var reasons = el('ul', 'sdbi-reasons');
            item.reasons.forEach(function (reason) { reasons.appendChild(el('li', '', reason)); });
            body.appendChild(reasons);
        }
        // What became of it, measured later ("Renewed: $120.00 kept"): takes the place of the next step.
        if (item.outcome) { body.appendChild(el('div', 'sdbi-outcome' + (item.outcome.tone ? ' is-' + item.outcome.tone : ''), item.outcome.d)); }
        else if (item.next) { add(body, add(el('div', 'sdbi-next'), el('b', '', 'Next step: '), document.createTextNode(item.next))); }
        var foot = el('div', 'sdbi-finding-foot'), links = el('div', 'sdbi-finding-links'), acts = el('div', 'sdbi-finding-acts');
        (item.links || []).forEach(function (l) { links.appendChild(link(l.label, l.href, 'sdbi-btn is-small')); });
        if (item.why) { links.appendChild(button('sdbi-btn is-small', 'See the services', function () { openDrill(item.why, item.subject); })); }
        var seen = 'First seen ' + when(item.first_seen);
        if (item.state !== 'open') { seen = STATES[item.state] + (item.by ? ' by ' + item.by : '') + (item.note ? ': ' + item.note : '') + ' \u00b7 ' + seen; }
        links.appendChild(el('span', 'sdbi-finding-meta', seen));
        if (item.draft) { acts.appendChild(button('sdbi-btn is-small is-main', 'Draft a message', function () { openDraft(item); })); }
        if (item.can_set && item.state === 'open') {
            var ask = function (next, label) {
                var old = card.querySelector('.sdbi-noteform');
                if (old) { old.remove(); }
                var form = el('form', 'sdbi-noteform'), input = el('input', 'sdbi-input', null, { type: 'text', maxlength: '500', placeholder: 'Add a note for the team (optional)', 'aria-label': 'Note' });
                var save = el('button', 'sdbi-btn is-main', label, { type: 'submit' });
                add(form, input, save, button('sdbi-btn', 'Cancel', function () { form.remove(); }));
                form.addEventListener('submit', function (e) { e.preventDefault(); setFinding(item, next, input.value, card); });
                card.appendChild(form);
                input.focus();
            };
            acts.appendChild(button('sdbi-btn is-small', 'Done', function () { ask('done', 'Mark as done'); }));
            acts.appendChild(button('sdbi-btn is-small', 'Not a problem', function () { ask('dismissed', 'Not a problem'); }));
        } else if (item.can_set) {
            acts.appendChild(button('sdbi-btn is-small', 'Open again', function () { setFinding(item, 'open', '', card); }));
        }
        add(foot, links, acts);
        body.appendChild(foot);
        card.appendChild(body);
        return card;
    }
    function renderInbox(holder, data) {
        holder.textContent = '';
        var s = data.summary, sum = el('div', 'sdbi-sum'), people = data.scope === 'clients', words = s.labels || {};
        sum.appendChild(summaryTile(words.open || 'Open', String(s.open), s.checked_at ? 'Checked ' + when(s.checked_at) : 'Not checked yet'));
        sum.appendChild(summaryTile(words.monthly || 'Every month', s.monthly, words.monthly_sub || 'what the open findings cost or could bring'));
        sum.appendChild(summaryTile(words.once || 'One time', s.once, words.once_sub || 'money to collect, return or correct'));
        sum.appendChild(summaryTile((people ? 'Closed in ' : 'Fixed in ') + s.fixed.days + ' days', String(s.fixed.count),
            s.fixed.count ? s.fixed.monthly.d + ' a month and ' + s.fixed.once.d + ' one time' : (people ? 'renewed, left or no longer at risk' : 'findings that no longer show up')));
        holder.appendChild(sum);

        var filters = el('div', 'sdbi-filters'), chips = el('div', 'sdbi-chips'), total = 0;
        data.groups.forEach(function (g) { total += g.open; });
        var chip = function (key, label, count) {
            var node = button('sdbi-chip', label, function () { state.inbox.group = key; state.inbox.page = 1; loadInbox(); }, { 'aria-pressed': String(state.inbox.group === key) });
            node.appendChild(el('small', '', String(count)));
            return node;
        };
        chips.appendChild(chip('', 'All', total));
        data.groups.forEach(function (g) { chips.appendChild(chip(g.key, g.title, g.open)); });
        var pick = el('select', 'sdbi-select', null, { 'aria-label': 'Which findings' });
        Object.keys(STATES).forEach(function (key) { var o = el('option', '', STATES[key], { value: key }); o.selected = key === state.inbox.state; pick.appendChild(o); });
        pick.addEventListener('change', function () { state.inbox.state = pick.value; state.inbox.page = 1; loadInbox(); });
        add(filters, chips, pick);
        holder.appendChild(filters);
        renderNotices(holder, (data.notes || []).map(function (text) { return { tone: 'info', text: text }; }));

        if (!data.items.length) {
            var empty = { open: s.checked_at ? 'Nothing to act on here. Sahdev checks again every night.' : 'The first check has not run yet. Press Refresh to run it now.',
                done: 'Nothing marked done yet.', dismissed: 'Nothing was marked "Not a problem".',
                cleared: people ? 'Nothing here yet. A renewal moves here once it is paid or lost, a client once the signs are gone.'
                    : 'Nothing fixed yet. A finding moves here by itself when the check no longer finds it.' };
            holder.appendChild(el('div', 'sdbi-empty', empty[data.state] || ''));
            return;
        }
        var list = el('div', 'sdbi-findings');
        data.items.forEach(function (item) { list.appendChild(renderFinding(item)); });
        holder.appendChild(list);
        if (data.total > data.per_page) {
            var pages = Math.ceil(data.total / data.per_page), pager = el('div', 'sdbi-pager');
            pager.appendChild(el('span', '', 'Page ' + data.page + ' of ' + pages + ' \u00b7 ' + data.total.toLocaleString('en-US') + ' in all'));
            var prev = button('sdbi-btn is-small', 'Previous', function () { state.inbox.page = data.page - 1; loadInbox(); });
            var next = button('sdbi-btn is-small', 'Next', function () { state.inbox.page = data.page + 1; loadInbox(); });
            prev.disabled = data.page <= 1;
            next.disabled = data.page >= pages;
            add(pager, prev, next);
            holder.appendChild(pager);
        }
    }

    // ── Settings of the checks ────────────────────────────────────────────────────────────────────────
    var FIELDS = [
        ['lookback_days', 'Look back this many days', 'How far back invoices and payments are checked for mistakes. 30 to 1,095.'],
        ['suspended_days', 'Suspended and unpaid for this many days', 'A suspended service unpaid for longer is listed, so you can end it and free the space.'],
        ['old_price_percent', 'Old price: this many percent under today\'s price', 'A service that pays at least this much less than your price list is counted.'],
        ['followup_days', 'Overdue for this many days with no contact', 'An unpaid invoice this late, with no ticket since, is listed for a follow-up.'],
        ['min_amount', 'Leave out findings under this amount', 'In your main currency. Small amounts are not worth a staff member\'s time.'],
        ['risk_points', 'Client at risk from this many points', 'Each warning sign adds points (an unpaid invoice, a cancel request, many tickets). 20 to 100: lower lists more clients.'],
        ['renewal_days', 'Show yearly renewals this many days ahead', 'Yearly and longer services, addons and all domains that fall due in this time. 7 to 120.'],
        ['winback_min', 'Win back: paid at least this much in all', 'In your main currency. Former clients who paid less are not listed.'],
        ['staff_hour_cost', 'Profit: what an hour of support costs you', 'In your main currency: a staff member\'s pay for one hour. 0 shows support as hours, not money.'],
        ['support_minutes', 'Profit: minutes a staff reply takes', 'Each staff reply on a ticket counts as this many minutes of work. 1 to 120.'],
        ['price_gap_percent', 'Pricing: list a price this many percent off', 'A price in another currency this far from your main price, at today\'s exchange rate. 1 to 50.'],
        ['ask_per_day', 'Ask: questions a day', 'Each question on the Ask tab is two short AI calls, charged like every AI call. 0 switches Ask off. Up to 500.'],
    ];
    var SWITCHES = [
        ['ai', 'Let AI write the brief, sort leaving reasons and draft messages', 'Uses your Sahdev credits like every AI call. Off: the reports still work, with plain lists.'],
        ['ai_names', 'AI may see client names', 'Off: names, email addresses and domains leave as "Client 1" and are put back here. What a client typed in a cancellation request is still sent, with those hidden.'],
        ['brief_email', 'Email the morning brief', 'Once a day, to the admins who get WHMCS\'s system emails.'],
        ['brief_push', 'Send the brief to the staff app', 'Once a day, as a notification to each admin who may see Business reports and has the Sahdev app.'],
    ];
    function openSettings() {
        var body = openDrawer('Settings of the checks');
        body.appendChild(el('div', 'sdbi-empty', 'Loading\u2026'));
        api('settings', {}).then(function (answer) {
            body.textContent = '';
            var form = el('form', 'sdbi-form'), inputs = {}, groups = [];
            FIELDS.forEach(function (field) {
                if (typeof answer.settings[field[0]] === 'undefined') { return; }
                var box = el('div', 'sdbi-field'), id = 'sdbi-set-' + field[0];
                box.appendChild(el('label', '', field[1], { 'for': id }));
                inputs[field[0]] = el('input', 'sdbi-input', null, { type: 'number', min: '0', id: id, value: String(answer.settings[field[0]]) });
                box.appendChild(inputs[field[0]]);
                box.appendChild(el('small', '', field[2]));
                form.appendChild(box);
            });
            if (answer.client_groups.length) {
                var box = el('div', 'sdbi-field'), checks = el('div', 'sdbi-checks');
                box.appendChild(el('label', '', 'Client groups to leave out'));
                answer.client_groups.forEach(function (group) {
                    var label = el('label'), input = el('input', '', null, { type: 'checkbox', value: String(group.id) });
                    input.checked = answer.settings.skip_client_groups.indexOf(group.id) !== -1;
                    groups.push(input);
                    add(label, input, document.createTextNode(group.name));
                    checks.appendChild(label);
                });
                box.appendChild(checks);
                box.appendChild(el('small', '', 'Staff, test or partner accounts whose free or cheap services are meant.'));
                form.appendChild(box);
            }
            var switches = {}, flags = el('div', 'sdbi-field'), list = el('div', 'sdbi-checks is-switches');
            flags.appendChild(el('label', '', 'AI and the brief'));
            SWITCHES.forEach(function (field) {
                // An older connector answer has no such setting: its switch is left out.
                if (typeof answer.settings[field[0]] === 'undefined') { return; }
                var label = el('label'), input = el('input', '', null, { type: 'checkbox' }), words = el('span');
                input.checked = answer.settings[field[0]] === 1;
                switches[field[0]] = input;
                add(words, el('b', '', field[1]), el('small', '', field[2]));
                add(label, input, words);
                list.appendChild(label);
            });
            flags.appendChild(list);
            if (Object.keys(switches).length) { form.appendChild(flags); }
            var save = el('button', 'sdbi-btn is-main', 'Save', { type: 'submit' });
            form.appendChild(add(el('div'), save));
            form.addEventListener('submit', function (e) {
                e.preventDefault();
                var values = { skip_client_groups: groups.filter(function (g) { return g.checked; }).map(function (g) { return parseInt(g.value, 10); }) };
                Object.keys(inputs).forEach(function (key) { values[key] = parseInt(inputs[key].value, 10) || 0; });
                Object.keys(switches).forEach(function (key) { values[key] = switches[key].checked ? 1 : 0; });
                save.disabled = true;
                api('settings_save', { values: values }).then(function () { closeDrawer(); refresh(); }).catch(function (error) { save.disabled = false; fail(body, error); });
            });
            body.appendChild(form);
            body.appendChild(el('p', 'sdbi-sec-note', 'Saving runs the checks again with the new values.'));
        }).catch(function (error) { fail(body, error); });
    }

    // ── Costs (6.10.29): what servers, licences and domains cost. Typed here only, kept in this WHMCS ────
    function openCosts() {
        var body = openDrawer('Your costs');
        body.appendChild(el('div', 'sdbi-empty', 'Loading\u2026'));
        api('costs', {}).then(function (answer) {
            body.textContent = '';
            if (answer.locked) { body.appendChild(lockedPanel(answer.locked)); return; }
            var currencies = state.catalog.currencies || [], form = el('form', 'sdbi-costs'), fields = [], any = false;
            form.appendChild(el('p', 'sdbi-sec-note', 'Enter what you know; leave the rest empty. The Profit tab uses these the moment you save. Nothing here changes WHMCS.'));
            (answer.groups || []).forEach(function (group) {
                if (!group.rows.length) { return; }
                any = true;
                var box = el('fieldset', 'sdbi-cost-group');
                add(box, el('legend', '', group.title), el('p', 'sdbi-sec-note', group.hint));
                group.rows.forEach(function (row, i) {
                    var id = 'sdbi-cost-' + group.key + '-' + i, line = el('div', 'sdbi-cost-row'), name = el('label', 'sdbi-cost-name', null, { 'for': id });
                    add(name, el('b', '', row.label), el('small', '', row.sub + (row.source === 'whmcs' ? ' \u00b7 Monthly Cost from WHMCS' : '')));
                    var amount = el('input', 'sdbi-input', null, { type: 'number', min: '0', step: '0.01', id: id, inputmode: 'decimal', value: row.source ? String(row.amount) : '' });
                    var currency = el('select', 'sdbi-select', null, { 'aria-label': 'Currency of ' + row.label });
                    currencies.forEach(function (c) { var o = el('option', '', c.code, { value: String(c.id) }); o.selected = c.id === row.currency; currency.appendChild(o); });
                    var per;
                    if (group.per === 'choose') {
                        per = el('select', 'sdbi-select', null, { 'aria-label': 'How often ' + row.label + ' is paid' });
                        [[1, 'a month'], [3, 'every 3 months'], [6, 'every 6 months'], [12, 'a year'], [24, 'every 2 years'], [36, 'every 3 years']].forEach(function (p) {
                            var o = el('option', '', p[1], { value: String(p[0]) });
                            o.selected = p[0] === row.months;
                            per.appendChild(o);
                        });
                    }
                    add(line, name, amount, currencies.length > 1 ? currency : null, per || el('span', 'sdbi-cost-per', group.per === 'year' ? 'a year' : 'a month'));
                    box.appendChild(line);
                    fields.push({ row: row, amount: amount, currency: currency, per: per, was: amount.value + '|' + currency.value + '|' + (per ? per.value : '') });
                });
                form.appendChild(box);
            });
            if (!any) { body.appendChild(el('div', 'sdbi-empty', 'There is nothing to set a cost for yet: no server, active service or domain was found.')); return; }
            var save = el('button', 'sdbi-btn is-main', 'Save costs', { type: 'submit' });
            form.appendChild(add(el('div', 'sdbi-cost-save'), save));
            form.addEventListener('submit', function (e) {
                e.preventDefault();
                // Only what was changed is sent: an untouched server keeps following its Monthly Cost in WHMCS.
                var rows = fields.filter(function (f) { return f.was !== f.amount.value + '|' + f.currency.value + '|' + (f.per ? f.per.value : ''); }).map(function (f) {
                    return { scope: f.row.scope, ref: f.row.ref, amount: f.amount.value, currency: parseInt(f.currency.value, 10) || f.row.currency, months: f.per ? parseInt(f.per.value, 10) : f.row.months };
                });
                if (!rows.length) { closeDrawer(); return; }
                save.disabled = true;
                api('costs_save', { rows: rows }).then(function () { closeDrawer(); loadTab(); }).catch(function (error) { save.disabled = false; fail(body, error); });
            });
            body.appendChild(form);
        }).catch(function (error) { body.textContent = ''; fail(body, error); });
    }

    /**
     * 6.10.30: the owner's goals for three Overview numbers and their notes on days. The Overview shows the goals
     * as a table and the notes as marks on its charts.
     */
    function openGoals() {
        var body = openDrawer('Goals and notes');
        body.appendChild(el('div', 'sdbi-empty', 'Loading\u2026'));
        api('goals', {}).then(function (answer) {
            body.textContent = '';
            if (answer.locked) { body.appendChild(lockedPanel(answer.locked)); return; }
            var form = el('form', 'sdbi-costs'), goals = [], notes = [], limits = answer.limits || { notes: 60, note_length: 80 };
            var box = el('fieldset', 'sdbi-cost-group');
            add(box, el('legend', '', 'Goals'), el('p', 'sdbi-sec-note', 'A target for a number of the Overview, in ' + (answer.currency.code || 'your main currency') + ' for money. Leave a target empty for no goal. The day is optional.'));
            (answer.goals || []).forEach(function (goal) {
                var id = 'sdbi-goal-' + goal.metric, line = el('div', 'sdbi-cost-row is-goal'), name = el('label', 'sdbi-cost-name', null, { 'for': id });
                add(name, el('b', '', goal.label), el('small', '', goal.money ? 'in ' + answer.currency.code : 'a count'));
                var target = el('input', 'sdbi-input', null, { type: 'number', min: '0', step: goal.money ? '0.01' : '1', id: id, inputmode: 'decimal', value: goal.target > 0 ? String(goal.target) : '' });
                var by = el('input', 'sdbi-input', null, { type: 'date', value: goal.by || '', 'aria-label': 'Reach ' + goal.label + ' by' });
                add(line, name, target, goal.metric === 'cash' ? el('span', 'sdbi-cost-per', 'every month') : by);
                box.appendChild(line);
                goals.push({ metric: goal.metric, target: target, by: goal.metric === 'cash' ? null : by });
            });
            form.appendChild(box);

            var noteBox = el('fieldset', 'sdbi-cost-group'), list = el('div', 'sdbi-notes');
            add(noteBox, el('legend', '', 'Notes on the charts'), el('p', 'sdbi-sec-note', 'A few words on a day, such as "Price change" or "New data centre". The Overview marks that day on its charts. Incidents are marked by themselves.'));
            var addNote = function (note) {
                var line = el('div', 'sdbi-note-row');
                var day = el('input', 'sdbi-input', null, { type: 'date', value: note.day || '', 'aria-label': 'Day of the note' });
                var text = el('input', 'sdbi-input', null, { type: 'text', value: note.text || '', maxlength: String(limits.note_length), placeholder: 'What happened', 'aria-label': 'Note' });
                var entry = { day: day, text: text, gone: false };
                add(line, day, text, button('sdbi-quiet', 'Remove', function () { entry.gone = true; line.parentNode.removeChild(line); }));
                list.appendChild(line);
                notes.push(entry);
                return text;
            };
            (answer.notes || []).forEach(addNote);
            add(noteBox, list, button('sdbi-btn', 'Add a note', function () {
                if (notes.filter(function (n) { return !n.gone; }).length >= limits.notes) { return; }
                addNote({ day: new Date().toISOString().slice(0, 10), text: '' }).focus();
            }));
            form.appendChild(noteBox);

            var save = el('button', 'sdbi-btn is-main', 'Save', { type: 'submit' });
            form.appendChild(add(el('div', 'sdbi-cost-save'), save));
            form.addEventListener('submit', function (e) {
                e.preventDefault();
                var values = {
                    goals: goals.map(function (g) { return { metric: g.metric, target: parseFloat(g.target.value) || 0, by: g.by ? g.by.value : '' }; }),
                    notes: notes.filter(function (n) { return !n.gone && n.day.value && n.text.value.trim(); }).map(function (n) { return { day: n.day.value, text: n.text.value.trim() }; }),
                };
                save.disabled = true;
                api('goals_save', { values: values }).then(function () { closeDrawer(); loadTab(); }).catch(function (error) { save.disabled = false; fail(body, error); });
            });
            body.appendChild(form);
        }).catch(function (error) { body.textContent = ''; fail(body, error); });
    }

    // ── The page ──────────────────────────────────────────────────────────────────────────────────────
    var main = el('div', 'sdbi-main'), head = el('div', 'sdbi-head'), tabs = el('div', 'sdbi-tabs', null, { role: 'tablist' }), body = el('div', 'sdbi-body');
    add(main, head, tabs, body);
    root.appendChild(main);

    function segmented(label, options, current, onPick) {
        var box = el('div', 'sdbi-seg', null, { role: 'group', 'aria-label': label });
        options.forEach(function (option) {
            box.appendChild(button('', option[1], function () { onPick(option[0]); }, { 'aria-pressed': String(String(option[0]) === String(current)) }));
        });
        return box;
    }
    function renderHead() {
        var c = state.catalog, left = el('div'), controls = el('div', 'sdbi-controls');
        head.textContent = '';
        left.appendChild(el('h2', 'sdbi-title', 'Business'));
        var asOf = el('p', 'sdbi-asof', c.as_of ? 'Numbers from ' + when(c.as_of) + '. ' : 'No numbers yet. ');
        if (!state.refreshing) { asOf.appendChild(button('sdbi-quiet', 'Refresh', refresh)); }
        if (c.can_manage && c.unlocked) {
            add(asOf, document.createTextNode(' \u00b7 '), button('sdbi-quiet', 'Settings', openSettings), document.createTextNode(' \u00b7 '), button('sdbi-quiet', 'Costs', openCosts), document.createTextNode(' \u00b7 '), button('sdbi-quiet', 'Goals and notes', openGoals));
        }
        left.appendChild(asOf);
        head.appendChild(left);
        if ((c.currencies || []).length > 1) {
            controls.appendChild(segmented('How currencies are added up', (c.views || []).map(function (v) { return [v.key, v.label]; }), state.view, function (key) { state.view = key; changed(); }));
            var pick = el('select', 'sdbi-select', null, { 'aria-label': state.view === 'native' ? 'Currency' : 'Show in' });
            c.currencies.forEach(function (cur) { var o = el('option', '', (state.view === 'native' ? '' : 'In ') + cur.code, { value: String(cur.id) }); o.selected = cur.id === currentCurrency(); pick.appendChild(o); });
            pick.addEventListener('change', function () { state.currency = parseInt(pick.value, 10); changed(); });
            controls.appendChild(pick);
        }
        controls.appendChild(segmented('Period', (c.periods || [30, 90, 365]).map(function (p) { return [p, PERIODS[p] || p + ' days']; }), state.period, function (p) { state.period = p; changed(); }));
        head.appendChild(controls);
    }
    function currentCurrency() {
        var list = state.catalog.currencies || [], found = null, base = null;
        list.forEach(function (cur) { if (cur.id === state.currency) { found = cur.id; } if (cur['default']) { base = cur.id; } });
        return found || base || (list[0] ? list[0].id : 0);
    }
    function renderTabs() {
        tabs.textContent = '';
        (state.catalog.tabs || []).forEach(function (tab) {
            var node = button('sdbi-tab', tab.title, function () {
                // Each list has its own groups: a filter of the other one would show nothing.
                if (state.tab !== tab.key) { state.inbox.group = ''; state.inbox.page = 1; }
                state.tab = tab.key;
                renderTabs();
                loadTab();
            }, { role: 'tab', 'aria-selected': String(tab.key === state.tab) });
            if (tab.locked) { node.appendChild(el('i', 'fas fa-lock sdbi-lock', null, { 'aria-hidden': 'true', title: 'Part of the Business reports add-on' })); }
            else if (tab.count) { node.appendChild(el('span', 'sdbi-count', String(tab.count))); }
            tabs.appendChild(node);
        });
    }
    function changed() { remember(); renderHead(); loadTab(); }
    function loadCatalog() {
        return api('catalog', {}).then(function (answer) { state.catalog = answer; renderHead(); renderTabs(); });
    }
    function loadInbox() {
        body.className = 'sdbi-body is-loading';
        var tab = state.tab, request = { scope: tabNow().scope || 'money', group: state.inbox.group, state: state.inbox.state, page: state.inbox.page, per_page: 20, currency: currentCurrency() };
        api('findings', request).then(function (answer) {
            if (state.tab !== tab) { return; }
            body.className = 'sdbi-body';
            if (answer.locked) { body.textContent = ''; body.appendChild(lockedPanel(answer.locked)); return; }
            renderInbox(body, answer);
        }).catch(function (error) { body.className = 'sdbi-body'; fail(body, error); });
    }
    /** @param page a table's page to show; @param focus the control whose change asked for this, to hand the keyboard back to */
    function loadTab(page, focus) {
        var tab = (state.catalog.tabs || []).filter(function (t) { return t.key === state.tab; })[0];
        if (!tab) { return; }
        if (!state.catalog.ready && !state.refreshing) { refresh(); return; }
        if (tab.kind === 'inbox') { loadInbox(); return; }
        body.className = 'sdbi-body is-loading';
        var request = viewParams(), params = {}, chosen = state.params[tab.key] || {};
        Object.keys(chosen).forEach(function (name) { params[name] = chosen[name]; });
        if (page > 1) { params.page = page; }
        request.key = tab.key;
        request.params = params;
        api('report', request).then(function (answer) {
            if (state.tab !== tab.key) { return; }
            body.className = 'sdbi-body';
            if (answer.locked) { body.textContent = ''; body.appendChild(lockedPanel(answer.locked)); return; }
            renderReport(body, answer.report, function (next) { loadTab(next); }, tab.key, function (values, name) { state.params[tab.key] = values; loadTab(1, name); });
            var back = focus && body.querySelector('[data-control="' + focus + '"]');
            if (back) { (back.querySelector('[aria-pressed="true"]') || back).focus(); }
        }).catch(function (error) { if (state.tab === tab.key) { body.className = 'sdbi-body'; fail(body, error); } });
    }
    /** Runs the reading (and with the add-on the checks) now, a part at a time, and shows how far it is. */
    function refresh() {
        if (state.refreshing) { return; }
        state.refreshing = true;
        renderHead();
        var first = !state.catalog.ready, panel = null, bar = null, label = null, tries = 0;
        if (first) {
            panel = el('div', 'sdbi-panel');
            panel.appendChild(el('h3', '', 'Reading your business for the first time'));
            panel.appendChild(el('p', '', 'Sahdev is reading your services, addons and domains. Nothing in WHMCS is changed. From now on it keeps one set of numbers per day, so changes and trends start today.'));
            bar = el('i');
            add(panel, add(el('div', 'sdbi-progress'), bar));
            label = el('p', 'sdbi-sec-note', 'Starting\u2026');
            panel.appendChild(label);
            body.className = 'sdbi-body';
            body.textContent = '';
            body.appendChild(panel);
        }
        var asOf = head.querySelector('.sdbi-asof');
        var step = function () {
            api('refresh', tries === 0 ? { start: 1 } : {}).then(function (answer) {
                tries++;
                if (bar) { bar.style.width = Math.max(6, answer.percent) + '%'; label.textContent = answer.step || 'Finishing\u2026'; }
                else if (asOf) { asOf.textContent = (answer.step || 'Working') + '\u2026 ' + answer.percent + '%'; }
                if (!answer.done && tries < 240) { step(); return; }
                state.refreshing = false;
                loadCatalog().then(loadTab);
            }).catch(function (error) {
                state.refreshing = false;
                renderHead();
                fail(body, error);
            });
        };
        step();
    }

    state.currency = currentCurrency();
    renderHead();
    renderTabs();
    loadTab();
})();
