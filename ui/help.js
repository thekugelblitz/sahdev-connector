/* Help page: tabs (with #hash links) and search over guides, FAQ and glossary. */
(function () {
    'use strict';
    var root = document.getElementById('sdvHelp');
    if (!root) return;
    var tabs = Array.prototype.slice.call(root.querySelectorAll('[role="tab"]'));
    var aliases = { kb: 'guides', changelog: 'changes', all: 'start' };
    var search = document.getElementById('sdv-help-q');
    var results = document.getElementById('sdv-help-results');

    function show(key, focus) {
        var found = false;
        tabs.forEach(function (tab) {
            var on = tab.getAttribute('data-tab') === key;
            found = found || on;
            tab.setAttribute('aria-selected', String(on));
            tab.tabIndex = on ? 0 : -1;
            document.getElementById(tab.getAttribute('aria-controls')).hidden = !on;
            if (on && focus) tab.focus();
        });
        if (found) root.setAttribute('data-tab', key);
        return found;
    }

    // #faq opens a tab; #guide-chat opens the tab holding that item and expands it.
    function openHash() {
        var hash = decodeURIComponent(location.hash.slice(1)).toLowerCase();
        if (!hash) return;
        if (show(aliases[hash] || hash)) return;
        var target = document.getElementById(hash);
        var panel = target && target.closest('[role="tabpanel"]');
        if (!panel) return;
        show(panel.id.replace('sdv-help-', ''));
        if (target.tagName === 'DETAILS') target.open = true;
        target.scrollIntoView({ block: 'center' });
    }

    tabs.forEach(function (tab, i) {
        tab.addEventListener('click', function () {
            show(tab.getAttribute('data-tab'));
            history.replaceState(null, '', '#' + tab.getAttribute('data-tab'));
        });
        tab.addEventListener('keydown', function (e) {
            var step = { ArrowRight: 1, ArrowLeft: -1 }[e.key];
            if (e.key === 'Home') step = -i;
            if (e.key === 'End') step = tabs.length - 1 - i;
            if (step === undefined) return;
            e.preventDefault();
            var next = tabs[(i + step + tabs.length) % tabs.length];
            show(next.getAttribute('data-tab'), true);
        });
    });
    window.addEventListener('hashchange', openHash);
    // A link to a tab or guide (#faq, #guide-chat) opens it on the click itself: hashchange comes a
    // moment later, after a quick reader or test has already looked.
    root.addEventListener('click', function (e) {
        var link = e.target.closest('a[href^="#"]');
        if (!link || link.getAttribute('href').length < 2) return;
        e.preventDefault();
        history.pushState(null, '', link.getAttribute('href'));
        openHash();
    });

    function filter() {
        var words = search.value.trim().toLowerCase().split(/\s+/).filter(Boolean);
        root.classList.toggle('is-searching', words.length > 0);
        var count = 0;
        root.querySelectorAll('[data-search]').forEach(function (item) {
            var text = item.textContent.toLowerCase();
            var match = words.every(function (w) { return text.indexOf(w) !== -1; });
            item.hidden = words.length > 0 && !match;
            if (item.tagName === 'DETAILS') item.open = words.length > 0 && match;
            if (words.length && match) count++;
        });
        // A FAQ group heading hides when none of its questions match.
        root.querySelectorAll('[data-group]').forEach(function (heading) {
            var el = heading.nextElementSibling, any = false;
            while (el && !el.hasAttribute('data-group')) { if (el.hasAttribute('data-search') && !el.hidden) any = true; el = el.nextElementSibling; }
            heading.hidden = words.length > 0 && !any;
        });
        results.hidden = words.length === 0;
        results.textContent = count === 0 ? 'Nothing matches "' + search.value.trim() + '". Try another word.' : count + (count === 1 ? ' result' : ' results');
    }
    search.addEventListener('input', filter);
    search.addEventListener('keydown', function (e) { if (e.key === 'Escape') { search.value = ''; filter(); } });

    openHash();
})();
