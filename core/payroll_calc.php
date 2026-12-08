<?php
require_once __DIR__ . '/i18n_boot.php'; // t() safety net (see core/i18n_boot.php)
// core/payroll_calc.php
// ONE payroll calculation shared by api/process_payroll.php (what is saved and posted)
// and api/preview_payroll.php (what the Run Payroll preview shows), so the preview can
// never show a figure that processing would not save.
require_once __DIR__ . '/salary_structure.php';     // salary components
require_once __DIR__ . '/attendance_payroll.php';   // attendance-driven mode
require_once __DIR__ . '/leave_balance.php';        // unpaid-leave days
require_once __DIR__ . '/payroll_tax.php';          // NSSF, PAYE, SDL

if (!function_exists('payrollRunContext')) {
    /** Values that are the same for every employee in a run. */
    function payrollRunContext(PDO $pdo): array
    {
        $workDays = (float)($pdo->query("SELECT setting_value FROM payroll_settings WHERE setting_key = 'working_days_per_month'")->fetchColumn() ?: 22);
        return [
            'att_mode'           => attendancePayrollMode($pdo),
            'work_days'          => $workDays > 0 ? $workDays : 22.0,
            'nssf_employer_rate' => nssfEmployerRate($pdo),
        ];
    }
}

if (!function_exists('payrollRunEmployees')) {
    /**
     * The employees a run would pay: active, project-scoped, filtered by the chosen
     * ids or department / employment status — minus anyone who already has a
     * non-voided payroll for the period (those are returned as 'skipped').
     * @return array{employees: array, skipped: array}
     */
    function payrollRunEmployees(PDO $pdo, string $period, array $filters): array
    {
        $scope = function_exists('scopeFilterSqlNullable') ? scopeFilterSqlNullable('project', 'e') : '';
        $sql = "SELECT e.employee_id, e.employee_number, e.first_name, e.last_name, e.basic_salary,
                       e.department_id, e.employment_status, e.payment_method, e.bank_account
                  FROM employees e
                 WHERE e.status = 'active' $scope";
        $params = [];
        $ids = array_values(array_filter(array_map('intval', (array)($filters['employee_ids'] ?? []))));
        if ($ids) {
            $sql .= ' AND e.employee_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')';
            $params = $ids;
        } else {
            if (!empty($filters['department_id'])) { $sql .= ' AND e.department_id = ?'; $params[] = $filters['department_id']; }
            if (!empty($filters['employment_status'])) { $sql .= ' AND e.employment_status = ?'; $params[] = $filters['employment_status']; }
        }
        $sql .= ' ORDER BY e.first_name, e.last_name';
        $st = $pdo->prepare($sql);
        $st->execute($params);
        $all = $st->fetchAll(PDO::FETCH_ASSOC);
        if (!$all) return ['employees' => [], 'skipped' => []];

        $idsAll = array_column($all, 'employee_id');
        $chk = $pdo->prepare('SELECT employee_id FROM payroll WHERE payroll_period = ? AND payment_status != \'voided\' AND employee_id IN ('
            . implode(',', array_fill(0, count($idsAll), '?')) . ')');
        $chk->execute(array_merge([$period], $idsAll));
        $have = array_map('intval', $chk->fetchAll(PDO::FETCH_COLUMN));

        $run = []; $skipped = [];
        foreach ($all as $e) {
            if (in_array((int)$e['employee_id'], $have, true)) $skipped[] = $e; else $run[] = $e;
        }
        return ['employees' => $run, 'skipped' => $skipped];
    }
}

if (!function_exists('payrollComputeEmployee')) {
    /**
     * One employee's payslip for a period.
     * $opts: include_allowances, include_deductions (other deductions only — NSSF and PAYE
     * are statutory and always applied), include_attendance.
     * Returns every figure that is saved to `payroll`, the itemised breakdown saved to
     * payroll items, and named lines for display.
     */
    function payrollComputeEmployee(PDO $pdo, array $employee, string $period, array $opts, array $ctx): array
    {
        $eid   = (int)$employee['employee_id'];
        $basic = (float)($employee['basic_salary'] ?? 0);
        $allowances = 0.0;
        $deductions = 0.0;
        $incAllow = !empty($opts['include_allowances']);
        $incDed   = !empty($opts['include_deductions']);
        $incAtt   = !empty($opts['include_attendance']);
        $attOn    = ($ctx['att_mode'] ?? 'off') === 'on';

        $allowanceLines = [];
        if ($incAllow) {
            $st = $pdo->prepare("SELECT COALESCE(SUM(amount), 0) FROM employee_allowances WHERE employee_id = ? AND status = 'active'");
            $st->execute([$eid]);
            $allowances = (float)$st->fetchColumn();
            if ($allowances > 0) $allowanceLines[] = ['name' => 'Allowances', 'amount' => round($allowances, 2)];
        }

        $attOvertime = 0.0; $attDeduction = 0.0; $absence = null;
        if ($incAtt) {
            if ($attOn) {
                // Basic stays whole; absent/half days and approved unpaid leave are a deduction line.
                $sum = payrollAttendanceSummary($pdo, $eid, $period);
                $perDay = $basic / $ctx['work_days'];
                $unpaid = unpaidLeaveDaysInPeriod($pdo, $eid, $period);
                $attDeduction = round($perDay * ($sum['absent_days'] + 0.5 * $sum['half_days'] + $unpaid), 2);
                $attOvertime  = round($sum['overtime_amount'], 2);
                $absence = ['absent_days' => $sum['absent_days'], 'half_days' => $sum['half_days'], 'unpaid_leave_days' => $unpaid, 'amount' => $attDeduction];
            } else {
                // Legacy: basic paid pro-rata on present/late days out of 22.
                $st = $pdo->prepare("SELECT COUNT(*) FROM attendance WHERE employee_id = ? AND DATE_FORMAT(attendance_date, '%Y-%m') = ? AND status IN ('present', 'late')");
                $st->execute([$eid, $period]);
                $present = (int)$st->fetchColumn();
                if ($present < 22) {
                    $absence = ['present_days' => $present, 'full_basic' => round($basic, 2)];
                    $basic = $basic / 22 * $present;
                }
            }
        }

        // Salary components, when assigned, define allowances and deductions.
        $items = []; $otherLines = [];
        $comp = resolveEmployeeSalaryComponents($pdo, $eid, $basic);
        $useComponents = $comp['has_components'];
        if ($useComponents) {
            $allowances = $comp['allowances'];
            $deductions = $comp['deductions'];
            $items = $comp['items'];
            $allowanceLines = [];
            foreach ($comp['items'] as $it) {
                if ($it['item_type'] === 'deduction') $otherLines[] = ['name' => $it['item_name'], 'amount' => (float)$it['amount']];
                else $allowanceLines[] = ['name' => $it['item_name'], 'amount' => (float)$it['amount']];
            }
        }

        if ($attOn && $incAtt) {
            if ($attOvertime > 0) {
                $allowances += $attOvertime;
                $items[] = ['item_type' => 'allowance', 'item_name' => 'Overtime', 'amount' => $attOvertime, 'tax_applicable' => 0];
                $allowanceLines[] = ['name' => 'Overtime', 'amount' => $attOvertime];
            }
            if ($attDeduction > 0) {
                $deductions += $attDeduction;
                $items[] = ['item_type' => 'deduction', 'item_name' => 'Attendance shortfall (absent / half-day)', 'amount' => $attDeduction, 'tax_applicable' => 0];
                $otherLines[] = ['name' => 'Absence (' . rtrim(rtrim(number_format($absence['absent_days'] + 0.5 * $absence['half_days'] + $absence['unpaid_leave_days'], 1), '0'), '.') . ' days unpaid)', 'amount' => $attDeduction, 'absence' => true];
            }
        }

        $gross = $basic + $allowances;

        // Employees without components: the employee's own deduction list (Welfare, …).
        // Added on top of any attendance shortfall (it used to overwrite it).
        if ($incDed && !$useComponents) {
            $st = $pdo->prepare("SELECT deduction_type, amount FROM employee_deductions WHERE employee_id = ? AND status = 'active' ORDER BY deduction_id");
            $st->execute([$eid]);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $d) {
                $deductions += (float)$d['amount'];
                $otherLines[] = ['name' => trim((string)$d['deduction_type']) !== '' ? (string)$d['deduction_type'] : t('Deduction'), 'amount' => (float)$d['amount']];
            }
        }

        // Statutory — always, as of the payroll period.
        $stat = computeEmployeeStatutory($pdo, $gross, $period . '-01');
        $nssfEmployee = $stat['nssf_employee'];
        $paye         = $stat['paye'];
        $nssfEmployer = round($gross * (float)$ctx['nssf_employer_rate'] / 100, 2);
        if ($nssfEmployee > 0) $items[] = ['item_type' => 'deduction',     'item_name' => 'NSSF (employee)', 'amount' => $nssfEmployee, 'tax_applicable' => 0];
        if ($nssfEmployer > 0) $items[] = ['item_type' => 'employer_cost', 'item_name' => 'NSSF (employer)', 'amount' => $nssfEmployer, 'tax_applicable' => 0];
        if ($paye > 0)         $items[] = ['item_type' => 'deduction',     'item_name' => 'PAYE',            'amount' => $paye,         'tax_applicable' => 0];

        $totalDeductions = $deductions + $nssfEmployee + $paye;
        $net = $gross - $totalDeductions;

        return [
            'basic_salary'     => $basic,
            'allowances'       => $allowances,
            'deductions'       => $deductions,          // other (non-statutory) deductions — saved as payroll.deductions
            'gross_salary'     => $gross,
            'nssf_employee'    => $nssfEmployee,
            'nssf_rate'        => $stat['nssf_rate'],
            'taxable'          => $stat['taxable'],
            'paye'             => $paye,
            'paye_breakdown'   => $stat['paye_breakdown'],
            'nssf_employer'    => $nssfEmployer,
            'total_deductions' => $totalDeductions,
            'net_salary'       => $net,
            'employer_cost'    => $gross + $nssfEmployer,
            'items'            => $items,               // saved to payroll items
            'allowance_lines'  => $allowanceLines,
            'other_lines'      => $otherLines,
            'absence'          => $absence,
        ];
    }
}
