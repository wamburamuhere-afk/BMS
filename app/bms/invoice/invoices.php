<?php
// File: invoices.php
// scope-audit: skip — page shell only; invoice data fetched via get_invoices.php (scopeFilterSqlNullable applied there); customer filter-dropdown scoped below
require_once __DIR__ . '/../../../roots.php';
require_once __DIR__ . '/../../../core/workflow.php';
// Enforce permission (must be before includeHeader to allow redirects)
autoEnforcePermission('invoices');

includeHeader();

logActivity($pdo, $_SESSION['user_id'], 'View invoices', 'User viewed the invoices management list');

// Three-approval workflow capabilities (mirrored to JS below)
$inv_can_review  = canReview('invoices');
$inv_can_approve = canApprove('invoices');
$inv_can_edit    = canEdit('invoices');
$inv_can_delete  = canDelete('invoices');
$inv_is_admin    = isAdmin();

// Get filter parameters for initial dropdowns
global $pdo;
// $customers fetched inline in the filter dropdown below (scoped per project assignment)

$status_filter = $_GET['status'] ?? '';
$customer_filter = $_GET['customer'] ?? '';
$date_from = $_GET['date_from'] ?? '';
$date_to = $_GET['date_to'] ?? '';
// Get filters from URL
$filtered_customer_id = isset($_GET['customer']) ? intval($_GET['customer']) : 0;
$payment_filter = isset($_GET['payment_status']) ? $_GET['payment_status'] : (isset($_GET['status']) ? $_GET['status'] : '');

// Attention mode — dashboard "Invoices & Payments" deep-link (?attention=1):
// show ONLY overdue invoices. We set the payment_status filter to 'overdue' via the
// hidden field (below) WITHOUT touching the status dropdown, so partial/reviewed
// past-due invoices are included too (mirrors get_system_alerts()).
$attention = (isset($_GET['attention']) && $_GET['attention'] === '1');

// Fetch specific customer details if filtered
$filtered_customer = null;
$filtered_customer_name = '';
if ($filtered_customer_id > 0) {
    $c_stmt = $pdo->prepare("SELECT * FROM customers WHERE customer_id = ?");
    $c_stmt->execute([$filtered_customer_id]);
    $filtered_customer = $c_stmt->fetch(PDO::FETCH_ASSOC);
    $filtered_customer_name = $filtered_customer['customer_name'] ?? '';
}


// Check projects setting — $enable_projects reflects BOTH the superadmin's
// platform grant AND the tenant's own "Enable Projects Module" setting; see
// projectsModuleActive() (core/project_scope.php).
$enable_projects = projectsModuleActive() ? 1 : 0;
?>
<style>
:root {
    --glass-bg: rgba(255, 255, 255, 0.9);
    --glass-border: rgba(255, 255, 255, 0.3);
    --primary-gradient: linear-gradient(45deg, #198754, #157347);
    --blue-gradient: linear-gradient(45deg, #0d6efd, #0b5ed7);
    --yellow-gradient: linear-gradient(45deg, #ffc107, #e0a800);
    --red-gradient: linear-gradient(45deg, #dc3545, #bb2d3b);
    --info-gradient: linear-gradient(45deg, #0dcaf0, #0aa2c0);
    --card-shadow: 0 8px 32px 0 rgba(31, 38, 135, 0.1);
}

.invoice-dashboard {
    background: #ffffff;
    min-height: 100vh;
}

.custom-stat-card {
    background-color: #d1e7dd !important;
    border-color: #badbcc !important;
    transition: transform 0.2s;
    border-radius: 12px;
}
.custom-stat-card:hover { transform: translateY(-3px); }
.custom-stat-card h4, 
.custom-stat-card p, 
.custom-stat-card small,
.custom-stat-card i {
    color: #0f5132 !important;
    font-weight: 600;
}

.stats-icon {
    width: 45px;
    height: 45px;
    border-radius: 10px;
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 1.5rem;
    margin-right: 1.25rem;
    background: rgba(15, 81, 50, 0.1);
    color: #0f5132 !important;
}


.btn-premium {
    background: #198754 !important;
    color: white !important;
    border: none;
    border-radius: 10px;
    padding: 10px 24px;
    font-weight: 600;
    transition: all 0.3s;
}

.btn-premium:hover {
    box-shadow: 0 10px 20px -10px rgba(25, 135, 84, 0.5);
    transform: scale(1.02);
}

/* Badge Styling */
.badge-premium {
    font-size: 0.75rem;
    font-weight: 700;
    padding: 0.4em 1em;
    border-radius: 8px;
    text-transform: uppercase;
    letter-spacing: 0.5px;
}

.status-paid { background-color: #d1e7dd !important; color: #198754 !important; }
.status-partial { background-color: #cfe2ff !important; color: #0d6efd !important; }
.status-overdue { background-color: #f8d7da !important; color: #dc3545 !important; }
.status-sent { background-color: #cff4fc !important; color: #0dcaf0 !important; }
.status-pending { background-color: #fff3cd !important; color: #ffc107 !important; border: 1px solid #ffc107; }
.status-draft { background-color: #e2e3e5 !important; color: #6c757d !important; }

.main-card {
    background: white;
    border: none;
    border-radius: 24px;
    box-shadow: var(--card-shadow);
    overflow: hidden;
}

.custom-code {
    color: #0f5132 !important;
    background-color: #d1e7dd !important;
    padding: 2px 6px;
    border-radius: 6px;
    font-weight: bold;
}
</style>

<div class="invoice-dashboard p-4 p-md-5">
    <!-- Print Header -->
    <div class="d-none d-print-block text-center mb-4" id="printHeader">
      
        <p class="text-dark mb-1 small text-uppercase">
            <?php 
            $web_email = [];
            if (!empty($c_web)) $web_email[] = "Web: " . caseFormat($c_web);
            if (!empty($c_email)) $web_email[] = "Email: " . caseFormat($c_email);
            if (!empty($web_email)) echo implode(" | ", $web_email);
            ?>
        </p>

        <p class="text-dark mb-1 small text-uppercase">
            <?php 
            $tin_vrn = [];
            if (!empty($c_tin)) $tin_vrn[] = "TIN: " . caseFormat($c_tin);
            if (!empty($c_vrn)) $tin_vrn[] = "VRN: " . caseFormat($c_vrn);
            if (!empty($tin_vrn)) echo implode(" | ", $tin_vrn);
            ?>
        </p>

        <div class="mt-3">
            <h2 style="color: #495057; font-weight: 600; text-transform: uppercase; margin: 5px 0; font-size: 16pt; letter-spacing: 2px;"><?= $payment_filter == 'paid' ? t('Payments Report') : t('Invoices Report') ?></h2>
            <?php /* Invoice date range of the printed list (filled in just before printing, see invPreparePrint()):
                     the From/To the user filtered by, or the earliest to latest invoice date on the printed list. */ ?>
            <p id="invPrintPeriod" style="color: #6c757d; margin: 0; font-size: 10pt;"></p>
        </div>
        <div style="border-bottom: 3px solid #0d6efd; margin-top: 10px; margin-bottom: 20px;"></div>
    </div>

    <!-- Breadcrumbs -->
    <nav aria-label="breadcrumb" class="mb-3 d-print-none">
        <ol class="breadcrumb">
            <li class="breadcrumb-item"><a href="<?= getUrl('dashboard') ?>"><?= htmlspecialchars(t('Dashboard')) ?></a></li>
            <li class="breadcrumb-item active"><?= htmlspecialchars(t('Invoices')) ?></li>
        </ol>
    </nav>

    <!-- Page Header -->
    <div class="d-flex justify-content-between align-items-center mb-5">
        <div>
            <h1 class="fw-bold mb-1 text-dark d-print-none">
                <i class="bi bi-receipt text-success me-2 d-print-none"></i>
                <?php if ($payment_filter == 'paid'): ?>
                    <?= t('Payments') ?>
                <?php else: ?>
                    <?= t('Invoices') ?>
                <?php endif; ?>
                <?php if (!empty($filtered_customer_name)): ?>
                    <span class="text-primary fs-3">| <?= caseFormat($filtered_customer_name) ?></span>
                    <a href="<?= getUrl('invoices') ?>" class="btn btn-sm btn-outline-secondary ms-2 rounded-pill shadow-sm d-print-none">
                        <i class="bi bi-x-circle"></i> <?= htmlspecialchars(t('View All')) ?>
                    </a>
                <?php endif; ?>
            </h1>
            <p class="text-muted mb-0 d-print-none">
                <?php if (!empty($filtered_customer_name)): ?>
                    <?php if ($payment_filter == 'paid'): ?>
                        <?= t('Viewing payment history for') ?> <strong><?= caseFormat($filtered_customer_name) ?></strong>
                    <?php else: ?>
                        <?= t('Showing invoices and payment status for') ?> <strong><?= caseFormat($filtered_customer_name) ?></strong>
                    <?php endif; ?>
                <?php else: ?>
                    <?= htmlspecialchars(t('Manage customer invoices and payment history')) ?>
                <?php endif; ?>
            </p>
        </div>
        <div class="d-flex gap-3 d-print-none">
            <?php if (canView('received_invoices')): ?>
            <a href="<?= getUrl('received_invoices') ?>" class="btn btn-outline-primary btn-sm shadow-sm">
                <i class="bi bi-inbox me-1"></i> <?= htmlspecialchars(t('Bills')) ?>
            </a>
            <?php endif; ?>
            <?php if ($inv_can_edit): // one customer payment split across several invoices (moved here from the Finance menu) ?>
            <a href="<?= getUrl('receive_payment') ?><?= $filtered_customer_id > 0 ? '?customer=' . (int)$filtered_customer_id : '' ?>" class="btn btn-success btn-sm shadow-sm" id="btnReceivePayment">
                <i class="bi bi-cash-stack me-1"></i> <?= htmlspecialchars(t('Receive Payment')) ?>
            </a>
            <?php endif; ?>
            <?php if (canCreate('invoices')): ?>
            <a href="<?= getUrl('invoice_create') ?>" class="btn btn-primary btn-sm shadow-sm">
                <i class="bi bi-plus-circle me-1"></i> <?= htmlspecialchars(t('New Invoice')) ?>
            </a>
            <?php endif; ?>
        </div>
    </div>
    
    <!-- Statistics Cards -->
    <div class="row g-3 mb-4" id="invoiceStatsRow">
        <div class="col-6 col-md-3 invoice-stat-col">
            <div class="card border-0 shadow-sm p-3 h-100" style="border-left:4px solid #0d6efd !important;">
                <div class="small text-muted text-uppercase fw-bold mb-1"><i class="bi bi-receipt me-1"></i><?= htmlspecialchars(t('Total Billed')) ?></div>
                <div class="fs-6 fw-bold text-primary font-monospace" id="stat-total-billed">0.00</div>
                <div class="small text-muted mt-1"><span id="stat-total-invoices">0</span> <?= htmlspecialchars(t('invoices')) ?></div>
            </div>
        </div>
        <div class="col-6 col-md-3 invoice-stat-col">
            <div class="card border-0 shadow-sm p-3 h-100" style="border-left:4px solid #198754 !important;">
                <div class="small text-muted text-uppercase fw-bold mb-1"><i class="bi bi-check-circle me-1"></i><?= htmlspecialchars(t('Collected')) ?></div>
                <div class="fs-6 fw-bold text-success font-monospace" id="stat-collected">0.00</div>
                <div class="small text-muted mt-1"><span id="stat-paid">0</span> <?= htmlspecialchars(t('paid invoices')) ?></div>
            </div>
        </div>
        <div class="col-6 col-md-3 invoice-stat-col">
            <div class="card border-0 shadow-sm p-3 h-100" style="border-left:4px solid #ffc107 !important;">
                <div class="small text-muted text-uppercase fw-bold mb-1"><i class="bi bi-clock-history me-1"></i><?= htmlspecialchars(t('Outstanding')) ?></div>
                <div class="fs-6 fw-bold text-warning font-monospace" id="stat-outstanding">0.00</div>
                <div class="small text-muted mt-1"><span id="stat-pending">0</span> <?= htmlspecialchars(t('pending/sent')) ?></div>
            </div>
        </div>
        <div class="col-6 col-md-3 invoice-stat-col">
            <div class="card border-0 shadow-sm p-3 h-100" style="border-left:4px solid #dc3545 !important;">
                <div class="small text-muted text-uppercase fw-bold mb-1"><i class="bi bi-exclamation-triangle me-1"></i><?= htmlspecialchars(t('Overdue')) ?></div>
                <div class="fs-6 fw-bold text-danger font-monospace" id="stat-overdue-amt">0.00</div>
                <div class="small text-muted mt-1"><span id="stat-overdue">0</span> <?= htmlspecialchars(t('overdue invoices')) ?></div>
            </div>
        </div>
    </div>

    <?php if ($filtered_customer): ?>
    <!-- Customer Info Bar -->
    <div class="row mb-5">
        <div class="col-12">
            <div class="card border-0 shadow-sm bg-white rounded-4 overflow-hidden border-start border-primary border-5">
                <div class="card-body p-4">
                    <div class="row g-3">
                        <div class="col-md-3">
                            <label class="text-muted small fw-bold text-uppercase d-block mb-1"><?= htmlspecialchars(t('Customer Code')) ?></label>
                            <span class="fw-bold fs-5 text-primary"><?= caseFormat($filtered_customer['customer_code']) ?></span>
                        </div>
                        <div class="col-md-3">
                            <label class="text-muted small fw-bold text-uppercase d-block mb-1"><?= htmlspecialchars(t('Name & Company')) ?></label>
                            <span class="fw-bold fs-6 d-block"><?= caseFormat($filtered_customer['customer_name'] ?? '') ?></span>
                            <?php if (!empty($filtered_customer['company_name'])): ?>
                                <small class="text-muted text-truncate d-block" title="<?= caseFormat($filtered_customer['company_name']) ?>">
                                    <?= caseFormat($filtered_customer['company_name']) ?>
                                </small>
                            <?php endif; ?>
                        </div>
                        <div class="col-md-2">
                            <label class="text-muted small fw-bold text-uppercase d-block mb-1"><?= htmlspecialchars(t('Tax ID (TIN)')) ?></label>
                            <span class="badge bg-light text-dark border fw-bold"><?= !empty($filtered_customer['tax_id']) ? caseFormat($filtered_customer['tax_id']) : 'N/A' ?></span>
                        </div>
                        <div class="col-md-4">
                            <label class="text-muted small fw-bold text-uppercase d-block mb-1"><?= htmlspecialchars(t('Contact Details')) ?></label>
                            <div class="small">
                                <?php if (!empty($filtered_customer['email'])): ?>
                                    <div class="mb-1"><i class="bi bi-envelope text-primary me-2"></i><?= caseFormat($filtered_customer['email']) ?></div>
                                <?php endif; ?>
                                <?php if (!empty($filtered_customer['phone']) || !empty($filtered_customer['mobile'])): ?>
                                    <div><i class="bi bi-telephone text-success me-2"></i><?= caseFormat($filtered_customer['phone'] ?: $filtered_customer['mobile']) ?></div>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <!-- Form Message -->
    <div id="form-message" class="mb-3"></div>

    <?php if ($attention): ?>
    <div class="alert border-0 shadow-sm d-flex flex-wrap align-items-center gap-2 mb-4 d-print-none" style="background:#fff9e6; border-left:5px solid #ffc107 !important; border-radius:10px;">
        <i class="bi bi-funnel-fill fs-5 text-warning"></i>
        <div class="flex-grow-1">
            <strong><?= htmlspecialchars(t('Showing only invoices that need attention')) ?></strong>
            <span class="text-muted small d-block"><?= htmlspecialchars(t('Overdue — past the due date with an outstanding balance.')) ?></span>
        </div>
        <a href="<?= getUrl('invoices') ?>" class="btn btn-sm btn-outline-secondary"><i class="bi bi-x-circle me-1"></i> <?= htmlspecialchars(t('Show all invoices')) ?></a>
    </div>
    <?php endif; ?>

    <!-- Filters Card -->
    <div class="main-card mb-4 d-print-none">
        <div class="card-body p-4">
            <form id="filterForm" class="row g-3 align-items-end">
                <input type="hidden" name="payment_status" value="<?= $attention ? 'overdue' : safe_output($payment_filter) ?>">
                <div class="col-md-2">
                    <label class="form-label small fw-bold text-muted text-uppercase"><?= htmlspecialchars(t('Status')) ?></label>
                    <select class="form-select border-0 bg-light" name="status">
                        <option value=""><?= htmlspecialchars(t('All (excl. Cancelled)')) ?></option>
                        <option value="draft"     <?= $payment_filter == 'draft'     ? 'selected' : '' ?>><?= htmlspecialchars(t('Draft')) ?></option>
                        <option value="pending"  <?= $payment_filter == 'pending'  ? 'selected' : '' ?>><?= htmlspecialchars(t('Pending')) ?></option>
                        <option value="reviewed" <?= $payment_filter == 'reviewed' ? 'selected' : '' ?>><?= htmlspecialchars(t('Reviewed')) ?></option>
                        <option value="approved" <?= $payment_filter == 'approved' ? 'selected' : '' ?>><?= htmlspecialchars(t('Approved')) ?></option>
                        <option value="sent"     <?= $payment_filter == 'sent'     ? 'selected' : '' ?>><?= htmlspecialchars(t('Sent')) ?></option>
                        <option value="overdue"  <?= $payment_filter == 'overdue'  ? 'selected' : '' ?>><?= htmlspecialchars(t('Overdue')) ?></option>
                        <option value="partial"  <?= $payment_filter == 'partial'  ? 'selected' : '' ?>><?= htmlspecialchars(t('Partially Paid')) ?></option>
                        <option value="paid"     <?= $payment_filter == 'paid'     ? 'selected' : '' ?>><?= htmlspecialchars(t('Paid')) ?></option>
                        <option value="cancelled"<?= $payment_filter == 'cancelled'? 'selected' : '' ?>><?= htmlspecialchars(t('Cancelled')) ?></option>
                    </select>
                </div>
                <div class="col-md-3">
                    <label class="form-label small fw-bold text-muted text-uppercase"><?= htmlspecialchars(t('Customer')) ?></label>
                    <select class="form-select border-0 bg-light" name="customer">
                        <option value=""><?= htmlspecialchars(t('All Customers')) ?></option>
                        <?php
                        if (isAdmin()) {
                            $cust_stmt = $pdo->query("SELECT customer_id, customer_name FROM customers WHERE status != 'deleted' ORDER BY customer_name ASC");
                        } else {
                            $_inv_assigned = array_values(array_filter(array_map('intval', $_SESSION['scope']['projects'] ?? [])));
                            if (!empty($_inv_assigned)) {
                                $_inv_ph = implode(',', array_fill(0, count($_inv_assigned), '?'));
                                $cust_stmt = $pdo->prepare("SELECT customer_id, customer_name FROM customers WHERE status != 'deleted' AND (project_id IS NULL OR project_id IN ($_inv_ph)) ORDER BY customer_name ASC");
                                $cust_stmt->execute($_inv_assigned);
                            } else {
                                $cust_stmt = $pdo->query("SELECT customer_id, customer_name FROM customers WHERE status != 'deleted' AND project_id IS NULL ORDER BY customer_name ASC");
                            }
                        }
                        while ($c = $cust_stmt->fetch()):
                        ?>
                            <option value="<?= $c['customer_id'] ?>" <?= $filtered_customer_id == $c['customer_id'] ? 'selected' : '' ?>>
                                <?= caseFormat($c['customer_name']) ?>
                            </option>
                        <?php endwhile; ?>
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label small fw-bold text-muted text-uppercase"><?= htmlspecialchars(t('From')) ?></label>
                    <input type="date" class="form-control border-0 bg-light" name="date_from" value="<?= $date_from ?>">
                </div>
                <div class="col-md-2">
                    <label class="form-label small fw-bold text-muted text-uppercase"><?= htmlspecialchars(t('To')) ?></label>
                    <input type="date" class="form-control border-0 bg-light" name="date_to" value="<?= $date_to ?>">
                </div>
                <div class="col-12 d-flex justify-content-end gap-2 mt-3">
                    <button type="submit" class="btn btn-primary px-4">
                        <i class="bi bi-filter me-1"></i> <?= htmlspecialchars(t('Apply Filter')) ?>
                    </button>
                    <button type="button" class="btn btn-outline-secondary px-4" onclick="clearFilters()">
                        <i class="bi bi-arrow-counterclockwise me-1"></i> <?= htmlspecialchars(t('Clear')) ?>
                    </button>
                </div>
            </form>
        </div>
    </div>

    <!-- Actions Bar -->
    <div class="d-flex justify-content-between align-items-center mb-4 d-print-none bms-wrap-mobile">
        <div class="d-flex align-items-center gap-3 bms-wrap-mobile">
            <div class="btn-group shadow-sm" style="border: 1px solid #dee2e6; border-radius: 8px; overflow: hidden;">
                <button type="button" class="btn btn-white fw-medium px-3 border-0" onclick="copyTable()" style="background: #fff; color: #444;">
                    <i class="bi bi-clipboard text-info me-1"></i> <?= htmlspecialchars(t('Copy')) ?>
                </button>
                <div style="width: 1px; background: #eee; height: 24px; margin-top: 6px;"></div>
                <button type="button" class="btn btn-white fw-medium px-3 border-0" onclick="exportExcel()" style="background: #fff; color: #444;">
                    <i class="bi bi-file-earmark-spreadsheet text-success me-1"></i> <?= t('Excel') ?>
                </button>
                <div style="width: 1px; background: #eee; height: 24px; margin-top: 6px;"></div>
                <button type="button" class="btn btn-white fw-medium px-3 border-0" onclick="printInvoicesList()" style="background: #fff; color: #444;">
                    <i class="bi bi-printer text-primary me-1"></i> <?= htmlspecialchars(t('Print')) ?>
                </button>
            </div>
            
            <div class="d-flex align-items-center bg-white shadow-sm px-3 py-1" style="border: 1px solid #dee2e6; border-radius: 8px;">
                <span class="small text-muted me-2"><i class="bi bi-list-ol"></i> <?= htmlspecialchars(t('Show:')) ?></span>
                <select class="form-select form-select-sm border-0 fw-bold p-0" id="filter_limit" style="width: 60px; box-shadow: none; background: transparent;" onchange="$('#invoicesTable').DataTable().page.len(this.value).draw();">
                    <option value="10" selected>10</option>
                    <option value="25">25</option>
                    <option value="50">50</option>
                    <option value="100">100</option>
                </select>
            </div>
        </div>
        <div>
            <span class="badge bg-success-soft text-success border border-success px-3 py-2 fs-6 rounded-pill">
                <i class="bi bi-receipt-cutoff me-1"></i> <?= htmlspecialchars(t('Invoice Records')) ?>
            </span>
        </div>
    </div>

    <!-- Invoices Table -->
    <div class="main-card">
        <div class="card-body p-0">
            <div class="table-responsive">
                <table data-print-band="always" class="table table-hover align-middle mb-0" id="invoicesTable">
                    <thead class="bg-light text-uppercase small fw-bold text-muted">
                        <tr>
                            <th style="width:50px;" class="ps-4 py-3"><?= htmlspecialchars(t('S/NO')) ?></th>
                            <th class="ps-4 py-3"><?= htmlspecialchars(t('Invoice #')) ?></th>
                            <th class="py-3"><?= htmlspecialchars(t('Date')) ?></th>
                            <th class="py-3"><?= htmlspecialchars(t('Customer')) ?></th>
                            <?php if ($enable_projects): ?><th class="py-3 inv-col-project"><?= htmlspecialchars(t('Project')) ?></th><?php endif; ?>
                            <th class="py-3 inv-col-type" style="width:110px;"><?= htmlspecialchars(t('Type')) ?></th>
                            <th class="text-end py-3"><?= htmlspecialchars(t('Amount')) ?></th>
                            <th class="text-end py-3 inv-col-balance"><?= htmlspecialchars(t('Balance')) ?></th>
                            <th class="py-3"><?= htmlspecialchars(t('Status')) ?></th>
                            <th class="text-end pe-4 py-3 d-print-none"><?= htmlspecialchars(t('Actions')) ?></th>
                        </tr>
                    </thead>
                    <tbody class="border-top-0">
                        <!-- Data loaded via AJAX -->
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<script>
// Three-approval capability flags (mirrored from PHP)
var INV_IS_ADMIN    = <?= $inv_is_admin    ? 'true' : 'false' ?>;
var INV_CAN_REVIEW  = <?= $inv_can_review  ? 'true' : 'false' ?>;
var INV_CAN_APPROVE = <?= $inv_can_approve ? 'true' : 'false' ?>;
var INV_CAN_EDIT    = <?= $inv_can_edit    ? 'true' : 'false' ?>;
var INV_CAN_DELETE  = <?= $inv_can_delete  ? 'true' : 'false' ?>;

$(document).ready(function() {
    // Log View
    logReportAction('Viewed Invoices List', 'User viewed the invoices management list');

    // Initialize DataTable
    var table = $('#invoicesTable').DataTable({
        dom: '<"row mb-3"<"col-md-6"l>>rtip',
        lengthMenu: [[10, 25, 50, 100], [10, 25, 50, 100]],
        serverSide: true, // Enable server-side processing
        processing: true,
        pageLength: 10, // Show 10 entries per page
        order: [[0, 'asc']],   // S/No = the normal newest-first order
        ajax: {
            // Using absolute .php path as fallback for systems without robust routing
            url: '<?= buildUrl('api/account/get_invoices.php') ?>',
            data: function(d) {
                const formData = new FormData($('#filterForm')[0]);
                for (let [key, value] of formData.entries()) {
                    d[key] = value;
                }
                console.log('DataTables request data:', d);
            },
            dataSrc: function(json) {
                console.log('API Response:', json);
                if (!json.success) {
                    console.error('API Error:', json.message);
                    Swal.fire(<?= tj('Error') ?>, json.message || <?= tj('Failed to load invoices') ?>, 'error');
                    return [];
                }
                if (json.stats) {
                    $('#stat-total-invoices').text(json.stats.total_invoices);
                    $('#stat-total-billed').text(formatCurrency(json.stats.total_amount));
                    $('#stat-collected').text(formatCurrency(json.stats.total_paid));
                    $('#stat-outstanding').text(formatCurrency(json.stats.total_due));
                    $('#stat-overdue-amt').text(formatCurrency(json.stats.overdue_amount || 0));
                    $('#stat-paid').text(json.stats.status_counts.paid || 0);
                    $('#stat-pending').text((json.stats.status_counts.pending || 0) + (json.stats.status_counts.sent || 0));
                    $('#stat-overdue').text(json.stats.status_counts.overdue || 0);
                }
                return json.data || [];
            },
            error: function(xhr, error, thrown) {
                console.error('AJAX Error:', error, thrown);
                console.error('Response:', xhr.responseText);
                Swal.fire(<?= tj('Error') ?>, <?= tj('Failed to load invoices. Please check console for details.') ?>, 'error');
            }
        },
        columns: [
            BMSSerial.column({ width: '50px', className: 'ps-4 text-center text-muted small fw-bold' }),
            {
                data: 'invoice_number',
                className: 'ps-4',
                render: function(data, type, row) {
                    let html = `<a href="<?= getUrl('invoice_view') ?>?id=${row.invoice_id}" class="fw-bold text-dark text-decoration-none">${data || ''}</a>`;
                    if (row.order_number) {
                        html += `<br><a href="<?= getUrl('sales_order_view') ?>?id=${row.order_id}" class="badge bg-light text-secondary border mt-1" style="font-size:0.6rem;text-decoration:none;" title="<?= htmlspecialchars(t('Linked Sales Order')) ?>"><i class="bi bi-bag me-1"></i>${row.order_number}</a>`;
                    }
                    return html;
                }
            },
            {
                data: 'invoice_date',
                render: function(data, type, row) {
                    let html = `<span class="small">${data || ''}</span>`;
                    if (row.due_date) {
                        const today = new Date(); today.setHours(0,0,0,0);
                        const due   = new Date(row.due_date + 'T00:00:00');
                        const diffDays = Math.round((today - due) / 86400000);
                        const isOverdue = diffDays > 0 && !['paid','cancelled'].includes(row.status);
                        html += `<br><small class="${isOverdue ? 'text-danger fw-semibold' : 'text-muted'}" style="font-size:0.65rem;"><?= htmlspecialchars(t('Due:')) ?> ${row.due_date}`;
                        if (isOverdue) html += ` <span class="badge bg-danger py-0 px-1" style="font-size:0.55rem;line-height:1.4;">${diffDays}${<?= tj('d late') ?>}</span>`;
                        html += `</small>`;
                    }
                    return html;
                }
            },
            { 
                data: 'customer_name',
                render: (data, t, row) => `<strong>${caseFormatJs(data)}</strong>${row.company_name ? '<br><small class="text-muted">' + caseFormatJs(row.company_name) + '</small>' : ''}`
            },
            <?php if ($enable_projects): ?>
            { 
                data: 'project_name',
                className: 'inv-col-project',
                defaultContent: '-',
                render: (data) => data ? `<span class="text-primary fw-bold" style="font-size: 0.85rem;">${caseFormatJs(data)}</span>` : '-'
            },
            <?php endif; ?>
            {
                data: 'invoice_type',
                className: 'inv-col-type',
                render: (data) => {
                    const isService = data === 'Non-Inventory';
                    return `<span class="badge ${isService ? 'bg-info bg-opacity-10 text-info border border-info border-opacity-25' : 'bg-success bg-opacity-10 text-success border border-success border-opacity-25'}" style="font-size:0.65rem;">${data || <?= tj('Inventory') ?>}</span>`;
                }
            },
            {
                data: 'grand_total',
                className: 'text-end',
                render: (data, t, row) => `<strong>${formatCurrency(data)}</strong> <small class="text-muted">${row.currency || ''}</small>`
            },
            {
                data: 'balance_due',
                className: 'text-end inv-col-balance',
                render: function(data, type, row) {
                    const total   = parseFloat(row.grand_total) || 0;
                    const paid    = parseFloat(row.paid_amount)  || 0;
                    const balance = parseFloat(data) || 0;
                    if (total <= 0) return '—';
                    const pct = Math.min(100, Math.round(paid / total * 100));
                    const barColor = pct >= 100 ? 'bg-success' : pct > 0 ? 'bg-warning' : 'bg-danger';
                    return `<div style="min-width:100px;">
                        <div class="progress mb-1" style="height:3px;">
                            <div class="progress-bar ${barColor}" style="width:${pct}%"></div>
                        </div>
                        <div style="font-size:0.7rem;" class="text-end">
                            <span class="${balance > 0 ? 'text-danger fw-semibold' : 'text-success fw-semibold'}">${formatCurrency(balance)}</span>
                            <span class="text-muted"> <?= htmlspecialchars(t('left')) ?></span>
                        </div>
                    </div>`;
                }
            },
            {
                data: 'display_status',
                render: function(data) {
                    const map = {
                        'paid':      ['status-paid',     'Paid'],
                        'approved':  ['status-paid',     'Approved'],
                        'partial':   ['status-partial',  'Partial'],
                        'overdue':   ['status-overdue',  'Overdue'],
                        'sent':      ['status-sent',     'Sent'],
                        'pending':   ['status-pending',  'Pending'],
                        'reviewed':  ['status-sent',     'Reviewed'],
                        'draft':     ['status-draft',    'Draft'],
                        'cancelled': ['status-draft',    'Cancelled'],
                    };
                    const [cls, label] = map[data] || ['status-draft', data];
                    return `<span class="badge badge-premium ${cls}">${label}</span>`;
                }
            },
            {
                data: null,
                className: 'text-end pe-4 d-print-none',
                orderable: false,
                render: function(data, type, row) {
                    const isPending  = (row.status === 'pending');
                    const isReviewed = (row.status === 'reviewed');
                    const isApproved = (row.status === 'approved');
                    const inWorkflow = (isPending || isReviewed);
                    // Edit allowed before approval; admin can always edit/delete.
                    const canEditNow   = INV_CAN_EDIT   && (inWorkflow || INV_IS_ADMIN);
                    const canDeleteNow = INV_CAN_DELETE && (isPending || INV_IS_ADMIN);

                    let actions = `
                        <div class="dropdown">
                            <button class="btn btn-sm btn-outline-primary dropdown-toggle" type="button" data-bs-toggle="dropdown">
                                <i class="bi bi-gear"></i>
                            </button>
                            <ul class="dropdown-menu dropdown-menu-end shadow">
                                <li><a class="dropdown-item py-2" href="<?= getUrl('invoice_view') ?>?id=${row.invoice_id}"><i class="bi bi-eye text-primary me-2"></i> <?= htmlspecialchars(t('View Details')) ?></a></li>
                    `;

                    // Parallel Review + Approve — both show together when in workflow.
                    if (inWorkflow && INV_CAN_REVIEW) {
                        if (isPending) {
                            actions += `<li><hr class="dropdown-divider opacity-50"></li><li><a class="dropdown-item py-2 text-warning fw-bold" href="javascript:void(0)" onclick="reviewInvoice(${row.invoice_id})"><i class="bi bi-search me-2"></i> <?= htmlspecialchars(t('Mark Reviewed')) ?></a></li>`;
                        } else {
                            actions += `<li><hr class="dropdown-divider opacity-50"></li><li><a class="dropdown-item py-2 text-muted disabled" href="javascript:void(0)" title="<?= htmlspecialchars(t('Already reviewed')) ?>" tabindex="-1" aria-disabled="true"><i class="bi bi-search me-2"></i> <?= htmlspecialchars(t('Mark Reviewed')) ?></a></li>`;
                        }
                    }
                    if (inWorkflow && INV_CAN_APPROVE) {
                        if (isReviewed) {
                            actions += `<li><a class="dropdown-item py-2 text-success fw-bold" href="javascript:void(0)" onclick="approveInvoice(${row.invoice_id})"><i class="bi bi-check-circle me-2"></i> <?= htmlspecialchars(t('Approve Invoice')) ?></a></li>`;
                        } else {
                            actions += `<li><a class="dropdown-item py-2 text-muted disabled" href="javascript:void(0)" title="<?= htmlspecialchars(t('Must be reviewed before approval')) ?>" tabindex="-1" aria-disabled="true"><i class="bi bi-check-circle me-2"></i> <?= htmlspecialchars(t('Approve Invoice')) ?></a></li>`;
                        }
                    }

                    if (canEditNow) {
                        actions += `<li><a class="dropdown-item py-2" href="<?= getUrl('invoice_edit') ?>?id=${row.invoice_id}" onclick="logReportAction('Initiated Invoice Edit', 'User clicked edit for invoice #${row.invoice_id}')"><i class="bi bi-pencil text-info me-2"></i> <?= htmlspecialchars(t('Edit Invoice')) ?></a></li>`;
                    }

                    actions += `<li>
                        <div class="d-flex align-items-center dropdown-item py-0 pe-1">
                            <a class="flex-grow-1 py-2 text-decoration-none text-dark" href="javascript:void(0)" onclick="printInvoice(${row.invoice_id})"><i class="bi bi-printer text-secondary me-2"></i> <?= htmlspecialchars(t('Print Invoice')) ?></a>
                            <button type="button" class="btn btn-sm border-0 p-1 text-muted" title="<?= htmlspecialchars(t('Choose a different template')) ?>" onclick="event.stopPropagation(); $('#invTplSub${row.invoice_id}').toggleClass('d-none'); $(this).find('i').toggleClass('bi-chevron-down bi-chevron-up');">
                                <i class="bi bi-chevron-down"></i>
                            </button>
                        </div>
                        <ul class="list-unstyled ms-4 mb-1 d-none" id="invTplSub${row.invoice_id}">
                            <li><a class="dropdown-item py-1 small text-muted" href="javascript:void(0)" onclick="printInvoice(${row.invoice_id}, 'summit')"><?= htmlspecialchars(t('Summit Template')) ?></a></li>
                            <li><a class="dropdown-item py-1 small text-muted" href="javascript:void(0)" onclick="printInvoice(${row.invoice_id}, 'wave')"><?= htmlspecialchars(t('Wave Template')) ?></a></li>
                            <li><a class="dropdown-item py-1 small text-muted" href="javascript:void(0)" onclick="printInvoice(${row.invoice_id}, 'onyx')"><?= htmlspecialchars(t('Onyx Template')) ?></a></li>
                        </ul>
                    </li>`;

                    // Record Payment: approved / overdue / partial — any open invoice with a balance
                    if (['approved','overdue','partial'].includes(row.status) && row.balance_due > 0) {
                        actions += `<li><hr class="dropdown-divider opacity-50"></li>`;
                        actions += `<li><a class="dropdown-item py-2 text-success fw-bold" href="<?= getUrl('payment_create') ?>?invoice=${row.invoice_id}"><i class="bi bi-cash-coin me-2"></i> <?= htmlspecialchars(t('Record Payment')) ?></a></li>`;
                    }

                    if (canDeleteNow) {
                        actions += `<li><hr class="dropdown-divider opacity-50"></li>`;
                        actions += `<li><a class="dropdown-item py-2 text-danger" href="javascript:void(0)" onclick="deleteInvoice(${row.invoice_id})"><i class="bi bi-trash me-2"></i> <?= htmlspecialchars(t('Delete')) ?></a></li>`;
                    }

                    actions += `</ul></div>`;
                    return actions;
                }
            },
            {
                data: null,
                visible: false,
                className: 'd-none d-print-table-cell',
                render: function(data, type, row) { return ''; } // Placeholder for print stability if needed
            }
        ]
    });

    $('#filterForm').on('submit', function(e) {
        e.preventDefault();
        table.ajax.reload();
    });
});

function formatCurrency(v) {
    return new Intl.NumberFormat('en-TZ', { style: 'decimal', minimumFractionDigits: 2 }).format(v);
}

// Runs just before every print of the list (Print button or the browser's own Ctrl+P):
//  - Project column: printed only when at least one printed invoice has a project.
//  - Header: the invoice date range instead of "Generated on" -- the From/To the user
//    filtered by, or else the earliest to latest invoice date on the printed list.
function invFormatPrintDate(ymd) {
    const m = /^(\d{4})-(\d{2})-(\d{2})/.exec(ymd || '');
    if (!m) return ymd || '';
    const d = new Date(+m[1], +m[2] - 1, +m[3]);
    try {
        return d.toLocaleDateString(document.documentElement.lang || 'en', { day: 'numeric', month: 'long', year: 'numeric' });
    } catch (e) {
        return d.toLocaleDateString('en', { day: 'numeric', month: 'long', year: 'numeric' });
    }
}
function invPreparePrint() {
    if (!$.fn.DataTable.isDataTable('#invoicesTable')) return;
    const rows = $('#invoicesTable').DataTable().rows({ page: 'current' }).data().toArray();

    <?php if ($enable_projects): ?>
    const anyProject = rows.some(r => r && r.project_name && String(r.project_name).trim() !== '');
    $('#invoicesTable').toggleClass('inv-print-no-project', !anyProject);
    <?php endif; ?>

    const dates = rows.map(r => String((r && r.invoice_date) || '').slice(0, 10))
                      .filter(d => /^\d{4}-\d{2}-\d{2}$/.test(d)).sort();
    const fFrom = ($('#filterForm [name="date_from"]').val() || '').trim();
    const fTo   = ($('#filterForm [name="date_to"]').val() || '').trim();
    const from  = fFrom || dates[0] || '';
    const to    = fTo   || dates[dates.length - 1] || '';
    let text = '';
    if (from && to)  text = <?= tj('Period:') ?> + ' ' + invFormatPrintDate(from) + ' ' + <?= tj('to') ?> + ' ' + invFormatPrintDate(to);
    else if (from)   text = <?= tj('From') ?> + ': ' + invFormatPrintDate(from);
    else if (to)     text = <?= tj('To') ?> + ': ' + invFormatPrintDate(to);
    $('#invPrintPeriod').text(text).toggle(text !== '');
}
window.addEventListener('beforeprint', invPreparePrint);

function printInvoicesList() {
    logReportAction('Printed Invoices List', 'User printed the invoices list');
    invPreparePrint();
    const oldTitle = document.title;
    document.title = "";
    window.print();
    document.title = oldTitle;
}

const INV_PRINT_TEMPLATES_LIST = {
    standard: '<?= getUrl('invoice_print') ?>',
    summit:   '<?= getUrl('invoice_print_summit') ?>',
    wave:     '<?= getUrl('invoice_print_wave') ?>',
    onyx:     '<?= getUrl('invoice_print_onyx') ?>'
};
function printInvoice(id, template) {
    logReportAction('Printed Invoice', 'User printed invoice #' + id);
    const base = INV_PRINT_TEMPLATES_LIST[template] || INV_PRINT_TEMPLATES_LIST.standard;
    window.open(base + '?id=' + id, '_blank');
}

function reviewInvoice(id) {
    Swal.fire({ title: <?= tj('Mark as Reviewed?') ?>, text: <?= tj('Invoice will move to "Reviewed" and become approvable.') ?>, icon: 'question', showCancelButton: true, confirmButtonText: <?= tj('Yes, mark reviewed') ?>, confirmButtonColor: '#0d6efd' }).then(function(result) {
        if (!result.isConfirmed) return;
        $.post('<?= buildUrl('api/account/review_invoice.php') ?>', { invoice_id: id }, function(res) {
            if (res.success) {
                logReportAction('Reviewed Invoice', 'User marked invoice #' + id + ' as reviewed');
                Swal.fire({ icon: 'success', title: <?= tj('Reviewed!') ?>, text: res.message, showConfirmButton: true });
                $('#invoicesTable').DataTable().ajax.reload();
            } else { Swal.fire(<?= tj('Error') ?>, res.message, 'error'); }
        }, 'json');
    });
}

function approveInvoice(id) {
    Swal.fire({ title: <?= tj('Approve this Invoice?') ?>, text: <?= tj('Status will change to Approved.') ?>, icon: 'question', showCancelButton: true, confirmButtonText: <?= tj('Yes, approve it!') ?>, confirmButtonColor: '#198754' }).then(function(result) {
        if (!result.isConfirmed) return;
        $.post('<?= buildUrl('api/account/approve_invoice.php') ?>', { invoice_id: id }, function(res) {
            if (res.success) {
                logReportAction('Approved Invoice', 'User approved invoice #' + id);
                Swal.fire({ icon: 'success', title: <?= tj('Approved!') ?>, text: res.message, showConfirmButton: true });
                $('#invoicesTable').DataTable().ajax.reload();
            } else { Swal.fire(<?= tj('Error') ?>, res.message, 'error'); }
        }, 'json');
    });
}

function changeStatus(id, currentStatus) {
    const statuses = {
        'pending':   <?= tj('Pending') ?>,
        'reviewed':  <?= tj('Reviewed') ?>,
        'approved':  <?= tj('Approved') ?>,
        'paid':      <?= tj('Paid') ?>,
        'partial':   <?= tj('Partial') ?>,
        'overdue':   <?= tj('Overdue') ?>,
        'cancelled': <?= tj('Cancelled') ?>
    };

    let options = '';
    for (let key in statuses) {
        options += `<option value="${key}" ${key === currentStatus ? 'selected' : ''}>${statuses[key]}</option>`;
    }

    Swal.fire({
        title: <?= tj('Change Invoice Status') ?>,
        html: `
            <select id="swal-status" class="form-select mt-3">
                ${options}
            </select>
        `,
        showCancelButton: true,
        confirmButtonText: <?= tj('Update Status') ?>,
        preConfirm: () => {
            return document.getElementById('swal-status').value;
        }
    }).then((result) => {
        if (result.isConfirmed) {
            $.post('<?= buildUrl('api/account/update_invoice_status.php') ?>', {
                invoice_id: id,
                status: result.value
            }, function(res) {
                if (res.success) {
                    Swal.fire({
                        icon: 'success',
                        title: <?= tj('Updated!') ?>,
                        text: res.message,
                        showConfirmButton: true
                    });
                    logReportAction('Updated Invoice Status', 'User updated status of invoice #' + id + ' to ' + result.value);
                    $('#invoicesTable').DataTable().ajax.reload();
                } else {
                    Swal.fire(<?= tj('Error') ?>, res.message, 'error');
                }
            }, 'json');
        }
    });
}


function deleteInvoice(id) {
    Swal.fire({
        title: <?= tj('Delete Invoice?') ?>,
        text: <?= tj('This invoice will be permanently deleted. This cannot be undone.') ?>,
        icon: 'warning',
        showCancelButton: true,
        confirmButtonColor: '#dc3545',
        confirmButtonText: <?= tj('Delete') ?>
    }).then((result) => {
        if (result.isConfirmed) {
            $.post('<?= buildUrl('api/account/delete_invoice.php') ?>', { invoice_id: id }, function(res) {
                if (res.success) {
                    logReportAction('Deleted Invoice', 'User deleted invoice #' + id);
                    Swal.fire({ icon: 'success', title: <?= tj('Deleted') ?>, text: res.message, showConfirmButton: true });
                    $('#invoicesTable').DataTable().ajax.reload();
                } else {
                    Swal.fire(<?= tj('Error') ?>, res.message, 'error');
                }
            }, 'json');
        }
    });
}

function clearFilters() {
    $('#filterForm')[0].reset();
    $('#invoicesTable').DataTable().ajax.reload();
}

function exportInvoices() {
    logReportAction('Exported Invoices', 'User exported invoices list');
    const filters = $('#filterForm').serialize();
    window.location.href = '<?= buildUrl('api/account/export_invoices.php') ?>?' + filters;
}

function copyTable() {
    const table = document.getElementById('invoicesTable');
    const range = document.createRange();
    range.selectNode(table);
    window.getSelection().removeAllRanges();
    window.getSelection().addRange(range);
    document.execCommand('copy');
    window.getSelection().removeAllRanges();
    logReportAction('Copied Invoices List', 'User copied invoices list to clipboard');
    Swal.fire({ icon: 'success', title: <?= tj('Copied!') ?>, text: <?= tj('Table data copied to clipboard') ?>, showConfirmButton: true });
}

function exportExcel() {
    const table = document.getElementById('invoicesTable');
    const rows = Array.from(table.querySelectorAll('tr'));
    const csvContent = rows.map(row => {
        const cols = Array.from(row.querySelectorAll('th, td')).slice(0, -1); // Exclude actions
        return cols.map(col => `"${col.innerText.replace(/"/g, '""')}"`).join(',');
    }).join('\n');

    const blob = new Blob([csvContent], { type: 'text/csv;charset=utf-8;' });
    const link = document.createElement('a');
    link.href = URL.createObjectURL(blob);
    link.setAttribute('download', 'Invoices.csv');
    document.body.appendChild(link);
    logReportAction('Exported Invoices Excel', 'User exported invoices list to Excel/CSV');
    link.click();
    document.body.removeChild(link);
}
</script>

<style>
/* Stats cards refined */
.stats-card h4, 
.stats-card small {
    text-shadow: 0 2px 4px rgba(0,0,0,0.1);
}

.table thead th {
    background-color: #f8fafc !important;
    border-bottom: 2px solid #e2e8f0;
    padding: 1.25rem 1rem;
    color: #475569;
}
.main-card { border-radius: 1.5rem; }
.dropdown-menu { 
    padding: 0.5rem;
    border: none;
    box-shadow: 0 10px 30px rgba(0,0,0,0.1);
    border-radius: 15px;
}
.dropdown-item {
    border-radius: 8px;
    margin-bottom: 2px;
}
.dropdown-item:last-child { margin-bottom: 0; }

@media print {
    /* size:auto keeps the user's Portrait/Landscape choice; everything below
       adapts via percentage widths so neither orientation clips or squeezes.
       Canonical I/E Print margin (i_e_print.md §1, same value as
       ledger_report.php/grn.php/delivery_notes.php/rfq.php) -- there was
       previously NO bottom clearance at all beyond the browser default,
       which is what let the shared print footer overlap/hide the last
       table row on a page. */
    @page { size: auto; margin: 10mm 8mm 16mm 8mm; }

    /* The shared report footer (.print-footer, includes/print_footer_html.php)
       is fixed-position and repeats at the bottom of every printed page --
       same mechanism as every other report page. Keep ONE footer only: hide
       the generic footer.php print footer (.bms-print-footer) that would
       otherwise render a duplicate here. */
    .bms-print-footer { display: none !important; }

    /* Footer on ONE line (2026-12-22): "This document was Printed by ... on ..."
       and "Powered By BJP Technologies ..." side by side, not stacked, same
       wording, size and colours. z-index keeps it drawn above the table so it
       shows on every page (the stacked footer had none). */
    .print-footer {
        display: flex !important;
        flex-direction: row !important;
        flex-wrap: nowrap !important;
        justify-content: center !important;
        align-items: flex-end !important;
        white-space: nowrap !important;
        z-index: 9999 !important;
    }
    .print-footer p { display: inline !important; white-space: nowrap !important; }
    .print-footer p.brand::before { content: "|"; color: #adb5bd; font-weight: 400; margin: 0 5px; }

    body { background: white !important; padding: 0 !important; }
    .invoice-dashboard { background: white !important; padding: 0 !important; }

    /* ─── Flatten the card "block" so it doesn't box/clip the table ───
       .main-card carries rounded corners + drop-shadow + overflow:hidden for
       screen only; the shared print reset targets Bootstrap's .card, not
       this page-specific class, so it must be neutralised here. */
    .main-card {
        border: none !important;
        box-shadow: none !important;
        border-radius: 0 !important;
        overflow: visible !important;
        background: transparent !important;
    }

    .stats-card, .custom-stat-card {
        box-shadow: none !important;
        border: 1px solid #d1e7dd !important;
        background-color: #f8fafc !important; /* Lighter for print */
    }
    .custom-stat-card h4, .custom-stat-card small { color: #000 !important; }

    /* ─── Statistic cards always one row, Portrait or Landscape ───
       Screen breakpoints (col-6/col-md-3) would otherwise drop to 2-per-row
       when Portrait renders narrower than the md breakpoint. */
    #invoiceStatsRow { flex-wrap: nowrap !important; }
    #invoiceStatsRow .invoice-stat-col {
        flex: 0 0 25% !important;
        max-width: 25% !important;
        width: 25% !important;
        padding-left: 4px !important;
        padding-right: 4px !important;
    }
    #invoiceStatsRow .card { padding: 6px !important; }
    #invoiceStatsRow .fs-6 { font-size: 9pt !important; }
    #invoiceStatsRow .small { font-size: 6.5pt !important; }

    .table-responsive { overflow: visible !important; }

    /* ─── Portrait-safe table: fixed layout + percentage widths ───
       table-layout:auto let long values (customer/company names, status
       badges) push right-hand columns past the paper edge in Portrait.
       Fixed layout + widths that sum to 100% adapt to both orientations. */
    #invoicesTable {
        width: 100% !important;
        table-layout: fixed !important;
        border-collapse: collapse !important;
    }
    #invoicesTable th, #invoicesTable td {
        border: 1px solid #dee2e6 !important;
        padding: 4px 5px !important;
        white-space: normal !important;
        word-wrap: break-word !important;
        overflow-wrap: break-word !important;
        vertical-align: middle !important;
    }
    #invoicesTable th { background-color: #f8f9fa !important; -webkit-print-color-adjust: exact; }

    /* Font sizing mirrors ledger_report.php's #ledgerTable / grn.php's
       #grnTable / delivery_notes.php's #dnTable / rfq.php's #rfqTable
       exactly: header 7pt, body 7.5pt -- forced onto the cell itself AND
       everything nested inside it (Type/Status badges, progress bars),
       replacing the old ad-hoc 8pt base + 6.5pt badge-only override that
       made columns read at inconsistent sizes relative to each other. */
    #invoicesTable th {
        font-size: 7pt !important;
    }
    #invoicesTable td {
        font-size: 7.5pt !important;
    }
    #invoicesTable td *, #invoicesTable th * {
        font-size: 7.5pt !important;
        max-width: 100% !important;
        white-space: normal !important;
    }

    <?php
    // Printed columns: S/NO, Invoice#, Date, Customer, [Project], Type, Amount, Balance, Status
    // (Actions + the hidden placeholder column are excluded from print via d-print-none.)
    // Widths sum to 100 so Portrait fits the paper (Balance/Status no longer pushed off
    // the edge); Type is wide enough for "Non-Inventory" on at most two lines.
    // Keys = the cell's position in the row (nth-child counts hidden cells too).
    $inv_print_widths = $enable_projects
        ? [1 => 4, 12, 10, 14, 10, 11, 14, 13, 12]   // + Project column, sums to 100
        : [1 => 4, 14, 11, 18, 11, 15, 14, 13];       // no Project column, sums to 100
    // Projects module on, but no printed invoice has a project: the Project
    // cell (position 5) is hidden, the other columns share its width.
    $inv_print_widths_no_project = [1 => 4, 14, 11, 18, 6 => 11, 15, 14, 13];
    foreach ($inv_print_widths as $i => $w):
    ?>
    #invoicesTable th:nth-child(<?= $i ?>), #invoicesTable td:nth-child(<?= $i ?>) { width: <?= $w ?>% !important; }
    <?php endforeach; ?>
    <?php if ($enable_projects): ?>
    #invoicesTable.inv-print-no-project .inv-col-project { display: none !important; }
    <?php foreach ($inv_print_widths_no_project as $i => $w): ?>
    #invoicesTable.inv-print-no-project th:nth-child(<?= $i ?>), #invoicesTable.inv-print-no-project td:nth-child(<?= $i ?>) { width: <?= $w ?>% !important; }
    <?php endforeach; ?>
    <?php endif; ?>

    /* Balance: the progress block's on-screen min-width (100px) is wider than
       the column in Portrait, which pushed the figure past the paper edge. */
    #invoicesTable td.inv-col-balance > div { min-width: 0 !important; }

    /* Type: one line, or two when the name is long -- never more. */
    #invoicesTable td.inv-col-type .badge {
        display: -webkit-box !important;
        -webkit-box-orient: vertical;
        -webkit-line-clamp: 2;
        line-clamp: 2;
        overflow: hidden !important;
        padding: 2px 4px !important;
        line-height: 1.25 !important;
        text-align: center;
    }

    /* Status badge: drop the screen letter-spacing so "CANCELLED" fits one line. */
    #invoicesTable td .badge-premium { letter-spacing: 0 !important; padding: 2px 5px !important; }

    .badge-premium { border: 1px solid #666 !important; color: #000 !important; background: transparent !important; }
    .d-print-none { display: none !important; }

    /* Hide DataTables clutter */
    .dataTables_length, .dataTables_filter, .dataTables_info, .dataTables_paginate {
        display: none !important;
    }

    /* Print header styling */
    #printHeader h1 {
        color: #0d6efd !important;
        text-transform: uppercase;
        font-weight: 800;
        margin: 0;
        -webkit-print-color-adjust: exact;
        print-color-adjust: exact;
    }
    #printHeader h2 {
        color: #495057 !important;
        text-transform: uppercase;
        font-weight: 600;
        margin: 5px 0;
        -webkit-print-color-adjust: exact;
        print-color-adjust: exact;
    }
}
</style>

<?php require_once ROOT_DIR . '/includes/print_footer_css.php'; ?>
<div class="d-none d-print-block">
    <?php require_once ROOT_DIR . '/includes/print_footer_html.php'; ?>
</div>

<?php includeFooter(); ?>