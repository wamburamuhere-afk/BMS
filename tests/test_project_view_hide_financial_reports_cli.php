<?php
/**
 * BMS — Project details page: Financial Summary and Budget Analysis hidden for now (2026-12-13).
 *
 * The Reports menu's "Financial Summary" section (its header and the Financial
 * Summary and Budget Analysis buttons) is behind $pvShowFinancialReports,
 * set to false until those reports are ready. Setting it to true brings the
 * section back unchanged; the functions and report pages stay in place.
 *
 * Run: php tests/test_project_view_hide_financial_reports_cli.php   Exit 0 = pass.
 */
$root = dirname(__DIR__);
$passes = 0; $failures = 0;
function ok(bool $c, string $m): void { global $passes, $failures; if ($c) { $passes++; echo "  ✅ $m\n"; } else { $failures++; echo "  ❌ $m\n"; } }

$pv = (string) file_get_contents("$root/app/bms/operations/project_view.php");
ok(strpos($pv, '$pvShowFinancialReports = false;') !== false, 'the section is switched off with $pvShowFinancialReports = false');
$if = strpos($pv, 'if ($pvShowFinancialReports): ?>');
$end = $if === false ? false : strpos($pv, '<?php endif; ?>', $if);
$block = ($if !== false && $end !== false) ? substr($pv, $if, $end - $if) : '';
foreach (["onclick=\"generateFinancialReport()\"", "onclick=\"generateBudgetReport()\"", "<?= t('Budget Analysis') ?>", 'dropdown-header text-uppercase small fw-bold text-info'] as $needle) {
    ok($block !== '' && strpos($block, $needle) !== false, "kept inside the switch: $needle");
    ok(substr_count($pv, $needle) === 1, "appears nowhere else on the page: $needle");
}
foreach (['openMilestonesTab()', 'openReportingTab()', 'openPerformanceTab()'] as $f) {
    $p = strpos($pv, "onclick=\"$f\"");
    ok($p !== false && ($if === false || $p < $if), "Reports menu still has $f, outside the switch");
}
ok(strpos((string) file_get_contents("$root/assets/js/project_view/pv_js_05.js"), 'function generateFinancialReport()') !== false, 'generateFinancialReport() still defined (easy to bring back)');
ok(strpos((string) file_get_contents("$root/assets/js/project_view/pv_js_07.js"), 'function generateBudgetReport()') !== false, 'generateBudgetReport() still defined (easy to bring back)');
ok(is_file("$root/app/bms/operations/project_budget_report.php"), 'budget report page left in place');

echo "\nPasses: $passes\nFailures: $failures\n";
exit($failures === 0 ? 0 : 1);
