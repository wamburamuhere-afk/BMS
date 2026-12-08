<?php
// File: api/account/review_quotation.php
// Workflow transition: pending -> reviewed. Stamps reviewed_by / reviewed_at.
require_once __DIR__ . '/../../roots.php';
require_once __DIR__ . '/../../core/permissions.php';
require_once __DIR__ . '/../../core/workflow.php';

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

if (!canReview('sales_orders')) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => t('Access Denied: You do not have permission to review quotations')]);
    exit;
}

try {
    global $pdo;

    $id = intval($_POST['quotation_id'] ?? $_POST['id'] ?? 0);
    if (!$id) {
        throw new Exception(t("Missing quotation ID"));
    }

    // Phase C — block reviews against quotations on projects not in user scope
    assertScopeForRecord('quotations', 'sales_order_id', $id);

    $stmt = $pdo->prepare("SELECT order_number, status FROM quotations WHERE sales_order_id = ?");
    $stmt->execute([$id]);
    $quote = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$quote) {
        throw new Exception(t("Quotation not found"));
    }
    if ($quote['status'] !== 'pending') {
        throw new Exception(strtr(t('Only a pending quotation can be reviewed (current status: {0}).'), ['{0}' => ucfirst($quote['status'])]));
    }

    $actor = workflowActorSnapshot();

    $pdo->prepare("
        UPDATE quotations
        SET status = 'reviewed', reviewed_by = ?, reviewed_at = NOW(), updated_by = ?, updated_at = NOW()
        WHERE sales_order_id = ?
    ")->execute([$_SESSION['user_id'], $_SESSION['user_id'], $id]);

    workflowCaptureSignature($pdo, 'quotation', $id, 'reviewed',
        $_SESSION['user_id'], $actor['name'], $actor['role']);

    logActivity($pdo, $_SESSION['user_id'], 'Review Quotation',
        "{$actor['name']} marked Quotation #{$quote['order_number']} as reviewed");

    echo json_encode(['success' => true, 'message' => t('Quotation marked as reviewed.')]);

} catch (Exception $e) {
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
}
