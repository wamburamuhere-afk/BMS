/**
 * bms-mobile-tables.js: phone labels for plain tables (plan: mobile_view_plan.md).
 *
 * Works with assets/css/bms-mobile.css. For every
 *   <table class="bms-stack-mobile">  or  <table class="bms-cards-mobile">
 * it copies each column header into the cells' data-label attribute, so the CSS can
 * show "Header: value" when the row is stacked on a phone. It also marks:
 *   td.bms-cell-full     a cell spanning the whole row (empty state / loading message)
 *   td.bms-cell-actions  the buttons column (header "Actions", or a header-less cell
 *                        holding only buttons / a dropdown)
 *   td.bms-cell-title    cards only: the first real column, shown as the card title
 *   td.bms-cell-sno      cards only: the S/No column (hidden on phones)
 *
 * Desktop (768px and up): does nothing. No attribute, class or element is added, so
 * the desktop page stays exactly as it was. Rows added later (Add Item, AJAX refresh,
 * JS-built popups) are labelled by a MutationObserver while on a phone.
 * No jQuery: also used by the superadmin pages.
 */
(function () {
    'use strict';
    if (window.bmsMobileTables) return;

    var MQ = window.matchMedia('screen and (max-width: 767.98px)');
    var SEL = 'table.bms-stack-mobile, table.bms-cards-mobile';
    var SNO = ['s/no', 's/no.', 'sno', '#', 'no', 'no.', 'na.', 'sn', 's.no', 's.n', 'sr', 'sr no', 'serial'];
    var ACTION_WORDS = ['actions', 'action', 'manage', 'options', 'option', 'vitendo', 'kitendo', 'hatua'];

    function norm(s) { return (s || '').replace(/\s+/g, ' ').trim(); }

    function isActionHeader(text) {
        var t = norm(text).toLowerCase();
        if (!t) return false;
        if (ACTION_WORDS.indexOf(t) !== -1) return true;
        var tr = window.bmsT ? norm(window.bmsT('Actions')).toLowerCase() : '';
        return !!tr && t === tr;
    }

    // Header text of a cell, ignoring hidden helper elements (sort icons, tooltips).
    function headText(th) {
        var c = th.cloneNode(true);
        c.querySelectorAll('.visually-hidden-focusable, script, style, .dropdown-menu').forEach(function (n) { n.remove(); });
        var t = norm(c.textContent);
        if (!t) {
            var vh = th.querySelector('.visually-hidden');
            if (vh) t = norm(vh.textContent);
        }
        if (!t && th.getAttribute('aria-label')) t = norm(th.getAttribute('aria-label'));
        if (!t && th.getAttribute('title')) t = norm(th.getAttribute('title'));
        return t;
    }

    // Column labels, honouring colspan/rowspan of a multi-row thead.
    // A table without <thead> uses its first row when that row is all <th>.
    function columnLabels(table) {
        var rows = [];
        if (table.tHead && table.tHead.rows.length) {
            rows = Array.prototype.slice.call(table.tHead.rows);
        } else if (table.tBodies[0] && table.tBodies[0].rows[0]) {
            var r0 = table.tBodies[0].rows[0];
            var allTh = r0.cells.length && Array.prototype.every.call(r0.cells, function (c) { return c.tagName === 'TH'; });
            if (allTh) { rows = [r0]; r0.classList.add('bms-head-row'); }
        }
        var grid = [];
        rows.forEach(function (row, ri) {
            grid[ri] = grid[ri] || [];
            var ci = 0;
            Array.prototype.forEach.call(row.cells, function (cell) {
                while (grid[ri][ci] !== undefined) ci++;
                var txt = headText(cell);
                for (var r = 0; r < (cell.rowSpan || 1); r++) {
                    grid[ri + r] = grid[ri + r] || [];
                    for (var c = 0; c < (cell.colSpan || 1); c++) grid[ri + r][ci + c] = txt;
                }
                ci += (cell.colSpan || 1);
            });
        });
        if (!grid.length) return [];
        var last = grid[grid.length - 1];
        // a grouped header ("Earnings" over "Basic | Allowance"): join group + column
        return last.map(function (txt, i) {
            if (grid.length > 1) {
                var top = grid[0][i];
                if (top && txt && top !== txt) return top + ' · ' + txt;
                return txt || top || '';
            }
            return txt || '';
        });
    }

    // A column headed "Action" is only a buttons column when its cell really holds buttons (or is empty):
    // an activity log's "Action" column is plain text.
    function holdsActions(td) {
        if (!norm(td.textContent) && !td.querySelector('img')) return true;
        return !!td.querySelector('button, .btn, .dropdown, [data-bs-toggle]');
    }

    function onlyButtons(td) {
        if (!td.children.length) return false;
        var text = norm(td.textContent);
        var hasBtn = td.querySelector('button, a.btn, .btn, .dropdown, [data-bs-toggle]');
        if (!hasBtn) return false;
        // icon-only or short button labels only
        var btnText = '';
        td.querySelectorAll('button, a.btn, .btn, .dropdown-menu').forEach(function (b) { btnText += ' ' + b.textContent; });
        return norm(btnText).length >= text.length - 2;
    }

    function labelTable(table) {
        if (!MQ.matches) return;
        var labels = columnLabels(table);
        var ncols = labels.length;
        var isCards = table.classList.contains('bms-cards-mobile');
        var actionIdx = -1;
        for (var i = labels.length - 1; i >= 0; i--) { if (isActionHeader(labels[i])) { actionIdx = i; break; } }

        Array.prototype.forEach.call(table.tBodies, function (tbody) {
            Array.prototype.forEach.call(tbody.rows, function (tr) {
                if (tr.classList.contains('bms-head-row')) return;
                var ci = 0, titleDone = false;
                Array.prototype.forEach.call(tr.cells, function (td) {
                    var span = td.colSpan || 1;
                    var label = labels[ci] || '';
                    if (!td.hasAttribute('data-label') || td.hasAttribute('data-bms-auto')) {
                        td.setAttribute('data-label', label);
                        td.setAttribute('data-bms-auto', '1');
                    }
                    if (ncols && span >= ncols - 1 && tr.cells.length <= 2 && span > 1) {
                        td.classList.add('bms-cell-full');
                        td.setAttribute('data-label', '');
                    }
                    if ((ci === actionIdx && holdsActions(td)) || (!label && onlyButtons(td))) {
                        td.classList.add('bms-cell-actions');
                    }
                    if (isCards && !td.classList.contains('bms-cell-full')) {
                        var l = norm(label).toLowerCase();
                        if (SNO.indexOf(l) !== -1) {
                            td.classList.add('bms-cell-sno');
                        } else if (!titleDone && label && !td.classList.contains('bms-cell-actions') && !td.querySelector('input[type="checkbox"]')) {
                            td.classList.add('bms-cell-title');
                            titleDone = true;
                        }
                    }
                    ci += span;
                });
            });
        });
        table.setAttribute('data-bms-labelled', '1');
    }

    function labelAll(root) {
        if (!MQ.matches) return;
        var scope = root && root.querySelectorAll ? root : document;
        if (scope.matches && scope.matches(SEL)) labelTable(scope);
        scope.querySelectorAll(SEL).forEach(labelTable);
    }

    // Re-label tables whose rows change (Add Item, AJAX reload, popups built in JS).
    var pending = [];
    var scheduled = false;
    function queue(table) {
        if (pending.indexOf(table) === -1) pending.push(table);
        if (scheduled) return;
        scheduled = true;
        (window.requestAnimationFrame || setTimeout)(function () {
            scheduled = false;
            var list = pending; pending = [];
            list.forEach(labelTable);
        });
    }
    var observer = null;
    function startObserver() {
        if (observer || !window.MutationObserver) return;
        observer = new MutationObserver(function (muts) {
            if (!MQ.matches) return;
            muts.forEach(function (m) {
                if (m.type !== 'childList') return;
                var t = m.target;
                var table = t.closest ? t.closest(SEL) : null;
                if (table) { queue(table); return; }
                Array.prototype.forEach.call(m.addedNodes, function (n) {
                    if (n.nodeType !== 1) return;
                    if (n.matches(SEL)) queue(n);
                    else if (n.querySelectorAll) n.querySelectorAll(SEL).forEach(queue);
                });
            });
        });
        observer.observe(document.body, { childList: true, subtree: true });
    }

    // ── Page header on phones ───────────────────────────────────────────
    // Most pages open with  <div class="d-flex justify-content-between"> title | buttons </div>.
    // On a phone the buttons squeeze the title into one word per line, their own text wraps
    // inside them, and the row runs wider than the screen, so the page slides sideways.
    // Mark that row (once, on phones only); bms-mobile.css stacks the title above the
    // buttons and lets the buttons wrap onto full-width rows.
    var HEAD_SKIP = '.modal, table, form, nav, .navbar, .offcanvas, .dropdown-menu, .dataTables_wrapper, ' +
                    '.bms-auto-cards, .swal2-container, #sidebar, .sidebar';
    function markPageHeads(root) {
        if (!MQ.matches) return;
        var scope = root && root.querySelectorAll ? root : document;
        var rows = scope.querySelectorAll('.d-flex.justify-content-between, .d-flex.justify-content-md-between');
        var done = 0;
        Array.prototype.forEach.call(rows, function (row) {
            if (done || row.classList.contains('bms-page-head') || row.closest(HEAD_SKIP)) return;
            var kids = Array.prototype.slice.call(row.children);
            if (kids.length < 2 || kids.length > 3) return;
            var titleKid = kids.filter(function (k) {
                return k.matches('h1, h2, h3, h4, .h1, .h2, .h3, .h4') || k.querySelector('h1, h2, h3, h4, .h1, .h2, .h3, .h4');
            })[0];
            if (!titleKid) return;
            // Inside a card only a big page title counts (a top "hero" card),
            // so card headers with a small h4/h5 title stay as they are.
            if (row.closest('.card') &&
                !(titleKid.matches('h1, h2, h3, .h1, .h2, .h3') || titleKid.querySelector('h1, h2, h3, .h1, .h2, .h3'))) return;
            var actionKids = kids.filter(function (k) {
                return k !== titleKid && (k.matches('.btn, .btn-group, .dropdown') || k.querySelector('.btn'));
            });
            if (!actionKids.length) return;
            row.classList.add('bms-page-head');
            titleKid.classList.add('bms-page-head-title');
            actionKids.forEach(function (k) { k.classList.add('bms-page-head-actions'); });
            done = 1;      // only the page's own header: the first such row
        });
    }

    function boot() {
        if (MQ.matches) { labelAll(document); startObserver(); }
        markPageHeads(document);   // returns at once on desktop
    }
    var onChange = function () { boot(); };
    if (MQ.addEventListener) MQ.addEventListener('change', onChange);
    else if (MQ.addListener) MQ.addListener(onChange);

    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot);
    else boot();
    window.addEventListener('load', function () { if (MQ.matches) labelAll(document); });

    window.bmsMobileTables = { refresh: labelAll, label: labelTable, pageHeads: markPageHeads };
})();
