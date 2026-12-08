<?php
require_once __DIR__ . '/../../roots.php';
require_once __DIR__ . '/../../core/permissions.php';

header('Content-Type: application/json');

if (!isAuthenticated()) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => t('Method not allowed')]);
    exit;
}

// Check permissions
if (!canEdit('sales_orders')) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => t('Access Denied: You do not have permission to update sales order status')]);
    exit;
}

try {
    global $pdo;
    
    $order_id = $_POST['order_id'] ?? 0;
    $status = $_POST['status'] ?? '';

    if (!$order_id || !$status) {
        throw new Exception(t("Missing order ID or status"));
    }
    assertScopeForRecord('sales_orders', 'sales_order_id', (int)$order_id);

    $valid_statuses = ['draft', 'pending', 'approved', 'processing', 'delivered', 'completed', 'cancelled'];
    if (!in_array($status, $valid_statuses)) {
        throw new Exception(t("Invalid status"));
    }

    $stmt = $pdo->prepare("UPDATE sales_orders SET status = ?, updated_at = NOW(), updated_by = ? WHERE sales_order_id = ?");
    $stmt->execute([$status, $_SESSION['user_id'], $order_id]);

    if ($stmt->rowCount() === 0) {
        throw new Exception(t("Order not found or status already set"));
    }

    // Log Activity
    $stmt_info = $pdo->prepare("SELECT order_number, is_quote FROM sales_orders WHERE sales_order_id = ?");
    $stmt_info->execute([$order_id]);
    $order_info = $stmt_info->fetch(PDO::FETCH_ASSOC);
    
    $type_label = ($order_info['is_quote'] == 1) ? 'Quotation' : 'Sales Order';
    $user_name = $_SESSION['username'] ?? 'User';
    $order_number = $order_info['order_number'];
    
    $description = "$user_name updated $type_label #$order_number status to " . ucfirst($status);
    logActivity($pdo, $_SESSION['user_id'], "Update $type_label Status", $description);

    echo json_encode(['success' => true, 'message' => t('Status updated successfully')]);

} catch (Exception $e) {
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
}
