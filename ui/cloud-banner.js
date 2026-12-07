/*
 * Sahdev header banners (lib/Cloud/CloudBanner.php::box). WHMCS prints header output at the top of <body>,
 * where admin themes with a fixed top bar and sidebar cover it, so this moves every [data-sdv-banner] into
 * the page content, in order. It switches a banner to dark colours on a dark admin theme, and its
 * "Remind me later" menu posts snooze_cloud_banner (CSRF token on the banner) and hides it on success.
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

    function snooze(banner, item) {
        var items = banner.querySelectorAll('[data-sdv-cb-hours]');
        var old = banner.querySelector('.sdv-cb-error');
        if (old) old.remove();
        each(items, function (b) { b.disabled = true; });
        var fd = new FormData();
        fd.append('action', 'snooze_cloud_banner');
        fd.append('hours', item.getAttribute('data-sdv-cb-hours'));
        fd.append('token', banner.getAttribute('data-sdv-cb-token') || '');
        fd.append('kind', banner.getAttribute('data-sdv-cb-kind') || '');
        fetch(AJAX, { method: 'POST', body: fd, credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (d) {
                if (!d || d.status !== 'success') throw new Error((d && d.message) || '');
                banner.remove();
            })
            .catch(function (e) {
                each(items, function (b) { b.disabled = false; });
                var menu = banner.querySelector('.sdv-cb-snooze');
                if (menu) menu.removeAttribute('open');
                var p = document.createElement('p');
                p.className = 'sdv-cb-error';
                p.setAttribute('role', 'alert');
                p.textContent = (e && e.message) || 'The reminder could not be saved. Try again.';
                banner.appendChild(p);
            });
    }

    function init() {
        var banners = Array.prototype.slice.call(document.querySelectorAll('[data-sdv-banner]'));
        if (!banners.length) return;
        place(banners);
        banners.forEach(function (b) {
            if (onDark(b)) b.classList.add('on-dark');
            b.addEventListener('click', function (e) {
                var item = e.target.closest ? e.target.closest('[data-sdv-cb-hours]') : null;
                if (!item || item.disabled) return;
                e.preventDefault();
                snooze(b, item);
            });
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
