/* The client's AI assistant page (ui/client-ai.js, 6.10.62) stays in sync: the same chat open in two browsers and in two
 * tabs of one browser, against one fake server. SAHDEV_PLAYWRIGHT and SAHDEV_BROWSER_EXECUTABLE as in the other UI tests. */
const assert = require('node:assert/strict');
const crypto = require('node:crypto');
const fs = require('node:fs');
const path = require('node:path');
const { chromium } = require(process.env.SAHDEV_PLAYWRIGHT || 'playwright');
const read = p => fs.readFileSync(path.join(__dirname, '..', p), 'utf8');
const A = 'aaaaaaaa-0000-4000-8000-000000000001', C = 'cccccccc-0000-4000-8000-000000000003';

// The fake server: what lib/ClientAiPage.php answers, with one chat that has a step waiting.
let id = 2;
const db = { down: false, day: 1, chats: [{ uuid: A, title: 'First chat', status: 'active', service_id: 1, project: '', pinned: false, updated_at: 1798000000, busy: false }], what: '', draft: '',
    msgs: { [A]: [{ id: 1, role: 'user', text: 'Make a file', data: {}, at: 1 }, { id: 2, role: 'assistant', text: 'I can do that.', at: 1, data: { steps: [{ key: 'k1', state: 'new', title: 'Create hello.txt' }] } }] } };
const say = (uuid, role, text, data = {}) => { db.msgs[uuid].push({ id: ++id, role, text, data, at: 1 }); };
const chat = uuid => db.chats.find(c => c.uuid === uuid);
const state = (c, after) => ({ ok: true, chat: c, stopped: null, messages: db.msgs[c.uuid].filter(m => m.id > after), busy: c.busy, busy_what: c.busy ? db.what : '', draft: c.busy ? db.draft : '' });
let hold = null;
const answer = p => {
    const c = p.uuid ? chat(p.uuid) : null;
    if (p.uuid && !c) return { ok: false, message: 'This chat is no longer here.', gone: true };
    if (p.ai_op === 'open') return state(c, 0);
    if (p.ai_op === 'poll') return state(c, +p.after);
    if (p.ai_op === 'list') return { ok: true, chats: db.chats, projects: [] };
    if (p.ai_op === 'manage') { if (p.op === 'rename') c.title = p.title; if (p.op === 'delete') db.chats = db.chats.filter(x => x !== c); return { ok: true, chats: db.chats, projects: [] }; }
    if (p.ai_op === 'service') { c.service_id = +p.service_id; return { ok: true }; }
    if (p.ai_op === 'send') { db.day++; say(c.uuid, 'user', p.text); c.busy = true; db.what = 'Thinking'; return Object.assign(state(c, +p.after), { usage: { day: db.day, month: db.day } }); }
    if (p.ai_op === 'step') {
        if (p.op === 'approve' && p.pin !== '123456') return { ok: false, message: 'This PIN is not right.' };
        const st = db.msgs[c.uuid].find(m => m.id === +p.message_id).data.steps[0];
        st.state = p.op === 'approve' ? 'applied' : 'declined'; st.undo = true; st.result = 'Done.';
        say(c.uuid, 'note', 'Done: Create hello.txt', { op_id: 5 });
        return Object.assign({ message: 'Done.' }, state(c, +p.message_id - 1));
    }
    if (p.ai_op === 'sync') {
        const r = Object.assign(c ? state(c, 0) : { ok: true }, { chats: db.chats, projects: [], usage: { day: db.day, month: db.day }, accepted: true });
        const rev = crypto.createHash('md5').update(JSON.stringify(r)).digest('hex');
        return rev === p.rev ? { ok: true, rev } : Object.assign(r, { rev });
    }
    throw new Error('unknown op ' + p.ai_op);
};
const boot = () => ({ api: 'https://ai.test/api', token: 't', name: 'Sahdev', tagline: '', disclaimer: 'AI', legal: [], first: 'Ann', starters: [], hosting: 'approve',
    services: [{ id: 1, domain: 'one.test', product: 'P', mcp: true, changes: true }, { id: 2, domain: 'two.test', product: 'P', mcp: true, changes: true }],
    limits: { day: 30, month: 300, chars: 4000, used_day: db.day, used_month: db.day }, chats: db.chats, projects: [], incidents: [], accepted: true, may_accept: true, terms_url: '/terms', may_approve: true,
    links: { pin: '/pin', changes: '/changes', tickets: '/tickets' }, version: 'test', images: { day: 0, per: 3, mb: 5, side: 1568 }, image_url: '/img' });
const html = () => '<!doctype html><html><head><meta charset="utf-8"><style>' + read('ui/client-ai.css') + '</style></head><body><div class="sdai" id="sdai" data-theme="auto"></div><script type="application/json" id="sdai-boot">'
    + JSON.stringify(boot()).replace(/</g, '\\u003c') + '</script><script>' + read('ui/client-ai.js') + '</script></body></html>';

(async () => {
    const browser = await chromium.launch({ executablePath: process.env.SAHDEV_BROWSER_EXECUTABLE || undefined });
    const errors = [], asked = {};
    const device = async () => {
        const ctx = await browser.newContext({ viewport: { width: 1280, height: 800 } });
        await ctx.route('**/*', async route => {
            const req = route.request();
            if (!req.url().includes('/api')) return route.fulfill({ contentType: 'text/html', body: html() });
            if (db.down) return route.abort();
            const p = Object.fromEntries(new URLSearchParams(req.postData()));
            asked[p.ai_op] = (asked[p.ai_op] || 0) + 1;
            const body = JSON.stringify(answer(p));
            if (hold && hold.op === p.ai_op) { const h = hold; hold = null; await h.wait; }
            return route.fulfill({ contentType: 'application/json', body }).catch(() => {});
        });
        return ctx;
    };
    const tab = async (ctx, uuid = A) => {
        const p = await ctx.newPage();
        p.on('pageerror', e => errors.push(String(e)));
        await p.goto('https://ai.test/' + (uuid ? '#c=' + uuid : ''));
        if (uuid) await p.waitForSelector('.sdai-step');
        return p;
    };
    const sees = (p, text, not) => p.waitForFunction(([t, n]) => document.getElementById('sdai').innerText.includes(t) !== !!n, [text, not], { timeout: 6000 });
    const laptop = await device(), phone = await device();
    const [one, two, far] = [await tab(laptop), await tab(laptop), await tab(phone)];
    const all = [one, two, far];

    // A message sent in one place, the answer as it is written, and the finished answer show everywhere.
    await one.fill('textarea', 'Is it live?');
    await one.keyboard.press('Enter');
    await Promise.all(all.map(p => sees(p, 'Is it live?')));
    db.draft = 'Let me look at it';
    await Promise.all(all.map(p => sees(p, 'Let me look at it')));
    say(A, 'assistant', 'Yes, it is live.'); chat(A).busy = false; db.draft = '';
    await Promise.all(all.map(p => sees(p, 'Yes, it is live.')));
    await Promise.all(all.map(p => sees(p, '28 of 30 messages left today')));
    for (const p of all) assert.equal(await p.locator('.sdai-live').count(), 0, 'no tab stays on Thinking');
    for (const p of all) assert.equal((await p.locator('#sdai').innerText()).split('Yes, it is live.').length, 2, 'the answer shows once');

    // A PIN being typed survives news from elsewhere; a wrong PIN says so; an approval shows in every tab.
    await far.fill('input[data-key]', '1234');
    say(A, 'note', 'News from elsewhere');
    await sees(far, 'News from elsewhere');
    assert.equal(await far.inputValue('input[data-key]'), '1234', 'the typed PIN is kept');
    assert.equal(await far.evaluate(() => document.activeElement.hasAttribute('data-key')), true, 'and the cursor stays in it');
    await two.fill('input[data-key]', '000000');
    await two.click('.sdai-step .is-primary');
    await sees(two, 'This PIN is not right.');
    await two.fill('input[data-key]', '123456');
    await two.click('.sdai-step .is-primary');
    await Promise.all(all.map(p => p.waitForSelector('.sdai-badge.is-applied', { timeout: 6000 })));
    for (const p of all) assert.equal(await p.locator('input[data-key]').count(), 0, 'nobody can approve it a second time');
    db.msgs[A][1].data.steps[0].state = 'undone';
    await Promise.all(all.map(p => sees(p, 'Undone')));

    // Names, new chats and the chosen hosting follow too.
    chat(A).title = 'Renamed on the phone'; chat(A).service_id = 2;
    db.chats.unshift({ uuid: C, title: 'Started elsewhere', status: 'active', service_id: 0, project: '', pinned: false, updated_at: 1798000100, busy: false }); db.msgs[C] = [];
    await Promise.all(all.map(p => sees(p, 'Renamed on the phone')));
    await Promise.all(all.map(p => sees(p, 'Started elsewhere')));
    for (const p of all) assert.equal(await p.inputValue('.sdai-account select'), '2');

    // An old answer that arrives after a newer one does not bring "Thinking" back.
    let free; hold = { op: 'poll', wait: new Promise(r => { free = r; }) };
    chat(A).busy = true; db.what = 'Checking the site';
    await sees(two, 'Checking the site');
    await one.waitForTimeout(1500);
    say(A, 'assistant', 'All checked.'); chat(A).busy = false;
    free();
    await Promise.all(all.map(p => sees(p, 'All checked.')));
    await one.waitForTimeout(2500);
    for (const p of all) assert.equal(await p.locator('.sdai-live').count(), 0);

    // The connection drops and comes back; nothing is lost.
    db.down = true;
    say(A, 'assistant', 'Written while you were offline.');
    await sees(far, 'No connection. This chat updates again when it is back.').catch(() => { throw new Error('no word about the lost connection'); });
    db.down = false;
    await Promise.all(all.map(p => sees(p, 'Written while you were offline.')));

    // Quiet pages do not draw again, and a hidden tab does not ask.
    await one.evaluate(() => { document.querySelector('.sdai-msg').setAttribute('data-mark', '1'); });
    await one.waitForTimeout(4500);
    assert.equal(await one.locator('[data-mark]').count(), 1, 'nothing changed: nothing is drawn again');
    for (const p of [one, two]) await p.close();
    await far.evaluate(() => { Object.defineProperty(document, 'hidden', { configurable: true, get: () => window.__hidden }); window.__hidden = true; document.dispatchEvent(new Event('visibilitychange')); });
    await far.waitForTimeout(500);
    const before = asked.sync;
    say(A, 'assistant', 'Sent while hidden.');
    await far.waitForTimeout(3000);
    assert.equal(asked.sync, before, 'a hidden tab is quiet');
    await far.evaluate(() => { window.__hidden = false; document.dispatchEvent(new Event('visibilitychange')); });
    await sees(far, 'Sent while hidden.');

    // Deleted elsewhere: the page leaves the chat and says why.
    db.chats = db.chats.filter(c => c.uuid !== A);
    await sees(far, 'This chat is no longer here.');
    await sees(far, 'Renamed on the phone', true);
    assert.deepEqual(errors, []);
    await browser.close();
    console.log('PASS: the AI assistant page stays in sync across tabs and browsers');
})().catch(e => { console.error('FAIL:', e); process.exit(1); });
