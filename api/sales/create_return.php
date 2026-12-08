<?php
// File: api/sales/create_return.php
require_once __DIR__ . '/../../roots.php';
require_once __DIR__ . '/../../core/permissions.php';

header('Content-Type: application/json');

if (!isAuthenticated()) {
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit;
}

if (!canCreate('sales_returns')) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => t('Access Denied: you do not have permission to create sales returns')]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['success' => false, 'message' => t('Invalid request method')]);
    exit;
}

global $pdo;

$order_id = intval($_POST['sales_order_id'] ?? 0);
$customer_id = intval($_POST['customer_id'] ?? 0);
$return_date = $_POST['return_date'] ?? date('Y-m-d');
$reason = $_POST['reason'] ?? '';
$items = $_POST['items'] ?? [];
$tax_rates = $_POST['tax_rates'] ?? []; // BMS VAT standard {0, 18} per item

if ($order_id <= 0 || empty($items)) {
    echo json_encode(['success' => false, 'message' => t('Invalid order or no items selected')]);
    exit;
}

// Scope gate — the order picker (api/sales/search_orders.php) already only
// lists in-scope orders, but a hand-crafted request could still name one
// outside the caller's scope.
require_once __DIR__ . '/../../core/project_scope.php';
assertScopeForRecord('sales_orders', 'sales_order_id', $order_id);

try {
    $pdo->beginTransaction();

    // 1. Calculate Totals (per-item VAT, BMS standard {0, 18})
    $subtotal = 0;
    $total_tax = 0;
    $return_items_data = [];

    foreach ($items as $product_id => $qty) {
        $qty = floatval($qty);
        if ($qty <= 0) continue;

        // Verify with original order item to get price + source tax_rate.
        $stmtItem = $pdo->prepare("SELECT unit_price, tax_rate FROM sales_order_items WHERE order_id = ? AND product_id = ?");
        $stmtItem->execute([$order_id, $product_id]);
        $originalItem = $stmtItem->fetch(PDO::FETCH_ASSOC);

        if (!$originalItem) {
             // Try fallback column sales_order_id
            $stmtItem = $pdo->prepare("SELECT unit_price, tax_rate FROM sales_order_items WHERE sales_order_id = ? AND product_id = ?");
            try {
                $stmtItem->execute([$order_id, $product_id]);
                $originalItem = $stmtItem->fetch(PDO::FETCH_ASSOC);
            } catch(Exception $e) {}
        }

        if (!$originalItem) continue;

        $price = floatval($originalItem['unit_price']);

        // Per-item VAT: prefer the form-submitted rate (user may have changed it),
        // else fall back to source SO item's tax_rate. Snap to BMS {0, 18} whitelist.
        $form_rate   = isset($tax_rates[$product_id]) ? floatval($tax_rates[$product_id]) : null;
        $source_rate = floatval($originalItem['tax_rate'] ?? 0);
        $raw_rate    = ($form_rate !== null) ? $form_rate : $source_rate;
        $tax_rate    = ($raw_rate == 18) ? 18 : 0;

        $line_base  = $qty * $price;
        $line_tax   = $line_base * ($tax_rate / 100);
        $line_total = $line_base + $line_tax;

        $subtotal  += $line_base;
        $total_tax += $line_tax;

        $return_items_data[] = [
            'product_id' => $product_id,
            'quantity'   => $qty,
            'unit_price' => $price,
            'tax_rate'   => $tax_rate,
            'tax_amount' => $line_tax,
            'line_total' => $line_total
        ];
    }

    if (empty($return_items_data)) {
        throw new Exception(t('No valid items to return'));
    }

    // 2. Insert Return Header
    // Schema: sales_return_id (PK), return_number, sales_order_id, customer_id, return_date,
    //         total_amount (subtotal), total_tax, grand_total, reason, status, created_by
    $return_number = 'RET-' . date('Ymd') . '-' . rand(1000, 9999);
    $grand_total = $subtotal + $total_tax;

    $stmt = $pdo->prepare("
        INSERT INTO sales_returns (
            return_number, sales_order_id, customer_id, return_date,
            total_amount, total_tax, grand_total, reason, status, created_by
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'pending', ?)
    ");

    $stmt->execute([
        $return_number, $order_id, $customer_id, $return_date,
        $subtotal, $total_tax, $grand_total, $reason, $_SESSION['user_id']
    ]);

    $return_id = $pdo->lastInsertId();

    // ── e-signature capture (Created By) ─ returns three-approval slice
    if (!function_exists('workflowCaptureSignature')) {
        require_once __DIR__ . '/../../core/workflow.php';
    }
    $wfActor = workflowActorSnapshot();
    workflowCaptureSignature(
        $pdo, 'sales_return', (int)$return_id, 'created',
        (int)$_SESSION['user_id'], $wfActor['name'], $wfActor['role']
    );

    // 3. Insert Return Items (include per-item tax_rate + tax_amount)
    // Schema: return_item_id, sales_return_id, product_id, quantity, unit_price,
    //         tax_rate, tax_amount, total_amount, reason
    $stmtItemInsert = $pdo->prepare("
        INSERT INTO sales_return_items (
            sales_return_id, product_id, quantity, unit_price,
            tax_rate, tax_amount, total_amount, reason
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?)
    ");

    foreach ($return_items_data as $item) {
        $stmtItemInsert->execute([
            $return_id,
            $item['product_id'],
            $item['quantity'],
            $item['unit_price'],
            $item['tax_rate'],
            $item['tax_amount'],
            $item['line_total'],
            $reason
        ]);
    }

    require_once __DIR__ . '/../../helpers.php';
    $user_name = $_SESSION['username'] ?? 'User';
    logActivity($pdo, $_SESSION['user_id'], 'Create Sales Return', "$user_name created Sales Return #$return_number (Total: " . number_format($grand_total, 2) . ")");

    $pdo->commit();

    // Smart-notification: a new sales return needs attention. Fail-safe + kill-switched.
    require_once __DIR__ . '/../../core/notify.php';
    dispatchEvent($pdo, 'sales_return.pending', [
        'entity_type' => 'sales_return',
        'entity_id'   => (int)$return_id,
        'title'       => 'Sales return pending: ' . $return_number,
        'message'     => 'A new sales return ' . $return_number . ' has been created and needs attention.',
        'action_url'  => 'sales_return_view?id=' . (int)$return_id,
    ]);

    echo json_encode(['success' => true, 'message' => t('Return created successfully'), 'return_id' => $return_id]);

} catch (Exception $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    echo json_encode(['success' => false, 'message' => strtr(t('Error: {0}'), ['{0}' => $e->getMessage()])]);
}
?>
