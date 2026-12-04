/*
 * Sahdev header popover: incidents, warnings and browser alerts (6.7.0).
 * Reads data.incident_feed from get_header_server_widget (IncidentFeed::summary) and posts incident_feed_op
 * (join, seen) with the WHMCS CSRF token. Config: window.sahdevHeaderIncidentsConfig = {ajaxUrl, token, centerUrl}.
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

    function chip(r) {
        return '<span class="sdv-hi-chip" style="color:' + esc(r.color) + ';background:' + esc(r.background) + ';">' + esc(r.label) + '</span>';
    }
    function row(r) {
        var who = r.lead_name ? 'Lead: ' + esc(r.lead_name)
            : ((r.nobody_on_it || (r.nobody_on_it === undefined && r.status === 'Active')) ? '<span class="is-nobody">Nobody on it yet</span>' : '');
        var meta = [esc(r.server_name || 'No server'), esc(r.age)];
        if (who) meta.push(who);
        if (r.invited) meta.push('<span class="is-asked">You were asked to help</span>');
        if (r.tickets) meta.push(r.tickets + ' ticket' + (r.tickets > 1 ? 's' : ''));
        var actions = '';
        if (r.can_join) {
            actions += '<button type="button" class="sdv-hi-btn is-primary" data-sdv-hi-join="' + r.id + '"><i class="fas fa-hand-paper"></i> I\'m on it</button>';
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
            return '<div class="sdv-hi-alertbar"><span><i class="fas fa-bell"></i> Get a browser alert for new incidents and warnings.</span>'
                + '<button type="button" class="sdv-hi-btn is-primary" data-sdv-hi-notify="1">Turn on</button></div>';
        }
        if (Notification.permission === 'denied') {
            return '<div class="sdv-hi-alertbar is-blocked"><span><i class="fas fa-bell-slash"></i> Browser alerts are blocked for this site. Allow them in the browser\'s site settings.</span></div>';
        }
        var soundOn = store(SOUND_KEY) !== '0';
        return '<div class="sdv-hi-alertbar"><span><i class="fas fa-bell"></i> Browser alerts are on.</span>'
            + '<button type="button" class="sdv-hi-btn" data-sdv-hi-sound="1" aria-pressed="' + (soundOn ? 'true' : 'false') + '"><i class="fas fa-volume-' + (soundOn ? 'up' : 'mute') + '"></i> Sound ' + (soundOn ? 'on' : 'off') + '</button></div>';
    }

    /** The incident part of the popover body. */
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
        if (!needs.length && !others.length && !(f.warnings || []).length) {
            return h + '<div class="sdv-hi-clear"><i class="fas fa-shield-alt"></i> All clear: no open incidents and no warnings.</div>';
        }
        if (needs.length) {
            h += '<div class="sdv-hi-h">Needs you</div>' + needs.map(row).join('');
        }
        if (others.length) {
            h += '<div class="sdv-hi-h">' + (needs.length ? 'Other incidents' : 'Incidents') + '</div>' + others.map(row).join('');
        }
        var warnings = f.warnings || [];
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
            + '<a data-sdv-hi-servers="1" role="button" aria-expanded="' + (open ? 'true' : 'false') + '">' + (open ? 'Hide' : 'Show') + '</a></div>'
            + '<div data-sdv-hi-serverlist="1"' + (open ? '' : ' style="display:none;"') + '>' + listHtml + '</div></div>';
    }

    /** The header button: red when something needs you or is open, amber for warnings only. */
    function pill(f, summary) {
        var c = (f && f.counts) || {};
        var s = summary || {};
        var online = 'Servers (' + (s.reachable_servers || 0) + '/' + (s.monitored_servers || 0) + ')';
        if (c.needs_you) return { color: '#ef4444', html: '<span style="color:#fca5a5;">' + c.needs_you + ' need' + (c.needs_you > 1 ? '' : 's') + ' you</span>' };
        if (c.open) return { color: '#ef4444', html: '<span style="color:#fca5a5;">' + c.open + ' incident' + (c.open > 1 ? 's' : '') + '</span>' };
        if (c.warnings || s.total_warnings > 0) return { color: '#f59e0b', html: esc(online) };
        if (s.total_outages > 0) return { color: '#ef4444', html: esc(online) };
        return { color: '#10b981', html: esc(online) };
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
        root.addEventListener('click', function (e) {
            var t = e.target.closest ? e.target.closest('[data-sdv-hi-join],[data-sdv-hi-notify],[data-sdv-hi-sound],[data-sdv-hi-servers]') : null;
            if (!t) return;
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
        });
    }

    window.SahdevHeaderIncidents = {
        sections: sections,
        servers: servers,
        pill: pill,
        handleAlerts: handleAlerts,
        bind: bind,
        esc: esc,
        onChange: function (fn) { onChange = fn; }
    };
})();
