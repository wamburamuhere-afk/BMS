<?php
// File: purchase_orders.php
// scope-audit: skip — page shell only; PO data loaded via AJAX from api/account/get_purchase_orders.php which is scoped (scopeFilterSql)
require_once __DIR__ . '/../../../roots.php';
require_once __DIR__ . '/../../../core/workflow.php';

// Enforce permission BEFORE any output
autoEnforcePermission('purchase_orders');

// Three-approval workflow capabilities (PHP-side; mirrored to JS below)
$po_can_review  = canReview('purchase_orders');
$po_can_approve = canApprove('purchase_orders');
$po_is_admin    = isAdmin();

includeHeader();

logActivity($pdo, $_SESSION['user_id'], 'View purchase orders', 'User viewed the purchase orders management list');

// Get filter defaults
$supplier_id = $_GET['supplier'] ?? '';
$status = $_GET['status'] ?? '';

// Attention mode — dashboard "Goods Receipt Pending" deep-link (?attention=1):
// show ONLY POs past their expected date, still open, with no goods receipt recorded.
$attention = (isset($_GET['attention']) && $_GET['attention'] === '1');

// Get suppliers for filter dropdown — scoped to user's assigned projects for non-admins
global $pdo;
if (isAdmin()) {
    $suppliers = $pdo->query("SELECT supplier_id, supplier_name FROM suppliers WHERE status = 'active' ORDER BY supplier_name")->fetchAll(PDO::FETCH_ASSOC);
} else {
    $_po_assigned = array_values(array_filter(array_map('intval', $_SESSION['scope']['projects'] ?? [])));
    if (!empty($_po_assigned)) {
        $_po_ph = implode(',', array_fill(0, count($_po_assigned), '?'));
        $sup_stmt = $pdo->prepare("SELECT supplier_id, supplier_name FROM suppliers WHERE status = 'active' AND (project_id IS NULL OR project_id IN ($_po_ph)) ORDER BY supplier_name");
        $sup_stmt->execute($_po_assigned);
        $suppliers = $sup_stmt->fetchAll(PDO::FETCH_ASSOC);
    } else {
        $suppliers = $pdo->query("SELECT supplier_id, supplier_name FROM suppliers WHERE status = 'active' AND project_id IS NULL ORDER BY supplier_name")->fetchAll(PDO::FETCH_ASSOC);
    }
}

// Smart BMS: a "View Orders" link can point at a supplier this dropdown does not list
// (inactive, or linked through another project). The table filters by the dropdown's
// value, so without its option the filter would be empty and show every order.
require_once __DIR__ . '/../../../core/pos_nav.php';
$_po_link_supplier = is_string($supplier_id) && ctype_digit($supplier_id) ? (int)$supplier_id : 0;
if (!posSimpleModeEnabled() && $_po_link_supplier > 0
    && !in_array($_po_link_supplier, array_map('intval', array_column($suppliers, 'supplier_id')), true)) {
    // Name only when the user can see at least one of this supplier's orders.
    $_po_name_stmt = $pdo->prepare("SELECT s.supplier_name FROM suppliers s
        WHERE s.supplier_id = ? AND EXISTS (SELECT 1 FROM purchase_orders po WHERE po.supplier_id = s.supplier_id"
        . scopeFilterSqlNullable('project', 'po') . scopeFilterSqlNullable('warehouse', 'po') . ")");
    $_po_name_stmt->execute([$_po_link_supplier]);
    $_po_name = $_po_name_stmt->fetchColumn();
    $suppliers[] = ['supplier_id' => $_po_link_supplier,
                    'supplier_name' => $_po_name !== false ? $_po_name : '#' . $_po_link_supplier];
}

// Check projects setting — $enable_projects reflects BOTH the superadmin's
// platform grant AND the tenant's own "Enable Projects Module" setting; see
// projectsModuleActive() (core/project_scope.php).
$enable_projects = projectsModuleActive() ? 1 : 0;
?>

<link href="/assets/css/select2.min.css" rel="stylesheet" />
<link href="/assets/css/select2-bootstrap-5-theme.min.css" rel="stylesheet" />
<script src="/assets/js/select2.min.js"></script>

<div class="purchase-orders-dashboard p-2 p-md-3" style="background: #ffffff; min-height: 100vh; width: 100%;">
    <!-- Print Header -->
    <div class="d-none d-print-block text-center mb-4" id="printHeader">
        
        
        <p class="text-dark mb-1 small text-uppercase">
            <?php 
            $web_email = [];
            if (!empty($c_web)) $web_email[] = t('Web:') . " " . caseFormat($c_web);
            if (!empty($c_email)) $web_email[] = t('Email:') . " " . caseFormat($c_email);
            if (!empty($web_email)) echo implode(" | ", $web_email);
            ?>
        </p>

        <p class="text-dark mb-1 small text-uppercase">
            <?php
            $tin_vrn = [];
            if (!empty($c_tin)) $tin_vrn[] = t('TIN:') . " " . caseFormat($c_tin);
            if (!empty($c_vrn)) $tin_vrn[] = t('VRN:') . " " . caseFormat($c_vrn);
            if (!empty($tin_vrn)) echo implode(" | ", $tin_vrn);
            ?>
        </p>

        <div class="mt-3">
            <h2 style="color: #495057; font-weight: 600; text-transform: uppercase; margin: 5px 0; font-size: 16pt; letter-spacing: 2px;"><?= t('Purchase Order List') ?></h2>
            <p style="color: #6c757d; margin: 0; font-size: 10pt;"><?= t('Generated on:') ?> <?= date('F j, Y, g:i a') ?></p>
        </div>
        <div style="border-bottom: 3px solid #0d6efd; margin-top: 10px; margin-bottom: 20px;"></div>
    </div>

    <!-- Breadcrumbs -->
    <nav aria-label="breadcrumb" class="mb-3 d-print-none po-list-sticky-nav">
        <ol class="breadcrumb">
            <li class="breadcrumb-item"><a href="<?= getUrl('dashboard') ?>"><?= t('Dashboard') ?></a></li>
            <li class="breadcrumb-item active"><?= t('Purchase Orders') ?></li>
        </ol>
    </nav>

    <div class="row mb-4">
        <div class="col-12">
            <div class="d-flex flex-wrap justify-content-between align-items-center gap-3">
                <div class="d-print-none flex-grow-1">
                    <h2 class="fw-bold mb-0 fs-4 fs-md-3 text-nowrap"><i class="bi bi-cart-check text-success me-2"></i><?= t('Purchase Orders') ?></h2>
                    <p class="text-muted mb-0 small d-none d-md-block"><?= t('Procurement and stock replenishment management') ?></p>
                </div>
                <div class="d-flex align-items-center gap-2 d-print-none">
                    <a href="<?= getUrl('purchase_order_create') ?>" class="btn btn-primary btn-sm shadow-sm px-3 text-nowrap" style="border-radius: 6px;">
                        <i class="bi bi-plus-circle me-1"></i> <?= t('New Order') ?>
                    </a>
                    
                </div>
            </div>
        </div>
    </div>

    <?php if ($attention): ?>
    <div class="alert border-0 shadow-sm d-flex flex-wrap align-items-center gap-2 mb-4 d-print-none" style="background:#fff9e6; border-left:5px solid #ffc107 !important; border-radius:10px;">
        <i class="bi bi-funnel-fill fs-5 text-warning"></i>
        <div class="flex-grow-1">
            <strong><?= t('Showing only purchase orders that need attention') ?></strong>
            <span class="text-muted small d-block"><?= t('Goods receipt pending — past the expected date, still open, nothing received yet.') ?></span>
        </div>
        <a href="<?= getUrl('purchase_orders') ?>" class="btn btn-sm btn-outline-secondary"><i class="bi bi-x-circle me-1"></i> <?= t('Show all POs') ?></a>
    </div>
    <?php endif; ?>

    <!-- Statistics Cards -->
    <div class="row g-3 mb-4 d-print-none">
        <div class="col-6 col-md-3">
            <div class="card custom-stat-card h-100 border-0 shadow-sm p-2 p-md-3 overflow-hidden">
                <div class="card-body p-0 d-flex align-items-center">
                    <div class="stats-icon flex-shrink-0 d-none d-sm-flex"><i class="bi bi-file-earmark-text"></i></div>
                    <div class="flex-grow-1 overflow-hidden text-center text-sm-start">
                        <h4 class="mb-0 fw-bold text-nowrap" id="stat-total-orders" style="font-size: 1.1rem;">0</h4>
                        <small class="text-uppercase small fw-bold text-muted d-block text-truncate" style="font-size: 0.65rem;"><?= t('Total Orders') ?></small>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-6 col-md-3">
            <div class="card custom-stat-card h-100 border-0 shadow-sm p-2 p-md-3 overflow-hidden">
                <div class="card-body p-0 d-flex align-items-center">
                    <div class="stats-icon flex-shrink-0 d-none d-sm-flex"><i class="bi bi-cash-stack"></i></div>
                    <div class="flex-grow-1 overflow-hidden text-center text-sm-start">
                        <h4 class="mb-0 fw-bold" id="stat-total-amount" style="font-size: 1.1rem; word-break: break-word;"><?= htmlspecialchars(bmsCurrencySymbol()) ?>0.00</h4>
                        <small class="text-uppercase small fw-bold text-muted d-block text-truncate" style="font-size: 0.65rem;"><?= t('Total Value') ?></small>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-6 col-md-3">
            <div class="card custom-stat-card h-100 border-0 shadow-sm p-2 p-md-3 overflow-hidden">
                <div class="card-body p-0 d-flex align-items-center">
                    <div class="stats-icon flex-shrink-0 d-none d-sm-flex"><i class="bi bi-clock-history"></i></div>
                    <div class="flex-grow-1 overflow-hidden text-center text-sm-start">
                        <h4 class="mb-0 fw-bold text-nowrap" id="stat-pending-orders" style="font-size: 1.1rem;">0</h4>
                        <small class="text-uppercase small fw-bold text-muted d-block text-truncate" style="font-size: 0.65rem;"><?= t('Pending') ?></small>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-6 col-md-3">
            <div class="card custom-stat-card h-100 border-0 shadow-sm p-2 p-md-3 overflow-hidden">
                <div class="card-body p-0 d-flex align-items-center">
                    <div class="stats-icon flex-shrink-0 d-none d-sm-flex"><i class="bi bi-check-circle"></i></div>
                    <div class="flex-grow-1 overflow-hidden text-center text-sm-start">
                        <h4 class="mb-0 fw-bold" id="stat-approved-amount" style="font-size: 1.1rem; word-break: break-word;"><?= htmlspecialchars(bmsCurrencySymbol()) ?>0.00</h4>
                        <small class="text-uppercase small fw-bold text-muted d-block text-truncate" style="font-size: 0.65rem;"><?= t('Approved') ?></small>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Filters Card -->
    <div class="card mb-4 border-0 shadow-sm d-print-none">
        <div class="card-header bg-light py-3">
            <h6 class="mb-0 fw-bold"><i class="bi bi-funnel me-2"></i><?= t('Filters & Search') ?></h6>
        </div>
        <div class="card-body">
            <form id="filterForm" class="row g-3">
                <div class="col-md-3">
                    <label class="form-label small fw-bold text-muted text-uppercase"><?= t('Status') ?></label>
                    <select class="form-select select2-static" id="po_filter_status" name="status">
                        <option value="" <?= !$status ? 'selected' : '' ?>><?= t('All Statuses') ?></option>
                        <option value="draft" <?= $status == 'draft' ? 'selected' : '' ?>><?= t('Draft') ?></option>
                        <option value="pending" <?= $status == 'pending' ? 'selected' : '' ?>><?= t('Pending') ?></option>
                        <option value="reviewed" <?= $status == 'reviewed' ? 'selected' : '' ?>><?= t('Reviewed') ?></option>
                        <option value="approved" <?= $status == 'approved' ? 'selected' : '' ?>><?= t('Approved') ?></option>
                        <option value="ordered" <?= $status == 'ordered' ? 'selected' : '' ?>><?= t('Ordered') ?></option>
                        <option value="received" <?= $status == 'received' ? 'selected' : '' ?>><?= t('Received') ?></option>
                        <option value="completed" <?= $status == 'completed' ? 'selected' : '' ?>><?= t('Completed') ?></option>
                    </select>
                </div>
                <div class="col-md-3">
                    <label class="form-label small fw-bold text-muted text-uppercase"><?= t('Supplier') ?></label>
                    <select class="form-select select2-static" id="po_filter_supplier" name="supplier">
                        <option value=""><?= t('All Suppliers') ?></option>
                        <?php foreach ($suppliers as $s): ?>
                            <option value="<?= $s['supplier_id'] ?>" <?= $supplier_id == $s['supplier_id'] ? 'selected' : '' ?>><?= htmlspecialchars($s['supplier_name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label small fw-bold text-muted text-uppercase"><?= t('From') ?></label>
                    <input type="date" class="form-control" name="date_from">
                </div>
                <div class="col-md-2">
                    <label class="form-label small fw-bold text-muted text-uppercase"><?= t('To') ?></label>
                    <input type="date" class="form-control" name="date_to">
                </div>
                <div class="col-12 d-flex justify-content-end gap-2 mt-3">
                    <button type="submit" class="btn btn-primary px-4">
                        <i class="bi bi-filter me-1"></i> <?= t('Apply Filter') ?>
                    </button>
                    <button type="button" class="btn btn-outline-secondary px-4" onclick="clearFilters()">
                        <i class="bi bi-arrow-counterclockwise me-1"></i> <?= t('Clear') ?>
                    </button>
                </div>
            </form>
        </div>
    </div>

    <!-- Actions Bar -->
    <div class="mb-3 d-print-none text-start">
        <span class="badge bg-white text-dark border border-light-subtle px-3 py-2 fs-6 rounded-2 shadow-sm">
            <i class="bi bi-cart-check-fill text-success me-1"></i> <?= t('Purchase Order Records') ?>
        </span>
    </div>

    <div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-4 d-print-none">
        <div class="d-flex flex-wrap align-items-center gap-2 flex-grow-1">
            <div class="d-flex flex-nowrap shadow-sm bg-white" style="border: 1px solid #dee2e6; border-radius: 8px; overflow: hidden;">
                <button type="button" class="btn btn-white btn-sm fw-medium px-3 border-0" onclick="copyTable()" style="background: #fff; height: 38px;">
                    <i class="bi bi-clipboard text-info me-1"></i> <?= t('Copy') ?>
                </button>
                <div style="width: 1px; background: #eee; height: 38px;"></div>
                <button type="button" class="btn btn-white btn-sm fw-medium px-3 border-0" onclick="exportOrders()" style="background: #fff; height: 38px;">
                    <i class="bi bi-file-earmark-spreadsheet text-success me-1"></i> <?= t('Excel') ?>
                </button>
                <div style="width: 1px; background: #eee; height: 38px;"></div>
                <button type="button" class="btn btn-white btn-sm fw-medium px-3 border-0" onclick="printList()" style="background: #fff; height: 38px;">
                    <i class="bi bi-printer text-primary me-1"></i> <?= t('Print') ?>
                </button>
            </div>

            <div class="d-flex align-items-center bg-white shadow-sm px-2 py-1" style="border: 1px solid #dee2e6; border-radius: 8px; height: 38px;">
                <span class="small text-muted me-2 text-nowrap"><i class="bi bi-list-ol"></i> <?= t('Show:') ?></span>
                <select class="form-select form-select-sm border-0 fw-bold p-0" id="filter_limit" style="width: 45px; background: transparent;" onchange="$('#purchaseOrdersTable').DataTable().page.len(this.value).draw();">
                    <option value="10" selected>10</option>
                    <option value="25">25</option>
                    <option value="50">50</option>
                    <option value="100">100</option>
                </select>
            </div>
        </div>
    </div>

    <!-- Views Container -->
    <div id="tableView" class="view-section">
        <!-- Table Card -->
        <div class="card border-0 shadow-sm print-flow-card">
            <div class="card-header bg-white border-bottom d-flex align-items-center py-2 px-3 d-print-none">
                <span class="fw-bold text-muted small"><?= t('Purchase Order Records') ?></span>
                <div class="btn-group shadow-sm ms-auto d-none d-md-flex" role="group">
                    <button type="button" class="btn btn-primary btn-sm text-white" id="btn-table-view" onclick="toggleView('table')" title="<?= t('Table View') ?>">
                        <i class="bi bi-table"></i>
                    </button>
                    <button type="button" class="btn btn-light btn-sm border" id="btn-card-view" onclick="toggleView('card')" title="<?= t('Card View') ?>">
                        <i class="bi bi-grid-3x3-gap"></i>
                    </button>
                </div>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0" id="purchaseOrdersTable" data-print-band="always" style="width: 100%;">
                        <thead class="bg-light text-uppercase small fw-bold">
                            <tr>
                                <th style="width:50px;" class="ps-4"><?= t('S/NO') ?></th>
                                <th class="ps-4"><?= t('Order #') ?></th>
                                <th><?= t('Supplier') ?></th>
                                <?php if ($enable_projects): ?><th><?= t('Project') ?></th><?php endif; ?>
                                <th><?= t('Order Date') ?></th>
                                <th class="text-end"><?= t('Total Amount') ?></th>
                                <th><?= t('Status') ?></th>
                                <th class="text-end pe-4 d-print-none"><?= t('Actions') ?></th>
                            </tr>
                        </thead>
                        <tbody class="border-top-0">
                            <!-- DataTables content -->
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>

    <!-- Card View Container (Hidden by default) -->
    <div id="cardView" class="view-section d-none">
        <div class="row g-3" id="purchaseOrdersCards">
            <!-- Cards will be rendered here by JS -->
        </div>
    </div>
</div> <!-- dashboard end -->

<script>
// Three-approval capability flags (mirrored from PHP)
const PO_CAN_REVIEW  = <?= $po_can_review  ? 'true' : 'false' ?>;
const PO_CAN_APPROVE = <?= $po_can_approve ? 'true' : 'false' ?>;
const PO_IS_ADMIN    = <?= $po_is_admin    ? 'true' : 'false' ?>;

// Pre-translated strings used inside JS template literals below.
const PO_I18N = {
    viewDetails:       <?= json_encode(t('View Details')) ?>,
    markReviewed:      <?= json_encode(t('Mark Reviewed')) ?>,
    approveOrder:      <?= json_encode(t('Approve Order')) ?>,
    editOrder:         <?= json_encode(t('Edit Order')) ?>,
    printOrder:        <?= json_encode(t('Print Order')) ?>,
    chooseTemplate:    <?= json_encode(t('Choose a different template')) ?>,
    navyTemplate:      <?= json_encode(t('Navy Template')) ?>,
    corporateTemplate: <?= json_encode(t('Corporate Template')) ?>,
    bandedTemplate:    <?= json_encode(t('Banded Template')) ?>,
    addDeliveryNote:   <?= json_encode(t('Add Delivery Note')) ?>,
    cancelOrder:       <?= json_encode(t('Cancel Order')) ?>,
    date:              <?= json_encode(t('Date:')) ?>,
    total:             <?= json_encode(t('Total:')) ?>,
    project:           <?= json_encode(t('Project:')) ?>,
    view:              <?= json_encode(t('View')) ?>,
    approve:           <?= json_encode(t('Approve')) ?>,
    edit:              <?= json_encode(t('Edit')) ?>,
    print:             <?= json_encode(t('Print')) ?>,
    delete:            <?= json_encode(t('Delete')) ?>
};

$(document).ready(function() {
    // Log page view
    logReportAction('Viewed Purchase Orders List', 'User viewed the purchase orders management list');

    const table = $('#purchaseOrdersTable').DataTable({
        dom: 'rtip',
        serverSide: false, // Set to true if dataset grows very large
        ajax: {
            url: '<?= getUrl('api/get_purchase_orders') ?>',
            data: function(d) {
                d.status = $('select[name="status"]').val();
                d.supplier = $('select[name="supplier"]').val();
                d.date_from = $('input[name="date_from"]').val();
                d.date_to = $('input[name="date_to"]').val();
                d.attention = <?= $attention ? 1 : 0 ?>;
            },
            dataSrc: function(json) {
                if (json.stats) {
                    $('#stat-total-orders').text(json.stats.total_orders);
                    $('#stat-total-amount').text(formatCurrency(json.stats.total_amount));
                    $('#stat-pending-orders').text(json.stats.pending_count);
                    $('#stat-approved-amount').text(formatCurrency(json.stats.approved_amount || 0));
                }
                return json.data;
            }
        },
        columns: [
            BMSSerial.column({ width: '50px', className: 'ps-4 text-center text-muted small fw-bold' }),
            { 
                data: 'order_number',
                className: 'ps-4',
                render: (data, t, row) => `<span class="fw-bold text-dark custom-code">${data}</span>`
            },
            { data: 'supplier_name' },
            <?php if ($enable_projects): ?>
            { 
                data: 'project_name',
                defaultContent: '-',
                render: (data) => data ? `<span class="badge bg-info bg-opacity-10 text-info border border-info border-opacity-25">${data}</span>` : '-'
            },
            <?php endif; ?>
            { data: 'order_date' },
            { 
                data: 'grand_total',
                className: 'text-end',
                render: (data, t, row) => `<strong>${formatCurrency(data)}</strong> <small class="text-muted">${row.currency}</small>`
            },
            {
                data: 'status',
                render: (data, type, row) => {
                    const ds = row.delivery_status;
                    if (ds === 'complete') {
                        return `<span class="text-success text-uppercase fw-bold" style="font-size:0.85rem;letter-spacing:0.5px;">${<?= tj('COMPLETE') ?>}</span>`;
                    }
                    if (ds === 'partial') {
                        return `<span class="text-warning text-uppercase fw-bold" style="font-size:0.85rem;letter-spacing:0.5px;">${<?= tj('PARTIAL') ?>}</span>`;
                    }
                    const colors = {
                        'draft': 'text-muted',
                        'pending': 'text-warning',
                        'reviewed': 'text-primary',
                        'approved': 'text-info',
                        'ordered': 'text-info',
                        'received': 'text-primary',
                        'partially_received': 'text-primary',
                        'completed': 'text-dark',
                        'cancelled': 'text-danger'
                    };
                    const colorClass = colors[data] || 'text-dark';
                    return `<span class="${colorClass} text-uppercase fw-bold" style="font-size:0.85rem;letter-spacing:0.5px;">${data.replace('_', ' ')}</span>`;
                }
            },
            { 
                data: null,
                className: 'text-end pe-4 d-print-none',
                render: function(data, type, row) {
                    const isDraftPending = (row.status === 'pending' || row.status === 'draft');
                    const isReviewed     = (row.status === 'reviewed');
                    const isApproved     = (row.status === 'approved');
                    const canEditNow     = !isApproved || PO_IS_ADMIN;

                    return `
                        <div class="dropdown">
                            <button class="btn btn-sm btn-outline-primary dropdown-toggle" type="button" data-bs-toggle="dropdown">
                                <i class="bi bi-gear"></i>
                            </button>
                            <ul class="dropdown-menu dropdown-menu-end shadow-sm">
                                <li><a class="dropdown-item py-2" href="<?= getUrl('purchase_order_details') ?>?id=${row.purchase_order_id}" onclick="logReportAction('Viewed Purchase Order Details Link', 'User clicked to view details for PO #${row.order_number}')"><i class="bi bi-eye text-primary me-2"></i> ${PO_I18N.viewDetails}</a></li>
                                ${(isDraftPending && PO_CAN_REVIEW) ? `<li><a class="dropdown-item py-2 text-primary fw-bold" href="#" onclick="reviewOrder(${row.purchase_order_id}, '${row.order_number}')"><i class="bi bi-check2 me-2"></i> ${PO_I18N.markReviewed}</a></li>` : ''}
                                ${(isReviewed && PO_CAN_APPROVE) ? `<li><a class="dropdown-item py-2 text-success fw-bold" href="#" onclick="approveOrder(${row.purchase_order_id}, '${row.order_number}')"><i class="bi bi-check-circle me-2"></i> ${PO_I18N.approveOrder}</a></li>` : ''}
                                ${canEditNow ? `<li><a class="dropdown-item py-2" href="<?= getUrl('purchase_order_create') ?>?edit=${row.purchase_order_id}" onclick="logReportAction('Initiated Purchase Order Edit', 'User clicked edit for PO #${row.order_number}')"><i class="bi bi-pencil text-info me-2"></i> ${PO_I18N.editOrder}</a></li>` : ''}
                                <li>
                                    <div class="d-flex align-items-center dropdown-item py-0 pe-1">
                                        <a class="flex-grow-1 py-2 text-decoration-none text-dark" href="#" onclick="printOrder(${row.purchase_order_id}, '${row.order_number}'); return false;"><i class="bi bi-printer text-dark me-2"></i> ${PO_I18N.printOrder}</a>
                                        <button type="button" class="btn btn-sm border-0 p-1 text-muted" title="${PO_I18N.chooseTemplate}" onclick="event.stopPropagation(); $('#poTplSub${row.purchase_order_id}').toggleClass('d-none'); $(this).find('i').toggleClass('bi-chevron-down bi-chevron-up');">
                                            <i class="bi bi-chevron-down"></i>
                                        </button>
                                    </div>
                                    <ul class="list-unstyled ms-4 mb-1 d-none" id="poTplSub${row.purchase_order_id}">
                                        <li><a class="dropdown-item py-1 small text-muted" href="#" onclick="printOrder(${row.purchase_order_id}, '${row.order_number}', 'navy'); return false;"><i class="bi bi-file-earmark-text me-2"></i> ${PO_I18N.navyTemplate}</a></li>
                                        <li><a class="dropdown-item py-1 small text-muted" href="#" onclick="printOrder(${row.purchase_order_id}, '${row.order_number}', 'corporate'); return false;"><i class="bi bi-file-earmark-text me-2"></i> ${PO_I18N.corporateTemplate}</a></li>
                                        <li><a class="dropdown-item py-1 small text-muted" href="#" onclick="printOrder(${row.purchase_order_id}, '${row.order_number}', 'banded'); return false;"><i class="bi bi-file-earmark-text me-2"></i> ${PO_I18N.bandedTemplate}</a></li>
                                    </ul>
                                </li>
                                ${(isApproved && row.delivery_status !== 'complete') ? `<li><a class="dropdown-item py-2 text-info" href="<?= getUrl('dn_create') ?>?po_id=${row.purchase_order_id}"><i class="bi bi-truck me-2"></i> ${PO_I18N.addDeliveryNote}</a></li>` : ''}
                                ${canEditNow ? `<li><hr class="dropdown-divider opacity-50"></li><li><a class="dropdown-item py-2 text-danger" href="#" onclick="cancelOrder(${row.purchase_order_id})"><i class="bi bi-trash me-2"></i> ${PO_I18N.cancelOrder}</a></li>` : ''}
                            </ul>
                        </div>
                    `;
                }
            }
        ],
        // Same rows as before (the API's newest-first list, reversed = oldest first),
        // now numbered 1..N by Order Date instead of counting down on S/No.
        order: [[<?= $enable_projects ? 4 : 3 ?>, 'asc']],
        drawCallback: function(settings) {
            const api = this.api();
            const data = api.rows({ page: 'current' }).data();
            const cardContainer = $('#purchaseOrdersCards');
            cardContainer.empty();
            
            data.each(function(row) {
                const statusColors = {
                    'draft': 'bg-secondary',
                    'pending': 'bg-warning',
                    'reviewed': 'bg-primary',
                    'approved': 'bg-info',
                    'ordered': 'bg-info',
                    'received': 'bg-primary',
                    'partially_received': 'bg-primary',
                    'completed': 'bg-success',
                    'cancelled': 'bg-danger'
                };
                const ds = row.delivery_status;
                const statusColor = ds === 'complete' ? 'bg-success' : (ds === 'partial' ? 'bg-warning' : (statusColors[row.status] || 'bg-dark'));
                const statusLabel = ds === 'complete' ? <?= tj('COMPLETE') ?> : (ds === 'partial' ? <?= tj('PARTIAL') ?> : row.status.replace('_', ' '));

                const card = `
                    <div class="col-12 col-md-6 col-lg-4">
                        <div class="card h-100 shadow-sm border-light">
                            <div class="card-body">
                                <div class="d-flex justify-content-between align-items-start mb-3">
                                    <div>
                                        <span class="custom-code small mb-2 d-inline-block">${row.order_number}</span>
                                        <h6 class="fw-bold mb-0">${row.supplier_name}</h6>
                                    </div>
                                    <span class="badge ${statusColor} text-uppercase small">${statusLabel}</span>
                                </div>
                                <div class="mb-3">
                                    <div class="d-flex justify-content-between small mb-1">
                                        <span class="text-muted">${PO_I18N.date}</span>
                                        <span class="fw-medium">${row.order_date}</span>
                                    </div>
                                    <div class="d-flex justify-content-between small mb-1">
                                        <span class="text-muted">${PO_I18N.total}</span>
                                        <span class="fw-bold text-dark">${formatCurrency(row.grand_total)} ${row.currency}</span>
                                    </div>
                                    <?php if ($enable_projects): ?>
                                    <div class="d-flex justify-content-between small">
                                        <span class="text-muted">${PO_I18N.project}</span>
                                        <span class="text-info">${row.project_name || '-'}</span>
                                    </div>
                                    <?php endif; ?>
                                </div>
                                <div style="display:flex;flex-wrap:nowrap;gap:4px;padding-top:0.65rem;border-top:1px solid #dee2e6;margin-top:0.5rem;background:#fff;">
                                    <a class="btn btn-sm btn-outline-primary" href="<?= getUrl('purchase_order_details') ?>?id=${row.purchase_order_id}" title="${PO_I18N.view}" style="flex:1;min-width:0;padding:3px 4px;font-size:0.72rem;"><i class="bi bi-eye"></i></a>
                                    ${((row.status === 'pending' || row.status === 'draft') && PO_CAN_REVIEW) ? `<button class="btn btn-sm btn-outline-primary" onclick="reviewOrder(${row.purchase_order_id}, '${row.order_number}')" title="${PO_I18N.markReviewed}" style="flex:1;min-width:0;padding:3px 4px;font-size:0.72rem;"><i class="bi bi-check2"></i></button>` : ''}
                                    ${(row.status === 'reviewed' && PO_CAN_APPROVE) ? `<button class="btn btn-sm btn-outline-success" onclick="approveOrder(${row.purchase_order_id}, '${row.order_number}')" title="${PO_I18N.approve}" style="flex:1;min-width:0;padding:3px 4px;font-size:0.72rem;"><i class="bi bi-check-circle"></i></button>` : ''}
                                    ${(row.status !== 'approved' || PO_IS_ADMIN) ? `<a class="btn btn-sm btn-outline-warning" href="<?= getUrl('purchase_order_create') ?>?edit=${row.purchase_order_id}" title="${PO_I18N.edit}" style="flex:1;min-width:0;padding:3px 4px;font-size:0.72rem;"><i class="bi bi-pencil"></i></a>` : ''}
                                    <button class="btn btn-sm btn-outline-dark" onclick="printOrder(${row.purchase_order_id}, '${row.order_number}')" title="${PO_I18N.print}" style="flex:1;min-width:0;padding:3px 4px;font-size:0.72rem;"><i class="bi bi-printer"></i></button>
                                    ${(row.status === 'approved' && row.delivery_status !== 'complete') ? `<a class="btn btn-sm btn-outline-info" href="<?= getUrl('dn_create') ?>?po_id=${row.purchase_order_id}" title="${PO_I18N.addDeliveryNote}" style="flex:1;min-width:0;padding:3px 4px;font-size:0.72rem;"><i class="bi bi-truck"></i></a>` : ''}
                                    ${(row.status !== 'approved' || PO_IS_ADMIN) ? `<button class="btn btn-sm btn-outline-danger" onclick="cancelOrder(${row.purchase_order_id})" title="${PO_I18N.delete}" style="flex:1;min-width:0;padding:3px 4px;font-size:0.72rem;"><i class="bi bi-trash"></i></button>` : ''}
                                </div>
                            </div>
                        </div>
                    </div>
                `;
                cardContainer.append(card);
            });
        }
    });

    $('#filterForm').on('submit', function(e) {
        e.preventDefault();
        table.ajax.reload();
    });

    // Desktop always opens as table view; mobile always opens as card view
    const view = (window.innerWidth < 768) ? 'card' : 'table';
    toggleView(view);

    // Init Select2 on filter dropdowns
    $('.select2-static').each(function() {
        if ($(this).data('select2')) return;
        $(this).select2({
            theme: 'bootstrap-5',
            placeholder: $(this).find('option:first').text(),
            allowClear: true,
            width: '100%'
        });
    });
});

function toggleView(viewType) {
    const tableView = $('#tableView');
    const cardView = $('#cardView');

    if (viewType === 'table') {
        tableView.removeClass('d-none');
        cardView.addClass('d-none');
        $('#btn-table-view').addClass('btn-primary text-white').removeClass('btn-light');
        $('#btn-card-view').removeClass('btn-primary text-white').addClass('btn-light');
    } else {
        tableView.addClass('d-none');
        cardView.removeClass('d-none');
        $('#btn-card-view').addClass('btn-primary text-white').removeClass('btn-light');
        $('#btn-table-view').removeClass('btn-primary text-white').addClass('btn-light');
    }
}

function formatCurrency(v) {
    return new Intl.NumberFormat('en-TZ', { style: 'decimal', minimumFractionDigits: 2 }).format(v);
}

// Per-page local convention: a tiny numbered-placeholder formatter so a
// translated sentence stays ONE coherent unit instead of being concatenated
// from English word-order fragments.
function tFormat(str, ...args) {
    return str.replace(/\{(\d+)\}/g, (m, i) => (args[i] !== undefined ? args[i] : m));
}

function clearFilters() {
    $('#filterForm')[0].reset();
    $('.select2-static').trigger('change');
    $('#purchaseOrdersTable').DataTable().ajax.reload();
}

function printList() {
    logReportAction('Printed Purchase Orders List', 'User printed the purchase orders list');
    const oldTitle = document.title;
    document.title = "";
    window.print();
    document.title = oldTitle;
}

const PO_PRINT_TEMPLATES = {
    standard:  '<?= getUrl('print_purchase_order') ?>',
    navy:      '<?= getUrl('print_purchase_order_navy') ?>',
    corporate: '<?= getUrl('print_purchase_order_corporate') ?>',
    banded:    '<?= getUrl('print_purchase_order_banded') ?>'
};
function printOrder(id, orderNumber, template) {
    logReportAction('Printed Purchase Order', 'User printed purchase order #' + orderNumber + ' (template: ' + (template || 'standard') + ')');
    const base = PO_PRINT_TEMPLATES[template] || PO_PRINT_TEMPLATES.standard;
    window.open(base + '?id=' + id, '_blank');
}

function copyTable() {
    const table = document.getElementById('purchaseOrdersTable');
    const range = document.createRange();
    range.selectNode(table);
    window.getSelection().removeAllRanges();
    window.getSelection().addRange(range);
    document.execCommand('copy');
    window.getSelection().removeAllRanges();
    logReportAction('Copied Purchase Orders List', 'User copied purchase orders list to clipboard');
    Swal.fire({ icon: 'success', title: <?= json_encode(t('Copied!')) ?>, text: <?= json_encode(t('Table data copied to clipboard')) ?>, timer: 1000, showConfirmButton: false });
}

function exportOrders() {
    const table = document.getElementById('purchaseOrdersTable');
    const rows = Array.from(table.querySelectorAll('tr'));
    const csvContent = rows.map(row => {
        const cols = Array.from(row.querySelectorAll('th, td')).slice(0, -1); // Exclude actions
        return cols.map(col => `"${col.innerText.replace(/"/g, '""')}"`).join(',');
    }).join('\n');

    const blob = new Blob([csvContent], { type: 'text/csv;charset=utf-8;' });
    const link = document.createElement('a');
    link.href = URL.createObjectURL(blob);
    link.setAttribute('download', 'PurchaseOrders.csv');
    document.body.appendChild(link);
    logReportAction('Exported Purchase Orders Excel', 'User exported purchase orders list to Excel/CSV');
    link.click();
    document.body.removeChild(link);
}

function cancelOrder(id) {
    Swal.fire({
        title: <?= json_encode(t('Cancel Order?')) ?>,
        text: <?= json_encode(t("This will permanently delete the order. You won't be able to revert this!")) ?>,
        icon: 'warning',
        showCancelButton: true,
        confirmButtonColor: '#d33',
        cancelButtonColor: '#6c757d',
        confirmButtonText: <?= json_encode(t('Yes, delete it!')) ?>,
        cancelButtonText: <?= json_encode(t('No, keep it')) ?>
    }).then((result) => {
        if (result.isConfirmed) {
            $.ajax({
                url: '<?= getUrl('api/delete_purchase_order') ?>',
                type: 'POST',
                data: { order_id: id },
                dataType: 'json',
                success: function(response) {
                    if (response.success) {
                        logReportAction('Deleted Purchase Order', 'User deleted purchase order #' + id);
                        Swal.fire({
                            icon: 'success',
                            title: <?= json_encode(t('Deleted!')) ?>,
                            text: <?= json_encode(t('The purchase order has been deleted.')) ?>,
                            timer: 2000,
                            showConfirmButton: false
                        });
                        $('#purchaseOrdersTable').DataTable().ajax.reload();
                    } else {
                        Swal.fire({
                            icon: 'error',
                            title: <?= json_encode(t('Error')) ?>,
                            text: response.message || <?= json_encode(t('Failed to delete order')) ?>
                        });
                    }
                },
                error: function() {
                    Swal.fire({
                        icon: 'error',
                        title: <?= json_encode(t('Error')) ?>,
                        text: <?= json_encode(t('Communication error. Please try again.')) ?>
                    });
                }
            });
        }
    });
}

function reviewOrder(id, orderNumber) {
    Swal.fire({
        title: <?= json_encode(t('Mark as Reviewed?')) ?>,
        text: tFormat(<?= json_encode(t('PO #{0} will move to "Reviewed" and become approvable.')) ?>, orderNumber),
        icon: 'question',
        showCancelButton: true,
        confirmButtonColor: '#0d6efd',
        cancelButtonColor: '#6c757d',
        confirmButtonText: <?= json_encode(t('Yes, mark reviewed')) ?>,
        cancelButtonText: <?= json_encode(t('Cancel')) ?>
    }).then((result) => {
        if (!result.isConfirmed) return;
        $.ajax({
            url: '<?= buildUrl('api/account/review_purchase_order.php') ?>',
            type: 'POST',
            data: { purchase_order_id: id },
            dataType: 'json',
            success: function(response) {
                if (response.success) {
                    logReportAction('Reviewed Purchase Order', 'User marked purchase order #' + orderNumber + ' as reviewed');
                    Swal.fire({ icon: 'success', title: <?= json_encode(t('Reviewed!')) ?>, text: response.message, timer: 1800, showConfirmButton: false });
                    $('#purchaseOrdersTable').DataTable().ajax.reload();
                } else {
                    Swal.fire({ icon: 'error', title: <?= json_encode(t('Error')) ?>, text: response.message || <?= json_encode(t('Failed to mark reviewed')) ?> });
                }
            },
            error: function() { Swal.fire({ icon: 'error', title: <?= json_encode(t('Error')) ?>, text: <?= json_encode(t('Communication error. Please try again.')) ?> }); }
        });
    });
}

function approveOrder(id, orderNumber) {
    Swal.fire({
        title: <?= json_encode(t('Approve Order?')) ?>,
        text: tFormat(<?= json_encode(t('Are you sure you want to approve PO #{0}?')) ?>, orderNumber),
        icon: 'question',
        showCancelButton: true,
        confirmButtonColor: '#198754',
        cancelButtonColor: '#6c757d',
        confirmButtonText: <?= json_encode(t('Yes, approve it!')) ?>,
        cancelButtonText: <?= json_encode(t('Cancel')) ?>
    }).then((result) => {
        if (result.isConfirmed) {
            $.ajax({
                url: '<?= buildUrl('api/account/approve_purchase_order.php') ?>',
                type: 'POST',
                data: { purchase_order_id: id },
                dataType: 'json',
                success: function(response) {
                    if (response.success) {
                        logReportAction('Approved Purchase Order', 'User approved purchase order #' + orderNumber);
                        Swal.fire({
                            icon: 'success',
                            title: <?= json_encode(t('Approved!')) ?>,
                            text: <?= json_encode(t('Purchase order has been approved.')) ?>,
                            timer: 2000,
                            showConfirmButton: false
                        });
                        $('#purchaseOrdersTable').DataTable().ajax.reload();
                    } else {
                        Swal.fire({ icon: 'error', title: <?= json_encode(t('Error')) ?>, text: response.message || <?= json_encode(t('Failed to approve order')) ?> });
                    }
                },
                error: function() {
                    Swal.fire({ icon: 'error', title: <?= json_encode(t('Error')) ?>, text: <?= json_encode(t('Communication error. Please try again.')) ?> });
                }
            });
        }
    });
}
</script>

<style>
.custom-stat-card {
    background-color: #d1e7dd !important;
    border-color: #badbcc !important;
    transition: transform 0.2s;
    border-radius: 12px;
}
.custom-stat-card:hover { transform: translateY(-3px); }
.custom-stat-card h4, 
.custom-stat-card small,
.custom-stat-card i {
    color: #0f5132 !important;
    font-weight: 600;
}
.bg-orange { background-color: #fd7e14 !important; }
.text-orange { color: #fd7e14 !important; }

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

.bg-success-soft { background-color: rgba(25, 135, 84, 0.1) !important; }
.custom-code {
    color: #0f5132 !important;
    background-color: #d1e7dd !important;
    padding: 2px 6px;
    border-radius: 6px;
    font-weight: bold;
}

.table thead th {
    background-color: #f8fafc !important;
    border-bottom: 2px solid #e2e8f0;
    padding: 0.75rem 0.5rem;
    color: #475569;
    font-size: 0.85rem;
}

.table td {
    padding: 0.6rem 0.5rem !important;
    font-size: 0.82rem;
}

.purchase-orders-dashboard {
    width: 100% !important;
    max-width: 100% !important;
    overflow-x: hidden !important;
    padding-left: 20px !important;
    padding-right: 20px !important;
}

@media (max-width: 576px) {
    .purchase-orders-dashboard {
        padding-left: 10px !important;
        padding-right: 10px !important;
    }
}

@media (max-width: 767px) {
    .po-list-sticky-nav {
        position: sticky;
        top: 0;
        z-index: 1020;
        background: #fff;
        padding: 6px 0;
    }
}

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

@media print {
    body { background: white !important; padding: 0 !important; padding-top: 0 !important; }
    .purchase-orders-dashboard { background: white !important; padding: 0 !important; }
    .custom-stat-card {
        box-shadow: none !important;
        border: 1px solid #d1e7dd !important;
        background-color: #f8fafc !important;
    }
    .custom-stat-card h4, .custom-stat-card small { color: #000 !important; }
    .table-responsive { overflow: visible !important; }
    th, td { border: 1px solid #dee2e6 !important; }
    th { background-color: #f8f9fa !important; -webkit-print-color-adjust: exact; }
    .d-print-none { display: none !important; }
    .dataTables_length, .dataTables_info, .dataTables_paginate { display: none !important; }

    /* Force Table View on Print */
    #tableView { display: block !important; }
    #cardView { display: none !important; }

    /* First page was showing no data — same shared-rule cause fixed across
       every list/report page: the global responsive.css rule
       `.card { page-break-inside: avoid }` applies to every .card on every
       printed page. This page's table card can grow tall with many
       purchase orders, so "never break inside it" pushed the whole card to
       page 2, leaving page 1 with just the header/stats. */
    .print-flow-card {
        page-break-inside: auto !important;
        break-inside: auto !important;
    }

    /* Large font size + headers not fitting ("SUPPLIER" -> "SUPPLIE"/"R"):
       no table-layout/column sizing existed for print at all, so the table
       inherited the full body font-size. Same recipe already proven on
       invoices.php/suppliers.php/services.php: table-layout:fixed with a
       compact font (matching print-customers.php's density) + explicit
       per-column percentages, flexible in both Portrait and Landscape since
       they're plain percentages, not fixed pixels. */
    #purchaseOrdersTable {
        table-layout: fixed !important;
        width: 100% !important;
        font-size: 8pt !important;
        border-collapse: collapse !important;
    }
    #purchaseOrdersTable th, #purchaseOrdersTable td {
        padding: 5px 6px !important;
        white-space: normal !important;
        word-wrap: break-word !important;
        vertical-align: middle !important;
    }
    #purchaseOrdersTable thead th {
        font-size: 7pt !important;
        line-height: 1.15 !important;
        padding: 4px 3px !important;
    }
    /* Printed columns (Actions excluded via d-print-none): S/NO, Order #,
       Supplier, [Project], Order Date, Total Amount, Status. */
    <?php if ($enable_projects): ?>
    #purchaseOrdersTable th:nth-child(1), #purchaseOrdersTable td:nth-child(1) { width: 5%  !important; }
    #purchaseOrdersTable th:nth-child(2), #purchaseOrdersTable td:nth-child(2) { width: 13% !important; }
    #purchaseOrdersTable th:nth-child(3), #purchaseOrdersTable td:nth-child(3) { width: 24% !important; }
    #purchaseOrdersTable th:nth-child(4), #purchaseOrdersTable td:nth-child(4) { width: 13% !important; }
    #purchaseOrdersTable th:nth-child(5), #purchaseOrdersTable td:nth-child(5) { width: 11% !important; }
    #purchaseOrdersTable th:nth-child(6), #purchaseOrdersTable td:nth-child(6) { width: 20% !important; }
    #purchaseOrdersTable th:nth-child(7), #purchaseOrdersTable td:nth-child(7) { width: 14% !important; }
    <?php else: ?>
    #purchaseOrdersTable th:nth-child(1), #purchaseOrdersTable td:nth-child(1) { width: 5%  !important; }
    #purchaseOrdersTable th:nth-child(2), #purchaseOrdersTable td:nth-child(2) { width: 14% !important; }
    #purchaseOrdersTable th:nth-child(3), #purchaseOrdersTable td:nth-child(3) { width: 28% !important; }
    #purchaseOrdersTable th:nth-child(4), #purchaseOrdersTable td:nth-child(4) { width: 12% !important; }
    #purchaseOrdersTable th:nth-child(5), #purchaseOrdersTable td:nth-child(5) { width: 23% !important; }
    #purchaseOrdersTable th:nth-child(6), #purchaseOrdersTable td:nth-child(6) { width: 18% !important; }
    <?php endif; ?>

    /* Money and short text — never needs to wrap, unlike Supplier/Project. */
    #purchaseOrdersTable td.text-end,
    #purchaseOrdersTable td:nth-child(1) {
        white-space: nowrap !important;
    }
    #purchaseOrdersTable .badge {
        white-space: normal !important;
        word-break: break-word !important;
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

<?php includeFooter(); ?>

