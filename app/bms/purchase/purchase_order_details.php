<?php
// File: purchase_order_details.php
require_once __DIR__ . '/../../../roots.php';

// Phase 5a — enforce view permission on PO details
autoEnforcePermission('purchase_orders');

require_once __DIR__ . '/../../../core/workflow.php';
includeHeader();

// Three-approval workflow capabilities (mirrored to JS below)
$po_can_review  = canReview('purchase_orders');
$po_can_approve = canApprove('purchase_orders');
$po_is_admin    = isAdmin();
$can_create_received_invoice = canCreate('received_invoices');

$order_id = isset($_GET['id']) ? intval($_GET['id']) : 0;

// Phase C — block viewing POs on projects not in user scope (HTML-safe)
assertScopeForRecordHtml('purchase_orders', 'purchase_order_id', $order_id);

// Load delivery notes for this PO (screen only — not used in print)
$dn_list = [];
$po_items_list = [];
$dn_overall_status = null;
$dn_delivered_by_product = [];

if ($order_id) {
    $dnStmt = $pdo->prepare("
        SELECT d.delivery_id, d.delivery_number, d.delivery_date, d.status,
               d.notes, d.received_by, d.created_at,
               u.username AS created_by_name
        FROM deliveries d
        LEFT JOIN users u ON d.created_by = u.user_id
        WHERE d.purchase_order_id = ? AND d.status != 'cancelled'
        ORDER BY d.created_at ASC
    ");
    $dnStmt->execute([$order_id]);
    $dn_list = $dnStmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($dn_list as &$dn) {
        $diStmt = $pdo->prepare("SELECT * FROM delivery_items WHERE delivery_id = ? ORDER BY delivery_item_id ASC");
        $diStmt->execute([$dn['delivery_id']]);
        $dn['items'] = $diStmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($dn['items'] as $item) {
            $pid = $item['product_id'];
            $dn_delivered_by_product[$pid] = ($dn_delivered_by_product[$pid] ?? 0) + (float)$item['quantity_delivered'];
        }
    }
    unset($dn);

    $poiStmt = $pdo->prepare("
        SELECT product_id, COALESCE(product_name, item_name) AS product_name,
               quantity, unit_of_measure
        FROM purchase_order_items WHERE purchase_order_id = ?
    ");
    $poiStmt->execute([$order_id]);
    $po_items_list = $poiStmt->fetchAll(PDO::FETCH_ASSOC);

    if (!empty($dn_list)) {
        if (empty($po_items_list)) {
            $dn_overall_status = 'partial';
        } else {
            $all_complete = true;
            $any_delivered = false;
            foreach ($po_items_list as $poi) {
                $delivered = $dn_delivered_by_product[$poi['product_id']] ?? 0;
                if ($delivered > 0) $any_delivered = true;
                if ($delivered < (float)$poi['quantity']) $all_complete = false;
            }
            $dn_overall_status = $all_complete ? 'complete' : ($any_delivered ? 'partial' : 'partial');
        }
    }
}
?>

<div class="container-fluid mt-4">
    <nav aria-label="breadcrumb" class="mb-3 po-sticky-nav">
        <ol class="breadcrumb">
            <li class="breadcrumb-item"><a href="<?= getUrl('dashboard') ?>"><?= t('Dashboard') ?></a></li>
            <li class="breadcrumb-item"><a href="<?= getUrl('purchase_orders') ?>"><?= t('Purchase Orders') ?></a></li>
            <li class="breadcrumb-item active"><?= t('View Order') ?></li>
        </ol>
    </nav>

    <!-- Print Header (Visible only when printing) -->
    <div class="d-none d-print-block text-center mb-4">
        <?php 
        $c_name = getSetting('company_name', 'BMS');
        $c_logo = getSetting('company_logo', '');
        $c_email = getSetting('company_email', '');
        $c_web = getSetting('company_website', '');
        $c_tin = getSetting('company_tin', '');
        $c_vrn = getSetting('company_vrn', '');
        ?>
        <?php if(!empty($c_logo)): ?>
            <div class="mb-3 text-center">
                <img src="<?= htmlspecialchars(getUrl($c_logo)) ?>" alt="<?= htmlspecialchars(t('Logo')) ?>" style="max-height: 80px; width: auto;">
            </div>
        <?php endif; ?>
        <h1 style="color: #0d6efd; font-weight: 800; text-transform: uppercase; margin: 0; font-size: 24pt;" class="text-center"><?= caseFormat($c_name) ?></h1>
        
        <p class="text-dark mb-1 small text-uppercase text-center">
            <?php 
            $web_email = [];
            if (!empty($c_web)) $web_email[] = t('Web:') . " " . caseFormat($c_web);
            if (!empty($c_email)) $web_email[] = t('Email:') . " " . caseFormat($c_email);
            if (!empty($web_email)) echo implode(" | ", $web_email);
            ?>
        </p>

        <p class="text-dark mb-1 small text-uppercase text-center">
            <?php
            $tin_vrn = [];
            if (!empty($c_tin)) $tin_vrn[] = t('TIN:') . " " . caseFormat($c_tin);
            if (!empty($c_vrn)) $tin_vrn[] = t('VRN:') . " " . caseFormat($c_vrn);
            if (!empty($tin_vrn)) echo implode(" | ", $tin_vrn);
            ?>
        </p>

        <div class="mt-3 text-center">
            <h2 style="color: #495057; font-weight: 600; text-transform: uppercase; margin: 5px 0; font-size: 16pt; letter-spacing: 2px;"><?= t('Purchase Order') ?></h2>
            <h4 style="color: #6c757d; margin: 0; font-size: 12pt;"><?= t('Order #') ?><span class="orderNumberPrint"></span></h4>
        </div>
        <div style="border-bottom: 3px solid #0d6efd; margin-top: 10px; margin-bottom: 20px;"></div>
    </div>

    <div id="loading" class="text-center py-5 d-print-none">
        <div class="spinner-border text-primary" role="status">
            <span class="visually-hidden"><?= t('Loading...') ?></span>
        </div>
        <p class="mt-2 text-muted"><?= t('Loading order details...') ?></p>
    </div>

    <div id="content" style="display: none;">
        <div class="d-flex flex-column flex-md-row justify-content-md-between align-items-md-center mb-4 gap-2">
            <div>
                <h2 class="fw-bold mb-0"><?= t('Purchase Order') ?> <span id="orderNumber" class="text-primary"></span></h2>
                <span id="orderStatus" class="badge rounded-pill mt-2 px-3 py-2"></span>
            </div>
            <div class="d-flex flex-wrap gap-2 align-items-center">
                <!-- Back Button -->
                <a href="<?= getUrl('purchase_orders') ?>" class="btn btn-blue-touch shadow-sm">
                    <i class="bi bi-arrow-left me-1"></i> <?= t('Back') ?>
                </a>

                <!-- ── WORKFLOW ACTION BUTTONS ── -->
                <div id="workflowActions" class="d-flex flex-wrap gap-2">
                    <!-- Buttons injected by JS based on status/permissions -->
                </div>
                <!-- ── END WORKFLOW ── -->

                <a href="#" id="editLink" class="btn btn-outline-primary shadow-sm">
                    <i class="bi bi-pencil me-1"></i> <?= t('Edit') ?>
                </a>
                <div class="btn-group shadow-sm">
                    <button onclick="printOrder(<?= $order_id ?>)" class="btn btn-blue-touch">
                        <i class="bi bi-printer me-1"></i> <?= t('Print') ?>
                    </button>
                    <button type="button" class="btn btn-blue-touch dropdown-toggle dropdown-toggle-split" data-bs-toggle="dropdown" aria-expanded="false">
                        <span class="visually-hidden"><?= t('Choose print template') ?></span>
                    </button>
                    <ul class="dropdown-menu dropdown-menu-end">
                        <li><h6 class="dropdown-header"><?= t('Print Template') ?></h6></li>
                        <li><a class="dropdown-item" href="#" onclick="printOrder(<?= $order_id ?>, 'standard'); return false;"><i class="bi bi-check2 me-2"></i><?= t('Standard (default)') ?></a></li>
                        <li><a class="dropdown-item" href="#" onclick="printOrder(<?= $order_id ?>, 'navy'); return false;"><?= t('Navy') ?></a></li>
                        <li><a class="dropdown-item" href="#" onclick="printOrder(<?= $order_id ?>, 'corporate'); return false;"><?= t('Corporate') ?></a></li>
                        <li><a class="dropdown-item" href="#" onclick="printOrder(<?= $order_id ?>, 'banded'); return false;"><?= t('Banded') ?></a></li>
                    </ul>
                </div>
            </div>
        </div>

        <div class="row g-4">
            <!-- Order Info -->
            <div class="col-md-8">
                <div class="card shadow-sm border-0 mb-4 h-100">
                    <div class="card-body">
                        <div class="row mb-4">
                            <div class="col-sm-6">
                                <h6 class="text-muted text-uppercase small fw-bold"><?= t('Supplier') ?></h6>
                                <h5 class="fw-bold mb-1" id="supplierName"></h5>
                                <p class="mb-0" id="supplierAddress"></p>
                                <p class="mb-0"><a href="#" id="supplierEmail" class="text-decoration-none"></a></p>
                                <p class="mb-0" id="supplierPhone"></p>
                            </div>
                            <div class="col-sm-6 text-sm-end">
                                <h6 class="text-muted text-uppercase small fw-bold"><?= t('Order Details') ?></h6>
                                <p class="mb-1"><strong><?= t('Date:') ?></strong> <span id="orderDate"></span></p>
                                <p class="mb-1" id="projectRow" style="display:none;"><strong><?= t('Project:') ?></strong> <span id="projectName" class="text-primary fw-bold"></span></p>
                                <p class="mb-1" id="warehouseRow" style="display:none;"><strong><?= wLabel('Warehouse:', 'Shop:') ?></strong> <span id="warehouseName" class="text-success fw-bold"></span></p>
                                <p class="mb-1"><strong><?= t('Expected Delivery:') ?></strong> <span id="expectedDate"></span></p>
                                <p class="mb-1" id="supplierQuoteRow" style="display:none;"><strong><?= t('Quote Ref:') ?></strong> <span id="supplierQuoteRef" class="text-secondary"></span></p>
                                <p class="mb-1"><strong><?= t('Created By:') ?></strong> <span id="createdBy"></span></p>
                            </div>
                        </div>

                        <div class="table-responsive d-none d-md-block">
                            <table class="table table-hover align-middle">
                                <thead class="bg-light">
                                    <tr>
                                        <th><?= t('Product') ?></th>
                                        <th class="text-center"><?= t('Ordered') ?></th>
                                        <th class="text-center"><?= t('Received') ?></th>
                                        <th class="text-center"><?= t('Outstanding') ?></th>
                                        <th class="text-end"><?= t('Unit Price') ?></th>
                                        <th class="text-end"><?= t('Tax') ?></th>
                                        <th class="text-end"><?= t('Total') ?></th>
                                    </tr>
                                </thead>
                                <tbody id="itemsTableBody"></tbody>
                                <tfoot class="border-top">
                                    <tr>
                                        <td colspan="6" class="text-end text-muted"><?= t('Subtotal') ?></td>
                                        <td class="text-end fw-bold" id="subtotal"></td>
                                    </tr>
                                    <tr>
                                        <td colspan="6" class="text-end text-muted"><?= t('VAT (18%)') ?></td>
                                        <td class="text-end fw-bold" id="taxTotal"></td>
                                    </tr>
                                    <tr>
                                        <td colspan="6" class="text-end text-muted"><?= t('Shipping') ?></td>
                                        <td class="text-end fw-bold" id="shipping"></td>
                                    </tr>
                                    <tr class="bg-light">
                                        <td colspan="6" class="text-end fw-bold fs-5"><?= t('Grand Total') ?></td>
                                        <td class="text-end fw-bold fs-5 text-primary" id="grandTotal"></td>
                                    </tr>
                                    <tr id="billingRow" class="d-none">
                                        <td colspan="6" class="text-end text-muted"><?= t('Invoiced') ?></td>
                                        <td class="text-end" id="poBilled"></td>
                                    </tr>
                                    <tr id="billingRemainingRow" class="d-none">
                                        <td colspan="6" class="text-end fw-semibold"><?= t('Remaining to Invoice') ?></td>
                                        <td class="text-end fw-semibold" id="poRemaining"></td>
                                    </tr>
                                </tfoot>
                            </table>
                        </div>
                        <!-- Mobile card view for order items -->
                        <div id="mobile-items-cards" class="d-md-none px-1 pt-1"></div>
                    </div>
                </div>
            </div>

            <!-- Side Panel -->
            <div class="col-md-4">
                <!-- Workflow Trail -->
                <div class="card shadow-sm border-0 mb-3" id="workflowCard" style="display:none;">
                    <div class="card-header bg-light">
                        <h6 class="mb-0 fw-bold"><i class="bi bi-shield-check me-2"></i> <?= t('Authorization Trail') ?></h6>
                    </div>
                    <div class="card-body p-0">
                        <div class="list-group list-group-flush small">
                            <div class="list-group-item">
                                <div class="text-muted small"><?= t('Prepared By:') ?></div>
                                <div id="preparedByDisplay" class="fw-bold"></div>
                            </div>
                            <div class="list-group-item" id="reviewedByRow" style="display:none;">
                                <div class="text-muted small"><?= t('Reviewed By:') ?></div>
                                <div id="reviewedByDisplay" class="fw-bold"></div>
                                <div id="reviewedAtDisplay" class="text-muted" style="font-size:0.75rem;"></div>
                            </div>
                            <div class="list-group-item" id="approvedByRow" style="display:none;">
                                <div class="text-muted small"><?= t('Approved By:') ?></div>
                                <div id="approvedByDisplay" class="fw-bold"></div>
                                <div id="approvedAtDisplay" class="text-muted" style="font-size:0.75rem;"></div>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="card shadow-sm border-0 mb-3">
                    <div class="card-header bg-light">
                        <h6 class="mb-0 fw-bold"><i class="bi bi-info-circle me-2"></i> <?= t('Notes') ?></h6>
                    </div>
                    <div class="card-body">
                        <p class="text-muted small mb-1"><?= t('Internal Notes:') ?></p>
                        <p id="internalNotes" class="mb-3 fst-italic"><?= t('No notes provided.') ?></p>

                        <hr>

                        <p class="text-muted small mb-1"><?= t('Terms & Conditions:') ?></p>
                        <p id="termsConditions" class="mb-0 small"><?= t('No terms provided.') ?></p>
                    </div>
                </div>

                <div id="attachmentsSection" class="card shadow-sm border-0 mb-3 d-print-none" style="display: none;">
                    <div class="card-header bg-light">
                        <h6 class="mb-0 fw-bold"><i class="bi bi-paperclip me-2"></i> <?= t('Documents & Attachments') ?></h6>
                    </div>
                    <div class="card-body">
                        <div id="attachmentsList" class="d-grid gap-2">
                            <!-- Attachments will be loaded here -->
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <?php if (!empty($dn_list)): ?>
        <!-- ── DELIVERY NOTES SECTION — screen only, hidden on print ── -->
        <div class="d-print-none mt-4">
            <div class="d-flex align-items-center justify-content-between mb-3">
                <h5 class="fw-bold mb-0">
                    <i class="bi bi-truck me-2 text-primary"></i><?= t('Delivery Note') ?>
                </h5>
                <small class="text-muted"><?= count($dn_list) ?> <?= count($dn_list) > 1 ? t('delivery notes') : t('delivery note') ?></small>
            </div>

            <?php foreach ($dn_list as $dn): ?>
            <div class="card shadow-sm border-0 mb-3">
                <div class="card-header bg-light py-2">
                    <span class="fw-bold"><i class="bi bi-file-earmark-text me-1"></i><?= htmlspecialchars($dn['delivery_number']) ?></span>
                    <span class="ms-3 text-muted small">
                        <i class="bi bi-calendar2 me-1"></i><?= htmlspecialchars($dn['delivery_date'] ?: date('Y-m-d', strtotime($dn['created_at']))) ?>
                    </span>
                    <?php if ($dn['received_by']): ?>
                    <span class="ms-3 text-muted small">
                        <i class="bi bi-person-check me-1"></i><?= t('Received by:') ?> <?= htmlspecialchars($dn['received_by']) ?>
                    </span>
                    <?php endif; ?>
                </div>
                <div class="card-body p-0">
                    <?php if (!empty($dn['items'])): ?>
                    <div class="table-responsive d-none d-md-block">
                        <table class="table table-sm table-hover mb-0 align-middle">
                            <thead class="table-light">
                                <tr>
                                    <th class="ps-3"><?= t('Product') ?></th>
                                    <th class="text-center"><?= t('Qty Delivered') ?></th>
                                    <th class="text-center"><?= t('PO Qty') ?></th>
                                    <th class="text-center"><?= t('Unit') ?></th>
                                    <th class="text-center"><?= t('Condition') ?></th>
                                    <th class="text-center"><?= t('Coverage') ?></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($dn['items'] as $di):
                                    $po_qty = 0;
                                    foreach ($po_items_list as $poi) {
                                        if ($poi['product_id'] == $di['product_id']) {
                                            $po_qty = (float)$poi['quantity'];
                                            break;
                                        }
                                    }
                                    $pct = $po_qty > 0 ? min(100, round(($dn_delivered_by_product[$di['product_id']] / $po_qty) * 100)) : null;
                                    $condClass = $di['condition'] === 'good' ? 'text-success' : ($di['condition'] === 'damaged' ? 'text-danger' : 'text-warning');
                                ?>
                                <tr>
                                    <td class="ps-3">
                                        <div class="fw-bold small"><?= htmlspecialchars($di['product_name']) ?></div>
                                        <?php if ($di['sku']): ?><small class="text-muted"><?= htmlspecialchars($di['sku']) ?></small><?php endif; ?>
                                    </td>
                                    <td class="text-center fw-bold"><?= number_format((float)$di['quantity_delivered'], 2) ?></td>
                                    <td class="text-center text-muted"><?= $po_qty > 0 ? number_format($po_qty, 2) : '—' ?></td>
                                    <td class="text-center small"><?= htmlspecialchars($di['unit'] ?? '') ?></td>
                                    <td class="text-center small <?= $condClass ?>">
                                        <i class="bi bi-<?= $di['condition'] === 'good' ? 'check-circle' : ($di['condition'] === 'damaged' ? 'exclamation-triangle' : 'x-circle') ?> me-1"></i>
                                        <?= t(ucfirst($di['condition'] ?? '')) ?>
                                    </td>
                                    <td class="text-center" style="min-width:120px;">
                                        <?php if ($pct !== null): ?>
                                        <div class="d-flex align-items-center gap-2">
                                            <div class="progress flex-grow-1" style="height:8px;">
                                                <div class="progress-bar <?= $pct >= 100 ? 'bg-success' : 'bg-warning' ?>" style="width:<?= $pct ?>%"></div>
                                            </div>
                                            <small class="text-muted"><?= $pct ?>%</small>
                                        </div>
                                        <?php else: ?>
                                        <small class="text-muted">—</small>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <!-- Mobile card view for delivery note items -->
                    <div class="d-md-none px-2 py-2">
                        <?php foreach ($dn['items'] as $di):
                            $dpo_qty = 0;
                            foreach ($po_items_list as $poi) {
                                if ($poi['product_id'] == $di['product_id']) { $dpo_qty = (float)$poi['quantity']; break; }
                            }
                            $dpct       = $dpo_qty > 0 ? min(100, round(($dn_delivered_by_product[$di['product_id']] / $dpo_qty) * 100)) : null;
                            $dcondClass = $di['condition'] === 'good' ? 'text-success' : ($di['condition'] === 'damaged' ? 'text-danger' : 'text-warning');
                            $dcondIcon  = $di['condition'] === 'good' ? 'check-circle' : ($di['condition'] === 'damaged' ? 'exclamation-triangle' : 'x-circle');
                        ?>
                        <div class="border rounded mb-2 p-2 bg-white" style="font-size:0.82rem;">
                            <div class="fw-bold"><?= htmlspecialchars($di['product_name']) ?></div>
                            <?php if ($di['sku']): ?><small class="text-muted d-block mb-1"><?= htmlspecialchars($di['sku']) ?></small><?php endif; ?>
                            <div class="d-flex flex-wrap gap-2 mt-1 align-items-center">
                                <span class="text-muted"><?= t('Delivered:') ?> <strong><?= number_format((float)$di['quantity_delivered'], 2) ?></strong></span>
                                <?php if ($dpo_qty > 0): ?><span class="text-muted"><?= t('PO Qty:') ?> <strong><?= number_format($dpo_qty, 2) ?></strong></span><?php endif; ?>
                                <?php if (!empty($di['unit'])): ?><span class="text-muted"><?= htmlspecialchars($di['unit']) ?></span><?php endif; ?>
                                <span class="<?= $dcondClass ?>"><i class="bi bi-<?= $dcondIcon ?> me-1"></i><?= t(ucfirst($di['condition'] ?? '')) ?></span>
                                <?php if ($dpct !== null): ?>
                                <div class="d-flex align-items-center gap-1" style="min-width:90px;">
                                    <div class="progress flex-grow-1" style="height:6px;"><div class="progress-bar <?= $dpct >= 100 ? 'bg-success' : 'bg-warning' ?>" style="width:<?= $dpct ?>%"></div></div>
                                    <small class="text-muted"><?= $dpct ?>%</small>
                                </div>
                                <?php endif; ?>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                    <?php else: ?>
                    <p class="text-muted small p-3 mb-0"><?= t('No items recorded on this delivery note.') ?></p>
                    <?php endif; ?>
                    <?php if ($dn['notes']): ?>
                    <div class="px-3 pb-3 pt-2 border-top">
                        <small class="text-muted"><i class="bi bi-chat-left-text me-1"></i><?= htmlspecialchars($dn['notes']) ?></small>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>

        <!-- Empty delivery notes placeholder — shown by JS when PO is approved and no DNs exist -->
        <?php if (empty($dn_list)): ?>
        <div id="no-delivery-notes-prompt" class="d-print-none mt-4" style="display:none;">
            <div class="d-flex align-items-center justify-content-between mb-3">
                <h5 class="fw-bold mb-0">
                    <i class="bi bi-truck me-2 text-primary"></i><?= t('Delivery Notes') ?>
                </h5>
            </div>
            <div class="card shadow-sm border-0">
                <div class="card-body text-center py-4 text-muted">
                    <i class="bi bi-truck fs-1 d-block mb-2 opacity-50"></i>
                    <p class="mb-2"><?= t('No delivery notes recorded yet.') ?></p>
                    <a href="#" id="no-dn-add-link" class="btn btn-outline-primary btn-sm">
                        <i class="bi bi-plus-circle me-1"></i> <?= t('Add First Delivery Note') ?>
                    </a>
                </div>
            </div>
        </div>
        <?php endif; ?>
        <!-- ── END DELIVERY NOTES SECTION ── -->

    </div>

    <style>
    /* Blue on touch styling */
    .btn-blue-touch {
        background-color: #0d6efd !important;
        border-color: #0d6efd !important;
        color: #fff !important;
        transition: all 0.2s ease;
    }
    .btn-blue-touch:hover, .btn-blue-touch:active, .btn-blue-touch:focus {
        background-color: #0b5ed7 !important;
        border-color: #0a58ca !important;
        color: #fff !important;
        box-shadow: 0 0 0 0.25rem rgba(49, 132, 253, 0.5) !important;
    }

    /* Mobile: sticky breadcrumb nav */
    @media (max-width: 767px) {
        .po-sticky-nav {
            position: sticky;
            top: 0;
            z-index: 1020;
            background: #fff;
            padding: 8px 0 4px;
            margin-bottom: 0.5rem !important;
            box-shadow: 0 2px 4px rgba(0,0,0,0.06);
        }
        /* Order info: stack supplier + details vertically */
        .row .col-sm-6.text-sm-end {
            text-align: left !important;
            margin-top: 1rem;
        }
        /* Make card bodies less padded */
        #content .card-body {
            padding: 0.75rem !important;
        }
        /* Mobile item cards & delivery note cards */
        #mobile-items-cards .border,
        .d-md-none .border {
            border-color: #dee2e6 !important;
        }
    }

    @media print {
        body { background: white !important; }
        .container-fluid { width: 100% !important; padding: 0 !important; margin: 0 !important; }
        nav[aria-label="breadcrumb"], .breadcrumb, .btn, .d-print-none, #loading, .no-print { display: none !important; }
        .card { border: none !important; box-shadow: none !important; }
        .table { width: 100% !important; border: 1px solid #dee2e6 !important; }
        .table th { background-color: #f8f9fa !important; color: black !important; }
        .badge { border: 1px solid #ddd !important; background: transparent !important; color: black !important; }
        .text-primary { color: #0d6efd !important; }
        .card-header { background-color: #f8f9fa !important; border-bottom: 2px solid #dee2e6 !important; }
    }
    </style>
</div>

<script>
const orderId = <?= $order_id ?>;
const dnOverallStatus = <?= json_encode($dn_overall_status) ?>;
const dnDeliveredByProduct = <?= json_encode($dn_delivered_by_product) ?>;

// Three-approval capability flags (mirrored from PHP)
const PO_CAN_REVIEW  = <?= $po_can_review  ? 'true' : 'false' ?>;
const PO_CAN_APPROVE = <?= $po_can_approve ? 'true' : 'false' ?>;
const PO_IS_ADMIN    = <?= $po_is_admin    ? 'true' : 'false' ?>;
const PO_CAN_CREATE_INVOICE = <?= $can_create_received_invoice ? 'true' : 'false' ?>;

// Pre-translated strings used inside JS template literals below.
const POD_I18N = {
    markReviewed:     <?= json_encode(t('Mark Reviewed')) ?>,
    approveOrder:     <?= json_encode(t('Approve Order')) ?>,
    addDeliveryNote:  <?= json_encode(t('Add Delivery Note')) ?>,
    fullyInvoiced:    <?= json_encode(t('Fully Invoiced')) ?>,
    fullyInvoicedTitle: <?= json_encode(t('This PO is fully invoiced')) ?>,
    convertToInvoice: <?= json_encode(t('Convert to Invoice')) ?>,
    na:               <?= json_encode(t('N/A')) ?>,
    staff:            <?= json_encode(t('Staff')) ?>,
    ordered:          <?= json_encode(t('Ordered:')) ?>,
    received:         <?= json_encode(t('Received:')) ?>,
    outstanding:      <?= json_encode(t('Outstanding:')) ?>,
    unit:             <?= json_encode(t('Unit:')) ?>,
    tax:              <?= json_encode(t('Tax:')) ?>,
    subtotal:         <?= json_encode(t('Subtotal')) ?>,
    vat:              <?= json_encode(t('VAT (18%)')) ?>,
    shipping:         <?= json_encode(t('Shipping')) ?>,
    grandTotal:       <?= json_encode(t('Grand Total')) ?>
};

// Per-page local convention: a tiny numbered-placeholder formatter so a
// translated sentence stays ONE coherent unit instead of being concatenated
// from English word-order fragments.
function tFormat(str, ...args) {
    return str.replace(/\{(\d+)\}/g, (m, i) => (args[i] !== undefined ? args[i] : m));
}

$(document).ready(function() {
    loadOrderDetails();
});

function loadOrderDetails() {
    BMSSkeleton.load({
        loading: '#loading',
        content: '#content',
        skeleton: { cards: 3, rows: 5 },
        ajax: {
            url: '<?= buildUrl("api/account/get_purchase_order_details.php") ?>',
            data: { id: orderId },
            dataType: 'json'
        },
        onData: function(response) {
            if (!response.success) {
                // Not found / access denied — redirect rather than offer a retry.
                Swal.fire(<?= json_encode(t('Error')) ?>, response.message, 'error').then(() => {
                    window.location.href = '<?= getUrl("purchase_orders") ?>';
                });
                return;
            }
            renderOrder(response.data);
            logReportAction('Viewed Purchase Order Details', 'User viewed details for PO #' + response.data.order.order_number);
        }
    });
}

function renderOrder(data) {
    const o = data.order;
    const items = data.items;
    const currency = o.currency || <?= json_encode(bmsCompanyCurrency()) ?>;

    // Header
    $('#orderNumber').text(o.order_number);
    $('.orderNumberPrint').text(o.order_number);
    
    const statusEl = $('#orderStatus');
    const displayStatus = (dnOverallStatus && o.status === 'approved') ? dnOverallStatus : o.status;
    const displayColor  = displayStatus === 'complete' ? 'success' : (displayStatus === 'partial' ? 'warning' : getStatusColor(o.status));
    statusEl.text(displayStatus.replace('_', ' ').toUpperCase())
            .removeClass(function(index, className) { return (className.match(/(^|\s)bg-\S+/g) || []).join(' '); })
            .addClass('bg-' + displayColor)
            .toggleClass('text-dark', displayStatus === 'partial');

    // Workflow Actions — sequential per three_approval.md:
    //   pending|draft → "Mark Reviewed" (if can_review)
    //   reviewed      → "Approve Order" (if can_approve)
    //   approved      → "Add Delivery Note" (if delivery not complete)
    const workflow = $('#workflowActions');
    workflow.empty();

    if ((o.status === 'pending' || o.status === 'draft') && PO_CAN_REVIEW) {
        workflow.append(`
            <button class="btn btn-blue-touch shadow-sm" onclick="submitForReview()">
                <i class="bi bi-check2 me-1"></i> ${POD_I18N.markReviewed}
            </button>
        `);
    } else if (o.status === 'reviewed' && PO_CAN_APPROVE) {
        workflow.append(`
            <button class="btn btn-success shadow-sm" onclick="approvePO()">
                <i class="bi bi-check-circle-fill me-1"></i> ${POD_I18N.approveOrder}
            </button>
        `);
    }

    if (o.status === 'approved' && dnOverallStatus !== 'complete') {
        workflow.append(`
            <a href="<?= getUrl('dn_create') ?>?po_id=${o.purchase_order_id}" class="btn btn-outline-info shadow-sm">
                <i class="bi bi-truck me-1"></i> ${POD_I18N.addDeliveryNote}
            </a>
        `);
    }

    if (o.status === 'approved' && PO_CAN_CREATE_INVOICE) {
        const remaining = parseFloat(o.po_remaining ?? o.grand_total ?? 0);
        const billed    = parseFloat(o.po_billed ?? 0);
        const fmtMoney  = n => currency + ' ' + Number(n || 0).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
        if (o.billing_status === 'fully_billed' || remaining <= 0.001) {
            // Nothing left to bill — don't offer Convert; show a clear state instead.
            workflow.append(`
                <button class="btn btn-outline-secondary shadow-sm" disabled title="${POD_I18N.fullyInvoicedTitle}">
                    <i class="bi bi-check2-all me-1"></i> ${POD_I18N.fullyInvoiced}
                </button>
            `);
        } else {
            const label = billed > 0.001
                ? tFormat(<?= json_encode(t('Invoice Remaining ({0})')) ?>, fmtMoney(remaining))
                : POD_I18N.convertToInvoice;
            workflow.append(`
                <button class="btn btn-outline-success shadow-sm" onclick="convertToInvoice(${o.purchase_order_id}, ${remaining})">
                    <i class="bi bi-receipt me-1"></i> ${label}
                </button>
            `);
        }
    }

    // Edit/Delete gating: only Admin can edit once approved; anyone with edit perm
    // can edit before approval.
    const canEditNow = (o.status !== 'approved') || PO_IS_ADMIN;
    if (!canEditNow) {
        $('#editLink').hide();
    } else {
        $('#editLink').show().attr('href', '<?= getUrl("purchase_order_create") ?>?edit=' + o.purchase_order_id)
            .off('click').on('click', function() {
                logReportAction('Initiated Purchase Order Edit', 'User clicked edit for PO #' + o.order_number);
            });
    }

    // Supplier
    $('#supplierName').text(o.supplier_name);
    $('#supplierAddress').text(o.supplier_address || '');
    $('#supplierEmail').text(o.supplier_email || '').attr('href', 'mailto:' + o.supplier_email);
    $('#supplierPhone').text(o.supplier_phone || '');

    // Info
    $('#orderDate').text(o.order_date);
    if (o.project_name) {
        $('#projectName').text(o.project_name);
        $('#projectRow').show();
    }
    if (o.warehouse_name) {
        $('#warehouseName').text(o.warehouse_name);
        $('#warehouseRow').show();
    }
    $('#expectedDate').text(o.expected_delivery_date || o.expected_date || POD_I18N.na);
    if (o.supplier_quote_ref) {
        $('#supplierQuoteRow').show();
        $('#supplierQuoteRef').text(o.supplier_quote_ref);
    }
    $('#createdBy').text(o.created_by_name);

    // Populate Workflow Trail
    $('#workflowCard').show();
    $('#preparedByDisplay').html(`${o.prepared_by_name || o.created_by_name || POD_I18N.na} <br><small class="text-muted fw-normal">${o.prepared_by_role || POD_I18N.staff}</small>`);
    
    if (o.reviewed_by_name) {
        $('#reviewedByRow').show();
        $('#reviewedByDisplay').html(`${o.reviewed_by_name} <br><small class="text-muted fw-normal">${o.reviewed_by_role}</small>`);
        $('#reviewedAtDisplay').text(o.reviewed_at);
    }
    
    if (o.approved_by_name) {
        $('#approvedByRow').show();
        $('#approvedByDisplay').html(`${o.approved_by_name} <br><small class="text-muted fw-normal">${o.approved_by_role}</small>`);
        $('#approvedAtDisplay').text(o.approved_at);
    }

    // Items
    const tbody = $('#itemsTableBody');
    tbody.empty();
    let calculatedSubtotal = 0;
    
    items.forEach(item => {
        const lineTotal = parseFloat(item.quantity) * parseFloat(item.unit_price);
        calculatedSubtotal += lineTotal;

        const ordered     = parseFloat(item.quantity);
        const received    = parseFloat(dnDeliveredByProduct[item.product_id] || 0);
        const outstanding = Math.max(0, ordered - received);
        const rcvdDisplay = received > 0 ? received.toLocaleString('en-US', {minimumFractionDigits: 2}) : '—';
        const outDisplay  = outstanding > 0
            ? `<span class="text-warning fw-bold">${outstanding.toLocaleString('en-US', {minimumFractionDigits: 2})}</span>`
            : '<i class="bi bi-check-circle text-success"></i>';

        tbody.append(`
            <tr>
                <td>
                    <div class="fw-bold">${item.product_name}</div>
                    <small class="text-muted">${item.sku || ''}</small>
                </td>
                <td class="text-center">${ordered} ${item.unit || ''}</td>
                <td class="text-center text-muted">${rcvdDisplay}</td>
                <td class="text-center">${outDisplay}</td>
                <td class="text-end">${formatCurrency(item.unit_price, currency)}</td>
                <td class="text-end">${item.tax_name || '-'}</td>
                <td class="text-end fw-bold">${formatCurrency(lineTotal, currency)}</td>
            </tr>
        `);
    });

    // Totals
    const taxTotal = parseFloat(o.tax_amount || 0);
    const shippingCost = parseFloat(o.shipping_cost || 0);
    const grandTotalAmt = calculatedSubtotal + taxTotal + shippingCost;

    $('#subtotal').text(formatCurrency(calculatedSubtotal, currency));
    $('#taxTotal').text(formatCurrency(taxTotal, currency));
    $('#shipping').text(formatCurrency(shippingCost, currency));
    $('#grandTotal').text(formatCurrency(grandTotalAmt, currency));

    // Billing progress (shown once anything has been invoiced against this PO).
    const poBilled    = parseFloat(o.po_billed ?? 0);
    const poRemaining = parseFloat(o.po_remaining ?? grandTotalAmt);
    if (poBilled > 0.001) {
        $('#poBilled').text(formatCurrency(poBilled, currency) + ' (' + (o.billed_pct ?? 0) + '%)');
        $('#poRemaining').text(formatCurrency(poRemaining, currency))
            .toggleClass('text-success', poRemaining <= 0.001)
            .toggleClass('text-primary', poRemaining > 0.001);
        $('#billingRow, #billingRemainingRow').removeClass('d-none');
    } else {
        $('#billingRow, #billingRemainingRow').addClass('d-none');
    }

    // Mobile card view for items
    const $mobileItems = $('#mobile-items-cards').empty();
    items.forEach(item => {
        const lineTotal   = parseFloat(item.quantity) * parseFloat(item.unit_price);
        const mOrdered    = parseFloat(item.quantity);
        const mReceived   = parseFloat(dnDeliveredByProduct[item.product_id] || 0);
        const mOutstanding= Math.max(0, mOrdered - mReceived);
        $mobileItems.append(`
            <div class="border rounded mb-2 p-2 bg-white" style="font-size:0.82rem;">
                <div class="fw-bold">${item.product_name}${item.sku ? '<br><small class="text-muted">' + item.sku + '</small>' : ''}</div>
                <div class="d-flex flex-wrap gap-2 mt-1 align-items-center">
                    <span class="text-muted">${POD_I18N.ordered} <strong>${mOrdered} ${item.unit || ''}</strong></span>
                    ${mReceived > 0 ? `<span class="text-muted">${POD_I18N.received} <strong>${mReceived}</strong></span>` : ''}
                    <span class="${mOutstanding > 0 ? 'text-warning fw-bold' : 'text-success'}">${POD_I18N.outstanding} <strong>${mOutstanding > 0 ? mOutstanding : '✓'}</strong></span>
                    <span class="text-muted">${POD_I18N.unit} <strong>${formatCurrency(item.unit_price, currency)}</strong></span>
                    ${item.tax_name ? `<span class="text-muted">${POD_I18N.tax} <strong>${item.tax_name}</strong></span>` : ''}
                    <span class="text-danger fw-bold">${formatCurrency(lineTotal, currency)}</span>
                </div>
            </div>
        `);
    });
    $mobileItems.append(`
        <div class="border rounded p-2 bg-light mt-1" style="font-size:0.82rem;">
            <div class="d-flex justify-content-between mb-1"><span class="text-muted">${POD_I18N.subtotal}</span><strong>${formatCurrency(calculatedSubtotal, currency)}</strong></div>
            <div class="d-flex justify-content-between mb-1"><span class="text-muted">${POD_I18N.vat}</span><strong>${formatCurrency(taxTotal, currency)}</strong></div>
            <div class="d-flex justify-content-between mb-1"><span class="text-muted">${POD_I18N.shipping}</span><strong>${formatCurrency(shippingCost, currency)}</strong></div>
            <div class="d-flex justify-content-between fw-bold text-primary border-top pt-1"><span>${POD_I18N.grandTotal}</span><span>${formatCurrency(grandTotalAmt, currency)}</span></div>
        </div>
    `);

    // Notes
    if (o.notes) $('#internalNotes').text(o.notes).removeClass('fst-italic');
    if (o.terms_conditions) $('#termsConditions').text(o.terms_conditions);

    // Attachments
    const attachments = data.attachments || [];
    if (attachments.length > 0) {
        const list = $('#attachmentsList');
        list.empty();
        attachments.forEach(att => {
            list.append(`
                <a href="<?= buildUrl('') ?>${att.file_path}" target="_blank" class="btn btn-sm btn-outline-primary d-flex align-items-center justify-content-between p-2">
                    <span class="text-truncate me-2"><i class="bi bi-file-earmark-pdf me-1"></i> ${att.file_name}</span>
                    <i class="bi bi-eye"></i>
                </a>
            `);
        });
        $('#attachmentsSection').show();
    }

    // Show empty delivery notes placeholder for approved POs with no delivery notes yet
    <?php if (empty($dn_list)): ?>
    if (o.status === 'approved' && dnOverallStatus !== 'complete') {
        $('#no-dn-add-link').attr('href', '<?= getUrl('dn_create') ?>?po_id=' + o.purchase_order_id);
        $('#no-delivery-notes-prompt').show();
    }
    <?php endif; ?>
}

function getStatusColor(status) {
    switch(status) {
        case 'ordered':
        case 'approved': return 'info';
        case 'reviewed': return 'primary';
        case 'pending': return 'warning';
        case 'cancelled': return 'danger';
        case 'received':
        case 'completed': return 'success';
        default: return 'secondary';
    }
}

function submitForReview() {
    Swal.fire({
        title: <?= json_encode(t('Submit for Review?')) ?>,
        text: <?= json_encode(t('This Purchase Order will be sent for review and will no longer be editable.')) ?>,
        icon: 'question',
        showCancelButton: true,
        confirmButtonColor: '#0d6efd',
        confirmButtonText: <?= json_encode(t('Yes, Submit')) ?>,
        cancelButtonText: <?= json_encode(t('Cancel')) ?>
    }).then(result => {
        if (!result.isConfirmed) return;
        $.post('<?= getUrl('api/review_purchase_order') ?>', { purchase_order_id: orderId }, function(res) {
            if (res.success) {
                Swal.fire({ icon: 'success', title: <?= json_encode(t('Submitted!')) ?>, text: res.message }).then(() => location.reload());
            } else {
                Swal.fire({ icon: 'error', title: <?= json_encode(t('Error')) ?>, text: res.message });
            }
        }, 'json');
    });
}

function approvePO() {
    Swal.fire({
        title: <?= json_encode(t('Approve Purchase Order?')) ?>,
        text: <?= json_encode(t('Are you sure you want to approve this order?')) ?>,
        icon: 'question',
        showCancelButton: true,
        confirmButtonColor: '#198754',
        confirmButtonText: <?= json_encode(t('Yes, Approve')) ?>,
        cancelButtonText: <?= json_encode(t('Cancel')) ?>
    }).then(result => {
        if (!result.isConfirmed) return;
        $.post('<?= getUrl('api/approve_purchase_order') ?>', { purchase_order_id: orderId }, function(res) {
            if (res.success) {
                Swal.fire({ icon: 'success', title: <?= json_encode(t('Approved!')) ?>, text: res.message }).then(() => location.reload());
            } else {
                Swal.fire({ icon: 'error', title: <?= json_encode(t('Error')) ?>, text: res.message });
            }
        }, 'json');
    });
}

function formatCurrency(amount, currency) {
    return currency + ' ' + parseFloat(amount).toLocaleString('en-US', {minimumFractionDigits: 2});
}

const PO_PRINT_TEMPLATES = {
    standard:  '<?= getUrl('print_purchase_order') ?>',
    navy:      '<?= getUrl('print_purchase_order_navy') ?>',
    corporate: '<?= getUrl('print_purchase_order_corporate') ?>',
    banded:    '<?= getUrl('print_purchase_order_banded') ?>'
};
function printOrder(id, template) {
    logReportAction('Printed Purchase Order Details', 'User printed purchase order details for PO ID #' + id + ' (template: ' + (template || 'standard') + ')');
    const base = PO_PRINT_TEMPLATES[template] || PO_PRINT_TEMPLATES.standard;
    window.open(base + '?id=' + id, '_blank');
}

function convertToInvoice(poId, remaining) {
    const hasRemaining = (typeof remaining === 'number' && remaining > 0);
    const remTxt = hasRemaining
        ? '<?= htmlspecialchars(bmsCompanyCurrency()) ?> ' + Number(remaining).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 })
        : null;
    Swal.fire({
        title: <?= json_encode(t('Convert to Supplier Invoice?')) ?>,
        text: remTxt
            ? tFormat(<?= json_encode(t('A new received invoice (status: Pending) for the remaining balance of {0} will be created and linked to this PO.')) ?>, remTxt)
            : <?= json_encode(t("A new received invoice (status: Pending) will be created pre-filled with this PO's items and linked back to this PO.")) ?>,
        icon: 'question',
        showCancelButton: true,
        confirmButtonColor: '#198754',
        confirmButtonText: <?= json_encode(t('Yes, Convert')) ?>,
        cancelButtonText: <?= json_encode(t('Cancel')) ?>
    }).then(result => {
        if (!result.isConfirmed) return;
        $.post('<?= buildUrl('api/account/po_to_supplier_invoice.php') ?>', { po_id: poId }, function(res) {
            if (res.success) {
                Swal.fire({
                    icon: 'success',
                    title: <?= json_encode(t('Invoice Created')) ?>,
                    html: tFormat(<?= json_encode(t('Invoice <strong>{0}</strong> created as Pending.<br><a href="{1}" class="btn btn-sm btn-outline-primary mt-2"><i class="bi bi-list me-1"></i>View Bills</a>')) ?>, res.invoice_ref, <?= json_encode(getUrl('received_invoices')) ?>),
                    showConfirmButton: true,
                    confirmButtonText: <?= json_encode(t('OK')) ?>
                });
            } else {
                Swal.fire({ icon: 'error', title: <?= json_encode(t('Error')) ?>, text: res.message });
            }
        }, 'json').fail(function() {
            Swal.fire({ icon: 'error', title: <?= json_encode(t('Error')) ?>, text: <?= json_encode(t('Server error. Please try again.')) ?> });
        });
    });
}
</script>

<?php includeFooter(); ?>
