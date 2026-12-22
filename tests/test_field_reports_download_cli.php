<?php
/**
 * tests/test_field_reports_download_cli.php — Customer Visits: the downloadable report
 * (2026-12-22). User request: a Download button on the visits page; the report shows
 *   - five cards: People visited, Business cards given, Trainings given, Trial links given,
 *     Invoiced after trial (was "Joined" until the user's follow-up the same day)
 *   - a chart per staff member: customers visited, invoiced after trial, follow-ups done
 *   - below it, the visits table with the visits page's own columns
 * in both the print page and the downloadable PDF, with the one-line print footer.
 *
 * Runs the real endpoints in their own PHP process as a forged user
 * (tests/helpers/field_reports_request.php). Needs a database with an admin and two
 * active non-admin users. Every row it writes is removed at the end.
 *
 *   php tests/test_field_reports_download_cli.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../roots.php';
require_once ROOT_DIR . '/core/field_reports.php';
require_once ROOT_DIR . '/core/field_reports_schema.php';
require_once ROOT_DIR . '/core/field_reports_report.php';

$pass = 0; $fail = 0;
function ok($c, $m) { global $pass, $fail; if ($c) { $pass++; echo "  ✓ $m\n"; } else { $fail++; echo "  ✗ $m\n"; } }
function section($t) { echo "\n── $t\n"; }
function call(string $endpoint, int $uid, bool $admin, array $params = []): array
{
    $args = [PHP_BINARY, __DIR__ . '/helpers/field_reports_request.php', $endpoint, (string)$uid, $admin ? '1' : '0',
             json_encode(['view' => true, 'create' => true, 'edit' => true, 'delete' => true]), 'GET', json_encode($params),
             json_encode(['field_reports' => true])];
    $proc = proc_open($args, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, ROOT_DIR);
    $out = stream_get_contents($pipes[1]); $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]); proc_close($proc);
    $code = preg_match('/HTTP_CODE=(\d+)/', $err, $m) ? (int)$m[1] : 0;
    if (preg_match('/(Fatal error|Warning|Uncaught)/', $err . $out, $w)) echo "    ! PHP said '{$w[1]}' in $endpoint\n";
    return [$code, $out, json_decode($out, true)];
}

$root = dirname(__DIR__);
$src = fn(string $f) => (string)file_get_contents($root . '/' . $f);

section('Source');
foreach (['core/field_reports_report.php', 'app/bms/field_reports/field_report_print.php', 'app/bms/field_reports/field_visits.php',
          'api/field_reports/report_data.php', 'includes/field_reports/report_share.php', 'lang/sw.php'] as $f) {
    $res = shell_exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($root . '/' . $f) . ' 2>&1');
    ok(strpos((string)$res, 'No syntax errors detected') !== false, "$f — no syntax errors");
}
$page = $src('app/bms/field_reports/field_visits.php');
ok(strpos($page, 'id="btnDownloadReport" data-frs="download"') !== false, 'visits page: a Download report button next to the Report menu');
$kit = $src('includes/field_reports/report_share.php');
ok(strpos($kit, 'd.cards.forEach') !== false && strpos($kit, 'd.summary') === false, 'PDF: the five cards (no old 7-box summary)');
ok(strpos($kit, 'function drawChart(') !== false && strpos($kit, 'drawChart(doc, d.chart') !== false, 'PDF: the per-staff chart');
ok(strpos($kit, "sep = '|'") === false && strpos($kit, "doc.text(c(d.brand), W / 2, H - 6, { align: 'center' });") !== false, 'PDF: the standard two-line footer ("Printed by …", then "Powered By …" under it)');
$pp = $src('app/bms/field_reports/field_report_print.php');
ok(strpos($pp, 'flex-direction: row !important') === false && strpos($pp, 'p.brand::before') === false && strpos($pp, "print_footer_css.php") !== false, 'print page: the standard two-line footer (shared print_footer_css.php, no one-line override)');
$sw = require $root . '/lang/sw.php';
foreach (['Download report', 'Invoiced after trial', 'Customers visited, invoiced after trial and follow-ups by staff', 'Customers visited', 'Follow-ups done', 'Customers visited, joined and follow-ups by staff', 'No visits or follow-ups for this period.'] as $k)
    ok(!empty($sw[$k]), "sw has '$k'");

section('Pure helpers');
$cols = frReportPrintColumns(true, true);
ok(array_keys($cols) === ['sno', 'date', 'time', 'staff', 'location', 'client', 'phone', 'business', 'services', 'card', 'trial', 'training', 'interest', 'follow_up'],
   'print/PDF table = the visits page columns (S/No … Follow-up)');
ok(array_keys(frReportPrintColumns(false, false)) === ['sno', 'time', 'location', 'client', 'phone', 'business', 'services', 'card', 'trial', 'training', 'interest', 'follow_up'],
   'one person, one day: no Date or Staff column (both are in the heading)');
ok(isset(frReportColumns(true, true)['notes']) && isset(frReportColumns(true, true)['joined']), 'Excel export columns unchanged (Joined + Notes kept)');
$cards = frReportCards(['visits' => 9, 'people' => 7, 'places' => 5, 'cards' => 5, 'trials' => 4, 'trainings' => 3, 'joined' => 2], 1);
ok(array_keys($cards) === ['People visited', 'Business cards given', 'Trainings given', 'Trial links given', 'Invoiced after trial'] && array_values($cards) === [7, 5, 3, 4, 1],
   'cards in the order asked for, with the right numbers');
$v = fn($uid, $name, $phone, $joined) => ['user_id' => $uid, 'staff_name' => $name, 'phone_normalized' => $phone, 'client_name' => 'c' . $phone,
     'location' => 'x', 'gave_business_card' => 0, 'gave_trial_link' => 0, 'gave_training' => 0, 'joined' => $joined];
$chart = frReportStaffChart([$v(1, 'Asha', '1', 1), $v(1, 'Asha', '1', 1), $v(1, 'Asha', '2', 0), $v(2, 'Baraka', '3', 0)],
                            [2 => ['staff_name' => 'Baraka', 'count' => 4], 9 => ['staff_name' => 'Zuhura', 'count' => 1]], [1 => 1]);
ok($chart === [
    ['staff_name' => 'Asha', 'visited' => 2, 'invoiced' => 1, 'follow_ups' => 0],
    ['staff_name' => 'Baraka', 'visited' => 1, 'invoiced' => 0, 'follow_ups' => 4],
    ['staff_name' => 'Zuhura', 'visited' => 0, 'invoiced' => 0, 'follow_ups' => 1],
], 'chart: a client counted once; invoiced and follow-ups per staff; staff with only follow-ups still listed');

// ── Fixtures ────────────────────────────────────────────────────────────
$adminId = (int)$pdo->query("SELECT u.user_id FROM users u JOIN roles r ON r.role_id = u.role_id WHERE r.is_admin = 1 AND u.is_active = 1 ORDER BY u.user_id LIMIT 1")->fetchColumn();
$staff = $pdo->query("SELECT u.user_id FROM users u JOIN roles r ON r.role_id = u.role_id WHERE r.is_admin = 0 AND u.is_active = 1 ORDER BY u.user_id LIMIT 2")->fetchAll(PDO::FETCH_COLUMN);
[$A, $B] = array_map('intval', $staff + [0, 0]);
if (!$adminId || !$A || !$B) { echo "\nNeed one admin and two active non-admin users — database part skipped.\n\n$pass passed, $fail failed\n"; exit($fail ? 1 : 0); }
fieldReportsEnsureSchema($pdo);

$tag = 'FRDL-' . bin2hex(random_bytes(3));
$d1 = date('Y-m-d', strtotime('-6 days')); $d2 = date('Y-m-d', strtotime('-5 days'));
$daysBefore = $pdo->query("SELECT day_id FROM field_report_days")->fetchAll(PDO::FETCH_COLUMN);
$ins = $pdo->prepare("INSERT INTO field_visits (user_id, visit_date, visit_time, client_name, client_phone, phone_normalized, location, business_type,
                      gave_business_card, gave_trial_link, gave_training, interest, joined, status, created_by, created_at)
                      VALUES (?, ?, '10:00', ?, ?, ?, ?, 'retail', ?, ?, ?, 'interested', ?, 'active', ?, NOW())");
$mk = function (int $uid, string $date, string $who, string $phone, int $card, int $trial, int $training, int $joined) use ($ins, $pdo, $tag): int {
    $ins->execute([$uid, $date, "$who $tag", $phone, '255' . substr($phone, 1), "Kariakoo $tag", $card, $trial, $training, $joined, $uid]);
    return (int)$pdo->lastInsertId();
};
$fu = $pdo->prepare("INSERT INTO field_visit_follow_ups (visit_id, due_date, status, done_at, done_by, created_by) VALUES (?, ?, ?, ?, ?, ?)");

$custIds = []; $invIds = [];
$cust = function (string $name, string $phone) use ($pdo, $tag, &$custIds): int {
    $pdo->prepare("INSERT INTO customers (customer_name, phone, status) VALUES (?, ?, 'active')")->execute(["$name $tag", $phone]);
    return $custIds[] = (int)$pdo->lastInsertId();
};
$inv = function (int $cid, string $date, string $status) use ($pdo, $tag, &$invIds): int {
    $pdo->prepare("INSERT INTO invoices (invoice_number, customer_id, invoice_date, status, grand_total, paid_amount) VALUES (?, ?, ?, ?, 100000, 0)")
        ->execute(['T' . $tag . '-' . count($invIds), $cid, $date, $status]);
    return $invIds[] = (int)$pdo->lastInsertId();
};

try {
    $a1 = $mk($A, $d1, 'Mama Neema', '0712990001', 1, 1, 0, 1);
    $a2 = $mk($A, $d2, 'Mama Neema again', '0712990001', 0, 1, 1, 1);   // same client: counted once
    $a3 = $mk($A, $d2, 'Juma Hardware', '0712990002', 1, 0, 0, 0);
    $b1 = $mk($B, $d1, 'Tumaini Wholesale', '0712990003', 1, 1, 1, 0);
    $a4 = $mk($A, $d2, 'Upendo Salon', '0712990004', 0, 1, 0, 0);
    $a5 = $mk($A, $d2, 'Zawadi Fashion', '', 0, 1, 0, 0);               // no phone: linked customer only
    // Mama Neema: customer by phone (+255 form), unpaid invoice AFTER the trial → counts (twice visited, once counted)
    $inv($cust('Mama Neema Ltd', '+255 712 990 001'), $d2, 'sent');
    // Tumaini (B): invoice BEFORE the trial and a draft after → does not count
    $cT = $cust('Tumaini Ltd', '0712990003');
    $inv($cT, date('Y-m-d', strtotime('-30 days')), 'paid'); $inv($cT, $d2, 'draft');
    // Upendo: only a cancelled invoice → does not count
    $inv($cust('Upendo Ltd', '0712990004'), $d2, 'cancelled');
    // Zawadi: no phone, but the visit is linked to its customer ("Make real customer") → counts
    $cZ = $cust('Zawadi Ltd', '0699000000');
    $pdo->prepare("UPDATE field_visits SET customer_id = ? WHERE visit_id = ?")->execute([$cZ, $a5]);
    $inv($cZ, $d2, 'partial');
    // Juma Hardware: invoiced, but no trial link was given → does not count
    $inv($cust('Juma Hardware Ltd', '0712990002'), $d2, 'sent');
    $fu->execute([$a3, $d2, 'done', "$d2 15:00:00", $A, $A]);
    $fu->execute([$a1, $d2, 'done', "$d2 16:00:00", $A, $A]);
    $fu->execute([$a3, $d2, 'pending', null, null, $A]);                                        // not done: not counted
    $fu->execute([$b1, $d1, 'done', date('Y-m-d', strtotime('-20 days')) . ' 09:00:00', $B, $B]);  // outside the dates: not counted
    $range = ['date_from' => $d1, 'date_to' => $d2];

    section('Follow-ups done (per staff, in the dates, own scope)');
    $_SESSION['user_id'] = $A; $_SESSION['is_admin'] = false;
    $f = frFollowUpsDone($pdo, $d1, $d2, $A);
    ok(($f[$A]['count'] ?? 0) === 2 && count($f) === 1, 'A: 2 follow-ups done in the dates (pending and out-of-range ones left out)');

    section('Invoiced after trial');
    $_SESSION['user_id'] = $A; $_SESSION['is_admin'] = false;
    $res = frInvoicedAfterTrial($pdo, frFetchVisits($pdo, $d1, $d2, $A));
    ok(count($res['clients']) === 2 && ($res['by_staff'][$A] ?? 0) === 2, 'A: 2 clients (Mama Neema once, Zawadi by linked customer)');
    ok(isset($res['visit_ids'][$a1], $res['visit_ids'][$a2], $res['visit_ids'][$a5]) && !isset($res['visit_ids'][$a3]) && !isset($res['visit_ids'][$a4]),
       'unpaid invoice counts; cancelled or no trial link does not');
    $_SESSION['user_id'] = $B;
    $res = frInvoicedAfterTrial($pdo, frFetchVisits($pdo, $d1, $d2, $B));
    ok($res['clients'] === [], 'B: an invoice before the trial, or a draft, does not count');
    $_SESSION['user_id'] = $A;

    section('PDF data (report_data.php)');
    [$c, , $j] = call('api/field_reports/report_data.php', $A, false, $range + ['lang' => 'en']);
    ok($c === 200 && !empty($j['success']), 'answers');
    ok(array_column($j['cards'] ?? [], 1) === [4, 2, 1, 4, 2], 'cards: 4 people, 2 cards, 1 training, 4 trial links, 2 invoiced after trial');
    ok(($j['chart']['rows'] ?? null) === [[frReportSubject($pdo, $A), 4, 2, 2]], 'chart: A — 4 customers visited, 2 invoiced after trial, 2 follow-ups');
    ok(($j['chart']['labels']['follow_ups'] ?? '') === 'Follow-ups done', 'chart legend labels');
    $keys = array_column($j['columns'] ?? [], 'key');
    ok(!in_array('notes', $keys, true) && !in_array('joined', $keys, true) && in_array('follow_up', $keys, true), 'table: no Notes/Joined columns; Follow-up kept');
    $flat = json_encode($j['rows'] ?? [], JSON_UNESCAPED_UNICODE);
    ok(strpos($flat, "Mama Neema $tag (Invoiced)") !== false && strpos($flat, "Zawadi Fashion $tag (Invoiced)") !== false && strpos($flat, "Juma Hardware $tag (Invoiced)") === false,
       'counted visits are marked "(Invoiced)" after the name');
    ok(strpos(json_encode($j['rows'] ?? []), "Tumaini Wholesale $tag") === false, "A never sees B's visits");

    section('Admin: all staff, only submitted days');
    [, , $j] = call('api/field_reports/report_data.php', $adminId, true, $range + ['lang' => 'en']);
    $names = array_column($j['chart']['rows'] ?? [], 0);
    ok(!in_array(frReportSubject($pdo, $A), $names, true), 'before A submits, A is not in the admin chart');
    $sub = $pdo->prepare("INSERT INTO field_report_days (user_id, report_date, submitted_at) VALUES (?, ?, NOW())");
    foreach ([[$A, $d1], [$A, $d2], [$B, $d1]] as [$u, $d]) $sub->execute([$u, $d]);
    [, , $j] = call('api/field_reports/report_data.php', $adminId, true, $range + ['lang' => 'sw']);
    $byName = [];
    foreach ($j['chart']['rows'] ?? [] as $r) $byName[$r[0]] = array_slice($r, 1);
    ok(($byName[frReportSubject($pdo, $A)] ?? null) === [4, 2, 2] && ($byName[frReportSubject($pdo, $B)] ?? null) === [1, 0, 0], 'after submitting: A 4/2/2, B 1/0/0 (B\'s old follow-up is outside the dates)');
    ok(($j['cards'][4][0] ?? '') === 'Waliotolewa ankara baada ya majaribio' && ($j['chart']['labels']['invoiced'] ?? '') === 'Waliotolewa ankara baada ya majaribio', 'Swahili card and legend');

    section('Print page');
    [$c, $html] = call('app/bms/field_reports/field_report_print.php', $adminId, true, $range + ['lang' => 'en']);
    ok($c === 200, 'renders (200)');
    ok(substr_count($html, '<div><b>') === 5 && strpos($html, '<span>People visited</span>') !== false && strpos($html, '<span>Invoiced after trial</span>') !== false, 'five cards');
    ok(strpos($html, 'class="fr-chart-svg"') !== false && substr_count($html, '<rect ') === 4, 'per-staff chart drawn as SVG bars');
    ok(strpos($html, 'Customers visited, invoiced after trial and follow-ups by staff') !== false && strpos($html, 'Follow-ups done') !== false, 'chart title and legend');
    ok(strpos($html, 'class="k-notes') === false && strpos($html, 'class="k-joined') === false && strpos($html, 'class="k-follow_up') !== false, 'table: page columns, no Notes/Joined');
    ok(strpos($html, '>Date<') !== false && strpos($html, '>Staff<') !== false, 'all staff, several days: Date and Staff columns');
    ok(strpos($html, "Mama Neema $tag (Invoiced)") !== false, 'counted client marked in the table');
    [, $empty] = call('app/bms/field_reports/field_report_print.php', $A, false, ['date_from' => date('Y-m-d', strtotime('-40 days')), 'date_to' => date('Y-m-d', strtotime('-40 days')), 'lang' => 'sw']);
    ok(strpos($empty, 'Hakuna ziara wala ufuatiliaji kwa kipindi hiki.') !== false, 'no visits: the chart says so (sw)');
} finally {
    $pdo->exec("DELETE f FROM field_visit_follow_ups f JOIN field_visits v ON v.visit_id = f.visit_id WHERE v.client_name LIKE " . $pdo->quote("%$tag%"));
    $pdo->prepare("DELETE FROM field_visits WHERE client_name LIKE ?")->execute(["%$tag%"]);
    if ($invIds) $pdo->exec("DELETE FROM invoices WHERE invoice_id IN (" . implode(',', $invIds) . ")");
    if ($custIds) $pdo->exec("DELETE FROM customers WHERE customer_id IN (" . implode(',', $custIds) . ")");
    $pdo->prepare("DELETE FROM field_report_days WHERE user_id IN (?, ?)" . ($daysBefore ? ' AND day_id NOT IN (' . implode(',', array_map('intval', $daysBefore)) . ')' : ''))
        ->execute([$A, $B]);
    $left = (int)$pdo->query("SELECT COUNT(*) FROM field_visits WHERE client_name LIKE " . $pdo->quote("%$tag%"))->fetchColumn();
    echo "\nCleanup: " . ($left === 0 ? 'all test rows removed' : "$left rows LEFT BEHIND") . "\n";
}

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
