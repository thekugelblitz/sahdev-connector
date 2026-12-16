/* My Preferences > Live chat profile (lib/ChatProfilePage.php): aliases, photo and a live preview of what visitors see. */
(function () {
    'use strict';
    var card = document.getElementById('sdv-chat-profile');
    if (!card) return;
    var cfg = JSON.parse(card.getAttribute('data-config') || '{}');
    var rows = document.getElementById('sdv-cp-rows');
    var tpl = document.getElementById('sdv-cp-row-tpl');
    var join = document.getElementById('sdv-cp-join');
    var url = document.getElementById('sdv-cp-url');
    var shown = null; // the alias row being previewed; null = own name

    function initials(name) {
        var words = String(name || '').trim().split(/[ .'-]+/).filter(Boolean);
        return (words.slice(0, 2).map(function (w) { return w.charAt(0); }).join('') || '?').toUpperCase();
    }
    function https(v) { return /^https:\/\/[^\s"'<>]+$/i.test(String(v || '').trim()) ? String(v).trim() : ''; }
    function isEmail(v) { return /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(String(v || '').trim()); }
    function mode() { var r = card.querySelector('input[name="cp_photo_mode"]:checked'); return r ? r.value : 'initials'; }
    function newId() {
        var a = new Uint8Array(4);
        (window.crypto || window.msCrypto).getRandomValues(a);
        return Array.prototype.map.call(a, function (b) { return ('0' + b.toString(16)).slice(-2); }).join('');
    }

    /** Draws a face: the picture, falling back to initials if it does not load (as the chat widget does). */
    function face(el, name, photo) {
        el.textContent = initials(name);
        el.setAttribute('data-src', photo || '');
        if (!photo) return;
        var img = new Image();
        img.alt = '';
        img.referrerPolicy = 'no-referrer';
        // Only if this is still the picture wanted (typing fast starts several loads)
        img.onload = function () { if (el.getAttribute('data-src') === photo) { el.textContent = ''; el.appendChild(img); } };
        img.src = photo;
    }

    /** {name, photo, note} of the identity being previewed. */
    function current() {
        if (!shown || !shown.isConnected) {
            shown = null;
            var m = mode(), photo = m === 'gravatar' ? cfg.self.gravatar : (m === 'url' ? https(url.value) : '');
            return { name: cfg.self.name, photo: photo, note: m === 'url' && url.value.trim() && !photo ? 'The picture address must start with https://.' : 'Your own name. Visitors see it when you join as yourself.' };
        }
        var name = shown.querySelector('[name="cp_alias_name[]"]').value.trim() || 'Alias';
        var pic = shown.querySelector('[name="cp_alias_photo[]"]').value.trim();
        var note = 'Visitors see "' + name + '". Your real name stays hidden from them.';
        var photo = https(pic);
        if (!photo && isEmail(pic)) {
            // The Gravatar address needs a server hash: saved rows carry it, a new email shows after saving.
            if (pic.toLowerCase() === (shown.getAttribute('data-saved-email') || '')) photo = shown.getAttribute('data-saved-photo') || '';
            else note += ' The Gravatar picture shows after you save.';
        } else if (pic && !photo) {
            note = 'The picture must be an https:// address or an email.';
        }
        return { name: name, photo: photo, note: note, warn: pic && !photo && !isEmail(pic) };
    }
    function preview() {
        var who = current();
        face(document.getElementById('sdv-cp-face'), who.name, who.photo);
        face(document.getElementById('sdv-cp-face-sm'), who.name, who.photo);
        document.getElementById('sdv-cp-name').textContent = who.name;
        document.getElementById('sdv-cp-name-sm').textContent = who.name;
        document.getElementById('sdv-cp-sys').textContent = 'Staff member ' + who.name + ' joined the chat.';
        var note = document.getElementById('sdv-cp-note');
        note.textContent = who.note;
        note.classList.toggle('is-warn', !!who.warn);
        rows.querySelectorAll('.sdv-cp-row').forEach(function (r) { r.classList.toggle('info', r === shown); });
    }

    /** The "Join chats as" list follows the alias rows as they are typed, added or removed. */
    function syncJoin() {
        var keep = join.value;
        var html = '<option value="self">' + escapeText(cfg.self.name) + ' (your name)</option>';
        rows.querySelectorAll('.sdv-cp-row').forEach(function (r) {
            var id = r.querySelector('[name="cp_alias_id[]"]').value;
            var name = r.querySelector('[name="cp_alias_name[]"]').value.trim();
            if (name) html += '<option value="' + escapeText(id) + '">' + escapeText(name) + ' (alias)</option>';
        });
        join.innerHTML = html;
        join.value = keep;
        if (join.value !== keep) join.value = 'self';
        var n = rows.querySelectorAll('.sdv-cp-row').length;
        document.getElementById('sdv-cp-count').textContent = n + ' of ' + cfg.max;
        document.getElementById('sdv-cp-add').disabled = n >= cfg.max;
    }
    function escapeText(v) {
        return String(v).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; });
    }

    document.getElementById('sdv-cp-add').addEventListener('click', function () {
        if (rows.querySelectorAll('.sdv-cp-row').length >= cfg.max) return;
        var frag = tpl.content.cloneNode(true);
        var row = frag.querySelector('.sdv-cp-row');
        row.querySelector('[name="cp_alias_id[]"]').value = newId();
        rows.appendChild(frag);
        shown = row;
        syncJoin();
        preview();
        row.querySelector('[name="cp_alias_name[]"]').focus();
    });
    rows.addEventListener('click', function (e) {
        var b = e.target.closest('[data-cp]');
        if (!b) return;
        var row = b.closest('.sdv-cp-row');
        if (b.getAttribute('data-cp') === 'remove') {
            if (shown === row) shown = null;
            row.parentNode.removeChild(row);
            syncJoin();
        } else {
            shown = row;
        }
        preview();
    });
    rows.addEventListener('focusin', function (e) { var row = e.target.closest('.sdv-cp-row'); if (row) { shown = row; preview(); } });
    rows.addEventListener('input', function () { syncJoin(); preview(); });
    card.querySelectorAll('input[name="cp_photo_mode"]').forEach(function (r) {
        r.addEventListener('change', function () { url.style.display = mode() === 'url' ? '' : 'none'; shown = null; preview(); });
    });
    url.addEventListener('input', function () { shown = null; preview(); });
    join.addEventListener('change', function () {
        var id = join.value;
        shown = null;
        rows.querySelectorAll('.sdv-cp-row').forEach(function (r) { if (r.querySelector('[name="cp_alias_id[]"]').value === id) shown = r; });
        preview();
    });

    syncJoin();
    join.value = cfg.joinAs || 'self';
    join.dispatchEvent(new Event('change'));
})();
