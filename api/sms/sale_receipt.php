<?php
// scope-audit: skip — one sale by id, guarded by userCan('warehouse', sale's warehouse) below, same as api/pos/print_receipt.php.
/**
 * api/sms/sale_receipt.php — send a sale's receipt by SMS, from the sale record (sms_plan.md B6: the till itself is
 * not changed). POST sale_id, phone? (else the customer's number). Sent now; paid from the company's SMS balance.
 *
 * Guards: signed in, canView('pos') + the sale's warehouse in scope (as the receipt page), canCreate('sms_alerts'),
 * CSRF. A customer who asked not to get SMS is refused. A double click within the same minute sends once.
 */
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
require_once __DIR__ . '/../../roots.php';
require_once __DIR__ . '/../../core/warehouse_scope.php';
require_once __DIR__ . '/../../core/sms_events.php';
require_once __DIR__ . '/../../core/sms.php';

$out = function (int $code, bool $ok, string $msg, array $extra = []) {
    http_response_code($code);
    echo json_encode(['success' => $ok, 'message' => $msg] + $extra);
    exit;
};
if (!isAuthenticated()) $out(401, false, t('Your session has ended. Please sign in again.'));
if ($_SERVER['REQUEST_METHOD'] !== 'POST') $out(405, false, t('Method not allowed.'));
csrf_check();
if (!canView('pos') || !canCreate('sms_alerts')) $out(403, false, t('You do not have permission to send SMS.'));
global $pdo;

try {
    $saleId = (int)($_POST['sale_id'] ?? 0);
    $st = $pdo->prepare("SELECT s.sale_id, s.receipt_number, s.grand_total, s.sale_date, s.warehouse_id, s.customer_id, s.customer_phone,
                                c.customer_name, COALESCE(NULLIF(c.mobile, ''), c.phone) AS phone, COALESCE(c.sms_opt_out, 0) AS opt_out
                           FROM pos_sales s LEFT JOIN customers c ON c.customer_id = s.customer_id WHERE s.sale_id = ?");
    $st->execute([$saleId]);
    $sale = $st->fetch(PDO::FETCH_ASSOC);
    if (!$sale) $out(404, false, t('Sale not found'));
    $wid = $sale['warehouse_id'] !== null && $sale['warehouse_id'] !== '' ? (int)$sale['warehouse_id'] : null;
    if ($wid !== null && !userCan('warehouse', $wid)) $out(403, false, t('Access denied: this shop is not in your assigned scope.'));
    if ((int)$sale['opt_out'] === 1) $out(422, false, t('This customer asked not to receive SMS.'));

    $to = trim((string)($_POST['phone'] ?? ''));
    if ($to === '') $to = (string)($sale['phone'] ?: $sale['customer_phone']);
    if (smsNormalizeMsisdn($to) === '') $out(422, false, t('Enter a valid Tanzanian phone number (for example 0712 345 678).'));

    $lang = smsCompanyLang($pdo);
    $body = smsRenderTemplate(smsEventTemplate($pdo, 'sale_receipt', $lang), [
        'customer_name' => trim((string)$sale['customer_name']) !== '' ? $sale['customer_name'] : ($lang === 'sw' ? 'Mteja' : 'Customer'),
        'receipt_no' => $sale['receipt_number'], 'amount' => smsMoney($sale['grand_total']),
        'date' => date('d/m/Y', strtotime((string)$sale['sale_date'])), 'company_name' => smsCompanyDisplayName(),
    ]);
    $uid = (int)$_SESSION['user_id'];
    $ok = sendSms($pdo, $to, $body, [
        'context_type' => 'sale_receipt', 'context_id' => $saleId, 'customer_id' => $sale['customer_id'] ?: null,
        'warehouse_id' => $wid, 'created_by' => $uid,
        'dedupe_key' => 'sale_receipt:' . $saleId . ':' . smsNormalizeMsisdn($to) . ':' . date('YmdHi'),
    ]);
    if (!$ok) $out(422, false, sms_last_error() ?: t('The SMS could not be sent.'));
    logActivity($pdo, $uid, 'Sent receipt by SMS', 'Receipt ' . $sale['receipt_number'] . ' to ' . smsMaskNumber(smsNormalizeMsisdn($to)));
    $out(200, true, t('Receipt sent by SMS.'));
} catch (Throwable $e) {
    error_log('api/sms/sale_receipt: ' . $e->getMessage());
    $out(500, false, t('Something went wrong. Try again.'));
}
