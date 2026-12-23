/* Business reports: the charts (line, bars, "what changed" steps). Plain SVG and HTML, no library.
   window.SahdevBiCharts.draw(holder, chart) where chart is a "report v1" chart: {type, unit, x, series} or {type: 'waterfall', unit, steps}.
   Marks are coloured by CSS classes (ui/business.css); every text is set with textContent. */
window.SahdevBiCharts = window.SahdevBiCharts || (function () {
    'use strict';
    var NS = 'http://www.w3.org/2000/svg';
    var MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];

    function svg(tag, attrs, text) {
        var node = document.createElementNS(NS, tag);
        Object.keys(attrs || {}).forEach(function (key) { node.setAttribute(key, attrs[key]); });
        if (text !== undefined) { node.textContent = text; }
        return node;
    }
    function html(tag, className, text) {
        var node = document.createElement(tag);
        if (className) { node.className = className; }
        if (text !== undefined) { node.textContent = text; }
        return node;
    }
    function unitOf(chart) {
        var unit = chart.unit || {};
        return { prefix: unit.prefix || '', suffix: unit.suffix || '' };
    }
    /** 1284 -> "1,284", 12900 -> "12.9K", 4200000 -> "4.2M": for axis ticks and bar caps. */
    function compact(value, unit) {
        var n = Math.abs(value), text;
        if (n >= 1e6) { text = (n / 1e6).toFixed(n >= 1e7 ? 0 : 1).replace(/\.0$/, '') + 'M'; }
        else if (n >= 1e4) { text = (n / 1e3).toFixed(n >= 1e5 ? 0 : 1).replace(/\.0$/, '') + 'K'; }
        else { text = Math.round(n).toLocaleString('en-US'); }
        return (value < 0 ? '-' : '') + unit.prefix + text;
    }
    function full(value, unit, signed) {
        var sign = value < 0 ? '-' : (signed && value > 0 ? '+' : '');
        return sign + unit.prefix + Math.abs(value).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + unit.suffix;
    }
    /** "2026-12" -> "Dec", "2026-12-23" -> "23 Dec"; anything else as it is. */
    function xShort(x) {
        var m = /^(\d{4})-(\d{2})(?:-(\d{2}))?$/.exec(String(x));
        if (!m) { return String(x); }
        return m[3] ? parseInt(m[3], 10) + ' ' + MONTHS[parseInt(m[2], 10) - 1] : MONTHS[parseInt(m[2], 10) - 1];
    }
    function xLong(x) {
        var m = /^(\d{4})-(\d{2})(?:-(\d{2}))?$/.exec(String(x));
        if (!m) { return String(x); }
        return (m[3] ? parseInt(m[3], 10) + ' ' : '') + MONTHS[parseInt(m[2], 10) - 1] + ' ' + m[1];
    }
    /** Round axis steps: 1, 2, 2.5 or 5 times a power of ten. */
    function scale(min, max, zero) {
        if (zero) { min = Math.min(0, min); max = Math.max(0, max); }
        if (max === min) { max = min + (Math.abs(min) || 1); }
        var rough = (max - min) / 4, pow = Math.pow(10, Math.floor(Math.log(rough) / Math.LN10)), step = pow;
        [1, 2, 2.5, 5, 10].some(function (m) { step = m * pow; return step >= rough; });
        var lo = Math.floor(min / step) * step, hi = Math.ceil(max / step) * step, ticks = [];
        if (!zero && min >= 0 && lo < 0) { lo = 0; }
        for (var t = lo; t <= hi + step / 1000; t += step) { ticks.push(Math.round(t * 1e6) / 1e6); }
        return { lo: lo, hi: hi, ticks: ticks };
    }
    function tooltip(holder) {
        var tip = html('div', 'sdbi-tip');
        tip.hidden = true;
        holder.appendChild(tip);
        return {
            show: function (value, label, x, y) {
                tip.textContent = '';
                tip.appendChild(html('b', '', value));
                tip.appendChild(html('span', '', label));
                tip.hidden = false;
                var left = Math.max(0, Math.min(holder.clientWidth - tip.offsetWidth, x - tip.offsetWidth / 2));
                tip.style.left = left + 'px';
                tip.style.top = Math.max(0, y - tip.offsetHeight - 12) + 'px';
            },
            hide: function () { tip.hidden = true; },
        };
    }

    /** The shared frame of line and bars: gridlines, y ticks, x labels and a pointer/keyboard layer that reports the nearest x. */
    function frame(holder, chart, zero) {
        var values = (chart.series && chart.series[0] && chart.series[0].values) || [], labels = chart.x || [], unit = unitOf(chart);
        var width = Math.max(260, holder.clientWidth), height = 220, pad = { l: 8, r: 14, t: 14, b: 26 };
        var s = scale(Math.min.apply(null, values), Math.max.apply(null, values), zero);
        var root = svg('svg', { viewBox: '0 0 ' + width + ' ' + height, height: height, role: 'img', tabindex: '0',
            'aria-label': (chart.series && chart.series[0] ? chart.series[0].name : 'Chart') + ', ' + xLong(labels[0]) + ' to ' + xLong(labels[labels.length - 1]) + '. Use the arrow keys to read each value.' });
        var tickTexts = s.ticks.map(function (t) { return compact(t, unit); });
        pad.l = 12 + Math.max.apply(null, tickTexts.map(function (t) { return t.length; })) * 6.4;
        var plotW = width - pad.l - pad.r, plotH = height - pad.t - pad.b;
        var y = function (v) { return pad.t + plotH - (v - s.lo) / (s.hi - s.lo) * plotH; };
        s.ticks.forEach(function (t, i) {
            root.appendChild(svg('line', { x1: pad.l, x2: width - pad.r, y1: y(t), y2: y(t), 'class': t === 0 || i === 0 ? 'c-axis' : 'c-grid' }));
            root.appendChild(svg('text', { x: pad.l - 8, y: y(t) + 4, 'text-anchor': 'end', 'class': 'c-tick' }, tickTexts[i]));
        });
        holder.appendChild(root);
        return { root: root, values: values, labels: labels, unit: unit, width: width, height: height, pad: pad, plotW: plotW, plotH: plotH, y: y, scale: s };
    }
    /** X labels that do not run into each other: as many as fit, always the first and the last. */
    function xLabels(f, xAt) {
        var n = f.labels.length, every = Math.max(1, Math.ceil(n / Math.max(2, Math.floor(f.plotW / 64))));
        for (var i = 0; i < n; i++) {
            var last = i === n - 1;
            if (i % every !== 0 && !last) { continue; }
            if (!last && (n - 1 - i) < every * 0.6) { continue; }
            f.root.appendChild(svg('text', { x: xAt(i), y: f.height - 7, 'text-anchor': n === 1 ? 'middle' : (i === 0 ? 'start' : (last ? 'end' : 'middle')), 'class': 'c-tick' }, xShort(f.labels[i])));
        }
    }
    /**
     * Notes on days of the chart (chart.marks, 6.10.30): a dotted line at each, and the list under the chart so
     * a note is readable without pointing at it. Returns index => text for the tooltip.
     */
    function marks(holder, f, chart, xAt) {
        var at = {}, list = [];
        (chart.marks || []).forEach(function (m) {
            var i = f.labels.indexOf(String(m.x));
            if (i < 0 || !m.label) { return; }
            at[i] = String(m.label);
            f.root.appendChild(svg('line', { x1: xAt(i), x2: xAt(i), y1: f.pad.t, y2: f.pad.t + f.plotH, 'class': 'c-mark' }));
            f.root.appendChild(svg('circle', { cx: xAt(i), cy: f.pad.t, r: 3.5, 'class': 'c-mark-dot' }));
            list.push(xLong(f.labels[i]) + ': ' + m.label);
        });
        if (list.length) {
            var ul = html('ul', 'sdbi-marks');
            list.forEach(function (text) { ul.appendChild(html('li', '', text)); });
            holder.appendChild(ul);
        }
        return at;
    }
    /** Pointer and keyboard: calls at(i) for the nearest x, at(-1) when it leaves. */
    function pointer(f, xAt, at) {
        var n = f.values.length, current = -1;
        var nearest = function (clientX) {
            var box = f.root.getBoundingClientRect(), px = (clientX - box.left) / box.width * f.width, best = 0;
            for (var i = 1; i < n; i++) { if (Math.abs(xAt(i) - px) < Math.abs(xAt(best) - px)) { best = i; } }
            return best;
        };
        var set = function (i) { if (i !== current) { current = i; at(i); } };
        f.root.addEventListener('pointermove', function (e) { set(nearest(e.clientX)); });
        f.root.addEventListener('pointerleave', function () { set(-1); });
        f.root.addEventListener('focus', function () { set(n - 1); });
        f.root.addEventListener('blur', function () { set(-1); });
        f.root.addEventListener('keydown', function (e) {
            if (e.key === 'ArrowLeft') { set(Math.max(0, (current < 0 ? n : current) - 1)); e.preventDefault(); }
            if (e.key === 'ArrowRight') { set(Math.min(n - 1, current + 1)); e.preventDefault(); }
            if (e.key === 'Escape') { set(-1); }
        });
    }

    function line(holder, chart) {
        var f = frame(holder, chart, false), n = f.values.length, tip = tooltip(holder);
        var xAt = function (i) { return n === 1 ? f.pad.l + f.plotW / 2 : f.pad.l + i / (n - 1) * f.plotW; };
        var points = f.values.map(function (v, i) { return xAt(i).toFixed(1) + ',' + f.y(v).toFixed(1); });
        var base = f.y(f.scale.lo).toFixed(1);
        f.root.appendChild(svg('path', { d: 'M' + xAt(0).toFixed(1) + ',' + base + ' L' + points.join(' L') + ' L' + xAt(n - 1).toFixed(1) + ',' + base + ' Z', 'class': 'c-area' }));
        f.root.appendChild(svg('path', { d: 'M' + points.join(' L'), 'class': 'c-line' }));
        var cross = svg('line', { y1: f.pad.t, y2: f.pad.t + f.plotH, 'class': 'c-cross', visibility: 'hidden' });
        var dot = svg('circle', { r: 4.5, 'class': 'c-dot', cx: xAt(n - 1), cy: f.y(f.values[n - 1]) });
        f.root.appendChild(cross);
        f.root.appendChild(dot);
        xLabels(f, xAt);
        var noted = marks(holder, f, chart, xAt);
        pointer(f, xAt, function (i) {
            var shown = i < 0 ? n - 1 : i;
            dot.setAttribute('cx', xAt(shown));
            dot.setAttribute('cy', f.y(f.values[shown]));
            cross.setAttribute('visibility', i < 0 ? 'hidden' : 'visible');
            if (i < 0) { tip.hide(); return; }
            cross.setAttribute('x1', xAt(i));
            cross.setAttribute('x2', xAt(i));
            tip.show(full(f.values[i], f.unit), xLong(f.labels[i]) + (noted[i] ? ' · ' + noted[i].slice(0, 90) : ''), xAt(i) / f.width * holder.clientWidth, f.y(f.values[i]));
        });
    }

    function bars(holder, chart) {
        var f = frame(holder, chart, true), n = f.values.length, tip = tooltip(holder);
        var band = f.plotW / Math.max(1, n), thick = Math.max(3, Math.min(24, band - 2)), zeroY = f.y(0), rects = [];
        var xAt = function (i) { return f.pad.l + band * (i + 0.5); };
        f.values.forEach(function (v, i) {
            var top = Math.min(f.y(v), zeroY), h = Math.max(v === 0 ? 0 : 1, Math.abs(f.y(v) - zeroY)), r = Math.min(4, thick / 2, h), x = xAt(i) - thick / 2, d;
            // Rounded at the data end, square at the baseline.
            if (v >= 0) { d = 'M' + x + ',' + (top + h) + ' V' + (top + r) + ' Q' + x + ',' + top + ' ' + (x + r) + ',' + top + ' H' + (x + thick - r) + ' Q' + (x + thick) + ',' + top + ' ' + (x + thick) + ',' + (top + r) + ' V' + (top + h) + ' Z'; }
            else { d = 'M' + x + ',' + top + ' V' + (top + h - r) + ' Q' + x + ',' + (top + h) + ' ' + (x + r) + ',' + (top + h) + ' H' + (x + thick - r) + ' Q' + (x + thick) + ',' + (top + h) + ' ' + (x + thick) + ',' + (top + h - r) + ' V' + top + ' Z'; }
            var bar = svg('path', { d: d, 'class': 'c-bar' + (v < 0 ? ' is-neg' : '') });
            rects.push(bar);
            f.root.appendChild(bar);
            // With few bars each one carries its value; with many the axis and the tooltip do.
            if (n <= 6 && v !== 0) { f.root.appendChild(svg('text', { x: xAt(i), y: (v >= 0 ? top - 6 : top + h + 14), 'text-anchor': 'middle', 'class': 'c-label' }, compact(v, f.unit))); }
        });
        if (n <= 6) {
            f.labels.forEach(function (label, i) { f.root.appendChild(svg('text', { x: xAt(i), y: f.height - 7, 'text-anchor': 'middle', 'class': 'c-tick' }, xShort(label))); });
        } else {
            xLabels(f, xAt);
        }
        var noted = marks(holder, f, chart, xAt);
        pointer(f, xAt, function (i) {
            rects.forEach(function (bar, j) { bar.setAttribute('class', bar.getAttribute('class').replace(' is-dim', '') + (i >= 0 && j !== i ? ' is-dim' : '')); });
            if (i < 0) { tip.hide(); return; }
            tip.show(full(f.values[i], f.unit), xLong(f.labels[i]) + (noted[i] ? ' · ' + noted[i].slice(0, 90) : ''), xAt(i) / f.width * holder.clientWidth, Math.min(f.y(f.values[i]), zeroY));
        });
    }

    /**
     * "What changed": one row per step. Totals are whole bars; each change floats from where the one before ended.
     * When the changes are small next to the totals the scale starts above zero (and says so), or they would not show.
     */
    function waterfall(holder, chart) {
        var steps = chart.steps || [], unit = unitOf(chart), running = 0, levels = [], rows = [];
        steps.forEach(function (step) {
            var from = step.kind === 'total' ? 0 : running, to = step.kind === 'total' ? step.value : running + step.value;
            running = to;
            rows.push({ step: step, from: from, to: to });
            levels.push(to);
            if (step.kind !== 'total') { levels.push(from); }
        });
        var max = Math.max.apply(null, levels.concat([0])), min = Math.min.apply(null, levels.concat([max])), lo = 0;
        if (min > 0 && (max - min) < max * 0.6) { lo = Math.max(0, min - Math.max((max - min) * 0.35, max * 0.02)); }
        if (min < 0) { lo = min; }
        var span = (max - lo) || 1, pct = function (v) { return Math.max(0, Math.min(100, (v - lo) / span * 100)); };
        var list = html('div', 'sdbi-wf');
        list.setAttribute('role', 'list');
        rows.forEach(function (row) {
            var total = row.step.kind === 'total', down = !total && row.step.value < 0;
            var line = html('div', 'sdbi-wf-row' + (total ? ' is-total' : ''));
            line.setAttribute('role', 'listitem');
            line.appendChild(html('span', 'sdbi-wf-label', row.step.label));
            var track = html('span', 'sdbi-wf-track'), bar = html('i', 'sdbi-wf-bar' + (total ? ' is-total' + (lo > 0 ? ' is-cut' : '') : (row.step.tone === 'muted' ? ' is-fx' : '')) + (down ? ' is-down' : ''));
            var a = pct(Math.min(row.from, row.to)), b = pct(Math.max(row.from, row.to));
            bar.style.left = a + '%';
            bar.style.width = Math.max(0, b - a) + '%';
            track.appendChild(bar);
            line.appendChild(track);
            line.appendChild(html('span', 'sdbi-wf-val', full(row.step.value, unit, !total)));
            list.appendChild(line);
        });
        holder.appendChild(list);
        if (lo > 0) { holder.appendChild(html('p', 'sdbi-wf-cap', 'The bars start at ' + compact(lo, unit) + unit.suffix + ', not at zero, so the changes can be seen.')); }
    }

    /** The same numbers as a table: for screen readers, and for anyone who wants to read them. */
    function table(holder, chart) {
        var unit = unitOf(chart), t = html('table', 'sdbi-table'), head = html('tr');
        head.appendChild(html('th', '', 'When'));
        (chart.series || []).forEach(function (s) { var th = html('th', 'is-num', s.name); head.appendChild(th); });
        t.appendChild(head);
        (chart.x || []).forEach(function (x, i) {
            var tr = html('tr');
            tr.appendChild(html('td', 'is-date', xLong(x)));
            (chart.series || []).forEach(function (s) { tr.appendChild(html('td', 'is-num', full(s.values[i] || 0, unit))); });
            t.appendChild(tr);
        });
        var wrap = html('div', 'sdbi-scroll');
        wrap.appendChild(t);
        holder.appendChild(wrap);
    }

    /** Draws into holder and keeps the drawing fitted to its width. asTable: the table view of a line or bars chart. */
    function draw(holder, chart, asTable) {
        var render = function () {
            holder.textContent = '';
            if (chart.type === 'waterfall') { waterfall(holder, chart); }
            else if (asTable) { table(holder, chart); }
            else if (chart.type === 'bars') { bars(holder, chart); }
            else { line(holder, chart); }
        };
        render();
        if (holder.sdbiObserver) { holder.sdbiObserver.disconnect(); }
        if (window.ResizeObserver && chart.type !== 'waterfall' && !asTable) {
            var width = holder.clientWidth;
            holder.sdbiObserver = new ResizeObserver(function () {
                if (Math.abs(holder.clientWidth - width) > 2) { width = holder.clientWidth; render(); }
            });
            holder.sdbiObserver.observe(holder);
        }
    }

    return { draw: draw, compact: compact, full: full };
})();
