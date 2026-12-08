<?php
require_once __DIR__ . '/../roots.php';
global $pdo;

header('Content-Type: application/json');

// Check if user is logged in
if (!isset($_SESSION['user_id'])) {
    echo json_encode(['success' => false, 'message' => t('Unauthorized access')]);
    exit();
}

// Check permissions - Admin, Manager, Purchasing can update suppliers
if (!isAdmin() && !canEdit('suppliers')) {
    echo json_encode(['success' => false, 'message' => t('Insufficient permissions')]);
    exit();
}

// Get POST data
$supplier_id = $_POST['supplier_id'] ?? '';
$status = $_POST['status'] ?? '';

// Validate required fields
if (empty($supplier_id) || empty($status)) {
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'message' => t('Supplier ID and status are required')]);
    exit();
}

// Validate status
$valid_statuses = ['active', 'inactive', 'suspended', 'blacklisted'];
if (!in_array($status, $valid_statuses)) {
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'message' => t('Invalid status')]);
    exit();
}

// Get supplier
$stmt = $pdo->prepare("SELECT * FROM suppliers WHERE supplier_id = ? AND status != 'deleted'");
$stmt->execute([$supplier_id]);
$supplier = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$supplier) {
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'message' => t('Supplier not found')]);
    exit();
}

// Phase E — project-scope gate
if (function_exists('assertScopeForRecord')) {
    assertScopeForRecord('suppliers', 'supplier_id', (int)$supplier_id);
}

// Check if there are pending orders when trying to deactivate
if (in_array($status, ['inactive', 'suspended', 'blacklisted']) && $supplier['status'] == 'active') {
    $orders_stmt = $pdo->prepare("SELECT COUNT(*) FROM purchase_orders WHERE supplier_id = ? AND status IN ('pending', 'ordered')");
    $orders_stmt->execute([$supplier_id]);
    $pending_orders = $orders_stmt->fetchColumn();
    
    if ($pending_orders > 0) {
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'message' => t('Cannot deactivate supplier with pending orders')]);
        exit();
    }
}

// Update supplier status
$update_stmt = $pdo->prepare("
    UPDATE suppliers SET
        status = ?,
        updated_by = ?,
        updated_at = NOW()
    WHERE supplier_id = ?
");

try {
    $update_stmt->execute([$status, $_SESSION['user_id'], $supplier_id]);
    
    // Log Activity
    require_once __DIR__ . '/../helpers.php';
    logActivity($pdo, $_SESSION['user_id'], ucfirst($status) . " supplier: " . $supplier['supplier_name']);
    logAudit($pdo, $_SESSION['user_id'], 'update_supplier_status', [
        'activity_type' => 'supplier', 'entity_type' => 'supplier', 'entity_id' => (int)$supplier_id,
        'description'   => "Status changed from {$supplier['status']} to $status",
        'old_values'    => ['status' => $supplier['status']], 'new_values' => ['status' => $status],
    ]);
    
    header('Content-Type: application/json');
    echo json_encode([
        'success' => true, 
        'message' => strtr(t('Supplier status updated to {0}'), ['{0}' => $status])
    ]);
    
} catch (PDOException $e) {
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'message' => strtr(t('Database error: {0}'), ['{0}' => $e->getMessage()])]);
}