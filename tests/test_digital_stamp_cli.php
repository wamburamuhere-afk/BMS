<?php
/**
 * tests/test_digital_stamp_cli.php — Digital Stamp (digital_stamp_plan.md).
 *
 * Runs against the local database (not in GitHub CI, which has none).
 * Sections are added phase by phase:
 *   Phase 1 — schema (idempotent), tenant migration on a scratch database,
 *             module switch, rights, routes, menus, protected storage, pages.
 *   Phase 2 — stamp cleaner on synthetic stamps, Library API (rights, CSRF,
 *             validation, create / edit / archive / restore, previews only).
 *   Phase 3 — stamping screen (who gets it, resize only for managers) and its
 *             API (own signatures only). Placement maths: test_digital_stamp_geom_cli.php.
 *
 *   php tests/test_digital_stamp_cli.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../roots.php';
require_once ROOT_DIR . '/core/digital_stamp_schema.php';
require_once ROOT_DIR . '/core/digital_stamp.php';
require_once ROOT_DIR . '/core/stamp_cleaner.php';
require_once __DIR__ . '/helpers/make_test_stamps.php';
global $pdo;

$pass = 0; $fail = 0;
function ok($c, $m) { global $pass, $fail; if ($c) { $pass++; echo "  \u{2713} $m\n"; } else { $fail++; echo "  \u{2717} $m\n"; } }
function section($t) { echo "\n\u{2500}\u{2500} $t\n"; }

/**
 * Run a page/API file → [http code, body, location, json|null, stderr].
 * $who = 'admin' (a real admin user) or a rights array for the temporary
 * staff user, e.g. ['digital_stamp' => ['view', 'create']] — written to the
 * temporary role first, because pages reload rights from the database.
 */
function call(string $file, $who, string $method = 'GET', array $params = [], ?array $features = null, array $files = []): array
{
    global $adminUid, $staffUid;
    if ($who === 'admin') { $uid = $adminUid; } else { grant($who); $uid = $staffUid; }
    $args = [PHP_BINARY, __DIR__ . '/helpers/digital_stamp_request.php', $file, (string)$uid,
             $method, json_encode($params ?: new stdClass()),
             $features === null ? '' : json_encode($features), json_encode($files ?: new stdClass())];
    $p = proc_open($args, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, ROOT_DIR);
    $out = stream_get_contents($pipes[1]); $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]); proc_close($p);
    preg_match('/HTTP_CODE=(\d+)/', $err, $m1);
    preg_match('/LOCATION=([^\r\n]*)/', $err, $m2);
    return [(int)($m1[1] ?? 0), $out, trim($m2[1] ?? ''), json_decode($out, true), $err];
}

/** Forge the current process's session for rights checks. */
function asUser(bool $admin, array $perms, ?array $features = null): void
{
    $_SESSION['user_id'] = 1; $_SESSION['is_admin'] = $admin; $_SESSION['permissions'] = $perms;
    $GLOBALS['__bms_features'] = $features;
}

$K = ['digital_stamp', 'digital_stamp_manage', 'digital_stamp_verify'];

// ── Test users: a real admin, and a temporary staff role + user (removed at exit).
$adminUid = (int)$pdo->query("SELECT u.user_id FROM users u JOIN roles r ON r.role_id = u.role_id WHERE r.is_admin = 1 AND u.is_active = 1 ORDER BY u.user_id LIMIT 1")->fetchColumn();
$tag = 'dsttest' . getmypid();
$pdo->prepare("INSERT INTO roles (role_name, is_admin) VALUES (?, 0)")->execute(["DST Test $tag"]);
$staffRole = (int)$pdo->lastInsertId();
$pdo->prepare("INSERT INTO users (username, email, first_name, last_name, role_id, is_admin, is_active) VALUES (?, ?, 'Stamp', 'Tester', ?, 0, 1)")
    ->execute([$tag, "$tag@example.invalid", $staffRole]);
$staffUid = (int)$pdo->lastInsertId();
register_shutdown_function(static function () use ($staffRole, $staffUid) {
    global $pdo;
    $pdo->prepare("DELETE FROM role_permissions WHERE role_id = ?")->execute([$staffRole]);
    $pdo->prepare("DELETE FROM users WHERE user_id = ?")->execute([$staffUid]);
    $pdo->prepare("DELETE FROM roles WHERE role_id = ?")->execute([$staffRole]);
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

// ─────────────────────────────────────────────────────────────────────────────
section('Phase 1 · schema on the local database (run twice = idempotent)');
$grantsBefore = (int)$pdo->query("SELECT COUNT(*) FROM role_permissions rp JOIN permissions p ON p.permission_id = rp.permission_id WHERE p.page_key LIKE 'digital\\_stamp%'")->fetchColumn();
dstEnsureSchema($pdo);
dstEnsureSchema($pdo);
foreach (['company_stamps', 'company_stamp_users', 'stamped_documents', 'stamped_document_marks'] as $t) {
    ok((bool)$pdo->query("SHOW TABLES LIKE '$t'")->fetch(), "table $t exists");
    $eng = $pdo->query("SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '$t'")->fetchColumn();
    ok($eng === 'InnoDB', "$t is InnoDB (transactions)");
}
$cols = array_flip($pdo->query("SHOW COLUMNS FROM stamped_documents")->fetchAll(PDO::FETCH_COLUMN));
foreach (['reference', 'original_hash', 'stamped_hash', 'file_size', 'stamped_by', 'page_count'] as $c) ok(isset($cols[$c]), "stamped_documents.$c");
$cols = array_flip($pdo->query("SHOW COLUMNS FROM company_stamps")->fetchAll(PDO::FETCH_COLUMN));
foreach (['width_mm', 'height_mm', 'preview_path', 'use_scope', 'status', 'date_box_x', 'file_size'] as $c) ok(isset($cols[$c]), "company_stamps.$c");
ok((bool)$pdo->query("SHOW INDEX FROM stamped_documents WHERE Key_name = 'ux_sd_reference' AND Non_unique = 0")->fetch(), 'reference is unique');

$rows = $pdo->query("SELECT page_key, module_name FROM permissions WHERE page_key IN ('" . implode("','", $K) . "')")->fetchAll(PDO::FETCH_KEY_PAIR);
foreach ($K as $k) ok(($rows[$k] ?? null) === 'Documents', "permission $k exists under Documents");
$grantsAfter = (int)$pdo->query("SELECT COUNT(*) FROM role_permissions rp JOIN permissions p ON p.permission_id = rp.permission_id WHERE p.page_key LIKE 'digital\\_stamp%'")->fetchColumn();
ok($grantsAfter === $grantsBefore, 'no role is granted anything by the migration (admins only by default)');
ok((int)$pdo->query("SELECT COUNT(*) FROM notification_events WHERE event_key = 'digital_stamp.used'")->fetchColumn() === 1, "event 'digital_stamp.used' exists once");
$rules = $pdo->query("SELECT target_type, channel_inapp, channel_email FROM notification_rules WHERE event_key = 'digital_stamp.used'")->fetchAll(PDO::FETCH_ASSOC);
ok(count($rules) <= 1, 'default rule not duplicated by a re-run');
if ($rules) ok($rules[0]['target_type'] === 'admins' && (int)$rules[0]['channel_inapp'] === 1 && (int)$rules[0]['channel_email'] === 0, 'default rule: admins, in-app, no email');

// ─────────────────────────────────────────────────────────────────────────────
section('Phase 1 · tenant migration on a scratch company database');
$mysql = 'C:/wamp64/bin/mysql/mysql8.4.7/bin/mysql.exe';
$scratch = 'bms_dst_scratch_' . getmypid();
if (!is_file($mysql)) {
    echo "  ~ mysql client not found — scratch-database check skipped\n";
} else {
    $pdo->exec("CREATE DATABASE `$scratch` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    try {
        $cred = ['-h', DB_SERVER, '-u', DB_USERNAME];
        if (DB_PASSWORD !== '') $cred[] = '-p' . DB_PASSWORD;
        foreach (['tenant_schema_template.sql', 'tenant_seed_defaults.sql'] as $sql) {
            $p = proc_open(array_merge([$mysql], $cred, [$scratch]), [0 => ['file', ROOT_DIR . "/schema/$sql", 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pp);
            stream_get_contents($pp[1]); $e = stream_get_contents($pp[2]); $rc = proc_close($p);
            ok($rc === 0, "scratch database loaded $sql" . ($rc ? " — $e" : ''));
        }
        $s = new PDO('mysql:host=' . DB_SERVER . ";dbname=$scratch;charset=utf8mb4", DB_USERNAME, DB_PASSWORD, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        if (DB_PASSWORD !== '' || PHP_OS_FAMILY !== 'Windows') {
            // The real file, the way core/tenant_migration_runner.php runs it.
            $env = array_merge(getenv(), ['TENANT_MIGRATION_DB_HOST' => DB_SERVER, 'TENANT_MIGRATION_DB_NAME' => $scratch,
                                          'TENANT_MIGRATION_DB_USER' => DB_USERNAME, 'TENANT_MIGRATION_DB_PASS' => DB_PASSWORD]);
            foreach ([1, 2] as $run) {
                $p = proc_open([PHP_BINARY, ROOT_DIR . '/migrations/tenant/2026_12_08_digital_stamp.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pp, ROOT_DIR, $env);
                $o = stream_get_contents($pp[1]) . stream_get_contents($pp[2]); $rc = proc_close($p);
                ok($rc === 0 && str_contains($o, 'Migration complete'), "tenant migration run $run succeeds");
            }
        } else {
            // Windows drops an empty environment variable, so a blank local DB
            // password cannot reach the subprocess: run the same function the
            // migration runs, against the company database, twice.
            echo "  ~ blank local DB password on Windows — running the migration's function directly
";
            dstEnsureSchema($s); dstEnsureSchema($s);
            ok(true, 'migration function ran twice on the company database');
        }
        ok((bool)$s->query("SHOW TABLES LIKE 'stamped_documents'")->fetch(), 'tables created in the company database (not the main one)');
        ok((int)$s->query("SELECT COUNT(*) FROM permissions WHERE page_key LIKE 'digital\\_stamp%'")->fetchColumn() === 3, 'three rights in the company database');
        ok((int)$s->query("SELECT COUNT(*) FROM notification_events WHERE event_key = 'digital_stamp.used'")->fetchColumn() === 1, 'event in the company database');
        ok((int)$s->query("SELECT COUNT(*) FROM notification_rules WHERE event_key = 'digital_stamp.used'")->fetchColumn() === 1, 'one default rule in the company database after two runs');
    } finally {
        $pdo->exec("DROP DATABASE IF EXISTS `$scratch`");
    }
}
// A tenant migration must never pull in roots.php / notify.php (it would
// reconnect to the main database).
foreach (['migrations/tenant/2026_12_08_digital_stamp.php', 'core/digital_stamp_schema.php'] as $f) {
    $src = file_get_contents(ROOT_DIR . "/$f");
    ok(!preg_match('/require[^;]*(roots|notify)\.php/', $src), "$f does not load roots.php or notify.php");
}

// ─────────────────────────────────────────────────────────────────────────────
section('Phase 1 · module switch (rides on E-Signature)');
$reg = bmsFeatureRegistry();
$es  = null;
foreach ($reg as $group) { if (isset($group['esignature'])) $es = $group['esignature']; }
if ($es === null && isset($reg['esignature'])) $es = $reg['esignature'];
ok($es !== null, 'esignature module found in the registry');
foreach ($K as $k) ok(in_array($k, $es['page_keys'] ?? [], true), "$k is switched by esignature");
ok(in_array('api/stamp/', $es['paths'] ?? [], true), 'api/stamp/ is switched by esignature');

$full = ['view' => true, 'create' => true, 'edit' => true, 'delete' => true];
asUser(true, [], ['esignature' => false]);
ok(!dstCanOpen() && !dstCanManage() && !dstCanVerify(), 'module off → closed even for an admin');
asUser(false, array_fill_keys($K, $full), ['esignature' => false]);
ok(!dstCanOpen() && !dstCanStamp(), 'module off → closed for staff with every right');
asUser(true, [], null);
ok(dstCanOpen() && dstCanStamp() && dstCanManage() && dstCanResize() && dstCanVerify(), 'module on → admin has everything without a grant');

// ─────────────────────────────────────────────────────────────────────────────
section('Phase 1 · rights for staff');
asUser(false, []);
ok(!dstCanOpen() && !dstCanSeeLibrary() && !dstCanVerify(), 'staff with no grant: nothing');
asUser(false, ['digital_stamp' => ['view' => true]]);
ok(dstCanOpen() && !dstCanStamp(), 'view only: can open, cannot stamp');
asUser(false, ['digital_stamp' => ['view' => true, 'create' => true]]);
ok(dstCanStamp() && !dstCanResize() && !dstCanSeeAllHistory(), 'view+create: can stamp, cannot resize, sees own history only');
asUser(false, ['digital_stamp' => ['create' => true]]);
ok(!dstCanStamp(), 'create without view does not open stamping');
asUser(false, ['digital_stamp_manage' => ['view' => true]]);
ok(dstCanSeeLibrary() && !dstCanManage() && dstCanSeeAllHistory(), 'library view: sees library + all history, cannot change');
asUser(false, ['digital_stamp_manage' => ['view' => true, 'edit' => true]]);
ok(dstCanManage() && dstCanResize(), 'library view+edit: manages stamps and may resize');
asUser(false, ['digital_stamp_verify' => ['view' => true]]);
ok(dstCanVerify() && !dstCanOpen(), 'verify right alone: only "Check a copy"');
asUser(false, []); $GLOBALS['__bms_features'] = null;

// ─────────────────────────────────────────────────────────────────────────────
section('Phase 1 · routes, menus, permission map');
global $routes;
foreach (['digital_stamp', 'digital_stamp_library', 'documents/digital_stamp', 'documents/stamp_library'] as $r) {
    ok(isset($routes[$r]) && is_file($routes[$r]), "route '$r' points to a file");
}
$map = getPagePermissionMapping();
ok(($map['digital_stamp.php'] ?? '') === 'digital_stamp', 'digital_stamp.php → digital_stamp');
ok(($map['digital_stamp_library.php'] ?? '') === 'digital_stamp_manage', 'digital_stamp_library.php → digital_stamp_manage');
$aliases = require ROOT_DIR . '/core/route_aliases.php';
ok(is_array($aliases) ? (($aliases['documents/digital_stamp'] ?? '') === 'digital_stamp') : str_contains(file_get_contents(ROOT_DIR . '/core/route_aliases.php'), "'documents/digital_stamp'"), 'clean URL alias documents/digital_stamp');
$hdr = file_get_contents(ROOT_DIR . '/header.php');
ok(str_contains($hdr, "canView('digital_stamp')") && str_contains($hdr, "getUrl('digital_stamp')"), 'Docs menu has a Digital Stamp item behind canView');
ok(str_contains(file_get_contents(ROOT_DIR . '/core/help_nav.php'), "['digital_stamp', 'digital_stamp', 'Digital Stamp', false]"), 'side menu Docs group lists Digital Stamp');
ok(in_array('stamped_documents', TENANT_STORAGE_TABLES(), true) && in_array('company_stamps', TENANT_STORAGE_TABLES(), true), 'stamp files count toward the storage quota');
$sw = require ROOT_DIR . '/lang/sw.php';
foreach (['Digital Stamp', 'Stamp Library', 'Stamp a Document', 'Stamped Documents'] as $w) ok(!empty($sw[$w]), "Swahili for '$w'");

// ─────────────────────────────────────────────────────────────────────────────
section('Phase 1 · protected storage');
$st = dstStorageDir('stamps'); $dc = dstStorageDir('documents');
foreach ([$st, $dc, dirname(rtrim($st, '/\\'))] as $d) {
    $ht = rtrim($d, '/\\') . '/.htaccess';
    ok(is_file($ht) && str_contains(file_get_contents($ht), 'Require all denied'), basename(rtrim($d, '/\\')) . ' folder denies all web access');
}
$probe = rtrim($st, '/\\') . '/probe_' . getmypid() . '.png';
file_put_contents($probe, 'x');
$rel = dstStorageRel('stamps', basename($probe));
ok(dstAbsPath($rel) !== null, 'a stored file resolves inside the company folder');
ok(dstAbsPath(str_replace('stamps/', 'stamps/../../', $rel)) === null, '".." in a stored path is refused');
ok(dstAbsPath('uploads/t999999/digital_stamp/stamps/' . basename($probe)) === null || bmsUploadsRel('') === 'uploads/t999999/', "another company's path is refused");
ok(dstAbsPath('includes/config.php') === null, 'a path outside Digital Stamp storage is refused');
try { dstStorageDir('../x'); ok(false, 'unknown storage kind refused'); } catch (InvalidArgumentException $e) { ok(true, 'unknown storage kind refused'); }
// Real web request through the local Apache, when it serves this folder.
$url = 'http://localhost/' . basename(ROOT_DIR) . '/' . $rel;
$ctx = stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 5]]);
$body = @file_get_contents($url, false, $ctx);
$hdrs = function_exists('http_get_last_response_headers') ? (http_get_last_response_headers() ?? []) : ($http_response_header ?? []);
$code = isset($hdrs[0]) && preg_match('/\s(\d{3})\s/', $hdrs[0], $mm) ? (int)$mm[1] : 0;
if ($code === 0) echo "  ~ local Apache not reachable — web check skipped\n";
else ok($code === 403, "direct web request to a stamp file is refused (HTTP $code)");
@unlink($probe);

// ─────────────────────────────────────────────────────────────────────────────
section('Phase 1 · pages');
// Refused = redirected (302, to Unauthorized) or 403, and nothing of the page sent.
// (The CLI SAPI keeps no headers, so the redirect target itself cannot be read here.)
$refused = static fn(array $r, string $marker) => in_array($r[0], [302, 403], true) && !str_contains($r[1], $marker) && !str_contains($r[1], 'pane-stamp');
ok($adminUid > 0, "a real admin user exists (#$adminUid)");
[$c, $b] = $r = call('app/constant/document/digital_stamp.php', 'admin');
ok($c === 200 && str_contains($b, 'id="dstPage"'), "admin opens Digital Stamp (HTTP $c)");
ok(str_contains($b, 'id="pane-stamp"') && str_contains($b, 'Stamp Library'), 'admin sees the stamping tab and the Library button');
$r = call('app/constant/document/digital_stamp.php', []);
ok($refused($r, 'id="dstPage"'), "staff without the right is sent to Unauthorized (HTTP {$r[0]})");
[$c, $b] = call('app/constant/document/digital_stamp.php', ['digital_stamp' => ['view']]);
ok($c === 200 && str_contains($b, 'id="dstPage"') && !str_contains($b, 'id="pane-stamp"') && !str_contains($b, 'Stamp Library'), 'view-only staff: history tab only, no stamping, no Library button');
[$c, $b] = call('app/constant/document/digital_stamp.php', ['digital_stamp' => ['view', 'create']]);
ok($c === 200 && str_contains($b, 'id="pane-stamp"') && !str_contains($b, 'Stamp Library'), 'stamper: stamping tab, no Library button');
[$c, $b] = call('app/constant/document/digital_stamp.php', ['digital_stamp' => ['view'], 'digital_stamp_manage' => ['view']]);
ok($c === 200 && str_contains($b, 'Stamp Library'), 'staff with Library view see the Library button');
$r = call('app/constant/document/digital_stamp.php', 'admin', 'GET', [], ['esignature' => false]);
ok($refused($r, 'id="dstPage"'), "module off: admin refused too (HTTP {$r[0]})");
$r = call('app/constant/document/digital_stamp_library.php', ['digital_stamp' => ['view', 'create']]);
ok($refused($r, 'id="dstLibrary"'), 'stamper without the Library right cannot open the Library');
[$c, $b] = call('app/constant/document/digital_stamp_library.php', ['digital_stamp_manage' => ['view']]);
ok($c === 200 && str_contains($b, 'id="dstLibrary"'), 'staff with Library view open the Library');
[$c, $b] = call('app/constant/document/digital_stamp_library.php', 'admin');
ok($c === 200 && str_contains($b, 'id="dstLibrary"'), 'admin opens the Library');
[$c, $b] = call('app/constant/document/digital_stamp.php', 'admin', 'GET', ['__lang' => 'sw']);
ok(str_contains($b, 'Muhuri wa Kidijitali') && str_contains($b, 'Maktaba ya Mihuri'), 'page shows in Swahili for a Swahili user');
[$c, $b] = call('app/constant/document/digital_stamp.php', ['digital_stamp' => ['view']]);
ok(!str_contains($b, "getUrl('digital_stamp')") && str_contains($b, 'bi-patch-check'), 'the Docs menu shows the Digital Stamp item to a user with the right');
[$c, $b] = call('app/constant/document/e_signatures.php', ['e_signatures' => ['view']]);
ok(!str_contains($b, 'bi-patch-check'), 'the Docs menu hides Digital Stamp from a user without the right');

// ─────────────────────────────────────────────────────────────────────────────
section('Phase 2 · stamp cleaner (synthetic stamps)');
$work = sys_get_temp_dir() . '/dst_test_' . getmypid();
@mkdir($work, 0777, true);
register_shutdown_function(static function () use ($work) {
    foreach (glob("$work/*") ?: [] as $f) @unlink($f);
    @rmdir($work);
});
$st = [];
foreach (dstMakeTestStamps($work) as $fn => $path) $st[pathinfo($fn, PATHINFO_FILENAME)] = $path;
$clean = static function (string $name, ?bool $colour = null) use ($st, $work) {
    $err = null;
    $r = dstCleanStamp($st[$name], "$work/$name.out.png", "$work/$name.prev.png", $colour, $err);
    return [$r, $err];
};
/** Share of opaque pixels whose colour is close to $hex (ink) vs grey/black (print). */
$alphaAt = static function (string $png, int $x, int $y): int {
    $im = imagecreatefrompng($png); $a = (imagecolorat($im, $x, $y) >> 24) & 127; unset($im); return $a;
};
[$r, $e] = $clean('round_blue');
ok($r && $r['colour_only'] && $r['w'] > 300, 'round blue stamp: found, coloured mode' . ($e ? " ($e)" : ''));
ok($r && hexdec(substr($r['ink'], 5, 2)) > hexdec(substr($r['ink'], 1, 2)) + 60, "round blue stamp: ink colour is blue ({$r['ink']})");
ok($r && $alphaAt("$work/round_blue.out.png", 0, 0) === 127, 'cleaned image: the paper around the stamp is transparent');
$pi = @getimagesize("$work/round_blue.prev.png");
ok($pi && max($pi[0], $pi[1]) <= 260, "preview is small (max 260 px, got {$pi[0]}×{$pi[1]})");
$im = imagecreatefrompng("$work/round_blue.prev.png"); $gaps = 0; $inkPx = 0;
for ($y = 0; $y < imagesy($im); $y++) for ($x = 0; $x < imagesx($im); $x++) {
    if ((($x + $y) % 7) === 0) { if (((imagecolorat($im, $x, $y) >> 24) & 127) === 127) $gaps++; }
    elseif (((imagecolorat($im, $x, $y) >> 24) & 127) < 64) $inkPx++;
}
unset($im);
ok($inkPx > 500 && $gaps > 1000, 'preview has the see-through gaps, so it is useless as a stamp image');
[$r] = $clean('over_text');
ok($r && $r['colour_only'], 'stamp pressed over printed text: coloured mode chosen automatically');
// The printed black lines under the stamp must be gone: no opaque grey/black pixels.
$im = imagecreatefrompng("$work/over_text.out.png"); $black = 0; $opaque = 0;
for ($y = 0; $y < imagesy($im); $y += 2) for ($x = 0; $x < imagesx($im); $x += 2) {
    $c = imagecolorat($im, $x, $y); if ((($c >> 24) & 127) > 40) continue;
    $opaque++; $rr = ($c >> 16) & 255; $gg = ($c >> 8) & 255; $bb = $c & 255;
    if (max($rr, $gg, $bb) - min($rr, $gg, $bb) < 25) $black++;
}
unset($im);
ok($opaque > 1000 && $black / max(1, $opaque) < 0.02, sprintf('black print under the stamp removed (%.1f%% grey of %d ink pixels)', 100 * $black / max(1, $opaque), $opaque));
[$r] = $clean('black');
ok($r && !$r['colour_only'] && hexdec(substr($r['ink'], 1, 2)) < 60, "black stamp: dark-ink mode, ink {$r['ink']}");
[$r, $e] = $clean('black', true);
ok(!$r && str_contains((string)$e, 'Coloured ink only'), 'black stamp forced to "coloured only": clear message telling what to switch');
[$r] = $clean('red_paid');
ok($r && hexdec(substr($r['ink'], 1, 2)) > 150 && hexdec(substr($r['ink'], 5, 2)) < 100, "red PAID stamp: red ink ({$r['ink']})");
[$r] = $clean('rotated_exif');
ok($r && $r['w'] > $r['h'], "phone photo with EXIF rotation comes out upright ({$r['w']}×{$r['h']})");
[$r, $e] = $clean('blank');
ok(!$r && str_contains((string)$e, 'No stamp was found'), 'blank paper refused: ' . $e);
[$r, $e] = $clean('tiny');
ok(!$r && str_contains((string)$e, 'too small'), 'tiny photo refused: ' . $e);
[$r, $e] = $clean('not_image');
ok(!$r && str_contains((string)$e, 'JPG, PNG or WebP'), 'a non-image refused: ' . $e);
ok(!is_file("$work/blank.out.png") && !is_file("$work/not_image.prev.png"), 'nothing written for refused photos');

// ─────────────────────────────────────────────────────────────────────────────
section('Phase 2 · Library API — rights, module switch, CSRF');
$API = 'api/stamp/library.php';
$sess = "$work/session.json";
putenv('DST_TEST_SESSION=' . $sess);            // one "browser session" for the calls below
$photo = static fn(string $n) => ['photo' => ['path' => $st[$n], 'name' => basename($st[$n]), 'type' => str_ends_with($st[$n], '.png') ? 'image/png' : 'image/jpeg']];
$names = [];                                    // stamps made here, removed at exit
$tmpBefore = glob(dstStorageDir('stamps') . '/tmp_*') ?: [];
register_shutdown_function(static function () use (&$names, $tmpBefore) {
    global $pdo;
    foreach ($names as $n) {
        $q = $pdo->prepare("SELECT * FROM company_stamps WHERE name = ?"); $q->execute([$n]);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $s) {
            foreach (['image_path', 'preview_path', 'original_path'] as $k) { $a = dstAbsPath((string)$s[$k]); if ($a) @unlink($a); }
            $pdo->prepare("DELETE FROM company_stamp_users WHERE stamp_id = ?")->execute([$s['stamp_id']]);
            $pdo->prepare("DELETE FROM company_stamps WHERE stamp_id = ?")->execute([$s['stamp_id']]);
        }
    }
    // Unsaved uploads this run made (others' are left to the 2-hour cleanup).
    foreach (array_diff(glob(dstStorageDir('stamps') . '/tmp_*') ?: [], $tmpBefore) as $f) @unlink($f);
});

[$c] = call($API, [], 'GET', ['action' => 'list']);
ok($c === 403, "staff with no right: refused (HTTP $c)");
[$c] = call($API, 'admin', 'GET', ['action' => 'list'], ['esignature' => false]);
ok($c === 403, "module off: admin refused too (HTTP $c)");
$viewOnly = ['digital_stamp_manage' => ['view']];
[$c, , , $j] = call($API, $viewOnly, 'GET', ['action' => 'list', 'status' => 'all']);
ok($c === 200 && ($j['success'] ?? false) && ($j['can_manage'] ?? true) === false, 'Library view-only: can list, told it cannot manage');
[$c] = call($API, $viewOnly, 'POST', ['action' => 'process'], null, $photo('round_blue'));
ok($c === 403, "Library view-only: cannot upload a stamp (HTTP $c)");
[$c] = call($API, $viewOnly, 'POST', ['action' => 'save', 'name' => 'x', 'width_mm' => 40]);
ok($c === 403, "Library view-only: cannot save (HTTP $c)");
[$c] = call($API, $viewOnly, 'GET', ['action' => 'users']);
ok($c === 403, "Library view-only: cannot list people (HTTP $c)");
[$c] = call($API, ['digital_stamp_manage' => ['view', 'edit']], 'GET', ['action' => 'users', 'q' => '']);
ok($c === 200, "Library manager (view + edit, not admin): may list people (HTTP $c)");
[$c] = call($API, 'admin', 'POST', ['action' => 'archive', 'id' => 1, '__badcsrf' => 1]);
ok($c === 419, "wrong CSRF token: refused (HTTP $c)");
[$c] = call($API, 'admin', 'GET', ['action' => 'archive', 'id' => 1]);
ok($c === 405, "changing actions refuse GET (HTTP $c)");
[$c] = call($API, 'admin', 'GET', ['action' => 'nonsense']);
ok($c === 400, "unknown action: 400 (HTTP $c)");

// ─────────────────────────────────────────────────────────────────────────────
section('Phase 2 · Library API — add, validate, edit, archive, restore');
@unlink($sess);
[$c, , , $j] = call($API, 'admin', 'POST', ['action' => 'process'], null, $photo('over_text'));
$tok = $j['token'] ?? '';
ok($c === 200 && preg_match('/^[a-f0-9]{32}$/', $tok) && ($j['colour_only'] ?? null) === true, "photo processed: token, coloured mode (HTTP $c)");
ok(($j['image_w'] ?? 0) > 0 && preg_match('/^#[0-9a-f]{6}$/', $j['ink_color'] ?? ''), 'size and ink colour returned');
[$c, $b] = call($API, 'admin', 'GET', ['action' => 'tmp_preview', 'token' => $tok]);
ok($c === 200 && str_starts_with($b, "\x89PNG"), 'the new stamp\'s preview opens in the same session');
putenv('DST_TEST_SESSION');
[$c] = call($API, 'admin', 'GET', ['action' => 'tmp_preview', 'token' => $tok]);
ok($c === 404, "…but not from another session (HTTP $c)");
[$c, , , $j2] = call($API, 'admin', 'POST', ['action' => 'save', 'token' => $tok, 'name' => 'X', 'width_mm' => 40]);
ok($c === 422, "saving from another session: refused (HTTP $c)");
putenv('DST_TEST_SESSION=' . $sess);
[$c, , , $j] = call($API, 'admin', 'POST', ['action' => 'process', 'token' => $tok, 'colour_only' => '0']);
ok($c === 200 && ($j['token'] ?? '') === $tok && ($j['colour_only'] ?? null) === false, 're-run on the same photo with "all dark ink": no new upload needed');
[$c, , , $j] = call($API, 'admin', 'POST', ['action' => 'process', 'token' => $tok, 'colour_only' => '1']);
ok($c === 200 && ($j['colour_only'] ?? null) === true, '…and back to coloured ink');

$n1 = "$tag Received"; $n2 = "$tag Paid"; $names = [$n1, $n2, "$n1 (blue)"];
$good = ['action' => 'save', 'token' => $tok, 'name' => $n1, 'kind' => 'received', 'width_mm' => '40',
         'default_opacity' => '90', 'ink_color' => '#2d49b5', 'date_format' => 'd/m/Y', 'use_scope' => 'all'];
$bad = [
    'empty name'               => ['name' => '  '],
    'width under 10 mm'        => ['width_mm' => '5'],
    'width not a number'       => ['width_mm' => 'abc'],
    'wider than sharp (200 dpi)' => ['width_mm' => '199', '__expect' => 'sharp'],
    'unknown kind'             => ['kind' => 'royal'],
    'ink strength 30%'         => ['default_opacity' => '30'],
    'bad ink colour'           => ['ink_color' => 'blue'],
    'unknown date format'      => ['date_format' => 'Y/d/m H:i'],
    'half a date box'          => ['date_box_x' => '0.2', 'date_box_y' => '0.3'],
    'date box too small'       => ['date_box_x' => '0.2', 'date_box_y' => '0.3', 'date_box_w' => '0.01', 'date_box_h' => '0.1', '__expect' => 'too small'],
    'date box outside stamp'   => ['date_box_x' => '0.8', 'date_box_y' => '0.3', 'date_box_w' => '0.5', 'date_box_h' => '0.1', '__expect' => 'inside'],
    'chosen with nobody'       => ['use_scope' => 'chosen'],
    'unknown scope'            => ['use_scope' => 'some'],
];
foreach ($bad as $label => $chg) {
    $expect = $chg['__expect'] ?? ''; unset($chg['__expect']);
    [$c, , , $j] = call($API, 'admin', 'POST', array_merge($good, $chg));
    ok($c === 422 && ($j['message'] ?? '') !== '' && ($expect === '' || str_contains($j['message'], $expect)), "refused — $label: " . ($j['message'] ?? "HTTP $c"));
}
[$c, , , $j] = call($API, 'admin', 'POST', array_merge($good, ['use_scope' => 'chosen', 'user_ids' => [$staffUid],
    'date_box_x' => '0.1', 'date_box_y' => '0.7', 'date_box_w' => '0.4', 'date_box_h' => '0.15']));
$id1 = (int)($j['stamp']['stamp_id'] ?? 0);
ok($c === 200 && $id1 > 0, "valid stamp saved (HTTP $c, #$id1)");
$row = dstGetStamp($pdo, $id1) ?: [];
ok(abs((float)$row['height_mm'] - round(40 * $row['image_h_px'] / $row['image_w_px'], 2)) < 0.02, "height follows the stamp's shape ({$row['height_mm']} mm)");
ok((int)$row['created_by'] === $adminUid && (int)$row['file_size'] > 0, 'who added it and the storage used are recorded');
ok(dstMaxSharpWidthMm(472) === 59.5 && dstMaxSharpWidthMm(1200) === 152.0 && dstMaxSharpWidthMm(0) === 0.0, 'sharp limit: 200 dpi, rounded down to 0.5 mm');
$noInk = $good; unset($noInk['default_opacity']); $noInk['name'] = "$tag no ink given";
[$vIn] = dstValidateStampInput($pdo, $noInk, 1000, 1000);
ok(($vIn['default_opacity'] ?? null) === 100, 'ink strength not sent: full strength (100 %)');
ok((float)$row['date_box_w'] === 0.4 && $row['use_scope'] === 'chosen', 'date area and "who may use it" stored');
$files = array_map(fn($k) => dstAbsPath((string)$row[$k]), ['image_path', 'preview_path', 'original_path']);
ok(count(array_filter($files, 'is_file')) === 3 && str_contains($row['image_path'], 'stamp_') && !str_contains($row['image_path'], $tok), 'files moved to permanent, unguessable names');
ok(!glob(dstStorageDir('stamps') . "/tmp_{$tok}_*"), 'the temporary upload files are gone');
[$c] = call($API, 'admin', 'POST', array_merge($good, ['name' => "$tag Again"]));
ok($c === 422, "the same upload cannot be saved twice (HTTP $c)");
$u = $pdo->prepare("SELECT user_id FROM company_stamp_users WHERE stamp_id = ?"); $u->execute([$id1]);
ok($u->fetchAll(PDO::FETCH_COLUMN) == [$staffUid], 'the chosen person is stored');

// Second stamp: only the admin may use it.
[$c, , , $j] = call($API, 'admin', 'POST', ['action' => 'process'], null, $photo('red_paid'));
[$c, , , $j] = call($API, 'admin', 'POST', array_merge($good, ['token' => $j['token'] ?? '', 'name' => $n1]));
ok($c === 422 && str_contains($j['message'] ?? '', 'name'), 'a second active stamp with the same name: refused');
[$c, , , $j] = call($API, 'admin', 'POST', array_merge($good, ['token' => $tok2 = (call($API, 'admin', 'POST', ['action' => 'process'], null, $photo('red_paid'))[3]['token'] ?? ''),
    'name' => $n2, 'kind' => 'paid', 'use_scope' => 'chosen', 'user_ids' => [$adminUid]]));
$id2 = (int)($j['stamp']['stamp_id'] ?? 0);
ok($c === 200 && $id2 > 0, "second stamp saved, chosen people = the admin only (#$id2)");

$stamper = ['digital_stamp' => ['view', 'create']];
[$c, , , $j] = call($API, $stamper, 'GET', ['action' => 'list', 'status' => 'all']);
$ids = array_column($j['stamps'] ?? [], 'stamp_id');
ok($c === 200 && in_array($id1, $ids, true) && !in_array($id2, $ids, true), 'a stamper sees the stamp they were chosen for, not the other');
ok(!isset(($j['stamps'][0] ?? [])['users']), 'a stamper does not see who else may use it');
[$c, $b] = call($API, $stamper, 'GET', ['action' => 'preview', 'id' => $id1]);
ok($c === 200 && $b === file_get_contents($files[1]), 'their preview opens, and it is the PREVIEW file');
ok($b !== file_get_contents($files[0]), 'the real stamp image is never sent to the browser');
[$c] = call($API, $stamper, 'GET', ['action' => 'preview', 'id' => $id2]);
ok($c === 403, "preview of a stamp they may not use: refused (HTTP $c)");
[$c] = call($API, ['digital_stamp' => ['view']], 'GET', ['action' => 'preview', 'id' => $id1]);
ok($c === 403, "view-only (cannot stamp): no stamp previews (HTTP $c)");
[$c] = call($API, $viewOnly, 'GET', ['action' => 'preview', 'id' => $id2]);
ok($c === 200, 'Library viewers see every preview');

// Edit
[$c, , , $j] = call($API, 'admin', 'POST', array_merge($good, ['id' => $id1, 'token' => '', 'name' => "$n1 (blue)", 'width_mm' => '45', 'use_scope' => 'all']));
$row2 = dstGetStamp($pdo, $id1) ?: [];
ok($c === 200 && $row2['name'] === "$n1 (blue)" && (float)$row2['width_mm'] === 45.0, "edit: name and size changed (HTTP $c)");
ok($row2['image_path'] === $row['image_path'] && (int)$row2['updated_by'] === $adminUid, 'edit: the image stays the same; who changed it is recorded');
ok($row2['date_box_x'] === null && $row2['use_scope'] === 'all', 'edit: date area removed, open to everyone');
$u->execute([$id1]);
ok($u->fetchAll(PDO::FETCH_COLUMN) === [], 'edit to "everyone": the chosen-people list is cleared');
[$c] = call($API, 'admin', 'POST', array_merge($good, ['id' => $id1, 'name' => $n2]));
ok($c === 422, "edit to another active stamp's name: refused (HTTP $c)");
[$c] = call($API, 'admin', 'POST', array_merge($good, ['id' => 999999999]));
ok($c === 404, "edit of a stamp that does not exist: 404 (HTTP $c)");

// Archive / restore
[$c] = call($API, 'admin', 'POST', ['action' => 'archive', 'id' => $id1]);
ok($c === 200 && dstGetStamp($pdo, $id1)['status'] === 'archived' && dstGetStamp($pdo, $id1)['archived_by'] == $adminUid, 'archive: stamp archived, by whom recorded');
[$c, , , $j] = call($API, $stamper, 'GET', ['action' => 'list']);
ok(!in_array($id1, array_column($j['stamps'] ?? [], 'stamp_id'), true), 'archived stamp no longer offered to stampers');
[$c] = call($API, $stamper, 'GET', ['action' => 'preview', 'id' => $id1]);
ok($c === 403, "archived stamp: stampers cannot load it (HTTP $c)");
[$c] = call($API, 'admin', 'POST', array_merge($good, ['id' => $id1, 'name' => 'Z']));
ok($c === 409, "an archived stamp cannot be edited (HTTP $c)");
[$c, , , $j] = call($API, 'admin', 'GET', ['action' => 'list', 'status' => 'archived']);
ok(in_array($id1, array_column($j['stamps'] ?? [], 'stamp_id'), true), 'it shows under Archived');
$pdo->prepare("UPDATE company_stamps SET name = ? WHERE stamp_id = ?")->execute(["$n1 (blue)", $id2]);
[$c] = call($API, 'admin', 'POST', ['action' => 'restore', 'id' => $id1]);
ok($c === 409, "restore while an active stamp has the same name: refused (HTTP $c)");
$pdo->prepare("UPDATE company_stamps SET name = ? WHERE stamp_id = ?")->execute([$n2, $id2]);
[$c] = call($API, 'admin', 'POST', ['action' => 'restore', 'id' => $id1]);
ok($c === 200 && dstGetStamp($pdo, $id1)['status'] === 'active' && dstGetStamp($pdo, $id1)['archived_at'] === null, 'restore: active again');
$log = $pdo->prepare("SELECT COUNT(*) FROM activity_logs WHERE user_id = ? AND description LIKE ?");
$log->execute([$adminUid, "%$tag%"]);
ok((int)$log->fetchColumn() >= 4, 'every change is in the activity log');

// Old temporary uploads are cleaned away.
$old = dstStorageDir('stamps') . '/tmp_' . str_repeat('a', 32) . '_orig.jpg';
file_put_contents($old, 'x'); touch($old, time() - 3 * 3600);
$new = dstStorageDir('stamps') . '/tmp_' . str_repeat('b', 32) . '_orig.jpg';
file_put_contents($new, 'x');
dstCleanupTemp();
ok(!is_file($old) && is_file($new), 'temporary uploads older than 2 hours are deleted, recent ones kept');
@unlink($new);
putenv('DST_TEST_SESSION');

// Library page: the add button only for managers.
[$c, $b] = call('app/constant/document/digital_stamp_library.php', $viewOnly);
ok($c === 200 && !str_contains($b, 'id="dstBtnAdd"') && !str_contains($b, 'id="dstStampModal"'), 'Library view-only: no Add button, no add/edit window');
[$c, $b] = call('app/constant/document/digital_stamp_library.php', 'admin');
ok(str_contains($b, 'id="dstBtnAdd"') && str_contains($b, 'id="dstStampModal"') && str_contains($b, 'data-no-autoclose="true"'), 'admin: Add button and the add/edit window');
[$c, $b] = call('app/constant/document/digital_stamp_library.php', 'admin', 'GET', ['__lang' => 'sw']);
ok(str_contains($b, 'Ongeza muhuri') && str_contains($b, 'Upana halisi (mm)'), 'Library shows in Swahili for a Swahili user');

// ─────────────────────────────────────────────────────────────────────────────
section('Phase 3 · stamping screen');
$PG = 'app/constant/document/digital_stamp.php';
[$c, $b] = call($PG, 'admin');
ok($c === 200 && str_contains($b, 'id="dstStep1"') && str_contains($b, 'id="dstStep2"') && str_contains($b, 'digital_stamp_geom.js') && str_contains($b, 'assets/js/digital_stamp.js'), 'admin: the stamping screen and its scripts');
ok(str_contains($b, 'canResize: true') && str_contains($b, 'id="dstWidth"'), 'admin: may resize (handle + width box)');
ok(str_contains($b, 'id="dstPanel"') && str_contains($b, 'offcanvas-lg offcanvas-bottom') && str_contains($b, 'id="dstBar"'), 'phone: settings in a bottom sheet, sticky action bar');
ok(preg_match('/digital_stamp\.js\?v=\d+/', $b) === 1, 'scripts carry a version, so a new release is not hidden by the browser cache');
[$c, $b] = call($PG, ['digital_stamp' => ['view', 'create']]);
ok($c === 200 && str_contains($b, 'id="dstStep1"') && str_contains($b, 'canResize: false') && !str_contains($b, 'id="dstWidth"'), 'stamper: stamping screen, no resizing');
ok(!str_contains($b, 'Drag the round handle'), 'stamper: no resize hint');
[$c, $b] = call($PG, ['digital_stamp' => ['view', 'create'], 'digital_stamp_manage' => ['view', 'edit']]);
ok(str_contains($b, 'canResize: true'), 'stamper who manages the Library: may resize');
[$c, $b] = call($PG, ['digital_stamp' => ['view']]);
ok($c === 200 && !str_contains($b, 'id="dstStep1"') && !str_contains($b, 'assets/js/digital_stamp.js'), 'view-only: no stamping screen and no stamping script');
[$c, $b] = call($PG, 'admin', 'GET', ['__lang' => 'sw']);
ok(str_contains($b, 'Chagua hati ya kupiga muhuri') && str_contains($b, 'Mipangilio ya muhuri') && str_contains($b, 'Kurasa zote'), 'stamping screen in Swahili');
ok(str_contains($b, 'Hati hii ina kurasa %1.'), 'its messages too (sent to the script in Swahili)');

section('Phase 3 · stamping API (own signatures)');
$SA = 'api/stamp/stamp.php';
// Signatures: two of the staff user (one with its file missing), one of the admin, one with a path outside its folder.
$sigDir = ROOT_DIR . '/uploads/signatures/' . $staffUid;
@mkdir($sigDir, 0755, true);
$png = imagecreatetruecolor(60, 20); imagepng($png, "$sigDir/zz_sig_ok.png"); unset($png);
$insSig = $pdo->prepare("INSERT INTO user_signatures (user_id, signature_type, file_path, status) VALUES (?, ?, ?, ?)");
$insSig->execute([$staffUid, 'drawn', "uploads/signatures/$staffUid/zz_sig_ok.png", 'active']);       $sigOk = (int)$pdo->lastInsertId();
$insSig->execute([$staffUid, 'uploaded', "/uploads/signatures/$staffUid/zz_missing.png", 'active']);  $sigGone = (int)$pdo->lastInsertId();
$insSig->execute([$staffUid, 'drawn', "uploads/signatures/$staffUid/../$adminUid/x.png", 'active']);  $sigTrav = (int)$pdo->lastInsertId();
$insSig->execute([$staffUid, 'drawn', "uploads/signatures/$staffUid/zz_sig_ok.png", 'inactive']);     $sigOff = (int)$pdo->lastInsertId();
$insSig->execute([$adminUid, 'drawn', "uploads/signatures/$staffUid/zz_sig_ok.png", 'active']);       $sigAdm = (int)$pdo->lastInsertId();
register_shutdown_function(static function () use ($sigDir, $sigOk, $sigAdm) {
    global $pdo;
    $pdo->prepare("DELETE FROM user_signatures WHERE id BETWEEN ? AND ?")->execute([$sigOk, $sigAdm]);
    @unlink("$sigDir/zz_sig_ok.png"); @rmdir($sigDir);
});
$stamper = ['digital_stamp' => ['view', 'create']];
[$c] = call($SA, [], 'GET', ['action' => 'signatures']);
ok($c === 403, "no right: refused (HTTP $c)");
[$c] = call($SA, ['digital_stamp' => ['view']], 'GET', ['action' => 'signatures']);
ok($c === 403, "view-only (cannot stamp): refused (HTTP $c)");
[$c] = call($SA, 'admin', 'GET', ['action' => 'signatures'], ['esignature' => false]);
ok($c === 403, "module off: admin refused too (HTTP $c)");
[$c, , , $j] = call($SA, $stamper, 'GET', ['action' => 'signatures']);
$ids = array_column($j['signatures'] ?? [], 'id');
ok($c === 200 && $ids === [$sigOk], 'stamper sees only their own active signature whose file exists (got ' . json_encode($ids) . ')');
ok(str_contains($j['signatures'][0]['label'] ?? '', 'Signature 1') && str_contains($j['signatures'][0]['preview_url'] ?? '', 'signature_preview'), 'it has a label and a preview link');
[$c, $b] = call($SA, $stamper, 'GET', ['action' => 'signature_preview', 'id' => $sigOk]);
ok($c === 200 && $b === file_get_contents("$sigDir/zz_sig_ok.png"), 'own signature preview opens');
[$c] = call($SA, $stamper, 'GET', ['action' => 'signature_preview', 'id' => $sigAdm]);
ok($c === 404, "someone else's signature: refused (HTTP $c)");
[$c] = call($SA, $stamper, 'GET', ['action' => 'signature_preview', 'id' => $sigTrav]);
ok($c === 404, "a stored path that leaves the user's folder: refused (HTTP $c)");
[$c] = call($SA, $stamper, 'GET', ['action' => 'signature_preview', 'id' => $sigOff]);
ok($c === 404, "an inactive signature: refused (HTTP $c)");
[$c] = call($SA, $stamper, 'GET', ['action' => 'nonsense']);
ok($c === 400, "unknown action: 400 (HTTP $c)");

section('Phase 3 · screen scripts');
$node = trim((string)@shell_exec(stripos(PHP_OS, 'WIN') === 0 ? 'where node 2>NUL' : 'command -v node 2>/dev/null'));
if ($node === '') { echo "  ~ Node is not installed here — script syntax not checked\n"; }
else {
    foreach (['assets/js/digital_stamp.js', 'assets/js/digital_stamp_geom.js'] as $f) {
        exec('node --check ' . escapeshellarg(ROOT_DIR . '/' . $f) . ' 2>&1', $o, $rc);
        ok($rc === 0, "$f: valid JavaScript");
    }
}
$js = file_get_contents(ROOT_DIR . '/assets/js/digital_stamp.js');
preg_match_all('/\bT\.([a-zA-Z]+)/', $js, $m);
[$c, $b] = call($PG, 'admin');
$missing = array_values(array_filter(array_unique($m[1]), fn($k) => !preg_match('/\b' . $k . ':\s*["\']/', $b)));
ok($missing === [], 'every message the script uses is sent by the page' . ($missing ? ': ' . implode(', ', $missing) : ''));

echo "\n" . str_repeat('=', 50) . "\n";
echo $fail === 0 ? "\u{2705} All $pass checks passed\n" : "\u{274C} $fail failed, $pass passed\n";
exit($fail === 0 ? 0 : 1);
