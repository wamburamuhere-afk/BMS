<?php
/**
 * api/stamp/stamp.php — the stamping screen's server side (digital_stamp_plan.md §7.3, §8).
 *
 * GET  action=signatures               the user's OWN saved signatures (id, kind, preview url)
 * GET  action=signature_preview&id=N   one of them, as an image (own only)
 *
 * The stamping itself (action=stamp) arrives with the server engine (Phase 4).
 * Module switch and rights are checked on every request: stamping needs the
 * digital_stamp create right.
 */
require_once __DIR__ . '/../../roots.php';
require_once ROOT_DIR . '/core/digital_stamp.php';

function dssJson(array $body, int $code = 200): void
{
    http_response_code($code);
    header('Content-Type: application/json');
    header('X-Content-Type-Options: nosniff');
    echo json_encode($body);
    exit;
}

/** A saved signature of this user → its file, or null. Signatures live under uploads/signatures/<user>/. */
function dssOwnSignatureFile(PDO $pdo, int $id, int $me): ?string
{
    $q = $pdo->prepare("SELECT file_path FROM user_signatures WHERE id = ? AND user_id = ? AND status = 'active'");
    $q->execute([$id, $me]);
    $rel = ltrim(str_replace('\\', '/', (string)$q->fetchColumn()), '/');
    if ($rel === '' || strpos($rel, '..') !== false || strpos($rel, 'uploads/signatures/' . $me . '/') !== 0) return null;
    $abs = ROOT_DIR . '/' . $rel;
    return is_file($abs) ? $abs : null;
}

if (!isAuthenticated()) dssJson(['success' => false, 'message' => t('Unauthorized')], 401);
$_SESSION['user_lang'] = $_SESSION['user_lang'] ?? get_setting('user_language_' . (int)$_SESSION['user_id'], 'en');
loadLanguage($_SESSION['user_lang']);

if (!dstCanStamp()) dssJson(['success' => false, 'message' => t('Permission denied')], 403);

$action = (string)($_REQUEST['action'] ?? '');
$me     = (int)$_SESSION['user_id'];

try {
    switch ($action) {
        case 'signatures': {
            $q = $pdo->prepare("SELECT id, signature_type FROM user_signatures WHERE user_id = ? AND status = 'active' ORDER BY created_at DESC, id DESC LIMIT 20");
            $q->execute([$me]);
            $out = [];
            $kinds = ['drawn' => t('Drawn'), 'uploaded' => t('Uploaded'), 'typed' => t('Typed')];
            $n = 0;
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $s) {
                if (!dssOwnSignatureFile($pdo, (int)$s['id'], $me)) continue;   // file missing: not offered
                $n++;
                $out[] = [
                    'id' => (int)$s['id'],
                    'label' => t('Signature') . ' ' . $n . ' (' . ($kinds[$s['signature_type']] ?? $s['signature_type']) . ')',
                    'preview_url' => buildUrl('api/stamp/stamp.php') . '?action=signature_preview&id=' . (int)$s['id'],
                ];
            }
            dssJson(['success' => true, 'signatures' => $out]);
        }

        case 'signature_preview': {
            $abs = dssOwnSignatureFile($pdo, (int)($_GET['id'] ?? 0), $me);
            if ($abs === null) dssJson(['success' => false, 'message' => t('Not found')], 404);
            $mime = (string)(@getimagesize($abs)['mime'] ?? '');
            if (!in_array($mime, ['image/png', 'image/jpeg', 'image/webp', 'image/gif'], true)) dssJson(['success' => false, 'message' => t('Not found')], 404);
            header('Content-Type: ' . $mime);
            header('X-Content-Type-Options: nosniff');
            header('Cache-Control: private, max-age=300');
            header('Content-Length: ' . filesize($abs));
            readfile($abs);
            exit;
        }

        default:
            dssJson(['success' => false, 'message' => t('Unknown action')], 400);
    }
} catch (Throwable $e) {
    error_log('[digital_stamp] stamp api: ' . $e->getMessage());
    dssJson(['success' => false, 'message' => t('Something went wrong. Please try again.')], 500);
}
