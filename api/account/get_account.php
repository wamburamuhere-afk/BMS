<?php
// ajax/get_account.php
require_once __DIR__ . '/../../roots.php';
global $pdo, $pdo_accounts;
header('Content-Type: application/json');

try {
    $account_id = $_GET['account_id'] ?? '';
    
    if (empty($account_id)) {
        throw new Exception(t('Account ID is required'));
    }
    
    $stmt = $pdo->prepare("
        SELECT 
            a.account_id,
            a.account_code,
            a.account_name,
            at.type_name as account_type,
            at.category,
            a.category_id,
            a.sub_type_id,
            st.name as sub_type_name,
            st.code as sub_type_code,
            a.description,
            a.opening_balance,
            a.current_balance,
            a.parent_account_id,
            a.level,
            a.is_system,
            a.normal_balance,
            a.status
        FROM accounts a
        LEFT JOIN account_types at ON a.account_type_id = at.type_id
        LEFT JOIN account_sub_types st ON a.sub_type_id = st.sub_type_id
        WHERE a.account_id = ?
    ");
    
    $stmt->execute([$account_id]);
    $account = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$account) {
        throw new Exception(t('Account not found'));
    }
    
    echo json_encode([
        'success' => true,
        'account' => $account
    ]);
    
} catch (Exception $e) {
    echo json_encode([
        'success' => false,
        'message' => $e->getMessage()
    ]);
}
?>
