/*
 * Sahdev header widget: the pill in the WHMCS top bar and its incidents and servers popover.
 * Data: get_header_server_widget (summary, servers, incident_feed from IncidentFeed::summary). Posts
 * incident_feed_op (join, seen) with the WHMCS CSRF token. New alerts become a browser Notification, an
 * in-page toast and a short chime, once per alert id across tabs. Markup: sahdevcloud_render_header_topbar_widget
 * in hooks.php. Config: window.sahdevHeaderIncidentsConfig = {ajaxUrl, token, centerUrl, icon, serviceId, ticketId}.
 */
(function () {
    'use strict';
    var cfg = window.sahdevHeaderIncidentsConfig || {};
    var LAST_KEY = 'sdv_hi_alert_last';
    var SOUND_KEY = 'sdv_incident_sound';
    var SERVERS_KEY = 'sdv_hi_servers_open';
    var feed = null;
    var onChange = function () {};

    function esc(v) {
        return String(v == null ? '' : v).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#039;');
    }
    function plain(v) {
        // Telemetry text from older pollers carries emoji status marks.
        return String(v == null ? '' : v).replace(/[\u{1F300}-\u{1FAFF}\u{2600}-\u{27BF}]️?/gu, '').trim();
    }
    function plural(n, word) { return n + ' ' + word + (n === 1 ? '' : 's'); }
    function store(key, value) {
        try {
            if (value === undefined) return localStorage.getItem(key);
            localStorage.setItem(key, value);
        } catch (e) {}
        return null;
    }
    function post(fields) {
        var fd = new FormData();
        fd.append('action', 'incident_feed_op');
        fd.append('token', cfg.token || '');
        Object.keys(fields).forEach(function (k) { fd.append(k, fields[k]); });
        return fetch(cfg.ajaxUrl, { method: 'POST', body: fd, credentials: 'same-origin' }).then(function (r) { return r.json(); });
    }

    // ── Incidents part of the popover ─────────────────────────────────────────
    function chip(r) {
        return '<span class="sdv-hi-chip" style="color:' + esc(r.color) + ';background:' + esc(r.background) + ';">' + esc(r.label) + '</span>';
    }
    function row(r) {
        var who = r.lead_name ? 'Lead: ' + esc(r.lead_name)
            : ((r.nobody_on_it || (r.nobody_on_it === undefined && r.status === 'Active')) ? '<span class="is-nobody">Nobody on it yet</span>' : '');
        var meta = [esc(r.server_name || 'No server'), esc(r.age)];
        if (who) meta.push(who);
        if (r.invited) meta.push('<span class="is-asked">You were asked to help</span>');
        if (r.tickets) meta.push(plural(r.tickets, 'ticket'));
        var actions = '';
        if (r.can_join) {
            actions += '<button type="button" class="sdv-hi-btn is-primary" data-sdv-hi-join="' + esc(r.id) + '"><i class="fas fa-hand-paper" aria-hidden="true"></i> I\'m on it</button>';
        }
        actions += '<a class="sdv-hi-btn" href="' + esc(r.link) + '">' + (r.status === 'Possible' ? 'Review' : 'Open') + '</a>';
        return '<div class="sdv-hi-row' + (r.needs_you ? ' is-mine' : '') + '">'
            + '<div class="sdv-hi-top">' + chip(r) + '<a class="sdv-hi-title" href="' + esc(r.link) + '" title="' + esc(r.number + ' ' + r.title) + '">' + esc(r.title) + '</a></div>'
            + '<div class="sdv-hi-meta">' + meta.map(function (m) { return '<span>' + m + '</span>'; }).join('') + '</div>'
            + '<div class="sdv-hi-actions">' + actions + '</div></div>';
    }
    function alertBar() {
        if (!feed || !feed.can_manage || !('Notification' in window)) return '';
        if (Notification.permission === 'default') {
            return '<div class="sdv-hi-alertbar"><span><i class="fas fa-bell" aria-hidden="true"></i>Get a browser alert for new incidents and warnings.</span>'
                + '<button type="button" class="sdv-hi-btn is-primary" data-sdv-hi-notify="1">Turn on</button></div>';
        }
        if (Notification.permission === 'denied') {
            return '<div class="sdv-hi-alertbar is-blocked"><span><i class="fas fa-bell-slash" aria-hidden="true"></i>Browser alerts are blocked for this site. Allow them in the browser\'s site settings.</span></div>';
        }
        var soundOn = store(SOUND_KEY) !== '0';
        return '<div class="sdv-hi-alertbar"><span><i class="fas fa-bell" aria-hidden="true"></i>Browser alerts are on.</span>'
            + '<button type="button" class="sdv-hi-btn" data-sdv-hi-sound="1" aria-pressed="' + (soundOn ? 'true' : 'false') + '"><i class="fas fa-volume-' + (soundOn ? 'up' : 'mute') + '" aria-hidden="true"></i> Sound ' + (soundOn ? 'on' : 'off') + '</button></div>';
    }

    /** Needs you, incidents and warnings. */
    function sections(f) {
        feed = f;
        var c = f.counts || {};
        var h = alertBar();
        h += '<div class="sdv-hi-strip">'
            + '<div class="sdv-hi-stat' + (c.needs_you ? ' is-hot' : '') + '"><b>' + (c.needs_you || 0) + '</b><span>Need you</span></div>'
            + '<div class="sdv-hi-stat' + (c.open ? ' is-hot' : '') + '"><b>' + (c.open || 0) + '</b><span>Open</span></div>'
            + '<div class="sdv-hi-stat' + (c.warnings ? ' is-warn' : '') + '"><b>' + (c.warnings || 0) + '</b><span>Warnings</span></div></div>';
        var needs = f.needs_you || [];
        var others = (f.incidents || []).filter(function (r) { return !r.needs_you; });
        var warnings = f.warnings || [];
        if (!needs.length && !others.length && !warnings.length) {
            return h + '<div class="sdv-hi-clear"><i class="fas fa-check-circle" aria-hidden="true"></i> All clear: no open incidents and no warnings.</div>';
        }
        if (needs.length) h += '<div class="sdv-hi-h">Needs you</div>' + needs.map(row).join('');
        if (others.length) h += '<div class="sdv-hi-h">' + (needs.length ? 'Other incidents' : 'Incidents') + '</div>' + others.map(row).join('');
        if (warnings.length) {
            h += '<div class="sdv-hi-h">Warnings<a href="' + esc(cfg.centerUrl) + '&tab=warnings">See all</a></div>';
            h += warnings.slice(0, 5).map(function (w) {
                return '<div class="sdv-hi-warn"><div><b>' + esc(w.check) + '</b> on ' + esc(w.server_name) + '</div><span>' + esc(w.value) + ' · ' + esc(w.age) + '</span></div>';
            }).join('');
            if (warnings.length > 5) h += '<p class="sdv-hi-note">and ' + (warnings.length - 5) + ' more.</p>';
        }
        return h;
    }

    /** The server list under a "Servers" heading; folded when incidents or warnings are shown above it. */
    function servers(listHtml, summary, f) {
        var busy = f && ((f.incidents || []).length || (f.warnings || []).length);
        var saved = store(SERVERS_KEY);
        var open = saved === null ? !busy : saved === '1';
        var s = summary || {};
        return '<div class="sdv-hi-servers"><div class="sdv-hi-h">Servers · ' + (s.reachable_servers || 0) + '/' + (s.monitored_servers || 0) + ' online'
            + '<a data-sdv-hi-servers="1" role="button" tabindex="0" aria-expanded="' + (open ? 'true' : 'false') + '">' + (open ? 'Hide' : 'Show') + '</a></div>'
            + '<div data-sdv-hi-serverlist="1"' + (open ? '' : ' style="display:none;"') + '>' + listHtml + '</div></div>';
    }

    var ROLES = { root: 'Root', reseller: 'Reseller', vps_node: 'VPS node' };
    function serverRow(s) {
        var outages = (s.service_outages || []).map(plain).filter(Boolean);
        var warnings = (s.system_warnings || []).map(plain).filter(Boolean);
        var watched = s.is_monitored !== false;
        var state = !watched ? 'off' : (!s.is_reachable || outages.length ? 'bad' : (warnings.length ? 'warn' : 'ok'));
        var label = { off: 'Not watched', bad: 'Down', warn: 'Warning', ok: 'Online' }[state];
        var meta = [esc(s.server_host)];
        if (watched && s.server_load && s.server_load !== 'N/A') meta.push('Load ' + esc(s.server_load));
        if (!watched) meta.push('Not watched');
        var problems = '';
        if (watched && !s.is_reachable) problems += '<div class="sdv-hw-problem">' + esc(plain(s.reachability_error) || 'Server is unreachable') + '</div>';
        if (watched && outages.length) problems += '<div class="sdv-hw-problem">' + esc(outages.join(' · ')) + '</div>';
        if (watched && warnings.length && s.is_reachable) problems += '<div class="sdv-hw-problem is-warn">' + esc(warnings.join(' · ')) + '</div>';
        return '<div class="sdv-hw-srv' + (s.is_context_pinned ? ' is-pinned' : '') + (watched ? '' : ' is-off') + '">'
            + '<span class="sdv-hw-dot" data-state="' + state + '" role="img" aria-label="' + label + '" title="' + label + '"></span>'
            + '<div class="sdv-hw-srv-main">'
            + (s.is_context_pinned ? '<span class="sdv-hw-srv-pin">This client\'s server</span>' : '')
            + '<div class="sdv-hw-srv-name"><strong title="' + esc(s.server_name) + '">' + esc(s.server_name) + '</strong>'
            + (ROLES[s.server_role] ? '<span class="sdv-hw-tag">' + ROLES[s.server_role] + '</span>' : '') + '</div>'
            + '<div class="sdv-hw-srv-meta">' + meta.join(' · ') + '</div>' + problems + '</div>'
            + (s.access_url ? '<a class="sdv-hi-btn" href="' + esc(s.access_url) + '" target="_blank" rel="noopener" title="Sign in to this server\'s control panel">Log in</a>' : '')
            + '</div>';
    }

    /** Pill and popover status: what needs you first, then incidents, outages, warnings. */
    function status(f, summary, legacyIncidents) {
        var c = (f && f.counts) || {};
        var s = summary || {};
        var count = (s.reachable_servers || 0) + '/' + (s.monitored_servers || 0);
        var servers = { label: 'Servers <span class="sdv-hw-count">' + count + '</span>' };
        if (c.needs_you) return { state: 'bad', label: '<span class="is-hot">' + c.needs_you + ' need' + (c.needs_you > 1 ? '' : 's') + ' you</span>', health: 'Needs you' };
        if (c.open) return { state: 'bad', label: '<span class="is-hot">' + plural(c.open, 'incident') + '</span>', health: plural(c.open, 'incident') };
        var outages = (s.total_outages || 0) + (legacyIncidents || 0);
        if (!f && outages) return { state: 'bad', label: '<span class="is-hot">' + plural(outages, 'Outage') + '</span>', health: plural(outages, 'outage') };
        if (s.total_outages) return { state: 'bad', label: servers.label, health: s.total_outages + ' down' };
        var warns = c.warnings || s.total_warnings || 0;
        if (warns) return { state: 'warn', label: servers.label, health: plural(warns, 'warning') };
        if (!s.monitored_servers) return { state: 'off', label: servers.label, health: 'No servers watched' };
        return { state: 'ok', label: servers.label, health: 'All clear' };
    }
    /** Kept for callers of the 6.7 API. */
    function pill(f, summary) {
        var st = status(f, summary, 0);
        return { color: { bad: '#ef4444', warn: '#f59e0b', ok: '#10b981', off: '#94a3b8' }[st.state], html: st.label };
    }

    // ── Browser alerts ────────────────────────────────────────────────────────
    var audio = null;
    function chime(kind) {
        if (store(SOUND_KEY) === '0' || store('sdv_admin_sound_muted') === '1') return;
        try {
            var Ctx = window.AudioContext || window.webkitAudioContext;
            if (!Ctx) return;
            audio = audio || new Ctx();
            if (audio.state === 'suspended') audio.resume().catch(function () {});
            var now = audio.currentTime;
            var notes = kind === 'recovered' ? [659.25, 880] : (kind === 'warning' ? [587.33, 587.33] : [880, 659.25, 880]);
            notes.forEach(function (freq, i) {
                var osc = audio.createOscillator();
                var gain = audio.createGain();
                var t = now + i * 0.18;
                osc.type = 'sine';
                osc.frequency.setValueAtTime(freq, t);
                gain.gain.setValueAtTime(0.18, t);
                gain.gain.exponentialRampToValueAtTime(0.001, t + 0.35);
                osc.connect(gain);
                gain.connect(audio.destination);
                osc.start(t);
                osc.stop(t + 0.4);
            });
        } catch (e) {}
    }
    function toast(a) {
        var box = document.getElementById('sdvHiToasts');
        if (!box) {
            box = document.createElement('div');
            box.id = 'sdvHiToasts';
            box.setAttribute('role', 'status');
            box.setAttribute('aria-live', 'polite');
            document.body.appendChild(box);
        }
        var el = document.createElement('div');
        el.className = 'sdv-hi-toast is-' + String(a.kind || '').replace(/[^a-z]/g, '');
        el.innerHTML = '<button type="button" class="sdv-hi-x" aria-label="Close">&times;</button><b>' + esc(a.title) + '</b>' + (a.body ? '<p>' + esc(a.body) + '</p>' : '');
        el.addEventListener('click', function (e) {
            if (e.target.className !== 'sdv-hi-x' && a.link) window.location.href = a.link;
            el.remove();
        });
        box.appendChild(el);
        setTimeout(function () { el.remove(); }, 20000);
    }
    /** Shows each new alert once across open tabs (the first tab to see it claims it), then marks it seen. */
    function handleAlerts(f) {
        var list = ((f && f.alerts) || []).filter(function (a) { return a.popup; });
        if (!list.length) return;
        var last = parseInt(store(LAST_KEY) || '0', 10) || 0;
        var fresh = list.filter(function (a) { return a.id > last; }).sort(function (x, y) { return x.id - y.id; });
        if (!fresh.length) return;
        store(LAST_KEY, String(fresh[fresh.length - 1].id));
        fresh.slice(-3).forEach(function (a) {
            if ('Notification' in window && Notification.permission === 'granted') {
                try {
                    var n = new Notification(a.title, { body: a.body || '', tag: a.incident_id ? 'sdv_incident_' + a.incident_id : 'sdv_alert_' + a.id, icon: cfg.icon || undefined });
                    n.onclick = function () { window.focus(); if (a.link) window.location.href = a.link; n.close(); };
                } catch (e) {}
            }
            toast(a);
        });
        chime(fresh[fresh.length - 1].kind);
        post({ op: 'seen', ids: fresh.map(function (a) { return a.id; }).join(',') }).catch(function () {});
    }

    /** One click handler for the popover's buttons (I'm on it, turn on alerts, sound, show servers). */
    function bind(root) {
        function act(e) {
            var t = e.target.closest ? e.target.closest('[data-sdv-hi-join],[data-sdv-hi-notify],[data-sdv-hi-sound],[data-sdv-hi-servers]') : null;
            if (!t || (e.type === 'keydown' && e.key !== 'Enter' && e.key !== ' ')) return;
            e.preventDefault();
            e.stopPropagation();
            if (t.hasAttribute('data-sdv-hi-join')) {
                t.setAttribute('disabled', 'disabled');
                post({ op: 'join', incident_id: t.getAttribute('data-sdv-hi-join') }).then(function (d) {
                    if (d && d.status !== 'success') toast({ kind: 'warning', title: d.message || 'Could not join.' });
                    onChange();
                }).catch(function () { t.removeAttribute('disabled'); });
            } else if (t.hasAttribute('data-sdv-hi-notify')) {
                try {
                    var p = Notification.requestPermission(function () { onChange(); });
                    if (p && p.then) p.then(function () { onChange(); });
                } catch (err) {}
                chime('update');
            } else if (t.hasAttribute('data-sdv-hi-sound')) {
                store(SOUND_KEY, store(SOUND_KEY) === '0' ? '1' : '0');
                onChange();
            } else {
                var list = root.querySelector('[data-sdv-hi-serverlist]');
                var show = list && list.style.display === 'none';
                if (list) list.style.display = show ? '' : 'none';
                t.textContent = show ? 'Hide' : 'Show';
                t.setAttribute('aria-expanded', show ? 'true' : 'false');
                store(SERVERS_KEY, show ? '1' : '0');
            }
        }
        root.addEventListener('click', act);
        root.addEventListener('keydown', act);
    }

    window.SahdevHeaderIncidents = {
        sections: sections, servers: servers, serverRow: serverRow, pill: pill, status: status,
        handleAlerts: handleAlerts, bind: bind, esc: esc,
        onChange: function (fn) { onChange = fn; }
    };

    // ── The widget ────────────────────────────────────────────────────────────
    var wrap, btn, pop, body, dot, label, health, updated, pollBtn;
    var isOpen = false, loading = false, lastData = null;

    function $(id) { return document.getElementById(id); }
    function skeleton() { return '<div class="sdv-hw-skel" aria-hidden="true"><span></span><span></span><span></span></div>'; }

    /** In the host top bar: its own item before the search box, never inside the search form. */
    function place() {
        if (!wrap) return;
        wrap.hidden = false;
        var holder = $('sahdev-header-widget-container');
        var toolbar = document.querySelector('.pro-topbar-actions, .header-actions, #header .navbar-nav.navbar-right, .nav.navbar-nav.navbar-right, .top-navbar-right, .navbar-header .navbar-right, .navbar-right');
        var search = document.querySelector('input[name="searchterm"], input[name="q"], #header_search, input[placeholder*="search" i]');
        var searchBox = search && (search.closest('form') || search.parentNode);
        if (toolbar) {
            // The toolbar's own child that holds the search box, else its first item.
            var slot = toolbar.firstElementChild;
            if (searchBox && toolbar.contains(searchBox)) {
                slot = searchBox;
                while (slot.parentElement !== toolbar) slot = slot.parentElement;
            }
            var item = wrap;
            if (toolbar.tagName === 'UL') {
                item = wrap.closest('li.sahdev-header-li') || document.createElement('li');
                item.className = 'sahdev-header-li nav-item';
                item.appendChild(wrap);
            }
            if (slot !== item) toolbar.insertBefore(item, slot || null);
        } else if (searchBox && searchBox.parentNode) {
            searchBox.parentNode.insertBefore(wrap, searchBox);
        } else {
            wrap.style.cssText += 'position:fixed;top:12px;right:240px;z-index:99999;';
            document.body.appendChild(wrap);
        }
        if (holder && holder.parentNode) holder.parentNode.removeChild(holder);
    }

    function position() {
        var r = btn.getBoundingClientRect();
        var margin = 10;
        pop.style.top = Math.max(margin, r.bottom + 8) + 'px';
        if (window.innerWidth <= 480) {
            pop.style.left = margin + 'px';
            pop.style.right = margin + 'px';
            pop.style.width = 'auto';
            return;
        }
        var width = Math.min(400, window.innerWidth - margin * 2);
        pop.style.width = width + 'px';
        pop.style.right = 'auto';
        pop.style.left = Math.min(Math.max(margin, r.right - width), window.innerWidth - width - margin) + 'px';
    }

    function setOpen(open) {
        isOpen = open;
        pop.hidden = !open;
        btn.setAttribute('aria-expanded', open ? 'true' : 'false');
        if (open) {
            position();
            if (!lastData) body.innerHTML = skeleton();
            load(false);
        }
    }

    function render(data) {
        lastData = data;
        var summary = data.summary || {};
        var f = data.incident_feed || null;
        var legacy = data.active_incidents || [];
        var st = status(f, summary, legacy.length);
        dot.setAttribute('data-state', st.state);
        label.innerHTML = st.label;
        health.textContent = st.health;
        health.setAttribute('data-state', st.state);
        btn.title = 'Sahdev: ' + st.health;
        updated.textContent = 'Updated ' + new Date().toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });

        var top = '';
        if (f) {
            top = sections(f);
            handleAlerts(f);
        } else if (legacy.length) {
            // An older ajax.php without the incident feed.
            top = '<div class="sdv-hi-h">Incidents</div>' + legacy.map(function (inc) {
                return '<div class="sdv-hi-row is-mine"><div class="sdv-hi-top"><span class="sdv-hi-title">' + esc(inc.incident_num) + ' ' + esc(inc.title) + '</span></div>'
                    + '<div class="sdv-hi-meta"><span>' + esc(inc.server_name || 'No server') + '</span></div></div>';
            }).join('');
        }
        var list = (data.servers || []);
        var rows = list.length ? list.map(serverRow).join('') : '<div class="sdv-hw-empty">No servers in WHMCS yet.</div>';
        body.innerHTML = top + servers(rows, summary, f);
        if (isOpen) position();
    }

    function fail(message) {
        health.textContent = 'Not loaded';
        health.setAttribute('data-state', 'off');
        if (!lastData || isOpen) {
            body.innerHTML = '<div class="sdv-hw-error" role="alert"><b>Could not load incidents and servers</b>' + esc(message)
                + '<div><button type="button" class="sdv-hi-btn" data-sdv-hw-retry="1">Try again</button></div></div>';
        }
    }

    function load(pollNow) {
        if (loading && !pollNow) return;
        loading = true;
        var url = cfg.ajaxUrl + '&action=get_header_server_widget&service_id=' + (cfg.serviceId || 0) + '&ticket_id=' + (cfg.ticketId || 0) + (pollNow ? '&poll_now=1' : '');
        if (pollNow) {
            pollBtn.disabled = true;
            pollBtn.innerHTML = '<i class="fas fa-sync-alt fa-spin" aria-hidden="true"></i> Checking…';
        }
        fetch(url, { credentials: 'same-origin', cache: 'no-store' })
            .then(function (r) { return r.json(); })
            .then(function (d) {
                if (d && d.status === 'success') render(d);
                else fail((d && d.message) || 'The server did not answer.');
            })
            .catch(function () { fail('Check your connection, then try again.'); })
            .then(function () {
                loading = false;
                pollBtn.disabled = false;
                pollBtn.innerHTML = '<i class="fas fa-sync-alt" aria-hidden="true"></i> Check now';
            });
    }

    function init() {
        wrap = $('sahdevNavWidgetWrap');
        btn = $('sahdevNavPillBtn');
        pop = $('sahdevPopoverMenu');
        body = $('sahdevPopoverBody');
        dot = $('sahdevNavDot');
        label = $('sahdevNavLabel');
        health = $('sahdevWidgetSummary');
        updated = $('sahdevWidgetUpdated');
        pollBtn = $('sahdevPollNowBtn');
        if (!wrap || !btn || !pop || !body) return;
        place();
        // Host themes re-render their top bar after load; settle once it has.
        setTimeout(place, 400);

        btn.addEventListener('click', function (e) {
            e.preventDefault();
            e.stopPropagation();
            setOpen(!isOpen);
        });
        document.addEventListener('click', function (e) {
            // A button the popover just re-rendered is no longer in the page; it was still a click inside.
            if (isOpen && e.target.isConnected && !pop.contains(e.target) && !btn.contains(e.target)) setOpen(false);
        });
        document.addEventListener('keydown', function (e) {
            if (isOpen && e.key === 'Escape') {
                setOpen(false);
                btn.focus();
            }
        });
        window.addEventListener('resize', function () { if (isOpen) position(); });
        window.addEventListener('scroll', function () { if (isOpen) position(); }, true);
        pollBtn.addEventListener('click', function (e) {
            e.preventDefault();
            load(true);
        });
        body.addEventListener('click', function (e) {
            if (e.target.closest && e.target.closest('[data-sdv-hw-retry]')) {
                e.stopPropagation();
                body.innerHTML = skeleton();
                load(false);
            }
        });
        bind(body);
        onChange = function () { load(false); };

        load(false);
        // Every 30 s while the tab is visible, every 60 s otherwise (incident alerts need it).
        (function schedule() {
            setTimeout(function () { load(false); schedule(); }, document.hidden ? 60000 : 30000);
        })();
        document.addEventListener('visibilitychange', function () { if (!document.hidden) load(false); });
    }

    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
    else init();
})();
