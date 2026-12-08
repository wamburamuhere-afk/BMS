<?php
/**
 * API: Delete Employee — DEPRECATED, kept only for backward compatibility.
 *
 * Superseded by api/inactivate_employee.php (employee_inactivation_plan.md,
 * Phase 1). No UI in the app calls this endpoint anymore — both callers
 * (employees.php, project_view.php) now use Inactivate. This wrapper is kept
 * so any stray caller still gets the current, correct behavior (status =
 * 'inactive') instead of resurrecting the retired 'terminated' status value.
 */
require_once __DIR__ . '/../roots.php';
require_once __DIR__ . '/../helpers.php';
require_once __DIR__ . '/../core/employee_status.php';

header('Content-Type: application/json');

if (!isset($_SESSION['user_id'])) {
    echo json_encode(['success' => false, 'message' => t('Unauthorized access')]);
    exit();
}

if (!canDelete('employees')) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => t('Access Denied: you do not have permission to delete employees')]);
    exit();
}

try {
    $employee_id = intval($_POST['employee_id'] ?? 0);
    if (!$employee_id) {
        throw new Exception(t("Employee ID is required"));
    }

    if (function_exists('assertScopeForRecord')) {
        assertScopeForRecord('employees', 'employee_id', $employee_id);
    }

    $stmt = $pdo->prepare("SELECT first_name, last_name, status FROM employees WHERE employee_id = ?");
    $stmt->execute([$employee_id]);
    $emp = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$emp) {
        throw new Exception(t("Employee not found."));
    }
    if ($emp['status'] !== 'active') {
        throw new Exception(t("This employee is already inactive."));
    }

    $pdo->beginTransaction();
    $result = inactivateEmployee($pdo, $employee_id, (int)$_SESSION['user_id'], 'terminated');

    $emp_name = trim($emp['first_name'] . ' ' . $emp['last_name']) ?: ('employee #' . $employee_id);
    logAudit($pdo, $_SESSION['user_id'], 'delete', [
        'activity_type' => 'delete',
        'entity_type'   => 'employee',
        'entity_id'     => $employee_id,
        'description'   => "Deleted (Inactivated) employee: {$emp_name}",
        'old_values'    => $result['old'],
        'new_values'    => $result['new'],
    ]);
    logActivity($pdo, $_SESSION['user_id'], 'Delete employee',
        "deleted (inactivated) employee \"{$emp_name}\" with id {$employee_id}");

    $pdo->commit();
    echo json_encode(['success' => true, 'message' => t('Employee deleted successfully')]);

} catch (Exception $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
}
