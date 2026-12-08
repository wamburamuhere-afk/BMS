<?php
require_once __DIR__ . '/../../roots.php';
global $pdo;

header('Content-Type: application/json');

try {
    if (!isAuthenticated()) throw new Exception(t('Unauthorized'));
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') throw new Exception(t('Invalid method'));

    if (!canDelete('projects')) {
        throw new Exception(t('Access Denied: you do not have permission to delete scope addenda'));
    }

    $project_id = $_POST['project_id'] ?? null;
    $addendum_no = $_POST['addendum_no'] !== '' ? $_POST['addendum_no'] : null;

    if (!$project_id) throw new Exception(t('Project ID is required'));

    // Phase B (scope) — block deletes against projects not in user scope
    if (!userCan('project', (int)$project_id)) {
        http_response_code(403);
        throw new Exception(t('Access denied: this project is not in your scope.'));
    }

    $pdo->beginTransaction();

    // Delete milestones
    if ($addendum_no === null) {
        $stmt = $pdo->prepare("DELETE FROM project_milestones WHERE project_id = ? AND scope_type = 'variation' AND (addendum_no IS NULL OR addendum_no = '')");
        $stmt->execute([$project_id]);
    } else {
        $stmt = $pdo->prepare("DELETE FROM project_milestones WHERE project_id = ? AND scope_type = 'variation' AND addendum_no = ?");
        $stmt->execute([$project_id, $addendum_no]);
    }
    
    // Delete document link if any
    if ($addendum_no === null) {
        $stmtDoc = $pdo->prepare("DELETE FROM project_scope_documents WHERE project_id = ? AND scope_type = 'variation' AND (addendum_no IS NULL OR addendum_no = '')");
        $stmtDoc->execute([$project_id]);
    } else {
        $stmtDoc = $pdo->prepare("DELETE FROM project_scope_documents WHERE project_id = ? AND scope_type = 'variation' AND addendum_no = ?");
        $stmtDoc->execute([$project_id, $addendum_no]);
    }

    $pdo->commit();

    // Phase 3c — scope addenda are contractual; deletion is significant.
    logActivity($pdo, $_SESSION['user_id'] ?? 0, "Delete scope addendum", "deleted scope addendum (no " . ($addendum_no ?? '(null)') . ") for project id " . ($project_id ?? 'unknown'));

    echo json_encode(['success' => true, 'message' => t('Addendum deleted successfully')]);

} catch (Exception $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
}
