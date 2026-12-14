<?php
/**
 * BMS — printed lists start on page 1 and keep clear of the footer (2026-12-14).
 *
 * Shared fix for every page that uses the global print footer:
 *  - responsive.css: a card or section that holds a table may break across
 *    pages (the global `.card { break-inside: avoid }` moved a whole list to
 *    page 2 and left page 1 empty). Rows still never split.
 *  - footer.php: just before printing, every table with more than 10 rows
 *    gets an empty 14mm band at its foot that repeats on every page, so the
 *    fixed footer no longer covers the last row. Tables that already have an
 *    empty band of their own are skipped; a totals footer gets the band row
 *    after its totals. Everything is removed after printing.
 *
 * Run: php tests/test_print_list_breaks_and_footer_band_cli.php   Exit 0 = pass.
 */
$root = dirname(__DIR__);
$passes = 0; $failures = 0;
function ok(bool $c, string $m): void { global $passes, $failures; if ($c) { $passes++; echo "  ✅ $m\n"; } else { $failures++; echo "  ❌ $m\n"; } }

$css = (string) file_get_contents("$root/assets/css/responsive.css");
$ps = strpos($css, "@media print {\n\n    /* ─── PRINT PAGE SETUP ─── */");
$pe = strpos($css, '} /* end @media print */');
$print = ($ps !== false && $pe !== false) ? substr($css, $ps, $pe - $ps) : '';

ok($print !== '', 'responsive.css print block found');
ok(strpos($print, "p, .card, section {\n        page-break-inside: avoid !important;\n        break-inside: avoid !important;\n    }") !== false, 'cards without a table still stay whole');
$has = strpos($print, ".card:has(table), section:has(table), .glass-card:has(table) {\n        page-break-inside: auto !important;\n        break-inside: auto !important;\n    }");
ok($has !== false, 'a card or section holding a table may break across pages');
ok($has !== false && $has > strpos($print, 'p, .card, section {'), 'that rule comes after the keep-whole rule');
ok(strpos($print, 'tr { page-break-inside: avoid !important; break-inside: avoid !important; }') !== false, 'rows still never split');
ok(strpos($print, '.bms-print-band { display: table-footer-group !important; }') !== false, 'band repeats at the bottom of every page');
ok(strpos($print, 'tr.bms-print-band-row { display: table-row !important; }') !== false, 'band row inside a totals footer prints');
ok(strpos($css, ".bms-print-footer { display: none; }\n.bms-print-band, .bms-print-band-row { display: none; }\n") !== false, 'band hidden on screen');

$f = (string) file_get_contents("$root/footer.php");
$js = '';
if (($a = strpos($f, "<script>\n(function () {\n    var BAND")) !== false) {
    $js = substr($f, $a, strpos($f, '</script>', $a) - $a);
}
ok($js !== '', 'footer.php has the band script');
ok(strpos($f, "echo <<<'BMSBAND'") !== false, 'printed as-is (nowdoc), no PHP inside');
ok(strpos($js, "var BAND = '14mm';") !== false, 'band is 14mm, as on the project details tabs');
ok(strpos($js, "if (always ? bodyRows(t) < 1 : bodyRows(t) <= 10) continue;") !== false, 'only lists with more than 10 rows (unless marked data-print-band="always")');
ok(strpos($js, "t.hasAttribute('data-no-print-band') || t.closest('.bms-print-header, .bms-print-footer')") !== false, 'skips the print header/footer and opted-out tables');
ok(strpos($js, "} else if (foot.querySelector('.bms-print-band-row')) {\n                continue;\n            } else if (!isEmptyFoot(foot)) {") !== false, 'skips tables that already have an empty band; adds once');
ok(strpos($js, "td.style.setProperty('height', BAND, 'important');") !== false && strpos($js, "td.style.setProperty('border', '0', 'important');") !== false, 'band cell has no border and cannot be resized by page styles');
ok(strpos($js, "window.addEventListener('beforeprint', addBands);") !== false && strpos($js, "window.addEventListener('afterprint', removeBands);") !== false, 'added before printing, removed after');
ok(strpos($js, "document.querySelectorAll('tfoot.bms-print-band, tr.bms-print-band-row')") !== false, 'removes only what it added');
ok(strpos($f, '<div class="bms-print-footer">') !== false, 'print footer itself unchanged');

echo "\nPasses: $passes\nFailures: $failures\n";
exit($failures === 0 ? 0 : 1);
