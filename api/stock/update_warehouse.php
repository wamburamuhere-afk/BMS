<?php
// scope-audit: skip — warehouse update API; write-side operation; warehouse scope deferred to Phase G-2
// api/stock/update_warehouse.php
header('Content-Type: application/json');
require_once __DIR__ . '/../../roots.php';

global $pdo;

// Check permission
if (!isAdmin() && !canEdit('warehouses')) {
    echo json_encode(['success' => false, 'message' => t('Permission denied')]);
    exit;
}

$user_id = $_SESSION['user_id'] ?? null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $warehouse_id = intval($_POST['warehouse_id'] ?? 0);
    $warehouse_name = trim($_POST['warehouse_name'] ?? '');
    $warehouse_code = trim($_POST['warehouse_code'] ?? '');
    $address = trim($_POST['address'] ?? '');
    $city = trim($_POST['city'] ?? '');
    $state = trim($_POST['state'] ?? '');
    $country = trim($_POST['country'] ?? '');
    $postal_code = trim($_POST['postal_code'] ?? '');
    $phone = trim($_POST['phone'] ?? '');
    $email = trim($_POST['email'] ?? '');
    $manager_name = trim($_POST['manager_name'] ?? '');
    $manager_phone = trim($_POST['manager_phone'] ?? '');
    $capacity = ($_POST['capacity'] ?? null) ?: null;
    $status = $_POST['status'] ?? 'active';
    $is_primary = isset($_POST['is_primary']) ? 1 : 0;
    $project_id = ($_POST['project_id'] ?? null) ?: null;
    $notes = trim($_POST['notes'] ?? '');

    // Validate input
    if (empty($warehouse_id)) {
        echo json_encode(['success' => false, 'message' => isShopLabel() ? t('Shop ID is required') : t('Warehouse ID is required')]);
        exit;
    }
    if (empty($warehouse_name)) {
        echo json_encode(['success' => false, 'message' => isShopLabel() ? t('Shop name is required') : t('Warehouse name is required')]);
        exit;
    }
    if (empty($warehouse_code)) {
        echo json_encode(['success' => false, 'message' => isShopLabel() ? t('Shop code is required') : t('Warehouse code is required')]);
        exit;
    }

    // Check if warehouse code already exists (excluding current warehouse)
    $check_stmt = $pdo->prepare("SELECT warehouse_id FROM warehouses WHERE warehouse_code = ? AND warehouse_id != ?");
    $check_stmt->execute([$warehouse_code, $warehouse_id]);
    if ($check_stmt->fetch()) {
        echo json_encode(['success' => false, 'message' => isShopLabel() ? "Shop code '{$warehouse_code}' already exists." : "Warehouse code '{$warehouse_code}' already exists."]);
        exit;
    }

    // Found during the 2026-07-17 warehouse-scope sweep: this endpoint had no
    // scope check at all — any user with edit permission could edit any
    // company warehouse, including reassigning it to any project. Gate on
    // project scope (not userCan('warehouse', ...) — see the equivalent
    // handler in app/bms/stock/warehouses.php for why).
    $cur_proj_stmt = $pdo->prepare("SELECT project_id FROM warehouses WHERE warehouse_id = ?");
    $cur_proj_stmt->execute([$warehouse_id]);
    $cur_project_id = $cur_proj_stmt->fetchColumn();
    if ($cur_project_id !== false && $cur_project_id !== null && !userCan('project', (int)$cur_project_id)) {
        echo json_encode(['success' => false, 'message' => isShopLabel() ? t('Access denied: this shop belongs to a project not in your scope.') : t('Access denied: this warehouse belongs to a project not in your scope.')]);
        exit;
    }
    if ($project_id !== null && !userCan('project', (int)$project_id)) {
        echo json_encode(['success' => false, 'message' => t('Access denied: that project is not in your assigned scope.')]);
        exit;
    }

    try {
        $pdo->beginTransaction();

        // If setting as primary, update all others to not primary
        if ($is_primary) {
            $stmt_primary = $pdo->prepare("UPDATE warehouses SET is_primary = 0 WHERE is_primary = 1 AND warehouse_id != ?");
            $stmt_primary->execute([$warehouse_id]);
        }

        // Combine location info
        $location_info = trim($city);
        if (!empty($country)) $location_info .= ($location_info ? ', ' : '') . $country;

        $query = "UPDATE warehouses SET
            warehouse_name = ?, warehouse_code = ?, location = ?, address = ?, 
            city = ?, state = ?, country = ?, postal_code = ?,
            contact_person = ?, phone = ?, email = ?, 
            capacity = ?, status = ?, is_primary = ?, project_id = ?, notes = ?, updated_by = ?
            WHERE warehouse_id = ?";
        
        $stmt = $pdo->prepare($query);
        $stmt->execute([
            $warehouse_name, $warehouse_code, $location_info, $address,
            $city, $state, $country, $postal_code,
            $manager_name, $phone, $email,
            $capacity, $status, $is_primary, $project_id, $notes, $user_id, $warehouse_id
        ]);

        logActivity($pdo, $user_id, 'Updated Warehouse (via API)', "User updated warehouse: $warehouse_name ($warehouse_code)");
        
        $pdo->commit();
        echo json_encode(['success' => true, 'message' => isShopLabel() ? t('Shop updated successfully!') : t('Warehouse updated successfully!')]);
    } catch (Exception $e) {
        $pdo->rollBack();
        echo json_encode(['success' => false, 'message' => strtr(t('Database error: {0}'), ['{0}' => $e->getMessage()])]);
    }
} else {
    echo json_encode(['success' => false, 'message' => t('Invalid request method')]);
}
