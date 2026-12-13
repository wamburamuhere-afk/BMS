<?php
// api/operations/get_project_summary.php
//
// Light read of ONE project's own record, for the Projects list's Edit (and
// View) modals in app/bms/operations/projects.php. Those modals only read
// res.data, but used to call get_project.php, which loads every tab of the
// project details page (about 24 statements) and re-syncs progress, just to
// fill a form. This returns the same `data` object get_project.php builds —
// projects row + customer name/company, contract_sum resolved from the scope
// totals and form_contract_sum = the raw New Project form value — and nothing
// else. Read-only: no progress sync, no writes.
header('Content-Type: application/json');
require_once __DIR__ . '/../../roots.php';

global $pdo;
$id = (int)($_GET['id'] ?? 0);

try {
    // Same project-scope gate as get_project.php (admin bypasses inside userCan()).
    if (!userCan('project', $id)) {
        http_response_code(403);
        echo json_encode(["success" => false, "message" => t('Access denied: this project is not in your scope')]);
        exit;
    }

    $stmt = $pdo->prepare("
        SELECT p.*, c.customer_name, c.company_name AS customer_company
        FROM projects p
        LEFT JOIN customers c ON p.customer_id = c.customer_id
        WHERE p.project_id = ?
    ");
    $stmt->execute([$id]);
    $project = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$project) {
        echo json_encode(["success" => false, "message" => t('Project not found')]);
        exit;
    }

    // Contract sum — identical rule to get_project.php: scope-based grand total
    // (revised over original, plus variations and additional), falling back to
    // the project-level budget; form_contract_sum keeps the raw form value.
    $stmtScope = $pdo->prepare("
        SELECT
            SUM(CASE WHEN scope_type = 'original' THEN (scope * amount) + tax_amount ELSE 0 END) as original_total,
            SUM(CASE WHEN scope_type = 'revised' THEN (scope * amount) + tax_amount ELSE 0 END) as revised_total,
            SUM(CASE WHEN scope_type = 'variation' THEN (scope * amount) + tax_amount ELSE 0 END) as variation_total,
            SUM(CASE WHEN scope_type = 'additional' THEN (scope * amount) + tax_amount ELSE 0 END) as additional_total
        FROM project_milestones
        WHERE project_id = ?
    ");
    $stmtScope->execute([$id]);
    $scope_sums = $stmtScope->fetch(PDO::FETCH_ASSOC);

    $scope_baseline = ($scope_sums['revised_total'] > 0) ? $scope_sums['revised_total'] : ($scope_sums['original_total'] ?: 0);
    $scope_grand_total = (float)$scope_baseline + (float)$scope_sums['variation_total'] + (float)$scope_sums['additional_total'];

    $project['form_contract_sum'] = (float)($project['contract_sum'] ?: 0);
    $project['contract_sum'] = ($scope_grand_total > 0) ? $scope_grand_total : ($project['budget'] ?: 0);

    echo json_encode(["success" => true, "data" => $project]);

} catch (Exception $e) {
    echo json_encode(["success" => false, "message" => $e->getMessage()]);
}
