<?php
/**
 * api/stamp/library.php — the company's Stamp Library (digital_stamp_plan.md §7.2).
 *
 * GET  action=list                     stamps (library viewers: all; stampers: those they may use)
 * GET  action=preview&id=N             the stamp's PREVIEW image (never the real image)
 * GET  action=tmp_preview&token=T      preview of a just-processed upload (same session only)
 * GET  action=users&q=...              active users for "who may use it" (Select2)
 * POST action=process                  upload a photo (field "photo") or re-run on token=T with
 *                                      colour_only=auto|1|0 → token + preview + size + ink colour
 * POST action=save                     create (token required) or edit (id) a stamp
 * POST action=archive|restore&id=N
 *
 * The module switch (E-Signature) and every right are checked on each request.
 * A stamp's image cannot be replaced: add a new stamp and archive the old one,
 * so every past stamping keeps showing the stamp that was used.
 */
require_once __DIR__ . '/../../roots.php';
require_once ROOT_DIR . '/core/digital_stamp.php';
require_once ROOT_DIR . '/core/stamp_cleaner.php';

function dstJson(array $body, int $code = 200): void
{
    http_response_code($code);
    header('Content-Type: application/json');
    header('X-Content-Type-Options: nosniff');
    echo json_encode($body);
    exit;
}
function dstRequirePost(): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') dstJson(['success' => false, 'message' => t('Method not allowed')], 405);
    csrf_check();
}
function dstServePng(?string $abs): void
{
    if ($abs === null) dstJson(['success' => false, 'message' => t('Not found')], 404);
    header('Content-Type: image/png');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, max-age=300');
    header('Content-Length: ' . filesize($abs));
    readfile($abs);
    exit;
}
function dstStampOut(PDO $pdo, array $s, bool $withUsers): array
{
    $out = [
        'stamp_id' => (int)$s['stamp_id'], 'name' => $s['name'], 'kind' => $s['kind'],
        'kind_label' => t(dstKinds()[$s['kind']] ?? 'Other'),
        'width_mm' => (float)$s['width_mm'], 'height_mm' => (float)$s['height_mm'],
        'image_w' => (int)$s['image_w_px'], 'image_h' => (int)$s['image_h_px'],
        'ink_color' => $s['ink_color'], 'default_opacity' => (int)$s['default_opacity'],
        'date_box' => $s['date_box_x'] === null ? null : [
            'x' => (float)$s['date_box_x'], 'y' => (float)$s['date_box_y'],
            'w' => (float)$s['date_box_w'], 'h' => (float)$s['date_box_h']],
        'date_format' => $s['date_format'], 'use_scope' => $s['use_scope'], 'status' => $s['status'],
        'preview_url' => buildUrl('api/stamp/library.php') . '?action=preview&id=' . (int)$s['stamp_id'],
    ];
    if ($withUsers) {
        $u = $pdo->prepare("SELECT u.user_id, TRIM(CONCAT(COALESCE(u.first_name,''),' ',COALESCE(u.last_name,''))) AS name, u.username
                              FROM company_stamp_users su JOIN users u ON u.user_id = su.user_id WHERE su.stamp_id = ? ORDER BY name");
        $u->execute([(int)$s['stamp_id']]);
        $out['users'] = array_map(fn($r) => ['id' => (int)$r['user_id'], 'text' => trim($r['name']) !== '' ? trim($r['name']) . ' (' . $r['username'] . ')' : $r['username']],
                                  $u->fetchAll(PDO::FETCH_ASSOC));
    }
    return $out;
}

if (!isAuthenticated()) dstJson(['success' => false, 'message' => t('Unauthorized')], 401);
// APIs never include header.php, where the user's language is loaded.
$_SESSION['user_lang'] = $_SESSION['user_lang'] ?? get_setting('user_language_' . (int)$_SESSION['user_id'], 'en');
loadLanguage($_SESSION['user_lang']);

if (!dstCanOpen() && !dstCanSeeLibrary()) dstJson(['success' => false, 'message' => t('Permission denied')], 403);

$action = (string)($_REQUEST['action'] ?? '');
$me     = (int)$_SESSION['user_id'];

try {
    switch ($action) {

    case 'list': {
        $seeAll = dstCanSeeLibrary();
        $status = (string)($_GET['status'] ?? 'active');
        if (!in_array($status, ['active', 'archived', 'all'], true)) $status = 'active';
        if (!$seeAll) $status = 'active';                 // stampers only ever see usable stamps
        $sql = "SELECT * FROM company_stamps" . ($status === 'all' ? '' : " WHERE status = " . $pdo->quote($status)) . " ORDER BY status, name";
        $rows = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
        $out = [];
        foreach ($rows as $s) {
            if (!$seeAll && !dstUserMayUse($pdo, $s)) continue;
            $out[] = dstStampOut($pdo, $s, $seeAll);
        }
        dstJson(['success' => true, 'stamps' => $out, 'can_manage' => dstCanManage()]);
    }

    case 'preview': {
        $s = dstGetStamp($pdo, (int)($_GET['id'] ?? 0));
        if (!$s) dstJson(['success' => false, 'message' => t('Not found')], 404);
        if (!dstCanSeeLibrary() && !dstUserMayUse($pdo, $s)) dstJson(['success' => false, 'message' => t('Permission denied')], 403);
        dstServePng(dstAbsPath($s['preview_path']));
    }

    case 'tmp_preview': {
        if (!dstCanManage()) dstJson(['success' => false, 'message' => t('Permission denied')], 403);
        $tok = (string)($_GET['token'] ?? '');
        $t = $_SESSION['dst_tmp'][$tok] ?? null;
        dstServePng($t ? dstAbsPath($t['preview']) : null);
    }

    case 'users': {
        if (!dstCanManage()) dstJson(['success' => false, 'message' => t('Permission denied')], 403);
        $q = trim((string)($_GET['q'] ?? ''));
        $sql = "SELECT user_id, username, TRIM(CONCAT(COALESCE(first_name,''),' ',COALESCE(last_name,''))) AS name
                  FROM users WHERE is_active = 1";
        $args = [];
        if ($q !== '') {
            $sql .= " AND (username LIKE ? OR first_name LIKE ? OR last_name LIKE ? OR CONCAT(first_name,' ',last_name) LIKE ?)";
            $like = '%' . str_replace(['%', '_'], ['\\%', '\\_'], $q) . '%';
            $args = [$like, $like, $like, $like];
        }
        $st = $pdo->prepare($sql . " ORDER BY name, username LIMIT 30");
        $st->execute($args);
        $res = array_map(fn($r) => ['id' => (int)$r['user_id'], 'text' => $r['name'] !== '' ? $r['name'] . ' (' . $r['username'] . ')' : $r['username']],
                         $st->fetchAll(PDO::FETCH_ASSOC));
        dstJson(['results' => $res]);
    }

    case 'process': {
        dstRequirePost();
        if (!dstCanManage()) dstJson(['success' => false, 'message' => t('Permission denied')], 403);
        $mode = (string)($_POST['colour_only'] ?? 'auto');
        $colourOnly = $mode === '1' ? true : ($mode === '0' ? false : null);
        $dir = dstStorageDir('stamps');
        dstCleanupTemp();

        $tok = (string)($_POST['token'] ?? '');
        if ($tok !== '') {
            // Re-run the cleaner on the photo already uploaded in this session.
            $t = $_SESSION['dst_tmp'][$tok] ?? null;
            $orig = $t ? dstAbsPath($t['original']) : null;
            if (!$orig) dstJson(['success' => false, 'message' => t('The uploaded photo has expired. Upload it again.')], 410);
        } else {
            $f = $_FILES['photo'] ?? null;
            if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                $tooBig = in_array($f['error'] ?? 0, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true);
                dstJson(['success' => false, 'message' => $tooBig ? t('The photo is larger than 10 MB.') : t('Choose a photo of the stamp to upload.')], 422);
            }
            if ((int)$f['size'] > 10 * 1024 * 1024) dstJson(['success' => false, 'message' => t('The photo is larger than 10 MB.')], 422);
            $mime = @getimagesize($f['tmp_name'])['mime'] ?? '';
            $ext = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp'][$mime] ?? null;
            if ($ext === null) dstJson(['success' => false, 'message' => t('Upload a JPG, PNG or WebP photo of the stamp.')], 422);
            $tok  = bin2hex(random_bytes(16));
            $orig = $dir . "tmp_{$tok}_orig.$ext";
            if (!dstAcceptUpload($f['tmp_name'], $orig)) dstJson(['success' => false, 'message' => t('The upload could not be saved. Please try again.')], 500);
            $_SESSION['dst_tmp'][$tok] = ['original' => dstStorageRel('stamps', basename($orig))];
        }

        $img  = $dir . "tmp_{$tok}_img.png";
        $prev = $dir . "tmp_{$tok}_prev.png";
        @set_time_limit(120);
        $r = dstCleanStamp($orig, $img, $prev, $colourOnly, $err);
        if (!$r) dstJson(['success' => false, 'message' => $err, 'token' => $tok], 422);
        $_SESSION['dst_tmp'][$tok]['image']   = dstStorageRel('stamps', basename($img));
        $_SESSION['dst_tmp'][$tok]['preview'] = dstStorageRel('stamps', basename($prev));
        $_SESSION['dst_tmp'][$tok]['w'] = $r['w']; $_SESSION['dst_tmp'][$tok]['h'] = $r['h'];
        $_SESSION['dst_tmp'][$tok]['at'] = time();
        dstJson(['success' => true, 'token' => $tok, 'image_w' => $r['w'], 'image_h' => $r['h'], 'ink_color' => $r['ink'],
                 'colour_only' => $r['colour_only'],
                 'preview_url' => buildUrl('api/stamp/library.php') . '?action=tmp_preview&token=' . $tok . '&v=' . time()]);
    }

    case 'save': {
        dstRequirePost();
        if (!dstCanManage()) dstJson(['success' => false, 'message' => t('Permission denied')], 403);
        $id = (int)($_POST['id'] ?? 0);
        if ($id) {
            $s = dstGetStamp($pdo, $id);
            if (!$s) dstJson(['success' => false, 'message' => t('Not found')], 404);
            if ($s['status'] !== 'active') dstJson(['success' => false, 'message' => t('Restore the stamp before editing it.')], 409);
            [$v, $err] = dstValidateStampInput($pdo, $_POST, (int)$s['image_w_px'], (int)$s['image_h_px'], $id);
            if ($err) dstJson(['success' => false, 'message' => $err], 422);
            $pdo->beginTransaction();
            $pdo->prepare("UPDATE company_stamps SET name=?, kind=?, width_mm=?, height_mm=?, ink_color=?, default_opacity=?,
                                  date_box_x=?, date_box_y=?, date_box_w=?, date_box_h=?, date_format=?, use_scope=?, updated_by=?
                            WHERE stamp_id=?")
                ->execute([$v['name'], $v['kind'], $v['width_mm'], $v['height_mm'], $v['ink_color'], $v['default_opacity'],
                           $v['date_box_x'], $v['date_box_y'], $v['date_box_w'], $v['date_box_h'], $v['date_format'], $v['use_scope'], $me, $id]);
            $pdo->prepare("DELETE FROM company_stamp_users WHERE stamp_id = ?")->execute([$id]);
            $ins = $pdo->prepare("INSERT INTO company_stamp_users (stamp_id, user_id) VALUES (?, ?)");
            foreach ($v['user_ids'] as $uid) $ins->execute([$id, $uid]);
            $pdo->commit();
            logActivity($pdo, $me, 'Digital Stamp', "Edited stamp #$id ({$v['name']})");
            dstJson(['success' => true, 'message' => t('Stamp saved.'), 'stamp' => dstStampOut($pdo, dstGetStamp($pdo, $id), true)]);
        }

        $tok = (string)($_POST['token'] ?? '');
        $t = $_SESSION['dst_tmp'][$tok] ?? null;
        $img = $t && !empty($t['image']) ? dstAbsPath($t['image']) : null;
        $prev = $t && !empty($t['preview']) ? dstAbsPath($t['preview']) : null;
        $orig = $t ? dstAbsPath($t['original']) : null;
        if (!$img || !$prev || !$orig) dstJson(['success' => false, 'message' => t('Upload the stamp photo first.')], 422);
        [$v, $err] = dstValidateStampInput($pdo, $_POST, (int)$t['w'], (int)$t['h']);
        if ($err) dstJson(['success' => false, 'message' => $err], 422);

        // Final names: random, so a path can never be guessed from the id.
        $dir = dstStorageDir('stamps');
        $key = bin2hex(random_bytes(12));
        $ext = pathinfo($orig, PATHINFO_EXTENSION);
        $fImg = "stamp_{$key}.png"; $fPrev = "stamp_{$key}_preview.png"; $fOrig = "stamp_{$key}_original.$ext";
        if (!rename($img, $dir . $fImg) || !rename($prev, $dir . $fPrev) || !rename($orig, $dir . $fOrig)) {
            foreach ([$fImg, $fPrev, $fOrig] as $f) @unlink($dir . $f);
            dstJson(['success' => false, 'message' => t('The stamp could not be saved. Please try again.')], 500);
        }
        $size = filesize($dir . $fImg) + filesize($dir . $fPrev) + filesize($dir . $fOrig);
        try {
            $pdo->beginTransaction();
            $pdo->prepare("INSERT INTO company_stamps (name, kind, image_path, original_path, preview_path, image_w_px, image_h_px,
                                  width_mm, height_mm, ink_color, default_opacity, date_box_x, date_box_y, date_box_w, date_box_h,
                                  date_format, use_scope, status, file_size, created_by)
                           VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,'active',?,?)")
                ->execute([$v['name'], $v['kind'], dstStorageRel('stamps', $fImg), dstStorageRel('stamps', $fOrig), dstStorageRel('stamps', $fPrev),
                           (int)$t['w'], (int)$t['h'], $v['width_mm'], $v['height_mm'], $v['ink_color'], $v['default_opacity'],
                           $v['date_box_x'], $v['date_box_y'], $v['date_box_w'], $v['date_box_h'], $v['date_format'], $v['use_scope'], $size, $me]);
            $id = (int)$pdo->lastInsertId();
            $ins = $pdo->prepare("INSERT INTO company_stamp_users (stamp_id, user_id) VALUES (?, ?)");
            foreach ($v['user_ids'] as $uid) $ins->execute([$id, $uid]);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            foreach ([$fImg, $fPrev, $fOrig] as $f) @unlink($dir . $f);
            throw $e;
        }
        unset($_SESSION['dst_tmp'][$tok]);
        logActivity($pdo, $me, 'Digital Stamp', "Added stamp #$id ({$v['name']})");
        dstJson(['success' => true, 'message' => t('Stamp added to the library.'), 'stamp' => dstStampOut($pdo, dstGetStamp($pdo, $id), true)]);
    }

    case 'archive':
    case 'restore': {
        dstRequirePost();
        if (!dstCanManage()) dstJson(['success' => false, 'message' => t('Permission denied')], 403);
        $id = (int)($_POST['id'] ?? 0);
        $s = dstGetStamp($pdo, $id);
        if (!$s) dstJson(['success' => false, 'message' => t('Not found')], 404);
        if ($action === 'archive') {
            $pdo->prepare("UPDATE company_stamps SET status='archived', archived_by=?, archived_at=NOW() WHERE stamp_id=?")->execute([$me, $id]);
            logActivity($pdo, $me, 'Digital Stamp', "Archived stamp #$id ({$s['name']})");
            dstJson(['success' => true, 'message' => t('Stamp archived. It can no longer be used, and past stamped documents keep it.')]);
        }
        $dup = $pdo->prepare("SELECT COUNT(*) FROM company_stamps WHERE status='active' AND name=? AND stamp_id<>?");
        $dup->execute([$s['name'], $id]);
        if ($dup->fetchColumn()) dstJson(['success' => false, 'message' => t('Another active stamp already has this name. Rename one of them first.')], 409);
        $pdo->prepare("UPDATE company_stamps SET status='active', archived_by=NULL, archived_at=NULL, updated_by=? WHERE stamp_id=?")->execute([$me, $id]);
        logActivity($pdo, $me, 'Digital Stamp', "Restored stamp #$id ({$s['name']})");
        dstJson(['success' => true, 'message' => t('Stamp restored.')]);
    }

    default:
        dstJson(['success' => false, 'message' => t('Unknown action')], 400);
    }
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    error_log('api/stamp/library.php: ' . $e->getMessage());
    dstJson(['success' => false, 'message' => t('Something went wrong. Please try again.')], 500);
}
