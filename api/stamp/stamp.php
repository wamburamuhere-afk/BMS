<?php
/**
 * api/stamp/stamp.php — the stamping screen's server side (digital_stamp_plan.md §7.3, §8).
 *
 * GET  action=signatures               the user's OWN saved signatures (id, kind, preview url)
 * GET  action=signature_preview&id=N   one of them, as an image (own only)
 * POST action=stamp                    file + marks (JSON) → stamped copy kept; {reference, title, download_url}
 * GET  action=download&id=N[&file=original]  the stamped copy (or the original)
 *
 * Module switch and rights are checked on every request: stamping needs the
 * digital_stamp create right; downloading needs the view right and the
 * document must be the user's own, unless they may see everyone's history.
 */
require_once __DIR__ . '/../../roots.php';
require_once ROOT_DIR . '/core/digital_stamp_engine.php';

function dssJson(array $body, int $code = 200): void
{
    http_response_code($code);
    header('Content-Type: application/json');
    header('X-Content-Type-Options: nosniff');
    echo json_encode($body);
    exit;
}

if (!isAuthenticated()) dssJson(['success' => false, 'message' => t('Unauthorized')], 401);
$_SESSION['user_lang'] = $_SESSION['user_lang'] ?? get_setting('user_language_' . (int)$_SESSION['user_id'], 'en');
loadLanguage($_SESSION['user_lang']);

$action = (string)($_REQUEST['action'] ?? '');
$me     = (int)$_SESSION['user_id'];
if (!($action === 'download' ? dstCanOpen() : dstCanStamp())) dssJson(['success' => false, 'message' => t('Permission denied')], 403);

try {
    switch ($action) {
        case 'signatures': {
            $q = $pdo->prepare("SELECT id, signature_type FROM user_signatures WHERE user_id = ? AND status = 'active' ORDER BY created_at DESC, id DESC LIMIT 20");
            $q->execute([$me]);
            $out = [];
            $kinds = ['drawn' => t('Drawn'), 'uploaded' => t('Uploaded'), 'typed' => t('Typed')];
            $n = 0;
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $s) {
                if (!dstOwnSignatureFile($pdo, (int)$s['id'], $me)) continue;   // file missing: not offered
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
            $abs = dstOwnSignatureFile($pdo, (int)($_GET['id'] ?? 0), $me);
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

        case 'stamp': {
            if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') dssJson(['success' => false, 'message' => t('Method not allowed')], 405);
            // Over the server's post_max_size PHP drops the whole request body: say so, not "add a stamp".
            if (!$_POST && !$_FILES && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) dssJson(['success' => false, 'message' => t('The file is larger than 25 MB.')], 413);
            csrf_check();
            $r = dstStampDocument($pdo, (array)($_FILES['file'] ?? []), (string)($_POST['marks'] ?? ''));
            dssJson([
                'success' => true,
                'reference' => $r['reference'],
                'title' => $r['title'],
                'pages' => $r['pages'],
                'download_url' => buildUrl('api/stamp/stamp.php') . '?action=download&id=' . $r['id'],
            ]);
        }

        case 'download': {
            $q = $pdo->prepare("SELECT * FROM stamped_documents WHERE stamped_id = ?");
            $q->execute([(int)($_GET['id'] ?? 0)]);
            $d = $q->fetch(PDO::FETCH_ASSOC);
            if (!$d || ((int)$d['stamped_by'] !== $me && !dstCanSeeAllHistory())) dssJson(['success' => false, 'message' => t('Not found')], 404);
            $original = ($_GET['file'] ?? '') === 'original';
            $abs = dstAbsPath((string)($original ? $d['original_path'] : $d['stamped_path']));
            if ($abs === null) dssJson(['success' => false, 'message' => t('This file is no longer on the server.')], 410);
            $title = dstCleanTitle((string)$d['title']);
            $stem = preg_replace('/\.(pdf|jpe?g|png)$/i', '', $title);
            if ($original) {
                $ext = strtolower(pathinfo($abs, PATHINFO_EXTENSION));
                $mime = ['pdf' => 'application/pdf', 'jpg' => 'image/jpeg', 'png' => 'image/png'][$ext] ?? 'application/octet-stream';
                $name = $stem . '.' . $ext;
            } else {
                $mime = 'application/pdf';
                $name = $stem . '_stamped.pdf';
            }
            $ascii = preg_replace('/[^A-Za-z0-9._ -]+/', '_', $name);
            header('Content-Type: ' . $mime);
            header('X-Content-Type-Options: nosniff');
            header('Cache-Control: private, no-store');
            header("Content-Disposition: attachment; filename=\"" . $ascii . "\"; filename*=UTF-8''" . rawurlencode($name));
            header('Content-Length: ' . filesize($abs));
            readfile($abs);
            exit;
        }

        default:
            dssJson(['success' => false, 'message' => t('Unknown action')], 400);
    }
} catch (DstRefusal $e) {
    dssJson(['success' => false, 'message' => $e->getMessage()], $e->http);
} catch (Throwable $e) {
    error_log('[digital_stamp] stamp api: ' . $e->getMessage());
    dssJson(['success' => false, 'message' => t('Something went wrong. Please try again.')], 500);
}
