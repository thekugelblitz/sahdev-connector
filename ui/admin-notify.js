/*
 * Sahdev admin notifications: one module for every alert on the WHMCS admin pages (live chat summons, new visitors,
 * chat messages, incident alerts). Exposes window.SahdevNotify. Styles: ui/admin-notify.css.
 *
 * Reliable across tabs and page loads:
 * - seen(key) records when this browser first saw an alert, atomically under the Web Locks API (localStorage
 *   fallback), so exactly one tab gets fresh=true and a page opened later knows how old the alert is.
 * - sound(key) plays once per key across all tabs, and only in a tab where the browser lets audio play (the admin
 *   clicked or typed there); a tab that cannot play asks the others through a storage event.
 * - ring(key) repeats a sound on beats counted from the first sighting, so every tab agrees on the beat and one tab
 *   sounds each beat; beats are skipped while the admin is looking at any admin tab.
 * - desktop(key) shows one browser notification per key; permission is asked only from a click (enableDesktop).
 * - Closing a toast closes it in every tab and keeps it closed on the next page.
 */
(function () {
    'use strict';
    if (window.SahdevNotify) return;

    var TAB = Math.random().toString(36).slice(2) + Date.now().toString(36);
    // One localStorage key per alert ("at|expiresAt"): tabs never overwrite each other's entries.
    var SEEN = 'sdv_nt_s:', CLOSED = 'sdv_nt_c:', PLAY = 'sdv_nt_play', FOCUS = 'sdv_nt_focus', MUTE = 'sdv_admin_sound_muted';
    var DAY = 86400000, BEAT = 5500;
    var TONES = {
        chime: [[587.33, 0], [880, 0.12]],
        bell: [[523.25, 0], [659.25, 0.08], [783.99, 0.16]],
        ping: [[987.77, 0]],
        alert: [[880, 0], [659.25, 0.18], [880, 0.36]],
        warning: [[587.33, 0], [587.33, 0.18]],
        recovered: [[659.25, 0], [880, 0.18]],
        // 6.9.30: more choices for Incident Center › Alert sounds (IncidentSounds::TONES names them).
        beacon: [[659.25, 0], [987.77, 0.22]],
        pulse: [[1046.5, 0], [1046.5, 0.1], [1046.5, 0.2], [1046.5, 0.3]],
        siren: [[880, 0], [659.25, 0.2], [880, 0.4], [659.25, 0.6]],
        knock: [[392, 0], [392, 0.14]]
    };

    function get(k) { try { return localStorage.getItem(k); } catch (e) { return null; } }
    function put(k, v) { try { if (v === null) localStorage.removeItem(k); else localStorage.setItem(k, v); } catch (e) { /* private mode */ } }
    function esc(v) {
        return String(v == null ? '' : v).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#039;');
    }
    /** The time stored for key under prefix, or 0 when there is none or it expired. */
    function entry(prefix, key) {
        var v = String(get(prefix + key) || '').split('|');
        return Number(v[1]) > Date.now() ? Number(v[0]) : 0;
    }
    function record(prefix, key, ttl) {
        var now = Date.now();
        put(prefix + key, now + '|' + (now + ttl));
        return now;
    }
    (function prune() {
        try {
            for (var i = localStorage.length - 1; i >= 0; i--) {
                var k = localStorage.key(i) || '';
                if ((k.indexOf(SEEN) === 0 || k.indexOf(CLOSED) === 0) && !entry('', k)) localStorage.removeItem(k);
            }
        } catch (e) { /* private mode */ }
    })();

    /* ── First sighting and once ───────────────────────────────────────────── */
    /**
     * Resolves {at, fresh}: when this browser first saw key, and whether this call was that first sighting.
     * The first tab takes a Web Lock named after the key and holds it a few seconds, because another tab's copy of
     * localStorage can lag behind the write; a tab that finds the lock taken knows another tab saw it first.
     */
    function seen(key, ttl) {
        var at = entry(SEEN, key);
        if (at) return Promise.resolve({ at: at, fresh: false });
        if (!(navigator.locks && navigator.locks.request)) {
            // shortcut: without Web Locks (old browsers, plain http) two tabs in the same moment can both win; a rare double sound.
            return Promise.resolve({ at: record(SEEN, key, ttl || DAY), fresh: true });
        }
        return new Promise(function (resolve) {
            navigator.locks.request('sdv-nt:' + key, { ifAvailable: true }, function (lock) {
                var first = entry(SEEN, key);
                if (!lock || first) { resolve({ at: first || Date.now(), fresh: false }); return null; }
                resolve({ at: record(SEEN, key, ttl || DAY), fresh: true });
                return new Promise(function (done) { setTimeout(done, 3000); });
            }).catch(function () { resolve({ at: record(SEEN, key, ttl || DAY), fresh: true }); });
        });
    }
    /** Resolves true in exactly one tab per key until ttl ms pass. */
    function once(key, ttl) { return seen('1:' + key, ttl || DAY).then(function (r) { return r.fresh; }); }

    /* ── Focus: is the admin looking at any admin tab? ─────────────────────── */
    function here() { return !document.hidden && document.hasFocus(); }
    function beat() { if (here()) put(FOCUS, TAB + '|' + Date.now()); }
    function watched() {
        if (here()) return true;
        var v = String(get(FOCUS) || '').split('|');
        return v[0] !== TAB && Date.now() - Number(v[1] || 0) < 5000;
    }
    setInterval(beat, 2000);
    window.addEventListener('focus', beat);
    document.addEventListener('visibilitychange', beat);
    window.addEventListener('blur', function () { if (String(get(FOCUS) || '').indexOf(TAB + '|') === 0) put(FOCUS, null); });
    beat();

    /* ── Sound ─────────────────────────────────────────────────────────────── */
    var ctx = null, played = [];
    function unlock() {
        try {
            var C = window.AudioContext || window.webkitAudioContext;
            if (!C) return;
            ctx = ctx || new C();
            if (ctx.state === 'suspended') ctx.resume().catch(function () {});
        } catch (e) { /* no audio device */ }
    }
    // Browsers let a page play audio only after the admin clicked or typed in it.
    ['pointerdown', 'keydown', 'touchend', 'click'].forEach(function (t) { window.addEventListener(t, unlock, true); });
    function canPlay() { return !!ctx && ctx.state === 'running'; }
    function muted() { return get(MUTE) === '1'; }
    /** Plays type times times in a row (1 to 5), each after the last one ends. */
    function tone(type, key, times) {
        if (!canPlay()) return false;
        var notes = TONES[type] || TONES.chime, reps = Math.max(1, Math.min(5, Number(times) || 1));
        var span = notes[notes.length - 1][1] + 0.5 + 0.3, seq = [];
        for (var r = 0; r < reps; r++) notes.forEach(function (x) { seq.push([x[0], x[1] + r * span]); });
        try {
            seq.forEach(function (n) {
                var o = ctx.createOscillator(), g = ctx.createGain(), at = ctx.currentTime + n[1];
                o.type = 'sine';
                o.frequency.setValueAtTime(n[0], at);
                g.gain.setValueAtTime(0.0001, at);
                g.gain.exponentialRampToValueAtTime(0.22, at + 0.015);
                g.gain.exponentialRampToValueAtTime(0.001, at + 0.45);
                o.connect(g);
                g.connect(ctx.destination);
                o.start(at);
                o.stop(at + 0.5);
            });
        } catch (e) { return false; }
        played.push({ key: key || '', type: type, at: Date.now(), times: reps });
        if (played.length > 30) played.shift();
        return true;
    }
    function claimAndPlay(key, type, times) { once('snd:' + key, DAY).then(function (won) { if (won && !muted()) tone(type, key, times); }); }
    /** Plays type (times times in a row) for key once across all tabs: here if this tab may play audio, else in a tab that may. */
    function sound(key, type, times) {
        if (muted()) return;
        if (canPlay()) claimAndPlay(key, type, times);
        else put(PLAY, JSON.stringify({ key: key, type: type, times: times || 1, ts: Date.now(), from: TAB }));
    }
    window.addEventListener('storage', function (e) {
        if (e.key !== PLAY || !e.newValue || !canPlay() || muted()) return;
        try {
            var r = JSON.parse(e.newValue);
            if (r && Date.now() - r.ts < 4000) claimAndPlay(r.key, r.type, r.times);
        } catch (err) { /* not ours */ }
    });

    /* ── Clock: one tick a second, also in background tabs ──────────────────── */
    var tickers = [], clockStarted = false;
    function fire() { tickers.forEach(function (fn) { try { fn(); } catch (e) { /* one listener never stops the others */ } }); }
    function fallbackClock() { if (!clockStarted) { clockStarted = true; setInterval(fire, 1000); } }
    /** Calls fn about once a second. A worker keeps time in background tabs, where browsers slow page timers to once a minute. */
    function tick(fn) {
        tickers.push(fn);
        if (tickers.length > 1) return;
        try {
            var w = new Worker(URL.createObjectURL(new Blob(['setInterval(function(){postMessage(0)},1000)'], { type: 'text/javascript' })));
            w.onmessage = function () { clockStarted = true; fire(); };
            w.onerror = function () { w.terminate(); fallbackClock(); }; // a Content-Security-Policy without blob: workers
            setTimeout(function () { if (!clockStarted) { w.terminate(); fallbackClock(); } }, 3000);
        } catch (e) { fallbackClock(); }
    }

    /* ── Ring: a repeating alert counted from the first sighting ───────────── */
    var rings = {};
    function ringStopped(key) { return isClosed('ring:' + key); }
    /**
     * Sounds type every 5.5 s from startedAt for seconds, one tab per beat, skipping beats while the admin looks at an admin tab.
     * opts.untilWatched (6.9.30, "Until I look"): the first beat sounds even while the admin looks, and the ring stops in every
     * tab once the admin looks at an admin tab after it.
     * opts.rounds (6.9.72, 1 to 3) rings the whole thing that many times, opts.gap seconds apart (default 120), until
     * stopRing; opts.times plays the tone that many times in a row on each beat.
     */
    function ring(key, type, seconds, startedAt, opts) {
        if (rings[key] || ringStopped(key)) return;
        opts = opts || {};
        var len = Math.max(3, seconds) * 1000, rounds = Math.max(1, Math.min(3, Number(opts.rounds) || 1)),
            period = len + Math.max(30, Number(opts.gap) || 120) * 1000;
        rings[key] = { k: -1, type: type, start: startedAt, len: len, period: period, end: startedAt + (rounds - 1) * period + len,
            untilWatched: !!opts.untilWatched, times: opts.times || 1 };
        beatRings();
    }
    function beatRings() {
        var now = Date.now();
        Object.keys(rings).forEach(function (key) {
            var r = rings[key], t, round, k;
            if (r.done) return;
            if (now > r.end + 1500 || ringStopped(key)) { r.done = true; return; }
            if (r.untilWatched && r.k >= 0 && watched()) { stopRing(key); return; }
            t = now - r.start;
            round = Math.floor(t / r.period);
            if (t - round * r.period > r.len) return; // between rounds
            // Round 0 keeps the beat numbers rings had before rounds, so tabs on older code agree on the keys.
            k = round * 1000 + Math.floor((t - round * r.period) / BEAT);
            if (k <= r.k) return;
            r.k = k;
            if (!watched() || (r.untilWatched && k === 0)) sound('ring:' + key + ':' + k, r.type, r.times);
        });
    }
    tick(beatRings);
    function stopRing(key) {
        rings[key] = { done: true };
        markClosed('ring:' + key);
    }
    /** ring opts from an admin's "Ring again if nobody answers" ({rounds, gap in minutes}, IncidentSounds::repeatDefaults). */
    function repeatOpts(rep) {
        rep = rep || {};
        return { rounds: Number(rep.rounds) || 1, gap: (Number(rep.gap) || 2) * 60 };
    }

    /* ── Desktop notifications ─────────────────────────────────────────────── */
    var notes = {};
    function desktopState() {
        if (!('Notification' in window)) return 'unsupported';
        return { granted: 'on', denied: 'blocked' }[Notification.permission] || 'off';
    }
    /** Asks for permission; call it from a click. Resolves the new state. */
    function enableDesktop() {
        return new Promise(function (resolve) {
            if (desktopState() !== 'off') { resolve(desktopState()); return; }
            try {
                var p = Notification.requestPermission(function () { resolve(desktopState()); });
                if (p && p.then) p.then(function () { resolve(desktopState()); }, function () { resolve(desktopState()); });
            } catch (e) { resolve(desktopState()); }
        });
    }
    /** One browser notification per key across tabs. opts: body, url, tag, icon, sticky. */
    function desktop(key, title, opts) {
        opts = opts || {};
        if (desktopState() !== 'on') return Promise.resolve(false);
        return once('dn:' + key, DAY).then(function (won) {
            if (!won) return false;
            try {
                var n = new Notification(title, { body: opts.body || '', tag: opts.tag || key, icon: opts.icon || undefined, requireInteraction: !!opts.sticky });
                n.onclick = function () { window.focus(); if (opts.url) window.location.href = opts.url; n.close(); };
                notes[key] = n;
                return true;
            } catch (e) { return false; } // Android Chrome needs a service worker for notifications
        });
    }
    function closeDesktop(key) { if (notes[key]) { try { notes[key].close(); } catch (e) {} delete notes[key]; } }

    /* ── Title badge ───────────────────────────────────────────────────────── */
    var baseTitle = null, badgeTimer = null, badgeState = { n: 0, text: '' }, flip = false;
    /** Puts (n) before the page title; while the tab is hidden it alternates with text. n = 0 restores the title. */
    function badge(n, text) {
        if (!n) {
            clearInterval(badgeTimer);
            badgeTimer = null;
            if (baseTitle !== null) document.title = baseTitle;
            baseTitle = null;
            return;
        }
        if (baseTitle === null) baseTitle = document.title;
        badgeState = { n: n, text: text || '' };
        document.title = '(' + n + ') ' + baseTitle;
        if (!badgeTimer) {
            badgeTimer = setInterval(function () {
                flip = document.hidden && badgeState.text && !flip;
                document.title = flip ? badgeState.text : '(' + badgeState.n + ') ' + baseTitle;
            }, 1200);
        }
    }

    /* ── Toasts ────────────────────────────────────────────────────────────── */
    var toasts = {}, stackEl = null, MAX = 4;
    function stack() {
        if (stackEl && stackEl.isConnected) return stackEl;
        stackEl = document.getElementById('sdvNotify');
        if (!stackEl) {
            stackEl = document.createElement('div');
            stackEl.id = 'sdvNotify';
            var themed = document.querySelector('[data-sahdev-theme]');
            stackEl.setAttribute('data-sahdev-theme', themed ? themed.getAttribute('data-sahdev-theme') : 'black');
            (document.body || document.documentElement).appendChild(stackEl);
        }
        stackEl.className = 'sahdev-ui sdv-nt';
        stackEl.setAttribute('role', 'region');
        stackEl.setAttribute('aria-label', 'Sahdev notifications');
        stackEl.setAttribute('aria-live', 'polite');
        stackEl.addEventListener('keydown', function (e) {
            var t = e.key === 'Escape' && e.target.closest ? e.target.closest('.sdv-nt-toast') : null;
            if (t) close(t.getAttribute('data-key'), true);
        });
        return stackEl;
    }
    function isClosed(key) { return !!entry(CLOSED, key); }
    function markClosed(key) { record(CLOSED, key, DAY); }
    // A toast closed in another tab closes here too.
    window.addEventListener('storage', function (e) {
        if (e.key && e.newValue && e.key.indexOf(CLOSED) === 0) remove(e.key.slice(CLOSED.length));
    });
    function remove(key) {
        var t = toasts[key];
        if (!t) return;
        delete toasts[key];
        clearTimeout(t.timer);
        t.el.classList.add('is-leaving');
        setTimeout(function () { if (t.el.parentNode) t.el.parentNode.removeChild(t.el); }, 170);
    }
    /** Removes the toast; everywhere = also in the other tabs and on later pages (the admin closed it). */
    function close(key, everywhere) {
        var t = toasts[key];
        remove(key);
        if (everywhere) {
            markClosed(key);
            if (t && t.o.onClose) t.o.onClose();
        }
    }
    function arm(t) {
        clearTimeout(t.timer);
        if (t.left > 0) {
            t.since = Date.now();
            t.timer = setTimeout(function () { if (toasts[t.key] === t) remove(t.key); }, t.left);
        }
    }
    function pause(t) {
        if (!(t.left > 0) || !t.since) return;
        clearTimeout(t.timer);
        t.left = Math.max(1500, t.left - (Date.now() - t.since));
        t.since = 0;
    }
    /**
     * Shows or updates the toast for o.key. o: key, tone (danger|warning|success|brand), label (pill text),
     * meta (domain or time, set in mono), title, body, link (whole card opens it), live (pulsing dot),
     * actions [{label, primary, quiet, href, onClick(event, button)}], timeout (ms; 0 stays), onClose.
     * Returns the element, or null when the admin already closed this key.
     */
    function toast(o) {
        var key = o.key || ('t' + Date.now() + Math.random().toString(36).slice(2));
        if (isClosed(key)) return null;
        var box = stack(), t = toasts[key];
        if (!t) {
            t = toasts[key] = { key: key, el: document.createElement('div'), html: '' };
            t.el.className = 'sdv-nt-toast';
            t.el.setAttribute('data-key', key);
            t.el.addEventListener('mouseenter', function () { pause(t); });
            t.el.addEventListener('mouseleave', function () { if (!t.el.contains(document.activeElement)) arm(t); });
            t.el.addEventListener('focusin', function () { pause(t); });
            t.el.addEventListener('focusout', function (e) { if (!t.el.contains(e.relatedTarget)) arm(t); });
            t.el.addEventListener('click', function (e) {
                var o2 = t.o, x = e.target.closest('.sdv-nt-x'), b = e.target.closest('[data-i]');
                if (x) { close(key, true); return; }
                if (b) {
                    var a = (o2.actions || [])[+b.getAttribute('data-i')];
                    if (a && a.onClick) { e.preventDefault(); a.onClick(e, b); }
                    return;
                }
                if (o2.link && !e.target.closest('a,button')) window.location.href = o2.link;
            });
        }
        t.o = o;
        var tone = o.tone || 'brand';
        var html = '<div class="sdv-nt-head"><span class="sdv-nt-pill">' + esc(o.label || 'Notice') + '</span>'
            + (o.meta ? '<span class="sdv-nt-meta">' + esc(o.meta) + '</span>' : '') + '</div>'
            + '<button type="button" class="sdv-nt-x" aria-label="Close">&times;</button>'
            + (o.title ? '<p class="sdv-nt-title">' + esc(o.title) + '</p>' : '')
            + (o.body ? '<p class="sdv-nt-body">' + esc(o.body) + '</p>' : '')
            + ((o.actions || []).length ? '<div class="sdv-nt-actions">' + o.actions.map(function (a, i) {
                var attrs = ' class="sdv-nt-btn" data-i="' + i + '"' + (a.primary ? ' data-primary' : '') + (a.quiet ? ' data-quiet' : '');
                return a.href ? '<a href="' + esc(a.href) + '"' + attrs + '>' + esc(a.label) + '</a>' : '<button type="button"' + attrs + '>' + esc(a.label) + '</button>';
            }).join('') + '</div>' : '');
        if (t.html !== html) { t.html = html; t.el.innerHTML = html; }
        t.el.setAttribute('data-tone', tone);
        t.el.setAttribute('role', tone === 'danger' ? 'alert' : 'status');
        if (o.live) t.el.setAttribute('data-live', ''); else t.el.removeAttribute('data-live');
        if (o.link) t.el.setAttribute('data-link', ''); else t.el.removeAttribute('data-link');
        if (!t.el.parentNode) box.appendChild(t.el);
        t.left = o.timeout > 0 ? o.timeout : 0;
        if (!t.el.matches(':hover') && !t.el.contains(document.activeElement)) arm(t);
        else clearTimeout(t.timer);
        // Keep the stack short: the oldest toast that is not an urgent one goes first.
        var keys = Object.keys(toasts);
        while (keys.length > MAX) {
            var drop = keys.filter(function (k) { return toasts[k].o.tone !== 'danger'; })[0] || keys[0];
            if (drop === key) break;
            remove(drop);
            keys = Object.keys(toasts);
        }
        return t.el;
    }

    window.SahdevNotify = {
        toast: toast, close: close, has: function (key) { return !!toasts[key]; },
        keys: function (prefix) { return Object.keys(toasts).filter(function (k) { return k.indexOf(prefix || '') === 0; }); },
        isClosed: isClosed, seen: seen, once: once,
        sound: sound, test: function (type, times) { unlock(); return tone(type || 'ping', 'test', times); }, canPlay: canPlay, muted: muted,
        // 6.10.10: one sound switch for every admin page and the live console (kept in this browser)
        setMuted: function (on) { put(MUTE, on ? '1' : null); },
        tones: function () { return Object.keys(TONES); },
        ring: ring, stopRing: stopRing, repeatOpts: repeatOpts, tick: tick,
        desktop: desktop, closeDesktop: closeDesktop, desktopState: desktopState, enableDesktop: enableDesktop,
        watched: watched, badge: badge, esc: esc, played: played, tab: TAB
    };
})();
