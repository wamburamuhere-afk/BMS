/**
 * bms-mobile-cards.js
 * Global mobile card view system for BMS DataTable pages.
 *
 * Mobile  (< 768px) : always card view — search bar + filter pills shown; no toggle.
 * Desktop (≥ 768px) : toggle buttons (table ↔ card) in card-header; preference saved.
 * Print              : always table view — handled entirely by responsive.css @media print.
 */

// HTML-escape helper used by page-level card renderers (renderCards etc.). Many pages call
// safeOutput() without defining it; a page that declares its own keeps its own version.
if (typeof window.safeOutput !== 'function') {
    window.safeOutput = function (s) {
        return s == null ? '' : String(s).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    };
}

function bmsMobileCardsInstall($, late) {
    'use strict';
    if ($.fn && $.fn._bmsMobileCards) return;
    if ($.fn) $.fn._bmsMobileCards = true;

    var MOBILE_BREAK   = 768;
    var STORAGE_PREFIX = 'bms_view_';

    // ── Helpers ──────────────────────────────────────────────────────

    function isMobile() {
        return window.innerWidth < MOBILE_BREAK;
    }

    function storeView(key, view) {
        try { localStorage.setItem(STORAGE_PREFIX + key, view); } catch (e) {}
    }

    function getSavedView(key) {
        try { return localStorage.getItem(STORAGE_PREFIX + key); } catch (e) { return null; }
    }

    function hasBuiltinCardView() {
        return (
            $('#cardView').length > 0 ||
            $('#card-view-container').length > 0
        );
    }

    // <table data-bms-toggle="off">: the page has its own table/card switch, so no
    // second one is added on desktop. Phone behaviour is not affected.
    function hasOwnToggle(tableEl) {
        return !!tableEl && tableEl.getAttribute('data-bms-toggle') === 'off';
    }

    // ── Column detection ─────────────────────────────────────────────

    var SKIP_HEADERS = ['s/no', 's/no.', '#', 'sno', 'no.', 'no', 'na.', 'sl', 'sr', 'serial', 'sr no'];

    function detectTitleCol(headers) {
        for (var i = 0; i < headers.length; i++) {
            if (SKIP_HEADERS.indexOf(headers[i].toLowerCase().trim()) === -1) return i;
        }
        return 0;
    }

    function detectStatusCol(headers) {
        for (var i = 0; i < headers.length; i++) {
            var h = headers[i].toLowerCase().trim();
            if (h === 'status' || h === 'hali') return i;
        }
        return -1;
    }

    function detectActionsCol(headers) {
        // English + Swahili (sw: Vitendo, Kitendo, Simamia, Chaguo, Uendeshaji)
        var actionWords = ['actions', 'action', 'manage', 'options', 'operations', 'operation', 'option',
                           'vitendo', 'kitendo', 'simamia', 'chaguo', 'uendeshaji'];
        for (var i = headers.length - 1; i >= 0; i--) {
            if (actionWords.indexOf(headers[i].toLowerCase().trim()) !== -1) return i;
        }
        return -1;
    }

    // Fallback when the header word is not recognised (other language, empty header):
    // the last column whose cells hold a gear/dropdown menu is the actions column.
    function detectActionsColByContent(tableEl) {
        var rows = tableEl.querySelectorAll('tbody tr');
        var found = -1;
        for (var r = 0; r < rows.length && r < 6; r++) {
            var cells = Array.prototype.slice.call(rows[r].querySelectorAll('td')).filter(function (td) {
                return !td.classList.contains('d-none');
            });
            for (var c = cells.length - 1; c >= 0; c--) {
                if (cells[c].querySelector('.dropdown-menu')) { if (c > found) found = c; break; }
            }
        }
        return found;
    }

    // ── Action button builder ─────────────────────────────────────────

    function getButtonColor(text, iconClass) {
        var t  = text.toLowerCase();
        var ic = (iconClass || '').toLowerCase();
        if (t.indexOf('delete')     !== -1 || t.indexOf('trash')      !== -1 || t.indexOf('remove')  !== -1 || ic.indexOf('trash')  !== -1) return 'danger';
        if (t.indexOf('edit')       !== -1 || t.indexOf('pencil')     !== -1 || ic.indexOf('pencil')  !== -1)                               return 'warning';
        if (t.indexOf('view')       !== -1 || t.indexOf('detail')     !== -1 || ic.indexOf('eye')     !== -1)                               return 'primary';
        if (t.indexOf('approve')    !== -1 || t.indexOf('order')      !== -1 || t.indexOf('payment')  !== -1 ||
            ic.indexOf('check')     !== -1 || ic.indexOf('cart')      !== -1)                                                               return 'success';
        if (t.indexOf('new')        !== -1 || t.indexOf('create')     !== -1 || t.indexOf('add')      !== -1 || ic.indexOf('plus')   !== -1) return 'info';
        if (t.indexOf('suspend')    !== -1 || t.indexOf('deactivate') !== -1 || t.indexOf('pause')    !== -1)                               return 'warning';
        if (t.indexOf('activate')   !== -1 || t.indexOf('play')       !== -1 || t.indexOf('enable')   !== -1)                               return 'success';
        if (t.indexOf('blacklist')  !== -1 || t.indexOf('ban')        !== -1 || ic.indexOf('ban')     !== -1)                               return 'danger';
        if (t.indexOf('block')      !== -1 || t.indexOf('lock')       !== -1)                                                               return 'danger';
        return 'secondary';
    }

    var BTN_STYLE = 'style="flex:1;min-width:0;padding-left:0;padding-right:0;text-align:center;min-height:36px;"';

    function itemToButton(itemEl) {
        var href      = itemEl.getAttribute('href') || '#';
        var onclick   = itemEl.getAttribute('onclick') || '';
        var iconEl    = itemEl.querySelector('i');
        var iconClass = iconEl ? iconEl.className.trim() : 'bi bi-gear';
        var text      = itemEl.textContent.trim();
        var color     = getButtonColor(text, iconClass);
        var safeTitle = text.replace(/"/g, '&quot;');

        var isRealHref = href && href !== '#' && href.indexOf('javascript:') === -1;
        if (isRealHref) {
            return '<a href="' + href + '" class="btn btn-sm btn-outline-' + color + '" title="' + safeTitle + '" ' + BTN_STYLE + '><i class="' + iconClass + '"></i></a>';
        }
        var safeClick = onclick.replace(/"/g, '&quot;');
        return '<button type="button" class="btn btn-sm btn-outline-' + color + '" onclick="' + safeClick + '" title="' + safeTitle + '" ' + BTN_STYLE + '><i class="' + iconClass + '"></i></button>';
    }

    function cardT(k) { return window.bmsT ? window.bmsT(k) : k; }

    // Icon -> readable name, for icon-only buttons that carry no text/title.
    var ICON_LABELS = [
        ['eye', 'View'], ['pencil', 'Edit'], ['trash', 'Delete'], ['printer', 'Print'], ['download', 'Download'],
        ['check', 'Approve'], ['x-circle', 'Cancel'], ['x-octagon', 'Cancel'], ['cash', 'Record Payment'],
        ['plus', 'Add'], ['arrow-repeat', 'Renew'], ['envelope', 'Send'], ['send', 'Send'], ['copy', 'Duplicate'],
        ['lock', 'Lock'], ['unlock', 'Unlock'], ['clock-history', 'History']
    ];

    function labelFromIcon(iconClass) {
        var ic = (iconClass || '').toLowerCase();
        for (var i = 0; i < ICON_LABELS.length; i++) {
            if (ic.indexOf(ICON_LABELS[i][0]) !== -1) return cardT(ICON_LABELS[i][1]);
        }
        return cardT('Action');
    }

    // A loose button/link from an actions cell (not already a menu item) -> a named menu item.
    function looseToMenuItem(el) {
        var clone = el.cloneNode(true);
        var cls = (clone.getAttribute('class') || '').split(/\s+/).filter(function (c) {
            return c && c.indexOf('btn') !== 0 && c !== 'shadow-sm' && c !== 'flex-fill' && c !== 'flex-grow-1' && c !== 'w-100';
        });
        cls.push('dropdown-item', 'py-2');
        clone.setAttribute('class', cls.join(' '));
        clone.removeAttribute('style');
        if (clone.tagName === 'BUTTON' && !clone.getAttribute('type')) clone.setAttribute('type', 'button');
        var icon = clone.querySelector('i');
        var hasText = clone.textContent.replace(/\s+/g, '').length > 0;
        if (!hasText) {
            var name = (clone.getAttribute('title') || clone.getAttribute('aria-label') ||
                        clone.getAttribute('data-bs-original-title') || '').trim();
            if (!name) name = labelFromIcon(icon ? icon.className : '');
            if (icon) { icon.classList.add('me-2'); }
            var span = document.createElement('span');
            span.textContent = name;
            clone.appendChild(document.createTextNode(' '));
            clone.appendChild(span);
        } else if (icon) {
            icon.classList.add('me-2');
        }
        clone.removeAttribute('title');
        return '<li>' + clone.outerHTML + '</li>';
    }

    // Phone cards: ONE gear button; every action of the row is inside it, with its
    // real (translated) name — same as the Products page. strategy:fixed so the
    // card's overflow:hidden cannot clip the menu. Opt out per table with
    // data-actions-dropdown="off" (falls back to the old icon-button row).
    function buildActionDropdown(actionCell) {
        var menu = actionCell.querySelector('.dropdown-menu');
        var inner = '';

        // Some pages keep a desktop gear menu AND a duplicate row of icon buttons for phones in the
        // same cell; a loose button that does the same thing as a menu item is not listed twice.
        function actionKey(el) {
            var oc = (el.getAttribute('onclick') || '').replace(/\s+/g, '');
            var hr = el.getAttribute('href') || '';
            if (oc) return 'o:' + oc;
            if (hr && hr !== '#' && hr.indexOf('javascript:') !== 0) return 'h:' + hr;
            return '';
        }
        var menuKeys = {};
        if (menu) menu.querySelectorAll('.dropdown-item').forEach(function (it) { var k = actionKey(it); if (k) menuKeys[k] = true; });

        // Loose buttons/links that sit beside (or instead of) the row's own menu.
        Array.prototype.slice.call(actionCell.querySelectorAll('a, button')).forEach(function (el) {
            if (el.closest('.dropdown-menu')) return;
            var k = actionKey(el);
            if (k && menuKeys[k]) return;
            if (el.getAttribute('data-bs-toggle') === 'dropdown') return;
            if (el.classList.contains('dropdown-toggle')) return;
            inner += looseToMenuItem(el);
        });
        if (menu) {
            if (inner) inner += '<li><hr class="dropdown-divider"></li>';
            inner += menu.innerHTML;
        }
        if (!inner) return null;

        var html = '<div class="dropdown d-flex justify-content-end w-100">' +
            '<button type="button" class="btn btn-sm btn-outline-secondary dropdown-toggle px-2" ' +
            'data-bs-toggle="dropdown" data-bs-popper-config=\'{"strategy":"fixed"}\' aria-expanded="false" aria-label="' + cardT('Actions') + '">' +
            '<i class="bi bi-gear"></i></button>' +
            '<ul class="dropdown-menu dropdown-menu-end shadow-sm">' + inner + '</ul>' +
            '</div>';

        // The table row keeps its own copy of the menu: give the card copy unique ids so
        // sub-menu toggles (e.g. "#rfqTplSub12") act on the card's menu, not the hidden row.
        actionCell.querySelectorAll('[id]').forEach(function (el) {
            var id = el.id.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
            html = html.replace(new RegExp('(^|[^\\w-])' + id + '(?![\\w-])', 'g'), '$1' + el.id + '-card');
        });
        return html;
    }

    function buildActionButtons(actionCell, actionsLabel) {
        if (!actionCell) return '';

        var tbl = actionCell.closest ? actionCell.closest('table') : null;
        var mode = tbl ? tbl.getAttribute('data-actions-dropdown') : null;

        if (mode !== 'off') {
            var dd = buildActionDropdown(actionCell);
            if (dd) return dd;
            return actionCell.innerHTML;
        }

        var items = Array.prototype.slice.call(
            actionCell.querySelectorAll('.dropdown-item')
        ).filter(function (el) {
            return el.textContent.trim() && el.tagName !== 'HR';
        });

        if (items.length === 0) return actionCell.innerHTML;

        // Max 3 on mobile for a clean footer; 4 on desktop
        var maxBtns = isMobile() ? 3 : 4;
        var btns = '';
        items.slice(0, maxBtns).forEach(function (item) { btns += itemToButton(item); });
        return btns;
    }

    // ── Card builder ──────────────────────────────────────────────────

    function buildCard(trEl, headers, titleCol, statusCol, actionsCol) {
        // Exclude print-only hidden cells (d-none) so indices match visible headers
        var cells = Array.prototype.slice.call(trEl.querySelectorAll('td')).filter(function (td) {
            return !td.classList.contains('d-none');
        });
        if (cells.length === 0) return '';

        var tc         = titleCol < cells.length ? titleCol : 0;
        var titleHtml  = cells[tc] ? cells[tc].innerHTML : '';
        var statusHtml = (statusCol >= 0 && statusCol < cells.length) ? cells[statusCol].innerHTML : '';
        var actionCell = (actionsCol >= 0 && actionsCol < cells.length) ? cells[actionsCol] : null;

        var skipSet = {};
        skipSet[0]  = true;
        skipSet[tc] = true;
        if (statusCol  >= 0) skipSet[statusCol]  = true;
        if (actionsCol >= 0) skipSet[actionsCol] = true;

        var bodyHtml = '';
        for (var i = 0; i < cells.length && i < headers.length; i++) {
            if (skipSet[i]) continue;
            var label = headers[i];
            if (!label || SKIP_HEADERS.indexOf(label.toLowerCase()) !== -1) continue;
            var val = cells[i].innerHTML.trim();
            if (!val || val === '-') continue;
            bodyHtml += '<div class="bms-card-field">' +
                '<span class="bms-card-lbl">' + label + '</span>' +
                '<span class="bms-card-val">' + val + '</span>' +
                '</div>';
        }

        var actionBtns = buildActionButtons(actionCell, actionsCol >= 0 ? headers[actionsCol] : '');

        // Raw status text stored as data-status for pill filtering
        var statusText = (statusCol >= 0 && statusCol < cells.length)
            ? cells[statusCol].textContent.trim().toLowerCase()
            : '';

        return '<div class="col-xl-3 col-lg-4 col-md-6 col-12 bms-auto-card-item" data-status="' + statusText + '">' +
            '<div class="card h-100 border-0 shadow-sm" style="border-radius:10px;overflow:hidden;">' +
            '<div class="card-header d-flex justify-content-between align-items-start py-2 px-3 bms-card-hdr">' +
            '<div class="fw-bold" style="font-size:.88rem;max-width:72%;line-height:1.3;">' + titleHtml + '</div>' +
            '<div class="text-end flex-shrink-0">' + statusHtml + '</div>' +
            '</div>' +
            '<div class="card-body p-3" style="font-size:.84rem;">' +
            (bodyHtml || '<span class="text-muted small">—</span>') +
            '</div>' +
            '<div class="card-footer bg-white border-top d-flex align-items-center flex-nowrap gap-1 px-3 py-2">' +
            actionBtns +
            '</div>' +
            '</div>' +
            '</div>';
    }

    // ── Client-side filtering (mobile search + pills) ─────────────────

    function filterCards(tableId) {
        var container = document.getElementById(tableId + '-bms-cards');
        if (!container) return;

        var searchInput  = document.getElementById(tableId + '-mobile-search');
        var searchTerm   = searchInput ? searchInput.value.toLowerCase().trim() : '';
        // Once DataTables has searched the whole list for this word (client-side, or the
        // server), the cards it drew are the matches: no second filter on the card text.
        var t = document.getElementById(tableId);
        if (t && $.fn.dataTable && $.fn.dataTable.isDataTable(t) &&
            ($(t).DataTable().search() || '').toLowerCase().trim() === searchTerm) searchTerm = '';

        var items        = container.querySelectorAll('.bms-auto-card-item');
        var visibleCount = 0;

        items.forEach(function (item) {
            var cardText    = item.textContent.toLowerCase();
            var searchMatch = !searchTerm || (cardText.indexOf(searchTerm) !== -1);

            if (searchMatch) {
                item.style.display = '';
                visibleCount++;
            } else {
                item.style.display = 'none';
            }
        });

        // Show / hide no-results message
        var noResultsId  = tableId + '-no-results';
        var existingMsg  = document.getElementById(noResultsId);
        if (visibleCount === 0 && items.length > 0) {
            if (!existingMsg) {
                var div       = document.createElement('div');
                div.id        = noResultsId;
                div.className = 'col-12 text-center py-5 text-muted';
                div.innerHTML = '<i class="bi bi-search" style="font-size:2.5rem;display:block;margin-bottom:.5rem;opacity:.4;"></i>' + cardT('No matching records.');
                container.appendChild(div);
            }
        } else if (existingMsg) {
            existingMsg.remove();
        }
    }

    function clientSideDt(tableId) {
        var t = document.getElementById(tableId);
        if (!t || !$.fn.dataTable || !$.fn.dataTable.isDataTable(t)) return false;
        return !$(t).DataTable().settings()[0].oFeatures.bServerSide;
    }

    // ── Status pills: filter the WHOLE list, not only the cards on screen ──
    // Browser-held list : pills = every status in the Status column; a tap filters
    //                     that column through DataTables (all pages).
    // Server list       : pills = the page's own Status filter select (e.g. Invoices'
    //                     "Status"); a tap sets that select and reloads, so the server
    //                     filters every record. No such select: no pills (they could only
    //                     filter the page on screen, which hides records).

    function escRe(v) { return v.replace(/[.*+?^${}()|[\]\\]/g, '\\$&'); }

    function statusColumnIndex(tableEl) {
        var meta = tableEl._bmsCardMeta;
        if (!meta || meta.statusCol < 0 || !meta.headerCells[meta.statusCol]) return -1;
        try { return $(tableEl).DataTable().column(meta.headerCells[meta.statusCol]).index(); } catch (e) { return -1; }
    }

    function pageStatusSelect(tableEl) {
        var pane = tableEl.closest('.tab-pane');
        // Only a select this list actually sends to its server (read in its ajax "data"),
        // so a pill can never change an unrelated form field.
        var ajax = $(tableEl).DataTable().settings()[0].ajax;
        var ajaxSrc = typeof ajax === 'function' ? String(ajax) : (ajax && ajax.data ? String(ajax.data) : '');
        function sentByList(sel) {
            if (!ajaxSrc) return false;
            var name = sel.getAttribute('name') || '';
            return (sel.id && (ajaxSrc.indexOf('#' + sel.id) !== -1)) ||
                   (name && (ajaxSrc.indexOf('name="' + name + '"') !== -1 || ajaxSrc.indexOf("name='" + name + "'") !== -1)) ||
                   (sel.form && sel.form.id && ajaxSrc.indexOf(sel.form.id) !== -1);
        }
        var cands = Array.prototype.filter.call(document.querySelectorAll('select'), function (sel) {
            if (sel.closest('.modal, .swal2-container, .bms-mobile-controls, .dataTables_wrapper, table')) return false;
            if (pane && !pane.contains(sel)) return false;
            if (!sentByList(sel)) return false;
            var key = ((sel.id || '') + ' ' + (sel.getAttribute('name') || '')).toLowerCase();
            if (key.indexOf('status') === -1) return false;
            return Array.prototype.filter.call(sel.options, function (o) { return o.value !== ''; }).length >= 2;
        });
        // "status" before "payment_status"
        cands.sort(function (x, y) {
            var px = /payment/i.test((x.id || '') + (x.getAttribute('name') || '')) ? 1 : 0;
            var py = /payment/i.test((y.id || '') + (y.getAttribute('name') || '')) ? 1 : 0;
            return px - py;
        });
        return cands[0] || null;
    }

    function statusPillSource(tableId) {
        var tableEl = document.getElementById(tableId);
        if (!tableEl || !$.fn.dataTable || !$.fn.dataTable.isDataTable(tableEl)) return null;
        var dt = $(tableEl).DataTable();
        if (dt.settings()[0].oFeatures.bServerSide) {
            var sel = pageStatusSelect(tableEl);
            if (!sel) return null;
            var items = Array.prototype.filter.call(sel.options, function (o) { return o.value !== ''; })
                .map(function (o) { return { value: o.value, label: o.text.trim() }; });
            return { mode: 'select', select: sel, items: items, current: sel.value };
        }
        var col = statusColumnIndex(tableEl);
        if (col < 0) return null;
        var seen = {}, list = [];
        dt.column(col).nodes().each(function (td) {
            var txt = (td.textContent || '').replace(/\s+/g, ' ').trim();
            var key = txt.toLowerCase();
            if (txt && !seen[key]) { seen[key] = true; list.push({ value: key, label: txt.charAt(0).toUpperCase() + txt.slice(1) }); }
        });
        if (list.length < 2 || list.length > 15) return null;
        var cur = dt.column(col).search() || '';
        var m = /^\(\^\|\\s\)(.*)\(\\s\|\$\)$/.exec(cur);
        return { mode: 'column', col: col, items: list, current: m ? m[1].replace(/\\(.)/g, '$1') : '' };
    }

    function applyStatusPill(tableId, value) {
        var tableEl = document.getElementById(tableId);
        var src = statusPillSource(tableId);
        if (!src) return;
        var dt = $(tableEl).DataTable();
        if (src.mode === 'column') {
            dt.column(src.col).search(value ? '(^|\\s)' + escRe(value) + '(\\s|$)' : '', true, false).draw();
            return;
        }
        var sel = src.select;
        if (!value && !Array.prototype.some.call(sel.options, function (o) { return o.value === ''; })) return;
        sel.value = value;
        // Let the page react as if the user had picked it there; make sure the list reloads once.
        var asked = false;
        $(tableEl).one('preXhr.dt.bmsPill', function () { asked = true; });
        $(sel).trigger('change');
        setTimeout(function () {
            $(tableEl).off('preXhr.dt.bmsPill');
            if (!asked) dt.draw();
        }, 30);
    }

    function updateFilterPills(tableId) {
        var pillsContainer = document.getElementById(tableId + '-filter-pills');
        if (!pillsContainer) return;

        var src = statusPillSource(tableId);
        if (!src || !src.items.length) {
            pillsContainer.style.display = 'none';
            pillsContainer.innerHTML = '';
            return;
        }
        pillsContainer.style.display = '';

        var current = (src.current || '').toLowerCase();
        var html = '<button type="button" class="bms-filter-pill' + (current === '' ? ' active' : '') + '" data-filter="">' +
                   safeOutput(cardT('All')) + '</button>';
        src.items.forEach(function (it) {
            html += '<button type="button" class="bms-filter-pill' + (current === String(it.value).toLowerCase() ? ' active' : '') +
                    '" data-filter="' + safeOutput(it.value) + '">' + safeOutput(it.label) + '</button>';
        });
        pillsContainer.innerHTML = html;

        pillsContainer.querySelectorAll('.bms-filter-pill').forEach(function (pill) {
            pill.addEventListener('click', function () {
                pillsContainer.querySelectorAll('.bms-filter-pill').forEach(function (p) { p.classList.remove('active'); });
                pill.classList.add('active');
                applyStatusPill(tableId, pill.getAttribute('data-filter'));
            });
        });
    }

    // ── Inject mobile controls: search bar + filter pills ────────────
    // d-print-none ensures this is NEVER visible in print.
    // CSS Section 8d hides it on desktop (≥ 768px).

    function injectMobileControls(tableEl, tableId) {
        if (document.getElementById(tableId + '-mobile-controls')) return;

        var cardContainer = document.getElementById(tableId + '-bms-cards');
        if (!cardContainer) return;

        var html =
            '<div class="bms-mobile-controls d-print-none" id="' + tableId + '-mobile-controls">' +
                '<div class="bms-mobile-search-bar">' +
                    '<div class="input-group">' +
                        '<span class="input-group-text bg-white border-end-0 pe-1">' +
                            '<i class="bi bi-search text-muted" style="font-size:.85rem;"></i>' +
                        '</span>' +
                        '<input type="search" class="form-control border-start-0 ps-1" ' +
                               'placeholder="' + (window.bmsT ? bmsT('Search records...') : 'Search records...') + '" ' +
                               'id="' + tableId + '-mobile-search" autocomplete="off">' +
                    '</div>' +
                '</div>' +
                '<div class="bms-filter-pills" id="' + tableId + '-filter-pills" style="display:none;"></div>' +
            '</div>';

        cardContainer.insertAdjacentHTML('beforebegin', html);

        // Live search binding
        var searchInput = document.getElementById(tableId + '-mobile-search');
        if (searchInput) {
            var searchTimer = null;
            searchInput.addEventListener('input', function () {
                filterCards(tableId);
                // Search the whole list, not only the cards of the page on screen.
                var term = searchInput.value.trim();
                clearTimeout(searchTimer);
                searchTimer = setTimeout(function () {
                    var t = document.getElementById(tableId);
                    if (!t || !$.fn.dataTable || !$.fn.dataTable.isDataTable(t)) return;
                    var dt = $(t).DataTable();
                    if (dt.search() !== term) dt.search(term).draw();
                }, 350);
            });
        }

    }

    // ── Card rendering ────────────────────────────────────────────────

    function renderCards(tableEl, tableId, headers, titleCol, statusCol, actionsCol) {
        var container = document.getElementById(tableId + '-bms-cards');
        if (!container) return;

        container.innerHTML = '';

        if (actionsCol < 0) actionsCol = detectActionsColByContent(tableEl);

        var rows    = tableEl.querySelectorAll('tbody tr');
        var hasRows = false;

        rows.forEach(function (tr) {
            if (tr.classList.contains('dt-empty') || tr.querySelector('td.dataTables_empty')) return;
            var html = buildCard(tr, headers, titleCol, statusCol, actionsCol);
            if (html) { container.insertAdjacentHTML('beforeend', html); hasRows = true; }
        });

        if (!hasRows) {
            container.innerHTML =
                '<div class="col-12 text-center py-5 text-muted">' +
                '<i class="bi bi-inbox" style="font-size:3rem;display:block;margin-bottom:.5rem;opacity:.4;"></i>' +
                cardT('No records found.') + '</div>';
        }

        // Re-init Bootstrap dropdowns inside freshly rendered cards
        if (window.bootstrap && bootstrap.Dropdown) {
            container.querySelectorAll('[data-bs-toggle="dropdown"]').forEach(function (el) {
                new bootstrap.Dropdown(el);
            });
        }

        // Refresh status pills then re-apply any active filter/search
        updateFilterPills(tableId);
        filterCards(tableId);
    }

    // ── Toggle buttons — desktop / tablet only (≥ 768px) ─────────────
    // d-print-none keeps these off print. CSS Section 8d hides on mobile.

    function injectToggleButtons(tableEl, tableId) {
        if (document.getElementById(tableId + '-btn-tbl')) return;
        if (hasOwnToggle(tableEl)) return;

        var parentCard = tableEl.closest('.card') || tableEl.closest('.main-card');
        if (!parentCard) return;
        if (parentCard.querySelector('.bms-view-toggle')) return;

        // Skip cards whose header contains tab navigation — toggle buttons don't belong there
        var hdr = parentCard.querySelector('.card-header');
        if (hdr && hdr.querySelector('.nav-tabs, ul.nav')) return;

        var html =
            '<div class="btn-group bms-view-toggle shadow-sm d-print-none" role="group" style="margin-left:auto;flex-shrink:0;">' +
                '<button type="button" class="btn btn-light btn-sm border" id="' + tableId + '-btn-tbl" ' +
                    'style="min-width:36px;min-height:36px;" ' +
                    'onclick="window.bmsMobileCards.toggleAuto(\'' + tableId + '\',\'table\')" title="' + (window.bmsT ? bmsT('Table View') : 'Table View') + '">' +
                    '<i class="bi bi-table"></i>' +
                '</button>' +
                '<button type="button" class="btn btn-light btn-sm border" id="' + tableId + '-btn-crd" ' +
                    'style="min-width:36px;min-height:36px;" ' +
                    'onclick="window.bmsMobileCards.toggleAuto(\'' + tableId + '\',\'card\')" title="' + (window.bmsT ? bmsT('Card View') : 'Card View') + '">' +
                    '<i class="bi bi-grid"></i>' +
                '</button>' +
            '</div>';

        var cardHeader = parentCard.querySelector('.card-header');
        if (cardHeader) {
            if (!cardHeader.style.display) {
                cardHeader.style.display    = 'flex';
                cardHeader.style.alignItems = 'center';
                cardHeader.style.flexWrap   = 'wrap';
            }
            cardHeader.insertAdjacentHTML('beforeend', html);
        } else {
            parentCard.insertAdjacentHTML('beforebegin',
                '<div class="d-flex justify-content-end mb-2 d-print-none">' + html + '</div>');
        }
    }

    // ── View switcher (used by desktop toggle buttons) ────────────────

    function toggleAutoView(tableId, viewType, noStore) {
        var table = document.getElementById(tableId);
        if (!table) return;

        // With the page's own switch, this script's desktop view is always the table:
        // a "card" choice saved by the removed buttons must not hide it.
        if (!isMobile() && hasOwnToggle(table)) {
            viewType = 'table';
            noStore  = true;
        }

        var wrapper        = table.closest('.dataTables_wrapper') || table.closest('.table-responsive') || table.parentElement;
        var cardContainer  = document.getElementById(tableId + '-bms-cards');
        var mobileControls = document.getElementById(tableId + '-mobile-controls');
        var btnTbl         = document.getElementById(tableId + '-btn-tbl');
        var btnCrd         = document.getElementById(tableId + '-btn-crd');

        if (viewType === 'card') {
            if (wrapper)        wrapper.classList.add('d-none');
            if (cardContainer)  cardContainer.classList.remove('d-none');
            if (mobileControls) mobileControls.classList.remove('d-none'); // CSS still hides it on desktop
            if (btnTbl) { btnTbl.classList.remove('btn-primary', 'text-white'); btnTbl.classList.add('btn-light'); }
            if (btnCrd) { btnCrd.classList.add('btn-primary', 'text-white');    btnCrd.classList.remove('btn-light'); }
        } else {
            if (wrapper)        wrapper.classList.remove('d-none');
            if (cardContainer)  cardContainer.classList.add('d-none');
            if (mobileControls) mobileControls.classList.add('d-none');
            if (btnCrd) { btnCrd.classList.remove('btn-primary', 'text-white'); btnCrd.classList.add('btn-light'); }
            if (btnTbl) { btnTbl.classList.add('btn-primary', 'text-white');    btnTbl.classList.remove('btn-light'); }
        }

        if (!noStore) storeView(tableId, viewType); // Only save explicit user toggle choices
        schedulePhonePager(table);
    }

    // ── Enhance one DataTable ─────────────────────────────────────────

    function enhanceTable(dt, tableEl) {
        var tableId = tableEl.id;
        if (!tableId) return;

        var headerCells = tableEl.querySelectorAll('thead tr:last-child th');
        var headers = [];
        headerCells.forEach(function (th) { headers.push(th.textContent.trim()); });

        var titleCol   = detectTitleCol(headers);
        var statusCol  = detectStatusCol(headers);
        var actionsCol = detectActionsCol(headers);
        tableEl._bmsCardMeta = { headerCells: Array.prototype.slice.call(headerCells), statusCol: statusCol };

        // Create card container after the table wrapper
        if (!document.getElementById(tableId + '-bms-cards')) {
            var wrapper       = tableEl.closest('.dataTables_wrapper') || tableEl.closest('.table-responsive') || tableEl.parentElement;
            var cardContainer = document.createElement('div');
            cardContainer.id        = tableId + '-bms-cards';
            cardContainer.className = 'row g-3 bms-auto-cards d-none d-print-none';
            if (wrapper && wrapper.parentNode) {
                wrapper.parentNode.insertBefore(cardContainer, wrapper.nextSibling);
            }
        }

        // Desktop/tablet: toggle buttons (CSS hides on mobile)
        injectToggleButtons(tableEl, tableId);

        // Mobile: search bar + filter pills (CSS hides on desktop)
        injectMobileControls(tableEl, tableId);

        // Re-render cards on every DataTable draw (pagination / search / sort)
        dt.on('draw.bmsCards', function () {
            renderCards(tableEl, tableId, headers, titleCol, statusCol, actionsCol);
        });

        // Initial render
        renderCards(tableEl, tableId, headers, titleCol, statusCol, actionsCol);

        // Set initial view
        if (isMobile()) {
            toggleAutoView(tableId, 'card', true); // true = don't save; mobile auto-switch only
        } else {
            var saved = getSavedView(tableId);
            toggleAutoView(tableId, saved || 'table');
        }
    }

    // ── Handle pages with built-in card view ──────────────────────────

    function handleBuiltinCardView() {
        // Per-page modifications handle built-in card views (suppliers, customers, etc.)
    }

    // ── Plain-table enhancer (non-DataTable / custom-AJAX pages) ─────

    function enhancePlainTable(tableEl) {
        var tableId = tableEl.id;
        if (!tableId) return;

        // Use first header row; exclude print-only hidden headers (d-none) to handle
        // multi-row thead structures (e.g. performanceTable non-daily view)
        var headerCells = Array.prototype.slice.call(
            tableEl.querySelectorAll('thead tr:first-child th')
        ).filter(function (th) { return !th.classList.contains('d-none'); });
        var headers = [];
        headerCells.forEach(function (th) { headers.push(th.textContent.trim()); });

        var titleCol   = detectTitleCol(headers);
        var statusCol  = detectStatusCol(headers);
        var actionsCol = detectActionsCol(headers);

        if (!document.getElementById(tableId + '-bms-cards')) {
            var wrapper       = tableEl.closest('.table-responsive') || tableEl.parentElement;
            var cardContainer = document.createElement('div');
            cardContainer.id        = tableId + '-bms-cards';
            cardContainer.className = 'row g-3 bms-auto-cards d-none d-print-none';
            // <table data-bms-card-pager="25">: the phone cards get the card pager (25 a page).
            if (tableEl.hasAttribute('data-bms-card-pager')) {
                cardContainer.setAttribute('data-bms-card-pager', tableEl.getAttribute('data-bms-card-pager'));
            }
            if (wrapper && wrapper.parentNode) {
                wrapper.parentNode.insertBefore(cardContainer, wrapper.nextSibling);
            }
        }

        injectToggleButtons(tableEl, tableId);
        injectMobileControls(tableEl, tableId);

        if (!tableEl.getAttribute('data-bms-plain')) {
            tableEl.setAttribute('data-bms-plain', '1');
            if (isMobile()) {
                toggleAutoView(tableId, 'card', true); // true = don't save; mobile auto-switch only
            } else {
                var saved = getSavedView(tableId);
                toggleAutoView(tableId, saved || 'table');
            }
        }

        renderCards(tableEl, tableId, headers, titleCol, statusCol, actionsCol);
    }

    // ── Phone pager ───────────────────────────────────────────────────
    // On a phone the table is hidden behind its cards, and DataTables' own page
    // buttons and "Show" menu are hidden with it, so only the first page of rows
    // (usually 10) could ever be seen. Under the cards we add "1–10 of 60",
    // previous / next and, where the table has a "Show" menu of its own, that menu.
    // Works for the cards this script draws and for pages that draw their own cards
    // from the current page (#projectsCardGrid, #cardView …).
    // Opt out of the menu per table with data-bms-phone-length="off"; opt out of the
    // pager with data-bms-phone-pager="off".

    function isShown(el) {
        return !!(el && (el.offsetWidth || el.offsetHeight || el.getClientRects().length));
    }

    // Ids like #summaryCards / #btnCardView match the card-list selector but are stat tiles or buttons.
    var NOT_A_CARD_LIST = 'button, a, input, select, label, span, i, .btn, .btn-group';

    // Element holding the phone cards of this table, or null.
    function phoneCardHost(tableEl) {
        var auto = document.getElementById(tableEl.id + '-bms-cards');
        if (auto && isShown(auto)) return auto;

        // Page's own cards (#cardView, #projectsCardGrid …): the nearest shown card list
        // around the table, preferring the one that comes after it. Never looks outside
        // the table's own tab, modal or side panel.
        var FOLLOWS = 4; // Node.DOCUMENT_POSITION_FOLLOWING
        for (var node = tableEl.parentElement; node && node !== document.body; node = node.parentElement) {
            var found = Array.prototype.filter.call(node.querySelectorAll(CUSTOM_CARD_SEL), function (el) {
                return isShown(el) && !el.contains(tableEl) && !tableEl.contains(el) &&
                       !el.matches(NOT_A_CARD_LIST) && !/summary|stat|btn|button|toggle/i.test(el.id);
            });
            if (found.length) {
                for (var k = 0; k < found.length; k++) {
                    if (tableEl.compareDocumentPosition(found[k]) & FOLLOWS) return found[k];
                }
                return found[0];
            }
            if (node.matches('.tab-pane, .modal, .offcanvas')) break;
        }
        return null;
    }

    // The element whose children are the cards (a list may wrap them in one inner row).
    function phoneCardList(host) {
        var el = host;
        while (el.children.length === 1 && el.firstElementChild.children.length > 1 &&
               !el.firstElementChild.classList.contains('card')) {
            el = el.firstElementChild;
        }
        return el;
    }

    // Cards in the host (one per row of the current page when the page draws them from it).
    function phoneCardCount(host) {
        var auto = host.querySelectorAll('.bms-auto-card-item');
        if (auto.length) return auto.length;
        return Array.prototype.filter.call(phoneCardList(host).children, function (c) {
            return !c.classList.contains('bms-phone-pager') && c.tagName !== 'SCRIPT' && c.tagName !== 'TEMPLATE';
        }).length;
    }

    function phoneLengthMenu(settings) {
        var m = settings.aLengthMenu || [10, 25, 50, 100];
        var vals = Array.isArray(m[0]) ? m[0] : m;
        var labels = Array.isArray(m[0]) ? (m[1] || m[0]) : m;
        return vals.map(function (v, i) {
            var n = parseInt(v, 10);
            return { value: n, label: n === -1 ? cardT('All') : String(labels[i]) };
        });
    }

    function removePhonePager(tableId) {
        [tableId + '-phone-pager', tableId + '-phone-len'].forEach(function (id) {
            var old = document.getElementById(id);
            if (old) old.parentNode.removeChild(old);
        });
    }

    // The page's own "Show" select for this table (Projects' #pageLengthSelect, Invoices'
    // #filter_limit …), when it is on screen. Then the cards need no second one.
    function pageOwnLengthSelect(tableEl) {
        var tableId = tableEl.id, onlyTable = $.fn.dataTable.tables().length === 1;
        var wrap = tableEl.closest('.dataTables_wrapper');
        return Array.prototype.filter.call(document.querySelectorAll('select'), function (sel) {
            if (sel.closest('.bms-phone-len-bar, .bms-phone-pager, .modal') || (wrap && wrap.contains(sel))) return false;
            if (!isShown(sel)) return false;
            var onch = sel.getAttribute('onchange') || '';
            if (onch.indexOf('page.len') !== -1) return onch.indexOf(tableId) !== -1 || onlyTable;
            var key = (sel.id || '') + ' ' + (sel.getAttribute('name') || '');
            if (!/(page.?len|length|limit|entries|per.?page)/i.test(key)) return false;
            var vals = Array.prototype.map.call(sel.options, function (o) { return o.value; });
            return vals.length > 1 && vals.every(function (v) { return /^-?\d+$/.test(v) || /^all$/i.test(v); }) && onlyTable;
        })[0] || null;
    }

    function phoneInfoText(info) {
        return (info.recordsDisplay ? info.start + 1 : 0) + '–' + info.end + ' ' + cardT('of') + ' ' +
               info.recordsDisplay.toLocaleString();
    }

    function placeBefore(el, ref) { if (el.nextElementSibling !== ref) ref.parentNode.insertBefore(el, ref); }
    function placeAfter(el, ref)  { if (el.previousElementSibling !== ref) ref.parentNode.insertBefore(el, ref.nextSibling); }

    // The DataTable behind a table. Some pages load their own copy of DataTables before the
    // footer loads the shared one (Bank Statement, Payment Vouchers), so the shared copy does
    // not know the table and isDataTable() says no. On a phone we then use the copy that drew
    // it, remembered from its draw event.
    var drawnTables = [];
    function dtApiFor(tableEl) {
        if ($.fn.dataTable && $.fn.dataTable.isDataTable(tableEl)) return $(tableEl).DataTable();
        var s = tableEl._bmsDtSettings;
        if (isMobile() && !window.BMS_SMART_POS && s && s.nTable === tableEl && s.oInstance && typeof s.oInstance.api === 'function') {
            return s.oInstance.api();
        }
        return null;
    }

    function renderPhonePager(tableEl) {
        if (!tableEl || !tableEl.id) return;
        var dt = dtApiFor(tableEl);
        if (!dt) return;
        var tableId = tableEl.id;
        if (tableEl.getAttribute('data-bms-phone-pager') === 'off') { removePhonePager(tableId); return; }

        var ownPager = document.getElementById(tableId + '_paginate');
        if (ownPager && isShown(ownPager)) { removePhonePager(tableId); return; }

        var host = phoneCardHost(tableEl);
        var info = dt.page.info();
        // Cards that show every row (not just this page) need no pager.
        if (!host || phoneCardCount(host) !== dt.rows({ page: 'current' }).count()) { removePhonePager(tableId); return; }

        var settings = dt.settings()[0];
        var ownLength = document.getElementById(tableId + '_length');
        // A length menu the page itself tucked away (dom '<"d-none" l>'), or a "Show" select of
        // the page's own on screen, means no second one is added.
        var pageHidLength = ownLength && ownLength.parentElement && ownLength.parentElement.classList.contains('d-none');
        var menu = (ownLength && !isShown(ownLength) && !pageHidLength && !pageOwnLengthSelect(tableEl) &&
                    tableEl.getAttribute('data-bms-phone-length') !== 'off')
            ? phoneLengthMenu(settings) : [];
        var smallest = menu.reduce(function (a, o) { return o.value > 0 && o.value < a ? o.value : a; }, Infinity);

        // ── Above the cards: "1–10 of 54 … Show: [10]" (only when there is a Show menu to offer)
        var bar = document.getElementById(tableId + '-phone-len');
        if (menu.length && info.recordsDisplay > smallest) {
            if (!bar) {
                bar = document.createElement('div');
                bar.id = tableId + '-phone-len';
                bar.className = 'bms-phone-len-bar d-flex align-items-center justify-content-between flex-nowrap gap-2 px-2 py-2 d-print-none';
            }
            placeBefore(bar, host);
            var opts = menu.map(function (o) {
                return '<option value="' + o.value + '"' + (o.value === info.length ? ' selected' : '') + '>' + o.label + '</option>';
            }).join('');
            bar.innerHTML = '<div class="small text-muted text-nowrap">' + phoneInfoText(info) + '</div>' +
                '<label class="d-flex align-items-center gap-1 small text-muted mb-0 text-nowrap">' + cardT('Show:') +
                '<select class="form-select form-select-sm bms-phone-len" style="width:auto;">' + opts + '</select></label>';
            bar.querySelector('.bms-phone-len').addEventListener('change', function () {
                dt.page.len(parseInt(this.value, 10)).draw();
            });
        } else if (bar) {
            bar.parentNode.removeChild(bar);
        }

        // ── Under the cards: "1–10 of 54   ‹ 1 / 6 ›", as on Projects
        var pager = document.getElementById(tableId + '-phone-pager');
        if (info.pages <= 1) { if (pager) pager.parentNode.removeChild(pager); return; }
        if (!pager) {
            pager = document.createElement('div');
            pager.id = tableId + '-phone-pager';
            pager.className = 'bms-phone-pager d-flex align-items-center justify-content-between flex-nowrap gap-2 px-2 py-2 mb-3 d-print-none';
        }
        placeAfter(pager, host);
        pager.innerHTML =
            '<div class="small text-muted text-nowrap">' + phoneInfoText(info) + '</div>' +
            '<div class="btn-group btn-group-sm flex-shrink-0" role="group">' +
                '<button type="button" class="btn btn-outline-secondary bms-phone-prev" aria-label="' + cardT('Previous page') + '"' +
                    (info.page <= 0 ? ' disabled' : '') + ' style="min-width:40px;min-height:36px;"><i class="bi bi-chevron-left"></i></button>' +
                '<span class="btn btn-outline-secondary disabled text-nowrap" style="min-height:36px;opacity:1;">' + (info.page + 1) + ' / ' + info.pages + '</span>' +
                '<button type="button" class="btn btn-outline-secondary bms-phone-next" aria-label="' + cardT('Next page') + '"' +
                    (info.page >= info.pages - 1 ? ' disabled' : '') + ' style="min-width:40px;min-height:36px;"><i class="bi bi-chevron-right"></i></button>' +
            '</div>';

        function goTo(where) {
            dt.page(where).draw('page');
            var top = document.getElementById(tableId + '-mobile-controls') || bar || host;
            if (top && top.scrollIntoView) top.scrollIntoView({ block: 'start', behavior: 'smooth' });
        }
        pager.querySelector('.bms-phone-prev').addEventListener('click', function () { goTo('previous'); });
        pager.querySelector('.bms-phone-next').addEventListener('click', function () { goTo('next'); });
    }

    function schedulePhonePager(tableEl, delay) {
        clearTimeout(tableEl._bmsPhonePagerTimer);
        tableEl._bmsPhonePagerTimer = setTimeout(function () { renderPhonePager(tableEl); }, delay || 0);
    }

    function refreshAllPhonePagers(delay) {
        var all = $.fn.dataTable ? $.fn.dataTable.tables() : [];
        drawnTables.forEach(function (t) { if (all.indexOf(t) === -1 && document.body.contains(t)) all.push(t); });
        all.forEach(function (t) { schedulePhonePager(t, delay); });
    }

    // ── Public API ────────────────────────────────────────────────────

    window.bmsMobileCards = {
        toggleAuto:     toggleAutoView,
        phonePager:     renderPhonePager,
        enhance:        enhanceTable,
        renderForTable: function (tableId) {
            var el = document.getElementById(tableId);
            if (el) enhancePlainTable(el);
        }
    };

    // ── Pages that draw their OWN cards (#cardView …) ─────────────────
    // Their card footers are rows of icon-only buttons (no names). Turn every such row
    // into ONE gear button whose menu lists the same actions with real names. The ORIGINAL
    // buttons are moved (not copied) into the menu, so their onclick / delegated handlers
    // keep working. Rows that already have a gear, or buttons that already carry text, are left alone.

    // Containers pages use for their own card lists (names differ per page), plus any card footer.
    // Containers pages use for their own card lists (names differ per page).
    var CUSTOM_CARD_SEL = '#cardView, #card-view-container, [id$="CardView"], [id$="cardView"], [id$="CardGrid"], ' +
                          '[id$="Cards"], [id^="cards"], [id$="CardsContainer"]';

    function isIconOnlyBtn(el) {
        return el.textContent.replace(/\s+/g, '').length === 0 && !!el.querySelector('i, svg');
    }

    function isBtnEl(el) {
        return !!(el.matches && el.matches('a.btn, button.btn'));
    }

    var GEAR_SKIP = '.dropdown-menu, form, .modal, table, .card-header, .btn-group, .btn-toolbar, .input-group, [role="group"]';

    // allowText=true  -> rows of buttons may carry text (card lists the page builds itself)
    // allowText=false -> only rows of icon-only buttons (any other card footer on the site)
    function gearifyRow(row, allowText) {
        if (row.closest(GEAR_SKIP) || row.matches('.btn-group, .btn-toolbar, .input-group, [role="group"]')) return;
        if (row.querySelector(':scope > .dropdown, :scope > .dropdown-menu')) return;

        // Buttons directly in the row, or alone inside a thin wrapper (<div class="col-6"><a class="btn">).
        var btns = [], wrappers = [];
        Array.prototype.forEach.call(row.children, function (c) {
            if (isBtnEl(c)) { btns.push(c); return; }
            if (c.children.length === 1 && isBtnEl(c.firstElementChild) &&
                c.textContent.replace(/\s+/g, '') === c.firstElementChild.textContent.replace(/\s+/g, '')) {
                btns.push(c.firstElementChild); wrappers.push(c);
            }
        });
        if (!btns.length) return;
        if (btns.some(function (b) { return b.classList.contains('dropdown-toggle') || b.getAttribute('data-bs-toggle') === 'dropdown'; })) return;

        var allIcons = btns.every(isIconOnlyBtn);
        if (allowText) {
            if (!(btns.length >= 2 || allIcons)) return;      // a lone named button stays as it is
        } else if (!allIcons) {
            return;
        }

        var wrap = document.createElement('div');
        wrap.className = 'dropdown d-flex justify-content-end w-100';
        wrap.setAttribute('data-bms-gear', '1');
        wrap.innerHTML =
            '<button type="button" class="btn btn-sm btn-outline-secondary dropdown-toggle px-2" ' +
            'data-bs-toggle="dropdown" data-bs-popper-config=\'{"strategy":"fixed"}\' aria-expanded="false" aria-label="' + cardT('Actions') + '">' +
            '<i class="bi bi-gear"></i></button><ul class="dropdown-menu dropdown-menu-end shadow-sm"></ul>';
        var ul = wrap.querySelector('ul');

        btns.forEach(function (b) {
            var icon = b.querySelector('i');
            var hasText = b.textContent.replace(/\s+/g, '').length > 0;
            var name = (b.getAttribute('title') || b.getAttribute('aria-label') ||
                        b.getAttribute('data-bs-original-title') || '').trim();
            if (!hasText && !name) name = labelFromIcon(icon ? icon.className : '');
            var keep = (b.getAttribute('class') || '').split(/\s+/).filter(function (c) {
                return c && c.indexOf('btn') !== 0 && c !== 'shadow-sm' && c !== 'flex-fill' && c !== 'flex-grow-1' && c !== 'w-100';
            });
            keep.push('dropdown-item', 'py-2');
            b.setAttribute('class', keep.join(' '));
            b.removeAttribute('style');
            b.removeAttribute('title');
            if (icon) icon.classList.add('me-2');
            if (!hasText) {
                b.setAttribute('aria-label', name);
                var span = document.createElement('span');
                span.textContent = name;
                b.appendChild(document.createTextNode(' '));
                b.appendChild(span);
            }
            var li = document.createElement('li');
            li.appendChild(b);
            ul.appendChild(li);
        });

        wrappers.forEach(function (w) { if (w.parentNode) w.parentNode.removeChild(w); });
        row.appendChild(wrap);
        row.setAttribute('data-bms-gear-row', '1');
        if (window.bootstrap && bootstrap.Dropdown) {
            new bootstrap.Dropdown(wrap.querySelector('[data-bs-toggle="dropdown"]'));
        }
    }

    function gearifyIn(root, allowText) {
        var rows = Array.prototype.slice.call(root.querySelectorAll('div, footer'));
        rows.unshift(root);
        rows.forEach(function (row) {
            if (row.getAttribute('data-bms-gear-row')) return;
            gearifyRow(row, allowText);
        });
    }

    function gearifyCustomCards() {
        document.querySelectorAll(CUSTOM_CARD_SEL).forEach(function (cont) { gearifyIn(cont, true); });
        document.querySelectorAll('.card-footer').forEach(function (f) {
            if (f.closest(CUSTOM_CARD_SEL)) return;     // already handled above
            gearifyIn(f, false);
        });
    }

    var gearTimer = null;
    function scheduleGearify() {
        clearTimeout(gearTimer);
        gearTimer = setTimeout(gearifyCustomCards, 40);
    }

    // ── Bootstrap ─────────────────────────────────────────────────────

    function boot() {
        handleBuiltinCardView();

        // Custom card lists (#cardView …): icon-only footer buttons -> one named gear menu.
        gearifyCustomCards();
        if (window.MutationObserver) {
            new MutationObserver(scheduleGearify).observe(document.body, { childList: true, subtree: true });
        }

        if (!hasBuiltinCardView()) {
            $(document).on('init.dt', function (e, settings) {
                var tableEl = settings.nTable;
                if (!tableEl.id) return;
                // Page renders its own cards for this table (e.g. #kycCardView) — don't add a second set
                if (tableEl.getAttribute('data-bms-cards') === 'off') return;

                setTimeout(function () {
                    var dt = $(tableEl).DataTable();
                    enhanceTable(dt, tableEl);
                }, 50);
            });
        }

        // Page buttons under the cards: redraw after every DataTable draw (paging,
        // search, sort, reload) once the page has drawn its own cards.
        $(document).on('draw.dt.bmsPhonePager', function (e, settings) {
            if (!settings || !settings.nTable) return;
            settings.nTable._bmsDtSettings = settings;
            if (drawnTables.indexOf(settings.nTable) === -1) drawnTables.push(settings.nTable);
            schedulePhonePager(settings.nTable);
        });
        // While the next page loads, dim the cards: DataTables' own "Processing…" sits in
        // the hidden table, so on a phone nothing showed that 25 / 50 / Next was on its way.
        $(document).on('processing.dt.bmsPhonePager', function (e, settings, busy) {
            if (!settings || !settings.nTable) return;
            var host = phoneCardHost(settings.nTable);
            var pager = document.getElementById(settings.nTable.id + '-phone-pager');
            var bar   = document.getElementById(settings.nTable.id + '-phone-len');
            [host, pager, bar].forEach(function (el) {
                if (!el) return;
                el.style.opacity = busy ? '0.5' : '';
                el.style.pointerEvents = busy ? 'none' : '';
            });
        });
        // Pages that switch table/cards with their own buttons or on resize.
        $(document).on('click', '[onclick*="View("], [onclick*="view("]', function () { refreshAllPhonePagers(60); });
        $(window).on('resize', function () { refreshAllPhonePagers(400); });

        // Window resize: adapt view when crossing the mobile breakpoint
        var resizeTimer;
        $(window).on('resize', function () {
            clearTimeout(resizeTimer);
            resizeTimer = setTimeout(function () {
                $('.bms-auto-cards').each(function () {
                    var tableId = this.id.replace('-bms-cards', '');
                    if (isMobile()) {
                        toggleAutoView(tableId, 'card', true); // true = don't save; mobile auto-switch only
                    } else {
                        var saved = getSavedView(tableId);
                        toggleAutoView(tableId, saved || 'table'); // desktop: restore preference
                    }
                });
            }, 300);
        });
    }
    // Installed late (a page loaded jQuery a second time): the page is parsed, start now so the
    // handlers are in place before the page's own ready code builds its tables.
    if (late) boot(); else $(document).ready(boot);

    if ($.fn && !window.bmsMobileCardsFirstJQ) window.bmsMobileCardsFirstJQ = $;
}
bmsMobileCardsInstall(jQuery, false);

// Pages that load jQuery a second time (Bank Reconciliation, Transactions) build their tables
// with that second copy, which this script never hears from, so on a phone they stayed sliding
// tables. On a phone only, install the script on the second copy too, before its ready code runs
// (this listener was added before the page's second jQuery added its own). Desktop: nothing.
document.addEventListener('DOMContentLoaded', function () {
    var second = window.jQuery;
    if (!second || second === window.bmsMobileCardsFirstJQ || !second.fn || second.fn._bmsMobileCards) return;
    if (!window.matchMedia('(max-width: 767.98px)').matches || window.BMS_SMART_POS) return;
    bmsMobileCardsInstall(second, true);
});

// ── Phone pager for card lists that hold every row ───────────────────
// Some pages build their phone cards from all their data (a PHP loop, a JSON list), so a
// phone showed every card at once with no next / previous. Mark the element whose children
// are the cards with data-bms-card-pager="25" (or a <tbody> whose rows are phone cards):
// on a phone only 25 show at a time, with "1–25 of 60  ‹ 1 / 3 ›" under them, the same line
// as the DataTable lists. Cards the page itself hides (its own search / filter) are left out
// of the count. Desktop (768px and up): nothing is hidden and no element is added.
(function () {
    'use strict';
    if (window.bmsCardPager) return;
    var MQ = window.matchMedia('(max-width: 767.98px)');
    var SEL = '[data-bms-card-pager]:not(table)';   // on a <table> it is only passed on to its auto cards
    var OFF = 'bms-cp-off';

    function T(k) { return window.bmsT ? window.bmsT(k) : k; }

    function items(list) {
        return Array.prototype.filter.call(list.children, function (c) {
            return !c.classList.contains('bms-phone-pager') && c.tagName !== 'SCRIPT' && c.tagName !== 'TEMPLATE' &&
                   !c.hasAttribute('data-bms-cp-skip');
        });
    }

    // Hidden by the page itself (filter, search, empty-state swap), not by this pager.
    function pageHid(el) {
        if (el.classList.contains('d-none') || el.style.display === 'none') return true;
        if (el.tagName === 'TR' && el.querySelector('td[colspan]') && el.cells.length === 1) return true; // "No records" row
        return false;
    }

    function pagerAnchor(list) {
        if (list.tagName === 'TBODY') return list.closest('.table-responsive') || list.closest('table');
        return list;
    }

    function removePager(list) {
        var p = list._bmsCpPager;
        if (p && p.parentNode) p.parentNode.removeChild(p);
        list._bmsCpPager = null;
    }

    function render(list) {
        var all = items(list);
        if (!MQ.matches || window.BMS_SMART_POS) { // desktop (or Smart POS): every card shows, no pager
            all.forEach(function (c) { c.classList.remove(OFF); });
            removePager(list);
            return;
        }
        var per = parseInt(list.getAttribute('data-bms-card-pager'), 10) || 25;
        var shown = all.filter(function (c) { return !pageHid(c); });
        var sig = shown.length + ':' + all.length;
        if (list._bmsCpSig !== sig) { list._bmsCpPage = 0; list._bmsCpSig = sig; }
        var pages = Math.max(1, Math.ceil(shown.length / per));
        var page = Math.min(list._bmsCpPage || 0, pages - 1);
        list._bmsCpPage = page;

        all.forEach(function (c) { c.classList.remove(OFF); });
        shown.forEach(function (c, i) { if (i < page * per || i >= (page + 1) * per) c.classList.add(OFF); });

        if (pages <= 1) { removePager(list); return; }
        var pager = list._bmsCpPager;
        if (!pager) {
            pager = document.createElement('div');
            pager.className = 'bms-phone-pager d-flex align-items-center justify-content-between flex-nowrap gap-2 px-2 py-2 mb-3 d-print-none';
            pager.setAttribute('data-bms-cp-for', '1');
            list._bmsCpPager = pager;
        }
        var anchor = pagerAnchor(list);
        if (anchor.nextElementSibling !== pager) anchor.parentNode.insertBefore(pager, anchor.nextSibling);
        var start = page * per + 1, end = Math.min((page + 1) * per, shown.length);
        pager.innerHTML =
            '<div class="small text-muted text-nowrap">' + start + '–' + end + ' ' + T('of') + ' ' + shown.length.toLocaleString() + '</div>' +
            '<div class="btn-group btn-group-sm flex-shrink-0" role="group">' +
                '<button type="button" class="btn btn-outline-secondary bms-phone-prev" aria-label="' + T('Previous page') + '"' +
                    (page <= 0 ? ' disabled' : '') + ' style="min-width:40px;min-height:36px;"><i class="bi bi-chevron-left"></i></button>' +
                '<span class="btn btn-outline-secondary disabled text-nowrap" style="min-height:36px;opacity:1;">' + (page + 1) + ' / ' + pages + '</span>' +
                '<button type="button" class="btn btn-outline-secondary bms-phone-next" aria-label="' + T('Next page') + '"' +
                    (page >= pages - 1 ? ' disabled' : '') + ' style="min-width:40px;min-height:36px;"><i class="bi bi-chevron-right"></i></button>' +
            '</div>';
        function go(d) {
            list._bmsCpPage = page + d;
            render(list);
            var top = anchor.previousElementSibling && anchor.previousElementSibling.matches('.bms-phone-len-bar') ? anchor.previousElementSibling : anchor;
            if (top.scrollIntoView) top.scrollIntoView({ block: 'start', behavior: 'smooth' });
        }
        pager.querySelector('.bms-phone-prev').addEventListener('click', function () { go(-1); });
        pager.querySelector('.bms-phone-next').addEventListener('click', function () { go(1); });
    }

    var timer = null;
    function renderAll() {
        clearTimeout(timer);
        timer = setTimeout(function () {
            document.querySelectorAll(SEL).forEach(function (list) {
                list._bmsCpBusy = true;
                try { render(list); } finally { list._bmsCpBusy = false; }
            });
            // Lists removed from the page take their pager with them.
            document.querySelectorAll('[data-bms-cp-for]').forEach(function (p) {
                var ok = false;
                document.querySelectorAll(SEL).forEach(function (l) { if (l._bmsCpPager === p) ok = true; });
                if (!ok && p.parentNode) p.parentNode.removeChild(p);
            });
        }, 30);
    }

    function start() {
        renderAll();
        if (window.MutationObserver) {
            new MutationObserver(function (muts) {
                if (!document.querySelector(SEL) && !document.querySelector('[data-bms-cp-for]')) return; // no such list here
                // Our own class changes and pager redraws are not news.
                var news = muts.some(function (m) {
                    if (m.type === 'attributes' && m.attributeName === 'class' && m.target.parentElement &&
                        m.target.parentElement.matches(SEL)) {
                        var was = (m.oldValue || '').split(/\s+/).filter(function (c) { return c && c !== OFF; }).join(' ');
                        var now = (m.target.getAttribute('class') || '').split(/\s+/).filter(function (c) { return c && c !== OFF; }).join(' ');
                        return was !== now;
                    }
                    if (m.target.closest && m.target.closest('[data-bms-cp-for]')) return false;
                    return true;
                });
                if (news) renderAll();
            }).observe(document.body, { childList: true, subtree: true, attributes: true, attributeOldValue: true, attributeFilter: ['class', 'style'] });
        }
        if (MQ.addEventListener) MQ.addEventListener('change', renderAll); else if (MQ.addListener) MQ.addListener(renderAll);
    }

    window.bmsCardPager = { refresh: renderAll };
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start); else start();
})();
