/*
 * Live chat alerts on every WHMCS admin page except the live console (ui/live-console.js alerts there, with the
 * same keys). Polls admin_heartbeat every 7 s and shows, through window.SahdevNotify (ui/admin-notify.js):
 * - a visitor waiting for staff: a red toast that stays until someone accepts or dismisses it, a ring for the alert
 *   duration while the admin is away from the admin tabs (one soft ping when here), one desktop notification;
 * - a new visitor: a green toast for the alert duration and one ping;
 * - a new message in a chat this admin took over: a toast for the alert duration, one ping, one desktop
 *   notification when away.
 * Each alert is keyed by its own id, so it sounds once across tabs and polls and keeps its age across page changes.
 * Config (sahdevcloud_render_admin_live_chat_alert_listener in hooks.php):
 * window.sahdevChatAlertsConfig = {ajax, console, token, sound, soundType, alertDuration, icon}. A summon rings once (6.9.74:
 * "Ring again if nobody answers" is for incidents only).
 */
(function () {
    'use strict';
    var N = window.SahdevNotify, cfg = window.sahdevChatAlertsConfig;
    if (!N || !cfg || window.sahdevChatAlertsStarted || document.getElementById('liveConsoleApp')) return;
    window.sahdevChatAlertsStarted = true;

    var POLL = Number(cfg.poll) || 7000, summons = {}, messages = {}, failures = 0, busy = false, next = Date.now() + 1000;

    function life() { return Math.max(8, Number(cfg.alertDuration) || 15) * 1000; }
    function link(uuid, claim) { return cfg.console + '&session_uuid=' + encodeURIComponent(uuid) + (claim ? '&auto_claim=1' : ''); }
    function name(x) { return x.client_name || 'A visitor'; }
    function post(action, extra) {
        var fd = new FormData();
        fd.append('action', action);
        fd.append('token', cfg.token || '');
        Object.keys(extra || {}).forEach(function (k) { fd.append(k, extra[k]); });
        return fetch(cfg.ajax, { method: 'POST', body: fd, credentials: 'same-origin' }).then(function (r) { return r.json(); });
    }
    function badge() {
        var waiting = Object.keys(summons).length;
        N.badge(waiting + N.keys('msg:').length, waiting ? 'Visitor waiting' : 'New chat message');
    }

    /* ── Visitors waiting for staff ─────────────────────────────────────────── */
    function summonKey(s) { return 'summon:' + s.session_uuid + ':' + (s.summoned_ts || 0); }
    function quiet(uuid, key) {
        N.stopRing(key);
        N.closeDesktop(key);
        delete summons[uuid];
        badge();
    }
    function resolve(s, key, action) {
        quiet(s.session_uuid, key);
        N.close(key, true);
        // The live console and the other tabs stop ringing for this visitor.
        try { localStorage.setItem('sdv_summon_claimed_or_dismissed', JSON.stringify({ uuid: s.session_uuid, action: action, ts: Date.now() })); } catch (e) { /* private mode */ }
    }
    function showSummon(s, key) {
        var actions = [
            { label: 'Accept and open chat', primary: true, onClick: function (e, b) {
                b.disabled = true;
                resolve(s, key, 'claimed');
                post('admin_claim_summon', { session_uuid: s.session_uuid }).catch(function () {}).then(function () { window.location.href = link(s.session_uuid, true); });
            } },
            { label: 'Dismiss', onClick: function (e, b) {
                b.disabled = true;
                resolve(s, key, 'dismissed');
                post('admin_dismiss_summon', { session_uuid: s.session_uuid }).catch(function () {});
            } }
        ];
        if (cfg.sound && !N.canPlay() && !N.muted()) actions.push({ label: 'Turn on sound', quiet: true, onClick: function () { N.test('ping'); showSummon(s, key); } });
        // 6.10.10: the same sound switch as the live console (kept in this browser, every admin page)
        if (cfg.sound && N.setMuted) actions.push({ label: N.muted() ? 'Unmute alerts' : 'Mute alerts', quiet: true, onClick: function () { N.setMuted(!N.muted()); if (!N.muted()) N.test('ping'); showSummon(s, key); } });
        if (N.desktopState() === 'off') actions.push({ label: 'Desktop alerts', quiet: true, onClick: function () { N.enableDesktop().then(function () { showSummon(s, key); }); } });
        N.toast({
            key: key, tone: 'danger', live: true, label: 'Visitor waiting', meta: s.source_domain || '',
            title: name(s) + ' asked for a person', body: s.last_message || '', actions: actions, timeout: 0,
            onClose: function () { quiet(s.session_uuid, key); }
        });
    }
    function onSummons(list) {
        var live = {};
        list.forEach(function (s) {
            if (!s || !s.session_uuid) return;
            var key = summonKey(s);
            live[s.session_uuid] = true;
            if (N.isClosed(key)) return;
            summons[s.session_uuid] = key;
            N.seen(key).then(function (r) {
                if (summons[s.session_uuid] !== key || N.isClosed(key)) return;
                showSummon(s, key);
                if (cfg.sound) {
                    N.ring(key, cfg.soundType || 'chime', cfg.alertDuration || 15, r.at);
                    if (r.fresh && N.watched()) N.sound(key, 'ping');
                }
                if (!N.watched()) N.desktop(key, name(s) + ' is waiting for staff', { body: s.last_message || '', url: link(s.session_uuid, false), icon: cfg.icon, sticky: true });
            });
        });
        // Accepted or dismissed somewhere else, or no longer waiting.
        Object.keys(summons).forEach(function (uuid) {
            if (live[uuid]) return;
            var key = summons[uuid];
            quiet(uuid, key);
            N.close(key);
        });
    }

    /* ── New visitors ───────────────────────────────────────────────────────── */
    function onVisitors(list) {
        list.forEach(function (v) {
            if (!v || !v.session_uuid) return;
            var key = 'visitor:' + v.session_uuid;
            N.seen(key).then(function (r) {
                var left = life() - (Date.now() - r.at);
                if (left <= 0 || summons[v.session_uuid]) return;
                if (N.toast({ key: key, tone: 'success', label: 'New visitor', meta: v.source_domain || '', title: name(v) + ' started a chat', actions: [{ label: 'Open chat', href: link(v.session_uuid, false) }], timeout: left })
                    && r.fresh && cfg.sound) N.sound(key, 'ping');
            });
        });
    }

    /* ── New messages in chats this admin took over ────────────────────────── */
    function onMessages(list) {
        list.forEach(function (m) {
            if (!m || !m.session_uuid || !m.id) return;
            var key = 'msg:' + m.id;
            N.seen(key).then(function (r) {
                var left = life() - (Date.now() - r.at);
                if (left <= 0 || N.isClosed(key)) return;
                // One toast per chat: the newest message replaces the older one.
                Object.keys(messages).forEach(function (k) { if (k !== key && messages[k] === m.session_uuid) { N.close(k); delete messages[k]; } });
                messages[key] = m.session_uuid;
                N.toast({
                    key: key, tone: 'brand', label: 'New message', meta: m.source_domain || '', title: name(m), body: m.message_text || '',
                    link: link(m.session_uuid, false), actions: [{ label: 'Reply', primary: true, href: link(m.session_uuid, false) }], timeout: left
                });
                if (!r.fresh) return;
                if (cfg.sound) N.sound(key, 'ping');
                if (!N.watched()) N.desktop(key, 'New message from ' + name(m), { body: m.message_text || '', url: link(m.session_uuid, false), icon: cfg.icon });
            });
        });
    }

    /* ── Polling ────────────────────────────────────────────────────────────── */
    function poll() {
        busy = true;
        post('admin_heartbeat').then(function (res) {
            failures = 0;
            if (!res || res.success === false) return;
            if (res.sound_type) cfg.soundType = res.sound_type;
            if (res.alert_duration) cfg.alertDuration = res.alert_duration;
            onSummons(res.summons || res.pending_summons || []);
            onVisitors(res.recent_visitors || res.new_visitors || []);
            onMessages(res.new_messages || []);
            badge();
        }).catch(function () {
            failures++; // signed out or offline: back off up to a minute
        }).then(function () {
            busy = false;
            next = Date.now() + (failures ? Math.min(60000, POLL * Math.pow(2, failures)) : POLL);
        });
    }
    N.tick(function () { if (!busy && Date.now() >= next) poll(); });
    document.addEventListener('visibilitychange', function () { if (!document.hidden) next = 0; });
    window.addEventListener('storage', function (e) {
        if (e.key !== 'sdv_summon_claimed_or_dismissed' || !e.newValue) return;
        try {
            var uuid = JSON.parse(e.newValue).uuid;
            if (summons[uuid]) { N.close(summons[uuid]); quiet(uuid, summons[uuid]); }
        } catch (err) { /* not ours */ }
        next = 0;
    });
})();
