/**
 * Incident Center: "Poll servers now" without a page load.
 *
 * The button carries the ids of the watched servers. One server is checked per request (ajax action
 * incident_poll_server), so the page stays usable, no request runs long, and the button says how far it is.
 * When all are done, the Incident Center part of the page is drawn again from a fresh copy.
 * Without this script, or when the first request is refused, the button posts the form as before.
 */
(function () {
    'use strict';
    var URL = 'addonmodules.php?module=sahdevcloud&sahdev_act=ajax_handler';

    function notice(root, text, bad) {
        var n = document.createElement('div');
        n.className = 'ic-notice ' + (bad ? 'is-bad' : 'is-ok');
        n.setAttribute('role', 'status');
        n.innerHTML = '<i class="fas ' + (bad ? 'fa-exclamation-triangle' : 'fa-check-circle') + '" aria-hidden="true"></i><span></span>';
        n.lastChild.textContent = text;
        var head = root.querySelector('.ic-head');
        root.insertBefore(n, head ? head.nextSibling : root.firstChild);
    }

    // Someone writing in a form on the page keeps their text: the page is not drawn again under them.
    function typing(root) {
        var a = document.activeElement;
        return !!(a && root.contains(a) && /^(INPUT|TEXTAREA|SELECT)$/.test(a.tagName) && a.type !== 'submit' && a.type !== 'checkbox');
    }

    function redraw(text, bad) {
        var root = document.querySelector('.sdv-ic');
        if (!root) { return; }
        var asIs = function () {
            notice(root, text + ' Reload the page to see the result.', bad);
        };
        if (typing(root)) { asIs(); return; }
        fetch(location.href, { credentials: 'same-origin' }).then(function (r) { return r.text(); }).then(function (html) {
            var fresh = new DOMParser().parseFromString(html, 'text/html').querySelector('.sdv-ic');
            if (!fresh || typing(root)) { asIs(); return; }
            root.innerHTML = fresh.innerHTML;
            notice(root, text, bad);
        }).catch(asIs);
    }

    document.addEventListener('submit', function (e) {
        var b = e.submitter;
        var list = b && b.name === 'trigger_server_poll' ? (b.getAttribute('data-sdv-poll') || '') : '';
        if (!list || !window.fetch || !window.DOMParser) { return; }
        e.preventDefault();
        var form = e.target, ids = list.split(','), total = ids.length, done = 0, failed = 0, label = b.innerHTML;
        b.disabled = true;
        b.setAttribute('aria-busy', 'true');

        var asBefore = function () {
            // Refused (no permission for the background way): post the form as the button always did.
            var h = document.createElement('input');
            h.type = 'hidden'; h.name = 'trigger_server_poll'; h.value = '1';
            form.appendChild(h);
            form.submit();
        };
        var next = function () {
            if (!ids.length) {
                b.innerHTML = label; b.disabled = false; b.removeAttribute('aria-busy');
                redraw('Checked ' + (total - failed) + ' of ' + total + ' server' + (total === 1 ? '' : 's') + '.'
                    + (failed ? ' ' + failed + ' could not be checked: see the Servers tab.' : ''), failed > 0);
                return;
            }
            b.innerHTML = '<i class="fas fa-sync-alt fa-spin" aria-hidden="true"></i> Checking ' + (done + 1) + ' of ' + total + '…';
            var fd = new FormData();
            fd.append('action', 'incident_poll_server');
            fd.append('token', b.getAttribute('data-sdv-token') || '');
            fd.append('server_id', ids.shift());
            fetch(URL, { method: 'POST', body: fd, credentials: 'same-origin' }).then(function (r) {
                if (r.status === 403 && done === 0) { throw 'refused'; }
                return r.json();
            }).then(function (r) {
                if (!r || r.status !== 'success') { failed++; }
            }, function (err) {
                if (err === 'refused') { throw err; }
                failed++;
            }).then(function () { done++; next(); }, asBefore);
        };
        next();
    });
})();
