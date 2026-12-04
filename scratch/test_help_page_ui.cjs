/* Help page tabs, links into guides and search, on the page PHP renders. SAHDEV_PLAYWRIGHT and SAHDEV_BROWSER_EXECUTABLE as in the other UI tests; SAHDEV_SHOTS=<dir> saves screenshots. */
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { execFileSync } = require('node:child_process');
const { chromium } = require(process.env.SAHDEV_PLAYWRIGHT || 'playwright');
const root = path.join(__dirname, '..');
const page = tab => execFileSync('php', [path.join(__dirname, 'test_help_page.php'), 'html', tab], { encoding: 'utf8' });
const theme = fs.readFileSync(path.join(root, 'ui/admin-theme.css'), 'utf8');
const wrap = (body, mode) => `<!doctype html><meta charset="utf-8"><style>body{margin:0;padding:20px;font-family:Arial}${theme}.sr-only{position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0,0,0,0)}</style><div class="sahdev-ui" data-sahdev-theme="${mode}" style="background:var(--sdv-bg);min-height:100vh;padding:20px">${body}</div>`;

(async () => {
    const browser = await chromium.launch({ headless: true, executablePath: process.env.SAHDEV_BROWSER_EXECUTABLE || undefined });
    try {
        const p = await browser.newPage({ viewport: { width: 1200, height: 900 } });
        const errors = [];
        p.on('pageerror', e => errors.push(e.message));
        const visible = () => p.locator('[role="tabpanel"]:not([hidden])').getAttribute('id');
        await p.route('https://help.test/**', route => route.fulfill({ contentType: 'text/html', body: (q => wrap(page(q.get('tab') || 'start'), q.get('mode') || 'white'))(new URL(route.request().url()).searchParams) }));

        await p.goto('https://help.test/?tab=start');
        assert.equal(await visible(), 'sdv-help-start');
        if (process.env.SAHDEV_SHOTS) await p.screenshot({ path: process.env.SAHDEV_SHOTS + '/help-start.png', fullPage: true });

        await p.getByRole('tab', { name: 'FAQ' }).click();
        assert.equal(await visible(), 'sdv-help-faq');
        assert.match(p.url(), /#faq$/);
        await p.keyboard.press('ArrowRight');
        assert.equal(await visible(), 'sdv-help-changes', 'arrow keys move between tabs');
        assert.equal(await p.locator('.sdv-help-release').first().locator('.sdv-help-release-ver').textContent(), await p.locator('.sdv-help-version').textContent().then(t => t + ' · installed'));
        if (process.env.SAHDEV_SHOTS) await p.screenshot({ path: process.env.SAHDEV_SHOTS + '/help-changes.png', fullPage: true });

        // A link to a guide opens its tab and expands it.
        await p.getByRole('tab', { name: 'Start here' }).click();
        await p.getByRole('link', { name: 'Reply to a ticket with AI' }).click();
        assert.equal(await visible(), 'sdv-help-guides');
        assert.equal(await p.locator('#guide-ticket').getAttribute('open'), '');

        // Search covers guides, FAQ and glossary at once, and says when nothing matches.
        await p.fill('#sdv-help-q', 'phone ring');
        const shown = await p.locator('[data-search]:not([hidden])').evaluateAll(els => els.map(e => e.closest('[role="tabpanel"]').id));
        assert.ok(shown.includes('sdv-help-faq') && shown.includes('sdv-help-guides'), 'matches from several sections: ' + shown);
        assert.match(await p.locator('#sdv-help-results').textContent(), /^\d+ results?$/);
        assert.equal(await p.locator('[data-search]:not([hidden]) summary').first().evaluate(s => s.parentElement.open), true, 'matches open');
        if (process.env.SAHDEV_SHOTS) await p.screenshot({ path: process.env.SAHDEV_SHOTS + '/help-search.png', fullPage: true });
        await p.fill('#sdv-help-q', 'zzqx');
        assert.match(await p.locator('#sdv-help-results').textContent(), /Nothing matches/);
        await p.press('#sdv-help-q', 'Escape');
        assert.equal(await p.locator('#sdv-help-results').isHidden(), true);
        assert.equal(await visible(), 'sdv-help-guides', 'clearing search returns to the tab');

        await p.goto('https://help.test/?tab=changelog#faq');
        assert.equal(await visible(), 'sdv-help-faq', 'hash wins over ?tab');

        for (const mode of ['dark', 'black']) {
            await p.goto('https://help.test/?tab=about&mode=' + mode);
            assert.equal(await visible(), 'sdv-help-about');
            if (process.env.SAHDEV_SHOTS) await p.screenshot({ path: `${process.env.SAHDEV_SHOTS}/help-about-${mode}.png`, fullPage: true });
        }
        await p.setViewportSize({ width: 390, height: 800 });
        await p.goto('https://help.test/?tab=start');
        assert.equal(await p.evaluate(() => document.documentElement.scrollWidth <= innerWidth), true, 'no sideways scroll on a phone');
        if (process.env.SAHDEV_SHOTS) await p.screenshot({ path: process.env.SAHDEV_SHOTS + '/help-mobile.png', fullPage: true });
        assert.deepEqual(errors, []);
        console.log('PASS: help page tabs, guide links, search and themes');
    } finally { await browser.close(); }
})().catch(e => { console.error(e); process.exitCode = 1; });
