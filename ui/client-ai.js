/* 6.9.94: the customer AI assistant in the WHMCS client area. Draws the chats from the data lib/ClientAiPage.php puts
   in #sdai-boot and talks to the same page with POST ai_op=... (CSRF token in every call). No libraries. */
(function () {
  'use strict';
  var root = document.getElementById('sdai');
  var bootEl = document.getElementById('sdai-boot');
  if (!root || !bootEl) return;
  var B;
  try { B = JSON.parse(bootEl.textContent || '{}'); } catch (e) { return; }

  var S = { chats: B.chats || [], projects: B.projects || [], project: null, archived: false, chat: null, msgs: [], lastId: 0, busy: false, busyWhat: '', busySince: 0,
    sending: false, stepping: false, poll: null, tick: null, watch: null, syncing: false, again: false, rev: '', calls: 0, seen: Date.now(), said: '', lost: 0, q: '', used: { day: B.limits.used_day, month: B.limits.used_month } };

  // ── Small helpers ─────────────────────────────────────────────────────────
  function h(tag, attrs, kids) {
    var el = document.createElement(tag);
    if (attrs) for (var k in attrs) {
      if (!Object.prototype.hasOwnProperty.call(attrs, k) || attrs[k] === null || attrs[k] === undefined || attrs[k] === false) continue;
      if (k === 'class') el.className = attrs[k];
      else if (k === 'text') el.textContent = attrs[k];
      else if (k === 'html') el.innerHTML = attrs[k];
      else if (k.slice(0, 2) === 'on') el.addEventListener(k.slice(2), attrs[k]);
      else el.setAttribute(k, attrs[k] === true ? '' : attrs[k]);
    }
    (kids || []).forEach(function (c) { if (c !== null && c !== undefined && c !== false) el.appendChild(typeof c === 'string' ? document.createTextNode(c) : c); });
    return el;
  }
  function esc(s) { return String(s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
  var PIC_TYPES = ['image/png', 'image/jpeg', 'image/webp', 'image/gif'];
  S.pics = [];
  var ICONS = {
    plus: 'M12 5v14M5 12h14', search: 'M11 4a7 7 0 1 0 0 14 7 7 0 0 0 0-14zm9 16-4.3-4.3', send: 'M12 19V5M5 12l7-7 7 7',
    more: 'M5 12h.01M12 12h.01M19 12h.01', side: 'M4 5h16v14H4zM9 5v14', menu: 'M4 7h16M4 12h16M4 17h16', chev: 'M9 6l6 6-6 6',
    spark: 'M12 3l1.8 5.2L19 10l-5.2 1.8L12 17l-1.8-5.2L5 10l5.2-1.8zM19 15l.8 2.2L22 18l-2.2.8L19 21l-.8-2.2L16 18l2.2-.8z',
    sun: 'M12 4V2M12 22v-2M4 12H2M22 12h-2M5.6 5.6 4.2 4.2M19.8 19.8l-1.4-1.4M5.6 18.4l-1.4 1.4M19.8 4.2l-1.4 1.4M12 7a5 5 0 1 0 0 10 5 5 0 0 0 0-10z',
    person: 'M12 12a4 4 0 1 0 0-8 4 4 0 0 0 0 8zM4 21a8 8 0 0 1 16 0', archive: 'M4 7h16v13H4zM3 4h18v3H3zM10 11h4',
    trash: 'M4 7h16M9 7V4h6v3M6 7l1 13h10l1-13', edit: 'M4 20h4L19 9l-4-4L4 16zM14 6l4 4', server: 'M4 5h16v6H4zM4 13h16v6H4zM8 8h.01M8 16h.01',
    folder: 'M3 7a2 2 0 0 1 2-2h4l2 2h8a2 2 0 0 1 2 2v8a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z', pin: 'M9 4h6l-1 6 4 3H6l4-3zM12 13v7',
    move: 'M3 7a2 2 0 0 1 2-2h4l2 2h8a2 2 0 0 1 2 2v8a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2zM10 13h6M13 10l3 3-3 3'
  };
  function icon(name, size) {
    var s = size || 18;
    var svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
    svg.setAttribute('width', s); svg.setAttribute('height', s); svg.setAttribute('viewBox', '0 0 24 24'); svg.setAttribute('fill', 'none');
    svg.setAttribute('stroke', 'currentColor'); svg.setAttribute('stroke-width', '1.8'); svg.setAttribute('stroke-linecap', 'round'); svg.setAttribute('stroke-linejoin', 'round');
    svg.setAttribute('aria-hidden', 'true');
    var p = document.createElementNS('http://www.w3.org/2000/svg', 'path'); p.setAttribute('d', ICONS[name] || ''); svg.appendChild(p);
    return svg;
  }
  function orb(busy) { return h('span', { class: 'sdai-orb' + (busy ? ' is-busy' : ''), 'aria-hidden': 'true' }); }

  // Other tabs of this browser hear about a change at once; other browsers and devices find it with sync().
  var others = window.BroadcastChannel ? new BroadcastChannel('sdai') : null;
  function api(op, data) {
    var body = new URLSearchParams();
    body.set('ai_op', op); body.set('token', B.token);
    Object.keys(data || {}).forEach(function (k) { if (data[k] !== undefined && data[k] !== null) body.set(k, String(data[k])); });
    var asks = op === 'sync' || op === 'poll';
    return fetch(B.api, { method: 'POST', signal: asks && window.AbortSignal && AbortSignal.timeout ? AbortSignal.timeout(20000) : undefined, credentials: 'same-origin', headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-Requested-With': 'XMLHttpRequest' }, body: body })
      .then(function (r) {
        return r.text().then(function (t) {
          var j; try { j = JSON.parse(t); } catch (e) { j = { ok: false, message: r.status === 403 ? 'This page is out of date. Reload it and try again.' : 'The assistant did not answer. Please try again.', network: true }; }
          return j;
        });
      }).catch(function () { return { ok: false, network: true, message: 'No connection. Check your internet and try again.' }; })
      .then(function (j) {
        if (!asks) { S.calls++; if (others && op !== 'list' && op !== 'open') others.postMessage(op); }
        return j;
      });
  }

  // Readable text from the accent colour on buttons.
  (function () {
    var a = getComputedStyle(root).getPropertyValue('--sdai-accent').trim();
    var m = /^#([0-9a-f]{6})$/i.exec(a);
    if (!m) return;
    var n = parseInt(m[1], 16), c = [n >> 16 & 255, n >> 8 & 255, n & 255].map(function (v) { v /= 255; return v <= 0.03928 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4); });
    var L = 0.2126 * c[0] + 0.7152 * c[1] + 0.0722 * c[2];
    root.style.setProperty('--sdai-on-accent', (1.05 / (L + 0.05)) >= 4.5 ? '#ffffff' : '#111111');
  })();
  var theme = localStorage.getItem('sdai-theme');
  if (theme === 'light' || theme === 'dark') root.setAttribute('data-theme', theme);

  // ── Markdown (escaped first; links http(s) or a WHMCS page only) ──────────
  function inline(t) {
    var codes = [];
    t = t.replace(/`([^`\n]+)`/g, function (_, c) { codes.push(c); return '\u0000' + (codes.length - 1) + '\u0000'; });
    t = esc(t);
    t = t.replace(/\[([^\]\n]+)\]\(([^)\s]+)\)/g, function (all, label, url) {
      var u = url.replace(/&amp;/g, '&');
      if (!/^https?:\/\//i.test(u) && !/^[a-z0-9_-]+\.php(\?[^\s"<>]*)?$/i.test(u) && !/^index\.php\?[^\s"<>]*$/i.test(u)) return label;
      return '<a href="' + esc(u) + '"' + (/^https?:/i.test(u) ? ' target="_blank" rel="noopener noreferrer"' : '') + '>' + label + '</a>';
    });
    t = t.replace(/(^|[\s(])(https?:\/\/[^\s<)]+[^\s<).,;:!?'"])/g, function (all, pre, url) {
      return pre + '<a href="' + url + '" target="_blank" rel="noopener noreferrer">' + url + '</a>';
    });
    t = t.replace(/\*\*([^*\n]+)\*\*/g, '<strong>$1</strong>').replace(/(^|[^*\w])\*([^*\n]+)\*(?=[^*\w]|$)/g, '$1<em>$2</em>');
    return t.replace(/\u0000(\d+)\u0000/g, function (_, i) { return '<code>' + esc(codes[+i]) + '</code>'; });
  }
  function md(src) {
    var out = h('div', { class: 'sdai-md' });
    var lines = String(src || '').replace(/\r\n?/g, '\n').split('\n');
    var i = 0, para = [];
    function flush() { if (para.length) { out.appendChild(h('p', { html: inline(para.join('\n')).replace(/\n/g, '<br>') })); para = []; } }
    while (i < lines.length) {
      var line = lines[i];
      var fence = /^\s*```\s*([\w+.-]*)\s*$/.exec(line);
      if (fence) {
        flush();
        var code = []; i++;
        while (i < lines.length && !/^\s*```\s*$/.test(lines[i])) { code.push(lines[i]); i++; }
        i++;
        out.appendChild(codeBlock(fence[1] || 'code', code.join('\n')));
        continue;
      }
      var head = /^(#{1,4})\s+(.+)$/.exec(line);
      if (head) { flush(); out.appendChild(h('h' + Math.min(4, head[1].length + 1), { html: inline(head[2]) })); i++; continue; }
      if (/^\s*([-*+]|\d+[.)])\s+/.test(line)) {
        flush();
        // 6.10.0: indented items are a sub-list of the item above, indented text continues it, and a blank line between
        // items keeps one list (and its numbering, from the first number).
        var marker = /^(\s*)([-*+]|(\d+)[.)])\s+/, first = marker.exec(line), base = first[1].length;
        var list = h(first[3] ? 'ol' : 'ul'), last = null, sub = null;
        if (first[3] && first[3] !== '1') list.setAttribute('start', first[3]);
        while (i < lines.length) {
          var l = lines[i], m = marker.exec(l), ind = (/^\s*/.exec(l) || [''])[0].length;
          if (/^\s*$/.test(l)) {
            var nx = lines[i + 1];
            if (nx !== undefined && marker.test(nx)) { i++; continue; }
            break;
          }
          if (m && ind <= base) {
            last = h('li', { html: inline(l.replace(marker, '')) }); sub = null;
            list.appendChild(last); i++; continue;
          }
          if (m && last) {
            if (!sub) { sub = h(m[3] ? 'ol' : 'ul'); last.appendChild(sub); }
            sub.appendChild(h('li', { html: inline(l.replace(marker, '')) })); i++; continue;
          }
          if (last && ind > base) { last.appendChild(h('div', { html: inline(l.trim()) })); i++; continue; }
          break;
        }
        out.appendChild(list); continue;
      }
      if (/^\s*>\s?/.test(line)) {
        flush(); var q = [];
        while (i < lines.length && /^\s*>\s?/.test(lines[i])) { q.push(lines[i].replace(/^\s*>\s?/, '')); i++; }
        out.appendChild(h('blockquote', { html: inline(q.join('\n')).replace(/\n/g, '<br>') })); continue;
      }
      if (/^\s*\|.*\|\s*$/.test(line) && i + 1 < lines.length && /^\s*\|[\s:|-]+\|\s*$/.test(lines[i + 1])) {
        flush();
        var cells = function (l) { return l.trim().replace(/^\||\|$/g, '').split('|').map(function (c) { return c.trim(); }); };
        var table = h('table'), thead = h('thead'), tr = h('tr');
        cells(line).forEach(function (c) { tr.appendChild(h('th', { html: inline(c) })); });
        thead.appendChild(tr); table.appendChild(thead); i += 2;
        var tbody = h('tbody');
        while (i < lines.length && /^\s*\|.*\|\s*$/.test(lines[i])) {
          var r = h('tr'); cells(lines[i]).forEach(function (c) { r.appendChild(h('td', { html: inline(c) })); }); tbody.appendChild(r); i++;
        }
        table.appendChild(tbody); out.appendChild(table); continue;
      }
      if (/^\s*$/.test(line)) { flush(); i++; continue; }
      para.push(line); i++;
    }
    flush();
    return out;
  }
  function codeBlock(lang, code) {
    var btn = h('button', { type: 'button', text: 'Copy' });
    btn.addEventListener('click', function () {
      (navigator.clipboard ? navigator.clipboard.writeText(code) : Promise.reject()).then(function () { btn.textContent = 'Copied'; setTimeout(function () { btn.textContent = 'Copy'; }, 1500); }, function () { btn.textContent = 'Select and copy'; });
    });
    return h('div', { class: 'sdai-code' }, [h('div', { class: 'sdai-code-head' }, [h('span', { text: lang }), btn]), h('pre', {}, [h('code', { text: code })])]);
  }

  // ── Layout ────────────────────────────────────────────────────────────────
  var el = {};
  function layout() {
    root.innerHTML = '';
    el.list = h('nav', { class: 'sdai-list', 'aria-label': 'Your chats' });
    el.list.addEventListener('scroll', closeMenus);
    el.search = h('input', { type: 'search', placeholder: 'Search chats', 'aria-label': 'Search chats', oninput: function () { S.q = el.search.value.toLowerCase(); drawList(); } });
    el.archivedBtn = h('button', { type: 'button', class: 'sdai-archived', onclick: toggleArchived }, [icon('archive', 16), h('span', { text: 'Archived chats' })]);
    el.meter = h('div');
    var side = h('aside', { class: 'sdai-side', 'aria-label': 'Chats' }, [
      h('div', { class: 'sdai-side-top' }, [h('div', { class: 'sdai-brand' }, [orb(false), h('span', { text: B.name })]),
        h('button', { type: 'button', class: 'sdai-icon', 'aria-label': 'Close the chat list', onclick: function () { root.classList.remove('is-side-open'); } }, [icon('side')])]),
      h('button', { type: 'button', class: 'sdai-new', onclick: newChat }, [icon('plus', 16), h('span', { text: 'New chat' })]),
      el.hosting = h('div', { class: 'sdai-hosting' }),
      el.projects = h('div', { class: 'sdai-projects' }),
      h('div', { class: 'sdai-search' }, [icon('search', 15), el.search]),
      el.list,
      h('div', { class: 'sdai-side-foot' }, [el.archivedBtn, el.meter])
    ]);
    el.title = h('div', { class: 'sdai-head-title', text: '' });
    el.person = h('button', { type: 'button', class: 'sdai-pill', onclick: askPerson, title: 'Open a support ticket with this chat' }, [icon('person', 15), h('span', { text: 'Ask a person' })]);
    var head = h('header', { class: 'sdai-head' }, [
      h('button', { type: 'button', class: 'sdai-icon sdai-menu-btn', 'aria-label': 'Show chats', onclick: function () { root.classList.add('is-side-open'); } }, [icon('menu')]),
      el.title, el.person,
      h('button', { type: 'button', class: 'sdai-icon', 'aria-label': 'Light or dark', title: 'Light or dark', onclick: toggleTheme }, [icon('sun')])
    ]);
    el.thread = h('div', { class: 'sdai-thread', 'aria-live': 'polite' });
    // 6.10.1: a known problem on the customer's server, before anything else.
    var banner = (B.incidents || []).length ? h('div', { class: 'sdai-incident', role: 'status' }, [h('strong', { text: 'We are working on a problem that may affect your services.' })].concat(B.incidents.map(function (i) {
      return h('div', {}, [i.title + (i.stage ? ' (' + i.stage + ')' : '') + ' ', i.url ? h('a', { href: i.url, target: '_blank', rel: 'noopener', text: 'Live updates' }) : null]);
    }))) : null;
    el.scroll = h('section', { class: 'sdai-scroll' }, [el.thread]);
    el.text = h('textarea', { rows: '1', placeholder: 'Message ' + B.name + '…', 'aria-label': 'Your message', maxlength: String(B.limits.chars) });
    el.text.addEventListener('input', function () { grow(); drawSend(); });
    // 6.10.5: pictures (screenshots) by the + button, paste or drop.
    var picsOn = !!(B.images && B.images.day > 0);
    el.pics = h('div', { class: 'sdai-pics', hidden: true });
    el.file = picsOn ? h('input', { type: 'file', accept: PIC_TYPES.join(','), multiple: true, hidden: true, onchange: function () { addPics(el.file.files); el.file.value = ''; } }) : null;
    el.attach = picsOn ? h('button', { type: 'button', class: 'sdai-attach', title: 'Add a screenshot', 'aria-label': 'Add a screenshot' , onclick: function () { el.file.click(); } }, [icon('plus', 18)]) : null;
    if (picsOn) el.text.addEventListener('paste', function (e) { var f = e.clipboardData && e.clipboardData.files; if (f && f.length) { e.preventDefault(); addPics(f); } });
    el.text.addEventListener('keydown', function (e) { if (e.key === 'Enter' && !e.shiftKey && !e.isComposing) { e.preventDefault(); send(); } });
    el.send = h('button', { type: 'submit', class: 'sdai-send', 'aria-label': 'Send' }, [icon('send', 18)]);
    el.count = h('span', { class: 'sdai-count' });
    el.account = accountPicker();
    var form = h('form', { class: 'sdai-composer', onsubmit: function (e) { e.preventDefault(); send(); } }, [el.pics, el.text, h('div', { class: 'sdai-composer-bar' }, [el.attach, el.file, el.account, el.count, el.send])]);
    if (picsOn) {
      form.addEventListener('dragover', function (e) { e.preventDefault(); });
      form.addEventListener('drop', function (e) { if (e.dataTransfer && e.dataTransfer.files.length) { e.preventDefault(); addPics(e.dataTransfer.files); } });
    }
    el.form = form;
    el.gate = h('div', { class: 'sdai-gate', hidden: true });
    el.foot = h('div', {});
    var main = h('main', { class: 'sdai-main' }, [head, banner, el.scroll,
      h('div', { class: 'sdai-composer-wrap' }, [el.gate, form, el.foot])]);
    root.appendChild(side); root.appendChild(h('div', { class: 'sdai-scrim', onclick: function () { root.classList.remove('is-side-open'); } })); root.appendChild(main);
    document.addEventListener('click', function (e) { if (!e.target.closest || !e.target.closest('.sdai-menu, .sdai-item-more')) closeMenus(); });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape') { closeMenus(); closeDialog(); root.classList.remove('is-side-open'); } });
  }
  function accountPicker() {
    var list = (B.services || []).filter(function (v) { return v.domain || v.product; });
    if (!list.length) return null;
    var sel = h('select', { 'aria-label': 'Which hosting account this chat is about' }, [h('option', { value: '0', text: 'Any account' })].concat(list.map(function (v) {
      return h('option', { value: String(v.id), text: v.domain || v.product });
    })));
    if (list.length === 1) sel.value = String(list[0].id);
    sel.addEventListener('change', function () { if (S.chat) api('service', { uuid: S.chat.uuid, service_id: sel.value }); drawHosting(); });
    el.accountSel = sel;
    return h('label', { class: 'sdai-account', title: 'Which hosting account this chat is about' }, [icon('server', 14), sel]);
  }
  // The customer's hosting accounts in the sidebar: pick the one the assistant works on (the same as the message box picker).
  function drawHosting() {
    if (!el.hosting) return;
    el.hosting.innerHTML = '';
    var list = (B.services || []).filter(function (v) { return v.domain || v.product; });
    if (!list.length || !el.accountSel) return;
    var on = el.accountSel.value;
    var box = h('details', { class: 'sdai-hosting-box', open: localStorage.getItem('sdai-hosting') !== 'closed' }, [
      h('summary', {}, [icon('chev', 13), h('span', { text: 'Your hosting' }), h('small', { text: String(list.length) })])]);
    box.addEventListener('toggle', function () { localStorage.setItem('sdai-hosting', box.open ? 'open' : 'closed'); });
    var ul = h('div', { class: 'sdai-hosting-list', role: 'list' });
    list.forEach(function (v) {
      var picked = on === String(v.id);
      var note = B.hosting === 'off' ? 'Questions and checks from outside'
        : v.mcp ? (v.changes ? 'Can look and prepare changes' : 'Can look inside') : 'Checks from outside only';
      ul.appendChild(h('button', { type: 'button', role: 'listitem', class: 'sdai-acct' + (picked ? ' is-on' : ''), 'aria-pressed': picked ? 'true' : 'false',
        title: (v.product ? v.product + ' · ' : '') + note, onclick: function () {
          el.accountSel.value = picked ? '0' : String(v.id);
          el.accountSel.dispatchEvent(new Event('change'));
          root.classList.remove('is-side-open');
          toast(picked ? 'The assistant may look at any of your accounts.' : 'The assistant now works on ' + (v.domain || v.product) + '.');
          el.text.focus();
        } }, [
        h('span', { class: 'sdai-acct-dot' + (B.hosting !== 'off' && v.mcp ? ' is-live' : ''), 'aria-hidden': 'true' }),
        h('span', { class: 'sdai-acct-text' }, [h('strong', { text: v.domain || v.product }), h('small', { text: (v.product && v.domain ? v.product + ' · ' : '') + note })])]));
    });
    box.appendChild(ul);
    el.hosting.appendChild(box);
  }
  function grow() { el.text.style.height = 'auto'; el.text.style.height = Math.min(el.text.scrollHeight, 220) + 'px'; }
  function drawSend() {
    var n = el.text.value.length;
    el.send.disabled = S.sending || S.busy || (!el.text.value.trim() && !S.pics.length) || S.pics.some(function (p) { return !p.url; });
    el.count.textContent = n > B.limits.chars * 0.8 ? n + ' / ' + B.limits.chars : '';
  }
  // ── Pictures (6.10.5) ─────────────────────────────────────────────────────
  function addPics(files) {
    Array.prototype.slice.call(files || []).forEach(function (f) {
      if (PIC_TYPES.indexOf(f.type) < 0) { toast('Only pictures can be added (PNG, JPEG, WebP or GIF).'); return; }
      if (S.pics.length >= B.images.per) { toast('Add at most ' + B.images.per + ' pictures to one message.'); return; }
      if (f.size > 40 * 1048576) { toast('That picture is too big.'); return; }
      var slot = { url: '' };
      S.pics.push(slot); drawPics(); drawSend();
      var src = URL.createObjectURL(f);
      var img = new Image();
      var drop = function (why) { S.pics = S.pics.filter(function (p) { return p !== slot; }); drawPics(); drawSend(); toast(why); };
      img.onload = function () {
        // Made smaller here, as the server keeps it; PNG and GIF stay PNG (sharp text), the rest JPEG.
        var scale = Math.min(1, B.images.side / Math.max(img.naturalWidth, img.naturalHeight));
        var c = document.createElement('canvas');
        c.width = Math.max(1, Math.round(img.naturalWidth * scale)); c.height = Math.max(1, Math.round(img.naturalHeight * scale));
        var png = f.type === 'image/png' || f.type === 'image/gif';
        var ctx = c.getContext('2d');
        if (!png) { ctx.fillStyle = '#fff'; ctx.fillRect(0, 0, c.width, c.height); }
        ctx.drawImage(img, 0, 0, c.width, c.height);
        URL.revokeObjectURL(src);
        var max = B.images.mb * 1398101;
        var url = c.toDataURL(png ? 'image/png' : 'image/jpeg', 0.85);
        if (url.length > max) url = c.toDataURL('image/jpeg', 0.85);
        if (url.length > max) return drop('That picture is too big: at most ' + B.images.mb + ' MB.');
        slot.url = url; drawPics(); drawSend();
      };
      img.onerror = function () { URL.revokeObjectURL(src); drop('That picture could not be opened.'); };
      img.src = src;
    });
  }
  function drawPics() {
    if (!el.pics) return;
    el.pics.innerHTML = '';
    el.pics.hidden = !S.pics.length;
    S.pics.forEach(function (p) {
      el.pics.appendChild(h('div', { class: 'sdai-pic' + (p.url ? '' : ' is-loading') }, [p.url ? h('img', { src: p.url, alt: 'Picture to send' }) : null,
        h('button', { type: 'button', class: 'sdai-pic-del', 'aria-label': 'Remove this picture', onclick: function () { S.pics = S.pics.filter(function (x) { return x !== p; }); drawPics(); drawSend(); } }, ['\u00d7'])]));
    });
  }
  function userMsg(m) {
    var d = m.data || {};
    var srcs = (d.local_images || []).concat((d.images || []).map(function (im) { return B.image_url + encodeURIComponent(S.chat ? S.chat.uuid : '') + '&i=' + encodeURIComponent(im.id); }));
    return h('div', { class: 'sdai-msg sdai-msg-user' + (srcs.length ? ' has-pics' : '') }, [
      srcs.length ? h('div', { class: 'sdai-msg-pics' }, srcs.map(function (s) {
        var pic = h('img', { src: s, alt: 'Picture you added', loading: 'lazy' });
        return s.slice(0, 5) === 'data:' ? pic : h('a', { href: s, target: '_blank', rel: 'noopener' }, [pic]);
      })) : null,
      m.text ? h('div', { class: 'sdai-bubble', text: m.text }) : null]);
  }
  // 6.10.59: in place of the message box: the terms before the first message, or why this chat goes no further.
  function drawGate() {
    var stop = B.accepted ? S.stopped : null;
    el.form.hidden = !B.accepted || !!stop;
    el.gate.hidden = !el.form.hidden;
    el.gate.innerHTML = '';
    if (el.foot.getAttribute('data-on') !== String(B.accepted)) { // drawn again only when it changes, so its links keep the focus
      el.foot.setAttribute('data-on', String(B.accepted));
      el.foot.innerHTML = '';
      var note = footNote();
      if (note) el.foot.appendChild(note);
    }
    if (stop) {
      el.gate.appendChild(h('p', { text: stop.text }));
      el.gate.appendChild(h('div', { class: 'sdai-gate-do' }, [
        stop.ticket ? h('a', { class: 'sdai-btn is-primary', href: B.links.tickets, text: 'Your tickets' }) : h('button', { type: 'button', class: 'sdai-btn is-primary', text: 'Send to our team', onclick: askPerson }),
        h('button', { type: 'button', class: 'sdai-btn', text: 'New chat', onclick: newChat })]));
    } else if (!B.accepted) {
      var terms = h('a', { href: B.terms_url, target: '_blank', rel: 'noopener', text: 'AI support terms' });
      if (!B.may_accept) { el.gate.appendChild(h('p', {}, ['The client has not accepted the ', terms, ' yet. Only the client can do that.'])); return; }
      var ok = h('button', { type: 'button', class: 'sdai-btn is-primary', text: 'I accept the terms' });
      ok.addEventListener('click', function () { ok.disabled = true; setTerms(true).then(function () { ok.disabled = false; }); });
      el.gate.appendChild(h('p', {}, [B.name + ' is AI, not a person. It can read your services and hosting to help you. It changes something only after you approve that change with your PIN. Please read the ', terms, ' first.']));
      el.gate.appendChild(h('div', { class: 'sdai-gate-do' }, [ok]));
    }
  }
  function setTerms(on) {
    return api('terms', { on: on ? 1 : 0 }).then(function (r) {
      if (!r.ok) { toast(r.message); return; }
      B.accepted = r.accepted;
      drawGate(); draw();
      if (on) el.text.focus();
    });
  }
  // 6.10.6: the note under the message box, with "by chatting here you agree to our Terms and Privacy Policy".
  function footNote() {
    var L = B.legal || {};
    var link = function (href, text) { return h('a', { href: href, target: '_blank', rel: 'noopener', text: text }); };
    var docs = [L.terms ? link(L.terms, 'Terms of Service') : null, L.terms && L.privacy ? ' and ' : null, L.privacy ? link(L.privacy, 'Privacy Policy') : null];
    var agree = L.terms || L.privacy ? [(B.disclaimer ? ' ' : '') + 'By chatting here you agree to our '].concat(docs, ['.']) : [];
    var own = B.accepted && B.may_accept ? [' ', link(B.terms_url, 'AI support terms'), ' · ', h('button', { type: 'button', text: 'Switch off', onclick: function () {
      dialog('Switch off ' + B.name + '?', 'It answers nothing and changes nothing until you accept the terms again. Your chats stay here.', null, 'Switch off', false, function () { setTerms(false); });
    } })] : [];
    if (!B.disclaimer && !agree.length && !own.length) return null;
    return h('p', { class: 'sdai-foot' }, [B.disclaimer || null].concat(agree, own));
  }
  function drawMeter() {
    el.meter.innerHTML = '';
    if (!B.limits.day) return;
    var left = Math.max(0, B.limits.day - S.used.day);
    el.meter.appendChild(h('div', { text: left + ' of ' + B.limits.day + ' messages left today' }));
    el.meter.appendChild(h('div', { class: 'sdai-meter', role: 'progressbar', 'aria-valuemin': '0', 'aria-valuemax': String(B.limits.day), 'aria-valuenow': String(S.used.day) },
      [h('i', { style: 'width:' + Math.min(100, Math.round(100 * S.used.day / B.limits.day)) + '%' })]));
  }
  function toggleTheme() {
    var now = root.getAttribute('data-theme');
    var dark = now === 'dark' || (now === 'auto' && window.matchMedia && matchMedia('(prefers-color-scheme: dark)').matches);
    var next = dark ? 'light' : 'dark';
    root.setAttribute('data-theme', next); localStorage.setItem('sdai-theme', next);
  }

  // ── Chat list ─────────────────────────────────────────────────────────────
  function drawList() {
    el.list.innerHTML = '';
    el.archivedBtn.lastChild.textContent = S.archived ? 'Back to chats' : 'Archived chats';
    drawProjects();
    // Chats of a project live in the project (search and Archived show every chat).
    var items = S.chats.filter(function (c) { return S.q ? c.title.toLowerCase().indexOf(S.q) >= 0 : (S.archived || !c.project); });
    if (!items.length) {
      el.list.appendChild(h('p', { class: 'sdai-empty-list', text: S.q ? 'No chat matches.' : (S.archived ? 'No archived chats.' : 'Your chats will appear here.') }));
      return;
    }
    var groups = {}, order = ['Pinned', 'Today', 'Yesterday', 'Last 7 days', 'Last 30 days', 'Older', 'Archived'];
    var now = new Date(), day0 = new Date(now.getFullYear(), now.getMonth(), now.getDate()).getTime() / 1000;
    items.forEach(function (c) {
      var g = S.archived ? 'Archived' : c.pinned ? 'Pinned' : c.updated_at >= day0 ? 'Today' : c.updated_at >= day0 - 86400 ? 'Yesterday' : c.updated_at >= day0 - 7 * 86400 ? 'Last 7 days' : c.updated_at >= day0 - 30 * 86400 ? 'Last 30 days' : 'Older';
      (groups[g] = groups[g] || []).push(c);
    });
    order.forEach(function (g) {
      if (!groups[g]) return;
      el.list.appendChild(h('div', { class: 'sdai-group', text: g }));
      groups[g].forEach(function (c) { el.list.appendChild(chatRow(c)); });
    });
  }
  function chatRow(c) {
    var on = S.chat && S.chat.uuid === c.uuid;
    var p = c.project && projectOf(c.project);
    var more = h('button', { type: 'button', class: 'sdai-item-more', 'aria-label': 'More for ' + c.title, 'aria-haspopup': 'menu', 'aria-expanded': 'false' }, [icon('more', 16)]);
    var item = h('div', { class: 'sdai-item' + (on ? ' is-on' : '') }, [
      h('button', { type: 'button', class: 'sdai-item-open', title: c.title + (p ? ' · ' + p.name : ''), 'aria-current': on ? 'page' : null, onclick: function () { openChat(c.uuid); } },
        [c.pinned ? h('span', { class: 'sdai-pin', 'aria-label': 'Pinned' }, [icon('pin', 12)]) : null, c.title]),
      c.busy ? h('span', { class: 'sdai-dot', title: 'Answering' }) : null, more]);
    more.addEventListener('click', function (e) { e.stopPropagation(); itemMenu(item, more, c); });
    return item;
  }

  // ── Projects and groups ───────────────────────────────────────────────────
  function projectOf(uuid) { for (var i = 0; i < S.projects.length; i++) { if (S.projects[i].uuid === uuid) return S.projects[i]; } return null; }
  function serviceName(id) { var v = (B.services || []).filter(function (x) { return x.id === id; })[0]; return v ? (v.domain || v.product) : ''; }
  function drawProjects() {
    if (!el.projects) return;
    el.projects.innerHTML = '';
    var box = h('details', { class: 'sdai-hosting-box', open: localStorage.getItem('sdai-projects') !== 'closed' }, [
      h('summary', {}, [icon('chev', 13), h('span', { text: 'Projects' }), h('small', { text: S.projects.length ? String(S.projects.length) : '' }),
        h('button', { type: 'button', class: 'sdai-mini', 'aria-label': 'New project', title: 'New project', onclick: function (e) { e.preventDefault(); projectDialog(null); } }, [icon('plus', 14)])])]);
    box.addEventListener('toggle', function () { localStorage.setItem('sdai-projects', box.open ? 'open' : 'closed'); });
    var list = h('div', { class: 'sdai-hosting-list' });
    if (!S.projects.length) {
      list.appendChild(h('button', { type: 'button', class: 'sdai-proj is-empty', onclick: function () { projectDialog(null); } }, [icon('plus', 14), h('span', { text: 'Start a project: a site, a shop, a move…' })]));
    }
    var last = null;
    S.projects.forEach(function (p) {
      if (p.group !== last) { last = p.group; if (p.group) list.appendChild(h('div', { class: 'sdai-proj-group', text: p.group })); }
      var on = S.project === p.uuid;
      list.appendChild(h('button', { type: 'button', class: 'sdai-proj' + (on ? ' is-on' : ''), 'aria-current': on ? 'page' : null, title: p.name + (p.service_id ? ' · ' + serviceName(p.service_id) : ''),
        onclick: function () { openProject(p.uuid); } }, [icon('folder', 15), h('span', { class: 'sdai-proj-name', text: p.name }), p.chats ? h('small', { text: String(p.chats) }) : null]));
    });
    box.appendChild(list);
    el.projects.appendChild(box);
  }
  function openProject(uuid) {
    stopPoll();
    S.chat = null; S.msgs = []; S.lastId = 0; S.busy = false; S.project = uuid;
    var p = projectOf(uuid);
    if (p && el.accountSel && p.service_id) el.accountSel.value = String(p.service_id);
    history.replaceState(null, '', '#p=' + uuid);
    root.classList.remove('is-side-open');
    drawList(); drawHosting(); draw();
    el.text.focus({ preventScroll: true });
  }
  function projectView(p) {
    var chats = S.chats.filter(function (c) { return c.project === p.uuid; });
    var list = h('div', { class: 'sdai-pview-chats' });
    chats.forEach(function (c) { list.appendChild(chatRow(c)); });
    return h('div', { class: 'sdai-pview' }, [
      h('div', { class: 'sdai-pview-head' }, [h('span', { class: 'sdai-pview-icon' }, [icon('folder', 22)]), h('div', {}, [
        h('h1', { text: p.name }),
        h('p', { text: [p.group ? 'Group: ' + p.group : '', p.service_id ? 'Works on ' + serviceName(p.service_id) : 'Any of your accounts'].filter(Boolean).join(' · ') })]),
        h('button', { type: 'button', class: 'sdai-btn', onclick: function () { projectDialog(p); } }, [icon('edit', 15), 'Edit'])]),
      h('div', { class: 'sdai-pview-notes' }, [h('strong', { text: 'Project instructions' }),
        p.instructions ? h('p', { text: p.instructions }) : h('p', { class: 'is-muted', text: 'Tell the assistant what this project is about: the site, the goal, the style you like. Every chat here starts with it.' })]),
      (p.notes && p.notes.length) ? h('div', { class: 'sdai-pview-notes' }, [h('strong', { text: 'What the assistant remembers' }),
        h('p', { class: 'is-muted', text: 'Facts it saved in this project\'s chats. Every chat here reads them. Delete any that are wrong.' }),
        h('ul', { class: 'sdai-pnotes' }, p.notes.map(function (n) {
          return h('li', {}, [h('span', { text: n.text }), h('button', { type: 'button', class: 'sdai-pnote-del', title: 'Delete', 'aria-label': 'Delete this note', onclick: function () {
            api('project_note_delete', { project: p.uuid, note: n.id }).then(function (r) { if (!r.ok) return toast(r.message); S.projects = r.projects; draw(); });
          } }, [icon('trash', 14)])]);
        }))]) : null,
      h('div', { class: 'sdai-group', text: chats.length ? 'Chats in this project' : 'No chats yet: write below to start one.' }), list]);
  }
  function projectDialog(p) {
    var groups = [];
    S.projects.forEach(function (x) { if (x.group && groups.indexOf(x.group) < 0) groups.push(x.group); });
    var name = h('input', { type: 'text', maxlength: '80', value: p ? p.name : '', placeholder: 'e.g. Bakery shop redesign', 'aria-label': 'Project name' });
    var group = h('input', { type: 'text', maxlength: '40', value: p ? p.group : '', placeholder: 'e.g. Clients, My sites', list: 'sdai-groups', 'aria-label': 'Group' });
    var dl = h('datalist', { id: 'sdai-groups' }, groups.map(function (g) { return h('option', { value: g }); }));
    var acct = h('select', { 'aria-label': 'Hosting account' }, [h('option', { value: '0', text: 'Any of my accounts' })].concat((B.services || []).map(function (v) {
      return h('option', { value: String(v.id), text: v.domain || v.product });
    })));
    acct.value = String(p ? p.service_id : (el.accountSel ? el.accountSel.value : 0));
    var notes = h('textarea', { rows: '5', maxlength: '4000', placeholder: 'What should the assistant know? The goal, the pages, colours, tone…', 'aria-label': 'Project instructions' });
    notes.value = p ? p.instructions : '';
    var form = h('div', { class: 'sdai-form' }, [
      h('label', {}, [h('span', { text: 'Name' }), name]), h('label', {}, [h('span', { text: 'Group (optional)' }), group, dl]),
      h('label', {}, [h('span', { text: 'Hosting account' }), acct]), h('label', {}, [h('span', { text: 'Instructions' }), notes]),
      p ? h('button', { type: 'button', class: 'sdai-link-danger', text: 'Delete project', onclick: function () {
        dialog('Delete this project?', 'Its chats stay, outside any project. The project name and instructions go.', null, 'Delete', true, function () {
          api('project_delete', { project: p.uuid }).then(function (r) {
            if (!r.ok) return toast(r.message);
            S.projects = r.projects; S.chats = r.chats; if (S.project === p.uuid) S.project = null;
            drawList(); draw(); toast('Project deleted.');
          });
        });
      } }) : null]);
    dialog(p ? 'Edit project' : 'New project', null, form, p ? 'Save' : 'Create', false, function () {
      api('project_save', { project: p ? p.uuid : '', name: name.value, group: group.value, service_id: acct.value, instructions: notes.value }).then(function (r) {
        if (r.projects) S.projects = r.projects;
        if (!r.ok) { toast(r.message); return; }
        if (!p) openProject(r.project); else { drawList(); draw(); }
        toast(r.message);
      });
    });
    name.focus();
  }
  function moveDialog(c) {
    var sel = h('select', { 'aria-label': 'Project' }, [h('option', { value: '', text: 'No project' })].concat(S.projects.map(function (p) { return h('option', { value: p.uuid, text: (p.group ? p.group + ' › ' : '') + p.name }); })));
    sel.value = c.project || '';
    dialog('Move to a project', S.projects.length ? 'The chat then works on the project\'s account and follows its instructions.' : 'You have no projects yet. Make one with + next to Projects.', h('div', { class: 'sdai-form' }, [sel]), 'Move', false, function () { manage(c, 'move', '', sel.value); });
  }
  function closeMenus() { root.querySelectorAll('.sdai-menu').forEach(function (m) { m.remove(); }); root.querySelectorAll('.sdai-item-more[aria-expanded="true"]').forEach(function (b) { b.setAttribute('aria-expanded', 'false'); }); }
  function itemMenu(item, btn, c) {
    var open = btn.getAttribute('aria-expanded') === 'true';
    closeMenus();
    if (open) return;
    btn.setAttribute('aria-expanded', 'true');
    var menu = h('div', { class: 'sdai-menu', role: 'menu' }, [
      h('button', { type: 'button', role: 'menuitem', onclick: function () { closeMenus(); rename(c); } }, [icon('edit', 15), 'Rename']),
      S.archived ? null : h('button', { type: 'button', role: 'menuitem', onclick: function () { closeMenus(); manage(c, c.pinned ? 'unpin' : 'pin'); } }, [icon('pin', 15), c.pinned ? 'Unpin' : 'Pin']),
      S.archived ? null : h('button', { type: 'button', role: 'menuitem', onclick: function () { closeMenus(); moveDialog(c); } }, [icon('move', 15), 'Move to project']),
      h('button', { type: 'button', role: 'menuitem', onclick: function () { closeMenus(); manage(c, S.archived ? 'unarchive' : 'archive'); } }, [icon('archive', 15), S.archived ? 'Move back to chats' : 'Archive']),
      h('button', { type: 'button', role: 'menuitem', class: 'is-danger', onclick: function () { closeMenus(); remove(c); } }, [icon('trash', 15), 'Delete'])
    ]);
    // Placed over the whole app, so the scrolling chat list never cuts it off.
    root.appendChild(menu);
    var b = btn.getBoundingClientRect(), r = root.getBoundingClientRect();
    var top = b.bottom - r.top + 4;
    if (top + menu.offsetHeight > r.height - 8) top = Math.max(8, b.top - r.top - menu.offsetHeight - 4);
    menu.style.top = top + 'px';
    menu.style.left = Math.max(8, Math.min(b.right - r.left - menu.offsetWidth, r.width - menu.offsetWidth - 8)) + 'px';
    menu.style.right = 'auto';
    menu.querySelector('button').focus();
  }
  function toggleArchived() {
    S.archived = !S.archived;
    api('list', { archived: S.archived ? 1 : 0 }).then(function (r) { if (r.ok) { S.chats = r.chats; S.projects = r.projects || S.projects; drawList(); } });
  }
  function refreshList() { return api('list', { archived: S.archived ? 1 : 0 }).then(function (r) { if (r.ok) { S.chats = r.chats; S.projects = r.projects || S.projects; drawList(); if (!S.chat && S.project) draw(); } }); }
  function manage(c, op, title, project) {
    return api('manage', { uuid: c.uuid, op: op, title: title, project: project }).then(function (r) {
      if (!r.ok) return toast(r.message);
      if (op === 'move' || op === 'pin' || op === 'unpin') {
        if (r.projects) S.projects = r.projects;
        if (op === 'move' && S.chat && S.chat.uuid === c.uuid) S.chat.project = project || '';
        refreshList(); if (!S.chat) draw();
        toast(op === 'move' ? (project ? 'Moved to ' + (projectOf(project) || {}).name + '.' : 'Moved out of the project.') : op === 'pin' ? 'Pinned.' : 'Unpinned.');
        return;
      }
      if ((op === 'delete' || op === 'archive' || op === 'unarchive') && S.chat && S.chat.uuid === c.uuid) newChat();
      if (op === 'rename' && S.chat && S.chat.uuid === c.uuid) { S.chat.title = title; el.title.textContent = title; }
      refreshList();
      toast(op === 'archive' ? 'Chat archived.' : op === 'unarchive' ? 'Chat moved back.' : op === 'delete' ? 'Chat deleted.' : 'Renamed.');
    });
  }
  function rename(c) {
    var input = h('input', { type: 'text', value: c.title, maxlength: '80', 'aria-label': 'Chat name' });
    dialog('Rename chat', null, input, 'Save', false, function () { var t = input.value.trim(); if (t) manage(c, 'rename', t); });
  }
  function remove(c) {
    dialog('Delete this chat?', '"' + c.title + '" will be removed from your chats. This cannot be undone.', null, 'Delete', true, function () { manage(c, 'delete'); });
  }

  // ── Dialog and toast ──────────────────────────────────────────────────────
  function dialog(title, text, extra, okText, danger, onOk) {
    closeDialog();
    var ok = h('button', { type: 'button', class: 'sdai-btn ' + (danger ? 'is-danger' : 'is-primary'), text: okText });
    var box = h('div', { class: 'sdai-dialog', role: 'dialog', 'aria-modal': 'true', 'aria-label': title }, [h('div', {}, [
      h('h3', { text: title }), text ? h('p', { text: text }) : null, extra,
      h('div', { class: 'sdai-dialog-do' }, [h('button', { type: 'button', class: 'sdai-btn', text: 'Cancel', onclick: closeDialog }), ok])])]);
    ok.addEventListener('click', function () { closeDialog(); onOk(); });
    if (extra && extra.tagName === 'INPUT') extra.addEventListener('keydown', function (e) { if (e.key === 'Enter') ok.click(); });
    box.addEventListener('click', function (e) { if (e.target === box) closeDialog(); });
    root.appendChild(box);
    var first = extra && (extra.tagName === 'INPUT' ? extra : extra.querySelector && extra.querySelector('input, select, textarea'));
    (first || ok).focus();
  }
  function closeDialog() { var d = root.querySelector('.sdai-dialog'); if (d) d.remove(); }
  var toastTimer;
  function toast(text) {
    if (!text) return;
    var t = root.querySelector('.sdai-toast');
    if (!t) { t = h('div', { class: 'sdai-toast', role: 'status' }); root.appendChild(t); }
    t.textContent = text; clearTimeout(toastTimer);
    toastTimer = setTimeout(function () { t.remove(); }, 4200);
  }

  // ── Thread ────────────────────────────────────────────────────────────────
  function hero() {
    var list = (B.starters || []).slice(0, 6);
    var cards = h('div', { class: 'sdai-cards', 'data-n': String(list.length) });
    list.forEach(function (s) {
      cards.appendChild(h('button', { type: 'button', class: 'sdai-card', onclick: function () { el.text.value = s.prompt; grow(); send(); }, disabled: !B.accepted },
        [icon('spark', 20), h('strong', { text: s.title }), h('span', { text: s.prompt })]));
    });
    return h('div', { class: 'sdai-hero' }, [orb(false), h('h1', { text: 'Hi' + (B.first ? ' ' + B.first : '') + '! I\'m ' + B.name }),
      B.tagline ? h('p', { text: B.tagline }) : null, cards]);
  }
  function draw() {
    el.thread.innerHTML = '';
    drawGate();
    var proj = S.project && projectOf(S.project);
    el.title.textContent = S.chat ? (proj ? proj.name + ' › ' : '') + S.chat.title : (proj ? proj.name : '');
    el.person.style.display = S.chat ? '' : 'none';
    el.text.placeholder = proj && !S.chat ? 'Start a chat in ' + proj.name + '…' : 'Message ' + B.name + '…';
    if (!S.chat && !S.msgs.length) { el.thread.appendChild(proj ? projectView(proj) : hero()); drawSend(); return; }
    var work = [];
    var lastAi = null;
    S.msgs.forEach(function (m, idx) {
      if (m.role === 'activity') { work.push(m); return; }
      if (m.role === 'user') { work = []; el.thread.appendChild(userMsg(m)); return; }
      if (m.role === 'note') {
        if (work.length) { el.thread.appendChild(workBlock(work, false)); work = []; }
        var note = h('div', { class: 'sdai-note' + (m.data && m.data.error ? ' is-error' : '') }, [m.text]);
        if (m.data && m.data.tid) note.appendChild(h('span', {}, [' ', h('a', { href: B.links.tickets, text: 'Your tickets' })]));
        if (m.data && m.data.op_id) note.appendChild(h('span', {}, [' ', h('a', { href: B.links.changes, text: 'Changes to your hosting' })]));
        el.thread.appendChild(note); return;
      }
      var body = h('div', { class: 'sdai-body' });
      if (work.length) { body.appendChild(workBlock(work, false)); work = []; }
      body.appendChild(md(m.text));
      var steps = (m.data && m.data.steps) || [];
      if (steps.length) body.appendChild(stepsBlock(m, steps));
      var row = h('div', { class: 'sdai-msg sdai-msg-ai' }, [orb(false), body]);
      el.thread.appendChild(row);
      lastAi = { m: m, body: body };
    });
    if (S.busy || S.sending) {
      // 6.10.3: the answer as it is written, then the status line.
      var draft = S.draft ? md(S.draft) : null;
      if (draft) draft.classList.add('sdai-draft');
      var live = h('div', { class: 'sdai-msg sdai-msg-ai' }, [orb(true), h('div', { class: 'sdai-body' }, [
        work.length ? workBlock(work, true) : null, draft,
        draft ? null : h('div', { class: 'sdai-live', role: 'status' }, [h('span', { class: 'sdai-live-text', text: (S.busyWhat || 'Thinking') + '…' }), el.secs = h('small')])])]);
      el.thread.appendChild(live);
      tickSecs();
    } else if (work.length) {
      el.thread.appendChild(workBlock(work, false));
    }
    if (lastAi && !S.busy && !S.sending && lastAi.m.data && lastAi.m.data.chips && lastAi.m.data.chips.length) {
      var chips = h('div', { class: 'sdai-chips', 'aria-label': 'Suggestions' });
      lastAi.m.data.chips.forEach(function (c) {
        chips.appendChild(h('button', { type: 'button', class: 'sdai-chip', text: c, onclick: function () {
          el.text.value = el.text.value.trim() ? el.text.value.trim() + '\n' + c : c; grow(); drawSend(); el.text.focus();
        } }));
      });
      lastAi.body.appendChild(chips);
    }
    drawSend();
  }
  function workBlock(items, open) {
    var bad = items.filter(function (a) { return a.data && a.data.ok === false; }).length;
    var list = h('ol');
    items.forEach(function (a) {
      var ok = !(a.data && a.data.ok === false);
      list.appendChild(h('li', { class: 'sdai-act' }, [h('details', {}, [
        h('summary', {}, [h('span', { class: ok ? 'is-ok' : 'is-bad', text: ok ? '✓' : '✕', 'aria-label': ok ? 'done' : 'did not work' }), h('span', { text: a.text })]),
        a.data && a.data.detail ? h('pre', { text: a.data.detail }) : null])]));
    });
    var d = h('details', { class: 'sdai-work' }, [h('summary', {}, [icon('chev', 14), h('span', { text: (open ? 'Working' : 'Worked') + ' · ' + items.length + (items.length === 1 ? ' step' : ' steps') + (bad ? ' (' + bad + ' did not work)' : '') })]), list]);
    if (open) d.open = true;
    return d;
  }
  function stepsBlock(m, steps) {
    var box = h('div', { class: 'sdai-steps' });
    var names = { 'new': 'Waits for you', applied: 'Done', declined: 'Declined', undone: 'Undone', failed: 'Did not work', refused: 'Not run' };
    steps.forEach(function (st, i) {
      var state = st.state || 'new';
      var card = h('div', { class: 'sdai-step is-' + state }, [h('div', { class: 'sdai-step-head' }, [
        h('span', { class: 'sdai-step-n', text: String(i + 1) }), h('span', { class: 'sdai-step-title', text: st.title }), h('span', { class: 'sdai-badge is-' + state, text: names[state] || state })])]);
      if (st.lines && st.lines.length) card.appendChild(h('div', { class: 'sdai-step-lines' }, st.lines.map(function (l) { return h('div', { text: l }); })));
      if (st.preview) card.appendChild(h('details', {}, [h('summary', { text: 'Show the content' }), h('pre', { text: st.preview })]));
      if (st.result) card.appendChild(h('p', { class: 'sdai-step-result', text: st.result }));
      if (state === 'applied' && st.undo) card.appendChild(h('p', { class: 'sdai-step-result' }, [h('a', { href: B.links.changes, text: 'Undo in Changes to your hosting' }), ' (48 hours)']));
      if ((state === 'failed' || state === 'refused') && B.may_approve) {
        var undone = h('div', { class: 'sdai-step-do' });
        var skipBtn = h('button', { type: 'button', class: 'sdai-btn', text: 'Decline' });
        var skipMsg = h('span', { class: 'sdai-step-msg', role: 'alert' });
        skipBtn.addEventListener('click', function () {
          skipBtn.disabled = true; skipMsg.textContent = '';
          api('step', { uuid: S.chat.uuid, message_id: m.id, key: st.key, op: 'decline', pin: '', after: S.lastId }).then(function (r) {
            if (r.messages) merge(r);
            if (r.ok) { draw(); toast('Declined.'); return; }
            skipBtn.disabled = false; skipMsg.textContent = r.message || 'Did not work.'; draw();
          });
        });
        undone.appendChild(skipBtn); undone.appendChild(skipMsg);
        card.appendChild(undone);
      }
      if (state === 'new') {
        var earlier = steps.slice(0, i).some(function (p) { return p.state !== 'applied' && p.state !== 'declined' && p.state !== 'undone'; });
        var earlierBad = steps.slice(0, i).some(function (p) { return p.state === 'failed' || p.state === 'refused'; });
        var doRow = h('div', { class: 'sdai-step-do' });
        if (!B.may_approve) {
          doRow.appendChild(h('span', { class: 'sdai-step-msg', text: 'Only the account owner, or a user the owner allowed, can approve changes.' }));
        } else if (earlier) {
          doRow.appendChild(h('span', { class: 'sdai-step-result', text: earlierBad ? 'A step above did not work. Decline it first if this step is safe without it.' : 'Approve or decline the step above first.' }));
        } else {
          var pin = h('input', { type: 'password', inputmode: 'numeric', autocomplete: 'off', maxlength: '6', placeholder: 'PIN', 'data-key': m.id + ':' + st.key, 'aria-label': 'Your 6-digit PIN' });
          var msg = h('span', { class: 'sdai-step-msg', role: 'alert' });
          var ok = h('button', { type: 'button', class: 'sdai-btn is-primary', text: 'Approve' });
          var no = h('button', { type: 'button', class: 'sdai-btn', text: 'Decline' });
          var go = function (op) {
            if (op === 'approve' && !/^\d{6}$/.test(pin.value)) { msg.textContent = 'Enter your 6-digit PIN.'; pin.focus(); return; }
            ok.disabled = no.disabled = true; msg.textContent = '';
            if (op === 'approve') ok.textContent = 'Working…';
            S.stepping = true;
            api('step', { uuid: S.chat.uuid, message_id: m.id, key: st.key, op: op, pin: pin.value, after: S.lastId }).then(function (r) {
              S.stepping = false;
              if (r.messages) merge(r);
              if (r.ok) { draw(); toast(op === 'approve' ? r.message : 'Declined.'); return; }
              draw(); toast(r.message || 'Did not work.');
            });
          };
          ok.addEventListener('click', function () { go('approve'); });
          no.addEventListener('click', function () { go('decline'); });
          pin.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); go('approve'); } });
          doRow.appendChild(pin); doRow.appendChild(ok); doRow.appendChild(no);
          doRow.appendChild(h('a', { href: B.links.pin, text: 'Your PIN', style: 'font-size:13px' }));
          doRow.appendChild(msg);
        }
        card.appendChild(doRow);
      }
      box.appendChild(card);
    });
    return box;
  }
  function tickSecs() {
    clearInterval(S.tick);
    S.tick = setInterval(function () {
      if (!el.secs || !(S.busy || S.sending)) { clearInterval(S.tick); return; }
      el.secs.textContent = Math.max(0, Math.round((Date.now() - S.busySince) / 1000)) + 's';
    }, 1000);
  }
  function scrollDown(force) {
    var near = el.scroll.scrollHeight - el.scroll.scrollTop - el.scroll.clientHeight < 160;
    if (force || near) el.scroll.scrollTop = el.scroll.scrollHeight;
  }
  function merge(r) {
    if (r.chat) {
      S.chat = r.chat;
      var known = S.chats.some(function (c) { return c.uuid === r.chat.uuid; });
      if (!known && !S.archived) S.chats.unshift(r.chat);
      S.chats = S.chats.map(function (c) { return c.uuid === r.chat.uuid ? r.chat : c; });
    }
    (r.messages || []).forEach(function (m) {
      var at = -1;
      for (var i = 0; i < S.msgs.length; i++) { if (S.msgs[i].id === m.id) { at = i; break; } }
      if (at >= 0) S.msgs[at] = m; else S.msgs.push(m);
      S.lastId = Math.max(S.lastId, m.id);
    });
    S.msgs = S.msgs.filter(function (m) { return m.id > 0; }).sort(function (a, b) { return a.id - b.id; });
    if (r.projects) S.projects = r.projects;
    if ('stopped' in r) S.stopped = r.stopped;
    if (typeof r.busy === 'boolean') { if (r.busy && !S.busy) S.busySince = Date.now(); S.busy = r.busy; S.busyWhat = r.busy_what || ''; S.draft = r.busy ? (r.draft || '') : ''; }
  }

  // ── Open, new, send ───────────────────────────────────────────────────────
  function openChat(uuid) {
    stopPoll();
    root.classList.remove('is-side-open');
    return api('open', { uuid: uuid }).then(function (r) {
      if (!r.ok) { toast(r.message); if (S.chat && S.chat.uuid === uuid) newChat(); return; }
      S.chat = null; S.msgs = []; S.lastId = 0; S.busy = false;
      merge(r);
      S.project = r.chat.project || null;
      if (el.accountSel) el.accountSel.value = String(r.chat.service_id || ((B.services || []).length === 1 ? B.services[0].id : 0));
      drawHosting();
      history.replaceState(null, '', '#c=' + uuid);
      drawList(); draw(); scrollDown(true);
      if (S.busy) { S.busySince = Date.now(); startPoll(); }
    });
  }
  function newChat() {
    stopPoll();
    S.chat = null; S.msgs = []; S.lastId = 0; S.busy = false; S.busyWhat = ''; S.project = null; S.stopped = null;
    history.replaceState(null, '', location.pathname + location.search);
    root.classList.remove('is-side-open');
    drawList(); draw();
    el.text.focus();
  }
  function send() {
    if (el.form.hidden) return;
    var text = el.text.value.trim();
    var pics = S.pics.filter(function (p) { return p.url; }).map(function (p) { return p.url; });
    if ((!text && !pics.length) || S.pics.some(function (p) { return !p.url; }) || S.sending || S.busy) return;
    if (B.limits.day && S.used.day >= B.limits.day) { toast('You have used today\'s messages. The assistant is available again tomorrow.'); return; }
    S.sending = true; S.busySince = Date.now(); S.busyWhat = 'Thinking';
    var temp = { id: -Date.now(), role: 'user', text: text, data: pics.length ? { local_images: pics } : {} };
    S.msgs.push(temp);
    el.text.value = ''; grow();
    S.pics = []; drawPics();
    draw(); scrollDown(true);
    var wasNew = !S.chat;
    var started = S.chat ? S.chat.uuid : null;
    // While the answer runs, polls show each step the assistant takes.
    var pollWait = setTimeout(function () { if (S.chat) startPoll(); }, 1200);
    api('send', { uuid: started || '', text: text, service_id: el.accountSel ? el.accountSel.value : 0, project: started ? '' : (S.project || ''), after: S.lastId, images: pics.length ? JSON.stringify(pics) : undefined }).then(function (r) {
      clearTimeout(pollWait);
      S.sending = false;
      if (!r.ok && r.network && S.chat) { S.busy = true; startPoll(); return; } // the answer may still come: keep asking
      if (!r.ok) {
        S.msgs = S.msgs.filter(function (m) { return m !== temp; });
        if (!r.limit) { el.text.value = text; S.pics = pics.map(function (u) { return { url: u }; }); drawPics(); }
        grow(); draw(); toast(r.message); return;
      }
      S.msgs = S.msgs.filter(function (m) { return m !== temp; });
      merge(r);
      if (r.usage) { S.used.day = r.usage.day; S.used.month = r.usage.month; drawMeter(); }
      if (wasNew) { history.replaceState(null, '', '#c=' + r.chat.uuid); refreshList(); }
      stopPoll();
      drawList(); draw(); scrollDown(false);
      if (S.busy) startPoll();
    });
    // A new chat gets its id only from the answer; the first poll waits for one.
    if (wasNew) waitForChat(text);
  }
  // A brand-new chat: find it in the list after a moment, so polls can show the steps before the answer arrives.
  function waitForChat(text) {
    setTimeout(function () {
      if (!S.sending || S.chat) return;
      api('list', {}).then(function (r) {
        if (!r.ok || S.chat || !S.sending) return;
        var c = r.chats[0];
        if (c && c.busy) { S.chat = c; S.chats = r.chats; drawList(); startPoll(); }
      });
    }, 1500);
  }
  function startPoll() {
    stopPoll();
    var asking = false;
    var mine = S.poll = setInterval(function () {
      if (!S.chat || asking) return;
      var uuid = S.chat.uuid;
      asking = true;
      api('poll', { uuid: uuid, after: S.lastId }).then(function (r) {
        asking = false;
        if (S.poll !== mine || !S.chat || S.chat.uuid !== uuid) return; // a late answer would bring back an old state
        if (r.gone) { left(r); return; }
        if (!r.ok) return;
        var had = S.lastId, what = S.busyWhat;
        merge(r);
        if (!S.sending && !r.busy) { stopPoll(); watch(true); }
        if (S.lastId !== had || !r.busy || S.busyWhat !== what || r.draft) redraw();
      });
    }, 800);
  }
  function stopPoll() { clearInterval(S.poll); S.poll = null; }

  // ── In sync ───────────────────────────────────────────────────────────────
  // 6.10.62: each open tab and browser keeps asking for news: messages, answers being written, steps, chats, projects.
  // The server answers with one short line while nothing changed. A hidden tab waits and catches up when it is shown.
  var FAST = 2000, SLOW = 15000, QUIET = 600000;
  function watch(now) {
    clearTimeout(S.watch);
    if (document.hidden) return;
    S.watch = setTimeout(sync, now ? 0 : Date.now() - S.seen < QUIET ? FAST : SLOW);
  }
  function sync() {
    if (S.syncing) { S.again = true; return; }
    if (S.poll || S.sending || S.stepping) { watch(); return; }
    var uuid = S.chat ? S.chat.uuid : '', calls = S.calls, archived = S.archived;
    S.syncing = true;
    api('sync', { uuid: uuid, archived: archived ? 1 : 0, rev: S.rev }).then(function (r) {
      S.syncing = false;
      watch(S.again); S.again = false;
      // This tab did something meanwhile: the answer may be older than what it shows.
      if ((S.chat ? S.chat.uuid : '') !== uuid || S.calls !== calls || S.archived !== archived || S.poll || S.sending || S.stepping) return;
      if (r.gone) { left(r); return; }
      if (r.network) { if (++S.lost === 3) toast('No connection. This chat updates again when it is back.'); return; }
      S.lost = 0;
      if (!r.ok) { if (S.said !== r.message) toast(S.said = r.message); return; }
      S.said = ''; S.rev = r.rev;
      if (!r.chats) return;
      S.seen = Date.now();
      var list = JSON.stringify([S.chats, S.projects]), page = shown(), account = S.chat ? S.chat.service_id : 0;
      if (uuid) { merge(r); S.project = r.chat.project || null; }
      S.chats = r.chats; S.projects = r.projects;
      if (r.usage) { S.used.day = r.usage.day; S.used.month = r.usage.month; drawMeter(); }
      if (typeof r.accepted === 'boolean') B.accepted = r.accepted;
      if (uuid && el.accountSel && r.chat.service_id !== account) { el.accountSel.value = String(r.chat.service_id || 0); drawHosting(); }
      if (JSON.stringify([S.chats, S.projects]) !== list) drawList();
      if (shown() !== page) redraw();
      if (S.busy) startPoll();
    });
  }
  function shown() {
    return JSON.stringify([S.msgs, S.stopped, S.busy, S.chat && [S.chat.title, S.chat.project], B.accepted, S.project && [projectOf(S.project), S.chat ? 0 : S.chats]]);
  }
  /** Draws the chat again without losing a PIN being typed or the place the reader is at. */
  function redraw() {
    var pins = function () { return [].slice.call(el.thread.querySelectorAll('input[data-key]')); };
    var near = el.scroll.scrollHeight - el.scroll.scrollTop - el.scroll.clientHeight < 160;
    var typed = {};
    pins().forEach(function (p) { typed[p.getAttribute('data-key')] = { value: p.value, on: p === document.activeElement }; });
    draw();
    pins().forEach(function (p) { var t = typed[p.getAttribute('data-key')]; if (t) { p.value = t.value; if (t.on) p.focus({ preventScroll: true }); } });
    if (near) scrollDown(true);
  }
  function left(r) { S.sending = false; newChat(); toast(r.message); watch(true); }
  function awake() { S.seen = Date.now(); watch(true); }
  function askPerson() {
    if (!S.chat) return;
    dialog('Ask a person?', 'We open a support ticket with this chat in it, so our team can take over. You get their reply by email and under Support tickets.', null, 'Open a ticket', false, function () {
      api('ticket', { uuid: S.chat.uuid, after: S.lastId }).then(function (r) { if (r.messages) merge(r); draw(); scrollDown(true); toast(r.message); });
    });
  }

  // 6.9.95: the whole content area. The client area theme caps its content (Bootstrap .container and the like); the
  // caps around this page are lifted, and the app is as tall as the window below its top.
  function fit() {
    for (var p = root.parentElement; p && p !== document.body; p = p.parentElement) {
      var cls = typeof p.className === 'string' ? p.className : '';
      var max = parseFloat(getComputedStyle(p).maxWidth);
      if (/(^|\s)(container|container-fluid|main-content|primary-content|content-wrapper|sahdev-account-page)(\s|$)/.test(cls) || (!isNaN(max) && max < window.innerWidth - 40 && /container|content|main/.test(cls))) {
        p.classList.add('sdai-unbound');
      }
    }
    hideHeader();
    // 6.9.96: the app is as tall as the window below the theme's top bar; on a phone it may scroll a little.
    var top = root.getBoundingClientRect().top + window.scrollY;
    var h = Math.max(520, Math.min(1600, window.innerHeight - Math.min(top, window.innerHeight * 0.3) - 12));
    root.style.setProperty('--sdai-h', h + 'px');
  }
  // 6.9.96: the theme's page title and breadcrumb ("Sahdev", "Portal Home / Sahdev") above the app are hidden: the app
  // names itself. Only a header before the app that holds the page title or a breadcrumb, never the app's own parents.
  function hideHeader() {
    var title = (document.title || '').split(' - ')[0].trim();
    var marks = [];
    document.querySelectorAll('h1, .breadcrumb, nav[aria-label="breadcrumb"], ol.breadcrumb').forEach(function (n) {
      if (n.contains(root) || root.contains(n)) return;
      if (!(n.compareDocumentPosition(root) & Node.DOCUMENT_POSITION_FOLLOWING)) return; // only above the app
      if (n.tagName === 'H1' && n.textContent.trim() !== B.name && n.textContent.trim() !== title) return;
      marks.push(n);
    });
    marks.forEach(function (n) {
      var box = n.closest('.header-lined, .main-header, .page-header, .page-title, .content-header, .section-header, .main-header-title');
      if (box && (box.contains(root) || box === document.body)) box = null;
      (box || n).classList.add('sdai-hidden-head');
    });
  }
  window.addEventListener('resize', function () { clearTimeout(fit.t); fit.t = setTimeout(fit, 120); });
  window.addEventListener('load', fit);
  if (document.fonts && document.fonts.ready) document.fonts.ready.then(fit);
  setTimeout(fit, 600);

  // ── In sync: when to ask at once ──────────────────────────────────────────
  if (others) others.onmessage = function () { S.seen = Date.now(); watch(true); };
  document.addEventListener('visibilitychange', function () { if (document.hidden) clearTimeout(S.watch); else awake(); });
  window.addEventListener('focus', awake);
  window.addEventListener('online', awake);
  window.addEventListener('pageshow', function (e) { if (e.persisted) awake(); });
  ['pointerdown', 'keydown'].forEach(function (t) { document.addEventListener(t, function () { S.seen = Date.now(); }, true); });

  // ── Start ─────────────────────────────────────────────────────────────────
  layout();
  fit();
  drawList(); drawMeter(); drawHosting(); draw();
  var m = /#c=([a-f0-9-]{36})/.exec(location.hash), mp = /#p=([a-f0-9-]{36})/.exec(location.hash);
  if (m) openChat(m[1]);
  else if (mp && projectOf(mp[1])) openProject(mp[1]);
  else el.text.focus({ preventScroll: true });
  watch();
})();
