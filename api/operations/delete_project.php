<?php
// api/operations/delete_project.php
header('Content-Type: application/json');
require_once __DIR__ . '/../../roots.php';

global $pdo;

if (!isAuthenticated()) {
    echo json_encode(["success" => false, "message" => t('Unauthorized access')]);
    exit;
}

if (!canDelete('projects')) {
    http_response_code(403);
    echo json_encode(["success" => false, "message" => t('Access Denied: you do not have permission to delete projects')]);
    exit;
}

$id = $_POST['project_id'] ?? null;

// Phase B (scope) — block deletes against projects not in user scope
if ($id && !userCan('project', (int)$id)) {
    http_response_code(403);
    echo json_encode(["success" => false, "message" => t('Access denied: this project is not in your scope.')]);
    exit;
}

try {
    $stmt = $pdo->prepare("DELETE FROM projects WHERE project_id = ?");
    $stmt->execute([$id]);

    // Phase 3c — project deletes have wide downstream impact (POs, GRNs, payroll).
    logActivity($pdo, $_SESSION['user_id'] ?? 0, "Delete project", "deleted project with id $id");

    echo json_encode(["success" => true, "message" => t('Project deleted successfully')]);
} catch (Exception $e) {
    echo json_encode(["success" => false, "message" => $e->getMessage()]);
}
