/* Sahdev headings, labels and plain buttons keep their theme colours inside an admin theme whose rules out-rank plain
   .sahdev-ui rules. The host rules below are the three shapes the live Surat Pro admin theme used (2026-12-05), when every
   Sahdev heading rendered near-white on a light Sahdev theme. Sahdev's own muted and status colours, Incident Center
   labels and inline paint must still win. SAHDEV_PLAYWRIGHT and SAHDEV_BROWSER_EXECUTABLE as in the other UI tests. */
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { chromium } = require(process.env.SAHDEV_PLAYWRIGHT || 'playwright');
const css = file => fs.readFileSync(path.join(__dirname, '..', 'ui', file), 'utf8');
const host = 'body.suratpro :is(h1,h2,h3,h4,h5,h6){color:#f5f5f5}'
    + 'body.suratpro :is(.control-label,.panel-body > label,.form-group > label){color:#a8a8a8}'
    + 'body.suratpro :is(#contentarea,.modal) :is(.btn-default,.btn-secondary){color:#f5f5f5;background:#181818;border-color:#333333}';
const html = mode => `<!doctype html><meta charset="utf-8"><style>*{transition:none!important}${host}${css('admin-theme.css')}${css('incident-center.css')}</style>
<body class="suratpro"><div id="contentarea">
<h2 id="hostHeading">WHMCS heading</h2><button type="button" class="btn btn-default" id="hostButton">WHMCS button</button>
<div class="sahdev-ui" data-sahdev-theme="${mode}">
  <h2 class="sdv-settings-title" id="title">AI models</h2>
  <div class="sdv-card"><div class="sdv-card-header"><h3 class="sdv-card-title" id="card">Mobile staff app</h3></div>
    <div class="sdv-card-body">
      <div class="form-group"><label for="field" id="label">Use one model for every task</label><input id="field"></div>
      <label class="text-muted" id="mutedLabel">Optional</label>
      <h4 class="text-danger" id="dangerHeading">Push failed</h4>
      <button type="button" class="btn btn-default" id="plain">Send test push</button>
      <button type="button" class="btn btn-default text-muted" id="quiet">Clean 0-msg sessions</button>
      <button type="button" class="btn btn-default" id="inline" style="color: #dc2626;border-color: #fca5a5;">Disconnect</button>
    </div>
  </div>
  <div class="sdv-ic"><div class="ic-field"><label for="sev" id="ic">Severity</label><input id="sev"></div></div>
</div></div></body>`;

// Second page: the Surat Pro row and label rules, with Sahdev markup taken from the source. The Mobile Staff App page is the
// controller's template with PHP and scripts removed, so every branch shows (empty state, device row, paired banner).
const source = file => fs.readFileSync(path.join(__dirname, '..', file), 'utf8');
const controller = source('controllers/AdminController.php');
const mobile = (() => {
    const from = controller.indexOf('ob_start();', controller.indexOf('public function mobile_app()'));
    const body = controller.slice(controller.indexOf('?>', from) + 2, controller.indexOf('return ob_get_clean();', from));
    return body.slice(0, body.lastIndexOf('<?php')).replace(/<script[\s\S]*?<\/script>/g, '').replace(/<\?php[\s\S]*?\?>/g, '');
})();
const risk = [...controller.matchAll(/\$riskBadge = '(<span[^']*<\/span>)';/g)].map(m => m[1]);
const badgeCss = /\.sdv-copilot-badge \{[^}]*\}/.exec(source('hooks.php'))[0];
// An action card as ui/copilot.js renders it, and the drawer's own rules from hooks.php, which reach the Ops Copilot page's cards too.
const drawerCss = ['sdv-msg-bot', 'sdv-action-proposal', 'sdv-btn-confirm', 'sdv-btn-dismiss'].map(c => new RegExp(`\\.${c} \\{[^}]*\\}`).exec(source('hooks.php'))[0]).join('');
const proposal = confirm => '<section class="action-card sdv-action-proposal"><h4>Close ticket #123</h4><p>Set ticket #123 status to Closed.</p>'
    + '<p>Target: <a href="#t">Ticket #123</a></p><p class="sdv-copilot-meta">Proposal: prop_1 · Expires: 2026-12-08 12:00:00</p>'
    + '<p class="sdv-copilot-action-status">Status: pending</p><div class="sdv-copilot-actions">'
    + (confirm ? '<button type="button" class="btn btn-success btn-sm copilot-confirm-action sdv-btn-confirm">Confirm &amp; Execute</button>' : '')
    + '<button type="button" class="btn btn-default btn-sm sdv-btn-dismiss">Dismiss</button></div><a href="#j">Open action and rollback log</a></section>';
const rowHost = 'body.suratpro :is(.table,.datatable,.table-themed) tbody tr:hover > td{background-color:#2a2a2a}'
    + 'body.suratpro :is(.table,.datatable,.table-themed) tbody tr:has(input[type="checkbox"]:checked) > td{background-color:#2a2a2a}'
    + 'body.suratpro :is(.alert-warning,.label-warning,.bg-warning){background-color:#3d2a0a;color:#fde68a}'
    + 'body.suratpro :is(.alert-info,.label-info,.bg-info){background-color:#1c2b45;color:#93c5fd}'
    + 'body.suratpro :is(.alert-danger,.label-danger,.bg-danger){background-color:#3f1d1d;color:#fca5a5}'
    + 'body.suratpro :is(#contentarea,.modal,.sidebar,.suratpro-surface) .btn-success{color:#052e16;background-color:#86efac}.badge{color:#f5f5f5;background-color:#777}'; // seen live (not in the Copilot drawer), and Bootstrap 3
const html2 = mode => `<!doctype html><meta charset="utf-8"><style>*{transition:none!important;animation:none!important}${host}${rowHost}${css('admin-theme.css')}${css('incident-center.css')}${badgeCss}</style>
<body class="suratpro"><div id="contentarea">
<table class="table"><tbody><tr><td><input type="checkbox" checked></td><td id="hostTicked">WHMCS row</td></tr></tbody></table>
<div class="sahdev-ui sweep" data-sahdev-theme="${mode}">
  <table class="table table-hover"><tbody>
    <tr><td><input type="checkbox" checked> <strong>View server telemetry</strong> <span class="text-muted">Server loads and disk</span></td><td id="ticked">${risk.join(' ')}</td></tr>
    <tr><td id="hover">Ticket analysis</td><td id="painted" style="background: rgba(128,90,213,.08)">Template header</td></tr>
  </tbody></table>
  <div class="sdv-ic"><table class="table table-hover"><tbody><tr><td id="ic">Kaiser</td></tr></tbody></table></div>
  <div id="mobile">${mobile}</div>
</div>
<div id="sdv-copilot-launcher" class="sahdev-ui sweep" data-sahdev-theme="${mode}">Copilot <span class="sdv-copilot-badge">3 visitors</span></div>
</div></body>`;

// Third page: the older pages' own CSS and the inline colours that 6.9.13 moved to theme tokens (Analytics, Ticket Insights,
// Autopilot, Logs, Ops Copilot, Client Chat, Organization Intelligence), taken from the controller source with both branches
// of each colour choice, a WHMCS pager under the Surat Pro pager rules (disabled items at opacity .6), the live chat
// transcript's client badges and the Incident Center's link buttons under the host's .badge and .btn-link colours.
const method = name => { const from = controller.indexOf(`public function ${name}(`); return controller.slice(from, controller.indexOf('\n    public function ', from + 1)); };
const styleWith = (src, marker) => [...src.matchAll(/<style>([\s\S]*?)<\/style>/g)].map(m => m[1]).find(c => c.includes(marker));
const strip = s => s.replace(/<script[\s\S]*?<\/script>/g, '').replace(/<\?(php|=)[\s\S]*?\?>/g, '');
const branches = s => [1, 2].map(i => s.replace(/<\?php echo \([^)]*\) \? '([^']*)' : '([^']*)'; \?>/g, (m, a, b) => (i === 1 ? a : b)));
const lineWith = (src, marker) => src.split('\n').find(l => l.includes(marker)).trim();
const legacy = (() => {
    const an = method('analytics'), ins = method('ticket_insights'), ap = method('autopilot'), logs = method('logs_maintenance');
    const cop = method('admin_copilot'), chat = method('client_chat'), org = method('organization_intelligence');
    const kpi = strip(an.slice(an.indexOf('<div class="sad-kpi-grid">'), an.indexOf('<!-- ── AI Action Breakdown')));
    const tones = [...new Set([...an.matchAll(/'(#[0-9a-f]{6})'/gi)].map(m => m[1]))];
    const pills = an.split('\n').filter(l => l.includes('class="sad-pill"')).flatMap(l => tones.map(c => l.trim().replace(/<\?= \$(col|bg) \?>/g, c) + 'Ticket Reply: <strong>22</strong></span>'));
    const badges = [...an.matchAll(/'(badge-\w+)'\]/g)].map(m => `<span class="sad-badge ${m[1]}">Drafted (Notes)</span>`);
    const urgency = [...ins.matchAll(/'bg' => '([^']+)', 'text' => '([^']+)'/g)].map(m => `<span style="display:inline-block; padding:3px 10px; border-radius:20px; font-size:11px; font-weight:700; background:${m[1]}; color:${m[2]};">High</span>`);
    const scores = [...ins.matchAll(/\$scoreColor = '([^']+)'/g)].map(m => `<span style="font-weight:700; color:${m[1]};">6/10</span>`);
    const pagerAt = ins.indexOf("'&ipage='"), pagerSrc = ins.slice(ins.lastIndexOf('<a ', pagerAt), ins.indexOf('</a>', pagerAt) + 4);
    const sessionLink = cop.split('\n').find(l => l.includes('$activeSessionUuid) ?')).trim();
    const statStyles = [...chat.matchAll(/style="(font-size: 22px; font-weight: 700; color:[^"]*)"/g)].map(m => m[1]);
    const visitorStyle = /clientssummary\.php\?userid=' \. \(int\)\$s->client_id \. '" target="_blank" style="([^"]*)"/.exec(chat)[1];
    const clientBadges = ['Active/Suspended Products', 'Total Support Tickets'].map(t => strip(lineWith(chat, `title="${t}"`)));
    const linkButtons = [...source('lib/MonitorRulesPage.php').matchAll(/class="(btn btn-link[^"]*)" aria-label="[^"]*">(\w+)</g),
        ...source('lib/IncidentCenterPage.php').matchAll(/class="(btn btn-link[^"]*)" data-sdv-inc-op="unlink">([^<]+)</g)].map(m => `<button type="button" class="${m[1]}">${m[2]}</button>`);
    return {
        parts: { kpi, pills, badges, urgency, scores, pagerSrc, sessionLink, statStyles, clientBadges, linkButtons },
        html: `<div class="sahdev-page-container"><style>${styleWith(an, '.sad-kpi-grid')}</style>${kpi}
  <div class="sad-card">${strip(lineWith(an, 'class="sad-section"'))}<div class="sad-tag-grid">${pills.join('')}</div>${badges.join(' ')} <span class="text-muted">$0.000000</span></div></div>
<div class="sahdev-page-container"><h4>${strip(lineWith(ins, '> total</span>')).replace('> total', '>3,451 total')}</h4>
  <table class="table"><tbody><tr><td>${urgency.join(' ')}</td><td>${scores.join(' ')}</td>
  <td><details open>${strip(lineWith(ins, '<summary style='))}${strip(lineWith(ins, '<p style="margin:6px 0 0;')).replace('></p>', '>The client reports intermittent downtime.</p>')}</details></td></tr></tbody></table>
  ${branches(pagerSrc).map(a => strip(a).replace('</a>', '2</a>')).join(' ')}</div>
<div class="sahdev-page-container"><style>${styleWith(ap, '.ap-master-switch')}</style><div class="autopilot-card"><div class="ap-master-switch"><div class="ap-toggle-label">Autopilot Auto-Reply <span class="ap-badge-on">ENABLED</span> <span class="ap-badge-off">DISABLED</span></div></div>
  <table class="table ap-log-table"><tbody><tr><td><span class="ap-log-replied">replied</span></td><td><span class="ap-log-skipped">skipped</span></td></tr></tbody></table></div></div>
<div class="sahdev-page-container"><style>${styleWith(logs, '.log-td-expandable')}</style><div class="log-table-wrapper"><table class="table log-table"><tbody><tr class="log-table-row"><td><span class="log-td-expandable">{"target":"example.com"}</span></td></tr></tbody></table></div></div>
<div class="sahdev-page-container"><style>${styleWith(cop, '.action-card-header')}</style><div class="action-card"><div class="action-card-header">Proposed change</div></div>
  <div class="copilot-bubble bubble-assistant">${proposal(true)}</div>
  <div style="background: var(--sdv-bg-nested)">${branches(sessionLink).map(s => `<a href="#s" ${s}Ops Session Dec 5</a>`).join('')}</div></div>
<div class="sahdev-page-container">${statStyles.map(s => `<div class="panel panel-default"><div class="panel-body"><div style="${s}">808</div></div></div>`).join('')}
  <table class="table"><tbody><tr><td><a href="#c" style="${visitorStyle}">shan pillai</a> ${strip(lineWith(chat, '>LIVE</span>'))}</td>
  <td>${strip(lineWith(org, '$tp->revenue')).replace('>$</td>', '>$391,818.82</td>')}</td></tr></tbody></table>
  <div style="background: var(--sdv-bg-surface)">${strip(lineWith(chat, 'background: var(--sdv-bg-nested, #0f172a)'))}<strong>Chat #12</strong></div></div>
  <div style="background: var(--sdv-bg-surface)">${clientBadges.join(' ')}</div>
  <table class="table"><tbody><tr><td>${linkButtons.join(' ')}</td></tr></tbody></table>
  <ul class="pagination pagination-sm"><li class="disabled"><span>« Prev</span></li><li class="active"><a href="#p">1</a></li><li><a href="#p">2</a></li></ul></div>`,
    };
})();
const pagerHost = 'body.suratpro .pagination > li > :is(a, span){color:#a8a8a8;background:#181818;border-color:#333333}'
    + 'body.suratpro .pagination > .active > :is(a, span){color:#181818;background:#f2f2f2;border-color:#f2f2f2}'
    + 'body.suratpro .pagination > .disabled > :is(a, span){color:#929292;background:#202020}'
    + 'ul.pagination > li.disabled > a, ul.pagination > li.disabled > span{opacity:.6}'
    + 'body.suratpro .btn-link{color:#eeeeee}.btn-link{background-color:transparent;border-color:transparent}'; // seen live, and Bootstrap 3
// The Copilot drawer sits outside #contentarea, after the page, so its own rules come last. Its Confirm button is checked under
// White only: Dark and Black keep hooks.php's white-on-#10b981 (2.5:1), because 6.9.23 changed only the White theme.
const html3 = mode => `<!doctype html><meta charset="utf-8"><style>*{transition:none!important;animation:none!important}${host}${rowHost}${pagerHost}${css('admin-theme.css')}</style>
<body class="suratpro"><div id="contentarea">
<ul class="pagination"><li class="disabled"><span id="hostPager">« Prev</span></li></ul><button type="button" class="btn btn-link" id="hostLink">Remove</button>
<div class="sahdev-ui sweep" data-sahdev-theme="${mode}">${legacy.html}</div>
</div><style>${css('copilot.css')}${drawerCss}</style>
<div id="sdv-copilot-drawer" class="sahdev-ui sweep" data-sahdev-theme="${mode}"><div class="sdv-msg sdv-msg-bot">${proposal(mode === 'white')}</div></div></body>`;
// Runs in the page: text in .sweep that falls below 4.5:1 (3:1 for large text) on any colour under it, gradient stops and opacity included.
const sweep = () => [...document.querySelectorAll('.sweep, .sweep *')].flatMap(el => {
    const rgba = c => { const m = /rgba?\(([^)]+)\)/.exec(c); if (!m) return [0, 0, 0, 0]; const v = m[1].split(/[\s,/]+/).filter(Boolean).map(Number); return [v[0], v[1], v[2], v.length > 3 ? v[3] : 1]; };
    const over = (t, b) => [0, 1, 2].map(i => t[i] * t[3] + b[i] * (1 - t[3])).concat(1);
    const lum = c => c.slice(0, 3).map(v => { v /= 255; return v <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4; }).reduce((s, v, i) => s + v * [0.2126, 0.7152, 0.0722][i], 0);
    const ratio = (a, b) => (Math.max(lum(a), lum(b)) + 0.05) / (Math.min(lum(a), lum(b)) + 0.05);
    const text = [...el.childNodes].filter(n => n.nodeType === 3).map(n => n.textContent).join('').trim();
    const s = getComputedStyle(el);
    if (!text || !el.getClientRects().length || s.visibility !== 'visible') return [];
    const layers = [];
    for (let e = el; e; e = e.parentElement) {
        const st = getComputedStyle(e), c = rgba(st.backgroundColor);
        const stops = /gradient/.test(st.backgroundImage) ? (st.backgroundImage.match(/rgba?\([^)]+\)/g) || []).map(rgba) : [];
        layers.unshift({ c, stops });
        if (c[3] >= 1 || (stops.length && stops.every(x => x[3] >= 1))) break;
    }
    let grounds = [[255, 255, 255, 1]];
    for (const { c, stops } of layers) { grounds = grounds.map(b => over(c, b)); if (stops.length) grounds = stops.flatMap(g => grounds.map(b => over(g, b))); }
    const large = parseFloat(s.fontSize) >= 24 || (parseFloat(s.fontSize) >= 18.66 && parseInt(s.fontWeight, 10) >= 700);
    const fg = rgba(s.color);
    for (let e = el; e; e = e.parentElement) fg[3] *= parseFloat(getComputedStyle(e).opacity); // a faded item fades its text too
    const worst = Math.min(...grounds.map(g => ratio(over(fg, g), g)));
    return worst < (large ? 3 : 4.5) ? [el.tagName.toLowerCase() + '.' + [...el.classList].join('.') + ' "' + text.slice(0, 30) + '" ' + worst.toFixed(2)] : [];
});

const luminance = rgb => {
    const [r, g, b] = rgb.match(/\d+/g).slice(0, 3).map(Number).map(v => { v /= 255; return v <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4; });
    return 0.2126 * r + 0.7152 * g + 0.0722 * b;
};
const contrast = (a, b) => { const x = luminance(a), y = luminance(b); return (Math.max(x, y) + 0.05) / (Math.min(x, y) + 0.05); };
const ids = ['hostHeading', 'hostButton', 'title', 'card', 'label', 'mutedLabel', 'dangerHeading', 'plain', 'quiet', 'inline', 'ic'];

(async () => {
    const browser = await chromium.launch({ headless: true, executablePath: process.env.SAHDEV_BROWSER_EXECUTABLE || undefined });
    try {
        const p = await browser.newPage({ viewport: { width: 1000, height: 700 } });
        const read = () => p.evaluate(list => {
            const root = document.querySelector('.sahdev-ui');
            const token = (name, prop, inside = root) => {
                const probe = document.createElement('span');
                probe.style[prop] = `var(${name})`;
                inside.appendChild(probe);
                const value = getComputedStyle(probe)[prop];
                probe.remove();
                return value;
            };
            const el = {};
            for (const id of list) { const s = getComputedStyle(document.getElementById(id)); el[id] = { color: s.color, bg: s.backgroundColor, border: s.borderTopColor }; }
            return {
                el,
                text: token('--sdv-text-primary', 'color'), muted: token('--sdv-text-muted', 'color'), danger: token('--sdv-danger', 'color'),
                page: token('--sdv-bg', 'backgroundColor'), nested: token('--sdv-bg-nested', 'backgroundColor'),
                hover: token('--sdv-hover', 'backgroundColor'), border: token('--sdv-border', 'borderTopColor'),
                icMute: token('--ic-mute', 'color', document.querySelector('.sdv-ic')),
            };
        }, ids);
        for (const mode of ['white', 'dark', 'black']) {
            await p.setContent(html(mode));
            await p.mouse.move(0, 0); // the previous mode's hover would still sit on #plain
            const t = await read();
            const e = t.el;
            // The host rules really apply on this page, or the test would prove nothing.
            assert.equal(e.hostHeading.color, 'rgb(245, 245, 245)', `${mode}: host heading rule active`);
            assert.equal(e.hostButton.color, 'rgb(245, 245, 245)', `${mode}: host button rule active`);
            for (const id of ['title', 'card', 'label']) assert.equal(e[id].color, t.text, `${mode}: ${id} uses the Sahdev text colour`);
            assert.ok(contrast(e.title.color, t.page) >= 4.5, `${mode}: page title contrast ${contrast(e.title.color, t.page).toFixed(2)}`);
            assert.ok(contrast(e.card.color, t.nested) >= 4.5, `${mode}: card title contrast ${contrast(e.card.color, t.nested).toFixed(2)}`);
            assert.deepEqual(e.plain, { color: t.text, bg: t.nested, border: t.border }, `${mode}: plain button uses Sahdev colours`);
            assert.ok(contrast(e.plain.color, e.plain.bg) >= 4.5, `${mode}: plain button contrast`);
            // Sahdev's own muted/status rules, Incident Center labels and inline paint still win.
            assert.equal(e.mutedLabel.color, t.muted, `${mode}: muted label stays muted`);
            assert.equal(e.dangerHeading.color, t.danger, `${mode}: danger heading stays red`);
            assert.deepEqual([e.quiet.color, e.quiet.bg], [t.muted, t.nested], `${mode}: muted button keeps its text colour`);
            assert.deepEqual([e.inline.color, e.inline.border], ['rgb(220, 38, 38)', 'rgb(252, 165, 165)'], `${mode}: inline paint kept`);
            assert.equal(e.ic.color, t.icMute, `${mode}: Incident Center field label stays muted`);
            await p.hover('#plain');
            assert.equal((await read()).el.plain.bg, t.hover, `${mode}: plain button hover background`);
        }
        // Rows, risk labels, the Copilot badge and the Mobile Staff App page under the host's row and label rules.
        assert.ok(mobile.includes('sdv-step-num') && !mobile.includes('<?php') && risk.length === 4, 'fixture markup taken from the source');
        const cell = id => p.evaluate(i => getComputedStyle(document.getElementById(i)).backgroundColor, id);
        const token = (name, inside) => p.evaluate(([n, sel]) => {
            const probe = document.createElement('span');
            probe.style.backgroundColor = `var(${n})`;
            document.querySelector(sel).appendChild(probe);
            const value = getComputedStyle(probe).backgroundColor;
            probe.remove();
            return value;
        }, [name, inside]);
        for (const mode of ['white', 'dark', 'black']) {
            await p.setContent(html2(mode));
            await p.mouse.move(0, 0);
            // The APK view and the paired banner start hidden; show them so every part of the page is checked.
            await p.evaluate(() => document.querySelectorAll('#viewDownloadSection, #sdvPairedCelebration').forEach(e => { e.style.display = 'block'; }));
            const surface = await token('--sdv-bg-surface', '.sahdev-ui');
            assert.equal(await cell('hostTicked'), 'rgb(42, 42, 42)', `${mode}: host ticked-row rule active`);
            assert.equal(await cell('ticked'), surface, `${mode}: ticked row keeps the Sahdev surface`);
            assert.equal(await cell('painted'), 'rgba(128, 90, 213, 0.08)', `${mode}: inline cell paint kept`);
            assert.deepEqual(await p.evaluate(sweep), [], `${mode}: contrast`);
            await p.hover('#hover');
            assert.equal(await cell('hover'), surface, `${mode}: hovered row keeps the Sahdev surface`);
            assert.deepEqual(await p.evaluate(sweep), [], `${mode}: contrast with a hovered row`);
            await p.hover('#ic');
            assert.equal(await cell('ic'), await token('--ic-hover', '.sdv-ic'), `${mode}: Incident Center keeps its own row hover`);
        }
        // The older pages' own CSS and inline colours, both branches of each colour choice, and a host-painted pager.
        const lp = legacy.parts;
        assert.ok(lp.kpi.includes('kpi-val') && !lp.kpi.includes('<?') && lp.pills.length >= 20 && lp.badges.length === 3 && lp.urgency.length === 4
            && lp.scores.length === 4 && lp.pagerSrc.includes('<a ') && lp.sessionLink.includes('?') && lp.statStyles.length === 5
            && lp.clientBadges.every(b => b.includes('class="badge"')) && lp.linkButtons.length === 4
            && drawerCss.includes('#1e1b2e') && drawerCss.includes('#10b981'), 'legacy fixture markup taken from the source');
        for (const mode of ['white', 'dark', 'black']) {
            await p.setContent(html3(mode));
            await p.mouse.move(0, 0);
            const host = await p.evaluate(() => { const s = getComputedStyle(document.getElementById('hostPager')); return [s.color, s.opacity, getComputedStyle(document.getElementById('hostLink')).color]; });
            assert.deepEqual(host, ['rgb(146, 146, 146)', '0.6', 'rgb(238, 238, 238)'], `${mode}: host pager and link button rules active`);
            assert.deepEqual(await p.evaluate(sweep), [], `${mode}: legacy pages contrast`);
        }
        console.log('PASS: Sahdev headings, labels, plain buttons, table rows, risk labels, the Copilot badge and action cards, the Mobile Staff App page, the older pages\' own colours, pagers and link buttons stay readable under a host admin theme (white, dark, black)');
    } finally { await browser.close(); }
})().catch(e => { console.error(e); process.exitCode = 1; });
