/* The WHMCS header widget (pill + incidents and servers popover, 6.9.11) with the real markup from hooks.php, the
 * theme tokens from admin-theme.css and local fixtures, in a top bar shaped like the live Surat Pro admin theme.
 * SAHDEV_PLAYWRIGHT and SAHDEV_BROWSER_EXECUTABLE as in the other UI tests; SAHDEV_SHOT=<file.png> also saves a
 * picture of the top bar and the open popover. */
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { chromium } = require(process.env.SAHDEV_PLAYWRIGHT || 'playwright');
const read = p => fs.readFileSync(path.join(__dirname, '..', p), 'utf8');

// The widget as PHP prints it: the heredoc with its two values filled in.
const hooks = read('hooks.php');
const from = hooks.indexOf('<!-- Sahdev Global Top Header Bar Server Widget -->');
const widget = hooks.slice(from, hooks.indexOf('\nHTML;', from))
    .replace('{$themeAttributes}', ' data-sahdev-theme="dark" data-sahdev-token="csrf"').replace('{$tile}', '<svg width="30" height="30"><rect width="30" height="30" fill="#141210"/></svg>');
assert.ok(!/\{\$/.test(widget), 'every heredoc value is filled in');
const config = '{"ajaxUrl":"https://hdr.test/ajax?module=sahdevcloud","token":"csrf","centerUrl":"addonmodules.php?module=sahdevcloud&action=incidents","serviceId":0,"ticketId":0}';
const topbars = {
    // Surat Pro (live, 2026-12-05): the search box is a child of the actions row; the old widget went inside its form.
    surat: '<header class="pro-topbar"><div class="pro-topbar-actions"><div class="rail-search"><form id="intelliSearchForm"><input name="searchterm" placeholder="Search"></form></div><a class="bell" href="#">Alerts</a></div></header>',
    // Bootstrap navbar themes: a list, so the widget goes in an li.
    list: '<nav id="header"><ul class="nav navbar-nav navbar-right"><li><a href="#">Help</a></li><li><form><input name="q" placeholder="Search"></form></li></ul></nav>',
};
const page = (topbar, cfg = config) => `<!doctype html><html><head><meta charset="utf-8"><style>*{transition:none!important}body{font-family:Arial;margin:0;background:#111}
.pro-topbar{position:fixed;top:0;left:0;right:0;height:84px;display:flex;align-items:center;justify-content:flex-end;padding:0 16px;background:#161616}
.pro-topbar-actions,.navbar-right{display:flex;align-items:center;gap:10px;margin:0;padding:0}.rail-search input{height:34px;width:220px}
body.suratpro button{color:#fff;background:#333}body.suratpro a{color:#5af}
#contentarea{padding:100px 24px}</style>
<style>${read('ui/admin-theme.css')}</style><script>${read('ui/admin-theme.js')}</script>
<style>${read('ui/admin-notify.css')}</style><script>${read('ui/admin-notify.js')}</script>
<style>${read('ui/header-incidents.css')}</style><script>window.sahdevHeaderIncidentsConfig=${cfg};${read('ui/header-incidents.js')}</script></head>
<body class="suratpro">${topbar}${widget}<div id="contentarea"><div class="sdv-workspace sahdev-ui" data-sahdev-theme="dark" id="workspace">page</div></div></body></html>`;

const row = (id, label, status, title, extra = {}) => Object.assign({
    id, number: 'INC-' + id, title, status, label, color: '#c53030', background: 'rgba(229,62,62,.14)', severity: 'High', server_id: 3, server_name: 'Kaiser',
    lead_admin_id: null, lead_name: null, invited: false, tickets: 0, since: '', age: '12 min', needs_you: false, can_join: false, link: 'addonmodules.php?module=sahdevcloud&action=incidents&incident=' + id,
}, extra);
const feed = (permissionAlerts = true) => ({
    can_manage: true,
    counts: { needs_you: 2, open: 2, no_lead: 1, possible: 1, warnings: 1, alerts: 1 },
    needs_you: [row(7, 'Open', 'Active', 'Disk /home full <img src=x onerror=window.hacked=1>', { needs_you: true, can_join: true, tickets: 4 }),
        row(6, 'Needs review', 'Possible', 'More email tickets than usual', { needs_you: true, server_name: '', color: '#975a16', background: 'rgba(214,158,46,.16)' })],
    incidents: [row(7, 'Open', 'Active', 'Disk /home full <img src=x onerror=window.hacked=1>', { needs_you: true, can_join: true, tickets: 4 }),
        row(6, 'Needs review', 'Possible', 'More email tickets than usual', { needs_you: true, server_name: '' }),
        row(5, 'Being handled', 'Investigating', 'MySQL down on Atlas', { server_name: 'Atlas', lead_admin_id: 2, lead_name: 'Neha K', color: '#2b6cb0', background: 'rgba(49,130,206,.14)' })],
    warnings: [{ server_id: 4, server_name: 'Orion', check: 'Memory', value: '93%', level: 'warning', since: '', age: '30 min' }],
    alerts: permissionAlerts ? [{ id: 31, kind: 'opened', title: 'INC-7 opened: Disk /home full', body: 'Disk /home 99% used.', incident_id: 7, server_id: 3, link: 'addonmodules.php?x=1', created_at: '', age: '1 min', seen: false, popup: true },
        { id: 12, kind: 'reminder', title: 'Old reminder', body: '', incident_id: 7, server_id: 3, link: '', created_at: '', age: '2 h', seen: false, popup: false }] : [],
});
const servers = [
    { server_id: 3, server_name: 'Kaiser <b>x</b>', server_host: 'kaiser.example.net', server_load: '1.2', is_monitored: true, is_reachable: true, server_role: 'root', is_context_pinned: true, access_url: 'https://kaiser.example.net:2087', service_outages: [], system_warnings: [] },
    { server_id: 4, server_name: 'Orion', server_host: 'orion.example.net', server_load: '7.9', is_monitored: true, is_reachable: true, server_role: 'reseller', service_outages: [], system_warnings: ['⚠️ Memory 93%'] },
    { server_id: 8, server_name: 'Spare', server_host: 'spare.example.net', server_load: 'N/A', is_monitored: false, is_reachable: true, service_outages: [], system_warnings: [] },
];
const telemetry = f => ({
    status: 'success',
    summary: { total_servers: 3, monitored_servers: 2, reachable_servers: 2, total_outages: 0, total_warnings: 1, active_incidents_count: 2, possible_incidents_count: 1, overall_status: 'critical' },
    servers, active_incidents: [], incident_feed: f,
});

async function open(browser, permission, answer, topbar = 'surat', cfg = config) {
    const p = await browser.newPage({ viewport: { width: 1200, height: 900 } });
    const posts = [], errors = [];
    p.on('pageerror', e => errors.push(e.message));
    await p.addInitScript(perm => {
        window.__notes = [];
        window.Notification = function (title, opts) { window.__notes.push({ title, tag: opts && opts.tag }); };
        window.Notification.permission = perm;
        window.Notification.requestPermission = cb => { window.Notification.permission = 'granted'; if (cb) cb('granted'); return Promise.resolve('granted'); };
    }, permission);
    await p.route('https://hdr.test/**', route => {
        const req = route.request();
        if (req.url().endsWith('/page')) return route.fulfill({ contentType: 'text/html', body: page(topbars[topbar], cfg) });
        const font = /\/ui\/fonts\/([\w.-]+)$/.exec(req.url());
        if (font) return route.fulfill({ path: path.join(__dirname, '..', 'ui', 'fonts', font[1]) }).catch(() => route.abort());
        if (req.method() === 'POST') {
            const field = n => (new RegExp('name="' + n + '"\\r\\n\\r\\n(.*)').exec(req.postData()) || [])[1] || new URLSearchParams(req.postData()).get(n) || undefined;
            posts.push({ action: field('action'), op: field('op'), ids: field('ids'), incident_id: field('incident_id'), token: field('token') });
            return route.fulfill({ contentType: 'application/json', body: JSON.stringify({ status: 'success', message: 'ok' }) });
        }
        assert.match(req.url(), /action=get_header_server_widget&service_id=0&ticket_id=0/);
        return typeof answer === 'function' ? answer(route) : route.fulfill({ contentType: 'application/json', body: JSON.stringify(answer) });
    });
    await p.goto('https://hdr.test/page');
    return { p, posts, errors };
}

(async () => {
    const browser = await chromium.launch({ headless: true, executablePath: process.env.SAHDEV_BROWSER_EXECUTABLE || undefined });
    try {
        const { p, posts, errors } = await open(browser, 'granted', telemetry(feed()));
        await p.waitForFunction(() => /need/.test(document.getElementById('sahdevNavLabel').textContent));
        assert.equal(await p.textContent('#sahdevNavLabel'), '2 need you', 'the header button says what needs you');
        assert.equal(await p.getAttribute('#sahdevNavDot', 'data-state'), 'bad');

        // Its own item in the top bar, before the search box; never inside the search form.
        assert.deepEqual(await p.evaluate(() => {
            const wrap = document.getElementById('sahdevNavWidgetWrap');
            return [wrap.parentElement.className, wrap.nextElementSibling.className, !!wrap.closest('form'), !!document.getElementById('sahdev-header-widget-container')];
        }), ['pro-topbar-actions', 'rail-search', false, false]);
        const pill = await p.locator('#sahdevNavPillBtn').boundingBox();
        assert.ok(pill.y > 20 && pill.y + pill.height < 64 && pill.height === 34, 'the pill sits in the 84px top bar: ' + JSON.stringify(pill));
        assert.equal(await p.evaluate(() => getComputedStyle(document.getElementById('sahdevNavWidgetWrap')).backgroundColor), 'rgba(0, 0, 0, 0)', 'no box behind the pill');

        // A new alert: one browser notification, one toast, marked seen; the old one (popup false) is left alone.
        await p.waitForFunction(() => window.__notes.length === 1);
        assert.deepEqual(await p.evaluate(() => window.__notes), [{ title: 'INC-7 opened: Disk /home full', tag: 'sdv_incident_7' }]);
        assert.equal(await p.locator('.sdv-nt-toast').count(), 1);
        await p.waitForTimeout(100);
        assert.deepEqual(posts.filter(x => x.op === 'seen'), [{ action: 'incident_feed_op', op: 'seen', ids: '31', incident_id: undefined, token: 'csrf' }]);
        await p.evaluate(() => document.querySelectorAll('.sdv-nt-toast').forEach(t => t.remove()));

        assert.equal(await p.getAttribute('#sahdevNavPillBtn', 'aria-expanded'), 'false');
        await p.click('#sahdevNavPillBtn');
        await p.waitForSelector('.sdv-hi-row');
        assert.equal(await p.getAttribute('#sahdevNavPillBtn', 'aria-expanded'), 'true');
        const body = await p.textContent('#sahdevPopoverBody');
        for (const text of ['Needs you', 'Other incidents', 'Nobody on it yet', 'Lead: Neha K', 'Memory', 'Servers · 2/2 online', 'Browser alerts are on.']) {
            assert.ok(body.includes(text), 'the popover shows ' + text);
        }
        assert.equal(await p.textContent('#sahdevWidgetSummary'), 'Needs you');
        assert.equal(await p.evaluate(() => window.hacked), undefined, 'incident titles are never HTML');
        assert.equal(await p.locator('#sahdevPopoverBody b:text("x")').count(), 0, 'server names are never HTML');
        assert.equal(await p.locator('[data-sdv-hi-serverlist]').isVisible(), false, 'servers fold when incidents are shown');
        const pop = await p.locator('#sahdevPopoverMenu').boundingBox();
        assert.ok(pop.x >= 10 && pop.x + pop.width <= 1190 && pop.y >= pill.y + pill.height, 'the popover opens below the pill, inside the window: ' + JSON.stringify(pop));

        // Polling again does not ring again: the alert was claimed.
        await p.click('#sahdevPollNowBtn');
        await p.waitForTimeout(300);
        assert.equal(await p.evaluate(() => window.__notes.length), 1, 'each alert rings once across polls and tabs');

        await p.click('[data-sdv-hi-join="7"]');
        await p.waitForTimeout(200);
        assert.deepEqual(posts.find(x => x.op === 'join'), { action: 'incident_feed_op', op: 'join', ids: undefined, incident_id: '7', token: 'csrf' });
        assert.ok(await p.locator('#sahdevPopoverMenu').isVisible(), 'the popover stays open after a button');

        await p.click('[data-sdv-hi-servers]');
        assert.equal(await p.locator('[data-sdv-hi-serverlist]').isVisible(), true, 'Show opens the server list');
        assert.deepEqual(await p.$$eval('.sdv-hw-srv .sdv-hw-dot', dots => dots.map(d => d.getAttribute('data-state'))), ['ok', 'warn', 'off'], 'online, warning, not watched');
        assert.ok((await p.textContent('.sdv-hw-srv.is-pinned')).includes('This client\'s server'), 'the client\'s server is marked');
        assert.ok((await p.textContent('.sdv-hw-problem.is-warn')).startsWith('Memory 93%'), 'emoji marks are dropped from server warnings');
        if (process.env.SAHDEV_SHOT) await p.screenshot({ path: process.env.SAHDEV_SHOT, clip: { x: 450, y: 0, width: 750, height: 900 } });
        await p.click('[data-sdv-hi-sound]');
        await p.waitForTimeout(200);
        assert.equal(await p.evaluate(() => localStorage.getItem('sdv_incident_sound')), '0', 'sound can be turned off');

        // Escape closes and gives focus back; a click outside closes too.
        await p.keyboard.press('Escape');
        assert.equal(await p.locator('#sahdevPopoverMenu').isVisible(), false, 'Escape closes the popover');
        assert.equal(await p.evaluate(() => document.activeElement.id), 'sahdevNavPillBtn');
        await p.click('#sahdevNavPillBtn');
        await p.click('#workspace', { position: { x: 5, y: 5 } });
        assert.equal(await p.locator('#sahdevPopoverMenu').isVisible(), false, 'a click outside closes the popover');

        // Saving the appearance reports in the page, never inside the header widget.
        await p.evaluate(() => window.sahdevCloudGlobalSetTheme('white'));
        await p.waitForSelector('#sahdev-theme-status');
        assert.equal(await p.evaluate(() => document.getElementById('sahdev-theme-status').parentElement.id), 'workspace');
        assert.deepEqual(errors, []);
        await p.close();

        // Not asked yet: offer to turn browser alerts on; the toast still shows in the page. A list top bar gets an li.
        const second = await open(browser, 'default', telemetry(feed()), 'list');
        await second.p.waitForFunction(() => /need/.test(document.getElementById('sahdevNavLabel').textContent));
        assert.equal(await second.p.evaluate(() => document.getElementById('sahdevNavWidgetWrap').parentElement.matches('ul.navbar-right > li.sahdev-header-li')), true, 'a list top bar gets its own li');
        await second.p.click('#sahdevNavPillBtn');
        await second.p.waitForSelector('[data-sdv-hi-notify]');
        assert.equal(await second.p.evaluate(() => window.__notes.length), 0, 'no browser notification without permission');
        await second.p.click('[data-sdv-hi-notify]');
        await second.p.waitForSelector('[data-sdv-hi-sound]');
        assert.deepEqual(second.errors, []);
        await second.p.close();

        // Old data without the feed (an older ajax.php): the pill still says what is wrong.
        const third = await open(browser, 'granted', Object.assign(telemetry(null), { active_incidents: [{ incident_num: 'INC-9', title: 'Old style', server_name: 'Kaiser' }] }));
        await third.p.waitForFunction(() => /Outage/.test(document.getElementById('sahdevNavLabel').textContent));
        assert.deepEqual(third.errors, []);
        await third.p.close();

        // All quiet: green dot and the server count.
        const fourth = await open(browser, 'granted', telemetry({ can_manage: true, counts: {}, needs_you: [], incidents: [], warnings: [], alerts: [] }));
        await fourth.p.waitForFunction(() => document.getElementById('sahdevNavDot').getAttribute('data-state') === 'warn');
        assert.equal(await fourth.p.textContent('#sahdevNavLabel'), 'Servers 2/2', 'a server warning only: yellow dot and the count');
        await fourth.p.close();

        // Seen live (6.10.83): nothing open, but one server cannot be read. Neither the badge nor the popover says "All clear".
        const quiet = telemetry({ can_manage: true, counts: {}, needs_you: [], incidents: [], warnings: [], alerts: [] });
        quiet.summary = Object.assign({}, quiet.summary, { total_warnings: 0, unwatched_servers: 1 });
        quiet.servers = [{ server_id: 9, server_name: 'Arjun', server_host: 'arjun.example.net', server_load: 'N/A', is_monitored: true, is_reachable: true, service_outages: [], system_warnings: [], unwatched: 'login <b>refused</b>' }, servers[2]];
        const blind = await open(browser, 'granted', quiet);
        await blind.p.waitForFunction(() => document.getElementById('sahdevNavDot').getAttribute('data-state') === 'warn');
        assert.equal(await blind.p.textContent('#sahdevWidgetSummary'), '1 server not watched', 'the badge names the server that is not watched');
        await blind.p.click('#sahdevNavPillBtn');
        await blind.p.waitForSelector('.sdv-hi-clear.is-warn');
        const blindText = await blind.p.textContent('.sdv-hi-clear');
        assert.ok(/1 server is not watched/.test(blindText) && !/All clear/.test(blindText), 'the popover does not say All clear: ' + blindText);
        // The list under it (seen live, 6.10.85): that server had a green dot and no word, a paused one read "Not watched".
        const blindRows = await blind.p.evaluate(() => Array.from(document.querySelectorAll('.sdv-hw-srv')).map(r => ({
            text: r.textContent, state: r.querySelector('.sdv-hw-dot').getAttribute('data-state'), label: r.querySelector('.sdv-hw-dot').getAttribute('title'), html: r.innerHTML })));
        const arjun = blindRows.find(r => /Arjun/.test(r.text)), spare = blindRows.find(r => /Spare/.test(r.text));
        assert.ok(arjun && arjun.state === 'warn' && arjun.label === 'Not watched' && /Not watched/.test(arjun.text) && /login <b>refused<\/b>/.test(arjun.text) && !/<b>refused/.test(arjun.html),
            'the row of a server that is not watched says so, with the reason as text: ' + JSON.stringify(arjun));
        assert.ok(spare && spare.state === 'off' && spare.label === 'Paused' && /Paused/.test(spare.text) && !/Not watched/.test(spare.text), 'a paused server reads Paused: ' + JSON.stringify(spare));
        assert.deepEqual(blind.errors, []);
        await blind.p.close();
        quiet.summary.unwatched_servers = 0;
        const calm = await open(browser, 'granted', quiet);
        await calm.p.waitForFunction(() => document.getElementById('sahdevNavDot').getAttribute('data-state') === 'ok');
        assert.equal(await calm.p.textContent('#sahdevWidgetSummary'), 'All clear', 'every server read: All clear stays');
        await calm.p.close();

        // The server does not answer (first load, and again on opening): the popover says so and offers Try again.
        let calls = 0;
        const fifth = await open(browser, 'granted', route => (++calls <= 2 ? route.fulfill({ status: 500, body: 'oops' }) : route.fulfill({ contentType: 'application/json', body: JSON.stringify(telemetry(feed(false))) })));
        await fifth.p.waitForFunction(() => document.getElementById('sahdevWidgetSummary').textContent === 'Not loaded');
        await fifth.p.click('#sahdevNavPillBtn');
        await fifth.p.waitForSelector('.sdv-hw-error');
        await fifth.p.click('[data-sdv-hw-retry]');
        await fifth.p.waitForSelector('.sdv-hi-row');
        assert.deepEqual(fifth.errors, []);
        await fifth.p.close();

        // 6.9.30 Alert sounds: this admin turned updates off, wants a new incident 3 times and a warning until they look.
        const sounds = { opened: { on: true, tone: 'siren', times: 3 }, update: { on: false, tone: 'chime', times: 1 }, warning: { on: true, tone: 'pulse', times: 0 } };
        const alert = (id, kind, title) => ({ id, kind, title, body: '', incident_id: kind === 'warning' ? null : 8, server_id: 4, link: '', created_at: '', age: 'now', seen: false, popup: true });
        let batch = [];
        const sixth = await open(browser, 'granted', route => route.fulfill({ contentType: 'application/json', body: JSON.stringify(telemetry(Object.assign(feed(false), { alerts: batch }))) }),
            'surat', JSON.stringify(Object.assign(JSON.parse(config), { sounds })));
        await sixth.p.waitForFunction(() => /need/.test(document.getElementById('sahdevNavLabel').textContent));
        await sixth.p.click('#sahdevNavPillBtn'); // a click lets the page play sound
        await sixth.p.waitForFunction(() => window.SahdevNotify.canPlay());
        assert.match(await sixth.p.getAttribute('.sdv-hi-alertbar a.sdv-hi-btn', 'href'), /action=incidents&tab=sounds$/, 'Sounds… opens the Alert sounds tab');
        batch = [alert(41, 'update', 'INC-8: note from Neha'), alert(42, 'opened', 'New incident: Mail down')];
        await sixth.p.click('#sahdevPollNowBtn');
        await sixth.p.waitForSelector('.sdv-nt-toast');
        await sixth.p.waitForTimeout(400);
        assert.deepEqual(await sixth.p.$$eval('.sdv-nt-toast', ts => ts.map(t => t.getAttribute('data-key'))), ['hi:42'], 'only the new incident pops up; updates are off');
        assert.deepEqual(await sixth.p.evaluate(() => window.__notes.map(n => n.title)), ['New incident: Mail down'], 'one browser notification, for the new incident');
        assert.deepEqual(await sixth.p.evaluate(() => window.SahdevNotify.played.map(x => [x.key, x.type, x.times])), [['hi:42', 'siren', 3]], 'the siren three times');
        assert.equal(sixth.posts.filter(x => x.op === 'seen').pop().ids, '41,42', 'both are marked seen');
        batch = [alert(43, 'warning', 'Orion: memory 93%')];
        await sixth.p.click('#sahdevPollNowBtn');
        await sixth.p.waitForSelector('.sdv-nt-toast[data-key="hi:43"]');
        await sixth.p.waitForTimeout(400);
        assert.deepEqual(await sixth.p.evaluate(() => window.SahdevNotify.played.filter(x => x.key.startsWith('ring:hi:43')).map(x => [x.key, x.type])), [['ring:hi:43:0', 'pulse']], '"until I look" starts a ring');
        assert.deepEqual(sixth.errors, []);
        await sixth.p.close();
        console.log('PASS: header widget (placement in the top bar, pill states, needs you, escaping, folded servers, server states, one alert per id, seen, join, sound, Escape, outside click, theme status in the page, list top bar, permission, old data, error and retry, alert sounds per kind)');
    } finally {
        await browser.close();
    }
})().catch(e => { console.error('FAIL:', e.message); process.exit(1); });
