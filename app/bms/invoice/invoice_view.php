<?php
// File: invoice_view.php
require_once __DIR__ . '/../../../roots.php';
require_once __DIR__ . '/../../../core/permissions.php';
require_once __DIR__ . '/../../../core/workflow.php';
require_once __DIR__ . '/../../../core/warehouse_scope.php';
require_once __DIR__ . '/../../../core/invoice_payments.php';   // this invoice's own share of each payment

// Check permissions
if (!isAuthenticated()) {
    header("Location: " . getUrl('login'));
    exit();
}

// Phase 5a — enforce view permission on invoice detail
autoEnforcePermission('invoices');

// Three-approval workflow capabilities (mirrored to JS below)
$inv_can_review       = canReview('invoices');
$inv_can_approve      = canApprove('invoices');
$inv_can_void_payment = canEdit('invoices');
$inv_can_revert       = canEdit('invoices');
$inv_is_admin         = isAdmin();

// Get Invoice ID
$invoice_id = isset($_GET['id']) ? intval($_GET['id']) : 0;

// Phase C — block viewing invoices on projects not in user scope (HTML-safe)
assertScopeForRecordHtml('invoices', 'invoice_id', $invoice_id);

if ($invoice_id <= 0) {
    bmsFlashRedirect(getUrl('invoices'), 'error', t('Invalid Invoice ID'));
    exit();
}

// Fetch Invoice Details
global $pdo;
$stmt = $pdo->prepare("
    SELECT
        i.*,
        c.customer_name,
        c.company_name,
        c.email as customer_email,
        c.phone as customer_phone,
        c.address as customer_address,
        p.project_name,
        w.warehouse_name,
        u.username as created_by_name,
        CONCAT_WS(' ', u.first_name, u.last_name) as created_by_full_name,
        u.user_role as created_by_role
    FROM invoices i
    LEFT JOIN customers c ON i.customer_id = c.customer_id
    LEFT JOIN projects p ON i.project_id = p.project_id
    LEFT JOIN warehouses w ON i.warehouse_id = w.warehouse_id
    LEFT JOIN users u ON i.created_by = u.user_id
    WHERE i.invoice_id = ?
");
$stmt->execute([$invoice_id]);
$invoice = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$invoice) {
    bmsFlashRedirect(getUrl('invoices'), 'error', t('Invoice Not Found'));
    exit();
}

// Phase 6 (pos_upgrade_plan.md): gate directly on warehouse scope, not just
// project — a user granted only some of a project's warehouses shouldn't be
// able to open an invoice drawn from a different one.
if (!empty($invoice['warehouse_id']) && !userCan('warehouse', (int)$invoice['warehouse_id'])) {
    if (!headers_sent()) http_response_code(403);
    die(t('Access denied: this warehouse is not in your assigned scope.'));
}

// Edit/Delete gating per three_approval.md: once approved, only admin can edit.
// A partially or fully paid invoice is never editable (even for admins) — the
// recorded payments already reference these totals/line items, so changing
// them would desync the invoice from its payment/ledger history.
$inv_can_edit_now   = canEdit('invoices')   && canEditDocument($invoice['status'], $inv_is_admin) && floatval($invoice['paid_amount']) <= 0;
$inv_can_delete_now = canDelete('invoices') && ($invoice['status'] === 'pending' || $inv_is_admin);

// Audit-panel data
$creator_label = trim($invoice['created_by_full_name'] ?? '');
if ($creator_label === '') $creator_label = $invoice['created_by_name'] ?? '';
$wf = [
    'created_by_name'  => $creator_label,
    'created_by_role'  => $invoice['created_by_role'] ?? '',
    'created_at'       => $invoice['created_at'] ?? '',
    'reviewed_by_name' => $invoice['reviewed_by_name'] ?? '',
    'reviewed_by_role' => $invoice['reviewed_by_role'] ?? '',
    'reviewed_at'      => $invoice['reviewed_at']      ?? '',
    'approved_by_name' => $invoice['approved_by_name'] ?? '',
    'approved_by_role' => $invoice['approved_by_role'] ?? '',
    'approved_at'      => $invoice['approved_at']      ?? '',
    '_status'          => $invoice['status'],
];

// Fetch Invoice Items
$stmtItems = $pdo->prepare("
    SELECT * 
    FROM invoice_items 
    WHERE invoice_id = ?
");
$stmtItems->execute([$invoice_id]);
$invoiceItems = $stmtItems->fetchAll(PDO::FETCH_ASSOC);

// Fetch Payments — every payment with money on THIS invoice, single or split across
// several invoices (Receive Payment), each with this invoice's own share
// (applied_amount) and the cash/bank account it was received into.
$payments = invoicePaymentRows($pdo, (int)$invoice_id);

// Sprint 4: Fetch Payment Attachments (of those same payments)
$paymentAttachments = [];
if ($payments) {
    $payIds = implode(',', array_map('intval', array_column($payments, 'payment_id')));
    $paymentAttachments = $pdo->query("
        SELECT pa.*, p.payment_date, p.reference_number
        FROM payment_attachments pa
        JOIN payments p ON pa.payment_id = p.payment_id
        WHERE p.payment_id IN ($payIds)
        ORDER BY p.payment_date DESC, pa.uploaded_at DESC
    ")->fetchAll(PDO::FETCH_ASSOC);
}

// BJP's install only: EFD / VFD receipts for a customer that has a company on the system
// (they appear on that company's Billing page → Receipts).
require_once __DIR__ . '/../../../core/customer_documents.php';
$efdShow = false; $efdReceipts = []; $efdCanAdd = false;
if (isPlatformVendorContext() && vlTenantsOfCustomer((int)$invoice['customer_id'])) {
    $efdShow = true;
    $efdReceipts = cdEfdForInvoice($pdo, $invoice_id);
    $efdCanAdd = canEdit('invoices') && cdFindDocument($pdo, 'invoice', $invoice_id, (int)$invoice['customer_id']) !== null;
}
$efdCanDelete = canDelete('invoices');

// Fetch linked SO order number for sidebar
$so_order_number = null;
if (!empty($invoice['order_id'])) {
    $soNumStmt = $pdo->prepare("SELECT order_number FROM sales_orders WHERE sales_order_id = ?");
    $soNumStmt->execute([$invoice['order_id']]);
    $so_order_number = $soNumStmt->fetchColumn() ?: null;
}

// Fetch linked outbound DN / Customer LPO reference numbers (optional traceability)
$dn_reference_number = null;
if (!empty($invoice['delivery_id'])) {
    $dnNumStmt = $pdo->prepare("SELECT delivery_number FROM deliveries WHERE delivery_id = ?");
    $dnNumStmt->execute([$invoice['delivery_id']]);
    $dn_reference_number = $dnNumStmt->fetchColumn() ?: null;
}
$lpo_reference_number = null;
if (!empty($invoice['customer_lpo_id'])) {
    $lpoNumStmt = $pdo->prepare("SELECT lpo_number FROM customer_lpos WHERE lpo_id = ?");
    $lpoNumStmt->execute([$invoice['customer_lpo_id']]);
    $lpo_reference_number = $lpoNumStmt->fetchColumn() ?: null;
}

// Check projects setting — $enable_projects reflects BOTH the superadmin's
// platform grant AND the tenant's own "Enable Projects Module" setting; see
// projectsModuleActive() (core/project_scope.php).
$enable_projects = projectsModuleActive() ? 1 : 0;

// Page Title
$page_title = "Invoice #" . $invoice['invoice_number'];
includeHeader();
?>

<div class="container-fluid mt-4">
    <!-- Header -->
    <div class="d-flex justify-content-between align-items-center mb-4 bms-wrap-mobile">
        <div>
            <h1 class="h3 mb-0 text-gray-800"><?= htmlspecialchars(t('Invoice Details')) ?></h1>
            <p class="text-muted mb-0"><?= htmlspecialchars(t('View details for Invoice #')) ?><?= caseFormat($invoice['invoice_number']) ?></p>
        </div>
        <div class="d-flex gap-2 bms-wrap-mobile">
            <a href="<?= getUrl('invoices') ?>" class="btn btn-outline-primary">
                <i class="bi bi-arrow-left"></i> <?= htmlspecialchars(t('Back to List')) ?>
            </a>
            <?php if ($enable_projects && !empty($invoice['project_id'])): ?>
                <a href="<?= getUrl('project_view') ?>?id=<?= $invoice['project_id'] ?>" class="btn btn-outline-primary">
                    <i class="bi bi-kanban"></i> <?= htmlspecialchars(t('Back to Project')) ?>
                </a>
            <?php endif; ?>
            <?php if ($inv_can_edit_now): ?>
                <a href="<?= getUrl('invoice_edit') ?>?id=<?= $invoice['invoice_id'] ?>" class="btn btn-primary">
                    <i class="bi bi-pencil"></i> <?= htmlspecialchars(t('Edit Invoice')) ?>
                </a>
            <?php endif; ?>
            <div class="btn-group shadow-sm">
                <button onclick="printInvoiceDoc()" class="btn btn-outline-primary btn-sm px-3">
                    <i class="bi bi-printer me-1"></i> <?= htmlspecialchars(t('Print Invoice')) ?>
                </button>
                <button type="button" class="btn btn-outline-primary btn-sm dropdown-toggle dropdown-toggle-split" data-bs-toggle="dropdown" aria-expanded="false">
                    <span class="visually-hidden"><?= htmlspecialchars(t('Toggle Dropdown')) ?></span>
                </button>
                <ul class="dropdown-menu dropdown-menu-end">
                    <li><h6 class="dropdown-header"><?= htmlspecialchars(t('Print Template')) ?></h6></li>
                    <li><a class="dropdown-item" href="#" onclick="printInvoiceDoc('standard'); return false;"><i class="bi bi-check2 me-2"></i><?= htmlspecialchars(t('Standard (default)')) ?></a></li>
                    <li><a class="dropdown-item" href="#" onclick="printInvoiceDoc('summit'); return false;"><?= t('Summit') ?></a></li>
                    <li><a class="dropdown-item" href="#" onclick="printInvoiceDoc('wave'); return false;"><?= t('Wave') ?></a></li>
                    <li><a class="dropdown-item" href="#" onclick="printInvoiceDoc('onyx'); return false;"><?= t('Onyx') ?></a></li>
                </ul>
            </div>
            <?php
            // Three-approval sequential action buttons (parallel — only the
            // one matching current status is active; the other is disabled).
            $inv_in_workflow = in_array($invoice['status'], ['pending','reviewed'], true);
            if ($inv_in_workflow && $inv_can_review):
                if ($invoice['status'] === 'pending'):
            ?>
                <button type="button" id="btnReviewInvoice" class="btn btn-primary fw-bold" onclick="reviewThisInvoice()">
                    <i class="bi bi-check2 me-1"></i> <?= htmlspecialchars(t('Mark Reviewed')) ?>
                </button>
            <?php else: ?>
                <button type="button" class="btn btn-outline-secondary" disabled title="<?= htmlspecialchars(t('Already reviewed')) ?>">
                    <i class="bi bi-check2 me-1"></i> <?= htmlspecialchars(t('Mark Reviewed')) ?>
                </button>
            <?php
                endif;
            endif;
            if ($inv_in_workflow && $inv_can_approve):
                if ($invoice['status'] === 'reviewed'):
            ?>
                <button type="button" id="btnApproveInvoice" class="btn btn-success fw-bold" onclick="approveThisInvoice()">
                    <i class="bi bi-check-circle me-1"></i> <?= htmlspecialchars(t('Approve')) ?>
                </button>
            <?php else: ?>
                <button type="button" class="btn btn-outline-secondary" disabled title="<?= htmlspecialchars(t('Must be reviewed before approval')) ?>">
                    <i class="bi bi-check-circle me-1"></i> <?= htmlspecialchars(t('Approve')) ?>
                </button>
            <?php
                endif;
            endif;
            ?>
            <?php if (in_array($invoice['status'], ['approved','overdue','partial'], true) && $invoice['balance_due'] > 0): ?>
                <a href="<?= getUrl('payment_create') ?>?invoice=<?= $invoice['invoice_id'] ?>" class="btn btn-success">
                    <i class="bi bi-cash-coin"></i> <?= htmlspecialchars(t('Record Payment')) ?>
                </a>
            <?php endif; ?>
            <?php if ($inv_can_revert && in_array($invoice['status'], ['reviewed','approved'], true)): ?>
                <button type="button" class="btn btn-outline-warning" onclick="revertToPending(<?= $invoice['invoice_id'] ?>, '<?= addslashes($invoice['invoice_number']) ?>', '<?= $invoice['status'] ?>')">
                    <i class="bi bi-arrow-counterclockwise me-1"></i> <?= htmlspecialchars(t('Send Back to Pending')) ?>
                </button>
            <?php endif; ?>
            <?php if ($inv_can_revert && in_array($invoice['status'], ['pending','reviewed','approved','overdue','partial'], true)): ?>
                <button type="button" class="btn btn-outline-danger" onclick="cancelInvoice(<?= $invoice['invoice_id'] ?>, '<?= addslashes($invoice['invoice_number']) ?>', '<?= $invoice['status'] ?>')">
                    <i class="bi bi-x-circle me-1"></i> <?= htmlspecialchars(t('Cancel Invoice')) ?>
                </button>
            <?php endif; ?>
        </div>
    </div>

    <!-- Three-approval audit trail (Created / Reviewed / Approved By) -->
    <?php require ROOT_DIR . '/includes/workflow_audit_panel.php'; ?>

    <!-- Status Summary Card -->
    <?php
    $status_colors = [
        'paid' => ['bg' => 'success', 'hex' => '#198754'],
        'partial' => ['bg' => 'primary', 'hex' => '#0d6efd'],
        'sent' => ['bg' => 'info', 'hex' => '#0dcaf0'],
        'overdue' => ['bg' => 'danger', 'hex' => '#dc3545'],
        'draft' => ['bg' => 'secondary', 'hex' => '#6c757d'],
        'pending' => ['bg' => 'warning', 'hex' => '#ffc107']
    ];
    $curr_status = $invoice['status'];
    $st = isset($status_colors[$curr_status]) ? $status_colors[$curr_status] : ['bg' => 'warning', 'hex' => '#ffc107'];
    ?>
    <div class="card shadow-sm mb-4 border-0" style="border-left: 6px solid <?= $st['hex'] ?> !important;">
        <div class="card-body py-3">
            <div class="row align-items-center">
                <div class="col-md-6 border-end">
                    <div class="d-flex align-items-center">
                        <div class="bg-<?= $st['bg'] ?> bg-opacity-10 p-2 rounded-circle me-3">
                            <i class="bi bi-info-circle-fill text-<?= $st['bg'] ?> fs-4"></i>
                        </div>
                        <div>
                            <p class="text-muted small mb-0 text-uppercase fw-bold"><?= htmlspecialchars(t('Invoice Status')) ?></p>
                            <h4 class="fw-bold mb-0 text-<?= $st['bg'] ?>"><?= strtoupper(str_replace('_', ' ', $invoice['status'])) ?></h4>
                        </div>
                    </div>
                </div>
                <div class="col-md-6 ps-md-4">
                    <?php
                    $inv_gt  = floatval($invoice['grand_total']);
                    $inv_pa  = floatval($invoice['paid_amount']);
                    $inv_bd  = floatval($invoice['balance_due']);
                    $inv_pct = $inv_gt > 0 ? min(100, round($inv_pa / $inv_gt * 100)) : 0;
                    if ($inv_pct >= 100)     { $pay_chip = '<span class="badge bg-success">' . t('Fully Paid') . '</span>';        $pay_bar = 'bg-success'; }
                    elseif ($inv_pct > 0)   { $pay_chip = '<span class="badge bg-warning text-dark">' . t('Partial') . '</span>'; $pay_bar = 'bg-warning'; }
                    else                    { $pay_chip = '<span class="badge bg-danger">' . t('Unpaid') . '</span>';              $pay_bar = 'bg-danger';  }
                    ?>
                    <div class="d-flex align-items-start gap-3">
                        <div class="bg-primary bg-opacity-10 p-2 rounded-circle flex-shrink-0">
                            <i class="bi bi-cash-stack text-primary fs-4"></i>
                        </div>
                        <div class="flex-grow-1">
                            <div class="d-flex justify-content-between align-items-center mb-1">
                                <p class="text-muted small mb-0 text-uppercase fw-bold"><?= htmlspecialchars(t('Payment')) ?></p>
                                <?= $pay_chip ?>
                            </div>
                            <div class="progress mb-1" style="height:6px;">
                                <div class="progress-bar <?= $pay_bar ?>" style="width:<?= $inv_pct ?>%"></div>
                            </div>
                            <div class="d-flex justify-content-between" style="font-size:0.72rem;">
                                <span class="text-success font-monospace fw-semibold"><?= number_format($inv_pa, 2) ?> collected</span>
                                <span class="<?= $inv_bd > 0 ? 'text-danger' : 'text-success' ?> font-monospace fw-semibold"><?= number_format($inv_bd, 2) ?> left</span>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="row">
        <!-- Main Invoice Info -->
        <div class="col-lg-8">
            <div class="card shadow-sm mb-4 border-0">
                <div class="card-header bg-white py-3 border-bottom">
                    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2">
                        <h5 class="mb-0 fw-bold text-success"><i class="bi bi-list-check"></i> <?= htmlspecialchars(t('Invoice Items')) ?></h5>
                        <div class="d-flex gap-1 flex-wrap align-items-center">
                            <?php
                            $kpi_count = count($invoiceItems);
                            $kpi_units = array_sum(array_column($invoiceItems, 'quantity'));
                            ?>
                            <span class="badge bg-secondary bg-opacity-10 text-secondary border" style="font-size:0.68rem;"><?= $kpi_count ?> item<?= $kpi_count != 1 ? 's' : '' ?></span>
                            <span class="badge bg-info bg-opacity-10 text-info border" style="font-size:0.68rem;"><?= number_format($kpi_units, 0) ?> units</span>
                            <?php if (floatval($invoice['tax_amount']) > 0): ?>
                            <span class="badge bg-warning bg-opacity-10 text-warning border font-monospace" style="font-size:0.68rem;"><?= htmlspecialchars(t('Tax')) ?> <?= number_format($invoice['tax_amount'], 2) ?></span>
                            <?php endif; ?>
                            <span class="badge bg-success bg-opacity-10 text-success border font-monospace" style="font-size:0.68rem;"><?= caseFormat($invoice['currency']) ?> <?= number_format($invoice['grand_total'], 2) ?></span>
                        </div>
                        <span class="text-muted small"><?= htmlspecialchars(t('Issued:')) ?> <?= date('M d, Y', strtotime($invoice['invoice_date'])) ?></span>
                    </div>
                </div>
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0 bms-cards-mobile">
                            <thead class="bg-light text-secondary small text-uppercase">
                                <tr>
                                    <th class="ps-4 py-3"><?= htmlspecialchars(t('Item Description')) ?></th>
                                    <th class="text-center py-3"><?= htmlspecialchars(t('Qty')) ?></th>
                                    <th class="text-end py-3"><?= htmlspecialchars(t('Unit Price')) ?></th>
                                    <th class="text-end py-3"><?= htmlspecialchars(t('Tax')) ?></th>
                                    <th class="text-end pe-4 py-3"><?= htmlspecialchars(t('Total')) ?></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php 
                                $subtotal = 0;
                                $total_tax = 0;
                                foreach ($invoiceItems as $item): 
                                    $item_subtotal = $item['quantity'] * $item['unit_price'];
                                    $item_tax = $item_subtotal * ($item['tax_rate'] / 100);
                                    $item_total = $item_subtotal + $item_tax;
                                    
                                    $subtotal += $item_subtotal;
                                    $total_tax += $item_tax;
                                ?>
                                <tr>
                                    <td class="ps-4">
                                        <div class="fw-bold text-dark"><?= caseFormat($item['product_name']) ?></div><?php if (!empty($item['description'])): ?><div class="small text-muted"><?= htmlspecialchars($item['description']) ?></div><?php endif; ?>
                                    </td>
                                    <td class="text-center">
                                        <span class="badge bg-light text-dark border"><?= $item['quantity'] ?></span>
                                        <small class="text-muted"><?= caseFormat($item['unit']) ?></small>
                                    </td>
                                    <td class="text-end font-monospace"><?= number_format($item['unit_price'], 2) ?></td>
                                    <td class="text-end text-muted small"><?= $item['tax_rate'] ?>%</td>
                                    <td class="text-end pe-4 fw-bold font-monospace"><?= number_format($item_total, 2) ?></td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                            <tfoot class="bg-light">
                                <tr>
                                    <td colspan="4" class="text-end text-muted pt-3"><?= htmlspecialchars(t('Subtotal:')) ?></td>
                                    <td class="text-end pe-4 font-monospace pt-3"><?= number_format($subtotal, 2) ?></td>
                                </tr>
                                <tr>
                                    <td colspan="4" class="text-end text-muted"><?= t('VAT (18%):') ?></td>
                                    <td class="text-end pe-4 font-monospace"><?= number_format($invoice['tax_amount'], 2) ?></td>
                                </tr>
                                <?php if (floatval($invoice['discount_amount']) > 0): ?>
                                <tr>
                                    <td colspan="4" class="text-end text-muted"><?= htmlspecialchars(t('Discount:')) ?></td>
                                    <td class="text-end pe-4 font-monospace text-danger">-<?= number_format($invoice['discount_amount'], 2) ?></td>
                                </tr>
                                <?php endif; ?>
                                <?php if (floatval($invoice['shipping_cost']) > 0): ?>
                                <tr>
                                    <td colspan="4" class="text-end text-muted"><?= htmlspecialchars(t('Shipping:')) ?></td>
                                    <td class="text-end pe-4 font-monospace"><?= number_format($invoice['shipping_cost'], 2) ?></td>
                                </tr>
                                <?php endif; ?>
                                <tr class="border-top border-2">
                                    <td colspan="4" class="text-end fw-bold fs-5 text-dark"><?= htmlspecialchars(t('Grand Total:')) ?></td>
                                    <td class="text-end pe-4 fw-bold fs-5 text-success font-monospace">
                                        <?= number_format($invoice['grand_total'], 2) ?> <?= caseFormat($invoice['currency']) ?>
                                    </td>
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                </div>
            </div>
            
            <!-- Payment History -->
            <?php if (count($payments) > 0): ?>
            <div class="card shadow-sm mb-4 border-0">
                <div class="card-header bg-white py-3">
                    <h6 class="mb-0 fw-bold"><i class="bi bi-clock-history"></i> <?= htmlspecialchars(t('Payment History')) ?></h6>
                </div>
                <div class="card-body p-0">
                    <div class="table-responsive">
                       <table class="table table-sm table-hover mb-0">
                           <thead class="bg-light">
                               <tr>
                                   <th class="ps-4"><?= htmlspecialchars(t('Date')) ?></th>
                                   <th><?= htmlspecialchars(t('Reference')) ?></th>
                                   <th><?= htmlspecialchars(t('Received Method')) ?></th>
                                   <th class="text-end"><?= htmlspecialchars(t('Amount')) ?></th>
                                   <th class="text-end"><?= htmlspecialchars(t('Balance After')) ?></th>
                                   <?php if ($inv_can_void_payment): ?><th class="text-center pe-4"><?= htmlspecialchars(t('Action')) ?></th><?php endif; ?>
                               </tr>
                           </thead>
                           <tbody>
                               <?php
                               $running_bal   = floatval($invoice['grand_total']);
                               $total_pmt_sum = 0;
                               foreach (array_reverse($payments) as $payment):
                                   $is_completed = ($payment['status'] ?? 'completed') === 'completed';
                                   // This invoice's share — for a receipt split across several invoices
                                   // it is less than the receipt total (payment.amount).
                                   $applied  = floatval($payment['applied_amount'] ?? $payment['amount']);
                                   $split_n  = (int)($payment['split_count'] ?? 0);              // invoices this receipt paid
                                   $is_split = $split_n > 1;
                                   $is_part  = !$is_split && abs($applied - floatval($payment['amount'])) > 0.005;   // e.g. part of a deposit
                                   if ($is_completed) {
                                       $running_bal   -= $applied;
                                       $total_pmt_sum += $applied;
                                   }
                               ?>
                               <?php
                               $pmt_method_labels = [
                                   'cash'         => 'Cash',
                                   'bank_transfer'=> 'Bank Account',
                                   'check'        => 'Cheque',
                                   'mobile_money' => 'Mobile Money',
                                   'credit_card'  => 'Credit Card',
                                   'credit'       => 'Credit',
                               ];
                               // Show the cash/bank account the money went into whenever it is known.
                               if (!empty($payment['received_account_name'])) {
                                   $pmt_method_display = $payment['received_account_name'];
                               } else {
                                   $pmt_method_display = $pmt_method_labels[$payment['payment_method']] ?? ucfirst(str_replace('_', ' ', $payment['payment_method']));
                               }
                               ?>
                               <tr class="<?= !$is_completed ? 'text-muted' : '' ?>">
                                   <td class="ps-4"><?= date('M d, Y', strtotime($payment['payment_date'])) ?></td>
                                   <td>
                                       <?= caseFormat($payment['reference_number'] ?: ($payment['payment_number'] ?? '-')) ?>
                                       <?php if ($is_split): ?>
                                       <br><small class="text-muted"><i class="bi bi-diagram-2 me-1"></i><?= htmlspecialchars(strtr(t('Receipt {0}: {1} split across {2} invoices'), [
                                           '{0}' => (string)($payment['payment_number'] ?? ''),
                                           '{1}' => number_format((float)$payment['amount'], 2),
                                           '{2}' => (string)$split_n,
                                       ])) ?></small>
                                       <?php elseif ($is_part): ?>
                                       <br><small class="text-muted"><i class="bi bi-diagram-2 me-1"></i><?= htmlspecialchars(strtr(t('Part of receipt {0} ({1} in total)'), [
                                           '{0}' => (string)($payment['payment_number'] ?? ''),
                                           '{1}' => number_format((float)$payment['amount'], 2),
                                       ])) ?></small>
                                       <?php endif; ?>
                                   </td>
                                   <td><?= caseFormat($pmt_method_display) ?></td>
                                   <td class="text-end font-monospace <?= $is_completed ? 'text-success fw-bold' : 'text-decoration-line-through text-muted' ?>">
                                       <?= number_format($applied, 2) ?>
                                       <?php if (!$is_completed): ?><br><small class="badge bg-secondary fw-normal"><?= htmlspecialchars(t('Voided')) ?></small><?php endif; ?>
                                   </td>
                                   <td class="text-end font-monospace <?= $is_completed ? ($running_bal <= 0 ? 'text-success fw-bold' : 'text-warning fw-semibold') : 'text-muted' ?>">
                                       <?= $is_completed ? number_format(max(0, $running_bal), 2) : '—' ?>
                                   </td>
                                   <?php if ($inv_can_void_payment): ?>
                                   <td class="text-center pe-4">
                                       <?php if ($is_completed): ?>
                                       <button class="btn btn-sm btn-outline-danger py-0 px-2" onclick="voidPayment(<?= (int)$payment['payment_id'] ?>, <?= htmlspecialchars(json_encode((string)($payment['reference_number'] ?: ($payment['payment_number'] ?? ''))), ENT_QUOTES) ?>, <?= $is_split ? $split_n : 0 ?>)">
                                           <i class="bi bi-x-octagon me-1"></i><?= htmlspecialchars(t('Void')) ?>
                                       </button>
                                       <?php else: ?>
                                       <span class="text-muted small">—</span>
                                       <?php endif; ?>
                                   </td>
                                   <?php endif; ?>
                               </tr>
                               <?php endforeach; ?>
                           </tbody>
                           <tfoot class="bg-light">
                               <tr>
                                   <td colspan="3" class="ps-4 text-end fw-bold text-muted"><?= htmlspecialchars(t('Total Paid:')) ?></td>
                                   <td class="text-end font-monospace fw-bold text-success"><?= number_format($total_pmt_sum, 2) ?></td>
                                   <td class="<?= $inv_can_void_payment ? '' : 'pe-4' ?>"></td>
                                   <?php if ($inv_can_void_payment): ?><td class="pe-4"></td><?php endif; ?>
                               </tr>
                           </tfoot>
                       </table> 
                    </div>
                </div>
            </div>
            <?php endif; ?>

            <!-- Notes Section -->
            <?php if (!empty($invoice['notes'])): ?>
            <div class="card shadow-sm mb-4 border-0">
                <div class="card-header bg-white py-3">
                    <h6 class="mb-0 fw-bold"><?= htmlspecialchars(t('Notes')) ?></h6>
                </div>
                <div class="card-body">
                    <p class="mb-0 text-muted"><?= nl2br(caseFormat($invoice['notes'])) ?></p>
                </div>
            </div>
            <?php endif; ?>

            <!-- Terms & Conditions -->
            <?php if (!empty($invoice['terms_conditions'])): ?>
            <div class="card shadow-sm mb-4 border-0">
                <div class="card-header bg-white py-3">
                    <h6 class="mb-0 fw-bold"><i class="bi bi-file-text me-1"></i><?= htmlspecialchars(t('Terms & Conditions')) ?></h6>
                </div>
                <div class="card-body">
                    <p class="mb-0 text-muted small"><?= nl2br(caseFormat($invoice['terms_conditions'])) ?></p>
                </div>
            </div>
            <?php endif; ?>
        </div>

        <!-- Sidebar Info -->
        <div class="col-lg-4">
            <!-- Customer Info -->
            <div class="card shadow-sm mb-4 border-0">
                <div class="card-header bg-white py-3">
                    <h6 class="mb-0 fw-bold"><i class="bi bi-building"></i> <?= htmlspecialchars(t('Customer Information')) ?></h6>
                </div>
                <div class="card-body">
                    <h5 class="fw-bold mb-1 text-dark"><?= caseFormat($invoice['customer_name']) ?></h5>
                    <?php if (!empty($invoice['company_name'])): ?>
                        <div class="text-muted mb-2"><?= caseFormat($invoice['company_name']) ?></div>
                    <?php endif; ?>
                    
                    <hr class="my-3">
                    
                    <?php if (!empty($invoice['customer_email'])): ?>
                        <div class="d-flex mb-2 align-items-center">
                            <i class="bi bi-envelope text-muted me-2"></i>
                            <span class="text-truncate"><?= caseFormat($invoice['customer_email']) ?></span>
                        </div>
                    <?php endif; ?>
                    
                    <?php if (!empty($invoice['customer_phone'])): ?>
                        <div class="d-flex mb-2 align-items-center">
                            <i class="bi bi-telephone text-muted me-2"></i>
                            <span><?= caseFormat($invoice['customer_phone']) ?></span>
                        </div>
                    <?php endif; ?>
                    
                    <?php if (!empty($invoice['customer_address'])): ?>
                        <div class="d-flex mb-2">
                            <i class="bi bi-geo-alt text-muted me-2 mt-1"></i>
                            <span><?= nl2br(caseFormat($invoice['customer_address'])) ?></span>
                        </div>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Invoice Info -->
            <div class="card shadow-sm mb-4 border-0">
                <div class="card-header bg-white py-3">
                    <h6 class="mb-0 fw-bold"><i class="bi bi-info-circle"></i> <?= htmlspecialchars(t('Invoice Info')) ?></h6>
                </div>
                <div class="card-body">
                    <div class="d-flex justify-content-between mb-2 border-bottom pb-2">
                        <span class="text-muted"><?= htmlspecialchars(t('Invoice Date:')) ?></span>
                        <span class="fw-medium"><?= date('M d, Y', strtotime($invoice['invoice_date'])) ?></span>
                    </div>
                    
                    <?php
                    $due_ts      = strtotime($invoice['due_date']);
                    $today_ts    = strtotime(date('Y-m-d'));
                    $inv_overdue = $due_ts < $today_ts && floatval($invoice['balance_due']) > 0 && !in_array($invoice['status'], ['paid','cancelled']);
                    $overdue_days = $inv_overdue ? (int)(($today_ts - $due_ts) / 86400) : 0;
                    ?>
                    <div class="d-flex justify-content-between mb-2 border-bottom pb-2">
                        <span class="text-muted"><?= htmlspecialchars(t('Due Date:')) ?></span>
                        <span>
                            <span class="fw-medium <?= $inv_overdue ? 'text-danger' : '' ?>"><?= date('M d, Y', $due_ts) ?></span>
                            <?php if ($inv_overdue): ?>
                            <span class="badge bg-danger ms-1" style="font-size:0.6rem;"><?= htmlspecialchars(t('Overdue')) ?> <?= $overdue_days ?>d</span>
                            <?php endif; ?>
                        </span>
                    </div>

                    <?php if (!empty($invoice['order_id'])): ?>
                    <div class="d-flex justify-content-between mb-2 border-bottom pb-2">
                        <span class="text-muted"><?= htmlspecialchars(t('Sales Order:')) ?></span>
                        <a href="<?= getUrl('sales_order_view') ?>?id=<?= $invoice['order_id'] ?>" class="text-decoration-none fw-medium">
                            <?= caseFormat($so_order_number ?: t('View Order')) ?> <i class="bi bi-box-arrow-up-right small"></i>
                        </a>
                    </div>
                    <?php endif; ?>

                    <?php if (!empty($invoice['delivery_id'])): ?>
                    <div class="d-flex justify-content-between mb-2 border-bottom pb-2">
                        <span class="text-muted"><?= htmlspecialchars(t('DN Ref:')) ?></span>
                        <a href="<?= getUrl('dn_view') ?>?id=<?= $invoice['delivery_id'] ?>" class="text-decoration-none fw-medium">
                            <?= caseFormat($dn_reference_number ?: t('View DN')) ?> <i class="bi bi-box-arrow-up-right small"></i>
                        </a>
                    </div>
                    <?php endif; ?>

                    <?php if (!empty($invoice['customer_lpo_id'])): ?>
                    <div class="d-flex justify-content-between mb-2 border-bottom pb-2">
                        <span class="text-muted"><?= htmlspecialchars(t('LPO Ref:')) ?></span>
                        <a href="<?= getUrl('lpo_view') ?>?id=<?= $invoice['customer_lpo_id'] ?>" class="text-decoration-none fw-medium">
                            <?= caseFormat($lpo_reference_number ?: t('View LPO')) ?> <i class="bi bi-box-arrow-up-right small"></i>
                        </a>
                    </div>
                    <?php endif; ?>

                    <?php if (!empty($invoice['project_name'])): ?>
                    <div class="d-flex justify-content-between mb-2 border-bottom pb-2">
                        <span class="text-muted"><?= htmlspecialchars(t('Project:')) ?></span>
                        <span class="fw-medium text-primary"><?= caseFormat($invoice['project_name']) ?></span>
                    </div>
                    <?php endif; ?>

                    <?php if (!empty($invoice['warehouse_name'])): ?>
                    <div class="d-flex justify-content-between mb-2 border-bottom pb-2">
                        <span class="text-muted"><?= htmlspecialchars(t('Warehouse:')) ?></span>
                        <span class="fw-medium text-success"><?= caseFormat($invoice['warehouse_name']) ?></span>
                    </div>
                    <?php endif; ?>

                    <?php if (!empty($invoice['payment_terms'])): ?>
                    <div class="d-flex justify-content-between mb-2 border-bottom pb-2">
                        <span class="text-muted"><?= htmlspecialchars(t('Payment Terms:')) ?></span>
                        <span class="fw-medium"><?= caseFormat(ucwords(str_replace('_', ' ', $invoice['payment_terms']))) ?></span>
                    </div>
                    <?php endif; ?>
                    <div class="d-flex justify-content-between mb-0">
                        <span class="text-muted"><?= htmlspecialchars(t('Created By:')) ?></span>
                        <span class="fw-medium"><?= caseFormat($invoice['created_by_name'] ?? 'N/A') ?></span>
                    </div>
                </div>
            </div>
            
            <!-- Summary Stats -->
            <div class="card shadow-sm border-0 bg-light">
                <div class="card-body">
                    <div class="d-flex justify-content-between mb-2">
                        <span><?= htmlspecialchars(t('Total Amount:')) ?></span>
                        <span class="fw-bold"><?= number_format($invoice['grand_total'], 2) ?></span>
                    </div>
                    <div class="d-flex justify-content-between mb-2 text-success">
                        <span><?= htmlspecialchars(t('Paid Amount:')) ?></span>
                        <span class="fw-bold">-<?= number_format($invoice['paid_amount'], 2) ?></span>
                    </div>
                    <hr>
                    <div class="d-flex justify-content-between mb-0 fs-5 pb-1">
                        <span class="fw-bold text-danger"><?= htmlspecialchars(t('Balance Due:')) ?></span>
                        <span class="fw-bold text-danger"><?= number_format($invoice['balance_due'], 2) ?></span>
                    </div>
                </div>
            </div>

            <!-- Payment Attachments (Sprint 4) - d-print-none for printing -->
            <?php if (count($paymentAttachments) > 0): ?>
            <div class="card shadow-sm mt-4 border-0 d-print-none">
                <div class="card-header bg-white py-3">
                    <h6 class="mb-0 fw-bold"><i class="bi bi-paperclip"></i> <?= htmlspecialchars(t('Payment Documents')) ?></h6>
                </div>
                <div class="card-body p-2">
                    <div class="d-grid gap-2">
                        <?php foreach ($paymentAttachments as $att): ?>
                            <a href="<?= buildUrl($att['file_path']) ?>" target="_blank" 
                               class="btn btn-sm btn-outline-primary d-flex align-items-center justify-content-between p-2 text-decoration-none shadow-sm text-start">
                                <div class="text-truncate me-2">
                                    <i class="bi bi-file-earmark-pdf me-1"></i> 
                                    <span class="fw-bold small"><?= caseFormat($att['file_name']) ?></span>
                                    <div class="text-muted" style="font-size: 0.7rem;">
                                        <?= htmlspecialchars(t('Ref:')) ?> <?= caseFormat($att['reference_number'] ?: date('d/m/Y', strtotime($att['payment_date']))) ?>
                                    </div>
                                </div>
                                <i class="bi bi-eye"></i>
                            </a>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>
            <?php endif; ?>

            <?php if ($efdShow): ?>
            <div class="card shadow-sm mt-4 border-0 d-print-none" id="efdCard">
                <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center">
                    <h6 class="mb-0 fw-bold"><i class="bi bi-receipt"></i> <?= t('EFD / VFD Receipts') ?></h6>
                    <?php if ($efdCanAdd): ?>
                    <button type="button" class="btn btn-sm btn-primary" data-bs-toggle="modal" data-bs-target="#efdModal"><i class="bi bi-upload me-1"></i><?= t('Upload') ?></button>
                    <?php endif; ?>
                </div>
                <div class="card-body p-2">
                    <p class="small text-muted px-1 mb-2"><?= t('The customer sees these on their Billing page (Receipts) and is emailed when one is added.') ?></p>
                    <?php if (!$efdReceipts): ?>
                        <div class="small text-muted text-center py-2"><?= $efdCanAdd ? t('No receipt yet.') : t('No receipt yet. Approve the invoice to add one.') ?></div>
                    <?php endif; ?>
                    <div class="d-grid gap-2">
                        <?php foreach ($efdReceipts as $rc): ?>
                        <div class="d-flex align-items-center justify-content-between border rounded p-2">
                            <a href="<?= buildUrl('api/account/view_efd_receipt.php') ?>?id=<?= (int)$rc['receipt_id'] ?>" target="_blank" rel="noopener" class="text-decoration-none text-truncate me-2">
                                <i class="bi bi-file-earmark-text me-1"></i>
                                <span class="fw-bold small"><?= safe_output($rc['receipt_number'] ?: $rc['file_name']) ?></span>
                                <div class="text-muted" style="font-size:.7rem"><?= safe_output($rc['receipt_date'] ? date('d/m/Y', strtotime($rc['receipt_date'])) : '') ?> · <?= safe_output(date('d/m/Y H:i', strtotime($rc['uploaded_at']))) ?></div>
                            </a>
                            <?php if ($efdCanDelete): ?>
                            <button type="button" class="btn btn-sm btn-outline-danger efd-del" data-id="<?= (int)$rc['receipt_id'] ?>" title="<?= t('Remove') ?>"><i class="bi bi-trash"></i></button>
                            <?php endif; ?>
                        </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<?php if ($efdShow && $efdCanAdd): ?>
<div class="modal fade" id="efdModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header bg-primary text-white">
                <h5 class="modal-title"><i class="bi bi-receipt me-1"></i> <?= t('Upload EFD / VFD receipt') ?></h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <form id="efdForm" autocomplete="off" enctype="multipart/form-data">
                <div class="modal-body">
                    <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
                    <input type="hidden" name="invoice_id" value="<?= (int)$invoice['invoice_id'] ?>">
                    <div class="mb-3">
                        <label class="form-label"><?= t('Receipt file') ?> <span class="text-danger">*</span></label>
                        <input type="file" class="form-control" name="file" accept=".pdf,.jpg,.jpeg,.png" required>
                        <div class="form-text"><?= t('PDF, JPG or PNG, up to 10 MB.') ?></div>
                    </div>
                    <div class="row g-2">
                        <div class="col-sm-6"><label class="form-label"><?= t('Receipt number') ?></label><input type="text" class="form-control" name="receipt_number" maxlength="100"></div>
                        <div class="col-sm-6"><label class="form-label"><?= t('Receipt date') ?></label><input type="date" class="form-control" name="receipt_date" value="<?= date('Y-m-d') ?>"></div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><?= t('Cancel') ?></button>
                    <button type="submit" class="btn btn-primary"><i class="bi bi-upload me-1"></i><?= t('Upload') ?></button>
                </div>
            </form>
        </div>
    </div>
</div>
<?php endif; ?>

<script>
<?php if ($efdShow): ?>
$(function () {
    $('#efdForm').on('submit', function (e) {
        e.preventDefault();
        const btn = $(this).find('[type="submit"]'), orig = btn.html();
        btn.prop('disabled', true).html('<span class="spinner-border spinner-border-sm me-1"></span>');
        $.ajax({ url: '<?= buildUrl('api/account/upload_efd_receipt.php') ?>', type: 'POST', data: new FormData(this),
                 contentType: false, processData: false, dataType: 'json' })
            .done(r => r.success ? Swal.fire({ icon: 'success', text: r.message, timer: 2500, showConfirmButton: false }).then(() => location.reload())
                                 : Swal.fire({ icon: 'error', title: <?= json_encode(t('Error')) ?>, text: r.message }))
            .fail(x => Swal.fire({ icon: 'error', title: <?= json_encode(t('Error')) ?>, text: (x.responseJSON || {}).message || <?= json_encode(t('Server error.')) ?> }))
            .always(() => btn.prop('disabled', false).html(orig));
    });
    $(document).on('click', '.efd-del', function () {
        const id = $(this).data('id');
        Swal.fire({ title: <?= json_encode(t('Remove this receipt?')) ?>, text: <?= json_encode(t('The customer will no longer see it.')) ?>, icon: 'warning',
                    showCancelButton: true, confirmButtonColor: '#dc3545', confirmButtonText: <?= json_encode(t('Yes, remove')) ?>, cancelButtonText: <?= json_encode(t('Cancel')) ?> })
        .then(x => {
            if (!x.isConfirmed) return;
            $.ajax({ url: '<?= buildUrl('api/account/delete_efd_receipt.php') ?>', type: 'POST', dataType: 'json', data: { _csrf: <?= json_encode(csrf_token()) ?>, receipt_id: id } })
                .done(r => r.success ? location.reload() : Swal.fire({ icon: 'error', title: <?= json_encode(t('Error')) ?>, text: r.message }))
                .fail(x => Swal.fire({ icon: 'error', title: <?= json_encode(t('Error')) ?>, text: (x.responseJSON || {}).message || <?= json_encode(t('Server error.')) ?> }));
        });
    });
});
<?php endif; ?>
$(document).ready(function() {
    // Log page view
    logReportAction('Viewed Invoice Details', 'User viewed invoice #<?= $invoice['invoice_number'] ?> for customer <?= addslashes($invoice['customer_name']) ?>');
    
    // Add logging to action links
    $('.btn-info').on('click', function() {
        logReportAction('Initiated Invoice Edit', 'User clicked edit for invoice #<?= $invoice['invoice_number'] ?>');
    });
    
    $('.btn-secondary').on('click', function() {
        if ($(this).find('.bi-printer').length) {
            logReportAction('Printed Invoice', 'User generated a printed report for invoice #<?= $invoice['invoice_number'] ?>');
        }
    });

    $('.btn-success').on('click', function() {
        if ($(this).find('.bi-cash-coin').length) {
            logReportAction('Initiated Payment Record', 'User clicked record payment for invoice #<?= $invoice['invoice_number'] ?>');
        }
    });
});

const INV_ID = <?= (int)$invoice['invoice_id'] ?>;

const INV_PRINT_TEMPLATES = {
    standard: '<?= getUrl('invoice_print') ?>',
    summit:   '<?= getUrl('invoice_print_summit') ?>',
    wave:     '<?= getUrl('invoice_print_wave') ?>',
    onyx:     '<?= getUrl('invoice_print_onyx') ?>'
};
function printInvoiceDoc(template) {
    const base = INV_PRINT_TEMPLATES[template] || INV_PRINT_TEMPLATES.standard;
    window.open(base + '?id=' + INV_ID, '_blank');
}

function revertToPending(invId, invNum, currentStatus) {
    const glWarning = currentStatus === 'approved'
        ? '<br><br><strong><?= htmlspecialchars(t('The GL revenue entry will be reversed')) ?></strong> (Dr Revenue / Cr AR) until the invoice is re-approved.'
        : '';
    Swal.fire({
        title: <?= tj('Send Back to Pending?') ?>,
        html: `Invoice <strong>${invNum}</strong> will return to <strong><?= htmlspecialchars(t('Pending')) ?></strong>.<br>
               The Reviewed By and Approved By stamps will be cleared.${glWarning}`,
        icon: 'warning',
        showCancelButton: true,
        confirmButtonColor: '#fd7e14',
        confirmButtonText: <?= tj('Yes, send back') ?>,
        cancelButtonText: <?= tj('Cancel') ?>
    }).then(function(result) {
        if (!result.isConfirmed) return;
        $.post('<?= buildUrl('api/account/revert_invoice_to_pending.php') ?>', { invoice_id: invId }, function(res) {
            if (res.success) {
                Swal.fire({ icon: 'success', title: <?= tj('Sent Back to Pending') ?>, text: res.message, timer: 2500, showConfirmButton: false })
                    .then(() => location.reload());
            } else {
                Swal.fire(<?= tj('Error') ?>, res.message, 'error');
            }
        }, 'json').fail(function(xhr) {
            Swal.fire(<?= tj('Error') ?>, <?= tj('Request failed (') ?> + xhr.status + '). Please try again.', 'error');
        });
    });
}

function cancelInvoice(invId, invNum, currentStatus) {
    const glNote = ['approved','overdue','partial'].includes(currentStatus)
        ? '<br><br>'+<?= tj('The GL revenue entry will be reversed and any linked Sales Order quantities will be freed.') ?>+''
        : '';
    Swal.fire({
        title: <?= tj('Cancel Invoice?') ?>,
        html: `Invoice <strong>${invNum}</strong> <?= htmlspecialchars(t('will be marked')) ?> <strong><?= htmlspecialchars(t('Cancelled')) ?></strong>.<br>
               This cannot be undone.${glNote}`,
        icon: 'warning',
        showCancelButton: true,
        confirmButtonColor: '#dc3545',
        confirmButtonText: <?= tj('Yes, cancel it') ?>,
        cancelButtonText: <?= tj('Keep Invoice') ?>
    }).then(function(result) {
        if (!result.isConfirmed) return;
        $.post('<?= buildUrl('api/account/update_invoice_status.php') ?>', { invoice_id: invId, status: 'cancelled' }, function(res) {
            if (res.success) {
                Swal.fire({ icon: 'success', title: <?= tj('Invoice Cancelled') ?>, text: res.message, timer: 2500, showConfirmButton: false })
                    .then(() => location.reload());
            } else {
                Swal.fire(<?= tj('Error') ?>, res.message, 'error');
            }
        }, 'json').fail(function(xhr) {
            Swal.fire(<?= tj('Error') ?>, <?= tj('Request failed (') ?> + xhr.status + '). Please try again.', 'error');
        });
    });
}

function voidPayment(paymentId, ref, splitCount) {
    const esc = s => $('<div>').text(s == null ? '' : s).html();
    // A receipt split across several invoices is ONE payment: voiding it restores every invoice it paid.
    const splitNote = splitCount > 1
        ? '<div class="alert alert-warning py-2 small text-start">' + esc(<?= tj('This receipt paid {0} invoices. Voiding it removes the payment from all of them.') ?>.replace('{0}', splitCount)) + '</div>'
        : '';
    Swal.fire({
        title: <?= tj('Void this payment?') ?>,
        html: (ref ? `${<?= tj('Reference:') ?>} <strong>${esc(ref)}</strong><br><br>` : '') + splitNote +
            'This will reverse the GL receipt entry, restore the invoice balance, and unwind the bank register.<br><br><strong><?= htmlspecialchars(t('This cannot be undone.')) ?></strong>',
        icon: 'warning',
        showCancelButton: true,
        confirmButtonColor: '#dc3545',
        confirmButtonText: <?= tj('Yes, void it') ?>,
        cancelButtonText: <?= tj('Cancel') ?>
    }).then(function(result) {
        if (!result.isConfirmed) return;
        $.post('<?= buildUrl('api/account/void_payment.php') ?>', { payment_id: paymentId }, function(res) {
            if (res.success) {
                Swal.fire({ icon: 'success', title: <?= tj('Payment Voided') ?>, text: res.message, timer: 2500, showConfirmButton: false })
                    .then(() => location.reload());
            } else {
                Swal.fire(<?= tj('Error') ?>, res.message, 'error');
            }
        }, 'json').fail(function(xhr) {
            Swal.fire(<?= tj('Error') ?>, <?= tj('Request failed (') ?> + xhr.status + '). Please try again.', 'error');
        });
    });
}

function reviewThisInvoice() {
    Swal.fire({ title: <?= tj('Mark as Reviewed?') ?>, text: <?= tj('Invoice will move to "Reviewed" and become approvable.') ?>, icon: 'question', showCancelButton: true, confirmButtonText: <?= tj('Yes, mark reviewed') ?>, confirmButtonColor: '#0d6efd' }).then(function(result) {
        if (!result.isConfirmed) return;
        $.post('<?= buildUrl('api/account/review_invoice.php') ?>', { invoice_id: INV_ID }, function(res) {
            if (res.success) {
                Swal.fire({ icon: 'success', title: <?= tj('Reviewed!') ?>, text: res.message, timer: 1800, showConfirmButton: false })
                    .then(() => location.reload());
            } else { Swal.fire(<?= tj('Error') ?>, res.message, 'error'); }
        }, 'json');
    });
}

function approveThisInvoice() {
    Swal.fire({ title: <?= tj('Approve this Invoice?') ?>, text: <?= tj('Status will change to Approved.') ?>, icon: 'question', showCancelButton: true, confirmButtonText: <?= tj('Yes, approve it!') ?>, confirmButtonColor: '#198754' }).then(function(result) {
        if (!result.isConfirmed) return;
        $.post('<?= buildUrl('api/account/approve_invoice.php') ?>', { invoice_id: INV_ID }, function(res) {
            if (res.success) {
                Swal.fire({ icon: 'success', title: <?= tj('Approved!') ?>, text: res.message, timer: 2000, showConfirmButton: false })
                    .then(() => location.reload());
            } else { Swal.fire(<?= tj('Error') ?>, res.message, 'error'); }
        }, 'json');
    });
}
</script>

<?php
function get_status_color($status) {
    switch ($status) {
        case 'paid': return 'success';
        case 'partial': return 'primary';
        case 'sent': return 'info';
        case 'overdue': return 'danger';
        case 'draft': return 'secondary';
        default: return 'warning';
    }
}
includeFooter(); 
?>
