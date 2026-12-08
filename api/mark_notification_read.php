<?php
header('Content-Type: application/json');
require_once __DIR__ . '/../roots.php';

try {
    $userId = $_SESSION['user_id'] ?? 0;
    if (!$userId) throw new Exception(t('Not authenticated'));

    // User-personal endpoint: row-level scoped to user_id below; canView gate
    // is defense in depth (admin auto-bypasses).
    if (!canView('notification_center')) {
        http_response_code(403);
        throw new Exception(t('Access Denied: you do not have access to the notification center'));
    }

    $id = $_POST['notification_id'] ?? null;
    if (!$id) throw new Exception(t('Notification ID required'));

    $stmt = $pdo->prepare("UPDATE notifications SET is_read = 1, read_at = NOW() WHERE notification_id = ? AND user_id = ?");
    $stmt->execute([$id, $userId]);

    logActivity($pdo, $userId, "Marked Notification Read", "Notification ID: $id");

    echo json_encode(['success' => true, 'message' => t('Marked as read')]);
} catch (Exception $e) {
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
}
