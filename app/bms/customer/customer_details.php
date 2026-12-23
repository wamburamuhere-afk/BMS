<?php
require_once HEADER_FILE;

// Phase 5a — enforce permission on customer detail view
autoEnforcePermission('customer_details');

// Get customer ID from URL
$customer_id = isset($_GET['id']) ? intval($_GET['id']) : 0;

assertScopeForRecordHtml('customers', 'customer_id', $customer_id);

// Fetch customer data with related information
$stmt = $pdo->prepare("
    SELECT 
        c.*,
        cc.category_name,
        p.project_name as linked_project_name
    FROM customers c
    LEFT JOIN customer_categories cc ON c.category_id = cc.category_id
    LEFT JOIN projects p ON c.project_id = p.project_id
    WHERE c.customer_id = ?
");
$stmt->execute([$customer_id]);
$customer = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$customer) {
    die(t("Customer not found"));
}

// Fetch customer's invoices directly
$inv_stmt = $pdo->prepare("
    SELECT i.*, so.order_number as linked_order_number 
    FROM invoices i 
    LEFT JOIN sales_orders so ON i.order_id = so.sales_order_id 
    WHERE i.customer_id = ? 
    ORDER BY i.invoice_date DESC, i.invoice_id DESC
");
$inv_stmt->execute([$customer_id]);
$customer_invoices = $inv_stmt->fetchAll(PDO::FETCH_ASSOC);

// Calculate financial summary from invoices
$fin_total_billed = 0;
$fin_total_paid   = 0;
$fin_invoice_count = count($customer_invoices);
foreach ($customer_invoices as $inv) {
    $fin_total_billed += (float)$inv['grand_total'];
    $fin_total_paid   += (float)$inv['paid_amount'];
}
$fin_balance_due = $fin_total_billed - $fin_total_paid;

// Fetch sales orders for this customer directly - matching main menu logic
$so_stmt = $pdo->prepare("
    SELECT so.*, 
           (SELECT COUNT(*) FROM sales_order_items WHERE order_id = so.sales_order_id) as total_items,
           CASE 
                WHEN so.status = 'cancelled' THEN 'cancelled'
                WHEN so.status = 'completed' THEN 'completed'
                WHEN so.status = 'delivered' THEN 'delivered'
                WHEN so.total_delivered > 0 AND so.total_delivered < so.total_ordered THEN 'partially_delivered'
                WHEN so.status = 'approved' THEN 'approved'
                WHEN so.status = 'pending' THEN 'pending'
                ELSE 'draft'
            END as display_status
    FROM sales_orders so
    WHERE so.customer_id = ? AND so.is_quote = 0
    ORDER BY so.order_date DESC, so.sales_order_id DESC
");
$so_stmt->execute([$customer_id]);
$customer_orders = $so_stmt->fetchAll(PDO::FETCH_ASSOC);
$fin_order_count = count($customer_orders);

// Fetch customer's loans with additional fields for payment calculations



// Determine if customer is individual or company
$isCompany = ($customer['customer_type'] === 'business');

// Format names
// applyCaseMode() (transform only, no escaping) — not caseFormat() — because
// every use site below already wraps these in caseFormat() itself; using
// caseFormat() here would escape twice (e.g. "Tom & Jerry" -> "Tom &amp;
// Jerry" -> re-escaped to "Tom &amp;amp; Jerry").
if ($isCompany && !empty($customer['company_name'])) {
    $customer_name = applyCaseMode($customer['company_name']);
    $representative_name = applyCaseMode($customer['customer_name']);
} else {
    $customer_name = applyCaseMode($customer['customer_name']);
}

// Check for business attachments (company only)
$companyAttachments = [];
if ($isCompany) {
    $attachmentFields = [
        'incorporation_cert_path' => 'Incorporation Certificate',
        'tin_cert_path' => 'TIN Certificate',
        'vat_cert_path' => 'VAT Certificate',
        'tax_clearance_path' => 'Tax Clearance Certificate',
        'business_license_path' => 'Business License',
        'memart_cert_path' => 'MEMART Certificate',
        'board_resolution_path' => 'Board Resolution',
        'application_letter_path' => 'Application Letter',
        'intro_letter_path' => 'Introduction Letter',
        'bank_statement_path' => 'Bank Statement',
        'financial_statement_path' => 'Financial Statement',
        'lease_agreement_path' => 'Lease Agreement'
    ];
    
    foreach ($attachmentFields as $field => $label) {
        if (!empty($customer[$field])) {
            $companyAttachments[] = [
                'label' => $label,
                'path' => $customer[$field]
            ];
        }
    }
}

// Check for business attachments (individual only)
$businessAttachments = [];
if (!$isCompany) {
    $attachmentFields = [
        'local_gov_letter_path' => 'Letter from Local Government',
        'brela_certificate_path' => t('BRELA Business Name Certificate'),
        'tin_certificate_path' => t('Tax Payer Identification Number (TIN) Certificate'),
        'tax_clearance_path' => 'Tax Clearance Certificate',
        'business_license_path' => 'Business License',
        'lease_agreement_path' => t('Lease Agreement/Proof of Ownership')
    ];
    
    foreach ($attachmentFields as $field => $label) {
        if (!empty($customer[$field])) {
            $businessAttachments[] = [
                'label' => $label,
                'path' => $customer[$field]
            ];
        }
    }
}

// Check for dynamic attachments
$dynamicAttachments = [];
for ($i = 1; $i <= 4; $i++) {
    $pathField = "other_attachment_{$i}_path";
    $labelField = "other_attachment_{$i}_label";
    
    if (!empty($customer[$pathField]) || !empty($customer[$labelField])) {
        $dynamicAttachments[] = [
            'label' => !empty($customer[$labelField]) ? $customer[$labelField] : "Additional Document {$i}",
            'path' => $customer[$pathField] ?? ''
        ];
    }
}
// Data needed by the edit modal
$can_edit_customers  = canEdit('customers');
$can_delete_invoices = canDelete('invoices');
$categories = $pdo->query("SELECT * FROM customer_categories WHERE status = 'active' ORDER BY category_name")->fetchAll(PDO::FETCH_ASSOC);
$projects   = projectsModuleActive()
    ? $pdo->query("SELECT project_id, project_name FROM projects WHERE status = 'active' ORDER BY project_name")->fetchAll(PDO::FETCH_ASSOC)
    : [];

$can_create_lpos = canCreate('lpo');
$can_edit_lpos   = canEdit('lpo');
$can_delete_lpos = canDelete('lpo');

$customer_lpos    = [];
$lpo_total_amount = 0;
$lpo_open_count   = 0;
try {
    $lpo_stmt = $pdo->prepare("
        SELECT * FROM customer_lpos
        WHERE customer_id = ? AND status != 'deleted'
        ORDER BY issue_date DESC, lpo_id DESC
    ");
    $lpo_stmt->execute([$customer_id]);
    $customer_lpos = $lpo_stmt->fetchAll(PDO::FETCH_ASSOC);
    foreach ($customer_lpos as $lpo_row) {
        $lpo_total_amount += (float)$lpo_row['amount'];
        if ($lpo_row['status'] === 'open') $lpo_open_count++;
    }
} catch (PDOException $e) {
    // table may not exist yet — migration pending
}

// Quotations — dedicated table (mirrors sales_orders shape; see
// migrations/2026_05_22_create_quotations_tables.php).
$customer_quotations = [];
try {
    $quo_stmt = $pdo->prepare("
        SELECT * FROM quotations
        WHERE customer_id = ?
        ORDER BY order_date DESC, sales_order_id DESC
    ");
    $quo_stmt->execute([$customer_id]);
    $customer_quotations = $quo_stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    // table may not exist yet
}

// Payments / Receipts — the actual payment transactions (distinct from the
// paid_amount rollup already shown per invoice), with what each one settled.
$customer_payments = [];
try {
    $pay_stmt = $pdo->prepare("
        SELECT p.*, i2.invoice_number AS direct_invoice_number,
            (SELECT GROUP_CONCAT(DISTINCT i.invoice_number SEPARATOR ', ')
               FROM payment_allocations pa
               JOIN invoices i ON i.invoice_id = pa.target_id AND pa.target_type = 'invoice'
              WHERE pa.payment_id = p.payment_id) AS allocated_invoices,
            (SELECT SUM(pa.allocated_amount) FROM payment_allocations pa
              WHERE pa.payment_id = p.payment_id AND pa.target_type = 'advance') AS advance_amount
        FROM payments p
        LEFT JOIN invoices i2 ON i2.invoice_id = p.invoice_id
        WHERE p.customer_id = ?
        ORDER BY p.payment_date DESC, p.payment_id DESC
    ");
    $pay_stmt->execute([$customer_id]);
    $customer_payments = $pay_stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    // table may not exist yet
}

// Deliveries — outbound delivery notes for this customer's orders.
$customer_deliveries = [];
try {
    $dn_stmt = $pdo->prepare("
        SELECT d.*, so.order_number
        FROM deliveries d
        LEFT JOIN sales_orders so ON so.sales_order_id = d.order_id
        WHERE d.customer_id = ?
        ORDER BY d.delivery_date DESC, d.delivery_id DESC
    ");
    $dn_stmt->execute([$customer_id]);
    $customer_deliveries = $dn_stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    // table may not exist yet
}

// Credit Notes + Advances/Deposits — refunds owed and prepayments held on
// account. Advance sub-ledger reuses the shared helpers so the figures match
// Customer Deposits exactly (core/customer_advance.php).
require_once __DIR__ . '/../../../core/customer_advance.php';
$adv_gross = 0.0; $adv_applied = 0.0; $adv_available = 0.0;
try {
    $adv_gross     = customerAdvanceGross($pdo, $customer_id);
    $adv_applied   = customerAdvanceApplied($pdo, $customer_id);
    $adv_available = customerAdvanceAvailable($pdo, $customer_id);
} catch (Throwable $e) {
    // deposit tables may not exist yet
}

$customer_credit_notes = [];
try {
    $cn_stmt = $pdo->prepare("
        SELECT * FROM credit_notes
        WHERE customer_id = ? AND status != 'deleted'
        ORDER BY credit_date DESC, credit_note_id DESC
    ");
    $cn_stmt->execute([$customer_id]);
    $customer_credit_notes = $cn_stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    // table may not exist yet
}

// "Madeni" tab (pos_credit_receivables_plan.md Phase 2b) — Simple POS only,
// same gate as the dedicated "Who Owes Me" page and the same shared helper
// (core/pos_credit_aging.php) so this customer's numbers can never disagree
// with that page or the dashboard.php Credit card.
require_once __DIR__ . '/../../../core/pos_nav.php';
$show_credit_tab = posSimpleModeEnabled();
$credit_counters = ['times_borrowed' => 0, 'times_repaid_on_time' => 0, 'times_repaid_late' => 0, 'currently_owed' => 0.0];
if ($show_credit_tab) {
    require_once __DIR__ . '/../../../core/pos_credit_limit.php';
    require_once __DIR__ . '/../../../core/pos_credit_aging.php';
    $credit_counters = posCreditCustomerCounters($pdo, $customer_id);
}
$can_edit_credit   = $show_credit_tab && canEdit('pos');
$can_delete_credit = $show_credit_tab && canDelete('pos');
// Headroom left on this customer's credit line — asked for explicitly
// ("shows a specific loan available"), computed from the same credit_limit
// the profile card already displays and the same currently_owed the Madeni
// counters above already computed, never a third parallel calculation.
$credit_available = max(0, (float)($customer['credit_limit'] ?? 0) - (float)$credit_counters['currently_owed']);
// "Available Credit" only means something when the customer has a credit line (B6).
$has_credit_line = (float)($customer['credit_limit'] ?? 0) > 0;

// ── Purchase summary (pos_detail_pages_plan.md C2) ──────────────────────────
// What this customer has bought at the POS, net of returns. Recognition rules are
// core/pos_dashboard_metrics.php's ($recOrig/$recRet) so the figure agrees with
// the POS dashboard; scope is api/pos/get_sales.php's (the Sales History tab).
$purchase_summary = ['net' => 0.0, 'count' => 0, 'last' => null, 'avg' => 0.0];
$top_products = [];
try {
    $psScope = scopeFilterSqlNullable('project', 'ps') . scopeFilterSqlNullable('warehouse', 'ps');
    $recOrig = "ps.sale_status IN ('completed','partially_refunded','refunded') AND ps.is_return_sale = 0 AND ps.invoice_id IS NULL";
    $recRet  = "ps.is_return_sale = 1 AND ps.sale_status NOT IN ('voided','cancelled') AND ps.invoice_id IS NULL";
    $q = $pdo->prepare("SELECT COALESCE(SUM(CASE WHEN $recOrig THEN ps.grand_total WHEN $recRet THEN -ps.grand_total ELSE 0 END), 0) AS net,
                               COALESCE(SUM(CASE WHEN $recOrig THEN 1 ELSE 0 END), 0) AS cnt,
                               MAX(CASE WHEN $recOrig THEN ps.sale_date END) AS last
                          FROM pos_sales ps WHERE ps.customer_id = ?" . $psScope);
    $q->execute([(int)$customer_id]);
    $row = $q->fetch(PDO::FETCH_ASSOC) ?: [];
    $purchase_summary['net']   = (float)($row['net'] ?? 0);
    $purchase_summary['count'] = (int)($row['cnt'] ?? 0);
    $purchase_summary['last']  = $row['last'] ?? null;
    $purchase_summary['avg']   = $purchase_summary['count'] > 0 ? $purchase_summary['net'] / $purchase_summary['count'] : 0.0;
    $tq = $pdo->prepare("SELECT p.product_id, p.product_name, p.is_service,
                                SUM(CASE WHEN $recOrig THEN psi.quantity ELSE -psi.quantity END) AS qty,
                                SUM(CASE WHEN $recOrig THEN psi.line_total ELSE -psi.line_total END) AS amount
                           FROM pos_sale_items psi
                           JOIN pos_sales ps ON ps.sale_id = psi.sale_id
                           JOIN products p ON p.product_id = psi.product_id
                          WHERE ps.customer_id = ? AND (($recOrig) OR ($recRet))" . $psScope . "
                          GROUP BY p.product_id, p.product_name, p.is_service
                         HAVING qty > 0
                          ORDER BY amount DESC
                          LIMIT 5");
    $tq->execute([(int)$customer_id]);
    $top_products = $tq->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log('customer_details purchase summary: ' . $e->getMessage());
}

// Simple POS / module-closed decluttering (2026-09-17 request) — the 7
// formal B2B sales-cycle tabs (Sales Orders, Quotations, Invoices, Payments,
// Deliveries, LPOs, Credit Notes & Advances) all belong to ONE tenant
// entitlement, the 'sales' feature (core/feature_registry.php) — a tenant
// that never purchased that module should never see them, independent of
// Simple POS. Additionally collapsed under Simple POS itself (even for a
// tenant that DOES have Sales) via the same $simpleCustomerForm flag
// customers.php's own registration form already uses, via the new
// "Advanced Customer" superadmin override.
require_once __DIR__ . '/../../../core/feature_registry.php';
$simpleCustomerForm = posSimpleModeEnabled() && !advancedCustomerEnabled();
$hideSalesTabs = $simpleCustomerForm || !tenantFeatureEnabled('sales');

// Sales History tab (new, 2026-09-17) — every POS sale (paid AND credit) for
// this customer, not just the open/credit ones Madeni already covers. Gated
// on the 'pos' feature itself (independent of Simple/Advanced) — the same
// "don't show a closed module's tab" principle applied to Sales above.
$show_sales_history_tab = tenantFeatureEnabled('pos');

// Which tab-pane opens by default once the Sales-cycle tabs above may not
// exist at all: prefer Madeni (money owed is the single most useful thing to
// see first for a Simple POS shop), then Sales History, then System Info as
// the last resort so there is always exactly one active pane.
$default_tab_id = 'pane-orders';
if ($hideSalesTabs) {
    $default_tab_id = $show_credit_tab ? 'pane-madeni' : ($show_sales_history_tab ? 'pane-saleshistory' : 'pane-sysinfo');
}

global $company_name, $company_logo;
?>

<div class="container-fluid mt-4 px-4">
    <!-- Print Header (Only visible when printing) -->
    <!-- Print-only Header -->
    <div class="d-none d-print-block text-center mb-4" style="margin-top: 0 !important; padding-top: 0 !important;">
        
        <h4 class="fw-bold text-dark text-uppercase"><?= t('CUSTOMER INFORMATION REPORT') ?></h4>
        <h5 class="text-muted"><?= caseFormat($customer_name) ?> <?= t('(ID:') ?> <?= $customer_id ?>)</h5>
        <div class="mt-2" style="border-top: 2px solid #0d6efd; width: 150px; margin: 0 auto;"></div>
    </div>

    <!-- Breadcrumb -->
    <nav aria-label="breadcrumb" class="mb-4 d-print-none">
        <ol class="breadcrumb">
            <li class="breadcrumb-item"><a href="<?= getUrl('dashboard') ?>"><?= t('Dashboard') ?></a></li>
            <li class="breadcrumb-item"><a href="<?= getUrl('customers') ?>"><?= t('Customers') ?></a></li>
            <li class="breadcrumb-item active"><?= caseFormat($customer_name) ?></li>
        </ol>
    </nav>

    <div class="row mb-3 mb-md-4 d-print-none">
        <div class="col-12">
            <div class="d-flex justify-content-between align-items-start flex-nowrap gap-2">
                <div>
                    <h2 class="mb-0 fs-4 fs-md-2 fw-bold"><i class="bi bi-<?= $isCompany ? 'building' : 'person-badge' ?>"></i> <?= $isCompany ? t('Company View') : t('Customer View') ?></h2>
                    <p class="text-muted mb-0 small mt-1 header-desc">
                        <?= t('Detailed information for') ?> <?= caseFormat($customer_name) ?> • <?= t('Code') ?>: <code><?= caseFormat($customer['customer_code'] ?? 'N/A') ?></code>
                    </p>
                </div>
                <!-- Desktop Actions (Hidden on mobile) -->
                <div class="d-none d-sm-flex gap-2 ms-auto pt-2 flex-shrink-0">
                    <a href="<?= getUrl('customers') ?>" class="btn btn-secondary btn-sm px-2 shadow-sm" title="<?= t('Back to Customers') ?>">
                        <i class="bi bi-arrow-left"></i> <?= t('Back') ?>
                    </a>
                    <button onclick="printDetails()" class="btn btn-info btn-sm px-2 text-white shadow-sm" title="<?= t('Print Details') ?>">
                        <i class="bi bi-printer"></i> <?= t('Print') ?>
                    </button>
                    <?php if ($can_edit_customers): ?>
                    <button type="button" class="btn btn-primary btn-sm px-2 shadow-sm" onclick="editCustomer(<?= $customer_id ?>)" title="<?= t('Edit Customer') ?>">
                        <i class="bi bi-pencil"></i> <?= t('Edit') ?>
                    </button>
                    <?php endif; ?>
                </div>

                <!-- Mobile Actions (Dropdown) -->
                <div class="d-flex d-sm-none ms-auto pt-1 flex-shrink-0">
                    <div class="dropdown">
                        <button class="btn btn-primary btn-sm dropdown-toggle shadow-sm px-2" type="button" data-bs-toggle="dropdown" aria-expanded="false">
                            <i class="bi bi-gear-fill me-1"></i> <?= t('Actions') ?>
                        </button>
                        <ul class="dropdown-menu dropdown-menu-end shadow border-0">
                            <li>
                                <a class="dropdown-item py-2" href="<?= getUrl('customers') ?>">
                                    <i class="bi bi-arrow-left text-secondary"></i> <?= t('Back to Customers') ?>
                                </a>
                            </li>
                            <li>
                                <div class="dropdown-header small text-uppercase fw-bold text-muted pb-1"><?= t('Print Options') ?></div>
                                <button class="dropdown-item py-2" onclick="printDetails('portrait')">
                                    <i class="bi bi-file-earmark-person text-info"></i> <?= t('Print Portrait') ?>
                                </button>
                                <button class="dropdown-item py-2" onclick="printDetails('landscape')">
                                    <i class="bi bi-file-earmark-person text-success" style="transform: rotate(90deg); display: inline-block;"></i> <?= t('Print Landscape') ?>
                                </button>
                            </li>
                            <li><hr class="dropdown-divider"></li>
                            <li>
                                <?php if ($can_edit_customers): ?>
                                <a class="dropdown-item py-2" href="#" onclick="editCustomer(<?= $customer_id ?>)">
                                    <i class="bi bi-pencil text-primary"></i> <?= t('Edit Customer') ?>
                                </a>
                                <?php endif; ?>
                            </li>
                        </ul>
                    </div>
                </div>
            </div>
            <hr class="d-md-none mt-2 mb-0 opacity-25">
        </div>
    </div>

    <?php if (isset($_SESSION['success_message'])): ?>
        <div class="alert alert-success alert-dismissible fade show">
            <?= $_SESSION['success_message'] ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="<?= htmlspecialchars(t('Close')) ?>"></button>
        </div>
        <?php unset($_SESSION['success_message']); ?>
    <?php endif; ?>

    <script>
    $(document).ready(function() {
        // Log that the details page was viewed
        logReportAction('Viewed Customer Details', 'User viewed detailed information for customer #<?= $customer_id ?> (<?= addslashes($customer_name) ?>)');
        
        // Handle printing with logging and orientation
        window.printDetails = function(orientation) {
            logReportAction('Printed Customer Details', 'User generated a ' + orientation + ' printed report for customer #<?= $customer_id ?> (<?= addslashes($customer_name) ?>)');
            
            // Apply orientation class to body
            $('body').removeClass('print-portrait print-landscape').addClass('print-' + orientation);
            
            window.print();
        };

        // Handle edit click with logging
        window.logEditClick = function() {
            logReportAction('Initiated Customer Edit', 'User clicked edit button for customer #<?= $customer_id ?> (<?= addslashes($customer_name) ?>)');
            return true;
        };
    });
    </script>

    <div class="row">
        <!-- Left Column - Photo and Quick Info -->
        <div class="col-md-4 mb-4">
            <?php if (!empty($customer['logo_path']) && file_exists($customer['logo_path'])): ?>
            <div class="card mb-3 shadow-sm border-0 overflow-hidden">
                <style>
                    .logo-box {
                        height: 140px;
                        background: #fff;
                        display: flex;
                        align-items: center;
                        justify-content: center;
                        padding: 15px;
                        border: 1px dashed #e9ecef;
                    }
                    .logo-img {
                        max-width: 100%;
                        max-height: 100%;
                        object-fit: contain;
                        filter: drop-shadow(0 2px 4px rgba(0,0,0,0.05));
                    }
                </style>
                <div class="card-header bg-white border-bottom-0 pt-3 pb-1">
                    <h6 class="mb-0 fw-bold text-primary small text-uppercase" style="letter-spacing: 0.5px;">
                        <i class="bi bi-image me-1"></i> <?= htmlspecialchars(t('Company Logo')) ?>
                    </h6>
                </div>
                <div class="card-body p-3">
                    <div class="logo-box rounded-3">
                        <img src="<?= getUrl($customer['logo_path']) ?>" 
                             class="logo-img" 
                             alt="<?= htmlspecialchars(t('Company Logo')) ?>">
                    </div>
                </div>
            </div>
            <?php endif; ?>

            <!-- Customer/Company Photo Card -->
            <div class="card mb-4">
                <div class="card-header bg-light border-bottom">
                    <h6 class="mb-0 fw-bold text-primary"><i class="bi bi-camera"></i> <?= $isCompany ? t('Company Photo') : t('Customer Photo') ?></h6>
                </div>
                <div class="card-body text-center">
                    <?php if (!empty($customer['photo_path']) && file_exists($customer['photo_path'])): ?>
                        <img src="<?= getUrl($customer['photo_path']) ?>" 
                             class="img-fluid rounded" 
                             style="max-height: 300px; width: auto;" 
                             alt="<?= $isCompany ? t('Company') : t('Customer') ?> Photo">
                    <?php else: ?>
                        <div class="text-muted py-4">
                            <i class="bi bi-<?= $isCompany ? 'building' : 'person-circle' ?>" style="font-size: 4rem;"></i>
                            <p class="mt-2 mb-0"><?= t('No Photo Available') ?></p>
                        </div>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Quick Information Card -->
            <div class="card">
                <div class="card-header bg-light border-bottom">
                    <h6 class="mb-0 fw-bold text-primary"><i class="bi bi-info-circle"></i> <?= t('Quick Information') ?></h6>
                </div>
                <div class="card-body">
                    <table class="table table-sm table-borderless">
                        <tr>
                            <td><strong><?= t('Customer ID') ?>:</strong></td>
                            <td>#<?= caseFormat($customer['customer_id']) ?></td>
                        </tr>
                        <tr>
                            <td><strong><?= $isCompany ? t('Company Name') : t('Name') ?>:</strong></td>
                            <td><?= caseFormat($customer_name) ?></td>
                        </tr>
                        <?php if ($isCompany): ?>
                        <tr>
                            <td><strong><?= t('Representative') ?>:</strong></td>
                            <td><?= caseFormat($representative_name) ?></td>
                        </tr>
                        <?php endif; ?>
                        <?php if (!$simpleCustomerForm): ?>
                        <tr>
                            <td><strong><?= htmlspecialchars(t('Type:')) ?></strong></td>
                            <td>
                                <span class="badge bg-<?= $isCompany ? 'info' : 'primary' ?>">
                                    <?= $isCompany ? t('Company') : t('Individual') ?>
                                </span>
                            </td>
                        </tr>
                        <?php endif; ?>
                        <tr>
                            <td><strong><?= t('Phone') ?>:</strong></td>
                            <td><?= caseFormat($customer['phone']) ?></td>
                        </tr>
                        <?php if (!$simpleCustomerForm): ?>
                        <tr>
                            <td><strong><?= htmlspecialchars(t('Email:')) ?></strong></td>
                            <td><?= caseFormat($customer['email']) ?></td>
                        </tr>
                        <tr>
                            <td><strong><?= htmlspecialchars(t('Category:')) ?></strong></td>
                            <td><?= !empty($customer['category_name']) ? caseFormat($customer['category_name']) : t('Uncategorized') ?></td>
                        </tr>
                        <tr>
                            <td><strong><?= htmlspecialchars(t('Year:')) ?></strong></td>
                            <td><?= !empty($customer['year']) ? caseFormat($customer['year']) : '<span class="text-muted">N/A</span>' ?></td>
                        </tr>
                        <?php endif; ?>
                        <tr>
                            <td><strong><?= t('Status') ?>:</strong></td>
                            <td>
                                <?php
                                $status_class = 'secondary';
                                switch($customer['status'] ?? 'active') {
                                    case 'active': $status_class = 'success'; break;
                                    case 'inactive': $status_class = 'warning'; break;
                                    case 'suspended': $status_class = 'danger'; break;
                                    case 'blacklisted': $status_class = 'dark'; break;
                                }
                                ?>
                                <span class="badge bg-<?= $status_class ?>">
                                    <?= t(ucfirst($customer['status'] ?? 'active')) ?>
                                </span>
                            </td>
                        </tr>
                        <?php if (!$isCompany && !empty($customer['tax_id'])): ?>
                        <tr>
                            <td><strong><?= htmlspecialchars(t('Tax ID (TIN):')) ?></strong></td>
                            <td><?= caseFormat($customer['tax_id']) ?></td>
                        </tr>
                        <?php endif; ?>
                        <tr>
                            <td><strong><?= t('Registered') ?>:</strong></td>
                            <td><?= format_date($customer['created_at']) ?></td>
                        </tr>
                    </table>
                </div>
            </div>

            <?php
            // Platform root only (BJP selling the system): the companies this customer pays for.
            require_once __DIR__ . '/../../../core/vendor_context.php';
            if (isPlatformVendorContext()):
            ?>
            <div class="card mt-3" id="platformLinkCard">
                <div class="card-header bg-light border-bottom d-flex justify-content-between align-items-center">
                    <h6 class="mb-0 fw-bold text-primary"><i class="bi bi-globe"></i> <?= t('Platform company') ?></h6>
                    <?php if ($can_edit_customers): ?>
                    <button type="button" class="btn btn-sm btn-outline-primary" id="btnPlatformLink"><i class="bi bi-link-45deg"></i> <?= t('Link') ?></button>
                    <?php endif; ?>
                </div>
                <div class="card-body" id="platformLinkBody"><div class="text-muted small"><?= t('Loading...') ?></div></div>
            </div>
            <script>
            $(function () {
                const URL_ = '<?= buildUrl('api/platform/customer_platform_link.php') ?>', CID = <?= (int)$customer_id ?>;
                const CSRF_ = <?= json_encode(csrf_token()) ?>, CAN = <?= json_encode($can_edit_customers) ?>;
                const T = <?= json_encode([
                    'none' => t('Not linked to any company on the platform.'), 'unlink' => t('Remove link'),
                    'q' => t('Company web address'), 'hint' => t('The address the company logs in at, e.g. dukalajuma'),
                    'save' => t('Link'), 'cancel' => t('Cancel'), 'req' => t('Enter the company web address.'),
                    'unlinkQ' => t('Remove this link?'), 'unlinkTxt' => t('Paid invoices will no longer extend this company\'s access.'),
                    'error' => t('Error'), 'notReady' => t('The platform database has not been upgraded yet. Ask the administrator to run the platform setup.'),
                    'contracts' => t('Subscription contracts'), 'signBjp' => t('Sign as BJP'), 'open' => t('Open'),
                    'awaiting_bjp' => t('Waiting for BJP signature'), 'awaiting_customer' => t('Waiting for the customer'), 'signed' => t('Signed by both'),
                ]) ?>;
                const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
                function render(list, ready) {
                    if (!ready) { $('#platformLinkBody').html(`<div class="small text-muted">${T.notReady}</div>`); $('#btnPlatformLink').addClass('d-none'); return; }
                    if (!list.length) { $('#platformLinkBody').html(`<div class="small text-muted">${T.none}</div>`); return; }
                    $('#platformLinkBody').html(list.map(t => `<div class="d-flex justify-content-between align-items-center border rounded p-2 mb-1">
                        <div><div class="fw-bold">${esc(t.company_name)}</div><small class="text-primary">${esc(t.subdomain)}</small>
                        <span class="badge ms-1" style="background:${t.status === 'active' ? '#0d6efd' : '#e9ecef'};color:${t.status === 'active' ? '#fff' : '#495057'}">${esc(t.status)}</span></div>
                        ${CAN ? `<button type="button" class="btn btn-sm btn-outline-danger" data-unlink="${t.id}" title="${esc(T.unlink)}"><i class="bi bi-x-lg"></i></button>` : ''}
                    </div>`).join(''));
                }
                const SIGN_URL = '<?= getUrl('select_document_add_esignature') ?>', DOC_URL = '<?= getUrl('document_library') ?>';
                function renderContracts(list, canSign) {
                    $('#platformContracts').remove();
                    if (!list.length) return;
                    const badge = st => { const m = { signed: ['#052c65', '#fff'], awaiting_customer: ['#0d6efd', '#fff'], awaiting_bjp: ['#e9ecef', '#495057'] };
                        const [b, f] = m[st] || ['#e9ecef', '#495057']; return `<span class="badge" style="background:${b};color:${f}">${esc(T[st] || st)}</span>`; };
                    $('#platformLinkBody').append(`<div id="platformContracts" class="mt-3"><div class="small fw-bold text-primary mb-1">${T.contracts}</div>` +
                        list.map(k => `<div class="border rounded p-2 mb-1">
                            <div class="d-flex justify-content-between align-items-center gap-2"><span class="fw-bold small">${esc(k.code)}</span>${badge(k.state)}</div>
                            <div class="small text-muted">${esc(k.service || '')} · ${esc(k.period || '')} · ${esc(k.invoice)}</div>
                            <div class="mt-1 d-flex gap-1">
                                ${k.state === 'awaiting_bjp' && canSign ? `<a class="btn btn-sm btn-primary" href="${SIGN_URL}?document_id=${k.document_id}"><i class="bi bi-pen"></i> ${T.signBjp}</a>` : ''}
                                <a class="btn btn-sm btn-outline-primary" href="${DOC_URL}?action=view&document_id=${k.signed_document_id || k.document_id}" target="_blank" rel="noopener"><i class="bi bi-eye"></i> ${T.open}</a>
                            </div></div>`).join('') + '</div>');
                }
                const load = () => $.getJSON(URL_, { customer_id: CID }).done(r => { if (r.success) { render(r.tenants || [], r.ready); renderContracts(r.contracts || [], !!r.can_sign); } });
                const post = data => $.ajax({ url: URL_, type: 'POST', dataType: 'json', data: Object.assign({ _csrf: CSRF_, customer_id: CID }, data) })
                    .done(r => { if (r.success) { load(); Swal.fire({ icon: 'success', title: r.message, timer: 1800, showConfirmButton: false }); }
                                 else Swal.fire({ icon: 'error', title: T.error, text: r.message }); })
                    .fail(x => Swal.fire({ icon: 'error', title: T.error, text: (x.responseJSON || {}).message || '' }));
                $('#btnPlatformLink').on('click', () => Swal.fire({ title: T.q, text: T.hint, input: 'text', showCancelButton: true,
                    confirmButtonText: T.save, cancelButtonText: T.cancel, confirmButtonColor: '#0d6efd',
                    inputAttributes: { autocapitalize: 'off', autocomplete: 'off', maxlength: 63 },
                    inputValidator: v => String(v || '').trim() ? undefined : T.req })
                    .then(x => { if (x.isConfirmed) post({ action: 'link', subdomain: x.value }); }));
                $(document).on('click', '[data-unlink]', function () {
                    const tid = $(this).data('unlink');
                    Swal.fire({ title: T.unlinkQ, text: T.unlinkTxt, icon: 'warning', showCancelButton: true, confirmButtonColor: '#dc3545',
                        confirmButtonText: T.unlink, cancelButtonText: T.cancel }).then(x => { if (x.isConfirmed) post({ action: 'unlink', tenant_id: tid }); });
                });
                load();
            });
            </script>
            <?php endif; ?>
        </div>

        <!-- Right Column - Detailed Information -->
        <div class="col-md-8">
            <div id="customerMainContent">

                <?php if ($hideSalesTabs): ?>
                <!-- Simple POS / module-closed: the 4 cards below are invoice/sales_order
                     derived — always zero here, same reason the tabs are hidden. Swapped
                     for the 2 numbers that actually mean something for this page's
                     audience, reusing the exact same $credit_counters/$credit_available
                     the Madeni tab and the profile card below already compute — never a
                     third calculation of the same figures. -->
                <div class="row g-3 mb-4">
                    <div class="col-6 col-md-6">
                        <div class="card border-0 shadow-sm h-100" style="border-left: 4px solid <?= $credit_counters['currently_owed'] > 0 ? '#dc3545' : '#198754' ?> !important;">
                            <div class="card-body py-3">
                                <div class="d-flex align-items-center mb-1">
                                    <div class="rounded-circle <?= $credit_counters['currently_owed'] > 0 ? 'bg-danger' : 'bg-success' ?> bg-opacity-10 p-2 me-2">
                                        <i class="bi bi-cash-coin <?= $credit_counters['currently_owed'] > 0 ? 'text-danger' : 'text-success' ?>"></i>
                                    </div>
                                    <span class="text-muted small fw-semibold"><?= t('Currently Owed') ?></span>
                                </div>
                                <h5 class="mb-0 fw-bold <?= $credit_counters['currently_owed'] > 0 ? 'text-danger' : 'text-success' ?>"><?= number_format($credit_counters['currently_owed'], 2) ?></h5>
                                <small class="text-muted"><?= $credit_counters['currently_owed'] > 0 ? t('Outstanding amount') : t('Fully settled') ?></small>
                            </div>
                        </div>
                    </div>
                    <?php if ($has_credit_line): ?>
                    <div class="col-6 col-md-6">
                        <div class="card border-0 shadow-sm h-100" style="border-left: 4px solid #0d6efd !important;">
                            <div class="card-body py-3">
                                <div class="d-flex align-items-center mb-1">
                                    <div class="rounded-circle bg-primary bg-opacity-10 p-2 me-2">
                                        <i class="bi bi-wallet2 text-primary"></i>
                                    </div>
                                    <span class="text-muted small fw-semibold"><?= t('Available Credit') ?></span>
                                </div>
                                <h5 class="mb-0 fw-bold text-primary"><?= number_format($credit_available, 2) ?></h5>
                                <small class="text-muted"><?= t('Room left on their credit line') ?></small>
                            </div>
                        </div>
                    </div>
                    <?php endif; ?>
                </div>

                <!-- What this customer buys (pos_detail_pages_plan.md C2) -->
                <div class="row g-2 mb-3">
                    <div class="col-6 col-md-3">
                        <div class="card border-0 shadow-sm text-center p-2 h-100">
                            <div class="fs-6 fw-bold text-primary"><?= format_currency($purchase_summary['net']) ?></div>
                            <div class="small text-muted"><?= t('Total Purchases') ?></div>
                        </div>
                    </div>
                    <div class="col-6 col-md-3">
                        <div class="card border-0 shadow-sm text-center p-2 h-100">
                            <div class="fs-6 fw-bold text-primary"><?= (int)$purchase_summary['count'] ?></div>
                            <div class="small text-muted"><?= t('Number of Purchases') ?></div>
                        </div>
                    </div>
                    <div class="col-6 col-md-3">
                        <div class="card border-0 shadow-sm text-center p-2 h-100">
                            <div class="fs-6 fw-bold text-primary"><?= $purchase_summary['last'] ? format_date($purchase_summary['last']) : '—' ?></div>
                            <div class="small text-muted"><?= t('Last Purchase') ?></div>
                        </div>
                    </div>
                    <div class="col-6 col-md-3">
                        <div class="card border-0 shadow-sm text-center p-2 h-100">
                            <div class="fs-6 fw-bold text-primary"><?= format_currency($purchase_summary['avg']) ?></div>
                            <div class="small text-muted"><?= t('Average per Purchase') ?></div>
                        </div>
                    </div>
                </div>
                <?php if ($top_products): ?>
                <div class="card border-0 shadow-sm mb-4">
                    <div class="card-header bg-white py-2">
                        <h6 class="mb-0 fw-bold text-primary"><i class="bi bi-star me-2"></i><?= t('Most Bought') ?></h6>
                    </div>
                    <ul class="list-group list-group-flush">
                        <?php foreach ($top_products as $tp): ?>
                        <li class="list-group-item d-flex justify-content-between align-items-center gap-2">
                            <a href="<?= getUrl($tp['is_service'] ? 'service_view' : 'products/view') ?>?id=<?= (int)$tp['product_id'] ?>" class="text-decoration-none text-break"><?= caseFormat($tp['product_name']) ?></a>
                            <span class="text-nowrap small"><?= format_number($tp['qty'], 3) ?> · <strong><?= format_currency($tp['amount']) ?></strong></span>
                        </li>
                        <?php endforeach; ?>
                    </ul>
                </div>
                <?php endif; ?>
                <?php else: ?>
                <!-- Financial Summary Cards -->
                <div class="row g-3 mb-4">
                    <div class="col-6 col-md-3">
                        <div class="card border-0 shadow-sm h-100" style="border-left: 4px solid #0d6efd !important;">
                            <div class="card-body py-3">
                                <div class="d-flex align-items-center mb-1">
                                    <div class="rounded-circle bg-primary bg-opacity-10 p-2 me-2">
                                        <i class="bi bi-receipt text-primary"></i>
                                    </div>
                                    <span class="text-muted small fw-semibold"><?= htmlspecialchars(t('Total Billed')) ?></span>
                                </div>
                                <h5 class="mb-0 fw-bold text-dark"><?= number_format($fin_total_billed) ?></h5>
                                <small class="text-muted"><?= $fin_invoice_count ?> <?= htmlspecialchars($fin_invoice_count != 1 ? t('Invoices') : t('Invoice')) ?></small>
                            </div>
                        </div>
                    </div>
                    <div class="col-6 col-md-3">
                        <div class="card border-0 shadow-sm h-100" style="border-left: 4px solid #198754 !important;">
                            <div class="card-body py-3">
                                <div class="d-flex align-items-center mb-1">
                                    <div class="rounded-circle bg-success bg-opacity-10 p-2 me-2">
                                        <i class="bi bi-check-circle text-success"></i>
                                    </div>
                                    <span class="text-muted small fw-semibold"><?= htmlspecialchars(t('Total Paid')) ?></span>
                                </div>
                                <h5 class="mb-0 fw-bold text-success"><?= number_format($fin_total_paid) ?></h5>
                                <small class="text-muted"><?= $fin_total_billed > 0 ? round(($fin_total_paid / $fin_total_billed) * 100) : 0 ?><?= t('% cleared') ?></small>
                            </div>
                        </div>
                    </div>
                    <div class="col-6 col-md-3">
                        <div class="card border-0 shadow-sm h-100" style="border-left: 4px solid <?= $fin_balance_due > 0 ? '#dc3545' : '#198754' ?> !important;">
                            <div class="card-body py-3">
                                <div class="d-flex align-items-center mb-1">
                                    <div class="rounded-circle <?= $fin_balance_due > 0 ? 'bg-danger' : 'bg-success' ?> bg-opacity-10 p-2 me-2">
                                        <i class="bi bi-exclamation-circle <?= $fin_balance_due > 0 ? 'text-danger' : 'text-success' ?>"></i>
                                    </div>
                                    <span class="text-muted small fw-semibold"><?= htmlspecialchars(t('Balance Due')) ?></span>
                                </div>
                                <h5 class="mb-0 fw-bold <?= $fin_balance_due > 0 ? 'text-danger' : 'text-success' ?>"><?= number_format($fin_balance_due) ?></h5>
                                <small class="text-muted"><?= $fin_balance_due > 0 ? t('Outstanding amount') : t('Fully settled') ?></small>
                            </div>
                        </div>
                    </div>
                    <div class="col-6 col-md-3">
                        <div class="card border-0 shadow-sm h-100" style="border-left: 4px solid #6f42c1 !important;">
                            <div class="card-body py-3">
                                <div class="d-flex align-items-center mb-1">
                                    <div class="rounded-circle bg-purple bg-opacity-10 p-2 me-2" style="background-color:#6f42c120">
                                        <i class="bi bi-cart-check" style="color:#6f42c1"></i>
                                    </div>
                                    <span class="text-muted small fw-semibold"><?= htmlspecialchars(t('Sales Orders')) ?></span>
                                </div>
                                <h5 class="mb-0 fw-bold text-dark"><?= $fin_order_count ?></h5>
                                <small class="text-muted"><?= htmlspecialchars(t('Total orders placed')) ?></small>
                            </div>
                        </div>
                    </div>
                </div>
                <?php endif; ?>
                <!-- End Financial Summary Cards -->

            <?php if ($simpleCustomerForm): ?>
            <!-- Simple POS — one consolidated card instead of the remains of 4 separate
                 ones (Company/Personal/Address/Financial), each mostly empty once their
                 individually-hidden fields are stripped out. Every field shown here is
                 exactly what the Add/Edit Customer form itself collects in Simple mode —
                 nothing more, nothing hidden that has a real value. -->
            <div class="card mb-4">
                <div class="card-header bg-light border-bottom">
                    <h6 class="mb-0 fw-bold text-primary"><i class="bi bi-person-lines-fill"></i> <?= t('Customer Information') ?></h6>
                </div>
                <div class="card-body">
                    <div class="row">
                        <div class="col-6 col-md-6 mb-3">
                            <label class="form-label text-muted small mb-1"><?= t('Full Name') ?></label>
                            <p class="mb-0 fw-semibold fs-7"><?= caseFormat($customer['customer_name']) ?></p>
                        </div>
                        <div class="col-6 col-md-6 mb-3">
                            <label class="form-label text-muted small mb-1"><?= t('Phone') ?></label>
                            <p class="mb-0 fw-semibold fs-7"><?= caseFormat($customer['phone']) ?></p>
                        </div>
                        <div class="col-6 col-md-6 mb-3">
                            <label class="form-label text-muted small mb-1"><?= t('Credit Limit') ?></label>
                            <p class="mb-0 fw-semibold text-primary fs-7"><?= number_format($customer['credit_limit'] ?? 0, 2) ?> <?= caseFormat($customer['currency'] ?? bmsCompanyCurrency()) ?></p>
                        </div>
                        <div class="col-6 col-md-6 mb-3">
                            <label class="form-label text-muted small mb-1"><?= t('Status') ?></label>
                            <p class="mb-0 fw-semibold fs-7"><span class="badge bg-<?= get_status_badge($customer['status']) ?>"><?= t(ucfirst($customer['status'])) ?></span></p>
                        </div>
                        <?php if (!empty($customer['notes'])): ?>
                        <div class="col-12 mb-0">
                            <label class="form-label text-muted small mb-1"><?= t('Notes') ?></label>
                            <p class="mb-0"><?= nl2br(caseFormat($customer['notes'])) ?></p>
                        </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
            <?php else: ?>

            <?php if ($isCompany): ?>
            <!-- Company Information -->
            <div class="card mb-4">
                <div class="card-header bg-light border-bottom">
                    <h6 class="mb-0 fw-bold text-primary"><i class="bi bi-building"></i> <?= htmlspecialchars(t('Company Information')) ?></h6>
                </div>
                <div class="card-body">
                    <div class="row">
                        <div class="col-6 col-md-6 mb-3">
                            <label class="form-label text-muted small mb-1"><?= t('Company Name') ?></label>
                            <p class="mb-0 fw-semibold fs-7"><?= caseFormat($customer['company_name']) ?></p>
                        </div>
                        <div class="col-6 col-md-6 mb-3">
                            <label class="form-label text-muted small mb-1"><?= t('Company Email') ?></label>
                            <p class="mb-0 fw-semibold fs-7 text-truncate"><?= !empty($customer['company_email']) ? caseFormat($customer['company_email']) : '<span class="text-muted">N/A</span>' ?></p>
                        </div>
                        <div class="col-6 col-md-6 mb-3">
                            <label class="form-label text-muted small mb-1"><?= t('Phone Number') ?></label>
                            <p class="mb-0 fw-semibold fs-7"><?= caseFormat($customer['phone']) ?></p>
                        </div>
                        <?php if (!empty($customer['website'])): ?>
                        <div class="col-6 col-md-6 mb-3">
                            <label class="form-label text-muted small mb-1"><?= t('Website') ?></label>
                            <p class="mb-0 fw-semibold fs-7 text-truncate">
                                <a href="<?= safe_output($customer['website']) ?>" target="_blank">
                                    <?= safe_output($customer['website']) ?>
                                </a>
                            </p>
                        </div>
                        <?php endif; ?>
                        <?php if (!empty($customer['registration_number'])): ?>
                        <div class="col-6 col-md-6 mb-3">
                            <label class="form-label text-muted small mb-1"><?= t('Reg Number') ?></label>
                            <p class="mb-0 fw-semibold fs-7"><?= caseFormat($customer['registration_number']) ?></p>
                        </div>
                        <?php endif; ?>
                        <?php if (!empty($customer['tin_number'])): ?>
                        <div class="col-6 col-md-6 mb-3">
                            <label class="form-label text-muted small mb-1"><?= t('TIN Number') ?></label>
                            <p class="mb-0 fw-semibold fs-7"><?= caseFormat($customer['tin_number']) ?></p>
                        </div>
                        <?php endif; ?>
                        <?php if (!empty($customer['vat_number'])): ?>
                        <div class="col-6 col-md-6 mb-3">
                            <label class="form-label text-muted small mb-1"><?= t('VAT Number') ?></label>
                            <p class="mb-0 fw-semibold fs-7"><?= caseFormat($customer['vat_number']) ?></p>
                        </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
            <?php endif; ?>

            <!-- Representative/Personal Information — Simple POS shows only what
                 registration actually collects (Name/Phone); the rest is defaulted/
                 never asked for, so an "N/A" row for it is clutter, not information. -->
            <div class="card mb-4">
                <div class="card-header bg-light border-bottom">
                    <h6 class="mb-0 fw-bold text-primary"><i class="bi bi-<?= $isCompany ? 'person-badge' : 'person-lines-fill' ?>"></i> <?= $isCompany ? t('Company Representative') : t('Personal') ?> <?= t('Information') ?></h6>
                </div>
                <div class="card-body">
                    <div class="row">
                        <div class="col-6 col-md-6 mb-3">
                            <label class="form-label text-muted small mb-1"><?= t('Full Name') ?></label>
                            <p class="mb-0 fw-semibold fs-7"><?= caseFormat($customer['customer_name']) ?></p>
                        </div>
                        <div class="col-6 col-md-6 mb-3">
                            <label class="form-label text-muted small mb-1"><?= t('Phone') ?></label>
                            <p class="mb-0 fw-semibold fs-7"><?= caseFormat($customer['phone']) ?></p>
                        </div>
                        <?php if (!$simpleCustomerForm): ?>
                        <div class="col-6 col-md-6 mb-3">
                            <label class="form-label text-muted small mb-1"><?= t('Title') ?></label>
                            <p class="mb-0 fw-semibold fs-7"><?= !empty($customer['contact_title']) ? caseFormat($customer['contact_title']) : '<span class="text-muted">N/A</span>' ?></p>
                        </div>
                        <div class="col-6 col-md-6 mb-3">
                            <label class="form-label text-muted small mb-1"><?= t('Contact Email') ?></label>
                            <p class="mb-0 fw-semibold fs-7 text-truncate"><?= !empty($customer['email']) ? caseFormat($customer['email']) : '<span class="text-muted">N/A</span>' ?></p>
                        </div>
                         <div class="col-6 col-md-6 mb-3">
                            <label class="form-label text-muted small mb-1"><?= t('Mobile') ?></label>
                            <p class="mb-0 fw-semibold fs-7"><?= caseFormat($customer['mobile']) ?></p>
                        </div>
                        <div class="col-6 col-md-6 mb-3">
                            <label class="form-label text-muted small mb-1"><?= t('Fax') ?></label>
                            <p class="mb-0 fw-semibold fs-7"><?= !empty($customer['fax']) ? caseFormat($customer['fax']) : '<span class="text-muted">N/A</span>' ?></p>
                        </div>
                        <div class="col-12 col-md-12 mb-3">
                            <label class="form-label text-muted small mb-1"><?= t('Linked Project') ?></label>
                            <p class="mb-0 fw-semibold fs-7">
                                <?php if (!empty($customer['linked_project_name'])): ?>
                                    <span class="badge bg-primary-soft text-primary border border-primary">
                                        <i class="bi bi-diagram-3 me-1"></i> <?= caseFormat($customer['linked_project_name']) ?>
                                    </span>
                                <?php else: ?>
                                    <span class="text-muted"><?= htmlspecialchars(t('General / No Project')) ?></span>
                                <?php endif; ?>
                            </p>
                        </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <!-- Additional Notes -->
            <?php if (!empty($customer['notes'])): ?>
            <div class="card mb-4">
                <div class="card-header bg-light border-bottom">
                    <h6 class="mb-0 fw-bold text-primary"><i class="bi bi-journal-text"></i> <?= htmlspecialchars(t('Additional Notes')) ?></h6>
                </div>
                <div class="card-body">
                    <p class="mb-0"><?= nl2br(caseFormat($customer['notes'])) ?></p>
                </div>
            </div>
            <?php endif; ?>

            <?php if (!$simpleCustomerForm): ?>
            <!-- Address Information — never collected in Simple POS registration -->
            <div class="card mb-4">
                <div class="card-header bg-light border-bottom">
                    <h6 class="mb-0 fw-bold text-primary"><i class="bi bi-geo-alt"></i> <?= htmlspecialchars(t('Address Information')) ?></h6>
                </div>
                <div class="card-body">
                    <div class="row">
                        <div class="col-12 col-md-6 mb-3">
                            <label class="form-label text-muted small mb-1"><?= t('Postal Address') ?></label>
                            <p class="mb-0 fw-semibold fs-7"><?= !empty($customer['address']) ? caseFormat($customer['address']) : '<span class="text-muted">N/A</span>' ?></p>
                        </div>
                        <div class="col-6 col-md-3 mb-3">
                            <label class="form-label text-muted small mb-1"><?= t('District') ?></label>
                            <p class="mb-0 fw-semibold fs-7"><?= !empty($customer['city']) ? caseFormat($customer['city']) : '<span class="text-muted">N/A</span>' ?></p>
                        </div>
                        <div class="col-6 col-md-3 mb-3">
                            <label class="form-label text-muted small mb-1"><?= t('State/Region') ?></label>
                            <p class="mb-0 fw-semibold fs-7"><?= !empty($customer['state']) ? caseFormat($customer['state']) : '<span class="text-muted">N/A</span>' ?></p>
                        </div>
                        <div class="col-6 col-md-3 mb-3">
                            <label class="form-label text-muted small mb-1"><?= t('Ward') ?></label>
                            <p class="mb-0 fw-semibold fs-7"><?= !empty($customer['ward']) ? caseFormat($customer['ward']) : '<span class="text-muted">N/A</span>' ?></p>
                        </div>
                        <div class="col-6 col-md-3 mb-3">
                            <label class="form-label text-muted small mb-1"><?= t('Street/Village') ?></label>
                            <p class="mb-0 fw-semibold fs-7"><?= !empty($customer['village']) ? caseFormat($customer['village']) : '<span class="text-muted">N/A</span>' ?></p>
                        </div>
                        <div class="col-6 col-md-3 mb-3">
                            <label class="form-label text-muted small mb-1"><?= t('Country') ?></label>
                            <p class="mb-0 fw-semibold fs-7"><?= !empty($customer['country']) ? caseFormat($customer['country']) : t('Tanzania') ?></p>
                        </div>
                        <div class="col-6 col-md-3 mb-3">
                            <label class="form-label text-muted small mb-1"><?= t('Postal Code') ?></label>
                            <p class="mb-0 fw-semibold fs-7"><?= !empty($customer['postal_code']) ? caseFormat($customer['postal_code']) : '<span class="text-muted">N/A</span>' ?></p>
                        </div>
                    </div>
                </div>
            </div>
            <?php endif; ?>

            <!-- Financial & Banking Information — Simple POS keeps only Credit Limit
                 (the one field its own credit-tracking actually depends on); Payment
                 Terms/Currency/Bank details are never collected there. -->
            <div class="card mb-4 financial-details-card">
                <div class="card-header bg-light border-bottom">
                    <h6 class="mb-0 fw-bold text-primary"><i class="bi bi-cash-stack"></i> <?= htmlspecialchars(t('Financial & Banking Details')) ?></h6>
                </div>
                <div class="card-body">
                    <div class="row">
                        <div class="col-6 col-md-4 mb-3">
                            <label class="form-label text-muted small mb-1"><?= t('Credit Limit') ?></label>
                            <p class="mb-0 fw-semibold text-primary fs-7"><?= number_format($customer['credit_limit'] ?? 0, 2) ?> <?= caseFormat($customer['currency'] ?? bmsCompanyCurrency()) ?></p>
                        </div>
                        <?php if (!$simpleCustomerForm): ?>
                        <div class="col-6 col-md-4 mb-3">
                            <label class="form-label text-muted small mb-1"><?= t('Payment Terms') ?></label>
                            <p class="mb-0 fw-semibold fs-7"><?= !empty($customer['payment_terms']) ? ucwords(str_replace('_', ' ', $customer['payment_terms'])) : '<span class="text-muted">N/A</span>' ?></p>
                        </div>
                        <div class="col-6 col-md-4 mb-3">
                            <label class="form-label text-muted small mb-1"><?= t('Currency') ?></label>
                            <p class="mb-0 fw-semibold fs-7"><?= caseFormat($customer['currency'] ?? bmsCompanyCurrency()) ?></p>
                        </div>
                        <div class="col-6 col-md-6 mb-3">
                            <label class="form-label text-muted small mb-1"><?= t('Bank Name') ?></label>
                            <p class="mb-0 fw-semibold fs-7"><?= !empty($customer['bank_name']) ? caseFormat($customer['bank_name']) : '<span class="text-muted">N/A</span>' ?></p>
                        </div>
                        <div class="col-6 col-md-6 mb-3">
                            <label class="form-label text-muted small mb-1"><?= t('Bank Account') ?></label>
                            <p class="mb-0 fw-semibold fs-7"><?= !empty($customer['bank_account']) ? caseFormat($customer['bank_account']) : '<span class="text-muted">N/A</span>' ?></p>
                        </div>
                        <div class="col-12 mb-3">
                            <label class="form-label text-muted small mb-1"><?= t('Bank Address') ?></label>
                            <p class="mb-0 fw-semibold fs-7"><?= !empty($customer['bank_address']) ? nl2br(caseFormat($customer['bank_address'])) : '<span class="text-muted">N/A</span>' ?></p>
                        </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
            <?php endif; ?>




            <?php if ($isCompany && count($companyAttachments) > 0): ?>
            <!-- Company Documents -->
            <div class="card mb-4">
                <div class="card-header bg-light border-bottom">
                    <h6 class="mb-0 fw-bold text-primary"><i class="bi bi-folder-check"></i> <?= htmlspecialchars(t('Company Documents')) ?></h6>
                </div>
                <div class="card-body">
                    <div class="row">
                        <?php foreach ($companyAttachments as $attachment): ?>
                        <div class="col-md-6 mb-3">
                            <div class="border rounded p-3 attachment-card">
                                <h6 class="mb-2"><?= caseFormat($attachment['label']) ?></h6>
                                <?php if (!empty($attachment['path']) && file_exists($attachment['path'])): ?>
                                    <?php
                                    $file_ext = pathinfo($attachment['path'], PATHINFO_EXTENSION);
                                    if (in_array(strtolower($file_ext), ['jpg', 'jpeg', 'png', 'gif'])): ?>
                                        <img src="<?= getUrl($attachment['path']) ?>" 
                                             class="img-fluid rounded border mb-2" 
                                             style="max-height: 150px; width: auto;" 
                                             alt="<?= caseFormat($attachment['label']) ?>">
                                    <?php elseif (strtolower($file_ext) === 'pdf'): ?>
                                        <div class="text-center">
                                            <i class="bi bi-file-earmark-pdf text-danger" style="font-size: 2.5rem;"></i>
                                            <p class="small mb-1"><?= htmlspecialchars(t('PDF Document')) ?></p>
                                        </div>
                                    <?php elseif (in_array(strtolower($file_ext), ['doc', 'docx'])): ?>
                                        <div class="text-center">
                                            <i class="bi bi-file-earmark-word text-primary" style="font-size: 2.5rem;"></i>
                                            <p class="small mb-1"><?= htmlspecialchars(t('Word Document')) ?></p>
                                        </div>
                                    <?php else: ?>
                                        <div class="text-center">
                                            <i class="bi bi-file-earmark" style="font-size: 2.5rem;"></i>
                                            <p class="small mb-1"><?= htmlspecialchars(t('Document')) ?></p>
                                        </div>
                                    <?php endif; ?>
                                    
                                    <div class="text-center mt-2">
                                        <a href="<?= getUrl($attachment['path']) ?>" 
                                           target="_blank" 
                                           class="btn btn-sm btn-outline-primary">
                                            <i class="bi bi-download"></i> <?= htmlspecialchars(t('Download')) ?>
                                        </a>
                                    </div>
                                <?php else: ?>
                                    <p class="text-muted mb-0"><?= htmlspecialchars(t('File not found')) ?></p>
                                <?php endif; ?>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>
            <?php endif; ?>

            <?php if (!$isCompany && count($businessAttachments) > 0): ?>
            <!-- Business Attachments (for individuals) -->
            <div class="card mb-4">
                <div class="card-header bg-light border-bottom">
                    <h6 class="mb-0 fw-bold text-primary"><i class="bi bi-paperclip"></i> <?= htmlspecialchars(t('Business Attachments')) ?></h6>
                </div>
                <div class="card-body">
                    <div class="row">
                        <?php foreach ($businessAttachments as $attachment): ?>
                        <div class="col-md-6 mb-3">
                            <div class="border rounded p-3 attachment-card">
                                <h6 class="mb-2"><?= caseFormat($attachment['label']) ?></h6>
                                <?php if (!empty($attachment['path']) && file_exists($attachment['path'])): ?>
                                    <?php
                                    $file_ext = pathinfo($attachment['path'], PATHINFO_EXTENSION);
                                    if (in_array(strtolower($file_ext), ['jpg', 'jpeg', 'png', 'gif'])): ?>
                                        <img src="<?= getUrl($attachment['path']) ?>" 
                                             class="img-fluid rounded border mb-2" 
                                             style="max-height: 150px; width: auto;" 
                                             alt="<?= caseFormat($attachment['label']) ?>">
                                    <?php elseif (strtolower($file_ext) === 'pdf'): ?>
                                        <div class="text-center">
                                            <i class="bi bi-file-earmark-pdf text-danger" style="font-size: 2.5rem;"></i>
                                            <p class="small mb-1"><?= htmlspecialchars(t('PDF Document')) ?></p>
                                        </div>
                                    <?php elseif (in_array(strtolower($file_ext), ['doc', 'docx'])): ?>
                                        <div class="text-center">
                                            <i class="bi bi-file-earmark-word text-primary" style="font-size: 2.5rem;"></i>
                                            <p class="small mb-1"><?= htmlspecialchars(t('Word Document')) ?></p>
                                        </div>
                                    <?php else: ?>
                                        <div class="text-center">
                                            <i class="bi bi-file-earmark" style="font-size: 2.5rem;"></i>
                                            <p class="small mb-1"><?= htmlspecialchars(t('Document')) ?></p>
                                        </div>
                                    <?php endif; ?>
                                    
                                    <div class="text-center mt-2">
                                        <a href="<?= getUrl($attachment['path']) ?>" 
                                           target="_blank" 
                                           class="btn btn-sm btn-outline-primary">
                                            <i class="bi bi-download"></i> <?= htmlspecialchars(t('Download')) ?>
                                        </a>
                                    </div>
                                <?php else: ?>
                                    <p class="text-muted mb-0"><?= htmlspecialchars(t('File not found')) ?></p>
                                <?php endif; ?>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>
            <?php endif; ?>

            <!-- Other Attachments (dynamic) -->
            <?php if (count($dynamicAttachments) > 0): ?>
            <div class="card mb-4">
                <div class="card-header bg-light border-bottom">
                    <h6 class="mb-0 fw-bold text-primary"><i class="bi bi-files"></i> <?= htmlspecialchars(t('Additional Attachments')) ?></h6>
                </div>
                <div class="card-body">
                    <div class="row">
                        <?php foreach ($dynamicAttachments as $attachment): ?>
                        <div class="col-md-6 mb-3">
                            <div class="border rounded p-3 attachment-card">
                                <h6 class="mb-2"><?= caseFormat($attachment['label']) ?></h6>
                                <?php if (!empty($attachment['path']) && file_exists($attachment['path'])): ?>
                                    <?php
                                    $file_ext = pathinfo($attachment['path'], PATHINFO_EXTENSION);
                                    if (in_array(strtolower($file_ext), ['jpg', 'jpeg', 'png', 'gif'])): ?>
                                        <img src="<?= getUrl($attachment['path']) ?>" 
                                             class="img-fluid rounded border mb-2" 
                                             style="max-height: 150px; width: auto;" 
                                             alt="<?= caseFormat($attachment['label']) ?>">
                                    <?php elseif (strtolower($file_ext) === 'pdf'): ?>
                                        <div class="text-center">
                                            <i class="bi bi-file-earmark-pdf text-danger" style="font-size: 2.5rem;"></i>
                                            <p class="small mb-1"><?= htmlspecialchars(t('PDF Document')) ?></p>
                                        </div>
                                    <?php elseif (in_array(strtolower($file_ext), ['doc', 'docx'])): ?>
                                        <div class="text-center">
                                            <i class="bi bi-file-earmark-word text-primary" style="font-size: 2.5rem;"></i>
                                            <p class="small mb-1"><?= htmlspecialchars(t('Word Document')) ?></p>
                                        </div>
                                    <?php else: ?>
                                        <div class="text-center">
                                            <i class="bi bi-file-earmark" style="font-size: 2.5rem;"></i>
                                            <p class="small mb-1"><?= htmlspecialchars(t('Document')) ?></p>
                                        </div>
                                    <?php endif; ?>
                                    
                                    <div class="text-center mt-2">
                                        <a href="<?= getUrl($attachment['path']) ?>" 
                                           target="_blank" 
                                           class="btn btn-sm btn-outline-primary">
                                            <i class="bi bi-download"></i> <?= htmlspecialchars(t('Download')) ?>
                                        </a>
                                    </div>
                                <?php else: ?>
                                    <p class="text-muted mb-0"><?= htmlspecialchars(t('No file attached')) ?></p>
                                <?php endif; ?>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>
            <?php endif; ?>

            <!-- Section Tabs -->
            <ul class="nav nav-pills flex-nowrap overflow-auto gap-1 mb-3 pb-1 d-print-none" id="customerDetailTabs" role="tablist">
                <?php if (!$hideSalesTabs): ?>
                <li class="nav-item flex-shrink-0" role="presentation">
                    <button class="nav-link <?= $default_tab_id === 'pane-orders' ? 'active' : '' ?>" data-bs-toggle="pill" data-bs-target="#pane-orders" type="button" role="tab"><i class="bi bi-cart-check me-1"></i> <?= htmlspecialchars(t('Sales Orders')) ?></button>
                </li>
                <li class="nav-item flex-shrink-0" role="presentation">
                    <button class="nav-link" data-bs-toggle="pill" data-bs-target="#pane-quotations" type="button" role="tab"><i class="bi bi-file-earmark-ruled me-1"></i> <?= htmlspecialchars(t('Quotations')) ?></button>
                </li>
                <li class="nav-item flex-shrink-0" role="presentation">
                    <button class="nav-link" data-bs-toggle="pill" data-bs-target="#pane-invoices" type="button" role="tab"><i class="bi bi-file-earmark-text me-1"></i> <?= htmlspecialchars(t('Invoices')) ?></button>
                </li>
                <li class="nav-item flex-shrink-0" role="presentation">
                    <button class="nav-link" data-bs-toggle="pill" data-bs-target="#pane-payments" type="button" role="tab"><i class="bi bi-cash-coin me-1"></i> <?= htmlspecialchars(t('Payments')) ?></button>
                </li>
                <li class="nav-item flex-shrink-0" role="presentation">
                    <button class="nav-link" data-bs-toggle="pill" data-bs-target="#pane-deliveries" type="button" role="tab"><i class="bi bi-truck me-1"></i> <?= htmlspecialchars(t('Deliveries')) ?></button>
                </li>
                <?php if (!empty($customer_lpos) || $can_create_lpos): ?>
                <li class="nav-item flex-shrink-0" role="presentation">
                    <button class="nav-link" data-bs-toggle="pill" data-bs-target="#pane-lpos" type="button" role="tab"><i class="bi bi-file-earmark-check me-1"></i> <?= htmlspecialchars(t('LPOs')) ?></button>
                </li>
                <?php endif; ?>
                <li class="nav-item flex-shrink-0" role="presentation">
                    <button class="nav-link" data-bs-toggle="pill" data-bs-target="#pane-creditnotes" type="button" role="tab"><i class="bi bi-arrow-counterclockwise me-1"></i> <?= htmlspecialchars(t('Credit Notes & Advances')) ?></button>
                </li>
                <?php endif; ?>
                <?php if ($show_sales_history_tab): ?>
                <li class="nav-item flex-shrink-0" role="presentation">
                    <button class="nav-link <?= $default_tab_id === 'pane-saleshistory' ? 'active' : '' ?>" data-bs-toggle="pill" data-bs-target="#pane-saleshistory" type="button" role="tab"><i class="bi bi-receipt-cutoff me-1"></i> <?= t('Sales History') ?></button>
                </li>
                <?php endif; ?>
                <?php if ($show_credit_tab): ?>
                <li class="nav-item flex-shrink-0" role="presentation">
                    <button class="nav-link <?= $default_tab_id === 'pane-madeni' ? 'active' : '' ?>" data-bs-toggle="pill" data-bs-target="#pane-madeni" type="button" role="tab"><i class="bi bi-cash-coin me-1"></i> <?= t('Madeni') ?>
                        <?php if ($credit_counters['currently_owed'] > 0): ?><span class="badge bg-danger ms-1"><?= number_format($credit_counters['currently_owed']) ?></span><?php endif; ?>
                    </button>
                </li>
                <?php endif; ?>
                <li class="nav-item flex-shrink-0" role="presentation">
                    <button class="nav-link <?= $default_tab_id === 'pane-sysinfo' ? 'active' : '' ?>" data-bs-toggle="pill" data-bs-target="#pane-sysinfo" type="button" role="tab"><i class="bi bi-clock-history me-1"></i> <?= t('System Info') ?></button>
                </li>
            </ul>
            <div class="tab-content" id="customerDetailTabContent" data-print-band="always">

            <?php if (!$hideSalesTabs): ?>
            <div class="tab-pane fade <?= $default_tab_id === 'pane-orders' ? 'show active' : '' ?>" id="pane-orders" role="tabpanel">
            <!-- Sales Order History -->
            <div class="card border-0 shadow-sm mb-4<?= empty($customer_orders) ? ' d-print-none' : '' ?>">
                <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center">
                    <h6 class="mb-0 fw-bold text-primary">
                        <i class="bi bi-cart-check me-2"></i> <?= htmlspecialchars(t('Sales Order History')) ?>
                        <span class="badge bg-primary ms-2"><?= count($customer_orders) ?> <?= t('Records') ?></span>
                    </h6>
                    <div class="d-flex align-items-center gap-2">
                        <a href="<?= getUrl('sales_order_create') ?>?customer=<?= $customer_id ?>" class="btn btn-primary btn-sm rounded-pill">
                            <i class="bi bi-plus-circle me-1"></i> <?= htmlspecialchars(t('Create New Order')) ?>
                        </a>
                    </div>
                </div>
                <div class="card-body p-0">
                    <div id="ordersTableView">
                    <div class="table-responsive">
                        <table id="customerOrdersTable" class="table table-hover align-middle mb-0">
                            <thead class="bg-light text-uppercase small fw-bold">
                                <tr>
                                    <th class="ps-3"><?= t('Order #') ?></th>
                                    <th><?= t('Date') ?></th>
                                    <th class="text-end"><?= t('Amount') ?></th>
                                    <th class="text-center"><?= t('Items') ?></th>
                                    <th><?= t('Status') ?></th>
                                    <th class="text-end pe-3 d-print-none"><?= t('Actions') ?></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($customer_orders as $order):
                                    $os = strtolower($order['display_status'] ?? 'pending');
                                    $ob = 'secondary';
                                    if ($os == 'completed' || $os == 'delivered') { $ob = 'success'; }
                                    elseif ($os == 'processing' || $os == 'approved') { $ob = 'primary'; }
                                    elseif ($os == 'pending') { $ob = 'warning'; }
                                    elseif ($os == 'cancelled') { $ob = 'danger'; }
                                    elseif ($os == 'partially_delivered') { $ob = 'info'; }
                                ?>
                                    <tr>
                                        <td class="ps-3 fw-bold text-primary"><?= caseFormat($order['order_number']) ?></td>
                                        <td><?= format_date($order['order_date']) ?></td>
                                        <td class="text-end fw-bold"><?= number_format((float)$order['grand_total']) ?> <?= caseFormat($order['currency'] ?? '') ?></td>
                                        <td class="text-center"><span class="badge bg-light text-dark border"><?= (int)$order['total_items'] ?> items</span></td>
                                        <td><span class="badge bg-<?= $ob ?>"><?= strtoupper(str_replace('_',' ',$os)) ?></span></td>
                                        <td class="text-end pe-3 d-print-none">
                                            <a href="<?= getUrl('sales_order_view') ?>?id=<?= $order['sales_order_id'] ?>" class="btn btn-sm btn-outline-primary py-0">
                                                <i class="bi bi-eye"></i>
                                            </a>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    </div><!-- #ordersTableView -->
                    <div id="ordersCardGrid" class="row g-3 px-2 px-md-0 d-none mb-4"></div>
                </div>
            </div>
            </div><!-- #pane-orders -->

            <div class="tab-pane fade" id="pane-quotations" role="tabpanel">
            <!-- Quotations -->
            <div class="card border-0 shadow-sm mb-4<?= empty($customer_quotations) ? ' d-print-none' : '' ?>">
                <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center">
                    <h6 class="mb-0 fw-bold text-primary">
                        <i class="bi bi-file-earmark-ruled me-2"></i> <?= htmlspecialchars(t('Quotations')) ?>
                        <span class="badge bg-primary ms-2"><?= count($customer_quotations) ?> <?= t('Records') ?></span>
                    </h6>
                    <div class="d-flex align-items-center gap-2">
                        <a href="<?= getUrl('quotation_create') ?>" class="btn btn-primary btn-sm rounded-pill">
                            <i class="bi bi-plus-circle me-1"></i> <?= htmlspecialchars(t('New Quotation')) ?>
                        </a>
                    </div>
                </div>
                <div class="card-body p-0">
                    <?php if (empty($customer_quotations)): ?>
                    <div class="text-center py-4 text-muted">
                        <i class="bi bi-file-earmark-x fs-3"></i>
                        <p class="mt-2 mb-0"><?= htmlspecialchars(t('No quotations recorded yet.')) ?></p>
                    </div>
                    <?php else: ?>
                    <div class="d-none d-md-block table-responsive">
                        <table class="table table-hover align-middle mb-0">
                            <thead class="bg-light text-uppercase small fw-bold">
                                <tr>
                                    <th class="ps-3"><?= t('Quote #') ?></th>
                                    <th><?= t('Date') ?></th>
                                    <th><?= t('Valid Until') ?></th>
                                    <th class="text-end"><?= t('Amount') ?></th>
                                    <th><?= t('Status') ?></th>
                                    <th class="text-end pe-3 d-print-none"><?= t('Actions') ?></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($customer_quotations as $quo):
                                    $qs = strtolower($quo['status'] ?? 'draft');
                                    $qb = 'secondary';
                                    if ($qs == 'approved' || $qs == 'completed') { $qb = 'success'; }
                                    elseif ($qs == 'reviewed' || $qs == 'processing') { $qb = 'primary'; }
                                    elseif ($qs == 'pending') { $qb = 'warning'; }
                                    elseif ($qs == 'cancelled') { $qb = 'danger'; }
                                    elseif ($qs == 'shipped' || $qs == 'delivered') { $qb = 'info'; }
                                ?>
                                    <tr>
                                        <td class="ps-3 fw-bold text-primary"><?= caseFormat($quo['order_number']) ?></td>
                                        <td><?= format_date($quo['order_date']) ?></td>
                                        <td><?= !empty($quo['quote_valid_until']) ? format_date($quo['quote_valid_until']) : '—' ?></td>
                                        <td class="text-end fw-bold"><?= number_format((float)$quo['grand_total']) ?> <?= caseFormat($quo['currency'] ?? '') ?></td>
                                        <td><span class="badge bg-<?= $qb ?>"><?= strtoupper(str_replace('_',' ',$qs)) ?></span></td>
                                        <td class="text-end pe-3 d-print-none">
                                            <a href="<?= getUrl('quotation_view') ?>?id=<?= $quo['sales_order_id'] ?>" class="btn btn-sm btn-outline-primary py-0">
                                                <i class="bi bi-eye"></i>
                                            </a>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <div class="d-md-none row g-2 px-2" data-bms-card-pager="25">
                        <?php foreach ($customer_quotations as $quo):
                            $qs = strtolower($quo['status'] ?? 'draft');
                            $qb = 'secondary';
                            if ($qs == 'approved' || $qs == 'completed') { $qb = 'success'; }
                            elseif ($qs == 'reviewed' || $qs == 'processing') { $qb = 'primary'; }
                            elseif ($qs == 'pending') { $qb = 'warning'; }
                            elseif ($qs == 'cancelled') { $qb = 'danger'; }
                            elseif ($qs == 'shipped' || $qs == 'delivered') { $qb = 'info'; }
                        ?>
                        <div class="col-12">
                            <div class="card border-0 shadow-sm" style="border-radius:10px;">
                                <div class="card-body p-3">
                                    <div class="d-flex justify-content-between align-items-start mb-1">
                                        <span class="fw-bold text-primary" style="font-size:0.9rem;"><?= caseFormat($quo['order_number']) ?></span>
                                        <span class="badge bg-<?= $qb ?>"><?= strtoupper(str_replace('_',' ',$qs)) ?></span>
                                    </div>
                                    <div style="font-size:0.8rem;color:#555;">
                                        <small class="text-muted"><?= htmlspecialchars(t('Date:')) ?></small> <?= format_date($quo['order_date']) ?><br>
                                        <small class="text-muted"><?= htmlspecialchars(t('Amount:')) ?></small> <strong><?= number_format((float)$quo['grand_total']) ?> <?= caseFormat($quo['currency'] ?? '') ?></strong>
                                    </div>
                                </div>
                                <div class="card-footer bg-white border-top p-0" style="border-radius:0 0 10px 10px;">
                                    <div style="display:flex;flex-wrap:nowrap;gap:4px;padding:6px;">
                                        <a href="<?= getUrl('quotation_view') ?>?id=<?= $quo['sales_order_id'] ?>" style="flex:1;padding:3px 4px;font-size:0.72rem;" class="btn btn-sm btn-outline-primary"><i class="bi bi-eye"></i></a>
                                    </div>
                                </div>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
            </div><!-- #pane-quotations -->

            <div class="tab-pane fade" id="pane-invoices" role="tabpanel">
            <!-- Invoice & Payment History -->
            <div class="card border-0 shadow-sm mb-4<?= empty($customer_invoices) ? ' d-print-none' : '' ?>">
                <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center">
                    <h6 class="mb-0 fw-bold text-primary">
                        <i class="bi bi-file-earmark-text me-2"></i> <?= htmlspecialchars(t('Invoice & Payment History')) ?>
                        <span class="badge bg-success ms-2"><?= count($customer_invoices) ?> <?= t('Records') ?></span>
                    </h6>
                    <div class="d-flex align-items-center gap-2">
                        <a href="<?= getUrl('invoice_create') ?>?customer=<?= $customer_id ?>" class="btn btn-success btn-sm rounded-pill">
                            <i class="bi bi-plus-circle me-1"></i> <?= htmlspecialchars(t('New Invoice')) ?>
                        </a>
                    </div>
                </div>
                <div class="card-body p-0">
                    <div id="invoicesTableView">
                    <div class="table-responsive">
                        <table id="customerInvoicesTable" class="table table-hover align-middle mb-0">
                            <thead class="bg-light text-uppercase small fw-bold">
                                <tr>
                                    <th class="ps-3"><?= t('Invoice #') ?></th>
                                    <th><?= t('Date') ?></th>
                                    <th class="text-end"><?= t('Total Amount') ?></th>
                                    <th class="text-end"><?= t('Paid') ?></th>
                                    <th class="text-end"><?= t('Balance') ?></th>
                                    <th class="text-center"><?= t('Status') ?></th>
                                    <th class="text-end pe-3 d-print-none"><?= t('Actions') ?></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($customer_invoices as $inv):
                                    $balance = (float)$inv['grand_total'] - (float)$inv['paid_amount'];
                                    $status = strtolower($inv['status']);
                                    $badge = 'secondary';
                                    if ($status == 'paid' || $balance <= 0) {
                                        $badge = 'success'; $status = 'PAID';
                                    } elseif ($balance > 0 && (float)$inv['paid_amount'] > 0) {
                                        $badge = 'info'; $status = 'PARTIAL';
                                    } elseif (strtotime($inv['due_date']) < time() && $balance > 0) {
                                        $badge = 'danger'; $status = 'OVERDUE';
                                    } elseif ($status == 'sent') {
                                        $badge = 'primary'; $status = 'SENT';
                                    }
                                ?>
                                    <tr>
                                        <td class="ps-3 fw-bold text-dark"><?= caseFormat($inv['invoice_number']) ?></td>
                                        <td><?= format_date($inv['invoice_date']) ?></td>
                                        <td class="text-end fw-bold"><?= format_number($inv['grand_total']) ?></td>
                                        <td class="text-end text-success"><?= format_number($inv['paid_amount']) ?></td>
                                        <td class="text-end <?= $balance > 0 ? 'text-danger fw-bold' : 'text-muted' ?>"><?= format_number($balance) ?></td>
                                        <td class="text-center">
                                            <span class="badge bg-<?= $badge ?>"><?= $status ?></span>
                                        </td>
                                        <td class="text-end pe-3 d-print-none">
                                            <div class="dropdown">
                                                <button class="btn btn-sm btn-outline-secondary dropdown-toggle shadow-sm px-2" type="button" data-bs-toggle="dropdown" aria-expanded="false">
                                                    <i class="bi bi-gear-fill me-1"></i>
                                                </button>
                                                <ul class="dropdown-menu dropdown-menu-end shadow border-0 p-2">
                                                    <li><a class="dropdown-item py-2 rounded" href="<?= getUrl('invoice_view') ?>?id=<?= $inv['invoice_id'] ?>"><i class="bi bi-eye text-info me-2"></i> <?= htmlspecialchars(t('View Details')) ?></a></li>
                                                    <?php if ($can_delete_invoices): ?>
                                                    <li><hr class="dropdown-divider"></li>
                                                    <li><a class="dropdown-item py-2 rounded text-danger" href="#" onclick="deleteInvoice(<?= $inv['invoice_id'] ?>)"><i class="bi bi-trash me-2"></i> <?= htmlspecialchars(t('Delete')) ?></a></li>
                                                    <?php endif; ?>
                                                </ul>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    </div><!-- #invoicesTableView -->
                    <div id="invoicesCardGrid" class="row g-3 px-2 px-md-0 d-none mb-4"></div>
                </div>
            </div>
            </div><!-- #pane-invoices -->

            <div class="tab-pane fade" id="pane-payments" role="tabpanel">
            <!-- Payments / Receipts -->
            <div class="card border-0 shadow-sm mb-4<?= empty($customer_payments) ? ' d-print-none' : '' ?>">
                <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center">
                    <h6 class="mb-0 fw-bold text-primary">
                        <i class="bi bi-cash-coin me-2"></i> <?= htmlspecialchars(t('Payments')) ?>
                        <span class="badge bg-success ms-2"><?= count($customer_payments) ?> <?= t('Records') ?></span>
                    </h6>
                </div>
                <div class="card-body p-0">
                    <?php if (empty($customer_payments)): ?>
                    <div class="text-center py-4 text-muted">
                        <i class="bi bi-cash-stack fs-3"></i>
                        <p class="mt-2 mb-0"><?= htmlspecialchars(t('No payments recorded yet.')) ?></p>
                    </div>
                    <?php else: ?>
                    <div class="d-none d-md-block table-responsive">
                        <table class="table table-hover align-middle mb-0">
                            <thead class="bg-light text-uppercase small fw-bold">
                                <tr>
                                    <th class="ps-3"><?= t('Payment #') ?></th>
                                    <th><?= t('Date') ?></th>
                                    <th class="text-end"><?= t('Amount') ?></th>
                                    <th><?= t('Method') ?></th>
                                    <th><?= t('Applied To') ?></th>
                                    <th class="text-center"><?= t('Status') ?></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($customer_payments as $pay):
                                    $ps = strtolower($pay['status'] ?? 'pending');
                                    $pb = ['completed' => 'success', 'pending' => 'warning', 'cancelled' => 'secondary', 'failed' => 'danger'][$ps] ?? 'secondary';
                                    $appliedTo = $pay['allocated_invoices'] ?: $pay['direct_invoice_number'];
                                    if (!empty($pay['advance_amount'])) {
                                        $appliedTo = trim(($appliedTo ? $appliedTo . ' + ' : '') . 'Advance/Deposit');
                                    }
                                    $appliedTo = $appliedTo ?: '—';
                                ?>
                                    <tr>
                                        <td class="ps-3 fw-bold text-dark"><?= caseFormat($pay['payment_number']) ?></td>
                                        <td><?= format_date($pay['payment_date']) ?></td>
                                        <td class="text-end fw-bold text-success"><?= format_number($pay['amount']) ?></td>
                                        <td><span class="badge bg-light text-dark border"><?= ucwords(str_replace('_',' ', $pay['payment_method'] ?? '')) ?></span></td>
                                        <td class="small"><?= caseFormat($appliedTo) ?></td>
                                        <td class="text-center"><span class="badge bg-<?= $pb ?>"><?= strtoupper($ps) ?></span></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <div class="d-md-none row g-2 px-2" data-bms-card-pager="25">
                        <?php foreach ($customer_payments as $pay):
                            $ps = strtolower($pay['status'] ?? 'pending');
                            $pb = ['completed' => 'success', 'pending' => 'warning', 'cancelled' => 'secondary', 'failed' => 'danger'][$ps] ?? 'secondary';
                            $appliedTo = $pay['allocated_invoices'] ?: $pay['direct_invoice_number'];
                            if (!empty($pay['advance_amount'])) {
                                $appliedTo = trim(($appliedTo ? $appliedTo . ' + ' : '') . 'Advance/Deposit');
                            }
                            $appliedTo = $appliedTo ?: '—';
                        ?>
                        <div class="col-12">
                            <div class="card border-0 shadow-sm" style="border-radius:10px;">
                                <div class="card-body p-3">
                                    <div class="d-flex justify-content-between align-items-start mb-1">
                                        <span class="fw-bold text-dark" style="font-size:0.9rem;"><?= caseFormat($pay['payment_number']) ?></span>
                                        <span class="badge bg-<?= $pb ?>"><?= strtoupper($ps) ?></span>
                                    </div>
                                    <div style="font-size:0.8rem;color:#555;">
                                        <small class="text-muted"><?= htmlspecialchars(t('Date:')) ?></small> <?= format_date($pay['payment_date']) ?><br>
                                        <small class="text-muted"><?= htmlspecialchars(t('Amount:')) ?></small> <strong class="text-success"><?= format_number($pay['amount']) ?></strong><br>
                                        <small class="text-muted"><?= htmlspecialchars(t('Applied to:')) ?></small> <?= caseFormat($appliedTo) ?>
                                    </div>
                                </div>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
            </div><!-- #pane-payments -->

            <div class="tab-pane fade" id="pane-deliveries" role="tabpanel">
            <!-- Deliveries -->
            <div class="card border-0 shadow-sm mb-4<?= empty($customer_deliveries) ? ' d-print-none' : '' ?>">
                <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center">
                    <h6 class="mb-0 fw-bold text-primary">
                        <i class="bi bi-truck me-2"></i> <?= htmlspecialchars(t('Deliveries')) ?>
                        <span class="badge bg-primary ms-2"><?= count($customer_deliveries) ?> <?= t('Records') ?></span>
                    </h6>
                </div>
                <div class="card-body p-0">
                    <?php if (empty($customer_deliveries)): ?>
                    <div class="text-center py-4 text-muted">
                        <i class="bi bi-truck fs-3"></i>
                        <p class="mt-2 mb-0"><?= htmlspecialchars(t('No deliveries recorded yet.')) ?></p>
                    </div>
                    <?php else: ?>
                    <div class="d-none d-md-block table-responsive">
                        <table class="table table-hover align-middle mb-0">
                            <thead class="bg-light text-uppercase small fw-bold">
                                <tr>
                                    <th class="ps-3"><?= t('DN #') ?></th>
                                    <th><?= t('Order #') ?></th>
                                    <th><?= t('Delivery Date') ?></th>
                                    <th><?= t('Received By') ?></th>
                                    <th><?= t('Status') ?></th>
                                    <th class="text-end pe-3 d-print-none"><?= t('Actions') ?></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($customer_deliveries as $dn):
                                    $ds = strtolower($dn['status'] ?? 'draft');
                                    $db = ['draft' => 'secondary', 'ready' => 'info', 'in_transit' => 'primary', 'delivered' => 'success', 'cancelled' => 'danger'][$ds] ?? 'secondary';
                                ?>
                                    <tr>
                                        <td class="ps-3 fw-bold text-primary"><?= caseFormat($dn['delivery_number']) ?></td>
                                        <td><?= caseFormat($dn['order_number'], '—') ?></td>
                                        <td><?= format_date($dn['delivery_date']) ?></td>
                                        <td><?= caseFormat($dn['received_by'], '—') ?></td>
                                        <td><span class="badge bg-<?= $db ?>"><?= strtoupper(str_replace('_',' ',$ds)) ?></span></td>
                                        <td class="text-end pe-3 d-print-none">
                                            <a href="<?= getUrl('dn_view') ?>?id=<?= $dn['delivery_id'] ?>" class="btn btn-sm btn-outline-primary py-0">
                                                <i class="bi bi-eye"></i>
                                            </a>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <div class="d-md-none row g-2 px-2" data-bms-card-pager="25">
                        <?php foreach ($customer_deliveries as $dn):
                            $ds = strtolower($dn['status'] ?? 'draft');
                            $db = ['draft' => 'secondary', 'ready' => 'info', 'in_transit' => 'primary', 'delivered' => 'success', 'cancelled' => 'danger'][$ds] ?? 'secondary';
                        ?>
                        <div class="col-12">
                            <div class="card border-0 shadow-sm" style="border-radius:10px;">
                                <div class="card-body p-3">
                                    <div class="d-flex justify-content-between align-items-start mb-1">
                                        <span class="fw-bold text-primary" style="font-size:0.9rem;"><?= caseFormat($dn['delivery_number']) ?></span>
                                        <span class="badge bg-<?= $db ?>"><?= strtoupper(str_replace('_',' ',$ds)) ?></span>
                                    </div>
                                    <div style="font-size:0.8rem;color:#555;">
                                        <small class="text-muted"><?= htmlspecialchars(t('Order:')) ?></small> <?= caseFormat($dn['order_number'], '—') ?><br>
                                        <small class="text-muted"><?= htmlspecialchars(t('Date:')) ?></small> <?= format_date($dn['delivery_date']) ?>
                                    </div>
                                </div>
                                <div class="card-footer bg-white border-top p-0" style="border-radius:0 0 10px 10px;">
                                    <div style="display:flex;flex-wrap:nowrap;gap:4px;padding:6px;">
                                        <a href="<?= getUrl('dn_view') ?>?id=<?= $dn['delivery_id'] ?>" style="flex:1;padding:3px 4px;font-size:0.72rem;" class="btn btn-sm btn-outline-primary"><i class="bi bi-eye"></i></a>
                                    </div>
                                </div>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
            </div><!-- #pane-deliveries -->

            <?php if (!empty($customer_lpos) || $can_create_lpos): ?>
            <div class="tab-pane fade" id="pane-lpos" role="tabpanel">
            <!-- Customer Purchase Orders (LPO) -->
            <div class="card mb-3<?= empty($customer_lpos) ? ' d-print-none' : '' ?>">
                <div class="card-header bg-light border-bottom d-flex justify-content-between align-items-center">
                    <h6 class="mb-0 fw-bold text-primary"><i class="bi bi-file-earmark-text"></i> <?= htmlspecialchars(t('Purchase Orders (LPO)')) ?></h6>
                    <?php if ($can_create_lpos): ?>
                    <a href="<?= getUrl('lpo_create') ?>?customer_id=<?= $customer_id ?>" class="btn btn-sm btn-primary">
                        <i class="bi bi-plus-circle me-1"></i> <?= htmlspecialchars(t('Add LPO')) ?>
                    </a>
                    <?php endif; ?>
                </div>
                <div class="card-body">
                    <div class="row g-2 mb-3">
                        <div class="col-6 col-md-3">
                            <div class="card border-0 bg-light text-center p-2">
                                <div class="fs-5 fw-bold text-primary"><?= count($customer_lpos) ?></div>
                                <div class="small text-muted"><?= htmlspecialchars(t('Total LPOs')) ?></div>
                            </div>
                        </div>
                        <div class="col-6 col-md-3">
                            <div class="card border-0 bg-light text-center p-2">
                                <div class="fs-5 fw-bold text-success"><?= $lpo_open_count ?></div>
                                <div class="small text-muted"><?= htmlspecialchars(t('Open')) ?></div>
                            </div>
                        </div>
                        <div class="col-6 col-md-3">
                            <div class="card border-0 bg-light text-center p-2">
                                <div class="fs-5 fw-bold text-secondary"><?= count($customer_lpos) - $lpo_open_count ?></div>
                                <div class="small text-muted"><?= htmlspecialchars(t('Other Status')) ?></div>
                            </div>
                        </div>
                        <div class="col-6 col-md-3">
                            <div class="card border-0 bg-light text-center p-2">
                                <div class="fs-5 fw-bold text-info"><?= number_format($lpo_total_amount, 0) ?></div>
                                <div class="small text-muted"><?= htmlspecialchars(t('Total Amount')) ?></div>
                            </div>
                        </div>
                    </div>
                    <?php if (empty($customer_lpos)): ?>
                    <div class="text-center py-4 text-muted">
                        <i class="bi bi-file-earmark-x fs-3"></i>
                        <p class="mt-2 mb-0"><?= htmlspecialchars(t('No purchase orders recorded yet.')) ?></p>
                    </div>
                    <?php else: ?>
                    <!-- Desktop table -->
                    <div id="lposTableView" class="table-responsive">
                        <table id="customerLposTable" class="table table-hover align-middle w-100">
                            <thead style="background:#fff;border-bottom:2px solid #dee2e6;">
                                <tr>
                                    <th style="color:#212529;"><?= t('S/NO') ?></th>
                                    <th style="color:#212529;"><?= t('LPO #') ?></th>
                                    <th style="color:#212529;"><?= t('Issue Date') ?></th>
                                    <th style="color:#212529;"><?= t('Expiry Date') ?></th>
                                    <th class="text-end" style="color:#212529;"><?= t('Amount') ?></th>
                                    <th style="color:#212529;"><?= t('Status') ?></th>
                                    <?php if ($can_edit_lpos || $can_delete_lpos): ?>
                                    <th class="text-end" style="color:#212529;"><?= t('Actions') ?></th>
                                    <?php endif; ?>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($customer_lpos as $lpo_idx => $lpo):
                                    $lpo_badges = ['pending'=>'bg-primary','reviewed'=>'bg-info text-dark','approved'=>'bg-success','open'=>'bg-success','partially_fulfilled'=>'bg-primary','fulfilled'=>'bg-success','cancelled'=>'bg-secondary'];
                                    $lpo_badge  = $lpo_badges[$lpo['status']] ?? 'bg-secondary';
                                    $lpo_label  = ucwords(str_replace('_', ' ', $lpo['status']));
                                ?>
                                <tr>
                                    <td class="text-muted"><?= $lpo_idx + 1 ?></td>
                                    <td class="fw-semibold"><?= caseFormat($lpo['lpo_number']) ?></td>
                                    <td><?= date('d M Y', strtotime($lpo['issue_date'])) ?></td>
                                    <td><?= $lpo['expiry_date'] ? date('d M Y', strtotime($lpo['expiry_date'])) : '—' ?></td>
                                    <td class="text-end"><?= caseFormat($lpo['currency']) ?> <?= number_format((float)$lpo['amount'], 2) ?></td>
                                    <td><span class="badge <?= $lpo_badge ?>"><?= $lpo_label ?></span></td>
                                    <?php if ($can_edit_lpos || $can_delete_lpos): ?>
                                    <td class="text-end pe-3">
                                        <div class="dropdown">
                                            <button class="btn btn-sm btn-outline-secondary dropdown-toggle shadow-sm px-2" type="button" data-bs-toggle="dropdown" aria-expanded="false">
                                                <i class="bi bi-gear-fill me-1"></i>
                                            </button>
                                            <ul class="dropdown-menu dropdown-menu-end shadow border-0 p-2">
                                                <li><a class="dropdown-item py-2 rounded" href="<?= getUrl('lpo_view') ?>?id=<?= $lpo['lpo_id'] ?>"><i class="bi bi-eye text-info me-2"></i> <?= htmlspecialchars(t('View Details')) ?></a></li>
                                                <li><a class="dropdown-item py-2 rounded" href="<?= getUrl('print_lpo') ?>?id=<?= $lpo['lpo_id'] ?>" target="_blank"><i class="bi bi-printer text-dark me-2"></i> <?= htmlspecialchars(t('Print')) ?></a></li>
                                                <?php if ($can_edit_lpos || $can_delete_lpos): ?>
                                                <li><hr class="dropdown-divider"></li>
                                                <?php endif; ?>
                                                <?php if ($can_edit_lpos): ?>
                                                <li><a class="dropdown-item py-2 rounded" href="<?= getUrl('lpo_create') ?>?edit=<?= $lpo['lpo_id'] ?>"><i class="bi bi-pencil text-primary me-2"></i> <?= htmlspecialchars(t('Edit')) ?></a></li>
                                                <?php endif; ?>
                                                <?php if ($can_edit_lpos && $can_delete_lpos): ?>
                                                <li><hr class="dropdown-divider"></li>
                                                <?php endif; ?>
                                                <?php if ($can_delete_lpos): ?>
                                                <li><a class="dropdown-item py-2 rounded text-danger" href="#" onclick="deleteLpo(<?= $lpo['lpo_id'] ?>, '<?= addslashes($lpo['lpo_number']) ?>')"><i class="bi bi-trash me-2"></i> <?= htmlspecialchars(t('Delete')) ?></a></li>
                                                <?php endif; ?>
                                            </ul>
                                        </div>
                                    </td>
                                    <?php endif; ?>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <!-- Mobile cards -->
                    <div id="lposCardView" class="row g-2" data-bms-card-pager="25">
                        <?php foreach ($customer_lpos as $lpo):
                            $lpo_badges = ['pending'=>'bg-primary','reviewed'=>'bg-info text-dark','approved'=>'bg-success','open'=>'bg-success','partially_fulfilled'=>'bg-primary','fulfilled'=>'bg-success','cancelled'=>'bg-secondary'];
                            $lpo_badge  = $lpo_badges[$lpo['status']] ?? 'bg-secondary';
                            $lpo_label  = ucwords(str_replace('_', ' ', $lpo['status']));
                        ?>
                        <div class="col-12">
                            <div class="card border-0 shadow-sm" style="border-radius:10px;">
                                <div class="card-body p-3">
                                    <div class="d-flex justify-content-between align-items-start mb-1">
                                        <span class="fw-bold text-primary" style="font-size:0.9rem;"><?= caseFormat($lpo['lpo_number']) ?></span>
                                        <span class="badge <?= $lpo_badge ?>"><?= $lpo_label ?></span>
                                    </div>
                                    <div style="font-size:0.8rem;color:#555;">
                                        <small class="text-muted"><?= htmlspecialchars(t('Issue:')) ?></small> <?= date('d M Y', strtotime($lpo['issue_date'])) ?>
                                        <?php if ($lpo['expiry_date']): ?>&nbsp;<small class="text-muted"><?= htmlspecialchars(t('Expiry:')) ?></small> <?= date('d M Y', strtotime($lpo['expiry_date'])) ?><?php endif; ?><br>
                                        <small class="text-muted"><?= htmlspecialchars(t('Amount:')) ?></small> <strong><?= caseFormat($lpo['currency']) ?> <?= number_format((float)$lpo['amount'], 2) ?></strong>
                                    </div>
                                </div>
                                <div class="card-footer bg-white border-top p-0" style="border-radius:0 0 10px 10px;">
                                    <div style="display:flex;flex-wrap:nowrap;gap:4px;padding:6px;">
                                        <a href="<?= getUrl('lpo_view') ?>?id=<?= $lpo['lpo_id'] ?>" style="flex:1;padding:3px 4px;font-size:0.72rem;" class="btn btn-sm btn-outline-primary"><i class="bi bi-eye"></i></a>
                                        <?php if ($can_edit_lpos): ?>
                                        <a href="<?= getUrl('lpo_create') ?>?edit=<?= $lpo['lpo_id'] ?>" style="flex:1;padding:3px 4px;font-size:0.72rem;" class="btn btn-sm btn-outline-secondary"><i class="bi bi-pencil"></i></a>
                                        <?php endif; ?>
                                        <?php if ($can_delete_lpos): ?>
                                        <button onclick="deleteLpo(<?= $lpo['lpo_id'] ?>, '<?= addslashes($lpo['lpo_number']) ?>')" style="flex:1;padding:3px 4px;font-size:0.72rem;" class="btn btn-sm btn-outline-danger"><i class="bi bi-trash"></i></button>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
            </div><!-- #pane-lpos -->
            <?php endif; ?>

            <div class="tab-pane fade" id="pane-creditnotes" role="tabpanel">
            <!-- Advances / Deposits -->
            <div class="card border-0 shadow-sm mb-4">
                <div class="card-header bg-white py-3">
                    <h6 class="mb-0 fw-bold text-primary"><i class="bi bi-piggy-bank me-2"></i> <?= htmlspecialchars(t('Advances & Deposits')) ?></h6>
                </div>
                <div class="card-body">
                    <div class="row g-2">
                        <div class="col-4">
                            <div class="card border-0 bg-light text-center p-2">
                                <div class="fs-5 fw-bold text-primary"><?= number_format($adv_gross, 2) ?></div>
                                <div class="small text-muted"><?= htmlspecialchars(t('Total Received')) ?></div>
                            </div>
                        </div>
                        <div class="col-4">
                            <div class="card border-0 bg-light text-center p-2">
                                <div class="fs-5 fw-bold text-secondary"><?= number_format($adv_applied, 2) ?></div>
                                <div class="small text-muted"><?= htmlspecialchars(t('Applied to Invoices')) ?></div>
                            </div>
                        </div>
                        <div class="col-4">
                            <div class="card border-0 bg-light text-center p-2">
                                <div class="fs-5 fw-bold text-success"><?= number_format($adv_available, 2) ?></div>
                                <div class="small text-muted"><?= htmlspecialchars(t('Available Balance')) ?></div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Credit Notes -->
            <div class="card border-0 shadow-sm mb-4<?= empty($customer_credit_notes) ? ' d-print-none' : '' ?>">
                <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center">
                    <h6 class="mb-0 fw-bold text-primary">
                        <i class="bi bi-arrow-counterclockwise me-2"></i> <?= htmlspecialchars(t('Credit Notes')) ?>
                        <span class="badge bg-primary ms-2"><?= count($customer_credit_notes) ?> <?= t('Records') ?></span>
                    </h6>
                </div>
                <div class="card-body p-0">
                    <?php if (empty($customer_credit_notes)): ?>
                    <div class="text-center py-4 text-muted">
                        <i class="bi bi-receipt-cutoff fs-3"></i>
                        <p class="mt-2 mb-0"><?= htmlspecialchars(t('No credit notes recorded yet.')) ?></p>
                    </div>
                    <?php else: ?>
                    <div class="d-none d-md-block table-responsive">
                        <table class="table table-hover align-middle mb-0">
                            <thead class="bg-light text-uppercase small fw-bold">
                                <tr>
                                    <th class="ps-3"><?= t('Credit Note #') ?></th>
                                    <th><?= t('Date') ?></th>
                                    <th><?= t('Reason') ?></th>
                                    <th class="text-end"><?= t('Amount') ?></th>
                                    <th><?= t('Status') ?></th>
                                    <th class="text-end pe-3 d-print-none"><?= t('Actions') ?></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($customer_credit_notes as $cn):
                                    $cs = strtolower($cn['status'] ?? 'pending');
                                    $cb = ['pending' => 'warning', 'reviewed' => 'info', 'approved' => 'primary', 'paid' => 'success', 'rejected' => 'danger', 'cancelled' => 'secondary'][$cs] ?? 'secondary';
                                ?>
                                    <tr>
                                        <td class="ps-3 fw-bold text-primary"><?= caseFormat($cn['credit_note_number']) ?></td>
                                        <td><?= format_date($cn['credit_date']) ?></td>
                                        <td class="small"><?= caseFormat($cn['reason'], '—') ?></td>
                                        <td class="text-end fw-bold"><?= format_number($cn['grand_total']) ?></td>
                                        <td><span class="badge bg-<?= $cb ?>"><?= strtoupper($cs) ?></span></td>
                                        <td class="text-end pe-3 d-print-none">
                                            <a href="<?= getUrl('credit_note_view') ?>?id=<?= $cn['credit_note_id'] ?>" class="btn btn-sm btn-outline-primary py-0">
                                                <i class="bi bi-eye"></i>
                                            </a>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <div class="d-md-none row g-2 px-2" data-bms-card-pager="25">
                        <?php foreach ($customer_credit_notes as $cn):
                            $cs = strtolower($cn['status'] ?? 'pending');
                            $cb = ['pending' => 'warning', 'reviewed' => 'info', 'approved' => 'primary', 'paid' => 'success', 'rejected' => 'danger', 'cancelled' => 'secondary'][$cs] ?? 'secondary';
                        ?>
                        <div class="col-12">
                            <div class="card border-0 shadow-sm" style="border-radius:10px;">
                                <div class="card-body p-3">
                                    <div class="d-flex justify-content-between align-items-start mb-1">
                                        <span class="fw-bold text-primary" style="font-size:0.9rem;"><?= caseFormat($cn['credit_note_number']) ?></span>
                                        <span class="badge bg-<?= $cb ?>"><?= strtoupper($cs) ?></span>
                                    </div>
                                    <div style="font-size:0.8rem;color:#555;">
                                        <small class="text-muted"><?= htmlspecialchars(t('Date:')) ?></small> <?= format_date($cn['credit_date']) ?><br>
                                        <small class="text-muted"><?= htmlspecialchars(t('Amount:')) ?></small> <strong><?= format_number($cn['grand_total']) ?></strong>
                                    </div>
                                </div>
                                <div class="card-footer bg-white border-top p-0" style="border-radius:0 0 10px 10px;">
                                    <div style="display:flex;flex-wrap:nowrap;gap:4px;padding:6px;">
                                        <a href="<?= getUrl('credit_note_view') ?>?id=<?= $cn['credit_note_id'] ?>" style="flex:1;padding:3px 4px;font-size:0.72rem;" class="btn btn-sm btn-outline-primary"><i class="bi bi-eye"></i></a>
                                    </div>
                                </div>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
            </div><!-- #pane-creditnotes -->
            <?php endif; ?>

            <?php if ($show_sales_history_tab): ?>
            <div class="tab-pane fade <?= $default_tab_id === 'pane-saleshistory' ? 'show active' : '' ?>" id="pane-saleshistory" role="tabpanel">
            <!-- Sales History (2026-09-17) — every POS sale (paid AND credit) for this
                 customer; Madeni below already covers the open/credit-only view in
                 more detail (repay/void actions) — this is the full picture, read-only. -->
            <div class="card border-0 shadow-sm mb-4">
                <div class="card-header bg-white py-3">
                    <h6 class="mb-0 fw-bold text-primary"><i class="bi bi-receipt-cutoff me-2"></i> <?= wLabel('POS Sales History', 'Sales History') ?></h6>
                </div>
                <div class="card-body p-0">
                    <div id="salesHistoryLoading" class="text-center py-4">
                        <div class="spinner-border text-primary"></div>
                    </div>
                    <div class="table-responsive d-none" id="salesHistoryTableWrap">
                        <table class="table table-hover align-middle mb-0 w-100" id="salesHistoryTable">
                            <thead class="bg-light text-muted small text-uppercase">
                                <tr>
                                    <th style="width:50px;"><?= t('S/NO') ?></th>
                                    <th><?= t('Receipt') ?></th>
                                    <th><?= t('Sale Date') ?></th>
                                    <th class="text-end"><?= t('Amount') ?></th>
                                    <th><?= t('Payment') ?></th>
                                    <th><?= t('Status') ?></th>
                                    <th class="text-end"><?= t('Actions') ?></th>
                                </tr>
                            </thead>
                            <tbody id="salesHistoryBody"></tbody>
                        </table>
                    </div>
                    <div id="salesHistoryCards" class="px-2 d-none" data-bms-card-pager="25"></div>
                    <div class="text-center py-4 d-none" id="salesHistoryEmpty">
                        <i class="bi bi-receipt" style="font-size:2.5rem;color:#ccc;"></i>
                        <p class="mt-2 mb-0 text-muted"><?= wLabel('No POS sales recorded for this customer yet.', 'No sales recorded for this customer yet.') ?></p>
                    </div>
                </div>
            </div>
            </div><!-- #pane-saleshistory -->
            <?php endif; ?>

            <?php if ($show_credit_tab): ?>
            <div class="tab-pane fade <?= $default_tab_id === 'pane-madeni' ? 'show active' : '' ?>" id="pane-madeni" role="tabpanel">
            <!-- Madeni (POS Credit Sales) — pos_credit_receivables_plan.md Phase 2b -->
            <div class="card border-0 shadow-sm mb-4">
                <div class="card-header bg-white py-3">
                    <h6 class="mb-0 fw-bold text-primary"><i class="bi bi-cash-coin me-2"></i> <?= t('Credit History') ?></h6>
                </div>
                <div class="card-body">
                    <div class="row g-2">
                        <div class="col-6 col-md-3">
                            <div class="card border-0 bg-light text-center p-2">
                                <div class="fs-5 fw-bold text-primary"><?= (int)$credit_counters['times_borrowed'] ?></div>
                                <div class="small text-muted"><?= t('Times Borrowed') ?></div>
                            </div>
                        </div>
                        <div class="col-6 col-md-3">
                            <div class="card border-0 bg-light text-center p-2">
                                <div class="fs-5 fw-bold text-success"><?= (int)$credit_counters['times_repaid_on_time'] ?></div>
                                <div class="small text-muted"><?= t('Repaid On Time') ?></div>
                            </div>
                        </div>
                        <div class="col-6 col-md-3">
                            <div class="card border-0 bg-light text-center p-2">
                                <div class="fs-5 fw-bold text-warning"><?= (int)$credit_counters['times_repaid_late'] ?></div>
                                <div class="small text-muted"><?= t('Repaid Late') ?></div>
                            </div>
                        </div>
                        <div class="col-6 col-md-3">
                            <div class="card border-0 bg-light text-center p-2">
                                <div class="fs-5 fw-bold text-danger"><?= number_format($credit_counters['currently_owed'], 2) ?></div>
                                <div class="small text-muted"><?= t('Currently Owed') ?></div>
                            </div>
                        </div>
                        <?php if ($has_credit_line): ?>
                        <div class="col-6 col-md-3">
                            <div class="card border-0 bg-light text-center p-2">
                                <div class="fs-5 fw-bold text-primary"><?= number_format($credit_available, 2) ?></div>
                                <div class="small text-muted"><?= t('Available Credit') ?></div>
                            </div>
                        </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <div class="card border-0 shadow-sm mb-4">
                <div class="card-header bg-white py-3">
                    <h6 class="mb-0 fw-bold text-primary"><i class="bi bi-receipt me-2"></i> <?= t('Open Credit Sales') ?></h6>
                </div>
                <div class="card-body p-0">
                    <div id="madeniAgingLoading" class="text-center py-4">
                        <div class="spinner-border text-primary"></div>
                    </div>
                    <div class="table-responsive d-none" id="madeniAgingTableWrap">
                        <table class="table table-hover align-middle mb-0 w-100" id="madeniAgingTable">
                            <thead class="bg-light text-muted small text-uppercase">
                                <tr>
                                    <th style="width:50px;"><?= t('S/NO') ?></th>
                                    <th><?= t('Customer') ?></th>
                                    <th><?= t('Phone') ?></th>
                                    <th class="text-end"><?= t('Owed') ?></th>
                                    <th><?= t('Sale Date') ?></th>
                                    <th><?= t('Due Date') ?></th>
                                    <th><?= t('Status') ?></th>
                                    <th class="text-center"><?= t('Actions') ?></th>
                                </tr>
                            </thead>
                            <tbody id="madeniAgingBody"></tbody>
                        </table>
                    </div>
                    <!-- Mobile card view (populated by pos-credit-aging.js's drawCallback) -->
                    <div id="madeniAgingCards" class="px-2 d-none"></div>
                    <div class="text-center py-4 d-none" id="madeniAgingEmpty">
                        <i class="bi bi-emoji-smile" style="font-size:2.5rem;color:#ccc;"></i>
                        <p class="mt-2 mb-0 text-muted"><?= t('This customer owes nothing right now') ?></p>
                    </div>
                </div>
            </div>
            </div><!-- #pane-madeni -->

            <!-- Madeni action modals (View/Repay/Edit) — shared IDs with pos-credit-aging.js -->
            <div class="modal fade" id="creditViewModal" tabindex="-1" aria-hidden="true">
                <div class="modal-dialog modal-lg">
                    <div class="modal-content">
                        <div class="modal-header bg-primary text-white">
                            <h5 class="modal-title"><i class="bi bi-eye me-1"></i> <?= t('Credit Sale Details') ?></h5>
                            <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                        </div>
                        <div class="modal-body" id="creditViewBody">
                            <div class="text-center py-4"><div class="spinner-border text-primary"></div></div>
                        </div>
                    </div>
                </div>
            </div>
            <?php if ($can_edit_credit): ?>
            <div class="modal fade" id="creditRepayModal" tabindex="-1" aria-hidden="true">
                <div class="modal-dialog">
                    <div class="modal-content">
                        <form id="creditRepayForm">
                            <div class="modal-header bg-success text-white">
                                <h5 class="modal-title"><i class="bi bi-cash me-1"></i> <?= t('Record Repayment') ?></h5>
                                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                            </div>
                            <div class="modal-body">
                                <input type="hidden" name="sale_id" id="repay_sale_id">
                                <p class="mb-2"><?= t('Customer:') ?> <strong id="repay_customer_name"></strong></p>
                                <p class="mb-3"><?= t('Balance Due:') ?> <strong class="text-danger" id="repay_balance_due"></strong></p>
                                <div class="mb-3">
                                    <label class="form-label small fw-bold"><?= t('Amount') ?> <span class="text-danger">*</span></label>
                                    <input type="number" class="form-control" name="amount" id="repay_amount" step="0.01" min="0.01" required>
                                </div>
                                <div class="mb-3">
                                    <label class="form-label small fw-bold"><?= t('Payment Method') ?></label>
                                    <select class="form-select" name="payment_method" id="repay_method">
                                        <option value="cash"><?= t('Cash') ?></option>
                                        <option value="mobile_money"><?= t('Mobile Money') ?></option>
                                        <option value="bank_transfer"><?= t('Bank Transfer') ?></option>
                                        <option value="card"><?= t('Card') ?></option>
                                    </select>
                                </div>
                                <div class="mb-1">
                                    <label class="form-label small fw-bold"><?= t('Reference') ?> <span class="text-muted">(<?= t('Optional') ?>)</span></label>
                                    <input type="text" class="form-control" name="reference" id="repay_reference">
                                </div>
                            </div>
                            <div class="modal-footer">
                                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><?= t('Cancel') ?></button>
                                <button type="submit" class="btn btn-success"><i class="bi bi-check-circle"></i> <?= t('Record Payment') ?></button>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
            <div class="modal fade" id="creditEditModal" tabindex="-1" aria-hidden="true">
                <div class="modal-dialog">
                    <div class="modal-content">
                        <form id="creditEditForm">
                            <div class="modal-header bg-warning text-dark">
                                <h5 class="modal-title"><i class="bi bi-pencil me-1"></i> <?= t('Edit Due Date') ?></h5>
                                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                            </div>
                            <div class="modal-body">
                                <input type="hidden" name="sale_id" id="edit_sale_id">
                                <div class="mb-3">
                                    <label class="form-label small fw-bold"><?= t('Due Date') ?> <span class="text-danger">*</span></label>
                                    <input type="date" class="form-control" name="due_date" id="edit_due_date" required>
                                </div>
                                <div class="mb-1">
                                    <label class="form-label small fw-bold"><?= t('Notes') ?></label>
                                    <textarea class="form-control" name="notes" id="edit_notes" rows="2"></textarea>
                                </div>
                            </div>
                            <div class="modal-footer">
                                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><?= t('Cancel') ?></button>
                                <button type="submit" class="btn btn-warning"><i class="bi bi-check-circle"></i> <?= t('Save') ?></button>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
            <?php endif; ?>

            <script src="<?= getUrl('assets/js/tables/bms-table-utils.js') ?>?v=<?= @filemtime(ROOT_DIR . '/assets/js/tables/bms-table-utils.js') ?>"></script>
            <script src="<?= getUrl('assets/js/pos-credit-aging.js') ?>?v=<?= @filemtime(ROOT_DIR . '/assets/js/pos-credit-aging.js') ?>"></script>
            <script>
            $(function () {
                PosCreditAging.init({
                    id: 'madeni',
                    tableSel: '#madeniAgingTable',
                    listContainer: '#madeniAgingTableWrap',
                    cardContainer: '#madeniAgingCards',
                    loadingEl: '#madeniAgingLoading',
                    emptyEl: '#madeniAgingEmpty',
                    // Madeni is a Bootstrap tab-pane, not the default active tab —
                    // a DataTable built inside a display:none container measures
                    // every column at zero width, so hold init until it's shown.
                    deferPane: '#pane-madeni',
                    customerId: <?= (int)$customer_id ?>,
                    canEdit: <?= json_encode($can_edit_credit) ?>,
                    canDelete: <?= json_encode($can_delete_credit) ?>,
                    urls: {
                        list:   <?= json_encode(buildUrl('api/pos/get_credit_aging.php')) ?>,
                        detail: <?= json_encode(buildUrl('api/pos/get_credit_sale_detail.php')) ?>,
                        repay:  <?= json_encode(buildUrl('api/pos/receive_payment.php')) ?>,
                        edit:   <?= json_encode(buildUrl('api/pos/update_credit_due_date.php')) ?>,
                        void:   <?= json_encode(buildUrl('api/pos/void_sale.php')) ?>,
                    },
                    i18n: {
                        overdueBy: <?= json_encode(t('Overdue by %d day(s)')) ?>,
                        dueInDays: <?= json_encode(t('Due in %d day(s)')) ?>,
                        dueToday: <?= json_encode(t('Due today')) ?>,
                        noDueDate: <?= json_encode(t('No due date')) ?>,
                        partial: <?= json_encode(t('Partial')) ?>,
                        unpaid: <?= json_encode(t('Unpaid')) ?>,
                        paidInFull: <?= json_encode(t('Paid in full')) ?>,
                        confirmVoidTitle: <?= json_encode(t('Void this credit sale?')) ?>,
                        confirmVoidText: <?= json_encode(t('This reverses the stock and cash. Cannot be undone.')) ?>,
                        voidReasonPlaceholder: <?= json_encode(t('Reason for voiding (required)')) ?>,
                        yesVoid: <?= json_encode(t('Yes, void it')) ?>,
                        cancel: <?= json_encode(t('Cancel')) ?>,
                        success: <?= json_encode(t('Success!')) ?>,
                        error: <?= json_encode(t('Error')) ?>,
                        view: <?= json_encode(t('View')) ?>,
                        actions: <?= json_encode(t('Actions')) ?>,
                        repay: <?= json_encode(t('Repay')) ?>,
                        edit: <?= json_encode(t('Edit')) ?>,
                        delete: <?= json_encode(t('Delete')) ?>,
                        paymentHistory: <?= json_encode(t('Payment History')) ?>,
                        noPaymentsYet: <?= json_encode(t('No payments recorded yet.')) ?>,
                        balanceDue: <?= json_encode(t('Balance Due:')) ?>,
                        saleAmount: <?= json_encode(t('Sale Amount:')) ?>,
                        saleDate: <?= json_encode(t('Sale Date:')) ?>,
                        dueDate: <?= json_encode(t('Due Date:')) ?>,
                        amountHeader: <?= json_encode(t('Amount')) ?>,
                        methodHeader: <?= json_encode(t('Method')) ?>,
                        byHeader: <?= json_encode(t('By')) ?>,
                        phone: <?= json_encode(t('Phone')) ?>,
                        owed: <?= json_encode(t('Owed')) ?>,
                    }
                });

                <?php if ($show_sales_history_tab): ?>
                // Sales History (2026-09-17) — every POS sale (paid + credit) for this
                // customer, read-only. Same deferPane discipline as Madeni above: a
                // table built inside a display:none pane measures zero-width.
                (function () {
                    var loaded = false;
                    // Not globally shared on this page (unlike customers.php, which
                    // defines its own copy too) — small local helpers, same behaviour.
                    function safeOutput(v) { return v === null || v === undefined || v === '' ? '' : $('<div>').text(String(v)).html(); }
                    function formatCurrency(v) { return <?= json_encode(get_setting('currency', 'TZS')) ?> + ' ' + (parseFloat(v) || 0).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 }); }
                    function loadSalesHistory() {
                        if (loaded) return;
                        loaded = true;
                        $.getJSON(<?= json_encode(buildUrl('api/pos/get_sales.php')) ?>, {
                            customer_id: <?= (int)$customer_id ?>,
                            start_date: '2000-01-01',
                            end_date: <?= json_encode(date('Y-m-d')) ?>
                        }, function (res) {
                            $('#salesHistoryLoading').addClass('d-none');
                            var rows = (res && res.success && Array.isArray(res.data)) ? res.data : [];
                            if (rows.length === 0) {
                                $('#salesHistoryEmpty').removeClass('d-none');
                                return;
                            }
                            var isMobile = window.innerWidth < 768;
                            var tbody = $('#salesHistoryBody').empty();
                            var cards = $('#salesHistoryCards').empty();
                            rows.forEach(function (r, i) {
                                var statusBadge = r.sale_status === 'voided'
                                    ? '<span class="badge bg-secondary"><?= t("Voided") ?></span>'
                                    : (r.balance_due > 0.01 ? '<span class="badge bg-warning text-dark"><?= t("Credit") ?></span>' : '<span class="badge bg-success"><?= t("Paid") ?></span>');
                                var receiptLink = <?= json_encode(buildUrl('api/pos/print_receipt.php')) ?> + '?id=' + r.sale_id;
                                tbody.append(
                                    '<tr>' +
                                    '<td>' + (i + 1) + '</td>' +
                                    '<td>' + (r.is_return_sale ? '<i class="bi bi-arrow-return-left text-muted me-1"></i>' : '') + safeOutput(r.receipt_number) + '</td>' +
                                    '<td>' + safeOutput(r.sale_date) + '</td>' +
                                    '<td class="text-end fw-bold">' + formatCurrency(r.grand_total) + '</td>' +
                                    '<td>' + safeOutput(r.payment_method || '-') + '</td>' +
                                    '<td>' + statusBadge + '</td>' +
                                    '<td class="text-end"><a class="btn btn-sm btn-outline-primary" href="' + receiptLink + '" target="_blank"><i class="bi bi-receipt"></i></a></td>' +
                                    '</tr>'
                                );
                                cards.append(
                                    '<div class="card border-0 shadow-sm mb-2"><div class="card-body p-3">' +
                                    '<div class="d-flex justify-content-between align-items-start mb-1">' +
                                    '<div><div class="fw-bold small">' + safeOutput(r.receipt_number) + '</div>' +
                                    '<small class="text-muted">' + safeOutput(r.sale_date) + '</small></div>' +
                                    statusBadge +
                                    '</div>' +
                                    '<div class="d-flex justify-content-between align-items-center mt-2">' +
                                    '<span class="fw-bold text-primary">' + formatCurrency(r.grand_total) + '</span>' +
                                    '<a class="btn btn-sm btn-outline-primary" href="' + receiptLink + '" target="_blank"><i class="bi bi-receipt"></i></a>' +
                                    '</div></div></div>'
                                );
                            });
                            if (isMobile) { $('#salesHistoryCards').removeClass('d-none'); }
                            else { $('#salesHistoryTableWrap').removeClass('d-none'); }
                        }).fail(function () {
                            $('#salesHistoryLoading').addClass('d-none');
                            $('#salesHistoryEmpty').removeClass('d-none');
                        });
                    }
                    if ($('#pane-saleshistory').hasClass('active') || $('#pane-saleshistory').is(':visible')) {
                        loadSalesHistory();
                    }
                    $('[data-bs-target="#pane-saleshistory"]').on('shown.bs.tab', loadSalesHistory);
                })();
                <?php endif; ?>
            });
            </script>
            <style>
            /* ── Mobile custom card view — avatar + labelled-row profile-card
               style, matching pos_credit_customers.php's own copy so the two
               hosts of this shared module never visually drift apart. ── */
            @media (max-width: 768px) {
                .credit-aging-mobile-card {
                    background: #fff;
                    border: 1px solid #e9ecef;
                    border-radius: 10px;
                    padding: 10px 12px;
                    box-shadow: 0 1px 3px rgba(0,0,0,0.06);
                }
                .credit-aging-mobile-card .cag-head {
                    display: flex;
                    align-items: flex-start;
                    gap: 10px;
                    margin-bottom: 8px;
                }
                .credit-aging-mobile-card .cag-avatar {
                    width: 40px;
                    height: 40px;
                    border-radius: 50%;
                    background: #0d6efd;
                    color: #fff;
                    display: flex;
                    align-items: center;
                    justify-content: center;
                    font-weight: 700;
                    font-size: 0.85rem;
                    flex-shrink: 0;
                }
                .credit-aging-mobile-card .cag-name {
                    font-weight: 700;
                    font-size: 0.85rem;
                    text-transform: uppercase;
                    line-height: 1.25;
                }
                .credit-aging-mobile-card .cag-row {
                    display: flex;
                    justify-content: space-between;
                    align-items: center;
                    gap: 8px;
                    padding: 6px 0;
                    border-bottom: 1px solid #f0f0f0;
                    font-size: 0.78rem;
                }
                .credit-aging-mobile-card .cag-row:last-of-type { border-bottom: none; }
                .credit-aging-mobile-card .cag-label {
                    color: #6c757d;
                    text-transform: uppercase;
                    font-size: 0.65rem;
                    letter-spacing: 0.03em;
                    flex-shrink: 0;
                }
                .credit-aging-mobile-card .cag-value { text-align: right; }
                .credit-aging-mobile-card .cag-actions {
                    display: flex;
                    gap: 6px;
                    margin-top: 10px;
                }
                .credit-aging-mobile-card .cag-actions .btn { flex: 1; }
            }
            </style>
            <?php endif; ?>

            <div class="tab-pane fade <?= $default_tab_id === 'pane-sysinfo' ? 'show active' : '' ?>" id="pane-sysinfo" role="tabpanel">
            <!-- System Information -->
            <div class="card">
                <div class="card-header bg-light border-bottom">
                    <h6 class="mb-0 fw-bold text-primary"><i class="bi bi-clock-history"></i> <?= t('System Information') ?></h6>
                </div>
                <div class="card-body">
                    <div class="row">
                        <div class="col-6 col-md-6 mb-3">
                            <label class="form-label text-muted small mb-1"><?= t('Date Created') ?></label>
                            <p class="mb-0 fw-semibold fs-7"><?= date('M d, Y', strtotime($customer['created_at'])) ?></p>
                        </div>
                        <?php if (!empty($customer['updated_at'])): ?>
                        <div class="col-6 col-md-6 mb-3">
                            <label class="form-label text-muted small mb-1"><?= t('Last Updated') ?></label>
                            <p class="mb-0 fw-semibold fs-7"><?= date('M d, Y', strtotime($customer['updated_at'])) ?></p>
                        </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div><!-- System Information card -->
            </div><!-- #pane-sysinfo -->
            </div><!-- #customerDetailTabContent -->
        </div> <!-- End col-md-8 -->
    </div> <!-- End outer row -->
</div> <!-- End container-fluid -->
<!-- Include Bootstrap Icons -->
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.8.1/font/bootstrap-icons.css">

<style>
#customerDetailTabs .nav-link {
    border: 1px solid #dee2e6;
    color: #495057;
    border-radius: 6px;
    font-size: 0.82rem;
    padding: 6px 14px;
    white-space: nowrap;
}
#customerDetailTabs .nav-link.active,
#customerDetailTabs .nav-link:hover {
    background-color: #0d6efd;
    border-color: #0d6efd;
    color: #fff;
}
@media (max-width: 576px) {
    #customerDetailTabs .nav-link { font-size: 0.75rem; padding: 5px 10px; }
}
.fs-7 {
    font-size: 0.8rem !important;
}

.card {
    border: 1px solid rgba(0,0,0,.125);
    box-shadow: 0 2px 4px rgba(0,0,0,.05);
    border-radius: 8px;
    overflow: hidden;
}

.card-header {
    background-color: #f8f9fa !important;
    padding: 12px 15px !important;
}

.card-header h6 {
    font-weight: 700 !important;
    text-transform: uppercase;
    font-size: 0.85rem;
    letter-spacing: 0.5px;
}

.card-body {
    padding: 20px !important;
}

.table-sm td, .table-sm th {
    padding: 8px !important;
}

.badge {
    padding: 5px 10px;
    font-weight: 500;
}


@page { margin: 10mm 8mm 16mm 8mm; }
@media print {
    /* Force visibility and allow natural flow */
    *, *:before, *:after {
        overflow: visible !important;
        height: auto !important;
        min-height: 0 !important;
    }
    
    /* Ensure content columns can break if needed to fit first page */
    .row > .col-md-4, .row > .col-md-8 {
        page-break-inside: auto !important;
        break-inside: auto !important;
        float: left !important;
        display: block !important;
    }
    
    /* Avoid data being hidden by footer and provide safe margins */
    body {
        padding: 0 !important;
        margin: 0 !important;
        background: white !important;
        display: block !important;
    }
    
    .container-fluid, #customerMainContent {
        display: block !important;
        page-break-inside: auto !important;
        break-inside: auto !important;
    }
    
    /* ===== BASE ===== */
    html, body {
        background: white !important;
        font-family: 'Inter', Arial, sans-serif !important;
        font-size: 9pt !important;
        color: #111 !important;
        margin: 0 !important;
        padding: 0 !important;
        width: 100% !important;
    }

    /* ===== STRIP ALL CONTAINERS ===== */
    .container-fluid,
    .container,
    .px-4,
    .mt-4 {
        width: 100% !important;
        max-width: 100% !important;
        padding: 0 !important;
        margin: 0 !important;
        margin-top: 0 !important;
        padding-top: 0 !important;
    }

    /* ===== OUTER ROW: 2-column layout — allow page breaks ===== */
    .row:not(.d-print-none) {
        display: block !important;
        width: 100% !important;
        margin: 0 !important;
        padding: 0 !important;
    }

    /* ===== OUTER LEFT SIDEBAR: Photo + Quick Info (25%) ===== */
    .row > .col-md-4 {
        float: left !important;
        width: 25% !important;
        padding: 0 6pt 0 0 !important;
        box-sizing: border-box !important;
    }

    /* ===== OUTER RIGHT DETAILS COLUMN (75%) ===== */
    .row > .col-md-8 {
        float: left !important;
        width: 75% !important;
        padding: 0 0 0 6pt !important;
        box-sizing: border-box !important;
    }

    /* Clearfix for the block row */
    .row:not(.d-print-none):after {
        content: "";
        display: table;
        clear: both;
    }

    /* ===== INNER COLUMNS (inside cards) ===== */
    .col-6, .col-md-6, .col-md-4, .col-md-3 {
        float: left !important;
        box-sizing: border-box !important;
    }
    .col-6, .col-md-6 { width: 50% !important; padding: 0 3pt !important; }
    .col-md-4 { width: 33.33% !important; padding: 0 3pt !important; }
    .col-md-3 { width: 25% !important; padding: 0 3pt !important; }
    .col-12 { width: 100% !important; float: left !important; }

    /* ===== mb-4/mb-3 spacing adjustments ===== */
    .mb-4 { margin-bottom: 6pt !important; }
    .mb-3 { margin-bottom: 5pt !important; }

    /* ===== CARDS: allow breaking between pages ===== */
    .card {
        border: none !important;
        box-shadow: none !important;
        margin-bottom: 7pt !important;
        border-radius: 0 !important;
        overflow: visible !important;
        width: 100% !important;
        page-break-inside: auto !important;
        break-inside: auto !important;
    }

    /* ===== CARD HEADERS: blue underline style ===== */
    .card-header {
        background: none !important;
        border: none !important;
        border-bottom: 1.5pt solid #0d6efd !important;
        padding: 2pt 0 2pt 0 !important;
        margin-bottom: 4pt !important;
    }
    .card-header h6 {
        font-size: 8pt !important;
        font-weight: 800 !important;
        text-transform: uppercase !important;
        letter-spacing: 0.5px !important;
        color: #0d6efd !important;
        margin: 0 !important;
    }

    /* ===== CARD BODY ===== */
    .card-body {
        padding: 4pt 0 0 0 !important;
    }

    /* ===== FIELD LABELS (e.g. "Company Name") ===== */
    .form-label,
    label.form-label {
        font-size: 6.5pt !important;
        color: #777 !important;
        text-transform: uppercase !important;
        letter-spacing: 0.3px !important;
        margin-bottom: 1pt !important;
        display: block !important;
    }

    .header-desc {
        font-size: 0.7rem !important;
        line-height: 1.3 !important;
        margin-top: 2px !important;
    }

    /* ===== FIELD VALUES ===== */
    .fw-semibold,
    p.fw-semibold {
        font-size: 9pt !important;
        font-weight: 600 !important;
        color: #111 !important;
        margin-bottom: 0 !important;
        word-break: break-word !important;
        line-height: 1.3 !important;
    }

    /* ===== TABLES ===== */
    .table, table {
        width: 100% !important;
        border-collapse: collapse !important;
        font-size: 8.5pt !important;
    }
    .table td, .table th {
        padding: 3pt 4pt !important;
        border-bottom: 0.5pt solid #ddd !important;
        word-break: break-word !important;
    }
    .table-borderless td,
    .table-borderless th {
        border: none !important;
        padding: 2pt 3pt !important;
    }

    /* ===== BADGES ===== */
    .badge {
        border: 0.75pt solid #888 !important;
        background: transparent !important;
        color: #111 !important;
        font-weight: 700 !important;
        font-size: 7pt !important;
        padding: 1pt 4pt !important;
    }

    /* ===== PHOTO ===== */
    .col-md-4 .card-body img {
        max-height: 80pt !important;
        width: auto !important;
        display: block !important;
        margin: 0 auto !important;
    }

    /* ===== TEXT COLORS ===== */
    .text-muted  { color: #666 !important; }
    .text-primary { color: #0d6efd !important; }
    .text-success { color: #198754 !important; }
    .text-danger  { color: #dc3545 !important; }
    .text-dark    { color: #111 !important; }

    /* ===== TAB CONTENT (force all tabs to show) ===== */
    .tab-content > .tab-pane {
        display: block !important;
        opacity: 1 !important;
        visibility: visible !important;
    }

    /* ===== ATTACHMENT CARDS ===== */
    .attachment-card {
        border: 0.5pt solid #ccc !important;
        padding: 4pt !important;
        margin-bottom: 4pt !important;
    }

    /* ===== HIDE NON-PRINTABLE ELEMENTS (FINAL OVERRIDE) ===== */
    #ordersCardGrid, #invoicesCardGrid { display: none !important; }
    .btn, .breadcrumb, .alert, .navbar, footer,
    .d-print-none, nav, .card-header .btn,
    .dropdown, .sidebar, .d-print-none * {
        display: none !important;
        height: 0 !important;
        margin: 0 !important;
        padding: 0 !important;
    }
}

@media (max-width: 767px) {
    .navbar, .page-top-navbar { position: sticky; top: 0; z-index: 1020; }
    #ordersCardGrid .card-footer .btn,
    #invoicesCardGrid .card-footer .btn,
    #ordersCardGrid .card-footer a,
    #invoicesCardGrid .card-footer a {
        flex: 1; min-width: 0; padding: 3px 4px; font-size: 0.72rem;
    }
}
</style>

<script>
// CSRF_TOKEN is declared globally by header.php — declaring it again here
// throws "Identifier 'CSRF_TOKEN' has already been declared" and aborts
// this entire <script> block (silently breaking every onclick / form
// submit / modal on the page).
let dtOrders, dtInvoices;

$(document).ready(function () {
    dtOrders = $('#customerOrdersTable').DataTable({
        pageLength: 10,
        order: [[1, 'desc']],
        responsive: false,
        columnDefs: [{ orderable: false, targets: 5 }],
        language: { emptyTable: <?= tj('No sales orders found for this customer.') ?> },
        drawCallback: function () { renderOrdersCards(); }
    });

    dtInvoices = $('#customerInvoicesTable').DataTable({
        pageLength: 10,
        order: [[1, 'desc']],
        responsive: false,
        columnDefs: [{ orderable: false, targets: 6 }],
        language: { emptyTable: <?= tj('No invoices found for this customer.') ?> },
        drawCallback: function () { renderInvoicesCards(); }
    });

    checkDetailsResponsiveView();
    $(window).on('resize.detailsView', function () { checkDetailsResponsiveView(); });
});

function checkDetailsResponsiveView() {
    const isMobile = window.innerWidth <= 767;
    toggleOrdersView(isMobile ? 'card' : 'table');
    toggleInvoicesView(isMobile ? 'card' : 'table');
}

function toggleOrdersView(mode) {
    if (window.innerWidth <= 767) mode = 'card';
    if (mode === 'card') {
        $('#ordersTableView').addClass('d-none');
        $('#ordersCardGrid').removeClass('d-none');
        renderOrdersCards();
    } else {
        $('#ordersTableView').removeClass('d-none');
        $('#ordersCardGrid').addClass('d-none');
    }
}

function toggleInvoicesView(mode) {
    if (window.innerWidth <= 767) mode = 'card';
    if (mode === 'card') {
        $('#invoicesTableView').addClass('d-none');
        $('#invoicesCardGrid').removeClass('d-none');
        renderInvoicesCards();
    } else {
        $('#invoicesTableView').removeClass('d-none');
        $('#invoicesCardGrid').addClass('d-none');
    }
}

function extractHref(html) {
    const m = String(html).match(/href="([^"]+)"/);
    return m ? m[1] : '#';
}

function renderOrdersCards() {
    const grid = $('#ordersCardGrid');
    if (grid.hasClass('d-none')) return;
    grid.empty();
    if (!dtOrders) return;
    const rows = dtOrders.rows({ page: 'current' }).data();
    if (!rows.length) {
        grid.append('<div class="col-12"><p class="text-center text-muted py-4"><?= htmlspecialchars(t('No sales orders found.')) ?></p></div>');
        return;
    }
    rows.each(function (row) {
        const orderNum = $('<div>').html(row[0]).text().trim();
        const date     = $('<div>').html(row[1]).text().trim();
        const amount   = $('<div>').html(row[2]).text().trim();
        const items    = row[3];
        const status   = row[4];
        const viewUrl  = extractHref(row[5]);
        grid.append(`
            <div class="col-12">
                <div class="card border-0 shadow-sm" style="border-radius:10px;">
                    <div class="card-body p-3">
                        <div class="d-flex justify-content-between align-items-start mb-1">
                            <span class="fw-bold text-primary" style="font-size:0.9rem;">${orderNum}</span>
                            ${status}
                        </div>
                        <div style="font-size:0.8rem;color:#555;">
                            <small class="text-muted"><?= htmlspecialchars(t('Date:')) ?></small> ${date} &nbsp;
                            <small class="text-muted"><?= htmlspecialchars(t('Amount:')) ?></small> <strong>${amount}</strong> &nbsp;
                            <small class="text-muted"><?= htmlspecialchars(t('Items:')) ?></small> ${items}
                        </div>
                    </div>
                    <div class="card-footer bg-white border-top p-0" style="border-radius:0 0 10px 10px;">
                        <div style="display:flex;flex-wrap:nowrap;gap:4px;padding:6px;">
                            <a href="${viewUrl}" style="flex:1;min-width:0;padding:3px 4px;font-size:0.72rem;" class="btn btn-sm btn-outline-primary text-center"><i class="bi bi-eye"></i></a>
                        </div>
                    </div>
                </div>
            </div>`);
    });
}

function deleteInvoice(id) {
    Swal.fire({
        title: <?= tj('Delete Invoice?') ?>, text: <?= tj('This will permanently remove the invoice and its items.') ?>, icon: 'warning',
        showCancelButton: true, confirmButtonColor: '#dc3545', confirmButtonText: <?= tj('Yes, Delete') ?>
    }).then(r => {
        if (!r.isConfirmed) return;
        Swal.fire({ title: <?= tj('Deleting...') ?>, allowOutsideClick: false, didOpen: () => Swal.showLoading() });
        $.post('<?= buildUrl('api/account/delete_invoice.php') ?>', { invoice_id: id }, function (res) {
            if (res.success) {
                Swal.fire({ icon: 'success', title: <?= tj('Deleted!') ?>, text: res.message, timer: 1800, showConfirmButton: false })
                    .then(() => location.reload());
            } else {
                Swal.fire({ icon: 'error', title: <?= tj('Error') ?>, text: res.message || <?= tj('Could not delete invoice.') ?> });
            }
        }, 'json').fail(function () {
            Swal.fire({ icon: 'error', title: <?= tj('Error') ?>, text: <?= tj('Server error.') ?> });
        });
    });
}

function renderInvoicesCards() {
    const grid = $('#invoicesCardGrid');
    if (grid.hasClass('d-none')) return;
    grid.empty();
    if (!dtInvoices) return;
    const rows = dtInvoices.rows({ page: 'current' }).data();
    if (!rows.length) {
        grid.append('<div class="col-12"><p class="text-center text-muted py-4"><?= htmlspecialchars(t('No invoices found.')) ?></p></div>');
        return;
    }
    rows.each(function (row) {
        const invNum  = $('<div>').html(row[0]).text().trim();
        const date    = $('<div>').html(row[1]).text().trim();
        const total   = $('<div>').html(row[2]).text().trim();
        const paid    = $('<div>').html(row[3]).text().trim();
        const balance = $('<div>').html(row[4]).text().trim();
        const status  = row[5];
        const viewUrl  = extractHref(row[6]);
        const invIdMatch = viewUrl.match(/[?&]id=(\d+)/);
        const invId    = invIdMatch ? invIdMatch[1] : '';
        const canDel   = <?= json_encode($can_delete_invoices) ?>;
        const delBtn   = canDel && invId ? `<a href="#" onclick="deleteInvoice(${invId})" style="flex:1;min-width:0;padding:3px 4px;font-size:0.72rem;" class="btn btn-sm btn-outline-danger text-center"><i class="bi bi-trash"></i></a>` : '';
        grid.append(`
            <div class="col-12">
                <div class="card border-0 shadow-sm" style="border-radius:10px;">
                    <div class="card-body p-3">
                        <div class="d-flex justify-content-between align-items-start mb-1">
                            <span class="fw-bold text-dark" style="font-size:0.9rem;">${invNum}</span>
                            ${status}
                        </div>
                        <div style="font-size:0.8rem;color:#555;">
                            <small class="text-muted"><?= htmlspecialchars(t('Date:')) ?></small> ${date}<br>
                            <small class="text-muted"><?= htmlspecialchars(t('Total:')) ?></small> <strong>${total}</strong> &nbsp;
                            <small class="text-muted"><?= htmlspecialchars(t('Paid:')) ?></small> <span class="text-success">${paid}</span> &nbsp;
                            <small class="text-muted"><?= htmlspecialchars(t('Balance:')) ?></small> ${balance}
                        </div>
                    </div>
                    <div class="card-footer bg-white border-top p-0" style="border-radius:0 0 10px 10px;">
                        <div style="display:flex;flex-wrap:nowrap;gap:4px;padding:6px;">
                            <a href="${viewUrl}" style="flex:1;min-width:0;padding:3px 4px;font-size:0.72rem;" class="btn btn-sm btn-outline-success text-center"><i class="bi bi-eye"></i></a>
                            ${delBtn}
                        </div>
                    </div>
                </div>
            </div>`);
    });
}

// ── LPO section ───────────────────────────────────────────────────────────────
<?php if (!empty($customer_lpos)): ?>
$(document).ready(function () {
    const dtLpos = $('#customerLposTable').DataTable({
        pageLength: 10,
        order: [[2, 'desc']],
        responsive: false,
        columnDefs: [
            { orderable: false, targets: -1 },
            $.extend({ targets: 0 }, BMSSerial.column()),
        ],
        language: { emptyTable: <?= tj('No purchase orders found.') ?> }
    });
    function checkLposView() {
        const m = window.innerWidth <= 767;
        $('#lposTableView').toggleClass('d-none', m);
        $('#lposCardView').toggleClass('d-none', !m);
    }
    checkLposView();
    $(window).on('resize.lposView', checkLposView);
});
<?php endif; ?>

// Re-adjust DataTable columns when a tab is shown (fixes hidden-pane rendering)
$('#customerDetailTabs button[data-bs-toggle="pill"]').on('shown.bs.tab', function () {
    ['#customerOrdersTable', '#customerInvoicesTable', '#customerLposTable'].forEach(function (sel) {
        if ($.fn.DataTable.isDataTable(sel)) {
            $(sel).DataTable().columns.adjust();
        }
    });
});

function deleteLpo(lpoId, lpoNumber) {
    Swal.fire({
        title: <?= tj('Delete LPO?') ?>,
        text: <?= tj('Remove LPO "') ?> + (lpoNumber || lpoId) + '"? This cannot be undone.',
        icon: 'warning',
        showCancelButton: true, confirmButtonColor: '#dc3545', confirmButtonText: <?= tj('Yes, Delete') ?>
    }).then(r => {
        if (!r.isConfirmed) return;
        $.post('<?= buildUrl('api/customer/delete_lpo.php') ?>', { lpo_id: lpoId, _csrf: CSRF_TOKEN }, function (res) {
            if (res.success) {
                Swal.fire({ icon: 'success', title: <?= tj('Deleted!') ?>, text: res.message, timer: 1800, showConfirmButton: false })
                    .then(() => location.reload());
            } else {
                Swal.fire({ icon: 'error', title: <?= tj('Error') ?>, text: res.message || <?= tj('Could not delete.') ?> });
            }
        }, 'json').fail(() => Swal.fire(<?= tj('Error') ?>, <?= tj('Server error.') ?>, 'error'));
    });
}

</script>

<?php if ($can_edit_customers): ?>
<!-- Edit Customer Modal — same form as customers.php Actions > Edit Customer -->
<div class="modal fade" id="editCustomerModal" tabindex="-1" aria-labelledby="editCustomerModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-lg">
        <div class="modal-content">
            <div class="modal-header bg-primary text-white">
                <h5 class="modal-title" id="editCustomerModalLabel">
                    <i class="bi bi-pencil-square"></i> <?= htmlspecialchars(t('Edit Customer Details')) ?>
                </h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="<?= htmlspecialchars(t('Close')) ?>"></button>
            </div>
            <form id="editCustomerForm" autocomplete="off">
                <div class="modal-body">
                    <div id="edit-customer-message" class="mb-3"></div>
                    <input type="hidden" id="edit_customer_id" name="customer_id">
                    <?php if ($simpleCustomerForm): ?>
                    <!-- Simple POS — single-area Edit Customer form (2026-09-17 request),
                         same technique as customers.php's own Edit modal: every field NOT
                         shown here rides along as a hidden input, pre-filled by
                         editCustomer()'s own population code with whatever is already
                         stored, so editing here can never silently wipe data entered while
                         Advanced Customer was on (process_edit_customer.php is a
                         full-overwrite update, not a partial patch). -->
                    <div class="row">
                        <div class="col-md-7 mb-3">
                            <label for="edit_customer_name" class="form-label fw-bold"><?= htmlspecialchars(t('Customer Name')) ?> <span class="text-danger">*</span></label>
                            <input type="text" class="form-control form-control-lg" id="edit_customer_name" name="customer_name" required placeholder="<?= t('Enter customer name') ?>">
                        </div>
                        <div class="col-md-5 mb-3">
                            <label for="edit_phone" class="form-label fw-bold"><?= t('Phone Number') ?></label>
                            <input type="text" class="form-control form-control-lg" id="edit_phone" name="phone" placeholder="+255 123 456 789">
                        </div>
                        <div class="col-md-5 mb-3">
                            <label for="edit_credit_limit" class="form-label"><?= htmlspecialchars(t('Credit Limit')) ?> <span class="text-muted small"><?= htmlspecialchars(t('(optional)')) ?></span></label>
                            <input type="number" class="form-control" id="edit_credit_limit" name="credit_limit" step="0.01" placeholder="0.00">
                        </div>
                        <div class="col-md-12 mb-3">
                            <label for="edit_description" class="form-label"><?= htmlspecialchars(t('Notes')) ?> <span class="text-muted small"><?= htmlspecialchars(t('(optional)')) ?></span></label>
                            <textarea class="form-control" id="edit_description" name="description" rows="2" placeholder="<?= t('Anything worth remembering — where they live, how to reach them, etc.') ?>"></textarea>
                        </div>
                    </div>
                    <input type="hidden" id="edit_company_name" name="company_name">
                    <input type="hidden" id="edit_acronym" name="acronym">
                    <input type="hidden" id="edit_category_id" name="category_id">
                    <input type="hidden" id="edit_customer_type" name="customer_type">
                    <input type="hidden" id="edit_status" name="status">
                    <input type="hidden" id="edit_year" name="year">
                    <input type="hidden" id="edit_project_id" name="project_id">
                    <input type="hidden" id="edit_contact_person" name="contact_person">
                    <input type="hidden" id="edit_contact_title" name="contact_title">
                    <input type="hidden" id="edit_email" name="email">
                    <input type="hidden" id="edit_company_email" name="company_email">
                    <input type="hidden" id="edit_mobile" name="mobile">
                    <input type="hidden" id="edit_fax" name="fax">
                    <input type="hidden" id="edit_website" name="website">
                    <input type="hidden" id="edit_country" name="country">
                    <input type="hidden" id="edit_state" name="state">
                    <input type="hidden" id="edit_city" name="city">
                    <input type="hidden" id="edit_ward" name="ward">
                    <input type="hidden" id="edit_village" name="village">
                    <input type="hidden" id="edit_postal_code" name="postal_code">
                    <input type="hidden" id="edit_address" name="address">
                    <input type="hidden" id="edit_postal_address" name="postal_address">
                    <input type="hidden" id="edit_tax_id" name="tax_id">
                    <input type="hidden" id="edit_vat_number" name="vat_number">
                    <input type="hidden" id="edit_payment_terms" name="payment_terms">
                    <input type="hidden" id="edit_currency" name="currency">
                    <input type="hidden" id="edit_bank_name" name="bank_name">
                    <input type="hidden" id="edit_bank_account" name="bank_account">
                    <input type="hidden" id="edit_bank_address" name="bank_address">
                    <?php else: ?>
                    <ul class="nav nav-tabs mb-3" id="editCustomerTabs" role="tablist">
                        <li class="nav-item" role="presentation">
                            <button class="nav-link active" id="edit-basic-tab" data-bs-toggle="tab" data-bs-target="#edit-basic" type="button" role="tab"><?= htmlspecialchars(t('Basic Info')) ?></button>
                        </li>
                        <li class="nav-item" role="presentation">
                            <button class="nav-link" id="edit-contact-tab" data-bs-toggle="tab" data-bs-target="#edit-contact" type="button" role="tab"><?= htmlspecialchars(t('Contact Details')) ?></button>
                        </li>
                        <li class="nav-item" role="presentation">
                            <button class="nav-link" id="edit-address-tab" data-bs-toggle="tab" data-bs-target="#edit-address" type="button" role="tab"><?= htmlspecialchars(t('Address')) ?></button>
                        </li>
                        <li class="nav-item" role="presentation">
                            <button class="nav-link" id="edit-financial-tab" data-bs-toggle="tab" data-bs-target="#edit-financial" type="button" role="tab"><?= htmlspecialchars(t('Financial')) ?></button>
                        </li>
                    </ul>
                    <div class="tab-content" id="editCustomerTabsContent">
                        <!-- Basic Info -->
                        <div class="tab-pane fade show active" id="edit-basic" role="tabpanel">
                            <div class="row">
                                <div class="col-6 mb-3">
                                    <label for="edit_customer_name" class="form-label"><?= htmlspecialchars(t('Customer Name')) ?> <span class="text-danger">*</span></label>
                                    <input type="text" class="form-control" id="edit_customer_name" name="customer_name" required placeholder="<?= t('Enter customer name') ?>">
                                </div>
                                <div class="col-6 mb-3">
                                    <label for="edit_company_name" class="form-label"><?= t('Company Name') ?></label>
                                    <input type="text" class="form-control" id="edit_company_name" name="company_name" placeholder="<?= t('Company name (if different)') ?>">
                                </div>
                                <div class="col-6 mb-3">
                                    <label for="edit_acronym" class="form-label"><?= t('Acronym') ?></label>
                                    <input type="text" class="form-control" id="edit_acronym" name="acronym" placeholder="<?= t('Enter acronym') ?>">
                                </div>
                                <div class="col-6 mb-3">
                                    <label for="edit_logo" class="form-label"><?= t('Company Logo') ?></label>
                                    <input type="file" class="form-control" id="edit_logo" name="logo" accept="image/*">
                                    <div id="logo_container" class="mt-2" style="display:none;">
                                        <img id="edit_logo_preview" src="" alt="<?= htmlspecialchars(t('Logo')) ?>" class="img-thumbnail" style="height:50px;">
                                        <button type="button" class="btn btn-sm btn-danger" onclick="$('#edit_logo_preview').attr('src','');$('#logo_container').hide();$('#remove_logo').val('1');"><i class="bi bi-trash"></i></button>
                                        <input type="hidden" id="remove_logo" name="remove_logo" value="0">
                                    </div>
                                </div>
                                <div class="col-6 mb-3">
                                    <label for="edit_category_id" class="form-label"><?= t('Category') ?></label>
                                    <select class="form-select select2-static" id="edit_category_id" name="category_id">
                                        <option value=""><?= htmlspecialchars(t('Select Category')) ?></option>
                                        <?php foreach ($categories as $cat): ?>
                                        <option value="<?= $cat['category_id'] ?>"><?= caseFormat($cat['category_name']) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="col-6 mb-3">
                                    <label for="edit_customer_type" class="form-label"><?= t('Customer Type') ?></label>
                                    <select class="form-select" id="edit_customer_type" name="customer_type">
                                        <option value="individual"><?= htmlspecialchars(t('Individual')) ?></option>
                                        <option value="business"><?= htmlspecialchars(t('Business')) ?></option>
                                        <option value="government"><?= htmlspecialchars(t('Government')) ?></option>
                                        <option value="ngo"><?= htmlspecialchars(t('NGO')) ?></option>
                                    </select>
                                </div>
                                <div class="col-6 mb-3">
                                    <label for="edit_status" class="form-label"><?= t('Status') ?></label>
                                    <select class="form-select" id="edit_status" name="status">
                                        <option value="active"><?= htmlspecialchars(t('Active')) ?></option>
                                        <option value="inactive"><?= htmlspecialchars(t('Inactive')) ?></option>
                                        <option value="suspended"><?= htmlspecialchars(t('Suspended')) ?></option>
                                        <option value="blacklisted"><?= htmlspecialchars(t('Blacklisted')) ?></option>
                                    </select>
                                </div>
                                <div class="col-6 mb-3">
                                    <label for="edit_year" class="form-label"><?= htmlspecialchars(t('Year')) ?> <span class="text-danger">*</span></label>
                                    <select class="form-select" id="edit_year" name="year" required>
                                        <option value=""><?= htmlspecialchars(t('Select Year')) ?></option>
                                        <?php $cy = date('Y'); for ($y = $cy; $y >= $cy - 10; $y--): ?>
                                        <option value="<?= $y ?>"><?= $y ?></option>
                                        <?php endfor; ?>
                                        <option value="other"><?= htmlspecialchars(t('Other...')) ?></option>
                                    </select>
                                </div>
                                <?php if (projectsModuleActive()): ?>
                                <div class="col-6 mb-3">
                                    <label for="edit_project_id" class="form-label"><?= t('Linked Project (Optional)') ?></label>
                                    <select class="form-select select2-static" id="edit_project_id" name="project_id">
                                        <option value=""><?= htmlspecialchars(t('-- No Project --')) ?></option>
                                        <?php foreach ($projects as $proj): ?>
                                        <option value="<?= $proj['project_id'] ?>"><?= caseFormat($proj['project_name']) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <?php endif; ?>
                                <div class="col-6 mb-3">
                                    <label for="edit_credit_limit" class="form-label"><?= t('Credit Limit') ?></label>
                                    <input type="number" class="form-control" id="edit_credit_limit" name="credit_limit" step="0.01" placeholder="0.00">
                                </div>
                                <div class="col-12 mb-3">
                                    <label for="edit_description" class="form-label"><?= t('Description') ?></label>
                                    <textarea class="form-control" id="edit_description" name="description" rows="2" placeholder="<?= t('Customer description or notes') ?>"></textarea>
                                </div>
                            </div>
                        </div>
                        <!-- Contact Details -->
                        <div class="tab-pane fade" id="edit-contact" role="tabpanel">
                            <div class="row">
                                <div class="col-6 mb-3">
                                    <label for="edit_contact_person" class="form-label"><?= t('Contact Person') ?></label>
                                    <input type="text" class="form-control" id="edit_contact_person" name="contact_person" placeholder="<?= t('Primary contact person') ?>">
                                </div>
                                <div class="col-6 mb-3">
                                    <label for="edit_contact_title" class="form-label"><?= t('Contact Title') ?></label>
                                    <input type="text" class="form-control" id="edit_contact_title" name="contact_title" placeholder="<?= htmlspecialchars(t('e.g., Manager, Director')) ?>">
                                </div>
                                <div class="col-6 mb-3">
                                    <label for="edit_email" class="form-label"><?= t('Contact Email') ?></label>
                                    <input type="email" class="form-control" id="edit_email" name="email" placeholder="contact@example.com">
                                </div>
                                <div class="col-6 mb-3">
                                    <label for="edit_company_email" class="form-label"><?= t('Company Email') ?></label>
                                    <input type="email" class="form-control" id="edit_company_email" name="company_email" placeholder="company@example.com">
                                </div>
                                <div class="col-6 mb-3">
                                    <label for="edit_phone" class="form-label"><?= t('Phone Number') ?></label>
                                    <input type="text" class="form-control" id="edit_phone" name="phone" placeholder="+255 123 456 789">
                                </div>
                                <div class="col-6 mb-3">
                                    <label for="edit_mobile" class="form-label"><?= t('Mobile Number') ?></label>
                                    <input type="text" class="form-control" id="edit_mobile" name="mobile" placeholder="+255 123 456 789">
                                </div>
                                <div class="col-6 mb-3">
                                    <label for="edit_fax" class="form-label"><?= t('Fax Number') ?></label>
                                    <input type="text" class="form-control" id="edit_fax" name="fax" placeholder="<?= t('Fax number') ?>">
                                </div>
                                <div class="col-12 mb-3">
                                    <label for="edit_website" class="form-label"><?= t('Website') ?></label>
                                    <input type="url" class="form-control" id="edit_website" name="website" placeholder="https://www.example.com">
                                </div>
                            </div>
                        </div>
                        <!-- Address -->
                        <div class="tab-pane fade" id="edit-address" role="tabpanel">
                            <div class="row">
                                <div class="col-6 mb-3">
                                    <label for="edit_country" class="form-label"><?= t('Country') ?></label>
                                    <input type="text" class="form-control" id="edit_country" name="country" placeholder="<?= t('Country') ?>">
                                </div>
                                <div class="col-6 mb-3">
                                    <label for="edit_state" class="form-label"><?= t('Region') ?></label>
                                    <input type="text" class="form-control" id="edit_state" name="state" placeholder="<?= t('Region') ?>">
                                </div>
                                <div class="col-6 mb-3">
                                    <label for="edit_city" class="form-label"><?= t('District') ?></label>
                                    <input type="text" class="form-control" id="edit_city" name="city" placeholder="<?= t('District') ?>">
                                </div>
                                <div class="col-6 mb-3">
                                    <label for="edit_ward" class="form-label"><?= t('Ward') ?></label>
                                    <input type="text" class="form-control" id="edit_ward" name="ward" placeholder="<?= t('Ward') ?>">
                                </div>
                                <div class="col-6 mb-3">
                                    <label for="edit_village" class="form-label"><?= t('Street/Village') ?></label>
                                    <input type="text" class="form-control" id="edit_village" name="village" placeholder="<?= t('Street/Village') ?>">
                                </div>
                                <div class="col-6 mb-3">
                                    <label for="edit_postal_code" class="form-label"><?= t('Postal Code') ?></label>
                                    <input type="text" class="form-control" id="edit_postal_code" name="postal_code" placeholder="<?= t('Postal code') ?>">
                                </div>
                                <div class="col-12 mb-3">
                                    <label for="edit_address" class="form-label"><?= t('Physical Address') ?></label>
                                    <textarea class="form-control" id="edit_address" name="address" rows="2" placeholder="<?= t('Physical / street address') ?>"></textarea>
                                </div>
                                <div class="col-12 mb-3">
                                    <label for="edit_postal_address" class="form-label"><?= t('Postal Address') ?></label>
                                    <input type="text" class="form-control" id="edit_postal_address" name="postal_address" placeholder="<?= t('P.O. Box or postal address') ?>">
                                </div>
                            </div>
                        </div>
                        <!-- Financial -->
                        <div class="tab-pane fade" id="edit-financial" role="tabpanel">
                            <div class="row">
                                <div class="col-6 mb-3">
                                    <label for="edit_tax_id" class="form-label"><?= t('Tax ID (TIN)') ?></label>
                                    <input type="text" class="form-control" id="edit_tax_id" name="tax_id" placeholder="<?= t('Tax Identification Number') ?>">
                                </div>
                                <div class="col-6 mb-3">
                                    <label for="edit_vat_number" class="form-label"><?= t('VAT Number') ?></label>
                                    <input type="text" class="form-control" id="edit_vat_number" name="vat_number" placeholder="<?= t('VAT registration number') ?>">
                                </div>
                                <div class="col-6 mb-3">
                                    <label for="edit_payment_terms" class="form-label"><?= t('Payment Terms') ?></label>
                                    <select class="form-select" id="edit_payment_terms" name="payment_terms">
                                        <option value=""><?= htmlspecialchars(t('Select Terms')) ?></option>
                                        <option value="cash"><?= htmlspecialchars(t('Cash')) ?></option>
                                        <option value="7_days"><?= htmlspecialchars(t('7 Days')) ?></option>
                                        <option value="15_days"><?= htmlspecialchars(t('15 Days')) ?></option>
                                        <option value="30_days"><?= htmlspecialchars(t('30 Days')) ?></option>
                                        <option value="60_days"><?= htmlspecialchars(t('60 Days')) ?></option>
                                        <option value="90_days"><?= htmlspecialchars(t('90 Days')) ?></option>
                                    </select>
                                </div>
                                <div class="col-6 mb-3">
                                    <label for="edit_currency" class="form-label"><?= t('Currency') ?></label>
                                    <select class="form-select" id="edit_currency" name="currency">
                                        <?php if (bmsIsDefaultCurrency()): /* TZS company: the list as before */ ?>
                                        <option value="TZS"><?= htmlspecialchars(t('Tanzanian Shilling (TZS)')) ?></option>
                                        <option value="USD"><?= htmlspecialchars(t('US Dollar (USD)')) ?></option>
                                        <option value="EUR"><?= htmlspecialchars(t('Euro (EUR)')) ?></option>
                                        <option value="GBP"><?= htmlspecialchars(t('British Pound (GBP)')) ?></option>
                                        <option value="KES"><?= htmlspecialchars(t('Kenyan Shilling (KES)')) ?></option>
                                        <?php else: /* other currency: only the company's own (core/currency.php) */ ?>
                                        <?= bmsCompanyCurrencyOptionHtml() ?>
                                        <?php endif; ?>
                                    </select>
                                </div>
                                <div class="col-6 mb-3">
                                    <label for="edit_bank_name" class="form-label"><?= t('Bank Name') ?></label>
                                    <input type="text" class="form-control" id="edit_bank_name" name="bank_name" placeholder="<?= t('Bank name') ?>">
                                </div>
                                <div class="col-6 mb-3">
                                    <label for="edit_bank_account" class="form-label"><?= t('Bank Account') ?></label>
                                    <input type="text" class="form-control" id="edit_bank_account" name="bank_account" placeholder="<?= t('Bank account number') ?>">
                                </div>
                                <div class="col-12 mb-3">
                                    <label for="edit_bank_address" class="form-label"><?= t('Bank Address') ?></label>
                                    <textarea class="form-control" id="edit_bank_address" name="bank_address" rows="2" placeholder="<?= t('Bank address details') ?>"></textarea>
                                </div>
                            </div>
                        </div>
                    </div>
                    <?php endif; ?>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><?= htmlspecialchars(t('Cancel')) ?></button>
                    <button type="submit" class="btn btn-primary"><i class="bi bi-check-circle"></i> <?= htmlspecialchars(t('Update Customer')) ?></button>
                </div>
            </form>
        </div>
    </div>
</div>

<script src="<?= getUrl('assets/js/location_cascade.js') ?>"></script>
<script>
// Location cascade engine — Tanzania gets defined dropdowns (Region→District→
// Ward→Street/Village), other countries fall back to free text automatically.
let editLocationCascade;
$(document).ready(function () {
    editLocationCascade = initLocationCascade({
        endpoint: '<?= buildUrl('api/location/options.php') ?>',
        fields: { country: '#edit_country', region: '#edit_state', district: '#edit_city', ward: '#edit_ward', village: '#edit_village' },
        dropdownParent: '#editCustomerModal'
    });

    // Edit customer form submit
    $('#editCustomerForm').on('submit', function (e) {
        e.preventDefault();
        const btn = $(this).find('[type="submit"]');
        const originalHtml = btn.html();
        btn.prop('disabled', true).html('<span class="spinner-border spinner-border-sm"></span> '+<?= tj('Updating...') ?>+'');
        $.ajax({
            url: '<?= buildUrl('api/process_edit_customer.php') ?>',
            type: 'POST',
            data: new FormData(this),
            contentType: false,
            processData: false,
            dataType: 'json',
            success: function (res) {
                if (res.success) {
                    Swal.fire({ icon: 'success', title: <?= tj('Updated!') ?>, text: res.message || <?= tj('Customer updated successfully.') ?>, timer: 2000, showConfirmButton: false })
                        .then(() => location.reload());
                } else {
                    Swal.fire(<?= tj('Error') ?>, res.message || <?= tj('Failed to update customer.') ?>, 'error');
                }
            },
            error: function () {
                Swal.fire(<?= tj('Error') ?>, <?= tj('A server error occurred.') ?>, 'error');
            },
            complete: function () {
                btn.prop('disabled', false).html(originalHtml);
            }
        });
    });

    // Select2 on editCustomerModal shown
    $('#editCustomerModal').on('shown.bs.modal', function () {
        $(this).find('.select2-static').each(function () {
            if (!$(this).hasClass('select2-hidden-accessible')) {
                $(this).select2({
                    theme: 'bootstrap-5',
                    dropdownParent: $('#editCustomerModal'),
                    placeholder: <?= tj('Select...') ?>,
                    allowClear: true,
                    width: '100%'
                });
            }
        });
    });
});

function editCustomer(customerId) {
    if (!customerId) return;
    $.ajax({
        url: '<?= buildUrl('api/account/get_customer.php') ?>',
        type: 'GET',
        data: { id: customerId },
        dataType: 'json',
        success: function (response) {
            if (response.success && response.data) {
                const c = response.data;
                const mapping = {
                    'customer_id': '#edit_customer_id',
                    'customer_name': '#edit_customer_name',
                    'company_name': '#edit_company_name',
                    'acronym': '#edit_acronym',
                    'category_id': '#edit_category_id',
                    'customer_type': '#edit_customer_type',
                    'status': '#edit_status',
                    'credit_limit': '#edit_credit_limit',
                    'notes': '#edit_description',
                    'contact_person': '#edit_contact_person',
                    'contact_title': '#edit_contact_title',
                    'email': '#edit_email',
                    'company_email': '#edit_company_email',
                    'phone': '#edit_phone',
                    'mobile': '#edit_mobile',
                    'fax': '#edit_fax',
                    'website': '#edit_website',
                    'address': '#edit_address',
                    'postal_code': '#edit_postal_code',
                    'postal_address': '#edit_postal_address',
                    'tax_id': '#edit_tax_id',
                    'vat_number': '#edit_vat_number',
                    'payment_terms': '#edit_payment_terms',
                    'currency': '#edit_currency',
                    'bank_name': '#edit_bank_name',
                    'bank_account': '#edit_bank_account',
                    'bank_address': '#edit_bank_address',
                    'year': '#edit_year',
                    'project_id': '#edit_project_id'
                    <?php if ($simpleCustomerForm): ?>
                    // Simple POS: the location cascade below is skipped (its live
                    // <select> elements don't exist here), so these 5 fields are
                    // preserved directly through the generic mapping loop instead,
                    // straight onto the hidden inputs.
                    ,'country': '#edit_country'
                    ,'state': '#edit_state'
                    ,'city': '#edit_city'
                    ,'ward': '#edit_ward'
                    ,'village': '#edit_village'
                    <?php endif; ?>
                };
                if (c.logo_path) {
                    $('#edit_logo_preview').attr('src', '<?= buildUrl('') ?>' + c.logo_path);
                    $('#logo_container').show();
                    $('#remove_logo').val('0');
                } else {
                    $('#edit_logo_preview').attr('src', '');
                    $('#logo_container').hide();
                    $('#remove_logo').val('0');
                }
                for (const [key, selector] of Object.entries(mapping)) {
                    const value = (c[key] !== null && c[key] !== undefined) ? c[key] : '';
                    $(selector).val(value);
                }
                $('#edit_category_id').trigger('change');
                $('#edit_project_id').trigger('change');

                // Location cascade prefill — matches stored names against the
                // defined lists; unmatched legacy values are kept as extra
                // options instead of being wiped. Skipped in Simple POS: the
                // mapping loop above already preserved the raw values onto
                // plain hidden inputs.
                <?php if (!$simpleCustomerForm): ?>
                editLocationCascade.setValues({
                    country:  c.country || <?= tj('Tanzania') ?>,
                    region:   c.state || '',
                    district: c.city || '',
                    ward:     c.ward || '',
                    village:  c.village || ''
                });
                <?php endif; ?>
                bootstrap.Modal.getOrCreateInstance(document.getElementById('editCustomerModal')).show();
                setTimeout(() => {
                    const tab = document.querySelector('#edit-basic-tab');
                    if (tab) bootstrap.Tab.getOrCreateInstance(tab).show();
                }, 200);
            } else {
                Swal.fire(<?= tj('Error') ?>, <?= tj('Error loading customer: ') ?> + (response.message || <?= tj('Unknown error') ?>), 'error');
            }
        },
        error: function () {
            Swal.fire(<?= tj('Error') ?>, <?= tj('Could not load customer data.') ?>, 'error');
        }
    });
}
</script>
<?php endif; ?>

<?php
include("footer.php");
?>