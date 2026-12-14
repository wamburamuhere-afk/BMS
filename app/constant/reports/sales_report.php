<?php
// app/constant/reports/sales_report.php
// Professional Sales Report — AJAX-driven (get_sales_report.php), Chart.js
// charts that also print, DataTable detail grid, Select2 search filters.
// Standards: .claude/ui-constants.md (white+blue, DataTable, Select2,
// SweetAlert2), i_e_print.md (print borders/footer), .claude/security.md.
ob_start();
require_once __DIR__ . '/../../../roots.php';
require_once __DIR__ . '/../../../helpers.php';
require_once __DIR__ . '/../../../core/project_scope.php';
includeHeader();

autoEnforcePermission('sales_report');

// Static filter sources (small lists rendered in PHP; Customer is AJAX-searched).
$users = $pdo->query("SELECT user_id, CONCAT(first_name,' ',last_name) AS name FROM users WHERE is_active = 1 ORDER BY name")->fetchAll(PDO::FETCH_ASSOC);

// Projects the CURRENT user may see (admins → all; others → assigned only),
// per security.md §23. Empty when Projects isn't active for this tenant — see
// projectsModuleActive() (core/project_scope.php).
$projects = projectsForSelect($pdo);

// Warehouses the CURRENT user may see, per security.md §23 (Phase 6 — warehouse ACL).
$warehouses = tenantFeatureEnabled('warehouses') ? $pdo->query(
    "SELECT warehouse_id, warehouse_name FROM warehouses
      WHERE status = 'active' " . scopeFilterSql('warehouse', 'warehouses') . "
      ORDER BY warehouse_name ASC"
)->fetchAll(PDO::FETCH_ASSOC) : [];
$currency    = get_setting('currency', 'TZS');
$isSimplePOS = get_setting('pos_simple_mode', '0') === '1';
// Simple Mode opens on this month (quick buttons switch to today/week/year).
$date_from   = $_GET['date_from'] ?? ($isSimplePOS ? date('Y-m-01') : date('Y-01-01'));
$date_to     = $_GET['date_to']   ?? ($isSimplePOS ? date('Y-m-t')  : date('Y-12-31'));
?>

<div class="container-fluid py-4">
    <!-- Print Header (title only — borders/footer come from i_e_print.md) -->
    <div class="print-header d-none d-print-block text-center mb-2">
        <h2 style="color:#0d6efd;font-weight:700;text-transform:uppercase;margin:5px 0;font-size:16pt;letter-spacing:2px;"><?= t('SALES PERFORMANCE REPORT') ?></h2>
        <p style="color:#444;margin:4px 0 0;font-size:9pt;font-weight:600;text-transform:uppercase;"><?= t('Period:') ?> <?= date('d M Y', strtotime($date_from)) ?> &ndash; <?= date('d M Y', strtotime($date_to)) ?></p>
        <p style="color:#444;margin:3px 0 0;font-size:9pt;font-weight:600;text-transform:uppercase;"><?= t('Generated:') ?> <?= date('d M Y, h:i A') ?></p>
        <div style="border-bottom:3px solid #0d6efd;margin:10px 0 16px;"></div>
    </div>

    <!-- Screen header + actions -->
    <div class="row mb-4 align-items-center d-print-none">
        <div class="col-md-6">
            <h2 class="fw-bold text-primary mb-0"><i class="bi bi-graph-up-arrow me-2"></i><?= t('Sales Report') ?></h2>
            <p class="text-muted mb-0"><?= t('Revenue performance and transactional insights') ?></p>
        </div>
        <div class="col-md-6 text-end">
            <button class="btn btn-primary shadow-sm px-4 fw-bold" onclick="window.print()">
                <i class="bi bi-printer me-2"></i> <?= t('Print') ?>
            </button>
        </div>
    </div>

    <!-- Filters (AJAX — no page reload) -->
    <div class="card border shadow-sm mb-4 d-print-none" style="border-color:#b6ccfe!important;border-radius:12px;">
        <div class="card-body p-4">
            <?php if ($isSimplePOS): ?>
            <div class="d-flex flex-wrap gap-2 mb-3" id="periodChips" role="group" aria-label="<?= htmlspecialchars(t('Period')) ?>">
                <button type="button" class="btn btn-sm btn-outline-primary rounded-pill px-3" data-period="today"><?= t('Today') ?></button>
                <button type="button" class="btn btn-sm btn-outline-primary rounded-pill px-3" data-period="week"><?= t('This Week') ?></button>
                <?php $__month_default = !isset($_GET['date_from']) && !isset($_GET['date_to']); ?>
                <button type="button" class="btn btn-sm <?= $__month_default ? 'btn-primary active' : 'btn-outline-primary' ?> rounded-pill px-3" data-period="month"><?= t('This Month') ?></button>
                <button type="button" class="btn btn-sm btn-outline-primary rounded-pill px-3" data-period="year"><?= t('This Year') ?></button>
            </div>
            <?php endif; ?>
            <form id="filterForm" class="row g-3 align-items-end">
                <div class="col-md-2">
                    <label class="form-label small fw-bold text-muted text-uppercase mb-1"><?= t('From') ?></label>
                    <input type="date" name="date_from" id="f-from" class="form-control" value="<?= htmlspecialchars($date_from) ?>">
                </div>
                <div class="col-md-2">
                    <label class="form-label small fw-bold text-muted text-uppercase mb-1"><?= t('To') ?></label>
                    <input type="date" name="date_to" id="f-to" class="form-control" value="<?= htmlspecialchars($date_to) ?>">
                </div>
                <?php if (projectsModuleActive()): ?>
                <div class="col-md-3">
                    <label class="form-label small fw-bold text-muted text-uppercase mb-1"><?= t('Project') ?></label>
                    <select name="project_id" id="f-project" class="form-select" style="width:100%">
                        <option value=""><?= t('All My Projects') ?></option>
                        <?php foreach ($projects as $p): ?>
                            <option value="<?= (int)$p['project_id'] ?>"><?= caseFormat($p['project_name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <?php endif; ?>
                <div class="col-md-2">
                    <label class="form-label small fw-bold text-muted text-uppercase mb-1"><?= wLabel('Warehouse', 'Shop') ?></label>
                    <select name="warehouse_id" id="f-warehouse" class="form-select" style="width:100%">
                        <option value=""><?= wLabel('All My Warehouses', 'All My Shops') ?></option>
                        <?php foreach ($warehouses as $w): ?>
                            <option value="<?= (int)$w['warehouse_id'] ?>"><?= caseFormat($w['warehouse_name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-3">
                    <label class="form-label small fw-bold text-muted text-uppercase mb-1"><?= t('Customer') ?></label>
                    <select name="customer_id" id="f-customer" class="form-select" style="width:100%"></select>
                </div>
                <div class="col-md-2">
                    <label class="form-label small fw-bold text-muted text-uppercase mb-1"><?= t('Salesperson') ?></label>
                    <select name="salesperson_id" id="f-salesperson" class="form-select" style="width:100%">
                        <option value=""><?= t('All Staff') ?></option>
                        <?php foreach ($users as $u): ?>
                            <option value="<?= (int)$u['user_id'] ?>"><?= caseFormat($u['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label small fw-bold text-muted text-uppercase mb-1"><?= t('Status') ?></label>
                    <select name="status" id="f-status" class="form-select" style="width:100%">
                        <option value=""><?= t('All Statuses') ?></option>
                        <option value="paid"><?= t('Paid') ?></option>
                        <option value="partial"><?= t('Partial') ?></option>
                        <option value="unpaid"><?= t('Unpaid') ?></option>
                        <option value="overdue"><?= t('Overdue') ?></option>
                    </select>
                </div>
                <?php if ($isSimplePOS): ?>
                <input type="hidden" id="f-source" value="pos">
                <?php else: ?>
                <div class="col-md-2">
                    <label class="form-label small fw-bold text-muted text-uppercase mb-1"><?= t('Source') ?></label>
                    <select name="source" id="f-source" class="form-select" style="width:100%">
                        <option value=""><?= t('All Sources') ?></option>
                        <option value="invoice"><?= t('Invoice Only') ?></option>
                        <option value="pos"><?= htmlspecialchars(wLabel('POS Only', 'Shop Sales Only')) ?></option>
                    </select>
                </div>
                <?php endif; ?>
                <div class="col-md-1">
                    <button type="submit" class="btn btn-primary w-100 fw-bold"><i class="bi bi-filter"></i></button>
                </div>
            </form>
        </div>
    </div>

    <!-- Summary cards (screen + print) -->
    <div class="row g-3 mb-4" id="summaryCards">
        <?php
        $cards = [
            [t('Gross Revenue'),       'stat-sales',     '#0d6efd'],
            [t('Total Collected'),     'stat-paid',      '#0d6efd'],
            [t('Accounts Receivable'), 'stat-due',       '#0d6efd'],
            [t('Unique Buyers'),       'stat-customers', '#0d6efd'],
        ];
        foreach ($cards as $c): ?>
            <div class="col-6 col-md-3">
                <div class="card h-100" style="background:#e7f0ff;border:1px solid #b6ccfe;border-radius:12px;">
                    <div class="card-body p-3 text-center">
                        <p class="text-muted small text-uppercase fw-bold mb-1"><?= t($c[0]) ?></p>
                        <h4 class="fw-bold mb-0" id="<?= $c[1] ?>" style="color:<?= $c[2] ?>;">—</h4>
                    </div>
                </div>
            </div>
        <?php endforeach; ?>
    </div>

    <!-- Charts (screen + print) -->
    <div class="row g-3 mb-4" id="chartRow">
        <div class="col-12 col-md-5">
            <div class="card border shadow-sm h-100" style="border-color:#b6ccfe!important;border-radius:12px;">
                <div class="card-header bg-white fw-bold border-0"><i class="bi bi-bar-chart-line text-primary me-2"></i><?= t('Revenue Trend') ?></div>
                <div class="card-body"><div style="height:230px;"><canvas id="chartTrend"></canvas></div></div>
            </div>
        </div>
        <div class="col-12 col-md-3">
            <div class="card border shadow-sm h-100" style="border-color:#b6ccfe!important;border-radius:12px;">
                <div class="card-header bg-white fw-bold border-0"><i class="bi bi-pie-chart text-primary me-2"></i><?= t('By Status') ?></div>
                <div class="card-body"><div style="height:230px;"><canvas id="chartStatus"></canvas></div></div>
            </div>
        </div>
        <div class="col-12 col-md-4">
            <div class="card border shadow-sm h-100" style="border-color:#b6ccfe!important;border-radius:12px;">
                <div class="card-header bg-white fw-bold border-0"><i class="bi bi-people text-primary me-2"></i><?= t('Top Customers') ?></div>
                <div class="card-body"><div style="height:230px;"><canvas id="chartCustomers"></canvas></div></div>
            </div>
        </div>
    </div>

    <!-- Detail table -->
    <div class="card border shadow-sm" style="border-color:#b6ccfe!important;border-radius:12px;overflow:hidden;">
        <div class="card-header bg-white border-0 d-flex justify-content-between align-items-center">
            <h6 class="mb-0 fw-bold text-primary"><i class="bi bi-receipt me-2"></i><?= t('Transactions') ?></h6>
        </div>
        <div class="card-body p-0">
            <div class="table-responsive">
                <table data-print-band="always" class="table table-hover align-middle mb-0 w-100" id="salesTable">
                    <thead class="table-light">
                        <tr>
                            <th class="ps-3"><?= t('S/No') ?></th>
                            <th><?= t('Ref #') ?></th>
                            <th><?= t('Date') ?></th>
                            <th><?= t('Due Date') ?></th>
                            <th><?= t('Customer') ?></th>
                            <th class="text-end"><?= t('Amount') ?></th>
                            <th class="text-end"><?= t('Paid') ?></th>
                            <th class="text-center"><?= t('Status') ?></th>
                            <th><?= t('Payment Method') ?></th>
                            <th class="text-center"><?= t('Source') ?></th>
                            <th class="pe-3"><?= t('Salesperson / Cashier') ?></th>
                        </tr>
                    </thead>
                    <tbody></tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<style>
    .card { border-radius: 12px; }
    #salesTable thead th { border-top: none; font-size: .72rem; text-transform: uppercase; color: #6c757d; letter-spacing: .3px; }
    .badge-status { font-size: .68rem; padding: .35em .6em; border-radius: 6px; }
    @media print {
        .d-print-none, .dataTables_filter, .dataTables_paginate, .dataTables_info, .dataTables_length { display: none !important; }
        /* Blank-first-page fix: zero ONLY the top spacing the fixed navbar
           reserves; never touch padding-bottom (print_footer_css.php needs it). */
        body { padding-top: 0 !important; margin-top: 0 !important; }
        .container-fluid { padding: 0 !important; }
        .card { border: none !important; box-shadow: none !important; }
        #chartRow .card, #summaryCards .card { border: 1px solid #b6ccfe !important; print-color-adjust: exact; -webkit-print-color-adjust: exact; }
        .card-header { background: #fff !important; }
        canvas { print-color-adjust: exact; -webkit-print-color-adjust: exact; max-width: 100% !important; }
        #salesTable { border: 1px solid #000 !important; }
        #salesTable th { background-color: #f1f5ff !important; border: 1px solid #000 !important; color: #000 !important; -webkit-print-color-adjust: exact; }
        #salesTable td { border: 1px solid #dee2e6 !important; }
        .badge-status { border: 1px solid #999 !important; }
    }
    /* Canonical I/E Print margin — see i_e_print.md §1 */
    @page { margin: 10mm 8mm 16mm 8mm; }
</style>

<script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
<script>
$(function () {
    const PT = {
        allCustomers: <?= json_encode(t('All Customers')) ?>,
        noSalesRecords: <?= json_encode(t('No sales records found.')) ?>,
        noMatchingRecords: <?= json_encode(t('No matching records.')) ?>,
        revenue: <?= json_encode(t('Revenue')) ?>,
        error: <?= json_encode(t('Error')) ?>,
        couldNotLoadReport: <?= json_encode(t('Could not load the report.')) ?>,
        walkIn: <?= json_encode(t('Walk-in')) ?>,
        serverErrorLoadingReport: <?= json_encode(t('Server error loading the report.')) ?>,
    };
    const CURRENCY = '<?= htmlspecialchars($currency, ENT_QUOTES) ?>';
    const DATA_URL = '<?= buildUrl('api/account/get_sales_report.php') ?>';
    const CUST_URL    = '<?= buildUrl('api/account/search_customers.php') ?>';
    const IS_SIMPLE_POS = <?= $isSimplePOS ? 'true' : 'false' ?>;
    const BLUE = '#0d6efd';
    const fmt  = n => CURRENCY + ' ' + Number(n || 0).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    // DD/MM/YYYY straight from the server's date string — new Date('YYYY-MM-DD')
    // is read as UTC midnight and showed the previous day west of UTC.
    const fmtDate = s => { const m = String(s).match(/^(\d{4})-(\d{2})-(\d{2})/); return m ? m[3] + '/' + m[2] + '/' + m[1] : String(s); };
    // Quick-period range (weeks start Monday).
    function salesPeriodRange(p, now) {
        if (p === 'today') return { from: now, to: now };
        if (p === 'week') {
            const from = new Date(now.getFullYear(), now.getMonth(), now.getDate() - ((now.getDay() + 6) % 7));
            return { from: from, to: new Date(from.getFullYear(), from.getMonth(), from.getDate() + 6) };
        }
        if (p === 'year') return { from: new Date(now.getFullYear(), 0, 1), to: new Date(now.getFullYear(), 11, 31) };
        return { from: new Date(now.getFullYear(), now.getMonth(), 1), to: new Date(now.getFullYear(), now.getMonth() + 1, 0) };
    }

    // Blue-scale status badge (per ui-constants §UI-1)
    const STATUS_BG = { paid:'#052c65', partial:'#cfe2ff', unpaid:'#dc3545', overdue:'#dc3545', completed:'#052c65', draft:'#e9ecef', pending:'#e9ecef' };
    const STATUS_FG = { paid:'#fff', partial:'#084298', unpaid:'#fff', overdue:'#fff', completed:'#fff', draft:'#495057', pending:'#495057' };
    function statusBadge(s) {
        const k = (s || '').toLowerCase();
        const bg = STATUS_BG[k] || '#0d6efd', fg = STATUS_FG[k] || '#fff';
        return `<span class="badge-status" style="background:${bg};color:${fg};">${(s || '').toUpperCase()}</span>`;
    }
    function sourceBadge(s) {
        return s === 'POS'
            ? `<span class="badge-status" style="background:#17a2b8;color:#fff;">POS</span>`
            : `<span class="badge-status" style="background:#0d6efd;color:#fff;">INV</span>`;
    }

    // ── Select2 filters ───────────────────────────────────────────────────
    $('#f-customer').select2({
        theme: 'bootstrap-5', placeholder: PT.allCustomers, allowClear: true, width: '100%',
        ajax: { url: CUST_URL, dataType: 'json', delay: 300, data: p => ({ q: p.term }), processResults: d => d, cache: true }
    });
    $('#f-project, #f-warehouse, #f-salesperson, #f-status' + (IS_SIMPLE_POS ? '' : ', #f-source')).select2({ theme: 'bootstrap-5', allowClear: true, width: '100%' });

    // ── DataTable (per §UI-2) ─────────────────────────────────────────────
    const table = $('#salesTable').DataTable({
        responsive: false, scrollX: false, pageLength: 25, order: [[0, 'asc']],
        dom: 'rtip', columnDefs: [{ targets: [5, 6], className: 'text-end' }, { targets: [7, 9], className: 'text-center' }],
        language: { emptyTable: PT.noSalesRecords, zeroRecords: PT.noMatchingRecords }
    });

    // ── Charts ────────────────────────────────────────────────────────────
    let cTrend, cStatus, cCustomers;
    const baseOpts = { responsive: true, maintainAspectRatio: false, animation: false, plugins: { legend: { labels: { boxWidth: 12, font: { size: 10 } } } } };

    function renderCharts(charts) {
        [cTrend, cStatus, cCustomers].forEach(c => c && c.destroy());

        cTrend = new Chart(document.getElementById('chartTrend'), {
            type: 'line',
            data: { labels: charts.revenue_trend.map(r => r.label),
                    datasets: [{ label: PT.revenue, data: charts.revenue_trend.map(r => +r.value),
                                 borderColor: BLUE, backgroundColor: 'rgba(13,110,253,.12)', fill: true, tension: .3, pointRadius: 2 }] },
            options: { ...baseOpts, plugins: { legend: { display: false } }, scales: { y: { ticks: { font: { size: 9 } } }, x: { ticks: { font: { size: 9 } } } } }
        });

        const blues = ['#0d6efd', '#052c65', '#6ea8fe', '#cfe2ff', '#1e3a8a', '#9ec5fe'];
        cStatus = new Chart(document.getElementById('chartStatus'), {
            type: 'doughnut',
            data: { labels: charts.by_status.map(r => (r.status || '').toUpperCase()),
                    datasets: [{ data: charts.by_status.map(r => +r.total), backgroundColor: blues }] },
            options: { ...baseOpts }
        });

        cCustomers = new Chart(document.getElementById('chartCustomers'), {
            type: 'bar',
            data: { labels: charts.top_customers.map(r => r.name),
                    datasets: [{ label: PT.revenue, data: charts.top_customers.map(r => +r.total), backgroundColor: BLUE }] },
            options: { ...baseOpts, indexAxis: 'y', plugins: { legend: { display: false } }, scales: { x: { ticks: { font: { size: 9 } } }, y: { ticks: { font: { size: 9 } } } } }
        });
    }

    // ── Load (AJAX) ───────────────────────────────────────────────────────
    function loadReport() {
        const params = {
            date_from: $('#f-from').val(), date_to: $('#f-to').val(),
            project_id: $('#f-project').val() || '',
            warehouse_id: $('#f-warehouse').val() || '',
            customer_id: $('#f-customer').val() || '', salesperson_id: $('#f-salesperson').val() || '',
            status: $('#f-status').val() || '',
            source: $('#f-source').val() || ''
        };
        $.getJSON(DATA_URL, params)
            .done(function (res) {
                if (!res || !res.success) {
                    Swal.fire({ icon: 'error', title: PT.error, text: (res && res.message) || PT.couldNotLoadReport });
                    return;
                }
                $('#stat-sales').text(fmt(res.summary.total_sales));
                $('#stat-paid').text(fmt(res.summary.total_paid));
                $('#stat-due').text(fmt(res.summary.total_due));
                $('#stat-customers').text(res.summary.unique_customers);

                renderCharts(res.charts);

                const esc = s => String(s ?? '').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
                table.clear();
                res.rows.forEach((r, i) => table.row.add([
                    i + 1,
                    esc(r.ref_number || ''),
                    r.sale_date ? fmtDate(r.sale_date) : '',
                    r.due_date  ? fmtDate(r.due_date)  : '—',
                    r.customer_name ? caseFormatJs(r.customer_name) : PT.walkIn,
                    fmt(r.grand_total),
                    fmt(r.paid_amount),
                    statusBadge(r.status),
                    esc(r.payment_method || '—'),
                    sourceBadge(r.source),
                    (r.salesperson || '').trim() ? caseFormatJs((r.salesperson || '').trim()) : '—'
                ]));
                table.draw();
                adjustColumns(params.source);
            })
            .fail(() => Swal.fire({ icon: 'error', title: PT.error, text: PT.serverErrorLoadingReport }));
    }

    // Show/hide columns that are irrelevant for the active source.
    // col 3 = Due Date, col 8 = Payment Method (POS only),
    // col 9 = Source badge (only useful when both sources are mixed).
    function adjustColumns(src) {
        // In Simple POS mode, credit sales carry a due date — always show the column.
        // In mixed/invoice views, hide Due Date when only POS rows are displayed.
        table.column(3).visible(IS_SIMPLE_POS || src !== 'pos');
        table.column(8).visible(src !== 'invoice');
        // Source badge is meaningless when only one source is ever shown.
        table.column(9).visible(!IS_SIMPLE_POS && src === '');
    }

    $('#filterForm').on('submit', e => { e.preventDefault(); loadReport(); });
    const $filters = $('#f-project, #f-warehouse, #f-customer, #f-salesperson, #f-status' + (IS_SIMPLE_POS ? '' : ', #f-source'));
    $filters.on('change', loadReport);

    if (IS_SIMPLE_POS) {
        // Local-date YYYY-MM-DD (toISOString would shift by the UTC offset).
        const ymd = d => d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
        const setChip = p => $('#periodChips [data-period]').each(function () {
            const on = $(this).data('period') === p;
            $(this).toggleClass('btn-primary active', on).toggleClass('btn-outline-primary', !on);
        });
        $('#periodChips').on('click', '[data-period]', function () {
            const p = $(this).data('period');
            const r = salesPeriodRange(p, new Date());
            $('#f-from').val(ymd(r.from)); $('#f-to').val(ymd(r.to));
            setChip(p);
            loadReport();
        });
        // A hand-picked date is a custom range: no chip active, reload straight away.
        $('#f-from, #f-to').on('change', function () { setChip(null); loadReport(); });
    }

    loadReport();
    if (typeof logReportAction === 'function') logReportAction('Viewed Sales Report', 'Loaded sales report');
});
</script>

<?php require_once ROOT_DIR . '/includes/print_footer_css.php'; ?>
<div class="d-none d-print-block">
    <?php require_once ROOT_DIR . '/includes/print_footer_html.php'; ?>
</div>

<?php includeFooter(); ob_end_flush(); ?>
