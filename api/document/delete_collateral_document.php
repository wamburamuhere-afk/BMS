<?php
// ajax/delete_collateral_document.php
require_once __DIR__ . '/../../roots.php';
global $pdo, $pdo_accounts;

header('Content-Type: application/json');

if (!isset($_SESSION['user_id'])) {
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit();
}

if (!canDelete('documents')) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => t('Access Denied: you do not have permission to delete collateral documents')]);
    exit();
}

$id = (int)($_POST['id'] ?? 0);

if (!$id) {
    echo json_encode(['success' => false, 'message' => t('Invalid ID')]);
    exit();
}

try {
    // Get file path first
    $stmt = $pdo->prepare("SELECT file_path FROM collateral_attachments WHERE id = ?");
    $stmt->execute([$id]);
    $doc = $stmt->fetch();

    if ($doc) {
        if (file_exists('../' . $doc['file_path'])) {
            unlink('../' . $doc['file_path']);
        }
        
        $stmt = $pdo->prepare("DELETE FROM collateral_attachments WHERE id = ?");
        $stmt->execute([$id]);

        logActivity($pdo, $_SESSION['user_id'], "Delete document", "deleted collateral document with id $id");

        echo json_encode(['success' => true, 'message' => t('Document deleted successfully')]);
    } else {
        echo json_encode(['success' => false, 'message' => t('Document not found')]);
    }
} catch (PDOException $e) {
    echo json_encode(['success' => false, 'message' => strtr(t('Database error: {0}'), ['{0}' => $e->getMessage()])]);
}
?>
