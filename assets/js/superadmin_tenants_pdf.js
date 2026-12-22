/**
 * assets/js/superadmin_tenants_pdf.js — super admin: download the tenants list as a PDF
 * (app/superadmin/tenants.php, 2026-12-22).
 *
 * The PDF is real text, drawn in the browser with jsPDF + AutoTable (the same libraries
 * and look as the Customer Visits report), so it lists exactly the tenants the page is
 * showing: the status / industry / country / size filters and the search box all apply.
 *
 *   A4 landscape
 *   - heading: platform name (left), blue title box with what the list shows (right)
 *   - six cards: Tenants, Active, On trial, Suspended, Closed & archived, New this month
 *   - two charts side by side: tenants by plan, and when they last used BMS
 *   - the table: headings repeat on every page, a row is never split across pages
 *   - the standard two-line footer on every page, and the page number
 *
 * SaTenantsPdf.build(report, rows, filters, logo) → jsPDF document (pure: used by the
 * page and by tests). SaTenantsPdf.download(report, rows, filters) loads the libraries
 * on first use, builds and saves the file.
 */
(function (root) {
    'use strict';
    if (root.SaTenantsPdf) return;

    const LIBS = ['https://cdnjs.cloudflare.com/ajax/libs/jspdf/2.5.1/jspdf.umd.min.js',
                  'https://cdnjs.cloudflare.com/ajax/libs/jspdf-autotable/3.8.2/jspdf.plugin.autotable.min.js'];
    let libsP = null;

    function loadScript(src) {
        return new Promise(function (ok, bad) {
            const s = document.createElement('script');
            s.src = src; s.onload = ok; s.onerror = function () { bad(new Error('load ' + src)); };
            document.head.appendChild(s);
        });
    }
    function libs() {
        if (!libsP) {
            libsP = (root.jspdf ? Promise.resolve() : loadScript(LIBS[0]))
                .then(function () { return (root.jspdf && root.jspdf.jsPDF && root.jspdf.jsPDF.API.autoTable) ? null : loadScript(LIBS[1]); })
                .catch(function (e) { libsP = null; throw e; });
        }
        return libsP;
    }

    // Logo → PNG data URL, or null (never blocks the PDF).
    function logoData(url) {
        if (!url) return Promise.resolve(null);
        return new Promise(function (res) {
            const img = new Image();
            const h = setTimeout(function () { res(null); }, 5000);
            const done = function (v) { clearTimeout(h); res(v); };
            img.onload = function () {
                try {
                    const c = document.createElement('canvas');
                    c.width = img.naturalWidth; c.height = img.naturalHeight;
                    c.getContext('2d').drawImage(img, 0, 0);
                    done({ src: c.toDataURL('image/png'), w: img.naturalWidth, h: img.naturalHeight });
                } catch (e) { done(null); }
            };
            img.onerror = function () { done(null); };
            img.src = url;
        });
    }

    // The built-in PDF fonts know Latin-1 only.
    function clean(s) {
        return String(s == null ? '' : s)
            .replace(/[–—]/g, '-').replace(/[‘’]/g, "'").replace(/[“”]/g, '"').replace(/…/g, '...')
            .replace(/[^\x00-\xFF]/g, '');
    }

    const BLUE = [13, 110, 253], BOX = [52, 152, 219], INK = [26, 37, 47], MUTED = [108, 117, 125];
    const STATUS_COLOR = {
        active: [13, 110, 253], trial: [8, 66, 152], suspended: [108, 117, 125],
        archived: [73, 80, 87], deleted: [220, 53, 69]
    };
    // Last used BMS — same day limits as the page's Last Active badge (7 / 30 days).
    const ACTIVITY = [
        { key: 'week',    color: [25, 135, 84],  test: function (d) { return d !== null && d <= 7; } },
        { key: 'month',   color: [255, 193, 7],  test: function (d) { return d !== null && d > 7 && d <= 30; } },
        { key: 'dormant', color: [220, 53, 69],  test: function (d) { return d !== null && d > 30; } },
        { key: 'never',   color: [173, 181, 189], test: function (d) { return d === null; } }
    ];

    /** Counts for the cards and the two charts, from the rows in the PDF. */
    function summarise(rows, thisMonth) {
        const s = { total: rows.length, active: 0, trial: 0, suspended: 0, closed: 0, newMonth: 0, plans: {}, activity: {} };
        ACTIVITY.forEach(function (a) { s.activity[a.key] = 0; });
        rows.forEach(function (r) {
            if (r.status === 'active') s.active++;
            else if (r.status === 'trial') s.trial++;
            else if (r.status === 'suspended') s.suspended++;
            else if (r.status === 'archived' || r.status === 'deleted') s.closed++;
            if (r.created_ym === thisMonth) s.newMonth++;
            s.plans[r.plan] = (s.plans[r.plan] || 0) + 1;
            const a = ACTIVITY.find(function (x) { return x.test(r.idle_days); });
            if (a) s.activity[a.key]++;
        });
        return s;
    }

    function build(R, rows, filters, logo) {
        const L = R.labels, c = clean;
        const { jsPDF } = root.jspdf;
        const doc = new jsPDF({ orientation: 'landscape', unit: 'mm', format: 'a4', compress: true });
        const W = 297, H = 210, M = 10, IW = W - 2 * M, FOOT = 18;
        const s = summarise(rows, R.this_month);

        // ── Heading: platform (left), title box (right) — the BMS print heading ──
        const boxW = 92, boxX = W - M - boxW, leftW = IW - boxW - 6;
        doc.setFont('helvetica', 'bold'); doc.setFontSize(14); doc.setTextColor.apply(doc, BLUE);
        const nameLines = doc.splitTextToSize(c(R.platform.name).toUpperCase(), leftW);
        doc.text(nameLines, M, M + 5);
        let y = M + 5 + (nameLines.length - 1) * 5.5 + 3;
        let infoX = M;
        if (logo) {
            const lh = 13, lw = Math.min(30, lh * logo.w / Math.max(1, logo.h));
            doc.addImage(logo.src, 'PNG', M, y, lw, lh); infoX = M + lw + 3;
        }
        doc.setFont('helvetica', 'normal'); doc.setFontSize(8); doc.setTextColor.apply(doc, INK);
        const info = [];
        if (R.platform.tagline) info.push.apply(info, doc.splitTextToSize(c(R.platform.tagline), leftW - (infoX - M)));
        if (R.platform.website) info.push(c(L.website + ': ' + R.platform.website));
        if (R.platform.email) info.push(c(L.email + ': ' + R.platform.email));
        let iy = y + 3;
        info.forEach(function (line) { doc.text(line, infoX, iy); iy += 3.8; });
        const leftBottom = Math.max(iy - 1, logo ? y + 13 : y);

        const inner = boxW - 8;
        doc.setFont('helvetica', 'bold'); doc.setFontSize(11);
        const tLines = doc.splitTextToSize(c(L.title).toUpperCase(), inner);
        doc.setFont('helvetica', 'normal'); doc.setFontSize(8.5);
        let sub = [];
        (filters.length ? filters : [L.showing + ': ' + L.all]).forEach(function (f) { sub = sub.concat(doc.splitTextToSize(c(f), inner)); });
        sub = sub.concat(doc.splitTextToSize(c(L.date + ': ' + R.today), inner));
        const boxH = 6 + tLines.length * 4.6 + sub.length * 3.9 + 2;
        doc.setFillColor.apply(doc, BOX); doc.roundedRect(boxX, M, boxW, boxH, 2, 2, 'F');
        doc.setTextColor(255, 255, 255);
        let by = M + 6.5;
        doc.setFont('helvetica', 'bold'); doc.setFontSize(11);
        tLines.forEach(function (l) { doc.text(l, boxX + boxW - 4, by, { align: 'right' }); by += 4.6; });
        doc.setFont('helvetica', 'normal'); doc.setFontSize(8.5);
        sub.forEach(function (l) { doc.text(l, boxX + boxW - 4, by, { align: 'right' }); by += 3.9; });

        y = Math.max(leftBottom, M + boxH) + 3;
        doc.setDrawColor.apply(doc, BOX); doc.setLineWidth(0.8); doc.line(M, y, W - M, y);
        y += 4;

        // ── Six cards ──
        const cards = [
            [L.cards.total, s.total], [L.cards.active, s.active], [L.cards.trial, s.trial],
            [L.cards.suspended, s.suspended], [L.cards.closed, s.closed], [L.cards.new_month, s.newMonth]
        ];
        const gap = 2, bw = (IW - gap * (cards.length - 1)) / cards.length;
        doc.setFontSize(7.5);
        const lab = cards.map(function (k) { return doc.splitTextToSize(c(k[0]), bw - 3); });
        const cardH = 8.5 + Math.max.apply(null, lab.map(function (l) { return l.length; })) * 3.1 + 1.5;
        cards.forEach(function (k, i) {
            const x = M + i * (bw + gap);
            doc.setFillColor(231, 240, 255); doc.setDrawColor(182, 204, 254); doc.setLineWidth(0.25);
            doc.roundedRect(x, y, bw, cardH, 1.5, 1.5, 'FD');
            doc.setFont('helvetica', 'bold'); doc.setFontSize(13); doc.setTextColor.apply(doc, BLUE);
            doc.text(String(k[1]), x + bw / 2, y + 6.2, { align: 'center' });
            doc.setFont('helvetica', 'normal'); doc.setFontSize(7.5); doc.setTextColor.apply(doc, INK);
            doc.text(lab[i], x + bw / 2, y + 10.2, { align: 'center' });
        });
        y += cardH + 4;

        // ── Two charts side by side: by plan, and last used BMS ──
        let plans = Object.keys(s.plans).map(function (k) { return [k, s.plans[k]]; })
            .sort(function (a, b) { return b[1] - a[1] || (a[0] < b[0] ? -1 : 1); });
        if (plans.length > 6) {
            const rest = plans.slice(5).reduce(function (a, p) { return a + p[1]; }, 0);
            plans = plans.slice(0, 5).concat([[L.other_plans, rest]]);
        }
        const planBars = plans.map(function (p) { return { label: p[0], value: p[1], color: BLUE }; });
        const actBars = ACTIVITY.map(function (a) { return { label: L.activity[a.key], value: s.activity[a.key], color: a.color }; });
        const pw = (IW - 4) / 2, rowH = 5.2;
        const ph = 11 + Math.max(planBars.length || 1, actBars.length) * rowH + 1.5;
        drawBars(doc, M, y, pw, ph, L.chart_plan, planBars, s.total, L.no_data, rowH);
        drawBars(doc, M + pw + 4, y, pw, ph, L.chart_activity, actBars, s.total, L.no_data, rowH);
        y += ph + 4;

        // ── Table ──
        const cols = [
            // Widths in mm, 277 in all (A4 landscape less the margins), so the table always fits the page.
            ['sno', L.cols.sno, 9, 'center'], ['company', L.cols.company, 39, 'left'], ['subdomain', L.cols.subdomain, 24, 'left'],
            ['plan', L.cols.plan, 22, 'left'], ['status', L.cols.status, 17, 'left'], ['owner', L.cols.owner, 42, 'left'],
            ['phone', L.cols.phone, 25, 'left'], ['country', L.cols.country, 16, 'left'], ['expires', L.cols.expires, 31, 'left'],
            ['last_active', L.cols.last_active, 32, 'left'], ['created', L.cols.created, 20, 'left']
        ];
        const columnStyles = {};
        cols.forEach(function (col, i) { columnStyles[i] = { cellWidth: col[2], halign: col[3] }; });
        const body = rows.map(function (r, i) {
            return [
                String(i + 1),
                c(r.company) + (r.industry ? '\n' + c(r.industry) : ''),
                c(r.subdomain), c(r.plan), c(r.status_text),
                c(r.owner || r.email) + (r.owner && r.email ? '\n' + c(r.email) : ''),
                c(r.phone || '-'), c(r.country || '-'), c(r.expires || '-'), c(r.last_active), c(r.created)
            ];
        });
        const statusCol = 4;
        doc.autoTable({
            startY: y,
            head: [cols.map(function (col) { return c(col[1]); })],
            body: body.length ? body : [[{ content: c(L.empty), colSpan: cols.length, styles: { halign: 'center', textColor: MUTED } }]],
            theme: 'plain', columnStyles: columnStyles, tableWidth: IW,
            margin: { left: M, right: M, top: M, bottom: FOOT },
            styles: { font: 'helvetica', fontSize: 7.5, cellPadding: 1.3, textColor: INK, overflow: 'linebreak', valign: 'top',
                      lineColor: [228, 232, 236], lineWidth: { bottom: 0.2 } },
            headStyles: { fillColor: [52, 73, 94], textColor: 255, fontStyle: 'bold', fontSize: 7.5, valign: 'bottom', lineWidth: 0 },
            alternateRowStyles: { fillColor: [249, 250, 251] },
            showHead: 'everyPage', rowPageBreak: 'avoid',
            didParseCell: function (d) {
                if (d.section !== 'body' || !rows.length) return;
                if (d.column.index === statusCol) {
                    const st = rows[d.row.index] && rows[d.row.index].status;
                    d.cell.styles.fontStyle = 'bold';
                    if (STATUS_COLOR[st]) d.cell.styles.textColor = STATUS_COLOR[st];
                }
            }
        });

        // ── Footer on every page: the standard two lines (includes/print_footer_html.php) ──
        const pages = doc.getNumberOfPages();
        for (let p = 1; p <= pages; p++) {
            doc.setPage(p);
            doc.setDrawColor(222, 226, 230); doc.setLineWidth(0.2); doc.line(M, H - 13, W - M, H - 13);
            doc.setFontSize(7);
            // "This document was Printed by <b>Name</b> - <b>Role</b> on 22 Dec, 2026 at 14:51:32"
            const parts = [[L.printed_by + ' ', 'normal'], [R.printed_by, 'bold'], [' - ', 'normal'],
                           [R.printed_role, 'bold'], [' ' + L.on + ' ' + R.printed_at, 'normal']];
            let fw = 0;
            parts.forEach(function (pt) { doc.setFont('helvetica', pt[1]); fw += doc.getTextWidth(c(pt[0])); });
            let fx = W / 2 - fw / 2;
            doc.setTextColor(44, 62, 80);
            parts.forEach(function (pt) { doc.setFont('helvetica', pt[1]); doc.text(c(pt[0]), fx, H - 9); fx += doc.getTextWidth(c(pt[0])); });
            doc.setFont('helvetica', 'bold'); doc.setTextColor.apply(doc, BOX);
            doc.text(c(R.brand), W / 2, H - 5.5, { align: 'center' });
            doc.setFont('helvetica', 'normal'); doc.setTextColor.apply(doc, MUTED);
            doc.text(c(L.page + ' ' + p + ' ' + L.of + ' ' + pages), W - M, H - 5.5, { align: 'right' });
        }
        return doc;
    }

    /** One chart box: a title, then one horizontal bar per item with "count (percent)". */
    function drawBars(doc, x, y, w, h, title, bars, total, emptyText, rowH) {
        doc.setDrawColor(222, 226, 230); doc.setLineWidth(0.25);
        doc.roundedRect(x, y, w, h, 1.5, 1.5, 'S');
        doc.setFont('helvetica', 'bold'); doc.setFontSize(9); doc.setTextColor.apply(doc, INK);
        doc.text(clean(title), x + 3, y + 5.5);
        let gy = y + 10;
        if (!total || !bars.length) {
            doc.setFont('helvetica', 'normal'); doc.setFontSize(7.5); doc.setTextColor.apply(doc, MUTED);
            doc.text(clean(emptyText), x + w / 2, gy + 3, { align: 'center' });
            return;
        }
        const labelW = 42, valW = 20, x0 = x + 3 + labelW, plotW = w - 6 - labelW - valW;
        const max = Math.max.apply(null, bars.map(function (b) { return b.value; }).concat([1]));
        bars.forEach(function (b) {
            doc.setFont('helvetica', 'normal'); doc.setFontSize(7.5); doc.setTextColor.apply(doc, INK);
            let name = clean(b.label);
            while (name.length > 3 && doc.getTextWidth(name) > labelW - 3) name = name.slice(0, -2);
            if (name !== clean(b.label)) name = name.replace(/\s+$/, '') + '...';
            doc.text(name, x0 - 2, gy + 2.6, { align: 'right' });
            doc.setFillColor(241, 243, 245); doc.roundedRect(x0, gy, plotW, 3.4, 0.6, 0.6, 'F');
            const bw = b.value > 0 ? Math.max(0.8, plotW * b.value / max) : 0;
            if (bw > 0) { doc.setFillColor.apply(doc, b.color); doc.roundedRect(x0, gy, bw, 3.4, 0.6, 0.6, 'F'); }
            const pct = Math.round(b.value * 100 / total);
            doc.setTextColor(73, 80, 87);
            doc.text(b.value + ' (' + pct + '%)', x0 + plotW + 2, gy + 2.6);
            gy += rowH;
        });
    }

    function download(R, rows, filters) {
        return Promise.all([libs(), logoData(R.platform.logo)]).then(function (res) {
            const doc = build(R, rows, filters, res[1]);
            doc.save(R.filename);
        });
    }

    root.SaTenantsPdf = { build: build, download: download, summarise: summarise, clean: clean };
})(typeof window !== 'undefined' ? window : globalThis);
