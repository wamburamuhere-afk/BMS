<?php
/**
 * BMS — Project details page print spacing (Reports tab 2026-12-13, every tab 2026-12-14).
 *
 * Prints left about 24mm blank at the top of page 1 (header.php's inline body
 * padding-top for the menu bar beats the print stylesheet) and a 30mm blank
 * band under each table on every page (injectPrintSpacers). header.php now
 * removes the top padding while any page prints and sets it again after; on
 * this page every tab's band is 14mm (the fixed print footer is about 11mm)
 * and the print-only tight rules apply to every tab.
 *
 * Run: php tests/test_project_view_report_print_spacing_cli.php   Exit 0 = pass.
 */
$root = dirname(__DIR__);
$passes = 0; $failures = 0;
function ok(bool $c, string $m): void { global $passes, $failures; if ($c) { $passes++; echo "  ✅ $m\n"; } else { $failures++; echo "  ❌ $m\n"; } }

$js = (string) file_get_contents("$root/assets/js/project_view/pv_js_08.js");
$pv = (string) file_get_contents("$root/app/bms/operations/project_view.php");

$hd = (string) file_get_contents("$root/header.php");
ok(strpos($js, "const PV_PRINT_BAND = '14mm';") !== false, 'band under each table is 14mm on every tab');
ok(strpos($js, "style=\"height: ' + PV_PRINT_BAND + ' !important;\"") !== false, 'the spacer uses that height');
ok(strpos($js, "this.style.setProperty('height', PV_PRINT_BAND, 'important')") !== false, 'a band left from an earlier print gets the same height');
ok(strpos($js, 'height: 30mm') === false && strpos($js, "'30mm'") === false, 'no 30mm band left');
ok(strpos($js, "document.body.classList.add('pv-print-tight')") !== false && strpos($js, "document.body.classList.remove('pv-print-tight')") !== false, 'print-only class added and removed for every tab');
ok(strpos($js, "_perfPrintSavedPad") === false && strpos($js, "setProperty('padding-top'") === false, 'this page no longer handles the top padding itself (header.php does)');
ok(strpos($hd, "window.addEventListener('beforeprint', function () {\n            printing = true;\n            document.body.style.setProperty('padding-top', '0px', 'important');") !== false, 'header.php removes the top padding while printing');
ok(strpos($hd, "window.addEventListener('afterprint', function () {\n            printing = false;\n            setpad();") !== false, 'header.php sets it again after printing');
ok(strpos($hd, "if (printing) return;") !== false, 'a resize during printing does not put it back');

foreach ([
    'body.pv-print-tight #projectWorkspaceContent { border-top: 0 !important; }',
    'body.pv-print-tight .tab-pane.active { padding-top: 0 !important; }',
    "body.pv-print-tight .print-buffer-foot tr,\n            body.pv-print-tight .print-buffer-foot td { border: 0 !important; }",
] as $rule) {
    ok(strpos($pv, $rule) !== false, "print rule present: $rule");
}
$media = strrpos(substr($pv, 0, (int) strpos($pv, 'body.pv-print-tight #projectWorkspaceContent')), '@media print');
ok($media !== false, 'the new rules sit inside @media print');

// The report template itself is unchanged.
foreach (['id="performanceReportTitle"', 'id="performanceReportSubtitle"', 'id="projectNameReport"', 'id="performanceTable"'] as $needle) {
    ok(substr_count($pv, $needle) === 1, "report template kept: $needle");
}
ok(strpos($js, "const doc = new jsPDF('p', 'pt', 'a4');") !== false, 'Export PDF left as it is');

echo "\nPasses: $passes\nFailures: $failures\n";
exit($failures === 0 ? 0 : 1);
