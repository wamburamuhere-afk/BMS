<?php
// Run Payroll preview — what "Execute Final Processing" would save, before saving it.
// Uses the SAME selection and calculation as api/process_payroll.php (core/payroll_calc.php),
// so every figure here is the figure that will be saved and posted to the books.
require_once __DIR__ . '/../roots.php';
require_once __DIR__ . '/../core/payroll_calc.php';

header('Content-Type: application/json');

if (!isset($_SESSION['user_id'])) {
    echo json_encode(['success' => false, 'message' => t('Unauthorized access')]);
    exit();
}
// Same permission as processing: the preview shows computed salary data.
if (!canCreate('payroll')) {
    echo json_encode(['success' => false, 'message' => t('You do not have permission to preview payroll.')]);
    exit();
}

try {
    $payroll_period = trim($_POST['payroll_period'] ?? $_POST['period'] ?? '');
    if (!preg_match('/^\d{4}-\d{2}$/', $payroll_period)) {
        echo json_encode(['success' => false, 'message' => t('Payroll period is required.')]);
        exit();
    }
    $employee_ids = isset($_POST['employee_ids']) ? json_decode((string)$_POST['employee_ids'], true) : [];

    $selection = payrollRunEmployees($pdo, $payroll_period, [
        'employee_ids'      => is_array($employee_ids) ? $employee_ids : [],
        'department_id'     => trim($_POST['department_id'] ?? ''),
        'employment_status' => trim($_POST['employment_status'] ?? ''),
    ]);
    $skipped = array_map(fn($e) => trim($e['first_name'] . ' ' . $e['last_name']), $selection['skipped']);

    if (!$selection['employees']) {
        echo json_encode([
            'success' => false,
            'message' => $selection['skipped']
                ? t('All selected employees already have payroll for this period.')
                : t('No employees found matching the criteria'),
            'skipped' => $skipped,
        ]);
        exit();
    }

    $ctx  = payrollRunContext($pdo);
    $opts = [
        'include_allowances' => isset($_POST['include_allowances']),
        'include_deductions' => isset($_POST['include_deductions']),
        'include_attendance' => isset($_POST['include_attendance']),
    ];

    $r2 = fn($v) => round((float)$v, 2);
    $rows = [];
    $tot = ['basic' => 0.0, 'allowances' => 0.0, 'gross' => 0.0, 'nssf_employee' => 0.0, 'paye' => 0.0, 'other' => 0.0, 'net' => 0.0, 'nssf_employer' => 0.0, 'employer_cost' => 0.0];
    $otherNames = [];
    foreach ($selection['employees'] as $e) {
        $c = payrollComputeEmployee($pdo, $e, $payroll_period, $opts, $ctx);
        $rows[] = [
            'employee_id'     => (int)$e['employee_id'],
            'employee_name'   => trim($e['first_name'] . ' ' . $e['last_name']),
            'basic_salary'    => $r2($c['basic_salary']),
            'allowances'      => $r2($c['allowances']),
            'gross_salary'    => $r2($c['gross_salary']),
            'nssf_employee'   => $r2($c['nssf_employee']),
            'nssf_rate'       => (float)$c['nssf_rate'],
            'taxable'         => $r2($c['taxable']),
            'paye'            => $r2($c['paye']),
            'paye_breakdown'  => $c['paye_breakdown'],
            'other_deductions'=> $r2($c['deductions']),
            'net_salary'      => $r2($c['net_salary']),
            'nssf_employer'   => $r2($c['nssf_employer']),
            'employer_cost'   => $r2($c['employer_cost']),
            'allowance_lines' => $c['allowance_lines'],
            'other_lines'     => $c['other_lines'],
            'absence'         => $c['absence'],
        ];
        $tot['basic'] += $c['basic_salary']; $tot['allowances'] += $c['allowances']; $tot['gross'] += $c['gross_salary'];
        $tot['nssf_employee'] += $c['nssf_employee']; $tot['paye'] += $c['paye']; $tot['other'] += $c['deductions'];
        $tot['net'] += $c['net_salary']; $tot['nssf_employer'] += $c['nssf_employer']; $tot['employer_cost'] += $c['employer_cost'];
        foreach ($c['other_lines'] as $l) if (empty($l['absence'])) $otherNames[$l['name']] = true;
    }
    $tot = array_map($r2, $tot);

    // SDL is charged on the period's TOTAL gross (syncStatutoryRemittances): payroll already
    // saved for this period plus this run. Show the period amount and what this run adds.
    $have = $pdo->prepare("SELECT COUNT(*) AS cnt, COALESCE(SUM(gross_salary), 0) AS gross FROM payroll WHERE payroll_period = ? AND payment_status NOT IN ('cancelled','voided')");
    $have->execute([$payroll_period]);
    $h = $have->fetch(PDO::FETCH_ASSOC) ?: ['cnt' => 0, 'gross' => 0];
    $sdlBefore = computeSdl($pdo, (float)$h['gross'], (int)$h['cnt']);
    $sdlAfter  = computeSdl($pdo, (float)$h['gross'] + $tot['gross'], (int)$h['cnt'] + count($rows));
    $sdlRun    = $r2($sdlAfter['amount'] - $sdlBefore['amount']);

    $totals = $tot + [
        'count'            => count($rows),
        'nssf_total'       => $r2($tot['nssf_employee'] + $tot['nssf_employer']),
        'nssf_employer_rate' => (float)$ctx['nssf_employer_rate'],
        'sdl_run'          => $sdlRun,
        'sdl_period'       => $r2($sdlAfter['amount']),
        'sdl_applies'      => (bool)$sdlAfter['applies'],
        'sdl_rate'         => (float)$sdlAfter['rate'],
        'sdl_min'          => (int)$sdlAfter['min_employees'],
        'sdl_staff'        => (int)$sdlAfter['employee_count'],
        'already_in_period'=> (int)$h['cnt'],
        'company_cost'     => $r2($tot['employer_cost'] + $sdlRun),
    ];

    logAudit($pdo, $_SESSION['user_id'], 'preview_payroll', [
        'activity_type' => 'view',
        'entity_type'   => 'payroll',
        'description'   => "User generated a payroll preview for period $payroll_period. Count: " . count($rows) . ' employees.',
    ]);

    echo json_encode([
        'success' => true,
        'period'      => $payroll_period,
        'data'        => $rows,
        'totals'      => $totals,
        'other_label' => count($otherNames) === 1 ? array_key_first($otherNames) : t('Other deductions'),
        'skipped'     => $skipped,
        'count'       => count($rows),
    ]);
} catch (Exception $e) {
    error_log('Preview Payroll Error: ' . $e->getMessage());
    echo json_encode(['success' => false, 'message' => t('An error occurred while generating the preview.')]);
}
