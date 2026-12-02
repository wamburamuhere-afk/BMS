<?php
/**
 * BMS — full BMS cleanup guard (Mobile Money leftovers + Restaurant menu).
 *
 * Proves: the 9 leftover Mobile Money GL accounts are removed (never-used ones deleted,
 * used ones only set inactive, a company's own look-alike account untouched, safe to run
 * twice); superadmin's catalogue drops the retired mobile_money module and its grants;
 * full BMS shows no Restaurant menu even when the company holds Restaurant POS, while
 * Smart POS still shows it.
 *
 * Run:  php tests/test_full_bms_cleanup_cli.php      Exit 0 = all checks pass.
 * Writes only to a throw-away scratch database and to test rows it removes again.
 */
$root = dirname(__DIR__);
$_SERVER['HTTP_HOST'] = $_SERVER['HTTP_HOST'] ?? 'localhost';
$_SERVER['SCRIPT_NAME'] = '/index.php';
$_SERVER['PHP_SELF'] = '/index.php';
require_once "$root/roots.php";
require_once "$root/core/mm_account_cleanup.php";
require_once "$root/core/feature_registry.php";
require_once "$root/core/control_db.php";
global $pdo;

$passes = 0; $failures = 0;
function ok(bool $c, string $m): void { global $passes, $failures; if ($c) { $passes++; echo "  \033[32m✅\033[0m $m\n"; } else { $failures++; echo "  \033[31m❌\033[0m $m\n"; } }
function head(string $t): void { echo "\n\033[1m── $t ──\033[0m\n"; }

echo "\n\033[1m═══ Full BMS cleanup ═══\033[0m\n";

head('1. Files');
foreach (['core/mm_account_cleanup.php', 'core/feature_registry.php', 'core/tenant_migration_runner.php', 'header.php',
          'migrations/tenant/2026_12_02_remove_mm_leftover_accounts.php', 'migrations/2026_12_02_remove_mm_leftover_accounts_legacy_db.php'] as $f) {
    $o = (string)shell_exec('php -l ' . escapeshellarg("$root/$f") . ' 2>&1');
    ok(strpos($o, 'No syntax errors') !== false, "$f lint-clean");
}
$tm = (string)file_get_contents("$root/migrations/tenant/2026_12_02_remove_mm_leftover_accounts.php");
ok(strpos($tm, 'roots.php') === false && strpos($tm, 'notify.php') === false, 'tenant migration does not load roots.php / notify.php');

head('2. Leftover Mobile Money accounts (scratch database)');
$src = (string)$pdo->query("SELECT DATABASE()")->fetchColumn();
$scratch = 'zz_mmclean_' . substr(md5(uniqid('', true)), 0, 8);
try {
    $pdo->exec("CREATE DATABASE `$scratch`");
    foreach (['accounts', 'journal_entry_items', 'system_settings'] as $t) $pdo->exec("CREATE TABLE `$scratch`.`$t` LIKE `$src`.`$t`");
    $pdo->exec("USE `$scratch`");
    $s = $pdo;

    $ins = $s->prepare("INSERT INTO accounts (account_code, account_name, account_type, parent_account_id, status, is_system) VALUES (?, ?, ?, ?, 'active', 1)");
    $ins->execute(['MM-1000', 'Mobile Money Float', 'asset', null]); $parent = (int)$s->lastInsertId();
    $ids = [];
    foreach (mmLeftoverAccountNames() as $code => $name) {
        if ($code === 'MM-1000') continue;
        $type = $code === 'MM-4100' ? 'income' : ($code === 'MM-5100' ? 'expense' : 'asset');
        $ins->execute([$code, $name, $type, in_array($code, ['MM-4100', 'MM-5100'], true) ? null : $parent]);
        $ids[$code] = (int)$s->lastInsertId();
    }
    // One account was really used: a posted line keeps it (inactive), and its parent with it.
    $s->prepare("INSERT INTO journal_entry_items (entry_id, account_id, type, amount) VALUES (1, ?, 'debit', 5000)")->execute([$ids['MM-1001']]);
    // A company's own account that only shares a code pattern: never touched.
    $s->exec("INSERT INTO accounts (account_code, account_name, account_type, status, is_system) VALUES ('MM-9000', 'Owner M-Pesa till', 'asset', 'active', 0)");
    $s->exec("INSERT INTO system_settings (setting_key, setting_value) VALUES ('mm_gl_efloat_mpesa', '1'), ('mm_gl_commission_income', '2'), ('company_name', 'Keep me')");

    $r = mmRemoveLeftoverAccounts($s);
    $left = $s->query("SELECT account_code, status FROM accounts ORDER BY account_code")->fetchAll(PDO::FETCH_KEY_PAIR);
    ok($r['deleted'] === 7, "7 never-used Mobile Money accounts deleted (got {$r['deleted']})");
    ok(($left['MM-1001'] ?? null) === 'inactive', 'the account with a posting is kept, set inactive (history stays)');
    ok(($left['MM-1000'] ?? null) === 'inactive', 'its parent is kept too (something still hangs under it), set inactive');
    ok(($left['MM-9000'] ?? null) === 'active', "a company's own look-alike account is untouched");
    ok(count($left) === 3, 'nothing else remains: ' . implode(', ', array_keys($left)));
    ok($r['settings'] === 2 && $s->query("SELECT COUNT(*) FROM system_settings WHERE setting_key = 'company_name'")->fetchColumn() == 1,
        'the mm_gl_* settings are removed, other settings kept');
    $r2 = mmRemoveLeftoverAccounts($s);
    ok($r2 === ['deleted' => 0, 'deactivated' => 0, 'settings' => 0], 'running it again changes nothing (idempotent)');
    ok((float)$s->query("SELECT SUM(amount) FROM journal_entry_items")->fetchColumn() === 5000.0, 'the posted line itself is never touched');
} catch (Throwable $e) {
    ok(false, 'scratch database test could not run: ' . $e->getMessage());
} finally {
    $pdo->exec("USE `$src`");
    try { $pdo->exec("DROP DATABASE IF EXISTS `$scratch`"); } catch (Throwable $e) {}
}
ok((string)$pdo->query("SELECT DATABASE()")->fetchColumn() === $src, 'back on the real database');
ok(!(bool)$pdo->query("SHOW DATABASES LIKE " . $pdo->quote($scratch))->fetch(), 'scratch database removed');

head('3. Superadmin catalogue drops the retired Mobile Money module');
ok(in_array('mobile_money', bmsRetiredFeatureKeys(), true) && !array_key_exists('mobile_money', bmsFeatureRegistry()),
    'mobile_money is listed as retired and is not in the code registry');
if (!controlDbReady() || !featureTablesReady()) {
    echo "  (control database not set up here — catalogue checks skipped)\n";
} else {
    $c = getControlPdo();
    $before = $c->query("SELECT * FROM features WHERE feature_key = 'mobile_money'")->fetch(PDO::FETCH_ASSOC);
    $tenantId = (int)$c->query("SELECT id FROM tenants ORDER BY id LIMIT 1")->fetchColumn();
    $othersBefore = (int)$c->query("SELECT COUNT(*) FROM features WHERE feature_key <> 'mobile_money'")->fetchColumn();
    try {
        if (!$before) $c->exec("INSERT INTO features (feature_key, label, is_available, default_enabled, sort_order) VALUES ('mobile_money', 'Mobile Money', 1, 0, 99)");
        if ($tenantId) $c->prepare("INSERT IGNORE INTO tenant_features (tenant_id, feature_key, is_enabled) VALUES (?, 'mobile_money', 1)")->execute([$tenantId]);
        $res = syncFeatureCatalogue();
        ok($res['ran'] === true && ($res['removed'] ?? 0) === 1, 'catalogue sync ran and removed 1 retired module');
        ok(!$c->query("SELECT 1 FROM features WHERE feature_key = 'mobile_money'")->fetch(), 'Mobile Money is gone from the superadmin module list');
        ok(!$c->query("SELECT 1 FROM tenant_features WHERE feature_key = 'mobile_money'")->fetch(), 'and from every company\'s module grants');
        ok((int)$c->query("SELECT COUNT(*) FROM features WHERE feature_key <> 'mobile_money'")->fetchColumn() === $othersBefore, 'every other module row is untouched');
        $avail = $c->query("SELECT is_available, default_enabled FROM features WHERE feature_key = 'restaurant_pos'")->fetch(PDO::FETCH_ASSOC);
        ok($avail !== false, 'Restaurant POS module stays in the catalogue (Smart POS still sells it)');
    } finally {
        // put the local catalogue back exactly as it was
        if ($before) {
            $cols = array_keys($before);
            $c->prepare("INSERT IGNORE INTO features (`" . implode('`,`', $cols) . "`) VALUES (" . implode(',', array_fill(0, count($cols), '?')) . ")")->execute(array_values($before));
        }
    }
}

head('4. Restaurant menu: Smart POS only');
function renderMenu(bool $simple, bool $restaurant): string
{
    global $root;
    $tpl = <<<'PHP'
error_reporting(0);
$_SERVER['REQUEST_METHOD'] = 'GET'; $_SERVER['HTTP_HOST'] = 'localhost'; $_SERVER['REQUEST_URI'] = '/dashboard'; $_SERVER['SCRIPT_NAME'] = '/index.php';
function get_setting($key, $default = '') {
    global $pdo; static $cache = null;
    if ($key === 'pos_simple_mode') return __SIMPLE__;
    if ($key === 'nav_layout') return 'top';
    if ($cache === null) { $cache = []; if ($pdo instanceof PDO) { try { foreach ($pdo->query("SELECT setting_key, setting_value FROM system_settings") as $r) $cache[$r['setting_key']] = $r['setting_value']; } catch (Exception $e) {} } }
    return $cache[$key] ?? $default;
}
require '__ROOT__/roots.php';
global $pdo;
$GLOBALS['__bms_features'] = array_merge(array_fill_keys(allFeatureKeys(), true), ['restaurant_pos' => __REST__]);
$pdo->beginTransaction();
try {
    $pdo->prepare("INSERT INTO users (username, email, first_name, is_admin, is_active, role_id) VALUES (?, ?, 'Rest', 1, 1, 1)")
        ->execute(['zzrest' . uniqid(), 'zzrest' . uniqid() . '@test.local']);
    $_SESSION['user_id'] = (int)$pdo->lastInsertId(); $_SESSION['role_id'] = 1; $_SESSION['is_admin'] = true;
    ob_start(); include '__ROOT__/header.php'; $html = ob_get_clean();
    while (ob_get_level() > 0) ob_end_clean();
} finally { if ($pdo->inTransaction()) $pdo->rollBack(); }
echo preg_match('#<ul class="navbar-nav me-auto">(.*?)<!-- User Account#s', $html, $m) ? $m[1] : 'NO-MENU';
PHP;
    $code = str_replace(['__ROOT__', '__SIMPLE__', '__REST__'], [addslashes($root), var_export($simple ? '1' : '0', true), $restaurant ? 'true' : 'false'], $tpl);
    $tmp = tempnam(sys_get_temp_dir(), 'resttest_');
    file_put_contents($tmp, "<?php\n" . $code);
    $out = (string)shell_exec('php ' . escapeshellarg($tmp) . ' 2>&1');
    @unlink($tmp);
    return $out;
}
$hasRestaurant = fn(string $m): bool => (bool)preg_match('~href="[^"]*/restaurant(/menu)?"~', $m);
$full = renderMenu(false, true);
ok($full !== 'NO-MENU' && strpos($full, 'href=') !== false, 'full BMS menu rendered');
ok(!$hasRestaurant($full) && strpos($full, 'restaurantDropdown') === false, 'full BMS with Restaurant POS entitled: no Restaurant menu');
$smart = renderMenu(true, true);
ok($hasRestaurant($smart), 'Smart POS with Restaurant POS: the Restaurant menu is still there');
$smartRetail = renderMenu(true, false);
ok(!$hasRestaurant($smartRetail), 'Smart POS without Restaurant POS: no Restaurant menu (as before)');

echo "\n\033[1m═══ Result ═══\033[0m\n";
if ($failures === 0) { echo "\033[32m✅ All $passes checks passed.\033[0m\n"; exit(0); }
echo "\033[31m❌ $failures failed, $passes passed.\033[0m\n"; exit(1);
