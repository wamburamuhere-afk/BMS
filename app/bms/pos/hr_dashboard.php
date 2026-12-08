<?php
// app/bms/pos/hr_dashboard.php
// HR Overview (layout "Option A", chosen 2026-12-01). Every number is a real query on
// the table that owns it (project-scoped) and every number/button opens the page that
// owns it WITH that page's filters, so the list you land on has exactly the rows counted
// here. Money comes from the one ledger (posted journal entries), never from payroll rows.
// Standards: .claude/ui-constants.md, .claude/reporting-source.md.
require_once __DIR__ . '/../../../roots.php';
require_once __DIR__ . '/../../../core/project_scope.php';

autoEnforcePermission('hr_dashboard');
includeHeader();
global $pdo;

$emp_scope = scopeFilterSqlNullable('project', 'e');
$je_scope  = scopeFilterSqlNullable('project', 'je');
$year      = (int)date('Y');
$today     = date('Y-m-d');
$yesterday = date('Y-m-d', strtotime('-1 day'));
$yearFrom  = "$year-01-01";
$yearTo    = "$year-12-31";
$monthsSoFar = (int)date('n');

$q    = fn(string $sql, array $p = []) => (function () use ($pdo, $sql, $p) { $s = $pdo->prepare($sql); $s->execute($p); return $s; })();
$one  = fn(string $sql, array $p = []) => $q($sql, $p)->fetchColumn();
$rows = fn(string $sql, array $p = []) => $q($sql, $p)->fetchAll(PDO::FETCH_ASSOC);
$h    = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$name = fn(array $r) => caseFormat(trim(($r['first_name'] ?? '') . ' ' . ($r['last_name'] ?? '')));
$initials = function (array $r): string {
    $i = mb_strtoupper(mb_substr(trim((string)($r['first_name'] ?? '')), 0, 1) . mb_substr(trim((string)($r['last_name'] ?? '')), 0, 1));
    return $i !== '' ? $i : '?';
};
$url   = fn(string $key, array $p = []) => getUrl($key) . ($p ? '?' . http_build_query($p) : '');
$can   = fn(string $key) => isset($GLOBALS['routes'][$key]) && canView($key);
$money = fn(float $v) => trim(bmsCurrencySymbol()) . ' ' . number_format($v, 0);
$canEditEmp = isAdmin() || canEdit('employees');
$empUrl  = fn($id) => $url('employee_details', ['id' => (int)$id]);
// Probation decisions are made in the employee's edit form (employment status + probation end date).
$empEdit = fn($id) => $canEditEmp ? $url('employees', ['edit_id' => (int)$id]) : $url('employee_details', ['id' => (int)$id]);

// ── Staff ─────────────────────────────────────────────────────────────
$kpi_active = (int)$one("SELECT COUNT(*) FROM employees e WHERE e.status = 'active' $emp_scope");
$type_mix = ['active' => 0, 'contract' => 0, 'probation' => 0];
foreach ($rows("SELECT e.employment_status AS k, COUNT(*) AS n FROM employees e WHERE e.status = 'active' $emp_scope GROUP BY e.employment_status") as $r) {
    if (isset($type_mix[$r['k']])) $type_mix[$r['k']] = (int)$r['n'];
}
$type_labels = ['active' => 'Permanent', 'contract' => 'Contract', 'probation' => 'Probation'];
$kpi_joined = (int)$one("SELECT COUNT(*) FROM employees e WHERE e.status = 'active' AND YEAR(e.hire_date) = $year $emp_scope");
$kpi_left = ['termination' => 0, 'resignation' => 0];
foreach ($rows("
    SELECT ele.event_type AS t, COUNT(*) AS n FROM employee_lifecycle_events ele JOIN employees e ON e.employee_id = ele.employee_id
    WHERE ele.event_type IN ('termination', 'resignation') AND ele.status = 'approved' AND ele.event_date BETWEEN ? AND ? $emp_scope
    GROUP BY ele.event_type
", [$yearFrom, $yearTo]) as $r) {
    $kpi_left[$r['t']] = (int)$r['n'];
}

// ── Salary cost from the ledger ──────────────────────────────────────
// Salary cost = Wages & Salaries + NSSF employer expense booked by payroll accruals.
// A payroll_void counts only while its original accrual is still posted: deleting a
// payroll today marks the original 'reversed' AND posts the void, so counting both
// would subtract it twice.
$salExpAccounts = array_values(array_filter([
    (int)getSetting('default_salaries_expense_account_id', 0),
    (int)getSetting('default_nssf_employer_expense_account_id', 0),
]));
$salPayAccount = (int)getSetting('default_salaries_payable_account_id', 0);
$payroll_ready = !empty($salExpAccounts);
$cost_by_month = array_fill(1, 12, 0.0);
$kpi_paid = 0.0; $kpi_owed = 0.0;
if ($payroll_ready) {
    $in = implode(',', array_map('intval', $salExpAccounts));
    foreach ($rows("
        SELECT MONTH(je.entry_date) AS m, SUM(CASE WHEN jei.type = 'debit' THEN jei.amount ELSE -jei.amount END) AS amt
        FROM journal_entry_items jei
        JOIN journal_entries je ON je.entry_id = jei.entry_id AND je.status = 'posted'
        WHERE jei.account_id IN ($in) AND je.entry_date BETWEEN ? AND ?
          AND (je.entity_type = 'payroll_accrual'
               OR (je.entity_type = 'payroll_void' AND EXISTS (
                   SELECT 1 FROM journal_entries o WHERE o.entity_type = 'payroll_accrual' AND o.entity_id = je.entity_id AND o.status = 'posted')))
          $je_scope
        GROUP BY MONTH(je.entry_date)
    ", [$yearFrom, $yearTo]) as $r) {
        $cost_by_month[(int)$r['m']] = round((float)$r['amt'], 2);
    }
    // Paid to staff this year = the bank side of posted payroll payments.
    $kpi_paid = (float)$one("
        SELECT COALESCE(SUM(jei.amount), 0) FROM journal_entry_items jei
        JOIN journal_entries je ON je.entry_id = jei.entry_id AND je.status = 'posted'
        WHERE je.entity_type = 'payroll_payment' AND jei.type = 'credit' AND je.entry_date BETWEEN ? AND ? $je_scope
    ", [$yearFrom, $yearTo]);
    if ($salPayAccount) {
        // Net wages still owed to staff: accrued (Cr Salaries Payable) minus paid (Dr), up to today.
        $kpi_owed = (float)$one("
            SELECT COALESCE(SUM(CASE WHEN je.entity_type = 'payroll_accrual' AND jei.type = 'credit' THEN jei.amount
                                     WHEN je.entity_type = 'payroll_payment' AND jei.type = 'debit'  THEN -jei.amount ELSE 0 END), 0)
            FROM journal_entry_items jei
            JOIN journal_entries je ON je.entry_id = jei.entry_id AND je.status = 'posted'
            WHERE jei.account_id = ? AND je.entry_date <= ? $je_scope
        ", [$salPayAccount, $today]);
    }
}
$kpi_cost = array_sum($cost_by_month);
$cost_month_avg = $monthsSoFar ? $kpi_cost / $monthsSoFar : 0;
$cost_per_emp_month = $kpi_active ? $cost_month_avg / $kpi_active : 0;
$no_payroll_months = [];
for ($m = 1; $m < $monthsSoFar; $m++) if (abs($cost_by_month[$m]) < 0.005) $no_payroll_months[] = $m;

// ── Today ─────────────────────────────────────────────────────────────
$kpi_on_leave = (int)$one("
    SELECT COUNT(DISTINCT l.employee_id) FROM leaves l JOIN employees e ON e.employee_id = l.employee_id
    WHERE l.status = 'approved' AND ? BETWEEN l.start_date AND l.end_date $emp_scope
", [$today]);
$attendance_today = ['present' => 0, 'late' => 0, 'absent' => 0, 'half_day' => 0];
foreach ($rows("
    SELECT a.status, COUNT(*) AS n FROM attendance a JOIN employees e ON e.employee_id = a.employee_id
    WHERE a.attendance_date = ? $emp_scope GROUP BY a.status
", [$today]) as $r) {
    if (isset($attendance_today[$r['status']])) $attendance_today[$r['status']] = (int)$r['n'];
}
$attendance_marked = array_sum($attendance_today);

// ── Decisions ─────────────────────────────────────────────────────────
$overdue_probation = $rows("
    SELECT e.employee_id, e.first_name, e.last_name, e.probation_end_date, DATEDIFF(CURDATE(), e.probation_end_date) AS days_late
    FROM employees e
    WHERE e.status = 'active' AND e.employment_status = 'probation'
      AND e.probation_end_date > '1900-01-01' AND e.probation_end_date < CURDATE() $emp_scope
    ORDER BY e.probation_end_date ASC
");
$probation_no_date = $rows("
    SELECT e.employee_id, e.first_name, e.last_name FROM employees e
    WHERE e.status = 'active' AND e.employment_status = 'probation'
      AND (e.probation_end_date IS NULL OR e.probation_end_date <= '1900-01-01') $emp_scope
    ORDER BY e.first_name, e.last_name
");
$ending_probation = $rows("
    SELECT e.employee_id, e.first_name, e.last_name, e.probation_end_date, DATEDIFF(e.probation_end_date, CURDATE()) AS days_left
    FROM employees e
    WHERE e.status = 'active' AND e.employment_status = 'probation'
      AND e.probation_end_date >= CURDATE() AND DATEDIFF(e.probation_end_date, CURDATE()) <= 30 $emp_scope
    ORDER BY e.probation_end_date ASC
");
$pending_leaves = $rows("
    SELECT l.leave_id, l.start_date, l.end_date, e.employee_id, e.first_name, e.last_name
    FROM leaves l JOIN employees e ON e.employee_id = l.employee_id
    WHERE l.status = 'pending' $emp_scope
    ORDER BY l.start_date ASC, l.leave_id ASC
");
$leaves_started = array_values(array_filter($pending_leaves, fn($r) => $r['start_date'] < $today));
$leaves_upcoming = array_values(array_filter($pending_leaves, fn($r) => $r['start_date'] >= $today));
$expiring_contracts = $rows("
    SELECT ec.contract_id, ec.end_date, ec.contract_type, e.employee_id, e.first_name, e.last_name, DATEDIFF(ec.end_date, CURDATE()) AS days_left
    FROM employee_contracts ec JOIN employees e ON e.employee_id = ec.employee_id
    WHERE ec.status = 'active' AND ec.end_date IS NOT NULL AND ec.end_date >= CURDATE()
      AND DATEDIFF(ec.end_date, CURDATE()) <= 60 $emp_scope
    ORDER BY ec.end_date ASC
");
$pending_actions = $rows("
    SELECT ele.event_id, ele.event_type, ele.event_date, ele.title, e.employee_id, e.first_name, e.last_name
    FROM employee_lifecycle_events ele JOIN employees e ON e.employee_id = ele.employee_id
    WHERE ele.status = 'pending' $emp_scope
    ORDER BY ele.event_date ASC, ele.event_id ASC
");

// Links that open exactly these lists (each target page reads these filters).
$leavePendingAll = $pending_leaves
    ? $url('leaves', ['status' => 'pending', 'start_date' => $pending_leaves[0]['start_date'], 'end_date' => end($pending_leaves)['start_date']])
    : $url('leaves', ['status' => 'pending']);
$leaveStartedUrl = $leaves_started
    ? $url('leaves', ['status' => 'pending', 'start_date' => $leaves_started[0]['start_date'], 'end_date' => $yesterday])
    : $leavePendingAll;
$leaveUpcomingUrl = $leaves_upcoming
    ? $url('leaves', ['status' => 'pending', 'start_date' => $today, 'end_date' => end($leaves_upcoming)['start_date']])
    : $leavePendingAll;
$onLeaveUrl   = $url('leaves', ['status' => 'approved', 'on_date' => $today]);
$contractsUrl = $url('employee_contracts', ['status' => 'active', 'expiring' => 60]);
$actionsPendingUrl = $url('hr_actions', ['status' => 'pending']);

$action_single = ['promotion' => 'Promotion', 'demotion' => 'Demotion', 'transfer' => 'Transfer', 'award' => 'Award', 'warning' => 'Warning',
    'complaint' => 'Complaint', 'resignation' => 'Resignation', 'termination' => 'Termination', 'leadership' => 'Department leadership'];

$decisions = [];
foreach ($overdue_probation as $r) {
    $decisions[] = ['rank' => 0, 'sort' => -(int)$r['days_late'], 'who' => $r, 'url' => $empEdit($r['employee_id']), 'btn' => 'Decide',
        'text' => strtr(t('Probation ended {0} · {1} days without a decision'), ['{0}' => (date('d M Y',strtotime($r['probation_end_date']))), '{1}' => (int)$r['days_late']]), 'late' => true];
}
foreach ($probation_no_date as $r) {
    $decisions[] = ['rank' => 1, 'sort' => 0, 'who' => $r, 'url' => $empEdit($r['employee_id']), 'btn' => 'Set date',
        'text' => t('On probation with no end date'), 'late' => true];
}
foreach ($leaves_started as $r) {
    $waited = (int)((strtotime($today) - strtotime($r['start_date'])) / 86400);
    $decisions[] = ['rank' => 2, 'sort' => strtotime($r['start_date']), 'who' => $r, 'url' => $url('leave_details', ['id' => (int)$r['leave_id']]), 'btn' => 'Review',
        'text' => strtr(t('Leave {0} → {1} · start date passed {2} days ago'), ['{0}' => (date('d M Y',strtotime($r['start_date']))), '{1}' => (date('d M Y',strtotime($r['end_date']))), '{2}' => $waited]), 'late' => true];
}
foreach ($leaves_upcoming as $r) {
    $inDays = (int)((strtotime($r['start_date']) - strtotime($today)) / 86400);
    $decisions[] = ['rank' => 3, 'sort' => strtotime($r['start_date']), 'who' => $r, 'url' => $url('leave_details', ['id' => (int)$r['leave_id']]), 'btn' => 'Review',
        'text' => 'Leave ' . date('d M Y', strtotime($r['start_date'])) . ' → ' . date('d M Y', strtotime($r['end_date'])) . ' · starts ' . ($inDays === 0 ? 'today' : "in $inDays days"), 'late' => false];
}
foreach ($pending_actions as $r) {
    $decisions[] = ['rank' => 3, 'sort' => strtotime($r['event_date']), 'who' => $r, 'url' => $actionsPendingUrl, 'btn' => 'Approve',
        'text' => strtr(t('{0} waiting approval{1}'), ['{0}' => (($action_single[$r['event_type']]??caseFormat($r['event_type']))), '{1}' => ((trim((string)$r['title'])!==''?' · '.$r['title']:''))]), 'late' => false];
}
foreach ($ending_probation as $r) {
    $decisions[] = ['rank' => 4, 'sort' => (int)$r['days_left'], 'who' => $r, 'url' => $empEdit($r['employee_id']), 'btn' => 'Decide',
        'text' => strtr(t('Probation ends {0} · in {1} days'), ['{0}' => (date('d M Y',strtotime($r['probation_end_date']))), '{1}' => (int)$r['days_left']]), 'late' => false];
}
foreach ($expiring_contracts as $r) {
    $decisions[] = ['rank' => 4, 'sort' => (int)$r['days_left'], 'who' => $r, 'url' => $contractsUrl, 'btn' => 'Renew',
        'text' => strtr(t('{0} contract ends {1} · in {2} days'), ['{0}' => (caseFormat($r['contract_type'],'Contract')), '{1}' => (date('d M Y',strtotime($r['end_date']))), '{2}' => (int)$r['days_left']]), 'late' => false];
}
usort($decisions, fn($a, $b) => [$a['rank'], $a['sort']] <=> [$b['rank'], $b['sort']]);
$kpi_overdue = count($overdue_probation) + count($probation_no_date) + count($leaves_started);

// ── HR actions this year ──────────────────────────────────────────────
$action_plural = ['promotion' => 'Promotions', 'demotion' => 'Demotions', 'transfer' => 'Transfers', 'award' => 'Awards', 'warning' => 'Warnings',
    'complaint' => 'Complaints', 'resignation' => 'Resignations', 'termination' => 'Terminations', 'leadership' => 'Leadership'];
$action_counts = array_fill_keys(array_keys($action_plural), 0);
foreach ($rows("
    SELECT ele.event_type AS t, COUNT(*) AS n FROM employee_lifecycle_events ele JOIN employees e ON e.employee_id = ele.employee_id
    WHERE ele.status = 'approved' AND ele.event_date BETWEEN ? AND ? $emp_scope GROUP BY ele.event_type
", [$yearFrom, $yearTo]) as $r) {
    if (isset($action_counts[$r['t']])) $action_counts[$r['t']] = (int)$r['n'];
}
$unack = ['warning' => 0, 'complaint' => 0];
foreach ($rows("
    SELECT ele.event_type AS t, COUNT(*) AS n FROM employee_lifecycle_events ele JOIN employees e ON e.employee_id = ele.employee_id
    WHERE ele.status = 'approved' AND ele.event_type IN ('warning', 'complaint') AND ele.acknowledged_at IS NULL $emp_scope GROUP BY ele.event_type
") as $r) {
    $unack[$r['t']] = (int)$r['n'];
}

// ── Departments (all active departments with staff) + staff with none ─
$dept_headcount = $rows("
    SELECT dp.department_id, dp.department_name, COUNT(e.employee_id) AS n
    FROM departments dp
    JOIN employees e ON e.department_id = dp.department_id AND e.status = 'active' $emp_scope
    WHERE dp.status = 'active'
    GROUP BY dp.department_id, dp.department_name
    ORDER BY n DESC, dp.department_name
");
$no_department = (int)$one("
    SELECT COUNT(*) FROM employees e
    WHERE e.status = 'active' AND (e.department_id IS NULL OR e.department_id NOT IN (SELECT department_id FROM departments WHERE status = 'active')) $emp_scope
");
$deptMax = max(array_merge(array_map(fn($d) => (int)$d['n'], $dept_headcount), [$no_department, 1]));

// ── Headcount by month (current month = live Active count) ────────────
$evp_labels = []; $evp_headcount = []; $evp_cost = []; $evp_period = [];
for ($m = 1; $m <= $monthsSoFar; $m++) {
    if ($m === $monthsSoFar) {
        $hc = $kpi_active;
    } else {
        $asOf = date('Y-m-t', strtotime("$year-$m-01"));
        $hires = (int)$one("SELECT COUNT(*) FROM employees e WHERE e.hire_date <= ? $emp_scope", [$asOf]);
        $exits = (int)$one("
            SELECT COUNT(*) FROM employee_lifecycle_events ele JOIN employees e ON e.employee_id = ele.employee_id
            WHERE ele.event_type IN ('termination', 'resignation') AND ele.status = 'approved' AND ele.event_date <= ? $emp_scope
        ", [$asOf]);
        $hc = max(0, $hires - $exits);
    }
    $evp_labels[]    = date('M', strtotime("$year-$m-01"));
    $evp_headcount[] = $hc;
    $evp_cost[]      = round($cost_by_month[$m], 2);
    $evp_period[]    = sprintf('%04d-%02d', $year, $m);
}
$inactive_no_exit = (int)$one("
    SELECT COUNT(*) FROM employees e
    WHERE e.status != 'active' $emp_scope
      AND NOT EXISTS (SELECT 1 FROM employee_lifecycle_events x
                      WHERE x.employee_id = e.employee_id AND x.status = 'approved' AND x.event_type IN ('termination', 'resignation'))
");

// ── Coming up ─────────────────────────────────────────────────────────
$birthdays = [];
foreach ($rows("SELECT e.employee_id, e.first_name, e.last_name, e.date_of_birth FROM employees e WHERE e.status = 'active' AND e.date_of_birth > '1900-01-01' $emp_scope") as $r) {
    $dob = strtotime($r['date_of_birth']);
    $next = null;
    foreach ([$year, $year + 1] as $y) {
        $md = date('m-d', $dob) === '02-29' && !checkdate(2, 29, $y) ? '02-28' : date('m-d', $dob);
        $t = strtotime("$y-$md");
        if ($t >= strtotime($today)) { $next = $t; break; }
    }
    $days = (int)round(($next - strtotime($today)) / 86400);
    if ($days <= 30) $birthdays[] = $r + ['next' => $next, 'days' => $days];
}
usort($birthdays, fn($a, $b) => $a['days'] <=> $b['days']);
$anniversaries = $rows("
    SELECT e.employee_id, e.first_name, e.last_name, e.hire_date, ($year - YEAR(e.hire_date)) AS years
    FROM employees e
    WHERE e.status = 'active' AND e.hire_date > '1900-01-01' AND MONTH(e.hire_date) = MONTH(CURDATE()) AND YEAR(e.hire_date) < $year $emp_scope
    ORDER BY DAY(e.hire_date)
");
// Recruitment — the same rules as api/get_openings.php's stats and api/get_candidates.php.
$rec_open = (int)$one("SELECT COUNT(*) FROM job_openings WHERE status = 'open'");
$rec_candidates = (int)$one("SELECT COUNT(*) FROM candidates WHERE status = 'active'");
$rec_interview = (int)$one("SELECT COUNT(*) FROM candidates WHERE status = 'active' AND stage = 'interview'");

// ── Quick actions (only what this user can do) ────────────────────────
$canRecordAction = isset($GLOBALS['routes']['hr_actions']) && canCreate('employee_lifecycle');
$canRunPayroll   = isset($GLOBALS['routes']['payroll']) && (isAdmin() || canEdit('payroll'));
$canPostJob      = isset($GLOBALS['routes']['recruitment']) && canCreate('recruitment');

$ico = [
    'people' => '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="9" cy="8" r="4"/><path d="M2 21c0-4 3-7 7-7s7 3 7 7"/></svg>',
    'cash'   => '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><rect x="2" y="6" width="20" height="12" rx="2"/><circle cx="12" cy="12" r="3"/></svg>',
    'alert'  => '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 7v6M12 16v1"/></svg>',
    'cal'    => '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2"/><path d="M3 10h18M8 3v4M16 3v4"/></svg>',
    'clock'  => '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg>',
    'plus'   => '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg>',
];
?>
<style>
.hrd { font-size: 14px; color: #212529; }
.hrd * { box-sizing: border-box; }
.hrd .c { background: #fff; border: 1px solid #e3e8f0; border-radius: 14px; padding: 18px; }
.hrd .row2 { display: flex; flex-wrap: wrap; gap: 16px; margin-bottom: 16px; }
.hrd .h { font-size: 16px; font-weight: 700; margin: 0; }
.hrd .hd { display: flex; justify-content: space-between; align-items: center; gap: 8px; flex-wrap: wrap; }
.hrd .mut { color: #5c636a; }
.hrd .sm { font-size: 12px; }
.hrd a { text-decoration: none; }
.hrd .ic { width: 38px; height: 38px; border-radius: 10px; background: #e7f0ff; color: #0d6efd; display: inline-flex; align-items: center; justify-content: center; flex: 0 0 auto; }
.hrd .ic.r { background: #fde2e4; color: #b02a37; }
.hrd .ic.w { background: rgba(255,255,255,.2); color: #fff; }
.hrd .stat { flex: 1 1 210px; min-width: 0; background: #fff; border: 1px solid #e3e8f0; border-radius: 14px; padding: 16px; display: flex; flex-direction: column; gap: 10px; color: #212529; }
.hrd .stat.blue { background: #0d6efd; border-color: #0d6efd; color: #fff; }
.hrd .stat.blue a { color: #fff; }
.hrd .stat .lab { display: flex; align-items: center; gap: 10px; font-weight: 600; color: inherit; }
.hrd .stat .n { font-size: 28px; font-weight: 700; line-height: 1.1; color: inherit; overflow-wrap: anywhere; }
.hrd .stat .n.money { font-size: 22px; }
.hrd .stat .ft { display: flex; flex-wrap: wrap; gap: 4px 10px; font-size: 12px; }
.hrd .stat:not(.blue) .ft a { font-weight: 600; }
.hrd .stat .n:hover, .hrd .stat .lab:hover { text-decoration: underline; }
.hrd .pill { display: inline-block; padding: 3px 9px; border-radius: 999px; font-size: 12px; font-weight: 600; white-space: nowrap; }
.hrd .pill.red { background: #dc3545; color: #fff; }
.hrd .pill.lt { background: #e7f0ff; color: #084298; }
.hrd .btn2 { display: inline-flex; align-items: center; gap: 6px; min-height: 40px; padding: 0 14px; border-radius: 8px; font-weight: 600; font-size: 14px; border: 1px solid #b6ccfe; color: #0d6efd; background: #fff; white-space: nowrap; }
.hrd .btn2:hover { background: #f4f8ff; }
.hrd .btn2.pr { background: #0d6efd; border-color: #0d6efd; color: #fff; }
.hrd .btn2.pr:hover { background: #0b5ed7; }
.hrd .btn2.s { min-height: 32px; padding: 0 10px; font-size: 12px; }
.hrd .it { display: flex; gap: 12px; align-items: center; padding: 10px 0; border-top: 1px solid #eef1f5; }
.hrd .av { width: 34px; height: 34px; border-radius: 50%; background: #e7f0ff; color: #0d6efd; font-weight: 700; font-size: 12px; display: inline-flex; align-items: center; justify-content: center; flex: 0 0 auto; }
.hrd .av.r { background: #fde2e4; color: #b02a37; }
.hrd .grow { flex: 1 1 auto; min-width: 0; }
.hrd .grow b { display: block; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; color: #212529; }
.hrd .bar { height: 8px; background: #eef1f5; border-radius: 4px; overflow: hidden; flex: 1 1 auto; }
.hrd .bar span { display: block; height: 8px; background: #0d6efd; border-radius: 4px; }
.hrd .dept { display: flex; gap: 10px; align-items: center; color: #212529; padding: 4px; border-radius: 8px; }
.hrd .dept:hover { background: #f4f8ff; }
.hrd .dept .nm { flex: 0 0 150px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.hrd .dept b { width: 28px; text-align: right; }
.hrd .sum { display: flex; flex-wrap: wrap; border-top: 1px solid #eef1f5; margin-top: 10px; }
.hrd .sum > * { flex: 1 1 150px; padding: 10px 12px 0; color: #212529; }
.hrd .sum b { display: block; font-size: 17px; }
.hrd .tile { flex: 1 1 110px; background: #e7f0ff; border: 1px solid #b6ccfe; border-radius: 12px; padding: 12px; color: #212529; }
.hrd .tile:hover { background: #cfe2ff; }
.hrd .tile b { font-size: 22px; display: block; }
.hrd .grp { font-size: 11px; font-weight: 700; letter-spacing: .5px; color: #5c636a; text-transform: uppercase; margin: 0 0 6px; }
.hrd .mod { display: inline-flex; align-items: center; gap: 8px; min-height: 40px; padding: 0 12px; border: 1px solid #e3e8f0; border-radius: 10px; font-weight: 600; color: #212529; margin: 0 6px 6px 0; }
.hrd .mod:hover { border-color: #b6ccfe; background: #f4f8ff; color: #0d6efd; }
.hrd .foot { display: flex; flex-wrap: wrap; gap: 4px 14px; border-top: 1px solid #eef1f5; padding-top: 10px; margin-top: 4px; font-size: 12px; }
@media (min-width: 768px) { .hrd .scroll { max-height: 470px; overflow-y: auto; } }
@media (max-width: 575.98px) {
  .hrd .dept .nm { flex-basis: 110px; }
  .hrd .it { flex-wrap: wrap; }
  .hrd .it .grow { flex-basis: calc(100% - 50px); }
  .hrd .it .btn2 { margin-left: 46px; }
}
</style>

<div class="container-fluid mt-4 hrd" style="background:#fff;">
  <!-- Header + quick actions -->
  <div class="hd" style="margin-bottom:18px;align-items:flex-end">
    <div>
      <div class="mut sm"><?= htmlspecialchars(t('Human resources › Dashboard')) ?></div>
      <div style="font-size:22px;font-weight:700"><?= htmlspecialchars(t('HR Overview')) ?></div>
      <div class="mut sm"><?= date('l, j F Y') ?></div>
    </div>
    <div style="display:flex;gap:8px;flex-wrap:wrap">
      <?php if ($canEditEmp && isset($GLOBALS['routes']['employees'])): ?><a class="btn2" href="<?= $h($url('employees', ['action' => 'new'])) ?>"><?= $ico['plus'] ?><?= t('Add Employee') ?></a><?php endif; ?>
      <?php if ($canRecordAction): ?><a class="btn2" href="<?= $h($url('hr_actions', ['action' => 'new'])) ?>"><?= htmlspecialchars(t('Record HR Action')) ?></a><?php endif; ?>
      <?php if ($canRunPayroll): ?><a class="btn2" href="<?= $h($url('payroll', ['action' => 'process'])) ?>"><?= htmlspecialchars(t('Run Payroll')) ?></a><?php endif; ?>
      <?php if ($can('leaves')): ?><a class="btn2 pr" href="<?= $h($leavePendingAll) ?>"><?= htmlspecialchars(t('Review Leave')) ?><?php if ($pending_leaves): ?> <span class="pill" style="background:#fff;color:#0d6efd"><?= count($pending_leaves) ?></span><?php endif; ?></a><?php endif; ?>
    </div>
  </div>

  <!-- Stat cards -->
  <div class="row2">
    <div class="stat blue" id="hrd-stat-staff">
      <a class="lab" href="<?= $h($url('employees')) ?>"><span class="ic w"><?= $ico['people'] ?></span><?= htmlspecialchars(t('Active staff')) ?></a>
      <a class="n" href="<?= $h($url('employees')) ?>"><?= $kpi_active ?></a>
      <div class="ft">
        <?php foreach ($type_mix as $k => $n): if (!$n) continue; ?>
        <a href="<?= $h($url('employees', ['employment_status' => $k])) ?>"><?= $type_labels[$k] ?> <?= $n ?></a>
        <?php endforeach; ?>
      </div>
      <div class="ft" style="opacity:.92">
        <a href="<?= $h($url('employees', ['joined_year' => $year])) ?>"><?= htmlspecialchars(sprintf(t('%s joined in %s'), $kpi_joined, $year)) ?></a>
        <?php foreach (['termination' => 'terminated', 'resignation' => 'resigned'] as $t => $lbl): if (!$kpi_left[$t]) continue; ?>
        <a href="<?= $h($url('hr_actions', ['type' => $t, 'status' => 'approved', 'from' => $yearFrom, 'to' => $yearTo])) ?>"><?= $kpi_left[$t] ?> <?= $lbl ?></a>
        <?php endforeach; ?>
        <?php if (!array_sum($kpi_left)): ?><span><?= htmlspecialchars(t('0 left')) ?></span><?php endif; ?>
      </div>
    </div>

    <div class="stat" id="hrd-stat-cost">
      <a class="lab" href="#hrd-chart"><span class="ic"><?= $ico['cash'] ?></span><?= htmlspecialchars(t('Salary cost')) ?> <?= $year ?></a>
      <?php if ($payroll_ready): ?>
      <a class="n money" href="#hrd-chart"><?= $h($money($kpi_cost)) ?></a>
      <div class="ft mut"><span><?= htmlspecialchars(t('Paid to staff')) ?> <?= $h($money($kpi_paid)) ?></span></div>
      <?php if ($kpi_owed > 0.5 && $can('payroll')): ?>
      <div class="ft"><a href="<?= $h($url('payroll')) ?>" class="pill red" title="<?= htmlspecialchars(t('Net wages booked but not yet paid — open Payroll to pay')) ?>"><?= $h(sprintf(t('%s owed to staff'), $money($kpi_owed))) ?></a></div>
      <?php endif; ?>
      <?php else: ?>
      <div class="mut sm"><?= htmlspecialchars(t('Payroll accounts are not set up, so salary cost cannot be read from the books.')) ?></div>
      <?php if ($can('payroll_settings')): ?><a class="sm" href="<?= $h($url('payroll_settings')) ?>" style="font-weight:600"><?= htmlspecialchars(t('Set up payroll accounts')) ?></a><?php endif; ?>
      <?php endif; ?>
    </div>

    <div class="stat" id="hrd-stat-overdue">
      <a class="lab" href="#hrd-decisions"><span class="ic <?= $kpi_overdue ? 'r' : '' ?>"><?= $ico['alert'] ?></span><?= htmlspecialchars(t('Decisions overdue')) ?></a>
      <a class="n" href="#hrd-decisions" style="<?= $kpi_overdue ? 'color:#b02a37' : '' ?>"><?= $kpi_overdue ?></a>
      <div class="ft">
        <?php if ($leaves_started): ?><a href="<?= $h($leaveStartedUrl) ?>"><?= count($leaves_started) ?> leave</a><?php endif; ?>
        <?php if ($overdue_probation): ?><a href="<?= $h($url('employees', ['probation' => 'overdue'])) ?>"><?= count($overdue_probation) ?> probation</a><?php endif; ?>
        <?php if ($probation_no_date): ?><a href="<?= $h($url('employees', ['probation' => 'nodate'])) ?>"><?= count($probation_no_date) ?> <?= t('no end date') ?></a><?php endif; ?>
        <?php if (!$kpi_overdue): ?><span class="mut"><?= htmlspecialchars(t('Nothing overdue')) ?></span><?php endif; ?>
      </div>
    </div>

    <div class="stat" id="hrd-stat-leave">
      <a class="lab" href="<?= $h($onLeaveUrl) ?>"><span class="ic"><?= $ico['cal'] ?></span><?= htmlspecialchars(t('On leave today')) ?></a>
      <a class="n" href="<?= $h($onLeaveUrl) ?>"><?= $kpi_on_leave ?></a>
      <div class="ft mut"><span><?= htmlspecialchars(sprintf(t('of %s active staff'), $kpi_active)) ?></span></div>
    </div>

    <div class="stat" id="hrd-stat-attendance">
      <a class="lab" href="<?= $h($url('attendance', ['date' => $today])) ?>"><span class="ic"><?= $ico['clock'] ?></span><?= htmlspecialchars(t('Attendance today')) ?></a>
      <a class="n" href="<?= $h($url('attendance', ['date' => $today])) ?>"><?= $attendance_marked ?> <span class="mut" style="font-size:16px">/ <?= $kpi_active ?></span></a>
      <div class="ft">
        <?php if (!$attendance_marked): ?><span class="mut"><?= htmlspecialchars(t('Not marked yet')) ?></span><?php endif; ?>
        <?php foreach (['late' => 'late', 'absent' => 'absent', 'half_day' => 'half day'] as $st => $lbl): if (!$attendance_today[$st]) continue; ?>
        <a href="<?= $h($url('attendance', ['date' => $today, 'status' => $st])) ?>"><?= $attendance_today[$st] ?> <?= $lbl ?></a>
        <?php endforeach; ?>
      </div>
    </div>
  </div>

  <!-- Chart + decisions -->
  <div class="row2">
    <div class="c" id="hrd-chart" style="flex:2 1 560px;min-width:0">
      <div class="hd">
        <div><p class="h"><?= htmlspecialchars(sprintf(t('Salary cost vs headcount — %s'), $year)) ?></p>
          <div class="mut sm"><?= htmlspecialchars(t('Salary cost from the books (posted payroll).')) ?><?= $can('payroll') ? ' ' . htmlspecialchars(t('Click a month to open its payroll.')) : '' ?></div></div>
      </div>
      <div style="position:relative;height:300px" class="mt-2"><canvas id="empVsPayrollChart" aria-label="Salary cost and headcount by month, <?= $year ?>" role="img"></canvas></div>
      <div class="sum">
        <div><span class="mut sm"><?= htmlspecialchars(t('Total salary cost')) ?></span><b><?= $h($money($kpi_cost)) ?></b></div>
        <div><span class="mut sm"><?= htmlspecialchars(t('Monthly average (')) ?><?= $monthsSoFar ?> month<?= $monthsSoFar === 1 ? '' : 's' ?>)</span><b><?= $h($money($cost_month_avg)) ?></b></div>
        <div><span class="mut sm"><?= htmlspecialchars(t('Per employee, per month')) ?></span><b><?= $h($money($cost_per_emp_month)) ?></b></div>
        <?php if ($can('payroll')): ?>
        <a href="<?= $h($url('payroll')) ?>"><span class="mut sm"><?= htmlspecialchars(t('Paid to staff')) ?></span><b><?= $h($money($kpi_paid)) ?></b></a>
        <?php else: ?>
        <div><span class="mut sm"><?= htmlspecialchars(t('Paid to staff')) ?></span><b><?= $h($money($kpi_paid)) ?></b></div>
        <?php endif; ?>
      </div>
      <?php if ($payroll_ready && $no_payroll_months): ?>
      <div class="sm mut mt-2"><?= htmlspecialchars(t('No payroll posted for:')) ?>
        <?php foreach ($no_payroll_months as $i => $m): ?><?= $i ? ', ' : ' ' ?><?php if ($can('payroll')): ?><a href="<?= $h($url('payroll', ['period' => sprintf('%04d-%02d', $year, $m)])) ?>"><?= date('F', strtotime("$year-$m-01")) ?></a><?php else: ?><?= date('F', strtotime("$year-$m-01")) ?><?php endif; ?><?php endforeach; ?>
      </div>
      <?php endif; ?>
      <?php if ($inactive_no_exit > 0): ?>
      <div class="sm mut mt-2"><?= htmlspecialchars(sprintf(t('%d inactive staff member(s) have no exit recorded, so the headcount line still counts them in earlier months.'), $inactive_no_exit)) ?>
        <?php if ($canRecordAction): ?><a href="<?= $h($url('hr_actions', ['action' => 'new'])) ?>"><?= htmlspecialchars(t('Record the exit')) ?></a><?php endif; ?>
        <?php if ($can('inactive_employees')): ?> · <a href="<?= $h($url('inactive_employees')) ?>"><?= htmlspecialchars(t('See inactive staff')) ?></a><?php endif; ?>
      </div>
      <?php endif; ?>
    </div>

    <div class="c" id="hrd-decisions" style="flex:1 1 340px;min-width:0">
      <div class="hd"><p class="h"><?= htmlspecialchars(t('Needs a decision')) ?></p><?php if ($decisions): ?><span class="pill <?= $kpi_overdue ? 'red' : 'lt' ?>"><?= count($decisions) ?></span><?php endif; ?></div>
      <div class="mut sm" style="margin:2px 0 6px"><?= htmlspecialchars(t('Overdue first. Each button opens the place to act.')) ?></div>
      <?php if (!$decisions): ?>
      <div class="text-center py-4"><span class="mut"><?= htmlspecialchars(t('Nothing needs a decision right now.')) ?></span></div>
      <?php else: ?>
      <div class="scroll">
        <?php foreach ($decisions as $d): ?>
        <div class="it">
          <span class="av <?= $d['late'] ? 'r' : '' ?>"><?= $h($initials($d['who'])) ?></span>
          <span class="grow"><b><?= $h($name($d['who'])) ?></b><span class="mut sm"><?= $h($d['text']) ?></span></span>
          <a class="btn2 s" href="<?= $h($d['url']) ?>"><?= $h($d['btn']) ?></a>
        </div>
        <?php endforeach; ?>
      </div>
      <?php endif; ?>
      <div class="foot">
        <a href="<?= $h($leavePendingAll) ?>"><?= htmlspecialchars(t('Leave requests:')) ?> <b><?= count($pending_leaves) ?></b></a>
        <a href="<?= $h($url('employees', ['probation' => 'overdue'])) ?>"><?= htmlspecialchars(t('Probation ended:')) ?> <b><?= count($overdue_probation) ?></b></a>
        <?php if ($probation_no_date): ?><a href="<?= $h($url('employees', ['probation' => 'nodate'])) ?>"><?= htmlspecialchars(t('No end date:')) ?> <b><?= count($probation_no_date) ?></b></a><?php endif; ?>
        <a href="<?= $h($url('employees', ['probation' => 'ending30'])) ?>"><?= htmlspecialchars(t('Probation ending ≤30 days:')) ?> <b><?= count($ending_probation) ?></b></a>
        <a href="<?= $h($contractsUrl) ?>"><?= htmlspecialchars(t('Contracts ending ≤60 days:')) ?> <b><?= count($expiring_contracts) ?></b></a>
        <a href="<?= $h($actionsPendingUrl) ?>"><?= htmlspecialchars(t('HR actions waiting:')) ?> <b><?= count($pending_actions) ?></b></a>
      </div>
    </div>
  </div>

  <!-- Departments · HR actions · Coming up -->
  <div class="row2">
    <div class="c" style="flex:1.3 1 380px;min-width:0">
      <div class="hd"><p class="h"><?= htmlspecialchars(t('Headcount by department')) ?></p><?php if ($can('departments')): ?><a class="sm" href="<?= $h($url('departments')) ?>"><?= htmlspecialchars(t('Departments →')) ?></a><?php endif; ?></div>
      <?php if (!$dept_headcount && !$no_department): ?>
      <div class="mut py-4 text-center"><?= htmlspecialchars(t('No active staff yet.')) ?></div>
      <?php else: ?>
      <div style="display:flex;flex-direction:column;gap:6px;margin-top:10px">
        <?php foreach ($dept_headcount as $d): ?>
        <a class="dept" href="<?= $h($url('employees', ['department' => (int)$d['department_id']])) ?>" title="<?= $h(caseFormat($d['department_name'])) ?>">
          <span class="nm"><?= $h(caseFormat($d['department_name'])) ?></span><span class="bar"><span style="width:<?= round((int)$d['n'] / $deptMax * 100) ?>%"></span></span><b><?= (int)$d['n'] ?></b>
        </a>
        <?php endforeach; ?>
        <?php if ($no_department): ?>
        <a class="dept" href="<?= $h($url('employees', ['department' => 'none'])) ?>" style="color:#b02a37;border-top:1px dashed #dee2e6;margin-top:4px;padding-top:8px" title="<?= htmlspecialchars(t('Open these staff to assign a department')) ?>">
          <span class="nm" style="font-weight:600"><?= htmlspecialchars(t('No department')) ?></span><span class="bar"><span style="width:<?= round($no_department / $deptMax * 100) ?>%;background:#dc3545"></span></span><b><?= $no_department ?></b>
        </a>
        <?php endif; ?>
      </div>
      <?php endif; ?>
    </div>

    <div class="c" style="flex:1 1 300px;min-width:0">
      <div class="hd"><p class="h"><?= htmlspecialchars(t('HR actions in')) ?> <?= $year ?></p><?php if ($can('hr_actions')): ?><a class="sm" href="<?= $h($url('hr_actions')) ?>"><?= htmlspecialchars(t('HR Actions →')) ?></a><?php endif; ?></div>
      <?php $nonZero = array_filter($action_counts); $zero = array_keys(array_diff_key($action_counts, $nonZero)); ?>
      <?php if ($nonZero): ?>
      <div style="display:flex;gap:10px;margin-top:12px;flex-wrap:wrap">
        <?php foreach ($nonZero as $t => $n): ?>
        <a class="tile" href="<?= $h($url('hr_actions', ['type' => $t, 'status' => 'approved', 'from' => $yearFrom, 'to' => $yearTo])) ?>"><b><?= $n ?></b><span class="sm"><?= $h($action_plural[$t]) ?></span></a>
        <?php endforeach; ?>
      </div>
      <?php endif; ?>
      <div class="mut sm" style="margin-top:10px">
        <?php if (!$nonZero): ?><?= htmlspecialchars(t('No HR actions approved this year.')) ?><?php elseif ($zero): ?><?= t('No') ?> <?= $h(strtolower(implode(', ', array_map(fn($t) => $action_plural[$t], $zero)))) ?> <?= t('this year.') ?><?php endif; ?>
      </div>
      <div class="foot" style="margin-top:12px">
        <a href="<?= $h($actionsPendingUrl) ?>"><?= htmlspecialchars(t('Waiting approval:')) ?> <b><?= count($pending_actions) ?></b></a>
        <a href="<?= $h($url('hr_actions', ['type' => 'warning', 'status' => 'approved', 'ack' => 'no'])) ?>"><?= htmlspecialchars(t('Warnings not acknowledged:')) ?> <b><?= $unack['warning'] ?></b></a>
        <?php if ($unack['complaint']): ?><a href="<?= $h($url('hr_actions', ['type' => 'complaint', 'status' => 'approved', 'ack' => 'no'])) ?>"><?= htmlspecialchars(t('Complaints not acknowledged:')) ?> <b><?= $unack['complaint'] ?></b></a><?php endif; ?>
      </div>
    </div>

    <div class="c" style="flex:1 1 280px;min-width:0">
      <p class="h"><?= htmlspecialchars(t('Coming up')) ?></p>
      <?php if (!$birthdays && !$anniversaries): ?>
      <div class="mut sm" style="margin-top:8px"><?= htmlspecialchars(t('No birthdays in the next 30 days and no work anniversaries in')) ?> <?= date('F') ?>.</div>
      <?php else: ?>
      <div class="scroll" style="max-height:220px;overflow-y:auto;margin-top:4px">
        <?php foreach ($birthdays as $b): ?>
        <a class="it" href="<?= $h($empUrl($b['employee_id'])) ?>" style="color:#212529"><span class="av"><?= $h($initials($b)) ?></span><span class="grow"><b><?= $h($name($b)) ?></b><span class="mut sm"><?= htmlspecialchars(t('Birthday')) ?> <?= $b['days'] === 0 ? 'today' : date('d M', $b['next']) . ' · in ' . $b['days'] . ' day' . ($b['days'] === 1 ? '' : 's') ?></span></span></a>
        <?php endforeach; ?>
        <?php foreach ($anniversaries as $a): ?>
        <a class="it" href="<?= $h($empUrl($a['employee_id'])) ?>" style="color:#212529"><span class="av"><?= $h($initials($a)) ?></span><span class="grow"><b><?= $h($name($a)) ?></b><span class="mut sm"><?= (int)$a['years'] ?> year<?= (int)$a['years'] === 1 ? '' : 's' ?> <?= t('with us on') ?> <?= date('d M', strtotime($a['hire_date'])) ?></span></span></a>
        <?php endforeach; ?>
      </div>
      <?php endif; ?>
      <?php if ($can('recruitment')): ?>
      <p class="h" style="margin-top:16px"><?= htmlspecialchars(t('Recruitment')) ?></p>
      <?php if (!$rec_open && !$rec_candidates): ?>
      <div class="mut sm" style="margin-top:6px"><?= htmlspecialchars(t('No open positions.')) ?><?php if ($canPostJob): ?> <a href="<?= $h($url('recruitment', ['action' => 'new_opening'])) ?>" style="font-weight:600"><?= htmlspecialchars(t('Post a job')) ?></a><?php endif; ?></div>
      <?php else: ?>
      <div class="foot" style="border-top:0;padding-top:6px">
        <a href="<?= $h($url('recruitment', ['openings' => 'open'])) ?>"><?= htmlspecialchars(t('Open positions:')) ?> <b><?= $rec_open ?></b></a>
        <a href="<?= $h($url('recruitment', ['tab' => 'candidates'])) ?>"><?= htmlspecialchars(t('Candidates:')) ?> <b><?= $rec_candidates ?></b></a>
        <a href="<?= $h($url('recruitment', ['tab' => 'candidates', 'stage' => 'interview'])) ?>"><?= htmlspecialchars(t('Interviewing:')) ?> <b><?= $rec_interview ?></b></a>
      </div>
      <?php endif; ?>
      <?php endif; ?>
    </div>
  </div>

  <!-- Modules, grouped; badges show what is waiting -->
  <?php
  $badges = ['leaves' => count($pending_leaves), 'hr_actions' => count($pending_actions), 'employee_contracts' => count($expiring_contracts)];
  $groups = [
      'People' => [['employees', 'Employees'], ['hr_actions', 'HR Actions'], ['employee_contracts', 'Contracts'], ['org_chart', 'Org Chart']],
      'Time'   => [['leaves', 'Leaves'], ['attendance', 'Attendance']],
      'Pay'    => [['payroll', 'Payroll']],
      'Growth' => [['recruitment', 'Recruitment'], ['hr_performance', 'Performance'], ['trainings', 'Training'], ['hr_checklists', 'Checklists']],
  ];
  $setup = [['departments', 'Departments'], ['designations', 'Designations'], ['employment_types', 'Employment Types'], ['salary_components', 'Salary Components'], ['company_calendar', 'Working Days & Holidays']];
  ?>
  <div class="c" style="margin-bottom:16px">
    <p class="h" style="margin-bottom:10px"><?= htmlspecialchars(t('HR modules')) ?></p>
    <div style="display:flex;flex-wrap:wrap;gap:18px">
      <?php foreach ($groups as $g => $items): $items = array_filter($items, fn($i) => $can($i[0])); if (!$items) continue; ?>
      <div style="flex:1 1 220px">
        <div class="grp"><?= $g ?></div>
        <?php foreach ($items as [$key, $label]): ?>
        <a class="mod" href="<?= $h($url($key)) ?>"><?= $h($label) ?><?php if (!empty($badges[$key])): ?> <span class="pill red"><?= (int)$badges[$key] ?></span><?php endif; ?></a>
        <?php endforeach; ?>
      </div>
      <?php endforeach; ?>
    </div>
    <?php $setup = array_filter($setup, fn($i) => $can($i[0])); if ($setup): ?>
    <div class="sm mut" style="border-top:1px solid #eef1f5;margin-top:8px;padding-top:10px"><?= htmlspecialchars(t('Setup:')) ?>
      <?php $i = 0; foreach ($setup as [$key, $label]): ?><?= $i++ ? ' · ' : ' ' ?><a href="<?= $h($url($key)) ?>"><?= $h($label) ?></a><?php endforeach; ?>
    </div>
    <?php endif; ?>
  </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
<script>
(function () {
    const CUR = <?= json_encode(trim(bmsCurrencySymbol())) ?>;
    const full = v => CUR + ' ' + Math.round(Number(v)).toLocaleString('en-US');
    const labels = <?= json_encode($evp_labels) ?>;
    const periods = <?= json_encode($evp_period) ?>;
    const payrollUrl = <?= json_encode($can('payroll') ? $url('payroll') : '') ?>;
    const el = document.getElementById('empVsPayrollChart');
    if (!el) return;
    new Chart(el.getContext('2d'), {
        type: 'line',
        data: {
            labels: labels,
            datasets: [{
                label: <?= tj('Salary cost') ?>,
                data: <?= json_encode($evp_cost) ?>,
                yAxisID: 'yMoney',
                borderColor: '#052c65', backgroundColor: 'rgba(5,44,101,0.06)', borderDash: [6, 4],
                fill: true, tension: 0.3, borderWidth: 2.5,
                pointRadius: 3, pointHoverRadius: 6, pointBackgroundColor: '#fff', pointBorderColor: '#052c65', pointBorderWidth: 2,
            }, {
                label: <?= tj('Headcount') ?>,
                data: <?= json_encode($evp_headcount) ?>,
                yAxisID: 'yCount',
                borderColor: '#0d6efd', backgroundColor: 'rgba(13,110,253,0.08)',
                fill: false, tension: 0.3, borderWidth: 3,
                pointRadius: 3, pointHoverRadius: 6, pointBackgroundColor: '#fff', pointBorderColor: '#0d6efd', pointBorderWidth: 2,
            }]
        },
        options: {
            responsive: true, maintainAspectRatio: false,
            interaction: { intersect: false, mode: 'index' },
            onClick: function (evt, items) {
                if (!payrollUrl || !items.length) return;
                window.location.href = payrollUrl + '?period=' + encodeURIComponent(periods[items[0].index]);
            },
            onHover: function (evt, items) { evt.native.target.style.cursor = (payrollUrl && items.length) ? 'pointer' : 'default'; },
            plugins: {
                legend: { display: true, position: 'top', align: 'end', labels: { usePointStyle: true, boxHeight: 8, font: { size: 12 }, padding: 18 } },
                tooltip: {
                    padding: 12, backgroundColor: 'rgba(17,24,39,0.92)', cornerRadius: 8,
                    callbacks: {
                        label: c => c.dataset.yAxisID === 'yMoney' ? <?= tj('Salary cost') ?> + ': ' + full(c.parsed.y) : <?= tj('Headcount') ?> + ': ' + c.parsed.y,
                        afterBody: function (items) {
                            const m = items.find(i => i.dataset.yAxisID === 'yMoney'), n = items.find(i => i.dataset.yAxisID === 'yCount');
                            const out = [];
                            if (m && n && n.parsed.y > 0 && m.parsed.y > 0) out.push(<?= tj('Per employee:') ?> + ' ' + full(m.parsed.y / n.parsed.y));
                            if (payrollUrl) out.push('Click to open this month\'s payroll');
                            return out;
                        }
                    }
                }
            },
            scales: {
                yMoney: { beginAtZero: true, position: 'left', ticks: { color: '#5c636a', font: { size: 11 }, maxTicksLimit: 6, precision: 0, callback: v => full(v) }, grid: { color: 'rgba(107,114,128,0.15)' }, border: { display: false } },
                yCount: { beginAtZero: true, position: 'right', ticks: { color: '#5c636a', font: { size: 11 }, precision: 0 }, grid: { display: false }, border: { display: false } },
                x: { ticks: { color: '#5c636a', font: { size: 11 }, maxRotation: 0 }, grid: { display: false }, border: { display: false } }
            }
        }
    });
})();
</script>
<?php includeFooter(); ?>
