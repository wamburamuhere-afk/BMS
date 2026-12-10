'use strict';
/**
 * scripts/stamp_pdf.cjs — Digital Stamp drawing engine (digital_stamp_plan.md §8, §9.1).
 *
 * PHP (core/digital_stamp_engine.php) checks every right and every value and
 * decides where each stamp goes; this script only reads the document, reports
 * its pages, draws what PHP planned and saves. Node 18, no packages: it uses
 * the pdf-lib build the browser already ships (assets/js/pdf-lib.min.js).
 *
 * Usage: node stamp_pdf.cjs <work folder>
 * The two sides talk through files in the work folder (works the same on
 * Linux and Windows, where pipes cannot be waited on with a time limit):
 *   job.json     PHP → Node   { input, output, kind: pdf|jpg|png, image?: {pageW,pageH,x,y,w,h} mm }
 *   info.json    Node → PHP   { pages: [[w_mm, h_mm], ...] } as SEEN (crop box + /Rotate)
 *   plan.json    PHP → Node   { assets: {key: file}, draws: [...] } (see drawOne)
 *   result.json  Node → PHP   { ok: true, bytes } or { ok: false, error, detail }
 * Every position is in millimetres from the top-left corner of the page as
 * seen; rotation is clockwise as seen (the screen's convention).
 */
const fs = require('fs');
const path = require('path');
const PL = require(path.join(__dirname, '..', 'assets', 'js', 'pdf-lib.min.js'));

const MM = 72 / 25.4;               // points per millimetre
const WAIT_PLAN_MS = 300000;         // PHP's own limit is shorter; this only stops an orphan
const work = process.argv[2] || '';

function writeJson(name, obj) {     // atomic: the reader never sees half a file
    const tmp = path.join(work, name + '.part');
    fs.writeFileSync(tmp, JSON.stringify(obj));
    fs.renameSync(tmp, path.join(work, name));
}
function finish(obj) { try { writeJson('result.json', obj); } catch (e) { /* PHP sees the exit */ } process.exit(0); }
function fail(error, detail) { finish({ ok: false, error: error, detail: String(detail || '').slice(0, 300) }); }

function waitFor(file, ms) {
    return new Promise(function (resolve) {
        const until = Date.now() + ms;
        (function tick() {
            if (fs.existsSync(file)) return resolve(true);
            if (Date.now() > until) return resolve(false);
            setTimeout(tick, 40);
        })();
    });
}

/** Page geometry as seen: crop box (falls back to media box) and /Rotate snapped to 0/90/180/270. */
function view(page) {
    const box = page.getCropBox();
    const r = ((Math.round((page.getRotation().angle || 0) / 90) * 90) % 360 + 360) % 360;
    const turned = r === 90 || r === 270;
    return { box: box, r: r, w: (turned ? box.height : box.width) / MM, h: (turned ? box.width : box.height) / MM };
}

/** A point seen at (sx, sy) mm from the page's top-left → PDF user space (points). */
function toPdf(v, sx, sy) {
    const x0 = v.box.x, y0 = v.box.y, W = v.box.width, H = v.box.height;
    const u = sx * MM, t = sy * MM;
    switch (v.r) {              // /Rotate turns the page clockwise when shown
        case 90:  return [x0 + t, y0 + u];
        case 180: return [x0 + W - u, y0 + t];
        case 270: return [x0 + W - t, y0 + H - u];
        default:  return [x0 + u, y0 + H - t];
    }
}

/**
 * pdf-lib turns a drawing around its bottom-left corner, counter-clockwise.
 * Returns that corner so a w×h box turned by `a` degrees has its centre at (px, py).
 */
function cornerFor(px, py, w, h, a) {
    const t = a * Math.PI / 180, c = Math.cos(t), s = Math.sin(t);
    return [px - (w / 2 * c - h / 2 * s), py - (w / 2 * s + h / 2 * c)];
}

function hexRgb(hex) {
    const m = /^#?([0-9a-f]{6})$/i.exec(hex || '');
    const n = m ? parseInt(m[1], 16) : 0x1c3aa0;
    return PL.rgb(((n >> 16) & 255) / 255, ((n >> 8) & 255) / 255, (n & 255) / 255);
}

async function embedFile(doc, file) {
    const b = fs.readFileSync(file);
    if (b[0] === 0x89 && b[1] === 0x50) return doc.embedPng(b);
    if (b[0] === 0xff && b[1] === 0xd8) return doc.embedJpg(b);
    throw new Error('unsupported picture: ' + path.basename(file));
}

/**
 * One stamp on one page.
 * d = { p: page index, cx, cy, w, h (mm, as seen), rot (clockwise °), opacity (0-100),
 *       img: asset key, date: {text, dx, dy, bw, bh, color} | null  (box centre from the
 *       stamp's centre before tilting, box size; mm), sig: {img, w, h} | null }
 */
function drawOne(doc, pages, views, assets, font, d) {
    const page = pages[d.p], v = views[d.p];
    if (!page) throw new Error('page ' + (d.p + 1) + ' missing');
    const a = v.r - d.rot;                                // as seen: page turn + tilt
    const op = Math.max(0, Math.min(1, d.opacity / 100));
    const c = toPdf(v, d.cx, d.cy);
    const W = d.w * MM, H = d.h * MM;
    const k = cornerFor(c[0], c[1], W, H, a);
    page.drawImage(assets[d.img], {
        x: k[0], y: k[1], width: W, height: H, rotate: PL.degrees(a),
        opacity: op, blendMode: PL.BlendMode.Multiply,
    });

    if (d.date && d.date.text) {
        // The date box turns with the stamp: move its centre by the tilt (clockwise as seen).
        const t = d.rot * Math.PI / 180;
        const ux = d.cx + d.date.dx * Math.cos(t) - d.date.dy * Math.sin(t);
        const uy = d.cy + d.date.dx * Math.sin(t) + d.date.dy * Math.cos(t);
        let size = d.date.bh * 0.7 * MM;
        const tw = font.widthOfTextAtSize(d.date.text, size);
        if (tw > d.date.bw * 0.94 * MM) size *= (d.date.bw * 0.94 * MM) / tw;
        const width = font.widthOfTextAtSize(d.date.text, size), capH = size * 0.57;
        const p = toPdf(v, ux, uy);
        const q = cornerFor(p[0], p[1], width, capH, a);
        page.drawText(d.date.text, {
            x: q[0], y: q[1], size: size, font: font, color: hexRgb(d.date.color),
            rotate: PL.degrees(a), opacity: op, blendMode: PL.BlendMode.Multiply,
        });
    }

    if (d.sig) {                                           // pen ink: upright, full strength
        const sw = d.sig.w * MM, sh = d.sig.h * MM;
        const s = cornerFor(c[0], c[1], sw, sh, v.r);
        page.drawImage(assets[d.sig.img], {
            x: s[0], y: s[1], width: sw, height: sh, rotate: PL.degrees(v.r),
            blendMode: PL.BlendMode.Multiply,
        });
    }
}

async function main() {
    if (!work || !fs.existsSync(path.join(work, 'job.json'))) fail('setup', 'no job');
    const job = JSON.parse(fs.readFileSync(path.join(work, 'job.json'), 'utf8'));

    let doc;
    if (job.kind === 'pdf') {
        const bytes = fs.readFileSync(job.input);
        try {
            doc = await PL.PDFDocument.load(bytes, { updateMetadata: false });
        } catch (e) {
            if (e instanceof PL.EncryptedPDFError || /encrypt/i.test(e && e.message)) fail('encrypted', e.message);
            fail('damaged', e && e.message);
        }
        if (doc.isEncrypted) fail('encrypted', 'isEncrypted');
    } else {
        doc = await PL.PDFDocument.create();
        let pic;
        try { pic = await embedFile(doc, job.input); } catch (e) { fail('damaged', e && e.message); }
        const g = job.image;
        const page = doc.addPage([g.pageW * MM, g.pageH * MM]);
        page.drawImage(pic, { x: g.x * MM, y: (g.pageH - g.y - g.h) * MM, width: g.w * MM, height: g.h * MM });
    }

    let pages, views;
    try {                    // a broken file may "open" and only fail when its pages are read
        pages = doc.getPages();
        views = pages.map(view);
    } catch (e) { fail('damaged', e && e.message); }
    if (!pages.length) fail('damaged', 'no pages');
    writeJson('info.json', { pages: views.map(function (v) { return [Math.round(v.w * 10000) / 10000, Math.round(v.h * 10000) / 10000]; }) });

    if (!(await waitFor(path.join(work, 'plan.json'), WAIT_PLAN_MS))) fail('timeout', 'no plan');
    const plan = JSON.parse(fs.readFileSync(path.join(work, 'plan.json'), 'utf8'));
    if (plan.cancel) process.exit(0);

    const assets = {};
    for (const key of Object.keys(plan.assets || {})) assets[key] = await embedFile(doc, plan.assets[key]);
    const font = await doc.embedFont(PL.StandardFonts.CourierBold);
    for (const d of plan.draws || []) drawOne(doc, pages, views, assets, font, d);

    const out = await doc.save({ updateFieldAppearances: false });
    fs.writeFileSync(job.output, out);
    finish({ ok: true, bytes: out.length, pages: pages.length });
}

main().catch(function (e) { fail('engine', (e && (e.stack || e.message)) || e); });
