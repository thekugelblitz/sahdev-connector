/*
 * "Client memory": what Sahdev knows about one client (Context Engine 4), on the client's Summary, beside a
 * ticket and on Workspace > Client memory. Draws into every <div class="sahdev-client-memory" data-client="ID">.
 * Config: window.sahdevCloudClientMemoryConfig = {ajaxUrl, token}. Needs ajax.php: client_memory.
 */
(function ($) {
    'use strict';
    if (!$ || window.sahdevCloudClientMemoryDraw) return;

    var nextId = 0;

    function post(fields) {
        var cfg = window.sahdevCloudClientMemoryConfig || {};
        return $.ajax({url: cfg.ajaxUrl, type: 'POST', dataType: 'json', data: $.extend({action: 'client_memory', token: cfg.token || $('input[name="token"]').val()}, fields)});
    }

    function failed(r) {
        r = r && r.responseJSON ? r.responseJSON : r;
        return (r && r.status === 'error' && r.message) || 'Sahdev could not be reached. Try again.';
    }

    function amount(n, one, many) {
        return n + ' ' + (n === 1 ? one : many);
    }

    /** Says what a full profile reads and starts it when staff agree. $.Deferred: done(answer), fail(message), message '' when cancelled. */
    function askForProfile(fields, whose) {
        var out = $.Deferred();
        post($.extend({op: 'count'}, fields)).done(function (r) {
            if (!r || r.status !== 'success') return out.reject(failed(r));
            if (!r.count.requests) return out.reject('There are no tickets or chats to read yet.');
            if (!window.confirm('Sahdev reads ' + amount(r.count.conversations, 'ticket or chat', 'tickets and chats') + ' of ' + whose + ', with staff notes and account facts. The text goes to your AI model in about '
                + amount(r.count.requests, 'AI request', 'AI requests') + '.\n\nWhat it learns is saved here in WHMCS. What it learns from staff notes stays staff only. Start?')) return out.reject('');
            post($.extend({op: 'profile'}, fields)).done(function (r) { r && r.status === 'success' ? out.resolve(r) : out.reject(failed(r)); }).fail(function (x) { out.reject(failed(x)); });
        }).fail(function (x) { out.reject(failed(x)); });
        return out.promise();
    }

    /** Asks for the next part while the element is on the page. done(answer) returns the wait before the next one, or 0 to end. */
    function keepReading(el, fields, done) {
        function next(wait) {
            setTimeout(function () {
                if (!$.contains(document.documentElement, el)) return;
                post($.extend({op: 'step'}, fields)).done(function (r) {
                    if (!r || r.status !== 'success') return next(15000);
                    var wait = done(r);
                    if (wait) next(wait);
                }).fail(function () { next(15000); });
            }, wait);
        }
        next(500);
    }

    var ICONS = {style: 'fa-comment-dots', like: 'fa-thumbs-up', dislike: 'fa-thumbs-down', business: 'fa-store', person: 'fa-user-friends', habit: 'fa-history', promise: 'fa-handshake', moment: 'fa-star', note: 'fa-sticky-note',
        ticket: 'fa-ticket-alt', chat: 'fa-comments', client_ai: 'fa-robot', mood: 'fa-smile'};
    var MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
    var WORDS = {good: 'Happy', even: 'Neutral', warn: 'Unhappy', bad: 'Angry'};

    function el$(tag, cls, text) {
        var $e = $('<' + tag + '></' + tag + '>');
        if (cls) $e.addClass(cls);
        return text === undefined ? $e : $e.text(text);
    }

    function icon(name) {
        return el$('i', 'fas ' + name).attr('aria-hidden', 'true');
    }

    /** Everything that leaves this page opens in a new window. */
    function link(url, text, cls) {
        return el$('a', cls || 'sdcm-link').attr({href: url, target: '_blank', rel: 'noopener noreferrer'})
            .append(document.createTextNode(text + ' '), icon('fa-external-link-alt'), el$('span', 'sr-only', ' (opens in a new window)'));
    }

    /** "2026-10-24 12:57" as "24 Oct 2026". The server's own dates: no time zone is applied. */
    function day(at) {
        var p = String(at || '').slice(0, 10).split('-');
        return p.length === 3 ? parseInt(p[2], 10) + ' ' + MONTHS[parseInt(p[1], 10) - 1] + ' ' + p[0] : '';
    }

    function days(at, now) {
        function n(s) { var p = String(s).slice(0, 10).split('-'); return Date.UTC(p[0], p[1] - 1, p[2]) / 86400000; }
        return Math.round(n(now) - n(at));
    }

    /** "3 weeks ago", with the full date when the pointer rests on it. */
    function when(at, now) {
        var d = days(at, now);
        var text = !day(at) || isNaN(d) ? '' : d <= 0 ? 'today' : d === 1 ? 'yesterday' : d < 14 ? d + ' days ago' : d < 60 ? Math.round(d / 7) + ' weeks ago' : d < 730 ? Math.round(d / 30.4) + ' months ago' : Math.floor(d / 365) + ' years ago';
        return el$('time', 'sdcm-when', text).attr({datetime: String(at).slice(0, 10), title: day(at) + ' ' + String(at).slice(11, 16)});
    }

    /** "Client for 3 years and 2 months" */
    function age(since, now) {
        var months = Math.floor(days(since, now) / 30.44);
        if (!day(since) || isNaN(months)) return '';
        var y = Math.floor(months / 12), m = months % 12;
        return 'Client for ' + (months < 1 ? 'less than a month' : (y ? amount(y, 'year', 'years') : '') + (y && m ? ' and ' : '') + (m ? amount(m, 'month', 'months') : ''));
    }

    window.sahdevCloudClientMemoryDraw = function (el) {
        var $root = $(el);
        if ($root.data('sahdevDrawn')) return;
        $root.data('sahdevDrawn', true);
        var clientId = parseInt($root.attr('data-client'), 10);
        var full = $root.attr('data-open') === '1'; // the client's own page; without it a panel that opens on a click
        var id = 'sahdev-client-memory-' + (++nextId);
        var $panel = el$('div', 'sdcm' + (full ? ' sdcm-full' : ' sdcm-embed')).appendTo($root);
        var $body = el$('div', 'sdcm-body').attr('id', id);
        var loaded = false;
        var reading = false;
        var data = null;
        var items = {}; // conversation key => what was learned from it
        var talks = {}; // conversation key => conversation
        var ui = {open: {}, show: 'all', q: '', more: {}}; // what staff opened stays open when the page is drawn again

        if (!full) {
            el$('button', 'sdcm-toggle').attr({type: 'button', 'aria-expanded': 'false', 'aria-controls': id})
                .append(el$('span').append(icon('fa-user-clock'), document.createTextNode(' Client memory')), icon('fa-chevron-down'))
                .on('click', function () {
                    var open = $body.is(':hidden');
                    $body.toggle(open);
                    $(this).attr('aria-expanded', open ? 'true' : 'false');
                    if (open && !loaded) send({op: 'view'}, '');
                }).appendTo($panel);
            $body.hide();
        }
        $body.appendTo($panel);
        var $note = el$('p', 'sdcm-say').attr('role', 'status').appendTo($body);
        var $build = el$('div').attr('role', 'status').appendTo($body);
        var $view = el$('div').appendTo($body);
        if (full) send({op: 'view'}, '');

        function send(fields, done) {
            say('Working…', '');
            return post($.extend({client_id: clientId}, fields)).done(function (r) {
                if (!r || r.status !== 'success') return say((r && r.message) || 'That did not work. Try again.', 'sdcm-bad');
                loaded = true;
                show(r);
                say(done, 'sdcm-good');
            }).fail(function (xhr) {
                say((xhr.responseJSON && xhr.responseJSON.message) || 'Sahdev could not be reached. Try again.', 'sdcm-bad');
            });
        }

        function show(r) {
            data = r.client;
            render();
            build();
        }

        /** The full profile: progress, stopped, or when it was made. */
        function build() {
            var b = data.build || {};
            $build.empty();
            if (b.state === 'on') {
                var $b = el$('div', 'sdcm-build').appendTo($build);
                el$('p', '', 'Sahdev is reading the history: ' + b.done + ' of ' + amount(b.total, 'ticket or chat', 'tickets and chats') + '. You can leave this page, it then goes on more slowly.').appendTo($b);
                el$('div', 'sdcm-bar').append(el$('span').css('width', (b.total ? Math.min(100, Math.round(100 * b.done / b.total)) : 0) + '%')).appendTo($b);
                $b.append(button('Stop', 'fa-stop', function () { send({op: 'stop'}, 'Stopped.'); }));
                read();
            } else if (b.state === 'stopped') {
                var $s = el$('div', 'sdcm-build').appendTo($build);
                el$('p', '', 'The full profile stopped at ' + b.done + ' of ' + amount(b.total, 'ticket or chat', 'tickets and chats') + '.' + (b.error ? ' ' + b.error : '')).appendTo($s);
                if (data.on && !data.paused) $s.append(button('Continue', 'fa-play', function () { send({op: 'profile'}, 'Going on.'); }));
            }
        }

        function read() {
            if (reading) return;
            reading = true;
            keepReading(el, {client_id: clientId}, function (r) {
                var before = data.build.done;
                // Staff may be writing: the page is drawn again when the boxes are empty.
                if ($view.find('input').filter(function () { return this.value !== ''; }).length) {
                    data = r.client;
                    build();
                } else {
                    show(r);
                }
                reading = r.client.build.state === 'on';
                if (!reading) say('', '');
                return reading ? (r.client.build.done > before ? 500 : 4000) : 0;
            });
        }

        function say(text, cls) {
            $note.attr('class', 'sdcm-say ' + (cls || '')).text(text || '');
        }

        function button(label, name, onClick, cls) {
            return el$('button', 'sdcm-btn' + (cls ? ' ' + cls : '')).attr('type', 'button').append(icon(name), document.createTextNode(' ' + label)).on('click', onClick);
        }

        function card(title, name, cls) {
            return el$('section', 'sdcm-card' + (cls ? ' ' + cls : '')).append(el$('h3', 'sdcm-h').append(name ? icon(name) : null, document.createTextNode((name ? ' ' : '') + title)));
        }

        function group(kind) {
            var found = $.grep(data.groups, function (g) { return g.kind === kind; });
            return found.length ? found[0].items : [];
        }

        function profile() {
            say('Working…', '');
            askForProfile({client_id: clientId}, data.name).done(function (r) { show(r); say('Started.', 'sdcm-good'); }).fail(function (m) { say(m, 'sdcm-bad'); });
        }

        function render() {
            items = {};
            talks = {};
            $.each(data.groups, function (_, g) { $.each(g.items, function (_, it) { (items[it.key] = items[it.key] || []).push(it); }); });
            $.each(data.conversations, function (_, c) { talks[c.key] = c; });
            $view.empty();
            if (full) hero().appendTo($view);
            if (!data.on) el$('p', 'sdcm-flag', 'AI Context Engine 4 is off: this memory is kept, but nothing is learned or used now.').appendTo($view);
            if (data.paused) el$('p', 'sdcm-flag', 'Learning is paused for this client. What is known already is still used.').appendTo($view);
            flags().appendTo($view);
            el$('div', 'sdcm-two').append(answer(), mood()).appendTo($view);
            if (full) {
                stats().appendTo($view);
                el$('div', 'sdcm-half').append(owned('Products and services', 'fa-server', data.services, 'services'), owned('Domains', 'fa-globe', data.domains, 'domains')).appendTo($view);
            }
            known().appendTo($view);
            conversations().appendTo($view);
            if (full) changes().appendTo($view);
            foot().appendTo($view);
        }

        // -------------------------------------------------------------- who

        function hero() {
            var w = data.who;
            var $line = el$('p', 'sdcm-sub');
            $.each([w.company, 'Client #' + clientId, age(w.since, data.now), w.status !== 'Active' ? w.status : ''], function (_, t) {
                if (t) $line.append($line.children().length ? el$('span', 'sdcm-sep', '·') : null, el$('span', '', t));
            });
            var $act = el$('div', 'sdcm-act').append(link(w.url, 'Open in WHMCS', 'sdcm-btn'));
            if (data.on && !data.paused && !data.build.state) $act.append(button('Ask Sahdev to profile', 'fa-magic', profile, 'sdcm-main'));
            var $face = el$('span', 'sdcm-avatar sdcm-big', w.initials).attr('aria-hidden', 'true');
            // Without a Gravatar the picture removes itself and the initials stay.
            if (w.photo) el$('img').on('error', function () { $(this).remove(); }).attr({alt: '', referrerpolicy: 'no-referrer', src: w.photo}).appendTo($face);
            return el$('header', 'sdcm-hero').append($face,
                el$('div', 'sdcm-id').append(el$('h2', 'sdcm-title').append(document.createTextNode(w.name + ' '), data.type ? el$('span', 'sdcm-pill', data.type) : null), $line), $act);
        }

        /** What staff should see before anything else. */
        function flags() {
            var $f = el$('div', 'sdcm-flags');
            var late = $.grep(data.invoices, function (i) { return i.late; });
            if (late.length) {
                var $p = el$('p', 'sdcm-flag').append(icon('fa-file-invoice'), document.createTextNode(' ' + amount(late.length, 'invoice is', 'invoices are') + ' past the due date: ')).appendTo($f);
                $.each(late.slice(0, 5), function (_, i) { $p.append(link(i.url, '#' + i.id + ', ' + i.total), ' '); });
                if (late.length > 5) $p.append(link('clientsinvoices.php?userid=' + clientId, 'and ' + (late.length - 5) + ' more'));
            }
            if (data.cancelling) el$('p', 'sdcm-flag').append(icon('fa-door-open'), document.createTextNode(' Asked to cancel ' + amount(data.cancelling, 'service', 'services') + '.')).appendTo($f);
            if (data.trend === 'worse') el$('p', 'sdcm-flag').append(icon('fa-chart-line'), document.createTextNode(' The mood is getting worse over the last conversations.')).appendTo($f);
            return $f;
        }

        // -------------------------------------------------------------- how to answer

        function answer() {
            var $c = card('How to answer this client', '', 'sdcm-answer');
            var how = group('style');
            var open = group('promise');
            if (how.length) {
                list(ui.more.how ? how : how.slice(0, 6)).addClass('sdcm-lead').appendTo($c);
                if (how.length > 6) {
                    $c.append(button(ui.more.how ? 'Show fewer' : 'Show all ' + how.length, ui.more.how ? 'fa-chevron-up' : 'fa-chevron-down', function () {
                        ui.more.how = !ui.more.how;
                        var $new = answer();
                        $c.replaceWith($new);
                        $new.children('.sdcm-btn').trigger('focus');
                    }));
                }
            } else {
                el$('p', 'sdcm-sub', 'Sahdev has not seen enough yet. It learns this from tickets and chats' + (data.on && !data.paused ? ', or press Ask Sahdev to profile.' : '.')).appendTo($c);
            }
            if (open.length) $c.append(el$('h4', 'sdcm-h4').append(icon(ICONS.promise), document.createTextNode(' Promised and still open')), list(open));
            return $c;
        }

        function mood() {
            var $c = card('Mood', '', 'sdcm-mood');
            var tone = data.score < 1 ? 'none' : data.score <= 3 ? 'good' : data.score <= 5 ? 'even' : data.score <= 7 ? 'warn' : 'bad';
            var trend = {worse: 'getting worse', better: 'getting better', steady: 'steady'}[data.trend] || '';
            el$('p', 'sdcm-now').append(el$('span', 'sdcm-dot sdcm-' + tone).attr('aria-hidden', 'true'), document.createTextNode(WORDS[tone] || 'Not known yet')).appendTo($c);
            if (WORDS[tone]) el$('p', 'sdcm-sub', data.score + ' of 10, where 10 is very angry' + (trend ? '. ' + trend.charAt(0).toUpperCase() + trend.slice(1) + '.' : '.')).appendTo($c);
            var points = $.grep(data.conversations, function (c) { return c.score > 0; }).slice(0, 24).reverse();
            if (points.length > 1) chart(points).appendTo($c);
            var last = points[points.length - 1];
            if (last && last.advice) el$('p', 'sdcm-advice').append(el$('strong', '', 'Next reply: '), document.createTextNode(last.advice)).appendTo($c);
            return $c;
        }

        /** Mood of each conversation, oldest first. Every dot opens its ticket or chat. The list below holds the same in words. */
        function chart(points) {
            var $f = el$('figure', 'sdcm-chart');
            var $plot = el$('div', 'sdcm-plot').appendTo($f);
            var $tip = el$('div', 'sdcm-tip').hide();
            function x(i) { return 100 * i / (points.length - 1); }
            function y(s) { return 100 * (s - 1) / 9; }
            $plot.html('<svg viewBox="0 0 100 100" preserveAspectRatio="none" aria-hidden="true"><line x1="0" y1="33.3" x2="100" y2="33.3"></line><polyline points="' + $.map(points, function (p, i) { return x(i).toFixed(2) + ',' + y(p.score).toFixed(2); }).join(' ') + '"></polyline></svg>');
            $.each(points, function (i, p) {
                el$('a', 'sdcm-point sdcm-' + p.tone).attr({href: p.url, target: '_blank', rel: 'noopener noreferrer', 'aria-label': day(p.at) + ', ' + WORDS[p.tone] + ', ' + p.score + ' of 10: ' + (p.title || p.label) + ' (opens in a new window)'})
                    .css({left: x(i) + '%', top: y(p.score) + '%'}).append(el$('span')).on('mouseenter focus', function () {
                        $tip.empty().append(el$('strong', '', WORDS[p.tone] + ', ' + p.score + ' of 10'), el$('span', '', p.title || p.label), el$('span', 'sdcm-sub', day(p.at))).css({left: Math.max(24, Math.min(76, x(i))) + '%'}).show();
                    }).on('mouseleave blur', function () { $tip.hide(); }).appendTo($plot);
            });
            $tip.appendTo($plot);
            return $f.append(el$('figcaption', 'sdcm-axis').append(el$('span', '', day(points[0].at)), el$('span', '', 'higher is happier'), el$('span', '', day(points[points.length - 1].at))));
        }

        // -------------------------------------------------------------- numbers and what they own

        function stats() {
            var $s = el$('div', 'sdcm-stats');
            $.each(data.stats, function (_, s) {
                (s.url ? el$('a', 'sdcm-stat').attr({href: s.url, target: '_blank', rel: 'noopener noreferrer'}) : el$('div', 'sdcm-stat'))
                    .append(el$('span', 'sdcm-label', s.label + ' ').append(s.url ? icon('fa-external-link-alt') : null), el$('span', 'sdcm-value', s.value), s.url ? el$('span', 'sr-only', ' (opens in a new window)') : null).appendTo($s);
            });
            el$('button', 'sdcm-stat').attr('type', 'button').append(el$('span', 'sdcm-label', 'Tickets and chats '), el$('span', 'sdcm-value', data.tickets + ' and ' + $.grep(data.conversations, function (c) { return c.type !== 'ticket'; }).length))
                .on('click', function () {
                    var target = $view.find('.sdcm-talks')[0];
                    target.scrollIntoView({block: 'start'});
                    $(target).attr('tabindex', '-1').trigger('focus');
                }).appendTo($s);
            return $s;
        }

        function owned(title, name, rows, what) {
            var live = $.grep(rows, function (r) { return r.status === 'Active'; }).length;
            var $c = card(title, name);
            if (!rows.length) return $c.append(el$('p', 'sdcm-sub', 'None.'));
            $c.children('h3').append(el$('span', 'sdcm-count', live + ' active' + (rows.length > live ? ', ' + (rows.length - live) + ' other' : '')));
            var $l = el$('ul', 'sdcm-rows').appendTo($c);
            // Active ones first; what ended long ago waits behind the button.
            var first = Math.max(Math.min(live, 25), Math.min(rows.length, 4));
            $.each(ui.more[what] ? rows : rows.slice(0, first), function (_, r) {
                var site = /^[a-z0-9][a-z0-9.-]*\.[a-z]{2,}$/i.test(r.domain);
                var $sub = el$('div', 'sdcm-sub');
                if (what === 'services' && r.domain) $sub.append(site ? link('https://' + r.domain, r.domain, 'sdcm-link sdcm-mono') : el$('span', 'sdcm-mono', r.domain), ' ');
                if (what === 'domains' && site) $sub.append(link('https://' + r.domain, 'Visit website'), ' ');
                var facts = [r.price];
                if (r.due && /^(Active|Suspended|Pending)$/.test(r.status)) facts.push((days(r.due, data.now) > 0 ? 'was due ' : 'next due ') + day(r.due));
                if (r.expires) facts.push((days(r.expires, data.now) > 0 ? 'expired ' : 'expires ') + day(r.expires));
                if (r.renews === false && r.status === 'Active') facts.push('does not renew by itself');
                $sub.append(document.createTextNode($.grep(facts, function (f) { return !!f; }).join(', ')));
                $.each(r.addons || [], function (_, a) { $sub.append(el$('span', 'sdcm-addon', '+ ' + a.name + (a.status !== 'Active' ? ' (' + a.status.toLowerCase() + ')' : ''))); });
                el$('li').append(el$('div', 'sdcm-grow').append(link(r.url, r.name, 'sdcm-link sdcm-strong'), $sub), status(r.status)).appendTo($l);
            });
            if (rows.length > first) {
                $c.append(button(ui.more[what] ? 'Show fewer' : 'Show all ' + rows.length, ui.more[what] ? 'fa-chevron-up' : 'fa-chevron-down', function () {
                    ui.more[what] = !ui.more[what];
                    var $new = owned(title, name, rows, what);
                    $c.replaceWith($new);
                    $new.children('.sdcm-btn').trigger('focus');
                }));
            }
            return $c;
        }

        function status(text) {
            var tone = {Active: 'good', Suspended: 'bad', Pending: 'warn', Open: 'warn', 'Customer-Reply': 'warn'}[text] || 'none';
            return text ? el$('span', 'sdcm-status').append(el$('span', 'sdcm-dot sdcm-' + tone).attr('aria-hidden', 'true'), document.createTextNode(text)) : $();
        }

        // -------------------------------------------------------------- what Sahdev knows

        function known() {
            var $s = el$('div', 'sdcm-known');
            var $grid = el$('div', 'sdcm-grid');
            $.each(data.groups, function (_, g) {
                if (g.kind !== 'style' && g.kind !== 'promise') card(g.title, ICONS[g.kind]).append(list(g.items)).appendTo($grid);
            });
            return $s.append(el$('h3', 'sdcm-h sdcm-section', 'What Sahdev knows'),
                $grid.children().length ? $grid : el$('p', 'sdcm-sub', 'Nothing more yet. Sahdev adds to this after each ticket and chat.'), addForm());
        }

        function list(rows) {
            var $l = el$('ul', 'sdcm-items');
            $.each(rows, function (_, it) { item(it).appendTo($l); });
            return $l;
        }

        function item(it) {
            var $li = el$('li');
            var $text = el$('div', 'sdcm-text', it.text).appendTo($li);
            var $meta = el$('div', 'sdcm-meta').appendTo($li);
            var traceId = id + '-trace-' + it.id;
            var $trace = el$('div', 'sdcm-trace').attr('id', traceId).hide();
            if (it.staff_only) $meta.append(el$('span', 'sdcm-lock').attr('title', 'Never given to the AI that answers clients').append(icon('fa-lock'), document.createTextNode(' Staff only')));
            if (it.source.label) $meta.append(it.source.url ? link(it.source.url, it.source.label) : el$('span', '', it.source.label));
            $meta.append(when(it.at, data.now));
            if (it.by) $meta.append(el$('span', '', 'by ' + it.by));
            var $why = el$('button', 'sdcm-act-link', 'Trace').attr({type: 'button', 'aria-controls': traceId, 'aria-label': 'Trace where this comes from: ' + it.text}).on('click', function () { trace(!ui.open[it.id]); }).appendTo($meta);
            function trace(open) {
                ui.open[it.id] = open;
                $why.attr('aria-expanded', open ? 'true' : 'false');
                if (open && !$trace.children().length) fill($trace, it);
                $trace.toggle(open);
            }
            el$('button', 'sdcm-act-link', 'Edit').attr({type: 'button', 'aria-label': 'Edit: ' + it.text}).on('click', function () {
                var $input = el$('input', 'sdcm-input form-control').attr({type: 'text', maxlength: 500, 'aria-label': 'New text'}).val(it.text);
                $text.replaceWith(el$('form', 'sdcm-form').append($input, el$('button', 'sdcm-btn sdcm-main', 'Save'), el$('button', 'sdcm-btn', 'Cancel').attr('type', 'button').on('click', render)).on('submit', function (e) {
                    e.preventDefault();
                    send({op: 'edit', id: it.id, text: $input.val()}, 'Saved.');
                }));
                $meta.hide();
                $trace.hide();
                $input.trigger('focus');
            }).appendTo($meta);
            var done = it.kind === 'promise';
            el$('button', 'sdcm-act-link', done ? 'Done' : 'Remove').attr({type: 'button', 'aria-label': (done ? 'Done: ' : 'Remove: ') + it.text})
                .on('click', function () { send({op: 'remove', id: it.id}, done ? 'Marked as done.' : 'Removed. Sahdev will not learn it again.'); }).appendTo($meta);
            trace(!!ui.open[it.id]);
            return $li.append($trace);
        }

        /** Where an item comes from: when, which conversation, what it said before, what else came from there. */
        function fill($t, it) {
            var c = talks[it.key];
            var $steps = el$('ol', 'sdcm-steps').appendTo($t);
            function step(title, more) { return el$('li').append(el$('strong', '', title), more).appendTo($steps); }
            $.each((data.was[it.id] || []).slice().reverse(), function (_, w) { step(day(w.at) + ', it said', el$('span', 'sdcm-was', w.text)); });
            step((it.by ? 'Written by ' + it.by : 'Learned') + ' on ' + day(it.first || it.at), c
                ? el$('span').append(document.createTextNode('from '), link(c.url, c.label + (c.title ? ', ' + c.title : '')), c.gist ? el$('span', 'sdcm-gist', c.gist) : null)
                : el$('span', '', it.source.label ? 'from: ' + it.source.label : ''));
            if (it.seen > 1) step('Seen ' + it.seen + ' times', el$('span', '', 'last on ' + day(it.at)));
            var other = $.grep(items[it.key] || [], function (o) { return o.id !== it.id; });
            if (c && other.length) step('Also learned there', el$('span', '', $.map(other, function (o) { return o.text; }).join(' · ')));
            step(it.staff_only ? 'Only staff see this' : 'Sahdev may use this in replies', el$('span', '', it.staff_only ? 'It is never given to the AI that answers clients.' : 'It never quotes it to the client.'));
        }

        function addForm() {
            var $kind = el$('select', 'sdcm-input form-control').attr('aria-label', 'Kind of note');
            el$('option', '', data.kinds.note + ' (staff only)').val('note').appendTo($kind);
            $.each(data.kinds, function (k, label) { if ($.inArray(k, data.safe) >= 0) el$('option', '', label).val(k).appendTo($kind); });
            var $input = el$('input', 'sdcm-input form-control sdcm-grow').attr({type: 'text', maxlength: 500, 'aria-label': 'Note', placeholder: 'Add a note, for example: prefers a call before big changes'});
            var $hint = el$('p', 'sdcm-sub');
            function hint() { $hint.text($kind.val() === 'note' ? 'Only staff see this.' : 'Sahdev may use this when it answers the client.'); }
            $kind.on('change', hint);
            hint();
            return el$('div', 'sdcm-add').append(el$('form', 'sdcm-form').append($kind, $input, el$('button', 'sdcm-btn', 'Add note')).on('submit', function (e) {
                e.preventDefault();
                send({op: 'add', kind: $kind.val(), text: $input.val()}, 'Added.');
            }), $hint);
        }

        // -------------------------------------------------------------- tickets and chats

        function conversations() {
            var $c = card('Tickets and chats', '', 'sdcm-talks');
            var all = data.conversations;
            if (!all.length) return $c.append(el$('p', 'sdcm-sub', 'None yet.'));
            var $rows = el$('ul', 'sdcm-rows');
            var $more = el$('div');
            if (full) {
                var $bar = el$('div', 'sdcm-tools').appendTo($c);
                var $set = el$('div', 'sdcm-seg').attr({role: 'group', 'aria-label': 'Which conversations'}).appendTo($bar);
                $.each([['all', 'All'], ['ticket', 'Tickets'], ['chat', 'Chats'], ['unhappy', 'Unhappy']], function (_, f) {
                    var n = $.grep(all, function (c) { return fits(c, f[0]); }).length;
                    if (!n) return;
                    el$('button', '', f[1] + ' ' + n).attr({type: 'button', 'aria-pressed': ui.show === f[0] ? 'true' : 'false'}).on('click', function () {
                        ui.show = f[0];
                        ui.more.talks = 0;
                        $set.children().attr('aria-pressed', 'false');
                        $(this).attr('aria-pressed', 'true');
                        fillRows();
                    }).appendTo($set);
                });
                el$('input', 'sdcm-input form-control').attr({type: 'search', 'aria-label': 'Search these conversations', placeholder: 'Search title or summary'}).val(ui.q).on('input', function () { ui.q = this.value; ui.more.talks = 0; fillRows(); }).appendTo($bar);
            }
            if (data.on && !data.paused && !data.build.state && !$.grep(all, function (c) { return !!c.gist; }).length) {
                el$('p', 'sdcm-sub', 'No short summaries yet. New conversations get one by themselves; Ask Sahdev to profile writes them for the old ones.').appendTo($c);
            }
            fillRows();
            return $c.append($rows, $more);

            function fits(c, f) {
                return f === 'all' || (f === 'ticket' && c.type === 'ticket') || (f === 'chat' && c.type !== 'ticket') || (f === 'unhappy' && c.score >= 6);
            }

            function fillRows() {
                var q = ui.q.toLowerCase();
                var found = $.grep(all, function (c) { return fits(c, ui.show) && (!q || [c.title, c.label, c.gist, c.note].join(' ').toLowerCase().indexOf(q) >= 0); });
                var n = full ? 12 + (ui.more.talks || 0) : 4;
                $rows.empty();
                $more.empty();
                $.each(found.slice(0, n), function (_, c) { talk(c).appendTo($rows); });
                if (!found.length) el$('li', 'sdcm-sub', 'Nothing matches.').appendTo($rows);
                if (!full) $more.append(link('addonmodules.php?module=sahdevcloud&action=client_memory&client=' + clientId, 'Open the whole page', 'sdcm-btn'));
                else if (found.length > n) $more.append(button('Show ' + Math.min(20, found.length - n) + ' more of ' + (found.length - n), 'fa-chevron-down', function () { ui.more.talks = (ui.more.talks || 0) + 20; fillRows(); $rows.children().eq(n).find('a').first().trigger('focus'); }));
            }
        }

        function talk(c) {
            var got = items[c.key] || [];
            var $li = el$('li', 'sdcm-talk');
            var $main = el$('div', 'sdcm-grow').append(link(c.url, c.title || c.label, 'sdcm-link sdcm-strong')).appendTo($li);
            if (c.gist) $main.append(el$('p', 'sdcm-gist', c.gist));
            var $meta = el$('div', 'sdcm-meta').append(c.title ? el$('span', '', c.label) : null, when(c.at, data.now)).appendTo($main);
            if (c.score) $meta.append(el$('span').append(el$('span', 'sdcm-dot sdcm-' + c.tone).attr('aria-hidden', 'true'), document.createTextNode(WORDS[c.tone])));
            $li.prepend(el$('span', 'sdcm-type').append(icon(ICONS[c.type]))).append(status(c.status));
            if (got.length || c.note || c.advice) {
                var key = 'talk ' + c.key;
                var $t = el$('div', 'sdcm-trace').attr('id', id + '-' + c.key.replace(':', '-')).hide();
                var $b = el$('button', 'sdcm-act-link', got.length ? 'Learned ' + amount(got.length, 'thing', 'things') : 'Details').attr({type: 'button', 'aria-controls': $t.attr('id')}).on('click', function () { open(!ui.open[key]); }).appendTo($meta);
                if (got.length) $t.append(el$('strong', '', 'What Sahdev learned here'), el$('ul').append($.map(got, function (it) { return el$('li', '', it.text)[0]; })));
                if (c.advice) $t.append(el$('strong', '', 'Tone for the next reply'), el$('p', '', c.advice));
                if (c.note) $t.append(el$('strong', '', 'Note'), el$('p', 'sdcm-note', c.note));
                $main.append($t);
                open(!!ui.open[key]);
            }
            return $li;

            function open(on) {
                ui.open[key] = on;
                $b.attr('aria-expanded', on ? 'true' : 'false');
                $t.toggle(on);
            }
        }

        // -------------------------------------------------------------- history of the memory

        function changes() {
            var rows = $.grep(data.timeline, function (e) { return e.kind !== 'conversation'; });
            var $d = el$('details', 'sdcm-card sdcm-changes').prop('open', !!ui.more.changes).on('toggle', function () { ui.more.changes = this.open; })
                .append(el$('summary', 'sdcm-h', 'How this memory grew ').append(el$('span', 'sdcm-count', String(rows.length))));
            var month = '';
            var $l = null;
            $.each(rows, function (_, e) {
                var m = day(e.at).replace(/^\d+ /, '');
                if (m !== month) {
                    month = m;
                    $d.append(el$('h4', 'sdcm-h4', m));
                    $l = el$('ul', 'sdcm-line').appendTo($d);
                }
                el$('li').append(el$('span', 'sdcm-type').append(icon(ICONS[e.kind] || 'fa-circle')), el$('div', 'sdcm-grow').append(document.createTextNode(e.what),
                    el$('div', 'sdcm-meta').append(el$('span', '', day(e.at)), e.source.label ? (e.source.url ? link(e.source.url, e.source.label) : el$('span', '', e.source.label)) : null))).appendTo($l);
            });
            return $d;
        }

        function foot() {
            var b = data.build || {};
            var $f = el$('div', 'sdcm-foot');
            if (!full && data.on && !data.paused && !b.state) $f.append(button('Ask Sahdev to profile', 'fa-magic', profile));
            $f.append(button('Refresh', 'fa-sync', function () { send({op: 'refresh'}, 'Up to date.'); }));
            $f.append(button(data.paused ? 'Start learning again' : 'Pause learning', data.paused ? 'fa-play' : 'fa-pause', function () {
                send({op: 'pause', paused: data.paused ? 0 : 1}, data.paused ? 'Sahdev learns about this client again.' : 'Paused.');
            }));
            $f.append(button('Export', 'fa-download', exportFile));
            $f.append(button('Forget this client', 'fa-trash', function () {
                if (window.confirm('Delete everything Sahdev learned about ' + data.name + ', staff notes included? This cannot be undone.\n\nTickets and chats stay in WHMCS. Sahdev starts again with new conversations.')) {
                    send({op: 'forget'}, 'Forgotten.');
                }
            }, 'sdcm-danger'));
            if (!b.state && b.at) $f.append(el$('span', 'sdcm-sub', 'Full profile made ' + day(b.at) + (b.by ? ', asked by ' + b.by : '') + '.'));
            return $f;
        }

        function exportFile() {
            var url = URL.createObjectURL(new Blob([JSON.stringify(data, null, 2)], {type: 'application/json'}));
            var a = document.createElement('a');
            a.href = url;
            a.download = 'sahdev-client-memory-' + clientId + '.json';
            document.body.appendChild(a);
            a.click();
            a.remove();
            setTimeout(function () { URL.revokeObjectURL(url); }, 1000);
        }
    };

    /** The page with all clients: profile the ticked ones, and what is being read now. */
    function drawProfiles(el) {
        var $el = $(el).css('margin-bottom', '10px');
        var $now = $('<p role="status" style="margin:6px 0 0;"></p>');
        var $stop = $('<button type="button" class="btn btn-default btn-sm" style="margin-left:6px;">Stop all</button>').hide();
        var reading = false;

        $('.sahdev-client-pick-all').on('change', function () { $('.sahdev-client-pick').prop('checked', this.checked); });
        $('<button type="button" class="btn btn-default btn-sm">Ask Sahdev to profile the ticked clients</button>').on('click', function () {
            var ids = $('.sahdev-client-pick:checked').map(function () { return this.value; }).get();
            if (!ids.length) return $now.text('Tick one or more clients first.');
            $now.text('Working…');
            askForProfile({ids: ids}, amount(ids.length, 'client', 'clients')).done(show).fail(function (m) { $now.text(m); });
        }).appendTo($el);
        $stop.on('click', function () { post({op: 'stop'}).done(show); }).appendTo($el);
        $now.appendTo($el);

        function show(r) {
            var q = (r && r.queue) || {left: 0};
            $stop.toggle(q.left > 0);
            $now.text(q.left > 0 ? 'Sahdev is reading ' + q.name + ': ' + q.done + ' of ' + amount(q.total, 'ticket or chat', 'tickets and chats') + '. '
                + (q.left > 1 ? amount(q.left - 1, 'more client waits. ', 'more clients wait. ') : '') + 'You can leave this page, it then goes on more slowly.' : (reading ? 'Finished or stopped. Open a client to see the result.' : ''));
            if (q.left > 0 && !reading) {
                reading = true;
                keepReading(el, {}, function (r) { show(r); reading = r.queue.left > 0; return reading ? 1500 : 0; });
            }
        }
        post({op: 'queue'}).done(show);
    }

    $(function () {
        $('.sahdev-client-memory').each(function () { window.sahdevCloudClientMemoryDraw(this); });
        $('.sahdev-client-profiles').each(function () { drawProfiles(this); });
    });
})(window.jQuery);
