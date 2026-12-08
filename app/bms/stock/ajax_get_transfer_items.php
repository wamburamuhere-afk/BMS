<?php
// scope-audit: skip — AJAX helper returning transfer items for a specific transfer; product catalog is global
require_once __DIR__ . '/../../../roots.php';

// Phase 5d — AJAX-included partial; gate before any header chrome
if (!isAuthenticated() || !canView('stock_adjustments')) {
    http_response_code(403);
    die(t('Access Denied'));
}

require_once HEADER_FILE;

if (!isset($_GET['id'])) {
    echo '<div class="alert alert-danger">' . t('Invalid Transfer ID') . '</div>';
    exit();
}

$transfer_id = intval($_GET['id']);

$query = "
    SELECT sti.*, p.product_name, p.sku, p.unit
    FROM stock_transfer_items sti
    JOIN products p ON sti.product_id = p.product_id
    WHERE sti.transfer_id = ?
";
$stmt = $pdo->prepare($query);
$stmt->execute([$transfer_id]);
$items = $stmt->fetchAll(PDO::FETCH_ASSOC);

if (empty($items)) {
    echo '<div class="alert alert-info">' . t('No items found for this transfer.') . '</div>';
    exit();
}
?>

<div class="table-responsive">
    <table class="table table-bordered table-striped">
        <thead class="table-light">
            <tr>
                <th><?= t('Product') ?></th>
                <th><?= t('SKU') ?></th>
                <th class="text-center"><?= t('Quantity') ?></th>
                <th class="text-center"><?= t('Unit') ?></th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($items as $item): ?>
            <tr>
                <td><?= htmlspecialchars($item['product_name']) ?></td>
                <td><?= htmlspecialchars($item['sku']) ?></td>
                <td class="text-center fw-bold"><?= format_number($item['quantity'], 3) ?></td>
                <td class="text-center"><?= htmlspecialchars($item['unit']) ?></td>
            </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
</div>
