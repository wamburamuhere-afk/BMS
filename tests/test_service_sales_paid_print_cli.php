<?php
/**
 * Service Sales Report — Paid / Unpaid per service and a clean print
 *   php tests/test_service_sales_paid_print_cli.php
 *
 * User request (2026-12-22, with a screenshot of the printed table):
 *   - drop the Category and Documents columns from the report table;
 *   - show what is really paid and what is still unpaid for each service
 *     (some services are only partly paid);
 *   - "Revenue by Category" and "Quoted vs Invoiced" must not print;
 *   - a chart of services by amount invoiced, one bar per service, paid at the
 *     bottom in blue and unpaid on top in another colour;
 *   - the table and charts must print whole, not cut off.
 *
 * How paid is worked out: payments are recorded against a whole invoice
 * (invoices.paid_amount, kept by core/invoice_payments.php), so each invoice
 * line gets its invoice's paid share (paid_amount / grand_total, held 0..1)
 * applied to its net revenue. Paid + Unpaid = Net Revenue for every service.
 * POS: pos_sale_payments (or payment_status = 'paid'); POS returns count as settled.
 *
 * This is a source-pattern guard (the page and API need a signed-in session and
 * a tenant database). The figures were checked on 2026-12-22 against a local
 * MariaDB with the tenant schema: a 50%-paid invoice, a fully paid one, an
 * unpaid one, a cancelled and an unposted one (both excluded), a POS sale with
 * 40 of 100 paid and a POS sale marked paid all gave the expected Paid/Unpaid
 * per service and in the summary. The print was checked in headless Chromium
 * as A4 Portrait and Landscape PDFs: every column on the page, charts whole.
 *
 * Exit 0 = all checks pass. Exit 1 = a regression slipped in.
 */

$passes = 0; $failures = 0;
function ok(string $m): void  { global $passes;   $passes++;   echo "  \033[32m✅\033[0m $m\n"; }
function bad(string $m): void { global $failures; $failures++; echo "  \033[31m❌\033[0m $m\n"; }
function head(string $t): void { echo "\n\033[1m── $t ──\033[0m\n"; }
function check(bool $c, string $good, string $fail): void { $c ? ok($good) : bad($fail); }
register_shutdown_function(function () {
    global $passes, $failures; static $p = false; if ($p) return; $p = true;
    echo "\nPasses:   \033[32m$passes\033[0m\nFailures: " . ($failures === 0 ? "\033[32m0\033[0m" : "\033[31m$failures\033[0m") . "\n";
    if ($failures > 0) exit(1);
});

echo "\n\033[1m═══ Service Sales Report — Paid / Unpaid and print ═══\033[0m\n";

$root = dirname(__DIR__);
$page = $root . '/app/constant/reports/service_sales_report.php';
$api  = $root . '/api/account/get_service_sales_report.php';

head('Syntax');
foreach ([$page, $api, $root . '/lang/sw.php'] as $f) {
    $res = (string)shell_exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($f) . ' 2>&1');
    check(strpos($res, 'No syntax errors detected') !== false, basename($f) . ' — no syntax errors', basename($f) . ' — ' . trim($res));
}

$src = file_get_contents($page) ?: '';
$apiSrc = file_get_contents($api) ?: '';

head('API: paid share per service');
check(str_contains($apiSrc, 'COALESCE(i.paid_amount, 0) / i.grand_total'), 'invoice lines take their invoice\'s paid share', 'invoice paid share (paid_amount / grand_total) missing');
check(str_contains($apiSrc, 'LEAST(GREATEST('), 'the paid share is held between 0 and 1 (no overpaid or negative share)', 'paid share is not clamped to 0..1');
check(str_contains($apiSrc, 'pos_sale_payments') && str_contains($apiSrc, "ps.payment_status = 'paid'"), 'POS uses its payments, or payment_status = paid', 'POS paid share missing');
check(str_contains($apiSrc, 'SUM((l.gross - l.discount) * l.paid_frac) AS paid'), 'paid per service = net revenue x paid share', 'per-service paid sum missing');
check(str_contains($apiSrc, "\$r['unpaid']     = round(\$r['net'] - \$r['paid'], 2);"), 'unpaid = net revenue - paid, so they add up', 'unpaid is not net - paid');
check(str_contains($apiSrc, "'paid'         =>") && str_contains($apiSrc, "'unpaid'       =>"), 'summary carries Paid and Unpaid', 'summary paid/unpaid missing');
check(str_contains($apiSrc, "'paid' => \$r['paid'], 'unpaid' => \$r['unpaid']"), 'top-services chart data carries paid and unpaid', 'chart data paid/unpaid missing');
check(str_contains($apiSrc, "'documents'") && str_contains($apiSrc, "AS category"), 'API still returns documents and category (only the page stops showing them)', 'API documents/category removed');

head('Table columns');
preg_match('#<thead class="table-light"><tr>(.*?)</tr></thead>#s', $src, $m);
$thead = $m[1] ?? '';
check($thead !== '' && !str_contains($thead, "t('Category')") && !str_contains($thead, "t('Documents')"), 'Category and Documents columns are gone', 'Category or Documents column still in the table');
check(str_contains($thead, "t('Paid')") && str_contains($thead, "t('Unpaid')"), 'Paid and Unpaid columns are there', 'Paid/Unpaid columns missing');
check(substr_count($thead, '<th') === 14, 'the table has 14 columns', 'expected 14 header cells, found ' . substr_count($thead, '<th'));
preg_match('#<tfoot[^>]*><tr>(.*?)</tr></tfoot>#s', $src, $f);
check(isset($f[1]) && substr_count($f[1], '<td') === 14, 'the totals row has 14 cells too', 'totals row cell count does not match the header');
check(str_contains($src, 'id="ft-paid"') && str_contains($src, 'id="ft-unpaid"'), 'the totals row has Paid and Unpaid totals', 'Paid/Unpaid totals missing');
check(str_contains($src, "order: [[7, 'desc']]"), 'default sort is still Net Revenue (now column 7)', 'default sort column is wrong');
check(str_contains($src, 'r.gross, r.discount, r.net, r.paid, r.unpaid, r.vat'), 'rows fill Net, Paid, Unpaid in order', 'row cells out of order');

head('Charts');
check(str_contains($src, "id=\"chartPaid\"") && str_contains($src, "stack: 'net'"), 'Paid vs Unpaid is a stacked bar per service', 'stacked Paid/Unpaid chart missing');
check(str_contains($src, "PAID_COLOR = '#0d6efd'") && str_contains($src, "UNPAID_COLOR = '#fd7e14'"), 'paid is blue, unpaid is orange', 'paid/unpaid colours changed');
check(preg_match('#\{ label: L\.paid,.*?\n\s*\{ label: L\.unpaid#s', $src) === 1, 'paid is the bottom part of each bar, unpaid on top', 'paid is not drawn first (bottom)');
check(str_contains($src, '<div class="row g-3 mb-4 chart-row d-print-none">') && preg_match('#chart-row d-print-none">.*?id="chartCat".*?id="chartConv"#s', $src) === 1,
      'Revenue by Category and Quoted vs Invoiced do not print', 'category/quotation charts would still print');
check(str_contains($src, 'id="printPaid"') && str_contains($src, 'id="printTrend"') && str_contains($src, 'snapshotForPrint(paidChart') && str_contains($src, 'snapshotForPrint(trendChart'),
      'Paid vs Unpaid and Monthly Trend print as fixed-size pictures', 'print pictures of the kept charts missing');
check(str_contains($src, '.chart-box { display: none !important; }'), 'the screen canvases are hidden in print (the pictures print instead)', 'screen canvases still print');

head('Print layout');
check(str_contains($src, 'autoWidth: false'), 'DataTables does not fix the table to its screen width', 'autoWidth not off — the screen width would carry into print');
check(str_contains($src, '#svcTable { width: 100% !important; table-layout: auto !important;'), 'the printed table takes the page width', 'printed table width not set to the page');
check(str_contains($src, '#svcTable thead th:before, #svcTable thead th:after { display: none !important; }'), 'sort arrows take no room in print', 'sort arrows still take room in print');
check(str_contains($src, '#svcTable .cur { display: none !important; }') && str_contains($src, 'd-print-inline"> ('), 'money prints without the currency in each cell (it is in the heading)', 'currency still repeated in each printed cell');
check(str_contains($src, '#svcTable th, #svcTable td { word-break: normal !important; overflow-wrap: normal !important; }'), 'headings and figures do not break inside a word (site print CSS would split "Qty" into "Qt / y")', 'table cells may still break inside words');
check(str_contains($src, '@media print and (orientation: landscape)'), 'in Landscape the two charts sit side by side', 'landscape chart layout missing');
check(str_contains($src, '@page { margin: 10mm 8mm 16mm 8mm; }'), 'canonical I/E print margins kept', 'canonical @page margin changed');

head('Print header and Services note');
check(!str_contains($src, "t('Generated')"), 'the print header has no Generated date (the footer already shows it)', 'Generated line still in the print header');
check(str_contains($src, "t('Period')"), 'the print header still shows the period', 'Period line missing from the print header');
check(preg_match('#card-header[^"]*d-print-none">\s*<h6[^>]*>.*?t\(\'Services\'\)#s', $src) === 1, 'the Services title and its note do not print', 'Services title/note would still print');

head('Swahili');
$sw = file_get_contents($root . '/lang/sw.php') ?: '';
foreach (['Services Invoiced: Paid vs Unpaid', 'top 10 by net revenue'] as $k) {
    check(str_contains($sw, "'$k' =>"), "sw: '$k'", "sw translation missing: '$k'");
}
