/*!
 * SahdevQR: byte-mode QR Code encoder drawn in the browser, so pairing codes
 * never leave the admin's machine. Condensed port of Project Nayuki's
 * QR Code generator library (https://www.nayuki.io/page/qr-code-generator-library).
 *
 * Copyright (c) Project Nayuki. (MIT License)
 *
 * Permission is hereby granted, free of charge, to any person obtaining a copy of
 * this software and associated documentation files (the "Software"), to deal in
 * the Software without restriction, including without limitation the rights to
 * use, copy, modify, merge, publish, distribute, sublicense, and/or sell copies of
 * the Software, and to permit persons to whom the Software is furnished to do so,
 * subject to the following conditions:
 * - The above copyright notice and this permission notice shall be included in
 *   all copies or substantial portions of the Software.
 * - The Software is provided "as is", without warranty of any kind, express or
 *   implied, including but not limited to the warranties of merchantability,
 *   fitness for a particular purpose and noninfringement. In no event shall the
 *   authors or copyright holders be liable for any claim, damages or other
 *   liability, whether in an action of contract, tort or otherwise, arising from,
 *   out of or in connection with the Software or the use or other dealings in the
 *   Software.
 */
(function (root) {
    'use strict';

    // Rows: error correction level L, M, Q, H. Columns: version 0..40 (0 unused).
    var ECC_PER_BLOCK = [
        [-1, 7, 10, 15, 20, 26, 18, 20, 24, 30, 18, 20, 24, 26, 30, 22, 24, 28, 30, 28, 28, 28, 28, 30, 30, 26, 28, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30],
        [-1, 10, 16, 26, 18, 24, 16, 18, 22, 22, 26, 30, 22, 22, 24, 24, 28, 28, 26, 26, 26, 26, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28],
        [-1, 13, 22, 18, 26, 18, 24, 18, 22, 20, 24, 28, 26, 24, 20, 30, 24, 28, 28, 26, 30, 28, 30, 30, 30, 30, 28, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30],
        [-1, 17, 28, 22, 16, 22, 28, 26, 26, 24, 28, 24, 28, 22, 24, 24, 30, 28, 28, 26, 28, 30, 24, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30]
    ];
    var NUM_BLOCKS = [
        [-1, 1, 1, 1, 1, 1, 2, 2, 2, 2, 4, 4, 4, 4, 4, 6, 6, 6, 6, 7, 8, 8, 9, 9, 10, 12, 12, 12, 13, 14, 15, 16, 17, 18, 19, 19, 20, 21, 22, 24, 25],
        [-1, 1, 1, 1, 2, 2, 4, 4, 4, 5, 5, 5, 8, 9, 9, 10, 10, 11, 13, 14, 16, 17, 17, 18, 20, 21, 23, 25, 26, 28, 29, 31, 33, 35, 37, 38, 40, 43, 45, 47, 49],
        [-1, 1, 1, 2, 2, 4, 4, 6, 6, 8, 8, 8, 10, 12, 16, 12, 17, 16, 18, 21, 20, 23, 23, 25, 27, 29, 34, 34, 35, 38, 40, 43, 45, 48, 51, 53, 56, 59, 62, 65, 68],
        [-1, 1, 1, 2, 4, 4, 4, 5, 6, 8, 8, 11, 11, 16, 16, 18, 16, 19, 21, 25, 25, 25, 34, 30, 32, 35, 37, 40, 42, 45, 48, 51, 54, 57, 60, 63, 66, 70, 74, 77, 81]
    ];
    var FORMAT_BITS = [1, 0, 3, 2]; // L, M, Q, H

    function bit(x, i) { return ((x >>> i) & 1) !== 0; }

    function numRawDataModules(ver) {
        var result = (16 * ver + 128) * ver + 64;
        if (ver >= 2) {
            var numAlign = Math.floor(ver / 7) + 2;
            result -= (25 * numAlign - 10) * numAlign - 55;
            if (ver >= 7) result -= 36;
        }
        return result;
    }

    function numDataCodewords(ver, ecl) {
        return Math.floor(numRawDataModules(ver) / 8) - ECC_PER_BLOCK[ecl][ver] * NUM_BLOCKS[ecl][ver];
    }

    function alignPositions(ver) {
        if (ver === 1) return [];
        var numAlign = Math.floor(ver / 7) + 2;
        var step = ver === 32 ? 26 : Math.ceil((ver * 4 + 4) / (numAlign * 2 - 2)) * 2;
        var result = [6];
        for (var pos = ver * 4 + 10; result.length < numAlign; pos -= step) result.splice(1, 0, pos);
        return result;
    }

    // Reed-Solomon over GF(2^8) with polynomial 0x11D.
    function rsMul(x, y) {
        var z = 0;
        for (var i = 7; i >= 0; i--) {
            z = (z << 1) ^ ((z >>> 7) * 0x11D);
            z ^= ((y >>> i) & 1) * x;
        }
        return z;
    }

    function rsDivisor(degree) {
        var result = [];
        for (var i = 0; i < degree - 1; i++) result.push(0);
        result.push(1);
        var r = 1;
        for (i = 0; i < degree; i++) {
            for (var j = 0; j < result.length; j++) {
                result[j] = rsMul(result[j], r);
                if (j + 1 < result.length) result[j] ^= result[j + 1];
            }
            r = rsMul(r, 0x02);
        }
        return result;
    }

    function rsRemainder(data, divisor) {
        var result = divisor.map(function () { return 0; });
        data.forEach(function (b) {
            var factor = b ^ result.shift();
            result.push(0);
            divisor.forEach(function (coef, i) { result[i] ^= rsMul(coef, factor); });
        });
        return result;
    }

    // Returns {size, modules} where modules[y][x] is true for a dark module.
    // ecl: 0=L 1=M 2=Q 3=H (minimum; raised when it fits the same version).
    function encode(text, ecl) {
        var data = Array.prototype.slice.call(new TextEncoder().encode(String(text)));
        ecl = ecl == null ? 1 : ecl;
        var ver, ccBits, usedBits;
        for (ver = 1; ; ver++) {
            ccBits = ver <= 9 ? 8 : 16;
            usedBits = 4 + ccBits + data.length * 8;
            if (data.length < (1 << ccBits) && usedBits <= numDataCodewords(ver, ecl) * 8) break;
            if (ver >= 40) throw new RangeError('Data too long for a QR Code');
        }
        for (var e = ecl + 1; e <= 3; e++) {
            if (usedBits <= numDataCodewords(ver, e) * 8) ecl = e;
        }

        // Data bits: byte mode, count, payload, terminator, padding.
        var bits = [];
        function append(val, len) { for (var i = len - 1; i >= 0; i--) bits.push((val >>> i) & 1); }
        append(4, 4);
        append(data.length, ccBits);
        data.forEach(function (b) { append(b, 8); });
        var capBits = numDataCodewords(ver, ecl) * 8;
        append(0, Math.min(4, capBits - bits.length));
        append(0, (8 - bits.length % 8) % 8);
        for (var pad = 0xEC; bits.length < capBits; pad ^= 0xEC ^ 0x11) append(pad, 8);
        var codewords = [];
        for (var i = 0; i < bits.length; i++) codewords[i >>> 3] = (codewords[i >>> 3] || 0) | (bits[i] << (7 - (i & 7)));

        // Split into blocks, add ECC, interleave.
        var numBlocks = NUM_BLOCKS[ecl][ver], eccLen = ECC_PER_BLOCK[ecl][ver];
        var rawCodewords = Math.floor(numRawDataModules(ver) / 8);
        var numShort = numBlocks - rawCodewords % numBlocks;
        var shortLen = Math.floor(rawCodewords / numBlocks);
        var div = rsDivisor(eccLen), blocks = [], k = 0;
        for (i = 0; i < numBlocks; i++) {
            var dat = codewords.slice(k, k + shortLen - eccLen + (i < numShort ? 0 : 1));
            k += dat.length;
            var ecc = rsRemainder(dat, div);
            if (i < numShort) dat.push(0);
            blocks.push(dat.concat(ecc));
        }
        var all = [];
        for (i = 0; i < blocks[0].length; i++) {
            for (var j = 0; j < blocks.length; j++) {
                if (i !== shortLen - eccLen || j >= numShort) all.push(blocks[j][i]);
            }
        }

        var size = ver * 4 + 17, modules = [], isFn = [];
        for (i = 0; i < size; i++) {
            modules.push([]); isFn.push([]);
            for (j = 0; j < size; j++) { modules[i].push(false); isFn[i].push(false); }
        }
        function setFn(x, y, dark) { modules[y][x] = dark; isFn[y][x] = true; }

        // Function patterns: timing, finders, alignment, format, version.
        for (i = 0; i < size; i++) { setFn(6, i, i % 2 === 0); setFn(i, 6, i % 2 === 0); }
        [[3, 3], [size - 4, 3], [3, size - 4]].forEach(function (c) {
            for (var dy = -4; dy <= 4; dy++) {
                for (var dx = -4; dx <= 4; dx++) {
                    var d = Math.max(Math.abs(dx), Math.abs(dy)), xx = c[0] + dx, yy = c[1] + dy;
                    if (xx >= 0 && xx < size && yy >= 0 && yy < size) setFn(xx, yy, d !== 2 && d !== 4);
                }
            }
        });
        var ap = alignPositions(ver), n = ap.length;
        for (i = 0; i < n; i++) {
            for (j = 0; j < n; j++) {
                if ((i === 0 && j === 0) || (i === 0 && j === n - 1) || (i === n - 1 && j === 0)) continue;
                for (var dy = -2; dy <= 2; dy++) {
                    for (var dx = -2; dx <= 2; dx++) setFn(ap[i] + dx, ap[j] + dy, Math.max(Math.abs(dx), Math.abs(dy)) !== 1);
                }
            }
        }
        function drawFormat(mask) {
            var d = (FORMAT_BITS[ecl] << 3) | mask, rem = d;
            for (var i = 0; i < 10; i++) rem = (rem << 1) ^ ((rem >>> 9) * 0x537);
            var b = ((d << 10) | rem) ^ 0x5412;
            for (i = 0; i <= 5; i++) setFn(8, i, bit(b, i));
            setFn(8, 7, bit(b, 6));
            setFn(8, 8, bit(b, 7));
            setFn(7, 8, bit(b, 8));
            for (i = 9; i < 15; i++) setFn(14 - i, 8, bit(b, i));
            for (i = 0; i < 8; i++) setFn(size - 1 - i, 8, bit(b, i));
            for (i = 8; i < 15; i++) setFn(8, size - 15 + i, bit(b, i));
            setFn(8, size - 8, true);
        }
        drawFormat(0);
        if (ver >= 7) {
            var rem = ver;
            for (i = 0; i < 12; i++) rem = (rem << 1) ^ ((rem >>> 11) * 0x1F25);
            var vb = (ver << 12) | rem;
            for (i = 0; i < 18; i++) {
                var a = size - 11 + i % 3, b = Math.floor(i / 3);
                setFn(a, b, bit(vb, i)); setFn(b, a, bit(vb, i));
            }
        }

        // Codewords in the zigzag order.
        var idx = 0;
        for (var right = size - 1; right >= 1; right -= 2) {
            if (right === 6) right = 5;
            for (var vert = 0; vert < size; vert++) {
                for (j = 0; j < 2; j++) {
                    var x = right - j, y = ((right + 1) & 2) === 0 ? size - 1 - vert : vert;
                    if (!isFn[y][x] && idx < all.length * 8) {
                        modules[y][x] = bit(all[idx >>> 3], 7 - (idx & 7));
                        idx++;
                    }
                }
            }
        }

        function applyMask(m) {
            for (var y = 0; y < size; y++) {
                for (var x = 0; x < size; x++) {
                    var inv;
                    switch (m) {
                        case 0: inv = (x + y) % 2 === 0; break;
                        case 1: inv = y % 2 === 0; break;
                        case 2: inv = x % 3 === 0; break;
                        case 3: inv = (x + y) % 3 === 0; break;
                        case 4: inv = (Math.floor(x / 3) + Math.floor(y / 2)) % 2 === 0; break;
                        case 5: inv = x * y % 2 + x * y % 3 === 0; break;
                        case 6: inv = (x * y % 2 + x * y % 3) % 2 === 0; break;
                        default: inv = ((x + y) % 2 + x * y % 3) % 2 === 0;
                    }
                    if (inv && !isFn[y][x]) modules[y][x] = !modules[y][x];
                }
            }
        }
        // shortcut: skips the finder-like-pattern rule (N3); any mask decodes, this only affects scan comfort.
        function penalty() {
            var p = 0, dark = 0;
            for (var a = 0; a < size; a++) {
                var runR = 1, runC = 1;
                for (var b = 0; b < size; b++) {
                    if (modules[a][b]) dark++;
                    if (b > 0) {
                        if (modules[a][b] === modules[a][b - 1]) { runR++; p += runR === 5 ? 3 : runR > 5 ? 1 : 0; } else runR = 1;
                        if (modules[b][a] === modules[b - 1][a]) { runC++; p += runC === 5 ? 3 : runC > 5 ? 1 : 0; } else runC = 1;
                    }
                    if (a < size - 1 && b < size - 1) {
                        var c = modules[a][b];
                        if (c === modules[a][b + 1] && c === modules[a + 1][b] && c === modules[a + 1][b + 1]) p += 3;
                    }
                }
            }
            var total = size * size;
            return p + (Math.ceil(Math.abs(dark * 20 - total * 10) / total) - 1) * 10;
        }
        var best = 0, min = Infinity;
        for (var m = 0; m < 8; m++) {
            applyMask(m); drawFormat(m);
            var pen = penalty();
            if (pen < min) { min = pen; best = m; }
            applyMask(m);
        }
        applyMask(best); drawFormat(best);
        return { size: size, modules: modules };
    }

    // PNG data URL roughly px wide, with the standard 4-module quiet zone.
    function toDataURL(text, px) {
        var qr = encode(text), n = qr.size + 8;
        var scale = Math.max(1, Math.floor((px || 250) / n));
        var canvas = document.createElement('canvas');
        canvas.width = canvas.height = n * scale;
        var ctx = canvas.getContext('2d');
        ctx.fillStyle = '#ffffff';
        ctx.fillRect(0, 0, canvas.width, canvas.height);
        ctx.fillStyle = '#000000';
        for (var y = 0; y < qr.size; y++) {
            for (var x = 0; x < qr.size; x++) {
                if (qr.modules[y][x]) ctx.fillRect((x + 4) * scale, (y + 4) * scale, scale, scale);
            }
        }
        return canvas.toDataURL('image/png');
    }

    var api = { encode: encode, toDataURL: toDataURL };
    if (typeof module === 'object' && module.exports) module.exports = api;
    else root.SahdevQR = api;
})(typeof window !== 'undefined' ? window : this);
