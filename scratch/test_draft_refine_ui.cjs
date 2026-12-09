/* Ticket panel draft refining (ui/draft-refine.js): real panel markup and handlers, isolated API responses.
 * Paragraphs: remove, undo, edit; Copy/Insert use the edited draft; refine rounds send the edited draft and every
 * request; the thread grows; "Messages Sahdev reads" leaves replies out of the next request; Analyze starts over.
 *   node scratch/test_draft_refine_ui.cjs
 */
const fs = require('node:fs'), path = require('node:path'), assert = require('node:assert/strict');
const { chromium } = require(process.env.SAHDEV_PLAYWRIGHT || 'playwright');
const root = path.resolve(__dirname, '..'), read = p => fs.readFileSync(path.join(root, p), 'utf8');
const hook = read('hooks.php');
const template = hook.match(/\$htmlPanel = <<<HTML\r?\n([\s\S]*?)\r?\nHTML;/)[1];
const main = hook.match(/\$jsContentMain = <<<'EOT'\r?\n([\s\S]*?)\r?\nEOT;/)[1];
const { split, join } = require(path.join(root, 'ui/draft-refine.js'));

assert.deepEqual(split('Hi Rohit,\r\n\r\nPayment applied.\n  \n\n1. Open billing\n2. Pay\n\n'), ['Hi Rohit,', 'Payment applied.', '1. Open billing\n2. Pay']);
assert.equal(join(split('A\n\nB\nC')), 'A\n\nB\nC');

const drafts = [
    'Hi Rohit,\n\nYour DNS was changed in 2019 for the old server.\n\nThe payment is now applied to invoice **4471**.\n\nRegards',
    'Hello Rohit, thanks for your patience!\n\nThe payment is now applied to invoice 4471.\n\nRegards',
];
const messages = [
    { id: 31, admin: false, author: 'Rohit', date: '2026-12-02 09:00', snippet: 'Any update?', sent_by_default: true },
    { id: 12, admin: true, author: 'Asha', date: '2019-05-01 10:00', snippet: 'DNS moved to the old server', sent_by_default: false },
];

function html() {
    const values = { panelClass: 'panel panel-info', themeAttributes: ' data-sahdev-theme="light"', ticketId: '42', csrfToken: '<input type="hidden" name="token" value="fixture">', isOpenContextMode: 'false', defaultIntentVal: 'AUTO', modelSelectHtml: '', intentButtonsHtml: '' };
    return '<!doctype html><meta charset="utf-8">' + template.replace(/\{\$(\w+)\}/g, (_, k) => values[k] || '') + '<div id="replyticket"><textarea id="replymessage"></textarea></div>';
}

(async () => {
    const browser = await chromium.launch({ headless: true, executablePath: process.env.SAHDEV_BROWSER_EXECUTABLE });
    try {
        const page = await browser.newPage();
        page.setDefaultTimeout(10000);
        const errors = [], requests = [];
        page.on('pageerror', e => errors.push(e.message));
        let n = 0;
        let hold = null, release = null; // holds an analyze reply open so the loading state can be checked
        await page.route('https://refine.test/**', async route => {
            if (route.request().method() === 'GET') return route.fulfill({ contentType: 'text/html', body: html() });
            const f = Object.fromEntries(new URLSearchParams(route.request().postData()));
            requests.push(f);
            const body = { status: 'success' };
            if (f.action === 'get_payload') body.cached = false;
            if (f.action === 'analyze_ticket') { if (hold) await hold; body.data = { ROOT_CAUSE: 'x', CLIENT_REPLY: drafts[Math.min(n++, 1)] }; }
            if (f.action === 'ticket_ai_messages') body.messages = messages;
            return route.fulfill({ contentType: 'application/json', body: JSON.stringify(body) });
        });
        await page.goto('https://refine.test/ticket');
        await page.addScriptTag({ path: process.env.SAHDEV_JQUERY || require.resolve('jquery/dist/jquery.min.js') });
        await page.evaluate(() => { window.sahdevCloudAjaxUrl = 'https://refine.test/ajax'; window.sahdevCloudAutoAnalyze = false; window.sahdevCloudQualityScorer = false; window.sahdevCloudDraftRefineConfig = { ticketId: 42, ajaxUrl: 'https://refine.test/ajax' }; sessionStorage.clear(); });
        await page.addStyleTag({ content: read('ui/command-workspace.css') });
        await page.addScriptTag({ content: read('ui/command-activity.js') });
        await page.addScriptTag({ content: read('ui/draft-refine.js') });
        await page.addScriptTag({ content: main });

        const parts = () => page.locator('#sahdev-out-reply .sahdev-dr-text').allInnerTexts();
        const lastAnalyze = () => requests.filter(r => r.action === 'analyze_ticket').pop();

        await page.locator('#btn-sahdev-analyze').click();
        await page.waitForSelector('#sahdev-out-reply .sahdev-dr-part');
        assert.equal((await parts()).length, 4, 'the draft shows as paragraphs');
        assert.equal(lastAnalyze().exclude_messages, '', 'nothing left out by default');
        assert.equal(await page.locator('.sahdev-dr-part').nth(2).locator('strong').innerText(), '4471', '**bold** shows as bold');
        const overlaps = await page.evaluate(() => [...document.querySelectorAll('.sahdev-dr-part')].filter(p =>
            p.querySelector('.sahdev-dr-text').getBoundingClientRect().right > p.querySelector('.sahdev-dr-tools').getBoundingClientRect().left).length);
        assert.equal(overlaps, 0, 'the buttons never cover the text');

        // Remove the stale paragraph, undo, remove again; edit the sign-off.
        await page.locator('.sahdev-dr-part').nth(1).locator('.sahdev-dr-remove').click();
        assert.deepEqual(await parts(), ['Hi Rohit,', 'The payment is now applied to invoice 4471.', 'Regards']);
        await page.locator('.sahdev-dr-undo-link').click();
        assert.equal((await parts())[1], 'Your DNS was changed in 2019 for the old server.', 'undo puts it back in place');
        await page.locator('.sahdev-dr-part').nth(1).locator('.sahdev-dr-remove').click();
        await page.locator('.sahdev-dr-part').nth(2).locator('.sahdev-dr-edit').click();
        await page.locator('#sahdev-out-reply textarea').fill('Regards,\nAsha');
        await page.locator('#sahdev-out-reply textarea').blur();
        const edited = 'Hi Rohit,\n\nThe payment is now applied to invoice **4471**.\n\nRegards,\nAsha'; // the asterisks stay: WHMCS reads Markdown
        assert.equal(await page.evaluate(() => SahdevDraftRefine.text()), edited);

        await page.evaluate(() => insertSahdevToTinyMce());
        assert.equal(await page.locator('#replymessage').inputValue(), edited, 'Insert uses the edited draft');

        // Leave the 2019 reply out.
        await page.locator('#sahdev-dr-ctx-toggle').click();
        await page.waitForSelector('#sahdev-dr-ctx .sahdev-dr-msg');
        await page.locator('#sahdev-dr-ctx .sahdev-dr-msg[value="12"]').uncheck();
        assert.match(await page.locator('#sahdev-dr-ctx-toggle').innerText(), /1 left out/);

        // A refine round with a suggestion.
        await page.locator('.sahdev-dr-chip', { hasText: 'Warmer greeting' }).click();
        hold = new Promise(r => { release = r; });
        await page.locator('#sahdev-dr-send').click();
        // While Sahdev revises, only Redraft shows it is working; Analyze and the findings stay as they are.
        await page.waitForFunction(() => document.querySelector('#sahdev-dr-send').classList.contains('sdv-busy'));
        assert.equal(await page.locator('#btn-sahdev-analyze').evaluate(b => b.classList.contains('sdv-busy') || b.disabled), false, 'Analyze is not busy during a Redraft');
        assert.equal(await page.locator('#sahdev-loading').isVisible(), false, 'no second spinner during a Redraft');
        hold = null; release();
        await page.waitForFunction(() => document.querySelectorAll('.sahdev-dr-thread .label').length === 1);
        assert.equal(await page.locator('#sahdev-dr-send').evaluate(b => b.classList.contains('sdv-busy') || b.disabled), false, 'Redraft is ready again');
        let r = lastAnalyze();
        assert.equal(r.refine_draft, edited, 'the round sends the edited draft');
        assert.deepEqual(JSON.parse(r.refine_turns), ['Warmer greeting']);
        assert.equal(r.exclude_messages, '12');
        assert.equal(r.force_regenerate, 'true');
        assert.equal(r.refine_full, '0', 'a short ticket unless "Read the whole ticket" is ticked');
        assert.equal((await parts())[0], 'Hello Rohit, thanks for your patience!');
        await page.locator('#sahdev-dr-full').check();
        assert.equal(await page.locator('#sahdev-dr-input').inputValue(), '', 'input clears once the draft arrives');

        await page.locator('#sahdev-dr-input').fill('Sign as Asha');
        await page.locator('#sahdev-dr-send').click();
        await page.waitForFunction(() => document.querySelectorAll('.sahdev-dr-thread .label').length === 2);
        assert.deepEqual(JSON.parse(lastAnalyze().refine_turns), ['Warmer greeting', 'Sign as Asha'], 'every request so far, oldest first');
        assert.equal(lastAnalyze().refine_full, '1', 'the ticked switch is sent');
        assert.equal(await page.locator('#sahdev-dr-full').isChecked(), true, 'the switch stays ticked after the redraw');

        // A fresh Analyze starts a new thread; the left-out reply stays left out.
        await page.locator('#btn-sahdev-analyze').click();
        await page.waitForFunction(() => document.querySelectorAll('.sahdev-dr-thread .label').length === 0);
        r = lastAnalyze();
        assert.equal(r.refine_turns, undefined);
        assert.equal(r.exclude_messages, '12');

        assert.deepEqual(errors, []);
        console.log('PASS: paragraphs remove/undo/edit, Insert uses the edit, refine rounds carry the draft and the thread, left-out replies stick, Analyze starts over.');
    } finally {
        await browser.close();
    }
})().catch(e => { console.error(e); process.exit(1); });
