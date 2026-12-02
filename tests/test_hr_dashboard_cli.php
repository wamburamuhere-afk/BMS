<?php
/**
 * BMS — HR Dashboard guard (HR Overview, layout "Option A").
 *
 * The promise this guards: every number on the dashboard opens a page that shows
 * exactly the rows that number counted, every button opens the place where the
 * action is done, and money comes from the ledger. It checks that by RUNNING the
 * real target pages/APIs with the very filters each link sends and comparing counts.
 *
 * Run:  php tests/test_hr_dashboard_cli.php      Exit 0 = all checks pass.
 */
$root = dirname(__DIR__);
$_SERVER['HTTP_HOST'] = $_SERVER['HTTP_HOST'] ?? 'localhost';
$_SERVER['SCRIPT_NAME'] = '/index.php';
$_SERVER['PHP_SELF'] = '/index.php';

// Sub-process mode: run one page/API as a logged-in user with the given query string.
if (($argv[1] ?? '') === 'run') {
    if (session_status() === PHP_SESSION_NONE) session_start();
    $_SESSION['user_id'] = (int)$argv[2]; $_SESSION['username'] = 'u'; $_SESSION['role_id'] = (int)$argv[3];
    $_SESSION['is_admin'] = ((int)$argv[3] === 1);
    $_GET = json_decode((string)base64_decode($argv[5] ?? ''), true) ?: [];
    // The query string goes in the address too: roots.php rebuilds $_GET from it (clean URLs).
    $_SERVER['QUERY_STRING'] = http_build_query($_GET);
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['REQUEST_URI'] = '/' . basename($argv[4], '.php') . ($_GET ? '?' . $_SERVER['QUERY_STRING'] : '');
    require_once "$root/roots.php";
    if (!$_SESSION['is_admin']) loadUserPermissions((int)$_SESSION['role_id']);
    require "$root/" . $argv[4];
    exit;
}

require_once "$root/roots.php";
global $pdo;

$passes = 0; $failures = 0;
function ok(string $m): void  { global $passes;   $passes++;   echo "  \033[32m✅\033[0m $m\n"; }
function bad(string $m): void { global $failures; $failures++; echo "  \033[31m❌\033[0m $m\n"; }
function head(string $t): void { echo "\n\033[1m── $t ──\033[0m\n"; }
function run(string $file, array $get = [], int $uid = 4, int $rid = 1): string {
    return (string)shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . " run $uid $rid " . escapeshellarg($file) . ' ' . escapeshellarg(base64_encode(json_encode((object)$get))) . ' 2>&1');   // base64: Windows escapeshellarg drops double quotes
}
function api(string $file, array $get = []): array {
    $out = run($file, $get);
    $j = json_decode(substr($out, (int)strpos($out, '{')), true);
    return is_array($j) ? $j : ['_raw' => substr($out, 0, 300)];
}
function noErr(string $h): bool {
    foreach (['Fatal error', 'Parse error', 'Uncaught', 'Unknown column', 'SQLSTATE', 'Call to a member function', 'Call to undefined', 'Undefined array key', 'Undefined variable', 'Warning:', 'Notice:'] as $e) {
        if (stripos($h, $e) !== false) return false;
    }
    return true;
}
/** The href of the first <a> on the dashboard whose visible text matches $re (its query decoded). */
function linkFor(string $html, string $re): ?array {
    if (!preg_match_all('#<a\b[^>]*href="([^"]*)"[^>]*>(.*?)</a>#s', $html, $m, PREG_SET_ORDER)) return null;
    foreach ($m as $a) {
        $text = trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($a[2]), ENT_QUOTES, 'UTF-8')));
        if (preg_match($re, $text, $tm)) {
            $u = html_entity_decode($a[1], ENT_QUOTES, 'UTF-8');
            parse_str((string)parse_url($u, PHP_URL_QUERY), $qs);
            $path = basename((string)parse_url($u, PHP_URL_PATH));
            return ['url' => $u, 'path' => $path, 'qs' => $qs, 'text' => $text, 'm' => $tm];
        }
    }
    return null;
}
function leaveRows(string $html): array {
    preg_match_all('#class="main-leave-row" data-id="(\d+)"#', $html, $m);
    return array_values(array_unique($m[1]));
}

echo "\n\033[1m═══ HR Dashboard ═══\033[0m\n";
$year = (int)date('Y'); $today = date('Y-m-d');

head('1. php -l on the dashboard and every page/API it now links into');
foreach (['app/bms/pos/hr_dashboard.php', 'app/bms/pos/employees.php', 'api/get_employees.php', 'app/bms/pos/leaves.php', 'app/bms/pos/hr_actions.php',
          'api/get_lifecycle_events.php', 'app/bms/pos/employee_contracts.php', 'app/bms/pos/recruitment.php', 'app/bms/pos/payroll.php'] as $f) {
    $out = shell_exec('php -l ' . escapeshellarg("$root/$f") . ' 2>&1');
    (strpos((string)$out, 'No syntax errors') !== false) ? ok("$f lint-clean") : bad("$f: " . trim((string)$out));
}

head('2. Permission + route + menu wiring');
$permId = $pdo->prepare("SELECT permission_id FROM permissions WHERE page_key = ?");
$permId->execute(['hr_dashboard']);
$permId->fetchColumn() ? ok("permission 'hr_dashboard' exists") : bad('permission missing');
strpos((string)file_get_contents("$root/roots.php"), "'hr_dashboard' => POS_DIR") !== false ? ok('route registered') : bad('route missing');
$headerSrc = (string)file_get_contents("$root/header.php");
(strpos($headerSrc, "getUrl('hr_dashboard')") !== false && strpos($headerSrc, "canView('hr_dashboard')") !== false) ? ok('header.php links to hr_dashboard, gated by canView') : bad('menu link missing/ungated');

head('3. Project scope on every scoped query');
$src = (string)file_get_contents("$root/app/bms/pos/hr_dashboard.php");
strpos($src, "scopeFilterSqlNullable('project', 'e')") !== false ? ok('employee queries use the shared scope helper') : bad('employee scope helper missing');
strpos($src, "scopeFilterSqlNullable('project', 'je')") !== false ? ok('ledger queries use the shared scope helper on journal_entries') : bad('ledger scope helper missing');
($n = substr_count($src, '$emp_scope')) >= 15 ? ok("\$emp_scope used $n times") : bad("\$emp_scope used only $n times");
($n = substr_count($src, '$je_scope')) >= 4 ? ok("\$je_scope used $n times") : bad("\$je_scope used only $n times");

head('4. Renders cleanly for admin and for a scoped non-admin role');
$html = run('app/bms/pos/hr_dashboard.php');
noErr($html) ? ok('admin render: no fatal/notice/SQL errors') : bad('admin render errored: ' . substr($html, 0, 400));
strpos($html, 'HR Overview') !== false ? ok('admin render shows the page') : bad('page heading missing');
$rid = (int)$pdo->query("SELECT role_id FROM roles WHERE is_admin = 0 LIMIT 1")->fetchColumn();
if ($rid) {
    $na = run('app/bms/pos/hr_dashboard.php', [], 4, $rid);
    noErr($na) ? ok("non-admin (role #$rid) render: no errors") : bad('non-admin render errored: ' . substr($na, 0, 400));
}
$s0 = strpos($html, '<div class="container-fluid mt-4 hrd"');
$s1 = strpos($html, '<script src="https://cdn.jsdelivr.net/npm/chart.js"');
$dash = ($s0 !== false && $s1 !== false) ? substr($html, $s0, $s1 - $s0) : '';
$dash !== '' ? ok('dashboard body found') : bad('dashboard body not found');
$text = html_entity_decode(preg_replace('/\s+/', ' ', strip_tags($dash)), ENT_QUOTES, 'UTF-8');

head('5. Money comes from the ledger and is shown in full (no M / K)');
$wages = (int)getSetting('default_salaries_expense_account_id', 0);
$nssf  = (int)getSetting('default_nssf_employer_expense_account_id', 0);
$accts = implode(',', array_filter([$wages, $nssf])) ?: '0';
$directCost = (float)$pdo->query("
    SELECT COALESCE(SUM(CASE WHEN jei.type='debit' THEN jei.amount ELSE -jei.amount END),0)
    FROM journal_entry_items jei JOIN journal_entries je ON je.entry_id = jei.entry_id AND je.status = 'posted'
    WHERE jei.account_id IN ($accts) AND YEAR(je.entry_date) = $year
      AND (je.entity_type = 'payroll_accrual' OR (je.entity_type = 'payroll_void'
           AND EXISTS (SELECT 1 FROM journal_entries o WHERE o.entity_type='payroll_accrual' AND o.entity_id = je.entity_id AND o.status='posted')))")->fetchColumn();
$cur = trim(bmsCurrencySymbol());
$costTxt = $cur . ' ' . number_format($directCost, 0);
strpos($text, "Salary cost $year $costTxt") !== false ? ok("Salary cost card = $costTxt (posted payroll accruals in the ledger)") : bad("Salary cost card does not show $costTxt");
strpos($text, "Total salary cost$costTxt") !== false ? ok('chart summary total = the card') : bad('chart summary total differs from the card');
$directPaid = (float)$pdo->query("SELECT COALESCE(SUM(jei.amount),0) FROM journal_entry_items jei JOIN journal_entries je ON je.entry_id=jei.entry_id AND je.status='posted' WHERE je.entity_type='payroll_payment' AND jei.type='credit' AND YEAR(je.entry_date)=$year")->fetchColumn();
strpos($text, 'Paid to staff ' . $cur . ' ' . number_format($directPaid, 0)) !== false ? ok('Paid to staff = ' . number_format($directPaid, 0) . ' (posted payroll payments)') : bad('Paid to staff figure wrong');
preg_match_all('/' . preg_quote($cur, '/') . '\s*[\d.,]+\s*[MK]\b/', $text, $abbr);
!$abbr[0] ? ok('no money shown as "M"/"K" on the page') : bad('abbreviated amounts found: ' . implode(', ', $abbr[0]));
$js = substr($src, (int)strpos($src, '<script>'));
(strpos($js, "toLocaleString('en-US')") !== false && !preg_match("/1000000|toFixed|'M'|'K'/", $js)) ? ok('chart axis/tooltip print full amounts') : bad('chart still abbreviates amounts');
strpos($src, 'FROM payroll p') === false ? ok('no money read from payroll rows (one-ledger rule)') : bad('payroll table still read for money');

head('6. Staff card — every number opens a list with the same count');
$directActive = (int)$pdo->query("SELECT COUNT(*) FROM employees WHERE status='active'")->fetchColumn();
$all = api('api/get_employees.php', ['length' => 500]);
preg_match('#<a class="n" href="[^"]*">(\d+)</a>#', $dash, $m);
((int)($m[1] ?? -1) === $directActive && (int)($all['recordsFiltered'] ?? -2) === $directActive)
    ? ok("Active staff $directActive = Employees list $directActive") : bad('Active staff vs Employees list: ' . ($m[1] ?? '?') . ' vs ' . ($all['recordsFiltered'] ?? json_encode($all)));
foreach (['Permanent' => 'active', 'Contract' => 'contract', 'Probation' => 'probation'] as $label => $val) {
    $l = linkFor($dash, '/^' . $label . ' (\d+)$/');
    if (!$l) { echo "  — no $label staff, link hidden\n"; continue; }
    $r = api('api/get_employees.php', $l['qs'] + ['length' => 500]);
    ((int)$l['m'][1] === (int)($r['recordsFiltered'] ?? -1) && ($l['qs']['employment_status'] ?? '') === $val)
        ? ok("$label {$l['m'][1]} opens Employees showing {$r['recordsFiltered']}") : bad("$label link mismatch: {$l['m'][1]} vs " . ($r['recordsFiltered'] ?? '?'));
}
$l = linkFor($dash, '/^(\d+) joined in ' . $year . '$/');
$r = $l ? api('api/get_employees.php', $l['qs'] + ['length' => 500]) : [];
($l && (int)$l['m'][1] === (int)($r['recordsFiltered'] ?? -1)) ? ok("{$l['m'][1]} joined in $year = Employees list filtered to joined $year") : bad('joined link mismatch');
foreach (['terminated' => 'termination', 'resigned' => 'resignation'] as $word => $type) {
    $l = linkFor($dash, '/^(\d+) ' . $word . '$/');
    if (!$l) continue;
    $r = api('api/get_lifecycle_events.php', ['event_type' => $l['qs']['type'], 'status' => $l['qs']['status'], 'date_from' => $l['qs']['from'], 'date_to' => $l['qs']['to']]);
    (int)$l['m'][1] === count($r['data'] ?? []) ? ok("{$l['m'][1]} $word = HR Actions list") : bad("$word link mismatch");
}

head('7. Decisions — counts match direct queries and the lists they open');
$od = (int)$pdo->query("SELECT COUNT(*) FROM employees WHERE status='active' AND employment_status='probation' AND probation_end_date > '1900-01-01' AND probation_end_date < CURDATE()")->fetchColumn();
$nd = (int)$pdo->query("SELECT COUNT(*) FROM employees WHERE status='active' AND employment_status='probation' AND (probation_end_date IS NULL OR probation_end_date <= '1900-01-01')")->fetchColumn();
$ls = (int)$pdo->query("SELECT COUNT(*) FROM leaves WHERE status='pending' AND start_date < CURDATE()")->fetchColumn();
$lp = (int)$pdo->query("SELECT COUNT(*) FROM leaves WHERE status='pending'")->fetchColumn();
preg_match('#Decisions overdue</a>\s*<a class="n" href="\#hrd-decisions"[^>]*>(\d+)</a>#', $dash, $m);
(int)($m[1] ?? -1) === $od + $nd + $ls ? ok("Decisions overdue = $od probation + $nd no date + $ls leave past start") : bad('overdue total wrong: ' . ($m[1] ?? '?'));
foreach (['/^Probation ended: (\d+)$/' => $od, '/^No end date: (\d+)$/' => $nd, '/^Probation ending ≤30 days: (\d+)$/' => null] as $re => $want) {
    $l = linkFor($dash, $re);
    if (!$l) { if ($want) bad("missing link $re"); continue; }
    $r = api('api/get_employees.php', $l['qs'] + ['length' => 500]);
    ((int)$l['m'][1] === (int)($r['recordsFiltered'] ?? -1) && ($want === null || (int)$l['m'][1] === $want))
        ? ok("'{$l['text']}' opens Employees showing {$r['recordsFiltered']}") : bad("'{$l['text']}' mismatch: list shows " . ($r['recordsFiltered'] ?? '?'));
}
$l = linkFor($dash, '/^Leave requests: (\d+)$/');
$rowsL = $l ? leaveRows(run('app/bms/pos/leaves.php', $l['qs'])) : [];
($l && (int)$l['m'][1] === $lp && count($rowsL) === $lp) ? ok("Leave requests: $lp opens Leaves showing $lp pending rows") : bad('pending leave link mismatch: ' . count($rowsL) . " rows vs $lp");
if ($ls) {
    $l = linkFor($dash, '/^(\d+) leave$/');
    $rowsS = $l ? leaveRows(run('app/bms/pos/leaves.php', $l['qs'])) : [];
    ($l && (int)$l['m'][1] === $ls && count($rowsS) === $ls) ? ok("'$ls leave' (past start date) opens Leaves showing exactly $ls rows") : bad('started-leave link mismatch: ' . count($rowsS) . " vs $ls");
}
$l = linkFor($dash, '/^Contracts ending ≤60 days: (\d+)$/');
$r = $l ? api('api/get_contracts.php', ['status' => $l['qs']['status'] ?? '', 'expiring_in' => $l['qs']['expiring'] ?? '']) : [];
($l && (int)$l['m'][1] === count($r['data'] ?? [])) ? ok("Contracts ending ≤60 days: {$l['m'][1]} = Contracts list") : bad('contracts link mismatch');
$l = linkFor($dash, '/^HR actions waiting: (\d+)$/');
$r = $l ? api('api/get_lifecycle_events.php', ['status' => 'pending']) : [];
($l && (int)$l['m'][1] === count($r['data'] ?? [])) ? ok("HR actions waiting: {$l['m'][1]} = HR Actions list") : bad('pending actions link mismatch');
preg_match_all('#<div class="it">.*?</div>#s', substr($dash, (int)strpos($dash, 'id="hrd-decisions"')), $rowsD);
$decCount = substr_count(substr($dash, (int)strpos($dash, 'id="hrd-decisions"'), 200000), '<a class="btn2 s"');
$pa = (int)$pdo->query("SELECT COUNT(*) FROM employee_lifecycle_events WHERE status='pending'")->fetchColumn();
$ep = (int)$pdo->query("SELECT COUNT(*) FROM employees WHERE status='active' AND employment_status='probation' AND probation_end_date >= CURDATE() AND DATEDIFF(probation_end_date, CURDATE()) <= 30")->fetchColumn();
$ec = (int)$pdo->query("SELECT COUNT(*) FROM employee_contracts WHERE status='active' AND end_date IS NOT NULL AND end_date >= CURDATE() AND DATEDIFF(end_date, CURDATE()) <= 60")->fetchColumn();
$decCount === $od + $nd + $lp + $pa + $ep + $ec ? ok("decision list has every item ($decCount rows, none cut off)") : bad("decision list rows $decCount vs expected " . ($od + $nd + $lp + $pa + $ep + $ec));

head('8. Today cards');
$onLeave = (int)$pdo->query("SELECT COUNT(DISTINCT employee_id) FROM leaves WHERE status='approved' AND CURDATE() BETWEEN start_date AND end_date")->fetchColumn();
$l = linkFor($dash, '/^On leave today$/');
$rowsT = $l ? leaveRows(run('app/bms/pos/leaves.php', $l['qs'])) : null;
($l && ($l['qs']['on_date'] ?? '') === $today && count($rowsT) === $onLeave) ? ok("On leave today ($onLeave) opens Leaves covering today: " . count($rowsT) . ' rows') : bad('on-leave link mismatch');
$att = (int)$pdo->query("SELECT COUNT(*) FROM attendance WHERE attendance_date = CURDATE()")->fetchColumn();
strpos($text, "Attendance today $att / $directActive") !== false ? ok("Attendance today shows $att of $directActive") : bad('attendance denominator missing/wrong');

head('9. Departments, HR actions and recruitment open the same counts');
$deptLinks = 0; $deptBad = [];
preg_match_all('#<a class="dept" href="([^"]+)"[^>]*>.*?<b>(\d+)</b>#s', $dash, $dm, PREG_SET_ORDER);
foreach ($dm as $d) {
    parse_str((string)parse_url(html_entity_decode($d[1]), PHP_URL_QUERY), $qs);
    $r = api('api/get_employees.php', $qs + ['length' => 500]);
    $deptLinks++;
    if ((int)$d[2] !== (int)($r['recordsFiltered'] ?? -1)) $deptBad[] = ($qs['department'] ?? '?') . ": {$d[2]} vs " . ($r['recordsFiltered'] ?? '?');
}
($deptLinks && !$deptBad) ? ok("$deptLinks department bars each open Employees with the same count") : bad('department mismatch: ' . implode('; ', $deptBad));
$sumDept = array_sum(array_map(fn($d) => (int)$d[2], $dm));
$sumDept === $directActive ? ok("department bars add up to all active staff ($directActive)") : bad("department bars add to $sumDept, not $directActive");
foreach (['promotion','demotion','transfer','award','warning','complaint','resignation','termination','leadership'] as $t) {
    $n = (int)$pdo->query("SELECT COUNT(*) FROM employee_lifecycle_events WHERE status='approved' AND event_type='$t' AND YEAR(event_date)=$year")->fetchColumn();
    if (!$n) continue;
    preg_match('#<a class="tile" href="([^"]+)"><b>(\d+)</b>#', substr($dash, (int)strpos($dash, 'type=' . $t . '&amp;status=approved') - 200), $tm);
    $r = api('api/get_lifecycle_events.php', ['event_type' => $t, 'status' => 'approved', 'date_from' => "$year-01-01", 'date_to' => "$year-12-31"]);
    ((int)($tm[2] ?? -1) === $n && count($r['data'] ?? []) === $n) ? ok("HR action tile '$t' = $n = HR Actions list") : bad("tile '$t' mismatch");
}
$l = linkFor($dash, '/^Warnings not acknowledged: (\d+)$/');
$r = $l ? api('api/get_lifecycle_events.php', ['event_type' => 'warning', 'status' => 'approved', 'ack' => $l['qs']['ack'] ?? '']) : [];
($l && ($l['qs']['ack'] ?? '') === 'no' && (int)$l['m'][1] === count($r['data'] ?? [])) ? ok("Warnings not acknowledged: {$l['m'][1]} = HR Actions list (ack=no)") : bad('warnings link mismatch');
$open = (int)$pdo->query("SELECT COUNT(*) FROM job_openings WHERE status='open'")->fetchColumn();
$cands = (int)$pdo->query("SELECT COUNT(*) FROM candidates WHERE status='active'")->fetchColumn();
if ($open || $cands) {
    $l = linkFor($dash, '/^Interviewing: (\d+)$/');
    $r = $l ? api('api/get_candidates.php', ['stage' => $l['qs']['stage'] ?? '']) : [];
    ($l && (int)$l['m'][1] === count($r['data'] ?? [])) ? ok('Interviewing = Candidates list at stage interview') : bad('interviewing link mismatch');
} else {
    linkFor($dash, '/^Post a job$/') ? ok('no open positions → "Post a job" opens the New Opening form') : bad('Post a job link missing');
}

head('10. Every link is a real route, a real record and a filter the page reads');
preg_match_all('#href="([^"]+)"#', $dash, $hm);
$routes = array_keys($GLOBALS['routes'] ?? []);
$allowed = [
    'employees' => ['employment_status', 'probation', 'department', 'joined_year', 'edit_id', 'action'],
    'employee_details' => ['id'], 'leave_details' => ['id'],
    'leaves' => ['status', 'start_date', 'end_date', 'on_date'],
    'hr_actions' => ['type', 'status', 'from', 'to', 'ack', 'action'],
    'employee_contracts' => ['status', 'expiring'],
    'recruitment' => ['openings', 'tab', 'stage', 'action'],
    'payroll' => ['period', 'action'], 'attendance' => ['date', 'status'],
];
$badL = []; $checked = 0;
foreach (array_unique(array_map(fn($u) => html_entity_decode($u, ENT_QUOTES), $hm[1])) as $u) {
    if (in_array($u, ['#hrd-chart', '#hrd-decisions'], true)) { $checked++; continue; }
    if ($u === '#' || $u === '') { $badL[] = "empty link '$u'"; continue; }
    $path = basename((string)parse_url($u, PHP_URL_PATH));
    if (!preg_match('#^[a-z_]+$#', $path)) continue;
    $checked++;
    if (!in_array($path, $routes, true)) { $badL[] = "no route '$path'"; continue; }
    parse_str((string)parse_url($u, PHP_URL_QUERY), $qs);
    foreach (array_keys($qs) as $k) if (!in_array($k, $allowed[$path] ?? [], true)) $badL[] = "$path?$k is not read by that page";
    if ($path === 'employee_details' && !(int)$pdo->query('SELECT COUNT(*) FROM employees WHERE employee_id = ' . (int)($qs['id'] ?? 0))->fetchColumn()) $badL[] = "employee_details?id={$qs['id']} missing";
    if ($path === 'employees' && isset($qs['edit_id']) && !(int)$pdo->query('SELECT COUNT(*) FROM employees WHERE employee_id = ' . (int)$qs['edit_id'])->fetchColumn()) $badL[] = "employees?edit_id={$qs['edit_id']} missing";
    if ($path === 'leave_details' && $pdo->query('SELECT status FROM leaves WHERE leave_id = ' . (int)($qs['id'] ?? 0))->fetchColumn() !== 'pending') $badL[] = "leave_details?id={$qs['id']} is not a pending leave";
}
!$badL ? ok("$checked links checked: real routes, real records, filters the target reads") : bad('broken links: ' . implode('; ', array_slice(array_unique($badL), 0, 6)));

head('11. Target pages really read those filters / open those forms');
$chk = [
    'api/get_employees.php'           => ["'employment_status'", "'probation'", "'department'", "'joined_year'"],
    'app/bms/pos/employees.php'       => ['EMP_LINK_FILTER', "urlParams.get('edit_id')", "action === 'new'"],
    'app/bms/pos/leaves.php'          => ["\$_GET['on_date']", "start_date <= ? AND end_date >= ?"],
    'app/bms/pos/hr_actions.php'      => ["['type', 'status', 'ack']", "qs.get('action') === 'new'", 'id="f_ack"'],
    'api/get_lifecycle_events.php'    => ["\$_GET['ack']", 'acknowledged_at IS NULL'],
    'app/bms/pos/employee_contracts.php' => ["['expiring', '#f_expiring']", 'expiring_in:'],
    'app/bms/pos/recruitment.php'     => ["RC_QS.get('openings')", "RC_QS.get('tab')", "RC_QS.get('action') === 'new_opening'"],
    'app/bms/pos/payroll.php'         => ['$periodOptions', "get('action') === 'process'"],
];
foreach ($chk as $f => $needles) {
    $s = (string)file_get_contents("$root/$f");
    $miss = array_filter($needles, fn($n) => strpos($s, $n) === false);
    !$miss ? ok("$f handles the dashboard's links") : bad("$f is missing: " . implode(', ', $miss));
}
$old = sprintf('%04d-%02d', $year - 1, 1);
strpos(run('app/bms/pos/payroll.php', ['period' => $old]), '<option value="' . $old . '" selected') !== false
    ? ok("Payroll opened with ?period=$old really selects that month") : bad("Payroll does not select ?period=$old");

head('12. Chart');
strpos($src, "type: 'line'") !== false ? ok('line chart') : bad('no line chart');
(strpos($src, "type: 'bar'") === false && strpos($src, "type: 'doughnut'") === false) ? ok('no bar/doughnut chart') : bad('bar or doughnut chart present');
(strpos($src, "yAxisID: 'yMoney'") !== false && strpos($src, "yAxisID: 'yCount'") !== false) ? ok('money and headcount on separate axes') : bad('dual axis missing');
preg_match("/label: 'Headcount',\s*data: \[([\d,]*)\]/", $html, $hc);
$ser = !empty($hc[1]) ? array_map('intval', explode(',', $hc[1])) : [];
($ser && end($ser) === $directActive && count($ser) === (int)date('n')) ? ok("headcount line ends at live Active staff ($directActive), one point per month so far") : bad('headcount series wrong');
preg_match("/label: 'Salary cost',\s*data: \[([^\]]*)\]/", $html, $cs);
$costSer = !empty($cs[1]) ? array_map('floatval', explode(',', $cs[1])) : [];
abs(array_sum($costSer) - $directCost) < 1 ? ok('salary cost line adds up to the card total') : bad('salary cost series does not add up to the card');
strpos($src, "'?period=' + encodeURIComponent(periods[items[0].index])") !== false ? ok('clicking a month opens payroll?period=YYYY-MM') : bad('chart click does not open the month');

head('13. Look (ui-constants.md)');
strpos($src, '#d1e7dd') === false ? ok('no green cards') : bad('green card colour present');
(strpos($src, '#e7f0ff') !== false && strpos($src, '#b6ccfe') !== false) ? ok('BMS blue stat colours used') : bad('blue stat colours missing');

echo "\n\033[1m═══ Result ═══\033[0m\n";
if ($failures === 0) { echo "\033[32m✅ All $passes checks passed.\033[0m\n"; exit(0); }
echo "\033[31m❌ $failures check(s) failed, $passes passed.\033[0m\n";
exit(1);
