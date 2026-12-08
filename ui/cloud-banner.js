/*
 * Sahdev header banners (lib/Cloud/CloudBanner.php::box). WHMCS prints header output at the top of <body>,
 * where admin themes with a fixed top bar and sidebar cover it, so this moves every [data-sdv-banner] into
 * the page content, in order. It switches a banner to dark colours on a dark admin theme, and its
 * "Remind me later" menu posts snooze_cloud_banner (CSRF token on the banner) and hides it on success.
 * A balance banner's "Check now" posts refresh_cloud_balance and puts the answer in its place (gone when the
 * balance is fine); after Add funds opened Sahdev Cloud in a new tab, coming back to this tab checks by itself.
 */
(function () {
    'use strict';
    if (window.sahdevCloudBanner) return;
    window.sahdevCloudBanner = true;
    var HOSTS = '#contentarea, .contentarea, #content, main, .main-content, #main-body';
    var AJAX = 'addonmodules.php?module=sahdevcloud&sahdev_act=ajax_handler';
    var each = function (list, fn) { Array.prototype.forEach.call(list, fn); };

    var paint = null;
    /** [r, g, b, a] of any CSS colour (rgb, oklch, color-mix…), through a 1px canvas. */
    function rgba(colour) {
        if (!paint) {
            var c = document.createElement('canvas');
            c.width = c.height = 1;
            paint = c.getContext('2d');
        }
        paint.clearRect(0, 0, 1, 1);
        paint.fillStyle = 'rgba(0,0,0,0)';
        paint.fillStyle = colour;
        paint.fillRect(0, 0, 1, 1);
        return paint.getImageData(0, 0, 1, 1).data;
    }
    /** The first solid background behind the banner decides. */
    function onDark(el) {
        for (var n = el.parentElement; n; n = n.parentElement) {
            var p = rgba(getComputedStyle(n).backgroundColor);
            if (p[3] < 128) continue;
            return 0.2126 * p[0] + 0.7152 * p[1] + 0.0722 * p[2] < 110;
        }
        return false;
    }

    function place(banners) {
        var host = document.querySelector(HOSTS);
        if (!host) return;
        var anchor = host.firstChild;
        banners.forEach(function (b) {
            if (!host.contains(b)) host.insertBefore(b, anchor);
        });
    }

    function post(banner, fields) {
        var fd = new FormData();
        Object.keys(fields).forEach(function (k) { fd.append(k, fields[k]); });
        fd.append('token', banner.getAttribute('data-sdv-cb-token') || '');
        return fetch(AJAX, { method: 'POST', body: fd, credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (d) {
                if (!d || d.status !== 'success') throw new Error((d && d.message) || '');
                return d;
            });
    }

    function clearError(banner) {
        var old = banner.querySelector('.sdv-cb-error');
        if (old) old.remove();
    }

    function showError(banner, text) {
        var p = document.createElement('p');
        p.className = 'sdv-cb-error';
        p.setAttribute('role', 'alert');
        p.textContent = text;
        banner.appendChild(p);
    }

    function snooze(banner, item) {
        var items = banner.querySelectorAll('[data-sdv-cb-hours]');
        clearError(banner);
        each(items, function (b) { b.disabled = true; });
        post(banner, { action: 'snooze_cloud_banner', hours: item.getAttribute('data-sdv-cb-hours'), kind: banner.getAttribute('data-sdv-cb-kind') || '' })
            .then(function () { banner.remove(); })
            .catch(function (e) {
                each(items, function (b) { b.disabled = false; });
                var menu = banner.querySelector('.sdv-cb-snooze');
                if (menu) menu.removeAttribute('open');
                showError(banner, (e && e.message) || 'The reminder could not be saved. Try again.');
            });
    }

    var fundsOpened = false, lastQuiet = 0;
    /** Check now: the server asks Cloud for the balance; the banner it sends back takes this one's place, none removes it. */
    function check(banner, quiet) {
        var btn = banner.querySelector('[data-sdv-cb-check]');
        if (!btn || btn.disabled) return;
        clearError(banner);
        var label = btn.textContent;
        btn.disabled = true;
        btn.textContent = 'Checking…';
        post(banner, { action: 'refresh_cloud_balance' })
            .then(function (d) {
                var box = document.createElement('div');
                box.innerHTML = d.html || '';
                var fresh = box.querySelector('[data-sdv-banner]');
                if (!fresh) {
                    banner.remove();
                    return;
                }
                if (banner.classList.contains('on-dark')) fresh.classList.add('on-dark');
                banner.parentNode.replaceChild(fresh, banner);
                bind(fresh);
            })
            .catch(function (e) {
                btn.disabled = false;
                btn.textContent = label;
                if (!quiet) showError(banner, (e && e.message) || 'The balance could not be checked. Try again in a minute.');
            });
    }

    function recheckAfterFunds() {
        if (!fundsOpened || document.visibilityState === 'hidden' || Date.now() - lastQuiet < 10000) return; // focus and visibilitychange both fire on the way back
        lastQuiet = Date.now();
        each(document.querySelectorAll('[data-sdv-banner]'), function (b) {
            if (b.querySelector('[data-sdv-cb-check]')) check(b, true);
        });
    }

    function bind(b) {
        b.addEventListener('click', function (e) {
            if (!e.target.closest) return;
            var item = e.target.closest('[data-sdv-cb-hours]');
            if (item && !item.disabled) {
                e.preventDefault();
                snooze(b, item);
                return;
            }
            if (e.target.closest('[data-sdv-cb-check]')) {
                e.preventDefault();
                check(b, false);
                return;
            }
            // Add funds opens Sahdev Cloud in a new tab: check again when the admin comes back.
            if (e.target.closest('a[target="_blank"]') && b.querySelector('[data-sdv-cb-check]')) fundsOpened = true;
        });
    }

    function init() {
        var banners = Array.prototype.slice.call(document.querySelectorAll('[data-sdv-banner]'));
        if (!banners.length) return;
        place(banners);
        document.addEventListener('visibilitychange', recheckAfterFunds);
        window.addEventListener('focus', recheckAfterFunds);
        banners.forEach(function (b) {
            if (onDark(b)) b.classList.add('on-dark');
            bind(b);
            // Update now: confirm, then one submit only (the update takes a few seconds).
            each(b.querySelectorAll('form.sdv-cb-form'), function (f) {
                f.addEventListener('submit', function (e) {
                    var ask = f.getAttribute('data-sdv-cb-confirm');
                    var btn = f.querySelector('button[type="submit"]');
                    if ((btn && btn.disabled) || (ask && !window.confirm(ask))) {
                        e.preventDefault();
                        return;
                    }
                    if (!btn) return;
                    // A disabled button is not sent, so carry its value in a hidden field.
                    var op = document.createElement('input');
                    op.type = 'hidden';
                    op.name = btn.name;
                    op.value = btn.value;
                    f.appendChild(op);
                    btn.disabled = true;
                    btn.textContent = 'Updating…';
                });
            });
        });
        document.addEventListener('click', function (e) {
            each(document.querySelectorAll('.sdv-cb-snooze[open]'), function (d) { if (!d.contains(e.target)) d.removeAttribute('open'); });
        });
        document.addEventListener('keydown', function (e) {
            if (e.key !== 'Escape') return;
            each(document.querySelectorAll('.sdv-cb-snooze[open]'), function (d) {
                d.removeAttribute('open');
                d.querySelector('summary').focus();
            });
        });
    }

    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
    else init();
})();
