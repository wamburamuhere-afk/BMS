<?php
// File: invoice_create.php
// scope-audit: skip — create form only; no existing record data loaded; save API enforces scope on the chosen project/SO
require_once __DIR__ . '/../../../roots.php';
// Enforce permission (must be before includeHeader to allow redirects)
autoEnforcePermission('invoices');

includeHeader();

// Get parameters
$customer_id = isset($_GET['customer']) ? intval($_GET['customer']) : 0;
$order_id    = isset($_GET['order'])    ? intval($_GET['order'])    : 0;
$project_id  = isset($_GET['project']) ? intval($_GET['project'])  : 0;
$ipc_id      = isset($_GET['ipc_id'])  ? intval($_GET['ipc_id'])   : 0;
$delivery_id = isset($_GET['delivery']) ? intval($_GET['delivery']) : 0;

// Fetch IPC prefill data if coming from an approved IPC
$ipc_prefill = null;
if ($ipc_id > 0) {
    try {
        $stmt = $pdo->prepare("SELECT ipc_id, ipc_number, items_json, notes, ipc_date FROM interim_payment_certificates WHERE ipc_id = ? AND status = 'Approved'");
        $stmt->execute([$ipc_id]);
        $ipc_prefill = $stmt->fetch(PDO::FETCH_ASSOC);
    } catch (Exception $e) {}
}

// Fetch all approved uninvoiced IPCs for the dropdown
$approved_ipcs = [];
try {
    $ipc_q = "SELECT ipc.ipc_id, ipc.ipc_number, ipc.ipc_date, ipc.net_payable, ipc.project_id,
                     p.project_name, p.customer_id AS proj_customer_id
              FROM interim_payment_certificates ipc
              LEFT JOIN projects p ON ipc.project_id = p.project_id
              WHERE ipc.status = 'Approved' AND (ipc.invoice_id IS NULL OR ipc.invoice_id = 0)
              ORDER BY ipc.ipc_date DESC";
    $approved_ipcs = $pdo->query($ipc_q)->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {}

// Get current user info
$user_id = $_SESSION['user_id'];

// Get customer details if provided
$customer = null;
if ($customer_id > 0) {
    $stmt = $pdo->prepare("SELECT * FROM customers WHERE customer_id = ? AND status != 'inactive'");
    $stmt->execute([$customer_id]);
    $customer = $stmt->fetch(PDO::FETCH_ASSOC);
}

// Get order details if provided
$order = null;
$order_items = [];
if ($order_id > 0) {
    // NOTE: sales_orders PK is sales_order_id (not order_id)
    $stmt = $pdo->prepare("SELECT * FROM sales_orders WHERE sales_order_id = ? AND status IN ('approved', 'processing', 'delivered', 'partially_delivered', 'completed')");
    $stmt->execute([$order_id]);
    $order = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if ($order) {
        require_once ROOT_DIR . '/core/sales_invoicing.php';
        $order_items = soInvoiceableLines($pdo, (int)$order_id);

        if (!$customer && $order['customer_id']) {
            $stmt = $pdo->prepare("SELECT * FROM customers WHERE customer_id = ?");
            $stmt->execute([$order['customer_id']]);
            $customer = $stmt->fetch(PDO::FETCH_ASSOC);
            $customer_id = $customer['customer_id'];
        }
    }
}

// VAT choices for invoice lines — the same BMS standard (0% / 18%) the
// quotation and sales-order forms offer.
$invoice_tax_rates = [];
foreach ($pdo->query("SELECT rate_name, rate_percentage FROM tax_rates WHERE status = 'active' ORDER BY rate_percentage")->fetchAll(PDO::FETCH_ASSOC) as $tr) {
    $pct = (float)$tr['rate_percentage'];
    if (($pct == 0 || $pct == 18) && !isset($invoice_tax_rates[(string)$pct])) {
        $invoice_tax_rates[(string)$pct] = ['rate' => $pct, 'label' => $tr['rate_name']];
    }
}
if (!$invoice_tax_rates) $invoice_tax_rates = ['0' => ['rate' => 0, 'label' => 'No Tax'], '18' => ['rate' => 18, 'label' => 'VAT']];
$invoice_tax_rates = array_values($invoice_tax_rates);

// Get outbound Delivery Note details if provided (DN(Outbound) -> Invoice chain)
$delivery = null;
$delivery_items_prefill = [];
$delivery_lpo_id = 0;
if ($delivery_id > 0) {
    $stmt = $pdo->prepare("SELECT * FROM deliveries WHERE delivery_id = ? AND dn_type = 'outbound' AND status = 'approved'");
    $stmt->execute([$delivery_id]);
    $delivery = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($delivery) {
        $delivery_lpo_id = (int)($delivery['customer_lpo_id'] ?? 0);

        if (!$customer) {
            $resolved_customer_id = 0;
            if (!empty($delivery['customer_id'])) {
                $resolved_customer_id = (int)$delivery['customer_id'];
            } elseif ($delivery_lpo_id) {
                $lstmt = $pdo->prepare("SELECT customer_id FROM customer_lpos WHERE lpo_id = ?");
                $lstmt->execute([$delivery_lpo_id]);
                $resolved_customer_id = (int)$lstmt->fetchColumn();
            }
            if ($resolved_customer_id) {
                $stmt = $pdo->prepare("SELECT * FROM customers WHERE customer_id = ?");
                $stmt->execute([$resolved_customer_id]);
                $customer = $stmt->fetch(PDO::FETCH_ASSOC);
                if ($customer) $customer_id = $customer['customer_id'];
            }
        }

        // Items: delivery_items has no price — source unit_price/tax_rate from
        // the matching customer_lpo_items line (if linked), falling back to
        // products.selling_price.
        $distmt = $pdo->prepare("
            SELECT di.product_id, di.product_name, di.sku, di.quantity_delivered AS quantity, di.unit,
                   COALESCE(loi.unit_price, p.selling_price, 0) AS unit_price,
                   COALESCE(loi.tax_rate, 0) AS tax_rate
            FROM delivery_items di
            LEFT JOIN products p ON di.product_id = p.product_id
            LEFT JOIN customer_lpo_items loi ON loi.lpo_id = ? AND loi.product_id = di.product_id
            WHERE di.delivery_id = ?
        ");
        $distmt->execute([$delivery_lpo_id ?: 0, $delivery_id]);
        $delivery_items_prefill = $distmt->fetchAll(PDO::FETCH_ASSOC);
    }
}

// Customer LPOs for the optional "Customer LPO" reference dropdown — scoped
// by project/warehouse for non-admins (same helper as the real LPO list page,
// api/customer/get_lpos_list.php).
require_once ROOT_DIR . '/core/project_scope.php';
$customer_lpos_for_select = [];
try {
    $_ic_lpo_scope = scopeFilterSqlNullable('project', 'l') . scopeFilterSqlNullable('warehouse', 'l');
    $customer_lpos_for_select = $pdo->query("SELECT lpo_id, lpo_number, customer_id FROM customer_lpos l WHERE status != 'deleted' $_ic_lpo_scope ORDER BY issue_date DESC LIMIT 500")->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {}

// Outbound Delivery Notes for the optional "Delivery Note" reference dropdown — same scoping.
$delivery_notes_for_select = [];
try {
    $_ic_dn_scope = scopeFilterSqlNullable('project', 'd') . scopeFilterSqlNullable('warehouse', 'd');
    $delivery_notes_for_select = $pdo->query("SELECT delivery_id, delivery_number FROM deliveries d WHERE dn_type = 'outbound' AND status = 'approved' $_ic_dn_scope ORDER BY delivery_date DESC LIMIT 500")->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {}

// Scope: assigned project IDs for current user
$_ic_assigned = isAdmin() ? [] : array_values(array_filter(array_map('intval', $_SESSION['scope']['projects'] ?? [])));

// Get customers for dropdown — scoped by project for non-admins
if (isAdmin()) {
    $customers = $pdo->query("SELECT customer_id, customer_name, company_name FROM customers WHERE status = 'active' ORDER BY customer_name")->fetchAll(PDO::FETCH_ASSOC);
} elseif (!empty($_ic_assigned)) {
    $_ic_cph = implode(',', array_fill(0, count($_ic_assigned), '?'));
    $_ic_cstmt = $pdo->prepare("SELECT customer_id, customer_name, company_name FROM customers WHERE status = 'active' AND (project_id IS NULL OR project_id IN ($_ic_cph)) ORDER BY customer_name");
    $_ic_cstmt->execute($_ic_assigned);
    $customers = $_ic_cstmt->fetchAll(PDO::FETCH_ASSOC);
} else {
    $customers = $pdo->query("SELECT customer_id, customer_name, company_name FROM customers WHERE status = 'active' AND project_id IS NULL ORDER BY customer_name")->fetchAll(PDO::FETCH_ASSOC);
}

// Guarantee the customer resolved from the source SO/DN is always selectable.
// customers.project_id is that customer's own "linked project" field — an
// independent, optional setting distinct from the SO/DN's own project — so a
// customer whose SO the user is legitimately viewing can still fail that
// unrelated check and be missing from the list above.
if ($customer && !in_array((int)$customer['customer_id'], array_column($customers, 'customer_id'))) {
    $customers[] = $customer;
    usort($customers, fn($a, $b) => strcasecmp($a['customer_name'] ?? '', $b['customer_name'] ?? ''));
}

// Warehouses for dropdown — scoped by project for non-admins; JS filters further
// by the selected project (project's warehouses only, or unassigned-only if none).
// Required only for non-service (inventory) invoices — see toggleServiceInvoiceMode().
require_once ROOT_DIR . '/core/warehouse_scope.php';
$warehouses = warehousesForSelect($pdo);

// Pre-select the warehouse the source document already committed to — the
// user picked it once (on the SO or DN); don't make them pick it again.
// Still just a default: the dropdown stays fully editable.
$prefill_warehouse_id = 0;
if ($order && !empty($order['warehouse_id'])) {
    $prefill_warehouse_id = (int)$order['warehouse_id'];
} elseif ($delivery && !empty($delivery['warehouse_id'])) {
    $prefill_warehouse_id = (int)$delivery['warehouse_id'];
}

// The source document's warehouse can fall outside this user's explicit
// warehouse grant (Phase 6 scope) even though its project is in scope —
// warehousesForSelect() would then omit it, no <option> ends up "selected",
// and the browser silently falls back to the blank placeholder: the invoice
// saves with no warehouse at all even though one was already committed to.
// Make sure the source warehouse is always offered/selected here.
if ($prefill_warehouse_id > 0 && !in_array($prefill_warehouse_id, array_column($warehouses, 'warehouse_id'))) {
    $stmt = $pdo->prepare("SELECT warehouse_id, warehouse_name, location, IFNULL(project_id, 0) AS project_id FROM warehouses WHERE warehouse_id = ?");
    $stmt->execute([$prefill_warehouse_id]);
    if ($sourceWarehouse = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $warehouses[] = $sourceWarehouse;
    }
}

// Get projects if enabled — $enable_projects reflects BOTH the superadmin's
// platform grant AND the tenant's own "Enable Projects Module" setting; see
// projectsModuleActive() (core/project_scope.php).
$enable_projects = projectsModuleActive() ? 1 : 0;

$projects = [];
if ($enable_projects) {
    try {
        if (isAdmin()) {
            $projects = $pdo->query("SELECT project_id, project_name FROM projects WHERE status = 'active' ORDER BY project_name")->fetchAll(PDO::FETCH_ASSOC);
        } elseif (!empty($_ic_assigned)) {
            $_ic_pph = implode(',', array_fill(0, count($_ic_assigned), '?'));
            $_ic_pstmt = $pdo->prepare("SELECT project_id, project_name FROM projects WHERE status = 'active' AND project_id IN ($_ic_pph) ORDER BY project_name");
            $_ic_pstmt->execute($_ic_assigned);
            $projects = $_ic_pstmt->fetchAll(PDO::FETCH_ASSOC);
        }
    } catch (Exception $e) {}
}

// Get payment terms
$payment_terms = [
    'immediate' => 'Immediate Payment',
    '7_days' => '7 Days',
    '15_days' => '15 Days',
    '30_days' => '30 Days',
    '60_days' => '60 Days',
    '90_days' => '90 Days',
    'cod' => t('Cash on Delivery')
];

// Get currency options
// TZS company: the same 5 currencies as before. Other company: only its own (core/currency.php).
$currencies = bmsDocumentCurrencies();

function generate_invoice_number() {
    return 'INV-' . date('Ymd') . '-' . mt_rand(100, 999);
}
?>

<style>
/* Floating product search */
.product-search-results {
    position: absolute;
    background: white;
    z-index: 10000;
    max-height: 400px;
    overflow-y: auto;
    border-radius: 8px;
    box-shadow: 0 10px 25px rgba(0,0,0,0.1) !important;
}

.product-search-results table thead th {
    position: sticky;
    top: 0;
    background: #f8f9fa;
    z-index: 10;
}

.product-search-results tr {
    cursor: pointer;
    transition: all 0.2s;
}

.product-search-results tr:hover {
    background-color: #e9ecef !important;
}
</style>

<div class="container-fluid mt-4">
    <!-- Breadcrumbs -->
    <nav aria-label="breadcrumb" class="mb-3">
        <ol class="breadcrumb">
            <li class="breadcrumb-item"><a href="<?= getUrl('dashboard') ?>"><?= htmlspecialchars(t('Dashboard')) ?></a></li>
            <li class="breadcrumb-item"><a href="<?= getUrl('invoices') ?>"><?= htmlspecialchars(t('Invoices')) ?></a></li>
            <li class="breadcrumb-item active"><?= htmlspecialchars(t('Create Invoice')) ?></li>
        </ol>
    </nav>

    <!-- Page Header -->
    <div class="row mb-4">
        <div class="col-12">
            <div class="d-flex justify-content-between align-items-center">
                <div>
                    <h2 class="fw-bold"><i class="bi bi-receipt text-primary"></i> <?= htmlspecialchars(t('Create Invoice')) ?></h2>
                    <p class="text-muted mb-0"><?= htmlspecialchars(t('Generate a new customer invoice')) ?></p>
                </div>
                <div class="d-flex gap-2">
                    <a href="<?= getUrl('invoices') ?>" class="btn btn-outline-secondary btn-sm shadow-sm">
                        <i class="bi bi-arrow-left"></i> <?= htmlspecialchars(t('Back to List')) ?>
                    </a>
                </div>
            </div>
        </div>
    </div>

    <?php if ($order): ?>
    <div class="alert alert-info border-0 shadow-sm d-flex align-items-center gap-2 mb-3 py-2">
        <i class="bi bi-link-45deg fs-5"></i>
        <div>
            <?= htmlspecialchars(t('Pre-filling from')) ?> <strong><?= htmlspecialchars(t('Sales Order')) ?> <?= caseFormat($order['order_number']) ?></strong>
            &mdash; <?= caseFormat($order['customer_name'] ?? '') ?>
            <?php if (!empty($order_items)): ?>
            &mdash; <span class="badge bg-primary"><?= count($order_items) ?> <?= t('item(s) loaded') ?></span>
            <?php else: ?>
            &mdash; <span class="badge bg-warning text-dark"><?= htmlspecialchars(t('All items already invoiced')) ?></span>
            <?php endif; ?>
        </div>
        <a href="<?= getUrl('sales_order_view') ?>?id=<?= $order['sales_order_id'] ?>" class="ms-auto btn btn-sm btn-outline-secondary py-0">
            <i class="bi bi-arrow-left me-1"></i><?= htmlspecialchars(t('Back to SO')) ?>
        </a>
    </div>
    <?php endif; ?>

    <?php if ($delivery): ?>
    <div class="alert alert-info border-0 shadow-sm d-flex align-items-center gap-2 mb-3 py-2">
        <i class="bi bi-link-45deg fs-5"></i>
        <div>
            <?= htmlspecialchars(t('Pre-filling from')) ?> <strong><?= htmlspecialchars(t('Delivery Note')) ?> <?= caseFormat($delivery['delivery_number']) ?></strong>
            &mdash; <?= caseFormat($customer['customer_name'] ?? '') ?>
            <?php if (!empty($delivery_items_prefill)): ?>
            &mdash; <span class="badge bg-primary"><?= count($delivery_items_prefill) ?> <?= t('item(s) loaded') ?></span>
            <?php else: ?>
            &mdash; <span class="badge bg-warning text-dark"><?= htmlspecialchars(t('No items on this delivery note')) ?></span>
            <?php endif; ?>
        </div>
        <a href="<?= getUrl('dn_view') ?>?id=<?= $delivery['delivery_id'] ?>" class="ms-auto btn btn-sm btn-outline-secondary py-0">
            <i class="bi bi-arrow-left me-1"></i><?= htmlspecialchars(t('Back to DN')) ?>
        </a>
    </div>
    <?php endif; ?>

    <!-- Main Form -->
    <div class="card shadow-sm border-0">
        <div class="card-header custom-header text-white d-flex justify-content-between align-items-center">
            <h5 class="mb-0"><i class="bi bi-file-text"></i> <?= htmlspecialchars(t('Invoice Details')) ?></h5>
            <div class="form-check form-switch mb-0">
                <input class="form-check-input" type="checkbox" id="is_service_invoice" name="is_service_invoice" onchange="toggleServiceInvoiceMode()">
                <label class="form-check-label fw-bold text-white" for="is_service_invoice">
                    <i class="bi bi-box-seam me-1"></i> <?= htmlspecialchars(t('Service Invoice (Non-Inventory)')) ?>
                </label>
            </div>
        </div>
        <div class="card-body">
            <form id="invoiceForm">
                <!-- Basic Information -->
                <div class="row mb-4">
                    <div class="col-md-4 mb-3">
                        <label class="form-label small fw-bold"><?= htmlspecialchars(t('Invoice #')) ?></label>
                        <input type="text" class="form-control" name="invoice_number" value="<?= generate_invoice_number() ?>" required readonly>
                    </div>
                    <div class="col-md-4 mb-3">
                        <label class="form-label small fw-bold"><?= htmlspecialchars(t('Invoice Date')) ?></label>
                        <input type="date" class="form-control" id="invoice_date" name="invoice_date" value="<?= date('Y-m-d') ?>" required onchange="updateDueDate()">
                    </div>
                    <div class="col-md-4 mb-3">
                        <label class="form-label small fw-bold"><?= htmlspecialchars(t('Due Date')) ?></label>
                        <input type="date" class="form-control" id="due_date" name="due_date" value="<?= date('Y-m-d', strtotime('+30 days')) ?>" required>
                    </div>
                </div>
                
                <!-- Customer Information -->
                <div class="row mb-4">
                    <div class="col-md-4 mb-3">
                        <label class="form-label small fw-bold"><?= htmlspecialchars(t('Customer')) ?> <span class="text-danger">*</span></label>
                        <select class="form-select select2" id="customer_id" name="customer_id" required onchange="loadCustomerInfo()">
                            <option value=""><?= htmlspecialchars(t('Select Customer')) ?></option>
                            <?php foreach ($customers as $cust): ?>
                                <option value="<?= $cust['customer_id'] ?>" <?= ($customer_id > 0 && $cust['customer_id'] == $customer_id) ? 'selected' : '' ?>>
                                    <?= caseFormat($cust['customer_name']) ?> <?= !empty($cust['company_name']) ? '('.caseFormat($cust['company_name']).')' : '' ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    
                    <div class="col-md-4 mb-3" id="order_container">
                        <label class="form-label small fw-bold"><?= htmlspecialchars(t('Sales Order (Optional)')) ?></label>
                        <select class="form-select select2" id="order_id" name="order_id" onchange="loadOrderItems()">
                            <option value=""><?= htmlspecialchars(t('Select Sales Order')) ?></option>
                            <?php if ($order): ?>
                                <option value="<?= $order['sales_order_id'] ?>" selected><?= caseFormat($order['order_number']) ?></option>
                            <?php endif; ?>
                        </select>
                    </div>

                    <?php if ($enable_projects): ?>
                    <div class="col-md-4 mb-3" id="project_container">
                        <label class="form-label small fw-bold"><?= htmlspecialchars(t('Project')) ?></label>
                        <select class="form-select select2" name="project_id" id="project_id">
                            <option value=""><?= htmlspecialchars(t('Select Project')) ?></option>
                            <?php foreach ($projects as $proj): ?>
                                <option value="<?= $proj['project_id'] ?>"
                                    <?= (($order && $order['project_id'] == $proj['project_id']) || ($project_id == $proj['project_id'])) ? 'selected' : '' ?>>
                                    <?= caseFormat($proj['project_name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <?php endif; ?>

                    <div class="col-md-4 mb-3" id="warehouse_container">
                        <label class="form-label small fw-bold"><?= wLabel('Warehouse', 'Shop') ?> <span class="text-danger" id="warehouse_required_mark">*</span></label>
                        <select class="form-select" id="warehouse_id" name="warehouse_id" required>
                            <option value=""><?= wLabel('Select Warehouse', 'Select Shop') ?></option>
                            <?= renderWarehouseOptions($warehouses, $prefill_warehouse_id) ?>
                        </select>
                        <div class="form-text"><?= wLabel('Stock for inventory items is checked against this warehouse. Not needed for Service Invoices.', 'Stock for inventory items is checked against this shop. Not needed for Service Invoices.') ?></div>
                    </div>

                    <?php if (!empty($approved_ipcs)): ?>
                    <div class="col-md-4 mb-3" id="ipc_container">
                        <label class="form-label small fw-bold">IPC <span class="text-muted fw-normal"><?= htmlspecialchars(t('(Approved)')) ?></span></label>
                        <select class="form-select select2" id="ipc_select" name="ipc_id" onchange="loadIpcData(this.value)">
                            <option value=""><?= htmlspecialchars(t('-- Select IPC --')) ?></option>
                            <?php foreach ($approved_ipcs as $ipc): ?>
                                <option value="<?= $ipc['ipc_id'] ?>"
                                    data-project="<?= $ipc['project_id'] ?>"
                                    data-customer="<?= $ipc['proj_customer_id'] ?>"
                                    <?= ($ipc_id > 0 && $ipc['ipc_id'] == $ipc_id) ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($ipc['ipc_number']) ?>
                                    <?php if (!empty($ipc['project_name'])): ?> — <?= htmlspecialchars($ipc['project_name']) ?><?php endif; ?>
                                    (<?= date('d M Y', strtotime($ipc['ipc_date'])) ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <?php endif; ?>

                    <div class="col-md-4 mb-3">
                        <label class="form-label small fw-bold"><?= htmlspecialchars(t('Delivery Note')) ?> <span class="text-muted fw-normal"><?= htmlspecialchars(t('(Optional reference)')) ?></span></label>
                        <select class="form-select select2" id="delivery_id" name="delivery_id">
                            <option value=""><?= htmlspecialchars(t('-- None --')) ?></option>
                            <?php foreach ($delivery_notes_for_select as $d): ?>
                                <option value="<?= $d['delivery_id'] ?>" <?= ($delivery && $delivery['delivery_id'] == $d['delivery_id']) ? 'selected' : '' ?>>
                                    <?= caseFormat($d['delivery_number']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="col-md-4 mb-3">
                        <label class="form-label small fw-bold"><?= htmlspecialchars(t('Customer LPO')) ?> <span class="text-muted fw-normal"><?= htmlspecialchars(t('(Optional reference)')) ?></span></label>
                        <select class="form-select select2" id="customer_lpo_id" name="customer_lpo_id">
                            <option value=""><?= htmlspecialchars(t('-- None --')) ?></option>
                            <?php foreach ($customer_lpos_for_select as $l): ?>
                                <option value="<?= $l['lpo_id'] ?>" <?= ($delivery_lpo_id == $l['lpo_id']) ? 'selected' : '' ?>>
                                    <?= caseFormat($l['lpo_number']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
                
                <!-- Invoice Items -->
                <div class="card border-0 shadow-sm mb-4">
                    <div class="card-header bg-light d-flex justify-content-between align-items-center">
                        <h6 class="mb-0 fw-bold"><?= htmlspecialchars(t('Invoice Items')) ?></h6>                       
                    </div>
                    <div class="card-body p-0">
                        <div class="table-responsive">
                            <table class="table table-hover align-middle mb-0 bms-stack-mobile" id="itemsTable">
                                <thead class="bg-light small fw-bold text-muted">
                                    <tr>
                                        <th width="70%" class="ps-3"><?= htmlspecialchars(t('Product/Item')) ?></th>
                                        <th width="15%" class="inv-col"><?= htmlspecialchars(t('Quantity')) ?></th>
                                        <th width="10%" class="inv-col"><?= htmlspecialchars(t('Unit')) ?></th>
                                        <th width="25%" class="price-col-header"><?= htmlspecialchars(t('Unit Price')) ?></th>
                                        <th width="12%"><?= htmlspecialchars(t('Discount')) ?></th>
                                        <th width="10%" class="inv-col"><?= htmlspecialchars(t('Tax')) ?></th>
                                        <th width="10%" class="text-end item-total-col"><?= htmlspecialchars(t('Total')) ?></th>
                                        <th width="5%" class="text-center"></th>
                                    </tr>
                                </thead>
                                
                                <tbody id="itemsBody">
                                    <!-- Items added via JS -->
                                </tbody>
                                
                            </table>
                             <button type="button" class="btn btn-sm btn-primary" id="addItemBtn" onclick="addItemRow()">
                            <i class="bi bi-plus-circle"></i> <span id="addItemBtnText"><?= htmlspecialchars(t('Add Item')) ?></span>
                        </button>
                        </div>
                    </div>
                </div>

                
                <!-- Summary Section -->
                <div class="row">
                    <div class="col-md-7">
                        <div class="mb-3">
                            <label class="form-label small fw-bold"><?= htmlspecialchars(t('Notes')) ?></label>
                            <textarea class="form-control" name="notes" rows="3" placeholder="<?= htmlspecialchars(t('Additional information...')) ?>"></textarea>
                        </div>
                    </div>
                    <div class="col-md-5">
                        <div class="card bg-light border-0">
                            <div class="card-body">
                                <div class="d-flex justify-content-between mb-2">
                                    <span><?= htmlspecialchars(t('Subtotal:')) ?></span>
                                    <span id="subtotal" class="fw-bold">0.00</span>
                                </div>
                                <div class="d-flex justify-content-between mb-2">
                                    <span><?= htmlspecialchars(t('Discount:')) ?></span>
                                    <span id="discount-total" class="fw-bold text-danger">0.00</span>
                                </div>
                                <div class="d-flex justify-content-between mb-2">
                                    <span><?= t('VAT:') ?></span>
                                    <span id="tax-total" class="fw-bold">0.00</span>
                                </div>
                                <hr>
                                <div class="d-flex justify-content-between mb-0 fs-5">
                                    <span class="fw-bold"><?= htmlspecialchars(t('Grand Total:')) ?></span>
                                    <span id="grand-total" class="fw-bold text-primary">0.00</span>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
                
                <!-- Form Actions -->
                <div class="d-flex justify-content-end gap-2 mt-4">
                    <button type="submit" class="btn btn-primary px-4 shadow-sm">
                        <i class="bi bi-check-circle me-1"></i> <?= htmlspecialchars(t('Create Invoice')) ?>
                    </button>
                    <button type="button" class="btn btn-outline-secondary px-4">
                        <?= htmlspecialchars(t('Cancel')) ?>
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Floating Product Search Results moved to body level -->
<div id="productSearchResults" class="product-search-results bms-popup-mobile shadow-lg border" style="display: none; position: fixed; width: 500px; z-index: 99999;">
    <div class="table-responsive">
        <table class="table table-sm table-hover mb-0">
            <thead class="bg-light sticky-top">
                <tr id="search-header-row">
                    <th id="search-col-product"><?= htmlspecialchars(t('Product')) ?></th>
                    <th id="search-col-sku" class="inv-col">SKU</th>
                    <th id="search-col-stock" class="inv-col"><?= htmlspecialchars(t('Stock')) ?></th>
                    <th id="search-col-price"><?= htmlspecialchars(t('Price')) ?></th>
                </tr>
            </thead>
            <tbody id="productsSearchBody">
                <!-- Products will be loaded here -->
            </tbody>
        </table>
    </div>
</div>

<?php require_once ROOT_DIR . '/includes/sales_unlinked_lines_js.php'; ?>
<script src="<?= getUrl('assets/js/warehouse-project-filter.js') ?>"></script>
<?php require ROOT_DIR . '/includes/line_price_terms_js.php'; ?>
<?php require ROOT_DIR . '/includes/sales_line_extras_js.php'; ?>
<script>
let itemCount = 0;
$(document).ready(function() {
    // Log View
    logReportAction('Viewed Invoice Create Page', 'User viewed the create invoice page');

    addItemRow();
    // Shared Project → Warehouse cascade (assets/js/warehouse-project-filter.js)
    bindWarehouseToProject({
        onFiltered: function () { loadProductsCache(); }
    });
    loadProductsCache();

    $('#warehouse_id').on('change', function() { loadProductsCache(); });

    $('#invoiceForm').on('submit', function(e) {
        e.preventDefault();
        console.log('[invoice_create] submit fired');
        bmsConfirmUnlinkedLines(() => saveInvoice('pending'));
    });

    // Hide search results on click outside
    $(document).on('click', function(e) {
        if (!$(e.target).closest('.item-name, .product-search-results, .btn-outline-secondary').length) {
            $('#productSearchResults').hide();
        }
    });

    // Handle ESC key to hide search results
    $(document).on('keydown', function(e) {
        if (e.key === 'Escape') {
            $('#productSearchResults').hide();
        }
    });
});

function toggleServiceInvoiceMode() {
    const isService = $('#is_service_invoice').is(':checked');
    if (isService) {
        $('.price-col-header').text(<?= tj('Amount') ?>);
        $('#addItemBtnText').text(<?= tj('Add Service') ?>);

        Swal.fire({
            icon: 'info',
            title: <?= tj('Non-Inventory Mode Active') ?>,
            text: <?= tj('Service/Non-Inventory mode enabled. All fields remain visible.') ?>,
            toast: true,
            position: 'top-end',
            showConfirmButton: false,
            timer: 3000
        });
    } else {
        $('.price-col-header').text(<?= tj('Unit Price') ?>);
        $('#addItemBtnText').text(<?= tj('Add Item') ?>);
    }

    // Warehouse only matters when real stock is involved — not required in
    // Service (Non-Inventory) mode.
    $('#warehouse_id').prop('required', !isService);
    $('#warehouse_required_mark').toggle(!isService);

    // Refresh cache to only show services if needed, or just let search filter it
    loadProductsCache();
}

const INVOICE_TAX_RATES = <?= json_encode($invoice_tax_rates) ?>;

function escAttr(v) {
    return String(v ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#039;'}[c]));
}

// Select the option matching a VAT rate; a registered rate outside the
// standard list is added rather than silently dropped to 0%.
function setTaxSelect($sel, rate) {
    const r = parseFloat(rate) || 0;
    let match = $sel.find('option').filter(function () { return parseFloat(this.value) === r; }).first();
    if (!match.length) {
        match = $(`<option value="${r}">${r}%</option>`).appendTo($sel);
    }
    $sel.val(match.val());
}

// An order made only of services needs no warehouse: switch Service mode on.
function matchServiceModeToLines(items) {
    const allServices = items.length > 0 && items.every(it => parseInt(it.is_service, 10) === 1);
    if (allServices && !$('#is_service_invoice').is(':checked')) {
        $('#is_service_invoice').prop('checked', true);
        toggleServiceInvoiceMode();
    }
}

function addItemRow(item = null) {
    const idx = itemCount++;
    const fromOrder = !!(item && item.order_item_id);
    const lock = fromOrder ? 'readonly' : '';
    const remaining = fromOrder && item.remaining_quantity && !parseInt(item.is_service || 0) ? parseFloat(item.remaining_quantity) : null;
    const taxOptions = INVOICE_TAX_RATES.map(t => `<option value="${t.rate}">${escAttr(t.label)} (${t.rate}%)</option>`).join('');
    const html = `
        <tr id="item-row-${idx}">
            <td class="ps-3">
                <div class="input-group input-group-sm">
                    <input type="text" class="form-control item-name" name="items[${idx}][product_name]"
                           value="${item ? escAttr(item.product_name) : ''}" placeholder="<?= htmlspecialchars(t('Type to search...')) ?>" required
                           ${fromOrder ? 'readonly' : `oninput="openProductSearch(${idx}, this.value)" onclick="openProductSearch(${idx}, this.value)"`}
                           autocomplete="off">
                    <input type="hidden" class="item-product-id" name="items[${idx}][product_id]" value="${item && item.product_id ? item.product_id : ''}">
                    <input type="hidden" class="item-order-item-id" name="items[${idx}][order_item_id]" value="${fromOrder ? item.order_item_id : ''}">
                    ${fromOrder ? '' : `<button type="button" class="btn btn-outline-secondary" onclick="openProductSearch(${idx})">
                        <i class="bi bi-search"></i>
                    </button>`}
                </div>
                ${fromOrder ? `<div class="form-text small text-primary"><i class="bi bi-link-45deg"></i> <?= htmlspecialchars(t('From sales order')) ?>${remaining !== null ? ` — ${<?= tj('{0} left to invoice') ?>.replace('{0}', remaining)}` : ''}</div>` : ''}
                <textarea class="form-control form-control-sm item-description mt-1 d-none" name="items[${idx}][description]" rows="3"
                          placeholder="<?= htmlspecialchars(t('Description — printed on the invoice')) ?>">${item ? escAttr(item.description) : ''}</textarea>
            </td>
            <td class="inv-col">
                <input type="number" class="form-control form-control-sm item-qty" name="items[${idx}][quantity]"
                       value="${item ? item.quantity : 1}" step="0.01" min="0.01" ${remaining !== null ? `max="${remaining}"` : ''} required onchange="calculateTotals()">
            </td>
            <td class="inv-col">
                <input type="text" class="form-control form-control-sm item-unit" name="items[${idx}][unit]"
                       value="${item && item.unit ? escAttr(item.unit) : 'pcs'}" readonly>
            </td>
            <td>
                <input type="number" class="form-control form-control-sm item-price" name="items[${idx}][unit_price]"
                       value="${item ? item.unit_price : 0}" step="0.01" min="0" required ${lock} onchange="calculateTotals()">
            </td>
            <td>
                <input type="number" class="form-control form-control-sm item-discount" name="items[${idx}][discount_percent]"
                       value="${item ? (parseFloat(item.discount_value ?? item.discount_percent) || 0) : 0}" step="0.01" min="0" max="100" ${lock} oninput="calculateTotals()" onchange="calculateTotals()">
            </td>
            <td class="inv-col">
                <select class="form-select form-select-sm item-tax" name="items[${idx}][tax_rate]" onchange="calculateTotals()" ${fromOrder ? 'style="pointer-events:none;background-color:#e9ecef" tabindex="-1"' : ''}>
                    ${taxOptions}
                </select>
            </td>
            <td class="text-end fw-bold item-total item-total-col">0.00</td>
            <td class="text-center">
                <button type="button" class="btn btn-sm btn-link text-danger" onclick="removeItemRow(${idx})"><i class="bi bi-trash"></i></button>
            </td>
        </tr>
    `;
    $('#itemsBody').append(html);
    const $newRow = $(`#item-row-${idx}`);
    // Discount as % or a fixed amount (System Settings default; a sales-order line keeps the order's).
    BmsLineDiscount.enhance($newRow, { type: item ? item.discount_type : null,
        typeName: `items[${idx}][discount_type]`, valueName: `items[${idx}][discount_value]` });
    $newRow.find('.item-discount-type').on('change', () => calculateTotals());
    if (fromOrder && item.discount_type === 'amount') {
        // The order's fixed discount still open on this line, shared by the quantity billed (soDiscountShare).
        $newRow.data('soDiscLeft', parseFloat(item.discount_value) || 0).data('soOpenQty', parseFloat(item.quantity) || 0);
    }
    BmsLineDesc.show($newRow, !!(item && parseInt(item.is_service || 0, 10) === 1));
    setTaxSelect($(`#item-row-${idx} .item-tax`), item ? (item.sales_tax_rate ?? item.tax_rate) : 0);
    // A line raised from a sales order inherits that line's term on the server (price is locked here).
    if (item && !fromOrder) {
        BmsLineTerms.attach($(`#item-row-${idx}`), item, {
            savedTermId: item.price_term_id || null, savedTermLabel: item.price_term_label || '',
            keepPrice: !!item.price_term_id, selectName: `items[${idx}][price_term_id]`, onChange: () => calculateTotals()
        });
    }

    // No column hiding — all columns remain visible in both inventory and non-inventory mode

    calculateTotals();
}

function removeItemRow(idx) {
    if ($('#itemsBody tr').length > 1) {
        $(`#item-row-${idx}`).remove();
        calculateTotals();
    }
}

// A sales-order line's fixed discount on the quantity billed — the same rule as
// soLineDiscountFor() in core/sales_invoicing.php: all that is open, or its share.
function soDiscountShare($row, qty) {
    const left = $row.data('soDiscLeft'), open = $row.data('soOpenQty');
    if (left === undefined) return null;
    if (qty >= open - 0.0005) return left;
    return open > 0 ? BmsLineDiscount.round2(left * qty / open) : 0;
}

// Same arithmetic as api/account/save_invoice.php: VAT on the line after discount.
function calculateTotals() {
    let subtotal = 0;
    let discountTotal = 0;
    let taxTotal = 0;

    $('#itemsBody tr').each(function() {
        const qty = parseFloat($(this).find('.item-qty').val()) || 0;
        const price = parseFloat($(this).find('.item-price').val()) || 0;
        const taxRate = parseFloat($(this).find('.item-tax').val()) || 0;

        const gross = qty * price;
        const disc = soDiscountShare($(this), qty) ?? BmsLineDiscount.amount($(this), gross);
        const lineTax = (gross - disc) * (taxRate / 100);

        subtotal += gross;
        discountTotal += disc;
        taxTotal += lineTax;

        $(this).find('.item-total').text((gross - disc + lineTax).toFixed(2));
    });

    $('#subtotal').text(subtotal.toFixed(2));
    $('#discount-total').text(discountTotal.toFixed(2));
    $('#tax-total').text(taxTotal.toFixed(2));
    $('#grand-total').text((subtotal - discountTotal + taxTotal).toFixed(2));
}

function saveInvoice(status) {
    if (BmsLineTerms.missing($('#itemsBody')).length) {
        Swal.fire({ icon: 'warning', title: <?= json_encode(t('Choose a term')) ?>, text: <?= json_encode(t('A service on this invoice is priced by term. Choose its term before saving.')) ?> });
        return;
    }
    let overDiscount = '';
    $('#itemsBody tr').each(function () {
        if ($(this).data('soDiscLeft') !== undefined) return;   // the order's own discount
        const gross = (parseFloat($(this).find('.item-qty').val()) || 0) * (parseFloat($(this).find('.item-price').val()) || 0);
        if (!overDiscount && BmsLineDiscount.overLimit($(this), gross)) overDiscount = $(this).find('.item-name').val() || 'a line';
    });
    if (overDiscount) {
        Swal.fire({ icon: 'warning', title: <?= tj('Discount too large') ?>, text: <?= tj('The discount on "{0}" is more than the line amount.') ?>.replace('{0}', overDiscount) });
        return;
    }
    const data = $('#invoiceForm').serialize() + '&status=' + status;
    $.post('<?= buildUrl('/api/account/save_invoice.php') ?>', data, function(res) {
        if (res.success) {
            logReportAction('Created Invoice', 'User created a new invoice');
            Swal.fire({
                icon: 'success',
                title: <?= tj('Success!') ?>,
                text: res.message || <?= tj('Invoice created successfully.') ?>,
                confirmButtonColor: '#198754',
                confirmButtonText: <?= tj('OK') ?>,
                timer: 3000,
                showConfirmButton: true
            }).then(() => {
                window.location.href = '<?= getUrl('invoices') ?>';
            });
        } else {
            Swal.fire(<?= tj('Error') ?>, res.message, 'error');
        }
    }, 'json').fail(function(xhr) {
        console.error('[invoice_create] save_invoice.php failed', xhr.status, xhr.responseText);
        Swal.fire(<?= tj('Error') ?>, <?= tj('Request failed (') ?> + xhr.status + '). Please try again.', 'error');
    });
}

let productsCache = [];
let currentItemIndex = null;


function loadProductsCache(callback = null) {
    const isService = $('#is_service_invoice').is(':checked') ? 1 : 0;
    const whId = $('#warehouse_id').val() || '';
    $.get('<?= getUrl('/api/account/get_products.php') ?>', { active_only: true, limit: 1000, is_service: isService, warehouse_id: whId }, function(res) {
        if (res.success) {
            productsCache = res.data;
            console.log('Products loaded:', productsCache.length);
            if (callback) callback();
        }
    }, 'json').fail(function() {
        if (callback) callback();
    });
}

function openProductSearch(index, term = '') {
    currentItemIndex = index;
    const input = $(`#item-row-${index} .item-name`);
    const rect = input[0].getBoundingClientRect();
    
    $('#productSearchResults').css({
        top: rect.bottom + 2,
        left: rect.left,
        width: Math.max(input.outerWidth() * 1.5, 500),
        display: 'block'
    });
    
    if (productsCache.length === 0) {
        $('#productsSearchBody').html('<tr><td colspan="4" class="text-center p-3"><div class="spinner-border spinner-border-sm text-primary"></div> <?= htmlspecialchars(t('Loading...')) ?></td></tr>');
        loadProductsCache(() => searchProducts(term));
    } else {
        searchProducts(term);
    }
}

function searchProducts(term = '') {
    const tbody = $('#productsSearchBody');
    const isService = $('#is_service_invoice').is(':checked');
    if (isService) {
        $('#productSearchResults .inv-col').hide();
    } else {
        $('#productSearchResults .inv-col').show();
    }

    tbody.empty();
    
    const searchTerm = term.toLowerCase().trim();
    let results = productsCache;
    
    if (searchTerm.length > 0) {
        results = productsCache.filter(p =>
            (p.product_name && p.product_name.toLowerCase().includes(searchTerm)) ||
            (p.sku && p.sku.toLowerCase().includes(searchTerm)) ||
            (p.barcode && p.barcode.toLowerCase().includes(searchTerm)) ||
            (p.contract_item_no && p.contract_item_no.toLowerCase().includes(searchTerm))
        );
    }
    
    if (results.length === 0) {
        tbody.append(`<tr><td colspan="${isService ? '2' : '4'}" class="text-center text-danger p-3">${isService ? <?= tj('No services found') ?> : <?= tj('No products found') ?>}</td></tr>`);
        return;
    }
    
    results.slice(0, 50).forEach(product => {
        tbody.append(`
            <tr onclick="selectProduct(${product.product_id})">
                <td>
                    <strong>${product.product_name}</strong><br>
                    <small class="text-muted ${isService ? 'd-none' : ''}">${product.sku || 'No SKU'}</small>
                </td>
                <td class="inv-col">${product.sku || 'N/A'}</td>
                <td class="inv-col">${product.current_stock || 0}</td>
                <td>${parseFloat(product.selling_price || 0).toLocaleString()}</td>
            </tr>
        `);
    });
    if (isService) {
        $('#productSearchResults .inv-col').hide();
    }
}

function selectProduct(id) {
    const p = productsCache.find(x => x.product_id == id);
    if (p) {
        const row = $(`#item-row-${currentItemIndex}`);
        row.find('.item-name').val(p.product_name);
        row.find('.item-product-id').val(p.product_id);
        row.find('.item-unit').val(p.unit || 'pcs');
        
        let price = parseFloat(p.selling_price);
        if (isNaN(price)) price = 0;
        
        row.find('.item-price').val(price.toFixed(2));
        row.find('.item-description').val(p.description || '');
        BmsLineDesc.show(row, parseInt(p.is_service || 0, 10) === 1);
        row.find('.item-order-item-id').val('');
        setTaxSelect(row.find('.item-tax'), p.sales_tax_rate ?? p.tax_rate);
        BmsLineTerms.attach(row, p, { selectName: `items[${currentItemIndex}][price_term_id]`, onChange: () => calculateTotals() });

        $('#productSearchResults').hide();
        calculateTotals();
        row.find('.item-qty').focus();
    }
}



function loadCustomerInfo() {
    const customerId = $('#customer_id').val();
    if (!customerId) {
        $('#order_id').html('<option value=""><?= htmlspecialchars(t('Select Sales Order')) ?></option>');
        return;
    }
    
    // Fetch sales orders for this customer
    $.get('<?= getUrl('/api/account/get_sales_orders.php') ?>', { customer: customerId, status: 'approved', for_invoicing: 1 }, function(res) {
        if (res.success) {
            let options = '<option value=""><?= htmlspecialchars(t('Select Sales Order')) ?></option>';
            res.data.forEach(order => {
                options += `<option value="${order.sales_order_id}">${order.order_number} (${order.order_date})</option>`;
            });
            $('#order_id').html(options);
        }
    }, 'json');
}

function loadOrderItems() {
    const orderId = $('#order_id').val();
    if (!orderId) return;
    
    // Fetch items for this order
    // Since we don't have get_sales_order_details, let's assume we might need to add it or use a separate API
    $.get('<?= getUrl('/api/account/get_sales_order_items.php') ?>', { order_id: orderId }, function(res) {
        if (res.success) {
            $('#itemsBody').empty();
            itemCount = 0;
            res.data.forEach(item => {
                addItemRow(item);
            });
            matchServiceModeToLines(res.data);
        }
    }, 'json');
}

function updateDueDate() {
    const invoiceDate = $('#invoice_date').val();
    if (!invoiceDate) return;

    const date = new Date(invoiceDate);
    date.setDate(date.getDate() + 30); // Default 30 days

    const year = date.getFullYear();
    const month = String(date.getMonth() + 1).padStart(2, '0');
    const day = String(date.getDate()).padStart(2, '0');

    $('#due_date').val(`${year}-${month}-${day}`);
}

function applyIpcData(data) {
    // Items
    var items = [];
    try { items = JSON.parse(data.items_json || '[]'); } catch(e) {}
    if (items.length > 0) {
        $('#itemsBody').empty();
        itemCount = 0;
        items.forEach(function(item) {
            addItemRow({
                product_name: item.product_name || '',
                product_id:   item.product_id   || '',
                quantity:     item.quantity      || 1,
                unit:         item.unit          || '',
                unit_price:   item.unit_price    || 0,
                tax_rate:     item.tax_percent   || 0
            });
        });
    }
    // Notes
    if (data.notes) $('textarea[name="notes"]').val(data.notes);
    // Date
    if (data.ipc_date) { $('#invoice_date').val(data.ipc_date); updateDueDate(); }
}

function loadIpcData(ipcId) {
    if (!ipcId) return;
    // Pre-select project and customer from the option data attributes
    var opt = $('#ipc_select option[value="' + ipcId + '"]');
    var projId = opt.data('project');
    var custId = opt.data('customer');
    if (projId) $('#project_id').val(projId).trigger('change');
    if (custId) { $('#customer_id').val(custId).trigger('change'); }

    $.getJSON('<?= buildUrl('/api/operations/get_ipc.php') ?>', { id: ipcId }, function(res) {
        if (!res.success) { Swal.fire(<?= tj('Error') ?>, res.message, 'error'); return; }
        applyIpcData(res.data);
    });
}

<?php if ($ipc_prefill): ?>
// Auto-prefill from IPC passed via URL
$(document).ready(function() {
    applyIpcData(<?= json_encode([
        'items_json' => $ipc_prefill['items_json'] ?? '[]',
        'notes'      => $ipc_prefill['notes']      ?? '',
        'ipc_date'   => $ipc_prefill['ipc_date']   ?? '',
    ]) ?>);
});
<?php endif; ?>

<?php if ($order && !empty($order_items)): ?>
// Auto-prefill from Sales Order passed via URL
$(document).ready(function() {
    // Replace the default blank row with SO items
    $('#itemsBody').empty();
    itemCount = 0;
    const soItems = <?= json_encode(array_map(fn($i) => [
        'order_item_id'      => intval($i['order_item_id']),
        'product_id'         => intval($i['product_id'] ?? 0),
        'product_name'       => $i['product_name'] ?? '',
        'description'        => $i['description'] ?? '',
        'quantity'           => floatval($i['remaining_quantity']),
        'remaining_quantity' => floatval($i['remaining_quantity']),
        'unit'               => $i['unit'] ?? 'pcs',
        'unit_price'         => floatval($i['unit_price'] ?? 0),
        'tax_rate'           => floatval($i['tax_rate'] ?? 0),
        'discount_percent'   => floatval($i['discount_percent'] ?? 0),
        'discount_type'      => $i['discount_type'] ?? 'percent',
        'discount_value'     => floatval($i['discount_value'] ?? ($i['discount_percent'] ?? 0)),
        'is_service'         => intval($i['is_service'] ?? 0),
    ], $order_items)) ?>;
    soItems.forEach(function(item) { addItemRow(item); });
    matchServiceModeToLines(soItems);

    <?php if (!empty($order['notes'])): ?>
    $('textarea[name="notes"]').val(<?= json_encode($order['notes']) ?>);
    <?php endif; ?>

    Swal.fire({
        icon: 'success', toast: true, position: 'top-end',
        showConfirmButton: false, timer: 3000,
        title: 'SO <?= caseFormat($order['order_number']) ?> loaded',
        text: '<?= count($order_items) ?> item(s) pre-filled — review and save'
    });
});
<?php elseif ($order && empty($order_items)): ?>
$(document).ready(function() {
    Swal.fire({
        icon: 'warning', toast: true, position: 'top-end',
        showConfirmButton: false, timer: 5000,
        title: <?= tj('No uninvoiced items') ?>,
        text: 'All items on SO <?= caseFormat($order['order_number']) ?> have already been fully invoiced.'
    });
});
<?php endif; ?>

<?php if ($delivery && !empty($delivery_items_prefill)): ?>
// Auto-prefill from Delivery Note (outbound) passed via URL
$(document).ready(function() {
    $('#itemsBody').empty();
    itemCount = 0;
    const dnItems = <?= json_encode(array_map(fn($i) => [
        'product_id'   => intval($i['product_id'] ?? 0),
        'product_name' => $i['product_name'] ?? '',
        'quantity'     => floatval($i['quantity'] ?? 0),
        'unit'         => $i['unit'] ?? 'pcs',
        'unit_price'   => floatval($i['unit_price'] ?? 0),
        'tax_rate'     => floatval($i['tax_rate'] ?? 0),
    ], $delivery_items_prefill)) ?>;
    dnItems.forEach(function(item) { addItemRow(item); });

    Swal.fire({
        icon: 'success', toast: true, position: 'top-end',
        showConfirmButton: false, timer: 3000,
        title: 'DN <?= caseFormat($delivery['delivery_number']) ?> loaded',
        text: '<?= count($delivery_items_prefill) ?> item(s) pre-filled — review and save'
    });
});
<?php elseif ($delivery && empty($delivery_items_prefill)): ?>
$(document).ready(function() {
    Swal.fire({
        icon: 'warning', toast: true, position: 'top-end',
        showConfirmButton: false, timer: 5000,
        title: <?= tj('No items found') ?>,
        text: 'Delivery Note <?= caseFormat($delivery['delivery_number']) ?> has no recorded items.'
    });
});
<?php endif; ?>
</script>

<style>
.custom-header { background-color: #0d6efd !important; border-radius: 0.75rem 0.75rem 0 0; }
.custom-stat-card {
    background-color: #cfe2ff !important;
    border-color: #b6d4fe !important;
    border-radius: 1rem;
}
.table thead th { 
    background-color: #f8f9fa; 
    border-bottom: 2px solid #dee2e6; 
    padding: 1rem 0.5rem;
}
.card { border-radius: 0.75rem; }
</style>

<?php includeFooter(); ?>