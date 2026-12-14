<?php
// Include roots configuration
require_once dirname(__DIR__, 3) . '/roots.php';
require_once dirname(__DIR__, 3) . '/core/payment_source.php';

// Enforce permission BEFORE any output
autoEnforcePermission('payroll');

// Fetch company settings for print header
$c_name = getSetting('company_name', 'BMS');
$c_logo = getSetting('company_logo', '');

// Include the header
includeHeader();

logActivity($pdo, $_SESSION['user_id'], 'View payroll', 'User viewed the payroll management list');

$page_title = 'Payroll Management';

$period = $_GET['period'] ?? date('Y-m');

// Initial stats will be loaded via AJAX
$stats = [
    'total_employees' => 0,
    'paid_count' => 0,
    'pending_count' => 0,
    'total_payout' => 0
];

// Fetch Departments for Filter
$dept_stmt = $pdo->query("SELECT * FROM departments WHERE status = 'active' ORDER BY department_name");
$departments = $dept_stmt->fetchAll(PDO::FETCH_ASSOC);

// Define permissions
$can_process_payroll = isAdmin() || canEdit('payroll');
$can_approve_payroll = isAdmin() || canEdit('payroll'); // Usually Edit covers both in this simplified flag context

$selected_period = $period;
$selected_status = $_GET['status'] ?? '';
?>

<div class="container-fluid mt-4">
    <!-- Print Header -->
    <div class="d-none d-print-block text-center mb-1" id="printHeader" style="margin-top: -20px !important;">
       
        <h2 style="color: #495057; font-weight: 600; text-transform: uppercase; margin: 2px 0; font-size: 12pt; letter-spacing: 1px;"><?= htmlspecialchars(t('PAYROLL REGISTRY REPORT')) ?></h2>
        <p style="color: #6c757d; margin: 0; font-size: 8pt;"><?= htmlspecialchars(t('Period:')) ?> <?= date('F Y', strtotime($period . '-01')) ?> | <?= t('Generated on:') ?> <?= date('F j, Y, g:i a') ?></p>
        <div style="border-bottom: 2px solid #0d6efd; margin-top: 5px; margin-bottom: 10px;"></div>
    </div>

    <!-- Print Summary Cards -->
    <div class="d-none d-print-block">
        <div class="row g-3 mb-4">
            <div class="col-3">
                <div style="border: 1px solid #dee2e6; padding: 10px; border-radius: 8px; text-align: center; height: 80px; display: flex; flex-direction: column; justify-content: center; overflow: hidden;">
                    <p style="color: #666; font-size: 8pt; text-transform: uppercase; margin-bottom: 3px; font-weight: 600;"><?= htmlspecialchars(t('Active Staff')) ?></p>
                    <h3 style="color: #333; font-weight: 800; margin: 0; font-size: 14pt; overflow-wrap: break-word;" id="print-stat-total-employees">0</h3>
                </div>
            </div>
            <div class="col-3">
                <div style="border: 1px solid #dee2e6; padding: 10px; border-radius: 8px; text-align: center; height: 80px; display: flex; flex-direction: column; justify-content: center; overflow: hidden;">
                    <p style="color: #666; font-size: 8pt; text-transform: uppercase; margin-bottom: 3px; font-weight: 600;"><?= htmlspecialchars(t('Paid Records')) ?></p>
                    <h3 style="color: #333; font-weight: 800; margin: 0; font-size: 14pt; overflow-wrap: break-word;" id="print-stat-paid-count">0</h3>
                </div>
            </div>
            <div class="col-3">
                <div style="border: 1px solid #dee2e6; padding: 10px; border-radius: 8px; text-align: center; height: 80px; display: flex; flex-direction: column; justify-content: center; overflow: hidden;">
                    <p style="color: #666; font-size: 8pt; text-transform: uppercase; margin-bottom: 3px; font-weight: 600;"><?= htmlspecialchars(t('Pending Payout')) ?></p>
                    <h3 style="color: #333; font-weight: 800; margin: 0; font-size: 14pt; overflow-wrap: break-word;" id="print-stat-pending-count">0</h3>
                </div>
            </div>
            <div class="col-3">
                <div style="border: 1px solid #dee2e6; padding: 10px; border-radius: 8px; text-align: center; height: 80px; display: flex; flex-direction: column; justify-content: center; overflow: hidden;">
                    <p style="color: #666; font-size: 8pt; text-transform: uppercase; margin-bottom: 3px; font-weight: 600;"><?= htmlspecialchars(t('Total Payout')) ?></p>
                    <h3 style="color: #333; font-weight: 800; margin: 0; font-size: 12pt; overflow-wrap: break-word; line-height: 1.1;" id="print-stat-total-payout">0</h3>
                </div>
            </div>
        </div>
    </div>

    <!-- Breadcrumbs -->
    <nav aria-label="breadcrumb" class="mb-3 d-print-none">
        <ol class="breadcrumb">
            <li class="breadcrumb-item"><a href="dashboard.php"><?= htmlspecialchars(t('Dashboard')) ?></a></li>
            <li class="breadcrumb-item"><a href="#"><?= htmlspecialchars(t('Purchases')) ?></a></li>
            <li class="breadcrumb-item active"><?= htmlspecialchars(t('Payroll')) ?></li>
        </ol>
    </nav>

    <!-- Page Header -->
    <div class="row mb-4 d-print-none">
        <div class="col-12">
            <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-3">
                <div>
                    <h2 class="fw-bold text-dark mb-1"><i class="bi bi-cash-stack text-primary"></i> <?= htmlspecialchars(t('Payroll Management')) ?></h2>
                    <p class="text-muted mb-0"><?= htmlspecialchars(t('Manage employee salaries, deductions, and payouts')) ?></p>
                </div>
                <div class="d-grid d-md-block">
                    <a href="<?= getUrl('paye_register') ?>" class="btn btn-outline-primary px-4 shadow-sm me-md-2 mb-2 mb-md-0">
                        <i class="bi bi-person-vcard me-1"></i> <?= htmlspecialchars(t('PAYE Register')) ?>
                    </a>
                    <a href="<?= getUrl('statutory_remittances') ?>" class="btn btn-outline-primary px-4 shadow-sm me-md-2 mb-2 mb-md-0">
                        <i class="bi bi-receipt me-1"></i> <?= htmlspecialchars(t('Statutory Remittances')) ?>
                    </a>
                     <?php if ($can_process_payroll): ?>
                    <button class="btn btn-primary px-4 shadow-sm" data-bs-toggle="modal" data-bs-target="#processPayrollModal">
                        <i class="bi bi-plus-circle me-1"></i> <?= htmlspecialchars(t('Process Payroll')) ?>
                    </button>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>

    <!-- Statistics Cards -->
    <div class="row mb-4 d-print-none">
        <div class="col-md-3 mb-3">
            <div class="card custom-stat-card">
                <div class="card-body">
                    <div class="d-flex justify-content-between">
                        <div>
                            <h4 class="mb-0" id="stat-total-employees">0</h4>
                            <p class="mb-0"><?= htmlspecialchars(t('Active Staff')) ?></p>
                        </div>
                        <div class="align-self-center">
                            <i class="bi bi-people-fill" style="font-size: 2rem;"></i>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-md-3 mb-3">
            <div class="card custom-stat-card">
                <div class="card-body">
                    <div class="d-flex justify-content-between">
                        <div>
                            <h4 class="mb-0" id="stat-paid-count">0</h4>
                            <p class="mb-0"><?= htmlspecialchars(t('Paid Records')) ?></p>
                        </div>
                        <div class="align-self-center">
                            <i class="bi bi-check-circle-fill" style="font-size: 2rem;"></i>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-md-3 mb-3">
            <div class="card custom-stat-card">
                <div class="card-body">
                    <div class="d-flex justify-content-between">
                        <div>
                            <h4 class="mb-0" id="stat-pending-count">0</h4>
                            <p class="mb-0"><?= htmlspecialchars(t('Pending Payout')) ?></p>
                        </div>
                        <div class="align-self-center">
                            <i class="bi bi-clock-history" style="font-size: 2rem;"></i>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-md-3 mb-3">
            <div class="card custom-stat-card">
                <div class="card-body">
                    <div class="d-flex justify-content-between">
                        <div>
                            <h5 class="mb-0 fw-bold" id="stat-total-payout">0</h5>
                            <p class="mb-0"><?= htmlspecialchars(t('Total Payout')) ?></p>
                        </div>
                        <div class="align-self-center">
                            <i class="bi bi-cash-stack" style="font-size: 2rem;"></i>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Filters Card -->
    <div class="card mb-4 d-print-none border-0 shadow-sm">
        <div class="card-header bg-light border-bottom">
            <h6 class="mb-0 fw-bold"><i class="bi bi-funnel"></i> <?= htmlspecialchars(t('Filters & Search')) ?></h6>
        </div>
        <div class="card-body">
            <div class="row g-3">
                <div class="col-md-4">
                    <label class="form-label small fw-bold text-muted"><?= htmlspecialchars(t('Payroll Period')) ?></label>
                    <select id="period_picker" class="form-select">
                        <?php
                        // Last 12 months, plus the month asked for in ?period= (e.g. a month
                        // clicked on the HR Dashboard chart) so it is really the one selected.
                        $periodOptions = [];
                        for ($i = 0; $i <= 11; $i++) $periodOptions[] = date('Y-m', strtotime(date('Y-m-01') . " -$i month"));
                        if (preg_match('/^\d{4}-\d{2}$/', $period) && !in_array($period, $periodOptions, true)) $periodOptions[] = $period;
                        rsort($periodOptions);
                        foreach ($periodOptions as $p): ?>
                            <option value="<?= $p ?>" <?= $period === $p ? 'selected' : '' ?>><?= date('F Y', strtotime($p . '-01')) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-6">
                    <label class="form-label small fw-bold text-muted"><?= htmlspecialchars(t('Department')) ?></label>
                    <select id="dept_filter" class="form-select">
                        <option value=""><?= htmlspecialchars(t('All Departments')) ?></option>
                        <?php foreach($departments as $d): ?>
                            <option value="<?= $d['department_id'] ?>"><?= $d['department_name'] ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-2 d-flex align-items-end">
                    <div class="form-check">
                        <input class="form-check-input" type="checkbox" id="include_inactive">
                        <label class="form-check-label small text-muted" for="include_inactive" title="<?= htmlspecialchars(t('Look up an inactivated employee\'s historical payroll — they can never be selected for a new payroll run')) ?>">
                            <?= htmlspecialchars(t('Include Inactive')) ?>
                        </label>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Actions Bar -->
    <div class="d-print-none mb-4">
        <div class="d-flex flex-wrap align-items-center gap-3">
            <!-- Print/Excel Group -->
            <div class="btn-group shadow-sm bg-white" style="border: 1px solid #dee2e6; border-radius: 8px; overflow: hidden;">
                <button type="button" class="btn btn-white fw-medium px-3 border-0" onclick="printPayroll()" style="background: #fff; color: #444;">
                    <i class="bi bi-printer text-primary me-1"></i> <span class="d-none d-sm-inline"><?= htmlspecialchars(t('Print')) ?></span>
                </button>
                <div style="width: 1px; background: #eee; height: 24px; margin-top: 6px;"></div>
                <button type="button" class="btn btn-white fw-medium px-3 border-0" onclick="exportToExcel()" style="background: #fff; color: #444;">
                    <i class="bi bi-file-earmark-excel text-success me-1"></i> <span class="d-none d-sm-inline"><?= t('Excel') ?></span>
                </button>
            </div>
            
            <!-- Pagesize Group -->
            <div class="d-flex align-items-center bg-white shadow-sm px-3 py-1" style="border: 1px solid #dee2e6; border-radius: 8px;">
                <span class="small text-muted me-2 d-none d-md-inline"><i class="bi bi-list-ol"></i> <?= htmlspecialchars(t('Show:')) ?></span>
                <select class="form-select form-select-sm border-0 fw-bold p-0" style="width: 50px; box-shadow: none; background: transparent;" onchange="$('#payrollTable').DataTable().page.len(this.value).draw();">
                    <option value="10">10</option>
                    <option value="25" selected>25</option>
                    <option value="50">50</option>
                    <option value="100">100</option>
                    <option value="-1"><?= htmlspecialchars(t('All')) ?></option>
                </select>
            </div>

            <!-- Search Group -->
            <div class="input-group input-group-sm shadow-sm flex-grow-1 flex-md-grow-0" style="min-width: 200px; max-width: 300px; border-radius: 8px; overflow: hidden; border: 1px solid #dee2e6;">
                <span class="input-group-text bg-white border-0"><i class="bi bi-search text-muted"></i></span>
                <input type="text" id="payroll_search" class="form-control border-0 p-2" placeholder="<?= htmlspecialchars(t('Search payroll...')) ?>">
            </div>

            <!-- Bulk Action Group -->
            <?php if ($can_process_payroll): ?>
            <button class="btn btn-success btn-sm shadow-sm px-3 rounded-pill ms-auto ms-md-0" onclick="bulkAction('approved')">
                <i class="bi bi-check-all"></i> <span class="d-none d-sm-inline"><?= htmlspecialchars(t('Bulk Approve')) ?></span><span class="d-inline d-sm-none"><?= htmlspecialchars(t('Approve')) ?></span>
            </button>
            <?php endif; ?>
        </div>
    </div>

    <!-- Main Table Card -->
    <div class="card border-0 shadow-sm">
        <div class="card-header bg-white py-3 border-bottom d-print-none">
            <h5 class="mb-0 fw-bold"><?= htmlspecialchars(t('Payroll Registry')) ?></h5>
        </div>
        <div class="card-body">
            <div class="table-responsive">
                <table data-print-band="always" id="payrollTable" class="table table-hover align-middle mb-0" style="width:100%">
                    <thead>
                        <tr>
                            <th style="width: 40px;" class="ps-3"><input type="checkbox" id="selectAll" class="form-check-input"></th>
                            <th style="width: 50px;"><?= htmlspecialchars(t('S/NO')) ?></th>
                            <th><?= htmlspecialchars(t('Employee')) ?></th>
                            <th><?= htmlspecialchars(t('Department')) ?></th>
                            <th class="text-end"><?= htmlspecialchars(t('Basic')) ?></th>
                            <th class="text-end"><?= htmlspecialchars(t('Allowance')) ?></th>
                            <th class="text-end"><?= htmlspecialchars(t('Gross')) ?></th>
                            <th class="text-end"><?= htmlspecialchars(t('Deductions')) ?></th>
                            <th class="text-end"><?= htmlspecialchars(t('Net Salary')) ?></th>
                            <th class="text-center"><?= htmlspecialchars(t('Status')) ?></th>
                            <th class="text-end pe-4"><?= htmlspecialchars(t('Actions')) ?></th>
                        </tr>
                    </thead>
                        <tbody></tbody>
                        <tfoot>
                            <!-- Spacer for Print Footer protection -->
                            <tr class="d-none d-print-table-row" style="height: 80px; border: none !important;">
                                <td colspan="11" style="border: none !important;"></td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            </div>
        </div>

        <!-- Fixed Branded Print Footer -->
      
    </div>

<!-- Process Payroll Modal -->
<div class="modal fade" id="processPayrollModal" tabindex="-1" data-no-autoclose="true">
    <div class="modal-dialog modal-xl">
        <div class="modal-content border-0 shadow-lg rounded-4 overflow-hidden">
            <div class="modal-header border-0 p-4 text-white" style="background: var(--primary-gradient);">
                <h5 class="modal-title fw-bold"><i class="bi bi-gear-fill me-2"></i><?= htmlspecialchars(t('Process Industrial Payroll')) ?></h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <form id="form_process_payroll">
                <div class="modal-body p-4 bg-light">
                    <div id="process-payroll-message"></div>
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label small fw-bold text-uppercase text-muted"><?= htmlspecialchars(t('Payroll Period')) ?></label>
                            <input type="month" class="form-control form-control-lg rounded-3 border-0 shadow-sm" id="input_payroll_period" name="payroll_period" value="<?= $period ?>" required onchange="previewAndCalculatePayroll()">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-bold text-uppercase text-muted"><?= htmlspecialchars(t('Reference Date')) ?></label>
                            <input type="date" class="form-control form-control-lg rounded-3 border-0 shadow-sm" name="payroll_date" value="<?= date('Y-m-d') ?>" required>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-bold text-uppercase text-muted"><?= htmlspecialchars(t('Filter Department')) ?></label>
                            <select class="form-select form-control-lg rounded-3 border-0 shadow-sm" id="process_department" name="department_id" onchange="previewAndCalculatePayroll()">
                                <option value=""><?= htmlspecialchars(t('All Departments')) ?></option>
                                <?php foreach($departments as $d): ?>
                                <option value="<?= $d['department_id'] ?>"><?= $d['department_name'] ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-bold text-uppercase text-muted"><?= htmlspecialchars(t('Employment Status')) ?></label>
                            <select class="form-select form-control-lg rounded-3 border-0 shadow-sm" id="process_employment_status" name="employment_status" onchange="previewAndCalculatePayroll()">
                                <option value=""><?= htmlspecialchars(t('All Active')) ?></option>
                                <option value="active"><?= htmlspecialchars(t('Active')) ?></option>
                                <option value="probation"><?= htmlspecialchars(t('Probation')) ?></option>
                            </select>
                        </div>
                    </div>

                    <div class="row mt-4 g-3">
                        <div class="col-md-6">
                            <div class="form-check form-switch custom-switch">
                                <input class="form-check-input" type="checkbox" name="include_allowances" id="check_allowances" checked onchange="previewAndCalculatePayroll()">
                                <label class="form-check-label fw-bold text-muted small" for="check_allowances"><?= htmlspecialchars(t('INCLUDE ALLOWANCES')) ?></label>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="form-check form-switch custom-switch">
                                <input class="form-check-input" type="checkbox" name="include_deductions" id="check_deductions" checked onchange="previewAndCalculatePayroll()">
                                <label class="form-check-label fw-bold text-muted small" for="check_deductions"><?= htmlspecialchars(t('INCLUDE OTHER DEDUCTIONS')) ?></label>
                                <div class="text-muted" style="font-size:11px"><?= htmlspecialchars(t('Welfare, loans and other deductions. NSSF and PAYE are always applied.')) ?></div>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="form-check form-switch custom-switch">
                                <input class="form-check-input" type="checkbox" name="include_attendance" id="check_attendance" onchange="previewAndCalculatePayroll()">
                                <label class="form-check-label fw-bold text-muted small" for="check_attendance"><?= htmlspecialchars(t('CONSIDER ATTENDANCE')) ?></label>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="form-check form-switch custom-switch">
                                <input class="form-check-input" type="checkbox" name="auto_approve" id="check_approve">
                                <label class="form-check-label fw-bold text-muted small" for="check_approve"><?= htmlspecialchars(t('AUTO-APPROVE RESULTS')) ?></label>
                            </div>
                        </div>
                    </div>

                    <div id="payrollPreview" class="mt-4 p-3 rounded-4 bg-white shadow-sm border" style="display:none;">
                        <div class="d-flex justify-content-between align-items-center flex-wrap gap-2">
                            <span class="fw-bold" style="color:#0d6efd;font-size:16px"><?= htmlspecialchars(t('Calculation Preview')) ?> <span id="previewPeriod" class="text-muted fw-normal" style="font-size:13px"></span></span>
                            <span class="badge rounded-pill px-3" id="previewCount" style="background:#e7f0ff;color:#084298;border:1px solid #b6ccfe"><?= htmlspecialchars(t('0 employees')) ?></span>
                        </div>
                        <div class="text-muted mb-3" style="font-size:12px"><?= htmlspecialchars(t('The same calculation as Execute Final Processing. NSSF and PAYE are always included.')) ?></div>
                        <div id="previewSkipped" class="py-2 px-3 rounded-3 mb-3" style="display:none;font-size:12px;background:#fff5f5;border:1px solid #f5c2c7;color:#842029"></div>
                        <div id="previewSummary" style="display:none">
                            <div class="pp-label"><?= htmlspecialchars(t('What this payroll pays out, and to whom')) ?></div>
                            <div id="previewCards" class="pp-cards"></div>
                        </div>
                        <div class="table-responsive pp-wrap">
                            <table class="table table-sm align-middle mb-0 pp-table" data-bms-cards="off" data-bms-toggle="off">
                                <thead>
                                    <tr class="pp-g"><th></th><th colspan="3"><?= htmlspecialchars(t('Earnings')) ?></th><th colspan="3"><?= htmlspecialchars(t('Deducted from staff')) ?></th><th><?= htmlspecialchars(t('Net')) ?></th><th colspan="2"><?= htmlspecialchars(t('Company cost')) ?></th></tr>
                                    <tr class="pp-c">
                                        <th><?= htmlspecialchars(t('Employee')) ?></th><th><?= htmlspecialchars(t('Basic')) ?></th><th><?= htmlspecialchars(t('Allowances')) ?></th><th><?= htmlspecialchars(t('Gross')) ?></th>
                                        <th>NSSF <span class="pp-rate-emp"></span></th><th>PAYE</th><th id="ppOtherLabel"><?= htmlspecialchars(t('Other deductions')) ?></th>
                                        <th><?= htmlspecialchars(t('Net pay')) ?></th><th>NSSF <span class="pp-rate-emr"></span></th><th><?= htmlspecialchars(t('Total cost')) ?></th>
                                    </tr>
                                </thead>
                                <tbody id="previewBody"></tbody>
                                <tfoot id="previewFoot"></tfoot>
                            </table>
                        </div>
                        <div class="text-muted mt-2" id="previewNote" style="font-size:12px"></div>
                    </div>
                </div>
                <div class="modal-footer border-0 p-4 bg-light">
                    <button type="button" class="btn btn-outline-success rounded-pill px-4" onclick="previewAndCalculatePayroll()">
                        <i class="bi bi-eye me-2"></i><?= htmlspecialchars(t('Refresh Preview')) ?>
                    </button>
                    <button type="button" class="btn btn-secondary rounded-pill px-4" data-bs-dismiss="modal"><?= htmlspecialchars(t('Cancel')) ?></button>
                    <button type="submit" class="btn btn-success rounded-pill px-4 shadow">
                        <i class="bi bi-check2-circle me-2"></i><?= htmlspecialchars(t('Execute Final Processing')) ?>
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Edit Payroll Modal -->
<div class="modal fade" id="editPayrollModal" tabindex="-1">
    <div class="modal-dialog modal-lg">
        <div class="modal-content border-0 shadow-lg rounded-4 overflow-hidden">
            <div class="modal-header border-0 p-4 text-white" style="background: var(--primary-gradient);">
                <h5 class="modal-title fw-bold"><i class="bi bi-pencil-square me-2"></i><?= htmlspecialchars(t('Edit Payroll Instance')) ?></h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <form id="editPayrollForm">
                <input type="hidden" id="edit_payroll_id" name="payroll_id">
                <div class="modal-body p-4 bg-light">
                    <div id="edit-payroll-message"></div>
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label small fw-bold text-muted text-uppercase"><?= htmlspecialchars(t('Basic Salary')) ?></label>
                            <input type="number" step="0.01" class="form-control rounded-3 border-0 shadow-sm" name="basic_salary" id="edit_basic_salary" required>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-bold text-muted text-uppercase"><?= htmlspecialchars(t('Allowances')) ?></label>
                            <input type="number" step="0.01" class="form-control rounded-3 border-0 shadow-sm" name="allowances" id="edit_allowances">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-bold text-muted text-uppercase"><?= htmlspecialchars(t('Deductions')) ?></label>
                            <input type="number" step="0.01" class="form-control rounded-3 border-0 shadow-sm" name="deductions" id="edit_deductions">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-bold text-muted text-uppercase"><?= htmlspecialchars(t('Tax Amount')) ?></label>
                            <input type="number" step="0.01" class="form-control rounded-3 border-0 shadow-sm" name="tax_amount" id="edit_tax_amount">
                        </div>
                        <div class="col-md-12">
                            <label class="form-label small fw-bold text-muted text-uppercase"><?= htmlspecialchars(t('Payment Method')) ?></label>
                            <select class="form-select rounded-3 border-0 shadow-sm" name="payment_method" id="edit_payment_method">
                                <option value="bank"><?= htmlspecialchars(t('Bank Transfer')) ?></option>
                                <option value="cash"><?= htmlspecialchars(t('Cash')) ?></option>
                                <option value="check"><?= htmlspecialchars(t('Check')) ?></option>
                                <option value="mobile"><?= htmlspecialchars(t('Mobile Money')) ?></option>
                            </select>
                        </div>
                    </div>
                </div>
                <div class="modal-footer border-0 p-4 bg-light">
                    <button type="button" class="btn btn-light rounded-pill px-4" data-bs-dismiss="modal"><?= htmlspecialchars(t('Cancel')) ?></button>
                    <button type="submit" class="btn btn-success rounded-pill px-4 shadow"><?= htmlspecialchars(t('Update Record')) ?></button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Scripts Section -->
<script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
<script src="https://cdn.datatables.net/1.13.6/js/jquery.dataTables.min.js"></script>
<script src="https://cdn.datatables.net/1.13.6/js/dataTables.bootstrap5.min.js"></script>

<script>
// Cash/bank accounts available as a "Paid From" source for paying salaries.
window.PR_CASH_ACCOUNTS = <?= json_encode(array_map(fn($a) => [
    'id' => (int)$a['account_id'],
    'text' => $a['account_name'] . ($a['account_code'] ? ' (' . $a['account_code'] . ')' : '')
], cashBankAccounts($pdo))) ?>;

$(document).ready(function() {
    // Initialize DataTables with Invoice Style AJAX controller
    const table = $('#payrollTable').DataTable({
        processing: true,
        serverSide: true,
        responsive: true,
        ajax: {
            url: APP_URL + '/api/get_payrolls',
            data: function(d) {
                d.period = $('#period_picker').val();
                d.department = $('#dept_filter').val();
                d.search_query = $('#payroll_search').val();
                d.include_inactive = $('#include_inactive').is(':checked') ? 1 : 0;
            },
            dataSrc: function(json) {
                if (json.stats) {
                    $('#stat-total-employees, #print-stat-total-employees').text(json.stats.total_employees);
                    $('#stat-paid-count, #print-stat-paid-count').text(json.stats.paid_count);
                    $('#stat-pending-count, #print-stat-pending-count').text(json.stats.pending_count);
                    const formattedPayout = '<?= htmlspecialchars(bmsCurrencySymbol()) ?>' + parseFloat(json.stats.total_payout).toLocaleString();
                    $('#stat-total-payout, #print-stat-total-payout').text(formattedPayout);
                }
                return json.data;
            }
        },
        columns: [
            { 
                data: 'payroll_id',
                render: function(data) {
                    // Unprocessed/preview rows have no payroll_id — no selectable
                    // checkbox (a "null" value would break bulk actions on strict DBs).
                    if (data === null || data === undefined || data === '' || data === 'null') return '';
                    return `<input type="checkbox" class="record-checkbox form-check-input ms-2" value="${data}">`;
                },
                orderable: false
            },
            { 
                data: null, 
                title: <?= tj('S/NO') ?>, 
                orderable: false, 
                searchable: false,
                render: function (data, type, row, meta) {
                    return meta.row + meta.settings._iDisplayStart + 1;
                }
            },
            { 
                data: 'first_name',
                render: function(data, type, row) {
                    return `<div>
                        <div class="fw-bold text-dark">${data} ${row.last_name}</div>
                        <div class="text-muted small">#${row.employee_number || '---'}</div>
                    </div>`;
                }
            },
            { data: 'department_name' },
            {
                data: 'basic_salary',
                className: 'text-end',
                render: $.fn.dataTable.render.number(',', '.', 0, '<?= htmlspecialchars(bmsCurrencySymbol()) ?>')
            },
            {
                data: 'allowances',
                className: 'text-end',
                orderable: false,
                render: function(data) {
                    return `<span class="text-success">+${parseFloat(data || 0).toLocaleString()}</span>`;
                }
            },
            {
                data: 'gross_salary',
                className: 'text-end',
                render: $.fn.dataTable.render.number(',', '.', 0, '<?= htmlspecialchars(bmsCurrencySymbol()) ?>')
            },
            { 
                data: 'deductions',
                className: 'text-end',
                render: function(data) {
                    return `<span class="text-danger">-${parseFloat(data).toLocaleString()}</span>`;
                }
            },
            { 
                data: 'net_salary',
                className: 'text-end',
                render: function(data) {
                    return `<strong class="text-dark"><?= htmlspecialchars(bmsCurrencySymbol()) ?>${parseFloat(data).toLocaleString()}</strong>`;
                }
            },
            {
                data: 'payment_status',
                className: 'text-center',
                render: function(data, type, row) {
                    const badges = {
                        'paid':        'status-paid',
                        'partial':     'status-processing',
                        'approved':    'status-approved',
                        'pending':     'status-warning',
                        'processing':  'status-processing',
                        'unprocessed': 'status-unprocessed',
                        'voided':      'status-voided'
                    };
                    if (data === 'partial') {
                        const remaining = parseFloat(row.net_salary || 0) - parseFloat(row.amount_paid || 0);
                        return `<span class="badge-status status-processing"><?= htmlspecialchars(t('partial')) ?></span>
                                <div class="small text-muted" style="font-size:0.7rem">${remaining.toLocaleString()} rem.</div>`;
                    }
                    if (data === 'voided') {
                        return `<span class="badge-status status-voided" title="${row.void_reason || ''}"><s><?= htmlspecialchars(t('voided')) ?></s></span>`;
                    }
                    return `<span class="badge-status ${badges[data] || 'status-unprocessed'}">${data || 'unprocessed'}</span>`;
                }
            },
            {
                data: 'payroll_id',
                className: 'text-end pe-4',
                render: function(data, type, row) {
                    const status = row.payment_status || 'unprocessed';
                    let actions = `
                        <div class="dropdown">
                            <button class="btn btn-sm btn-outline-primary dropdown-toggle shadow-sm" type="button" data-bs-toggle="dropdown">
                                <i class="bi bi-gear"></i>
                            </button>
                            <ul class="dropdown-menu dropdown-menu-end shadow border-0" style="border-radius:12px; min-width: 160px;">
                    `;

                    if (status === 'unprocessed') {
                        // Inactive employees can be looked up (Include Inactive) but never
                        // selected for a new payroll run.
                        if (row.employee_status && row.employee_status !== 'active') {
                            actions += `<li><span class="dropdown-item py-2 text-muted disabled"><i class="bi bi-slash-circle me-2"></i><?= htmlspecialchars(t('Inactive — cannot process')) ?></span></li>`;
                        } else {
                            actions += `<li><a class="dropdown-item py-2" href="#" onclick="processSingle(${row.employee_id}, '${$('#period_picker').val()}')"><i class="bi bi-lightning-charge me-2 text-primary"></i><?= htmlspecialchars(t('Process')) ?></a></li>`;
                        }
                    } else if (status === 'voided') {
                        actions += `<li><a class="dropdown-item py-2" href="payroll_details?id=${data}"><i class="bi bi-eye me-2 text-secondary"></i><?= htmlspecialchars(t('View (Voided)')) ?></a></li>`;
                    } else {
                        actions += `<li><a class="dropdown-item py-2" href="payroll_details?id=${data}"><i class="bi bi-eye me-2 text-primary"></i><?= htmlspecialchars(t('View Details')) ?></a></li>`;
                        if (['approved', 'processing', 'partial'].includes(status)) {
                            actions += `<li><a class="dropdown-item py-2" href="#" onclick="payRecord(${data}, ${parseFloat(row.net_salary||0)}, ${parseFloat(row.amount_paid||0)})"><i class="bi bi-cash me-2 text-success"></i><?= htmlspecialchars(t('Pay')) ?></a></li>`;
                        }
                        actions += `<li><a class="dropdown-item py-2" href="#" onclick="editPayroll(${data})"><i class="bi bi-pencil me-2 text-info"></i><?= htmlspecialchars(t('Edit Record')) ?></a></li>`;
                        actions += `<li><a class="dropdown-item py-2" href="payslip?id=${data}" target="_blank"><i class="bi bi-printer me-2 text-secondary"></i><?= htmlspecialchars(t('Print Payslip')) ?></a></li>`;
                        actions += `<li><hr class="dropdown-divider"></li>`;
                        actions += `<li><a class="dropdown-item py-2 text-danger" href="#" onclick="voidPayroll(${data})"><i class="bi bi-x-octagon me-2"></i><?= htmlspecialchars(t('Void')) ?></a></li>`;
                    }

                    actions += `</ul></div>`;
                    return actions;
                },
                orderable: false
            }
        ],
        order: [[2, 'asc']],
        dom: 'rtip',
        pageLength: 25,   // start with what the page's "Show" select says
        lengthChange: false // Controlled by custom selector
    });

    $('#period_picker, #dept_filter, #include_inactive').on('change', () => {
        const period = $('#period_picker').val();
        const dept = $('#dept_filter option:selected').text();
        table.ajax.reload();
    });
    $('#payroll_search').on('keyup', function() { table.ajax.reload(); });
    $('#selectAll').on('change', function() { $('.record-checkbox').prop('checked', this.checked); });
    
    // Initialize others if needed

    // Log modal interaction
    $('#processPayrollModal').on('shown.bs.modal', function () {
    });

<?php if ($can_process_payroll): ?>
    // ?action=process (HR Dashboard "Run Payroll") opens the Process Payroll form.
    if (new URLSearchParams(window.location.search).get('action') === 'process' && document.getElementById('processPayrollModal')) {
        bootstrap.Modal.getOrCreateInstance(document.getElementById('processPayrollModal')).show();
    }
<?php endif; ?>
});

function exportToExcel() {

    
    // Collect checked IDs or clean search params
    const period = $('#period_picker').val();
    const dept = $('#dept_filter').val();
    const search = $('#payroll_search').val();
    
    // Construct export URL
    let url = APP_URL + `/api/export_payroll?period=${period}&department=${dept}&search=${search}`;
    window.location.href = url;
}

function reloadTable() { $('#payrollTable').DataTable().ajax.reload(null, false); }

function printPayroll() {

    window.print();
}

// Comprehensive Preview Logic
// Run Payroll preview — every figure from api/preview_payroll (the same engine that saves).
const PP_CUR = <?= json_encode(trim(bmsCurrencySymbol())) ?>;
function ppEsc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'})[c]); }
function ppN(v) { return Number(v || 0).toLocaleString('en-US', { minimumFractionDigits: 0, maximumFractionDigits: 2 }); }
function ppM(v) { return PP_CUR + ' ' + ppN(v); }
function ppCard(label, value, sub, style) {
    return `<div class="pp-card ${style || ''}"><span class="l">${label}</span><span class="v">${value}</span><span class="s">${sub}</span></div>`;
}
function ppDetail(e) {
    const earn = [`<?= htmlspecialchars(t('Basic salary')) ?> ${ppN(e.basic_salary)}`];
    if (e.absence && e.absence.present_days !== undefined) earn.push(`<span class="text-muted">${<?= tj('paid for {0} of 22 days (full basic {1})') ?>.replace('{0}', () => (e.absence.present_days)).replace('{1}', () => (ppN(e.absence.full_basic)))}</span>`);
    (e.allowance_lines || []).forEach(l => earn.push(`${ppEsc(l.name)} ${ppN(l.amount)}`));
    if (!(e.allowance_lines || []).length) earn.push('Allowances: none');
    earn.push(`<b><?= htmlspecialchars(t('Gross')) ?> ${ppN(e.gross_salary)}</b>`);
    const tax = [`NSSF staff ${ppN(e.nssf_rate)}% of ${ppN(e.gross_salary)} = ${ppN(e.nssf_employee)}`,
                 `<?= htmlspecialchars(t('Taxable')) ?> = ${ppN(e.gross_salary)} − ${ppN(e.nssf_employee)} = ${ppN(e.taxable)}`];
    const bands = (e.paye_breakdown || []).filter(b => Number(b.tax) > 0);
    if (bands.length) bands.forEach(b => tax.push(`PAYE ${ppN(b.rate)}% on ${ppN(b.taxed)} = ${ppN(b.tax)}`));
    else tax.push('No PAYE: taxable pay is below the first taxed band');
    tax.push(`<b>PAYE ${ppN(e.paye)}</b>`);
    const oth = (e.other_lines || []).map(l => `${ppEsc(l.name)} ${ppN(l.amount)}`);
    if (!oth.length) oth.push('None');
    return `<div class="pp-detail-grid">
        <div><div class="h"><?= htmlspecialchars(t('Earnings')) ?></div>${earn.join('<br>')}</div>
        <div><div class="h"><?= htmlspecialchars(t('NSSF & PAYE')) ?></div>${tax.join('<br>')}</div>
        <div><div class="h"><?= htmlspecialchars(t('Other deductions')) ?></div>${oth.join('<br>')}</div>
        <div><div class="h"><?= htmlspecialchars(t('Net & company cost')) ?></div><?= htmlspecialchars(t('Net pay')) ?> <b>${ppN(e.net_salary)}</b><br>NSSF employer ${ppN(e.nssf_employer)}<br><b>Total cost ${ppN(e.employer_cost)}</b></div>
    </div>`;
}
function previewAndCalculatePayroll() {
    const form = $('#form_process_payroll')[0];
    const formData = new FormData(form);
    const body = $('#previewBody');
    $('#payrollPreview').show();
    $('#previewSummary').hide(); $('#previewFoot').empty(); $('#previewSkipped').hide(); $('#previewNote').empty();
    body.html('<tr><td colspan="10" class="text-center py-4"><div class="spinner-border spinner-border-sm text-primary me-2"></div><?= htmlspecialchars(t('Calculating…')) ?></td></tr>');

    $.ajax({
        url: APP_URL + '/api/preview_payroll',
        type: 'POST',
        data: formData,
        processData: false,
        contentType: false,
        dataType: 'json',
        success: function(res) {
            if (res.skipped && res.skipped.length) {
                $('#previewSkipped').html(<?= tj('<b>{0} already have payroll for this period and will be skipped:</b> {1}') ?>.replace('{0}', res.skipped.length).replace('{1}', res.skipped.map(ppEsc).join(', '))).show();
            }
            if (!res.success || !res.data || !res.data.length) {
                $('#previewCount').text(<?= tj('0 employees') ?>);
                body.html(`<tr><td colspan="10" class="text-center py-3 text-muted">${ppEsc(res.message || <?= tj('No matches found.') ?>)}</td></tr>`);
                return;
            }
            const t = res.totals;
            const first = res.data[0];
            $('.pp-rate-emp').text(ppN(first.nssf_rate) + '%');
            $('.pp-rate-emr').text(ppN(t.nssf_employer_rate) + '%');
            $('#ppOtherLabel').text(res.other_label || <?= tj('Other deductions') ?>);
            $('#previewPeriod').text('· ' + new Date(res.period + '-01T00:00:00').toLocaleDateString('en-GB', { month: 'long', year: 'numeric' }));
            $('#previewCount').text(t.count + ' employee' + (t.count === 1 ? '' : 's'));

            const sdlSub = t.sdl_applies
                ? (t.already_in_period ? `this run adds ${ppN(t.sdl_run)} · ${ppN(t.sdl_period)} for the month` : `${ppN(t.sdl_rate)}% of total gross`)
                : `not charged: ${t.sdl_staff} staff, applies from ${t.sdl_min}`;
            let cards = ppCard('Gross pay', ppM(t.gross), 'basic + allowances')
                + ppCard('Net pay → staff', ppM(t.net), 'into staff accounts', 'blue')
                + ppCard('PAYE → TRA', ppM(t.paye), 'deducted from staff')
                + ppCard('NSSF → NSSF', ppM(t.nssf_total), `${ppN(t.nssf_employee)} staff + ${ppN(t.nssf_employer)} company`)
                + ppCard(`SDL ${ppN(t.sdl_rate)}% → TRA`, ppM(t.sdl_run), sdlSub);
            if (t.other > 0) cards += ppCard(ppEsc(res.other_label || <?= tj('Other deductions') ?>), ppM(t.other), 'deducted from staff, held by the company');
            cards += ppCard('Total cost to company', ppM(t.company_cost), 'gross + company NSSF + SDL', 'outline');
            $('#previewCards').html(cards);
            $('#previewSummary').show();

            let html = '';
            res.data.forEach((e, i) => {
                html += `<tr class="pp-row" data-i="${i}">
                    <td><button type="button" class="pp-toggle" aria-expanded="false" aria-controls="ppd${i}"><span class="pp-caret">▸</span> ${ppEsc(e.employee_name)}</button></td>
                    <td>${ppN(e.basic_salary)}</td><td>${ppN(e.allowances)}</td><td>${ppN(e.gross_salary)}</td>
                    <td class="pp-ded">${ppN(e.nssf_employee)}</td><td class="pp-ded">${ppN(e.paye)}</td><td class="pp-ded">${ppN(e.other_deductions)}</td>
                    <td class="pp-net">${ppN(e.net_salary)}</td><td>${ppN(e.nssf_employer)}</td><td>${ppN(e.employer_cost)}</td>
                </tr>
                <tr class="pp-detail" id="ppd${i}" style="display:none"><td colspan="10">${ppDetail(e)}</td></tr>`;
            });
            body.html(html);
            $('#previewFoot').html(`<tr class="pp-total">
                <td><?= htmlspecialchars(t('TOTAL')) ?> (${t.count})</td><td>${ppN(t.basic)}</td><td>${ppN(t.allowances)}</td><td>${ppN(t.gross)}</td>
                <td class="pp-ded">${ppN(t.nssf_employee)}</td><td class="pp-ded">${ppN(t.paye)}</td><td class="pp-ded">${ppN(t.other)}</td>
                <td class="pp-net">${ppN(t.net)}</td><td>${ppN(t.nssf_employer)}</td><td>${ppN(t.employer_cost)}</td></tr>`);
            $('#previewNote').text(`${<?= tj('All amounts in {0}. Click an employee to see how their pay was worked out. SDL is charged on the company\'s total gross for the month ({1}% when {2} or more staff are paid), so it is in the totals, not per person.') ?>.replace('{0}', () => (PP_CUR)).replace('{1}', () => (ppN(t.sdl_rate))).replace('{2}', () => (t.sdl_min))}`);
        },
        error: function() {
            body.html('<tr><td colspan="10" class="text-center py-3 text-danger"><?= htmlspecialchars(t('The preview could not be calculated. Please try again.')) ?></td></tr>');
        }
    });
}
$(document).on('click', '#previewBody .pp-toggle', function () {
    const row = $(this).closest('tr'), det = row.next('.pp-detail'), open = det.is(':visible');
    det.toggle(!open);
    $(this).attr('aria-expanded', String(!open)).find('.pp-caret').text(open ? '▸' : '▾');
    row.toggleClass('pp-open', !open);
});

// Processing Execution
$('#form_process_payroll').on('submit', function(e) {
    e.preventDefault();
    const btn = $(this).find('button[type="submit"]');
    btn.prop('disabled', true).html('<span class="spinner-border spinner-border-sm me-2"></span>'+<?= tj('Wait...') ?>+'');
    
    $.ajax({
        url: APP_URL + '/api/process_payroll',
        type: 'POST',
        data: new FormData(this),
        processData: false,
        contentType: false,
        success: function(res) {
            if (res.success) {
                Swal.fire({
                    title: <?= tj('Success') ?>,
                    html: `<b>${res.message}</b><br><small class='text-muted'><?= htmlspecialchars(t('Reloading to update statistics...')) ?></small>`,
                    icon: 'success',
                    showConfirmButton: true
                }).then(() => {
                    window.location.reload();
                });
            } else {
                Swal.fire(<?= tj('Error') ?>, res.message, 'error');
            }
            btn.prop('disabled', false).html('<i class="bi bi-check2-circle me-2"></i>'+<?= tj('Execute Final Processing') ?>+'');
        }
    });
});

// Bulk Status Management
function bulkAction(status) {
    const ids = [];
    $('.record-checkbox:checked').each(function() {
        const v = $(this).val();
        // Guard against non-numeric values (e.g. a stray "null") reaching the server.
        if (v && v !== 'null' && v !== 'undefined' && !isNaN(parseInt(v, 10))) ids.push(v);
    });
    
    if (ids.length === 0) return Swal.fire(<?= tj('No Selection') ?>, <?= tj('Please select records first.') ?>, 'info');

    // Paying requires choosing the source account + optional partial amount.
    if (status === 'paid') {
        const acctOpts = (window.PR_CASH_ACCOUNTS || [])
            .map(a => `<option value="${a.id}">${a.text}</option>`).join('');
        Swal.fire({
            title: <?= tj('Pay {0} record(s)') ?>.replace('{0}', ids.length),
            html: `
                <div class="text-start">
                    <label class="form-label fw-semibold"><?= htmlspecialchars(t('Paid From Account')) ?> <span class="text-danger">*</span></label>
                    <select id="swal-account" class="form-select mb-3">
                        <option value=""><?= htmlspecialchars(t('— choose account —')) ?></option>
                        ${acctOpts}
                    </select>
                    <label class="form-label fw-semibold"><?= htmlspecialchars(t('Amount per Employee')) ?></label>
                    <input id="swal-amount" type="number" class="form-control" placeholder="<?= htmlspecialchars(t('Leave blank = full remaining balance')) ?>" min="1" step="0.01">
                    <small class="text-muted"><?= htmlspecialchars(t('Leave blank to pay each employee\'s full remaining balance.')) ?></small>
                </div>`,
            showCancelButton: true,
            confirmButtonText: <?= tj('Pay') ?>,
            confirmButtonColor: '#0d6efd',
            preConfirm: () => {
                const acct = document.getElementById('swal-account').value;
                if (!acct) { Swal.showValidationMessage(<?= tj('Please choose the Paid From account.') ?>); return false; }
                return { acct, amount: document.getElementById('swal-amount').value };
            }
        }).then(r => {
            if (r.isConfirmed) postBulkPayroll(ids, status, r.value.acct, r.value.amount);
        });
        return;
    }

    Swal.fire({
        title: <?= tj('Bulk Action') ?>,
        text: <?= tj('Apply status update for {0} records?') ?>.replace('{0}', ids.length),
        icon: 'question',
        showCancelButton: true,
        confirmButtonColor: '#0d6efd'
    }).then(result => {
        if (result.isConfirmed) postBulkPayroll(ids, status, null);
    });
}

function postBulkPayroll(ids, status, paidFrom, paidAmount) {
    $.post(APP_URL + '/api/bulk_update_payroll_status', { payroll_ids: ids, status: status, paid_from_account_id: paidFrom, paid_amount: paidAmount || '' }, res => {
        if (res.success) {
            Swal.fire(<?= tj('Updated') ?>, res.message, 'success');
            reloadTable();
        } else {
            Swal.fire(<?= tj('Failed') ?>, res.message, 'error');
        }
    });
}

// Single-record Pay (from per-row dropdown)
function payRecord(payrollId, netSalary, amountPaid) {
    const remaining = parseFloat(netSalary || 0) - parseFloat(amountPaid || 0);
    const acctOpts = (window.PR_CASH_ACCOUNTS || [])
        .map(a => `<option value="${a.id}">${a.text}</option>`).join('');
    Swal.fire({
        title: <?= tj('Pay Employee') ?>,
        html: `
            <div class="text-start">
                <div class="mb-3 p-2 bg-light rounded small">
                    <?= htmlspecialchars(t('Paid so far:')) ?> <strong><?= htmlspecialchars(bmsCurrencySymbol()) ?>${parseFloat(amountPaid||0).toLocaleString()}</strong> &nbsp;<?= htmlspecialchars(t('| Remaining:')) ?> <strong class="text-success"><?= htmlspecialchars(bmsCurrencySymbol()) ?>${remaining.toLocaleString()}</strong>
                </div>
                <label class="form-label fw-semibold"><?= htmlspecialchars(t('Paid From Account')) ?> <span class="text-danger">*</span></label>
                <select id="pr-swal-account" class="form-select mb-3">
                    <option value=""><?= htmlspecialchars(t('— choose account —')) ?></option>
                    ${acctOpts}
                </select>
                <label class="form-label fw-semibold"><?= htmlspecialchars(t('Amount to Pay')) ?></label>
                <input id="pr-swal-amount" type="number" class="form-control"
                       placeholder="<?= htmlspecialchars(t('Leave blank = full remaining balance')) ?>" min="1" step="0.01" max="${remaining}">
                <small class="text-muted"><?= htmlspecialchars(t('Leave blank to pay the full remaining balance (')) ?><?= htmlspecialchars(bmsCurrencySymbol()) ?>${remaining.toLocaleString()}).</small>
            </div>`,
        showCancelButton: true,
        confirmButtonText: <?= tj('Pay') ?>,
        confirmButtonColor: '#198754',
        preConfirm: () => {
            const acct = document.getElementById('pr-swal-account').value;
            if (!acct) { Swal.showValidationMessage(<?= tj('Please choose the Paid From account.') ?>); return false; }
            return { acct, amount: document.getElementById('pr-swal-amount').value };
        }
    }).then(r => {
        if (!r.isConfirmed) return;
        $.post(APP_URL + '/api/bulk_update_payroll_status', {
            payroll_ids: [payrollId],
            status: 'paid',
            paid_from_account_id: r.value.acct,
            paid_amount: r.value.amount || ''
        }, res => {
            if (res.success) {
                Swal.fire({ icon: 'success', title: <?= tj('Paid') ?>, text: res.message, showConfirmButton: true })
                    .then(() => reloadTable());
            } else {
                Swal.fire(<?= tj('Failed') ?>, res.message, 'error');
            }
        });
    });
}

// Single Processing Handler
function processSingle(id, period) {
    Swal.fire({
        title: <?= tj('Process Payroll') ?>,
        text: <?= tj('Instantiate record for') ?> + ' ' + period + '?',
        icon: 'info',
        showCancelButton: true,
        confirmButtonColor: '#198754'
    }).then(res => {
        if (res.isConfirmed) {
            $.post(APP_URL + '/api/process_payroll', { 
                employee_ids: JSON.stringify([id]), 
                payroll_period: period,
                include_allowances: 1,
                include_deductions: 1
            }, r => {
                if (r.success) {
                    Swal.fire({
                        title: <?= tj('Success') ?>,
                        text: r.message,
                        icon: 'success',
                        showConfirmButton: true
                    }).then(() => {
                        window.location.reload();
                    });
                } else {
                    Swal.fire(<?= tj('Error') ?>, r.message, 'error');
                }
            });
        }
    });
}

// Edit Record Logic
function editPayroll(id) {
    $.get(APP_URL + '/api/get_payroll_details', { id: id }, res => {
        if (res.success) {
            const p = res.data.payroll;
            $('#edit_payroll_id').val(p.payroll_id);
            $('#edit_basic_salary').val(p.basic_salary);
            $('#edit_allowances').val(p.allowances);
            $('#edit_deductions').val(p.deductions);
            $('#edit_tax_amount').val(p.tax_amount);
            $('#edit_payment_method').val(p.payment_method);
            $('#editPayrollModal').modal('show');
            

        }
    });
}

$('#editPayrollForm').on('submit', function(e) {
    e.preventDefault();
    $.post(APP_URL + '/api/update_payroll', $(this).serialize(), res => {
        if (res.success) {
            Swal.fire(<?= tj('Updated') ?>, <?= tj('Record saved successfully') ?>, 'success');
            $('#editPayrollModal').modal('hide');
            reloadTable();
        }
    });
});

// Void Logic — record is preserved for audit; GL is reversed
function voidPayroll(id) {
    Swal.fire({
        title: <?= tj('Void Payroll?') ?>,
        html: '<p class="text-muted mb-2"><?= htmlspecialchars(t('The GL entries will be reversed and the record preserved for audit. This cannot be undone.')) ?></p>' +
              '<input id="swal-void-reason" class="swal2-input" placeholder="<?= htmlspecialchars(t('Reason for voiding (required)')) ?>">',
        icon: 'warning',
        showCancelButton: true,
        confirmButtonColor: '#d33',
        confirmButtonText: <?= tj('Yes, Void It') ?>,
        preConfirm: () => {
            const reason = document.getElementById('swal-void-reason').value.trim();
            if (!reason) {
                Swal.showValidationMessage(<?= tj('Please enter a reason for voiding.') ?>);
                return false;
            }
            return reason;
        }
    }).then(res => {
        if (res.isConfirmed) {
            $.post(APP_URL + '/api/delete_payroll', { payroll_id: id, void_reason: res.value }, r => {
                if (r.success) {
                    Swal.fire(<?= tj('Voided') ?>, r.message, 'success').then(() => reloadTable());
                } else {
                    Swal.fire(<?= tj('Error') ?>, r.message || <?= tj('Could not void record.') ?>, 'error');
                }
            }, 'json');
        }
    });
}
</script>


<style>
/* Run Payroll preview (blue BMS look; ids raise specificity over the global centred th) */
#payrollPreview .pp-label { font-size:11px; font-weight:700; letter-spacing:.5px; color:#5c636a; text-transform:uppercase; margin-bottom:8px; }
#payrollPreview .pp-cards { display:flex; flex-wrap:wrap; gap:10px; margin-bottom:14px; }
#payrollPreview .pp-card { flex:1 1 150px; min-width:0; background:#e7f0ff; border:1px solid #b6ccfe; border-radius:12px; padding:10px 12px; display:flex; flex-direction:column; gap:3px; }
#payrollPreview .pp-card .l { font-size:12px; font-weight:600; color:#084298; }
#payrollPreview .pp-card .v { font-size:17px; font-weight:700; color:#212529; overflow-wrap:anywhere; }
#payrollPreview .pp-card .s { font-size:11px; color:#5c636a; }
#payrollPreview .pp-card.blue { background:#0d6efd; border-color:#0d6efd; }
#payrollPreview .pp-card.blue .l, #payrollPreview .pp-card.blue .s { color:#e7f0ff; }
#payrollPreview .pp-card.blue .v { color:#fff; }
#payrollPreview .pp-card.outline { background:#fff; border:2px solid #0d6efd; }
#payrollPreview .pp-wrap { max-height:440px; border:1px solid #e3e8f0; border-radius:10px; }
#payrollPreview .pp-table { font-size:13px; }
#payrollPreview .pp-table th, #payrollPreview .pp-table td { text-align:right !important; white-space:nowrap; padding:7px 8px; vertical-align:middle; }
#payrollPreview .pp-table th:first-child, #payrollPreview .pp-table td:first-child { text-align:left !important; }
#payrollPreview .pp-table thead th { position:sticky; z-index:1; }
#payrollPreview .pp-table tr.pp-g th { top:0; background:#0d6efd; color:#fff; text-align:center !important; font-size:11px; letter-spacing:.5px; text-transform:uppercase; border-left:2px solid #fff; }
#payrollPreview .pp-table tr.pp-c th { top:30px; background:#e7f0ff; color:#084298; font-size:12px; font-weight:600; }
#payrollPreview .pp-ded { color:#b02a37; }
#payrollPreview .pp-net { color:#0d6efd; font-weight:700; }
#payrollPreview .pp-toggle { background:none; border:0; padding:0; font-weight:600; color:#212529; text-align:left; min-height:28px; cursor:pointer; }
#payrollPreview .pp-toggle:hover { color:#0d6efd; }
#payrollPreview tr.pp-open td { background:#f4f8ff; }
#payrollPreview tr.pp-detail td { background:#fbfcff; white-space:normal; text-align:left !important; padding:12px 16px; }
#payrollPreview .pp-detail-grid { display:flex; flex-wrap:wrap; gap:24px; font-size:12px; line-height:1.7; }
#payrollPreview .pp-detail-grid .h { font-weight:700; color:#084298; margin-bottom:2px; }
#payrollPreview tfoot tr.pp-total td { background:#f4f8ff; font-weight:700; border-top:2px solid #0d6efd; position:sticky; bottom:0; }
.badge-status        { display:inline-block; padding:.35em .65em; border-radius:6px; font-size:.72rem; font-weight:600; line-height:1; white-space:nowrap; }
.status-paid         { background-color:#d1e7dd; color:#0f5132; }
.status-approved     { background-color:#cff4fc; color:#055160; }
.status-processing   { background-color:#cfe2ff; color:#084298; }
.status-warning      { background-color:#fff3cd; color:#664d03; }
.status-unprocessed  { background-color:#f8f9fa; color:#6c757d; border:1px solid #dee2e6; }
.status-voided       { background-color:#e2e3e5; color:#6c757d; text-decoration:line-through; }

.custom-stat-card {
    background-color: #d1e7dd !important;
    border-color: #badbcc !important;
    transition: transform 0.2s;
    border-radius: 12px;
    overflow: hidden;
}
.custom-stat-card:hover { transform: translateY(-3px); }
.custom-stat-card h4, 
.custom-stat-card p, 
.custom-stat-card i {
    color: #0f5132 !important;
    font-weight: 600;
}
.card {
    border: 1px solid rgba(0, 0, 0, 0.125);
}

.table thead th {
    background-color: #f8f9fa !important;
    color: #212529 !important;
    border: 1px solid #dee2e6 !important;
    font-weight: 600;
}

/* Print styles */
@media print {
    /* Page Margin & Footer Protection */
    @page {
        margin-bottom: 100px !important;
        margin-top: 25px !important;
    }

    #printHeader {
        display: block !important;
        margin-bottom: 10px;
        padding-bottom: 5px;
        margin-top: 0 !important;
    }

    .container-fluid {
        margin-top: 0 !important;
        padding-top: 0 !important;
    }
    
    .d-print-none, 
    .navbar, 
    .card-header, 
    .btn, 
    .dropdown, 
    .dataTables_length, 
    .dataTables_filter, 
    .dataTables_info, 
    .dataTables_paginate, 
    .dt-buttons,
    .breadcrumb {
        display: none !important;
    }
    
    .card {
        border: none !important;
        box-shadow: none !important;
    }
    
    .card-body {
        padding: 0 !important;
    }
    
    .table {
        font-size: 11px;
        width: 100% !important;
        border-collapse: collapse !important;
    }
    
    .table thead th {
        background-color: #f8f9fa !important;
        border: 1px solid #000 !important;
        padding: 8px 4px !important;
        font-weight: bold;
    }
    
    .table td {
        border: 1px solid #ddd !important;
        padding: 6px 4px !important;
    }
    
    tr {
        page-break-inside: avoid;
    }

    tfoot {
        display: table-footer-group !important;
    }

    .fixed-print-footer { 
        position: fixed; 
        bottom: 0; 
        left: 0; 
        right: 0; 
        width: 100%;
        text-align: center;
        background: white !important;
        padding-bottom: 15px;
        z-index: 9999;
    }

    .table th:last-child,
    .table td:last-child,
    .table th:first-child,
    .table td:first-child {
        display: none !important; /* Hide Actions and Checkbox columns */
    }
}
</style>
<?php 
// Updated styles above replacing custom CSS block
?>
<?php require_once dirname(__DIR__, 3) . '/footer.php'; ?>
