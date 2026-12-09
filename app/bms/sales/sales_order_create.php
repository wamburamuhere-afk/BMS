<?php
// File: sales_order_create.php
// scope-audit: skip — create form only; no existing record data loaded; save API enforces scope on the chosen project
// Start the buffer
ob_start();

// Include the header
require_once 'header.php';

// Phase 5a — enforce view permission first (admin auto-bypass), then check canCreate
autoEnforcePermission('sales_orders');

// Check user permissions dynamically
$can_create_sales_orders = canCreate('sales_orders');
if (!$can_create_sales_orders) {
    header("Location: unauthorized");
    exit();
}

// Get parameters
$customer_id = isset($_GET['customer']) ? intval($_GET['customer']) : 0;
$quote_id = isset($_GET['quote']) ? intval($_GET['quote']) : 0;
$sales_order_id = isset($_GET['id']) ? intval($_GET['id']) : 0;
$project_id = isset($_GET['project']) ? intval($_GET['project']) : 0;
// Origin context (URL only): where the user came FROM. Drives the post-save redirect so
// editing/converting a project-linked order from the general area does NOT jump into the project.
$origin_project_id = $project_id;

// Get current user info
$user_id = $_SESSION['user_id'];

// Fetch existing sales order if ID provided
$sales_order = null;
$existing_items = [];

if ($sales_order_id > 0) {
    try {
        $stmt = $pdo->prepare("SELECT * FROM sales_orders WHERE sales_order_id = ?");
        $stmt->execute([$sales_order_id]);
        $sales_order = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if ($sales_order) {
            $customer_id = $sales_order['customer_id'];
            $is_quote = $sales_order['is_quote'] == 1;
            $project_id = $sales_order['project_id'];
            
            // Get items
            $stmt = $pdo->prepare("SELECT soi.*, COALESCE(p.is_service, 0) AS is_service
                                     FROM sales_order_items soi LEFT JOIN products p ON p.product_id = soi.product_id
                                    WHERE soi.order_id = ? ORDER BY soi.order_item_id");
            $stmt->execute([$sales_order_id]);
            $existing_items = $stmt->fetchAll(PDO::FETCH_ASSOC);
        }
    } catch (Exception $e) {}
}

// Saved lines: what the discount box shows (an amount or a %) — core/sales_line_discount.php.
require_once ROOT_DIR . '/core/sales_line_discount.php';
foreach ($existing_items as &$ei) { $ei['discount_value'] = salesDiscountValueOf($ei); }
unset($ei);
// Created as a service order (no warehouse, no stock product on it): it reopens in Service mode.
$is_service_doc = $sales_order && empty($sales_order['warehouse_id']) && $existing_items
    && !array_filter($existing_items, fn($r) => !empty($r['product_id']) && (int)$r['is_service'] !== 1);

// Get customer details
$customer = null;
if ($customer_id > 0) {
    $stmt = $pdo->prepare("SELECT * FROM customers WHERE customer_id = ? AND status != 'inactive'");
    $stmt->execute([$customer_id]);
    $customer = $stmt->fetch(PDO::FETCH_ASSOC);
}

// Get quote details if provided (conversion scenario)
$quote = null;
$quote_items = [];
if ($quote_id > 0 && !$sales_order) { // Only load quote if not editing an existing sales order
    $stmt = $pdo->prepare("SELECT * FROM sales_orders WHERE sales_order_id = ? AND is_quote = TRUE");
    $stmt->execute([$quote_id]);
    $quote = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if ($quote) {
        // Get quote items
        $stmt = $pdo->prepare("SELECT soi.*, COALESCE(p.is_service, 0) AS is_service
                                 FROM sales_order_items soi LEFT JOIN products p ON p.product_id = soi.product_id
                                WHERE soi.order_id = ? ORDER BY soi.order_item_id");
        $stmt->execute([$quote_id]);
        $quote_items = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        foreach ($quote_items as &$qi) { $qi['discount_value'] = salesDiscountValueOf($qi); }
        unset($qi);
        // If customer not provided, get from quote
        if (!$customer && $quote['customer_id']) {
            $stmt = $pdo->prepare("SELECT * FROM customers WHERE customer_id = ?");
            $stmt->execute([$quote['customer_id']]);
            $customer = $stmt->fetch(PDO::FETCH_ASSOC);
            $customer_id = $customer['customer_id'];
        }
        
        // Inherit project
        if (!$project_id) $project_id = $quote['project_id'];
    }
}

// Scope: assigned project IDs for current user
$_soc_assigned = isAdmin() ? [] : array_values(array_filter(array_map('intval', $_SESSION['scope']['projects'] ?? [])));

// Get customers for dropdown — scoped by project for non-admins
if (isAdmin()) {
    $customers = $pdo->query("SELECT customer_id, customer_name, company_name FROM customers WHERE status = 'active' ORDER BY customer_name")->fetchAll(PDO::FETCH_ASSOC);
} elseif (!empty($_soc_assigned)) {
    $_soc_cph = implode(',', array_fill(0, count($_soc_assigned), '?'));
    $_soc_cstmt = $pdo->prepare("SELECT customer_id, customer_name, company_name FROM customers WHERE status = 'active' AND (project_id IS NULL OR project_id IN ($_soc_cph)) ORDER BY customer_name");
    $_soc_cstmt->execute($_soc_assigned);
    $customers = $_soc_cstmt->fetchAll(PDO::FETCH_ASSOC);
} else {
    $customers = $pdo->query("SELECT customer_id, customer_name, company_name FROM customers WHERE status = 'active' AND project_id IS NULL ORDER BY customer_name")->fetchAll(PDO::FETCH_ASSOC);
}


// Get warehouses — scoped by project for non-admins (shared helper)
require_once ROOT_DIR . '/core/warehouse_scope.php';
$warehouses = warehousesForSelect($pdo);

// Check projects setting — $enable_projects reflects BOTH the superadmin's
// platform grant AND the tenant's own "Enable Projects Module" setting; see
// projectsModuleActive() (core/project_scope.php).
$enable_projects = projectsModuleActive() ? 1 : 0;

$projects = [];
if ($enable_projects) {
    try {
        if (isAdmin()) {
            $projects = $pdo->query("SELECT project_id, project_name FROM projects WHERE status = 'active' ORDER BY project_name")->fetchAll(PDO::FETCH_ASSOC);
        } elseif (!empty($_soc_assigned)) {
            $_soc_pph = implode(',', array_fill(0, count($_soc_assigned), '?'));
            $_soc_pstmt = $pdo->prepare("SELECT project_id, project_name FROM projects WHERE status = 'active' AND project_id IN ($_soc_pph) ORDER BY project_name");
            $_soc_pstmt->execute($_soc_assigned);
            $projects = $_soc_pstmt->fetchAll(PDO::FETCH_ASSOC);
        }
    } catch (Exception $e) {}
}

// Get payment terms
$payment_terms = [
    'cod' => t('Cash on Delivery'),
    '7_days' => '7 Days',
    '15_days' => '15 Days',
    '30_days' => '30 Days',
    '60_days' => '60 Days',
    '90_days' => '90 Days',
    'cash' => 'Immediate Payment'
];

// Get currency options
// TZS company: the same 5 currencies as before. Other company: only its own (core/currency.php).
$currencies = bmsDocumentCurrencies();

// Helper functions removed, now in helpers.php

function generate_order_number($is_quote = false) {
    $prefix = $is_quote ? 'QT' : 'SO';
    $year = date('Y');
    $month = date('m');
    $day = date('d');
    $random = mt_rand(100, 999);
    return $prefix . '-' . $year . $month . $day . '-' . $random;
}

// Check if this should be a quote
$is_quote = isset($_GET['quote']) ? true : false;
?>

<div class="container-fluid mt-4">
    <!-- Breadcrumbs -->
    <nav aria-label="breadcrumb" class="mb-3">
        <ol class="breadcrumb">
            <li class="breadcrumb-item"><a href="<?= getUrl('dashboard') ?>"><?= htmlspecialchars(t('Dashboard')) ?></a></li>
            <?php if ($is_quote): ?>
            <li class="breadcrumb-item"><a href="<?= getUrl('quotations') ?>"><?= htmlspecialchars(t('Quotations')) ?></a></li>
            <li class="breadcrumb-item active"><?= $sales_order ? t('Edit Quotation') : t('Create Quotation') ?></li>
            <?php else: ?>
            <li class="breadcrumb-item"><a href="<?= getUrl('sales_orders') ?>"><?= htmlspecialchars(t('Sales Orders')) ?></a></li>
            <li class="breadcrumb-item active"><?= $sales_order ? t('Edit Sales Order') : t('Create Sales Order') ?></li>
            <?php endif; ?>
        </ol>
    </nav>

    <!-- Page Header -->
    <div class="row mb-4">
        <div class="col-12">
            <div class="d-flex justify-content-between align-items-center">
                <div>
                    <h2><i class="bi bi-cart-plus"></i> <?= $sales_order ? ($is_quote ? t('Edit Quotation') : t('Edit Sales Order')) : ($is_quote ? t('Create Quotation') : t('Create Sales Order')) ?></h2>
                    <p class="text-muted mb-0"><?= $sales_order ? ($is_quote ? t('Update existing quotation details') : t('Update existing sales order details')) : ($is_quote ? t('Create a quotation for customer approval') : t('Create a new sales order for customer')) ?></p>
                </div>
                <div class="d-flex gap-2">
                    <?php 
                    $back_project_id = $project_id > 0 ? $project_id : ($sales_order['project_id'] ?? 0);
                    if ($enable_projects && $back_project_id > 0): ?>
                    <a href="<?= getUrl('project_view') ?>?id=<?= $back_project_id ?>" class="btn btn-outline-primary">
                        <i class="bi bi-kanban"></i> <?= htmlspecialchars(t('Back to Project')) ?>
                    </a>
                    <?php endif; ?>
                    <a href="<?= getUrl('sales_orders') ?>" class="btn btn-primary">
                        <i class="bi bi-arrow-left"></i> <?= htmlspecialchars(t('Back to Orders')) ?>
                    </a>
                    <?php if ($is_quote): ?>
                    <a href="<?= getUrl('sales_order_create') ?>" class="btn btn-primary">
                        <i class="bi bi-cart"></i> <?= htmlspecialchars(t('Switch to Sales Order')) ?>
                    </a>
                    <?php else: ?>
                    <a href="<?= getUrl('sales_order_create') ?>?quote=1" class="btn btn-primary">
                        <i class="bi bi-file-text"></i> <?= htmlspecialchars(t('Switch to Quotation')) ?>
                    </a>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>

    <!-- Main Form -->
    <div class="card border-0 shadow-sm">
        <div class="card-header bg-light border-bottom d-flex justify-content-between align-items-center">
            <h5 class="mb-0 text-dark"><i class="bi bi-file-text"></i> <?= $is_quote ? t('Quotation Details') : t('Order Details') ?></h5>
            <div class="form-check form-switch mb-0">
                <input class="form-check-input" type="checkbox" id="is_service_order" name="is_service_order" onchange="toggleServiceOrderMode()" <?= $is_service_doc ? 'checked' : '' ?>>
                <label class="form-check-label fw-bold text-primary" for="is_service_order">
                    <i class="bi bi-box-seam me-1"></i> <?= htmlspecialchars(t('Service Order (Non-Inventory)')) ?>
                </label>
            </div>
        </div>
        <div class="card-body">
            <div id="form-message" class="mb-3"></div>
            
            <form id="salesOrderForm">
                <!-- Basic Information -->
                <div class="row mb-4">
                    <div class="col-md-4 mb-3">
                        <label for="order_number" class="form-label"><?= $is_quote ? 'Quotation #' : 'Order #' ?> <span class="text-dark">*</span></label>
                        <input type="text" class="form-control" id="order_number" name="order_number" 
                               value="<?= $sales_order ? safe_output($sales_order['order_number']) : generate_order_number($is_quote) ?>" required readonly>
                    </div>
                    
                    <div class="col-md-4 mb-3">
                        <label for="order_date" class="form-label"><?= $is_quote ? t('Quotation Date') : t('Order Date') ?> <span class="text-dark">*</span></label>
                        <input type="date" class="form-control" id="order_date" name="order_date" 
                               value="<?= $sales_order ? $sales_order['order_date'] : date('Y-m-d') ?>" required>
                    </div>
                    
                    <div class="col-md-4 mb-3">
                        <label for="delivery_date" class="form-label"><?= htmlspecialchars(t('Delivery Date')) ?></label>
                        <input type="date" class="form-control" id="delivery_date" name="delivery_date" 
                               value="<?= $sales_order ? $sales_order['delivery_date'] : '' ?>">
                    </div>
                </div>
                
                <div class="row mb-4">
                    <div class="<?= $enable_projects ? 'col-md-4' : 'col-md-6' ?> mb-3">
                        <label for="customer_id" class="form-label"><?= htmlspecialchars(t('Customer')) ?> <span class="text-dark">*</span></label>
                        <select class="form-select" id="customer_id" name="customer_id" required onchange="loadCustomerInfo()">
                            <option value=""><?= htmlspecialchars(t('Select Customer')) ?></option>
                            <?php foreach ($customers as $cust): ?>
                                <option value="<?= $cust['customer_id'] ?>" 
                                    <?= ($customer_id > 0 && $cust['customer_id'] == $customer_id) ? 'selected' : '' ?>
                                    data-payment-terms="<?= $cust['payment_terms'] ?? '' ?>"
                                    data-currency="<?= $cust['currency'] ?? bmsCompanyCurrency() ?>"
                                    data-credit-limit="<?= $cust['credit_limit'] ?? 0 ?>">
                                    <?= caseFormat($cust['customer_name']) ?>
                                    <?php if (!empty($cust['company_name'])): ?>
                                        (<?= caseFormat($cust['company_name']) ?>)
                                    <?php endif; ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    
                    <?php
                        // Salesperson is fixed — never a picker. It is ALWAYS the
                        // user logged in right now, so it reflects who is actually
                        // handling the order. Shown read-only; the hidden input
                        // carries the id to the API.
                        $spStmt = $pdo->prepare("SELECT username, CONCAT(first_name, ' ', last_name) AS full_name FROM users WHERE user_id = ?");
                        $spStmt->execute([$user_id]);
                        $sp = $spStmt->fetch(PDO::FETCH_ASSOC);
                        $sp_label = $sp
                            ? trim($sp['username'] . (trim($sp['full_name']) !== '' ? ' (' . trim($sp['full_name']) . ')' : ''))
                            : t('Unknown');
                    ?>
                    <div class="<?= $enable_projects ? 'col-md-4' : 'col-md-6' ?> mb-3">
                        <label for="salesperson_display" class="form-label"><?= htmlspecialchars(t('Salesperson')) ?></label>
                        <input type="text" class="form-control bg-light" id="salesperson_display"
                               value="<?= safe_output($sp_label) ?>" readonly
                               title="<?= htmlspecialchars(t('Automatically set to the logged-in user')) ?>">
                        <input type="hidden" name="salesperson_id" id="salesperson_id" value="<?= (int)$user_id ?>">
                    </div>

                    <?php if ($enable_projects): ?>
                    <div class="col-md-4 mb-3" id="project_container">
                        <label for="project_id" class="form-label"><?= htmlspecialchars(t('Project')) ?></label>
                        <select class="form-select" id="project_id" name="project_id">
                            <option value=""><?= htmlspecialchars(t('Select Project')) ?></option>
                            <?php foreach ($projects as $proj): ?>
                                <option value="<?= $proj['project_id'] ?>"
                                    <?= (($sales_order && isset($sales_order['project_id']) && $sales_order['project_id'] == $proj['project_id']) || ($project_id == $proj['project_id'])) ? 'selected' : '' ?>>
                                    <?= caseFormat($proj['project_name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <?php endif; ?>
                </div>
                
                <!-- Customer Information Card -->
                <div class="card mb-4" id="customerInfoCard" style="display: none;">
                    <div class="card-header bg-light">
                        <h6 class="mb-0"><i class="bi bi-person-circle"></i> <?= htmlspecialchars(t('Customer Information')) ?></h6>
                    </div>
                    <div class="card-body" id="customerInfoBody">
                        <!-- Customer info will be loaded here -->
                    </div>
                </div>
                
                <!-- Financial Information -->
                <div class="row mb-4">
                    <div class="col-md-3 mb-3">
                        <label for="currency" class="form-label"><?= htmlspecialchars(t('Currency')) ?> <span class="text-dark">*</span></label>
                        <select class="form-select" id="currency" name="currency" required>
                            <?php foreach ($currencies as $code => $name): ?>
                                <option value="<?= $code ?>" 
                                    <?= ($customer && isset($customer['currency']) && $customer['currency'] == $code) ? 'selected' : '' ?>
                                    <?= (!$customer && $code == bmsCompanyCurrency()) ? 'selected' : '' ?>>
                                    <?= $code ?> - <?= $name ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    
                    <div class="col-md-3 mb-3" id="warehouse_container">
                        <label for="warehouse_id" class="form-label"><?= wLabel('Warehouse / Delivery Point', 'Shop / Delivery Point') ?> <span class="text-dark">*</span></label>
                        <select class="form-select" id="warehouse_id" name="warehouse_id" required>
                            <option value=""><?= wLabel('Select Warehouse', 'Select Shop') ?></option>
                            <?= renderWarehouseOptions($warehouses, $sales_order['warehouse_id'] ?? 0) ?>
                        </select>
                    </div>
                    
                    <div class="col-md-3 mb-3">
                        <label for="payment_terms_select" class="form-label"><?= htmlspecialchars(t('Payment Terms')) ?></label>
                        <!-- Dropdown mode (default) -->
                        <select class="form-select" id="payment_terms_select" name="payment_terms"
                                onchange="toggleCustomPaymentTerms()"
                                style="<?= ($sales_order && !$terms_found && !empty($sales_order['payment_terms'])) ? 'display:none;' : '' ?>">
                            <option value=""><?= htmlspecialchars(t('Select Terms')) ?></option>
                            <?php 
                            $terms_found = false;
                            foreach ($payment_terms as $value => $label): 
                                $selected = ($sales_order && $sales_order['payment_terms'] == $value);
                                if ($selected) $terms_found = true;
                            ?>
                                <option value="<?= $value ?>" <?= $selected ? 'selected' : '' ?>>
                                    <?= $label ?>
                                </option>
                            <?php endforeach; ?>
                            <option value="other"><?= htmlspecialchars(t('Other (specify)')) ?></option>
                        </select>
                        <!-- Text mode: shown in-place when Other is selected -->
                        <div id="payment_terms_text_wrap" class="input-group"
                             style="<?= ($sales_order && !$terms_found && !empty($sales_order['payment_terms'])) ? '' : 'display:none;' ?>">
                            <input type="text" class="form-control" id="payment_terms_text" name="payment_terms"
                                   value="<?= ($sales_order && !$terms_found) ? safe_output($sales_order['payment_terms']) : '' ?>"
                                   placeholder="<?= htmlspecialchars(t('e.g. 45 Days, End of Month...')) ?>">
                            <button type="button" class="btn btn-outline-secondary" title="<?= htmlspecialchars(t('Back to dropdown')) ?>"
                                    onclick="revertPaymentTermsToDropdown()">
                                <i class="bi bi-arrow-left-circle"></i>
                            </button>
                        </div>
                    </div>

                    <?php if (!$is_quote): /* A quotation is issued before the customer's PO — no PO reference */ ?>
                    <div class="col-md-3 mb-3">
                        <label for="po_no" class="form-label"><?= htmlspecialchars(t('PO No:')) ?></label>
                        <input type="text" class="form-control" id="po_no" name="po_no"
                               value="<?= $sales_order ? safe_output($sales_order['po_no'] ?? '') : '' ?>"
                               placeholder="<?= htmlspecialchars(t('Enter PO Number')) ?>"
                               autocomplete="off">
                    </div>
                    <?php endif; ?>

                    <div class="col-md-3 mb-3">
                        <label for="reference" class="form-label"><?= htmlspecialchars(t('Customer Reference')) ?></label>
                        <input type="text" class="form-control" id="reference" name="reference" 
                               value="<?= $sales_order ? safe_output($sales_order['reference']) : '' ?>"
                               placeholder="<?= htmlspecialchars(t('Customer PO/Reference number')) ?>">
                    </div>
                    
                    <?php if ($is_quote): ?>
                    <div class="col-md-3 mb-3">
                        <label for="valid_until" class="form-label"><?= htmlspecialchars(t('Valid Until')) ?></label>
                        <input type="date" class="form-control" id="valid_until" name="valid_until" 
                               min="<?= date('Y-m-d') ?>" value="<?= $sales_order ? ($sales_order['quote_valid_until'] ?? '') : date('Y-m-d', strtotime('+30 days')) ?>">
                    </div>
                    <?php endif; ?>
                </div>
                
                <!-- Order Items -->
                <div class="card mb-4">
                    <div class="card-header bg-light border-bottom d-flex justify-content-between align-items-center">
                        <h6 class="mb-0 text-dark"><i class="bi bi-list-check"></i> <?= htmlspecialchars(t('Order Items')) ?></h6>
                        <div>
                        
                        </div>
                    </div>
                    <div class="card-body">
                        <div class="table-responsive">
                            <table class="table table-hover align-middle bms-stack-mobile" id="itemsTable">
                                <thead class="bg-light">
                                    <tr>
                                        <th width="5%"><?= htmlspecialchars(t('S/NO')) ?></th>
                                        <th width="30%" id="col-product"><?= htmlspecialchars(t('Product/Item')) ?> <span class="text-dark">*</span></th>
                                        <th width="10%" id="col-sku" class="inv-col svc-hide">SKU</th>
                                        <th width="10%" id="col-qty"><?= htmlspecialchars(t('Quantity')) ?> <span class="text-dark">*</span></th>
                                        <th width="10%" id="col-unit" class="inv-col svc-hide"><?= htmlspecialchars(t('Unit')) ?></th>
                                        <th width="15%" id="col-price" class="price-col-header"><?= htmlspecialchars(t('Unit Price')) ?> <span class="text-dark">*</span></th>
                                        <th width="10%" id="col-tax"><?= htmlspecialchars(t('Tax Rate')) ?></th>
                                        <th width="12%" id="col-discount"><?= htmlspecialchars(t('Discount')) ?></th>
                                        <th width="10%" id="col-total" class="item-total-col"><?= htmlspecialchars(t('Total')) ?></th>
                                        <th width="5%"></th>
                                    </tr>
                                </thead>
                                <tbody id="itemsBody">
                                    <!-- Items will be added here -->
                                </tbody>
                                <tfoot>
                                    <tr>
                                        <td colspan="10">
                                            <div class="d-flex justify-content-between align-items-center">
                                                <div>
                                                    <button type="button" class="btn btn-sm btn-primary" id="addItemBtn" onclick="addItemRow()">
                                                        <i class="bi bi-plus-circle"></i> <span id="addItemBtnText"><?= htmlspecialchars(t('Add Item')) ?></span>
                                                    </button>
                                                    <button type="button" class="btn btn-sm btn-outline-secondary ms-2 inv-col" onclick="scanBarcode()">
                                                        <i class="bi bi-upc-scan"></i> <?= htmlspecialchars(t('Scan Barcode')) ?>
                                                    </button>
                                                </div>
                                                <div class="text-end">
                                                    <strong><?= htmlspecialchars(t('Total Items:')) ?> <span id="totalItems">0</span></strong><br>
                                                    <strong id="totalSummaryLabel"><?= htmlspecialchars(t('Total Quantity:')) ?> <span id="totalQuantity">0.000</span></strong>
                                                </div>
                                            </div>
                                        </td>
                                    </tr>
                                </tfoot>
                            </table>
                        </div>
                    </div>
                </div>
                
                <!-- Order Summary -->
                <div class="row mb-4">
                    <div class="col-md-6 mb-3">
                        <div class="card h-100">
                            <div class="card-header bg-light">
                                <h6 class="mb-0"><i class="bi bi-chat-left-text"></i> <?= htmlspecialchars(t('Notes & Terms')) ?></h6>
                            </div>
                            <div class="card-body">
                                <div class="mb-3">
                                    <label for="notes" class="form-label"><?= htmlspecialchars(t('Order Notes')) ?></label>
                                    <textarea class="form-control" id="notes" name="notes" rows="4" 
                                              placeholder="<?= htmlspecialchars(t('Special instructions, delivery notes, or additional information')) ?>"><?= $sales_order ? safe_output($sales_order['notes']) : '' ?></textarea>
                                </div>
                                <div class="mb-3">
                                    <label for="terms_conditions" class="form-label"><?= htmlspecialchars(t('Terms & Conditions')) ?></label>
                                    <textarea class="form-control" id="terms_conditions" name="terms_conditions" rows="3" 
                                              placeholder="<?= htmlspecialchars(t('Payment terms, delivery terms, warranty, etc.')) ?>"><?= $sales_order ? safe_output($sales_order['terms_conditions']) : '' ?></textarea>
                                </div>
                            </div>
                        </div>
                    </div>
                    
                    <div class="col-md-6 mb-3">
                        <div class="card h-100">
                            <div class="card-header bg-light">
                                <h6 class="mb-0"><i class="bi bi-calculator"></i> <?= htmlspecialchars(t('Order Summary')) ?></h6>
                            </div>
                            <div class="card-body">
                                <div class="d-flex justify-content-between mb-2">
                                    <span><?= htmlspecialchars(t('Subtotal:')) ?></span>
                                    <span id="subtotal">0.00</span>
                                    <span class="currency-symbol"><?= htmlspecialchars(bmsCompanyCurrency()) ?></span>
                                </div>
                                <div class="d-flex justify-content-between mb-2">
                                    <span><?= t('VAT (18%):') ?></span>
                                    <span id="tax-total">0.00</span>
                                    <span class="currency-symbol"><?= htmlspecialchars(bmsCompanyCurrency()) ?></span>
                                </div>
                                <div class="d-flex justify-content-between mb-2">
                                    <span>
                                        <?= htmlspecialchars(t('Discount')) ?> 
                                        <small>(<span id="discount-percent">0</span>%)</small>:
                                    </span>
                                    <span id="discount-total">0.00</span>
                                    <span class="currency-symbol"><?= htmlspecialchars(bmsCompanyCurrency()) ?></span>
                                </div>
                                <div class="d-flex justify-content-between mb-2">
                                    <span><?= htmlspecialchars(t('Shipping:')) ?></span>
                                    <div class="input-group input-group-sm" style="width: 150px;">
                                        <span class="input-group-text currency-symbol"><?= htmlspecialchars(bmsCompanyCurrency()) ?></span>
                                        <input type="number" class="form-control" id="shipping_cost" name="shipping_cost" 
                                               min="0" step="0.01" value="<?= $sales_order ? $sales_order['shipping_cost'] : '0' ?>" onchange="calculateTotals()">
                                    </div>
                                </div>
                                <hr>
                                <div class="d-flex justify-content-between fw-bold fs-5">
                                    <span><?= htmlspecialchars(t('Grand Total:')) ?></span>
                                    <span id="grand-total">0.00</span>
                                    <span class="currency-symbol"><?= htmlspecialchars(bmsCompanyCurrency()) ?></span>
                                </div>
                                    <div class="mt-3">
                                        <div class="form-check">
                                            <input class="form-check-input" type="checkbox" id="apply_tax" name="apply_tax" <?= ($sales_order && $sales_order['tax_amount'] > 0) || !$sales_order ? 'checked' : '' ?> onchange="calculateTotals()">
                                            <label class="form-check-label" for="apply_tax">
                                                <?= htmlspecialchars(t('Apply Tax')) ?>
                                            </label>
                                        </div>
                                        <div class="form-check">
                                            <input class="form-check-input" type="checkbox" id="apply_discount" name="apply_discount" <?= ($sales_order && $sales_order['discount_amount'] > 0) ? 'checked' : '' ?> onchange="calculateTotals()">
                                            <label class="form-check-label" for="apply_discount">
                                                <?= htmlspecialchars(t('Apply Order Discount')) ?>
                                            </label>
                                        </div>
                                    </div>
                            </div>
                        </div>
                    </div>
                </div>
                
                <!-- Hidden fields -->
                <input type="hidden" name="sales_order_id" value="<?= $sales_order_id ?>">
                <input type="hidden" name="created_by" value="<?= $user_id ?>">
                <input type="hidden" name="is_quote" value="<?= $is_quote ? '1' : '0' ?>">
                <input type="hidden" id="subtotal_hidden" name="subtotal" value="0">
                <input type="hidden" id="tax_hidden" name="tax_amount" value="0">
                <input type="hidden" id="discount_hidden" name="discount_amount" value="0">
                <input type="hidden" id="grand_total_hidden" name="grand_total" value="0">
                
                <!-- Form Actions -->
                <div class="d-flex justify-content-between mt-4">
                    <button type="button" class="btn btn-outline-secondary" onclick="window.history.back()">
                        <i class="bi bi-x-circle"></i> <?= htmlspecialchars(t('Cancel')) ?>
                    </button>
                    <div class="d-flex gap-2">
                        <?php if ($is_quote): ?>
                        <button type="button" class="btn btn-info" onclick="saveAsQuote()">
                            <i class="bi bi-file-text"></i> <?= htmlspecialchars(t('Save Quotation')) ?>
                        </button>
                        <?php else: ?>
                        <?php if ($sales_order_id > 0): ?>
                        <button type="submit" class="btn btn-primary">
                            <i class="bi bi-save"></i> <?= htmlspecialchars(t('Save Changes')) ?>
                        </button>
                        <?php else: ?>
                        <button type="submit" class="btn btn-primary">
                            <i class="bi bi-check-circle"></i> <?= htmlspecialchars(t('Create Order')) ?>
                        </button>
                        <?php endif; ?>
                        <?php endif; ?>
                    </div>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Floating Product Search Results -->
<div id="productSearchResults" class="product-search-results bms-popup-mobile shadow-lg border">
    <div class="table-responsive">
        <table class="table table-sm table-hover mb-0">
            <thead class="bg-light sticky-top">
                <tr id="search-header-row">
                    <th id="search-col-product"><?= htmlspecialchars(t('Product')) ?></th>
                    <th id="search-col-sku" class="inv-col">SKU</th>
                    <th id="search-col-stock" class="inv-col"><?= htmlspecialchars(t('Stock')) ?></th>
                    <th id="search-col-price"><?= htmlspecialchars(t('Price')) ?></th>
                    <th id="search-col-tax"><?= htmlspecialchars(t('Tax')) ?></th>
                </tr>
            </thead>
            <tbody id="productsSearchBody">
                <!-- Products will be loaded here -->
            </tbody>
        </table>
    </div>
</div>

<!-- Barcode Scanner Modal -->
<div class="modal fade" id="barcodeScannerModal" tabindex="-1" aria-labelledby="barcodeScannerModalLabel" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header bg-success text-white">
                <h5 class="modal-title" id="barcodeScannerModalLabel">
                    <i class="bi bi-upc-scan"></i> <?= htmlspecialchars(t('Barcode Scanner')) ?>
                </h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="<?= htmlspecialchars(t('Close')) ?>"></button>
            </div>
            <div class="modal-body">
                <div class="text-center mb-3">
                    <i class="bi bi-upc" style="font-size: 3rem;"></i>
                    <p class="mt-2"><?= htmlspecialchars(t('Scan barcode or enter manually')) ?></p>
                </div>
                <div class="mb-3">
                    <label for="barcodeInput" class="form-label"><?= htmlspecialchars(t('Barcode')) ?></label>
                    <input type="text" class="form-control" id="barcodeInput" placeholder="<?= htmlspecialchars(t('Scan or enter barcode')) ?>" autofocus>
                    <small class="text-muted"><?= htmlspecialchars(t('Press Enter after scanning or typing')) ?></small>
                </div>
                <div id="barcodeResult" class="d-none">
                    <!-- Barcode scan result will be shown here -->
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><?= htmlspecialchars(t('Close')) ?></button>
                <button type="button" class="btn btn-success" onclick="addScannedItem()"><?= htmlspecialchars(t('Add Item')) ?></button>
            </div>
        </div>
    </div>
</div>



<?php require_once ROOT_DIR . '/includes/sales_unlinked_lines_js.php'; ?>
<script src="<?= getUrl('assets/js/warehouse-project-filter.js') ?>"></script>
<?php require ROOT_DIR . '/includes/line_price_terms_js.php'; ?>
<?php require ROOT_DIR . '/includes/sales_line_extras_js.php'; ?>
<script>
const SOC_I18N = {
    warehouseChanged: <?= json_encode(wLabel('Warehouse Changed', 'Shop Changed')) ?>,
    itemsMayNotBeAvailable: <?= json_encode(wLabel('Please note that already added items might not be available in the new warehouse. You should verify your items.', 'Please note that already added items might not be available in the new shop. You should verify your items.')) ?>,
    selectWarehouseFirst: <?= json_encode(wLabel('Select a warehouse first', 'Select a shop first')) ?>,
    noPosForWarehouse: <?= json_encode(wLabel('No POs found for this warehouse', 'No POs found for this shop')) ?>,
    selectWarehouseFirstPlaceholder: <?= json_encode(wLabel('Select warehouse first...', 'Select shop first...')) ?>,
    selectWarehouse: <?= json_encode(wLabel('Select Warehouse', 'Select Shop')) ?>,
    selectWarehouseBeforeSearch: <?= json_encode(wLabel('Please select a warehouse / delivery point before searching for products.', 'Please select a shop / delivery point before searching for products.')) ?>,
};
let currentItemIndex = null;
let itemCount = 0;
let productsCache = [];
let currentWarehouseStockMap = {}; // product_id -> available qty (warehouse)
let poAllowedProductIds = null; // Set<number> when PO selected
let poAllowedNames = null; // Set<string> (lowercase) when PO items have no product_id
// BMS VAT standard: only 0% and 18% allowed.
let taxRates = [
    { rate_id: 0, rate_name: 'No Tax', rate_percentage: 0 },
    { rate_id: 1, rate_name: 'VAT 18%', rate_percentage: 18 }
];

$(document).ready(function() {
    // Log Activity
    const typeLabel = <?= $is_quote ? "'Quotation'" : "'Sales Order'" ?>;
    logReportAction('View ' + typeLabel + ' Create Page', 'User opened the page to create a new ' + typeLabel);
    
    // Add first item row if not editing
    <?php if ($sales_order_id == 0 && !$quote_id): ?>
    addItemRow();
    <?php endif; ?>
    
    // Load customer info if customer is already selected
    if ($('#customer_id').val()) {
        loadCustomerInfo(true);
    }
    
    // Hide search results when clicking outside
    $(document).on('click', function(e) {
        if (!$(e.target).closest('.item-name, #productSearchResults').length) {
            $('#productSearchResults').hide();
        }
    });

    // Handle ESC key to hide search results
    $(document).on('keydown', function(e) {
        if (e.key === 'Escape') {
            $('#productSearchResults').hide();
        }
    });
    
    // Load existing items if editing
    <?php if ($sales_order_id > 0 && !empty($existing_items)): ?>
    loadQuoteItems(<?= json_encode($existing_items) ?>);
    <?php endif; ?>

    // Load quote items if quote is provided
    <?php if ($quote && count($quote_items) > 0): ?>
    loadQuoteItems(<?= json_encode($quote_items) ?>);
    <?php endif; ?>
    
    // Form submission
    $('#salesOrderForm').on('submit', function(e) {
        e.preventDefault();
        <?php if ($sales_order_id > 0 && $sales_order): ?>
        // When editing, preserve the current status
        bmsConfirmUnlinkedLines(() => createSalesOrder('<?= $sales_order['status'] ?>'));
        <?php else: ?>
        bmsConfirmUnlinkedLines(() => createSalesOrder('pending'));
        <?php endif; ?>
    });
    
    // Load products if warehouse is already selected
    const initialWarehouseId = $('#warehouse_id').val();
    if (initialWarehouseId) {
        // No need to load full cache, we will search on demand
    }
    
    // Auto-focus barcode input when modal opens
    $('#barcodeScannerModal').on('shown.bs.modal', function() {
        $('#barcodeInput').focus();
    });
    
    // Handle barcode input
    $('#barcodeInput').on('keypress', function(e) {
        if (e.key === 'Enter') {
            e.preventDefault();
            handleBarcodeInput($(this).val());
        }
    });
    
    // Update currency symbol
    $('#currency').change(function() {
        updateCurrencySymbol();
    });
    
    // Calculate totals when quantities or prices change
    $(document).on('input change', '.item-quantity, .item-price, .item-tax, .item-discount, .item-discount-type', function() {
        // Typing a discount turns "Apply Order Discount" on, so what is shown is what is saved.
        if ($(this).hasClass('item-discount') && parseFloat($(this).val()) > 0) $('#apply_discount').prop('checked', true);
        const index = $(this).closest('tr').data('index');
        calculateItemTotal(index);
        calculateTotals();
    });
    <?php if ($is_service_doc): ?>
    toggleServiceOrderMode();
    calculateTotals();
    <?php endif; ?>

    // Re-load product cache when warehouse changes
    $('#warehouse_id').on('change', function() {
        const warehouseId = $(this).val();
        
        // Clear current items or at least warn the user that they might not be valid for the new warehouse
        if ($('#itemsBody tr').length > 0 && $('.item-product-id').filter(function() { return $(this).val() !== ""; }).length > 0) {
             Swal.fire({
                icon: 'warning',
                title: SOC_I18N.warehouseChanged,
                text: SOC_I18N.itemsMayNotBeAvailable,
                toast: true,
                position: 'top-end',
                showConfirmButton: false,
                timer: 5000
            });
        }
        
        // Enable/disable product inputs based on warehouse selection
        toggleProductInputs(warehouseId);

        // Clear PO selection and reset stock map
        currentWarehouseStockMap = {};
        poAllowedProductIds = null;
        poAllowedNames = null;
    });
    
    // Shared Project → Warehouse cascade (assets/js/warehouse-project-filter.js)
    bindWarehouseToProject({
        onFiltered: function (cleared) {
            if (cleared) toggleProductInputs('');
            // Clear PO field when the project (and thus warehouse list) changes
            $('#po_no').val('');
            $('#poSearchResults').hide();
            currentWarehouseStockMap = {};
            poAllowedProductIds = null;
            poAllowedNames = null;
        }
    });

    // Initialize with default tax rates (you can load from API)
    loadTaxRates();
});

// --- Payment Terms toggle (in-place swap) ---
function toggleCustomPaymentTerms() {
    const val = $('#payment_terms_select').val();
    if (val === 'other') {
        // Disable select name so it doesn't submit
        $('#payment_terms_select').removeAttr('name').hide();
        // Show text input (it carries name="payment_terms")
        $('#payment_terms_text_wrap').show();
        $('#payment_terms_text').val('').focus();
    } else {
        // Restore name on select
        $('#payment_terms_select').attr('name', 'payment_terms').show();
        $('#payment_terms_text_wrap').hide();
        $('#payment_terms_text').val('');
    }
}

function revertPaymentTermsToDropdown() {
    $('#payment_terms_select').val('').attr('name', 'payment_terms').show();
    $('#payment_terms_text_wrap').hide();
    $('#payment_terms_text').val('');
}

// --- PO Number search ---
let poSearchTimer;
function searchPOByWarehouse(term) {
    const warehouseId = $('#warehouse_id').val();
    const resultsDiv = $('#poSearchResults');

    if (!warehouseId) {
        resultsDiv.html('<a class="list-group-item list-group-item-action text-muted disabled">' + SOC_I18N.selectWarehouseFirst + '</a>').show();
        return;
    }

    clearTimeout(poSearchTimer);
    poSearchTimer = setTimeout(() => {
        resultsDiv.html('<a class="list-group-item"><span class="spinner-border spinner-border-sm"></span> <?= htmlspecialchars(t('Loading...')) ?></a>').show();
        $.ajax({
            url: '<?= getUrl('/api/account/get_pos_by_warehouse.php') ?>',
            type: 'GET',
            data: { warehouse_id: warehouseId, search: term },
            dataType: 'json',
            success: function(response) {
                resultsDiv.empty();
                if (response.success && response.data.length > 0) {
                    response.data.forEach(po => {
                        const badge = `<span class="badge bg-secondary ms-1">${po.status}</span>`;
                        resultsDiv.append(
                            $('<a class="list-group-item list-group-item-action py-1"></a>')
                                .html(`<strong>${po.order_number}</strong>${badge}<br><small class="text-muted">${po.supplier_name || ''} &mdash; ${po.order_date}</small>`)
                                .on('click', function() {
                                    $('#po_no').val(po.order_number);
                                    resultsDiv.hide();
                                    loadItemsFromPO(po.order_number);
                                })
                        );
                    });
                } else {
                    resultsDiv.html('<a class="list-group-item text-muted disabled">' + SOC_I18N.noPosForWarehouse + '</a>');
                }
                resultsDiv.show();
            },
            error: function() {
                resultsDiv.html('<a class="list-group-item text-danger disabled"><?= htmlspecialchars(t('Error loading POs')) ?></a>').show();
            }
        });
    }, 300);
}

function loadItemsFromPO(orderNumber) {
    const warehouseId = $('#warehouse_id').val();
    if (!warehouseId) return;
    if (!orderNumber) return;

    Swal.fire({
        title: <?= tj('Loading PO items...') ?>,
        allowOutsideClick: false,
        didOpen: () => Swal.showLoading()
    });

    $.ajax({
        url: '<?= getUrl('/api/account/get_po_items.php') ?>',
        type: 'GET',
        data: { warehouse_id: warehouseId, order_number: orderNumber },
        dataType: 'json',
        success: function(res) {
            if (!res.success) {
                Swal.fire({ icon: 'error', title: <?= tj('Error') ?>, text: res.message || <?= tj('Failed to load PO items') ?> });
                return;
            }

            const items = (res.data && res.data.items) ? res.data.items : [];
            if (!items.length) {
                Swal.fire({ icon: 'warning', title: <?= tj('No Items') ?>, text: <?= tj('This PO has no items.') ?> });
                return;
            }

            // Reset items table and load PO items.
            $('#itemsBody').empty();
            itemCount = 0;
            currentWarehouseStockMap = {};
            poAllowedProductIds = new Set();
            poAllowedNames = new Set();

            items.forEach(it => {
                const product = {
                    product_id: it.product_id,
                    product_name: it.product_name,
                    sku: it.sku,
                    unit: it.unit,
                    quantity: parseFloat(it.po_quantity || 1),
                    unit_price: parseFloat(it.selling_price || 0),
                    selling_price: parseFloat(it.selling_price || 0),
                    tax_rate: parseFloat(it.tax_rate || 0)
                };
                if (product.product_id) {
                    currentWarehouseStockMap[String(product.product_id)] = parseFloat(it.current_stock || 0);
                    poAllowedProductIds.add(parseInt(product.product_id, 10));
                } else if (product.product_name) {
                    poAllowedNames.add(String(product.product_name).toLowerCase().trim());
                }
                addItemRow(product);
            });

            calculateTotals();
            updateSerialNumbers();
            Swal.fire({
                icon: 'success',
                title: <?= tj('PO Items Loaded') ?>,
                text: items.length + ' item(s) loaded. You can adjust quantities before saving.',
                confirmButtonText: <?= tj('OK') ?>
            });
        },
        error: function() {
            Swal.fire({ icon: 'error', title: <?= tj('Error') ?>, text: <?= tj('Failed to load PO items (network/server error).') ?> });
        }
    });
}

// Hide PO results on outside click
$(document).on('click', function(e) {
    if (!$(e.target).closest('#po_no, #poSearchResults, .btn').length) {
        $('#poSearchResults').hide();
    }
});

function loadTaxRates() {
    // Load tax rates from API; filter to BMS standard {0%, 18%} client-side.
    // get_tax_rates.php is shared with other modules so we filter at the consumer.
    $.ajax({
        url: '<?= getUrl('/api/account/get_tax_rates.php') ?>',
        type: 'GET',
        success: function(response) {
            if (response.success) {
                taxRates = (response.data || []).filter(r => {
                    const p = parseFloat(r.rate_percentage);
                    return p === 0 || p === 18;
                });
            }
        },
        error: function(error) {
            console.error('Error loading tax rates:', error);
            // Use default tax rates
        }
    });
}

function addItemRow(product = null) {
    const index = itemCount++;
    const currency = $('#currency').val();
    
    const html = `
        <tr id="item-row-${index}" data-index="${index}">
            <td class="item-serial text-center fw-bold text-muted"></td>
            <td>
                <div class="input-group">
                    <input type="text" class="form-control item-name" 
                           name="items[${index}][product_name]" 
                           placeholder="<?= htmlspecialchars(t('Type to search product...')) ?>" required
                           oninput="openProductSearch(${index}, this.value)"
                           onclick="openProductSearch(${index}, this.value)"
                           style="cursor: text; background-color: #fff;"
                           autocomplete="off"
                           value="${product ? product.product_name : ''}">
                    <button type="button" class="btn btn-outline-secondary" 
                            onclick="openProductSearch(${index})">
                        <i class="bi bi-search"></i>
                    </button>
                </div>
                <input type="hidden" class="item-product-id" 
                       name="items[${index}][product_id]" 
                       value="${product ? product.product_id : ''}">
                <textarea class="form-control item-description mt-1 d-none" name="items[${index}][description]" rows="3"
                          placeholder="<?= htmlspecialchars(t('Description — printed on the order')) ?>"></textarea>
            </td>
            <td class="inv-col svc-hide">
                <input type="text" class="form-control item-sku"
                       name="items[${index}][sku]"
                       placeholder="SKU" readonly
                       value="${product ? product.sku || '' : ''}">
            </td>
            <td>
                <input type="number" class="form-control item-quantity"  
                       name="items[${index}][quantity]" 
                       min="0.001" step="0.001" value="${product ? (product.quantity || 1) : 1}" required>
            </td>
            <td class="inv-col svc-hide">
                <input type="text" class="form-control item-unit" name="items[${index}][unit]"
                       value="${product ? (product.unit || 'pcs') : 'pcs'}" readonly>
            </td>
            <td>
                <div class="input-group">
                    <span class="input-group-text currency-symbol">${currency}</span>
                    <input type="number" class="form-control item-price" 
                           name="items[${index}][unit_price]" 
                           min="0" step="0.01" value="${product ? (product.unit_price || product.selling_price || 0) : 0}" required>
                </div>
            </td>
            <td>
                <select class="form-select item-tax" name="items[${index}][tax_rate]">
                    ${taxRates.map(rate => `
                        <option value="${rate.rate_percentage}" ${product && product.tax_rate == rate.rate_percentage ? 'selected' : ''}>
                            ${rate.rate_name} (${rate.rate_percentage}%)
                        </option>
                    `).join('')}
                </select>
            </td>
            <td>
                <div class="input-group flex-nowrap">
                    <input type="number" class="form-control item-discount"
                           name="items[${index}][discount_percent]"
                           min="0" max="100" step="0.01" value="${product ? (product.discount_value ?? product.discount_percent ?? 0) : 0}">
                    <span class="input-group-text">%</span>
                </div>
            </td>
            <td class="item-total-col">
                <span class="item-total">0.00</span>
                <span class="ms-1 currency-symbol">${currency}</span>
            </td>
            <td>
                <button type="button" class="btn btn-sm btn-danger" onclick="removeItemRow(${index})">
                    <i class="bi bi-trash"></i>
                </button>
            </td>
        </tr>
    `;
    
    $('#itemsBody').append(html);
    // Discount as % or a fixed amount (System Settings default; a saved line keeps its own).
    BmsLineDiscount.enhance($(`#item-row-${index}`), { type: product ? product.discount_type : null });
    if (product && product.description) $(`#item-row-${index} .item-description`).val(product.description);
    if (product) BmsLineDesc.show($(`#item-row-${index}`), parseInt(product.is_service || 0, 10) === 1);
    if (product && product.tax_rate != null) selectTaxRate($(`#item-row-${index} .item-tax`), product.tax_rate);
    if (product) {
        BmsLineTerms.attach($(`#item-row-${index}`), product, {
            savedTermId: product.price_term_id || null, savedTermLabel: product.price_term_label || '',
            keepPrice: !!product.price_term_id,
            onChange: () => { calculateItemTotal(index); calculateTotals(); }
        });
    }
    
    // Calculate initial total
    calculateItemTotal(index);
    calculateTotals();
    updateSerialNumbers();
    
    // Enable/disable based on warehouse
    toggleProductInputs($('#warehouse_id').val());
    
    return index;
}

function updateSerialNumbers() {
    $('#itemsBody tr').each(function(i) {
        $(this).find('.item-serial').text(i + 1);
    });
}

function toggleServiceOrderMode() {
    const isService = $('#is_service_order').is(':checked');
    // Service mode: no SKU / Unit columns (header and rows together).
    $('#itemsTable').toggleClass('svc-mode', isService);
    if (isService) {
        $('#warehouse_container').hide();
        $('#warehouse_id').prop('required', false).val('');
        $('.price-col-header').text(<?= tj('Amount') ?>);
        $('#addItemBtnText').text(<?= tj('Add Service') ?>);
        $('#totalSummaryLabel').html(''+<?= tj('Total Amount:') ?>+' <span id="totalAmountSummary">0.00</span> <span class="currency-symbol">' + $('#currency').val() + '</span>');
    } else {
        $('#warehouse_container').show();
        $('#warehouse_id').prop('required', true);
        $('.price-col-header').text(<?= tj('Unit Price') ?>);
        $('#addItemBtnText').text(<?= tj('Add Item') ?>);
        $('#totalSummaryLabel').html(''+<?= tj('Total Quantity:') ?>+' <span id="totalQuantity">0.000</span>');
    }

    toggleProductInputs($('#warehouse_id').val() || (isService ? 'SERVICE' : ''));
}

function toggleProductInputs(warehouseId) {
    const isService = $('#is_service_order').is(':checked');
    const isEnabled = (warehouseId && warehouseId !== "") || isService;
    $('.item-name').prop('disabled', !isEnabled);
    if (!isEnabled) {
        $('.item-name').attr('placeholder', SOC_I18N.selectWarehouseFirstPlaceholder);
    } else {
        $('.item-name').attr('placeholder', <?= tj('Type to search product...') ?>);
    }
}

let searchTimer;
function openProductSearch(index, term) {
    const isService = $('#is_service_order').is(':checked');
    const warehouseId = $('#warehouse_id').val();
    
    if (!warehouseId && !isService) {
        Swal.fire({
            icon: 'warning',
            title: SOC_I18N.selectWarehouse,
            text: SOC_I18N.selectWarehouseBeforeSearch
        });
        return;
    }

    currentItemIndex = index;
    const input = $(`#item-row-${index} .item-name`);
    const offset = input.offset();
    
    // Position the results container
    $('#productSearchResults').css({
        top: offset.top + input.outerHeight() + 2,
        left: offset.left,
        width: Math.max(input.outerWidth() * 1.5, 600)
    });
    
    // Clear previous timer and search
    clearTimeout(searchTimer);
    searchTimer = setTimeout(() => {
        searchProducts(term);
    }, 300); // Debounce search
}

function searchProducts(term = '') {
    const tbody = $('#productsSearchBody');
    const warehouseId = $('#warehouse_id').val();
    
    $('#productSearchResults').show();
    const isService = $('#is_service_order').is(':checked');
    if (isService) {
        $('#productSearchResults .inv-col').hide();
    } else {
        $('#productSearchResults .inv-col').show();
    }
    
    tbody.html('<tr><td colspan="' + (isService ? '3' : '5') + '" class="text-center p-3"><div class="spinner-border spinner-border-sm text-primary"></div> <?= htmlspecialchars(t('Searching...')) ?></td></tr>');
    
    $.ajax({
        url: '<?= getUrl('/api/account/get_products.php') ?>',
        type: 'GET',
        data: {
            active_only: true,
            warehouse_id: isService ? '' : warehouseId,
            project_id: isService ? ($('#project_id').val() || '0') : '',
            is_service: isService ? 1 : 0,
            search: term,
            is_selling: true
        },
        dataType: 'json',
        success: function(response) {
            tbody.empty();
            if (response.success && response.data && response.data.length > 0) {
                // Update local cache for the selected items to work
                let data = response.data;

                // If a PO is selected, only show products/items that were created under that PO.
                const poSelected = String($('#po_no').val() || '').trim() !== '';
                if (poSelected && (poAllowedProductIds instanceof Set || poAllowedNames instanceof Set)) {
                    data = data.filter(p => {
                        const pidOk = (poAllowedProductIds instanceof Set) && p.product_id && poAllowedProductIds.has(parseInt(p.product_id, 10));
                        const nameOk = (poAllowedNames instanceof Set) && p.product_name && poAllowedNames.has(String(p.product_name).toLowerCase().trim());
                        return pidOk || nameOk;
                    });
                }

                productsCache = data;
                
                if (data.length === 0) {
                    tbody.append(`<tr><td colspan="${isService ? '3' : '5'}" class="text-center text-danger p-3">${isService ? <?= tj('No services available for the selected PO') ?> : <?= tj('No products available for the selected PO') ?>}</td></tr>`);
                    return;
                }

                data.forEach(product => {
                    tbody.append(`
                        <tr onclick="selectProduct(${product.product_id})" style="cursor: pointer;">
                            <td>
                                <strong>${product.product_name}</strong><br>
                                <small class="text-muted ${isService ? 'd-none' : ''}">${product.sku || 'No SKU'}</small>
                            </td>
                            <td class="inv-col">${product.sku || 'N/A'}</td>
                            <td class="inv-col"><span class="badge ${parseFloat(product.current_stock) > 0 ? 'bg-success' : 'bg-danger'}">${product.current_stock || 0}</span></td>
                            <td>${formatCurrency(product.selling_price || 0)}</td>
                            <td>${parseFloat(product.sales_tax_rate ?? product.tax_rate) || 0}%</td>
                        </tr>
                    `);
                });
                if (isService) {
                    $('#productSearchResults .inv-col').hide();
                }
            } else {
                tbody.append(`<tr><td colspan="${isService ? '3' : '5'}" class="text-center text-danger p-3">${isService ? <?= tj('No services matching') ?> : <?= tj('No products matching') ?>} "${term}"</td></tr>`);
            }
        },
        error: function() {
            tbody.html('<tr><td colspan="5" class="text-center text-danger p-3"><?= htmlspecialchars(t('Error fetching products')) ?></td></tr>');
        }
    });
}

// Select the option matching a VAT rate; a registered rate outside the
// standard list is added rather than silently dropped to 0%.
function selectTaxRate($sel, rate) {
    const r = parseFloat(rate) || 0;
    let match = $sel.find('option').filter(function () { return parseFloat(this.value) === r; }).first();
    if (!match.length) match = $(`<option value="${r}">${r}%</option>`).appendTo($sel);
    $sel.val(match.val());
}

function selectProduct(productId) {
    const product = productsCache.find(p => p.product_id == productId);
    if (product) {
        const row = $(`#item-row-${currentItemIndex}`);
        row.find('.item-name').val(product.product_name);
        row.find('.item-product-id').val(product.product_id);
        row.find('.item-description').val(product.description || '');
        BmsLineDesc.show(row, parseInt(product.is_service || 0, 10) === 1);
        row.find('.item-sku').val(product.sku || '');
        row.find('.item-unit').val(product.unit || 'pcs');
        row.find('.item-price').val(product.selling_price || 0);
        selectTaxRate(row.find('.item-tax'), product.sales_tax_rate ?? product.tax_rate);
        const lptIdx = currentItemIndex;
        BmsLineTerms.attach(row, product, { onChange: () => { calculateItemTotal(lptIdx); calculateTotals(); } });
        
        $('#productSearchResults').hide();
        
        calculateItemTotal(currentItemIndex);
        calculateTotals();
        
        // Focus quantity field
        row.find('.item-quantity').focus();
    }
}

function calculateItemTotal(index) {
    const row = $(`#item-row-${index}`);
    const quantity = parseFloat(row.find('.item-quantity').val()) || 0;
    const price = parseFloat(row.find('.item-price').val()) || 0;
    // The line shows what will be saved: Apply Tax / Apply Order Discount switch them off.
    const taxRate = $('#apply_tax').is(':checked') ? (parseFloat(row.find('.item-tax').val()) || 0) : 0;

    const subtotal = quantity * price;
    const discountAmount = $('#apply_discount').is(':checked') ? BmsLineDiscount.amount(row, subtotal) : 0;
    const taxableAmount = subtotal - discountAmount;
    const taxAmount = taxableAmount * (taxRate / 100);
    const total = taxableAmount + taxAmount;
    
    row.find('.item-total').text(total.toFixed(2));
}

function calculateTotals() {
    let subtotal = 0;
    let taxTotal = 0;
    let discountTotal = 0;
    let totalItems = 0;
    let totalQuantity = 0;
    let applyTax = $('#apply_tax').is(':checked');
    let applyDiscount = $('#apply_discount').is(':checked');
    
    $('[id^="item-row-"]').each(function() {
        const quantity = parseFloat($(this).find('.item-quantity').val()) || 0;
        const price = parseFloat($(this).find('.item-price').val()) || 0;
        const taxRate = applyTax ? parseFloat($(this).find('.item-tax').val()) || 0 : 0;

        const itemSubtotal = quantity * price;
        const itemDiscount = applyDiscount ? BmsLineDiscount.amount($(this), itemSubtotal) : 0;
        calculateItemTotal($(this).data('index'));
        const taxableAmount = itemSubtotal - itemDiscount;
        const itemTax = taxableAmount * (taxRate / 100);
        
        subtotal += itemSubtotal;
        discountTotal += itemDiscount;
        taxTotal += itemTax;
        totalItems++;
        totalQuantity += quantity;
    });
    
    const shippingCost = parseFloat($('#shipping_cost').val()) || 0;
    const grandTotal = subtotal - discountTotal + taxTotal + shippingCost;
    
    // Update display
    $('#subtotal').text(subtotal.toFixed(2));
    $('#tax-total').text(taxTotal.toFixed(2));
    $('#discount-total').text(discountTotal.toFixed(2));
    $('#grand-total').text(grandTotal.toFixed(2));
    $('#totalItems').text(totalItems);
    $('#totalQuantity').text(totalQuantity.toFixed(3));
    
    // Update summary label if in service mode
    if ($('#is_service_order').is(':checked')) {
        $('#totalAmountSummary').text(subtotal.toFixed(2));
    }
    
    // Calculate average discount percentage
    const discountPercent = subtotal > 0 ? (discountTotal / subtotal * 100).toFixed(1) : 0;
    $('#discount-percent').text(discountPercent);
    
    // Update hidden fields
    $('#subtotal_hidden').val(subtotal.toFixed(2));
    $('#tax_hidden').val(taxTotal.toFixed(2));
    $('#discount_hidden').val(discountTotal.toFixed(2));
    $('#grand_total_hidden').val(grandTotal.toFixed(2));
}

function removeItemRow(index) {
    $(`#item-row-${index}`).remove();
    calculateTotals();
    updateSerialNumbers();
}

function clearAllItems() {
    Swal.fire({
        title: <?= tj('Clear All Items?') ?>,
        text: <?= tj('Are you sure you want to remove all items?') ?>,
        icon: 'warning',
        showCancelButton: true,
        confirmButtonText: <?= tj('Yes, Clear All') ?>,
        cancelButtonText: <?= tj('Cancel') ?>
    }).then((result) => {
        if (result.isConfirmed) {
            $('#itemsBody').empty();
            itemCount = 0;
            calculateTotals();
            addItemRow();
            updateSerialNumbers();
        }
    });
}

function updateCurrencySymbol() {
    const currency = $('#currency').val();
    $('.currency-symbol').text(currency);
}

function loadCustomerInfo(isInitialLoad = false) {
    const customerId = $('#customer_id').val();
    if (!customerId) {
        $('#customerInfoCard').hide();
        return;
    }
    
    const selectedOption = $('#customer_id option:selected');
    const paymentTerms = selectedOption.data('payment-terms');
    const currency = selectedOption.data('currency');
    const creditLimit = selectedOption.data('credit-limit');
    
    // Update form fields only if not the initial load in edit mode
    if (!isInitialLoad) {
        if (paymentTerms) {
            $('#payment_terms').val(paymentTerms);
            // If the value wasn't set (not in dropdown), use 'other'
            if ($('#payment_terms').val() !== paymentTerms && paymentTerms !== "") {
                $('#payment_terms').val('other');
                $('#custom_payment_terms').val(paymentTerms);
            }
            toggleCustomPaymentTerms();
        }
        if (currency) {
            $('#currency').val(currency);
            updateCurrencySymbol();
        }
    }
    
    $.ajax({
        url: '<?= getUrl('/api/account/get_customer.php') ?>',
        type: 'GET',
        data: { id: customerId },
        dataType: 'json',
        success: function(response) {
            if (response.success) {
                const customer = response.data;
                let html = `
                    <div class="row">
                        <div class="col-md-6">
                            <p><strong>${customer.customer_name}</strong></p>
                            ${customer.company_name ? `<p><?= htmlspecialchars(t('Company:')) ?> ${customer.company_name}</p>` : ''}
                            ${customer.phone ? `<p><?= htmlspecialchars(t('Phone:')) ?> ${customer.phone}</p>` : ''}
                            ${customer.email ? `<p><?= htmlspecialchars(t('Email:')) ?> ${customer.email}</p>` : ''}
                        </div>
                        <div class="col-md-6">
                            ${customer.address ? `<p><?= htmlspecialchars(t('Address:')) ?> ${customer.address}</p>` : ''}
                            ${customer.city ? `<p><?= htmlspecialchars(t('City:')) ?> ${customer.city}</p>` : ''}
                            ${customer.country ? `<p><?= htmlspecialchars(t('Country:')) ?> ${customer.country}</p>` : ''}
                            <p><?= htmlspecialchars(t('Credit Limit:')) ?> ${formatCurrency(customer.credit_limit || 0)}</p>
                            <p><?= htmlspecialchars(t('Current Balance:')) ?> ${formatCurrency(customer.current_balance || 0)}</p>
                        </div>
                    </div>
                `;
                $('#customerInfoBody').html(html);
                $('#customerInfoCard').show();
                
                // Check credit limit
                const currentBalance = parseFloat(customer.current_balance) || 0;
                const creditLimit = parseFloat(customer.credit_limit) || 0;
                const grandTotal = parseFloat($('#grand_total_hidden').val()) || 0;
                
                if (creditLimit > 0 && (currentBalance + grandTotal) > creditLimit) {
                    Swal.fire({
                        icon: 'warning',
                        title: <?= tj('Credit Limit Warning') ?>,
                        text: <?= tj('Order amount exceeds customer\'s credit limit. Credit Limit: {0}, Current Balance: {1}, Order Total: {2}') ?>.replace('{0}', formatCurrency(creditLimit)).replace('{1}', formatCurrency(currentBalance)).replace('{2}', formatCurrency(grandTotal)),
                        confirmButtonText: <?= tj('Continue Anyway') ?>,
                        showCancelButton: true
                    });
                }
            }
        },
        error: function(error) {
            console.error('Error loading customer info:', error);
        }
    });
}

function formatCurrency(amount) {
    const currency = $('#currency').val();
    const number = parseFloat(amount);

    return currency + ' ' + (isNaN(number) ? '0.00' : number.toFixed(2));
}


function loadQuoteItems(quoteItems) {
    // Clear existing items
    $('#itemsBody').empty();
    itemCount = 0;
    
    // Add quote items
    quoteItems.forEach(item => {
        addItemRow(item);
    });
}

function scanBarcode() {
    $('#barcodeScannerModal').modal('show');
}

function handleBarcodeInput(barcode) {
    if (!barcode.trim()) return;
    
    // Search for product by barcode
    const product = productsCache.find(p => p.barcode && p.barcode === barcode);
    
    if (product) {
        // Show product found
        $('#barcodeResult').removeClass('d-none').html(`
            <div class="alert alert-success">
                <strong><?= htmlspecialchars(t('Product Found:')) ?></strong> ${product.product_name}<br>
                <small><?= htmlspecialchars(t('SKU:')) ?> ${product.sku || 'N/A'} | <?= htmlspecialchars(t('Price:')) ?> ${formatCurrency(product.selling_price || 0)}</small>
            </div>
        `);
        
        // Add item with this product
        const index = addItemRow(product);
        $('#barcodeScannerModal').modal('hide');
        
        // Focus on quantity field of new item
        setTimeout(() => {
            $(`#item-row-${index} .item-quantity`).focus();
        }, 100);
        
    } else {
        $('#barcodeResult').removeClass('d-none').html(`
            <div class="alert alert-warning">
                <strong><?= htmlspecialchars(t('Product Not Found')) ?></strong><br>
                <small>${<?= tj('Barcode "{0}" not found in database.') ?>.replace('{0}', barcode)}</small>
            </div>
        `);
    }
    
    $('#barcodeInput').val('');
}

function addScannedItem() {
    const barcode = $('#barcodeInput').val();
    if (barcode) {
        handleBarcodeInput(barcode);
    }
}

function createSalesOrder(status = 'pending') {
    // Validate form — full validation now that 'draft' (relaxed) is removed.
    if (!validateForm(false)) {
        return;
    }
    
    const formData = new FormData($('#salesOrderForm')[0]);
    formData.append('status', status);
    
    // Get items data
    const items = [];
    $('[id^="item-row-"]').each(function() {
        const item = {
            product_id: $(this).find('.item-product-id').val(),
            description: $(this).find('.item-description').val() || '',
            product_name: $(this).find('.item-name').val(),
            sku: $(this).find('.item-sku').val(),
            quantity: $(this).find('.item-quantity').val(),
            unit: $(this).find('.item-unit').val(),
            unit_price: $(this).find('.item-price').val(),
            // What the summary shows is what is saved: Apply Tax / Apply Order Discount off = none.
            tax_rate: $('#apply_tax').is(':checked') ? $(this).find('.item-tax').val() : 0,
            price_term_id: BmsLineTerms.value($(this))
        };
        Object.assign(item, $('#apply_discount').is(':checked')
            ? BmsLineDiscount.payload($(this))
            : { discount_type: 'percent', discount_value: 0, discount_percent: 0 });
        
        if (item.product_name && item.quantity) {
            items.push(item);
        }
    });
    
    // Add items to form data
    formData.append('items', JSON.stringify(items));
    
    // Before saving, warn if any quantity exceeds available warehouse stock
    const warehouseId = $('#warehouse_id').val();
    const isService = $('#is_service_order').is(':checked');

    const proceedSave = () => {
        // Show loading state on ALL action buttons
        const submitBtn = $('button[type="submit"], .btn-primary, .btn-outline-primary').filter(':visible');
        const clickedBtn = $('button[type="submit"]');
        const originalText = clickedBtn.html();
        submitBtn.prop('disabled', true);
        clickedBtn.html('<span class="spinner-border spinner-border-sm"></span> '+<?= tj('Saving...') ?>+'');

        $.ajax({
            url: '<?= getUrl('/api/account/save_sales_order.php') ?>',
            type: 'POST',
            data: formData,
            processData: false,
            contentType: false,
            dataType: 'json',
            timeout: 30000, // 30 second timeout
            success: function(response) {
                if (response.success) {
                    Swal.fire({
                        icon: 'success',
                        title: <?= tj('Success') ?>,
                        text: response.message,
                        confirmButtonColor: '#28a745',
                        confirmButtonText: <?= tj('OK') ?>
                    }).then(() => {
                        const projectId = <?= (int)$origin_project_id ?>;
                        if (projectId > 0) {
                            window.location.href = '<?= getUrl('project_view') ?>?id=' + projectId;
                        } else {
                            window.location.href = '<?= $is_quote ? getUrl('quotations') : getUrl('sales_orders') ?>';
                        }
                    });
                } else {
                    Swal.fire({
                        icon: 'error',
                        title: <?= tj('Error') ?>,
                        text: response.message || <?= tj('Failed to save order.') ?>
                    });
                    submitBtn.prop('disabled', false);
                    clickedBtn.html(originalText);
                }
            },
            error: function(xhr, status, error) {
                let errorMsg = 'An error occurred. Please try again.';
                if (status === 'timeout') {
                    errorMsg = 'Request timed out. Please check your connection and try again.';
                } else if (xhr.responseJSON && xhr.responseJSON.message) {
                    errorMsg = xhr.responseJSON.message;
                } else if (xhr.responseText) {
                    try {
                        const resp = JSON.parse(xhr.responseText);
                        if (resp.message) errorMsg = resp.message;
                    } catch(e) {
                        console.error('Response:', xhr.responseText);
                    }
                }
                Swal.fire({
                    icon: 'error',
                    title: <?= tj('Error') ?>,
                    text: errorMsg
                });
                submitBtn.prop('disabled', false);
                clickedBtn.html(originalText);
                console.error('Save error:', status, error);
            }
        });
    };

    if (!isService && warehouseId) {
        $.ajax({
            url: '<?= getUrl('/api/account/check_stock.php') ?>',
            type: 'POST',
            data: { warehouse_id: warehouseId, items: JSON.stringify(items) },
            dataType: 'json',
            success: function(res) {
                if (!res.success) {
                    Swal.fire({ icon: 'error', title: <?= tj('Stock Check Failed') ?>, text: res.message || <?= tj('Unable to verify stock.') ?> });
                    return;
                }
                if (res.ok) {
                    proceedSave();
                    return;
                }

                const list = (res.shortages || []).map(s =>
                    `<li><b>${escapeHtml(s.product_name)}</b> ${<?= tj('(available: {0}, requested: {1})') ?>.replace('{0}', () => (s.available)).replace('{1}', () => (s.requested))}</li>`
                ).join('');

                Swal.fire({
                    icon: 'warning',
                    title: <?= tj('Insufficient Stock') ?>,
                    html: `<p><?= htmlspecialchars(t('Please reduce quantities before continuing:')) ?></p><ul style="text-align:left;">${list}</ul>`,
                    confirmButtonText: <?= tj('OK') ?>
                });
            },
            error: function() {
                Swal.fire({ icon: 'error', title: <?= tj('Stock Check Failed') ?>, text: <?= tj('Unable to verify stock (network/server error).') ?> });
            }
        });
    } else {
        proceedSave();
    }
}

function escapeHtml(str) {
    return String(str ?? '').replace(/[&<>"']/g, function(m) {
        return ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#039;'}[m]);
    });
}

function saveAsQuote() {
    if (!validateForm()) {
        return;
    }
    // 'draft' was removed from the sales_orders enum; legacy quote flow now
    // saves as 'pending' (real quotation lifecycle lives in app/bms/sales/quotations/).
    createSalesOrder('pending');
}

function validateForm(isDraft = false) {
    if (BmsLineTerms.missing($('#itemsBody')).length) {
        Swal.fire({ icon: 'warning', title: <?= json_encode(t('Choose a term')) ?>, text: <?= json_encode(t('A service on this document is priced by term. Choose its term before saving.')) ?> });
        return false;
    }
    let overDiscount = '';
    $('[id^="item-row-"]').each(function () {
        const gross = (parseFloat($(this).find('.item-quantity').val()) || 0) * (parseFloat($(this).find('.item-price').val()) || 0);
        if (!overDiscount && BmsLineDiscount.overLimit($(this), gross)) overDiscount = $(this).find('.item-name').val() || 'a line';
    });
    if (overDiscount) {
        Swal.fire({ icon: 'warning', title: <?= tj('Discount too large') ?>, text: <?= tj('The discount on "{0}" is more than the line amount.') ?>.replace('{0}', overDiscount) });
        return false;
    }
    // Check if at least one item is added
    if ($('[id^="item-row-"]').length === 0) {
        Swal.fire({
            icon: 'warning',
            title: <?= tj('No Items') ?>,
            text: <?= tj('Please add at least one item to the order.') ?>
        });
        return false;
    }
    
    // Check if all items have valid data
    let hasValidItems = false;
    $('[id^="item-row-"]').each(function() {
        const productName = $(this).find('.item-name').val();
        const quantity = $(this).find('.item-quantity').val();
        const price = $(this).find('.item-price').val();
        
        if (productName && quantity > 0 && price >= 0) {
            hasValidItems = true;
        }
    });
    
    if (!hasValidItems) {
        Swal.fire({
            icon: 'warning',
            title: <?= tj('Invalid Items') ?>,
            text: <?= tj('Please ensure all items have a name, quantity, and price.') ?>
        });
        return false;
    }
    
    // Check required fields
    const requiredFields = ['order_number', 'order_date', 'customer_id'];
    for (const field of requiredFields) {
        const value = $(`#${field}`).val();
        if (!value && !isDraft) {
            Swal.fire({
                icon: 'warning',
                title: <?= tj('Missing Information') ?>,
                text: <?= tj('Please fill in the {0} field.') ?>.replace('{0}', field.replace('_', ' '))
            });
            $(`#${field}`).focus();
            return false;
        }
    }
    
    return true;
}
</script>

<style>
.card {
    box-shadow: 0 0.125rem 0.25rem rgba(0, 0, 0, 0.075);
    background-color: white !important;
    border: 1px solid #dee2e6 !important;
}

.card-header.bg-light {
    background-color: #f8f9fa !important;
}

.table th {
    font-weight: 600;
    font-size: 0.9rem;
}
#itemsTable.svc-mode .svc-hide { display: none; }

#itemsTable input, #itemsTable select {
    font-size: 0.85rem;
}

#itemsTable .form-control {
    padding: 0.25rem 0.5rem;
}

.item-total {
    font-weight: bold;
    color: #198754;
}

.currency-symbol {
    font-weight: bold;
    color: #495057;
}

/* Floating product search */
.product-search-results {
    position: absolute;
    background: white;
    z-index: 9999;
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

/* Order summary */
#grand-total {
    font-size: 1.5rem;
    color: #198754;
}

/* Barcode scanner modal */
#barcodeScannerModal .modal-body {
    min-height: 200px;
}

/* Responsive adjustments */
@media (max-width: 768px) {
    .container-fluid {
        padding: 0.5rem;
    }
    
    .card-body {
        padding: 1rem;
    }
    
    .table-responsive {
        font-size: 0.85rem;
    }
    
    #itemsTable th, #itemsTable td {
        padding: 0.5rem;
    }
    
    #itemsTable th:nth-child(2),
    #itemsTable th:nth-child(6),
    #itemsTable th:nth-child(7),
    #itemsTable td:nth-child(2),
    #itemsTable td:nth-child(6),
    #itemsTable td:nth-child(7) {
        display: none;
    }
}

@media print {
    .navbar, .card-header .btn, .dropdown, 
    .modal, .fixed-bottom, .d-print-none {
        display: none !important;
    }
    
    .card {
        border: none;
        box-shadow: none;
    }
    
    .card-body {
        padding: 0;
    }
    
    table {
        width: 100% !important;
        font-size: 12px !important;
    }
}
</style>

<?php
// Include the footer
include("footer.php");

// Flush the buffer
ob_end_flush();
?>