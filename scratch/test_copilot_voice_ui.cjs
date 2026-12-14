/* SAHDEV_PLAYWRIGHT=/path/to/playwright node scratch/test_copilot_voice_ui.cjs
 * Ops Copilot drawer voice with the browser's speech APIs replaced by stubs: no microphone or speaker is used. */
const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const path = require('node:path');
const { chromium } = require(process.env.SAHDEV_PLAYWRIGHT || 'playwright');
const root = path.join(__dirname, '..');
const html = execFileSync(process.env.SAHDEV_PHP || 'php', [path.join(__dirname, 'render_copilot_fixture.php'), 'drawer'], { encoding: 'utf8', cwd: root });
const URL = 'https://whmcs.example.test/admin/index.php';

function stubSpeech() {
    const v = window.__voice = { recs: [], spoken: [], utts: [], cancels: 0 };
    window.SpeechRecognition = undefined;
    window.webkitSpeechRecognition = class {
        constructor() { v.recs.push(this); }
        start() { this.started = true; }
        stop() { this.stopped = true; setTimeout(() => this.onend && this.onend()); }
        abort() { this.aborted = true; setTimeout(() => { this.onerror && this.onerror({ error: 'aborted' }); this.onend && this.onend(); }); }
    };
    window.__say = (finals, interim) => {
        const results = finals.map(t => Object.assign([{ transcript: t }], { isFinal: true }));
        if (interim) results.push(Object.assign([{ transcript: interim }], { isFinal: false }));
        v.recs.at(-1).onresult({ resultIndex: 0, results });
    };
    window.__end = () => v.recs.at(-1).onend();
    window.__fail = code => { const r = v.recs.at(-1); r.onerror({ error: code }); r.onend(); };
    Object.defineProperty(window, 'speechSynthesis', { configurable: true, value: {
        speak(u) { v.spoken.push(u.text); v.utts.push(u); }, cancel() { v.cancels++; },
        getVoices() { return [
            { lang: 'en-US', name: 'Microsoft Zira', voiceURI: 'zira', localService: true }, { lang: 'en-US', name: 'Microsoft David', voiceURI: 'david', localService: true },
            { lang: 'en-IN', name: 'Microsoft Heera', voiceURI: 'heera', localService: true }, { lang: 'en-IN', name: 'Microsoft Ravi', voiceURI: 'ravi', localService: true },
            { lang: 'hi-IN', name: 'Google हिन्दी', voiceURI: 'google-hi', localService: false }
        ]; }
    } });
    window.SpeechSynthesisUtterance = class { constructor(text) { this.text = text; } };
    Object.defineProperty(navigator, 'language', { configurable: true, get: () => 'en-IN' });
    // The orb's level meter: a fake microphone stream that is always loud, and a record of it being closed.
    v.tracks = [];
    Object.defineProperty(navigator, 'mediaDevices', { configurable: true, value: { getUserMedia: async () => {
        const track = { stopped: false, stop() { this.stopped = true; } }; v.tracks.push(track); return { getTracks: () => [track] };
    } } });
    window.AudioContext = class {
        createAnalyser() { return { fftSize: 0, getByteTimeDomainData(b) { b.fill(200); } }; }
        createMediaStreamSource() { return { connect() {} }; }
        close() { v.ctxClosed = (v.ctxClosed || 0) + 1; }
    };
}

(async () => {
    const browser = await chromium.launch({ headless: true, executablePath: process.env.SAHDEV_BROWSER_EXECUTABLE || undefined });
    let checks = 0;
    try {
        const context = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
        const page = await context.newPage();
        page.setDefaultTimeout(10000);
        const errors = [], requests = [], responses = [];
        page.on('pageerror', e => errors.push(e.message));
        await page.addInitScript(stubSpeech);
        await context.route('https://whmcs.example.test/**', async route => {
            const req = route.request();
            if (req.method() === 'GET') return route.fulfill({ contentType: 'text/html', body: html });
            const fields = {};
            for (const m of req.postData().matchAll(/name="([^"]+)"\r\n\r\n([\s\S]*?)\r\n--/g)) fields[m[1]] = m[2];
            requests.push(fields);
            const res = responses.shift() || { success: true, reply: 'ok' };
            if (res.delay) await new Promise(r => setTimeout(r, res.delay));
            await route.fulfill({ contentType: 'application/json', body: JSON.stringify(res) });
        });
        const state = () => page.locator('#sdv-copilot-drawer').getAttribute('data-sdv-voice');
        const voice = () => page.evaluate(() => ({ spoken: window.__voice.spoken.slice(), cancels: window.__voice.cancels, recs: window.__voice.recs.length }));
        const finishSpeaking = () => page.evaluate(() => window.__voice.utts.forEach(u => u.onend && u.onend()));

        await page.goto(URL);
        await page.locator('#sdv-copilot-launcher').click();
        await page.waitForFunction(() => document.getElementById('sdv-copilot-drawer').classList.contains('sdv-open'));
        assert.equal(await state(), 'idle');
        assert.equal(await page.locator('#sdv-copilot-mic').isVisible(), true);
        assert.equal(await page.locator('#sdv-copilot-mic').getAttribute('aria-label'), 'Speak to Copilot');
        assert.equal(await page.locator('#sdv-copilot-voice-stop').isVisible(), false);
        assert.equal(await page.locator('#sdv-copilot-read-toggle').getAttribute('aria-pressed'), 'false');
        checks++;

        // Speak: interim words show in the box, the final words send through the normal chat, and the reply is read aloud.
        await page.locator('#sdv-copilot-mic').focus();
        await page.keyboard.press('Enter'); // keyboard reaches the mic like a click
        assert.equal(await state(), 'listening');
        assert.equal(await page.locator('#sdv-copilot-mic').getAttribute('aria-pressed'), 'true');
        const rec = await page.evaluate(() => { const r = window.__voice.recs[0]; return { lang: r.lang, interim: r.interimResults, continuous: r.continuous, started: r.started }; });
        assert.deepEqual(rec, { lang: 'en-IN', interim: true, continuous: false, started: true });
        await page.evaluate(() => window.__say([], 'show overdue'));
        assert.equal(await page.locator('#sdv-copilot-input').inputValue(), 'show overdue');
        checks += 2;
        responses.push({ delay: 300, success: true, reply: '## Overdue invoices\n**Two** invoices are overdue\n- First is #75992\n```sql\nSELECT * FROM tblinvoices\n```\n| Invoice | Total |\n|---|---|\n| #1 | 5 |\nSee [the list](invoices.php) now.', result_cards: [{ kind: 'records', title: 'Invoices', columns: ['Invoice'], rows: [] }] });
        await page.evaluate(() => { window.__say(['show overdue invoices']); window.__end(); });
        await page.waitForFunction(() => document.getElementById('sdv-copilot-drawer').getAttribute('data-sdv-voice') === 'thinking');
        await page.waitForFunction(() => window.__voice.spoken.length > 0);
        assert.equal(requests.at(-1).action, 'copilot_send_message');
        assert.equal(requests.at(-1).message, 'show overdue invoices');
        assert.equal((await voice()).spoken.join(' '), "Overdue invoices. Two invoices are overdue. First is #75992. See the list now. I've put the details on screen.");
        assert.equal(await state(), 'speaking');
        assert.equal(await page.locator('#sdv-copilot-voice-stop').isVisible(), true);
        await finishSpeaking();
        assert.equal(await state(), 'idle');
        assert.equal(await page.locator('#sdv-copilot-voice-stop').isVisible(), false);
        checks += 3;

        // A typed turn is not read aloud while the toggle is off.
        let before = (await voice()).spoken.length;
        responses.push({ success: true, reply: 'Typed reply' });
        await page.locator('#sdv-copilot-input').fill('typed question');
        await page.locator('#sdv-copilot-input').press('Enter');
        await page.waitForFunction(() => document.querySelector('#sdv-copilot-msgs').textContent.includes('Typed reply'));
        assert.equal((await voice()).spoken.length, before);
        assert.equal(await state(), 'idle');
        checks++;

        // "Read replies aloud" is remembered per admin; Stop cuts the reading.
        await page.locator('#sdv-copilot-read-toggle').click();
        assert.equal(await page.locator('#sdv-copilot-read-toggle').getAttribute('aria-pressed'), 'true');
        const stored = await page.evaluate(() => Object.keys(localStorage).filter(k => /^sdv_admin_\d+_copilot_read_aloud$/.test(k)).map(k => localStorage.getItem(k)));
        assert.deepEqual(stored, ['1']);
        responses.push({ success: true, reply: 'First sentence. ' + 'Second sentence goes on, and on, '.repeat(12) + 'until it ends.' });
        await page.locator('#sdv-copilot-input').fill('typed with toggle');
        await page.locator('#sdv-copilot-input').press('Enter');
        await page.waitForFunction(n => window.__voice.spoken.length > n, before);
        const parts = (await voice()).spoken.slice(before);
        assert.equal(parts[0], 'First sentence.');
        assert.ok(parts.length >= 3 && parts.every(p => p.length <= 201), 'long replies are queued in short pieces');
        let cancels = (await voice()).cancels;
        await page.locator('#sdv-copilot-voice-stop').click();
        assert.ok((await voice()).cancels > cancels);
        assert.equal(await state(), 'idle');
        assert.equal(await page.locator('#sdv-copilot-voice-stop').isVisible(), false);
        checks += 3;

        // Reloaded page keeps the toggle.
        await page.reload();
        assert.equal(await page.locator('#sdv-copilot-read-toggle').getAttribute('aria-pressed'), 'true');
        await page.locator('#sdv-copilot-launcher').click();
        await page.waitForFunction(() => document.getElementById('sdv-copilot-drawer').classList.contains('sdv-open'));
        await page.locator('#sdv-copilot-read-toggle').click();
        assert.equal(await page.locator('#sdv-copilot-read-toggle').getAttribute('aria-pressed'), 'false');
        checks++;

        // Pressing the mic while a reply is read stops the reading.
        responses.push({ success: true, reply: 'Reading this.' });
        await page.locator('#sdv-copilot-mic').click();
        await page.evaluate(() => { window.__say(['hello']); window.__end(); });
        await page.waitForFunction(() => window.__voice.spoken.includes('Reading this.'));
        cancels = (await voice()).cancels;
        await page.locator('#sdv-copilot-mic').click();
        assert.ok((await voice()).cancels > cancels);
        assert.equal(await state(), 'listening');
        await page.locator('#sdv-copilot-mic').click(); // second click stops; nothing heard, nothing sent
        await page.waitForFunction(() => document.getElementById('sdv-copilot-drawer').getAttribute('data-sdv-voice') === 'idle');
        assert.match(await page.locator('#sdv-copilot-voice-note').textContent(), /didn't hear anything/);
        checks += 2;

        // A spoken "yes" only sends a chat message: it never confirms a pending action, and the password box stays untouched.
        responses.push({ success: true, reply: 'Plan ready.', action_cards: [{ status: 'pending', can_execute: true, requires_password: true, proposal_id: 'prop_voice', action_key: 'client_delete_note', params: {}, session_id: 1, title: 'Delete note' }] });
        await page.locator('#sdv-copilot-input').fill('prepare delete');
        await page.locator('#sdv-copilot-input').press('Enter');
        await page.locator('#sdv-copilot-msgs .sdv-btn-confirm').waitFor();
        responses.push({ success: true, reply: 'Press Confirm to run it.' });
        await page.locator('#sdv-copilot-mic').click();
        await page.evaluate(() => { window.__say(['yes']); window.__end(); });
        await page.waitForFunction(() => document.querySelector('#sdv-copilot-msgs').textContent.includes('Press Confirm to run it.'));
        assert.equal(requests.filter(r => r.action === 'copilot_execute_op').length, 0);
        assert.equal(requests.at(-1).message, 'yes');
        assert.equal(await page.locator('#sdv-copilot-msgs .copilot-admin-password').inputValue(), '');
        assert.equal(await page.locator('#sdv-copilot-msgs .sdv-btn-confirm').count(), 1);
        await finishSpeaking();
        checks += 2;

        // Typing while the mic is on takes over: no send, the words stay to edit.
        const sent = requests.length;
        await page.locator('#sdv-copilot-mic').click();
        await page.evaluate(() => window.__say([], 'restart the'));
        await page.locator('#sdv-copilot-input').press('End');
        await page.waitForFunction(() => document.getElementById('sdv-copilot-drawer').getAttribute('data-sdv-voice') === 'idle');
        await page.waitForTimeout(50);
        assert.equal(requests.length, sent);
        assert.equal(await page.locator('#sdv-copilot-input').inputValue(), 'restart the');
        assert.match(await page.locator('#sdv-copilot-voice-note').textContent(), /Edit the text/);
        await page.locator('#sdv-copilot-input').fill('');
        checks++;

        // Plain-words errors.
        for (const [code, words] of [['not-allowed', /blocked for this site.*Allow/], ['no-speech', /didn't hear anything/], ['network', /internet/], ['audio-capture', /No microphone/]]) {
            await page.locator('#sdv-copilot-mic').click();
            await page.evaluate(c => window.__fail(c), code);
            assert.match(await page.locator('#sdv-copilot-voice-note').textContent(), words, code);
            assert.equal(await state(), 'idle');
            assert.equal(await page.locator('#sdv-copilot-mic').getAttribute('aria-pressed'), 'false');
        }
        assert.equal(requests.length, sent);
        checks += 4;

        // Closing the drawer stops listening and speaking.
        await page.locator('#sdv-copilot-mic').click();
        await page.keyboard.press('Escape');
        await page.waitForTimeout(50);
        assert.equal(await state(), 'idle');
        assert.equal(await page.evaluate(() => window.__voice.recs.at(-1).aborted), true);
        checks++;

        // Voice settings: female and male voices for the language, kept per admin; another language changes listening too.
        await page.locator('#sdv-copilot-launcher').click();
        await page.waitForFunction(() => document.getElementById('sdv-copilot-drawer').classList.contains('sdv-open'));
        assert.equal(await page.locator('#sdv-copilot-voice-panel').isVisible(), false);
        await page.locator('#sdv-copilot-voice-settings').click();
        assert.equal(await page.locator('#sdv-copilot-voice-settings').getAttribute('aria-expanded'), 'true');
        assert.equal(await page.locator('#sdv-copilot-voice-panel').isVisible(), true);
        const groups = await page.locator('#sdv-copilot-voice-pick optgroup').evaluateAll(gs => gs.map(g => g.label + ': ' + [...g.children].map(o => o.textContent).join(', ')));
        assert.deepEqual(groups, ['Female voices: Microsoft Heera, Microsoft Zira', 'Male voices: Microsoft Ravi, Microsoft David']);
        assert.ok((await page.locator('#sdv-copilot-voice-lang option').allTextContents()).some(t => t.includes('hi-IN')));
        await page.locator('#sdv-copilot-voice-pick').selectOption('ravi');
        await page.locator('#sdv-copilot-voice-test').click();
        assert.equal(await page.evaluate(() => window.__voice.utts.at(-1).voice.name), 'Microsoft Ravi');
        await page.evaluate(() => window.__voice.utts.forEach(u => u.onend && u.onend()));
        await page.reload();
        await page.locator('#sdv-copilot-launcher').click();
        await page.locator('#sdv-copilot-voice-settings').click();
        assert.equal(await page.locator('#sdv-copilot-voice-pick').inputValue(), 'ravi');
        await page.locator('#sdv-copilot-voice-lang').selectOption('hi-IN');
        assert.equal(await page.locator('#sdv-copilot-voice-pick').inputValue(), '');
        assert.deepEqual(await page.locator('#sdv-copilot-voice-pick optgroup').evaluateAll(gs => gs.map(g => g.label)), ['Other voices']);
        const saved = await page.evaluate(() => Object.keys(localStorage).filter(k => /^sdv_admin_\d+_copilot_voice$/.test(k)).map(k => JSON.parse(localStorage.getItem(k))));
        assert.deepEqual(saved, [{ voice: '', lang: 'hi-IN' }]);
        checks += 4;

        // The Siri orb shows while listening, swells with the microphone level, and the level meter closes when listening ends.
        assert.equal(await page.locator('.sdv-vorb-row').isVisible(), false);
        await page.locator('#sdv-copilot-mic').click();
        assert.equal(await page.evaluate(() => window.__voice.recs.at(-1).lang), 'hi-IN');
        assert.equal(await page.locator('.sdv-vorb-row').isVisible(), true);
        await page.waitForFunction(() => parseFloat(document.getElementById('sdv-copilot-orb').style.getPropertyValue('--sdv-level')) > 0.5);
        await page.locator('#sdv-copilot-mic').click();
        await page.waitForFunction(() => document.getElementById('sdv-copilot-drawer').getAttribute('data-sdv-voice') === 'idle');
        assert.equal(await page.locator('.sdv-vorb-row').isVisible(), false);
        assert.equal(await page.evaluate(() => window.__voice.tracks.every(t => t.stopped) && window.__voice.ctxClosed > 0), true);
        assert.equal(await page.evaluate(() => document.getElementById('sdv-copilot-orb').style.getPropertyValue('--sdv-level')), '0.000');
        await page.keyboard.press('Escape');
        checks += 3;

        // Firefox has no recognition: the mic is hidden and the box says where voice works. Reading aloud still works.
        const ff = await context.newPage();
        await ff.addInitScript(() => { window.SpeechRecognition = undefined; window.webkitSpeechRecognition = undefined; });
        await ff.goto(URL);
        assert.equal(await ff.locator('#sdv-copilot-mic').count(), 1);
        assert.equal(await ff.locator('#sdv-copilot-mic').isHidden(), true);
        assert.equal(await ff.locator('#sdv-copilot-input').getAttribute('title'), 'Voice works in Chrome and Edge');
        assert.equal(await ff.locator('#sdv-copilot-read-toggle').isHidden(), false);
        checks++;

        // Reduced motion: no voice animation runs.
        await page.emulateMedia({ reducedMotion: 'reduce' });
        await page.locator('#sdv-copilot-launcher').click();
        await page.locator('#sdv-copilot-mic').click();
        assert.equal(await page.locator('#sdv-copilot-drawer .sdv-copilot-status-dot').evaluate(el => getComputedStyle(el).animationName), 'none');
        await page.keyboard.press('Escape');
        checks++;

        assert.deepEqual(errors, [], 'No browser runtime errors');
        console.log(`PASS: ${checks} Copilot voice checks (mic, live words, send, read aloud, card line, toggle memory, stop, long replies, spoken yes never confirms, take over by typing, errors, close, voice and language settings, live orb, Firefox, reduced motion).`);
    } finally { await browser.close(); }
})().catch(error => { console.error(error.stack || error.message); process.exitCode = 1; });
