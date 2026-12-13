<?php
/**
 * BMS — phone card lists can reach every row.
 *
 * Proves: bms-mobile-cards.js adds page buttons under the cards on phones (DataTables' own
 * pager is hidden with the table there), redrawn after every draw; it skips cards that already
 * show every row and adds no second "Show" menu where the page has its own; and every list page
 * whose "Show" select drives a DataTable starts with the page length that select shows.
 *
 * Static checks only (no database, no browser).
 * Run:  php tests/test_mobile_cards_pager_cli.php      Exit 0 = all checks pass.
 */
$root = dirname(__DIR__);
$passes = 0; $failures = 0;
function ok(bool $c, string $m): void { global $passes, $failures; if ($c) { $passes++; echo "  \033[32m✅\033[0m $m\n"; } else { $failures++; echo "  \033[31m❌\033[0m $m\n"; } }
function head(string $t): void { echo "\n\033[1m── $t ──\033[0m\n"; }

head('Phone pager in bms-mobile-cards.js');
$js = file_get_contents("$root/assets/js/bms-mobile-cards.js");
ok(strpos($js, 'function renderPhonePager(') !== false, 'renderPhonePager exists');
ok(strpos($js, "on('draw.dt.bmsPhonePager'") !== false, 'pager redrawn after every DataTable draw');
ok(strpos($js, "dt.page(where).draw('page')") !== false, 'previous / next move the DataTable page');
ok(strpos($js, 'dt.page.len(parseInt(this.value, 10)).draw()') !== false, 'Show menu changes the page length');
ok(strpos($js, "phoneCardCount(host) !== dt.rows({ page: 'current' }).count()") !== false, 'no pager when the cards already show every row');
ok(strpos($js, "_paginate'") !== false && strpos($js, 'isShown(ownPager)') !== false, 'no pager while the table\'s own pager is visible');
ok(strpos($js, 'pageHidLength') !== false, 'no second Show menu where the page tucked DataTables\' menu away');
ok(strpos($js, 'NOT_A_CARD_LIST') !== false, 'page row never placed after buttons or summary cards');
ok(strpos($js, "processing.dt.bmsPhonePager") !== false, 'cards dim while the list loads');
ok(strpos($js, 'clientSideDt(') !== false && strpos($js, 'dt.search(') !== false, 'phone search goes through DataTables');
ok(strpos($js, 'schedulePhonePager(table);') !== false, 'pager follows table / card switches');
ok(strpos($js, 'phonePager:     renderPhonePager') !== false, 'public API bmsMobileCards.phonePager');

head('Translations used by the pager');
$hdr = file_get_contents("$root/header.php");
foreach (['Show:', 'All', 'of', 'Previous page', 'Next page'] as $k) {
    ok(strpos($hdr, "'$k' => t('$k')") !== false, "BMS_T has '$k'");
}

head('"Show" select and page length agree');
$pages = [
    'app/bms/operations/projects.php'               => 'projectsTable',
    'app/bms/sales/lpo/lpos.php'                    => 'lposTable',
    'app/bms/operations/maintenance.php'            => 'maintenanceTable',
    'app/bms/pos/employees.php'                     => 'employeesTable',
    'app/bms/pos/payroll.php'                       => 'payrollTable',
    'app/bms/stock/stock_transfers.php'             => 'transfersTable',
    'app/bms/pos/attendance.php'                    => 'attendanceTable',
    'app/constant/document/document_library.php'    => 'documentsTable',
    'app/constant/document/document_templates.php'  => 'templatesTable',
    'app/constant/document/compliance_documents.php'=> 'complianceTable',
    'app/constant/communication/email_templates.php'=> 'templatesTable',
];
foreach ($pages as $file => $table) {
    $src = file_get_contents("$root/$file");
    // the "Show" select that drives this table, and the option it shows first
    $shown = null;
    if (preg_match('/<select[^>]*page\.len\(this\.value\)[^>]*>(.*?)<\/select>/s', $src, $m)) {
        $shown = preg_match('/value="(-?\d+)"\s+selected/', $m[1], $s) ? (int)$s[1]
               : (preg_match('/value="(-?\d+)"/', $m[1], $s) ? (int)$s[1] : null);
    }
    // the page length the table starts with
    $start = strpos($src, "$('#$table').DataTable({");
    $len = 10;
    $end = $start === false ? false : strpos($src, "\n    });", $start);
    $cfg = $start === false ? '' : substr($src, $start, ($end === false ? 20000 : $end - $start));
    if (preg_match('/^\s*pageLength:\s*([^,\n]+)/m', $cfg, $p)) {
        $len = preg_match('/pageLengthSelect/', $p[1]) ? $shown : (int)$p[1];
    }
    ok($shown !== null && $shown === $len, "$file: Show says $shown, list starts with $len");
}

head('Show menu on top, back/next below, status buttons and search (2026-12-13)');
ok(strpos($js, "-phone-len'") !== false && strpos($js, 'bms-phone-len-bar') !== false, 'phone Show menu sits in its own bar above the list');
ok(strpos($js, 'function pageOwnLengthSelect(') !== false, "no second Show menu when the page has its own");
ok(strpos($js, 'function statusPillSource(') !== false && strpos($js, 'function applyStatusPill(') !== false, 'status buttons filter the whole list, not just the page');
ok(strpos($js, 'function sentByList(') !== false, 'status buttons only use a filter the list really sends');
ok(strpos($js, "cardT('No matching records.')") !== false, 'no-results text is translated');
ok(strpos($hdr ?? file_get_contents("$root/header.php"), "'No matching records.' => t('No matching records.')") !== false, "BMS_T has 'No matching records.'");
$tjs = file_get_contents("$root/assets/js/bms-mobile-tables.js");
ok(strpos($tjs, 'function markPageHeads(') !== false && strpos($tjs, 'if (!MQ.matches) return;') !== false, 'page header tidy-up runs on phones only');
$css = file_get_contents("$root/assets/css/bms-mobile.css");
ok(strpos($css, '.bms-page-head') !== false, 'phone CSS stacks the page header');
foreach (['api/operations/get_assets.php', 'api/operations/get_maintenance_logs.php'] as $api) {
    ok(strpos(file_get_contents("$root/$api"), "\$_GET['search']['value']") !== false, "$api answers the phone search box");
}

echo "\n" . ($failures ? "\033[31m$failures failed\033[0m, " : '') . "$passes passed\n";
exit($failures ? 1 : 0);
