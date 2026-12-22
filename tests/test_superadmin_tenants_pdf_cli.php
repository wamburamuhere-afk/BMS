<?php
/**
 * tests/test_superadmin_tenants_pdf_cli.php — super admin: Download PDF of the tenants
 * list (2026-12-22). User request: in the super admin section, download a list of all
 * tenants as a PDF, with summary cards and a chart, done professionally.
 *
 *   - a Download PDF button beside CSV on app/superadmin/tenants.php
 *   - it lists the tenants the filters and search show, across every page of the table
 *   - six cards, two charts (by plan, last used BMS), the table, the two-line footer
 *   - the table's widths add up to the printable width of A4 landscape
 *
 * Needs no database.   php tests/test_superadmin_tenants_pdf_cli.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$root = dirname(__DIR__);
require_once $root . '/core/superadmin_tenants_report.php';

$pass = 0; $fail = 0;
function ok($c, $m) { global $pass, $fail; if ($c) { $pass++; echo "  ✓ $m\n"; } else { $fail++; echo "  ✗ $m\n"; } }
function section($t) { echo "\n── $t\n"; }
$src = fn(string $f) => (string)file_get_contents($root . '/' . $f);

section('Syntax');
foreach (['core/superadmin_tenants_report.php', 'app/superadmin/tenants.php', 'lang/sw.php'] as $f) {
    $res = shell_exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($root . '/' . $f) . ' 2>&1');
    ok(strpos((string)$res, 'No syntax errors detected') !== false, "$f — no syntax errors");
}
$node = trim((string)shell_exec('command -v node 2>/dev/null'));
if ($node !== '') {
    $res = shell_exec(escapeshellarg($node) . ' --check ' . escapeshellarg($root . '/assets/js/superadmin_tenants_pdf.js') . ' 2>&1; echo "rc=$?"');
    ok(strpos((string)$res, 'rc=0') !== false, 'assets/js/superadmin_tenants_pdf.js — no syntax errors');
}

section('One tenant as plain text');
$now = strtotime('2026-12-22 12:00:00');
$plans = ['pro' => 'Smart BMS Professional'];
$base = [
    'id' => 7, 'company_name' => 'Mwananchi Traders', 'industry' => 'Retail', 'subdomain' => 'mwananchi',
    'status' => 'active', 'plan' => 'pro', 'owner_first_name' => 'Asha', 'owner_last_name' => 'Juma',
    'owner_email' => 'asha@example.co.tz', 'owner_phone' => '+255712000000', 'country' => 'Tanzania',
    'created_at' => '2026-12-03 09:00:00', 'last_active_at' => '2026-12-20 08:00:00',
];
$r = saTenantReportRow($base, $plans, '<span class="badge bg-success"><i class="bi bi-x"></i>Expires 12 Feb 2027 (52d)</span>', $now);
ok($r['id'] === 7 && $r['company'] === 'Mwananchi Traders' && $r['subdomain'] === 'mwananchi', 'id, company and subdomain');
ok($r['plan'] === 'Smart BMS Professional', 'plan shown by its name, not its key');
ok($r['status'] === 'active' && $r['status_text'] === 'Active', 'status code and label');
ok($r['owner'] === 'Asha Juma' && $r['email'] === 'asha@example.co.tz', 'owner name and email');
ok($r['expires'] === 'Expires 12 Feb 2027 (52d)', 'Expires: the page badge as plain text, no HTML');
ok($r['last_active'] === '20 Dec 2026 (2d ago)' && $r['idle_days'] === 2, 'Last active: date and days ago');
ok($r['created'] === '03 Dec 2026' && $r['created_ym'] === '2026-12', 'Created: date and month (for "New this month")');

$r2 = saTenantReportRow(array_merge($base, ['plan' => '', 'last_active_at' => null, 'status' => 'deleted']), $plans, '<span class="text-muted">—</span>', $now);
ok($r2['plan'] === 'No plan' && $r2['plan_key'] === 'blank', 'no plan → "No plan"');
ok($r2['last_active'] === 'Never' && $r2['idle_days'] === null, 'never active → "Never"');
ok($r2['status_text'] === 'Closed' && $r2['expires'] === '-', 'deleted reads "Closed", empty expiry is "-"');
$r3 = saTenantReportRow(array_merge($base, ['plan' => 'smart_pos_lite']), [], '', $now);
ok($r3['plan'] === 'Smart Pos Lite', 'unknown plan key → readable words');
$r4 = saTenantReportRow(array_merge($base, ['last_active_at' => '2026-12-22 09:00:00']), $plans, '', $now);
ok($r4['last_active'] === '22 Dec 2026 (today)', 'active today → "(today)"');

section('Page');
$page = $src('app/superadmin/tenants.php');
ok(strpos($page, 'id="btnDownloadPdf"') !== false && strpos($page, "t('Download PDF')") !== false, 'Download PDF button on the tenants page');
ok(strpos($page, 'btnExportCsv') !== false, 'CSV export still there');
ok(strpos($page, "assets/js/superadmin_tenants_pdf.js") !== false, 'page loads the PDF builder');
ok(strpos($page, "rows({ search: 'applied', order: 'applied' })") !== false && strpos($page, "node.style.display === 'none'") !== false,
   'PDF follows the search and the filters, on every page of the table, in table order');
ok(preg_match("/on\('change', applyFilters\);\s*(\/\/[^\n]*\n\s*)*applyFilters\(\);/", $page) === 1,
   'the default "Open accounts" filter is applied when the page opens');
ok(strpos($page, '#filterStatus') !== false && strpos($page, "L.industry + ': '") !== false, 'the filters in use are named in the heading');
ok(strpos($page, "t('This document was Printed by')") !== false && strpos($page, "t('Powered By BJP Technologies')") !== false,
   'footer wording is the standard print footer\'s');
ok(strpos($page, "Swal.fire({ title: L.preparing") !== false && strpos($page, 'alert(') === false, 'SweetAlert2 while preparing, no browser alert');

section('PDF builder');
$js = $src('assets/js/superadmin_tenants_pdf.js');
ok(strpos($js, "orientation: 'landscape'") !== false && strpos($js, "format: 'a4'") !== false, 'A4 landscape');
foreach (['total', 'active', 'trial', 'suspended', 'closed', 'new_month'] as $k) {
    ok(strpos($js, "L.cards.$k") !== false, "card: $k");
}
ok(strpos($js, 'L.chart_plan') !== false && strpos($js, 'L.chart_activity') !== false, 'two charts: by plan and last used BMS');
ok(strpos($js, "showHead: 'everyPage'") !== false && strpos($js, "rowPageBreak: 'avoid'") !== false, 'headings on every page, rows never split');
preg_match_all("/\\['[a-z_]+', L\\.cols\\.[a-z_]+, (\\d+(?:\\.\\d+)?), '(?:left|center)'\\]/", $js, $m);
ok(count($m[1]) === 11 && abs(array_sum(array_map('floatval', $m[1])) - 277) < 0.01, 'eleven columns, widths add up to 277 mm (A4 landscape less margins)');
ok(strpos($js, 'L.printed_by') !== false && strpos($js, 'R.brand') !== false && strpos($js, "H - 9") !== false && strpos($js, "H - 5.5") !== false,
   'two-line footer on every page: printed by, then Powered By');

section('Swahili');
$sw = include $root . '/lang/sw.php';
foreach (['Tenants Report', 'Tenants by plan', 'Last used BMS', 'Tenants in this report', 'New this month', 'Download PDF', 'No plan'] as $k) {
    ok(isset($sw[$k]) && $sw[$k] !== '', "sw: $k");
}

echo "\n" . ($fail === 0 ? "All $pass checks passed.\n" : "$fail of " . ($pass + $fail) . " checks failed.\n");
exit($fail === 0 ? 0 : 1);
