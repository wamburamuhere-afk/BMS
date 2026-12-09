'use strict';
/**
 * tests/helpers/make_test_docs.cjs — made-up documents for the Digital Stamp
 * engine tests (tests/test_digital_stamp_engine_cli.php). Node 18, pdf-lib from
 * assets/js. Usage: node make_test_docs.cjs <out folder>
 *
 *   mixed.pdf       8 pages: A4, A4 landscape, US Letter, /Rotate 90, A6,
 *                   /Rotate 180, /Rotate 270, A4 with a crop box offset from the media box
 *   one.pdf         one A4 page
 *   compressed.pdf  one page saved with object streams (as Word exports are)
 *   encrypted.pdf   carries an /Encrypt dictionary (as password/owner-locked PDFs do)
 *   damaged.pdf     a PDF header followed by junk
 *   fake.pdf        a text file named .pdf
 *   notes.docx      a zip-like file (a Word document)
 */
const fs = require('fs');
const path = require('path');
const PL = require(path.join(__dirname, '..', '..', 'assets', 'js', 'pdf-lib.min.js'));
const out = process.argv[2];
const mm = v => v * 72 / 25.4;

async function textPage(doc, font, label, w, h) {
    const p = doc.addPage([mm(w), mm(h)]);
    p.drawText(label, { x: mm(12), y: mm(h) - mm(18), size: 14, font });
    for (let y = mm(h) - mm(30), n = 0; y > mm(15) && n < 40; y -= mm(7), n++) {
        p.drawText('Line ' + (n + 1) + ': sample text of the document.', { x: mm(12), y, size: 9, font, color: PL.rgb(0.2, 0.2, 0.2) });
    }
    return p;
}

function rawPdf(objects, trailerExtra) {
    let s = '%PDF-1.4\n'; const offs = [];
    objects.forEach((o, i) => { offs.push(Buffer.byteLength(s, 'latin1')); s += (i + 1) + ' 0 obj\n' + o + '\nendobj\n'; });
    const x = Buffer.byteLength(s, 'latin1');
    s += 'xref\n0 ' + (objects.length + 1) + '\n0000000000 65535 f \n';
    offs.forEach(o => { s += String(o).padStart(10, '0') + ' 00000 n \n'; });
    s += 'trailer\n<< /Size ' + (objects.length + 1) + ' /Root 1 0 R ' + (trailerExtra || '') + ' >>\nstartxref\n' + x + '\n%%EOF\n';
    return Buffer.from(s, 'latin1');
}

(async () => {
    fs.mkdirSync(out, { recursive: true });
    const doc = await PL.PDFDocument.create();
    const font = await doc.embedFont(PL.StandardFonts.Helvetica);
    await textPage(doc, font, 'Page 1 - A4 portrait', 210, 297);
    await textPage(doc, font, 'Page 2 - A4 landscape', 297, 210);
    await textPage(doc, font, 'Page 3 - US Letter', 215.9, 279.4);
    (await textPage(doc, font, 'Page 4 - A4 /Rotate 90', 210, 297)).setRotation(PL.degrees(90));
    await textPage(doc, font, 'Page 5 - A6', 105, 148);
    (await textPage(doc, font, 'Page 6 - A4 /Rotate 180', 210, 297)).setRotation(PL.degrees(180));
    (await textPage(doc, font, 'Page 7 - A4 /Rotate 270', 210, 297)).setRotation(PL.degrees(270));
    const p8 = await textPage(doc, font, 'Page 8 - crop box', 210, 297);
    p8.setCropBox(mm(20), mm(30), mm(170), mm(240));          // seen as 170 x 240 mm
    fs.writeFileSync(path.join(out, 'mixed.pdf'), await doc.save());

    const one = await PL.PDFDocument.create();
    await textPage(one, await one.embedFont(PL.StandardFonts.Helvetica), 'One page', 210, 297);
    fs.writeFileSync(path.join(out, 'one.pdf'), await one.save({ useObjectStreams: false }));

    const comp = await PL.PDFDocument.create();
    await textPage(comp, await comp.embedFont(PL.StandardFonts.Helvetica), 'Compressed', 210, 297);
    fs.writeFileSync(path.join(out, 'compressed.pdf'), await comp.save({ useObjectStreams: true }));

    fs.writeFileSync(path.join(out, 'encrypted.pdf'), rawPdf([
        '<< /Type /Catalog /Pages 2 0 R >>',
        '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
        '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] >>',
        '<< /Filter /Standard /V 1 /R 2 /O <' + 'ab'.repeat(32) + '> /U <' + 'cd'.repeat(32) + '> /P -4 >>',
    ], '/Encrypt 4 0 R /ID [<' + '01'.repeat(16) + '> <' + '01'.repeat(16) + '>]'));
    // Page limit: 300 pages is allowed, 301 is not.
    for (const n of [300, 301]) {
        const big = await PL.PDFDocument.create();
        for (let i = 0; i < n; i++) big.addPage([595.28, 841.89]);
        fs.writeFileSync(path.join(out, 'pages' + n + '.pdf'), await big.save());
    }
    fs.writeFileSync(path.join(out, 'damaged.pdf'), Buffer.concat([Buffer.from('%PDF-1.7\n'), Buffer.alloc(5000, 7)]));
    fs.writeFileSync(path.join(out, 'fake.pdf'), 'This is plain text, not a PDF.\n');
    fs.writeFileSync(path.join(out, 'notes.docx'), Buffer.concat([Buffer.from('PK\x03\x04'), Buffer.alloc(200, 1)]));
    console.log('ok');
})().catch(e => { console.error(e); process.exit(1); });
