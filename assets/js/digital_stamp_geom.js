/*
 * Digital Stamp — placement geometry shared by the stamping screen and the
 * tests. core/digital_stamp_geom.php is the server's copy of the same rules;
 * tests/test_digital_stamp_geom_cli.php runs both on the same cases.
 *
 * Units: millimetres. Origin: top-left corner of the page as it is SEEN
 * (after the PDF's own page rotation), y grows downwards. A stamp is kept as
 * its centre measured from the page corner nearest to it, so the same stamp
 * lands in the same place on pages of other sizes (A4, Letter, landscape).
 * Rotation: degrees, positive = clockwise as seen on screen.
 */
(function (root, factory) {
    if (typeof module === 'object' && module.exports) module.exports = factory();
    else root.DSG = factory();
}(typeof self !== 'undefined' ? self : this, function () {
    'use strict';

    var MARGIN = 12;          // mm from the page edge for the 9 position buttons
    var A4 = [210, 297];
    var MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];

    function r4(v) { return Math.round(v * 10000) / 10000; }

    /** Size of the box a w×h stamp covers once tilted. */
    function rotBox(w, h, deg) {
        var a = Math.abs(deg) * Math.PI / 180, c = Math.cos(a), s = Math.sin(a);
        return { w: w * c + h * s, h: w * s + h * c };
    }

    /** 1, or less when the tilted stamp would not fit on a small page. */
    function fitScale(w, h, deg, pageW, pageH) {
        var b = rotBox(w, h, deg);
        return Math.min(1, pageW / b.w, pageH / b.h);
    }

    /** Move a centre so the whole tilted stamp stays on the page. */
    function clampCentre(cx, cy, w, h, deg, pageW, pageH) {
        var b = rotBox(w, h, deg), hw = b.w / 2, hh = b.h / 2;
        return {
            cx: Math.min(Math.max(cx, hw), Math.max(hw, pageW - hw)),
            cy: Math.min(Math.max(cy, hh), Math.max(hh, pageH - hh))
        };
    }

    /** Centre → {anchor: tl|tr|bl|br, dx, dy} from the nearest corner. */
    function toAnchor(cx, cy, pageW, pageH) {
        var right = cx > pageW / 2, bottom = cy > pageH / 2;
        return {
            anchor: (bottom ? 'b' : 't') + (right ? 'r' : 'l'),
            dx: r4(right ? pageW - cx : cx),
            dy: r4(bottom ? pageH - cy : cy)
        };
    }

    function fromAnchor(anchor, dx, dy, pageW, pageH) {
        return {
            cx: anchor.charAt(1) === 'r' ? pageW - dx : dx,
            cy: anchor.charAt(0) === 'b' ? pageH - dy : dy
        };
    }

    /**
     * Where a placement lands on one page: {cx, cy, w, h, scale}.
     * m = {anchor, dx, dy, w, h, rot}
     */
    function resolve(m, pageW, pageH) {
        var s = fitScale(m.w, m.h, m.rot, pageW, pageH), w = m.w * s, h = m.h * s;
        var c = fromAnchor(m.anchor, m.dx, m.dy, pageW, pageH);
        c = clampCentre(c.cx, c.cy, w, h, m.rot, pageW, pageH);
        return { cx: r4(c.cx), cy: r4(c.cy), w: r4(w), h: r4(h), scale: r4(s) };
    }

    /** Centre for one of the 9 position buttons (tl, tc, tr, ml, c, mr, bl, bc, br). */
    function preset(name, w, h, deg, pageW, pageH) {
        var s = fitScale(w, h, deg, pageW, pageH), b = rotBox(w * s, h * s, deg);
        var mx = Math.min(MARGIN, Math.max(0, (pageW - b.w) / 2)), my = Math.min(MARGIN, Math.max(0, (pageH - b.h) / 2));
        var v = name.length === 1 ? 'm' : name.charAt(0), hz = name.length === 1 ? 'c' : name.charAt(1);
        var cx = hz === 'l' ? mx + b.w / 2 : (hz === 'r' ? pageW - mx - b.w / 2 : pageW / 2);
        var cy = v === 't' ? my + b.h / 2 : (v === 'b' ? pageH - my - b.h / 2 : pageH / 2);
        var c = clampCentre(cx, cy, w * s, h * s, deg, pageW, pageH);
        return { cx: r4(c.cx), cy: r4(c.cy) };
    }

    /**
     * Which pages a placement goes on.
     * mode: this | all | first | last | custom  →  {pages: [..], error: null|'empty'|'format'|'range'|'too_many'}
     */
    function parsePages(mode, custom, current, count) {
        var i, out = [];
        if (!(count >= 1)) return { pages: [], error: 'range' };
        if (mode === 'all') { for (i = 1; i <= count; i++) out.push(i); return { pages: out, error: null }; }
        if (mode === 'first') return { pages: [1], error: null };
        if (mode === 'last') return { pages: [count], error: null };
        if (mode === 'this') {
            return current >= 1 && current <= count && Math.floor(current) === current
                ? { pages: [current], error: null } : { pages: [], error: 'range' };
        }
        if (mode !== 'custom') return { pages: [], error: 'format' };
        var txt = String(custom == null ? '' : custom).replace(/\s+/g, '');
        if (txt === '') return { pages: [], error: 'empty' };
        if (txt.length > 400 || !/^\d+(-\d+)?(,\d+(-\d+)?)*,?$/.test(txt)) return { pages: [], error: 'format' };
        var seen = {}, parts = txt.replace(/,$/, '').split(',');
        for (i = 0; i < parts.length; i++) {
            var ab = parts[i].split('-'), a = parseInt(ab[0], 10), b = ab.length > 1 ? parseInt(ab[1], 10) : a;
            if (a > b) { var t = a; a = b; b = t; }
            if (a < 1 || b > count) return { pages: [], error: 'range' };
            for (var p = a; p <= b; p++) if (!seen[p]) { seen[p] = 1; out.push(p); }
        }
        out.sort(function (x, y) { return x - y; });
        return { pages: out, error: null };
    }

    /** "1, 3, 5–7" from a sorted page list. */
    function pagesLabel(pages) {
        var out = [], i = 0;
        while (i < pages.length) {
            var j = i;
            while (j + 1 < pages.length && pages[j + 1] === pages[j] + 1) j++;
            out.push(j > i + 1 ? pages[i] + '–' + pages[j] : (j === i + 1 ? pages[i] + ', ' + pages[j] : String(pages[i])));
            i = j + 1;
        }
        return out.join(', ');
    }

    /** Ink strength → opacity percent. Normal is the stamp's own setting. */
    function inkOpacity(level, def) {
        def = Math.max(60, Math.min(100, parseInt(def, 10) || 90));
        if (level === 'light') return Math.max(50, def - 20);
        if (level === 'firm') return 100;
        return def;
    }

    /** A JPG/PNG becomes one A4 page (landscape if the picture is wider), picture fitted and centred. */
    function imagePage(imgW, imgH) {
        var land = imgW > imgH, pw = land ? A4[1] : A4[0], ph = land ? A4[0] : A4[1];
        var s = Math.min(pw / imgW, ph / imgH), w = imgW * s, h = imgH * s;
        return { pageW: pw, pageH: ph, x: r4((pw - w) / 2), y: r4((ph - h) / 2), w: r4(w), h: r4(h) };
    }

    /** The date as the stamp's format says (PHP-style d m Y M). */
    function formatDate(fmt, y, m, d) {
        var dd = (d < 10 ? '0' : '') + d, mm = (m < 10 ? '0' : '') + m;
        switch (fmt) {
            case 'd-m-Y': return dd + '-' + mm + '-' + y;
            case 'd.m.Y': return dd + '.' + mm + '.' + y;
            case 'Y-m-d': return y + '-' + mm + '-' + dd;
            case 'd M Y': return dd + ' ' + MONTHS[m - 1] + ' ' + y;
            default: return dd + '/' + mm + '/' + y;
        }
    }

    return {
        MARGIN: MARGIN, rotBox: rotBox, fitScale: fitScale, clampCentre: clampCentre,
        toAnchor: toAnchor, fromAnchor: fromAnchor, resolve: resolve, preset: preset,
        parsePages: parsePages, pagesLabel: pagesLabel, inkOpacity: inkOpacity,
        imagePage: imagePage, formatDate: formatDate
    };
}));
