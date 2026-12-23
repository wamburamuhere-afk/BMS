<?php
/**
 * BMS — Smart BMS phone lists: next / previous everywhere, cards instead of sliding tables.
 *
 * Proves (static checks, no database, no browser):
 *  - bms-mobile-cards.js finds the DataTable of pages that load their own copy of DataTables
 *    (Bank Statement, Payment Vouchers) and installs itself on a second jQuery (Bank
 *    Reconciliation, Transactions), on phones only and not in Smart POS;
 *  - the card pager (data-bms-card-pager) exists, is phone-only, skips Smart POS, and its CSS
 *    sits in the phone media query;
 *  - each batch-one page carries the attribute; SMS tables become cards in Smart BMS only;
 *    Quotations pages on phones only, with copy / export still reading every row.
 * Run:  php tests/test_smart_bms_phone_paging_cli.php      Exit 0 = all checks pass.
 */
$root = dirname(__DIR__);
$passes = 0; $failures = 0;
function ok(bool $c, string $m): void { global $passes, $failures; if ($c) { $passes++; echo "  \033[32m✅\033[0m $m\n"; } else { $failures++; echo "  \033[31m❌\033[0m $m\n"; } }
function head(string $t): void { echo "\n\033[1m── $t ──\033[0m\n"; }
function src(string $f): string { global $root; $p = "$root/$f"; return is_file($p) ? (string)file_get_contents($p) : ''; }

head('bms-mobile-cards.js');
$js = src('assets/js/bms-mobile-cards.js');
ok(strpos($js, 'function bmsMobileCardsInstall($, late)') !== false, 'script can be installed on a given jQuery');
ok(strpos($js, 'bmsMobileCardsInstall(jQuery, false);') !== false, 'installed on the page jQuery as before');
ok(strpos($js, "bmsMobileCardsInstall(second, true);") !== false, 'installed on a second jQuery when a page loads one');
ok((bool)preg_match("/matchMedia\('\(max-width: 767\.98px\)'\)\.matches \|\| window\.BMS_SMART_POS\) return;\s*bmsMobileCardsInstall\(second, true\)/", $js), 'second-jQuery install: phones only, not Smart POS');
ok(strpos($js, 'function dtApiFor(tableEl)') !== false && strpos($js, 's.oInstance.api()') !== false, 'DataTable found from its own draw event when the shared copy does not know it');
ok(strpos($js, 'isMobile() && !window.BMS_SMART_POS && s && s.nTable === tableEl') !== false, 'that fallback: phones only, not Smart POS');
ok(strpos($js, 'settings.nTable._bmsDtSettings = settings;') !== false, 'draw event remembers the table settings');
ok(strpos($js, 'window.bmsCardPager') !== false, 'card pager exists');
ok(strpos($js, "if (!MQ.matches || window.BMS_SMART_POS) {") !== false, 'card pager: desktop and Smart POS show every card');
ok(strpos($js, "[data-bms-card-pager]:not(table)") !== false, 'card pager: a <table> attribute only goes to its auto cards');
ok(strpos($js, "cardContainer.setAttribute('data-bms-card-pager'") !== false, 'auto cards of a plain table take the card pager');

head('CSS and header');
$css = src('assets/css/bms-mobile.css');
$mq = strrpos($css, '@media');
ok($mq !== false && strpos($css, '.bms-cp-off {', $mq) !== false && strpos($css, 'clip-path: inset(50%) !important;', $mq) !== false, '.bms-cp-off is in the last (phone) media query');
$hdr = src('header.php');
ok(strpos($hdr, 'window.BMS_SMART_POS = <?=') !== false && strpos($hdr, 'posSimpleModeEnabled()') !== false, 'header tells the script whether this is Smart POS');
ok(strpos($hdr, 'window.BMS_SMART_POS') < strpos($hdr, "assets/js/bms-mobile-cards.js"), 'flag set before the script loads');

head('Batch-one pages carry the card pager');
$pages = [
    'app/bms/product/services.php'                  => 1,
    'app/bms/stock/locations.php'                   => 1,
    'app/bms/pos/employees.php'                     => 1,
    'app/bms/pos/leaves.php'                        => 1,
    'app/bms/invoice/po_invoice_report.php'         => 1,
    'app/bms/customer/customer_details.php'         => 6,
    'app/bms/operations/project_view.php'           => 4,
    'assets/js/project_view/pv_js_01.js'            => 1,
    'assets/js/project_view/pv_js_02.js'            => 3,
    'assets/js/project_view/pv_js_03.js'            => 2,
    'assets/js/project_view/pv_js_09.js'            => 1,
    'assets/js/project_view/pv_js_15.js'            => 1,
];
foreach ($pages as $f => $n) {
    ok(substr_count(src($f), 'data-bms-card-pager="25"') === $n, "$f: $n list(s) with data-bms-card-pager");
}

head('SMS and Quotations');
$sms = src('app/constant/communication/sms.php');
ok(strpos($sms, '$smsSmartBms = !(function_exists(\'posSimpleModeEnabled\') && posSimpleModeEnabled());') !== false, 'SMS knows Smart BMS from Smart POS');
ok(strpos($sms, "\$smsSmartBms ? ' bms-cards-mobile' : ''") !== false, '"Your requests" are phone cards in Smart BMS');
ok(strpos($sms, "id=\"bulkTable\" <?= \$smsSmartBms ? 'data-bms-toggle=\"off\"' : 'data-bms-cards=\"off\"' ?>") !== false, 'Recent bulk messages get auto cards in Smart BMS, no desktop toggle');
$qt = src('app/bms/sales/quotations/quotations.php');
ok(strpos($qt, "const qtPhone = window.matchMedia('(max-width: 767.98px)').matches && !window.BMS_SMART_POS;") !== false, 'Quotations: paging only on Smart BMS phones');
ok(strpos($qt, 'paging: qtPhone,') !== false, 'Quotations: desktop keeps paging off');
ok(strpos($qt, 'function copyTable() { qtAllRows(copyTableNow); }') !== false && strpos($qt, 'function exportExcel() { qtAllRows(exportExcelNow); }') !== false, 'Quotations: copy / export read every row');

echo "\nPasses: $passes  Failures: $failures\n";
exit($failures ? 1 : 0);
