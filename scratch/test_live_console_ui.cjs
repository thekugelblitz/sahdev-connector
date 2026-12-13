/* Live console behaviour in a real browser with a fake server. Needs only Chrome: SAHDEV_CHROME=/path/to/chrome node scratch/test_live_console_ui.cjs */
const { execFileSync } = require('node:child_process');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');

const chrome = process.env.SAHDEV_CHROME || ['C:/Program Files/Google/Chrome/Application/chrome.exe', '/usr/bin/google-chrome', '/opt/pw-browsers/chromium'].find(p => fs.existsSync(p));
if (!chrome) { console.error('Chrome not found; set SAHDEV_CHROME.'); process.exit(1); }

/* Runs in the page. `server` answers the console's requests; `sent` records them. */
function fakeServer() {
    window.sent = [];
    window.server = {
        down: false, sendDelay: 0, sendFails: false,
        sessions: {
            a: { id: 1, uuid: 'a', client_name: 'Dana <img src=x onerror=window.hacked=1>', source_page: 'javascript:window.hacked=1', source_domain: 'shop.test', status: 'active', summon_status: 'none' },
            b: { id: 2, uuid: 'b', client_name: 'Guest B', source_page: 'https://x.test/"onmouseover="window.hacked=1', source_domain: 'x.test', status: 'active', summon_status: 'requested' },
        },
        messages: { a: [{ id: 1, sender_type: 'user', sender_name: 'Dana', text: 'ok' }, { id: 2, sender_type: 'user', sender_name: 'Dana', text: 'ok' }, { id: 3, sender_type: 'staff', sender_name: 'Asha', text: 'Hello' }], b: [{ id: 4, sender_type: 'user', sender_name: 'B', text: '<b>need a person</b> **now**' }] },
    };
    const state = s => Object.assign({ client_id: 0, assigned_admin_id: 0, active_admin_ids: [], last_message: 'ok', last_sender_type: 'user', last_message_at: 'now', raw_last_message_at: '2026-01-01' }, s);
    const reply = (body, status = 200) => new Response(typeof body === 'string' ? body : JSON.stringify(body), { status });
    window.fetch = async (url, init) => {
        const q = new URL(url, 'http://h/').searchParams, action = q.get('action'), body = new URLSearchParams((init && init.body) || '');
        sent.push({ action, method: init.method || 'GET', token: body.get('token'), body: Object.fromEntries(body), query: Object.fromEntries(q) });
        if (server.down) throw new TypeError('offline');
        if (server.signedOut) return reply('<html>login</html>');
        const uuid = q.get('selected_uuid');
        switch (action) {
            case 'admin_live_console_poll': {
                const after = Number(q.get('after_msg_id') || 0);
                return reply({ status: 'success', server_time: '2026-01-01 00:00:00', sessions: q.get('with_list') === '1' ? Object.values(server.sessions).map(state) : null,
                    selected_session: uuid && server.sessions[uuid] ? state(server.sessions[uuid]) : null, messages: uuid ? (server.messages[uuid] || []).filter(m => m.id > after || m.changed) : [] });
            }
            case 'admin_live_console_canned_responses': return reply({ status: 'success', responses: [{ id: 5, title: 'Greeting', shortcut: '/hi', text: 'Hi there', category: 'General', is_custom: true }, { id: 1001, title: 'Bye', shortcut: '/bye', text: 'Bye', is_custom: false }] });
            case 'admin_live_console_account_info': return reply({ status: 'success', is_client: false, session_info: { source_domain: 'shop.test', ip_address: '1.2.3.4' } });
            case 'admin_live_console_send':
                await new Promise(r => setTimeout(r, server.sendDelay));
                if (server.sendFails) return reply({ status: 'error', error: 'Session not found.' });
                return reply({ status: 'success', success: true });
            case 'admin_live_console_suggest_reply': await new Promise(r => setTimeout(r, 300)); return reply({ status: 'success', draft: 'AI draft for a' });
            default: return reply({ status: 'success', success: true, tid: 'T1', ticket_id: 9 });
        }
    };
}

async function scenario() {
    const out = [];
    const wait = ms => new Promise(r => setTimeout(r, ms));
    const $ = s => document.querySelector(s);
    const check = (name, ok) => out.push((ok ? 'ok   ' : 'FAIL ') + name);
    const type = t => { const i = $('#sdv-lc-input'); i.value = t; i.selectionStart = i.selectionEnd = t.length; i.dispatchEvent(new Event('input', { bubbles: true })); };
    const key = k => $('#sdv-lc-input').dispatchEvent(new KeyboardEvent('keydown', { key: k, bubbles: true, cancelable: true }));
    const count = a => sent.filter(x => x.action === 'admin_live_console_' + a).length;
    try {
        await wait(200);
        const items = [...document.querySelectorAll('.sdv-lc-item')];
        check('waiting visitor is first', items.length === 2 && items[0].dataset.uuid === 'b');
        check('list is clickable after a summon alert', (items[1].click(), await wait(200), $('#sdv-lc-head').hidden === false));
        check('repeated messages all show', document.querySelectorAll('.sdv-lc-msg').length === 3);
        check('javascript: page is not a link', !$('#sdv-lc-who a'));

        const picker = $('#sdv-lc-timer'); picker.value = '5';
        await wait(2500);
        check('polling keeps the takeover timer choice', $('#sdv-lc-timer') === picker && picker.value === '5');
        check('thread polls skip the list', sent.some(x => x.query.with_list === '0' && x.query.changed_since === '2026-01-01 00:00:00'));

        type('Yes /h'); check('shortcut popup opens', !$('#sdv-lc-popup').hidden);
        key('Enter'); check('shortcut inserts the text in place', $('#sdv-lc-input').value === 'Yes Hi there ');
        check('picking a shortcut does not send', count('send') === 0);

        type('draft for a'); $('[data-uuid=b]').click(); await wait(200);
        check('a draft never follows to another chat', $('#sdv-lc-input').value === '');
        check('message text is escaped', $('#sdv-lc-m4 .sdv-lc-text').textContent === '<b>need a person</b> now' && !$('#sdv-lc-m4 b'));
        check('message Markdown is formatted', $('#sdv-lc-m4 .sdv-lc-text strong')?.textContent === 'now');
        check('page address cannot add attributes', $('#sdv-lc-who a') && !$('#sdv-lc-who a').hasAttribute('onmouseover'));
        $('[data-uuid=a]').click(); await wait(200);
        check('the draft is back in its own chat', $('#sdv-lc-input').value === 'draft for a');

        type(''); $('#sdv-lc-suggest').click(); $('[data-uuid=b]').click(); await wait(500);
        check('a late AI draft stays out of the open chat', $('#sdv-lc-input').value === '');
        $('[data-uuid=a]').click(); await wait(200);
        check('the AI draft waits in the chat it was asked for', $('#sdv-lc-input').value === 'AI draft for a');

        server.sendDelay = 200; type('one'); key('Enter'); key('Enter'); await wait(50); type('two'); await wait(400);
        check('double Enter sends once', count('send') === 1);
        check('text typed while sending stays', $('#sdv-lc-input').value === 'two');
        check('POSTs carry the CSRF token', sent.filter(x => x.method === 'POST').every(x => x.token === 'fixture-csrf'));
        server.sendFails = true; type('keep me'); key('Enter'); await wait(400);
        check('a refused send keeps the text and says why', $('#sdv-lc-input').value === 'keep me' && /Not sent.*Session not found/.test($('#sdv-lc-notice').textContent));

        server.messages.a[2] = { id: 3, sender_type: 'staff', sender_name: 'Asha', text: 'Edited', is_edited: true, changed: true }; await wait(2300);
        check('an edit elsewhere updates the open thread', $('#sdv-lc-m3 .sdv-lc-text').textContent === 'Edited');
        server.messages.a[2] = { id: 3, sender_type: 'staff', text: '', is_deleted: true, is_silent: true, changed: true }; await wait(2300);
        check('a silent delete removes the message', !$('#sdv-lc-m3'));

        $('[data-do=ticket]').click();
        check('ticket form asks a guest for an email', $('#sdv-lc-ticket').open && $('#sdv-lc-t-email').required);
        $('#sdv-lc-ticket [data-close]').click();
        $('#sdv-lc-canned').click(); await wait(100);
        check('WHMCS replies cannot be edited here', document.querySelectorAll('[data-canned=use]').length === 2 && document.querySelectorAll('[data-canned=edit]').length === 1);
        $('#sdv-lc-library [data-close]').click();

        server.down = true; await wait(2500);
        check('an outage is shown', $('#sdv-lc-conn').dataset.state === 'retry');
        server.down = false; await wait(9000);
        check('polling recovers', $('#sdv-lc-conn').dataset.state === 'live');
        server.signedOut = true; await wait(2500);
        const polls = count('poll'); await wait(3000);
        check('a lost WHMCS session stops polling and says so', $('#sdv-lc-conn').dataset.state === 'signedout' && count('poll') === polls);
        check('no injected code ran', !window.hacked);
    } catch (e) { out.push('FAIL ' + e.stack); }
    const pre = document.createElement('pre');
    pre.id = 'result';
    pre.textContent = out.join('\n');
    document.body.appendChild(pre);
}

const php = process.env.SAHDEV_PHP || 'php';
const html = execFileSync(php, [path.join(__dirname, 'render_live_console_fixture.php')], { encoding: 'utf8' });
const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'sahdev-console-'));
const file = path.join(dir, 'console.html');
fs.writeFileSync(file, html.replace('<!--head-->', () => `<script>(${fakeServer})();</script>`).replace('</body>', () => `<script>(${scenario})();</script></body>`));
try {
    const dom = execFileSync(chrome, ['--headless=new', '--disable-gpu', '--no-sandbox', '--window-size=1600,900', '--user-data-dir=' + path.join(dir, 'profile'), '--virtual-time-budget=60000', '--dump-dom', 'file:///' + file.replace(/\\/g, '/')], { encoding: 'utf8', stdio: ['ignore', 'pipe', 'ignore'], timeout: 120000, maxBuffer: 1 << 26 });
    const result = (/<pre id="result">([\s\S]*?)<\/pre>/.exec(dom) || [])[1] || 'FAIL no result from the page';
    console.log(result);
    if (/FAIL/.test(result)) process.exitCode = 1;
    else console.log('PASS: live console UI');
} finally {
    fs.rmSync(dir, { recursive: true, force: true, maxRetries: 5, retryDelay: 200 });
}
