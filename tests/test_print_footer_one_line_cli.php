<?php
/**
 * Printed documents: the footer prints on ONE line (2026-12-22)
 *   php tests/test_print_footer_one_line_cli.php
 *
 * User request: the print footer ("This document was Printed by … on …" and
 * "Powered By BJP Technologies …") showed as two stacked lines; it should be
 * one line on every printed document, and always show. Both parts now sit
 * side by side with a light "|" between them, at the standard 7px size where
 * a larger size would not fit an A4 Portrait line, and fixed footers are
 * drawn above the page (z-index).
 *
 * Source-pattern regression guard (pages need a signed-in session).
 * Exit 0 = all checks pass. Exit 1 = a regression slipped in.
 */

$passes = 0; $failures = 0;
function ok(string $m): void  { global $passes;   $passes++;   echo "  \033[32m✅\033[0m $m\n"; }
function bad(string $m): void { global $failures; $failures++; echo "  \033[31m❌\033[0m $m\n"; }
function head(string $t): void { echo "\n\033[1m── $t ──\033[0m\n"; }
register_shutdown_function(function () {
    global $passes, $failures; static $p = false; if ($p) return; $p = true;
    echo "\nPasses:   \033[32m$passes\033[0m\nFailures: " . ($failures === 0 ? "\033[32m0\033[0m" : "\033[31m$failures\033[0m") . "\n";
    if ($failures > 0) exit(1);
});

$root = dirname(__DIR__);
$src  = fn(string $f) => (string)@file_get_contents($root . '/' . $f);
$check = function (string $label, bool $cond) { $cond ? ok($label) : bad($label); };

echo "\n\033[1m═══ Printed documents — footer on one line ═══\033[0m\n";

head('Syntax');
foreach ([
    'includes/print_footer_css.php', 'app/constant/accounts/budget.php', 'app/constant/accounts/expenses.php',
    'app/constant/accounts/expense_details.php', 'app/bms/operations/project_progress_report.php',
    'app/bms/operations/project_financial_report.php', 'app/bms/operations/project_budget_report.php',
    'app/bms/grn/grn_create.php', 'app/bms/grn/grn_edit.php', 'app/bms/pos/payslip.php',
    'app/bms/pos/pos_dashboard.php', 'app/bms/purchase/view_material_list.php',
    'app/constant/settings/company_profile_print.php',
] as $f) {
    $res = shell_exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($root . '/' . $f) . ' 2>&1');
    $check("$f — no syntax errors", strpos((string)$res, 'No syntax errors detected') !== false);
}

head('Shared document footer (includes/print_footer_css.php, ~95 print pages)');
$s = $src('includes/print_footer_css.php');
$check('side by side, not stacked', preg_match('/\.print-footer\s*\{[^}]*flex-direction:\s*row\s*!important/s', $s) === 1);
$check('no stacked column left', !preg_match('/\.print-footer\s*\{[^}]*flex-direction:\s*column/s', $s));
$check('text never wraps to a second line', str_contains($s, 'display: inline !important; white-space: nowrap !important;'));
$check('"|" between the two parts', str_contains($s, '.print-footer p.brand::before { content: "|";'));
$check('drawn above the page when printing', str_contains($s, '.print-footer { z-index: 9999 !important; }'));
$check('still 7px and 16px high', str_contains($s, 'font-size: 7px') && str_contains($s, 'height: 16px;'));

head('Site-wide list footer (footer.php + assets/css/responsive.css)');
$s = $src('assets/css/responsive.css');
$check('side by side, not stacked', preg_match('/\.bms-print-footer\s*\{[^}]*flex-direction:\s*row\s*!important/s', $s) === 1);
$check('"|" before the brand part', str_contains($s, '.bms-print-footer .bpf-line2::before'));
$check('both parts 7px so the line fits A4 Portrait', preg_match('/\.bpf-line1\s*\{\s*font-size:\s*7px/', $s) === 1 && preg_match('/\.bpf-line2\s*\{\s*font-size:\s*7px/', $s) === 1);
$check('still drawn above the page', preg_match('/\.bms-print-footer\s*\{[^}]*z-index:\s*9999/s', $s) === 1);

head('Pages with their own footer');
foreach (['app/constant/accounts/budget.php', 'app/constant/accounts/expenses.php'] as $f) {
    $s = $src($f);
    $check("$f — print window footer side by side", !str_contains($s, 'flex-direction: column !important;') && str_contains($s, '.bpf-blue::before { content: "|";'));
}
foreach (['app/constant/accounts/expense_details.php', 'assets/js/tables/bms-expenses-table.js'] as $f) {
    $s = $src($f);
    $check("$f — voucher footer on one line", str_contains($s, '.pv-footer p { font-size:7px; margin:0; line-height:1.4; display:inline; white-space:nowrap; }') && str_contains($s, ".pv-footer .pv-powered::before { content:'|';"));
}
foreach (['project_progress_report', 'project_financial_report', 'project_budget_report'] as $f) {
    $s = $src("app/bms/operations/$f.php");
    $check("$f — brand beside the printed-by text", !str_contains($s, '<div class="mt-1 fw-bold text-primary"><?= t(\'Powered By BJP Technologies\') ?></div>') && str_contains($s, 'white-space: nowrap; /* one line'));
}
foreach (['grn_create', 'grn_edit'] as $f) {
    $s = $src("app/bms/grn/$f.php");
    $check("$f — footer row, both parts inline", str_contains($s, 'flex-direction:row;flex-wrap:nowrap') && str_contains($s, '.print-footer p{display:inline!important;'));
}
$s = $src('app/bms/pos/payslip.php');
$check('payslip — footer parts side by side', str_contains($s, 'display: flex; justify-content: center; align-items: baseline; white-space: nowrap;'));
$s = $src('app/bms/pos/pos_dashboard.php');
$check('POS sales history print — footer on one line', str_contains($s, 'flex-direction:row;flex-wrap:nowrap;justify-content:center;align-items:baseline;white-space:nowrap;'));
$s = $src('app/bms/purchase/view_material_list.php');
$check('materials list print — footer on one line', str_contains($s, 'flex-direction:row;flex-wrap:nowrap;white-space:nowrap;') && !str_contains($s, "flex-direction:column;justify-content:center;align-items:center;text-align:center;background:#fff!important;border-top:1px solid #ddd!important;font-size:9px"));
$s = $src('assets/js/project_view/pv_js_04.js');
$check('project stock print — footer on one line', str_contains($s, 'font-size:7px;color:#495057;white-space:nowrap;'));
$s = $src('assets/js/project_view/pv_js_13.js');
$check('project print window — no line break in the footer', !preg_match('/on \$\{now\}<br>\s*<strong>Powered by/', $s));
$s = $src('app/constant/settings/company_profile_print.php');
$check('company profile — page footer is one text line', substr_count(substr($s, strpos($s, '$footerSvg = function'), 1500), "'<text x=") === 1);
$check('company profile — cover footer side by side', str_contains($s, '<span class="sep">|</span><span class="brand">'));
