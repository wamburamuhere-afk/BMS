/*
 * Digital Stamp — the stamping screen (digital_stamp_plan.md §7.3).
 *
 * The browser only previews: it shows the document (pdf.js) and the stamp
 * PREVIEWS, lets the user place them, and sends the placement instructions
 * with the file. The server re-checks everything and applies the real stamp.
 * Placement maths: DSG (assets/js/digital_stamp_geom.js), the same rules the
 * server uses. All positions are in millimetres on the page as it is seen.
 */
document.addEventListener('DOMContentLoaded', function () {
    'use strict';
    var CFG = window.DST_CFG, T = CFG.T, G = window.DSG;
    if (!CFG || !G || !document.getElementById('dstStep1')) return;
    if (window.pdfjsLib) pdfjsLib.GlobalWorkerOptions.workerSrc = CFG.worker;

    var $ = window.jQuery;
    var ZOOMS = [0.5, 0.75, 1, 1.25, 1.5, 2, 3];
    var S = {
        file: null, kind: null, name: '', pdf: null, img: null, imgUrl: null, count: 0,
        sizes: {}, page: 1, zoom: 2, px: 1,     // px = screen pixels per mm on the current page
        stamps: [], byId: {}, sigs: [], marks: [], active: -1, uid: 0, renderTask: null, busy: false
    };

    function fmt(s) { var a = arguments; return String(s).replace(/%(\d)/g, function (m, i) { return a[+i] !== undefined ? a[+i] : m; }); }
    function esc(s) { return $('<div>').text(s == null ? '' : String(s)).html(); }
    function show(id) { ['dstLoading', 'dstNoStamp', 'dstStep1', 'dstStep2', 'dstStep3'].forEach(function (x) { document.getElementById(x).classList.toggle('d-none', x !== id); }); bar(id === 'dstStep2'); }
    function alertMsg(text, icon) { return Swal.fire({ icon: icon || 'error', text: text, confirmButtonColor: '#0d6efd' }); }
    function today() { var d = new Date(); return d.getFullYear() + '-' + ('0' + (d.getMonth() + 1)).slice(-2) + '-' + ('0' + d.getDate()).slice(-2); }
    function mark() { return S.marks[S.active] || null; }
    function stampOf(m) { return m ? S.byId[m.stampId] : null; }
    function heightOf(m) { var s = stampOf(m); return s ? m.w * s.height_mm / s.width_mm : m.w; }

    // ── Phone action bar: sits above the app's bottom menu when that is shown ──
    function bar(on) {
        var b = document.getElementById('dstBar');
        b.classList.toggle('show', on);
        document.getElementById('dstPage').classList.toggle('has-bar', on);
        var nav = document.querySelector('.bms-bnav');
        b.style.bottom = (on && nav && nav.offsetParent !== null) ? nav.offsetHeight + 'px' : '0px';
    }
    window.addEventListener('resize', function () { bar(document.getElementById('dstBar').classList.contains('show')); });

    // ── Stamps this user may use, and their own signatures ────────────────────
    $.getJSON(CFG.libraryApi, { action: 'list', status: 'active' }).done(function (res) {
        S.stamps = (res.stamps || []).filter(function (s) { return s.status === 'active'; });
        S.stamps.forEach(function (s) { S.byId[s.stamp_id] = s; });
        if (!S.stamps.length) { show('dstNoStamp'); return; }
        var $sel = $('#dstStampSel').empty();
        S.stamps.forEach(function (s) { $sel.append(new Option(s.name + ' — ' + s.width_mm + ' × ' + s.height_mm + ' mm', s.stamp_id)); });
        if ($.fn.select2) $sel.select2({ theme: 'bootstrap-5', width: '100%', minimumResultsForSearch: 8, dropdownParent: $('#dstPanel') });
        show('dstStep1');
    }).fail(function (x) { show('dstNoStamp'); if (x.status !== 403) alertMsg(T.error); });

    $.getJSON(CFG.stampApi, { action: 'signatures' }).done(function (res) {
        S.sigs = res.signatures || [];
        var $s = $('#dstSig');
        S.sigs.forEach(function (g) { $s.append(new Option(g.label, g.id)); });
        $('#dstNoSig').toggleClass('d-none', S.sigs.length > 0);
        $s.prop('disabled', !S.sigs.length);
    });

    // ── Step 1: choose a file ─────────────────────────────────────────────────
    var drop = document.getElementById('dstDrop');
    ['dragenter', 'dragover'].forEach(function (ev) { drop.addEventListener(ev, function (e) { e.preventDefault(); drop.classList.add('over'); }); });
    ['dragleave', 'drop'].forEach(function (ev) { drop.addEventListener(ev, function (e) { e.preventDefault(); drop.classList.remove('over'); }); });
    drop.addEventListener('drop', function (e) { var f = e.dataTransfer && e.dataTransfer.files[0]; if (f) openFile(f); });
    document.getElementById('dstFile').addEventListener('change', function () { if (this.files[0]) openFile(this.files[0]); this.value = ''; });

    function sniff(f) {
        return f.slice(0, 8).arrayBuffer().then(function (b) {
            var u = new Uint8Array(b);
            if (u[0] === 0x25 && u[1] === 0x50 && u[2] === 0x44 && u[3] === 0x46) return 'pdf';               // %PDF
            if (u[0] === 0xFF && u[1] === 0xD8 && u[2] === 0xFF) return 'jpg';
            if (u[0] === 0x89 && u[1] === 0x50 && u[2] === 0x4E && u[3] === 0x47) return 'png';
            return null;
        });
    }

    function openFile(f) {
        if (S.busy) return;
        if (/\.(docx?|xlsx?|pptx?|odt|ods|rtf)$/i.test(f.name)) { alertMsg(T.wordFile, 'info'); return; }
        if (f.size > CFG.maxBytes) { alertMsg(T.tooBig); return; }
        S.busy = true; $('#dstOpening').removeClass('d-none');
        sniff(f).then(function (kind) {
            if (!kind) throw { msg: T.badType };
            if (kind === 'pdf') {
                return f.arrayBuffer().then(function (buf) { return pdfjsLib.getDocument({ data: buf, isEvalSupported: false }).promise; })
                    .then(function (pdf) {
                        if (pdf.numPages > CFG.maxPages) { pdf.destroy(); throw { msg: T.tooManyPages }; }
                        return pdf.getMetadata().catch(function () { return { info: {} }; }).then(function (meta) {
                            var info = (meta && meta.info) || {};
                            // Locked against changes (opens without a password, but must not be altered).
                            if (info.EncryptFilterName) { pdf.destroy(); throw { msg: T.locked }; }
                            if (!info.IsSignaturesPresent) return { kind: 'pdf', pdf: pdf, count: pdf.numPages };
                            return Swal.fire({ icon: 'warning', text: T.signedPdf, showCancelButton: true, confirmButtonText: T.stampAnyway,
                                cancelButtonText: T.cancel, confirmButtonColor: '#0d6efd', cancelButtonColor: '#6c757d' }).then(function (r) {
                                if (!r.isConfirmed) { pdf.destroy(); throw { quiet: true }; }
                                return { kind: 'pdf', pdf: pdf, count: pdf.numPages };
                            });
                        });
                    }, function (err) { throw { msg: err && err.name === 'PasswordException' ? T.password : T.damaged }; });
            }
            var url = URL.createObjectURL(f);
            return new Promise(function (ok, no) {
                var im = new Image();
                im.onload = function () { ok({ kind: 'image', img: im, url: url, count: 1 }); };
                im.onerror = function () { URL.revokeObjectURL(url); no({ msg: T.damaged }); };
                im.src = url;
            });
        }).then(function (doc) {
            reset();
            S.file = f; S.name = f.name; S.kind = doc.kind; S.pdf = doc.pdf || null; S.img = doc.img || null; S.imgUrl = doc.url || null;
            S.count = doc.count; S.page = 1; S.zoom = 2;
            $('#dstDocName').text(f.name).attr('title', f.name);
            show('dstStep2');
            buildThumbs();
            return goTo(1).then(function () { addMark(); });
        }).catch(function (e) { if (!(e && e.quiet)) alertMsg((e && e.msg) || T.damaged); })
          .then(function () { S.busy = false; $('#dstOpening').addClass('d-none'); });
    }

    function reset() {
        if (S.renderTask) { try { S.renderTask.cancel(); } catch (e) {} }
        if (S.pdf) S.pdf.destroy();
        if (S.imgUrl) URL.revokeObjectURL(S.imgUrl);
        if (thumbObs) thumbObs.disconnect();
        S.pdf = S.img = S.imgUrl = S.file = null; S.sizes = {}; S.marks = []; S.active = -1;
        $('#dstThumbs').empty(); $('#dstOverlay').empty(); $('#dstMarks').empty();
    }

    // ── Pages: size, drawing, thumbnails ──────────────────────────────────────
    function pageSize(n) {
        if (S.sizes[n]) return Promise.resolve(S.sizes[n]);
        if (S.kind === 'image') {
            var ip = G.imagePage(S.img.naturalWidth, S.img.naturalHeight);
            S.sizes[1] = { w: ip.pageW, h: ip.pageH, ip: ip };
            return Promise.resolve(S.sizes[1]);
        }
        return S.pdf.getPage(n).then(function (p) {
            var vp = p.getViewport({ scale: 1 });        // includes the page's own rotation and crop
            S.sizes[n] = { w: vp.width * 25.4 / 72, h: vp.height * 25.4 / 72 };
            return S.sizes[n];
        });
    }

    function drawInto(canvas, n, cssW) {
        var dpr = Math.min(window.devicePixelRatio || 1, 2);
        return pageSize(n).then(function (sz) {
            var cssH = cssW * sz.h / sz.w, pw = Math.min(4096, Math.round(cssW * dpr)), ph = Math.round(pw * sz.h / sz.w);
            canvas.width = pw; canvas.height = ph;
            var ctx = canvas.getContext('2d');
            ctx.fillStyle = '#fff'; ctx.fillRect(0, 0, pw, ph);
            if (S.kind === 'image') {
                var k = pw / sz.w, ip = sz.ip;
                ctx.drawImage(S.img, ip.x * k, ip.y * k, ip.w * k, ip.h * k);
                return { cssW: cssW, cssH: cssH, task: null };
            }
            return S.pdf.getPage(n).then(function (p) {
                var vp1 = p.getViewport({ scale: 1 });
                var task = p.render({ canvasContext: ctx, viewport: p.getViewport({ scale: pw / vp1.width }) });
                return { cssW: cssW, cssH: cssH, task: task };
            });
        });
    }

    function goTo(n) {
        n = Math.max(1, Math.min(S.count, n));
        S.page = n;
        $('#dstPageNo').text(n + ' / ' + S.count);
        $('#dstPrev').prop('disabled', n <= 1); $('#dstNextPg').prop('disabled', n >= S.count);
        $('#dstThumbs .dst-thumb').removeClass('on').filter('[data-p="' + n + '"]').addClass('on').each(function () {
            this.scrollIntoView({ block: 'nearest', inline: 'nearest' });
        });
        return render();
    }

    /** Desktop: the viewer and the page strip fill the window below them (banners vary). */
    function fitViewer() {
        var viewer = document.getElementById('dstViewer'), th = document.getElementById('dstThumbs');
        if (window.innerWidth < 992) { viewer.style.height = ''; th.style.height = ''; return; }
        var top = viewer.getBoundingClientRect().top + window.scrollY;
        var h = Math.max(360, window.innerHeight - top - 36) + 'px';
        viewer.style.height = h; th.style.height = h;
    }

    function render() {
        var viewer = document.getElementById('dstViewer'), wrap = document.getElementById('dstPageWrap');
        fitViewer();
        if (S.renderTask) { try { S.renderTask.cancel(); } catch (e) {} S.renderTask = null; }
        var n = S.page;
        return pageSize(n).then(function (sz) {
            // "Fit": desktop = the whole page in view; phone = the full width (scroll down the page).
            var fitW = viewer.clientWidth - 24;
            if (window.innerWidth >= 992) fitW = Math.min(fitW, (viewer.clientHeight - 24) * sz.w / sz.h);
            fitW = Math.max(160, fitW);
            return drawInto(document.getElementById('dstCanvas'), n, fitW * ZOOMS[S.zoom]);
        }).then(function (r) {
            if (n !== S.page) return;
            wrap.style.width = r.cssW + 'px'; wrap.style.height = r.cssH + 'px';
            S.px = r.cssW / S.sizes[n].w;
            layout(); sizeText();
            if (r.task) { S.renderTask = r.task; return r.task.promise.catch(function () {}); }
        });
    }
    var thumbObs = null;
    function buildThumbs() {
        var box = document.getElementById('dstThumbs');
        thumbObs = 'IntersectionObserver' in window ? new IntersectionObserver(function (ents) {
            ents.forEach(function (e) {
                if (!e.isIntersecting) return;
                var el = e.target; thumbObs.unobserve(el);
                var c = el.querySelector('canvas');
                drawInto(c, +el.dataset.p, 66).then(function (r) { c.style.width = r.cssW + 'px'; if (r.task) r.task.promise.catch(function () {}); });
            });
        }, { root: box, rootMargin: '200px' }) : null;
        for (var i = 1; i <= S.count; i++) {
            var d = document.createElement('div');
            d.className = 'dst-thumb'; d.dataset.p = i;
            d.innerHTML = '<span class="dst-dot"></span><div class="dst-tbox"><canvas></canvas></div><div>' + i + '</div>';
            box.appendChild(d);
            if (thumbObs) thumbObs.observe(d); else drawInto(d.querySelector('canvas'), i, 66);
        }
    }
    $('#dstThumbs').on('click', '.dst-thumb', function () { goTo(+this.dataset.p); });
    $('#dstPrev').on('click', function () { goTo(S.page - 1); });
    $('#dstNextPg').on('click', function () { goTo(S.page + 1); });
    $('#dstZoomIn').on('click', function () { if (S.zoom < ZOOMS.length - 1) { S.zoom++; render(); } });
    $('#dstZoomOut').on('click', function () { if (S.zoom > 0) { S.zoom--; render(); } });
    $('#dstZoomFit').on('click', function () { S.zoom = 2; render(); });
    var rz = null;
    window.addEventListener('resize', function () { if (!S.count || $('#dstStep2').hasClass('d-none')) return; clearTimeout(rz); rz = setTimeout(render, 150); });

    // ── Placements ────────────────────────────────────────────────────────────
    function pagesOf(m) { return G.parsePages(m.pagesMode, m.custom, m.pageAt, S.count); }
    function lastKey(id) { return 'dst_last_' + CFG.userId + '_' + id; }
    function remember(m) {
        try { localStorage.setItem(lastKey(m.stampId), JSON.stringify({ anchor: m.anchor, dx: m.dx, dy: m.dy, rot: m.rot, ink: m.ink })); } catch (e) {}
    }
    function placeDefault(m) {
        var saved = null;
        try { saved = JSON.parse(localStorage.getItem(lastKey(m.stampId)) || 'null'); } catch (e) {}
        if (saved && /^[tb][lr]$/.test(saved.anchor) && isFinite(saved.dx) && isFinite(saved.dy)) {
            m.anchor = saved.anchor; m.dx = +saved.dx; m.dy = +saved.dy;
            if (isFinite(saved.rot)) m.rot = Math.max(-10, Math.min(10, Math.round(saved.rot)));
            if (/^(light|normal|firm)$/.test(saved.ink)) m.ink = saved.ink;
            return;
        }
        var sz = S.sizes[S.page], c = G.preset('br', m.w, heightOf(m), m.rot, sz.w, sz.h), a = G.toAnchor(c.cx, c.cy, sz.w, sz.h);
        m.anchor = a.anchor; m.dx = a.dx; m.dy = a.dy;
    }

    function addMark() {
        var prev = mark(), st = prev ? stampOf(prev) : S.stamps[0];
        var m = { uid: ++S.uid, stampId: st.stamp_id, w: st.width_mm, rot: -3, ink: 'normal', anchor: 'br', dx: 30, dy: 30,
                  pagesMode: 'this', custom: '', pageAt: S.page, dateOn: !!st.date_box, date: today(), sigId: '' };
        placeDefault(m);
        avoidOthers(m);
        S.marks.push(m); S.active = S.marks.length - 1;
        refresh();
    }

    /** A new stamp must not land on top of another one on this page: use the first free corner. */
    function avoidOthers(m) {
        var sz = S.sizes[S.page]; if (!sz) return;
        var others = S.marks.filter(function (o) { return onThisPage(o); }).map(function (o) { return G.resolve(geomOf(o), sz.w, sz.h); });
        var clash = function (c, w) { return others.some(function (o) { return Math.abs(o.cx - c.cx) < (o.w + w) / 2 && Math.abs(o.cy - c.cy) < (o.h + w) / 2; }); };
        var h = heightOf(m), here = G.resolve(geomOf(m), sz.w, sz.h);
        if (!clash(here, Math.max(m.w, h))) return;
        var names = ['br', 'bl', 'tr', 'tl', 'bc', 'tc', 'mr', 'ml', 'c'];
        for (var i = 0; i < names.length; i++) {
            var c = G.preset(names[i], m.w, h, m.rot, sz.w, sz.h);
            if (!clash(c, Math.max(m.w, h))) { var a = G.toAnchor(c.cx, c.cy, sz.w, sz.h); m.anchor = a.anchor; m.dx = a.dx; m.dy = a.dy; return; }
        }
    }

    function removeMark(i) {
        S.marks.splice(i, 1);
        if (S.active >= S.marks.length) S.active = S.marks.length - 1;
        refresh();
    }

    /** Everything that depends on the placements. */
    function refresh() { listMarks(); fillEditor(); layout(); dots(); }

    function dots() {
        var on = {};
        S.marks.forEach(function (m) { pagesOf(m).pages.forEach(function (p) { on[p] = 1; }); });
        $('#dstThumbs .dst-thumb').each(function () { this.classList.toggle('has', !!on[this.dataset.p]); });
    }

    function pagesText(m) {
        var r = pagesOf(m);
        if (r.error === 'empty') return { ok: false, text: T.pagesEmpty };
        if (r.error === 'format') return { ok: false, text: T.pagesFormat };
        if (r.error) return { ok: false, text: fmt(T.pagesRange, S.count) };
        return { ok: true, text: r.pages.length > 12 ? fmt(T.onPagesN, r.pages.length) : fmt(T.onPages, G.pagesLabel(r.pages)), pages: r.pages };
    }

    function listMarks() {
        var $l = $('#dstMarks').empty();
        S.marks.forEach(function (m, i) {
            var s = stampOf(m), p = pagesText(m);
            $l.append('<div class="list-group-item d-flex align-items-center gap-2 py-2' + (i === S.active ? ' active-mark' : '') + '" data-i="' + i + '" role="button">'
                + '<span class="badge rounded-pill text-bg-primary">' + (i + 1) + '</span>'
                + '<div class="flex-grow-1 min-w-0"><div class="text-truncate fw-semibold">' + esc(s ? s.name : '?') + '</div>'
                + '<div class="small ' + (p.ok ? 'text-muted' : 'text-danger') + ' text-truncate">' + esc(p.text) + '</div></div>'
                + '<button class="btn btn-sm btn-outline-danger border-0" data-rm="' + i + '" aria-label="' + esc(T.remove) + '" title="' + esc(T.remove) + '"><i class="bi bi-trash"></i></button></div>');
        });
        $('#dstEditor').toggle(S.marks.length > 0);
        $('#dstAddMark').html('<i class="bi bi-plus-lg me-1"></i>' + esc(S.marks.length ? T.addMore : T.addFirst));
    }
    $('#dstMarks').on('click', '[data-rm]', function (e) { e.stopPropagation(); removeMark(+this.dataset.rm); })
        .on('click', '.list-group-item', function () {
            S.active = +this.dataset.i; refresh();
            var r = pagesOf(mark());
            if (!r.error && r.pages.indexOf(S.page) < 0) goTo(r.pages[0]);
        });
    $('#dstAddMark').on('click', addMark);

    function fillEditor() {
        var m = mark(); if (!m) return;
        var s = stampOf(m);
        $('#dstStampSel').val(m.stampId).trigger('change.select2');
        $('#dstWidth').val(m.w);
        $('#dstTilt').val(m.rot); $('#dstTiltVal').text(m.rot);
        $('input[name="dstInkLv"][value="' + m.ink + '"]').prop('checked', true);
        $('#dstPagesMode option[value="this"]').text(fmt(T.thisPage, m.pageAt));
        $('#dstPagesMode').val(m.pagesMode);
        $('#dstPagesCustom').toggleClass('d-none', m.pagesMode !== 'custom').val(m.custom);
        var p = pagesText(m);
        $('#dstPagesTxt').text(p.text).toggleClass('text-danger', !p.ok).toggleClass('text-muted', p.ok);
        $('#dstDateWrap').toggle(!!(s && s.date_box));
        $('#dstDateOn').prop('checked', m.dateOn); $('#dstDate').val(m.date).toggleClass('d-none', !m.dateOn);
        $('#dstSig').val(m.sigId);
        sizeText();
        notHere();
    }

    function sizeText() {
        var m = mark(), s = stampOf(m); if (!m || !s) return;
        var sz = S.sizes[S.page], r = sz ? G.resolve(geomOf(m), sz.w, sz.h) : null;
        var w = Math.round(m.w * 10) / 10, h = Math.round(heightOf(m) * 10) / 10;
        var txt = CFG.canResize ? fmt(T.size, w, h) : fmt(T.sizeFixed, w, h);
        if (r && r.scale < 1 && onThisPage(m)) txt += ' ' + T.shrunk;
        $('#dstSizeTxt').text(txt);
    }

    function onThisPage(m) { return pagesOf(m).pages.indexOf(S.page) >= 0; }
    function notHere() {
        var m = mark(); if (!m) return;
        var r = pagesOf(m), here = !r.error && r.pages.indexOf(S.page) >= 0;
        $('#dstNotHere').toggle(!here && !r.error);
        if (!here && !r.error) $('#dstNotHereTxt').text(r.pages.length === 1 ? fmt(T.notHere, r.pages[0]) : T.notHereMany);
    }
    $('#dstGoTo').on('click', function () { var r = pagesOf(mark()); if (!r.error) goTo(r.pages[0]); });

    function geomOf(m) { return { anchor: m.anchor, dx: m.dx, dy: m.dy, w: m.w, h: heightOf(m), rot: m.rot }; }

    // ── Drawing the stamps over the page ──────────────────────────────────────
    var measureCtx = document.createElement('canvas').getContext('2d');
    function layout() {
        var ov = document.getElementById('dstOverlay'), sz = S.sizes[S.page];
        $(ov).empty();
        if (!sz) return;
        var px = S.px;
        S.marks.forEach(function (m, i) {
            if (!onThisPage(m)) return;
            var s = stampOf(m), r = G.resolve(geomOf(m), sz.w, sz.h);
            var el = document.createElement('div');
            el.className = 'dst-mark ' + (i === S.active ? 'active' : 'other') + (CFG.canResize ? ' resizable' : '');
            el.dataset.i = i;
            el.style.cssText = 'left:' + ((r.cx - r.w / 2) * px) + 'px;top:' + ((r.cy - r.h / 2) * px) + 'px;width:' + (r.w * px) + 'px;height:' + (r.h * px)
                + 'px;transform:rotate(' + m.rot + 'deg);';
            var op = G.inkOpacity(m.ink, s.default_opacity) / 100;
            el.innerHTML = '<img class="dst-ink" alt="" draggable="false" style="opacity:' + op + '" src="' + esc(s.preview_url) + '">';
            if (m.dateOn && s.date_box && m.date) {
                var parts = m.date.split('-'), txt = G.formatDate(s.date_format, +parts[0], +parts[1], +parts[2]);
                var bw = s.date_box.w * r.w * px, bh = s.date_box.h * r.h * px, fs = bh * 0.7;
                measureCtx.font = '700 ' + fs + 'px "Courier New", Courier, monospace';
                var tw = measureCtx.measureText(txt).width;
                if (tw > bw * 0.94) fs *= bw * 0.94 / tw;
                var d = document.createElement('div');
                d.className = 'dst-date'; d.textContent = txt;
                d.style.cssText = 'left:' + (s.date_box.x * 100) + '%;top:' + (s.date_box.y * 100) + '%;width:' + (s.date_box.w * 100) + '%;height:' + (s.date_box.h * 100)
                    + '%;font-size:' + fs + 'px;color:' + s.ink_color + ';opacity:' + op;
                el.appendChild(d);
            }
            el.insertAdjacentHTML('beforeend', '<span class="dst-handle" aria-hidden="true"></span>');
            ov.appendChild(el);
            if (m.sigId) {
                var g = S.sigs.filter(function (x) { return String(x.id) === String(m.sigId); })[0];
                if (g) {
                    var sw = r.w * 0.6 * px, sig = document.createElement('img');
                    sig.className = 'dst-sig'; sig.src = g.preview_url; sig.alt = '';
                    sig.style.cssText = 'width:' + sw + 'px;left:' + (r.cx * px - sw / 2) + 'px;top:' + (r.cy * px) + 'px;transform:translateY(-50%)';
                    ov.appendChild(sig);
                }
            }
        });
    }

    // Choose another placement by tapping it.
    $('#dstOverlay').on('pointerdown', '.dst-mark.other', function () { S.active = +this.dataset.i; refresh(); });

    // Move: drag (mouse or finger). The centre is kept on the page.
    interact('#dstOverlay .dst-mark.active').draggable({
        ignoreFrom: '.dst-handle',
        listeners: {
            move: function (e) {
                var m = mark(), sz = S.sizes[S.page]; if (!m || !sz) return;
                var r = G.resolve(geomOf(m), sz.w, sz.h);
                var c = G.clampCentre(r.cx + e.dx / S.px, r.cy + e.dy / S.px, r.w, r.h, m.rot, sz.w, sz.h);
                var a = G.toAnchor(c.cx, c.cy, sz.w, sz.h);
                m.anchor = a.anchor; m.dx = a.dx; m.dy = a.dy;
                e.target.style.left = ((c.cx - r.w / 2) * S.px) + 'px';
                e.target.style.top = ((c.cy - r.h / 2) * S.px) + 'px';
                var sig = e.target.nextElementSibling;
                if (sig && sig.classList.contains('dst-sig')) { sig.style.left = (c.cx * S.px - sig.offsetWidth / 2) + 'px'; sig.style.top = (c.cy * S.px) + 'px'; }
            },
            end: function () { var m = mark(); if (m) remember(m); layout(); }
        }
    });

    // Resize (managers only): the size follows how far the handle is pulled from
    // the stamp's centre, relative to where the drag started; shape kept.
    if (CFG.canResize) {
        var rs = null;
        var distFromCentre = function (e) {
            var m = mark(), sz = S.sizes[S.page], rect = document.getElementById('dstPageWrap').getBoundingClientRect();
            var r = G.resolve(geomOf(m), sz.w, sz.h);
            var x = (e.clientX - rect.left) / S.px - r.cx, y = (e.clientY - rect.top) / S.px - r.cy;
            return Math.max(1, Math.sqrt(x * x + y * y));
        };
        interact('#dstOverlay .dst-mark.active .dst-handle').draggable({
            listeners: {
                start: function (e) {
                    // Measured from the handle itself: the start event already carries a moved pointer.
                    var m = mark(); if (!m || !S.sizes[S.page]) return;
                    var hr = e.target.getBoundingClientRect();
                    rs = { w: m.w, d: distFromCentre({ clientX: hr.left + hr.width / 2, clientY: hr.top + hr.height / 2 }) };
                },
                move: function (e) {
                    var m = mark(); if (!m || !rs || !S.sizes[S.page]) return;
                    setWidth(rs.w * distFromCentre(e) / rs.d, true);
                },
                end: function () { rs = null; layout(); fillEditor(); }
            }
        });
    }

    function setWidth(w, live) {
        var m = mark(), s = stampOf(m); if (!m) return;
        var maxW = s ? 200 * Math.min(1, s.width_mm / s.height_mm) : 200;   // neither side over 200 mm
        m.w = Math.round(Math.max(10, Math.min(maxW, w)) * 2) / 2;
        $('#dstWidth').val(m.w); sizeText();
        if (live) layout();
    }

    // ── Settings ──────────────────────────────────────────────────────────────
    $('#dstStampSel').on('change', function () {
        var m = mark(), s = S.byId[this.value]; if (!m || !s || m.stampId === s.stamp_id) return;
        m.stampId = s.stamp_id; m.w = s.width_mm;            // each stamp has its own real size
        m.dateOn = !!s.date_box;
        refresh();
    });
    $('#dstPosGrid').on('click', '[data-pos]', function () {
        var m = mark(), sz = S.sizes[S.page]; if (!m || !sz) return;
        if (!onThisPage(m)) { var r = pagesOf(m); if (!r.error) goTo(r.pages[0]).then(function () { $('[data-pos="' + this.dataset.pos + '"]').trigger('click'); }.bind(this)); return; }
        var c = G.preset(this.dataset.pos, m.w, heightOf(m), m.rot, sz.w, sz.h), a = G.toAnchor(c.cx, c.cy, sz.w, sz.h);
        m.anchor = a.anchor; m.dx = a.dx; m.dy = a.dy; remember(m); layout();
    });
    $('#dstWidth').on('change', function () { setWidth(parseFloat(this.value) || 0, true); });
    $('#dstWidthReset').on('click', function () { var s = stampOf(mark()); if (s) setWidth(s.width_mm, true); });
    $('#dstTilt').on('input', function () { var m = mark(); if (!m) return; m.rot = +this.value; $('#dstTiltVal').text(m.rot); layout(); sizeText(); })
        .on('change', function () { var m = mark(); if (m) remember(m); });
    $('#dstInk').on('change', 'input', function () { var m = mark(); if (!m) return; m.ink = this.value; remember(m); layout(); });
    $('#dstPagesMode').on('change', function () {
        var m = mark(); if (!m) return;
        m.pagesMode = this.value;
        if (m.pagesMode === 'this') m.pageAt = S.page;
        if (m.pagesMode === 'custom' && !m.custom) m.custom = String(S.page);
        refresh();
        if (m.pagesMode === 'custom') $('#dstPagesCustom').trigger('focus');
    });
    $('#dstPagesCustom').on('input', function () {
        var m = mark(); if (!m) return;
        m.custom = this.value;
        var p = pagesText(m);
        $('#dstPagesTxt').text(p.text).toggleClass('text-danger', !p.ok).toggleClass('text-muted', p.ok);
        listMarks(); layout(); dots(); notHere();
    });
    $('#dstDateOn').on('change', function () { var m = mark(); if (!m) return; m.dateOn = this.checked; if (m.dateOn && !m.date) m.date = today(); fillEditor(); layout(); });
    $('#dstDate').on('change', function () { var m = mark(); if (!m) return; m.date = this.value; layout(); });
    $('#dstSig').on('change', function () { var m = mark(); if (!m) return; m.sigId = this.value; layout(); });

    // ── Start again / leave ───────────────────────────────────────────────────
    function restart() {
        if (!S.marks.length) { reset(); show('dstStep1'); return; }
        Swal.fire({ icon: 'question', text: T.restartQ, showCancelButton: true, confirmButtonText: T.yes, cancelButtonText: T.cancel,
            confirmButtonColor: '#0d6efd', cancelButtonColor: '#6c757d' }).then(function (r) {
            if (!r.isConfirmed) return;
            hidePanel(); reset(); show('dstStep1');
        });
    }
    $('#dstRestart, #dstRestartM').on('click', restart);
    window.addEventListener('beforeunload', function (e) {
        if (S.marks.length && !$('#dstStep2').hasClass('d-none')) { e.preventDefault(); e.returnValue = T.leave; return T.leave; }
    });
    function hidePanel() { var oc = bootstrap.Offcanvas.getInstance(document.getElementById('dstPanel')); if (oc) oc.hide(); }

    // ── Step 3: send to the server ────────────────────────────────────────────
    function payload() {
        if (!S.marks.length) return { error: T.noMarks };
        var out = [];
        for (var i = 0; i < S.marks.length; i++) {
            var m = S.marks[i], s = stampOf(m);
            if (pagesOf(m).error) { S.active = i; refresh(); return { error: fmt(T.fixPages, i + 1) }; }
            var dateOn = !!(m.dateOn && s && s.date_box);
            if (dateOn && !/^\d{4}-\d{2}-\d{2}$/.test(m.date || '')) { S.active = i; refresh(); return { error: fmt(T.fixDate, i + 1) }; }
            out.push({
                stamp_id: m.stampId, pages_mode: m.pagesMode, pages_custom: m.pagesMode === 'custom' ? m.custom : '',
                page_current: m.pageAt, anchor: m.anchor, dx_mm: m.dx, dy_mm: m.dy, width_mm: m.w,
                rotation_deg: m.rot, ink: m.ink, date: dateOn ? m.date : null, signature_id: m.sigId ? +m.sigId : null
            });
        }
        return { marks: out };
    }
    window.dstPayload = payload;   // used by the browser tests

    function go() {
        var p = payload();
        if (p.error) { hidePanel(); alertMsg(p.error, 'warning'); return; }
        var fd = new FormData();
        fd.append('action', 'stamp');
        fd.append('file', S.file, S.name);
        fd.append('marks', JSON.stringify(p.marks));
        var $b = $('#dstGo, #dstGoM'), html = [$('#dstGo').html(), $('#dstGoM').html()];
        $b.prop('disabled', true).html('<span class="spinner-border spinner-border-sm me-1"></span>' + esc(T.stamping));
        hidePanel();
        $.ajax({ url: CFG.stampApi, type: 'POST', data: fd, processData: false, contentType: false, dataType: 'json' })
            .done(function (res) {
                S.marks = [];
                $('#dstDoneName').text(res.title || S.name);
                $('#dstDoneRef').text(res.reference || '');
                $('#dstDownload').attr('href', res.download_url || '#');
                reset(); show('dstStep3');
                if (window.dstHistoryReload) window.dstHistoryReload();
            })
            .fail(function (x) { alertMsg((x.responseJSON && x.responseJSON.message) || T.error); })
            .always(function () { $('#dstGo').prop('disabled', false).html(html[0]); $('#dstGoM').prop('disabled', false).html(html[1]); });
    }
    $('#dstGo, #dstGoM').on('click', go);
    $('#dstAnother').on('click', function () { show('dstStep1'); });
});
