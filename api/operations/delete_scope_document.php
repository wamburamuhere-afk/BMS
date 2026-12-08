<?php
require_once __DIR__ . '/../../roots.php';
global $pdo;

header('Content-Type: application/json');

try {
    if (!isAuthenticated()) throw new Exception(t('Unauthorized'));
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') throw new Exception(t('Invalid method'));

    if (!canDelete('projects')) {
        throw new Exception(t('Access Denied: you do not have permission to delete scope documents'));
    }

    $project_id = $_POST['project_id'] ?? null;
    $scope_type = $_POST['scope_type'] ?? 'original';
    $addendum_no = $_POST['addendum_no'] ?? null;

    if (!$project_id) throw new Exception(t('Project ID is required'));

    // Phase B (scope) — block deletes against projects not in user scope
    if (!userCan('project', (int)$project_id)) {
        http_response_code(403);
        throw new Exception(t('Access denied: this project is not in your scope.'));
    }

    $sql = "SELECT id, file_path FROM project_scope_documents WHERE project_id = ? AND scope_type = ?";
    $params = [$project_id, $scope_type];
    if ($scope_type === 'variation') {
        $sql .= " AND addendum_no = ?";
        $params[] = $addendum_no;
    } else {
        $sql .= " AND addendum_no IS NULL";
    }

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $existing = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($existing) {
        // Physical delete
        $file = __DIR__ . '/../../' . $existing['file_path'];
        if (file_exists($file)) @unlink($file);

        // DB delete
        $stmtDelete = $pdo->prepare("DELETE FROM project_scope_documents WHERE id = ?");
        $stmtDelete->execute([$existing['id']]);

        // Phase 3c — scope documents are contractual evidence.
        logActivity($pdo, $_SESSION['user_id'] ?? 0, "Delete scope document", "deleted scope document with id {$existing['id']} (file " . ($existing['file_path'] ?? '') . ")");

        echo json_encode(['success' => true, 'message' => t('Document link removed successfully')]);
    } else {
        echo json_encode(['success' => true, 'message' => t('No document found to delete')]);
    }

} catch (Exception $e) {
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
}
