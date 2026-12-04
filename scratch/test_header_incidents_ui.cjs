/* The WHMCS header popover with incidents, warnings and browser alerts (6.7.0), with the real widget markup from
 * hooks.php and local fixtures. SAHDEV_PLAYWRIGHT and SAHDEV_BROWSER_EXECUTABLE as in the other UI tests;
 * SAHDEV_SHOT=<file.png> also saves a picture of the open popover. */
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { chromium } = require(process.env.SAHDEV_PLAYWRIGHT || 'playwright');
const read = p => fs.readFileSync(path.join(__dirname, '..', p), 'utf8');

// The widget as PHP prints it: the heredoc with its four values filled in and PHP's \u{...} escapes applied.
const hooks = read('hooks.php');
const from = hooks.indexOf('<!-- Sahdev Global Top Header Bar Server Widget -->');
const widget = hooks.slice(from, hooks.indexOf('\nHTML;', from))
    .replace('{$themeAttributes}', '').replace('{$ajaxUrl}', 'https://hdr.test/ajax?module=sahdevcloud')
    .replace('{$serviceId}', '0').replace('{$ticketId}', '0')
    .replace(/\\u\{([0-9A-Fa-f]+)\}/g, (m, hex) => String.fromCodePoint(parseInt(hex, 16)));
const page = `<!doctype html><html><head><meta charset="utf-8"><style>body{font-family:Arial;margin:0;background:#1a202c}.header-actions{display:flex;gap:8px;padding:12px;justify-content:flex-end}</style></head><body>
<div class="header-actions"><form class="navbar-form"><input name="q" placeholder="Search"></form></div>
<style>${read('ui/header-incidents.css')}</style><script>window.sahdevHeaderIncidentsConfig={"ajaxUrl":"https://hdr.test/ajax?module=sahdevcloud","token":"csrf","centerUrl":"addonmodules.php?module=sahdevcloud&action=incidents"};${read('ui/header-incidents.js')}</script>
${widget}</body></html>`;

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
const telemetry = f => ({
    status: 'success',
    summary: { total_servers: 3, monitored_servers: 3, reachable_servers: 3, total_outages: 0, total_warnings: 1, active_incidents_count: 2, possible_incidents_count: 1, overall_status: 'critical' },
    servers: [{ server_id: 3, server_name: 'Kaiser <b>x</b>', server_host: 'kaiser.example.net', server_load: '1.2', is_reachable: true, server_role: 'root', service_outages: [], system_warnings: [] }],
    active_incidents: [], incident_feed: f,
});

async function open(browser, permission, f) {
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
        if (req.url().endsWith('/page')) return route.fulfill({ contentType: 'text/html', body: page });
        if (req.method() === 'POST') {
            const field = n => (new RegExp('name="' + n + '"\\r\\n\\r\\n(.*)').exec(req.postData()) || [])[1];
            posts.push({ action: field('action'), op: field('op'), ids: field('ids'), incident_id: field('incident_id'), token: field('token') });
            return route.fulfill({ contentType: 'application/json', body: JSON.stringify({ status: 'success', message: 'ok' }) });
        }
        assert.match(req.url(), /action=get_header_server_widget/);
        return route.fulfill({ contentType: 'application/json', body: JSON.stringify(telemetry(f)) });
    });
    await p.goto('https://hdr.test/page');
    await p.waitForFunction(() => /need/.test(document.getElementById('sahdevNavLabel').textContent));
    return { p, posts, errors };
}

(async () => {
    const browser = await chromium.launch({ headless: true, executablePath: process.env.SAHDEV_BROWSER_EXECUTABLE || undefined });
    try {
        const { p, posts, errors } = await open(browser, 'granted', feed());
        assert.equal(await p.textContent('#sahdevNavLabel'), '2 need you', 'the header button says what needs you');
        assert.equal(await p.evaluate(() => getComputedStyle(document.getElementById('sahdevNavDot')).backgroundColor), 'rgb(239, 68, 68)');

        // A new alert: one browser notification, one toast, marked seen; the old one (popup false) is left alone.
        await p.waitForFunction(() => window.__notes.length === 1);
        assert.deepEqual(await p.evaluate(() => window.__notes), [{ title: 'INC-7 opened: Disk /home full', tag: 'sdv_incident_7' }]);
        assert.equal(await p.locator('.sdv-hi-toast').count(), 1);
        await p.waitForFunction(() => true);
        await p.waitForTimeout(100);
        assert.deepEqual(posts.filter(x => x.op === 'seen'), [{ action: 'incident_feed_op', op: 'seen', ids: '31', incident_id: undefined, token: 'csrf' }]);

        await p.click('#sahdevNavPillBtn');
        await p.waitForSelector('.sdv-hi-row');
        const body = await p.textContent('#sahdevPopoverBody');
        for (const text of ['Needs you', 'Other incidents', 'Nobody on it yet', 'Lead: Neha K', 'Memory', 'Servers · 3/3 online', 'Browser alerts are on.']) {
            assert.ok(body.includes(text), 'the popover shows ' + text);
        }
        assert.equal(await p.evaluate(() => window.hacked), undefined, 'incident titles are never HTML');
        assert.equal(await p.locator('#sahdevPopoverBody b:text("x")').count(), 0, 'server names are never HTML');
        assert.equal(await p.locator('[data-sdv-hi-serverlist]').isVisible(), false, 'servers fold when incidents are shown');
        if (process.env.SAHDEV_SHOT) await p.locator('#sahdevPopoverMenu').screenshot({ path: process.env.SAHDEV_SHOT });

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
        await p.click('[data-sdv-hi-sound]');
        await p.waitForTimeout(200);
        assert.equal(await p.evaluate(() => localStorage.getItem('sdv_incident_sound')), '0', 'sound can be turned off');
        assert.deepEqual(errors, []);
        await p.close();

        // Not asked yet: offer to turn browser alerts on; the toast still shows in the page.
        const second = await open(browser, 'default', feed());
        await second.p.click('#sahdevNavPillBtn');
        await second.p.waitForSelector('[data-sdv-hi-notify]');
        assert.equal(await second.p.evaluate(() => window.__notes.length), 0, 'no browser notification without permission');
        await second.p.click('[data-sdv-hi-notify]');
        await second.p.waitForSelector('[data-sdv-hi-sound]');
        assert.deepEqual(second.errors, []);
        await second.p.close();

        // Old data without the feed (an older ajax.php): the popover still works as before.
        const third = await browser.newPage();
        const errs = [];
        third.on('pageerror', e => errs.push(e.message));
        await third.route('https://hdr.test/**', route => route.request().url().endsWith('/page')
            ? route.fulfill({ contentType: 'text/html', body: page })
            : route.fulfill({ contentType: 'application/json', body: JSON.stringify(Object.assign(telemetry(null), { active_incidents: [{ incident_num: 'INC-9', title: 'Old style', server_name: 'Kaiser' }] })) }));
        await third.goto('https://hdr.test/page');
        await third.waitForFunction(() => /Outage/.test(document.getElementById('sahdevNavLabel').textContent));
        assert.deepEqual(errs, []);
        console.log('PASS: header incidents popover (pill, needs you, escaping, folded servers, one alert per id, seen, join, sound, permission, old data)');
    } finally {
        await browser.close();
    }
})().catch(e => { console.error('FAIL:', e.message); process.exit(1); });
