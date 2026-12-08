<?php
require_once __DIR__ . '/../roots.php';
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../helpers.php';

header('Content-Type: application/json');

if (!hasPermission('delete_purchase_returns')) {
    echo json_encode(['success' => false, 'message' => t('Permission denied')]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['success' => false, 'message' => t('Invalid request method')]);
    exit;
}

try {
    $returnId = $_POST['return_id'] ?? 0;
    
    if (!$returnId) {
        throw new Exception(t('Invalid ID'));
    }

    // Phase E — project-scope gate
    if (function_exists('assertScopeForRecord')) {
        assertScopeForRecord('purchase_returns', 'purchase_return_id', (int)$returnId);
    }

    // Check status before delete
    $stmt = $pdo->prepare("SELECT status FROM purchase_returns WHERE purchase_return_id = ?");
    $stmt->execute([$returnId]);
    $status = $stmt->fetchColumn();

    if (!in_array($status, ['pending', 'rejected', 'cancelled'])) {
        throw new Exception(t('Cannot delete an approved or completed return'));
    }

    $pdo->beginTransaction();

    // Delete items first
    $stmt = $pdo->prepare("DELETE FROM purchase_return_items WHERE purchase_return_id = ?");
    $stmt->execute([$returnId]);

    // Delete header
    $stmt = $pdo->prepare("DELETE FROM purchase_returns WHERE purchase_return_id = ?");
    $stmt->execute([$returnId]);

    $pdo->commit();

    logActivity($pdo, $_SESSION['user_id'] ?? 0, "Delete purchase return", "deleted purchase return with id $returnId");

    echo json_encode(['success' => true, 'message' => t('Return deleted successfully')]);

} catch (Exception $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    echo json_encode(['success' => false, 'message' => strtr(t('Error: {0}'), ['{0}' => $e->getMessage()])]);
}
?>
