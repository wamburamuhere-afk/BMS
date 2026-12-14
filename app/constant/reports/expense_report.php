<?php
/**
 * app/constant/reports/expense_report.php
 *
 * Professional Expense Report — READ-ONLY (no CRUD; the transactional Expenses
 * page lives at app/constant/accounts/expenses.php). AJAX
 * (get_expense_report.php), Chart.js charts that also print, DataTable, Select2
 * filters, project-scope security.
 * Standards: .claude/ui-constants.md, i_e_print.md, .claude/security.md §23.
 */
ob_start();
require_once __DIR__ . '/../../../roots.php';
require_once __DIR__ . '/../../../helpers.php';
require_once __DIR__ . '/../../../core/project_scope.php';
includeHeader();

if (function_exists('autoEnforcePermission')) {
    autoEnforcePermission('expense_report');
}

// In-scope projects (expenses carry project_id). Empty when Projects isn't
// active for this tenant — see projectsModuleActive() (core/project_scope.php).
$projects = projectsForSelect($pdo);

// Expense-account dropdown source.
$expense_accounts = $pdo->query("
    SELECT account_id, account_name FROM accounts
     WHERE status = 'active'
       AND account_type_id IN (SELECT type_id FROM account_types WHERE type_name LIKE '%expense%')
     ORDER BY account_name ASC
")->fetchAll(PDO::FETCH_ASSOC);

// Simple POS (2026-09-15): every expense auto-resolves to the same generic
// account, so the Account filter (and its chart/column) are meaningless
// there — swapped for Shop, now that expenses.warehouse_id exists. Same
// scoped-warehouse query the sibling Business Reports already use
// (sales_report.php/purchase_report.php/inventory_report.php).
$posSimple  = posSimpleModeEnabled();
$warehouses = tenantFeatureEnabled('warehouses') ? $pdo->query(
    "SELECT warehouse_id, warehouse_name FROM warehouses
      WHERE status = 'active' " . scopeFilterSql('warehouse', 'warehouses') . "
      ORDER BY warehouse_name ASC"
)->fetchAll(PDO::FETCH_ASSOC) : [];

$date_from = $_GET['date_from'] ?? date('Y-01-01');
$date_to   = $_GET['date_to']   ?? date('Y-12-31');
$currency  = get_setting('currency', 'TZS');
?>

<div class="container-fluid py-4">
    <!-- Print Header (title only — borders/footer come from i_e_print.md) -->
    <div class="print-header d-none d-print-block text-center mb-2">
        <h2 style="color:#0d6efd;font-weight:700;text-transform:uppercase;margin:5px 0;font-size:16pt;letter-spacing:2px;"><?= t('EXPENSE REPORT') ?></h2>
        <p style="color:#444;margin:4px 0 0;font-size:9pt;font-weight:600;text-transform:uppercase;"><?= t('Period:') ?> <?= date('d M Y', strtotime($date_from)) ?> &ndash; <?= date('d M Y', strtotime($date_to)) ?></p>
        <p style="color:#444;margin:3px 0 0;font-size:9pt;font-weight:600;text-transform:uppercase;"><?= t('Generated:') ?> <?= date('d M Y, h:i A') ?></p>
        <div style="border-bottom:3px solid #0d6efd;margin:10px 0 16px;"></div>
    </div>

    <!-- Screen header + actions -->
    <div class="row mb-4 align-items-center d-print-none">
        <div class="col-md-6">
            <h2 class="fw-bold text-primary mb-0"><i class="bi bi-cash-stack me-2"></i><?= t('Expense Report') ?></h2>
            <p class="text-muted mb-0"><?= $posSimple ? t('Expenditure analysis by shop, period and status') : t('Expenditure analysis by account, period and status') ?></p>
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
                <?php if ($posSimple): ?>
                <div class="col-md-3">
                    <label class="form-label small fw-bold text-muted text-uppercase mb-1"><?= wLabel('Warehouse', 'Shop') ?></label>
                    <select name="warehouse_id" id="f-warehouse" class="form-select" style="width:100%">
                        <option value=""><?= wLabel('All Warehouses', 'All Shops') ?></option>
                        <?php foreach ($warehouses as $w): ?>
                            <option value="<?= (int)$w['warehouse_id'] ?>"><?= caseFormat($w['warehouse_name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <?php else: ?>
                <div class="col-md-3">
                    <label class="form-label small fw-bold text-muted text-uppercase mb-1"><?= t('Expense Account') ?></label>
                    <select name="expense_account_id" id="f-account" class="form-select" style="width:100%">
                        <option value=""><?= t('All Accounts') ?></option>
                        <?php foreach ($expense_accounts as $a): ?>
                            <option value="<?= (int)$a['account_id'] ?>"><?= safe_output($a['account_name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <?php endif; ?>
                <div class="col-md-2">
                    <label class="form-label small fw-bold text-muted text-uppercase mb-1"><?= t('Status') ?></label>
                    <select name="status" id="f-status" class="form-select" style="width:100%">
                        <option value=""><?= t('All Statuses') ?></option>
                        <option value="pending"><?= t('Pending') ?></option>
                        <option value="reviewed"><?= t('Reviewed') ?></option>
                        <option value="approved"><?= t('Approved') ?></option>
                        <option value="paid"><?= t('Paid') ?></option>
                        <option value="rejected"><?= t('Rejected') ?></option>
                    </select>
                </div>
            </form>
        </div>
    </div>

    <!-- Summary cards (screen + print) -->
    <div class="row g-3 mb-4" id="summaryCards">
        <?php
        $cards = [
            [t('Total Expenses'),  'stat-total'],
            [t('Entries'),         'stat-count'],
            [t('Average Expense'), 'stat-avg'],
            [t('Approved / Paid'), 'stat-approved'],
        ];
        foreach ($cards as $c): ?>
            <div class="col-6 col-md-3">
                <div class="card h-100" style="background:#e7f0ff;border:1px solid #b6ccfe;border-radius:12px;">
                    <div class="card-body p-3 text-center">
                        <p class="text-muted small text-uppercase fw-bold mb-1"><?= t($c[0]) ?></p>
                        <h4 class="fw-bold mb-0" id="<?= $c[1] ?>" style="color:#0d6efd;">—</h4>
                    </div>
                </div>
            </div>
        <?php endforeach; ?>
    </div>

    <!-- Charts (screen + print) -->
    <div class="row g-3 mb-4" id="chartRow">
        <div class="col-12 col-md-5">
            <div class="card border shadow-sm h-100" style="border-color:#b6ccfe!important;border-radius:12px;">
                <div class="card-header bg-white fw-bold border-0"><i class="bi bi-graph-down text-primary me-2"></i><?= t('Monthly Expense Trend') ?></div>
                <div class="card-body"><div style="height:230px;"><canvas id="chartTrend"></canvas></div></div>
            </div>
        </div>
        <div class="col-12 col-md-4">
            <div class="card border shadow-sm h-100" style="border-color:#b6ccfe!important;border-radius:12px;">
                <div class="card-header bg-white fw-bold border-0"><i class="bi bi-pie-chart text-primary me-2"></i><?= wLabel('By Account', 'By Shop') ?></div>
                <div class="card-body"><div style="height:230px;"><canvas id="chartAccount"></canvas></div></div>
            </div>
        </div>
        <div class="col-12 col-md-3">
            <div class="card border shadow-sm h-100" style="border-color:#b6ccfe!important;border-radius:12px;">
                <div class="card-header bg-white fw-bold border-0"><i class="bi bi-bar-chart text-primary me-2"></i><?= t('By Status') ?></div>
                <div class="card-body"><div style="height:230px;"><canvas id="chartStatus"></canvas></div></div>
            </div>
        </div>
    </div>

    <!-- Detail table -->
    <div class="card border shadow-sm" style="border-color:#b6ccfe!important;border-radius:12px;overflow:hidden;">
        <div class="card-header bg-white border-0">
            <h6 class="mb-0 fw-bold text-primary"><i class="bi bi-receipt me-2"></i><?= t('Expense Entries') ?></h6>
        </div>
        <div class="card-body p-0">
            <div class="table-responsive">
                <table data-print-band="always" class="table table-hover align-middle mb-0 w-100" id="expTable">
                    <thead class="table-light">
                        <tr>
                            <th class="ps-3"><?= t('S/No') ?></th>
                            <th><?= t('Date') ?></th>
                            <th><?= t('Reference') ?></th>
                            <th><?= wLabel('Account', 'Shop') ?></th>
                            <th><?= t('Paid To') ?></th>
                            <th><?= t('Description') ?></th>
                            <th class="text-end"><?= t('Amount') ?></th>
                            <th class="pe-3 text-center"><?= t('Status') ?></th>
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
    #expTable thead th { border-top: none; font-size: .72rem; text-transform: uppercase; color: #6c757d; letter-spacing: .3px; }
    .badge-status { font-size: .68rem; padding: .35em .6em; border-radius: 6px; }
    @media print {
        .d-print-none, .dataTables_filter, .dataTables_paginate, .dataTables_info, .dataTables_length { display: none !important; }
        /* Blank-first-page fix: zero ONLY top spacing (navbar reserve); never
           touch padding-bottom (print_footer_css.php needs it). */
        body { padding-top: 0 !important; margin-top: 0 !important; }
        .container-fluid { padding: 0 !important; }
        .card { border: none !important; box-shadow: none !important; }
        #chartRow .card, #summaryCards .card { border: 1px solid #b6ccfe !important; print-color-adjust: exact; -webkit-print-color-adjust: exact; }
        .card-header { background: #fff !important; }
        canvas { print-color-adjust: exact; -webkit-print-color-adjust: exact; max-width: 100% !important; }
        #expTable { border: 1px solid #000 !important; }
        #expTable th { background-color: #f1f5ff !important; border: 1px solid #000 !important; color: #000 !important; -webkit-print-color-adjust: exact; }
        #expTable td { border: 1px solid #dee2e6 !important; }
        .badge-status { border: 1px solid #999 !important; }
    }
    /* Canonical I/E Print margin — see i_e_print.md §1 */
    @page { margin: 10mm 8mm 16mm 8mm; }
</style>

<script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
<script>
$(function () {
    const POS_SIMPLE = <?= json_encode($posSimple) ?>;
    const PT = {
        noExpenseEntriesFound: <?= json_encode(t('No expense entries found.')) ?>,
        noMatchingRecords: <?= json_encode(t('No matching records.')) ?>,
        expenses: <?= json_encode(t('Expenses')) ?>,
        amount: <?= json_encode(t('Amount')) ?>,
        error: <?= json_encode(t('Error')) ?>,
        couldNotLoadReport: <?= json_encode(t('Could not load the report.')) ?>,
        unclassified: <?= json_encode(t('Unclassified')) ?>,
        serverErrorLoadingReport: <?= json_encode(t('Server error loading the report.')) ?>,
    };
    const CURRENCY = '<?= htmlspecialchars($currency, ENT_QUOTES) ?>';
    const DATA_URL = '<?= buildUrl('api/account/get_expense_report.php') ?>';
    const BLUE = '#0d6efd';
    const fmt  = n => CURRENCY + ' ' + Number(n || 0).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });

    const STATUS_BG = { paid:'#052c65', approved:'#0d6efd', reviewed:'#bfdbfe', pending:'#e9ecef', rejected:'#dc3545' };
    const STATUS_FG = { paid:'#fff', approved:'#fff', reviewed:'#1e3a8a', pending:'#495057', rejected:'#fff' };
    function badge(s) {
        const k = (s || '').toLowerCase();
        const bg = STATUS_BG[k] || '#0d6efd', fg = STATUS_FG[k] || '#fff';
        return `<span class="badge-status" style="background:${bg};color:${fg};">${(s || '').toUpperCase()}</span>`;
    }
    function esc(t) { return $('<div>').text(t == null ? '' : t).html(); }

    // ── Select2 filters ───────────────────────────────────────────────────
    $('#f-project, #f-account, #f-warehouse, #f-status').select2({ theme: 'bootstrap-5', allowClear: true, width: '100%' });

    // ── DataTable (per §UI-2) ─────────────────────────────────────────────
    const table = $('#expTable').DataTable({
        responsive: false, scrollX: false, pageLength: 25, order: [[0, 'asc']],
        dom: 'rtip', columnDefs: [{ targets: 6, className: 'text-end' }, { targets: 7, className: 'text-center' }],
        language: { emptyTable: PT.noExpenseEntriesFound, zeroRecords: PT.noMatchingRecords }
    });

    // ── Charts ────────────────────────────────────────────────────────────
    let cTrend, cAccount, cStatus;
    const baseOpts = { responsive: true, maintainAspectRatio: false, animation: false, plugins: { legend: { labels: { boxWidth: 12, font: { size: 10 } } } } };

    function renderCharts(charts) {
        [cTrend, cAccount, cStatus].forEach(c => c && c.destroy());
        const blues = ['#0d6efd', '#052c65', '#6ea8fe', '#cfe2ff', '#1e3a8a', '#9ec5fe', '#bfdbfe', '#084298', '#3b82f6', '#1d4ed8'];

        cTrend = new Chart(document.getElementById('chartTrend'), {
            type: 'line',
            data: { labels: charts.monthly_trend.map(r => r.label),
                    datasets: [{ label: PT.expenses, data: charts.monthly_trend.map(r => +r.value), borderColor: BLUE, backgroundColor: 'rgba(13,110,253,.12)', fill: true, tension: .3, pointRadius: 2 }] },
            options: { ...baseOpts, plugins: { legend: { display: false } }, scales: { y: { ticks: { font: { size: 9 } } }, x: { ticks: { font: { size: 9 } } } } }
        });

        cAccount = new Chart(document.getElementById('chartAccount'), {
            type: 'doughnut',
            data: { labels: charts.by_account.map(r => r.name),
                    datasets: [{ data: charts.by_account.map(r => +r.total), backgroundColor: blues }] },
            options: { ...baseOpts }
        });

        cStatus = new Chart(document.getElementById('chartStatus'), {
            type: 'bar',
            data: { labels: charts.by_status.map(r => (r.status || '').toUpperCase()),
                    datasets: [{ label: PT.amount, data: charts.by_status.map(r => +r.total), backgroundColor: BLUE }] },
            options: { ...baseOpts, plugins: { legend: { display: false } }, scales: { y: { ticks: { font: { size: 9 } } }, x: { ticks: { font: { size: 9 } } } } }
        });
    }

    // ── Load (AJAX) ───────────────────────────────────────────────────────
    function loadReport() {
        const params = {
            date_from: $('#f-from').val(), date_to: $('#f-to').val(),
            project_id: $('#f-project').val() || '',
            expense_account_id: $('#f-account').val() || '',
            warehouse_id: $('#f-warehouse').val() || '',
            status: $('#f-status').val() || ''
        };
        $.getJSON(DATA_URL, params)
            .done(function (res) {
                if (!res || !res.success) {
                    Swal.fire({ icon: 'error', title: PT.error, text: (res && res.message) || PT.couldNotLoadReport });
                    return;
                }
                $('#stat-total').text(fmt(res.summary.total_amount));
                $('#stat-count').text(Number(res.summary.entry_count).toLocaleString());
                $('#stat-avg').text(fmt(res.summary.avg_amount));
                $('#stat-approved').text(fmt(res.summary.approved_amount));

                renderCharts(res.charts);

                table.clear();
                res.rows.forEach((r, i) => table.row.add([
                    i + 1,
                    r.expense_date ? new Date(r.expense_date).toLocaleDateString() : '',
                    esc(r.reference_number || ''),
                    ((v => v ? (POS_SIMPLE ? caseFormatJs(v) : esc(v)) : PT.unclassified)(POS_SIMPLE ? r.warehouse_name : r.expense_account_name)),
                    r.paid_to_name ? caseFormatJs(r.paid_to_name) : '—',
                    esc(r.description || ''),
                    fmt(r.amount),
                    badge(r.status)
                ]));
                table.draw();
            })
            .fail(() => Swal.fire({ icon: 'error', title: PT.error, text: PT.serverErrorLoadingReport }));
    }

    $('#filterForm').on('submit', e => { e.preventDefault(); loadReport(); });
    $('#f-project, #f-account, #f-warehouse, #f-status').on('change', loadReport);

    loadReport();
    if (typeof logReportAction === 'function') logReportAction('Viewed Expense Report', 'Loaded expense report');
});
</script>

<?php require_once ROOT_DIR . '/includes/print_footer_css.php'; ?>
<div class="d-none d-print-block">
    <?php require_once ROOT_DIR . '/includes/print_footer_html.php'; ?>
</div>

<?php includeFooter(); ob_end_flush(); ?>
