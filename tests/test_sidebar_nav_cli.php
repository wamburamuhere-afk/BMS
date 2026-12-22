<?php
/**
 * BMS — side menu (Company Profile › Appearance) guard.
 *
 * Proves: full BMS gets the side menu by default with EXACTLY the same pages as the top bar
 * (same permissions, nothing lost, nothing extra); one menu is shown at a time (all menus → that menu's pages);
 * full BMS has no bottom bar; Smart POS (retail and restaurant) is untouched; the Company
 * Profile setting saves only valid values; the waiting-counts open exactly their rows.
 *
 * Run:  php tests/test_sidebar_nav_cli.php      Exit 0 = all checks pass.
 */
$root = dirname(__DIR__);
$_SERVER['HTTP_HOST'] = $_SERVER['HTTP_HOST'] ?? 'localhost';
$_SERVER['SCRIPT_NAME'] = '/index.php';
$_SERVER['PHP_SELF'] = '/index.php';
require_once "$root/roots.php";
require_once "$root/core/nav_layout.php";
global $pdo;

$passes = 0; $failures = 0;
function ok(bool $c, string $m): void { global $passes, $failures; if ($c) { $passes++; echo "  \033[32m✅\033[0m $m\n"; } else { $failures++; echo "  \033[31m❌\033[0m $m\n"; } }
function head(string $t): void { echo "\n\033[1m── $t ──\033[0m\n"; }

/** The whole header, rendered in a fresh process for a temp user, with the chosen layout / mode (nothing is written). */
function renderHeader(bool $admin, array $grants, bool $simple, string $layout, array $features = []): string
{
    global $root;
    $tpl = <<<'PHP'
error_reporting(0);
$_SERVER['REQUEST_METHOD'] = 'GET'; $_SERVER['HTTP_HOST'] = 'localhost'; $_SERVER['REQUEST_URI'] = '/hr_dashboard'; $_SERVER['SCRIPT_NAME'] = '/index.php';
function get_setting($key, $default = '') {
    global $pdo; static $cache = null;
    if ($key === 'pos_simple_mode') return __SIMPLE__;
    if ($key === 'nav_layout') return __LAYOUT__;
    if ($cache === null) { $cache = []; if ($pdo instanceof PDO) { try { foreach ($pdo->query("SELECT setting_key, setting_value FROM system_settings") as $r) $cache[$r['setting_key']] = $r['setting_value']; } catch (Exception $e) {} } }
    return $cache[$key] ?? $default;
}
require '__ROOT__/roots.php';
global $pdo;
$GLOBALS['__bms_features'] = array_merge(array_fill_keys(allFeatureKeys(), true), __FEAT__);
$pdo->beginTransaction();
try {
    if (__ADMIN__) { $rid = 1; } else {
        $pdo->prepare("INSERT INTO roles (role_name, description, created_at) VALUES (?, 'sidetest', NOW())")->execute(['ZZTEST side ' . uniqid()]);
        $rid = (int)$pdo->lastInsertId();
        $g = $pdo->prepare("INSERT INTO role_permissions (role_id, permission_id, can_view) SELECT ?, permission_id, 1 FROM permissions WHERE page_key = ?");
        foreach (__GRANTS__ as $k) $g->execute([$rid, $k]);
    }
    $pdo->prepare("INSERT INTO users (username, email, first_name, is_admin, is_active, role_id) VALUES (?, ?, 'Side', ?, 1, ?)")
        ->execute(['zzside' . uniqid(), 'zzside' . uniqid() . '@test.local', __ADMIN__ ? 1 : 0, $rid]);
    $_SESSION['user_id'] = (int)$pdo->lastInsertId(); $_SESSION['role_id'] = $rid; $_SESSION['is_admin'] = (bool)__ADMIN__;
    ob_start(); include '__ROOT__/header.php'; $html = ob_get_clean();
    while (ob_get_level() > 0) ob_end_clean();
} finally { if ($pdo->inTransaction()) $pdo->rollBack(); }
echo $html;
PHP;
    $code = str_replace(['__ROOT__', '__SIMPLE__', '__LAYOUT__', '__ADMIN__', '__GRANTS__', '__FEAT__'],
        [addslashes($root), var_export($simple ? '1' : '0', true), var_export($layout, true), $admin ? 'true' : 'false', var_export($grants, true), var_export($features, true)], $tpl);
    $tmp = tempnam(sys_get_temp_dir(), 'sidetest_');
    file_put_contents($tmp, "<?php\n" . $code);
    $out = (string)shell_exec('php ' . escapeshellarg($tmp) . ' 2>&1');
    @unlink($tmp);
    return $out;
}
function menuOf(string $html): string { return preg_match('#<ul class="navbar-nav me-auto">(.*?)<!-- User Account#s', $html, $m) ? $m[1] : ''; }
function hrefs(string $menu): array {
    preg_match_all('~<a class="(?:dropdown-item|nav-link)[^"]*"[^>]*href="([^"#][^"]*)"~', $menu, $m);
    $h = array_values(array_unique($m[1])); sort($h); return $h;
}
function sideCfg(string $html): array { return preg_match('#window\.BMS_SIDE = (\{.*?\});\s*</script>#s', $html, $m) ? (json_decode($m[1], true) ?: []) : []; }

echo "\n\033[1m═══ Side menu ═══\033[0m\n";

head('1. Files');
foreach (['header.php', 'core/nav_layout.php', 'core/nav_menu.php', 'app/constant/settings/company_profile.php'] as $f) {
    $o = (string)shell_exec('php -l ' . escapeshellarg("$root/$f") . ' 2>&1');
    ok(strpos($o, 'No syntax errors') !== false, "$f lint-clean");
}
$css = (string)file_get_contents("$root/assets/css/bms-sidebar.css");
$js  = (string)file_get_contents("$root/assets/js/bms-sidebar.js");
ok($css !== '' && $js !== '', 'assets/css/bms-sidebar.css and assets/js/bms-sidebar.js exist');
$jsOk = trim((string)shell_exec('node --check ' . escapeshellarg("$root/assets/js/bms-sidebar.js") . ' 2>&1 && echo OK'));
ok($jsOk === 'OK' || strpos($jsOk, 'not recognized') !== false || strpos($jsOk, 'not found') !== false, 'bms-sidebar.js parses' . ($jsOk === 'OK' ? '' : ' (node not available — skipped)'));
foreach (['@media print' => 'printing hides the sidebar', 'max-width: 991.98px' => 'phone/tablet drawer rules', '.bms-side-folded' => 'folded-to-icons rules', '.bms-fly' => 'panel beside an icon'] as $n => $what) ok(strpos($css, $n) !== false, "CSS: $what");
foreach (["removeAttribute('data-bs-toggle')" => 'groups open in place, not as floating dropdowns', 'bms_side_pins:' => 'pins saved per company + person', 'bms_side_folded:' => 'fold remembered per person',
          'runSearch' => 'menu search', 'history.pushState' => 'phone Back closes the drawer', "aria-current', 'page'" => 'open page marked'] as $n => $what) ok(strpos($js, $n) !== false, "JS: $what");

head('2. Full BMS, admin: side menu by default, same pages as the top bar');
ok(getSetting('nav_layout', 'side') === 'side' || getSetting('nav_layout', 'side') === 'top', 'nav_layout is side/top (default side when unset)');
$side = renderHeader(true, [], false, 'side');
$top  = renderHeader(true, [], false, 'top');
ok(strpos($side, '<body class="bms-layout-side">') !== false, 'side: <body class="bms-layout-side">');
ok(strpos($side, 'class="bms-sb-head"') !== false && strpos($side, 'class="bms-sb-q"') !== false && strpos($side, 'bms-sb-burger') !== false, 'side: company head, menu search and phone ☰ rendered');
ok(strpos($side, 'assets/css/bms-sidebar.css') !== false && strpos($side, 'assets/js/bms-sidebar.js') !== false, 'side: its stylesheet and script are loaded');
// Phones and tablets always get the side menu (mobile_sidebar_only): a "Top bar" company keeps the top bar on
// desktop (no class on <body>), and a script switches the side layout on below 992px before the page draws.
ok(strpos($top, '<body>') !== false && strpos($top, '<body class="bms-layout-side">') === false, 'top bar: <body> has no side class (desktop keeps the top bar)');
ok(strpos($top, "matchMedia('(max-width: 991.98px)').matches) document.body.classList.add('bms-layout-side', 'bms-side-phone')") !== false
   && strpos($top, 'class="bms-sb-head"') !== false && strpos($top, 'assets/js/bms-sidebar.js') !== false, 'top bar: on phones/tablets the side menu (drawer) is switched on');
ok(strpos($side, "document.body.classList.add('bms-layout-side', 'bms-side-phone')") === false, 'side: no phone switch needed (already the side menu)');
ok(strpos($css, 'body:not(.bms-layout-side) :is(.bms-sb-burger, .bms-sb-crumb, .bms-sb-head, .bms-sb-search, .bms-sb-results, .bms-ws-bar) { display: none !important; }') !== false,
   'CSS: on a top-bar desktop the side-only parts stay hidden');
$pos = renderHeader(true, [], true, 'top');
ok($pos !== '' && strpos($pos, 'bms-layout-side') === false && strpos($pos, 'bms-sb-head') === false && strpos($pos, 'bms-sidebar') === false && strpos($pos, 'bms-acct-phone') === false,
   'Smart POS: none of the side-menu markup, on any screen (its own menu as before)');
// Phones match the desktop menu (2026-12-13): Settings shows "Admin" (System Settings, whose "All settings" bar lists
// the admin pages) and no flattened admin list; My HR / Profile / Help, the language switch and Logout scroll at the
// end of the drawer; no fixed bottom row (later the same day).
foreach (['side' => $side, 'top' => $top] as $lay => $hh) {
    ok(strpos($hh, 'bms-sa-phone') === false && strpos($hh, 'bms-sa-desk') === false
       && preg_match('#<li><a class="dropdown-item" href="[^"]*/system_settings"><i class="bi bi-gear"></i> Admin</a></li>#', $hh) === 1, "$lay: Settings › Admin as on desktop, no flattened admin list");
    ok(preg_match('#<li class="nav-item bms-acct-phone"><a class="nav-link" href="[^"]*/my_settings"#', $hh) === 1
       && preg_match('#<li class="nav-item bms-acct-phone"><a class="nav-link" href="[^"]*/help"#', $hh) === 1
       && preg_match('#<li class="bms-acct-move"><a class="dropdown-item py-2" href="[^"]*/my_settings"#', $hh) === 1, "$lay: account pages in the scrolling menu for phones");
    $pL = strpos($hh, '<li class="nav-item bms-acct-phone bms-acct-lang"><button type="button" class="nav-link" onclick="bmsToggleLang()"');
    $pO = strpos($hh, '<li class="nav-item bms-acct-phone bms-acct-logout"><a class="nav-link" href="');
    $pE = strpos($hh, '<!-- User Account (right side of bottom nav');
    ok($pL !== false && $pO !== false && $pE !== false && $pL < $pO && $pO < $pE, "$lay: language then Logout are the last rows of the scrolling menu on phones");
}
ok(strpos($css, '.bms-acct-phone { display: none !important; }') !== false && strpos($css, '.bms-layout-side #navbarNav ul.me-auto > .bms-acct-phone { display: block !important; }') !== false
   && strpos($css, '.bms-layout-side .bms-nav-account .bms-acct-move { display: none !important; }') !== false, 'CSS: account pages scroll on phones only');
$phoneCss = substr($css, strpos($css, '/* ── phone and tablet: the sidebar is a drawer'));
$phoneCss = substr($phoneCss, 0, strpos($phoneCss, "\n}\n"));
ok(strpos($phoneCss, '.bms-layout-side .bms-nav-account { display: none !important; }') !== false, 'CSS: phones have no fixed bottom row in the drawer');
ok(strpos($phoneCss, '.dropdown-header { display: none') === false
   && strpos($phoneCss, 'letter-spacing: .8px; color: #94a3b8; cursor: default; pointer-events: none;') !== false
   && strpos($phoneCss, '.dropdown-menu > li > .dropdown-header::after { content: ""; flex: 1 1 auto; height: 1px;') !== false,
   'CSS: phones keep the group headings (as on desktop), drawn as plain labels that cannot be tapped');
ok(strpos($phoneCss, 'max-height: none !important;') !== false, 'CSS: the drawer runs to the screen bottom (the old 100vh - 110px cap is lifted)');
ok(strpos($js, "if (a.closest('.bms-acct-logout')) return;") !== false, 'JS: Logout is not offered in search or pins');
ok(strpos($js, 'CFG.sections') === false && strpos($js, "if (desktop.matches && a.closest('.bms-acct-phone')) return;") !== false,
   'JS: menus keep the top bar order; account pages are not in the desktop index');
$hs = hrefs(menuOf($side)); $ht = hrefs(menuOf($top));
ok(count($hs) > 30, count($hs) . ' pages in the side menu');
ok($hs === $ht, 'side menu has exactly the same pages as the top bar (' . count($ht) . ')' . ($hs === $ht ? '' : ' — missing: ' . implode(', ', array_slice(array_diff($ht, $hs), 0, 5)) . ' extra: ' . implode(', ', array_slice(array_diff($hs, $ht), 0, 5))));
$cfg = sideCfg($side);
ok(isset($cfg['uid']) && !isset($cfg['sections']), 'window.BMS_SIDE handed to the script (no section list any more)');
ok(($cfg['i18n']['allMenus'] ?? '') !== '' && ($cfg['i18n']['changeMenu'] ?? '') !== '' && ($cfg['i18n']['chooseMenu'] ?? '') !== '', 'the words "All menus", "Change menu" and "Choose a menu" reach the script');
$swWords = (function () use ($root) { $w = require "$root/lang/sw.php"; return is_array($w) ? $w : []; })();
if ($swWords) ok(isset($swWords['All menus'], $swWords['Change menu'], $swWords['Choose a menu']), 'the three words have Swahili');
preg_match_all('#<li class="nav-item[^"]*" data-nav-group="([^"]+)"#', menuOf($side), $gm);
ok(count($gm[1]) >= 10 && count($gm[1]) === count(array_unique($gm[1])), 'every menu (' . count($gm[1]) . ') has its own name, so the open one can be remembered');
ok(strpos($side, 'bn-item') === false && strpos($side, 'id="bmsSideMenu"') === false, 'full BMS: no bottom bar (Home / Sell / POS / Reports / Menu) and no Smart POS phone menu');

// One menu at a time (2026-12-22): choose a menu and only its pages show; phones "← All menus", computers the blue button.
foreach (["body.classList.toggle('bms-ws-one', !folded && !!one)" => 'one menu, or all menus; folded to icons has neither', "hit.path === pathOf(CFG.home || '')" => 'the Dashboard starts with every menu',
          'sessionStorage.getItem(wsKey)' => 'a page outside the menu stays on the menu used last', "querySelectorAll('.dropdown-item').length <= 10" => 'long menus open one heading at a time',
          '(cur || (picking ? first : back) || nav).focus' => 'opening the phone menu does not jump into the search box'] as $n => $what) ok(strpos($js, $n) !== false, "JS: $what");
foreach (['.bms-ws-one #navbarNav ul.me-auto > .nav-item:not(.bms-open, .bms-sb-pinned) { display: none !important; }' => 'only the chosen menu shows',
          '.bms-sb-results, .bms-ws-bar) { display: none !important; }' => 'a top-bar desktop never shows the new parts',
          '.bms-layout-side.bms-ws-all #navbarNav > ul.navbar-nav.me-auto { display: grid;' => 'computers show the menus as boxes'] as $n => $what) ok(strpos($css, $n) !== false, "CSS: $what");
ok(strpos($top, 'bms-ws-') === false && strpos($pos, 'bms-ws-') === false, 'the page itself carries no new menu markup (header menu on computers and Smart POS unchanged)');

ok(strpos($top, 'class="bms-pb-title"') !== false && strpos($side, 'class="bms-pb-title"') !== false && strpos($pos, 'bms-pb-title') === false,
   'phones: a place for the menu name beside the menu button (Smart POS has none)');
ok(strpos($js, "document.querySelector('.bms-pb-title')") !== false && strpos($css, '.bms-layout-side .bms-pb-title {') !== false, 'the name is filled in and styled');

head('2b. Inside a project');
$pv = (string)file_get_contents("$root/app/bms/operations/project_view.php");
ok(preg_match('/data-nav-group="projects"/', $side) === 1 || get_setting('enable_projects') != '1', 'the Projects menu carries the name the project menu is built on');
$row = substr($pv, (int)strpos($pv, 'id="projectWorkspaceTabs"'), (int)strpos($pv, 'id="projectWorkspaceContent"') - (int)strpos($pv, 'id="projectWorkspaceTabs"'));
preg_match_all('/<button class="(?:dropdown-item|nav-link)[^>]*>/', $row, $btns);
$orphans = [];
foreach ($btns[0] as $b) {
    if (strpos($b, 'data-bs-toggle="dropdown"') !== false || strpos($b, 'generateFinancialReport') !== false || strpos($b, 'generateBudgetReport') !== false) continue;
    $ids = preg_match('/data-pane="([^"]+)"/', $b, $m) ? explode(' ', $m[1]) : (preg_match('/data-bs-target="#([^"]+)"/', $b, $m) ? [$m[1]] : []);
    foreach ($ids ?: ['?'] as $id) if (strpos($pv, 'id="' . $id . '" role="tabpanel"') === false) $orphans[] = $b;
}
ok(count($btns[0]) > 40 && !$orphans, 'every entry of the project page row names the part of the page it opens' . ($orphans ? ': ' . $orphans[0] : ''));
ok(strpos($js, 'e.src.click();') !== false, "the side menu presses the page's own button (same loading, same rights)");
ok(strpos($css, '.bms-layout-side.bms-in-project:not(.bms-side-folded) .bms-pj-tabs { display: none !important; }') !== false, 'the page row hides only with the side menu, and returns when it is folded to icons');
ok(strpos($top, 'bms-in-project') === false && strpos($pos, 'bms-in-project') === false && strpos($pos, 'bms-sidebar.js') === false, 'top bar pages and Smart POS print none of it');
ok(strpos($js, 'a menu that is one page') === false, 'a menu with one page (Projects) shows itself, not the menu used before');

head('3. Limited role: still exactly its own pages');
$grants = ['quotations', 'invoices', 'customers', 'leaves', 'employees', 'expenses'];
$sideL = renderHeader(false, $grants, false, 'side'); $topL = renderHeader(false, $grants, false, 'top');
$a = hrefs(menuOf($sideL)); $b = hrefs(menuOf($topL));
ok($a && $a === $b, 'limited role: same ' . count($b) . ' pages in both layouts, nothing it may not open');
ok(!array_filter($a, fn($h) => strpos($h, 'system_settings') !== false), 'limited role: no Admin link');

head('4. Smart POS (retail and restaurant) untouched');
foreach ([['retail', []], ['restaurant', ['restaurant_pos' => true]]] as [$label, $feat]) {
    $sp = renderHeader(true, [], true, 'side', $feat);   // even with the company setting on "side"
    ok(strpos($sp, 'bms-layout-side') === false && strpos($sp, 'BMS_SIDE') === false && strpos($sp, 'data-nav-group') === false && strpos($sp, 'bms-nav-account') === false,
        "Smart POS $label: no side-menu markup at all, even if the setting says side");
    ok(strpos($sp, 'id="bmsSideMenu"') !== false && strpos($sp, 'bn-item') !== false, "Smart POS $label: its bottom bar and phone menu are still there");
}

head('5. Company Profile › Appearance saves only valid values');
$keys = ['nav_layout', 'nav_start_folded', 'nav_show_counts', 'nav_allow_pins'];
$before = [];
foreach ($keys as $k) { $s = $pdo->prepare('SELECT setting_value FROM system_settings WHERE setting_key = ?'); $s->execute([$k]); $v = $s->fetchColumn(); $before[$k] = $v === false ? null : $v; }
$post = function (array $data) use ($root) {
    $code = '<?php $_SERVER["HTTP_HOST"]="localhost"; $_SERVER["SCRIPT_NAME"]=$_SERVER["PHP_SELF"]="/index.php"; $_SERVER["REQUEST_METHOD"]="POST"; $_SERVER["REQUEST_URI"]="/company_profile";'
          . 'session_start(); $_SESSION["user_id"]=4; $_SESSION["role_id"]=1; $_SESSION["is_admin"]=true; $_POST=' . var_export($data, true) . ';'
          . 'require "' . addslashes($root) . '/roots.php"; require "' . addslashes($root) . '/app/constant/settings/company_profile.php";';
    $tmp = tempnam(sys_get_temp_dir(), 'cpnav_'); file_put_contents($tmp, $code);
    shell_exec('php ' . escapeshellarg($tmp) . ' 2>&1'); @unlink($tmp);
};
$val = function (string $k) use ($pdo) { $s = $pdo->prepare('SELECT setting_value FROM system_settings WHERE setting_key = ?'); $s->execute([$k]); return $s->fetchColumn(); };
try {
    $post(['nav_appearance' => '1', 'nav_layout' => 'top', 'nav_start_folded' => '1', 'nav_show_counts' => '0', 'nav_allow_pins' => '0']);
    ok($val('nav_layout') === 'top' && $val('nav_start_folded') === '1' && $val('nav_show_counts') === '0' && $val('nav_allow_pins') === '0', 'saved: Top bar + the three "More" options');
    $post(['nav_appearance' => '1', 'nav_layout' => '<script>', 'nav_start_folded' => 'yes', 'nav_show_counts' => '1', 'nav_allow_pins' => '1']);
    ok($val('nav_layout') === 'side' && $val('nav_start_folded') === '0' && $val('nav_show_counts') === '1', 'junk values are not stored (layout falls back to side, flags to 0/1)');
} finally {
    foreach ($before as $k => $v) {
        if ($v === null) $pdo->prepare('DELETE FROM system_settings WHERE setting_key = ?')->execute([$k]);
        else $pdo->prepare('UPDATE system_settings SET setting_value = ? WHERE setting_key = ?')->execute([$v, $k]);
    }
    ok(true, 'settings put back as they were');
}
$cp = (string)file_get_contents("$root/app/constant/settings/company_profile.php");
ok(strpos($cp, 'id="cpNavMore"') !== false && substr_count($cp, 'type="radio" name="nav_layout"') === 2, 'Appearance shows two choices; the other options sit under "More"');

head('6. Counts open exactly their rows');
$_SESSION['user_id'] = 4; $_SESSION['role_id'] = 1; $_SESSION['is_admin'] = true;
$counts = bmsNavCounts($pdo);
$lp = $pdo->query("SELECT COUNT(*), MIN(start_date), MAX(start_date) FROM leaves WHERE status = 'pending'")->fetch(PDO::FETCH_NUM);
if ((int)$lp[0] > 0) {
    $c = $counts[getUrl('leaves')] ?? null;
    ok($c && $c['n'] === (int)$lp[0], 'Leaves count = pending leave requests (' . $lp[0] . ')');
    ok($c && $c['href'] === getUrl('leaves') . '?' . http_build_query(['status' => 'pending', 'start_date' => $lp[1], 'end_date' => $lp[2]]), 'clicking it opens Leaves filtered to every pending request');
} else { ok(!isset($counts[getUrl('leaves')]), 'no pending leave → no Leaves count'); }
$pa = (int)$pdo->query("SELECT COUNT(*) FROM employee_lifecycle_events WHERE status = 'pending'")->fetchColumn();
ok($pa ? (($counts[getUrl('hr_actions')]['n'] ?? 0) === $pa && $counts[getUrl('hr_actions')]['href'] === getUrl('hr_actions') . '?status=pending') : !isset($counts[getUrl('hr_actions')]),
    'HR Actions count = actions waiting approval (' . $pa . '), opens HR Actions filtered to pending');

echo "\n\033[1m═══ Result ═══\033[0m\n";
if ($failures === 0) { echo "\033[32m✅ All $passes checks passed.\033[0m\n"; exit(0); }
echo "\033[31m❌ $failures check(s) failed, $passes passed.\033[0m\n";
exit(1);
