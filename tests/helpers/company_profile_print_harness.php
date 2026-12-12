<?php
/**
 * tests/helpers/company_profile_print_harness.php — one run of a real Company
 * Profile page, used by tests/test_company_profile_print_cli.php.
 *
 *   php tests/helpers/company_profile_print_harness.php '<json config>'
 *
 * Everything happens inside ONE outer transaction that is always rolled back
 * (savepoints stand in for the page's own transactions), so the local
 * database is never changed. get_setting() is replaced (before roots.php
 * defines it) by an uncached read, so the test can switch Projects on/off.
 *
 * Config: mode (print|profile|post), features, enable_projects, fill, wipe_projects,
 *         get, post, admin. Output after the marker line: the page HTML, or for
 *         mode=post a JSON dump of what was saved (written at shutdown, since the
 *         page redirects with exit()).
 */
if (PHP_SAPI !== 'cli') exit;
error_reporting(E_ALL & ~E_DEPRECATED);
$arg = $argv[1] ?? '{}';
if (strncmp($arg, 'b64:', 4) === 0) $arg = base64_decode(substr($arg, 4)); // Windows strips quotes from shell args
$cfg = json_decode($arg, true) ?: [];
ob_start(); // CLI: keep header() calls from warning about output already sent

function get_setting($key, $default = '') {
    global $pdo;
    try {
        $s = $pdo->prepare("SELECT setting_value FROM system_settings WHERE setting_key = ? LIMIT 1");
        $s->execute([$key]);
        $v = $s->fetchColumn();
        return $v === false ? $default : $v;
    } catch (Throwable $e) { return $default; }
}

$root = dirname(__DIR__, 2);
$GLOBALS['root'] = $root;
$_SERVER['HTTP_HOST'] = $_SERVER['HTTP_HOST'] ?? 'localhost';
require_once "$root/roots.php";
require_once "$root/core/permissions.php";
require_once "$root/core/company_profile_print.php";
if (session_status() === PHP_SESSION_NONE) @session_start();

class CppSavepointPDO extends PDO
{
    private int $depth = 0;
    public function startOuter(): void { parent::beginTransaction(); $this->depth = 1; }
    public function endOuter(): void { if ($this->depth > 0) { parent::rollBack(); $this->depth = 0; } }
    public function beginTransaction(): bool { $this->depth++; $this->exec("SAVEPOINT sp{$this->depth}"); return true; }
    public function commit(): bool { $this->exec("RELEASE SAVEPOINT sp{$this->depth}"); $this->depth--; return true; }
    public function rollBack(): bool { $this->exec("ROLLBACK TO SAVEPOINT sp{$this->depth}"); $this->depth--; return true; }
    public function inTransaction(): bool { return $this->depth > 1; }
}
$pdo = new CppSavepointPDO('mysql:host=' . DB_SERVER . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USERNAME, DB_PASSWORD);
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$GLOBALS['pdo'] = $pdo;
$pdo->startOuter();

$admin = (int)$pdo->query("SELECT user_id FROM users WHERE is_active = 1 AND role_id = 1 ORDER BY user_id LIMIT 1")->fetchColumn();
if (!empty($cfg['admin']) || !array_key_exists('admin', $cfg)) {
    $_SESSION['user_id'] = $admin; $_SESSION['username'] = 'admin'; $_SESSION['role'] = 'admin'; $_SESSION['role_id'] = 1; $_SESSION['is_admin'] = true;
} else {
    $u = (int)$pdo->query("SELECT user_id FROM users WHERE is_active = 1 AND role_id <> 1 ORDER BY user_id LIMIT 1")->fetchColumn();
    $_SESSION['user_id'] = $u; $_SESSION['username'] = 'staff'; $_SESSION['role'] = 'staff'; $_SESSION['role_id'] = 99; $_SESSION['is_admin'] = false;
}
$_SESSION['csrf_token'] = 'test-csrf'; $_SESSION['user_lang'] = 'en';
if (isset($cfg['features'])) $GLOBALS['__bms_features'] = $cfg['features'];

cppSetSetting($pdo, 'enable_projects', (string)($cfg['enable_projects'] ?? '1'));

if (!empty($cfg['wipe_projects'])) {
    $pdo->exec("SET FOREIGN_KEY_CHECKS = 0");
    $pdo->exec("DELETE FROM projects");
}

$keys = array_merge(array_keys(cppTextKeys()), array_keys(cppListSpecs()));
if (array_key_exists('fill', $cfg)) {
    // A known starting point: every profile extra empty, no key staff.
    foreach ($keys as $k) cppSetSetting($pdo, $k, '');
    $pdo->exec("DELETE FROM company_profile_key_staff");
    foreach (['company_vrn', 'company_website', 'company_registration_no'] as $k) cppSetSetting($pdo, $k, '');
}
if (!empty($cfg['fill'])) {
    $set = [
        'company_name' => 'Harness Test Co', 'company_tin' => '111-222-333', 'company_vrn' => '40-000001-A',
        'company_website' => 'www.example.co.tz', 'company_phone' => '+255 700 000 000', 'company_email' => 'info@example.co.tz',
        'company_tagline' => 'Building since 2010.', 'company_registration_no' => 'BRELA 999', 'company_year_founded' => '2010',
        'company_about' => 'We build things.', 'company_mission' => 'Mission text here.', 'company_vision' => 'Vision text here.',
        'company_core_values' => json_encode([['title' => 'Integrity', 'text' => 'Honest work.']]),
        'company_services' => json_encode([['name' => 'Civil works', 'description' => 'Roads and buildings.']]),
        'company_licences' => json_encode([['body' => 'CRB', 'category' => 'Class III', 'number' => 'B3/1', 'valid_until' => '2027-06-30']]),
        'company_bank_accounts' => json_encode([['bank' => 'Test Bank PLC', 'account_no' => '0150-99', 'account_name' => '', 'branch' => 'Moshi', 'swift' => 'TESTTZTZ']]),
    ];
    foreach ($set as $k => $v) cppSetSetting($pdo, $k, $v);
    // Three key staff in one reporting line: top <- mid <- low.
    $emps = $pdo->query("SELECT employee_id FROM employees WHERE status = 'active' ORDER BY employee_id LIMIT 3")->fetchAll(PDO::FETCH_COLUMN);
    if (count($emps) === 3) {
        [$top, $mid, $low] = array_map('intval', $emps);
        $pdo->prepare("UPDATE employees SET reporting_to_id = NULL WHERE employee_id = ?")->execute([$top]);
        $pdo->prepare("UPDATE employees SET reporting_to_id = ? WHERE employee_id = ?")->execute([$top, $mid]);
        $pdo->prepare("UPDATE employees SET reporting_to_id = ? WHERE employee_id = ?")->execute([$mid, $low]);
        $ins = $pdo->prepare("INSERT INTO company_profile_key_staff (employee_id, qualification, years_experience, professional_reg, sort_order) VALUES (?, ?, ?, ?, ?)");
        $ins->execute([$top, 'MSc Civil', 20, 'ERB PE 1', 1]);
        $ins->execute([$mid, 'BSc Civil', 10, null, 2]);
        $ins->execute([$low, null, null, null, 3]);
    }
    // Projects: newest two completed, next two in progress, the rest on hold.
    $ids = $pdo->query("SELECT project_id FROM projects ORDER BY project_id")->fetchAll(PDO::FETCH_COLUMN);
    foreach (array_values($ids) as $i => $pid) {
        $status = $i < 2 ? 'completed' : ($i < 4 ? 'active' : 'on_hold');
        $pdo->prepare("UPDATE projects SET status = ?, start_date = ?, deadline = ?, contract_sum = ?, client_name = ?, customer_id = NULL,
                       contract_number = ?, discipline = 'Civil', role_position = 'Main contractor', progress_percent = ?, budget_currency = ?, project_name = ?
                       WHERE project_id = ?")
            ->execute([$status, (2020 + $i) . '-01-10', (2020 + $i) . '-09-30', 100000000 * ($i + 1), 'Client ' . chr(65 + $i), 'C-' . $i,
                       $status === 'completed' ? 100 : 40 + $i, bmsCompanyCurrency(), 'Harness Project ' . ($i + 1), $pid]);
    }
}

echo "<<<CPP-OUT>>>\n";
$mode = $cfg['mode'] ?? 'print';
if ($mode === 'post') {
    register_shutdown_function(function () use ($pdo) {
        $dump = ['settings' => cppSettings($pdo), 'staff' => cppKeyStaffRows($pdo),
                 'success' => $_SESSION['success_msg'] ?? null, 'error' => $_SESSION['error_msg'] ?? null];
        echo "\n<<<CPP-JSON>>>" . json_encode($dump) . "<<<CPP-END>>>\n";
        $pdo->endOuter();
    });
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_SERVER['REQUEST_URI'] = '/company_profile';
    $_POST = ($cfg['post'] ?? []) + ['print_details' => '1'];
    ob_start();
    include "$root/app/constant/settings/company_profile.php";
    ob_end_clean();
    exit;
}

register_shutdown_function(function () use ($pdo) { $pdo->endOuter(); });
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/company_profile';
$_GET = $cfg['get'] ?? [];
include $mode === 'profile'
    ? "$root/app/constant/settings/company_profile.php"
    : "$root/app/constant/settings/company_profile_print.php";
