// Dessine des octets ESC/POS comme une imprimante thermique 80 mm : 576 points de large, police A (12 x 24 points).
(function () {
    'use strict';
    var LARGEUR = 576, CW = 12, CH = 24;

    function octets(b64) {
        var bin = atob(b64), a = new Uint8Array(bin.length);
        for (var i = 0; i < bin.length; i++) a[i] = bin.charCodeAt(i);
        return a;
    }
    var decodeur = new TextDecoder('windows-1252');

    // 1. Lecture des commandes : liste d'opérations de dessin.
    function analyser(d) {
        var ops = [], ligne = [], align = 0, gras = false, lg = 1, ht = 1, i = 0;
        function fin() {
            if (!ligne.length) return false;
            ops.push({ t: 'ligne', segs: ligne, align: align });
            ligne = [];
            return true;
        }
        while (i < d.length) {
            var c = d[i];
            if (c === 0x1B) {                                   // ESC
                var n = d[i + 1];
                if (n === 0x40) { align = 0; gras = false; lg = ht = 1; i += 2; }            // @ initialiser
                else if (n === 0x61) { align = d[i + 2] & 3; i += 3; }                        // a alignement
                else if (n === 0x45) { gras = !!(d[i + 2] & 1); i += 3; }                     // E gras
                else if (n === 0x21) { var m = d[i + 2]; gras = !!(m & 8); ht = (m & 16) ? 2 : 1; lg = (m & 32) ? 2 : 1; i += 3; }
                else if (n === 0x74 || n === 0x32 || n === 0x33 || n === 0x4D || n === 0x2D || n === 0x7B) { i += (n === 0x32 ? 2 : 3); }
                else if (n === 0x64) { fin(); for (var k = 0; k < d[i + 2]; k++) ops.push({ t: 'vide', h: CH }); i += 3; }
                else if (n === 0x70) { i += 5; }                                              // tiroir-caisse
                else { i += 2; }
            } else if (c === 0x1D) {                            // GS
                var g = d[i + 1];
                if (g === 0x21) { var v = d[i + 2]; lg = (v >> 4) + 1; ht = (v & 15) + 1; i += 3; }
                else if (g === 0x56) { fin(); ops.push({ t: 'coupe' }); i += ((d[i + 2] === 65 || d[i + 2] === 66) ? 4 : 3); }
                else if (g === 0x76 && d[i + 2] === 0x30) {                                  // v 0 : image raster
                    fin();
                    var xl = d[i + 4] | (d[i + 5] << 8), yl = d[i + 6] | (d[i + 7] << 8), len = xl * yl;
                    ops.push({ t: 'image', w: xl * 8, h: yl, data: d.subarray(i + 8, i + 8 + len), align: align });
                    i += 8 + len;
                } else { i += 3; }
            } else if (c === 0x0A) {
                if (!fin()) ops.push({ t: 'vide', h: CH * ht });
                i++;
            } else if (c >= 0x20 || c === 0x09) {
                var j = i; while (j < d.length && d[j] >= 0x20) j++;
                ligne.push({ txt: decodeur.decode(d.subarray(i, j)), gras: gras, lg: lg, ht: ht });
                i = j;
            } else { i++; }
        }
        fin();
        return ops;
    }

    // 2. Dessin.
    function dessiner(canvas, ops) {
        var hauteurs = ops.map(function (o) {
            if (o.t === 'ligne') return CH * Math.max.apply(null, o.segs.map(function (s) { return s.ht; }));
            if (o.t === 'image') return o.h;
            if (o.t === 'coupe') return 14;
            return o.h;
        });
        var total = hauteurs.reduce(function (a, b) { return a + b; }, 0) + 20;
        canvas.width = LARGEUR; canvas.height = Math.max(40, total);
        var c = canvas.getContext('2d');
        c.fillStyle = '#fff'; c.fillRect(0, 0, LARGEUR, canvas.height);
        c.fillStyle = '#000'; c.textBaseline = 'alphabetic';
        var y = 10;
        ops.forEach(function (o, idx) {
            var h = hauteurs[idx];
            if (o.t === 'ligne') {
                var largeur = o.segs.reduce(function (a, s) { return a + s.txt.length * CW * s.lg; }, 0);
                var x = o.align === 1 ? (LARGEUR - largeur) / 2 : o.align === 2 ? LARGEUR - largeur : 0;
                o.segs.forEach(function (s) {
                    var cw = CW * s.lg;
                    c.save();
                    c.translate(0, y + h - 5 * s.ht);
                    c.scale(s.lg, s.ht);
                    c.font = (s.gras ? 'bold ' : '') + '20px "Courier New", monospace';
                    for (var k = 0; k < s.txt.length; k++) {
                        // Une case = 12 points : chaque caractère est posé sur sa case, comme sur l'imprimante.
                        c.fillText(s.txt[k], (x + k * cw) / s.lg + 1 / s.lg, 0, 11);
                    }
                    c.restore();
                    x += s.txt.length * cw;
                });
            } else if (o.t === 'image') {
                var im = c.createImageData(o.w, o.h), p = im.data, par = o.w / 8;
                for (var yy = 0; yy < o.h; yy++) {
                    for (var xx = 0; xx < o.w; xx++) {
                        var noir = (o.data[yy * par + (xx >> 3)] & (0x80 >> (xx & 7))) !== 0, q = (yy * o.w + xx) * 4;
                        p[q] = p[q + 1] = p[q + 2] = noir ? 0 : 255; p[q + 3] = 255;
                    }
                }
                var tmp = document.createElement('canvas'); tmp.width = o.w; tmp.height = o.h;
                tmp.getContext('2d').putImageData(im, 0, 0);
                c.drawImage(tmp, o.align === 1 ? (LARGEUR - o.w) / 2 : o.align === 2 ? LARGEUR - o.w : 0, y);
            } else if (o.t === 'coupe') {
                c.save(); c.strokeStyle = '#94a3b8'; c.setLineDash([8, 6]); c.beginPath(); c.moveTo(0, y + 7); c.lineTo(LARGEUR, y + 7); c.stroke(); c.restore();
            }
            y += h;
        });
    }

    document.querySelectorAll('canvas[data-octets]').forEach(function (cv) {
        try { dessiner(cv, analyser(octets(cv.getAttribute('data-octets')))); } catch (e) { cv.parentNode.textContent = 'Aperçu impossible : ' + e.message; }
    });
})();
