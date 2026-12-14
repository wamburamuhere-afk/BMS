<?php
// app/constant/reports/asset_report.php
// Professional Fixed Assets Register — AJAX (get_asset_report.php), Chart.js
// charts that also print, DataTable. Assets are company-wide (no project_id),
// so no project scope applies. Standards: .claude/ui-constants.md, i_e_print.md.
ob_start();
require_once __DIR__ . '/../../../roots.php';
require_once __DIR__ . '/../../../helpers.php';
includeHeader();

autoEnforcePermission('asset_report');

// Filter sources (small lists from the assets table itself).
$categories = $pdo->query("SELECT DISTINCT category FROM assets WHERE category IS NOT NULL AND category <> '' ORDER BY category ASC")->fetchAll(PDO::FETCH_COLUMN);
$currency = get_setting('currency', 'TZS');
?>

<div class="container-fluid py-4">
    <div class="print-header d-none d-print-block text-center mb-2">
        <h2 style="color:#0d6efd;font-weight:700;text-transform:uppercase;margin:5px 0;font-size:16pt;letter-spacing:2px;"><?= t('FIXED ASSETS REGISTER') ?></h2>
        <p style="color:#444;margin:4px 0 0;font-size:9pt;font-weight:600;text-transform:uppercase;"><?= t('Asset valuation & depreciation summary') ?></p>
        <p style="color:#444;margin:3px 0 0;font-size:9pt;font-weight:600;text-transform:uppercase;"><?= t('Generated:') ?> <?= date('d M Y, h:i A') ?></p>
        <div style="border-bottom:3px solid #0d6efd;margin:10px 0 16px;"></div>
    </div>

    <div class="row mb-4 align-items-center d-print-none">
        <div class="col-md-6">
            <h2 class="fw-bold text-primary mb-0"><i class="bi bi-pc-display me-2"></i><?= t('Asset Report') ?></h2>
            <p class="text-muted mb-0"><?= t('Fixed asset register, valuation and depreciation') ?></p>
        </div>
        <div class="col-md-6 text-end">
            <button class="btn btn-primary shadow-sm px-4 fw-bold" onclick="window.print()"><i class="bi bi-printer me-2"></i> <?= t('Print') ?></button>
        </div>
    </div>

    <div class="card border shadow-sm mb-4 d-print-none" style="border-color:#b6ccfe!important;border-radius:12px;">
        <div class="card-body p-4">
            <form id="filterForm" class="row g-3 align-items-end">
                <div class="col-md-5"><label class="form-label small fw-bold text-muted text-uppercase mb-1"><?= t('Category') ?></label>
                    <select name="category" id="f-category" class="form-select" style="width:100%">
                        <option value=""><?= t('All Categories') ?></option>
                        <?php foreach ($categories as $cat): ?><option value="<?= safe_output($cat) ?>"><?= safe_output($cat) ?></option><?php endforeach; ?>
                    </select></div>
                <div class="col-md-5"><label class="form-label small fw-bold text-muted text-uppercase mb-1"><?= t('Status') ?></label>
                    <select name="status" id="f-status" class="form-select" style="width:100%">
                        <option value=""><?= t('All Statuses') ?></option>
                        <option value="active"><?= t('Active') ?></option>
                        <option value="maintenance"><?= t('Maintenance') ?></option>
                        <option value="disposed"><?= t('Disposed') ?></option>
                        <option value="written_off"><?= t('Written Off') ?></option>
                    </select></div>
                <div class="col-md-2"><button type="submit" class="btn btn-primary w-100 fw-bold"><i class="bi bi-filter me-1"></i> <?= t('Apply') ?></button></div>
            </form>
        </div>
    </div>

    <div class="row g-3 mb-4" id="summaryCards">
        <?php foreach ([['Total Assets','stat-count'],['Total Cost','stat-cost'],['Accum. Depreciation','stat-dep'],['Net Book Value','stat-nbv']] as $c): ?>
            <div class="col-6 col-md-3"><div class="card h-100" style="background:#e7f0ff;border:1px solid #b6ccfe;border-radius:12px;">
                <div class="card-body p-3 text-center"><p class="text-muted small text-uppercase fw-bold mb-1"><?= t($c[0]) ?></p>
                <h4 class="fw-bold mb-0" id="<?= $c[1] ?>" style="color:#0d6efd;">—</h4></div></div></div>
        <?php endforeach; ?>
    </div>

    <div class="row g-3 mb-4" id="chartRow">
        <div class="col-12 col-md-5"><div class="card border shadow-sm h-100" style="border-color:#b6ccfe!important;border-radius:12px;">
            <div class="card-header bg-white fw-bold border-0"><i class="bi bi-bar-chart text-primary me-2"></i><?= t('Cost by Category') ?></div>
            <div class="card-body"><div style="height:230px;"><canvas id="chartCost"></canvas></div></div></div></div>
        <div class="col-12 col-md-4"><div class="card border shadow-sm h-100" style="border-color:#b6ccfe!important;border-radius:12px;">
            <div class="card-header bg-white fw-bold border-0"><i class="bi bi-graph-down text-primary me-2"></i><?= t('Net Book Value by Category') ?></div>
            <div class="card-body"><div style="height:230px;"><canvas id="chartNbv"></canvas></div></div></div></div>
        <div class="col-12 col-md-3"><div class="card border shadow-sm h-100" style="border-color:#b6ccfe!important;border-radius:12px;">
            <div class="card-header bg-white fw-bold border-0"><i class="bi bi-pie-chart text-primary me-2"></i><?= t('By Status') ?></div>
            <div class="card-body"><div style="height:230px;"><canvas id="chartStatus"></canvas></div></div></div></div>
    </div>

    <div class="card border shadow-sm" style="border-color:#b6ccfe!important;border-radius:12px;overflow:hidden;">
        <div class="card-header bg-white border-0"><h6 class="mb-0 fw-bold text-primary"><i class="bi bi-pc-display-horizontal me-2"></i><?= t('Asset Register') ?></h6></div>
        <div class="card-body p-0"><div class="table-responsive">
            <table data-print-band="always" class="table table-hover align-middle mb-0 w-100" id="assetTable">
                <thead class="table-light"><tr>
                    <th class="ps-3"><?= t('S/No') ?></th><th><?= t('Code') ?></th><th><?= t('Asset') ?></th><th><?= t('Category') ?></th><th><?= t('Purchased') ?></th>
                    <th class="text-end"><?= t('Cost') ?></th><th class="text-end"><?= t('Accum. Dep.') ?></th><th class="text-end"><?= t('NBV') ?></th><th class="pe-3 text-center"><?= t('Status') ?></th>
                </tr></thead>
                <tbody></tbody>
            </table>
        </div></div>
    </div>
</div>

<style>
    .card { border-radius: 12px; }
    #assetTable thead th { border-top: none; font-size: .72rem; text-transform: uppercase; color: #6c757d; letter-spacing: .3px; }
    .badge-status { font-size: .68rem; padding: .35em .6em; border-radius: 6px; }
    @media print {
        .d-print-none, .dataTables_filter, .dataTables_paginate, .dataTables_info, .dataTables_length { display: none !important; }
        .table-responsive { overflow: visible !important; }
        .dataTables_scroll, .dataTables_scrollHead, .dataTables_scrollBody { overflow: visible !important; }
        body { padding-top: 0 !important; margin-top: 0 !important; }
        .container-fluid { padding: 0 !important; }
        .card { border: none !important; box-shadow: none !important; }
        #chartRow .card, #summaryCards .card { border: 1px solid #b6ccfe !important; print-color-adjust: exact; -webkit-print-color-adjust: exact; }
        .card-header { background: #fff !important; }
        canvas { print-color-adjust: exact; -webkit-print-color-adjust: exact; max-width: 100% !important; }
        #assetTable { border: 1px solid #000 !important; }
        #assetTable th { background-color: #f1f5ff !important; border: 1px solid #000 !important; color: #000 !important; -webkit-print-color-adjust: exact; }
        #assetTable td { border: 1px solid #dee2e6 !important; }
        .badge-status { border: 1px solid #999 !important; }
    }
    /* Canonical I/E Print margin — see i_e_print.md §1 */
    @page { margin: 10mm 8mm 16mm 8mm; }
</style>

<script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
<script>
$(function () {
    const CURRENCY = '<?= htmlspecialchars($currency, ENT_QUOTES) ?>';
    const DATA_URL = '<?= buildUrl('api/account/get_asset_report.php') ?>';
    const BLUE = '#0d6efd';
    const fmt  = n => CURRENCY + ' ' + Number(n || 0).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    const esc  = t => $('<div>').text(t == null ? '' : t).html();

    const SB = { active:'#052c65', maintenance:'#cfe2ff', disposed:'#6c757d', written_off:'#dc3545' };
    const SF = { active:'#fff', maintenance:'#084298', disposed:'#fff', written_off:'#fff' };
    function badge(s){ const k=(s||'').toLowerCase(); return `<span class="badge-status" style="background:${SB[k]||'#0d6efd'};color:${SF[k]||'#fff'};">${(s||'').replace(/_/g,' ').toUpperCase()}</span>`; }

    $('#f-category, #f-status').select2({ theme: 'bootstrap-5', allowClear: true, width: '100%' });

    const table = $('#assetTable').DataTable({
        responsive: false, scrollX: false, pageLength: 25, order: [[0, 'asc']],
        dom: 'rtip', columnDefs: [{ targets: [5, 6, 7], className: 'text-end' }, { targets: 8, className: 'text-center' }],
        language: { emptyTable: <?= tj('No assets found.') ?>, zeroRecords: <?= tj('No matching records.') ?> }
    });

    let cCost, cNbv, cStatus;
    const baseOpts = { responsive: true, maintainAspectRatio: false, animation: false, plugins: { legend: { labels: { boxWidth: 12, font: { size: 10 } } } } };

    function renderCharts(charts) {
        [cCost, cNbv, cStatus].forEach(c => c && c.destroy());
        const blues = ['#0d6efd', '#052c65', '#6ea8fe', '#cfe2ff', '#1e3a8a', '#9ec5fe'];
        cCost = new Chart(document.getElementById('chartCost'), {
            type: 'bar', data: { labels: charts.cost_by_category.map(r=>r.label), datasets: [{ label:<?= tj('Cost') ?>, data: charts.cost_by_category.map(r=>+r.value), backgroundColor: BLUE }] },
            options: { ...baseOpts, plugins:{legend:{display:false}}, scales:{y:{ticks:{font:{size:9}}},x:{ticks:{font:{size:9}}}} } });
        cNbv = new Chart(document.getElementById('chartNbv'), {
            type: 'bar', data: { labels: charts.nbv_by_category.map(r=>r.label), datasets: [{ label:'NBV', data: charts.nbv_by_category.map(r=>+r.value), backgroundColor: '#052c65' }] },
            options: { ...baseOpts, plugins:{legend:{display:false}}, scales:{y:{ticks:{font:{size:9}}},x:{ticks:{font:{size:9}}}} } });
        cStatus = new Chart(document.getElementById('chartStatus'), {
            type: 'doughnut', data: { labels: charts.by_status.map(r=>r.label), datasets: [{ data: charts.by_status.map(r=>+r.value), backgroundColor: blues }] }, options: { ...baseOpts } });
    }

    function loadReport() {
        const params = { category: $('#f-category').val() || '', status: $('#f-status').val() || '' };
        $.getJSON(DATA_URL, params).done(function (res) {
            if (!res || !res.success) { Swal.fire({ icon:'error', title:<?= tj('Error') ?>, text:(res&&res.message)||<?= tj('Could not load the report.') ?> }); return; }
            const s = res.summary;
            $('#stat-count').text(Number(s.asset_count).toLocaleString());
            $('#stat-cost').text(fmt(s.total_cost));
            $('#stat-dep').text(fmt(s.total_dep));
            $('#stat-nbv').text(fmt(s.total_nbv));
            renderCharts(res.charts);
            table.clear();
            res.rows.forEach((r, i) => table.row.add([
                i + 1, esc(r.asset_code), esc(r.asset_name), esc(r.category),
                r.purchase_date ? new Date(r.purchase_date).toLocaleDateString() : '—',
                fmt(r.cost), fmt(r.accumulated_depreciation), fmt(r.nbv), badge(r.status)
            ]));
            table.draw();
        }).fail(() => Swal.fire({ icon:'error', title:<?= tj('Error') ?>, text:<?= tj('Server error loading the report.') ?> }));
    }

    $('#filterForm').on('submit', e => { e.preventDefault(); loadReport(); });
    $('#f-category, #f-status').on('change', loadReport);
    loadReport();
    if (typeof logReportAction === 'function') logReportAction('Viewed Asset Report', 'Loaded fixed assets register');
});
</script>

<?php require_once ROOT_DIR . '/includes/print_footer_css.php'; ?>
<div class="d-none d-print-block">
    <?php require_once ROOT_DIR . '/includes/print_footer_html.php'; ?>
</div>

<?php includeFooter(); ob_end_flush(); ?>
