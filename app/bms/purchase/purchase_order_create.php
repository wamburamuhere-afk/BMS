<?php
// File: purchase_order_create.php
// scope-audit: skip — create/edit form; new PO creation has no prior record to scope; edit is gated by assertScopeForRecord in api/account/save_purchase_order.php
require_once __DIR__ . '/../../../roots.php';

// Enforce permission BEFORE any output
autoEnforcePermission('purchase_orders');

includeHeader();

// Check if supplier or project is provided (optional deep link)
$supplier_id = isset($_GET['supplier']) ? intval($_GET['supplier']) : 0;
// Handle both 'project' and 'project_id' for better compatibility
$project_id = isset($_GET['project']) ? intval($_GET['project']) : (isset($_GET['project_id']) ? intval($_GET['project_id']) : 0);
// Origin context (URL only): where the user came FROM. Drives the post-save redirect so
// editing a project-linked PO from the general area does NOT jump into the project.
// The PO still keeps its own project link (the dropdown below uses $project_id) — unchanged.
$origin_project_id = $project_id;

// Dependencies from PDO
global $pdo;

// Scope: assigned project IDs for current user
$_poc_assigned = isAdmin() ? [] : array_values(array_filter(array_map('intval', $_SESSION['scope']['projects'] ?? [])));

// Get warehouse locations — scoped by project for non-admins (shared helper)
require_once ROOT_DIR . '/core/warehouse_scope.php';
$warehouses = warehousesForSelect($pdo);

// Get suppliers for dropdown — scoped by project for non-admins
if (isAdmin()) {
    $suppliers = $pdo->query("SELECT supplier_id, supplier_name, company_name, currency, payment_terms FROM suppliers WHERE status = 'active' ORDER BY supplier_name")->fetchAll(PDO::FETCH_ASSOC);
} elseif (!empty($_poc_assigned)) {
    $_poc_sph = implode(',', array_fill(0, count($_poc_assigned), '?'));
    $_poc_sstmt = $pdo->prepare("SELECT supplier_id, supplier_name, company_name, currency, payment_terms FROM suppliers WHERE status = 'active' AND (project_id IS NULL OR project_id IN ($_poc_sph)) ORDER BY supplier_name");
    $_poc_sstmt->execute($_poc_assigned);
    $suppliers = $_poc_sstmt->fetchAll(PDO::FETCH_ASSOC);
} else {
    $suppliers = $pdo->query("SELECT supplier_id, supplier_name, company_name, currency, payment_terms FROM suppliers WHERE status = 'active' AND project_id IS NULL ORDER BY supplier_name")->fetchAll(PDO::FETCH_ASSOC);
}

// Get tax rates — PO module is restricted to 0% (No Tax) and 18% (VAT).
// Other rates (5% reduced, 2% withholding) stay in the tax_rates table for
// other modules that may use them; this filter only narrows what the PO
// create/edit dropdowns show.
$tax_rates = $pdo->query("SELECT * FROM tax_rates WHERE status = 'active' AND rate_percentage IN (0, 18) ORDER BY rate_percentage")->fetchAll(PDO::FETCH_ASSOC);

// Get shipping methods
$shipping_methods = $pdo->query("SELECT * FROM shipping_methods WHERE status = 'active' ORDER BY method_name")->fetchAll(PDO::FETCH_ASSOC);

// TZS company: the same 5 currencies as before. Other company: only its own (core/currency.php).
$currencies = bmsDocumentCurrencies();

// Get projects if enabled. $enable_projects now reflects BOTH the
// superadmin's platform grant AND the tenant's own "Enable Projects Module"
// setting — see projectsModuleActive() (core/project_scope.php). Previously
// this checked only the tenant's own setting, so a tenant whose Projects
// module the platform had revoked could still see this field if their own
// setting happened to still be on.
$enable_projects = projectsModuleActive() ? 1 : 0;
$projects = projectsForSelect($pdo);

// Context-aware back navigation — short ?back=<tab> keeps URLs clean
$back_tab     = $_GET['back'] ?? '';
$from_project = $project_id > 0 && !empty($back_tab);
$back_url     = $from_project
    ? getUrl('project_view') . '?id=' . $project_id . '&tab=' . $back_tab
    : getUrl('purchase_orders');

// Pre-selected RFQ to auto-fill items on page load
$rfq_ref_id = isset($_GET['rfq_ref']) ? intval($_GET['rfq_ref']) : 0;

// When a specific project is selected, narrow suppliers to that project only
// (Warehouses are not filtered server-side; the JS rebuildPoWarehouses — backed by
//  the shared warehouse-project-filter.js rule — handles strict display:
//  project's warehouses only, or unassigned-only when none selected.)
if ($project_id > 0) {
    $stmt_pf = $pdo->prepare("SELECT supplier_id, supplier_name, company_name, currency, payment_terms FROM suppliers WHERE status='active' AND project_id = ? ORDER BY supplier_name");
    $stmt_pf->execute([$project_id]);
    $proj_sup = $stmt_pf->fetchAll(PDO::FETCH_ASSOC);
    if (!empty($proj_sup)) $suppliers = $proj_sup;

    // Lock projects list to this one so the dropdown shows only the current project
    $stmt_pfp = $pdo->prepare("SELECT project_id, project_name FROM projects WHERE project_id = ?");
    $stmt_pfp->execute([$project_id]);
    $projects = $stmt_pfp->fetchAll(PDO::FETCH_ASSOC);
}

// Check for edit mode
$edit_id = isset($_GET['edit']) ? intval($_GET['edit']) : (isset($_GET['id']) ? intval($_GET['id']) : 0);
$is_edit = $edit_id > 0;

// Pre-select warehouse from the RFQ so products load and prices auto-fill
$rfq_warehouse_id = 0;
if ($rfq_ref_id > 0 && !$is_edit) {
    $stmt_rw = $pdo->prepare("SELECT warehouse_id FROM rfq WHERE rfq_id = ? LIMIT 1");
    $stmt_rw->execute([$rfq_ref_id]);
    $rfq_warehouse_id = (int)($stmt_rw->fetchColumn() ?: 0);
}

$po_data = null;
$po_items = [];
$po_attachments = [];

if ($is_edit) {
    // Fetch PO main data
    $stmt = $pdo->prepare("SELECT * FROM purchase_orders WHERE purchase_order_id = ?");
    $stmt->execute([$edit_id]);
    $po_data = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($po_data) {
        // Override initial IDs for dropdown selections
        $supplier_id = $po_data['supplier_id'];
        $project_id  = $po_data['project_id'];
        
        // Fetch Items with Tax IDs (matching by percentage since table doesn't store rate_id)
        $stmt = $pdo->prepare("
            SELECT poi.*, tr.rate_id as tax_rate_id 
            FROM purchase_order_items poi 
            LEFT JOIN tax_rates tr ON poi.tax_rate = tr.rate_percentage AND tr.status = 'active'
            WHERE poi.purchase_order_id = ? 
            ORDER BY poi.item_id
        ");
        $stmt->execute([$edit_id]);
        $po_items = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Fetch Attachments
        $stmt = $pdo->prepare("SELECT * FROM purchase_order_attachments WHERE purchase_order_id = ?");
        $stmt->execute([$edit_id]);
        $po_attachments = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } else {
        $is_edit = false;
        $edit_id = 0;
    }
}
?>

<div class="container-fluid mt-4">
    <!-- Breadcrumbs & Header -->
    <nav aria-label="breadcrumb" class="mb-3 po-create-sticky-nav">
        <ol class="breadcrumb">
            <li class="breadcrumb-item"><a href="<?= getUrl('dashboard') ?>"><?= t('Dashboard') ?></a></li>
            <?php if ($from_project): ?>
            <li class="breadcrumb-item"><a href="<?= htmlspecialchars($back_url) ?>"><?= t('Project POs') ?></a></li>
            <?php else: ?>
            <li class="breadcrumb-item"><a href="<?= getUrl('purchase_orders') ?>"><?= t('Purchase Orders') ?></a></li>
            <?php endif; ?>
            <li class="breadcrumb-item active"><?= $is_edit ? t('Edit Order') : t('New Order') ?></li>
        </ol>
    </nav>

    <div class="row mb-4">
        <div class="col-12">
            <div class="d-flex flex-column flex-md-row justify-content-md-between align-items-md-center gap-2">
                <div>
                    <h2 class="fw-bold">
                        <i class="bi <?= $is_edit ? 'bi-pencil-square' : 'bi-cart-plus' ?> text-primary"></i>
                        <?= $is_edit ? t('Edit Purchase Order') : t('Create Purchase Order') ?>
                    </h2>
                    <p class="text-muted mb-0"><?= $is_edit ? t('Update existing purchase order details') : t('Issue a new purchase request to a supplier') ?></p>
                </div>
                <div class="d-flex flex-wrap gap-2 align-items-center">
                    <?php if ($from_project): ?>
                    <a href="<?= htmlspecialchars($back_url) ?>" class="btn btn-outline-primary">
                        <i class="bi bi-arrow-left"></i> <?= t('Back to Project') ?>
                    </a>
                    <?php elseif ($project_id > 0 && $enable_projects): ?>
                    <a href="<?= getUrl('project_view') ?>?id=<?= $project_id ?>&tab=procurement" class="btn btn-outline-primary">
                        <i class="bi bi-arrow-left"></i> <?= t('Back to Project') ?>
                    </a>
                    <?php else: ?>
                    <a href="<?= getUrl('purchase_orders') ?>" class="btn btn-outline-secondary">
                        <i class="bi bi-arrow-left"></i> <?= t('Back to List') ?>
                    </a>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>

    <!-- Main Creation Form -->
    <form id="purchaseOrderForm">
        <input type="hidden" name="purchase_order_id" value="<?= $edit_id ?>">
            <!-- Left Column: Order Details -->
            <div class="col-lg-12">
                <div class="card mb-4 shadow-sm">
                    <div class="card-header bg-primary text-white py-3">
                        <h5 class="mb-0"><i class="bi bi-info-circle me-2"></i> <?= t('Basic Information') ?></h5>
                    </div>
                    <div class="card-body p-4">
                        <div class="row g-4">
                            <!-- 1. Supplier -->
                            <div class="col-md-4">
                                <label class="form-label fw-semibold"><?= t('Supplier') ?> <span class="text-danger">*</span></label>
                                <select class="form-select select2-static" id="supplier_id" name="supplier_id" required>
                                    <option value=""><?= t('Select a supplier') ?></option>
                                    <?php foreach ($suppliers as $s): ?>
                                        <option value="<?= $s['supplier_id'] ?>"
                                            <?= $supplier_id == $s['supplier_id'] ? 'selected' : '' ?>
                                            data-currency="<?= $s['currency'] ?>"
                                            data-terms="<?= $s['payment_terms'] ?>">
                                            <?= htmlspecialchars($s['supplier_name']) ?> (<?= htmlspecialchars($s['company_name']) ?>)
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>

                            <!-- 2. Project (Optional / Locked when opened from project context) -->
                            <?php if ($enable_projects): ?>
                            <div class="col-md-4">
                                <?php if ($project_id > 0 && !$is_edit): ?>
                                <label class="form-label fw-semibold"><?= t('Project') ?></label>
                                <input type="hidden" name="project_id" id="project_id" value="<?= $project_id ?>">
                                <input type="text" class="form-control bg-light text-muted" value="<?= htmlspecialchars($projects[0]['project_name'] ?? '') ?>" readonly tabindex="-1">
                                <div class="form-text"><i class="bi bi-lock-fill me-1"></i><?= t('Locked to this project') ?></div>
                                <?php else: ?>
                                <label class="form-label fw-semibold"><?= t('Project') ?> <span class="text-muted small fw-normal">(<?= t('Optional') ?>)</span></label>
                                <select class="form-select select2-static" id="project_id" name="project_id">
                                    <option value=""><?= t('No Project') ?></option>
                                    <?php foreach ($projects as $proj): ?>
                                        <option value="<?= $proj['project_id'] ?>"
                                            <?= $project_id == $proj['project_id'] ? 'selected' : '' ?>>
                                            <?= htmlspecialchars($proj['project_name']) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                                <?php endif; ?>
                            </div>
                            <?php endif; ?>

                            <!-- 3. Warehouse -->
                            <div class="col-md-4">
                                <label class="form-label fw-semibold"><?= wLabel('Warehouse / Delivery Point', 'Shop / Delivery Point') ?> <span class="text-danger">*</span></label>
                                <select class="form-select select2-static" id="warehouse_id" name="warehouse_id" required>
                                    <option value=""><?= wLabel('Select Warehouse', 'Select Shop') ?></option>
                                    <?php foreach ($warehouses as $w): ?>
                                        <option value="<?= $w['warehouse_id'] ?>"
                                            data-project="<?= $w['project_id'] ?>"
                                            <?= ($is_edit && $po_data && $po_data['warehouse_id'] == $w['warehouse_id'])
                                                || (!$is_edit && $rfq_warehouse_id && $rfq_warehouse_id == $w['warehouse_id'])
                                                ? 'selected' : '' ?>>
                                            <?= htmlspecialchars($w['warehouse_name']) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>

                            <!-- Row 2: RFQ, Order Date, Expected Delivery -->
                            <div class="col-md-4" id="rfq_ref_div">
                                <label class="form-label fw-semibold"><?= t('RFQ Reference') ?> <span class="text-success small fw-normal">(<?= t('Optional — leave blank to skip') ?>)</span></label>
                                <select class="form-select select2-static" id="rfq_reference" name="rfq_reference">
                                    <option value=""><?= t('Select RFQ (Optional)') ?></option>
                                    <?php if ($is_edit && $po_data['rfq_id']): ?>
                                        <?php 
                                            $rfq_stmt = $pdo->prepare("SELECT rfq_number, rfq_date FROM rfq WHERE rfq_id = ?");
                                            $rfq_stmt->execute([$po_data['rfq_id']]);
                                            $rfq_info = $rfq_stmt->fetch();
                                        ?>
                                        <option value="<?= $po_data['rfq_id'] ?>" selected>
                                            <?= htmlspecialchars($rfq_info['rfq_number'] ?? '') ?> (<?= htmlspecialchars($rfq_info['rfq_date'] ?? '') ?>)
                                        </option>
                                    <?php endif; ?>
                                </select>
                                <div class="form-text text-muted"><?= t('RFQs matching selection') ?></div>
                            </div>

                            <div class="col-md-4">
                                <label class="form-label fw-semibold"><?= t('Order Date') ?> <span class="text-danger">*</span></label>
                                <input type="date" class="form-control" name="order_date" value="<?= $is_edit ? $po_data['order_date'] : date('Y-m-d') ?>" required>
                            </div>

                            <div class="col-md-4">
                                <label class="form-label fw-semibold"><?= t('Expected Delivery') ?></label>
                                <input type="date" class="form-control" name="expected_delivery_date" value="<?= ($is_edit && isset($po_data['expected_date'])) ? $po_data['expected_date'] : '' ?>">
                            </div>

                            <div class="col-md-4">
                                <label class="form-label fw-semibold"><?= t('Supplier Quote Reference') ?> <span class="text-muted small fw-normal">(<?= t('Optional') ?>)</span></label>
                                <input type="text" class="form-control" name="supplier_quote_ref"
                                       value="<?= $is_edit ? htmlspecialchars($po_data['supplier_quote_ref'] ?? '') : '' ?>"
                                       placeholder="<?= t('e.g. QUO-2026-0042') ?>">
                                <div class="form-text text-muted"><?= t("Supplier's own quotation number") ?></div>
                            </div>

                            <!-- Row 3: Currency & Payment Terms -->
                            <div class="col-md-6">
                                <label class="form-label fw-semibold"><?= t('Currency') ?> <span class="text-danger">*</span></label>
                                <select class="form-select select2-static" id="currency" name="currency" required>
                                    <?php foreach ($currencies as $code => $name): ?>
                                        <option value="<?= $code ?>" <?= ($is_edit && $po_data['currency'] == $code) ? 'selected' : '' ?>>
                                            <?= $code ?> - <?= t($name) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>

                            <div class="col-md-6">
                                <label class="form-label fw-semibold"><?= t('Payment Terms') ?></label>
                                <select class="form-select" id="payment_terms" name="payment_terms" onchange="togglePaymentTermsOther(this.value)">
                                    <option value="immediate" <?= ($is_edit && $po_data['payment_terms'] == 'immediate') ? 'selected' : '' ?>><?= t('Immediate') ?></option>
                                    <option value="net_15" <?= ($is_edit && $po_data['payment_terms'] == 'net_15') ? 'selected' : '' ?>><?= t('Net 15 Days') ?></option>
                                    <option value="net_30" <?= ($is_edit && $po_data['payment_terms'] == 'net_30') ? 'selected' : '' ?>><?= t('Net 30 Days') ?></option>
                                    <option value="net_60" <?= ($is_edit && $po_data['payment_terms'] == 'net_60') ? 'selected' : '' ?>><?= t('Net 60 Days') ?></option>
                                    <option value="other" <?= ($is_edit && !in_array($po_data['payment_terms'] ?? '', ['immediate','net_15','net_30','net_60'])) ? 'selected' : '' ?>><?= t('Other (Specify)') ?></option>
                                </select>
                                <div id="payment_terms_custom_div" class="input-group mt-1 <?= ($is_edit && !in_array($po_data['payment_terms'] ?? '', ['immediate','net_15','net_30','net_60'])) ? '' : 'd-none' ?>">
                                    <input type="text" class="form-control" id="payment_terms_input" name="payment_terms_custom"
                                           value="<?= $is_edit ? htmlspecialchars($po_data['payment_terms'] ?? '') : '' ?>" placeholder="<?= t('e.g. Net 45 Days, 50% Advance') ?>">
                                    <button type="button" class="btn btn-outline-secondary" onclick="resetPaymentTerms()" title="<?= t('Back to list') ?>"><i class="bi bi-x-lg"></i></button>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Items Section -->
                <div class="card mb-4 shadow-sm border-0">
                    <div class="card-header bg-light border-bottom py-3">
                        <div class="d-flex justify-content-between align-items-center">
                            <h5 class="mb-0 fw-bold"><i class="bi bi-list-task me-2 text-primary"></i> <?= t('Order Items') ?></h5>
                            
                        </div>
                    </div>
                    <div class="card-body p-0">
                        <div class="table-responsive">
                            <table class="table table-hover align-middle mb-0 bms-stack-mobile" id="itemsTable">
                                <thead class="bg-light text-uppercase small fw-bold">
                                    <tr>
                                        <th style="width: 50px;"><?= t('S/NO') ?></th>
                                        <th style="min-width: 300px;"><?= t('Product / Service') ?></th>
                                        <th style="width: 150px;"><?= t('Quantity') ?></th>
                                        <th style="width: 200px;"><?= t('Unit Price') ?></th>
                                        <th style="width: 200px;"><?= t('Tax Rate') ?></th>
                                        <th class="text-end" style="width: 150px;"><?= t('Total') ?></th>
                                        <th style="width: 50px;"></th>
                                    </tr>
                                </thead>
                                <tbody id="itemsBody">
                                    <?php if ($is_edit && count($po_items) > 0): ?>
                                        <?php foreach ($po_items as $index => $item): 
                                            $rowId = 'row_edit_' . $index;
                                        ?>
                                            <tr id="<?= $rowId ?>">
                                                <td class="serial-number text-center fw-bold text-muted"><?= $index + 1 ?></td>
                                                <td>
                                                    <div class="input-group">
                                                        <input type="text" class="form-control product-selector" required
                                                               oninput="openProductSearch('<?= $rowId ?>', this.value)"
                                                               onclick="openProductSearch('<?= $rowId ?>', this.value)"
                                                               style="cursor:text;background:#fff;" autocomplete="off"
                                                               placeholder="<?= t('Type to search product...') ?>"
                                                               value="<?= htmlspecialchars($item['item_name']) ?>">
                                                        <button type="button" class="btn btn-outline-secondary" onclick="openProductSearch('<?= $rowId ?>')">
                                                            <i class="bi bi-search"></i>
                                                        </button>
                                                    </div>
                                                    <input type="hidden" class="item-product-id" name="productId" value="<?= $item['product_id'] ?>">
                                                </td>
                                                <td>
                                                    <input type="number" class="form-control qty-input" name="qty" 
                                                           value="<?= $item['quantity'] ?>" min="0.001" step="0.001" 
                                                           oninput="calculateRowTotal('<?= $rowId ?>')" required>
                                                </td>
                                                <td>
                                                    <div class="input-group">
                                                        <span class="input-group-text bg-light cur-symbol"><?= htmlspecialchars(bmsCurrencySymbol()) ?></span>
                                                        <input type="number" class="form-control price-input" name="price" value="<?= $item['unit_price'] ?>" min="0" step="0.01" oninput="calculateRowTotal('<?= $rowId ?>')" required>
                                                    </div>
                                                </td>
                                                <td>
                                                    <select class="form-select tax-selector" name="taxId" onchange="calculateRowTotal('<?= $rowId ?>')">
                                                        <option value="0" data-rate="0"><?= t('No Tax (0%)') ?></option>
                                                        <?php foreach ($tax_rates as $tr): ?>
                                                            <option value="<?= $tr['rate_id'] ?>" data-rate="<?= $tr['rate_percentage'] ?>"
                                                                <?= ($item['tax_rate_id'] == $tr['rate_id']) ? 'selected' : '' ?>>
                                                                <?= htmlspecialchars($tr['rate_name']) ?> (<?= $tr['rate_percentage'] ?>%)
                                                            </option>
                                                        <?php endforeach; ?>
                                                    </select>
                                                </td>
                                                <td class="text-end fw-bold"><span class="row-total"><?= number_format($item['line_total'], 2, '.', '') ?></span></td>
                                                <td class="text-center">
                                                    <button type="button" class="btn btn-outline-danger btn-sm border-0"
                                                        onclick="$('#<?= $rowId ?>').remove(); updateSerialNumbers(); calculateGrandTotal();">
                                                        <i class="bi bi-trash"></i>
                                                    </button>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                </tbody>
                                <tfoot>
                                    <tr class="bg-light">
                                        <td colspan="5" class="text-end fw-bold"><?= t('Subtotal:') ?></td>
                                        <td class="text-end fw-bold pt-3" id="subtotal_display"><?= htmlspecialchars(bmsCurrencySymbol()) ?>0.00</td>
                                        <td></td>
                                    </tr>
                                </tfoot>
                            </table>
                        </div>
                    </div>
                </div>
                 <button type="button" class="btn btn-primary btn-sm" onclick="addItemRow()">
                                <i class="bi bi-plus-circle"></i> <?= t('Add Item') ?>
                            </button>

                <!-- Shipping & Notes Section -->
                <div class="row">
                    <div class="col-md-7">
                        <div class="card mb-4 shadow-sm">
                            <div class="card-header bg-light py-3">
                                <h6 class="mb-0 fw-bold"><i class="bi bi-journal-text me-2"></i> <?= t('Notes & Terms') ?></h6>
                            </div>
                            <div class="card-body">
                                <div class="mb-3">
                                    <label class="form-label fw-semibold"><?= t('Internal Notes') ?></label>
                                    <textarea class="form-control" name="notes" rows="3" placeholder="<?= t('Notes for internal team...') ?>"><?= $is_edit ? htmlspecialchars($po_data['notes'] ?? '') : '' ?></textarea>
                                </div>
                                <div class="mb-0">
                                    <label class="form-label fw-semibold"><?= t('Terms & Conditions') ?></label>
                                    <textarea class="form-control" name="terms_conditions" rows="3" placeholder="<?= t('Standard PO terms...') ?>"><?= $is_edit ? htmlspecialchars($po_data['terms_conditions'] ?? '') : '' ?></textarea>
                                </div>
                                <div class="mb-0 mt-3">
                                    <label class="form-label fw-semibold mb-2"><?= t('Order Attachments') ?> <span class="text-muted small fw-normal">(<?= t('Optional') ?>)</span></label>
                                    
                                    <div id="attachments-container" class="border rounded p-3 bg-light">
                                        <div id="attachment-fields">
                                            <?php if ($is_edit && count($po_attachments) > 0): ?>
                                                <?php foreach ($po_attachments as $att): ?>
                                                    <div class="row g-2 attachment-row mb-2 align-items-center">
                                                        <div class="col-md-5">
                                                            <input type="text" class="form-control form-control-sm" name="attachment_names[]" value="<?= htmlspecialchars($att['file_name']) ?>" placeholder="<?= t('Document Name') ?>">
                                                        </div>
                                                        <div class="col-md-6">
                                                            <div class="custom-file-input-wrapper">
                                                                <label class="input-group input-group-sm mb-0 cursor-pointer">
                                                                    <span class="input-group-text bg-light border-end-0"><?= t('Choose File') ?></span>
                                                                    <div class="form-control form-control-sm file-display-name text-truncate small text-muted bg-white border-start-0">
                                                                        <i class="bi bi-file-earmark-check text-success me-1"></i> <?= htmlspecialchars(basename($att['file_path'])) ?>
                                                                    </div>
                                                                    <input type="file" class="d-none actual-file-input" name="attachments[]" onchange="handleFileSelect(this)">
                                                                </label>
                                                                <input type="hidden" name="existing_attachments[]" value="<?= $att['attachment_id'] ?>">
                                                            </div>
                                                        </div>
                                                    <div class="col-md-1 text-end">
                                                        <button type="button" class="btn btn-link text-danger p-0 border-0" onclick="removeAttachmentRow(this)" title="<?= t('Remove') ?>">
                                                            <i class="bi bi-trash fs-5"></i>
                                                        </button>
                                                    </div>
                                                    </div>
                                                <?php endforeach; ?>
                                            <?php endif; ?>

                                            <!-- Always show at least one blank row if no attachments exist -->
                                            <?php if (!$is_edit || count($po_attachments) == 0): ?>
                                            <div class="row g-2 attachment-row mb-2">
                                                <div class="col-md-5">
                                                    <input type="text" class="form-control form-control-sm" name="attachment_names[]" placeholder="<?= t('Document Name (e.g. Contract, Specs)') ?>">
                                                </div>
                                                <div class="col-md-6">
                                                    <input type="file" class="form-control form-control-sm" name="attachments[]">
                                                </div>
                                                <div class="col-md-1 text-end">
                                                    <button type="button" class="btn btn-link text-danger p-0 border-0" onclick="removeAttachmentRow(this)" title="<?= t('Remove') ?>">
                                                        <i class="bi bi-trash fs-5"></i>
                                                    </button>
                                                </div>
                                            </div>
                                            <?php endif; ?>
                                        </div>
                                        <button type="button" class="btn btn-sm btn-outline-primary shadow-sm" onclick="addAttachmentRow()">
                                            <i class="bi bi-plus-circle me-1"></i> <?= t('Add Attachment') ?>
                                        </button>
                                    </div>
                                    <div class="form-text text-muted mt-2"><?= t('Accepted: PDF, DOC, DOCX, JPG, PNG (max 10MB each). Saved to Document Library.') ?></div>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-5">
                        <div class="card shadow-sm border-primary">
                            <div class="card-header bg-primary text-white py-3">
                                <h6 class="mb-0 fw-bold"><i class="bi bi-calculator me-2"></i> <?= t('Order Summary') ?></h6>
                            </div>
                            <div class="card-body p-4">
                                <div class="d-flex justify-content-between mb-3 text-muted">
                                    <span><?= t('Items Subtotal') ?></span>
                                    <span id="summary-subtotal">0.00</span>
                                </div>
                                <div class="d-flex justify-content-between mb-3 text-muted">
                                    <span><?= t('Total Tax') ?></span>
                                    <span id="summary-tax">0.00</span>
                                </div>
                                <div class="row mb-3 align-items-center">
                                    <div class="col-6 text-muted"><?= t('Shipping Cost') ?></div>
                                    <div class="col-6">
                                        <input type="number" step="0.01" class="form-control form-control-sm text-end"
                                               id="shipping_cost" name="shipping_cost" value="<?= $is_edit ? $po_data['shipping_cost'] : '0.00' ?>" oninput="calculateGrandTotal()">
                                    </div>
                                </div>
                                <hr class="my-3">
                                <div class="d-flex justify-content-between align-items-center">
                                    <h4 class="mb-0 fw-bold text-dark"><?= t('Total Value') ?></h4>
                                    <h4 class="mb-0 fw-bold text-primary" id="summary-grand-total"><?= htmlspecialchars(bmsCurrencySymbol()) ?>0.00</h4>
                                </div>
                            </div>
                        </div>

                        <div class="d-grid gap-2 mt-4">
                            <button type="submit" class="btn btn-success btn-lg shadow-sm">
                                <i class="bi bi-check2-all me-2"></i> <?= $is_edit ? t('Update Purchase Order') : t('Create Purchase Order') ?>
                            </button>
                            <button type="button" class="btn btn-outline-primary" onclick="window.saveDraft()">
                                <i class="bi bi-save me-2"></i> <?= t('Save as Draft') ?>
                            </button>
                            <a href="<?= htmlspecialchars($back_url) ?>" class="btn btn-link text-decoration-none text-muted">
                                <?= t('Cancel and return') ?>
                            </a>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </form>
</div>

<!-- Floating Product Search Results -->
<div id="productSearchResults" class="product-search-results bms-popup-mobile shadow-lg border">
    <div class="table-responsive">
        <table class="table table-sm table-hover mb-0">
            <thead class="bg-light sticky-top">
                <tr>
                    <th><?= t('Product') ?></th>
                    <th><?= t('SKU') ?></th>
                    <th><?= t('Stock') ?></th>
                    <th><?= t('Cost Price') ?></th>
                </tr>
            </thead>
            <tbody id="productsSearchBody">
                <!-- Products will be loaded here -->
            </tbody>
        </table>
    </div>
</div>

<!-- Scripts Section -->
<link href="/assets/css/select2.min.css" rel="stylesheet" />
<link href="/assets/css/select2-bootstrap-5-theme.min.css" rel="stylesheet" />
<script src="/assets/js/select2.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
<script src="<?= getUrl('assets/js/warehouse-project-filter.js') ?>"></script>
<script>
let productsList = [];
const editId = <?= json_encode($edit_id) ?>;
const isEdit    = <?= json_encode($is_edit) ?>;
const rfqRefId  = <?= (int)$rfq_ref_id ?>;

// Pre-translated strings used inside JS template literals / dynamic UI below.
const POC_I18N = {
    selectRfqOptional: <?= json_encode(t('Select RFQ (Optional)')) ?>,
    selectWarehouse:   <?= json_encode(wLabel('Select Warehouse', 'Select Shop')) ?>,
    selectDefault:     <?= json_encode(t('Select...')) ?>,
    noProductsFound:   <?= json_encode(t('No products found')) ?>,
    na:                <?= json_encode(t('N/A')) ?>,
    noSku:             <?= json_encode(t('No SKU')) ?>,
    req:               <?= json_encode(t('Req:')) ?>,
    rem:               <?= json_encode(t('Rem:')) ?>,
    editPurchaseOrder: <?= json_encode(t('Edit Purchase Order')) ?>,
    updateOrder:       <?= json_encode(t('Update Order')) ?>
};

function tFormat(str, ...args) {
    return str.replace(/\{(\d+)\}/g, (m, i) => (args[i] !== undefined ? args[i] : m));
}

// ── Global Functions ──────────────────────────────────────────────

function handleFileSelect(input) {
    validateFileSize(input);
    if (input.files && input.files[0]) {
        const fileName = input.files[0].name;
        // Use a more robust selector to find the display name in the same row
        $(input).closest('.attachment-row, .custom-file-input-wrapper').find('.file-display-name').html('<i class="bi bi-file-earmark-plus text-primary me-1"></i> ' + fileName);
    }
}

function addAttachmentRow() {
    const rowId = 'attach_' + Date.now();
    const html = `
        <div class="attachment-row mb-2" id="${rowId}">
            <div class="row g-2 align-items-center">
                <div class="col-md-5">
                    <input type="text" class="form-control form-control-sm" name="attachment_names[]" placeholder="<?= t('Document Name (e.g. Contract, Specs)') ?>">
                </div>
                <div class="col-md-6">
                    <div class="custom-file-input-wrapper">
                        <label class="input-group input-group-sm mb-0 cursor-pointer">
                            <span class="input-group-text bg-light border-end-0"><?= t('Choose File') ?></span>
                            <div class="form-control form-control-sm file-display-name text-truncate small text-muted bg-white border-start-0"><?= t('No file chosen') ?></div>
                            <input type="file" class="d-none actual-file-input" name="attachments[]" onchange="handleFileSelect(this)">
                        </label>
                        <input type="hidden" name="existing_attachments[]" value="">
                    </div>
                </div>
                <div class="col-md-1 text-end">
                    <button type="button" class="btn btn-link text-danger p-0 border-0" onclick="$('#${rowId}').remove()" title="<?= t('Remove') ?>">
                        <i class="bi bi-trash fs-5"></i>
                    </button>
                </div>
            </div>
        </div>
    `;
    $('#attachment-fields').append(html);
}

function removeAttachmentRow(btn) {
    $(btn).closest('.attachment-row').remove();
}

// ── Select2 helpers ───────────────────────────────────────────────
function initSelect2Fields() {
    $('.select2-static').each(function() {
        const $el = $(this);
        if ($el.data('select2')) return;
        $el.select2({
            theme: 'bootstrap-5',
            placeholder: $el.find('option:first').text() || POC_I18N.selectDefault,
            allowClear: true,
            width: '100%'
        });
    });
}

function initTaxSelect2(rowId) {
    const $sel = rowId ? $(`#${rowId} .tax-selector`) : $('.tax-selector');
    $sel.each(function() {
        if ($(this).data('select2')) return;
        $(this).select2({
            theme: 'bootstrap-5',
            dropdownParent: $('body'),
            allowClear: false,
            width: '100%',
            minimumResultsForSearch: Infinity
        });
    });
}

function reinitRfqSelect2() {
    const $rfq = $('#rfq_reference');
    if ($rfq.data('select2')) $rfq.select2('destroy');
    $rfq.select2({
        theme: 'bootstrap-5',
        placeholder: POC_I18N.selectRfqOptional,
        allowClear: true,
        width: '100%'
    });
}

$(document).ready(function() {
    // RFQ Reference is always optional — remove any required attribute that may have been set
    $('#rfq_reference').removeAttr('required');

    // Initialise Select2 on all static dropdowns
    initSelect2Fields();
    // Initialise Select2 on any pre-rendered edit row tax selectors
    initTaxSelect2();

    // Move inline onchange handlers to jQuery so Select2 fires them
    $('#project_id').on('change', function() {
        rebuildPoWarehouses($(this).val());
        loadRFQs();
    });

    if (isEdit) {
        $('h2').html('<i class="bi bi-pencil-square text-primary"></i> ' + POC_I18N.editPurchaseOrder);
        $('button[type="submit"]').html('<i class="bi bi-save me-2"></i> ' + POC_I18N.updateOrder);
    }

    // Initial load
    fetchProducts().then(() => {
        if (!isEdit) {
            logReportAction('Viewed Purchase Order Create Page', 'User opened the create purchase order page');
            if (!rfqRefId) addItemRow(); // skip blank row when RFQ items will auto-fill
        } else {
            calculateGrandTotal();
        }
    });

    // Auto-update currency when supplier changes + reload RFQs
    $('#supplier_id').on('change', function() {
        const option = $(this).find('option:selected');
        if (option.val()) {
            $('#currency').val(option.data('currency') || <?= json_encode(bmsCompanyCurrency()) ?>);

            // Set payment terms from supplier
            const terms = option.data('terms');
            const standardTerms = ['immediate', 'net_15', 'net_30', 'net_60'];
            if (terms && !standardTerms.includes(terms)) {
                applyCustomPaymentTerms(terms);
            } else {
                resetPaymentTerms();
                if (terms) $('#payment_terms').val(terms);
            }
            updateCurSymbols();
        }
        loadRFQs();
    });

    // Reload RFQs when warehouse or project changes
    $('#warehouse_id').on('change', loadRFQs);
    $('#project_id').on('change', loadRFQs);

    // Re-fetch products filtered to selected warehouse
    $('#warehouse_id').on('change', function() {
        productsList = [];
        fetchProducts();
    });

    $('#currency').on('change', updateCurSymbols);

    // Hide search results when clicking outside
    $(document).on('click', function(e) {
        if (!$(e.target).closest('.product-selector, #productSearchResults').length) {
            $('#productSearchResults').hide();
        }
    });

    // Handle ESC key to hide search results
    $(document).on('keydown', function(e) {
        if (e.key === 'Escape') {
            $('#productSearchResults').hide();
        }
    });

    // Form submission
    $('#purchaseOrderForm').on('submit', function(e) {
        e.preventDefault();
        saveOrder('pending');
    });
});

// ── RFQ Reference helpers ──────────────────────────────────────────────
function loadRFQs(callback) {
    const supplierId  = $('#supplier_id').val()  || '';
    const warehouseId = $('#warehouse_id').val()  || '';
    const projectId   = $('#project_id').val()    || '';

    // Need at least one filter to avoid loading all RFQs unfiltered
    if (!supplierId && !warehouseId && !projectId) {
        $('#rfq_reference').html(`<option value="">${POC_I18N.selectRfqOptional}</option>`);
        reinitRfqSelect2();
        if (callback) callback();
        return;
    }

    const params = { status_group: 'po_ready' };
    if (supplierId)  params.supplier  = supplierId;
    if (warehouseId) params.warehouse = warehouseId;
    if (projectId)   params.project   = projectId;

    $.getJSON('<?= getUrl("api/get_rfqs") ?>', params, function(res) {
        const data = res.data || [];
        if (!data.length) {
            $('#rfq_reference').html(`<option value="">${POC_I18N.selectRfqOptional}</option>`);
            reinitRfqSelect2();
            if (callback) callback();
            return;
        }
        let opts = `<option value="">${POC_I18N.selectRfqOptional}</option>`;
        data.forEach(r => {
            const parts = [r.rfq_number, r.rfq_date];
            if (!supplierId && r.supplier_name) parts.push(r.supplier_name);
            if (!warehouseId && r.warehouse_name) parts.push(r.warehouse_name);
            const statusBadge = r.status ? ' [' + r.status + ']' : '';
            opts += `<option value="${r.rfq_id}"
                data-project="${r.project_id || ''}"
                data-warehouse="${r.warehouse_id || ''}"
                data-warehouse-name="${r.warehouse_name || ''}"
                data-project-name="${r.project_name || ''}"
                data-supplier="${r.supplier_id || ''}">${parts.join(' \u2014 ')}${statusBadge}</option>`;
        });
        $('#rfq_reference').html(opts);
        reinitRfqSelect2();
        if (callback) callback();
    }).fail(function() {
        $('#rfq_reference').html(`<option value="">${POC_I18N.selectRfqOptional}</option>`);
        reinitRfqSelect2();
        if (callback) callback();
    });
}

$(document).on('change', '#rfq_reference', function() {
    const rfqId = $(this).val();
    if (!rfqId) {
        $('#itemsBody').empty();
        addItemRow();
        return;
    }

    Swal.fire({
        title: <?= json_encode(t('Loading RFQ Items...')) ?>,
        allowOutsideClick: false,
        didOpen: () => Swal.showLoading()
    });

    $.getJSON('<?= getUrl("api/get_rfq_items") ?>', { rfq_id: rfqId }, function(res) {
        Swal.close();
        if (!res.success) {
            Swal.fire(<?= json_encode(t('Error')) ?>, res.message || <?= json_encode(t('Failed to load items')) ?>, 'error');
            return;
        }
        if (!res.items || res.items.length === 0) {
            Swal.fire(<?= json_encode(t('Info')) ?>, <?= json_encode(t('All items in this RFQ have already been fully ordered or no items were found.')) ?>, 'info');
            return;
        }
        $('#itemsBody').empty();
            res.items.forEach(function(item) {
                const matched     = productsList.find(p =>
                    p.product_name &&
                    p.product_name.toLowerCase().trim() === (item.description || '').toLowerCase().trim()
                );
                const rowId       = 'row_' + Date.now() + Math.random().toString(36).substr(2, 5);
                const productName = matched ? matched.product_name : item.description;
                const unitSuffix  = item.unit ? ` (${item.unit})` : '';
                const displayDesc = productName + unitSuffix;
                const productId   = matched ? matched.product_id   : '';
                const price       = matched
                    ? (parseFloat(matched.cost_price) || parseFloat(matched.purchase_price) || 0).toFixed(2)
                    : '0.00';
                const taxOpts = `<option value="0" data-rate="0"><?= t('No Tax (0%)') ?></option><?php foreach ($tax_rates as $tr): ?><option value="<?= $tr['rate_id'] ?>" data-rate="<?= $tr['rate_percentage'] ?>"><?= htmlspecialchars($tr['rate_name']) ?> (<?= $tr['rate_percentage'] ?>%)</option><?php endforeach; ?>`;
                $('#itemsBody').append(`
                <tr id="${rowId}">
                    <td class="serial-number text-center fw-bold text-muted"></td>
                    <td>
                        <div class="input-group">
                            <input type="text" class="form-control product-selector" placeholder="<?= t('Type to search product...') ?>" required
                                   oninput="openProductSearch('${rowId}', this.value)"
                                   onclick="openProductSearch('${rowId}', this.value)"
                                   style="cursor:text;background:#fff;" autocomplete="off"
                                   value="${displayDesc}">
                            <button type="button" class="btn btn-outline-secondary" onclick="openProductSearch('${rowId}')">
                                <i class="bi bi-search"></i>
                            </button>
                        </div>
                        <input type="hidden" class="item-product-id" name="productId" value="${productId}">
                    </td>
                    <td>
                        <input type="number" class="form-control qty-input" name="qty" 
                               value="${item.remaining_qty || item.requested_qty || 1}" 
                               min="0.001" max="${item.remaining_qty || ''}" step="0.001" 
                               oninput="validateRfqQty(this); calculateRowTotal('${rowId}')" required>
                        <div class="form-text text-muted small mt-1">
                            ${POC_I18N.req} ${item.requested_qty} | <span class="text-primary fw-bold">${POC_I18N.rem} ${item.remaining_qty}</span>
                        </div>
                    </td>
                    <td>
                        <div class="input-group">
                            <span class="input-group-text bg-light cur-symbol"><?= htmlspecialchars(bmsCurrencySymbol()) ?></span>
                            <input type="number" class="form-control price-input" name="price" value="${price}" min="0" step="0.01" oninput="calculateRowTotal('${rowId}')" required>
                        </div>
                    </td>
                    <td>
                        <select class="form-select tax-selector" name="taxId" onchange="calculateRowTotal('${rowId}')">
                            <option value="0" data-rate="0"><?= t('No Tax (0%)') ?></option>${taxOpts}
                        </select>
                    </td>
                    <td class="text-end fw-bold"><span class="row-total">0.00</span></td>
                    <td class="text-center">
                        <button type="button" class="btn btn-outline-danger btn-sm border-0"
                            onclick="$('#${rowId}').remove(); updateSerialNumbers(); calculateGrandTotal();">
                            <i class="bi bi-trash"></i>
                        </button>
                    </td>
                </tr>`);
                calculateRowTotal(rowId);
            });
            updateSerialNumbers();
            calculateGrandTotal();
            initTaxSelect2();
            Toast.fire({
                icon: 'success',
                title: tFormat(<?= json_encode(t('{0} item(s) loaded from RFQ')) ?>, res.items.length)
            });
        }).fail(function() {
            Swal.close();
            Swal.fire(<?= json_encode(t('Error')) ?>, <?= json_encode(t('Could not reach the server.')) ?>, 'error');
        });
});

// Warehouse rebuild by project — the filtering rule itself lives in the shared
// assets/js/warehouse-project-filter.js (filterWarehousesForProject).
const allWarehouses = <?= json_encode(array_map(fn($w)=>['warehouse_id'=>$w['warehouse_id'],'warehouse_name'=>$w['warehouse_name'],'project_id'=>(int)$w['project_id']],$warehouses)) ?>;

function rebuildPoWarehouses(projectId) {
    const $wSel = $('#warehouse_id');
    if ($wSel.data('select2')) $wSel.select2('destroy');

    const sel = document.getElementById('warehouse_id');
    const currentVal = sel.value;
    sel.innerHTML = `<option value="">${POC_I18N.selectWarehouse}</option>`;
    const filtered = filterWarehousesForProject(allWarehouses, projectId);
    filtered.forEach(w => {
        const opt = document.createElement('option');
        opt.value = w.warehouse_id;
        opt.setAttribute('data-project', w.project_id);
        opt.textContent = w.warehouse_name;
        if (w.warehouse_id == currentVal) opt.selected = true;
        sel.appendChild(opt);
    });

    $wSel.select2({
        theme: 'bootstrap-5',
        placeholder: POC_I18N.selectWarehouse,
        allowClear: true,
        width: '100%'
    });
}

// Filter warehouses on page load + auto-select RFQ when rfq_ref is in URL
$(document).ready(function(){
    <?php if ($enable_projects): ?>
    rebuildPoWarehouses($('#project_id').val());
    <?php else: ?>
    rebuildPoWarehouses(); // no Project field at all — show every warehouse, unfiltered
    <?php endif; ?>

    if (rfqRefId && !isEdit) {
        // Chain: ensure products are loaded (prices populate) → load RFQ list → select & trigger
        fetchProducts().then(function() {
            loadRFQs(function() {
                const $rfqSel = $('#rfq_reference');
                if ($rfqSel.find('option[value="' + rfqRefId + '"]').length) {
                    $rfqSel.val(rfqRefId).trigger('change');
                }
            });
        });
    }
});



function validateRfqQty(input) {
    const max = parseFloat(input.getAttribute('max'));
    const val = parseFloat(input.value);
    if (max > 0 && val > max) {
        Swal.fire({
            icon: 'warning',
            title: <?= json_encode(t('Limit Exceeded')) ?>,
            text: tFormat(<?= json_encode(t('This item has only {0} units remaining in the RFQ. You cannot order {1}.')) ?>, max, val),
            confirmButtonColor: '#0d6efd'
        });
    }
}
function validateFileSize(input) {
    if (input.files && input.files[0]) {
        const f = input.files[0];
        if (f.size > 10 * 1024 * 1024) {
            Swal.fire({icon:'warning',title:<?= json_encode(t('File Too Large')) ?>,text:<?= json_encode(t('Maximum file size is 10MB.')) ?>,confirmButtonColor:'#0d6efd',confirmButtonText:<?= json_encode(t('OK')) ?>});
            input.value = '';
            return;
        }
    }
}

async function fetchProducts() {
    const warehouseId = $('#warehouse_id').val();
    if (!warehouseId) {
        productsList = [];
        return;
    }
    try {
        const response = await fetch('<?= buildUrl('api/account/get_products.php') ?>?limit=1000&is_service=0&warehouse_id=' + warehouseId);
        const result = await response.json();
        if (result.success) {
            productsList = result.data;
        }
    } catch (error) {
        console.error('Failed to fetch products:', error);
    }
}

window.togglePaymentTermsOther = function(val) {
    if (val === 'other') {
        $('#payment_terms').prop('disabled', true).addClass('d-none');
        $('#payment_terms_custom_div').removeClass('d-none');
        $('#payment_terms_input').focus();
    }
};

window.resetPaymentTerms = function() {
    $('#payment_terms_custom_div').addClass('d-none');
    $('#payment_terms_input').val('');
    $('#payment_terms').prop('disabled', false).removeClass('d-none').val('net_30');
};

function applyCustomPaymentTerms(value) {
    $('#payment_terms').prop('disabled', true).addClass('d-none');
    $('#payment_terms_custom_div').removeClass('d-none');
    $('#payment_terms_input').val(value);
};

function updateCurSymbols() {
    const sym = $('#currency').val();
    $('.cur-symbol').text(sym + ' ');
    calculateGrandTotal();
}

function updateSerialNumbers() {
    $('#itemsBody tr').each(function(index) {
        $(this).find('.serial-number').text(index + 1);
    });
}

function addItemRow() {
    const rowId = 'row_' + Date.now();
    const html = `
        <tr id="${rowId}">
            <td class="serial-number text-center fw-bold text-muted"></td>
            <td>
                <div class="input-group">
                    <input type="text" class="form-control product-selector"
                           placeholder="<?= t('Type to search product...') ?>" required
                           oninput="openProductSearch('${rowId}', this.value)"
                           onclick="openProductSearch('${rowId}', this.value)"
                           style="cursor: text; background-color: #fff;"
                           autocomplete="off">
                    <button type="button" class="btn btn-outline-secondary" onclick="openProductSearch('${rowId}')">
                        <i class="bi bi-search"></i>
                    </button>
                </div>
                <input type="hidden" class="item-product-id" name="productId">
            </td>
            <td>
                <input type="number" class="form-control qty-input" name="qty" value="1" min="1" step="0.001" oninput="calculateRowTotal('${rowId}')" required>
            </td>
            <td>
                <div class="input-group">
                    <span class="input-group-text bg-light cur-symbol"><?= htmlspecialchars(bmsCurrencySymbol()) ?></span>
                    <input type="number" class="form-control price-input" name="price" value="0.00" min="0" step="0.01" oninput="calculateRowTotal('${rowId}')" required>
                </div>
            </td>
            <td>
                <select class="form-select tax-selector" name="taxId" onchange="calculateRowTotal('${rowId}')">
                    <option value="0" data-rate="0"><?= t('No Tax (0%)') ?></option>
                    <?php foreach ($tax_rates as $tr): ?>
                        <option value="<?= $tr['rate_id'] ?>" data-rate="<?= $tr['rate_percentage'] ?>">
                            <?= htmlspecialchars($tr['rate_name']) ?> (<?= $tr['rate_percentage'] ?>%)
                        </option>
                    <?php endforeach; ?>
                </select>
            </td>
            <td class="text-end fw-bold">
                <span class="row-total">0.00</span>
            </td>
            <td class="text-center">
                <button type="button" class="btn btn-outline-danger btn-sm border-0" onclick="$('#${rowId}').remove(); updateSerialNumbers(); calculateGrandTotal();">
                    <i class="bi bi-trash"></i>
                </button>
            </td>
        </tr>
    `;
    $('#itemsBody').append(html);
    updateSerialNumbers();
    initTaxSelect2(rowId);
}

function addEditItemRow(item) {
    const rowId = 'row_' + Date.now() + Math.random().toString(36).substr(2, 9);
    const html = `
        <tr id="${rowId}">
            <td class="serial-number text-center fw-bold text-muted"></td>
            <td>
                <div class="input-group">
                    <input type="text" class="form-control product-selector"
                           placeholder="<?= t('Type to search product...') ?>" required
                           oninput="openProductSearch('${rowId}', this.value)"
                           onclick="openProductSearch('${rowId}', this.value)"
                           style="cursor: text; background-color: #fff;"
                           autocomplete="off"
                           value="${item.product_name}">
                    <button type="button" class="btn btn-outline-secondary" onclick="openProductSearch('${rowId}')">
                        <i class="bi bi-search"></i>
                    </button>
                </div>
                <input type="hidden" class="item-product-id" name="productId" value="${item.product_id}">
            </td>
            <td>
                <input type="number" class="form-control qty-input" name="qty" value="${item.quantity}" min="1" step="0.001" oninput="calculateRowTotal('${rowId}')" required>
            </td>
            <td>
                <div class="input-group">
                    <span class="input-group-text bg-light cur-symbol"><?= htmlspecialchars(bmsCurrencySymbol()) ?></span>
                    <input type="number" class="form-control price-input" name="price" value="${item.unit_price}" min="0" step="0.01" oninput="calculateRowTotal('${rowId}')" required>
                </div>
            </td>
            <td>
                <select class="form-select tax-selector" name="taxId" onchange="calculateRowTotal('${rowId}')">
                    <option value="0" data-rate="0"><?= t('No Tax (0%)') ?></option>
                    <?php foreach ($tax_rates as $tr): ?>
                        <option value="<?= $tr['rate_id'] ?>" data-rate="<?= $tr['rate_percentage'] ?>" ${item.tax_rate_id == <?= $tr['rate_id'] ?> ? 'selected' : ''}>
                            <?= htmlspecialchars($tr['rate_name']) ?> (<?= $tr['rate_percentage'] ?>%)
                        </option>
                    <?php endforeach; ?>
                </select>
            </td>
            <td class="text-end fw-bold">
                <span class="row-total">0.00</span>
            </td>
            <td class="text-center">
                <button type="button" class="btn btn-outline-danger btn-sm border-0" onclick="$('#${rowId}').remove(); updateSerialNumbers(); calculateGrandTotal();">
                    <i class="bi bi-trash"></i>
                </button>
            </td>
        </tr>
    `;
    $('#itemsBody').append(html);
    updateSerialNumbers();
    calculateRowTotal(rowId);
    initTaxSelect2(rowId);
}

let currentRowId = null;

function openProductSearch(rowId, term = '') {
    // Block search if warehouse not selected
    if (!$('#warehouse_id').val()) {
        Swal.fire({
            icon: 'warning',
            title: <?= json_encode(wLabel('Select Warehouse First', 'Select Shop First')) ?>,
            text: <?= json_encode(wLabel('Please select a Warehouse / Delivery Point before searching for products.', 'Please select a Shop / Delivery Point before searching for products.')) ?>,
            confirmButtonColor: '#0d6efd'
        });
        return;
    }
    currentRowId = rowId;
    const input = $(`#${rowId} .product-selector`);
    const offset = input.offset();
    
    $('#productSearchResults').css({
        top: offset.top + input.outerHeight() + 2,
        left: offset.left,
        width: Math.max(input.outerWidth() * 1.5, 600),
        display: 'block'
    });
    
    searchProducts(term);
}

function searchProducts(term = '') {
    const tbody = $('#productsSearchBody');
    tbody.empty();
    
    const searchTerm = term.toLowerCase().trim();
    let results = productsList;

    if (searchTerm.length > 0) {
        results = productsList.filter(p =>
            (p.product_name && p.product_name.toLowerCase().includes(searchTerm)) ||
            (p.sku && p.sku.toLowerCase().includes(searchTerm)) ||
            (p.barcode && p.barcode.toLowerCase().includes(searchTerm))
        );
    }

    if (results.length === 0) {
        tbody.append(`<tr><td colspan="4" class="text-center text-danger p-3">${POC_I18N.noProductsFound}</td></tr>`);
        return;
    }

    results.slice(0, 50).forEach(product => {
        const costPrice = parseFloat(product.cost_price) || parseFloat(product.purchase_price) || 0;
        tbody.append(`
            <tr onclick="selectProduct(${product.product_id})">
                <td>
                    <strong>${product.product_name}</strong><br>
                    <small class="text-muted">${product.sku || POC_I18N.noSku}</small>
                </td>
                <td>${product.sku || POC_I18N.na}</td>
                <td>${product.current_stock || 0}</td>
                <td>${costPrice.toLocaleString()}</td>
            </tr>
        `);
    });
}

function selectProduct(productId) {
    const product = productsList.find(p => p.product_id == productId);
    if (product) {
        const row = $(`#${currentRowId}`);
        row.find('.product-selector').val(product.product_name);
        row.find('.item-product-id').val(product.product_id);
        
        let price = 0;
        if (parseFloat(product.cost_price) > 0) price = parseFloat(product.cost_price);
        else if (parseFloat(product.purchase_price) > 0) price = parseFloat(product.purchase_price);
        else if (parseFloat(product.selling_price) > 0) price = parseFloat(product.selling_price);

        row.find('.price-input').val(price.toFixed(2));
        $('#productSearchResults').hide();
        
        calculateRowTotal(currentRowId);
        row.find('.qty-input').focus();
    }
}

function calculateRowTotal(rowId) {
    const row = $('#' + rowId);
    const qty = parseFloat(row.find('.qty-input').val()) || 0;
    const price = parseFloat(row.find('.price-input').val()) || 0;
    const taxRate = parseFloat(row.find('.tax-selector option:selected').data('rate')) || 0;
    
    const subtotal = qty * price;
    const total = subtotal + (subtotal * (taxRate / 100));
    
    row.find('.row-total').text(total.toLocaleString(undefined, {minimumFractionDigits: 2, maximumFractionDigits: 2}));
    calculateGrandTotal();
}

function calculateGrandTotal() {
    let subtotal = 0;
    let taxTotal = 0;
    
    $('#itemsBody tr').each(function() {
        const qty = parseFloat($(this).find('.qty-input').val()) || 0;
        const price = parseFloat($(this).find('.price-input').val()) || 0;
        const taxRate = parseFloat($(this).find('.tax-selector option:selected').data('rate')) || 0;
        
        const lineSubtotal = qty * price;
        const lineTax = lineSubtotal * (taxRate / 100);
        
        subtotal += lineSubtotal;
        taxTotal += lineTax;
    });
    
    const shipping = parseFloat($('#shipping_cost').val()) || 0;
    const grand = subtotal + taxTotal + shipping;
    const cur = $('#currency').val();
    
    $('#subtotal_display').text(cur + ' ' + subtotal.toLocaleString(undefined, {minimumFractionDigits: 2}));
    $('#summary-subtotal').text(subtotal.toLocaleString(undefined, {minimumFractionDigits: 2}));
    $('#summary-tax').text(taxTotal.toLocaleString(undefined, {minimumFractionDigits: 2}));
    $('#summary-grand-total').text(cur + ' ' + grand.toLocaleString(undefined, {minimumFractionDigits: 2}));
}

window.saveDraft = function() {
    saveOrder('draft');
}

function saveOrder(status) {
    const form = $('#purchaseOrderForm');
    
    // Simple validation
    if (!form[0].checkValidity()) {
        form[0].reportValidity();
        return;
    }

    const items = [];
    $('#itemsBody tr').each(function() {
        const row = $(this);
        const productId = row.find('.item-product-id').val();
        const productName = row.find('.product-selector').val();
        
        if (productName) {
            items.push({
                product_id: productId || null,
                product_name: productName,
                quantity: row.find('.qty-input').val(),
                unit_price: row.find('.price-input').val(),
                tax_rate_id: row.find('.tax-selector').val()
            });
        }
    });

    if (items.length === 0) {
        Swal.fire(<?= json_encode(t('Error')) ?>, <?= json_encode(t('Please add at least one item')) ?>, 'error');
        return;
    }

    const formData = new FormData(form[0]);
    formData.append('status', status);
    formData.append('items', JSON.stringify(items));

    Swal.fire({
        title: <?= json_encode(t('Saving Purchase Order...')) ?>,
        allowOutsideClick: false,
        didOpen: () => Swal.showLoading()
    });

    // Attach proforma file if selected
    const proformaInput = document.getElementById('proforma_file');
    if (proformaInput && proformaInput.files[0]) {
        formData.append('proforma_file', proformaInput.files[0]);
    }

    $.ajax({
        url: '<?= buildUrl('api/account/save_purchase_order.php') ?>',
        type: 'POST',
        data: formData,
        processData: false,
        contentType: false,
        success: function(response) {
            if (response.success) {
                const editId = $('#purchaseOrderForm').data('edit-id');
                const action = editId ? 'Updated Purchase Order' : 'Created Purchase Order';
                const description = editId ? 'User updated purchase order' : 'User created a new purchase order';
                logReportAction(action, description);
                
                Swal.fire({
                    icon: 'success',
                    title: editId ? <?= json_encode(t('Purchase Order Updated!')) ?> : <?= json_encode(t('Purchase Order Created!')) ?>,
                    text: editId ? <?= json_encode(t('The purchase order has been successfully updated.')) ?> : <?= json_encode(t('The purchase order has been successfully created.')) ?>,
                    confirmButtonColor: '#28a745',
                    confirmButtonText: <?= json_encode(t('OK')) ?>,
                    timer: 3000
                }).then(() => {
                    window.location.href = '<?= htmlspecialchars($back_url) ?>';
                });
            } else {
                Swal.fire({
                    icon: 'error',
                    title: <?= json_encode(t('Creation Failed')) ?>,
                    text: response.message || <?= json_encode(t('An unknown error occurred while creating the purchase order.')) ?>,
                    confirmButtonText: <?= json_encode(t('OK')) ?>
                });
            }
        },
        error: function() {
            Swal.fire({
                icon: 'error',
                title: <?= json_encode(t('System Error')) ?>,
                text: <?= json_encode(t('A network or server error occurred. Please check your connection and try again.')) ?>,
                confirmButtonText: <?= json_encode(t('OK')) ?>
            });
        }
    });
}


</script>

<style>
.custom-stat-card {
    background-color: #d1e7dd !important;
    border-color: #badbcc !important;
}

.custom-stat-card h4, 
.custom-stat-card p, 
.custom-stat-card i {
    color: black !important;
    text-shadow: 1px 1px 3px rgba(255, 255, 255, 0.8);
}

.custom-code {
    color: #0f5132 !important;
    background-color: #d1e7dd !important;
    padding: 2px 4px;
    border-radius: 4px;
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

.table thead th {
    background-color: #f8f9fa !important;
}

/* Mobile: sticky breadcrumb */
@media (max-width: 767px) {
    .po-create-sticky-nav {
        position: sticky;
        top: 0;
        z-index: 1020;
        background: #fff;
        padding: 8px 0 4px;
        margin-bottom: 0.5rem !important;
        box-shadow: 0 2px 4px rgba(0,0,0,0.06);
    }
    /* Keep items table scrollable horizontally */
    #itemsTable {
        min-width: 700px;
    }
    /* Product search popup: full width on mobile */
    .product-search-results {
        left: 0 !important;
        right: 0 !important;
        width: auto !important;
        margin: 0 8px;
    }
    /* Summary card always full width on mobile */
    .col-md-5 {
        width: 100%;
    }
}
</style>

<?php 
includeFooter(); 
ob_end_flush();
?>