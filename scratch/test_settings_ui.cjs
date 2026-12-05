/* The AI models page (the module's default view, rendered by the real controller through render_settings_fixture.php): the
   workspace menu with its search and quick jump, the three palettes, the saved appearance (CSRF token, rollback after a failed
   save, the server value beats a stale browser cache), no sideways scrolling on small screens, the ticket panel's scoped
   palette, and the menu without JavaScript. The old eight-section settings form moved to Sahdev Cloud.
   SAHDEV_PLAYWRIGHT and SAHDEV_BROWSER_EXECUTABLE as in the other UI tests. */
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const http = require('node:http');
const { execFileSync } = require('node:child_process');
const { chromium } = require(process.env.SAHDEV_PLAYWRIGHT || 'playwright');
const html = execFileSync('php', [path.join(__dirname, 'render_settings_fixture.php')], { encoding: 'utf8' });
const posts = [];
let failTheme = false;
let browser;
const server = http.createServer((request, response) => {
    if (request.method !== 'POST') { response.setHeader('Content-Type', 'text/html'); response.end(html); return; }
    let body = '';
    request.on('data', chunk => body += chunk);
    request.on('end', () => {
        const values = new URLSearchParams(body);
        posts.push(values);
        response.setHeader('Content-Type', 'application/json');
        response.end(JSON.stringify(failTheme ? { status: 'error' } : { status: 'success', theme_mode: values.get('theme_mode') }));
    });
});
(async () => {
    await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
    const url = `http://127.0.0.1:${server.address().port}/addonmodules.php?module=sahdevcloud`;
    browser = await chromium.launch({ headless: true, executablePath: process.env.SAHDEV_BROWSER_EXECUTABLE || undefined });
    const page = await browser.newPage({ viewport: { width: 1600, height: 1050 } });
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    const theme = () => page.locator('.sdv-workspace').getAttribute('data-sahdev-theme');
    await page.goto(url);
    assert.equal((await page.locator('h2.sdv-settings-title').textContent()).trim(), 'AI models');
    assert.equal(await theme(), 'black', 'The saved appearance is shown');

    await page.locator('#sdv-menu-search').fill('role permissions');
    assert.equal(await page.locator('.sdv-nav-group a:visible').count(), 1);
    await page.locator('#sdv-menu-search').fill('nothing-matches-this');
    assert.equal(await page.locator('.sdv-menu-empty').isVisible(), true);
    await page.locator('#sdv-menu-search').fill('');
    assert.equal(await page.locator('.sdv-nav-group a[hidden]').count(), 0);

    for (const [mode, canvas, surface] of [
        ['white', 'rgb(255, 253, 250)', 'rgb(255, 255, 255)'],
        ['dark', 'rgb(27, 26, 24)', 'rgb(38, 37, 34)'],
        ['black', 'rgb(14, 14, 13)', 'rgb(23, 23, 21)'],
    ]) {
        await page.evaluate(m => window.sahdevCloudGlobalSetTheme(m, false), mode);
        assert.equal(await theme(), mode);
        assert.equal(await page.locator('.sdv-workspace').evaluate(node => getComputedStyle(node).backgroundColor), canvas, `${mode} canvas`);
        assert.equal(await page.locator('.sdv-card-body').first().evaluate(node => getComputedStyle(node).backgroundColor), surface, `${mode} card`);
    }
    assert.equal(posts.length, 0, 'A preview does not save');
    assert.equal(await page.locator('html[data-sahdev-theme],body[data-sahdev-theme]').count(), 0, 'The theme never reaches the WHMCS page');

    await page.evaluate(() => window.sahdevCloudGlobalSetTheme('dark'));
    await page.waitForFunction(() => document.querySelector('#sahdev-theme-status')?.textContent.includes('saved for'));
    assert.deepEqual(['action', 'theme_mode', 'token'].map(k => posts.at(-1).get(k)), ['set_theme_mode', 'dark', 'fixture-csrf']);
    failTheme = true;
    await page.evaluate(() => window.sahdevCloudGlobalSetTheme('white'));
    await page.waitForFunction(() => document.querySelector('#sahdev-theme-status')?.textContent.includes('not saved'));
    assert.equal(await theme(), 'dark', 'A failed save rolls back');
    await page.evaluate(() => localStorage.setItem('sahdev_theme_mode', 'white'));
    await page.reload();
    assert.equal(await theme(), 'black', 'A stale browser cache cannot override the server');

    for (const width of [1100, 768, 390]) {
        await page.setViewportSize({ width, height: 900 });
        assert.equal(await page.evaluate(() => document.documentElement.scrollWidth > innerWidth), false, `The page scrolls sideways at ${width}px`);
    }
    await page.keyboard.press('Alt+k');
    assert.equal(await page.locator('.sdv-menu-toggle').getAttribute('aria-expanded'), 'true');
    assert.equal(await page.locator('#sdv-menu-search').evaluate(node => node === document.activeElement), true);

    // The ticket stylesheet may be printed after the shared one by WHMCS hooks.
    await page.addStyleTag({ content: fs.readFileSync(path.join(__dirname, '../ui/remastered.css'), 'utf8') });
    await page.evaluate(() => {
        const panel = document.createElement('div');
        panel.id = 'sahdev-ai-panel';
        panel.className = 'panel panel-info sahdev-ui';
        panel.dataset.sahdevTheme = 'black';
        panel.innerHTML = '<div class="panel-heading">Ticket assistance</div><div id="sahdev-ai-body" style="background:#ffffff"><input class="form-control" value="Ticket field"><div id="sahdev-results"><div class="well" style="border-left: 4px solid #d9534f"><strong>Root cause</strong><p>Analysis result</p></div><div class="panel"><div class="panel-body">Generated response</div></div></div></div>';
        document.body.append(panel);
    });
    for (const layout of ['', 'sahdev-remastered']) {
        await page.locator('#sahdev-ai-panel').evaluate((node, mode) => { node.className = 'panel panel-info sahdev-ui ' + mode; }, layout);
        for (const [mode, surface] of [['black', 'rgb(23, 23, 21)'], ['dark', 'rgb(38, 37, 34)'], ['white', 'rgb(255, 255, 255)']]) {
            await page.evaluate(m => window.sahdevCloudGlobalSetTheme(m, false), mode);
            for (const selector of ['#sahdev-ai-body', '#sahdev-results .well', '#sahdev-results .panel-body']) {
                assert.equal(await page.locator(selector).evaluate(node => getComputedStyle(node).backgroundColor), surface, `${layout} ${mode} ${selector}`);
            }
        }
    }

    const noJs = await browser.newPage({ javaScriptEnabled: false });
    await noJs.goto(url);
    assert.ok(await noJs.locator('.sdv-nav-group a[href]').count() >= 10, 'The menu works without JavaScript');
    assert.deepEqual(errors, []);
    console.log('PASS: AI models page: menu search and quick jump, 3 palettes, saved appearance with CSRF token, rollback, server beats cache, 3 widths, ticket panel palette, menu without JavaScript.');
})().catch(error => { console.error(error); process.exitCode = 1; }).finally(async () => { if (browser) await browser.close(); server.close(); });
