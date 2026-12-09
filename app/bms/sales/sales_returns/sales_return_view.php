<?php
// File: app/bms/sales/sales_returns/sales_return_view.php
// scope-audit: skip — sales_returns has no direct project_id; scope enforced via parent list (sales_returns.php filters by so.project_id)
require_once __DIR__ . '/../../../../roots.php';
require_once __DIR__ . '/../../../../core/warehouse_scope.php';
autoEnforcePermission('sales_returns');

includeHeader();

$return_id = isset($_GET['id']) ? intval($_GET['id']) : 0;

if ($return_id <= 0) {
    echo '<div class="container-fluid mt-4"><div class="alert alert-danger">' . t('Invalid Return ID') . '</div></div>';
    includeFooter();
    exit;
}

global $pdo;

// Fetch return details
// Using the correct column names derived from debug: sales_return_id as PK, total_amount as grand_total
$stmt = $pdo->prepare("
    SELECT
        sr.sales_return_id as return_id,
        sr.return_number,
        sr.return_date,
        sr.total_amount     as subtotal_amount,
        COALESCE(sr.total_tax, 0)   as total_tax,
        COALESCE(sr.grand_total, sr.total_amount) as grand_total,
        sr.reason,
        sr.status,
        sr.sales_order_id,
        so.order_number,
        c.customer_name,
        c.company_name,
        c.email as customer_email,
        c.phone as customer_phone,
        u.username as created_by_name,
        inv.invoice_number,
        w.warehouse_id AS resolved_warehouse_id, w.warehouse_name
    FROM sales_returns sr
    LEFT JOIN sales_orders so ON sr.sales_order_id = so.sales_order_id
    LEFT JOIN invoices inv    ON sr.invoice_id = inv.invoice_id
    LEFT JOIN warehouses w    ON w.warehouse_id = COALESCE(inv.warehouse_id, so.warehouse_id)
    LEFT JOIN customers c ON sr.customer_id = c.customer_id
    LEFT JOIN users u ON sr.created_by = u.user_id
    WHERE sr.sales_return_id = ?
");
$stmt->execute([$return_id]);
$return = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$return) {
    echo '<div class="container-fluid mt-4"><div class="alert alert-danger">' . t('Return not found') . '</div></div>';
    includeFooter();
    exit;
}

// Phase 6 (pos_upgrade_plan.md): gate directly on warehouse scope (the
// source invoice/sales order's warehouse) — sales returns carry no
// project_id of their own, so this is the only scope check available here.
if (!empty($return['resolved_warehouse_id']) && !userCan('warehouse', (int)$return['resolved_warehouse_id'])) {
    if (!headers_sent()) http_response_code(403);
    echo '<div class="container-fluid mt-4"><div class="alert alert-danger">' . t('Access denied: this warehouse is not in your assigned scope.') . '</div></div>';
    includeFooter();
    exit;
}

// Log Activity
require_once __DIR__ . '/../../../../helpers.php';
$user_name = $_SESSION['username'] ?? t('User');
logActivity($pdo, $_SESSION['user_id'], 'View Sales Return', "$user_name viewed Sales Return #{$return['return_number']}");

// Fetch items
$stmtItems = $pdo->prepare("
    SELECT 
        sri.*, 
        COALESCE(p.product_name, 'Unknown Product') as product_name,
        COALESCE(p.sku, 'N/A') as sku
    FROM sales_return_items sri
    LEFT JOIN products p ON sri.product_id = p.product_id
    WHERE sri.sales_return_id = ?
");
$stmtItems->execute([$return_id]);
$items = $stmtItems->fetchAll(PDO::FETCH_ASSOC);

// Status Badge Helper
$status_colors = [
    'pending'  => 'warning',
    'reviewed' => 'info',
    'approved' => 'primary',
    'refunded' => 'success',
    'rejected' => 'secondary'
];
$status_color = $status_colors[$return['status']] ?? 'secondary';

// Three-approval permissions — used to gate Review/Approve button visibility.
$can_review_sr  = canReview('sales_returns');
$can_approve_sr = canApprove('sales_returns');

// Phase 1H — Credit Note linkage. Once an approved return has a credit note, the
// note carries the refund recognition (replaces the legacy "Mark Refunded").
$existing_cn = null;
try {
    $cnq = $pdo->prepare("SELECT credit_note_id, credit_note_number FROM credit_notes
                           WHERE sales_return_id = ? AND status NOT IN ('deleted','rejected','cancelled')
                           ORDER BY credit_note_id DESC LIMIT 1");
    $cnq->execute([$return_id]);
    $existing_cn = $cnq->fetch(PDO::FETCH_ASSOC) ?: null;
} catch (Throwable $e) { $existing_cn = null; }
$can_create_cn = canCreate('credit_notes');

?>

<div class="container-fluid mt-4">
    <!-- Header -->
    <div class="d-flex justify-content-between align-items-center mb-4">
        <div>
            <h1 class="h3 mb-0 text-gray-800"><?= htmlspecialchars(t('Return #')) ?><?= caseFormat($return['return_number']) ?></h1>
            <div class="mt-2">
                <span class="badge bg-<?= $status_color ?> fs-6"><?= ucfirst($return['status']) ?></span>
                <span class="text-muted ms-2"><?= htmlspecialchars(t('Created on')) ?> <?= date('d M, Y', strtotime($return['return_date'])) ?></span>
            </div>
        </div>
        <div>
            <?php if ($return['status'] == 'pending' && $can_review_sr): ?>
                <button onclick="sendForReview(<?= $return['return_id'] ?>)" class="btn btn-warning me-2">
                    <i class="bi bi-send-check"></i> <?= htmlspecialchars(t('Send for Review')) ?>
                </button>
            <?php endif; ?>
            <?php if ($return['status'] == 'reviewed' && $can_approve_sr): ?>
                <button onclick="approveReturn(<?= $return['return_id'] ?>)" class="btn btn-success me-2">
                    <i class="bi bi-check-circle"></i> <?= htmlspecialchars(t('Approve')) ?>
                </button>
            <?php endif; ?>
            <?php if ($return['status'] == 'approved'): ?>
                <?php if ($existing_cn): ?>
                    <a href="<?= getUrl('credit_note_view') ?>?id=<?= (int)$existing_cn['credit_note_id'] ?>" class="btn btn-primary me-2">
                        <i class="bi bi-receipt"></i> <?= htmlspecialchars(t('View Credit Note')) ?> <?= caseFormat($existing_cn['credit_note_number']) ?>
                    </a>
                <?php else: ?>
                    <?php if ($can_create_cn): ?>
                    <a href="<?= getUrl('credit_note_create') ?>?sales_return_id=<?= $return['return_id'] ?>" class="btn btn-primary me-2">
                        <i class="bi bi-receipt"></i> <?= htmlspecialchars(t('Create Credit Note')) ?>
                    </a>
                    <?php endif; ?>
                    <button onclick="markRefunded(<?= $return['return_id'] ?>)" class="btn btn-outline-primary me-2">
                        <i class="bi bi-cash-coin"></i> <?= htmlspecialchars(t('Mark Refunded')) ?>
                    </button>
                <?php endif; ?>
            <?php endif; ?>
            
            <div class="btn-group shadow-sm me-2">
                <button onclick="printReturn()" class="btn btn-secondary btn-sm px-3">
                    <i class="bi bi-printer"></i> <?= htmlspecialchars(t('Print')) ?>
                </button>
                <button type="button" class="btn btn-secondary btn-sm dropdown-toggle dropdown-toggle-split" data-bs-toggle="dropdown" aria-expanded="false">
                    <span class="visually-hidden"><?= htmlspecialchars(t('Toggle Dropdown')) ?></span>
                </button>
                <ul class="dropdown-menu dropdown-menu-end">
                    <li><h6 class="dropdown-header"><?= htmlspecialchars(t('Print Template')) ?></h6></li>
                    <li><a class="dropdown-item" href="#" onclick="printReturn('standard'); return false;"><i class="bi bi-check2 me-2"></i><?= htmlspecialchars(t('Standard (default)')) ?></a></li>
                    <li><a class="dropdown-item" href="#" onclick="printReturn('intake'); return false;"><?= t('Intake') ?></a></li>
                    <li><a class="dropdown-item" href="#" onclick="printReturn('register'); return false;"><?= htmlspecialchars(t('Register')) ?></a></li>
                    <li><a class="dropdown-item" href="#" onclick="printReturn('meridian'); return false;"><?= t('Meridian') ?></a></li>
                </ul>
            </div>
            
            <a href="<?= getUrl('sales_returns') ?>" class="btn btn-outline-secondary">
                <i class="bi bi-arrow-left"></i> <?= htmlspecialchars(t('Back')) ?>
            </a>
        </div>
    </div>

    <div class="row">
        <!-- Main Details -->
        <div class="col-lg-8">
            <!-- Items Table -->
            <div class="card shadow mb-4">
                <div class="card-header bg-white py-3">
                    <h6 class="m-0 font-weight-bold text-primary"><?= htmlspecialchars(t('Returned Items')) ?></h6>
                </div>
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table align-middle mb-0 bms-cards-mobile">
                            <thead class="bg-light">
                                <tr>
                                    <th class="ps-4"><?= htmlspecialchars(t('Item Details')) ?></th>
                                    <th class="text-center"><?= htmlspecialchars(t('Qty')) ?></th>
                                    <th class="text-end"><?= htmlspecialchars(t('Unit Price')) ?></th>
                                    <th class="text-end pe-4"><?= htmlspecialchars(t('Total')) ?></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($items as $item): ?>
                                <tr>
                                    <td class="ps-4">
                                        <div class="fw-bold"><?= caseFormat($item['product_name']) ?></div>
                                        <div class="small text-muted"><?= t('SKU:') ?> <?= caseFormat($item['sku']) ?></div>
                                    </td>
                                    <td class="text-center"><?= format_number($item['quantity'], 2) ?></td>
                                    <td class="text-end"><?= number_format($item['unit_price'], 2) ?></td>
                                    <td class="text-end pe-4"><?= number_format($item['total_amount'], 2) ?></td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                            <tfoot class="bg-light">
                                <tr>
                                    <td colspan="3" class="text-end text-muted pt-3"><?= htmlspecialchars(t('Subtotal:')) ?></td>
                                    <td class="text-end pe-4 pt-3 font-monospace">
                                        <?= number_format($return['subtotal_amount'], 2) ?>
                                    </td>
                                </tr>
                                <tr>
                                    <td colspan="3" class="text-end text-muted"><?= t('VAT (18%):') ?></td>
                                    <td class="text-end pe-4 font-monospace">
                                        <?= number_format($return['total_tax'], 2) ?>
                                    </td>
                                </tr>
                                <tr class="border-top border-2">
                                    <td colspan="3" class="text-end fw-bold"><?= htmlspecialchars(t('Total Refund Amount:')) ?></td>
                                    <td class="text-end fw-bold pe-4 text-danger">
                                        <?= number_format($return['grand_total'], 2) ?>
                                    </td>
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                </div>
            </div>

            <!-- Reason / Notes -->
            <?php if ($return['reason']): ?>
            <div class="card shadow mb-4">
                <div class="card-header bg-white py-3">
                    <h6 class="m-0 font-weight-bold text-secondary"><?= htmlspecialchars(t('Return Reason')) ?></h6>
                </div>
                <div class="card-body">
                    <p class="mb-0 text-muted"><?= nl2br(caseFormat($return['reason'])) ?></p>
                </div>
            </div>
            <?php endif; ?>
        </div>

        <!-- Sidebar -->
        <div class="col-lg-4">
            <!-- Customer Info -->
            <div class="card shadow mb-4">
                <div class="card-header bg-white py-3">
                    <h6 class="m-0 font-weight-bold text-info"><?= htmlspecialchars(t('Customer Details')) ?></h6>
                </div>
                <div class="card-body">
                    <h5 class="h6 fw-bold mb-1"><?= caseFormat($return['customer_name']) ?></h5>
                    <?php if ($return['company_name']): ?>
                        <p class="text-muted small mb-2"><?= caseFormat($return['company_name']) ?></p>
                    <?php endif; ?>
                    
                    <hr class="my-3">
                    
                    <?php if ($return['customer_email']): ?>
                        <div class="d-flex align-items-center mb-2">
                            <i class="bi bi-envelope me-2 text-muted"></i>
                            <span><?= caseFormat($return['customer_email']) ?></span>
                        </div>
                    <?php endif; ?>
                    
                    <?php if ($return['customer_phone']): ?>
                        <div class="d-flex align-items-center">
                            <i class="bi bi-phone me-2 text-muted"></i>
                            <span><?= caseFormat($return['customer_phone']) ?></span>
                        </div>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Order Info -->
            <div class="card shadow mb-4">
                <div class="card-header bg-white py-3">
                    <h6 class="m-0 font-weight-bold text-secondary"><?= htmlspecialchars(t('Order Reference')) ?></h6>
                </div>
                <div class="card-body">
                    <div class="d-flex justify-content-between mb-2">
                        <span><?= htmlspecialchars(t('Original Order:')) ?></span>
                        <a href="<?= getUrl('sales_order_view') ?>?id=<?= $return['sales_order_id'] ?>" class="text-decoration-none fw-bold">
                            #<?= caseFormat($return['order_number']) ?>
                        </a>
                    </div>
                    <div class="d-flex justify-content-between">
                        <span><?= htmlspecialchars(t('Processed By:')) ?></span>
                        <span class="text-muted"><?= caseFormat($return['created_by_name']) ?></span>
                    </div>
                    <?php if (!empty($return['warehouse_name'])): ?>
                    <div class="d-flex justify-content-between mt-2">
                        <span><?= htmlspecialchars(t('Warehouse:')) ?></span>
                        <span class="text-muted"><?= caseFormat($return['warehouse_name']) ?></span>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
<script>
// markRefunded is the ONLY direct status-change action on this page.
// Status is hardcoded to 'refunded' here so no caller can use this to jump
// arbitrarily. All other transitions (pending->reviewed->approved) go
// through the canonical Send-for-Review / Approve buttons.
function markRefunded(id) {
    Swal.fire({
        title: <?= tj('Mark as Refunded?') ?>,
        text: <?= tj('This will mark the approved return as refunded.') ?>,
        icon: 'question',
        showCancelButton: true,
        confirmButtonText: <?= tj('Yes, Mark Refunded') ?>,
        confirmButtonColor: '#0d6efd'
    }).then((result) => {
        if (!result.isConfirmed) return;
        Swal.fire({ title: <?= tj('Processing...') ?>, didOpen: () => Swal.showLoading() });

        $.ajax({
            url: '<?= buildUrl('api/sales/update_return_status.php') ?>',
            type: 'POST',
            data: { return_id: id, status: 'refunded' },
            dataType: 'json',
            success: function(response) {
                if (response.success) {
                    location.reload();
                } else {
                    Swal.fire(<?= tj('Error') ?>, response.message, 'error');
                }
            },
            error: function(xhr) {
                var msg = 'Server error.';
                try { var r = JSON.parse(xhr.responseText); if (r && r.message) msg = r.message; } catch (e) {}
                Swal.fire(<?= tj('Error') ?>, msg, 'error');
            }
        });
    });
}

const SR_ID = <?= (int)$return['return_id'] ?>;
const SR_PRINT_TEMPLATES = {
    standard: '<?= getUrl('print_sales_return') ?>',
    intake:   '<?= getUrl('print_sales_return_intake') ?>',
    register: '<?= getUrl('print_sales_return_register') ?>',
    meridian: '<?= getUrl('print_sales_return_meridian') ?>'
};
function printReturn(template) {
    const base = SR_PRINT_TEMPLATES[template] || SR_PRINT_TEMPLATES.standard;
    window.open(base + '?id=' + SR_ID, '_blank');
}

// ── Three-approval workflow action handlers (returns three-approval slice) ──
function sendForReview(id) {
    Swal.fire({
        title: <?= tj('Send for Review?') ?>,
        text: <?= tj('This will mark the return as reviewed and capture your e-signature.') ?>,
        icon: 'question',
        showCancelButton: true,
        confirmButtonText: <?= tj('Yes, send for review') ?>,
        confirmButtonColor: '#ffc107'
    }).then((result) => {
        if (!result.isConfirmed) return;
        Swal.fire({ title: <?= tj('Processing...') ?>, didOpen: () => Swal.showLoading() });
        $.post('<?= buildUrl("api/sales/review_return.php") ?>',
            { return_id: id },
            function(response) {
                if (response.success) {
                    location.reload();
                } else {
                    Swal.fire(<?= tj('Error') ?>, response.message, 'error');
                }
            }, 'json'
        ).fail(function(xhr) {
            var msg = 'Server error.';
            try { var r = JSON.parse(xhr.responseText); if (r && r.message) msg = r.message; } catch (e) {}
            Swal.fire(<?= tj('Error') ?>, msg, 'error');
        });
    });
}

function approveReturn(id) {
    Swal.fire({
        title: <?= tj('Approve Sales Return?') ?>,
        text: <?= tj('This will capture your e-signature as the approver.') ?>,
        icon: 'warning',
        showCancelButton: true,
        confirmButtonText: <?= tj('Yes, approve') ?>,
        confirmButtonColor: '#198754'
    }).then((result) => {
        if (!result.isConfirmed) return;
        Swal.fire({ title: <?= tj('Processing...') ?>, didOpen: () => Swal.showLoading() });
        $.post('<?= buildUrl("api/sales/approve_return.php") ?>',
            { return_id: id },
            function(response) {
                if (response.success) {
                    location.reload();
                } else {
                    Swal.fire(<?= tj('Error') ?>, response.message, 'error');
                }
            }, 'json'
        ).fail(function(xhr) {
            var msg = 'Server error.';
            try { var r = JSON.parse(xhr.responseText); if (r && r.message) msg = r.message; } catch (e) {}
            Swal.fire(<?= tj('Error') ?>, msg, 'error');
        });
    });
}
</script>

<?php includeFooter(); ?>
