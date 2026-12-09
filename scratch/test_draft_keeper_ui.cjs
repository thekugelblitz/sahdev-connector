/* Unsent text kept per admin in this browser (ui/draft-keeper.js): fixture pages on a fake origin, real reloads. */
const fs = require('node:fs'), path = require('node:path'), assert = require('node:assert/strict');
const {chromium} = require(process.env.SAHDEV_PLAYWRIGHT || 'playwright');
const keeper = fs.readFileSync(path.resolve(__dirname, '..', 'ui/draft-keeper.js'), 'utf8');
const base = 'https://drafts.test/admin/';
const pages = {
    'supporttickets.php': (q) => q.get('action') === 'open'
        ? '<form method="post" action="supporttickets.php?action=open&userid=' + (q.get('userid') || '') + '"><input name="subject"><textarea name="message"></textarea></form>'
        : '<form id="frmAddTicketReply" method="post" action="supporttickets.php?action=view&id=' + q.get('id') + '"><textarea id="replymessage" name="message"></textarea><button>Send</button></form>'
          + '<input type="hidden" id="sahdev_ticket_id" value="' + q.get('id') + '"><textarea id="sahdev_instruction"></textarea>'
          + '<textarea id="prefilled" data-sdv-draft="prefilled">Page text</textarea>',
    'addonmodules.php': () => '<textarea id="sdv-copilot-input"></textarea><div id="later"></div>',
};
let admin = 1;
(async () => {
    const browser = await chromium.launch({headless: true, executablePath: process.env.SAHDEV_BROWSER_EXECUTABLE});
    try {
        const page = await browser.newPage(), errors = [];
        page.on('pageerror', e => errors.push(e.message));
        await page.route(base + '**', route => {
            const url = new URL(route.request().url()), file = url.pathname.split('/').pop();
            const body = (pages[file] || (() => ''))(url.searchParams);
            route.fulfill({contentType: 'text/html', body: '<!doctype html><body>' + body + '<script>window.sahdevDraftAdmin=' + admin + ';' + keeper + '</script></body>'});
        });
        const ticket = base + 'supporttickets.php?action=view&id=5';
        const value = sel => page.$eval(sel, el => el.value);
        const kept = () => page.evaluate(() => Object.keys(localStorage).filter(k => k.startsWith('sdv_draft_')).sort());
        const note = () => page.$$eval('.sdv-draft-note', n => n.length);
        const pause = () => page.waitForTimeout(400);

        // Typed text comes back after leaving and returning, with a Discard link.
        await page.goto(ticket);
        await page.fill('#replymessage', 'Hello, I checked your DNS');
        await page.fill('#sahdev_instruction', 'Mention the TTL');
        await pause();
        await page.goto(base + 'addonmodules.php');
        await page.goto(ticket);
        assert.equal(await value('#replymessage'), 'Hello, I checked your DNS', 'reply box restored');
        assert.equal(await value('#sahdev_instruction'), 'Mention the TTL', 'Sahdev instruction restored');
        assert.equal(await note(), 2, 'each restored box says so');
        assert.deepEqual(await kept(), ['sdv_draft_1_ticket-instruction-5', 'sdv_draft_1_ticket-reply-5'], 'keys per admin and ticket; untouched page text not kept');

        // Another ticket and another admin see nothing.
        await page.goto(base + 'supporttickets.php?action=view&id=6');
        assert.equal(await value('#replymessage'), '', 'another ticket starts empty');
        admin = 2;
        await page.goto(ticket);
        assert.equal(await value('#replymessage'), '', 'another admin on this browser sees nothing');
        admin = 1;

        // Erasing the text is discarding it.
        await page.goto(ticket);
        await page.fill('#replymessage', '');
        await pause();
        await page.reload();
        assert.equal(await value('#replymessage'), '', 'erased text stays gone');
        assert.equal(await value('#sahdev_instruction'), 'Mention the TTL', 'the other box keeps its text');

        // Discard link.
        await page.click('.sdv-draft-note a');
        await page.reload();
        assert.equal(await value('#sahdev_instruction'), '', 'Discard forgets the text');

        // Leaving straight after typing (before the 300 ms save) keeps it too.
        await page.fill('#replymessage', 'Quick text');
        await page.goto(base + 'addonmodules.php');
        await page.goto(ticket);
        assert.equal(await value('#replymessage'), 'Quick text', 'text typed just before leaving is kept');

        // Sending the form forgets it.
        await Promise.all([page.waitForNavigation(), page.click('form button')]);
        assert.equal(await value('#replymessage'), '', 'a sent reply is not restored');
        assert.equal(await note(), 0);

        // A script that empties the box after sending (Copilot) drops the draft on the way out.
        await page.goto(base + 'addonmodules.php');
        await page.fill('#sdv-copilot-input', 'list unpaid invoices');
        await pause();
        await page.evaluate(() => { document.getElementById('sdv-copilot-input').value = ''; });
        await page.goto(ticket);
        await page.goto(base + 'addonmodules.php');
        assert.equal(await value('#sdv-copilot-input'), '', 'sent Copilot text is not restored');

        // Boxes added later (Autopilot editor, live chat) restore through the API and attribute.
        await page.evaluate(() => SahdevDrafts.set('autopilot-note-10', 'My edit'));
        await page.evaluate(() => { const t = document.createElement('textarea'); t.id = 'late'; t.setAttribute('data-sdv-draft', 'autopilot-note-10'); document.getElementById('later').appendChild(t); });
        await page.waitForFunction(() => document.getElementById('late').value === 'My edit');
        await page.evaluate(() => { const t = document.createElement('textarea'); t.value = 'Server body'; document.body.appendChild(t); SahdevDrafts.attach(t, 'autopilot-note-10', true); window.late2 = t; });
        assert.equal(await page.evaluate(() => window.late2.value), 'My edit', 'attach with prefer replaces the page text');
        await page.evaluate(() => SahdevDrafts.clear('autopilot-note-10'));
        assert.equal(await page.evaluate(() => SahdevDrafts.get('autopilot-note-10')), '', 'clear forgets it');

        // Open Ticket: per client.
        await page.goto(base + 'supporttickets.php?action=open&userid=3');
        await page.fill('input[name="subject"]', 'Renewal');
        await page.fill('textarea[name="message"]', 'Your domain renews soon');
        await pause();
        await page.reload();
        assert.equal(await value('input[name="subject"]'), 'Renewal');
        assert.equal(await value('textarea[name="message"]'), 'Your domain renews soon');
        await page.goto(base + 'supporttickets.php?action=open&userid=4');
        assert.equal(await value('textarea[name="message"]'), '', 'another client starts empty');

        // Old drafts expire after 7 days.
        await page.evaluate(() => localStorage.setItem('sdv_draft_1_ticket-reply-9', JSON.stringify({at: Date.now() - 8 * 864e5, v: 'old'})));
        await page.goto(base + 'supporttickets.php?action=view&id=9');
        assert.equal(await value('#replymessage'), '', 'a week-old draft is dropped');

        assert.deepEqual(errors, []);
        console.log('PASS: draft keeper');
    } finally {
        await browser.close();
    }
})().catch(e => { console.error(e); process.exit(1); });
