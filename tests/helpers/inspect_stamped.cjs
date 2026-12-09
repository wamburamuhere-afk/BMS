'use strict';
/**
 * tests/helpers/inspect_stamped.cjs — read a stamped PDF the way a viewer
 * does (pdf.js, the library the stamping screen uses) and report, page by
 * page, where each picture and each piece of text really lands AS SEEN:
 * millimetres from the page's top-left corner, rotation clockwise.
 * An independent check of scripts/stamp_pdf.cjs's placement maths.
 *
 *   node inspect_stamped.cjs <file.pdf>
 *   → {"pages":[{"w","h","images":[{cx,cy,w,h,rot}],"texts":[{str,x,y}]}]}
 */
const fs = require('fs');
const path = require('path');
const root = path.join(__dirname, '..', '..');
const pdfjs = require(path.join(root, 'assets', 'js', 'pdf.min.js'));
pdfjs.GlobalWorkerOptions.workerSrc = path.join(root, 'assets', 'js', 'pdf.worker.min.js');

const MM = 25.4 / 72;
const r2 = v => Math.round(v * 100) / 100;
const mul = (m, n) => [m[0] * n[0] + m[2] * n[1], m[1] * n[0] + m[3] * n[1], m[0] * n[2] + m[2] * n[3],
                       m[1] * n[2] + m[3] * n[3], m[0] * n[4] + m[2] * n[5] + m[4], m[1] * n[4] + m[3] * n[5] + m[5]];

(async () => {
    const doc = await pdfjs.getDocument({ data: new Uint8Array(fs.readFileSync(process.argv[2])), isEvalSupported: false, disableFontFace: true, verbosity: 0 }).promise;
    const O = pdfjs.OPS, out = [];
    for (let i = 1; i <= doc.numPages; i++) {
        const page = await doc.getPage(i), vp = page.getViewport({ scale: 1 });
        const ol = await page.getOperatorList();
        let ctm = [1, 0, 0, 1, 0, 0]; const stack = [], images = [];
        for (let k = 0; k < ol.fnArray.length; k++) {
            const f = ol.fnArray[k], a = ol.argsArray[k];
            if (f === O.save) stack.push(ctm.slice());
            else if (f === O.restore) ctm = stack.pop() || ctm;
            else if (f === O.transform) ctm = mul(ctm, a);
            else if (f === O.paintImageXObject || f === O.paintInlineImageXObject) {
                const pt = (x, y) => vp.convertToViewportPoint(ctm[0] * x + ctm[2] * y + ctm[4], ctm[1] * x + ctm[3] * y + ctm[5]);
                const c = pt(0.5, 0.5), o = pt(0, 0), e = pt(1, 0);
                images.push({
                    cx: r2(c[0] * MM), cy: r2(c[1] * MM),
                    w: r2(Math.hypot(ctm[0], ctm[1]) * MM), h: r2(Math.hypot(ctm[2], ctm[3]) * MM),
                    rot: r2(Math.atan2(e[1] - o[1], e[0] - o[0]) * 180 / Math.PI),
                });
            }
        }
        const tc = await page.getTextContent();
        const texts = tc.items.filter(t => t.str && t.str.trim()).map(t => {
            const p = vp.convertToViewportPoint(t.transform[4], t.transform[5]);
            return { str: t.str, x: r2(p[0] * MM), y: r2(p[1] * MM) };
        });
        out.push({ w: r2(vp.width * MM), h: r2(vp.height * MM), images, texts });
    }
    process.stdout.write(JSON.stringify({ pages: out }));
    process.exit(0);
})().catch(e => { process.stdout.write(JSON.stringify({ error: String(e && e.message || e) })); process.exit(1); });
