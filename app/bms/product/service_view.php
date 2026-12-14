<?php
// File: service_view.php
ob_start();
require_once 'header.php';

// Check user role for product permissions
requireViewPermission('products');

$product_id   = isset($_GET['id']) ? intval($_GET['id']) : 0;
$from_project = isset($_GET['from_project']) ? intval($_GET['from_project']) : 0;

if ($product_id <= 0) {
    header("Location: " . getUrl('services'));
    exit();
}

$back_url   = $from_project ? getUrl('project_view') . '?id=' . $from_project . '#proc-nip-products' : getUrl('services');
$back_label = $from_project ? t('Back to Project') : t('Back to List');

// Fetch product details
$stmt = $pdo->prepare("
    SELECT 
        p.*,
        c.category_name,
        b.brand_name,
        s.supplier_name,
        t.rate_name AS tax_name,
        t.rate_percentage as tax_rate_percentage,
        w.warehouse_name
    FROM products p
    LEFT JOIN categories c ON p.category_id = c.category_id
    LEFT JOIN brands b ON p.brand_id = b.brand_id
    LEFT JOIN suppliers s ON p.supplier_id = s.supplier_id
    LEFT JOIN tax_rates t ON p.tax_id = t.rate_id
    LEFT JOIN warehouses w ON p.warehouse_id = w.warehouse_id
    WHERE p.product_id = ? AND p.is_service = 1
");
$stmt->execute([$product_id]);
$svc = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$svc) {
    echo "<div class='container mt-5'><div class='alert alert-danger'>" . htmlspecialchars(t('Service not found.')) . "</div></div>";
    require_once 'footer.php';
    exit();
}

// Simple POS Services (products_simple_pos_plan.md) never expose the
// BOM/Materials concept — same combined gate as the Add/Edit form
// (services.php), so the read-only view stays consistent with what the
// tenant can actually set.
$hideMaterialComponents = posSimpleModeEnabled() && !advancedProductEnabled();

// Phase D — project-scope gate
$svc_project_id = $svc['project_id'] ?? null;
if (!empty($svc_project_id) && function_exists('userCan') && !userCan('project', (int)$svc_project_id)) {
    bmsFlashRedirect(getUrl('services'), 'error', t('Access denied: this service is not in your project scope'));
    exit();
}

// Fetch components (with component cost_price in one query)
$comp_stmt = $pdo->prepare("
    SELECT ac.id, ac.component_product_id, ac.unit, ac.qty_per_unit, ac.total_qty,
           cp.product_name, cp.sku,
           COALESCE(cp.cost_price, 0) AS component_cost
    FROM product_assembly_components ac
    JOIN products cp ON ac.component_product_id = cp.product_id
    WHERE ac.parent_product_id = ?
    ORDER BY cp.product_name ASC
");
$comp_stmt->execute([$product_id]);
$components = $comp_stmt->fetchAll(PDO::FETCH_ASSOC);

// The materials table appears only when the service actually has materials.
$show_components = !$hideMaterialComponents && count($components) > 0;

// Optional price by term (core/service_price_terms.php).
require_once ROOT_DIR . '/core/service_price_terms.php';
$price_terms = sptForProduct($pdo, (int)$product_id);
$terms_min = null;
foreach ($price_terms as $pt) $terms_min = $terms_min === null ? (float)$pt['price'] : min($terms_min, (float)$pt['price']);

// Calculate totals from fetched data
$assembly_cost = 0;
foreach ($components as $comp) {
    $assembly_cost += ($comp['component_cost'] * ($comp['qty_per_unit'] ?? 0));
}

// Simple POS services have no materials, so their cost is the service's own cost
// price; Cost/Margin are shown only when a cost exists — a 0 cost made every
// service read "100% margin" (pos_detail_pages_plan.md B5).
$svc_cost = $hideMaterialComponents ? (float)($svc['cost_price'] ?? 0) : $assembly_cost;
$show_cost = $svc_cost > 0;
$margin = 0;
if ($svc['selling_price'] > 0) {
    $margin = (($svc['selling_price'] - $svc_cost) / $svc['selling_price']) * 100;
}

// ── Sales of this service at the POS (pos_detail_pages_plan.md C4) ───────────
// Net of returns, with core/pos_dashboard_metrics.php's recognition rules and
// api/pos/get_sales.php's project/warehouse scope.
$svc_sales = ['times' => 0, 'qty' => 0.0, 'revenue' => 0.0, 'last' => null];
$svc_recent = [];
try {
    $svScope = scopeFilterSqlNullable('project', 'ps') . scopeFilterSqlNullable('warehouse', 'ps');
    $recOrig = "ps.sale_status IN ('completed','partially_refunded','refunded') AND ps.is_return_sale = 0 AND ps.invoice_id IS NULL";
    $recRet  = "ps.is_return_sale = 1 AND ps.sale_status NOT IN ('voided','cancelled') AND ps.invoice_id IS NULL";
    $sq = $pdo->prepare("SELECT COUNT(DISTINCT CASE WHEN $recOrig THEN ps.sale_id END) AS times,
                                COALESCE(SUM(CASE WHEN $recOrig THEN psi.quantity WHEN $recRet THEN -psi.quantity ELSE 0 END), 0) AS qty,
                                COALESCE(SUM(CASE WHEN $recOrig THEN psi.line_total WHEN $recRet THEN -psi.line_total ELSE 0 END), 0) AS revenue,
                                MAX(CASE WHEN $recOrig THEN ps.sale_date END) AS last
                           FROM pos_sale_items psi JOIN pos_sales ps ON ps.sale_id = psi.sale_id
                          WHERE psi.product_id = ?" . $svScope);
    $sq->execute([$product_id]);
    $r = $sq->fetch(PDO::FETCH_ASSOC) ?: [];
    $svc_sales = ['times' => (int)($r['times'] ?? 0), 'qty' => (float)($r['qty'] ?? 0), 'revenue' => (float)($r['revenue'] ?? 0), 'last' => $r['last'] ?? null];
    $rq = $pdo->prepare("SELECT ps.sale_id, ps.receipt_number, ps.sale_date, psi.quantity, psi.unit_price, psi.line_total, c.customer_name
                           FROM pos_sale_items psi JOIN pos_sales ps ON ps.sale_id = psi.sale_id
                           LEFT JOIN customers c ON c.customer_id = ps.customer_id
                          WHERE psi.product_id = ? AND $recOrig" . $svScope . "
                          ORDER BY ps.sale_date DESC, ps.sale_id DESC LIMIT 10");
    $rq->execute([$product_id]);
    $svc_recent = $rq->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log('service_view sales: ' . $e->getMessage());
}

// ── Invoice sales and open quotations (full mode only) ─────────────────────
// Simple POS shops sell through the POS only, so their page stays as above.
// Invoices count once posted to the ledger and not cancelled — the same rule
// as the Service Sales Report.
$showDocSales = !posSimpleModeEnabled();
$svc_inv = ['invoices' => 0, 'customers' => 0, 'qty' => 0.0, 'net' => 0.0, 'last' => null];
$svc_inv_recent = [];
$svc_open_quotes = [];
if ($showDocSales) {
    try {
        $invScope = scopeFilterSqlNullable('project', 'i') . scopeFilterSqlNullable('warehouse', 'i');
        $hasLineDisc = (bool)$pdo->query("SHOW COLUMNS FROM invoice_items LIKE 'discount_amount'")->fetch();
        $netExpr = $hasLineDisc ? "ii.quantity * ii.unit_price - COALESCE(ii.discount_amount, 0)" : "ii.quantity * ii.unit_price";
        $posted = "i.status <> 'cancelled' AND EXISTS (SELECT 1 FROM journal_entries je WHERE je.entity_type = 'invoice' AND je.entity_id = i.invoice_id AND je.status = 'posted')";
        $iq = $pdo->prepare("SELECT COUNT(DISTINCT i.invoice_id) AS invoices, COUNT(DISTINCT i.customer_id) AS customers,
                                    COALESCE(SUM(ii.quantity), 0) AS qty, COALESCE(SUM($netExpr), 0) AS net, MAX(i.invoice_date) AS last
                               FROM invoice_items ii JOIN invoices i ON i.invoice_id = ii.invoice_id
                              WHERE ii.product_id = ? AND $posted" . $invScope);
        $iq->execute([$product_id]);
        $ir = $iq->fetch(PDO::FETCH_ASSOC) ?: [];
        $svc_inv = ['invoices' => (int)($ir['invoices'] ?? 0), 'customers' => (int)($ir['customers'] ?? 0),
                    'qty' => (float)($ir['qty'] ?? 0), 'net' => (float)($ir['net'] ?? 0), 'last' => $ir['last'] ?? null];
        $ir2 = $pdo->prepare("SELECT i.invoice_id, i.invoice_number, i.invoice_date, c.customer_name,
                                     ii.quantity, ($netExpr) AS net
                                FROM invoice_items ii JOIN invoices i ON i.invoice_id = ii.invoice_id
                                LEFT JOIN customers c ON c.customer_id = i.customer_id
                               WHERE ii.product_id = ? AND $posted" . $invScope . "
                            ORDER BY i.invoice_date DESC, i.invoice_id DESC LIMIT 10");
        $ir2->execute([$product_id]);
        $svc_inv_recent = $ir2->fetchAll(PDO::FETCH_ASSOC);
        $oq = $pdo->prepare("SELECT q.sales_order_id, q.order_number, q.order_date, q.status, c.customer_name,
                                    qi.quantity * qi.unit_price - COALESCE(qi.discount_amount, 0) AS net
                               FROM quotation_items qi JOIN quotations q ON q.sales_order_id = qi.order_id
                               LEFT JOIN customers c ON c.customer_id = q.customer_id
                              WHERE qi.product_id = ? AND q.status IN ('draft','pending','reviewed','approved') AND q.converted_to_so_id IS NULL"
                              . scopeFilterSqlNullable('project', 'q') . "
                           ORDER BY q.order_date DESC, q.sales_order_id DESC LIMIT 10");
        $oq->execute([$product_id]);
        $svc_open_quotes = $oq->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        error_log('service_view invoice sales: ' . $e->getMessage());
    }
}

// Global company name for branding
$display_company_name = $GLOBALS['DISPLAY_COMPANY_NAME'] ?? 'BUSINESS MANAGEMENT SYSTEM';
$company_logo = getSetting('company_logo', '');
?>

<style>
@media screen and (max-width: 768px) {
    /* Stack Dashboard Stats */
    .dashboard-stat-col {
        width: 100% !important;
        margin-bottom: 8px;
    }
    .dashboard-stat-card {
        padding: 12px !important;
    }
    
    /* Responsive Table to Cards */
    #svcViewCompTable thead { display: none; }
    #svcViewCompTable, #svcViewCompTable tbody, #svcViewCompTable tr, #svcViewCompTable td {
        display: block;
        width: 100%;
    }
    #svcViewCompTable tr {
        margin-bottom: 15px;
        border: 1px solid #eee;
        border-radius: 12px;
        padding: 10px;
        background: #fff;
        box-shadow: 0 2px 4px rgba(0,0,0,0.02);
    }
    #svcViewCompTable td {
        text-align: right !important;
        padding: 8px 10px !important;
        border: none !important;
        display: flex;
        justify-content: space-between;
        align-items: center;
        font-size: 0.8rem;
    }
    #svcViewCompTable td::before {
        content: attr(data-label);
        font-weight: bold;
        color: #666;
        text-transform: uppercase;
        font-size: 0.65rem;
    }
    #svcViewCompTable td:first-child {
        background: #f8f9fa;
        margin: -10px -10px 10px -10px;
        border-radius: 11px 11px 0 0;
        border-bottom: 1px solid #eee !important;
    }

    /* Small Buttons on Mobile */
    .btn-mobile-sm {
        padding: 4px 8px !important;
        font-size: 0.7rem !important;
    }
    
    /* Label-Value Grid for Specs */
    .spec-item {
        display: flex;
        justify-content: space-between;
        align-items: center;
        padding: 8px 0;
        border-bottom: 1px solid #eee;
    }
    .spec-item:last-child { border-bottom: none; }
    .spec-label { color: #666; font-size: 0.75rem; font-weight: 500; }
    .spec-value { font-weight: bold; font-size: 0.8rem; text-align: right; }
    /* Header Responsive Layout */
    .service-header-wrapper {
        flex-direction: column !important;
        align-items: flex-start !important;
        gap: 15px !important;
    }
    .service-header-title { font-size: 1.25rem !important; }
    .service-header-buttons { width: 100%; display: flex; gap: 8px; }
    .service-header-buttons .btn { flex: 1; }
}
@page { margin: 10mm 8mm 16mm 8mm; }

/* This page had no print-specific rules of its own, so it printed the full
   bulky desktop dashboard (generous padding, rounded-4 cards, 60px icon
   circle) as-is — the global print stylesheet only resets elements with the
   literal .card/.card-body classes, and these info/stat boxes use plain
   utility divs instead, so they kept their screen-sized spacing and left
   large gaps between blocks in print. Shrinking them keeps everything on
   page 1 and tightens the layout in both portrait and landscape. */
@media print {
    .card { box-shadow: none !important; border: 1px solid #dee2e6 !important; }
    .card-body { padding: 8px !important; }
    .bg-white.p-4.border-bottom { padding: 8px !important; }

    .svc-icon-circle {
        width: 36px !important;
        height: 36px !important;
        padding: 0 !important;
    }
    .svc-icon-circle i { font-size: 1rem !important; }

    .dashboard-stat-card { padding: 4px 6px !important; }

    .row.g-4, .row.g-3, .row.g-2 { --bs-gutter-x: 10px !important; --bs-gutter-y: 8px !important; }
    .mb-4 { margin-bottom: 8px !important; }
    .mb-3 { margin-bottom: 6px !important; }

    .svc-info-box {
        padding: 8px !important;
        border-radius: 4px !important;
        page-break-inside: avoid !important;
        break-inside: avoid !important;
    }
    .svc-info-box h6 { margin-bottom: 6px !important; padding-bottom: 4px !important; }
    .spec-item { padding: 2px 0 !important; }

    .svc-comp-panel { border-radius: 4px !important; margin-top: 6px !important; }
    .svc-comp-header {
        padding: 6px 10px !important;
        -webkit-print-color-adjust: exact !important;
        print-color-adjust: exact !important;
    }
    #svcViewCompTable th, #svcViewCompTable td { padding: 4px 6px !important; font-size: 9pt !important; }

    /* Bootstrap's col-md-* grid only switches to a multi-column layout at
       viewports >= 768px — a rule with no "screen" qualifier, so it also
       governs print. The printed page's content box (A4/Letter minus the
       @page margins above) is narrower than 768px, so every col-md-* here
       was silently collapsing to 100% width and stacking vertically instead
       of sitting side by side, ballooning the header/info-box height. Forcing
       the desktop width back on for the info boxes below keeps them compact
       and side by side so the page fits on page 1. */
    .row > .col-md-6 { flex: 0 0 auto !important; width: 50% !important; max-width: 50% !important; }

    /* Per request: the SELLING/COST/MARGIN row prints as its own full-width
       row at the top (like the stat-card row on invoices.php), with the
       product name below it — not side by side. flex-direction:column
       stacks the two halves of the header row and `order` puts the stats
       first; each then gets the full row width instead of splitting it.
       This is print-only — the on-screen dashboard keeps its normal
       name-left/stats-right layout. */
    .row.align-items-center.g-3 { flex-direction: column !important; }
    .row.align-items-center.g-3 > .col-md-7 {
        order: -1 !important;
        flex: 0 0 100% !important;
        width: 100% !important;
        max-width: 100% !important;
    }
    .row.align-items-center.g-3 > .col-md-5 {
        flex: 0 0 100% !important;
        width: 100% !important;
        max-width: 100% !important;
        margin-top: 10px !important;
    }

    /* Stat cards: always one row of 3, left to right, in both Portrait and
       Landscape — same technique invoices.php uses for its top stat row
       (flex-wrap:nowrap + a fixed % basis instead of relying on the md
       breakpoint, which print's page width sits under). Now that the row
       is full width instead of squeezed into 58% next to the name, each
       card also gets roughly 3x the room it had before. */
    .row.g-2.justify-content-md-end { flex-wrap: nowrap !important; justify-content: flex-start !important; }
    .dashboard-stat-col { flex: 0 0 33.3333% !important; width: 33.3333% !important; max-width: 33.3333% !important; }

    /* A large TZS figure or a big negative margin % sat label-left/
       value-right with nowrap, so it could still run past the card's own
       border instead of shrinking. Stacking label above value inside each
       card removes the side-by-side width fight — the value gets the full
       card width to itself and wraps within its own border if it's still
       too long, instead of overflowing it. Default (short) values just show
       on one line as before, unchanged. */
    .dashboard-stat-card .d-flex.justify-content-between {
        flex-direction: column !important;
        align-items: center !important;
        gap: 2px !important;
    }
    .dashboard-stat-card .fw-bold {
        white-space: normal !important;
        overflow-wrap: anywhere !important;
        word-break: break-word !important;
    }
}
</style>

<div class="container-fluid mt-4 px-4">
    <!-- Header Navigation -->
    <div class="d-flex justify-content-between align-items-center mb-4 d-print-none service-header-wrapper">
        <div>
            <h2 class="fw-bold mb-0 text-primary service-header-title"><i class="bi bi-layout-text-window me-2"></i> <?= wLabel('Non-Inventory Product', 'Service') ?></h2>
            <nav aria-label="breadcrumb">
                <ol class="breadcrumb mb-0" style="font-size: 0.75rem;">
                    <li class="breadcrumb-item"><a href="<?= $back_url ?>">
                        <?= $from_project ? t('Project') : wLabel('Non-Inventory Products', 'Services') ?>
                    </a></li>
                    <li class="breadcrumb-item active text-truncate" style="max-width: 150px;" aria-current="page"><?= caseFormat($svc['product_name']) ?></li>
                </ol>
            </nav>
        </div>
        <div class="d-flex gap-2 service-header-buttons">
            <button class="btn btn-outline-primary fw-bold btn-mobile-sm" onclick="window.print()">
                <i class="bi bi-printer me-1"></i> <?= t('Print') ?>
            </button>
            <?php if (canEdit('products')): // opens this service's Edit form on the Services list (C4) ?>
            <a href="<?= getUrl('services') ?>?edit=<?= (int)$product_id ?>" class="btn btn-primary fw-bold btn-mobile-sm">
                <i class="bi bi-pencil me-1"></i> <?= t('Edit Service') ?>
            </a>
            <?php endif; ?>
            <a href="<?= $back_url ?>" class="btn btn-secondary fw-bold btn-mobile-sm">
                <i class="bi bi-arrow-left me-1"></i> <?= $back_label ?>
            </a>
        </div>
    </div>

    <!-- Print Only Branding -->
    <div class="text-center mb-4 report-header d-none d-print-block">
        
        <h3 class="fw-bold mb-1" style="color:#000!important;text-transform:uppercase;"><?= wLabel('Non-Inventory Product Details', 'Service Details') ?></h3>
        <h5 class="text-dark fw-bold mb-1" style="word-break:break-word;overflow-wrap:anywhere;max-width:100%;"><?= caseFormat($svc['product_name']) ?></h5>
        <div class="mx-auto bg-primary" style="width:60px;height:3px;border-radius:2px;"></div>
    </div>

    <!-- Dashboard Content -->
    <div class="card border-0 shadow-sm rounded-4 overflow-hidden mb-4">
        <!-- Clean White Dashboard Header -->
        <div class="bg-white p-4 border-bottom">
            <div class="row align-items-center g-3">
                <div class="col-md-5">
                    <div class="d-flex align-items-center">
                        <div class="svc-icon-circle bg-primary bg-opacity-10 rounded-circle p-3 me-3 d-flex align-items-center justify-content-center flex-shrink-0" style="width: 60px; height: 60px;">
                            <i class="bi bi-gear-wide-connected fs-3 text-primary"></i>
                        </div>
                        <div style="min-width:0;">
                            <h3 class="fw-bold mb-0 text-dark" style="word-break:break-word;overflow-wrap:anywhere;"><?= caseFormat($svc['product_name']) ?></h3>
                            <?php if (!$hideMaterialComponents): // Simple POS never shows SKUs ?>
                            <span class="badge bg-light text-primary border border-primary border-opacity-25 mt-1"><?= t('SKU:') ?> <?= htmlspecialchars($svc['sku'] ?: 'N/A') ?></span>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
                <div class="col-md-7">
                    <div class="row g-2 justify-content-md-end">
                        <div class="col-md-4 dashboard-stat-col">
                            <div class="p-2 bg-light rounded text-center border dashboard-stat-card">
                                <div class="d-flex justify-content-between align-items-center px-2">
                                    <small class="text-muted fw-bold uppercase" style="font-size: 0.65rem;"><?= t('Selling Price') ?></small>
                                    <div class="fw-bold text-success" style="white-space: nowrap;"><?= $price_terms ? t('From') . ' ' . format_currency($terms_min) : format_currency($svc['selling_price']) ?></div>
                                </div>
                            </div>
                        </div>
                        <?php if ($show_cost): ?>
                        <div class="col-md-4 dashboard-stat-col">
                            <div class="p-2 bg-light rounded text-center border dashboard-stat-card">
                                <div class="d-flex justify-content-between align-items-center px-2">
                                    <small class="text-muted fw-bold uppercase" style="font-size: 0.65rem;"><?= t('Cost') ?></small>
                                    <div class="fw-bold text-primary" style="white-space: nowrap;"><?= format_currency($svc_cost) ?></div>
                                </div>
                            </div>
                        </div>
                        <div class="col-md-4 dashboard-stat-col">
                            <div class="p-2 bg-light rounded text-center border dashboard-stat-card">
                                <div class="d-flex justify-content-between align-items-center px-2">
                                    <small class="text-muted fw-bold uppercase" style="font-size: 0.65rem;"><?= t('Margin') ?></small>
                                    <div class="fw-bold text-danger" style="white-space: nowrap;"><?= number_format($margin, 2) ?>%</div>
                                </div>
                            </div>
                        </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>

        <div class="card-body p-4">
            <div class="row g-4">
                <!-- Left Column: Specs -->
                <div class="<?= $hideMaterialComponents ? 'col-12' : 'col-md-6' ?>">
                    <div class="svc-info-box p-4 bg-light rounded-4 h-100 border">
                        <h6 class="fw-bold text-dark text-uppercase small mb-3 border-bottom pb-2">
                            <i class="bi bi-info-circle me-2 text-primary"></i> <?= t('Basic Information') ?>
                        </h6>
                        <div class="d-flex flex-column gap-1">
                            <div class="spec-item">
                                <span class="spec-label"><?= t('Tax Rate') ?></span>
                                <span class="spec-value">
                                    <span class="badge bg-info bg-opacity-10 text-info border border-info border-opacity-25" style="font-size: 0.65rem;">
                                        <?= !empty($svc['tax_name']) ? caseFormat($svc['tax_name']) : t('No Tax') ?>
                                        <?= $svc['tax_rate_percentage'] ? '('.$svc['tax_rate_percentage'].'%)' : '' ?>
                                    </span>
                                </span>
                            </div>
                            <div class="mt-2">
                                <label class="spec-label d-block mb-1"><?= t('Description') ?></label>
                                <div class="bg-white p-2 rounded border small text-dark" style="min-height: 50px;">
                                    <?= !empty($svc['description']) ? nl2br(caseFormat($svc['description'])) : t('No description.') ?>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Right Column: Assembly — a Projects/contracts concept, shown with the materials only -->
                <?php if (!$hideMaterialComponents): ?>
                <div class="col-md-6">
                    <div class="svc-info-box p-4 bg-light rounded-4 h-100 border">
                        <h6 class="fw-bold text-dark text-uppercase small mb-3 border-bottom pb-2">
                            <i class="bi bi-layers me-2 text-primary"></i> <?= t('Assembly Information') ?>
                        </h6>
                        <div class="d-flex flex-column gap-1">
                            <div class="spec-item">
                                <span class="spec-label"><?= t('Contract Item No') ?></span>
                                <span class="spec-value text-primary"><?= htmlspecialchars($svc['contract_item_no'] ?: '---') ?></span>
                            </div>
                            <div class="spec-item">
                                <span class="spec-label"><?= t('Base Assembly Qty') ?></span>
                                <span class="spec-value"><?= number_format($svc['assembly_quantity'] ?: 1, 2) ?> <?= t('Jobs') ?></span>
                            </div>
                            <?php if (!$show_components): ?>
                            <div class="spec-item">
                                <span class="spec-label"><?= t('Materials') ?></span>
                                <span class="spec-value">
                                    <?= t('None linked') ?>
                                    <a href="<?= getUrl($from_project > 0 ? 'project_view' : 'nip_materials') ?><?= $from_project > 0 ? '?id=' . (int)$from_project . '&open_add=1' : '' ?>" class="ms-2 small d-print-none"><i class="bi bi-boxes me-1"></i><?= t('Add Materials') ?></a>
                                </span>
                            </div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
                <?php endif; ?>

                <?php if ($price_terms): ?>
                <!-- Price by term -->
                <div class="col-12">
                    <div class="bg-white rounded-4 border overflow-hidden">
                        <div class="p-3 bg-primary text-white d-flex justify-content-between align-items-center">
                            <h6 class="mb-0 fw-bold"><i class="bi bi-calendar-range me-2"></i><?= t('Price by term') ?></h6>
                            <small class="opacity-75"><?= count($price_terms) ?> <?= count($price_terms) === 1 ? t('term') : t('terms') ?></small>
                        </div>
                        <div class="table-responsive">
                            <table data-print-band="always" class="table table-hover align-middle mb-0">
                                <thead class="bg-light">
                                    <tr class="small text-uppercase">
                                        <th class="ps-4 py-3" style="width:6%;"><?= t('S/No') ?></th>
                                        <th><?= t('Term') ?></th>
                                        <th><?= t('Length') ?></th>
                                        <th class="text-end"><?= str_replace('TSh', trim(bmsCurrencySymbol()), t('Price (TSh)')) ?></th>
                                        <th><?= t('Description') ?></th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($price_terms as $i => $pt): ?>
                                    <tr>
                                        <td class="ps-4"><?= $i + 1 ?></td>
                                        <td class="fw-bold">
                                            <?= safe_output($pt['display_label'] ?? $pt['term_label']) ?>
                                            <?php if ((int)$pt['is_default'] === 1): ?>
                                            <span class="badge rounded-pill ms-1" style="background:#0d6efd;color:#fff;"><?= t('Default') ?></span>
                                            <?php endif; ?>
                                        </td>
                                        <td><?= safe_output(sptDurationText((int)$pt['duration_value'], (string)$pt['duration_unit'])) ?></td>
                                        <td class="text-end fw-bold text-primary"><?= format_currency($pt['price']) ?></td>
                                        <td class="small text-muted"><?= safe_output($pt['description'] ?? '', '—') ?></td>
                                    </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
                <?php endif; ?>

                <!-- Bottom: Material List -->
                <?php if ($show_components): ?>
                <div class="col-12">
                    <div class="svc-comp-panel bg-white rounded-4 border overflow-hidden mt-2">
                        <div class="svc-comp-header p-3 bg-primary text-white d-flex justify-content-between align-items-center">
                            <div>
                                <h6 class="mb-0 fw-bold"><i class="bi bi-list-check me-2"></i> <?= t('Material Components List') ?></h6>
                                <small class="opacity-75" id="svcCompCount"><?= t('Loading...') ?></small>
                            </div>
                            <div class="d-flex gap-2 d-print-none">
                                <?php if ($from_project > 0): ?>
                                <a href="<?= getUrl('project_view') ?>?id=<?= $from_project ?>&open_add=1" class="btn btn-sm btn-light fw-bold btn-mobile-sm">
                                    <i class="bi bi-boxes me-1"></i> <?= t('Add Materials') ?>
                                </a>
                                <?php else: ?>
                                <a href="<?= getUrl('nip_materials') ?>" class="btn btn-sm btn-light fw-bold btn-mobile-sm">
                                    <i class="bi bi-boxes me-1"></i> <?= t('Add Materials') ?>
                                </a>
                                <?php endif; ?>
                            </div>
                        </div>
                        <div class="table-responsive">
                            <table data-print-band="always" class="table table-hover align-middle mb-0" id="svcViewCompTable">
                                <thead class="bg-light">
                                    <tr class="small text-uppercase">
                                        <th class="ps-4 py-3" style="width:6%;"><?= t('S/No') ?></th>
                                        <th><?= t('Material Name') ?></th>
                                        <th style="width:10%;"><?= t('Unit') ?></th>
                                        <th class="text-end" style="width:14%;"><?= t('Qty / Unit') ?></th>
                                        <th class="text-end" style="width:18%;"><?= t('Unit Cost (') ?><?= htmlspecialchars(trim(bmsCurrencySymbol())) ?>)</th>
                                        <th class="text-end" style="width:18%;"><?= t('Total Cost (') ?><?= htmlspecialchars(trim(bmsCurrencySymbol())) ?>)</th>
                                    </tr>
                                </thead>
                                <tbody id="svcCompTbody">
                                    <tr><td colspan="6" class="text-center py-4"><div class="spinner-border spinner-border-sm text-primary"></div></td></tr>
                                </tbody>
                                <tfoot class="bg-light" id="svcCompTfoot" style="display:none;">
                                    <tr>
                                        <td colspan="5" class="text-end fw-bold py-3"><?= t('Total Material Cost:') ?></td>
                                        <td class="text-end fw-bold text-primary fs-6 py-3" id="svcTotalCostDisplay"></td>
                                    </tr>
                                </tfoot>
                            </table>
                        </div>
                        <div class="d-flex justify-content-between align-items-center p-3 bg-light border-top d-print-none" id="svcCompPaginationBar" style="display:none;">
                            <div id="svcCompPaginationInfo" class="text-muted small"></div>
                            <nav><ul class="pagination pagination-sm mb-0" id="svcCompPaginationControls"></ul></nav>
                        </div>
                    </div>
                </div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- Sales of this service (pos_detail_pages_plan.md C4) -->
    <div class="row g-2 mb-3">
        <div class="col-6 col-md-3"><div class="card border-0 shadow-sm text-center p-2 h-100">
            <div class="fs-6 fw-bold text-primary"><?= (int)$svc_sales['times'] ?></div><div class="small text-muted"><?= t('Times Sold') ?></div></div></div>
        <div class="col-6 col-md-3"><div class="card border-0 shadow-sm text-center p-2 h-100">
            <div class="fs-6 fw-bold text-primary"><?= format_number($svc_sales['qty'], 2) ?></div><div class="small text-muted"><?= t('Quantity Sold') ?></div></div></div>
        <div class="col-6 col-md-3"><div class="card border-0 shadow-sm text-center p-2 h-100">
            <div class="fs-6 fw-bold text-primary"><?= format_currency($svc_sales['revenue']) ?></div><div class="small text-muted"><?= t('Revenue') ?></div></div></div>
        <div class="col-6 col-md-3"><div class="card border-0 shadow-sm text-center p-2 h-100">
            <div class="fs-6 fw-bold text-primary"><?= $svc_sales['last'] ? format_date($svc_sales['last']) : '—' ?></div><div class="small text-muted"><?= t('Last Sold') ?></div></div></div>
    </div>
    <div class="card border-0 shadow-sm rounded-4 mb-4">
        <div class="card-header bg-white py-3"><h6 class="mb-0 fw-bold text-primary"><i class="bi bi-receipt me-2"></i><?= t('Recent Sales (Last 10)') ?></h6></div>
        <div class="card-body p-0">
            <?php if ($svc_recent): ?>
            <div class="table-responsive">
                <table data-print-band="always" class="table table-hover align-middle mb-0" id="svcRecentSales">
                    <thead class="bg-light small text-uppercase"><tr>
                        <th style="width:50px;"><?= t('S/NO') ?></th><th><?= t('Date') ?></th><th><?= t('Receipt') ?></th><th><?= t('Customer') ?></th>
                        <th class="text-end"><?= t('Quantity') ?></th><th class="text-end"><?= t('Total') ?></th></tr></thead>
                    <tbody>
                        <?php foreach ($svc_recent as $i => $sr): ?>
                        <tr>
                            <td><?= $i + 1 ?></td>
                            <td class="text-nowrap"><?= format_date($sr['sale_date']) ?></td>
                            <td><a href="<?= buildUrl('api/pos/print_receipt.php') ?>?id=<?= (int)$sr['sale_id'] ?>" target="_blank" rel="noopener" class="text-decoration-none"><?= caseFormat($sr['receipt_number']) ?></a></td>
                            <td><?= !empty($sr['customer_name']) ? caseFormat($sr['customer_name']) : t('Walk-in Customer') ?></td>
                            <td class="text-end"><?= format_number($sr['quantity'], 2) ?></td>
                            <td class="text-end fw-bold text-nowrap"><?= format_currency($sr['line_total']) ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php else: ?>
            <p class="text-center text-muted py-4 mb-0"><?= t('No sales yet') ?></p>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($showDocSales): ?>
    <!-- Invoice sales and open quotations (full mode only) -->
    <h6 class="fw-bold text-primary mb-2"><i class="bi bi-file-earmark-text me-2"></i><?= t('Invoice Sales') ?></h6>
    <div class="row g-2 mb-3">
        <div class="col-6 col-md-3"><div class="card border-0 shadow-sm text-center p-2 h-100">
            <div class="fs-6 fw-bold text-primary"><?= (int)$svc_inv['invoices'] ?></div><div class="small text-muted"><?= t('Invoices') ?></div></div></div>
        <div class="col-6 col-md-3"><div class="card border-0 shadow-sm text-center p-2 h-100">
            <div class="fs-6 fw-bold text-primary"><?= (int)$svc_inv['customers'] ?></div><div class="small text-muted"><?= t('Customers') ?></div></div></div>
        <div class="col-6 col-md-3"><div class="card border-0 shadow-sm text-center p-2 h-100">
            <div class="fs-6 fw-bold text-primary"><?= format_currency($svc_inv['net']) ?></div><div class="small text-muted"><?= t('Net Revenue') ?></div></div></div>
        <div class="col-6 col-md-3"><div class="card border-0 shadow-sm text-center p-2 h-100">
            <div class="fs-6 fw-bold text-primary"><?= $svc_inv['last'] ? format_date($svc_inv['last']) : '—' ?></div><div class="small text-muted"><?= t('Last Invoiced') ?></div></div></div>
    </div>
    <div class="row g-3 mb-4">
        <div class="col-12 col-lg-7"><div class="card border-0 shadow-sm rounded-4 h-100">
            <div class="card-header bg-white py-3"><h6 class="mb-0 fw-bold text-primary"><i class="bi bi-receipt me-2"></i><?= t('Recent Invoices (Last 10)') ?></h6></div>
            <div class="card-body p-0">
                <?php if ($svc_inv_recent): ?>
                <div class="table-responsive"><table data-print-band="always" class="table table-hover align-middle mb-0" id="svcRecentInvoices">
                    <thead class="bg-light small text-uppercase"><tr>
                        <th style="width:50px;"><?= t('S/NO') ?></th><th><?= t('Date') ?></th><th><?= t('Invoice') ?></th><th><?= t('Customer') ?></th>
                        <th class="text-end"><?= t('Quantity') ?></th><th class="text-end"><?= t('Net') ?></th></tr></thead>
                    <tbody>
                        <?php foreach ($svc_inv_recent as $i => $iv): ?>
                        <tr>
                            <td><?= $i + 1 ?></td>
                            <td class="text-nowrap"><?= format_date($iv['invoice_date']) ?></td>
                            <td><a href="<?= getUrl('invoice_view') ?>?id=<?= (int)$iv['invoice_id'] ?>" class="text-decoration-none"><?= caseFormat($iv['invoice_number']) ?></a></td>
                            <td><?= !empty($iv['customer_name']) ? caseFormat($iv['customer_name']) : '—' ?></td>
                            <td class="text-end"><?= format_number($iv['quantity'], 2) ?></td>
                            <td class="text-end fw-bold text-nowrap"><?= format_currency($iv['net']) ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table></div>
                <?php else: ?>
                <p class="text-center text-muted py-4 mb-0"><?= t('Not invoiced yet') ?></p>
                <?php endif; ?>
            </div>
        </div></div>
        <div class="col-12 col-lg-5"><div class="card border-0 shadow-sm rounded-4 h-100">
            <div class="card-header bg-white py-3"><h6 class="mb-0 fw-bold text-primary"><i class="bi bi-file-text me-2"></i><?= t('Open Quotations') ?></h6></div>
            <div class="card-body p-0">
                <?php if ($svc_open_quotes): ?>
                <div class="table-responsive"><table data-print-band="always" class="table table-hover align-middle mb-0" id="svcOpenQuotes">
                    <thead class="bg-light small text-uppercase"><tr>
                        <th><?= t('Quotation') ?></th><th><?= t('Customer') ?></th><th><?= t('Status') ?></th><th class="text-end"><?= t('Value') ?></th></tr></thead>
                    <tbody>
                        <?php foreach ($svc_open_quotes as $q): ?>
                        <tr>
                            <td><a href="<?= getUrl('quotation_view') ?>?id=<?= (int)$q['sales_order_id'] ?>" class="text-decoration-none"><?= caseFormat($q['order_number']) ?></a>
                                <div class="small text-muted"><?= format_date($q['order_date']) ?></div></td>
                            <td><?= !empty($q['customer_name']) ? caseFormat($q['customer_name']) : '—' ?></td>
                            <td><span class="badge" style="background:#cfe2ff;color:#084298"><?= htmlspecialchars(t(ucfirst($q['status']))) ?></span></td>
                            <td class="text-end fw-bold text-nowrap"><?= format_currency($q['net']) ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table></div>
                <?php else: ?>
                <p class="text-center text-muted py-4 mb-0"><?= t('No open quotations') ?></p>
                <?php endif; ?>
            </div>
        </div></div>
    </div>
    <?php endif; ?>
</div>

<script>
var SVC_COMP_PER_PAGE = 10;
var svcCompCurrentPage = 1;

function loadSvcComponents(page) {
    svcCompCurrentPage = page;
    var $tbody = $('#svcCompTbody');
    $tbody.html('<tr><td colspan="6" class="text-center py-4"><div class="spinner-border spinner-border-sm text-primary"></div></td></tr>');
    $('#svcCompTfoot').hide();
    $('#svcCompPaginationBar').hide();

    $.getJSON('<?= getUrl('api/get_service_components') ?>', {
        product_id: <?= $product_id ?>,
        page: page,
        per_page: SVC_COMP_PER_PAGE
    }, function(res) {
        if (!res.success) {
            $tbody.html('<tr><td colspan="6" class="text-center py-3 text-danger">'+<?= tj('Failed to load components.') ?>+'</td></tr>');
            return;
        }
        var p = res.pagination;
        var comps = res.components;
        var startIdx = (p.page - 1) * p.per_page;

        $('#svcCompCount').text(p.total + ' component' + (p.total !== 1 ? 's' : ''));

        if (!comps.length) {
            $tbody.html('<tr><td colspan="6" class="text-center py-5 text-muted"><i class="bi bi-inbox fs-1 d-block mb-3 opacity-25"></i>'+<?= tj('No material components defined.') ?>+'</td></tr>');
            return;
        }

        var rows = '';
        $.each(comps, function(i, c) {
            var rowCost = parseFloat(c.component_cost) * parseFloat(c.qty_per_unit);
            var nameSafe = $('<span>').text(c.product_name).html();
            var skuSafe  = $('<span>').text(c.sku || '').html();
            var unitSafe = $('<span>').text(c.unit || '').html();
            rows += '<tr>'
                + '<td class="ps-4 fw-bold text-muted" data-label="'+<?= tj('S/No') ?>.replace(/"/g,'&quot;')+'">' + (startIdx + i + 1) + '</td>'
                + '<td data-label="'+<?= tj('Material Name') ?>.replace(/"/g,'&quot;')+'"><div class="fw-bold text-dark">' + nameSafe + '</div>'
                + (c.sku ? '<small class="text-muted">' + skuSafe + '</small>' : '')
                + '</td>'
                + '<td data-label="'+<?= tj('Unit') ?>.replace(/"/g,'&quot;')+'"><span class="badge bg-light text-dark border">' + unitSafe + '</span></td>'
                + '<td class="text-end fw-bold text-primary" data-label="'+<?= tj('Qty/Unit') ?>.replace(/"/g,'&quot;')+'">' + parseFloat(c.qty_per_unit).toLocaleString('en', {minimumFractionDigits:2, maximumFractionDigits:2}) + '</td>'
                + '<td class="text-end text-muted" data-label="'+<?= tj('Unit Cost') ?>.replace(/"/g,'&quot;')+'">' + parseFloat(c.component_cost).toLocaleString('en', {minimumFractionDigits:2, maximumFractionDigits:2}) + '</td>'
                + '<td class="text-end fw-bold" data-label="'+<?= tj('Total Cost') ?>.replace(/"/g,'&quot;')+'">' + rowCost.toLocaleString('en', {minimumFractionDigits:2, maximumFractionDigits:2}) + '</td>'
                + '</tr>';
        });
        $tbody.html(rows);

        $('#svcTotalCostDisplay').text(parseFloat(res.grand_total).toLocaleString('en', {minimumFractionDigits:2, maximumFractionDigits:2}));
        $('#svcCompTfoot').show();

        var from = startIdx + 1;
        var to   = Math.min(startIdx + comps.length, p.total);
        $('#svcCompPaginationInfo').text(<?= tj('Showing ') ?> + from + ' to ' + to + ' of ' + p.total + ' entries');

        var html = '';
        html += '<li class="page-item ' + (p.page <= 1 ? 'disabled' : '') + '"><a class="page-link" href="#" onclick="loadSvcComponents(' + (p.page - 1) + ');return false;">Previous</a></li>';
        for (var pg = 1; pg <= p.pages; pg++) {
            if (pg === 1 || pg === p.pages || (pg >= p.page - 1 && pg <= p.page + 1)) {
                html += '<li class="page-item ' + (pg === p.page ? 'active' : '') + '"><a class="page-link" href="#" onclick="loadSvcComponents(' + pg + ');return false;">' + pg + '</a></li>';
            } else if (pg === p.page - 2 || pg === p.page + 2) {
                html += '<li class="page-item disabled"><span class="page-link">...</span></li>';
            }
        }
        html += '<li class="page-item ' + (p.page >= p.pages ? 'disabled' : '') + '"><a class="page-link" href="#" onclick="loadSvcComponents(' + (p.page + 1) + ');return false;">Next</a></li>';
        $('#svcCompPaginationControls').html(html);
        $('#svcCompPaginationBar').show();

    }).fail(function() {
        $tbody.html('<tr><td colspan="6" class="text-center py-3 text-danger">'+<?= tj('Server error. Please refresh.') ?>+'</td></tr>');
    });
}

<?php if ($show_components): ?>
$(function() { loadSvcComponents(1); });
<?php endif; ?>
</script>

<?php require_once 'footer.php'; ?>
