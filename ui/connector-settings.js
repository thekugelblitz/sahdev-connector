/* AI Models and Sahdev Cloud pages: unsaved-change warning, one submit per click, test push. */
(function () {
    'use strict';
    var dirty = false;
    document.querySelectorAll('form[data-sdv-settings]').forEach(function (form) {
        form.addEventListener('input', function () {
            dirty = true;
            var hint = form.querySelector('[data-sdv-dirty]');
            if (hint) hint.textContent = 'Unsaved changes';
        });
        form.addEventListener('submit', function (event) {
            if (form.sdvSent) { event.preventDefault(); return; }
            form.sdvSent = true;
            dirty = false;
            form.setAttribute('aria-busy', 'true');
            // The clicked button stays enabled: its name=value must be part of the POST.
            if (event.submitter) event.submitter.textContent = 'Working…';
        });
    });
    window.addEventListener('beforeunload', function (event) { if (dirty) event.preventDefault(); });

    var button = document.getElementById('btn-sdv-test-push'), status = document.getElementById('sdv-test-push-status');
    if (!button) return;
    button.addEventListener('click', function () {
        button.disabled = true;
        status.textContent = 'Sending…';
        var data = new URLSearchParams({ token: button.closest('[data-sahdev-token]').getAttribute('data-sahdev-token') });
        fetch('addonmodules.php?module=sahdevcloud&sahdev_act=ajax_handler&action=admin_test_firebase_push', {
            method: 'POST', credentials: 'same-origin', headers: { Accept: 'application/json' }, body: data
        }).then(function (r) { return r.json(); }).then(function (j) {
            status.textContent = j.message || (j.status === 'success' ? 'Sent.' : 'Push failed.');
        }).catch(function () {
            status.textContent = 'No valid answer from WHMCS. Reload the page and try again.';
        }).finally(function () { button.disabled = false; });
    });
})();
