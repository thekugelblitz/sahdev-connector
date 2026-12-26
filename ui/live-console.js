/* Staff live chat console (lib/LiveConsolePage.php). */
(function () {
    'use strict';
    var app = document.getElementById('liveConsoleApp');
    if (!app) return;
    var cfg = JSON.parse(app.getAttribute('data-config'));
    var LIST_EVERY = 5000, HIDDEN_EVERY = 12000, TIMEOUT = 20000;
    var $id = function (id) { return document.getElementById('sdv-lc-' + id); };
    var thread = $id('thread'), input = $id('input'), list = $id('list'), popup = $id('popup');

    var current = null;        // uuid of the open conversation
    var session = null;        // its last server state
    var account = null;
    var lastId = 0, changedSince = '';
    var drafts = {}, sending = {}, suggesting = {};
    var rows = [], summons = {}, lastSeen = {}, unread = {};
    var filter = 'all', headSignature = '', listHtml = '';
    var autoClaim = cfg.autoClaim;
    var title = document.title;
    // 6.10.85: pictures staff send to the visitor (ui/chat-pictures.js). No button: the setting is off.
    var pics = $id('attach') && window.SahdevChatPictures
        ? SahdevChatPictures.picker({ button: $id('attach'), input: input, tray: $id('pics'), drop: $id('composer') }) : null;
    function pictureUrl(id, done) { done(cfg.ajax + '&action=admin_live_console_image&session_uuid=' + encodeURIComponent(current || '') + '&i=' + encodeURIComponent(id)); }

    function esc(v) {
        return String(v === null || v === undefined ? '' : v).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }

    /* ── Requests ─────────────────────────────────────────────── */
    function request(action, params, options) {
        options = options || {};
        var root = app.closest('[data-sahdev-token]');
        var body = new URLSearchParams(params || {});
        var url = cfg.ajax + '&action=' + action;
        var init = { credentials: 'same-origin', headers: { Accept: 'application/json' } };
        if (options.get) {
            url += '&' + body.toString();
        } else {
            body.set('token', (root && root.getAttribute('data-sahdev-token')) || '');
            init.method = 'POST';
            init.body = body;
        }
        var controller = options.controller || new AbortController();
        init.signal = controller.signal;
        var timer = setTimeout(function () { controller.abort(); }, options.timeout || TIMEOUT);
        return fetch(url, init).then(function (r) {
            return r.text().then(function (text) {
                var json = null;
                try { json = JSON.parse(text); } catch (e) { /* handled below */ }
                // An expired WHMCS session answers with the login page or a 403 "Please login".
                if (r.redirected || (!json && r.ok) || (r.status === 403 && json && /login/i.test(json.message || ''))) {
                    var out = new Error('Your WHMCS session ended. Reload the page and sign in.');
                    out.signedOut = true;
                    throw out;
                }
                if (!json) throw new Error('The server returned an error (' + r.status + ').');
                if (json.status === 'error' || json.success === false) {
                    var refused = new Error(json.error || json.message || 'The request failed.');
                    refused.refused = true;
                    throw refused;
                }
                return json;
            });
        }).catch(function (e) {
            if (e.refused || e.signedOut) throw e;
            throw new Error(e.name === 'AbortError' ? 'The server took too long to answer.' : (e.message || 'Network error.'));
        }).finally(function () { clearTimeout(timer); });
    }

    function notice(text, kind, href) {
        var el = $id('notice');
        el.hidden = !text;
        el.setAttribute('data-kind', kind || 'info');
        el.textContent = text || '';
        if (text && href) {
            var a = document.createElement('a');
            a.href = href; a.target = '_blank'; a.rel = 'noopener'; a.textContent = ' Open it';
            el.appendChild(a);
        }
    }
    function connection(state, text) {
        var el = $id('conn');
        if (el.textContent !== text) el.textContent = text;
        el.setAttribute('data-state', state);
    }

    /* ── Polling: one request at a time, backing off on errors ── */
    var timer = null, inFlight = null, failures = 0, lastList = 0, stopped = false;
    function schedule() {
        clearTimeout(timer);
        if (stopped) return;
        var wait = failures ? Math.min(30000, cfg.poll * Math.pow(2, failures)) : (document.hidden ? Math.max(HIDDEN_EVERY, cfg.poll) : cfg.poll);
        timer = setTimeout(poll, wait);
    }
    function poll(full) {
        clearTimeout(timer);
        if (stopped) return;
        if (inFlight) inFlight.abort();
        var controller = inFlight = new AbortController();
        var uuid = current;
        var withList = full === true || !uuid || Date.now() - lastList >= LIST_EVERY;
        var params = { filter: filter, search: $id('search').value.trim(), with_list: withList ? 1 : 0 };
        if (uuid) {
            params.selected_uuid = uuid;
            params.after_msg_id = lastId;
            params.changed_since = changedSince;
        }
        request('admin_live_console_poll', params, { get: true, controller: controller }).then(function (d) {
            if (inFlight !== controller) return;
            inFlight = null;
            failures = 0;
            connection('live', 'Live');
            if (d.alert_duration) cfg.alertDuration = d.alert_duration;
            if (d.sound_type) cfg.soundType = d.sound_type;
            if (d.sessions) { lastList = Date.now(); renderList(d.sessions); }
            if (uuid && uuid === current) {
                if (!d.selected_session) {
                    closeConversation('This conversation no longer exists.');
                } else {
                    changedSince = d.server_time || '';
                    renderHead(d.selected_session);
                    renderMessages(d.messages || []);
                }
            }
            schedule();
        }).catch(function (e) {
            if (inFlight !== controller) return; // replaced by a newer poll
            inFlight = null;
            if (e.signedOut) {
                stopped = true;
                connection('signedout', e.message);
                return;
            }
            failures++;
            connection('retry', 'Not updating. ' + e.message + ' Retrying…');
            schedule();
        });
    }

    /* ── Conversation list ────────────────────────────────────── */
    function state(s) {
        if (s.summon_status === 'requested') return ['waiting', 'Waiting for staff'];
        if (s.status === 'taken_over') return ['staff', s.assigned_admin_id === cfg.adminId ? 'You' : (s.assigned_admin_name || 'Staff')];
        if (s.status === 'escalated_ticket') return ['closed', 'Ticket'];
        if (s.status === 'closed') return ['closed', 'Closed'];
        return ['ai', 'AI'];
    }
    function renderList(sessions) {
        sessions.forEach(function (s) {
            if (s.summon_status === 'requested') {
                var key = 'summon:' + s.uuid + ':' + (s.summoned_ts || 0);
                if (summons[s.uuid] !== key) { summons[s.uuid] = key; alertStaff('summon', key); }
            } else if (summons[s.uuid]) {
                stopRing(s.uuid);
                delete summons[s.uuid];
            }
            var seen = lastSeen[s.uuid];
            if (s.last_sender_type === 'user' && seen && s.raw_last_message_at > seen && s.uuid !== current) {
                unread[s.uuid] = true;
                alertStaff('message', 'msg:' + (s.last_message_id || s.uuid + ':' + s.raw_last_message_at));
            }
            lastSeen[s.uuid] = s.raw_last_message_at || '';
        });

        rows = sessions.slice().sort(function (a, b) { return (b.summon_status === 'requested') - (a.summon_status === 'requested'); });
        drawList();
    }
    function drawList() {
        var html = rows.map(function (s) {
            var st = state(s);
            return '<button type="button" class="sdv-lc-item' + (unread[s.uuid] ? ' sdv-lc-unread' : '') + '" data-uuid="' + esc(s.uuid) + '"' + (s.uuid === current ? ' aria-current="true"' : '') + '>'
                + '<span class="sdv-lc-avatar" aria-hidden="true">' + esc(String(s.client_name || '?').trim().split(/\s+/).map(function (w) { return w.charAt(0); }).slice(0, 2).join('')) + '</span><div><span><strong>' + esc(s.client_name) + (unread[s.uuid] ? '<span class="sr-only"> (new message)</span>' : '') + '</strong><span class="sdv-lc-pill" data-kind="' + st[0] + '">' + esc(st[1]) + '</span></span>'
                + '<span class="sdv-lc-last">' + (s.last_message ? esc(s.last_message) : 'No messages yet') + '</span>'
                + '<span class="sdv-lc-meta"><span>' + esc(s.source_domain) + '</span><span>' + esc(s.last_message_at) + '</span></span></div></button>';
        }).join('') || '<p class="sdv-lc-empty">' + ($id('search').value.trim() ? 'No conversation matches this search.' : 'No conversations here right now.') + '</p>';
        if (html === listHtml) return;
        listHtml = html;
        var focused = list.contains(document.activeElement) ? document.activeElement.getAttribute('data-uuid') : null;
        list.innerHTML = html;
        if (focused) {
            list.querySelectorAll('[data-uuid]').forEach(function (b) { if (b.getAttribute('data-uuid') === focused) b.focus({ preventScroll: true }); });
        }
    }

    /* ── Open conversation ────────────────────────────────────── */
    function open(uuid) {
        stopRing(uuid);
        if (uuid !== current) {
            if (current) drafts[current] = input.value;
            if (pics) pics.take(); // pictures picked for one chat never go to another
            current = uuid;
            session = account = null;
            lastId = 0;
            changedSince = headSignature = '';
            input.value = drafts[uuid] || '';
            // Kept across reloads too (ui/draft-keeper.js); typing saves under this chat.
            if (window.SahdevDrafts) SahdevDrafts.attach(input, 'live-chat-' + uuid, false);
            popup.hidden = true;
            notice('');
            $id('who').textContent = $id('actions').textContent = '';
            thread.innerHTML = '<p class="sdv-lc-empty">Loading conversation…</p>';
            $id('info').innerHTML = '<p class="sdv-lc-empty">Loading account…</p>';
            $id('jump').hidden = true;
            delete unread[uuid];
            syncButtons();
        }
        $id('head').hidden = $id('composer').hidden = false;
        app.setAttribute('data-view', 'chat');
        drawList();
        poll(true);
    }
    function closeConversation(text) {
        if (current) { delete drafts[current]; if (window.SahdevDrafts) SahdevDrafts.clear('live-chat-' + current); }
        current = session = account = null;
        $id('head').hidden = $id('composer').hidden = true;
        thread.innerHTML = '<p class="sdv-lc-empty">' + esc(text) + '</p>';
        $id('info').innerHTML = '';
        drawList();
    }
    function syncButtons() {
        $id('send').disabled = !!sending[current];
        $id('send').textContent = sending[current] ? 'Sending…' : 'Send';
        $id('suggest').disabled = !!suggesting[current];
        $id('suggest').querySelector('span').textContent = suggesting[current] ? 'Drafting…' : 'Draft with AI';
    }

    function renderHead(s) {
        var first = !session;
        session = s;
        if (first) loadAccount();
        var mine = s.status === 'taken_over' && (s.active_admin_ids.indexOf(cfg.adminId) !== -1 || s.assigned_admin_id === cfg.adminId);
        var row = rows.filter(function (r) { return r.uuid === s.uuid; })[0];
        var name = (row && row.client_name) || s.title || 'Visitor';
        // Redrawn only when something changed, so an open timer menu or a focused button survives polls.
        var signature = JSON.stringify([s.status, s.summon_status, s.assigned_admin_id, s.active_admin_ids, s.source_page, name, s.shown_as, s.ban]);
        if (signature !== headSignature) {
            headSignature = signature;
            var st = state(s);
            var page = /^https?:\/\//i.test(s.source_page || '') ? '<a href="' + esc(s.source_page) + '" target="_blank" rel="noopener noreferrer">' + esc(s.source_domain) + '</a>' : esc(s.source_domain);
            // 6.10.10: who the visitor sees: the alias or name the assigned staff member joined as
            var seen = s.shown_as && s.status === 'taken_over' ? ' · ' + (s.assigned_admin_id === cfg.adminId ? 'Visitor sees you as ' : 'Visitor sees ') + '<strong>' + esc(s.shown_as) + '</strong>' : '';
            $id('who').innerHTML = '<strong>' + esc(name) + '</strong><span class="sdv-lc-pill" data-kind="' + st[0] + '">' + esc(st[1]) + '</span><div class="sdv-lc-meta">Chat #' + esc(s.id) + ' from ' + page + seen + '</div>';
            var html = '';
            if (mine) {
                html += '<button type="button" class="btn btn-default btn-sm" data-do="release">Hand back to AI</button>';
            } else if (s.status === 'taken_over') {
                html += joinAsHtml() + '<button type="button" class="btn btn-primary btn-sm" data-do="takeover">Join chat</button>';
            } else {
                html += joinAsHtml();
                html += '<label class="sr-only" for="sdv-lc-timer">Hand back to AI after</label><select id="sdv-lc-timer" class="form-control">'
                    // 0 is the server default: checkTakeoverTimeouts() hands back after 15 idle minutes.
                    + '<option value="0">Back to AI after 15 min idle</option><option value="2">After 2 min idle</option><option value="5">After 5 min idle</option><option value="10">After 10 min idle</option></select>'
                    + '<button type="button" class="btn btn-primary btn-sm" data-do="takeover">Take over</button>';
                if (s.summon_status === 'requested') html += '<button type="button" class="btn btn-default btn-sm" id="btnDismissSummon" data-do="dismiss_summon">Dismiss request</button>';
            }
            html += '<button type="button" class="btn btn-default btn-sm" data-do="ticket">Convert to ticket</button><button type="button" class="btn btn-default btn-sm sdv-lc-showinfo" data-do="info">Visitor</button>';
            // 6.10.14: ban or suspend the visitor (browser, IP and client account), or lift it
            html += '<label class="sr-only" for="sdv-lc-ban">Ban or suspend the visitor</label><select id="sdv-lc-ban" class="form-control">'
                + '<option value="">' + (s.ban ? (s.ban.until ? 'Suspended until ' + esc(new Date(s.ban.until * 1000).toLocaleString()) : 'Banned') : 'Ban visitor…') + '</option>'
                + '<option value="1">Suspend for 1 hour</option><option value="24">Suspend for 1 day</option><option value="168">Suspend for 7 days</option><option value="0">Ban for good</option>'
                + (s.ban ? '<option value="lift">Lift the ban</option>' : '') + '</select>';
            $id('actions').innerHTML = html;
            $id('hint').textContent = s.status === 'taken_over' ? 'Enter sends, Shift+Enter adds a line' : 'Sending a reply takes over from the AI';
            drawReplyAs(mine && s.assigned_admin_id === cfg.adminId ? s.shown_as : null);
        }
        if (first && autoClaim && s.uuid === cfg.session) {
            autoClaim = false;
            if (s.status !== 'taken_over') act('takeover');
        }
    }

    /* ── Join as (6.10.10): own name or an alias from My Preferences > Chat profile ── */
    var identities = Array.isArray(cfg.identities) ? cfg.identities : [];
    function joinPick() {
        return identities.filter(function (w) { return w.key === cfg.joinAs; })[0] || identities[0] || null;
    }
    function joinAsHtml() {
        if (identities.length < 2) return '';
        return '<label class="sr-only" for="sdv-lc-as">Join as</label><select id="sdv-lc-as" class="form-control" title="The name the visitor sees">'
            + identities.map(function (w) {
                return '<option value="' + esc(w.key) + '"' + (w.key === (joinPick() || {}).key ? ' selected' : '') + '>Join as ' + esc(w.name) + (w.alias ? ' (alias)' : '') + '</option>';
            }).join('') + '</select>';
    }
    /** The composer says whose name a reply carries: the name shown in this chat, else the pick. */
    function drawReplyAs(shown) {
        var who = shown || (joinPick() || {}).name || '';
        if (!who) return;
        input.placeholder = 'Reply as ' + who + '. Type / for canned responses.';
        var label = app.querySelector('label[for="sdv-lc-input"]');
        if (label) label.textContent = 'Reply as ' + who;
    }
    app.addEventListener('change', function (e) {
        if (e.target.id === 'sdv-lc-ban') return banVisitor(e.target);
        if (e.target.id !== 'sdv-lc-as') return;
        cfg.joinAs = e.target.value;
        drawReplyAs(null);
    });

    // Chat text with the light Markdown the AI and staff write: **bold**, *italic*, `code`, links, lists.
    // Escapes first, so only the tags made here reach the page.
    function inlineMd(s) {
        return esc(s)
            .replace(/`([^`]+)`/g, '<code>$1</code>')
            .replace(/\*\*([^*]+)\*\*/g, '<strong>$1</strong>')
            .replace(/(^|[^*\w])\*([^*\s][^*]*?)\*(?![*\w])/g, '$1<em>$2</em>')
            .replace(/\[([^\]]+)\]\((https?:\/\/[^\s)]+)\)|(https?:\/\/[^\s<]*[^\s<.,;:!?)])/g, function (all, label, href, bare) {
                return '<a href="' + (href || bare) + '" target="_blank" rel="noopener noreferrer">' + (label || bare) + '</a>';
            });
    }
    function formatText(text) {
        var out = '', list = '', tag = '', sep = '';
        String(text || '').split('\n').forEach(function (line) {
            var m = /^\s*([-*•]|\d+[.)])\s+(.*)$/.exec(line);
            var want = m ? (/\d/.test(m[1]) ? 'ol' : 'ul') : '';
            if (list && want !== tag) { out += '<' + tag + '>' + list + '</' + tag + '>'; list = ''; sep = ''; }
            if (m) { if (!list) out = out.replace(/\n+$/, ''); tag = want; list += '<li>' + inlineMd(m[2]) + '</li>'; return; }
            if (!line.trim() && /<\/[uo]l>$/.test(out) && !sep) return; // the list's margin is the gap
            out += sep + inlineMd(line);
            sep = '\n';
        });
        return list ? out + '<' + tag + '>' + list + '</' + tag + '>' : out;
    }
    function messageHtml(m) {
        if (m.sender_type === 'system') return '<p>' + esc(m.text) + '</p>';
        var head = esc(m.sender_type === 'assistant' ? (cfg.aiName || m.sender_name) : m.sender_name) + ' · ' + esc(m.created_at) + (m.is_edited && !m.is_deleted ? ' · edited' : '');
        var tools = m.sender_type === 'staff' && !m.is_deleted ? ' <button type="button" data-msg="edit">Edit</button><button type="button" data-msg="delete">Delete</button>' : '';
        return '<div class="sdv-lc-meta">' + head + tools + '</div>' + (m.is_deleted ? '<p>Message deleted by staff</p>' : '<div class="sdv-lc-text">' + formatText(m.text) + '</div>');
    }
    function renderMessages(messages) {
        var first = lastId === 0;
        var atEnd = thread.scrollHeight - thread.scrollTop - thread.clientHeight < 80;
        var added = false, fromVisitor = 0;
        if (first) thread.innerHTML = messages.length ? '' : '<p class="sdv-lc-empty">No messages yet.</p>';
        messages.forEach(function (m) {
            var el = document.getElementById('sdv-lc-m' + m.id);
            var isNew = m.id > lastId;
            lastId = Math.max(lastId, m.id);
            if (m.is_deleted && m.is_silent) { if (el) el.remove(); return; }
            if (!el) {
                if (!isNew) return;
                var empty = thread.querySelector('.sdv-lc-empty');
                if (empty) empty.remove();
                el = document.createElement('div');
                el.id = 'sdv-lc-m' + m.id;
                el.className = 'sdv-lc-msg';
                thread.appendChild(el);
                added = true;
                if (m.sender_type === 'user') fromVisitor = m.id;
            }
            el.setAttribute('data-from', m.sender_type);
            el.toggleAttribute('data-deleted', !!m.is_deleted);
            el.setAttribute('data-text', m.text);
            var html = messageHtml(m);
            if (el.sdvHtml !== html) {
                el.sdvHtml = html; el.innerHTML = html;
                if (window.SahdevChatPictures && !m.is_deleted) SahdevChatPictures.show(el, m.images, pictureUrl);
            }
        });
        if (!added) return;
        if (first || atEnd) thread.scrollTop = thread.scrollHeight;
        else $id('jump').hidden = false;
        if (fromVisitor && !first) alertStaff('message', 'msg:' + fromVisitor);
    }

    /* ── Actions ──────────────────────────────────────────────── */
    function announce(uuid, action) {
        // Other tabs (and the global alert in hooks.php) stop ringing for this visitor.
        try { localStorage.setItem('sdv_summon_claimed_or_dismissed', JSON.stringify({ uuid: uuid, action: action, ts: Date.now() })); } catch (e) { /* private mode */ }
    }
    function act(what) {
        var uuid = current, timerSelect = $id('timer');
        var params = { session_uuid: uuid };
        if (what === 'takeover') params.timeout_mins = timerSelect ? timerSelect.value : 0;
        if (what === 'takeover' && identities.length > 1) params.join_as = cfg.joinAs || 'self';
        $id('actions').querySelectorAll('button').forEach(function (b) { b.disabled = true; });
        stopRing(uuid);
        request('admin_live_console_' + what, params).then(function () {
            if (what !== 'release') announce(uuid, what === 'takeover' ? 'claimed' : 'dismissed');
            if (uuid === current) notice('');
        }).catch(function (e) {
            if (uuid === current) notice(e.message, 'error');
        }).finally(function () {
            if (uuid !== current) return;
            headSignature = ''; // redraw, which re-enables the buttons
            if (session) renderHead(session);
            poll(true);
        });
    }
    // 6.10.14: the visitor can no longer chat from this browser, IP or client account; a ban closes the chat.
    function banVisitor(select) {
        var uuid = current, v = select.value;
        if (!uuid || v === '') return;
        var text = v === 'lift' ? 'Lift the ban on this visitor?'
            : v === '0' ? 'Ban this visitor for good? They can no longer chat from this browser, IP address or client account. The chat closes. You can lift it later.'
            : 'Suspend this visitor for ' + select.options[select.selectedIndex].text.replace('Suspend for ', '') + '? The chat closes.';
        if (!window.confirm(text)) { select.value = ''; return; }
        select.disabled = true;
        request('admin_live_console_ban', v === 'lift' ? { session_uuid: uuid, lift: 1 } : { session_uuid: uuid, hours: v }).then(function (r) {
            if (uuid === current) notice(r.message || 'Done.', 'info');
        }).catch(function (e) {
            if (uuid === current) notice(e.message, 'error');
        }).finally(function () {
            if (uuid !== current) return;
            headSignature = '';
            if (session) renderHead(session);
            poll(true);
        });
    }
    function send() {
        var uuid = current, text = input.value.trim();
        if (!uuid || (!text && !(pics && pics.count())) || sending[uuid]) return;
        var typed = input.value;
        sending[uuid] = true;
        syncButtons();
        stopRing(uuid);
        var params = { session_uuid: uuid, message: text };
        var sentPics = pics ? pics.take() : [];
        if (sentPics.length) params.images = JSON.stringify(sentPics);
        // A reply in a chat this admin has not joined yet also joins it: under the picked name or alias.
        var joined = session && session.uuid === uuid && session.status === 'taken_over'
            && ((session.active_admin_ids || []).indexOf(cfg.adminId) !== -1 || session.assigned_admin_id === cfg.adminId);
        if (!joined && identities.length > 1) params.join_as = cfg.joinAs || 'self';
        request('admin_live_console_send', params).then(function () {
            announce(uuid, 'claimed');
            // Only what was sent is cleared: text typed meanwhile stays.
            if (uuid === current) { if (input.value === typed) { input.value = ''; if (window.SahdevDrafts) SahdevDrafts.clear('live-chat-' + uuid); } notice(''); } else if (drafts[uuid] === typed) { delete drafts[uuid]; if (window.SahdevDrafts) SahdevDrafts.clear('live-chat-' + uuid); }
        }).catch(function (e) {
            // Refused: the pictures go back under the text box. Unconfirmed: they may have arrived, so they do not.
            if (uuid === current && sentPics.length && (e.refused || e.signedOut)) pics.back(sentPics);
            if (uuid === current) notice((e.refused || e.signedOut ? 'Not sent. ' : 'Could not confirm the message was sent. Check the chat before sending again. ') + e.message, 'error');
        }).finally(function () {
            delete sending[uuid];
            syncButtons();
            if (uuid === current) poll(true);
        });
    }
    function suggest() {
        var uuid = current;
        if (!session || suggesting[uuid]) return;
        suggesting[uuid] = true;
        syncButtons();
        request('admin_live_console_suggest_reply', { session_id: session.id }, { timeout: 90000 }).then(function (r) {
            if (!r.draft) throw new Error('No draft came back. Try again.');
            // The draft belongs to the chat it was asked for, even if another one is open now.
            var existing = uuid === current ? input.value : (drafts[uuid] || '');
            var next = existing.trim() ? existing.replace(/\s+$/, '') + '\n\n' + r.draft : r.draft;
            if (uuid === current) { input.value = next; input.focus(); } else drafts[uuid] = next;
            if (window.SahdevDrafts) SahdevDrafts.set('live-chat-' + uuid, next);
        }).catch(function (e) {
            if (uuid === current) notice('No AI draft. ' + e.message, 'error');
        }).finally(function () { delete suggesting[uuid]; syncButtons(); });
    }

    /* ── Visitor panel ────────────────────────────────────────── */
    function loadAccount() {
        var uuid = current;
        request('admin_live_console_account_info', { session_id: session.id }, { get: true }).then(function (d) {
            if (uuid !== current) return;
            account = d;
            renderAccount(d);
        }).catch(function (e) {
            if (uuid !== current) return;
            $id('info').innerHTML = '<p class="sdv-lc-error">Account details did not load. ' + esc(e.message) + '</p><button type="button" class="btn btn-default btn-sm" data-do="account">Retry</button>';
        });
    }
    function facts(pairs) {
        return '<dl>' + pairs.map(function (p) { return '<dt>' + p[0] + '</dt><dd>' + (p[2] || esc(p[1])) + '</dd>'; }).join('') + '</dl>';
    }
    function items(heading, data, none, row) {
        return '<h4>' + heading + '</h4>' + (data && data.length ? '<ul>' + data.map(function (x) { return '<li>' + row(x) + '</li>'; }).join('') + '</ul>' : '<p class="sdv-lc-meta">' + none + '</p>');
    }
    function link(href, text) { return '<a href="' + href + '" target="_blank" rel="noopener">' + esc(text) + '</a>'; }
    function meta(text) { return '<span class="sdv-lc-meta">' + esc(text) + '</span>'; }
    function renderAccount(d) {
        var html = '', c = d.client, s = d.session_info;
        if (d.is_client && c) {
            html += facts([['Client', '', link('clientssummary.php?userid=' + Number(c.id), c.name)], ['Email', c.email], ['Company', c.company], ['Status', c.status], ['Credit', c.credit], ['Phone', c.phone], ['Country', c.country]]);
        } else {
            html += '<form id="sdv-lc-link"><label for="sdv-lc-link-email">Guest. Link a client account</label><input type="email" id="sdv-lc-link-email" class="form-control" placeholder="client@example.com" required>'
                + '<p class="help-block">After linking, the visitor must sign in as that client to keep seeing this chat.</p><button type="submit" class="btn btn-default btn-sm">Link account</button></form>';
        }
        if (s) html += '<h4>Visit</h4>' + facts([['Site', s.source_domain], ['IP address', s.ip_address], ['Started', s.started_at], ['Last active', s.last_activity]]);
        if (d.is_client) {
            html += items('Services', d.services, 'No active services.', function (x) { return link('clientsservices.php?userid=' + Number(c.id) + '&amp;id=' + Number(x.id), x.product) + meta(x.domain) + meta(x.amount + ' ' + x.cycle + ', ' + x.status); });
            html += items('Invoices', d.invoices, 'No invoices.', function (x) { return link('invoices.php?action=edit&amp;id=' + Number(x.id), '#' + x.id) + meta(x.total + ', ' + x.status + ', due ' + x.duedate); });
            html += items('Tickets', d.tickets, 'No tickets.', function (x) { return link('supporttickets.php?action=view&amp;id=' + Number(x.id), '#' + x.tid + ' ' + x.title) + meta(x.status + ', ' + x.lastreply); });
        }
        $id('info').innerHTML = html;
    }

    /* ── Dialogs ──────────────────────────────────────────────── */
    /* Posts a dialog's form; it stays open with the reason when the server refuses. */
    function dialogForm(name, submit) {
        var dialog = $id(name), form = dialog.querySelector('form');
        form.addEventListener('submit', function (e) {
            e.preventDefault();
            var button = form.querySelector('[type=submit]'), error = dialog.querySelector('.sdv-lc-error');
            button.disabled = true;
            error.hidden = true;
            submit(Object.fromEntries(new FormData(form)), dialog).then(function () { dialog.close(); poll(true); }).catch(function (err) {
                error.textContent = err.message;
                error.hidden = false;
            }).finally(function () { button.disabled = false; });
        });
        return dialog;
    }
    function openDialog(dialog) {
        dialog.querySelector('.sdv-lc-error').hidden = true;
        dialog.showModal();
    }
    app.addEventListener('click', function (e) {
        if (e.target.closest('[data-close]')) e.target.closest('dialog').close();
    });
    var ticketDialog = dialogForm('ticket', function (values, dialog) {
        var uuid = dialog.sdvUuid;
        values.session_uuid = uuid;
        return request('admin_live_console_convert_ticket', values, { timeout: 60000 }).then(function (r) {
            if (uuid === current) notice('Ticket #' + r.tid + ' created.', 'info', 'supporttickets.php?action=view&id=' + Number(r.ticket_id));
        });
    });
    function openTicket() {
        var row = rows.filter(function (r) { return r.uuid === current; })[0] || {};
        var client = account && account.is_client;
        ticketDialog.sdvUuid = current;
        $id('t-subject').value = 'Live chat: ' + (row.client_name || 'visitor');
        $id('t-guest').hidden = !!client;
        $id('t-name').value = row.client_name || '';
        $id('t-email').value = row.client_email || '';
        // WHMCS cannot open a ticket for a guest without an address.
        $id('t-name').required = $id('t-email').required = !client;
        openDialog(ticketDialog);
    }
    var editDialog = dialogForm('edit', function (values, dialog) {
        return request('admin_live_console_edit_msg', { message_id: dialog.sdvMessage, message: values.message });
    });
    var deleteDialog = dialogForm('delete', function (values, dialog) {
        var params = { message_id: dialog.sdvMessage };
        if (values.mode === 'notify') params.notify_client = 1;
        return request('admin_live_console_delete_msg', params);
    });
    thread.addEventListener('click', function (e) {
        var button = e.target.closest('[data-msg]');
        if (!button) return;
        var el = button.closest('.sdv-lc-msg');
        var dialog = button.getAttribute('data-msg') === 'edit' ? editDialog : deleteDialog;
        dialog.sdvMessage = el.id.replace('sdv-lc-m', '');
        dialog.querySelector('form').reset();
        if (dialog === editDialog) $id('e-text').value = el.getAttribute('data-text');
        openDialog(dialog);
    });

    /* ── Canned responses ─────────────────────────────────────── */
    var canned = [], matches = [], picked = 0, slashAt = -1;
    var library = $id('library'), cannedForm = $id('l-form');
    function cannedError(e) {
        var el = library.querySelector('.sdv-lc-error');
        el.textContent = e ? e.message : '';
        el.hidden = !e;
    }
    function loadCanned() {
        return request('admin_live_console_canned_responses', {}, { get: true }).then(function (r) {
            canned = r.responses || [];
            drawLibrary();
        });
    }
    function findCanned(q) {
        q = q.toLowerCase();
        return canned.filter(function (c) { return (c.title + ' ' + c.shortcut + ' ' + c.text).toLowerCase().indexOf(q) !== -1; });
    }
    function drawLibrary() {
        $id('l-list').innerHTML = findCanned($id('l-search').value.trim()).map(function (c) {
            var i = canned.indexOf(c);
            return '<article><div><strong>' + esc(c.title) + '</strong> <code>' + esc(c.shortcut) + '</code><p>' + esc(c.text) + '</p></div>'
                + '<button type="button" class="btn btn-primary btn-sm" data-canned="use" data-i="' + i + '">Insert</button>'
                // WHMCS predefined replies are listed too, but are edited in WHMCS.
                + (c.is_custom ? '<button type="button" class="btn btn-default btn-sm" data-canned="edit" data-i="' + i + '">Edit</button><button type="button" class="btn btn-default btn-sm" data-canned="delete" data-i="' + i + '">Delete</button>' : '') + '</article>';
        }).join('') || '<p class="sdv-lc-empty">No canned responses found.</p>';
    }
    function editCanned(c) {
        cannedForm.reset();
        cannedForm.elements.id.value = c ? c.id : 0;
        cannedForm.elements.title.value = c ? c.title : '';
        cannedForm.elements.shortcut.value = c ? c.shortcut : '';
        cannedForm.elements.category.value = c ? c.category : 'General';
        cannedForm.elements.content.value = c ? c.text : '';
        cannedForm.hidden = false;
        cannedForm.elements.title.focus();
    }
    function insertText(text, from) {
        var start = from === undefined ? input.selectionStart : from;
        input.setRangeText(text, start, input.selectionEnd, 'end');
        input.focus();
    }
    $id('canned').addEventListener('click', function () {
        cannedForm.hidden = true;
        cannedError();
        drawLibrary();
        library.showModal();
        loadCanned().catch(cannedError);
    });
    $id('l-search').addEventListener('input', drawLibrary);
    $id('l-add').addEventListener('click', function () { editCanned(null); });
    $id('l-cancel').addEventListener('click', function () { cannedForm.hidden = true; });
    cannedForm.addEventListener('submit', function (e) {
        e.preventDefault();
        var values = Object.fromEntries(new FormData(cannedForm));
        var button = cannedForm.querySelector('[type=submit]');
        button.disabled = true;
        cannedError();
        request('admin_live_console_canned_' + (Number(values.id) > 0 ? 'update' : 'create'), values).then(function () {
            cannedForm.hidden = true;
            return loadCanned();
        }).catch(cannedError).finally(function () { button.disabled = false; });
    });
    $id('l-list').addEventListener('click', function (e) {
        var button = e.target.closest('[data-canned]');
        if (!button) return;
        var c = canned[button.getAttribute('data-i')], what = button.getAttribute('data-canned');
        if (what === 'use') { library.close(); insertText(c.text); }
        if (what === 'edit') editCanned(c);
        if (what === 'delete' && confirm('Delete the canned response "' + c.title + '"?')) {
            cannedError();
            request('admin_live_console_canned_delete', { id: c.id }).then(loadCanned).catch(cannedError);
        }
    });

    function drawPopup() {
        popup.innerHTML = matches.map(function (c, i) {
            return '<div role="option" id="sdv-lc-o' + i + '" data-i="' + i + '" aria-selected="' + (i === picked) + '"><strong>' + esc(c.shortcut || c.title) + '</strong> ' + esc(c.text) + '</div>';
        }).join('');
        popup.hidden = !matches.length;
        if (matches.length) {
            input.setAttribute('aria-activedescendant', 'sdv-lc-o' + picked);
            popup.children[picked].scrollIntoView({ block: 'nearest' });
        } else {
            input.removeAttribute('aria-activedescendant');
        }
    }
    function pick(i) {
        var c = matches[i];
        matches = [];
        drawPopup();
        insertText(c.text + ' ', slashAt);
    }
    input.addEventListener('input', function () {
        var m = /(^|\s)\/(\S*)$/.exec(input.value.slice(0, input.selectionStart));
        slashAt = m ? m.index + m[1].length : -1;
        matches = m ? findCanned(m[2]).slice(0, 8) : [];
        picked = 0;
        drawPopup();
    });
    popup.addEventListener('mousedown', function (e) {
        var option = e.target.closest('[data-i]');
        if (option) { e.preventDefault(); pick(Number(option.getAttribute('data-i'))); }
    });
    input.addEventListener('blur', function () { matches = []; drawPopup(); });
    input.addEventListener('keydown', function (e) {
        if (e.isComposing) return;
        if (matches.length) {
            if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
                e.preventDefault();
                picked = (picked + (e.key === 'ArrowDown' ? 1 : matches.length - 1)) % matches.length;
                drawPopup();
                return;
            }
            if (e.key === 'Enter' || e.key === 'Tab') { e.preventDefault(); pick(picked); return; }
            if (e.key === 'Escape') { matches = []; drawPopup(); return; }
        }
        if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); send(); }
    });

    /* ── Alerts (window.SahdevNotify, ui/admin-notify.js) ────────
     * The same keys as the alerts on the other admin pages (ui/live-chat-alerts.js), so each summon or message
     * sounds once across all tabs: a summon rings for the alert duration while staff are away, a message pings once. */
    function notifier() { return window.SahdevNotify; }
    function alertStaff(kind, key) {
        if (!document.hasFocus()) document.title = kind === 'summon' ? '(!) Visitor waiting for staff' : '(1) New chat message';
        var N = notifier();
        if (!N || !cfg.sound) return;
        N.seen(key).then(function (r) {
            if (kind === 'summon') N.ring(key, cfg.soundType, cfg.alertDuration, r.at);
            if (r.fresh && (kind !== 'summon' || N.watched())) N.sound(key, 'ping');
        });
    }
    /** Restores the title; with a visitor's uuid also stops that visitor's ring in every tab. */
    function stopRing(uuid) {
        document.title = title;
        if (uuid && summons[uuid] && notifier()) notifier().stopRing(summons[uuid]);
    }
    function drawSound() {
        var b = $id('sound');
        b.setAttribute('aria-pressed', String(cfg.sound));
        b.querySelector('i').className = cfg.sound ? 'fas fa-volume-up' : 'fas fa-volume-mute';
        b.querySelector('span').textContent = cfg.sound ? 'Sound on' : 'Sound off';
    }

    /* ── Wiring ───────────────────────────────────────────────── */
    list.addEventListener('click', function (e) {
        var item = e.target.closest('[data-uuid]');
        if (item) open(item.getAttribute('data-uuid'));
    });
    app.querySelectorAll('[data-filter]').forEach(function (b) {
        b.addEventListener('click', function () {
            filter = b.getAttribute('data-filter');
            app.querySelectorAll('[data-filter]').forEach(function (x) { x.setAttribute('aria-pressed', String(x === b)); });
            poll(true);
        });
    });
    var searchTimer = null;
    $id('search').addEventListener('input', function () { clearTimeout(searchTimer); searchTimer = setTimeout(function () { poll(true); }, 300); });
    app.addEventListener('click', function (e) {
        var b = e.target.closest('[data-do]');
        if (!b) return;
        var what = b.getAttribute('data-do');
        if (what === 'ticket') openTicket();
        else if (what === 'info') app.setAttribute('data-info', '');
        else if (what === 'account') loadAccount();
        else act(what);
    });
    app.addEventListener('submit', function (e) {
        if (e.target.id !== 'sdv-lc-link') return;
        e.preventDefault();
        var uuid = current, button = e.target.querySelector('button');
        button.disabled = true;
        request('admin_live_console_link_email', { session_uuid: uuid, email: $id('link-email').value.trim() }).then(function (r) {
            if (uuid !== current) return;
            notice(r.client_found ? 'Linked to ' + r.client_name + '.' : 'No client has this email address.', r.client_found ? 'info' : 'error');
            if (r.client_found) loadAccount();
        }).catch(function (err) { if (uuid === current) notice(err.message, 'error'); }).finally(function () { button.disabled = false; });
    });
    $id('composer').addEventListener('submit', function (e) { e.preventDefault(); send(); });
    $id('suggest').addEventListener('click', suggest);
    $id('back').addEventListener('click', function () { app.setAttribute('data-view', 'queue'); });
    $id('info-close').addEventListener('click', function () { app.removeAttribute('data-info'); });
    $id('backdrop').addEventListener('click', function () { app.removeAttribute('data-info'); });
    app.addEventListener('keydown', function (e) { if (e.key === 'Escape') app.removeAttribute('data-info'); });
    $id('jump').addEventListener('click', function () { thread.scrollTop = thread.scrollHeight; });
    thread.addEventListener('scroll', function () { if (thread.scrollHeight - thread.scrollTop - thread.clientHeight < 80) $id('jump').hidden = true; });
    // 6.10.10: the sound choice is kept in this browser (sdv_admin_sound_muted), so it survives a reload and the
    // alerts on the other admin pages (ui/admin-notify.js) honour it too.
    var MUTE_KEY = 'sdv_admin_sound_muted';
    function storedMute() { try { return localStorage.getItem(MUTE_KEY) === '1'; } catch (e) { return false; } }
    if (storedMute()) cfg.sound = false;
    $id('sound').addEventListener('click', function () {
        cfg.sound = !cfg.sound;
        try { if (cfg.sound) localStorage.removeItem(MUTE_KEY); else localStorage.setItem(MUTE_KEY, '1'); } catch (e) { /* private mode: this page only */ }
        drawSound();
        if (cfg.sound && notifier()) notifier().test(cfg.soundType);
        if (!cfg.sound) Object.keys(summons).forEach(stopRing);
    });
    window.addEventListener('storage', function (e) {
        if (e.key !== MUTE_KEY) return;
        cfg.sound = e.newValue !== '1';
        drawSound();
    });
    if ($id('popout')) $id('popout').addEventListener('click', function () { window.open(cfg.popout, 'SahdevLiveConsole', 'width=1380,height=860,resizable=yes,scrollbars=yes'); });
    if ($id('close')) $id('close').addEventListener('click', function () { window.close(); });
    window.addEventListener('storage', function (e) { if (e.key === 'sdv_summon_claimed_or_dismissed') { stopRing(); poll(true); } });
    window.addEventListener('focus', function () { stopRing(); });
    document.addEventListener('visibilitychange', function () { if (!document.hidden) { stopRing(); failures = 0; poll(true); } });
    window.addEventListener('beforeunload', function (e) {
        if (current) drafts[current] = input.value;
        if (Object.keys(drafts).some(function (k) { return drafts[k].trim(); })) e.preventDefault();
    });

    drawSound();
    loadCanned().catch(function () { /* retried when the library opens */ });
    if (cfg.session) open(cfg.session); else poll(true);
})();
