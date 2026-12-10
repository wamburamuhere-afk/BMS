<?php
// scope-audit: skip — reads the company's own SMS wallet (control DB, this tenant only) and its own log through smsCompanyLog (shop scope inside); POSTs run the web endpoints, which carry their own scope checks
/**
 * api/mobile/sms.php — SMS for the Flutter app (sms_plan.md phase 10). Same rules as the web SMS page.
 *
 *   GET  ?action=status              enabled, balance, low, price, sender, this month, test mode, can_send
 *   GET  ?action=messages[&status=&limit=]   the company's SMS log (shop scope for non-admins), newest first
 *   POST action=preview   body                      text as sent (company name in front), parts, cost
 *   POST action=send      to | customer_id, body    one SMS now                     (api/sms/company.php)
 *   POST action=receipt   sale_id[, phone]          a sale's receipt by SMS          (api/sms/sale_receipt.php)
 *   POST action=reminder  sale_id[, phone]          remind of an unpaid credit sale  (api/sms/credit_reminder.php)
 *
 * Rights: view sms_alerts to read; create sms_alerts to send (receipt and reminder also need view pos and the sale's
 * shop in scope). POST bodies may be JSON or form fields; optional client_uuid makes a POST safe to retry (sent once).
 */
header('Content-Type: application/json');
header('Cache-Control: no-store');
require_once __DIR__ . '/../../roots.php';
require_once __DIR__ . '/../../core/mobile_auth.php';
mobileBearerAuth();
mobileJsonBody();

if (!isAuthenticated()) { http_response_code(401); echo json_encode(['success' => false, 'message' => 'Unauthorized']); exit; }
if (!canView('sms_alerts')) { http_response_code(403); echo json_encode(['success' => false, 'message' => t('You do not have permission to use SMS.')]); exit; }
require_once __DIR__ . '/../../core/sms_company.php';
global $pdo;

$action = (string)($_POST['action'] ?? $_GET['action'] ?? '');

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    if ($action === 'status') {
        $s = smsCompanyStatus();
        echo json_encode(['success' => true, 'data' => [
            'available' => $s['available'], 'enabled' => $s['enabled'], 'balance' => $s['balance'], 'low' => $s['low'],
            'low_threshold' => $s['low_threshold'], 'price' => $s['price'], 'sender' => $s['sender'], 'prefix' => $s['prefix'],
            'month_sms' => $s['month_parts'], 'month_tzs' => $s['month_tzs'], 'test_mode' => $s['test_mode'],
            'can_send' => canCreate('sms_alerts') && $s['enabled'], 'reason' => $s['reason'],
        ]]);
        exit;
    }
    if ($action === 'messages') {
        $limit = max(1, min(200, (int)($_GET['limit'] ?? 50)));
        $rows = smsCompanyLog($pdo, ['status' => (string)($_GET['status'] ?? '')], $limit);
        $data = array_map(static fn(array $r) => [
            'id' => (int)$r['id'], 'to' => (string)$r['recipient'], 'customer_id' => $r['customer_id'] !== null ? (int)$r['customer_id'] : null,
            'customer_name' => $r['customer_name'], 'text' => (string)$r['body'], 'status' => (string)$r['status'],
            'delivery' => in_array($r['delivery_status'], ['delivered', 'undelivered'], true) ? $r['delivery_status'] : null,
            'sms' => (int)$r['segments'], 'cost' => $r['cost'] !== null ? (float)$r['cost'] : null, 'kind' => (string)$r['context_type'],
            'reason' => $r['status'] === 'sent' && $r['delivery_status'] !== 'undelivered' ? null : $r['last_error'],
            'sent_by' => $r['sent_by'], 'created_at' => (string)$r['created_at'], 'sent_at' => $r['sent_at'],
        ], $rows);
        echo json_encode(['success' => true, 'data' => $data]);
        exit;
    }
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => t('Unknown action.')]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); echo json_encode(['success' => false, 'message' => t('Method not allowed.')]); exit; }
$files = ['preview' => 'sms/company.php', 'send' => 'sms/company.php', 'receipt' => 'sms/sale_receipt.php', 'reminder' => 'sms/credit_reminder.php'];
if (!isset($files[$action])) { http_response_code(400); echo json_encode(['success' => false, 'message' => t('Unknown action.')]); exit; }
$_REQUEST['action'] = $_POST['action'] = $action;
// The Bearer token is the authentication, so the web endpoint's CSRF check passes for this request.
if (!empty($GLOBALS['BMS_MOBILE_TOKEN_ID'])) $_POST['_csrf'] = csrf_token();
$file = __DIR__ . '/../' . $files[$action];
mobileRun($pdo, 'sms/' . $action, $action === 'preview' ? null : ($_POST['client_uuid'] ?? null), function () use ($file) {
    global $pdo;
    require $file;
});
