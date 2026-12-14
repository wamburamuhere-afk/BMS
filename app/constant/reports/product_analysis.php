<?php
// app/constant/reports/product_analysis.php
// Professional Product Performance — AJAX (get_product_analysis_report.php),
// Chart.js charts that also print, DataTable, Select2 + Project scope.
// Standards: .claude/ui-constants.md, i_e_print.md, .claude/security.md §23.
ob_start();
require_once __DIR__ . '/../../../roots.php';
require_once __DIR__ . '/../../../helpers.php';
require_once __DIR__ . '/../../../core/project_scope.php';
includeHeader();

autoEnforcePermission('product_analysis');

$projects = projectsForSelect($pdo);

// Warehouses the CURRENT user may see, per security.md §23 (Phase 6 — warehouse ACL).
$warehouses = $pdo->query(
    "SELECT warehouse_id, warehouse_name FROM warehouses
      WHERE status = 'active' " . scopeFilterSql('warehouse', 'warehouses') . "
      ORDER BY warehouse_name ASC"
)->fetchAll(PDO::FETCH_ASSOC);

$date_from = $_GET['date_from'] ?? date('Y-01-01');
$date_to   = $_GET['date_to']   ?? date('Y-12-31');
$currency  = get_setting('currency', 'TZS');
// ?view=profit — the "Most Profitable Products" entry in the Reports menu: same report, sorted by profit.
$profitView = ($_GET['view'] ?? '') === 'profit';
?>

<div class="container-fluid py-4">
    <div class="print-header d-none d-print-block text-center mb-2">
        <h2 style="color:#0d6efd;font-weight:700;text-transform:uppercase;margin:5px 0;font-size:16pt;letter-spacing:2px;"><?= $profitView ? t('MOST PROFITABLE PRODUCTS') : t('PRODUCT PERFORMANCE REPORT') ?></h2>
        <p style="color:#444;margin:4px 0 0;font-size:9pt;font-weight:600;text-transform:uppercase;"><?= t('Period:') ?> <?= date('d M Y', strtotime($date_from)) ?> &ndash; <?= date('d M Y', strtotime($date_to)) ?></p>
        <p style="color:#444;margin:3px 0 0;font-size:9pt;font-weight:600;text-transform:uppercase;"><?= t('Generated:') ?> <?= date('d M Y, h:i A') ?></p>
        <div style="border-bottom:3px solid #0d6efd;margin:10px 0 16px;"></div>
    </div>

    <div class="row mb-4 align-items-center d-print-none">
        <div class="col-md-6">
            <h2 class="fw-bold text-primary mb-0"><i class="bi <?= $profitView ? 'bi-trophy' : 'bi-box' ?> me-2"></i><?= $profitView ? t('Most Profitable Products') : t('Product Analysis') ?></h2>
            <p class="text-muted mb-0"><?= $profitView ? t('Which products and services earn you the most after their cost') : t('Best sellers, category performance and revenue contribution') ?></p>
        </div>
        <div class="col-md-6 text-end">
            <button class="btn btn-primary shadow-sm px-4 fw-bold" onclick="window.print()"><i class="bi bi-printer me-2"></i> <?= t('Print') ?></button>
        </div>
    </div>

    <div class="card border shadow-sm mb-4 d-print-none" style="border-color:#b6ccfe!important;border-radius:12px;">
        <div class="card-body p-4">
            <form id="filterForm" class="row g-3 align-items-end">
                <div class="col-md-2"><label class="form-label small fw-bold text-muted text-uppercase mb-1"><?= t('From') ?></label>
                    <input type="date" name="date_from" id="f-from" class="form-control" value="<?= htmlspecialchars($date_from) ?>"></div>
                <div class="col-md-2"><label class="form-label small fw-bold text-muted text-uppercase mb-1"><?= t('To') ?></label>
                    <input type="date" name="date_to" id="f-to" class="form-control" value="<?= htmlspecialchars($date_to) ?>"></div>
                <?php if (projectsModuleActive()): ?>
                <div class="col-md-3"><label class="form-label small fw-bold text-muted text-uppercase mb-1"><?= t('Project') ?></label>
                    <select name="project_id" id="f-project" class="form-select" style="width:100%">
                        <option value=""><?= t('All My Projects') ?></option>
                        <?php foreach ($projects as $p): ?><option value="<?= (int)$p['project_id'] ?>"><?= caseFormat($p['project_name']) ?></option><?php endforeach; ?>
                    </select></div>
                <?php endif; ?>
                <div class="col-md-3"><label class="form-label small fw-bold text-muted text-uppercase mb-1"><?= wLabel('Warehouse', 'Shop') ?></label>
                    <select name="warehouse_id" id="f-warehouse" class="form-select" style="width:100%">
                        <option value=""><?= wLabel('All My Warehouses', 'All My Shops') ?></option>
                        <?php foreach ($warehouses as $w): ?><option value="<?= (int)$w['warehouse_id'] ?>"><?= caseFormat($w['warehouse_name']) ?></option><?php endforeach; ?>
                    </select></div>
                <div class="col-md-2"><label class="form-label small fw-bold text-muted text-uppercase mb-1"><?= t('Type') ?></label>
                    <select name="item_type" id="f-type" class="form-select" style="width:100%">
                        <option value=""><?= t('Products and Services') ?></option>
                        <option value="product"><?= t('Products only') ?></option>
                        <option value="service"><?= t('Services only') ?></option>
                    </select></div>
                <div class="col-md-2"><label class="form-label small fw-bold text-muted text-uppercase mb-1"><?= t('Sort by') ?></label>
                    <select name="sort" id="f-sort" class="form-select" style="width:100%">
                        <option value="revenue" <?= $profitView ? '' : 'selected' ?>><?= t('Revenue') ?></option>
                        <option value="profit" <?= $profitView ? 'selected' : '' ?>><?= t('Profit') ?></option>
                    </select></div>
                <div class="col-md-2"><button type="submit" class="btn btn-primary w-100 fw-bold"><i class="bi bi-filter me-1"></i> <?= t('Apply') ?></button></div>
            </form>
        </div>
    </div>

    <div class="row g-3 mb-4" id="summaryCards">
        <?php foreach ([['Products Sold','stat-products'],['Total Revenue','stat-revenue'],['Gross Profit','stat-profit'],['Margin','stat-margin']] as $c): ?>
            <div class="col-6 col-md-3"><div class="card h-100" style="background:#e7f0ff;border:1px solid #b6ccfe;border-radius:12px;">
                <div class="card-body p-3 text-center"><p class="text-muted small text-uppercase fw-bold mb-1"><?= t($c[0]) ?></p>
                <h4 class="fw-bold mb-0" id="<?= $c[1] ?>" style="color:#0d6efd;">—</h4></div></div></div>
        <?php endforeach; ?>
    </div>

    <div class="row g-3 mb-4" id="chartRow">
        <div class="col-12 col-md-5"><div class="card border shadow-sm h-100" style="border-color:#b6ccfe!important;border-radius:12px;">
            <div class="card-header bg-white fw-bold border-0"><i class="bi bi-bar-chart-line text-primary me-2"></i><?= t('Top Products by Revenue') ?></div>
            <div class="card-body"><div style="height:230px;"><canvas id="chartTop"></canvas></div></div></div></div>
        <div class="col-12 col-md-3"><div class="card border shadow-sm h-100" style="border-color:#b6ccfe!important;border-radius:12px;">
            <div class="card-header bg-white fw-bold border-0"><i class="bi bi-pie-chart text-primary me-2"></i><?= t('Revenue by Category') ?></div>
            <div class="card-body"><div style="height:230px;"><canvas id="chartCat"></canvas></div></div></div></div>
        <div class="col-12 col-md-4"><div class="card border shadow-sm h-100" style="border-color:#b6ccfe!important;border-radius:12px;">
            <div class="card-header bg-white fw-bold border-0"><i class="bi bi-trophy text-primary me-2"></i><?= t('Top by Profit') ?></div>
            <div class="card-body"><div style="height:230px;"><canvas id="chartUnits"></canvas></div></div></div></div>
    </div>

    <div class="card border shadow-sm" style="border-color:#b6ccfe!important;border-radius:12px;overflow:hidden;">
        <div class="card-header bg-white border-0"><h6 class="mb-0 fw-bold text-primary"><i class="bi bi-box-seam me-2"></i><?= t('Products') ?></h6></div>
        <div class="card-body p-0"><div class="table-responsive">
            <table data-print-band="always" class="table table-hover align-middle mb-0 w-100" id="prodTable">
                <thead class="table-light"><tr>
                    <th class="ps-3"><?= t('S/No') ?></th><th><?= t('Code') ?></th><th><?= t('Product') ?></th><th><?= t('Category') ?></th>
                    <th class="text-end"><?= t('Orders') ?></th><th class="text-end"><?= t('Units Sold') ?></th>
                    <th class="text-end"><?= t('Avg Price') ?></th><th class="text-end"><?= t('Revenue') ?></th>
                    <th class="text-end"><?= t('Cost') ?></th><th class="text-end"><?= t('Profit') ?></th><th class="pe-3 text-end"><?= t('Margin') ?></th>
                </tr></thead>
                <tbody></tbody>
            </table>
        </div></div>
        <div class="card-footer bg-white small text-muted" id="profitNote"></div>
    </div>
</div>

<style>
    .card { border-radius: 12px; }
    #prodTable thead th { border-top: none; font-size: .72rem; text-transform: uppercase; color: #6c757d; letter-spacing: .3px; }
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
        #prodTable { border: 1px solid #000 !important; }
        #prodTable th { background-color: #f1f5ff !important; border: 1px solid #000 !important; color: #000 !important; -webkit-print-color-adjust: exact; }
        #prodTable td { border: 1px solid #dee2e6 !important; }
    }
    /* Canonical I/E Print margin — see i_e_print.md §1 */
    @page { margin: 10mm 8mm 16mm 8mm; }
</style>

<script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
<script>
$(function () {
    const CURRENCY = '<?= htmlspecialchars($currency, ENT_QUOTES) ?>';
    const DATA_URL = '<?= buildUrl('api/account/get_product_analysis_report.php') ?>';
    const BLUE = '#0d6efd';
    const fmt  = n => CURRENCY + ' ' + Number(n || 0).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    const num  = n => Number(n || 0).toLocaleString(undefined, { maximumFractionDigits: 2 });

    $('#f-project').select2({ theme: 'bootstrap-5', allowClear: true, width: '100%' });
    $('#f-warehouse').select2({ theme: 'bootstrap-5', allowClear: true, width: '100%' });

    const table = $('#prodTable').DataTable({
        responsive: false, scrollX: false, pageLength: 25, order: [[0, 'asc']],
        dom: 'rtip', columnDefs: [{ targets: [4, 5, 6, 7, 8, 9, 10], className: 'text-end' }],
        language: { emptyTable: <?= tj('No product sales found.') ?>, zeroRecords: <?= tj('No matching records.') ?> }
    });

    let cTop, cCat, cUnits;
    const baseOpts = { responsive: true, maintainAspectRatio: false, animation: false, plugins: { legend: { labels: { boxWidth: 12, font: { size: 10 } } } } };

    function renderCharts(charts) {
        [cTop, cCat, cUnits].forEach(c => c && c.destroy());
        const blues = ['#0d6efd', '#052c65', '#6ea8fe', '#cfe2ff', '#1e3a8a', '#9ec5fe'];
        cTop = new Chart(document.getElementById('chartTop'), {
            type: 'bar', data: { labels: charts.top_products.map(r=>r.name), datasets: [{ label:<?= tj('Revenue') ?>, data: charts.top_products.map(r=>+r.total), backgroundColor: BLUE }] },
            options: { ...baseOpts, indexAxis:'y', plugins:{legend:{display:false}}, scales:{x:{ticks:{font:{size:9}}},y:{ticks:{font:{size:9}}}} } });
        cCat = new Chart(document.getElementById('chartCat'), {
            type: 'doughnut', data: { labels: charts.by_category.map(r=>r.label), datasets: [{ data: charts.by_category.map(r=>+r.value), backgroundColor: blues }] }, options: { ...baseOpts } });
        cUnits = new Chart(document.getElementById('chartUnits'), {
            type: 'bar', data: { labels: charts.top_profit.map(r=>r.name), datasets: [{ label:<?= tj('Profit') ?>, data: charts.top_profit.map(r=>+r.value), backgroundColor: '#052c65' }] },
            options: { ...baseOpts, plugins:{legend:{display:false}}, scales:{y:{ticks:{font:{size:9}}},x:{ticks:{font:{size:9}}}} } });
    }

    function loadReport() {
        const params = { date_from: $('#f-from').val(), date_to: $('#f-to').val(), project_id: $('#f-project').val() || '', warehouse_id: $('#f-warehouse').val() || '', item_type: $('#f-type').val() || '', sort: $('#f-sort').val() || 'revenue' };
        $.getJSON(DATA_URL, params).done(function (res) {
            if (!res || !res.success) { Swal.fire({ icon:'error', title:<?= tj('Error') ?>, text:(res&&res.message)||<?= tj('Could not load the report.') ?> }); return; }
            $('#stat-products').text(num(res.summary.products_sold));
            $('#stat-revenue').text(fmt(res.summary.total_revenue));
            $('#stat-profit').text(fmt(res.summary.total_profit));
            $('#stat-margin').text(res.summary.margin === null ? '—' : res.summary.margin + '%');
            const L = res.ledger;
            $('#profitNote').html(
                '<i class="bi bi-info-circle text-primary me-1"></i>' + <?= json_encode(t('Cost uses the same basis as the books (products at cost price, POS batches at their cost). Services post no cost of goods; a service cost marked “est.” comes from its recorded materials.')) ?>
                + (L ? '<br><i class="bi bi-journal-check text-primary me-1"></i>' + <?= json_encode(t('Cost of goods in this report')) ?> + ': <b>' + fmt(L.report_goods_cost) + '</b> · '
                     + <?= json_encode(t('in the ledger')) ?> + ': <b>' + fmt(L.cogs) + '</b>'
                     + (Math.abs(L.difference) > 0.01 ? ' · <span class="text-danger">' + <?= json_encode(t('difference')) ?> + ' ' + fmt(L.difference) + '</span>' : ' · <span class="text-primary">' + <?= json_encode(t('matches')) ?> + '</span>') : ''));
            renderCharts(res.charts);
            table.clear();
            res.rows.forEach((r, i) => table.row.add([
                i + 1, $('<span>').text(r.product_code || '').html(),
                $('<span>').text((r.product_name ? caseFormatJs(r.product_name) : '') + (+r.deleted ? ' (deleted)' : '')).html()
                    + (+r.is_service ? ' <span class="badge" style="background:#cfe2ff;color:#084298">'+<?= tj('Service') ?>+'</span>' : ''),
                $('<span>').text(r.category || <?= tj('Uncategorised') ?>).html(),
                num(r.times_sold), num(r.qty_sold), fmt(r.avg_price), fmt(r.revenue),
                fmt(r.cost) + (r.cost_basis === 'estimate' ? ' <small class="text-muted">est.</small>' : ''),
                '<span class="' + (+r.profit < 0 ? 'text-danger' : 'text-primary') + ' fw-bold">' + fmt(r.profit) + '</span>',
                r.margin === null ? '—' : r.margin + '%'
            ]));
            table.draw();
        }).fail(() => Swal.fire({ icon:'error', title:<?= tj('Error') ?>, text:<?= tj('Server error loading the report.') ?> }));
    }

    $('#filterForm').on('submit', e => { e.preventDefault(); loadReport(); });
    $('#f-project').on('change', loadReport);
    $('#f-warehouse').on('change', loadReport);
    $('#f-type').on('change', loadReport);
    $('#f-sort').on('change', loadReport);
    loadReport();
    if (typeof logReportAction === 'function') logReportAction('Viewed Product Analysis', 'Loaded product performance report');
});
</script>

<?php require_once ROOT_DIR . '/includes/print_footer_css.php'; ?>
<div class="d-none d-print-block">
    <?php require_once ROOT_DIR . '/includes/print_footer_html.php'; ?>
</div>

<?php includeFooter(); ob_end_flush(); ?>
