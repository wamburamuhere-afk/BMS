<?php
header('Content-Type: application/json');
require_once __DIR__ . '/../roots.php';
global $pdo;

try {
    if (!isset($_SESSION['user_id'])) throw new Exception(t('Unauthorized access'));
    $user_id    = intval($_SESSION['user_id']);

    if (!canEdit('nip_materials')) {
        http_response_code(403);
        throw new Exception(t('Access Denied: you do not have permission to change NIP status'));
    }

    $product_id = intval($_POST['product_id'] ?? 0);
    $status     = trim($_POST['status'] ?? '');

    if (!$product_id) throw new Exception(t('Product ID is required.'));
    $allowed = ['active', 'inactive', 'draft', 'pending', 'approved'];
    if (!in_array($status, $allowed)) throw new Exception(t('Invalid status value.'));

    // Phase E — project-scope gate
    if (function_exists('assertScopeForRecord')) {
        assertScopeForRecord('products', 'product_id', $product_id);
    }

    $stmt = $pdo->prepare("SELECT product_id, product_name FROM products WHERE product_id = ? AND is_service = 1");
    $stmt->execute([$product_id]);
    $prod = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$prod) throw new Exception(t('NIP product not found.'));

    $pdo->prepare("UPDATE products SET status = ? WHERE product_id = ?")->execute([$status, $product_id]);

    logActivity($pdo, $user_id, "Changed NIP product \"{$prod['product_name']}\" status to {$status}");

    echo json_encode(['success' => true, 'message' => strtr(t('Status updated to "{0}".'), ['{0}' => ucfirst($status)]), 'status' => $status]);
} catch (Exception $e) {
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
}
