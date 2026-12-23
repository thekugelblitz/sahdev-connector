/* The Business page (ui/business.js, ui/business-charts.js, ui/business.css; 6.10.24) in a page shaped like a WHMCS admin
 * theme with its own heading, link, button and table colours. The answers are invented "report v1" JSON
 * (docs/saas/contracts/business.md); the numbers themselves are proved by scratch/test_bi.php and test_bi_checks.php.
 * Checked here: tiles, the three chart kinds, tables, the "Why?" drawer, Money to act on with Done and a note, the locked
 * tab, the first run, the settings, what is posted (with the CSRF token), text never becoming HTML, the host theme not
 * winning, and a 375 px screen. SAHDEV_PLAYWRIGHT and SAHDEV_BROWSER_EXECUTABLE as in the other UI tests; SAHDEV_SHOT=<prefix>
 * saves pictures. */
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { chromium } = require(process.env.SAHDEV_PLAYWRIGHT || 'playwright');

const ui = name => fs.readFileSync(path.join(__dirname, '..', 'ui', name), 'utf8');
const money = (v, more) => Object.assign({ d: '$' + v.toFixed(2) + ' USD', v }, more || {});
const catalog = over => Object.assign({
    status: 'success', v: 1, unlocked: true, ready: true, as_of: '2026-01-10 03:10:00', can_manage: true,
    currencies: [{ id: 1, code: 'USD', prefix: '$', suffix: ' USD', default: true }, { id: 2, code: 'INR', prefix: 'Rs.', suffix: ' INR', default: false }],
    views: [{ key: 'actual', label: 'Actual rates' }, { key: 'fixed', label: 'Fixed rate' }, { key: 'native', label: 'Per currency' }],
    periods: [30, 90, 365],
    tabs: [{ key: 'overview', title: 'Overview', kind: 'report', locked: false }, { key: 'inbox', title: 'Money to act on', kind: 'inbox', locked: false, count: 2 },
        { key: 'team', title: 'Support and Sahdev', kind: 'report', locked: false }],
}, over || {});
const unit = { prefix: '$', suffix: '', decimals: 0 };
const overview = {
    key: 'overview', title: 'Overview', notices: [{ tone: 'info', text: 'Sample <i>notice</i>.' }],
    tiles: [
        { key: 'mrr', label: 'Recurring revenue', value: money(1200), delta: { d: '+10.0%', dir: 'up', tone: 'good', label: 'in 30 days' }, sub: 'per month', why: { key: 'mrr_change', params: {} } },
        { key: 'lost', label: 'Clients lost', value: { d: '1', v: 1, tone: 'bad' }, sub: 'in 30 days' },
        { key: 'clients', label: 'Paying clients', value: 79 },
    ],
    sections: [
        { key: 'mrr_trend', kind: 'chart', title: 'Recurring revenue', width: 'half', note: 'One point per day.',
            chart: { type: 'line', unit, x: ['2026-01-06', '2026-01-07', '2026-01-08', '2026-01-09', '2026-01-10'], series: [{ key: 'mrr', name: 'Recurring revenue', values: [1090, 1100, 1150, 1140, 1200] }] } },
        { key: 'movement', kind: 'chart', title: 'What changed', width: 'half',
            chart: { type: 'waterfall', unit, steps: [{ label: '11 Dec 2025', value: 1090, kind: 'total' }, { label: 'New clients', value: 150, kind: 'delta' },
                { label: 'Clients lost', value: -20, kind: 'delta' }, { label: 'Exchange rate', value: -20, kind: 'delta', tone: 'muted' }, { label: 'Now', value: 1200, kind: 'total' }] } },
        { key: 'cash_months', kind: 'chart', title: 'Money in per month', width: 'half',
            chart: { type: 'bars', unit, x: ['2025-11', '2025-12', '2026-01'], series: [{ key: 'cash', name: 'Money in', values: [2100, 2600, 900] }] } },
        { key: 'top_products', kind: 'table', title: 'Top products', width: 'half',
            columns: [{ key: 'product', label: 'Product', type: 'text' }, { key: 'client', label: 'Biggest client', type: 'text' }, { key: 'mrr', label: 'A month', type: 'money' }],
            rows: [{ product: 'Starter <b>plan</b>', client: { d: 'Asha Sample', href: 'clientssummary.php?userid=7' }, mrr: money(420) }, { product: 'Business', client: 'none', mrr: money(780) }] },
        { key: 'how', kind: 'text', title: 'How this is counted', width: 'full', lines: ['Every active service, addon and domain.'] },
    ],
};
const drill = { key: 'mrr_change', title: 'Why recurring revenue changed', notices: [], tiles: [], sections: [
    { key: 'biggest', kind: 'table', title: 'The biggest changes', width: 'full', total: 40, page: 1, per_page: 25,
        columns: [{ key: 'day', label: 'Day', type: 'date' }, { key: 'delta', label: 'Change a month', type: 'money' }],
        rows: [{ day: '9 Jan 2026', delta: money(25, { d: '+$25.00 USD', tone: 'good' }) }] }] };
const finding = (id, state) => ({ id, kind: 'bill_paid_missing', group: 'billing', title: 'Marked Paid, but money is missing', subject: 'Invoice #' + (600 + id),
    client: { d: 'Asha <Sample>', href: 'clientssummary.php?userid=7' }, amount: Object.assign(money(50), { per: 'once' }), reasons: ['The invoice total is $80.00 USD, but only $30.00 USD is recorded on it.'],
    next: 'Find the payment at the gateway and record it.', links: [{ label: 'Open invoice', href: 'invoices.php?action=edit&id=' + (600 + id) }],
    why: id === 2 ? { key: 'old_price', params: { product: 1 } } : null, state, note: state === 'done' ? 'Paid by bank' : '', by: state === 'done' ? 'Demo Admin' : '',
    first_seen: '2026-01-09 03:10:00', can_set: true });
const inbox = state => ({ status: 'success', v: 1, state, page: 1, per_page: 20, total: state === 'open' ? 2 : 1,
    summary: { open: 2, monthly: money(15), once: money(100), fixed: { days: 30, count: 0, monthly: money(0), once: money(0) }, checked_at: '2026-01-10 03:12:00' },
    groups: [{ key: 'server', title: 'Server and billing match', open: 0 }, { key: 'billing', title: 'Billing mistakes', open: 2 }, { key: 'lost', title: 'Lost money', open: 0 }],
    items: state === 'open' ? [finding(1, 'open'), finding(2, 'open')] : [finding(3, 'done')], notes: ['One server could not be read tonight.'] });
const locked = { title: 'Money to act on', text: 'Part of the Business reports add-on.', points: ['Server and billing match'] };

const page = theme => `<!doctype html><html><head><meta charset="utf-8"><style>*{transition:none!important}body{margin:0;font-family:Arial;background:#111}
#contentarea h2,#contentarea h3{color:#c00;font-family:Georgia,serif}#contentarea a{color:#06c}#contentarea button{color:#333;background:#eee}#contentarea table td{color:#333;background:#fff}
</style><style>${ui('admin-theme.css')}</style></head><body><div id="contentarea"><div class="sahdev-ui sdv-workspace" data-sahdev-theme="${theme}"><div class="sdv-workspace-content">
<style>${ui('business.css')}</style><div class="sdbi" id="sdbi-root"></div>
<script>window.sahdevCloudBusinessConfig=${JSON.stringify({ ajaxUrl: 'https://adm.test/ajax', token: 'csrf', catalog: null, addonsUrl: 'https://cloud.test/portal/addons' }).replace('"catalog":null', '"catalog":window.__catalog')};
${ui('business-charts.js')}${ui('business.js')}</script></div></div></div></body></html>`;

async function open(browser, options) {
    const o = Object.assign({ theme: 'dark', width: 1200, catalog: catalog(), answer: () => null }, options);
    const p = await browser.newPage({ viewport: { width: o.width, height: 900 } });
    const posts = [], errors = [];
    p.on('pageerror', e => errors.push(e.message));
    await p.addInitScript(c => { window.__catalog = c; }, o.catalog);
    await p.route('https://adm.test/**', route => {
        const req = route.request();
        if (req.url().endsWith('/page')) { return route.fulfill({ contentType: 'text/html', body: page(o.theme) }); }
        const post = Object.fromEntries(new URLSearchParams(req.postData() || ''));
        posts.push(post);
        const custom = o.answer(post, posts);
        const body = custom || ({
            catalog: catalog(), findings: inbox(post.state || 'open'), finding_set: { status: 'success', v: 1 }, refresh: { status: 'success', v: 1, done: true, percent: 100, step: '' },
            settings: { status: 'success', v: 1, settings: { lookback_days: 365, suspended_days: 60, old_price_percent: 5, followup_days: 7, min_amount: 1, skip_client_groups: [2] }, client_groups: [{ id: 2, name: 'Staff' }] },
            settings_save: { status: 'success', v: 1, settings: {}, client_groups: [] },
        })[post.op] || { status: 'success', v: 1, report: post.key === 'overview' || post.key === 'team' ? overview : drill };
        return route.fulfill({ contentType: 'application/json', body: JSON.stringify(body) });
    });
    await p.goto('https://adm.test/page');
    return { p, posts, errors };
}

(async () => {
    const browser = await chromium.launch({ headless: true, executablePath: process.env.SAHDEV_BROWSER_EXECUTABLE || undefined });
    try {
        // ── Overview on a dark host ──────────────────────────────────────────────────────────────────────────────
        let { p, posts, errors } = await open(browser, {});
        await p.waitForSelector('.sdbi-wf-row');
        assert.equal(posts[0].action, 'business');
        assert.equal(posts[0].token, 'csrf', 'every request carries the CSRF token');
        assert.deepEqual([posts[0].op, posts[0].key, posts[0].view, posts[0].period], ['report', 'overview', 'actual', '30']);
        assert.ok((await p.textContent('.sdbi-asof')).includes('Numbers from 10 Jan 2026, 03:10'));
        assert.equal(await p.locator('.sdbi-tile').count(), 3);
        assert.equal(await p.textContent('.sdbi-tile >> nth=0 >> .sdbi-tile-value'), '$1200.00 USD');
        assert.equal(await p.textContent('.sdbi-tile >> nth=2 >> .sdbi-tile-value'), '79');
        assert.ok((await p.textContent('.sdbi-delta')).includes('+10.0%'));
        assert.equal(await p.textContent('.sdbi-notice'), 'Sample <i>notice</i>.', 'a notice is text, never HTML');
        assert.ok((await p.textContent('.sdbi-table')).includes('Starter <b>plan</b>'), 'a cell is text, never HTML');
        assert.equal(await p.locator('.sdbi-table b').count(), 0);
        assert.equal(await p.getAttribute('.sdbi-table a', 'href'), 'clientssummary.php?userid=7');
        assert.equal(await p.getAttribute('.sdbi-table a', 'rel'), 'noopener');
        // The three chart kinds.
        assert.equal(await p.locator('.c-line').count(), 1);
        assert.equal(await p.locator('.c-bar').count(), 3);
        assert.equal(await p.locator('.sdbi-wf-row').count(), 5);
        assert.equal(await p.locator('.sdbi-wf-bar.is-down').count(), 2, 'both decreases are drawn as decreases');
        assert.equal(await p.locator('.sdbi-wf-bar.is-fx').count(), 1, 'the exchange-rate step has its own colour');
        assert.deepEqual(await p.locator('.sdbi-wf-val').allTextContents(), ['$1,090.00', '+$150.00', '-$20.00', '-$20.00', '$1,200.00']);
        assert.ok((await p.textContent('.sdbi-wf-cap')).includes('not at zero'), 'a cut scale says so');
        const bars = await p.evaluate(() => Array.from(document.querySelectorAll('.sdbi-wf-bar')).map(b => Math.round(b.getBoundingClientRect().width)));
        assert.ok(bars.every(w => w >= 2) && bars[4] > bars[0], 'every step is visible and the closing total is longer than the opening one');
        // The host theme does not win: text colours and the font are Sahdev's.
        const look = await p.evaluate(() => {
            const c = s => getComputedStyle(document.querySelector(s));
            return { title: c('.sdbi-title').color, titleFont: c('.sdbi-title').fontFamily, cell: c('.sdbi-table td').color, cellBg: c('.sdbi-table td').backgroundColor,
                link: c('.sdbi-table a').color, button: c('.sdbi-seg button').color, bar: c('.c-bar').fill, down: c('.sdbi-wf-bar.is-down').backgroundColor };
        });
        assert.notEqual(look.title, 'rgb(204, 0, 0)');
        assert.ok(!/Georgia/.test(look.titleFont), 'headings keep the house font');
        assert.notEqual(look.cell, 'rgb(51, 51, 51)', 'table text is not the host\'s dark grey on a dark surface');
        assert.equal(look.cellBg, 'rgba(0, 0, 0, 0)');
        assert.notEqual(look.link, 'rgb(0, 102, 204)');
        assert.notEqual(look.button, 'rgb(51, 51, 51)');
        assert.deepEqual([look.bar, look.down], ['rgb(51, 140, 237)', 'rgb(235, 98, 99)'], 'blue for the measure, red for a decrease (safe for colour-blind readers)');
        // Keyboard on a chart: the arrow keys read the values.
        await p.focus('.sdbi-chart svg');
        await p.keyboard.press('ArrowLeft');
        assert.equal(await p.textContent('.sdbi-tip b'), '$1,140.00');
        assert.equal(await p.textContent('.sdbi-tip span'), '9 Jan 2026');
        await p.click('text=Show as table');
        assert.ok((await p.textContent('.sdbi-chart .sdbi-table')).includes('10 Jan 2026'), 'a chart can be read as a table');
        if (process.env.SAHDEV_SHOT) { await p.screenshot({ path: process.env.SAHDEV_SHOT + '-overview.png', fullPage: true }); }
        // View, currency and period are sent with the next request.
        await p.click('text=Fixed rate');
        await p.selectOption('.sdbi-controls select', '2');
        await p.click('text=90 days');
        await p.waitForTimeout(100);
        const last = posts[posts.length - 1];
        assert.deepEqual([last.view, last.currency, last.period], ['fixed', '2', '90']);
        // "Why?": a drawer with the report behind the number; Escape closes it and gives the focus back.
        await p.click('.sdbi-why');
        await p.waitForSelector('.sdbi-drawer .sdbi-table');
        const why = posts[posts.length - 1];
        assert.deepEqual([why.op, why.key, why.params], ['report', 'mrr_change', '{}']);
        assert.equal(await p.getAttribute('.sdbi-drawer', 'role'), 'dialog');
        assert.equal(await p.textContent('.sdbi-drawer-title'), 'Why recurring revenue changed');
        assert.ok((await p.textContent('.sdbi-drawer .sdbi-pager')).includes('Page 1 of 2'));
        await p.click('.sdbi-drawer .sdbi-pager >> text=Next');
        await p.waitForTimeout(100);
        assert.equal(posts[posts.length - 1].params, '{"page":2}', 'a long table is paged by asking again');
        await p.keyboard.press('Escape');
        assert.equal(await p.locator('.sdbi-drawer').count(), 0);
        assert.ok(await p.evaluate(() => document.activeElement.classList.contains('sdbi-why')), 'focus returns to the button that opened the drawer');

        // ── Money to act on ──────────────────────────────────────────────────────────────────────────────────────
        await p.click('.sdbi-tab >> nth=1');
        await p.waitForSelector('.sdbi-finding');
        assert.equal(await p.textContent('.sdbi-tab >> nth=1 >> .sdbi-count'), '2');
        assert.equal(await p.locator('.sdbi-finding').count(), 2);
        assert.ok((await p.textContent('.sdbi-finding-title')).includes('Asha <Sample>'), 'a client name is text');
        assert.equal(await p.textContent('.sdbi-finding-amount b'), '$50.00 USD');
        assert.equal(await p.textContent('.sdbi-finding-amount span'), 'one time');
        assert.ok((await p.textContent('.sdbi-next')).startsWith('Next step: Find the payment'));
        assert.ok((await p.textContent('.sdbi-body .sdbi-notice')).includes('could not be read'));
        assert.equal(await p.locator('text=See the services').count(), 1);
        await p.click('.sdbi-finding >> nth=0 >> .sdbi-finding-acts button >> nth=0');
        await p.fill('.sdbi-noteform input', 'Paid by "bank" & checked');
        await p.click('.sdbi-noteform button[type=submit]');
        await p.waitForTimeout(150);
        const set = posts.find(x => x.op === 'finding_set');
        assert.deepEqual([set.id, set.state, set.note, set.token], ['1', 'done', 'Paid by "bank" & checked', 'csrf']);
        assert.ok(posts.slice(posts.indexOf(set)).some(x => x.op === 'catalog'), 'the tab count is read again after a change');
        await p.selectOption('.sdbi-filters select', 'done');
        await p.waitForSelector('text=Open again');
        assert.ok((await p.textContent('.sdbi-finding-meta')).includes('Done by Demo Admin: Paid by bank'));
        await p.click('text=Open again');
        await p.waitForTimeout(150);
        assert.deepEqual(posts.filter(x => x.op === 'finding_set').map(x => x.state), ['done', 'open']);
        if (process.env.SAHDEV_SHOT) { await p.screenshot({ path: process.env.SAHDEV_SHOT + '-inbox.png', fullPage: true }); }
        // Settings of the checks.
        await p.click('.sdbi-asof >> text=Settings');
        await p.waitForSelector('.sdbi-form');
        assert.equal(await p.inputValue('#sdbi-set-suspended_days'), '60');
        assert.ok(await p.isChecked('.sdbi-checks input'));
        await p.fill('#sdbi-set-min_amount', '5');
        await p.click('.sdbi-form button[type=submit]');
        await p.waitForTimeout(200);
        const saved = JSON.parse(posts.find(x => x.op === 'settings_save').values);
        assert.deepEqual([saved.min_amount, saved.suspended_days, saved.skip_client_groups], [5, 60, [2]]);
        assert.ok(posts.some(x => x.op === 'refresh' && x.start === '1'), 'saving runs the checks again');
        assert.deepEqual(errors, []);
        await p.close();

        // ── Without the add-on: the tab says what it holds and where to turn it on ───────────────────────────────
        const off = catalog({ unlocked: false, can_manage: false });
        off.tabs[1] = { key: 'inbox', title: 'Money to act on', kind: 'inbox', locked: true };
        ({ p, posts, errors } = await open(browser, { theme: 'white', catalog: off, answer: post => (post.op === 'findings' ? { status: 'success', v: 1, locked } : (post.op === 'catalog' ? off : null)) }));
        await p.waitForSelector('.sdbi-wf-row');
        assert.equal(await p.locator('.sdbi-asof >> text=Settings').count(), 0);
        assert.equal(await p.locator('.sdbi-tab .sdbi-lock').count(), 1);
        await p.click('.sdbi-tab >> nth=1');
        await p.waitForSelector('.sdbi-panel');
        assert.equal(await p.getAttribute('.sdbi-panel a', 'href'), 'https://cloud.test/portal/addons');
        assert.equal(await p.evaluate(() => getComputedStyle(document.querySelector('.sdbi-panel a')).color), 'rgb(255, 255, 255)', 'the button to Sahdev Cloud is white on orange');
        await p.click('.sdbi-tab >> nth=0');
        await p.waitForSelector('.c-bar');
        assert.equal(await p.evaluate(() => getComputedStyle(document.querySelector('.c-bar')).fill), 'rgb(37, 125, 224)', 'the white theme has its own chart blue');
        assert.deepEqual(errors, []);
        await p.close();

        // ── Before the first run: the page starts it, shows how far it is, then shows the numbers ────────────────
        let asked = 0;
        ({ p, posts, errors } = await open(browser, { catalog: catalog({ ready: false, as_of: null }), answer: post => {
            if (post.op !== 'refresh') { return null; }
            asked++;
            return asked < 3 ? { status: 'success', v: 1, done: false, percent: 40 * asked, step: 'Reading services' } : { status: 'success', v: 1, done: true, percent: 100, step: '' };
        } }));
        await p.waitForSelector('.sdbi-wf-row');
        const refreshes = posts.filter(x => x.op === 'refresh');
        assert.equal(refreshes.length, 3);
        assert.deepEqual(refreshes.map(x => x.start || ''), ['1', '', ''], 'only the first call starts a run; the others continue it');
        assert.ok(posts.findIndex(x => x.op === 'report') > posts.indexOf(refreshes[2]), 'no report is asked for before the first run is done');
        assert.deepEqual(errors, []);
        await p.close();

        // ── 6.10.26: Clients to act on, a message draft, what became of a renewal, AI text and its switches ──────
        const r2 = catalog();
        r2.tabs = [r2.tabs[0], { key: 'brief', title: 'Today', kind: 'report', locked: false }, r2.tabs[1],
            { key: 'clients', title: 'Clients to act on', kind: 'inbox', scope: 'clients', locked: false, count: 1 }, r2.tabs[2]];
        const person = Object.assign(finding(9, 'open'), { kind: 'risk_client', group: 'risk', title: 'May leave soon', subject: 'Risk 75 of 100', draft: true, outcome: null });
        const renewed = Object.assign(finding(10, 'cleared'), { kind: 'renew_due', group: 'renewal', title: 'Yearly renewal coming up', draft: false, can_set: false,
            outcome: { d: 'Renewed: $120.00 USD kept', tone: 'good' } });
        const people = state => Object.assign(inbox(state), { scope: 'clients', total: 1, notes: [], items: [state === 'open' ? person : renewed],
            groups: [{ key: 'risk', title: 'Clients at risk', open: 1 }, { key: 'renewal', title: 'Renewals to look after', open: 0 }],
            summary: Object.assign(inbox(state).summary, { labels: { once_sub: 'renewals that are coming up' } }) });
        // Text against what is really behind it, as a reader sees it.
        const contrast = (page, selector) => page.evaluate(sel => {
            const rgb = c => (c.match(/[\d.]+/g) || []).map(Number);
            const lum = c => { const [r, g, b] = c.slice(0, 3).map(v => { v /= 255; return v <= 0.03928 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4); }); return 0.2126 * r + 0.7152 * g + 0.0722 * b; };
            const node = document.querySelector(sel);
            let back = null;
            for (let n = node; n && !back; n = n.parentElement) { const c = rgb(getComputedStyle(n).backgroundColor); if (c.length === 3 || c[3] > 0.99) { back = c; } }
            const a = lum(rgb(getComputedStyle(node).color)), b = lum(back || [255, 255, 255]);
            return (Math.max(a, b) + 0.05) / (Math.min(a, b) + 0.05);
        }, selector);
        for (const theme of ['dark', 'white', 'black']) {
            let drafts = 0;
            ({ p, posts, errors } = await open(browser, { theme, catalog: r2, answer: post => {
                if (post.op === 'catalog') { return r2; }
                if (post.op === 'findings') { return post.scope === 'clients' ? people(post.state || 'open') : null; }
                if (post.op === 'report' && post.key === 'brief') {
                    return { status: 'success', v: 1, report: { key: 'brief', title: 'Today', notices: [], tiles: [], sections: [
                        { key: 'today', kind: 'text', title: 'Today', width: 'full', lines: ['Call <b>Asha</b> first.'], by: 'Written by AI (Test model) from the numbers below.' }] } };
                }
                if (post.op === 'draft') {
                    drafts++;
                    return drafts === 1 ? { status: 'error', code: 'ai_unavailable', message: 'Your Sahdev credits have run out.' }
                        : { status: 'success', v: 1, draft: { subject: 'A quick note', body: 'Hello Asha <Sample>,\n\nWe can offer 20% off.', model: 'Test model', note: 'Check these figures before you send: 20.' } };
                }
                if (post.op === 'settings') {
                    return { status: 'success', v: 1, client_groups: [], settings: { lookback_days: 365, suspended_days: 60, old_price_percent: 5, followup_days: 7, min_amount: 1,
                        skip_client_groups: [], risk_points: 40, renewal_days: 45, winback_min: 100, ai: 1, ai_names: 0, brief_email: 0 } };
                }
                return null;
            } }));
            await p.waitForSelector('.sdbi-wf-row');
            await p.click('.sdbi-tab:has-text("Money to act on")');
            await p.waitForSelector('.sdbi-finding');
            assert.equal(posts.filter(x => x.op === 'findings').pop().scope, 'money');
            assert.equal(await p.locator('text=Draft a message').count(), 0, 'no draft for a money finding');
            await p.click('.sdbi-chip:has-text("Billing mistakes")');
            await p.waitForSelector('.sdbi-chip[aria-pressed="true"]:has-text("Billing mistakes")');
            await p.click('.sdbi-tab:has-text("Clients to act on")');
            await p.waitForSelector('text=May leave soon');
            const asked = posts.filter(x => x.op === 'findings').pop();
            assert.deepEqual([asked.scope, asked.group], ['clients', ''], 'the other list is asked for by its scope, without the first list\'s filter');
            assert.ok((await p.textContent('.sdbi-sum')).includes('renewals that are coming up'), 'the list names its own tiles');
            // A message draft: Sahdev Cloud's refusal is shown, a second try shows the text; nothing is sent.
            await p.click('text=Draft a message');
            await p.waitForSelector('.sdbi-drawer .sdbi-error');
            assert.ok((await p.textContent('.sdbi-drawer .sdbi-error')).includes('credits have run out'));
            await p.click('.sdbi-drawer button:has-text("Try again")');
            await p.waitForSelector('#sdbi-draft-body');
            assert.equal(await p.inputValue('#sdbi-draft-body'), 'Hello Asha <Sample>,\n\nWe can offer 20% off.');
            assert.equal(await p.inputValue('#sdbi-draft-subject'), 'A quick note');
            assert.ok((await p.textContent('.sdbi-drawer .sdbi-notice')).includes('Check these figures'), 'a figure AI may have made up is pointed out');
            assert.ok((await p.textContent('.sdbi-drawer .sdbi-by')).includes('Nothing is sent'));
            assert.equal(await p.getAttribute('.sdbi-drawer', 'aria-label'), 'Message for Asha <Sample>');
            assert.deepEqual(posts.filter(x => x.op === 'draft').map(x => x.id), ['9', '9']);
            for (const sel of ['#sdbi-draft-body', '#sdbi-draft-subject', '.sdbi-drawer .sdbi-by', '.sdbi-draft label', '.sdbi-draft-acts .is-main']) {
                const ratio = await contrast(p, sel);
                assert.ok(ratio >= 4.5, theme + ' theme: ' + sel + ' has contrast ' + ratio.toFixed(2));
            }
            if (process.env.SAHDEV_SHOT) { await p.screenshot({ path: process.env.SAHDEV_SHOT + '-draft-' + theme + '.png' }); }
            await p.keyboard.press('Escape');
            assert.equal(await p.locator('.sdbi-drawer').count(), 0);
            // What became of a renewal takes the place of the next step.
            await p.selectOption('.sdbi-filters select', 'cleared');
            await p.waitForSelector('.sdbi-outcome');
            assert.equal(await p.textContent('.sdbi-outcome'), 'Renewed: $120.00 USD kept');
            assert.equal(await p.locator('.sdbi-next').count(), 0);
            assert.equal(await p.locator('text=Draft a message').count(), 0, 'a closed finding offers no draft');
            assert.ok(await contrast(p, '.sdbi-outcome') >= 4.5, theme + ' theme: the outcome line is readable');
            if (process.env.SAHDEV_SHOT) { await p.screenshot({ path: process.env.SAHDEV_SHOT + '-clients-' + theme + '.png', fullPage: true }); }
            // The brief: AI's lines are shown as text and say who wrote them.
            await p.click('.sdbi-tab:has-text("Today")');
            await p.waitForSelector('.sdbi-sec .sdbi-by');
            assert.equal(await p.textContent('.sdbi-text p'), 'Call <b>Asha</b> first.');
            assert.equal(await p.locator('.sdbi-text b').count(), 0, 'text from AI is never read as HTML');
            assert.ok(await contrast(p, '.sdbi-sec .sdbi-by') >= 4.5, theme + ' theme: the "written by" line is readable');
            // Settings: the new numbers and the three switches.
            await p.click('.sdbi-asof >> text=Settings');
            await p.waitForSelector('#sdbi-set-risk_points');
            assert.equal(await p.locator('.sdbi-checks.is-switches input').count(), 3);
            assert.ok(await p.isChecked('.sdbi-checks.is-switches label:has-text("Let AI write") input'));
            await p.check('.sdbi-checks.is-switches label:has-text("AI may see client names") input');
            await p.fill('#sdbi-set-renewal_days', '30');
            assert.ok(await contrast(p, '.sdbi-checks.is-switches small') >= 4.5, theme + ' theme: the hints of the switches are readable');
            await p.click('.sdbi-form button[type=submit]');
            await p.waitForTimeout(200);
            const kept = JSON.parse(posts.find(x => x.op === 'settings_save').values);
            assert.deepEqual([kept.renewal_days, kept.risk_points, kept.ai, kept.ai_names, kept.brief_email], [30, 40, 1, 1, 0]);
            assert.deepEqual(errors, []);
            await p.close();
        }

        // ── 6.10.29: a report's own controls and button, a paged tab, the price notice and the Costs screen ──────
        const r3 = catalog({ tabs: [{ key: 'overview', title: 'Overview', kind: 'report', locked: false }, { key: 'pricing', title: 'Pricing', kind: 'report', locked: false }] });
        const pricing = post => {
            const params = Object.assign({ show: 'gaps', scope: 'all', percent: 10, from: '2026-02-09' }, JSON.parse(post.params || '{}'));
            return { status: 'success', v: 1, report: { key: 'pricing', title: 'Pricing', notices: [{ tone: 'info', text: 'This is a plan: nothing changes in WHMCS.' }],
                controls: [
                    { key: 'show', label: 'Show', type: 'choice', value: params.show, options: [{ value: 'gaps', label: 'Price gaps' }, { value: 'rise', label: 'Price <b>rise</b>' }] },
                    { key: 'scope', label: 'Applies to', type: 'select', value: params.scope, options: [{ value: 'all', label: 'Every hosting product' }, { value: 'g1', label: 'Group: Shared hosting' }] },
                    { key: 'percent', label: 'Price rise', type: 'number', value: Number(params.percent), min: 1, max: 100, step: 1, suffix: '%' },
                    { key: 'from', label: 'New prices from', type: 'date', value: params.from, hint: 'Each service changes at its first renewal on or after this day.' },
                    { key: 'later', label: 'A kind this page does not know', type: 'slider', value: 1 },
                ],
                actions: [{ kind: 'draft', label: 'Draft the price notice', params: { scope: params.scope, percent: Number(params.percent), from: params.from } }, { kind: 'unknown', label: 'Not drawn' }],
                tiles: [{ key: 'extra', label: 'Extra income a month', value: money(Number(params.percent) * 12), sub: 'once every service has renewed' }],
                sections: [{ key: 'clients', kind: 'table', title: 'Clients it reaches', width: 'full', total: 120, page: Number(params.page || 1), per_page: 50,
                    columns: [{ key: 'client', label: 'Client', type: 'text' }, { key: 'extra', label: 'Extra a month', type: 'money' }],
                    rows: [{ client: 'Asha Sample, page ' + (params.page || 1), extra: money(6) }] }] } };
        };
        const costs = { status: 'success', v: 1, groups: [
            { key: 'server', title: 'Servers', per: 'choose', hint: 'What each server costs you.', rows: [
                { scope: 'server', ref: '1', label: 'alpha <b>one</b>', sub: '4 active accounts', amount: 100, currency: 1, months: 1, source: 'whmcs' },
                { scope: 'server', ref: '2', label: 'beta', sub: '1 active account', amount: 0, currency: 1, months: 1, source: '' }] },
            { key: 'tld', title: 'Domains', per: 'year', hint: 'What you pay the registrar for one year of each ending.', rows: [
                { scope: 'tld', ref: '.com', label: '.com', sub: '12 active domains', amount: 9.5, currency: 1, months: 12, source: 'set' }] },
            { key: 'addon', title: 'Addons', per: 'choose', hint: 'What one active addon costs you.', rows: [] }] };
        const params = post => JSON.parse(post.params);
        for (const theme of ['dark', 'white', 'black']) {
            ({ p, posts, errors } = await open(browser, { theme, catalog: r3, answer: post => {
                if (post.op === 'catalog') { return r3; }
                if (post.op === 'report' && post.key === 'pricing') { return pricing(post); }
                if (post.op === 'draft') {
                    return { status: 'success', v: 1, draft: { subject: 'Our prices from 9 Feb 2026', body: 'Hello {$client_name},\n\nOur prices rise by 15%.', model: 'Test model',
                        hint: '{$client_name} is filled in by WHMCS when you send this as a mass mail. <i>Nothing</i> is sent from here.' } };
                }
                if (post.op === 'costs') { return costs; }
                if (post.op === 'costs_save') { return costs; }
                return null;
            } }));
            await p.waitForSelector('.sdbi-wf-row');
            await p.click('.sdbi-tab:has-text("Pricing")');
            await p.waitForSelector('.sdbi-bar');
            assert.equal(await p.locator('.sdbi-bar .sdbi-control:not(.is-acts)').count(), 4, 'the four known controls are drawn; the unknown kind is not, but its value is kept');
            assert.equal(await p.locator('.sdbi-bar .is-acts button').count(), 1, 'an unknown action is not drawn');
            assert.equal(await p.getAttribute('.sdbi-bar .sdbi-seg button >> nth=0', 'aria-pressed'), 'true');
            assert.equal(await p.locator('.sdbi-bar b').count(), 0, 'a control label is text, never HTML');
            assert.deepEqual(params(posts[posts.length - 1]), {}, 'a tab first asks with no choice of its own');
            // A choice asks again with every value, and the keyboard stays on it.
            await p.click('.sdbi-bar .sdbi-seg button >> nth=1');
            await p.waitForSelector('.sdbi-bar .sdbi-seg button[aria-pressed="true"]:has-text("rise")');
            assert.deepEqual(params(posts[posts.length - 1]), { show: 'rise', scope: 'all', percent: 10, from: '2026-02-09', later: 1 });
            assert.ok(await p.evaluate(() => document.activeElement.getAttribute('aria-pressed') === 'true'), 'focus is back on the choice that was pressed');
            // A number asks once it is typed in full.
            await p.fill('#sdbi-control-percent', '15');
            await p.press('#sdbi-control-percent', 'Enter');
            await p.waitForSelector('.sdbi-tile-value:has-text("$180.00 USD")');
            assert.deepEqual(params(posts[posts.length - 1]), { show: 'rise', scope: 'all', percent: '15', from: '2026-02-09', later: 1 });
            assert.ok(await p.evaluate(() => document.activeElement.id === 'sdbi-control-percent'), 'focus is back on the number');
            await p.selectOption('#sdbi-control-scope', 'g1');
            await p.waitForFunction(() => document.querySelector('#sdbi-control-scope').value === 'g1' && !document.querySelector('.sdbi-body.is-loading'));
            // The table of a tab pages, with the choices kept.
            await p.click('.sdbi-pager button:has-text("Next")');
            await p.waitForSelector('.sdbi-table:has-text("page 2")');
            assert.deepEqual(params(posts[posts.length - 1]), { show: 'rise', scope: 'g1', percent: 15, from: '2026-02-09', later: 1, page: 2 });
            for (const sel of ['.sdbi-control-label', '.sdbi-control small', '.sdbi-control-suffix', '.sdbi-bar .sdbi-seg button[aria-pressed="true"]', '.sdbi-bar .sdbi-seg button[aria-pressed="false"]',
                '#sdbi-control-percent', '#sdbi-control-scope', '.sdbi-bar .is-acts button']) {
                const ratio = await contrast(p, sel);
                assert.ok(ratio >= 4.5, theme + ' theme: ' + sel + ' has contrast ' + ratio.toFixed(2));
            }
            if (process.env.SAHDEV_SHOT) { await p.screenshot({ path: process.env.SAHDEV_SHOT + '-pricing-' + theme + '.png', fullPage: true }); }
            // The report's own button: the notice is asked for with the plan's values, and its hint is text.
            await p.click('text=Draft the price notice');
            await p.waitForSelector('#sdbi-draft-body');
            const asked = posts[posts.length - 1];
            assert.deepEqual([asked.op, asked.report, asked.id], ['draft', 'pricing', undefined]);
            assert.deepEqual(params(asked), { scope: 'g1', percent: 15, from: '2026-02-09' });
            assert.equal(await p.textContent('.sdbi-drawer-title'), 'Draft the price notice');
            assert.ok((await p.inputValue('#sdbi-draft-body')).startsWith('Hello {$client_name},'));
            assert.ok((await p.textContent('.sdbi-draft-hint')).includes('<i>Nothing</i> is sent from here.'), 'the hint is text, never HTML');
            assert.ok(await contrast(p, '.sdbi-draft-hint') >= 4.5, theme + ' theme: the hint of the notice is readable');
            await p.keyboard.press('Escape');
            // Costs: what is typed is sent, what is left alone is not.
            await p.click('.sdbi-asof >> text=Costs');
            await p.waitForSelector('.sdbi-cost-row');
            assert.equal(await p.locator('.sdbi-cost-group').count(), 2, 'a group with nothing in it is left out');
            assert.equal(await p.locator('.sdbi-cost-row').count(), 3);
            assert.ok((await p.textContent('.sdbi-cost-row >> nth=0')).includes('alpha <b>one</b>4 active accounts \u00b7 Monthly Cost from WHMCS'));
            assert.deepEqual([await p.inputValue('#sdbi-cost-server-0'), await p.inputValue('#sdbi-cost-server-1'), await p.inputValue('#sdbi-cost-tld-0')], ['100', '', '9.5']);
            assert.equal(await p.locator('.sdbi-cost-row >> nth=2 >> select').count(), 1, 'a domain cost is always a year: only its currency can be picked');
            for (const sel of ['.sdbi-cost-group legend', '.sdbi-cost-name b', '.sdbi-cost-name small', '.sdbi-cost-per', '.sdbi-cost-group .sdbi-sec-note', '#sdbi-cost-server-0', '.sdbi-cost-save button']) {
                const ratio = await contrast(p, sel);
                assert.ok(ratio >= 4.5, theme + ' theme: ' + sel + ' has contrast ' + ratio.toFixed(2));
            }
            if (process.env.SAHDEV_SHOT) { await p.screenshot({ path: process.env.SAHDEV_SHOT + '-costs-' + theme + '.png' }); }
            await p.fill('#sdbi-cost-server-1', '45.50');
            await p.selectOption('.sdbi-cost-row >> nth=1 >> select >> nth=1', '12');
            const before = posts.length;
            await p.click('.sdbi-cost-save button');
            await p.waitForFunction(() => !document.querySelector('.sdbi-drawer'));
            const sent = posts.slice(before);
            assert.deepEqual(JSON.parse(sent[0].rows), [{ scope: 'server', ref: '2', amount: '45.50', currency: 1, months: 12 }]);
            assert.deepEqual([sent[0].op, sent[0].token], ['costs_save', 'csrf']);
            await p.waitForFunction(n => window.performance.getEntriesByType('resource').length >= 0 && document.querySelector('.sdbi-bar') && !document.querySelector('.sdbi-body.is-loading'), before);
            assert.equal(posts[posts.length - 1].op, 'report', 'the tab is read again with the new costs');
            assert.deepEqual(errors, []);
            await p.close();
        }
        ({ p, posts, errors } = await open(browser, { theme: 'white', width: 375, catalog: r3, answer: post => (post.op === 'catalog' ? r3 : post.op === 'report' && post.key === 'pricing' ? pricing(post) : post.op === 'costs' ? costs : null) }));
        await p.waitForSelector('.sdbi-wf-row');
        await p.click('.sdbi-tab:has-text("Pricing")');
        await p.waitForSelector('.sdbi-bar');
        assert.ok(await p.evaluate(() => document.documentElement.scrollWidth <= 375), 'a tab with controls fits 375 px');
        await p.click('.sdbi-asof >> text=Costs');
        await p.waitForSelector('.sdbi-cost-row');
        assert.ok(await p.evaluate(() => [...document.querySelectorAll('.sdbi-cost-row, .sdbi-cost-row *')].every(n => n.getBoundingClientRect().right <= 375.5)), 'the Costs screen fits 375 px');
        if (process.env.SAHDEV_SHOT) { await p.screenshot({ path: process.env.SAHDEV_SHOT + '-costs-phone.png' }); }
        assert.deepEqual(errors, []);
        await p.close();

        // ── 6.10.30: the question of "Ask", a section read first, notes on a chart, and Goals and notes ──────────
        const r4 = catalog({ tabs: [{ key: 'overview', title: 'Overview', kind: 'report', locked: false }, { key: 'ask', title: 'Ask', kind: 'report', locked: false }] });
        const ask = post => {
            const q = JSON.parse(post.params || '{}').q || '';
            const report = { key: 'ask', title: 'Ask', sections: [{ key: 'examples', kind: 'text', title: 'Ask in your own words', width: 'full', lines: ['How much is overdue?'] }],
                controls: [{ key: 'q', label: 'Your question', type: 'text', value: q, max: 200, placeholder: 'Which clients cost me more than they pay?', button: 'Ask' }] };
            if (q) {
                report.notices = [{ tone: 'info', text: 'Taken from "Overview".' }];
                report.tiles = [{ key: 'mrr', label: 'Recurring revenue', value: money(1200) }];
                report.sections = [
                    { key: 'trend', kind: 'chart', title: 'Recurring revenue', width: 'full', chart: { type: 'line', unit, x: ['2026-12-01', '2026-12-02', '2026-12-03'],
                        series: [{ key: 'mrr', name: 'Recurring revenue', values: [1000, 1100, 1200] }], marks: [{ x: '2026-12-02', label: 'Price <b>change</b>' }, { x: '2025-01-01', label: 'Not on this chart' }] } },
                    { key: 'months', kind: 'chart', title: 'Money in per month', width: 'full', chart: { type: 'bars', unit, x: ['2026-11', '2026-12'], series: [{ key: 'cash', name: 'Money in', values: [900, 700] }],
                        marks: [{ x: '2026-12', label: '2 Dec: Incident: Mail queue stuck' }] } },
                    { key: 'answer', kind: 'text', title: q, width: 'full', lead: true, lines: ['Recurring revenue is $1,200.00 USD.'], by: 'Written by AI (Test model).' }];
            }
            return { status: 'success', v: 1, report };
        };
        const goals = { status: 'success', v: 1, currency: { id: 1, code: 'USD' }, limits: { notes: 60, note_length: 80 },
            goals: [{ metric: 'mrr', label: 'Recurring revenue a <b>month</b>', money: true, target: 1500, by: '2027-06-30' }, { metric: 'cash', label: 'Money in, in one calendar month', money: true, target: 0, by: '' },
                { metric: 'clients', label: 'Paying clients', money: false, target: 90, by: '' }],
            notes: [{ day: '2026-12-02', text: 'Price change' }, { day: '2026-10-14', text: 'New data centre' }] };
        const r4answer = post => (post.op === 'catalog' ? r4 : post.op === 'report' && post.key === 'ask' ? ask(post) : post.op === 'goals' || post.op === 'goals_save' ? goals : null);
        for (const theme of ['dark', 'white', 'black']) {
            ({ p, posts, errors } = await open(browser, { theme, catalog: r4, answer: r4answer }));
            await p.waitForSelector('.sdbi-wf-row');
            await p.click('.sdbi-tab:has-text("Ask")');
            await p.waitForSelector('#sdbi-control-q');
            assert.deepEqual([await p.getAttribute('#sdbi-control-q', 'maxlength'), await p.getAttribute('#sdbi-control-q', 'placeholder'), await p.textContent('.sdbi-control.is-text .sdbi-btn')],
                ['200', 'Which clients cost me more than they pay?', 'Ask']);
            assert.equal(await p.textContent('label[for="sdbi-control-q"]'), 'Your question', 'the field has its label');
            // Typing and leaving the field ask nothing; Enter asks, trimmed.
            let asked = posts.length;
            await p.fill('#sdbi-control-q', '  How is my "recurring" revenue? 50% & more  ');
            await p.focus('.sdbi-control.is-text .sdbi-btn');
            await p.waitForTimeout(150);
            assert.equal(posts.length, asked, 'a half-typed question asks nothing');
            await p.press('#sdbi-control-q', 'Enter');
            await p.waitForSelector('.sdbi-grid.is-lead');
            assert.deepEqual(params(posts[posts.length - 1]), { q: 'How is my "recurring" revenue? 50% & more' });
            assert.ok(await p.evaluate(() => document.activeElement.id === 'sdbi-control-q'), 'focus is back in the question field');
            assert.equal(await p.inputValue('#sdbi-control-q'), 'How is my "recurring" revenue? 50% & more');
            // The answer is read before the numbers.
            assert.ok(await p.evaluate(() => !!(document.querySelector('.sdbi-grid.is-lead').compareDocumentPosition(document.querySelector('.sdbi-tiles')) & Node.DOCUMENT_POSITION_FOLLOWING)), 'the lead section comes before the tiles');
            assert.equal(await p.locator('.sdbi-grid.is-lead .sdbi-sec').count(), 1);
            assert.equal(await p.locator('.sdbi-grid:not(.is-lead) .sdbi-sec').count(), 2, 'the other sections stay under the tiles');
            // Notes on the charts: a dotted line each, listed under the chart as text.
            // A chart draws again once its box has its width: wait for both drawings before counting.
            await p.waitForFunction(() => document.querySelectorAll('.sdbi-marks li').length === 2 && document.querySelectorAll('.c-mark').length === 2);
            await p.waitForTimeout(120);
            assert.equal(await p.locator('.c-mark').count(), 2, 'one mark on each chart; a note for a day that is not on the chart is left out');
            assert.deepEqual(await p.locator('.sdbi-marks li').allTextContents(), ['2 Dec 2026: Price <b>change</b>', 'Dec 2026: 2 Dec: Incident: Mail queue stuck']);
            assert.equal(await p.locator('.sdbi-marks b').count(), 0, 'a note is text, never HTML');
            for (const sel of ['.sdbi-marks li', '.sdbi-grid.is-lead .sdbi-text p', '.sdbi-grid.is-lead .sdbi-by', '#sdbi-control-q', '.sdbi-control.is-text .sdbi-btn', 'label[for="sdbi-control-q"]']) {
                const ratio = await contrast(p, sel);
                assert.ok(ratio >= 4.5, theme + ' theme: ' + sel + ' has contrast ' + ratio.toFixed(2));
            }
            if (process.env.SAHDEV_SHOT) { await p.screenshot({ path: process.env.SAHDEV_SHOT + '-ask-' + theme + '.png', fullPage: true }); }
            // The button asks too; the same text asks nothing again.
            asked = posts.length;
            await p.click('.sdbi-control.is-text .sdbi-btn');
            await p.waitForTimeout(150);
            assert.equal(posts.length, asked, 'the same question is not asked twice');
            await p.fill('#sdbi-control-q', 'How much is overdue?');
            await p.click('.sdbi-control.is-text .sdbi-btn');
            await p.waitForFunction(() => document.querySelector('.sdbi-sec-title, .sdbi-sec h3') && document.querySelector('#sdbi-control-q').value === 'How much is overdue?' && !document.querySelector('.sdbi-body.is-loading'));
            assert.deepEqual(params(posts[posts.length - 1]), { q: 'How much is overdue?' });

            // Goals and notes.
            await p.click('.sdbi-asof >> text=Goals and notes');
            await p.waitForSelector('.sdbi-note-row');
            assert.equal(await p.locator('.sdbi-cost-row.is-goal').count(), 3);
            assert.equal(await p.locator('.sdbi-drawer b >> b').count(), 0, 'a goal\'s name is text, never HTML');
            assert.deepEqual([await p.inputValue('#sdbi-goal-mrr'), await p.inputValue('#sdbi-goal-cash'), await p.inputValue('#sdbi-goal-clients')], ['1500', '', '90']);
            assert.equal(await p.locator('.sdbi-cost-row.is-goal >> nth=1 >> input[type="date"]').count(), 0, 'money in is a goal for every month: it has no day');
            for (const sel of ['.sdbi-cost-row.is-goal .sdbi-cost-name b', '.sdbi-cost-row.is-goal .sdbi-cost-name small', '#sdbi-goal-mrr', '.sdbi-note-row input[type="text"]', '.sdbi-note-row .sdbi-quiet', '.sdbi-notes + .sdbi-btn']) {
                const ratio = await contrast(p, sel);
                assert.ok(ratio >= 4.5, theme + ' theme: ' + sel + ' has contrast ' + ratio.toFixed(2));
            }
            if (process.env.SAHDEV_SHOT) { await p.screenshot({ path: process.env.SAHDEV_SHOT + '-goals-' + theme + '.png' }); }
            await p.fill('#sdbi-goal-cash', '2500.50');
            await p.click('.sdbi-note-row >> nth=1 >> text=Remove');
            await p.click('.sdbi-notes + .sdbi-btn');
            assert.ok(await p.evaluate(() => document.activeElement.getAttribute('aria-label') === 'Note'), 'a new note takes the keyboard');
            await p.keyboard.type('Black Friday "sale" & more');
            await p.click('.sdbi-notes + .sdbi-btn');   // left empty: not sent
            asked = posts.length;
            await p.click('.sdbi-cost-save button');
            await p.waitForFunction(() => !document.querySelector('.sdbi-drawer'));
            const saved = posts.slice(asked)[0];
            assert.deepEqual([saved.op, saved.token], ['goals_save', 'csrf']);
            const values = JSON.parse(saved.values);
            assert.deepEqual(values.goals, [{ metric: 'mrr', target: 1500, by: '2027-06-30' }, { metric: 'cash', target: 2500.5, by: '' }, { metric: 'clients', target: 90, by: '' }]);
            assert.equal(values.notes.length, 2);
            assert.deepEqual([values.notes[0], values.notes[1].text], [{ day: '2026-12-02', text: 'Price change' }, 'Black Friday "sale" & more']);
            assert.deepEqual(errors, []);
            await p.close();
        }
        ({ p, posts, errors } = await open(browser, { theme: 'white', width: 375, catalog: r4, answer: r4answer }));
        await p.waitForSelector('.sdbi-wf-row');
        await p.click('.sdbi-tab:has-text("Ask")');
        await p.waitForSelector('#sdbi-control-q');
        await p.fill('#sdbi-control-q', 'How much is overdue?');
        await p.press('#sdbi-control-q', 'Enter');
        await p.waitForSelector('.sdbi-marks');
        assert.ok(await p.evaluate(() => document.documentElement.scrollWidth <= 375), 'Ask and its answer fit 375 px');
        assert.ok(await p.evaluate(() => { const a = document.querySelector('#sdbi-control-q').getBoundingClientRect(), b = document.querySelector('.sdbi-control.is-text .sdbi-btn').getBoundingClientRect(); return a.width >= 180 && b.right <= 375 && Math.abs(a.top - b.top) < 4; }),
            'the field and its button share a row on a phone');
        await p.click('.sdbi-asof >> text=Goals and notes');
        await p.waitForSelector('.sdbi-note-row');
        assert.ok(await p.evaluate(() => [...document.querySelectorAll('.sdbi-cost-row.is-goal, .sdbi-cost-row.is-goal *, .sdbi-note-row, .sdbi-note-row *')].every(n => n.getBoundingClientRect().right <= 375.5)), 'Goals and notes fits 375 px');
        if (process.env.SAHDEV_SHOT) { await p.screenshot({ path: process.env.SAHDEV_SHOT + '-goals-phone.png' }); }
        assert.deepEqual(errors, []);
        await p.close();

        // ── A phone-wide window: nothing runs off the side ───────────────────────────────────────────────────────
        ({ p, posts, errors } = await open(browser, { theme: 'black', width: 375 }));
        await p.waitForSelector('.sdbi-wf-row');
        assert.ok(await p.evaluate(() => document.documentElement.scrollWidth <= 375), 'the Overview fits 375 px');
        await p.click('.sdbi-tab >> nth=1');
        await p.waitForSelector('.sdbi-finding');
        assert.ok(await p.evaluate(() => document.documentElement.scrollWidth <= 375), 'Money to act on fits 375 px');
        await p.click('text=See the services');
        await p.waitForSelector('.sdbi-drawer .sdbi-table');
        assert.ok(await p.evaluate(() => document.querySelector('.sdbi-drawer').getBoundingClientRect().width <= 375), 'the drawer fits 375 px');
        if (process.env.SAHDEV_SHOT) { await p.screenshot({ path: process.env.SAHDEV_SHOT + '-phone.png' }); }
        assert.deepEqual(errors, []);
        console.log('PASS: Business page UI');
    } finally {
        await browser.close();
    }
})().catch(e => { console.error(e); process.exit(1); });
