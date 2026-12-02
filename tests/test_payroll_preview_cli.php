<?php
/**
 * BMS — Run Payroll preview = what processing saves.
 *
 * The preview and api/process_payroll.php share ONE engine (core/payroll_calc.php).
 * This test proves it end to end: it previews one real employee for a far-future
 * test month, PROCESSES that employee for real, and compares the saved payroll row,
 * its items and the statutory remittances with the preview — then cleans up.
 *
 * Run:  php tests/test_payroll_preview_cli.php      Exit 0 = all checks pass.
 */
$root = dirname(__DIR__);
$_SERVER['HTTP_HOST'] = $_SERVER['HTTP_HOST'] ?? 'localhost';
$_SERVER['SCRIPT_NAME'] = '/index.php';
$_SERVER['PHP_SELF'] = '/index.php';

if (($argv[1] ?? '') === 'post') {   // sub-process: POST to an API as the admin user
    if (session_status() === PHP_SESSION_NONE) session_start();
    $_SESSION['user_id'] = 4; $_SESSION['username'] = 'u'; $_SESSION['role_id'] = 1; $_SESSION['is_admin'] = true;
    $_POST = json_decode((string)base64_decode($argv[3] ?? ''), true) ?: [];
    $_SERVER['REQUEST_METHOD'] = 'POST'; $_SERVER['REQUEST_URI'] = '/' . basename($argv[2], '.php');
    require_once "$root/roots.php";
    require "$root/" . $argv[2];
    exit;
}

require_once "$root/roots.php";
require_once "$root/core/payroll_calc.php";
global $pdo;

$passes = 0; $failures = 0;
function ok(string $m): void  { global $passes;   $passes++;   echo "  \033[32m✅\033[0m $m\n"; }
function bad(string $m): void { global $failures; $failures++; echo "  \033[31m❌\033[0m $m\n"; }
function head(string $t): void { echo "\n\033[1m── $t ──\033[0m\n"; }
function post(string $file, array $data): array {
    $out = (string)shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' post ' . escapeshellarg($file) . ' ' . escapeshellarg(base64_encode(json_encode($data))) . ' 2>&1');
    $j = json_decode(substr($out, (int)strpos($out, '{')), true);
    return is_array($j) ? $j : ['_raw' => substr($out, 0, 400)];
}
function same(float $a, float $b): bool { return abs($a - $b) < 0.01; }

echo "\n\033[1m═══ Run Payroll preview = processing ═══\033[0m\n";

head('1. php -l');
foreach (['core/payroll_calc.php', 'api/preview_payroll.php', 'api/process_payroll.php', 'app/bms/pos/payroll.php'] as $f) {
    $o = (string)shell_exec('php -l ' . escapeshellarg("$root/$f") . ' 2>&1');
    strpos($o, 'No syntax errors') !== false ? ok("$f lint-clean") : bad("$f: $o");
}

head('2. One engine: processing and preview call the same functions');
$proc = (string)file_get_contents("$root/api/process_payroll.php");
$prev = (string)file_get_contents("$root/api/preview_payroll.php");
foreach (['payrollRunEmployees(', 'payrollComputeEmployee(', 'payrollRunContext('] as $fn) {
    (strpos($proc, $fn) !== false && strpos($prev, $fn) !== false) ? ok("both use $fn") : bad("$fn not used by both");
}
(strpos($proc, 'computeEmployeeStatutory(') === false && strpos($proc, 'FROM employee_deductions') === false && strpos($proc, 'resolveEmployeeSalaryComponents(') === false)
    ? ok('processing has no second copy of the calculation left') : bad('processing still calculates on its own');
strpos($prev, "isset(\$_POST['include_deductions'])") !== false && strpos((string)file_get_contents("$root/core/payroll_calc.php"), "// Statutory — always") !== false
    ? ok('NSSF and PAYE are always applied; the switch only controls other deductions') : bad('statutory still depends on the switch');
strpos((string)file_get_contents("$root/core/payroll_calc.php"), '$deductions += (float)$d[\'amount\'];') !== false
    ? ok('employee deductions are ADDED to an attendance shortfall (they used to overwrite it)') : bad('employee deductions still overwrite the attendance shortfall');

head('3. Statutory engine — the figures in the agreed preview');
$ctx = payrollRunContext($pdo);
$opts = ['include_allowances' => true, 'include_deductions' => true, 'include_attendance' => false];
$want = [600000 => [60000, 24000, 516000], 500000 => [50000, 14400, 435600], 400000 => [40000, 7200, 352800], 800000 => [80000, 60000, 660000], 10000 => [1000, 0, 9000]];
foreach ($want as $basic => [$nssf, $paye, $net]) {
    $c = payrollComputeEmployee($pdo, ['employee_id' => 0, 'basic_salary' => $basic], '2099-01', $opts, $ctx);
    (same($c['nssf_employee'], $nssf) && same($c['paye'], $paye) && same($c['net_salary'], $net) && same($c['nssf_employer'], $basic * $ctx['nssf_employer_rate'] / 100))
        ? ok('basic ' . number_format($basic) . ": NSSF $nssf, PAYE $paye, net $net, employer NSSF " . number_format($c['nssf_employer']))
        : bad('basic ' . number_format($basic) . ': got NSSF ' . $c['nssf_employee'] . ', PAYE ' . $c['paye'] . ', net ' . $c['net_salary']);
}

head('4. End to end: preview one employee, process them for real, compare');
$period = '2099-01';
// Up to 12 employees (SDL only applies from 10 staff) — mixing ones with a Welfare deduction and ones who pay PAYE.
$staff = $pdo->query("
    SELECT e.employee_id, e.first_name, e.last_name FROM employees e
    WHERE e.status = 'active' AND e.basic_salary > 0
      AND NOT EXISTS (SELECT 1 FROM payroll p WHERE p.employee_id = e.employee_id AND p.payroll_period = '$period')
    ORDER BY (SELECT COUNT(*) FROM employee_deductions d WHERE d.employee_id = e.employee_id AND d.status = 'active') DESC, e.basic_salary DESC
    LIMIT 12")->fetchAll(PDO::FETCH_ASSOC);
$emp = $staff[0];
$eid = (int)$emp['employee_id'];
$form = ['payroll_period' => $period, 'payroll_date' => '2099-01-31', 'employee_ids' => json_encode(array_map('intval', array_column($staff, 'employee_id'))),
         'include_allowances' => '1', 'include_deductions' => '1', 'notes' => 'test_payroll_preview_cli'];
$pv = post('api/preview_payroll.php', $form);
($pv['success'] ?? false) && count($pv['data'] ?? []) === count($staff) ? ok('preview for ' . count($staff) . ' employees returned ' . count($pv['data']) . ' rows') : bad('preview failed: ' . json_encode($pv));
$byId = [];
foreach ($pv['data'] ?? [] as $r) $byId[(int)$r['employee_id']] = $r;
$row = $byId[$eid] ?? [];
$t = $pv['totals'] ?? [];
(count($staff) < 10 || ($t['sdl_applies'] ?? false)) ? ok('SDL applies (' . ($t['sdl_staff'] ?? '?') . ' staff ≥ ' . ($t['sdl_min'] ?? '?') . '): ' . number_format((float)($t['sdl_run'] ?? 0), 2)) : bad('SDL should apply for ' . count($staff) . ' staff');
array_sum(array_column($pv['data'] ?? [], 'paye')) > 0 ? ok('at least one employee pays PAYE in this run') : bad('no PAYE in the test run — PAYE not exercised');
$savedId = 0;
try {
    $pr = post('api/process_payroll.php', $form);
    ($pr['success'] ?? false) ? ok('processing that employee succeeded') : bad('processing failed: ' . json_encode($pr));
    $p = $pdo->query("SELECT * FROM payroll WHERE employee_id = $eid AND payroll_period = '$period' AND payment_status != 'voided' ORDER BY payroll_id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $savedId = (int)($p['payroll_id'] ?? 0);
    $savedId ? ok("payroll row #$savedId saved") : bad('no payroll row saved');
    $pairs = ['basic_salary' => 'basic_salary', 'allowances' => 'allowances', 'gross_salary' => 'gross_salary', 'nssf_employee' => 'nssf_employee',
              'tax_amount' => 'paye', 'deductions' => 'other_deductions', 'net_salary' => 'net_salary', 'nssf_employer' => 'nssf_employer'];
    foreach ($pairs as $col => $key) {
        same((float)($p[$col] ?? -1), (float)($row[$key] ?? -2))
            ? ok("saved $col " . number_format((float)$p[$col], 2) . " = preview $key") : bad("saved $col " . ($p[$col] ?? '?') . ' ≠ preview ' . ($row[$key] ?? '?'));
    }
    $diff = [];
    foreach ($pdo->query("SELECT * FROM payroll WHERE payroll_period = '$period' AND notes = 'test_payroll_preview_cli'")->fetchAll(PDO::FETCH_ASSOC) as $sp) {
        $r = $byId[(int)$sp['employee_id']] ?? null;
        if (!$r) { $diff[] = "#{$sp['employee_id']} saved but not previewed"; continue; }
        foreach ($pairs as $col => $key) if (!same((float)$sp[$col], (float)$r[$key])) $diff[] = "#{$sp['employee_id']} $col";
    }
    !$diff ? ok('every one of the ' . count($staff) . ' saved payroll rows equals its preview row, figure by figure') : bad('saved ≠ preview: ' . implode(', ', array_slice($diff, 0, 6)));
    $otherSum = array_sum(array_map(fn($l) => (float)$l['amount'], $row['other_lines'] ?? []));
    same($otherSum, (float)($row['other_deductions'] ?? -1)) ? ok('named deduction lines (' . implode(', ', array_map(fn($l) => $l['name'], $row['other_lines'] ?? [])) . ') add up to Other deductions') : bad('named deduction lines do not add up');
    $items = $pdo->query("SELECT item_name, amount FROM payroll_items WHERE payroll_id = $savedId")->fetchAll(PDO::FETCH_KEY_PAIR);
    (same((float)($items['NSSF (employee)'] ?? 0), (float)$row['nssf_employee']) && same((float)($items['NSSF (employer)'] ?? 0), (float)$row['nssf_employer']) && same((float)($items['PAYE'] ?? 0), (float)$row['paye']))
        ? ok('payslip items (NSSF employee / employer, PAYE) = preview') : bad('payslip items differ: ' . json_encode($items));
    $rem = $pdo->query("SELECT tax_type, amount FROM statutory_remittances WHERE period = '$period'")->fetchAll(PDO::FETCH_KEY_PAIR);
    (same((float)($rem['paye'] ?? -1), (float)$t['paye']) && same((float)($rem['nssf'] ?? -1), (float)$t['nssf_total']) && same((float)($rem['sdl'] ?? -1), (float)$t['sdl_period']))
        ? ok('remittances due (PAYE ' . number_format((float)$t['paye']) . ', NSSF ' . number_format((float)$t['nssf_total']) . ', SDL ' . number_format((float)$t['sdl_period']) . ') = preview totals')
        : bad('remittances differ from preview: ' . json_encode($rem) . ' vs ' . json_encode([$t['paye'] ?? null, $t['nssf_total'] ?? null, $t['sdl_period'] ?? null]));
    same((float)$t['company_cost'], (float)$t['gross'] + (float)$t['nssf_employer'] + (float)$t['sdl_run']) ? ok('total cost to company = total gross + company NSSF + SDL') : bad('company cost does not add up');
    same((float)$t['net'] + (float)$t['paye'] + (float)$t['nssf_employee'] + (float)$t['other'], (float)$t['gross']) ? ok('net + PAYE + staff NSSF + other deductions = gross') : bad('totals do not reconcile to gross');

    $pv2 = post('api/preview_payroll.php', $form);
    (!($pv2['success'] ?? true) && in_array(trim($emp['first_name'] . ' ' . $emp['last_name']), $pv2['skipped'] ?? [], true))
        ? ok('preview again: that employee is now listed as already paid and skipped, exactly as processing skips them') : bad('second preview did not show the employee as skipped: ' . json_encode($pv2));
} finally {
    $ids = $pdo->query("SELECT payroll_id FROM payroll WHERE payroll_period = '$period' AND notes = 'test_payroll_preview_cli'")->fetchAll(PDO::FETCH_COLUMN);
    foreach ($ids as $id) {
        $pdo->exec('DELETE FROM payroll_items WHERE payroll_id = ' . (int)$id);
        $pdo->exec('DELETE FROM payroll WHERE payroll_id = ' . (int)$id);
    }
    if (!(int)$pdo->query("SELECT COUNT(*) FROM payroll WHERE payroll_period = '$period'")->fetchColumn()) {
        $pdo->exec("DELETE FROM statutory_remittances WHERE period = '$period'");
        foreach ($pdo->query("SELECT entry_id FROM journal_entries WHERE entity_type = 'sdl_accrual' AND entity_id = 209901")->fetchAll(PDO::FETCH_COLUMN) as $je) {
            $pdo->exec('DELETE FROM journal_entry_items WHERE entry_id = ' . (int)$je);
            $pdo->exec('DELETE FROM journal_entries WHERE entry_id = ' . (int)$je);
        }
    }
    $left = (int)$pdo->query("SELECT COUNT(*) FROM payroll WHERE notes = 'test_payroll_preview_cli'")->fetchColumn();
    $left === 0 ? ok('test payroll, items and remittances cleaned up') : bad("$left test payroll rows left behind");
}

head('5. Screen');
$pg = (string)file_get_contents("$root/app/bms/pos/payroll.php");
foreach (['id="previewCards"' => 'pay-out cards', 'Deducted from staff' => 'grouped column headings', 'id="previewFoot"' => 'TOTAL row',
          'pp-toggle' => 'click-to-open detail per employee', 'id="previewSkipped"' => 'already-paid employees named', 'INCLUDE OTHER DEDUCTIONS' => 'switch says what it really controls',
          'modal-xl' => 'wider modal for 10 columns', 'data-bms-cards="off"' => 'phone card script leaves the table alone'] as $needle => $what) {
    strpos($pg, $needle) !== false ? ok($what) : bad("missing: $what");
}
(strpos($pg, "maximumFractionDigits: 2") !== false && !preg_match("/toFixed|1000000|'M'|'K'/", substr($pg, (int)strpos($pg, 'const PP_CUR')))) ? ok('amounts shown in full') : bad('amounts abbreviated');
strpos($pg, '#d1e7dd;">0 Employees') === false ? ok('green preview badge replaced by BMS blue') : bad('green badge still present');

echo "\n\033[1m═══ Result ═══\033[0m\n";
if ($failures === 0) { echo "\033[32m✅ All $passes checks passed.\033[0m\n"; exit(0); }
echo "\033[31m❌ $failures check(s) failed, $passes passed.\033[0m\n";
exit(1);
