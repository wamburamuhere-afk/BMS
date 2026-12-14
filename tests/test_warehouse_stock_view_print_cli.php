<?php
/**
 * BMS — Warehouse "View stock and history" print (2026-12-14).
 *
 * The printed table used to start on page 2, leaving page 1 with only the
 * header and section heading, because responsive.css keeps `.card` from
 * breaking. The last row of a full page also sat under the shared fixed
 * print footer. The page now lets the section flow from page 1 and adds a
 * 14mm table-footer band (repeated on every page) while printing.
 *
 * Run: php tests/test_warehouse_stock_view_print_cli.php   Exit 0 = pass.
 */
$root = dirname(__DIR__);
$passes = 0; $failures = 0;
function ok(bool $c, string $m): void { global $passes, $failures; if ($c) { $passes++; echo "  ✅ $m\n"; } else { $failures++; echo "  ❌ $m\n"; } }

$s = (string) file_get_contents("$root/app/bms/operations/warehouse_stock_view.php");
$printStart = strpos($s, '@media print {');
$printEnd   = strpos($s, '</style>', (int) $printStart);
$print = substr($s, (int) $printStart, (int) $printEnd - (int) $printStart);

ok($printStart !== false, 'page has its print CSS');
ok(strpos($print, "body.wh-printing .section-panel .card,") !== false
   && preg_match('/body\.wh-printing \.section-panel \.dataTables_wrapper \{\s*break-inside: auto !important;\s*page-break-inside: auto !important;\s*overflow: visible !important;/', $print) === 1,
   'the section card may break across pages (no empty first page)');
ok(strpos($print, "body.wh-printing .section-panel tr { page-break-inside: avoid; break-inside: avoid; }") !== false, 'rows still never split');
ok(strpos($print, "body.wh-printing .section-panel thead { display: table-header-group !important; }") !== false, 'column headings repeat on each page');
ok(strpos($print, "body.wh-printing .wh-print-band { display: table-footer-group !important; }") !== false, 'band repeats on every page');
ok(preg_match('/\.wh-print-band td \{\s*height: 14mm !important;/', $print) === 1, 'band is 14mm, as on the project details tabs');
ok(strpos($s, "\n.wh-print-band { display: none; }\n</style>") !== false, 'band hidden on screen');

$fn = substr($s, (int) strpos($s, 'function doPrint()'), 3000);
ok(strpos($fn, "$('#' + panelId + ' table').each(") !== false && strpos($fn, '<tfoot class="wh-print-band">') !== false, 'doPrint adds the band to the printed section');
ok(strpos($fn, "$('.wh-print-band').remove();") !== false, 'band removed after printing');
ok(strpos($fn, "document.body.insertBefore(hdr, document.body.firstChild);") !== false, 'print header placement unchanged');
ok(strpos($s, '@page { margin: 10mm 8mm 16mm 8mm; }') !== false, 'page margins unchanged');

echo "\nPasses: $passes\nFailures: $failures\n";
exit($failures === 0 ? 0 : 1);
