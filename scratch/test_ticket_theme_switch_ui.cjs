/* The ticket panel's appearance buttons change and save the theme without collapsing the panel. SAHDEV_PLAYWRIGHT, SAHDEV_JQUERY and SAHDEV_BROWSER_EXECUTABLE as in the other UI tests. */
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { chromium } = require(process.env.SAHDEV_PLAYWRIGHT || 'playwright');
const read = p => fs.readFileSync(path.join(__dirname, '..', p), 'utf8').replace(/\r\n/g, '\n');
const hooks = read('hooks.php');
const switcher = hooks.match(/\$themeSwitcherHtml = <<<HTML\n([\s\S]*?)\nHTML;/)[1];
const panel = hooks.match(/\$htmlPanel = <<<HTML\n([\s\S]*?)\nHTML;/)[1];
const vars = { panelClass: 'panel panel-info sahdev-remastered sdv-layout-remastered', themeAttributes: ' data-sahdev-theme="white" data-sahdev-token="csrf"', themeSwitcherHtml: switcher, bodyStyle: '' };
const html = `<style>${read('ui/admin-theme.css')}</style>${panel.replace(/\{\$(\w+)\}/g, (_, k) => vars[k] || '')}<script>${read('ui/admin-theme.js')}</script>`;

(async () => {
    const browser = await chromium.launch({ headless: true, executablePath: process.env.SAHDEV_BROWSER_EXECUTABLE || undefined });
    try {
        const page = await browser.newPage();
        const errors = [], saved = [];
        page.on('pageerror', e => errors.push(e.message));
        await page.route('https://ticket.test/**', route => {
            if (route.request().method() !== 'POST') return route.fulfill({ contentType: 'text/html', body: '<!doctype html><body>' + html.replace('<script>', '<script src="https://ticket.test/jquery.js"></script><script>') + '</body>' });
            const body = new URLSearchParams(route.request().postData());
            saved.push(body.get('theme_mode') + ':' + body.get('token'));
            return route.fulfill({ contentType: 'application/json', body: JSON.stringify({ status: 'success', theme_mode: body.get('theme_mode') }) });
        });
        await page.route('https://ticket.test/jquery.js', route => route.fulfill({ contentType: 'text/javascript', body: fs.readFileSync(process.env.SAHDEV_JQUERY || require.resolve('jquery/dist/jquery.min.js')) }));
        await page.goto('https://ticket.test/admin/supporttickets.php');
        const theme = () => page.locator('#sahdev-ai-panel').getAttribute('data-sahdev-theme');
        const bodyShown = () => page.locator('#sahdev-ai-body').isVisible();
        const shownBefore = await bodyShown();

        for (const mode of ['black', 'dark', 'white']) {
            await page.locator(`.sahdev-ticket-theme-pills [data-sahdev-mode="${mode}"]`).click();
            await page.waitForFunction(m => document.getElementById('sahdev-theme-status')?.textContent === 'Appearance saved for your account.' && !document.querySelector('[data-sahdev-mode]').disabled, mode);
            assert.equal(await theme(), mode);
            assert.equal(await page.locator(`[data-sahdev-mode="${mode}"]`).getAttribute('aria-pressed'), 'true');
        }
        assert.deepEqual(saved, ['black:csrf', 'dark:csrf', 'white:csrf']);
        await page.waitForTimeout(500);
        assert.equal(await bodyShown(), shownBefore, 'a theme click does not collapse the panel');
        assert.deepEqual(errors, []);
        console.log('PASS: ticket panel appearance buttons change, save and leave the panel open');
    } finally { await browser.close(); }
})().catch(e => { console.error(e); process.exitCode = 1; });
