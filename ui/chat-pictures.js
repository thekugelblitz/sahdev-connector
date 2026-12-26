/* 6.10.88: pictures in the live chat, for the visitor's widget and the staff console. The page only makes a picture
   smaller; the server checks every picture again and draws it anew (lib/ChatImages.php). Plain ES5 and its own
   colours: the widget runs on customers' sites, in every widget style. */
(function () {
    if (window.SahdevChatPictures) return;
    var TYPES = ['image/png', 'image/jpeg', 'image/webp', 'image/gif'], MAX = 3, SIDE = 1280;
    function el(tag, cls, text) {
        var n = document.createElement(tag);
        if (cls) n.className = cls;
        if (text) n.textContent = text;
        return n;
    }
    function style() {
        if (document.getElementById('sdv-chat-pics-css')) return;
        var s = el('style');
        s.id = 'sdv-chat-pics-css';
        s.textContent = '.sdv-chat-tray{display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin:0 0 8px}'
            + '.sdv-chat-tray[hidden]{display:none}'
            + '.sdv-chat-pic{position:relative;display:inline-block;line-height:0}'
            + '.sdv-chat-pic img{width:56px;height:56px;object-fit:cover;border-radius:8px;border:1px solid rgba(100,116,139,.55);background:#fff}'
            + '.sdv-chat-pic button{position:absolute;top:-9px;right:-9px;width:26px;height:26px;min-width:26px;padding:0;border:2px solid #fff;border-radius:50%;background:#0f172a;color:#fff;font:700 14px/1 Arial,sans-serif;cursor:pointer}'
            + '.sdv-chat-pic button:focus-visible{outline:2px solid #2563eb;outline-offset:2px}'
            + '.sdv-chat-note{flex:1 1 100%;margin:0;padding:6px 10px;border-radius:8px;background:#fef3c7;color:#78350f;font-size:12.5px;line-height:1.4}'
            + '.sdv-chat-pics{display:flex;flex-wrap:wrap;gap:6px;margin-top:6px}'
            + '.sdv-chat-pics a{display:inline-block;line-height:0;border-radius:8px}'
            + '.sdv-chat-pics a:focus-visible{outline:2px solid #2563eb;outline-offset:2px}'
            + '.sdv-chat-pics img{max-width:160px;max-height:160px;width:auto;height:auto;border-radius:8px;border:1px solid rgba(100,116,139,.55);background:#fff}';
        (document.head || document.documentElement).appendChild(s);
    }
    /**
     * The pictures waiting to go with the next message.
     * o: button (attach), input (the text box), tray (previews and notes), drop (takes dropped files).
     */
    function picker(o) {
        style();
        var list = [], note = '';
        var file = el('input');
        file.type = 'file'; file.accept = TYPES.join(','); file.multiple = true; file.hidden = true; file.style.display = 'none';
        file.setAttribute('aria-hidden', 'true'); file.tabIndex = -1;
        o.button.parentNode.insertBefore(file, o.button.nextSibling);
        o.tray.className += ' sdv-chat-tray';
        o.tray.setAttribute('role', 'status');
        function draw() {
            o.tray.textContent = '';
            o.tray.hidden = !list.length && !note;
            o.tray.style.display = o.tray.hidden ? 'none' : '';
            list.forEach(function (url, i) {
                var chip = el('span', 'sdv-chat-pic'), img = el('img'), del = el('button', '', '\u00d7');
                img.src = url; img.alt = 'Picture ' + (i + 1) + ' to send';
                del.type = 'button'; del.setAttribute('aria-label', 'Remove picture ' + (i + 1));
                del.onclick = function () { list = list.filter(function (x) { return x !== url; }); note = ''; draw(); try { o.input.focus(); } catch (e) {} };
                chip.appendChild(img); chip.appendChild(del); o.tray.appendChild(chip);
            });
            if (note) o.tray.appendChild(el('p', 'sdv-chat-note', note));
        }
        function say(text) { note = text; draw(); }
        function full() { return 'Add at most ' + MAX + ' pictures to one message.'; }
        function add(f) {
            if (TYPES.indexOf(f.type) < 0) return say('Only pictures can be added (PNG, JPEG, WebP or GIF).');
            if (list.length >= MAX) return say(full());
            if (f.size > 40 * 1048576) return say('That picture is too big.');
            var src = URL.createObjectURL(f), img = new Image();
            img.onload = function () {
                URL.revokeObjectURL(src);
                var scale = Math.min(1, SIDE / Math.max(img.naturalWidth, img.naturalHeight));
                var c = document.createElement('canvas');
                c.width = Math.max(1, Math.round(img.naturalWidth * scale)); c.height = Math.max(1, Math.round(img.naturalHeight * scale));
                var g = c.getContext('2d');
                g.fillStyle = '#fff'; g.fillRect(0, 0, c.width, c.height); g.drawImage(img, 0, 0, c.width, c.height);
                var url = c.toDataURL(f.type === 'image/jpeg' || f.type === 'image/webp' ? 'image/jpeg' : 'image/png', 0.85);
                if (url.length > 900000) url = c.toDataURL('image/jpeg', 0.85);
                if (list.length >= MAX) return say(full());
                list.push(url); draw(); // the note stays: it may say why another file of the same pick was refused
            };
            img.onerror = function () { URL.revokeObjectURL(src); say('That picture could not be opened.'); };
            img.src = src;
        }
        function take(files) { note = ''; Array.prototype.forEach.call(files || [], add); }
        o.button.addEventListener('click', function () { file.click(); });
        file.addEventListener('change', function () { take(file.files); file.value = ''; });
        o.input.addEventListener('paste', function (e) {
            var data = e.clipboardData, files = Array.prototype.filter.call((data && data.files) || [], function (f) { return /^image\//.test(f.type); });
            // A copied table or document often carries a picture of itself beside its text: then the text is pasted, as before.
            if (files.length && !data.getData('text')) { e.preventDefault(); take(files); }
        });
        o.drop.addEventListener('dragover', function (e) { if (Array.prototype.indexOf.call((e.dataTransfer && e.dataTransfer.types) || [], 'Files') >= 0) e.preventDefault(); });
        o.drop.addEventListener('drop', function (e) { if (e.dataTransfer && e.dataTransfer.files.length) { e.preventDefault(); take(e.dataTransfer.files); } });
        draw();
        return {
            count: function () { return list.length; },
            take: function () { var out = list; list = []; note = ''; draw(); return out; },
            // Puts back pictures a failed send took, so the sender need not pick them again.
            back: function (urls, why) { list = (urls || []).concat(list).slice(0, MAX); say(why || ''); },
            note: say
        };
    }
    /**
     * Shows a message's pictures under its text. list: picture ids (text, or {id}) or data: URLs just sent.
     * load(id, done): calls done with an address this page may show, or with nothing when the picture is gone.
     */
    function show(parent, list, load) {
        if (!parent || !list || !list.length || parent.querySelector('.sdv-chat-pics')) return;
        style();
        var row = el('span', 'sdv-chat-pics');
        list.forEach(function (item, i) {
            var id = typeof item === 'string' ? item : String((item && item.id) || '');
            var a = el('a'), img = el('img');
            a.target = '_blank'; a.rel = 'noopener';
            a.setAttribute('aria-label', 'Open picture ' + (i + 1));
            img.alt = 'Picture ' + (i + 1);
            a.appendChild(img); row.appendChild(a);
            function put(url) {
                if (!url) { if (a.parentNode) a.parentNode.removeChild(a); return; }
                img.src = url;
                // A data: address cannot be opened in a new tab by a link, so those stay previews only.
                if (url.indexOf('data:') === 0) { a.removeAttribute('target'); a.setAttribute('role', 'img'); } else { a.href = url; }
            }
            if (id.indexOf('data:image/') === 0) put(id); else load(id, put);
        });
        parent.appendChild(row);
    }
    window.SahdevChatPictures = { picker: picker, show: show };
})();
