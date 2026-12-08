<?php
header('Content-Type: application/json');
require_once __DIR__ . '/../roots.php';
global $pdo;

if (!isset($_SESSION['user_id'])) {
    echo json_encode(['success' => false, 'message' => t('Unauthorized access')]);
    exit();
}

if (!canDelete('purchase_orders')) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => t('Access Denied: you do not have permission to delete purchase orders')]);
    exit();
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['success' => false, 'message' => t('Invalid request method')]);
    exit();
}

$po_id = intval($_POST['order_id'] ?? $_POST['id'] ?? 0);
if (!$po_id) {
    echo json_encode(['success' => false, 'message' => t('Purchase order ID is required')]);
    exit();
}

// Phase C — block deletes against POs on projects not in user scope
assertScopeForRecord('purchase_orders', 'purchase_order_id', $po_id);

try {
    $check = $pdo->prepare("SELECT purchase_order_id, order_number FROM purchase_orders WHERE purchase_order_id = ?");
    $check->execute([$po_id]);
    $po = $check->fetch(PDO::FETCH_ASSOC);

    if (!$po) {
        echo json_encode(['success' => false, 'message' => t('Purchase order not found')]);
        exit();
    }

    $pdo->prepare("DELETE FROM purchase_orders WHERE purchase_order_id = ?")->execute([$po_id]);

    logActivity($pdo, $_SESSION['user_id'], "Delete purchase order", "deleted purchase order " . $po['order_number'] . " with id $po_id");

    echo json_encode(['success' => true, 'message' => strtr(t('Purchase order {0} deleted successfully'), ['{0}' => $po['order_number']])]);

} catch (PDOException $e) {
    echo json_encode(['success' => false, 'message' => strtr(t('Database error: {0}'), ['{0}' => $e->getMessage()])]);
}
