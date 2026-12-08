<?php
header('Content-Type: application/json');
require_once __DIR__ . '/../roots.php';

try {
    $userId = $_SESSION['user_id'] ?? 0;
    if (!$userId) throw new Exception(t('Unauthorized'));

    if (!canDelete('campaign_management')) {
        http_response_code(403);
        throw new Exception(t('Access Denied: you do not have permission to delete marketing campaigns'));
    }

    $id = $_POST['campaign_id'] ?? null;
    if (!$id) {
        throw new Exception(t('Campaign ID is required'));
    }

    $stmt = $pdo->prepare("DELETE FROM marketing_campaigns WHERE campaign_id = ?");
    $stmt->execute([$id]);

    logActivity($pdo, $userId, "Delete campaign", "deleted marketing campaign with id $id");

    echo json_encode(['success' => true, 'message' => t('Campaign deleted successfully')]);
} catch (Exception $e) {
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
}
?>
