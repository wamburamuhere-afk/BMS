<?php
require_once __DIR__ . '/core/i18n_boot.php'; // t() safety net (see core/i18n_boot.php)
echo '<footer>';
// Close the container and add footer
echo '</div>'; // Close container

echo '<footer class="text-center py-3 text-muted d-print-none">';
echo '<p>' . sprintf(t('© %s Business Management System. All Rights Reserved.'), date('Y')) . '</p>';
echo '</footer>';

// ── Global Print Footer ──────────────────────────────────────────
// Hidden on screen (via responsive.css .bms-print-footer { display:none })
// Fixed at the bottom of every printed page via @media print rules.
$_print_username = htmlspecialchars(($_SESSION['first_name'] ?? '') . ' ' . ($_SESSION['last_name'] ?? ''));
$_print_role     = htmlspecialchars($_SESSION['user_role'] ?? 'User');
$_print_date     = date('d M Y \a\t h:i:s A');
$_print_year     = date('Y');

echo '
<div class="bms-print-footer">
    <span class="bpf-line1">
        ' . t('This document was') . ' <strong>' . t('Printed') . ' </strong> by <strong>' . $_print_username . ' - ' . $_print_role . '</strong> on ' . $_print_date . '
    </span>
    <span class="bpf-line2">
        ' . sprintf(t('Powered by BJP Technologies © %d, All Rights Reserved.'), $_print_year) . '
    </span>
</div>';

// ── Gap above the print footer (2026-12-14) ─────────────────────
// The footer above is fixed to the bottom of every printed page, so it covered
// the last row of a full page. Just before printing, each list with more than
// 10 rows gets an empty 14mm band at its foot, which the browser repeats at the
// bottom of every page (the same gap as the project details tabs). Removed
// after printing. Lists that already have their own empty band (project
// details, warehouse stock and history, payroll and others) are left as they
// are. A table can opt out with data-no-print-band.
// data-print-band="always" (on a table or any element around it, 2026-12-14):
// the band is added whatever the row count, because a short list can still
// reach the bottom of a page (landscape, or tall rows under the header and
// summary boxes). There, a page's own empty spacer footer (too thin for the
// shared footer) is hidden while printing and the standard band used instead.
echo <<<'BMSBAND'
<script>
(function () {
    var BAND = '14mm';
    function colCount(table) {
        var row = table.tHead && table.tHead.rows.length ? table.tHead.rows[table.tHead.rows.length - 1]
                : (table.tBodies.length && table.tBodies[0].rows.length ? table.tBodies[0].rows[0] : null);
        var n = 0;
        if (row) { for (var i = 0; i < row.cells.length; i++) n += row.cells[i].colSpan || 1; }
        return n || 1;
    }
    function bodyRows(table) {
        var n = 0;
        for (var i = 0; i < table.tBodies.length; i++) n += table.tBodies[i].rows.length;
        return n;
    }
    function isEmptyFoot(tfoot) {
        return tfoot.rows.length > 0 && (tfoot.textContent || '').replace(/\u00a0/g, ' ').trim() === '';
    }
    function bandCell(span) {
        var td = document.createElement('td');
        td.colSpan = span;
        td.innerHTML = '&nbsp;';
        td.style.setProperty('height', BAND, 'important');
        td.style.setProperty('padding', '0', 'important');
        td.style.setProperty('border', '0', 'important');
        td.style.setProperty('background', 'transparent', 'important');
        td.style.setProperty('box-shadow', 'none', 'important');
        return td;
    }
    function bandRow(table) {
        var tr = document.createElement('tr');
        tr.className = 'bms-print-band-row';
        var n = colCount(table);
        // Two cells: several lists hide the last cell of every row when printing
        // (the Actions column, e.g. RFQ, DN, Tenders). With one cell that rule
        // hid the whole band; now only the small cell under Actions is hidden.
        tr.appendChild(bandCell(n > 1 ? n - 1 : 1));
        if (n > 1) { var end = bandCell(1); end.innerHTML = ''; tr.appendChild(end); }   // empty: takes no width
        return tr;
    }
    function addBands() {
        var tables = document.querySelectorAll('table');
        for (var i = 0; i < tables.length; i++) {
            var t = tables[i];
            if (t.hasAttribute('data-no-print-band') || t.closest('.bms-print-header, .bms-print-footer')) continue;
            var always = !!t.closest('[data-print-band="always"]');
            if (always ? bodyRows(t) < 1 : bodyRows(t) <= 10) continue;
            var foot = t.tFoot;
            if (!foot) {
                foot = document.createElement('tfoot');
                foot.className = 'bms-print-band';
                foot.appendChild(bandRow(t));
                t.appendChild(foot);
            } else if (foot.querySelector('.bms-print-band-row')) {
                continue;
            } else if (!isEmptyFoot(foot)) {
                foot.appendChild(bandRow(t));   // after the totals, repeats with them
            } else if (always) {
                foot.classList.add('bms-print-band-host');   // its own rows hidden while printing
                foot.appendChild(bandRow(t));
            }
        }
    }
    function removeBands() {
        var made = document.querySelectorAll('tfoot.bms-print-band, tr.bms-print-band-row');
        for (var i = 0; i < made.length; i++) made[i].parentNode && made[i].parentNode.removeChild(made[i]);
        var hosts = document.querySelectorAll('tfoot.bms-print-band-host');
        for (var j = 0; j < hosts.length; j++) hosts[j].classList.remove('bms-print-band-host');
    }
    window.addEventListener('beforeprint', addBands);
    window.addEventListener('afterprint', removeBands);
})();
</script>
BMSBAND;





?>

<!-- Bootstrap JS -->
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>

<!-- Global fix: keep Select2 (and other plugin) dropdowns from being closed by the
     Bootstrap modal focus-trap. Sets focus:false as the DEFAULT for every modal —
     present and future, however created — so click-and-search dropdowns stay open.
     No per-modal markup needed. This is the system-wide standard going forward. -->
<script>
    try {
        if (window.bootstrap && bootstrap.Modal && bootstrap.Modal.Default) {
            bootstrap.Modal.Default.focus = false;
        }
    } catch (e) { /* no-op */ }
    // Belt-and-suspenders: also stamp the attribute on any modals already in the DOM.
    document.querySelectorAll('.modal').forEach(function (m) {
        if (!m.hasAttribute('data-bs-focus')) m.setAttribute('data-bs-focus', 'false');
    });
</script>

<!-- Global fix: Bootstrap action-menu dropdowns clipped inside overflow containers.
     Row-action menus (products, services, invoices, etc.) live inside .table-responsive
     and often a rounded .card wrapper, both of which clip absolutely-positioned menus —
     so a menu only rendered in full for rows near the top; every row below got its menu
     cut off until the table was filtered/scrolled to bring that row into the unclipped
     area. Setting 'fixed' as the DEFAULT Popper strategy for every dropdown — present and
     future, however created — makes menus position against the viewport instead of their
     clipping ancestor, so they always render fully on top. No container overflow is
     touched, so tables never jump. Same technique as the modal focus-trap fix above. -->
<script>
    try {
        if (window.bootstrap && bootstrap.Dropdown && bootstrap.Dropdown.Default) {
            bootstrap.Dropdown.Default.popperConfig = function (defaultBsPopperConfig) {
                return Object.assign({}, defaultBsPopperConfig, { strategy: 'fixed' });
            };
        }
    } catch (e) { /* no-op */ }
</script>

<!-- Global Modal Close on Success -->
<script>
$(document).ajaxSuccess(function(event, xhr, settings, data) {
    // If the response indicates success, try to close any open modals
    // EXCLUSIONS:
    // 1. Only close modals if the request was NOT a GET request
    // 2. Do NOT close for activity logging or heartbeat requests
    const isLogRequest = settings.url.includes('log_activity') || settings.url.includes('log_audit');

    if (data && data.success === true && settings.type !== 'GET' && !isLogRequest) {
        const openModal = document.querySelector('.modal.show');
        // Opt-out for modals with their own multi-step flow (e.g. "Generate with
        // AI": generate -> review suggestion -> Use this), where a success:true
        // response is only an intermediate step, not "the record was saved,
        // close the dialog" — this global rule would otherwise slam the modal
        // shut before the user ever sees the result.
        if (openModal && openModal.getAttribute('data-no-autoclose') !== 'true') {
            const modalInstance = bootstrap.Modal.getInstance(openModal);
            if (modalInstance) {
                modalInstance.hide();
            }
        }
    }
});
</script>

<!-- DataTables JS
     `defer` lets these ~2.3 MB download in parallel instead of blocking the
     parser one tag at a time, so the page paints while they arrive. Execution
     order is preserved and all deferred scripts still run BEFORE
     DOMContentLoaded — every page initialises its table inside
     $(document).ready(), so DataTables is always present by then.
     Note: jszip/pdfmake/vfs_fonts are export-only, but DataTables Buttons hides
     the Excel/PDF buttons entirely when JSZip/pdfMake are absent, so they can be
     made lazy only together with an `available` override. Left loaded for now. -->
<script defer src="https://cdn.datatables.net/1.13.6/js/jquery.dataTables.min.js"></script>
<script defer src="https://cdn.datatables.net/1.13.6/js/dataTables.bootstrap5.min.js"></script>
<script defer src="https://cdn.datatables.net/buttons/2.4.1/js/dataTables.buttons.min.js"></script>
<script defer src="https://cdn.datatables.net/buttons/2.4.1/js/buttons.bootstrap5.min.js"></script>
<script defer src="https://cdnjs.cloudflare.com/ajax/libs/jszip/3.10.1/jszip.min.js"></script>
<script defer src="https://cdnjs.cloudflare.com/ajax/libs/pdfmake/0.2.7/pdfmake.min.js"></script>
<script defer src="https://cdnjs.cloudflare.com/ajax/libs/pdfmake/0.2.7/vfs_fonts.js"></script>
<script defer src="https://cdn.datatables.net/buttons/2.4.1/js/buttons.html5.min.js"></script>
<script defer src="https://cdn.datatables.net/buttons/2.4.1/js/buttons.print.min.js"></script>
<script defer src="https://cdn.datatables.net/responsive/2.5.0/js/dataTables.responsive.min.js"></script>
<script defer src="https://cdn.datatables.net/responsive/2.5.0/js/responsive.bootstrap5.min.js"></script>

<!-- Sitewide loading UX: top progress bar (automatic on every $.ajax call
     and internal link click) + shared BMSSkeleton helper for pages to opt in.
     Cache-busted with the file's mtime so an edit here is never served stale
     from a browser's heuristic cache (Apache sends no Cache-Control on static
     assets, so browsers may otherwise reuse an old copy for a while). -->
<script defer src="<?= getUrl('assets/js/loading.js') ?>?v=<?= @filemtime(__DIR__ . '/assets/js/loading.js') ?>"></script>

<!-- Summary-card labels follow the company's Text Display Case setting (see the file's header). -->
<script defer src="<?= getUrl('assets/js/bms-card-case.js') ?>?v=<?= @filemtime(__DIR__ . '/assets/js/bms-card-case.js') ?>"></script>