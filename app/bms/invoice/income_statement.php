<?php
// app/bms/invoice/income_statement.php
ob_start();
require_once __DIR__ . '/../../../roots.php';
require_once __DIR__ . '/../../../helpers.php';
require_once __DIR__ . '/../../../core/permissions.php';
includeHeader();

autoEnforcePermission('income_statement');

$start_date = $_GET['start_date'] ?? date('Y-m-01');
$end_date = $_GET['end_date'] ?? date('Y-m-t');

// Used to choose the dropdown's default-option label (admins see "All Projects",
// non-admins see "All My Projects" because their consolidated view is scoped).
$is_admin_user = isAdmin();
?>

<div class="container-fluid py-4">
    <!-- Professional Print Header -->
    <div class="print-header d-none d-print-block text-center mb-4">
        <div class="mt-3 text-center">
            <h2 style="color: #495057; font-weight: 600; text-transform: uppercase; margin: 5px 0; font-size: 16pt; letter-spacing: 2px;"><?= htmlspecialchars(t('PROFIT OR LOSS STATEMENT')) ?></h2>
            <p style="color: #6c757d; margin: 0; font-size: 10pt;"><?= htmlspecialchars(t('Official document summarizing operational performance and net profitability.')) ?></p>
            <p style="color: #444; margin: 5px 0 0; font-size: 9pt; font-weight: 600; text-transform: uppercase;"><?= htmlspecialchars(t('Period:')) ?> <?= date('d M Y', strtotime($start_date)) ?> - <?= date('d M Y', strtotime($end_date)) ?></p>
            <p style="color: #444; margin: 5px 0 0; font-size: 9pt; font-weight: 600; text-transform: uppercase;"><?= htmlspecialchars(t('Generated At:')) ?> <?= date('d M Y, h:i A') ?></p>
        </div>
        <div style="border-bottom: 3px solid #0d6efd; margin-top: 15px; margin-bottom: 25px;"></div>
    </div>

    <!-- Print Summary Cards -->
    <div class="d-none d-print-block mb-4">
        <div class="row g-2">
            <div class="col" style="flex: 1 0 0%;">
                <div style="border: 1px solid #dee2e6; padding: 10px; border-radius: 0; text-align: center;">
                    <p style="color: #666; font-size: 8pt; text-transform: uppercase; margin-bottom: 2px; font-weight: 600;"><?= htmlspecialchars(t('Total Revenue')) ?></p>
                    <h4 style="color: #0d6efd; font-weight: 800; margin: 0; font-size: 14pt;" id="printTotalRev">0.00</h4>
                </div>
            </div>
            <div class="col" style="flex: 1 0 0%;">
                <div style="border: 1px solid #dee2e6; padding: 10px; border-radius: 0; text-align: center;">
                    <p style="color: #666; font-size: 8pt; text-transform: uppercase; margin-bottom: 2px; font-weight: 600;"><?= htmlspecialchars(t('Cost of Sales')) ?></p>
                    <h4 style="color: #e67e22; font-weight: 800; margin: 0; font-size: 14pt;" id="printTotalCogs">0.00</h4>
                </div>
            </div>
            <div class="col" style="flex: 1 0 0%;">
                <div style="border: 1px solid #dee2e6; padding: 10px; border-radius: 0; text-align: center;">
                    <p style="color: #666; font-size: 8pt; text-transform: uppercase; margin-bottom: 2px; font-weight: 600;"><?= htmlspecialchars(t('Expenses')) ?></p>
                    <h4 style="color: #e74c3c; font-weight: 800; margin: 0; font-size: 14pt;" id="printTotalExp">0.00</h4>
                </div>
            </div>
            <div class="col" style="flex: 1 0 0%;">
                <div style="border: 1px solid #dee2e6; padding: 10px; border-radius: 0; text-align: center;">
                    <p style="color: #666; font-size: 8pt; text-transform: uppercase; margin-bottom: 2px; font-weight: 600;"><?= htmlspecialchars(t('Net Income')) ?></p>
                    <h4 style="color: #2ecc71; font-weight: 800; margin: 0; font-size: 14pt;" id="printNetIncome">0.00</h4>
                </div>
            </div>
        </div>
    </div>
    <!-- Header -->
    <div class="row mb-4 align-items-center d-print-none">
        <div class="col-md-6">
            <h2 class="fw-bold text-primary mb-0"><i class="bi bi-graph-up-arrow me-2"></i><?= htmlspecialchars(t('Income Statement')) ?></h2>
            <p class="text-muted mb-0"><?= htmlspecialchars(t('Profit or Loss analysis for the current fiscal period')) ?></p>
        </div>
        <div class="col-md-6 text-end">
            <div class="btn-group shadow-sm">
                <button class="btn btn-outline-primary fw-bold" onclick="window.print()">
                    <i class="bi bi-printer me-1"></i> <?= htmlspecialchars(t('Print')) ?>
                </button>
                <button class="btn btn-primary fw-bold" onclick="exportExcel()">
                    <i class="bi bi-file-earmark-excel me-1"></i> <?= htmlspecialchars(t('Export')) ?>
                </button>
            </div>
        </div>
    </div>

    <!-- Filter Card -->
    <div class="card border-0 shadow-sm mb-4 d-print-none" style="border-radius: 12px;">
        <div class="card-body p-4">
            <form id="filterForm" class="row g-3 align-items-end">
                <div class="col-md-3">
                    <label class="form-label small fw-bold text-muted text-uppercase mb-1"><?= htmlspecialchars(t('Period Start')) ?></label>
                    <input type="date" class="form-control rounded-3 border-light shadow-sm" id="start_date" name="start_date" value="<?= $start_date ?>">
                </div>
                <div class="col-md-3">
                    <label class="form-label small fw-bold text-muted text-uppercase mb-1"><?= htmlspecialchars(t('Period End')) ?></label>
                    <input type="date" class="form-control rounded-3 border-light shadow-sm" id="end_date" name="end_date" value="<?= $end_date ?>">
                </div>
                <?php if (projectsModuleActive()): ?>
                <div class="col-md-2">
                    <label class="form-label small fw-bold text-muted text-uppercase mb-1"><?= htmlspecialchars(t('Project')) ?></label>
                    <select class="form-select rounded-3 border-light shadow-sm" id="project_id" name="project_id">
                        <option value=""><?= $is_admin_user ? t('All Projects (Consolidated)') : t('All My Projects') ?></option>
                    </select>
                </div>
                <?php endif; ?>
                <div class="col-md-2">
                    <label class="form-label small fw-bold text-muted text-uppercase mb-1"><?= wLabel('Warehouse', 'Shop') ?></label>
                    <select class="form-select rounded-3 border-light shadow-sm" id="warehouse_id" name="warehouse_id">
                        <option value=""><?= $is_admin_user ? wLabel('All Warehouses', 'All Shops') : wLabel('All My Warehouses', 'All My Shops') ?></option>
                    </select>
                </div>
                <div class="col-md-2">
                    <button type="submit" class="btn btn-dark w-100 py-2 fw-bold shadow-sm rounded-3">
                        <i class="bi bi-filter me-1"></i> <?= htmlspecialchars(t('Update Analysis')) ?>
                    </button>
                </div>
            </form>
        </div>
    </div>

    <!-- Summary Metrics -->
    <div class="row g-3 mb-4" id="summaryCards">
        <div class="col-md-3">
            <div class="card border-0 shadow-sm h-100" style="border-radius: 15px; background-color: #d1e7dd !important;">
                <div class="card-body p-4">
                    <p class="text-muted small text-uppercase fw-bold mb-1"><?= htmlspecialchars(t('Total Revenue')) ?></p>
                    <h3 class="fw-bold mb-0 text-dark" id="totalRevenue">0.00</h3>
                </div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="card border-0 shadow-sm h-100" style="border-radius: 15px; background-color: #d1e7dd !important;">
                <div class="card-body p-4">
                    <p class="text-muted small text-uppercase fw-bold mb-1"><?= htmlspecialchars(t('Cost of Sales')) ?></p>
                    <h3 class="fw-bold mb-0 text-dark" id="totalCOGS">0.00</h3>
                </div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="card border-0 shadow-sm h-100" style="border-radius: 15px; background-color: #d1e7dd !important;">
                <div class="card-body p-4">
                    <p class="text-muted small text-uppercase fw-bold mb-1"><?= htmlspecialchars(t('Expenses')) ?></p>
                    <h3 class="fw-bold mb-0 text-dark" id="totalExpenses">0.00</h3>
                </div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="card border-0 shadow-sm h-100" style="border-radius: 15px; background-color: #d1e7dd !important;">
                <div class="card-body p-4">
                    <p class="text-muted small text-uppercase fw-bold mb-1"><?= htmlspecialchars(t('Net Income')) ?></p>
                    <h3 class="fw-bold mb-0 text-dark" id="netIncome">0.00</h3>
                </div>
            </div>
        </div>
    </div>

    <div id="classificationWarning" class="alert alert-warning border-0 py-2 px-3 mb-3 d-print-none d-none" style="font-size: 0.85rem;">
        <i class="bi bi-info-circle-fill me-2"></i>
        <span id="classificationWarningText"></span>
    </div>
    <div id="projectFilterNotice" class="alert alert-info border-0 py-2 px-3 mb-3 d-print-none d-none" style="font-size: 0.85rem;">
        <i class="bi bi-info-circle me-2"></i>
        <?= htmlspecialchars(t('Project filter is active. Manual journal entries (no project tag) and company-wide salaries are')) ?> <strong><?= htmlspecialchars(t('excluded')) ?></strong> <?= htmlspecialchars(t('from this view.')) ?>
    </div>
    <div id="scopedAccessNotice" class="alert alert-secondary border-0 py-2 px-3 mb-3 d-print-none d-none" style="font-size: 0.85rem;">
        <i class="bi bi-shield-lock me-2"></i>
        <span id="scopedAccessText"></span>
    </div>
    <div id="draftJournalsNotice" class="alert alert-warning border-0 py-2 px-3 mb-3 d-print-none d-none" style="font-size: 0.85rem;">
        <i class="bi bi-pencil-square me-2"></i>
        <span id="draftJournalsText"></span>
    </div>
    <div id="unpaidPayrollNotice" class="alert alert-warning border-0 py-2 px-3 mb-3 d-print-none d-none" style="font-size: 0.85rem;">
        <i class="bi bi-cash-stack me-2"></i>
        <span id="unpaidPayrollText"></span>
    </div>

    <!-- Detailed breakdown — structured P&L with server-side totals -->
    <div class="card border-0 shadow-lg print-flow-card" style="border-radius: 15px; overflow: hidden;">
        <div class="card-header bg-white py-3 border-0 d-flex justify-content-between align-items-center">
            <h5 class="mb-0 fw-bold"><?= htmlspecialchars(t('Statement of Profit or Loss')) ?></h5>
            <small class="text-muted" id="periodLabel"></small>
        </div>
        <div class="card-body p-0">
            <div class="table-responsive">
                <table data-print-band="always" class="table align-middle mb-0 pl-table" id="reportTable">
                    <thead class="bg-light">
                        <tr class="text-muted text-uppercase" style="font-size: 0.78rem;">
                            <th class="ps-4 py-2"><?= htmlspecialchars(t('Account Description')) ?></th>
                            <th class="text-end py-2"><?= htmlspecialchars(t('Previous Period')) ?></th>
                            <th class="text-end pe-4 py-2"><?= htmlspecialchars(t('Current Period')) ?></th>
                            <th class="text-center py-2 d-print-none" style="width:48px;"><?= htmlspecialchars(t('View')) ?></th>
                        </tr>
                    </thead>
                    <tbody id="reportContent">
                        <!-- Revenue -->
                        <tr class="pl-section-header"><td colspan="4" class="ps-3 py-2 bg-light fw-bold text-uppercase" style="letter-spacing: 1px; font-size: 0.8rem; color: #495057;"><?= htmlspecialchars(t('REVENUE')) ?></td></tr>
                        <tbody id="revenueBody"></tbody>
                        <tr class="pl-subtotal"><td class="ps-4 py-2" style="font-size: 0.9rem;"><?= htmlspecialchars(t('Total Revenue')) ?></td><td class="text-end font-monospace py-2" style="font-size: 0.9rem; border-top: 1.5px solid #dee2e6;" id="revenuePrevSubtotal">0.00</td><td class="text-end pe-4 fw-bold font-monospace py-2" style="font-size: 0.95rem; border-top: 1.5px solid #dee2e6;" id="revenueSubtotal">0.00</td></tr>

                        <!-- (Informational) Sales Returns processed this period — hidden when zero -->
                        <tr class="pl-info-row d-none" id="salesReturnsRow">
                            <td class="ps-5 py-1 fst-italic text-muted" style="font-size: 0.82rem;">
                                <i class="bi bi-info-circle me-1"></i>
                                <?= htmlspecialchars(t('Sales returns processed (for reference; already netted within Revenue)')) ?>
                            </td>
                            <td class="text-end font-monospace text-muted py-1" style="font-size: 0.8rem;" id="salesReturnsPrev">0.00</td>
                            <td class="text-end pe-4 font-monospace text-muted py-1" style="font-size: 0.82rem;" id="salesReturnsCurrent">0.00</td>
                        </tr>

                        <!-- COGS -->
                        <tr class="pl-section-header"><td colspan="4" class="ps-3 py-2 bg-light fw-bold text-uppercase" style="letter-spacing: 1px; font-size: 0.8rem; color: #495057;"><?= htmlspecialchars(t('LESS: COST OF GOODS SOLD')) ?></td></tr>
                        <tbody id="cogsBody"></tbody>
                        <tr class="pl-subtotal"><td class="ps-4 py-2" style="font-size: 0.9rem;"><?= htmlspecialchars(t('Total Cost of Goods Sold')) ?></td><td class="text-end font-monospace py-2" style="font-size: 0.9rem; border-top: 1.5px solid #dee2e6;" id="cogsPrevSubtotal">0.00</td><td class="text-end pe-4 fw-bold font-monospace py-2" style="font-size: 0.95rem; border-top: 1.5px solid #dee2e6;" id="cogsSubtotal">0.00</td></tr>

                        <!-- Gross Profit -->
                        <tr class="pl-gross-profit"><td class="ps-4 fw-bold text-uppercase py-2" style="font-size: 0.92rem; letter-spacing: 0.5px;"><?= htmlspecialchars(t('GROSS PROFIT')) ?> <small class="text-muted ms-2 fw-normal" id="grossMarginLabel"></small></td><td class="text-end font-monospace fw-semibold py-2" style="font-size: 0.95rem;" id="grossProfitPrev">0.00</td><td class="text-end pe-4 fw-bold font-monospace py-2" style="font-size: 1.0rem; border-top: 2px solid #0d6efd; border-bottom: 1px solid #dee2e6;" id="grossProfit">0.00</td></tr>

                        <!-- Operating Expenses -->
                        <tr class="pl-section-header"><td colspan="4" class="ps-3 py-2 bg-light fw-bold text-uppercase" style="letter-spacing: 1px; font-size: 0.8rem; color: #495057;"><?= htmlspecialchars(t('LESS: OPERATING EXPENSES')) ?></td></tr>
                        <tbody id="expensesBody"></tbody>
                        <tr class="pl-subtotal"><td class="ps-4 py-2" style="font-size: 0.9rem;"><?= htmlspecialchars(t('Total Operating Expenses')) ?></td><td class="text-end font-monospace py-2" style="font-size: 0.9rem; border-top: 1.5px solid #dee2e6;" id="expensesPrevSubtotal">0.00</td><td class="text-end pe-4 fw-bold font-monospace py-2" style="font-size: 0.95rem; border-top: 1.5px solid #dee2e6;" id="expensesSubtotal">0.00</td></tr>

                        <!-- Operating Profit (EBIT) -->
                        <tr class="pl-operating-profit"><td class="ps-4 fw-bold text-uppercase py-2" style="font-size: 0.92rem; letter-spacing: 0.5px;"><?= htmlspecialchars(t('OPERATING PROFIT (EBIT)')) ?> <small class="text-muted ms-2 fw-normal" id="operatingMarginLabel"></small></td><td class="text-end font-monospace fw-semibold py-2" style="font-size: 0.95rem;" id="operatingProfitPrev">0.00</td><td class="text-end pe-4 fw-bold font-monospace py-2" style="font-size: 1.0rem; border-top: 2px solid #0d6efd; border-bottom: 1px solid #dee2e6;" id="operatingProfit">0.00</td></tr>

                        <!-- Other Income (non-operating) -->
                        <tr class="pl-section-header" id="otherIncomeSection"><td colspan="4" class="ps-3 py-2 bg-light fw-bold text-uppercase" style="letter-spacing: 1px; font-size: 0.8rem; color: #495057;"><?= htmlspecialchars(t('OTHER INCOME')) ?></td></tr>
                        <tbody id="otherIncomeBody"></tbody>
                        <tr class="pl-subtotal" id="otherIncomeSubtotalRow"><td class="ps-4 py-2" style="font-size: 0.9rem;"><?= htmlspecialchars(t('Total Other Income')) ?></td><td class="text-end font-monospace py-2" style="font-size: 0.9rem; border-top: 1.5px solid #dee2e6;" id="otherIncomePrevSubtotal">0.00</td><td class="text-end pe-4 fw-bold font-monospace py-2" style="font-size: 0.95rem; border-top: 1.5px solid #dee2e6;" id="otherIncomeSubtotal">0.00</td></tr>

                        <!-- Finance Costs (required on face per IAS 1) -->
                        <tr class="pl-section-header"><td colspan="4" class="ps-3 py-2 bg-light fw-bold text-uppercase" style="letter-spacing: 1px; font-size: 0.8rem; color: #495057;"><?= htmlspecialchars(t('FINANCE COSTS')) ?></td></tr>
                        <tbody id="financeBody"></tbody>
                        <tr class="pl-subtotal" id="financeSubtotalRow"><td class="ps-4 py-2" style="font-size: 0.9rem;"><?= htmlspecialchars(t('Total Finance Costs')) ?></td><td class="text-end font-monospace py-2" style="font-size: 0.9rem; border-top: 1.5px solid #dee2e6;" id="financePrevSubtotal">0.00</td><td class="text-end pe-4 fw-bold font-monospace py-2" style="font-size: 0.95rem; border-top: 1.5px solid #dee2e6;" id="financeSubtotal">0.00</td></tr>

                        <!-- Income Tax (provision) -->
                        <tr class="pl-info-row" id="incomeTaxRow"><td class="ps-4 py-2 text-muted" style="font-size: 0.88rem;"><?= htmlspecialchars(t('Less: Income Tax (provision)')) ?> <small class="text-muted fst-italic ms-1"><?= htmlspecialchars(t('— post monthly via Finance → Journal Entries')) ?></small></td><td class="text-end font-monospace text-muted py-2" style="font-size: 0.88rem;" id="incomeTaxPrev">0.00</td><td class="text-end pe-4 font-monospace py-2" style="font-size: 0.9rem;" id="incomeTax">0.00</td></tr>

                        <!-- Profit Before Tax -->
                        <tr class="pl-info-row" id="profitBeforeTaxRow"><td class="ps-4 fw-semibold text-uppercase py-2" style="font-size: 0.9rem; letter-spacing: 0.5px;"><?= htmlspecialchars(t('PROFIT BEFORE TAX')) ?></td><td class="text-end font-monospace fw-semibold py-2" style="font-size: 0.9rem;" id="profitBeforeTaxPrev">0.00</td><td class="text-end pe-4 fw-semibold font-monospace py-2" style="font-size: 0.95rem; border-top: 1px solid #dee2e6;" id="profitBeforeTax">0.00</td></tr>

                        <!-- Net Profit For Period -->
                        <tr class="pl-net-profit"><td class="ps-4 fw-bold text-uppercase py-3" style="font-size: 1.0rem; letter-spacing: 1px;"><?= htmlspecialchars(t('NET PROFIT FOR PERIOD')) ?> <small class="text-muted ms-2 fw-normal" id="netMarginLabel"></small></td><td class="text-end font-monospace fw-semibold py-3" style="font-size: 1.0rem;" id="netIncomePrev">0.00</td><td class="text-end pe-4 fw-bold font-monospace py-3" style="font-size: 1.15rem; border-top: 3px double #0d6efd;" id="netIncomeFinal">0.00</td></tr>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<!-- Drill-down modal: contributing records for a clicked P&L line (screen only) -->
<div class="modal fade d-print-none" id="drillModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-scrollable">
        <div class="modal-content border-0 shadow">
            <div class="modal-header bg-primary text-white">
                <h5 class="modal-title"><i class="bi bi-list-ul me-2"></i><span id="drillTitle"><?= htmlspecialchars(t('Contributing records')) ?></span></h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="<?= htmlspecialchars(t('Close')) ?>"></button>
            </div>
            <div class="modal-body p-0">
                <div class="px-3 pt-2"><small class="text-muted" id="drillCount"></small></div>
                <div class="text-center py-4 d-none" id="drillLoading"><div class="spinner-border spinner-border-sm text-primary"></div> <?= htmlspecialchars(t('Loading…')) ?></div>
                <div class="table-responsive" id="drillTableWrap">
                    <table class="table table-hover table-sm align-middle mb-0" id="drillTable" style="width:100%;">
                        <thead class="table-light">
                            <tr>
                                <th class="ps-3"><?= htmlspecialchars(t('S/NO')) ?></th>
                                <th class="text-center"><?= htmlspecialchars(t('GL')) ?></th>
                                <th><?= htmlspecialchars(t('Type')) ?></th>
                                <th><?= htmlspecialchars(t('Doc Reference')) ?></th>
                                <th><?= htmlspecialchars(t('Date')) ?></th>
                                <th><?= htmlspecialchars(t('Party / Detail')) ?></th>
                                <th class="text-center"><?= htmlspecialchars(t('Status')) ?></th>
                                <th class="text-end pe-3"><?= htmlspecialchars(t('Amount')) ?></th>
                            </tr>
                        </thead>
                        <tbody></tbody>
                        <tfoot>
                            <tr class="fw-bold border-top">
                                <td colspan="7" class="text-end"><?= htmlspecialchars(t('GL Total (recognised)')) ?></td>
                                <td class="text-end pe-3 font-monospace" id="drillTotal">0.00</td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><?= htmlspecialchars(t('Close')) ?></button>
            </div>
        </div>
    </div>
</div>

<script>
$(document).ready(function() {
    loadProjectsThenReport();

    // Delegated click for the per-line drill-down view icons.
    $(document).on('click', '.drill-btn', function () {
        let drill = {};
        try { drill = JSON.parse(decodeURIComponent($(this).data('drill'))); } catch (e) { return; }
        openDrill(drill, $(this).data('name') || <?= tj('Contributing records') ?>);
    });

    $('#filterForm').on('submit', function(e) {
        e.preventDefault();
        loadReport();
    });
});

function loadProjectsThenReport() {
    $.getJSON('<?= buildUrl('api/account/get_projects_for_filter.php') ?>', function(resp) {
        if (resp && resp.success && Array.isArray(resp.projects)) {
            const $sel = $('#project_id');
            resp.projects.forEach(p => {
                $sel.append('<option value="' + p.project_id + '">' + p.project_name + '</option>');
            });
        }
    }).always(function() {
        // Searchable dropdown (per ui-constants §UI-3). Reloads the report on change.
        if ($.fn.select2) {
            $('#project_id').select2({ theme: 'bootstrap-5', width: '100%', placeholder: <?= tj('Select project…') ?>, allowClear: true })
                            .on('change', function () { loadWarehouses($(this).val() || ''); });
        } else {
            $('#project_id').on('change', function () { loadWarehouses($(this).val() || ''); });
        }
        loadWarehouses('');
    });
}

// Cascades from the chosen project: narrows to that project's own linked
// warehouses + any warehouse not tied to a project (see
// api/account/get_warehouses_for_filter.php's own doc comment).
function loadWarehouses(projectId) {
    const $sel = $('#warehouse_id');
    const currentVal = $sel.val();
    $.getJSON('<?= buildUrl('api/account/get_warehouses_for_filter.php') ?>', { project_id: projectId }, function(resp) {
        $sel.find('option:not(:first)').remove();
        if (resp && resp.success && Array.isArray(resp.warehouses)) {
            resp.warehouses.forEach(w => {
                $sel.append('<option value="' + w.warehouse_id + '">' + w.warehouse_name + '</option>');
            });
        }
        // Keep the previous selection if it's still a valid option after narrowing.
        if (currentVal && $sel.find('option[value="' + currentVal + '"]').length) {
            $sel.val(currentVal);
        }
        if ($.fn.select2 && !$sel.hasClass('select2-hidden-accessible')) {
            $sel.select2({ theme: 'bootstrap-5', width: '100%', placeholder: <?= tj('Select warehouse…') ?>, allowClear: true })
                .on('change', loadReport);
        }
        if ($.fn.select2) $sel.trigger('change.select2');
    }).always(loadReport);
}

function loadReport() {
    const start = $('#start_date').val();
    const end = $('#end_date').val();
    const projectId = $('#project_id').val() || '';
    const warehouseId = $('#warehouse_id').val() || '';

    if (typeof logReportAction === 'function') {
        logReportAction('Viewed P&L Statement', 'Analysis for ' + start + ' to ' + end + (projectId ? ' • project ' + projectId : ''));
    }

    $('body').css('cursor', 'wait');

    $.ajax({
        url: '<?= buildUrl('api/account/get_income_statement.php') ?>',
        type: 'GET',
        data: { start_date: start, end_date: end, project_id: projectId, warehouse_id: warehouseId },
        dataType: 'json',
        success: function(response) {
            if (response.success) {
                renderReport(response.data);
            } else {
                Swal.fire(<?= tj('Error') ?>, response.message || <?= tj('Failed to load report') ?>, 'error');
            }
            $('body').css('cursor', 'default');
        },
        error: function() {
            Swal.fire(<?= tj('Error') ?>, <?= tj('Failed to reach API') ?>, 'error');
            $('body').css('cursor', 'default');
        }
    });
}

function renderReport(data) {
    // ── Render section lines (3 columns: Account, Previous, Current) ──
    // Renders a section as a parent → child → sub TREE. Each row carries a `depth`
    // (indentation), a `kind` ('header' group label / 'leaf' account / 'subtotal'
    // rollup) and nullable amounts. Headers are bold with no amount; subtotals are
    // bold+italic with a top rule; leaves keep the drill-down icon.
    const renderLines = ($body, lines) => {
        $body.empty();
        if (!lines || !lines.length) {
            $body.append(`<tr><td colspan="4" class="ps-5 text-muted fst-italic py-2" style="font-size: 0.85rem;"><?= htmlspecialchars(t('— No activity in this period —')) ?></td></tr>`);
            return;
        }
        lines.forEach(line => {
            const depth = line.depth || 0;
            const kind  = line.kind || 'leaf';
            const pad   = 1.5 + depth * 1.4;                    // rem, indent by level
            const code  = line.account_code ? `<small class="text-muted me-2 font-monospace">${line.account_code}</small>` : '';

            // !important so the parent→child indentation survives PRINT: the global
            // responsive.css rule `th,td{padding:4px 6px !important}` would otherwise
            // reset padding-left and flatten the whole tree on the printout.
            let nameStyle = `padding-left:${pad}rem !important;font-size:0.88rem;`;
            let amtStyle  = 'font-size:0.88rem;';
            let rowStyle  = '';
            if (kind === 'header')   { nameStyle += 'font-weight:700;'; }
            if (kind === 'subtotal') { nameStyle += 'font-weight:700;font-style:italic;'; amtStyle += 'font-weight:700;'; rowStyle = 'border-top:1px solid #dee2e6;'; }

            // Drill-down only on leaf accounts that carry a descriptor.
            let viewCell = '<td class="text-center py-1 d-print-none"></td>';
            if (line.drill && kind === 'leaf') {
                const d  = encodeURIComponent(JSON.stringify(line.drill));
                const nm = String(line.account_name || '').replace(/"/g, '&quot;');
                viewCell = `<td class="text-center py-1 d-print-none">
                    <button class="btn btn-sm btn-link text-primary p-0 drill-btn" data-drill="${d}" data-name="${nm}" title="<?= htmlspecialchars(t('View contributing records')) ?>">
                        <i class="bi bi-eye"></i>
                    </button></td>`;
            }

            const curCell  = (line.current  === null || line.current  === undefined) ? '' : formatMoney(line.current);
            const prevCell = (line.previous === null || line.previous === undefined) ? '' : formatMoney(line.previous);

            $body.append(
                `<tr style="${rowStyle}">
                    <td class="py-1" style="${nameStyle}">${code}${line.account_name}</td>
                    <td class="text-end font-monospace text-muted py-1" style="font-size: 0.85rem;">${prevCell}</td>
                    <td class="text-end pe-4 font-monospace py-1" style="${amtStyle}">${curCell}</td>
                    ${viewCell}
                </tr>`
            );
        });
    };

    const sections = data.sections || {};
    renderLines($('#revenueBody'),      sections.revenue      ? sections.revenue.lines      : []);
    renderLines($('#cogsBody'),         sections.cogs         ? sections.cogs.lines         : []);
    renderLines($('#expensesBody'),     sections.expense      ? sections.expense.lines      : []);
    renderLines($('#otherIncomeBody'),  sections.other_income ? sections.other_income.lines : []);
    renderLines($('#financeBody'),      sections.finance_costs ? sections.finance_costs.lines : []);

    // ── Server-computed totals (we no longer recompute on the client) ──
    const t  = data.totals;
    const tp = t.previous || {};

    // Revenue
    $('#revenueSubtotal').text(formatMoney(t.total_revenue));
    $('#revenuePrevSubtotal').text(formatMoney(tp.total_revenue || 0));

    // Sales Returns (informational row — only shown when non-zero)
    const sr      = +(t.sales_returns || 0);
    const sr_prev = +(tp.sales_returns || 0);
    if (Math.abs(sr) > 0.001 || Math.abs(sr_prev) > 0.001) {
        $('#salesReturnsCurrent').text(formatMoney(sr));
        $('#salesReturnsPrev').text(formatMoney(sr_prev));
        $('#salesReturnsRow').removeClass('d-none');
    } else {
        $('#salesReturnsRow').addClass('d-none');
    }

    // COGS
    $('#cogsSubtotal').text(formatMoney(t.total_cogs));
    $('#cogsPrevSubtotal').text(formatMoney(tp.total_cogs || 0));

    // Gross Profit
    $('#grossProfit').text(formatMoney(t.gross_profit));
    $('#grossProfitPrev').text(formatMoney(tp.gross_profit || 0));

    // Operating Expenses
    $('#expensesSubtotal').text(formatMoney(t.total_expenses));
    $('#expensesPrevSubtotal').text(formatMoney(tp.total_expenses || 0));

    // Operating Profit (EBIT)
    $('#operatingProfit').text(formatMoney(t.operating_profit || 0));
    $('#operatingProfitPrev').text(formatMoney(tp.operating_profit || 0));

    // Other Income — show/hide section when zero
    const oi     = +(t.other_income || 0);
    const oi_prv = +(tp.other_income || 0);
    $('#otherIncomeSubtotal').text(formatMoney(oi));
    $('#otherIncomePrevSubtotal').text(formatMoney(oi_prv));
    if (Math.abs(oi) < 0.001 && Math.abs(oi_prv) < 0.001) {
        $('#otherIncomeSection, #otherIncomeSubtotalRow').addClass('d-none');
    } else {
        $('#otherIncomeSection, #otherIncomeSubtotalRow').removeClass('d-none');
    }

    // Finance Costs — always shown (required on face per IAS 1) but collapsed when zero
    const fc     = +(t.finance_costs || 0);
    const fc_prv = +(tp.finance_costs || 0);
    $('#financeSubtotal').text(formatMoney(fc));
    $('#financePrevSubtotal').text(formatMoney(fc_prv));
    if (Math.abs(fc) < 0.001 && Math.abs(fc_prv) < 0.001) {
        $('#financeSubtotalRow').addClass('d-none');
    } else {
        $('#financeSubtotalRow').removeClass('d-none');
    }

    // Income Tax + Profit Before Tax — BMS has no income-tax mechanism (no tax
    // account, no provision), so these are shown ONLY if tax was actually posted
    // (income_tax != 0). With no tax, Profit Before Tax == Net Profit, so both rows
    // are hidden to avoid a misleading always-zero placeholder. Mirrors the
    // Finance-Costs "collapse when zero" rule above. The API still returns the
    // figures (the Cash Flow Statement's indirect method reads profit_before_tax),
    // so this is presentation-only and auto-restores if a tax mechanism is added.
    const tax     = +(t.income_tax || 0);
    const tax_prv = +(tp.income_tax || 0);
    $('#incomeTax').text(formatMoney(tax));
    $('#incomeTaxPrev').text(formatMoney(tax_prv));
    $('#profitBeforeTax').text(formatMoney(t.profit_before_tax || 0));
    $('#profitBeforeTaxPrev').text(formatMoney(tp.profit_before_tax || 0));
    if (Math.abs(tax) < 0.001 && Math.abs(tax_prv) < 0.001) {
        $('#incomeTaxRow, #profitBeforeTaxRow').addClass('d-none');
    } else {
        $('#incomeTaxRow, #profitBeforeTaxRow').removeClass('d-none');
    }

    // Net Profit For Period (bottom line)
    $('#netIncomeFinal').text(formatMoney(t.net_profit));
    $('#netIncomePrev').text(formatMoney(tp.net_profit || 0));

    // Margin labels next to Gross Profit / EBIT / Net Profit headers.
    // A "% of revenue" ratio is only meaningful when revenue is non-trivial and the
    // ratio is within a sane band. With near-zero revenue (or a corrupt outlier in
    // costs) the percentage explodes into thousands/millions of % — show "n/m" (not
    // meaningful) instead of a misleading number like "-176,467,440.3% of revenue".
    const marginLabel = (pct, revenue) => {
        const rev = Math.abs(+(revenue || 0));
        const p   = +(pct || 0);
        if (rev < 1 || Math.abs(p) > 1000) return '(n/m)';
        return p ? `(${p}% of revenue)` : '';
    };
    $('#grossMarginLabel').text(marginLabel(t.gross_margin_pct, t.total_revenue));
    $('#operatingMarginLabel').text(marginLabel(t.operating_margin_pct, t.total_revenue));
    $('#netMarginLabel').text(marginLabel(t.net_margin_pct, t.total_revenue));

    // Summary card values
    $('#totalRevenue, #printTotalRev').text(formatMoney(t.total_revenue));
    $('#totalCOGS, #printTotalCogs').text(formatMoney(t.total_cogs));
    $('#totalExpenses, #printTotalExp').text(formatMoney(t.total_expenses));
    $('#netIncome, #printNetIncome').text(formatMoney(t.net_profit));

    // Period label in the card header — includes project name when filter is active
    const meta = data.meta || {};
    let periodText = '';
    if (meta.current_start && meta.current_end) {
        periodText = `${meta.current_start} → ${meta.current_end}`;
    }
    if (meta.project_filter_active) {
        const projectName = $('#project_id option:selected').text();
        periodText = `Project: ${projectName} • ${periodText}`;
    }
    $('#periodLabel').text(periodText);

    // ── Classification / project-filter banners ──────────────────────────
    const unc = (meta.unclassified_count|0);
    if (unc > 0) {
        $('#classificationWarningText').text(`${unc} ${<?= tj('account type(s) are not yet classified. Their activity may be missing from the P&L — classify them via Settings → Account Types.') ?>}`);
        $('#classificationWarning').removeClass('d-none');
    } else {
        $('#classificationWarning').addClass('d-none');
    }

    if (meta.project_filter_active) {
        $('#projectFilterNotice').removeClass('d-none');
    } else {
        $('#projectFilterNotice').addClass('d-none');
    }

    // Non-admin: show scope caption so they can see exactly what they're viewing.
    if (meta.is_admin === false) {
        const ids = Array.isArray(meta.scoped_project_ids) ? meta.scoped_project_ids : [];
        const label = ids.length === 0
            ? <?= tj('You have no projects assigned. Only company-wide untagged activity is included.') ?>
            : <?= tj('Viewing your scoped data: {0} assigned project(s) + company-wide untagged activity. Manual journal entries are excluded.') ?>.replace('{0}', ids.length);
        $('#scopedAccessText').text(label);
        $('#scopedAccessNotice').removeClass('d-none');
    } else {
        $('#scopedAccessNotice').addClass('d-none');
    }

    // Completeness warnings — surfaced from meta the engine already computes.
    const drafts = (meta.draft_count | 0);
    if (drafts > 0) {
        $('#draftJournalsText').html(<?= tj('<strong>{0}</strong> manual journal entries still in draft for this period — their amounts are excluded until posted (Finance → Journal Entries).') ?>.replace('{0}', drafts));
        $('#draftJournalsNotice').removeClass('d-none');
    } else {
        $('#draftJournalsNotice').addClass('d-none');
    }

    const unpaidPay = (meta.unpaid_payroll_count | 0);
    if (unpaidPay > 0) {
        $('#unpaidPayrollText').html(<?= tj('<strong>{0}</strong> unpaid payroll records for this period — recognised here on an accrual basis and carried on the Balance Sheet as Salaries Payable until paid.') ?>.replace('{0}', unpaidPay));
        $('#unpaidPayrollNotice').removeClass('d-none');
    } else {
        $('#unpaidPayrollNotice').addClass('d-none');
    }
}

function formatMoney(n) {
    return new Intl.NumberFormat('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }).format(n);
}

// ── Drill-down: list the records that make up a clicked P&L line ──────────────
function drillEsc(s) {
    return String(s == null ? '' : s).replace(/[&<>"]/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]));
}
function drillDate(s) {
    if (!s) return '—';
    const d = new Date(s);
    return isNaN(d) ? drillEsc(s) : d.toLocaleDateString('en-GB', { day: '2-digit', month: 'short', year: 'numeric' });
}
// Status badge — blue scale per ui-constants §UI-1.
function drillStatus(s) {
    const v = String(s || '—').toLowerCase();
    let style = 'background:#e9ecef;color:#495057;'; // pending / draft / default
    if (['paid','posted','refunded'].includes(v))           style = 'background:#052c65;color:#fff;';
    else if (['approved','active'].includes(v))             style = 'background:#0d6efd;color:#fff;';
    else if (['partial','applied','reviewed'].includes(v))  style = 'background:#cfe2ff;color:#084298;';
    else if (['rejected','cancelled','void'].includes(v))   style = 'background:#dc3545;color:#fff;';
    return `<span class="badge" style="${style}padding:4px 9px;border-radius:20px;font-size:0.72rem;">${drillEsc(s || '—')}</span>`;
}
// GL-posted badge for a drill-down row.
function drillGlBadge(posted) {
    return posted
        ? `<span class="badge" style="background:#d1e7dd;color:#0a3622;font-size:0.68rem;padding:3px 6px;border-radius:20px;" title="<?= htmlspecialchars(t('Journal entry posted')) ?>"><?= htmlspecialchars(t('✓ Posted')) ?></span>`
        : `<span class="badge" style="background:#fff3cd;color:#664d03;font-size:0.68rem;padding:3px 6px;border-radius:20px;" title="<?= htmlspecialchars(t('No journal entry yet — not recognised on P&L')) ?>"><?= htmlspecialchars(t('⏳ Pending')) ?></span>`;
}
// Group label appended to the Type badge (invoices source only: collected/recognized/pipeline).
function drillGroupLabel(group) {
    if (group === 'collected')  return '<br><small class="text-success" style="font-size:0.68rem;"><i class="bi bi-check-circle-fill me-1"></i><?= htmlspecialchars(t('Collected')) ?></small>';
    if (group === 'recognized') return '<br><small class="text-warning-emphasis" style="font-size:0.68rem;"><i class="bi bi-hourglass-split me-1"></i><?= htmlspecialchars(t('Recognized')) ?></small>';
    if (group === 'pipeline')   return '<br><small class="text-muted fst-italic" style="font-size:0.68rem;"><i class="bi bi-clock me-1"></i><?= htmlspecialchars(t('Pipeline')) ?></small>';
    return '';
}

// Drill-down DataTable — lazily initialised once, then reloaded via clear()+rows.add()+draw()
// per ui-constants.md §UI-2 (never rebuild raw HTML for a DB-backed table; keeps it fast even
// when an account has hundreds/thousands of contributing records).
let drillTable = null;
function ensureDrillTable() {
    if (drillTable) return drillTable;
    drillTable = $('#drillTable').DataTable({
        responsive: false,
        scrollX: true,
        pageLength: 15,
        order: [],
        dom: 'frtip',
        language: {
            emptyTable: <?= tj('No contributing records found for this period.') ?>,
            zeroRecords: <?= tj('No matching records.') ?>
        },
        // Every render() below is type-aware: DataTables calls render() separately for
        // 'display' (what's shown), 'sort', 'filter' (search index), and 'type' (auto
        // column-type detection) — for EVERY row, not just the visible page. Building
        // full HTML badges / formatting dates for all four on every one of thousands of
        // rows is what made this slow before; only 'display' needs the expensive work,
        // the rest just need a cheap, sortable/searchable primitive.
        columns: [
            { data: 'no', className: 'ps-3' },
            { data: 'gl_posted', className: 'text-center',
              render: (v, type) => type === 'display' ? drillGlBadge(v !== false) : (v !== false ? 1 : 0) },
            { data: 'type',
              render: (v, type, row) => type === 'display'
                  ? `<span class="badge bg-light text-secondary border" style="font-size:0.7rem;font-weight:600;">${drillEsc(v || '—')}</span>${drillGroupLabel(row.group)}`
                  : (v || '') },
            { data: 'ref', className: 'font-monospace fw-semibold', width: '1%' /* keep intrinsic width, no wrap forced */,
              render: (v, type) => type === 'display' ? drillEsc(v || '—') : (v || '') },
            { data: 'date',
              render: (v, type) => type === 'display' ? drillDate(v) : (v || '') },
            { data: 'party',
              render: (v, type) => type === 'display' ? drillEsc(v) : (v || '') },
            { data: 'status', className: 'text-center',
              render: (v, type) => type === 'display' ? drillStatus(v) : (v || '') },
            { data: 'amount', className: 'text-end pe-3 font-monospace',
              render: (v, type) => type === 'display' ? formatMoney(v) : v }
        ],
        createdRow: function (row, data) {
            if (data.group === 'pipeline') $(row).css('opacity', '0.55');
        }
    });
    return drillTable;
}
// Flatten the API's grouped (invoices source) or flat (every other source) shape into one
// array in the SAME order the report already reasons about it (collected → recognized →
// pipeline, or date order for flat sources), tagging a sequential S/NO along the way.
function buildDrillRows(res) {
    const hasGroups = res.collected && (res.collected.length + (res.recognized ? res.recognized.length : 0)) > 0;
    const combined = hasGroups
        ? [].concat(res.collected || [], res.recognized || [], res.pipeline || [])
        : (res.rows || []).slice();
    return combined.map((r, i) => Object.assign({}, r, { no: i + 1 }));
}
function openDrill(drill, name) {
    const params = Object.assign({
        start_date: $('#start_date').val(),
        end_date:   $('#end_date').val(),
        project_id: $('#project_id').val() || '',
        warehouse_id: $('#warehouse_id').val() || ''
    }, drill);

    const table = ensureDrillTable();

    $('#drillTitle').text(name);
    $('#drillCount').text('');
    $('#drillTotal').text('0.00');
    table.clear().draw();
    $('#drillTableWrap').addClass('d-none');
    $('#drillLoading').removeClass('d-none');
    new bootstrap.Modal(document.getElementById('drillModal')).show();

    $.getJSON('<?= buildUrl('api/account/get_income_statement_detail.php') ?>', params, function (res) {
        $('#drillLoading').addClass('d-none');
        $('#drillTableWrap').removeClass('d-none');
        if (!res.success) {
            Swal.fire({ icon: 'error', title: <?= tj('Error') ?>, text: res.message || <?= tj('Failed to load contributing records.') ?> });
            return;
        }
        if (res.title) $('#drillTitle').text(res.title);

        const rowsData = buildDrillRows(res);
        table.clear().rows.add(rowsData).draw();
        table.columns.adjust();

        const pipelineNote = (res.pipeline_total > 0) ? ` — pipeline: ${formatMoney(res.pipeline_total)} not included` : '';
        $('#drillCount').text((res.count || 0) + ' recognised record(s)' + pipelineNote);
        $('#drillTotal').text(formatMoney(res.total || 0));
    }).fail(function () {
        $('#drillLoading').addClass('d-none');
        $('#drillTableWrap').removeClass('d-none');
        table.clear().draw();
        Swal.fire({ icon: 'error', title: <?= tj('Error') ?>, text: <?= tj('Server error while loading contributing records.') ?> });
    });
}

function exportExcel() {
    const start = $('#start_date').val();
    const end = $('#end_date').val();
    const projectId = $('#project_id').val() || '';
    window.location.href = `<?= buildUrl('api/account/export_income_statement.php') ?>?start_date=${start}&end_date=${end}&project_id=${projectId}`;
}

// ── Print: remove navbar padding so content starts on page 1 ──────────────
// CSS alone cannot reliably override header.php's body{padding-top:105px !important}.
// Inline styles (set via JS) always win over stylesheet !important.
window.addEventListener('beforeprint', function () {
    document.body.style.setProperty('padding-top', '0', 'important');
    const cf = document.querySelector('.container-fluid.py-4');
    if (cf) cf.style.setProperty('padding-top', '0', 'important');
});
window.addEventListener('afterprint', function () {
    document.body.style.removeProperty('padding-top');
    const cf = document.querySelector('.container-fluid.py-4');
    if (cf) cf.style.removeProperty('padding-top');
});
</script>

<style>
    .card { border-radius: 12px; }
    .table thead th { border-top: none; }
    .table tbody td { border-bottom: 1px solid #f0f0f0; }
    @media print {
        .d-print-none, #summaryCards { display: none !important; }
        .card { border: none !important; box-shadow: none !important; border-radius: 0 !important; }

        /* Table wasn't starting on the first printed page — same shared-rule
           cause fixed across every list/report page today: the global
           responsive.css rule `.card { page-break-inside: avoid }` applies
           to every .card on every printed page. This report's table card
           can grow tall (many GL accounts), so "never break inside it"
           pushed the whole card to page 2, leaving page 1 with just the
           summary/header. overflow:hidden (inline on the card) is also
           reset, since a card that's allowed to span pages must not clip
           content past its own on-screen box height. */
        .print-flow-card {
            page-break-inside: auto !important;
            break-inside: auto !important;
            overflow: visible !important;
        }

        .table { border: 1px solid #000 !important; }
        .table th { background-color: #f8f9fa !important; border: 1px solid #000 !important; -webkit-print-color-adjust: exact; }
        .table td { border: 1px solid #dee2e6 !important; }
        /* Zero only top spacing — do NOT touch padding-bottom (print_footer_css.php needs it) */
        body { padding-top: 0 !important; margin-top: 0 !important; }
        .container-fluid { margin-top: 0 !important; padding-top: 0 !important; }
        .py-4 { padding-top: 0 !important; }
        footer, .sidebar, .navbar, nav,
        #sidebar, #topbar, #sidebarWrapper,
        [class*="navbar"], [class*="sidebar"] { display: none !important; }

        /* The shared report footer (.print-footer, includes/print_footer_html.php)
           keeps its default FIXED position from print_footer_css.php, so it repeats
           at the bottom of EVERY printed page — same as every other report page. The
           @page bottom margin (16mm) reserves the band it sits in.
           Keep ONE footer only: hide the global footer.php print footer
           (.bms-print-footer) that would otherwise render a duplicate here. */
        .bms-print-footer { display: none !important; }
    }
    /* Canonical I/E Print margin — see i_e_print.md §1 */
    @page { margin: 10mm 8mm 16mm 8mm; }
</style>

<?php require_once ROOT_DIR . '/includes/print_footer_css.php'; ?>
<div class="d-none d-print-block">
    <?php require_once ROOT_DIR . '/includes/print_footer_html.php'; ?>
</div>

<?php includeFooter(); ob_end_flush(); ?>