/* Admin notifications (6.9.19): ui/admin-notify.js (window.SahdevNotify) and ui/live-chat-alerts.js in two admin tabs
 * of one browser, with a fake admin_heartbeat. Checks what made the old alerts unreliable: one sound and one desktop
 * notification per alert across tabs and polls, no toast wiped by another alert, closed in one tab = closed in all,
 * accept and dismiss post the right action, the ring stops; and the Design Kit look in the three themes.
 * SAHDEV_PLAYWRIGHT and SAHDEV_BROWSER_EXECUTABLE as in the other UI tests; SAHDEV_SHOT=<file.png> saves the stack. */
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { chromium } = require(process.env.SAHDEV_PLAYWRIGHT || 'playwright');
const read = p => fs.readFileSync(path.join(__dirname, '..', p), 'utf8');

// The listener's glue in hooks.php: the container, the config and the script.
const hooks = read('hooks.php');
const glue = hooks.slice(hooks.indexOf('function sahdevcloud_render_admin_live_chat_alert_listener('), hooks.indexOf('function sahdevcloud_render_admin_live_chat_alert_listener(') + 4000);
for (const part of ['notifyAssets()', 'id="sdvNotify" class="sahdev-ui sdv-nt"', 'window.sahdevChatAlertsConfig=', "ui/live-chat-alerts.js", "'alertDuration' => max(3, min(120"]) {
    assert.ok(glue.includes(part), 'hooks.php renders ' + part);
}
assert.ok(!hooks.includes('pollAdminHeartbeat') && !hooks.includes('sdv-admin-global-toast-container'), 'the old inline listener is gone');

const config = { ajax: 'addonmodules.php?module=sahdevcloud&sahdev_act=ajax_handler', console: 'addonmodules.php?module=sahdevcloud&action=live_console', token: 'csrf', sound: true, soundType: 'bell', alertDuration: 6, icon: '', poll: 400 };
const page = theme => `<!doctype html><html><head><meta charset="utf-8"><title>WHMCS</title>
<style>body{font-family:Arial;margin:0;background:#eee;min-height:900px} button{background:#337ab7;color:#fff} a{color:#337ab7}</style>
<style>${read('ui/admin-theme.css')}</style><script>${read('ui/admin-theme.js')}</script>
<style>${read('ui/admin-notify.css')}</style><script>${read('ui/admin-notify.js')}</script></head>
<body><div id="contentarea">page</div>
<div id="sdvNotify" class="sahdev-ui sdv-nt" data-sahdev-theme="${theme}" data-sahdev-token="csrf" role="region" aria-label="Sahdev notifications" aria-live="polite"></div>
<script>window.sahdevChatAlertsConfig=${JSON.stringify(config)};${read('ui/live-chat-alerts.js')}</script></body></html>`;

const summon = { id: 11, session_uuid: 'uuid-11', client_name: 'Asha <b>R</b>', summoned_at: '5 seconds ago', summoned_ts: 1765100000, title: 'Help', last_message: 'My site is down', source_domain: 'shop.example.com' };
const visitor = { id: 12, session_uuid: 'uuid-12', client_name: 'Ben', source_domain: 'example.com', created_at: '1 second ago' };
const message = { id: 901, session_id: 13, session_uuid: 'uuid-13', client_name: 'Chen', message_text: 'Still there?', created_at: '2 seconds ago', source_domain: 'example.org' };
const state = { summons: [], recent_visitors: [], new_messages: [] };
const posts = [];

async function tab(context, theme, focused) {
    const p = await context.newPage({ viewport: { width: 1200, height: 900 } });
    const errors = [];
    p.on('pageerror', e => errors.push(e.message));
    await p.addInitScript(f => {
        window.__focus = f;
        Document.prototype.hasFocus = function () { return window.__focus; };
        Object.defineProperty(document, 'hidden', { get: () => !window.__focus });
        window.__notes = [];
        window.Notification = function (title, opts) { window.__notes.push({ title, tag: opts && opts.tag, sticky: !!(opts && opts.requireInteraction) }); this.close = () => {}; };
        window.Notification.permission = 'granted';
        window.Notification.requestPermission = cb => Promise.resolve('granted');
    }, focused);
    await p.goto('https://adm.test/admin/index.php?theme=' + theme);
    return { p, errors };
}
const played = p => p.evaluate(() => window.SahdevNotify.played.map(x => x.key));
const allPlayed = async tabs => (await Promise.all(tabs.map(t => played(t.p)))).flat();

(async () => {
    const browser = await chromium.launch({ headless: true, executablePath: process.env.SAHDEV_BROWSER_EXECUTABLE || undefined, args: ['--autoplay-policy=no-user-gesture-required'] });
    try {
        const context = await browser.newContext();
        await context.route('https://adm.test/**', route => {
            const req = route.request(), url = req.url();
            const font = /\/ui\/fonts\/([\w.-]+)$/.exec(url);
            if (font) return route.fulfill({ path: path.join(__dirname, '..', 'ui', 'fonts', font[1]) }).catch(() => route.abort());
            if (url.includes('index.php') || url.includes('action=live_console')) return route.fulfill({ contentType: 'text/html', body: page((/theme=(\w+)/.exec(url) || [])[1] || 'black') });
            const field = n => (new RegExp('name="' + n + '"\\r\\n\\r\\n(.*)').exec(req.postData() || '') || [])[1];
            const action = field('action');
            if (action !== 'admin_heartbeat') posts.push({ action, session_uuid: field('session_uuid'), token: field('token') });
            return route.fulfill({ contentType: 'application/json', body: JSON.stringify(Object.assign({ success: true, sound_type: 'bell', alert_duration: 6 }, state)) });
        });

        // Two admin tabs; the admin is away (no tab focused). Each tab clicked once, so both may play audio.
        const a = await tab(context, 'black', false), b = await tab(context, 'black', false);
        for (const t of [a, b]) {
            await t.p.mouse.click(5, 5);
            await t.p.waitForFunction(() => window.SahdevNotify.canPlay());
        }

        // A visitor asks for a person: a toast in both tabs, the ring sounds once per beat across tabs, one desktop alert.
        state.summons = [summon];
        for (const t of [a, b]) await t.p.waitForSelector('.sdv-nt-toast[data-tone="danger"]');
        await a.p.waitForTimeout(6500);
        const ring = (await allPlayed([a, b])).filter(k => k.startsWith('ring:summon:uuid-11:1765100000:'));
        assert.deepEqual(ring.sort(), ['ring:summon:uuid-11:1765100000:0', 'ring:summon:uuid-11:1765100000:1'], 'two beats in 6 s, each sounded by one tab: ' + ring);
        const notes = (await a.p.evaluate(() => window.__notes)).concat(await b.p.evaluate(() => window.__notes));
        assert.deepEqual(notes, [{ title: 'Asha <b>R</b> is waiting for staff', tag: 'summon:uuid-11:1765100000', sticky: true }], 'one desktop notification across tabs and polls');
        assert.equal(await a.p.evaluate(() => window.hacked), undefined);
        assert.equal(await a.p.locator('.sdv-nt-title b').count(), 0, 'visitor names are never HTML');
        assert.match(await a.p.title(), /^\(1\) WHMCS$|^Visitor waiting$/, 'the title shows a waiting visitor');

        // A new visitor and a message arrive; the summon toast stays (the old listener wiped every toast).
        state.recent_visitors = [visitor];
        state.new_messages = [message];
        await a.p.waitForSelector('.sdv-nt-toast[data-key="msg:901"]');
        await a.p.waitForSelector('.sdv-nt-toast[data-key="visitor:uuid-12"]');
        await a.p.waitForTimeout(1500); // several more polls return the same visitor and message
        const keys = await allPlayed([a, b]);
        assert.equal(keys.filter(k => k === 'visitor:uuid-12').length, 1, 'the new visitor pings once across tabs and polls');
        assert.equal(keys.filter(k => k === 'msg:901').length, 1, 'the message pings once across tabs and polls (the old one repeated every poll)');
        assert.equal((await a.p.evaluate(() => window.__notes)).concat(await b.p.evaluate(() => window.__notes)).filter(n => n.tag === 'msg:901').length, 1, 'one desktop notification for the message');
        assert.equal(await a.p.locator('.sdv-nt-toast').count(), 3, 'summon, visitor and message toasts side by side');

        // Design Kit: Kiln Orange primary with white text, red pill for a waiting visitor, Inter text, mono domain.
        const look = await a.p.evaluate(() => {
            const t = document.querySelector('.sdv-nt-toast[data-tone="danger"]'), cs = e => getComputedStyle(e);
            const btn = t.querySelector('[data-primary]'), pill = t.querySelector('.sdv-nt-pill'), meta = t.querySelector('.sdv-nt-meta');
            return { btnBg: cs(btn).backgroundColor, btnColor: cs(btn).color, radius: cs(t).borderRadius, pillRadius: cs(pill).borderRadius, font: cs(t.querySelector('.sdv-nt-title')).fontFamily, mono: cs(meta).fontFamily, stackBg: cs(document.getElementById('sdvNotify')).backgroundColor, role: t.getAttribute('role') };
        });
        assert.equal(look.btnBg, 'rgb(226, 85, 27)');
        assert.equal(look.btnColor, 'rgb(255, 255, 255)');
        assert.equal(look.radius, '14px');
        assert.equal(look.pillRadius, '9999px');
        assert.match(look.font, /Inter/);
        assert.match(look.mono, /Geist Mono/);
        assert.equal(look.stackBg, 'rgba(0, 0, 0, 0)', 'no box behind the stack');
        assert.equal(look.role, 'alert');
        if (process.env.SAHDEV_SHOT) await a.p.screenshot({ path: process.env.SAHDEV_SHOT, clip: { x: 780, y: 300, width: 420, height: 600 } });

        // Closing the visitor toast in one tab closes it in the other, and it stays closed on the next poll.
        await a.p.click('.sdv-nt-toast[data-key="visitor:uuid-12"] .sdv-nt-x');
        await b.p.waitForFunction(() => !document.querySelector('.sdv-nt-toast[data-key="visitor:uuid-12"]'));
        await a.p.waitForTimeout(900);
        assert.equal(await a.p.locator('.sdv-nt-toast[data-key="visitor:uuid-12"]').count(), 0, 'a closed toast does not come back');

        // A page opened later (the admin moves to another WHMCS page) shows the waiting visitor without a new sound.
        const before = (await allPlayed([a, b])).length;
        const c = await tab(context, 'white', true);
        await c.p.mouse.click(5, 5);
        await c.p.waitForSelector('.sdv-nt-toast[data-tone="danger"]');
        await c.p.waitForTimeout(800);
        assert.equal((await allPlayed([a, b, c])).length, before, 'no new sound for an alert this browser already rang');

        // White theme: readable text (4.5:1) on the white card.
        const contrast = await c.p.evaluate(() => {
            const rgb = s => s.match(/[\d.]+/g).slice(0, 3).map(Number);
            const lum = c => { const v = c.map(x => { x /= 255; return x <= 0.03928 ? x / 12.92 : Math.pow((x + 0.055) / 1.055, 2.4); }); return 0.2126 * v[0] + 0.7152 * v[1] + 0.0722 * v[2]; };
            const ratio = (f, b) => { const [x, y] = [lum(rgb(f)), lum(rgb(b))].sort((m, n) => n - m); return (x + 0.05) / (y + 0.05); };
            const t = document.querySelector('.sdv-nt-toast'), bg = getComputedStyle(t).backgroundColor;
            return ['.sdv-nt-title', '.sdv-nt-body', '.sdv-nt-pill', '.sdv-nt-meta', '.sdv-nt-btn:not([data-primary])'].map(s => {
                const e = t.querySelector(s);
                return e ? [s, ratio(getComputedStyle(e).color, bg)] : [s, 99];
            });
        });
        for (const [sel, r] of contrast) assert.ok(r >= 4.5, sel + ' contrast ' + r.toFixed(2));

        // Dismiss in tab c: the server is told, every tab drops the toast, the ring stays silent.
        await c.p.click('.sdv-nt-toast[data-tone="danger"] .sdv-nt-btn:not([data-primary])');
        for (const t of [a, b]) await t.p.waitForFunction(() => !document.querySelector('.sdv-nt-toast[data-tone="danger"]'));
        assert.deepEqual(posts.find(x => x.action === 'admin_dismiss_summon'), { action: 'admin_dismiss_summon', session_uuid: 'uuid-11', token: 'csrf' });
        // The admin walks away from tab c.
        await c.p.evaluate(() => { window.__focus = false; localStorage.removeItem('sdv_nt_focus'); });

        // The same chat asks again later: a new summon (new time) rings again; Accept claims and opens the chat.
        state.summons = [Object.assign({}, summon, { summoned_ts: 1765100600 })];
        await a.p.waitForSelector('.sdv-nt-toast[data-key="summon:uuid-11:1765100600"]');
        await a.p.waitForTimeout(300);
        const rang = (await allPlayed([a, b, c])).filter(k => k.includes('1765100600'));
        assert.deepEqual(rang, ['ring:summon:uuid-11:1765100600:0'], 'the new summon rang once: ' + rang);
        await Promise.all([a.p.waitForURL(/action=live_console&session_uuid=uuid-11&auto_claim=1/), a.p.click('.sdv-nt-toast[data-key="summon:uuid-11:1765100600"] [data-primary]')]);
        assert.deepEqual(posts.find(x => x.action === 'admin_claim_summon'), { action: 'admin_claim_summon', session_uuid: 'uuid-11', token: 'csrf' });
        await b.p.waitForFunction(() => !document.querySelector('.sdv-nt-toast[data-tone="danger"]'));
        const after = (await allPlayed([b, c])).filter(k => k.includes('1765100600'));
        await b.p.waitForTimeout(6000); // the server still lists it for a moment: it stays closed and silent
        assert.deepEqual((await allPlayed([b, c])).filter(k => k.includes('1765100600')), after, 'the ring stops once someone accepts');
        assert.equal(await b.p.locator('.sdv-nt-toast[data-tone="danger"]').count(), 0, 'an accepted summon does not come back');

        // The admin is here (tab c focused): a new summon pings once instead of ringing.
        await c.p.evaluate(() => { window.__focus = true; });
        await c.p.waitForTimeout(2200);
        state.summons = [Object.assign({}, summon, { session_uuid: 'uuid-21', summoned_ts: 1765101000 })];
        await c.p.waitForSelector('.sdv-nt-toast[data-key="summon:uuid-21:1765101000"]');
        await c.p.waitForTimeout(6500);
        const here = (await allPlayed([b, c])).filter(k => k.includes('uuid-21'));
        assert.deepEqual(here, ['summon:uuid-21:1765101000'], 'one soft ping while the admin looks at an admin tab: ' + here);

        // 6.9.30 Alert sounds: a tone played several times in a row, once across tabs; the new tones exist.
        await c.p.evaluate(() => window.SahdevNotify.sound('hi:times', 'siren', 3));
        await c.p.waitForTimeout(400);
        const times = (await Promise.all([a, b, c].filter(t => !t.p.isClosed()).map(t => t.p.evaluate(() => window.SahdevNotify.played.filter(x => x.key === 'hi:times'))))).flat();
        assert.deepEqual(times.map(x => [x.type, x.times]), [['siren', 3]], 'one tab plays the siren three times: ' + JSON.stringify(times));
        assert.deepEqual(await c.p.evaluate(() => ['beacon', 'pulse', 'siren', 'knock'].filter(t => !window.SahdevNotify.tones().includes(t))), [], 'the four new tones exist');
        assert.equal(await c.p.evaluate(() => window.SahdevNotify.test('knock', 9) && window.SahdevNotify.played.slice(-1)[0].times), 5, 'never more than five in a row');

        // "Until I look": the first beat sounds although the admin looks, and the ring stops at once.
        await c.p.evaluate(() => window.SahdevNotify.ring('hi:look1', 'pulse', 600, Date.now(), { untilWatched: true }));
        await c.p.waitForTimeout(6500);
        assert.deepEqual((await allPlayed([b, c])).filter(k => k.startsWith('ring:hi:look1:')), ['ring:hi:look1:0'], 'looking: one beat, then it stops');
        // Away from every admin tab: it keeps ringing; back at a tab: it stops in every tab.
        await c.p.evaluate(() => { window.__focus = false; localStorage.removeItem('sdv_nt_focus'); window.SahdevNotify.ring('hi:look2', 'pulse', 600, Date.now(), { untilWatched: true }); });
        await c.p.waitForTimeout(8000); // beats at 0 and 5.5 s; the clock ticks once a second, slower on a busy machine
        assert.deepEqual((await allPlayed([b, c])).filter(k => k.startsWith('ring:hi:look2:')).sort(), ['ring:hi:look2:0', 'ring:hi:look2:1'], 'away: it rings every beat');
        await c.p.evaluate(() => { window.__focus = true; });
        await c.p.waitForTimeout(6500);
        assert.equal((await allPlayed([b, c])).filter(k => k.startsWith('ring:hi:look2:')).length, 2, 'back at a tab: no more beats');
        assert.equal(await b.p.evaluate(() => window.SahdevNotify.isClosed('ring:hi:look2')), true, 'stopped in the other tab too');

        // 6.9.71 "Ring again if nobody answers": rounds of a 3 s ring, 30 s apart (started in the past so the test need not wait).
        await c.p.evaluate(() => {
            window.__focus = false; localStorage.removeItem('sdv_nt_focus');
            const N = window.SahdevNotify, ago = s => Date.now() - s * 1000, o = { rounds: 2, gap: 30, times: 2 };
            N.ring('rr:gap', 'ping', 3, ago(10), o);     // between round 1 and round 2: quiet
            N.ring('rr:round2', 'ping', 3, ago(33.5), o); // round 2 has begun
            N.ring('rr:over', 'ping', 3, ago(70), o);     // both rounds are over
            N.ring('rr:off', 'ping', 3, ago(33.5), N.repeatOpts({ rounds: 1 })); // "Off": one round only
        });
        await c.p.waitForTimeout(2500);
        const rr = (await Promise.all([b, c].map(t => t.p.evaluate(() => window.SahdevNotify.played.filter(x => x.key.startsWith('ring:rr:')))))).flat();
        assert.deepEqual(rr.map(x => [x.key, x.times]), [['ring:rr:round2:1000', 2]], 'only the started second round sounds, the tone twice: ' + JSON.stringify(rr));
        assert.deepEqual(await c.p.evaluate(() => window.SahdevNotify.repeatOpts({ rounds: 3, gap: 5 })), { rounds: 3, gap: 300 }, 'repeatOpts turns minutes into seconds');
        await c.p.evaluate(() => { window.__focus = true; });

        for (const t of [a, b, c]) assert.deepEqual(t.errors, []);
        console.log('PASS: admin notifications (one sound and one desktop alert per alert across tabs and polls, ring beats shared, no toast wiped, closed everywhere, later page silent, dismiss, re-summon, accept, ring stops, focused ping, Design Kit look, white theme contrast, tones in a row, until I look, ring again in rounds)');
    } finally {
        await browser.close();
    }
})().catch(e => { console.error('FAIL:', e.message); process.exit(1); });
