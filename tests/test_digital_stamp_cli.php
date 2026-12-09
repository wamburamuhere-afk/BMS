<?php
/**
 * tests/test_digital_stamp_cli.php — Digital Stamp (digital_stamp_plan.md).
 *
 * Runs against the local database (not in GitHub CI, which has none).
 * Sections are added phase by phase:
 *   Phase 1 — schema (idempotent), tenant migration on a scratch database,
 *             module switch, rights, routes, menus, protected storage, pages.
 *
 *   php tests/test_digital_stamp_cli.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../roots.php';
require_once ROOT_DIR . '/core/digital_stamp_schema.php';
require_once ROOT_DIR . '/core/digital_stamp.php';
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
$code = isset($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $mm) ? (int)$mm[1] : 0;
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

echo "\n" . str_repeat('=', 50) . "\n";
echo $fail === 0 ? "\u{2705} All $pass checks passed\n" : "\u{274C} $fail failed, $pass passed\n";
exit($fail === 0 ? 0 : 1);
