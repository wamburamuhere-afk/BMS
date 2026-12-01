<?php
/**
 * actions/website_enquiry.php — POST target of the Contact form on the public website (landing.php /contact).
 *
 * Public and unauthenticated on purpose: a visitor is never signed in. Its guards: only on the platform's own
 * address (never a company's or Superadmin's), POST only, CSRF token, then core/website_enquiries.php
 * (honeypot, form timer, per-address and platform-wide hourly limits, validation).
 *
 * Answers JSON to the page's script. Without script (plain form post) it redirects back to /contact with the
 * result kept in the session for one page view. The visitor is answered BEFORE the bell and e-mail go out,
 * so a slow mail server never holds the page.
 */
require_once __DIR__ . '/../core/public_site.php';
require_once __DIR__ . '/../core/website_enquiries.php';

if (session_status() === PHP_SESSION_NONE) session_start();

$json = stripos((string)($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json') !== false;
$sw   = ($_POST['lang'] ?? '') === 'sw';
$M    = websiteEnquiryMessages($sw);

$answer = static function (int $status, array $res) use ($json, $sw): void {
    if ($json) {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode(['success' => $res['ok'], 'message' => $res['message']], JSON_UNESCAPED_UNICODE);
        return;
    }
    $_SESSION['website_enquiry_flash'] = ['ok' => $res['ok'], 'message' => $res['message']];
    header('Location: /contact' . ($sw ? '?lang=sw' : ''), true, 303);
};

if (!publicSiteIsPlatformRoot()) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    exit('Not found');
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    header('Content-Type: text/plain; charset=utf-8');
    exit('Method not allowed');
}
// CSRF: an expired session (page left open) gets a clear "reload", in the visitor's language.
$token = (string)($_POST['_csrf'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
if ($token === '' || !hash_equals((string)($_SESSION['csrf_token'] ?? ''), $token)) {
    $answer(419, ['ok' => false, 'message' => $M['reload']]);
    exit;
}

try {
    $ctl = getControlPdo();
} catch (Throwable $e) {
    error_log('website_enquiry: ' . $e->getMessage());
    $answer(503, ['ok' => false, 'message' => $M['failed']]);
    exit;
}

$res = websiteEnquirySubmit($ctl, $_POST, (string)($_SERVER['REMOTE_ADDR'] ?? ''));
$status = ['ok' => 200, 'invalid' => 422, 'bot' => 422, 'stale' => 419, 'throttled' => 429][$res['code']] ?? 500;
$answer($status, $res);

if ($res['ok'] && $res['id']) {
    // Answer the visitor now; the bell and e-mail follow.
    session_write_close();
    if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
    @ignore_user_abort(true);
    @set_time_limit(60);
    websiteEnquiryNotify((int)$res['id']);
}
exit;
