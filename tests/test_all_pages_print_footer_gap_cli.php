<?php
/**
 * BMS — Every page prints clear of the footer (2026-12-14).
 *
 * Follow-up to the Procurement fix (test_procurement_print_footer_gap_cli.php).
 * The same faults were on pages in the other menus:
 *  - a list of 10 rows or fewer got no gap above the fixed print footer
 *    (Sales lists open on "Show 10"; many lists and reports could still reach
 *    the bottom of a page in landscape);
 *  - Projects, Leaves, Chart of Accounts, Attendance and Stock Adjustments
 *    printed a second footer of their own on top of the standard one.
 * Each printed list is marked data-print-band="always" so footer.php gives it
 * the 14mm gap at any row count; the extra footers are removed.
 *
 * Run: php tests/test_all_pages_print_footer_gap_cli.php   Exit 0 = pass.
 */
$root = dirname(__DIR__);
$passes = 0; $failures = 0;
function ok(bool $c, string $m): void { global $passes, $failures; if ($c) { $passes++; echo "  ✅ $m\n"; } else { $failures++; echo "  ❌ $m\n"; } }
function src(string $root, string $rel): string { return (string) @file_get_contents("$root/$rel"); }

// ── Printed lists marked (file => number of marked tables or containers) ──
$marked = [
    'app/bms/invoice/invoices.php' => 1,
    'app/bms/sales/sales_orders.php' => 1,
    'app/bms/sales/sales_returns/sales_returns.php' => 1,
    'app/bms/operations/sub_contractor_details.php' => 3,
    'app/bms/operations/projects.php' => 1,
    'app/bms/pos/leaves.php' => 1,
    'app/constant/accounts/chart_of_accounts.php' => 1,
    'app/constant/reports/ap_aging.php' => 2,
    'app/constant/reports/ar_aging.php' => 2,
    'app/constant/reports/asset_report.php' => 1,
    'app/constant/reports/audit_logs.php' => 1,
    'app/constant/accounts/bank_reconciliation.php' => 1,
    'app/constant/accounts/bank_statement.php' => 1,
    'app/constant/reports/compliance_report.php' => 1,
    'app/constant/reports/consolidated_expenses.php' => 1,
    'app/constant/reports/customer_analysis.php' => 1,
    'app/constant/reports/customer_statement.php' => 1,
    'app/constant/reports/employee_report.php' => 1,
    'app/constant/reports/expense_report.php' => 1,
    'app/bms/invoice/income_statement.php' => 1,
    'app/constant/reports/inventory_report.php' => 4,
    'app/bms/stock/inventory_valuation.php' => 1,
    'app/constant/reports/ledger_report.php' => 2,
    'app/bms/stock/locations.php' => 1,
    'app/bms/sales/lpo/lpos.php' => 1,
    'app/constant/reports/performance_dashboard.php' => 1,
    'app/constant/accounts/petty_cash.php' => 1,
    'app/constant/reports/pos_user_sales_report.php' => 1,
    'app/constant/reports/product_analysis.php' => 1,
    'app/bms/product/products.php' => 1,
    'app/constant/reports/purchase_report.php' => 1,
    'app/bms/sales/quotations/quotations.php' => 2,
    'app/constant/reports/sales_forecast.php' => 1,
    'app/constant/reports/sales_report.php' => 1,
    'app/constant/reports/service_sales_report.php' => 1,
    'app/bms/product/services.php' => 1,
    'app/bms/stock/stock_adjustments.php' => 1,
    'app/bms/operations/sub_contractors.php' => 1,
    'app/constant/reports/tax_report.php' => 1,
    'app/constant/reports/trends_analysis.php' => 1,
    'app/constant/reports/trial_balance.php' => 1,
    'app/constant/reports/vendor_statement.php' => 1,
    'app/bms/stock/warehouses.php' => 1,
    'app/constant/reports/wht_receivable_report.php' => 1,
    'app/constant/reports/wht_report.php' => 1,
    'api/operations/print_assets.php' => 1,
    'app/constant/accounts/account_details.php' => 4,
    'app/constant/accounts/reconciliation_details.php' => 2,
    'app/constant/accounts/budget_details.php' => 2,
    'app/constant/accounts/cash_register_details.php' => 1,
    'api/operations/print_customers.php' => 1,
    'app/bms/product/product_view.php' => 5,
    'app/bms/stock/warehouse_view.php' => 2,
    'app/constant/reports/employee_statement.php' => 1,
    'app/bms/field_reports/field_visit_details.php' => 1,
    'app/constant/accounts/journal_details.php' => 1,
    'api/operations/print_maintenance.php' => 1,
    'app/bms/product/service_view.php' => 5,
    'app/bms/pos/employees.php' => 1,
    'app/bms/pos/payroll.php' => 1,
    'app/constant/accounts/bank_accounts.php' => 1,
    'app/constant/accounts/cash_register.php' => 1,
    'app/constant/reports/balance_sheet.php' => 6,
    'app/activity_log.php' => 3,
    'app/bms/invoice/reps/cash_flow.php' => 1,
    'app/bms/invoice/reps/trial_balance.php' => 1,
    'app/bms/operations/inspection_view.php' => 2,
    'app/bms/operations/warehouse_stock_view.php' => 5,
    'app/bms/pos/inactive_employees.php' => 1,
    'app/bms/pos/leave_reports.php' => 1,
    'app/bms/pos/paye_register.php' => 1,
    'app/bms/purchase/view_nip_materials.php' => 1,
    'app/bms/stock/stock_movements.php' => 1,
    'app/constant/accounts/transaction_details.php' => 1,
    'app/constant/accounts/trial_balance.php' => 1,
    'app/constant/reports/asset_schedule.php' => 1,
    'app/constant/reports/cash_flow.php' => 1,
    'app/bms/customer/customer_details.php' => 1,
    'app/bms/pos/attendance.php' => 1,
];
foreach ($marked as $rel => $n) {
    $s = src($root, $rel);
    ok($s !== '' && substr_count($s, 'data-print-band="always"') >= $n, basename($rel) . ": $n printed list(s) get the gap at any row count");
}
$cd = src($root, 'app/bms/customer/customer_details.php');
ok(strpos($cd, '<div class="tab-content" id="customerDetailTabContent" data-print-band="always">') !== false, 'customer_details.php: every list in the tabs is marked');

// ── One footer only ──────────────────────────────────────────────────
$one = [
    'app/bms/operations/projects.php'             => 'fixed-print-footer',
    'app/bms/pos/leaves.php'                      => 'fixed-print-footer',
    'app/constant/accounts/chart_of_accounts.php' => 'fixed-print-footer',
    'app/bms/pos/attendance.php'                  => 'print-footer',
    'app/bms/stock/stock_adjustments.php'         => 'print-footer',
];
foreach ($one as $rel => $cls) {
    $s = src($root, $rel);
    ok($s !== '' && strpos($s, '<div class="' . $cls) === false && !preg_match('/\.' . preg_quote($cls, '/') . '\s*\{[^}]*position\s*:\s*fixed/', $s),
        basename($rel) . ': no second footer of its own');
}
// Attendance hides everything but the report while printing; the standard
// footer must stay visible there, or no footer prints at all.
$att = src($root, 'app/bms/pos/attendance.php');
ok(strpos($att, ".bms-print-footer, \n        #attendanceReportCard *, \n        .print-header *, \n        .bms-print-footer * {") !== false, 'attendance.php: the standard footer stays visible while printing');

// ── Pages whose lists are not printed are left alone ──────────────────
$ed = src($root, 'app/bms/pos/employee_details.php');
ok(strpos($ed, '<div class="tab-content d-print-none">') !== false && strpos($ed, 'data-print-band') === false, 'employee_details.php: lists are not printed, page unchanged');
ok(strpos(src($root, 'app/bms/operations/project_view.php'), 'data-print-band="always"') === false, 'project details page not marked (its own band stays)');

echo "\nPasses: $passes\nFailures: $failures\n";
exit($failures === 0 ? 0 : 1);
