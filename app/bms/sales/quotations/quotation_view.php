<?php
// File: app/bms/sales/quotations/quotation_view.php
// Dedicated quotation details page — reads the `quotations` table.
// Shows the approval workflow (pending -> reviewed -> approved) and the
// status-appropriate action buttons.
require_once __DIR__ . '/../../../../roots.php';
require_once __DIR__ . '/../../../../core/warehouse_scope.php';

autoEnforcePermission('quotations');

global $pdo;

$quotation_id = isset($_GET['id']) ? intval($_GET['id']) : 0;
if ($quotation_id <= 0) {
    bmsFlashRedirect(getUrl('quotations'), 'error', t('Invalid Quotation ID'));
    exit();
}
assertScopeForRecordHtml('quotations', 'sales_order_id', $quotation_id);

$stmt = $pdo->prepare("
    SELECT q.*,
           c.customer_name, c.company_name,
           COALESCE(NULLIF(TRIM(c.company_email), ''), c.email) AS customer_email,
           c.phone   AS customer_phone,
           c.address AS customer_address,
           u.username AS salesperson_name,
           p.project_name,
           w.warehouse_name,
           TRIM(CONCAT(COALESCE(uc.first_name,''),' ',COALESCE(uc.last_name,''))) AS creator_name,
           TRIM(CONCAT(COALESCE(ur.first_name,''),' ',COALESCE(ur.last_name,''))) AS reviewer_name,
           TRIM(CONCAT(COALESCE(ua.first_name,''),' ',COALESCE(ua.last_name,''))) AS approver_name,
           uc.username AS creator_username,
           ur.username AS reviewer_username,
           ua.username AS approver_username
    FROM quotations q
    LEFT JOIN customers  c ON q.customer_id    = c.customer_id
    LEFT JOIN users      u ON q.salesperson_id = u.user_id
    LEFT JOIN projects   p ON q.project_id     = p.project_id
    LEFT JOIN warehouses w ON q.warehouse_id   = w.warehouse_id
    LEFT JOIN users     uc ON q.created_by     = uc.user_id
    LEFT JOIN users     ur ON q.reviewed_by    = ur.user_id
    LEFT JOIN users     ua ON q.approved_by    = ua.user_id
    WHERE q.sales_order_id = ?
");
$stmt->execute([$quotation_id]);
$quote = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$quote) {
    bmsFlashRedirect(getUrl('quotations'), 'error', t('Quotation Not Found'));
    exit();
}

// Phase 6 (pos_upgrade_plan.md): gate directly on warehouse scope, not just
// project — a user granted only some of a project's warehouses shouldn't be
// able to open a quotation drawn from a different one.
if (!empty($quote['warehouse_id']) && !userCan('warehouse', (int)$quote['warehouse_id'])) {
    if (!headers_sent()) http_response_code(403);
    die(t('Access denied: this warehouse is not in your assigned scope.'));
}

logActivity($pdo, $_SESSION['user_id'], 'View Quotation',
    ($_SESSION['username'] ?? 'User') . " viewed Quotation #{$quote['order_number']}");

$itemStmt = $pdo->prepare("SELECT * FROM quotation_items WHERE order_id = ?");
$itemStmt->execute([$quotation_id]);
$items = $itemStmt->fetchAll(PDO::FETCH_ASSOC);

// $enable_projects reflects BOTH the superadmin's platform grant AND the
// tenant's own "Enable Projects Module" setting; see projectsModuleActive()
// (core/project_scope.php).
$enable_projects = projectsModuleActive() ? 1 : 0;

if (!function_exists('quote_status_color')) {
    function quote_status_color($status) {
        switch ($status) {
            case 'approved':  return 'success';
            case 'reviewed':  return 'info';
            case 'pending':   return 'warning';
            case 'cancelled': return 'danger';
            default:          return 'secondary';
        }
    }
}

$status        = $quote['status'] ?: 'pending';
$can_review    = canReview('sales_orders');
$can_approve   = canApprove('sales_orders');
$is_admin_q    = isAdmin();
$is_converted  = !empty($quote['converted_to_so_id']);

// Fetch the linked SO (if any) so we can show "View Sales Order" and determine
// whether the Convert button should reappear (SO was cancelled).
$linked_so = null;
if ($is_converted) {
    $soChk = $pdo->prepare("SELECT sales_order_id, order_number, status FROM sales_orders WHERE sales_order_id = ? LIMIT 1");
    $soChk->execute([$quote['converted_to_so_id']]);
    $linked_so = $soChk->fetch(PDO::FETCH_ASSOC) ?: null;
}
// Allow re-conversion only if the linked SO no longer exists or was cancelled.
$can_reconvert = $is_converted && ($linked_so === null || $linked_so['status'] === 'cancelled');

$creator_label  = trim($quote['creator_name']  ?? '') ?: ($quote['creator_username']  ?? t('Unknown'));
$reviewer_label = trim($quote['reviewer_name'] ?? '') ?: ($quote['reviewer_username'] ?? '');
$approver_label = trim($quote['approver_name'] ?? '') ?: ($quote['approver_username'] ?? '');

$page_title = 'Quotation #' . $quote['order_number'];
includeHeader();
?>

<div class="container-fluid mt-4">
    <!-- Header -->
    <div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-2">
        <div>
            <h1 class="h3 mb-0 text-gray-800"><?= htmlspecialchars(t('Quotation Details')) ?></h1>
            <p class="text-muted mb-0"><?= htmlspecialchars(t('View details for Quotation #')) ?><?= caseFormat($quote['order_number']) ?></p>
        </div>
        <div class="d-flex gap-2 flex-wrap">
            <?php if ($enable_projects && !empty($quote['project_id'])): ?>
                <a href="<?= getUrl('project_view') ?>?id=<?= $quote['project_id'] ?>" class="btn btn-outline-primary">
                    <i class="bi bi-kanban"></i> <?= htmlspecialchars(t('Back to Project')) ?>
                </a>
            <?php endif; ?>
            <a href="<?= getUrl('quotations') ?>" class="btn btn-outline-secondary">
                <i class="bi bi-arrow-left"></i> <?= htmlspecialchars(t('Back to List')) ?>
            </a>
            <?php if ($status !== 'approved'): ?>
            <a href="<?= getUrl('quotation_edit') ?>?id=<?= $quote['sales_order_id'] ?>" class="btn btn-info text-white">
                <i class="bi bi-pencil"></i> <?= htmlspecialchars(t('Edit Quotation')) ?>
            </a>
            <?php endif; ?>
            <?php if ($status === 'pending' && $can_review): ?>
            <button type="button" class="btn btn-primary" onclick="reviewQuotation(<?= $quote['sales_order_id'] ?>)">
                <i class="bi bi-clipboard-check"></i> <?= htmlspecialchars(t('Mark as Reviewed')) ?>
            </button>
            <?php endif; ?>
            <?php if ($status === 'reviewed' && $can_approve): ?>
            <button type="button" class="btn btn-success" onclick="approveQuotation(<?= $quote['sales_order_id'] ?>)">
                <i class="bi bi-check2-circle"></i> <?= htmlspecialchars(t('Approve')) ?>
            </button>
            <?php endif; ?>
            <?php if ($status === 'approved' && !$is_converted): ?>
            <button type="button" class="btn btn-success" onclick="convertToOrder(<?= $quote['sales_order_id'] ?>)">
                <i class="bi bi-check-circle"></i> <?= htmlspecialchars(t('Convert to Order')) ?>
            </button>
            <?php elseif ($status === 'approved' && $can_reconvert): ?>
            <button type="button" class="btn btn-success" onclick="convertToOrder(<?= $quote['sales_order_id'] ?>)">
                <i class="bi bi-check-circle"></i> <?= htmlspecialchars(t('Convert to Order')) ?>
            </button>
            <?php elseif ($is_converted && $linked_so): ?>
            <a href="<?= getUrl('sales_order_view') ?>?id=<?= $linked_so['sales_order_id'] ?>" class="btn btn-outline-success">
                <i class="bi bi-box-arrow-up-right me-1"></i> <?= htmlspecialchars(t('View Sales Order #')) ?><?= safe_output($linked_so['order_number']) ?>
            </a>
            <?php endif; ?>
            <?php if (!in_array($status, ['approved','cancelled'])): ?>
            <button type="button" class="btn btn-outline-danger" onclick="declineQuotation(<?= $quote['sales_order_id'] ?>)">
                <i class="bi bi-x-octagon"></i> <?= htmlspecialchars(t('Decline')) ?>
            </button>
            <?php endif; ?>
            <?php if ($is_admin_q && in_array($status, ['reviewed','approved','cancelled'], true)): ?>
            <button type="button" class="btn btn-outline-warning" onclick="revertQuotationToPending()">
                <i class="bi bi-arrow-counterclockwise me-1"></i> <?= htmlspecialchars(t('Send Back to Pending')) ?>
            </button>
            <?php endif; ?>
            <div class="btn-group shadow-sm">
                <button onclick="printQuotationDoc()" class="btn btn-primary btn-sm px-3">
                    <i class="bi bi-printer me-1"></i> <?= htmlspecialchars(t('Print')) ?>
                </button>
                <button type="button" class="btn btn-primary btn-sm dropdown-toggle dropdown-toggle-split" data-bs-toggle="dropdown" aria-expanded="false">
                    <span class="visually-hidden"><?= htmlspecialchars(t('Toggle Dropdown')) ?></span>
                </button>
                <ul class="dropdown-menu dropdown-menu-end">
                    <li><h6 class="dropdown-header"><?= htmlspecialchars(t('Print Template')) ?></h6></li>
                    <li><a class="dropdown-item" href="#" onclick="printQuotationDoc('standard'); return false;"><i class="bi bi-check2 me-2"></i><?= htmlspecialchars(t('Standard (default)')) ?></a></li>
                    <li><a class="dropdown-item" href="#" onclick="printQuotationDoc('noir'); return false;"><?= t('Noir') ?></a></li>
                    <li><a class="dropdown-item" href="#" onclick="printQuotationDoc('meadow'); return false;"><?= t('Meadow') ?></a></li>
                    <li><a class="dropdown-item" href="#" onclick="printQuotationDoc('terra'); return false;"><?= t('Terra') ?></a></li>
                </ul>
            </div>
        </div>
    </div>

    <!-- Status Alert -->
    <div class="alert alert-<?= quote_status_color($status) ?> d-flex align-items-center" role="alert">
        <i class="bi bi-info-circle-fill me-2"></i>
        <div>
            <strong><?= htmlspecialchars(t('Current Status:')) ?></strong> <?= ucfirst($status) ?>
            <?php if ($is_converted): ?>
                &mdash; <?= t('converted to a Sales Order') ?>
            <?php endif; ?>
        </div>
    </div>

    <!-- Approval Workflow Strip -->
    <div class="card shadow-sm mb-4">
        <div class="card-body">
            <div class="row text-center g-3">
                <div class="col-md-4">
                    <div class="fw-bold text-uppercase small text-muted mb-1"><i class="bi bi-pencil-square me-1"></i> <?= htmlspecialchars(t('Created By')) ?></div>
                    <div class="fw-bold"><?= caseFormat($creator_label) ?></div>
                    <div class="text-muted small"><?= !empty($quote['created_at']) ? date('M d, Y H:i', strtotime($quote['created_at'])) : '—' ?></div>
                </div>
                <div class="col-md-4 border-start">
                    <div class="fw-bold text-uppercase small text-muted mb-1"><i class="bi bi-clipboard-check me-1"></i> <?= htmlspecialchars(t('Reviewed By')) ?></div>
                    <?php if (!empty($quote['reviewed_by'])): ?>
                        <div class="fw-bold text-info"><?= caseFormat($reviewer_label) ?></div>
                        <div class="text-muted small"><?= !empty($quote['reviewed_at']) ? date('M d, Y H:i', strtotime($quote['reviewed_at'])) : '' ?></div>
                    <?php else: ?>
                        <div class="text-muted fst-italic"><?= htmlspecialchars(t('Awaiting review')) ?></div>
                    <?php endif; ?>
                </div>
                <div class="col-md-4 border-start">
                    <div class="fw-bold text-uppercase small text-muted mb-1"><i class="bi bi-check2-circle me-1"></i> <?= htmlspecialchars(t('Approved By')) ?></div>
                    <?php if (!empty($quote['approved_by'])): ?>
                        <div class="fw-bold text-success"><?= caseFormat($approver_label) ?></div>
                        <div class="text-muted small"><?= !empty($quote['approved_at']) ? date('M d, Y H:i', strtotime($quote['approved_at'])) : '' ?></div>
                    <?php else: ?>
                        <div class="text-muted fst-italic"><?= htmlspecialchars(t('Awaiting approval')) ?></div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>

    <div class="row">
        <!-- Main Info -->
        <div class="col-lg-8">
            <div class="card shadow-sm mb-4">
                <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center flex-wrap gap-2">
                    <h5 class="mb-0 fw-bold text-primary"><?= htmlspecialchars(t('Quotation Items')) ?></h5>
                    <div class="d-flex gap-2 flex-wrap">
                        <span class="badge bg-light text-dark border px-2 py-1"><i class="bi bi-box me-1"></i><?= count($items) ?> item<?= count($items) !== 1 ? 's' : '' ?></span>
                        <span class="badge bg-light text-dark border px-2 py-1"><i class="bi bi-layers me-1"></i><?= number_format(array_sum(array_column($items, 'quantity')), 0) ?> units</span>
                        <?php if ((float)($quote['tax_amount'] ?? 0) > 0): ?>
                        <span class="badge bg-warning bg-opacity-10 text-warning border px-2 py-1"><i class="bi bi-percent me-1"></i><?= htmlspecialchars(t('Tax')) ?> <?= caseFormat($quote['currency']) ?> <?= number_format($quote['tax_amount'], 2) ?></span>
                        <?php endif; ?>
                        <span class="badge bg-primary bg-opacity-10 text-primary border px-2 py-1 fw-semibold"><i class="bi bi-cash me-1"></i><?= caseFormat($quote['currency']) ?> <?= number_format($quote['grand_total'], 2) ?></span>
                    </div>
                </div>
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0 bms-cards-mobile">
                            <thead class="bg-light">
                                <tr>
                                    <th class="ps-4"><?= htmlspecialchars(t('Product / Description')) ?></th>
                                    <th class="text-center"><?= htmlspecialchars(t('Qty')) ?></th>
                                    <th class="text-end"><?= htmlspecialchars(t('Unit Price')) ?></th>
                                    <th class="text-end"><?= htmlspecialchars(t('Tax')) ?></th>
                                    <th class="text-end pe-4"><?= htmlspecialchars(t('Total')) ?></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php
                                $subtotal = 0;
                                $total_tax = 0;
                                foreach ($items as $item):
                                    $item_subtotal = $item['quantity'] * $item['unit_price'];
                                    $item_tax = $item_subtotal * ($item['tax_rate'] / 100);
                                    $item_total = $item_subtotal + $item_tax;
                                    $subtotal += $item_subtotal;
                                    $total_tax += $item_tax;
                                ?>
                                <tr>
                                    <td class="ps-4">
                                        <div class="fw-bold"><?= caseFormat($item['product_name']) ?></div><?php if (!empty($item['description'])): ?><div class="small text-muted"><?= htmlspecialchars($item['description']) ?></div><?php endif; ?>
                                        <?php if ($item['sku']): ?>
                                            <small class="text-muted"><?= t('SKU:') ?> <?= caseFormat($item['sku']) ?></small>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-center">
                                        <span class="badge bg-light text-dark border"><?= $item['quantity'] ?></span>
                                    </td>
                                    <td class="text-end font-monospace"><?= number_format($item['unit_price'], 2) ?></td>
                                    <td class="text-end text-muted small"><?= $item['tax_rate'] ?>%</td>
                                    <td class="text-end pe-4 fw-bold font-monospace"><?= number_format($item_total, 2) ?></td>
                                </tr>
                                <?php endforeach; ?>
                                <?php if (empty($items)): ?>
                                <tr><td colspan="5" class="text-center text-muted py-4"><?= htmlspecialchars(t('No items on this quotation.')) ?></td></tr>
                                <?php endif; ?>
                            </tbody>
                            <tfoot class="bg-light">
                                <tr>
                                    <td colspan="4" class="text-end text-muted"><?= htmlspecialchars(t('Subtotal:')) ?></td>
                                    <td class="text-end pe-4 font-monospace"><?= number_format($subtotal, 2) ?></td>
                                </tr>
                                <?php if ((float)($quote['discount_amount'] ?? 0) > 0): ?>
                                <tr>
                                    <td colspan="4" class="text-end text-success"><?= htmlspecialchars(t('Discount:')) ?></td>
                                    <td class="text-end pe-4 font-monospace text-success">- <?= number_format($quote['discount_amount'], 2) ?></td>
                                </tr>
                                <?php endif; ?>
                                <tr>
                                    <td colspan="4" class="text-end text-muted"><?= t('VAT (18%):') ?></td>
                                    <td class="text-end pe-4 font-monospace"><?= number_format($total_tax, 2) ?></td>
                                </tr>
                                <tr>
                                    <td colspan="4" class="text-end fw-bold fs-5"><?= htmlspecialchars(t('Grand Total:')) ?></td>
                                    <td class="text-end pe-4 fw-bold fs-5 text-primary font-monospace">
                                        <?= number_format($quote['grand_total'], 2) ?>
                                    </td>
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                </div>
            </div>

            <?php if (!empty($quote['notes'])): ?>
            <div class="card shadow-sm mb-4">
                <div class="card-header bg-white py-3">
                    <h6 class="mb-0 fw-bold"><?= htmlspecialchars(t('Quotation Notes')) ?></h6>
                </div>
                <div class="card-body">
                    <p class="mb-0 text-muted"><?= nl2br(caseFormat($quote['notes'])) ?></p>
                </div>
            </div>
            <?php endif; ?>

            <?php if (!empty($quote['terms_conditions'])): ?>
            <div class="card shadow-sm mb-4">
                <div class="card-header bg-white py-3">
                    <h6 class="mb-0 fw-bold"><i class="bi bi-file-text me-1"></i><?= htmlspecialchars(t('Terms & Conditions')) ?></h6>
                </div>
                <div class="card-body">
                    <p class="mb-0 text-muted small"><?= nl2br(caseFormat($quote['terms_conditions'])) ?></p>
                </div>
            </div>
            <?php endif; ?>
        </div>

        <!-- Sidebar -->
        <div class="col-lg-4">
            <div class="card shadow-sm mb-4">
                <div class="card-header bg-white py-3">
                    <h6 class="mb-0 fw-bold"><?= htmlspecialchars(t('Customer Information')) ?></h6>
                </div>
                <div class="card-body">
                    <h5 class="fw-bold mb-1"><?= caseFormat($quote['customer_name']) ?></h5>
                    <?php if (!empty($quote['company_name'])): ?>
                        <div class="text-muted mb-2"><?= caseFormat($quote['company_name']) ?></div>
                    <?php endif; ?>
                    <hr class="my-3">
                    <?php if (!empty($quote['customer_email'])): ?>
                        <div class="d-flex mb-2">
                            <i class="bi bi-envelope text-muted me-2"></i>
                            <span><?= caseFormat($quote['customer_email']) ?></span>
                        </div>
                    <?php endif; ?>
                    <?php if (!empty($quote['customer_phone'])): ?>
                        <div class="d-flex mb-2">
                            <i class="bi bi-telephone text-muted me-2"></i>
                            <span><?= caseFormat($quote['customer_phone']) ?></span>
                        </div>
                    <?php endif; ?>
                </div>
            </div>

            <div class="card shadow-sm mb-4">
                <div class="card-header bg-white py-3">
                    <h6 class="mb-0 fw-bold"><?= htmlspecialchars(t('Quotation Information')) ?></h6>
                </div>
                <div class="card-body">
                    <div class="d-flex justify-content-between mb-2">
                        <span class="text-muted"><?= htmlspecialchars(t('Quotation Date:')) ?></span>
                        <span class="fw-medium"><?= date('M d, Y', strtotime($quote['order_date'])) ?></span>
                    </div>
                    <?php if (!empty($quote['quote_valid_until'])):
                        $v_today_ts = strtotime(date('Y-m-d'));
                        $v_valid_ts = strtotime($quote['quote_valid_until']);
                        $v_days     = (int)(($v_valid_ts - $v_today_ts) / 86400);
                        if ($status === 'cancelled') {
                            $validity_badge = '<span class="badge bg-secondary">' . t('Declined') . '</span>';
                        } elseif ($status === 'approved') {
                            $validity_badge = '<span class="badge bg-success">' . date('M d, Y', $v_valid_ts) . '</span>';
                        } elseif ($v_days < 0) {
                            $validity_badge = '<span class="badge bg-danger">' . t('Expired') . ' ' . abs($v_days) . 'd ago</span>';
                        } elseif ($v_days === 0) {
                            $validity_badge = '<span class="badge bg-warning text-dark">' . t('Expires today') . '</span>';
                        } elseif ($v_days <= 7) {
                            $validity_badge = '<span class="badge bg-warning text-dark">' . t('Expires in') . ' ' . $v_days . 'd</span>';
                        } else {
                            $validity_badge = '<span class="badge bg-success">' . $v_days . ' days remaining</span>';
                        }
                    ?>
                    <div class="d-flex justify-content-between align-items-center mb-2">
                        <span class="text-muted"><?= htmlspecialchars(t('Valid Until:')) ?></span>
                        <div class="text-end">
                            <?= $validity_badge ?>
                            <div class="small text-muted mt-1"><?= date('M d, Y', $v_valid_ts) ?></div>
                        </div>
                    </div>
                    <?php endif; ?>
                    <?php if (!empty($quote['project_name'])): ?>
                    <div class="d-flex justify-content-between mb-2">
                        <span class="text-muted"><?= htmlspecialchars(t('Project:')) ?></span>
                        <span class="fw-medium text-primary"><?= caseFormat($quote['project_name']) ?></span>
                    </div>
                    <?php endif; ?>
                    <?php if (!empty($quote['warehouse_name'])): ?>
                    <div class="d-flex justify-content-between mb-2">
                        <span class="text-muted"><?= htmlspecialchars(t('Warehouse:')) ?></span>
                        <span class="fw-medium text-success"><?= caseFormat($quote['warehouse_name']) ?></span>
                    </div>
                    <?php endif; ?>
                    <div class="d-flex justify-content-between mb-2">
                        <span class="text-muted"><?= htmlspecialchars(t('Salesperson:')) ?></span>
                        <span class="fw-medium"><?= caseFormat($quote['salesperson_name'] ?? 'N/A') ?></span>
                    </div>
                    <?php if (!empty($quote['payment_terms'])): ?>
                    <div class="d-flex justify-content-between mb-2">
                        <span class="text-muted"><?= htmlspecialchars(t('Payment Terms:')) ?></span>
                        <span class="fw-medium"><?= caseFormat($quote['payment_terms']) ?></span>
                    </div>
                    <?php endif; ?>
                    <?php if (!empty($quote['reference'])): ?>
                    <div class="d-flex justify-content-between mb-2">
                        <span class="text-muted"><?= htmlspecialchars(t('Reference:')) ?></span>
                        <span class="fw-medium text-info"><?= caseFormat($quote['reference']) ?></span>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
<script>
const QT_PRINT_TEMPLATES = {
    standard: '<?= getUrl('print_quotation') ?>',
    noir:     '<?= getUrl('print_quotation_noir') ?>',
    meadow:   '<?= getUrl('print_quotation_meadow') ?>',
    terra:    '<?= getUrl('print_quotation_terra') ?>'
};
function printQuotationDoc(template) {
    const base = QT_PRINT_TEMPLATES[template] || QT_PRINT_TEMPLATES.standard;
    window.open(base + '?id=' + <?= (int)$quote['sales_order_id'] ?>, '_blank');
}

function postWorkflow(url, id, loadingTitle) {
    Swal.fire({ title: loadingTitle, didOpen: () => { Swal.showLoading(); } });
    $.post(url, { quotation_id: id }, function(res) {
        if (res.success) {
            Swal.fire({ icon: 'success', title: <?= tj('Done') ?>, text: res.message, timer: 1500, showConfirmButton: false })
                .then(() => location.reload());
        } else {
            Swal.fire(<?= tj('Error') ?>, res.message, 'error');
        }
    }, 'json').fail(function() {
        Swal.fire(<?= tj('Error') ?>, <?= tj('Communication with server failed') ?>, 'error');
    });
}

function reviewQuotation(id) {
    Swal.fire({
        title: <?= tj('Mark as Reviewed?') ?>,
        text: <?= tj('Confirm that you have reviewed this quotation.') ?>,
        icon: 'question',
        showCancelButton: true,
        confirmButtonText: <?= tj('Yes, Reviewed') ?>
    }).then((result) => {
        if (result.isConfirmed) {
            postWorkflow('<?= buildUrl('api/account/review_quotation.php') ?>', id, 'Submitting review...');
        }
    });
}

function approveQuotation(id) {
    Swal.fire({
        title: <?= tj('Approve Quotation?') ?>,
        text: <?= tj('Approving makes the quotation ready to convert into a sales order.') ?>,
        icon: 'question',
        showCancelButton: true,
        confirmButtonText: <?= tj('Yes, Approve') ?>,
        confirmButtonColor: '#10b981'
    }).then((result) => {
        if (result.isConfirmed) {
            postWorkflow('<?= buildUrl('api/account/approve_quotation.php') ?>', id, 'Approving...');
        }
    });
}

function declineQuotation(id) {
    Swal.fire({
        title: <?= tj('Decline Quotation?') ?>,
        text: <?= tj('This will mark the quotation as declined. This action cannot be undone.') ?>,
        icon: 'warning',
        showCancelButton: true,
        confirmButtonText: <?= tj('Yes, Decline') ?>,
        confirmButtonColor: '#dc3545'
    }).then((result) => {
        if (result.isConfirmed) {
            Swal.fire({ title: <?= tj('Declining...') ?>, didOpen: () => { Swal.showLoading(); } });
            $.post('<?= buildUrl('api/account/update_quotation_status.php') ?>', { quotation_id: id, status: 'cancelled', _csrf: '<?= csrf_token() ?>' }, function(res) {
                if (res.success) {
                    Swal.fire({ icon: 'success', title: <?= tj('Declined') ?>, text: res.message, timer: 1500, showConfirmButton: false })
                        .then(() => location.reload());
                } else {
                    Swal.fire(<?= tj('Error') ?>, res.message, 'error');
                }
            }, 'json').fail(function() {
                Swal.fire(<?= tj('Error') ?>, <?= tj('Communication with server failed') ?>, 'error');
            });
        }
    });
}

function convertToOrder(id) {
    Swal.fire({
        title: <?= tj('Convert to Sales Order?') ?>,
        text: <?= tj('This will create a new sales order from this approved quotation.') ?>,
        icon: 'question',
        showCancelButton: true,
        confirmButtonText: <?= tj('Yes, Convert') ?>,
        confirmButtonColor: '#10b981'
    }).then((result) => {
        if (result.isConfirmed) {
            Swal.fire({ title: <?= tj('Converting...') ?>, didOpen: () => { Swal.showLoading(); } });
            $.post('<?= buildUrl('api/account/convert_quote_to_order.php') ?>', { id: id }, function(res) {
                if (res.success) {
                    Swal.fire({ icon: 'success', title: <?= tj('Converted!') ?>, text: <?= tj('A sales order has been created.') ?>, timer: 2000, showConfirmButton: false })
                        .then(() => { window.location.href = '<?= getUrl('sales_orders') ?>'; });
                } else {
                    Swal.fire(<?= tj('Error') ?>, res.message, 'error');
                }
            }, 'json').fail(function() {
                Swal.fire(<?= tj('Error') ?>, <?= tj('Communication with server failed') ?>, 'error');
            });
        }
    });
}

function revertQuotationToPending() {
    Swal.fire({
        title: <?= tj('Send Back to Pending?') ?>,
        text: <?= tj('The review and approval stamps will be removed. The quotation will return to Pending and can be reviewed again by the correct user.') ?>,
        icon: 'warning',
        showCancelButton: true,
        confirmButtonColor: '#ffc107',
        confirmButtonText: <?= tj('Yes, Send Back') ?>,
        cancelButtonText: <?= tj('No, Keep It') ?>
    }).then(r => {
        if (!r.isConfirmed) return;
        Swal.fire({ title: <?= tj('Processing...') ?>, didOpen: () => { Swal.showLoading(); } });
        $.post('<?= buildUrl('api/account/revert_quotation_to_pending.php') ?>',
            { quotation_id: <?= $quote['sales_order_id'] ?>, _csrf: CSRF_TOKEN },
            function(res) {
                if (res.success) {
                    Swal.fire({ icon: 'success', title: <?= tj('Sent Back!') ?>, text: res.message, timer: 2000, showConfirmButton: false })
                        .then(() => location.reload());
                } else {
                    Swal.fire({ icon: 'error', title: <?= tj('Error') ?>, text: res.message });
                }
            }, 'json'
        ).fail(function() {
            Swal.fire({ icon: 'error', title: <?= tj('Error') ?>, text: <?= tj('Server communication failed.') ?> });
        });
    });
}
</script>

<?php includeFooter(); ?>
