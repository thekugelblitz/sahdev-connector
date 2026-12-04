/* Ticket list insights and the ticket panel's reply insertion, with local fixtures. SAHDEV_PLAYWRIGHT and SAHDEV_BROWSER_EXECUTABLE as in the other UI tests. */
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { chromium } = require(process.env.SAHDEV_PLAYWRIGHT || 'playwright');
const read = p => fs.readFileSync(path.join(__dirname, '..', p), 'utf8');
const row = (id, subject) => `<tr><td><input type="checkbox"></td><td>Support</td><td><a href="supporttickets.php?action=view&id=${id}">#T${id}</a></td><td><a href="supporttickets.php?action=view&id=${id}">${subject}</a></td></tr>`;
const html = `<style>body{font-family:Arial;margin:20px}table{width:100%;border-collapse:collapse}td,th{padding:9px;border-bottom:1px solid #ddd;text-align:left}${read('ui/ticket-list.css')}</style>
<div id="contentarea"><table><thead><tr><th></th><th>Department</th><th>Ticket</th><th>Subject</th></tr></thead><tbody id="rows">${row(1, 'Calm one')}${row(2, 'Angry one')}${row(3, 'Not analyzed')}</tbody></table><div id="clock"></div></div>
<script>window.sahdevCloudTicketList={ajax:'https://list.test/ajax',token:'csrf'};${read('ui/ticket-list.js')}</script>`;
const insights = {
    1: { urgency: 'Low', sentiment_label: 'Calm', sentiment_score: 2, client_tone: 'Polite', ticket_summary: 'All fine.', analyzed_at: 'today', tags: [] },
    2: { urgency: 'Critical <img src=x onerror=window.hacked=1>', sentiment_label: 'Angry', sentiment_score: 9, client_tone: 'Angry', admin_reply_count: 2, tags: ['ai-billing', 'outage'] },
};

(async () => {
    const browser = await chromium.launch({ headless: true, executablePath: process.env.SAHDEV_BROWSER_EXECUTABLE || undefined });
    try {
        const page = await browser.newPage({ viewport: { width: 1200, height: 700 } });
        const calls = [], errors = [];
        page.on('pageerror', e => errors.push(e.message));
        page.on('dialog', d => d.accept());
        await page.route('https://list.test/**', route => {
            if (route.request().method() !== 'POST') return route.fulfill({ contentType: 'text/html', body: html });
            const field = n => (new RegExp('name="' + n + '"\\r\\n\\r\\n(.*)').exec(route.request().postData()) || [])[1];
            calls.push(field('action'));
            assert.equal(field('token'), 'csrf');
            const body = field('action') === 'analyze_single_insight' && field('ticket_id') === '3' ? { status: 'error', message: 'No credit left.' } : { status: 'success', insights, mask_to_id: {}, queue: [] };
            return route.fulfill({ contentType: 'application/json', body: JSON.stringify(body) });
        });
        const count = a => calls.filter(c => c === a).length;
        const order = () => page.locator('#rows tr').evaluateAll(r => r.map(x => x.getAttribute('data-sdv-tid')).join());
        await page.goto('https://list.test/list');
        await page.waitForSelector('.sdv-insight-panel');
        assert.equal(await page.locator('.sdv-insight-panel').count(), 2);
        assert.equal(await page.evaluate(() => window.hacked), undefined, 'AI text is never HTML');
        assert.equal(await page.locator('td:last-child .sdv-insight-panel').count(), 2, 'insights sit under the subject');

        await page.selectOption('.sdv-sort-select', 'severity:desc');
        assert.equal(await order(), '2,1,3');
        await page.selectOption('.sdv-sort-select', 'severity:asc');
        assert.equal(await order(), '1,2,3', 'tickets without an insight stay last');
        // The old observer asked again after every sort and every page change.
        for (let i = 0; i < 4; i++) { await page.evaluate(n => { document.getElementById('clock').textContent = n; }, i); await page.waitForTimeout(500); }
        assert.equal(count('get_ticket_insights'), 1, 'no request loop');
        await page.selectOption('.sdv-sort-select', 'order');
        assert.equal(await order(), '1,2,3');

        await page.evaluate(r => document.getElementById('rows').insertAdjacentHTML('beforeend', r), row(4, 'New'));
        await page.waitForTimeout(600);
        assert.equal(count('get_ticket_insights'), 2, 'new rows are asked for once');

        await page.getByRole('button', { name: 'Re-analyze this page' }).click();
        await page.waitForFunction(() => /3 of 4 analyzed\. 1 failed: No credit left\./.test(document.querySelector('.sdv-list-msg').textContent));
        assert.equal(await page.locator('.sdv-insight-panel').count(), 2, 'refreshed in place, not duplicated');
        await page.locator('.sdv-insight-summary-toggle').click();
        assert.equal(await page.locator('.sdv-insight-summary-body').isVisible(), true);
        if (process.env.SAHDEV_SHOTS) await page.screenshot({ path: process.env.SAHDEV_SHOTS + '/ticket-list.png' });

        // Reply insertion: plain text in, line breaks and special characters kept, the staff draft kept.
        const insert = read('hooks.php').replace(/\r\n/g, '\n').match(/    function sahdevCloudInsertReply\(text\) \{[\s\S]*?\n    \}\n/)[0];
        await page.setContent('<textarea id="replymessage">my draft</textarea>');
        await page.addScriptTag({ path: process.env.SAHDEV_JQUERY || require.resolve('jquery/dist/jquery.min.js') });
        await page.addScriptTag({ content: insert });
        const reply = 'Hi R&D,\n\nUse <b> here.';
        await page.evaluate(t => sahdevCloudInsertReply(t), reply);
        assert.equal(await page.locator('#replymessage').inputValue(), reply + '\n\nmy draft');
        const rich = await page.evaluate(t => {
            let content = '<p>my draft</p>';
            window.tinymce = { get: id => id === 'replymessage' ? { isHidden: () => false, getContent: () => content, setContent: c => { content = c; }, fire() {} } : null };
            sahdevCloudInsertReply(t);
            return content;
        }, reply);
        assert.equal(rich, 'Hi R&amp;D,<br><br>Use &lt;b&gt; here.<br><br><p>my draft</p>');
        assert.deepEqual(errors, []);
        console.log('PASS: ticket list insights, sorting, no request loop, failures shown, escaped AI text, reply insertion');
    } finally { await browser.close(); }
})().catch(e => { console.error(e); process.exitCode = 1; });
