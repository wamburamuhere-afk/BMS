<?php
/**
 * actions/superadmin_enquiries.php — mark a website enquiry answered, or move it back to open
 * (app/superadmin/enquiries.php, core/website_enquiries.php).
 *
 * Guard order mirrors actions/superadmin_module_requests.php exactly:
 * correct host, signed-in operator, POST only, CSRF.
 */
require_once __DIR__ . '/../core/tenant_admin.php';
require_once __DIR__ . '/../core/website_enquiries.php';
require_once __DIR__ . '/../helpers.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

assertSuperadminHost();
superadminSessionReady();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => t('Method not allowed.')]);
    exit;
}

$me = currentSuperadmin();
if ($me === null) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => t('Your session has ended. Please sign in again.')]);
    exit;
}

csrf_check();

$action = (string)($_POST['action'] ?? '');
$id     = (int)($_POST['id'] ?? 0);
if (!in_array($action, ['answered', 'open'], true) || $id <= 0) {
    http_response_code(422);
    echo json_encode(['success' => false, 'message' => t('Invalid request.')]);
    exit;
}

$by = trim((string)($me['name'] ?? '')) !== '' ? (string)$me['name'] : (string)($me['email'] ?? 'superadmin');
$r  = websiteEnquirySetAnswered($id, $action === 'answered', $by);
if (!$r['ok']) http_response_code(422);
echo json_encode(['success' => $r['ok'], 'message' => $r['message']]);
