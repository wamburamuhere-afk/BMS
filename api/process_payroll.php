<?php
require_once __DIR__ . '/../roots.php';
require_once __DIR__ . '/../core/salary_structure.php';     // Plan H1 — component expansion
require_once __DIR__ . '/../core/attendance_payroll.php';   // Plan H2 — attendance-driven payroll
require_once __DIR__ . '/../core/leave_balance.php';        // Plan H3 — unpaid-leave deduction
require_once __DIR__ . '/../core/payroll_tax.php';          // Statutory engine — PAYE (on gross−NSSF), NSSF, SDL
require_once __DIR__ . '/../core/payroll_calc.php';         // ONE calculation shared with the Run Payroll preview
require_once __DIR__ . '/../core/payment_source.php';       // Accrual + SDL posting helpers

header('Content-Type: application/json');

// Check if user is logged in
if (!isset($_SESSION['user_id'])) {
    echo json_encode(['success' => false, 'message' => t('Unauthorized access')]);
    exit();
}

// DEBUG: Log session data
error_log("Process Payroll - Session Data: " . print_r($_SESSION, true));
error_log("Process Payroll - user_role: " . ($_SESSION['user_role'] ?? 'NOT SET'));

// Check permissions — role_permissions is the single source of truth; a
// hard-coded role-name list here would let a revoked role keep processing
// payroll regardless of what user_roles.php says.
$can_process_payroll = canCreate('payroll');

// DEBUG: Log permission check result
error_log("Process Payroll - Can process: " . ($can_process_payroll ? 'YES' : 'NO'));

if (!$can_process_payroll) {
    echo json_encode(['success' => false, 'message' => t('You do not have permission to process payroll.')]);
    exit();
}

try {
    // Get form data
    // Get form data - Robust fallback for both payroll_period and period names
    $payroll_period = trim($_POST['payroll_period'] ?? $_POST['period'] ?? '');
    $payroll_date = $_POST['payroll_date'] ?? date('Y-m-d');
    $department_id = $_POST['department_id'] ?? null;
    $employment_status = $_POST['employment_status'] ?? '';
    $include_allowances = isset($_POST['include_allowances']);
    $include_deductions = isset($_POST['include_deductions']);
    $include_attendance = isset($_POST['include_attendance']);
    $auto_approve = isset($_POST['auto_approve']);
    $notes = $_POST['notes'] ?? '';

    // DB Hardening: Ensure columns and ENUM values exist to prevent processing crashes
    try {
        $pdo->exec("ALTER TABLE payroll MODIFY COLUMN payment_status ENUM('pending','paid','cancelled','approved','processing','rejected','unprocessed','partial','voided') DEFAULT 'pending'");
        $pdo->exec("ALTER TABLE payroll MODIFY COLUMN status ENUM('pending','paid','cancelled','approved','processing','rejected','unprocessed','partial','voided') DEFAULT 'pending'");

        // Ensure consistency columns exist
        $cols = [
            'payroll_number'       => "VARCHAR(50) AFTER payroll_id",
            'gross_salary'         => "DECIMAL(15,2) DEFAULT 0.00 AFTER tax_amount",
            'nssf_employee'        => "DECIMAL(15,2) DEFAULT 0.00 AFTER tax_amount",
            'nssf_employer'        => "DECIMAL(15,2) DEFAULT 0.00 AFTER nssf_employee",
            'month'                => "INT(2) AFTER net_salary",
            'year'                 => "INT(4) AFTER month",
            'payment_method'       => "VARCHAR(50) DEFAULT 'bank' AFTER status",
            'notes'                => "TEXT AFTER payment_method",
            'created_by'           => "INT AFTER notes",
            'updated_at'           => "TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP AFTER created_at",
            'voided_by'            => "INT NULL DEFAULT NULL",
            'voided_at'            => "DATETIME NULL DEFAULT NULL",
            'void_reason'          => "TEXT NULL DEFAULT NULL",
        ];
        foreach ($cols as $col => $def) {
            try { $pdo->exec("ALTER TABLE payroll ADD COLUMN $col $def"); } catch(Exception $e) {}
        }
    } catch (Exception $e) { /* Ignore schema update errors if already set */ }

    // Pre-calculate month and year for efficiency
    $dt = strtotime($payroll_period . '-01');
    $month = (int)date('n', $dt);
    $year = (int)date('Y', $dt);

    // Validate required fields
    if (empty($payroll_period)) {
        throw new Exception(t('Payroll period is required'));
    }

    if (empty($payroll_date)) {
        throw new Exception(t('Payroll date is required'));
    }

    // Check if we are processing specific employees
    $specific_employee_ids = [];
    if (isset($_POST['employee_ids'])) {
        $specific_employee_ids = json_decode($_POST['employee_ids'], true);
        // Validate array
        if (!is_array($specific_employee_ids)) {
             $specific_employee_ids = []; // Fallback or throw error
        }
    }

    // Employees for this run — the same selection the preview shows (core/payroll_calc.php).
    // Anyone who already has a non-voided payroll for the period is left out (no duplicates).
    $selection = payrollRunEmployees($pdo, $payroll_period, [
        'employee_ids'      => $specific_employee_ids,
        'department_id'     => $department_id,
        'employment_status' => $employment_status,
    ]);
    $employees = $selection['employees'];
    if (!$employees && !$selection['skipped']) {
        throw new Exception(t('No employees found matching the criteria'));
    }
    if (!$employees) {
        throw new Exception(t('All selected employees already have payroll records for this period.'));
    }

    $pdo->beginTransaction();

    $total_processed = 0;
    $successful = 0;
    $failed = 0;
    $total_amount = 0;
    $errors = [];

    // Values that are the same for every employee, resolved once for the whole run.
    $calc_ctx  = payrollRunContext($pdo);
    $calc_opts = ['include_allowances' => $include_allowances, 'include_deductions' => $include_deductions, 'include_attendance' => $include_attendance];

    foreach ($employees as $employee) {
        try {
            $total_processed++;

            // The one shared calculation (also used by the Run Payroll preview).
            $calc = payrollComputeEmployee($pdo, $employee, $payroll_period, $calc_opts, $calc_ctx);
            $basic_salary  = $calc['basic_salary'];
            $allowances    = $calc['allowances'];
            $deductions    = $calc['deductions'];
            $gross_salary  = $calc['gross_salary'];
            $tax_amount    = $calc['paye'];
            $nssf_employee = $calc['nssf_employee'];
            $nssf_employer = $calc['nssf_employer'];
            $net_salary    = $calc['net_salary'];
            $payroll_items_breakdown = $calc['items'];

            // Generate payroll number
            $payroll_number = 'PAY-' . date('Ym', strtotime($payroll_period . '-01')) . '-' . str_pad($employee['employee_id'], 4, '0', STR_PAD_LEFT);

            // Determine initial status
            $payment_status = $auto_approve ? 'approved' : 'pending';

            // Insert payroll record with full required column set
            $insert_stmt = $pdo->prepare("
                INSERT INTO payroll (
                    payroll_number, employee_id, payroll_period, payroll_date,
                    basic_salary, allowances, deductions, gross_salary,
                    tax_amount, nssf_employee, nssf_employer, net_salary, month, year,
                    payment_status, status, payment_method, notes,
                    created_by, created_at
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
            ");

            $insert_stmt->execute([
                $payroll_number,
                $employee['employee_id'],
                $payroll_period,
                $payroll_date,
                $basic_salary,
                $allowances,
                $deductions,
                $gross_salary,
                $tax_amount,
                $nssf_employee,
                $nssf_employer,
                $net_salary,
                $month,
                $year,
                $payment_status,
                $payment_status,
                $employee['payment_method'] ?? 'bank',
                $notes,
                $_SESSION['user_id']
            ]);

            // Plan H1 — persist the itemised breakdown (idempotent; empty for legacy
            // employees, which keeps the lump display on the payslip unchanged).
            $payroll_id = (int)$pdo->lastInsertId();
            writePayrollItems($pdo, $payroll_id, $payroll_items_breakdown);

            // Accrual model: if this row is auto-approved here, book the liabilities now
            // (Dr Salaries Expense / Cr PAYE + NSSF + Salaries Payable) — recognised
            // regardless of whether the employee is paid yet.
            if ($payment_status === 'approved') {
                $accrualTxn = null;
                try { $accrualTxn = ensurePayrollAccrued($pdo, $payroll_id, (int)$_SESSION['user_id']); }
                catch (Throwable $e) { error_log('payroll accrual: ' . $e->getMessage()); }
                if (!$accrualTxn) {
                    $errors[] = strtr(t('Employee {0} {1}: GL accrual not posted — verify Salaries Expense, PAYE Payable, NSSF Payable and Salaries Payable account mapping in System Settings.'), ['{0}' => $employee['first_name'], '{1}' => $employee['last_name']]);
                }
            }

            $successful++;
            $total_amount += $net_salary;

        } catch (Exception $e) {
            $failed++;
            $errors[] = "Employee {$employee['first_name']} {$employee['last_name']}: " . $e->getMessage();
        }
    }

    // Refresh the statutory remittance schedule + the period's SDL accrual
    // (Dr SDL Expense / Cr SDL Payable). Wrapped so it can never break processing.
    try {
        $remSync = syncStatutoryRemittances($pdo, $payroll_period, (int)$_SESSION['user_id']);
        postSdlAccrual($pdo, $payroll_period, (float)($remSync['amounts']['sdl'] ?? 0), (int)$_SESSION['user_id']);
    } catch (Throwable $e) { error_log('statutory sync/accrual: ' . $e->getMessage()); }

    $pdo->commit();

    $summary = [
        'total_processed' => $total_processed,
        'successful' => $successful,
        'failed' => $failed,
        'total_amount' => number_format($total_amount, 2),
        'errors' => $errors
    ];

    $message = strtr(t('Payroll processed successfully. {0} out of {1} employees processed.'), ['{0}' => $successful, '{1}' => $total_processed]);
    if ($failed > 0) {
        $message .= " $failed failed.";
    }

    // Log successful processing
    logAudit($pdo, $_SESSION['user_id'], 'process_payroll', [
        'activity_type' => 'create',
        'entity_type' => 'payroll',
        'description' => "Processed payroll for $successful employees for period $payroll_period. Total Amount: " . number_format($total_amount, 2)
    ]);

    echo json_encode([
        'success' => $successful > 0,
        'message' => $successful > 0 ? $message : ($failed > 0 ? "Processing failed for all selected employees. " . implode(", ", $errors) : t("No employees were processed.")),
        'summary' => $summary
    ]);

} catch (Exception $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    // Log failed processing
    logAudit($pdo, $_SESSION['user_id'], 'process_payroll_failed', [
        'activity_type' => 'create',
        'entity_type' => 'payroll',
        'description' => "Payroll processing failed: " . $e->getMessage()
    ]);

    echo json_encode([
        'success' => false,
        'message' => $e->getMessage()
    ]);
}
?>
