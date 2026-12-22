<?php
// app/constant/reports/service_sales_report.php
// Service Sales — which services sell most, what is paid and unpaid, their
// trend, categories and how quotations convert. Print keeps only the Paid vs
// Unpaid and Monthly Trend charts. Data: api/account/get_service_sales_report.php (posted
// invoices + POS). Standards: .claude/ui-constants.md, i_e_print.md, security.md §23.
ob_start();
require_once __DIR__ . '/../../../roots.php';
require_once __DIR__ . '/../../../helpers.php';
require_once __DIR__ . '/../../../core/project_scope.php';
includeHeader();

autoEnforcePermission('service_sales_report');

$projects   = projectsForSelect($pdo);
$categories = $pdo->query("SELECT DISTINCT c.category_id, c.category_name
                             FROM categories c JOIN products p ON p.category_id = c.category_id AND p.is_service = 1
                            WHERE c.status = 'active' ORDER BY c.category_name")->fetchAll(PDO::FETCH_ASSOC);

$date_from = $_GET['date_from'] ?? date('Y-01-01');
$date_to   = $_GET['date_to']   ?? date('Y-12-31');
$currency  = get_setting('currency', 'TZS');
$posOn     = function_exists('tenantFeatureEnabled') ? tenantFeatureEnabled('pos') : true;
?>

<div class="container-fluid py-4">
    <div class="print-header d-none d-print-block text-center mb-2">
        <h2 style="color:#0d6efd;font-weight:700;text-transform:uppercase;margin:5px 0;font-size:16pt;letter-spacing:2px;"><?= t('Service Sales Report') ?></h2>
        <p style="color:#444;margin:4px 0 0;font-size:9pt;font-weight:600;text-transform:uppercase;"><?= t('Period') ?>: <?= date('d M Y', strtotime($date_from)) ?> &ndash; <?= date('d M Y', strtotime($date_to)) ?></p>
        <div style="border-bottom:3px solid #0d6efd;margin:10px 0 16px;"></div>
    </div>

    <div class="row mb-4 align-items-center d-print-none" style="position:sticky;top:0;z-index:1020;background:#fff;">
        <div class="col-md-7">
            <h2 class="fw-bold text-primary mb-0"><i class="bi bi-briefcase me-2"></i><?= t('Service Sales Report') ?></h2>
            <p class="text-muted mb-0"><?= t('Which services sell most, how they trend, and how quotations turn into sales') ?></p>
        </div>
        <div class="col-md-5 text-end">
            <button class="btn btn-outline-primary shadow-sm px-3 fw-bold me-1" id="btnExcel"><i class="bi bi-download me-1"></i> <?= t('Excel') ?></button>
            <button class="btn btn-primary shadow-sm px-4 fw-bold" onclick="window.print()"><i class="bi bi-printer me-2"></i> <?= t('Print') ?></button>
        </div>
    </div>

    <div class="card border shadow-sm mb-4 d-print-none" style="border-color:#b6ccfe!important;border-radius:12px;">
        <div class="card-body p-4">
            <form id="filterForm" class="row g-3 align-items-end">
                <div class="col-6 col-md-2"><label class="form-label small fw-bold text-muted text-uppercase mb-1"><?= t('From') ?></label>
                    <input type="date" id="f-from" class="form-control" value="<?= htmlspecialchars($date_from) ?>"></div>
                <div class="col-6 col-md-2"><label class="form-label small fw-bold text-muted text-uppercase mb-1"><?= t('To') ?></label>
                    <input type="date" id="f-to" class="form-control" value="<?= htmlspecialchars($date_to) ?>"></div>
                <?php if ($posOn): ?>
                <div class="col-md-2"><label class="form-label small fw-bold text-muted text-uppercase mb-1"><?= t('Source') ?></label>
                    <select id="f-source" class="form-select" style="width:100%">
                        <option value=""><?= t('Invoices + POS') ?></option>
                        <option value="invoice"><?= t('Invoices only') ?></option>
                        <option value="pos"><?= t('POS only') ?></option>
                    </select></div>
                <?php endif; ?>
                <div class="col-md-2"><label class="form-label small fw-bold text-muted text-uppercase mb-1"><?= t('Customer') ?></label>
                    <select id="f-customer" class="form-select" style="width:100%"></select></div>
                <div class="col-md-2"><label class="form-label small fw-bold text-muted text-uppercase mb-1"><?= t('Category') ?></label>
                    <select id="f-category" class="form-select" style="width:100%">
                        <option value=""><?= t('All Categories') ?></option>
                        <?php foreach ($categories as $c): ?><option value="<?= (int)$c['category_id'] ?>"><?= htmlspecialchars($c['category_name']) ?></option><?php endforeach; ?>
                    </select></div>
                <?php if (projectsModuleActive()): ?>
                <div class="col-md-2"><label class="form-label small fw-bold text-muted text-uppercase mb-1"><?= t('Project') ?></label>
                    <select id="f-project" class="form-select" style="width:100%">
                        <option value=""><?= t('All My Projects') ?></option>
                        <?php foreach ($projects as $p): ?><option value="<?= (int)$p['project_id'] ?>"><?= caseFormat($p['project_name']) ?></option><?php endforeach; ?>
                    </select></div>
                <?php endif; ?>
                <div class="col-md-2"><button type="submit" class="btn btn-primary w-100 fw-bold"><i class="bi bi-filter me-1"></i> <?= t('Apply') ?></button></div>
            </form>
        </div>
    </div>

    <div class="row g-3 mb-4" id="summaryCards">
        <?php foreach ([[t('Net Revenue'), 'stat-net'], [t('Paid'), 'stat-paid'], [t('Unpaid'), 'stat-unpaid'], [t('VAT Charged'), 'stat-vat'], [t('Customers'), 'stat-cust']] as $c): ?>
            <div class="col-6 col-md stat-col"><div class="card h-100" style="background:#e7f0ff;border:1px solid #b6ccfe;border-radius:12px;">
                <div class="card-body p-3 text-center"><p class="text-muted small text-uppercase fw-bold mb-1"><?= t($c[0]) ?></p>
                <h4 class="fw-bold mb-0" id="<?= $c[1] ?>" style="color:#0d6efd;">—</h4></div></div></div>
        <?php endforeach; ?>
        <div class="col-12"><div class="small text-muted" id="topServiceNote"></div></div>
    </div>

    <?php /* Printed charts: Paid vs Unpaid per service and the Monthly Trend. Each is
             copied to a fixed-size picture after it is drawn, and the picture is what
             prints, so it always fits the paper in Portrait or Landscape. */ ?>
    <div class="row g-3 mb-4 chart-row">
        <div class="col-12 col-lg-6 print-chart-col"><div class="card border shadow-sm h-100" style="border-color:#b6ccfe!important;border-radius:12px;">
            <div class="card-header bg-white fw-bold border-0"><i class="bi bi-bar-chart-steps text-primary me-2"></i><?= t('Services Invoiced: Paid vs Unpaid') ?>
                <span class="text-muted fw-normal small ms-1">(<?= t('top 10 by net revenue') ?>)</span></div>
            <div class="card-body"><div class="chart-box" style="height:260px;"><canvas id="chartPaid"></canvas></div>
                <img id="printPaid" class="chart-print-img d-none d-print-block" alt=""></div></div></div>
        <div class="col-12 col-lg-6 print-chart-col"><div class="card border shadow-sm h-100" style="border-color:#b6ccfe!important;border-radius:12px;">
            <div class="card-header bg-white fw-bold border-0"><i class="bi bi-graph-up text-primary me-2"></i><?= t('Monthly Trend (top 5 services)') ?></div>
            <div class="card-body"><div class="chart-box" style="height:260px;"><canvas id="chartTrend"></canvas></div>
                <img id="printTrend" class="chart-print-img d-none d-print-block" alt=""></div></div></div>
    </div>
    <div class="row g-3 mb-4 chart-row d-print-none">
        <div class="col-12 col-lg-4"><div class="card border shadow-sm h-100" style="border-color:#b6ccfe!important;border-radius:12px;">
            <div class="card-header bg-white fw-bold border-0"><i class="bi bi-pie-chart text-primary me-2"></i><?= t('Revenue by Category') ?></div>
            <div class="card-body"><div style="height:240px;"><canvas id="chartCat"></canvas></div></div></div></div>
        <div class="col-12 col-lg-8"><div class="card border shadow-sm h-100" style="border-color:#b6ccfe!important;border-radius:12px;">
            <div class="card-header bg-white fw-bold border-0"><i class="bi bi-arrow-left-right text-primary me-2"></i><?= t('Quoted vs Invoiced') ?>
                <span class="text-muted fw-normal small ms-1">(<?= t('quotations in the period; conversion = quotations turned into sales orders') ?>)</span></div>
            <div class="card-body"><div style="height:240px;"><canvas id="chartConv"></canvas></div></div></div></div>
    </div>

    <div class="card border shadow-sm" style="border-color:#b6ccfe!important;border-radius:12px;overflow:hidden;">
        <?php /* Screen only: the Services title and its note do not print (2026-12-22). */ ?>
        <div class="card-header bg-white border-0 d-flex justify-content-between align-items-center flex-wrap gap-2 d-print-none">
            <h6 class="mb-0 fw-bold text-primary"><i class="bi bi-list-ul me-2"></i><?= t('Services') ?></h6>
            <span class="small text-muted"><?= t('Invoices count once posted to the ledger; cancelled invoices are excluded.') ?>
                <?= t('Paid is what customers have paid to date on those invoices, shared across their services; Unpaid is the rest of the net revenue.') ?></span>
        </div>
        <div class="card-body p-0"><div class="table-responsive">
            <table data-print-band="always" class="table table-hover align-middle mb-0 w-100" id="svcTable">
                <thead class="table-light"><tr>
                    <?php $cur = '<span class="d-none d-print-inline"> (' . htmlspecialchars($currency) . ')</span>'; ?>
                    <th class="ps-3"><?= t('S/No') ?></th><th><?= t('Code') ?></th><th><?= t('Service') ?></th>
                    <th class="text-end"><?= t('Qty') ?></th><th class="text-end"><?= t('Customers') ?></th>
                    <th class="text-end"><?= t('Gross') ?><?= $cur ?></th><th class="text-end"><?= t('Discount') ?><?= $cur ?></th><th class="text-end"><?= t('Net Revenue') ?><?= $cur ?></th>
                    <th class="text-end"><?= t('Paid') ?><?= $cur ?></th><th class="text-end"><?= t('Unpaid') ?><?= $cur ?></th>
                    <th class="text-end"><?= t('VAT') ?><?= $cur ?></th><th class="text-end"><?= t('Share') ?></th><th class="text-end"><?= t('Avg Price') ?><?= $cur ?></th><th class="pe-3"><?= t('Last Sold') ?></th>
                </tr></thead>
                <tbody></tbody>
                <tfoot class="table-light fw-bold"><tr>
                    <td class="ps-3"></td><td></td><td><?= t('Total') ?></td>
                    <td class="text-end" id="ft-qty"></td><td></td>
                    <td class="text-end" id="ft-gross"></td><td class="text-end" id="ft-disc"></td><td class="text-end" id="ft-net"></td>
                    <td class="text-end" id="ft-paid"></td><td class="text-end" id="ft-unpaid"></td>
                    <td class="text-end" id="ft-vat"></td><td class="text-end">100%</td><td></td><td class="pe-3"></td>
                </tr></tfoot>
            </table>
        </div></div>
    </div>
</div>

<style>
    .card { border-radius: 12px; }
    #svcTable thead th { border-top: none; font-size: .72rem; text-transform: uppercase; color: #6c757d; letter-spacing: .3px; white-space: nowrap; }
    #svcTable td { white-space: nowrap; }
    .chart-print-img { width: 100%; height: auto; }
    @media print {
        .d-print-none, .dataTables_filter, .dataTables_paginate, .dataTables_info, .dataTables_length, .dt-buttons { display: none !important; }
        .table-responsive { overflow: visible !important; }
        body { padding-top: 0 !important; margin-top: 0 !important; }
        .container-fluid { padding: 0 !important; }
        .card { border: none !important; box-shadow: none !important; }
        .chart-row .card, #summaryCards .card { border: 1px solid #b6ccfe !important; print-color-adjust: exact; -webkit-print-color-adjust: exact; }
        .card-header { background: #fff !important; }
        canvas { print-color-adjust: exact; -webkit-print-color-adjust: exact; max-width: 100% !important; }
        /* Charts: the two printed charts each take the full width, one under the
           other, as fixed-size pictures (never cut off); the screen canvases are hidden. */
        .chart-box { display: none !important; }
        .print-chart-col { flex: 0 0 100% !important; width: 100% !important; max-width: 100% !important; }
        .chart-print-img { display: block !important; width: 100% !important; height: auto !important; max-width: 100% !important; }
        .chart-row .card, #summaryCards .card { break-inside: avoid; page-break-inside: avoid; }
        .chart-row .card-body { padding: 6px 8px !important; }
        /* Summary boxes on one row */
        #summaryCards .stat-col { flex: 1 0 0 !important; width: auto !important; max-width: none !important; }
        #summaryCards .card-body { padding: 6px !important; }
        #summaryCards h4 { font-size: 10pt !important; }
        /* Table: fits the page width in Portrait and Landscape. Columns shrink to
           their content, Code and Service may wrap, money shows without the
           currency (it is in the column heading), sort arrows take no room. */
        #svcTable { width: 100% !important; table-layout: auto !important; border: 1px solid #000 !important; font-size: 7pt; margin: 0 !important; }
        #svcTable th { background-color: #f1f5ff !important; border: 1px solid #000 !important; color: #000 !important; -webkit-print-color-adjust: exact;
                       font-size: 6.5pt !important; letter-spacing: 0 !important; text-transform: none !important; white-space: normal !important; padding: 2px 2px !important;
                       vertical-align: bottom; width: auto !important; }
        #svcTable thead th:before, #svcTable thead th:after { display: none !important; }
        #svcTable td { border: 1px solid #dee2e6 !important; padding: 2px 2px !important; font-size: 7pt !important; }
        /* The site-wide print CSS (responsive.css) lets every cell break inside a
           word, which split headings like "Qty" into "Qt / y". Here headings and
           figures break only between words; Code and Service may still wrap. */
        #svcTable th, #svcTable td { word-break: normal !important; overflow-wrap: normal !important; }
        #svcTable td:nth-child(2), #svcTable td:nth-child(3) { white-space: normal !important; word-break: break-word !important; overflow-wrap: anywhere !important; }
        #svcTable td:nth-child(3) { min-width: 22mm; }
        #svcTable .cur { display: none !important; }
        tr, img { break-inside: avoid; page-break-inside: avoid; }
    }
    /* Landscape paper is wide enough for the two printed charts side by side. */
    @media print and (orientation: landscape) {
        .print-chart-col { flex: 0 0 50% !important; width: 50% !important; max-width: 50% !important; }
    }
    /* Canonical I/E Print margin — see i_e_print.md §1 */
    @page { margin: 10mm 8mm 16mm 8mm; }
</style>

<script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
<script>
$(function () {
    const CURRENCY = <?= json_encode($currency) ?>;
    const DATA_URL = '<?= buildUrl('api/account/get_service_sales_report.php') ?>';
    const CUST_URL = '<?= buildUrl('api/account/search_customers.php') ?>';
    const L = <?= json_encode([
        'allCustomers' => t('All Customers'), 'empty' => t('No service sales in this period.'), 'noMatch' => t('No matching records.'),
        'error' => t('Could not load the report.'), 'serverError' => t('Server error loading the report.'), 'top' => t('Top service'),
        'deleted' => t('deleted'), 'quoted' => t('Quoted'), 'invoiced' => t('Invoiced'), 'conv' => t('Conversion %'), 'revenue' => t('Net Revenue'), 'paid' => t('Paid'), 'unpaid' => t('Unpaid'),
        'noLink' => t('Not linked to a service'),
    ]) ?>;
    const esc = s => $('<span>').text(s == null ? '' : String(s)).html();
    const BLUES = ['#0d6efd', '#052c65', '#6ea8fe', '#1e3a8a', '#9ec5fe', '#3d8bfd', '#cfe2ff'];
    const fmt = n => CURRENCY + ' ' + Number(n || 0).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    // Table money: the currency sits in its own span so print can drop it (it is in the heading there).
    const money = n => '<span class="cur">' + esc(CURRENCY) + ' </span>' + Number(n || 0).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    const PAID_COLOR = '#0d6efd', UNPAID_COLOR = '#fd7e14';
    const num = n => Number(n || 0).toLocaleString(undefined, { maximumFractionDigits: 2 });

    $('#f-customer').select2({
        theme: 'bootstrap-5', placeholder: L.allCustomers, allowClear: true, width: '100%',
        ajax: { url: CUST_URL, dataType: 'json', delay: 300, data: p => ({ q: p.term }), processResults: d => d, cache: true }
    });
    $('#f-source, #f-category, #f-project').select2({ theme: 'bootstrap-5', allowClear: true, width: '100%', minimumResultsForSearch: 8 });

    const table = $('#svcTable').DataTable({
        responsive: false, scrollX: false, autoWidth: false, pageLength: 25, order: [[7, 'desc']],
        dom: 'rtipB',
        buttons: [{ extend: 'excelHtml5', className: 'd-none', title: <?= tj('Service Sales Report') ?>, footer: true }],
        // 0 S/No, 1 Code, 2 Service, 3 Qty, 4 Customers, 5 Gross, 6 Discount, 7 Net, 8 Paid, 9 Unpaid, 10 VAT, 11 Share, 12 Avg Price, 13 Last Sold
        columnDefs: [{ targets: [3, 4, 5, 6, 7, 8, 9, 10, 11, 12], className: 'text-end' },
                     { targets: [5, 6, 7, 8, 9, 10, 12], render: (d, type) => type === 'display' ? money(d) : d },
                     { targets: [3], render: (d, type) => type === 'display' ? num(d) : d },
                     { targets: [11], render: (d, type) => type === 'display' ? d + '%' : d }],
        language: { emptyTable: L.empty, zeroRecords: L.noMatch }
    });
    $('#btnExcel').on('click', () => { try { table.button('.buttons-excel').trigger(); } catch (e) { Swal.fire({ icon: 'error', title: <?= tj('Error') ?>, text: <?= tj('Excel export is not available on this page.') ?> }); } });

    let charts = [];
    const base = { responsive: true, maintainAspectRatio: false, animation: false, devicePixelRatio: 2, plugins: { legend: { labels: { boxWidth: 12, font: { size: 10 } } } } };
    // Copy a drawn chart into its print picture at a fixed size (700 x 260), so
    // the printed chart is never cut off, whatever the paper or orientation.
    function snapshotForPrint(chart, imgId) {
        const img = document.getElementById(imgId);
        if (!chart || !img) return;
        try { chart.resize(700, 260); img.src = chart.toBase64Image('image/png', 1); } catch (e) { img.removeAttribute('src'); }
        chart.resize();
    }
    const short = s => (s && s.length > 28 ? s.slice(0, 27) + '…' : s);

    function renderCharts(c) {
        charts.forEach(x => x && x.destroy()); charts = [];
        // One bar per service = its net revenue: paid at the bottom (blue), unpaid on top (orange).
        const paidChart = new Chart(document.getElementById('chartPaid'), {
            type: 'bar',
            data: { labels: c.top_services.map(r => short(r.name)), datasets: [
                { label: L.paid,   data: c.top_services.map(r => +r.paid),   backgroundColor: PAID_COLOR,   stack: 'net' },
                { label: L.unpaid, data: c.top_services.map(r => +r.unpaid), backgroundColor: UNPAID_COLOR, stack: 'net' }
            ] },
            options: { ...base, scales: { x: { stacked: true, ticks: { autoSkip: false, maxRotation: 30, font: { size: 10 } } }, y: { stacked: true, beginAtZero: true } },
                       plugins: { ...base.plugins, tooltip: { callbacks: {
                           label: x => x.dataset.label + ': ' + fmt(x.raw),
                           footer: items => items.length ? L.revenue + ': ' + fmt(+c.top_services[items[0].dataIndex].net) : '' } } } }
        });
        charts.push(paidChart);
        const trendChart = new Chart(document.getElementById('chartTrend'), {
            type: 'line',
            data: { labels: c.trend.months, datasets: c.trend.series.map((s, i) => ({ label: short(s.name), data: s.data, borderColor: BLUES[i % BLUES.length], backgroundColor: BLUES[i % BLUES.length], tension: .25, fill: false })) },
            options: { ...base, plugins: { ...base.plugins, tooltip: { callbacks: { label: x => x.dataset.label + ': ' + fmt(x.raw) } } } }
        });
        charts.push(trendChart);
        snapshotForPrint(paidChart, 'printPaid');
        snapshotForPrint(trendChart, 'printTrend');
        charts.push(new Chart(document.getElementById('chartCat'), {
            type: 'doughnut',
            data: { labels: c.by_category.map(r => r.label), datasets: [{ data: c.by_category.map(r => +r.value), backgroundColor: BLUES }] },
            options: { ...base, plugins: { ...base.plugins, tooltip: { callbacks: { label: x => x.label + ': ' + fmt(x.raw) } } } }
        }));
        charts.push(new Chart(document.getElementById('chartConv'), {
            data: {
                labels: c.conversion.map(r => short(r.name)),
                datasets: [
                    { type: 'bar', label: L.quoted, data: c.conversion.map(r => +r.quoted), backgroundColor: '#9ec5fe', yAxisID: 'y' },
                    { type: 'bar', label: L.invoiced, data: c.conversion.map(r => +r.invoiced), backgroundColor: '#0d6efd', yAxisID: 'y' },
                    { type: 'line', label: L.conv, data: c.conversion.map(r => +r.rate), borderColor: '#052c65', backgroundColor: '#052c65', yAxisID: 'y1' }
                ]
            },
            options: { ...base, scales: { y: { beginAtZero: true }, y1: { position: 'right', min: 0, max: 100, grid: { drawOnChartArea: false }, ticks: { callback: v => v + '%' } } } }
        }));
    }

    function loadReport() {
        const params = {
            date_from: $('#f-from').val(), date_to: $('#f-to').val(), source: $('#f-source').val() || '',
            customer_id: $('#f-customer').val() || '', category_id: $('#f-category').val() || '', project_id: $('#f-project').val() || ''
        };
        $.getJSON(DATA_URL, params).done(function (res) {
            if (!res || !res.success) { Swal.fire({ icon: 'error', title: <?= tj('Error') ?>, text: (res && res.message) || L.error }); return; }
            const s = res.summary;
            $('#stat-net').text(fmt(s.net_revenue));
            $('#stat-paid').text(fmt(s.paid));
            $('#stat-unpaid').text(fmt(s.unpaid));
            $('#stat-vat').text(fmt(s.vat));
            $('#stat-cust').text(num(s.customers));
            $('#topServiceNote').html(s.top_service ? '<i class="bi bi-trophy text-primary me-1"></i>' + esc(L.top) + ': <strong>' + esc(s.top_service.name) + '</strong> — ' + esc(fmt(s.top_service.net)) : '');
            renderCharts(res.charts);
            table.clear();
            let t = { qty: 0, gross: 0, disc: 0, net: 0, paid: 0, unpaid: 0, vat: 0 };
            res.rows.forEach((r, i) => {
                const name = (r.product_id === 0 ? L.noLink : (r.name ? caseFormatJs(r.name) : '')) + (r.deleted ? ' (' + L.deleted + ')' : '');
                table.row.add([i + 1, esc(r.code || '—'), esc(name), r.qty, r.customers,
                               r.gross, r.discount, r.net, r.paid, r.unpaid, r.vat, r.share, r.avg_price, r.last_sold || '—']);
                t.qty += +r.qty; t.gross += +r.gross; t.disc += +r.discount; t.net += +r.net; t.paid += +r.paid; t.unpaid += +r.unpaid; t.vat += +r.vat;
            });
            table.draw();
            $('#ft-qty').text(num(t.qty)); $('#ft-gross').html(money(t.gross)); $('#ft-disc').html(money(t.disc));
            $('#ft-net').html(money(t.net)); $('#ft-paid').html(money(t.paid)); $('#ft-unpaid').html(money(t.unpaid)); $('#ft-vat').html(money(t.vat));
        }).fail(() => Swal.fire({ icon: 'error', title: <?= tj('Error') ?>, text: L.serverError }));
    }

    $('#filterForm').on('submit', e => { e.preventDefault(); loadReport(); });
    $('#f-source, #f-customer, #f-category, #f-project').on('change', loadReport);
    loadReport();
    if (typeof logReportAction === 'function') logReportAction('Viewed Service Sales Report', 'Loaded service sales report');
});
</script>

<?php require_once ROOT_DIR . '/includes/print_footer_css.php'; ?>
<div class="d-none d-print-block">
    <?php require_once ROOT_DIR . '/includes/print_footer_html.php'; ?>
</div>

<?php includeFooter(); ob_end_flush(); ?>
