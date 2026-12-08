<?php
require_once __DIR__ . '/../../roots.php';
global $pdo, $pdo_accounts;

header('Content-Type: application/json');

try {
    // Check if user is authenticated
    if (!isAuthenticated()) {
        http_response_code(401);
        echo json_encode(['success' => false, 'message' => 'Unauthorized']);
        exit;
    }

    // Get expense ID
    $expense_id = isset($_GET['id']) ? intval($_GET['id']) : 0;

    if ($expense_id <= 0) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => t('Invalid expense ID')]);
        exit;
    }

    assertScopeForRecord('expenses', 'expense_id', $expense_id);

    // Fetch expense with related data
    $sql = "
        SELECT
            e.*,
            ea.account_name as expense_account_name,
            ea.account_code as expense_account_code,
            ba.account_name as bank_account_name,
            ba.account_code as bank_account_code,
            u.username as created_by_name,
            u2.username as updated_by_name,
            CASE
                WHEN e.paid_to_type = 'supplier'        THEN (SELECT supplier_name FROM suppliers       WHERE supplier_id  = e.paid_to_id)
                WHEN e.paid_to_type = 'sub_contractor'  THEN (SELECT supplier_name FROM sub_contractors WHERE supplier_id  = e.paid_to_id)
                WHEN e.paid_to_type = 'staff'           THEN (SELECT CONCAT(first_name, ' ', last_name) FROM employees    WHERE employee_id = e.paid_to_id)
                WHEN e.paid_to_type = 'other'           THEN e.payee_manual_name
                ELSE e.vendor
            END as paid_to_name
        FROM expenses e
        LEFT JOIN accounts ea ON e.expense_account_id = ea.account_id
        LEFT JOIN accounts ba ON e.bank_account_id = ba.account_id
        LEFT JOIN users u ON e.created_by = u.user_id
        LEFT JOIN users u2 ON e.updated_by = u2.user_id
        WHERE e.expense_id = ?
    ";

    $stmt = $pdo->prepare($sql);
    $stmt->execute([$expense_id]);
    $expense = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$expense) {
        http_response_code(404);
        echo json_encode(['success' => false, 'message' => t('Expense not found')]);
        exit;
    }

    // Decode stored JSON so JS receives an array, not a string
    if (!empty($expense['expense_items'])) {
        $expense['expense_items'] = json_decode($expense['expense_items'], true) ?: [];
    } else {
        $expense['expense_items'] = [];
    }

    // Fetch associated categories (Many-to-Many)
    $catStmt = $pdo->prepare("
        SELECT ec.id, ec.name 
        FROM expense_category_map ecm 
        JOIN expense_categories ec ON ecm.category_id = ec.id 
        WHERE ecm.expense_id = ?
    ");
    $catStmt->execute([$expense_id]);
    $expense['categories'] = $catStmt->fetchAll(PDO::FETCH_ASSOC);
    $expense['category_ids'] = array_column($expense['categories'], 'id');

    echo json_encode([
        'success' => true,
        'data' => $expense
    ]);

} catch (PDOException $e) {
    error_log("Database error in get_expense.php: " . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => strtr(t('Database error: {0}'), ['{0}' => $e->getMessage()])]);
} catch (Exception $e) {
    error_log("Error in get_expense.php: " . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => strtr(t('Server error: {0}'), ['{0}' => $e->getMessage()])]);
}
?>
