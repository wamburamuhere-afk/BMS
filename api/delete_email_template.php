<?php
header('Content-Type: application/json');
require_once __DIR__ . '/../roots.php';

try {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        throw new Exception(t('Invalid request method'));
    }

    if (!isAuthenticated()) throw new Exception(t('Unauthorized'));

    if (!canDelete('document_templates')) {
        http_response_code(403);
        throw new Exception(t('Access Denied: you do not have permission to delete email templates'));
    }

    $id = $_POST['id'] ?? null;

    if (!$id) {
        throw new Exception(t('Template ID is required'));
    }

    $stmt = $pdo->prepare("DELETE FROM email_templates WHERE id = ?");
    $stmt->execute([$id]);

    logActivity($pdo, $_SESSION['user_id'] ?? 0, "Delete email template", "deleted email template with id $id");

    echo json_encode(['success' => true, 'message' => t('Template deleted successfully')]);

} catch (Exception $e) {
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
}
