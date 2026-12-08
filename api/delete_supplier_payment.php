<?php
header('Content-Type: application/json');
require_once __DIR__ . '/../roots.php';
require_once __DIR__ . '/../core/payment_source.php';
global $pdo;

// Check if user is logged in
if (!isset($_SESSION['user_id'])) {
    echo json_encode(['success' => false, 'message' => t('Unauthorized access')]);
    exit();
}

if (!canDelete('supplier_payments')) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => t('Access Denied: you do not have permission to delete supplier payments')]);
    exit();
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['success' => false, 'message' => t('Invalid request method')]);
    exit();
}

$payment_id = $_POST['payment_id'] ?? '';

if (empty($payment_id)) {
    echo json_encode(['success' => false, 'message' => t('Payment ID is required')]);
    exit();
}

try {
    $pdo->beginTransaction();

    // Get payment details before deleting to update PO
    $stmt = $pdo->prepare("SELECT purchase_order_id, supplier_id, amount, transaction_id FROM supplier_payments WHERE payment_id = ?");
    $stmt->execute([$payment_id]);
    $payment = $stmt->fetch(PDO::FETCH_ASSOC);

    // Phase E — project-scope gate via supplier's project_id
    if ($payment && function_exists('assertScopeForRecord')) {
        assertScopeForRecord('suppliers', 'supplier_id', (int)$payment['supplier_id']);
    }

    if ($payment) {
        // Rollback PO paid amount if linked
        if ($payment['purchase_order_id']) {
            $stmt = $pdo->prepare("
                UPDATE purchase_orders 
                SET paid_amount = GREATEST(0, COALESCE(paid_amount, 0) - ?),
                    payment_status = CASE 
                        WHEN GREATEST(0, COALESCE(paid_amount, 0) - ?) >= total_amount THEN 'paid'
                        WHEN GREATEST(0, COALESCE(paid_amount, 0) - ?) > 0 THEN 'partially_paid'
                        ELSE 'unpaid'
                    END
                WHERE purchase_order_id = ?
            ");
            $stmt->execute([$payment['amount'], $payment['amount'], $payment['amount'], $payment['purchase_order_id']]);
        }

        // Reverse the consolidated outflow entry (if one was posted).
        if (!empty($payment['transaction_id'])) {
            reverseOutflow($pdo, (int)$payment['transaction_id']);
        }

        // Delete the payment
        $stmt = $pdo->prepare("DELETE FROM supplier_payments WHERE payment_id = ?");
        $stmt->execute([$payment_id]);
    }

    $pdo->commit();

    logActivity($pdo, $_SESSION['user_id'], "Delete supplier payment", "deleted supplier payment with id $payment_id" . (!empty($payment['purchase_order_id']) ? " (PO id " . $payment['purchase_order_id'] . ", amount reversed " . $payment['amount'] . ")" : ""));

    echo json_encode(['success' => true, 'message' => t('Payment deleted successfully')]);

} catch (Exception $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    echo json_encode(['success' => false, 'message' => strtr(t('Error: {0}'), ['{0}' => $e->getMessage()])]);
}
