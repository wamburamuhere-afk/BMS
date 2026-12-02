<?php
// app/bms/pos/hr_dashboard.php
// HR command centre — headcount, payroll, what needs a decision (leave requests,
// overdue probations, expiring contracts, unacknowledged warnings), departments,
// recruitment, attendance, birthdays/anniversaries and recent HR actions.
// Every number is a real query on the table that owns the data (scoped with the
// standard project helper) and every card/row links to the page that owns it —
// with that page's own filters, so the list you land on matches the number.
// Redesigned 2026-12-01 (Nexus-style layout, BMS colours) — see changelog.md.
// Standards: .claude/ui-constants.md.
require_once __DIR__ . '/../../../roots.php';
require_once __DIR__ . '/../../../core/project_scope.php';

autoEnforcePermission('hr_dashboard');
includeHeader();
global $pdo;

$emp_scope = scopeFilterSqlNullable('project', 'e');
$year  = (int)date('Y');
$today = date('Y-m-d');
$yearFrom = "$year-01-01";
$yearTo   = "$year-12-31";

$q    = fn(string $sql, array $p = []) => (function () use ($pdo, $sql, $p) { $s = $pdo->prepare($sql); $s->execute($p); return $s; })();
$one  = fn(string $sql, array $p = []) => $q($sql, $p)->fetchColumn();
$rows = fn(string $sql, array $p = []) => $q($sql, $p)->fetchAll(PDO::FETCH_ASSOC);
$h    = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$name = fn(array $r) => caseFormat(trim(($r['first_name'] ?? '') . ' ' . ($r['last_name'] ?? '')));
$initials = function (array $r): string {
    $i = mb_strtoupper(mb_substr(trim((string)($r['first_name'] ?? '')), 0, 1) . mb_substr(trim((string)($r['last_name'] ?? '')), 0, 1));
    return $i !== '' ? $i : '?';
};
$empUrl = fn($id) => getUrl('employee_details') . '?id=' . (int)$id;
$hrActionsUrl = fn(array $f) => getUrl('hr_actions') . '?' . http_build_query($f);

// ── Headline: headcount ──────────────────────────────────────────────────
$kpi_total_active = (int)$one("SELECT COUNT(*) FROM employees e WHERE e.status = 'active' $emp_scope");
// 'Inactive' mirrors inactive_employees.php's own definition exactly (status != 'active'
// covers both 'inactive' and 'terminated' — the natural complement of Active).
$kpi_inactive  = (int)$one("SELECT COUNT(*) FROM employees e WHERE e.status != 'active' $emp_scope");
$kpi_new_hires = (int)$one("SELECT COUNT(*) FROM employees e WHERE YEAR(e.hire_date) = $year $emp_scope");
$kpi_exits_year = (int)$one("
    SELECT COUNT(*) FROM employee_lifecycle_events ele
    JOIN employees e ON e.employee_id = ele.employee_id
    WHERE ele.event_type IN ('termination', 'resignation') AND ele.status = 'approved' AND YEAR(ele.event_date) = $year $emp_scope
");
// Contract type mix of the active workforce (employees.employment_status).
$type_mix = [];
foreach ($rows("SELECT e.employment_status AS k, COUNT(*) AS n FROM employees e WHERE e.status = 'active' $emp_scope GROUP BY e.employment_status ORDER BY n DESC") as $r) {
    $type_mix[(string)$r['k']] = (int)$r['n'];
}
$kpi_probation = (int)($type_mix['probation'] ?? 0);
$type_labels = ['active' => 'Permanent', 'contract' => 'Contract', 'probation' => 'Probation', '' => 'Not set'];
$gender_mix = ['male' => 0, 'female' => 0, 'other' => 0];
foreach ($rows("SELECT LOWER(COALESCE(e.gender, '')) AS g, COUNT(*) AS n FROM employees e WHERE e.status = 'active' $emp_scope GROUP BY g") as $r) {
    $g = in_array($r['g'], ['male', 'female'], true) ? $r['g'] : 'other';
    $gender_mix[$g] += (int)$r['n'];
}

// ── Payroll actually disbursed this year ('paid' = the status
//    api/bulk_update_payroll_status.php writes when a run is marked paid;
//    amount_paid holds what actually went out) ─────────────────────────────
$payroll_row = $q("
    SELECT COALESCE(SUM(p.amount_paid), 0) AS total_paid, COUNT(DISTINCT p.employee_id) AS employees_paid
    FROM payroll p
    JOIN employees e ON e.employee_id = p.employee_id
    WHERE p.status = 'paid' AND p.year = $year $emp_scope
")->fetch(PDO::FETCH_ASSOC) ?: ['total_paid' => 0, 'employees_paid' => 0];
$kpi_payroll_amount    = (float)$payroll_row['total_paid'];
$kpi_payroll_employees = (int)$payroll_row['employees_paid'];

// ── Small KPI cards ─────────────────────────────────────────────────────
$on_leave = $q("
    SELECT COUNT(DISTINCT l.employee_id) AS n, MIN(l.start_date) AS first_start FROM leaves l
    JOIN employees e ON e.employee_id = l.employee_id
    WHERE l.status = 'approved' AND CURDATE() BETWEEN l.start_date AND l.end_date $emp_scope
")->fetch(PDO::FETCH_ASSOC);
$kpi_on_leave = (int)($on_leave['n'] ?? 0);
$kpi_pending_actions = (int)$one("
    SELECT COUNT(*) FROM employee_lifecycle_events ele
    JOIN employees e ON e.employee_id = ele.employee_id
    WHERE ele.status = 'pending' $emp_scope
");
// Leave requests nobody has decided yet. leaves.php lists by start date within a range
// (default: this month), so the link carries the range that holds every pending request.
$pending_leave = $q("
    SELECT COUNT(*) AS n, MIN(l.start_date) AS first_start, MAX(l.start_date) AS last_start,
           SUM(l.start_date < CURDATE()) AS already_started
    FROM leaves l JOIN employees e ON e.employee_id = l.employee_id
    WHERE l.status = 'pending' $emp_scope
")->fetch(PDO::FETCH_ASSOC);
$kpi_pending_leave = (int)($pending_leave['n'] ?? 0);
$pendingLeaveRange = $kpi_pending_leave > 0
    ? ['status' => 'pending', 'start_date' => $pending_leave['first_start'], 'end_date' => $pending_leave['last_start']]
    : ['status' => 'pending'];
$leavesPendingUrl = getUrl('leaves') . '?' . http_build_query($pendingLeaveRange);
$leavesTodayUrl = getUrl('leaves') . '?' . http_build_query($kpi_on_leave > 0
    ? ['status' => 'approved', 'start_date' => $on_leave['first_start'], 'end_date' => $today]
    : ['status' => 'approved']);

// ── Needs attention ────────────────────────────────────────────────────
// Probation that already ended with no decision (still marked probation). The old page only
// looked forward, so these never showed. A missing/invalid end date is listed too.
$overdue_probation = $rows("
    SELECT e.employee_id, e.first_name, e.last_name, e.probation_end_date,
           DATEDIFF(CURDATE(), e.probation_end_date) AS days_late
    FROM employees e
    WHERE e.status = 'active' AND e.employment_status = 'probation'
      AND e.probation_end_date > '1900-01-01' AND e.probation_end_date < CURDATE() $emp_scope
    ORDER BY e.probation_end_date ASC
");
$kpi_probation_overdue = count($overdue_probation);
$probation_no_date = $rows("
    SELECT e.employee_id, e.first_name, e.last_name FROM employees e
    WHERE e.status = 'active' AND e.employment_status = 'probation'
      AND (e.probation_end_date IS NULL OR e.probation_end_date <= '1900-01-01') $emp_scope
    ORDER BY e.first_name, e.last_name
");
// Contract & probation ending soon (mirrors cron/check_hr_expiry.php's own scan).
$expiring_contracts = $rows("
    SELECT ec.contract_id, ec.employee_id, ec.end_date, ec.contract_type,
           e.first_name, e.last_name, DATEDIFF(ec.end_date, CURDATE()) AS days_remaining
    FROM employee_contracts ec
    JOIN employees e ON e.employee_id = ec.employee_id
    WHERE ec.status = 'active' AND ec.end_date IS NOT NULL
      AND ec.end_date >= CURDATE() AND DATEDIFF(ec.end_date, CURDATE()) <= 60 $emp_scope
    ORDER BY ec.end_date ASC
");
$ending_probation = $rows("
    SELECT e.employee_id, e.first_name, e.last_name, e.probation_end_date,
           DATEDIFF(e.probation_end_date, CURDATE()) AS days_remaining
    FROM employees e
    WHERE e.status = 'active' AND e.employment_status = 'probation' AND e.probation_end_date IS NOT NULL
      AND e.probation_end_date >= CURDATE() AND DATEDIFF(e.probation_end_date, CURDATE()) <= 30 $emp_scope
    ORDER BY e.probation_end_date ASC
");
$pending_leave_rows = $rows("
    SELECT l.leave_id, l.start_date, l.end_date, e.employee_id, e.first_name, e.last_name
    FROM leaves l JOIN employees e ON e.employee_id = l.employee_id
    WHERE l.status = 'pending' $emp_scope
    ORDER BY l.start_date ASC, l.leave_id ASC
    LIMIT 50
");
// Approved warnings/complaints the employee has not acknowledged yet (per type, so each
// link opens exactly that list; HR Actions shows the not-acknowledged mark on each row).
$pending_ack = ['warning' => 0, 'complaint' => 0];
foreach ($rows("
    SELECT ele.event_type AS t, COUNT(*) AS n FROM employee_lifecycle_events ele
    JOIN employees e ON e.employee_id = ele.employee_id
    WHERE ele.status = 'approved' AND ele.event_type IN ('warning','complaint') AND ele.acknowledged_at IS NULL $emp_scope
    GROUP BY ele.event_type
") as $r) {
    $pending_ack[$r['t']] = (int)$r['n'];
}

// One list, most urgent first: overdue (by days late), then missing dates, waiting requests
// (oldest first), then what ends soon (fewest days left).
$attention = [];
foreach ($overdue_probation as $r) {
    $attention[] = ['rank' => 0, 'sort' => -(int)$r['days_late'], 'who' => $r, 'url' => $empUrl($r['employee_id']),
        'title' => 'Probation ended ' . date('d M Y', strtotime($r['probation_end_date'])), 'sub' => 'Confirm, extend or end',
        'badge' => (int)$r['days_late'] . ' d late', 'tone' => 'danger'];
}
foreach ($probation_no_date as $r) {
    $attention[] = ['rank' => 1, 'sort' => 0, 'who' => $r, 'url' => $empUrl($r['employee_id']),
        'title' => 'On probation, no end date', 'sub' => 'Set the probation end date', 'badge' => 'no date', 'tone' => 'danger'];
}
foreach ($pending_leave_rows as $r) {
    $attention[] = ['rank' => 2, 'sort' => strtotime($r['start_date']), 'who' => $r,
        'url' => getUrl('leave_details') . '?id=' . (int)$r['leave_id'],
        'title' => 'Leave request, ' . date('d M', strtotime($r['start_date'])) . ' → ' . date('d M Y', strtotime($r['end_date'])),
        'sub' => 'Pending · approve or reject', 'badge' => 'pending', 'tone' => 'pending'];
}
foreach ($expiring_contracts as $r) {
    $attention[] = ['rank' => 3, 'sort' => (int)$r['days_remaining'], 'who' => $r, 'url' => $empUrl($r['employee_id']),
        'title' => 'Contract ends ' . date('d M Y', strtotime($r['end_date'])), 'sub' => caseFormat($r['contract_type'], 'Contract'),
        'badge' => (int)$r['days_remaining'] . ' d left', 'tone' => (int)$r['days_remaining'] <= 7 ? 'danger' : 'soon'];
}
foreach ($ending_probation as $r) {
    $attention[] = ['rank' => 3, 'sort' => (int)$r['days_remaining'], 'who' => $r, 'url' => $empUrl($r['employee_id']),
        'title' => 'Probation ends ' . date('d M Y', strtotime($r['probation_end_date'])), 'sub' => 'Decide before it ends',
        'badge' => (int)$r['days_remaining'] . ' d left', 'tone' => (int)$r['days_remaining'] <= 7 ? 'danger' : 'soon'];
}
usort($attention, fn($a, $b) => [$a['rank'], $a['sort']] <=> [$b['rank'], $b['sort']]);
$attentionTotal = $kpi_probation_overdue + count($probation_no_date) + $kpi_pending_leave + count($expiring_contracts) + count($ending_probation);
$attentionShown = array_slice($attention, 0, 60);   // all of them in a scroll box (60 is a safety cap)

// ── HR Actions this year: one tile per action type, each linking to exactly that list ──
$action_types = [
    'promotion' => 'Promotions', 'demotion' => 'Demotions', 'transfer' => 'Transfers', 'award' => 'Awards',
    'warning' => 'Warnings', 'complaint' => 'Complaints', 'resignation' => 'Resignations', 'termination' => 'Terminations',
    'leadership' => 'Leadership',
];
$action_single = ['promotion' => 'Promotion', 'demotion' => 'Demotion', 'transfer' => 'Transfer', 'award' => 'Award', 'warning' => 'Warning',
    'complaint' => 'Complaint', 'resignation' => 'Resignation', 'termination' => 'Termination', 'leadership' => 'Leadership'];
$action_counts = array_fill_keys(array_keys($action_types), 0);
foreach ($rows("
    SELECT ele.event_type AS t, COUNT(*) AS n FROM employee_lifecycle_events ele
    JOIN employees e ON e.employee_id = ele.employee_id
    WHERE ele.status = 'approved' AND YEAR(ele.event_date) = $year $emp_scope
    GROUP BY ele.event_type
") as $r) {
    if (isset($action_counts[$r['t']])) $action_counts[$r['t']] = (int)$r['n'];
}
$recent_actions = $rows("
    SELECT ele.event_id, ele.event_type, ele.status, ele.event_date, ele.title, e.employee_id, e.first_name, e.last_name
    FROM employee_lifecycle_events ele
    JOIN employees e ON e.employee_id = ele.employee_id
    WHERE ele.status != 'deleted' $emp_scope
    ORDER BY ele.event_date DESC, ele.event_id DESC
    LIMIT 5
");

// ── Department headcount (same shape as departments.php) + employees with none ──
$dept_headcount = $rows("
    SELECT dp.department_name, COUNT(e.employee_id) AS headcount
    FROM departments dp
    LEFT JOIN employees e ON e.department_id = dp.department_id AND e.status = 'active' $emp_scope
    WHERE dp.status = 'active'
    GROUP BY dp.department_id
    HAVING headcount > 0
    ORDER BY headcount DESC
    LIMIT 10
");
$no_department = (int)$one("
    SELECT COUNT(*) FROM employees e
    WHERE e.status = 'active'
      AND (e.department_id IS NULL OR e.department_id NOT IN (SELECT department_id FROM departments WHERE status = 'active')) $emp_scope
");

// ── Employees vs Payroll — the headline chart. Headcount is reconstructed
//    historically (employees carries only the CURRENT status, no history table):
//    cumulative hires by month-end minus cumulative exits by month-end, where an
//    "exit" is an approved termination/resignation lifecycle event on or before
//    that date. The CURRENT month is the live Active count, so the chart and the
//    headline always agree. Payroll is the same 'paid' definition as the card. ──
$monthsSoFar = ($year === (int)date('Y')) ? (int)date('n') : 12;
$evp_labels = []; $evp_headcount = []; $evp_payroll = [];
for ($m = 1; $m <= $monthsSoFar; $m++) {
    $isNow = ($year === (int)date('Y') && $m === $monthsSoFar);
    $asOf = $isNow ? $today : date('Y-m-t', strtotime("$year-$m-01"));

    if ($isNow) {
        $headcount = $kpi_total_active;
    } else {
        $hiresToDate = (int)$one("SELECT COUNT(*) FROM employees e WHERE e.hire_date <= ? $emp_scope", [$asOf]);
        $exitsToDate = (int)$one("
            SELECT COUNT(*) FROM employee_lifecycle_events ele
            JOIN employees e ON e.employee_id = ele.employee_id
            WHERE ele.event_type IN ('termination', 'resignation') AND ele.status = 'approved' AND ele.event_date <= ? $emp_scope
        ", [$asOf]);
        $headcount = max(0, $hiresToDate - $exitsToDate);
    }
    $monthPayroll = (float)$one("
        SELECT COALESCE(SUM(p.amount_paid), 0) FROM payroll p
        JOIN employees e ON e.employee_id = p.employee_id
        WHERE p.status = 'paid' AND p.year = ? AND p.month = ? $emp_scope
    ", [$year, $m]);

    $evp_labels[]    = date('M', strtotime("$year-$m-01"));
    $evp_headcount[] = $headcount;
    $evp_payroll[]   = $monthPayroll;
}
// People marked inactive with no approved exit recorded: earlier months still count them.
$inactive_no_exit = (int)$one("
    SELECT COUNT(*) FROM employees e
    WHERE e.status != 'active' $emp_scope
      AND NOT EXISTS (SELECT 1 FROM employee_lifecycle_events x
                      WHERE x.employee_id = e.employee_id AND x.status = 'approved' AND x.event_type IN ('termination', 'resignation'))
");

// ── Recruitment pipeline — identical queries to api/get_openings.php's stats block ──
$recruitment = [
    'open_positions'   => (int)$one("SELECT COUNT(*) FROM job_openings WHERE status = 'open'"),
    'total_candidates' => (int)$one("SELECT COUNT(*) FROM candidates WHERE status = 'active'"),
    'in_interview'     => (int)$one("SELECT COUNT(*) FROM candidates WHERE status = 'active' AND stage = 'interview'"),
    'hired_year'       => (int)$one("SELECT COUNT(*) FROM candidates WHERE status = 'active' AND stage = 'hired' AND YEAR(updated_at) = $year"),
];

// ── Attendance today (attendance.php opens on today by default) ──
$attendance_today = ['present' => 0, 'late' => 0, 'absent' => 0, 'half_day' => 0];
foreach ($rows("
    SELECT a.status, COUNT(*) AS n FROM attendance a
    JOIN employees e ON e.employee_id = a.employee_id
    WHERE a.attendance_date = CURDATE() $emp_scope
    GROUP BY a.status
") as $r) {
    if (isset($attendance_today[$r['status']])) $attendance_today[$r['status']] = (int)$r['n'];
}
$attendance_total = array_sum($attendance_today);
$attendance_last = $attendance_total ? null : $one("
    SELECT MAX(a.attendance_date) FROM attendance a
    JOIN employees e ON e.employee_id = a.employee_id
    WHERE a.attendance_date < CURDATE() $emp_scope
");

// ── Coming up: birthdays in the next 30 days, work anniversaries this month ──
$birthdays = [];
foreach ($rows("SELECT e.employee_id, e.first_name, e.last_name, e.date_of_birth FROM employees e WHERE e.status = 'active' AND e.date_of_birth > '1900-01-01' $emp_scope") as $r) {
    $dob = strtotime($r['date_of_birth']);
    $md  = date('m-d', $dob) === '02-29' && !checkdate(2, 29, $year) ? '02-28' : date('m-d', $dob);
    $next = strtotime("$year-$md");
    if ($next < strtotime($today)) {
        $md2 = date('m-d', $dob) === '02-29' && !checkdate(2, 29, $year + 1) ? '02-28' : date('m-d', $dob);
        $next = strtotime(($year + 1) . "-$md2");
    }
    $days = (int)round(($next - strtotime($today)) / 86400);
    if ($days <= 30) $birthdays[] = $r + ['next' => $next, 'days' => $days];
}
usort($birthdays, fn($a, $b) => $a['days'] <=> $b['days']);
$anniversaries = $rows("
    SELECT e.employee_id, e.first_name, e.last_name, e.hire_date, ($year - YEAR(e.hire_date)) AS years
    FROM employees e
    WHERE e.status = 'active' AND MONTH(e.hire_date) = MONTH(CURDATE()) AND YEAR(e.hire_date) < $year $emp_scope
    ORDER BY DAY(e.hire_date)
");

$money = function (float $v): string {
    return htmlspecialchars(bmsCurrencySymbol()) . number_format($v, 0);
};
$statusStyle = [
    'pending' => 'background:#e9ecef;color:#495057', 'approved' => 'background:#0d6efd;color:#fff',
    'rejected' => 'background:#dc3545;color:#fff', 'cancelled' => 'background:#6c757d;color:#fff',
];
$toneStyle = ['danger' => 'background:#dc3545;color:#fff', 'pending' => 'background:#e9ecef;color:#495057', 'soon' => 'background:#cfe2ff;color:#084298'];
?>
<style>
.hrd { font-size: 14px; }
.hrd .hrd-card { background: #fff; border: 1px solid #e3e8f0; border-radius: 14px; padding: 20px 22px; height: 100%; }
.hrd .hrd-card h2 { font-size: 17px; font-weight: 700; margin: 0; }
.hrd .hrd-head { display: flex; justify-content: space-between; align-items: baseline; gap: 8px; flex-wrap: wrap; }
.hrd .hrd-head a { font-size: 13px; font-weight: 600; text-decoration: none; white-space: nowrap; }
.hrd .hrd-ico { width: 40px; height: 40px; border-radius: 10px; background: #e7f0ff; color: #0d6efd; display: inline-flex; align-items: center; justify-content: center; font-size: 20px; flex: 0 0 auto; }
.hrd .hrd-ico.sm { width: 34px; height: 34px; border-radius: 9px; font-size: 17px; }
.hrd .hrd-ico.alert { background: #fde2e4; color: #b02a37; }
.hrd .hrd-muted { color: #5c636a; }
.hrd .hrd-big { font-size: 44px; font-weight: 700; line-height: 1; }
.hrd .hrd-chip { display: inline-block; padding: 4px 10px; border-radius: 999px; font-size: 12px; font-weight: 600; text-decoration: none; }
.hrd .hrd-kpi { display: flex; flex-direction: column; gap: 6px; background: #fff; border: 1px solid #e3e8f0; border-radius: 12px; padding: 16px; height: 100%; color: #212529; text-decoration: none; transition: border-color .15s, box-shadow .15s; }
.hrd .hrd-kpi:hover, .hrd .hrd-row:hover { border-color: #b6ccfe; box-shadow: 0 4px 14px rgba(13,110,253,.08); }
.hrd .hrd-kpi .n { font-size: 28px; font-weight: 700; line-height: 1.1; }
.hrd .hrd-kpi .n.alert { color: #b02a37; }
.hrd .hrd-kpi .l { font-size: 14px; font-weight: 600; }
.hrd .hrd-kpi .s { font-size: 12px; color: #5c636a; }
.hrd .hrd-pay { background: #0d6efd; color: #fff; border-radius: 14px; padding: 20px 22px; height: 100%; display: flex; flex-direction: column; gap: 8px; }
.hrd .hrd-pay .hrd-ico { background: rgba(255,255,255,.18); color: #fff; }
.hrd .hrd-pay a.go { margin-top: auto; align-self: flex-start; background: #fff; color: #0d6efd; font-weight: 600; border-radius: 8px; padding: 10px 14px; text-decoration: none; }
.hrd .hrd-list a.hrd-item { display: flex; align-items: center; gap: 12px; padding: 10px 4px; border-top: 1px solid #eef1f5; color: #212529; text-decoration: none; border-radius: 8px; }
.hrd .hrd-list a.hrd-item:hover { background: #f4f8ff; }
.hrd .hrd-av { width: 36px; height: 36px; border-radius: 50%; background: #e7f0ff; color: #0d6efd; font-size: 13px; font-weight: 700; display: inline-flex; align-items: center; justify-content: center; flex: 0 0 auto; }
.hrd .hrd-item .t { display: block; font-weight: 600; }
.hrd .hrd-item .u { display: block; font-size: 12px; color: #5c636a; }
.hrd .hrd-badge { padding: 3px 9px; border-radius: 999px; font-size: 12px; font-weight: 600; white-space: nowrap; }
.hrd .hrd-bar { height: 10px; background: #e9ecef; border-radius: 5px; overflow: hidden; }
.hrd .hrd-bar > span { display: block; height: 10px; background: #0d6efd; border-radius: 5px; }
.hrd .hrd-dept { display: grid; grid-template-columns: minmax(110px, 210px) minmax(0, 1fr) 36px; gap: 12px; align-items: center; color: #212529; text-decoration: none; padding: 4px; border-radius: 8px; }
.hrd a.hrd-dept:hover { background: #f4f8ff; }
.hrd .hrd-stage { flex: 1; text-align: center; background: #e7f0ff; border-radius: 10px; padding: 10px 4px; }
.hrd .hrd-tile { display: block; background: #e7f0ff; border: 1px solid #b6ccfe; border-radius: 10px; padding: 10px; text-align: center; color: #212529; text-decoration: none; }
.hrd .hrd-tile:hover { background: #cfe2ff; }
.hrd .hrd-tile.zero { background: #fff; border-color: #e3e8f0; color: #5c636a; }
.hrd .hrd-mod { display: flex; align-items: center; gap: 8px; min-height: 44px; padding: 0 12px; border: 1px solid #e3e8f0; border-radius: 10px; color: #212529; text-decoration: none; font-weight: 600; }
.hrd .hrd-mod:hover { border-color: #b6ccfe; background: #f4f8ff; color: #0d6efd; }
.hrd .hrd-mod i { color: #0d6efd; font-size: 17px; }
.hrd .hrd-list a.hrd-item.hrd-act { display: grid; grid-template-columns: minmax(0, 2fr) minmax(0, 1.2fr) auto minmax(80px, auto); gap: 10px; align-items: center; }
@media (min-width: 768px) { .hrd .hrd-scroll { max-height: 440px; overflow-y: auto; } }
@media (max-width: 575.98px) {
  .hrd .hrd-big { font-size: 36px; }
  .hrd .hrd-dept { grid-template-columns: minmax(0, 1fr) 36px; row-gap: 6px; }
  .hrd .hrd-dept .hrd-bar { grid-column: 1 / -1; grid-row: 2; }
  .hrd .hrd-pipe { flex-wrap: wrap; }
  .hrd .hrd-pipe .hrd-stage { flex: 1 1 40%; }
  .hrd .hrd-pipe > i { display: none; }
  .hrd .hrd-list a.hrd-item.hrd-act { grid-template-columns: minmax(0, 1fr) auto; }
  .hrd .hrd-act .hide-sm { display: none; }
}
</style>

<div class="container-fluid mt-4 hrd" style="background:#fff;">
    <!-- Header -->
    <div class="d-flex justify-content-between align-items-end mb-4 flex-wrap gap-2">
        <div>
            <div class="small fw-semibold text-primary text-uppercase" style="letter-spacing:.4px;">Human resources</div>
            <h4 class="mb-0 fw-bold"><i class="bi bi-speedometer2 text-primary me-2"></i>HR Dashboard</h4>
            <div class="hrd-muted small"><?= date('l, j F Y') ?> · figures for <?= $year ?></div>
        </div>
        <div class="d-flex gap-2 flex-wrap">
            <?php if (canView('employees')): ?><a href="<?= getUrl('employees') ?>" class="btn btn-outline-primary"><i class="bi bi-person-badge me-1"></i>Employees</a><?php endif; ?>
            <?php if (canView('leaves')): ?><a href="<?= $h($leavesPendingUrl) ?>" class="btn btn-primary"><i class="bi bi-calendar-check me-1"></i>Leave Requests<?= $kpi_pending_leave ? ' (' . $kpi_pending_leave . ')' : '' ?></a><?php endif; ?>
        </div>
    </div>

    <!-- Row 1: headcount headline + payroll -->
    <div class="row g-3 mb-3">
        <div class="col-12 col-xl-8">
            <div class="hrd-card">
                <div class="row g-4">
                    <div class="col-12 col-md-6">
                        <div class="d-flex align-items-center gap-2">
                            <span class="hrd-ico"><i class="bi bi-people"></i></span>
                            <a href="<?= getUrl('employees') ?>" class="fw-semibold hrd-muted text-decoration-none">Active Employees</a>
                        </div>
                        <div class="hrd-big mt-3"><a href="<?= getUrl('employees') ?>" class="text-reset text-decoration-none"><?= $kpi_total_active ?></a></div>
                        <div class="hrd-muted mt-1">
                            <span><?= $kpi_new_hires ?></span> hired in <?= $year ?> ·
                            <span><?= $kpi_exits_year ?></span> exit<?= $kpi_exits_year === 1 ? '' : 's' ?> recorded ·
                            <a href="<?= getUrl('inactive_employees') ?>" class="text-decoration-none"><span><?= $kpi_inactive ?></span> inactive</a>
                        </div>
                        <div class="d-flex flex-wrap gap-2 mt-3">
                            <?php $chipStyles = ['active' => 'background:#0d6efd;color:#fff', 'contract' => 'background:#cfe2ff;color:#084298', 'probation' => 'background:#e9ecef;color:#495057'];
                            foreach ($type_mix as $k => $n): ?>
                            <span class="hrd-chip" style="<?= $chipStyles[$k] ?? 'background:#e9ecef;color:#495057' ?>"><?= $h($type_labels[$k] ?? caseFormat($k)) ?> <?= (int)$n ?></span>
                            <?php endforeach; ?>
                        </div>
                    </div>
                    <div class="col-12 col-md-6">
                        <div class="small fw-semibold hrd-muted mb-1">Headcount, <?= $h($evp_labels[0] ?? 'Jan') ?> → <?= $h(end($evp_labels) ?: 'now') ?></div>
                        <div style="height:80px;"><canvas id="hrdSpark" aria-label="Headcount by month" role="img"></canvas></div>
                        <?php $gTotal = array_sum($gender_mix); ?>
                        <div class="small fw-semibold hrd-muted mt-3 mb-1">Gender (active)</div>
                        <?php if ($gTotal > 0): ?>
                        <div class="d-flex" style="height:12px;border-radius:6px;overflow:hidden;" role="img" aria-label="<?= (int)$gender_mix['male'] ?> male, <?= (int)$gender_mix['female'] ?> female<?= $gender_mix['other'] ? ', ' . (int)$gender_mix['other'] . ' not set' : '' ?>">
                            <span style="width:<?= round($gender_mix['male'] / $gTotal * 100, 1) ?>%;background:#0d6efd;"></span>
                            <span style="width:<?= round($gender_mix['female'] / $gTotal * 100, 1) ?>%;background:#9ec5fe;"></span>
                            <span style="width:<?= round($gender_mix['other'] / $gTotal * 100, 1) ?>%;background:#dee2e6;"></span>
                        </div>
                        <div class="small hrd-muted mt-1">Male <?= (int)$gender_mix['male'] ?> · Female <?= (int)$gender_mix['female'] ?><?= $gender_mix['other'] ? ' · Not set ' . (int)$gender_mix['other'] : '' ?></div>
                        <?php else: ?>
                        <div class="small hrd-muted">No active employees yet.</div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-12 col-xl-4">
            <div class="hrd-pay">
                <div class="d-flex align-items-center gap-2"><span class="hrd-ico"><i class="bi bi-cash-stack"></i></span><span class="fw-semibold">Payroll Paid (<?= $year ?>)</span></div>
                <div class="hrd-big mt-2" style="font-size:40px;"><?= $money($kpi_payroll_amount) ?></div>
                <div style="color:#e7f0ff;">
                    <?= $kpi_payroll_employees ?> employee<?= $kpi_payroll_employees === 1 ? '' : 's' ?> paid
                    <?php if ($kpi_payroll_amount <= 0): ?> · no payroll run is marked Paid yet this year<?php endif; ?>
                </div>
                <?php if (canView('payroll')): ?><a class="go" href="<?= getUrl('payroll') ?>">Open Payroll <i class="bi bi-arrow-right"></i></a><?php endif; ?>
            </div>
        </div>
    </div>

    <!-- Row 2: KPI cards -->
    <div class="row g-3 mb-3">
        <div class="col-6 col-md-4 col-xl">
            <a class="hrd-kpi" href="<?= $h($leavesPendingUrl) ?>">
                <span class="hrd-ico sm <?= $kpi_pending_leave ? 'alert' : '' ?>"><i class="bi bi-calendar-event"></i></span>
                <span class="n <?= $kpi_pending_leave ? 'alert' : '' ?>"><?= $kpi_pending_leave ?></span>
                <span class="l">Leave Requests Waiting</span>
                <span class="s"><?= $kpi_pending_leave ? ((int)$pending_leave['already_started'] === $kpi_pending_leave ? 'all start dates already passed' : (int)$pending_leave['already_started'] . ' already past their start date') : 'nothing waiting' ?></span>
            </a>
        </div>
        <div class="col-6 col-md-4 col-xl">
            <a class="hrd-kpi" href="#hrd-attention">
                <span class="hrd-ico sm <?= $kpi_probation_overdue ? 'alert' : '' ?>"><i class="bi bi-hourglass-bottom"></i></span>
                <span class="n <?= $kpi_probation_overdue ? 'alert' : '' ?>"><?= $kpi_probation_overdue ?></span>
                <span class="l">Probation Ended, No Decision</span>
                <span class="s">of <?= $kpi_probation ?> on probation</span>
            </a>
        </div>
        <div class="col-6 col-md-4 col-xl">
            <a class="hrd-kpi" href="<?= $h($leavesTodayUrl) ?>">
                <span class="hrd-ico sm"><i class="bi bi-airplane"></i></span>
                <span class="n"><?= $kpi_on_leave ?></span>
                <span class="l">On Leave Today</span>
                <span class="s">approved leave covering today</span>
            </a>
        </div>
        <div class="col-6 col-md-6 col-xl">
            <a class="hrd-kpi" href="<?= $h($hrActionsUrl(['status' => 'pending'])) ?>">
                <span class="hrd-ico sm"><i class="bi bi-person-check"></i></span>
                <span class="n"><?= $kpi_pending_actions ?></span>
                <span class="l">HR Actions Pending</span>
                <span class="s">promotions, transfers, warnings…</span>
            </a>
        </div>
        <div class="col-12 col-md-6 col-xl">
            <a class="hrd-kpi" href="<?= getUrl('recruitment') ?>">
                <span class="hrd-ico sm"><i class="bi bi-person-plus"></i></span>
                <span class="n"><?= $recruitment['open_positions'] ?></span>
                <span class="l">Open Positions</span>
                <span class="s"><?= $recruitment['total_candidates'] ?> candidates · <?= $recruitment['in_interview'] ?> interviewing</span>
            </a>
        </div>
    </div>

    <!-- Row 3: chart + needs attention -->
    <div class="row g-3 mb-3">
        <div class="col-12 col-xl-8">
            <div class="hrd-card d-flex flex-column">
                <div class="hrd-head">
                    <h2><i class="bi bi-graph-up text-primary me-1"></i> Employees vs Payroll — <?= $year ?></h2>
                    <?php if (canView('payroll')): ?><a href="<?= getUrl('payroll') ?>">View Payroll <i class="bi bi-arrow-right"></i></a><?php endif; ?>
                </div>
                <div class="small hrd-muted mt-1">Headcount against payroll paid, month by month. Hover a month for the average cost per employee.</div>
                <?php if (array_sum($evp_payroll) > 0 || array_sum($evp_headcount) > 0): ?>
                <div style="min-height:320px;position:relative;" class="mt-2 flex-grow-1"><canvas id="empVsPayrollChart"></canvas></div>
                <?php else: ?>
                <div class="text-center hrd-muted py-5">No employees or payroll runs recorded yet this year.</div>
                <?php endif; ?>
                <?php if ($inactive_no_exit > 0): ?>
                <div class="small hrd-muted mt-2"><i class="bi bi-info-circle text-primary me-1"></i>
                    <?= $inactive_no_exit ?> inactive employee<?= $inactive_no_exit === 1 ? ' has' : 's have' ?> no exit recorded, so earlier months still count <?= $inactive_no_exit === 1 ? 'them' : 'them' ?>.
                    <?php if (canView('hr_actions')): ?><a href="<?= $h($hrActionsUrl(['type' => 'termination'])) ?>" class="text-decoration-none">Record exits in HR Actions</a><?php endif; ?>
                </div>
                <?php endif; ?>
            </div>
        </div>
        <div class="col-12 col-xl-4">
            <div class="hrd-card" id="hrd-attention">
                <div class="hrd-head">
                    <h2><i class="bi bi-exclamation-circle text-primary me-1"></i> Needs Attention</h2>
                    <?php if ($attentionTotal): ?><span class="hrd-badge" style="background:#dc3545;color:#fff;"><?= $attentionTotal ?></span><?php endif; ?>
                </div>
                <div class="small hrd-muted mt-1">Most urgent first. Each row opens the employee or the request.</div>
                <?php if (!$attentionShown): ?>
                <div class="text-center py-4"><i class="bi bi-check-circle-fill text-primary fs-3 d-block mb-2"></i><span class="hrd-muted">Nothing needs a decision right now.</span></div>
                <?php else: ?>
                <div class="hrd-list hrd-scroll mt-2">
                    <?php foreach ($attentionShown as $a): ?>
                    <a class="hrd-item" href="<?= $h($a['url']) ?>">
                        <span class="hrd-av"><?= $h($initials($a['who'])) ?></span>
                        <span class="flex-grow-1" style="min-width:0;">
                            <span class="t text-truncate"><?= $h($name($a['who'])) ?></span>
                            <span class="u"><?= $h($a['title']) ?> · <?= $h($a['sub']) ?></span>
                        </span>
                        <span class="hrd-badge" style="<?= $toneStyle[$a['tone']] ?>"><?= $h($a['badge']) ?></span>
                    </a>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>
                <div class="d-flex flex-column gap-1 small mt-2 pt-2" style="border-top:1px solid #eef1f5;">
                    <?php if ($kpi_pending_leave > 0): ?>
                    <a href="<?= $h($leavesPendingUrl) ?>" class="text-decoration-none">All <?= $kpi_pending_leave ?> pending leave requests <i class="bi bi-arrow-right"></i></a>
                    <?php endif; ?>
                    <a href="<?= getUrl('employee_contracts') ?>" class="text-decoration-none">Contracts ending in 60 days: <strong><?= count($expiring_contracts) ?></strong> <i class="bi bi-arrow-right"></i></a>
                    <a href="<?= $h($hrActionsUrl(['type' => 'warning', 'status' => 'approved'])) ?>" class="text-decoration-none">Warnings not acknowledged: <strong><?= $pending_ack['warning'] ?></strong> <i class="bi bi-arrow-right"></i></a>
                    <?php if ($pending_ack['complaint'] > 0): ?>
                    <a href="<?= $h($hrActionsUrl(['type' => 'complaint', 'status' => 'approved'])) ?>" class="text-decoration-none">Complaints not acknowledged: <strong><?= $pending_ack['complaint'] ?></strong> <i class="bi bi-arrow-right"></i></a>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>

    <!-- Row 4: departments + recruitment / attendance / coming up -->
    <div class="row g-3 mb-3">
        <div class="col-12 col-xl-7">
            <div class="hrd-card">
                <div class="hrd-head">
                    <h2><i class="bi bi-diagram-2 text-primary me-1"></i> Headcount by Department</h2>
                    <?php if (canView('departments')): ?><a href="<?= getUrl('departments') ?>">Manage Departments <i class="bi bi-arrow-right"></i></a><?php endif; ?>
                </div>
                <?php if ($dept_headcount || $no_department): $maxHeadcount = max(array_merge(array_map('intval', array_column($dept_headcount, 'headcount')), [$no_department, 1])); ?>
                <div class="d-flex flex-column gap-2 mt-3">
                    <?php foreach ($dept_headcount as $d): ?>
                    <div class="hrd-dept">
                        <span class="text-truncate" title="<?= $h(caseFormat($d['department_name'])) ?>"><?= caseFormat($d['department_name']) ?></span>
                        <span class="hrd-bar"><span style="width:<?= round((int)$d['headcount'] / $maxHeadcount * 100) ?>%"></span></span>
                        <strong class="text-end"><?= (int)$d['headcount'] ?></strong>
                    </div>
                    <?php endforeach; ?>
                    <?php if ($no_department > 0): ?>
                    <a class="hrd-dept mt-1 pt-2" style="border-top:1px dashed #dee2e6;" href="<?= getUrl('employees') ?>" title="Open Employees to assign a department">
                        <span class="fw-semibold" style="color:#b02a37;">No department</span>
                        <span class="hrd-bar"><span style="width:<?= round($no_department / $maxHeadcount * 100) ?>%;background:#dc3545;"></span></span>
                        <strong class="text-end" style="color:#b02a37;"><?= $no_department ?></strong>
                    </a>
                    <?php endif; ?>
                </div>
                <?php else: ?>
                <div class="text-center hrd-muted py-5">No active employees yet.</div>
                <?php endif; ?>
            </div>
        </div>
        <div class="col-12 col-xl-5 d-flex flex-column gap-3">
            <div class="hrd-card" style="height:auto;">
                <div class="hrd-head">
                    <h2><i class="bi bi-person-plus text-primary me-1"></i> Recruitment Pipeline</h2>
                    <a href="<?= getUrl('recruitment') ?>">Open <i class="bi bi-arrow-right"></i></a>
                </div>
                <div class="d-flex align-items-center gap-1 mt-3 hrd-pipe">
                    <div class="hrd-stage"><div class="fs-5 fw-bold"><?= $recruitment['open_positions'] ?></div><div class="small hrd-muted">Open</div></div>
                    <i class="bi bi-chevron-right text-secondary" aria-hidden="true"></i>
                    <div class="hrd-stage"><div class="fs-5 fw-bold"><?= $recruitment['total_candidates'] ?></div><div class="small hrd-muted">Candidates</div></div>
                    <i class="bi bi-chevron-right text-secondary" aria-hidden="true"></i>
                    <div class="hrd-stage"><div class="fs-5 fw-bold"><?= $recruitment['in_interview'] ?></div><div class="small hrd-muted">Interviewing</div></div>
                    <i class="bi bi-chevron-right text-secondary" aria-hidden="true"></i>
                    <div class="hrd-stage"><div class="fs-5 fw-bold"><?= $recruitment['hired_year'] ?></div><div class="small hrd-muted">Hired <?= $year ?></div></div>
                </div>
            </div>
            <div class="row g-3 flex-grow-1">
                <div class="col-12 col-sm-6">
                    <div class="hrd-card">
                        <div class="hrd-head"><h2 style="font-size:15px;"><i class="bi bi-clock text-primary me-1"></i> Attendance Today</h2>
                            <?php if (canView('attendance')): ?><a href="<?= getUrl('attendance') ?>">Open <i class="bi bi-arrow-right"></i></a><?php endif; ?></div>
                        <?php if ($attendance_total): ?>
                        <div class="row g-2 mt-2 text-center">
                            <div class="col-6"><div class="fw-bold fs-5"><?= $attendance_today['present'] ?></div><div class="small hrd-muted">Present</div></div>
                            <div class="col-6"><div class="fw-bold fs-5"><?= $attendance_today['late'] ?></div><div class="small hrd-muted">Late</div></div>
                            <div class="col-6"><div class="fw-bold fs-5" style="color:<?= $attendance_today['absent'] ? '#b02a37' : 'inherit' ?>"><?= $attendance_today['absent'] ?></div><div class="small hrd-muted">Absent</div></div>
                            <div class="col-6"><div class="fw-bold fs-5"><?= $attendance_today['half_day'] ?></div><div class="small hrd-muted">Half day</div></div>
                        </div>
                        <?php else: ?>
                        <div class="small hrd-muted mt-2">No attendance recorded today.<?= $attendance_last ? ' Last entry: ' . date('d M Y', strtotime($attendance_last)) . '.' : '' ?></div>
                        <?php endif; ?>
                    </div>
                </div>
                <div class="col-12 col-sm-6">
                    <div class="hrd-card">
                        <h2 style="font-size:15px;"><i class="bi bi-gift text-primary me-1"></i> Coming Up</h2>
                        <?php if (!$birthdays && !$anniversaries): ?>
                        <div class="small hrd-muted mt-2">No birthdays in the next 30 days and no work anniversaries this month.</div>
                        <?php else: ?>
                        <div class="hrd-list mt-1">
                            <?php foreach (array_slice($birthdays, 0, 4) as $b): ?>
                            <a class="hrd-item" href="<?= $h($empUrl($b['employee_id'])) ?>"><span class="hrd-av" style="width:30px;height:30px;font-size:12px;"><?= $h($initials($b)) ?></span>
                                <span style="min-width:0;"><span class="t text-truncate"><?= $h($name($b)) ?></span><span class="u">Birthday <?= $b['days'] === 0 ? 'today' : date('d M', $b['next']) ?></span></span></a>
                            <?php endforeach; ?>
                            <?php foreach (array_slice($anniversaries, 0, 4) as $a): ?>
                            <a class="hrd-item" href="<?= $h($empUrl($a['employee_id'])) ?>"><span class="hrd-av" style="width:30px;height:30px;font-size:12px;"><?= $h($initials($a)) ?></span>
                                <span style="min-width:0;"><span class="t text-truncate"><?= $h($name($a)) ?></span><span class="u"><?= (int)$a['years'] ?> year<?= (int)$a['years'] === 1 ? '' : 's' ?> on <?= date('d M', strtotime($a['hire_date'])) ?></span></span></a>
                            <?php endforeach; ?>
                        </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Row 5: HR actions this year + recent activity -->
    <div class="row g-3 mb-3">
        <div class="col-12 col-xl-5">
            <div class="hrd-card">
                <div class="hrd-head">
                    <h2><i class="bi bi-person-lines-fill text-primary me-1"></i> HR Actions (<?= $year ?>)</h2>
                    <a href="<?= getUrl('hr_actions') ?>">View All <i class="bi bi-arrow-right"></i></a>
                </div>
                <div class="small hrd-muted mt-1">Approved this year. Each tile opens exactly that list.</div>
                <div class="row g-2 mt-1">
                    <?php foreach ($action_types as $t => $label): $n = $action_counts[$t]; ?>
                    <div class="col-4">
                        <a class="hrd-tile <?= $n ? '' : 'zero' ?>" href="<?= $h($hrActionsUrl(['type' => $t, 'status' => 'approved', 'from' => $yearFrom, 'to' => $yearTo])) ?>">
                            <div class="fw-bold fs-5"><?= $n ?></div><div class="small"><?= $h($label) ?></div>
                        </a>
                    </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
        <div class="col-12 col-xl-7">
            <div class="hrd-card">
                <div class="hrd-head">
                    <h2><i class="bi bi-clock-history text-primary me-1"></i> Recent HR Activity</h2>
                    <a href="<?= getUrl('hr_actions') ?>">HR Actions <i class="bi bi-arrow-right"></i></a>
                </div>
                <?php if (!$recent_actions): ?>
                <div class="text-center hrd-muted py-5">No HR actions recorded yet.</div>
                <?php else: ?>
                <div class="hrd-list mt-2">
                    <?php foreach ($recent_actions as $r): ?>
                    <a class="hrd-item hrd-act" href="<?= $h($empUrl($r['employee_id'])) ?>">
                        <span class="d-flex align-items-center gap-2" style="min-width:0;"><span class="hrd-av" style="width:30px;height:30px;font-size:12px;"><?= $h($initials($r)) ?></span><span class="t text-truncate"><?= $h($name($r)) ?></span></span>
                        <span class="hide-sm text-truncate"><?= $h($action_single[$r['event_type']] ?? caseFormat($r['event_type'])) ?><?= trim((string)$r['title']) !== '' ? ' · <span class="hrd-muted">' . $h($r['title']) . '</span>' : '' ?></span>
                        <span class="hrd-badge" style="<?= $statusStyle[$r['status']] ?? 'background:#e9ecef;color:#495057' ?>"><?= $h($r['status']) ?></span>
                        <span class="hide-sm hrd-muted small text-end"><?= date('d M Y', strtotime($r['event_date'])) ?></span>
                    </a>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- HR modules — only those the viewer can open -->
    <div class="hrd-card" style="height:auto;">
        <h2 class="mb-3"><i class="bi bi-grid text-primary me-1"></i> HR Modules</h2>
        <div class="row g-2">
            <?php
            $links = [
                ['employees', 'bi-person-badge', 'Employees'],
                ['hr_actions', 'bi-person-lines-fill', 'HR Actions'],
                ['leaves', 'bi-calendar', 'Leaves'],
                ['attendance', 'bi-clock', 'Attendance'],
                ['payroll', 'bi-cash', 'Payroll'],
                ['employee_contracts', 'bi-file-earmark-text', 'Contracts'],
                ['recruitment', 'bi-person-plus', 'Recruitment'],
                ['hr_performance', 'bi-graph-up-arrow', 'Performance'],
                ['trainings', 'bi-mortarboard', 'Training'],
                ['hr_checklists', 'bi-check2-square', 'Checklists'],
                ['org_chart', 'bi-diagram-3', 'Org Chart'],
                ['departments', 'bi-diagram-2', 'Departments'],
                ['designations', 'bi-person-vcard', 'Designations'],
                ['employment_types', 'bi-person-workspace', 'Employment Types'],
                ['company_calendar', 'bi-calendar-week', 'Working Days & Holidays'],
                ['salary_components', 'bi-sliders', 'Salary Components'],
            ];
            foreach ($links as [$key, $icon, $label]):
                if (!canView($key)) continue;
            ?>
            <div class="col-6 col-md-4 col-lg-3 col-xxl-2">
                <a href="<?= getUrl($key) ?>" class="hrd-mod"><i class="bi <?= $icon ?>"></i><span><?= $h($label) ?></span></a>
            </div>
            <?php endforeach; ?>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
<script>
(function () {
    const CUR = <?= json_encode(trim(bmsCurrencySymbol())) ?>;
    const money = v => v >= 1000000 ? CUR + ' ' + (v / 1000000).toFixed(2) + 'M' : v >= 1000 ? CUR + ' ' + (v / 1000).toFixed(1) + 'K' : CUR + ' ' + Number(v).toLocaleString();
    const labels = <?= json_encode($evp_labels) ?>;
    const headcount = <?= json_encode($evp_headcount) ?>;

    // Headline sparkline — the same headcount series as the main chart
    const spark = document.getElementById('hrdSpark');
    if (spark && headcount.length) {
        new Chart(spark.getContext('2d'), {
            type: 'line',
            data: { labels: labels, datasets: [{ data: headcount, borderColor: '#0d6efd', borderWidth: 2.5, tension: 0.35, fill: false, pointRadius: 0, pointHoverRadius: 4 }] },
            options: { responsive: true, maintainAspectRatio: false, plugins: { legend: { display: false }, tooltip: { callbacks: { label: c => 'Headcount: ' + c.parsed.y } } },
                       scales: { x: { display: false }, y: { display: false, beginAtZero: false } } }
        });
    }

<?php if (array_sum($evp_payroll) > 0 || array_sum($evp_headcount) > 0): ?>
    new Chart(document.getElementById('empVsPayrollChart').getContext('2d'), {
        type: 'line',
        data: {
            labels: labels,
            datasets: [{
                label: 'Payroll Paid (' + CUR + ')',
                data: <?= json_encode($evp_payroll) ?>,
                yAxisID: 'yMoney',
                borderColor: '#052c65',
                backgroundColor: 'rgba(5,44,101,0.06)',
                fill: true, tension: 0.4, borderWidth: 2.5,
                pointRadius: 3, pointHoverRadius: 6, pointBackgroundColor: '#fff', pointBorderColor: '#052c65', pointBorderWidth: 2,
            }, {
                label: 'Headcount',
                data: <?= json_encode($evp_headcount) ?>,
                yAxisID: 'yCount',
                borderColor: '#0d6efd',
                backgroundColor: 'rgba(13,110,253,0.08)',
                fill: true, tension: 0.4, borderWidth: 3,
                pointRadius: 3, pointHoverRadius: 6, pointBackgroundColor: '#fff', pointBorderColor: '#0d6efd', pointBorderWidth: 2,
            }]
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            interaction: { intersect: false, mode: 'index' },
            plugins: {
                legend: { display: true, position: 'top', align: 'end', labels: { usePointStyle: true, boxHeight: 8, font: { size: 12 }, padding: 18 } },
                tooltip: {
                    padding: 12, backgroundColor: 'rgba(17,24,39,0.92)', cornerRadius: 8,
                    callbacks: {
                        label: function (c) { return c.dataset.yAxisID === 'yMoney' ? c.dataset.label + ': ' + money(c.parsed.y) : 'Headcount: ' + c.parsed.y; },
                        afterBody: function (items) {
                            const m = items.find(i => i.dataset.yAxisID === 'yMoney'), n = items.find(i => i.dataset.yAxisID === 'yCount');
                            return (m && n && n.parsed.y > 0 && m.parsed.y > 0) ? ['Avg cost per employee: ' + money(Math.round(m.parsed.y / n.parsed.y))] : [];
                        }
                    }
                }
            },
            scales: {
                yMoney: { beginAtZero: true, position: 'left', ticks: { color: '#5c636a', font: { size: 11 }, maxTicksLimit: 6, precision: 0, callback: v => money(v) }, grid: { color: 'rgba(107,114,128,0.15)' }, border: { display: false } },
                yCount: { beginAtZero: true, position: 'right', ticks: { color: '#5c636a', font: { size: 11 }, precision: 0 }, grid: { display: false }, border: { display: false } },
                x: { ticks: { color: '#5c636a', font: { size: 11 }, maxRotation: 0 }, grid: { display: false }, border: { display: false } }
            }
        }
    });
<?php endif; ?>
})();
</script>
<?php includeFooter(); ?>
