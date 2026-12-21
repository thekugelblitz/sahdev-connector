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

    window.sahdevCloudClientMemoryDraw = function (el) {
        var $root = $(el);
        if ($root.data('sahdevDrawn')) return;
        $root.data('sahdevDrawn', true);
        var clientId = parseInt($root.attr('data-client'), 10);
        var bodyId = 'sahdev-client-memory-' + (++nextId);

        var $panel = $('<div class="panel panel-default" style="margin:10px 0;"></div>').appendTo($root);
        var $head = $('<button type="button" class="panel-heading" aria-expanded="false" style="display:flex;justify-content:space-between;align-items:center;width:100%;border:0;text-align:left;cursor:pointer;"></button>')
            .attr('aria-controls', bodyId)
            .append('<span class="panel-title" style="margin:0;font-size:14px;font-weight:700;"><i class="fas fa-user-clock" aria-hidden="true" style="margin-right:6px;"></i>Client memory</span>')
            .append('<i class="fas fa-chevron-down" aria-hidden="true" style="font-size:12px;"></i>')
            .appendTo($panel);
        var $body = $('<div class="panel-body" style="padding:14px;display:none;"></div>').attr('id', bodyId).appendTo($panel);
        var $note = $('<p role="status" style="min-height:1em;margin:0 0 6px;"></p>').appendTo($body);
        var $build = $('<div role="status"></div>').appendTo($body);
        var $view = $('<div></div>').appendTo($body);
        var loaded = false;
        var reading = false;
        var data = null;

        $head.on('click', function () { toggle($body.is(':hidden')); });
        if ($root.attr('data-open') === '1') toggle(true);

        function toggle(open) {
            $body.toggle(open);
            $head.attr('aria-expanded', open ? 'true' : 'false');
            if (open && !loaded) send({op: 'view'}, '');
        }

        function send(fields, done) {
            say('Working…', '');
            return post($.extend({client_id: clientId}, fields)).done(function (r) {
                if (!r || r.status !== 'success') return say((r && r.message) || 'That did not work. Try again.', 'text-danger');
                loaded = true;
                show(r);
                say(done, 'text-success');
            }).fail(function (xhr) {
                say((xhr.responseJSON && xhr.responseJSON.message) || 'Sahdev could not be reached. Try again.', 'text-danger');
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
                $('<p></p>').text('Sahdev is reading the history: ' + b.done + ' of ' + amount(b.total, 'ticket or chat', 'tickets and chats') + '. You can leave this page, it then goes on more slowly.').appendTo($build);
                $build.append(button('Stop', 'fa-stop', function () { send({op: 'stop'}, 'Stopped.'); }));
                read();
            } else if (b.state === 'stopped') {
                $('<p class="text-warning"></p>').text('The full profile stopped at ' + b.done + ' of ' + amount(b.total, 'ticket or chat', 'tickets and chats') + '.' + (b.error ? ' ' + b.error : '')).appendTo($build);
                if (data.on && !data.paused) $build.append(button('Continue', 'fa-play', function () { send({op: 'profile'}, 'Going on.'); }));
            } else if (b.at) {
                $('<p class="text-muted" style="font-size:12px;"></p>').text('Full profile made ' + b.at + (b.by ? ', asked by ' + b.by : '') + '.').appendTo($build);
            }
        }

        function read() {
            if (reading) return;
            reading = true;
            keepReading(el, {client_id: clientId}, function (r) {
                var before = data.build.done;
                // Staff may be writing a note: the items wait until the box is empty.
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
            $note.attr('class', cls || 'text-muted').text(text || '');
        }

        function button(label, icon, onClick) {
            return $('<button type="button" class="btn btn-xs btn-default" style="margin:0 6px 6px 0;"></button>')
                .append($('<i aria-hidden="true"></i>').addClass('fas ' + icon), ' ', document.createTextNode(label)).on('click', onClick);
        }

        function title(text) {
            return $('<h5 style="font-weight:700;margin:14px 0 6px;"></h5>').text(text);
        }

        function source(s) {
            if (!s || !s.label) return $();
            return s.url ? $('<a></a>').attr('href', s.url).text(s.label) : $('<span></span>').text(s.label);
        }

        function render() {
            $view.empty();
            if (!data.on) {
                $('<p class="text-muted"></p>').text('AI Context Engine 4 is off: this memory is kept, but nothing is learned or used now.').appendTo($view);
            }
            if (data.paused) {
                $('<p class="text-warning"></p>').text('Learning is paused for this client. What is known already is still used.').appendTo($view);
            }
            var $top = $('<p style="font-size:14px;"></p>').appendTo($view);
            if (data.type) $top.append($('<span class="label label-default" style="margin-right:8px;"></span>').text(data.type));
            $top.append(document.createTextNode('Mood: ' + data.mood));

            var $facts = $('<dl style="display:grid;grid-template-columns:repeat(auto-fill,minmax(210px,1fr));gap:8px 16px;margin:0;"></dl>').appendTo($view);
            $.each(data.facts, function (_, f) {
                $('<div></div>').append($('<dt class="text-muted" style="font-weight:400;font-size:12px;"></dt>').text(f[0]), $('<dd style="margin:0;"></dd>').text(f[1])).appendTo($facts);
            });

            if (!data.groups.length) {
                title('What Sahdev learned').appendTo($view);
                $('<p class="text-muted"></p>').text('Nothing yet. Sahdev adds to this after each ticket and chat, or you can write the first note.').appendTo($view);
            }
            $.each(data.groups, function (_, g) {
                title(g.title).appendTo($view);
                var $list = $('<ul class="list-unstyled" style="margin:0;"></ul>').appendTo($view);
                $.each(g.items, function (_, it) { $list.append(item(it)); });
            });

            addForm().appendTo($view);
            timeline().appendTo($view);

            var $foot = $('<div style="margin-top:14px;"></div>').appendTo($view);
            if (data.on && !data.paused && !data.build.state) {
                $foot.append(button('Ask Sahdev to profile', 'fa-magic', function () {
                    say('Working…', '');
                    askForProfile({client_id: clientId}, data.name).done(function (r) { show(r); say('Started.', 'text-success'); }).fail(function (m) { say(m, 'text-danger'); });
                }));
            }
            $foot.append(button('Refresh', 'fa-sync', function () { send({op: 'refresh'}, 'Up to date.'); }));
            $foot.append(button(data.paused ? 'Start learning again' : 'Pause learning', data.paused ? 'fa-play' : 'fa-pause', function () {
                send({op: 'pause', paused: data.paused ? 0 : 1}, data.paused ? 'Sahdev learns about this client again.' : 'Paused.');
            }));
            $foot.append(button('Export', 'fa-download', exportFile));
            $foot.append(button('Forget this client', 'fa-trash', function () {
                if (window.confirm('Delete everything Sahdev learned about ' + data.name + ', staff notes included? This cannot be undone.\n\nTickets and chats stay in WHMCS. Sahdev starts again with new conversations.')) {
                    send({op: 'forget'}, 'Forgotten.');
                }
            }));
        }

        function item(it) {
            var $li = $('<li style="margin-bottom:8px;"></li>');
            var $text = $('<span></span>').text(it.text).appendTo($li);
            if (it.staff_only) $li.append(' ', $('<span class="label label-default" title="Never given to the AI that answers clients"></span>').text('Staff only'));
            var $meta = $('<div class="text-muted" style="font-size:12px;"></div>').appendTo($li);
            $meta.append(document.createTextNode(it.at + (it.seen > 1 ? ', seen ' + it.seen + ' times' : '') + (it.by ? ', by ' + it.by : '') + ' '), source(it.source), ' ');
            $('<button type="button" class="btn btn-link btn-xs"></button>').text('Edit').attr('aria-label', 'Edit: ' + it.text).on('click', function () {
                var $input = $('<input type="text" class="form-control" maxlength="500" aria-label="New text">').val(it.text);
                var $form = $('<form style="display:flex;gap:6px;max-width:700px;"></form>').append($input, '<button class="btn btn-primary btn-sm">Save</button>',
                    $('<button type="button" class="btn btn-default btn-sm">Cancel</button>').on('click', render)).on('submit', function (e) {
                    e.preventDefault();
                    send({op: 'edit', id: it.id, text: $input.val()}, 'Saved.');
                });
                $text.replaceWith($form);
                $meta.hide();
                $input.trigger('focus');
            }).appendTo($meta);
            $('<button type="button" class="btn btn-link btn-xs"></button>').text(it.kind === 'promise' ? 'Done' : 'Remove')
                .attr('aria-label', (it.kind === 'promise' ? 'Done: ' : 'Remove: ') + it.text)
                .on('click', function () { send({op: 'remove', id: it.id}, it.kind === 'promise' ? 'Marked as done.' : 'Removed. Sahdev will not learn it again.'); }).appendTo($meta);
            return $li;
        }

        function addForm() {
            var $kind = $('<select class="form-control" style="flex:0 1 210px;" aria-label="Kind of note"></select>');
            $('<option value="note"></option>').text(data.kinds.note + ' (staff only)').appendTo($kind);
            $.each(data.kinds, function (k, label) { if ($.inArray(k, data.safe) >= 0) $('<option></option>').val(k).text(label).appendTo($kind); });
            var $input = $('<input type="text" class="form-control" style="flex:1 1 260px;" maxlength="500" aria-label="Note" placeholder="For example: prefers a call before big changes">');
            var $hint = $('<p class="text-muted" style="font-size:12px;margin:4px 0 0;"></p>');
            function hint() {
                $hint.text($kind.val() === 'note' ? 'Only staff see this.' : 'Sahdev may use this when it answers the client.');
            }
            $kind.on('change', hint);
            hint();
            return $('<div></div>').append(title('Add a note'), $('<form style="display:flex;flex-wrap:wrap;gap:6px;max-width:760px;"></form>')
                .append($kind, $input, '<button class="btn btn-default">Add</button>').on('submit', function (e) {
                    e.preventDefault();
                    send({op: 'add', kind: $kind.val(), text: $input.val()}, 'Added.');
                }), $hint);
        }

        function timeline() {
            var $d = $('<details style="margin-top:14px;"></details>').append($('<summary style="font-weight:700;cursor:pointer;"></summary>').text('Timeline (' + data.timeline.length + ')'));
            var $list = $('<ul class="list-unstyled" style="margin:8px 0 0;max-height:360px;overflow:auto;"></ul>').appendTo($d);
            $.each(data.timeline, function (_, e) {
                $('<li style="margin-bottom:6px;font-size:12px;"></li>').append($('<span class="text-muted"></span>').text(e.at + ' '), document.createTextNode(e.what + ' '), source(e.source)).appendTo($list);
            });
            return $d;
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
