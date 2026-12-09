/**
 * assets/js/digital_stamp_history.js — the Stamped Documents tab and "Check a copy"
 * (digital_stamp_plan.md §7.4). Server: api/stamp/history.php.
 * Desktop: a DataTable; phones: cards built by bms-mobile-cards.js from the same table,
 * so every click handler is bound to the document (cards live outside the table).
 */
document.addEventListener('DOMContentLoaded', function () {
    'use strict';
    var CFG = window.DSH_CFG; if (!CFG || !window.jQuery || !$.fn.DataTable) return;
    var T = CFG.T, $t = $('#dshTable');
    if (!$t.length) return;

    function esc(v) { return String(v == null ? '' : v).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
    function fmt(s) { var a = arguments; return String(s).replace(/%(\d)/g, function (m, n) { return a[+n] != null ? a[+n] : m; }); }
    function alertMsg(text, icon) { if (window.Swal) Swal.fire({ icon: icon || 'error', text: text }); else window.alert(text); }

    // ── Filters ──
    $.getJSON(CFG.api, { action: 'filters' }).done(function (r) {
        (r.stamps || []).forEach(function (s) { $('#dshStamp').append($('<option>').val(s.id).text(s.name)); });
        (r.people || []).forEach(function (p) { $('#dshUser').append($('<option>').val(p.id).text(p.name)); });
        if ($.fn.select2) {
            $('#dshStamp, #dshUser').each(function () {
                $(this).select2({ theme: 'bootstrap-5', width: '100%', minimumResultsForSearch: 6 });
            });
        }
    });

    function actions(r) {
        var it = '<li><a class="dropdown-item py-2 rounded" href="' + esc(r.download_url) + '"><i class="bi bi-download text-primary me-2"></i>' + esc(T.download) + '</a></li>'
               + '<li><a class="dropdown-item py-2 rounded" href="' + esc(r.original_url) + '"><i class="bi bi-file-earmark text-secondary me-2"></i>' + esc(T.original) + ' (' + esc(r.original_kind) + ')</a></li>'
               + '<li><button type="button" class="dropdown-item py-2 rounded dsh-details" data-id="' + r.id + '"><i class="bi bi-list-ul text-primary me-2"></i>' + esc(T.details) + '</button></li>';
        if (CFG.canVerify) it += '<li><hr class="dropdown-divider"></li><li><button type="button" class="dropdown-item py-2 rounded dsh-check" data-id="' + r.id + '" data-ref="' + esc(r.reference) + '" data-title="' + esc(r.title) + '"><i class="bi bi-shield-check text-success me-2"></i>' + esc(T.check) + '</button></li>';
        return '<div class="dropdown d-flex justify-content-end"><button class="btn btn-sm btn-outline-primary dropdown-toggle shadow-sm px-2" type="button" data-bs-toggle="dropdown" data-bs-boundary="viewport" aria-expanded="false"><i class="bi bi-gear-fill me-1"></i></button>'
             + '<ul class="dropdown-menu dropdown-menu-end shadow border-0 p-2">' + it + '</ul></div>';
    }

    var table = $t.DataTable({
        serverSide: true, processing: true, autoWidth: false, pageLength: 25, lengthChange: false, searching: true,
        order: [[6, 'desc']],
        dom: 'rt<"d-flex justify-content-between align-items-center flex-wrap gap-2 mt-2 px-2 pb-2"ip>',
        language: { emptyTable: T.empty, zeroRecords: T.none, processing: T.loading },
        ajax: {
            url: CFG.api,
            data: function (d) {
                d.action = 'list';
                d.period = $('#dshPeriod').val();
                d.from = $('#dshFrom').val() || ''; d.to = $('#dshTo').val() || '';
                d.stamp_id = $('#dshStamp').val() || '';
                d.user_id = $('#dshUser').val() || '';
            },
            error: function (x) { alertMsg((x.responseJSON && x.responseJSON.message) || T.error); }
        },
        columns: [
            window.BMSSerial ? BMSSerial.column({ className: 'text-muted small' }) : { data: null, orderable: false, render: function (d, t, r, m) { return m.row + m.settings._iDisplayStart + 1; } },
            { data: 'reference', render: function (v) { return '<span class="fw-semibold text-nowrap">' + esc(v) + '</span>'; } },
            { data: 'title', render: function (v) { return '<span class="text-break">' + esc(v) + '</span>'; } },
            { data: 'stamps', orderable: false, render: function (v) { return '<span class="small">' + esc(v || '—') + '</span>'; } },
            { data: 'pages', className: 'text-center' },
            { data: 'by', render: function (v, t, r) { return r.mine ? esc(v) + ' <span class="badge bg-light text-secondary border">' + esc(T.you) + '</span>' : esc(v); } },
            { data: 'at', render: function (v) { return '<span class="text-nowrap small">' + esc(v) + '</span>'; } },
            { data: null, orderable: false, className: 'text-end', render: function (d, t, r) { return actions(r); } }
        ]
    });
    if (!CFG.canAll) table.column(5).visible(false);

    var timer = null;
    $('#dshSearch').on('input', function () { var v = this.value; clearTimeout(timer); timer = setTimeout(function () { table.search(v).draw(); }, 350); });
    $('#dshPeriod').on('change', function () { $('.dsh-custom').toggleClass('d-none', this.value !== 'custom'); if (this.value !== 'custom') table.draw(); });
    $('#dshFrom, #dshTo, #dshStamp, #dshUser').on('change', function () { table.draw(); });
    $('#tab-history').on('shown.bs.tab', function () { table.columns.adjust(); });
    window.dstHistoryReload = function () { table.draw(false); };

    // ── Details ──
    $(document).on('click', '.dsh-details', function () {
        var id = $(this).data('id');
        $('#dshDBody').html('<div class="text-center text-muted py-4"><span class="spinner-border spinner-border-sm me-2"></span>' + esc(T.loading) + '</div>');
        $('#dshDFoot').empty();
        bootstrap.Modal.getOrCreateInstance(document.getElementById('dshDetails')).show();
        $.getJSON(CFG.api, { action: 'details', id: id }).done(function (res) {
            var r = res.record;
            $('#dshDTitle').text(r.reference);
            var rows = r.marks.map(function (m) {
                return '<tr><td class="text-center">' + m.page + '</td><td>' + esc(m.stamp) + '</td><td class="text-nowrap">' + esc(m.size) + '</td><td class="text-center">' + m.tilt + '°</td>'
                     + '<td class="text-center">' + m.ink + '%</td><td>' + esc(m.date || '—') + '</td><td class="text-center">' + (m.signature ? esc(T.yes) : esc(T.no)) + '</td></tr>';
            }).join('');
            var html = '<dl class="row small mb-3">'
                + '<dt class="col-5 col-sm-3">' + esc(T.document) + '</dt><dd class="col-7 col-sm-9 text-break">' + esc(r.title) + '</dd>'
                + '<dt class="col-5 col-sm-3">' + esc(T.stampedBy) + '</dt><dd class="col-7 col-sm-9">' + esc(r.by) + '</dd>'
                + '<dt class="col-5 col-sm-3">' + esc(T.stampedOn) + '</dt><dd class="col-7 col-sm-9">' + esc(r.at) + '</dd>'
                + '<dt class="col-5 col-sm-3">' + esc(T.pagesLabel) + '</dt><dd class="col-7 col-sm-9">' + esc(r.pages === 1 ? T.pages1 : fmt(T.pagesN, r.pages)) + '</dd></dl>'
                + '<h6 class="fw-bold">' + esc(T.placements) + '</h6>'
                + '<div class="table-responsive mb-3"><table class="table table-sm table-bordered small mb-0" data-bms-cards="off"><thead class="table-light"><tr>'
                + '<th class="text-center">' + esc(T.page) + '</th><th>' + esc(T.stamp) + '</th><th>' + esc(T.size) + '</th><th class="text-center">' + esc(T.tilt) + '</th>'
                + '<th class="text-center">' + esc(T.ink) + '</th><th>' + esc(T.date) + '</th><th class="text-center">' + esc(T.signature) + '</th></tr></thead><tbody>' + rows + '</tbody></table></div>'
                + '<h6 class="fw-bold">' + esc(T.fingerprints) + '</h6>'
                + '<div class="small mb-1">' + esc(T.fpStamped) + ' (' + esc(r.stamped_size) + ')</div><code class="d-block mb-2">' + esc(r.stamped_hash) + '</code>'
                + '<div class="small mb-1">' + esc(T.fpOriginal) + ' (' + esc(r.original_kind) + ', ' + esc(r.original_size) + ')</div><code class="d-block mb-2">' + esc(r.original_hash) + '</code>'
                + '<div class="form-text">' + esc(T.fpHelp) + '</div>';
            $('#dshDBody').html(html);
            var foot = (r.stamped_on_disk ? '<a class="btn btn-primary" href="' + esc(r.download_url) + '"><i class="bi bi-download me-1"></i>' + esc(T.download) + '</a>' : '<span class="text-danger small me-auto">' + esc(T.missing) + '</span>')
                     + (r.original_on_disk ? '<a class="btn btn-outline-secondary" href="' + esc(r.original_url) + '"><i class="bi bi-file-earmark me-1"></i>' + esc(T.original) + '</a>' : '');
            if (CFG.canVerify) foot += '<button type="button" class="btn btn-outline-success dsh-check" data-id="' + r.id + '" data-ref="' + esc(r.reference) + '" data-title="' + esc(r.title) + '"><i class="bi bi-shield-check me-1"></i>' + esc(T.check) + '</button>';
            $('#dshDFoot').html(foot);
        }).fail(function (x) {
            $('#dshDBody').html('<div class="alert alert-danger mb-0">' + esc((x.responseJSON && x.responseJSON.message) || T.error) + '</div>');
        });
    });

    // ── Check a copy ──
    if (!CFG.canVerify) return;
    var checkId = 0;
    function openCheck(id, ref, title) {
        checkId = id || 0;
        $('#dshCheckFor').text(checkId ? fmt(T.checkFor, ref, title) : '').toggle(!!checkId);
        $('#dshCheckResult').empty(); $('#dshCheckName').text(''); $('#dshCheckFile').val('');
        var det = bootstrap.Modal.getInstance(document.getElementById('dshDetails'));
        if (det) det.hide();
        bootstrap.Modal.getOrCreateInstance(document.getElementById('dshCheck')).show();
    }
    $('#dshCheckAny').on('click', function () { openCheck(0); });
    $(document).on('click', '.dsh-check', function () { var b = $(this); openCheck(+b.data('id'), b.data('ref'), b.data('title')); });

    function verdict(kind, title, text, rec) {
        var cls = { ok: 'success', orig: 'warning', diff: 'danger' }[kind], ic = { ok: 'patch-check-fill', orig: 'file-earmark', diff: 'x-octagon-fill' }[kind];
        var dl = rec && rec.download_url ? '<a class="btn btn-sm btn-outline-' + cls + ' mt-2" href="' + esc(rec.download_url) + '"><i class="bi bi-download me-1"></i>' + esc(T.openRecord) + '</a>' : '';
        return '<div class="alert alert-' + cls + ' mb-0"><div class="fw-bold mb-1"><i class="bi bi-' + ic + ' me-1"></i>' + esc(title) + '</div><div class="small">' + esc(text) + '</div>' + dl + '</div>';
    }
    function check(file) {
        if (!file) return;
        $('#dshCheckName').text(file.name);
        if (file.size > 30 * 1024 * 1024) { $('#dshCheckResult').html(verdict('diff', T.tooBig, '', null)); return; }
        $('#dshCheckResult').html('<div class="text-muted small"><span class="spinner-border spinner-border-sm me-2"></span>' + esc(T.checking) + '</div>');
        var fd = new FormData(); fd.append('action', 'verify'); fd.append('file', file, file.name); if (checkId) fd.append('id', checkId);
        $.ajax({ url: CFG.api, type: 'POST', data: fd, processData: false, contentType: false, dataType: 'json' })
            .done(function (r) {
                var rec = r.record, pages = rec ? (rec.pages === 1 ? T.pages1 : fmt(T.pagesN, rec.pages)) : '';
                if (r.result === 'stamped') $('#dshCheckResult').html(verdict('ok', T.okTitle, fmt(T.okText, rec.at, rec.by, rec.reference, pages), rec));
                else if (r.result === 'original') $('#dshCheckResult').html(verdict('orig', T.origTitle, fmt(T.origText, rec.at, rec.by, rec.reference, pages), rec));
                else $('#dshCheckResult').html(verdict('diff', T.diffTitle, checkId ? T.diffText : T.diffAny, rec || null));
            })
            .fail(function (x) { $('#dshCheckResult').html(verdict('diff', (x.responseJSON && x.responseJSON.message) || T.error, '', null)); });
    }
    $('#dshCheckFile').on('change', function () { check(this.files && this.files[0]); });
    var drop = document.getElementById('dshCheckDrop');
    ['dragenter', 'dragover'].forEach(function (e) { drop.addEventListener(e, function (ev) { ev.preventDefault(); drop.classList.add('over'); }); });
    ['dragleave', 'drop'].forEach(function (e) { drop.addEventListener(e, function (ev) { ev.preventDefault(); drop.classList.remove('over'); }); });
    drop.addEventListener('drop', function (ev) { check(ev.dataTransfer.files && ev.dataTransfer.files[0]); });
});
