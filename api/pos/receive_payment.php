<?php
// scope-audit: skip — acts on one POS sale by primary key under canEdit('pos'); POS project scope deferred (see pos.php)
/**
 * API: Receive a payment against a credit / partially-paid POS sale
 * ----------------------------------------------------------------------------
 * Records a payment in pos_sale_payments, recomputes the sale's payment_status
 * (pending → partial → paid) and, for cash, adds the money to the operator's
 * active shift drawer. Lets a POS sale sold on credit be settled later — fully
 * operational (no GL posting; the system-wide double-entry layer is a separate
 * future project, see double_entry_integration_plan.md).
 *
 * POST (form-encoded): sale_id, amount, payment_method, reference?
 * Permission: canEdit('pos')
 */
require_once __DIR__ . '/../../roots.php';
require_once __DIR__ . '/../../core/mobile_auth.php'; mobileBearerAuth(); mobileJsonBody();
// Respect the caller's saved language preference (set by header.php on their
// last page load) so t()-wrapped messages below come back in the right
// language, not always English.
if (isset($_SESSION['user_lang'])) {
    loadLanguage($_SESSION['user_lang']);
}

require_once __DIR__ . '/../../core/permissions.php';
require_once __DIR__ . '/../../core/warehouse_scope.php';

header('Content-Type: application/json');

if (!isAuthenticated()) { http_response_code(401); echo json_encode(['success' => false, 'message' => t('Unauthorized')]); exit; }
if (!canEdit('pos'))    { http_response_code(403); echo json_encode(['success' => false, 'message' => wLabel('You do not have permission to receive POS payments', 'You do not have permission to receive payments')]); exit; }
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); echo json_encode(['success' => false, 'message' => t('Method not allowed')]); exit; }
if (empty($_SERVER['HTTP_AUTHORIZATION'])) csrf_check();

$sale_id = (int)($_POST['sale_id'] ?? 0);
$amount  = round((float)($_POST['amount'] ?? 0), 2);
$method  = $_POST['payment_method'] ?? 'cash';
$reference = trim($_POST['reference'] ?? '');

$allowed = ['cash','card','mobile_money','bank_transfer','voucher','loyalty_points'];
if ($sale_id <= 0)                     { http_response_code(422); echo json_encode(['success' => false, 'message' => t('Invalid sale.')]); exit; }
if ($amount <= 0)                      { http_response_code(422); echo json_encode(['success' => false, 'message' => t('Enter a payment amount greater than zero.')]); exit; }
if (!in_array($method, $allowed, true)){ http_response_code(422); echo json_encode(['success' => false, 'message' => t('Invalid payment method.')]); exit; }

// Idempotency: a client_uuid lets the Flutter app retry a credit-settlement safely.
$pay_client_uuid = '';
$rawPayUuid = trim($_POST['client_uuid'] ?? '');
if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $rawPayUuid)) {
    $pay_client_uuid = $rawPayUuid;
    try {
        global $pdo;
        // Simple point-lookup — no aggregate so MySQL returns 0 rows (not a
        // synthetic NULL row) when nothing matches, preventing false idempotent hits.
        $pDupChk = $pdo->prepare("SELECT psp.payment_id, ps.payment_status
                                     FROM pos_sale_payments psp
                                     JOIN pos_sales ps ON ps.sale_id = psp.sale_id
                                    WHERE psp.client_uuid = ? LIMIT 1");
        $pDupChk->execute([$pay_client_uuid]);
        if ($pDup = $pDupChk->fetch(PDO::FETCH_ASSOC)) {
            echo json_encode([
                'success'        => true,
                'idempotent'     => true,
                'message'        => t('Payment already recorded.'),
                'payment_status' => $pDup['payment_status'],
            ]);
            exit;
        }
    } catch (PDOException $_pIdemp) {
        $pay_client_uuid = '';
    }
}

try {
    global $pdo;
    $pdo->beginTransaction();

    $st = $pdo->prepare("SELECT * FROM pos_sales WHERE sale_id = ? FOR UPDATE");
    $st->execute([$sale_id]);
    $sale = $st->fetch(PDO::FETCH_ASSOC);
    if (!$sale)                              { throw new Exception(t('Sale not found.')); }
    if ((int)$sale['is_return_sale'] === 1)  { throw new Exception(t('Cannot take a payment on a return.')); }
    if ($sale['sale_status'] === 'voided')   { throw new Exception(t('This sale is voided.')); }

    $wid = $sale['warehouse_id'] !== null && $sale['warehouse_id'] !== '' ? (int)$sale['warehouse_id'] : null;
    if ($wid !== null && !userCan('warehouse', $wid)) {
        throw new Exception(isShopLabel(true) ? t('Access denied: this shop is not in your assigned scope.') : t('Access denied: this warehouse is not in your assigned scope.'));
    }

    $grand = (float)$sale['grand_total'];
    $paid  = (float)$pdo->query("SELECT COALESCE(SUM(amount),0) FROM pos_sale_payments WHERE sale_id = " . (int)$sale_id)->fetchColumn();
    $balance = round($grand - $paid, 2);
    if ($balance <= 0.01) { throw new Exception(t('This sale is already fully paid.')); }
    if ($amount > $balance + 0.01) { throw new Exception(strtr(t('Payment exceeds the balance due ({0}).'), ['{0}' => (number_format($balance,2))])); }

    // Record the payment.
    $pdo->prepare("INSERT INTO pos_sale_payments (client_uuid, sale_id, amount, payment_method, reference, notes, received_by, created_at)
                   VALUES (?, ?, ?, ?, ?, 'Payment received', ?, NOW())")
        ->execute([$pay_client_uuid ?: null, $sale_id, $amount, $method, ($reference !== '' ? $reference : null), $_SESSION['user_id']]);
    $pos_payment_id = (int)$pdo->lastInsertId();

    // Recompute status.
    $new_paid    = round($paid + $amount, 2);
    $new_balance = round($grand - $new_paid, 2);
    $new_status  = $new_balance <= 0.01 ? 'paid' : 'partial';
    $pdo->prepare("UPDATE pos_sales SET payment_status = ?, updated_at = NOW() WHERE sale_id = ?")
        ->execute([$new_status, $sale_id]);

    // Cash payments land in the operator's active shift drawer.
    if ($method === 'cash') {
        $active = $pdo->prepare("SELECT shift_id FROM cash_register_shifts WHERE user_id = ? AND status = 'active' LIMIT 1");
        $active->execute([$_SESSION['user_id']]);
        if ($shift = $active->fetchColumn()) {
            $pdo->prepare("INSERT INTO cash_register_transactions
                              (shift_id, transaction_type, amount, payment_method, reference_number, sale_id, reason, created_by, created_at)
                           VALUES (?, 'cash_in', ?, 'cash', ?, ?, 'POS credit settlement', ?, NOW())")
                ->execute([$shift, $amount, $sale['receipt_number'], $sale_id, $_SESSION['user_id']]);
        }
    }

    $pdo->commit();

    logActivity($pdo, $_SESSION['user_id'], "Received POS payment {$amount} on Sale #{$sale['receipt_number']} (balance " . number_format($new_balance, 2) . ")");

    // Platform SMS (sms_plan.md C): "payment received" to the customer, when switched on. After commit, never undoes it.
    if (!empty($sale['customer_id'])) {
        require_once __DIR__ . '/../../core/sms_events.php';
        smsEventFire($pdo, 'payment_received', [
            'customer_id' => (int)$sale['customer_id'], 'context_id' => $pos_payment_id, 'warehouse_id' => $sale['warehouse_id'] ?: null,
            'created_by' => (int)$_SESSION['user_id'], 'dedupe_key' => 'payment_received:pos:' . $pos_payment_id,
            'vars' => ['amount' => smsMoney($amount), 'reference' => $sale['receipt_number'], 'balance' => smsMoney($new_balance), 'date' => date('d/m/Y')],
        ]);
    }
    logAudit($pdo, $_SESSION['user_id'], 'pos_payment_received', [
        'entity_type' => 'pos_sale', 'entity_id' => $sale_id,
        'new_values' => ['amount' => $amount, 'method' => $method, 'balance_due' => $new_balance, 'payment_status' => $new_status],
    ]);

    echo json_encode([
        'success' => true,
        'message' => $new_balance <= 0.01 ? t('Payment received — sale fully settled.') : sprintf(t('Payment received. Balance due: %s'), number_format($new_balance, 2)),
        'payment_status' => $new_status,
        'amount_paid' => $new_paid,
        'balance_due' => $new_balance,
    ]);

} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    error_log('receive_payment: ' . $e->getMessage());
    $httpCode = in_array((int)$e->getCode(), [403, 409, 422]) ? (int)$e->getCode() : 500;
    http_response_code($httpCode);
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
}
