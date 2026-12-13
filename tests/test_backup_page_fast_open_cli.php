<?php
/**
 * BMS — Settings > Admin > Backup opens fast (2026-12-13). No MySQL needed.
 *
 * The page used to make the once-a-day fallback backup (full ZIP of the
 * database + uploads/) and read the database size from information_schema
 * BEFORE showing anything, holding the session lock meanwhile. A backup that
 * kept failing never wrote its marker, so every open repeated it.
 *
 * Proves:
 *   1. the page runs no backup and no information_schema query while loading;
 *      it only asks bms_auto_backup_due();
 *   2. bms_auto_backup_due(): due after 24 h without a successful daily backup,
 *      not due within an hour of the last attempt (failure back-off);
 *   3. bms_run_auto_backup() records the attempt even when the backup fails,
 *      removes the partial file, and does not run twice in a row;
 *   4. the API releases the session lock for the long actions.
 *
 * Run:  php tests/test_backup_page_fast_open_cli.php      Exit 0 = all checks pass.
 */
$root = dirname(__DIR__);
$passes = 0; $failures = 0;
function ok(bool $c, string $m): void { global $passes, $failures; if ($c) { $passes++; echo "  \033[32m✅\033[0m $m\n"; } else { $failures++; echo "  \033[31m❌\033[0m $m\n"; } }
function codeOnly(string $src): string {
    $out = '';
    foreach (token_get_all($src) as $t) {
        if (is_array($t)) { if ($t[0] === T_COMMENT || $t[0] === T_DOC_COMMENT) continue; $out .= $t[1]; }
        else $out .= $t;
    }
    return $out;
}

require_once "$root/core/backup.php";

echo "\n── 1. Page load (app/constant/settings/backup_restore.php) ──\n";
$page = codeOnly(file_get_contents("$root/app/constant/settings/backup_restore.php"));
$php  = substr($page, 0, strpos($page, '?>'));          // the PHP that runs before any output
ok(strpos($php, 'bms_auto_backup_due($backupsDir)') !== false, 'only checks whether the daily backup is due');
foreach (['bms_write_zip_backup', 'bms_write_dump', 'bms_run_auto_backup', 'bms_apply_retention', 'information_schema'] as $heavy) {
    ok(strpos($page, $heavy) === false, "no $heavy while the page loads");
}
ok(strpos($page, "action: 'auto_backup'") !== false && strpos($page, 'AUTO_BACKUP_DUE') !== false,
   'the browser starts the daily backup after the page is shown, only when due');
ok(strpos($page, "action: 'db_size'") !== false && strpos($page, 'id="dbSizeValue"') !== false,
   'the database size badge is filled after the page is shown');

echo "\n── 2. bms_auto_backup_due() ──\n";
$dir = sys_get_temp_dir() . '/bms_fast_open_' . getmypid() . '/';
@mkdir($dir, 0700, true);
function filesIn(string $d): array { return array_values(array_filter(array_map(fn($n) => $d . $n, array_diff(scandir($d) ?: [], ['.', '..'])), 'is_file')); }
foreach (filesIn($dir) as $f) @unlink($f);
$now = time();
ok(bms_auto_backup_due($dir, $now) === true, 'due in a folder that never had a daily backup');
file_put_contents($dir . '.last_auto_backup', $now - 3600);
ok(bms_auto_backup_due($dir, $now) === false, 'not due an hour after a successful daily backup (scheduled or page)');
file_put_contents($dir . '.last_auto_backup', $now - 90000);
ok(bms_auto_backup_due($dir, $now) === true, 'due again after 24 h');
file_put_contents($dir . '.last_auto_attempt', $now - 600);
ok(bms_auto_backup_due($dir, $now) === false, 'not due 10 minutes after an attempt (a failing backup is not repeated on every open)');
file_put_contents($dir . '.last_auto_attempt', $now - 3700);
ok(bms_auto_backup_due($dir, $now) === true, 'tried again after an hour');

echo "\n── 3. bms_run_auto_backup() on a failing backup ──\n";
// SQLite has no SHOW FULL TABLES, so the dump fails — the failing-backup case.
@unlink($dir . '.last_auto_attempt');
@unlink($dir . '.last_auto_backup');
$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$logged = ini_set('error_log', $dir . 'php_errors.log');
$r = bms_run_auto_backup($pdo, $dir, $dir . 'no_uploads', '');
ok($r['ran'] === true && $r['ok'] === false && $r['error'] !== null, 'reports the failure with its message');
ok(is_file($dir . '.last_auto_attempt') && abs((int)file_get_contents($dir . '.last_auto_attempt') - time()) < 60, 'records the attempt');
ok(!is_file($dir . '.last_auto_backup'), 'does not mark the day as backed up');
ok(glob($dir . 'auto_backup_*.zip') === [], 'leaves no partial backup file');
$r2 = bms_run_auto_backup($pdo, $dir, $dir . 'no_uploads', '');
ok($r2['ran'] === false, 'a second open right after does not run it again');

$lock = fopen($dir . '.auto_backup.lock', 'c'); flock($lock, LOCK_EX);
@unlink($dir . '.last_auto_attempt');
// Same process, so flock on a second handle still conflicts on Linux (per open file description).
$r3 = bms_run_auto_backup($pdo, $dir, $dir . 'no_uploads', '');
ok($r3['ran'] === false, 'does not start while another request holds the lock');
flock($lock, LOCK_UN); fclose($lock);

foreach (filesIn($dir) as $f) @unlink($f);
@rmdir($dir);
if ($logged !== false) ini_set('error_log', $logged);

echo "\n── 4. API (api/backup_actions.php) ──\n";
$api = codeOnly(file_get_contents("$root/api/backup_actions.php"));
ok((bool)preg_match("/in_array\\(\\\$action, \\['create_backup', 'auto_backup', 'db_size'\\], true\\).*?session_write_close\\(\\);/s", $api),
   'create, daily backup and size release the session lock, so other pages do not wait');
ok((bool)preg_match("/case 'auto_backup':\\s*\\\$r = bms_run_auto_backup\\(\\\$pdo, \\\$backupsDir, ROOT_DIR \\. '\\/uploads', \\\$uploadPrefix\\);/", $api),
   'the daily backup uses this company\'s own backup folder and uploads');
ok(strpos($api, 'bms_database_size_mb($pdo, bmsCurrentDbName())') !== false, 'the size is of the database this request owns');
$gate = strpos($api, "canDelete('backup_restore')");
ok($gate !== false && $gate < strpos($api, "case 'auto_backup'") && strpos($api, 'csrf_check();') < strpos($api, 'switch ($action)'),
   'both new actions sit behind the same permission and CSRF checks');

echo "\nPasses: $passes  Failures: $failures\n";
exit($failures ? 1 : 0);
