/* The Sahdev header banners (CloudBanner::box, 6.9.11), rendered by PHP, in a page shaped like the live Surat Pro admin
 * theme: WHMCS prints header output at the top of <body>, under a fixed 84px top bar. The banners must move into the
 * page content, read well on a dark and a light host, and "Remind me later" must post the snooze and hide the banner.
 * SAHDEV_PLAYWRIGHT and SAHDEV_BROWSER_EXECUTABLE as in the other UI tests; SAHDEV_SHOT=<prefix> saves pictures. */
const assert = require('node:assert/strict');
const path = require('node:path');
const { execFileSync } = require('node:child_process');
const { chromium } = require(process.env.SAHDEV_PLAYWRIGHT || 'playwright');

const root = path.join(__dirname, '..');
const php = code => execFileSync('php', ['-r', "define('WHMCS', 1); function generate_token($t) { return 'csrf'; } require 'lib/Cloud/CloudBanner.php'; " + code], { cwd: root, encoding: 'utf8' });
const banners = php(`use SahdevCloud\\Lib\\Cloud\\CloudBanner as B;
echo B::box('warning', 'fa-clock', 'Sahdev automation is not running', 'It has never run.', [['Troubleshoot', 'addonmodules.php?x=1', false]]);
echo B::box('warning', 'fa-wallet', 'Sahdev Cloud balance is running low', 'USD 3.20 left at the last check.', [['Add funds', 'https://cloud.test/portal/billing', true]], true);
echo B::box('danger', 'fa-wallet', 'Sahdev Cloud balance is almost used up', 'Only USD 0.40 left <b>x</b>.', [['Add funds', 'https://cloud.test/portal/billing', true], ['Check now', '', false, ['check' => true]]]);
echo B::box('info', 'fa-download', 'Sahdev Connector 9.9.9 is ready', 'This install runs 9.9.8.', [['Update now', 'addonmodules.php?module=sahdevcloud&action=sahdev_cloud#sahdev-updates', false, ['cloud_op' => 'update_run', 'confirm' => 'Update the Sahdev Connector to 9.9.9 now?']], ['What\\'s new', '#u', false]], true, 'update');`);
assert.equal((banners.match(/<style>/g) || []).length, 1, 'styles and script are printed once per page');
assert.equal((banners.match(/data-sdv-cb-token="csrf"/g) || []).length, 3, 'only the snoozable banners and the one with Check now carry the token');
// What refresh_cloud_balance sends back when the balance is still low: a yellow banner in the red one's place.
const stillLow = php(`use SahdevCloud\\Lib\\Cloud\\CloudBanner as B;
echo B::box('warning', 'fa-wallet', 'Sahdev Cloud balance is running low', 'USD 4.10 left at the last check.', [['Add funds', 'https://cloud.test/portal/billing', true], ['Check now', '', false, ['check' => true]]], true);`);
assert.equal((banners.match(/name="token" value="csrf"/g) || []).length, 1, 'Update now posts the CSRF token');

// Host rules of the shape a dark admin theme uses, to prove the banner colours still win.
const page = dark => `<!doctype html><html><head><meta charset="utf-8"><style>*{transition:none!important}body{margin:0;font-family:Arial;background:${dark ? '#111' : '#f4f5f7'}}
.pro-topbar{position:fixed;top:0;left:0;right:0;height:84px;background:${dark ? '#161616' : '#fff'};z-index:100}
#contentarea{padding:100px 24px 24px}body.suratpro strong{color:#fff}body.suratpro a{color:#5af}body.suratpro summary{color:#0f0}</style></head>
<body class="suratpro">${banners}<header class="pro-topbar">top bar</header><div id="contentarea"><div class="page-heading" id="heading"><h1>Dashboard</h1></div></div></body></html>`;

async function open(browser, dark, answer) {
    const p = await browser.newPage({ viewport: { width: 1100, height: 800 } });
    const posts = [], errors = [];
    p.on('pageerror', e => errors.push(e.message));
    await p.route('https://adm.test/**', route => {
        const req = route.request();
        if (req.url().endsWith('/page')) return route.fulfill({ contentType: 'text/html', body: page(dark) });
        if (req.url().includes('action=sahdev_cloud')) {
            // Update now: an ordinary form post to the Sahdev Cloud page.
            posts.push({ url: req.url().replace('https://adm.test/', ''), form: req.postData() });
            return route.fulfill({ contentType: 'text/html', body: '<p id="done">updated</p>' });
        }
        const field = n => (new RegExp('name="' + n + '"\\r\\n\\r\\n(.*)').exec(req.postData() || '') || [])[1];
        posts.push({ url: req.url().replace('https://adm.test/', ''), action: field('action'), hours: field('hours'), token: field('token'), kind: field('kind') });
        return route.fulfill({ contentType: 'application/json', body: JSON.stringify(typeof answer === 'function' ? answer(field('action')) : answer) });
    });
    await p.goto('https://adm.test/page');
    return { p, posts, errors };
}

(async () => {
    const browser = await chromium.launch({ headless: true, executablePath: process.env.SAHDEV_BROWSER_EXECUTABLE || undefined });
    try {
        const { p, posts, errors } = await open(browser, true, { status: 'success', until: 1 });
        // Moved into the content, in order, above the page heading, below the fixed top bar.
        assert.deepEqual(await p.evaluate(() => Array.from(document.getElementById('contentarea').children).map(c => c.id || c.className)),
            ['sdv-cb is-warning on-dark', 'sdv-cb is-warning on-dark', 'sdv-cb is-danger on-dark', 'sdv-cb is-info on-dark', 'heading']);
        assert.equal(await p.locator('body > [data-sdv-banner]').count(), 0, 'nothing left at the top of <body>');
        assert.ok((await p.locator('.sdv-cb').first().boundingBox()).y >= 84, 'not under the top bar');

        // Dark host: dark colours, and the host's strong/a/summary rules do not win.
        const colours = await p.evaluate(() => {
            const b = document.querySelector('.sdv-cb.is-danger');
            const c = el => getComputedStyle(el).color;
            return { bg: getComputedStyle(b).backgroundColor, title: c(b.querySelector('strong')), button: c(b.querySelector('.sdv-cb-btn')), snooze: c(document.querySelector('.sdv-cb-snooze summary')) };
        });
        assert.deepEqual(colours, { bg: 'rgb(44, 21, 19)', title: 'rgb(255, 180, 170)', button: 'rgb(42, 11, 7)', snooze: 'rgb(243, 213, 138)' });
        assert.ok((await p.textContent('.sdv-cb.is-danger')).includes('Only USD 0.40 left <b>x</b>.'), 'banner text is never HTML');
        assert.equal(await p.locator('.sdv-cb.is-danger .sdv-cb-snooze').count(), 0, 'red cannot be snoozed');
        assert.equal(await p.getAttribute('.sdv-cb.is-danger', 'role'), 'alert');
        assert.equal(await p.getAttribute('.sdv-cb.is-danger .sdv-cb-btn', 'target'), '_blank', 'Add funds opens Sahdev Cloud in a new tab');
        if (process.env.SAHDEV_SHOT) await p.screenshot({ path: process.env.SAHDEV_SHOT + '-dark.png' });

        // Remind me later: the menu opens, a click outside closes it, a choice posts and hides the banner.
        await p.click('.sdv-cb-snooze summary');
        assert.ok(await p.locator('.sdv-cb.is-warning .sdv-cb-menu').isVisible());
        assert.deepEqual(await p.$$eval('.sdv-cb.is-warning .sdv-cb-menu button', b => b.map(x => x.textContent)), ['For 4 hours', 'Until tomorrow', 'For 3 days']);
        if (process.env.SAHDEV_SHOT) await p.locator('.sdv-cb').nth(1).screenshot({ path: process.env.SAHDEV_SHOT + '-menu.png' });
        await p.click('#heading');
        assert.equal(await p.locator('.sdv-cb.is-warning .sdv-cb-menu').isVisible(), false, 'a click outside closes the menu');
        await p.click('.sdv-cb-snooze summary');
        await p.click('.sdv-cb-menu button[data-sdv-cb-hours="24"]');
        await p.waitForFunction(() => document.querySelectorAll('.sdv-cb').length === 3);
        assert.deepEqual(posts, [{ url: 'addonmodules.php?module=sahdevcloud&sahdev_act=ajax_handler', action: 'snooze_cloud_banner', hours: '24', token: 'csrf', kind: '' }]);
        // The update prompt snoozes on its own (kind=update), so it never hides a balance warning.
        await p.click('.sdv-cb.is-info .sdv-cb-snooze summary');
        await p.click('.sdv-cb.is-info .sdv-cb-menu button[data-sdv-cb-hours="4"]');
        await p.waitForFunction(() => document.querySelectorAll('.sdv-cb').length === 2);
        assert.equal(posts[1].kind, 'update');
        assert.deepEqual(errors, []);
        await p.close();

        // Update now: asks first; Cancel posts nothing; OK posts update_run with the token once, then the page shows the result.
        const upd = await open(browser, false, { status: 'success' });
        assert.equal(await upd.p.textContent('.sdv-cb.is-info .sdv-cb-btn.is-primary'), 'Update now');
        const asked = [];
        upd.p.once('dialog', d => { asked.push(d.message()); d.dismiss(); });
        await upd.p.click('.sdv-cb.is-info .sdv-cb-btn.is-primary');
        await upd.p.waitForTimeout(150);
        assert.deepEqual(asked, ['Update the Sahdev Connector to 9.9.9 now?']);
        assert.equal(upd.posts.length, 0, 'Cancel posts nothing');
        assert.equal(await upd.p.isDisabled('.sdv-cb.is-info .sdv-cb-btn.is-primary'), false, 'Cancel leaves the button usable');
        upd.p.once('dialog', d => d.accept());
        await Promise.all([upd.p.waitForSelector('#done'), upd.p.click('.sdv-cb.is-info .sdv-cb-btn.is-primary')]);
        assert.equal(upd.posts.length, 1, 'one post');
        assert.equal(upd.posts[0].url, 'addonmodules.php?module=sahdevcloud&action=sahdev_cloud');
        assert.deepEqual(Object.fromEntries(new URLSearchParams(upd.posts[0].form)), { token: 'csrf', cloud_op: 'update_run' }, 'the disabled button\'s value still arrives');
        assert.deepEqual(upd.errors, []);
        await upd.p.close();

        // Light host: light colours. A refused snooze keeps the banner and says why.
        const light = await open(browser, false, { status: 'error', message: 'Choose 4 hours, 1 day or 3 days.' });
        assert.equal(await light.p.locator('.sdv-cb.on-dark').count(), 0, 'no dark colours on a light admin theme');
        assert.equal(await light.p.evaluate(() => getComputedStyle(document.querySelector('.sdv-cb.is-warning')).backgroundColor), 'rgb(255, 251, 235)');
        if (process.env.SAHDEV_SHOT) await light.p.screenshot({ path: process.env.SAHDEV_SHOT + '-light.png' });
        await light.p.click('.sdv-cb-snooze summary');
        await light.p.click('.sdv-cb-menu button[data-sdv-cb-hours="4"]');
        await light.p.waitForSelector('.sdv-cb-error');
        assert.equal(await light.p.textContent('.sdv-cb-error'), 'Choose 4 hours, 1 day or 3 days.');
        assert.equal(await light.p.locator('.sdv-cb').count(), 4, 'the banner stays when the snooze was refused');
        assert.equal(await light.p.locator('.sdv-cb-menu button[disabled]').count(), 0, 'the choices work again');
        assert.deepEqual(light.errors, []);
        await light.p.close();

        // Check now: the answer takes the red banner's place (still low: yellow). After Add funds opened Sahdev Cloud in a
        // new tab, coming back checks by itself, and an empty answer (the funds arrived) removes the banner.
        const replies = [{ status: 'success', html: stillLow }, { status: 'error', message: 'Sahdev Cloud did not answer.' }, { status: 'success', html: '' }];
        const chk = await open(browser, true, () => replies.shift());
        await chk.p.context().route('https://cloud.test/**', route => route.fulfill({ contentType: 'text/html', body: '<p>billing</p>' }));
        await chk.p.click('.sdv-cb.is-danger [data-sdv-cb-check]');
        await chk.p.waitForSelector('.sdv-cb:has-text("USD 4.10 left")');
        assert.equal(await chk.p.locator('.sdv-cb.is-danger').count(), 0, 'the red banner is replaced');
        assert.deepEqual(await chk.p.evaluate(() => Array.from(document.querySelectorAll('#contentarea > *')).map(c => c.textContent.includes('USD 4.10') ? 'new' : (c.id || c.className))),
            ['sdv-cb is-warning on-dark', 'sdv-cb is-warning on-dark', 'new', 'sdv-cb is-info on-dark', 'heading'], 'in the same place, dark colours kept');
        assert.equal(await chk.p.getAttribute('.sdv-cb:has-text("USD 4.10 left")', 'class'), 'sdv-cb is-warning on-dark');
        assert.deepEqual(chk.posts.map(x => [x.action, x.token]), [['refresh_cloud_balance', 'csrf']]);
        // A failed check says why and leaves the button usable.
        await chk.p.click('.sdv-cb:has-text("USD 4.10 left") [data-sdv-cb-check]');
        await chk.p.waitForSelector('.sdv-cb-error');
        assert.equal(await chk.p.textContent('.sdv-cb:has-text("USD 4.10 left") .sdv-cb-error'), 'Sahdev Cloud did not answer.');
        assert.equal(await chk.p.textContent('.sdv-cb:has-text("USD 4.10 left") [data-sdv-cb-check]'), 'Check now');
        // Coming back to the tab without having opened Add funds checks nothing.
        await chk.p.evaluate(() => window.dispatchEvent(new Event('focus')));
        await chk.p.waitForTimeout(150);
        assert.equal(chk.posts.length, 2, 'no check on focus before Add funds');
        const [billing] = await Promise.all([chk.p.waitForEvent('popup'), chk.p.click('.sdv-cb:has-text("USD 4.10 left") a[target="_blank"]')]);
        await billing.close();
        await chk.p.evaluate(() => { window.dispatchEvent(new Event('focus')); document.dispatchEvent(new Event('visibilitychange')); });
        await chk.p.waitForFunction(() => !document.body.textContent.includes('USD 4.10'));
        assert.equal(chk.posts.length, 3, 'one check on the way back (focus and visibilitychange together)');
        assert.equal(await chk.p.locator('.sdv-cb').count(), 3, 'the other banners stay');
        assert.deepEqual(chk.errors, []);
        await chk.p.close();

        // Narrow screen: everything stays inside the window.
        const narrow = await open(browser, true, { status: 'success' });
        await narrow.p.setViewportSize({ width: 380, height: 800 });
        const overflow = await narrow.p.evaluate(() => Array.from(document.querySelectorAll('.sdv-cb')).some(b => b.getBoundingClientRect().right > window.innerWidth));
        assert.equal(overflow, false, 'no banner wider than a phone screen');
        await narrow.p.close();
        console.log('PASS: header banners (moved into the content in order, below the top bar, dark and light hosts beat host colours, escaping, red not snoozable, Remind me later posts and hides, update prompt snoozed apart, Check now replaces or removes the banner and runs on the way back from Add funds, Update now confirms and posts update_run with the token, outside click, refused snooze, phone width)');
    } finally {
        await browser.close();
    }
})().catch(e => { console.error('FAIL:', e.message); process.exit(1); });
