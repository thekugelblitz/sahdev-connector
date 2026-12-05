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
        console.log('PASS: Sahdev headings, labels and plain buttons keep their colours under a host admin theme (white, dark, black)');
    } finally { await browser.close(); }
})().catch(e => { console.error(e); process.exitCode = 1; });
