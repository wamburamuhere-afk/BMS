<?php
/**
 * tests/test_digital_stamp_engine_cli.php — Digital Stamp Phase 4: the server
 * stamping engine (digital_stamp_plan.md §8, §10 Phase 4), and Phase 5: the
 * Stamped Documents history and "Check a copy" (§7.4) — tested here because
 * they need real stamped documents.
 *
 * Runs against the local database (not in GitHub CI, which has none) and needs
 * Node. Where every stamp lands is checked independently: the stamped PDF is
 * read back with pdf.js (tests/helpers/inspect_stamped.cjs), the library the
 * stamping screen uses, and compared with the server's own numbers.
 *
 *   php tests/test_digital_stamp_engine_cli.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../roots.php';
require_once ROOT_DIR . '/core/digital_stamp_schema.php';
require_once ROOT_DIR . '/core/digital_stamp_engine.php';
require_once ROOT_DIR . '/core/stamp_cleaner.php';
require_once __DIR__ . '/helpers/make_test_stamps.php';
global $pdo;

$pass = 0; $fail = 0;
function ok($c, $m) { global $pass, $fail; if ($c) { $pass++; echo "  \u{2713} $m\n"; } else { $fail++; echo "  \u{2717} $m\n"; } }
function section($t) { echo "\n\u{2500}\u{2500} $t\n"; }
function near($a, $b, float $tol = 0.05): bool { return is_numeric($a) && is_numeric($b) && abs((float)$a - (float)$b) <= $tol; }

dstEnsureSchema($pdo);
$node = dstNodeBinary();
if ($node === null) { echo "Node is not installed here — the engine cannot be tested.\n"; exit(0); }

// ── Test users: a real admin, and a temporary staff role + users (removed at exit).
$adminUid = (int)$pdo->query("SELECT u.user_id FROM users u JOIN roles r ON r.role_id = u.role_id WHERE r.is_admin = 1 AND u.is_active = 1 ORDER BY u.user_id LIMIT 1")->fetchColumn();
$tag = 'dsteng' . getmypid();
$pdo->prepare("INSERT INTO roles (role_name, is_admin) VALUES (?, 0)")->execute(["DST Engine $tag"]);
$staffRole = (int)$pdo->lastInsertId();
$addUser = $pdo->prepare("INSERT INTO users (username, email, first_name, last_name, role_id, is_admin, is_active) VALUES (?, ?, ?, 'Tester', ?, 0, 1)");
$addUser->execute([$tag, "$tag@example.invalid", 'Stamp', $staffRole]);   $staffUid = (int)$pdo->lastInsertId();
$addUser->execute([$tag . 'b', "{$tag}b@example.invalid", 'Other', $staffRole]); $otherUid = (int)$pdo->lastInsertId();

$work = sys_get_temp_dir() . '/dst_engine_' . getmypid();
@mkdir($work, 0777, true);
$made = ['stamps' => [], 'docs' => [], 'sigs' => [], 'files' => [], 'dirs' => []];
$notifBefore = (int)$pdo->query("SELECT COALESCE(MAX(notification_id), 0) FROM notifications")->fetchColumn();
$logBefore = (int)$pdo->query("SELECT COALESCE(MAX(id), 0) FROM activity_logs")->fetchColumn();
register_shutdown_function(static function () use (&$made, $staffRole, $staffUid, $otherUid, $work, $notifBefore) {
    global $pdo;
    foreach ($made['docs'] as $id) {
        $d = $pdo->query("SELECT original_path, stamped_path FROM stamped_documents WHERE stamped_id = " . (int)$id)->fetch(PDO::FETCH_ASSOC);
        if ($d) foreach ($d as $rel) if ($a = dstAbsPath((string)$rel)) @unlink($a);
        $pdo->exec("DELETE FROM stamped_document_marks WHERE stamped_id = " . (int)$id);
        $pdo->exec("DELETE FROM stamped_documents WHERE stamped_id = " . (int)$id);
    }
    foreach ($made['stamps'] as $id) {
        $s = dstGetStamp($pdo, $id);
        if ($s) foreach (['image_path', 'original_path', 'preview_path'] as $k) if ($a = dstAbsPath((string)$s[$k])) @unlink($a);
        $pdo->exec("DELETE FROM company_stamp_users WHERE stamp_id = " . (int)$id);
        $pdo->exec("DELETE FROM company_stamps WHERE stamp_id = " . (int)$id);
    }
    foreach ($made['sigs'] as $id) $pdo->exec("DELETE FROM user_signatures WHERE id = " . (int)$id);
    foreach ($made['files'] as $f) @unlink($f);
    foreach ($made['dirs'] as $d) @rmdir($d);
    $pdo->prepare("DELETE FROM notifications WHERE notification_id > ? AND event_key = 'digital_stamp.used' AND message LIKE '%Stamp Tester%'")->execute([$notifBefore]);
    $pdo->prepare("DELETE FROM role_permissions WHERE role_id = ?")->execute([$staffRole]);
    $pdo->prepare("DELETE FROM users WHERE user_id IN (?, ?)")->execute([$staffUid, $otherUid]);
    $pdo->prepare("DELETE FROM roles WHERE role_id = ?")->execute([$staffRole]);
    dstRemoveTree($work);
});

/** Replace the temporary role's grants: ['page_key' => ['view','create',...]]. */
function grant(array $rights): void
{
    global $pdo, $staffRole;
    $pdo->prepare("DELETE FROM role_permissions WHERE role_id = ?")->execute([$staffRole]);
    $ins = $pdo->prepare("INSERT INTO role_permissions (role_id, permission_id, can_view, can_create, can_edit, can_delete)
                          SELECT ?, permission_id, ?, ?, ?, ? FROM permissions WHERE page_key = ?");
    foreach ($rights as $key => $verbs) {
        $ins->execute([$staffRole, (int)in_array('view', $verbs, true), (int)in_array('create', $verbs, true),
                       (int)in_array('edit', $verbs, true), (int)in_array('delete', $verbs, true), $key]);
    }
}

/**
 * Run the stamping API → [http code, body, json|null, headers].
 * $who = 'admin', or [rights] for the staff user, or ['as' => uid, rights...].
 */
function api(string $method, array $params, $who, ?array $file = null, array $env = [], ?array $features = null, string $target = 'api/stamp/stamp.php'): array
{
    global $adminUid, $staffUid;
    $uid = $adminUid;
    if ($who !== 'admin') { $uid = (int)($who['as'] ?? $staffUid); unset($who['as']); grant($who); }
    $args = [PHP_BINARY, '-d', 'xdebug.mode=off', __DIR__ . '/helpers/digital_stamp_request.php', $target, (string)$uid, $method,
             json_encode($params ?: new stdClass()), $features === null ? '' : json_encode($features),
             json_encode($file ? ['file' => $file] : new stdClass())];
    $envAll = $env ? array_merge(getenv(), $env) : null;
    $p = proc_open($args, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, ROOT_DIR, $envAll);
    $out = stream_get_contents($pipes[1]); $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]); proc_close($p);
    preg_match('/HTTP_CODE=(\d+)/', $err, $m);
    return [(int)($m[1] ?? 0), $out, json_decode($out, true), $err];
}
function stampDoc(string $path, string $name, array $marks, $who = 'admin', array $env = [], array $extra = []): array
{
    global $made;
    $r = api('POST', array_merge(['action' => 'stamp', 'marks' => json_encode($marks)], $extra), $who,
             $path === '' ? null : ['path' => $path, 'name' => $name, 'type' => 'application/octet-stream'], $env);
    if (!empty($r[2]['success']) && preg_match('/id=(\d+)/', (string)$r[2]['download_url'], $m)) $made['docs'][] = (int)$m[1];
    return $r;
}
/** The history API. */
function hist(string $method, array $params, $who, ?array $file = null, ?array $features = null): array
{
    return api($method, $params, $who, $file, [], $features, 'api/stamp/history.php');
}
/** The Digital Stamp page. */
function page(array $params, $who): array
{
    return api('GET', $params, $who, null, [], null, 'app/constant/document/digital_stamp.php');
}
function refs(array $j): array { return array_map(fn($r) => $r['reference'], $j['data'] ?? []); }
function docId(array $r): int { return preg_match('/id=(\d+)/', (string)($r[2]['download_url'] ?? ''), $m) ? (int)$m[1] : 0; }
function inspect(string $pdf): array
{
    global $node;
    $p = proc_open([$node, __DIR__ . '/helpers/inspect_stamped.cjs', $pdf], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $out = stream_get_contents($pipes[1]); stream_get_contents($pipes[2]); fclose($pipes[1]); fclose($pipes[2]); proc_close($p);
    return json_decode($out, true) ?: ['error' => 'no output'];
}
function mark(int $stampId, array $o = []): array
{
    return array_merge(['stamp_id' => $stampId, 'pages_mode' => 'this', 'pages_custom' => '', 'page_current' => 1, 'anchor' => 'br',
                        'dx_mm' => 40, 'dy_mm' => 30, 'width_mm' => 40, 'rotation_deg' => -3, 'ink' => 'normal',
                        'date' => null, 'signature_id' => null], $o);
}
function docFiles(): array { return array_values(array_filter(scandir(dstStorageDir('documents')) ?: [], fn($n) => $n[0] !== '.' && $n !== 'index.html')); }

// ── Made-up stamps and documents ─────────────────────────────────────────────
$photos = dstMakeTestStamps("$work/photos");
$p = proc_open([$node, __DIR__ . '/helpers/make_test_docs.cjs', "$work/docs"], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pp);
stream_get_contents($pp[1]); stream_get_contents($pp[2]); proc_close($p);
$D = "$work/docs";
/** Add a stamp to the Library directly (the Library itself is tested in test_digital_stamp_cli.php). */
function addStamp(string $photo, string $name, float $wmm, array $o = []): int
{
    global $pdo, $made, $adminUid;
    $dir = dstStorageDir('stamps'); $f = 'zzeng_' . bin2hex(random_bytes(5)); $err = null;
    if (!dstCleanStamp($photo, $dir . "$f.png", $dir . "{$f}_p.png", null, $err)) throw new RuntimeException("clean: $err");
    copy($photo, $dir . "{$f}_o.png");
    [$w, $h] = getimagesize($dir . "$f.png");
    $o += ['date_box' => null, 'date_format' => 'd/m/Y', 'use_scope' => 'all', 'status' => 'active', 'ink' => '#1c3aa0'];
    $b = $o['date_box'];
    $pdo->prepare("INSERT INTO company_stamps (name, kind, image_path, original_path, preview_path, image_w_px, image_h_px, width_mm, height_mm,
                   ink_color, default_opacity, date_box_x, date_box_y, date_box_w, date_box_h, date_format, use_scope, status, created_by)
                   VALUES (?, 'other', ?, ?, ?, ?, ?, ?, ?, ?, 90, ?, ?, ?, ?, ?, ?, ?, ?)")
        ->execute([$name, dstStorageRel('stamps', "$f.png"), dstStorageRel('stamps', "{$f}_o.png"), dstStorageRel('stamps', "{$f}_p.png"),
                   $w, $h, $wmm, round($wmm * $h / $w, 2), $o['ink'], $b[0] ?? null, $b[1] ?? null, $b[2] ?? null, $b[3] ?? null,
                   $o['date_format'], $o['use_scope'], $o['status'], $adminUid]);
    $id = (int)$pdo->lastInsertId();
    $made['stamps'][] = $id;
    return $id;
}
$sDate  = addStamp($photos['round_blue.jpg'], 'ZZ Engine Received', 40, ['date_box' => [0.2, 0.62, 0.6, 0.16], 'date_format' => 'd M Y']);
$sPlain = addStamp($photos['red_paid.png'], 'ZZ Engine Paid', 45, ['ink' => '#b0201c']);
$sChosen = addStamp($photos['red_paid.png'], 'ZZ Engine Admin Only', 30, ['use_scope' => 'chosen']);
$sOld   = addStamp($photos['red_paid.png'], 'ZZ Engine Archived', 30, ['status' => 'archived']);
// A sharper (twice as large) photo, so it may be placed very wide: a stamp prints sharp only up to 200 dpi.
$bigPhoto = "$work/photos/red_paid_big.png";
$src = imagecreatefrompng($photos['red_paid.png']);
imagepng(imagescale($src, imagesx($src) * 2, imagesy($src) * 2), $bigPhoto); unset($src);
$sBig   = addStamp($bigPhoto, 'ZZ Engine Paid Large', 45, ['ink' => '#b0201c']);
$hPlain = (float)$pdo->query("SELECT height_mm FROM company_stamps WHERE stamp_id = $sPlain")->fetchColumn();

/** A saved signature (PNG) for a user. */
function addSignature(int $uid): int
{
    global $pdo, $made;
    $dir = ROOT_DIR . '/uploads/signatures/' . $uid;
    if (!is_dir($dir)) { mkdir($dir, 0755, true); $made['dirs'][] = $dir; }
    $im = imagecreatetruecolor(300, 100); imagesavealpha($im, true);
    imagefill($im, 0, 0, imagecolorallocatealpha($im, 0, 0, 0, 127));
    imagesetthickness($im, 4); imageline($im, 10, 80, 290, 20, imagecolorallocate($im, 10, 10, 60));
    $f = 'zzeng_sig_' . bin2hex(random_bytes(4)) . '.png';
    imagepng($im, "$dir/$f"); unset($im);
    $made['files'][] = "$dir/$f";
    $pdo->prepare("INSERT INTO user_signatures (user_id, signature_type, file_path, status) VALUES (?, 'drawn', ?, 'active')")->execute([$uid, "uploads/signatures/$uid/$f"]);
    $id = (int)$pdo->lastInsertId();
    $made['sigs'][] = $id;
    return $id;
}
$sigAdmin = addSignature($adminUid);
$sigStaff = addSignature($staffUid);
$stamper = ['digital_stamp' => ['view', 'create']];
$filesBefore = docFiles();

// ─────────────────────────────────────────────────────────────────────────────
section('Phase 4 · stamping a mixed document (8 page shapes) — admin');
$marks = [
    mark($sDate, ['pages_mode' => 'all', 'anchor' => 'br', 'dx_mm' => 35, 'dy_mm' => 30, 'rotation_deg' => -6, 'date' => '2026-12-09', 'signature_id' => $sigAdmin]),
    mark($sPlain, ['pages_mode' => 'custom', 'pages_custom' => '1, 4-5', 'anchor' => 'tl', 'dx_mm' => 50, 'dy_mm' => 40, 'width_mm' => 60, 'rotation_deg' => 4, 'ink' => 'firm']),
    mark($sBig, ['pages_mode' => 'custom', 'pages_custom' => '5', 'anchor' => 'tr', 'dx_mm' => 20, 'dy_mm' => 20, 'width_mm' => 140, 'rotation_deg' => 0, 'ink' => 'light']),
];
$t0 = microtime(true);
[$c, $b, $j] = stampDoc("$D/mixed.pdf", 'Mixed pages.pdf', $marks);
$secs = microtime(true) - $t0;
ok($c === 200 && !empty($j['success']), "stamped (HTTP $c, " . round($secs, 1) . " s)" . ($c !== 200 ? ': ' . substr($b, 0, 200) : ''));
$prefix = function_exists('companyCodePrefix') ? companyCodePrefix($pdo) : '';
ok(preg_match('/^[A-Z0-9]+-STP-\d{4,}$/', (string)($j['reference'] ?? '')) === 1, 'reference like PREFIX-STP-0001 (' . ($j['reference'] ?? '-') . ')');
ok(($j['title'] ?? '') === 'Mixed pages.pdf' && (int)($j['pages'] ?? 0) === 8, 'title and page count returned');
ok(str_contains((string)($j['download_url'] ?? ''), 'action=download&id='), 'a download link is returned');
$id1 = docId([0, '', $j]);
$doc = $pdo->query("SELECT * FROM stamped_documents WHERE stamped_id = $id1")->fetch(PDO::FETCH_ASSOC) ?: [];
$orig = dstAbsPath((string)($doc['original_path'] ?? '')); $stamped = dstAbsPath((string)($doc['stamped_path'] ?? ''));
ok($orig && $stamped, 'original and stamped copy kept in the protected folder');
ok($orig && hash_file('sha256', $orig) === hash_file('sha256', "$D/mixed.pdf") && $doc['original_hash'] === hash_file('sha256', "$D/mixed.pdf"), 'original kept byte for byte, fingerprint recorded');
ok($stamped && $doc['stamped_hash'] === hash_file('sha256', $stamped), 'stamped copy fingerprint recorded');
ok($stamped && (int)$doc['file_size'] === filesize($orig) + filesize($stamped) && (int)$doc['stamped_size'] === filesize($stamped), 'sizes recorded (both count toward storage)');
ok((int)($doc['stamped_by'] ?? 0) === $adminUid && (int)$doc['page_count'] === 8, 'stamped by the admin, 8 pages');
ok(($doc['user_agent'] ?? '') === 'digital-stamp-test' && ($doc['ip_address'] ?? '') === '127.0.0.1', 'browser and address recorded');
$rows = $pdo->query("SELECT * FROM stamped_document_marks WHERE stamped_id = $id1 ORDER BY mark_id")->fetchAll(PDO::FETCH_ASSOC);
ok(count($rows) === 12, 'one record per stamp per page (8 + 3 + 1 = ' . count($rows) . ')');
ok(count(array_filter($rows, fn($r) => $r['date_text'] === '09 Dec 2026' && (int)$r['signature_id'] === $sigAdmin)) === 8, 'date written in the stamp\'s format, signature recorded');
ok(count(array_filter($rows, fn($r) => (int)$r['stamp_id'] === $sPlain && near($r['width_mm'], 60, 0.01) && (int)$r['opacity'] === 100)) === 3, 'admin resized to 60 mm; firm ink = 100 %');
ok(array_values(array_map(fn($r) => (int)$r['page_no'], array_filter($rows, fn($r) => (int)$r['stamp_id'] === $sPlain && near($r['width_mm'], 60, 0.01)))) === [1, 4, 5], 'custom pages 1, 4-5');

$seen = $stamped ? inspect($stamped) : ['error' => 'no file'];
ok(empty($seen['error']) && count($seen['pages'] ?? []) === 8, 'the stamped copy opens in pdf.js with 8 pages' . (!empty($seen['error']) ? ': ' . $seen['error'] : ''));
$shapes = array_map(fn($p) => [(int)round($p['w']), (int)round($p['h'])], $seen['pages'] ?? []);
ok($shapes === [[210, 297], [297, 210], [216, 279], [297, 210], [105, 148], [210, 297], [297, 210], [170, 240]], 'pages keep their size, turn and crop as seen');
$allOk = true; $why = '';
foreach ($rows as $r) {
    $pg = $seen['pages'][$r['page_no'] - 1] ?? null;
    $hit = null;
    foreach ($pg['images'] ?? [] as $im) if (near($im['cx'], $r['x_mm']) && near($im['cy'], $r['y_mm']) && near($im['w'], $r['width_mm']) && near($im['h'], $r['height_mm'])) $hit = $im;
    if (!$hit || !near($hit['rot'], $r['rotation_deg'])) { $allOk = false; $why = "page {$r['page_no']} stamp {$r['stamp_id']}"; break; }
}
ok($allOk, 'every stamp lands exactly where the server placed it, at its size and tilt, on every page shape' . ($allOk ? '' : " (not: $why)"));
$p1 = $seen['pages'][0] ?? [];
$r1 = $rows[0] ?? [];
ok(near($r1['x_mm'] ?? 0, 210 - 35) && near($r1['y_mm'] ?? 0, 297 - 30), 'bottom-right corner measured from that corner (175, 267 on A4)');
$r8 = array_values(array_filter($rows, fn($r) => (int)$r['stamp_id'] === $sBig))[0] ?? [];
ok($r8 && (int)$r8['page_no'] === 5 && near($r8['width_mm'], 105, 0.01) && near($r8['x_mm'], 52.5, 0.01) && (int)$r8['opacity'] === 70, '140 mm on the A6 page (105 mm wide): made smaller to fit, kept on the page; light ink = 70 %' . ($r8 ? " ({$r8['width_mm']} mm at {$r8['x_mm']})" : ''));
ok(count(array_filter($rows, fn($r) => (int)$r['stamp_id'] === $sPlain && near($r['width_mm'], 60, 0.01) && (int)$r['opacity'] === 100)) === 3, 'firm ink unaffected');
$sigs = array_filter($p1['images'] ?? [], fn($im) => near($im['w'], 0.6 * (float)$r1['width_mm']) && near($im['rot'], 0));
ok(count($sigs) === 1 && near(array_values($sigs)[0]['cx'], $r1['x_mm']) && near(array_values($sigs)[0]['cy'], $r1['y_mm']), 'signature over the stamp: centred, 60 % of its width, not tilted');
// pdf.js groups the date's words as it likes ("09", "Dec 2026" …): join the pieces.
$datePieces = fn($pg) => array_values(array_filter($pg['texts'] ?? [], fn($t) => trim($t['str']) !== '' && str_contains('09 Dec 2026', trim($t['str']))
    && !str_starts_with($t['str'], 'Line') && !preg_match('/^\d+:/', $t['str'])));
$dateWords = fn($pg) => implode(' ', array_map(fn($t) => trim($t['str']), $datePieces($pg)));
$dates = array_filter($datePieces($p1), fn($t) => str_starts_with($t['str'], '09'));
ok($dateWords($p1) === '09 Dec 2026', 'date text on the page');
$dateOk = true;
foreach ([3, 5, 6] as $i) if ($dateWords($seen['pages'][$i] ?? []) !== '09 Dec 2026') $dateOk = false;
ok($dateOk, 'date text also on the turned pages (90°, 180°, 270°)');
if ($dates) {
    // The date box centre (0.5, 0.70 of the stamp) turned by the tilt; the text's start lies left of it, half the text width.
    $d = array_values($dates)[0];
    $a = deg2rad(-6); $w = (float)$r1['width_mm']; $h = (float)$r1['height_mm'];
    $bx = 0; $by = (0.62 + 0.08 - 0.5) * $h;
    $ex = (float)$r1['x_mm'] + $bx * cos($a) - $by * sin($a); $ey = (float)$r1['y_mm'] + $bx * sin($a) + $by * cos($a);
    ok(abs($d['x'] - $ex) < 0.5 * 0.6 * $w && abs($d['y'] - $ey) < 0.16 * $h, 'date sits in the stamp\'s date area');
}
ok(!array_diff(docFiles(), array_merge($filesBefore, [basename($orig), basename($stamped)])), 'no work files left behind');
$log = $pdo->prepare("SELECT description FROM activity_logs WHERE id > ? AND user_id = ? AND action = 'Digital Stamp' ORDER BY id DESC LIMIT 1");
$log->execute([$logBefore, $adminUid]);
ok(str_contains((string)$log->fetchColumn(), (string)($j['reference'] ?? 'x')), 'activity log names the reference');
$n = $pdo->prepare("SELECT COUNT(*) FROM notifications WHERE notification_id > ? AND event_key = 'digital_stamp.used' AND message LIKE ?");
$n->execute([$notifBefore, '%' . ($j['reference'] ?? 'x') . '%']);
ok((int)$n->fetchColumn() === 0, 'an admin stamping does not notify the admins');

[$c, , $j2] = stampDoc("$D/mixed.pdf", 'Mixed pages.pdf', $marks);
$doc2 = $pdo->query("SELECT stamped_hash, reference FROM stamped_documents WHERE stamped_id = " . docId([0, '', $j2]))->fetch(PDO::FETCH_ASSOC) ?: [];
ok($c === 200 && ($doc2['stamped_hash'] ?? '') !== ($doc['stamped_hash'] ?? ''), 'the same stamping twice gives two different files (ink varies like a real stamp)');
ok(preg_match('/(\d+)$/', (string)($j['reference'] ?? ''), $m1) && preg_match('/(\d+)$/', (string)($doc2['reference'] ?? ''), $m2) && (int)$m2[1] === (int)$m1[1] + 1, 'references follow each other without gaps');

// ─────────────────────────────────────────────────────────────────────────────
section('Phase 4 · staff stamping');
$docsDir = dstStorageDir('documents');
@mkdir($docsDir . 'tmp_zzold'); file_put_contents($docsDir . 'tmp_zzold/input.pdf', 'left by a killed stamping');
touch($docsDir . 'tmp_zzold/input.pdf', time() - 10800); touch($docsDir . 'tmp_zzold', time() - 10800);
@mkdir($docsDir . 'tmp_zznew');
$filesBefore = docFiles();
[$c, $b, $j] = stampDoc("$D/one.pdf", 'Invoice 1.pdf', [mark($sPlain, ['width_mm' => 45, 'signature_id' => $sigStaff])], $stamper);
ok($c === 200 && !empty($j['success']), "staff with the stamping right: stamped at real size (HTTP $c)" . ($c !== 200 ? ': ' . substr($b, 0, 160) : ''));
$n->execute([$notifBefore, '%' . ($j['reference'] ?? 'x') . '%']);
$cnt = (int)$n->fetchColumn();
ok($cnt >= 1, "admins are told in-app ($cnt notification" . ($cnt === 1 ? '' : 's') . ')');
$msg = $pdo->prepare("SELECT message FROM notifications WHERE notification_id > ? AND message LIKE ? LIMIT 1");
$msg->execute([$notifBefore, '%' . ($j['reference'] ?? 'x') . '%']);
$msgText = (string)$msg->fetchColumn();
ok(str_contains($msgText, 'Stamp Tester') && str_contains($msgText, 'Invoice 1.pdf') && str_contains($msgText, 'ZZ Engine Paid'), 'the notice names who, which document and which stamp');
$staffDoc = docId([0, '', $j]);
clearstatcache();
ok(!is_dir($docsDir . 'tmp_zzold') && is_dir($docsDir . 'tmp_zznew'), 'work folders abandoned over two hours ago are removed; a fresh one (another stamping in progress) is left');
@rmdir($docsDir . 'tmp_zznew'); dstRemoveTree($docsDir . 'tmp_zzold');
[$c, , $j] = stampDoc("$D/compressed.pdf", 'Word export.pdf', [mark($sPlain, ['width_mm' => 45])], $stamper);
ok($c === 200, "a PDF saved with compressed object streams (as Word saves) is stamped (HTTP $c)");

// ─────────────────────────────────────────────────────────────────────────────
section('Phase 4 · tampered requests are refused (nothing kept)');
$filesBefore = docFiles();
$docsBefore = (int)$pdo->query("SELECT COUNT(*) FROM stamped_documents")->fetchColumn();
$cases = [
    ['staff resizes a stamp', [mark($sPlain, ['width_mm' => 60])], $stamper, 403],
    ['staff uses a stamp kept for chosen people', [mark($sChosen, ['width_mm' => 30])], $stamper, 403],
    ['an archived stamp', [mark($sOld, ['width_mm' => 30])], 'admin', 409],
    ['a stamp that does not exist (another company\'s id)', [mark(99999999)], 'admin', 404],
    ['page 999 of a one-page document', [mark($sPlain, ['width_mm' => 45, 'page_current' => 999])], $stamper, 422],
    ['custom pages beyond the end', [mark($sPlain, ['width_mm' => 45, 'pages_mode' => 'custom', 'pages_custom' => '1-999'])], $stamper, 422],
    ['custom pages that are not numbers', [mark($sPlain, ['width_mm' => 45, 'pages_mode' => 'custom', 'pages_custom' => '1; DROP TABLE'])], $stamper, 422],
    ['an unknown pages mode', [mark($sPlain, ['width_mm' => 45, 'pages_mode' => 'every'])], $stamper, 422],
    ['a tilt of 45°', [mark($sPlain, ['width_mm' => 45, 'rotation_deg' => 45])], $stamper, 422],
    ['an unknown corner', [mark($sPlain, ['width_mm' => 45, 'anchor' => 'xx'])], $stamper, 422],
    ['a negative position', [mark($sPlain, ['width_mm' => 45, 'dx_mm' => -5])], $stamper, 422],
    ['an unknown ink strength', [mark($sPlain, ['width_mm' => 45, 'ink' => 'heavy'])], $stamper, 422],
    ['a date on a stamp without a date area', [mark($sPlain, ['width_mm' => 45, 'date' => '2026-12-09'])], $stamper, 422],
    ['an impossible date', [mark($sDate, ['date' => '2026-02-30'])], $stamper, 422],
    ['someone else\'s signature', [mark($sPlain, ['width_mm' => 45, 'signature_id' => $sigAdmin])], $stamper, 404],
    ['eleven stamps on one document', array_fill(0, 11, mark($sPlain, ['width_mm' => 45])), $stamper, 422],
    ['admin: a stamp wider than 200 mm', [mark($sPlain, ['width_mm' => 250])], 'admin', 422],
    ['admin: wider than the photo stays sharp (200 dpi)', [mark($sPlain, ['width_mm' => dstMaxSharpWidthMm((int)$pdo->query("SELECT image_w_px FROM company_stamps WHERE stamp_id = $sPlain")->fetchColumn()) + 1])], 'admin', 422],
    ['no stamp at all', [], $stamper, 422],
];
foreach ($cases as [$label, $mk, $who, $want]) {
    [$c, $b, $j] = stampDoc("$D/one.pdf", 'x.pdf', $mk, $who);
    ok($c === $want && empty($j['success']) && ($j['message'] ?? '') !== '', "$label: refused (HTTP $c) — " . ($j['message'] ?? substr($b, 0, 80)));
}
[$c, , $j] = stampDoc("$D/one.pdf", 'x.pdf', [mark($sPlain, ['width_mm' => 60])], $stamper, [], ['__lang' => 'sw']);
ok($c === 403 && str_starts_with((string)($j['message'] ?? ''), 'Wasimamizi wa mihuri pekee'), 'refusals are in the user\'s language (Swahili)');
[$c, , $j] = api('POST', ['action' => 'stamp', 'marks' => '{not json'], $stamper, ['path' => "$D/one.pdf", 'name' => 'x.pdf']);
ok($c === 422, "placements that are not JSON: refused (HTTP $c)");
[$c] = stampDoc('', '', [mark($sPlain, ['width_mm' => 45])], $stamper);
ok($c === 422, "no file: refused (HTTP $c)");
[$c] = stampDoc("$D/one.pdf", 'x.pdf', [mark($sPlain, ['width_mm' => 45])], ['digital_stamp' => ['view']]);
ok($c === 403, "view-only (cannot stamp): refused (HTTP $c)");
[$c] = api('POST', ['action' => 'stamp', 'marks' => json_encode([mark($sPlain)])], 'admin', ['path' => "$D/one.pdf", 'name' => 'x.pdf'], [], ['esignature' => false]);
ok($c === 403, "module switched off: refused, admin too (HTTP $c)");
[$c] = stampDoc("$D/one.pdf", 'x.pdf', [mark($sPlain, ['width_mm' => 45])], $stamper, [], ['__badcsrf' => 1]);
ok($c === 419, "wrong CSRF token: refused (HTTP $c)");
[$c] = api('GET', ['action' => 'stamp'], $stamper);
ok($c === 405, "stamping by GET: refused (HTTP $c)");
ok((int)$pdo->query("SELECT COUNT(*) FROM stamped_documents")->fetchColumn() === $docsBefore && docFiles() === $filesBefore, 'nothing was recorded or left on disk by any refusal');

// ─────────────────────────────────────────────────────────────────────────────
section('Phase 4 · files that cannot be stamped');
$big = "$work/big.pdf";
file_put_contents($big, file_get_contents("$D/one.pdf") . str_repeat("%pad\n", (int)(26 * 1048576 / 5)));
$files = [
    ['encrypted.pdf', 'a password-protected / locked PDF', 422, 'protected'],
    ['damaged.pdf', 'a damaged PDF', 422, 'damaged'],
    ['fake.pdf', 'a text file named .pdf', 422, 'PDF, JPG or PNG'],
    ['notes.docx', 'a Word file', 422, 'Save the document as PDF'],
];
foreach ($files as [$f, $label, $want, $words]) {
    [$c, , $j] = stampDoc("$D/$f", $f, [mark($sPlain, ['width_mm' => 45])], $stamper);
    ok($c === $want && str_contains((string)($j['message'] ?? ''), $words), "$label: refused with a clear message (HTTP $c) — " . ($j['message'] ?? '-'));
}
[$c, , $j] = stampDoc($big, 'big.pdf', [mark($sPlain, ['width_mm' => 45])], $stamper);
ok($c === 413 && str_contains((string)($j['message'] ?? ''), '25 MB'), "a 26 MB file: refused (HTTP $c)");
ok(docFiles() === $filesBefore, 'nothing left on disk');
[$c, , $j] = stampDoc("$D/pages301.pdf", 'long.pdf', [mark($sPlain, ['width_mm' => 45])], $stamper);
ok($c === 422 && str_contains((string)($j['message'] ?? ''), '300 pages'), "a 301-page document: refused (HTTP $c) — " . ($j['message'] ?? '-'));
ok(docFiles() === $filesBefore, 'nothing left on disk');
$t0 = microtime(true);
[$c, , $j] = stampDoc("$D/pages300.pdf", 'Long report.pdf', [mark($sPlain, ['width_mm' => 45, 'pages_mode' => 'all'])], 'admin');
ok($c === 200 && (int)($j['pages'] ?? 0) === 300, sprintf('a 300-page document, stamped on every page (HTTP %d, %.1f s)', $c, microtime(true) - $t0));

section('Phase 4 · stamps kept for chosen people');
$pdo->prepare("INSERT INTO company_stamp_users (stamp_id, user_id) VALUES (?, ?)")->execute([$sChosen, $staffUid]);
[$c, , $j] = stampDoc("$D/one.pdf", 'Chosen.pdf', [mark($sChosen, ['width_mm' => 30])], $stamper);
ok($c === 200 && !empty($j['success']), "staff on the stamp's list may use it (HTTP $c)");
[$c] = stampDoc("$D/one.pdf", 'x.pdf', [mark($sChosen, ['width_mm' => 30])], array_merge($stamper, ['as' => $otherUid]));
ok($c === 403, "someone not on the list still may not (HTTP $c)");
$pdo->prepare("DELETE FROM company_stamp_users WHERE stamp_id = ? AND user_id = ?")->execute([$sChosen, $staffUid]);

section('Phase 4 · the engine crashes half-way');
$filesBefore = docFiles();
$docsBefore = (int)$pdo->query("SELECT COUNT(*) FROM stamped_documents")->fetchColumn();
// PHP stands in for Node: it starts, prints the script and stops without an answer.
[$c, $b, $j] = stampDoc("$D/one.pdf", 'x.pdf', [mark($sPlain, ['width_mm' => 45])], $stamper, ['BMS_NODE_BIN' => PHP_BINARY]);
ok($c === 500 && empty($j['success']) && ($j['message'] ?? '') !== '' && !str_contains((string)($j['message'] ?? ''), 'engine'), "a polite error, no internals shown (HTTP $c) — " . ($j['message'] ?? substr($b, 0, 80)));
clearstatcache();
ok((int)$pdo->query("SELECT COUNT(*) FROM stamped_documents")->fetchColumn() === $docsBefore && docFiles() === $filesBefore, 'no half-saved record, no files or work folder left');
[$c, , $j] = stampDoc("$D/one.pdf", 'After crash.pdf', [mark($sPlain, ['width_mm' => 45])], $stamper);
ok($c === 200, "the next stamping works normally (HTTP $c)");

// ─────────────────────────────────────────────────────────────────────────────
section('Phase 4 · photos become an A4 page');
$sideways = "$work/sideways.jpg";
dstTestAddExifOrientation($photos['round_blue.jpg'], $sideways, 6);
$im = imagecreatetruecolor(1200, 700); imagefill($im, 0, 0, imagecolorallocate($im, 245, 245, 245)); imagepng($im, "$work/wide.png"); unset($im);
$im = imagecreatefromjpeg($photos['round_blue.jpg']); $tall = imagecrop($im, ['x' => 0, 'y' => 0, 'width' => 500, 'height' => 1000]);
imagejpeg($tall, "$work/tall.jpg", 90); unset($im); unset($tall);
dstTestAddExifOrientation("$work/tall.jpg", "$work/tall_turned.jpg", 6);       // shown as 1000 × 500 (landscape)
foreach ([['wide.png', 'a wide PNG', [297, 210]], ['tall.jpg', 'a tall JPG', [210, 297]], ['tall_turned.jpg', 'a tall photo stored sideways (EXIF 6): shown upright', [297, 210]]] as [$f, $label, $want]) {
    [$c, $b, $j] = stampDoc("$work/$f", $f, [mark($sPlain, ['width_mm' => 45])], $stamper);
    $d = $pdo->query("SELECT stamped_path, original_path, original_hash FROM stamped_documents WHERE stamped_id = " . docId([0, '', $j]))->fetch(PDO::FETCH_ASSOC);
    $s = $d ? inspect(dstAbsPath($d['stamped_path'])) : [];
    $pg = $s['pages'][0] ?? ['w' => 0, 'h' => 0];
    ok($c === 200 && [(int)round($pg['w']), (int)round($pg['h'])] === $want, "$label → " . implode(' × ', $want) . " mm page (HTTP $c, got " . round($pg['w']) . ' × ' . round($pg['h']) . ')');
    if ($f === 'tall_turned.jpg') {
        $pic = array_values(array_filter($pg['images'] ?? [], fn($i) => $i['w'] > 100))[0] ?? null;
        ok($pic && near($pic['rot'], 0) && $pic['w'] > $pic['h'], 'the photo fills the page upright (wider than tall, not turned)');
        ok($d && $d['original_hash'] === hash_file('sha256', "$work/$f") && str_ends_with((string)$d['original_path'], '.jpg'), 'the original photo is kept exactly as uploaded');
    }
}

// ─────────────────────────────────────────────────────────────────────────────
section('Phase 4 · downloads');
[$c, $b, , $err] = api('GET', ['action' => 'download', 'id' => $id1], 'admin');
ok($c === 200 && $b === file_get_contents($stamped), 'stamped copy downloads byte for byte');
[$c, $b] = api('GET', ['action' => 'download', 'id' => $id1, 'file' => 'original'], 'admin');
ok($c === 200 && $b === file_get_contents("$D/mixed.pdf"), 'the original downloads too');
[$c, $b] = api('GET', ['action' => 'download', 'id' => $staffDoc], $stamper);
ok($c === 200 && str_starts_with($b, '%PDF-'), 'staff download their own stamped copy');
[$c] = api('GET', ['action' => 'download', 'id' => $staffDoc], ['digital_stamp' => ['view']]);
ok($c === 200, 'with only the view right they can still download their own');
[$c] = api('GET', ['action' => 'download', 'id' => $id1], $stamper);
ok($c === 404, "someone else's document: refused (HTTP $c)");
[$c] = api('GET', ['action' => 'download', 'id' => $staffDoc], ['as' => $otherUid, 'digital_stamp' => ['view', 'create']]);
ok($c === 404, "another staff member's document: refused (HTTP $c)");
[$c] = api('GET', ['action' => 'download', 'id' => $staffDoc], ['as' => $otherUid, 'digital_stamp' => ['view'], 'digital_stamp_manage' => ['view']]);
ok($c === 200, 'whoever may see everyone\'s history may download it');
[$c] = api('GET', ['action' => 'download', 'id' => $staffDoc], []);
ok($c === 403, "no right at all: refused (HTTP $c)");
[$c] = api('GET', ['action' => 'download', 'id' => 99999999], 'admin');
ok($c === 404, "unknown document: 404 (HTTP $c)");

// ─────────────────────────────────────────────────────────────────────────────
section('Phase 4 · a server without Node');
$filesBefore = docFiles();
[$c, , $j] = stampDoc("$D/one.pdf", 'x.pdf', [mark($sPlain)], 'admin', ['BMS_NODE_BIN' => 'none']);
ok($c === 503 && str_contains((string)($j['message'] ?? ''), 'server setup needed'), "admin is told the server needs setting up (HTTP $c)");
[$c, , $j] = stampDoc("$D/one.pdf", 'x.pdf', [mark($sPlain, ['width_mm' => 45])], $stamper, ['BMS_NODE_BIN' => 'none']);
ok($c === 503 && str_contains((string)($j['message'] ?? ''), 'tell your administrator'), "staff are asked to tell their administrator (HTTP $c)");
ok(docFiles() === $filesBefore, 'nothing left on disk');

// ─────────────────────────────────────────────────────────────────────────────
section('Phase 5 · Stamped Documents history (list)');
$ref1 = (string)$pdo->query("SELECT reference FROM stamped_documents WHERE stamped_id = $id1")->fetchColumn();
$refStaff = (string)$pdo->query("SELECT reference FROM stamped_documents WHERE stamped_id = $staffDoc")->fetchColumn();
$mine = $made['docs'];
$list = static fn(array $p, $who) => hist('GET', array_merge(['action' => 'list', 'draw' => 7, 'start' => 0, 'length' => 100], $p), $who);
[$c, , $j] = $list([], 'admin');
ok($c === 200 && (int)($j['draw'] ?? 0) === 7, "admin: list answers (HTTP $c), echoes the draw counter");
ok(in_array($ref1, refs($j), true) && in_array($refStaff, refs($j), true), "admin sees everyone's documents (own $ref1 and staff's $refStaff)");
$row = array_values(array_filter($j['data'] ?? [], fn($r) => $r['reference'] === $ref1))[0] ?? [];
ok(($row['title'] ?? '') === 'Mixed pages.pdf' && (int)($row['pages'] ?? 0) === 8 && (int)($row['marks'] ?? 0) === 12, 'a row has the document, pages and number of stamps placed');
ok(str_contains((string)($row['stamps'] ?? ''), 'ZZ Engine Paid') && str_contains((string)($row['stamps'] ?? ''), 'ZZ Engine Received'), 'a row lists the stamps used');
ok(!empty($row['mine']) && ($row['original_kind'] ?? '') === 'PDF' && str_contains((string)($row['download_url'] ?? ''), "id=$id1"), 'marked as own, original kind, download link');
$at = array_column($j['data'] ?? [], 'at_iso');
$sorted = $at; rsort($sorted);
ok($at === $sorted, 'newest first by default');
[$c, , $j] = $list([], $stamper);
$staffRefs = refs($j);
ok($c === 200 && in_array($refStaff, $staffRefs, true) && !in_array($ref1, $staffRefs, true), 'staff see only their own documents');
ok((int)($j['recordsTotal'] ?? -1) === count($staffRefs), 'the total counts only their own too');
[$c, , $j] = $list(['user_id' => $adminUid], $stamper);
ok(!in_array($ref1, refs($j), true), "staff cannot see the admin's documents by asking for them (user filter ignored)");
[$c, , $j] = $list(['user_id' => $staffUid], 'admin');
ok(refs($j) && !array_diff(refs($j), $staffRefs), 'admin filter by person: only that person\'s documents');
[$c, , $j] = $list(['stamp_id' => $sDate], 'admin');
ok(in_array($ref1, refs($j), true) && !in_array($refStaff, refs($j), true), 'filter by stamp');
[$c, , $j] = $list(['search' => ['value' => 'Invoice 1']], 'admin');
ok(refs($j) === [$refStaff], 'search by document name');
[$c, , $j] = $list(['search' => ['value' => $ref1]], 'admin');
ok(refs($j) === [$ref1], 'search by reference');
[$c, , $j] = $list(['search' => ['value' => 'Stamp Tester']], 'admin');
ok(in_array($refStaff, refs($j), true) && !in_array($ref1, refs($j), true), 'search by person');
[$c, , $j] = $list(['search' => ['value' => '%']], 'admin');
ok((int)($j['recordsFiltered'] ?? -1) === 0, 'a "%" in the search is a plain character, not a wildcard');
[$c, , $j] = $list(['period' => 'custom', 'from' => '2001-01-01', 'to' => '2001-12-31'], 'admin');
ok((int)($j['recordsFiltered'] ?? -1) === 0, 'custom period with no documents: empty');
[$c, , $j] = $list(['period' => 'today'], 'admin');
ok(in_array($ref1, refs($j), true), 'period today includes today\'s documents');
[$c, , $j] = $list(['period' => 'custom', 'from' => 'nonsense', 'to' => "2020-01-01' OR 1=1 --"], 'admin');
ok($c === 200 && in_array($ref1, refs($j), true), 'bad dates are ignored safely');
[$c, , $j] = $list(['order' => [['column' => 1, 'dir' => 'asc']], 'length' => 5000], 'admin');
$r = refs($j); $s2 = $r; sort($s2);
ok($c === 200 && $r === $s2 && count($r) <= 100, 'sort by reference; page length capped at 100');
[$c, , $j] = $list(['order' => [['column' => "1; DROP TABLE x", 'dir' => 'sideways']]], 'admin');
ok($c === 200 && is_array($j['data'] ?? null), 'odd sort values fall back safely');
[$c] = $list([], []);
ok($c === 403, "no right: refused (HTTP $c)");
[$c] = $list([], ['digital_stamp' => ['view']]);
ok($c === 200, 'the view right alone is enough to see one\'s own history');
[$c] = hist('GET', ['action' => 'list'], 'admin', null, ['esignature' => false]);
ok($c === 403, "module switched off: refused (HTTP $c)");
[$c] = hist('GET', ['action' => 'nonsense'], 'admin');
ok($c === 400, "unknown action: 400 (HTTP $c)");

section('Phase 5 · filters and details');
[$c, , $j] = hist('GET', ['action' => 'filters'], 'admin');
$stampNames = array_column($j['stamps'] ?? [], 'name');
ok($c === 200 && in_array('ZZ Engine Paid', $stampNames, true) && in_array('ZZ Engine Archived (archived)', $stampNames, true) === false, 'stamp list: active stamps; archived ones only when used');
ok(in_array($staffUid, array_column($j['people'] ?? [], 'id'), true), 'admin gets the people who stamped');
[$c, , $j] = hist('GET', ['action' => 'filters'], $stamper);
ok($c === 200 && ($j['people'] ?? null) === [], 'staff get no people list');
[$c, , $j] = hist('GET', ['action' => 'details', 'id' => $id1], 'admin');
$rec = $j['record'] ?? [];
ok($c === 200 && ($rec['reference'] ?? '') === $ref1 && count($rec['marks'] ?? []) === 12, 'details: the record and every stamp placed');
ok(($rec['stamped_hash'] ?? '') === hash_file('sha256', $stamped) && ($rec['original_hash'] ?? '') === hash_file('sha256', "$D/mixed.pdf"), 'details show both fingerprints');
$m0 = $rec['marks'][0] ?? [];
ok(($m0['date'] ?? '') === '09 Dec 2026' && !empty($m0['signature']) && (int)($m0['ink'] ?? 0) === 90 && (float)($m0['tilt'] ?? 0) === -6.0, 'each stamp placed: date, signature, ink, tilt');
ok(!empty($rec['stamped_on_disk']) && !empty($rec['original_on_disk']), 'files reported as present');
[$c] = hist('GET', ['action' => 'details', 'id' => $id1], $stamper);
ok($c === 404, "staff: someone else's details refused (HTTP $c)");
[$c, , $j] = hist('GET', ['action' => 'details', 'id' => $staffDoc], $stamper);
ok($c === 200 && ($j['record']['by'] ?? '') === 'Stamp Tester', 'staff: own details, with their name');
[$c] = hist('GET', ['action' => 'details', 'id' => $id1], ['as' => $otherUid, 'digital_stamp' => ['view'], 'digital_stamp_manage' => ['view']]);
ok($c === 200, "whoever may see everyone's history may see the details");

section('Phase 5 · Check a copy');
$verifier = ['digital_stamp' => ['view'], 'digital_stamp_verify' => ['view']];
$filesCheck = docFiles();
$logMax = (int)$pdo->query("SELECT COALESCE(MAX(id), 0) FROM activity_logs")->fetchColumn();
$copy = "$work/copy.pdf"; copy($stamped, $copy);
$check = static fn(string $path, $who, array $extra = []) => hist('POST', array_merge(['action' => 'verify'], $extra), $who, $path === '' ? null : ['path' => $path, 'name' => basename($path)]);
[$c, , $j] = $check($copy, 'admin');
ok($c === 200 && ($j['result'] ?? '') === 'stamped' && ($j['record']['reference'] ?? '') === $ref1, "the exact stamped copy is recognised ($ref1)");
ok(($j['record']['by'] ?? '') !== '' && ($j['record']['at'] ?? '') !== '' && str_contains((string)($j['record']['download_url'] ?? ''), "id=$id1"), 'with who, when and the copy on record');
ok(($j['fingerprint'] ?? '') === hash_file('sha256', $stamped), 'the fingerprint is shown');
[$c, , $j] = $check("$D/mixed.pdf", 'admin');
ok($c === 200 && ($j['result'] ?? '') === 'original' && ($j['record']['reference'] ?? '') !== '', 'the original before stamping is recognised as the original');
$changed = "$work/changed.pdf"; file_put_contents($changed, file_get_contents($stamped) . "\n% one byte more\n");
[$c, , $j] = $check($changed, 'admin');
ok($c === 200 && ($j['result'] ?? '') === 'different' && !isset($j['record']), 'a copy changed by even one byte is different (nothing else revealed)');
[$c, , $j] = $check($changed, 'admin', ['id' => $id1]);
ok($c === 200 && ($j['result'] ?? '') === 'different' && ($j['record']['reference'] ?? '') === $ref1, 'checked against one record: different, and the record is named');
[$c, , $j] = $check($copy, 'admin', ['id' => $staffDoc]);
ok(($j['result'] ?? '') === 'different', 'the right file against the wrong record: different');
[$c, , $j] = $check($copy, $verifier);
ok($c === 200 && ($j['result'] ?? '') === 'stamped' && array_key_exists('download_url', $j['record'] ?? []) && $j['record']['download_url'] === null, "a checker who does not see everyone's history: told it matches, but gets no download");
[$c] = $check($copy, $verifier, ['id' => $id1]);
ok($c === 404, "a checker cannot name a record they cannot see (HTTP $c)");
[$c] = $check($copy, ['digital_stamp' => ['view', 'create']]);
ok($c === 403, "without the Check a copy right: refused (HTTP $c)");
[$c] = $check($copy, ['digital_stamp_verify' => ['view']]);
ok($c === 403, "the Check right without the Digital Stamp right: refused (HTTP $c)");
[$c] = $check($copy, 'admin', ['__badcsrf' => 1]);
ok($c === 419, "wrong CSRF token: refused (HTTP $c)");
[$c] = hist('GET', ['action' => 'verify'], 'admin');
ok($c === 405, "checking by GET: refused (HTTP $c)");
[$c, , $j] = $check('', 'admin');
ok($c === 422, "no file: refused (HTTP $c) — " . ($j['message'] ?? ''));
$big31 = "$work/big31.pdf"; file_put_contents($big31, str_repeat('x', 31 * 1048576));
[$c] = $check($big31, 'admin');
ok($c === 413, "a file over 30 MB: refused (HTTP $c)");
@unlink($big31);
[$c] = hist('POST', ['action' => 'verify'], 'admin', ['path' => $copy, 'name' => 'x.pdf'], ['esignature' => false]);
ok($c === 403, "module switched off: refused (HTTP $c)");
$q = $pdo->prepare("SELECT COUNT(*) FROM activity_logs WHERE id > ? AND action = 'Digital Stamp' AND description LIKE 'Checked a copy%'");
$q->execute([$logMax]);
ok((int)$q->fetchColumn() >= 5, 'every check is written to the activity log');
ok(docFiles() === $filesCheck, 'checked files are never kept (only the fingerprint is used)');

section('Phase 5 · the page');
[$c, $b] = page(['tab' => 'history'], 'admin');
ok($c === 200 && str_contains($b, 'id="dshTable"') && str_contains($b, 'digital_stamp_history.js'), 'history table and its script');
ok(str_contains($b, 'nav-link active" id="tab-history"') && !str_contains($b, 'nav-link active" id="tab-stamp"'), '?tab=history opens the history tab (the admins\' notice links there)');
ok(str_contains($b, 'id="dshUser"') && str_contains($b, 'canAll: true'), 'admin: filter by person');
ok(str_contains($b, 'id="dshCheckAny"') && str_contains($b, 'id="dshCheck"') && str_contains($b, 'canVerify: true'), 'admin: Check a copy');
ok(str_contains($b, 'data-actions-dropdown'), 'phone cards keep the whole action menu');
[$c, $b] = page([], 'admin');
ok(str_contains($b, 'nav-link active" id="tab-stamp"'), 'without ?tab the stamping tab opens');
[$c, $b] = page([], $stamper);
ok($c === 200 && !str_contains($b, 'id="dshUser"') && str_contains($b, 'canAll: false') && !str_contains($b, 'id="dshCheck"'), 'staff: own history only, no person filter, no Check a copy');
[$c, $b] = page([], ['digital_stamp' => ['view']]);
ok($c === 200 && str_contains($b, 'nav-link active" id="tab-history"') && !str_contains($b, 'id="pane-stamp"'), 'view-only: the history tab opens, no stamping');
[$c, $b] = page([], $verifier);
ok(str_contains($b, 'id="dshCheck"') && str_contains($b, 'canVerify: true'), 'with the Check right: Check a copy is offered');
[$c, $b] = page(['tab' => 'history', '__lang' => 'sw'], 'admin');
ok(str_contains($b, 'Hakiki nakala') && str_contains($b, 'Mihuri yote') && str_contains($b, 'Muda wote'), 'history in Swahili');
if ($node) {
    exec(escapeshellarg($node) . ' --check ' . escapeshellarg(ROOT_DIR . '/assets/js/digital_stamp_history.js') . ' 2>&1', $o, $rc);
    ok($rc === 0, 'assets/js/digital_stamp_history.js: valid JavaScript');
}
$js = file_get_contents(ROOT_DIR . '/assets/js/digital_stamp_history.js');
preg_match_all('/\bT\.([a-zA-Z0-9]+)/', $js, $mm);
[$c, $b] = page(['tab' => 'history'], 'admin');
$cfg = substr($b, (int)strpos($b, 'window.DSH_CFG'));
$missingT = array_values(array_filter(array_unique($mm[1]), fn($k) => !preg_match('/\b' . $k . ':\s*["\']/', $cfg)));
ok($missingT === [], 'every message the history script uses is sent by the page' . ($missingT ? ': ' . implode(', ', $missingT) : ''));

// ─────────────────────────────────────────────────────────────────────────────
section('Phase 4 · photo orientation reader (no exif extension needed)');
foreach ([1, 3, 6, 8] as $o) {
    dstTestAddExifOrientation($photos['round_blue.jpg'], "$work/o$o.jpg", $o);
    ok(dstJpegOrientation("$work/o$o.jpg") === $o, "orientation $o read");
}
ok(dstJpegOrientation($photos['red_paid.png']) === 1, 'a PNG has no orientation (1)');

echo "\n" . str_repeat('=', 50) . "\n";
echo $fail === 0 ? "\u{2705} All $pass checks passed\n" : "\u{274C} $fail of " . ($pass + $fail) . " checks failed\n";
exit($fail === 0 ? 0 : 1);
