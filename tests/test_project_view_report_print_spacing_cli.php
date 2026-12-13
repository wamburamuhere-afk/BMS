<?php
/**
 * BMS — Project details page, Reports tab print spacing (2026-12-13).
 *
 * The printed project progress report left about 24mm blank at the top of
 * page 1 (header.php's inline body padding-top for the menu bar beats the
 * print stylesheet) and a 30mm blank band under the table on every page
 * (injectPrintSpacers). While the Reports tab (#performance) prints, the top
 * padding is removed and restored after, and the band is 14mm (the fixed
 * print footer is about 11mm). Every other tab keeps 30mm.
 *
 * Run: php tests/test_project_view_report_print_spacing_cli.php   Exit 0 = pass.
 */
$root = dirname(__DIR__);
$passes = 0; $failures = 0;
function ok(bool $c, string $m): void { global $passes, $failures; if ($c) { $passes++; echo "  ✅ $m\n"; } else { $failures++; echo "  ❌ $m\n"; } }

$js = (string) file_get_contents("$root/assets/js/project_view/pv_js_08.js");
$pv = (string) file_get_contents("$root/app/bms/operations/project_view.php");

ok(strpos($js, "const spacerHeight = _perfReportsTabActive() ? '14mm' : '30mm';") !== false, 'band under the table is 14mm on the Reports tab, 30mm elsewhere');
ok(strpos($js, "style=\"height: ' + spacerHeight + ' !important;\"") !== false, 'the spacer uses that height');
ok(strpos($js, 'height: 30mm !important;') === false, 'no fixed 30mm spacer left');
ok(strpos($js, "window.addEventListener('beforeprint'") !== false && strpos($js, "document.body.style.setProperty('padding-top', '0px', 'important')") !== false, 'top padding removed while the Reports tab prints');
ok(strpos($js, "window.addEventListener('afterprint'") !== false && strpos($js, "_perfPrintSavedPad.priority") !== false, 'top padding put back exactly after printing');
ok(strpos($js, "document.body.classList.add('perf-print-tight')") !== false && strpos($js, "document.body.classList.remove('perf-print-tight')") !== false, 'print-only class added and removed');

foreach ([
    'body.perf-print-tight #projectWorkspaceContent { border-top: 0 !important; }',
    'body.perf-print-tight #performance.tab-pane { padding-top: 0 !important; }',
    "body.perf-print-tight #performance .print-buffer-foot tr,\n            body.perf-print-tight #performance .print-buffer-foot td { border: 0 !important; }",
] as $rule) {
    ok(strpos($pv, $rule) !== false, "print rule present: $rule");
}
$media = strrpos(substr($pv, 0, (int) strpos($pv, 'body.perf-print-tight #projectWorkspaceContent')), '@media print');
ok($media !== false, 'the new rules sit inside @media print');

// The report template itself is unchanged.
foreach (['id="performanceReportTitle"', 'id="performanceReportSubtitle"', 'id="projectNameReport"', 'id="performanceTable"'] as $needle) {
    ok(substr_count($pv, $needle) === 1, "report template kept: $needle");
}
ok(strpos($js, "const doc = new jsPDF('p', 'pt', 'a4');") !== false, 'Export PDF left as it is');

echo "\nPasses: $passes\nFailures: $failures\n";
exit($failures === 0 ? 0 : 1);
