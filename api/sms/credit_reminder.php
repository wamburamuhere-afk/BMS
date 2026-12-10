<?php
// scope-audit: skip — one credit sale by id, guarded by userCan('warehouse', sale's warehouse) below, same as api/sms/sale_receipt.php.
/**
 * api/sms/credit_reminder.php — remind a customer of an unpaid credit sale by SMS, now (sms_plan.md phase 10; used by
 * the app). POST sale_id, phone? (else the customer's number). Uses the company's credit-reminder text; sent by staff,
 * so it does not need the automatic reminder switch. Paid from the company's SMS balance.
 *
 * Guards: signed in, canView('pos') + the sale's shop in scope, canCreate('sms_alerts'), CSRF. A sale that is paid,
 * voided or not on credit is refused; a customer who asked not to get SMS is refused. Once a minute per sale and number.
 */
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
require_once __DIR__ . '/../../roots.php';
require_once __DIR__ . '/../../core/warehouse_scope.php';
require_once __DIR__ . '/../../core/sms_events.php';
require_once __DIR__ . '/../../core/sms.php';
require_once __DIR__ . '/../../core/pos_credit_aging.php';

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
    $st = $pdo->prepare("SELECT s.sale_id, s.customer_id, s.warehouse_id, s.customer_phone, c.customer_name,
                                COALESCE(NULLIF(c.mobile, ''), c.phone) AS phone, COALESCE(c.sms_opt_out, 0) AS opt_out
                           FROM pos_sales s LEFT JOIN customers c ON c.customer_id = s.customer_id WHERE s.sale_id = ?");
    $st->execute([$saleId]);
    $sale = $st->fetch(PDO::FETCH_ASSOC);
    if (!$sale) $out(404, false, t('Sale not found'));
    $wid = $sale['warehouse_id'] !== null && $sale['warehouse_id'] !== '' ? (int)$sale['warehouse_id'] : null;
    if ($wid !== null && !userCan('warehouse', $wid)) $out(403, false, t('Access denied: this shop is not in your assigned scope.'));
    $open = null;
    foreach (posCreditOpenSales($pdo, $sale['customer_id'] ? (int)$sale['customer_id'] : null, ' AND s.sale_id = ' . $saleId) as $r) $open = $r;
    if (!$open || $open['balance_due'] <= 0.01) $out(422, false, t('Nothing is owed on this sale.'));
    if ((int)$sale['opt_out'] === 1) $out(422, false, t('This customer asked not to receive SMS.'));

    $to = trim((string)($_POST['phone'] ?? ''));
    if ($to === '') $to = (string)($sale['phone'] ?: $sale['customer_phone']);
    if (smsNormalizeMsisdn($to) === '') $out(422, false, t('Enter a valid Tanzanian phone number (for example 0712 345 678).'));

    $lang = smsCompanyLang($pdo);
    $body = smsRenderTemplate(smsEventTemplate($pdo, 'credit_reminder', $lang), [
        'customer_name' => trim((string)$open['customer_name']) !== '' ? $open['customer_name'] : ($lang === 'sw' ? 'Mteja' : 'Customer'),
        'receipt_no' => $open['receipt_number'], 'balance' => smsMoney($open['balance_due']), 'days' => (string)(int)$open['days_elapsed'],
        'date' => date('d/m/Y', strtotime((string)$open['sale_date'])), 'company_name' => smsCompanyDisplayName(),
    ]);
    $uid = (int)$_SESSION['user_id'];
    $ok = sendSms($pdo, $to, $body, [
        'context_type' => 'reminder', 'context_id' => $saleId, 'customer_id' => $sale['customer_id'] ?: null,
        'warehouse_id' => $wid, 'created_by' => $uid,
        'dedupe_key' => 'reminder:' . $saleId . ':' . smsNormalizeMsisdn($to) . ':' . date('YmdHi'),
    ]);
    if (!$ok) $out(422, false, sms_last_error() ?: t('The SMS could not be sent.'));
    logActivity($pdo, $uid, 'Sent credit reminder by SMS', 'Receipt ' . $open['receipt_number'] . ' to ' . smsMaskNumber(smsNormalizeMsisdn($to)));
    $out(200, true, t('Reminder sent by SMS.'), ['balance_due' => $open['balance_due']]);
} catch (Throwable $e) {
    error_log('api/sms/credit_reminder: ' . $e->getMessage());
    $out(500, false, t('Something went wrong. Try again.'));
}
