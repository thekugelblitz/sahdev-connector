// Contrast audit for the connector's WHMCS admin pages. Paste into the signed-in live admin tab (built-in browser or the
// DevTools console). Client-side only: each page loads in a hidden same-origin iframe, Sahdev's inline stylesheets can be
// swapped for candidate CSS, and nothing is saved, pressed or submitted. It reports every visible text element inside
// .sahdev-ui under 4.5:1 (3:1 for large text) against every colour under it (gradient stops, alpha), in the white, dark
// and black Sahdev themes.
//
//   const css = await __sdvAudit.fetchCss('<pushed commit sha>');   // every ui/*.css of that commit (repo is public)
//   Object.assign(css, await __sdvAudit.fetchPhpStyles('<sha>'));   // and the controller's own <style> blocks
//   const s = await __sdvAudit.run({ css, copilotSession: '<uuid>' }); // pages default to the local Workspace menu links
//   __sdvAudit.summary(s.fails);                                    // one line per page, element and colour pair
//
// Run it with the CSS of main first, then with the candidate, and compare the two summaries. patch(doc, url) can apply a
// template change from the diff to each loaded page. Other tabs are measured when their URLs (&tab=..., &subtab=...) are
// added to pages; only read-only GET links belong there, never one that starts, clears or deletes something. States shown
// after an event (banners, POST results) are not measured: scratch/test_admin_theme_host_ui.cjs renders those from the
// source. A full run takes minutes, longer than a tool call may wait: start it with
// __sdvAudit.run({...}).then(s => window.__sdvLast = s), then read window.__sdvRun.done/.total and window.__sdvLast later.
// Cloudflare Rocket Loader rewrites inline onclick on the live site, so select by [onclick*=...], not ^=.
window.__sdvAudit = (() => {
    const cv = document.createElement('canvas'); cv.width = cv.height = 1;
    const cx = cv.getContext('2d', { willReadFrequently: true });
    const cache = new Map();
    const rgba = str => {
        if (cache.has(str)) return cache.get(str);
        let out;
        const m = /^rgba?\(([^)]+)\)$/.exec(str || '');
        if (!str || str === 'transparent') out = [0, 0, 0, 0];
        else if (m) { const p = m[1].split(/[\s,\/]+/).filter(Boolean).map(parseFloat); out = [p[0], p[1], p[2], p.length > 3 ? p[3] : 1]; }
        else { cx.clearRect(0, 0, 1, 1); cx.fillStyle = '#000'; cx.fillStyle = str; cx.fillRect(0, 0, 1, 1); const d = cx.getImageData(0, 0, 1, 1).data; out = [d[0], d[1], d[2], d[3] / 255]; }
        cache.set(str, out); return out;
    };
    const over = (top, bottom) => [0, 1, 2].map(i => top[i] * top[3] + bottom[i] * (1 - top[3])).concat(1);
    const lum = c => { const [r, g, b] = c.slice(0, 3).map(v => { v /= 255; return v <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4; }); return 0.2126 * r + 0.7152 * g + 0.0722 * b; };
    const ratio = (a, b) => { const x = lum(a), y = lum(b); return (Math.max(x, y) + 0.05) / (Math.min(x, y) + 0.05); };
    const hex = c => '#' + c.slice(0, 3).map(v => Math.round(v).toString(16).padStart(2, '0')).join('');
    const stops = img => (img.match(/rgba?\([^)]+\)|#[0-9a-f]{3,8}\b|oklch\([^)]+\)|color\([^)]+\)/gi) || []).map(rgba);
    const label = el => {
        const parts = [];
        for (let e = el, i = 0; e && i < 3 && e.nodeType === 1; e = e.parentElement, i++) {
            parts.unshift(e.tagName.toLowerCase() + (e.id ? '#' + e.id : '') + [...e.classList].slice(0, 2).map(c => '.' + c).join(''));
        }
        return parts.join('>');
    };
    // Every background under the element, as a list of candidate opaque colours (more than one under a gradient).
    const backgrounds = (el, w) => {
        const layers = [];
        for (let e = el; e; e = e.parentElement) {
            const s = w.getComputedStyle(e);
            const c = rgba(s.backgroundColor);
            const img = s.backgroundImage && s.backgroundImage !== 'none' && /gradient/.test(s.backgroundImage) ? stops(s.backgroundImage) : null;
            layers.push({ c, img });
            if (c[3] >= 1 || (img && img.length && img.every(x => x[3] >= 1))) break;
        }
        let bases = [[255, 255, 255, 1]];
        for (let i = layers.length - 1; i >= 0; i--) {
            const { c, img } = layers[i];
            bases = bases.map(b => over(c, b));
            if (img && img.length) bases = img.flatMap(g => bases.map(b => over(g, b)));
        }
        return { bases, grad: layers.some(l => l.img && l.img.length) };
    };
    const opacity = (el, w) => { let o = 1; for (let e = el; e; e = e.parentElement) o *= parseFloat(w.getComputedStyle(e).opacity); return o; };
    const check = (d, w, page, theme) => {
        const out = [];
        const roots = [...d.querySelectorAll('.sahdev-ui')].filter(r => !r.parentElement.closest('.sahdev-ui'));
        for (const root of roots) {
            for (const el of [root, ...root.querySelectorAll('*')]) {
                if (/^(SCRIPT|STYLE|NOSCRIPT|OPTION|TEMPLATE|svg|path)$/i.test(el.tagName)) continue;
                if (el.closest('.sdv-theme-card-preview')) continue;
                const isField = el.matches('input:not([type=hidden]):not([type=checkbox]):not([type=radio]):not([type=range]):not([type=color]):not([type=file]), select, textarea');
                const text = isField ? (el.tagName === 'SELECT' ? (el.selectedOptions[0]?.text || '') : el.value) : [...el.childNodes].filter(n => n.nodeType === 3).map(n => n.textContent).join('').trim();
                if (!text || !text.trim()) continue;
                if (!el.getClientRects().length) continue;
                const s = w.getComputedStyle(el);
                if (s.visibility !== 'visible' || parseFloat(s.fontSize) === 0) continue;
                if (el.matches(':disabled') || el.closest('[disabled],fieldset:disabled')) continue;
                const o = opacity(el, w);
                if (o < 0.05) continue;
                const fg = rgba(s.webkitTextFillColor && s.webkitTextFillColor !== s.color ? s.webkitTextFillColor : s.color);
                const { bases, grad } = backgrounds(el, w);
                let worst = Infinity, worstBg = null;
                for (const b of bases) {
                    const r = ratio(over([fg[0], fg[1], fg[2], fg[3] * o], b), b);
                    if (r < worst) { worst = r; worstBg = b; }
                }
                const size = parseFloat(s.fontSize), weight = parseInt(s.fontWeight, 10) || 400;
                const large = size >= 24 || (size >= 18.66 && weight >= 700);
                if (worst < (large ? 3 : 4.5)) out.push({ page, theme, el: label(el), text: text.trim().replace(/\s+/g, ' ').slice(0, 48), fg: s.color, fgHex: hex(fg), bg: hex(worstBg), ratio: +worst.toFixed(2), large, grad });
            }
        }
        return out;
    };
    const load = url => new Promise(res => {
        const f = document.createElement('iframe');
        f.style.cssText = 'position:fixed;left:-20000px;top:0;width:1440px;height:1100px;border:0;';
        f.onload = () => res(f);
        setTimeout(() => res(f), 45000);
        f.src = url;
        document.body.appendChild(f);
    });
    // A stylesheet is recognised by its first 100 characters (whitespace folded), so every ui/*.css file is swapped as long
    // as its opening comment or first rule is the same in the live version and the candidate.
    const head = t => t.replace(/\s+/g, ' ').trim().slice(0, 100);
    const prepare = (f, url, css, patch) => {
        const d = f.contentDocument, swapped = [];
        const byHead = new Map(Object.entries(css).map(([name, text]) => [head(text), [name, text]]));
        for (const st of d.querySelectorAll('style')) {
            const hit = byHead.get(head(st.textContent));
            if (hit) { st.textContent = hit[1]; swapped.push(hit[0]); }
        }
        for (const ln of d.querySelectorAll('link[rel=stylesheet]')) {
            for (const name of Object.keys(css)) if (ln.href.includes('/sahdevcloud/ui/' + name)) { const st = d.createElement('style'); st.textContent = css[name]; ln.replaceWith(st); swapped.push(name); }
        }
        const kill = d.createElement('style');
        kill.textContent = '*,*::before,*::after{transition:none!important;animation:none!important}';
        d.head.appendChild(kill);
        if (patch) patch(d, url);
        return [...new Set(swapped)];
    };
    const workspacePages = () => [...new Set([...document.querySelectorAll('.sdv-nav-group a[href^="addonmodules.php"], .sdv-brand[href^="addonmodules.php"]')].map(a => a.href))];
    // The Ops Copilot page inserts a new empty session on every visit without &session=, on any subtab, so pass
    // copilotSession (the session_uuid of one of your threads in its Recent Threads list). Without it those pages are
    // skipped, not loaded.
    const run = async ({ pages = workspacePages(), themes = ['white', 'dark', 'black'], css = {}, patch = null, keep = false, copilotSession = '' } = {}) => {
        const writes = u => /action=admin_copilot\b/.test(u) && !/[?&]session=/.test(u);
        const skipped = copilotSession ? [] : pages.filter(writes);
        pages = copilotSession ? pages.map(u => writes(u) ? u + '&session=' + encodeURIComponent(copilotSession) : u) : pages.filter(u => !writes(u));
        const state = window.__sdvRun = { done: 0, total: pages.length, fails: [], errors: skipped.map(u => 'skipped, would create an empty Ops Session (pass copilotSession): ' + u), swapped: {}, frames: [] };
        for (const url of pages) {
            const page = url.replace(/^.*action=/, '').replace(/^.*addonmodules.*$/, 'default');
            try {
                const f = await load(url);
                const d = f.contentDocument, w = f.contentWindow;
                state.swapped[page] = prepare(f, url, css, patch);
                const original = [...d.querySelectorAll('[data-sahdev-theme]')].map(e => [e, e.getAttribute('data-sahdev-theme')]);
                if (!original.length) state.errors.push(page + ': no Sahdev theme root (signed out or an error page?)');
                for (const theme of themes) {
                    original.forEach(([e]) => e.setAttribute('data-sahdev-theme', theme));
                    d.getAnimations && d.getAnimations().forEach(a => { try { a.finish(); } catch (e) {} });
                    w.getComputedStyle(d.body).color; // flush
                    state.fails.push(...check(d, w, page, theme));
                }
                original.forEach(([e, t]) => e.setAttribute('data-sahdev-theme', t));
                if (keep) state.frames.push(f); else f.remove();
            } catch (e) { state.errors.push(page + ': ' + e.message); }
            state.done++;
        }
        state.finished = true;
        return state;
    };
    const fetchCss = async (ref, repo = 'thekugelblitz/sahdev-connector') => {
        const list = await (await fetch(`https://api.github.com/repos/${repo}/contents/ui?ref=${ref}`)).json();
        if (!Array.isArray(list)) throw new Error('cannot list ui/ at ' + ref + ': ' + JSON.stringify(list).slice(0, 120));
        const names = list.map(f => f.name).filter(n => n.endsWith('.css'));
        return Object.fromEntries(await Promise.all(names.map(async n => [n, await (await fetch(`https://raw.githubusercontent.com/${repo}/${ref}/ui/${n}`)).text()])));
    };
    // The inline <style> blocks of PHP templates at that commit, keyed like files, so a template's own CSS is swapped the same
    // way (by its first 100 characters). Blocks holding PHP are left out: their printed text differs from the source.
    const fetchPhpStyles = async (ref, files = ['controllers/AdminController.php'], repo = 'thekugelblitz/sahdev-connector') => {
        const out = {};
        for (const file of files) {
            const src = await (await fetch(`https://raw.githubusercontent.com/${repo}/${ref}/${file}`)).text();
            [...src.matchAll(/<style>([\s\S]*?)<\/style>/g)].forEach((m, i) => { if (!m[1].includes('<?')) out[`${file}#${i}`] = m[1]; });
        }
        return out;
    };
    // One line per page, element and colour pair: count of failing element-theme pairs, the themes, the lowest ratio.
    const summary = fails => {
        const g = new Map();
        for (const f of fails) {
            const k = `${f.page} | ${f.el} | ${f.fgHex} on ${f.bg}`;
            const v = g.get(k) || { n: 0, themes: new Set(), min: Infinity, text: f.text };
            v.n++; v.themes.add(f.theme); v.min = Math.min(v.min, f.ratio); g.set(k, v);
        }
        return [...g].sort((a, b) => a[0].localeCompare(b[0])).map(([k, v]) => `${k} | x${v.n} ${[...v.themes].join('/')} min ${v.min} "${v.text}"`);
    };
    return { run, check, prepare, load, fetchCss, fetchPhpStyles, summary, workspacePages, ratio, rgba };
})();
'audit ready';
