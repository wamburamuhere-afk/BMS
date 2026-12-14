/*
 * BMS side menu — behaviour for the layout in assets/css/bms-sidebar.css (Company Profile › Appearance).
 * Works on the header's own menu markup, so it never shows a page the user cannot open.
 *   sections   : groups are filed under Overview · Sell · Buy & stock · Money · People & work · Insights · System;
 *                a "Top bar" company's phones keep the top bar's own order instead, plus My Account at the end
 *   accordions : a group opens under itself (no floating dropdown); the open page's group opens by itself
 *   search     : filters every page in the menu (Ctrl/⌘ K)
 *   pins       : ☆ on a page pins it to the top — per person, this browser; only pages still in the menu show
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
            var open = !li.classList.contains('bms-open');
            li.classList.toggle('bms-open', open);
            t.setAttribute('aria-expanded', open ? 'true' : 'false');
        });
    });

    // ── 2. sections ──
    // A "Top bar" company's phones (body.bms-side-phone) keep the desktop top bar's own order (Core, Finance, …)
    // with no section titles, so the menu reads the same on a phone as on the computer. A "Side menu" company
    // keeps the sections its desktop sidebar shows.
    var sectioned = !body.classList.contains('bms-side-phone');
    var acct = groups.filter(function (li) { return li.classList.contains('bms-acct-phone'); });   // account pages, phones only
    groups = groups.filter(function (li) { return !li.classList.contains('bms-acct-phone'); });
    var bySection = {};
    if (sectioned) (CFG.sections || []).forEach(function (s, i) { (s.groups || []).forEach(function (g) { bySection[g] = i; }); });
    var buckets = (CFG.sections || []).map(function () { return []; });
    var rest = [];
    groups.forEach(function (li) {
        var g = li.getAttribute('data-nav-group');
        if (g != null && bySection[g] != null) buckets[bySection[g]].push(li); else rest.push(li);
    });
    var pinTitle = el('li', 'bms-sb-section', T.pinned || 'Pinned');
    var pinBox = [];
    var frag = document.createDocumentFragment();
    frag.appendChild(pinTitle);
    var pinAnchor = el('li', 'bms-sb-rule'); frag.appendChild(pinAnchor);
    var addSection = function (title, items) {
        if (!items.length) return;
        frag.appendChild(el('li', 'bms-sb-section', title));
        frag.appendChild(el('li', 'bms-sb-rule'));
        items.forEach(function (li) { frag.appendChild(li); });
    };
    if (sectioned) {
        (CFG.sections || []).forEach(function (s, i) { addSection(s.title, buckets[i]); });
        addSection(T.more || 'More', rest);
    } else {
        rest.forEach(function (li) { frag.appendChild(li); });
    }
    if (!desktop.matches) addSection(T.account || 'My Account', acct);
    else acct.forEach(function (li) { frag.appendChild(li); });           // hidden on desktop (bms-sidebar.css)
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
            var ht = hit.li.querySelector(':scope > .dropdown-toggle');
            if (ht) { hit.li.classList.add('bms-open'); ht.setAttribute('aria-expanded', 'true'); }
        }
        var crumb = document.querySelector('.bms-sb-crumb');
        if (crumb) {
            if (hit.group) { crumb.appendChild(el('span', '', hit.group)); var ic = el('i', 'bi bi-chevron-right'); ic.setAttribute('aria-hidden', 'true'); crumb.appendChild(ic); }
            crumb.appendChild(el('b', '', hit.label));
        }
        var ttl = document.querySelector('.bms-desk-title');
        if (ttl) ttl.textContent = hit.label;
        setTimeout(function () { try { hit.a.scrollIntoView({ block: 'nearest' }); } catch (e) {} }, 60);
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
        if (!shown && CFG.pins) {
            var h = el('li', 'bms-sb-pinempty', T.pinHint || 'Hover a page and tap ☆ to pin it here.');
            pinAnchor.parentNode.insertBefore(h, pinAnchor); pinBox.push(h);
        }
        var any = shown > 0 || CFG.pins;
        pinTitle.style.display = any ? '' : 'none';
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

    // ── 7. search ──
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

    // ── 8. fold + panel beside an icon ──
    var foldBtn = nav.querySelector('.bms-sb-fold');
    function setFolded(on) {
        body.classList.toggle('bms-side-folded', on);
        store(foldKey, on ? '1' : '0');
        closeFly();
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

    // ── 9. phone / tablet drawer ──
    var backdrop = null, pushed = false, leaving = false;
    function setDrawer(open) {
        if (desktop.matches) open = false;
        var isOpen = body.classList.contains('bms-drawer-open');
        if (open === isOpen) return;
        body.classList.toggle('bms-drawer-open', open);
        document.querySelectorAll('[data-bms-drawer="open"]').forEach(function (b) { b.setAttribute('aria-expanded', open ? 'true' : 'false'); });
        if (open) {
            backdrop = el('button', 'bms-sb-backdrop'); backdrop.type = 'button'; backdrop.setAttribute('aria-label', (window.bmsT ? bmsT('Close menu') : 'Close menu'));
            backdrop.addEventListener('click', function () { setDrawer(false); });
            // Same stacking layer as the sidebar (inside the fixed header), just under it.
            (document.querySelector('.header-wrapper') || document.body).appendChild(backdrop);
            if (window.history && history.pushState) { history.pushState({ bmsDrawer: true }, ''); pushed = true; }
            var cur = nav.querySelector('.bms-active');
            setTimeout(function () { try { (cur || q || nav).focus({ preventScroll: true }); if (cur) cur.scrollIntoView({ block: 'nearest' }); } catch (e) {} }, 230);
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
    // ── 10. desktop top bar (2026-12-14): date and location sit just left of the account buttons (fixed at the right) ──
    var acct = document.querySelector('.bms-nav-account');
    function acctW() { if (acct && desktop.matches && acct.offsetWidth) body.style.setProperty('--bms-acct-w', (acct.offsetWidth + 8) + 'px'); }
    acctW();
    window.addEventListener('resize', acctW);
    window.addEventListener('load', acctW);

    var mq = function () { if (desktop.matches) { setDrawer(false); acctW(); } else closeFly(); };
    if (desktop.addEventListener) desktop.addEventListener('change', mq); else if (desktop.addListener) desktop.addListener(mq);
})();
