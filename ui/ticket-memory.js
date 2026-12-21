/*
 * "What Sahdev remembers": Context Engine 2 customer memory for this ticket, as the AI gets it.
 * Config: window.sahdevCloudTicketMemoryConfig = {ticketId, ajaxUrl}. Needs ajax.php: ticket_memory.
 */
(function ($) {
    'use strict';
    var cfg = window.sahdevCloudTicketMemoryConfig;
    if (!$ || !cfg || window.sahdevCloudTicketMemoryLoaded) return;
    window.sahdevCloudTicketMemoryLoaded = true;

    $(function () {
        var $anchor = $('#sahdev-history-outer');
        if (!$anchor.length) $anchor = $('#sahdev-ai-panel');
        if (!$anchor.length) return;

        var $outer = $('<div id="sahdev-memory-outer" class="sahdev-ui" style="margin-top:15px;"></div>');
        $.each($anchor[0].attributes, function (_, a) {
            if (/^data-sdv-/.test(a.name)) $outer.attr(a.name, a.value); // same theme as the panel above
        });
        var $panel = $('<div class="panel panel-default"></div>').appendTo($outer);
        var $head = $('<button type="button" class="panel-heading" aria-expanded="false" aria-controls="sahdev-memory-body" style="display:flex;justify-content:space-between;align-items:center;width:100%;border:0;text-align:left;cursor:pointer;"></button>')
            .append('<span class="panel-title" style="margin:0;font-size:14px;font-weight:700;"><i class="fas fa-history" aria-hidden="true" style="margin-right:6px;"></i>What Sahdev remembers</span>')
            .append('<i class="fas fa-chevron-down" aria-hidden="true" style="font-size:12px;"></i>');
        var $body = $('<div class="panel-body" id="sahdev-memory-body" style="padding:14px;display:none;"></div>');
        $panel.append($head, $body);
        $anchor.after($outer);

        var loaded = false;
        $head.on('click', function () {
            var open = $body.is(':hidden');
            $body.slideToggle(150);
            $head.attr('aria-expanded', open ? 'true' : 'false');
            if (open && !loaded) load();
        });

        function load() {
            $body.empty().append($('<p class="text-muted" role="status"></p>').text('Loading…'));
            $.ajax({
                url: cfg.ajaxUrl, type: 'POST', dataType: 'json',
                data: {action: 'ticket_memory', ticket_id: cfg.ticketId, token: $('input[name="token"]').val()}
            }).done(function (r) {
                if (!r || r.status !== 'success' || !r.memory) return fail(r && r.message);
                loaded = true;
                render(r.memory);
            }).fail(function (xhr) {
                fail(xhr.responseJSON && xhr.responseJSON.message);
            });
        }

        function refreshButton() {
            return $('<button type="button" class="btn btn-xs btn-default"><i class="fas fa-sync" aria-hidden="true"></i> Refresh</button>').on('click', load);
        }

        function fail(message) {
            $body.empty()
                .append($('<p class="text-danger" role="alert"></p>').text(message || 'Sahdev could not load its memory. Try again.'))
                .append(refreshButton());
        }

        function render(m) {
            $body.empty();
            if (m.engine !== 'v2') {
                $('<p class="text-muted"></p>').text('Customer memory is part of Context Engine 2. Turn it on in Sahdev Cloud: Settings > Privacy & AI context > Context Engine.').appendTo($body);
                return;
            }
            var whose = m.scope === 'contact' ? 'this person\'s' : 'this client account\'s';
            $('<p class="text-muted" style="font-size:12px;"></p>')
                .text('What the AI reads about ' + whose + ' conversations of the last ' + m.days + ' days. Memory is deleted after ' + m.keep_days + ' days.')
                .appendTo($body);
            if (m['this']) section('This ticket', [m['this']], '');
            section('Other tickets and chats', m.items || [], 'Nothing else in this time.');
            $body.append(refreshButton());
            if (m.client_id && window.sahdevCloudClientMemoryDraw) {
                var $client = $('<div class="sahdev-client-memory" style="margin-top:12px;"></div>').attr('data-client', m.client_id).appendTo($body);
                window.sahdevCloudClientMemoryDraw($client[0]);
            }
        }

        function section(title, items, empty) {
            $('<h5 style="font-weight:700;margin:10px 0 6px;"></h5>').text(title).appendTo($body);
            if (!items.length) {
                $('<p class="text-muted"></p>').text(empty).appendTo($body);
                return;
            }
            var $list = $('<ul class="list-unstyled" style="margin:0;"></ul>').appendTo($body);
            items.forEach(function (it) {
                var $item = $('<li style="margin-bottom:10px;"></li>').appendTo($list);
                var $label = $('<div style="font-weight:600;"></div>').text(it.label).appendTo($item);
                if (it.linked) $label.append(' ', $('<span class="label label-info"></span>').text('Became this ticket'));
                $label.append(' ', $('<span class="label label-default"></span>').text(it.ai ? 'AI summary' : 'Digest, no AI'));
                $('<div style="white-space:pre-wrap;font-size:12px;"></div>').text(it.text).appendTo($item);
            });
        }
    });
})(window.jQuery);
