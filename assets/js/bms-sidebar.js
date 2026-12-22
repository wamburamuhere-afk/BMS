/*
 * BMS side menu — behaviour for the layout in assets/css/bms-sidebar.css (Company Profile › Appearance).
 * Works on the header's own menu markup, so it never shows a page the user cannot open.
 *   one menu   : choose a menu (Sales, Finance, …) and only its pages show. A blue button on a computer and
 *                "← All menus" on a phone bring the menus back, in the top bar's own order
 *   headings   : a long menu (Finance, Operations, Reports) opens one of its headings at a time
 *   project    : inside a project the side shows that project's own sections (the page's tab row moves here)
 *   search     : filters every page in the menu (Ctrl/⌘ K)
 *   pins       : ☆ on a page keeps it under "Pinned" — per person, this browser; only pages still in the menu show
 *   counts     : red numbers from header.php (window.BMS_SIDE.counts); clicking one opens exactly those rows
 *   fold       : icons only on a desktop, a panel beside an icon shows its pages; remembered per person
 *   drawer     : on a phone/tablet the sidebar slides in from the left (☰), closes with ✕, a tap outside, Back or Esc
 */
(function () {
    'use strict';
    var CFG = window.BMS_SIDE || {};
    var body = document.body;
    if (!body.classList.contains('bms-layout-side')) return;
    var nav = document.getElementById('navbarNav');
    if (!nav) return;
    var list = nav.querySelector('ul.navbar-nav.me-auto');
    if (!list) return;
    var T = CFG.i18n || {};
    var desktop = window.matchMedia('(min-width: 992px)');
    var wsKey = 'bms_side_menu:' + (CFG.tenant || '') + ':' + (CFG.uid || 0);
    var foldKey = 'bms_side_folded:' + (CFG.uid || 0);
    var pinKey = 'bms_side_pins:' + (CFG.tenant || '') + ':' + (CFG.uid || 0);

    function txt(el) { return (el ? el.textContent : '').replace(/\s+/g, ' ').trim(); }
    function pathOf(href) { try { var u = new URL(href, location.href); return u.pathname.replace(/\/+$/, ''); } catch (e) { return ''; } }
    function store(k, v) { try { localStorage.setItem(k, v); } catch (e) {} }
    function read(k) { try { return localStorage.getItem(k); } catch (e) { return null; } }
    function el(tag, cls, text) { var e = document.createElement(tag); if (cls) e.className = cls; if (text != null) e.textContent = text; return e; }

    // ── 1. groups: own the toggles (no Bootstrap dropdown inside the sidebar) ──
    var groups = [].slice.call(list.children).filter(function (li) { return li.classList && li.classList.contains('nav-item'); });
    groups.forEach(function (li) {
        var link = li.querySelector(':scope > .nav-link'), li_i = link && link.querySelector('i');
        li.bmsName = txt(link);
        li.bmsIcon = li_i ? li_i.className : 'bi bi-file-earmark';
        var t = li.querySelector(':scope > .dropdown-toggle');
        if (!t) return;
        t.removeAttribute('data-bs-toggle');
        t.setAttribute('aria-expanded', 'false');
        t.title = txt(t);
        var menu = li.querySelector(':scope > .dropdown-menu');
        if (menu) menu.setAttribute('data-bms-title', txt(t));
        t.addEventListener('click', function (e) {
            e.preventDefault();
            if (desktop.matches && body.classList.contains('bms-side-folded')) { toggleFly(li, t); return; }
            chooseMenu(li);
        });
    });

    // ── 2. order: pinned, the menus, then My Account (phones) ──
    var acct = groups.filter(function (li) { return li.classList.contains('bms-acct-phone'); });   // account pages, phones only
    groups = groups.filter(function (li) { return !li.classList.contains('bms-acct-phone'); });
    var pinTitle = el('li', 'bms-sb-section bms-sb-pintitle', T.pinned || 'Pinned');
    var allTitle = el('li', 'bms-sb-section bms-sb-alltitle', T.allMenus || 'All menus');       // phones: between the pinned pages and the menus
    var pinBox = [];
    var frag = document.createDocumentFragment();
    frag.appendChild(pinTitle);
    var pinAnchor = el('li', 'bms-sb-rule'); frag.appendChild(pinAnchor);
    frag.appendChild(allTitle);
    groups.forEach(function (li) { frag.appendChild(li); });
    if (acct.length) frag.appendChild(el('li', 'bms-sb-section bms-acct-phone', T.account || 'My Account'));
    acct.forEach(function (li) { frag.appendChild(li); });                // hidden on desktop (bms-sidebar.css)
    list.appendChild(frag);

    // ── 3. index of every page in the menu ──
    var pages = [];
    var items = [].slice.call(list.querySelectorAll('.dropdown-item[href], :scope > .nav-item > a.nav-link[href]:not(.dropdown-toggle)'));
    items.forEach(function (a) {
        var href = a.getAttribute('href');
        if (!href || href === '#' || href.indexOf('javascript:') === 0) return;
        // Account pages listed in the drawer for phones only (header.php .bms-acct-phone): not part of the desktop menu.
        if (desktop.matches && a.closest('.bms-acct-phone')) return;
        if (a.closest('.bms-acct-logout')) return;                         // Logout is not a page to search or pin
        var li = a.closest('#navbarNav ul.me-auto > .nav-item');
        var tg = li && li.querySelector(':scope > .dropdown-toggle');
        var icon = a.querySelector('i') || (li && li.querySelector(':scope > .nav-link > i'));
        pages.push({ a: a, href: href, path: pathOf(a.href), label: txt(a), group: tg ? txt(tg) : '', li: li, icon: icon ? icon.className : 'bi bi-file-earmark' });
    });

    // ── 4. the open page ──
    var here = location.pathname.replace(/\/+$/, '');
    var hit = null;
    pages.forEach(function (p) { if (p.path === here && (!hit || p.a.classList.contains('dropdown-item'))) hit = p; });
    // A Settings › Admin page (it carries the "All settings" list, includes/settings_admin_nav.php): Settings › Admin
    // is the open entry, so the menu opens on it as it does for System Settings itself.
    if (!hit && document.getElementById('saDrawer')) {
        pages.forEach(function (p) { if (!hit && p.li && p.li.getAttribute('data-nav-group') === 'adminDropdown' && /\/system_settings$/.test(p.path)) hit = p; });
    }
    if (hit) {
        hit.a.classList.add('bms-active');
        hit.a.setAttribute('aria-current', 'page');
        if (hit.li) {
            hit.li.classList.add('bms-has-active');
        }
        var crumb = document.querySelector('.bms-sb-crumb');
        if (crumb) {
            if (hit.group) { crumb.appendChild(el('span', '', hit.group)); var ic = el('i', 'bi bi-chevron-right'); ic.setAttribute('aria-hidden', 'true'); crumb.appendChild(ic); }
            crumb.appendChild(el('b', '', hit.label));
        }
        var ttl = document.querySelector('.bms-desk-title');
        if (ttl) ttl.textContent = hit.label;
    }

    // Desktop page strip (header Design B): a page that is not in the menu shows its own title.
    if (!hit) {
        var ttl0 = document.querySelector('.bms-desk-title');
        if (ttl0) ttl0.textContent = (document.title || '').split(/\s[|\u2013\u2014-]\s/)[0].trim();
    }

    // ── 5. counts ──
    var counts = CFG.counts || {};
    pages.forEach(function (p) {
        var c = counts[p.href];
        if (!c || !c.n) return;
        var b = el('span', 'bms-sb-count', c.n > 99 ? '99+' : String(c.n));
        b.title = c.n + ' ' + (c.label || '') + ' — ' + (T.open || 'Open them');
        b.setAttribute('role', 'link');
        b.addEventListener('click', function (e) { e.preventDefault(); e.stopPropagation(); location.href = c.href; });
        p.a.appendChild(b);
        var t = p.li && p.li.querySelector(':scope > .dropdown-toggle');
        if (t && !t.querySelector('.bms-sb-dot')) { var d = el('span', 'bms-sb-dot'); d.setAttribute('aria-hidden', 'true'); t.appendChild(d); }
    });

    // ── 6. pins ──
    function getPins() { try { var v = JSON.parse(read(pinKey) || '[]'); return Array.isArray(v) ? v : []; } catch (e) { return []; } }
    function setPins(v) { store(pinKey, JSON.stringify(v)); }
    function starOf(p) {
        var on = getPins().indexOf(p.href) !== -1;
        var s = el('button', 'bms-sb-pin' + (on ? ' is-on' : ''), on ? '★' : '☆');
        s.type = 'button';
        s.title = (on ? (T.unpin || 'Unpin') : (T.pin || 'Pin to the top')) + ': ' + p.label;
        s.setAttribute('aria-label', s.title);
        s.addEventListener('click', function (e) {
            e.preventDefault(); e.stopPropagation();
            var v = getPins(), i = v.indexOf(p.href);
            if (i === -1) v.push(p.href); else v.splice(i, 1);
            setPins(v); renderPins(); refreshStars();
        });
        return s;
    }
    var stars = [];
    function refreshStars() {
        var v = getPins();
        stars.forEach(function (o) { var on = v.indexOf(o.p.href) !== -1; o.s.textContent = on ? '★' : '☆'; o.s.classList.toggle('is-on', on);
            o.s.title = (on ? (T.unpin || 'Unpin') : (T.pin || 'Pin to the top')) + ': ' + o.p.label; o.s.setAttribute('aria-label', o.s.title); });
    }
    function renderPins() {
        pinBox.forEach(function (n) { n.remove(); });
        pinBox = [];
        var v = getPins(), shown = 0;
        v.forEach(function (href) {
            var p = null;
            pages.forEach(function (x) { if (!p && x.href === href) p = x; });
            if (!p) return;                      // no longer in this person's menu: not shown
            var li = el('li', 'nav-item bms-sb-pinned');
            var a = el('a', 'nav-link' + (hit && hit.href === href ? ' bms-active' : ''));
            a.href = p.href;
            var i = el('i', p.icon); i.setAttribute('aria-hidden', 'true');
            a.appendChild(i); a.appendChild(document.createTextNode(' ' + p.label));
            var c = counts[p.href];
            if (c && c.n) { var b = el('span', 'bms-sb-count', c.n > 99 ? '99+' : String(c.n)); b.addEventListener('click', function (e) { e.preventDefault(); e.stopPropagation(); location.href = c.href; }); a.appendChild(b); }
            li.appendChild(a);
            if (CFG.pins) { var s = starOf(p); li.appendChild(s); }
            pinAnchor.parentNode.insertBefore(li, pinAnchor);
            pinBox.push(li); shown++;
        });
        pinTitle.style.display = allTitle.style.display = shown ? '' : 'none';
    }
    if (CFG.pins) {
        pages.forEach(function (p) {
            var s = starOf(p);
            var holder = p.a.parentElement;
            if (holder && holder.tagName === 'LI') { holder.appendChild(s); }
            else { var w = el('span', 'bms-sb-item'); p.a.parentNode.insertBefore(w, p.a); w.appendChild(p.a); w.appendChild(s); }
            stars.push({ p: p, s: s });
        });
    }
    renderPins();

    // ── 7. one menu at a time ──
    // Long menus: their own headings (header.php) become buttons and one is open at a time.
    groups.forEach(function (li) {
        var menu = li.querySelector(':scope > .dropdown-menu');
        if (!menu || menu.querySelectorAll('.dropdown-item').length <= 10) return;
        var heads = [].slice.call(menu.querySelectorAll('.dropdown-header, .mega-column > h6'));
        if (heads.length < 2) return;
        li.bmsParts = heads.map(function (h) {
            var start = h.parentElement.tagName === 'LI' ? h.parentElement : h, box = [];
            for (var n = start.nextElementSibling; n && !(n.matches('h6') || n.querySelector(':scope > .dropdown-header')); n = n.nextElementSibling) { n.classList.add('bms-part'); box.push(n); }
            var part = { h: h, box: box };
            h.classList.add('bms-part-h');
            h.tabIndex = 0;
            h.setAttribute('role', 'button');
            h.addEventListener('click', function (e) { e.stopPropagation(); openPart(li, h.classList.contains('is-open') ? null : part); });
            h.addEventListener('keydown', function (e) { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); h.click(); } });
            return part;
        });
        openPart(li, li.bmsParts.filter(function (p) { return p.box.some(function (n) { return hit && n.contains(hit.a); }); })[0] || li.bmsParts[0]);
    });
    function openPart(li, part) {
        li.bmsParts.forEach(function (p) {
            var on = p === part;
            p.h.classList.toggle('is-open', on);
            p.h.setAttribute('aria-expanded', on ? 'true' : 'false');
            p.box.forEach(function (n) { n.classList.toggle('is-open', on); });
        });
    }

    var chosen = null, picking = true;                // the menu shown now; picking = all menus are shown
    var bar = el('div', 'bms-ws-bar');
    var pick = el('button', 'bms-ws-pick'), pickIcon = el('i'), pickText = el('span'), pickName = el('b'), pickHint = el('small'), pickArrow = el('i');
    pick.type = 'button';
    [pickIcon, pickArrow].forEach(function (i) { i.setAttribute('aria-hidden', 'true'); });
    pickText.appendChild(pickName); pickText.appendChild(pickHint);
    pick.appendChild(pickIcon); pick.appendChild(pickText); pick.appendChild(pickArrow);
    var back = el('button', 'bms-ws-back'), backIcon = el('i', 'bi bi-arrow-left');
    back.type = 'button'; backIcon.setAttribute('aria-hidden', 'true');
    back.appendChild(backIcon); back.appendChild(document.createTextNode(T.allMenus || 'All menus'));
    var title = el('div', 'bms-ws-title'), titleIcon = el('i'), titleName = el('b');
    titleIcon.setAttribute('aria-hidden', 'true');
    title.appendChild(titleIcon); title.appendChild(titleName);
    bar.appendChild(pick); bar.appendChild(back); bar.appendChild(title);
    nav.insertBefore(bar, list);

    function showMenu() {
        var folded = desktop.matches && body.classList.contains('bms-side-folded');   // icons only: every menu keeps its icon
        var one = chosen && !picking;
        body.classList.toggle('bms-ws-all', !folded && !one);
        body.classList.toggle('bms-ws-one', !folded && !!one);
        groups.forEach(function (li) {
            var on = li === chosen, t = li.querySelector(':scope > .dropdown-toggle');
            li.classList.toggle('bms-open', on);
            if (t) t.setAttribute('aria-expanded', on && one && !folded ? 'true' : 'false');
        });
        pickIcon.className = chosen ? chosen.bmsIcon : 'bi bi-grid-3x3-gap-fill';
        pickName.textContent = chosen ? chosen.bmsName : (T.allMenus || 'All menus');
        pickHint.textContent = one ? (T.changeMenu || 'Change menu') : (T.chooseMenu || 'Choose a menu');
        pickArrow.className = one ? 'bi bi-chevron-down' : (chosen ? 'bi bi-x-lg' : '');
        pick.setAttribute('aria-expanded', one ? 'false' : 'true');
        titleIcon.className = pickIcon.className;
        titleName.textContent = chosen ? chosen.bmsName : '';
    }
    function chooseMenu(li) {
        chosen = li; picking = false;
        try { sessionStorage.setItem(wsKey, li.getAttribute('data-nav-group') || ''); } catch (e) {}
        showMenu();
        list.scrollTop = 0;
        (desktop.matches ? pick : back).focus({ preventScroll: true });
    }
    function allMenus() { picking = true; showMenu(); list.scrollTop = 0; }
    pick.addEventListener('click', function () { if (picking && chosen) { picking = false; showMenu(); } else allMenus(); });
    back.addEventListener('click', function () { allMenus(); var a = chosen && chosen.querySelector(':scope > .nav-link'); if (a) a.focus({ preventScroll: true }); });

    // ── 7b. inside a project ──
    // The project page's own tab row (#projectWorkspaceTabs) is shown here: first its sections, then only the pages of
    // the chosen section. Every entry clicks the page's own button, so what opens, what loads and who sees it is
    // decided by that page alone. The tab row itself is hidden by the CSS while this menu is on the screen.
    var project = (function () {
        var tabs = document.getElementById('projectWorkspaceTabs');
        var li = groups.filter(function (g) { return g.getAttribute('data-nav-group') === 'projects'; })[0];
        if (!tabs || !li) return null;
        function iconOf(node) {
            var i = node.querySelector('i'), c = i ? [].filter.call(i.classList, function (x) { return x.indexOf('bi-') === 0; })[0] : '';
            return 'bi ' + (!c || c === 'bi-file-invoice-dollar' ? 'bi-inbox' : c);       // that name is not in the icon set
        }
        function entry(node) {
            return { src: node, name: txt(node), icon: iconOf(node), panes: (node.getAttribute('data-pane') || (node.getAttribute('data-bs-target') || '').slice(1)).split(' ') };
        }
        var secs = [];
        [].forEach.call(tabs.children, function (item) {
            var b = item.querySelector(':scope > .nav-link'), menu = item.querySelector(':scope > .dropdown-menu');
            if (!b) return;                                                              // the page's hidden helper buttons
            var s = entry(b);
            s.pages = menu ? [].map.call(menu.querySelectorAll('.dropdown-item'), entry) : null;
            secs.push(s);
        });
        if (!secs.length) return null;

        var box = el('div', 'bms-pj'), rows = [], level = null;                          // level = the open section, null = all sections
        li.appendChild(box);
        tabs.parentElement.classList.add('bms-pj-tabs');
        body.classList.add('bms-in-project');
        function icon(cls) { var i = el('i', cls); i.setAttribute('aria-hidden', 'true'); return i; }
        function row(cls, ic, name, fn, href) {
            var b = el(href ? 'a' : 'button', cls);
            if (href) b.href = href; else b.type = 'button';
            b.appendChild(icon(ic)); b.appendChild(el('span', '', name));
            if (fn) b.addEventListener('click', fn);
            return b;
        }
        function current() {
            var p = document.querySelector('#projectWorkspaceContent > .tab-pane.active'), id = p ? p.id : '', r = {};
            secs.forEach(function (s) { (s.pages || [s]).forEach(function (e) { if (id && !r.page && e.panes.indexOf(id) !== -1) { r.page = e; r.sec = s; } }); });
            return r;
        }
        function mark() {
            var c = current();
            rows.forEach(function (r) {
                var on = r.of === c.page || r.of === c.sec;
                r.el.classList.toggle('bms-active', !!on);
                if (on) r.el.setAttribute('aria-current', 'true'); else r.el.removeAttribute('aria-current');
            });
            var t = document.querySelector('.bms-desk-title'), cr = document.querySelector('.bms-sb-crumb');
            if (t && c.page) t.textContent = c.page.name;
            if (cr && c.page) {
                cr.textContent = '';
                cr.appendChild(el('span', '', li.bmsName)); cr.appendChild(icon('bi bi-chevron-right'));
                cr.appendChild(el('b', '', c.sec.name));
            }
        }
        function openPage(e) {
            e.src.click();
            var top = function () { window.scrollTo(0, 0); };
            top();
            if (!desktop.matches) { setDrawer(false); setTimeout(top, 180); }            // closing the drawer goes Back, which restores the old scroll
        }
        // the project's name and status, copied from the page (it loads them a moment later)
        var card = el('div', 'bms-pj-card'), cName = el('b'), cBadge = el('span');
        card.appendChild(cName); card.appendChild(cBadge);
        var pName = document.getElementById('projectNameDisplay'), pBadge = document.getElementById('projectStatusBadge');
        function fillCard() {
            cName.textContent = txt(pName); cName.title = cName.textContent;
            cBadge.textContent = txt(pBadge); cBadge.className = pBadge ? pBadge.className : '';
        }
        fillCard();
        [pName, pBadge].forEach(function (n) { if (n) new MutationObserver(fillCard).observe(n, { childList: true, characterData: true, subtree: true, attributes: true, attributeFilter: ['class'] }); });

        function draw(sec) {
            level = sec; rows = []; box.textContent = '';
            if (!sec) {
                var top = el('div', 'bms-pj-top'), home = li.querySelector(':scope > .nav-link');
                top.appendChild(row('bms-pj-back', 'bi bi-arrow-left', T.allProjects || 'All projects', null, home.href));
                top.appendChild(row('bms-pj-back bms-pj-menus', 'bi bi-grid', T.allMenus || 'All menus', function () { back.click(); }));
                box.appendChild(top); box.appendChild(card);
                secs.forEach(function (s) {
                    var b = row('bms-pj-row', s.icon, s.name, function () { if (s.pages) { draw(s); list.scrollTop = 0; box.querySelector('.bms-pj-back').focus({ preventScroll: true }); } else openPage(s); });
                    if (s.pages) b.appendChild(icon('bi bi-chevron-right'));
                    rows.push({ el: b, of: s }); box.appendChild(b);
                });
            } else {
                box.appendChild(card);
                box.appendChild(row('bms-pj-back', 'bi bi-arrow-left', T.projectMenu || 'Project menu', function () {
                    draw(null); rows.forEach(function (r) { if (r.of === sec) r.el.focus({ preventScroll: true }); });
                }));
                var h = el('div', 'bms-pj-title'); h.appendChild(icon(sec.icon)); h.appendChild(el('b', '', sec.name)); box.appendChild(h);
                sec.pages.forEach(function (e) {
                    var href = e.src.getAttribute('href');                               // "Create Doc" is a page of its own
                    var b = row('bms-pj-row', e.icon, e.name, href ? null : function () { openPage(e); }, href ? e.src.href : '');
                    rows.push({ el: b, of: e }); box.appendChild(b);
                });
            }
            mark();
        }
        function follow() { var c = current(), s = c.sec && c.sec.pages ? c.sec : null; if (s !== level || !rows.length) draw(s); else mark(); }
        document.addEventListener('shown.bs.tab', function (e) { if (tabs.contains(e.target)) follow(); });
        return { li: li, follow: follow };
    })();

    // Where the menu starts: the Dashboard shows every menu; any other page shows its own menu. A page that is
    // not in the menu (one invoice, a form) stays on the menu used last in this tab.
    function startMenu() {
        var atHome = !!hit && hit.path === pathOf(CFG.home || '');
        var li = null, last = '';
        if (project) { li = project.li; project.follow(); }
        else if (hit && !atHome) li = hit.li;
        else if (!hit) {
            try { last = sessionStorage.getItem(wsKey) || ''; } catch (e) {}
            groups.forEach(function (g) { if (last && g.getAttribute('data-nav-group') === last) li = g; });
        }
        if (li && groups.indexOf(li) === -1) li = null;                              // an account page
        if ((hit || project) && li) { try { sessionStorage.setItem(wsKey, li.getAttribute('data-nav-group') || ''); } catch (e) {} }
        chosen = li; picking = !li;
        showMenu();
        if (hit) setTimeout(function () { try { if (hit.a.offsetParent) hit.a.scrollIntoView({ block: 'nearest' }); } catch (e) {} }, 60);
    }
    startMenu();
    // Phones: the name of the open page's menu, beside ☰ in the blue row. Nothing on the Dashboard or account pages.
    // Set once, so looking through other menus in the drawer does not change it.
    var barName = document.querySelector('.bms-pb-title');
    if (barName) barName.textContent = chosen ? chosen.bmsName : '';

    // ── 8. search ──
    var q = nav.querySelector('.bms-sb-q'), results = nav.querySelector('.bms-sb-results');
    function runSearch() {
        var term = (q.value || '').trim().toLowerCase();
        body.classList.toggle('bms-sb-searching', !!term);
        results.hidden = !term;
        results.textContent = '';
        if (!term) return;
        var seen = {}, found = pages.filter(function (p) {
            var key = p.href + '|' + p.group;
            if (seen[key]) return false;
            var ok = p.label.toLowerCase().indexOf(term) !== -1 || p.group.toLowerCase().indexOf(term) !== -1;
            if (ok) seen[key] = 1;
            return ok;
        }).slice(0, 40);
        var head = el('div', 'bms-sb-section', found.length + ' ' + (T.results || 'results'));
        results.appendChild(head);
        found.forEach(function (p, i) {
            var a = el('a', i === 0 ? 'is-first' : ''); a.href = p.href;
            a.appendChild(el('b', '', p.label));
            if (p.group) a.appendChild(el('small', '', p.group));
            results.appendChild(a);
        });
        if (!found.length) results.appendChild(el('div', 'bms-sb-pinempty', T.none || 'No page matches.'));
    }
    if (q && results) {
        q.addEventListener('input', runSearch);
        q.addEventListener('keydown', function (e) {
            if (e.key === 'Enter') { var f = results.querySelector('a'); if (f) { e.preventDefault(); location.href = f.href; } }
            if (e.key === 'Escape') { q.value = ''; runSearch(); q.blur(); }
        });
        var sbox = nav.querySelector('.bms-sb-search');
        if (sbox) sbox.addEventListener('click', function () { if (desktop.matches && body.classList.contains('bms-side-folded')) setFolded(false); q.focus(); });
    }
    document.addEventListener('keydown', function (e) {
        if ((e.ctrlKey || e.metaKey) && (e.key === 'k' || e.key === 'K')) {
            e.preventDefault();
            if (!desktop.matches) setDrawer(true);
            else if (body.classList.contains('bms-side-folded')) setFolded(false);
            if (q) q.focus();
        }
    });

    // ── 9. fold + panel beside an icon ──
    var foldBtn = nav.querySelector('.bms-sb-fold');
    function setFolded(on) {
        body.classList.toggle('bms-side-folded', on);
        store(foldKey, on ? '1' : '0');
        closeFly();
        showMenu();
        if (foldBtn) { var l = on ? (T.unfold || 'Open the menu') : (T.fold || 'Fold menu to icons'); foldBtn.title = l; foldBtn.setAttribute('aria-label', l); }
        window.dispatchEvent(new Event('resize'));   // tables / charts re-measure their width
    }
    if (foldBtn) foldBtn.addEventListener('click', function () { setFolded(!body.classList.contains('bms-side-folded')); });
    if (body.classList.contains('bms-side-folded') && foldBtn) { foldBtn.title = T.unfold || 'Open the menu'; foldBtn.setAttribute('aria-label', foldBtn.title); }
    var flyLi = null;
    function closeFly() { if (flyLi) { flyLi.classList.remove('bms-fly'); var t = flyLi.querySelector(':scope > .dropdown-toggle'); if (t) t.setAttribute('aria-expanded', 'false'); flyLi = null; } }
    function toggleFly(li, t) {
        if (flyLi === li) { closeFly(); return; }
        closeFly();
        var r = t.getBoundingClientRect();
        li.style.setProperty('--bms-fly-top', Math.max(8, r.top - 8) + 'px');
        li.classList.add('bms-fly'); t.setAttribute('aria-expanded', 'true');
        flyLi = li;
        requestAnimationFrame(function () {
            if (!flyLi) return;
            var menu = li.querySelector(':scope > .dropdown-menu');
            if (!menu) return;
            var h = menu.getBoundingClientRect().height;
            var top = Math.max(8, Math.min(r.top - 8, window.innerHeight - h - 8));
            li.style.setProperty('--bms-fly-top', top + 'px');
        });
    }
    document.addEventListener('click', function (e) { if (flyLi && !flyLi.contains(e.target)) closeFly(); });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape') { closeFly(); setDrawer(false); } });
    list.addEventListener('scroll', closeFly, { passive: true });

    // ── 10. phone / tablet drawer ──
    var backdrop = null, pushed = false, leaving = false;
    function setDrawer(open) {
        if (desktop.matches) open = false;
        var isOpen = body.classList.contains('bms-drawer-open');
        if (open === isOpen) return;
        body.classList.toggle('bms-drawer-open', open);
        document.querySelectorAll('[data-bms-drawer="open"]').forEach(function (b) { b.setAttribute('aria-expanded', open ? 'true' : 'false'); });
        if (open) {
            startMenu();
            backdrop = el('button', 'bms-sb-backdrop'); backdrop.type = 'button'; backdrop.setAttribute('aria-label', (window.bmsT ? bmsT('Close menu') : 'Close menu'));
            backdrop.addEventListener('click', function () { setDrawer(false); });
            // Same stacking layer as the sidebar (inside the fixed header), just under it.
            (document.querySelector('.header-wrapper') || document.body).appendChild(backdrop);
            if (window.history && history.pushState) { history.pushState({ bmsDrawer: true }, ''); pushed = true; }
            var cur = nav.querySelector('.bms-active');
            var first = groups[0] && groups[0].querySelector(':scope > .nav-link');   // not the search box: that opens the phone keyboard
            setTimeout(function () { try { if (cur && !cur.offsetParent) cur = null; (cur || (picking ? first : back) || nav).focus({ preventScroll: true }); if (cur) cur.scrollIntoView({ block: 'nearest' }); } catch (e) {} }, 230);
        } else {
            if (backdrop) { backdrop.remove(); backdrop = null; }
            if (pushed && !leaving) { pushed = false; history.back(); }
        }
    }
    document.addEventListener('click', function (e) {
        var o = e.target.closest('[data-bms-drawer]');
        if (!o) return;
        e.preventDefault();
        setDrawer(o.getAttribute('data-bms-drawer') === 'open');
    });
    window.addEventListener('popstate', function () { if (pushed) { pushed = false; setDrawer(false); } });
    nav.addEventListener('click', function (e) { var a = e.target.closest('a[href]'); if (a && a.getAttribute('href') !== '#' && !desktop.matches) leaving = true; });
    // ── 11. desktop top bar (2026-12-14): date and location sit just left of the account buttons (fixed at the right) ──
    var acct = document.querySelector('.bms-nav-account');
    function acctW() { if (acct && desktop.matches && acct.offsetWidth) body.style.setProperty('--bms-acct-w', (acct.offsetWidth + 8) + 'px'); }
    acctW();
    window.addEventListener('resize', acctW);
    window.addEventListener('load', acctW);

    var mq = function () { if (desktop.matches) { setDrawer(false); acctW(); } else closeFly(); showMenu(); };
    if (desktop.addEventListener) desktop.addEventListener('change', mq); else if (desktop.addListener) desktop.addListener(mq);
})();
