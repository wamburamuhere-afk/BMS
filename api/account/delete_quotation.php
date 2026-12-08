<?php
// File: api/account/delete_quotation.php
// Deletes a quotation (and its items) from the dedicated `quotations` table.
require_once __DIR__ . '/../../roots.php';
require_once __DIR__ . '/../../core/permissions.php';

header('Content-Type: application/json');

if (!isAuthenticated()) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => t('Method not allowed')]);
    exit;
}

if (!canDelete('quotations')) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => t('Access Denied: You do not have permission to delete quotations')]);
    exit;
}

try {
    global $pdo;

    $quotation_id = intval($_POST['quotation_id'] ?? $_POST['order_id'] ?? 0);
    if (!$quotation_id) {
        throw new Exception(t("Missing quotation ID"));
    }

    // Phase C — block deletes against quotations on projects not in user scope
    assertScopeForRecord('quotations', 'sales_order_id', $quotation_id);

    $stmt = $pdo->prepare("SELECT order_number FROM quotations WHERE sales_order_id = ?");
    $stmt->execute([$quotation_id]);
    $quotation = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$quotation) {
        throw new Exception(t("Quotation not found"));
    }

    $pdo->beginTransaction();
    $pdo->prepare("DELETE FROM quotation_items WHERE order_id = ?")->execute([$quotation_id]);
    $pdo->prepare("DELETE FROM quotations WHERE sales_order_id = ?")->execute([$quotation_id]);
    $pdo->commit();

    $user_name = $_SESSION['username'] ?? 'User';
    logActivity($pdo, $_SESSION['user_id'], "Delete quotation",
        "deleted quotation #" . ($quotation['order_number'] ?? 'Unknown') . " with id $quotation_id");

    echo json_encode(['success' => true, 'message' => t('Quotation deleted successfully')]);

} catch (Exception $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
}
