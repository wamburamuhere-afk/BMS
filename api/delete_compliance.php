<?php
header('Content-Type: application/json');
require_once __DIR__ . '/../roots.php';

try {
    if (!isAuthenticated()) throw new Exception(t('Unauthorized'));

    if (!canDelete('compliance')) {
        http_response_code(403);
        throw new Exception(t('Access Denied: you do not have permission to delete compliance records'));
    }

    csrf_check();

    $id = $_POST['id'] ?? null;
    if (!$id) throw new Exception(t('ID required'));

    $stmt = $pdo->prepare("DELETE FROM compliance_records WHERE id = ?");
    $stmt->execute([$id]);

    logActivity($pdo, $_SESSION['user_id'] ?? 0, "Delete compliance", "deleted compliance record with id $id");

    echo json_encode(['success' => true, 'message' => t('Record deleted')]);
} catch (Exception $e) {
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
}
?>
