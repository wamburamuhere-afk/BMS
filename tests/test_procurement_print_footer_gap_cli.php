<?php
/**
 * BMS — Procurement pages print clear of the footer (2026-12-14).
 *
 * PR 2923 gave every list with more than 10 rows an empty 14mm band that
 * repeats above the fixed print footer. The Procurement pages still printed
 * rows under the footer because:
 *  - a list of 10 rows or fewer got no band, yet still reached the bottom of
 *    a page (landscape, tall rows under the header and summary boxes);
 *  - RFQ, Delivery Notes, Purchase Returns and Tenders hide the last cell of
 *    every row when printing (the Actions column), which hid the one-cell band;
 *  - RFQ and Tenders had their own empty spacer footer (too thin), so the band
 *    was skipped;
 *  - Materials, a materials list and Tenders printed a second footer of their
 *    own on top of the standard one; Tenders had a 75mm bottom page margin.
 *
 * Run: php tests/test_procurement_print_footer_gap_cli.php   Exit 0 = pass.
 */
$root = dirname(__DIR__);
$passes = 0; $failures = 0;
function ok(bool $c, string $m): void { global $passes, $failures; if ($c) { $passes++; echo "  ✅ $m\n"; } else { $failures++; echo "  ❌ $m\n"; } }
function src(string $root, string $rel): string { return (string) @file_get_contents("$root/$rel"); }

// ── Shared script (footer.php) ────────────────────────────────────────
$f = src($root, 'footer.php');
$js = '';
if (($a = strpos($f, "<script>\n(function () {\n    var BAND")) !== false) {
    $js = substr($f, $a, strpos($f, '</script>', $a) - $a);
}
ok($js !== '', 'footer.php band script found');
ok(strpos($js, "var always = !!t.closest('[data-print-band=\"always\"]');") !== false, 'data-print-band="always" on the table or around it');
ok(strpos($js, "if (always ? bodyRows(t) < 1 : bodyRows(t) <= 10) continue;") !== false, 'marked lists get the band at any row count; others still need more than 10 rows');
ok(strpos($js, "} else if (always) {\n                foot.classList.add('bms-print-band-host');") !== false, 'a marked list\'s own empty spacer footer hosts the standard band');
ok(strpos($js, "tr.appendChild(bandCell(n > 1 ? n - 1 : 1));\n        if (n > 1) { var end = bandCell(1); end.innerHTML = ''; tr.appendChild(end); }") !== false, 'band row has two cells, so hiding the Actions cell keeps the band');
ok(strpos($js, "hosts[j].classList.remove('bms-print-band-host');") !== false, 'host mark removed after printing');

// ── responsive.css ───────────────────────────────────────────────────
$css = src($root, 'assets/css/responsive.css');
$ps = strpos($css, "@media print {\n\n    /* ─── PRINT PAGE SETUP ─── */");
$pe = strpos($css, '} /* end @media print */');
$print = ($ps !== false && $pe !== false) ? substr($css, $ps, $pe - $ps) : '';
ok(strpos($print, 'tfoot.bms-print-band-host { display: table-footer-group !important; }') !== false, 'host footer prints and repeats, even when the page hides it (d-none)');
ok(strpos($print, 'tfoot.bms-print-band-host > tr:not(.bms-print-band-row) { display: none !important; }') !== false, 'host footer\'s own thin rows hidden while printing');
ok(strpos($css, '.bms-print-band-host') > $ps, 'host rules are print-only');

// ── Each Procurement page marks its list ─────────────────────────────
$marked = [
    'app/bms/Suppliers/suppliers.php'              => '<table id="suppliersTable" data-print-band="always"',
    'app/bms/Suppliers/supplier_details.php'       => 'id="supplierSectionTabContent" data-print-band="always"',
    'app/bms/purchase/rfq.php'                     => 'id="rfqReportContainer" data-print-band="always"',
    'app/bms/purchase/purchase_orders.php'         => 'id="purchaseOrdersTable" data-print-band="always"',
    'app/bms/grn/delivery_notes.php'               => '<div id="table-view-container" data-print-band="always">',
    'app/bms/grn/grn.php'                          => 'id="grnTableCard" data-print-band="always"',
    'app/bms/grn/grn_view.php'                     => 'bms-cards-mobile" data-print-band="always"',
    'app/bms/invoice/received_invoices.php'        => '<table id="invoiceTable" data-print-band="always"',
    'app/bms/purchase/purchase_returns.php'        => '<div id="prTableView" data-print-band="always">',
    'app/bms/purchase/debit_notes/debit_notes.php' => 'id="dnTableWrap" data-print-band="always"',
    'app/bms/purchase/nip_materials.php'           => 'id="mlMainTable" data-print-band="always"',
    'app/bms/purchase/view_material_list.php'      => 'id="viewMatTable" data-print-band="always"',
    'app/bms/tenders/tenders.php'                  => 'id="tenderTable" data-print-band="always"',
    'app/bms/tenders/tender_view.php'              => 'bms-cards-mobile" data-print-band="always"',
];
foreach ($marked as $rel => $needle) {
    ok(substr_count(src($root, $rel), $needle) === 1, basename($rel) . ': list marked data-print-band="always"');
}

// ── One footer only ──────────────────────────────────────────────────
foreach (['app/bms/purchase/nip_materials.php', 'app/bms/purchase/view_material_list.php', 'app/bms/tenders/tenders.php'] as $rel) {
    $s = src($root, $rel);
    ok(strpos($s, '<div class="print-footer') === false, basename($rel) . ': no second footer of its own');
}
$tenders = src($root, 'app/bms/tenders/tenders.php');
ok(strpos($tenders, '0.5in 0.5in 75mm') === false && strpos($tenders, 'margin: 0.5in 0.5in 16mm 0.5in !important;') !== false, 'tenders.php: bottom page margin 16mm (was 75mm)');

// ── Materials list "More details" print window ───────────────────────
$vml = src($root, 'app/bms/purchase/view_material_list.php');
ok(strpos($vml, "+ '<tfoot class=\"ml-print-band\"><tr><td colspan=\"99\">&nbsp;</td></tr></tfoot>'") !== false, 'details print window: band under the table');
ok(strpos($vml, "+ 'tfoot.ml-print-band td{height:14mm;padding:0!important;border:0!important;background:transparent!important;}'") !== false, 'details print window: band is 14mm, no border');

// ── Project details unchanged (it has its own band) ──────────────────
ok(strpos(src($root, 'app/bms/operations/project_view.php'), 'data-print-band="always"') === false, 'project details page not marked (its own band stays)');

echo "\nPasses: $passes\nFailures: $failures\n";
exit($failures === 0 ? 0 : 1);
